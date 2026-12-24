<?php

namespace App\Http\Controllers;

use App\Models\Automation;
use App\Models\AutomationAction;
use App\Models\AutomationCondition;
use App\Models\DataStream;
use App\Models\DeviceShare;
use App\Models\SecretKey;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\UserWidgetConfig;
use App\Models\VirtualPin;
use App\Services\EmqxAuthService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class AdminController extends Controller
{
    public function overview()
    {
        return response()->json([
            'status' => 'success',
            'data' => [
                'users_count' => User::count(),
                'admins_count' => User::where('is_admin', true)->count(),
                'devices_count' => SecretKey::count(),
                'active_shares_count' => DeviceShare::where('status', 'accepted')->count(),
                'pending_shares_count' => DeviceShare::where('status', 'pending')->count(),
                'pins_count' => VirtualPin::count(),
                'automations_count' => Automation::count(),
            ],
        ]);
    }

    // =========================
    // USERS CRUD
    // =========================
    public function listUsers(Request $request)
    {
        $q = trim((string) $request->query('q', ''));

        $users = User::withCount([
            'secretKeys as owned_devices_count',
            'deviceShares as shared_devices_count' => fn ($sq) => $sq->where('status', 'accepted'),
        ])
            ->when($q !== '', function ($query) use ($q) {
                $like = '%' . strtolower($q) . '%';
                $query->where(function ($sub) use ($like) {
                    $sub->whereRaw('LOWER(name) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(email) LIKE ?', [$like]);
                });
            })
            ->orderByDesc('id')
            ->get()
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'is_admin' => (bool) $u->is_admin,
                'owned_devices_count' => (int) ($u->owned_devices_count ?? 0),
                'shared_devices_count' => (int) ($u->shared_devices_count ?? 0),
                'created_at' => $u->created_at?->toIso8601String(),
                'updated_at' => $u->updated_at?->toIso8601String(),
            ]);

        return response()->json([
            'status' => 'success',
            'data' => $users,
        ]);
    }

    public function createUser(Request $request)
    {
        $input = $request->all();
        if (isset($input['email']) && is_string($input['email'])) {
            $input['email'] = strtolower(trim($input['email']));
        }
        if (isset($input['name']) && is_string($input['name'])) {
            $input['name'] = trim($input['name']);
        }

        $validator = Validator::make($input, [
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email',
            'password' => 'required|string|min:8',
            'is_admin' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();
        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'email_verified_at' => now(),
            'password' => Hash::make($data['password']),
            'is_admin' => (bool) ($data['is_admin'] ?? false),
        ]);

        // Auto-link any pending device invitations matching this email
        $pendingShares = DeviceShare::with(['device:id,device_name,display_name', 'owner:id,name'])
            ->where('invited_email', $user->email)
            ->whereNull('invited_user_id')
            ->where('status', 'pending')
            ->get();

        foreach ($pendingShares as $pendingShare) {
            $pendingShare->update(['invited_user_id' => $user->id]);
            $deviceName = $pendingShare->device?->getEffectiveName() ?? 'Device #' . $pendingShare->device_id;
            $ownerName = $pendingShare->owner?->name ?? 'Owner';
            UserNotification::notify(
                $user->id,
                'share_invite_received',
                'Undangan Kontrol Perangkat',
                "{$ownerName} mengundang Anda mengontrol {$deviceName} ({$pendingShare->role}).",
                [
                    'share_id' => $pendingShare->id,
                    'device_id' => $pendingShare->device_id,
                    'device_name' => $deviceName,
                    'role' => $pendingShare->role,
                ]
            );
        }

        return response()->json([
            'status' => 'success',
            'message' => 'User created successfully.',
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'is_admin' => (bool) $user->is_admin,
                'owned_devices_count' => 0,
                'shared_devices_count' => 0,
                'created_at' => $user->created_at?->toIso8601String(),
            ],
        ], 201);
    }

    public function updateUser(Request $request, int $id)
    {
        $user = User::find($id);
        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'User not found.',
            ], 404);
        }

        $input = $request->all();
        if (isset($input['email']) && is_string($input['email'])) {
            $input['email'] = strtolower(trim($input['email']));
        }
        if (isset($input['name']) && is_string($input['name'])) {
            $input['name'] = trim($input['name']);
        }
        if (array_key_exists('password', $input) && ($input['password'] === null || $input['password'] === '')) {
            unset($input['password']);
        }

        $validator = Validator::make($input, [
            'name' => 'sometimes|string|max:255',
            'email' => 'sometimes|string|email|max:255|unique:users,email,' . $user->id,
            'password' => 'sometimes|string|min:8',
            'is_admin' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();

        if (array_key_exists('is_admin', $data) && $user->is_admin && !$data['is_admin']) {
            $adminCount = User::where('is_admin', true)->count();
            if ($adminCount <= 1) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Cannot revoke admin privileges from the last admin account.',
                ], 422);
            }
        }

        if (isset($data['password'])) {
            $data['password'] = Hash::make($data['password']);
        }

        $user->update($data);

        return response()->json([
            'status' => 'success',
            'message' => 'User updated successfully.',
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'is_admin' => (bool) $user->is_admin,
                'updated_at' => $user->updated_at?->toIso8601String(),
            ],
        ]);
    }

    public function deleteUser(Request $request, int $id)
    {
        $actorId = (int) $request->user_id;
        if ($actorId === $id) {
            return response()->json([
                'status' => 'error',
                'message' => 'You cannot delete your own admin account.',
            ], 422);
        }

        $user = User::find($id);
        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'User not found.',
            ], 404);
        }

        if ($user->is_admin && User::where('is_admin', true)->count() <= 1) {
            return response()->json([
                'status' => 'error',
                'message' => 'Cannot delete the last admin account.',
            ], 422);
        }

        $affectedCacheUserIds = [$user->id];

        DB::transaction(function () use ($user, &$affectedCacheUserIds) {
            // Collect devices owned by this user and cascade cleanly
            $ownedDeviceIds = SecretKey::where('user_id', $user->id)->pluck('id')->all();
            if (!empty($ownedDeviceIds)) {
                $memberIds = DeviceShare::whereIn('device_id', $ownedDeviceIds)
                    ->whereNotNull('invited_user_id')
                    ->pluck('invited_user_id')
                    ->all();
                $affectedCacheUserIds = array_merge($affectedCacheUserIds, $memberIds);

                $pinIds = VirtualPin::whereIn('device_id', $ownedDeviceIds)->pluck('id')->all();
                if (!empty($pinIds)) {
                    DataStream::whereIn('virtual_pin_id', $pinIds)->delete();
                    VirtualPin::whereIn('id', $pinIds)->delete();
                }

                $automationIds = Automation::whereIn('device_id', $ownedDeviceIds)->pluck('id')->all();
                if (!empty($automationIds)) {
                    AutomationCondition::whereIn('automation_id', $automationIds)->delete();
                    AutomationAction::whereIn('automation_id', $automationIds)->delete();
                    Automation::whereIn('id', $automationIds)->delete();
                }

                DeviceShare::whereIn('device_id', $ownedDeviceIds)->delete();
                SecretKey::whereIn('id', $ownedDeviceIds)->delete();
            }

            // Delete user's own automations, shares, widget configs, notifications
            $userAutomationIds = Automation::where('user_id', $user->id)->pluck('id')->all();
            if (!empty($userAutomationIds)) {
                AutomationCondition::whereIn('automation_id', $userAutomationIds)->delete();
                AutomationAction::whereIn('automation_id', $userAutomationIds)->delete();
                Automation::whereIn('id', $userAutomationIds)->delete();
            }

            $ownerIds = DeviceShare::where('invited_user_id', $user->id)->pluck('owner_id')->all();
            $affectedCacheUserIds = array_merge($affectedCacheUserIds, $ownerIds);

            DeviceShare::where('invited_user_id', $user->id)->delete();
            UserWidgetConfig::where('user_id', $user->id)->delete();
            UserNotification::where('user_id', $user->id)->delete();
            UserWidgetConfig::forgetCache($user->id);

            $user->delete();
        });

        SecretKey::forgetDeviceInfoCache($affectedCacheUserIds);

        return response()->json([
            'status' => 'success',
            'message' => 'User deleted successfully.',
        ]);
    }

    // =========================
    // USER ACCESS / SHARES CRUD
    // =========================
    public function listAccess(Request $request)
    {
        $deviceId = $request->query('device_id');
        $memberUserId = $request->query('member_user_id');
        $status = $request->query('status');
        $q = trim((string) $request->query('q', ''));

        $shares = DeviceShare::with([
            'device:id,device_name,display_name',
            'owner:id,name,email',
            'invitedUser:id,name,email',
        ])
            ->when($deviceId !== null && is_numeric($deviceId), fn ($qb) => $qb->where('device_id', (int) $deviceId))
            ->when($memberUserId !== null && is_numeric($memberUserId), fn ($qb) => $qb->where('invited_user_id', (int) $memberUserId))
            ->when($status !== null && $status !== '', fn ($qb) => $qb->where('status', $status))
            ->when($q !== '', function ($qb) use ($q) {
                $like = '%' . strtolower($q) . '%';
                $qb->where(function ($sub) use ($like) {
                    $sub->whereRaw('LOWER(COALESCE(invited_email, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(invite_code) LIKE ?', [$like])
                        ->orWhereHas('device', fn ($d) => $d
                            ->whereRaw('LOWER(device_name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(COALESCE(display_name, \'\')) LIKE ?', [$like]))
                        ->orWhereHas('invitedUser', fn ($u) => $u->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(email) LIKE ?', [$like]));
                });
            })
            ->orderByDesc('id')
            ->get()
            ->map(fn (DeviceShare $s) => $this->formatAccess($s));

        return response()->json([
            'status' => 'success',
            'data' => $shares,
        ]);
    }

    public function createAccess(Request $request)
    {
        $input = $request->all();
        if (isset($input['email']) && is_string($input['email'])) {
            $trimmed = strtolower(trim($input['email']));
            $input['email'] = $trimmed === '' ? null : $trimmed;
        }

        $validator = Validator::make($input, [
            'device_id' => 'required|integer|exists:secret_keys,id',
            'member_user_id' => 'nullable|integer|exists:users,id',
            'email' => 'nullable|email|max:255',
            'role' => 'sometimes|in:controller,viewer',
            'status' => 'sometimes|in:accepted,pending',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();
        $device = SecretKey::findOrFail((int) $data['device_id']);
        $role = $data['role'] ?? 'controller';
        $status = $data['status'] ?? 'accepted';

        $targetUser = null;
        if (!empty($data['member_user_id'])) {
            $targetUser = User::find((int) $data['member_user_id']);
        } elseif (!empty($data['email'])) {
            $targetUser = User::where('email', $data['email'])->first();
        }

        $email = $targetUser ? strtolower($targetUser->email) : ($data['email'] ?? null);

        if ($targetUser && (int) $targetUser->id === (int) $device->user_id) {
            return response()->json([
                'status' => 'error',
                'message' => 'This user already owns the selected device.',
            ], 422);
        }

        if ($email === null && $status === 'accepted') {
            return response()->json([
                'status' => 'error',
                'message' => 'Select a user or provide an email for direct access.',
            ], 422);
        }

        $share = null;
        if ($email !== null) {
            $share = DeviceShare::where('device_id', $device->id)
                ->where('invited_email', $email)
                ->first();
        }

        if ($share) {
            $share->update([
                'owner_id' => $device->user_id,
                'invited_user_id' => $targetUser?->id,
                'role' => $role,
                'status' => $status,
                'invite_code' => $share->invite_code ?: DeviceShare::generateCode(),
                'expires_at' => $status === 'pending' ? now()->addDays(7) : null,
                'accepted_at' => $status === 'accepted' ? now() : null,
            ]);
        } else {
            $share = DeviceShare::create([
                'device_id' => $device->id,
                'owner_id' => $device->user_id,
                'invited_user_id' => $targetUser?->id,
                'invited_email' => $email,
                'role' => $role,
                'status' => $status,
                'invite_code' => DeviceShare::generateCode(),
                'expires_at' => $status === 'pending' ? now()->addDays(7) : null,
                'accepted_at' => $status === 'accepted' ? now() : null,
            ]);
        }

        if ($targetUser) {
            $deviceLabel = $device->getEffectiveName();
            $notifType = $status === 'accepted' ? 'share_invite_accepted' : 'share_invite_received';
            $title = $status === 'accepted' ? 'Akses Perangkat Diberikan' : 'Undangan Kontrol Perangkat';
            $body = $status === 'accepted'
                ? "Admin memberi Anda akses {$role} ke perangkat {$deviceLabel}."
                : "Admin mengundang Anda mengontrol {$deviceLabel} ({$role}).";
            UserNotification::notify($targetUser->id, $notifType, $title, $body, [
                'share_id' => $share->id,
                'device_id' => $device->id,
                'device_name' => $deviceLabel,
                'role' => $role,
            ]);
        }

        SecretKey::forgetDeviceInfoCache([$device->user_id, $targetUser?->id]);

        $share->load(['device:id,device_name,display_name', 'owner:id,name,email', 'invitedUser:id,name,email']);

        return response()->json([
            'status' => 'success',
            'message' => 'Device access saved.',
            'data' => $this->formatAccess($share),
        ], 201);
    }

    public function updateAccess(Request $request, int $id)
    {
        $share = DeviceShare::with(['device:id,device_name,display_name'])->find($id);
        if (!$share) {
            return response()->json([
                'status' => 'error',
                'message' => 'Access entry not found.',
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'role' => 'sometimes|in:controller,viewer',
            'status' => 'sometimes|in:accepted,pending,declined,revoked',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();
        if (isset($data['status']) && $data['status'] === 'accepted' && $share->accepted_at === null) {
            $data['accepted_at'] = now();
            $data['expires_at'] = null;
        }

        $share->update($data);
        SecretKey::forgetDeviceInfoCache([$share->owner_id, $share->invited_user_id]);

        $share->load(['device:id,device_name,display_name', 'owner:id,name,email', 'invitedUser:id,name,email']);

        return response()->json([
            'status' => 'success',
            'message' => 'Access updated.',
            'data' => $this->formatAccess($share),
        ]);
    }

    public function deleteAccess(int $id)
    {
        $share = DeviceShare::with(['device:id,device_name,display_name'])->find($id);
        if (!$share) {
            return response()->json([
                'status' => 'error',
                'message' => 'Access entry not found.',
            ], 404);
        }

        $affected = [$share->owner_id, $share->invited_user_id];
        $deviceName = $share->device?->getEffectiveName() ?? 'Device #' . $share->device_id;
        $wasAccepted = $share->status === 'accepted';
        $memberId = $share->invited_user_id;

        $share->delete();

        if ($wasAccepted && $memberId !== null) {
            UserNotification::notify(
                (int) $memberId,
                'share_access_revoked',
                'Akses Perangkat Dicabut',
                "Akses Anda ke perangkat {$deviceName} telah dicabut oleh admin.",
                [
                    'device_id' => $share->device_id,
                    'device_name' => $deviceName,
                ]
            );
        }

        SecretKey::forgetDeviceInfoCache($affected);

        return response()->json([
            'status' => 'success',
            'message' => 'Access removed.',
        ]);
    }

    // =========================
    // DEVICES & PINS CRUD
    // =========================
    public function listDevices(Request $request)
    {
        $q = trim((string) $request->query('q', ''));

        $devices = SecretKey::with([
            'owner:id,name,email',
            'virtualPin.dataStreams',
        ])
            ->withCount([
                'shares as accepted_shares_count' => fn ($sq) => $sq->where('status', 'accepted'),
                'shares as pending_shares_count' => fn ($sq) => $sq->where('status', 'pending'),
            ])
            ->when($q !== '', function ($query) use ($q) {
                $like = '%' . strtolower($q) . '%';
                $query->where(function ($sub) use ($like) {
                    $sub->whereRaw('LOWER(device_name) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(display_name, \'\')) LIKE ?', [$like])
                        ->orWhereHas('owner', fn ($u) => $u->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(email) LIKE ?', [$like]));
                });
            })
            ->orderByDesc('id')
            ->get()
            ->map(fn (SecretKey $d) => $this->formatDevice($d));

        return response()->json([
            'status' => 'success',
            'data' => $devices,
        ]);
    }

    public function createDevice(Request $request)
    {
        $input = $request->all();
        if (array_key_exists('display_name', $input) && is_string($input['display_name'])) {
            $trimmed = trim($input['display_name']);
            $input['display_name'] = $trimmed === '' ? null : $trimmed;
        }
        if (isset($input['device_name']) && is_string($input['device_name'])) {
            $input['device_name'] = trim($input['device_name']);
        }

        $validator = Validator::make($input, [
            'owner_id' => 'required|integer|exists:users,id',
            'device_name' => [
                'required',
                'string',
                'max:32',
                'unique:secret_keys,device_name',
                'regex:/^[A-Za-z0-9._-]+$/',
            ],
            'display_name' => 'nullable|string|max:80',
            'key' => 'nullable|string|min:8|max:128',
            'sync_emqx' => 'sometimes|boolean',
        ], [
            'device_name.regex' => 'MQTT Hardware ID may only contain letters, numbers, dots, underscores, or hyphens (no spaces).',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();
        $secretKey = !empty($data['key']) ? $data['key'] : bin2hex(random_bytes(16));
        $syncEmqx = (bool) ($data['sync_emqx'] ?? true);

        $emqxSynced = false;
        $emqxWarning = null;
        if ($syncEmqx) {
            $emqxResult = app(EmqxAuthService::class)->createUser($data['device_name'], $secretKey);
            $emqxSynced = $emqxResult['synced'];
            $emqxWarning = $emqxResult['warning'];
        }

        $device = SecretKey::create([
            'user_id' => (int) $data['owner_id'],
            'device_name' => $data['device_name'],
            'display_name' => $data['display_name'] ?? null,
            'key' => $secretKey,
        ]);
        SecretKey::forgetDeviceInfoCache([$device->user_id]);

        $device->load(['owner:id,name,email', 'virtualPin.dataStreams']);

        return response()->json([
            'status' => 'success',
            'message' => $emqxWarning ?? 'Device created successfully.',
            'emqx_synced' => $emqxSynced,
            'data' => $this->formatDevice($device),
        ], 201);
    }

    public function updateDevice(Request $request, int $id)
    {
        $device = SecretKey::find($id);
        if (!$device) {
            return response()->json([
                'status' => 'error',
                'message' => 'Device not found.',
            ], 404);
        }

        $input = $request->all();
        if (array_key_exists('display_name', $input) && is_string($input['display_name'])) {
            $trimmed = trim($input['display_name']);
            $input['display_name'] = $trimmed === '' ? null : $trimmed;
        }
        if (isset($input['device_name']) && is_string($input['device_name'])) {
            $input['device_name'] = trim($input['device_name']);
        }

        $validator = Validator::make($input, [
            'display_name' => 'nullable|string|max:80',
            'device_name' => [
                'sometimes',
                'string',
                'max:32',
                'unique:secret_keys,device_name,' . $device->id,
                'regex:/^[A-Za-z0-9._-]+$/',
            ],
            'owner_id' => 'sometimes|integer|exists:users,id',
            'key' => 'sometimes|string|min:8|max:128',
            'regenerate_key' => 'sometimes|boolean',
            'sync_emqx' => 'sometimes|boolean',
        ], [
            'device_name.regex' => 'MQTT Hardware ID may only contain letters, numbers, dots, underscores, or hyphens (no spaces).',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();
        $oldOwnerId = (int) $device->user_id;
        $oldDeviceName = (string) $device->device_name;
        $oldKey = (string) $device->key;
        $syncEmqx = array_key_exists('sync_emqx', $data) ? (bool) $data['sync_emqx'] : true;

        if (array_key_exists('owner_id', $data)) {
            $data['user_id'] = (int) $data['owner_id'];
            unset($data['owner_id']);
        }
        if (!empty($data['regenerate_key'])) {
            $data['key'] = bin2hex(random_bytes(16));
        }
        unset($data['regenerate_key'], $data['sync_emqx']);

        $device->update($data);

        $emqxSynced = false;
        $emqxWarning = null;
        $credentialsChanged = $device->device_name !== $oldDeviceName || $device->key !== $oldKey;
        if ($syncEmqx && $credentialsChanged) {
            $emqx = app(EmqxAuthService::class);
            if ($device->device_name !== $oldDeviceName) {
                $emqxResult = $emqx->renameUser($oldDeviceName, $device->device_name, $device->key);
            } else {
                $emqxResult = $emqx->updatePassword($device->device_name, $device->key);
            }
            $emqxSynced = $emqxResult['synced'];
            $emqxWarning = $emqxResult['warning'];
        }

        $newOwnerId = (int) $device->user_id;
        if ($newOwnerId !== $oldOwnerId) {
            DeviceShare::where('device_id', $device->id)->update(['owner_id' => $newOwnerId]);
        }

        $sharedUserIds = DeviceShare::where('device_id', $device->id)
            ->whereNotNull('invited_user_id')
            ->pluck('invited_user_id')
            ->all();
        SecretKey::forgetDeviceInfoCache(array_merge([$oldOwnerId, $newOwnerId], $sharedUserIds));

        $device->load(['owner:id,name,email', 'virtualPin.dataStreams']);
        $device->loadCount([
            'shares as accepted_shares_count' => fn ($sq) => $sq->where('status', 'accepted'),
            'shares as pending_shares_count' => fn ($sq) => $sq->where('status', 'pending'),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => $emqxWarning ?? 'Device updated successfully.',
            'emqx_synced' => $emqxSynced,
            'data' => $this->formatDevice($device),
        ]);
    }

    public function deleteDevice(Request $request, int $id)
    {
        $device = SecretKey::find($id);
        if (!$device) {
            return response()->json([
                'status' => 'error',
                'message' => 'Device not found.',
            ], 404);
        }

        $sharedUserIds = DeviceShare::where('device_id', $device->id)
            ->whereNotNull('invited_user_id')
            ->pluck('invited_user_id')
            ->all();
        $affected = array_merge([$device->user_id], $sharedUserIds);
        $deviceName = (string) $device->device_name;
        $syncEmqx = $request->has('sync_emqx') ? $request->boolean('sync_emqx') : true;

        DB::transaction(function () use ($device) {
            $pinIds = VirtualPin::where('device_id', $device->id)->pluck('id')->all();
            if (!empty($pinIds)) {
                DataStream::whereIn('virtual_pin_id', $pinIds)->delete();
                VirtualPin::whereIn('id', $pinIds)->delete();
            }

            $automationIds = Automation::where('device_id', $device->id)->pluck('id')->all();
            if (!empty($automationIds)) {
                AutomationCondition::whereIn('automation_id', $automationIds)->delete();
                AutomationAction::whereIn('automation_id', $automationIds)->delete();
                Automation::whereIn('id', $automationIds)->delete();
            }

            DeviceShare::where('device_id', $device->id)->delete();
            $device->delete();
        });

        $emqxWarning = null;
        if ($syncEmqx) {
            $emqxResult = app(EmqxAuthService::class)->deleteUser($deviceName);
            $emqxWarning = $emqxResult['warning'];
        }

        SecretKey::forgetDeviceInfoCache($affected);

        return response()->json([
            'status' => 'success',
            'message' => $emqxWarning ?? 'Device deleted successfully.',
        ]);
    }

    public function createPin(Request $request, int $deviceId)
    {
        $device = SecretKey::find($deviceId);
        if (!$device) {
            return response()->json([
                'status' => 'error',
                'message' => 'Device not found.',
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'pin_name' => 'required|string|max:10|unique:virtual_pins,pin_name,NULL,id,device_id,' . $device->id,
            'name' => 'required|string|max:80',
            'tag' => 'required|in:relay,temperature,temprature,humidity,pressure,other',
            'data_type' => 'sometimes|in:string,integer,float,double,boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();
        $pin = DB::transaction(function () use ($device, $data) {
            $virtualPin = VirtualPin::create([
                'device_id' => $device->id,
                'pin_name' => trim($data['pin_name']),
            ]);
            DataStream::create([
                'virtual_pin_id' => $virtualPin->id,
                'name' => trim($data['name']),
                'tag' => $data['tag'],
                'data_type' => $data['data_type'] ?? ($data['tag'] === 'relay' ? 'integer' : 'float'),
            ]);
            return $virtualPin->load('dataStreams');
        });

        $this->invalidateDeviceCaches($device);

        return response()->json([
            'status' => 'success',
            'message' => 'Virtual pin created.',
            'data' => [
                'id' => $pin->id,
                'device_id' => $pin->device_id,
                'pin_name' => $pin->pin_name,
                'data_streams' => $pin->dataStreams,
            ],
        ], 201);
    }

    public function updatePin(Request $request, int $pinId)
    {
        $pin = VirtualPin::with('dataStreams')->find($pinId);
        if (!$pin) {
            return response()->json([
                'status' => 'error',
                'message' => 'Virtual pin not found.',
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'pin_name' => 'sometimes|string|max:10|unique:virtual_pins,pin_name,' . $pin->id . ',id,device_id,' . $pin->device_id,
            'name' => 'sometimes|string|max:80',
            'tag' => 'sometimes|in:relay,temperature,temprature,humidity,pressure,other',
            'data_type' => 'sometimes|in:string,integer,float,double,boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();
        DB::transaction(function () use ($pin, $data) {
            if (isset($data['pin_name'])) {
                $pin->update(['pin_name' => trim($data['pin_name'])]);
            }
            $streamData = [];
            if (isset($data['name'])) $streamData['name'] = trim($data['name']);
            if (isset($data['tag'])) $streamData['tag'] = $data['tag'];
            if (isset($data['data_type'])) $streamData['data_type'] = $data['data_type'];

            if (!empty($streamData)) {
                if ($pin->dataStreams) {
                    $pin->dataStreams->update($streamData);
                } else {
                    DataStream::create(array_merge([
                        'virtual_pin_id' => $pin->id,
                        'name' => $streamData['name'] ?? $pin->pin_name,
                        'tag' => $streamData['tag'] ?? 'other',
                        'data_type' => $streamData['data_type'] ?? 'float',
                    ], $streamData));
                }
            }
        });

        $device = SecretKey::find($pin->device_id);
        if ($device) {
            $this->invalidateDeviceCaches($device);
        }

        $pin->load('dataStreams');
        return response()->json([
            'status' => 'success',
            'message' => 'Virtual pin updated.',
            'data' => [
                'id' => $pin->id,
                'device_id' => $pin->device_id,
                'pin_name' => $pin->pin_name,
                'data_streams' => $pin->dataStreams,
            ],
        ]);
    }

    public function deletePin(int $pinId)
    {
        $pin = VirtualPin::find($pinId);
        if (!$pin) {
            return response()->json([
                'status' => 'error',
                'message' => 'Virtual pin not found.',
            ], 404);
        }

        $deviceId = $pin->device_id;
        DB::transaction(function () use ($pin) {
            DataStream::where('virtual_pin_id', $pin->id)->delete();
            $pin->delete();
        });

        $device = SecretKey::find($deviceId);
        if ($device) {
            $this->invalidateDeviceCaches($device);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Virtual pin deleted.',
        ]);
    }

    private function invalidateDeviceCaches(SecretKey $device): void
    {
        $sharedUserIds = DeviceShare::where('device_id', $device->id)
            ->whereNotNull('invited_user_id')
            ->pluck('invited_user_id')
            ->all();
        SecretKey::forgetDeviceInfoCache(array_merge([$device->user_id], $sharedUserIds));
    }

    private function formatAccess(DeviceShare $s): array
    {
        return [
            'id' => $s->id,
            'device_id' => $s->device_id,
            'device_name' => $s->device?->device_name ?? 'Device #' . $s->device_id,
            'device_display_name' => $s->device?->getEffectiveName() ?? 'Device #' . $s->device_id,
            'owner_id' => $s->owner_id,
            'owner_name' => $s->owner?->name,
            'owner_email' => $s->owner?->email,
            'invited_user_id' => $s->invited_user_id,
            'invited_user_name' => $s->invitedUser?->name,
            'invited_email' => $s->invited_email,
            'role' => $s->role,
            'status' => $s->status,
            'invite_code' => $s->invite_code,
            'expires_at' => $s->expires_at?->toIso8601String(),
            'accepted_at' => $s->accepted_at?->toIso8601String(),
            'created_at' => $s->created_at?->toIso8601String(),
        ];
    }

    private function formatDevice(SecretKey $d): array
    {
        return [
            'id' => $d->id,
            'user_id' => $d->user_id,
            'owner_name' => $d->owner?->name,
            'owner_email' => $d->owner?->email,
            'device_name' => $d->device_name,
            'display_name' => $d->display_name,
            'label' => $d->getEffectiveName(),
            'key' => $d->key,
            'accepted_shares_count' => (int) ($d->accepted_shares_count ?? 0),
            'pending_shares_count' => (int) ($d->pending_shares_count ?? 0),
            'pins_count' => $d->virtualPin->count(),
            'virtual_pin' => $d->virtualPin->map(fn (VirtualPin $p) => [
                'id' => $p->id,
                'device_id' => $p->device_id,
                'pin_name' => $p->pin_name,
                'data_streams' => $p->dataStreams ? [
                    'id' => $p->dataStreams->id,
                    'name' => $p->dataStreams->name,
                    'tag' => $p->dataStreams->tag,
                    'data_type' => $p->dataStreams->data_type,
                ] : null,
            ])->values()->all(),
            'created_at' => $d->created_at?->toIso8601String(),
            'updated_at' => $d->updated_at?->toIso8601String(),
        ];
    }
}
