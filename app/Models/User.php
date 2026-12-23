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