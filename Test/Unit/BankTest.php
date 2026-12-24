<?php
declare(strict_types=1);

namespace KramKit\CheckoutAdyen\Test\Unit;

use KramKit\CheckoutAdyen\Model\Bank;
use KramKit\CheckoutAdyen\Model\Handoff;
use KramKit\CheckoutAdyen\Model\Settings;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Payment;
use PHPUnit\Framework\TestCase;

class BankTest extends TestCase
{
    public function testOnlyMethodsThatNeedNoBrowserSelectionCanProceed(): void
    {
        $quote = $this->createStub(Quote::class);
        $settings = $this->createStub(Settings::class);
        $settings->method('supports')->willReturn(true);
        $settings->method('findMethod')->willReturn(null, ['issuers' => ['bank']], ['details' => ['field']], ['type' => 'ideal']);
        $bank = new Bank($settings, $this->createStub(Handoff::class));
        self::assertFalse($bank->supports($quote, 'adyen_ideal'));
        self::assertFalse($bank->supports($quote, 'adyen_ideal'));
        self::assertFalse($bank->supports($quote, 'adyen_ideal'));
        self::assertTrue($bank->supports($quote, 'adyen_ideal'));
        self::assertFalse($bank->supports($quote, 'adyen_unknown'));
    }

    public function testOnlyTheSelectedBankCanGenerateOrderData(): void
    {
        $bank = new Bank($this->createStub(Settings::class), $this->createStub(Handoff::class));
        foreach (['ideal', 'trustly', 'twint'] as $name) {
            $payment = $this->createStub(Payment::class);
            $payment->method('getMethod')->willReturn('adyen_' . $name);
            $quote = $this->createStub(Quote::class);
            $quote->method('getPayment')->willReturn($payment);
            $data = $bank->orderData($quote, 'adyen_' . $name);
            self::assertSame(['stateData'], array_keys($data));
            self::assertSame([
                'paymentMethod' => ['type' => $name], 'channel' => 'Web', 'storePaymentMethod' => false,
            ], json_decode($data['stateData'], true));
        }
        $this->expectException(LocalizedException::class);
        $bank->orderData($quote, 'adyen_ideal');
    }
}
