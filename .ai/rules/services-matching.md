---
paths:
  - app/Services/Matching/SkillInference.php
---

# Services Matching

## Stem to a fixed point, and never pad the needle
Both the vocabulary key and the searched text go through normalise()/stem(), so the reduction must be order-independent — a single pass sent "orders" to "ord" (via -ers) but "ordering" only to "order" (via -ing) and the forms stopped matching. The loop runs until stable. Also: normalise() must not pad with spaces; the result is used inside a word-boundary regex, and a trailing space put the boundary in the wrong place and matched nothing. Use `php artisan matching:explain "phrase"` to check a change.

## Keep # and ++ in words; names come from namesFor(), not slugs
normalise() tokenises letters/digits plus a trailing "#" or "++", and mentions() anchors on spaces ((?<!\S)/(?!\S)), so C, C# and C++ stay three skills; a lone "+" still splits ("Laravel+React"). mentions() also tries a name with inner . / - removed, so "NodeJS" finds Node.js and "CICD" finds CI/CD. MatchingEngine::names() and the Gemini "category usually needs" line use namesFor(): a slug drops punctuation (C# is slug "c"), so never rebuild a name from a slug. Vocabulary traps found 2026-11-29: "hardware" here means a hardware store, "desktop"/"embedded" alone appear in web briefs ("works on desktop", "embedded map"), "security" in boarding-house deposits; use the noun phrases instead.
