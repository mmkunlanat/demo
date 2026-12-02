<?php

use App\Contracts\BookingRequestStore;
use App\Enums\BookingStatus;
use App\Livewire\ScheduleDispatchList;
use Flux\Flux;
use Livewire\Attributes\Title;

new #[Title('All booking requests')] class extends ScheduleDispatchList {
    public string $cancellationReason = '';

    /**
     * Ask for confirmation before marking an approved trip as completed.
     */
    public function startCompletion(string $id): void
    {
        abort_unless($this->selectBookingRequestOrFail($id)['status'] === BookingStatus::Approved, 403);

        Flux::modal('confirm-completion')->show();
    }

    /**
     * Mark the selected approved trip as completed.
     */
    public function completeBookingRequest(): void
    {
        $bookingRequest = $this->selectedBookingRequestOrFail();

        abort_unless($bookingRequest['status'] === BookingStatus::Approved, 403);

        app(BookingRequestStore::class)->complete($bookingRequest['id']);

        $this->refreshBookingRequests();

        Flux::modal('confirm-completion')->close();
        Flux::toast(variant: 'success', text: __('Request :id marked as completed.', ['id' => $bookingRequest['id']]));
    }

    /**
     * Ask for confirmation before cancelling a request.
     */
    public function startCancellation(string $id): void
    {
        abort_unless($this->selectBookingRequestOrFail($id)['status']->isCancellable(), 403);

        $this->cancellationReason = '';
        $this->resetErrorBag();

        Flux::modal('confirm-cancellation')->show();
    }

    /**
     * Cancel the selected request with a required reason.
     */
    public function cancelBookingRequest(): void
    {
        $bookingRequest = $this->selectedBookingRequestOrFail();

        abort_unless($bookingRequest['status']->isCancellable(), 403);

        $this->validate(
            ['cancellationReason' => ['required', 'string', 'max:255']],
            attributes: ['cancellationReason' => __('reason')],
        );

        app(BookingRequestStore::class)->cancel($bookingRequest['id'], trim($this->cancellationReason));

        $this->refreshBookingRequests();

        Flux::modal('confirm-cancellation')->close();
        Flux::toast(variant: 'warning', text: __('Request :id cancelled.', ['id' => $bookingRequest['id']]));
    }
}; ?>

<x-pages::admin.layout :heading="__('All booking requests')" :subheading="__('Every request in the organisation, with its full history. Plan trips on the vehicle schedule page.')">
    <x-booking-status-summary
        :status-counts="$this->statusCounts"
        :status-filter="$statusFilter"
        :statuses="[BookingStatus::Pending, BookingStatus::Approved, BookingStatus::Completed]"
    />

    <flux:card>
        <div class="mb-4 flex justify-end">
            <flux:text class="text-sm" data-test="result-count">
                {{ __('Showing :count of :total requests', ['count' => count($this->filteredBookingRequests), 'total' => $this->statusCounts['']]) }}
            </flux:text>
        </div>

        <x-booking-request-filters
            class="mb-4"
            :status-counts="$this->statusCounts"
            :date-from="$dateFrom"
            :date-to="$dateTo"
            :has-invalid-date-range="$this->hasInvalidDateRange"
            :has-active-filters="$this->hasActiveFilters"
            :search-placeholder="__('Search by reference, requester, place or purpose')"
        />

        @if (count($this->filteredBookingRequests) === 0)
            <div class="flex flex-col items-center gap-3 rounded-xl border border-dashed border-zinc-300 px-6 py-12 text-center dark:border-zinc-600">
                <flux:icon.inbox class="size-10 text-zinc-400" />
                <flux:heading>{{ __('No requests found') }}</flux:heading>
                @if ($this->hasActiveFilters)
                    <flux:button size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</flux:button>
                @endif
            </div>
        @else
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Reference') }}</flux:table.column>
                    <flux:table.column>{{ __('Requester') }}</flux:table.column>
                    <flux:table.column>{{ __('Trip') }}</flux:table.column>
                    <flux:table.column>{{ __('Date & time') }}</flux:table.column>
                    <flux:table.column>{{ __('Vehicle & driver') }}</flux:table.column>
                    <flux:table.column>{{ __('Status') }}</flux:table.column>
                    <flux:table.column></flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->filteredBookingRequests as $bookingRequest)
                        @php($status = $bookingRequest['status'])
                        <flux:table.row :key="$bookingRequest['id']">
                            <flux:table.cell class="font-mono text-xs">{{ $bookingRequest['id'] }}</flux:table.cell>
                            <flux:table.cell>
                                <div class="font-medium text-zinc-800 dark:text-white">{{ $bookingRequest['requester_name'] }}</div>
                                <div class="text-xs text-zinc-500">{{ $bookingRequest['requester_department'] ?? '—' }}</div>
                            </flux:table.cell>
                            <flux:table.cell>
                                <div class="font-medium text-zinc-800 dark:text-white">{{ $bookingRequest['origin'] }} → {{ $bookingRequest['destination'] }}</div>
                                <div class="text-xs text-zinc-500">{{ trans_choice(':count passenger|:count passengers', $bookingRequest['passengers']) }}</div>
                            </flux:table.cell>
                            <flux:table.cell class="whitespace-nowrap">
                                <x-travel-date :date="$bookingRequest['travel_date']" class="block" />
                                <div class="font-mono text-xs text-zinc-500">
                                    {{ $bookingRequest['departure_time'] }}{{ $bookingRequest['return_time'] ? ' – '.$bookingRequest['return_time'] : '' }}
                                </div>
                            </flux:table.cell>
                            <flux:table.cell>
                                @if ($bookingRequest['vehicle'])
                                    <div class="text-zinc-800 dark:text-white">{{ $bookingRequest['vehicle'] }}</div>
                                    <div class="text-xs text-zinc-500">{{ $bookingRequest['driver'] }}</div>
                                @else
                                    <span class="text-xs text-zinc-500">{{ __('Not assigned') }}</span>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                <div class="flex flex-col items-start gap-1">
                                    <flux:badge size="sm" :color="$status->color()" :icon="$status->icon()" inset="top bottom">{{ $status->label() }}</flux:badge>
                                    @if ($status === BookingStatus::Approved && ($review = $bookingRequest['schedule_review']))
                                        <flux:badge size="sm" :color="$review->color()" :icon="$review->icon()" inset="top bottom" data-test="review-{{ $bookingRequest['id'] }}">{{ $review->label() }}</flux:badge>
                                    @endif
                                </div>
                            </flux:table.cell>
                            <flux:table.cell align="end">
                                <flux:dropdown position="bottom" align="end">
                                    <flux:button size="sm" variant="ghost" icon="ellipsis-horizontal" inset="top bottom" :aria-label="__('Actions for :id', ['id' => $bookingRequest['id']])" />
                                    <flux:menu>
                                        <flux:menu.item icon="eye" wire:click="showBookingRequest('{{ $bookingRequest['id'] }}')">{{ __('View details') }}</flux:menu.item>
                                        @if (in_array($status, [BookingStatus::Pending, BookingStatus::Approved], true))
                                            <flux:menu.item icon="truck" wire:click="startDispatch('{{ $bookingRequest['id'] }}')">
                                                {{ $status === BookingStatus::Approved ? __('Reassign vehicle & driver') : __('Assign vehicle & driver') }}
                                            </flux:menu.item>
                                        @endif
                                        @if ($this->canSubmitSchedule($bookingRequest))
                                            <flux:menu.item icon="paper-airplane" wire:click="startScheduleSubmission('{{ $bookingRequest['id'] }}')">{{ __('Send schedule to Head of Admin') }}</flux:menu.item>
                                        @endif
                                        @if ($status === BookingStatus::Approved)
                                            <flux:menu.item icon="flag" wire:click="startCompletion('{{ $bookingRequest['id'] }}')">{{ __('Mark as completed') }}</flux:menu.item>
                                        @endif
                                        @if ($status === BookingStatus::Pending)
                                            <flux:menu.item icon="hand-thumb-down" wire:click="startRejection('{{ $bookingRequest['id'] }}')">{{ __('Reject') }}</flux:menu.item>
                                        @endif
                                        @if ($status->isCancellable())
                                            <flux:menu.separator />
                                            <flux:menu.item icon="x-mark" variant="danger" wire:click="startCancellation('{{ $bookingRequest['id'] }}')">{{ __('Cancel request') }}</flux:menu.item>
                                        @endif
                                    </flux:menu>
                                </flux:dropdown>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @endif
    </flux:card>

    {{-- Request detail --}}
    <flux:modal name="booking-request-detail" wire:close="closeBookingRequest" class="w-full max-w-2xl">
        @if ($selectedRequest = $this->selectedBookingRequest)
            <div class="space-y-6">
                <div class="flex flex-wrap items-start justify-between gap-3 pe-8">
                    <div>
                        <flux:text class="font-mono text-xs">{{ $selectedRequest['id'] }}</flux:text>
                        <flux:heading size="lg">{{ $selectedRequest['origin'] }} → {{ $selectedRequest['destination'] }}</flux:heading>
                    </div>
                    <flux:badge :color="$selectedRequest['status']->color()" :icon="$selectedRequest['status']->icon()">{{ $selectedRequest['status']->label() }}</flux:badge>
                </div>

                <x-schedule-review-panel :booking-request="$selectedRequest" />

                <x-booking-request-details :booking-request="$selectedRequest" show-requester />

                <div class="flex flex-wrap justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Close') }}</flux:button>
                    </flux:modal.close>
                    @if (in_array($selectedRequest['status'], [BookingStatus::Pending, BookingStatus::Approved], true))
                        <flux:button icon="truck" wire:click="startDispatch('{{ $selectedRequest['id'] }}')">{{ __('Assign vehicle & driver') }}</flux:button>
                    @endif
                    @if ($this->canSubmitSchedule($selectedRequest))
                        <flux:button variant="primary" icon="paper-airplane" wire:click="startScheduleSubmission('{{ $selectedRequest['id'] }}')">{{ __('Send schedule to Head of Admin') }}</flux:button>
                    @endif
                </div>
            </div>
        @endif
    </flux:modal>

    {{-- Dispatch: vehicle, driver and 24-hour times --}}
    <x-admin.dispatch-modal :booking-request="$this->selectedBookingRequest" :vehicles="$this->assignableVehicles" :drivers="$this->assignableDrivers" />

    {{-- Send schedule(s) to the Head of Admin --}}
    <x-admin.submit-schedule-modal :schedules="$isSubmittingAllSchedules ? $this->draftSchedules : array_filter([$this->selectedBookingRequest])" />

    {{-- Confirm rejection --}}
    <flux:modal name="confirm-rejection" class="w-full max-w-md">
        <form wire:submit="rejectBookingRequest" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Reject request :id?', ['id' => $selectedId]) }}</flux:heading>
                <flux:text class="mt-1">{{ __('The booker will see your reason on their booking page.') }}</flux:text>
            </div>
            <flux:textarea wire:model="rejectionReason" :label="__('Reason')" rows="3" />
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Back') }}</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="danger">{{ __('Reject') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    {{-- Confirm completion --}}
    <flux:modal name="confirm-completion" class="w-full max-w-md">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Mark :id as completed?', ['id' => $selectedId]) }}</flux:heading>
                <flux:text class="mt-1">{{ __('Use this once the trip has taken place. Completed trips appear in reports.') }}</flux:text>
            </div>
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Back') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" wire:click="completeBookingRequest" data-test="confirm-complete-button">{{ __('Mark as completed') }}</flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- Confirm cancellation --}}
    <flux:modal name="confirm-cancellation" class="w-full max-w-md">
        <form wire:submit="cancelBookingRequest" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Cancel request :id?', ['id' => $selectedId]) }}</flux:heading>
                <flux:text class="mt-1">{{ __('The booker will see your reason. This cannot be undone.') }}</flux:text>
            </div>
            <flux:textarea wire:model="cancellationReason" :label="__('Reason')" rows="2" />
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Keep request') }}</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="danger">{{ __('Cancel request') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</x-pages::admin.layout>
