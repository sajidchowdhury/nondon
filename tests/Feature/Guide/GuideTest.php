<?php

use App\Modules\Organization\Models\Branch;
use App\Shared\Guide\GuideBook;
use Illuminate\View\Compilers\BladeCompiler;

/*
|--------------------------------------------------------------------------
| The Shop Guide (owner request, 2026-12-29)
|--------------------------------------------------------------------------
|
| "i need a proper creative fun, modern documentation for the full process
| … a website type documentation site where user can select each section
| and see detailed explanation with graph so a normal non tech person can
| understand how its works … only main branch admin can see this from
| dashboard."
|
| The gate is ONE definition (AuthServiceProvider::view-guide) owning the
| sidebar item, the dashboard banner and both pages. The content lives in
| GuideBook — the test pins that every screen the guide names actually
| exists, so the guide can never dead-end.
*/

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);

    $this->admin = adminUser();
});

it('a guest is sent to the auth wall — never a leak, never a crash', function () {
    // BEFORE any login in this test: a clean session, exactly like a fresh visitor.
    $this->get(route('guide.index'))->assertRedirect();
    $this->get(route('guide.show', 'products'))->assertRedirect();
});

it('is the MAIN BRANCH ADMIN\'s alone — every other role is refused by the one gate', function () {
    foreach ([
        'supervisor' => supervisor(Branch::where('code', 'B1')->first()),
        'salesperson' => salesperson(Branch::where('code', 'B1')->first()),
        'online team' => onlineTeamMember(),
    ] as $label => $actor) {
        auth()->login($actor);

        expect($this->get(route('guide.index'))->status())->toBe(403, "{$label} on the cover");

        foreach (GuideBook::slugs() as $slug) {
            expect($this->get(route('guide.show', $slug))->status())->toBe(403, "{$label} on {$slug}");
        }

        auth()->logout();
    }

});

it('renders the cover: the hero, the sixty-second journey and ALL NINE chapters', function () {
    auth()->login($this->admin);

    $response = $this->get(route('guide.index'));

    $response->assertOk()
        ->assertSee('The Shop Guide')
        ->assertSee('Your whole workflow, explained with pictures')
        ->assertSee('The whole shop in 60 seconds');

    // Every chapter card, in the owner's order.
    foreach (GuideBook::chapters() as $index => $chapter) {
        $response->assertSee(route('guide.show', $chapter['slug']), false)
            ->assertSee($chapter['title']);
    }

    // The journey's stops are on the cover and each links its chapter.
    foreach (GuideBook::journey() as $stop) {
        $response->assertSee($stop['title'])
            ->assertSee(route('guide.show', $stop['slug']), false);
    }
});

it('renders every chapter with its steps, the good-to-know list and the screens it names — and every named screen EXISTS', function () {
    auth()->login($this->admin);

    $slugs = GuideBook::slugs();

    expect($slugs)->toBe(['products', 'pos', 'stock', 'online', 'shop-returns', 'online-returns', 'fiscal', 'money', 'team'],
        'the book is the owner\'s list, in the owner\'s order');

    foreach (GuideBook::chapters() as $index => $chapter) {
        $response = $this->get(route('guide.show', $chapter['slug']));

        $response->assertOk()
            ->assertSee($chapter['oneLiner'])
            ->assertSee($chapter['analogy'])
            ->assertSee('How it works, step by step')
            ->assertSee('Good to know')
            ->assertSee('The screens you will use')
            ->assertSee(__('Chapter :n of :total', ['n' => $index + 1, 'total' => count($slugs)]));

        foreach ($chapter['steps'] as $step) {
            $response->assertSee($step['title']);
        }

        // THE GUIDE CAN NEVER DEAD-END: every screen it names is a real route.
        foreach ($chapter['screens'] as $screen) {
            $url = route($screen['route']);
            $response->assertSee($url, false);
        }

        // The prev / next footer follows the book's order.
        if ($index > 0) {
            $response->assertSee(route('guide.show', $slugs[$index - 1]), false);
        }

        if ($index < count($slugs) - 1) {
            $response->assertSee(route('guide.show', $slugs[$index + 1]), false);
        }
    }
});

it('draws the bespoke diagrams where the chapters have one — the stock map and the cash map', function () {
    auth()->login($this->admin);

    $this->get(route('guide.show', 'stock'))
        ->assertOk()
        ->assertSee('<svg', false)
        ->assertSee('How stock moves', false)
        ->assertSee('challan in a new tab', false)
        ->assertSee('receive = the truth', false);

    $this->get(route('guide.show', 'money'))
        ->assertOk()
        ->assertSee('<svg', false)
        ->assertSee('where the cash lives', false)
        ->assertSee('Seller’s cash box', false)
        ->assertSee('counted once', false);

    // And the chapters WITHOUT a map stay text-and-timeline (inline kit
    // icons are SVGs too, so the check is on the maps' words, not the tag).
    $this->get(route('guide.show', 'products'))->assertOk()
        ->assertDontSee('How stock moves', false)
        ->assertDontSee('where the cash lives', false);
});

it('unknown slugs are a 404, never a leak', function () {
    auth()->login($this->admin);

    $this->get(route('guide.show', 'not-a-chapter'))->assertNotFound();
});

it('shows the sidebar item and the dashboard banner to the admin only', function () {
    auth()->login($this->admin);

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Shop Guide')
        ->assertSee(route('guide.index'), false)
        ->assertSee('The Shop Guide — your whole workflow, explained')
        ->assertSee('Start the guide');

    auth()->logout();
    auth()->login(supervisor(Branch::where('code', 'B1')->first()));

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('Shop Guide')
        ->assertDontSee('Start the guide');
});

/*
|--------------------------------------------------------------------------
| Structural + hygiene (the 6.7 guard pattern, applied to the guide's views)
|--------------------------------------------------------------------------
*/

function guideViews(): array
{
    return array_merge(
        glob(resource_path('views/livewire/guide/*.blade.php')),
        glob(resource_path('views/components/guide/*.blade.php')),
    );
}

describe('structural checks — kit + hygiene', function () {
    it('every x-ui component used on the guide resolves to a kit file; directives balance; no off-brand / onclick / wire:confirm; every view compiles', function () {
        $kit = [];

        foreach (glob(resource_path('views/components/ui/*.blade.php')) as $file) {
            $kit[] = basename($file, '.blade.php');
        }

        foreach (glob(resource_path('views/components/ui/*/*.blade.php')) as $file) {
            $kit[] = basename(dirname($file)).'.'.basename($file, '.blade.php');
        }

        $compiler = new BladeCompiler(app('files'), storage_path('framework/views'));

        foreach (guideViews() as $view) {
            $source = file_get_contents($view);

            preg_match_all('/<x-ui\.([a-z.-]+)/', $source, $matches);

            foreach ($matches[1] as $used) {
                expect(in_array($used, $kit, true))->toBeTrue(basename($view).' uses x-ui.'.$used);
            }

            foreach (['@if' => '@endif', '@foreach' => '@endforeach', '@forelse' => '@endforelse', '@php' => '@endphp', '@can' => '@endcan'] as $open => $close) {
                expect(substr_count($source, $open))->toBe(substr_count($source, $close), basename($view)." {$open}/{$close}");
            }

            expect(preg_match('/(indigo|blue|purple|teal|orange|slate|green|yellow)-[0-9]/', $source))->toBe(0, basename($view).' off-brand')
                ->and(preg_match('/\bonclick\s*=/', $source))->toBe(0)
                ->and(str_contains($source, 'wire:confirm'))->toBeFalse();

            $compiled = $compiler->compileString($source);
            $tmp = tempnam(sys_get_temp_dir(), 'guide').'.php';
            file_put_contents($tmp, $compiled);
            $binary = PHP_BINARY ?: 'php';
            exec($binary.' -l '.escapeshellarg($tmp).' 2>&1', $out, $code);
            @unlink($tmp);
            expect($code)->toBe(0, basename($view).' compiles: '.trim(implode(' ', $out)));
        }
    });

    it('no supplier or cost string reaches the guide (the sensitive-data sweep) — the admin knows those already; the guide teaches the flow', function () {
        foreach (guideViews() as $view) {
            expect(preg_match('/supplier|purchase_cost|unit_cost|total_cost/i', file_get_contents($view)))->toBe(0, basename($view));
        }

        foreach (GuideBook::chapters() as $chapter) {
            foreach ($chapter['steps'] as $step) {
                expect(preg_match('/supplier|purchase_cost|unit_cost|total_cost/i', $step['text']))->toBe(0, $chapter['slug'].': '.$step['title']);
            }
        }
    });
});
