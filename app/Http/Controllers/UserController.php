<?php

namespace App\Http\Controllers;

use App\Models\DeviceShare;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class UserController extends Controller
{
    public function create(Request $request)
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
            'password' => 'required|string|min:8|confirmed',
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
        ]);

        // Auto-link any pending device invitations addressed to this email
        // and create inbox notifications so the new user sees them immediately.
        $pendingShares = DeviceShare::with(['device:id,device_name,display_name', 'owner:id,name'])
            ->where('invited_email', $user->email)
            ->whereNull('invited_user_id')
            ->where('status', 'pending')
            ->get();

        foreach ($pendingShares as $pendingShare) {
            $pendingShare->update(['invited_user_id' => $user->id]);
            $deviceName = $pendingShare->device?->getEffectiveName() ?? 'Device #' . $pendingShare->device_id;
            $ownerName = $pendingShare->owner?->name ?? 'Pemilik perangkat';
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

        $token = generate_jwt($user);

        return response()->json([
            'status' => 'success',
            'message' => 'User created successfully',
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'is_admin' => (bool) $user->is_admin,
                'email_verified_at' => $user->email_verified_at,
                'created_at' => $user->created_at,
            ],
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $user = User::findOrFail($id);

        if ((int) $request->user_id !== (int) $user->id) {
            return response()->json([
                'status' => 'error',
                'message' => 'Forbidden',
            ], 403);
        }

        $input = $request->all();
        if (isset($input['email']) && is_string($input['email'])) {
            $input['email'] = strtolower(trim($input['email']));
        }
        if (isset($input['name']) && is_string($input['name'])) {
            $input['name'] = trim($input['name']);
        }

        $validator = Validator::make($input, [
            'name' => 'sometimes|string|max:255',
            'email' => 'sometimes|string|email|max:255|unique:users,email,' . $user->id,
            'password' => 'sometimes|string|min:8|confirmed',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();

        if (isset($data['password'])) {
            $data['password'] = Hash::make($data['password']);
        }

        $user->update($data);

        return response()->json([
            'status' => 'success',
            'message' => 'User updated successfully',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'updated_at' => $user->updated_at,
            ],
        ], 200);
    }
}
