@extends('layouts.app')

@section('title', 'Reports · '.$class->name)

@use('App\Support\ClassReport')
@use('App\Support\DisplayTime')

@php
    $hints = [
        'performance' => 'Averages, submissions and passes for each lab and each student.',
        'grades' => "Every student's grade on every lab, and the regrades with their reasons.",
        'proctoring' => 'Integrity flags by type, lab and student, attempts stopped and points deducted.',
    ];
    $chosen = old('sections', session()->hasOldInput() ? [] : array_keys(ClassReport::SECTIONS));
    $today = DisplayTime::in(now())->format('Y-m-d');
@endphp

@section('content')
<div class="space-y-6">
    <x-page-header :back="route('classes.show', $class->id)" :back-label="$class->name" title="Reports"
                   subtitle="Download this class's results as a PDF to print, file or share." />

    <div class="relative z-30 flex flex-wrap items-center gap-2 border-b border-[#2e2e2e] pb-3">
        <x-class-picker page="classes.report" :current="$class" />
    </div>

    <form method="GET" action="{{ route('classes.report.download', $class->id) }}" class="ui-card max-w-2xl p-5 sm:p-6 space-y-6">
        <fieldset>
            <legend class="ui-label">Include</legend>
            <div class="mt-2 space-y-3">
                @foreach (ClassReport::SECTIONS as $key => $label)
                    <label for="section-{{ $key }}" class="flex items-start gap-3 cursor-pointer">
                        <input type="checkbox" name="sections[]" id="section-{{ $key }}" value="{{ $key }}" class="cc-checkbox mt-0.5 shrink-0"
                               aria-describedby="section-{{ $key }}-hint" @checked(in_array($key, (array) $chosen, true))>
                        <span>
                            <span class="block text-sm text-[#ededed]">{{ $label }}</span>
                            <span id="section-{{ $key }}-hint" class="block text-xs text-[#888888]">{{ $hints[$key] }}</span>
                        </span>
                    </label>
                @endforeach
            </div>
            @if ($errors->has('sections') || $errors->has('sections.*'))
                <p class="ui-error" role="alert">{{ $errors->first('sections') ?: $errors->first('sections.*') }}</p>
            @endif
        </fieldset>

        <fieldset>
            <legend class="ui-label">Dates <span class="ui-optional">(optional)</span></legend>
            <div class="mt-2 grid grid-cols-1 sm:grid-cols-2 gap-4">
                @foreach (['from' => 'From', 'to' => 'To'] as $name => $label)
                    <div>
                        <label for="{{ $name }}" class="block text-xs text-[#888888] mb-1">{{ $label }}</label>
                        <input type="date" name="{{ $name }}" id="{{ $name }}" value="{{ old($name) }}" max="{{ $today }}" class="ui-input"
                               aria-describedby="dates-hint" @error($name) aria-invalid="true" @enderror>
                        @error($name) <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                @endforeach
            </div>
            <p id="dates-hint" class="ui-hint">Leave both empty for the whole class. With dates, the report covers attempts started and flags raised on those days ({{ DisplayTime::zone() ?? 'UTC' }} time), and leaves out certificate results, which span every lab.</p>
        </fieldset>

        <div class="flex flex-wrap items-center gap-3">
            <button type="submit" class="ui-btn ui-btn-primary">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v11m0 0l-4-4m4 4l4-4M5 20h14"/></svg>
                Download PDF
            </button>
            <span class="text-xs text-[#888888]">Need a spreadsheet? Use Export to Excel in the <a href="{{ route('classes.gradebook', $class->id) }}" class="underline underline-offset-2 hover:text-[#ededed]">gradebook</a>.</span>
        </div>
    </form>
</div>
@endsection
