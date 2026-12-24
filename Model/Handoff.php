<?php
declare(strict_types=1);

namespace KramKit\CheckoutAdyen\Model;

use Adyen\Payment\Api\AdyenOrderPaymentStatusInterface;
use Magento\Checkout\Model\Session;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;

class Handoff
{
    private const KEY = 'kramkit_adyen_order_action';

    public function __construct(
        private readonly Session $checkout,
        private readonly CustomerSession $customer,
        private readonly StoreManagerInterface $stores,
        private readonly AdyenOrderPaymentStatusInterface $status,
        private readonly Settings $settings,
        private readonly Destination $destination
    ) {
    }

    public function prepare(Quote $quote, string $code): array
    {
        if (!$quote->getIsActive() || (int)$quote->getId() <= 0
            || (int)$this->checkout->getQuoteId() !== (int)$quote->getId()
            || (int)$this->customer->getCustomerId() !== (int)$quote->getCustomerId()
            || $quote->getPayment()->getMethod() !== $code) {
            throw new LocalizedException(__('Review the order and choose a payment method.'));
        }
        $nonce = bin2hex(random_bytes(24));
        $this->checkout->setData(self::KEY, [
            'nonce' => $nonce, 'expires' => time() + 300,
            'cart' => (int)$quote->getId(), 'shopper' => (int)$quote->getCustomerId(),
            'store' => (int)$quote->getStoreId(), 'code' => $code,
            'test' => $this->settings->testMode((int)$quote->getStoreId()),
            'total' => (float)$quote->getGrandTotal(), 'currency' => (string)$quote->getQuoteCurrencyCode(),
        ]);
        return ['route' => 'kramkit_adyen/payment/status', 'params' => ['nonce' => $nonce]];
    }

    /** Fetch the action from the last Magento order. The URL contains no order or gateway data. */
    public function claim(mixed $nonce): string|CardChallenge|null
    {
        $state = $this->checkout->getData(self::KEY);
        if (!is_string($nonce) || !is_array($state) || !hash_equals($state['nonce'], $nonce)) {
            return null;
        }
        $this->checkout->unsetData(self::KEY);
        if ($state['expires'] <= time() || $state['store'] !== (int)$this->stores->getStore()->getId()
            || $state['shopper'] !== (int)$this->customer->getCustomerId()
            || $state['cart'] !== (int)$this->checkout->getLastQuoteId()
            || $state['test'] !== $this->settings->testMode($state['store'])) {
            return null;
        }

        $order = $this->checkout->getLastRealOrder();
        if (!$order->getEntityId() || (int)$order->getEntityId() !== (int)$this->checkout->getLastOrderId()
            || $state['cart'] !== (int)$order->getQuoteId() || $state['store'] !== (int)$order->getStoreId()
            || $state['shopper'] !== (int)$order->getCustomerId()
            || $state['total'] !== (float)$order->getGrandTotal()
            || $state['currency'] !== $order->getOrderCurrencyCode()
            || $state['code'] !== $order->getPayment()?->getMethod()
            || in_array($order->getState(), [Order::STATE_CANCELED, Order::STATE_CLOSED], true)) {
            return null;
        }
        $result = json_decode($this->status->getOrderPaymentStatus((string)$order->getEntityId()), true);
        return is_array($result) ? $this->destination->resolve($result, $state['test'], $state['code']) : null;
    }
}
