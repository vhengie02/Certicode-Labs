<?php

namespace Database\Seeders;

use App\Models\ClassPendingStudent;
use App\Models\Competency;
use App\Models\Group;
use App\Models\Laboratory;
use App\Models\Module;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\LabTeams;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * "Object-Oriented Programming in Java" (JAVA201): a complete class that exercises every part
 * of the platform. Seven modules with lesson sections, and seven Java labs that between them use
 * every lab setting: open labs with due dates, an unlimited-attempt lab, a live lab, read-only
 * starter files, multi-file projects, and group labs whose teams the instructor sets, the
 * students pick, or the platform draws at random. Labs are tagged with competencies, and the
 * roster has two emails still waiting to sign up.
 *
 * Run: php artisan db:seed --class=JavaOopClassSeeder
 *
 * The class belongs to instructor@example.com. Students come from JAVA201_STUDENT_EMAILS
 * (comma-separated). On SQLite and in the test suite missing accounts are created with the
 * password "password", and without the variable three stand-in students are used. On any other
 * database nothing is created: the instructor and every listed student must already have an
 * account, or the seeder stops before writing anything. It never sends notifications or email.
 *
 * Rerunning updates the lesson and lab content in place. It never resets a live lab's state, a
 * due date, the class end date, or teams that already exist.
 */
class JavaOopClassSeeder extends Seeder
{
    public const CLASS_CODE = 'JAVA201';

    public const CLASS_NAME = 'Object-Oriented Programming in Java';

    public const INSTRUCTOR_EMAIL = 'instructor@example.com';

    public const STUDENTS_ENV = 'JAVA201_STUDENT_EMAILS';

    /** Stand-in students for a local database when no emails are given. */
    public const LOCAL_STUDENTS = [
        'ana.reyes@certicode.test' => 'Ana Reyes',
        'ben.cruz@certicode.test' => 'Ben Cruz',
        'carla.santos@certicode.test' => 'Carla Santos',
    ];

    /** Roster entries waiting for an account. certicode.test is a reserved domain: no mail goes there. */
    public const PENDING_STUDENTS = [
        'dan.mendoza@certicode.test' => 'Dan Mendoza',
        'ella.garcia@certicode.test' => 'Ella Garcia',
    ];

    public function run(): void
    {
        // Every account is looked up first, so a missing one stops the run before any write
        $instructor = $this->instructor();
        $students = $this->students();

        DB::transaction(function () use ($instructor, $students) {
            $class = $this->schoolClass($instructor);

            $class->students()->syncWithoutDetaching(
                $students->mapWithKeys(fn (User $student) => [$student->id => ['status' => 'enrolled']])->all()
            );

            foreach (self::PENDING_STUDENTS as $email => $name) {
                if (! User::whereRaw('lower(email) = ?', [$email])->exists()) {
                    ClassPendingStudent::updateOrCreate(
                        ['class_id' => $class->id, 'email' => $email],
                        ['name' => $name, 'added_by' => $instructor->id]
                    );
                }
            }

            $competencies = $this->competencies();

            foreach ($this->modules() as $index => $definition) {
                $module = Module::updateOrCreate(
                    ['class_id' => $class->id, 'parent_id' => null, 'order_index' => $index + 1],
                    [
                        'title' => $definition['title'],
                        'description' => $definition['description'],
                        'content' => $definition['content'],
                    ]
                );

                foreach ($definition['sections'] as $sectionIndex => $section) {
                    Module::updateOrCreate(
                        ['class_id' => $class->id, 'parent_id' => $module->id, 'order_index' => $sectionIndex + 1],
                        [
                            'title' => $section['title'],
                            'description' => $section['description'],
                            'content' => $section['content'],
                        ]
                    );
                }

                $lab = $this->laboratory($module, $definition['lab']);
                $lab->competencies()->sync(
                    collect($definition['lab']['competencies'])->map(fn (string $code) => $competencies[$code]->id)->all()
                );
                $this->formTeams($lab, $definition['lab']);
            }
        });
    }

    private function instructor(): User
    {
        $instructor = User::whereRaw('lower(email) = ?', [self::INSTRUCTOR_EMAIL])->first();

        if (! $instructor && $this->usesLocalDatabase()) {
            $instructor = User::create([
                'name' => 'Dr. Jane Smith',
                'first_name' => 'Jane',
                'last_name' => 'Smith',
                'email' => self::INSTRUCTOR_EMAIL,
                'password' => Hash::make('password'),
                'role' => 'instructor',
            ]);
        }

        if (! $instructor || ! in_array($instructor->role, ['instructor', 'admin'], true)) {
            throw new \RuntimeException(static::class.' needs an instructor account for '.self::INSTRUCTOR_EMAIL.'.');
        }

        return $instructor;
    }

    /**
     * @return Collection<int, User>
     */
    private function students()
    {
        $listed = collect(explode(',', (string) env(self::STUDENTS_ENV, '')))
            ->map(fn (string $email) => strtolower(trim($email)))
            ->filter()
            ->unique()
            ->values();

        if ($listed->isEmpty()) {
            if (! $this->usesLocalDatabase()) {
                throw new \RuntimeException(static::class.' needs '.self::STUDENTS_ENV.' (comma-separated student emails) on a '.DB::connection()->getDriverName().' database.');
            }
            $listed = collect(array_keys(self::LOCAL_STUDENTS));
        }

        $found = User::whereIn(DB::raw('lower(email)'), $listed->all())->get()->keyBy(fn (User $user) => strtolower($user->email));
        $missing = $listed->reject(fn (string $email) => $found->has($email));

        if ($missing->isNotEmpty() && ! $this->usesLocalDatabase()) {
            throw new \RuntimeException(static::class.' creates no accounts here, and these students have none: '.$missing->implode(', ').'.');
        }

        foreach ($missing as $email) {
            $name = self::LOCAL_STUDENTS[$email] ?? Str::headline(Str::before($email, '@'));
            $found[$email] = User::create([
                'name' => $name,
                'first_name' => Str::before($name, ' '),
                'last_name' => Str::after($name, ' '),
                'email' => $email,
                'password' => Hash::make('password'),
                'role' => 'student',
            ]);
        }

        $notStudents = $found->reject(fn (User $user) => $user->role === 'student');
        if ($notStudents->isNotEmpty()) {
            throw new \RuntimeException(static::class.' only enrolls student accounts. Not students: '.$notStudents->keys()->implode(', ').'.');
        }

        return $listed->map(fn (string $email) => $found[$email]);
    }

    /** A database a known password can't leak from: SQLite, or the one PHPUnit runs against. */
    protected function usesLocalDatabase(): bool
    {
        return app()->runningUnitTests() || DB::connection()->getDriverName() === 'sqlite';
    }

    private function schoolClass(User $instructor): SchoolClass
    {
        $class = SchoolClass::firstOrNew(['code' => self::CLASS_CODE]);

        $class->fill([
            'name' => self::CLASS_NAME,
            'instructor_id' => $instructor->id,
            'description' => 'Design programs out of cooperating objects. You will model real things as classes, protect their data with encapsulation, '
                .'reuse behaviour through inheritance and interfaces, handle failure with exceptions, and organise data with generics and '
                .'collections. Each module ends with a hands-on lab, three of them in teams, and the course closes with a team capstone: '
                .'a small library management system.',
            'passing_threshold' => 75,
            'lab_pass_score' => SchoolClass::DEFAULT_LAB_PASS_SCORE,
            'card_pattern' => 'glyphs',
        ]);

        if (! $class->exists) {
            $class->status = 'active';
            $class->scheduled_end_date = now()->addWeeks(12)->endOfDay();
        }

        $class->save();

        return $class;
    }

    /**
     * @return array<string, Competency>
     */
    private function competencies(): array
    {
        // COMP-JAVA-OOP is shared with JAVA101: create it if missing, never rename it
        $competencies = [
            'COMP-JAVA-OOP' => Competency::firstOrCreate(
                ['code' => 'COMP-JAVA-OOP'],
                ['name' => 'Java Object-Oriented Architecture & Encapsulation']
            ),
        ];

        $owned = [
            'COMP-JAVA-INHERITANCE' => ['Inheritance, Interfaces & Polymorphism', 'Builds class hierarchies with extends, implements interfaces and abstract classes, and relies on dynamic dispatch.'],
            'COMP-JAVA-EXCEPTIONS' => ['Exception Handling & Defensive Code', 'Defines checked exceptions, declares and throws them, and recovers with try, catch and finally.'],
            'COMP-JAVA-COLLECTIONS' => ['Generics & the Collections Framework', 'Writes bounded generic classes and chooses List and Map implementations to organise data.'],
        ];

        foreach ($owned as $code => [$name, $description]) {
            $competencies[$code] = Competency::updateOrCreate(['code' => $code], ['name' => $name, 'description' => $description]);
        }

        return $competencies;
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function laboratory(Module $module, array $definition): Laboratory
    {
        $lab = Laboratory::firstOrNew(['module_id' => $module->id, 'title' => $definition['title']]);

        $tasks = [];
        foreach ($definition['tasks'] as $index => [$task, $check]) {
            $tasks[] = ['id' => $index + 1, 'task' => $task, 'command' => $check];
        }

        $rubric = collect($tasks)->map(fn (array $task) => "{$task['id']}. {$task['task']}.")->implode("\n")
            ."\n\n".$definition['rubric'];

        $live = $definition['availability_mode'] === 'live';

        $lab->fill([
            'description' => $definition['description'],
            'tasks_definition' => $tasks,
            'reference_solution' => self::referenceSolution($definition['files']),
            'rubric' => $rubric,
            'test_cases' => [['input' => '', 'expected' => $definition['expected']]],
            'starter_files' => self::starterFiles($definition['files']),
            'time_limit' => $definition['time_limit'],
            'max_attempts' => $definition['max_attempts'],
            'is_group_lab' => $definition['team_formation'] !== null,
            'team_size' => $definition['team_size'],
            'team_formation' => $definition['team_formation'] ?? 'instructor',
            'availability_mode' => $definition['availability_mode'],
            'live_duration_minutes' => $live ? $definition['time_limit'] : null,
        ]);

        if (! $lab->exists) {
            $lab->live_status = $live ? 'not_started' : 'active';
            $lab->due_at = ! $live && $definition['due_in_days'] ? now()->addDays($definition['due_in_days'])->setTime(23, 59) : null;
        }

        $lab->save();

        return $lab;
    }

    /**
     * Teams for a group lab. The instructor's team is made once and named; random teams are
     * drawn for every enrolled student not yet on one; students who pick their own get none.
     *
     * @param  array<string, mixed>  $definition
     */
    private function formTeams(Laboratory $lab, array $definition): void
    {
        $teams = app(LabTeams::class);

        if ($definition['team_formation'] === 'instructor' && ! $lab->groups()->exists()) {
            $members = $teams->enrolledStudents($lab)->take($lab->team_size)->pluck('id')->all();
            if ($members !== []) {
                $teams->addMembers($lab, Group::create(['name' => $definition['team_name'], 'lab_id' => $lab->id]), $members);
            }
        }

        if (in_array($definition['team_formation'], ['instructor', 'random'], true)) {
            $teams->placeUnassigned($lab);
        }
    }

    /**
     * @param  list<array{name: string, starter: string, solution: string, readonly: bool}>  $files  Main.java first
     * @return list<array{name: string, content: string, is_primary: bool, is_readonly: bool}>
     */
    public static function starterFiles(array $files): array
    {
        return array_map(fn (array $file, int $index) => [
            'name' => $file['name'],
            'content' => $file['starter'],
            'is_primary' => $index === 0,
            'is_readonly' => $file['readonly'],
        ], $files, array_keys($files));
    }

    /**
     * The worked answer as one compilable source: every solution file joined into
     * Main.java, the same way a student's files used to be joined for a run.
     *
     * @param  list<array{name: string, starter: string, solution: string, readonly: bool}>  $files
     */
    public static function referenceSolution(array $files): string
    {
        $javaFiles = array_values(array_filter($files, fn (array $file) => preg_match('/\.java$/i', $file['name']) === 1));

        if (count($javaFiles) < 2 || $javaFiles[0] !== ($files[0] ?? null)) {
            return (string) ($files[0]['solution'] ?? '');
        }

        $imports = [];
        $bodies = [];
        foreach ($javaFiles as $index => $file) {
            $source = preg_replace('/^\s*package\s+[\w.]+\s*;[ \t]*\R?/m', '', $file['solution']);
            $source = preg_replace_callback('/^\s*import\s+(?:static\s+)?[\w.]+(?:\.\*)?\s*;[ \t]*\R?/m', function ($match) use (&$imports) {
                $imports[trim($match[0])] = true;

                return '';
            }, $source);

            // Only the first file's top-level type may stay public in a single Main.java.
            if ($index > 0) {
                $source = preg_replace('/^public\s+((?:final\s+|abstract\s+|sealed\s+|non-sealed\s+)*(?:class|interface|enum|record)\s)/m', '$1', $source);
            }

            $bodies[] = trim($source);
        }

        return ltrim(implode("\n", array_keys($imports))."\n\n".implode("\n\n", $bodies)."\n");
    }

    /** One file of a lab: the starter the student gets and the finished version. */
    private static function file(string $name, string $starter, ?string $solution = null, bool $readonly = false): array
    {
        return ['name' => $name, 'starter' => $starter, 'solution' => $solution ?? $starter, 'readonly' => $readonly];
    }

    /**
     * The course outline: each module with its lesson, its sections and its lab.
     *
     * @return list<array<string, mixed>>
     */
    public function modules(): array
    {
        return [
            $this->classesAndObjects(),
            $this->encapsulation(),
            $this->inheritance(),
            $this->interfaces(),
            $this->exceptions(),
            $this->collections(),
            $this->capstone(),
        ];
    }

    private function classesAndObjects(): array
    {
        return [
            'title' => 'Module 1: Classes and Objects',
            'description' => 'Model a real thing as a class, then create and use objects of it.',
            'content' => <<<'HTML'
<h2>From real things to classes</h2>
<p>A <strong>class</strong> is a blueprint. It names the data every object of that kind holds (its <em>fields</em>) and what the object can do (its <em>methods</em>). An <strong>object</strong> is one thing built from that blueprint, with its own values.</p>
<pre><code>Book noli = new Book("Noli Me Tangere", "Jose Rizal", 438);
System.out.println(noli.describe());</code></pre>
<p>Here <code>Book</code> is the class, <code>noli</code> is a variable that refers to one <code>Book</code> object, and <code>new</code> builds that object by calling a constructor.</p>
<h3>What you will learn</h3>
<ul>
<li>Declare fields and methods in a class.</li>
<li>Write constructors and use <code>this</code> to tell a field from a parameter.</li>
<li>Create objects with <code>new</code> and call their methods.</li>
</ul>
<p>Work through the two sections, then complete the <strong>Library Book</strong> lab.</p>
HTML,
            'sections' => [
                [
                    'title' => '1.1 Fields and Methods',
                    'description' => 'The data an object holds and the behaviour it offers.',
                    'content' => <<<'HTML'
<h2>Fields and methods</h2>
<p>Fields store an object's state. Methods read or change that state, or compute something from it.</p>
<pre><code>public class Book {
    private String title;
    private int pages;

    public boolean isLong() {
        return pages &gt; 300;
    }
}</code></pre>
<ul>
<li>Each object has its <strong>own copy</strong> of every field. Two books can have different titles.</li>
<li>A method's return type comes before its name. <code>void</code> means it returns nothing.</li>
<li>Inside a method, a field is used by name: <code>pages</code> means this object's pages.</li>
</ul>
<p><strong>Check yourself:</strong> what does <code>isLong()</code> return for a 120-page book?</p>
HTML,
                ],
                [
                    'title' => '1.2 Constructors and this',
                    'description' => 'Give every new object a valid starting state.',
                    'content' => <<<'HTML'
<h2>Constructors</h2>
<p>A constructor runs once, when <code>new</code> creates the object. It has the class's name and no return type.</p>
<pre><code>public Book(String title, String author, int pages) {
    this.title = title;
    this.author = author;
    this.pages = pages;
}</code></pre>
<p>The parameter <code>title</code> hides the field <code>title</code>. <code>this.title</code> means "the field of this object", so <code>this.title = title;</code> copies the parameter into the field.</p>
<h3>Common mistakes</h3>
<ul>
<li>Writing <code>title = title;</code>: it assigns the parameter to itself and leaves the field empty.</li>
<li>Adding a return type such as <code>void Book(...)</code>: that is a method, not a constructor.</li>
</ul>
HTML,
                ],
            ],
            'lab' => [
                'title' => 'Lab 1: Library Book Class',
                'description' => "Build a `Book` class for a school library and use it from `Main`.\n\n"
                    ."1. In `Book.java`, declare private fields `title`, `author` (both `String`) and `pages` (`int`).\n"
                    ."2. Write a constructor that sets all three fields with `this`.\n"
                    ."3. Write `describe()`, which returns `<title> by <author> (<pages> pages)`.\n"
                    ."4. Write `isLong()`, which returns `true` for books over 300 pages.\n"
                    ."5. In `Main.java`, create the two books shown in the comments and print their details.\n\n"
                    .'Run your code and compare the output with the expected output before you submit.',
                'time_limit' => 45,
                'max_attempts' => 3,
                'availability_mode' => 'open',
                'due_in_days' => 14,
                'team_formation' => null,
                'team_size' => null,
                'competencies' => ['COMP-JAVA-OOP'],
                'tasks' => [
                    ['Declare private fields title, author and pages in Book', 'regex:private\s+String\s+title[\s\S]*private\s+String\s+author[\s\S]*private\s+int\s+pages'],
                    ['Write a constructor that assigns every field with this', 'regex:this\.title\s*=\s*title'],
                    ['Return the book details from describe()', 'regex:String\s+describe\s*\(\s*\)'],
                    ['Return true from isLong() for books over 300 pages', 'regex:boolean\s+isLong\s*\(\s*\)'],
                    ['Create Book objects in Main with new', 'regex:new\s+Book\s*\('],
                ],
                'rubric' => 'Full marks need the exact output shown. Deduct for public fields, for a constructor that leaves a field unset, or for hard-coding the printed text instead of calling describe().',
                'expected' => "Noli Me Tangere by Jose Rizal (438 pages)\nLong book: true\nEl Filibusterismo by Jose Rizal (290 pages)\nLong book: false",
                'files' => [
                    self::file('Main.java', <<<'JAVA'
public class Main {
    public static void main(String[] args) {
        // TODO: create a Book: "Noli Me Tangere" by "Jose Rizal", 438 pages
        // TODO: create a Book: "El Filibusterismo" by "Jose Rizal", 290 pages
        // TODO: for each book print describe(), then "Long book: " + isLong()
    }
}

JAVA, <<<'JAVA'
public class Main {
    public static void main(String[] args) {
        Book noli = new Book("Noli Me Tangere", "Jose Rizal", 438);
        Book fili = new Book("El Filibusterismo", "Jose Rizal", 290);

        for (Book book : new Book[] {noli, fili}) {
            System.out.println(book.describe());
            System.out.println("Long book: " + book.isLong());
        }
    }
}

JAVA),
                    self::file('Book.java', <<<'JAVA'
public class Book {
    // TODO: private fields title (String), author (String) and pages (int)

    // TODO: a constructor that sets all three fields

    // TODO: describe() returns "<title> by <author> (<pages> pages)"

    // TODO: isLong() returns true when the book has more than 300 pages
}

JAVA, <<<'JAVA'
public class Book {
    private String title;
    private String author;
    private int pages;

    public Book(String title, String author, int pages) {
        this.title = title;
        this.author = author;
        this.pages = pages;
    }

    public String describe() {
        return title + " by " + author + " (" + pages + " pages)";
    }

    public boolean isLong() {
        return pages > 300;
    }
}

JAVA),
                ],
            ],
        ];
    }

    private function encapsulation(): array
    {
        return [
            'title' => 'Module 2: Encapsulation and Static Members',
            'description' => 'Hide an object\'s data behind methods that keep it valid, and share data across all objects.',
            'content' => <<<'HTML'
<h2>Why hide data?</h2>
<p>If any code can write <code>record.scores[0] = 500;</code>, nothing stops a grade of 500. <strong>Encapsulation</strong> makes fields <code>private</code> and lets other code change them only through methods that check the new value.</p>
<pre><code>public void addScore(int score) {
    if (score &lt; 0 || score &gt; 100) {
        throw new IllegalArgumentException("Score must be 0-100: " + score);
    }
    scores[scoreCount++] = score;
}</code></pre>
<p>A <strong>static</strong> member belongs to the class itself, not to one object. A static counter, for example, counts how many objects were made.</p>
<p>Read the sections, then complete the <strong>Grade Record</strong> lab. It allows unlimited attempts, so use it to practise.</p>
HTML,
            'sections' => [
                [
                    'title' => '2.1 Access Modifiers and Getters',
                    'description' => 'private, public and the methods that guard a field.',
                    'content' => <<<'HTML'
<h2>Access modifiers</h2>
<table>
<thead><tr><th>Modifier</th><th>Visible from</th></tr></thead>
<tbody>
<tr><td><code>private</code></td><td>The same class only</td></tr>
<tr><td>(none)</td><td>The same package</td></tr>
<tr><td><code>protected</code></td><td>The same package and subclasses</td></tr>
<tr><td><code>public</code></td><td>Everywhere</td></tr>
</tbody>
</table>
<p>Make fields <code>private</code>. Add a <strong>getter</strong> such as <code>getStudentName()</code> only when other code needs the value. Add a <strong>setter</strong> only when the value may change, and validate the new value inside it.</p>
<p>A <code>final</code> field is set once, in the constructor, and never changes. Use it for values like a student's name on a record.</p>
HTML,
                ],
                [
                    'title' => '2.2 Static Fields and Methods',
                    'description' => 'Data and behaviour that belong to the class, not to one object.',
                    'content' => <<<'HTML'
<h2>Static members</h2>
<pre><code>private static int recordCount = 0;

public GradeRecord(String studentName, int capacity) {
    recordCount++;
}

public static int getRecordCount() {
    return recordCount;
}</code></pre>
<ul>
<li>There is <strong>one</strong> <code>recordCount</code> for the whole class, however many records exist.</li>
<li>Call a static method on the class: <code>GradeRecord.getRecordCount()</code>.</li>
<li>A static method cannot use instance fields, because it is not called on any one object.</li>
</ul>
<p>The lab's <code>GradeScale</code> file is read-only. It is a utility class: a private constructor and only static methods, like <code>Math</code>.</p>
HTML,
                ],
            ],
            'lab' => [
                'title' => 'Lab 2: Grade Record with Validation',
                'description' => "Finish `GradeRecord`, which stores a student's scores and refuses invalid ones.\n\n"
                    ."1. Keep the scores in a private `int[] scores` array.\n"
                    ."2. In `addScore`, throw `IllegalArgumentException` for a score below 0 or above 100.\n"
                    ."3. Write `getAverage()`, which returns the average of the stored scores (0 when there are none).\n"
                    ."4. Count every record created in a private static field, and return it from `getRecordCount()`.\n\n"
                    .'`GradeScale.java` is read-only: call `GradeScale.letter(average)` to turn an average into a letter grade. `Main.java` is already written. This lab allows unlimited attempts.',
                'time_limit' => 45,
                'max_attempts' => 0,
                'availability_mode' => 'open',
                'due_in_days' => null,
                'team_formation' => null,
                'team_size' => null,
                'competencies' => ['COMP-JAVA-OOP'],
                'tasks' => [
                    ['Keep the scores in a private int[] array', 'regex:private\s+(final\s+)?int\s*\[\s*\]\s+scores'],
                    ['Reject scores outside 0 to 100 with IllegalArgumentException', 'regex:throw\s+new\s+IllegalArgumentException'],
                    ['Compute the average in getAverage()', 'regex:double\s+getAverage\s*\(\s*\)'],
                    ['Count the records created in a private static field', 'regex:private\s+static\s+int\s+recordCount'],
                ],
                'rubric' => 'Deduct when the scores array is reachable from outside the class, when an invalid score is stored, or when getAverage() divides by zero for an empty record.',
                'expected' => "Ana: 91.67 (A)\nBen: 77.50 (C)\nRejected: Score must be 0-100: 120\nRecords created: 2",
                'files' => [
                    self::file('Main.java', <<<'JAVA'
public class Main {
    public static void main(String[] args) {
        GradeRecord ana = new GradeRecord("Ana", 3);
        ana.addScore(92);
        ana.addScore(88);
        ana.addScore(95);
        report(ana);

        GradeRecord ben = new GradeRecord("Ben", 3);
        ben.addScore(74);
        ben.addScore(81);
        report(ben);

        try {
            ben.addScore(120);
        } catch (IllegalArgumentException e) {
            System.out.println("Rejected: " + e.getMessage());
        }

        System.out.println("Records created: " + GradeRecord.getRecordCount());
    }

    private static void report(GradeRecord record) {
        double average = record.getAverage();
        System.out.println(String.format("%s: %.2f (%s)", record.getStudentName(), average, GradeScale.letter(average)));
    }
}

JAVA),
                    self::file('GradeRecord.java', <<<'JAVA'
public class GradeRecord {
    // TODO: a private static counter of how many records were created

    private final String studentName;
    // TODO: a private int[] scores array, and an int scoreCount

    public GradeRecord(String studentName, int capacity) {
        this.studentName = studentName;
        // TODO: create the scores array with room for capacity scores, and count this record
    }

    public void addScore(int score) {
        // TODO: reject a score below 0 or above 100, then store it
    }

    // TODO: getAverage() returns the average of the stored scores, or 0 when there are none

    public String getStudentName() {
        return studentName;
    }

    // TODO: a static getRecordCount() method
}

JAVA, <<<'JAVA'
public class GradeRecord {
    private static int recordCount = 0;

    private final String studentName;
    private final int[] scores;
    private int scoreCount;

    public GradeRecord(String studentName, int capacity) {
        this.studentName = studentName;
        this.scores = new int[capacity];
        recordCount++;
    }

    public void addScore(int score) {
        if (score < 0 || score > 100) {
            throw new IllegalArgumentException("Score must be 0-100: " + score);
        }
        if (scoreCount == scores.length) {
            throw new IllegalStateException("This record is full");
        }
        scores[scoreCount++] = score;
    }

    public double getAverage() {
        if (scoreCount == 0) {
            return 0;
        }
        int total = 0;
        for (int i = 0; i < scoreCount; i++) {
            total += scores[i];
        }
        return (double) total / scoreCount;
    }

    public String getStudentName() {
        return studentName;
    }

    public static int getRecordCount() {
        return recordCount;
    }
}

JAVA),
                    self::file('GradeScale.java', <<<'JAVA'
public final class GradeScale {
    private GradeScale() {
    }

    public static String letter(double average) {
        if (average >= 90) {
            return "A";
        }
        if (average >= 80) {
            return "B";
        }
        if (average >= 70) {
            return "C";
        }
        if (average >= 60) {
            return "D";
        }
        return "F";
    }
}

JAVA, readonly: true),
                ],
            ],
        ];
    }

    private function inheritance(): array
    {
        return [
            'title' => 'Module 3: Inheritance and Polymorphism',
            'description' => 'Reuse a class by extending it, and let one variable hold many kinds of object.',
            'content' => <<<'HTML'
<h2>One base class, many kinds</h2>
<p>Full-time and part-time employees both have a name and a monthly pay, but they compute the pay differently. <strong>Inheritance</strong> puts what they share in a base class, <code>Employee</code>, and lets each subclass change only what differs.</p>
<pre><code>public class PartTimeEmployee extends Employee {
    @Override
    public double monthlyPay() {
        return hourlyRate * hoursWorked;
    }
}</code></pre>
<p><strong>Polymorphism</strong> means an <code>Employee</code> variable can hold any subclass. Calling <code>monthlyPay()</code> on it runs the subclass's version.</p>
<p>The <strong>Payroll</strong> lab is a <strong>live lab</strong>: it opens when your instructor starts it in class, and everyone works against the same countdown.</p>
HTML,
            'sections' => [
                [
                    'title' => '3.1 extends and super',
                    'description' => 'Build a subclass on top of a base class.',
                    'content' => <<<'HTML'
<h2>Extending a class</h2>
<pre><code>public class FullTimeEmployee extends Employee {
    private final double monthlySalary;

    public FullTimeEmployee(String name, double monthlySalary) {
        super(name);
        this.monthlySalary = monthlySalary;
    }
}</code></pre>
<ul>
<li><code>extends Employee</code>: a <code>FullTimeEmployee</code> <em>is an</em> <code>Employee</code> and inherits its fields and methods.</li>
<li><code>super(name)</code> calls the base constructor. It must be the first line of the subclass constructor.</li>
<li>A <code>protected</code> field in the base class is visible in subclasses.</li>
<li>Java allows one base class per class.</li>
</ul>
HTML,
                ],
                [
                    'title' => '3.2 Method Overriding and Dynamic Dispatch',
                    'description' => 'Replace inherited behaviour, and let the object decide which version runs.',
                    'content' => <<<'HTML'
<h2>Overriding</h2>
<p>A subclass <strong>overrides</strong> a method by declaring one with the same name and parameters. Mark it with <code>@Override</code>: the compiler then fails if the method does not really override anything, which catches typos.</p>
<pre><code>Employee[] staff = {
    new FullTimeEmployee("Maria", 35000),
    new PartTimeEmployee("Jose", 150, 80),
};
for (Employee employee : staff) {
    System.out.println(employee.monthlyPay());
}</code></pre>
<p>Which <code>monthlyPay()</code> runs is decided at run time by the object's real class. This is <strong>dynamic dispatch</strong>. The loop needs no <code>if</code> for each kind of employee, and a new kind needs no change to the loop.</p>
HTML,
                ],
            ],
            'lab' => [
                'title' => 'Lab 3: Payroll with Inheritance (Live)',
                'description' => "Compute a company's monthly payroll with a class hierarchy.\n\n"
                    ."1. Make `FullTimeEmployee` and `PartTimeEmployee` extend `Employee`.\n"
                    ."2. Call the base constructor with `super(name)` in each.\n"
                    ."3. Override `monthlyPay()` with `@Override`: a full-time employee earns a fixed monthly salary, a part-time employee earns the hourly rate times the hours worked.\n"
                    ."4. In `Main`, print every employee and the total payroll from a single loop over `Employee`.\n\n"
                    .'This is a live lab: it opens when your instructor starts it, and closes when the shared timer ends.',
                'time_limit' => 60,
                'max_attempts' => 1,
                'availability_mode' => 'live',
                'due_in_days' => null,
                'team_formation' => null,
                'team_size' => null,
                'competencies' => ['COMP-JAVA-INHERITANCE'],
                'tasks' => [
                    ['Make FullTimeEmployee extend Employee', 'regex:class\s+FullTimeEmployee\s+extends\s+Employee'],
                    ['Make PartTimeEmployee extend Employee', 'regex:class\s+PartTimeEmployee\s+extends\s+Employee'],
                    ['Call the base constructor with super(name)', 'regex:super\s*\(\s*name\s*\)'],
                    ['Override monthlyPay() with @Override', 'regex:@Override\s+public\s+double\s+monthlyPay'],
                    ['Print the payroll from one loop over Employee', 'regex:for\s*\(\s*Employee\s+\w+\s*:'],
                ],
                'rubric' => 'Deduct for checking the employee type with instanceof or an if chain instead of overriding, and for repeating the name field in the subclasses.',
                'expected' => "Maria earns 35000.00\nJose earns 12000.00\nTotal payroll: 47000.00",
                'files' => [
                    self::file('Main.java', <<<'JAVA'
public class Main {
    public static void main(String[] args) {
        // TODO: an Employee[] with FullTimeEmployee "Maria" (35000 a month)
        //       and PartTimeEmployee "Jose" (150 an hour, 80 hours)
        // TODO: in one loop, print each employee and add up the monthly pay
        // TODO: print "Total payroll: " with the total to two decimal places
    }
}

JAVA, <<<'JAVA'
public class Main {
    public static void main(String[] args) {
        Employee[] staff = {
            new FullTimeEmployee("Maria", 35000),
            new PartTimeEmployee("Jose", 150, 80),
        };

        double total = 0;
        for (Employee employee : staff) {
            System.out.println(employee);
            total += employee.monthlyPay();
        }

        System.out.println(String.format("Total payroll: %.2f", total));
    }
}

JAVA),
                    self::file('Employee.java', <<<'JAVA'
public class Employee {
    protected final String name;

    public Employee(String name) {
        this.name = name;
    }

    public double monthlyPay() {
        return 0;
    }

    @Override
    public String toString() {
        return String.format("%s earns %.2f", name, monthlyPay());
    }
}

JAVA, readonly: true),
                    self::file('FullTimeEmployee.java', <<<'JAVA'
public class FullTimeEmployee {
    // TODO: extend Employee, store the monthly salary, and override monthlyPay()
}

JAVA, <<<'JAVA'
public class FullTimeEmployee extends Employee {
    private final double monthlySalary;

    public FullTimeEmployee(String name, double monthlySalary) {
        super(name);
        this.monthlySalary = monthlySalary;
    }

    @Override
    public double monthlyPay() {
        return monthlySalary;
    }
}

JAVA),
                    self::file('PartTimeEmployee.java', <<<'JAVA'
public class PartTimeEmployee {
    // TODO: extend Employee, store the hourly rate and hours worked, and override monthlyPay()
}

JAVA, <<<'JAVA'
public class PartTimeEmployee extends Employee {
    private final double hourlyRate;
    private final int hoursWorked;

    public PartTimeEmployee(String name, double hourlyRate, int hoursWorked) {
        super(name);
        this.hourlyRate = hourlyRate;
        this.hoursWorked = hoursWorked;
    }

    @Override
    public double monthlyPay() {
        return hourlyRate * hoursWorked;
    }
}

JAVA),
                ],
            ],
        ];
    }

    private function interfaces(): array
    {
        return [
            'title' => 'Module 4: Interfaces and Abstract Classes',
            'description' => 'Program against contracts, and share code between related classes.',
            'content' => <<<'HTML'
<h2>Contracts and partial classes</h2>
<p>An <strong>interface</strong> lists methods a class promises to have, without saying how they work. Code that uses a <code>Shape</code> only needs to know it has <code>area()</code> and <code>perimeter()</code>.</p>
<p>An <strong>abstract class</strong> sits between an interface and a full class. It can hold shared code, but it cannot be created with <code>new</code>, and it may leave some methods for subclasses to write.</p>
<pre><code>public abstract class AbstractShape implements Shape {
    @Override
    public String toString() {
        return name() + ": area=" + area();
    }
}</code></pre>
<p>The <strong>Shapes</strong> lab is a <strong>team lab</strong>. Your instructor has already placed you in a team. Split the files between teammates, use the team chat and the shared team notes, and let your team leader submit.</p>
HTML,
            'sections' => [
                [
                    'title' => '4.1 Interfaces as Contracts',
                    'description' => 'Declare what a class can do, separately from how.',
                    'content' => <<<'HTML'
<h2>Declaring and implementing an interface</h2>
<pre><code>public interface Shape {
    double area();
    double perimeter();
    String name();
}</code></pre>
<ul>
<li>Interface methods are <code>public</code> and abstract unless they are <code>default</code> or <code>static</code>.</li>
<li>A class can implement <strong>many</strong> interfaces: <code>class Circle implements Shape, Comparable&lt;Circle&gt;</code>.</li>
<li>A variable of type <code>Shape</code> can hold any implementing object. That lets one <code>List&lt;Shape&gt;</code> hold circles and rectangles together.</li>
</ul>
HTML,
                ],
                [
                    'title' => '4.2 Abstract Classes vs Interfaces',
                    'description' => 'When to use each one.',
                    'content' => <<<'HTML'
<h2>Choosing between them</h2>
<table>
<thead><tr><th></th><th>Interface</th><th>Abstract class</th></tr></thead>
<tbody>
<tr><td>Fields</td><td>Constants only</td><td>Any fields</td></tr>
<tr><td>Constructors</td><td>No</td><td>Yes</td></tr>
<tr><td>How many per class</td><td>Many</td><td>One</td></tr>
<tr><td>Use it for</td><td>A capability many unrelated classes share</td><td>Shared code for closely related classes</td></tr>
</tbody>
</table>
<p>They work well together. An interface defines the contract, and an abstract class implements the shared part of it once. In the lab, <code>AbstractShape</code> writes <code>toString()</code> one time for every shape.</p>
HTML,
                ],
            ],
            'lab' => [
                'title' => 'Lab 4: Shapes with Interfaces (Team Lab)',
                'description' => "Build a small geometry library as a team.\n\n"
                    ."1. Declare the `Shape` interface with `area()`, `perimeter()` and `name()`.\n"
                    ."2. Make `AbstractShape` an abstract class that implements `Shape` and formats `toString()` for every shape.\n"
                    ."3. Write `Circle` and `Rectangle`, both extending `AbstractShape`.\n"
                    ."4. In `Main`, find the shape with the largest area through the `Shape` interface.\n\n"
                    .'Your instructor formed the teams. Split the files between teammates, plan in the team notes, and talk in the team chat. Your team leader submits for the whole team.',
                'time_limit' => 90,
                'max_attempts' => 2,
                'availability_mode' => 'open',
                'due_in_days' => 21,
                'team_formation' => 'instructor',
                'team_size' => 3,
                'team_name' => 'Team Polymorph',
                'competencies' => ['COMP-JAVA-INHERITANCE'],
                'tasks' => [
                    ['Declare the Shape interface with area(), perimeter() and name()', 'regex:interface\s+Shape\s*\{[^}]*double\s+area\s*\(\s*\)\s*;'],
                    ['Make AbstractShape an abstract class that implements Shape', 'regex:abstract\s+class\s+AbstractShape\s+implements\s+Shape'],
                    ['Make Circle extend AbstractShape', 'regex:class\s+Circle\s+extends\s+AbstractShape'],
                    ['Make Rectangle extend AbstractShape', 'regex:class\s+Rectangle\s+extends\s+AbstractShape'],
                    ['Find the largest shape by comparing area() in Main', 'regex:\.area\s*\(\s*\)\s*>'],
                ],
                'rubric' => 'Deduct when Main depends on Circle or Rectangle instead of Shape to find the largest, or when toString() is repeated in each shape instead of written once in AbstractShape.',
                'expected' => "Circle: area=12.57, perimeter=12.57\nRectangle: area=12.00, perimeter=14.00\nLargest: Circle",
                'files' => [
                    self::file('Main.java', <<<'JAVA'
import java.util.List;

public class Main {
    public static void main(String[] args) {
        List<Shape> shapes = List.of(new Circle(2), new Rectangle(3, 4));

        for (Shape shape : shapes) {
            System.out.println(shape);
        }

        // TODO: find the shape with the largest area, then print "Largest: " + its name()
    }
}

JAVA, <<<'JAVA'
import java.util.List;

public class Main {
    public static void main(String[] args) {
        List<Shape> shapes = List.of(new Circle(2), new Rectangle(3, 4));

        for (Shape shape : shapes) {
            System.out.println(shape);
        }

        Shape largest = shapes.get(0);
        for (Shape shape : shapes) {
            if (shape.area() > largest.area()) {
                largest = shape;
            }
        }
        System.out.println("Largest: " + largest.name());
    }
}

JAVA),
                    self::file('Shape.java', <<<'JAVA'
public interface Shape {
    // TODO: area(), perimeter() and name()
}

JAVA, <<<'JAVA'
public interface Shape {
    double area();

    double perimeter();

    String name();
}

JAVA),
                    self::file('AbstractShape.java', <<<'JAVA'
public class AbstractShape {
    // TODO: make this abstract, implement Shape, and override toString() to return
    //       "<name>: area=<area>, perimeter=<perimeter>" with two decimal places
}

JAVA, <<<'JAVA'
public abstract class AbstractShape implements Shape {
    @Override
    public String toString() {
        return String.format("%s: area=%.2f, perimeter=%.2f", name(), area(), perimeter());
    }
}

JAVA),
                    self::file('Circle.java', <<<'JAVA'
public class Circle {
    // TODO: extend AbstractShape, store the radius, and implement the Shape methods
}

JAVA, <<<'JAVA'
public class Circle extends AbstractShape {
    private final double radius;

    public Circle(double radius) {
        this.radius = radius;
    }

    @Override
    public double area() {
        return Math.PI * radius * radius;
    }

    @Override
    public double perimeter() {
        return 2 * Math.PI * radius;
    }

    @Override
    public String name() {
        return "Circle";
    }
}

JAVA),
                    self::file('Rectangle.java', <<<'JAVA'
public class Rectangle {
    // TODO: extend AbstractShape, store the width and height, and implement the Shape methods
}

JAVA, <<<'JAVA'
public class Rectangle extends AbstractShape {
    private final double width;
    private final double height;

    public Rectangle(double width, double height) {
        this.width = width;
        this.height = height;
    }

    @Override
    public double area() {
        return width * height;
    }

    @Override
    public double perimeter() {
        return 2 * (width + height);
    }

    @Override
    public String name() {
        return "Rectangle";
    }
}

JAVA),
                ],
            ],
        ];
    }

    private function exceptions(): array
    {
        return [
            'title' => 'Module 5: Exception Handling',
            'description' => 'Signal failure with exceptions and recover from it cleanly.',
            'content' => <<<'HTML'
<h2>When something goes wrong</h2>
<p>A method that cannot do its job should not return a made-up value. It <strong>throws</strong> an exception. The caller either <strong>catches</strong> it and recovers, or lets it pass up to its own caller.</p>
<pre><code>try {
    account.withdraw(900);
} catch (InsufficientFundsException e) {
    System.out.println(e.getMessage());
} finally {
    System.out.println("Balance: " + account.getBalance());
}</code></pre>
<p>You can define your own exception types, so the code that catches them knows exactly what failed.</p>
<p>Read the sections, then complete the <strong>Safe Withdrawals</strong> lab.</p>
HTML,
            'sections' => [
                [
                    'title' => '5.1 Checked vs Unchecked Exceptions',
                    'description' => 'Which failures the compiler makes you handle.',
                    'content' => <<<'HTML'
<h2>Two families</h2>
<ul>
<li><strong>Checked</strong> exceptions extend <code>Exception</code>. They are failures a caller should plan for, such as a missing file or too little money. A method must declare them with <code>throws</code>, and callers must catch or declare them.</li>
<li><strong>Unchecked</strong> exceptions extend <code>RuntimeException</code>. They signal programming errors, such as <code>IllegalArgumentException</code> or <code>NullPointerException</code>. The compiler does not force anyone to handle them.</li>
</ul>
<pre><code>public class InsufficientFundsException extends Exception {
    public InsufficientFundsException(double shortfall) {
        super("Insufficient funds: short by " + shortfall);
    }
}</code></pre>
<p>Pass a clear message to <code>super(...)</code>: it is what <code>getMessage()</code> returns.</p>
HTML,
                ],
                [
                    'title' => '5.2 try, catch and finally',
                    'description' => 'Recover from a failure and always clean up.',
                    'content' => <<<'HTML'
<h2>The three blocks</h2>
<ul>
<li><code>try</code> holds the code that might fail. When a statement throws, the rest of the block is skipped.</li>
<li><code>catch (Type e)</code> runs only for that exception type or its subclasses. List specific types before general ones.</li>
<li><code>finally</code> runs whether the <code>try</code> block finished, threw, or returned. Use it to release resources or report state.</li>
</ul>
<h3>Avoid</h3>
<ul>
<li>An empty <code>catch</code> block: it hides the failure.</li>
<li>Catching <code>Exception</code> everywhere: you also catch bugs you never meant to handle.</li>
</ul>
HTML,
                ],
            ],
            'lab' => [
                'title' => 'Lab 5: Safe Withdrawals with Custom Exceptions',
                'description' => "Stop a bank account from going below zero.\n\n"
                    ."1. Make `InsufficientFundsException` a checked exception: extend `Exception`, and build the message `Insufficient funds: short by <amount>`.\n"
                    ."2. Declare `withdraw` with `throws InsufficientFundsException`, and throw it when the amount is more than the balance.\n"
                    ."3. In `Main`, catch the exception and print its message.\n"
                    ."4. Print the final balance in a `finally` block.\n\n"
                    .'You have two attempts. Run the code first and check the balance never goes negative.',
                'time_limit' => 45,
                'max_attempts' => 2,
                'availability_mode' => 'open',
                'due_in_days' => 28,
                'team_formation' => null,
                'team_size' => null,
                'competencies' => ['COMP-JAVA-EXCEPTIONS'],
                'tasks' => [
                    ['Make InsufficientFundsException a checked exception that extends Exception', 'regex:class\s+InsufficientFundsException\s+extends\s+Exception'],
                    ['Declare withdraw with throws InsufficientFundsException', 'regex:withdraw\s*\([^)]*\)\s*throws\s+InsufficientFundsException'],
                    ['Throw InsufficientFundsException when the amount is more than the balance', 'regex:throw\s+new\s+InsufficientFundsException'],
                    ['Catch InsufficientFundsException in Main', 'regex:catch\s*\(\s*InsufficientFundsException'],
                    ['Print the final balance in a finally block', 'regex:finally\s*\{'],
                ],
                'rubric' => 'Deduct when the balance can become negative, when the exception extends RuntimeException, or when the catch block swallows the error without printing it.',
                'expected' => "Balance after withdrawal: 700.00\nInsufficient funds: short by 200.00\nFinal balance: 700.00",
                'files' => [
                    self::file('Main.java', <<<'JAVA'
public class Main {
    public static void main(String[] args) {
        BankAccount account = new BankAccount("Liza", 1000);

        // TODO: withdraw 300 and print "Balance after withdrawal: " with two decimals
        // TODO: then withdraw 900, which must fail
        // TODO: catch the failure and print its message
        // TODO: in a finally block, print "Final balance: " with two decimals
    }
}

JAVA, <<<'JAVA'
public class Main {
    public static void main(String[] args) {
        BankAccount account = new BankAccount("Liza", 1000);

        try {
            account.withdraw(300);
            System.out.println(String.format("Balance after withdrawal: %.2f", account.getBalance()));
            account.withdraw(900);
            System.out.println("This line must not print");
        } catch (InsufficientFundsException e) {
            System.out.println(e.getMessage());
        } finally {
            System.out.println(String.format("Final balance: %.2f", account.getBalance()));
        }
    }
}

JAVA),
                    self::file('InsufficientFundsException.java', <<<'JAVA'
public class InsufficientFundsException {
    // TODO: extend Exception and pass "Insufficient funds: short by <shortfall>"
    //       (two decimal places) to the parent constructor
}

JAVA, <<<'JAVA'
public class InsufficientFundsException extends Exception {
    private final double shortfall;

    public InsufficientFundsException(double shortfall) {
        super(String.format("Insufficient funds: short by %.2f", shortfall));
        this.shortfall = shortfall;
    }

    public double getShortfall() {
        return shortfall;
    }
}

JAVA),
                    self::file('BankAccount.java', <<<'JAVA'
public class BankAccount {
    private final String owner;
    private double balance;

    public BankAccount(String owner, double openingBalance) {
        this.owner = owner;
        this.balance = openingBalance;
    }

    public void deposit(double amount) {
        if (amount <= 0) {
            throw new IllegalArgumentException("A deposit must be positive");
        }
        balance += amount;
    }

    public void withdraw(double amount) {
        // TODO: declare and throw InsufficientFundsException when amount is more than the balance
        balance -= amount;
    }

    public double getBalance() {
        return balance;
    }

    public String getOwner() {
        return owner;
    }
}

JAVA, <<<'JAVA'
public class BankAccount {
    private final String owner;
    private double balance;

    public BankAccount(String owner, double openingBalance) {
        this.owner = owner;
        this.balance = openingBalance;
    }

    public void deposit(double amount) {
        if (amount <= 0) {
            throw new IllegalArgumentException("A deposit must be positive");
        }
        balance += amount;
    }

    public void withdraw(double amount) throws InsufficientFundsException {
        if (amount > balance) {
            throw new InsufficientFundsException(amount - balance);
        }
        balance -= amount;
    }

    public double getBalance() {
        return balance;
    }

    public String getOwner() {
        return owner;
    }
}

JAVA),
                ],
            ],
        ];
    }

    private function collections(): array
    {
        return [
            'title' => 'Module 6: Generics and Collections',
            'description' => 'Write type-safe containers and organise data with List and Map.',
            'content' => <<<'HTML'
<h2>Type-safe containers</h2>
<p><strong>Generics</strong> let a class work with a type chosen by whoever uses it. <code>List&lt;String&gt;</code> holds only strings, so the compiler rejects <code>list.add(42)</code> and you never need a cast to read a value back.</p>
<p>The <strong>Collections Framework</strong> provides ready-made data structures. <code>ArrayList</code> is an ordered, resizable list. <code>HashMap</code> and <code>TreeMap</code> map keys to values. <code>TreeMap</code> keeps its keys sorted.</p>
<pre><code>Map&lt;String, Integer&gt; totals = new TreeMap&lt;&gt;();
totals.merge("Cables", 25, Integer::sum);</code></pre>
<p>The <strong>Inventory</strong> lab is a <strong>team lab</strong> where you <strong>choose your own team</strong>: open the lab and pick your classmates before you start.</p>
HTML,
            'sections' => [
                [
                    'title' => '6.1 Generic Classes and Bounded Types',
                    'description' => 'Write a class that works for many types, within limits.',
                    'content' => <<<'HTML'
<h2>A generic class</h2>
<pre><code>public class Inventory&lt;T extends Item&gt; {
    private final List&lt;T&gt; items = new ArrayList&lt;&gt;();

    public void add(T item) {
        items.add(item);
    }
}</code></pre>
<ul>
<li><code>T</code> is a <strong>type parameter</strong>. The user fills it in: <code>Inventory&lt;Item&gt;</code>.</li>
<li><code>T extends Item</code> is a <strong>bound</strong>. Only <code>Item</code> or its subclasses are allowed, so the class can safely call <code>item.getQuantity()</code>.</li>
<li>The <strong>diamond</strong> <code>new Inventory&lt;&gt;()</code> lets the compiler infer the type from the variable.</li>
</ul>
HTML,
                ],
                [
                    'title' => '6.2 List, Map and Iteration',
                    'description' => 'Choose the right collection and walk through it.',
                    'content' => <<<'HTML'
<h2>Choosing a collection</h2>
<table>
<thead><tr><th>Need</th><th>Use</th></tr></thead>
<tbody>
<tr><td>Items in order, duplicates allowed</td><td><code>ArrayList</code></td></tr>
<tr><td>Look up a value by key</td><td><code>HashMap</code></td></tr>
<tr><td>Keys kept sorted</td><td><code>TreeMap</code></td></tr>
<tr><td>No duplicates</td><td><code>HashSet</code></td></tr>
</tbody>
</table>
<pre><code>for (Map.Entry&lt;String, Integer&gt; entry : totals.entrySet()) {
    System.out.println(entry.getKey() + ": " + entry.getValue());
}</code></pre>
<p>Declare variables with the interface type (<code>List</code>, <code>Map</code>) and create them with a concrete class. You can then change the implementation without touching the rest of the code.</p>
HTML,
                ],
            ],
            'lab' => [
                'title' => 'Lab 6: Generic Inventory with Collections (Team Lab)',
                'description' => "Track a computer lab's equipment with a generic inventory.\n\n"
                    ."1. Make `Inventory` generic: `Inventory<T extends Item>`.\n"
                    ."2. Store the items in a `List<T>`.\n"
                    ."3. Write `totalsByCategory()`, which returns a `Map<String, Integer>` of total quantity per category, sorted by category.\n"
                    ."4. Write `lowStock(int threshold)`, which returns the items with fewer than `threshold` units.\n"
                    ."5. In `Main`, create the inventory with the diamond operator and print the report.\n\n"
                    .'`Item.java` is read-only. Pick your own team when you open the lab: up to three students per team.',
                'time_limit' => 90,
                'max_attempts' => 2,
                'availability_mode' => 'open',
                'due_in_days' => 35,
                'team_formation' => 'students',
                'team_size' => 3,
                'competencies' => ['COMP-JAVA-COLLECTIONS'],
                'tasks' => [
                    ['Make Inventory generic with the bound T extends Item', 'regex:class\s+Inventory\s*<\s*T\s+extends\s+Item\s*>'],
                    ['Store the items in a List<T>', 'regex:List\s*<\s*T\s*>\s+items'],
                    ['Return the total quantity per category as a Map<String, Integer>', 'regex:Map\s*<\s*String\s*,\s*Integer\s*>\s+totalsByCategory'],
                    ['Return the items below a threshold from lowStock(int)', 'regex:lowStock\s*\(\s*int'],
                    ['Create the inventory in Main with the diamond operator', 'regex:new\s+Inventory\s*<\s*>'],
                ],
                'rubric' => 'Deduct for raw types (Inventory or List without a type argument), for casts when reading items back, and for category totals that are not sorted.',
                'expected' => "Items: 4\nCables: 25\nDisplays: 3\nPeripherals: 16\nLow stock: Mouse\nLow stock: Monitor",
                'files' => [
                    self::file('Main.java', <<<'JAVA'
public class Main {
    public static void main(String[] args) {
        // TODO: create an Inventory of Item with the diamond operator, then add:
        //       Keyboard (Peripherals, 12), Mouse (Peripherals, 4),
        //       Monitor (Displays, 3), HDMI Cable (Cables, 25)
        // TODO: print "Items: " + the number of items
        // TODO: print each category total as "<category>: <total>"
        // TODO: print "Low stock: <name>" for every item with fewer than 5 units
    }
}

JAVA, <<<'JAVA'
import java.util.Map;

public class Main {
    public static void main(String[] args) {
        Inventory<Item> stock = new Inventory<>();
        stock.add(new Item("Keyboard", "Peripherals", 12));
        stock.add(new Item("Mouse", "Peripherals", 4));
        stock.add(new Item("Monitor", "Displays", 3));
        stock.add(new Item("HDMI Cable", "Cables", 25));

        System.out.println("Items: " + stock.size());

        for (Map.Entry<String, Integer> entry : stock.totalsByCategory().entrySet()) {
            System.out.println(entry.getKey() + ": " + entry.getValue());
        }

        for (Item item : stock.lowStock(5)) {
            System.out.println("Low stock: " + item.getName());
        }
    }
}

JAVA),
                    self::file('Inventory.java', <<<'JAVA'
public class Inventory {
    // TODO: make this class generic over T extends Item
    // TODO: keep the items in a List<T>
    // TODO: add(T item) and size()
    // TODO: totalsByCategory() returns a sorted Map<String, Integer> of quantity per category
    // TODO: lowStock(int threshold) returns the items with fewer than threshold units
}

JAVA, <<<'JAVA'
import java.util.ArrayList;
import java.util.List;
import java.util.Map;
import java.util.TreeMap;

public class Inventory<T extends Item> {
    private final List<T> items = new ArrayList<>();

    public void add(T item) {
        items.add(item);
    }

    public int size() {
        return items.size();
    }

    public Map<String, Integer> totalsByCategory() {
        Map<String, Integer> totals = new TreeMap<>();
        for (T item : items) {
            totals.merge(item.getCategory(), item.getQuantity(), Integer::sum);
        }
        return totals;
    }

    public List<T> lowStock(int threshold) {
        List<T> low = new ArrayList<>();
        for (T item : items) {
            if (item.getQuantity() < threshold) {
                low.add(item);
            }
        }
        return low;
    }
}

JAVA),
                    self::file('Item.java', <<<'JAVA'
public class Item {
    private final String name;
    private final String category;
    private final int quantity;

    public Item(String name, String category, int quantity) {
        this.name = name;
        this.category = category;
        this.quantity = quantity;
    }

    public String getName() {
        return name;
    }

    public String getCategory() {
        return category;
    }

    public int getQuantity() {
        return quantity;
    }
}

JAVA, readonly: true),
                ],
            ],
        ];
    }

    private function capstone(): array
    {
        return [
            'title' => 'Module 7: Capstone Project',
            'description' => 'Combine everything from the course in one team project.',
            'content' => <<<'HTML'
<h2>Library management system</h2>
<p>The capstone brings the whole course together. Your team builds the core of a library system that lends books and magazines:</p>
<ul>
<li><strong>Classes and encapsulation</strong>: every item keeps its id, title and borrower private.</li>
<li><strong>Interfaces and abstract classes</strong>: a <code>Borrowable</code> contract, implemented once by an abstract <code>LibraryItem</code>.</li>
<li><strong>Inheritance</strong>: books lend for 14 days and magazines for 3, by overriding one method.</li>
<li><strong>Exceptions</strong>: borrowing an item that is out throws <code>ItemUnavailableException</code>.</li>
<li><strong>Collections</strong>: the catalogue is a <code>Map</code> from item id to item.</li>
</ul>
<h3>How teams work here</h3>
<p>The platform drew the capstone teams at random. Use the team notes to plan who writes which file, keep the conversation in the team chat, and agree on a team leader to submit. Each member's share of the code is recorded, so make sure everyone contributes.</p>
<p>You get <strong>one attempt</strong>. Finishing the course's labs with a passing average earns your certificate for this class.</p>
HTML,
            'sections' => [],
            'lab' => [
                'title' => 'Lab 7: Capstone - Library Management System (Team Lab)',
                'description' => "Build the core of a library system as a team.\n\n"
                    ."1. Declare the `Borrowable` interface: `isAvailable()`, `borrow(String member)` and `giveBack()`.\n"
                    ."2. Make `LibraryItem` an abstract class that implements `Borrowable` and keeps the id, title and borrower private.\n"
                    ."3. Make `Book` (14-day loans) and `Magazine` (3-day loans) extend `LibraryItem` and override `loanDays()`.\n"
                    ."4. Throw `ItemUnavailableException` when someone borrows an item that is already out.\n"
                    ."5. Keep the catalogue in `Library` as a `Map<String, LibraryItem>` that remembers insertion order.\n\n"
                    .'`ItemUnavailableException.java` is read-only. Teams were drawn at random. You have one attempt, so run the code and check the output with your team before the leader submits.',
                'time_limit' => 120,
                'max_attempts' => 1,
                'availability_mode' => 'open',
                'due_in_days' => 49,
                'team_formation' => 'random',
                'team_size' => 3,
                'competencies' => ['COMP-JAVA-OOP', 'COMP-JAVA-INHERITANCE', 'COMP-JAVA-EXCEPTIONS', 'COMP-JAVA-COLLECTIONS'],
                'tasks' => [
                    ['Declare the Borrowable interface with a borrow method', 'regex:interface\s+Borrowable\s*\{[^}]*borrow\s*\('],
                    ['Make LibraryItem an abstract class that implements Borrowable', 'regex:abstract\s+class\s+LibraryItem\s+implements\s+Borrowable'],
                    ['Make Book extend LibraryItem', 'regex:class\s+Book\s+extends\s+LibraryItem'],
                    ['Make Magazine extend LibraryItem', 'regex:class\s+Magazine\s+extends\s+LibraryItem'],
                    ['Throw ItemUnavailableException for an item that is already borrowed', 'regex:throw\s+new\s+ItemUnavailableException'],
                    ['Keep the catalogue in a Map<String, LibraryItem>', 'regex:Map\s*<\s*String\s*,\s*LibraryItem\s*>\s+catalog'],
                ],
                'rubric' => 'Deduct when an item can be borrowed twice, when borrower or title are public, when loan days are decided with instanceof instead of overriding, or when the catalogue loses insertion order.',
                'expected' => "Ana borrowed B-001 for 14 days\nNoli Me Tangere is already borrowed by Ana\nAvailable: [Noli Me Tangere, El Filibusterismo, Science Monthly]",
                'files' => [
                    self::file('Main.java', <<<'JAVA'
public class Main {
    public static void main(String[] args) throws ItemUnavailableException {
        Library library = new Library();
        library.addItem(new Book("B-001", "Noli Me Tangere"));
        library.addItem(new Book("B-002", "El Filibusterismo"));
        library.addItem(new Magazine("M-001", "Science Monthly"));

        library.checkout("B-001", "Ana");
        System.out.println("Ana borrowed B-001 for " + library.loanDays("B-001") + " days");

        try {
            library.checkout("B-001", "Ben");
        } catch (ItemUnavailableException e) {
            System.out.println(e.getMessage());
        }

        library.returnItem("B-001");
        System.out.println("Available: " + library.availableTitles());
    }
}

JAVA),
                    self::file('Borrowable.java', <<<'JAVA'
public interface Borrowable {
    // TODO: boolean isAvailable(), void borrow(String member) that may throw
    //       ItemUnavailableException, and void giveBack()
}

JAVA, <<<'JAVA'
public interface Borrowable {
    boolean isAvailable();

    void borrow(String member) throws ItemUnavailableException;

    void giveBack();
}

JAVA),
                    self::file('LibraryItem.java', <<<'JAVA'
public class LibraryItem {
    // TODO: make this abstract and implement Borrowable
    // TODO: private id, title and borrower (null while the item is on the shelf)
    // TODO: borrow() throws ItemUnavailableException when the item is already out
    // TODO: an abstract int loanDays()
}

JAVA, <<<'JAVA'
public abstract class LibraryItem implements Borrowable {
    private final String id;
    private final String title;
    private String borrower;

    protected LibraryItem(String id, String title) {
        this.id = id;
        this.title = title;
    }

    public abstract int loanDays();

    @Override
    public boolean isAvailable() {
        return borrower == null;
    }

    @Override
    public void borrow(String member) throws ItemUnavailableException {
        if (!isAvailable()) {
            throw new ItemUnavailableException(title, borrower);
        }
        borrower = member;
    }

    @Override
    public void giveBack() {
        borrower = null;
    }

    public String getId() {
        return id;
    }

    public String getTitle() {
        return title;
    }
}

JAVA),
                    self::file('Book.java', <<<'JAVA'
public class Book {
    // TODO: extend LibraryItem; books are lent for 14 days
}

JAVA, <<<'JAVA'
public class Book extends LibraryItem {
    public Book(String id, String title) {
        super(id, title);
    }

    @Override
    public int loanDays() {
        return 14;
    }
}

JAVA),
                    self::file('Magazine.java', <<<'JAVA'
public class Magazine {
    // TODO: extend LibraryItem; magazines are lent for 3 days
}

JAVA, <<<'JAVA'
public class Magazine extends LibraryItem {
    public Magazine(String id, String title) {
        super(id, title);
    }

    @Override
    public int loanDays() {
        return 3;
    }
}

JAVA),
                    self::file('Library.java', <<<'JAVA'
public class Library {
    // TODO: a Map<String, LibraryItem> catalog that keeps insertion order
    // TODO: addItem(LibraryItem item)
    // TODO: checkout(String id, String member) throws ItemUnavailableException
    // TODO: returnItem(String id) and loanDays(String id)
    // TODO: availableTitles() returns the titles of the items on the shelf, in catalogue order
}

JAVA, <<<'JAVA'
import java.util.ArrayList;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;

public class Library {
    private final Map<String, LibraryItem> catalog = new LinkedHashMap<>();

    public void addItem(LibraryItem item) {
        catalog.put(item.getId(), item);
    }

    public void checkout(String id, String member) throws ItemUnavailableException {
        find(id).borrow(member);
    }

    public void returnItem(String id) {
        find(id).giveBack();
    }

    public int loanDays(String id) {
        return find(id).loanDays();
    }

    public List<String> availableTitles() {
        List<String> titles = new ArrayList<>();
        for (LibraryItem item : catalog.values()) {
            if (item.isAvailable()) {
                titles.add(item.getTitle());
            }
        }
        return titles;
    }

    private LibraryItem find(String id) {
        LibraryItem item = catalog.get(id);
        if (item == null) {
            throw new IllegalArgumentException("No item with id " + id);
        }
        return item;
    }
}

JAVA),
                    self::file('ItemUnavailableException.java', <<<'JAVA'
public class ItemUnavailableException extends Exception {
    public ItemUnavailableException(String title, String borrower) {
        super(title + " is already borrowed by " + borrower);
    }
}

JAVA, readonly: true),
                ],
            ],
        ];
    }
}
