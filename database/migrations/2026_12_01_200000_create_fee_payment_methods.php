<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array TEXT_KEYS = ['debt.instapay_link', 'debt.instapay_handle', 'debt.instapay_name'];

    public function up(): void
    {
        Schema::create('fee_payment_methods', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('key', 40)->unique();
            $table->string('type', 30);
            $table->string('label', 80);
            $table->string('label_ar', 80)->nullable();
            $table->string('subtitle', 120)->nullable();
            $table->string('subtitle_ar', 120)->nullable();
            $table->string('pay_to', 120);
            $table->string('open_url', 500)->nullable();
            $table->string('ussd_template', 120)->nullable();
            $table->string('instructions', 500)->nullable();
            $table->string('instructions_ar', 500)->nullable();
            $table->string('logo_url', 500)->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('active')->default(false);
            $table->timestamps();
            $table->index(['active', 'position']);
        });

        Schema::table('debt_payments', function (Blueprint $table) {
            $table->renameColumn('instapay_reference', 'reference');
        });

        Schema::table('debt_payments', function (Blueprint $table) {
            $table->string('reference', 64)->nullable()->change();
            $table->string('payment_method_id', 40)->nullable()->after('side');
            $table->unsignedBigInteger('owed_piastres')->nullable()->after('amount_piastres');
            $table->string('reason_code', 30)->nullable()->after('decision_note');
            $table->unsignedBigInteger('received_piastres')->nullable()->after('reason_code');
            $table->unsignedBigInteger('still_owed_piastres')->nullable()->after('received_piastres');
            $table->index('payment_method_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('payment_reference', 16)->nullable()->unique();
        });

        $settings = DB::table('platform_settings')->whereIn('setting_key', self::TEXT_KEYS)->pluck('setting_value', 'setting_key')
            ->map(fn ($value) => self::text($value));

        $now = now();

        DB::table('fee_payment_methods')->insert([
            [
                'id' => (string) str()->ulid(),
                'key' => 'instapay',
                'type' => 'instapay',
                'label' => 'InstaPay',
                'label_ar' => 'إنستاباي',
                'subtitle' => 'From any bank app',
                'subtitle_ar' => 'من أي تطبيق بنك',
                'pay_to' => $settings['debt.instapay_handle'] ?? '',
                'open_url' => $settings['debt.instapay_link'] ?? null,
                'ussd_template' => null,
                'instructions' => 'Paste {reference} in the InstaPay note, send EGP {amount}, then screenshot the success page.',
                'instructions_ar' => 'اكتب {reference} في ملاحظة إنستاباي، وابعت {amount} ج.م، وبعدين خد سكرين شوت لصفحة النجاح.',
                'logo_url' => null,
                'position' => 1,
                'active' => isset($settings['debt.instapay_handle']),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => (string) str()->ulid(),
                'key' => 'vodafone_cash',
                'type' => 'vodafone_cash',
                'label' => 'Vodafone Cash',
                'label_ar' => 'فودافون كاش',
                'subtitle' => 'From your wallet',
                'subtitle_ar' => 'من محفظتك',
                'pay_to' => '',
                'open_url' => null,
                'ussd_template' => '*9*7*{payTo}*{amount}#',
                'instructions' => 'Send EGP {amount} to {payTo}, enter your PIN, then screenshot the confirmation.',
                'instructions_ar' => 'ابعت {amount} ج.م على {payTo}، ودخّل الرقم السري، وبعدين خد سكرين شوت للتأكيد.',
                'logo_url' => null,
                'position' => 2,
                'active' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        DB::table('platform_settings')->whereIn('setting_key', self::TEXT_KEYS)->delete();
    }

    public function down(): void
    {
        $instapay = DB::table('fee_payment_methods')->where('key', 'instapay')->first();

        if ($instapay !== null && $instapay->pay_to !== '') {
            $now = now();

            foreach (['debt.instapay_handle' => $instapay->pay_to, 'debt.instapay_link' => $instapay->open_url, 'debt.instapay_name' => $instapay->label] as $key => $value) {
                if ($value !== null) {
                    DB::table('platform_settings')->insert(['setting_key' => $key, 'setting_value' => json_encode($value), 'value_type' => 'string', 'created_at' => $now, 'updated_at' => $now]);
                }
            }
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['payment_reference']);
            $table->dropColumn('payment_reference');
        });

        Schema::table('debt_payments', function (Blueprint $table) {
            $table->dropIndex(['payment_method_id']);
            $table->dropColumn(['payment_method_id', 'owed_piastres', 'reason_code', 'received_piastres', 'still_owed_piastres']);
        });

        DB::table('debt_payments')->whereNull('reference')->update(['reference' => '']);

        Schema::table('debt_payments', function (Blueprint $table) {
            $table->string('reference', 64)->nullable(false)->change();
        });

        Schema::table('debt_payments', function (Blueprint $table) {
            $table->renameColumn('reference', 'instapay_reference');
        });

        Schema::dropIfExists('fee_payment_methods');
    }

    private static function text(mixed $value): ?string
    {
        $decoded = is_string($value) ? json_decode($value, true) : $value;
        $decoded = is_string($decoded) ? $decoded : (is_string($value) ? $value : null);

        return $decoded === null || trim($decoded) === '' ? null : $decoded;
    }
};
