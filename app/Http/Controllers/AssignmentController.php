<?php

namespace App\Http\Controllers;

use App\Models\Assignment;
use App\Models\AssignmentQuestion;
use App\Models\GradingComponent;
use App\Models\GradingItem;
use App\Models\Section;
use App\Models\Module;
use App\Services\AIGraderService;
use App\Services\AssessmentQuestionService;
use App\Services\LobbyService;
use App\Services\PdfCodeLayout;
use App\Services\RichTextSanitizer;
use App\Services\StudentNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Smalot\PdfParser\Document;
use Smalot\PdfParser\Parser;

class AssignmentController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Resolvers
    |--------------------------------------------------------------------------
    */

    private function resolveSection(string $id): Section
    {
        try {
            $sectionId = Crypt::decryptString($id);

            return Section::findOrFail($sectionId);
        } catch (\Throwable $e) {
            abort(404);
        }
    }

    private function resolveAssignment(string $id): Assignment
    {
        try {
            $assignmentId = Crypt::decryptString($id);

            return Assignment::findOrFail($assignmentId);
        } catch (\Throwable $e) {
            abort(404);
        }
    }

    private function resolveModule(string $id): Module
    {
        try {
            $moduleId = Crypt::decryptString($id);

            return Module::findOrFail($moduleId);
        } catch (\Throwable $e) {
            abort(404);
        }
    }

    private function resolveGradingComponent(string $id): GradingComponent
    {
        try {
            $componentId = Crypt::decryptString($id);

            return GradingComponent::findOrFail($componentId);
        } catch (\Throwable $e) {
            abort(404);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Pagination
    |--------------------------------------------------------------------------
    */

    private function paginationData($paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
            'has_more_pages' => $paginator->hasMorePages(),
            'next_page_url' => $paginator->nextPageUrl(),
            'previous_page_url' => $paginator->previousPageUrl(),
            'first_page_url' => $paginator->url(1),
            'last_page_url' => $paginator->url(
                $paginator->lastPage()
            ),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Pages
    |--------------------------------------------------------------------------
    */

    public function index(string $sectionId): Response
    {
        $section = $this->resolveSection($sectionId);

        $section->load([
            'subject',
            'semester',
        ]);

        return Inertia::render('assignments/Index', [
            'section' => $this->transformSection($section),
            'standings' => array_map(
                fn (array $row) => array_diff_key($row, ['student_id' => 0]),
                app(LobbyService::class)->standings($section)
            ),
        ]);
    }

    public function create(string $sectionId): Response
    {
        $section = $this->resolveSection($sectionId);

        $section->load([
            'subject',
            'semester',
        ]);

        return Inertia::render('assignments/Form', [
            'section' => $this->transformSection($section),
            'modules' => $this->getSectionModules($section),
            'components' => $this->getSectionComponents($section),
            'form_key' => $this->formKey($section->id, null),
        ]);
    }

    public function show(string $id): Response
    {
        $assignment = $this->resolveAssignment($id);

        // Submit saved drafts of attempts whose time ran out unattended.
        app(\App\Services\ExamAttemptService::class)->finalizeExpired($assignment->id);

        $assignment->load([
            'section.subject',
            'section.semester',
            'questions.choices',
            'module',
            'gradingComponent',
        ]);

        $assignment->loadCount('submissions');

        return Inertia::render('assignments/ViewAssignment', [
            'assignment' => $this->transformAssignment(
                $assignment,
                true
            ),
            'plagiarismRan' => $assignment
                ->plagiarismReports()
                ->exists(),
        ]);
    }

    /**
     * Stable, non-reversible key for the form's in-tab recovery copy.
     * Encrypted ids change on every page load, so they cannot be used.
     */
    private function formKey(int $sectionId, ?int $assignmentId): string
    {
        return substr(hash_hmac(
            'sha256',
            'assignment-form:'.auth()->id().':'.$sectionId.':'.($assignmentId ?? 'new'),
            (string) config('app.key')
        ), 0, 32);
    }

    public function edit(string $id): Response
    {
        $assignment = $this->resolveAssignment($id);

        $assignment->load([
            'section.subject',
            'section.semester',
            'questions.choices',
            'module',
            'gradingComponent',
        ]);

        $assignment->loadCount('submissions');

        $section = $assignment->section;

        /*
        |--------------------------------------------------------------------------
        | Encrypt the grading component ID ONCE
        |--------------------------------------------------------------------------
        */

        $encryptedComponentId = null;

        if ($assignment->gradingComponent) {
            $encryptedComponentId = Crypt::encryptString(
                (string) $assignment->gradingComponent->id
            );
        }

        return Inertia::render('assignments/Form', [
            'form_key' => $this->formKey($section->id, $assignment->id),

            'assignment' => $this->transformAssignment(
                $assignment,
                true,
                $encryptedComponentId
            ),

            'section' =>
                $this->transformSection($section),

            'modules' =>
                $this->getSectionModules($section),

            'components' =>
                $this->getSectionComponents(
                    $section,
                    $assignment->gradingComponent?->id,
                    $encryptedComponentId
                ),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Assignment Data
    |--------------------------------------------------------------------------
    */

    public function data(
        Request $request,
        string $sectionId
    ): JsonResponse {
        try {
            $section = $this->resolveSection($sectionId);

            $query = $section->assignments()
                ->withCount('submissions');

            if ($search = $request->get('search')) {
                $query->where(
                    'title',
                    'like',
                    "%{$search}%"
                );
            }

            $perPage = min(
                max(
                    $request->integer('per_page', 20),
                    1
                ),
                100
            );

            $page = max(
                $request->integer('page', 1),
                1
            );

            $assignments = $query
                ->latest('created_at')
                ->paginate(
                    perPage: $perPage,
                    page: $page
                )
                ->withQueryString();

            $assignments->through(
                fn (Assignment $assignment) =>
                    $this->transformAssignmentList($assignment)
            );

            return response()->json([
                'success' => true,
                'message' => 'Assignments retrieved successfully.',
                'data' => $assignments->items(),
                'pagination' => $this->paginationData($assignments),
                'filters' => [
                    'search' => $request->get('search'),
                ],
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve assignments.',
                'data' => [],
                'pagination' => null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Submission Data
    |--------------------------------------------------------------------------
    */

    public function submissionsData(
        Request $request,
        string $id
    ): JsonResponse {
        try {
            $assignment = $this->resolveAssignment($id);

            app(\App\Services\ExamAttemptService::class)->finalizeExpired($assignment->id);

            $query = $assignment->submissions()
                ->withCount([
                    'proctoringEvents as proctoring_events_count',

                    'proctoringEvents as proctoring_alerts_count' =>
                        function ($query) {
                            $query->whereIn('event_type', [
                                'tab_hidden',
                                'window_resized',
                                'fullscreen_exited',
                                'fullscreen_denied',
                                'copy_detected',
                                'paste_detected',
                                'cut_detected',
                                'context_menu_used',
                                'print_screen_suspected',
                                'camera_permission_denied',
                            ]);
                        },
                ])
                ->with([
                    'student',
                    'grade',
                    'aiFeedback',
                    'proctoringEvents' => function ($query) {
                        $query->latest();
                    },
                ]);

            /*
            |--------------------------------------------------------------------------
            | Search
            |--------------------------------------------------------------------------
            */

            $search = trim(
                (string) $request->get('search', '')
            );

            if ($search !== '') {
                $query->whereHas(
                    'student',
                    function ($studentQuery) use ($search) {
                        $studentQuery->where(function ($query) use ($search) {
                            /*
                            |----------------------------------------------------------
                            | First Name
                            |----------------------------------------------------------
                            */

                            $query->where(
                                'first_name',
                                'like',
                                "%{$search}%"
                            )

                            /*
                            |----------------------------------------------------------
                            | Last Name
                            |----------------------------------------------------------
                            */

                            ->orWhere(
                                'last_name',
                                'like',
                                "%{$search}%"
                            )

                            /*
                            |----------------------------------------------------------
                            | Student Number
                            |----------------------------------------------------------
                            */

                            ->orWhere(
                                'student_no',
                                'like',
                                "%{$search}%"
                            )

                            /*
                            |----------------------------------------------------------
                            | Email
                            |----------------------------------------------------------
                            */

                            ->orWhere(
                                'email',
                                'like',
                                "%{$search}%"
                            )

                            /*
                            |----------------------------------------------------------
                            | Full Name
                            |----------------------------------------------------------
                            |
                            | Allows:
                            |
                            | "Juspher Destajo"
                            | "Destajo Juspher"
                            |
                            */

                            ->orWhere(function ($nameQuery) use ($search) {
                                foreach (preg_split('/\s+/', trim($search), -1, PREG_SPLIT_NO_EMPTY) as $term) {
                                    $nameQuery->where(function ($partQuery) use ($term) {
                                        $partQuery->where('first_name', 'like', "%{$term}%")
                                            ->orWhere('last_name', 'like', "%{$term}%");
                                    });
                                }
                            });
                        });
                    }
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Pagination
            |--------------------------------------------------------------------------
            */

            $perPage = min(
                max(
                    $request->integer('per_page', 20),
                    1
                ),
                100
            );

            $page = max(
                $request->integer('page', 1),
                1
            );

            $submissions = $query
                ->latest('submitted_at')
                ->paginate(
                    perPage: $perPage,
                    page: $page
                )
                ->withQueryString();

            /*
            |--------------------------------------------------------------------------
            | Transform
            |--------------------------------------------------------------------------
            */

            $submissions->through(
                fn ($submission) =>
                    $this->transformSubmission($submission)
            );

            /*
            |--------------------------------------------------------------------------
            | Response
            |--------------------------------------------------------------------------
            */

            return response()->json([
                'success' => true,

                'message' =>
                    'Submissions retrieved successfully.',

                'data' =>
                    $submissions->items(),

                'pagination' =>
                    $this->paginationData(
                        $submissions
                    ),

                'status_counts' => $assignment->submissions()
                    ->selectRaw('status, COUNT(*) as aggregate')
                    ->groupBy('status')
                    ->pluck('aggregate', 'status'),

                'filters' => [
                    'search' =>
                        $search ?: null,

                    'per_page' =>
                        $perPage,

                    'page' =>
                        $page,
                ],
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,

                'message' =>
                    'Failed to retrieve submissions.',

                'data' => [],

                'pagination' => null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Store
    |--------------------------------------------------------------------------
    */

    public function store(
        Request $request,
        string $sectionId
    ): JsonResponse {
        $section = $this->resolveSection($sectionId);

        if (! $section->gradingComponents()->exists()) {
            return response()->json([
                'success' => false,
                'message' =>
                    'Please set up your grading components before creating an assignment.',
            ], 422);
        }

        $validated = $this->validateAssignment(
            $request,
            $section
        );

        $assignment = DB::transaction(
            function () use (
                $request,
                $section,
                $validated
            ) {
                $assignment = $section
                    ->assignments()
                    ->create($validated);

                if ($assignment->isQuestionBased()) {
                    app(AssessmentQuestionService::class)->sync(
                        $assignment,
                        $this->incomingQuestions(
                            $request,
                            $validated
                        )
                    );
                }

                $this->syncGradingItem($assignment);

                return $assignment;
            }
        );

        $assignment->load([
            'section.subject',
            'section.semester',
            'questions.choices',
            'module',
            'gradingComponent',
        ]);

        $assignment->loadCount('submissions');

        return response()->json([
            'success' => true,
            'message' => 'Assignment created successfully.',
            'data' => $this->transformAssignment(
                $assignment,
                true
            ),
        ], 201);
    }

    /*
    |--------------------------------------------------------------------------
    | Update
    |--------------------------------------------------------------------------
    */

    public function update(
        Request $request,
        string $id,
        StudentNotificationService $notifications
    ): JsonResponse {
        $assignment = $this->resolveAssignment($id);

        $section = $assignment->section;

        $questions = app(AssessmentQuestionService::class);

        $wasPublished = false;

        $assignment = DB::transaction(
            function () use (
                $request,
                $assignment,
                $section,
                $questions,
                &$wasPublished
            ) {
                /*
                 * Lock the assignment row. Submission creation takes a
                 * shared lock on the same row, so an edit and a student's
                 * first submission cannot interleave: whichever commits
                 * first is seen by the other.
                 */
                $locked = Assignment::query()
                    ->whereKey($assignment->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $wasPublished = (bool) $locked->is_published;

                // Validate against the locked, current row: fallbacks to
                // stored values and the checks below never use a stale copy.
                $validated = $this->validateAssignment(
                    $request,
                    $section,
                    $locked
                );

                $incomingQuestions = in_array($validated['type'], ['mcq', 'mixed'], true)
                    ? $this->incomingQuestions($request, $validated)
                    : null;

                $hasSubmissions = $locked->submissions()->exists();

                if ($hasSubmissions) {
                    $questions->assertStructureUnchanged(
                        $locked,
                        $validated['type'],
                        isset($validated['max_score'])
                            ? (float) $validated['max_score']
                            : null,
                        $incomingQuestions
                    );

                    $questions->assertExamSettingsUnchanged(
                        $locked,
                        $validated
                    );
                }

                $locked->update($validated);

                if ($hasSubmissions) {
                    // Structure is identical by the check above; leave the
                    // question and choice rows untouched.
                } elseif ($incomingQuestions !== null) {
                    $questions->sync($locked, $incomingQuestions);
                } else {
                    $locked->questions()->delete();
                }

                $this->syncGradingItem($locked);

                return $locked;
            }
        );

        if ($assignment->is_published) {
            $this->notifyAssignmentStudents(
                $assignment,
                $notifications,
                $wasPublished
            );
        }

        $assignment->load([
            'section.subject',
            'section.semester',
            'questions.choices',
            'module',
            'gradingComponent',
        ]);

        $assignment->loadCount('submissions');

        return response()->json([
            'success' => true,
            'message' => 'Assignment updated successfully.',
            'data' => $this->transformAssignment(
                $assignment,
                true
            ),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Delete
    |--------------------------------------------------------------------------
    */

    public function destroy(string $id): JsonResponse
    {
        $assignment = $this->resolveAssignment($id);

        /*
         * Deleting an assignment cascades to its questions and student
         * submissions, so it is only allowed before anyone has submitted.
         */
        $deleted = DB::transaction(function () use ($assignment) {
            $locked = Assignment::query()
                ->whereKey($assignment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->submissions()->exists()) {
                return false;
            }

            $locked->delete();

            return true;
        });

        if (! $deleted) {
            return response()->json([
                'success' => false,
                'message' => 'This assignment has student submissions and cannot be deleted. Unpublish it instead to hide it from students.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Assignment deleted successfully.',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Publish
    |--------------------------------------------------------------------------
    */

    public function togglePublish(
        string $id,
        StudentNotificationService $notifications
    ): JsonResponse
    {
        $assignment = $this->resolveAssignment($id);
        $wasPublished = $assignment->is_published;

        $assignment->update([
            'is_published' => ! $assignment->is_published,
        ]);

        if (! $wasPublished && $assignment->is_published) {
            $this->notifyAssignmentStudents(
                $assignment,
                $notifications,
                false
            );
        }

        return response()->json([
            'success' => true,
            'message' => $assignment->is_published
                ? 'Assignment published.'
                : 'Assignment set to draft.',
            'data' => [
                'is_published' =>
                    (bool) $assignment->is_published,
            ],
        ]);
    }

    private function notifyAssignmentStudents(
        Assignment $assignment,
        StudentNotificationService $notifications,
        bool $isUpdate
    ): void {
        $assignment->loadMissing('section');

        $notifications->notifySectionStudents(
            (int) $assignment->section_id,
            [
                'type' => 'assignment',
                'title' => $isUpdate
                    ? 'Assignment updated'
                    : 'New assignment posted',
                'message' => $isUpdate
                    ? "{$assignment->title} was updated. Review the latest instructions and due date."
                    : "{$assignment->title} is available in {$assignment->section->name}.",
                'url' => '/my-sections/' . Crypt::encryptString((string) $assignment->section_id) . '/assignments',
            ]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Import PDF
    |--------------------------------------------------------------------------
    */

    public function importPdf(
        Request $request,
        string $sectionId,
        Parser $parser,
        AIGraderService $ai
    ): JsonResponse {
        $this->resolveSection($sectionId);

        $validated = $request->validate([
            'document' => [
                'required',
                'file',
                'mimes:pdf',
                'max:10240',
            ],
        ]);

        // A long quiz can take more than PHP's default time limit.
        set_time_limit(300);

        try {
            $document = $parser->parseFile(
                $validated['document']->getRealPath()
            );

            $text = trim(
                $document->getText()
            );

            if ($text === '') {
                return response()->json([
                    'success' => false,
                    'message' =>
                        'The PDF does not contain readable text.',
                ], 422);
            }

            if (mb_strlen($text) > 120000) {
                $text = mb_substr(
                    $text,
                    0,
                    120000
                );
            }

            $draft = $ai->createAssignmentDraft(
                $text,
                $validated['document']->get() ?: null
            );

            if (isset($draft['error'])) {
                return response()->json([
                    'success' => false,
                    'message' => $draft['error'],
                ], 422);
            }

            return response()->json([
                'success' => true,
                'message' =>
                    'Assignment draft generated successfully.',
                'data' => $this->restoreCodeChoices(
                    $this->transformImportedDraft($draft),
                    $document
                ),
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' =>
                    'The PDF could not be processed. Please check the file and try again.',
            ], 422);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Validation
    |--------------------------------------------------------------------------
    */

    private function validateAssignment(
        Request $request,
        Section $section,
        ?Assignment $assignment = null
    ): array {
        $hasQuestionSkippingInput = $request->exists('allow_question_skipping');
        $requestedQuestionSkipping = $hasQuestionSkippingInput
            ? $request->input('allow_question_skipping')
            : null;

        $request->merge([
            'proctoring_enabled' =>
                $request->boolean(
                    'proctoring_enabled'
                ),
            'allow_question_skipping' =>
                $requestedQuestionSkipping
                ?? $assignment?->allow_question_skipping
                ?? false,
        ]);

        $validated = $request->validate([
            'title' =>
                'required|string|max:255',

            'instructions' =>
                'required|string',

            'type' =>
                'required|in:essay,mcq,code,mixed',

            'period' =>
                'nullable|in:midterm,finals',

            'category' =>
                'nullable|in:quiz,exam,activity,project',

            'component_id' =>
                'nullable|string',

            'due_date' =>
                'nullable|date',

            'max_score' =>
                'exclude_if:type,mixed|required|numeric|min:1',

            'passing_score' =>
                'nullable|numeric|min:0',

            'is_published' =>
                'boolean',

            'rubric' =>
                'nullable|string',

            'language' =>
                'nullable|string|max:30',

            'answer_release_at' =>
                'nullable|date',

            'module_id' =>
                'nullable|string',

            'duration_minutes' =>
                'nullable|integer|min:1|max:600',

            'proctoring_enabled' =>
                ['required', 'boolean'],

            'allow_question_skipping' =>
                ['required', 'boolean'],

            'questions' =>
                'nullable|array',

            'questions.*.id' =>
                'exclude_if:type,mixed|nullable|string',

            'questions.*.question' =>
                'exclude_if:type,mixed|required_if:type,mcq|string',

            'questions.*.points' =>
                'exclude_if:type,mixed|nullable|numeric|min:0.5',

            'questions.*.choices' =>
                'exclude_if:type,mixed|required_if:type,mcq|array|min:2',

            'questions.*.choices.*.id' =>
                'exclude_if:type,mixed|nullable|string',

            'questions.*.choices.*.choice_text' =>
                'exclude_if:type,mixed|required|string',

            'questions.*.choices.*.is_correct' =>
                'exclude_if:type,mixed|boolean',
        ]);

        $isProctoredMcq = in_array($validated['type'] ?? null, ['mcq', 'mixed'], true)
            && (bool) $validated['proctoring_enabled'];

        $validated['allow_question_skipping'] = $assignment
            ? ($isProctoredMcq && $hasQuestionSkippingInput
                ? (bool) $validated['allow_question_skipping']
                : (bool) $assignment->allow_question_skipping)
            : ($isProctoredMcq && (bool) $validated['allow_question_skipping']);

        $richText = app(RichTextSanitizer::class);
        $validated['instructions'] = $richText->sanitize($validated['instructions']);

        if ($richText->toPlainText($validated['instructions']) === '') {
            throw ValidationException::withMessages([
                'instructions' => 'Instructions must contain readable text.',
            ]);
        }

        if (array_key_exists('rubric', $validated)) {
            $validated['rubric'] = $richText->sanitize($validated['rubric']);

            if ($richText->toPlainText($validated['rubric']) === '') {
                $validated['rubric'] = null;
            }
        }

        $contentErrors = [];

        // strlen measures the bytes of the sanitized UTF-8 value, including markup.
        foreach (['instructions' => 48000, 'rubric' => 16000] as $field => $limit) {
            if (array_key_exists($field, $validated) && strlen((string) $validated[$field]) > $limit) {
                $contentErrors[$field] = ucfirst($field).' must not exceed '.number_format($limit).' UTF-8 bytes after sanitization.';
            }
        }

        if ($contentErrors !== []) {
            throw ValidationException::withMessages($contentErrors);
        }

        /*
        |--------------------------------------------------------------------------
        | Component
        |--------------------------------------------------------------------------
        */

        if (! empty($validated['component_id'])) {
            try {
                $componentId = Crypt::decryptString(
                    $validated['component_id']
                );

                $component = $section
                    ->gradingComponents()
                    ->findOrFail($componentId);

                $validated['component_id'] =
                    $component->id;
            } catch (\Throwable $e) {
                abort(404);
            }
        } else {
            $validated['component_id'] = null;
        }

        /*
        |--------------------------------------------------------------------------
        | Module
        |--------------------------------------------------------------------------
        */

        if (! empty($validated['module_id'])) {
            try {
                $moduleId = Crypt::decryptString(
                    $validated['module_id']
                );

                $module = $section
                    ->modules()
                    ->findOrFail($moduleId);

                $validated['module_id'] =
                    $module->id;
            } catch (\Throwable $e) {
                abort(404);
            }
        } else {
            $validated['module_id'] = null;
        }

        /*
        |--------------------------------------------------------------------------
        | MCQ Validation
        |--------------------------------------------------------------------------
        */

        if ($validated['type'] === 'mcq') {
            $questions = $validated['questions'] ?? [];

            if (empty($questions)) {
                validator()->make(
                    [],
                    [
                        'questions' =>
                            'required|array|min:1',
                    ]
                )->validate();
            }

            foreach ($questions as $question) {
                $hasCorrectChoice = collect(
                    $question['choices'] ?? []
                )->contains(
                    fn ($choice) =>
                        ! empty($choice['is_correct'])
                );

                if (! $hasCorrectChoice) {
                    validator()->make(
                        [],
                        [
                            'choices' =>
                                'required',
                        ]
                    )->errors()->add(
                        'questions',
                        'Each multiple-choice question must have at least one correct answer.'
                    );

                    abort(
                        response()->json([
                            'success' => false,
                            'message' =>
                                'Each multiple-choice question must have at least one correct answer.',
                        ], 422)
                    );
                }
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Timed Assignment
        |--------------------------------------------------------------------------
        */

        // Same rule as Assignment::isTimedExam(). A category left out of the
        // request keeps the stored one.
        $category = array_key_exists('category', $validated)
            ? $validated['category']
            : $assignment?->category;

        $isTimedAssignment =
            $category === 'exam'
            ||
            (
                in_array($validated['type'] ?? null, ['mcq', 'mixed'], true)
                &&
                ! empty(
                    $validated['proctoring_enabled']
                )
            );

        // Legacy compatibility: Exams created before the time-limit rule may
        // have none. Once students have attempts the limit is locked, so an
        // edit may keep it empty. New and unattempted Exams still need one.
        $keepsLegacyUntimedExam = $assignment !== null
            && $assignment->duration_minutes === null
            && $assignment->isTimedExam()
            && $assignment->submissions()->exists();

        if (
            $isTimedAssignment
            &&
            empty(
                $validated['duration_minutes']
            )
            &&
            ! $keepsLegacyUntimedExam
        ) {
            validator()->make(
                $validated,
                [
                    'duration_minutes' =>
                        'required|integer|min:1|max:600',
                ]
            )->validate();
        }

        // Store only what the server enforces: an untimed assignment has no
        // time limit and no monitoring (monitoring runs inside timed attempts).
        if (! $isTimedAssignment) {
            $validated['duration_minutes'] = null;
            $validated['proctoring_enabled'] = false;
        }

        /*
        |--------------------------------------------------------------------------
        | Mixed Questions
        |--------------------------------------------------------------------------
        |
        | Questions are validated per type and normalized; the maximum score is
        | always the sum of question points so totals stay consistent.
        */

        if ($validated['type'] === 'mixed') {
            $validated['questions'] = app(AssessmentQuestionService::class)
                ->normalizeMixed($request->input('questions'));

            $validated['max_score'] = round(
                array_sum(array_column($validated['questions'], 'points')),
                2
            );
        }

        return $validated;
    }

    /*
    |--------------------------------------------------------------------------
    | Grading Item
    |--------------------------------------------------------------------------
    */

    private function syncGradingItem(
        Assignment $assignment
    ): void {
        if (! $assignment->component_id) {
            GradingItem::where(
                'assignment_id',
                $assignment->id
            )->delete();

            return;
        }

        $existing = GradingItem::where(
            'assignment_id',
            $assignment->id
        )->first();

        if ($existing) {
            $existing->update([
                'component_id' =>
                    $assignment->component_id,

                'name' =>
                    $assignment->title,

                'max_score' =>
                    $assignment->max_score,
            ]);

            return;
        }

        $order = GradingItem::where(
            'section_id',
            $assignment->section_id
        )
            ->where(
                'component_id',
                $assignment->component_id
            )
            ->max('order');

        GradingItem::create([
            'section_id' =>
                $assignment->section_id,

            'component_id' =>
                $assignment->component_id,

            'assignment_id' =>
                $assignment->id,

            'name' =>
                $assignment->title,

            'max_score' =>
                $assignment->max_score,

            'order' =>
                ($order ?? 0) + 1,

            'is_enabled' =>
                true,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Questions
    |--------------------------------------------------------------------------
    */

    /**
     * Canonical questions from the request: normalized mixed questions from
     * validation, or the legacy mcq payload converted to the same shape.
     *
     * @return array<int, array<string, mixed>>
     */
    private function incomingQuestions(
        Request $request,
        array $validated
    ): array {
        if ($validated['type'] === 'mixed') {
            return $validated['questions'];
        }

        return app(AssessmentQuestionService::class)
            ->normalizeLegacyMcq(
                (array) $request->input('questions', [])
            );
    }

    /*
    |--------------------------------------------------------------------------
    | Section Options
    |--------------------------------------------------------------------------
    */

    private function getSectionModules(
        Section $section
    ): array {
        return $section
            ->modules()
            ->where('is_published', true)
            ->orderBy('order')
            ->get([
                'id',
                'title',
            ])
            ->map(
                fn (Module $module) => [
                    'id' => Crypt::encryptString(
                        (string) $module->id
                    ),
                    'title' => $module->title,
                ]
            )
            ->values()
            ->all();
    }

    private function getSectionComponents(
        Section $section,
        ?int $selectedComponentId = null,
        ?string $selectedEncryptedId = null
    ): array {
        return $section
            ->gradingComponents()
            ->orderBy('order')
            ->get([
                'id',
                'name',
                'period',
                'weight_percentage',
            ])
            ->map(
                function (GradingComponent $component) use (
                    $selectedComponentId,
                    $selectedEncryptedId
                ) {
                    return [
                        'id' =>
                            $component->id === $selectedComponentId
                                && $selectedEncryptedId
                                    ? $selectedEncryptedId
                                    : Crypt::encryptString(
                                        (string) $component->id
                                    ),

                        'name' =>
                            $component->name,

                        'period' =>
                            $component->period,

                        'weight_percentage' =>
                            $component->weight_percentage,
                    ];
                }
            )
            ->values()
            ->all();
    }

    /*
    |--------------------------------------------------------------------------
    | Transformers
    |--------------------------------------------------------------------------
    */

    private function transformAssignmentList(
        Assignment $assignment
    ): array {
        return [
            'id' => Crypt::encryptString(
                (string) $assignment->id
            ),

            'title' =>
                $assignment->title,

            'type' =>
                $assignment->type,

            'period' =>
                $assignment->period,

            'category' =>
                $assignment->category,

            'due_date' =>
                $assignment->due_date,

            'max_score' =>
                $assignment->max_score,

            'is_published' =>
                (bool) $assignment->is_published,

            'submissions_count' =>
                $assignment->submissions_count ?? 0,
        ];
    }

    private function transformSection(
        Section $section
    ): array {
        return [
            'id' => Crypt::encryptString(
                (string) $section->id
            ),

            'name' =>
                $section->name,

            'schedule' =>
                $section->schedule,

            'subject' => $section->subject
                ? [
                    'id' => Crypt::encryptString(
                        (string) $section->subject->id
                    ),
                    'code' =>
                        $section->subject->code,
                    'name' =>
                        $section->subject->name,
                ]
                : null,

            'semester' => $section->semester
                ? [
                    'id' => Crypt::encryptString(
                        (string) $section->semester->id
                    ),
                    'name' =>
                        $section->semester->name,
                    'school_year' =>
                        $section->semester->school_year,
                ]
                : null,
        ];
    }

    private function transformAssignment(
        Assignment $assignment,
        bool $includeQuestions = false,
        ?string $encryptedComponentId = null
    ): array {
        /*
        |--------------------------------------------------------------------------
        | Component
        |--------------------------------------------------------------------------
        */

        if (
            $encryptedComponentId === null
            &&
            $assignment->relationLoaded('gradingComponent')
            &&
            $assignment->gradingComponent
        ) {
            $encryptedComponentId = Crypt::encryptString(
                (string) $assignment->gradingComponent->id
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Module
        |--------------------------------------------------------------------------
        */

        $encryptedModuleId = null;

        if (
            $assignment->relationLoaded('module')
            && $assignment->module
        ) {
            $encryptedModuleId = Crypt::encryptString(
                (string) $assignment->module->id
            );
        }

        $data = [
            'id' => Crypt::encryptString(
                (string) $assignment->id
            ),

            'title' =>
                $assignment->title,

            'instructions' =>
                $assignment->instructions,

            'type' =>
                $assignment->type,

            'period' =>
                $assignment->period,

            'category' =>
                $assignment->category,

            'component_id' =>
                $encryptedComponentId,

            'grading_component' =>
                $assignment->relationLoaded('gradingComponent')
                && $assignment->gradingComponent
                    ? [
                        'id' =>
                            $encryptedComponentId,

                        'name' =>
                            $assignment->gradingComponent->name,

                        'period' =>
                            $assignment->gradingComponent->period,

                        'weight_percentage' =>
                            $assignment->gradingComponent->weight_percentage,
                    ]
                    : null,

            'due_date' =>
                $assignment->due_date,

            'max_score' =>
                $assignment->max_score,

            'passing_score' =>
                $assignment->passing_score,

            'is_published' =>
                (bool) $assignment->is_published,

            'rubric' =>
                $assignment->rubric,

            'language' =>
                $assignment->language,

            'answer_release_at' =>
                $assignment->answer_release_at,

            'duration_minutes' =>
                $assignment->enforcedDurationMinutes(),

            'proctoring_enabled' =>
                (bool) $assignment->proctoring_enabled,

            'allow_question_skipping' =>
                (bool) $assignment->allow_question_skipping,

            'submissions_count' =>
                $assignment->submissions_count ?? 0,

            'section' =>
                $assignment->relationLoaded('section')
                && $assignment->section
                    ? $this->transformSection(
                        $assignment->section
                    )
                    : null,

            'module' =>
                $assignment->relationLoaded('module')
                && $assignment->module
                    ? [
                        'id' =>
                            $encryptedModuleId,

                        'title' =>
                            $assignment->module->title,
                    ]
                    : null,
        ];

        if ($includeQuestions) {
            $data['questions'] =
                $assignment->questions
                    ->map(
                        fn ($question) =>
                            $this->transformQuestion(
                                $question
                            )
                    )
                    ->values()
                    ->all();
        }

        return $data;
    }

    private function transformQuestion(
        AssignmentQuestion $question
    ): array {
        return [
            'id' => Crypt::encryptString(
                (string) $question->id
            ),

            'question' =>
                $question->question,

            'type' =>
                $question->questionType(),

            'answer_config' =>
                $question->answer_config,

            'order' =>
                $question->order,

            'points' =>
                $question->points,

            'choices' =>
                $question->choices
                    ->map(
                        fn ($choice) => [
                            'id' =>
                                Crypt::encryptString(
                                    (string) $choice->id
                                ),

                            'choice_text' =>
                                $choice->choice_text,

                            'is_correct' =>
                                (bool) $choice->is_correct,

                            'order' =>
                                $choice->order,
                        ]
                    )
                    ->values()
                    ->all(),
        ];
    }

    private function transformSubmission(
        $submission
    ): array {
        return [
            'id' => Crypt::encryptString(
                (string) $submission->id
            ),

            'student' => $submission->student
                ? [
                    'id' => Crypt::encryptString(
                        (string) $submission
                            ->student
                            ->id
                    ),

                    'first_name' =>
                        $submission
                            ->student
                            ->first_name,
                    
                    'last_name' =>
                        $submission
                            ->student
                            ->last_name,

                    'email' =>
                        $submission
                            ->student
                            ->email,
                ]
                : null,
           
            'status' =>
                $submission->status,

            'submitted_at' =>
                $submission->submitted_at,

            'grade' => $submission->grade
                ? [
                    'id' => Crypt::encryptString(
                        (string) $submission
                            ->grade
                            ->id
                    ),

                    'raw_score' =>
                        $submission
                            ->grade
                            ->raw_score,

                    'max_score' =>
                        $submission
                            ->grade
                            ->max_score,

                    'percentage' =>
                        $submission
                            ->grade
                            ->percentage,

                    'status' =>
                        $submission
                            ->grade
                            ->status,

                    'remarks' =>
                        $submission
                            ->grade
                            ->remarks,
                ]
                : null,

            'ai_feedback' =>
                $submission->aiFeedback
                    ? [
                        'id' => Crypt::encryptString(
                            (string) $submission->aiFeedback->id
                        ),

                        'score' =>
                            $submission->aiFeedback->score,

                        'feedback' =>
                            $submission->aiFeedback->feedback,
                    ]
                    : null,
            /*
            |--------------------------------------------------------------------------
            | AI Score
            |--------------------------------------------------------------------------
            */

            'ai_score' =>
                $submission->aiFeedback?->score,
            
            /*
            |--------------------------------------------------------------------------
            | Proctoring
            |--------------------------------------------------------------------------
            */

            'proctoring_events_count' =>
                $submission
                    ->proctoring_events_count
                    ?? 0,

            'proctoring_alerts_count' =>
                $submission
                    ->proctoring_alerts_count
                    ?? 0,

            'proctoring_events' =>
                $submission
                    ->proctoringEvents
                    ->map(
                        fn ($event) => [
                            'id' =>
                                Crypt::encryptString(
                                    (string) $event->id
                                ),

                            'event_type' =>
                                $event->event_type,

                            'description' =>
                                $event->description,

                            'created_at' =>
                                $event->created_at,
                        ]
                    )
                    ->values()
                    ->all(),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Imported Assignment Draft
    |--------------------------------------------------------------------------
    */

    /** Repairs code layout and wrapped sentences using the PDF. */
    private function restoreCodeChoices(array $draft, Document $document): array
    {
        try {
            $layout = app(PdfCodeLayout::class);
            $lines = $layout->lines($document);

            foreach ($draft['questions'] as &$question) {
                $question['question'] = $layout->repairQuestion($question['question'], $lines);

                foreach ($question['choices'] as &$choice) {
                    $choice['choice_text'] = $layout->unwrap($layout->restore($choice['choice_text'], $lines));
                }
            }
        } catch (\Throwable $e) {
            // The draft is still usable; the review flags flattened code.
            report($e);
        }

        return $draft;
    }

    private function transformImportedDraft(
        array $draft
    ): array {
        $rawQuestions = is_array($draft['questions'] ?? null)
            ? array_values($draft['questions'])
            : [];

        $questions = collect($rawQuestions)
            ->map(fn ($question) => $this->importedQuestion($question))
            ->filter()
            ->take(AssessmentQuestionService::MAX_QUESTIONS)
            ->values()
            ->all();

        if (count($questions) < count($rawQuestions)) {
            Log::info('PDF import dropped unreadable questions.', [
                'received' => count($rawQuestions),
                'kept' => count($questions),
            ]);
        }

        $type = in_array($draft['type'] ?? null, ['essay', 'mcq', 'mixed', 'code'], true)
            ? $draft['type']
            : 'essay';

        // Questions decide the type: an all multiple-choice set is a quiz,
        // anything else needs the mixed builder to be visible and editable.
        if ($questions !== []) {
            $type = collect($questions)->every(
                fn ($question) => $question['type'] === AssignmentQuestion::TYPE_MULTIPLE_CHOICE
            ) ? 'mcq' : 'mixed';
        }

        return [
            'title' => (string) ($draft['title'] ?? ''),
            'type' => $type,
            'category' => in_array($draft['category'] ?? null, ['quiz', 'exam', 'activity', 'project'], true)
                ? $draft['category']
                : null,
            'language' => in_array(
                $draft['language'] ?? null,
                ['python', 'javascript', 'java', 'cpp', 'csharp', 'php', 'ruby', 'go'],
                true
            ) ? $draft['language'] : null,
            'instructions' => (string) ($draft['instructions'] ?? ''),
            'rubric' => (string) ($draft['rubric'] ?? ''),
            'questions' => $questions,
        ];
    }

    /**
     * Removes the document's "A.", "B." labels, only when every option has
     * the letter matching its position, so real content is not cut.
     */
    private function withoutChoiceLetters(array $choices): array
    {
        if (count($choices) < 2) {
            return $choices;
        }

        $stripped = [];

        foreach ($choices as $i => $choice) {
            $label = '/^\(?'.chr(ord('A') + $i).'[.)](?:\s+|(?=```))/i';
            $text = preg_replace($label, '', $choice['choice_text'], 1, $found);

            if ($found !== 1) {
                return $choices;
            }

            $stripped[] = [...$choice, 'choice_text' => $text];
        }

        return $stripped;
    }

    /**
     * One AI-extracted question in the form builder's shape, or null when
     * it has no text. Field names the model commonly uses instead of the
     * requested ones are accepted.
     */
    private function importedQuestion(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        $text = $this->firstText($raw, ['question', 'question_text', 'text', 'prompt', 'stem']);

        if ($text === '') {
            return null;
        }

        $choices = collect(is_array($raw['choices'] ?? $raw['options'] ?? null) ? ($raw['choices'] ?? $raw['options']) : [])
            ->map(fn ($choice) => is_array($choice)
                ? [
                    'choice_text' => $this->firstText($choice, ['choice_text', 'text', 'option', 'label', 'value']),
                    'is_correct' => (bool) ($choice['is_correct'] ?? $choice['correct'] ?? $choice['isCorrect'] ?? false),
                ]
                : ['choice_text' => is_scalar($choice) ? trim((string) $choice) : '', 'is_correct' => false])
            ->filter(fn ($choice) => $choice['choice_text'] !== '')
            ->values()
            ->all();

        $choices = $this->withoutChoiceLetters($choices);

        $answer = $raw['answer'] ?? $raw['correct_answer'] ?? null;
        $answers = array_values(array_filter(
            array_map(
                fn ($value) => is_scalar($value) ? trim((string) $value) : '',
                is_array($raw['accepted_answers'] ?? null)
                    ? $raw['accepted_answers']
                    : (is_array($answer) ? $answer : [$answer])
            ),
            fn ($value) => $value !== ''
        ));

        $type = match (strtolower(str_replace([' ', '-'], '_', (string) ($raw['type'] ?? '')))) {
            'multiple_choice', 'mcq', 'true_false', 'true_or_false' => AssignmentQuestion::TYPE_MULTIPLE_CHOICE,
            'identification', 'short_answer', 'fill_in_the_blank', 'fill_in_the_blanks' => AssignmentQuestion::TYPE_IDENTIFICATION,
            'enumeration', 'list' => AssignmentQuestion::TYPE_ENUMERATION,
            'essay', 'long_answer' => AssignmentQuestion::TYPE_ESSAY,
            default => match (true) {
                $choices !== [] => AssignmentQuestion::TYPE_MULTIPLE_CHOICE,
                is_array($raw['items'] ?? null) => AssignmentQuestion::TYPE_ENUMERATION,
                $answers !== [] => AssignmentQuestion::TYPE_IDENTIFICATION,
                default => AssignmentQuestion::TYPE_ESSAY,
            },
        };

        // Multiple choice without options cannot be answered: keep the text.
        if ($type === AssignmentQuestion::TYPE_MULTIPLE_CHOICE && $choices === []) {
            $type = $answers !== [] ? AssignmentQuestion::TYPE_IDENTIFICATION : AssignmentQuestion::TYPE_ESSAY;
        }

        $question = [
            'type' => $type,
            'question' => $text,
            'points' => min(
                AssessmentQuestionService::MAX_POINTS,
                max(0.5, is_numeric($raw['points'] ?? null) ? (float) $raw['points'] : 1)
            ),
            'answer_config' => null,
            'choices' => [],
        ];

        switch ($type) {
            case AssignmentQuestion::TYPE_MULTIPLE_CHOICE:
                // An "answer" given as a letter or the option text marks it.
                if (! collect($choices)->contains('is_correct', true) && is_scalar($answer)) {
                    $key = strtoupper(trim((string) $answer));
                    $index = strlen($key) === 1 && ctype_alpha($key) ? ord($key) - ord('A') : null;

                    $answerText = preg_replace('/^\(?[A-H][.)]\s+/i', '', trim((string) $answer));

                    foreach ($choices as $i => $choice) {
                        if ($i === $index || strcasecmp($choice['choice_text'], $answerText) === 0) {
                            $choices[$i]['is_correct'] = true;
                            break;
                        }
                    }
                }

                $question['answer_config'] = [
                    'multiple_answers' => collect($choices)->where('is_correct', true)->count() > 1,
                ];
                $question['choices'] = $choices;
                break;

            case AssignmentQuestion::TYPE_IDENTIFICATION:
                $question['answer_config'] = ['accepted_answers' => $answers ?: ['']];
                break;

            case AssignmentQuestion::TYPE_ENUMERATION:
                $items = collect(is_array($raw['items'] ?? null) ? $raw['items'] : $answers)
                    ->map(function ($item) {
                        $values = is_array($item) ? ($item['accepted_answers'] ?? $item) : [$item];

                        return [
                            'accepted_answers' => array_values(array_filter(
                                array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', (array) $values),
                                fn ($v) => $v !== ''
                            )) ?: [''],
                        ];
                    })
                    ->values()
                    ->all();

                $question['answer_config'] = [
                    'ordered' => (bool) ($raw['ordered'] ?? false),
                    'items' => $items ?: [['accepted_answers' => ['']]],
                ];
                break;

            default:
                $question['answer_config'] = [
                    'guidelines' => $this->firstText($raw, ['guidelines', 'rubric', 'answer']),
                ];
        }

        return $question;
    }

    private function firstText(array $source, array $keys): string
    {
        foreach ($keys as $key) {
            if (is_scalar($source[$key] ?? null) && trim((string) $source[$key]) !== '') {
                return trim((string) $source[$key]);
            }
        }

        return '';
    }
}
