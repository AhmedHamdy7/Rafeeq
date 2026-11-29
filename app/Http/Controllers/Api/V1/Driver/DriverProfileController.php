<?php

namespace App\Http\Controllers\Api\V1\Driver;

use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Driver\Support\DriverPapers;
use App\Domains\Identity\Models\AccountRideRules;
use App\Domains\Identity\Models\UserStat;
use App\Domains\Payment\Enums\DebtSide;
use App\Domains\Payment\Support\DebtStanding;
use App\Domains\Reliability\Enums\ReliabilityRole;
use App\Domains\Reliability\Support\ReliabilityLedger;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\Support\ReadConnection;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class DriverProfileController extends Controller
{
    #[ApiErrors(ErrorCode::NotFound)]
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $profile = DriverProfile::query()->whereKey($user->id)->with(['vehicles' => fn ($query) => $query->where('is_active', true)->with('documents')])->first()
            ?? throw DomainException::of(ErrorCode::NotFound);

        $user->setRelation('driverProfile', $profile);
        $car = $profile->vehicles->first();
        $stats = UserStat::query()->whereKey($user->id)->first();
        $papers = DriverPapers::for($user, $car);
        $verified = [];

        foreach ($papers as $paper) {
            if ($paper['endsAt'] !== null && $paper['state'] !== 'expired') {
                $verified[] = (string) $paper['key'];
            }
        }
        $standing = DebtStanding::of($user, DebtSide::Driver);
        $row = DB::connection(ReadConnection::NAME)->selectOne(
            'select (select min(published_at) from commute_offers where driver_profile_id = ?) as since, (select area_label from user_places where user_id = ? and kind = ? limit 1) as area',
            [$user->id, $user->id, 'home'],
        );

        return ApiResponse::success([
            'drives' => (int) $profile->completed_trips_count,
            'rating' => $stats?->avg_rating_as_driver === null ? null : (float) $stats->avg_rating_as_driver,
            'ratingsCount' => (int) ($stats?->rating_count_as_driver ?? 0),
            'reliability' => ReliabilityLedger::scoreFor((string) $user->id, ReliabilityRole::Driver),
            'drivingSince' => $row?->since === null ? null : substr((string) $row->since, 0, 7),
            'areaLabel' => $row?->area === null ? null : (string) $row->area,
            'car' => $car === null ? null : [
                'id' => (string) $car->id,
                'make' => $car->make,
                'model' => $car->model,
                'colour' => $car->colour,
                'year' => $car->year === null ? null : (int) $car->year,
                'seats' => $car->approved_seats === null ? null : (int) $car->approved_seats,
                'plateNumber' => $car->plate_number,
                'state' => $car->verification_status->value,
            ],
            'paperEndingSoon' => DriverPapers::endingSoon($papers),
            'fee' => ['owedPiastres' => $standing->owedPiastres(), 'dueAt' => $standing->owedPiastres() > 0 ? $standing->dueAt()->toIso8601String() : null],
            'rulesSummary' => AccountRideRules::rulesFor((string) $user->id)->chips(),
            'locale' => $user->preferred_language ?: config('app.locale'),
            'account' => [
                'fullName' => $user->full_name,
                'nameLocked' => true,
                'genderLocked' => true,
            ],
            'verifiedPapers' => $verified,
        ]);
    }
}
