<?php

declare(strict_types=1);

namespace App\Domain\Payment;

use App\Compat\CompatCheckout;
use App\Domain\Orders\LatePayment;
use App\Support\Coerce;
use App\Support\DeadlockRetry;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * What a payment callback is ALLOWED to do to an order — one decision table, two handlers
 * (🔴-1 of the wave-4C review, decided 2026-09-13).
 *
 * ── The defect this exists to close ──────────────────────────────────────────────────────────
 *
 * Both callback handlers moved the order unconditionally: success → `processing`, failure →
 * `cancelled` + release stock, whatever state the order was already in. The idempotency guard only
 * catches a REPLAY of the same transaction id, so a *different* transaction sailed through:
 *
 *  - **decline, then succeed.** The decline cancelled the order and RELEASED its stock. The retry
 *    then set `processing` again — an order marked paid whose units had already gone back on the
 *    shelf and may already have been sold to someone else.
 *  - **void or refund after a success.** Paymob sends `success=true` with `is_voided`/`is_refunded`,
 *    so the money coming BACK re-marked the order paid.
 *  - **decline after a success.** A failed second attempt cancelled a paid order and released the
 *    stock of goods that were already being packed.
 *
 * ── The rule ─────────────────────────────────────────────────────────────────────────────────
 *
 * **A callback may never transition an order out of a terminal state**, where terminal means
 * `cancelled` or anything beyond `processing` (`shipped`, `delivered`, `completed`). And it never
 * re-reserves stock: silently re-reserving is the wrong repair, because the units may be gone.
 *
 * So when the decision is not a clean one, the callback does three things and stops: **record the
 * attempt** (the money is real and must be on record), **leave the order alone**, and **raise a
 * finding a human clears**. The alternative — guessing — is how an oversell or a double refund
 * becomes invisible.
 *
 * `pending` is the one non-decision: a 3-D Secure callback that says "not yet" is normal traffic,
 * recorded with no finding and no transition.
 *
 * ── Two corrections, 2026-11-05 (order 000092: charged by valU, left cancelled, nobody told) ──
 *
 * **1. A decline no longer cancels.** It used to: `failed` on a `pending` order cancelled it and
 * released its stock in the same second. But the provider's payment page stays open after a
 * declined attempt and the shopper can try again on the SAME intention — measured on production:
 * five of seven valU orders were declined and cancelled within minutes, and on one of them the
 * retry SUCCEEDED two minutes later (transaction 566147894) against an order that was already
 * cancelled. So a decline is now RECORDED and the order keeps waiting, exactly like an order whose
 * shopper is still typing a card number: a later success pays it through the normal branch, and
 * if none comes `orders:expire-unpaid` cancels it at the end of the window and returns the stock
 * (`UnpaidOrders`), or the shopper's own next order supersedes it. One clock, not two.
 *
 * **2. A success on a CANCELLED order may bring it back.** The first rule's "never re-reserves
 * stock" protected against selling units that were gone. It is kept as a CHECK instead of a ban:
 * {@see LatePayment} reserves the lines again through the ledger, all or
 * nothing, and only for an order that was cancelled for non-payment (never one a person
 * cancelled). When the units are there the order is paid and the customer is told; when they are
 * not, nothing is reserved, the finding is raised as before — and since the same date an open
 * finding whose outcome is `success` e-mails the shop and heads the orders screen, because
 * "money taken, order cancelled" must be impossible to miss.
 */
final class CallbackPolicy
{
    /** What actually happened, as far as the provider said. */
    public const OUTCOME_SUCCESS = 'success';

    public const OUTCOME_FAILED = 'failed';

    public const OUTCOME_REFUNDED = 'refunded';

    public const OUTCOME_VOIDED = 'voided';

    public const OUTCOME_PENDING = 'pending';

    /**
     * The states a callback must not move an order out of.
     *
     * `cancelled` because the stock is already back and the customer has been told; the three
     * fulfilment states beyond `processing` because the goods are with a courier or a customer, and
     * a payment event cannot undo a physical fact.
     *
     * @var list<string>
     */
    public const TERMINAL = ['cancelled', 'shipped', 'delivered', 'completed'];

    /** What the caller must do with the order. */
    public const ACT_PAY = 'pay';

    public const ACT_RECORD_ONLY = 'record';

    /**
     * A success on a cancelled order: TRY to bring the order back ({@see LatePayment}).
     * The decision carries the finding a handler must raise when it cannot (or does not) reinstate —
     * so a handler that knows nothing about reinstating still leaves the old, safe record.
     */
    public const ACT_REINSTATE = 'reinstate';

    /** Finding kinds — the vocabulary the command and the screen show. */
    public const KIND_TERMINAL = 'callback_on_terminal_order';

    public const KIND_FAILED_AFTER_PAID = 'decline_after_payment';

    public const KIND_REVERSAL = 'refund_or_void';

    public const KIND_AMOUNT = 'amount_mismatch';

    /**
     * A late payment brought a cancelled order back while the shopper had ALREADY placed another
     * order. The first order is paid and reserved again; a person has to look at the pair, because
     * the shopper may now be about to receive (and pay for) the same goods twice.
     */
    public const KIND_PAID_TWICE = 'late_payment_with_newer_order';

    /**
     * A payment first reported as pending succeeded later, and the order must not take it (30 Dec 2026): another attempt
     * has already paid it, or its money was already given back. Recorded, the shop is e-mailed, nothing moves.
     */
    public const KIND_NOT_APPLIED = 'payment_not_applied';

    /**
     * A second, separate payment succeeded on an order that another payment had already paid (30 Dec 2026): the customer
     * was charged twice. Recorded as it always was, the shop is e-mailed, and nothing else moves: the refund is by hand.
     */
    public const KIND_SECOND_PAYMENT = 'second_payment';

    /**
     * Read Paymob's payload as ONE outcome.
     *
     * Order matters: a refund arrives as `success=true` **with** `is_refunded=true`, and a void the
     * same way, so the reversal flags are tested before success. `pending` outranks everything —
     * nothing has happened yet.
     *
     * ── Why this reads through paymobField() and not `$payload[$key]` (review G2b) ─────────
     *
     * The same callback arrives in two shapes: FLATTENED on the shopper's browser redirect, and
     * NESTED under `obj.*` on the server-to-server processed callback, with real JSON booleans
     * instead of the strings "true"/"false".
     *
     * Top-level array access saw none of the nested fields. So on a processed callback every flag
     * below read false — including `success` — and a payment that had SUCCEEDED came out of here
     * as `OUTCOME_FAILED`. On a `pending` order a failure then meant a cancellation (it did until
     * 2026-11-05; a decline no longer cancels): **the order cancelled and its stock released, with
     * the money taken.** Registering the POST route without this fix would have turned a stuck
     * order into a destroyed one.
     *
     * {@see CompatCheckout::paymobField()} is the extractor the signature check already uses, and
     * it reads both shapes and normalises booleans. Using it here is what makes the two deliveries
     * of one payment reach the same verdict — which is the whole property idempotency rests on.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function outcomeFromPaymob(array $payload): string
    {
        $flag = static fn (string $key): bool => in_array(
            strtolower(CompatCheckout::paymobField($payload, $key)), ['true', '1'], true
        );

        if ($flag('pending')) {
            return self::OUTCOME_PENDING;
        }
        /*
         * A refund or a void with a transaction of ITS OWN (30 Dec 2026). Paymob sends it as `success=true` with a new
         * id, and `is_refunded` / `is_voided` stay FALSE on it: those two describe the ORIGINAL payment. What names it is
         * its parent transaction, or `is_refund` / `is_void`. Read as a plain success it marked the money going OUT as a
         * sale. A capture also has a parent and is a sale.
         */
        if ($flag('is_refund') || $flag('is_void') || ($flag('has_parent_transaction') && ! $flag('is_capture'))) {
            if (! $flag('success')) {
                return self::OUTCOME_FAILED;    // the refund was refused: no money moved
            }

            return $flag('is_void') || $flag('is_voided') ? self::OUTCOME_VOIDED : self::OUTCOME_REFUNDED;
        }
        if ($flag('is_refunded')) {
            return self::OUTCOME_REFUNDED;
        }
        if ($flag('is_voided')) {
            return self::OUTCOME_VOIDED;
        }

        return $flag('success') ? self::OUTCOME_SUCCESS : self::OUTCOME_FAILED;
    }

    /**
     * Does the amount the provider reports settle this order? (2026-12-03)
     *
     * Until now only the EXACT total did. But a provider may add its own charge on its own page -
     * an instalment plan's fee, a card fee passed to the shopper - and then reports the amount it
     * took, not the amount it was asked for. Production, November: orders 000128, 000156 and 000241
     * were charged 20, 55 and 85 EGP over their totals and 000149 exactly 18% over (an instalment
     * plan), each on an intention core had created for the exact total. Every one was refused as
     * "amount mismatch": the shopper had paid, and the order sat unpaid.
     *
     * So: the exact total, or MORE than it up to the ceiling in `compat.payments`, settles the
     * order - the shop has received at least what the order costs, on a callback the provider
     * signed for this order. LESS than the total never does, and neither does an amount above the
     * ceiling (that is not a fee, it is a different payment): both stay a finding for a person.
     */
    public static function amountSettles(?int $reportedMinor, int $expectedMinor): bool
    {
        if ($reportedMinor === null || $reportedMinor < $expectedMinor) {
            return false;
        }
        if ($reportedMinor === $expectedMinor) {
            return true;
        }
        $percent = config()->integer('compat.payments.max_surcharge_percent');

        return $percent > 0 && $expectedMinor > 0
            && ($reportedMinor - $expectedMinor) * 100 <= $expectedMinor * $percent;
    }

    /** What the provider took over the order's total, in minor units; 0 when nothing or unknown. */
    public static function surchargeMinor(?int $reportedMinor, int $expectedMinor): int
    {
        return $reportedMinor === null ? 0 : max(0, $reportedMinor - $expectedMinor);
    }

    /**
     * The decision: what to do with the order, and what finding to raise.
     *
     * @return array{action: string, finding: string|null, paid: bool}
     */
    public static function decide(string $outcome, string $orderStatus, bool $amountMatches): array
    {
        // A reversal is never a payment, so its amount is not compared with the order's (30 Dec 2026): a partial refund
        // is less than the total by design, and "the amount does not match" hid it behind the wrong sentence.
        $reversal = in_array($outcome, [self::OUTCOME_REFUNDED, self::OUTCOME_VOIDED], true);

        // The amount check comes first and fails closed, as it did before: an amount that
        // disagrees with the order is never a payment, whatever the provider called it.
        if (! $amountMatches && ! $reversal) {
            return ['action' => self::ACT_RECORD_ONLY, 'finding' => self::KIND_AMOUNT, 'paid' => false];
        }

        if ($outcome === self::OUTCOME_PENDING) {
            // Normal traffic, not a decision. Recorded, no finding, order untouched.
            return ['action' => self::ACT_RECORD_ONLY, 'finding' => null, 'paid' => false];
        }

        if (in_array($orderStatus, self::TERMINAL, true)) {
            if ($orderStatus === 'cancelled' && $outcome === self::OUTCOME_SUCCESS) {
                // Money arrived for a cancelled order (2026-11-05). The handler tries to bring the
                // order back; `finding` is what it raises when it cannot — never nothing.
                return ['action' => self::ACT_REINSTATE, 'finding' => self::KIND_TERMINAL, 'paid' => false];
            }
            if ($orderStatus === 'cancelled' && $outcome === self::OUTCOME_FAILED) {
                // One more decline on an order that is already cancelled: no money moved and
                // nothing is left to decide. Recorded as an attempt, and that is all — a finding
                // per failed retry buried the one that mattered (000057, 000082, 000100).
                return ['action' => self::ACT_RECORD_ONLY, 'finding' => null, 'paid' => false];
            }

            // THE rule. Whatever the provider says, this order does not move.
            return ['action' => self::ACT_RECORD_ONLY, 'finding' => self::KIND_TERMINAL, 'paid' => false];
        }

        if ($reversal) {
            /*
             * Money came back on an order that is still live. Reversing a sale is not a status
             * change: it decides whether the goods are coming back too, whether the customer keeps
             * them, and what the ledger should say. A human does that.
             */
            return ['action' => self::ACT_RECORD_ONLY, 'finding' => self::KIND_REVERSAL, 'paid' => false];
        }

        if ($outcome === self::OUTCOME_SUCCESS) {
            return ['action' => self::ACT_PAY, 'finding' => null, 'paid' => true];
        }

        // A decline on an order still waiting for its money: recorded, and the order KEEPS WAITING
        // (correction 1 in the class comment). The page that declined is still open and may yet
        // succeed; the expiry window is what ends the wait.
        if ($orderStatus === 'pending') {
            return ['action' => self::ACT_RECORD_ONLY, 'finding' => null, 'paid' => false];
        }

        return ['action' => self::ACT_RECORD_ONLY, 'finding' => self::KIND_FAILED_AFTER_PAID, 'paid' => false];
    }

    /**
     * Does this callback FINISH an attempt that is already on record? (30 Dec 2026)
     *
     * A wallet or a kiosk payment is told twice under ONE transaction id: "pending", then what became of it. The second
     * message used to be taken for a repeat of the first, so the money arrived and the order stayed unpaid. Only an attempt
     * recorded as pending is still open; a success, a decline, a refund or a void on record is final, and a second
     * "pending" says nothing new.
     */
    public static function finishes(?string $recordedOutcome, ?string $recordedSuccess, string $outcome): bool
    {
        return $recordedOutcome === self::OUTCOME_PENDING && $recordedSuccess !== 'true' && $outcome !== self::OUTCOME_PENDING;
    }

    /**
     * The decision for an attempt that was pending, once more against the order's OTHER attempts: a payment that waited may
     * come in after the shopper paid another way, or after its money was given back. Called with the order's row locked.
     *
     * @param  array{action: string, finding: string|null, paid: bool}  $decision
     * @return array{action: string, finding: string|null, paid: bool}
     */
    public static function onceOnly(array $decision, int $orderId, int $attemptId): array
    {
        if ($decision['action'] !== self::ACT_PAY && $decision['action'] !== self::ACT_REINSTATE) {
            return $decision;
        }
        $settled = DB::table('payment_statuses')->where('order_id', $orderId)->where('id', '!=', $attemptId)
            ->where(fn (Builder $q) => $q->where('success', 'true')->orWhereIn('outcome', [self::OUTCOME_REFUNDED, self::OUTCOME_VOIDED]))
            ->exists();

        return $settled ? ['action' => self::ACT_RECORD_ONLY, 'finding' => self::KIND_NOT_APPLIED, 'paid' => false] : $decision;
    }

    /**
     * Two separate payments of one order both succeeded (30 Dec 2026): the order was paid by the first, so the second only
     * raises the alert. Until now it paid the order again on paper and nobody was told. Called with the order's row locked,
     * before the new attempt is written; a cancelled order keeps its own rule ({@see LatePayment}).
     *
     * `$charged` false: the provider says this attempt itself took no money (a declined try on an invoice another try paid).
     *
     * @param  array{action: string, finding: string|null, paid: bool}  $decision
     * @return array{decision: array{action: string, finding: string|null, paid: bool}, first: string|null}
     */
    public static function secondPayment(array $decision, string $outcome, string $orderStatus, int $orderId, bool $charged = true): array
    {
        $same = ['decision' => $decision, 'first' => null];
        if ($outcome !== self::OUTCOME_SUCCESS || $orderStatus === 'cancelled' || $decision['finding'] === self::KIND_AMOUNT) {
            return $same;
        }
        $first = DB::table('payment_statuses')->where('order_id', $orderId)->where('success', 'true')->orderBy('id')->first(['pay_transaction_id']);
        if ($first === null) {
            return $same;
        }

        return ['decision' => ['action' => self::ACT_RECORD_ONLY, 'finding' => $charged ? self::KIND_SECOND_PAYMENT : null, 'paid' => $decision['paid']],
            'first' => is_scalar($first->pay_transaction_id) ? (string) $first->pay_transaction_id : null];
    }

    /**
     * Record a finding, loudly. Returns its id.
     *
     * Deliberately NOT inside the caller's transaction decision: a finding is the record that
     * something needs a human, and it must survive whatever the caller does or does not commit
     * around it. The callers insert the attempt and the finding in the same transaction so the pair
     * is consistent; nothing else writes this table.
     *
     * @param  array<string, mixed>  $detail
     */
    public static function record(
        string $kind,
        string $provider,
        ?int $orderId,
        ?int $paymentStatusId,
        ?string $outcome,
        ?string $orderStatus,
        ?int $amountCents,
        array $detail = [],
    ): int {
        $id = (int) DB::table('payment_reconciliation_findings')->insertGetId([
            'order_id' => $orderId,
            'payment_status_id' => $paymentStatusId,
            'provider' => $provider,
            'kind' => $kind,
            'outcome' => $outcome,
            'order_status' => $orderStatus,
            'amount_cents' => $amountCents,
            'detail' => json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => now(),
        ]);

        // `error`, not `warning`: every kind here means money and an order disagree, and the log is
        // the only place an operator who is not looking at the dashboard will see it.
        Log::error('payment reconciliation finding: '.$kind, [
            'finding_id' => $id,
            'provider' => $provider,
            'order_id' => $orderId,
            'outcome' => $outcome,
            'order_status' => $orderStatus,
            'amount_cents' => $amountCents,
        ] + $detail);

        return $id;
    }

    /**
     * The stored outcome of an attempt row, falling back for rows written before `outcome` existed.
     *
     * Those rows genuinely do not know whether a `success = true` was a sale or a refund — the
     * column did not exist — so the fallback says what the row DOES claim rather than inventing a
     * distinction it never recorded.
     */
    public static function outcomeOf(?string $stored, ?string $success): string
    {
        if ($stored !== null && $stored !== '') {
            return $stored;
        }

        return $success === 'true' ? self::OUTCOME_SUCCESS : self::OUTCOME_FAILED;
    }

    /** A deadlock that outlived the retries — the callback the database refused to let us write. */
    public const KIND_DEADLOCK = 'callback_lost_to_deadlock';

    /**
     * Record a callback whose transaction could not commit, OUTSIDE that transaction.
     *
     * The rolled-back transaction took the attempt row with it, so writing the record inside it is
     * the one thing that cannot work: everything we know about a real payment would vanish with the
     * rollback, the provider would get a 500, and the money would exist with nothing pointing at it.
     * So this runs afterwards, on its own, with no transaction of its own to lose.
     *
     * The log context carries the transaction id and the EXCEPTION CLASS deliberately: an operator
     * needs to tell a deadlock (retry-able contention, the payment is findable in the provider's
     * portal by that id) from a bug (a deterministic failure that will repeat), and those two need
     * different responses.
     *
     * @param  array<string, mixed>  $attempt  the `payment_statuses` row that was lost
     * @param  array<string, mixed>  $detail
     */
    public static function recordLostCallback(
        string $provider,
        ?int $orderId,
        ?string $orderStatus,
        string $outcome,
        array $attempt,
        \Throwable $e,
        array $detail = [],
    ): void {
        $attemptId = null;

        try {
            // The attempt FIRST: the money is the thing that must not be lost. If even this fails
            // the catch below still writes the finding, so the event is never silent.
            $pending = DB::table('payment_statuses')->where('provider', $provider)->where('order_id', $orderId)
                ->where('pay_transaction_id', $attempt['pay_transaction_id'] ?? null)
                ->where('outcome', self::OUTCOME_PENDING)->value('id');
            if (is_numeric($pending) && $outcome !== self::OUTCOME_PENDING) {
                // this transaction is on record as pending: the same row says what became of it
                $attemptId = (int) $pending;
                DB::table('payment_statuses')->where('id', $attemptId)->where('outcome', self::OUTCOME_PENDING)
                    ->update($attempt + ['created_at' => now(), 'updated_at' => now()]);
            } else {
                $attemptId = (int) DB::table('payment_statuses')->insertGetId($attempt + [
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        } catch (\Throwable $inner) {
            Log::error('payment callback: could not record the lost attempt either.', [
                'provider' => $provider,
                'order_id' => $orderId,
                'exception' => $inner::class,
                'message' => $inner->getMessage(),
            ]);
        }

        self::record(
            self::KIND_DEADLOCK,
            $provider,
            $orderId,
            $attemptId,
            $outcome,
            $orderStatus,
            is_numeric($attempt['amount_cents'] ?? null) ? (int) $attempt['amount_cents'] : null,
            $detail + [
                // The two things that separate contention from a bug.
                'transaction' => $attempt['pay_transaction_id'] ?? null,
                'exception' => $e::class,
                'deadlock' => DeadlockRetry::isDeadlock($e instanceof QueryException ? $e : new QueryException('', '', [], $e)),
                'message' => $e->getMessage(),
            ],
        );
    }

    /**
     * How much of a refund the team has NOT been told about yet, in minor units; 0 = nothing new (30 Dec 2026).
     *
     * Paymob may tell one refund twice, in either order: as a transaction of its own (its amount is the refund's), and as
     * the original payment again, now `is_refunded` with the total refunded so far. So what is KNOWN is the larger of the
     * two, what was TOLD is the sum of this order's findings, and only the difference is news. Two partial refunds are two
     * alerts; one refund in both forms is one. Called with the order's row locked, after the attempt was written.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function untoldReversalMinor(int $orderId, string $provider, array $payload, ?int $reportedMinor): int
    {
        $number = static function (string $key) use ($payload): int {
            $value = CompatCheckout::paymobField($payload, $key);

            return is_numeric($value) ? (int) $value : 0;
        };
        $flag = static fn (string $key): bool => in_array(strtolower(CompatCheckout::paymobField($payload, $key)), ['true', '1'], true);
        $own = $flag('is_refund') || $flag('is_void') || $flag('has_parent_transaction');

        // the original's own row (first seen already refunded) is not a refund transaction: its amount is the sale's
        $refunds = (int) Coerce::float(DB::table('payment_statuses')->where('order_id', $orderId)->where('provider', $provider)
            ->whereIn('outcome', [self::OUTCOME_REFUNDED, self::OUTCOME_VOIDED])
            ->when(! $own, fn (Builder $q) => $q->where('pay_transaction_id', '!=', CompatCheckout::paymobField($payload, 'id')))
            ->sum('amount_cents'));
        $soFar = $own ? 0 : min($number('refunded_amount_cents') ?: (int) $reportedMinor, max((int) $reportedMinor, 0));
        $told = (int) Coerce::float(DB::table('payment_reconciliation_findings')->where('order_id', $orderId)->where('provider', $provider)
            ->whereIn('outcome', [self::OUTCOME_REFUNDED, self::OUTCOME_VOIDED])->sum('amount_cents'));

        return max(0, max($refunds, $soFar) - $told);
    }

    /** Whether an outcome says that money went back to the customer. */
    public static function isReversal(?string $outcome): bool
    {
        return $outcome === self::OUTCOME_REFUNDED || $outcome === self::OUTCOME_VOIDED;
    }

    /** Whether an outcome should count as REVENUE in a settlement report. */
    public static function isRevenue(string $outcome): bool
    {
        return $outcome === self::OUTCOME_SUCCESS;
    }
}
