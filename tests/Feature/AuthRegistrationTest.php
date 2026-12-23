<?php

namespace Tests\Feature;

use App\Models\DeviceShare;
use App\Models\SecretKey;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class AuthRegistrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => 'database/migrations/main-db']);
        Artisan::call('migrate', ['--path' => 'database/migrations/automations']);
    }

    public function test_register_creates_user_normalizes_email_returns_jwt_and_links_pending_invites(): void
    {
        $owner = User::factory()->create(['email' => 'owner@example.com']);
        $device = SecretKey::create([
            'user_id' => $owner->id,
            'device_name' => 'PanelHome',
            'key' => 'secret-abc-123',
        ]);
        $share = DeviceShare::create([
            'device_id' => $device->id,
            'owner_id' => $owner->id,
            'invited_email' => 'family@example.com',
            'role' => 'controller',
            'status' => 'pending',
            'invite_code' => 'ARZ-TEST01',
            'expires_at' => now()->addDays(7),
        ]);

        $response = $this->postJson('/api/v1/users', [
            'name' => '  Family Member  ',
            'email' => '  Family@Example.COM ',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
        ]);

        $response->assertCreated()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('user.name', 'Family Member')
            ->assertJsonPath('user.email', 'family@example.com')
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'email']]);

        $newUserId = $response->json('user.id');
        $this->assertEquals($newUserId, $share->fresh()->invited_user_id);

        // Duplicate email must be rejected
        $this->postJson('/api/v1/users', [
            'name' => 'Dup User',
            'email' => 'family@example.com',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
        ])->assertStatus(422);
    }

    public function test_user_cannot_update_another_users_profile(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $bobToken = generate_jwt($bob);

        $this->withHeader('Authorization', 'Bearer ' . $bobToken)
            ->putJson("/api/v1/users/{$alice->id}", ['name' => 'Hacked'])
            ->assertStatus(403);
    }
}
