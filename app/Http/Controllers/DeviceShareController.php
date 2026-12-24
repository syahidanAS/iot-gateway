<?php

namespace App\Http\Controllers;

use App\Models\DeviceShare;
use App\Models\SecretKey;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class DeviceShareController extends Controller
{
    public function listByDevice(Request $request, int $deviceId)
    {
        $userId = (int) $request->user_id;
        $device = SecretKey::where('id', $deviceId)
            ->where('user_id', $userId)
            ->first();

        if (!$device) {
            return response()->json([
                'status' => 'error',
                'message' => 'Device not found or you are not the owner.',
            ], 404);
        }

        $shares = DeviceShare::with(['invitedUser:id,name,email'])
            ->where('device_id', $device->id)
            ->whereIn('status', ['pending', 'accepted'])
            ->latest()
            ->get()
            ->map(fn (DeviceShare $share) => $this->formatShare($share, $device->device_name, $device->getEffectiveName()));

        return response()->json([
            'status' => 'success',
            'data' => $shares,
        ]);
    }

    public function invite(Request $request, int $deviceId)
    {
        $userId = (int) $request->user_id;
        $owner = User::findOrFail($userId);

        $device = SecretKey::where('id', $deviceId)
            ->where('user_id', $userId)
            ->first();

        if (!$device) {
            return response()->json([
                'status' => 'error',
                'message' => 'Device not found or you are not the owner.',
            ], 404);
        }

        $input = $request->all();
        if (isset($input['email']) && is_string($input['email'])) {
            $trimmed = strtolower(trim($input['email']));
            $input['email'] = $trimmed === '' ? null : $trimmed;
        }

        $validator = Validator::make($input, [
            'email' => 'nullable|email|max:255',
            'role' => 'sometimes|in:controller,viewer',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();
        $email = $data['email'] ?? null;
        $role = $data['role'] ?? 'controller';

        if ($email !== null && $email === strtolower($owner->email)) {
            return response()->json([
                'status' => 'error',
                'message' => 'You cannot invite yourself.',
            ], 422);
        }

        $invitedUser = $email !== null ? User::where('email', $email)->first() : null;

        if ($email !== null) {
            $existing = DeviceShare::where('device_id', $device->id)
                ->where('invited_email', $email)
                ->first();

            if ($existing) {
                if ($existing->status === 'accepted') {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'This user already has access to the device.',
                    ], 409);
                }

                $existing->update([
                    'invited_user_id' => $invitedUser?->id,
                    'role' => $role,
                    'status' => 'pending',
                    'invite_code' => DeviceShare::generateCode(),
                    'expires_at' => now()->addDays(7),
                    'accepted_at' => null,
                ]);
                $existing->load(['invitedUser:id,name,email', 'owner:id,name,email']);

                if ($invitedUser !== null) {
                    $deviceLabel = $device->getEffectiveName();
                    UserNotification::notify(
                        $invitedUser->id,
                        'share_invite_received',
                        'Undangan Kontrol Perangkat',
                        "{$owner->name} mengundang Anda mengontrol {$deviceLabel} ({$role}).",
                        [
                            'share_id' => $existing->id,
                            'device_id' => $device->id,
                            'device_name' => $deviceLabel,
                            'role' => $role,
                        ]
                    );
                }

                return response()->json([
                    'status' => 'success',
                    'message' => 'Invitation refreshed.',
                    'data' => $this->formatShare($existing, $device->device_name, $device->getEffectiveName()),
                ], 201);
            }
        }

        $share = DeviceShare::create([
            'device_id' => $device->id,
            'owner_id' => $owner->id,
            'invited_user_id' => $invitedUser?->id,
            'invited_email' => $email,
            'role' => $role,
            'status' => 'pending',
            'invite_code' => DeviceShare::generateCode(),
            'expires_at' => now()->addDays(7),
        ]);
        $share->load(['invitedUser:id,name,email', 'owner:id,name,email']);

        if ($invitedUser !== null) {
            $deviceLabel = $device->getEffectiveName();
            UserNotification::notify(
                $invitedUser->id,
                'share_invite_received',
                'Undangan Kontrol Perangkat',
                "{$owner->name} mengundang Anda mengontrol {$deviceLabel} ({$role}).",
                [
                    'share_id' => $share->id,
                    'device_id' => $device->id,
                    'device_name' => $deviceLabel,
                    'role' => $role,
                ]
            );
        }

        return response()->json([
            'status' => 'success',
            'message' => $email !== null
                ? 'Invitation sent.'
                : 'Invite code generated.',
            'data' => $this->formatShare($share, $device->device_name, $device->getEffectiveName()),
        ], 201);
    }

    public function incoming(Request $request)
    {
        $userId = (int) $request->user_id;
        $user = User::findOrFail($userId);
        $email = strtolower($user->email);

        $shares = DeviceShare::with(['device:id,device_name,display_name', 'owner:id,name,email'])
            ->where(function ($q) use ($userId, $email) {
                $q->where('invited_user_id', $userId)
                    ->orWhere('invited_email', $email);
            })
            ->whereIn('status', ['pending', 'accepted'])
            ->latest()
            ->get()
            ->map(fn (DeviceShare $share) => $this->formatShare(
                $share,
                $share->device?->device_name ?? 'Device #' . $share->device_id,
                $share->device?->getEffectiveName() ?? 'Device #' . $share->device_id
            ));

        return response()->json([
            'status' => 'success',
            'data' => $shares,
        ]);
    }

    public function accept(Request $request, int $shareId)
    {
        $userId = (int) $request->user_id;
        $user = User::findOrFail($userId);
        $email = strtolower($user->email);

        $share = DeviceShare::with(['device:id,device_name,display_name', 'owner:id,name,email'])
            ->where('id', $shareId)
            ->where(function ($q) use ($userId, $email) {
                $q->where('invited_user_id', $userId)
                    ->orWhere('invited_email', $email);
            })
            ->first();

        if (!$share) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invitation not found.',
            ], 404);
        }

        if ($share->status !== 'pending') {
            return response()->json([
                'status' => 'error',
                'message' => 'Invitation is no longer pending.',
            ], 409);
        }

        if ($share->isExpired()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invitation has expired.',
            ], 410);
        }

        $share->update([
            'invited_user_id' => $userId,
            'invited_email' => $email,
            'status' => 'accepted',
            'accepted_at' => now(),
        ]);

        SecretKey::forgetDeviceInfoCache([$userId, $share->owner_id]);

        $deviceName = $share->device?->device_name ?? 'Device #' . $share->device_id;
        $deviceLabel = $share->device?->getEffectiveName() ?? $deviceName;
        UserNotification::notify(
            (int) $share->owner_id,
            'share_invite_accepted',
            'Undangan Diterima',
            "{$user->name} menerima undangan untuk perangkat {$deviceLabel}.",
            [
                'share_id' => $share->id,
                'device_id' => $share->device_id,
                'device_name' => $deviceLabel,
                'member_name' => $user->name,
            ]
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Invitation accepted.',
            'data' => $this->formatShare(
                $share->fresh(['device:id,device_name,display_name', 'owner:id,name,email', 'invitedUser:id,name,email']),
                $deviceName,
                $deviceLabel
            ),
        ]);
    }

    public function decline(Request $request, int $shareId)
    {
        $userId = (int) $request->user_id;
        $user = User::findOrFail($userId);
        $email = strtolower($user->email);

        $share = DeviceShare::where('id', $shareId)
            ->where(function ($q) use ($userId, $email) {
                $q->where('invited_user_id', $userId)
                    ->orWhere('invited_email', $email);
            })
            ->first();

        if (!$share) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invitation not found.',
            ], 404);
        }

        if ($share->status !== 'pending') {
            return response()->json([
                'status' => 'error',
                'message' => 'Invitation is no longer pending.',
            ], 409);
        }

        $share->load('device:id,device_name,display_name');
        $share->update(['status' => 'declined']);

        $deviceLabel = $share->device?->getEffectiveName() ?? 'Device #' . $share->device_id;
        UserNotification::notify(
            (int) $share->owner_id,
            'share_invite_declined',
            'Undangan Ditolak',
            "{$user->name} menolak undangan untuk perangkat {$deviceLabel}.",
            [
                'share_id' => $share->id,
                'device_id' => $share->device_id,
                'device_name' => $deviceLabel,
                'member_name' => $user->name,
            ]
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Invitation declined.',
        ]);
    }

    public function joinByCode(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'invite_code' => 'required|string|max:16',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $userId = (int) $request->user_id;
        $user = User::findOrFail($userId);
        $email = strtolower($user->email);
        $code = strtoupper(trim($request->invite_code));

        $share = DeviceShare::with(['device:id,device_name,display_name', 'owner:id,name,email'])
            ->where('invite_code', $code)
            ->first();

        if (!$share || $share->status !== 'pending') {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid or already used invite code.',
            ], 404);
        }

        if ($share->isExpired()) {
            return response()->json([
                'status' => 'error',
                'message' => 'This invite code has expired.',
            ], 410);
        }

        if ((int) $share->owner_id === $userId) {
            return response()->json([
                'status' => 'error',
                'message' => 'You already own this device.',
            ], 422);
        }

        if ($share->invited_email !== null && strtolower($share->invited_email) !== $email) {
            return response()->json([
                'status' => 'error',
                'message' => 'This invite code belongs to a different email address.',
            ], 403);
        }

        $alreadyAccepted = DeviceShare::where('device_id', $share->device_id)
            ->where('invited_user_id', $userId)
            ->where('status', 'accepted')
            ->exists();

        if ($alreadyAccepted) {
            return response()->json([
                'status' => 'error',
                'message' => 'You already have access to this device.',
            ], 409);
        }

        $share->update([
            'invited_user_id' => $userId,
            'invited_email' => $email,
            'status' => 'accepted',
            'accepted_at' => now(),
        ]);

        SecretKey::forgetDeviceInfoCache([$userId, $share->owner_id]);

        $deviceName = $share->device?->device_name ?? 'Device #' . $share->device_id;
        $deviceLabel = $share->device?->getEffectiveName() ?? $deviceName;
        UserNotification::notify(
            (int) $share->owner_id,
            'share_invite_accepted',
            'Pengguna Bergabung',
            "{$user->name} bergabung ke perangkat {$deviceLabel} via kode undangan.",
            [
                'share_id' => $share->id,
                'device_id' => $share->device_id,
                'device_name' => $deviceLabel,
                'member_name' => $user->name,
            ]
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Successfully joined device.',
            'data' => $this->formatShare(
                $share->fresh(['device:id,device_name,display_name', 'owner:id,name,email', 'invitedUser:id,name,email']),
                $deviceName,
                $deviceLabel
            ),
        ]);
    }

    public function revoke(Request $request, int $shareId)
    {
        $userId = (int) $request->user_id;
        $share = DeviceShare::with('device:id,device_name,display_name')->find($shareId);

        if (!$share) {
            return response()->json([
                'status' => 'error',
                'message' => 'Share entry not found.',
            ], 404);
        }

        $isOwner = (int) $share->owner_id === $userId;
        $isMember = $share->invited_user_id !== null && (int) $share->invited_user_id === $userId;

        if (!$isOwner && !$isMember) {
            return response()->json([
                'status' => 'error',
                'message' => 'Forbidden.',
            ], 403);
        }

        $affected = [$share->owner_id];
        if ($share->invited_user_id !== null) {
            $affected[] = $share->invited_user_id;
        }

        $wasAccepted = $share->status === 'accepted';
        $deviceName = $share->device?->getEffectiveName() ?? 'Device #' . $share->device_id;

        if ($share->invited_email === null && $share->status === 'pending') {
            $share->delete();
        } else {
            $share->update(['status' => 'revoked']);
        }

        if ($isOwner && $share->invited_user_id !== null && $wasAccepted) {
            UserNotification::notify(
                (int) $share->invited_user_id,
                'share_access_revoked',
                'Akses Perangkat Dicabut',
                "Akses Anda ke perangkat {$deviceName} telah dicabut oleh pemilik.",
                [
                    'share_id' => $share->id,
                    'device_id' => $share->device_id,
                    'device_name' => $deviceName,
                ]
            );
        }

        SecretKey::forgetDeviceInfoCache($affected);

        return response()->json([
            'status' => 'success',
            'message' => $isOwner ? 'Access revoked.' : 'You left the shared device.',
        ]);
    }

    private function formatShare(DeviceShare $share, string $deviceName, ?string $deviceDisplayName = null): array
    {
        return [
            'id' => $share->id,
            'device_id' => $share->device_id,
            'device_name' => $deviceName,
            'device_display_name' => $deviceDisplayName ?? $share->device?->getEffectiveName() ?? $deviceName,
            'owner_id' => $share->owner_id,
            'owner_name' => $share->owner?->name,
            'owner_email' => $share->owner?->email,
            'invited_user_id' => $share->invited_user_id,
            'invited_user_name' => $share->invitedUser?->name,
            'invited_email' => $share->invited_email,
            'role' => $share->role,
            'status' => $share->status,
            'invite_code' => $share->invite_code,
            'expires_at' => $share->expires_at?->toIso8601String(),
            'accepted_at' => $share->accepted_at?->toIso8601String(),
            'created_at' => $share->created_at?->toIso8601String(),
        ];
    }
}
