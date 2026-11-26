<?php

use App\Enums\LegalDocument;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Content Management's Platform rules and System policies became the four legal
 * documents the landing page links to.
 *
 * The two old blocks are removed — SiteContentKey no longer has them, so they
 * would be rows nothing reads — and each legal document gets its initial text
 * as its first saved copy, unless one was somehow saved already.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('site_contents')->whereIn('key', ['rules', 'policies'])->delete();

        foreach (LegalDocument::cases() as $document) {
            if (DB::table('site_contents')->where('key', $document->value)->exists()) {
                continue;
            }

            DB::table('site_contents')->insert([
                'key' => $document->value,
                'body' => $document->defaultText(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Reverse the migrations.
     *
     * The removed rules and policies copy is not restored; take it from a backup.
     */
    public function down(): void
    {
        DB::table('site_contents')->whereIn('key', array_column(LegalDocument::cases(), 'value'))->delete();
    }
};
