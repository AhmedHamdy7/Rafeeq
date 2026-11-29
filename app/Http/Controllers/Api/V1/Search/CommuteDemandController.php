<?php

namespace App\Http\Controllers\Api\V1\Search;

use App\Domains\Matching\Actions\SaveCommuteDemandAction;
use App\Domains\Matching\Enums\CommuteDemandStatus;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Matching\Models\MatchNotification;
use App\Domains\Matching\Support\FlippedRide;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Matching\CommuteDemandRequest;
use App\Http\Requests\Matching\UpdateCommuteDemandRequest;
use App\Http\Resources\CommuteDemandResource;
use App\Http\Resources\MatchNotificationResource;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 🔒 Everything here is scoped to the authenticated owner.
 *
 * Chapter 5: "passenger demand is private" and "drivers never browse passenger
 * demands". There is deliberately no index, no search and no filter that could
 * return someone else's saved request — not even to an approved driver, and not
 * even by id. A driver publishes their own journey; the platform tells the
 * passenger. That asymmetry is what stops Rafeeq being an auction on people.
 */
final class CommuteDemandController extends Controller
{
    /**
     * GET /v1/commute-demands — the caller's OWN saved requests.
     */
    public function index(Request $request): JsonResponse
    {
        $demands = CommuteDemand::query()
            ->where('passenger_user_id', $request->user()->id)
            ->where('status', '!=', CommuteDemandStatus::Cancelled->value)
            ->with(CommuteDemandResource::relations())
            ->latest('created_at')
            ->orderByDesc('id')
            ->get();

        return ApiResponse::success(CommuteDemandResource::page($demands));
    }

    /**
     * POST /v1/commute-demands — saves what was searched for when nothing matched
     * (Chapter 5's "Save this commute request?").
     */
    #[ApiErrors(ErrorCode::NotFound)]
    public function show(Request $request, string $demand): JsonResponse
    {
        $owned = $this->owned($request, $demand);

        if ($owned->status === CommuteDemandStatus::Cancelled) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return ApiResponse::success(new CommuteDemandResource($owned->load(CommuteDemandResource::relations())));
    }

    #[ApiErrors(ErrorCode::NotFound, ErrorCode::ValidationFailed)]
    public function store(CommuteDemandRequest $request, SaveCommuteDemandAction $action): JsonResponse
    {
        if ($request->flipsARide() || ! $request->wantsReturnDemand()) {
            $demand = $request->flipsARide()
                ? $action->execute($request->user(), FlippedRide::criteria($request->user(), $request->flipFrom()), null)
                : $action->execute($request->user(), $request->criteria(), $request->places());

            if (! $demand->wasRecentlyCreated) {
                return ApiResponse::success(new CommuteDemandResource($demand->load(CommuteDemandResource::relations())));
            }

            return ApiResponse::success(new CommuteDemandResource($demand->load(CommuteDemandResource::relations())), status: 201);
        }

        [$going, $return] = $action->executePair(
            $request->user(),
            $request->criteria(),
            $request->places(),
            $request->returnCriteria(),
            $request->returnPlaces(),
        );

        return ApiResponse::success([
            ...(new CommuteDemandResource($going->load(CommuteDemandResource::relations())))->resolve($request),
            // B6: the ride back saved in the same call, so Review shows both without a second call.
            'returnDemand' => (new CommuteDemandResource($return->load(CommuteDemandResource::relations())))->resolve($request),
        ], status: 201);
    }

    /**
     * DELETE /v1/commute-demands/{demand} — stops it looking for matches.
     *
     * Cancelled, not deleted: the row is why a notification was sent, and erasing
     * it would leave notifications pointing at nothing.
     */
    /**
     * PATCH /v1/commute-demands/{demand} — edit a saved ride request, or pause / resume it
     * (Feature 03 S-4, BOOK-06, decision C12).
     *
     * `{ "paused": true }` alone pauses it; the whole request again replaces it. A cancelled one is
     * gone from her point of view, so it answers 404 like one that never existed.
     */
    #[ApiErrors(ErrorCode::NotFound, ErrorCode::ValidationFailed)]
    public function update(UpdateCommuteDemandRequest $request, string $demand, SaveCommuteDemandAction $action): JsonResponse
    {
        $owned = $this->owned($request, $demand);

        if ($owned->status === CommuteDemandStatus::Cancelled) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $updated = $action->update(
            $owned,
            $request->replacesCriteria() ? $request->criteria() : null,
            $request->replacesCriteria() ? $request->places() : null,
            $request->has('paused') ? $request->boolean('paused') : null,
        );

        return ApiResponse::success(new CommuteDemandResource($updated->load(CommuteDemandResource::relations())));
    }

    #[ApiErrors(ErrorCode::NotFound)]
    public function destroy(Request $request, string $demand, SaveCommuteDemandAction $action): JsonResponse
    {
        $action->cancel($this->owned($request, $demand));

        return ApiResponse::success(['cancelled' => true]);
    }

    /**
     * GET /v1/matches — commutes the platform found for the caller's saved
     * requests since they last looked.
     *
     * `?demandId=` narrows it to one saved request: the screen behind a demand's `matchCount`.
     * A demand that is not hers is not an error, it simply matches nothing.
     */
    public function matches(Request $request): JsonResponse
    {
        /*
         * Paged: one row per matching commute per saved demand, written by a background
         * job every time somebody publishes on the corridor. A passenger who saved a
         * request on a busy route collects these faster than any other list in the API.
         */
        $notifications = MatchNotification::query()
            ->whereIn('commute_demand_id', CommuteDemand::query()
                ->where('passenger_user_id', $request->user()->id)
                ->select('id'))
            /*
             * The route, the departure, and since DISCOVER-11 everything a search result carries —
             * the upcoming days, the driver's `person`, the rules. See MatchNotificationResource for
             * why a notification without them names no commute in particular.
             */
            ->when($request->query('demandId'), fn ($query, $demandId) => $query->where('commute_demand_id', (string) $demandId))
            ->with(MatchNotificationResource::relations())
            ->latest('created_at')
            ->orderByDesc('id')
            ->paginate(ApiResponse::perPage($request));

        return ApiResponse::paginated(
            $notifications,
            // The page's own standing (myStatus, overlapsBooking) in two queries, not two per row.
            MatchNotificationResource::page($notifications->items(), $request->user()),
        );
    }

    /**
     * Scoped to the caller's own demand. 404 for anyone else's — a 403 would
     * confirm the id exists, and for a table this private even that is too much.
     */
    private function owned(Request $request, string $demandId): CommuteDemand
    {
        return CommuteDemand::query()
            ->where('passenger_user_id', $request->user()->id)
            ->whereKey($demandId)
            ->first()
            ?? throw DomainException::of(ErrorCode::NotFound);
    }
}
