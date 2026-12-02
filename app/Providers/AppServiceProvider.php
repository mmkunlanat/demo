<?php

namespace App\Providers;

use App\Contracts\BookingRequestStore;
use App\Contracts\BookingSettingsStore;
use App\Contracts\DriverStore;
use App\Contracts\QuickKeywordStore;
use App\Contracts\ScheduleSheetStore;
use App\Contracts\StaffDirectory;
use App\Contracts\VehicleStore;
use App\Enums\UserRole;
use App\Models\User;
use App\Services\ApproverScope;
use App\Services\CentralUserProvider;
use App\Services\SessionBookingRequestStore;
use App\Services\SessionBookingSettingsStore;
use App\Services\SessionDriverStore;
use App\Services\SessionQuickKeywordStore;
use App\Services\SessionScheduleSheetStore;
use App\Services\SessionStaffDirectory;
use App\Services\SessionVehicleStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Session-backed mock stores. Swap these for Eloquent implementations
        // once the database tables exist; the pages only depend on the contracts.
        $this->app->bind(BookingRequestStore::class, SessionBookingRequestStore::class);
        $this->app->bind(VehicleStore::class, SessionVehicleStore::class);
        $this->app->bind(DriverStore::class, SessionDriverStore::class);
        $this->app->bind(StaffDirectory::class, SessionStaffDirectory::class);
        $this->app->bind(BookingSettingsStore::class, SessionBookingSettingsStore::class);
        $this->app->bind(QuickKeywordStore::class, SessionQuickKeywordStore::class);
        $this->app->bind(ScheduleSheetStore::class, SessionScheduleSheetStore::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureGates();

        Auth::provider('central', fn ($app, array $config): CentralUserProvider => new CentralUserProvider($app['hash'], $config['model']));
    }

    /**
     * Define the role checks for the booking system.
     *
     * Roles come from the mock staff directory (matched by email) until they are stored in the database.
     */
    protected function configureGates(): void
    {
        Gate::define('approve-booking-requests', fn (User $user): bool => app(ApproverScope::class)->isApprover($user));

        Gate::define('review-vehicle-schedules', function (User $user): bool {
            $member = app(StaffDirectory::class)->findByEmail($user->email);

            return $member !== null && $member['is_active'] && in_array(UserRole::AdminLead, $member['roles'], true);
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
