<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Archive a project's conversation once the project is completed.
 *
 * Completing a project (CompleteProject) now stamps archived_at on the thread
 * between the business and the student it contracted for that project. An
 * archived thread keeps its history for everyone who could read it, but it
 * is read-only and listed under the active ones (Conversation::isArchived).
 * Threads about any other project are never touched.
 *
 * The backfill archives the threads of projects completed before this, on
 * the day each was completed.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable()->after('student_read_message_id');
        });

        DB::table('agreements')
            ->join('applications', 'applications.id', '=', 'agreements.application_id')
            ->where('agreements.status', 'completed')
            ->whereNull('agreements.deleted_at')
            ->select(['agreements.project_id', 'applications.user_id', 'agreements.completed_at'])
            ->orderBy('agreements.id')
            ->get()
            ->each(function (object $completed): void {
                DB::table('conversations')
                    ->where('project_id', $completed->project_id)
                    ->where('user_id', $completed->user_id)
                    ->whereNull('archived_at')
                    ->update(['archived_at' => $completed->completed_at ?? now()]);
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn('archived_at');
        });
    }
};
