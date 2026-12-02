<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Per-question answers and scores for mixed submissions.
 *
 * The submission total stays authoritative in grades.raw_score; these rows
 * explain it. One row per (submission, question).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('submission_question_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_id')->constrained('assignment_questions')->cascadeOnDelete();
            $table->string('question_type', 30);
            $table->json('answer')->nullable();
            $table->decimal('max_points', 6, 2);
            $table->decimal('auto_score', 6, 2)->nullable();
            $table->decimal('manual_score', 6, 2)->nullable();
            $table->boolean('requires_manual_grading')->default(false);
            $table->json('details')->nullable();
            $table->text('feedback')->nullable();
            $table->timestamp('graded_at')->nullable();
            $table->timestamps();

            $table->unique(['submission_id', 'question_id']);

            // The unique index above serves submission lookups. PostgreSQL
            // does not index foreign keys on its own, so question_id gets one
            // for cascades from assignment_questions and per-question queries.
            $table->index('question_id');
        });
    }

    public function down(): void
    {
        // Rolling back would discard mixed-assessment data (question types,
        // answer keys, per-question results). Refuse before changing anything.
        if (DB::table('assignments')->where('type', 'mixed')->exists()) {
            throw new RuntimeException('Cannot roll back: mixed assessments exist. Remove them first.');
        }

        Schema::dropIfExists('submission_question_results');
    }
};
