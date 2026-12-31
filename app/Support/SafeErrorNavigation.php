<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Throwable;

final class SafeErrorNavigation
{
    public static function isRetrySafe(Request $request): bool
    {
        return $request->isMethodSafe() && ! self::isInternalLivewirePath($request->getPathInfo());
    }

    public static function retryUrl(Request $request): string
    {
        if (self::isRetrySafe($request)) {
            return $request->fullUrl();
        }

        return self::returnUrl($request);
    }

    public static function returnUrl(Request $request): string
    {
        $referer = trim((string) $request->headers->get('referer', ''));
        if ($referer !== '' && self::isSafeGetDestination($referer, $request)) {
            return $referer;
        }

        return self::dashboardUrl();
    }

    public static function dashboardUrl(): string
    {
        try {
            if (Route::has('dashboard')) {
                return route('dashboard');
            }
            if (Route::has('home')) {
                return route('home');
            }
        } catch (Throwable) {
            // Fall through to root path when routes are unavailable.
        }

        return '/';
    }

    private static function isInternalLivewirePath(string $path): bool
    {
        return (bool) preg_match('#^/livewire(?:-[^/]+)?(?:/|$)#i', $path);
    }

    private static function isSafeGetDestination(string $url, Request $request): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '/');

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return false;
        }

        if ($host !== strtolower($request->getHost())) {
            return false;
        }

        if (self::isInternalLivewirePath($path)) {
            return false;
        }

        if ($path === $request->getPathInfo() && $request->isMethodSafe()) {
            return false;
        }

        try {
            $router = app('router');
            if ($router->getRoutes()->count() > 0) {
                $router->getRoutes()->match(Request::create($url, 'GET'));
            }
        } catch (Throwable) {
            return false;
        }

        return true;
    }
}
