@props([
    'contract',
    // The service contract prints its own probation sentence (the old three
    // months when the contract carries no days); the others print one only
    // when a hire's accepted offer set it. A trial contract is the probation
    // itself and passes false.
    'probation' => true,
])

@php
    /*
     * What a hire's accepted offer said beyond the contract's own columns
     * (RecruitmentHiringConversionService::contractAttributes): the probation
     * days and HR's other terms. A contract HR typed in has neither, so this
     * prints nothing for it.
     */
    $days = $probation ? (int) $contract->probation_days : 0;
    $otherTerms = trim((string) $contract->other_terms);
@endphp

@if ($days > 0)
    <x-hr::contract-legal.dual class="mt-1"
        :en="'The first <strong>'.$days.' days</strong> are considered a probation period for the second party, in which the first party has the right to terminate the contract and not proceed with the second party.'"
        :ar="'ويعتبر أول <strong>'.$days.' '.($days >= 3 && $days <= 10 ? 'أيام' : 'يومًا').'</strong> فترة تجريبية للفريق الثاني، يحق فيها للفريق الأول إنهاء العقد وعدم الاستمرار مع الفريق الثاني.'" />
@endif

@if ($otherTerms !== '')
    <x-hr::contract-legal.dual class="mt-1"
        :en="'Other terms: '.e($otherTerms)"
        :ar="'شروط أخرى: '.e($otherTerms)" />
@endif
