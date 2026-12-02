@props([
    'model' => 'form',
    'departments' => [],
    'requesterDepartment' => null,
])

{{--
    The other departments a request concerns. Everyone in a ticked department can read the
    request (read only); only the booker can edit or cancel it.
--}}
@php
    $otherDepartments = array_values(array_filter($departments, fn (string $department): bool => $department !== $requesterDepartment));
@endphp

<div {{ $attributes }} data-test="related-departments-field">
    <flux:checkbox.group wire:model="{{ $model }}.related_departments" :label="__('Related departments (optional)')" :description="__('Ticked departments can view this request but cannot edit or cancel it.')">
        <div class="mt-2 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($otherDepartments as $department)
                <flux:checkbox wire:key="{{ $model }}-related-department-{{ $loop->index }}" :value="$department" :label="$department" />
            @endforeach
        </div>
    </flux:checkbox.group>
    <flux:error name="{{ $model }}.related_departments.*" />
</div>
