<?php
declare(strict_types=1);

namespace KramKit\CheckoutAdyen\Model;

use Adyen\Payment\Helper\ChargedCurrency;
use Adyen\Payment\Helper\Config;
use Adyen\Payment\Helper\Data;
use Adyen\Payment\Model\Config\Source\ThreeDSFlow;
use KramKit\Checkout\Api\ApprovalContinuationInterface;
use KramKit\Checkout\Api\PaymentSetupInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Quote\Model\Quote;

class Card implements ApprovalContinuationInterface, PaymentSetupInterface
{
    private const METHOD = 'adyen_cc';
    private const ENVIRONMENTS = ['test', 'live', 'live-au', 'live-us', 'live-in', 'live-nea'];
    private const ENCRYPTED_FIELDS = [
        'encryptedCardNumber', 'encryptedExpiryMonth', 'encryptedExpiryYear', 'encryptedSecurityCode',
    ];
    private const INPUT_FIELDS = [...self::ENCRYPTED_FIELDS, 'browserInfo', 'brand', 'holderName'];

    public function __construct(
        private readonly Settings $settings,
        private readonly Handoff $handoff,
        private readonly Config $config,
        private readonly Data $adyen,
        private readonly ResolverInterface $locale
    ) {
    }

    public function labels(): array
    {
        return [self::METHOD => (string)__('Adyen Credit or Debit Card')];
    }

    public function module(): string
    {
        return 'KramKit_CheckoutAdyen';
    }

    public function available(string $code, int $storeId): bool
    {
        return $this->setupIssue($code, $storeId) === null;
    }

    public function setupIssue(string $code, int $storeId): ?string
    {
        if ($code !== self::METHOD) {
            return (string)__('Choose the Adyen one-time card method.');
        }
        if (!$this->settings->available($code, $storeId)) {
            return $this->settings->setupHelp($storeId);
        }
        if ($this->config->getAdyenCcConfigData('threeds_flow', $storeId) !== ThreeDSFlow::THREEDS_REDIRECT) {
            return (string)__('For Adyen cards, select Redirect 3D Secure 2 as the authentication flow.');
        }
        if ($this->config->getAdyenCcConfigData('enable_installments', $storeId)
            || $this->config->isClickToPayEnabled($storeId) || $this->config->getPWAOriginUrl($storeId)) {
            return (string)__('Use standard checkout for Adyen installments, Click to Pay or a custom PWA origin.');
        }
        return null;
    }

    public function supports(Quote $quote, string $code): bool
    {
        return $this->context($quote, $code) !== null;
    }

    public function start(Quote $quote, string $code): array
    {
        $context = $this->context($quote, $code);
        if ($context === null) {
            throw new LocalizedException(__('Card payment is unavailable. Choose another payment method.'));
        }
        return ['public' => $context['public'], 'private' => $context];
    }

    public function continuation(Quote $quote, string $code): array
    {
        return $this->handoff->prepare($quote, $code);
    }

    public function additionalData(Quote $quote, string $code, array $private, array $input): array
    {
        $context = $this->context($quote, $code);
        if ($context === null || $context !== $private) {
            throw new LocalizedException(__('The order or payment settings changed. Review your order again.'));
        }
        if (array_diff(array_keys($input), self::INPUT_FIELDS)) {
            throw $this->invalid();
        }

        $method = ['type' => 'scheme'];
        foreach (self::ENCRYPTED_FIELDS as $field) {
            $value = $input[$field] ?? null;
            if (!is_string($value) || !$this->isEncrypted($value)) {
                throw $this->invalid();
            }
            $method[$field] = $value;
        }

        $data = ['frontendType' => 'default'];
        if (array_key_exists('brand', $input)) {
            if (!in_array($input['brand'], $context['public']['brands'], true)) {
                throw $this->invalid();
            }
            $method['brand'] = $input['brand'];
            $data['cc_type'] = $input['brand'];
        }
        if (array_key_exists('holderName', $input)) {
            $name = $input['holderName'];
            if (!$context['public']['hasHolderName'] || !is_string($name) || strlen($name) > 280
                || !preg_match('/\A[\p{L}\p{M}\p{Zs}.\'’\-\x{2010}-\x{2011}]{1,70}\z/u', $name)
                || !preg_match('/\p{L}/u', $name)
            ) {
                throw $this->invalid();
            }
            $method['holderName'] = trim($name);
        } elseif ($context['public']['holderNameRequired']) {
            throw $this->invalid();
        }

        $data['stateData'] = json_encode([
            'paymentMethod' => $method,
            'browserInfo' => $this->browserInfo($input['browserInfo'] ?? null),
            'channel' => 'web',
            'storePaymentMethod' => false,
        ], JSON_THROW_ON_ERROR);
        return $data;
    }

    private function context(Quote $quote, string $code): ?array
    {
        $storeId = (int)$quote->getStoreId();
        if (!$this->available($code, $storeId) || !$this->settings->supports($quote, $code)) {
            return null;
        }
        $method = $this->settings->findMethod($quote, $code);
        if (($method['type'] ?? null) !== 'scheme' || !is_array($method['brands'] ?? null)) {
            return null;
        }
        $brands = array_values(array_filter($method['brands'], static fn ($brand): bool =>
            is_string($brand) && preg_match('/\A[a-z0-9_-]{1,32}\z/', $brand) === 1));
        $environment = $this->adyen->getCheckoutEnvironment($storeId);
        $mode = $environment === 'test' ? 'test' : 'live';
        $clientKey = $this->config->getClientKey($mode, $storeId);
        $country = (string)$quote->getBillingAddress()->getCountryId();
        $usesBase = $this->config->getChargedCurrency($storeId) === ChargedCurrency::BASE;
        $currency = $usesBase ? $quote->getBaseCurrencyCode() : $quote->getQuoteCurrencyCode();
        $total = (float)($usesBase ? $quote->getBaseGrandTotal() : $quote->getGrandTotal());
        if (!$brands || !in_array($environment, self::ENVIRONMENTS, true)
            || !is_string($clientKey) || !preg_match('/\A' . $mode . '_[a-zA-Z0-9]{16,128}\z/', $clientKey)
            || !preg_match('/\A[A-Z]{2}\z/', $country)
            || !is_string($currency) || !preg_match('/\A[A-Z]{3}\z/', $currency)
            || !is_finite($total) || $total <= 0
            || ($country === 'BR' && $quote->getQuoteCurrencyCode() === 'BRL')
        ) {
            return null;
        }
        $amount = $this->adyen->formatAmount($total, $currency);
        if ($amount <= 0 || $amount > 9007199254740991) {
            return null;
        }

        $hasHolderName = (bool)$this->config->getHasHolderName($storeId);
        return [
            'quoteId' => (int)$quote->getId(),
            'storeId' => $storeId,
            'merchantAccount' => $this->config->getMerchantAccount($storeId),
            'public' => [
                'clientKey' => $clientKey,
                'environment' => $environment,
                'locale' => str_replace('_', '-', $this->locale->getLocale()),
                'countryCode' => $country,
                'amount' => ['currency' => $currency, 'value' => $amount],
                'brands' => $brands,
                'hasHolderName' => $hasHolderName,
                'holderNameRequired' => $hasHolderName && (bool)$this->config->getHolderNameRequired($storeId),
            ],
        ];
    }

    private function isEncrypted(string $value): bool
    {
        if (strlen($value) > 4096) {
            return false;
        }
        // Adyen Secured Fields can return compact JWE or the prefixed Adyen CSE format.
        return preg_match('/\AeyJ[A-Za-z0-9_-]{13,253}\.[A-Za-z0-9_-]{128,1024}\.'
            . '[A-Za-z0-9_-]{12,64}\.[A-Za-z0-9_-]{12,2048}\.[A-Za-z0-9_-]{16,128}\z/', $value) === 1
            || preg_match('/\Aadyenjs_[0-9]+_[0-9]+_[0-9]+\$[A-Za-z0-9+\/=]{128,1024}'
                . '\$[A-Za-z0-9+\/=]{24,2048}\z/', $value) === 1;
    }

    private function browserInfo(mixed $value): array
    {
        $browser = is_string($value) && strlen($value) <= 512 ? json_decode($value, true, 2) : null;
        $ranges = [
            'colorDepth' => [1, 64],
            'screenHeight' => [1, 50000],
            'screenWidth' => [1, 50000],
            'timeZoneOffset' => [-840, 840],
        ];
        if (!is_array($browser) || count($browser) !== count($ranges) + 1
            || !is_string($browser['language'] ?? null)
            || !preg_match('/\A[a-zA-Z]{2,8}(?:-[a-zA-Z0-9]{1,8}){0,5}\z/', $browser['language'])
        ) {
            throw $this->invalid();
        }
        foreach ($ranges as $key => [$min, $max]) {
            if (!is_int($browser[$key] ?? null) || $browser[$key] < $min || $browser[$key] > $max) {
                throw $this->invalid();
            }
        }
        // The native BrowserInfoDataBuilder sets the Accept and User-Agent headers from the request.
        return $browser + ['javaEnabled' => false, 'javaScriptEnabled' => true];
    }

    private function invalid(): LocalizedException
    {
        return new LocalizedException(__('We could not verify the card details. Review your order and try again.'));
    }
}
