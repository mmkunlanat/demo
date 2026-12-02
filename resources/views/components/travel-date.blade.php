@props([
    'date',
])

{{-- Formats a Y-m-d date for display, using the Buddhist-era year when the locale is Thai. --}}
@php
    $travelDate = \Illuminate\Support\Facades\Date::parse($date);
    $displayYear = app()->getLocale() === 'th' ? $travelDate->year + 543 : $travelDate->year;
@endphp

<span {{ $attributes }}>{{ $travelDate->translatedFormat('D j M') }} {{ $displayYear }}</span>
