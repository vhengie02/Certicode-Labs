<?php

namespace Tests\Feature;

use App\Models\Laboratory;
use App\Models\LabSession;
use App\Models\Module;
use App\Models\SchoolClass;
use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Things that are out of sight but still widened the page on a phone, so it scrolled sideways.
 */
class PhoneOverflowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * sr-only text is absolutely positioned. A scrolling table only clips it when the scroll box,
     * or something inside it, is positioned; otherwise it sticks out of the page instead.
     */
    public function test_scrolling_tables_clip_their_screen_reader_text(): void
    {
        $user = fn (string $name, string $role) => User::create(['name' => $name, 'email' => strtolower($name).'@example.com', 'password' => bcrypt('password'), 'role' => $role]);
        $admin = $user('Boss', 'admin');
        $student = $user('Sam', 'student');
        $class = SchoolClass::create(['name' => 'Java 101', 'code' => 'JAVA-101', 'instructor_id' => $user('Prof', 'instructor')->id]);
        $module = Module::create(['class_id' => $class->id, 'title' => 'Loops', 'content' => 'x']);
        $lab = Laboratory::create(['module_id' => $module->id, 'title' => 'FizzBuzz', 'description' => 'x', 'time_limit' => 30, 'tasks_definition' => []]);
        LabSession::create(['lab_id' => $lab->id, 'user_id' => $student->id, 'status' => 'in_progress', 'started_at' => now()]);

        foreach ([route('classes.telemetry', $class->id), route('admin.users.index')] as $url) {
            $document = new DOMDocument;
            @$document->loadHTML($this->actingAs($admin)->get($url)->assertOk()->getContent());
            $hasClass = fn (string $class) => "contains(concat(' ', normalize-space(@class), ' '), ' {$class} ')";
            $hidden = (new DOMXPath($document))->query("//*[{$hasClass('overflow-x-auto')}]//*[{$hasClass('sr-only')}]");

            $this->assertGreaterThan(0, $hidden->length, "{$url} has no screen reader text in a scrolling table");
            foreach ($hidden as $element) {
                $this->assertTrue($this->isClipped($element), "\"{$element->textContent}\" escapes its scrolling table on {$url}");
            }
        }
    }

    private function isClipped(DOMElement $element): bool
    {
        for ($box = $element->parentNode; $box instanceof DOMElement; $box = $box->parentNode) {
            $classes = preg_split('/\s+/', $box->getAttribute('class'));
            if (in_array('relative', $classes, true)) {
                return true;
            }
            if (in_array('overflow-x-auto', $classes, true)) {
                return false;
            }
        }

        return false;
    }

    /**
     * A bubble that is only invisible still takes up room past the edge of the screen.
     */
    public function test_closed_info_tips_take_no_room(): void
    {
        $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));

        $this->assertMatchesRegularExpression('/\n\s*\.info-tip-bubble \{[^}]*\bdisplay: none;/', $layout);
        $this->assertMatchesRegularExpression('/\.info-tip:focus-within \.info-tip-bubble \{[^}]*\bdisplay: block;/', $layout);
    }
}
