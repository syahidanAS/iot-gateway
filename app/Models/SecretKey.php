<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SecretKey extends Model
{
    protected $table = 'secret_keys';
    protected $fillable = ['user_id', 'key', 'device_name', 'display_name'];

    public function getEffectiveName(): string
    {
        $label = is_string($this->display_name) ? trim($this->display_name) : '';
        return $label !== '' ? $label : (string) $this->device_name;
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function virtualPin()
    {
        return $this->hasMany(VirtualPin::class, 'device_id', 'id');
    }

    public function shares()
    {
        return $this->hasMany(DeviceShare::class, 'device_id', 'id');
    }

    /**
     * Devices owned by [$userId] OR shared with them (status = 'accepted').
     */
    public function scopeAccessibleBy(Builder $query, int $userId): Builder
    {
        return $query->where(function (Builder $outer) use ($userId) {
            $outer->where('user_id', $userId)
                ->orWhereExists(function ($sub) use ($userId) {
                    $sub->select(DB::raw(1))
                        ->from('device_shares')
                        ->whereColumn('device_shares.device_id', 'secret_keys.id')
                        ->where('device_shares.invited_user_id', $userId)
                        ->where('device_shares.status', 'accepted');
                });
        });
    }

    public static function canAccess(
        int $deviceId,
        int $userId,
        bool $requireController = false
    ): bool {
        $isOwner = self::where('id', $deviceId)
            ->where('user_id', $userId)
            ->exists();

        if ($isOwner) {
            return true;
        }

        $query = DeviceShare::where('device_id', $deviceId)
            ->where('invited_user_id', $userId)
            ->where('status', 'accepted');

        if ($requireController) {
            $query->where('role', 'controller');
        }

        return $query->exists();
    }

    public static function forgetDeviceInfoCache(array $userIds): void
    {
        foreach (array_unique(array_filter($userIds)) as $uid) {
            Cache::forget("device_infos:u:{$uid}");
        }
    }
}
