<?php

namespace App\Modules\DamagedStock\Policies;

use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\Identity\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

/**
 * DamageReport authorization policy (docs/19 §Session 5.1 deliverable 4;
 * the docs/05 §4.1 matrix + docs/19 §3.5).
 *
 * The damage.* tokens are NEW in Phase 5 (registered in RolePermissionSeeder
 * in Session 5.1 with their §3.5 grants — asserting the grants by test here
 * prevents a late surprise; the grants GO LIVE as policies enforce them in
 * 5.2+):
 *
 *  - damage.report      → report: ALL five roles (docs/05 §4.1 "Report
 *                         damaged garment — all roles Yes"; floor-level
 *                         action);
 *  - damage.verify      → verify: supervisor (own branch) + admin
 *                         (WF-12 step 2 — the signed hand-off);
 *  - damage.disposition → dispose: admin ONLY (docs/05 §4.1 "Approve
 *                         damage disposition — Main Admin only"; WF-12
 *                         steps 4-6 — repair / supplier return /
 *                         clearance / keep damaged / dispose).
 *
 * View (no dedicated token): any damage.* token grants view — the module's
 * read surfaces scope by custody state (branch → Main Branch crosses
 * branches BY DESIGN; no HasBranchScope on the model), per-session in 5.8.
 *
 * purchase_cost and supplier data are structurally absent from every
 * damage-report payload — the DamagedStock module never reads them.
 */
class DamageReportPolicy
{
    use HandlesAuthorization;

    /**
     * View the damage-report list / inspection board: any damage.* token
     * implies view. Branch + custody scoping is data-level (no
     * HasBranchScope here by design — routing crosses branches).
     */
    public function viewAny(User $user): bool
    {
        return $user->can('damage.report')
            || $user->can('damage.verify')
            || $user->can('damage.disposition');
    }

    /**
     * View a specific damage report. Same token surface as viewAny.
     */
    public function view(User $user, DamageReport $damageReport): Response
    {
        if ($this->viewAny($user)) {
            return Response::allow();
        }

        return Response::deny(__('You do not have permission to view damage reports.'));
    }

    /**
     * Report a damaged garment (WF-12 step 1). damage.report — all five
     * roles. The immediate sale-block semantics (the garment must be
     * un-sellable the instant the report commits) are DamageService's
     * state rules (Session 5.2), not the policy's.
     */
    public function report(User $user): bool
    {
        return $user->can('damage.report');
    }

    /**
     * Verify a damage report (WF-12 step 2 — the supervisor's signed
     * hand-off that authorizes routing to Main Branch). damage.verify:
     * branch_supervisor + main_branch_admin. The own-branch scope is
     * enforced by DamageService (5.2) under the row lock — the policy owns
     * the token only.
     */
    public function verify(User $user, DamageReport $damageReport): bool
    {
        return $user->can('damage.verify');
    }

    /**
     * Take Main-Branch custody of a routed report (WF-12 step 4 — Session
     * 5.3's startInspection). Inspection is the disposition workflow's
     * custody step: same admin-only token as the disposition itself. The
     * Main-Branch-only CONTEXT (the inspector IS the custody taker) is
     * enforced by DamageService under the row lock — the policy owns the
     * token only (the verify/dispose convention).
     */
    public function inspect(User $user, DamageReport $damageReport): bool
    {
        return $user->can('damage.disposition');
    }

    /**
     * Decide/execute the disposition (WF-12 steps 4-6: repair / supplier
     * return / clearance / keep damaged / dispose — admin ONLY). Also the
     * authority for the supplier-rejection re-disposition (Session 5.3).
     */
    public function dispose(User $user, DamageReport $damageReport): bool
    {
        return $user->can('damage.disposition');
    }
}
