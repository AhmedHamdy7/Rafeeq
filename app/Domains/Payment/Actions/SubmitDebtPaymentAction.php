<?php

namespace App\Domains\Payment\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\Payment\Enums\DebtPaymentStatus;
use App\Domains\Payment\Enums\DebtSide;
use App\Domains\Payment\Models\DebtPayment;
use App\Domains\Payment\Support\DebtLedger;
use App\Domains\Payment\Support\FeePaymentMethods;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Verification\Support\DocumentIntake;
use Illuminate\Http\UploadedFile;

final readonly class SubmitDebtPaymentAction
{
    public function __construct(private DocumentIntake $intake) {}

    public function execute(
        User $user,
        DebtSide $side,
        int $amountPiastres,
        string $paymentMethodId,
        ?string $reference,
        UploadedFile $receipt,
    ): DebtPayment {
        $owed = DebtLedger::owedBy($user, $side);

        if ($owed <= 0) {
            throw DomainException::of(ErrorCode::DebtNothingOwed);
        }

        if (! FeePaymentMethods::isActive($paymentMethodId)) {
            throw DomainException::of(ErrorCode::ValidationFailed, fields: [
                'paymentMethodId' => ['PAYMENT_METHOD_UNKNOWN'],
            ]);
        }

        $stored = $this->intake->accept($user, $receipt, auditContext: [
            'purpose' => 'debt_payment_receipt',
        ]);

        $payment = new DebtPayment;
        $payment->user_id = $user->getKey();
        $payment->side = $side;
        $payment->payment_method_id = $paymentMethodId;
        $payment->amount_piastres = $amountPiastres;
        $payment->owed_piastres = $owed;
        $payment->reference = $reference === null || trim($reference) === '' ? null : trim($reference);
        $payment->receipt_path = $stored['path'];
        $payment->receipt_hash = $stored['hash'];
        $payment->status = DebtPaymentStatus::PendingConfirmation;
        $payment->save();

        return $payment;
    }
}
