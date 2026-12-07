<?php declare(strict_types=1);

namespace Plugin\TradeMaster\Actions;

use App\Domain\AbstractAction;
use Plugin\TradeMaster\TradeMasterPlugin;
use Psr\Container\ContainerInterface;

/**
 * Документы покупателя в TradeMaster (то, что сайт показывает в «Уже оформлено»)
 *
 * GET  /api/tm/v1/documents?phone=+7...         — открытые/закрытые заказы и брони, сгруппированы
 * POST /api/tm/v1/documents/close  {phone, nomerStr} — закрыть открытый заказ и отправить в работу
 * POST /api/tm/v1/documents/remove {phone, nomer, tovar} — убрать позицию из брони
 *
 * Доступ: API-ключ с catalog/order:write (бот), либо вошедший пользователь — только по своему телефону.
 * Все действия над документом проверяют, что документ принадлежит телефону из запроса.
 */
class ApiDocuments extends AbstractAction
{
    public const VID_ORDER = 12;
    public const VID_BRON = 16;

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
        $phone = trim((string) $this->getParam('phone', ''));

        if ($apikey?->can('catalog/order', 'write')) {
            // ключ бота: телефон обязателен
        } elseif ($user) {
            $phone = (string) $user->phone;
        } else {
            return $this->response->withStatus(403);
        }

        if ($phone === '') {
            return $this->respondWithJson(['error' => 'phone is required'])->withStatus(400);
        }

        $rows = $this->rows($phone);
        $path = $this->request->getUri()->getPath();

        return match (true) {
            str_ends_with($path, '/close') => $this->close($rows),
            str_ends_with($path, '/remove') => $this->remove($rows),
            default => $this->respondWithJson($this->grouped($rows)),
        };
    }

    protected function rows(string $phone): array
    {
        return array_values(array_filter((array) $this->trademaster->api([
            'endpoint' => 'custom/getOpenRezervKontaktTelSite',
            'params' => ['telefonKontakt' => $phone],
        ]), 'is_array'));
    }

    /**
     * open   — открытый заказ с сайта (vid 12, flag 0, po ''), в него дописываются новые заказы
     * mirror — открытые заказы, пришедшие отдельно (po != '')
     * bron   — брони (vid 16)
     * closed — закрытые заказы
     */
    protected function grouped(array $rows): array
    {
        $kind = function (array $r): ?string {
            $vid = (int) ($r['vid'] ?? 0);
            $flag = (int) ($r['flag'] ?? 0);
            $po = (string) ($r['po'] ?? '');

            return match (true) {
                $vid === self::VID_BRON => 'bron',
                $vid === self::VID_ORDER && $flag === 1 => 'closed',
                $vid === self::VID_ORDER && $po !== '' => 'mirror',
                $vid === self::VID_ORDER => 'open',
                default => null,
            };
        };

        $docs = [];

        foreach ($rows as $r) {
            if (($type = $kind($r)) === null) {
                continue;
            }

            $key = (string) ($r['nomerStr'] ?? $r['nomer'] ?? '');
            $docs[$key] ??= [
                'type' => $type,
                'nomer' => (string) ($r['nomer'] ?? ''),
                'nomerStr' => $key,
                'vid' => (int) ($r['vid'] ?? 0),
                'kontakt' => (string) ($r['kontakt'] ?? ''),
                'date' => $r['data'] ?? null,
                'comment' => (string) ($r['komment'] ?? ''),
                'sum' => 0.0,
                'items' => [],
            ];
            $docs[$key]['sum'] += (float) ($r['summa'] ?? 0);
            $docs[$key]['items'][] = [
                'tovar' => (string) ($r['tovar'] ?? ''),
                'name' => (string) ($r['name'] ?? ''),
                'count' => (float) ($r['kolvo'] ?? 0),
                'sum' => (float) ($r['summa'] ?? 0),
                'removable' => $type === 'bron' && (int) ($r['ind4'] ?? 0) !== 1,
            ];
        }

        $docs = array_values($docs);

        // как на сайте: «открытым» считается только последний открытый заказ с сайта
        $open = array_filter($docs, fn ($d) => $d['type'] === 'open');
        $last = $open ? max(array_map(fn ($d) => (int) $d['nomer'], $open)) : null;
        $docs = array_values(array_filter($docs, fn ($d) => $d['type'] !== 'open' || (int) $d['nomer'] === $last));

        return ['documents' => $docs];
    }

    protected function close(array $rows): \Slim\Psr7\Response
    {
        $nomerStr = (string) $this->getParam('nomerStr', '');
        $doc = null;

        foreach ($this->grouped($rows)['documents'] as $d) {
            if ($d['nomerStr'] === $nomerStr && in_array($d['type'], ['open', 'mirror'], true)) {
                $doc = $d;
            }
        }

        if (!$doc) {
            return $this->respondWithJson(['error' => 'Document not found'])->withStatus(404);
        }

        $minSum = (float) $this->parameter('var_minSum', 0);

        if ($minSum > 0 && $doc['sum'] < $minSum) {
            return $this->respondWithJson(['error' => 'Minimum sum', 'min_sum' => $minSum])->withStatus(422);
        }

        $this->trademaster->api([
            'endpoint' => 'custom/viborkaUpdateSetFlag',
            'params' => ['nom' => $doc['nomer'], 'vid' => $doc['vid'], 'flag' => '1'],
        ]);

        return $this->respondWithJson(['closed' => $doc['nomerStr']]);
    }

    protected function remove(array $rows): \Slim\Psr7\Response
    {
        $nomer = (int) $this->getParam('nomer', 0);
        $tovar = (int) $this->getParam('tovar', 0);

        $row = null;

        foreach ($rows as $r) {
            if ((int) ($r['vid'] ?? 0) === self::VID_BRON && (int) ($r['nomer'] ?? 0) === $nomer && (int) ($r['tovar'] ?? 0) === $tovar && (int) ($r['ind4'] ?? 0) !== 1) {
                $row = $r;
            }
        }

        if (!$row || !$nomer || !$tovar) {
            return $this->respondWithJson(['error' => 'Item not found'])->withStatus(404);
        }

        $this->trademaster->api([
            'endpoint' => 'proxy',
            'params' => [
                'query' => sprintf('EXEC delCheckStatusTovar @nomer = %d, @vid = %d, @tovar = %d', $nomer, self::VID_BRON, $tovar),
                'one' => true,
            ],
        ]);

        return $this->respondWithJson(['removed' => ['nomer' => $nomer, 'tovar' => $tovar]]);
    }
}
