<?php

use App\Contracts\BookingRequestStore;
use App\Contracts\ScheduleSheetStore;
use App\Enums\ScheduleReviewStatus;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->freezeTime();
    $this->actingAs(User::factory()->create());
});

function sheetDate(): string
{
    return app(BookingRequestStore::class)->find('BK-0009')['travel_date'];
}

test('the sheet lists every fleet vehicle and the trips of the chosen day', function () {
    $this->get(route('approver.schedules', ['date' => sheetDate()]))
        ->assertOk()
        ->assertSee(['ระบบจัดรถ & บริหารยานพาหนะ', 'ตารางจัดรถ'])
        ->assertSee(['ขค 5678', 'กข 1234', 'ฮข 4821', 'งจ 9012', 'ทต 3456'])
        ->assertSee(['BK-0009', 'อนุชา แก้วมณี', 'DR-003', '08.00 / 12.00', 'K.นภา ศรีสุข']);
});

test('the sheet opens on today and moves between days', function () {
    Livewire::test('pages::approver.schedules')
        ->assertSet('scheduleDate', now()->toDateString())
        ->call('showNextDay')
        ->assertSet('scheduleDate', now()->addDay()->toDateString())
        ->call('showPreviousDay')
        ->call('showPreviousDay')
        ->assertSet('scheduleDate', now()->subDay()->toDateString())
        ->call('showToday')
        ->assertSet('scheduleDate', now()->toDateString())
        ->set('scheduleDate', 'not-a-date')
        ->assertSet('scheduleDate', now()->toDateString());
});

test('changing the driver on a row dispatches the trip again and returns it to draft', function () {
    Livewire::withQueryParams(['date' => sheetDate()])
        ->test('pages::approver.schedules')
        ->call('changeTrip', 'BK-0009', 'driver', 'ธีระ บุญมา')
        ->assertHasNoErrors();

    $trip = app(BookingRequestStore::class)->find('BK-0009');

    expect($trip['driver'])->toBe('ธีระ บุญมา')
        ->and($trip['schedule_review'])->toBe(ScheduleReviewStatus::Draft);
});

test('a row change that breaks the dispatch rules is refused', function (string $field, string $value) {
    app(BookingRequestStore::class)->assign('BK-0005', auth()->user(), 'Toyota Fortuner · กข 1234', 'ธีระ บุญมา', '07:00', '12:00');

    Livewire::withQueryParams(['date' => sheetDate()])
        ->test('pages::approver.schedules')
        ->call('changeTrip', 'BK-0009', $field, $value)
        ->assertDispatched('toast-show');

    $trip = app(BookingRequestStore::class)->find('BK-0009');

    expect($trip['driver'])->toBe('อนุชา แก้วมณี')
        ->and($trip['vehicle'])->toBe('Toyota Commuter · ฮข 4821');
})->with([
    'driver on leave' => ['driver', 'บุญส่ง ทองดี'],
    'vehicle in maintenance' => ['vehicle', 'Isuzu D-Max · ทต 3456'],
    'driver already on an overlapping trip' => ['driver', 'ธีระ บุญมา'],
]);

test('a booker request placed on a vehicle row opens the dispatch form with that vehicle', function () {
    Livewire::withQueryParams(['date' => sheetDate()])
        ->test('pages::approver.schedules')
        ->call('pickRequestFor', 'Hyundai H-1 · งจ 9012')
        ->call('dispatchRequest', 'BK-0005')
        ->assertSet('selectedId', 'BK-0005')
        ->assertSet('vehicle', 'Hyundai H-1 · งจ 9012')
        ->set('driver', 'ธีระ บุญมา')
        ->call('dispatchBookingRequest')
        ->assertHasNoErrors();

    expect(app(BookingRequestStore::class)->find('BK-0005')['vehicle'])->toBe('Hyundai H-1 · งจ 9012');
});

test('sending for review only sends the chosen day\'s draft trips', function () {
    $store = app(BookingRequestStore::class);
    $store->assign('BK-0005', auth()->user(), 'Hyundai H-1 · งจ 9012', 'ธีระ บุญมา', '10:00', '15:30');
    $store->assign('BK-0004', auth()->user(), 'Toyota Fortuner · กข 1234', 'ประเสริฐ วงศ์ดี', '07:15', '18:00');

    Livewire::withQueryParams(['date' => sheetDate()])
        ->test('pages::approver.schedules')
        ->call('startScheduleSubmission')
        ->call('submitSchedules')
        ->assertHasNoErrors();

    expect($store->find('BK-0005')['schedule_review'])->toBe(ScheduleReviewStatus::PendingReview)
        ->and($store->find('BK-0004')['schedule_review'])->toBe(ScheduleReviewStatus::Draft);
});

test('a vehicle comment and row colour are kept for that day and shown to the approver', function () {
    Livewire::withQueryParams(['date' => sheetDate()])
        ->test('pages::approver.schedules')
        ->call('startComment', 'VH-003')
        ->set('commentText', 'สลับใช้งานกับแชมป์ วันที่ 29/10/2569')
        ->call('saveComment')
        ->assertHasNoErrors()
        ->call('setRowColor', 'VH-003', 'pink')
        ->assertSee('สลับใช้งานกับแชมป์ วันที่ 29/10/2569');

    expect(app(ScheduleSheetStore::class)->forDate(sheetDate()))->toBe([
        'VH-003' => ['comment' => 'สลับใช้งานกับแชมป์ วันที่ 29/10/2569', 'color' => 'pink'],
    ])
        ->and(app(ScheduleSheetStore::class)->forDate(now()->addYear()->toDateString()))->toBe([]);

    $this->get(route('approver', ['tab' => 'schedules']))->assertSee('สลับใช้งานกับแชมป์ วันที่ 29/10/2569');
});

test('only known colours can be set on a row', function () {
    Livewire::test('pages::approver.schedules')
        ->call('setRowColor', 'VH-003', 'purple')
        ->assertStatus(400);
});

test('the requests view lists every request still waiting for a vehicle', function () {
    app(BookingRequestStore::class)->approveRequest('BK-0006', auth()->user());

    Livewire::test('pages::approver.schedules')
        ->set('view', 'requests')
        ->assertSee(['BK-0004', 'BK-0005', 'BK-0006'])
        ->assertDontSee('BK-0009');
});
