<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Student team roles: four jobs, one holder each (App\Enums\StudentTeamRole).
 *
 * team_members.role keeps the team's permissions (owner / member), and the
 * job moves to its own column, team_role, unique per team so no two members
 * can hold the same one. Pending invitations carry the job they promise.
 *
 * Backfill: on every student team the owner becomes the Project Manager, and
 * each member's old job title moves across (Lead Programmer → Programmer,
 * Quality Assurance → Quality Assurance Specialist, System Analyst stays).
 * A member titled Project Manager, or a second holder of a title from before
 * titles were exclusive, is left unassigned for the Project Manager to place.
 * The old job titles in `role` become `member`. down() puts them back.
 */
return new class extends Migration
{
    /** Old job title in team_members.role → new team role. */
    private const FORWARD = [
        'lead_programmer' => 'programmer',
        'system_analyst' => 'system_analyst',
        'quality_assurance' => 'quality_assurance_specialist',
    ];

    /** Every old job title, which becomes a plain `member` once moved. */
    private const OLD_TITLES = ['project_manager', 'lead_programmer', 'system_analyst', 'quality_assurance'];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('team_members', function (Blueprint $table) {
            $table->string('team_role', 40)->nullable()->after('role');
            $table->unique(['team_id', 'team_role']);
        });

        Schema::table('team_invitations', function (Blueprint $table) {
            $table->string('team_role', 40)->nullable()->after('role');
        });

        $studentOwners = DB::table('team_members')
            ->join('users', 'users.id', '=', 'team_members.user_id')
            ->where('team_members.role', 'owner')
            ->where('users.role', 'student')
            ->pluck('team_members.team_id', 'team_members.id');

        foreach ($studentOwners as $membershipId => $teamId) {
            DB::table('team_members')->where('id', $membershipId)->update(['team_role' => 'project_manager']);

            $taken = ['project_manager'];

            $members = DB::table('team_members')
                ->where('team_id', $teamId)
                ->where('id', '!=', $membershipId)
                ->orderBy('id')
                ->get(['id', 'role']);

            foreach ($members as $member) {
                $teamRole = self::FORWARD[$member->role] ?? null;

                if ($teamRole !== null && in_array($teamRole, $taken, true)) {
                    $teamRole = null;
                }

                if ($teamRole !== null) {
                    $taken[] = $teamRole;
                }

                DB::table('team_members')->where('id', $member->id)->update([
                    'team_role' => $teamRole,
                    'role' => in_array($member->role, self::OLD_TITLES, true) ? 'member' : $member->role,
                ]);
            }
        }

        foreach (self::OLD_TITLES as $title) {
            DB::table('team_invitations')->where('role', $title)->update([
                'team_role' => self::FORWARD[$title] ?? null,
                'role' => 'member',
            ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $back = array_flip(self::FORWARD);

        foreach ($back as $teamRole => $title) {
            DB::table('team_members')->where('team_role', $teamRole)->where('role', '!=', 'owner')->update(['role' => $title]);
            DB::table('team_invitations')->where('team_role', $teamRole)->update(['role' => $title]);
        }

        if (Schema::hasColumn('team_members', 'team_role')) {
            Schema::table('team_members', function (Blueprint $table) {
                $table->dropUnique(['team_id', 'team_role']);
            });

            Schema::table('team_members', function (Blueprint $table) {
                $table->dropColumn('team_role');
            });
        }

        if (Schema::hasColumn('team_invitations', 'team_role')) {
            Schema::table('team_invitations', function (Blueprint $table) {
                $table->dropColumn('team_role');
            });
        }
    }
};
