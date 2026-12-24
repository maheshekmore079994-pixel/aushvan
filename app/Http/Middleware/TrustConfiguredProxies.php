<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies;

/**
 * Trusts the reverse proxies named in TRUSTED_PROXIES (comma-separated addresses or networks, or `*` when nginx is
 * the only thing in front), so that sign-in rate limits and the audit log see the visitor's address, not the proxy's.
 * Read from config rather than env so that `config:cache` on the server still applies it.
 */
class TrustConfiguredProxies extends TrustProxies
{
    protected function proxies()
    {
        $configured = trim((string) config('shop.trusted_proxies', ''));
        if ($configured === '') {
            return parent::proxies();
        }

        return $configured === '*' ? '*' : array_values(array_filter(array_map('trim', explode(',', $configured))));
    }
}
