<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class DeviceShare extends Model
{
    protected $table = 'device_shares';

    protected $fillable = [
        'device_id',
        'owner_id',
        'invited_user_id',
        'invited_email',
        'role',
        'status',
        'invite_code',
        'expires_at',
        'accepted_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }

    public function device()
    {
        return $this->belongsTo(SecretKey::class, 'device_id');
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function invitedUser()
    {
        return $this->belongsTo(User::class, 'invited_user_id');
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public static function generateCode(): string
    {
        do {
            $code = 'ARZ-' . Str::upper(Str::random(6));
        } while (self::where('invite_code', $code)->exists());

        return $code;
    }
}
