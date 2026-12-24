<?php
declare(strict_types=1);

namespace KramKit\CheckoutWorldline\Model;

class HostedUrl
{
    private const TEST_HOSTS = [
        'payment.direct.ecom.preprod.worldline-solutions.com',
        'payment.preprod.direct.worldline-solutions.com',
        'payment.preprod.anzworldline-solutions.com.au',
        'payment.preprod.payone.com',
    ];

    private const PRODUCTION_HOSTS = [
        'payment.direct.ecom.worldline-solutions.com',
        'payment.direct.worldline-solutions.com',
        'payment.anzworldline-solutions.com.au',
        'payment.payone.com',
    ];

    public function isAllowed(string $url, bool $production): bool
    {
        if ($url === '' || strlen($url) > 4096 || str_contains($url, '\\')
            || preg_match('/[\x00-\x20\x7f]|%0[ad]/i', $url)
            || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parts = parse_url($url);
        return is_array($parts)
            && strtolower($parts['scheme'] ?? '') === 'https'
            && isset($parts['host'])
            && in_array(strtolower($parts['host']), $production ? self::PRODUCTION_HOSTS : self::TEST_HOSTS, true)
            && ($parts['port'] ?? 443) === 443
            && !isset($parts['user'])
            && !isset($parts['pass'])
            && str_starts_with($parts['path'] ?? '', '/hostedcheckout/');
    }
}
