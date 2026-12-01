<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Appeals to replace a team's representative on a contract (spec 2026-12-02).
 *
 * The remaining members of a student team ask the client to replace the
 * representative who left, abandoned the team or became unavailable during a
 * project. Nothing changes until the client grants it; then the replacement
 * (chosen by role: Project Manager, Programmer, Quality Assurance Specialist,
 * System Analyst, else the first invited) takes over — see
 * App\Actions\Teams\DecideRepresentativeAppeal. `scenario` records which MoA
 * rule applied: before_signing (the MoA was redrawn with the new
 * representative) or after_signing (the signed MoA kept its signer).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('representative_appeals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agreement_id')->constrained()->cascadeOnDelete();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('representative_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason');
            $table->string('status', 20)->default('pending');
            $table->foreignId('replacement_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('scenario', 20)->nullable();
            $table->timestamps();

            $table->index(['agreement_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('representative_appeals');
    }
};
