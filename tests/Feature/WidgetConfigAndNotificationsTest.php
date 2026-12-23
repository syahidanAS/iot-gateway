<?php

namespace Tests\Feature;

use App\Models\SecretKey;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class WidgetConfigAndNotificationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => 'database/migrations/main-db']);
        Artisan::call('migrate', ['--path' => 'database/migrations/automations']);
    }

    private function sampleSlots(int $deviceId, string $deviceName): array
    {
        return [
            [
                'slotIndex' => 0,
                'type' => 'relayToggle',
                'label' => 'Lampu Teras',
                'deviceId' => (string) $deviceId,
                'deviceName' => $deviceName,
                'pinName' => 'V1',
                'iconKind' => 'lamp',
            ],
            [
                'slotIndex' => 1,
                'type' => 'allLightsOff',
                'label' => 'All Lights Off',
                'deviceId' => null,
                'deviceName' => null,
                'pinName' => null,
                'iconKind' => 'moon',
            ],
            [
                'slotIndex' => 2,
                'type' => 'unassigned',
                'label' => '',
                'deviceId' => null,
                'deviceName' => null,
                'pinName' => null,
                'iconKind' => 'add',
            ],
            [
                'slotIndex' => 3,
                'type' => 'unassigned',
                'label' => '',
                'deviceId' => null,
                'deviceName' => null,
                'pinName' => null,
                'iconKind' => 'add',
            ],
        ];
    }

    public function test_widget_config_persists_for_owner_and_invited_member_and_blocks_unauthorized(): void
    {
        $owner = User::factory()->create(['name' => 'Owner', 'email' => 'owner@arz.id']);
        $member = User::factory()->create(['name' => 'Member', 'email' => 'member@arz.id']);
        $stranger = User::factory()->create(['name' => 'Stranger', 'email' => 'stranger@arz.id']);

        $device = SecretKey::create([
            'user_id' => $owner->id,
            'device_name' => 'PanelUtama',
            'key' => 'secret-xyz',
        ]);

        $ownerToken = generate_jwt($owner);
        $memberToken = generate_jwt($member);
        $strangerToken = generate_jwt($stranger);

        // Stranger cannot configure owner's device
        $this->withHeader('Authorization', 'Bearer ' . $strangerToken)
            ->putJson('/api/v1/widget-config', [
                'slots' => $this->sampleSlots($device->id, $device->device_name),
                'realtime_enabled' => true,
            ])
            ->assertStatus(403);

        // Owner invites member -> member receives notification
        $inviteRes = $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->postJson("/api/v1/device-shares/device/{$device->id}/invite", [
                'email' => $member->email,
                'role' => 'controller',
            ])
            ->assertCreated();
        $shareId = $inviteRes->json('data.id');

        $memberNotif = $this->withHeader('Authorization', 'Bearer ' . $memberToken)
            ->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('data.0.type', 'share_invite_received');
        $memberNotifId = $memberNotif->json('data.0.id');

        // Member accepts -> owner receives share_invite_accepted notification
        $this->withHeader('Authorization', 'Bearer ' . $memberToken)
            ->postJson("/api/v1/device-shares/{$shareId}/accept")
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('data.0.type', 'share_invite_accepted');

        // Invited member saves widget config to backend DB and reads it back persistently
        $this->withHeader('Authorization', 'Bearer ' . $memberToken)
            ->putJson('/api/v1/widget-config', [
                'slots' => $this->sampleSlots($device->id, $device->device_name),
                'sensor_device_id' => $device->id,
                'sensor_device_name' => $device->device_name,
                'realtime_enabled' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.slots.0.label', 'Lampu Teras')
            ->assertJsonPath('data.sensor_device_id', $device->id);

        $this->withHeader('Authorization', 'Bearer ' . $memberToken)
            ->getJson('/api/v1/widget-config')
            ->assertOk()
            ->assertJsonPath('data.slots.0.label', 'Lampu Teras')
            ->assertJsonPath('data.slots.0.pinName', 'V1')
            ->assertJsonPath('data.slots.1.type', 'allLightsOff')
            ->assertJsonPath('data.realtime_enabled', true);

        // Mark member notification read & verify after_id filter
        $this->withHeader('Authorization', 'Bearer ' . $memberToken)
            ->postJson("/api/v1/notifications/{$memberNotifId}/read")
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer ' . $memberToken)
            ->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('unread_count', 0);

        $this->withHeader('Authorization', 'Bearer ' . $memberToken)
            ->getJson("/api/v1/notifications?after_id={$memberNotifId}")
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // Owner revokes -> member gets share_access_revoked notification
        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->deleteJson("/api/v1/device-shares/{$shareId}")
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer ' . $memberToken)
            ->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('data.0.type', 'share_access_revoked');
    }

    public function test_decline_invite_notifies_owner_and_mark_all_read_works(): void
    {
        $owner = User::factory()->create(['name' => 'Owner2', 'email' => 'o2@arz.id']);
        $member = User::factory()->create(['name' => 'Member2', 'email' => 'm2@arz.id']);
        $device = SecretKey::create([
            'user_id' => $owner->id,
            'device_name' => 'PanelDapur',
            'key' => 'secret-dapur',
        ]);

        $ownerToken = generate_jwt($owner);
        $memberToken = generate_jwt($member);

        $shareId = $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->postJson("/api/v1/device-shares/device/{$device->id}/invite", [
                'email' => $member->email,
                'role' => 'viewer',
            ])
            ->assertCreated()
            ->json('data.id');

        $this->withHeader('Authorization', 'Bearer ' . $memberToken)
            ->postJson("/api/v1/device-shares/{$shareId}/decline")
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('data.0.type', 'share_invite_declined');

        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->postJson('/api/v1/notifications/read-all')
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer ' . $ownerToken)
            ->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('unread_count', 0);
    }
}
