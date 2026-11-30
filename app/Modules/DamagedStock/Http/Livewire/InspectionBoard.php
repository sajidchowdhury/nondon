<?php

namespace App\Modules\DamagedStock\Http\Livewire;

use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\DamagedStock\Services\DamageService;
use App\Modules\Inventory\Models\InventoryMovement;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * InspectionBoard — the Main-Branch custody surface (Session 5.8, docs/19
 * §Session 5.8 deliverable 1).
 *
 * THREE QUEUES (custody state, not a date window):
 *  A. AWAITING CUSTODY — verified reports routed to Main Branch
 *     (disposition = send_to_main): the branch's submission facts the
 *     garment physically awaits reception for; the custody-confirmation
 *     action (startInspection — the `inspection_start` movement
 *     damaged → under_inspection at Main's INSPECTION area) renders for
 *     damage.disposition holders (admin — the policy's inspect token);
 *  B. IN CUSTODY / UNDER INSPECTION — reports taken into custody
 *     (status = inspected, disposition = send_to_main): the garment is
 *     under_inspection at Main; INSPECTOR ATTRIBUTION is displayed (the
 *     inspection_start movement's performer — the custody taker);
 *  C. THE OUTCOMES TRAIL — reports with a decided/rejected disposition.
 *     ADR-018: the trail is an aggregate history window — NON-ADMIN roles
 *     are pinned to TODAY server-side (disposition_at), the date inputs
 *     are disabled in the UI, and any crafted (stale-widened) Livewire
 *     update is IGNORED; the admin may query an arbitrary range.
 *
 * SCOPE (the policy's custody-state note): the board's queues are visible
 * to any damage.* token holder (viewAny) — but the DATA is scoped:
 *  - main_branch_admin: all branches;
 *  - every other role: reports reported at the user's assigned branch —
 *    the routing branch watches its garments' custody journey (the
 *    document ownership never moves; the garment does).
 *
 * The custody action itself is damage.disposition × the service's
 * Main-Branch-context rule (5.3's named "Main Branch only" rejection —
 * a non-Main actor can never take custody even if the token were there).
 *
 * purchase_cost and supplier data are structurally absent.
 */
class InspectionBoard extends Component
{
    use WithPagination;

    public string $trailDateFrom = '';

    public string $trailDateTo = '';

    public string $actionError = '';

    public string $actionSuccess = '';

    public function mount(): void
    {
        $this->authorize('viewAny', DamageReport::class);

        // Non-admins start pinned to today (ADR-018) on the outcomes trail.
        if (! auth()->user()?->hasRole('main_branch_admin')) {
            $today = now()->toDateString();
            $this->trailDateFrom = $today;
            $this->trailDateTo = $today;
        }
    }

    public function updatingTrailDateFrom(): void
    {
        $this->resetPage('trailPage');
    }

    public function updatingTrailDateTo(): void
    {
        $this->resetPage('trailPage');
    }

    /** WF-12 step 4 — take Main-Branch custody (the `inspection_start` movement). */
    public function takeCustody(int $reportId, DamageService $service): void
    {
        $this->actionError = '';
        $this->actionSuccess = '';

        $report = DamageReport::find($reportId);

        if (! $report) {
            $this->actionError = __('Damage report :number no longer exists.', ['number' => '#'.$reportId]);

            return;
        }

        try {
            $inspected = $service->startInspection($report->fresh(), auth()->user());
        } catch (AuthorizationException $e) {
            $this->actionError = $e->getMessage();

            return;
        } catch (ValidationException $e) {
            foreach ($e->errors() as $messages) {
                foreach ((array) $messages as $message) {
                    $this->actionError = $message;
                }
            }

            return;
        }

        $this->actionSuccess = __('Damage report :number taken into Main Branch custody — the garment is under inspection.', [
            'number' => $inspected->report_number,
        ]);
    }

    public function render()
    {
        $this->authorize('viewAny', DamageReport::class);

        $user = auth()->user();
        $isAdmin = $user?->hasRole('main_branch_admin');

        // The scope closure (admin all; others their reporting branch).
        $scope = fn ($query) => $isAdmin
            ? $query
            : $query->where('branch_id', $user?->assigned_branch_id);

        // A. AWAITING CUSTODY — verified + send_to_main.
        $awaitingCustody = DamageReport::query()
            ->with([
                'garment:id,barcode,fiscal_year_serial,current_status,product_id,product_size_id',
                'garment.product:id,code,name',
                'garment.productSize:id,size_label',
                'branch:id,name,code',
                'verifier:id,username,full_name',
            ])
            ->where('status', DamageReport::STATUS_VERIFIED)
            ->where('disposition', DamageReport::DISPOSITION_SEND_TO_MAIN)
            ->tap($scope)
            ->orderBy('verified_at')
            ->orderBy('id')
            ->get();

        // B. IN CUSTODY / UNDER INSPECTION — inspected + send_to_main, with
        //    the custody taker's attribution (the inspection_start movement).
        $inCustody = DamageReport::query()
            ->with([
                'garment:id,barcode,fiscal_year_serial,current_status,product_id,product_size_id',
                'garment.product:id,code,name',
                'garment.productSize:id,size_label',
                'branch:id,name,code',
                'verifier:id,username,full_name',
            ])
            ->where('status', DamageReport::STATUS_INSPECTED)
            ->where('disposition', DamageReport::DISPOSITION_SEND_TO_MAIN)
            ->tap($scope)
            ->orderBy('id')
            ->get();

        $custodyMovements = InventoryMovement::query()
            ->where('movement_type', InventoryMovement::TYPE_INSPECTION_START)
            ->where('reference_type', 'damage_report')
            ->whereIn('reference_id', $inCustody->pluck('id')->all() ?: [0])
            ->with('performedBy:id,username,full_name')
            ->get()
            ->keyBy('reference_id');

        // C. THE OUTCOMES TRAIL — decided dispositions (ADR-018 window).
        $trail = DamageReport::query()
            ->with([
                'garment:id,barcode,fiscal_year_serial,current_status,product_id,product_size_id',
                'garment.product:id,code,name',
                'branch:id,name,code',
                'dispositionBy:id,username,full_name',
            ])
            ->whereNotIn('disposition', [DamageReport::DISPOSITION_PENDING, DamageReport::DISPOSITION_SEND_TO_MAIN])
            ->whereNotNull('disposition_at')
            ->tap($scope);

        // ADR-018. For non-admins the submitted values are IGNORED — the
        // server pins the trail window to today, so a crafted Livewire
        // update cannot widen the view (the 3.12.8/4.4/5.5 pattern).
        $dateFrom = $isAdmin ? $this->trailDateFrom : now()->toDateString();
        $dateTo = $isAdmin ? $this->trailDateTo : now()->toDateString();

        if ($dateFrom !== '' && $dateTo !== '') {
            $trail->whereBetween('disposition_at', [$dateFrom.' 00:00:00', $dateTo.' 23:59:59']);
        } elseif ($dateFrom !== '') {
            $trail->where('disposition_at', '>=', $dateFrom.' 00:00:00');
        } elseif ($dateTo !== '') {
            $trail->where('disposition_at', '<=', $dateTo.' 23:59:59');
        }

        $trail = $trail->orderByDesc('disposition_at')->orderByDesc('id')->paginate(10, pageName: 'trailPage');

        return view('livewire.damage.board', [
            'awaitingCustody' => $awaitingCustody,
            'inCustody' => $inCustody,
            'custodyMovements' => $custodyMovements,
            'trail' => $trail,
            'dispositionLabels' => DamageReport::dispositionLabels(),
            'canTakeCustody' => (bool) $user?->can('damage.disposition'),
            'dateFilterLocked' => ! $isAdmin,
        ])->layout('layouts.app');
    }
}
