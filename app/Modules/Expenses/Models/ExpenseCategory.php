<?php

namespace App\Modules\Expenses\Models;

use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ExpenseCategory — an expense head ("Shop rent", "Electricity", …).
 *
 * The submission screen offers the ACTIVE heads in a searchable select and
 * lets the submitter add a new head from the same form (ExpenseCategoryService
 * authorizes: whoever may submit an expense may define a head). An expense
 * stores the head's NAME in expenses.category — the document is a log, so a
 * head renamed later leaves history as written.
 */
class ExpenseCategory extends Model
{
    protected $table = 'expense_categories';

    protected $fillable = ['name', 'description', 'is_active', 'created_by'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'created_by' => 'integer',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
