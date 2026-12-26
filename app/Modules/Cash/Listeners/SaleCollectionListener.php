<?php

namespace App\Modules\Cash\Listeners;

use App\Modules\Cash\Exceptions\CashLedgerException;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Cash\Services\CashLedgerService;
use App\Modules\Cash\Support\SaleCollectionResult;
use App\Modules\Identity\Models\User;
use App\Modules\Sales\Events\SaleCompleted;
use App\Modules\Sales\Models\PaymentMethod;
use App\Modules\Sales\Models\SaleInvoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * SaleCollectionListener — closes the loop Phase 3 opened (Session 6.3,
 * docs/23 §3.7 decisions 1 + 4, ADR-027): every cash-method `sale_payments`
 * row of a completed sale is posted as ONE `sale_collection` credit on the
 * COMPLETING USER's salesperson account. Cash collected at POS enters
 * drawer custody on the SALESPERSON's account first — that is the premise
 * WF-13's handover (6.2) is built on; the branch account is funded BY
 * handovers, never by sales.
 *
 * WHAT COUNTS AS CASH (decision 14 — forward-only semantics): the payment
 * method's `is_cash_method` flag, READ AT SALE TIME (this handling runs
 * right after the sale commits). bKash / Nagad / bank / card are not drawer
 * cash and never write rows; a partial cash + bKash sale posts exactly its
 * cash leg(s); a fully non-cash sale posts nothing (and provisions no
 * account — a touch that posts nothing is not a touch, decision 8). A
 * deactivated method still resolves (soft-deactivation keeps the row —
 * decision 14) and its flag still decides.
 *
 * THE TRANSACTION + EVENT DISCIPLINE (ADR-021 + decision 4): SaleService
 * dispatches SaleCompleted AFTER the sale's commit; this listener opens
 * its OWN transaction. The sale is IMMUTABLE and can never be rolled back
 * for a cash-posting failure — the ledger row may momentarily lag the sale,
 * but it can never block one. A refused posting is named, logged and
 * reported through SaleCollectionResult (REFUSED) — never a silent skip,
 * never an exception into the POS flow (the sale stands; the missing cash
 * row surfaces on the account-ledger reconciliation / the handover
 * balance, and a manual re-trigger of the event after the admin reactivates
 * the account posts it).
 *
 * THE RE-RECORD GUARD (idempotent per invoice — the OnlinePaymentService
 * pattern: lock the document row, re-verify INSIDE the lock): the INVOICE
 * row is locked FOR UPDATE first (the serialization point of a concurrent
 * double-dispatch), then the guard checks for existing `sale_collection`
 * rows on this `sale_invoice` reference; a re-fired event posts nothing
 * twice. The lock orders duplicate listeners without the UNIQUE index the
 * ledger table does not carry — proven by the two-connection race in
 * tests/Concurrency/SaleCollectionConcurrencyTest.php.
 *
 * MONEY-ONLY: this listener writes NO garment movement and touches no
 * garment status (the Phase 6 rule) — asserted by SaleCollectionTest.
 * Registered by CashServiceProvider::boot() (the module provider
 * convention). Online orders never reach it (they are `online_orders`,
 * not `sale_invoices` — COD is recognized at courier settlement, the
 * Phase 4 boundary that stands untouched).
 */
class SaleCollectionListener
{
    public function __construct(protected CashLedgerService $ledger) {}

    public function handle(SaleCompleted $event): SaleCollectionResult
    {
        $invoice = $event->invoice->load('payments');

        // @deferred(Phase 8): offline-synced invoices are NOT posted here —
        // the offline sync engine owns when offline cash is recognized.
        if ($invoice->is_offline_sale) {
            return new SaleCollectionResult(
                SaleCollectionResult::SKIPPED,
                cashLegCount: 0,
                reason: 'offline sale — Phase 8 owns offline cash recognition',
            );
        }

        $legs = $this->cashLegs($invoice);

        if ($legs === []) {
            return new SaleCollectionResult(
                SaleCollectionResult::NO_CASH,
                cashLegCount: 0,
                reason: 'no cash-method payment rows — nothing entered drawer custody',
            );
        }

        try {
            $rows = $this->post($invoice, $legs);
        } catch (CashLedgerException $e) {
            // THE NAMED FAILURE MODE (decision 4 + decision 8): the ledger
            // refused — typically an INACTIVE salesperson account (the admin
            // off-switch refuses NEW postings). The whole listener
            // transaction rolled back (zero rows, no drifted mirror); the
            // committed sale stands. Logged with the invoice, the legs and
            // the reason — never silent.
            Log::warning('Sale collection REFUSED — the committed sale stands, no cash row written', [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'salesperson_id' => $invoice->salesperson_id,
                'cash_legs' => $legs,
                'reason' => $e->getMessage(),
            ]);

            return new SaleCollectionResult(
                SaleCollectionResult::REFUSED,
                cashLegCount: count($legs),
                reason: $e->getMessage(),
            );
        }

        if ($rows === null) {
            return new SaleCollectionResult(
                SaleCollectionResult::ALREADY_RECORDED,
                cashLegCount: count($legs),
                reason: 'collection rows already exist for this invoice — nothing re-posted (idempotent per invoice)',
            );
        }

        return new SaleCollectionResult(SaleCollectionResult::POSTED, rows: $rows, cashLegCount: count($legs));
    }

    /**
     * The cash-method payment rows of the invoice — the exact legs that
     * will be credited, in payment-row order.
     *
     * @return array<int, array{payment_id: int, method: string, amount: float}>
     */
    protected function cashLegs(SaleInvoice $invoice): array
    {
        $legs = [];

        foreach ($invoice->payments as $payment) {
            $method = PaymentMethod::findByName((string) $payment->payment_method);

            // Non-cash rails never enter drawer custody. An unresolvable
            // method name (SaleService validates existence at sale time —
            // only data corruption produces one) is never credited either.
            if ($method === null || ! $method->is_cash_method) {
                continue;
            }

            $amount = round((float) $payment->amount, 2);

            // The amount <> 0 CHECK's mirror: a zero row is not money that
            // moved (SaleService refuses zero payments; legacy rows only).
            if ($amount <= 0) {
                continue;
            }

            $legs[] = [
                'payment_id' => (int) $payment->id,
                'method' => (string) $payment->payment_method,
                'amount' => $amount,
            ];
        }

        return $legs;
    }

    /**
     * Post the legs in the listener's OWN transaction, under the invoice
     * row lock, after the re-record guard.
     *
     * @param  array<int, array{payment_id: int, method: string, amount: float}>  $legs
     * @return array<int, CashTransaction>|null the posted rows, or NULL when the re-record guard found them already written
     */
    protected function post(SaleInvoice $invoice, array $legs): ?array
    {
        return DB::transaction(function () use ($invoice, $legs) {
            // (1) The INVOICE row locks FIRST — the serialization point of
            // a concurrent double-dispatch (documents before accounts).
            // The invoice is immutable; the lock protects nothing of its
            // own, it ORDERS the duplicate listeners.
            SaleInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            // (2) The re-record guard, re-verified UNDER the lock: a
            // re-fired event for an invoice that already has collection
            // rows posts nothing.
            $alreadyRecorded = CashTransaction::query()
                ->where('reference_type', CashTransaction::REFERENCE_TYPE_SALE_INVOICE)
                ->where('reference_id', $invoice->id)
                ->where('transaction_type', CashTransaction::TYPE_SALE_COLLECTION)
                ->exists();

            if ($alreadyRecorded) {
                return;
            }

            // (3) The completing user's salesperson account — lazily
            // provisioned at this first touch (decision 8), created INSIDE
            // this transaction (a refusal rolls the provisioning back with
            // everything else — the 6.2 initiate precedent).
            $user = User::findOrFail($invoice->salesperson_id);
            $account = $this->ledger->resolveSalespersonAccount($user);

            // (4) ONE `sale_collection` credit per cash-method payment row:
            // reference `sale_invoice`, the actor is the completing user,
            // performed_at stamped APP-SIDE by the ledger (decision 16),
            // the notes naming the method and the payment row.
            $rows = [];

            foreach ($legs as $index => $leg) {
                $rows[] = $this->ledger->post(
                    $account,
                    CashTransaction::TYPE_SALE_COLLECTION,
                    $leg['amount'],
                    CashTransaction::REFERENCE_TYPE_SALE_INVOICE,
                    $invoice->id,
                    $user,
                    $this->legNotes($invoice, $leg, $index + 1, count($legs)),
                );
            }

            return $rows;
        });
    }

    /**
     * @param  array{payment_id: int, method: string, amount: float}  $leg
     */
    protected function legNotes(SaleInvoice $invoice, array $leg, int $position, int $total): string
    {
        $method = PaymentMethod::findByName($leg['method']);
        $label = $method !== null ? (string) $method->display_name : $leg['method'];

        return sprintf(
            'Sale %s cash collection via %s (payment #%d%s)',
            $invoice->invoice_number,
            $label,
            $leg['payment_id'],
            $total > 1 ? sprintf(', cash leg %d of %d', $position, $total) : '',
        );
    }
}
