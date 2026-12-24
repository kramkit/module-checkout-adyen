<?php
declare(strict_types=1);

namespace KramKit\CheckoutAdyen\Model;

class Destination
{
    public const SUCCESS = 'checkout/onepage/success';

    public function resolve(array $response, bool $test, string $method = ''): string|CardChallenge|null
    {
        $code = $response['resultCode'] ?? '';
        if (($response['isFinal'] ?? null) === true && in_array($code, ['Authorised', 'Received'], true)
            && empty($response['action'])) {
            return self::SUCCESS;
        }
        $action = $response['action'] ?? null;
        if ($code !== 'RedirectShopper' || ($response['isFinal'] ?? null) !== false || !is_array($action)
            || ($action['type'] ?? null) !== 'redirect') {
            return null;
        }

        $url = $action['url'] ?? null;
        if (!is_string($url) || !$this->trustedUrl($url, $test)) {
            return null;
        }
        if (($action['method'] ?? null) === 'GET') {
            return empty($action['data']) ? $url : null;
        }

        $data = $action['data'] ?? null;
        $path = (string)parse_url($url, PHP_URL_PATH);
        if ($method !== 'adyen_cc' || ($action['method'] ?? null) !== 'POST'
            || ($action['paymentMethodType'] ?? null) !== 'scheme'
            || !str_starts_with(strtolower((string)parse_url($url, PHP_URL_HOST)), 'checkoutshopper-')
            || (!str_starts_with($path, '/checkoutshopper/threeDS/checkoutRedirect/')
                && $path !== '/checkoutshopper/identifyShopper.shtml')
            || !is_array($data) || count($data) !== 2
            || !$this->validField($data['MD'] ?? null) || !$this->validField($data['PaReq'] ?? null)) {
            return null;
        }

        return new CardChallenge($url, $data['MD'], $data['PaReq']);
    }

    private function validField(mixed $value): bool
    {
        return is_string($value) && $value !== '' && strlen($value) <= 65536
            && preg_match('~\A[A-Za-z0-9+/_=-]+\z~', $value) === 1;
    }

    private function trustedUrl(string $url, bool $test): bool
    {
        if (strlen($url) > 8192 || preg_match('/[\x00-\x20\x7f\\\\]|%0[ad]/i', $url)
            || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        $expected = $test ? ['checkoutshopper-test.adyen.com', 'test.adyen.com'] : [
            'checkoutshopper-live.adyen.com', 'checkoutshopper-live-us.adyen.com',
            'checkoutshopper-live-au.adyen.com', 'checkoutshopper-live-in.adyen.com',
            'checkoutshopper-live-nea.adyen.com', 'live.adyen.com',
        ];
        $path = $parts['path'] ?? '';
        return ($parts['scheme'] ?? '') === 'https' && in_array($host, $expected, true)
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment'])
            && ($parts['port'] ?? 443) === 443
            && !preg_match('~(?:^|/)\.{1,2}(?:/|$)|%2f|%5c|[\x00-\x20\x7f\\\\]~i', rawurldecode($path))
            && (str_starts_with($path, '/checkoutshopper/') || str_starts_with($path, '/hpp/'));
    }
}
