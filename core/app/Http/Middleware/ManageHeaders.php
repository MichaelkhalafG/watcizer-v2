<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The dashboard's response headers (2026-12-05, the check-up) - on the /manage routes only, the sign-in page included.
 *
 * Until now a dashboard page carried none: another site could draw it inside a frame and lay its own buttons over it
 * (clickjacking: an operator signed in on this browser clicks what looks like the other site's button and saves a
 * dashboard form). So: a dashboard page may be framed by the dashboard itself only (its own previews), the browser
 * never guesses a content type, and a link out of the dashboard tells the other site nothing about the page it came
 * from. No script policy here: the dashboard's bundle and Inertia's page data would need their own, measured, list.
 * A header a controller set itself is left as it set it.
 */
final class ManageHeaders
{
    public const HEADERS = [
        'X-Frame-Options' => 'SAMEORIGIN',
        'Content-Security-Policy' => "frame-ancestors 'self'",
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'same-origin',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);
        foreach (self::HEADERS as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }
}
