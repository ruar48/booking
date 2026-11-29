<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paddle-stacking games are kept with the bracket matches. A bracket match is
 * between two registrations; a paddle game is between two teams drawn fresh
 * each time, so its players are listed in open_play_match_players and
 * entry1/entry2_score hold the two teams' scores. game_number is what tells
 * them apart: set on paddle games, null on bracket matches.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('open_play_matches', function (Blueprint $table) {
            $table->unsignedInteger('game_number')->nullable();
            $table->foreignId('resource_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();

            // game_number first: led by the session, MySQL would adopt this as
            // the session foreign key's index and refuse to drop it again.
            $table->unique(['game_number', 'open_play_session_id'], 'op_match_game_unique');
        });

        Schema::create('open_play_match_players', function (Blueprint $table) {
            $table->id();
            $table->foreignId('open_play_match_id')->constrained()->cascadeOnDelete();
            $table->foreignId('player_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('team');
            // The player's level when the game was called, so history keeps
            // its meaning after a player moves up.
            $table->string('skill_level');

            $table->unique(['open_play_match_id', 'player_id'], 'op_match_player_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('open_play_match_players');

        Schema::table('open_play_matches', function (Blueprint $table) {
            $table->dropUnique('op_match_game_unique');
            $table->dropForeign(['resource_id']);
            $table->dropColumn(['game_number', 'resource_id', 'started_at', 'completed_at']);
        });
    }
};
