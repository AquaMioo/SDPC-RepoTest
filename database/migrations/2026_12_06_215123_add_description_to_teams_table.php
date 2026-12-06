<?php

use App\Actions\Teams\GiveOwnTeam;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every Tier I student is a team, alone or with others (spec 2026-12-06).
 *
 * The team gets a Group Description of its own, written by its Project
 * Manager. Nullable: a team that has not written one falls back to its
 * representative's own Description (App\Support\StudentGroup), so no existing
 * profile or Recruit card turns up empty.
 *
 * The backfill hands a team to any student left without one, the same kind
 * sign up gives (GiveOwnTeam). Every screen is mounted on the current team, so
 * nobody should be without one; nothing is removed or renamed.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            $table->text('description')->nullable()->after('name');
        });

        User::query()
            ->where('role', UserRole::Student->value)
            ->whereDoesntHave('teams')
            ->each(fn (User $student) => app(GiveOwnTeam::class)->handle($student));
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            $table->dropColumn('description');
        });
    }
};
