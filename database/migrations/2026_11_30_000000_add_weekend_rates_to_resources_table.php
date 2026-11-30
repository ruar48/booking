<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional Saturday/Sunday rates (see BookingPricer). Left null, a court keeps
 * charging its existing rates all week, and existing bookings keep the amount
 * they were priced at.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('resources', function (Blueprint $table) {
            $table->decimal('weekend_hourly_rate', 10, 2)->nullable()->after('evening_rate');
            $table->decimal('weekend_evening_rate', 10, 2)->nullable()->after('weekend_hourly_rate');
        });
    }

    public function down(): void
    {
        Schema::table('resources', function (Blueprint $table) {
            $table->dropColumn(['weekend_hourly_rate', 'weekend_evening_rate']);
        });
    }
};
