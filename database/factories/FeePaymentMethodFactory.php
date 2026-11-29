<?php

namespace Database\Factories;

use App\Domains\Payment\Models\FeePaymentMethod;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FeePaymentMethod>
 */
class FeePaymentMethodFactory extends Factory
{
    protected $model = FeePaymentMethod::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'key' => fake()->unique()->lexify('method_????'),
            'type' => 'bank_transfer',
            'label' => 'Bank transfer',
            'label_ar' => 'تحويل بنكي',
            'subtitle' => 'From any bank',
            'subtitle_ar' => 'من أي بنك',
            'pay_to' => 'EG380019000500000000263180002',
            'open_url' => null,
            'ussd_template' => null,
            'instructions' => 'Send EGP {amount} with {reference} as the note.',
            'instructions_ar' => 'ابعت {amount} ج.م واكتب {reference} في الملاحظة.',
            'logo_url' => null,
            'position' => 9,
            'active' => true,
        ];
    }
}
