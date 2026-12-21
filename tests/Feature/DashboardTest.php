<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_access_removed_dashboard_route(): void
    {
        $response = $this->get('/dashboard');

        $response->assertNotFound();
    }

    public function test_authenticated_users_cannot_access_removed_dashboard_route(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->get('/dashboard');

        $response->assertNotFound();
    }
}
