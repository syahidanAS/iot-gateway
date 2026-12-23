<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class UserWidgetConfig extends Model
{
    protected $table = 'user_widget_configs';

    protected $fillable = [
        'user_id',
        'slots',
        'sensor_device_id',
        'sensor_device_name',
        'realtime_enabled',
    ];

    protected function casts(): array
    {
        return [
            'slots' => 'array',
            'realtime_enabled' => 'boolean',
        ];
    }

    public static function defaultSlots(): array
    {
        $slots = [];
        for ($i = 0; $i < 4; $i++) {
            $slots[] = [
                'slotIndex' => $i,
                'type' => 'unassigned',
                'label' => '',
                'deviceId' => null,
                'deviceName' => null,
                'pinName' => null,
                'iconKind' => 'add',
            ];
        }
        return $slots;
    }

    public static function normalizeSlots(array $raw): array
    {
        $byIndex = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                continue;
            }
            $idx = isset($item['slotIndex']) ? (int) $item['slotIndex'] : -1;
            if ($idx < 0 || $idx > 3) {
                continue;
            }
            $type = $item['type'] ?? 'unassigned';
            if (!in_array($type, ['unassigned', 'relayToggle', 'allLightsOff', 'arriveLightsOn'], true)) {
                $type = 'unassigned';
            }
            $byIndex[$idx] = [
                'slotIndex' => $idx,
                'type' => $type,
                'label' => $type === 'unassigned' ? '' : trim((string) ($item['label'] ?? '')),
                'deviceId' => $type === 'relayToggle' && !empty($item['deviceId'])
                    ? (string) $item['deviceId']
                    : null,
                'deviceName' => $type === 'relayToggle' && !empty($item['deviceName'])
                    ? trim((string) $item['deviceName'])
                    : null,
                'pinName' => $type === 'relayToggle' && !empty($item['pinName'])
                    ? trim((string) $item['pinName'])
                    : null,
                'iconKind' => !empty($item['iconKind'])
                    ? (string) $item['iconKind']
                    : match ($type) {
                        'allLightsOff' => 'moon',
                        'arriveLightsOn' => 'home',
                        'relayToggle' => 'lamp',
                        default => 'add',
                    },
            ];
        }

        $defaults = self::defaultSlots();
        $result = [];
        for ($i = 0; $i < 4; $i++) {
            $result[] = $byIndex[$i] ?? $defaults[$i];
        }
        return $result;
    }

    public static function forgetCache(int $userId): void
    {
        Cache::forget("widget_config:u:{$userId}");
    }
}
