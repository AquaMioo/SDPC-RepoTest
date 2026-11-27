<?php

namespace Tests\Feature\Agreements;

use App\Actions\Agreements\DraftAgreement;
use App\Actions\Agreements\SupersedeAgreement;
use App\Enums\AgreementParty;
use App\Enums\AgreementStatus;
use App\Enums\AgreementTemplate;
use App\Enums\ApplicationStatus;
use App\Enums\ProjectStatus;
use App\Models\Agreement;
use App\Models\Application;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Revision 2 of the SDPC memorandum's wording (2026-11-28).
 *
 * Section IX gains Termination Due to Unresponsiveness and Change of
 * Contract Administrator / Team Representative, word for word, and reads
 * "Revisions and Modifications" once. New agreements and new versions are
 * written in it; an agreement somebody signed keeps the words it was signed
 * against (agreements.moa_revision 1). The contract screen, the printable
 * copy and the blank PDF all follow the agreement's revision.
 *
 * Routes are pinned with an explicit current_team; see .ai/rules/feature.md.
 */
class MemorandumRevisionTest extends TestCase
{
    use RefreshDatabase;

    private const UNRESPONSIVENESS = '**Termination Due to Unresponsiveness:** If CA2 (Client) fails to respond to project communications, milestone reviews, or scheduled meetings for fourteen (14) consecutive days, CA1 (Student Team) may issue a formal notice of inactivity through the SDPC platform. If CA2 fails to respond within five (5) days of said notice, this MOA shall be deemed terminated due to abandonment, releasing CA1 from further obligations under this agreement.';

    private const CONTRACT_ADMINISTRATOR = '**Change of Contract Administrator / Team Representative:** In the event that the designated Project Manager (Contract Administrator) of CA1 becomes inactive, withdraws from the academic course, or is unable to fulfill their duties, the remaining verified members of CA1 may nominate a replacement Project Manager from among themselves. Such transfer of authority shall take effect upon written digital confirmation by CA2 (Client), without invalidating the existing obligations and deliverables set forth in this MOA.';

    public function test_a_new_agreement_reads_the_two_new_terms_in_section_ix(): void
    {
        [$owner, $student, $agreement] = $this->agreement();

        $this->assertSame(2, $agreement->moa_revision);

        foreach (['agreements.contract' => 'agreements/contract', 'agreements.printable' => 'agreements/printable'] as $route => $component) {
            foreach ([$owner, $student] as $reader) {
                $this->actingAs($reader)
                    ->get($this->url($route, $reader, $agreement))
                    ->assertOk()
                    ->assertInertia(fn (AssertableInertia $page) => $page
                        ->component($component)
                        ->where('agreement.moa.sections', function ($sections): bool {
                            $ix = collect($sections)->firstWhere('numeral', 'IX');
                            $terms = collect($ix['blocks'][0]['items'])->pluck('text')->all();

                            $this->assertCount(5, $terms);
                            $this->assertStringStartsWith('**Revisions and Modifications:**', $terms[0]);
                            $this->assertStringStartsWith('**Termination:**', $terms[1]);
                            $this->assertStringStartsWith('**Duration (if applicable):**', $terms[2]);
                            $this->assertSame(self::UNRESPONSIVENESS, $terms[3]);
                            $this->assertSame(self::CONTRACT_ADMINISTRATOR, $terms[4]);
                            $this->assertSame(1, substr_count($this->wording($sections), 'Revisions and Modifications'));
                            /* Additions to IX carry on the numbering after the new terms. */
                            $this->assertSame('numbered', $ix['addition']['as']);

                            return true;
                        }));
            }
        }
    }

    /**
     * A signature stays with the words it was given for, so an agreement
     * signed in revision 1 never grows the new terms.
     */
    public function test_a_signed_agreement_keeps_the_wording_it_was_signed_against(): void
    {
        [$owner, , $agreement] = $this->agreement();
        $agreement->update(['moa_revision' => 1, 'status' => AgreementStatus::Active]);

        $this->actingAs($owner)
            ->get($this->url('agreements.printable', $owner, $agreement))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('agreement.moa.sections', function ($sections): bool {
                    $terms = collect(collect($sections)->firstWhere('numeral', 'IX')['blocks'][0]['items'])->pluck('text');

                    $this->assertCount(3, $terms);
                    $this->assertStringNotContainsString('Unresponsiveness', $this->wording($sections));
                    $this->assertStringNotContainsString('Change of Contract Administrator', $this->wording($sections));
                    $this->assertSame(1, substr_count($this->wording($sections), 'Revisions and Modifications'));

                    return true;
                }));
    }

    /**
     * Nobody has signed a new version yet, so a change request writes it in
     * the current wording.
     */
    public function test_a_change_request_writes_the_current_wording(): void
    {
        [$owner, , $agreement] = $this->agreement();
        $agreement->update(['moa_revision' => 1]);

        $successor = app(SupersedeAgreement::class)->handle($agreement->fresh(), $owner, 'Please move the deadline.');

        $this->assertSame(2, $successor->fresh()->moa_revision);
        $this->assertSame(1, $agreement->fresh()->moa_revision);
    }

    public function test_the_blank_form_follows_the_agreements_revision(): void
    {
        [$owner, $student, $agreement] = $this->agreement();

        foreach ([2 => 'sdpc-memorandum-of-agreement-r2.pdf', 1 => 'sdpc-memorandum-of-agreement.pdf'] as $revision => $form) {
            $agreement->update(['moa_revision' => $revision]);

            foreach ([$owner, $student] as $reader) {
                $response = $this->actingAs($reader)
                    ->get($this->url('agreements.memorandum', $reader, $agreement))
                    ->assertOk()
                    ->assertHeader('Content-Type', 'application/pdf')
                    ->assertDownload($agreement->reference.' Memorandum of Agreement.pdf');

                $this->assertSame(
                    file_get_contents(resource_path('documents/'.$form)),
                    file_get_contents($response->baseResponse->getFile()->getPathname()),
                );
            }
        }
    }

    /**
     * The school's template printed IX's Revisions paragraph twice; both
     * blank forms print it once, and only revision 2's carries the new terms.
     */
    public function test_each_blank_form_prints_revisions_once_and_revision_2_the_new_terms(): void
    {
        $current = $this->pdfText(resource_path('documents/sdpc-memorandum-of-agreement-r2.pdf'));
        $earlier = $this->pdfText(resource_path('documents/sdpc-memorandum-of-agreement.pdf'));

        foreach ([$current, $earlier] as $text) {
            $this->assertSame(1, substr_count($text, 'Revisions and Modifications'));
            $this->assertStringContainsString('Duration (if applicable):', $text);
            $this->assertStringContainsString('Describe the terms and conditions', $text);
        }

        $this->assertStringContainsString(str_replace('**', '', self::UNRESPONSIVENESS), $current);
        $this->assertStringContainsString(str_replace('**', '', self::CONTRACT_ADMINISTRATOR), $current);
        $this->assertStringNotContainsString('Unresponsiveness', $earlier);
        $this->assertStringNotContainsString('Change of Contract Administrator', $earlier);
    }

    /**
     * Existing agreements: SDPC drafts nobody has signed move to revision 2;
     * anything signed, and the earlier wordings, stay where they are.
     */
    public function test_the_migration_moves_only_unsigned_sdpc_agreements_to_revision_2(): void
    {
        [, , $draft] = $this->agreement();
        [, , $awaiting] = $this->agreement();
        [, $student, $halfSigned] = $this->agreement();
        [, , $active] = $this->agreement();
        [, , $earlierWording] = $this->agreement();

        $awaiting->update(['status' => AgreementStatus::AwaitingSignatures]);
        $halfSigned->update(['status' => AgreementStatus::AwaitingSignatures]);
        $halfSigned->signatures()->create([
            'user_id' => $student->id,
            'party' => AgreementParty::Student,
            'signed_name' => $student->name,
            'acknowledgements' => array_keys(config('agreements.acknowledgements')),
            'signed_at' => now(),
        ]);
        $active->update(['status' => AgreementStatus::Active]);
        $earlierWording->update(['template' => AgreementTemplate::Memorandum]);

        $migration = require database_path('migrations/2026_11_28_011912_add_moa_revision_to_agreements_table.php');
        $migration->down();
        $migration->up();

        $this->assertSame(2, $draft->fresh()->moa_revision);
        $this->assertSame(2, $awaiting->fresh()->moa_revision);
        $this->assertSame(1, $halfSigned->fresh()->moa_revision);
        $this->assertSame(1, $active->fresh()->moa_revision);
        $this->assertSame(1, $earlierWording->fresh()->moa_revision);
    }

    /**
     * Every word of the memorandum's printed sections, joined.
     *
     * @param  iterable<int, array<string, mixed>>  $sections
     */
    private function wording(iterable $sections): string
    {
        return collect($sections)
            ->flatMap(fn (array $section): array => $section['blocks'])
            ->flatMap(fn (array $block): array => $block['type'] === 'paragraph'
                ? [$block['text']]
                : collect($block['items'])->map(fn (array $item): string => $item['text'])->all())
            ->implode("\n");
    }

    /**
     * The text a PDF draws: every literal string shown by Tj and TJ in its
     * Flate-compressed content streams, joined in the order they are drawn.
     * Both forms draw text in simple WinAnsi fonts, so the strings are the
     * text itself.
     */
    private function pdfText(string $path): string
    {
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', (string) file_get_contents($path), $streams);

        $text = '';

        foreach ($streams[1] as $stream) {
            $content = @gzuncompress($stream);

            if ($content === false || ! str_contains($content, ' Tf') || ! str_contains($content, 'ET')) {
                continue;
            }

            preg_match_all('/\((?:\\\\.|[^\\\\)])*\)/s', $content, $strings);

            foreach ($strings[0] as $literal) {
                $text .= stripcslashes(substr($literal, 1, -1));
            }
        }

        return $text;
    }

    /**
     * A drafted agreement between a client and a student, on a posting the
     * client's account posted.
     *
     * @return array{0: User, 1: User, 2: Agreement}
     */
    private function agreement(): array
    {
        $owner = User::factory()->verifiedBusiness()->create();
        $student = User::factory()->student()->approved()->create();

        $project = Project::factory()->create([
            'team_id' => $owner->current_team_id,
            'created_by' => $owner->id,
            'title' => 'Inventory Portal',
            'status' => ProjectStatus::Open,
        ]);

        $application = Application::factory()->create([
            'project_id' => $project->id,
            'user_id' => $student->id,
            'status' => ApplicationStatus::Accepted,
        ]);

        $agreement = app(DraftAgreement::class)->handle($application);

        return [$owner->fresh(), $student->fresh(), $agreement->fresh()];
    }

    private function url(string $name, User $user, Agreement $agreement): string
    {
        return route($name, ['current_team' => $user->currentTeam, 'agreement' => $agreement]);
    }
}
