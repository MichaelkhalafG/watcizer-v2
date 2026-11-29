<?php

use App\Domain\Access\Navigation;
use App\Domain\Access\Role;
use App\Domain\Access\Roles;
use App\Domain\Shipping\FreeShipping;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Tests\Support\Staff;
use Tests\Support\T;

use function Pest\Laravel\actingAs;

/*
 * THE DEVELOPER ROLE (the Christmas release, 2026-11-29).
 *
 * Everything an administrator can do, plus three pages only it can open: Seasons (new), Storefronts and Payment methods
 * (an administrator's until this release). Proven on the SERVER: an administrator's and a data-entry session are driven
 * at every moved route and answered 403, as a page request, as an Inertia visit and as JSON. The role is never granted
 * or removed from the dashboard; `manage:role` is the one door, and it needs no developer to exist.
 */

/** the route-name prefixes that are the developer's alone */
const DEV_PREFIXES = ['manage.storefronts.', 'manage.payments.', 'manage.seasons.'];

/**
 * Every developer-only route as [verb, address, name], its segments filled (storefront 1, row 1, the card badge).
 *
 * @return list<array{0: string, 1: string, 2: string}>
 */
function devRoutes(): array
{
    $out = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $name = (string) $route->getName();
        $ours = false;
        foreach (DEV_PREFIXES as $prefix) {
            $ours = $ours || str_starts_with($name, $prefix);
        }
        if (! $ours) {
            continue;
        }
        $uri = '/'.strtr($route->uri(), [
            '{storefront}' => '1', '{provider}' => '1',
            '{method}' => str_contains($route->uri(), 'badges') ? 'card' : '1',
        ]);
        foreach ($route->methods() as $verb) {
            if (is_string($verb) && $verb !== 'HEAD') {
                $out[] = [$verb, $uri, $name];
            }
        }
    }

    return $out;
}

it('counts the developer-only routes: the Storefronts page, the Payment methods page and the Seasons page', function () {
    $names = array_map(fn (array $r): string => $r[2], devRoutes());
    sort($names);
    expect($names)->toBe([
        'manage.payments.badges.update', 'manage.payments.index',
        'manage.payments.methods.destroy', 'manage.payments.methods.store', 'manage.payments.methods.update',
        'manage.payments.order',
        'manage.payments.providers.destroy', 'manage.payments.providers.store', 'manage.payments.providers.update',
        'manage.seasons.index', 'manage.seasons.update',
        'manage.storefronts.edit', 'manage.storefronts.index', 'manage.storefronts.update',
    ]);
    // and each one is gated on an ability no administrator holds
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $name = (string) $route->getName();
        if (in_array($name, $names, true)) {
            $can = array_values(array_filter($route->gatherMiddleware(), fn (mixed $m): bool => is_string($m) && str_starts_with($m, 'can:')));
            expect($can)->toHaveCount(1);
            expect(in_array(substr(T::str($can[0]), 4), Role::DEVELOPER_ONLY, true))->toBeTrue();
        }
    }
});

it('answers 403 to an administrator and to data-entry on every developer-only route: page, Inertia and JSON', function () {
    $routes = devRoutes();
    expect(count($routes))->toBeGreaterThanOrEqual(12);
    // an Inertia visit carries the page's asset version, or it is answered 409 before anything else
    $version = (string) app(HandleInertiaRequests::class)->version(Request::create('/manage'));
    foreach (['admin' => Staff::admin(), 'data-entry' => Staff::dataEntry()] as $who => $user) {
        foreach ($routes as [$verb, $uri]) {
            foreach ([[], ['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Requested-With' => 'XMLHttpRequest'], ['Accept' => 'application/json']] as $headers) {
                $server = [];
                foreach ($headers as $header => $value) {
                    $server['HTTP_'.strtoupper(str_replace('-', '_', $header))] = $value;
                }
                $status = actingAs($user)->call($verb, $uri, [], [], [], $server)->getStatusCode();
                if ($status !== 403) {
                    throw new RuntimeException("{$who} {$verb} {$uri} answered {$status}, not 403 (".json_encode($headers).')');
                }
            }
        }
    }
    expect(true)->toBeTrue();
});

it('opens every developer-only page to the developer, and never answers it 403', function () {
    $dev = Staff::developer();
    foreach (devRoutes() as [$verb, $uri]) {
        $status = actingAs($dev)->call($verb, $uri)->getStatusCode();
        if ($verb === 'GET') {
            expect($status)->toBe(200, "{$verb} {$uri}");
        } else {
            // an empty write: refused by validation or its row is not there, never by the permission
            expect(in_array($status, [302, 404, 422], true))->toBeTrue("{$verb} {$uri} answered {$status}");
        }
    }
});

it('gives the developer every administrator ability and the three of its own, and an administrator none of the three', function () {
    $roles = app(Roles::class);
    $dev = Staff::developer();
    foreach ([...Role::ABILITIES, ...Role::DEVELOPER_ONLY] as $ability) {
        expect($roles->can($dev, $ability))->toBeTrue("the developer should hold {$ability}");
        expect(actingAs($dev)->get('/manage')->getStatusCode())->toBe(200);
    }
    expect($roles->can($dev, Role::MANAGE_MEDIA_PRUNE))->toBeFalse()
        ->and(Role::DEVELOPER_ONLY)->toBe([Role::MANAGE_SEASONS, Role::MANAGE_STOREFRONT_SETUP, Role::MANAGE_PAYMENT_SETUP]);
    $admin = Staff::admin();
    foreach (Role::DEVELOPER_ONLY as $ability) {
        expect($roles->can($admin, $ability))->toBeFalse("an administrator must not hold {$ability}");
    }
    foreach (Role::ABILITIES as $ability) {
        expect($roles->can($admin, $ability))->toBeTrue("an administrator keeps {$ability}");
    }
    // none of the three is in the list Gate::before hands to an administrator; all three are in the restricted one
    expect(array_intersect(Role::DEVELOPER_ONLY, Role::ABILITIES))->toBe([])
        ->and(array_values(array_intersect(Role::RESTRICTED, Role::DEVELOPER_ONLY)))->toBe(Role::DEVELOPER_ONLY);
});

it('takes the two items out of an administrator\'s menu and keeps them in the developer\'s', function () {
    $keys = function (User $user): array {
        actingAs($user);
        $out = [];
        foreach (Navigation::for($user) as $group) {
            foreach ($group['items'] as $item) {
                $out[] = $item['key'];
            }
        }

        return $out;
    };
    $admin = $keys(Staff::admin());
    expect(in_array('storefronts', $admin, true))->toBeFalse()->and(in_array('payments', $admin, true))->toBeFalse();
    // what the team works with every day is still there
    foreach (['orders', 'products', 'shipping', 'pickup', 'reengagement', 'mailcampaigns', 'users', 'promotions'] as $kept) {
        expect(in_array($kept, $admin, true))->toBeTrue("an administrator keeps the {$kept} item");
    }
    $dev = $keys(Staff::developer());
    expect(in_array('storefronts', $dev, true))->toBeTrue()->and(in_array('payments', $dev, true))->toBeTrue();
    foreach ($admin as $key) {
        expect(in_array($key, $dev, true))->toBeTrue("the developer has the administrator's {$key} item");
    }
});

it('leaves an administrator the shop pages that shared the old permission, and the money work on orders', function () {
    $admin = Staff::admin();
    foreach (['/manage/storefronts/1/pickup', '/manage/storefronts/1/reengagement', '/manage/storefronts/1/mail-campaigns', '/manage/shipping', '/manage/orders'] as $uri) {
        expect(actingAs($admin)->get($uri)->getStatusCode())->toBe(200, $uri);
    }
    expect(actingAs($admin)->get('/manage/orders/export/settlement')->getStatusCode())->toBe(200);
});

it('lets an administrator change a shop\'s free-shipping threshold on the Shipping page, and nothing else of the shop', function () {
    $admin = Staff::admin();
    $settings = fn (): array => (array) json_decode(T::str(DB::table('storefronts')->where('id', 1)->value('settings')), true);
    $before = $settings();
    actingAs($admin)->put('/manage/shipping/free-over/1', ['free_shipping_over' => '7500'])->assertRedirect()->assertSessionHasNoErrors();
    expect(FreeShipping::threshold(1))->toBe(7500.0);
    $after = $settings();
    unset($before['shipping'], $after['shipping']);
    expect($after)->toBe($before);
    // empty switches it off; the other shop is untouched
    $other = FreeShipping::threshold(2);
    actingAs($admin)->put('/manage/shipping/free-over/1', ['free_shipping_over' => ''])->assertRedirect()->assertSessionHasNoErrors();
    expect(FreeShipping::threshold(1))->toBeNull()->and(FreeShipping::threshold(2))->toBe($other);
    actingAs($admin)->put('/manage/shipping/free-over/1', ['free_shipping_over' => '-5'])->assertSessionHasErrors('free_shipping_over');
    // the page shows it; data-entry reads it and cannot write it
    actingAs($admin)->get('/manage/shipping')->assertInertia(fn (AssertableInertia $page) => $page->has('free_shipping', 2)->where('free_shipping.0.editable', true));
    $entry = Staff::dataEntry();
    actingAs($entry)->get('/manage/shipping')->assertInertia(fn (AssertableInertia $page) => $page->where('free_shipping.0.editable', false));
    actingAs($entry)->put('/manage/shipping/free-over/1', ['free_shipping_over' => '1'])->assertForbidden();
    expect(FreeShipping::threshold(1))->toBeNull();
});

it('never grants or removes the developer role from the dashboard', function () {
    $target = Staff::customer();
    $email = T::str($target->getAttribute('email'));
    $rows = fn (): int => DB::table('core_user_roles')->where('role', Role::Developer->value)->count();
    foreach ([Staff::admin(), Staff::developer()] as $actor) {
        $before = $rows();
        actingAs($actor)->post('/manage/users/grants', ['email' => $email, 'role' => 'developer', 'storefront_id' => null])->assertSessionHasErrors('role');
        actingAs($actor)->post('/manage/users', ['first_name' => 'New', 'last_name' => 'Person', 'email' => 'new.person@example.invalid',
            'password' => 'a-long-test-password-1', 'password_confirmation' => 'a-long-test-password-1', 'role' => 'developer'])->assertSessionHasErrors('role');
        expect($rows())->toBe($before)->and(DB::table('users')->where('email', 'new.person@example.invalid')->exists())->toBeFalse();
    }
    // a developer grant cannot be removed there either: not by an administrator, not by the developer
    $dev = Staff::developer();
    $grant = T::int(DB::table('core_user_roles')->where('user_id', $dev->id)->where('role', Role::Developer->value)->value('id'));
    actingAs($dev)->delete('/manage/users/grants/'.$grant)->assertForbidden();
    $other = Staff::dataEntry();
    app(Roles::class)->assign($other, Role::Admin);
    app(Roles::class)->forget();
    actingAs($other)->delete('/manage/users/grants/'.$grant)->assertForbidden();
    expect(DB::table('core_user_roles')->where('id', $grant)->exists())->toBeTrue();
    // and the form offers only the two roles it always did
    actingAs($dev)->get('/manage/users')->assertInertia(fn (AssertableInertia $page) => $page->has('roles', 2)->where('roles.0.value', 'data_entry')->where('roles.1.value', 'admin'));
});

it('grants and removes the developer role from the shell, with no developer existing, never scoped', function () {
    $user = Staff::customer();
    $email = T::str($user->getAttribute('email'));
    DB::table('core_user_roles')->where('role', Role::Developer->value)->delete();
    app(Roles::class)->forget();
    expect(DB::table('core_user_roles')->where('role', Role::Developer->value)->count())->toBe(0);

    expect(Artisan::call('manage:role', ['action' => 'grant', 'email' => 'nobody@example.invalid', 'role' => 'developer']))->toBe(2);
    expect(Artisan::call('manage:role', ['action' => 'grant', 'email' => $email, 'role' => 'developer', '--storefront' => '1']))->toBe(2);
    expect(DB::table('core_user_roles')->where('role', Role::Developer->value)->count())->toBe(0);

    expect(Artisan::call('manage:role', ['action' => 'grant', 'email' => $email, 'role' => 'developer']))->toBe(0);
    $out = Artisan::output();
    expect(str_contains($out, 'granted developer to '.$email))->toBeTrue()->and(str_contains($out, 'on ALL storefronts'))->toBeTrue()
        ->and(str_contains($out, Role::MANAGE_SEASONS))->toBeTrue();
    $row = DB::table('core_user_roles')->where('user_id', $user->id)->where('role', Role::Developer->value)->first();
    expect($row)->not->toBeNull()->and(($row->storefront_id ?? null) === null)->toBeTrue();
    app(Roles::class)->forget();
    expect(actingAs($user)->get('/manage/storefronts')->getStatusCode())->toBe(200);
    // twice is one row
    expect(Artisan::call('manage:role', ['action' => 'grant', 'email' => $email, 'role' => 'developer']))->toBe(0);
    expect(DB::table('core_user_roles')->where('user_id', $user->id)->where('role', Role::Developer->value)->count())->toBe(1);
    expect(Artisan::call('manage:role', ['action' => 'list']))->toBe(0);
    expect(str_contains(Artisan::output(), 'developer'))->toBeTrue();

    expect(Artisan::call('manage:role', ['action' => 'revoke', 'email' => $email, 'role' => 'developer']))->toBe(0);
    expect(DB::table('core_user_roles')->where('user_id', $user->id)->where('role', Role::Developer->value)->count())->toBe(0);
    app(Roles::class)->forget();
    expect(actingAs($user)->get('/manage/storefronts')->getStatusCode())->toBe(403);

    expect(fn () => app(Roles::class)->assign($user, Role::Developer, 1))->toThrow(InvalidArgumentException::class);
});
