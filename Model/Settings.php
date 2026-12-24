<?php
declare(strict_types=1);

namespace KramKit\CheckoutAdyen\Model;

use Adyen\Payment\Helper\PaymentMethods;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Module\Manager;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\ScopeInterface;

class Settings
{
    private const TYPES = [
        'adyen_cc' => 'scheme',
        'adyen_ideal' => 'ideal',
        'adyen_trustly' => 'trustly',
        'adyen_twint' => 'twint',
    ];

    /** Avoid repeated settings lookups when several Adyen methods share the same store. */
    private array $webhookReady = [];

    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly Manager $modules,
        private readonly DeploymentConfig $deployment,
        private readonly PaymentMethods $methods
    ) {
    }

    public function testMode(int $storeId): bool
    {
        return $this->config->isSetFlag('payment/adyen_abstract/demo_mode', ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function available(string $code, int $storeId): bool
    {
        if ($storeId <= 0 || !isset(self::TYPES[$code]) || !$this->modules->isEnabled('Adyen_Payment')
            || $this->deployment->get('checkout/async')
            || !$this->config->isSetFlag("payment/$code/active", ScopeInterface::SCOPE_STORE, $storeId)
            || !$this->config->isSetFlag('payment/adyen_abstract/payment_methods_active', ScopeInterface::SCOPE_STORE, $storeId)) {
            return false;
        }
        $mode = $this->testMode($storeId) ? 'test' : 'live';
        $setting = fn (string $key): string => trim((string)$this->config->getValue(
            'payment/adyen_abstract/' . $key,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));
        return $setting('merchant_account') !== '' && $setting('api_key_' . $mode) !== ''
            && $setting('client_key_' . $mode) !== '' && $setting('payment_return_url') === ''
            && ($mode === 'test' || $setting('live_endpoint_url_prefix') !== '')
            && $this->hasWebhookSettings($storeId, $mode);
    }

    public function setupHelp(int $storeId): string
    {
        if ($this->deployment->get('checkout/async')) {
            return (string)__('Use synchronous order placement for Adyen.');
        }
        $mode = $this->testMode($storeId) ? 'test' : 'live';
        if (!$this->hasWebhookSettings($storeId, $mode)) {
            return (string)__('Check the Adyen webhook username, password and HMAC key for the selected environment.');
        }
        return (string)__('Check Adyen payment methods, the merchant account, environment keys and default return URL.');
    }

    private function hasWebhookSettings(int $storeId, string $mode): bool
    {
        if (isset($this->webhookReady[$storeId][$mode])) {
            return $this->webhookReady[$storeId][$mode];
        }
        foreach (['notification_username', 'notification_password', 'notification_hmac_key_' . $mode] as $field) {
            $value = $this->config->getValue('payment/adyen_abstract/' . $field, ScopeInterface::SCOPE_STORE, $storeId);
            if (!is_string($value) || trim($value) === '') {
                return $this->webhookReady[$storeId][$mode] = false;
            }
        }
        return $this->webhookReady[$storeId][$mode] = true;
    }

    public function supports(Quote $quote, string $code): bool
    {
        if (!isset(self::TYPES[$code]) || !$quote->getIsActive() || (int)$quote->getId() <= 0
            || $quote->getIsMultiShipping() || (float)$quote->getGrandTotal() <= 0
            || !$quote->getStore()->isCurrentlySecure()) {
            return false;
        }
        $payment = $quote->getPayment();
        foreach (['public_hash', 'is_active_payment_token_enabler', 'recurringProcessingModel', 'store_cc',
            'adyen_order_psp_reference', 'giftcard', 'returnUrl'] as $key) {
            if ($payment->getAdditionalInformation($key)) {
                return false;
            }
        }
        return true;
    }

    /** Reuse the official extension's request-local paymentMethods response. */
    public function findMethod(Quote $quote, string $code): ?array
    {
        if (!isset(self::TYPES[$code])) {
            return null;
        }
        $response = json_decode((string)$this->methods->getApiResponse($quote), true);
        $methods = $response['paymentMethodsResponse']['paymentMethods'] ?? null;
        if (is_array($methods)) {
            foreach ($methods as $item) {
                if (is_array($item) && ($item['type'] ?? null) === self::TYPES[$code]) {
                    return $item;
                }
            }
        }
        return null;
    }
}
