@extends('layouts.app')

@section('title', $class->name)

@php
    $user = auth()->user();
    $isStaff = $user->canManageClass($class);
    $topModules = $class->modules->where('parent_id', null)->sortBy('order_index');
    $enrolled = $class->students->filter(fn ($s) => $s->pivot->status === 'enrolled')->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE);
    $pending = $isStaff ? $class->pendingStudents : collect();
    $rosterReport = session('roster_report');
    $threshold = $class->passing_threshold ?? 75;
    $labPassScore = $class->lab_pass_score ?? \App\Models\SchoolClass::DEFAULT_LAB_PASS_SCORE;
    $isEnded = $class->isEnded();
@endphp

@section('content')
<div class="space-y-6">
    {{-- The class's card background runs behind the title and key facts --}}
    <div class="class-hero space-y-6">
        <div class="class-hero-backdrop">
            @if ($class->card_image_path)
                <img src="{{ $class->cardImageUrl() }}" alt="">
            @else
                <x-class-pattern :pattern="$class->cardPattern()" :id="'class-hero-pattern-'.$class->id" />
            @endif
        </div>

        <x-page-header :back="route('classes.index')" back-label="Classes" :title="$class->name"
                       :subtitle="$class->description ?: null">
            @if ($isStaff)
                <a href="{{ route('classes.telemetry', $class->id) }}" class="ui-btn ui-btn-secondary">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3 12h4l3-8 4 16 3-8h4"/></svg>
                    Monitoring
                </a>
                <a href="{{ route('classes.gradebook', $class->id) }}" class="ui-btn ui-btn-secondary">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><path stroke-linecap="round" d="M3 10h18M9 4v16"/></svg>
                    Gradebook
                </a>
                <a href="{{ route('classes.report', $class->id) }}" class="ui-btn ui-btn-secondary">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8zM14 3v5h5M9 13h6M9 17h4"/></svg>
                    Reports
                </a>
                <a href="{{ route('classes.edit', $class->id) }}" class="ui-btn ui-btn-secondary">Settings</a>
            @endif
        </x-page-header>

        {{-- Key facts --}}
        <div class="flex flex-wrap items-center gap-x-6 gap-y-3 text-sm">
            <div><span class="text-[#888888]">Instructor</span> <span class="text-[#ededed]">{{ $class->instructor->name ?? 'Unassigned' }}</span></div>
            <div><span class="text-[#888888]">Pass mark</span> <span class="text-[#ededed]">{{ $threshold }}% of labs at {{ $labPassScore }}% or more, every lab submitted</span></div>
            @if ($class->scheduled_end_date)
                <div><span class="text-[#888888]">{{ $isEnded ? 'Ended' : 'Ends' }}</span> <span class="text-[#ededed]">{{ \App\Support\DisplayTime::format($class->scheduled_end_date, true) }}</span></div>
            @endif
            @if ($isStaff)
                <div><span class="text-[#888888]">Students</span> <span class="text-[#ededed]">{{ $enrolled->count() }}</span></div>
            @endif
            @if ($isEnded)
                <span class="ui-badge">Class ended</span>
            @endif
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_340px] gap-6 items-start">
        {{-- Syllabus --}}
        <section class="ui-card" aria-labelledby="syllabus-heading">
            <div class="flex items-center justify-between gap-3 px-5 pt-5 pb-3 border-b border-[#232323]">
                <div>
                    <h2 id="syllabus-heading" class="ui-card-title">Syllabus</h2>
                    <p class="ui-card-subtitle">{{ $topModules->count() }} {{ \Illuminate\Support\Str::plural('module', $topModules->count()) }}{{ $isStaff ? ' · Views and Submissions per item' : '' }}</p>
                </div>
                @if ($isStaff)
                    <div class="flex items-center gap-2">
                        <a href="{{ route('modules.create', $class->id) }}" class="ui-btn ui-btn-secondary ui-btn-sm">Add module</a>
                        <a href="{{ route('laboratories.create', $class->id) }}" class="ui-btn ui-btn-primary ui-btn-sm">Add lab</a>
                    </div>
                @endif
            </div>

            @if ($topModules->isEmpty())
                <div class="px-5 py-14 text-center">
                    <p class="text-sm font-medium text-[#ededed]">No modules yet</p>
                    @if ($isStaff)
                        <p class="text-sm text-[#888888] mt-1">Start with a module for your first lesson, then add labs to it.</p>
                        <a href="{{ route('modules.create', $class->id) }}" class="ui-btn ui-btn-primary mt-4">Add the first module</a>
                    @else
                        <p class="text-sm text-[#888888] mt-1">Your instructor hasn't published any lessons yet.</p>
                    @endif
                </div>
            @else
                <ul class="line-sidebar px-5 py-4" role="list" x-data="lineSidebar">
                    @foreach ($topModules as $module)
                        @include('classes._syllabus-module', ['module' => $module, 'number' => str_pad($loop->iteration, 2, '0', STR_PAD_LEFT)])
                    @endforeach
                </ul>
            @endif
        </section>

        {{-- Sidebar --}}
        <aside class="space-y-6">
            @if (!$isStaff)
                @php
                    $progress = $class->certificateProgress($user);
                    $certificate = $existingCertificate ?? null;
                    $canClaim = $progress['eligible'];
                @endphp
                <section class="ui-card ui-card-body" aria-labelledby="progress-heading">
                    <div class="flex items-baseline justify-between">
                        <h2 id="progress-heading" class="ui-card-title">Your progress</h2>
                        <span data-count-up class="cc-display text-2xl font-bold tabular-nums text-[#ededed]">{{ $progress['percent'] }}%</span>
                    </div>
                    <x-wake-bar class="mt-4" :value="$progress['percent']" label="Labs passed" :marker="$threshold" marker-title="Pass mark: {{ $threshold }}%" />
                    <p class="mt-3 text-sm text-[#a3a3a3]">{{ $progress['passed'] }} of {{ $progress['total'] }} labs passed at {{ $labPassScore }}% or more. You need {{ $threshold }}% of labs passed, and every lab submitted, for a certificate.</p>
                    @if ($progress['under_review'] > 0)
                        <p class="mt-1 text-sm text-[#a3a3a3]">{{ $progress['under_review'] }} {{ \Illuminate\Support\Str::plural('grade', $progress['under_review']) }} waiting for your instructor's review.</p>
                    @endif

                    <div class="mt-5">
                        @if ($certificate)
                            <a href="{{ route('certificates.show', $certificate->id) }}" class="ui-btn ui-btn-primary w-full">View your certificate</a>
                        @elseif ($canClaim)
                            <form action="{{ route('classes.claim-certificate', $class->id) }}" method="POST">
                                @csrf
                                <button type="submit" class="ui-btn ui-btn-primary w-full">Claim your certificate</button>
                            </form>
                        @else
                            @php $labsNeeded = max(0, (int) ceil($progress['total'] * $threshold / 100) - $progress['passed']); @endphp
                            <div class="space-y-2 rounded-lg border border-[#2e2e2e] bg-[#141414] px-3.5 py-3 text-sm text-[#888888]">
                                @if ($progress['total'] === 0)
                                    <p>Certificates unlock once this class has labs.</p>
                                @else
                                    @if ($labsNeeded > 0)
                                        <p>Pass {{ $labsNeeded }} more {{ \Illuminate\Support\Str::plural('lab', $labsNeeded) }} to unlock your certificate.</p>
                                    @endif
                                    @if ($progress['missing'])
                                        <p>Submit every lab to unlock your certificate. Not submitted yet:</p>
                                        <ul class="list-disc space-y-0.5 pl-5 text-[#a3a3a3]">
                                            @foreach ($progress['missing'] as $title)
                                                <li>{{ $title }}</li>
                                            @endforeach
                                        </ul>
                                    @endif
                                @endif
                            </div>
                        @endif
                    </div>
                </section>
            @else
                <section class="ui-card" aria-labelledby="add-students-heading">
                    <div class="ui-card-header">
                        <h2 id="add-students-heading" class="ui-card-title">Add students</h2>
                        <p class="ui-card-subtitle">Only students on this roster can enter the class. Someone without an account yet joins when they sign up or sign in with the listed email.</p>
                    </div>
                    <div class="ui-card-body space-y-5">
                        <form action="{{ route('classes.students.add', $class->id) }}" method="POST" class="space-y-2">
                            @csrf
                            <label for="roster-email" class="ui-label">Email</label>
                            <input type="email" name="email" id="roster-email" required maxlength="255" placeholder="student@school.edu" value="{{ old('email') }}"
                                   class="ui-input" autocomplete="off" @error('email') aria-invalid="true" aria-describedby="roster-email-error" @enderror>
                            @error('email') <p id="roster-email-error" class="ui-error">{{ $message }}</p> @enderror
                            <label for="roster-name" class="ui-label">Name <span class="ui-optional">(optional, for students without an account)</span></label>
                            <div class="flex gap-2">
                                <input type="text" name="name" id="roster-name" maxlength="255" value="{{ old('name') }}" class="ui-input flex-1 min-w-0" autocomplete="off">
                                <button type="submit" class="ui-btn ui-btn-primary shrink-0">Add</button>
                            </div>
                        </form>

                        <form action="{{ route('classes.students.import', $class->id) }}" method="POST" enctype="multipart/form-data" class="space-y-2 border-t border-[#232323] pt-5">
                            @csrf
                            <label for="roster-file" class="ui-label">Import an Excel list</label>
                            <input type="file" name="roster_file" id="roster-file" required accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                                   class="ui-input" aria-describedby="roster-file-hint{{ $errors->has('roster_file') ? ' roster-file-error' : '' }}" @error('roster_file') aria-invalid="true" @enderror>
                            <p id="roster-file-hint" class="ui-hint">An .xlsx file whose first row has an <strong>Email</strong> column, and optionally <strong>Name</strong> (or First name and Last name). Only the first sheet is read, up to {{ \App\Services\ClassRoster::MAX_IMPORT_ROWS }} students.</p>
                            @error('roster_file') <p id="roster-file-error" class="ui-error">{{ $message }}</p> @enderror
                            <button type="submit" class="ui-btn ui-btn-secondary w-full">Import students</button>
                        </form>
                    </div>
                </section>

                @if (is_array($rosterReport))
                    @php
                        $reportGroups = [
                            'enrolled' => 'Added',
                            'pending' => 'Added, no account yet',
                            'present' => 'Already on the roster',
                            'invalid' => 'Not added',
                        ];
                    @endphp
                    <section class="ui-card" aria-labelledby="import-report-heading" id="import-report">
                        <div class="ui-card-header">
                            <h2 id="import-report-heading" class="ui-card-title">Import report</h2>
                            @if ($rosterReport['truncated'] ?? false)
                                <p class="ui-card-subtitle"><span class="ui-badge ui-badge-warn">Cut short</span> Only the first {{ \App\Services\ClassRoster::MAX_IMPORT_ROWS }} student rows, and nothing below row 5000, were read.</p>
                            @endif
                        </div>
                        <div class="ui-card-body space-y-4 max-h-96 overflow-y-auto">
                            @foreach ($reportGroups as $group => $label)
                                @php $items = $rosterReport[$group] ?? []; @endphp
                                <div>
                                    <h3 class="text-xs font-semibold {{ $group === 'invalid' && count($items) ? 'text-red-400' : 'text-[#ededed]' }}">{{ $label }} <span class="text-[#888888] tabular-nums">({{ count($items) }})</span></h3>
                                    @if (count($items))
                                        <ul class="mt-1 space-y-1 text-xs text-[#a3a3a3]" role="list">
                                            @foreach ($items as $item)
                                                <li class="flex gap-2">
                                                    <span class="shrink-0 tabular-nums text-[#666666]">Row {{ $item['row'] }}</span>
                                                    <span class="min-w-0 break-all">
                                                        {{ $item['email'] !== '' ? $item['email'] : '(no email)' }}@if ($item['name']) · {{ $item['name'] }}@endif
                                                        @if ($item['note']) <span class="text-[#888888]">— {{ $item['note'] }}</span>@endif
                                                    </span>
                                                </li>
                                            @endforeach
                                        </ul>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </section>
                @endif

                <section class="ui-card" aria-labelledby="roster-heading">
                    <div class="flex items-baseline justify-between px-5 pt-5 pb-2">
                        <h2 id="roster-heading" class="ui-card-title">Roster</h2>
                        <span class="text-xs text-[#888888]">{{ $enrolled->count() }} enrolled{{ $pending->isNotEmpty() ? ' · ' . $pending->count() . ' without an account' : '' }}</span>
                    </div>
                    <ul class="max-h-80 overflow-y-auto px-2 pb-3" role="list">
                        @foreach ($enrolled as $student)
                            <li class="flex items-center gap-3 rounded-lg px-3 py-2">
                                <span class="h-8 w-8 shrink-0 rounded-full bg-[#3ecf8e]/10 border border-[#3ecf8e]/25 flex items-center justify-center text-[11px] font-semibold text-[#3ecf8e]" aria-hidden="true">{{ strtoupper(\Illuminate\Support\Str::substr($student->name, 0, 2)) }}</span>
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-sm text-[#ededed]">{{ $student->name }}</span>
                                    <span class="block truncate text-xs text-[#888888]">{{ $student->email }}</span>
                                </span>
                                <form action="{{ route('classes.students.remove', [$class->id, $student->id]) }}" method="POST" class="shrink-0"
                                      data-confirm-title="Remove {{ $student->name }}?" data-confirm="They lose access to this class. Their past lab attempts are kept." data-confirm-action="Remove">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="ui-btn ui-btn-ghost ui-btn-sm !h-7 !px-2 text-[#888888] hover:text-red-400" aria-label="Remove {{ $student->name }} from the class">Remove</button>
                                </form>
                            </li>
                        @endforeach
                        @foreach ($pending as $entry)
                            <li class="flex items-center gap-3 rounded-lg px-3 py-2">
                                <span class="h-8 w-8 shrink-0 rounded-full border border-dashed border-[#383838] flex items-center justify-center text-[11px] font-semibold text-[#888888]" aria-hidden="true">{{ strtoupper(\Illuminate\Support\Str::substr($entry->name ?: $entry->email, 0, 2)) }}</span>
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-sm text-[#a3a3a3]">{{ $entry->name ?: $entry->email }}</span>
                                    @if ($entry->name)
                                        <span class="block truncate text-xs text-[#888888]">{{ $entry->email }}</span>
                                    @endif
                                    <span class="ui-badge ui-badge-warn mt-1 text-[11px]">No account yet</span>
                                </span>
                                <form action="{{ route('classes.pending-students.remove', [$class->id, $entry->id]) }}" method="POST" class="shrink-0"
                                      data-confirm-title="Remove {{ $entry->email }}?" data-confirm="They won't join this class when they sign up." data-confirm-action="Remove">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="ui-btn ui-btn-ghost ui-btn-sm !h-7 !px-2 text-[#888888] hover:text-red-400" aria-label="Remove {{ $entry->email }} from the roster">Remove</button>
                                </form>
                            </li>
                        @endforeach
                        @if ($enrolled->isEmpty() && $pending->isEmpty())
                            <li class="px-3 py-6 text-center text-sm text-[#888888]">No students yet. Add them by email or import an Excel list.</li>
                        @endif
                    </ul>
                </section>

                @if ($class->status !== 'completed')
                    <section class="ui-card ui-card-body" aria-labelledby="end-heading">
                        <h2 id="end-heading" class="ui-card-title">End the class</h2>
                        <p class="ui-card-subtitle">Closes the class and issues certificates to every student who submitted every lab and passed {{ $threshold }}% of them. This can't be undone.</p>
                        <form action="{{ route('classes.end', $class->id) }}" method="POST" class="mt-4"
                              data-confirm-title="End this class now?" data-confirm="Students who submitted every lab and passed {{ $threshold }}% of them get their certificates, and the class closes. This can't be undone." data-confirm-action="End class">
                            @csrf
                            <button type="submit" class="ui-btn ui-btn-danger w-full">End class and issue certificates</button>
                        </form>
                    </section>
                @endif
            @endif
        </aside>
    </div>
</div>
@endsection
