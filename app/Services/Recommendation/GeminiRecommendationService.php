<?php

namespace App\Services\Recommendation;

use App\Enums\ProjectStatus;
use App\Models\Project;
use App\Models\StudentEducation;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Matching\ScopeProfile;
use App\Services\Matching\SkillInference;
use App\Support\StudentGroup;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Matching read by a language model instead of by keyword overlap.
 *
 * The computed scorer works on words: it stems the brief, stems the skills,
 * and counts what lands in both. That is fast and explainable and it cannot
 * tell that "a system to track what we have in the stockroom" is the same
 * request as "inventory management" — the words never meet. Reading the two
 * descriptions and judging the fit is the thing a model is actually good at,
 * and it is the whole reason this driver exists.
 *
 * EVERY FAILURE FALLS BACK. No key, a timeout, a 429, a refusal, a reply that
 * is not the shape we asked for, a student the model forgot — each one ends at
 * the computed scorer rather than at an error page or an empty screen. Nobody
 * on this platform is ever blocked because Google is slow. Matching is on the
 * critical path of the entire product, which makes that non-negotiable, and it
 * is the same posture as AnnounceMessage.
 *
 * @see .ai/rules/services-matching.md for the computed scorer this falls back to
 */
class GeminiRecommendationService implements RecommendationService, ScoresFreeText, ScoresProjectsForText
{
    /** Set while the model is known to be unwell; see isCoolingDown(). */
    protected const COOLDOWN_KEY = 'gemini.cooldown';

    /**
     * Prefix for "this model is out of quota", one key per model.
     *
     * The free tier gives each model a small daily allowance — 20 requests for
     * gemini-3.6-flash, shared by every site on the key. Once it is spent
     * Google answers 429 until the quota resets at midnight Pacific time, and
     * asking anyway cost a failed round trip on every ranking before the
     * fallback model was tried. The model now rests until the reset.
     */
    protected const EXHAUSTED_KEY = 'gemini.exhausted.';

    /**
     * Prefix for "this model is busy just now", one key per model.
     *
     * Overload is per model: on 2026-09-22 the main model answered in 1-2
     * seconds while both lite models were refusing with 503 or holding the
     * connection open until the timeout. Resting the one that misbehaved
     * keeps the next question away from it, instead of spending the budget
     * on it again and falling back with nothing asked.
     */
    protected const BUSY_KEY = 'gemini.busy.';

    /**
     * How the model should read a brief's category.
     *
     * A client filing a posting under "IoT / embedded & smart systems" or
     * "AR / VR & 3D interactive systems" has said what kind of system it is,
     * often more plainly than the description does. Each brief carries the
     * skills its category usually takes (categorySkills()), and this tells the
     * model to weigh them — so an Arduino and ESP32 student is not scored like
     * a web-only one on a sensor network, and the reverse on a web brief.
     */
    protected const CATEGORY_INSTRUCTION = 'The category says what kind of system the brief is — web, mobile or desktop, management or inventory, e-commerce or booking, IoT and embedded hardware, AR/VR and 3D, AI and machine learning, data and analytics, games, cybersecurity and networks, or automation and integrations — and "category usually needs" lists the skills that kind of system is normally built with. Weigh those alongside the description: a student holding them (Arduino or ESP32 for IoT, Unity or ARCore for AR/VR, Python with TensorFlow or OpenCV for AI) is a far stronger fit than one with only unrelated web skills, and a web-only brief favours web skills over hardware or game engines.';

    public function __construct(
        protected ComputedRecommendationService $fallback,
        protected SkillInference $inference,
    ) {}

    /**
     * Score every student against a posting, keyed by student user id.
     *
     * @return Collection<int, array{score: float, compatibility: int, reason: array<string, mixed>}>
     */
    public function scoresFor(Project $project): Collection
    {
        $scope = ScopeProfile::fromProject($project, $this->inference);

        if (! $scope->isMeaningful()) {
            return collect();
        }

        /* One candidate per Tier I team, judged on its Group Skills (spec 2026-12-06). */
        $candidates = StudentGroup::asCandidates(
            StudentProfile::query()
                ->with(['skills', 'course', 'educations.course', 'languages'])
                ->get(),
        )->take($this->maxCandidates())->values();

        $brief = $this->briefFor($project);

        return $this->rank(
            brief: $brief,
            candidates: $candidates,
            /*
             * Keyed on the brief and the candidates exactly as the model reads
             * them: a student who removes every skill must not keep the score
             * the model gave the profile they used to have, and a posting whose
             * required skills changed must not keep its old ranking.
             */
            cacheKey: 'gemini.project.'.$project->id.'.'.md5($brief).'.'.$this->candidatesFingerprint($candidates),
            fallback: fn (): Collection => $this->fallback->scoresFor($project),
        );
    }

    /**
     * Score every open posting against a student, keyed by project id.
     *
     * The mirror of scoresFor(): one reader, many briefs. This is what puts a
     * real judgement behind the board's "Recommended" order and behind the
     * match panel at the top of it — both of which were already drawn, and
     * both of which were being fed by keyword overlap until now.
     *
     * @return Collection<int, array{score: float, compatibility: int, reason: array<string, mixed>}>
     */
    public function scoresForStudent(User $student): Collection
    {
        $profile = $student->studentProfile;

        if ($profile === null) {
            return collect();
        }

        $profile->loadMissing(['skills', 'course', 'educations.course', 'languages']);

        /*
         * A Tier I student is ranked as their team: Group Name, Group
         * Description and Group Skills (spec 2026-12-06). A copy, so the page
         * keeps drawing the student's own skills.
         */
        $group = StudentGroup::for($student);

        if ($group !== null) {
            $profile = (clone $profile)->representGroup($group);
        }

        $briefs = $this->openBriefs();
        $reader = ($group !== null ? "STUDENT TEAM:\n" : "STUDENT:\n").$this->encode($this->describe($profile));

        return $this->rankBriefs(
            reader: $reader,
            briefs: $briefs,
            /*
             * Keyed on the profile exactly as the model reads it, so editing
             * your skills re-asks rather than serving an hour-old judgement of
             * the person you used to be. Not the profile's timestamp: saving
             * only the skills syncs a pivot and leaves updated_at alone. And
             * on the briefs the model was shown, so a posting published since
             * is ranked by the same judge as the rest rather than slotted in
             * with a keyword score on another scale.
             */
            cacheKey: 'gemini.student.'.$student->id.'.'.md5($reader).'.'.$this->fingerprint($briefs),
            fallback: fn (): Collection => $this->fallback->scoresForStudent($student),
        );
    }

    /**
     * Score open postings against the capstone a student describes.
     *
     * The advanced search: a student types what they are building this term
     * and gets the briefs that map onto it. There is no profile involved and
     * no skill list — only two sentences — which is precisely the case the
     * keyword scorer cannot answer.
     *
     * @return Collection<int, array{score: float, compatibility: int, reason: array<string, mixed>}>
     */
    public function projectScoresForText(string $title, string $description, User $student): Collection
    {
        $capstone = trim($title."\n".$description);

        if ($capstone === '') {
            return collect();
        }

        $briefs = $this->openBriefs();

        $reader = "The student is building this capstone project this term:\n"
            .$this->encode(array_filter([
                'capstone_title' => trim($title) ?: null,
                'capstone_description' => trim($description) ?: null,
            ]));

        /*
         * A Tier I student builds it as a team, so the model is shown the
         * whole team's stack: Group Name, Group Description and Group Skills
         * (spec 2026-12-06).
         */
        $group = StudentGroup::for($student);

        if ($group !== null) {
            $reader .= "\n\nTHEY BUILD AS A STUDENT TEAM:\n".$this->encode(array_filter([
                'candidate_type' => 'student_team',
                'group_name' => $group->nameForModel(),
                'group_description' => $group->description(),
                'members' => $group->members->count(),
            ]) + ['group_skills' => $group->skills()->pluck('name')->all()]);
        }

        return $this->rankBriefs(
            reader: $reader,
            briefs: $briefs,
            /* Keyed on everything the model reads, the team included. */
            cacheKey: 'gemini.capstone.'.md5($reader).'.'.$this->fingerprint($briefs),
            /*
             * Without the model, the keyword scorer still reads the capstone —
             * the skills and domain words it implies, set against each
             * posting's. Falling back to the saved profile instead ignored
             * what the student typed, so on a busy afternoon "Match my
             * capstone" looked like it did nothing at all. The scorer only
             * falls back to the profile itself when the words imply nothing.
             */
            fallback: fn (): Collection => $this->fallback->projectScoresForText($title, $description, $student),
        );
    }

    /**
     * Score students against free text, e.g. "POS to my website system".
     *
     * The case the model helps most with: there is no posting, no skill list
     * and no category — only a sentence a client typed.
     *
     * @param  Collection<int, StudentProfile>  $students
     * @return Collection<int, array{score: float, compatibility: int, reason: array<string, mixed>}>
     */
    public function scoresForSearch(string $query, Collection $students): Collection
    {
        if (trim($query) === '' || $students->isEmpty()) {
            return collect();
        }

        $candidates = $students->take($this->maxCandidates());

        return $this->rank(
            brief: 'A client is looking for someone to build: '.$query,
            candidates: $candidates,
            cacheKey: 'gemini.search.'.md5($query.'|'.$this->candidatesFingerprint($candidates)),
            fallback: fn (): Collection => $this->fallback->scoresForSearch($query, $students),
        );
    }

    /**
     * Scoring is always available, because the fallback always is.
     *
     * The recruit screen hides its match panel on false, and there is no state
     * of this driver in which the platform has nothing to show.
     */
    public function isEnabled(): bool
    {
        return true;
    }

    /**
     * Determine if the model itself is reachable, as opposed to the fallback.
     */
    public function isConfigured(): bool
    {
        return filled(config('gemini.api_key'));
    }

    /**
     * Whether a recent failure means we should not ask again yet.
     *
     * The fallback made every fault survivable, but not cheap: a failure was
     * forgotten the moment it was handled, so the next reader paid the whole
     * timeout to discover the same outage. With the API answering 503 that put
     * twenty seconds in front of the board on EVERY load, for every student,
     * for as long as the outage lasted — a page that is otherwise served in
     * about two hundred milliseconds.
     *
     * One reader now pays for the discovery and everybody else is served by
     * the computed scorer until the cooldown lapses.
     */
    protected function isCoolingDown(): bool
    {
        return Cache::has(self::COOLDOWN_KEY);
    }

    /**
     * Stop asking for a while. Any fault counts — a refusal is as good a
     * reason to leave it alone as a timeout is.
     */
    protected function beginCooldown(): void
    {
        $minutes = (int) config('gemini.cooldown_minutes');

        if ($minutes <= 0) {
            return;
        }

        /*
         * Only when there is nobody left to ask. A question can fail because
         * the models it reached were busy — and those are resting now
         * (restWhileBusy) — while another model is answering in two seconds.
         * Stopping everything for five minutes over that is what made matching
         * look like it worked on one page load and not the next.
         */
        if ($this->models() !== []) {
            return;
        }

        Cache::put(self::COOLDOWN_KEY, true, now()->addMinutes($minutes));
    }

    /**
     * Leave one busy model alone for a while.
     *
     * Not a quota rest: the model is overloaded, not spent, so this is short
     * and measured in seconds. Tied to the cooldown switch, because a
     * cooldown of zero means "ask every time" and that has to mean every
     * model too.
     */
    protected function restWhileBusy(string $model): void
    {
        $seconds = (int) config('gemini.busy_rest_seconds');

        if ($seconds <= 0 || (int) config('gemini.cooldown_minutes') <= 0) {
            return;
        }

        Cache::put(self::BUSY_KEY.$model, true, now()->addSeconds($seconds));
    }

    /**
     * Render a payload fragment as readable JSON for the prompt.
     *
     * Pretty-printed and with slashes left alone: the model reads this, and
     * escaped slashes in a URL or a course code are noise it has to undo.
     *
     * @param  array<mixed>  $value
     */
    protected function encode(array $value): string
    {
        return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Temperature and the response schema, shared by both prompt shapes.
     *
     * responseSchema is what makes this usable at all. Without it the reply is
     * prose that happens to contain numbers, and parsing prose from a model is
     * how you get a feature that works until the day it does not.
     *
     * @return array<string, mixed>
     */
    protected function generationConfig(): array
    {
        return [
            /*
             * A ranking should not wander between page loads: the same
             * profile against the same briefs gets the same order. Zero, not
             * 0.2 — the small amount of variety showed up as a student's top
             * match changing when nothing about them had.
             */
            'temperature' => 0,
            /*
             * Gemini 3 reasons by default and it costs seconds, not
             * milliseconds — enough to blow the request timeout on its own.
             * See config/gemini.php for the measurements.
             */
            'thinkingConfig' => ['thinkingLevel' => config('gemini.thinking_level')],
            'responseMimeType' => 'application/json',
            'responseSchema' => [
                'type' => 'OBJECT',
                'properties' => [
                    'matches' => [
                        'type' => 'ARRAY',
                        'items' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'id' => ['type' => 'INTEGER'],
                                'compatibility' => ['type' => 'INTEGER'],
                                'insight' => ['type' => 'STRING'],
                                'recommendation' => ['type' => 'STRING'],
                                /*
                                     * The per-factor bars the board and the
                                     * recruit screen already draw. Without
                                     * these the match panel renders its ring
                                     * over an empty space.
                                     */
                                'factors' => [
                                    'type' => 'ARRAY',
                                    'items' => [
                                        'type' => 'OBJECT',
                                        'properties' => [
                                            'label' => ['type' => 'STRING'],
                                            'value' => ['type' => 'INTEGER'],
                                        ],
                                        'required' => ['label', 'value'],
                                    ],
                                ],
                                'matched_skills' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                                'missing_skills' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                            ],
                            'required' => ['id', 'compatibility', 'insight'],
                        ],
                    ],
                ],
                'required' => ['matches'],
            ],
        ];
    }

    /**
     * The open postings a student could be matched against.
     *
     * @return Collection<int, Project>
     */
    protected function openBriefs(): Collection
    {
        return Project::query()
            ->where('status', ProjectStatus::Open)
            ->with('skills')
            ->limit($this->maxCandidates())
            ->get();
    }

    /**
     * Rank briefs for one reader — a student profile, or a typed capstone.
     *
     * The same shape as rank(), turned round: there the model reads one brief
     * against many people, here one person against many briefs. Kept separate
     * rather than generalised into one method with a flag, because the prompt,
     * the ids and the fallback all differ and a shared version would be three
     * conditionals wearing a trench coat.
     *
     * @param  Collection<int, Project>  $briefs
     * @param  callable(): Collection<int, array<string, mixed>>  $fallback
     * @return Collection<int, array{score: float, compatibility: int, reason: array<string, mixed>}>
     */
    protected function rankBriefs(string $reader, Collection $briefs, string $cacheKey, callable $fallback): Collection
    {
        if (! $this->isConfigured() || $briefs->isEmpty() || $this->isCoolingDown()) {
            return $fallback();
        }

        $ids = $briefs->pluck('id')->all();

        $judgements = Cache::remember(
            $cacheKey,
            now()->addMinutes((int) config('gemini.cache_minutes')),
            fn (): ?array => $this->ask($this->briefPayload($reader, $briefs), $ids),
        );

        if ($judgements === null) {
            Cache::forget($cacheKey);
            $this->beginCooldown();

            return $fallback();
        }

        $computed = $fallback();

        /*
         * A brief the model skipped keeps its computed score, never vanishes;
         * so does every brief past max_candidates, which the model never saw.
         */
        return $briefs->mapWithKeys(fn (Project $project): array => [
            $project->id => $judgements[$project->id]
                ?? $computed[$project->id]
                ?? $this->empty(),
        ])->union($computed);
    }

    /**
     * Build the request body for ranking briefs against one reader.
     *
     * @param  Collection<int, Project>  $briefs
     * @return array<string, mixed>
     */
    protected function briefPayload(string $reader, Collection $briefs): array
    {
        return [
            'systemInstruction' => [
                'parts' => [[
                    'text' => implode(' ', [
                        'You match client project briefs to a student developer for a university platform.',
                        'For each brief, judge how well it fits what this student can build and wants to build, and return a compatibility score from 0 to 100.',
                        'Judge skills only from the student\'s skills list: a skill missing from that list, or unrelated to the brief, adds nothing, and a student whose list is empty has no skill match.',
                        'The reader may be a student team (candidate_type "student_team": a Tier I group named by group_name, whose skills are its members\' combined) rather than one student: judge the team\'s combined skills and address the insight and recommendation to the team.',
                        'Be strict: 90+ means an excellent fit they should apply to today, 50 means a stretch worth considering, under 30 means the wrong brief for them.',
                        'Recognise that a plain-English description and a technical term can mean the same work.',
                        self::CATEGORY_INSTRUCTION,
                        'The insight must be one sentence addressed to the student, specific to this brief, and must never invent experience they have not claimed.',
                        'Give two to four factors: the named dimensions you judged on, each scored 0 to 100.',
                        'The recommendation is one sentence telling the student how to pitch themselves for this brief.',
                        'Return every brief id you were given, exactly once.',
                    ]),
                ]],
            ],
            'contents' => [[
                'role' => 'user',
                'parts' => [[
                    'text' => $reader."\n\nOPEN BRIEFS:\n".$this->encode(
                        $briefs->map(fn (Project $project): array => array_filter([
                            'id' => $project->id,
                            'title' => $project->title,
                            'category' => $project->category,
                            'category_usually_needs' => $this->categorySkills($project),
                            'industry' => $project->industry,
                            'description' => $project->description,
                            'objectives' => $project->objectives,
                            'skills' => $project->skills->pluck('name')->all(),
                        ]))->values()->all(),
                    ),
                ]],
            ]],
            'generationConfig' => $this->generationConfig(),
        ];
    }

    /**
     * Ask the model to rank the candidates, or hand back to the computed scorer.
     *
     * @param  Collection<int, StudentProfile>  $candidates
     * @param  callable(): Collection<int, array<string, mixed>>  $fallback
     * @return Collection<int, array{score: float, compatibility: int, reason: array<string, mixed>}>
     */
    protected function rank(string $brief, Collection $candidates, string $cacheKey, callable $fallback): Collection
    {
        if (! $this->isConfigured() || $candidates->isEmpty() || $this->isCoolingDown()) {
            return $fallback();
        }

        $judgements = Cache::remember(
            $cacheKey,
            now()->addMinutes((int) config('gemini.cache_minutes')),
            fn (): ?array => $this->ask(
                $this->payload($brief, $candidates),
                $candidates->pluck('user_id')->all(),
            ),
        );

        if ($judgements === null) {
            /* Never cache a failure as an answer. */
            Cache::forget($cacheKey);
            $this->beginCooldown();

            return $fallback();
        }

        $computed = $fallback();

        /*
         * The computed score is kept for anybody the model did not return.
         * A model that skips a candidate must not silently delete them from
         * the results — that reads as "this student does not exist" rather
         * than "the model had nothing to say".
         *
         * The same goes for everybody past max_candidates, whom the model never
         * saw: the shortlist bounds the prompt, not who can be found.
         */
        return $candidates
            ->mapWithKeys(function (StudentProfile $profile) use ($judgements, $computed): array {
                $judgement = $judgements[$profile->user_id] ?? null;

                return [
                    $profile->user_id => $judgement === null
                        ? ($computed[$profile->user_id] ?? $this->empty())
                        : $judgement,
                ];
            })
            ->union($computed);
    }

    /**
     * Put the question to the model and read the answer back.
     *
     * A model that answers "busy" hands the question to the next one in
     * gemini.fallback_models, inside the same time budget. Returns null on
     * every other fault, and when every model is busy, which is the caller's
     * signal to fall back.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<int>  $knownIds
     * @return array<int, array{score: float, compatibility: int, reason: array<string, mixed>}>|null
     */
    protected function ask(array $payload, array $knownIds): ?array
    {
        /* However many models it takes, nobody waits longer than the timeout. */
        $deadline = microtime(true) + (int) config('gemini.timeout');
        $models = $this->models();
        $tried = [];
        $stalled = null;
        $busyStatus = 0;

        /* Every model resting — busy or out of quota: fall back at once, asking nobody. */
        if ($models === []) {
            return $this->logFailure('exhausted', 'every model is resting: busy, or out of quota until it resets', '');
        }

        foreach ($models as $model) {
            $secondsLeft = $deadline - microtime(true);

            if ($secondsLeft < 1) {
                return $this->logFailure('unreachable', 'no time left after a busy model', implode(', ', $tried));
            }

            $tried[] = $model;

            try {
                $response = Http::asJson()
                    /*
                     * One slice of the budget per model, never all of it. When
                     * Google is overloaded it holds a request for 17-21 seconds
                     * before answering 503, so a single model given the whole
                     * budget spent it on a refusal and the backups, which
                     * answer in 2-4 seconds, were never asked.
                     */
                    ->timeout(min($secondsLeft, $this->attemptTimeout()))
                    /*
                     * The key travels in a header, never in the query string.
                     * A URL is logged by proxies, kept in history and repeated
                     * in error reports; a header is not.
                     */
                    ->withHeaders(['x-goog-api-key' => (string) config('gemini.api_key')])
                    ->post($this->endpoint($model), $payload);
            } catch (ConnectionException $exception) {
                /* A model that has not answered inside its slice is as good as busy. */
                $stalled = $exception->getMessage();
                $this->restWhileBusy($model);

                continue;
            } catch (Throwable $exception) {
                return $this->logFailure('threw', $exception->getMessage(), implode(', ', $tried));
            }

            if ($response->successful()) {
                if (count($tried) > 1) {
                    Log::info('Gemini matching was answered by a fallback model.', ['tried' => $tried]);
                }

                return $this->parse($response->json(), $knownIds, $model);
            }

            if (! $this->isBusy($response->status())) {
                return $this->logFailure('rejected', 'HTTP '.$response->status(), implode(', ', $tried));
            }

            if ($response->status() === 429) {
                $this->restUntilQuotaResets($model, $response->body());
            } else {
                $this->restWhileBusy($model);
            }

            $stalled = null;
            $busyStatus = $response->status();
        }

        if ($stalled !== null) {
            return $this->logFailure('unreachable', $stalled, implode(', ', $tried));
        }

        return $this->logFailure('rejected', 'HTTP '.$busyStatus.' from every model', implode(', ', $tried));
    }

    /**
     * Seconds one model may take before the next one is asked.
     */
    protected function attemptTimeout(): float
    {
        return max(1, (int) config('gemini.attempt_timeout'));
    }

    /**
     * Whether a status means "ask again elsewhere" rather than "no".
     *
     * Google answers load with 429 and 503, and its guidance is to retry 500s.
     * Anything else — a bad request, a bad key, a retired model — would get
     * the same answer from the next model too.
     */
    protected function isBusy(int $status): bool
    {
        return in_array($status, [429, 500, 502, 503, 504], true);
    }

    /**
     * The configured model first, then the ones to ask while it is busy.
     *
     * @return list<string>
     */
    protected function models(): array
    {
        return array_values(array_filter(
            array_unique(array_filter([
                (string) config('gemini.model'),
                ...(array) config('gemini.fallback_models'),
            ])),
            fn (string $model): bool => ! Cache::has(self::EXHAUSTED_KEY.$model)
                && ! Cache::has(self::BUSY_KEY.$model),
        ));
    }

    /**
     * Leave a model alone until its quota comes back.
     *
     * A daily quota (GenerateRequestsPerDay...) resets at midnight Pacific
     * time, so the model rests until then. Any other 429 is a per-minute
     * limit, and rests for as long as Google's retryDelay says — a minute
     * when it says nothing.
     */
    protected function restUntilQuotaResets(string $model, string $body): void
    {
        if (str_contains($body, 'PerDay')) {
            Cache::put(self::EXHAUSTED_KEY.$model, true, now('America/Los_Angeles')->addDay()->startOfDay());

            return;
        }

        $seconds = preg_match('/"retryDelay":\s*"(\d+)(?:\.\d+)?s"/', $body, $match) === 1 ? (int) $match[1] : 60;

        Cache::put(self::EXHAUSTED_KEY.$model, true, now()->addSeconds(max(1, $seconds)));
    }

    /**
     * A short digest of which briefs were put to the model, and as of when.
     *
     * @param  Collection<int, Project>  $briefs
     */
    protected function fingerprint(Collection $briefs): string
    {
        return md5($briefs
            ->map(fn (Project $project): string => $project->id.':'.$project->updated_at?->timestamp.':'.$project->skills->pluck('id')->sort()->join('-'))
            ->sort()
            ->join(','));
    }

    /**
     * A short digest of the candidates exactly as the model reads them.
     *
     * Any change a student saves — a skill added, removed or swapped, a new
     * headline — changes the digest, so a cached judgement can never outlive
     * the profile it was made about.
     *
     * @param  Collection<int, StudentProfile>  $candidates
     */
    protected function candidatesFingerprint(Collection $candidates): string
    {
        return md5($this->encode(
            $candidates->map(fn (StudentProfile $profile): array => $this->describe($profile))->values()->all(),
        ));
    }

    /**
     * Build the request body.
     *
     * responseSchema is what makes this usable. Without it the reply is prose
     * that happens to contain numbers, and parsing prose from a model is how
     * you get a feature that works until the day it does not.
     *
     * @param  Collection<int, StudentProfile>  $candidates
     * @return array<string, mixed>
     */
    protected function payload(string $brief, Collection $candidates): array
    {
        return [
            'systemInstruction' => [
                'parts' => [[
                    'text' => implode(' ', [
                        'You match student developers to client project briefs for a university platform.',
                        'For each candidate, judge how well their skills and experience fit the brief and return a compatibility score from 0 to 100.',
                        'Judge skills only from the candidate\'s skills list: a skill missing from that list, or unrelated to the brief, adds nothing, and a candidate whose list is empty has no skill match.',
                        'A candidate is either a student team (candidate_type "student_team": a Tier I group named by group_name, judged on its members\' combined skills and its group description) or an independent student developer (candidate_type "independent_developer": a Tier II individual judged on their own skills and description). Rank both kinds together on the same scale.',
                        'Be strict: 90+ means they could start tomorrow, 50 means a plausible stretch, under 30 means the wrong person.',
                        'Recognise that a plain-English description and a technical term can mean the same work.',
                        self::CATEGORY_INSTRUCTION,
                        'The insight must be one sentence, specific to this candidate and this brief, and must never invent experience the profile does not claim.',
                        /*
                         * The reader sees this sentence. They do not see the
                         * ids — those exist only so the reply can be matched
                         * back to a row — so "Candidate 23 has experience in"
                         * reads as a leak of something meaningless. Names are
                         * deliberately withheld, which leaves the model with
                         * nothing to call anybody: tell it not to try. A
                         * team's group name is not a person's, so it may be
                         * used (spec 2026-12-06).
                         */
                        'Never number a candidate or refer to an id, and never name an independent developer. Do not write "Candidate 12". A student team may be called by its group_name. Write about a team as a group ("The team has shipped two stock systems in Laravel.") and about an independent developer as one person ("Has shipped two stock systems in Laravel.").',
                        'Give two to four factors: the named dimensions you actually judged on, each scored 0 to 100.',
                        'A factor label names a capability the brief calls for, such as "Laravel and MySQL" or "Multi-tenant data" — never a generic word like "Skills".',
                        'The recommendation is one sentence of advice to the reader on how to act on this match.',
                        'Return every candidate id you were given, exactly once.',
                    ]),
                ]],
            ],
            'contents' => [[
                'role' => 'user',
                'parts' => [[
                    'text' => "BRIEF:\n".$brief."\n\nCANDIDATES:\n".json_encode(
                        $candidates->map(fn (StudentProfile $p) => $this->describe($p))->values(),
                        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
                    ),
                ]],
            ]],
            'generationConfig' => $this->generationConfig(),
        ];
    }

    /**
     * Describe a posting for the model.
     *
     * Labelled rather than concatenated. ScopeProfile joins the same fields
     * into one blob because a keyword scorer only counts words, but a reader
     * does better when it knows which sentence is the industry and which is
     * the actual work — and the whole reason for this driver is that it reads.
     */
    protected function briefFor(Project $project): string
    {
        return collect([
            'Title' => $project->title,
            'Category' => $project->category,
            /* What that kind of system is usually built with; see categorySkills(). */
            'Category usually needs' => implode(', ', $this->categorySkills($project)),
            'Industry' => $project->industry,
            'Description' => $project->description,
            'Objectives' => $project->objectives,
            /* The skills the client asked for — what each candidate's skills are judged against. */
            'Required skills' => $project->skills->pluck('name')->join(', '),
        ])
            ->filter()
            ->map(fn (string $value, string $label): string => $label.': '.$value)
            ->join("\n");
    }

    /**
     * The skills a posting's category usually takes, by name.
     *
     * Read through the same vocabulary as the computed scorer's "Building
     * this takes" chips (SkillInference), so the model and the fallback agree
     * on what an IoT or AR/VR posting needs. Empty for a category whose name
     * implies nothing, e.g. "Web application".
     *
     * @return list<string>
     */
    protected function categorySkills(Project $project): array
    {
        return $this->inference->namesFor($this->inference->fromText((string) $project->category));
    }

    /**
     * Describe one candidate for the model.
     *
     * NO NAME, NO EMAIL, NO PHOTO, NO BARANGAY. The model is asked to judge
     * whether somebody can build a thing, and none of those help it do that —
     * they only widen what leaves the platform. What goes out is an internal
     * id and the professional facts the student published themselves, and the
     * id is meaningless to anybody outside this database.
     *
     * @return array<string, mixed>
     */
    protected function describe(StudentProfile $profile): array
    {
        /*
         * A Tier I team or a Tier II individual (spec 2026-12-06). A team is
         * read through its representative's profile, carrying the Group Name,
         * Group Description and — on the skills relation — its Group Skills
         * (StudentGroup::asCandidates). Every one of these is in the cache
         * key's digest, so renaming the group or a member editing their skills
         * re-asks rather than serving an old judgement.
         */
        $group = $profile->candidateGroup();

        return array_filter([
            'id' => $profile->user_id,
            'candidate_type' => $group !== null ? 'student_team' : 'independent_developer',
            /* Never a person's name: withheld while it is still "Ana Lim's Team". */
            'group_name' => $group?->nameForModel(),
            'members' => $group?->members->count(),
            'headline' => $group === null ? $profile->headline : null,
            'about' => $group !== null ? $group->description() : $profile->biography,
            'course' => $profile->course?->name,
            'year_level' => $profile->year_level,
            /*
             * Degree and area of study, but never the school's name. "BSIT,
             * 4th year, majoring in systems development" is the part that
             * bears on whether somebody can build a thing; the campus is not,
             * and in a cohort of forty at one school it narrows the field to a
             * person. See the privacy note on this method.
             */
            'studied' => $profile->relationLoaded('educations')
                ? $profile->educations
                    ->map(fn (StudentEducation $education): ?string => $education->displayQualification())
                    ->filter()
                    ->take(3)
                    ->values()
                    ->all()
                : [],
            /*
             * Spoken languages, asked for by the brief spec: a client writing
             * in Filipino is better served by somebody who reads it.
             */
            'languages' => $profile->relationLoaded('languages')
                ? $profile->languages
                    ->map(fn ($language): string => $language->name.' ('.$language->proficiency->value.')')
                    ->all()
                : [],
            'completed_projects' => $profile->completed_projects_count,
        ]) + [
            /*
             * Always sent, even empty: a student who removed every skill must
             * read as "lists no skills", not as a field the model never saw.
             */
            'skills' => $profile->skills->pluck('name')->all(),
        ];
    }

    /**
     * Turn the model's reply into the shape every screen already reads.
     *
     * @param  array<string, mixed>|null  $body
     * @param  Collection<int, StudentProfile>  $candidates
     * @return array<int, array{score: float, compatibility: int, reason: array<string, mixed>}>|null
     */
    protected function parse(?array $body, array $knownIds, string $model): ?array
    {
        $text = data_get($body, 'candidates.0.content.parts.0.text');

        if (! is_string($text)) {
            return $this->logFailure('empty', 'no text part in the reply', $model);
        }

        $decoded = json_decode($text, true);
        $matches = data_get($decoded, 'matches');

        if (! is_array($matches)) {
            return $this->logFailure('unparseable', 'reply was not the requested shape', $model);
        }

        $scores = [];

        foreach ($matches as $match) {
            $id = data_get($match, 'id');

            /* An id we never sent is a hallucination, not a match. */
            if (! is_int($id) || ! in_array($id, $knownIds, true)) {
                continue;
            }

            $compatibility = (int) data_get($match, 'compatibility', 0);
            $compatibility = max(0, min(100, $compatibility));

            $scores[$id] = [
                /* Cast: 100/100 is an int in PHP, and the shape promises a float. */
                'score' => (float) ($compatibility / 100),
                'compatibility' => $compatibility,
                'reason' => [
                    'insight' => (string) data_get($match, 'insight', ''),
                    'recommendation' => $this->text($match, 'recommendation'),
                    'factors' => $this->factors($match),
                    'matchedSkills' => array_values(array_filter(
                        (array) data_get($match, 'matched_skills', []),
                        'is_string',
                    )),
                    'missingSkills' => array_values(array_filter(
                        (array) data_get($match, 'missing_skills', []),
                        'is_string',
                    )),
                    'source' => 'gemini',
                ],
            ];
        }

        return $scores === [] ? $this->logFailure('unusable', 'no recognisable candidate in the reply', $model) : $scores;
    }

    /**
     * The per-factor bars, kept only where both halves are usable.
     *
     * ProjectBoardController::highlight() already skips anything that is not
     * a {label, value} pair rather than guessing, so a malformed factor is
     * survivable — but filtering here means the stored reason is clean rather
     * than merely tolerated downstream.
     *
     * @return list<array{label: string, value: int}>
     */
    protected function factors(mixed $match): array
    {
        return collect((array) data_get($match, 'factors', []))
            ->filter(fn ($factor): bool => is_array($factor)
                && is_string($factor['label'] ?? null)
                && ($factor['label'] ?? '') !== ''
                && is_numeric($factor['value'] ?? null))
            ->map(fn (array $factor): array => [
                'label' => (string) $factor['label'],
                'value' => max(0, min(100, (int) $factor['value'])),
            ])
            ->values()
            ->all();
    }

    /**
     * One optional string off the model's reply, or null.
     */
    protected function text(mixed $match, string $key): ?string
    {
        $value = data_get($match, $key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * What a student with nothing said about them scores.
     *
     * @return array{score: float, compatibility: int, reason: array<string, mixed>}
     */
    protected function empty(): array
    {
        return ['score' => 0.0, 'compatibility' => 0, 'reason' => []];
    }

    /**
     * The generateContent endpoint for one model.
     */
    protected function endpoint(string $model): string
    {
        return rtrim((string) config('gemini.base_url'), '/')
            .'/models/'.$model.':generateContent';
    }

    /**
     * How many candidates one request may carry.
     */
    protected function maxCandidates(): int
    {
        return max(1, (int) config('gemini.max_candidates'));
    }

    /**
     * Record why the model was not used, and hand back null.
     *
     * Warning rather than error: nobody's request failed. The page rendered
     * with computed scores and the person browsing has no idea anything
     * happened, which is the design.
     */
    protected function logFailure(string $kind, string $reason, string $model): null
    {
        Log::warning('Gemini matching fell back to the computed scorer.', [
            'kind' => $kind,
            'reason' => $reason,
            'model' => $model,
        ]);

        return null;
    }
}
