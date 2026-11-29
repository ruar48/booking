<?php

use App\Enums\OpenPlayStackStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('open_play_stack_entries', function (Blueprint $table) {
            // When the player joined the line; their wait is counted from here.
            $table->timestamp('waiting_since')->nullable()->after('position');
            // Groups called from behind this player since they joined the line.
            $table->unsignedSmallInteger('times_skipped')->default(0)->after('waiting_since');
        });

        DB::table('open_play_stack_entries')
            ->where('status', OpenPlayStackStatus::Waiting->value)
            ->update(['waiting_since' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('open_play_stack_entries', function (Blueprint $table) {
            $table->dropColumn(['waiting_since', 'times_skipped']);
        });
    }
};
