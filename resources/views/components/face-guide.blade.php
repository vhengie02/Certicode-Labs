@props(['show', 'found'])

{{--
    Where to put the face during a face scan: an oval in the middle of the camera view, with
    the rest dimmed. Dashed white until one face is found, then solid green. `show` and `found`
    are Alpine expressions of the page's own state. The parent must be `relative overflow-hidden`.
    Centered with auto margins, not a translate: the CSS minifier drops `translate` beside `transform`.
--}}
<div x-show="{{ $show }}" class="face-guide pointer-events-none absolute inset-0" aria-hidden="true">
    <div class="absolute inset-x-0 top-[8%] mx-auto h-[72%] aspect-[3/4] rounded-[50%] border-2 shadow-[0_0_0_9999px_rgba(0,0,0,0.35)] transition-colors duration-300"
         :class="({{ $found }}) ? 'border-solid border-[#3ecf8e]' : 'border-dashed border-white/80'"></div>
</div>
