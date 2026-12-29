<?php

namespace App\Modules\Expenses\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Cash\Exceptions\CashClosingException;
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
 * ExpenseService — WF-22 as a service (docs/23 §Session 6.5, §3.7 decision
 * 9): the branch supervisor submits (own branch), the Main Branch Admin
 * approves (ONE `expense` debit on the branch's cash account, under the
 * lock, in the same transaction) or rejects (reason recorded, no cash);
 * evidence uploads to the PRIVATE disk; approved/rejected rows are
 * IMMUTABLE. NO UI — 6.8 builds it.
 *
 * SUBMISSION (WF-22 steps 1-5) is CREATE-INERT: the `pending` row moves no
 * money (tested — the money event is the approval). The EXP number is
 * FY-scoped by the expense's BUSINESS date (decision 15: numbering against
 * a closed FY is structurally impossible — refused with the named message
 * BEFORE anything is written or stored). Evidence is optional; when given
 * it is validated against the config bounds (size + content-guessed type)
 * and stored on the `local` disk — root storage/app/private, NEVER the
 * public disk or the public symlink — under expenses/{FY}/{branch}/…; the
 * stored path is written on the row; if the booking transaction fails, the
 * stored file is deleted again (no orphan, no row pointing at nothing).
 *
 * APPROVAL (WF-22 step 7) is the MONEY EVENT — ONE transaction: the
 * expense row locks (state re-verified under it: pending only), status →
 * `approved` + approved_by/at, ONE `expense` DEBIT on the branch's cash
 * account through CashLedgerService (reference `expense`, actor the admin,
 * balance_after under the account lock — documents first, accounts last).
 * The debit is NOT balance-gated (ADR-025: an approved expense is a
 * settlement fact; the branch mirror may go below zero — documented +
 * tested). The account is the branch's CLOSING account (the 6.4 one
 * definition — the 'branch' drawer for a physical branch, the
 * 'online_channel' account for the online channel), so the closing formula
 * (ADR-028: every row on the closing account counts) sees the expense.
 *
 * REJECTION (WF-22 step 7) records the reason and moves NO money.
 *
 * IMMUTABILITY (WF-22 step 8): approved/rejected rows have NO edit or
 * delete path — the service exposes exactly submit / approve / reject; a
 * mistaken approval is corrected by a NEW expense referencing the old one
 * in its description (documentation, never mutation).
 *
 * EVENT + AUDIT DISCIPLINE (ADR-021): `expense.submit` / `expense.approve`
 * / `expense.reject` land INSIDE their transactions (category `expenses`,
 * reference `expense`); ExpenseSubmitted / ExpenseApproved /
 * ExpenseRejected dispatch AFTER the commit only.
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
     * WF-22 steps 1-5 — submit an expense for the actor's own branch.
     *
     * @throws ExpenseException every refusal above, each named
     * @throws ValidationException the closed-FY refusal (ExpenseNumberService — the sales precedent)
     */
    public function submit(User $submitter, Branch $branch, string $category, float $amount, string $expenseDate, ?string $description = null, ?UploadedFile $evidence = null): Expense
    {
        if (! $submitter->can('expense.submit')) {
            throw ExpenseException::submitUnauthorized($submitter);
        }

        if ((int) $submitter->assigned_branch_id !== (int) $branch->id) {
            throw ExpenseException::notYourBranch($submitter, $branch);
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
            $expense = DB::transaction(function () use ($submitter, $branch, $category, $amount, $date, $description, $evidencePath, $fiscalYear) {
                $number = $this->numbers->generateNextExpenseNumber($fiscalYear);

                $expense = Expense::create([
                    'expense_number' => $number,
                    'branch_id' => $branch->id,
                    'category' => $category,
                    'amount' => $amount,
                    'expense_date' => $date->toDateString(),
                    'description' => $description,
                    'evidence_path' => $evidencePath,
                    'submitted_by' => $submitter->id,
                    'submitted_at' => now(), // app-side stamp (decision 16)
                    'created_at' => now(),   // app-side stamp (decision 16)
                    'status' => Expense::STATUS_PENDING,
                ]);

                // Audit INSIDE the transaction.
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
                        'status' => Expense::STATUS_PENDING,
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

        // Domain event AFTER the commit only (ADR-021).
        event(new ExpenseSubmitted(
            expenseId: (int) $expense->id,
            expenseNumber: $expense->expense_number,
            branchId: (int) $expense->branch_id,
            amount: (float) $expense->amount,
            submittedBy: (int) $submitter->id,
        ));

        return $expense->fresh();
    }

    /**
     * WF-22 step 7 — the admin approves: status + ONE branch debit in the
     * SAME transaction. The debit is not balance-gated (ADR-025).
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
     * WF-22 step 7 — the admin rejects: the reason is recorded, NO money
     * moves.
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
