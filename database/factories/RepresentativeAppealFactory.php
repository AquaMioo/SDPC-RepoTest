<?php

namespace Database\Factories;

use App\Enums\AppealStatus;
use App\Models\Agreement;
use App\Models\RepresentativeAppeal;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RepresentativeAppeal>
 */
class RepresentativeAppealFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'agreement_id' => Agreement::factory(),
            'team_id' => Team::factory(),
            'representative_id' => User::factory(),
            'submitted_by' => User::factory(),
            'reason' => fake()->sentence(14),
            'status' => AppealStatus::Pending,
        ];
    }
}
