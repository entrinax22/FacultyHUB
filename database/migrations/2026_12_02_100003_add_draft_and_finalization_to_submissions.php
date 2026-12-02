<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Server-side drafts and an explicit "finalized" marker for submissions.
 *
 * - draft:          latest autosaved answers of a started (timed) attempt.
 * - draft_saved_at: when that draft was last accepted by the server.
 * - finalized_at:   when the answers became the submitted answers.
 *
 * Backfill only fills the new column. Every existing row that already holds
 * submitted work (or was never a started attempt, i.e. created at submit
 * time, or has moved past "pending") is marked finalized at its existing
 * submitted_at. Started attempts that never submitted stay unfinalized,
 * exactly as they behave today. No existing column value is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            $table->json('draft')->nullable()->after('answers');
            $table->timestamp('draft_saved_at')->nullable()->after('terms_accepted_at');
            $table->timestamp('finalized_at')->nullable()->after('draft_saved_at');
        });

        DB::table('submissions')
            ->whereNull('finalized_at')
            ->where(function (Builder $query) {
                $query->whereNull('started_at')
                    ->orWhereNotNull('answers')
                    ->orWhereNotNull('content')
                    ->orWhere('status', '!=', 'pending');
            })
            ->update(['finalized_at' => DB::raw('submitted_at')]);
    }

    public function down(): void
    {
        // Rolling back would discard mixed-assessment data (question types,
        // answer keys, per-question results). Refuse before changing anything.
        if (DB::table('assignments')->where('type', 'mixed')->exists()) {
            throw new RuntimeException('Cannot roll back: mixed assessments exist. Remove them first.');
        }

        // Unfinalized drafts are students' only saved answers for attempts
        // still in progress or waiting to be submitted at expiry (any type,
        // including legacy timed exams). Dropping the column would lose them.
        // Drafts of finalized attempts are already copied into answers/content.
        if (DB::table('submissions')->whereNotNull('draft')->whereNull('finalized_at')->exists()) {
            throw new RuntimeException(
                'Cannot roll back: some exam attempts have saved answers that are not submitted yet. '
                .'Let them finish (php artisan assessments:finalize-expired) and try again.'
            );
        }

        Schema::table('submissions', function (Blueprint $table) {
            $table->dropColumn(['draft', 'draft_saved_at', 'finalized_at']);
        });
    }
};
