<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Pages;

use Illuminate\Cookie\Middleware\EncryptCookies;

/**
 * Whether the person's window is as narrow as a phone. Only the browser knows, so a small script on
 * the admin's screens keeps the answer in a cookie, written again on every screen. It lasts a year,
 * because a phone forgets a cookie without an end long before the person is signed out. Without the
 * cookie the window counts as wide.
 */
final class NarrowScreen
{
    public const string COOKIE = 'capell_narrow_screen';

    /** The first width, in pixels, that is not narrow. */
    public const int WIDE_FROM = 768;

    public static function isCurrent(): bool
    {
        return request()->cookies->get(self::COOKIE) === '1';
    }

    /** The script writes the cookie as plain text, which Laravel would otherwise drop as unreadable. */
    public static function exemptFromEncryption(): void
    {
        /** @var class-string $middleware */
        $middleware = EncryptCookies::class;

        if (class_exists($middleware) && method_exists($middleware, 'except')) {
            $middleware::except([self::COOKIE]);
        }
    }
}
