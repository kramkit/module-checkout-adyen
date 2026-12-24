<?php
declare(strict_types=1);

namespace KramKit\CheckoutAdyen\Test\Unit;

use Adyen\Payment\Api\Repository\AdyenNotificationRepositoryInterface;
use Adyen\Payment\Controller\Webhook\Index;
use Adyen\Payment\Helper\Config;
use Adyen\Payment\Helper\Data;
use Adyen\Payment\Helper\IpAddress;
use Adyen\Payment\Helper\Order as Orders;
use Adyen\Payment\Logger\AdyenLogger;
use Adyen\Payment\Model\Notification;
use Adyen\Payment\Model\NotificationFactory;
use Adyen\Payment\Model\ResourceModel\Notification as Storage;
use Adyen\Payment\Model\Webhook\StandardWebhookAcceptor;
use Adyen\Payment\Model\Webhook\TokenWebhookAcceptor;
use Adyen\Payment\Model\Webhook\WebhookAcceptorFactory;
use Adyen\Util\HmacSignature as Signer;
use Adyen\Webhook\Receiver\HmacSignature;
use Adyen\Webhook\Receiver\NotificationReceiver;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Framework\Model\Context as ModelContext;
use Magento\Framework\Registry;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Api\Data\OrderInterface;
use PHPUnit\Framework\TestCase;

/** Exercise Adyen's own receiver offline. The request, order lookup and persistence are local fixtures. */
class WebhookContractTest extends TestCase
{
    private string $key;
    private array $records = [];

    protected function setUp(): void
    {
        $this->key = bin2hex(random_bytes(32));
    }

    public function testAuthorisationAndCaptureAreDistinctAndReplayDoesNotSaveTwice(): void
    {
        $auth = $this->event('AUTHORISATION', 'AUTH-001');
        self::assertSame(202, $this->send($auth));
        self::assertSame(202, $this->send($auth));
        self::assertCount(1, $this->records);
        $capture = $this->event('CAPTURE', 'CAPTURE-002', 'AUTH-001');
        self::assertSame(202, $this->send($capture));
        self::assertCount(2, $this->records);
        [$first, $second] = array_values($this->records);
        self::assertSame('AUTHORISATION', $first->getEventCode());
        self::assertSame('CAPTURE', $second->getEventCode());
        self::assertSame($first->getPspreference(), $second->getOriginalReference());
        self::assertSame('000000071', $second->getMerchantReference());
        self::assertSame(2599, $second->getAmountValue());
        self::assertSame('EUR', $second->getAmountCurrency());
    }

    public function testDifferentEnvironmentBadAuthenticationAndChangedAmountAreNotStored(): void
    {
        $item = $this->event('AUTHORISATION', 'AUTH-003');
        self::assertSame(400, $this->send($item, 'true'));
        self::assertSame(401, $this->send($item, 'false', false));
        $item['amount']['value']++;
        self::assertSame(401, $this->send($item));
        self::assertSame([], $this->records);
    }

    private function event(string $kind, string $reference, string $original = ''): array
    {
        $item = [
            'merchantAccountCode' => 'StoreTest',
            'merchantReference' => '000000071',
            'pspReference' => $reference,
            'originalReference' => $original,
            'eventCode' => $kind,
            'success' => 'true',
            'paymentMethod' => 'visa',
            'amount' => ['currency' => 'EUR', 'value' => 2599],
        ];
        $item['additionalData']['hmacSignature'] = (new Signer())->calculateNotificationHMAC($this->key, $item);
        return $item;
    }

    private function send(array $item, string $live = 'false', bool $authenticated = true): int
    {
        $request = $this->createStub(Http::class);
        $request->method('getContent')->willReturn(json_encode([
            'live' => $live, 'notificationItems' => [['NotificationRequestItem' => $item]],
        ], JSON_THROW_ON_ERROR));
        $secret = bin2hex(random_bytes(16));
        $request->method('getServer')->willReturnCallback(static fn ($name) => match ($name) {
            'PHP_AUTH_USER' => 'payments',
            'PHP_AUTH_PW' => $authenticated ? $secret : null,
            default => null,
        });
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $config = $this->createStub(Config::class);
        $config->method('getNotificationsUsername')->willReturn('payments');
        $config->method('getNotificationsPassword')->willReturn($secret);
        $config->method('getNotificationsHmacKey')->willReturnMap([[3, $this->key]]);
        $config->method('isDemoMode')->willReturnMap([[3, true]]);
        $order = $this->createStub(OrderInterface::class);
        $order->method('getStoreId')->willReturn(3);
        $orders = $this->createStub(Orders::class);
        $orders->method('getOrderByIncrementId')->willReturnMap([['000000071', $order]]);
        $logger = $this->createStub(AdyenLogger::class);
        $storage = $this->createStub(Storage::class);
        $storage->method('getIdFieldName')->willReturn('entity_id');
        $storage->method('getNotification')->willReturnCallback(
            fn ($ref, $kind) => isset($this->records[$ref . $kind]) ? ['entity_id' => 1] : []
        );
        $factory = $this->createStub(NotificationFactory::class);
        $factory->method('create')->willReturn(new Notification(
            $this->createStub(ModelContext::class),
            $this->createStub(Registry::class),
            $storage,
            $this->createStub(Data::class),
            $storage
        ));
        $signature = new HmacSignature();
        $acceptor = new StandardWebhookAcceptor(
            $factory, $logger, $config, new NotificationReceiver($signature), $signature, new Json(), $orders
        );
        $repository = $this->createStub(AdyenNotificationRepositoryInterface::class);
        $repository->method('save')->willReturnCallback(function (Notification $event): Notification {
            $key = $event->getPspreference() . $event->getEventCode();
            self::assertArrayNotHasKey($key, $this->records);
            $this->records[$key] = $event;
            return $event->setId(count($this->records));
        });
        $ip = $this->createStub(IpAddress::class);
        $ip->method('isIpAddressValid')->willReturn(true);
        $status = 0;
        $result = $this->createStub(Raw::class);
        $result->method('setStatusHeader')->willReturnCallback(static function ($code) use (&$status, $result) {
            $status = $code;
            return $result;
        });
        $results = $this->createStub(ResultFactory::class);
        $results->method('create')->willReturn($result);
        $controller = new Index(
            $context, $logger, $config,
            new WebhookAcceptorFactory($acceptor, $this->createStub(TokenWebhookAcceptor::class)),
            $results, $repository, $ip, $this->createStub(RemoteAddress::class), $request
        );
        $controller->execute();
        return $status;
    }
}
