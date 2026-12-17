<?php

namespace App\Http\Controllers;

use App\Models\Assignment;
use App\Models\Grade;
use App\Models\Submission;
use App\Services\ExamAttemptService;
use App\Services\MixedAssessmentGrader;
use App\Services\StudentNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class GradingController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Page
    |--------------------------------------------------------------------------
    */

    public function show(string $id): Response
    {
        $submission = $this->resolveSubmission($id);

        app(\App\Services\ExamAttemptService::class)->finalizeIfExpired($submission);

        return Inertia::render('assignments/Grading', [
            'submissionId' => $this->encryptId(
                $submission->id
            ),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Data
    |--------------------------------------------------------------------------
    */

    public function data(string $id): JsonResponse
    {
        $submission = $this->resolveSubmission($id);

        $submission->load([
            'assignment.section.subject',
            'assignment.questions.choices',
            'student',
            'grade',
            'aiFeedback',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Grading data loaded successfully.',

            'data' => [
                'submission' =>
                    $this->transformSubmission($submission),
            ],
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Reopen (accidental submission)
    |--------------------------------------------------------------------------
    */

    public function reopen(Request $request, string $id, ExamAttemptService $attempts): JsonResponse
    {
        $minutes = $request->validate(['minutes' => ['nullable', 'integer', 'min:1', 'max:600']])['minutes'] ?? null;
        $error = $attempts->reopen($this->resolveSubmission($id), $request->user()->id, $minutes === null ? null : (int) $minutes);

        return response()->json([
            'success' => $error === null,
            'message' => $error ?? 'Attempt reopened.',
        ], $error === null ? 200 : 422);
    }

    public function declineRetake(Request $request, string $id, ExamAttemptService $attempts): JsonResponse
    {
        $error = $attempts->declineRetake($this->resolveSubmission($id), $request->user()->id);

        return response()->json([
            'success' => $error === null,
            'message' => $error ?? 'Retake request declined.',
        ], $error === null ? 200 : 422);
    }

    /*
    |--------------------------------------------------------------------------
    | Approve and Save Grade
    |--------------------------------------------------------------------------
    */

    public function approve(
        Request $request,
        string $id
    ): JsonResponse {
        try {
            $submission = $this->resolveSubmission($id);

            // An attempt whose time ran out is submitted (from its saved
            // draft, or empty) before anyone can grade it.
            app(\App\Services\ExamAttemptService::class)->finalizeIfExpired($submission);

            if ($submission->assignment->isMixed()) {
                [$grade, $submission] = $this->approveMixed(
                    $request,
                    $submission
                );

                return $this->approvedResponse($grade, $submission);
            }

            $validated = $request->validate([
                'raw_score' => 'required|numeric|min:0',
                'remarks' => 'nullable|string|max:1000',
            ]);

            if ((float) $validated['raw_score'] > (float) $submission->assignment->max_score) {
                return response()->json([
                    'success' => false,
                    'message' => "Score cannot exceed {$submission->assignment->max_score}.",
                ], 422);
            }

            [$grade, $submission] = DB::transaction(function () use ($submission, $validated) {
                $submission = Submission::query()->lockForUpdate()->findOrFail($submission->id);

                // Only work the student actually submitted can be graded: a
                // started exam attempt is in progress until it is finalized.
                if ($submission->started_at !== null && $submission->finalized_at === null) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'submission' => 'This student has not submitted this assignment yet.',
                    ]);
                }
                $grade = Grade::updateOrCreate(
                    ['submission_id' => $submission->id],
                    [
                        'student_id' => $submission->student_id,
                        'section_id' => $submission->assignment->section_id,
                        'assignment_id' => $submission->assignment_id,
                        'raw_score' => $validated['raw_score'],
                        'max_score' => $submission->assignment->max_score,
                        'remarks' => $validated['remarks'] ?? null,
                        'is_released' => false,
                    ]
                );

                $submission->update([
                    'status' => 'approved',
                ]);

                return [$grade, $submission];
            });

            return $this->approvedResponse($grade, $submission);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' =>
                    'Failed to approve grade.',
            ], 500);
        }
    }

    /**
     * Mixed assessments: faculty score essay questions (and may leave
     * feedback on any question); the total is computed from per-question
     * scores and written to the existing Grade record.
     *
     * @return array{0: Grade, 1: Submission}
     */
    private function approveMixed(
        Request $request,
        Submission $submission
    ): array {
        $validated = $request->validate([
            'question_scores' => 'nullable|array|max:200',
            'question_scores.*.score' => 'nullable|numeric|min:0',
            'question_scores.*.feedback' => 'nullable|string|max:5000',
            'remarks' => 'nullable|string|max:1000',
        ]);

        $entries = [];

        foreach ($validated['question_scores'] ?? [] as $encryptedQuestionId => $entry) {
            $entries[$this->decryptId((string) $encryptedQuestionId)] = $entry;
        }

        return DB::transaction(function () use ($submission, $entries, $validated) {
            $submission = Submission::query()
                ->lockForUpdate()
                ->findOrFail($submission->id);

            $assignment = $submission->assignment()
                ->with('questions.choices')
                ->firstOrFail();

            if (! $submission->finalized_at) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'questions' => 'This student has not submitted the assessment yet.',
                ]);
            }

            $grade = app(MixedAssessmentGrader::class)->applyManualGrades(
                $submission,
                $assignment,
                $entries,
                $validated['remarks'] ?? null
            );

            return [$grade, $submission->fresh()];
        });
    }

    private function approvedResponse(
        Grade $grade,
        Submission $submission
    ): JsonResponse {
        return response()->json([
                'success' => true,
                'message' =>
                    'Grade approved successfully.',

                'data' => [
                    'submission_id' =>
                        $this->encryptId(
                            $submission->id
                        ),

                    'grade' => [
                        'id' =>
                            $this->encryptId(
                                $grade->id
                            ),

                        'raw_score' =>
                            $grade->raw_score,

                        'max_score' =>
                            $grade->max_score,

                        'remarks' =>
                            $grade->remarks,

                        'is_released' =>
                            (bool) $grade->is_released,
                    ],

                    'status' =>
                        $submission->status,
                ],
            ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Release Grades
    |--------------------------------------------------------------------------
    */

    public function releaseGrades(
        Request $request,
        StudentNotificationService $notifications
    ): JsonResponse {
        try {
            $validated = $request->validate([
                'assignment_id' =>
                    'required|string',
            ]);

            $assignmentId = $this->decryptId(
                $validated['assignment_id']
            );

            $assignment = Assignment::findOrFail($assignmentId);
            abort_unless(
                ! $request->user()?->isFaculty()
                    || (int) $assignment->section?->faculty_id === (int) $request->user()->id,
                403
            );
            $newlyReleasedStudentIds = Grade::query()
                ->where('assignment_id', $assignmentId)
                ->where('is_released', false)
                ->pluck('student_id');

            $updated = Grade::query()
                ->where('assignment_id', $assignmentId)
                ->where('is_released', false)
                ->update(['is_released' => true]);

            if ($updated > 0) {
                $notifications->notifyStudents(
                    $newlyReleasedStudentIds,
                    [
                        'type' => 'grade_release',
                        'title' => 'Grades released',
                        'message' => "Your grade for {$assignment->title} is now available.",
                        'url' => '/my-sections/' . Crypt::encryptString((string) $assignment->section_id)
                            . '/assignments',
                    ]
                );
            }

            return response()->json([
                'success' => true,
                'message' =>
                    'All grades released to students.',

                'data' => [
                    'updated_count' =>
                        $updated,
                ],
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' =>
                    'Failed to release grades.',
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Resolve Submission
    |--------------------------------------------------------------------------
    */

    private function resolveSubmission(
        string $encryptedId
    ): Submission {
        $id = $this->decryptId(
            $encryptedId
        );

        $submission = Submission::query()
            ->with('assignment.section')
            ->findOrFail($id);

        abort_unless(
            ! request()->user()?->isFaculty()
                || (int) $submission->assignment?->section?->faculty_id === (int) request()->user()->id,
            403
        );

        return $submission;
    }

    /*
    |--------------------------------------------------------------------------
    | Decrypt ID
    |--------------------------------------------------------------------------
    */

    private function decryptId(
        string $encryptedId
    ): int {
        try {
            return (int) Crypt::decryptString(
                $encryptedId
            );
        } catch (\Throwable $e) {
            abort(
                404,
                'Invalid resource identifier.'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Encrypt ID
    |--------------------------------------------------------------------------
    */

    private function encryptId(
        int $id
    ): string {
        return Crypt::encryptString(
            (string) $id
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Transform Submission
    |--------------------------------------------------------------------------
    */

    private function transformSubmission(
        Submission $submission
    ): array {
        /*
        |--------------------------------------------------------------------------
        | Stored MCQ answers
        |--------------------------------------------------------------------------
        |
        | The SubmissionController stores MCQ answers as:
        |
        | [
        |     question_id => choice_id,
        | ]
        |
        */
        $answers = $submission->answers ?? [];

        // Mixed assessments store versioned answers and per-question results.
        $isMixed = (bool) $submission->assignment?->isMixed();
        $mixedAnswers = $isMixed
            ? Submission::versionedAnswers($submission->answers)
            : [];
        $results = $isMixed
            ? $submission->questionResults()->get()->keyBy('question_id')
            : collect();

        return [
            'id' => $this->encryptId(
                $submission->id
            ),

            'status' =>
                $submission->status,

            'content' =>
                $submission->content,

            'submitted_at' =>
                $submission->submitted_at,

            // A started exam attempt the student has not submitted yet: it
            // cannot be graded (the server refuses approval).
            'in_progress' =>
                $submission->started_at !== null
                    && $submission->finalized_at === null,

            /*
            |--------------------------------------------------------------------------
            | Student
            |--------------------------------------------------------------------------
            */

            'student' => $submission->student
                ? [
                    'id' => $this->encryptId(
                        $submission->student->id
                    ),

                    'student_no' =>
                        $submission->student->student_no,

                    'first_name' =>
                        $submission->student->first_name,

                    'last_name' =>
                        $submission->student->last_name,
                ]
                : null,

            /*
            |--------------------------------------------------------------------------
            | Assignment
            |--------------------------------------------------------------------------
            */

            'assignment' => $submission->assignment
                ? [
                    'id' => $this->encryptId(
                        $submission->assignment->id
                    ),

                    'title' =>
                        $submission->assignment->title,

                    'type' =>
                        $submission->assignment->type,

                    'max_score' =>
                        $submission->assignment->max_score,

                    'section' =>
                        $submission->assignment->section
                            ? [
                                'id' => $this->encryptId(
                                    $submission
                                        ->assignment
                                        ->section
                                        ->id
                                ),

                                'name' =>
                                    $submission
                                        ->assignment
                                        ->section
                                        ->name,

                                'subject' =>
                                    $submission
                                        ->assignment
                                        ->section
                                        ->subject
                                        ? [
                                            'id' =>
                                                $this->encryptId(
                                                    $submission
                                                        ->assignment
                                                        ->section
                                                        ->subject
                                                        ->id
                                                ),

                                            'code' =>
                                                $submission
                                                    ->assignment
                                                    ->section
                                                    ->subject
                                                    ->code,

                                            'name' =>
                                                $submission
                                                    ->assignment
                                                    ->section
                                                    ->subject
                                                    ->name,
                                        ]
                                        : null,
                            ]
                            : null,
                ]
                : null,

            /*
            |--------------------------------------------------------------------------
            | Questions
            |--------------------------------------------------------------------------
            */

            'questions' => collect(
                $submission->assignment?->questions ?? []
            )
                ->map(function ($question) use ($answers, $isMixed, $mixedAnswers, $results) {

                    /*
                    |--------------------------------------------------------------------------
                    | Get the student's selected choice
                    |--------------------------------------------------------------------------
                    |
                    | Example:
                    |
                    | $answers = [
                    |     15 => 32,
                    | ];
                    |
                    | 15 = question ID
                    | 32 = selected choice ID
                    |
                    */

                    $selectedChoiceId = $isMixed
                        ? null
                        : ($answers[$question->id] ?? null);

                    $mixedAnswer = $mixedAnswers[$question->id] ?? null;
                    $selectedChoiceIds = $isMixed
                        ? array_map('intval', is_array($mixedAnswer) && $question->questionType() === 'multiple_choice' ? $mixedAnswer : [])
                        : [];
                    $result = $results->get($question->id);

                    return [
                        'id' =>
                            $this->encryptId(
                                $question->id
                            ),

                        /*
                        |--------------------------------------------------------------------------
                        | IMPORTANT
                        |--------------------------------------------------------------------------
                        |
                        | The actual database column is `question`,
                        | not `question_text`.
                        |
                        */

                        'question' =>
                            $question->question,

                        'points' =>
                            $question->points,

                        'type' =>
                            $question->questionType(),

                        'answer_config' =>
                            $isMixed ? $question->answer_config : null,

                        // Text / list answer for identification, enumeration, essay.
                        'answer' =>
                            $isMixed && $question->questionType() !== 'multiple_choice'
                                ? $mixedAnswer
                                : null,

                        'result' => $result
                            ? [
                                'max_points' => (float) $result->max_points,
                                'auto_score' => $result->auto_score !== null ? (float) $result->auto_score : null,
                                'manual_score' => $result->manual_score !== null ? (float) $result->manual_score : null,
                                'score' => $result->effectiveScore() !== null ? (float) $result->effectiveScore() : null,
                                'requires_manual_grading' => (bool) $result->requires_manual_grading,
                                'details' => $result->details,
                                'feedback' => $result->feedback,
                            ]
                            : null,

                        /*
                        |--------------------------------------------------------------------------
                        | Selected Choice
                        |--------------------------------------------------------------------------
                        */

                        'selected_choice_id' =>
                            $selectedChoiceId !== null
                                ? $this->encryptId(
                                    $selectedChoiceId
                                )
                                : null,

                        /*
                        |--------------------------------------------------------------------------
                        | Choices
                        |--------------------------------------------------------------------------
                        */

                        'choices' => collect(
                            $question->choices ?? []
                        )
                            ->map(function ($choice) use (
                                $selectedChoiceId,
                                $selectedChoiceIds
                            ) {
                                return [
                                    'id' =>
                                        $this->encryptId(
                                            $choice->id
                                        ),

                                    'choice_text' =>
                                        $choice->choice_text,

                                    /*
                                    |--------------------------------------------------------------------------
                                    | Correct answer
                                    |--------------------------------------------------------------------------
                                    */

                                    'is_correct' =>
                                        (bool) $choice->is_correct,

                                    /*
                                    |--------------------------------------------------------------------------
                                    | Student's selected answer
                                    |--------------------------------------------------------------------------
                                    |
                                    | Compare the ORIGINAL integer IDs
                                    | before encryption.
                                    |
                                    */

                                    'is_selected' =>
                                        in_array((int) $choice->id, $selectedChoiceIds, true) || (
                                            $selectedChoiceId !== null &&
                                            (int) $selectedChoiceId ===
                                            (int) $choice->id
                                        ),
                                ];
                            })
                            ->values()
                            ->all(),
                    ];
                })
                ->values()
                ->all(),

            /*
            |--------------------------------------------------------------------------
            | Grade
            |--------------------------------------------------------------------------
            */

            'grade' => $submission->grade
                ? [
                    'id' =>
                        $this->encryptId(
                            $submission->grade->id
                        ),

                    'raw_score' =>
                        $submission->grade->raw_score,

                    'max_score' =>
                        $submission->grade->max_score,

                    'percentage' =>
                        $submission->grade->percentage,

                    'status' =>
                        $submission->grade->status,

                    'remarks' =>
                        $submission->grade->remarks,

                    'is_released' =>
                        (bool) $submission
                            ->grade
                            ->is_released,
                ]
                : null,

            /*
            |--------------------------------------------------------------------------
            | AI Feedback
            |--------------------------------------------------------------------------
            */

            'ai_feedback' =>
                $submission->aiFeedback
                    ? [
                        'id' =>
                            $this->encryptId(
                                $submission->aiFeedback->id
                            ),

                        'score' =>
                            $submission->aiFeedback->score,

                        'feedback' =>
                            $submission->aiFeedback->feedback_json,
                    ]
                    : null,
        ];
    }
}
