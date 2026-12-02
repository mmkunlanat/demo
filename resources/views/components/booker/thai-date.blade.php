@props([
    'date',
    'format' => 'j M',
])

{{-- Formats a date with the Buddhist-era year when the locale is Thai, e.g. "26 พ.ย. 2569". --}}
@php
    $parsedDate = \Illuminate\Support\Facades\Date::parse($date);
    $displayYear = app()->getLocale() === 'th' ? $parsedDate->year + 543 : $parsedDate->year;
@endphp

<span {{ $attributes }}>{{ $parsedDate->translatedFormat($format) }} {{ $displayYear }}</span>
