<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('open_play_stack_entries', function (Blueprint $table) {
            // The game they were in the draw for but not picked. The next one
            // must include them; whoever missed out first goes first.
            $table->unsignedInteger('missed_draw_game')->nullable()->after('on_hold');
        });
    }

    public function down(): void
    {
        Schema::table('open_play_stack_entries', function (Blueprint $table) {
            $table->dropColumn('missed_draw_game');
        });
    }
};
