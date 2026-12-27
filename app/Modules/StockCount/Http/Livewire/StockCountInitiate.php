<?php

namespace App\Modules\StockCount\Http\Livewire;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Services\GarmentIdentityService;
use App\Modules\Organization\Models\Branch;
use App\Modules\StockCount\Exceptions\StockCountException;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Services\StockCountService;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * StockCountInitiate — the WF-17 step 1 form (Session 7.8 deliverable 1;
 * zero business logic — every rule lives in StockCountService::initiate()).
 *
 * The form offers the full/selective scope (the selective pickers: products,
 * sizes, scanned garments), the freeze choice with its copy ("the branch's
 * sellable stock cannot be sold while frozen"), and renders the service's
 * typed refusals verbatim — the one-open-count refusal above all (decision
 * 1). The admin picks the branch; a supervisor/online supervisor is fixed to
 * their own (the service re-checks the policy regardless).
 */
class StockCountInitiate extends Component
{
    use WithFileUploads;

    public int $branchId = 0;

    public string $scopeType = StockCount::SCOPE_FULL;

    /** @var array<int, int> */
    public array $selectedProducts = [];

    /** @var array<int, int> */
    public array $selectedSizes = [];

    /** @var array<int, int> scanned garment ids for the selective scope */
    public array $selectedGarments = [];

    public string $garmentScan = '';

    public string $freezeType = StockCount::FREEZE_NONE;

    public string $notes = '';

    public ?string $errorMessage = null;

    public string $scanError = '';

    public function mount(): void
    {
        /** @var User $user */
        $user = auth()->user();

        if (! $user->hasRole('main_branch_admin')) {
            // A non-admin counts their OWN branch only — resolve it first so
            // the policy check runs against the branch they act on.
            $this->branchId = (int) $user->assigned_branch_id;
            $this->authorize('initiate', [StockCount::class, Branch::findOrFail($this->branchId)]);
        } else {
            // The admin picks a branch on the form; the policy's initiate()
            // grants on the token alone.
            $this->authorize('initiate', [StockCount::class, $this->resolveBranch(null)]);
        }
    }

    public function render()
    {
        /** @var User $user */
        $user = auth()->user();

        $branch = $user->hasRole('main_branch_admin')
            ? $this->resolveBranch($this->branchId > 0 ? Branch::find($this->branchId) : null)
            : Branch::findOrFail((int) $user->assigned_branch_id);

        $this->authorize('initiate', [StockCount::class, $branch]);

        /** @var User $user */
        $user = auth()->user();
        $isAdmin = $user->hasRole('main_branch_admin');

        $branches = Branch::active()->orderBy('code')->get();
        $products = Product::where('is_active', true)->orderBy('name')->get(['id', 'name']);
        $sizes = ProductSize::orderBy('size_label')->get(['id', 'size_label']);

        $openCount = $this->branchId > 0
            ? StockCount::where('branch_id', $this->branchId)
                ->whereIn('status', StockCount::OPEN_STATUSES)
                ->first()
            : null;

        $selectedGarmentRows = count($this->selectedGarments) > 0
            ? Garment::with(['product', 'productSize'])->whereIn('id', $this->selectedGarments)->get()
            : collect();

        return view('livewire.stock-count.initiate', [
            'branches' => $branches,
            'products' => $products,
            'sizes' => $sizes,
            'isAdmin' => $isAdmin,
            'openCount' => $openCount,
            'selectedGarmentRows' => $selectedGarmentRows,
        ])->layout('layouts.app');
    }

    /**
     * The selective garment picker: scan a barcode, add its garment id.
     */
    public function addGarment(GarmentIdentityService $identity): void
    {
        $this->authorize('initiate', [StockCount::class, $this->resolveBranch($this->branchId > 0 ? Branch::find($this->branchId) : null)]);
        $this->scanError = '';

        $term = trim($this->garmentScan);

        if ($term === '') {
            return;
        }

        $garment = $identity->lookupByBarcode($term) ?? (ctype_digit($term) ? Garment::find((int) $term) : null);

        if ($garment === null) {
            $this->scanError = __('No garment matches ":input" — scan the barcode or enter the garment id.', ['input' => $term]);

            return;
        }

        if (in_array($garment->id, $this->selectedGarments, true)) {
            $this->scanError = __('Garment :barcode is already in the scope.', ['barcode' => $garment->barcode]);

            return;
        }

        $this->selectedGarments[] = $garment->id;
        $this->garmentScan = '';
    }

    public function removeGarment(int $garmentId): void
    {
        $this->selectedGarments = array_values(array_filter(
            $this->selectedGarments,
            fn ($id) => (int) $id !== $garmentId
        ));
    }

    public function initiate(StockCountService $service)
    {
        $this->authorize('initiate', [StockCount::class, $this->resolveBranch(Branch::find($this->branchId))]);
        $this->errorMessage = null;

        /** @var User $user */
        $user = auth()->user();

        if ($this->branchId === 0) {
            throw ValidationException::withMessages([
                'branchId' => __('Select the branch to count.'),
            ]);
        }

        $branch = Branch::find($this->branchId);

        if ($branch === null) {
            throw ValidationException::withMessages([
                'branchId' => __('Select the branch to count.'),
            ]);
        }

        $scopeFilter = null;

        if ($this->scopeType === StockCount::SCOPE_SELECTIVE) {
            $scopeFilter = array_filter([
                'products' => array_map('intval', $this->selectedProducts),
                'sizes' => array_map('intval', $this->selectedSizes),
                'garment_ids' => array_map('intval', $this->selectedGarments),
            ], fn ($ids) => $ids !== []);
        }

        try {
            $count = $service->initiate(
                $user,
                $branch,
                $this->scopeType,
                $scopeFilter,
                $this->freezeType,
                trim($this->notes) !== '' ? trim($this->notes) : null,
            );
        } catch (StockCountException $e) {
            // The typed refusal renders VERBATIM — the one-open-count refusal
            // above all (docs/25 §Session 7.8 deliverable 1).
            $this->errorMessage = $e->getMessage();

            return;
        } catch (ValidationException $e) {
            $this->errorMessage = implode(' ', collect($e->errors())->flatten()->filter()->all());

            return;
        }

        session()->flash('success', __('Count :number initiated — the in-scope snapshot is locked on the sheet.', ['number' => $count->count_number]));

        return $this->redirect(route('stock-counts.show', $count), navigate: true);
    }

    /**
     * Resolve the branch for authorize(): null-safe — an admin who has not
     * picked one yet authorizes against a throwaway inactive branch (the
     * policy's initiate() denies a null branch; the admin always holds the
     * token, so the form renders).
     */
    protected function resolveBranch(?Branch $branch): Branch
    {
        return $branch ?? new Branch(['name' => '', 'code' => '']);
    }
}
