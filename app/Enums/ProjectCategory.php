<?php

namespace App\Enums;

/**
 * The kinds of system a client can file a posting under.
 *
 * The one list the posting form offers, SaveProjectRequest accepts and the
 * matching reads. The value is what projects.category stores and every screen
 * prints, so the first five are spelled exactly as they were before this list
 * existed — postings written then still render, edit and match unchanged.
 *
 * Booking and point-of-sale work stay under "E-commerce or booking", and data
 * work that is not machine learning under "Data & analytics", rather than
 * splitting those two into near-duplicates.
 *
 * Matching does not read these cases directly: a category's own words go
 * through App\Services\Matching\SkillInference ("IoT / embedded & smart
 * systems" reads as iot, embedded and smart system), which is what gives a
 * posting its "Building this takes" skills and the Gemini brief its
 * "category usually needs" line. Adding a category means adding its words to
 * that vocabulary too.
 */
enum ProjectCategory: string
{
    case WebApplication = 'Web application';
    case MobileApplication = 'Mobile application';
    case DesktopApplication = 'Desktop application';
    case ManagementInventorySystem = 'Management / inventory system';
    case EcommerceOrBooking = 'E-commerce or booking';
    case IotEmbeddedSmartSystems = 'IoT / embedded & smart systems';
    case ArVrInteractiveSystems = 'AR / VR & 3D interactive systems';
    case AiMachineLearning = 'AI / machine learning';
    case DataAndAnalytics = 'Data & analytics';
    case GameDevelopment = 'Game development & gamified systems';
    case CybersecurityNetworkTools = 'Cybersecurity & network tools';
    case AutomationApiIntegration = 'Automation, API & integration system';

    /**
     * Every category, as the stored strings, in the order the form lists them.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $category): string => $category->value, self::cases());
    }

    /**
     * The categories a posting may be saved under.
     *
     * Everything on the list, plus the category the posting already has. A
     * posting from before the list — the demo seed files one as "Web system" —
     * keeps its category through an edit instead of failing validation on a
     * field the client never touched; it just cannot be moved to another
     * value that is off the list.
     *
     * @return list<string>
     */
    public static function acceptedFor(?string $current = null): array
    {
        $values = self::values();

        if ($current !== null && $current !== '' && ! in_array($current, $values, true)) {
            $values[] = $current;
        }

        return $values;
    }
}
