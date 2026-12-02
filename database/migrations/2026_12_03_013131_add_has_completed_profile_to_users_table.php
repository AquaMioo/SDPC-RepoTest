<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mandatory student profile (spec 2026-12-03): a student needs a Description
 * and at least one skill before the rest of the platform opens.
 *
 * User::syncProfileCompletion() keeps this in step with the profile whenever
 * the student saves it. The backfill reads every existing student's profile,
 * so students who already have both keep their access and the rest are asked
 * to finish theirs. Nothing on any profile is changed.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('has_completed_profile')->default(false)->after('has_completed_onboarding');
        });

        $complete = DB::table('student_profiles')
            ->select('student_profiles.user_id')
            ->whereNotNull('student_profiles.biography')
            ->whereRaw("TRIM(student_profiles.biography) <> ''")
            ->whereExists(fn ($skills) => $skills
                ->select(DB::raw(1))
                ->from('skill_student_profile')
                ->whereColumn('skill_student_profile.student_profile_id', 'student_profiles.id'));

        DB::table('users')
            ->where('role', 'student')
            ->whereIn('id', $complete)
            ->update(['has_completed_profile' => true]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('has_completed_profile');
        });
    }
};
