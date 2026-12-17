<?php

namespace App\Http\Controllers;

use App\Models\SchoolClass;
use App\Support\ClassReport;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * A class's PDF report: the instructor picks the sections and a date range, then downloads it.
 * Only the class's instructor and admins may. Each download is logged.
 */
class ClassReportController extends Controller
{
    use Concerns\AuthorizesClassAccess;

    public function show(int $class_id)
    {
        return view('classes.report', ['class' => $this->managedClass($class_id)]);
    }

    public function download(Request $request, int $class_id): Response
    {
        $class = $this->managedClass($class_id);

        $choices = $request->validate([
            'sections' => ['required', 'array'],
            'sections.*' => ['string', Rule::in(array_keys(ClassReport::SECTIONS))],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
        ], [
            'sections.required' => 'Choose at least one section.',
            'to.after_or_equal' => 'The end date must be on or after the start date.',
        ], ['from' => 'start date', 'to' => 'end date', 'sections.*' => 'section']);

        $report = ClassReport::for($class, $choices['sections'], $choices['from'] ?? null, $choices['to'] ?? null);
        $pdf = $report->pdf();

        Log::info('Class report downloaded', [
            'user_id' => $request->user()->id,
            'class_id' => $class->id,
            'sections' => $report->sections,
            'from' => $report->from,
            'to' => $report->to,
        ]);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename={$report->fileName()}",
        ]);
    }

    private function managedClass(int $class_id): SchoolClass
    {
        $class = SchoolClass::findOrFail($class_id);
        $this->authorizeClassManager($class);

        return $class;
    }
}
