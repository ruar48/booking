<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('open_play_stack_entries', function (Blueprint $table) {
            // Locked-in partners point at each other.
            $table->foreignId('partner_entry_id')
                ->nullable()
                ->constrained('open_play_stack_entries')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('open_play_stack_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('partner_entry_id');
        });
    }
};
