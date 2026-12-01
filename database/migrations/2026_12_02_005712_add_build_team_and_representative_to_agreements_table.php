<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Record which student team built each contract, and who represents it now.
 *
 * student_team_id: the team the signing student was on when the contract was
 * drafted. Teammates used to be found through the signer's CURRENT team, so a
 * student who finished a project with one team and joined another handed the
 * new team every old contract, MoA and addendum of theirs. Access now follows
 * the team that did the work (Agreement::hasTeammate).
 *
 * representative_id: the student who represents the team on a signed
 * contract after the client approved a replacement (RepresentativeAppeal).
 * Null means the signer still does. student_id never changes on a signed
 * contract — it is who signed.
 *
 * The backfill takes the signer's team for every contract still in hand (a
 * team on a build cannot be left, so it is still that team). A finished or
 * retired one keeps the signer's team only if they were already on it when
 * it ended; otherwise the project thread's team, when it has one; otherwise
 * none, which leaves the signer as the only student who can open it.
 */
return new class extends Migration
{
    /**
     * Statuses of a contract still being negotiated or built.
     *
     * @var list<string>
     */
    private const IN_HAND = ['draft', 'awaiting_signatures', 'active'];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('agreements', function (Blueprint $table) {
            $table->foreignId('student_team_id')->nullable()->after('student_id')->constrained('teams')->nullOnDelete();
            $table->foreignId('representative_id')->nullable()->after('student_team_id')->constrained('users')->nullOnDelete();
        });

        DB::table('agreements')
            ->select(['id', 'project_id', 'student_id', 'status', 'completed_at', 'updated_at'])
            ->orderBy('id')
            ->each(function (object $agreement): void {
                DB::table('agreements')
                    ->where('id', $agreement->id)
                    ->update(['student_team_id' => $this->buildTeam($agreement)]);
            });
    }

    /**
     * Work out the team the signer built this contract with.
     */
    private function buildTeam(object $agreement): ?int
    {
        $membership = DB::table('team_members')
            ->join('teams', 'teams.id', '=', 'team_members.team_id')
            ->where('team_members.user_id', $agreement->student_id)
            ->orderBy('team_members.id')
            ->select(['team_members.team_id', 'team_members.created_at'])
            ->first();

        if (in_array($agreement->status, self::IN_HAND, true)) {
            return $membership?->team_id;
        }

        $endedAt = $agreement->completed_at ?? $agreement->updated_at;

        if ($membership !== null && ($membership->created_at === null || $endedAt === null || $membership->created_at <= $endedAt)) {
            return $membership->team_id;
        }

        $threadTeam = DB::table('conversations')
            ->where('project_id', $agreement->project_id)
            ->where('user_id', $agreement->student_id)
            ->whereNotNull('student_team_id')
            ->value('student_team_id');

        return $threadTeam === null ? null : (int) $threadTeam;
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('agreements', function (Blueprint $table) {
            $table->dropForeign(['representative_id']);
            $table->dropForeign(['student_team_id']);
        });

        Schema::table('agreements', function (Blueprint $table) {
            $table->dropColumn(['representative_id', 'student_team_id']);
        });
    }
};
