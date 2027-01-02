<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Modes\Modes;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * TESTING MODE at the shops' API (2026-12-04, App\Domain\Modes\Modes). While it is on, every request that is not a
 * read is answered here, before a controller, a session or a query: 503, `testing_mode`, a short message in both
 * languages, and no-store so neither the CDN nor a browser keeps it. Reads pass untouched: the shops browse as always.
 *
 * NEVER closed, in any mode: the payment providers' callbacks. A payment that was started before the switch must be
 * recorded when its provider reports it.
 *
 * With no mode on this costs one `is_file` on a path that does not exist.
 */
final class ApiModeGate
{
    /** @var list<string> */
    private const READS = ['GET', 'HEAD', 'OPTIONS'];

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        // a read passes, except the ONE read that starts a sign-in (with Google): sign-in is closed like sign-up
        $read = in_array($request->getMethod(), self::READS, true) && ! $request->is('api/auth/*/redirect');
        if ($read || ! Modes::on(Modes::TESTING) || self::isCallback($request)) {
            return $next($request);
        }

        return response()->json([
            'success' => false,
            'code' => Modes::TESTING_CODE,
            'message' => self::MESSAGES['en'],
            'messages' => self::MESSAGES,
        ], 503, [
            'Cache-Control' => 'no-store, private',
            'Retry-After' => '120',
        ], JSON_UNESCAPED_UNICODE);
    }

    /** @var array{ar: string, en: string} */
    public const MESSAGES = [
        'ar' => 'نُحدّث المتجر الآن لبضع دقائق. يمكنك متابعة التصفح، وسيعود الطلب والحساب بعد قليل.',
        'en' => 'We are updating the shop for a few minutes. You can keep browsing; ordering and accounts will be back shortly.',
    ];

    private static function isCallback(Request $request): bool
    {
        return $request->is('api/pay/*/callback', 'api/pay/*/*/callback', 'api/pay/*/*/return/*', 'api/callback_payment');
    }
}
