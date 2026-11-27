<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which revision of the SDPC memorandum's wording an agreement reads.
 *
 * Revision 2 adds two Section IX terms: Termination Due to Unresponsiveness
 * and Change of Contract Administrator / Team Representative (numbered items
 * marked 'since' => 2 in config('agreements.sdpc_memorandum')). Everything
 * starts at revision 1. SDPC agreements nobody has signed move to revision 2,
 * the way 2026_10_03_033635 adopted the memorandum itself; anything somebody
 * signed keeps the words that signature was given for.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('agreements', function (Blueprint $table) {
            $table->unsignedTinyInteger('moa_revision')->default(1)->after('template');
        });

        DB::table('agreements')
            ->where('template', 'sdpc_moa')
            ->whereIn('status', ['draft', 'awaiting_signatures'])
            ->whereNotExists(fn ($signatures) => $signatures
                ->selectRaw('1')
                ->from('agreement_signatures')
                ->whereColumn('agreement_signatures.agreement_id', 'agreements.id'))
            ->update(['moa_revision' => 2]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('agreements', function (Blueprint $table) {
            $table->dropColumn('moa_revision');
        });
    }
};
