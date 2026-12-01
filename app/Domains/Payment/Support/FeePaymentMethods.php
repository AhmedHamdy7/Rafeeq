<?php

namespace App\Domains\Payment\Support;

use App\Domains\Payment\Models\DebtPayment;
use App\Domains\Payment\Models\FeePaymentMethod;
use App\Domains\Shared\Support\TestAccounts;
use App\Domains\Shared\Testing\HiddenInstapay;
use Illuminate\Support\Collection;

final class FeePaymentMethods
{
    public const string INSTAPAY_HOST = 'ipn.eg';

    /**
     * @return Collection<int, FeePaymentMethod>
     */
    public static function active(): Collection
    {
        return FeePaymentMethod::query()
            ->where('active', true)
            ->where('pay_to', '!=', '')
            ->orderBy('position')
            ->orderBy('key')
            ->get();
    }

    public static function isActive(string $key): bool
    {
        if (FeePaymentMethod::query()->where('key', $key)->where('active', true)->where('pay_to', '!=', '')->exists()) {
            return true;
        }

        return ! FeePaymentMethod::query()->where('active', true)->where('pay_to', '!=', '')->exists()
            && TestAccounts::apiEnabled()
            && in_array($key, ['instapay', 'vodafone_cash'], true);
    }

    /**
     * @return list<array{id: string, type: string, label: string, subtitle: string|null, payTo: string, reference: string|null, openUrl: string|null, ussd: string|null, instructions: string|null, instructionsIos: string|null, logoUrl: string|null, lastUsed: bool}>
     */
    public static function forDebt(?string $userId, int $owedPiastres, string $reference, ?string $locale = null): array
    {
        if (HiddenInstapay::isHiddenFor($userId)) {
            return [];
        }

        $locale ??= app()->getLocale();
        $methods = self::active();

        if ($methods->isEmpty() && TestAccounts::apiEnabled()) {
            $methods = self::testMethods();
        }

        $last = $userId === null ? null : DebtPayment::query()->where('user_id', $userId)->whereNotNull('payment_method_id')->latest('created_at')->orderByDesc('id')->value('payment_method_id');
        $listed = [];

        foreach ($methods->sortBy(fn (FeePaymentMethod $method): int => (string) $method->key === $last ? 0 : 1)->values() as $method) {
            $listed[] = self::present($method, $owedPiastres, $reference, $locale, (string) $method->key === $last);
        }

        return $listed;
    }

    public static function isAllowedOpenUrl(string $type, ?string $url): bool
    {
        if ($url === null || $url === '') {
            return true;
        }

        $parts = parse_url($url);

        if (($parts['scheme'] ?? null) !== 'https' || ! isset($parts['host'])) {
            return false;
        }

        $host = strtolower($parts['host']);

        return $type !== 'instapay' || $host === self::INSTAPAY_HOST || str_ends_with($host, '.'.self::INSTAPAY_HOST);
    }

    /**
     * @return array{id: string, type: string, label: string, subtitle: string|null, payTo: string, reference: string|null, openUrl: string|null, ussd: string|null, instructions: string|null, instructionsIos: string|null, logoUrl: string|null, lastUsed: bool}
     */
    private static function present(FeePaymentMethod $method, int $owedPiastres, string $reference, string $locale, bool $lastUsed): array
    {
        $ar = $locale === 'ar';
        $amount = (string) intdiv(max(0, $owedPiastres) + 99, 100);
        $usesReference = $method->type === 'instapay' || str_contains((string) $method->instructions, '{reference}');

        $fill = fn (?string $text): ?string => $text === null || trim($text) === '' ? null : strtr($text, [
            '{amount}' => $amount,
            '{reference}' => $reference,
            '{payTo}' => (string) $method->pay_to,
        ]);

        return [
            'id' => (string) $method->key,
            'type' => (string) $method->type,
            'label' => (string) ($ar ? ($method->label_ar ?: $method->label) : $method->label),
            'subtitle' => $fill($ar ? ($method->subtitle_ar ?: $method->subtitle) : $method->subtitle),
            'payTo' => (string) $method->pay_to,
            'reference' => $usesReference ? $reference : null,
            'openUrl' => self::isAllowedOpenUrl((string) $method->type, $method->open_url) && $method->open_url !== '' ? $method->open_url : null,
            'ussd' => $method->ussd_template === null || $method->ussd_template === '' || $owedPiastres <= 0 ? null : $fill($method->ussd_template),
            'instructions' => $fill($ar ? ($method->instructions_ar ?: $method->instructions) : $method->instructions),
            'instructionsIos' => $method->type === 'vodafone_cash' ? __('payment_methods.vodafone_cash_ios', ['payTo' => (string) $method->pay_to, 'amount' => $amount], $locale) : null,
            'logoUrl' => $method->logo_url === null || $method->logo_url === '' ? null : $method->logo_url,
            'lastUsed' => $lastUsed,
        ];
    }

    /**
     * @return Collection<int, FeePaymentMethod>
     */
    private static function testMethods(): Collection
    {
        $test = (array) config('rafeeq.testing.instapay');

        return collect([
            new FeePaymentMethod([
                'key' => 'instapay',
                'type' => 'instapay',
                'label' => 'InstaPay',
                'label_ar' => 'إنستاباي',
                'subtitle' => (string) ($test['displayName'] ?? 'YuGo (test)'),
                'pay_to' => (string) ($test['handle'] ?? 'yugo.test@instapay'),
                'open_url' => (string) ($test['link'] ?? ''),
                'instructions' => 'Paste {reference} in the InstaPay note, send EGP {amount}, then screenshot the success page.',
                'instructions_ar' => 'اكتب {reference} في ملاحظة إنستاباي، وابعت {amount} ج.م، وبعدين خد سكرين شوت لصفحة النجاح.',
                'position' => 1,
                'active' => true,
            ]),
            new FeePaymentMethod([
                'key' => 'vodafone_cash',
                'type' => 'vodafone_cash',
                'label' => 'Vodafone Cash',
                'label_ar' => 'فودافون كاش',
                'subtitle' => 'From your wallet',
                'subtitle_ar' => 'من محفظتك',
                'pay_to' => (string) ($test['wallet'] ?? '01000000000'),
                'ussd_template' => '*9*7*{payTo}*{amount}#',
                'instructions' => 'Send EGP {amount} to {payTo}, enter your PIN, then screenshot the confirmation.',
                'instructions_ar' => 'ابعت {amount} ج.م على {payTo}، ودخّل الرقم السري، وبعدين خد سكرين شوت للتأكيد.',
                'position' => 2,
                'active' => true,
            ]),
        ]);
    }
}
