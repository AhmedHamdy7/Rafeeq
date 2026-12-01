<?php

namespace App\Http\Controllers\Api\V1\Payment;

use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Payment\Actions\AppealFeeAction;
use App\Domains\Payment\Actions\DisputeUnpaidRideAction;
use App\Domains\Payment\Actions\SubmitDebtPaymentAction;
use App\Domains\Payment\Enums\DebtSide;
use App\Domains\Payment\Models\Coupon;
use App\Domains\Payment\Models\DebtAccount;
use App\Domains\Payment\Models\DebtEntry;
use App\Domains\Payment\Models\DebtPayment;
use App\Domains\Payment\Models\UnpaidRide;
use App\Domains\Payment\Support\DebtStanding;
use App\Domains\Payment\Support\DebtStatements;
use App\Domains\Payment\Support\FeePaymentMethods;
use App\Domains\Payment\Support\PaymentReference;
use App\Domains\Payment\Support\SettlementWeek;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Payment\AppealFeeRequest;
use App\Http\Requests\Payment\DebtStatementRequest;
use App\Http\Requests\Payment\SayUnpaidRidePaidRequest;
use App\Http\Requests\Payment\SubmitDebtPaymentRequest;
use App\Http\Resources\CouponResource;
use App\Http\Resources\DebtEntryResource;
use App\Http\Resources\DebtPaymentResource;
use App\Http\Resources\DebtSideResource;
use App\Http\Resources\FeeAppealResource;
use App\Http\Resources\UnpaidRideResource;
use App\Http\Responses\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What she owes RAFEEQ, and paying it (PAY-08 → PAY-17, PAY-34 → PAY-37; Feature 03 backend file
 * L-8 → L-10). Replaces `GET /driver/balance`.
 *
 * 🔒 Her own, always: there is no endpoint at any access level that reads another member's debt.
 *
 * Two debts, never mixed: the DRIVER side (weekly commission, due Friday 23:59 Cairo) and the
 * PASSENGER side (fees, which ride on her next trip as a separate line). One person can have both.
 */
final class DebtController extends Controller
{
    /**
     * GET /v1/account/debt — both sides, her recent payments and coupons.
     *
     * `driver` is null for somebody who has never been a driver.
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        $hasDriverSide = DriverProfile::query()->whereKey($user->id)->exists()
            || DebtAccount::query()->where('user_id', $user->id)->where('side', DebtSide::Driver->value)->exists();

        $driverStanding = $hasDriverSide ? DebtStanding::of($user, DebtSide::Driver) : null;
        $passengerStanding = DebtStanding::of($user, DebtSide::Passenger);
        $reference = PaymentReference::for($user);

        return ApiResponse::success([
            'driver' => $driverStanding === null ? null : new DebtSideResource($driverStanding),
            'passenger' => new DebtSideResource($passengerStanding),
            // The last ten "I paid"s, newest first, with what staff decided.
            'payments' => DebtPaymentResource::collection(
                DebtPayment::query()->where('user_id', $user->id)->latest()->limit(10)->get(),
            ),
            // The last ten coupons she was given (PAY-34).
            'coupons' => CouponResource::collection(
                Coupon::query()->where('user_id', $user->id)->latest('created_at')->limit(10)->get(),
            ),
            'reference' => $reference,
            'paymentMethods' => FeePaymentMethods::forDebt($user->id, $driverStanding?->owedPiastres() ?? $passengerStanding->owedPiastres(), $reference),
        ]);
    }

    /**
     * GET /v1/account/debt/statements — one week of one side, line by line (PAY-35).
     */
    public function statement(DebtStatementRequest $request): JsonResponse
    {
        $user = $request->user();
        $side = $request->side();

        $weekOf = SettlementWeek::weekOf(
            $request->validated('weekOf') === null
                ? now()
                : CarbonImmutable::parse($request->validated('weekOf'), SettlementWeek::TIMEZONE),
        );

        $lines = DebtEntry::query()
            ->where('user_id', $user->id)
            ->where('side', $side->value)
            ->where('week_of', $weekOf)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return ApiResponse::success([
            'side' => $side->value,
            // The Saturday that starts the week (`Y-m-d`).
            'weekOf' => $weekOf,
            // Its Friday 23:59 Cairo — when this week's commission is due (PAY-11).
            'dueAt' => SettlementWeek::dueAt($weekOf)->utc()->toIso8601String(),
            // Everything that week added to the debt.
            'addedPiastres' => (int) $lines->where('amount_piastres', '>', 0)->sum('amount_piastres'),
            // Everything that week took off it (payments, credits, coupons), as a positive number.
            'takenOffPiastres' => (int) -$lines->where('amount_piastres', '<', 0)->sum('amount_piastres'),
            'lines' => DebtEntryResource::collection($lines),
            'weeks' => DebtStatements::weeks($user->id, $side, $weekOf),
        ]);
    }

    /**
     * POST /v1/account/debt/entries/{entry}/appeal — a driver appealing one of his fees (SAFE-11;
     * PAY-23 → PAY-29), within 48 hours of it appearing, once. A passenger appeals hers on its
     * warning instead (`POST /account/warnings/{warning}/dispute`).
     *
     * 201 with the appeal `pending`. `422` with `error.fields.appeal`: `ALREADY_APPEALED` or
     * `APPEAL_WINDOW_CLOSED`. While it waits, no suspension for debt touches him.
     */
    #[ApiErrors(ErrorCode::ValidationFailed, ErrorCode::NotFound)]
    public function appealFee(AppealFeeRequest $request, string $entry, AppealFeeAction $action, DisputeUnpaidRideAction $dispute): JsonResponse
    {
        $unpaid = UnpaidRide::query()
            ->whereKey($entry)
            ->where('passenger_user_id', $request->user()->id)
            ->first();

        if ($unpaid !== null) {
            return ApiResponse::success(
                new UnpaidRideResource($dispute->execute($request->user(), $unpaid, (string) $request->validated('reason'))),
                status: 201,
            );
        }

        $appeal = $action->execute($request->user(), $entry, (string) $request->validated('reason'));

        return ApiResponse::success(new FeeAppealResource($appeal), status: 201);
    }

    /**
     * POST /v1/unpaid-rides/{unpaidRide}/paid — her "I paid" on a ride the driver reported unpaid (P-41).
     * The ride goes on hold while YuGo checks, until `disputeBy`. 201 with the unpaid ride.
     */
    #[ApiErrors(ErrorCode::ValidationFailed, ErrorCode::NotFound)]
    public function unpaidRidePaid(SayUnpaidRidePaidRequest $request, string $unpaidRide, DisputeUnpaidRideAction $dispute): JsonResponse
    {
        $ride = UnpaidRide::query()
            ->whereKey($unpaidRide)
            ->where('passenger_user_id', $request->user()->id)
            ->first() ?? throw DomainException::of(ErrorCode::NotFound);

        return ApiResponse::success(
            new UnpaidRideResource($dispute->execute($request->user(), $ride, (string) ($request->validated('note') ?? ''))),
            status: 201,
        );
    }

    /**
     * POST /v1/account/debt/payments — "I paid" with InstaPay (PAY-09). `multipart/form-data` when
     * a receipt is attached.
     *
     * Answers 201 with the payment `pending_confirmation`. Nothing comes off her debt until staff
     * see the money (she is notified either way).
     */
    #[ApiErrors(
        ErrorCode::DebtNothingOwed,
        // The receipt: refused by the scan, unreadable, or too large to open.
        ErrorCode::DocumentRejectedByScanner,
        ErrorCode::DocumentUnreadable,
        ErrorCode::DocumentDimensionsTooLarge,
    )]
    public function storePayment(SubmitDebtPaymentRequest $request, SubmitDebtPaymentAction $action): JsonResponse
    {
        $payment = $action->execute(
            $request->user(),
            $request->side(),
            (int) $request->validated('amountPiastres'),
            (string) $request->validated('paymentMethodId'),
            $request->validated('reference'),
            $request->file('receiptImage'),
        );

        return ApiResponse::success(new DebtPaymentResource($payment), status: 201);
    }
}
