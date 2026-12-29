<?php

namespace App\Modules\Expenses\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Expenses\Exceptions\ExpenseException;
use App\Modules\Expenses\Models\ExpenseCategory;
use App\Modules\Identity\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;

/**
 * ExpenseCategoryService — the expense heads: the list the picker offers and
 * the one-step creation from the submission form. All rules live here; the
 * component carries none.
 */
class ExpenseCategoryService
{
    /**
     * The heads the submission screen may offer, by name.
     *
     * @return Collection<int, array{id: int, name: string}>
     */
    public function options(): Collection
    {
        return ExpenseCategory::query()->active()->orderBy('name')->get()
            ->map(fn (ExpenseCategory $category) => ['id' => (int) $category->id, 'name' => $category->name])
            ->values();
    }

    /**
     * Create a head. Authorization: ExpenseCategoryPolicy::create. A name
     * already in use — active or not — is refused by name: one head, one
     * spelling, so the documents and the reports agree.
     */
    public function create(User $actor, string $name, ?string $description = null): ExpenseCategory
    {
        if ($actor->cannot('create', ExpenseCategory::class)) {
            throw new AuthorizationException(__('Only someone who books or approves expenses may define expense heads.'));
        }

        $name = trim($name);
        $description = trim((string) $description);

        if ($name === '' || mb_strlen($name) > 100) {
            throw ExpenseException::categoryRequired();
        }

        $existing = ExpenseCategory::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();

        if ($existing !== null) {
            if ($existing->is_active) {
                throw ExpenseException::categoryExists($existing->name);
            }

            // The head existed and was retired — bringing it back is the fix.
            $existing->update(['is_active' => true]);
            $this->audit($actor, 'expense_category.reactivated', $existing);

            return $existing;
        }

        $category = ExpenseCategory::query()->create([
            'name' => $name,
            'description' => $description !== '' ? $description : null,
            'is_active' => true,
            'created_by' => $actor->id,
        ]);

        $this->audit($actor, 'expense_category.created', $category);

        return $category;
    }

    /**
     * Retire a head (documents that use it stay as they are). Not yet exposed
     * in the UI — kept here so the rule is written once when it is.
     */
    public function retire(User $actor, ExpenseCategory $category): void
    {
        if ($actor->cannot('update', ExpenseCategory::class)) {
            throw new AuthorizationException(__('Only someone who books or approves expenses may retire expense heads.'));
        }

        $category->update(['is_active' => false]);
        $this->audit($actor, 'expense_category.retired', $category);
    }

    private function audit(User $actor, string $action, ExpenseCategory $category): void
    {
        event(new AuditableEvent($action, [
            'category' => 'expenses',
            'reference_type' => 'expense_category',
            'reference_id' => $category->id,
            'new_values' => ['name' => $category->name, 'is_active' => $category->is_active],
            'user_id' => $actor->id,
        ]));
    }
}
