<?php

use App\Contracts\BookingRequestStore;
use App\Contracts\StaffDirectory;
use App\Enums\ScheduleReviewStatus;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->freezeTime();
    $this->actingAs(User::factory()->create());
});

/**
 * Take the Head of Admin role away from the signed-in user (US-001 has every role by default).
 */
function withoutHeadOfAdminRole(): void
{
    $staff = app(StaffDirectory::class);
    $member = $staff->find('US-001');

    $staff->update('US-001', [
        'name' => $member['name'],
        'email' => $member['email'],
        'department' => $member['department'],
        'roles' => ['approver', 'admin'],
        'is_active' => true,
    ]);
}

function reviewStatusOf(string $id): ScheduleReviewStatus
{
    return app(BookingRequestStore::class)->find($id)['schedule_review'];
}

test('guests are redirected to the login page', function () {
    auth()->logout();

    $this->get(route('approver.schedules'))->assertRedirect(route('login'));
});

test('only the Head of Admin can open the schedule review', function () {
    withoutHeadOfAdminRole();

    $this->get(route('approver.schedules'))->assertForbidden();

    Livewire::test('pages::approver.schedules')->assertForbidden();

    $this->get(route('approver'))
        ->assertOk()
        ->assertDontSee(route('approver.schedules'));
});

function travelDateOf(string $id): string
{
    return app(BookingRequestStore::class)->find($id)['travel_date'];
}

test('the Head of Admin sees each day waiting for review on the approver portal', function () {
    $this->get(route('approver'))->assertSee(route('approver.schedules'));

    Livewire::test('pages::approver.index', ['tab' => 'schedules'])
        ->assertSeeHtml('data-test="review-day-'.travelDateOf('BK-0009').'"')
        ->assertSee(['BK-0009', 'ฮข 4821'])
        ->assertDontSeeHtml('data-test="review-day-'.travelDateOf('BK-0010').'"');
});

test('the full loop: send, return with a comment, fix, send again, approve and release to the driver', function () {
    approveByDepartmentHead('BK-0005');

    $admin = Livewire::test('pages::admin.schedule')
        ->call('startDispatch', 'BK-0005')
        ->set('vehicle', 'Toyota Fortuner · กข 1234')
        ->set('driver', 'ธีระ บุญมา')
        ->call('dispatchBookingRequest')
        ->assertHasNoErrors();

    expect(reviewStatusOf('BK-0005'))->toBe(ScheduleReviewStatus::Draft);

    $admin->call('startScheduleSubmission', 'BK-0005')
        ->call('submitSchedules')
        ->assertHasNoErrors();

    expect(reviewStatusOf('BK-0005'))->toBe(ScheduleReviewStatus::PendingReview);

    Livewire::test('pages::approver.index', ['tab' => 'schedules'])
        ->call('startDayChangeRequest', travelDateOf('BK-0005'))
        ->call('requestDayChanges')
        ->assertHasErrors(['changeComment' => 'required'])
        ->set('changeComment', 'ผู้โดยสาร 6 คนพร้อมอุปกรณ์บูธ กรุณาเปลี่ยนเป็นรถตู้')
        ->call('requestDayChanges')
        ->assertHasNoErrors();

    expect(reviewStatusOf('BK-0005'))->toBe(ScheduleReviewStatus::ChangesRequested);

    $admin = Livewire::test('pages::admin.schedule')
        ->assertSeeInOrder(['BK-0005', 'ผู้โดยสาร 6 คนพร้อมอุปกรณ์บูธ กรุณาเปลี่ยนเป็นรถตู้'])
        ->call('startDispatch', 'BK-0005')
        ->set('vehicle', 'Hyundai H-1 · งจ 9012')
        ->call('dispatchBookingRequest')
        ->assertHasNoErrors();

    expect(reviewStatusOf('BK-0005'))->toBe(ScheduleReviewStatus::ChangesRequested);

    $admin->call('startScheduleSubmission', 'BK-0005')
        ->set('scheduleNote', 'เปลี่ยนเป็นรถตู้ Hyundai H-1 แล้ว')
        ->call('submitSchedules')
        ->assertHasNoErrors();

    Livewire::test('pages::driver.index', ['tab' => 'all'])
        ->set('driverId', 'DR-004')
        ->assertSeeHtml(['data-test="awaiting-confirmation-BK-0005"', 'data-test="accept-locked-BK-0005"']);

    Livewire::test('pages::approver.index', ['tab' => 'schedules'])
        ->assertSee(['BK-0005', __('Round :round', ['round' => 2])])
        ->call('startDayApproval', travelDateOf('BK-0005'))
        ->call('approveDay')
        ->assertHasNoErrors();

    $trip = app(BookingRequestStore::class)->find('BK-0005');

    expect($trip['schedule_review'])->toBe(ScheduleReviewStatus::Approved)
        ->and(array_map(fn (array $entry): ScheduleReviewStatus => $entry['status'], $trip['review_log']))->toBe([
            ScheduleReviewStatus::PendingReview,
            ScheduleReviewStatus::ChangesRequested,
            ScheduleReviewStatus::PendingReview,
            ScheduleReviewStatus::Approved,
        ]);

    Livewire::test('pages::driver.index', ['tab' => 'all'])
        ->set('driverId', 'DR-004')
        ->assertSee('BK-0005');
});

test('a day returned for changes can be fixed on the vehicle schedule and sent back to the approver', function () {
    $date = travelDateOf('BK-0010');

    expect(reviewStatusOf('BK-0010'))->toBe(ScheduleReviewStatus::ChangesRequested);

    Livewire::withQueryParams(['date' => $date])
        ->test('pages::approver.schedules')
        ->assertSet('dayStatus', 'returned')
        ->call('editSheetCell', 'trip:BK-0010', 'booker', 'วิภา แก้ไขแล้ว')
        ->call('startScheduleSubmission')
        ->assertSee(['BK-0010', 'ส่งตารางงานรถให้หัวหน้าฝ่ายแอดมินตรวจสอบ?'])
        ->set('scheduleNote', 'แก้ไขตามที่แจ้งแล้ว')
        ->call('submitSchedules')
        ->assertHasNoErrors()
        ->assertSet('dayStatus', 'pending');

    $trip = app(BookingRequestStore::class)->find('BK-0010');

    expect($trip['schedule_review'])->toBe(ScheduleReviewStatus::PendingReview)
        ->and($trip['requester_name'])->toBe('วิภา แก้ไขแล้ว')
        ->and(collect($trip['review_log'])->last()['note'])->toBe('แก้ไขตามที่แจ้งแล้ว')
        ->and(app(BookingRequestStore::class)->activeSchedules(ScheduleReviewStatus::ChangesRequested))->toBe([]);

    Livewire::test('pages::approver.index', ['tab' => 'schedules'])
        ->assertSeeHtml('data-test="review-day-'.$date.'"')
        ->assertSee(['BK-0010', 'วิภา แก้ไขแล้ว']);
});

test('a returned day can be sent back even when only notes on the sheet were changed', function () {
    Livewire::withQueryParams(['date' => travelDateOf('BK-0010')])
        ->test('pages::approver.schedules')
        ->call('startScheduleSubmission')
        ->call('submitSchedules')
        ->assertHasNoErrors();

    expect(reviewStatusOf('BK-0010'))->toBe(ScheduleReviewStatus::PendingReview);
});

test('the admin can save an assignment and send it for review in one step', function () {
    approveByDepartmentHead('BK-0006');

    Livewire::test('pages::admin.schedule')
        ->call('startDispatch', 'BK-0006')
        ->set('vehicle', 'Toyota Fortuner · กข 1234')
        ->set('driver', 'ธีระ บุญมา')
        ->call('dispatchBookingRequest', true)
        ->assertHasNoErrors();

    expect(reviewStatusOf('BK-0006'))->toBe(ScheduleReviewStatus::PendingReview);
});

test('every draft schedule can be sent at once', function () {
    $store = app(BookingRequestStore::class);
    $store->approve('BK-0005', auth()->user(), 'Toyota Fortuner · กข 1234', 'ธีระ บุญมา');
    $store->approve('BK-0006', auth()->user(), 'Hyundai H-1 · งจ 9012', 'อนุชา แก้วมณี');

    Livewire::test('pages::admin.schedule')
        ->assertSee(__('Send vehicle schedule'))
        ->call('startScheduleSubmission')
        ->call('submitSchedules')
        ->assertHasNoErrors();

    expect(reviewStatusOf('BK-0005'))->toBe(ScheduleReviewStatus::PendingReview)
        ->and(reviewStatusOf('BK-0006'))->toBe(ScheduleReviewStatus::PendingReview);
});

test('a schedule that is waiting for review cannot be sent again', function () {
    Livewire::test('pages::admin.schedule')
        ->call('startScheduleSubmission', 'BK-0009')
        ->assertForbidden();
});

test('only days waiting for review can be decided', function (string $action) {
    Livewire::test('pages::approver.index', ['tab' => 'schedules'])
        ->call($action, travelDateOf('BK-0010'))
        ->assertForbidden();
})->with(['startDayApproval', 'startDayChangeRequest']);

test('a day can only be decided by the Head of Admin', function () {
    withoutHeadOfAdminRole();

    Livewire::test('pages::approver.index')
        ->call('startDayApproval', travelDateOf('BK-0009'))
        ->assertForbidden();
});

test('a schedule changed while the Head of Admin was reviewing it is not approved', function () {
    $review = Livewire::test('pages::approver.index', ['tab' => 'schedules'])->call('startDayApproval', travelDateOf('BK-0009'));

    app(BookingRequestStore::class)->assign('BK-0009', auth()->user(), 'Toyota Commuter · ฮข 4821', 'ธีระ บุญมา', '08:00', '12:00');

    $review->call('approveDay')->assertHasErrors('reviewNote');

    expect(reviewStatusOf('BK-0009'))->toBe(ScheduleReviewStatus::Draft);
});

test('a day with a clashing vehicle cannot be approved', function () {
    app(BookingRequestStore::class)->assign('BK-0005', auth()->user(), 'Toyota Commuter · ฮข 4821', 'ธีระ บุญมา', '10:00', '15:30');

    Livewire::test('pages::approver.index', ['tab' => 'schedules'])
        ->assertSee('ส่งตารางกลับให้แอดมินแก้ไข')
        ->call('startDayApproval', travelDateOf('BK-0009'))
        ->call('approveDay')
        ->assertHasErrors('reviewNote');

    expect(reviewStatusOf('BK-0009'))->toBe(ScheduleReviewStatus::PendingReview);
});

test('approving a day releases every trip of that day and records the comment', function () {
    $date = travelDateOf('BK-0009');

    Livewire::test('pages::approver.index', ['tab' => 'schedules'])
        ->call('startDayApproval', $date)
        ->set('reviewNote', 'อนุมัติตารางจัดรถเรียบร้อย')
        ->call('approveDay')
        ->assertHasNoErrors();

    $trip = app(BookingRequestStore::class)->find('BK-0009');

    expect($trip['schedule_review'])->toBe(ScheduleReviewStatus::Approved)
        ->and(collect($trip['review_log'])->last()['note'])->toBe('อนุมัติตารางจัดรถเรียบร้อย');

    $this->get(route('approver', ['tab' => 'history']))->assertSee('อนุมัติตารางจัดรถเรียบร้อย');
});
