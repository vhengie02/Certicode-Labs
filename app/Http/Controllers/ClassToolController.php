<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Monitoring, Gradebook and Reports from the instructor's menu. Each belongs to one class, so
 * these addresses ask which class, or open it directly when there is only one.
 */
class ClassToolController extends Controller
{
    /** Tool, as named in routes/web.php => its page for one class, title and subtitle */
    private const TOOLS = [
        'monitoring' => ['classes.telemetry', 'Monitoring', 'Integrity flags and student sessions across a class, or live detail for one lab.'],
        'gradebook' => ['classes.gradebook', 'Gradebook', "Each student's grade on every lab in a class."],
        'reports' => ['classes.report', 'Reports', "Download a class's results as a PDF to print, file or share."],
    ];

    public function __invoke(Request $request, string $tool)
    {
        $user = $request->user();
        abort_unless($user instanceof User && in_array($user->role, ['instructor', 'admin'], true), 403);

        [$page, $title, $subtitle] = self::TOOLS[$tool];

        $classIds = $user->manageableClasses()->limit(2)->pluck('id');
        if ($classIds->count() === 1) {
            return redirect()->route($page, $classIds->first());
        }

        return view('classes.choose', ['page' => $page, 'title' => $title, 'subtitle' => $subtitle, 'hasClasses' => $classIds->isNotEmpty()]);
    }
}
