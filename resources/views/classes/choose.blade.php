@extends('layouts.app')

@section('title', $title)

@section('content')
<div class="space-y-6">
    <x-page-header :title="$title" :subtitle="$subtitle" />

    @if ($hasClasses)
        <div class="relative z-30 flex flex-wrap items-center gap-2 border-b border-[#2e2e2e] pb-3">
            <x-class-picker :page="$page" />
        </div>
        <p class="rounded-xl border border-[#2e2e2e] bg-[#171717] px-5 py-10 text-center text-sm text-[#888888]">Pick a class above to open its {{ mb_strtolower($title) }}.</p>
    @else
        <div class="rounded-xl border border-[#2e2e2e] bg-[#171717] px-5 py-10 text-center">
            <p class="text-sm text-[#888888]">You have no classes yet. {{ $title }} opens here once you create one.</p>
            <a href="{{ route('classes.create') }}" class="ui-btn ui-btn-primary mt-4">Create class</a>
        </div>
    @endif
</div>
@endsection
