<?php

namespace App\Http\Controllers;

use App\Models\Assignment;
use App\Models\Section;
use App\Services\SectionCopyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

/**
 * Access to the source section is checked by the faculty.resource middleware;
 * the targets are checked by SectionCopyService.
 */
class SectionCopyController extends Controller
{
    public function __construct(private SectionCopyService $copier) {}

    public function targets(Request $request, string $sectionId): JsonResponse
    {
        $source = $this->resolveSection($sectionId);

        return response()->json([
            'success' => true,
            'message' => 'Sections loaded.',
            'data' => $this->copier->targets($request->user(), $source)
                ->map(fn (Section $section) => [
                    'id' => Crypt::encryptString((string) $section->id),
                    'name' => $section->name,
                    'subject' => $section->subject?->code,
                    'semester' => $section->semester?->name,
                    'same_subject' => $section->subject_id === $source->subject_id,
                ]),
        ]);
    }

    public function components(Request $request, string $sectionId): JsonResponse
    {
        $source = $this->resolveSection($sectionId);

        $validated = $request->validate([
            'section_ids' => ['required', 'array', 'min:1', 'max:50'],
            'section_ids.*' => ['required', 'string'],
        ]);

        $targets = $this->copier->resolveTargets($request->user(), $source, $validated['section_ids']);
        $components = $source->gradingComponents()->get();

        if ($components->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'This section has no grading components to copy.',
            ], 422);
        }

        $results = $targets->map(fn (Section $target) => [
            'section' => trim(($target->subject?->code ?? '').' '.$target->name),
            ...$this->copier->addMissingComponents($components, $target),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Grading setup copied.',
            'data' => $results,
        ]);
    }

    public function assignment(Request $request, string $id): JsonResponse
    {
        try {
            $assignmentId = Crypt::decryptString($id);
        } catch (\Throwable) {
            abort(404);
        }

        $assignment = Assignment::query()->with('section')->findOrFail($assignmentId);

        $validated = $request->validate([
            'section_ids' => ['required', 'array', 'min:1', 'max:50'],
            'section_ids.*' => ['required', 'string'],
            'due_date' => ['nullable', 'date'],
            'answer_release_at' => ['nullable', 'date'],
            'create_component' => ['required', 'boolean'],
        ]);

        $targets = $this->copier->resolveTargets($request->user(), $assignment->section, $validated['section_ids']);

        $options = [
            'due_date' => $validated['due_date'] ?? null,
            'answer_release_at' => $validated['answer_release_at'] ?? null,
            'create_component' => (bool) $validated['create_component'],
        ];

        $results = $targets->map(fn (Section $target) => [
            'section' => trim(($target->subject?->code ?? '').' '.$target->name),
            ...$this->copier->copyAssignment($assignment, $target, $options),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Assignment copy finished.',
            'data' => $results,
        ]);
    }

    private function resolveSection(string $encryptedId): Section
    {
        try {
            $id = Crypt::decryptString($encryptedId);
        } catch (\Throwable) {
            abort(404);
        }

        return Section::query()->findOrFail($id);
    }
}
