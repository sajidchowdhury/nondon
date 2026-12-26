<?php

namespace App\Modules\Expenses\Http\Controllers;

use App\Modules\Expenses\Models\Expense;
use App\Modules\Expenses\Services\ExpenseService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/**
 * Streams an expense's evidence file from the PRIVATE disk (Session 6.5 —
 * WF-22 step 3, docs/23 §3.7 decision 9).
 *
 * GET /expenses/{expense}/evidence
 *
 * The file lives on the `local` disk (storage/app/private) — NEVER the
 * public disk, never the public storage symlink — so this authorized
 * controller is the ONLY way to reach it. ExpensePolicy::view owns the
 * scope: the submitter's own rows, the admin (approver) everything, a
 * same-branch supervisor their branch's rows; every other role 403s.
 * A row without evidence, or a missing file, is a 404 — the existence of
 * evidence is not disclosed to anyone who may not view the expense.
 *
 * Session 6.5's ONLY route (the expense screens arrive in 6.8); the five-
 * role matrix is pinned by tests/Feature/Expenses/ExpenseTest.php.
 */
class ExpenseEvidenceController
{
    public function __invoke(Expense $expense)
    {
        Gate::authorize('view', $expense);

        abort_if($expense->evidence_path === null, 404);

        $disk = Storage::disk(ExpenseService::EVIDENCE_DISK);

        abort_unless($disk->exists($expense->evidence_path), 404);

        $extension = strtolower(pathinfo($expense->evidence_path, PATHINFO_EXTENSION));

        return $disk->download(
            $expense->evidence_path,
            $expense->expense_number.'-evidence'.($extension !== '' ? '.'.$extension : '')
        );
    }
}
