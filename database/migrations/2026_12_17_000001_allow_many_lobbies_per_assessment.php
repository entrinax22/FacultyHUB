<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An assessment may have many lobbies, each joined with a code, and every
 * attempt belongs to the lobby it was started in. Make-up sessions, which
 * shared one row, become lobbies of their own. The makeup_started_at columns
 * are left in place as a record; nothing reads them any more.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assessment_sessions', function (Blueprint $table) {
            $table->unsignedSmallInteger('number')->default(1);
            $table->string('code', 6)->nullable()->unique();
        });

        // Added before the old index goes: MySQL needs one for the foreign key.
        Schema::table('assessment_sessions', function (Blueprint $table) {
            $table->unique(['assignment_id', 'number']);
        });
        Schema::table('assessment_sessions', function (Blueprint $table) {
            $table->dropUnique(['assignment_id']);
        });

        Schema::table('submissions', function (Blueprint $table) {
            $table->foreignId('assessment_session_id')->nullable()->constrained()->nullOnDelete();
        });

        foreach (DB::table('assessment_sessions')->orderBy('id')->get() as $session) {
            DB::transaction(fn () => $this->convert($session));
        }
    }

    public function down(): void
    {
        if (DB::table('assessment_sessions')->where('number', '>', 1)->exists()) {
            throw new RuntimeException('Some assessments have several lobbies, which the old tables cannot hold.');
        }

        Schema::table('submissions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assessment_session_id');
        });
        Schema::table('assessment_sessions', function (Blueprint $table) {
            $table->unique(['assignment_id']);
        });
        Schema::table('assessment_sessions', function (Blueprint $table) {
            $table->dropUnique(['assignment_id', 'number']);
            $table->dropUnique(['code']);
            $table->dropColumn(['number', 'code']);
        });
    }

    private function convert(object $session): void
    {
        $participants = fn () => DB::table('session_participants')->where('assessment_session_id', $session->id);

        $rounds = $participants()->whereNotNull('makeup_started_at')->pluck('makeup_started_at')
            ->push($session->makeup_started_at)->filter()->unique()->sort()->values();

        DB::table('assessment_sessions')->where('id', $session->id)->update([
            'code' => $this->code(),
            // Each make-up overwrote the end time, so the first one is lost.
            'ends_at' => $rounds->isEmpty() ? $session->ends_at : null,
        ]);

        // Attempts of the first round, and any whose participant is missing.
        DB::table('submissions')
            ->where('assignment_id', $session->assignment_id)
            ->whereNotNull('started_at')
            ->update(['assessment_session_id' => $session->id]);

        foreach ($rounds as $index => $startedAt) {
            $lobbyId = DB::table('assessment_sessions')->insertGetId([
                'assignment_id' => $session->assignment_id,
                'created_by' => $session->created_by,
                'number' => $index + 2,
                'code' => $this->code(),
                'duration_minutes' => $session->duration_minutes,
                'violation_limit' => $session->violation_limit,
                'violation_action' => $session->violation_action,
                'started_at' => $startedAt,
                'ends_at' => $startedAt === $session->makeup_started_at ? $session->ends_at : null,
                'created_at' => $startedAt,
                'updated_at' => $startedAt,
            ]);

            $students = $participants()->where('makeup_started_at', $startedAt)->pluck('student_id');
            $participants()->where('makeup_started_at', $startedAt)->update(['assessment_session_id' => $lobbyId]);
            DB::table('submissions')
                ->where('assignment_id', $session->assignment_id)
                ->whereIn('student_id', $students)
                ->whereNotNull('started_at')
                ->update(['assessment_session_id' => $lobbyId]);
        }
    }

    private function code(): string
    {
        $letters = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

        do {
            $code = '';

            while (strlen($code) < 6) {
                $code .= $letters[random_int(0, strlen($letters) - 1)];
            }
        } while (DB::table('assessment_sessions')->where('code', $code)->exists());

        return $code;
    }
};
