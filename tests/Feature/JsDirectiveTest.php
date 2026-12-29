<?php

use App\Modules\Cash\Http\Livewire\Closings\CashClosingCreate;
use App\Modules\Cash\Http\Livewire\Handovers\CashHandoverCreate;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Cash\Services\CashLedgerService;
use App\Modules\Expenses\Http\Livewire\ExpenseCreate;
use App\Modules\Organization\Models\Branch;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| `@js(...)` is NOT a Blade directive — the confirm buttons must use Js::from()
|--------------------------------------------------------------------------
|
| About twenty views hand translated strings to Alpine through it:
|   @click="$dispatch('confirm', { title: @js(__('Hand over this cash?')) })"
| Neither Laravel nor Livewire registers it, and inside a component
| attribute (<x-ui.button @click="…">) Blade compiles the value into a PHP
| string where only {{ … }} echoes are evaluated — so @js(…) printed as
| literal text and every such click died with "Alpine Expression Error:
| Invalid or unexpected token": the cash handover, the expense submit, the
| daily closing submit, every deactivate button. The suite stayed green,
| because assertSee reads the rendered STRING and never evaluates the
| expression. The fix is the form that works everywhere:
|   {{ Js::from(__('…')) }}  →  '…'  (a single-quoted JS literal, quotes
| hex-escaped, safe inside a double-quoted attribute). These tests keep it.
*/

/** Every Blade file under resources/views that mentions @js(. */
function viewsUsingJs(): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('views')));
    foreach ($iterator as $file) {
        if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')
            && str_contains(file_get_contents($file->getPathname()), '@js(')) {
            $files[] = $file->getPathname();
        }
    }

    return $files;
}

it('no view uses @js( — it can never compile inside a component attribute', function () {
    expect(viewsUsingJs())->toBe([], 'Use {{ Js::from(…) }} instead of @js(…)');
});

it('the Js::from form compiles inside component attributes to a JS literal', function () {
    $compiled = Blade::compileString('<x-ui.button @click="$dispatch(\'confirm\', { title: {{ Js::from(__(\'Hand over this cash?\')) }} })">Go</x-ui.button>');

    expect($compiled)->toContain("Js::from(__('Hand over this cash?'))")
        ->not->toContain('@js(');
});

it('renders translated strings as JS literals inside the confirm handlers of the cash, expense and closing screens', function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $branch = Branch::where('code', 'B1')->first();
    $supervisor = supervisor($branch);

    // The hand-over form renders only when there is cash to hand over (the
    // empty box gets a sentence instead of a form) — give the supervisor a
    // cash box so the confirm handler under test is on the page.
    $till = app(CashLedgerService::class)->resolveSalespersonAccount($supervisor);
    app(CashLedgerService::class)->post($till, CashTransaction::TYPE_SALE_COLLECTION, 100, 'sale', 9000001, $supervisor, 'js directive fixture');

    $pages = [
        Livewire::actingAs($supervisor)->test(CashHandoverCreate::class)->html(),
        Livewire::actingAs($supervisor)->test(ExpenseCreate::class)->html(),
        Livewire::actingAs($supervisor)->test(CashClosingCreate::class)->html(),
    ];

    foreach ($pages as $html) {
        expect($html)->not->toContain('@js(')
            ->toContain("\$dispatch('confirm', {");
    }

    // The nested translation became a JS literal inside the handler.
    expect($pages[0])->toContain("title: 'Hand over this cash?'");
});
