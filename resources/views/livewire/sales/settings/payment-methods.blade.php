<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Payment Methods') }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ __('The POS payment catalog. A deactivated method disappears from the POS on its next load and stays readable for past sales — methods are never deleted.') }}
            </p>
        </div>
        <div class="mt-4 sm:mt-0">
            @if(! $creating)
            <x-ui.button wire:click="startCreate">{{ __('Add payment method') }}</x-ui.button>
            @endif
        </div>
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-brand-50 dark:bg-brand-950/50 p-4">
        <p class="text-sm text-brand-800 dark:text-brand-300">{{ session('success') }}</p>
    </div>
    @endif
    @if($successMessage)
    <div class="mb-4 rounded-md bg-brand-50 dark:bg-brand-950/50 p-4">
        <p class="text-sm text-brand-800 dark:text-brand-300">{{ $successMessage }}</p>
    </div>
    @endif

    @if($creating)
    <x-ui.card class="mb-4 border-brand-300 dark:border-brand-800">
        <h2 class="text-base font-semibold text-gray-900 dark:text-white mb-4">{{ __('Add payment method') }}</h2>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
                <x-ui.field :name="'newMethod.name'" class="min-w-40">
                    <x-ui.input type="text" wire:model="newMethod.name" placeholder="rocket" />
                </x-ui.field>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('The method key: lowercase letters, digits, underscores (e.g. rocket). PERMANENT once saved — past sales reference it. Seen by staff at the POS.') }}</p>
                @error('newMethod.name') <x-ui.error :message="$message" class="mt-1" /> @enderror
            </div>
            <div>
                <x-ui.field :name="'newMethod.display_name'" class="min-w-40">
                    <x-ui.input type="text" wire:model="newMethod.display_name" placeholder="Rocket" />
                </x-ui.field>
                @error('newMethod.display_name') <x-ui.error :message="$message" class="mt-1" /> @enderror
            </div>
            <div>
                <x-ui.field :name="'newMethod.sort_order'" class="w-28">
                    <x-ui.input type="number" min="0" max="65535" wire:model="newMethod.sort_order" />
                </x-ui.field>
                @error('newMethod.sort_order') <x-ui.error :message="$message" class="mt-1" /> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                    <x-ui.checkbox wire:model="newMethod.requires_reference" />
                    {{ __('Needs a transaction reference (like bKash)') }}
                </label>
                <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                    <x-ui.checkbox wire:model="newMethod.is_cash_method" />
                    {{ __('Counts as cash (flows into cash handover + daily closing)') }}
                </label>
                <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                    <x-ui.checkbox wire:model="newMethod.is_active" />
                    {{ __('Active — available at the POS immediately') }}
                </label>
            </div>
        </div>
        <div class="flex gap-2 mt-4">
            <x-ui.button wire:click="create">{{ __('Add method') }}</x-ui.button>
            <x-ui.button size="sm" variant="ghost" wire:click="cancelCreate">{{ __('Cancel') }}</x-ui.button>
        </div>
    </x-ui.card>
    @endif

    <x-ui.card class="mb-4">
        <p class="text-sm text-gray-600 dark:text-gray-400">
            {{ __('Active cash methods: :count. The POS needs at least one — the last one cannot be deactivated or lose its cash flag.', ['count' => $activeCashCount]) }}
        </p>
    </x-ui.card>

    <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th :label="__('Method')" />
                    <x-ui.table.th :label="__('Display name')" />
                    <x-ui.table.th :label="__('Reference required')" />
                    <x-ui.table.th :label="__('Counts as cash')" />
                    <x-ui.table.th :label="__('Sort order')" numeric />
                    <x-ui.table.th :label="__('Active')" />
                    <x-ui.table.th :label="__('Actions')" />
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @foreach($methods as $method)
                    @php $row = $rows[$method->id] ?? null; @endphp
                    @if((int) $editingId === (int) $method->id && $row !== null)
                    <tr class="bg-brand-50/40 dark:bg-brand-950/20">
                        <x-ui.table.td class="align-top"><span class="font-mono text-xs">{{ $method->name }}</span><div class="text-[10px] uppercase tracking-wide text-gray-400 mt-0.5">{{ __('immutable key') }}</div></x-ui.table.td>
                        <x-ui.table.td class="align-top">
                            <x-ui.field :name="'rows.'.$method->id.'.display_name'" class="min-w-40">
                                <x-ui.input type="text" wire:model="rows.{{ $method->id }}.display_name" class="mt-1" />
                            </x-ui.field>
                        </x-ui.table.td>
                        <x-ui.table.td class="align-top pt-4">
                            <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                <x-ui.checkbox wire:model="rows.{{ $method->id }}.requires_reference" />
                                {{ __('Required') }}
                            </label>
                        </x-ui.table.td>
                        <x-ui.table.td class="align-top pt-4">
                            <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                <x-ui.checkbox wire:model="rows.{{ $method->id }}.is_cash_method" />
                                {{ __('Cash') }}
                            </label>
                        </x-ui.table.td>
                        <x-ui.table.td class="align-top" numeric>
                            <x-ui.field :name="'rows.'.$method->id.'.sort_order'" class="w-24">
                                <x-ui.input type="number" min="0" max="65535" wire:model="rows.{{ $method->id }}.sort_order" class="mt-1" />
                            </x-ui.field>
                        </x-ui.table.td>
                        <x-ui.table.td class="align-top pt-4">
                            <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                <x-ui.checkbox wire:model="rows.{{ $method->id }}.is_active" />
                                {{ __('Active') }}
                            </label>
                            @error('rows.'.$method->id.'.is_active') <x-ui.error :message="$message" class="mt-1" /> @enderror
                            @error('rows.'.$method->id.'.is_cash_method') <x-ui.error :message="$message" class="mt-1" /> @enderror
                        </x-ui.table.td>
                        <x-ui.table.td class="align-top">
                            <div class="flex flex-col gap-2">
                                <x-ui.button size="sm" wire:click="save({{ $method->id }})">{{ __('Save') }}</x-ui.button>
                                <x-ui.button size="sm" variant="ghost" wire:click="cancel">{{ __('Cancel') }}</x-ui.button>
                            </div>
                        </x-ui.table.td>
                    </tr>
                    @else
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                        <x-ui.table.td><span class="font-mono text-xs">{{ $method->name }}</span></x-ui.table.td>
                        <x-ui.table.td class="font-medium text-gray-900! dark:text-white!">{{ $method->display_name }}</x-ui.table.td>
                        <x-ui.table.td>{{ $method->requires_reference ? __('Yes') : __('No') }}</x-ui.table.td>
                        <x-ui.table.td>
                            @if($method->is_cash_method)
                            <x-ui.badge variant="emerald">{{ __('Cash') }}</x-ui.badge>
                            @else
                            <span class="text-gray-400">—</span>
                            @endif
                        </x-ui.table.td>
                        <x-ui.table.td numeric>{{ $method->sort_order }}</x-ui.table.td>
                        <x-ui.table.td>
                            <x-ui.badge :variant="$method->is_active ? 'emerald' : 'gray'">{{ $method->is_active ? __('Active') : __('Inactive') }}</x-ui.badge>
                        </x-ui.table.td>
                        <x-ui.table.td>
                            <x-ui.button size="sm" variant="secondary" wire:click="edit({{ $method->id }})">{{ __('Edit') }}</x-ui.button>
                        </x-ui.table.td>
                    </tr>
                    @endif
                @endforeach
            </tbody>
        </x-ui.table.table>
    </x-ui.table.wrapper>
</div>
