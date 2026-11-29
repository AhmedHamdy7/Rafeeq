<?php

namespace App\Domains\Driver\Models;

use App\Domains\Driver\Enums\VehicleDocumentType;
use App\Domains\Driver\Enums\VehicleVerificationStatus;
use Database\Factories\VehicleDocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['vehicle_id', 'type', 'file_path', 'file_hash', 'expires_at', 'purge_after'])]
#[Hidden(['file_path', 'ocr_payload', 'declared_payload'])]
class VehicleDocument extends Model
{
    /** @use HasFactory<VehicleDocumentFactory> */
    use HasFactory, HasUlids;

    public const array REGISTRATION_TYPES = [
        VehicleDocumentType::Registration->value,
        VehicleDocumentType::RegistrationFront->value,
        VehicleDocumentType::RegistrationBack->value,
    ];

    protected function casts(): array
    {
        return [
            'expiry_warned_for' => 'datetime',
            'expiry_warned_days' => 'integer',
            'type' => VehicleDocumentType::class,
            'ocr_payload' => 'encrypted:array',
            'declared_payload' => 'encrypted:array',
            'read_at' => 'datetime',
            'is_renewal' => 'boolean',
            'verification_status' => VehicleVerificationStatus::class,
            'expires_at' => 'date',
            'purge_after' => 'date',
            'purged_at' => 'datetime',
        ];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }
}
