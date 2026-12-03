<?php

namespace App\Contracts;

use App\Enums\UserRole;
use App\Models\User;

/**
 * The organisation's staff directory with each person's roles in the booking system.
 *
 * This is mock data and is separate from the accounts people sign in with.
 *
 * @phpstan-type StaffMember array{
 *     id: string,
 *     name: string,
 *     email: string,
 *     department: ?string,
 *     roles: list<UserRole>,
 *     is_active: bool,
 * }
 * @phpstan-type StaffMemberAttributes array{
 *     name: string,
 *     email: string,
 *     department: ?string,
 *     roles: list<string>,
 *     is_active: bool,
 * }
 */
interface StaffDirectory
{
    /**
     * Get every staff member, ordered by name.
     *
     * @return list<StaffMember>
     */
    public function all(): array;

    /**
     * @return StaffMember|null
     */
    public function find(string $id): ?array;

    /**
     * Find a staff member by email address (case-insensitive).
     *
     * @return StaffMember|null
     */
    public function findByEmail(string $email): ?array;

    /**
     * The department a signed-in user belongs to, from their staff record.
     */
    public function departmentOf(User $user): ?string;

    /**
     * @param  StaffMemberAttributes  $attributes
     * @return StaffMember
     */
    public function create(array $attributes): array;

    /**
     * @param  StaffMemberAttributes  $attributes
     * @return StaffMember
     */
    public function update(string $id, array $attributes): array;

    public function delete(string $id): void;
}
