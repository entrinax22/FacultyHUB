<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Per-question type and type-specific answer configuration.
 *
 * Every existing question belongs to a legacy multiple-choice (mcq)
 * assignment, so the column default backfills them as single-answer
 * multiple choice without rewriting any row. A string column (validated in
 * the application) avoids database enum/check constraints for this field.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assignment_questions', function (Blueprint $table) {
            $table->string('type', 30)->default('multiple_choice')->after('question');
            $table->json('answer_config')->nullable()->after('points');
        });
    }

    public function down(): void
    {
        // Rolling back would discard mixed-assessment data (question types,
        // answer keys, per-question results). Refuse before changing anything.
        if (DB::table('assignments')->where('type', 'mixed')->exists()) {
            throw new RuntimeException('Cannot roll back: mixed assessments exist. Remove them first.');
        }

        Schema::table('assignment_questions', function (Blueprint $table) {
            $table->dropColumn(['type', 'answer_config']);
        });
    }
};
