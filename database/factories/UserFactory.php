<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Accounts shaped like central_id.users, with an employee record carrying the name.
 * Only usable in tests: outside tests the central_id connection is read-only.
 *
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'username' => fake()->unique()->userName(),
            'email' => fake()->unique()->safeEmail(),
            'password' => static::$password ??= Hash::make('password'),
            'status' => 'active',
            'is_admin' => false,
            'must_change_password' => false,
            'two_factor_method' => 'none',
            'failed_attempts' => 0,
            'name' => fake()->name(),
        ];
    }

    /**
     * Give every created account an employee record with its name.
     */
    public function configure(): static
    {
        return $this->afterCreating(function (User $user): void {
            [$firstName, $lastName] = array_pad(explode(' ', (string) $user->pendingName, 2), 2, '');

            Employee::query()->forceCreate([
                'user_id' => $user->id,
                'company_id' => 1,
                'employee_code' => 'EMP'.$user->id,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'department' => null,
                'has_ot' => false,
                'can_rotate_shift' => false,
            ]);
        });
    }

    /**
     * An account that still has to change its password in Central ID.
     */
    public function mustChangePassword(): static
    {
        return $this->state(fn (array $attributes): array => ['must_change_password' => true]);
    }

    /**
     * A suspended account.
     */
    public function suspended(): static
    {
        return $this->state(fn (array $attributes): array => ['status' => 'suspended']);
    }
}
