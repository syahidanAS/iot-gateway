<?php

namespace App\Http\Controllers;

use App\Models\DeviceShare;
use App\Models\SecretKey as ModelsSecretKey;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

class SecretKey extends Controller
{
    public function index(Request $request)
    {
        try {
            $user_id = (int) $request->user_id;

            $secret_keys = ModelsSecretKey::accessibleBy($user_id)
                ->with([
                    'owner:id,name,email',
                    'shares' => fn ($q) => $q
                        ->where('invited_user_id', $user_id)
                        ->where('status', 'accepted'),
                ])
                ->get();

            $data = $secret_keys->map(function ($item) use ($user_id) {
                $isOwner = (int) $item->user_id === $user_id;
                $share = $isOwner ? null : $item->shares->first();

                return [
                    'id' => $item->id,
                    'device_name' => $item->device_name,
                    'display_name' => $item->display_name,
                    'key' => $item->key,
                    'is_owner' => $isOwner,
                    'access_role' => $isOwner ? 'owner' : ($share?->role ?? 'viewer'),
                    'shared_by' => $isOwner ? null : $item->owner?->name,
                    'created_at' => $item->created_at,
                    'updated_at' => $item->updated_at,
                ];
            });

            return response()->json([
                'status' => 'success',
                'data' => $data,
            ], 200);
        } catch (\Exception $error) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve secret keys: ' . $error->getMessage(),
            ], 500);
        }
    }

    public function generate(Request $request)
    {
        try {
            $input = $request->all();
            if (array_key_exists('display_name', $input) && is_string($input['display_name'])) {
                $trimmed = trim($input['display_name']);
                $input['display_name'] = $trimmed === '' ? null : $trimmed;
            }
            if (isset($input['device_name']) && is_string($input['device_name'])) {
                $input['device_name'] = trim($input['device_name']);
            }

            $validator = Validator::make($input, [
                'device_name' => [
                    'required',
                    'string',
                    'max:32',
                    'unique:secret_keys,device_name',
                    'regex:/^[A-Za-z0-9._-]+$/'
                ],
                'display_name' => 'nullable|string|max:80',
            ], [
                'device_name.required' => 'Device name is required',
                'device_name.string' => 'Device name must be a string',
                'device_name.max' => 'Device name must not exceed 32 characters',
                'device_name.unique' => 'Device name already been taken',
                'device_name.regex' => 'MQTT Hardware ID may only contain letters, numbers, dots, underscores, or hyphens (no spaces).'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            $user = User::findOrFail($request->user_id);
            $secretKey = bin2hex(random_bytes(16));

            $emqxResponse = Http::withHeaders([
                'Authorization' => 'Basic ' . config('iot.emqx.api_key_base64'),
                'Content-Type' => 'application/json'
            ])->post(config('iot.emqx.url') . '/api/v5/authentication/password_based:built_in_database/users', [
                'user_id' => $request->device_name,
                'password' => $secretKey
            ]);

            if (!$emqxResponse->successful()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Device created, but failed to register to EMQX',
                    'emqx_error' => $emqxResponse->json()
                ], 500);
            }

            $data = $validator->validated();
            ModelsSecretKey::create([
                'user_id' => $user->id,
                'key' => $secretKey,
                'device_name' => $data['device_name'],
                'display_name' => $data['display_name'] ?? null,
            ]);

            ModelsSecretKey::forgetDeviceInfoCache([$user->id]);

            return response()->json([
                'status' => 'success',
                'device_name' => $data['device_name'],
                'display_name' => $data['display_name'] ?? null,
                'key' => $secretKey,
                'message' => 'Device & MQTT user created successfully'
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to generate secret key: ' . $e->getMessage()
            ], 500);
        }
    }

    public function destroy(Request $request, $id)
    {
        try {
            $userId = (int) $request->user_id;
            $secretKey = ModelsSecretKey::where('id', $id)
                ->where('user_id', $userId)
                ->first();

            if (!$secretKey) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Device not found or only the owner can delete it.',
                ], 403);
            }

            $sharedUserIds = DeviceShare::where('device_id', $secretKey->id)
                ->whereNotNull('invited_user_id')
                ->pluck('invited_user_id')
                ->all();

            DeviceShare::where('device_id', $secretKey->id)->delete();
            $secretKey->delete();

            ModelsSecretKey::forgetDeviceInfoCache(array_merge([$userId], $sharedUserIds));

            return response()->json([
                'status' => 'success',
                'message' => 'Secret key deleted successfully'
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete secret key: ' . $e->getMessage()
            ], 500);
        }
    }

    public function findDeviceById(Request $request, $id)
    {
        try {
            $userId = (int) $request->user_id;
            $device = ModelsSecretKey::accessibleBy($userId)
                ->where('id', $id)
                ->first();

            if (!$device) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'No devices found for this user'
                ], 404);
            }

            return response()->json([
                'status' => 'success',
                'data' => $device
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve devices: ' . $e->getMessage()
            ], 500);
        }
    }
}
