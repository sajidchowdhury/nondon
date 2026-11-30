<?php

namespace App\Modules\Customers\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use App\Modules\Returns\Models\SalesReturn;
use App\Modules\Sales\Models\SaleInvoice;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerService
{
    /**
     * Normalize a phone number: trim, strip spaces/dashes, strip the leading
     * country code variants for Bangladesh (88, +880, 880) down to a 0-prefixed
     * local number. Duplicate detection must compare normalized phones so that
     * "01712 345678" and "+8801712345678" are recognized as the same customer.
     */
    public function normalizePhone(string $phone): string
    {
        $phone = trim($phone);
        // Strip spaces, dashes, parentheses, dots.
        $phone = preg_replace('/[\s\-().]/', '', $phone);

        // Normalize Bangladesh country-code variants to local 0-prefix.
        if (str_starts_with($phone, '+880')) {
            $phone = '0'.substr($phone, 4);
        } elseif (str_starts_with($phone, '880')) {
            $phone = '0'.substr($phone, 3);
        }

        return $phone;
    }

    /**
     * Create a new customer.
     *
     * Phone is mandatory and unique (after normalization). If a customer with
     * the same normalized phone already exists, throws a ValidationException
     * whose error payload includes the existing customer's id — so the UI can
     * offer "reuse existing" instead of forcing the user to search again.
     *
     * @param  array  $data  {
     *                       - phone: string (required)
     *                       - name: string|null
     *                       - address: string|null
     *                       - is_online_customer: bool (inferred from creator if absent)
     *                       }
     *
     * @throws ValidationException if phone is duplicate
     */
    public function create(array $data, User $creator): Customer
    {
        $phone = $this->normalizePhone((string) ($data['phone'] ?? ''));

        if ($phone === '') {
            throw ValidationException::withMessages([
                'phone' => __('Customer phone is required.'),
            ]);
        }

        // Duplicate detection — return the existing id in the error so the
        // POS UI can offer to reuse the existing customer instead of failing.
        $existing = Customer::where('phone', $phone)->first();
        if ($existing !== null) {
            throw ValidationException::withMessages([
                'phone' => __('A customer with this phone already exists.'),
                'existing_customer_id' => (string) $existing->id,
            ]);
        }

        // Infer online-customer flag from the creator when not provided:
        // online team / online supervisor create online-channel customers.
        $isOnline = array_key_exists('is_online_customer', $data)
            ? (bool) $data['is_online_customer']
            : $creator->is_online_channel;

        return DB::transaction(function () use ($phone, $data, $creator, $isOnline) {
            return Customer::create([
                'phone' => $phone,
                'name' => $data['name'] ?? null,
                'address' => $data['address'] ?? null,
                'is_online_customer' => $isOnline,
                'is_active' => true,
                'merged_into_id' => null,
                'created_by' => $creator->id,
            ]);
        });
    }

    /**
     * Find a customer by phone, or create a new one if none exists.
     *
     * This is the POS helper (WF-3 step 2): the salesperson enters a phone;
     * the system returns the matching customer or creates a walk-in. If the
     * existing customer was merged (inactive), returns the primary it was
     * merged into — never the duplicate.
     */
    public function findOrCreateByPhone(string $phone, User $creator, ?string $name = null): Customer
    {
        $normalized = $this->normalizePhone($phone);

        $customer = Customer::where('phone', $normalized)->first();

        // If the matching record was merged, resolve to the primary.
        if ($customer && $customer->isMerged()) {
            $customer = Customer::find($customer->merged_into_id);
        }

        if ($customer) {
            return $customer;
        }

        return $this->create(['phone' => $normalized, 'name' => $name], $creator);
    }

    /**
     * Update customer details. Admin only (enforced by CustomerPolicy::update,
     * but double-checked here so the service is safe to call directly).
     *
     * @throws ValidationException if phone is being changed to a duplicate
     * @throws AuthorizationException if the actor lacks customer.edit
     */
    public function update(Customer $customer, array $data, User $actor): Customer
    {
        if (! $actor->can('update', $customer)) {
            throw new AuthorizationException(__('Only Main Branch Admin can edit customer details.'));
        }

        if (isset($data['phone'])) {
            $newPhone = $this->normalizePhone($data['phone']);
            if ($newPhone !== $customer->phone) {
                if (Customer::where('phone', $newPhone)->where('id', '!=', $customer->id)->exists()) {
                    throw ValidationException::withMessages([
                        'phone' => __('A customer with this phone already exists.'),
                    ]);
                }
                $data['phone'] = $newPhone;
            } else {
                unset($data['phone']);
            }
        }

        return DB::transaction(function () use ($customer, $data) {
            $customer->update([
                'phone' => $data['phone'] ?? $customer->phone,
                'name' => array_key_exists('name', $data) ? $data['name'] : $customer->name,
                'address' => array_key_exists('address', $data) ? $data['address'] : $customer->address,
            ]);

            return $customer->fresh();
        });
    }

    /**
     * Deactivate a customer (admin only). Customers are never deleted —
     * deactivation removes them from POS lookup. Used outside the merge flow;
     * the merge flow (Session 3.10) sets merged_into_id alongside is_active.
     */
    public function deactivate(Customer $customer, User $actor): Customer
    {
        if (! $actor->can('update', $customer)) {
            throw new AuthorizationException(__('Only Main Branch Admin can deactivate a customer.'));
        }

        return DB::transaction(function () use ($customer) {
            $customer->update(['is_active' => false]);

            return $customer->fresh();
        });
    }

    /**
     * Search customers by phone or name, applying PII scope for the viewer.
     *
     * PII scope (Security §4.2, §7.4):
     *  - main_branch_admin: all customers.
     *  - branch_supervisor / salesperson: customers that have at least one
     *    sale at the viewer's branch, OR walk-in customers with no sales yet
     *    (they may be served at the branch). Online-only customers are hidden
     *    unless the supervisor is on the online channel.
     *  - online_team / online_supervisor: only is_online_customer customers.
     *
     * Merged (inactive) customers are excluded from results unless the viewer
     * is admin and explicitly requests them via $includeMerged.
     */
    public function search(string $term, User $viewer, bool $includeMerged = false): Collection
    {
        $query = Customer::query();

        if ($term !== '') {
            $query->search($term);
        }

        // PII scope
        $this->applyPiiScope($query, $viewer);

        if (! $includeMerged || ! $viewer->hasRole('main_branch_admin')) {
            $query->active();
        }

        return $query->orderBy('phone')->limit(50)->get();
    }

    /**
     * Fetch a single customer, enforcing PII scope. Throws AuthorizationException
     * if the viewer may not see this customer.
     */
    public function get(Customer $customer, User $viewer): Customer
    {
        if (! $viewer->can('view', $customer)) {
            throw new AuthorizationException(__('You do not have permission to view this customer.'));
        }

        return $customer;
    }

    /**
     * Paginated customer list for the admin UI (25 per page per doc 06 §6.3).
     */
    public function getPaginatedList(array $filters, User $viewer): LengthAwarePaginator
    {
        $query = Customer::query();

        if (! empty($filters['search'])) {
            $query->search($filters['search']);
        }

        // Admin may opt to see merged customers.
        $includeMerged = ! empty($filters['include_merged']) && $viewer->hasRole('main_branch_admin');
        if (! $includeMerged) {
            $query->active();
        }

        if (($filters['type'] ?? null) === 'online') {
            $query->onlineCustomers();
        } elseif (($filters['type'] ?? null) === 'walkin') {
            $query->walkIn();
        }

        return $query->orderByDesc('id')->paginate($filters['per_page'] ?? 25);
    }

    /**
     * Purchase history for a customer.
     *
     * Returns the customer's COMPLETED sale invoices with items (garment,
     * product, final_price) and payment rows, newest first. Single-record
     * lookup is allowed on any date (ADR-018) — the today-only rule applies
     * to aggregate customer reports, not a single customer's history.
     *
     * Returns history lives alongside: getReturnHistory() (Session 5.5 —
     * the completed returns for this customer).
     *
     * @throws AuthorizationException if the viewer may not see this customer
     */
    public function getPurchaseHistory(Customer $customer, User $viewer): Collection
    {
        if (! $viewer->can('view', $customer)) {
            throw new AuthorizationException(__('You do not have permission to view this customer.'));
        }

        return SaleInvoice::with([
            'items.product:id,code,name',
            'items.productSize:id,size_label',
            'branch:id,code,name',
            'salesperson:id,username,full_name',
            'payments',
        ])
            ->completed()
            ->forCustomer($customer->id)
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Return history for a customer (Session 5.5 — docs/19 §Session 5.5
     * deliverable 3; the Phase 3 placeholder section's data source).
     *
     * The customer's COMPLETED returns (refund_status completed — a
     * pending/rejected return touched nothing and is NOT customer-facing
     * history), newest first, with items + branch + the original invoice.
     *
     * Scope: the SAME read surface as getPurchaseHistory (a single
     * customer's history — ADR-018 transactional boundary; any date; all
     * branches the customer actually transacted with, mirroring the
     * purchase history's branch-agnostic read). purchase_cost is never
     * read (the Returns module discipline).
     *
     * @throws AuthorizationException if the viewer may not see this customer
     */
    public function getReturnHistory(Customer $customer, User $viewer): Collection
    {
        if (! $viewer->can('view', $customer)) {
            throw new AuthorizationException(__('You do not have permission to view this customer.'));
        }

        return SalesReturn::with([
            'items.saleInvoiceItem.product:id,code,name',
            'items.saleInvoiceItem.productSize:id,size_label',
            'branch:id,code,name',
            'originalSaleInvoice:id,invoice_number',
        ])
            ->where('return_type', SalesReturn::TYPE_PHYSICAL_POS)
            ->where('refund_status', SalesReturn::REFUND_STATUS_COMPLETED)
            ->where('customer_id', $customer->id)
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Merge a duplicate customer into a primary (WF-25).
     *
     * Admin-only. Within a single DB transaction:
     *  - all sale_invoices.customer_id move from the duplicate to the primary
     *    (return/online-order re-linking is deferred to Phase 5/4),
     *  - the duplicate is marked inactive with merged_into_id = primary,
     *  - an audit entry records which invoices moved.
     *
     * After the merge, POS findOrCreateByPhone() resolves the duplicate's
     * phone to the primary, and the duplicate's view redirects to the primary.
     *
     * @throws AuthorizationException if the actor is not admin / lacks customer.merge
     * @throws ValidationException on invalid merge configuration
     */
    public function merge(Customer $primary, Customer $duplicate, User $actor): Customer
    {
        if (! $actor->can('merge', Customer::class)) {
            throw new AuthorizationException(__('Only Main Branch Admin can merge customers.'));
        }

        if ($primary->id === $duplicate->id) {
            throw ValidationException::withMessages([
                'duplicate' => __('A customer cannot be merged into itself.'),
            ]);
        }

        if ($duplicate->isMerged()) {
            throw ValidationException::withMessages([
                'duplicate' => __('This customer has already been merged.'),
            ]);
        }

        if (! $primary->is_active) {
            throw ValidationException::withMessages([
                'primary' => __('The primary customer must be active.'),
            ]);
        }

        return DB::transaction(function () use ($primary, $duplicate, $actor) {
            // Which invoices move (for the audit record)?
            $movedInvoiceIds = SaleInvoice::query()
                ->where('customer_id', $duplicate->id)
                ->pluck('id')
                ->all();

            // Re-link the duplicate's sale invoices to the primary.
            if ($movedInvoiceIds !== []) {
                SaleInvoice::whereIn('id', $movedInvoiceIds)
                    ->update(['customer_id' => $primary->id]);
            }

            // Mark the duplicate inactive and point it at the primary.
            $duplicate->update([
                'is_active' => false,
                'merged_into_id' => $primary->id,
            ]);

            event(new AuditableEvent('customer.merge', [
                'category' => 'customers',
                'reference_type' => 'customer',
                'reference_id' => $primary->id,
                // The actor is passed explicitly (Session 3.12.5): the audit
                // must record WHO performed the merge, not whoever happens
                // to hold the current session.
                'user_id' => $actor->id,
                'previous_values' => [
                    'duplicate_id' => $duplicate->id,
                    'duplicate_phone' => $duplicate->phone,
                    'moved_invoice_ids' => $movedInvoiceIds,
                    'moved_invoice_count' => count($movedInvoiceIds),
                ],
                'new_values' => [
                    'primary_id' => $primary->id,
                    'primary_phone' => $primary->phone,
                    'duplicate_is_active' => false,
                    'duplicate_merged_into_id' => $primary->id,
                ],
                'reason' => null,
            ]));

            return $primary->fresh();
        });
    }

    /**
     * Suggest possible duplicate customers for the admin merge workflow.
     *
     * Simple heuristic (full fuzzy matching is out of scope, doc 14 §3.10):
     * pairs of active customers sharing the same normalized name whose
     * phones share the same 5-digit local prefix (e.g. both "01712…").
     *
     * @return array<int, array{primary: Customer, duplicate: Customer}>
     */
    public function getPossibleDuplicates(User $viewer, int $limit = 500): array
    {
        if (! $viewer->can('merge', Customer::class)) {
            return [];
        }

        $customers = Customer::query()->active()->orderBy('id')->limit($limit)->get();

        // Group by normalized name (non-empty only).
        $byName = $customers
            ->filter(fn (Customer $c) => filled($c->name))
            ->groupBy(fn (Customer $c) => mb_strtolower(trim($c->name)));

        $suggestions = [];

        foreach ($byName as $group) {
            if ($group->count() < 2) {
                continue;
            }

            // Within the same name, flag pairs sharing a phone prefix.
            $byPrefix = $group->groupBy(fn (Customer $c) => substr($c->phone, 0, 5));

            foreach ($byPrefix as $prefixGroup) {
                if ($prefixGroup->count() < 2) {
                    continue;
                }

                // Oldest record becomes the suggested primary.
                $ordered = $prefixGroup->sortBy('id')->values();

                for ($i = 1; $i < $ordered->count(); $i++) {
                    $suggestions[] = [
                        'primary' => $ordered[0],
                        'duplicate' => $ordered[$i],
                    ];
                }
            }
        }

        return $suggestions;
    }

    /*
    |--------------------------------------------------------------------------
    | PII Scope
    |--------------------------------------------------------------------------
    */

    /**
     * Apply the viewer's PII scope to a customer query.
     *
     * Customers are not branch-owned, so this is enforced in the query (and
     * in CustomerPolicy::view), not via an Eloquent global scope.
     *
     *  - admin: no restriction.
     *  - online_team / online_supervisor: is_online_customer = true.
     *  - branch_supervisor / salesperson: walk-in customers OR customers with
     *    a sale at their branch. The "sale at their branch" check requires the
     *    sale_invoices table (Session 3.2); until then, branch roles see all
     *    walk-in customers plus any customer they could plausibly serve. Once
     *    sales exist, this is tightened to a branch join.
     */
    protected function applyPiiScope($query, User $viewer): void
    {
        if ($viewer->hasRole('main_branch_admin')) {
            return; // no restriction
        }

        if ($viewer->hasRole(['online_team', 'online_supervisor'])) {
            $query->onlineCustomers();

            return;
        }

        // branch_supervisor / salesperson: walk-in customers with no online
        // flag. Online-only customers are NOT visible to physical-branch
        // staff (Security §7.4: online customers are the online team's PII).
        $query->walkIn();
    }
}
