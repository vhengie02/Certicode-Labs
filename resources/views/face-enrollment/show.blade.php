@extends('layouts.auth')

@section('title', 'Scan your face')

@section('aside')
    <h1 class="cc-display cc-rise text-5xl xl:text-6xl font-bold leading-[1.02] cc-balance" style="--d:0">
        Only <span class="cc-serif text-[#3ecf8e] font-normal text-[1.1em]">you</span> take your labs.
    </h1>
    <p class="mt-6 text-[17px] leading-relaxed text-[var(--cc-text-dim)] cc-pretty cc-rise" style="--d:1">
        A short face scan lets the lab camera check tell that the person at the camera is you, and nobody in your place.
    </p>
@endsection

@section('content')
    <div x-data="faceEnrollment()" x-cloak>
        <div class="cc-rise" style="--d:0">
            <h2 class="cc-display text-[32px] leading-tight font-bold">
                @if ($enrollment) Scan your face <span class="cc-serif font-normal text-[#3ecf8e]">again.</span>
                @else Scan your <span class="cc-serif font-normal text-[#3ecf8e]">face.</span>
                @endif
            </h2>
            <p class="mt-2 text-[15px] text-[var(--cc-text-dim)] cc-pretty">
                @if ($enrollment)
                    Your face was enrolled {{ $enrollment->enrolled_at->diffForHumans() }}. A new scan replaces it.
                @elseif ($enrolledBefore)
                    Labs need a face scan, so the camera check can tell it's you.
                @else
                    Before your first lab, scan your face once so the lab camera check can tell it's you. It takes about 20 seconds.
                @endif
            </p>
        </div>

        {{-- Camera view, shown as a mirror so turning left moves left on screen --}}
        <div class="mt-6 relative rounded-xl overflow-hidden border border-[var(--cc-line)] bg-black aspect-[4/3]" x-show="['starting', 'scanning', 'sending'].includes(state)">
            <video x-ref="video" autoplay muted playsinline class="w-full h-full object-cover" style="transform: scaleX(-1)"></video>
            <x-face-guide show="['starting', 'scanning'].includes(state)" found="state === 'scanning' && hintKey && !['no_face', 'many_faces'].includes(hintKey)" />
            <div class="absolute inset-x-0 bottom-0 p-3 bg-gradient-to-t from-black/90 to-transparent">
                <div class="h-1 rounded-full bg-white/10 overflow-hidden" aria-hidden="true">
                    <div class="h-full bg-[#3ecf8e] transition-[width] duration-300" :style="`width: ${Math.round(progress * 100)}%`"></div>
                </div>
                <p class="mt-2 text-[15px] font-medium text-white flex items-center gap-2" aria-live="polite">
                    <span x-show="hintKey === 'left'" aria-hidden="true">&larr;</span>
                    <span x-text="hintText"></span>
                    <span x-show="hintKey === 'right'" aria-hidden="true">&rarr;</span>
                </p>
            </div>
        </div>

        <div class="mt-6 space-y-5 cc-rise" style="--d:1" x-show="['intro', 'failed', 'denied', 'unavailable'].includes(state)">
            <ol class="space-y-1.5 text-[14px] text-[var(--cc-text-dim)] list-decimal list-inside">
                <li>Sit facing your camera in good light, alone.</li>
                <li>Turn your head to each side when asked.</li>
                <li>Look straight at the camera, then blink once, slowly.</li>
            </ol>

            <label class="flex items-start gap-2.5 text-[13px] leading-relaxed text-[var(--cc-text-dim)] cursor-pointer">
                <input type="checkbox" x-model="consent" class="cc-checkbox mt-0.5 shrink-0">
                <span>
                    I agree that Certicode keeps a fingerprint of my face (numbers made from the scan, not a picture) to check that it's me at the camera before and during my labs.
                    It is kept until I delete it in Settings or delete my account, or after {{ \App\Models\FaceEnrollment::RETENTION_MONTHS }} months without signing in.
                    See <a href="{{ route('legal.privacy') }}#face-data" target="_blank" rel="noopener" class="cc-link">how we handle face data</a>.
                </span>
            </label>

            <p x-show="message" x-text="message" class="text-[13px] text-red-400" role="alert"></p>

            <button type="button" class="cc-btn cc-btn-brand w-full" :disabled="!consent || busy" @click="start()">
                <span x-text="state === 'intro' ? 'Start the face scan' : 'Try again'"></span> <span class="cc-arrow" aria-hidden="true">&rarr;</span>
            </button>
        </div>

        <div class="mt-6 cc-rise" x-show="state === 'done'">
            <p class="text-[15px] text-[#3ecf8e]" role="status">Your face is enrolled. Taking you on…</p>
        </div>

        <form method="POST" action="{{ route('face-enrollment.skip') }}" class="mt-4" x-show="canSkip">
            @csrf
            <button type="submit" class="cc-btn cc-btn-quiet w-full">Continue without a scan for now</button>
            <p class="mt-2 text-[13px] text-[var(--cc-text-faint)] cc-pretty">Labs won't start until you scan your face.</p>
        </form>

        <p class="mt-6 text-[13px] text-[var(--cc-text-faint)] cc-pretty">
            Don't want to scan? Labs need it, but you can still <a href="{{ route('settings.show') }}#privacy" class="cc-link">download your data or delete your account</a> in Settings.
            If you can't use a camera, talk to your instructor about another way to be assessed.
        </p>

        <form method="POST" action="{{ route('logout') }}" class="mt-4 text-center">
            @csrf
            <button type="submit" class="text-[13px] text-[var(--cc-text-faint)] hover:text-white transition-colors">Sign out</button>
        </form>
    </div>
@endsection

@push('scripts')
<script src="{{ asset('js/face-api.min.js') }}"></script>
<script>
    window.FaceChallengeReady = import(@json(asset('js/face-challenge.js')));

    window.faceEnrollment = () => ({
        state: 'intro', // intro, starting, scanning, sending, done, failed, denied, unavailable
        consent: false,
        busy: false,
        message: '',
        hintKey: null, // the tracker's hint (left, right, no_face…): turn arrows only for left and right
        hint: '',
        progress: 0,
        canSkip: @json($canSkip),
        stream: null,

        get hintText() {
            return this.hint;
        },

        headers() {
            return {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
            };
        },

        async start() {
            this.busy = true;
            this.message = '';
            this.state = 'starting';
            this.hint = 'Starting the camera…';
            this.hintKey = null;
            this.progress = 0;
            try {
                const FaceChallenge = await window.FaceChallengeReady;
                if (!this.stream) {
                    if (!navigator.mediaDevices?.getUserMedia) {
                        return this.fail('denied', 'Your browser has no camera access. Use an up-to-date browser.');
                    }
                    try {
                        this.stream = await navigator.mediaDevices.getUserMedia({ video: { width: { ideal: 640 }, height: { ideal: 480 }, facingMode: 'user' } });
                    } catch (e) {
                        return this.fail('denied', 'Camera access was denied or no camera was found. Allow the camera for this site, then try again.');
                    }
                    this.$refs.video.srcObject = this.stream;
                    await this.$refs.video.play().catch(() => {});
                }

                this.hint = 'Loading face detection…';
                await FaceChallenge.loadModels();

                const reply = await fetch(@json(route('face-enrollment.challenge')), { method: 'POST', headers: this.headers() });
                if (!reply.ok) throw new Error(`HTTP ${reply.status}`);
                const challenge = await reply.json();

                this.state = 'scanning';
                const frames = await FaceChallenge.runChallenge({
                    video: this.$refs.video,
                    challenge,
                    frontPictures: 3,
                    onHint: (hint, _step, progress) => {
                        this.hint = FaceChallenge.HINTS[hint] ?? '';
                        this.hintKey = hint;
                        this.progress = progress;
                    },
                });

                this.state = 'sending';
                this.hint = FaceChallenge.HINTS.done;
                const res = await fetch(@json(route('face-enrollment.store')), {
                    method: 'POST',
                    headers: this.headers(),
                    body: JSON.stringify({ consent: this.consent ? 1 : 0, face_scan: { challenge_id: challenge.challenge_id, frames } }),
                });
                const data = await res.json().catch(() => ({}));
                if (res.ok) {
                    this.state = 'done';
                    this.stopCamera();
                    window.location.href = data.redirect || '/dashboard';
                    return;
                }
                if (data.can_skip) this.canSkip = true;
                this.fail(res.status === 503 ? 'unavailable' : 'failed', data.message || 'The face scan did not pass. Try again.');
            } catch (e) {
                this.fail('failed', e.code === 'timeout'
                    ? 'The face scan timed out. Try again, and follow each step as it shows.'
                    : 'The face scan could not run. Check your connection, then try again.');
            } finally {
                this.busy = false;
            }
        },

        fail(state, message) {
            this.state = state;
            this.message = message;
            this.busy = false;
        },

        stopCamera() {
            this.stream?.getTracks().forEach((t) => t.stop());
            this.stream = null;
        },

        init() {
            window.addEventListener('pagehide', () => this.stopCamera());
        },
    });
</script>
@endpush
