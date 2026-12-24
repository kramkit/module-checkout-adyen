<?php
declare(strict_types=1);

namespace KramKit\CheckoutAdyen\Controller\Payment;

use KramKit\CheckoutAdyen\Model\CardChallenge;
use KramKit\CheckoutAdyen\Model\Destination;
use KramKit\CheckoutAdyen\Model\Handoff;
use Magento\Csp\Helper\CspNonceProvider;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\LayoutInterface;

class Status implements HttpGetActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly RedirectFactory $redirects,
        private readonly Handoff $handoff,
        private readonly RawFactory $raw,
        private readonly LayoutInterface $layout,
        private readonly CspNonceProvider $nonces,
        private readonly ManagerInterface $messages
    ) {
    }

    public function execute(): ResultInterface
    {
        $result = $this->redirects->create()
            ->setHeader('Cache-Control', 'private, no-store', true)
            ->setHeader('Referrer-Policy', 'no-referrer', true);
        try {
            $destination = $this->request->isSecure()
                ? $this->handoff->claim($this->request->getParam('nonce')) : null;
            if ($destination instanceof CardChallenge) {
                $body = $this->layout->createBlock(Template::class)
                    ->setTemplate('KramKit_CheckoutAdyen::challenge.phtml')
                    ->setData('challenge', $destination)
                    ->setData('script_nonce', $this->nonces->generateNonce())
                    ->toHtml();
                return $this->raw->create()
                    ->setHeader('Content-Type', 'text/html; charset=UTF-8', true)
                    ->setHeader('Cache-Control', 'private, no-store, max-age=0', true)
                    ->setHeader('Referrer-Policy', 'no-referrer', true)
                    ->setHeader('X-Robots-Tag', 'noindex, nofollow', true)
                    ->setContents($body);
            }
        } catch (\Throwable) {
            $destination = null;
        }
        if ($destination === Destination::SUCCESS) {
            return $result->setPath($destination);
        }
        if ($destination !== null) {
            return $result->setUrl($destination);
        }
        $this->messages->addErrorMessage(__('We could not confirm your Adyen payment. Check the order before retrying.'));
        return $result->setPath('checkout/cart');
    }
}
