<?php

namespace App\Domains\Identity\Models;

use Database\Factories\PhoneChangeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['user_id', 'phone_e164', 'otp_challenge_id', 'expires_at'])]
class PhoneChange extends Model
{
    /** @use HasFactory<PhoneChangeFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }
}
