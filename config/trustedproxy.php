<?php

declare(strict_types=1);

/*
 * Read by Laravel's TrustProxies middleware (config('trustedproxy.proxies')).
 *
 * Production runs `php artisan serve` behind Nginx on the same host, which connects from 127.0.0.1 and
 * sends X-Forwarded-Proto. Trusting only that address keeps redirects (e.g. to /login) on HTTPS without
 * trusting forwarded headers from anyone else. Override with TRUSTED_PROXIES (comma-separated IPs/CIDRs).
 */
return [
    'proxies' => env('TRUSTED_PROXIES', '127.0.0.1'),
];
