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
| dashboard" — and the same day: "convert this guideline in very easy to
| understand bangla not just translation, make sure its human friendly and
| easy to understand".
|
| ONE gate (AuthServiceProvider::view-guide) owns the sidebar item, the
| dashboard banner and both pages. The book is BILINGUAL — Bangla is the
| DEFAULT (written, not translated: everyday words, English screen names
| kept as the buttons say them); `?lang=en` switches the voice. The test
| reads the book in BOTH languages and pins that every screen the guide
| names actually exists, so the guide can never dead-end.
*/

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);

    $this->admin = adminUser();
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
            expect($this->get(route('guide.show', ['slug' => $slug]))->status())->toBe(403, "{$label} on {$slug}");
        }

        auth()->logout();
    }
});

it('a guest is sent to the auth wall — never a leak, never a crash', function () {
    // BEFORE any login in this test: a clean session, exactly like a fresh visitor.
    $this->get(route('guide.index'))->assertRedirect();
    $this->get(route('guide.show', ['slug' => 'products']))->assertRedirect();
});

it('opens in BANGLA by default — the owner\'s words, not a word-for-word translation — and the pill switches to English', function () {
    auth()->login($this->admin);

    // The DEFAULT: Bangla.
    $response = $this->get(route('guide.index'));

    $response->assertOk()
        ->assertSee('শপ গাইড')
        ->assertSee('আপনার পুরো কাজের ধারা — ছবি দিয়ে সহজ ব্যাখ্যা')
        ->assertSee('৬০ সেকেন্ডে পুরো দোকান')
        ->assertSee('আপনার অধ্যায় বাছুন')
        ->assertSee('প্রোডাক্ট যোগ করা')
        ->assertSee('খরচ ও টাকার দিন')
        ->assertSee('বাংলা', 'the language pill is on the page');

    expect($response->getContent())->not->toContain('Add products', 'the English voice is one click away, not on the default page');

    // The pill: the query string switches the voice.
    $this->get(route('guide.index', ['lang' => 'en']))
        ->assertOk()
        ->assertSee('Add products')
        ->assertSee('The whole shop in 60 seconds');
});

it('renders every chapter in BOTH languages with its steps, the good-to-know list and the screens it names — and every named screen EXISTS', function () {
    auth()->login($this->admin);

    $slugs = GuideBook::slugs();

    expect($slugs)->toBe(['products', 'pos', 'stock', 'online', 'shop-returns', 'online-returns', 'fiscal', 'money', 'team'],
        'the book is the owner\'s list, in the owner\'s order');

    foreach (['bn', 'en'] as $lang) {
        foreach (GuideBook::chapters($lang) as $index => $chapter) {
            $response = $this->get(route('guide.show', ['slug' => $chapter['slug'], 'lang' => $lang]));

            $response->assertOk()
                ->assertSee($chapter['oneLiner'])
                ->assertSee($chapter['analogy'])
                ->assertSee(GuideBook::labels($lang)['stepsTitle'])
                ->assertSee(GuideBook::labels($lang)['rememberTitle'])
                ->assertSee(GuideBook::labels($lang)['screensTitle']);

            foreach ($chapter['steps'] as $step) {
                $response->assertSee($step['title']);
            }

            // THE GUIDE CAN NEVER DEAD-END: every screen it names is a real route.
            foreach ($chapter['screens'] as $screen) {
                $response->assertSee(route($screen['route']), false);
            }

            // The prev / next footer follows the book's order.
            if ($index > 0) {
                $response->assertSee(route('guide.show', ['slug' => $slugs[$index - 1], 'lang' => $lang]), false);
            }

            if ($index < count($slugs) - 1) {
                $response->assertSee(route('guide.show', ['slug' => $slugs[$index + 1], 'lang' => $lang]), false);
            }
        }
    }
});

it('draws the bespoke diagrams in the reader\'s language — the stock map and the cash map', function () {
    auth()->login($this->admin);

    // Bangla (the default).
    $this->get(route('guide.show', ['slug' => 'stock']))
        ->assertOk()
        ->assertSee('<svg', false)
        ->assertSee('ছবিতে: মালামাল কীভাবে চলে')
        ->assertSee('চ্যালান — নতুন ট্যাবে', false)
        ->assertSee('গ্রহণই সত্যি', false);

    $this->get(route('guide.show', ['slug' => 'money']))
        ->assertOk()
        ->assertSee('ছবিতে: টাকা কোথায় থাকে')
        ->assertSee('বিক্রেতার ক্যাশ বাক্স', false)
        ->assertSee('একবারই গোনা হয়', false);

    // English.
    $this->get(route('guide.show', ['slug' => 'money', 'lang' => 'en']))
        ->assertOk()
        ->assertSee('Seller’s cash box', false)
        ->assertSee('counted once', false);

    // And the chapters WITHOUT a map stay text-and-timeline (inline kit
    // icons are SVGs too, so the check is on the maps' words, not the tag).
    $this->get(route('guide.show', ['slug' => 'products']))
        ->assertOk()
        ->assertDontSee('ছবিতে: মালামাল কীভাবে চলে')
        ->assertDontSee('The picture: how stock moves');
});

it('unknown slugs are a 404, never a leak', function () {
    auth()->login($this->admin);

    $this->get(route('guide.show', ['slug' => 'not-a-chapter']))->assertNotFound();
});

it('shows the sidebar item and the bilingual dashboard banner to the admin only', function () {
    auth()->login($this->admin);

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Shop Guide')
        ->assertSee(route('guide.index'), false)
        ->assertSee('The Shop Guide — your whole workflow, explained')
        ->assertSee('নয়টা ছোট অধ্যায়, ছবি আর সহজ বাংলায়')
        ->assertSee('Start the guide');

    auth()->logout();
    auth()->login(supervisor(Branch::where('code', 'B1')->first()));

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('Shop Guide')
        ->assertDontSee('Start the guide')
        ->assertDontSee('নয়টা ছোট অধ্যায়');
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

    it('no supplier or cost string reaches the guide in ANY language (the sensitive-data sweep)', function () {
        foreach (guideViews() as $view) {
            expect(preg_match('/supplier|purchase_cost|unit_cost|total_cost/i', file_get_contents($view)))->toBe(0, basename($view));
        }

        foreach (['bn', 'en'] as $lang) {
            foreach (GuideBook::chapters($lang) as $chapter) {
                foreach ($chapter['steps'] as $step) {
                    expect(preg_match('/supplier|purchase_cost|unit_cost|total_cost/i', $step['text']))->toBe(0, "{$lang}/{$chapter['slug']}: {$step['title']}");
                }
            }
        }
    });
});
