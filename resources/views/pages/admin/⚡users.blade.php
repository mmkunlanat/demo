<?php

use App\Contracts\StaffDirectory;
use App\Enums\UserRole;
use Flux\Flux;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * @phpstan-import-type StaffMember from StaffDirectory
 */
new #[Title('Users & roles')] class extends Component {
    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'role', except: '')]
    public string $roleFilter = '';

    public ?string $editingId = null;

    public ?string $deletingId = null;

    public string $name = '';

    public string $email = '';

    public ?string $department = null;

    /** @var list<string> */
    public array $roles = [];

    public bool $isActive = true;

    /**
     * @return list<StaffMember>
     */
    #[Computed]
    public function members(): array
    {
        $role = UserRole::tryFrom($this->roleFilter);
        $search = Str::lower(trim($this->search));

        return array_values(array_filter(
            app(StaffDirectory::class)->all(),
            fn (array $member): bool => ($role === null || in_array($role, $member['roles'], true))
                && ($search === '' || str_contains(Str::lower($member['name'].' '.$member['email'].' '.($member['department'] ?? '')), $search)),
        ));
    }

    /**
     * Number of active people holding each role.
     *
     * @return array<string, int>
     */
    #[Computed]
    public function roleCounts(): array
    {
        $counts = array_fill_keys(array_map(fn (UserRole $role): string => $role->value, UserRole::cases()), 0);

        foreach (app(StaffDirectory::class)->all() as $member) {
            if (! $member['is_active']) {
                continue;
            }

            foreach ($member['roles'] as $role) {
                $counts[$role->value]++;
            }
        }

        return $counts;
    }

    /**
     * Open the form for a new person.
     */
    public function create(): void
    {
        $this->resetForm();
        $this->roles = [UserRole::Booker->value];

        Flux::modal('user-form')->show();
    }

    /**
     * Open the form for an existing person.
     */
    public function edit(string $id): void
    {
        $member = app(StaffDirectory::class)->find($id) ?? abort(404);

        $this->resetForm();
        $this->editingId = $id;
        $this->name = $member['name'];
        $this->email = $member['email'];
        $this->department = $member['department'];
        $this->roles = array_map(fn (UserRole $role): string => $role->value, $member['roles']);
        $this->isActive = $member['is_active'];

        Flux::modal('user-form')->show();
    }

    /**
     * Create or update the person.
     */
    public function save(): void
    {
        $directory = app(StaffDirectory::class);
        $otherEmails = array_map(Str::lower(...), array_column(array_filter(
            $directory->all(),
            fn (array $member): bool => $member['id'] !== $this->editingId,
        ), 'email'));

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255', Rule::notIn($otherEmails)],
            'department' => ['nullable', 'string', 'max:100'],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => [Rule::enum(UserRole::class)],
            'isActive' => ['boolean'],
        ], [
            'email.not_in' => __('Someone else already uses this email address.'),
            'roles.required' => __('Choose at least one role.'),
            'roles.min' => __('Choose at least one role.'),
        ], [
            'name' => __('name'),
            'email' => __('email'),
            'department' => __('department'),
            'roles' => __('roles'),
        ]);

        if ($this->editingId !== null && $this->isOwnEntry($this->editingId) && ! $validated['isActive']) {
            $this->addError('isActive', __('You cannot deactivate your own account.'));

            return;
        }

        if ($this->wouldLeaveNoActiveAdmin($validated['roles'], $validated['isActive'])) {
            $this->addError('roles', __('The organisation needs at least one active administrator.'));

            return;
        }

        $attributes = [
            'name' => trim($validated['name']),
            'email' => trim($validated['email']),
            'department' => filled($validated['department'] ?? null) ? trim($validated['department']) : null,
            'roles' => array_values($validated['roles']),
            'is_active' => (bool) $validated['isActive'],
        ];

        $member = $this->editingId === null ? $directory->create($attributes) : $directory->update($this->editingId, $attributes);

        unset($this->members, $this->roleCounts);

        Flux::modal('user-form')->close();
        Flux::toast(variant: 'success', text: __(':name saved.', ['name' => $member['name']]));
    }

    /**
     * Ask for confirmation before removing a person.
     */
    public function confirmDelete(string $id): void
    {
        app(StaffDirectory::class)->find($id) ?? abort(404);

        $this->deletingId = $id;
        $this->resetErrorBag();

        Flux::modal('confirm-user-delete')->show();
    }

    /**
     * Remove the person, unless it is the signed-in user or the last active administrator.
     */
    public function delete(): void
    {
        $member = app(StaffDirectory::class)->find((string) $this->deletingId) ?? abort(404);

        if ($this->isOwnEntry($member['id'])) {
            $this->addError('delete', __('You cannot remove your own account.'));

            return;
        }

        if (in_array(UserRole::Admin, $member['roles'], true) && $member['is_active'] && $this->roleCounts[UserRole::Admin->value] <= 1) {
            $this->addError('delete', __('The organisation needs at least one active administrator.'));

            return;
        }

        app(StaffDirectory::class)->delete($member['id']);

        $this->deletingId = null;
        unset($this->members, $this->roleCounts);

        Flux::modal('confirm-user-delete')->close();
        Flux::toast(variant: 'warning', text: __(':name removed.', ['name' => $member['name']]));
    }

    /**
     * Determine whether a directory entry belongs to the signed-in user.
     */
    protected function isOwnEntry(string $id): bool
    {
        $member = app(StaffDirectory::class)->find($id);

        return $member !== null && Str::lower($member['email']) === Str::lower((string) auth()->user()?->email);
    }

    /**
     * Determine whether saving these roles would leave the organisation without an active administrator.
     *
     * @param  array<int, string>  $roles
     */
    protected function wouldLeaveNoActiveAdmin(array $roles, bool $isActive): bool
    {
        $keepsAdmin = $isActive && in_array(UserRole::Admin->value, $roles, true);

        if ($keepsAdmin || $this->editingId === null) {
            return false;
        }

        $current = app(StaffDirectory::class)->find($this->editingId);
        $wasActiveAdmin = $current !== null && $current['is_active'] && in_array(UserRole::Admin, $current['roles'], true);

        return $wasActiveAdmin && $this->roleCounts[UserRole::Admin->value] <= 1;
    }

    protected function resetForm(): void
    {
        $this->reset('editingId', 'name', 'email', 'department', 'roles', 'isActive');
        $this->resetErrorBag();
    }
}; ?>

<x-pages::admin.layout :heading="__('Users & roles')" :subheading="__('Who can book, approve, drive and administer. Roles here are mock data until accounts are linked to the database.')">
    <div class="grid grid-cols-2 gap-4 xl:grid-cols-4">
        @foreach (UserRole::cases() as $role)
            <button
                type="button"
                wire:key="role-card-{{ $role->value }}"
                wire:click="$set('roleFilter', '{{ $roleFilter === $role->value ? '' : $role->value }}')"
                @class([
                    'rounded-xl border p-4 text-start transition hover:border-zinc-400 dark:hover:border-zinc-500',
                    'border-zinc-800 dark:border-white' => $roleFilter === $role->value,
                    'border-zinc-200 dark:border-zinc-700' => $roleFilter !== $role->value,
                ])
            >
                <flux:badge size="sm" :color="$role->color()">{{ $role->label() }}</flux:badge>
                <div class="mt-2 text-3xl font-semibold tabular-nums text-zinc-800 dark:text-white">{{ $this->roleCounts[$role->value] }}</div>
                <flux:text class="mt-1 text-xs">{{ $role->description() }}</flux:text>
            </button>
        @endforeach
    </div>

    <flux:card class="space-y-4">
        <div class="flex flex-wrap items-end gap-3">
            <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search name, email or department')" class="min-w-60 flex-1" clearable />
            <flux:select wire:model.live="roleFilter" class="w-48">
                <flux:select.option value="">{{ __('All roles') }}</flux:select.option>
                @foreach (UserRole::cases() as $option)
                    <flux:select.option wire:key="role-filter-{{ $option->value }}" :value="$option->value">{{ $option->label() }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:button variant="primary" icon="user-plus" wire:click="create" data-test="add-user-button">{{ __('Add person') }}</flux:button>
        </div>

        @if (count($this->members) === 0)
            <flux:text class="py-8 text-center">{{ __('No people match these filters.') }}</flux:text>
        @else
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Name') }}</flux:table.column>
                    <flux:table.column>{{ __('Department') }}</flux:table.column>
                    <flux:table.column>{{ __('Roles') }}</flux:table.column>
                    <flux:table.column>{{ __('Status') }}</flux:table.column>
                    <flux:table.column></flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @foreach ($this->members as $member)
                        <flux:table.row :key="$member['id']">
                            <flux:table.cell>
                                <div class="flex items-center gap-3">
                                    <flux:avatar size="sm" :name="$member['name']" />
                                    <div>
                                        <div class="font-medium text-zinc-800 dark:text-white">{{ $member['name'] }}</div>
                                        <div class="text-xs text-zinc-500">{{ $member['email'] }}</div>
                                    </div>
                                </div>
                            </flux:table.cell>
                            <flux:table.cell>{{ $member['department'] ?? '—' }}</flux:table.cell>
                            <flux:table.cell>
                                <div class="flex flex-wrap gap-1">
                                    @foreach ($member['roles'] as $role)
                                        <flux:badge wire:key="{{ $member['id'] }}-{{ $role->value }}" size="sm" :color="$role->color()" inset="top bottom">{{ $role->label() }}</flux:badge>
                                    @endforeach
                                </div>
                            </flux:table.cell>
                            <flux:table.cell>
                                <flux:badge size="sm" :color="$member['is_active'] ? 'green' : 'zinc'" inset="top bottom">{{ $member['is_active'] ? __('Active') : __('Inactive') }}</flux:badge>
                            </flux:table.cell>
                            <flux:table.cell align="end" class="whitespace-nowrap">
                                <flux:button size="sm" variant="ghost" icon="pencil-square" inset="top bottom" wire:click="edit('{{ $member['id'] }}')" :aria-label="__('Edit :name', ['name' => $member['name']])" />
                                <flux:button size="sm" variant="ghost" icon="trash" inset="top bottom" wire:click="confirmDelete('{{ $member['id'] }}')" :aria-label="__('Delete :name', ['name' => $member['name']])" />
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @endif
    </flux:card>

    <flux:modal name="user-form" class="w-full max-w-lg">
        <form wire:submit="save" class="space-y-6">
            <flux:heading size="lg">{{ $editingId ? __('Edit :id', ['id' => $editingId]) : __('Add person') }}</flux:heading>

            <div class="grid gap-5 sm:grid-cols-2">
                <flux:input wire:model="name" :label="__('Full name')" />
                <flux:input wire:model="department" :label="__('Department')" :placeholder="__('e.g. Sales')" />
                <div class="sm:col-span-2">
                    <flux:input type="email" wire:model="email" :label="__('Email')" />
                </div>
                <div class="sm:col-span-2">
                    <flux:checkbox.group wire:model="roles" :label="__('Roles')">
                        @foreach (UserRole::cases() as $option)
                            <flux:checkbox wire:key="form-role-{{ $option->value }}" :value="$option->value" :label="$option->label()" :description="$option->description()" />
                        @endforeach
                    </flux:checkbox.group>
                </div>
                <div class="sm:col-span-2">
                    <flux:switch wire:model="isActive" :label="__('Active')" :description="__('Inactive people keep their history but cannot use the system.')" />
                    <flux:error name="isActive" />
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

    <flux:modal name="confirm-user-delete" class="w-full max-w-md">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Remove :id from the directory?', ['id' => $deletingId]) }}</flux:heading>
                <flux:text class="mt-1">{{ __('Consider marking the person inactive instead to keep their history.') }}</flux:text>
            </div>
            <flux:error name="delete" />
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="danger" wire:click="delete" data-test="confirm-delete-button">{{ __('Remove') }}</flux:button>
            </div>
        </div>
    </flux:modal>
</x-pages::admin.layout>
