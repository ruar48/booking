<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('open_play_stack_entries', function (Blueprint $table) {
            // Set while a winning team waits to face another winning team.
            $table->foreignId('won_game_id')
                ->nullable()
                ->constrained('open_play_matches')
                ->nullOnDelete();
        });

        Schema::table('open_play_matches', function (Blueprint $table) {
            $table->boolean('winners_match')->default(false)->after('game_number');
        });
    }

    public function down(): void
    {
        Schema::table('open_play_stack_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('won_game_id');
        });

        Schema::table('open_play_matches', function (Blueprint $table) {
            $table->dropColumn('winners_match');
        });
    }
};
