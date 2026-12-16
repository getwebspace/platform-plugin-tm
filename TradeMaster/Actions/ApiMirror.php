<?php declare(strict_types=1);

namespace Plugin\TradeMaster\Actions;

use App\Domain\AbstractAction;
use Plugin\TradeMaster\TradeMasterPlugin;

/**
 * POST /api/tm/v1/mirror {endpoint, params} - TradeMaster reads for a mirror site (platform-plugin-tm-mirror)
 *
 * Only the listed endpoints, only with an API key that may write orders: some of them answer with customer data
 */
class ApiMirror extends AbstractAction
{
    protected const ENDPOINTS = [
        'item/getCanSel',
        'item/getCanSelGroup',
        'item/group',
        'order/getSchet',
        'order/info',
        'custom/getOpenRezervKontaktTelSite',
    ];

    protected function action(): \Slim\Psr7\Response
    {
        /** @var \App\Domain\Models\ApiKey|null $apikey */
        $apikey = $this->request->getAttribute('apikey');
        $endpoint = (string) $this->getParam('endpoint', '');

        if (!$apikey?->can('catalog/order', 'write') || !in_array($endpoint, static::ENDPOINTS, true)) {
            return $this->response->withStatus(403);
        }

        /** @var TradeMasterPlugin $tm */
        $tm = $this->container->get('TradeMasterPlugin');

        return $this->respondWithJson($tm->api([
            'endpoint' => $endpoint,
            'params' => (array) $this->getParam('params', []),
        ]));
    }
}
