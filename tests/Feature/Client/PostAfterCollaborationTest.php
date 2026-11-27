<?php

namespace Tests\Feature\Client;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Agreements\Concerns\StartsCollaboration;
use Tests\TestCase;

/**
 * The dashboard's "Post a Job" button.
 *
 * It once stayed hidden after a collaboration was completed (owner,
 * 2026-10-18). Since clients may run several projects at once (2026-11-28)
 * it is there throughout: during a collaboration and after it.
 */
class PostAfterCollaborationTest extends TestCase
{
    use RefreshDatabase, StartsCollaboration;

    public function test_post_a_job_stays_on_the_dashboard_during_and_after_a_collaboration(): void
    {
        ['client' => $client, 'agreement' => $agreement] = $this->collaboration();

        $this->dashboard($client)->assertInertia(fn (Assert $page) => $page
            ->where('canPostProject', true)
            ->missing('postingSlot'));

        $this->actingAs($client)
            ->post(route('agreements.completion.store', ['current_team' => $client->currentTeam, 'agreement' => $agreement]), ['rating' => 5])
            ->assertSessionHasNoErrors();

        $this->dashboard($client->fresh())->assertInertia(fn (Assert $page) => $page
            ->where('canPostProject', true));
    }

    private function dashboard(User $client): TestResponse
    {
        return $this->actingAs($client)->get(route('client.dashboard', ['current_team' => $client->currentTeam]));
    }
}
