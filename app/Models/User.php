<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'member_code',
        'name',
        'email',
        'phone',
        'account_type',
        'password',
        'fcm_token',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'fcm_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (User $user) {
            if (empty($user->member_code)) {
                $user->member_code = self::generateUniqueMemberCode();
            }
        });
    }

    public static function generateUniqueMemberCode(): string
    {
        do {
            $code = 'SS-' . str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
        } while (self::where('member_code', $code)->exists());

        return $code;
    }

    /**
     * Find a user by either their registered email OR their unique User ID (e.g. SS-482913, SS482913, or 482913).
     */
    public static function findByEmailOrCode(string $identifier): ?self
    {
        $raw = trim($identifier);
        if ($raw === '') {
            return null;
        }

        if (str_contains($raw, '@')) {
            return self::whereRaw('lower(email) = ?', [strtolower($raw)])->first();
        }

        $clean = strtoupper(preg_replace('/\s+/', '', $raw));
        if (preg_match('/^\d{6}$/', $clean)) {
            $normalized = 'SS-' . $clean;
        } elseif (preg_match('/^SS(\d{6})$/', $clean, $m)) {
            $normalized = 'SS-' . $m[1];
        } else {
            $normalized = $clean;
        }

        return self::whereRaw('upper(member_code) = ?', [$normalized])
            ->orWhereRaw('lower(email) = ?', [strtolower($raw)])
            ->first();
    }

    public function isOrganizerAccount(): bool
    {
        return ($this->account_type ?? 'member') === 'organizer';
    }

    public function groups()
    {
        return $this->belongsToMany(Group::class)
            ->withPivot(['role', 'participation_status'])
            ->withTimestamps();
    }

    public function appNotifications()
    {
        return $this->hasMany(AppNotification::class)->orderBy('created_at', 'desc');
    }
}