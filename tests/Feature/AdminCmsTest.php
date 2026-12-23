<?php

namespace Tests\Feature;

use App\Models\SecretKey;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class AdminCmsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => 'database/migrations/main-db']);
        Artisan::call('migrate', ['--path' => 'database/migrations/automations']);
    }

    public function test_non_admin_is_blocked_from_admin_routes(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $token = generate_jwt($user);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/admin/overview')
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/admin/users')
            ->assertStatus(403);
    }

    public function test_admin_can_crud_users_access_devices_and_pins(): void
    {
        $admin = User::factory()->create([
            'name' => 'Super Admin',
            'email' => 'admin@arz.id',
            'is_admin' => true,
        ]);
        $adminToken = generate_jwt($admin);
        $headers = ['Authorization' => 'Bearer ' . $adminToken];

        // 1. Overview
        $this->withHeaders($headers)
            ->getJson('/api/v1/admin/overview')
            ->assertOk()
            ->assertJsonPath('data.users_count', 1)
            ->assertJsonPath('data.admins_count', 1);

        // 2. Users CRUD
        $createUserRes = $this->withHeaders($headers)
            ->postJson('/api/v1/admin/users', [
                'name' => 'Budi Member',
                'email' => 'budi@arz.id',
                'password' => 'Password123',
                'is_admin' => false,
            ])
            ->assertCreated()
            ->assertJsonPath('data.email', 'budi@arz.id');
        $memberId = $createUserRes->json('data.id');

        $this->withHeaders($headers)
            ->putJson("/api/v1/admin/users/{$memberId}", [
                'name' => 'Budi Updated',
                'is_admin' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Budi Updated')
            ->assertJsonPath('data.is_admin', true);

        // Cannot demote last admin (so demote Budi back first, then try demoting admin)
        $this->withHeaders($headers)
            ->putJson("/api/v1/admin/users/{$memberId}", ['is_admin' => false])
            ->assertOk();

        $this->withHeaders($headers)
            ->putJson("/api/v1/admin/users/{$admin->id}", ['is_admin' => false])
            ->assertStatus(422);

        // 3. Devices CRUD (skip EMQX network call in unit test)
        $createDevRes = $this->withHeaders($headers)
            ->postJson('/api/v1/admin/devices', [
                'owner_id' => $admin->id,
                'device_name' => 'PanelAdmin1',
                'sync_emqx' => false,
            ])
            ->assertCreated()
            ->assertJsonPath('data.device_name', 'PanelAdmin1');
        $deviceId = $createDevRes->json('data.id');

        // 4. Virtual Pins & Data Streams CRUD
        $pinRes = $this->withHeaders($headers)
            ->postJson("/api/v1/admin/devices/{$deviceId}/pins", [
                'pin_name' => 'V1',
                'name' => 'Lampu Teras',
                'tag' => 'relay',
                'data_type' => 'integer',
            ])
            ->assertCreated()
            ->assertJsonPath('data.pin_name', 'V1');
        $pinId = $pinRes->json('data.id');

        $this->withHeaders($headers)
            ->putJson("/api/v1/admin/pins/{$pinId}", [
                'name' => 'Lampu Utama',
                'tag' => 'relay',
            ])
            ->assertOk()
            ->assertJsonPath('data.data_streams.name', 'Lampu Utama');

        // 5. User Access CRUD
        $accessRes = $this->withHeaders($headers)
            ->postJson('/api/v1/admin/access', [
                'device_id' => $deviceId,
                'member_user_id' => $memberId,
                'role' => 'viewer',
                'status' => 'accepted',
            ])
            ->assertCreated()
            ->assertJsonPath('data.role', 'viewer')
            ->assertJsonPath('data.status', 'accepted');
        $accessId = $accessRes->json('data.id');

        $this->withHeaders($headers)
            ->putJson("/api/v1/admin/access/{$accessId}", [
                'role' => 'controller',
            ])
            ->assertOk()
            ->assertJsonPath('data.role', 'controller');

        // Transfer ownership to member
        $this->withHeaders($headers)
            ->putJson("/api/v1/admin/devices/{$deviceId}", [
                'owner_id' => $memberId,
                'regenerate_key' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.user_id', $memberId);

        // Delete access, pin, device, and member cleanly
        $this->withHeaders($headers)
            ->deleteJson("/api/v1/admin/access/{$accessId}")
            ->assertOk();

        $this->withHeaders($headers)
            ->deleteJson("/api/v1/admin/pins/{$pinId}")
            ->assertOk();

        $this->withHeaders($headers)
            ->deleteJson("/api/v1/admin/devices/{$deviceId}")
            ->assertOk();
        $this->assertDatabaseMissing('secret_keys', ['id' => $deviceId]);

        $this->withHeaders($headers)
            ->deleteJson("/api/v1/admin/users/{$memberId}")
            ->assertOk();
        $this->assertDatabaseMissing('users', ['id' => $memberId]);
    }
}
