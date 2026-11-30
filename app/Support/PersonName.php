<?php

namespace App\Support;

/**
 * How a person's name is written on SDPC: each word capitalised.
 *
 * "nigen andrei" is saved as "Nigen Andrei", "JUAN DELA CRUZ" as "Juan Dela
 * Cruz". Applied on the server wherever a name is saved — registration, the
 * Settings profile, a batch-added teammate, a business owner's name — so the
 * database holds the formatted name and every screen, the MoA included, reads
 * it the same way. Nothing here touches an email address, a username or a
 * password; only name fields go through it.
 *
 * A word typed in one case — all lower or all upper — is title-cased, with
 * a capital after a hyphen or apostrophe too ("maria-clara" → "Maria-Clara",
 * "o'neil" → "O'Neil"). A word that already mixes cases ("McDonald",
 * "DeGuzman") was capitalised on purpose and is left alone apart from its
 * first letter, so a name already written correctly is not changed. A roman
 * numeral after the first word stays in capitals ("Juan Dela Cruz III").
 */
class PersonName
{
    /**
     * What a name may contain: letters (any script, with their accents),
     * spaces, and the period, apostrophe and hyphen names use. It must start
     * with a letter. Used as a validation rule on every name field.
     */
    public const PATTERN = "/^[\\pL\\pM][\\pL\\pM\\s.'’-]*$/u";

    /**
     * Generational suffixes that stay in capitals.
     *
     * @var list<string>
     */
    private const NUMERALS = ['ii', 'iii', 'iv', 'vi', 'vii', 'viii', 'ix'];

    /**
     * The validation rule for a name field.
     */
    public static function rule(): string
    {
        return 'regex:'.self::PATTERN;
    }

    /**
     * Format a name: trimmed, single-spaced, each word capitalised.
     */
    public static function format(?string $name): string
    {
        $collapsed = trim((string) preg_replace('/\s+/u', ' ', (string) $name));

        if ($collapsed === '') {
            return '';
        }

        $words = explode(' ', $collapsed);

        return implode(' ', array_map(
            fn (string $word, int $index): string => self::word($word, $index === 0),
            $words,
            array_keys($words),
        ));
    }

    /**
     * Format one word of a name.
     */
    private static function word(string $word, bool $isFirst): string
    {
        $lower = mb_strtolower($word);

        if (! $isFirst && in_array(rtrim($lower, '.'), self::NUMERALS, true)) {
            return mb_strtoupper($word);
        }

        /* Mixed case was typed that way on purpose: keep it, capital first letter only. */
        if ($word !== $lower && $word !== mb_strtoupper($word)) {
            return mb_strtoupper(mb_substr($word, 0, 1)).mb_substr($word, 1);
        }

        return (string) preg_replace_callback(
            "/(^|[-'’])(\\pL)/u",
            fn (array $match): string => $match[1].mb_strtoupper($match[2]),
            $lower,
        );
    }
}
