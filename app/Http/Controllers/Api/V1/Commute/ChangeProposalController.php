<?php

namespace App\Http\Controllers\Api\V1\Commute;

use App\Domains\Commute\Actions\ProposeCommuteChangeAction;
use App\Domains\Commute\Actions\RespondToChangeProposalAction;
use App\Domains\Commute\Enums\ChangeProposalStatus;
use App\Domains\Commute\Enums\ChangeRiderResponse;
use App\Domains\Commute\Models\ChangeProposal;
use App\Domains\Commute\Models\ChangeProposalRider;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Commute\ProposeCommuteChangeRequest;
use App\Http\Requests\Commute\RespondToChangeProposalRequest;
use App\Http\Resources\ChangeProposalResource;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ChangeProposalController extends Controller
{
    #[ApiErrors(
        ErrorCode::ChangeTooSoon,
        ErrorCode::CommuteNotEditable,
        ErrorCode::CommuteScheduleOverlap,
        ErrorCode::CommuteRouteInvalid,
        ErrorCode::NotFound,
    )]
    public function preview(ProposeCommuteChangeRequest $request, string $commute, ProposeCommuteChangeAction $action): JsonResponse
    {
        return ApiResponse::success($action->preview($this->myCommute($request, $commute), $request->validated()));
    }

    #[ApiErrors(
        ErrorCode::ChangeTooSoon,
        ErrorCode::ChangeProposalAlreadyOpen,
        ErrorCode::CommuteNotEditable,
        ErrorCode::CommuteScheduleOverlap,
        ErrorCode::CommuteRouteInvalid,
        ErrorCode::NotFound,
    )]
    public function store(ProposeCommuteChangeRequest $request, string $commute, ProposeCommuteChangeAction $action): JsonResponse
    {
        $proposal = $action->propose($this->myCommute($request, $commute), $request->validated());

        return ApiResponse::success(ChangeProposalResource::forDriver([$proposal->load('riders.passenger')])[0], status: 201);
    }

    public function index(Request $request): JsonResponse
    {
        $mine = CommuteOffer::query()->where('driver_profile_id', $request->user()->id)->select('id');

        $proposals = ChangeProposal::query()
            ->where(fn ($query) => $query->whereIn('commute_offer_id', $mine)->orWhereIn('linked_commute_offer_id', $mine))
            ->when($request->filled('commuteId'), fn ($query) => $query->where(fn ($query) => $query
                ->where('commute_offer_id', $request->string('commuteId')->value())
                ->orWhere('linked_commute_offer_id', $request->string('commuteId')->value())))
            ->with(['riders.passenger', 'commuteOffer'])
            ->latest('created_at')
            ->orderByDesc('id')
            ->paginate(ApiResponse::perPage($request));

        return ApiResponse::paginated($proposals, ChangeProposalResource::forDriver($proposals->items()));
    }

    #[ApiErrors(ErrorCode::ChangeProposalNotLive, ErrorCode::NotFound)]
    public function destroy(Request $request, string $proposal, ProposeCommuteChangeAction $action): JsonResponse
    {
        $withdrawn = $action->withdraw($this->myProposal($request, $proposal));

        return ApiResponse::success(ChangeProposalResource::forDriver([$withdrawn->load('riders.passenger')])[0]);
    }

    public function mine(Request $request): JsonResponse
    {
        $rows = ChangeProposalRider::query()
            ->where('passenger_user_id', $request->user()->id)
            ->whereIn('change_proposal_id', ChangeProposal::query()->where('status', ChangeProposalStatus::Pending->value)->select('id'))
            ->with('changeProposal.commuteOffer')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $items = [];

        foreach ($rows as $row) {
            $items[] = ChangeProposalResource::forPassenger($row->changeProposal, $row);
        }

        return ApiResponse::success($items);
    }

    #[ApiErrors(ErrorCode::NotFound)]
    public function show(Request $request, string $proposal): JsonResponse
    {
        $row = $this->myRow($request, $proposal);

        return ApiResponse::success(ChangeProposalResource::forPassenger($row->changeProposal, $row));
    }

    #[ApiErrors(ErrorCode::ChangeProposalNotLive, ErrorCode::NotFound)]
    public function respond(RespondToChangeProposalRequest $request, string $proposal, RespondToChangeProposalAction $action): JsonResponse
    {
        $row = $action->respond($this->myRow($request, $proposal), ChangeRiderResponse::from((string) $request->validated('response')));

        return ApiResponse::success(ChangeProposalResource::forPassenger($row->changeProposal()->firstOrFail(), $row));
    }

    private function myRow(Request $request, string $proposalId): ChangeProposalRider
    {
        return ChangeProposalRider::query()
            ->where('change_proposal_id', $proposalId)
            ->where('passenger_user_id', $request->user()->id)
            ->with('changeProposal.commuteOffer')
            ->first()
            ?? throw DomainException::of(ErrorCode::NotFound);
    }

    private function myCommute(Request $request, string $commuteId): CommuteOffer
    {
        return CommuteOffer::query()
            ->whereKey($commuteId)
            ->where('driver_profile_id', $request->user()->id)
            ->first()
            ?? throw DomainException::of(ErrorCode::NotFound);
    }

    private function myProposal(Request $request, string $proposalId): ChangeProposal
    {
        return ChangeProposal::query()
            ->whereKey($proposalId)
            ->whereIn('commute_offer_id', CommuteOffer::query()->where('driver_profile_id', $request->user()->id)->select('id'))
            ->first()
            ?? throw DomainException::of(ErrorCode::NotFound);
    }
}
