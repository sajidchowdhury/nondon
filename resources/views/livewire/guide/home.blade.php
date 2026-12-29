<div>
    {{-- HERO --}}
    <div class="overflow-hidden rounded-xl border border-border bg-brand-600 p-8 text-white shadow-sm sm:p-10">
        <div class="flex flex-col gap-6 lg:flex-row lg:items-center lg:justify-between">
            <div class="max-w-2xl">
                <p class="flex items-center gap-2 text-sm font-semibold uppercase tracking-wide text-brand-100">
                    <x-ui.icon name="book-open" class="size-4" />
                    {{ __('The Shop Guide') }}
                </p>
                <h1 class="mt-2 text-3xl font-bold sm:text-4xl">{{ __('Your whole workflow, explained with pictures') }}</h1>
                <p class="mt-3 text-base leading-relaxed text-brand-50">
                    {{ __('Nine short chapters — products, the counter, buying and moving stock, online, returns, the fiscal year, the cash day, and your team. Plain words, friendly diagrams, and every step says WHO does it. Written for you, not for a manual shelf.') }}
                </p>
            </div>
            <div class="flex shrink-0 flex-wrap gap-3 lg:flex-col lg:items-end">
                <span class="inline-flex items-center gap-2 rounded-full bg-white/15 px-4 py-2 text-sm font-medium backdrop-blur">
                    <x-ui.icon name="clock" class="size-4" /> {{ __('About 20 minutes for the whole tour') }}
                </span>
                <span class="inline-flex items-center gap-2 rounded-full bg-white/15 px-4 py-2 text-sm font-medium backdrop-blur">
                    <x-ui.icon name="image" class="size-4" /> {{ __('Pictures instead of jargon') }}
                </span>
            </div>
        </div>
    </div>

    {{-- THE WHOLE SHOP IN SIXTY SECONDS --}}
    <div class="mt-10">
        <div class="flex flex-wrap items-end justify-between gap-2">
            <div>
                <h2 class="text-xl font-bold text-gray-900 dark:text-white">{{ __('The whole shop in 60 seconds') }}</h2>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Follow one dress through the business — from the day a dress arrives to the audit log. Every stop links the chapter that tells the story.') }}</p>
            </div>
            <p class="text-xs font-medium uppercase tracking-wide text-gray-400 dark:text-gray-500">{{ __('Scroll →') }}</p>
        </div>
        <div class="mt-4">
            <x-guide.journey :stops="$journey" />
        </div>
    </div>

    {{-- THE CHAPTERS --}}
    <div class="mt-10">
        <h2 class="text-xl font-bold text-gray-900 dark:text-white">{{ __('Pick a chapter') }}</h2>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Each one stands alone — read what you need today and come back for the rest.') }}</p>

        <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
            @foreach($chapters as $index => $chapter)
            <a href="{{ route('guide.show', $chapter['slug']) }}" wire:navigate
               class="group relative overflow-hidden rounded-lg border border-border bg-surface p-5 shadow-xs transition hover:border-brand-400 hover:shadow-md">
                <div class="flex items-start justify-between gap-3">
                    <span class="flex size-11 items-center justify-center rounded-lg bg-gray-100 text-gray-700 transition group-hover:bg-brand-600 group-hover:text-white dark:bg-gray-800 dark:text-gray-300" aria-hidden="true">
                        <x-ui.icon :name="$chapter['icon']" class="size-5" />
                    </span>
                    <span class="text-3xl font-bold text-gray-100 transition group-hover:text-brand-100 dark:text-gray-800 dark:group-hover:text-brand-900" aria-hidden="true">{{ str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT) }}</span>
                </div>
                <h3 class="mt-3 text-base font-semibold text-gray-900 dark:text-white">{{ $chapter['title'] }}</h3>
                <p class="mt-1 text-sm leading-relaxed text-gray-600 dark:text-gray-400">{{ $chapter['tagline'] }}</p>
                <div class="mt-4 flex flex-wrap items-center gap-2">
                    <span class="inline-flex items-center gap-1 rounded-full bg-gray-100 px-2.5 py-1 text-xs font-medium text-gray-600 dark:bg-gray-800 dark:text-gray-300">
                        <x-ui.icon name="clock" class="size-3.5" /> {{ __(':n min', ['n' => $chapter['minutes']]) }}
                    </span>
                    @foreach(collect($chapter['who'])->take(2) as $who)
                    <span class="rounded-full bg-gray-100 px-2.5 py-1 text-xs font-medium text-gray-600 dark:bg-gray-800 dark:text-gray-300">{{ $who }}</span>
                    @endforeach
                    @if(count($chapter['who']) > 2)
                    <span class="rounded-full bg-gray-100 px-2.5 py-1 text-xs font-medium text-gray-600 dark:bg-gray-800 dark:text-gray-300">+{{ count($chapter['who']) - 2 }}</span>
                    @endif
                </div>
                <p class="mt-3 inline-flex items-center gap-1 text-sm font-medium text-brand-600 dark:text-brand-400">{{ __('Read this chapter') }} <x-ui.icon name="arrow-right" class="size-4 transition group-hover:translate-x-0.5" /></p>
            </a>
            @endforeach
        </div>
    </div>
</div>
