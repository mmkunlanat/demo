<?php

namespace App\Services;

use App\Contracts\BookingRequestStore;
use App\Contracts\StaffDirectory;
use App\Enums\BookingStatus;
use App\Enums\UserRole;
use App\Models\User;

/**
 * Which booking requests a department head (approver) may see and decide.
 *
 * An approver decides only the requests made for their own department. People
 * without an active approver role, or without a department, decide nothing.
 *
 * @phpstan-import-type BookingRequest from BookingRequestStore
 */
class ApproverScope
{
    public function __construct(
        protected BookingRequestStore $bookingRequests,
        protected StaffDirectory $staff,
    ) {}

    /**
     * Determine whether the user is an active approver.
     */
    public function isApprover(User $user): bool
    {
        $member = $user->email === null ? null : $this->staff->findByEmail($user->email);

        return $member !== null && $member['is_active'] && in_array(UserRole::Approver, $member['roles'], true);
    }

    /**
     * The department whose requests the user approves, or null when they approve none.
     */
    public function departmentOf(User $user): ?string
    {
        return $this->isApprover($user) ? $this->staff->departmentOf($user) : null;
    }

    /**
     * Every request made for the approver's department, newest first.
     *
     * @return list<BookingRequest>
     */
    public function requestsFor(User $user): array
    {
        $department = $this->departmentOf($user);

        if ($department === null) {
            return [];
        }

        return array_values(array_filter(
            $this->bookingRequests->all(),
            fn (array $bookingRequest): bool => $bookingRequest['requester_department'] === $department,
        ));
    }

    /**
     * The approver's department requests still waiting for their decision.
     *
     * @return list<BookingRequest>
     */
    public function pendingFor(User $user): array
    {
        return array_values(array_filter(
            $this->requestsFor($user),
            fn (array $bookingRequest): bool => $bookingRequest['status'] === BookingStatus::Pending,
        ));
    }

    /**
     * Determine whether the user may decide this request.
     *
     * @param  BookingRequest  $bookingRequest
     */
    public function canDecide(User $user, array $bookingRequest): bool
    {
        $department = $this->departmentOf($user);

        return $department !== null && $bookingRequest['requester_department'] === $department;
    }
}
