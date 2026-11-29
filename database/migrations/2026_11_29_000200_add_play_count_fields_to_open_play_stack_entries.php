<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('open_play_stack_entries', function (Blueprint $table) {
            // Games a latecomer is counted as having played, so they join the
            // line level with the others instead of ahead of them.
            $table->unsignedSmallInteger('games_credit')->default(0)->after('games_played');
            // The latest game called when the player's own last game ended.
            // They rest until a later one is called.
            $table->unsignedInteger('rests_through_game')->nullable()->after('games_credit');
        });
    }

    public function down(): void
    {
        Schema::table('open_play_stack_entries', function (Blueprint $table) {
            $table->dropColumn(['games_credit', 'rests_through_game']);
        });
    }
};
