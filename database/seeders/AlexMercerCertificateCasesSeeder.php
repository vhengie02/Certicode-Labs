<?php

namespace Database\Seeders;

use App\Models\Certificate;
use App\Models\Laboratory;
use App\Models\LabSession;
use App\Models\Module;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Two concluded classes for Alex Mercer that show both sides of the certificate rules
 * (SchoolClass::certificateProgress): a share of labs passed at or above the class's passing
 * threshold, and a completed attempt on every lab.
 *
 * - JAVA210 "Java Collections & Generics": five labs. Alex passed four with high grades, so
 *   80% of labs passed (threshold 75%) and his gradebook average is 76. He never submitted the
 *   fifth lab, so he gets no certificate.
 * - JAVA220 "Java Streams & Lambdas": four labs, all submitted and passed. He gets the
 *   certificate.
 *
 * Run: php artisan db:seed --class=AlexMercerCertificateCasesSeeder
 *
 * The classes belong to instructor@example.com. On SQLite and in the test suite a missing
 * instructor or Alex account is created with the password "password". On any other database
 * nothing is created: both accounts must already exist, or the seeder stops before writing.
 * It never sends notifications or email. The certificate comes from Certificate::issueFor,
 * the same rules the app applies, and the run stops and rolls back if either class does not
 * end the way it should.
 *
 * Rerunning updates the class, lab and attempt content in place.
 */
class AlexMercerCertificateCasesSeeder extends Seeder
{
    public const INSTRUCTOR_EMAIL = 'instructor@example.com';

    public const STUDENT_EMAIL = 'alex.mercer@certicode.com';

    /** Passes by grade, misses one lab: no certificate. */
    public const MISSING_LAB_CLASS_CODE = 'JAVA210';

    /** Every lab submitted and passed: certificate. */
    public const COMPLETE_CLASS_CODE = 'JAVA220';

    public function run(): void
    {
        // Both accounts are looked up first, so a missing one stops the run before any write
        $instructor = $this->account(self::INSTRUCTOR_EMAIL, 'Dr. Jane Smith', ['instructor', 'admin'], 'instructor');
        $alex = $this->account(self::STUDENT_EMAIL, 'Alex Mercer', ['student'], 'student');

        DB::transaction(function () use ($instructor, $alex) {
            $missingLabClass = $this->seedClass($instructor, $alex, $this->missingLabClass());
            $completeClass = $this->seedClass($instructor, $alex, $this->completeClass());

            $missing = Certificate::issueFor($missingLabClass, $alex);
            if ($missing['certificate'] !== null || $missing['progress']['missing'] === [] || $missing['progress']['percent'] < $missingLabClass->passing_threshold) {
                throw new \RuntimeException(static::class.': '.self::MISSING_LAB_CLASS_CODE.' must pass by grade, miss one lab and have no certificate for '.self::STUDENT_EMAIL.'.');
            }

            $complete = Certificate::issueFor($completeClass, $alex);
            if ($complete['certificate'] === null) {
                throw new \RuntimeException(static::class.': '.self::COMPLETE_CLASS_CODE.' did not earn '.self::STUDENT_EMAIL.' a certificate.');
            }
        });
    }

    /**
     * An existing account by email, or on a local database a new one with the password
     * "password". Anywhere else a missing account stops the run.
     *
     * @param  list<string>  $roles  roles the account may have
     */
    private function account(string $email, string $name, array $roles, string $newRole): User
    {
        $user = User::whereRaw('lower(email) = ?', [$email])->first();

        if (! $user && $this->usesLocalDatabase()) {
            [$first, $last] = explode(' ', str_replace('Dr. ', '', $name), 2);
            $user = User::create([
                'name' => $name,
                'first_name' => $first,
                'last_name' => $last,
                'email' => $email,
                'password' => Hash::make('password'),
                'role' => $newRole,
            ]);
        }

        if (! $user) {
            throw new \RuntimeException(static::class.' creates no accounts here, and '.$email.' has none.');
        }

        if (! in_array($user->role, $roles, true)) {
            throw new \RuntimeException(static::class.' needs '.$email.' to be '.implode(' or ', $roles).', not '.$user->role.'.');
        }

        return $user;
    }

    /** A database a known password can't leak from: SQLite, or the one PHPUnit runs against. */
    protected function usesLocalDatabase(): bool
    {
        return app()->runningUnitTests() || DB::connection()->getDriverName() === 'sqlite';
    }

    /**
     * The class, its modules and labs, Alex's enrollment and his graded attempts. A lab with a
     * null 'score' gets no attempt.
     *
     * @param  array{code: string, name: string, description: string, card_pattern: string, labs: list<array<string, mixed>>}  $definition
     */
    private function seedClass(User $instructor, User $alex, array $definition): SchoolClass
    {
        $class = SchoolClass::updateOrCreate(
            ['code' => $definition['code']],
            [
                'name' => $definition['name'],
                'instructor_id' => $instructor->id,
                'description' => $definition['description'],
                'passing_threshold' => 75,
                'lab_pass_score' => SchoolClass::DEFAULT_LAB_PASS_SCORE,
                'card_pattern' => $definition['card_pattern'],
                'status' => 'completed',
                'scheduled_end_date' => now()->subWeek()->endOfDay(),
            ]
        );

        $class->students()->syncWithoutDetaching([$alex->id => ['status' => 'enrolled']]);

        $labCount = count($definition['labs']);
        foreach ($definition['labs'] as $index => $lab) {
            $module = Module::updateOrCreate(
                ['class_id' => $class->id, 'parent_id' => null, 'order_index' => $index + 1],
                [
                    'title' => $lab['module'],
                    'description' => $lab['module_description'],
                    'content' => $lab['module_content'],
                ]
            );

            $tasks = collect($lab['tasks'])->map(fn (array $task, int $i) => ['id' => $i + 1] + $task)->all();

            $laboratory = Laboratory::updateOrCreate(
                ['module_id' => $module->id, 'title' => $lab['title']],
                [
                    'description' => $lab['description'],
                    'tasks_definition' => $tasks,
                    'reference_solution' => $lab['solution'],
                    'rubric' => collect($tasks)->map(fn (array $task) => "{$task['id']}. {$task['task']}")->implode("\n"),
                    'test_cases' => [['input' => '', 'expected' => $lab['expected']]],
                    'starter_files' => [
                        ['name' => $lab['file'], 'content' => $lab['starter'], 'is_primary' => true, 'is_readonly' => false],
                    ],
                    'time_limit' => 45,
                    'is_group_lab' => false,
                    'availability_mode' => 'open',
                    'max_attempts' => 3,
                ]
            );

            if ($lab['score'] === null) {
                continue;
            }

            // Spread over the weeks before the class ended, oldest lab first
            $startedAt = now()->subWeeks(1 + $labCount - $index)->setTime(14, 0);
            $taskIds = array_column($tasks, 'id');

            LabSession::updateOrCreate(
                ['lab_id' => $laboratory->id, 'user_id' => $alex->id],
                [
                    'status' => 'completed',
                    'started_at' => $startedAt,
                    'ended_at' => $startedAt->copy()->addMinutes(32),
                    'closed_at' => $startedAt->copy()->addMinutes(32),
                    'performance_score' => (float) $lab['score'],
                    'completed_tasks' => $taskIds,
                    'submitted_code' => $lab['solution'],
                    'submitted_files' => [['name' => $lab['file'], 'content' => $lab['solution']]],
                    'diff_stats' => ['linesAdded' => substr_count($lab['solution'], "\n"), 'linesDeleted' => 3, 'filesModified' => 1],
                    'code_contributions' => [['name' => $alex->name, 'percentage' => 100]],
                    'ai_grade_summary' => [
                        'needs_review' => false,
                        'student_feedback' => [
                            'overall' => 'Every task is implemented and the program prints the expected output.',
                            'code_quality' => 'Clear names and small methods. Good use of the standard library.',
                            'tasks' => collect($tasks)->map(fn (array $task) => [
                                'id' => $task['id'],
                                'task' => $task['task'],
                                'done' => true,
                                'feedback' => 'Done.',
                            ])->all(),
                        ],
                    ],
                ]
            );
        }

        return $class;
    }

    /**
     * @return array{code: string, name: string, description: string, card_pattern: string, labs: list<array<string, mixed>>}
     */
    private function missingLabClass(): array
    {
        return [
            'code' => self::MISSING_LAB_CLASS_CODE,
            'name' => 'Java Collections & Generics',
            'description' => 'Store and organise data with the Java Collections Framework: lists, sets, maps, queues, and generic types of your own.',
            'card_pattern' => 'dots',
            'labs' => [
                [
                    'module' => 'Lists',
                    'module_description' => 'Ordered collections with ArrayList.',
                    'module_content' => "# Lists\n\nAn `ArrayList` keeps items in the order you add them and grows as needed:\n\n```java\nList<String> names = new ArrayList<>();\nnames.add(\"Ana\");\n```",
                    'title' => 'ArrayList: Grade Book',
                    'description' => 'Store grades in an `ArrayList<Integer>` and print their average.',
                    'tasks' => [
                        ['task' => 'Declare a List<Integer> backed by an ArrayList', 'command' => 'regex:List<Integer>\s+\w+\s*=\s*new\s+ArrayList<>'],
                        ['task' => 'Add grades with add()', 'command' => 'regex:\.add\('],
                        ['task' => 'Compute the average in a loop', 'command' => 'regex:for\s*\('],
                    ],
                    'file' => 'Main.java',
                    'expected' => 'Average: 85.0',
                    'starter' => "import java.util.*;\n\npublic class Main {\n    public static void main(String[] args) {\n        // TODO: store 80, 85, 90 and print the average\n    }\n}\n",
                    'solution' => "import java.util.*;\n\npublic class Main {\n    public static void main(String[] args) {\n        List<Integer> grades = new ArrayList<>();\n        grades.add(80);\n        grades.add(85);\n        grades.add(90);\n\n        int sum = 0;\n        for (int grade : grades) {\n            sum += grade;\n        }\n        System.out.println(\"Average: \" + (double) sum / grades.size());\n    }\n}\n",
                    'score' => 96,
                ],
                [
                    'module' => 'Sets',
                    'module_description' => 'Unique values with HashSet and TreeSet.',
                    'module_content' => "# Sets\n\nA `Set` holds each value once. `TreeSet` also keeps them sorted.",
                    'title' => 'HashSet: Unique Visitors',
                    'description' => 'Count the unique visitor names in a list that has repeats.',
                    'tasks' => [
                        ['task' => 'Declare a Set<String> backed by a HashSet', 'command' => 'regex:Set<String>\s+\w+\s*=\s*new\s+HashSet<>'],
                        ['task' => 'Print the number of unique names with size()', 'command' => 'regex:\.size\(\)'],
                    ],
                    'file' => 'Main.java',
                    'expected' => 'Unique visitors: 3',
                    'starter' => "import java.util.*;\n\npublic class Main {\n    public static void main(String[] args) {\n        String[] visits = {\"ana\", \"ben\", \"ana\", \"carla\", \"ben\"};\n        // TODO: count unique visitors\n    }\n}\n",
                    'solution' => "import java.util.*;\n\npublic class Main {\n    public static void main(String[] args) {\n        String[] visits = {\"ana\", \"ben\", \"ana\", \"carla\", \"ben\"};\n        Set<String> unique = new HashSet<>(Arrays.asList(visits));\n        System.out.println(\"Unique visitors: \" + unique.size());\n    }\n}\n",
                    'score' => 94,
                ],
                [
                    'module' => 'Maps',
                    'module_description' => 'Key-value lookups with HashMap.',
                    'module_content' => "# Maps\n\nA `Map` links each key to one value. `merge` adds to a value that may not exist yet.",
                    'title' => 'HashMap: Word Counter',
                    'description' => 'Count how often each word appears in a sentence.',
                    'tasks' => [
                        ['task' => 'Declare a Map<String, Integer>', 'command' => 'regex:Map<String,\s*Integer>'],
                        ['task' => 'Count each word with merge()', 'command' => 'regex:\.merge\('],
                    ],
                    'file' => 'Main.java',
                    'expected' => '{java=2, code=1}',
                    'starter' => "import java.util.*;\n\npublic class Main {\n    public static void main(String[] args) {\n        String sentence = \"java code java\";\n        // TODO: count each word\n    }\n}\n",
                    'solution' => "import java.util.*;\n\npublic class Main {\n    public static void main(String[] args) {\n        String sentence = \"java code java\";\n        Map<String, Integer> counts = new TreeMap<>(Comparator.reverseOrder());\n        for (String word : sentence.split(\" \")) {\n            counts.merge(word, 1, Integer::sum);\n        }\n        System.out.println(counts);\n    }\n}\n",
                    'score' => 92,
                ],
                [
                    'module' => 'Generics',
                    'module_description' => 'Write classes that work with any type.',
                    'module_content' => "# Generics\n\nA type parameter such as `<T>` lets one class hold any type safely:\n\n```java\nclass Box<T> {\n    private T value;\n}\n```",
                    'title' => 'Generic Pair Class',
                    'description' => 'Write a generic `Pair<A, B>` with two private fields and getters, then print a pair of a name and an age.',
                    'tasks' => [
                        ['task' => 'Declare class Pair with two type parameters', 'command' => 'regex:class\s+Pair<\s*A\s*,\s*B\s*>'],
                        ['task' => 'Keep both fields private', 'command' => 'regex:private\s+(final\s+)?A\s+\w+'],
                        ['task' => 'Add getters for both values', 'command' => 'regex:public\s+B\s+get\w*\(\)'],
                    ],
                    'file' => 'Main.java',
                    'expected' => '(Alex, 21)',
                    'starter' => "public class Main {\n    // TODO: a generic Pair class with two values\n\n    public static void main(String[] args) {\n        // TODO: print the pair (Alex, 21)\n    }\n}\n",
                    'solution' => "public class Main {\n    static class Pair<A, B> {\n        private final A first;\n        private final B second;\n\n        Pair(A first, B second) {\n            this.first = first;\n            this.second = second;\n        }\n\n        public A getFirst() { return first; }\n        public B getSecond() { return second; }\n    }\n\n    public static void main(String[] args) {\n        Pair<String, Integer> student = new Pair<>(\"Alex\", 21);\n        System.out.println(\"(\" + student.getFirst() + \", \" + student.getSecond() + \")\");\n    }\n}\n",
                    'score' => 98,
                ],
                [
                    'module' => 'Queues',
                    'module_description' => 'First-in, first-out processing with Queue and ArrayDeque.',
                    'module_content' => "# Queues\n\nA `Queue` hands items back in the order they arrived: `offer` adds, `poll` removes.",
                    'title' => 'Queue: Print Job Scheduler',
                    'description' => 'Process print jobs in the order they arrive with an `ArrayDeque`.',
                    'tasks' => [
                        ['task' => 'Declare a Queue<String> backed by an ArrayDeque', 'command' => 'regex:Queue<String>\s+\w+\s*=\s*new\s+ArrayDeque<>'],
                        ['task' => 'Add jobs with offer()', 'command' => 'regex:\.offer\('],
                        ['task' => 'Process jobs with poll() until the queue is empty', 'command' => 'regex:\.poll\(\)'],
                    ],
                    'file' => 'Main.java',
                    'expected' => "Printing: report.pdf\nPrinting: photo.png\nPrinting: notes.txt",
                    'starter' => "import java.util.*;\n\npublic class Main {\n    public static void main(String[] args) {\n        // TODO: queue report.pdf, photo.png, notes.txt and print them in order\n    }\n}\n",
                    'solution' => "import java.util.*;\n\npublic class Main {\n    public static void main(String[] args) {\n        Queue<String> jobs = new ArrayDeque<>();\n        jobs.offer(\"report.pdf\");\n        jobs.offer(\"photo.png\");\n        jobs.offer(\"notes.txt\");\n        while (!jobs.isEmpty()) {\n            System.out.println(\"Printing: \" + jobs.poll());\n        }\n    }\n}\n",
                    // Never submitted: the one lab that keeps the certificate back
                    'score' => null,
                ],
            ],
        ];
    }

    /**
     * @return array{code: string, name: string, description: string, card_pattern: string, labs: list<array<string, mixed>>}
     */
    private function completeClass(): array
    {
        return [
            'code' => self::COMPLETE_CLASS_CODE,
            'name' => 'Java Streams & Lambdas',
            'description' => 'Write concise, functional Java: lambda expressions, method references, and Stream pipelines that filter, map and collect data.',
            'card_pattern' => 'chevrons',
            'labs' => [
                [
                    'module' => 'Lambda Expressions',
                    'module_description' => 'Pass behaviour as a value.',
                    'module_content' => "# Lambdas\n\nA lambda is a short anonymous function: `(a, b) -> a + b`.",
                    'title' => 'Lambdas: Sort by Length',
                    'description' => 'Sort a list of words by length with a lambda comparator.',
                    'tasks' => [
                        ['task' => 'Sort with a lambda comparator', 'command' => 'regex:sort\(\s*\(\s*\w+\s*,\s*\w+\s*\)\s*->'],
                        ['task' => 'Compare by length()', 'command' => 'regex:\.length\(\)'],
                    ],
                    'file' => 'Main.java',
                    'expected' => '[fig, kiwi, banana]',
                    'starter' => "import java.util.*;\n\npublic class Main {\n    public static void main(String[] args) {\n        List<String> words = new ArrayList<>(List.of(\"banana\", \"fig\", \"kiwi\"));\n        // TODO: sort by length with a lambda\n        System.out.println(words);\n    }\n}\n",
                    'solution' => "import java.util.*;\n\npublic class Main {\n    public static void main(String[] args) {\n        List<String> words = new ArrayList<>(List.of(\"banana\", \"fig\", \"kiwi\"));\n        words.sort((a, b) -> Integer.compare(a.length(), b.length()));\n        System.out.println(words);\n    }\n}\n",
                    'score' => 95,
                ],
                [
                    'module' => 'Filter and Map',
                    'module_description' => 'Transform data with Stream pipelines.',
                    'module_content' => "# Streams\n\n`filter` keeps matching items and `map` changes each one. Nothing runs until a terminal operation such as `toList()`.",
                    'title' => 'Streams: Even Squares',
                    'description' => 'Keep the even numbers from 1 to 10 and square them.',
                    'tasks' => [
                        ['task' => 'Keep even numbers with filter()', 'command' => 'regex:\.filter\('],
                        ['task' => 'Square each number with map()', 'command' => 'regex:\.map\('],
                        ['task' => 'Collect the result into a list', 'command' => 'regex:\.toList\(\)|Collectors\.toList\(\)'],
                    ],
                    'file' => 'Main.java',
                    'expected' => '[4, 16, 36, 64, 100]',
                    'starter' => "import java.util.*;\nimport java.util.stream.*;\n\npublic class Main {\n    public static void main(String[] args) {\n        // TODO: squares of the even numbers 1..10\n    }\n}\n",
                    'solution' => "import java.util.*;\nimport java.util.stream.*;\n\npublic class Main {\n    public static void main(String[] args) {\n        List<Integer> squares = IntStream.rangeClosed(1, 10).boxed()\n            .filter(n -> n % 2 == 0)\n            .map(n -> n * n)\n            .toList();\n        System.out.println(squares);\n    }\n}\n",
                    'score' => 91,
                ],
                [
                    'module' => 'Reduce and Collectors',
                    'module_description' => 'Summarise a stream into one value or a grouped map.',
                    'module_content' => "# Collectors\n\n`Collectors.groupingBy` builds a map from a stream; `reduce` folds it into one value.",
                    'title' => 'Collectors: Group Students by Grade',
                    'description' => 'Group student names by their letter grade with `Collectors.groupingBy`.',
                    'tasks' => [
                        ['task' => 'Group with Collectors.groupingBy', 'command' => 'regex:Collectors\.groupingBy\('],
                        ['task' => 'Use a method reference', 'command' => 'regex:\w+::\w+'],
                    ],
                    'file' => 'Main.java',
                    'expected' => '{A=[Alex, Carla], B=[Ben]}',
                    'starter' => "import java.util.*;\nimport java.util.stream.*;\n\npublic class Main {\n    record Student(String name, String grade) {}\n\n    public static void main(String[] args) {\n        // TODO: group students by grade\n    }\n}\n",
                    'solution' => "import java.util.*;\nimport java.util.stream.*;\n\npublic class Main {\n    record Student(String name, String grade) {}\n\n    public static void main(String[] args) {\n        List<Student> students = List.of(new Student(\"Alex\", \"A\"), new Student(\"Ben\", \"B\"), new Student(\"Carla\", \"A\"));\n        Map<String, List<String>> byGrade = students.stream()\n            .collect(Collectors.groupingBy(Student::grade, TreeMap::new,\n                Collectors.mapping(Student::name, Collectors.toList())));\n        System.out.println(byGrade);\n    }\n}\n",
                    'score' => 93,
                ],
                [
                    'module' => 'Optional',
                    'module_description' => 'Handle a value that may be missing without null checks.',
                    'module_content' => "# Optional\n\n`Optional` makes a missing value explicit: `orElse` gives a fallback.",
                    'title' => 'Optional: Safe Lookup',
                    'description' => 'Find the first name starting with "Z" and fall back to "nobody".',
                    'tasks' => [
                        ['task' => 'Find a match with findFirst()', 'command' => 'regex:\.findFirst\(\)'],
                        ['task' => 'Fall back with orElse()', 'command' => 'regex:\.orElse\('],
                    ],
                    'file' => 'Main.java',
                    'expected' => 'Found: nobody',
                    'starter' => "import java.util.*;\n\npublic class Main {\n    public static void main(String[] args) {\n        List<String> names = List.of(\"Ana\", \"Ben\", \"Carla\");\n        // TODO: first name starting with Z, or \"nobody\"\n    }\n}\n",
                    'solution' => "import java.util.*;\n\npublic class Main {\n    public static void main(String[] args) {\n        List<String> names = List.of(\"Ana\", \"Ben\", \"Carla\");\n        String found = names.stream()\n            .filter(name -> name.startsWith(\"Z\"))\n            .findFirst()\n            .orElse(\"nobody\");\n        System.out.println(\"Found: \" + found);\n    }\n}\n",
                    'score' => 97,
                ],
            ],
        ];
    }
}
