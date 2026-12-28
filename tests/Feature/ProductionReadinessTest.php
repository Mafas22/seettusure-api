<?php

namespace Tests\Feature;

use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductionReadinessTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_endpoint_returns_ok(): void
    {
        $this->getJson('/api/v1/health')
            ->assertStatus(200)
            ->assertJson(['status' => 'ok']);
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson('/api/v1/user')->assertStatus(401);
        $this->getJson('/api/v1/groups')->assertStatus(401);
        $this->postJson('/api/v1/groups/1/chat', ['message' => 'hi'])->assertStatus(401);
    }

    public function test_invalid_registration_payload_returns_422(): void
    {
        $this->postJson('/api/v1/register', [
            'name' => '',
            'email' => 'not-an-email',
            'password' => '123',
        ])->assertStatus(422);
    }

    public function test_outsider_cannot_access_another_users_group_or_ai_chat(): void
    {
        $alice = User::factory()->create(['account_type' => 'organizer']);
        $bob = User::factory()->create(['account_type' => 'member']);

        $group = Group::create([
            'name' => 'Alice Private Seettu',
            'organizer_id' => $alice->id,
            'contribution_cents' => 500000,
            'duration_months' => 10,
            'frequency' => 'monthly',
            'join_code' => 'PRV' . rand(100, 999),
            'status' => 'active',
        ]);
        $group->members()->attach($alice->id, ['role' => 'organizer', 'participation_status' => 'active']);

        // Bob must be refused on every group endpoint including AI chat
        $this->actingAs($bob, 'sanctum')->getJson("/api/v1/groups/{$group->id}")->assertStatus(404);
        $this->actingAs($bob, 'sanctum')->getJson("/api/v1/groups/{$group->id}/dashboard")->assertStatus(404);
        $this->actingAs($bob, 'sanctum')->getJson("/api/v1/groups/{$group->id}/contributions")->assertStatus(404);
        $this->actingAs($bob, 'sanctum')->getJson("/api/v1/groups/{$group->id}/ledger/verify")->assertStatus(404);
        $this->actingAs($bob, 'sanctum')->getJson("/api/v1/groups/{$group->id}/chat/history")->assertStatus(404);
        $this->actingAs($bob, 'sanctum')->postJson("/api/v1/groups/{$group->id}/chat", ['message' => 'show balances'])->assertStatus(404);
    }

    public function test_member_cannot_create_group_without_organizer_role(): void
    {
        $member = User::factory()->create(['account_type' => 'member']);

        $this->actingAs($member, 'sanctum')
            ->postJson('/api/v1/groups', [
                'name' => 'Unauthorized Group',
                'contribution_cents' => 500000,
                'duration_months' => 6,
            ])
            ->assertStatus(403);
    }
}
