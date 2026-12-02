<?php

use App\Contracts\BookingRequestStore;
use App\Contracts\VehicleStore;
use App\Enums\BookingStatus;
use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use Flux\Flux;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * @phpstan-import-type Vehicle from VehicleStore
 */
new #[Title('Vehicles')] class extends Component {
    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'status', except: '')]
    public string $statusFilter = '';

    public ?string $editingId = null;

    public ?string $deletingId = null;

    public string $plate = '';

    public string $model = '';

    public string $type = '';

    public int|string|null $seats = 4;

    public string $status = '';

    public ?string $notes = null;

    /**
     * @return list<Vehicle>
     */
    #[Computed]
    public function vehicles(): array
    {
        $status = VehicleStatus::tryFrom($this->statusFilter);
        $search = Str::lower(trim($this->search));

        return array_values(array_filter(
            app(VehicleStore::class)->all(),
            fn (array $vehicle): bool => ($status === null || $vehicle['status'] === $status)
                && ($search === '' || str_contains(Str::lower($vehicle['label'].' '.$vehicle['type']->label()), $search)),
        ));
    }

    /**
     * Number of upcoming approved trips per vehicle label.
     *
     * @return array<string, int>
     */
    #[Computed]
    public function upcomingTripCounts(): array
    {
        $today = Date::today()->toDateString();
        $counts = [];

        foreach (app(BookingRequestStore::class)->all() as $request) {
            if ($request['status'] === BookingStatus::Approved && $request['travel_date'] >= $today && $request['vehicle']) {
                $counts[$request['vehicle']] = ($counts[$request['vehicle']] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * Open the form for a new vehicle.
     */
    public function create(): void
    {
        $this->resetForm();
        $this->type = VehicleType::Sedan->value;
        $this->status = VehicleStatus::Available->value;

        Flux::modal('vehicle-form')->show();
    }

    /**
     * Open the form for an existing vehicle.
     */
    public function edit(string $id): void
    {
        $vehicle = app(VehicleStore::class)->find($id) ?? abort(404);

        $this->resetForm();
        $this->editingId = $id;
        $this->plate = $vehicle['plate'];
        $this->model = $vehicle['model'];
        $this->type = $vehicle['type']->value;
        $this->seats = $vehicle['seats'];
        $this->status = $vehicle['status']->value;
        $this->notes = $vehicle['notes'];

        Flux::modal('vehicle-form')->show();
    }

    /**
     * Create or update the vehicle.
     */
    public function save(): void
    {
        $otherPlates = array_column(array_filter(
            app(VehicleStore::class)->all(),
            fn (array $vehicle): bool => $vehicle['id'] !== $this->editingId,
        ), 'plate');

        $validated = $this->validate([
            'plate' => ['required', 'string', 'max:20', Rule::notIn($otherPlates)],
            'model' => ['required', 'string', 'max:100'],
            'type' => ['required', Rule::enum(VehicleType::class)],
            'seats' => ['required', 'integer', 'min:1', 'max:60'],
            'status' => ['required', Rule::enum(VehicleStatus::class)],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'plate.not_in' => __('Another vehicle already uses this plate.'),
        ], [
            'plate' => __('plate'),
            'model' => __('model'),
            'type' => __('type'),
            'seats' => __('seats'),
            'status' => __('status'),
            'notes' => __('notes'),
        ]);

        $attributes = [
            'plate' => trim($validated['plate']),
            'model' => trim($validated['model']),
            'type' => $validated['type'],
            'seats' => (int) $validated['seats'],
            'status' => $validated['status'],
            'notes' => filled($validated['notes'] ?? null) ? trim($validated['notes']) : null,
        ];

        $vehicle = $this->editingId === null
            ? app(VehicleStore::class)->create($attributes)
            : app(VehicleStore::class)->update($this->editingId, $attributes);

        unset($this->vehicles);

        Flux::modal('vehicle-form')->close();
        Flux::toast(variant: 'success', text: __('Vehicle :label saved.', ['label' => $vehicle['label']]));
    }

    /**
     * Ask for confirmation before deleting a vehicle.
     */
    public function confirmDelete(string $id): void
    {
        app(VehicleStore::class)->find($id) ?? abort(404);

        $this->deletingId = $id;
        $this->resetErrorBag();

        Flux::modal('confirm-vehicle-delete')->show();
    }

    /**
     * Delete the vehicle unless it is booked for an upcoming trip.
     */
    public function delete(): void
    {
        $vehicle = app(VehicleStore::class)->find((string) $this->deletingId) ?? abort(404);

        if (($this->upcomingTripCounts[$vehicle['label']] ?? 0) > 0) {
            $this->addError('delete', __('This vehicle is assigned to upcoming trips. Reassign them first, or mark the vehicle as retired.'));

            return;
        }

        app(VehicleStore::class)->delete($vehicle['id']);

        $this->deletingId = null;
        unset($this->vehicles);

        Flux::modal('confirm-vehicle-delete')->close();
        Flux::toast(variant: 'warning', text: __('Vehicle :label deleted.', ['label' => $vehicle['label']]));
    }

    protected function resetForm(): void
    {
        $this->reset('editingId', 'plate', 'model', 'type', 'seats', 'status', 'notes');
        $this->resetErrorBag();
    }
}; ?>

<x-pages::admin.layout :heading="__('Vehicles')" :subheading="__('The fleet that can be assigned to trips. Only available vehicles can be dispatched.')">
    <flux:card class="space-y-4">
        <div class="flex flex-wrap items-end gap-3">
            <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search plate, model or type')" class="min-w-60 flex-1" clearable />
            <flux:select wire:model.live="statusFilter" class="w-48">
                <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
                @foreach (VehicleStatus::cases() as $option)
                    <flux:select.option wire:key="vehicle-status-{{ $option->value }}" :value="$option->value">{{ $option->label() }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:button variant="primary" icon="plus" wire:click="create" data-test="add-vehicle-button">{{ __('Add vehicle') }}</flux:button>
        </div>

        @if (count($this->vehicles) === 0)
            <flux:text class="py-8 text-center">{{ __('No vehicles match these filters.') }}</flux:text>
        @else
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Code') }}</flux:table.column>
                    <flux:table.column>{{ __('Vehicle') }}</flux:table.column>
                    <flux:table.column>{{ __('Type') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Seats') }}</flux:table.column>
                    <flux:table.column>{{ __('Status') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Upcoming trips') }}</flux:table.column>
                    <flux:table.column></flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @foreach ($this->vehicles as $vehicle)
                        <flux:table.row :key="$vehicle['id']">
                            <flux:table.cell class="font-mono text-xs">{{ $vehicle['id'] }}</flux:table.cell>
                            <flux:table.cell>
                                <div class="font-medium text-zinc-800 dark:text-white">{{ $vehicle['model'] }}</div>
                                <div class="text-xs text-zinc-500">{{ $vehicle['plate'] }}{{ $vehicle['notes'] ? ' · '.$vehicle['notes'] : '' }}</div>
                            </flux:table.cell>
                            <flux:table.cell>{{ $vehicle['type']->label() }}</flux:table.cell>
                            <flux:table.cell align="end" class="tabular-nums">{{ $vehicle['seats'] }}</flux:table.cell>
                            <flux:table.cell><flux:badge size="sm" :color="$vehicle['status']->color()" inset="top bottom">{{ $vehicle['status']->label() }}</flux:badge></flux:table.cell>
                            <flux:table.cell align="end" class="tabular-nums">{{ $this->upcomingTripCounts[$vehicle['label']] ?? 0 }}</flux:table.cell>
                            <flux:table.cell align="end" class="whitespace-nowrap">
                                <flux:button size="sm" variant="ghost" icon="pencil-square" inset="top bottom" wire:click="edit('{{ $vehicle['id'] }}')" :aria-label="__('Edit :name', ['name' => $vehicle['label']])" />
                                <flux:button size="sm" variant="ghost" icon="trash" inset="top bottom" wire:click="confirmDelete('{{ $vehicle['id'] }}')" :aria-label="__('Delete :name', ['name' => $vehicle['label']])" />
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @endif
    </flux:card>

    <flux:modal name="vehicle-form" class="w-full max-w-lg">
        <form wire:submit="save" class="space-y-6">
            <flux:heading size="lg">{{ $editingId ? __('Edit vehicle :id', ['id' => $editingId]) : __('Add vehicle') }}</flux:heading>

            <div class="grid gap-5 sm:grid-cols-2">
                <flux:input wire:model="model" :label="__('Model')" :placeholder="__('e.g. Toyota Commuter')" />
                <flux:input wire:model="plate" :label="__('Licence plate')" :placeholder="__('e.g. กข 1234')" />
                <flux:select wire:model="type" :label="__('Type')">
                    @foreach (VehicleType::cases() as $option)
                        <flux:select.option wire:key="form-type-{{ $option->value }}" :value="$option->value">{{ $option->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input type="number" min="1" max="60" wire:model="seats" :label="__('Seats')" />
                <div class="sm:col-span-2">
                    <flux:radio.group wire:model="status" :label="__('Status')" variant="segmented">
                        @foreach (VehicleStatus::cases() as $option)
                            <flux:radio wire:key="form-status-{{ $option->value }}" :value="$option->value" :label="$option->label()" />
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

    <flux:modal name="confirm-vehicle-delete" class="w-full max-w-md">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Delete vehicle :id?', ['id' => $deletingId]) }}</flux:heading>
                <flux:text class="mt-1">{{ __('Past bookings keep the vehicle name. This cannot be undone.') }}</flux:text>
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
