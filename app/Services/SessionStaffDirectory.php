<?php

namespace App\Services;

use App\Contracts\StaffDirectory;
use App\Enums\UserRole;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;

/**
 * Mock staff directory kept in the session, seeded from config('booking.staff').
 *
 * The signed-in user is seeded as US-001 with every role.
 *
 * @phpstan-import-type StaffMember from StaffDirectory
 * @phpstan-import-type StaffMemberAttributes from StaffDirectory
 *
 * @phpstan-type StoredStaffMember array{id: string, name: string, email: string, department: ?string, roles: list<string>, is_active: bool}
 *
 * @extends SessionRecordCollection<StoredStaffMember>
 */
class SessionStaffDirectory extends SessionRecordCollection implements StaffDirectory
{
    public function __construct(Session $session, protected Guard $auth)
    {
        parent::__construct($session);
    }

    /**
     * {@inheritDoc}
     */
    public function all(): array
    {
        $members = array_map(fn (array $record): array => $this->hydrate($record), array_values($this->records()));

        usort($members, fn (array $first, array $second): int => strcmp($first['id'], $second['id']));

        return $members;
    }

    /**
     * {@inheritDoc}
     */
    public function find(string $id): ?array
    {
        $record = $this->records()[$id] ?? null;

        return $record === null ? null : $this->hydrate($record);
    }

    /**
     * {@inheritDoc}
     */
    public function findByEmail(string $email): ?array
    {
        foreach ($this->all() as $member) {
            if (Str::lower($member['email']) === Str::lower($email)) {
                return $member;
            }
        }

        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function departmentOf(User $user): ?string
    {
        return $user->email === null ? null : ($this->findByEmail($user->email)['department'] ?? null);
    }

    /**
     * {@inheritDoc}
     */
    public function create(array $attributes): array
    {
        $id = $this->nextIdentifier();
        $record = ['id' => $id, ...$this->onlyEditable($attributes)];

        $this->save($id, $record);

        return $this->hydrate($record);
    }

    /**
     * {@inheritDoc}
     */
    public function update(string $id, array $attributes): array
    {
        $record = [...$this->storedOrFail($id), ...$this->onlyEditable($attributes)];

        $this->save($id, $record);

        return $this->hydrate($record);
    }

    /**
     * {@inheritDoc}
     */
    public function delete(string $id): void
    {
        $this->storedOrFail($id);
        $this->remove($id);
    }

    protected function sessionKey(): string
    {
        return 'mock.staff_directory';
    }

    protected function identifierPrefix(): string
    {
        return 'US';
    }

    /**
     * @return array<string, StoredStaffMember>
     */
    protected function seedRecords(): array
    {
        $records = [];
        $user = $this->auth->user();

        if ($user instanceof User) {
            $records['US-001'] = [
                'id' => 'US-001',
                'name' => $user->name,
                'email' => (string) $user->email,
                'department' => $user->employee->department ?? 'ฝ่ายไอที',
                'roles' => array_map(fn (UserRole $role): string => $role->value, UserRole::cases()),
                'is_active' => true,
            ];
        }

        if (config('booking.staff_source') === 'central') {
            return [...$records, ...$this->centralStaffRecords($user instanceof User ? $user->id : null)];
        }

        foreach (config()->array('booking.staff') as $seed) {
            $records[(string) $seed['id']] = [
                'id' => (string) $seed['id'],
                'name' => (string) $seed['name'],
                'email' => (string) $seed['email'],
                'department' => isset($seed['department']) ? (string) $seed['department'] : null,
                'roles' => array_values(array_map(strval(...), (array) $seed['roles'])),
                'is_active' => (bool) $seed['is_active'],
            ];
        }

        return $records;
    }

    /**
     * Everyone else from the central identity database (read only), as bookers.
     * Roles stay the application's own data; only who people are comes from central_id.
     *
     * @return array<string, StoredStaffMember>
     */
    protected function centralStaffRecords(?int $signedInUserId): array
    {
        $records = [];

        $employees = Employee::query()
            ->with('user')
            ->whereHas('user')
            ->when($signedInUserId !== null, fn ($query) => $query->where('user_id', '!=', $signedInUserId))
            ->orderBy('employee_code')
            ->get();

        foreach ($employees as $employee) {
            $id = 'CID-'.$employee->user_id;

            $records[$id] = [
                'id' => $id,
                'name' => $employee->fullName(),
                'email' => Str::lower((string) $employee->user?->email),
                'department' => $employee->department,
                'roles' => [UserRole::Booker->value],
                'is_active' => $employee->user?->canSignIn() ?? false,
            ];
        }

        return $records;
    }

    /**
     * @param  StaffMemberAttributes  $attributes
     * @return array{name: string, email: string, department: ?string, roles: list<string>, is_active: bool}
     */
    protected function onlyEditable(array $attributes): array
    {
        return [
            'name' => $attributes['name'],
            'email' => Str::lower($attributes['email']),
            'department' => $attributes['department'] ?: null,
            'roles' => array_values(array_unique($attributes['roles'])),
            'is_active' => $attributes['is_active'],
        ];
    }

    /**
     * @param  StoredStaffMember  $record
     * @return StaffMember
     */
    protected function hydrate(array $record): array
    {
        return [
            'id' => $record['id'],
            'name' => $record['name'],
            'email' => $record['email'],
            'department' => $record['department'],
            'roles' => array_map(fn (string $role): UserRole => UserRole::from($role), $record['roles']),
            'is_active' => $record['is_active'],
        ];
    }
}
