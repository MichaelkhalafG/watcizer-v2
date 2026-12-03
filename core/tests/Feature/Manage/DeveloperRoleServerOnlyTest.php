<?php

use App\Domain\Access\DeveloperRole;
use App\Domain\Access\Role;
use App\Domain\Access\Roles;
use App\Domain\Activity\ActivityLog;
use App\Mail\DeveloperRoleNotice;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\Staff;
use Tests\Support\T;

use function Pest\Laravel\actingAs;

/*
 * THE DEVELOPER ROLE, FROM THE SERVER ONLY (2026-12-03).
 *
 * The role opens the payment contracts. It is granted and revoked by developer:grant / developer:revoke on the server
 * and by nothing else: not the dashboard, not an API, not manage:role, not a caller of Roles::assign(). Each change is
 * written to the activity log and e-mailed to the accounts that hold the role. (The dashboard's own refusals - the
 * users screen, the grant and account forms, the delete - are in DeveloperRoleTest.)
 */

function developerRows(?int $userId = null): int
{
    $q = DB::table('core_user_roles')->where('role', Role::Developer->value);

    return $userId === null ? $q->count() : $q->where('user_id', $userId)->count();
}

function emailOfUser(User $user): string
{
    return T::str($user->getAttribute('email'));
}

beforeEach(function () {
    Mail::fake();
});

it('refuses the developer role in manage:role and in Roles::assign and Roles::revoke, whoever calls', function () {
    $user = Staff::customer();
    $email = emailOfUser($user);
    $before = developerRows();

    expect(Artisan::call('manage:role', ['action' => 'grant', 'email' => $email, 'role' => 'developer']))->toBe(2);
    expect(str_contains(Artisan::output(), 'developer:grant'))->toBeTrue();
    expect(fn () => app(Roles::class)->assign($user, Role::Developer))->toThrow(InvalidArgumentException::class);
    expect(fn () => app(Roles::class)->assign($user, Role::Developer, 1))->toThrow(InvalidArgumentException::class);
    expect(developerRows())->toBe($before);

    $dev = Staff::developer();
    $devEmail = emailOfUser($dev);
    expect(Artisan::call('manage:role', ['action' => 'revoke', 'email' => $devEmail, 'role' => 'developer']))->toBe(2);
    expect(str_contains(Artisan::output(), 'developer:revoke'))->toBeTrue();
    expect(Artisan::call('manage:role', ['action' => 'revoke', 'email' => $devEmail, 'role' => 'developer', '--all-scopes' => true]))->toBe(2);
    expect(fn () => app(Roles::class)->revoke($dev, Role::Developer))->toThrow(InvalidArgumentException::class);
    expect(fn () => app(Roles::class)->revoke($dev, Role::Developer, null, true))->toThrow(InvalidArgumentException::class);
    expect(developerRows($dev->id))->toBe(1);
    Mail::assertNothingSent();
});

it('lets nothing in app/ but DeveloperRole reach the two methods that write the grant', function () {
    $callers = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }
        $source = (string) file_get_contents($file->getPathname());
        if (str_contains($source, 'writeDeveloperGrant(') || str_contains($source, 'removeDeveloperGrant(')) {
            $callers[] = str_replace('\\', '/', substr($file->getPathname(), strlen(app_path()) + 1));
        }
    }
    sort($callers);
    expect($callers)->toBe(['Domain/Access/DeveloperRole.php', 'Domain/Access/Roles.php']);

    // and no route, controller or request reaches DeveloperRole: the three commands are its only callers
    $users = [];
    foreach ($it as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'php'
            && str_contains((string) file_get_contents($file->getPathname()), 'DeveloperRole $')) {
            $users[] = str_replace('\\', '/', substr($file->getPathname(), strlen(app_path()) + 1));
        }
    }
    sort($users);
    expect($users)->toBe([
        'Console/Commands/DeveloperGrantCommand.php',
        'Console/Commands/DeveloperListCommand.php',
        'Console/Commands/DeveloperRevokeCommand.php',
    ]);
});

it('developer:grant grants once, unscoped, logs it and e-mails every holder; an unknown e-mail is refused', function () {
    $first = Staff::developer();                       // an existing developer, who must hear about the new one
    $user = Staff::customer();
    $email = emailOfUser($user);
    $logBefore = DB::table(ActivityLog::TABLE)->where('subject_type', 'core_user_roles')->where('action', ActivityLog::GRANTED)->count();

    expect(Artisan::call('developer:grant', ['email' => 'nobody@example.invalid']))->toBe(2);
    expect(developerRows())->toBe(1);
    Mail::assertNothingSent();

    expect(Artisan::call('developer:grant', ['email' => $email]))->toBe(0);
    $out = Artisan::output();
    expect(str_contains($out, 'granted developer to '.$email))->toBeTrue()
        ->and(str_contains($out, Role::MANAGE_SEASONS))->toBeTrue()
        ->and(str_contains($out, 'e-mailed:'))->toBeTrue();
    $row = DB::table('core_user_roles')->where('user_id', $user->id)->where('role', Role::Developer->value)->first();
    expect($row)->not->toBeNull()->and(($row->storefront_id ?? null) === null)->toBeTrue();
    expect(DB::table(ActivityLog::TABLE)->where('subject_type', 'core_user_roles')->where('action', ActivityLog::GRANTED)->count())->toBe($logBefore + 1);

    Mail::assertSent(DeveloperRoleNotice::class, 2);
    foreach ([$email, emailOfUser($first)] as $to) {
        Mail::assertSent(DeveloperRoleNotice::class, fn (DeveloperRoleNotice $mail): bool => $mail->hasTo($to));
    }

    app(Roles::class)->forget();
    expect(actingAs($user)->get('/manage/storefronts')->getStatusCode())->toBe(200);

    // twice is one row, one log entry and no second e-mail
    expect(Artisan::call('developer:grant', ['email' => $email]))->toBe(0);
    expect(str_contains(Artisan::output(), 'already holds'))->toBeTrue();
    expect(developerRows($user->id))->toBe(1);
    expect(DB::table(ActivityLog::TABLE)->where('subject_type', 'core_user_roles')->where('action', ActivityLog::GRANTED)->count())->toBe($logBefore + 1);
    Mail::assertSent(DeveloperRoleNotice::class, 2);
});

it('developer:revoke removes it, logs it and e-mails the holders and the account it was taken from', function () {
    $keeper = Staff::developer();
    $user = Staff::customer();
    $email = emailOfUser($user);
    app(DeveloperRole::class)->grant($user, notify: false);
    app(Roles::class)->assign($user, Role::Admin);     // its other role must survive
    $logBefore = DB::table(ActivityLog::TABLE)->where('subject_type', 'core_user_roles')->where('action', ActivityLog::REVOKED)->count();

    expect(Artisan::call('developer:revoke', ['email' => 'nobody@example.invalid']))->toBe(2);
    expect(Artisan::call('developer:revoke', ['email' => $email]))->toBe(0);
    expect(str_contains(Artisan::output(), 'revoked developer from '.$email))->toBeTrue();
    expect(developerRows($user->id))->toBe(0)
        ->and(DB::table('core_user_roles')->where('user_id', $user->id)->where('role', Role::Admin->value)->count())->toBe(1)
        ->and(developerRows($keeper->id))->toBe(1);
    expect(DB::table(ActivityLog::TABLE)->where('subject_type', 'core_user_roles')->where('action', ActivityLog::REVOKED)->count())->toBe($logBefore + 1);
    Mail::assertSent(DeveloperRoleNotice::class, 2);
    foreach ([$email, emailOfUser($keeper)] as $to) {
        Mail::assertSent(DeveloperRoleNotice::class, fn (DeveloperRoleNotice $mail): bool => $mail->hasTo($to));
    }
    app(Roles::class)->forget();
    expect(actingAs($user)->get('/manage/storefronts')->getStatusCode())->toBe(403);

    // nothing held: said, nothing written, no e-mail
    expect(Artisan::call('developer:revoke', ['email' => $email]))->toBe(0);
    expect(str_contains(Artisan::output(), 'nothing to revoke'))->toBeTrue();
    Mail::assertSent(DeveloperRoleNotice::class, 2);

    // the last developer may be removed from the shell (developer:grant brings one back), and it is said aloud
    expect(Artisan::call('developer:revoke', ['email' => emailOfUser($keeper)]))->toBe(0);
    expect(str_contains(Artisan::output(), 'Nobody holds the developer role now'))->toBeTrue();
    expect(developerRows())->toBe(0);
    expect(Artisan::call('developer:grant', ['email' => emailOfUser($keeper)]))->toBe(0);
    expect(developerRows($keeper->id))->toBe(1);
});

it('developer:list names the holders and writes nothing', function () {
    $dev = Staff::developer();
    $log = DB::table(ActivityLog::TABLE)->count();

    expect(Artisan::call('developer:list'))->toBe(0);
    expect(str_contains(Artisan::output(), emailOfUser($dev)))->toBeTrue();
    expect(DB::table(ActivityLog::TABLE)->count())->toBe($log);
    Mail::assertNothingSent();

    app(DeveloperRole::class)->revoke($dev, notify: false);
    expect(Artisan::call('developer:list'))->toBe(0);
    expect(str_contains(Artisan::output(), 'Nobody holds the developer role'))->toBeTrue();
});

it('keeps the grant when the e-mail cannot be sent, and says so', function () {
    $user = Staff::customer();
    DB::table('core_user_roles')->where('role', Role::Developer->value)->delete();
    app(Roles::class)->forget();
    Mail::shouldReceive('mailer')->andThrow(new RuntimeException('the mail transport is down'));

    expect(Artisan::call('developer:grant', ['email' => emailOfUser($user)]))->toBe(0);
    expect(str_contains(Artisan::output(), 'could NOT be sent'))->toBeTrue();
    expect(developerRows($user->id))->toBe(1);
});
