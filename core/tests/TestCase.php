<?php

namespace Tests;

use App\Domain\Customers\CustomerTokens;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * DatabaseTransactions wraps BOTH connections: the default (clean tables) and the
     * read-only `legacy` one, so a regression in the LegacyModel guard can never write
     * permanently to a legacy table from a test.
     *
     * @var array<int, string|null>
     */
    protected array $connectionsToTransact = [null, 'legacy'];

    /** A database name the suite may run on (Michael, 6 Dec 2026): a scratch copy or a testing database, nothing else. */
    public const SAFE_DATABASE = '/^(scratch_|testing_)/';

    /** Set once the guard below has passed: a test it refused never opened a transaction to check. */
    private bool $databaseAllowed = false;

    /**
     * THE TEST-DATABASE GUARD (Michael's rule, 6 Dec 2026): tests never touch the dev database or any database that is
     * not a scratch copy. Checked right after the application boots and BEFORE DatabaseTransactions opens its first
     * transaction, on both connections the suite wraps (the default and `legacy`), from the config the app will use -
     * so a forgotten env-scratch, a .env pointing at the dev copy or a stray DB_DATABASE fails the run at once, with
     * no connection made.
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        $config = $app->make('config');
        $default = $config->get('database.default');
        foreach ([is_string($default) ? $default : '', 'legacy'] as $name) {
            $database = $config->get("database.connections.{$name}.database");
            $database = is_string($database) ? $database : '';
            if (preg_match(self::SAFE_DATABASE, $database) !== 1) {
                throw new RuntimeException("Tests refused: the [{$name}] connection names database [{$database}]. "
                    .'Tests run only on a database whose name starts with scratch_ or testing_ (load the scratch env first).');
            }
        }

        $this->databaseAllowed = true;

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Safety guard: refuse to run against anything that is not a local database.
        // The database also holds the legacy tables; there is no test-only copy.
        $host = DB::connection()->getConfig('host');
        $host = is_string($host) ? $host : '';

        if (! in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
            throw new RuntimeException("Tests must run against a local database; got DB host [{$host}].");
        }

        $this->withoutVite();

        /*
         * The token-epoch memo is per PROCESS, and a test process is many "requests".
         *
         * `CustomerTokens::epochFor()` caches the answer because `LegacyJwt::subject()` is called
         * twice on the cart path and the table is almost always empty. In production a request IS a
         * process, so the memo cannot outlive what it describes. In the SUITE it can: ids repeat
         * between tests (every `Shopper` row rolls back), so an entry cached in one test would
         * answer for a different person in the next — and the failure direction is permissive,
         * which is the kind that passes.
         */
        CustomerTokens::forgetEpochs();
    }

    /**
     * The wrapping transaction must still be open when a test ends.
     *
     * ── Why this is worth six lines (2026-10-05) ──────────────────────────────
     *
     * `DatabaseTransactions` is the only thing standing between this suite and the developer's
     * database — there is no test-only copy, because the same database holds the legacy tables.
     * Application code can end that transaction by accident: a method that opens one transaction
     * and rolls back twice unwinds its own savepoint and then the suite's.
     *
     * ── The blast radius, measured rather than assumed (2026-10-05) ─────────────────
     *
     * Demonstrated end to end with a scratch probe, with the bug reintroduced:
     *
     *   • after the offending call, `transactionLevel()` really is 0 — the suite's transaction is
     *     gone;
     *   • anything that SAME test writes afterwards **survives permanently**;
     *   • a write in a LATER test does NOT survive — `DatabaseTransactions` opens a fresh
     *     transaction in each test's `setUp`, so the next test is protected.
     *
     * So the damage is bounded to the test that causes it, and the first draft of this comment —
     * "from that test onward every test writes for real" — was wrong. It is still worth failing
     * loudly: a test that silently writes to a database with no test-only copy is a test nobody
     * can trust, and the write is invisible because the test still passes.
     *
     * Two methods had this shape and both were fixed on the same day:
     * `PromotionController::preview()` and `CheckoutCompatController::addOrder()`.
     *
     * This check turns the condition into an immediate, named failure on the test that causes it.
     * It is what found the first one — as a temporary probe — and it is permanent now because the
     * next `DB::beginTransaction()` somebody writes will not have read either fix.
     *
     * `Unit` tests carry no transaction, hence the `> 0` precondition rather than an assertion
     * that one exists.
     */
    protected function tearDown(): void
    {
        /*
         * BEFORE `parent::tearDown()`, which is where `DatabaseTransactions` does its own
         * rollback: after that call the level is legitimately 0 and the check would be meaningless.
         */
        // the database guard refused this test before anything connected: there is no transaction to check
        if ($this->databaseAllowed && in_array(DatabaseTransactions::class, class_uses_recursive(static::class), true)
            && DB::transactionLevel() < 1) {
            parent::tearDown();

            throw new RuntimeException(
                'This test ended OUTSIDE the suite transaction, so anything it wrote after that '
                .'point is now permanent in the database. Something it called rolled back or committed '
                .'one level too many — look for `DB::beginTransaction()` paired with more than one '
                .'`rollBack()`/`commit()` on some path, or for DDL, which commits implicitly. '
                .'The fix is to capture `DB::transactionLevel()` on entry and unwind only to it; '
                .'see `PromotionController::preview()` and `CheckoutCompatController::addOrder()`.'
            );
        }

        parent::tearDown();
    }
}
