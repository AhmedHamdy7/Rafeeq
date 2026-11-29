<?php

namespace App\Domains\Payment\Models;

use Database\Factories\FeePaymentMethodFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['key', 'type', 'label', 'label_ar', 'subtitle', 'subtitle_ar', 'pay_to', 'open_url', 'ussd_template', 'instructions', 'instructions_ar', 'logo_url', 'position', 'active'])]
class FeePaymentMethod extends Model
{
    /** @use HasFactory<FeePaymentMethodFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'active' => 'boolean',
        ];
    }
}
