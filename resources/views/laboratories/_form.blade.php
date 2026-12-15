{{-- Lab fields, shared by laboratories/create and laboratories/edit. $laboratory is null when creating. --}}
@php
    $laboratory = $laboratory ?? null;
    $dueDate = old('due_at', \App\Support\DisplayTime::in($laboratory?->due_at)?->format('Y-m-d\TH:i'));

    // Restore what was typed after a validation error, otherwise the saved lab, otherwise defaults
    $tasks = old('tasks') ?? (!empty($laboratory?->tasks_definition) ? $laboratory->tasks_definition : [['task' => '', 'command' => '']]);
    $tasks = array_values(array_map(fn ($t) => ['task' => $t['task'] ?? '', 'command' => $t['command'] ?? ''], $tasks));

    $files = old('starter_files') ?? ($laboratory ? $laboratory->getStarterFilesList() : [[
        'name' => 'Main.java',
        'content' => "public class Main {\n    public static void main(String[] args) {\n        System.out.println(\"Hello, Certicode!\");\n    }\n}\n",
        'is_primary' => true,
        'is_readonly' => false,
    ]]);
    $files = array_values(array_map(fn ($f) => [
        'name' => $f['name'] ?? '',
        'content' => $f['content'] ?? '',
        'is_primary' => filter_var($f['is_primary'] ?? false, FILTER_VALIDATE_BOOLEAN),
        'is_readonly' => filter_var($f['is_readonly'] ?? false, FILTER_VALIDATE_BOOLEAN),
    ], $files ?: []));

    $formState = [
        'availabilityMode' => old('availability_mode', $laboratory?->availability_mode ?? 'open'),
        'tasks' => $tasks,
        'starterFiles' => $files,
    ];

    // Module choices, with sections shown under their parent module
    $moduleOptions = [];
    foreach ($class->modules->where('parent_id', null)->sortBy('order_index') as $top) {
        $moduleOptions[$top->id] = $top->title;
        foreach ($class->modules->where('parent_id', $top->id)->sortBy('order_index') as $child) {
            $moduleOptions[$child->id] = $top->title . ' › ' . $child->title;
        }
    }
    $selectedModule = old('module_id', $laboratory?->module_id ?? request('module'));

    $allCompetencies = \App\Models\Competency::orderBy('code')->get(['id', 'code', 'name']);
    $selectedCompetencies = array_map('intval', (array) old('competencies', $laboratory ? $laboratory->competencies()->pluck('competencies.id')->all() : []));
@endphp

<div class="space-y-5" x-data="labForm({{ \Illuminate\Support\Js::from($formState) }})">
    {{-- Basics --}}
    <div class="ui-card">
        <div class="ui-card-header">
            <h2 class="ui-card-title">Basics</h2>
            <p class="ui-card-subtitle">What students see when they open the lab.</p>
        </div>
        <div class="ui-card-body space-y-5">
            <div class="grid grid-cols-1 md:grid-cols-[minmax(0,1fr)_260px] gap-5">
                <div>
                    <label for="title" class="ui-label">Title</label>
                    <input type="text" name="title" id="title" required maxlength="255" @if(!$laboratory) autofocus @endif
                           value="{{ old('title', $laboratory?->title) }}" placeholder="e.g. Lab 1.3: Loop bounds"
                           class="ui-input" @error('title') aria-invalid="true" @enderror>
                    @error('title') <p class="ui-error">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="module_id" class="ui-label">Module</label>
                    <select name="module_id" id="module_id" required class="ui-input" @error('module_id') aria-invalid="true" @enderror>
                        <option value="" disabled @selected(!$selectedModule)>Choose a module</option>
                        @foreach ($moduleOptions as $id => $label)
                            <option value="{{ $id }}" @selected((string) $selectedModule === (string) $id)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @if (empty($moduleOptions))
                        <p class="ui-hint">This class has no modules yet. <a href="{{ route('modules.create', $class->id) }}" class="text-[#3ecf8e] hover:underline">Add one first</a>.</p>
                    @endif
                    @error('module_id') <p class="ui-error">{{ $message }}</p> @enderror
                </div>
            </div>

            <div>
                <label for="description" class="ui-label">Instructions</label>
                <textarea name="description" id="description" rows="6" required
                          placeholder="What students must build, the expected input and output, and any rules."
                          class="ui-input" @error('description') aria-invalid="true" @enderror>{{ old('description', $laboratory?->description) }}</textarea>
                <p class="ui-hint">The AI grader reads these instructions too, so be specific about what counts as correct.</p>
                @error('description') <p class="ui-error">{{ $message }}</p> @enderror
            </div>
        </div>
    </div>

    {{-- How students take it --}}
    <div class="ui-card">
        <div class="ui-card-header">
            <h2 class="ui-card-title">How students take it</h2>
            <p class="ui-card-subtitle">Self-paced practice, or a timed session you run for the whole class.</p>
        </div>
        <div class="ui-card-body space-y-5">
            <fieldset>
                <legend class="sr-only">Availability</legend>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    @foreach ([
                        'open' => ['Open lab', 'Self-paced', 'Students start whenever they like, each with their own timer.'],
                        'live' => ['Live lab', 'Shared timer', 'Locked until you start it. Everyone shares one countdown, and work is submitted automatically when it ends.'],
                    ] as $value => [$label, $tag, $text])
                        <label class="relative flex cursor-pointer flex-col rounded-xl border p-4 transition-colors"
                               :class="availabilityMode === '{{ $value }}' ? 'border-[#3ecf8e] bg-[#3ecf8e]/[0.05]' : 'border-[#2e2e2e] bg-[#141414] hover:border-[#383838]'">
                            <span class="flex items-center justify-between gap-3">
                                <span class="flex items-center gap-2.5">
                                    <input type="radio" name="availability_mode" value="{{ $value }}" x-model="availabilityMode" class="h-4 w-4 border-[#3a3a3a] bg-[#141414] text-[#3ecf8e] focus:ring-[#3ecf8e]/40">
                                    <span class="text-sm font-semibold text-[#ededed]">{{ $label }}</span>
                                </span>
                                <span class="ui-badge text-[11px]" :class="availabilityMode === '{{ $value }}' && 'ui-badge-brand'">{{ $tag }}</span>
                            </span>
                            <span class="mt-2 pl-[1.6rem] text-[13px] leading-relaxed text-[#888888]">{{ $text }}</span>
                        </label>
                    @endforeach
                </div>
            </fieldset>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-5">
                <div x-show="availabilityMode === 'live'" x-cloak>
                    <label for="live_duration_minutes" class="ui-label">Live session length</label>
                    <div class="relative">
                        <input type="number" name="live_duration_minutes" id="live_duration_minutes" min="1" max="600" inputmode="numeric"
                               value="{{ old('live_duration_minutes', $laboratory?->live_duration_minutes ?? $laboratory?->time_limit ?? 60) }}"
                               class="ui-input pr-14" @error('live_duration_minutes') aria-invalid="true" @enderror>
                        <span class="absolute inset-y-0 right-3 flex items-center text-sm text-[#888888] pointer-events-none" aria-hidden="true">min</span>
                    </div>
                    <p class="ui-hint">The shared countdown. You can change it when you start the lab.</p>
                    @error('live_duration_minutes') <p class="ui-error">{{ $message }}</p> @enderror
                </div>
                <div x-show="availabilityMode === 'open'" x-cloak>
                    <label for="due_at" class="ui-label">Due date <span class="ui-optional">(optional)</span></label>
                    <input type="datetime-local" name="due_at" id="due_at" value="{{ $dueDate }}"
                           class="ui-input" @error('due_at') aria-invalid="true" @enderror>
                    <p class="ui-hint">Students see how long is left, then how late they are. Late work is still accepted.</p>
                    @error('due_at') <p class="ui-error">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="time_limit" class="ui-label">Time per student</label>
                    <div class="relative">
                        <input type="number" name="time_limit" id="time_limit" required min="5" max="300" inputmode="numeric"
                               value="{{ old('time_limit', $laboratory?->time_limit ?? \App\Models\SystemSetting::read('default_lab_minutes')) }}"
                               class="ui-input pr-14" @error('time_limit') aria-invalid="true" @enderror>
                        <span class="absolute inset-y-0 right-3 flex items-center text-sm text-[#888888] pointer-events-none" aria-hidden="true">min</span>
                    </div>
                    <p class="ui-hint">How long each student's session can run, 5 to 300 minutes.</p>
                    @error('time_limit') <p class="ui-error">{{ $message }}</p> @enderror
                </div>
                <div>
                    @php $attempts = (int) old('max_attempts', $laboratory?->max_attempts ?? 1); @endphp
                    <label for="max_attempts" class="ui-label">Attempts allowed</label>
                    <select name="max_attempts" id="max_attempts" class="ui-input" @error('max_attempts') aria-invalid="true" @enderror>
                        @foreach ([1, 2, 3, 4, 5, 10] as $n)
                            <option value="{{ $n }}" @selected($attempts === $n)>{{ $n === 1 ? '1 (no retakes)' : $n }}</option>
                        @endforeach
                        <option value="0" @selected($attempts === 0)>Unlimited</option>
                    </select>
                    <p class="ui-hint">How many times each student can start this lab. A session that runs out of time counts as an attempt; their best grade is kept.</p>
                    @error('max_attempts') <p class="ui-error">{{ $message }}</p> @enderror
                </div>
            </div>

            {{-- What happens after a student's third anomaly warning (AnomalyWarnings) --}}
            @php $anomalyMode = old('anomaly_mode', $laboratory?->anomaly_mode ?? \App\Models\Laboratory::ANOMALY_MODE_MANUAL); @endphp
            <fieldset>
                <legend class="ui-label">After {{ \App\Services\AnomalyWarnings::MAX_WARNINGS }} anomaly warnings</legend>
                <p class="ui-hint -mt-1 mb-3">A paste from outside the lab, code added without typing, leaving VS Code often, the camera missing the student or seeing someone else, or a long idle spell each give the student a warning, at most one every two minutes.</p>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                    @foreach ([
                        'manual' => ['Alert me', 'You are alerted and choose, for that student, to stop the attempt, pause it or deduct points.'],
                        'pause' => ['Pause and wait for me', 'The attempt is paused at once: no grading, and its time stands still until you resume or stop it.'],
                        'automatic' => ['Stop and submit', 'The attempt is stopped and submitted as it stands, without waiting for you.'],
                    ] as $value => [$label, $text])
                        <label class="relative flex cursor-pointer flex-col rounded-xl border p-4 transition-colors has-[:checked]:border-[#3ecf8e] has-[:checked]:bg-[#3ecf8e]/[0.05] border-[#2e2e2e] bg-[#141414] hover:border-[#383838]">
                            <span class="flex items-center gap-2.5">
                                <input type="radio" name="anomaly_mode" value="{{ $value }}" @checked($anomalyMode === $value) class="h-4 w-4 border-[#3a3a3a] bg-[#141414] text-[#3ecf8e] focus:ring-[#3ecf8e]/40">
                                <span class="text-sm font-semibold text-[#ededed]">{{ $label }}</span>
                            </span>
                            <span class="mt-2 pl-[1.6rem] text-[13px] leading-relaxed text-[#888888]">{{ $text }}</span>
                        </label>
                    @endforeach
                </div>
                @error('anomaly_mode') <p class="ui-error">{{ $message }}</p> @enderror
            </fieldset>

            <div class="space-y-5" x-data="{ isGroupLab: {{ \Illuminate\Support\Js::from((bool) old('is_group_lab', $laboratory?->is_group_lab)) }}, teamFormation: {{ \Illuminate\Support\Js::from(old('team_formation', $laboratory?->team_formation ?? 'students')) }} }">
                <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-[#2e2e2e] bg-[#141414] p-4 hover:border-[#383838] transition-colors">
                    <input id="is_group_lab" name="is_group_lab" type="checkbox" value="1" x-model="isGroupLab" @checked(old('is_group_lab', $laboratory?->is_group_lab))
                           class="mt-0.5 h-4 w-4 rounded border-[#3a3a3a] bg-[#141414] text-[#3ecf8e] focus:ring-[#3ecf8e]/40">
                    <span>
                        <span class="block text-sm font-medium text-[#ededed]">Group lab</span>
                        <span class="block mt-0.5 text-[13px] text-[#888888]">Students work in teams on one shared workspace, and you see each teammate's contribution.</span>
                    </span>
                </label>

                <div x-show="isGroupLab" x-cloak class="space-y-5">
                    <div class="sm:max-w-[16rem]">
                        <label for="team_size" class="ui-label">People per team</label>
                        <input type="number" name="team_size" id="team_size" min="2" max="50" inputmode="numeric"
                               value="{{ old('team_size', $laboratory?->team_size ?? 3) }}"
                               class="ui-input" @error('team_size') aria-invalid="true" @enderror>
                        @error('team_size') <p class="ui-error">{{ $message }}</p> @enderror
                    </div>

                    <fieldset>
                        <legend class="ui-label">How teams are formed</legend>
                        <div class="mt-1 grid grid-cols-1 md:grid-cols-3 gap-3">
                            @foreach ([
                                'students' => ['Students pick', 'Students choose their own teammates on the lab page, up to the team size.'],
                                'random' => ['Randomize', 'Enrolled students are drawn into teams when you save. You can draw again on the Teams page.'],
                                'instructor' => ['I assign them', 'You build each team yourself on the Teams page.'],
                            ] as $value => [$label, $text])
                                <label class="relative flex cursor-pointer flex-col rounded-xl border p-4 transition-colors"
                                       :class="teamFormation === '{{ $value }}' ? 'border-[#3ecf8e] bg-[#3ecf8e]/[0.05]' : 'border-[#2e2e2e] bg-[#141414] hover:border-[#383838]'">
                                    <span class="flex items-center gap-2.5">
                                        <input type="radio" name="team_formation" value="{{ $value }}" x-model="teamFormation" class="h-4 w-4 border-[#3a3a3a] bg-[#141414] text-[#3ecf8e] focus:ring-[#3ecf8e]/40">
                                        <span class="text-sm font-semibold text-[#ededed]">{{ $label }}</span>
                                    </span>
                                    <span class="mt-2 pl-[1.6rem] text-[13px] leading-relaxed text-[#888888]">{{ $text }}</span>
                                </label>
                            @endforeach
                        </div>
                        @error('team_formation') <p class="ui-error">{{ $message }}</p> @enderror
                    </fieldset>
                </div>
            </div>
        </div>
    </div>

    {{-- Competencies --}}
    <div class="ui-card">
        <div class="ui-card-header">
            <h2 class="ui-card-title">Competencies assessed</h2>
            <p class="ui-card-subtitle">When a student finishes this lab, their grade counts toward each competency you tick.</p>
        </div>
        <div class="ui-card-body">
            @if ($allCompetencies->isEmpty())
                <p class="text-sm text-[#888888]">No competencies have been defined yet.{{ auth()->user()->role === 'admin' ? '' : ' Ask an admin to add them.' }}
                    @if (auth()->user()->role === 'admin')
                        <a href="{{ route('admin.competencies.index') }}" class="text-[#3ecf8e] hover:underline">Add competencies</a>.
                    @endif
                </p>
            @else
                <fieldset>
                    <legend class="sr-only">Competencies</legend>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                        @foreach ($allCompetencies as $competency)
                            <label class="flex cursor-pointer items-start gap-3 rounded-lg border border-[#2e2e2e] bg-[#141414] px-3.5 py-2.5 hover:border-[#383838] has-[:checked]:border-[#3ecf8e]/50 transition-colors">
                                <input type="checkbox" name="competencies[]" value="{{ $competency->id }}" @checked(in_array($competency->id, $selectedCompetencies, true))
                                       class="mt-0.5 h-4 w-4 rounded border-[#3a3a3a] bg-[#141414] text-[#3ecf8e] focus:ring-[#3ecf8e]/40">
                                <span class="min-w-0">
                                    <span class="block font-mono text-xs text-[#3ecf8e]">{{ $competency->code }}</span>
                                    <span class="block text-sm text-[#ededed]">{{ $competency->name }}</span>
                                </span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>
            @endif
            @error('competencies.*') <p class="ui-error">{{ $message }}</p> @enderror
        </div>
    </div>

    {{-- Starter files --}}
    <div class="ui-card">
        <div class="ui-card-header flex items-start justify-between gap-4">
            <div>
                <h2 class="ui-card-title">Starter files</h2>
                <p class="ui-card-subtitle">Created in each student's VS Code workspace when they start the lab.</p>
            </div>
            <button type="button" @click="addFile()" class="ui-btn ui-btn-secondary ui-btn-sm shrink-0">Add file</button>
        </div>
        <div class="ui-card-body space-y-3">
            <template x-for="(file, index) in starterFiles" :key="index">
                <div class="rounded-xl border border-[#2e2e2e] bg-[#141414] overflow-hidden">
                    <div class="flex flex-wrap items-center gap-3 border-b border-[#232323] px-3 py-2.5">
                        <label class="sr-only" :for="`starter-name-${index}`">File name</label>
                        <input type="text" :id="`starter-name-${index}`" :name="`starter_files[${index}][name]`" x-model="file.name" required placeholder="Main.java"
                               class="ui-input ui-input-mono !min-h-0 !h-8 flex-1 min-w-[10rem] dark:!bg-[#171717]">
                        <label class="inline-flex items-center gap-1.5 text-[13px] cursor-pointer select-none" :class="file.is_primary ? 'text-[#3ecf8e]' : 'text-[#888888]'">
                            <input type="radio" name="primary_file_selector" :checked="file.is_primary" @change="setPrimary(index)" class="h-3.5 w-3.5 border-[#3a3a3a] bg-[#141414] text-[#3ecf8e] focus:ring-[#3ecf8e]/40">
                            Opens first
                        </label>
                        <input type="hidden" :name="`starter_files[${index}][is_primary]`" :value="file.is_primary ? '1' : '0'">
                        <label class="inline-flex items-center gap-1.5 text-[13px] text-[#888888] cursor-pointer select-none">
                            <input type="checkbox" :name="`starter_files[${index}][is_readonly]`" value="1" x-model="file.is_readonly" class="h-3.5 w-3.5 rounded border-[#3a3a3a] bg-[#141414] text-[#3ecf8e] focus:ring-[#3ecf8e]/40">
                            Read-only
                        </label>
                        <button type="button" @click="removeFile(index)" :disabled="starterFiles.length <= 1"
                                class="ui-btn ui-btn-ghost ui-btn-sm !px-2 hover:!text-red-400" :aria-label="`Remove ${file.name || 'file'}`" title="Remove file">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 7h12M9 7V4h6v3m-7 0l1 13h6l1-13"/></svg>
                        </button>
                    </div>
                    <label class="sr-only" :for="`starter-content-${index}`">File contents</label>
                    <textarea :id="`starter-content-${index}`" :name="`starter_files[${index}][content]`" x-model="file.content" rows="8" spellcheck="false"
                              placeholder="// Starter code students begin with"
                              class="block w-full resize-y border-0 bg-[#101010] px-4 py-3 font-mono text-[13px] leading-relaxed text-[#ededed] placeholder-[#555555] focus:outline-none focus:ring-0"></textarea>
                </div>
            </template>
            <p class="ui-hint">"Opens first" is the file VS Code shows when the lab starts. "Read-only" files open locked in VS Code (extension 1.4.1 or later), and any change to them is undone.</p>
        </div>
    </div>

    {{-- Tasks --}}
    <div class="ui-card">
        <div class="ui-card-header flex items-start justify-between gap-4">
            <div>
                <h2 class="ui-card-title">Tasks</h2>
                <p class="ui-card-subtitle">The checklist students work through. The grader marks each one as done or not.</p>
            </div>
            <button type="button" @click="addTask()" class="ui-btn ui-btn-secondary ui-btn-sm shrink-0">Add task</button>
        </div>
        <div class="ui-card-body">
            <ol class="space-y-3" role="list">
                <template x-for="(task, index) in tasks" :key="index">
                    <li class="flex gap-3 rounded-xl border border-[#2e2e2e] bg-[#141414] p-3.5">
                        <span class="mt-1.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-[#232323] font-mono text-xs text-[#a3a3a3]" x-text="index + 1" aria-hidden="true"></span>
                        <div class="min-w-0 flex-1 space-y-2.5">
                            <label class="sr-only" :for="`task-${index}`">Task</label>
                            <input type="text" :id="`task-${index}`" :name="`tasks[${index}][task]`" x-model="task.task" required maxlength="255"
                                   placeholder="e.g. Print the numbers 1 to 10 with a for loop" class="ui-input dark:!bg-[#171717]">

                            {{-- The saved check is one string: plain text, or a pattern prefixed with "regex:" --}}
                            <input type="hidden" :name="`tasks[${index}][command]`" :value="commandFor(task)">

                            <button type="button" x-show="!task.checkOpen" @click="openCheck(index)"
                                    class="inline-flex items-center gap-1.5 text-[13px] text-[#888888] hover:text-[#3ecf8e] transition-colors">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 5v14M5 12h14"/></svg>
                                Add an automatic check
                            </button>

                            <div x-show="task.checkOpen" x-cloak class="rounded-lg border border-[#232323] bg-[#101010] p-3">
                                <div class="flex flex-wrap items-center gap-2">
                                    <label class="text-[13px] text-[#a3a3a3]" :for="`check-type-${index}`">Student's code must</label>
                                    <select :id="`check-type-${index}`" x-model="task.checkType" class="ui-input !min-h-0 !h-8 !w-auto !py-0 dark:!bg-[#171717] text-[13px]">
                                        <option value="text">contain this text</option>
                                        <option value="regex">match this pattern</option>
                                    </select>
                                    <button type="button" @click="removeCheck(index)" class="ml-auto text-[13px] text-[#888888] hover:text-red-400 transition-colors">Remove check</button>
                                </div>
                                <label class="sr-only" :for="`check-${index}`" x-text="task.checkType === 'regex' ? 'Pattern' : 'Text'"></label>
                                <input type="text" :id="`check-${index}`" x-model="task.checkValue" maxlength="249" spellcheck="false"
                                       :placeholder="task.checkType === 'regex' ? 'e.g. for\\s*\\(\\s*int' : 'e.g. for (int i = 1'"
                                       class="ui-input ui-input-mono dark:!bg-[#171717] mt-2" :aria-invalid="!patternValid(task)">
                                <p class="ui-error" x-show="!patternValid(task)">This isn't a valid pattern.</p>
                                <p class="ui-hint" x-show="patternValid(task)"
                                   x-text="task.checkType === 'regex'
                                       ? 'A regular expression, matched without regard to case.'
                                       : 'Case and spacing don\'t matter, so for(int i=1 also passes.'"></p>
                            </div>
                        </div>
                        <button type="button" @click="removeTask(index)" :disabled="tasks.length <= 1"
                                class="ui-btn ui-btn-ghost ui-btn-sm !px-2 mt-0.5 hover:!text-red-400" :aria-label="`Remove task ${index + 1}`" title="Remove task">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 7h12M9 7V4h6v3m-7 0l1 13h6l1-13"/></svg>
                        </button>
                    </li>
                </template>
            </ol>
            <p class="ui-hint mt-3">
                Checks are optional. A task without one is judged by the grader from its description.
            </p>
            @error('tasks.*.task') <p class="ui-error">Every task needs a description.</p> @enderror
        </div>
    </div>

    {{-- Rubric --}}
    <div class="ui-card">
        <div class="ui-card-header">
            <h2 class="ui-card-title">Rubric <span class="ui-optional">(optional)</span></h2>
            <p class="ui-card-subtitle">How the AI grader should judge the work. Students never see this.</p>
        </div>
        <div class="ui-card-body">
            <label for="rubric" class="sr-only">Rubric</label>
            <textarea name="rubric" id="rubric" rows="5" maxlength="10000"
                      placeholder="e.g. Correct exception handling counts for half the grade. Take marks off for unclear variable names."
                      class="ui-input" @error('rubric') aria-invalid="true" @enderror>{{ old('rubric', $laboratory?->rubric) }}</textarea>
            <p class="ui-hint">Leave this empty and the grader uses the instructions and tasks alone.</p>
            @error('rubric') <p class="ui-error">{{ $message }}</p> @enderror
        </div>
    </div>

</div>
