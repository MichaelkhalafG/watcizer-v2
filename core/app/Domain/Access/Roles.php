<?php

namespace App\Domain\Access;

use App\Domain\Activity\ActivityLog;
use App\Models\Access\UserRole;
use App\Models\Storefront\Storefront;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The single door for reading and writing role grants — the `InventoryService` pattern applied to
 * access: one class, one table, no second path.
 *
 * Reads are memoised PER REQUEST (not cached in the app cache): a grant revoked in one request must
 * take effect in the next one, and a role table with four rows does not need a cache. The dashboard
 * shell asks for a user's roles two or three times per render (route gate, nav filter, user menu),
 * which the memo collapses into one query.
 */
final class Roles
{
    /** @var array<int, list<UserRole>> user id => grants, for this request only */
    private array $memo = [];

    /** @return list<UserRole> */
    public function for(User $user): array
    {
        $id = $user->id;
        if (isset($this->memo[$id])) {
            return $this->memo[$id];
        }

        /** @var list<UserRole> $grants */
        $grants = UserRole::query()->where('user_id', $id)->orderBy('id')->get()->all();

        return $this->memo[$id] = $grants;
    }

    /**
     * The roles this user holds, ignoring scope.
     *
     * @return list<Role>
     */
    public function rolesFor(User $user): array
    {
        $roles = [];
        foreach ($this->for($user) as $grant) {
            $role = $grant->asRole();
            if ($role !== null && ! in_array($role, $roles, true)) {
                $roles[] = $role;
            }
        }

        return $roles;
    }

    /** May this user open the dashboard at all? */
    public function hasAnyRole(User $user): bool
    {
        return $this->rolesFor($user) !== [];
    }

    public function isAdmin(User $user): bool
    {
        return in_array(Role::Admin, $this->rolesFor($user), true);
    }

    /** Does this user hold the developer role (always on every storefront)? */
    public function isDeveloper(User $user): bool
    {
        return in_array(Role::Developer, $this->rolesFor($user), true);
    }

    /**
     * Does this user hold an ADMIN grant that covers EVERY storefront?
     *
     * ── Why this is not `isAdmin() && storefrontScope() === null` (security audit, Finding 1) ──
     *
     * `isAdmin()` ignores scope, so the Gate's admin short-circuit used to make a Brand-Fashion-
     * scoped admin a global one. The obvious repair — "admin, and unscoped" — combines two
     * questions about DIFFERENT grants: `storefrontScope()` answers null when ANY grant is
     * unscoped, so admin@Brand-Fashion plus an unscoped data-entry grant would still have read as
     * a global admin. The question has to be asked of one grant: is there an admin row whose
     * `storefront_id` is null.
     */
    public function isUnscopedAdmin(User $user): bool
    {
        foreach ($this->for($user) as $grant) {
            if ($grant->asRole() === Role::Admin && $grant->storefront_id === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The storefronts on which this user holds `$ability`: null when some grant carrying it is
     * unscoped (every storefront), otherwise the list — empty when no grant carries it.
     *
     * Per ABILITY, not per user, for the same reason as {@see self::isUnscopedAdmin()}: an unscoped
     * grant that does NOT carry the ability must not widen what the ability reaches.
     *
     * @return list<int>|null
     */
    public function scopeForAbility(User $user, string $ability): ?array
    {
        $ids = [];
        foreach ($this->for($user) as $grant) {
            $role = $grant->asRole();
            if ($role === null || ! $role->can($ability)) {
                continue;
            }
            if ($grant->storefront_id === null) {
                return null;
            }
            $ids[] = $grant->storefront_id;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Does this user hold an ability — optionally on ONE storefront?
     *
     * A grant with `storefront_id = NULL` covers every storefront. A scoped grant covers only its
     * own, and when the caller names no storefront a scoped grant still counts: "may this user edit
     * placement anywhere" is the question the nav asks, and the screen asks the scoped question
     * again with the storefront in hand.
     */
    public function can(User $user, string $ability, ?int $storefrontId = null): bool
    {
        foreach ($this->for($user) as $grant) {
            $role = $grant->asRole();
            if ($role === null || ! $role->can($ability)) {
                continue;
            }
            $scope = $grant->storefront_id;
            if ($scope === null || $storefrontId === null || $scope === $storefrontId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Storefront ids this user is scoped to, or null when they are unscoped (all storefronts).
     *
     * @return list<int>|null
     */
    public function storefrontScope(User $user): ?array
    {
        $ids = [];
        foreach ($this->for($user) as $grant) {
            if ($grant->storefront_id === null) {
                return null;
            }
            $ids[] = $grant->storefront_id;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Grant a role. Idempotent: the same (user, role, scope) twice is one row, which is what M1g's
     * unique index enforces underneath.
     *
     * @throws InvalidArgumentException when the storefront does not exist
     */
    public function assign(User $user, Role $role, ?int $storefrontId = null, ?User $grantedBy = null): UserRole
    {
        if ($role === Role::Developer && $storefrontId !== null) {
            throw new InvalidArgumentException('The developer role is never scoped to one storefront.');
        }
        // FROM THE SERVER ONLY (2026-12-03): no caller of this method - the dashboard, an API, `manage:role` -
        // may hand out the developer role. `DeveloperRole` (developer:grant) is its one writer.
        if ($role === Role::Developer) {
            throw new InvalidArgumentException('The developer role is granted only on the server: php artisan developer:grant <email>.');
        }

        return $this->write($user, $role, $storefrontId, $grantedBy);
    }

    /**
     * The developer grant itself. FOR {@see DeveloperRole} ONLY (tests/Feature/Manage/DeveloperRoleServerOnlyTest
     * reads the source: nothing else in app/ may call this).
     */
    public function writeDeveloperGrant(User $user): UserRole
    {
        return $this->write($user, Role::Developer, null, null);
    }

    /** Remove the developer grant. FOR {@see DeveloperRole} ONLY, like the method above. */
    public function removeDeveloperGrant(User $user): int
    {
        return $this->remove($user, Role::Developer, null, true);
    }

    private function write(User $user, Role $role, ?int $storefrontId, ?User $grantedBy): UserRole
    {
        if ($storefrontId !== null && ! Storefront::query()->whereKey($storefrontId)->exists()) {
            throw new InvalidArgumentException("Storefront {$storefrontId} does not exist.");
        }

        $grant = UserRole::query()->firstOrCreate(
            ['user_id' => $user->id, 'role' => $role->value, 'storefront_id' => $storefrontId],
            ['granted_by' => $grantedBy?->id],
        );
        unset($this->memo[$user->id]);

        /*
         * Logged only when the grant is NEW. `firstOrCreate` is idempotent, so re-granting a role
         * somebody already holds is a no-op — and a log row saying a permission was given when
         * nothing changed is worse than no row: it is a false positive in the one place a reader
         * is looking for the truth about who can do what.
         */
        if ($grant->wasRecentlyCreated) {
            ActivityLog::record(
                'core_user_roles',
                (int) $grant->id,
                ActivityLog::GRANTED,
                after: ['role' => $role->value, 'user_id' => $user->id, 'storefront_id' => $storefrontId],
                label: $role->value,
                storefrontId: $storefrontId,
            );
        }

        return $grant;
    }

    /** Revoke one role (all scopes, or one). Returns how many grants were removed. */
    public function revoke(User $user, Role $role, ?int $storefrontId = null, bool $allScopes = false): int
    {
        // FROM THE SERVER ONLY (2026-12-03), like the grant: `DeveloperRole` (developer:revoke) removes it.
        if ($role === Role::Developer) {
            throw new InvalidArgumentException('The developer role is revoked only on the server: php artisan developer:revoke <email>.');
        }

        return $this->remove($user, $role, $storefrontId, $allScopes);
    }

    private function remove(User $user, Role $role, ?int $storefrontId, bool $allScopes): int
    {
        $query = UserRole::query()->where('user_id', $user->id)->where('role', $role->value);
        if (! $allScopes) {
            $storefrontId === null ? $query->whereNull('storefront_id') : $query->where('storefront_id', $storefrontId);
        }
        $removed = $query->delete();
        unset($this->memo[$user->id]);

        // Only when something was actually removed — revoking a role nobody held changed nothing.
        if (is_int($removed) && $removed > 0) {
            ActivityLog::record(
                'core_user_roles',
                null,                                  // the grant rows are gone; the subject is the person
                ActivityLog::REVOKED,
                before: ['role' => $role->value, 'user_id' => $user->id, 'storefront_id' => $storefrontId],
                label: $role->value,
                storefrontId: $storefrontId,
            );
        }

        return is_int($removed) ? $removed : 0;
    }

    /**
     * Every user who holds a role, for the future users screen and for the `manage:role list`
     * command. Joins the shared `users` table read-only.
     *
     * @return list<array{user_id: int, name: string, email: string, role: string, storefront_id: int|null}>
     */
    public function grants(): array
    {
        $rows = DB::table('core_user_roles as r')
            ->join('users as u', 'u.id', '=', 'r.user_id')
            ->orderBy('u.id')->orderBy('r.role')
            ->get(['r.user_id', 'r.role', 'r.storefront_id', 'u.first_name', 'u.last_name', 'u.email']);

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'user_id' => (int) (is_numeric($row->user_id) ? $row->user_id : 0),
                'name' => trim((is_scalar($row->first_name) ? (string) $row->first_name : '').' '.(is_scalar($row->last_name) ? (string) $row->last_name : '')),
                'email' => is_scalar($row->email) ? (string) $row->email : '',
                'role' => is_scalar($row->role) ? (string) $row->role : '',
                'storefront_id' => is_numeric($row->storefront_id) ? (int) $row->storefront_id : null,
            ];
        }

        return $out;
    }

    /** Drop the per-request memo (tests that grant and then assert in one request). */
    public function forget(?User $user = null): void
    {
        $user === null ? $this->memo = [] : ($this->memo = array_diff_key($this->memo, [$user->id => true]));
    }
}
