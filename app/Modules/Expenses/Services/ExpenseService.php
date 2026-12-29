<?php

namespace App\Modules\Expenses\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Cash\Exceptions\CashClosingException;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Cash\Services\CashLedgerService;
use App\Modules\Cash\Services\CashQueryService;
use App\Modules\Expenses\Events\ExpenseApproved;
use App\Modules\Expenses\Events\ExpenseRejected;
use App\Modules\Expenses\Events\ExpenseSubmitted;
use App\Modules\Expenses\Exceptions\ExpenseException;
use App\Modules\Expenses\Models\Expense;
use App\Modules\Expenses\Models\ExpenseCategory;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Organization\Services\FiscalYearService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * ExpenseService — the expense flow as a service (docs/23 §Session 6.5,
 * §3.7 decision 9 — AMENDED by the owner's decision of 2026-12-29).
 *
 * THE OWNER'S DECISION ("i made an expense but its gone to pending stage,
 * why? no need to change status here just direct"): an expense is
 * RECORDED AND PAID IN ONE STEP. WF-22's pending → approve stage is gone
 * from the booking path — the row is born `approved` (the word the ledger
 * and the reports already know; on screen it reads "Paid"), approved_by /
 * approved_at are the booker and the moment of booking, and ONE `expense`
 * debit leaves the cash box that physically paid, all in the SAME
 * transaction. The audit entry (`expense.submit`) carries the money facts;
 * ExpenseSubmitted and ExpenseApproved dispatch AFTER the commit only.
 *
 * WHO PAYS (migration 000106 `paid_from`) — the booker's "cash in hand"
 * must drop the moment they book, or the balance on screen is a lie:
 *
 *  - 'till'   — the booker's own cash in hand (their salesperson account).
 *               Refused BY NAME when the box holds less than the amount:
 *               the custody gate of the handover flow — you cannot pay out
 *               cash you do not hold. A salesperson account can never go
 *               below zero through an expense.
 *  - 'drawer' — the branch's CLOSING account (the 6.4 one definition —
 *               the 'branch' drawer for a physical branch, the
 *               'online_channel' account for the online channel), so the
 *               closing formula (ADR-028: every row on the closing account
 *               counts) sees it. NOT balance-gated (ADR-025: the branch
 *               mirror may go below zero — documented + tested).
 *  - null     — AUTOMATIC: the till when the booker holds enough, the
 *               drawer otherwise.
 *
 * PRE-DECISION PENDING ROWS: approve() / reject() remain exactly as they
 * were — an expense that was already `pending` when the decision landed can
 * still be settled (the admin pays it from the drawer, or refuses it).
 * Nothing creates a pending row any more.
 *
 * Evidence uploads to the PRIVATE disk; approved/rejected rows are
 * IMMUTABLE. The EXP number is FY-scoped by the expense's BUSINESS date
 * (decision 15: numbering against a closed FY is structurally impossible —
 * refused with the named message BEFORE anything is written or stored).
 * Evidence is optional; when given it is validated against the config
 * bounds (size + content-guessed type) and stored on the `local` disk —
 * root storage/app/private, NEVER the public disk or the public symlink —
 * under expenses/{FY}/{branch}/…; the stored path is written on the row; if
 * the booking transaction fails, the stored file is deleted again (no
 * orphan, no row pointing at nothing).
 *
 * IMMUTABILITY (WF-22 step 8): approved/rejected rows have NO edit or
 * delete path — the service exposes exactly submit / approve / reject; a
 * mistaken expense is corrected by a NEW expense referencing the old one
 * in its description (documentation, never mutation).
 *
 * EVENT + AUDIT DISCIPLINE (ADR-021): `expense.submit` / `expense.approve`
 * / `expense.reject` land INSIDE their transactions (category `expenses`,
 * reference `expense`); the domain events dispatch AFTER the commit only.
 */
class ExpenseService
{
    /** The private disk evidence lives on (root storage/app/private). */
    public const EVIDENCE_DISK = 'local';

    public function __construct(
        protected ExpenseNumberService $numbers,
        protected FiscalYearService $fiscalYears,
        protected CashLedgerService $ledger,
        protected CashQueryService $queries,
    ) {}

    /**
     * Record an expense for the actor's own branch — and PAY it, in ONE
     * transaction (the owner's decision, 2026-12-29).
     *
     * The document row is written `approved` with approved_by/at = the
     * booker and the moment of booking; ONE `expense` debit leaves the
     * paying cash box through CashLedgerService::post() (account locked,
     * balance_after under the lock). For the till payer the balance is
     * re-read UNDER that lock before anything is written — a concurrent
     * handover or expense may have emptied the box since the screen looked.
     *
     * @param  string|null  $paidFrom  Expense::PAID_FROM_TILL, Expense::PAID_FROM_DRAWER, or null = automatic
     *                                 (the till when the booker holds enough, the drawer otherwise)
     *
     * @throws ExpenseException every refusal above, each named
     * @throws ValidationException the closed-FY refusal (ExpenseNumberService — the sales precedent)
     */
    public function submit(User $submitter, Branch $branch, string $category, float $amount, string $expenseDate, ?string $description = null, ?UploadedFile $evidence = null, ?string $paidFrom = null): Expense
    {
        if (! $submitter->can('expense.submit')) {
            throw ExpenseException::submitUnauthorized($submitter);
        }

        if ((int) $submitter->assigned_branch_id !== (int) $branch->id) {
            throw ExpenseException::notYourBranch($submitter, $branch);
        }

        if ($paidFrom !== null && ! in_array($paidFrom, [Expense::PAID_FROM_TILL, Expense::PAID_FROM_DRAWER], true)) {
            throw ExpenseException::invalidPaidFrom($paidFrom);
        }

        $category = trim($category);

        if ($category === '' || mb_strlen($category) > 100) {
            throw ExpenseException::categoryRequired();
        }

        // The category is a MANAGED head (owner request, 2026-12-29): the form
        // offers the active heads only, and a name that is not one of them is
        // refused here as well — the rule lives in the service, not the view.
        if (! ExpenseCategory::query()->active()->whereRaw('LOWER(name) = ?', [mb_strtolower($category)])->exists()) {
            throw ExpenseException::unknownCategory($category);
        }

        $amount = round($amount, 2);

        if ($amount <= 0) {
            throw ExpenseException::invalidAmount($amount);
        }

        $date = $this->parseExpenseDate($expenseDate);

        $fiscalYear = $this->fiscalYears->findContainingDate($date);

        if ($fiscalYear === null) {
            throw ExpenseException::noFiscalYear($expenseDate);
        }

        // The closed-FY gate fires BEFORE any file is stored or row written
        // (the same named refusal the numberer applies, decision 15).
        $this->numbers->assertOpen($fiscalYear);

        $description = trim((string) $description);
        $description = $description === '' ? null : $description;

        // Validated + stored BEFORE the booking transaction; deleted again
        // if the booking fails.
        $evidencePath = $this->storeEvidence($evidence, $fiscalYear, $branch);

        try {
            $expense = DB::transaction(function () use ($submitter, $branch, $category, $amount, $date, $description, $evidencePath, $fiscalYear, $paidFrom) {
                // WHO PAYS — decided inside the transaction; a till payer is
                // locked here so the balance read below is the serialized
                // truth (the account is re-locked by post() in this same
                // transaction — same row, same order).
                [$payer, $payerKind] = $this->resolvePayer($submitter, $branch, $amount, $paidFrom);

                $number = $this->numbers->generateNextExpenseNumber($fiscalYear);

                $now = now();

                $expense = Expense::create([
                    'expense_number' => $number,
                    'branch_id' => $branch->id,
                    'category' => $category,
                    'amount' => $amount,
                    'expense_date' => $date->toDateString(),
                    'description' => $description,
                    'evidence_path' => $evidencePath,
                    'submitted_by' => $submitter->id,
                    'submitted_at' => $now,   // app-side stamp (decision 16)
                    'created_at' => $now,     // app-side stamp (decision 16)
                    'status' => Expense::STATUS_APPROVED,
                    'approved_by' => $submitter->id,
                    'approved_at' => $now,    // app-side stamp (decision 16)
                    'paid_from' => $payerKind,
                ]);

                // THE MONEY — ONE `expense` debit through the ONE ledger
                // writer (balance_after under the lock). Never refused for
                // balance on the drawer (ADR-025); the till was gated above.
                $debit = $this->ledger->post(
                    $payer,
                    CashTransaction::TYPE_EXPENSE,
                    -$amount,
                    CashTransaction::REFERENCE_TYPE_EXPENSE,
                    $expense->id,
                    $submitter,
                    sprintf(
                        'Expense %s paid (%s) — %s',
                        $number,
                        $category,
                        $payerKind === Expense::PAID_FROM_TILL ? "from the booker's cash in hand" : 'from the branch drawer'
                    )
                );

                // Audit INSIDE the transaction — the money facts travel with
                // the document's own entry.
                event(new AuditableEvent('expense.submit', [
                    'category' => 'expenses',
                    'reference_type' => CashTransaction::REFERENCE_TYPE_EXPENSE,
                    'reference_id' => $expense->id,
                    'new_values' => [
                        'expense_number' => $number,
                        'branch_id' => $branch->id,
                        'category' => $category,
                        'amount' => $amount,
                        'expense_date' => $date->toDateString(),
                        'fiscal_year_id' => $fiscalYear->id,
                        'evidence_path' => $evidencePath,
                        'has_evidence' => $evidencePath !== null,
                        'status' => Expense::STATUS_APPROVED,
                        'paid_from' => $payerKind,
                        'approved_by' => $submitter->id,
                        'cash_account_id' => $payer->id,
                        'cash_transaction_id' => $debit->id,
                        'balance_after' => (float) $debit->balance_after,
                    ],
                    'reason' => $description,
                    'user_id' => $submitter->id,
                    'branch_id' => $branch->id,
                ]));

                return $expense;
            });
        } catch (Throwable $e) {
            if ($evidencePath !== null) {
                Storage::disk(self::EVIDENCE_DISK)->delete($evidencePath);
            }

            throw $e;
        }

        // Domain events AFTER the commit only (ADR-021) — the document was
        // created and its money left in the same transaction, so both facts
        // are announced together.
        event(new ExpenseSubmitted(
            expenseId: (int) $expense->id,
            expenseNumber: $expense->expense_number,
            branchId: (int) $expense->branch_id,
            amount: (float) $expense->amount,
            submittedBy: (int) $submitter->id,
        ));

        event(new ExpenseApproved(
            expenseId: (int) $expense->id,
            expenseNumber: $expense->expense_number,
            branchId: (int) $expense->branch_id,
            amount: (float) $expense->amount,
            approvedBy: (int) $submitter->id,
        ));

        return $expense->fresh();
    }

    /**
     * The cash box that pays — and which kind it is.
     *
     * The AUTOMATIC rule: the booker's own cash in hand when it holds the
     * whole amount, the branch drawer otherwise. An explicit 'till' is the
     * booker's own choice and is refused by name when the box is too small
     * (or does not exist yet — no account, no cash). The till row is LOCKED
     * for the balance read: the caller is inside its transaction and post()
     * re-locks the same row right after.
     *
     * @return array{0: CashAccount, 1: string} the paying account + Expense::PAID_FROM_*
     *
     * @throws ExpenseException tillTooSmall / cashAccountMissing
     */
    protected function resolvePayer(User $submitter, Branch $branch, float $amount, ?string $paidFrom): array
    {
        if ($paidFrom !== Expense::PAID_FROM_DRAWER) {
            $till = $this->queries->salespersonAccount($submitter);

            if ($till !== null) {
                $till = CashAccount::query()->whereKey($till->id)->lockForUpdate()->firstOrFail();
            }

            $held = $till === null ? 0.0 : round((float) $till->current_balance, 2);

            if ($till !== null && $till->is_active && $held >= $amount) {
                return [$till, Expense::PAID_FROM_TILL];
            }

            if ($paidFrom === Expense::PAID_FROM_TILL) {
                throw ExpenseException::tillTooSmall($held, $amount);
            }
        }

        // The branch's CLOSING account (the 6.4 one definition) — the debit
        // lands where the closing formula reads.
        try {
            return [$this->queries->closingAccountFor($branch), Expense::PAID_FROM_DRAWER];
        } catch (CashClosingException) {
            throw ExpenseException::cashAccountMissing($branch);
        }
    }

    /**
     * Settle a PRE-DECISION pending row — the admin pays it: status + ONE
     * branch-drawer debit in the SAME transaction (not balance-gated,
     * ADR-025). Since the owner's decision of 2026-12-29 nothing creates a
     * pending row (submit() records AND pays); this path exists so an
     * expense that was already pending when the decision landed can still
     * be settled.
     *
     * @return array{0: Expense, 1: CashTransaction} the approved expense + the debit row
     *
     * @throws ExpenseException every refusal above, each named
     */
    public function approve(Expense $expense, User $admin, ?string $note = null): array
    {
        if (! $admin->can('expense.approve')) {
            throw ExpenseException::approveUnauthorized($admin);
        }

        $note = trim((string) $note);
        $note = $note === '' ? null : $note;

        [$approved, $debit] = DB::transaction(function () use ($expense, $admin, $note) {
            // (1) The DOCUMENT row locks FIRST; the state is re-verified
            // UNDER the lock (exactly one approval per expense).
            $locked = Expense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== Expense::STATUS_PENDING) {
                throw ExpenseException::notPending($locked);
            }

            $branch = Branch::findOrFail($locked->branch_id);

            // The branch's CLOSING account (the 6.4 one definition) — the
            // debit lands where the closing formula reads.
            try {
                $account = $this->queries->closingAccountFor($branch);
            } catch (CashClosingException) {
                throw ExpenseException::cashAccountMissing($branch);
            }

            // (2) The approval facts, written ONCE.
            $locked->update([
                'status' => Expense::STATUS_APPROVED,
                'approved_by' => $admin->id,
                'approved_at' => now(), // app-side stamp (decision 16)
            ]);

            // (3) THE MONEY — ONE `expense` debit through the ONE ledger
            // writer (account locked after the document; balance_after
            // under the lock; never refused for balance).
            $amount = round((float) $locked->amount, 2);

            $debit = $this->ledger->post(
                $account,
                CashTransaction::TYPE_EXPENSE,
                -$amount,
                CashTransaction::REFERENCE_TYPE_EXPENSE,
                $locked->id,
                $admin,
                sprintf('Expense %s approved (%s)%s', $locked->expense_number, $locked->category, $note !== null ? ' — '.$note : '')
            );

            // (4) Audit INSIDE the transaction.
            event(new AuditableEvent('expense.approve', [
                'category' => 'expenses',
                'reference_type' => CashTransaction::REFERENCE_TYPE_EXPENSE,
                'reference_id' => $locked->id,
                'new_values' => [
                    'expense_number' => $locked->expense_number,
                    'status' => Expense::STATUS_APPROVED,
                    'approved_by' => $admin->id,
                    'amount' => $amount,
                    'cash_account_id' => $account->id,
                    'cash_transaction_id' => $debit->id,
                    'balance_after' => (float) $debit->balance_after,
                ],
                'reason' => $note,
                'user_id' => $admin->id,
                'branch_id' => (int) $locked->branch_id,
            ]));

            return [$locked, $debit];
        });

        // Domain event AFTER the commit only (ADR-021).
        event(new ExpenseApproved(
            expenseId: (int) $approved->id,
            expenseNumber: $approved->expense_number,
            branchId: (int) $approved->branch_id,
            amount: (float) $approved->amount,
            approvedBy: (int) $admin->id,
        ));

        return [$approved->fresh(), $debit];
    }

    /**
     * Refuse a PRE-DECISION pending row — the reason is recorded, NO money
     * moves (the counterpart of the legacy approve() above).
     *
     * @throws ExpenseException every refusal above, each named
     */
    public function reject(Expense $expense, User $admin, string $reason): Expense
    {
        if (! $admin->can('expense.approve')) {
            throw ExpenseException::approveUnauthorized($admin);
        }

        $reason = trim($reason);

        if ($reason === '') {
            throw ExpenseException::rejectionReasonRequired();
        }

        $rejected = DB::transaction(function () use ($expense, $admin, $reason) {
            $locked = Expense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== Expense::STATUS_PENDING) {
                throw ExpenseException::notPending($locked);
            }

            $locked->update([
                'status' => Expense::STATUS_REJECTED,
                'rejected_by' => $admin->id,
                'rejected_at' => now(), // app-side stamp (decision 16)
                'rejection_reason' => $reason,
            ]);

            event(new AuditableEvent('expense.reject', [
                'category' => 'expenses',
                'reference_type' => CashTransaction::REFERENCE_TYPE_EXPENSE,
                'reference_id' => $locked->id,
                'new_values' => [
                    'expense_number' => $locked->expense_number,
                    'status' => Expense::STATUS_REJECTED,
                    'rejected_by' => $admin->id,
                    'amount' => (float) $locked->amount,
                    'rejection_reason' => $reason,
                ],
                'reason' => $reason,
                'user_id' => $admin->id,
                'branch_id' => (int) $locked->branch_id,
            ]));

            return $locked;
        });

        event(new ExpenseRejected(
            expenseId: (int) $rejected->id,
            expenseNumber: $rejected->expense_number,
            branchId: (int) $rejected->branch_id,
            amount: (float) $rejected->amount,
            rejectedBy: (int) $admin->id,
            reason: $reason,
        ));

        return $rejected->fresh();
    }

    /*
    |--------------------------------------------------------------------------
    | Evidence — the PRIVATE disk
    |--------------------------------------------------------------------------
    */

    /**
     * Validate the optional evidence against the config bounds and store it
     * on the private disk under expenses/{FY prefix}/{branch code}/… — the
     * stored (relative) path goes on the row. Returns NULL when no evidence
     * was attached.
     *
     * @throws ExpenseException evidence_too_large / evidence_type_rejected / evidence_upload_failed
     */
    protected function storeEvidence(?UploadedFile $evidence, FiscalYear $fiscalYear, Branch $branch): ?string
    {
        if ($evidence === null) {
            return null;
        }

        if (! $evidence->isValid()) {
            throw ExpenseException::evidenceUploadFailed(sprintf('the upload did not complete (error code %d)', $evidence->getError()));
        }

        $maxKb = (int) config('nondon.expenses.evidence_max_kb');
        $sizeKb = (int) ceil($evidence->getSize() / 1024);

        if ($sizeKb > $maxKb) {
            throw ExpenseException::evidenceTooLarge($sizeKb, $maxKb);
        }

        $allowed = (array) config('nondon.expenses.evidence_allowed_extensions', []);

        // The type is read from the file CONTENT (the guessed extension),
        // never from the client-supplied name.
        $extension = strtolower((string) ($evidence->guessExtension() ?? $evidence->getClientOriginalExtension()));

        if (! in_array($extension, $allowed, true)) {
            throw ExpenseException::evidenceTypeRejected($extension, $allowed);
        }

        $directory = 'expenses/'.$fiscalYear->serial_prefix.'/'.$branch->code;

        try {
            $path = $evidence->store($directory, self::EVIDENCE_DISK);
        } catch (Throwable $e) {
            throw ExpenseException::evidenceUploadFailed($e->getMessage());
        }

        if (! is_string($path) || $path === '') {
            throw ExpenseException::evidenceUploadFailed('the disk returned no path');
        }

        return $path;
    }

    /*
    |--------------------------------------------------------------------------
    | Guards
    |--------------------------------------------------------------------------
    */

    /**
     * A real calendar day, in application time; an expense has not happened
     * in the future.
     */
    protected function parseExpenseDate(string $expenseDate): Carbon
    {
        try {
            $date = Carbon::createFromFormat('Y-m-d', $expenseDate, config('app.timezone'));
        } catch (\Exception) {
            throw ExpenseException::invalidExpenseDate($expenseDate);
        }

        if ($date === false || $date->format('Y-m-d') !== $expenseDate) {
            throw ExpenseException::invalidExpenseDate($expenseDate);
        }

        if ($date->copy()->startOfDay()->gt(now()->startOfDay())) {
            throw ExpenseException::futureExpenseDate($expenseDate);
        }

        return $date;
    }
}
