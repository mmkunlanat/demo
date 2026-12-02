<?php

use App\Contracts\BookingRequestStore;
use App\Contracts\ScheduleSheetStore;
use App\Enums\BookingStatus;
use App\Enums\ScheduleReviewStatus;
use App\Enums\TripProgress;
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
    approveByDepartmentHead('BK-0005');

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
        'VH-003' => ['comment' => 'สลับใช้งานกับแชมป์ วันที่ 29/10/2569', 'color' => 'pink', 'plate_color' => null, 'time_pink' => false, 'busy' => false],
    ])
        ->and(app(ScheduleSheetStore::class)->forDate(now()->addYear()->toDateString()))->toBe([]);

    $this->get(route('approver', ['tab' => 'schedules']))->assertSee('สลับใช้งานกับแชมป์ วันที่ 29/10/2569');
});

test('only known colours can be set on a row', function () {
    Livewire::test('pages::approver.schedules')
        ->call('setRowColor', 'VH-003', 'purple')
        ->assertStatus(400);
});

test('the waiting tab of the requests view lists the approved requests still waiting for a vehicle, not the pending ones', function () {
    approveByDepartmentHead('BK-0004', 'BK-0006');

    Livewire::test('pages::approver.schedules')
        ->set('view', 'requests')
        ->set('requestTab', 'waiting')
        ->assertSeeHtml(['data-test="booking-group-BK-0004"', 'data-test="booking-group-BK-0006"'])
        ->assertDontSeeHtml(['data-test="booking-group-BK-0005"', 'data-test="booking-group-BK-0009"']);
});

test('the requests view lists every request, most urgent first, with counts per status tab', function () {
    approveByDepartmentHead('BK-0004');

    $component = Livewire::test('pages::approver.schedules')->set('view', 'requests');

    expect(array_column($component->get('listedBookingGroups'), 'status', 'id'))
        ->toMatchArray(['BK-0004' => 'waiting', 'BK-0005' => 'pending', 'BK-0009' => 'dispatched', 'BK-0001' => 'completed', 'BK-0003' => 'rejected']);

    $order = array_column($component->get('listedBookingGroups'), 'id');

    expect(array_search('BK-0004', $order))->toBeLessThan(array_search('BK-0005', $order))
        ->and(array_search('BK-0005', $order))->toBeLessThan(array_search('BK-0009', $order))
        ->and(array_search('BK-0009', $order))->toBeLessThan(array_search('BK-0001', $order))
        ->and(array_search('BK-0001', $order))->toBeLessThan(array_search('BK-0003', $order));

    $component->assertSee(['คำขอทั้งหมด (10)', 'รอจัดรถ (1)', 'ไม่อนุมัติ (1)']);
});

test('the requests view can be filtered by day and searched', function () {
    Livewire::test('pages::approver.schedules')
        ->set('view', 'requests')
        ->call('setRequestDay', 'today')
        ->assertSet('requestDate', now()->toDateString())
        ->assertSeeHtml('data-test="booking-group-BK-0008"')
        ->assertDontSeeHtml('data-test="booking-group-BK-0009"')
        ->call('setRequestDay', 'all')
        ->set('requestSearch', 'ฮข 4821')
        ->assertSeeHtml('data-test="booking-group-BK-0009"')
        ->assertDontSeeHtml('data-test="booking-group-BK-0008"');
});

test('a request split across vehicles is listed once, partly arranged, with a tick on the arranged jobs', function () {
    approveByDepartmentHead('BK-0005');
    app(BookingRequestStore::class)->splitStops('BK-0005', [1]);
    app(BookingRequestStore::class)->assign('BK-0005-2', auth()->user(), 'Hyundai H-1 · งจ 9012', 'ธีระ บุญมา', '13:30', '16:00');

    Livewire::test('pages::approver.schedules')
        ->set('view', 'requests')
        ->assertSeeHtml(['data-test="booking-group-BK-0005"', 'data-test="show-on-sheet-BK-0005-2"', 'data-test="assign-BK-0005"'])
        ->assertDontSeeHtml('data-test="booking-group-BK-0005-2"')
        ->assertSee(['จัดรถแล้วบางส่วน', 'Hyundai H-1 · งจ 9012']);
});

test('from the request side, ticked jobs are put on a clicked vehicle', function () {
    approveByDepartmentHead('BK-0005');

    Livewire::test('pages::approver.schedules')
        ->set('view', 'requests')
        ->call('startAssigningRequest', 'BK-0005')
        ->assertSeeHtml(['data-test="assign-to-vehicle"', 'data-test="assign-vehicle-VH-004"'])
        ->call('assignToVehicle', 'Hyundai H-1 · งจ 9012')
        ->assertSet('selectedId', null)
        ->set('pickedStops', ['BK-0005:0'])
        ->call('assignToVehicle', 'Hyundai H-1 · งจ 9012')
        ->assertSet('selectedId', 'BK-0005-2')
        ->assertSet('vehicle', 'Hyundai H-1 · งจ 9012')
        ->set('driver', 'ธีระ บุญมา')
        ->call('dispatchBookingRequest')
        ->assertHasNoErrors();

    expect(app(BookingRequestStore::class)->find('BK-0005-2')['vehicle'])->toBe('Hyundai H-1 · งจ 9012');
});

test('the vehicle choice marks vehicles busy at an overlapping time', function () {
    approveByDepartmentHead('BK-0005');

    $states = collect(Livewire::test('pages::approver.schedules')
        ->call('startAssigningRequest', 'BK-0005')
        ->get('assignableVehicleStates'))->mapWithKeys(fn (array $state): array => [$state['vehicle']['id'] => $state['state']]);

    expect($states['VH-005'])->toBe('unavailable')
        ->and($states['VH-004'])->toBe('free');
});

test('a dispatched part can be viewed on the schedule, moved or taken off its vehicle from the request list', function () {
    $store = app(BookingRequestStore::class);

    Livewire::test('pages::approver.schedules')
        ->set('view', 'requests')
        ->call('showTripOnSheet', 'BK-0008')
        ->assertSet('view', 'sheet')
        ->assertSet('scheduleDate', $store->find('BK-0008')['travel_date'])
        ->assertSeeHtml('data-highlighted="BK-0008"');

    Livewire::test('pages::approver.schedules')
        ->call('startMovingTrip', 'BK-0008')
        ->call('assignToVehicle', 'Hyundai H-1 · งจ 9012')
        ->assertSet('selectedId', 'BK-0008')
        ->assertSet('vehicle', 'Hyundai H-1 · งจ 9012');

    Livewire::test('pages::approver.schedules')
        ->set('view', 'requests')
        ->call('unassignTrip', 'BK-0008');

    expect($store->find('BK-0008')['vehicle'])->toBeNull();
});

test('the official form of a request can be opened from the list', function () {
    Livewire::test('pages::approver.schedules')
        ->set('view', 'requests')
        ->call('showRequestForm', 'BK-0009')
        ->assertSeeHtml('data-test="request-form"')
        ->assertSee(['ใบขออนุมัติการใช้รถ', 'โรงแรมเซ็นทารา แกรนด์ (ลาดพร้าว)']);
});

/*
| BK-0005 (sample) has two mission rows: ศูนย์ประชุมสิริกิติ์ 10:00 and บจก. ไทยเอ็กซ์โป (บางนา) 13:30.
*/

test('the booker request picker lists each waiting request with its jobs as options', function () {
    approveByDepartmentHead('BK-0005');
    $travelDate = app(BookingRequestStore::class)->find('BK-0005')['travel_date'];

    Livewire::withQueryParams(['date' => $travelDate])
        ->test('pages::approver.schedules')
        ->call('pickRequestFor', 'Honda City · ขค 5678')
        ->assertSet('pickTab', 'day')
        ->assertSee(['เลือกงานคำขอของ Booker เพื่อจัดใส่รถคันนี้', 'รถลำดับที่ 1 (ขค 5678', 'รอจัดสรรทั้งหมด (1)', 'คำขอตรงกับวันที่นี้ (1)'])
        ->assertSee(['BK-0005', 'สมหญิง รักงาน', 'อนุมัติแล้ว (รอจัดสรรรถ/ยืนยัน)', 'ตัวเลือกลำดับงานที่ยังไม่ได้จัด (2 งาน):'])
        ->assertSee(['ลำดับที่ 1', 'ศูนย์ประชุมสิริกิติ์', 'ลำดับที่ 2', 'บจก. ไทยเอ็กซ์โป (บางนา)'])
        ->assertDontSeeHtml('data-test="pick-request-BK-0006"')
        ->call('pickAllStops', 'BK-0005')
        ->assertSet('pickedStops', ['BK-0005:0', 'BK-0005:1'])
        ->assertSee('ดึงลำดับงานที่เลือก ใส่ในรถคันที่ 1')
        ->call('clearPickedStops', 'BK-0005')
        ->assertSet('pickedStops', []);
});

test('pulling some jobs of a request splits them off onto the chosen vehicle', function () {
    approveByDepartmentHead('BK-0005');
    $store = app(BookingRequestStore::class);

    Livewire::withQueryParams(['date' => $store->find('BK-0005')['travel_date']])
        ->test('pages::approver.schedules')
        ->call('pickRequestFor', 'Hyundai H-1 · งจ 9012')
        ->set('pickedStops', ['BK-0005:1'])
        ->call('pullPickedStops')
        ->assertSet('selectedId', 'BK-0005-2')
        ->assertSet('vehicle', 'Hyundai H-1 · งจ 9012')
        ->assertSet('departureTime', '13:30')
        ->set('driver', 'ธีระ บุญมา')
        ->call('dispatchBookingRequest')
        ->assertHasNoErrors();

    $part = $store->find('BK-0005-2');
    $rest = $store->find('BK-0005');

    expect($part)
        ->parent_id->toBe('BK-0005')
        ->requester_name->toBe('สมหญิง รักงาน')
        ->approver_name->toBe('หัวหน้าฝ่าย ทดสอบ')
        ->vehicle->toBe('Hyundai H-1 · งจ 9012')
        ->destination->toBe('บจก. ไทยเอ็กซ์โป (บางนา)')
        ->and(array_column($part['stops'], 'place'))->toBe(['บจก. ไทยเอ็กซ์โป (บางนา)'])
        ->and(array_column($rest['stops'], 'place'))->toBe(['ศูนย์ประชุมสิริกิติ์'])
        ->and($rest['vehicle'])->toBeNull();

    Livewire::test('pages::approver.schedules')
        ->call('pickRequestFor', 'Honda City · ขค 5678')
        ->set('pickTab', 'waiting')
        ->assertSee(['BK-0005', 'ตัวเลือกลำดับงานที่ยังไม่ได้จัด (1 งาน):'])
        ->assertDontSeeHtml('data-test="pick-request-BK-0005-2"');
});

test('pulling every job of a request puts the whole request on the vehicle without splitting it', function () {
    approveByDepartmentHead('BK-0005');

    Livewire::test('pages::approver.schedules')
        ->call('pickRequestFor', 'Hyundai H-1 · งจ 9012')
        ->call('pickAllStops', 'BK-0005')
        ->call('pullPickedStops')
        ->assertSet('selectedId', 'BK-0005');

    expect(app(BookingRequestStore::class)->find('BK-0005-2'))->toBeNull();
});

test('jobs are pulled from one request at a time', function () {
    approveByDepartmentHead('BK-0005', 'BK-0004');

    Livewire::test('pages::approver.schedules')
        ->call('pickRequestFor', 'Hyundai H-1 · งจ 9012')
        ->set('pickedStops', ['BK-0005:0', 'BK-0004:0'])
        ->assertSet('pickedStops', ['BK-0004:0']);
});

test('jobs of a request the department head has not approved cannot be pulled', function () {
    Livewire::test('pages::approver.schedules')
        ->call('pickRequestFor', 'Hyundai H-1 · งจ 9012')
        ->assertDontSeeHtml('data-test="pick-request-BK-0005"')
        ->set('pickedStops', ['BK-0005:0'])
        ->call('pullPickedStops')
        ->assertNotFound();

    expect(app(BookingRequestStore::class)->find('BK-0005')['vehicle'])->toBeNull();
});

test('the top of the sheet shows the vehicles that finished every job of the day, ready for more work', function () {
    $store = app(BookingRequestStore::class);

    Livewire::test('pages::approver.schedules')
        ->assertSee('ยังไม่มีรถที่วิ่งงานเสร็จครบทุกงานในวันนี้')
        ->assertDontSeeHtml('data-test="finished-vehicle-VH-002"');

    $this->travelTo(now()->setTimeFromTimeString('11:45'));
    $store->advanceTrip('BK-0008', TripProgress::Delivered, null, 'สมชาย ใจดี');

    Livewire::test('pages::approver.schedules')
        ->assertSeeHtml('data-test="finished-vehicle-VH-002"')
        ->assertSee(['สถานะงานจากพนักงานขับรถ (Real-time)', 'เสร็จสิ้น 1 คัน', 'งานที่เสร็จสิ้นแล้ว — รถพร้อมรับงานต่อ:'])
        ->assertSee(['กข 1234 (', 'สมชาย ใจดี · เสร็จ 1/1 งาน', 'ว่างแล้ว', 'เสร็จสิ้น 11:45 น.'])
        ->call('pickRequestFor', 'Toyota Fortuner · กข 1234')
        ->assertSet('targetVehicle', 'Toyota Fortuner · กข 1234');
});

test('the driver status panel refreshes itself and opens the picker for a finished vehicle', function () {
    app(BookingRequestStore::class)->advanceTrip('BK-0008', TripProgress::Delivered, null, 'สมชาย ใจดี');

    Livewire::test('admin.vehicle-status-panel', ['date' => now()->toDateString()])
        ->assertSeeHtml('wire:poll.15s.visible')
        ->assertSeeHtml("\$parent.pickRequestFor('Toyota Fortuner · กข 1234')");
});

test('each row shows its job lines, the driver code picker and the driver\'s progress', function () {
    Livewire::test('pages::approver.schedules')
        ->assertSeeHtml('data-test="job-lines-BK-0008"')
        ->assertSeeHtml('data-test="driver-code-BK-0008"')
        ->assertSee(['บจก. สยามพาณิชย์ (สีลม)', 'รอคนขับยืนยัน', 'งาน Booker'])
        ->call('toggleMissions', 'BK-0008')
        ->assertDontSeeHtml('data-test="job-lines-BK-0008"')
        ->assertSee('แสดงงาน');
});

test('the admin team can add a job line to a trip the driver has not accepted yet, which sends the schedule back to draft', function () {
    $store = app(BookingRequestStore::class);

    Livewire::test('pages::approver.schedules')
        ->call('startAddingStop', 'BK-0008')
        ->set('newStop.place', 'ไปรษณีย์บางรัก')
        ->set('newStop.detail', 'ส่งเอกสาร')
        ->set('newStop.time', '15:00')
        ->set('newStop.passengers', 2)
        ->call('saveNewStop')
        ->assertHasNoErrors()
        ->assertSet('addingStopTo', 'BK-0008')
        ->assertSet('newStop.place', '')
        ->call('saveNewStop')
        ->assertHasErrors(['newStop.place' => 'required', 'newStop.detail' => 'required']);

    $trip = $store->find('BK-0008');

    expect(array_column($trip['stops'], 'place'))->toBe(['บจก. สยามพาณิชย์ (สีลม)', 'ไปรษณีย์บางรัก'])
        ->and($trip['stops'][1]['added_by'])->toBe(auth()->user()->name)
        ->and($trip['departure_time'])->toBe('13:00')
        ->and($trip['schedule_review'])->toBe(ScheduleReviewStatus::Draft);
});

test('removing a job line deletes an added job and sends a booker job back to the requests waiting for a vehicle', function () {
    $store = app(BookingRequestStore::class);
    $store->addStop('BK-0008', ['place' => 'ไปรษณีย์บางรัก', 'detail' => 'ส่งเอกสาร', 'time' => null, 'passengers' => 1], auth()->user());

    Livewire::test('pages::approver.schedules')
        ->call('removeTripStop', 'BK-0008', 1)
        ->assertHasNoErrors();

    expect(array_column($store->find('BK-0008')['stops'], 'place'))->toBe(['บจก. สยามพาณิชย์ (สีลม)'])
        ->and($store->find('BK-0008-2'))->toBeNull();

    $store->addStop('BK-0008', ['place' => 'ไปรษณีย์บางรัก', 'detail' => 'ส่งเอกสาร', 'time' => null, 'passengers' => 1], auth()->user());

    Livewire::test('pages::approver.schedules')
        ->call('removeTripStop', 'BK-0008', 0);

    $returned = $store->find('BK-0008-2');

    expect($returned)
        ->destination->toBe('บจก. สยามพาณิชย์ (สีลม)')
        ->vehicle->toBeNull()
        ->parent_id->toBe('BK-0008')
        ->and(array_column($store->find('BK-0008')['stops'], 'place'))->toBe(['ไปรษณีย์บางรัก']);
});

test('the only job of a trip has a remove button too, and the removed job can be added to a vehicle again', function () {
    $store = app(BookingRequestStore::class);

    Livewire::test('pages::approver.schedules')
        ->assertSeeHtml('data-test="remove-stop-BK-0008-0"')
        ->call('removeTripStop', 'BK-0008', 0)
        ->assertHasNoErrors()
        ->assertDontSeeHtml('data-test="job-lines-BK-0008"');

    expect($store->find('BK-0008'))
        ->vehicle->toBeNull()
        ->status->toBe(BookingStatus::Approved);

    Livewire::test('pages::approver.schedules')
        ->call('pickRequestFor', 'Honda City · ขค 5678')
        ->assertSeeHtml('data-test="pick-request-BK-0008"')
        ->call('pickAllStops', 'BK-0008')
        ->call('pullPickedStops')
        ->assertSet('selectedId', 'BK-0008')
        ->set('driver', 'ธีระ บุญมา')
        ->call('dispatchBookingRequest')
        ->assertHasNoErrors();

    expect($store->find('BK-0008')['vehicle'])->toBe('Honda City · ขค 5678');
});

test('a trip can be taken off its vehicle until the driver accepts it', function () {
    $store = app(BookingRequestStore::class);

    Livewire::test('pages::approver.schedules')
        ->call('unassignTrip', 'BK-0008')
        ->assertHasNoErrors();

    expect($store->find('BK-0008'))
        ->vehicle->toBeNull()
        ->driver->toBeNull()
        ->schedule_review->toBeNull();

    Livewire::withQueryParams(['date' => $store->find('BK-0002')['travel_date']])
        ->test('pages::approver.schedules')
        ->assertDontSeeHtml('data-test="unassign-BK-0002"')
        ->call('unassignTrip', 'BK-0002')
        ->assertForbidden();
});

test('a vehicle with a job still open that day is not listed as finished', function () {
    Livewire::withQueryParams(['date' => sheetDate()])
        ->test('pages::approver.schedules')
        ->assertDontSeeHtml('data-test="finished-vehicle-VH-003"');
});

test('every day returned by the approver is flagged on top, with a shortcut to fix it', function () {
    $returnedDate = app(BookingRequestStore::class)->find('BK-0010')['travel_date'];

    Livewire::test('pages::approver.schedules')
        ->set('view', 'requests')
        ->assertSeeHtml('data-test="returned-days"')
        ->assertSee(['ผู้อนุมัติส่งตารางจัดรถกลับมาแก้ไข 1 วัน', 'รถ Hyundai H-1 มีนัดเข้าศูนย์บริการวันนั้น'])
        ->call('openReturnedDay', $returnedDate)
        ->assertSet('scheduleDate', $returnedDate)
        ->assertSet('view', 'sheet')
        ->assertSee(['ผู้อนุมัติส่งกลับแก้ไข (มีรายการต้องปรับปรุง)', 'แก้ไขแล้ว ส่งให้ผู้อนุมัติตรวจใหม่']);
});

test('the requests tab badge counts the requests still waiting for approval or a vehicle', function () {
    approveByDepartmentHead('BK-0005');

    Livewire::test('pages::approver.schedules')
        ->assertSeeHtml('data-test="requests-needing-action"')
        ->assertSet('requestsNeedingAction', 3);
});

test('a blank row can be added, given a vehicle, filled with a booker job, and is then used up', function () {
    approveByDepartmentHead('BK-0005');
    $travelDate = app(BookingRequestStore::class)->find('BK-0005')['travel_date'];

    $component = Livewire::withQueryParams(['date' => $travelDate])
        ->test('pages::approver.schedules')
        ->call('addRow')
        ->call('addRow');

    [$first, $second] = array_column($component->get('extraRows'), 'id');

    $component->call('removeExtraRow', $second)
        ->assertDontSeeHtml('data-test="extra-row-'.$second.'"')
        ->assertSeeHtml('data-test="extra-row-'.$first.'"')
        ->call('pickRequestForExtraRow', $first)
        ->assertForbidden();

    $component = Livewire::withQueryParams(['date' => $travelDate])
        ->test('pages::approver.schedules')
        ->call('setExtraRowVehicle', $first, 'Hyundai H-1 · งจ 9012')
        ->call('pickRequestForExtraRow', $first)
        ->assertSet('targetVehicle', 'Hyundai H-1 · งจ 9012')
        ->assertSet('targetExtraRow', $first)
        ->call('pickAllStops', 'BK-0005')
        ->call('pullPickedStops')
        ->set('driver', 'ธีระ บุญมา')
        ->call('dispatchBookingRequest')
        ->assertHasNoErrors();

    expect(app(BookingRequestStore::class)->find('BK-0005')['vehicle'])->toBe('Hyundai H-1 · งจ 9012')
        ->and(app(ScheduleSheetStore::class)->extraRows($travelDate))->toBe([]);
});

test('the drivers\' status panel shows only once the day is approved, with finished and running vehicles', function () {
    Livewire::withQueryParams(['date' => sheetDate()])
        ->test('pages::approver.schedules')
        ->assertDontSeeHtml('data-test="finished-vehicles"');

    app(BookingRequestStore::class)->advanceTrip('BK-0008', TripProgress::Accepted, null, 'สมชาย ใจดี');
    app(BookingRequestStore::class)->advanceTrip('BK-0008', TripProgress::EnRoute, null, 'สมชาย ใจดี');

    Livewire::test('admin.vehicle-status-panel', ['date' => now()->toDateString()])
        ->assertSeeHtml('data-test="running-vehicle-VH-002"')
        ->assertSee(['กำลังวิ่ง 1 คัน', 'เสร็จสิ้น 0 คัน', 'สมชาย ใจดี · เสร็จ 0/1 งาน']);
});

test('the save button confirms the schedule is kept as a draft', function () {
    Livewire::test('pages::approver.schedules')
        ->call('saveSchedule')
        ->assertDispatched('toast-show');
});

test('the plate cell cycles yellow, green and white, and the time cell can be highlighted pink', function () {
    $component = Livewire::test('pages::approver.schedules')
        ->call('cyclePlateColor', 'VH-002');

    expect(app(ScheduleSheetStore::class)->forDate(now()->toDateString())['VH-002']['plate_color'])->toBe('yellow');

    $component->call('cyclePlateColor', 'VH-002')->call('cyclePlateColor', 'VH-002');
    expect(app(ScheduleSheetStore::class)->forDate(now()->toDateString())['VH-002']['plate_color'])->toBe('white');

    $component->call('cyclePlateColor', 'VH-002');
    expect(app(ScheduleSheetStore::class)->forDate(now()->toDateString())['VH-002']['plate_color'])->toBe('yellow');

    $component->call('toggleTimeHighlight', 'VH-002')
        ->assertSeeHtml('time-bg-pink');

    expect(app(ScheduleSheetStore::class)->forDate(now()->toDateString())['VH-002']['time_pink'])->toBeTrue();

    $component->call('toggleTimeHighlight', 'VH-002')
        ->assertDontSeeHtml('time-bg-pink');
});

test('a vehicle marked busy is shown as busy and cannot be picked from the request side', function () {
    approveByDepartmentHead('BK-0005');
    $travelDate = app(BookingRequestStore::class)->find('BK-0005')['travel_date'];

    Livewire::withQueryParams(['date' => $travelDate])
        ->test('pages::approver.schedules')
        ->assertSet('vehicleDayStates', fn (array $states): bool => $states['Hyundai H-1 · งจ 9012'] === 'free')
        ->call('toggleVehicleBusy', 'VH-004')
        ->assertSet('vehicleDayStates', fn (array $states): bool => $states['Hyundai H-1 · งจ 9012'] === 'busy')
        ->assertSeeHtml('data-test="marked-busy-VH-004"');

    $states = collect(Livewire::test('pages::approver.schedules')
        ->call('startAssigningRequest', 'BK-0005')
        ->get('assignableVehicleStates'))->mapWithKeys(fn (array $state): array => [$state['vehicle']['id'] => $state['state']]);

    expect($states['VH-004'])->toBe('busy');
});

test('the plate dropdown shows each vehicle\'s state for the day', function () {
    Livewire::test('pages::approver.schedules')
        ->assertSee(['กข 1234 (', '— ไม่ว่าง', '— ว่าง']);
});

test('a comment can be edited right in its row, and emptying it removes it', function () {
    Livewire::test('pages::approver.schedules')
        ->call('saveCommentInline', 'VH-002', '  ซ่อมบำรุงช่วงบ่าย  ')
        ->assertSeeHtml('data-test="comment-row-VH-002"');

    expect(app(ScheduleSheetStore::class)->forDate(now()->toDateString())['VH-002']['comment'])->toBe('ซ่อมบำรุงช่วงบ่าย');

    Livewire::test('pages::approver.schedules')
        ->call('saveCommentInline', 'VH-002', '')
        ->assertDontSeeHtml('data-test="comment-row-VH-002"');
});
