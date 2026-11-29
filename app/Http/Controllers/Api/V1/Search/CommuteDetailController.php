<?php

namespace App\Http\Controllers\Api\V1\Search;

use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Matching\Support\HardFilters;
use App\Domains\Matching\Support\PassengerStanding;
use App\Domains\Matching\Support\TripPageSnapshot;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Resources\PassengerCommuteResource;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /v1/commutes/{commute}/public — a commute as a PASSENGER may read it (DISCOVER-1, handoff B-1).
 *
 * `GET /commutes/{commute}` is the driver's own commute and needs a verified account, and a
 * passenger is never verified to search or request (D-0012) — so until now nothing a passenger
 * could call returned the suggested points she can pick, the weekdays the commute runs, or its
 * upcoming days with seats left. This does, on the same eligibility rules as the search.
 *
 * 🔴 "Public" means "a passenger's view", not "unauthenticated": the route sits with the search,
 * behind a signed-in, active, complete profile. A scraper's index of every driver's daily movement
 * is exactly what this view is built not to be.
 *
 * The whole route line and the real start and end, before and after a confirmed seat (owner's
 * decision of 2026-11-23, review item 20).
 */
final class CommuteDetailController extends Controller
{
    #[ApiErrors(ErrorCode::NotFound)]
    public function show(Request $request, string $commute): JsonResponse
    {
        $viewer = $request->user();

        /*
         * The search's own eligibility: blocked, suspended, or otherwise not hers to see answers
         * 404, never 403 — a refusal would confirm the commute exists and what it is. A women-only
         * commute is SHOWN to everybody (C-11); asking for a seat on one is decided when she asks.
         */
        $visible = HardFilters::applyEligibility(CommuteOffer::query()->whereKey($commute), $viewer)
            ->where('status', CommuteOfferStatus::Active->value)
            ->exists();

        $page = $visible ? TripPageSnapshot::for($commute) : null;

        if ($page === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return ApiResponse::success(new PassengerCommuteResource(
            $page->offer,
            $page->upcoming,
            PassengerStanding::for($viewer, $page->upcoming),
            $page,
        ));
    }
}
