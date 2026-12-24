<?php
declare(strict_types=1);

namespace KramKit\CheckoutAdyen\Model;

use KramKit\Checkout\Api\CartEligibilityInterface;
use KramKit\Checkout\Api\OrderPaymentDataInterface;
use KramKit\Checkout\Api\PaymentSetupInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;

class Bank implements OrderPaymentDataInterface, CartEligibilityInterface, PaymentSetupInterface
{
    private const METHODS = [
        'adyen_ideal' => 'Adyen iDEAL | Wero',
        'adyen_trustly' => 'Adyen Trustly',
        'adyen_twint' => 'Adyen TWINT',
    ];

    public function __construct(
        private readonly Settings $settings,
        private readonly Handoff $handoff
    ) {
    }

    public function labels(): array
    {
        return array_map(static fn (string $label): string => (string)__($label), self::METHODS);
    }

    public function available(string $code, int $storeId): bool
    {
        return isset(self::METHODS[$code]) && $this->settings->available($code, $storeId);
    }

    public function setupIssue(string $code, int $storeId): ?string
    {
        return $this->available($code, $storeId) ? null : $this->settings->setupHelp($storeId);
    }

    public function supports(Quote $quote, string $code): bool
    {
        if (!isset(self::METHODS[$code]) || !$this->settings->supports($quote, $code)) {
            return false;
        }
        $method = $this->settings->findMethod($quote, $code);
        return $method !== null && empty($method['issuers']) && empty($method['details']);
    }

    public function prepare(Quote $quote, string $code): array
    {
        if (!$this->available($code, (int)$quote->getStoreId()) || !$this->supports($quote, $code)) {
            throw new LocalizedException(__('This payment method is no longer available.'));
        }
        return $this->handoff->prepare($quote, $code);
    }

    public function orderData(Quote $quote, string $code): array
    {
        if (!isset(self::METHODS[$code]) || $quote->getPayment()->getMethod() !== $code) {
            throw new LocalizedException(__('Choose a payment method again.'));
        }
        return ['stateData' => json_encode([
            'paymentMethod' => ['type' => substr($code, 6)],
            'channel' => 'Web',
            'storePaymentMethod' => false,
        ], JSON_THROW_ON_ERROR)];
    }
}
