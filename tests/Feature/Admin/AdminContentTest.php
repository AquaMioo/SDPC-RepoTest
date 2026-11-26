<?php

namespace Tests\Feature\Admin;

use App\Enums\LegalDocument;
use App\Enums\SiteContentKey;
use App\Models\SiteContent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Content Management edits the Announcement and the four legal documents that
 * replaced Platform rules and System policies; the landing page reads the
 * same saved copy.
 */
class AdminContentTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_four_legal_documents_start_with_their_initial_content(): void
    {
        $admin = User::factory()->admin()->create();

        /* Content Management is its own tab (owner, 2026-10-07). */
        $this->actingAs($admin)->get(route('admin.content.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $page->component('admin/content')->where('content.announcements', null);

                foreach (LegalDocument::cases() as $document) {
                    $page->where('content.'.$document->value, $document->defaultText());
                    $this->assertNotSame('', trim($document->defaultText()));
                }

                $page->missing('content.rules')->missing('content.policies');
            });

        /* The migration stored each one as its first saved copy. */
        $this->assertSame(4, SiteContent::query()->whereIn('key', array_column(LegalDocument::cases(), 'value'))->count());
    }

    public function test_the_old_rules_and_policies_blocks_are_removed(): void
    {
        DB::table('site_contents')->insert([
            ['key' => 'rules', 'body' => 'Old rules.'],
            ['key' => 'policies', 'body' => 'Old policies.'],
        ]);

        (include database_path('migrations/2026_11_26_224146_replace_rules_and_policies_with_legal_documents_in_site_contents.php'))->up();

        $this->assertSame(0, DB::table('site_contents')->whereIn('key', ['rules', 'policies'])->count());
        $this->assertNull(SiteContentKey::tryFrom('rules'));
        $this->assertNull(SiteContentKey::tryFrom('policies'));
        /* Running it again does not duplicate the legal documents. */
        $this->assertSame(1, DB::table('site_contents')->where('key', 'terms-of-service')->count());
    }

    public function test_an_administrator_can_save_every_block(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->from(route('admin.content.index'))
            ->put(route('admin.content.update'), $this->payload(['announcements' => 'Escrow is live.']))
            ->assertRedirect(route('admin.content.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame([
            'announcements' => 'Escrow is live.',
            'terms-of-service' => 'Terms of Service, edited.',
            'privacy-policy' => 'Privacy Policy, edited.',
            'terms-of-use' => 'Terms of Use, edited.',
            'user-agreement' => 'User Agreement, edited.',
        ], SiteContent::allKeyed());

        $this->assertSame(5, SiteContent::count());
    }

    public function test_an_edit_reaches_the_landing_page_and_the_sign_up_dialog(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->from(route('admin.content.index'))
            ->put(route('admin.content.update'), $this->payload([
                'terms-of-service' => "These are the new terms.\n\n1. Using SDPC\nBe honest.\n\nA closing paragraph.",
            ]))
            ->assertSessionHasNoErrors();

        auth()->logout();

        $this->get(route('legal', 'terms-of-service'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('document.title', 'Terms of Service')
                ->where('document.intro', 'These are the new terms.')
                /* A typed number is dropped: the page numbers clauses itself. */
                ->where('document.sections.0', ['heading' => 'Using SDPC', 'body' => 'Be honest.'])
                ->where('document.sections.1', ['heading' => '', 'body' => 'A closing paragraph.'])
                ->has('document.sections', 2));

        $this->get(route('legal', 'privacy-policy'))
            ->assertInertia(fn (Assert $page) => $page->where('document.intro', 'Privacy Policy, edited.'));

        $this->get(route('register'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('agreementDocuments.0.slug', 'terms-of-service')
                ->where('agreementDocuments.0.intro', 'These are the new terms.'));
    }

    public function test_saving_records_who_made_the_change(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->from(route('admin.content.index'))
            ->put(route('admin.content.update'), $this->payload());

        $block = SiteContent::firstWhere('key', SiteContentKey::PrivacyPolicy->value);

        $this->assertSame($admin->id, $block->updated_by);
        $this->assertTrue($block->editor->is($admin));
    }

    public function test_saving_again_updates_rather_than_duplicates(): void
    {
        $admin = User::factory()->admin()->create();

        foreach (['First.', 'Second.'] as $body) {
            $this->actingAs($admin)
                ->from(route('admin.content.index'))
                ->put(route('admin.content.update'), $this->payload(['terms-of-use' => $body]));
        }

        // The key is unique, so a second save edits the same row.
        $this->assertSame(1, SiteContent::where('key', SiteContentKey::TermsOfUse->value)->count());
        $this->assertSame('Second.', SiteContent::allKeyed()['terms-of-use']);
    }

    public function test_a_legal_document_can_not_be_saved_empty(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->from(route('admin.content.index'))
            ->put(route('admin.content.update'), $this->payload(['user-agreement' => '  ']))
            ->assertSessionHasErrors(['user-agreement' => 'The User Agreement field is required.']);

        $this->assertSame(LegalDocument::UserAgreement->defaultText(), SiteContent::allKeyed()['user-agreement']);
    }

    public function test_a_block_that_is_too_long_is_rejected(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->from(route('admin.content.index'))
            ->put(route('admin.content.update'), $this->payload([
                'announcements' => str_repeat('a', 5001),
                'terms-of-service' => str_repeat('a', 20001),
            ]))
            ->assertSessionHasErrors(['announcements', 'terms-of-service']);

        $this->assertSame(LegalDocument::TermsOfService->defaultText(), SiteContent::allKeyed()['terms-of-service']);
    }

    public function test_non_admins_can_not_read_or_write_the_content(): void
    {
        foreach ([User::factory()->student(), User::factory()->client()] as $factory) {
            $user = $factory->create();

            $this->actingAs($user)->get(route('admin.content.index'))->assertForbidden();

            $this->actingAs($user)
                ->put(route('admin.content.update'), $this->payload())
                ->assertForbidden();
        }

        $this->assertSame(LegalDocument::TermsOfService->defaultText(), SiteContent::allKeyed()['terms-of-service']);
    }

    public function test_guests_can_not_read_or_write_the_content(): void
    {
        $this->get(route('admin.content.index'))->assertRedirect();
        $this->put(route('admin.content.update'), $this->payload())->assertRedirect();

        $this->assertSame(LegalDocument::TermsOfService->defaultText(), SiteContent::allKeyed()['terms-of-service']);
    }

    /**
     * Every legal document filled in, as the screen submits them.
     *
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'terms-of-service' => 'Terms of Service, edited.',
            'privacy-policy' => 'Privacy Policy, edited.',
            'terms-of-use' => 'Terms of Use, edited.',
            'user-agreement' => 'User Agreement, edited.',
            ...$overrides,
        ];
    }
}
