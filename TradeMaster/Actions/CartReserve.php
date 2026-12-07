<?php declare(strict_types=1);

namespace Plugin\TradeMaster\Actions;

use App\Domain\AbstractTask;
use App\Application\PubSub;
use App\Domain\Tasks\SendMailTask;

/**
 * /cart/reserve: the public cart on top of the API reserve (ApiReserve::reserve), plus captcha, mail and redirect
 */
class CartReserve extends ApiReserve
{
    protected function action(): \Slim\Psr7\Response
    {
        if (!$this->isRecaptchaChecked()) {
            return $this->response->withStatus(400, 'Google reCAPTCHA');
        }

        $result = $this->reserve($this->input());

        if (!isset($result['order'])) {
            return $this->respondWithJson($result);
        }

        $order = $result['order'];

        $this->container->get(PubSub::class)->publish('common:catalog:order:create', $order);

        // письмо клиенту и админу
        if (($tpl = $this->parameter('TradeMasterPlugin_mail_client_template', '')) !== '') {
            $task = new SendMailTask($this->container);
            $task->execute([
                'to' => $order->email ?: $this->parameter('mail_from', ''),
                'bcc' => $order->email ? $this->parameter('mail_from', '') : null,
                'template' => $this->render($tpl, ['order' => $order]),
                'isHtml' => true,
            ]);

            AbstractTask::worker($task);
        }

        $url = '/cart/done/' . $order->uuid;

        if (
            $this->getServerParam('HTTP_X_REQUESTED_WITH') !== 'XMLHttpRequest'
            && $this->getServerParam('HTTP_REFERER')
        ) {
            $this->response = $this->response->withHeader('Location', $url)->withStatus(301);
        }

        return $this->respondWithJson(['redirect' => $url]);
    }
}
