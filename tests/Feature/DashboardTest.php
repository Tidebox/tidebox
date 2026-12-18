<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page()
    {
        $response = $this->get(route('dashboard'));
        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_users_are_redirected_from_the_dashboard_to_the_files()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        // The starter dashboard page is gone: /dashboard is a redirect to
        // the file manager (routes/web.php).
        $response = $this->get(route('dashboard'));
        $response->assertRedirect('/files');
    }
}
