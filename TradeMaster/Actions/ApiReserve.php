<?php declare(strict_types=1);

namespace Plugin\TradeMaster\Actions;

use App\Application\Actions\Common\Catalog\CatalogAction;
use App\Application\PubSub;
use App\Domain\Service\Catalog\Exception\ProductNotFoundException;
use App\Domain\Service\Catalog\Exception\WrongEmailValueException;
use App\Domain\Service\Catalog\Exception\WrongPhoneValueException;
use Plugin\TradeMaster\TradeMasterPlugin;
use Psr\Container\ContainerInterface;

/**
 * POST /api/tm/v1/reserve - the TradeMaster reserve / offer / order as an API call, with no cart business logic
 * (no captcha, no mail, no redirect): the same core is used by /cart/reserve
 */
class ApiReserve extends CatalogAction
{
    protected TradeMasterPlugin $trademaster;

    /**
     * {@inheritdoc}
     */
    public function __construct(ContainerInterface $container)
    {
        parent::__construct($container);

        $this->trademaster = $this->container->get('TradeMasterPlugin');
    }

    protected function action(): \Slim\Psr7\Response
    {
        /** @var \App\Domain\Models\ApiKey|null $apikey */
        $apikey = $this->request->getAttribute('apikey');
        $user = $this->request->getAttribute('user');

        if (!$user && !$apikey?->can('catalog/order', 'write')) {
            return $this->response->withStatus(403);
        }

        $result = $this->reserve($this->input());

        if (isset($result['order'])) {
            $this->container->get(PubSub::class)->publish('api:catalog:order:create', $result['order']);

            return $this->respondWithJson([
                'uuid' => $result['order']->uuid,
                'number' => $result['order']->external_id,
            ])->withStatus(201);
        }

        return $this->respondWithJson($result)->withStatus(isset($result['exception']) ? 502 : 400);
    }

    /**
     * Request parameters of the reserve
     */
    protected function input(): array
    {
        $data = [
            'user' => $this->user(),

            'delivery' => $this->getParam('delivery', []),
            'phone' => $this->getParam('phone'),
            'email' => $this->getParam('email'),
            'comment' => $this->getParam('comment', ''),
            'shipping' => $this->getParam('shipping'),
            'products' => $this->getParam('products', []),
            'system' => $this->getParam('system', ''),

            'type' => $this->getParam('type', ''),
            'idKontakt' => $this->getParam('idKontakt', ''),
            'idDenSred' => $this->getParam('idDenSred', $this->parameter('TradeMasterPlugin_checkout')),
            'idKontragent' => $this->getParam('idKontragent', $this->parameter('TradeMasterPlugin_contractor')),
            'passport' => $this->getParam('passport', ''),
            'numberDoc' => $this->getParam('numberDoc', ''),
            'numberDocStr' => $this->getParam('numberDocStr', ''),
        ];

        // адрес в несколько строк из корзины
        if (is_array($data['delivery']['address'] ?? null)) {
            if ($this->parameter('catalog_order_address', 'off') === 'on') {
                ksort($data['delivery']['address']);
            }

            $data['delivery']['address'] = implode(', ', $data['delivery']['address']);
        }

        return $data;
    }

    /**
     * Покупатель заказа: вошедший пользователь, либо — для API-ключа (бот) — пользователь по user_uuid,
     * чтобы заказ закрепился за аккаунтом и был виден в «Моих заказах»
     */
    protected function user(): ?\App\Domain\Models\User
    {
        if (($user = $this->request->getAttribute('user')) instanceof \App\Domain\Models\User) {
            return $user;
        }

        $uuid = (string) $this->getParam('user_uuid', '');

        if ($this->request->getAttribute('apikey') && \Ramsey\Uuid\Uuid::isValid($uuid)) {
            return \App\Domain\Models\User::find($uuid);
        }

        return null;
    }

    /**
     * Send to TradeMaster and create the order. Returns ['order' => CatalogOrder] or ['error'|'exception' => ...]
     */
    protected function reserve(array $data): array
    {
        // another plugin may bring products TradeMaster does not know yet (gives them an id)
        $this->container->get(PubSub::class)->publish('tm:cart:before-reserve', array_keys((array) $data['products']));

        $result = $this->trademaster->api([
            'method' => 'POST',
            'endpoint' => $this->endpoint($data['type'], $data['numberDoc']),
            'params' => [
                'sklad' => $this->parameter('TradeMasterPlugin_storage'),
                'urlico' => $this->parameter('TradeMasterPlugin_legal'),
                'ds' => $data['idDenSred'],
                'kontragent' => $data['idKontragent'],
                'shema' => $this->parameter('TradeMasterPlugin_scheme'),
                'valuta' => $this->parameter('TradeMasterPlugin_currency'),
                'userID' => $this->parameter('TradeMasterPlugin_user'),
                'nameKontakt' => $data['delivery']['client'] ?? '',
                'adresKontakt' => $data['delivery']['address'] ?? '',
                'telefonKontakt' => $data['phone'],
                'other1Kontakt' => $data['email'],
                'other2Kontakt' => $data['passport'] ?: ($data['user']?->additional ?? ''),
                'dateDost' => $data['shipping'],
                'komment' => $data['comment'],
                'tovarJson' => json_encode($this->products($data), JSON_UNESCAPED_UNICODE),
                'idKontakt' => $data['idKontakt'],
                'nomDoc' => $data['numberDoc'],
                'nomerStr' => $data['numberDocStr'],
                'nalich' => $this->checkStock($data['user']),
                'so' => '',
            ],
        ]);

        if (!$result) {
            return ['error' => 'Internal error'];
        }

        if (($number = TradeMasterPlugin::orderNumber($result)) === null) {
            return ['exception' => $result];
        }

        try {
            $order = $this->catalogOrderService->create(array_merge($data, [
                'user_uuid' => $data['user']?->uuid,
                'external_id' => $number,
                'export' => 'trademaster',
            ]));
        } catch (WrongEmailValueException|WrongPhoneValueException $e) {
            return ['error' => $e->getMessage()];
        }

        return ['order' => $order];
    }

    /**
     * Куда отправлять заказ
     */
    protected function endpoint(string $type, string $numberDoc): string
    {
        return match (true) {
            in_array($type, ['rezervTel', 'reserve'], true) => $numberDoc !== ''
                ? 'custom/addRezervTovarTblKontaktSite'
                : 'order/cart/rezervTel',
            in_array($type, ['kpTel', 'order'], true) => 'order/cart/kpTel',
            default => 'order/cart/anonym',
        };
    }

    /**
     * Список продуктов заказа
     */
    protected function products(array $data): array
    {
        $wholesale = $this->parameter('TradeMasterPlugin_price_select', 'off') === 'on' && $data['user'];
        $products = [];

        foreach ((array) $data['products'] as $uuid => $opts) {
            try {
                $count = (float) ($opts['count'] ?? 0);
                $product = $this->catalogProductService->read([
                    'uuid' => $uuid,
                    'export' => 'trademaster',
                ]);

                $products[] = [
                    'id' => $product->external_id,
                    'name' => $product->title,
                    'quantity' => $count,
                    'price' => (float) ($wholesale ? $product->priceWholesale : $product->price) * $count,
                ];
            } catch (ProductNotFoundException $e) {
                // nothing
            }
        }

        return $products;
    }

    /**
     * Проверка наличия, в зависимости от параметра
     */
    protected function checkStock(mixed $user): int
    {
        return match ($this->parameter('TradeMasterPlugin_check_stock', 'on')) {
            'off' => 0,
            'user-only' => $user ? 1 : 0,
            default => 1,
        };
    }
}
