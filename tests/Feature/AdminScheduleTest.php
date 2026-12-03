<?php

use App\Contracts\BookingRequestStore;
use App\Enums\BookingStatus;
use App\Enums\ScheduleReviewStatus;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->freezeTime();
    $this->actingAs(User::factory()->create());
});

/**
 * @param  array<string, mixed>  $overrides
 */
function fillNewJob(mixed $component, array $overrides = []): mixed
{
    $details = [
        'jobForm.travel_date' => now()->addDays(3)->toDateString(),
        'jobForm.departure_time' => '14:00',
        'jobForm.return_time' => '17:00',
        'jobForm.origin' => 'สำนักงานใหญ่',
        'jobForm.destination' => 'กรมสรรพากร',
        'jobForm.passengers' => 2,
        'jobForm.purpose' => 'ยื่นเอกสารภาษี',
        'vehicle' => 'Honda City · ขค 5678',
        'driver' => 'ธีระ บุญมา',
        ...$overrides,
    ];

    foreach ($details as $field => $value) {
        $component->set($field, $value);
    }

    return $component;
}

test('the vehicle schedule is the main admin page', function () {
    expect(route('admin.schedule', absolute: false))->toBe('/admin');

    $this->get(route('admin.schedule'))
        ->assertOk()
        ->assertSee(__('Add job'))
        ->assertSee(route('admin.dashboard'));

    $this->get(route('dashboard'))->assertSee(route('approver.schedules'));
});

test('the schedule lists upcoming dispatched trips in time order', function () {
    $schedule = Livewire::test('pages::admin.schedule')->instance();

    expect(array_column($schedule->filteredBookingRequests, 'id'))->toBe(['BK-0008', 'BK-0009', 'BK-0002', 'BK-0010']);
});

test('the schedule can be filtered by review status', function () {
    Livewire::test('pages::admin.schedule')
        ->set('reviewFilter', ScheduleReviewStatus::ChangesRequested->value)
        ->assertSee('BK-0010')
        ->assertDontSee(['BK-0008', 'BK-0009']);
});

test('a waiting request can be added to the schedule with a vehicle and driver', function () {
    approveByDepartmentHead('BK-0005');

    Livewire::test('pages::admin.schedule')
        ->call('startAddingJob')
        ->assertSet('addMode', 'request')
        ->assertSee('BK-0005')
        ->call('startDispatch', 'BK-0005')
        ->set('vehicle', 'Toyota Fortuner · กข 1234')
        ->set('driver', 'ธีระ บุญมา')
        ->set('departureTime', '09:30')
        ->call('dispatchBookingRequest')
        ->assertHasNoErrors()
        ->assertSee('BK-0005')
        ->assertSet('unscheduledRequests', fn (array $waiting): bool => ! in_array('BK-0005', array_column($waiting, 'id'), true));

    $trip = app(BookingRequestStore::class)->find('BK-0005');

    expect($trip['status'])->toBe(BookingStatus::Approved)
        ->and($trip['departure_time'])->toBe('09:30')
        ->and($trip['driver'])->toBe('ธีระ บุญมา')
        ->and($trip['schedule_review'])->toBe(ScheduleReviewStatus::Draft);
});

test('a new job can be created straight onto the schedule', function (bool $sendForReview, ScheduleReviewStatus $expectedReview) {
    fillNewJob(Livewire::test('pages::admin.schedule')->call('startAddingJob')->set('addMode', 'new'))
        ->call('createJob', $sendForReview)
        ->assertHasNoErrors()
        ->assertSee('BK-0011');

    $job = app(BookingRequestStore::class)->find('BK-0011');

    expect($job['status'])->toBe(BookingStatus::Approved)
        ->and($job['destination'])->toBe('กรมสรรพากร')
        ->and($job['vehicle'])->toBe('Honda City · ขค 5678')
        ->and($job['return_time'])->toBe('17:00')
        ->and($job['schedule_review'])->toBe($expectedReview);
})->with([
    'saved as a draft' => [false, ScheduleReviewStatus::Draft],
    'sent for review' => [true, ScheduleReviewStatus::PendingReview],
]);

test('a new job is not created when its details or assignment are invalid', function (array $overrides, string $field) {
    fillNewJob(Livewire::test('pages::admin.schedule')->call('startAddingJob')->set('addMode', 'new'), $overrides)
        ->call('createJob')
        ->assertHasErrors($field);

    expect(app(BookingRequestStore::class)->find('BK-0011'))->toBeNull();
})->with([
    'missing destination' => [['jobForm.destination' => ''], 'jobForm.destination'],
    'no driver' => [['driver' => ''], 'driver'],
    'too many passengers for the vehicle' => [['jobForm.passengers' => 6], 'vehicle'],
    'vehicle already booked at that time' => [['jobForm.travel_date' => now()->addDay()->toDateString(), 'jobForm.departure_time' => '09:00', 'vehicle' => 'Toyota Commuter · ฮข 4821', 'jobForm.passengers' => 2], 'vehicle'],
]);
