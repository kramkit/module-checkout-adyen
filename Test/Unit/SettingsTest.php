<?php
declare(strict_types=1);

namespace KramKit\CheckoutAdyen\Test\Unit;

use Adyen\Payment\Helper\PaymentMethods;
use KramKit\CheckoutAdyen\Model\Settings;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Module\Manager;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\TestCase;

class SettingsTest extends TestCase
{
    public function testWebhookChecksAreLocalAndScopedToTheActiveEnvironment(): void
    {
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('isSetFlag')->willReturnCallback(static fn ($path, $level, $store): bool =>
            $path !== 'payment/adyen_abstract/demo_mode' || $store !== 4);
        $reads = [];
        $scope->method('getValue')->willReturnCallback(
            static function ($path, $level, $store) use (&$reads): string {
                self::assertSame(ScopeInterface::SCOPE_STORE, $level);
                $name = basename($path);
                if (str_starts_with($name, 'notification_')) {
                    $reads[$store][] = $name;
                }
                return match ($name) {
                    'payment_return_url' => '',
                    'notification_username' => $store === 2 ? '' : 'configured',
                    'notification_password' => $store === 3 ? ' ' : 'configured',
                    'notification_hmac_key_test' => $store === 5 ? '' : 'configured',
                    'notification_hmac_key_live' => '',
                    default => 'configured',
                };
            }
        );
        $modules = $this->createStub(Manager::class);
        $modules->method('isEnabled')->willReturn(true);
        $methods = $this->createMock(PaymentMethods::class);
        $methods->expects(self::never())->method('getApiResponse');
        $settings = new Settings($scope, $modules, $this->createStub(DeploymentConfig::class), $methods);

        self::assertTrue($settings->available('adyen_cc', 1));
        self::assertTrue($settings->available('adyen_ideal', 1));
        self::assertCount(3, $reads[1]);
        foreach ([2, 3, 4, 5] as $store) {
            self::assertFalse($settings->available('adyen_cc', $store));
            self::assertStringContainsString('webhook', $settings->setupHelp($store));
        }
        self::assertContains('notification_hmac_key_live', $reads[4]);
        self::assertNotContains('notification_hmac_key_test', $reads[4]);
        self::assertContains('notification_hmac_key_test', $reads[5]);
        self::assertNotContains('notification_hmac_key_live', $reads[5]);
    }
}
