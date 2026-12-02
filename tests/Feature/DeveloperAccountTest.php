<?php

use App\Models\User;
use App\Services\DeveloperAccount;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config()->set('auth.developer_account', [
        'enabled' => true,
        'email' => 'admin01@example.com',
        'username' => 'admin01',
        'name' => 'ผู้พัฒนาระบบ',
        'password_hash' => password_hash('1234567890', PASSWORD_ARGON2ID),
    ]);
});

test('the developer account signs in with its email or username', function (string $login) {
    $this->post(route('login.store'), ['login' => $login, 'password' => '1234567890'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticated();
    expect(auth()->id())->toBe(DeveloperAccount::ID)
        ->and(auth()->user()->name)->toBe('ผู้พัฒนาระบบ');
})->with(['ADMIN01@example.com', 'admin01']);

test('the developer account stays signed in on later pages and writes nothing to central_id', function () {
    $this->post(route('login.store'), ['login' => 'admin01@example.com', 'password' => '1234567890']);

    $this->get(route('dashboard'))->assertOk();
    $this->get(route('booker'))->assertOk();

    expect(auth()->id())->toBe(DeveloperAccount::ID)
        ->and(DB::connection('central_id')->table('users')->count())->toBe(0);
});

test('the developer account refuses a wrong password', function () {
    $this->post(route('login.store'), ['login' => 'admin01@example.com', 'password' => 'wrong-password'])
        ->assertSessionHasErrors('login');

    $this->assertGuest();
});

test('the developer account does not work when it is disabled', function () {
    config()->set('auth.developer_account.enabled', false);

    $this->post(route('login.store'), ['login' => 'admin01@example.com', 'password' => '1234567890'])
        ->assertSessionHasErrors('login');

    $this->assertGuest();
});

test('the developer account never works in production', function () {
    app()->detectEnvironment(fn (): string => 'production');

    $developerAccount = app(DeveloperAccount::class);

    expect($developerAccount->attempt('admin01@example.com', '1234567890'))->toBeNull()
        ->and($developerAccount->user())->toBeNull();
});

test('a signed-in developer session ends once the account is disabled', function () {
    $this->post(route('login.store'), ['login' => 'admin01@example.com', 'password' => '1234567890']);

    config()->set('auth.developer_account.enabled', false);
    auth()->forgetGuards();

    $this->get(route('dashboard'))->assertRedirect(route('login'));
});

test('central_id users still sign in alongside the developer account', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), ['login' => $user->username, 'password' => 'password'])
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($user);
});
