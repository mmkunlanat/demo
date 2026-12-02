<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Mock Master Data
    |--------------------------------------------------------------------------
    |
    | Seed data for the session-backed mock stores used before the database
    | tables exist. Each visitor's session starts from these records and can
    | then add, edit and delete them on the admin pages.
    |
    */

    'vehicles' => [
        ['id' => 'VH-001', 'plate' => 'ขค 5678', 'model' => 'Honda City', 'type' => 'sedan', 'seats' => 4, 'status' => 'available', 'notes' => null],
        ['id' => 'VH-002', 'plate' => 'กข 1234', 'model' => 'Toyota Fortuner', 'type' => 'suv', 'seats' => 6, 'status' => 'available', 'notes' => null],
        ['id' => 'VH-003', 'plate' => 'ฮข 4821', 'model' => 'Toyota Commuter', 'type' => 'van', 'seats' => 12, 'status' => 'available', 'notes' => null],
        ['id' => 'VH-004', 'plate' => 'งจ 9012', 'model' => 'Hyundai H-1', 'type' => 'van', 'seats' => 10, 'status' => 'available', 'notes' => null],
        ['id' => 'VH-005', 'plate' => 'ทต 3456', 'model' => 'Isuzu D-Max', 'type' => 'pickup', 'seats' => 2, 'status' => 'maintenance', 'notes' => 'เปลี่ยนยางตามรอบ คาดว่าเสร็จภายในสัปดาห์นี้'],
    ],

    'drivers' => [
        ['id' => 'DR-001', 'name' => 'สมชาย ใจดี', 'phone' => '081-234-5678', 'license_number' => '64001234', 'status' => 'available', 'notes' => null],
        ['id' => 'DR-002', 'name' => 'ประเสริฐ วงศ์ดี', 'phone' => '082-345-6789', 'license_number' => '63005678', 'status' => 'available', 'notes' => null],
        ['id' => 'DR-003', 'name' => 'อนุชา แก้วมณี', 'phone' => '083-456-7890', 'license_number' => '65009012', 'status' => 'available', 'notes' => null],
        ['id' => 'DR-004', 'name' => 'ธีระ บุญมา', 'phone' => '084-567-8901', 'license_number' => '62003456', 'status' => 'available', 'notes' => null],
        ['id' => 'DR-005', 'name' => 'บุญส่ง ทองดี', 'phone' => '085-678-9012', 'license_number' => '61007890', 'status' => 'on_leave', 'notes' => 'ลาพักร้อนถึงสิ้นเดือน'],
    ],

    /*
    | Where the staff list comes from: "central" reads the employees in the
    | read-only central identity database (central_id); "mock" uses the
    | sample staff below. Roles are always kept by this application.
    */
    'staff_source' => env('BOOKING_STAFF_SOURCE', 'central'),

    /*
    | The signed-in user is added to the directory with every role,
    | so the admin pages always show the current account.
    */
    'staff' => [
        ['id' => 'US-002', 'name' => 'สมหญิง รักงาน', 'email' => 'somying@example.com', 'department' => 'ฝ่ายขาย', 'roles' => ['booker'], 'is_active' => true],
        ['id' => 'US-003', 'name' => 'วิชัย มั่นคง', 'email' => 'wichai@example.com', 'department' => 'ฝ่ายวิศวกรรม', 'roles' => ['booker'], 'is_active' => true],
        ['id' => 'US-004', 'name' => 'นภา ศรีสุข', 'email' => 'napa@example.com', 'department' => 'ฝ่ายบุคคล', 'roles' => ['booker'], 'is_active' => true],
        ['id' => 'US-005', 'name' => 'มานพ ผู้จัดการ', 'email' => 'manop@example.com', 'department' => 'ฝ่ายบริหาร', 'roles' => ['approver', 'booker'], 'is_active' => true],
        ['id' => 'US-006', 'name' => 'สมชาย ใจดี', 'email' => 'somchai@example.com', 'department' => 'ฝ่ายยานพาหนะ', 'roles' => ['driver'], 'is_active' => true],
        ['id' => 'US-007', 'name' => 'ปรีชา เกษียณแล้ว', 'email' => 'preecha@example.com', 'department' => 'ฝ่ายขาย', 'roles' => ['booker'], 'is_active' => false],
        ['id' => 'US-008', 'name' => 'อรทัย จัดรถ', 'email' => 'orathai@example.com', 'department' => 'ฝ่ายธุรการ', 'roles' => ['admin'], 'is_active' => true],
        ['id' => 'US-009', 'name' => 'ศิริพร หัวหน้าแอดมิน', 'email' => 'siriporn@example.com', 'department' => 'ฝ่ายธุรการ', 'roles' => ['admin_lead', 'admin'], 'is_active' => true],
    ],

    /*
    |--------------------------------------------------------------------------
    | Default Settings & Booking Rules
    |--------------------------------------------------------------------------
    */

    'settings' => [
        'organisation_name' => 'บริษัทตัวอย่าง จำกัด',
        'default_origin' => 'สำนักงานใหญ่',
        'max_passengers' => 50,
        'service_starts_at' => '05:00',
        'service_ends_at' => '22:00',
        'allow_same_day_booking' => true,
        'due_soon_days' => 2,
    ],

];
