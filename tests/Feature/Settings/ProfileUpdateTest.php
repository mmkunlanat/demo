<?php

use App\Models\Employee;
use App\Models\User;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Livewire;

test('the profile page shows the person\'s Central ID details', function () {
    $user = User::factory()->create(['username' => 'somchai.r', 'email' => 'somchai@example.com', 'name' => 'สมชาย รักบริการ']);
    Employee::query()->where('user_id', $user->id)->update(['department' => 'ฝ่ายขายและการตลาด', 'position' => 'เจ้าหน้าที่ขาย', 'mobile' => '081-111-2201']);

    $this->actingAs($user);

    $this->get(route('profile.edit'))
        ->assertOk()
        ->assertSee(['สมชาย รักบริการ', 'somchai.r', 'somchai@example.com', 'ฝ่ายขายและการตลาด', 'เจ้าหน้าที่ขาย', '081-111-2201'])
        ->assertSee('Central ID');
});

test('the profile cannot be changed or deleted from this application', function (string $method) {
    $this->actingAs(User::factory()->create());

    expect(fn () => Livewire::test('pages::settings.profile')->call($method))
        ->toThrow(MethodNotFoundException::class);
})->with(['updateProfileInformation', 'resendVerificationNotification']);

test('the profile page no longer offers to delete the account', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('profile.edit'))
        ->assertOk()
        ->assertDontSee('delete-user-form', false);
});

test('the security page points to Central ID for passwords', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('security.edit'))
        ->assertOk()
        ->assertSeeHtml('data-test="central-security"');
});
