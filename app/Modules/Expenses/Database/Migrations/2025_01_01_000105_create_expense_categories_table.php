<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Expense heads — the managed list of expense categories (owner request,
     * 2026-12-29: "category should be created previously by the user … a
     * searchable select box … an add button opens a modal where the user can
     * set up a new expense category or head").
     *
     * expenses.category stays the stored NAME (the documents are a log: a
     * head renamed later leaves history as it was written); the submission
     * screen only offers ACTIVE heads and the service refuses any other.
     * Every name already in use is backfilled as a head so history and the
     * picker agree from day one.
     *
     * App-side stamps (decision 16 — no useCurrent()).
     */
    public function up(): void
    {
        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete();
            $table->index(['is_active', 'name'], 'idx_expense_categories_active_name');
        });

        // Backfill: the heads already in use on existing documents.
        $now = now();
        foreach (DB::table('expenses')->distinct()->orderBy('category')->pluck('category') as $name) {
            DB::table('expense_categories')->insertOrIgnore([
                'name' => $name,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_categories');
    }
};
