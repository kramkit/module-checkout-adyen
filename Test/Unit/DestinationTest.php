<?php
declare(strict_types=1);

namespace KramKit\CheckoutAdyen\Test\Unit;

use Adyen\Payment\Helper\PaymentResponseHandler;
use KramKit\CheckoutAdyen\Model\CardChallenge;
use KramKit\CheckoutAdyen\Model\Destination;
use PHPUnit\Framework\TestCase;

class DestinationTest extends TestCase
{
    private const TEST_URL = 'https://checkoutshopper-test.adyen.com/checkoutshopper/redirect?ref=a';
    private const LIVE_URL = 'https://checkoutshopper-live-us.adyen.com/checkoutshopper/redirect';

    public function testRedirectMustMatchTheServerEnvironment(): void
    {
        $resolver = new Destination();
        self::assertSame(self::TEST_URL, $resolver->resolve($this->redirect(self::TEST_URL), true));
        self::assertSame(self::LIVE_URL, $resolver->resolve($this->redirect(self::LIVE_URL), false));
        self::assertNull($resolver->resolve($this->redirect(self::TEST_URL), false));
        self::assertNull($resolver->resolve($this->redirect(self::LIVE_URL), true));
    }

    public function testInvalidUrlsAndUnsupportedGetPayloadsAreRejected(): void
    {
        $resolver = new Destination();
        foreach ([
            'https://checkoutshopper-test.adyen.com.invalid/checkoutshopper/redirect',
            'https://example.invalid@checkoutshopper-test.adyen.com/hpp/start',
            'https://checkoutshopper-test.adyen.com:444/hpp/start',
            'https://checkoutshopper-test.adyen.com/other',
            'https://checkoutshopper-test.adyen.com/hpp/../other',
            'https://checkoutshopper-test.adyen.com/hpp/%2e%2e/other',
            'http://checkoutshopper-test.adyen.com/hpp/start',
            self::TEST_URL . '%0a',
        ] as $url) {
            self::assertNull($resolver->resolve($this->redirect($url), true));
        }
        foreach (['method' => 'POST', 'type' => 'threeDS2', 'data' => ['a' => 'b']] as $key => $value) {
            $data = $this->redirect(self::TEST_URL);
            $data['action'][$key] = $value;
            self::assertNull($resolver->resolve($data, true));
        }
    }

    public function testNativeThreeDSPostIsLimitedToCardAuthentication(): void
    {
        $handler = (new \ReflectionClass(PaymentResponseHandler::class))->newInstanceWithoutConstructor();
        $resolver = new Destination();
        $url = 'https://checkoutshopper-test.adyen.com/checkoutshopper/threeDS/checkoutRedirect/reference';
        $fields = ['MD' => 'bWVyY2hhbnQ=', 'PaReq' => 'Q2hhbGxlbmdl+/=='];
        $action = [
            'type' => 'redirect', 'method' => 'POST', 'url' => $url, 'data' => $fields, 'paymentMethodType' => 'scheme',
        ];
        $response = $handler->formatPaymentResponse('RedirectShopper', $action);
        $challenge = $resolver->resolve($response, true, 'adyen_cc');
        self::assertInstanceOf(CardChallenge::class, $challenge);
        self::assertSame($url, $challenge->url);
        self::assertSame($fields['MD'], $challenge->md);
        self::assertSame($fields['PaReq'], $challenge->paReq);
        self::assertNull($resolver->resolve($response, false, 'adyen_cc'));
        self::assertNull($resolver->resolve($response, true, 'adyen_twint'));
        self::assertNull($resolver->resolve($response, true));
        foreach ([
            ['url' => self::TEST_URL],
            ['url' => $url . '#fragment'],
            ['url' => $url . '/%2e%2e/other'],
            ['url' => str_replace('adyen.com', 'adyen.com.invalid', $url)],
            ['method' => 'GET'],
            ['paymentMethodType' => 'ideal'],
            ['data' => $fields + ['returnUrl' => 'https://example.invalid']],
            ['data' => ['MD' => 'x']],
            ['data' => ['MD' => 'x', 'PaReq' => []]],
            ['data' => ['MD' => '"', 'PaReq' => 'x']],
            ['data' => ['MD' => 'x', 'PaReq' => str_repeat('x', 65537)]],
        ] as $override) {
            $response['action'] = $override + $action;
            self::assertNull($resolver->resolve($response, true, 'adyen_cc'));
        }
        foreach (['Refused', 'Cancelled', 'Pending', 'ChallengeShopper', 'Error'] as $result) {
            self::assertNull($resolver->resolve($handler->formatPaymentResponse($result, $action), true, 'adyen_cc'));
        }
        self::assertSame(
            Destination::SUCCESS,
            $resolver->resolve($handler->formatPaymentResponse('Authorised'), true, 'adyen_cc')
        );
    }

    public function testFinalResponseCannotHideAnUnfinishedActionOrRefusal(): void
    {
        $resolver = new Destination();
        foreach (['Authorised', 'Received'] as $result) {
            $data = ['resultCode' => $result, 'isFinal' => true];
            self::assertSame(Destination::SUCCESS, $resolver->resolve($data, true));
            self::assertNull($resolver->resolve($data + ['action' => ['type' => 'redirect']], true));
        }
        foreach (['Pending', 'Refused', 'Error', 'Cancelled', 'RedirectShopper', ''] as $value) {
            self::assertNull($resolver->resolve(['resultCode' => $value, 'isFinal' => true], false));
        }
    }

    private function redirect(string $url): array
    {
        return [
            'resultCode' => 'RedirectShopper',
            'isFinal' => false,
            'action' => ['type' => 'redirect', 'method' => 'GET', 'url' => $url],
        ];
    }
}
