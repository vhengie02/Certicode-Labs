{{--
    Dropdown that opens the same page for another class the user manages.

    page: route name taking a class_id, such as classes.gradebook
    current: the class now open, or null when none is chosen yet
--}}
@props(['page', 'current' => null])
@php
    // Running classes first, then newest first
    $classes = auth()->user()->manageableClasses()
        ->latest()
        ->latest('id')
        ->get(['id', 'name', 'code', 'status', 'scheduled_end_date'])
        ->sortBy(fn ($class) => $class->isEnded() ? 1 : 0)
        ->values();
    $needsSearch = $classes->count() > 6;
@endphp
<div {{ $attributes->merge(['class' => 'relative min-w-0 w-full sm:w-auto']) }} data-class-picker
     x-data="{
         open: false,
         q: '',
         toggle() {
             this.open = !this.open;
             if (this.open) this.$nextTick(() => this.$refs.search?.focus());
         },
     }"
     @keydown.escape.window="open = false"
     @click.outside="open = false">
    <button type="button" @click="toggle()" aria-expanded="false" :aria-expanded="open.toString()"
            class="w-full sm:w-auto sm:max-w-[22rem] inline-flex items-center gap-2 h-9 px-3 rounded-lg border text-sm font-medium transition-colors {{ $current ? 'bg-[#1c1c1c] border-[#383838] text-[#ededed]' : 'border-[#2e2e2e] text-[#888888] hover:text-[#ededed] hover:border-[#383838]' }}">
        <span class="shrink-0 text-xs font-normal text-[#666666]">Class</span>
        <span class="truncate">{{ $current?->name ?? 'Choose a class' }}</span>
        <svg class="ml-auto w-4 h-4 shrink-0 transition-transform" :class="open && 'rotate-180'" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
    </button>
    <div x-show="open" x-cloak x-transition:enter="motion-popover-enter" x-transition:enter-start="motion-popover-from" x-transition:leave="motion-popover-leave" x-transition:leave-end="motion-popover-from"
         class="absolute left-0 z-40 mt-2 origin-top-left w-[28rem] max-w-[calc(100vw-2rem)] rounded-xl border border-[#2e2e2e] bg-[#171717] shadow-[0_24px_60px_-20px_rgba(0,0,0,0.8)] overflow-hidden">
        @if ($needsSearch)
            <div class="p-2 border-b border-[#2e2e2e]">
                <input x-ref="search" x-model="q" type="search" placeholder="Search classes" aria-label="Search classes" class="ui-input h-9 w-full">
            </div>
        @endif
        <ul class="max-h-80 overflow-y-auto py-1" aria-label="Classes">
            @foreach ($classes as $class)
                @php $isCurrent = $current?->id === $class->id; @endphp
                <li x-show="!q || {{ \Illuminate\Support\Js::from(mb_strtolower($class->name.' '.$class->code)) }}.includes(q.trim().toLowerCase())">
                    <a href="{{ route($page, $class->id) }}" @if ($isCurrent) aria-current="page" @endif
                       class="flex items-center gap-2.5 px-3 py-2 text-sm transition-colors {{ $isCurrent ? 'bg-[#1c1c1c] text-[#ededed]' : 'text-[#a3a3a3] hover:bg-[#1c1c1c] hover:text-[#ededed]' }}">
                        <span class="min-w-0 flex-1 truncate" title="{{ $class->name }}">{{ $class->name }}</span>
                        @if ($class->isEnded())
                            <span class="shrink-0 rounded-full border border-[#2e2e2e] px-1.5 py-0.5 text-[11px] text-[#888888]">Ended</span>
                        @endif
                        <span class="shrink-0 text-xs text-[#666666]">{{ $class->code }}</span>
                        @if ($isCurrent)
                            <svg class="w-4 h-4 shrink-0 text-[#3ecf8e]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                        @endif
                    </a>
                </li>
            @endforeach
        </ul>
    </div>
</div>
