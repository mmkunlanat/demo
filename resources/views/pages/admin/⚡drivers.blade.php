<?php

use App\Contracts\BookingRequestStore;
use App\Contracts\DriverStore;
use App\Enums\BookingStatus;
use App\Enums\DriverStatus;
use Flux\Flux;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * @phpstan-import-type Driver from DriverStore
 */
new #[Title('Drivers')] class extends Component {
    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'status', except: '')]
    public string $statusFilter = '';

    public ?string $editingId = null;

    public ?string $deletingId = null;

    public string $name = '';

    public string $phone = '';

    public string $licenseNumber = '';

    public string $status = '';

    public ?string $notes = null;

    /**
     * @return list<Driver>
     */
    #[Computed]
    public function drivers(): array
    {
        $status = DriverStatus::tryFrom($this->statusFilter);
        $search = Str::lower(trim($this->search));

        return array_values(array_filter(
            app(DriverStore::class)->all(),
            fn (array $driver): bool => ($status === null || $driver['status'] === $status)
                && ($search === '' || str_contains(Str::lower($driver['name'].' '.$driver['phone'].' '.$driver['license_number']), $search)),
        ));
    }

    /**
     * Number of upcoming approved trips per driver name.
     *
     * @return array<string, int>
     */
    #[Computed]
    public function upcomingTripCounts(): array
    {
        $today = Date::today()->toDateString();
        $counts = [];

        foreach (app(BookingRequestStore::class)->all() as $request) {
            if ($request['status'] === BookingStatus::Approved && $request['travel_date'] >= $today && $request['driver']) {
                $counts[$request['driver']] = ($counts[$request['driver']] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * Open the form for a new driver.
     */
    public function create(): void
    {
        $this->resetForm();
        $this->status = DriverStatus::Available->value;

        Flux::modal('driver-form')->show();
    }

    /**
     * Open the form for an existing driver.
     */
    public function edit(string $id): void
    {
        $driver = app(DriverStore::class)->find($id) ?? abort(404);

        $this->resetForm();
        $this->editingId = $id;
        $this->name = $driver['name'];
        $this->phone = $driver['phone'];
        $this->licenseNumber = $driver['license_number'];
        $this->status = $driver['status']->value;
        $this->notes = $driver['notes'];

        Flux::modal('driver-form')->show();
    }

    /**
     * Create or update the driver.
     */
    public function save(): void
    {
        $otherLicences = array_column(array_filter(
            app(DriverStore::class)->all(),
            fn (array $driver): bool => $driver['id'] !== $this->editingId,
        ), 'license_number');

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', 'regex:/^[0-9+\-\s]{9,15}$/'],
            'licenseNumber' => ['required', 'string', 'max:20', Rule::notIn($otherLicences)],
            'status' => ['required', Rule::enum(DriverStatus::class)],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'licenseNumber.not_in' => __('Another driver already has this licence number.'),
        ], [
            'name' => __('name'),
            'phone' => __('phone'),
            'licenseNumber' => __('licence number'),
            'status' => __('status'),
            'notes' => __('notes'),
        ]);

        $attributes = [
            'name' => trim($validated['name']),
            'phone' => trim($validated['phone']),
            'license_number' => trim($validated['licenseNumber']),
            'status' => $validated['status'],
            'notes' => filled($validated['notes'] ?? null) ? trim($validated['notes']) : null,
        ];

        $driver = $this->editingId === null
            ? app(DriverStore::class)->create($attributes)
            : app(DriverStore::class)->update($this->editingId, $attributes);

        unset($this->drivers);

        Flux::modal('driver-form')->close();
        Flux::toast(variant: 'success', text: __('Driver :name saved.', ['name' => $driver['name']]));
    }

    /**
     * Ask for confirmation before deleting a driver.
     */
    public function confirmDelete(string $id): void
    {
        app(DriverStore::class)->find($id) ?? abort(404);

        $this->deletingId = $id;
        $this->resetErrorBag();

        Flux::modal('confirm-driver-delete')->show();
    }

    /**
     * Delete the driver unless they are assigned to an upcoming trip.
     */
    public function delete(): void
    {
        $driver = app(DriverStore::class)->find((string) $this->deletingId) ?? abort(404);

        if (($this->upcomingTripCounts[$driver['name']] ?? 0) > 0) {
            $this->addError('delete', __('This driver is assigned to upcoming trips. Reassign them first, or mark the driver as inactive.'));

            return;
        }

        app(DriverStore::class)->delete($driver['id']);

        $this->deletingId = null;
        unset($this->drivers);

        Flux::modal('confirm-driver-delete')->close();
        Flux::toast(variant: 'warning', text: __('Driver :name deleted.', ['name' => $driver['name']]));
    }

    protected function resetForm(): void
    {
        $this->reset('editingId', 'name', 'phone', 'licenseNumber', 'status', 'notes');
        $this->resetErrorBag();
    }
}; ?>

<x-pages::admin.layout :heading="__('Drivers')" :subheading="__('People who drive the fleet. Only available drivers can be dispatched.')">
    <flux:card class="space-y-4">
        <div class="flex flex-wrap items-end gap-3">
            <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search name, phone or licence')" class="min-w-60 flex-1" clearable />
            <flux:select wire:model.live="statusFilter" class="w-48">
                <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
                @foreach (DriverStatus::cases() as $option)
                    <flux:select.option wire:key="driver-status-{{ $option->value }}" :value="$option->value">{{ $option->label() }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:button variant="primary" icon="plus" wire:click="create" data-test="add-driver-button">{{ __('Add driver') }}</flux:button>
        </div>

        @if (count($this->drivers) === 0)
            <flux:text class="py-8 text-center">{{ __('No drivers match these filters.') }}</flux:text>
        @else
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Code') }}</flux:table.column>
                    <flux:table.column>{{ __('Name') }}</flux:table.column>
                    <flux:table.column>{{ __('Phone') }}</flux:table.column>
                    <flux:table.column>{{ __('Licence number') }}</flux:table.column>
                    <flux:table.column>{{ __('Status') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Upcoming trips') }}</flux:table.column>
                    <flux:table.column></flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @foreach ($this->drivers as $driver)
                        <flux:table.row :key="$driver['id']">
                            <flux:table.cell class="font-mono text-xs">{{ $driver['id'] }}</flux:table.cell>
                            <flux:table.cell>
                                <div class="font-medium text-zinc-800 dark:text-white">{{ $driver['name'] }}</div>
                                @if ($driver['notes'])
                                    <div class="text-xs text-zinc-500">{{ $driver['notes'] }}</div>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell class="font-mono text-sm">{{ $driver['phone'] }}</flux:table.cell>
                            <flux:table.cell class="font-mono text-sm">{{ $driver['license_number'] }}</flux:table.cell>
                            <flux:table.cell><flux:badge size="sm" :color="$driver['status']->color()" inset="top bottom">{{ $driver['status']->label() }}</flux:badge></flux:table.cell>
                            <flux:table.cell align="end" class="tabular-nums">{{ $this->upcomingTripCounts[$driver['name']] ?? 0 }}</flux:table.cell>
                            <flux:table.cell align="end" class="whitespace-nowrap">
                                <flux:button size="sm" variant="ghost" icon="pencil-square" inset="top bottom" wire:click="edit('{{ $driver['id'] }}')" :aria-label="__('Edit :name', ['name' => $driver['name']])" />
                                <flux:button size="sm" variant="ghost" icon="trash" inset="top bottom" wire:click="confirmDelete('{{ $driver['id'] }}')" :aria-label="__('Delete :name', ['name' => $driver['name']])" />
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @endif
    </flux:card>

    <flux:modal name="driver-form" class="w-full max-w-lg">
        <form wire:submit="save" class="space-y-6">
            <flux:heading size="lg">{{ $editingId ? __('Edit driver :id', ['id' => $editingId]) : __('Add driver') }}</flux:heading>

            <div class="grid gap-5 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <flux:input wire:model="name" :label="__('Full name')" />
                </div>
                <flux:input wire:model="phone" :label="__('Phone')" icon="phone" :placeholder="__('e.g. 081-234-5678')" />
                <flux:input wire:model="licenseNumber" :label="__('Licence number')" icon="identification" />
                <div class="sm:col-span-2">
                    <flux:radio.group wire:model="status" :label="__('Status')" variant="segmented">
                        @foreach (DriverStatus::cases() as $option)
                            <flux:radio wire:key="form-driver-status-{{ $option->value }}" :value="$option->value" :label="$option->label()" />
                        @endforeach
                    </flux:radio.group>
                </div>
                <div class="sm:col-span-2">
                    <flux:textarea wire:model="notes" :label="__('Notes (optional)')" rows="2" />
                </div>
            </div>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="confirm-driver-delete" class="w-full max-w-md">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Delete driver :id?', ['id' => $deletingId]) }}</flux:heading>
                <flux:text class="mt-1">{{ __('Past bookings keep the driver name. This cannot be undone.') }}</flux:text>
            </div>
            <flux:error name="delete" />
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="danger" wire:click="delete" data-test="confirm-delete-button">{{ __('Delete') }}</flux:button>
            </div>
        </div>
    </flux:modal>
</x-pages::admin.layout>
