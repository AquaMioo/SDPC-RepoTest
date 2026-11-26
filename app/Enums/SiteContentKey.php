<?php

namespace App\Enums;

/**
 * The blocks of copy an administrator maintains on the content screen.
 *
 * A fixed set rather than free-form keys: the screen edits exactly these, and
 * anything else would have nowhere to be displayed. The four legal documents
 * replaced Platform rules and System policies; their values are the
 * LegalDocument slugs, so the saved copy is what /legal/{document} shows.
 */
enum SiteContentKey: string
{
    case Announcements = 'announcements';
    case TermsOfService = 'terms-of-service';
    case PrivacyPolicy = 'privacy-policy';
    case TermsOfUse = 'terms-of-use';
    case UserAgreement = 'user-agreement';

    /**
     * Get every key value, e.g. for validation rules.
     *
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function label(): string
    {
        return $this->legalDocument()?->title() ?? __('Announcements');
    }

    /**
     * The legal document this block holds, or null for the Announcement.
     */
    public function legalDocument(): ?LegalDocument
    {
        return LegalDocument::tryFrom($this->value);
    }
}
