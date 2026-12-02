<?php

use App\Models\Employee;
use App\Models\User;
use Laravel\Fortify\Features;

test('login screen can be rendered', function () {
    $this->get(route('login'))
        ->assertOk()
        ->assertSee('name="login"', false)
        ->assertDontSee(__('Sign up'))
        ->assertDontSee(__('Forgot your password?'));
});

test('users can sign in with their Central ID username or email', function (string $field) {
    $user = User::factory()->create(['username' => 'somchai.r', 'email' => 'Somchai@Example.com']);

    $login = $field === 'username' ? 'SOMCHAI.R' : 'somchai@example.com';

    $this->post(route('login.store'), ['login' => $login, 'password' => 'password'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticatedAs($user);
})->with(['username', 'email']);

test('a Central ID argon2id password is accepted', function () {
    $user = User::factory()->create(['password' => password_hash('secret-123', PASSWORD_ARGON2ID)]);

    $this->post(route('login.store'), ['login' => $user->username, 'password' => 'secret-123'])
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($user);
});

test('users can not sign in with a wrong password', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), ['login' => $user->username, 'password' => 'wrong-password'])
        ->assertSessionHasErrors('login');

    $this->assertGuest();
});

test('accounts that are not active, locked or deleted can not sign in', function (string $case) {
    $user = match ($case) {
        'suspended' => User::factory()->suspended()->create(),
        'locked' => User::factory()->create(['locked_until' => now()->addHour()]),
        default => tap(User::factory()->create(), fn (User $user) => $user->delete()),
    };

    $this->post(route('login.store'), ['login' => $user->username, 'password' => 'password'])
        ->assertSessionHasErrors('login');

    $this->assertGuest();
})->with(['suspended', 'locked', 'deleted']);

test('signing in with remember me writes nothing back to the account', function () {
    $user = User::factory()->create();
    $updatedAt = $user->fresh()->updated_at;

    $this->travel(5)->minutes();

    $this->post(route('login.store'), ['login' => $user->username, 'password' => 'password', 'remember' => 'on'])
        ->assertSessionHasNoErrors();

    expect($user->fresh()->updated_at->equalTo($updatedAt))->toBeTrue();
});

test('the person\'s name comes from their Central ID employee record', function () {
    $user = User::factory()->create(['name' => 'สมชาย รักบริการ']);

    expect(User::query()->find($user->id)->name)->toBe('สมชาย รักบริการ');
});

test('accounts asked to change their password can sign in and see a reminder', function () {
    $user = User::factory()->mustChangePassword()->create();

    $this->post(route('login.store'), ['login' => $user->username, 'password' => 'password'])
        ->assertSessionHasNoErrors();

    $this->get(route('booker'))
        ->assertOk()
        ->assertSeeHtml('data-test="change-password-reminder"');
});

test('the central identity database cannot be written to outside tests', function () {
    $user = User::query()->find(User::factory()->create()->id);

    config(['database.connections.central_id.read_only' => true]);

    expect(fn () => $user->forceFill(['status' => 'suspended'])->save())->toThrow(LogicException::class)
        ->and(fn () => $user->delete())->toThrow(LogicException::class)
        ->and(fn () => Employee::query()->first()->forceFill(['department' => 'IT'])->save())->toThrow(LogicException::class);

    config(['database.connections.central_id.read_only' => false]);

    expect($user->fresh()->status)->toBe('active');
});

test('account management features that would write to Central ID are off', function () {
    expect(Features::enabled(Features::registration()))->toBeFalse()
        ->and(Features::enabled(Features::resetPasswords()))->toBeFalse()
        ->and(Features::enabled(Features::twoFactorAuthentication()))->toBeFalse();
});

test('users can logout', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('logout'))->assertRedirect(route('home'));

    $this->assertGuest();
});
