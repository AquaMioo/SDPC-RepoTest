<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Title-case the person names already saved.
 *
 * From 2026-11-30 every name is saved formatted (App\Support\PersonName):
 * "nigen andrei" as "Nigen Andrei", "JUAN DELA CRUZ" as "Juan Dela Cruz".
 * This brings the accounts made before that into line, so a screen never
 * shows one person in capitals beside another in lower case: users.name,
 * first_name and last_name, and a business's owner_name.
 *
 * Only words typed entirely in one case change. A word that already mixes
 * cases ("McDonald") was written that way on purpose and keeps it, so a name
 * that is already correct is not touched at all. Email addresses, passwords
 * and business names are not name fields and are left alone, and so is the
 * administrator account, which is the platform's own ("SDPC Administrator").
 *
 * The rule is written out here rather than calling PersonName, so a later
 * change to that class cannot change what this migration did.
 */
return new class extends Migration
{
    /**
     * Generational suffixes that stay in capitals.
     *
     * @var list<string>
     */
    private const NUMERALS = ['ii', 'iii', 'iv', 'vi', 'vii', 'viii', 'ix'];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('users')
            ->select(['id', 'name', 'first_name', 'last_name'])
            /* Not the administrator: "SDPC Administrator" is the platform's own account, not a person who signed up. */
            ->where('role', '!=', 'admin')
            ->orderBy('id')
            ->chunkById(200, function ($users): void {
                foreach ($users as $user) {
                    $changes = [];

                    foreach (['name', 'first_name', 'last_name'] as $column) {
                        if (is_string($user->{$column}) && $user->{$column} !== '') {
                            $formatted = $this->format($user->{$column});

                            if ($formatted !== $user->{$column}) {
                                $changes[$column] = $formatted;
                            }
                        }
                    }

                    if ($changes !== []) {
                        DB::table('users')->where('id', $user->id)->update($changes);
                    }
                }
            });

        DB::table('client_profiles')
            ->select(['id', 'owner_name'])
            ->whereNotNull('owner_name')
            ->orderBy('id')
            ->chunkById(200, function ($profiles): void {
                foreach ($profiles as $profile) {
                    $formatted = $this->format($profile->owner_name);

                    if ($formatted !== '' && $formatted !== $profile->owner_name) {
                        DB::table('client_profiles')->where('id', $profile->id)->update(['owner_name' => $formatted]);
                    }
                }
            });
    }

    /**
     * Reverse the migrations.
     *
     * Nothing to undo: the casing people typed was not recorded, and a
     * formatted name is still the same name.
     */
    public function down(): void
    {
        //
    }

    /**
     * Trimmed, single-spaced, each word capitalised (see the class docblock).
     */
    private function format(string $name): string
    {
        $collapsed = trim((string) preg_replace('/\s+/u', ' ', $name));

        if ($collapsed === '') {
            return '';
        }

        $words = explode(' ', $collapsed);

        foreach ($words as $index => $word) {
            $lower = mb_strtolower($word);

            if ($index > 0 && in_array(rtrim($lower, '.'), self::NUMERALS, true)) {
                $words[$index] = mb_strtoupper($word);

                continue;
            }

            if ($word !== $lower && $word !== mb_strtoupper($word)) {
                $words[$index] = mb_strtoupper(mb_substr($word, 0, 1)).mb_substr($word, 1);

                continue;
            }

            $words[$index] = (string) preg_replace_callback(
                "/(^|[-'’])(\\pL)/u",
                fn (array $match): string => $match[1].mb_strtoupper($match[2]),
                $lower,
            );
        }

        return implode(' ', $words);
    }
};
