<?php

namespace App\Http\Controllers;

use App\Models\Automation;
use App\Models\AutomationAction;
use App\Models\AutomationCondition;
use App\Models\SecretKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AutomationController extends Controller
{
    public function index(Request $request)
    {
        $automations = Automation::with(['conditions', 'actions'])
            ->where('user_id', $request->user_id)
            ->latest()
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $automations
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'device_id' => 'required|integer',
            'name' => 'required|string',

            'conditions' => 'required|array|min:1',
            'actions' => 'required|array|min:1',
        ]);

        if (!SecretKey::canAccess((int) $request->device_id, (int) $request->user_id, true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Forbidden: controller access required for this device.',
            ], 403);
        }

        DB::beginTransaction();

        try {

            // CREATE AUTOMATION
            $automation = Automation::create([
                'user_id' => $request->user_id,
                'device_id' => $request->device_id,
                'name' => $request->name,
                'is_active' => true,
            ]);

            // =========================
            // CONDITIONS (IF)
            // =========================
            foreach ($request->conditions as $condition) {

                AutomationCondition::create([
                    'automation_id' => $automation->id,
                    'type' => $condition['type'], // sensor / time

                    'sensor_tag' => $condition['sensor_tag'] ?? null,
                    'operator' => $condition['operator'] ?? null,
                    'value' => $condition['value'] ?? null,
                    'time' => $condition['time'] ?? null,
                ]);
            }

            // =========================
            // ACTIONS (THEN)
            // =========================
            foreach ($request->actions as $action) {

                AutomationAction::create([
                    'automation_id' => $automation->id,
                    'target_pin' => $action['target_pin'],
                    'value' => $action['value'],
                ]);
            }

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Automation created successfully',
                'data' => $automation->load(['conditions', 'actions'])
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    // =========================
    // SHOW SINGLE AUTOMATION
    // =========================
    public function show($id, Request $request)
    {
        $automation = Automation::with(['conditions', 'actions'])
            ->where('user_id', $request->user_id)
            ->findOrFail($id);

        return response()->json([
            'status' => 'success',
            'data' => $automation
        ]);
    }

    // =========================
    // UPDATE AUTOMATION
    // =========================
    public function update(Request $request, $id)
    {
        $automation = Automation::where('user_id', $request->user_id)
            ->findOrFail($id);

        $request->validate([
            'name' => 'required|string',
            'is_active' => 'boolean'
        ]);

        $automation->update([
            'name' => $request->name,
            'is_active' => $request->is_active ?? $automation->is_active
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Automation updated'
        ]);
    }

    // =========================
    // DELETE AUTOMATION
    // =========================
    public function destroy($id, Request $request)
    {
        $automation = Automation::where('user_id', $request->user_id)
            ->findOrFail($id);

        $automation->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Automation deleted'
        ]);
    }

    public function populateDeviceInfo(Request $request)
    {
        $user_id = (int) $request->user_id;

        try {
            $devices = Cache::remember(
                "device_infos:u:{$user_id}",
                15,
                function () use ($user_id) {
                    return SecretKey::accessibleBy($user_id)
                        ->with([
                            'virtualPin.dataStreams',
                            'owner:id,name',
                            'shares' => fn ($q) => $q
                                ->where('invited_user_id', $user_id)
                                ->where('status', 'accepted'),
                        ])
                        ->get()
                        ->map(function (SecretKey $device) use ($user_id) {
                            $isOwner = (int) $device->user_id === $user_id;
                            $share = $isOwner ? null : $device->shares->first();

                            return [
                                'id' => $device->id,
                                'user_id' => $device->user_id,
                                'device_name' => $device->device_name,
                                'display_name' => $device->display_name,
                                'key' => $device->key,
                                'is_owner' => $isOwner,
                                'access_role' => $isOwner ? 'owner' : ($share?->role ?? 'viewer'),
                                'shared_by' => $isOwner ? null : $device->owner?->name,
                                'virtual_pin' => $device->virtualPin,
                                'created_at' => $device->created_at,
                                'updated_at' => $device->updated_at,
                            ];
                        })
                        ->values()
                        ->all();
                }
            );

            return response()->json([
                'status' => 'success',
                'message' => 'Device information populated successfully.',
                'data' => $devices,
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'An error occurred while populating device information.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function toggleStatus($id, Request $request)
    {
        $request->validate([
            'state' => 'required|boolean',
        ]);
        try {
            $automation = Automation::where('user_id', $request->user_id)->where('id', $id)->first();
            if (!$automation) {
                return response()->json([
                    'status' => false,
                    'message' => 'Automation not found'
                ]);
            }

            $automation->update([
                'is_active' => $request->state
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Automation has been ' . ($request->state ? 'enabled' : 'disabled')
            ]);
        } catch (\Exception $error) {
            \Log::error($error);
            return response()->json([
                'status' => false,
                'message' => 'Something went wrong!'
            ], 500);
        }
    }
}
