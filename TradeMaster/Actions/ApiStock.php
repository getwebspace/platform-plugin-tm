<?php declare(strict_types=1);

namespace Plugin\TradeMaster\Actions;

use App\Application\Actions\Common\Catalog\CatalogAction;
use App\Domain\Service\Catalog\Exception\ProductNotFoundException;
use Plugin\TradeMaster\TradeMasterPlugin;
use Psr\Container\ContainerInterface;

/**
 * GET /api/tm/v1/stock?uuid[]=...  — наличие и возможность брони по товарам (item/getCanSelGroup)
 * GET /api/tm/v1/bron?offset=0&limit=50 — товары группы бронирования (item/group)
 *
 * Ответ stock: {items: [{uuid, external_id, stock, can_book, hold}]}
 *   stock    — остаток на складе (можно заказать не больше)
 *   can_book — товар в группе бронирования, можно оформить бронь
 *   hold     — сколько уже в бронях
 */
class ApiStock extends CatalogAction
{
    protected TradeMasterPlugin $trademaster;

    public function __construct(ContainerInterface $container)
    {
        parent::__construct($container);

        $this->trademaster = $this->container->get('TradeMasterPlugin');
    }

    protected function action(): \Slim\Psr7\Response
    {
        $apikey = $this->request->getAttribute('apikey');
        $user = $this->request->getAttribute('user');

        if (!$user && !$apikey?->can('catalog/product', 'read')) {
            return $this->response->withStatus(403);
        }

        return str_ends_with($this->request->getUri()->getPath(), '/bron') ? $this->bron() : $this->stock();
    }

    protected function group(): string
    {
        // пусто — бронирование («под заказ») выключено
        return trim((string) $this->parameter('TradeMasterPlugin_bron_group', ''));
    }

    protected function stock(): \Slim\Psr7\Response
    {
        $uuids = array_slice(array_filter((array) $this->getParam('uuid', [])), 0, 200);
        $products = [];

        foreach ($uuids as $uuid) {
            try {
                $product = $this->catalogProductService->read(['uuid' => $uuid, 'export' => 'trademaster']);

                if ($product->external_id) {
                    $products[(string) $product->external_id] = (string) $product->uuid;
                }
            } catch (ProductNotFoundException|\Exception $e) {
                // not a TradeMaster product
            }
        }

        $items = [];

        if ($products) {
            $group = array_flip($this->groupIds());
            $storage = $this->storageStock();
            $rows = (array) $this->trademaster->api([
                'endpoint' => 'item/getCanSelGroup',
                'params' => ['ids' => implode(',', array_keys($products)), 'group' => $this->group()],
            ]);

            foreach ($rows as $row) {
                $id = (string) ($row['tovar'] ?? '');

                if (isset($products[$id])) {
                    $items[] = [
                        'uuid' => $products[$id],
                        'external_id' => $id,
                        // остаток именно склада из настроек — его же проверяет резерв (getCanSelGroup — сумма по всем складам)
                        'stock' => $storage !== null ? (float) ($storage[$id] ?? 0) : (float) ($row['kolvo'] ?? 0),
                        // est приходит и для товаров вне группы — сверяемся с item/group
                        'can_book' => isset($group[$id]) && (float) ($row['est'] ?? 0) > 0,
                        'hold' => (float) ($row['kolvoGroup'] ?? 0),
                    ];
                    unset($products[$id]);
                }
            }

            // TM ничего не вернул по товару — нет на складе и не бронируется
            foreach ($products as $id => $uuid) {
                $items[] = ['uuid' => $uuid, 'external_id' => (string) $id, 'stock' => 0.0, 'can_book' => false, 'hold' => 0.0];
            }
        }

        return $this->respondWithJson([
            'group' => $this->group(),
            // «Проверка наличия»: on | user-only | off — TM не проверяет остаток в kpTel, это делает клиент
            'check_stock' => (string) $this->parameter('TradeMasterPlugin_check_stock', 'on'),
            'items' => $items,
        ]);
    }

    /**
     * Остатки склада из настроек плагина: item/list с sklad, кэш 60 секунд.
     * null — склад не задан, тогда используется общий остаток.
     */
    protected function storageStock(): ?array
    {
        $storage = (string) $this->parameter('TradeMasterPlugin_storage', '');

        if ($storage === '' || $storage === '0') {
            return null;
        }

        $key = 'tm_storage_stock_' . $storage;
        $cached = $this->fileCache->get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $link = (string) $this->parameter('TradeMasterPlugin_category_link', '');
        $count = (int) ($this->trademaster->api(['endpoint' => 'item/count', 'params' => ['link' => $link]])['count'] ?? 0);
        $requests = [];

        for ($offset = 0; $offset < $count; $offset += 250) {
            $requests[] = [
                'endpoint' => 'item/list',
                'params' => ['sklad' => $storage, 'offset' => $offset, 'limit' => 250, 'link' => $link],
            ];
        }

        $stock = [];

        foreach ($this->trademaster->apiBatch($requests, null, 4) as $list) {
            foreach ((array) $list as $item) {
                if (isset($item['idTovar'])) {
                    $stock[(string) $item['idTovar']] = (float) ($item['kolvo'] ?? 0);
                }
            }
        }

        $this->fileCache->put($key, $stock, 60);

        return $stock;
    }

    /**
     * external_id товаров группы бронирования (item/group, GET — как tm_api() в шаблонах)
     *
     * @return string[]
     */
    protected function groupIds(): array
    {
        if ($this->group() === '') {
            return [];
        }

        return array_values(array_map('strval', array_filter((array) $this->trademaster->api([
            'endpoint' => 'item/group',
            'params' => ['gruppa' => $this->group(), 'ot' => 0, 'do' => 1000],
        ]), 'is_scalar')));
    }

    protected function bron(): \Slim\Psr7\Response
    {
        $offset = max(0, (int) $this->getParam('offset', 0));
        $limit = max(1, min(100, (int) $this->getParam('limit', 50)));

        $ids = $this->groupIds();

        $products = $ids
            ? $this->catalogProductService->read(['external_id' => $ids, 'export' => 'trademaster', 'order' => ['title' => 'asc'], 'limit' => 1000])
            : collect();

        return $this->respondWithJson([
            'group' => $this->group(),
            'total' => $products->count(),
            'items' => $products->slice($offset, $limit)->values()->toArray(),
        ]);
    }
}
