<?php

use App\Console\Commands\CoreChecksumCommand;
use App\Domain\Access\UserWriteGuard;
use App\Domain\Access\UserWrites;
use App\Models\User;
use App\Transform\LegacySource;
use Dotenv\Dotenv;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\Staff;
use Tests\Support\T;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;

/*
 * Dashboard sign-in against the SHARED `users` table.
 *
 * The interesting assertions here are not "login works" — they are the three things that must NOT
 * happen, because `users` is a legacy table this application may not write (AGENTS §3): no
 * password re-hash, no remember_token, no last_login_at stamp. Each one is a framework default
 * that would have written the table silently.
 */

/**
 * A real account with a password we know, WITHOUT persisting one: the hash is written inside the
 * test's transaction and rolls back with it. Nothing here creates a user.
 */
function staffWithPassword(User $user, string $password = 'wave4a-test-password'): User
{
    // A hash the LEGACY app would have written. Core has no door for this and should not:
    // see UserWriteGuard::fixture().
    UserWriteGuard::fixture(fn () => DB::table('users')->where('id', $user->id)
        ->update(['password' => Hash::make($password)]));

    return $user->refresh();
}

beforeEach(fn () => RateLimiter::clear('manage-login|'.strtolower((string) Staff::admin()->email).'|127.0.0.1'));

it('shows the login screen to a guest', function () {
    get('/manage/login')->assertOk()->assertSee('lang="ar"', false)->assertSee('dir="rtl"', false);
});

it('signs a staff account in with its EXISTING legacy password hash', function () {
    // The point of the shared table: the hash the legacy app wrote is the hash core verifies.
    // `$2y$` bcrypt at cost 10 — exactly what production holds.
    $user = Staff::admin();
    UserWriteGuard::fixture(fn () => DB::table('users')->where('id', $user->id)->update([
        'password' => '$2y$10$'.substr(password_hash('legacy-secret', PASSWORD_BCRYPT, ['cost' => 10]), 7),
    ]));

    post('/manage/login', ['email' => $user->email, 'password' => 'legacy-secret'])
        ->assertRedirect('/manage');

    expect(auth()->check())->toBeTrue()->and(auth()->id())->toBe($user->id);
});

it('does NOT re-hash the password on login, which would write a legacy table', function () {
    $user = staffWithPassword(Staff::admin());
    $before = T::str(DB::table('users')->where('id', $user->id)->value('password'));

    post('/manage/login', ['email' => $user->email, 'password' => 'wave4a-test-password'])->assertRedirect('/manage');

    expect(T::str(DB::table('users')->where('id', $user->id)->value('password')))->toBe($before)
        ->and(config('hashing.rehash_on_login'))->toBeFalse();
});

it('leaves an EXISTING remember_token untouched through login AND logout', function () {
    // 🔴-1 (review 2026-09-11). The wave-4A version of this test NULLed the column first, which
    // walked into the one branch of `SessionGuard::logout()` that does not write:
    //
    //     if (! is_null($this->user) && ! empty($user->getRememberToken())) { cycleRememberToken(); }
    //
    // A real staff account HOLDS a token (the legacy app's remember-me sets one), so logout wrote
    // `users.remember_token` on a legacy table every single time. Start from a token, and assert
    // the whole session leaves it alone.
    $user = staffWithPassword(Staff::admin());
    $token = 'legacy-remember-token-'.str_repeat('a', 40);
    UserWriteGuard::fixture(fn () => DB::table('users')->where('id', $user->id)
        ->update(['remember_token' => $token, 'last_login_at' => null]));

    $legacyBefore = CoreChecksumCommand::compute(LegacySource::TABLES)['digest'];

    post('/manage/login', ['email' => $user->email, 'password' => 'wave4a-test-password', 'remember' => '1'])
        ->assertRedirect('/manage');
    get('/manage')->assertOk();
    post('/manage/logout')->assertRedirect('/manage/login');

    $row = DB::table('users')->where('id', $user->id)->first(['remember_token', 'last_login_at', 'updated_at']);
    expect($row?->remember_token)->toBe($token, 'logout cycled the remember token on a LEGACY table')
        ->and($row?->last_login_at)->toBeNull('core must not stamp a legacy column')
        // The digest is the acceptance test for this wave: a login/dashboard/logout round trip
        // must leave all 65 legacy tables byte-identical.
        ->and(CoreChecksumCommand::compute(LegacySource::TABLES)['digest'])->toBe($legacyBefore);
});

it('writes nothing even if someone later asks for remember-me explicitly', function () {
    // `Auth::login($user, remember: true)` is the mirror-image trapdoor:
    // `ensureRememberTokenIsSet()` cycles the token precisely when it is EMPTY. The model's
    // overrides make both branches unreachable, so a future caller cannot reopen the hole by
    // adding a checkbox.
    $user = Staff::admin();
    UserWriteGuard::fixture(fn () => DB::table('users')->where('id', $user->id)
        ->update(['remember_token' => null]));
    // Re-read: a model still holding a stale non-null token in memory would make the pre-fix
    // framework skip the cycling branch, and this test would pass for the wrong reason — the very
    // shape of mistake 🔴-1 was. Verified by hand: without the overrides this writes a 60-character
    // token; with them the column stays NULL.
    $user = User::query()->findOrFail($user->id);
    $legacyBefore = CoreChecksumCommand::compute(LegacySource::TABLES)['digest'];

    Auth::login($user, true);

    expect(DB::table('users')->where('id', $user->id)->value('remember_token'))->toBeNull()
        ->and(CoreChecksumCommand::compute(LegacySource::TABLES)['digest'])->toBe($legacyBefore);
});

it('reports no remember token to the framework, which is what makes both doors shut', function () {
    $user = Staff::admin();
    UserWriteGuard::fixture(fn () => DB::table('users')->where('id', $user->id)
        ->update(['remember_token' => 'whatever-is-in-there']));
    $fresh = User::query()->findOrFail($user->id);

    expect($fresh->getRememberToken())->toBeNull()
        ->and($fresh->getRememberTokenName())->toBe('')
        // …and setting one leaves the model CLEAN, so the provider's save() issues no UPDATE.
        ->and(tap($fresh, fn (User $u) => $u->setRememberToken('new-token'))->isDirty())->toBeFalse();
});

it('keeps the 65-table legacy digest identical across a full dashboard session', function () {
    // THE acceptance test for wave 4A: sign in, work, sign out — the legacy side does not move.
    // the developer: the storefront screens below are its alone since 2026-11-29
    $user = staffWithPassword(Staff::developer());
    UserWriteGuard::fixture(fn () => DB::table('users')->where('id', $user->id)
        ->update(['remember_token' => 'held-token-'.str_repeat('b', 30)]));

    $legacyBefore = CoreChecksumCommand::compute(LegacySource::TABLES)['digest'];

    post('/manage/login', ['email' => $user->email, 'password' => 'wave4a-test-password'])->assertRedirect('/manage');
    get('/manage')->assertOk();
    get('/manage/storefronts')->assertOk();
    get('/manage/storefronts/1/edit')->assertOk();
    post('/manage/logout')->assertRedirect('/manage/login');

    expect(CoreChecksumCommand::compute(LegacySource::TABLES)['digest'])->toBe($legacyBefore);
});

it('has no route that could reach the password BROKER, which writes users.password unguarded', function () {
    /*
     * `password_reset_tokens` exists in the shared schema (the legacy app owns it), so Laravel's
     * broker is one published route away from `UPDATE users SET password = …` with no guard in
     * front of it. Core publishes no such route.
     *
     * ── It names the broker's routes, not the word "password" (2026-09-20) ──────────
     *
     * This refused any route name CONTAINING `password`, which was a fine proxy while core wrote
     * nothing to `users`. AGENTS §2.18 now permits an operator to change their own password through
     * `DashboardAccounts`, so `manage.profile.password` exists — a deliberate, guarded route — and
     * the test failed on the feature it should have been distinguishing from the hazard.
     *
     * The hazard was never "a route with password in its name". It is the BROKER: `password.request`,
     * `password.email`, `password.reset`, `password.update`, `password.confirm`, plus the e-mail
     * verification routes that write `email_verified_at`. Those are Laravel's, they are published by
     * `Auth::routes()` or a starter kit, and none of them asks the current password or goes through
     * the single door. They are named here exactly.
     */
    $broker = [
        'password.request', 'password.email', 'password.reset', 'password.update',
        'password.confirm', 'password.confirmation',
        'verification.notice', 'verification.verify', 'verification.send',
    ];

    $names = collect(Illuminate\Support\Facades\Route::getRoutes()->getRoutes())
        ->map(fn (Route $route): string => (string) $route->getName())
        ->filter(fn (string $name): bool => $name !== '')
        ->all();

    expect(array_values(array_intersect($names, $broker)))->toBe([]);

    /*
     * And the one password route core DOES publish is the guarded one, under `/manage`, with no id
     * in its path — so it can only ever change the requesting account's own credential.
     */
    $ours = array_values(array_filter($names, fn (string $n): bool => str_contains($n, 'password')));
    expect($ours)->toBe(['manage.profile.password']);
});

it('verifies an e-mail through the DOOR, never through the framework contract', function () {
    /*
     * This used to read "cannot verify an e-mail either" and that is no longer the claim.
     *
     * Storefront Phase 1 piece 4 gave core its own verification route, because a customer who
     * registers here has to be able to confirm their address here. What has NOT changed is how the
     * column is written: `CustomerAccounts::markVerified()` opens `UserWrites` with its own
     * `customer.verified` reason, and the framework's flow stays unwired.
     *
     * The assertion is the same one, and it is still the right one. `MustVerifyEmail` is what hooks
     * a model into `markEmailAsVerified()`, `sendEmailVerificationNotification()` and the `verified`
     * middleware — three more writers of `users.email_verified_at` that go nowhere near the door.
     * Implementing the interface would publish all three for the convenience of one method core has
     * already written eight lines of.
     */
    expect(class_implements(User::class))->not->toContain(MustVerifyEmail::class)
        ->and(UserWrites::REASONS)->toHaveKey('customer.verified');
});

it('keeps the bcrypt cost PRODUCTION will use equal to the production hash cost', function () {
    // 🟠-2 (review 2026-09-11). `config/hashing.php` pinned rounds to 10 — and `.env` plus
    // `.env.example` both said 12, which overrides config, so the defence was dead on arrival.
    //
    // The runtime value cannot be asserted here: `phpunit.xml` sets BCRYPT_ROUNDS=4 so the suite
    // does not spend its life hashing. So assert the two things PRODUCTION actually reads — the
    // config file's own default with no env override, and the example file a new machine copies —
    // plus the defence that makes a mismatch harmless anyway.
    $saved = getenv('BCRYPT_ROUNDS');
    unset($_ENV['BCRYPT_ROUNDS'], $_SERVER['BCRYPT_ROUNDS']);
    putenv('BCRYPT_ROUNDS');

    try {
        /** @var array{bcrypt: array{rounds: mixed}} $config */
        $config = require base_path('config/hashing.php');
        $default = T::int($config['bcrypt']['rounds']);
    } finally {
        if (is_string($saved)) {
            putenv('BCRYPT_ROUNDS='.$saved);
            $_ENV['BCRYPT_ROUNDS'] = $saved;
            $_SERVER['BCRYPT_ROUNDS'] = $saved;
        }
    }

    expect($default)->toBe(10, 'production would hash at a cost the legacy app did not write')
        // The defence that makes the cost a comfort rather than a dependency: the framework never
        // asks "should I rehash?" at all.
        ->and(config('hashing.rehash_on_login'))->toBeFalse()
        // …and a cost-10 hash is genuinely fine at cost 10, which is what the config now produces.
        ->and(password_needs_rehash('$2y$10$'.str_repeat('a', 53), PASSWORD_BCRYPT, ['cost' => $default]))->toBeFalse();
});

it('does not let .env.example reintroduce a different cost', function () {
    // The committed example is what a new machine copies, and it is exactly what rotted: it said
    // 12 while the config comment claimed 10.
    //
    // Review 🟡-B: this used to `preg_match('/^BCRYPT_ROUNDS=(\d+)$/m', …)` inside an `if`, which
    // is two vacuous passes in one line — `BCRYPT_ROUNDS="12"` (the quoted form Dotenv accepts and
    // the framework honours) does not match `\d+`, and neither does a DELETED key. Both walk past
    // the `if` and the test reports safety it never checked. So parse the file the way the
    // framework parses it, and require the key to be there.
    $values = Dotenv::createArrayBacked(base_path(), '.env.example')->load();

    // (`toHaveKey($key, $value)` takes an expected VALUE as its second argument, not a message —
    // the same trap as `toContain` — so the presence check is spelled out.)
    expect(array_key_exists('BCRYPT_ROUNDS', $values))
        ->toBeTrue('.env.example must pin the cost; without the key a new machine hashes at the framework default of 12')
        ->and(T::str($values['BCRYPT_ROUNDS']))->toBe('10', '.env.example must not set a cost other than the production one');

    // And the parser really is the one that would be fooled: prove it sees the quoted form the
    // regex missed, so this assertion is not passing for the old reason.
    $quoted = Dotenv::parse('BCRYPT_ROUNDS="12"');
    expect($quoted['BCRYPT_ROUNDS'])->toBe('12');
});

it('has no call site for logoutOtherDevices — the one remaining framework write to users.password', function () {
    /*
     * 🟡-C. `SessionGuard::logoutOtherDevices()` re-hashes the password to invalidate other
     * sessions, i.e. it UPDATEs a legacy table (study §3.11.14). Nothing in core calls it, and this
     * asserts that stays true.
     *
     * ── It looks for a CALL, not for the word (2026-09-20) ──────────────────────────
     *
     * This matched the bare identifier anywhere in the tree, so the first docblock that explained
     * *why* core does not call it — in `DashboardAccounts`, which had to say what a password change
     * deliberately does NOT do — failed the test by documenting the rule it was keeping.
     *
     * A prose mention is not a call site, and a codebase that cannot name the thing it is avoiding
     * has to explain its own decisions in riddles. `->logoutOtherDevices(` is the shape that would
     * actually write, and it is still refused everywhere.
     */
    $offenders = [];
    foreach (['app', 'config', 'database', 'routes', 'bootstrap'] as $directory) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($directory)));
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            if (str_contains((string) file_get_contents($file->getPathname()), '->logoutOtherDevices(')) {
                $offenders[] = $file->getPathname();
            }
        }
    }

    expect($offenders)->toBe([], 'logoutOtherDevices() writes users.password — a legacy table (AGENTS §3)');
});

it('refuses a real account that has no dashboard role, and does not leave it signed in', function () {
    $customer = staffWithPassword(Staff::customer());

    post('/manage/login', ['email' => $customer->email, 'password' => 'wave4a-test-password'])
        ->assertSessionHasErrors('email');

    expect(auth()->check())->toBeFalse();
});

it('gives the same message for a wrong password and an unknown address', function () {
    $user = staffWithPassword(Staff::admin());

    // Identical wording, so the form cannot be used to enumerate which addresses exist.
    post('/manage/login', ['email' => $user->email, 'password' => 'not-the-password'])
        ->assertInvalid(['email' => trans('auth.failed')]);
    post('/manage/login', ['email' => 'nobody-'.uniqid().'@example.test', 'password' => 'whatever'])
        ->assertInvalid(['email' => trans('auth.failed')]);
});

it('throttles repeated failures for one address', function () {
    $user = staffWithPassword(Staff::admin());

    for ($attempt = 0; $attempt < 5; $attempt++) {
        post('/manage/login', ['email' => $user->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
    }

    /*
     * The sixth attempt is refused by the limiter rather than by the password check.
     *
     * Asserted against a fragment of the TRANSLATED message since item 16 (2026-09-18). It used to
     * look for the English "Too many login attempts", which passed only because `lang/ar/auth.php`
     * did not exist and Laravel fell through to its own copy — so this test was quietly pinning the
     * defect that item fixed: an Arabic operator being refused in English.
     *
     * A fragment rather than the whole sentence, because the message carries a live countdown.
     */
    post('/manage/login', ['email' => $user->email, 'password' => 'wrong'])
        ->assertInvalid(['email' => 'محاولات دخول كثيرة']);
});

it('validates the form before it touches the database', function () {
    post('/manage/login', [])->assertSessionHasErrors(['email', 'password']);
    post('/manage/login', ['email' => 'not-an-email', 'password' => 'x'])->assertSessionHasErrors('email');
});

it('signs out, clears the session and lands back on the login screen', function () {
    actingAs(Staff::admin())->post('/manage/logout')->assertRedirect('/manage/login');

    expect(auth()->check())->toBeFalse();
});

it('sends an already-signed-in user from the login screen to the dashboard', function () {
    actingAs(Staff::admin())->get('/manage/login')->assertRedirect('/manage');
});

it('keeps the dashboard session and the storefront JWT world separate', function () {
    // A dashboard session must grant nothing on the API. `/api/me/cart` is JWT/guest-token
    // territory (CompatAuth) and does not read the session guard at all.
    actingAs(Staff::admin())->getJson('/api/me/cart')->assertStatus(401);
});
