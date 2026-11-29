<?php

namespace App\Services\Matching;

use App\Models\Skill;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Turns the words a person actually types into skills the platform knows.
 *
 * A client searching "POS for my store" is describing a problem, not a
 * technology stack. Matching their words directly against skill names finds
 * nothing, because no student lists "POS" as a skill — they list payment
 * integration and MySQL. This is the layer that closes that gap.
 *
 * The map is domain vocabulary, not synonyms: each entry is a kind of system
 * local businesses ask for, pointing at what building one actually takes.
 */
class SkillInference
{
    /**
     * Domain phrases mapped onto the skill slugs building one implies.
     *
     * @var array<string, list<string>>
     */
    protected const DOMAIN_SKILLS = [
        'pos' => ['payment-integration', 'mysql', 'system-analysis', 'php', 'laravel'],
        'point of sale' => ['payment-integration', 'mysql', 'system-analysis', 'php', 'laravel'],
        'inventory' => ['mysql', 'data-analytics', 'forecasting', 'system-analysis'],
        'stock' => ['mysql', 'data-analytics', 'forecasting'],
        'sales' => ['payment-integration', 'data-analytics', 'mysql'],
        'payment' => ['payment-integration', 'api-integration'],
        'billing' => ['payment-integration', 'mysql'],
        'payroll' => ['data-analytics', 'mysql', 'system-analysis'],
        'accounting' => ['data-analytics', 'mysql'],
        'ledger' => ['data-analytics', 'mysql'],
        'booking' => ['api-integration', 'mysql', 'uiux-design'],
        'appointment' => ['api-integration', 'mysql', 'uiux-design'],
        'reservation' => ['api-integration', 'mysql'],
        'scheduling' => ['system-analysis', 'mysql'],
        'delivery' => ['api-integration', 'mysql', 'system-analysis'],
        'logistics' => ['api-integration', 'data-analytics', 'system-analysis'],
        'dispatch' => ['api-integration', 'system-analysis'],
        'tracking' => ['api-integration', 'mysql'],
        'records' => ['mysql', 'system-analysis'],
        'enrollment' => ['mysql', 'system-analysis'],
        'attendance' => ['mysql', 'system-analysis'],
        'reporting' => ['data-analytics', 'technical-writing'],
        'analytics' => ['data-analytics', 'forecasting'],
        'forecast' => ['forecasting', 'data-analytics'],
        'website' => ['react', 'laravel', 'tailwind-css', 'uiux-design'],
        'web app' => ['react', 'laravel', 'tailwind-css'],
        'web based' => ['react', 'laravel', 'tailwind-css'],
        'portal' => ['laravel', 'react', 'mysql'],
        'dashboard' => ['react', 'data-analytics', 'uiux-design'],
        'mobile' => ['flutter', 'dart', 'react-native'],
        'android' => ['flutter', 'dart', 'kotlin'],
        'ios' => ['swift', 'flutter'],
        'app' => ['flutter', 'react-native'],
        'chat' => ['api-integration', 'firebase'],
        'messaging' => ['api-integration', 'firebase'],
        'real time' => ['api-integration', 'firebase', 'redis'],
        'real-time' => ['api-integration', 'firebase', 'redis'],
        'sms' => ['api-integration'],
        'notification' => ['api-integration', 'firebase'],
        'ecommerce' => ['payment-integration', 'laravel', 'react'],
        'e-commerce' => ['payment-integration', 'laravel', 'react'],
        'online store' => ['payment-integration', 'laravel', 'react'],
        'ordering' => ['payment-integration', 'mysql', 'uiux-design'],
        'menu' => ['uiux-design', 'mysql'],
        'map' => ['api-integration'],
        'geolocation' => ['api-integration'],
        'gps' => ['api-integration'],
        'deployment' => ['deployment-devops'],
        'hosting' => ['deployment-devops'],
        'testing' => ['quality-assurance'],
        'documentation' => ['technical-writing'],
        'design' => ['uiux-design'],
        'redesign' => ['uiux-design'],

        /*
         * Local vocabulary.
         *
         * The entries above are generic software words; these are the kinds of
         * business a San Jose Del Monte client actually runs, in the words
         * they use for them. Without this half, "sari-sari store inventory"
         * only matched on "inventory" and the platform understood the least
         * specific part of the sentence.
         *
         * These mappings are a starting point written from the outside. If one
         * is wrong for how these businesses really work, this is the list to
         * correct — every entry is independent.
         */
        'sari-sari' => ['payment-integration', 'mysql', 'forecasting'],
        'sari sari' => ['payment-integration', 'mysql', 'forecasting'],
        'tindahan' => ['payment-integration', 'mysql', 'forecasting'],
        'utang' => ['mysql', 'data-analytics', 'system-analysis'],
        'lista' => ['mysql', 'system-analysis'],
        'resibo' => ['payment-integration', 'mysql'],
        'receipt' => ['payment-integration', 'mysql'],
        'invoice' => ['payment-integration', 'mysql'],
        'bayad center' => ['payment-integration', 'api-integration', 'mysql'],
        'bayad' => ['payment-integration', 'api-integration'],
        'remittance' => ['payment-integration', 'api-integration', 'mysql'],
        'piso wifi' => ['api-integration', 'mysql', 'deployment-devops'],
        'vendo' => ['api-integration', 'mysql'],
        'boarding house' => ['mysql', 'payment-integration', 'system-analysis'],
        'rental' => ['mysql', 'payment-integration', 'system-analysis'],
        'tenant' => ['mysql', 'system-analysis'],
        'apartment' => ['mysql', 'payment-integration'],
        'poultry' => ['mysql', 'data-analytics', 'forecasting'],
        'farm' => ['mysql', 'data-analytics', 'forecasting'],
        'livestock' => ['mysql', 'data-analytics', 'forecasting'],
        'harvest' => ['data-analytics', 'forecasting'],
        'tricycle' => ['mysql', 'system-analysis'],
        'toda' => ['mysql', 'system-analysis', 'payment-integration'],
        'cooperative' => ['mysql', 'payment-integration', 'data-analytics'],
        'membership' => ['mysql', 'payment-integration'],
        'carinderia' => ['payment-integration', 'mysql', 'uiux-design'],
        'eatery' => ['payment-integration', 'mysql', 'uiux-design'],
        'canteen' => ['payment-integration', 'mysql', 'uiux-design'],
        'laundry' => ['mysql', 'system-analysis'],
        'pharmacy' => ['mysql', 'forecasting', 'data-analytics'],
        'botica' => ['mysql', 'forecasting', 'data-analytics'],
        'clinic' => ['mysql', 'system-analysis', 'api-integration'],
        'water refilling' => ['mysql', 'api-integration', 'system-analysis'],
        'job order' => ['mysql', 'system-analysis'],
        'barangay' => ['mysql', 'system-analysis', 'technical-writing'],

        /*
         * The capstone domains beyond web work, added with the categories of
         * the same names (App\Enums\ProjectCategory). A category's own words
         * reach these entries — "IoT / embedded & smart systems" reads as iot,
         * embedded and smart system — so a posting filed under one implies its
         * stack even when the description never names a technology, and the
         * same words in a description or a typed search do the same.
         *
         * Single-word entries are chosen to be unambiguous on their own:
         * "security" alone is left out because boarding-house briefs mean a
         * deposit, "networking" because it stems to "network", which a branch
         * network is not, and "hardware" because here that is a store. Desktop
         * and embedded need their noun for the same reason — a website that
         * "works on desktop" or has "an embedded map" is still a website.
         */
        'desktop app' => ['c', 'net', 'java', 'winforms', 'wpf', 'electron'],
        'desktop application' => ['c', 'net', 'java', 'winforms', 'wpf', 'electron'],
        'desktop software' => ['c', 'net', 'java', 'winforms', 'wpf', 'electron'],
        'desktop system' => ['c', 'net', 'java', 'winforms', 'wpf', 'electron'],
        'iot' => ['arduino', 'esp32', 'raspberry-pi', 'embedded-cc', 'micropython', 'mqtt', 'sensors-actuators'],
        'internet of things' => ['arduino', 'esp32', 'raspberry-pi', 'embedded-cc', 'micropython', 'mqtt', 'sensors-actuators'],
        'embedded system' => ['embedded-cc', 'arduino', 'esp32', 'c-plus-plus'],
        'embedded device' => ['embedded-cc', 'arduino', 'esp32', 'c-plus-plus'],
        'smart system' => ['arduino', 'esp32', 'sensors-actuators', 'mqtt'],
        'smart home' => ['arduino', 'esp32', 'sensors-actuators', 'mqtt'],
        'sensor' => ['sensors-actuators', 'arduino', 'esp32'],
        'microcontroller' => ['arduino', 'esp32', 'esp8266', 'embedded-cc'],
        'circuit' => ['pcb-circuit-prototyping', 'arduino'],
        'rfid' => ['arduino', 'esp32', 'serial-bluetooth-lora-communication'],
        'bluetooth' => ['serial-bluetooth-lora-communication', 'esp32'],
        'lora' => ['serial-bluetooth-lora-communication', 'esp32'],
        'ar' => ['arvr', 'unity', 'c-unity', 'arcore', 'arkit', 'vuforia', '3d-modeling'],
        'augmented reality' => ['arvr', 'unity', 'c-unity', 'arcore', 'arkit', 'vuforia', '3d-modeling'],
        'vr' => ['arvr', 'unity', 'c-unity', 'unreal-engine', 'c-plus-plus', 'openxr', 'blender', '3d-modeling'],
        'virtual reality' => ['arvr', 'unity', 'c-unity', 'unreal-engine', 'c-plus-plus', 'openxr', 'blender', '3d-modeling'],
        '3d' => ['3d-modeling', 'blender', 'unity', 'threejs', 'webgl'],
        'virtual tour' => ['threejs', 'webgl', 'webxr', '3d-modeling'],
        'ai' => ['machine-learning', 'python', 'natural-language-processing-nlp', 'computer-vision', 'llm-gemini-api-integration'],
        'artificial intelligence' => ['machine-learning', 'python', 'natural-language-processing-nlp', 'computer-vision', 'llm-gemini-api-integration'],
        'machine learning' => ['machine-learning', 'python', 'scikit-learn', 'tensorflow', 'pytorch', 'pandas', 'data-analytics', 'sql'],
        'deep learning' => ['deep-learning', 'tensorflow', 'pytorch', 'python'],
        'neural network' => ['deep-learning', 'tensorflow', 'pytorch', 'python'],
        'data science' => ['python', 'pandas', 'machine-learning', 'data-analytics'],
        'chatbot' => ['llm-gemini-api-integration', 'natural-language-processing-nlp', 'api-integration', 'python'],
        'nlp' => ['natural-language-processing-nlp', 'python'],
        'natural language' => ['natural-language-processing-nlp', 'python'],
        'sentiment' => ['natural-language-processing-nlp', 'machine-learning', 'python'],
        'image recognition' => ['computer-vision', 'opencv', 'deep-learning', 'python'],
        'face recognition' => ['computer-vision', 'opencv', 'deep-learning', 'python'],
        'facial recognition' => ['computer-vision', 'opencv', 'deep-learning', 'python'],
        'object detection' => ['computer-vision', 'opencv', 'deep-learning', 'python'],
        'ocr' => ['ocr', 'computer-vision', 'python'],
        'predict' => ['predictive-modeling', 'machine-learning', 'python'],
        'prediction' => ['predictive-modeling', 'machine-learning', 'python'],
        'predictive' => ['predictive-modeling', 'machine-learning', 'python'],
        'game' => ['unity', 'c-unity', 'godot', 'unreal-engine', 'blender', 'uiux-design'],
        'gaming' => ['unity', 'c-unity', 'godot', 'unreal-engine', 'blender', 'uiux-design'],
        'gamified' => ['unity', 'godot', 'uiux-design', 'javascript'],
        'gamification' => ['unity', 'godot', 'uiux-design', 'javascript'],
        'cybersecurity' => ['network-security', 'penetration-testing', 'owasp', 'encryption-auth-oauth-2fa', 'linux', 'python'],
        'cyber security' => ['network-security', 'penetration-testing', 'owasp', 'encryption-auth-oauth-2fa', 'linux', 'python'],
        'network tool' => ['network-security', 'cisco-networking', 'linux-administration', 'python'],
        'network monitoring' => ['network-security', 'cisco-networking', 'linux-administration'],
        'vulnerability' => ['penetration-testing', 'owasp', 'network-security'],
        'firewall' => ['network-security', 'linux-administration', 'cisco-networking'],
        'intrusion' => ['network-security', 'linux-administration'],
        'phishing' => ['network-security', 'owasp'],
        'encryption' => ['encryption-auth-oauth-2fa'],
        'authentication' => ['encryption-auth-oauth-2fa'],
        'two factor' => ['encryption-auth-oauth-2fa'],
        '2fa' => ['encryption-auth-oauth-2fa'],
        'automation' => ['api-integration', 'rest-apis', 'python'],
        'automate' => ['api-integration', 'rest-apis', 'python'],
        'integration' => ['api-integration', 'rest-apis'],
        'api' => ['api-integration', 'rest-apis'],
        'webhook' => ['api-integration', 'rest-apis'],
        'queue' => ['websockets', 'mysql', 'uiux-design'],
        'queuing' => ['websockets', 'mysql', 'uiux-design'],
    ];

    /**
     * Skill names by slug, loaded once and reloaded when a slug is missing.
     *
     * @var array<string, string>|null
     */
    protected ?array $names = null;

    /**
     * Infer skill slugs from free text.
     *
     * Matches both the domain vocabulary above and the names of skills the
     * platform already knows, so "we need Laravel and a POS" contributes from
     * both halves of the sentence.
     *
     * @return Collection<int, string>
     */
    public function fromText(string $text): Collection
    {
        $haystack = $this->normalise($text);

        $inferred = collect(self::DOMAIN_SKILLS)
            ->filter(fn (array $skills, string $phrase) => $this->mentions($haystack, $phrase))
            ->flatten()
            ->values();

        return $inferred
            ->merge($this->namedSkills($haystack))
            ->unique()
            ->values();
    }

    /**
     * Get the phrases from the map that this text actually used.
     *
     * Surfaced so the explanation can say which words drove the match rather
     * than presenting a number with no reasoning behind it.
     *
     * @return Collection<int, string>
     */
    public function phrasesIn(string $text): Collection
    {
        $haystack = $this->normalise($text);

        return collect(array_keys(self::DOMAIN_SKILLS))
            ->filter(fn (string $phrase) => $this->mentions($haystack, $phrase))
            ->values();
    }

    /**
     * Match skills the platform stores by name, e.g. "Laravel" or "MySQL".
     *
     * @return Collection<int, string>
     */
    protected function namedSkills(string $haystack): Collection
    {
        return Skill::query()
            ->get(['slug', 'name'])
            ->filter(fn (Skill $skill) => $this->mentions($haystack, $skill->name))
            ->pluck('slug')
            ->values();
    }

    /**
     * Turn skill slugs into the names a person reads: "C#", not "C".
     *
     * The slug is a URL key, and a slug says nothing about punctuation —
     * C# is stored as "c", Node.js as "nodejs" — so a name rebuilt from one
     * came out as "C" or "Nodejs". Names are looked up instead, with one query
     * per instance, reloaded once if a slug it has not seen turns up.
     *
     * @param  Collection<int, string>  $slugs
     * @return list<string>
     */
    public function namesFor(Collection $slugs): array
    {
        if ($this->names === null || $slugs->contains(fn (string $slug): bool => ! isset($this->names[$slug]))) {
            $this->names = Skill::query()->pluck('name', 'slug')->all();
        }

        return $slugs
            ->map(fn (string $slug): string => $this->names[$slug] ?? str($slug)->replace('-', ' ')->title()->toString())
            ->values()
            ->all();
    }

    /**
     * Determine if the text uses a phrase as a whole word.
     *
     * Both sides are reduced to a common word form first, so "tracker" reaches
     * the "tracking" entry and "orders" reaches "ordering". Without it the
     * vocabulary would need every inflection of every phrase spelled out, and
     * the one a client happened to type would be the one missing.
     *
     * Still anchored on whole words, which is what stops "app" matching
     * "happy" and "map" matching "company". The normalised text is words
     * separated by single spaces, so a word ends at a space or at either end —
     * not at "#" or "+", which belong to the word: "c" must not match "c#".
     *
     * A name written with punctuation inside it is also tried with that
     * punctuation dropped, so "Node.js" is found in "NodeJS" as well as in
     * "Node.js", and "CI/CD" in "CICD".
     */
    protected function mentions(string $haystack, string $needle): bool
    {
        $joined = preg_replace('/(?<=[\p{L}\p{N}])[.\/-](?=[\p{L}\p{N}])/u', '', $needle) ?? $needle;

        foreach (array_unique([$needle, $joined]) as $form) {
            $normalised = $this->normalise($form);

            if ($normalised !== '' && preg_match('/(?<!\S)'.preg_quote($normalised, '/').'(?!\S)/u', $haystack) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reduce text to the word forms the vocabulary is compared against.
     *
     * A word is letters and digits, plus a trailing "#" or "++" — so C#, C++
     * and F# survive as themselves instead of collapsing into "c" and "f",
     * which made "C" match every C# brief and the reverse. A lone "+" still
     * separates words ("PHP+MySQL" is two), and so does every other mark:
     * "Node.js" reads as "node js", "UI/UX" as "ui ux".
     */
    protected function normalise(string $text): string
    {
        preg_match_all('/[\p{L}\p{N}]+(?:\+\+|#)?/u', Str::lower($text), $matches);

        /*
         * No padding. The needle is normalised through here too, and a
         * trailing space would sit inside the pattern where the word-boundary
         * lookahead expects the end of the word — which matched nothing at all.
         */
        return collect($matches[0])->map(fn (string $word) => $this->stem($word))->implode(' ');
    }

    /**
     * Strip the handful of endings that separate one word form from another.
     *
     * Deliberately crude. A real stemmer would earn its keep over a corpus;
     * here the vocabulary is a few dozen short phrases, and the only job is to
     * stop "booking" and "bookings" being treated as different ideas.
     */
    protected function stem(string $word): string
    {
        /*
         * Applied until nothing more comes off, not once. A single pass took
         * "orders" to "ord" (via -ers) but "ordering" only to "order" (via
         * -ing), so the two forms of the same word stopped matching. Running
         * to a fixed point makes the reduction order-independent: both land on
         * "ord". Over-stemming is fine here as long as it is symmetric.
         */
        for ($pass = 0; $pass < 3; $pass++) {
            $before = $word;

            foreach (['ings', 'ing', 'ers', 'er', 's'] as $suffix) {
                if (str_ends_with($word, $suffix) && mb_strlen($word) > mb_strlen($suffix) + 2) {
                    $word = mb_substr($word, 0, -mb_strlen($suffix));

                    break;
                }
            }

            if ($word === $before) {
                break;
            }
        }

        return $word;
    }
}
