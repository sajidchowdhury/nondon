<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('New Expense') }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ __('Book an expense your branch paid for. Nothing leaves the drawer until the Main Branch Admin approves it (WF-22).') }}
            </p>
        </div>
        <a href="{{ route('expenses.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:hover:text-gray-300 mt-4 sm:mt-0">{{ __('Back to expenses') }}</a>
    </div>

    <x-ui.card title="{{ __('Expense details') }}" class="max-w-3xl">
        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2">
            <x-ui.field label="{{ __('Category') }}" name="category" hint="{{ __('e.g. Shop rent, Electricity, Repairs, Courier — up to 100 characters.') }}">
                <x-ui.input type="text" wire:model="category" class="mt-1" />
            </x-ui.field>
            <x-ui.field label="{{ __('Amount') }}" name="amount">
                <x-ui.input type="number" step="0.01" min="0" wire:model="amount" class="mt-1" />
            </x-ui.field>
            <x-ui.field label="{{ __('Expense date') }}" name="expenseDate">
                <x-ui.input type="date" wire:model="expenseDate" class="mt-1" />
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
            <x-ui.button variant="ghost" wire:click="$set('category', ''); $set('amount', ''); $set('description', '')">{{ __('Clear') }}</x-ui.button>
            <x-ui.button
                x-data
                @click="$dispatch('confirm', { id: 'expense-submit', title: @js(__('Submit this expense?')), message: @js(__('It goes to the Main Branch Admin for approval. The money leaves the branch drawer only when approved.')), confirmText: @js(__('Submit expense')) })">
                {{ __('Submit expense') }}
            </x-ui.button>
        </div>
    </x-ui.card>

    <span x-data @confirm-yes.window="$event.detail.id === 'expense-submit' && $wire.submitExpense()" class="hidden" aria-hidden="true"></span>
    <x-ui.confirm tone="brand" />
</div>
