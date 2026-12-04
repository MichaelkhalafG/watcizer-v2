<?php

use App\Http\Middleware\ManageHeaders;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\get;

/*
 * ── The dashboard's pages cannot be framed by another site (the check-up of 2026-12-05) ─────────
 */

it('sends the dashboard headers on the sign-in page, a guest included', function () {
    $response = get('/manage/login');

    $response->assertOk();
    $sent = [];
    foreach (array_keys(ManageHeaders::HEADERS) as $name) {
        $sent[$name] = $response->headers->get($name);
    }
    expect($sent)->toBe(ManageHeaders::HEADERS);
});

// (A guest's redirect to the sign-in page is written by the exception handler after the route's middleware has
// unwound: it carries no page to frame, and no header from here.)

it('is on every /manage route and on no other', function () {
    $with = $without = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        /** @var RoutingRoute $route */
        $has = in_array(ManageHeaders::class, $route->gatherMiddleware(), true);
        $manage = $route->uri() === 'manage' || str_starts_with($route->uri(), 'manage/');
        if ($manage && ! $has) {
            $without[] = $route->uri();
        }
        if (! $manage && $has) {
            $with[] = $route->uri();
        }
    }

    expect($without)->toBe([])->and($with)->toBe([]);
});

it('leaves the shops and the Elegance page as they were', function () {
    expect(get('/api/v2/watchizer/cache-stamp')->headers->get('X-Frame-Options'))->toBeNull()
        ->and(get('/')->headers->get('X-Frame-Options'))->toBe('DENY');
});
