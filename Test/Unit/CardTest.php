<?php
declare(strict_types=1);

namespace KramKit\CheckoutAdyen\Test\Unit;

use Adyen\Payment\Gateway\Request\CheckoutDataBuilder;
use Adyen\Payment\Gateway\Request\ReturnUrlDataBuilder;
use Adyen\Payment\Helper\Config;
use Adyen\Payment\Helper\Data;
use Adyen\Payment\Helper\PaymentMethods;
use Adyen\Payment\Helper\ReturnUrlHelper;
use Adyen\Payment\Helper\StateData;
use Adyen\Payment\Helper\Util\CheckoutStateDataValidator;
use KramKit\CheckoutAdyen\Model\Card;
use KramKit\CheckoutAdyen\Model\Handoff;
use KramKit\CheckoutAdyen\Model\Settings;
use Magento\Backend\Helper\Data as Backend;
use Magento\Catalog\Helper\Image;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\UrlInterface;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Payment\Model\MethodInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Sales\Model\Order;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CardTest extends TestCase
{
    private function fixture(string $flow = 'redirect', bool $nameRequired = false, ?Handoff $handoff = null): array
    {
        $settings = new class extends Settings {
            public function __construct()
            {
            }

            public function available(string $code, int $storeId): bool
            {
                return true;
            }

            public function supports(Quote $quote, string $code): bool
            {
                return true;
            }

            public function findMethod(Quote $quote, string $code): ?array
            {
                return ['type' => 'scheme', 'brands' => ['visa', 'mc']];
            }
        };
        $handoff ??= $this->createStub(Handoff::class);
        $config = $this->createStub(Config::class);
        $config->method('getAdyenCcConfigData')->willReturnMap([
            ['threeds_flow', 2, $flow],
            ['enable_installments', 2, false],
        ]);
        $config->method('getClientKey')->willReturn('test_abcdefgh1234567890');
        $config->method('getMerchantAccount')->willReturn('MerchantAccount');
        $config->method('getHasHolderName')->willReturn(true);
        $config->method('getHolderNameRequired')->willReturn($nameRequired);
        $adyen = $this->createStub(Data::class);
        $adyen->method('getCheckoutEnvironment')->willReturn('test');
        $adyen->method('formatAmount')->willReturn(2500);
        $locale = $this->createStub(ResolverInterface::class);
        $locale->method('getLocale')->willReturn('fr_FR');
        $quote = $this->createStub(Quote::class);
        $quote->method('getId')->willReturn(17);
        $quote->method('getStoreId')->willReturn(2);
        $billing = $this->createStub(Address::class);
        $billing->method('getCountryId')->willReturn('FR');
        $quote->method('getBillingAddress')->willReturn($billing);
        $quote->method('__call')->willReturnMap([['getGrandTotal', [], 25.00], ['getQuoteCurrencyCode', [], 'EUR']]);
        return [new Card($settings, $handoff, $config, $adyen, $locale), $quote, $handoff];
    }

    private static function input(): array
    {
        $jweShape = 'eyJ' . str_repeat('a', 35) . '.' . str_repeat('b', 172) . '.' . str_repeat('c', 16)
            . '.' . str_repeat('d', 49) . '.' . str_repeat('e', 22);
        return array_fill_keys([
            'encryptedCardNumber', 'encryptedExpiryMonth', 'encryptedExpiryYear', 'encryptedSecurityCode',
        ], $jweShape) + [
            'brand' => 'visa',
            'holderName' => 'É. Dvořák',
            'browserInfo' => '{"colorDepth":24,"screenHeight":1080,"screenWidth":1920,"timeZoneOffset":-60,"language":"fr-FR"}',
        ];
    }

    public function testOneTimeCardBuildsNativeStateData(): void
    {
        [$card, $quote] = $this->fixture('redirect', true);
        $start = $card->start($quote, 'adyen_cc');
        self::assertSame('fr-FR', $start['public']['locale']);
        self::assertSame(['currency' => 'EUR', 'value' => 2500], $start['public']['amount']);
        self::assertArrayNotHasKey('merchantAccount', $start['public']);
        self::assertArrayNotHasKey('quoteId', $start['public']);
        $input = self::input();
        $data = $card->additionalData($quote, 'adyen_cc', $start['private'], $input);
        $state = json_decode($data['stateData'], true, 8, JSON_THROW_ON_ERROR);
        self::assertSame('visa', $data['cc_type']);
        self::assertSame('scheme', $state['paymentMethod']['type']);
        self::assertSame($input['holderName'], $state['paymentMethod']['holderName']);
        self::assertSame($input['encryptedCardNumber'], $state['paymentMethod']['encryptedCardNumber']);
        self::assertSame('web', $state['channel']);
        self::assertSame(24, $state['browserInfo']['colorDepth']);
        self::assertFalse($state['storePaymentMethod']);
    }

    public function testNativeRequestPreservesCardAndBrowserDataAndUsesStoreReturn(): void
    {
        [$card, $quote] = $this->fixture('redirect', true);
        $approval = $card->start($quote, 'adyen_cc');
        $data = $card->additionalData($quote, 'adyen_cc', $approval['private'], self::input());
        $validator = new CheckoutStateDataValidator();
        $state = (new \ReflectionClass(StateData::class))->newInstanceWithoutConstructor();
        $state->setStateData($validator->getValidatedAdditionalData(
            json_decode($data['stateData'], true, flags: JSON_THROW_ON_ERROR)
        ), 17);

        $order = $this->createStub(Order::class);
        $order->method('getStoreId')->willReturn(2);
        $order->method('getQuoteId')->willReturn(17);
        $order->method('getIncrementId')->willReturn('000000017');
        $payment = $this->createStub(Order\Payment::class);
        $payment->method('getMethod')->willReturn('adyen_cc');
        $payment->method('getMethodInstance')->willReturn($this->createStub(MethodInterface::class));
        $payment->method('getOrder')->willReturn($order);
        $info = $this->createStub(PaymentDataObjectInterface::class);
        $info->method('getPayment')->willReturn($payment);
        $config = $this->createStub(Config::class);
        $config->method('getThreeDSFlow')->willReturnMap([[2, 'redirect']]);
        $builder = new CheckoutDataBuilder(
            $state, $config, $this->createStub(PaymentMethods::class), $this->createStub(Image::class), $validator
        );
        $body = $builder->build(['payment' => $info])['body'];
        self::assertSame('disabled', $body['authenticationData']['threeDSRequestData']['nativeThreeDS']);
        self::assertSame(self::input()['encryptedCardNumber'], $body['paymentMethod']['encryptedCardNumber']);
        self::assertSame('fr-FR', $body['browserInfo']['language']);
        self::assertFalse($body['storePaymentMethod']);

        $url = $this->createStub(UrlInterface::class);
        $url->method('getBaseUrl')->willReturn('https://store.example/en/');
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(2);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $helper = new ReturnUrlHelper($url, $this->createStub(State::class), $this->createStub(Backend::class), $config);
        $return = (new ReturnUrlDataBuilder($helper, $stores))->build(['payment' => $info]);
        self::assertSame(
            'https://store.example/en/adyen/return?merchantReference=000000017',
            $return['body']['returnUrl']
        );
    }

    public function testNativeChallengeIsUnavailable(): void
    {
        [$card, $quote] = $this->fixture('native');
        self::assertFalse($card->available('adyen_cc', 2));
        self::assertStringContainsString('3D Secure', $card->setupIssue('adyen_cc', 2));
        self::assertFalse($card->supports($quote, 'adyen_cc'));
        self::assertFalse($card->available('adyen_cc_vault', 2));
    }

    public function testChangedStoreOrQuoteCannotReuseApproval(): void
    {
        [$card, $quote] = $this->fixture();
        $private = $card->start($quote, 'adyen_cc')['private'];
        $private['quoteId']++;
        $this->expectException(LocalizedException::class);
        $card->additionalData($quote, 'adyen_cc', $private, self::input());
    }

    #[DataProvider('invalidFields')]
    public function testRejectsUnexpectedOrMalformedFields(string $field, mixed $value): void
    {
        [$card, $quote] = $this->fixture('redirect', true);
        $private = $card->start($quote, 'adyen_cc')['private'];
        $input = self::input();
        $input[$field] = $value;
        $this->expectException(LocalizedException::class);
        $card->additionalData($quote, 'adyen_cc', $private, $input);
    }

    public static function invalidFields(): array
    {
        return [
            'plaintext card number' => ['encryptedCardNumber', '1234567890123456'],
            'plaintext security code' => ['encryptedSecurityCode', '123'],
            'test prefix' => ['encryptedCardNumber', 'test_1234567890123456'],
            'unrecognized brand' => ['brand', 'other'],
            'stored card' => ['storedPaymentMethodId', 'TOKEN'],
            'installment' => ['installments', ['value' => 2]],
            'untrusted state data' => ['stateData', '{}'],
            'markup in name' => ['holderName', '<b>Shopper</b>'],
            'card number in name' => ['holderName', '1234 5678 9012 3456'],
            'control in name' => ['holderName', "Ana\nDoe"],
            'empty required name' => ['holderName', ''],
            'nested input' => ['encryptedExpiryYear', ['value']],
            'invalid browser details' => ['browserInfo', '{"language":"fr-FR"}'],
        ];
    }

    public function testContinuationDelegatesToNativeHandoff(): void
    {
        $handoff = $this->createMock(Handoff::class);
        [$card, $quote] = $this->fixture(handoff: $handoff);
        $result = ['route' => 'adyen/process/redirect', 'params' => []];
        $handoff->expects(self::once())->method('prepare')->with($quote, 'adyen_cc')->willReturn($result);
        self::assertSame($result, $card->continuation($quote, 'adyen_cc'));
    }
}
