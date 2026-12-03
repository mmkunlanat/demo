<?php

use App\Contracts\StaffDirectory;
use App\Models\User;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

test('the main menu shows the four pages under their organisation names', function () {
    $this->get(route('booker'))
        ->assertOk()
        ->assertSeeInOrder(['จองรถ (Booker)', 'คนขับรถ (Driver)', 'ผู้อนุมัติ (Approver)', 'แอดมิน (Admin)'])
        ->assertSee([route('booker'), route('driver'), route('approver')]);
});

test('the admin menu opens the vehicle schedule spreadsheet, which is part of the admin area', function () {
    $html = $this->get(route('booker'))->assertOk()->getContent();

    expect($html)->toMatch('/<a[^>]*href="'.preg_quote(route('approver.schedules'), '/').'"[^>]*data-test="nav-admin"/');

    $this->get(route('admin.schedule'))
        ->assertOk()
        ->assertSee([route('approver.schedules'), 'ตารางจัดรถ (Spreadsheet)']);

    $this->get(route('approver.schedules'))
        ->assertOk()
        ->assertSeeHtml('data-test="nav-admin"');
});

test('people who may not use the spreadsheet are sent to the admin schedule instead', function () {
    $staff = app(StaffDirectory::class);
    $member = $staff->find('US-001');
    $staff->update('US-001', [...$member, 'roles' => ['approver', 'admin'], 'is_active' => true]);

    $html = $this->get(route('booker'))->assertOk()->getContent();

    expect($html)
        ->toMatch('/<a[^>]*href="'.preg_quote(route('admin.schedule'), '/').'"[^>]*data-test="nav-admin"/')
        ->not->toContain(route('approver.schedules'));
});
