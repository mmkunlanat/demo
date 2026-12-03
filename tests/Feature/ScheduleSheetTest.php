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
]);

test('a booker request placed on a vehicle row goes straight onto that vehicle, with no dispatch window', function () {
    approveByDepartmentHead('BK-0005');

    Livewire::withQueryParams(['date' => sheetDate()])
        ->test('pages::approver.schedules')
        ->call('pickRequestFor', 'Hyundai H-1 · งจ 9012')
        ->call('dispatchRequest', 'BK-0005')
        ->assertHasNoErrors()
        ->assertDontSeeHtml('จัดรถให้คำขอ BK-0005')
        ->call('editSheetCell', 'trip:BK-0005', 'driver', 'ธีระ บุญมา');

    expect(app(BookingRequestStore::class)->find('BK-0005'))
        ->vehicle->toBe('Hyundai H-1 · งจ 9012')
        ->driver->toBe('ธีระ บุญมา');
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
        'VH-003' => ['comment' => 'สลับใช้งานกับแชมป์ วันที่ 29/10/2569', 'color' => 'pink', 'plate_color' => null, 'time_pink' => false, 'vehicle_status' => null, 'hidden' => false],
    ])
        ->and(app(ScheduleSheetStore::class)->forDate(now()->addYear()->toDateString()))->toBe([]);

    $this->get(route('approver', ['tab' => 'schedules']))->assertSee('สลับใช้งานกับแชมป์ วันที่ 29/10/2569');
});

test('only known colours can be set on a row', function () {
    Livewire::test('pages::approver.schedules')
        ->call('setRowColor', 'VH-003', 'purple')
        ->assertStatus(400);
});

test('the waiting tab lists every request still to be arranged, but only approved ones can be put on the schedule', function () {
    approveByDepartmentHead('BK-0004', 'BK-0006');

    Livewire::test('pages::approver.schedules')
        ->set('view', 'requests')
        ->set('requestTab', 'waiting')
        ->assertSeeHtml(['data-test="booking-group-BK-0004"', 'data-test="booking-group-BK-0006"', 'data-test="booking-group-BK-0005"'])
        ->assertSeeHtml(['data-test="assign-BK-0004"', 'data-test="assign-BK-0006"'])
        ->assertDontSeeHtml(['data-test="assign-BK-0005"', 'data-test="booking-group-BK-0009"']);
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

    $component->assertSee(['คำขอทั้งหมด (10)', 'รอจัดรถ (3)', 'ไม่อนุมัติ (1)']);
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
        ->assertSet('pickedStops', ['BK-0005:0', 'BK-0005:1'])
        ->assertSet('assignDate', app(BookingRequestStore::class)->find('BK-0005')['travel_date'])
        ->assertSeeHtml(['data-test="assign-to-vehicle"', 'data-test="assign-vehicle-VH-004"'])
        ->set('pickedStops', [])
        ->call('assignToVehicle', 'Hyundai H-1 · งจ 9012')
        ->assertSet('selectedId', null)
        ->set('pickedStops', ['BK-0005:0'])
        ->call('assignToVehicle', 'Hyundai H-1 · งจ 9012')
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
        ->call('assignToVehicle', 'Hyundai H-1 · งจ 9012');

    expect($store->find('BK-0008'))
        ->vehicle->toBe('Hyundai H-1 · งจ 9012')
        ->driver->toBe('สมชาย ใจดี');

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
        ->assertHasNoErrors();

    $part = $store->find('BK-0005-2');
    $rest = $store->find('BK-0005');

    expect($part)
        ->parent_id->toBe('BK-0005')
        ->requester_name->toBe('สมหญิง รักงาน')
        ->approver_name->toBe('หัวหน้าฝ่าย ทดสอบ')
        ->vehicle->toBe('Hyundai H-1 · งจ 9012')
        ->departure_time->toBe('13:30')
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

test('jobs of several requests stay ticked together and are put on the vehicle at once', function () {
    approveByDepartmentHead('BK-0005', 'BK-0004');
    $store = app(BookingRequestStore::class);

    Livewire::test('pages::approver.schedules')
        ->call('pickRequestFor', 'Hyundai H-1 · งจ 9012')
        ->set('pickedStops', ['BK-0005:0'])
        ->set('pickedStops', ['BK-0005:0', 'BK-0004:0'])
        ->assertSet('pickedStops', ['BK-0005:0', 'BK-0004:0'])
        ->call('pickAllStops', 'BK-0005')
        ->assertSet('pickedStops', ['BK-0005:0', 'BK-0004:0', 'BK-0005:1'])
        ->assertSeeHtml('data-test="picked-count">3<')
        ->call('pullPickedStops')
        ->assertHasNoErrors()
        ->assertSet('pickedStops', []);

    expect($store->find('BK-0005')['vehicle'])->toBe('Hyundai H-1 · งจ 9012')
        ->and($store->find('BK-0004')['vehicle'])->toBe('Hyundai H-1 · งจ 9012')
        ->and($store->find('BK-0005-2'))->toBeNull();
});

test('picking every job of one request keeps the jobs already ticked in another', function () {
    approveByDepartmentHead('BK-0005', 'BK-0004');

    Livewire::test('pages::approver.schedules')
        ->call('pickRequestFor', 'Hyundai H-1 · งจ 9012')
        ->set('pickedStops', ['BK-0004:0'])
        ->call('pickAllStops', 'BK-0005')
        ->assertSet('pickedStops', ['BK-0004:0', 'BK-0005:0', 'BK-0005:1'])
        ->call('clearPickedStops', 'BK-0005')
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
        ->assertSee('➕ รายละเอียด');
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

test('a blank row can be added, given a vehicle, filled with booker jobs that stay in it', function () {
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
        ->assertHasNoErrors()
        ->assertSeeHtml(['data-test="job-lines-BK-0005"', 'data-test="booker-request-'.$first.'-BK-0005"'])
        ->assertSet('sheetRows', fn (array $rows): bool => collect($rows)->firstWhere('extra', $first)['trip']['id'] === 'BK-0005'
            && collect($rows)->firstWhere('vehicle.id', 'VH-004')['trip'] === null);

    expect(app(BookingRequestStore::class)->find('BK-0005')['vehicle'])->toBe('Hyundai H-1 · งจ 9012')
        ->and(app(ScheduleSheetStore::class)->extraRows($travelDate)[0]['trips'])->toBe(['BK-0005']);

    $component->call('unassignRow', 'BK-0005')
        ->assertSeeHtml('data-test="extra-row-'.$first.'"');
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

test('the plate, code and driver boxes can be typed in and list the real vehicles and drivers', function () {
    Livewire::test('pages::approver.schedules')
        ->call('toggleVehicleBusy', 'VH-001')
        ->assertSeeHtml(['data-test="plate-picker-BK-0008"', 'data-test="driver-code-BK-0008"', 'data-test="driver-picker-BK-0008"', 'role="combobox"'])
        ->assertSee(['พิมพ์หรือเลือกทะเบียนรถ', 'กข 1234 (', '✓ คันนี้', 'กำลังใช้งาน', 'ว่าง', 'รหัส DR-001']);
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

test('every row has a bin: it takes a job off, is locked once the driver has the job, or removes an empty row', function () {
    $store = app(BookingRequestStore::class);
    $store->advanceTrip('BK-0008', TripProgress::Delivered, null, 'สมชาย ใจดี');

    Livewire::test('pages::approver.schedules')
        ->assertSeeHtml('data-test="unassign-locked-BK-0008"')
        ->assertSeeHtml('data-test="hide-row-VH-001"')
        ->call('hideVehicleRow', 'VH-001')
        ->assertDontSeeHtml('data-test="hide-row-VH-001"')
        ->assertSeeHtml('data-test="hidden-vehicles"')
        ->call('hideVehicleRow', 'VH-002')
        ->assertForbidden();

    Livewire::test('pages::approver.schedules')
        ->call('showHiddenVehicleRows')
        ->assertSeeHtml('data-test="hide-row-VH-001"')
        ->assertDontSeeHtml('data-test="hidden-vehicles"');
});

test('a vehicle can be marked free over its trips, and a comment about repairs makes it busy', function () {
    $component = Livewire::test('pages::approver.schedules')
        ->assertSet('vehicleDayStates', fn (array $states): bool => $states['Toyota Fortuner · กข 1234'] === 'busy')
        ->call('toggleVehicleBusy', 'VH-002')
        ->assertSet('vehicleDayStates', fn (array $states): bool => $states['Toyota Fortuner · กข 1234'] === 'free');

    expect(app(ScheduleSheetStore::class)->forDate(now()->toDateString())['VH-002']['vehicle_status'])->toBe('available');

    $component->call('saveCommentInline', 'VH-001', 'รถเข้าศูนย์ซ่อม')
        ->assertSet('vehicleDayStates', fn (array $states): bool => $states['Honda City · ขค 5678'] === 'busy');
});

test('the returned banner marks the day already open, and the send button and day banner say who did what', function () {
    $returnedDate = app(BookingRequestStore::class)->find('BK-0010')['travel_date'];

    Livewire::withQueryParams(['date' => $returnedDate])
        ->test('pages::approver.schedules')
        ->assertSeeHtml('data-test="returned-current-'.$returnedDate.'"')
        ->assertDontSeeHtml('data-test="open-returned-'.$returnedDate.'"')
        ->assertSeeHtml('data-test="returned-items"')
        ->assertSee(['รายการที่ผู้อนุมัติระบุให้แก้ไข', 'ผู้ส่งกลับ: ศิริพร หัวหน้าแอดมิน', 'แก้ไขแล้ว ส่งให้ผู้อนุมัติตรวจใหม่']);

    Livewire::withQueryParams(['date' => sheetDate()])
        ->test('pages::approver.schedules')
        ->assertSet('sendForReviewLabel', 'ส่งตรวจอีกครั้ง')
        ->assertSee('ผู้ส่งตรวจ: อรทัย จัดรถ');
});

test('"+ Comment" starts the usual swap note for yesterday, and departments are shown as codes', function () {
    $yesterday = now()->subDay();

    Livewire::test('pages::approver.schedules')
        ->call('addDefaultComment', 'VH-001')
        ->assertSee('สลับใช้งานกับแชมปิ้ง วันที่ '.$yesterday->format('d/m/').($yesterday->year + 543))
        ->assertSee('SALE');
});

test('a job line can be typed straight in, Enter adds the next line, and an emptied line is removed', function () {
    $store = app(BookingRequestStore::class);

    $component = Livewire::test('pages::approver.schedules')
        ->assertSeeHtml('data-test="job-text-BK-0008-0"')
        ->call('updateTripStopText', 'BK-0008', 0, 'บจก. สยามพาณิชย์ (สีลม) (นำเสนอสินค้าให้ลูกค้า ติดต่อ K.สมศรี 13:30 น. / 4 คน)');

    expect($store->find('BK-0008')['stops'][0])
        ->toMatchArray(['place' => 'บจก. สยามพาณิชย์ (สีลม)', 'detail' => 'นำเสนอสินค้าให้ลูกค้า ติดต่อ K.สมศรี', 'time' => '13:30', 'passengers' => 4]);

    $component->call('insertTripStopAfter', 'BK-0008', 0)
        ->assertSet('focusStop', 'BK-0008:1')
        ->call('updateTripStopText', 'BK-0008', 1, 'ไปรษณีย์บางรัก')
        ->assertSee('ไปรษณีย์บางรัก');

    expect(array_column($store->find('BK-0008')['stops'], 'place'))->toBe(['บจก. สยามพาณิชย์ (สีลม)', 'ไปรษณีย์บางรัก']);

    $component->call('updateTripStopText', 'BK-0008', 1, '   ');

    expect(array_column($store->find('BK-0008')['stops'], 'place'))->toBe(['บจก. สยามพาณิชย์ (สีลม)']);
});

test('"✕ Hide" on the job box of a trip the driver has not accepted sends it back to the waiting requests', function () {
    Livewire::test('pages::approver.schedules')
        ->call('clearItinerary', 'BK-0008');

    expect(app(BookingRequestStore::class)->find('BK-0008')['vehicle'])->toBeNull();
});

test('from the request side, a job can be put on another day, with the booker\'s driver suggested, then shown flashing on that day\'s sheet', function () {
    approveByDepartmentHead('BK-0005');
    $store = app(BookingRequestStore::class);
    $store->update('BK-0005', [...$store->find('BK-0005'), 'travel_date' => $store->find('BK-0005')['travel_date']]);
    $newDate = now()->addDays(6)->toDateString();

    Livewire::test('pages::approver.schedules')
        ->set('view', 'requests')
        ->call('startAssigningRequest', 'BK-0005')
        ->set('assignDate', $newDate)
        ->assertSee('วันเดินทางจะเปลี่ยนเป็น')
        ->call('assignToVehicle', 'Hyundai H-1 · งจ 9012')
        ->assertHasNoErrors()
        ->assertSet('view', 'sheet')
        ->assertSet('scheduleDate', $newDate)
        ->assertSeeHtml('data-highlighted="BK-0005"');

    expect($store->find('BK-0005'))
        ->travel_date->toBe($newDate)
        ->vehicle->toBe('Hyundai H-1 · งจ 9012');
});

test('a job placed on a vehicle gets the driver the booker asked for, or none to fill in when nobody fits', function () {
    approveByDepartmentHead('BK-0004');
    $store = app(BookingRequestStore::class);
    $created = $store->create([
        'travel_date' => now()->addDays(8)->toDateString(), 'departure_time' => '09:00', 'return_time' => '12:00', 'origin' => 'สำนักงานใหญ่',
        'destination' => 'สาขาบางนา', 'passengers' => 2, 'purpose' => 'ประชุม', 'notes' => null, 'preferred_driver' => 'ธีระ บุญมา',
    ], User::factory()->create());
    approveByDepartmentHead($created['id']);

    Livewire::test('pages::approver.schedules')
        ->call('pickRequestFor', 'Hyundai H-1 · งจ 9012')
        ->call('pickAllStops', $created['id'])
        ->call('pullPickedStops')
        ->assertHasNoErrors();

    expect($store->find($created['id']))
        ->vehicle->toBe('Hyundai H-1 · งจ 9012')
        ->driver->toBe('ธีระ บุญมา');

    $date = $store->find('BK-0005')['travel_date'];
    approveByDepartmentHead('BK-0005');

    Livewire::withQueryParams(['date' => $date])
        ->test('pages::approver.schedules')
        ->call('pickRequestFor', 'Hyundai H-1 · งจ 9012')
        ->call('pickAllStops', 'BK-0005')
        ->call('pullPickedStops')
        ->assertSeeHtml('data-test="driver-picker-BK-0005"');

    Livewire::withQueryParams(['date' => $date])
        ->test('pages::approver.schedules')
        ->call('startScheduleSubmission', 'BK-0005')
        ->assertSet('selectedId', null);

    expect($store->find('BK-0005'))
        ->vehicle->toBe('Hyundai H-1 · งจ 9012')
        ->driver->toBe('');
});

test('the request search can be cleared, and an empty result offers to clear every filter', function () {
    Livewire::test('pages::approver.schedules')
        ->set('view', 'requests')
        ->set('requestTab', 'completed')
        ->set('requestSearch', 'ไม่มีอยู่จริง')
        ->assertSeeHtml(['data-test="requests-empty"', 'data-test="clear-request-filters"', 'data-test="clear-request-search"'])
        ->call('clearRequestFilters')
        ->assertSet('requestTab', 'all')
        ->assertSet('requestSearch', '')
        ->assertDontSeeHtml('data-test="requests-empty"');
});

test('every row of the sheet can be typed in, with a list for the plate, the driver code and the driver', function () {
    Livewire::test('pages::approver.schedules')
        ->assertSeeHtml(['data-test="plate-picker-BK-0008"', 'data-test="time-cell-BK-0008"', 'data-test="department-cell-BK-0008"', 'data-test="booker-cell-BK-0008"'])
        ->assertSeeHtml(['data-test="plate-picker-VH-001"', 'data-test="driver-code-VH-001"', 'data-test="driver-picker-VH-001"', 'data-test="time-cell-VH-001"']);

    Livewire::withQueryParams(['date' => app(BookingRequestStore::class)->find('BK-0001')['travel_date']])
        ->test('pages::approver.schedules')
        ->assertSeeHtml(['data-test="plate-picker-BK-0001"', 'data-test="driver-picker-BK-0001"', 'data-test="time-cell-BK-0001"']);
});

test('a driver typed on a trip row is saved as typed, and a code on file picks that driver', function () {
    $store = app(BookingRequestStore::class);

    Livewire::test('pages::approver.schedules')
        ->call('editSheetCell', 'trip:BK-0008', 'driver', 'สมปอง (คนขับภายนอก)');

    expect($store->find('BK-0008'))
        ->driver->toBe('สมปอง (คนขับภายนอก)')
        ->schedule_review->toBe(ScheduleReviewStatus::Draft);

    Livewire::test('pages::approver.schedules')
        ->assertSeeHtml('data-display="#N/A"')
        ->call('editSheetCell', 'trip:BK-0008', 'code', 'dr-004');

    expect($store->find('BK-0008')['driver'])->toBe('ธีระ บุญมา');
});

test('a plate typed on a trip row moves the trip when it is a fleet vehicle and is kept as text otherwise', function () {
    $store = app(BookingRequestStore::class);

    Livewire::test('pages::approver.schedules')
        ->call('editSheetCell', 'trip:BK-0008', 'plate', 'รถเช่า 1กก-9999')
        ->assertSeeHtml('data-display="รถเช่า 1กก-9999"');

    expect($store->find('BK-0008')['vehicle'])->toBe('Toyota Fortuner · กข 1234');

    Livewire::test('pages::approver.schedules')
        ->call('editSheetCell', 'trip:BK-0008', 'plate', 'งจ-9012')
        ->assertDontSeeHtml('data-display="รถเช่า 1กก-9999"');

    expect($store->find('BK-0008')['vehicle'])->toBe('Hyundai H-1 · งจ 9012');
});

test('the time, department and booker typed on a trip row change the request itself', function () {
    Livewire::test('pages::approver.schedules')
        ->call('editSheetCell', 'trip:BK-0008', 'time', '14.30 / 17.00')
        ->call('editSheetCell', 'trip:BK-0008', 'department', 'IT')
        ->call('editSheetCell', 'trip:BK-0008', 'booker', 'K.นฤมล');

    expect(app(BookingRequestStore::class)->find('BK-0008'))
        ->departure_time->toBe('14:30')
        ->return_time->toBe('17:00')
        ->requester_department->toBe('IT')
        ->requester_name->toBe('นฤมล');
});

test('a time that cannot be read or ends before it starts is not saved', function (string $typed) {
    Livewire::test('pages::approver.schedules')
        ->call('editSheetCell', 'trip:BK-0008', 'time', $typed);

    expect(app(BookingRequestStore::class)->find('BK-0008'))
        ->departure_time->toBe('13:00')
        ->return_time->toBe('16:00');
})->with(['not a time' => 'บ่ายโมง', 'ends first' => '15.00 / 14.00']);

test('a completed trip can still be corrected from the sheet and stays completed', function () {
    $completed = app(BookingRequestStore::class)->find('BK-0001');

    Livewire::withQueryParams(['date' => $completed['travel_date']])
        ->test('pages::approver.schedules')
        ->call('editSheetCell', 'trip:BK-0001', 'driver', 'อนุชา แก้วมณี');

    expect(app(BookingRequestStore::class)->find('BK-0001'))
        ->driver->toBe('อนุชา แก้วมณี')
        ->status->toBe(BookingStatus::Completed)
        ->trip_progress->toBe(TripProgress::Delivered);
});

test('cells of a vehicle row without a trip keep what was typed, and a driver code fills in the driver', function () {
    Livewire::test('pages::approver.schedules')
        ->call('editSheetCell', 'vehicle:VH-001', 'code', 'DR-002')
        ->call('editSheetCell', 'vehicle:VH-001', 'time', '08.00 / 10.00')
        ->call('editSheetCell', 'vehicle:VH-001', 'booker', 'K.วิชัย');

    expect(app(ScheduleSheetStore::class)->cellTexts(now()->toDateString())['vehicle:VH-001'])
        ->toBe(['code' => 'DR-002', 'driver' => 'ประเสริฐ วงศ์ดี', 'time' => '08.00 / 10.00', 'booker' => 'K.วิชัย']);
});

test('a blank row takes a fleet vehicle typed into its plate cell, or keeps the text when it is not one', function () {
    $sheet = app(ScheduleSheetStore::class);
    $rowId = $sheet->addExtraRow(now()->toDateString());

    Livewire::test('pages::approver.schedules')
        ->call('editSheetCell', 'extra:'.$rowId, 'plate', 'ขค5678');

    expect($sheet->extraRows(now()->toDateString())[0]['vehicle'])->toBe('Honda City · ขค 5678');

    Livewire::test('pages::approver.schedules')
        ->call('editSheetCell', 'extra:'.$rowId, 'plate', 'รถเช่า');

    expect($sheet->extraRows(now()->toDateString())[0]['vehicle'])->toBeNull()
        ->and($sheet->cellTexts(now()->toDateString())['extra:'.$rowId]['plate'])->toBe('รถเช่า');
});

test('several booker jobs can be added to one vehicle, each running at the time the booker gave for it', function () {
    approveByDepartmentHead('BK-0005');
    $store = app(BookingRequestStore::class);
    $travelDate = $store->find('BK-0005')['travel_date'];

    Livewire::withQueryParams(['date' => $travelDate])
        ->test('pages::approver.schedules')
        ->call('pickRequestFor', 'Hyundai H-1 · งจ 9012')
        ->set('pickedStops', ['BK-0005:0'])
        ->call('pullPickedStops')
        ->call('editSheetCell', 'trip:BK-0005-2', 'driver', 'ธีระ บุญมา')
        ->call('pickRequestFor', 'Hyundai H-1 · งจ 9012')
        ->call('pickAllStops', 'BK-0005')
        ->call('pullPickedStops')
        ->assertHasNoErrors();

    expect($store->find('BK-0005-2'))
        ->vehicle->toBe('Hyundai H-1 · งจ 9012')
        ->departure_time->toBe('10:00')
        ->return_time->toBeNull()
        ->and($store->find('BK-0005'))
        ->vehicle->toBe('Hyundai H-1 · งจ 9012')
        ->driver->toBe('ธีระ บุญมา')
        ->departure_time->toBe('13:30')
        ->return_time->toBeNull();
});

test('jobs added to a vehicle\'s row follow on after its first job in the same row, on that row\'s day', function () {
    approveByDepartmentHead('BK-0005');
    $store = app(BookingRequestStore::class);

    Livewire::test('pages::approver.schedules')
        ->call('pickRequestFor', 'Toyota Fortuner · กข 1234')
        ->set('pickTab', 'waiting')
        ->call('pickAllStops', 'BK-0005')
        ->call('pullPickedStops')
        ->assertHasNoErrors()
        ->assertSeeHtml(['data-test="job-lines-BK-0008"', 'data-test="job-line-3"', 'data-test="time-cell-BK-0005"', 'data-test="booker-cell-BK-0005"'])
        ->assertDontSeeHtml('data-test="job-lines-BK-0005"')
        ->assertSet('sheetRows', fn (array $rows): bool => collect($rows)->where('vehicle.id', 'VH-002')->count() === 1);

    $this->get(route('approver.schedules'))
        ->assertSeeInOrder(['1.', 'บจก. สยามพาณิชย์ (สีลม)', '2.', 'ศูนย์ประชุมสิริกิติ์', '3.', 'บจก. ไทยเอ็กซ์โป (บางนา)']);

    expect($store->find('BK-0005'))
        ->travel_date->toBe(now()->toDateString())
        ->vehicle->toBe('Toyota Fortuner · กข 1234')
        ->driver->toBe('สมชาย ใจดี');
});

test('a vehicle and driver busy or on the road today can be given jobs on the next day, where the vehicle starts free', function () {
    approveByDepartmentHead('BK-0005');
    $store = app(BookingRequestStore::class);
    $store->advanceTrip('BK-0008', TripProgress::Accepted, null, 'สมชาย ใจดี');
    $store->advanceTrip('BK-0008', TripProgress::EnRoute, null, 'สมชาย ใจดี');
    app(ScheduleSheetStore::class)->setVehicleStatus(now()->toDateString(), 'VH-002', 'busy');
    $tomorrow = $store->find('BK-0005')['travel_date'];

    Livewire::test('pages::approver.schedules')
        ->assertSet('vehicleDayStates', fn (array $states): bool => $states['Toyota Fortuner · กข 1234'] === 'busy');

    Livewire::withQueryParams(['date' => $tomorrow])
        ->test('pages::approver.schedules')
        ->assertSet('vehicleDayStates', fn (array $states): bool => $states['Toyota Fortuner · กข 1234'] === 'free')
        ->call('pickRequestFor', 'Toyota Fortuner · กข 1234')
        ->call('pickAllStops', 'BK-0005')
        ->call('pullPickedStops')
        ->call('editSheetCell', 'trip:BK-0005', 'driver', 'สมชาย ใจดี')
        ->assertHasNoErrors();

    expect($store->find('BK-0005'))
        ->travel_date->toBe($tomorrow)
        ->vehicle->toBe('Toyota Fortuner · กข 1234')
        ->driver->toBe('สมชาย ใจดี');
});

test('changing the vehicle of a row keeps the row in its place on the sheet', function () {
    $rowIndexOf = fn (array $rows, string $tripId): int|false => collect($rows)->search(fn (array $row): bool => ($row['trip']['id'] ?? null) === $tripId);

    $component = Livewire::test('pages::approver.schedules');
    $before = $rowIndexOf($component->get('sheetRows'), 'BK-0008');

    $component->call('editSheetCell', 'trip:BK-0008', 'plate', 'งจ 9012')
        ->assertHasNoErrors();

    $rows = Livewire::test('pages::approver.schedules')->get('sheetRows');

    expect(app(BookingRequestStore::class)->find('BK-0008')['vehicle'])->toBe('Hyundai H-1 · งจ 9012')
        ->and($rowIndexOf($rows, 'BK-0008'))->toBe($before)
        ->and($rows[$before]['vehicle']['id'])->toBe('VH-004')
        ->and(collect($rows)->firstWhere('vehicle.id', 'VH-002')['trip'])->toBeNull();
});

test('on the next day a vehicle busy or on the road today can be picked for a row, and the choice sticks', function () {
    $store = app(BookingRequestStore::class);
    $store->correctTrip('BK-0008', ['vehicle' => 'Hyundai H-1 · งจ 9012'], auth()->user());
    $store->advanceTrip('BK-0008', TripProgress::Accepted, null, 'สมชาย ใจดี');
    $store->advanceTrip('BK-0008', TripProgress::EnRoute, null, 'สมชาย ใจดี');
    app(ScheduleSheetStore::class)->setVehicleStatus(now()->toDateString(), 'VH-004', 'busy');
    $tomorrow = $store->find('BK-0009')['travel_date'];

    $component = Livewire::withQueryParams(['date' => $tomorrow])->test('pages::approver.schedules');
    $before = collect($component->get('sheetRows'))->search(fn (array $row): bool => ($row['trip']['id'] ?? null) === 'BK-0009');

    $component->assertSet('vehicleDayStates', fn (array $states): bool => $states['Hyundai H-1 · งจ 9012'] === 'free')
        ->call('editSheetCell', 'trip:BK-0009', 'plate', 'Hyundai H-1 · งจ 9012')
        ->assertSeeHtml('data-display="งจ 9012 (')
        ->assertSet('sheetRows', fn (array $rows): bool => ($rows[$before]['trip']['id'] ?? null) === 'BK-0009' && $rows[$before]['vehicle']['id'] === 'VH-004');

    expect($store->find('BK-0009')['vehicle'])->toBe('Hyundai H-1 · งจ 9012');
});

test('a row with several jobs and one driver moves to another vehicle in one go', function () {
    approveByDepartmentHead('BK-0005');
    $store = app(BookingRequestStore::class);
    $tomorrow = $store->find('BK-0009')['travel_date'];

    Livewire::withQueryParams(['date' => $tomorrow])
        ->test('pages::approver.schedules')
        ->call('pickRequestFor', 'Toyota Commuter · ฮข 4821')
        ->call('pickAllStops', 'BK-0005')
        ->call('pullPickedStops')
        ->call('editSheetCell', 'trip:BK-0009', 'plate', 'งจ 9012')
        ->assertHasNoErrors();

    expect($store->find('BK-0009'))->vehicle->toBe('Hyundai H-1 · งจ 9012')->driver->toBe('อนุชา แก้วมณี')
        ->and($store->find('BK-0005'))->vehicle->toBe('Hyundai H-1 · งจ 9012')->driver->toBe('อนุชา แก้วมณี');
});

test('another job can be slotted in for a driver who is out on a job right now, even at an overlapping time', function () {
    $store = app(BookingRequestStore::class);
    $store->advanceTrip('BK-0008', TripProgress::Accepted, null, 'สมชาย ใจดี');
    $store->advanceTrip('BK-0008', TripProgress::EnRoute, null, 'สมชาย ใจดี');
    $extra = $store->create([
        'travel_date' => now()->toDateString(), 'departure_time' => '14:00', 'return_time' => '15:00', 'origin' => 'สำนักงานใหญ่',
        'destination' => 'สาขาบางนา', 'passengers' => 2, 'purpose' => 'ส่งเอกสารด่วน', 'notes' => null,
    ], User::factory()->create());
    approveByDepartmentHead($extra['id']);

    Livewire::test('pages::approver.schedules')
        ->assertSee('กำลังปฏิบัติหน้าที่')
        ->call('pickRequestFor', 'Hyundai H-1 · งจ 9012')
        ->call('pickAllStops', $extra['id'])
        ->call('pullPickedStops')
        ->call('editSheetCell', 'trip:'.$extra['id'], 'driver', 'สมชาย ใจดี')
        ->assertHasNoErrors();

    expect($store->find($extra['id']))
        ->vehicle->toBe('Hyundai H-1 · งจ 9012')
        ->driver->toBe('สมชาย ใจดี');
});

test('a job given to a driver shows on their page straight away, and can be accepted once its schedule is approved', function () {
    $store = app(BookingRequestStore::class);
    approveByDepartmentHead('BK-0005');

    Livewire::withQueryParams(['date' => $store->find('BK-0005')['travel_date']])
        ->test('pages::approver.schedules')
        ->call('pickRequestFor', 'Hyundai H-1 · งจ 9012')
        ->call('pickAllStops', 'BK-0005')
        ->call('pullPickedStops')
        ->call('editSheetCell', 'trip:BK-0005', 'driver', 'ธีระ บุญมา');

    Livewire::test('pages::driver.index', ['tab' => 'all'])
        ->set('driverId', 'DR-004')
        ->assertSeeHtml(['wire:poll.15s.visible', 'data-test="trip-BK-0005"', 'data-test="accept-locked-BK-0005"'])
        ->call('acceptTrip', 'BK-0005')
        ->assertNotFound();

    $store->submitSchedule('BK-0005', auth()->user());
    $store->approveSchedule('BK-0005', auth()->user());

    Livewire::test('pages::driver.index', ['tab' => 'all'])
        ->set('driverId', 'DR-004')
        ->assertSeeHtml('data-test="accept-BK-0005"')
        ->call('acceptTrip', 'BK-0005')
        ->assertHasNoErrors();

    expect($store->find('BK-0005')['trip_progress'])->toBe(TripProgress::Accepted);
});
