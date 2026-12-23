<?php

namespace Tests\Feature;

use App\Models\SecretKey;
use App\Models\User;
use App\Services\MqttService;
use Illuminate\Support\Facades\Artisan;
use Mockery;
use Tests\TestCase;

class DeviceShareTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => 'database/migrations/main-db']);
        Artisan::call('migrate', ['--path' => 'database/migrations/automations']);
    }

    public function test_full_invite_accept_access_and_revoke_flow(): void
    {
        $owner = User::factory()->create(['name' => 'Owner', 'email' => 'owner@test.id']);
        $member = User::factory()->create(['name' => 'Member', 'email' => 'member@test.id']);

        $device = SecretKey::create([
            'user_id' => $owner->id,
            'device_name' => 'PanelUtama',
            'key' => 'device-secret-xyz',
        ]);

        $ownerToken = generate_jwt($owner);
        $memberToken = generate_jwt($member);

        // Owner invites member by email as controller
        $inviteRes = $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->postJson("/api/v1/device-shares/device/{$device->id}/invite", [
                'email' => 'MEMBER@test.id',
                'role' => 'controller',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.role', 'controller');

        $shareId = $inviteRes->json('data.id');

        // Member sees incoming invitation
        $this->withHeader('Authorization', 'Bearer ' . $memberToken)
            ->getJson('/api/v1/device-shares/incoming')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.device_name', 'PanelUtama');

        // Member accepts invite
        $this->withHeader('Authorization', 'Bearer ' . $memberToken)
            ->postJson("/api/v1/device-shares/{$shareId}/accept")
            ->assertOk()
            ->assertJsonPath('data.status', 'accepted');

        // Member sees shared device in secret-keys & automation/device-infos
        $this->withHeader('Authorization', 'Bearer ' . $memberToken)
            ->getJson('/api/v1/secret-keys')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.device_name', 'PanelUtama')
            ->assertJsonPath('data.0.is_owner', false)
            ->assertJsonPath('data.0.access_role', 'controller')
            ->assertJsonPath('data.0.shared_by', 'Owner');

        $this->withHeader('Authorization', 'Bearer ' . $memberToken)
            ->getJson('/api/v1/automation/device-infos')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.is_owner', false)
            ->assertJsonPath('data.0.access_role', 'controller');

        // Member cannot delete owner's device
        $this->withHeader('Authorization', 'Bearer ' . $memberToken)
            ->deleteJson("/api/v1/secret-keys/{$device->id}")
            ->assertStatus(403);

        // Owner revokes access -> member immediately loses access (cache cleared!)
        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->deleteJson("/api/v1/device-shares/{$shareId}")
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer ' . $memberToken)
            ->getJson('/api/v1/secret-keys')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->withHeader('Authorization', 'Bearer ' . $memberToken)
            ->getJson('/api/v1/automation/device-infos')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_join_by_code_and_viewer_cannot_publish_mqtt(): void
    {
        $owner = User::factory()->create(['email' => 'owner2@test.id']);
        $viewer = User::factory()->create(['email' => 'viewer@test.id']);

        $device = SecretKey::create([
            'user_id' => $owner->id,
            'device_name' => 'PanelSensor',
            'key' => 'device-secret-999',
        ]);

        $ownerToken = generate_jwt($owner);
        $viewerToken = generate_jwt($viewer);

        $codeRes = $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->postJson("/api/v1/device-shares/device/{$device->id}/invite", [
                'role' => 'viewer',
            ])
            ->assertCreated();

        $code = $codeRes->json('data.invite_code');
        $this->assertStringStartsWith('ARZ-', $code);

        $this->withHeader('Authorization', 'Bearer ' . $viewerToken)
            ->postJson('/api/v1/device-shares/join', [
                'invite_code' => strtolower($code),
            ])
            ->assertOk()
            ->assertJsonPath('data.role', 'viewer')
            ->assertJsonPath('data.status', 'accepted');

        // Viewer can read device list...
        $this->withHeader('Authorization', 'Bearer ' . $viewerToken)
            ->getJson('/api/v1/secret-keys')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.access_role', 'viewer');

        // ...but cannot publish MQTT commands
        $mockMqtt = Mockery::mock(MqttService::class);
        $mockMqtt->shouldNotReceive('publish');
        $this->app->instance(MqttService::class, $mockMqtt);

        $this->withHeader('Authorization', 'Bearer ' . $viewerToken)
            ->postJson('/api/v1/mqtt/publish', [
                'device_id' => 'PanelSensor',
                'virtual_pin' => 'V1',
                'message' => '1',
            ])
            ->assertStatus(403);
    }
}
