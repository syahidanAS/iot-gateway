<?php

namespace App\Http\Controllers;

use App\Models\SecretKey;
use App\Models\UserWidgetConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

class WidgetConfigController extends Controller
{
    public function show(Request $request)
    {
        $userId = (int) $request->user_id;

        $data = Cache::remember(
            "widget_config:u:{$userId}",
            30,
            function () use ($userId) {
                $config = UserWidgetConfig::where('user_id', $userId)->first();

                if (!$config) {
                    return [
                        'slots' => UserWidgetConfig::defaultSlots(),
                        'sensor_device_id' => null,
                        'sensor_device_name' => null,
                        'realtime_enabled' => true,
                        'updated_at' => null,
                    ];
                }

                return [
                    'slots' => UserWidgetConfig::normalizeSlots($config->slots ?? []),
                    'sensor_device_id' => $config->sensor_device_id,
                    'sensor_device_name' => $config->sensor_device_name,
                    'realtime_enabled' => (bool) $config->realtime_enabled,
                    'updated_at' => $config->updated_at?->toIso8601String(),
                ];
            }
        );

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function update(Request $request)
    {
        $userId = (int) $request->user_id;

        $validator = Validator::make($request->all(), [
            'slots' => 'required|array|size:4',
            'slots.*.slotIndex' => 'required|integer|between:0,3',
            'slots.*.type' => 'required|in:unassigned,relayToggle,allLightsOff,arriveLightsOn',
            'slots.*.label' => 'nullable|string|max:80',
            'slots.*.deviceId' => 'nullable',
            'slots.*.deviceName' => 'nullable|string|max:80',
            'slots.*.pinName' => 'nullable|string|max:40',
            'slots.*.iconKind' => 'nullable|string|max:20',
            'sensor_device_id' => 'nullable|integer',
            'sensor_device_name' => 'nullable|string|max:80',
            'realtime_enabled' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();
        $normalizedSlots = UserWidgetConfig::normalizeSlots($validated['slots']);

        // Verify caller can access every configured relayToggle device.
        foreach ($normalizedSlots as $slot) {
            if ($slot['type'] === 'relayToggle' && !empty($slot['deviceId'])) {
                $deviceId = (int) $slot['deviceId'];
                if (!SecretKey::canAccess($deviceId, $userId)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => "Forbidden: you do not have access to device #{$deviceId}.",
                    ], 403);
                }
            }
        }

        $sensorDeviceId = isset($validated['sensor_device_id']) && $validated['sensor_device_id'] !== null
            ? (int) $validated['sensor_device_id']
            : null;
        if ($sensorDeviceId !== null && !SecretKey::canAccess($sensorDeviceId, $userId)) {
            return response()->json([
                'status' => 'error',
                'message' => "Forbidden: you do not have access to sensor device #{$sensorDeviceId}.",
            ], 403);
        }

        $existing = UserWidgetConfig::where('user_id', $userId)->first();
        $realtimeEnabled = array_key_exists('realtime_enabled', $validated)
            ? (bool) $validated['realtime_enabled']
            : ($existing ? (bool) $existing->realtime_enabled : true);

        $config = UserWidgetConfig::updateOrCreate(
            ['user_id' => $userId],
            [
                'slots' => $normalizedSlots,
                'sensor_device_id' => $sensorDeviceId,
                'sensor_device_name' => $sensorDeviceId !== null
                    ? ($validated['sensor_device_name'] ?? null)
                    : null,
                'realtime_enabled' => $realtimeEnabled,
            ]
        );

        UserWidgetConfig::forgetCache($userId);

        return response()->json([
            'status' => 'success',
            'message' => 'Widget configuration saved.',
            'data' => [
                'slots' => UserWidgetConfig::normalizeSlots($config->slots ?? []),
                'sensor_device_id' => $config->sensor_device_id,
                'sensor_device_name' => $config->sensor_device_name,
                'realtime_enabled' => (bool) $config->realtime_enabled,
                'updated_at' => $config->updated_at?->toIso8601String(),
            ],
        ]);
    }
}
