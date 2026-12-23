<?php

namespace App\Http\Controllers;

use App\Models\DataStream;
use App\Models\SecretKey;
use App\Models\VirtualPin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\MqttClient;

class LightController extends Controller
{
    /**
     * Nyalakan lampu.
     *
     * Apple Shortcut: GET /api/v1/light/on?api_key=xxx&device_name=ESP32_LAMPU&virtual_pin=relay1
     */
    public function on(Request $request)
    {
        return $this->setLightState($request, '1');
    }

    /**
     * Matikan lampu.
     *
     * Apple Shortcut: GET /api/v1/light/off?api_key=xxx&device_name=ESP32_LAMPU&virtual_pin=relay1
     */
    public function off(Request $request)
    {
        return $this->setLightState($request, '0');
    }

    /**
     * Cek status lampu saat ini.
     *
     * Apple Shortcut: GET /api/v1/light/status?api_key=xxx&device_name=ESP32_LAMPU&virtual_pin=relay1
     */
    public function status(Request $request)
    {
        $request->validate([
            'device_name' => 'required|string',
            'virtual_pin' => 'required|string',
        ]);

        try {
            $device = SecretKey::where('device_name', $request->device_name)->first();

            if (!$device) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'Device not found',
                ], 404);
            }

            $virtualPin = VirtualPin::where('device_id', $device->id)
                ->where('pin_name', $request->virtual_pin)
                ->first();

            if (!$virtualPin) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'Virtual pin not found',
                ], 404);
            }

            $latest = DB::connection('timescale_remote')
                ->table('data_points')
                ->where('device_id', $device->id)
                ->where('virtual_pin', $request->virtual_pin)
                ->orderBy('created_at', 'desc')
                ->first();

            $rawValue  = $latest->value ?? null;
            $lightState = $this->parseLightState($rawValue);

            return response()->json([
                'status'     => 'success',
                'device'     => $request->device_name,
                'pin'        => $request->virtual_pin,
                'light'      => $lightState,
                'raw_value'  => $rawValue,
                'updated_at' => $latest->created_at ?? null,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => 'error',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Core logic: set state (ON = '1' / OFF = '0'), simpan ke DB & publish MQTT.
     */
    private function setLightState(Request $request, string $value)
    {
        $request->validate([
            'device_name' => 'required|string',
            'virtual_pin' => 'required|string',
        ]);

        try {
            $device = SecretKey::where('device_name', $request->device_name)->first();

            if (!$device) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'Device not found',
                ], 404);
            }

            $virtualPin = VirtualPin::where('device_id', $device->id)
                ->where('pin_name', $request->virtual_pin)
                ->first();

            if (!$virtualPin) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'Virtual pin not found',
                ], 404);
            }

            $dataStream = DataStream::where('virtual_pin_id', $virtualPin->id)->first();

            if (!$dataStream) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'Data stream not found',
                ], 404);
            }

            DB::connection('timescale_remote')->table('data_points')->insert([
                'device_id'   => $device->id,
                'virtual_pin' => $virtualPin->pin_name,
                'value'       => $value,
                'data_type'   => $dataStream->data_type,
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);

            $topic   = "device/{$device->device_name}/{$virtualPin->pin_name}";
            $payload = $value;

            try {
                $mqtt = new MqttClient(
                    config('iot.mqtt.host'),
                    config('iot.mqtt.port'),
                    'laravel-light-' . uniqid()
                );

                $settings = (new ConnectionSettings)
                    ->setUsername($device->device_name)
                    ->setPassword($device->key)
                    ->setConnectTimeout(3);

                $mqtt->connect($settings, true);
                $mqtt->publish($topic, $payload, 0);
                $mqtt->disconnect();
            } catch (\Throwable $e) {
                logger()->error("Light MQTT publish error: " . $e->getMessage());
            }

            $humanState = ($value === '1') ? 'ON' : 'OFF';

            return response()->json([
                'status'  => 'success',
                'message' => "Light turned {$humanState}",
                'device'  => $request->device_name,
                'pin'     => $request->virtual_pin,
                'state'   => $humanState,
                'topic'   => $topic,
                'payload' => $payload,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => 'error',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Ubah raw value ke string state yang mudah dibaca.
     */
    private function parseLightState($rawValue): string
    {
        if ($rawValue === null) {
            return 'UNKNOWN';
        }

        return ((int) $rawValue === 1) ? 'ON' : 'OFF';
    }
}
