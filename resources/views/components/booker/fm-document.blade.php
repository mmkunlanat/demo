@props([
    'bookingRequest',
])

{{--
    A booking request laid out as the company's A4 "ใบขออนุมัติการใช้รถ" (FM) form.
    Styles live in resources/css/fm-document.css; every class is prefixed with "fm-".
--}}
@php
    use App\Enums\BookingStatus;
    use Illuminate\Support\Facades\Date;

    $status = $bookingRequest['status'];
    $travelDate = Date::parse($bookingRequest['travel_date']);
    $submittedAt = Date::parse($bookingRequest['created_at']);
    $isThai = app()->getLocale() === 'th';
    $unsignedLine = str_repeat('.', 40);

    $tripRows = array_map(fn (array $stop): array => [
        'detail' => $stop['detail'],
        'time' => $stop['time'],
        'passengers' => $stop['passengers'],
        'place' => $stop['place'],
    ], $bookingRequest['stops'] ?? []);

    // Requests made before mission rows existed: one outward row and, if set, the return.
    if ($tripRows === []) {
        $tripRows[] = [
            'detail' => $bookingRequest['purpose'],
            'time' => $bookingRequest['departure_time'],
            'passengers' => $bookingRequest['passengers'],
            'place' => $bookingRequest['origin'].' → '.$bookingRequest['destination'],
        ];

        if ($bookingRequest['return_time']) {
            $tripRows[] = [
                'detail' => __('Return trip'),
                'time' => $bookingRequest['return_time'],
                'passengers' => $bookingRequest['passengers'],
                'place' => $bookingRequest['destination'].' → '.$bookingRequest['origin'],
            ];
        }
    }
@endphp

<article {{ $attributes->class('fm-sheet') }} aria-label="{{ __('Vehicle request approval form') }} {{ $bookingRequest['id'] }}">
    <header class="fm-head">
        <p class="fm-submitted">
            {{ __('Booking date') }}
            <span class="fm-field fm-field--strong">
                <x-booker.thai-date :date="($bookingRequest['booking_date'] ?? null) ?: $bookingRequest['created_at']" />
                ({{ __('time :time', ['time' => $submittedAt->format('H:i')]) }})
            </span>
        </p>
        <h2 class="fm-title">{{ __('Vehicle request approval form') }}</h2>
    </header>

    <div class="fm-line">
        <span class="fm-label">{{ __('Department/Section') }}</span>
        <span class="fm-field fm-grow">{{ $bookingRequest['requester_department'] ?? '-' }}</span>
        <span class="fm-label">{{ __('Vehicle requested') }}</span>
        <span class="fm-field fm-grow">{{ $bookingRequest['vehicle'] ?? '-' }}</span>
        <span class="fm-label">{{ __('Vehicle driver') }}</span>
        <span class="fm-field fm-grow">{{ $bookingRequest['driver'] ?? (($bookingRequest['preferred_driver'] ?? null) ?: '-') }}</span>
    </div>

    @if (($bookingRequest['related_departments'] ?? []) !== [])
        <div class="fm-line" data-test="fm-related-departments">
            <span class="fm-label">{{ __('Related departments') }}</span>
            <span class="fm-field fm-grow">{{ implode(', ', $bookingRequest['related_departments']) }}</span>
        </div>
    @endif

    <div class="fm-line">
        <span class="fm-label">{{ __('Date of use') }}</span>
        <span class="fm-field fm-short">{{ $travelDate->day }}</span>
        <span class="fm-label">{{ __('Month') }}</span>
        <span class="fm-field fm-medium">{{ $travelDate->translatedFormat('F') }}</span>
        <span class="fm-label">{{ $isThai ? 'พ.ศ.' : __('Year') }}</span>
        <span class="fm-field fm-short">{{ $isThai ? $travelDate->year + 543 : $travelDate->year }}</span>
        <span class="fm-spacer"></span>
        <span class="fm-label">{{ __('From time') }}</span>
        <span class="fm-field fm-short">{{ $bookingRequest['departure_time'] }}</span>
        <span class="fm-label">{{ __('hrs. to') }}</span>
        <span class="fm-field fm-short">{{ $bookingRequest['return_time'] ?? '-' }}</span>
        <span class="fm-label">{{ __('hrs.') }}</span>
    </div>

    <table class="fm-table fm-trip-table">
        <colgroup>
            <col style="width: 9%">
            <col style="width: 41%">
            <col style="width: 19%">
            <col style="width: 31%">
        </colgroup>
        <thead>
            <tr>
                <th scope="col">{{ __('No.') }}</th>
                <th scope="col">{{ __('Details') }}</th>
                <th scope="col">{{ __('Time / people') }}</th>
                <th scope="col">{{ __('Place') }}</th>
            </tr>
        </thead>
        <tbody>
            @for ($index = 0; $index < 6; $index++)
                @php
                    $tripRow = $tripRows[$index] ?? null;
                @endphp
                <tr wire:key="fm-row-{{ $bookingRequest['id'] }}-{{ $index }}">
                    <th scope="row">{{ $index + 1 }}.)</th>
                    <td>{{ $tripRow['detail'] ?? '' }}</td>
                    <td class="fm-center">
                        @if ($tripRow && $tripRow['time'])
                            {{ __(':time hrs. / :count people', ['time' => $tripRow['time'], 'count' => $tripRow['passengers']]) }}
                        @elseif ($tripRow)
                            {{ __(':count people', ['count' => $tripRow['passengers']]) }}
                        @endif
                    </td>
                    <td>{{ $tripRow['place'] ?? '' }}</td>
                </tr>
            @endfor
        </tbody>
    </table>

    <div class="fm-line fm-notes">
        <span class="fm-label fm-label--strong">{{ __('Notes (other / passengers)') }}</span>
        <span class="fm-field fm-grow fm-left">{{ $bookingRequest['notes'] ?? '' }}</span>
    </div>

    <table class="fm-table fm-signatures">
        <thead>
            <tr>
                <th scope="colgroup" colspan="2">{{ __('Requesting unit') }}</th>
                <th scope="col">{{ __('Office department') }}</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>
                    <p class="fm-sign-label">{{ __('Signature of requester') }}</p>
                    <p class="fm-sign-name">{{ $bookingRequest['requester_name'] }}</p>
                    <p class="fm-sign-caption">({{ $bookingRequest['requester_name'] }})</p>
                </td>
                <td>
                    <p class="fm-sign-label">{{ __('Signature of approver') }}</p>
                    @if ($status === BookingStatus::Rejected)
                        <p class="fm-sign-name fm-sign-name--rejected">{{ $status->label() }}</p>
                    @elseif ($status === BookingStatus::Pending || ! $bookingRequest['approver_name'])
                        <p class="fm-sign-name">{{ $unsignedLine }}</p>
                    @else
                        <p class="fm-sign-name">{{ $bookingRequest['approver_name'] }}</p>
                    @endif
                    <p class="fm-sign-caption">({{ $status === BookingStatus::Pending ? $unsignedLine : ($bookingRequest['approver_name'] ?? $unsignedLine) }})</p>
                </td>
                <td>
                    <p class="fm-sign-label">{{ __('Signature of vehicle dispatcher') }}</p>
                    <p class="fm-sign-name">{{ $unsignedLine }}</p>
                    <p class="fm-sign-caption">({{ $unsignedLine }})</p>
                </td>
            </tr>
        </tbody>
    </table>

    <footer class="fm-footnote">
        {{ __('Note: please fill in every detail and submit the') }}
        <u>"{{ __('Vehicle request approval form') }}"</u>
        {{ __('by :time.', ['time' => '15.00']) }}
    </footer>
</article>
