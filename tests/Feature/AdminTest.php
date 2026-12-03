<?php

use App\Contracts\BookingRequestStore;
use App\Contracts\BookingSettingsStore;
use App\Contracts\DriverStore;
use App\Contracts\StaffDirectory;
use App\Contracts\VehicleStore;
use App\Enums\BookingStatus;
use App\Enums\UserRole;
use App\Enums\VehicleStatus;
use App\Models\User;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Livewire;

beforeEach(function () {
    $this->freezeTime();
    $this->actingAs(User::factory()->create(['name' => 'ผู้ดูแล ทดสอบ', 'email' => 'admin@example.com']));
});

dataset('admin pages', ['admin.schedule', 'admin.dashboard', 'admin.bookings', 'admin.vehicles', 'admin.drivers', 'admin.users', 'admin.reports', 'admin.settings']);

test('guests are redirected to the login page', function (string $routeName) {
    auth()->logout();

    $this->get(route($routeName))->assertRedirect(route('login'));
})->with('admin pages');

test('every admin page renders', function (string $routeName) {
    $this->get(route($routeName))->assertOk();
})->with('admin pages');

/*
|--------------------------------------------------------------------------
| Overview
|--------------------------------------------------------------------------
*/

test('the overview shows workload and fleet readiness', function () {
    Livewire::test('pages::admin.dashboard')
        ->assertSet('metrics.pending', 3)
        ->assertSet('metrics.vehicles_available', 4)
        ->assertSet('metrics.vehicles_in_maintenance', 1)
        ->assertSet('metrics.drivers_available', 4)
        ->assertSeeInOrder([__('Needs a decision soon'), 'BK-0005', __('Fleet status')])
        ->assertSee('BK-0002');
});

/*
|--------------------------------------------------------------------------
| Bookings & dispatch
|--------------------------------------------------------------------------
*/

test('an admin can dispatch a request the department head approved and change its 24-hour times', function () {
    approveByDepartmentHead('BK-0006');

    Livewire::test('pages::admin.bookings')
        ->call('startDispatch', 'BK-0006')
        ->assertSet('departureTime', '06:00')
        ->set('departureTime', '07:30')
        ->set('returnTime', '18:15')
        ->set('vehicle', 'Toyota Commuter · ฮข 4821')
        ->set('driver', 'อนุชา แก้วมณี')
        ->call('dispatchBookingRequest')
        ->assertHasNoErrors();

    $dispatched = app(BookingRequestStore::class)->find('BK-0006');

    expect($dispatched['status'])->toBe(BookingStatus::Approved)
        ->and($dispatched['departure_time'])->toBe('07:30')
        ->and($dispatched['return_time'])->toBe('18:15')
        ->and($dispatched['vehicle'])->toBe('Toyota Commuter · ฮข 4821')
        ->and($dispatched['approver_name'])->toBe('หัวหน้าฝ่าย ทดสอบ');
});

test('an admin cannot dispatch or reject a request the department head has not approved', function () {
    Livewire::test('pages::admin.bookings')
        ->assertDontSeeHtml("startDispatch('BK-0006')")
        ->assertDontSeeHtml('startRejection')
        ->call('startDispatch', 'BK-0006')
        ->assertForbidden();

    Livewire::test('pages::admin.schedule')
        ->assertSet('unscheduledRequests', fn (array $waiting): bool => ! in_array('BK-0006', array_column($waiting, 'id'), true));

    expect(app(BookingRequestStore::class)->find('BK-0006'))
        ->status->toBe(BookingStatus::Pending)
        ->vehicle->toBeNull();
});

test('an approved trip can be reassigned to another vehicle and driver', function () {
    Livewire::test('pages::admin.bookings')
        ->call('startDispatch', 'BK-0002')
        ->assertSet('vehicle', 'Honda City · ขค 5678')
        ->set('vehicle', 'Toyota Fortuner · กข 1234')
        ->set('driver', 'ธีระ บุญมา')
        ->call('dispatchBookingRequest')
        ->assertHasNoErrors();

    expect(app(BookingRequestStore::class)->find('BK-0002'))
        ->vehicle->toBe('Toyota Fortuner · กข 1234')
        ->driver->toBe('ธีระ บุญมา');
});

test('dispatch suggests the smallest vehicle that fits the passengers', function () {
    approveByDepartmentHead('BK-0005');

    Livewire::test('pages::admin.bookings')
        ->call('startDispatch', 'BK-0005')
        ->assertSet('vehicle', 'Toyota Fortuner · กข 1234');
});

test('a driver already on an overlapping trip can still be given the job (one driver may take several jobs)', function () {
    $overlapping = app(BookingRequestStore::class)->create([
        'travel_date' => now()->addDays(2)->toDateString(),
        'departure_time' => '10:00',
        'return_time' => '11:00',
        'origin' => 'สำนักงานใหญ่',
        'destination' => 'สาขาบางนา',
        'passengers' => 2,
        'purpose' => 'ประชุม',
        'notes' => null,
    ], User::factory()->create());

    approveByDepartmentHead($overlapping['id']);

    Livewire::test('pages::admin.bookings')
        ->call('startDispatch', $overlapping['id'])
        ->set('vehicle', 'Toyota Commuter · ฮข 4821')
        ->set('driver', 'สมชาย ใจดี')
        ->call('dispatchBookingRequest')
        ->assertHasNoErrors();

    expect(app(BookingRequestStore::class)->find($overlapping['id']))
        ->vehicle->toBe('Toyota Commuter · ฮข 4821')
        ->driver->toBe('สมชาย ใจดี');
});

test('dispatch rejects unavailable vehicles and invalid times', function (string $field, mixed $value, string $errorField, string $rule) {
    approveByDepartmentHead('BK-0006');

    Livewire::test('pages::admin.bookings')
        ->call('startDispatch', 'BK-0006')
        ->set('vehicle', 'Toyota Commuter · ฮข 4821')
        ->set('driver', 'อนุชา แก้วมณี')
        ->set($field, $value)
        ->call('dispatchBookingRequest')
        ->assertHasErrors([$errorField => $rule]);

    expect(app(BookingRequestStore::class)->find('BK-0006')['vehicle'])->toBeNull();
})->with([
    'vehicle in maintenance' => ['vehicle', 'Isuzu D-Max · ทต 3456', 'vehicle', 'in'],
    'driver on leave' => ['driver', 'บุญส่ง ทองดี', 'driver', 'in'],
    'return before departure' => ['returnTime', '05:00', 'returnTime', 'after'],
    'time not in 24-hour format' => ['departureTime', '7:30 PM', 'departureTime', 'date_format'],
]);

test('an approved trip can be marked as completed', function () {
    Livewire::test('pages::admin.bookings')
        ->call('startCompletion', 'BK-0002')
        ->call('completeBookingRequest');

    expect(app(BookingRequestStore::class)->find('BK-0002')['status'])->toBe(BookingStatus::Completed);
});

test('only approved trips can be marked as completed', function () {
    Livewire::test('pages::admin.bookings')
        ->call('startCompletion', 'BK-0004')
        ->assertForbidden();
});

test('the admin page offers no way to cancel a request', function () {
    Livewire::test('pages::admin.bookings')
        ->assertDontSeeHtml('startCancellation')
        ->assertDontSeeHtml('confirm-cancellation');

    expect(fn () => Livewire::test('pages::admin.bookings')->call('startCancellation', 'BK-0002'))
        ->toThrow(MethodNotFoundException::class);

    expect(app(BookingRequestStore::class)->find('BK-0002')['status'])->toBe(BookingStatus::Approved);
});

/*
|--------------------------------------------------------------------------
| Vehicles
|--------------------------------------------------------------------------
*/

test('an admin can add a vehicle', function () {
    Livewire::test('pages::admin.vehicles')
        ->call('create')
        ->set('model', 'Toyota Hiace')
        ->set('plate', 'นข 7777')
        ->set('type', 'van')
        ->set('seats', 11)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Toyota Hiace');

    expect(app(VehicleStore::class)->find('VH-006'))
        ->label->toBe('Toyota Hiace · นข 7777')
        ->seats->toBe(11)
        ->status->toBe(VehicleStatus::Available);
});

test('vehicle plates must be unique', function () {
    Livewire::test('pages::admin.vehicles')
        ->call('create')
        ->set('model', 'Another car')
        ->set('plate', 'ขค 5678')
        ->set('seats', 4)
        ->call('save')
        ->assertHasErrors(['plate' => 'not_in']);
});

test('a vehicle put into maintenance can no longer be assigned', function () {
    Livewire::test('pages::admin.vehicles')
        ->call('edit', 'VH-003')
        ->set('status', VehicleStatus::Maintenance->value)
        ->call('save')
        ->assertHasNoErrors();

    approveByDepartmentHead('BK-0006');

    Livewire::test('pages::admin.bookings')
        ->call('startDispatch', 'BK-0006')
        ->set('vehicle', 'Toyota Commuter · ฮข 4821')
        ->set('driver', 'อนุชา แก้วมณี')
        ->call('dispatchBookingRequest')
        ->assertHasErrors(['vehicle' => 'in']);
});

test('a vehicle on an upcoming trip cannot be deleted', function () {
    Livewire::test('pages::admin.vehicles')
        ->call('confirmDelete', 'VH-001')
        ->call('delete')
        ->assertHasErrors('delete');

    expect(app(VehicleStore::class)->find('VH-001'))->not->toBeNull();
});

test('an unused vehicle can be deleted', function () {
    Livewire::test('pages::admin.vehicles')
        ->call('confirmDelete', 'VH-005')
        ->call('delete')
        ->assertHasNoErrors();

    expect(app(VehicleStore::class)->find('VH-005'))->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Drivers
|--------------------------------------------------------------------------
*/

test('an admin can add a driver and phone numbers are validated', function () {
    $component = Livewire::test('pages::admin.drivers')
        ->call('create')
        ->set('name', 'วีระ ขับดี')
        ->set('phone', 'not a phone')
        ->set('licenseNumber', '66001111')
        ->call('save')
        ->assertHasErrors(['phone' => 'regex']);

    $component->set('phone', '086-111-2222')->call('save')->assertHasNoErrors();

    expect(app(DriverStore::class)->findByName('วีระ ขับดี'))->not->toBeNull();
});

test('a driver on an upcoming trip cannot be deleted but an unassigned one can', function () {
    Livewire::test('pages::admin.drivers')
        ->call('confirmDelete', 'DR-001')
        ->call('delete')
        ->assertHasErrors('delete')
        ->call('confirmDelete', 'DR-005')
        ->call('delete')
        ->assertHasNoErrors();

    expect(app(DriverStore::class)->find('DR-001'))->not->toBeNull()
        ->and(app(DriverStore::class)->find('DR-005'))->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Users & roles
|--------------------------------------------------------------------------
*/

test('an admin can add a person with roles', function () {
    Livewire::test('pages::admin.users')
        ->call('create')
        ->set('name', 'กมล ใจเย็น')
        ->set('email', 'kamol@example.com')
        ->set('department', 'ฝ่ายบัญชี')
        ->set('roles', ['booker', 'approver'])
        ->call('save')
        ->assertHasNoErrors();

    expect(app(StaffDirectory::class)->findByEmail('kamol@example.com')['roles'])->toBe([UserRole::Booker, UserRole::Approver]);
});

test('a person needs a unique email and at least one role', function () {
    Livewire::test('pages::admin.users')
        ->call('create')
        ->set('name', 'ซ้ำ')
        ->set('email', 'somying@example.com')
        ->set('roles', [])
        ->call('save')
        ->assertHasErrors(['email' => 'not_in', 'roles' => 'required']);
});

test('the signed-in user cannot remove themselves', function () {
    Livewire::test('pages::admin.users')
        ->call('confirmDelete', 'US-001')
        ->call('delete')
        ->assertHasErrors('delete');

    expect(app(StaffDirectory::class)->find('US-001'))->not->toBeNull();
});

test('the last active administrator keeps the admin role', function () {
    app(StaffDirectory::class)->delete('US-008');
    app(StaffDirectory::class)->delete('US-009');

    Livewire::test('pages::admin.users')
        ->call('edit', 'US-001')
        ->set('roles', ['booker'])
        ->call('save')
        ->assertHasErrors('roles');

    expect(app(StaffDirectory::class)->find('US-001')['roles'])->toContain(UserRole::Admin);
});

/*
|--------------------------------------------------------------------------
| Reports
|--------------------------------------------------------------------------
*/

test('reports summarise the chosen period', function () {
    Livewire::test('pages::admin.reports')
        ->set('dateFrom', now()->subDays(10)->toDateString())
        ->set('dateTo', now()->addDays(5)->toDateString())
        ->assertSet('totals.requests', 9)
        ->assertSet('totals.trips', 6)
        ->assertSet('totals.passengers', 25)
        ->assertSet('totals.approval_rate', 86)
        ->assertSee('ฝ่ายขาย');
});

test('the report can be downloaded as CSV', function () {
    Livewire::test('pages::admin.reports')
        ->set('dateFrom', now()->subDays(10)->toDateString())
        ->set('dateTo', now()->addDays(5)->toDateString())
        ->call('exportCsv')
        ->assertFileDownloaded('booking-report-'.now()->subDays(10)->toDateString().'-to-'.now()->addDays(5)->toDateString().'.csv');
});

/*
|--------------------------------------------------------------------------
| Settings & rules
|--------------------------------------------------------------------------
*/

test('saved settings change the booking rules', function () {
    Livewire::test('pages::admin.settings')
        ->set('defaultOrigin', 'สาขาเชียงใหม่')
        ->set('serviceStartsAt', '07:00')
        ->set('serviceEndsAt', '19:00')
        ->set('maxPassengers', 8)
        ->set('allowSameDayBooking', false)
        ->call('save')
        ->assertHasNoErrors();

    Livewire::test('pages::booker.create')
        ->assertSet('form.origin', 'สาขาเชียงใหม่')
        ->set('form.travel_date', now()->toDateString())
        ->set('form.departure_time', '06:00')
        ->set('form.stops.0.place', 'ดอยสุเทพ')
        ->set('form.stops.0.passengers', 9)
        ->set('form.stops.0.detail', 'สำรวจพื้นที่')
        ->call('reviewNewRequest')
        ->assertHasErrors([
            'form.travel_date' => 'after_or_equal',
            'form.departure_time' => 'after_or_equal',
            'form.passengers' => 'max',
        ])
        ->assertSee(__('Trips must be within service hours (:start–:end).', ['start' => '07:00', 'end' => '19:00']));
});

test('service hours must end after they start', function () {
    Livewire::test('pages::admin.settings')
        ->set('serviceStartsAt', '18:00')
        ->set('serviceEndsAt', '08:00')
        ->call('save')
        ->assertHasErrors(['serviceEndsAt' => 'after']);
});

test('settings can be restored to the defaults', function () {
    app(BookingSettingsStore::class)->update([...app(BookingSettingsStore::class)->get(), 'max_passengers' => 3]);

    Livewire::test('pages::admin.settings')
        ->assertSet('maxPassengers', 3)
        ->call('resetToDefaults')
        ->assertSet('maxPassengers', 50);

    expect(app(BookingSettingsStore::class)->get()['max_passengers'])->toBe(50);
});
