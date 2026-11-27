/**
 * A student's tier and active-project slots, from App\Support\StudentTier.
 *
 * Tier I (no completed project yet) runs one project at a time; Tier II, from
 * the first completed project, up to three.
 */
export type StudentTierSummary = {
    tier: 1 | 2;
    /** "Tier I" or "Tier II". */
    label: string;
    active: number;
    max: number;
    atCapacity: boolean;
};
