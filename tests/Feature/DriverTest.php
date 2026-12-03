<?php

use App\Contracts\BookingRequestStore;
use App\Enums\BookingStatus;
use App\Enums\ScheduleReviewStatus;
use App\Enums\TripIssue;
use App\Enums\TripProgress;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->freezeTime();
    $this->actingAs(User::factory()->create());
});

/**
 * A trip for สมชาย ใจดี (DR-001) on the given day with two destinations, released to him.
 *
 * @return array<string, mixed>
 */
function twoStopTripFor(string $travelDate): array
{
    $store = app(BookingRequestStore::class);
    $trip = $store->create([
        'travel_date' => $travelDate,
        'departure_time' => '09:30',
        'return_time' => '17:00',
        'origin' => 'สำนักงานใหญ่',
        'destination' => 'สาขาอมตะนคร จ.ชลบุรี',
        'passengers' => 2,
        'purpose' => 'ติดตั้งอุปกรณ์เน็ตเวิร์ก',
        'notes' => 'ผู้โดยสาร 2 ท่าน',
        'stops' => [
            ['detail' => 'ติดตั้งอุปกรณ์เน็ตเวิร์ก', 'time' => '09:30', 'passengers' => 2, 'place' => 'สาขาอมตะนคร จ.ชลบุรี'],
            ['detail' => 'เดินทางกลับสำนักงานใหญ่', 'time' => '14:30', 'passengers' => 2, 'place' => 'สำนักงานใหญ่ พระราม 9'],
        ],
        'requester_phone' => '089-123-4567',
    ], User::factory()->create(['name' => 'กิตติศักดิ์']));

    $store->assign($trip['id'], auth()->user(), 'Hyundai H-1 · งจ 9012', 'สมชาย ใจดี', '09:30', '17:00');
    $store->submitSchedule($trip['id'], auth()->user());
    $store->approveSchedule($trip['id'], User::factory()->create(['name' => 'เกรียงไกร มีอำนาจ']), 'อนุมัติตารางจัดรถเรียบร้อย');

    return $store->find($trip['id']);
}

test('guests are redirected to the login page', function () {
    auth()->logout();

    $this->get(route('driver'))->assertRedirect(route('login'));
});

test('the page opens on the busiest available driver with every approved trip in time order', function () {
    Livewire::test('pages::driver.index', ['tab' => 'all'])
        ->assertSet('driverId', 'DR-001')
        ->assertSee('สมชาย ใจดี')
        ->assertSeeInOrder(['BK-0007', 'BK-0008', 'BK-0002'])
        ->assertDontSee('BK-0001');
});

test('the today tab shows only today\'s trips with who approved the schedule', function () {
    $trip = twoStopTripFor(now()->toDateString());

    $this->get(route('driver'))
        ->assertOk()
        ->assertSee(['BK-0008', $trip['id'], 'เกรียงไกร มีอำนาจ', 'อนุมัติตารางจัดรถเรียบร้อย', 'งจ 9012', 'สาขาอมตะนคร จ.ชลบุรี', '089-123-4567'])
        ->assertDontSee(['BK-0002', 'BK-0007']);
});

test('the next day tab shows a job as soon as it is assigned, locked until its schedule is approved', function () {
    $store = app(BookingRequestStore::class);
    $store->assign('BK-0005', auth()->user(), 'Hyundai H-1 · งจ 9012', 'สมชาย ใจดี', '10:00', '15:30');

    Livewire::test('pages::driver.index', ['tab' => 'next'])
        ->assertSee(['BK-0005', 'รอยืนยันตาราง'])
        ->assertSeeHtml(['data-test="awaiting-confirmation-BK-0005"', 'data-test="accept-locked-BK-0005"'])
        ->assertDontSeeHtml('data-test="accept-BK-0005"');

    $store->submitSchedule('BK-0005', auth()->user());
    $store->approveSchedule('BK-0005', auth()->user());

    Livewire::test('pages::driver.index', ['tab' => 'next'])
        ->assertDontSeeHtml('data-test="awaiting-confirmation-BK-0005"')
        ->assertSeeHtml('data-test="accept-BK-0005"');
});

test('a driver whose name matches the signed-in user sees their own trips', function () {
    $this->actingAs(User::factory()->create(['name' => 'ประเสริฐ วงศ์ดี']));

    Livewire::test('pages::driver.index', ['tab' => 'all'])
        ->assertSet('driverId', 'DR-002')
        ->assertSee('BK-0001')
        ->assertDontSee('BK-0008');
});

test('a driver accepts, sets off, finishes each destination in order, then finishes the job', function () {
    $trip = twoStopTripFor(now()->toDateString());

    Livewire::test('pages::driver.index')->call('startTrip', $trip['id'])->assertForbidden();
    Livewire::test('pages::driver.index')->call('completeStop', $trip['id'], 0)->assertForbidden();

    Livewire::test('pages::driver.index')->call('acceptTrip', $trip['id'])->assertHasNoErrors();
    expect(app(BookingRequestStore::class)->find($trip['id'])['trip_progress'])->toBe(TripProgress::Accepted);

    Livewire::test('pages::driver.index')->call('acceptTrip', $trip['id'])->assertForbidden();

    Livewire::test('pages::driver.index')->call('startTrip', $trip['id']);
    expect(app(BookingRequestStore::class)->find($trip['id'])['trip_progress'])->toBe(TripProgress::EnRoute);

    Livewire::test('pages::driver.index')->call('completeStop', $trip['id'], 1)->assertForbidden();

    $this->travel(30)->minutes();
    $component = Livewire::test('pages::driver.index')->call('completeStop', $trip['id'], 0);

    $halfway = app(BookingRequestStore::class)->find($trip['id']);
    expect($halfway['status'])->toBe(BookingStatus::Approved)
        ->and($halfway['stop_completions'][0])->toBe(now()->toIso8601String())
        ->and($halfway['stop_completions'][1] ?? null)->toBeNull();

    $component->call('finishTrip', $trip['id'])->assertForbidden();

    $component = Livewire::test('pages::driver.index')
        ->call('completeStop', $trip['id'], 1)
        ->assertSeeHtml('data-test="finish-'.$trip['id'].'"');

    $allStopsDone = app(BookingRequestStore::class)->find($trip['id']);
    expect($allStopsDone['status'])->toBe(BookingStatus::Approved)
        ->and($allStopsDone['trip_progress'])->toBe(TripProgress::EnRoute)
        ->and($allStopsDone['stop_completions'])->not->toContain(null);

    $component->call('finishTrip', $trip['id'])->assertHasNoErrors();

    $finished = app(BookingRequestStore::class)->find($trip['id']);
    expect($finished['status'])->toBe(BookingStatus::Completed)
        ->and($finished['trip_progress'])->toBe(TripProgress::Delivered)
        ->and(end($finished['trip_log'])['by'])->toBe('สมชาย ใจดี');

    $component->assertSee('ปฏิบัติภารกิจเสร็จสิ้นครบทุกจุดหมายแล้ว (2/2 งาน)');
});

test('the last finished destination can be undone until the job is finished', function () {
    $trip = twoStopTripFor(now()->toDateString());
    $component = Livewire::test('pages::driver.index')
        ->call('acceptTrip', $trip['id'])
        ->call('startTrip', $trip['id'])
        ->call('completeStop', $trip['id'], 0)
        ->call('undoStop', $trip['id'], 0);

    expect(app(BookingRequestStore::class)->find($trip['id'])['stop_completions'][0])->toBeNull();

    $component->call('completeStop', $trip['id'], 0)
        ->call('completeStop', $trip['id'], 1)
        ->call('undoStop', $trip['id'], 1);

    expect(app(BookingRequestStore::class)->find($trip['id'])['stop_completions'][1])->toBeNull();

    $component->call('completeStop', $trip['id'], 1)
        ->call('finishTrip', $trip['id'])
        ->call('undoStop', $trip['id'], 1)
        ->assertForbidden();

    expect(app(BookingRequestStore::class)->find($trip['id'])['status'])->toBe(BookingStatus::Completed);
});

test('a trip without mission rows has one destination, then the job is finished', function () {
    Livewire::test('pages::driver.index')
        ->call('acceptTrip', 'BK-0008')
        ->call('startTrip', 'BK-0008')
        ->call('completeStop', 'BK-0008', 0)
        ->call('finishTrip', 'BK-0008');

    expect(app(BookingRequestStore::class)->find('BK-0008')['status'])->toBe(BookingStatus::Completed);
});

test('a finished trip cannot be accepted or started again', function (string $action) {
    Livewire::test('pages::driver.index')
        ->call($action, 'BK-0007')
        ->assertForbidden();
})->with(['acceptTrip', 'startTrip']);

test('a driver cannot see or update another driver\'s trip', function () {
    Livewire::test('pages::driver.index')
        ->call('acceptTrip', 'BK-0001')
        ->assertNotFound();

    expect(app(BookingRequestStore::class)->find('BK-0001')['trip_progress'])->toBe(TripProgress::Delivered);
});

test('a driver can report a problem that the booker then sees', function () {
    Livewire::test('pages::driver.index')
        ->call('startNote', 'BK-0002')
        ->set('issueType', TripIssue::Delay->value)
        ->set('issueNote', 'รถติดถนนพระราม 4 ล่าช้าประมาณ 20 นาที')
        ->call('saveNote')
        ->assertHasNoErrors();

    $entry = collect(app(BookingRequestStore::class)->find('BK-0002')['trip_log'])->last();

    expect($entry['kind'])->toBe('issue')
        ->and($entry['issue'])->toBe(TripIssue::Delay);

    Livewire::test('pages::booker.index')
        ->call('showBookingRequest', 'BK-0002')
        ->assertSee(['รถติดถนนพระราม 4 ล่าช้าประมาณ 20 นาที', TripIssue::Delay->label()]);
});

test('a note needs details', function () {
    Livewire::test('pages::driver.index')
        ->call('startNote', 'BK-0002')
        ->call('saveNote')
        ->assertHasErrors(['issueNote' => 'required']);
});

test('switching driver shows that driver\'s trips', function () {
    Livewire::test('pages::driver.index', ['tab' => 'all'])
        ->set('driverId', 'DR-002')
        ->assertSee('ประเสริฐ วงศ์ดี')
        ->assertSee('BK-0001')
        ->assertDontSee('BK-0008');
});

test('reassigning a trip to another driver resets its progress and needs a new schedule review', function () {
    Livewire::test('pages::admin.bookings')
        ->call('startDispatch', 'BK-0002')
        ->set('driver', 'ธีระ บุญมา')
        ->call('dispatchBookingRequest')
        ->assertHasNoErrors();

    $trip = app(BookingRequestStore::class)->find('BK-0002');

    expect($trip['trip_progress'])->toBe(TripProgress::Assigned)
        ->and($trip['schedule_review'])->toBe(ScheduleReviewStatus::Draft);

    Livewire::test('pages::driver.index', ['tab' => 'all'])
        ->set('driverId', 'DR-001')
        ->assertDontSee('BK-0002')
        ->set('driverId', 'DR-004')
        ->assertSeeHtml('data-test="accept-locked-BK-0002"');

    app(BookingRequestStore::class)->submitSchedule('BK-0002', auth()->user());
    app(BookingRequestStore::class)->approveSchedule('BK-0002', auth()->user());

    Livewire::test('pages::driver.index', ['tab' => 'all'])
        ->set('driverId', 'DR-004')
        ->assertSee('BK-0002');
});

test('a trip whose schedule is not approved yet is shown to its driver but cannot be accepted', function () {
    Livewire::test('pages::driver.index', ['tab' => 'all'])
        ->set('driverId', 'DR-003')
        ->assertSeeHtml(['data-test="awaiting-confirmation-BK-0009"', 'data-test="accept-locked-BK-0009"'])
        ->call('acceptTrip', 'BK-0009')
        ->assertNotFound();
});
