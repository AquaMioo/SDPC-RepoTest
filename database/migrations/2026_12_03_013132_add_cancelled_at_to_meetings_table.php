<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A scheduled call can be cancelled (spec 2026-12-03).
 *
 * Cancelling stamps cancelled_at (and ended_at, so every check that asks
 * whether a call is still on already says no) and cancelled_by — null when
 * the platform cancelled it because the project was completed.
 *
 * The backfill closes the calls still booked on conversations archived
 * before this, which kept offering Join after their project was completed.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('meetings', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable()->after('ended_at');
            $table->foreignId('cancelled_by')->nullable()->after('cancelled_at')->constrained('users')->nullOnDelete();
        });

        DB::table('meetings')
            ->whereNotNull('scheduled_at')
            ->whereNull('started_at')
            ->whereNull('ended_at')
            ->whereIn('conversation_id', DB::table('conversations')->select('id')->whereNotNull('archived_at'))
            ->update(['cancelled_at' => now(), 'ended_at' => now()]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('meetings', function (Blueprint $table) {
            $table->dropForeign(['cancelled_by']);
        });

        Schema::table('meetings', function (Blueprint $table) {
            $table->dropColumn(['cancelled_at', 'cancelled_by']);
        });
    }
};
