<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Code choices can exceed 255 characters; validation allows 1,000.
    public function up(): void
    {
        Schema::table('assignment_choices', function (Blueprint $table) {
            $table->text('choice_text')->change();
        });
    }

    public function down(): void
    {
        Schema::table('assignment_choices', function (Blueprint $table) {
            $table->string('choice_text')->change();
        });
    }
};
