<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('New Expense') }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ __('Book something your branch paid for. It is recorded and paid at once — the money leaves the cash box you name.') }}
            </p>
        </div>
        <a href="{{ route('expenses.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:hover:text-gray-300 mt-4 sm:mt-0">{{ __('Back to expenses') }}</a>
    </div>

    <x-ui.card title="{{ __('Expense details') }}" class="max-w-3xl">
        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2">
            {{-- The category is a MANAGED head (owner request, 2026-12-29): a searchable
                 select over the active heads, and "+" creates a new head in the
                 slide-over below. The expense stores the head's NAME. --}}
            <x-ui.field label="{{ __('Category') }}" name="categoryId" hint="{{ __('Pick an expense head — or add a new one with the + button.') }}" class="sm:col-span-2">
                <div class="mt-1 flex gap-2"
                     x-data="{
                        term: '',
                        open: false,
                        get list() {
                            const t = this.term.trim().toLowerCase();
                            return (this.$wire.categories || []).filter(c => ! t || c.name.toLowerCase().includes(t));
                        },
                        get selected() {
                            return (this.$wire.categories || []).find(c => String(c.id) === String(this.$wire.categoryId));
                        },
                        choose(c) { this.$wire.set('categoryId', String(c.id)); this.term = ''; this.open = false; }
                     }"
                     @expense-category-created.window="term = ''; open = false"
                     @keydown.escape.window="open = false"
                     @click.outside="open = false">
                    <div class="relative flex-1">
                        <input type="text" autocomplete="off" role="combobox" aria-expanded="false"
                               :value="term !== '' ? term : (selected ? selected.name : '')"
                               @focus="open = true; $nextTick(() => $el.select())"
                               @input="term = $el.value; open = true"
                               @keydown.arrow-down.prevent="open = true"
                               @keydown.enter.prevent="if (list.length) choose(list[0])"
                               placeholder="{{ __('Search a head… e.g. rent, electricity') }}"
                               class="block w-full rounded-md border border-gray-300 dark:border-gray-700 bg-white dark:bg-gray-900 px-3 py-2 text-sm text-gray-900 dark:text-white shadow-sm focus:border-brand-500 focus:ring-brand-500 dark:bg-gray-800" />
                        <div x-show="open" x-cloak role="listbox"
                             class="absolute z-20 mt-1 max-h-60 w-full overflow-auto rounded-md border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 py-1 shadow-lg">
                            <template x-for="c in list" :key="c.id">
                                <button type="button" role="option" @mousedown.prevent="choose(c)"
                                        class="flex w-full items-center justify-between px-3 py-2 text-left text-sm text-gray-900 dark:text-white hover:bg-brand-50 dark:hover:bg-brand-950/40"
                                        :class="selected && String(selected.id) === String(c.id) ? 'font-semibold text-brand-700 dark:text-brand-300' : ''">
                                    <span x-text="c.name"></span>
                                    <span x-show="selected && String(selected.id) === String(c.id)" class="text-brand-600 dark:text-brand-400">✓</span>
                                </button>
                            </template>
                            <p x-show="list.length === 0" class="px-3 py-2 text-sm text-gray-500 dark:text-gray-400">{{ __('No head matches — add it with the + button.') }}</p>
                        </div>
                    </div>
                    <x-ui.button type="button" variant="secondary" wire:click="$set('categoryModalOpen', true)" class="shrink-0" aria-label="{{ __('New expense head') }}">+ {{ __('New head') }}</x-ui.button>
                </div>
            </x-ui.field>
            <x-ui.field label="{{ __('Amount') }}" name="amount" class="sm:col-span-2">
                <x-ui.input type="number" step="0.01" min="0" wire:model="amount" class="mt-1" />
            </x-ui.field>
            <x-ui.field label="{{ __('Expense date') }}" name="expenseDate">
                <x-ui.input type="date" wire:model="expenseDate" class="mt-1" />
            </x-ui.field>
            {{-- WHO PAYS (the owner's decision, 2026-12-29): the money leaves
                 the booker's own cash in hand when it holds enough, the branch
                 drawer otherwise — so "cash in hand" drops the moment the
                 expense is recorded. The booker may name the box. --}}
            <x-ui.field label="{{ __('Paid from') }}" name="paidFrom"
                         hint="{{ __('Your cash in hand is :cash. Automatic uses it when you hold enough, otherwise the branch drawer.', ['cash' => number_format($myCash, 2)]) }}">
                <x-ui.select wire:model="paidFrom" class="mt-1">
                    <option value="">{{ __('Automatic (recommended)') }}</option>
                    <option value="till">{{ __('My cash in hand — :cash', ['cash' => number_format($myCash, 2)]) }}</option>
                    <option value="drawer">{{ __('The branch drawer') }}</option>
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('Description') }}" name="description" class="sm:col-span-2">
                <x-ui.textarea wire:model="description" rows="3" class="mt-1" placeholder="{{ __('What was paid for, and for which part of the shop.') }}"></x-ui.textarea>
            </x-ui.field>
        </div>

        {{-- Evidence upload (optional) — the private disk; the service validates size + content type. --}}
        <div class="mt-6">
            <p class="text-sm font-medium text-gray-900 dark:text-white">{{ __('Evidence (optional)') }}</p>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                {{ __('A photo of the receipt or the invoice. Up to :max KB; :types. Stored privately — only you, your branch supervisor and the admin can open it.', ['max' => $evidenceMaxKb, 'types' => implode(', ', $allowedExtensions)]) }}
            </p>

            <div class="mt-3">
                <input type="file" wire:model="evidence" accept="{{ collect($allowedExtensions)->map(fn ($e) => '.'.$e)->implode(',') }}"
                       class="block w-full text-sm text-gray-500 dark:text-gray-400 file:mr-4 file:rounded-md file:border-0 file:bg-brand-50 dark:file:bg-brand-950/50 file:px-4 file:py-2 file:text-sm file:font-medium file:text-brand-700 dark:file:text-brand-300 hover:file:bg-brand-100 dark:hover:file:bg-brand-900/40" />
            </div>

            <div wire:loading wire:target="evidence" class="mt-3">
                <div class="h-1.5 w-full overflow-hidden rounded-full bg-gray-200 dark:bg-gray-700">
                    <div class="h-full w-1/3 animate-pulse rounded-full bg-brand-600 progress-bar"></div>
                </div>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Uploading…') }}</p>
            </div>

            @error('evidence') <x-ui.error :message="$message" class="mt-2" /> @enderror

            @if($evidence)
            <div class="mt-3 flex flex-wrap items-center gap-3 rounded-md border border-border p-3">
                <x-ui.icon name="package" class="size-5 text-gray-400" />
                <div class="text-sm">
                    <div class="font-medium text-gray-900 dark:text-white">{{ $evidence->getClientOriginalName() }}</div>
                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ number_format($evidence->getSize() / 1024, 0) }} KB · {{ strtoupper($evidence->guessExtension() ?? '') }}</div>
                </div>
                <x-ui.button variant="ghost" size="sm" wire:click="removeEvidence">{{ __('Remove') }}</x-ui.button>
            </div>
            @endif
        </div>

        @if($errorMessage)
        <div class="mt-4 rounded-md bg-red-50 dark:bg-red-950/50 p-4">
            <p class="text-sm text-red-800 dark:text-red-300">{{ $errorMessage }}</p>
        </div>
        @endif

        <div class="mt-6 flex flex-col sm:flex-row sm:justify-end gap-3">
            <x-ui.button variant="ghost" wire:click="$set('categoryId', null); $set('amount', ''); $set('description', '')">{{ __('Clear') }}</x-ui.button>
            <x-ui.button
                x-data
                @click="$dispatch('confirm', { id: 'expense-submit', title: {{ Js::from(__('Record this expense?')) }}, message: {{ Js::from(__('The amount leaves the cash box now. An expense cannot be changed afterwards.')) }}, confirmText: {{ Js::from(__('Record expense')) }} })">
                {{ __('Record expense') }}
            </x-ui.button>
        </div>
    </x-ui.card>

    <span x-data @confirm-yes.window="$event.detail.id === 'expense-submit' && $wire.submitExpense()" class="hidden" aria-hidden="true"></span>
    <x-ui.confirm tone="brand" />

    {{-- "+" — a new expense head. The slide-over reads an Alpine `open`; this
         scope bridges it to the Livewire property so the server owns the state. --}}
    <div x-data="{
        get open() { return this.$wire.categoryModalOpen },
        set open(value) { this.$wire.set('categoryModalOpen', value) },
    }">
        <x-ui.slide-over title="{{ __('New expense head') }}">
            <div class="space-y-4">
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('A head is a category expenses are booked under — e.g. Shop rent, Electricity, Repairs. It becomes selectable on this form at once.') }}</p>
                <x-ui.field label="{{ __('Head name') }}" name="newCategoryName">
                    <x-ui.input type="text" wire:model="newCategoryName" class="mt-1" placeholder="{{ __('e.g. Shop rent') }}" wire:keydown.enter="createCategory" />
                </x-ui.field>
                <x-ui.field label="{{ __('Description (optional)') }}" name="newCategoryDescription">
                    <x-ui.textarea wire:model="newCategoryDescription" rows="2" class="mt-1" placeholder="{{ __('What this head covers — helps others pick the right one.') }}"></x-ui.textarea>
                </x-ui.field>
                @if($categoryError)
                    <x-ui.error :message="$categoryError" />
                @endif
                <div class="flex justify-end gap-3 pt-2">
                    <x-ui.button variant="ghost" wire:click="$set('categoryModalOpen', false)">{{ __('Cancel') }}</x-ui.button>
                    <x-ui.button wire:click="createCategory" wire:loading.attr="disabled">{{ __('Save head') }}</x-ui.button>
                </div>
            </div>
        </x-ui.slide-over>
    </div>
</div>
