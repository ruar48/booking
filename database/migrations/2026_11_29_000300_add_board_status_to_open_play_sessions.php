<?php

use App\Enums\OpenPlayBoardStatus;
use App\Enums\OpenPlayFormat;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('open_play_sessions', function (Blueprint $table) {
            $table->string('board_status')->default(OpenPlayBoardStatus::NotStarted->value);
            $table->timestamp('board_started_at')->nullable();
        });

        // Sessions already being played keep going; past ones keep their results.
        $played = fn () => DB::table('open_play_sessions')
            ->where('format', OpenPlayFormat::PaddleStacking->value)
            ->whereIn('id', DB::table('open_play_stack_entries')->select('open_play_session_id'));

        $played()->where('ends_at', '>', now())->update([
            'board_status' => OpenPlayBoardStatus::Live->value,
            'board_started_at' => DB::raw('starts_at'),
        ]);

        $played()->where('ends_at', '<=', now())->update([
            'board_status' => OpenPlayBoardStatus::Ended->value,
            'board_started_at' => DB::raw('starts_at'),
        ]);
    }

    public function down(): void
    {
        Schema::table('open_play_sessions', function (Blueprint $table) {
            $table->dropColumn(['board_status', 'board_started_at']);
        });
    }
};
