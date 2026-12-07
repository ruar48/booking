<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('open_play_stack_entries', function (Blueprint $table) {
            // "Not yet": keeps their place in line, but they aren't called.
            $table->boolean('on_hold')->default(false)->after('times_skipped');
        });
    }

    public function down(): void
    {
        Schema::table('open_play_stack_entries', function (Blueprint $table) {
            $table->dropColumn('on_hold');
        });
    }
};
