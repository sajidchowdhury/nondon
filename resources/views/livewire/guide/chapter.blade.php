<div class="mx-auto max-w-4xl">
    {{-- Breadcrumb --}}
    <nav class="mb-6 flex items-center gap-2 text-sm" aria-label="{{ __('Guide navigation') }}">
        <a href="{{ route('guide.index') }}" wire:navigate class="inline-flex items-center gap-1 font-medium text-gray-500 hover:text-brand-600 dark:text-gray-400 dark:hover:text-brand-400">
            <x-ui.icon name="chevron-left" class="size-4" /> {{ __('All chapters') }}
        </a>
        <span class="text-gray-300 dark:text-gray-600" aria-hidden="true">/</span>
        <span class="font-medium text-gray-900 dark:text-white">{{ __('Chapter :n of :total', ['n' => $n, 'total' => $total]) }}</span>
    </nav>

    {{-- HEADER --}}
    <header class="rounded-xl border border-border bg-surface p-6 shadow-xs sm:p-8">
        <div class="flex flex-col gap-5 sm:flex-row sm:items-start">
            <span class="flex size-14 shrink-0 items-center justify-center rounded-xl bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-300" aria-hidden="true">
                <x-ui.icon :name="$chapter['icon']" class="size-7" />
            </span>
            <div class="min-w-0 flex-1">
                <h1 class="text-2xl font-bold text-gray-900 dark:text-white sm:text-3xl">{{ $chapter['title'] }}</h1>
                <p class="mt-1 text-base text-gray-600 dark:text-gray-400">{{ $chapter['tagline'] }}</p>
                <div class="mt-3 flex flex-wrap items-center gap-2">
                    <span class="inline-flex items-center gap-1 rounded-full bg-gray-100 px-2.5 py-1 text-xs font-medium text-gray-600 dark:bg-gray-800 dark:text-gray-300">
                        <x-ui.icon name="clock" class="size-3.5" /> {{ __(':n min read', ['n' => $chapter['minutes']]) }}
                    </span>
                    <span class="inline-flex items-center gap-1 rounded-full bg-gray-100 px-2.5 py-1 text-xs font-medium text-gray-600 dark:bg-gray-800 dark:text-gray-300">
                        <x-ui.icon name="user-round" class="size-3.5" /> {{ __('For: :who', ['who' => implode(' · ', $chapter['who'])]) }}
                    </span>
                </div>
            </div>
        </div>

        {{-- IN ONE SENTENCE --}}
        <div class="mt-6 rounded-lg bg-brand-50 p-4 dark:bg-brand-950/40">
            <p class="text-sm leading-relaxed text-brand-900 dark:text-brand-200">
                <span class="font-semibold">{{ __('In one sentence: ') }}</span>{{ $chapter['oneLiner'] }}
            </p>
        </div>
    </header>

    {{-- THE ANALOGY --}}
    <div class="mt-6 rounded-xl border border-border bg-surface p-5 shadow-xs sm:p-6">
        <div class="flex gap-3">
            <span class="text-2xl" aria-hidden="true">💡</span>
            <div>
                <p class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('A way to think about it') }}</p>
                <p class="mt-1 text-sm leading-relaxed text-gray-600 dark:text-gray-400">{{ $chapter['analogy'] }}</p>
            </div>
        </div>
    </div>

    {{-- THE STEP TIMELINE --}}
    <div class="mt-6 rounded-xl border border-border bg-surface p-5 shadow-xs sm:p-8">
        <h2 class="text-lg font-bold text-gray-900 dark:text-white">{{ __('How it works, step by step') }}</h2>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Every step names who does it — that is usually all the confusion was.') }}</p>
        <div class="mt-6">
            <x-guide.flow :steps="$chapter['steps']" :tone="$chapter['tone']" />
        </div>
    </div>

    {{-- THE PICTURE (where a chapter has one) --}}
    @if(($chapter['map'] ?? null) === 'stock')
    <div class="mt-6 rounded-xl border border-border bg-surface p-5 shadow-xs sm:p-8">
        <h2 class="text-lg font-bold text-gray-900 dark:text-white">{{ __('The picture: how stock moves') }}</h2>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Goods arrive at the main branch, get their name badge, travel with a challan, and are received by a human at the other end.') }}</p>
        <div class="mt-4">
            <x-guide.stock-map />
        </div>
    </div>
    @elseif(($chapter['map'] ?? null) === 'cash')
    <div class="mt-6 rounded-xl border border-border bg-surface p-5 shadow-xs sm:p-8">
        <h2 class="text-lg font-bold text-gray-900 dark:text-white">{{ __('The picture: where the cash lives') }}</h2>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('The seller’s box, the branch drawer, and the day’s count — one number per person, per day.') }}</p>
        <div class="mt-4">
            <x-guide.cash-map />
        </div>
    </div>
    @endif

    {{-- GOOD TO KNOW --}}
    <div class="mt-6 rounded-xl border border-border bg-surface p-5 shadow-xs sm:p-8">
        <h2 class="text-lg font-bold text-gray-900 dark:text-white">{{ __('Good to know') }}</h2>
        <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-3">
            @foreach($chapter['remember'] as $fact)
            <div class="rounded-lg border border-border p-4">
                <x-ui.icon name="circle-check" class="size-5 text-emerald-600 dark:text-emerald-400" />
                <p class="mt-2 text-sm leading-relaxed text-gray-600 dark:text-gray-400">{{ $fact }}</p>
            </div>
            @endforeach
        </div>
    </div>

    {{-- THE SCREENS --}}
    <div class="mt-6 rounded-xl border border-border bg-surface p-5 shadow-xs sm:p-8">
        <h2 class="text-lg font-bold text-gray-900 dark:text-white">{{ __('The screens you will use') }}</h2>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Everything named in this chapter, one click away.') }}</p>
        <div class="mt-4 flex flex-wrap gap-2">
            @foreach($chapter['screens'] as $screen)
            <a href="{{ route($screen['route']) }}" wire:navigate
               class="inline-flex items-center gap-1.5 rounded-full border border-border bg-gray-50 px-3 py-1.5 text-sm font-medium text-gray-700 transition hover:border-brand-400 hover:text-brand-600 dark:bg-gray-800 dark:text-gray-300 dark:hover:text-brand-400">
                {{ $screen['label'] }}
                <x-ui.icon name="arrow-right" class="size-3.5" />
            </a>
            @endforeach
        </div>
    </div>

    {{-- PREV / NEXT --}}
    <nav class="mt-8 grid grid-cols-1 gap-3 sm:grid-cols-2" aria-label="{{ __('Chapters') }}">
        @if($prev)
        <a href="{{ route('guide.show', $prev['slug']) }}" wire:navigate class="group rounded-lg border border-border bg-surface p-4 shadow-xs transition hover:border-brand-400">
            <p class="text-xs font-medium uppercase tracking-wide text-gray-400 dark:text-gray-500">{{ __('← Previous chapter') }}</p>
            <p class="mt-1 text-sm font-semibold text-gray-900 dark:text-white group-hover:text-brand-600 dark:group-hover:text-brand-400">{{ $prev['title'] }}</p>
        </a>
        @else
        <span></span>
        @endif
        @if($next)
        <a href="{{ route('guide.show', $next['slug']) }}" wire:navigate class="group rounded-lg border border-border bg-surface p-4 text-right shadow-xs transition hover:border-brand-400 sm:text-right">
            <p class="text-xs font-medium uppercase tracking-wide text-gray-400 dark:text-gray-500">{{ __('Next chapter →') }}</p>
            <p class="mt-1 text-sm font-semibold text-gray-900 dark:text-white group-hover:text-brand-600 dark:group-hover:text-brand-400">{{ $next['title'] }}</p>
        </a>
        @else
        <a href="{{ route('guide.index') }}" wire:navigate class="group rounded-lg border border-border bg-surface p-4 text-right shadow-xs transition hover:border-brand-400">
            <p class="text-xs font-medium uppercase tracking-wide text-gray-400 dark:text-gray-500">{{ __('The end — back to') }}</p>
            <p class="mt-1 text-sm font-semibold text-gray-900 dark:text-white group-hover:text-brand-600 dark:group-hover:text-brand-400">{{ __('The Shop Guide’s cover') }}</p>
        </a>
        @endif
    </nav>
</div>
