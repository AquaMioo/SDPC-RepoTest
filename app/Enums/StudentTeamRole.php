<?php

namespace App\Enums;

/**
 * The four jobs on a student team, one holder each.
 *
 * Stored in team_members.team_role (unique per team) and on a pending
 * team_invitations row, apart from team_members.role, which still carries the
 * team's permissions: the Project Manager is always the team's Owner, and the
 * other three are Members. A student who registers is the Project Manager of
 * their own team; anyone added to a team gets one of the other three, or none
 * until the Project Manager assigns it. resources/js/types/teams.ts mirrors
 * the values.
 */
enum StudentTeamRole: string
{
    case ProjectManager = 'project_manager';
    case Programmer = 'programmer';
    case SystemAnalyst = 'system_analyst';
    case QualityAssuranceSpecialist = 'quality_assurance_specialist';

    /**
     * The title a person reads.
     *
     * "Specialist" belongs to the programmer, not to quality assurance (spec
     * 2026-12-03). Only the labels changed: the stored values stay as they
     * are, so every existing membership and invitation reads the new titles.
     */
    public function label(): string
    {
        return match ($this) {
            self::ProjectManager => 'Project Manager',
            self::Programmer => 'Programmer Specialist',
            self::SystemAnalyst => 'System Analyst',
            self::QualityAssuranceSpecialist => 'Quality Assurance',
        };
    }

    /**
     * Who takes over as the team's representative first: 1 is the highest.
     *
     * The order the spec of 2026-12-02 set for replacing a representative —
     * Project Manager, Programmer, Quality Assurance Specialist, System
     * Analyst. See App\Actions\Teams\ChooseTeamRepresentative.
     */
    public function representativeRank(): int
    {
        return match ($this) {
            self::ProjectManager => 1,
            self::Programmer => 2,
            self::QualityAssuranceSpecialist => 3,
            self::SystemAnalyst => 4,
        };
    }

    /**
     * The roles the Project Manager hands out; Project Manager itself only moves by transfer.
     *
     * @return list<self>
     */
    public static function assignableCases(): array
    {
        return [self::Programmer, self::SystemAnalyst, self::QualityAssuranceSpecialist];
    }

    /**
     * Every role as value/label pairs, for the Team screen.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (self $role): array => ['value' => $role->value, 'label' => $role->label()],
            self::cases(),
        );
    }
}
