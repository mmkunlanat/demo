<?php

namespace Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Schema;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createCentralIdentitySchema();
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }

    /**
     * Tests point the read-only central_id connection at an in-memory SQLite database.
     * Build the users and employees tables there, shaped like the real central_id ones.
     */
    protected function createCentralIdentitySchema(): void
    {
        if (config('database.connections.central_id.driver') !== 'sqlite') {
            return;
        }

        $schema = Schema::connection('central_id');

        if ($schema->hasTable('users')) {
            return;
        }

        $schema->create('users', function (Blueprint $table): void {
            $table->id();
            $table->uuid()->unique();
            $table->string('username', 50)->unique();
            $table->string('email')->nullable()->unique();
            $table->string('password');
            $table->string('status')->default('active');
            $table->boolean('is_admin')->default(false);
            $table->boolean('must_change_password')->default(false);
            $table->timestamp('password_changed_at')->nullable();
            $table->timestamp('password_expires_at')->nullable();
            $table->string('two_factor_method')->default('none');
            $table->text('two_factor_secret')->nullable();
            $table->unsignedTinyInteger('failed_attempts')->default(0);
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        $schema->create('employees', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id');
            $table->foreignId('company_id');
            $table->string('employee_code', 20);
            $table->string('fingerprint_code', 20)->nullable();
            $table->string('title')->nullable();
            $table->string('first_name');
            $table->string('last_name');
            $table->string('nickname')->nullable();
            $table->string('gender')->nullable();
            $table->date('birth_date')->nullable();
            $table->string('mobile')->nullable();
            $table->string('department')->nullable();
            $table->string('division')->nullable();
            $table->string('position')->nullable();
            $table->string('branch')->nullable();
            $table->string('level')->nullable();
            $table->string('employee_type')->nullable();
            $table->string('type_group')->nullable();
            $table->boolean('has_ot')->default(false);
            $table->string('shift_codes', 60)->nullable();
            $table->boolean('can_rotate_shift')->default(false);
            $table->date('effective_date')->nullable();
            $table->timestamp('resigned_at')->nullable();
            $table->timestamps();
        });
    }
}
