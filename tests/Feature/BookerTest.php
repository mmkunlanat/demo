<?php

use App\Contracts\BookingRequestStore;
use App\Contracts\BookingSettingsStore;
use App\Contracts\QuickKeywordStore;
use App\Contracts\StaffDirectory;
use App\Enums\BookingStatus;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->freezeTime();
    $this->actingAs(User::factory()->create());
});

/**
 * @return array<string, mixed>
 */
function validTripDetails(): array
{
    return [
        'travel_date' => now()->addDays(3)->toDateString(),
        'departure_time' => '08:15',
        'return_time' => '17:45',
        'origin' => 'Head office',
        'destination' => 'Rayong plant',
        'passengers' => 4,
        'purpose' => 'Safety inspection',
        'notes' => 'Bring helmets.',
        'requester_phone' => '081-234-5678',
    ];
}

/**
 * Fill a booking form. On the new request page ("form"), the purpose, destination
 * and passengers are typed into the first mission row, as a booker would.
 */
function fillBookingForm(mixed $component, array $details, string $form = 'form'): mixed
{
    $firstStopFields = $form === 'form'
        ? ['purpose' => 'stops.0.detail', 'destination' => 'stops.0.place', 'passengers' => 'stops.0.passengers']
        : [];

    foreach ($details as $field => $value) {
        $component->set($form.'.'.($firstStopFields[$field] ?? $field), $value);
    }

    return $component;
}

test('guests are redirected to the login page', function (string $routeName) {
    auth()->logout();

    $this->get(route($routeName))->assertRedirect(route('login'));
})->with(['booker', 'booker.create']);

test('the booking page lists requests with their statuses, latest submission first', function () {
    $this->get(route('booker'))
        ->assertOk()
        ->assertSeeInOrder(['BK-0004', 'BK-0003', 'BK-0002', 'BK-0001'])
        ->assertSee(['รออนุมัติ', 'อนุมัติแล้ว', 'ไม่อนุมัติ', 'เดินทางเสร็จสิ้น'])
        ->assertSee('คลังสินค้าอยุธยา')
        ->assertSee(route('booker.create'))
        ->assertDontSee(['BK-0005', 'BK-0006', 'BK-0007']);
});

test('the new request form is on its own page', function () {
    $this->get(route('booker.create'))
        ->assertOk()
        ->assertSee('ใบขออนุมัติการใช้รถ')
        ->assertSee('ส่งใบขออนุมัติการใช้รถ')
        ->assertSee(route('booker'));
});

test('the advance booking check follows the earliest travel date rule', function (bool $allowSameDay, string $travelDay, string $message) {
    app(BookingSettingsStore::class)->update([...app(BookingSettingsStore::class)->get(), 'allow_same_day_booking' => $allowSameDay]);

    Livewire::test('pages::booker.create')
        ->set('form.travel_date', $travelDay === 'today' ? now()->toDateString() : now()->addDays(3)->toDateString())
        ->assertSee($message);
})->with([
    'same day allowed' => [true, 'today', 'จองวันเดียวกัน'],
    'same day not allowed' => [false, 'today', 'ไม่ผ่าน: กรุณาเลือกวันที่ใช้งานตั้งแต่'],
    'three days ahead' => [false, 'in three days', 'จองล่วงหน้า 3 วัน'],
]);

test('sending the form shows it as the official FM form to confirm', function () {
    fillBookingForm(Livewire::test('pages::booker.create'), validTripDetails())
        ->call('reviewNewRequest')
        ->assertHasNoErrors()
        ->assertDispatched('modal-show', name: 'booking-form-preview')
        ->assertSee(['ใบขออนุมัติการใช้รถ', 'รหัสคำขอ: ฉบับร่าง', 'Safety inspection', 'Rayong plant', 'สั่งพิมพ์เอกสาร (Print A4)']);

    expect(app(BookingRequestStore::class)->forRequester(auth()->user()))->toHaveCount(4);
});

test('confirming an incomplete form closes the FM form and shows the errors', function () {
    Livewire::test('pages::booker.create')
        ->call('submitNewRequest')
        ->assertHasErrors(['form.stops.0.detail', 'form.requester_phone'])
        ->assertDispatched('modal-close', name: 'booking-form-preview');

    expect(app(BookingRequestStore::class)->forRequester(auth()->user()))->toHaveCount(4);
});

test('the form preview shows the unsaved draft', function () {
    Livewire::test('pages::booker.create')
        ->set('form.stops.0.detail', 'Quarterly audit')
        ->set('form.stops.0.place', 'Saraburi depot')
        ->assertSee(['ฉบับร่าง', 'Quarterly audit', 'Saraburi depot']);

    expect(app(BookingRequestStore::class)->forRequester(auth()->user()))->toHaveCount(4);
});

test('a request is saved with the default origin from the settings', function () {
    app(BookingSettingsStore::class)->update([...app(BookingSettingsStore::class)->get(), 'default_origin' => 'สาขาเชียงใหม่']);

    $details = validTripDetails();
    unset($details['origin']);

    fillBookingForm(Livewire::test('pages::booker.create'), $details)
        ->assertDontSeeHtml('wire:model="form.origin"')
        ->call('reviewNewRequest')
        ->assertHasNoErrors()
        ->call('submitNewRequest')
        ->assertRedirect(route('booker'));

    expect(app(BookingRequestStore::class)->find('BK-0011')['origin'])->toBe('สาขาเชียงใหม่');
});

test('the new request form is prefilled with the booker\'s name and department', function () {
    $component = Livewire::test('pages::booker.create');

    expect($component->get('form.requester_name'))->toBe(auth()->user()->name)
        ->and($component->get('form.requester_department'))->toBe(
            app(StaffDirectory::class)->findByEmail(auth()->user()->email)['department'],
        );
});

test('a request is saved with the requester, department, phone and preferred driver from the form', function () {
    fillBookingForm(Livewire::test('pages::booker.create'), validTripDetails())
        ->set('form.requester_name', 'วรรณา ศรีสวัสดิ์')
        ->set('form.requester_department', 'ฝ่ายบุคคล')
        ->set('form.preferred_driver', 'สมชาย ใจดี')
        ->call('reviewNewRequest')
        ->assertHasNoErrors()
        ->call('submitNewRequest');

    $created = app(BookingRequestStore::class)->find('BK-0011');

    expect($created)
        ->requester_id->toBe(auth()->id())
        ->requester_name->toBe('วรรณา ศรีสวัสดิ์')
        ->requester_department->toBe('ฝ่ายบุคคล')
        ->requester_phone->toBe('081-234-5678')
        ->preferred_driver->toBe('สมชาย ใจดี')
        ->driver->toBeNull();

    Livewire::test('pages::booker.index')
        ->call('showBookingRequest', 'BK-0011')
        ->assertSee(['ฝ่ายบุคคล', 'วรรณา ศรีสวัสดิ์', 'สมชาย ใจดี'])
        ->assertSee(['เบอร์โทรศัพท์ติดต่อ:', '081-234-5678', 'คนขับที่ผู้จองขอ:']);
});

test('the new request form needs a name, a known department, a valid phone and an end time', function () {
    fillBookingForm(Livewire::test('pages::booker.create'), validTripDetails())
        ->set('form.requester_name', '')
        ->set('form.requester_department', 'ฝ่ายที่ไม่มีอยู่จริง')
        ->set('form.requester_phone', 'call me')
        ->set('form.return_time', null)
        ->call('reviewNewRequest')
        ->assertHasErrors([
            'form.requester_name' => 'required',
            'form.requester_department' => 'in',
            'form.requester_phone' => 'regex',
            'form.return_time' => 'required',
        ])
        ->assertSee('กรุณากรอกเบอร์โทรศัพท์ 9–20 หลัก');
});

test('the booking date starts as today and is saved with the request', function () {
    $component = Livewire::test('pages::booker.create')
        ->assertSet('form.booking_date', now()->toDateString());

    fillBookingForm($component, validTripDetails())
        ->set('form.booking_date', now()->subDay()->toDateString())
        ->call('reviewNewRequest')
        ->assertHasNoErrors()
        ->call('submitNewRequest');

    expect(app(BookingRequestStore::class)->find('BK-0011')['booking_date'])->toBe(now()->subDay()->toDateString());

    $bookingDate = now()->subDay();

    Livewire::test('pages::booker.index')
        ->call('showBookingRequest', 'BK-0011')
        ->assertSee($bookingDate->translatedFormat('j M').' '.($bookingDate->year + 543));
});

test('the booking date cannot be later than today or the date of use', function (string $bookingDay) {
    $details = [...validTripDetails(), 'travel_date' => now()->addDays(3)->toDateString()];

    fillBookingForm(Livewire::test('pages::booker.create'), $details)
        ->set('form.booking_date', $bookingDay === 'tomorrow' ? now()->addDay()->toDateString() : now()->addDays(4)->toDateString())
        ->call('reviewNewRequest')
        ->assertHasErrors(['form.booking_date' => 'before_or_equal'])
        ->assertSee('วันที่จองต้องไม่เกินวันนี้ และต้องไม่หลังวันที่ใช้งาน');
})->with(['tomorrow', 'after the date of use']);

test('the booking date is required', function () {
    fillBookingForm(Livewire::test('pages::booker.create'), validTripDetails())
        ->set('form.booking_date', '')
        ->call('reviewNewRequest')
        ->assertHasErrors(['form.booking_date' => 'required']);
});

test('the preferred driver is optional', function () {
    fillBookingForm(Livewire::test('pages::booker.create'), validTripDetails())
        ->set('form.preferred_driver', '')
        ->call('reviewNewRequest')
        ->assertHasNoErrors();
});

test('editing a request from the booking page still allows no end time', function () {
    Livewire::test('pages::booker.index')
        ->call('showBookingRequest', 'BK-0004')
        ->call('startEditing')
        ->set('editForm.return_time', null)
        ->call('saveChanges')
        ->assertHasNoErrors();

    expect(app(BookingRequestStore::class)->find('BK-0004')['return_time'])->toBeNull();
});

test('the mission table starts with one row and allows up to six', function () {
    $component = Livewire::test('pages::booker.create');

    expect($component->get('form.stops'))->toHaveCount(1);

    foreach (range(1, 6) as $attempt) {
        $component->call('addStop');
    }

    expect($component->get('form.stops'))->toHaveCount(6);
    $component->assertSee('ครบ 6 รายการแล้ว');
});

test('removing a mission row keeps the other rows and never leaves the table empty', function () {
    $component = Livewire::test('pages::booker.create')
        ->set('form.stops.0.detail', 'First stop')
        ->call('addStop')
        ->set('form.stops.1.detail', 'Second stop')
        ->call('addStop')
        ->set('form.stops.2.detail', 'Third stop')
        ->call('removeStop', 1);

    expect(array_column($component->get('form.stops'), 'detail'))->toBe(['First stop', 'Third stop']);

    $component->call('removeStop', 0)->call('removeStop', 0);

    expect(array_column($component->get('form.stops'), 'detail'))->toBe(['Third stop']);
});

test('every mission row needs details and a place', function () {
    fillBookingForm(Livewire::test('pages::booker.create'), validTripDetails())
        ->call('addStop')
        ->call('reviewNewRequest')
        ->assertHasErrors(['form.stops.1.detail' => 'required', 'form.stops.1.place' => 'required'])
        ->assertHasNoErrors(['form.stops.0.detail', 'form.stops.0.place'])
        ->assertSee('กรุณากรอกรายละเอียดภารกิจ');
});

test('a request with several mission rows is saved with every row', function () {
    fillBookingForm(Livewire::test('pages::booker.create'), validTripDetails())
        ->call('addStop')
        ->set('form.stops.1.detail', 'Lunch with the site team')
        ->set('form.stops.1.time', '12:30')
        ->set('form.stops.1.passengers', 6)
        ->set('form.stops.1.place', 'Rayong town')
        ->call('reviewNewRequest')
        ->assertHasNoErrors()
        ->call('submitNewRequest')
        ->assertRedirect(route('booker'));

    $created = app(BookingRequestStore::class)->find('BK-0011');

    expect($created['stops'])->toBe([
        ['detail' => 'Safety inspection', 'time' => null, 'passengers' => 4, 'place' => 'Rayong plant'],
        ['detail' => 'Lunch with the site team', 'time' => '12:30', 'passengers' => 6, 'place' => 'Rayong town'],
    ])
        ->and($created['purpose'])->toBe('Safety inspection')
        ->and($created['destination'])->toBe('Rayong plant')
        ->and($created['passengers'])->toBe(6);

    Livewire::test('pages::booker.index')
        ->call('showBookingRequest', 'BK-0011')
        ->assertSee(['Lunch with the site team', 'Rayong town', '12:30 น. / 6 คน']);
});

test('editing a request from the booking page keeps its mission rows', function () {
    $store = app(BookingRequestStore::class);
    $created = $store->create([...validTripDetails(), 'stops' => [
        ['detail' => 'Safety inspection', 'time' => null, 'passengers' => 4, 'place' => 'Rayong plant'],
        ['detail' => 'Lunch', 'time' => '12:30', 'passengers' => 4, 'place' => 'Rayong town'],
    ]], auth()->user());

    $updated = $store->update($created['id'], [...validTripDetails(), 'purpose' => 'Fire drill', 'destination' => 'Chonburi plant']);

    expect(array_column($updated['stops'], 'place'))->toBe(['Chonburi plant', 'Rayong town'])
        ->and($updated['stops'][0]['detail'])->toBe('Fire drill');
});

test('a booker can add, rename and remove quick keywords', function () {
    $component = Livewire::test('pages::booker.create')
        ->assertSee('ยังไม่มีคีย์เวิร์ดที่บันทึกไว้')
        ->set('newKeyword', '  ประชุมงาน  ')
        ->call('addKeyword')
        ->assertHasNoErrors()
        ->assertSet('newKeyword', '');

    $keyword = app(QuickKeywordStore::class)->forUser(auth()->user())[0];

    expect($keyword['text'])->toBe('ประชุมงาน');

    $component->call('startEditingKeyword', $keyword['id'])
        ->assertSet('editingKeywordText', 'ประชุมงาน')
        ->set('editingKeywordText', 'ส่งเอกสาร')
        ->call('saveKeyword')
        ->assertHasNoErrors()
        ->assertSet('editingKeywordId', null);

    expect(app(QuickKeywordStore::class)->forUser(auth()->user()))
        ->toBe([['id' => $keyword['id'], 'text' => 'ส่งเอกสาร']]);

    $component->call('confirmKeywordRemoval', $keyword['id'])
        ->call('removeKeyword');

    expect(app(QuickKeywordStore::class)->forUser(auth()->user()))->toBe([]);
});

test('quick keywords must not be empty or duplicated', function () {
    $store = app(QuickKeywordStore::class);
    $saved = $store->add(auth()->user(), 'ประชุมงาน');
    $other = $store->add(auth()->user(), 'ส่งเอกสาร');

    Livewire::test('pages::booker.create')
        ->set('newKeyword', '   ')
        ->call('addKeyword')
        ->assertHasErrors(['newKeyword' => 'required'])
        ->set('newKeyword', 'ประชุมงาน')
        ->call('addKeyword')
        ->assertHasErrors('newKeyword')
        ->assertSee('มีคีย์เวิร์ดนี้อยู่แล้ว')
        ->call('startEditingKeyword', $other['id'])
        ->set('editingKeywordText', 'ประชุมงาน')
        ->call('saveKeyword')
        ->assertHasErrors('editingKeywordText');

    expect(array_column($store->forUser(auth()->user()), 'text'))->toBe(['ประชุมงาน', 'ส่งเอกสาร'])
        ->and($saved['id'])->not->toBe($other['id']);
});

test('saved quick keywords are shown as chips the next time the form opens', function () {
    app(QuickKeywordStore::class)->add(auth()->user(), 'ตรวจสอบหน้างาน');

    Livewire::test('pages::booker.create')->assertSeeHtml('ตรวจสอบหน้างาน');
});

test('quick keywords belong to the booker who saved them', function () {
    app(QuickKeywordStore::class)->add(User::factory()->create(), 'ของคนอื่น');

    Livewire::test('pages::booker.create')
        ->assertDontSee('ของคนอื่น')
        ->call('startEditingKeyword', 'not-mine')
        ->assertNotFound();
});

test('a booker can review and submit a new request', function () {
    fillBookingForm(Livewire::test('pages::booker.create'), validTripDetails())
        ->call('reviewNewRequest')
        ->assertHasNoErrors()
        ->call('submitNewRequest')
        ->assertHasNoErrors()
        ->assertRedirect(route('booker'));

    $created = app(BookingRequestStore::class)->find('BK-0011');

    expect($created)->not->toBeNull()
        ->and($created['status'])->toBe(BookingStatus::Pending)
        ->and($created['destination'])->toBe('Rayong plant')
        ->and($created['departure_time'])->toBe('08:15')
        ->and($created['passengers'])->toBe(4);

    $this->get(route('booker'))->assertSee('BK-0011');
});

test('required trip details are validated', function () {
    fillBookingForm(Livewire::test('pages::booker.create'), [
        'travel_date' => '',
        'departure_time' => '',
        'origin' => '',
        'destination' => '',
        'passengers' => '',
        'purpose' => '',
    ])
        ->call('reviewNewRequest')
        ->assertHasErrors([
            'form.travel_date' => 'required',
            'form.departure_time' => 'required',
            'form.origin' => 'required',
            'form.destination' => 'required',
            'form.passengers' => 'required',
            'form.purpose' => 'required',
        ])
        ->assertSee('กรุณากรอกวันเดินทาง');

    expect(app(BookingRequestStore::class)->forRequester(auth()->user()))->toHaveCount(4);
});

test('invalid trip details are rejected', function (string $field, mixed $value, string $rule) {
    fillBookingForm(Livewire::test('pages::booker.create'), [...validTripDetails(), $field => $value])
        ->call('reviewNewRequest')
        ->assertHasErrors(["form.{$field}" => $rule]);
})->with([
    'travel date in the past' => ['travel_date', '2000-01-01', 'after_or_equal'],
    'departure time not in 24h format' => ['departure_time', '8:15 PM', 'date_format'],
    'return before departure' => ['return_time', '07:00', 'after'],
    'destination same as origin' => ['destination', 'Head office', 'different'],
    'zero passengers' => ['passengers', 0, 'min'],
]);

test('the status cards leave out cancelled requests', function () {
    Livewire::test('pages::booker.index')
        ->assertSee(['คำขอทั้งหมด', 'รออนุมัติ', 'อนุมัติแล้ว', 'ไม่อนุมัติ', 'เดินทางเสร็จสิ้น'])
        ->assertDontSeeHtml("\$set('statusFilter', 'cancelled')")
        ->assertDontSee('ยกเลิกแล้ว');
});

test('a link to cancelled requests shows every request instead', function () {
    $this->get(route('booker', ['status' => 'cancelled']))
        ->assertOk()
        ->assertSee(['BK-0001', 'BK-0002', 'BK-0003', 'BK-0004']);
});

test('a request the booker cancelled is still listed under all requests', function () {
    app(BookingRequestStore::class)->cancel('BK-0004');

    Livewire::test('pages::booker.index')
        ->assertSee(['BK-0004', 'ยกเลิกแล้ว']);
});

test('the newest request is listed first even when its trip is sooner than older requests', function () {
    $this->travel(1)->minutes();

    $newest = app(BookingRequestStore::class)->create([...validTripDetails(), 'travel_date' => now()->addDay()->toDateString()], auth()->user());

    $this->get(route('booker'))
        ->assertOk()
        ->assertSeeInOrder([$newest['id'], 'BK-0004', 'BK-0003', 'BK-0002', 'BK-0001']);
});

test('requests submitted at the same moment are listed newest reference first', function () {
    $store = app(BookingRequestStore::class);
    $first = $store->create(validTripDetails(), auth()->user());
    $second = $store->create(validTripDetails(), auth()->user());

    $this->get(route('booker'))
        ->assertOk()
        ->assertSeeInOrder([$second['id'], $first['id'], 'BK-0004']);
});

test('requests can be filtered by status', function () {
    Livewire::test('pages::booker.index')
        ->set('statusFilter', BookingStatus::Approved->value)
        ->assertSee('BK-0002')
        ->assertDontSee('BK-0004');
});

test('the date search shows only requests whose travel date is that day', function () {
    Livewire::test('pages::booker.index')
        ->set('travelDate', now()->addDays(2)->toDateString())
        ->assertSee('BK-0002')
        ->assertDontSee(['BK-0001', 'BK-0003', 'BK-0004']);
});

test('the date search ignores the day a request was submitted', function () {
    $created = app(BookingRequestStore::class)->create([...validTripDetails(), 'travel_date' => now()->addDays(9)->toDateString()], auth()->user());

    Livewire::test('pages::booker.index')
        ->set('travelDate', now()->toDateString())
        ->assertDontSee($created['id'])
        ->set('travelDate', now()->addDays(9)->toDateString())
        ->assertSee($created['id']);
});

test('an old search or date range in the link no longer hides requests', function () {
    $this->get(route('booker', ['q' => 'nowhere', 'from' => now()->addYear()->toDateString()]))
        ->assertOk()
        ->assertSee(['BK-0001', 'BK-0004']);
});

test('a date with no trips shows the empty state and the date can be cleared', function () {
    Livewire::test('pages::booker.index')
        ->set('travelDate', now()->addYear()->toDateString())
        ->assertSee('ไม่พบประวัติการจองในวันที่เลือก')
        ->assertDontSee('BK-0004')
        ->call('clearTravelDate')
        ->assertSet('travelDate', '')
        ->assertSee(['BK-0001', 'BK-0004']);
});

test('the history table shows the submission time, assigned driver and destination count', function () {
    $this->get(route('booker'))
        ->assertOk()
        ->assertSee(['ประวัติและสถานะการขอใช้รถของฉัน', 'ค้นหาวันที่:', 'ดูใบคำขอ', 'ส่งฟอร์ม:', 'ยื่นเมื่อ'])
        ->assertSee('สมชาย ใจดี (โทร. 081-234-5678)')
        ->assertSee('ขอคนขับ: ขอพนักงานขับรถของบริษัท')
        ->assertSee('(รวม 1 จุดหมาย)');
});

test('a request can be cancelled from its row in the list', function () {
    Livewire::test('pages::booker.index')
        ->call('confirmCancellationFor', 'BK-0004')
        ->assertSet('selectedId', 'BK-0004')
        ->call('cancelBookingRequest')
        ->assertHasNoErrors();

    expect(app(BookingRequestStore::class)->find('BK-0004')['status'])->toBe(BookingStatus::Cancelled);
});

test('the row cancel refuses requests that are not the booker\'s or are already finished', function () {
    Livewire::test('pages::booker.index')
        ->call('confirmCancellationFor', 'BK-0005')
        ->assertNotFound();

    Livewire::test('pages::booker.index')
        ->call('confirmCancellationFor', 'BK-0001')
        ->assertForbidden();
});

test('a pending request can be edited', function () {
    $component = Livewire::test('pages::booker.index')
        ->call('showBookingRequest', 'BK-0004')
        ->call('startEditing')
        ->assertSet('isEditing', true)
        ->assertSet('editForm.destination', 'คลังสินค้าอยุธยา');

    fillBookingForm($component, ['destination' => 'Saraburi depot', 'departure_time' => '06:30'], 'editForm')
        ->call('saveChanges')
        ->assertHasNoErrors()
        ->assertSet('isEditing', false);

    $updated = app(BookingRequestStore::class)->find('BK-0004');

    expect($updated['destination'])->toBe('Saraburi depot')
        ->and($updated['departure_time'])->toBe('06:30')
        ->and($updated['status'])->toBe(BookingStatus::Pending);
});

test('a request that is no longer pending cannot be edited', function () {
    Livewire::test('pages::booker.index')
        ->call('showBookingRequest', 'BK-0002')
        ->call('startEditing')
        ->assertForbidden();
});

test('a request waiting for the department head can be cancelled with a reason', function () {
    Livewire::test('pages::booker.index')
        ->call('showBookingRequest', 'BK-0004')
        ->call('confirmCancellation')
        ->set('cancellationReason', 'Meeting moved online')
        ->call('cancelBookingRequest')
        ->assertHasNoErrors();

    $cancelled = app(BookingRequestStore::class)->find('BK-0004');

    expect($cancelled['status'])->toBe(BookingStatus::Cancelled)
        ->and($cancelled['status_note'])->toBe('Meeting moved online');
});

test('a request the department head already approved can no longer be cancelled by the booker', function () {
    Livewire::test('pages::booker.index')
        ->assertDontSeeHtml('data-test="row-cancel-BK-0002"')
        ->assertSeeHtml('data-test="row-cancel-BK-0004"')
        ->call('confirmCancellationFor', 'BK-0002')
        ->assertForbidden();

    Livewire::test('pages::booker.index')
        ->call('showBookingRequest', 'BK-0002')
        ->call('cancelBookingRequest')
        ->assertForbidden();

    expect(app(BookingRequestStore::class)->find('BK-0002')['status'])->toBe(BookingStatus::Approved);
});

test('a completed request cannot be cancelled', function () {
    Livewire::test('pages::booker.index')
        ->call('showBookingRequest', 'BK-0001')
        ->call('cancelBookingRequest')
        ->assertForbidden();

    expect(app(BookingRequestStore::class)->find('BK-0001')['status'])->toBe(BookingStatus::Completed);
});

test('opening an unknown request returns not found', function () {
    Livewire::test('pages::booker.index')
        ->call('showBookingRequest', 'BK-9999')
        ->assertNotFound();
});

test('a booker cannot open a request made by someone else', function () {
    Livewire::test('pages::booker.index')
        ->call('showBookingRequest', 'BK-0005')
        ->assertNotFound();
});

test('the booker menu highlights the current page and links to the other one', function (string $currentRoute, string $otherRoute) {
    $html = $this->get(route($currentRoute))->assertOk()->getContent();

    expect($html)
        ->toMatch('/<a[^>]*href="'.preg_quote(route($currentRoute), '/').'"[^>]*aria-current="page"[^>]*data-test="booker-tab-'.preg_quote($currentRoute, '/').'"/')
        ->toMatch('/<a[^>]*href="'.preg_quote(route($otherRoute), '/').'"[^>]*data-test="booker-tab-'.preg_quote($otherRoute, '/').'"/')
        ->not->toMatch('/aria-current="page"[^>]*data-test="booker-tab-'.preg_quote($otherRoute, '/').'"/')
        ->toContain('ประวัติการจองของฉัน')
        ->toContain('สร้างคำขอใหม่');
})->with([
    'on the booking list' => ['booker', 'booker.create'],
    'on the new request page' => ['booker.create', 'booker'],
]);

test('the booker menu counts only the booker\'s own requests', function () {
    $this->get(route('booker.create'))
        ->assertOk()
        ->assertSeeInOrder(['ประวัติการจองของฉัน', '4', 'สร้างคำขอใหม่']);
});

test('the booking and new request pages show the company booking rule', function (string $routeName) {
    $this->get(route($routeName))
        ->assertOk()
        ->assertSeeInOrder(['กฎระเบียบบริษัท', 'ผู้จองต้องกรอกข้อมูลล่วงหน้าก่อนวันใช้งาน', 'อย่างน้อย 1 วัน', 'และส่งภายในเวลา', '15.00 น.']);
})->with(['booker', 'booker.create']);

test('the booking rules banner says whether it is before the 15.00 cut-off', function (string $time, string $message) {
    $this->travelTo(now()->setTimeFromTimeString($time));

    $this->get(route('booker'))
        ->assertOk()
        ->assertSeeInOrder(['เวลาปัจจุบัน:', "{$time} น.", $message]);
})->with([
    'just before the cut-off' => ['14:59', '(อยู่ในเกณฑ์เวลาปกติ)'],
    'at the cut-off' => ['15:00', '(เลย 15.00 น. แล้ว)'],
]);

test('viewing a request shows the FM request form for that request', function () {
    Livewire::test('pages::booker.index')
        ->call('showBookingRequest', 'BK-0002')
        ->assertSee('ใบขออนุมัติการใช้รถ')
        ->assertSee('รหัสคำขอ: BK-0002')
        ->assertSee(['Honda City · ขค 5678', 'สมชาย ใจดี', 'ตรวจสอบสาขาประจำไตรมาส'])
        ->assertDontSee('รหัสคำขอ: BK-0004');
});

test('the FM form of a rejected request shows the rejection and its reason', function () {
    Livewire::test('pages::booker.index')
        ->call('showBookingRequest', 'BK-0003')
        ->assertSee('ไม่มีรถตู้ว่างในวันดังกล่าว')
        ->assertSeeHtml('fm-sign-name--rejected');
});

test('a request is saved with the related departments, leaving out the requester\'s own department', function () {
    $myDepartment = app(StaffDirectory::class)->departmentOf(auth()->user());

    fillBookingForm(Livewire::test('pages::booker.create'), validTripDetails())
        ->assertSee('ฝ่ายที่เกี่ยวข้อง (ไม่บังคับ)')
        ->set('form.related_departments', ['ฝ่ายวิศวกรรม', $myDepartment])
        ->call('reviewNewRequest')
        ->assertHasNoErrors()
        ->call('submitNewRequest');

    expect(app(BookingRequestStore::class)->find('BK-0011')['related_departments'])->toBe(['ฝ่ายวิศวกรรม']);
});

test('related departments must be known departments', function () {
    fillBookingForm(Livewire::test('pages::booker.create'), validTripDetails())
        ->set('form.related_departments', ['ฝ่ายที่ไม่มีอยู่จริง'])
        ->call('reviewNewRequest')
        ->assertHasErrors(['form.related_departments.0' => 'in']);
});

test('the booker can change the related departments while the request is pending', function () {
    Livewire::test('pages::booker.index')
        ->call('showBookingRequest', 'BK-0004')
        ->call('startEditing')
        ->set('editForm.related_departments', ['ฝ่ายบุคคล'])
        ->call('saveChanges')
        ->assertHasNoErrors();

    expect(app(BookingRequestStore::class)->find('BK-0004')['related_departments'])->toBe(['ฝ่ายบุคคล']);
});

test('the department list shows every request made for the booker\'s department', function () {
    $myDepartment = app(StaffDirectory::class)->departmentOf(auth()->user());
    $colleagueRequest = app(BookingRequestStore::class)->create([...validTripDetails(), 'requester_department' => $myDepartment], User::factory()->create());

    Livewire::test('pages::booker.index')
        ->assertDontSee($colleagueRequest['id'])
        ->set('scope', 'department')
        ->assertSee([$colleagueRequest['id'], 'BK-0004', 'ดูได้อย่างเดียว'])
        ->assertDontSee(['BK-0005', 'BK-0006']);
});

test('the mentioned list shows other departments\' requests that name the booker\'s department', function () {
    Livewire::test('pages::booker.index')
        ->set('scope', 'mentioned')
        ->assertSee('BK-0006')
        ->assertDontSee(['BK-0004', 'BK-0005']);
});

test('a request of the department or naming it can be read but not edited or cancelled', function (string $id) {
    $myDepartment = app(StaffDirectory::class)->departmentOf(auth()->user());
    $id = $id === 'colleague'
        ? app(BookingRequestStore::class)->create([...validTripDetails(), 'requester_department' => $myDepartment], User::factory()->create())['id']
        : $id;

    Livewire::test('pages::booker.index')
        ->call('showBookingRequest', $id)
        ->assertSeeHtml('data-test="read-only-notice"')
        ->assertDontSeeHtml('wire:click="startEditing"')
        ->assertDontSeeHtml('wire:click="confirmCancellation"')
        ->call('startEditing')
        ->assertNotFound();

    Livewire::test('pages::booker.index')
        ->call('confirmCancellationFor', $id)
        ->assertNotFound();

    expect(app(BookingRequestStore::class)->find($id)['status'])->toBe(BookingStatus::Pending);
})->with([
    'a colleague\'s request' => 'colleague',
    'another department naming mine' => 'BK-0006',
]);

test('the booker sees which stage an approved request has reached', function () {
    $store = app(BookingRequestStore::class);
    $store->approveRequest('BK-0004', auth()->user());

    Livewire::test('pages::booker.index')
        ->assertSeeInOrder(['BK-0004', 'รอแอดมินจัดรถ', 'BK-0002', 'คนขับยืนยันรับงานแล้ว'])
        ->call('showBookingRequest', 'BK-0004')
        ->assertSeeHtml('data-test="request-stage"')
        ->assertSee(['ขั้นตอนของคำขอ', 'รอแอดมินจัดรถ']);

    $store->assign('BK-0004', auth()->user(), 'Honda City · ขค 5678', 'สมชาย ใจดี', '07:15', '18:00');
    $store->submitSchedule('BK-0004', auth()->user());

    Livewire::test('pages::booker.index')->assertSee('รอหัวหน้าฝ่ายจัดรถตรวจสอบตารางงาน');

    $store->approveSchedule('BK-0004', auth()->user());

    Livewire::test('pages::booker.index')->assertSeeInOrder(['BK-0004', 'จัดรถเสร็จสิ้น']);
});
