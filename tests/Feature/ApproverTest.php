<?php

use App\Contracts\BookingRequestStore;
use App\Contracts\StaffDirectory;
use App\Enums\BookingStatus;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->freezeTime();
    $this->actingAs($this->approver = User::factory()->create(['name' => 'มานพ ผู้อนุมัติ']));
});

test('guests are redirected to the login page', function () {
    auth()->logout();

    $this->get(route('approver'))->assertRedirect(route('login'));
});

/**
 * A pending request made by a colleague for the signed-in approver's own department.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function pendingRequestForMyDepartment(array $overrides = []): array
{
    return app(BookingRequestStore::class)->create([
        'travel_date' => now()->addDays(3)->toDateString(),
        'departure_time' => '09:00',
        'return_time' => '12:00',
        'origin' => 'สำนักงานใหญ่',
        'destination' => 'สาขาบางนา',
        'passengers' => 2,
        'purpose' => 'ประชุมลูกค้า',
        'notes' => null,
        'requester_department' => app(StaffDirectory::class)->departmentOf(auth()->user()),
        ...$overrides,
    ], User::factory()->create(['name' => 'สมใจ เพื่อนร่วมฝ่าย']));
}

/**
 * Give the signed-in user (US-001) other roles in the staff directory.
 *
 * @param  list<string>  $roles
 */
function giveSignedInUserRoles(array $roles, bool $isActive = true): void
{
    $staff = app(StaffDirectory::class);
    $member = $staff->find('US-001');

    $staff->update('US-001', [...array_intersect_key($member, array_flip(['name', 'email', 'department'])), 'roles' => $roles, 'is_active' => $isActive]);
}

test('the approver page opens on the department\'s pending queue, soonest trip first', function () {
    $colleagueRequest = pendingRequestForMyDepartment(['travel_date' => now()->addDay()->toDateString()]);

    $this->get(route('approver'))
        ->assertOk()
        ->assertSeeInOrder([$colleagueRequest['id'], 'BK-0004'])
        ->assertSee('สมใจ เพื่อนร่วมฝ่าย')
        ->assertDontSee(['BK-0001', 'BK-0005', 'BK-0006']);
});

test('the approver page says which department the approver decides for', function () {
    $this->get(route('approver'))
        ->assertOk()
        ->assertSee('คุณพิจารณาอนุมัติได้เฉพาะคำขอของ '.app(StaffDirectory::class)->departmentOf(auth()->user()));
});

test('requests of other departments, even ones naming the approver\'s department, cannot be opened or decided', function (string $id, string $action) {
    Livewire::test('pages::approver.index')
        ->call($action, $id)
        ->assertNotFound();

    expect(app(BookingRequestStore::class)->find($id)['status'])->toBe(BookingStatus::Pending);
})->with([
    'another department' => 'BK-0005',
    'another department naming mine' => 'BK-0006',
])->with(['showBookingRequest', 'approveRequest', 'startRejection']);

test('a rejection cannot be switched to another department\'s request', function () {
    Livewire::test('pages::approver.index')
        ->call('startRejection', 'BK-0004')
        ->set('selectedId', 'BK-0005')
        ->set('rejectionReason', 'ไม่จำเป็น')
        ->call('rejectBookingRequest')
        ->assertNotFound();

    expect(app(BookingRequestStore::class)->find('BK-0005')['status'])->toBe(BookingStatus::Pending);
});

test('people who are not active approvers see no queue and cannot decide', function (array $roles, bool $isActive) {
    giveSignedInUserRoles($roles, $isActive);

    $this->get(route('approver'))
        ->assertOk()
        ->assertSeeHtml('data-test="not-an-approver"')
        ->assertDontSee('BK-0004');

    Livewire::test('pages::approver.index')
        ->call('approveRequest', 'BK-0004')
        ->assertForbidden();

    Livewire::test('pages::approver.index')
        ->call('startRejection', 'BK-0004')
        ->assertForbidden();

    expect(app(BookingRequestStore::class)->find('BK-0004')['status'])->toBe(BookingStatus::Pending);
})->with([
    'a booker' => [['booker'], true],
    'an inactive approver' => [['approver'], false],
]);

test('the approver menu shows how many of the department\'s requests are waiting', function () {
    pendingRequestForMyDepartment();

    $html = $this->get(route('booker'))->assertOk()->getContent();

    expect($html)->toMatch('/data-test="nav-approver".*?>\s*2\s*</s');
});

test('the portal shows its tabs, and the schedule tab only to the Head of Admin', function () {
    $this->get(route('approver'))
        ->assertOk()
        ->assertSee(['Approver Portal', 'ตารางจัดรถรอการยืนยัน', 'ใบขอใช้รถรออนุมัติ', 'ประวัติที่ดำเนินการแล้ว']);

    $staff = app(StaffDirectory::class);
    $member = $staff->find('US-001');
    $staff->update('US-001', [...array_intersect_key($member, array_flip(['name', 'email', 'department', 'is_active'])), 'roles' => ['approver']]);

    $this->get(route('approver'))
        ->assertOk()
        ->assertSee(['ใบขอใช้รถรออนุมัติ', 'ประวัติที่ดำเนินการแล้ว'])
        ->assertDontSee('ตารางจัดรถรอการยืนยัน');

    $this->get(route('approver', ['tab' => 'schedules']))
        ->assertOk()
        ->assertDontSeeHtml('data-test="schedules-tab"')
        ->assertSee('BK-0004');
});

test('all three tabs stay on the approver page', function () {
    $html = $this->get(route('approver'))->assertOk()->getContent();

    expect($html)
        ->toMatch('/<a[^>]*href="'.preg_quote(e(route('approver', ['tab' => 'schedules'])), '/').'"[^>]*data-test="approver-tab-schedules"/')
        ->toMatch('/<a[^>]*href="'.preg_quote(e(route('approver')), '/').'"[^>]*data-test="approver-tab-pending"/')
        ->toMatch('/<a[^>]*href="'.preg_quote(e(route('approver', ['tab' => 'history'])), '/').'"[^>]*data-test="approver-tab-history"/');

    $this->get(route('approver', ['tab' => 'schedules']))
        ->assertOk()
        ->assertSeeHtml('data-test="schedules-tab"')
        ->assertDontSee('BK-0005');
});

test('the separate schedule page is the dispatch spreadsheet, not the approver portal', function () {
    $this->get(route('approver.schedules'))
        ->assertOk()
        ->assertSee(['ระบบจัดรถ & บริหารยานพาหนะ', 'ตารางจัดรถ (Spreadsheet)'])
        ->assertDontSee('Approver Portal');
});

test('a pending request card shows the requester, phone, driver wish and every mission row', function () {
    $created = app(BookingRequestStore::class)->create([
        'travel_date' => now()->addDays(2)->toDateString(),
        'departure_time' => '08:30',
        'return_time' => '14:00',
        'origin' => 'สำนักงานใหญ่',
        'destination' => 'สนามบินดอนเมือง',
        'passengers' => 2,
        'purpose' => 'ตรวจรับมอบงาน',
        'notes' => 'มีกระเป๋าเอกสาร 2 ลัง',
        'stops' => [
            ['detail' => 'ตรวจรับมอบงาน', 'time' => null, 'passengers' => 1, 'place' => 'สนามบินดอนเมือง'],
            ['detail' => 'ประชุมนำเสนอโครงการ', 'time' => '13:00', 'passengers' => 2, 'place' => 'คลังสินค้า บางนา'],
        ],
        'requester_department' => app(StaffDirectory::class)->departmentOf(auth()->user()),
        'requester_phone' => '087-802-0860',
        'preferred_driver' => 'ปิยะวัฒน์',
    ], User::factory()->create(['name' => 'สมหมาย ใจงาม']));

    $this->get(route('approver'))
        ->assertOk()
        ->assertSee([$created['id'], 'สมหมาย ใจงาม ('.app(StaffDirectory::class)->departmentOf(auth()->user()).')', '087-802-0860', 'ปิยะวัฒน์ (ผู้ขอระบุ)'])
        ->assertSee(['ตรวจรับมอบงาน', 'ประชุมนำเสนอโครงการ', '13:00 น. / 2 คน', 'คลังสินค้า บางนา', '2 รายการ', 'มีกระเป๋าเอกสาร 2 ลัง'])
        ->assertSee('มานพ ผู้อนุมัติ');
});

test('an approver can approve a pending request without choosing a vehicle', function () {
    Livewire::test('pages::approver.index')
        ->call('approveRequest', 'BK-0004')
        ->assertHasNoErrors()
        ->assertDontSeeHtml('data-test="approve-BK-0004"');

    $approved = app(BookingRequestStore::class)->find('BK-0004');

    expect($approved['status'])->toBe(BookingStatus::Approved)
        ->and($approved['vehicle'])->toBeNull()
        ->and($approved['driver'])->toBeNull()
        ->and($approved['approver_name'])->toBe('มานพ ผู้อนุมัติ');
});

test('an approved request waits for the admin team, who keep the approver as the decision maker', function () {
    Livewire::test('pages::approver.index')->call('approveRequest', 'BK-0004');

    $schedule = Livewire::test('pages::admin.schedule');

    expect(array_column($schedule->get('unscheduledRequests'), 'id'))->toContain('BK-0004');

    $this->actingAs(User::factory()->create(['name' => 'ผู้ดูแล ทดสอบ']));

    Livewire::test('pages::admin.bookings')
        ->call('startDispatch', 'BK-0004')
        ->set('vehicle', 'Toyota Commuter · ฮข 4821')
        ->set('driver', 'อนุชา แก้วมณี')
        ->call('dispatchBookingRequest')
        ->assertHasNoErrors();

    $dispatched = app(BookingRequestStore::class)->find('BK-0004');

    expect($dispatched['vehicle'])->toBe('Toyota Commuter · ฮข 4821')
        ->and($dispatched['approver_name'])->toBe('มานพ ผู้อนุมัติ');
});

test('the history tab lists the requests already decided', function () {
    $this->get(route('approver', ['tab' => 'history']))
        ->assertOk()
        ->assertSee(['รายการใบขอใช้รถที่ดำเนินการพิจารณาแล้ว', 'BK-0001', 'BK-0002', 'BK-0003'])
        ->assertSee('ไม่มีรถตู้ว่างในวันดังกล่าว')
        ->assertDontSee('BK-0005');
});

test('the history tab lists each approved vehicle schedule day with who confirmed it', function () {
    $this->travelTo(now()->setTimeFromTimeString('23:30'));
    app(BookingRequestStore::class)->approveSchedule('BK-0002', User::factory()->create(['name' => 'เกรียงไกร มีอำนาจ']), 'อนุมัติตารางจัดรถเรียบร้อย');

    $travelDate = now()->addDays(2);

    $this->get(route('approver', ['tab' => 'history']))
        ->assertOk()
        ->assertSeeInOrder(['ตารางจัดสรรรถที่ได้รับการอนุมัติและยืนยันแล้ว', 'รายการใบขอใช้รถที่ดำเนินการพิจารณาแล้ว'])
        ->assertSee([
            $travelDate->translatedFormat('j F').' พ.ศ. '.($travelDate->year + 543),
            'เกรียงไกร มีอำนาจ',
            now()->format('d/m/').substr((string) (now()->year + 543), -2).' 23:30 น.',
            'อนุมัติตารางจัดรถเรียบร้อย',
            'ยืนยันแล้ว (ส่งให้คนขับ)',
        ]);
});

test('an approved day can be opened to see its vehicle schedule', function () {
    $travelDate = now()->addDays(2)->toDateString();

    Livewire::test('pages::approver.index', ['tab' => 'history'])
        ->call('showScheduleDay', $travelDate)
        ->assertSet('viewedScheduleDate', $travelDate)
        ->assertSee(['ขค 5678', 'VH-001', 'สมชาย ใจดี', 'สาขาบางนา']);
});

test('only an approved day can be opened', function () {
    Livewire::test('pages::approver.index', ['tab' => 'history'])
        ->call('showScheduleDay', now()->addYear()->toDateString())
        ->assertNotFound();
});

test('an old search or status filter in the link no longer hides the pending queue', function () {
    $this->get(route('approver', ['status' => 'approved', 'q' => 'nowhere']))
        ->assertOk()
        ->assertSee('BK-0004');
});

test('the past trips preset sets the travel date range to before today', function () {
    Livewire::test('pages::approver.index')
        ->call('applyDatePreset', 'past')
        ->assertSet('dateFrom', '')
        ->assertSet('dateTo', now()->subDay()->toDateString())
        ->call('clearFilters')
        ->assertSet('dateTo', '');
});

test('an approver can reject a pending request with a reason', function () {
    Livewire::test('pages::approver.index')
        ->call('startRejection', 'BK-0004')
        ->set('rejectionReason', 'งบประมาณเดือนนี้หมดแล้ว')
        ->call('rejectBookingRequest')
        ->assertHasNoErrors();

    $rejected = app(BookingRequestStore::class)->find('BK-0004');

    expect($rejected['status'])->toBe(BookingStatus::Rejected)
        ->and($rejected['status_note'])->toBe('งบประมาณเดือนนี้หมดแล้ว')
        ->and($rejected['approver_name'])->toBe('มานพ ผู้อนุมัติ');
});

test('rejecting requires a reason', function () {
    Livewire::test('pages::approver.index')
        ->call('startRejection', 'BK-0004')
        ->call('rejectBookingRequest')
        ->assertHasErrors(['rejectionReason' => 'required'])
        ->assertSee('กรุณากรอกเหตุผล');

    expect(app(BookingRequestStore::class)->find('BK-0004')['status'])->toBe(BookingStatus::Pending);
});

test('a request that is no longer pending cannot be decided again', function (string $action) {
    Livewire::test('pages::approver.index')
        ->call($action, 'BK-0002')
        ->assertForbidden();
})->with(['approveRequest', 'startRejection']);

test('the booker sees the approver decision on their booking page', function () {
    Livewire::test('pages::approver.index')
        ->call('approveRequest', 'BK-0004')
        ->assertHasNoErrors();

    Livewire::test('pages::booker.index')
        ->call('showBookingRequest', 'BK-0004')
        ->assertSee(['มานพ ผู้อนุมัติ', 'อนุมัติแล้ว']);
});
