<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assessment_sessions', function (Blueprint $table) {
            $table->unsignedSmallInteger('violation_limit')->nullable();
            $table->string('violation_action', 10)->default('warn');
        });

        Schema::table('session_participants', function (Blueprint $table) {
            $table->string('nickname', 20)->nullable();
            $table->string('avatar', 20)->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->unsignedInteger('forgiven_violations')->default(0);
        });

        Schema::create('session_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('session_participant_id')->constrained()->cascadeOnDelete();
            $table->string('body', 200);
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('session_messages');

        Schema::table('session_participants', function (Blueprint $table) {
            $table->dropColumn(['nickname', 'avatar', 'locked_at', 'forgiven_violations']);
        });

        Schema::table('assessment_sessions', function (Blueprint $table) {
            $table->dropColumn(['violation_limit', 'violation_action']);
        });
    }
};
