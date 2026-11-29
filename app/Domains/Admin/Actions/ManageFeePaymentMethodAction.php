<?php

namespace App\Domains\Admin\Actions;

use App\Domains\Admin\Models\AdminUser;
use App\Domains\Admin\Support\AdminActionLog;
use App\Domains\Payment\Models\FeePaymentMethod;
use Illuminate\Support\Facades\DB;

final readonly class ManageFeePaymentMethodAction
{
    /**
     * @param  array{key: string, type: string, label: string, label_ar: ?string, subtitle: ?string, subtitle_ar: ?string, pay_to: string, open_url: ?string, ussd_template: ?string, instructions: ?string, instructions_ar: ?string, logo_url: ?string, position: int, active: bool}  $data
     */
    public function save(AdminUser $admin, ?FeePaymentMethod $method, array $data): FeePaymentMethod
    {
        return DB::transaction(function () use ($admin, $method, $data): FeePaymentMethod {
            $before = $method === null ? null : self::snapshot($method);
            $method ??= new FeePaymentMethod;

            $clean = fn (?string $value): ?string => $value === null || trim($value) === '' ? null : trim($value);

            $method->fill([
                'key' => $method->exists ? $method->key : trim($data['key']),
                'type' => trim($data['type']),
                'label' => trim($data['label']),
                'label_ar' => $clean($data['label_ar']),
                'subtitle' => $clean($data['subtitle']),
                'subtitle_ar' => $clean($data['subtitle_ar']),
                'pay_to' => trim($data['pay_to']),
                'open_url' => $clean($data['open_url']),
                'ussd_template' => $clean($data['ussd_template']),
                'instructions' => $clean($data['instructions']),
                'instructions_ar' => $clean($data['instructions_ar']),
                'logo_url' => $clean($data['logo_url']),
                'position' => $data['position'],
                'active' => $data['active'],
            ])->save();

            AdminActionLog::record($admin, $before === null ? 'payment_method.create' : 'payment_method.update', $method, $before, self::snapshot($method));

            return $method;
        });
    }

    public function delete(AdminUser $admin, FeePaymentMethod $method): void
    {
        DB::transaction(function () use ($admin, $method): void {
            AdminActionLog::record($admin, 'payment_method.delete', $method, self::snapshot($method), null);

            $method->delete();
        });
    }

    /**
     * @return array<string, mixed>
     */
    private static function snapshot(FeePaymentMethod $method): array
    {
        return $method->only(['key', 'type', 'label', 'label_ar', 'subtitle', 'subtitle_ar', 'pay_to', 'open_url', 'ussd_template', 'instructions', 'instructions_ar', 'logo_url', 'position', 'active']);
    }
}
