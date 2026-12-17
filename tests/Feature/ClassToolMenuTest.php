<?php

namespace Tests\Feature;

use App\Models\SchoolClass;
use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Monitoring, Gradebook and Reports in the instructor's menu, and the class picker on each.
 */
class ClassToolMenuTest extends TestCase
{
    use RefreshDatabase;

    private User $instructor;

    private SchoolClass $java;

    protected function setUp(): void
    {
        parent::setUp();

        $this->instructor = $this->user('Prof', 'instructor');
        $this->java = $this->schoolClass('Java Programming', 'JAVA-101');
    }

    /** @return array<string, array{string, string, string}> menu label, menu route, class page route */
    public static function tools(): array
    {
        return [
            'monitoring' => ['Monitoring', 'monitoring.index', 'classes.telemetry'],
            'gradebook' => ['Gradebook', 'gradebook.index', 'classes.gradebook'],
            'reports' => ['Reports', 'reports.index', 'classes.report'],
        ];
    }

    private function user(string $name, string $role): User
    {
        return User::create(['name' => $name, 'email' => strtolower($name).'@example.com', 'password' => bcrypt('password'), 'role' => $role]);
    }

    private function schoolClass(string $name, string $code, array $attributes = []): SchoolClass
    {
        return SchoolClass::create($attributes + ['name' => $name, 'code' => $code, 'instructor_id' => $this->instructor->id]);
    }

    /** @return array<string, string> href => text of the links matched by an XPath query, in page order */
    private function links(TestResponse $response, string $query): array
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8"?>'.$response->getContent());

        $links = [];
        foreach ((new DOMXPath($document))->query($query) as $link) {
            /** @var DOMElement $link */
            $links[$link->getAttribute('href')] = trim(preg_replace('/\s+/', ' ', $link->textContent));
        }

        return $links;
    }

    private function menu(TestResponse $response, string $condition = ''): array
    {
        return $this->links($response, "//nav[@id='staggered-menu-panel']//a{$condition}");
    }

    private function picker(TestResponse $response, string $condition = ''): array
    {
        return $this->links($response, "//*[@data-class-picker]//a{$condition}");
    }

    #[DataProvider('tools')]
    public function test_the_instructor_menu_links_to_the_tool(string $label, string $index): void
    {
        $menu = $this->menu($this->actingAs($this->instructor)->get(route('dashboard'))->assertOk());

        $this->assertSame($label, $menu[route($index)] ?? null);
    }

    public function test_students_and_admins_do_not_get_the_instructor_links(): void
    {
        foreach (['student', 'admin'] as $role) {
            $menu = $this->menu($this->actingAs($this->user(ucfirst($role), $role))->get(route('classes.index'))->assertOk());

            $this->assertNotEmpty($menu);
            foreach (self::tools() as [, $index]) {
                $this->assertArrayNotHasKey(route($index), $menu, "{$role} should not see {$index}");
            }
        }
    }

    #[DataProvider('tools')]
    public function test_with_several_classes_the_tool_asks_which_one(string $label, string $index, string $page): void
    {
        $python = $this->schoolClass('Python Basics', 'PY-101');

        $response = $this->actingAs($this->instructor)->get(route($index))->assertOk()->assertSee('Choose a class');

        $this->assertEqualsCanonicalizing(
            [route($page, $this->java->id), route($page, $python->id)],
            array_keys($this->picker($response)),
        );
        $this->assertSame([route($index) => $label], $this->menu($response, "[@aria-current='page']"));
    }

    #[DataProvider('tools')]
    public function test_with_one_class_the_tool_opens_it(string $label, string $index, string $page): void
    {
        $this->actingAs($this->instructor)->get(route($index))->assertRedirect(route($page, $this->java->id));
    }

    #[DataProvider('tools')]
    public function test_without_classes_the_tool_offers_to_create_one(string $label, string $index): void
    {
        $this->java->delete();

        $response = $this->actingAs($this->instructor)->get(route($index))->assertOk()
            ->assertSee('You have no classes yet')
            ->assertSee(route('classes.create'));

        $this->assertSame([], $this->picker($response));
    }

    #[DataProvider('tools')]
    public function test_the_class_page_switches_between_the_instructors_own_classes(string $label, string $index, string $page): void
    {
        $python = $this->schoolClass('Python Basics', 'PY-101');
        $this->schoolClass('Someone Elses', 'OTHER-1', ['instructor_id' => $this->user('Other', 'instructor')->id]);

        $response = $this->actingAs($this->instructor)->get(route($page, $this->java->id))->assertOk();

        $this->assertEqualsCanonicalizing(
            [route($page, $this->java->id), route($page, $python->id)],
            array_keys($this->picker($response)),
        );
        $this->assertSame([route($page, $this->java->id)], array_keys($this->picker($response, "[@aria-current='page']")));
        // The menu marks the tool, not Classes
        $this->assertSame([route($index) => $label], $this->menu($response, "[@aria-current='page']"));
    }

    public function test_admins_can_switch_to_any_class_and_keep_classes_marked_in_the_menu(): void
    {
        $theirs = $this->schoolClass('Someone Elses', 'OTHER-1', ['instructor_id' => $this->user('Other', 'instructor')->id]);

        $response = $this->actingAs($this->user('Boss', 'admin'))->get(route('classes.gradebook', $this->java->id))->assertOk();

        $this->assertEqualsCanonicalizing(
            [route('classes.gradebook', $this->java->id), route('classes.gradebook', $theirs->id)],
            array_keys($this->picker($response)),
        );
        $this->assertSame([route('classes.index') => 'Classes'], $this->menu($response, "[@aria-current='page']"));
    }

    public function test_ended_classes_are_listed_last_and_labelled(): void
    {
        $this->java->update(['status' => 'completed']);
        $this->schoolClass('Python Basics', 'PY-101');
        $this->schoolClass('Alpha', 'A-1', ['scheduled_end_date' => now()->subDay()]);

        $labels = array_values($this->picker($this->actingAs($this->instructor)->get(route('monitoring.index'))->assertOk()));

        $this->assertStringContainsString('Python Basics', $labels[0]);
        $this->assertStringNotContainsString('Ended', $labels[0]);
        $this->assertStringContainsString('Ended', $labels[1]);
        $this->assertStringContainsString('Ended', $labels[2]);
    }

    #[DataProvider('tools')]
    public function test_the_tool_is_for_staff_only(string $label, string $index): void
    {
        $this->get(route($index))->assertRedirect(route('login'));
        $this->actingAs($this->user('Sam', 'student'))->get(route($index))->assertForbidden();
    }
}
