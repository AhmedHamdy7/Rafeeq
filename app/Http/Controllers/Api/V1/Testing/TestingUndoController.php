<?php

namespace App\Http\Controllers\Api\V1\Testing;

use App\Domains\Outbox\Jobs\PublishOutboxEvent;
use App\Domains\Outbox\Models\OutboxEvent;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\Support\TestAccounts;
use App\Domains\Undo\Models\UndoToken;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class TestingUndoController extends Controller
{
    #[ApiErrors(ErrorCode::NotFound, ErrorCode::ServiceUnavailable)]
    public function expire(Request $request, string $token): JsonResponse
    {
        $user = TestAccounts::assertAllowed($request->user());

        $undo = UndoToken::query()->where('token', $token)->where('user_id', $user->id)->first()
            ?? throw DomainException::of(ErrorCode::NotFound);

        $ids = $undo->outboxEventIds();

        DB::transaction(function () use ($undo, $ids): void {
            $undo->forceFill(['until' => now()->subSecond()])->save();

            if ($ids !== []) {
                OutboxEvent::query()->whereKey($ids)->whereNull('published_at')->update(['available_at' => now()->subSecond()]);
            }

            foreach ($ids as $id) {
                PublishOutboxEvent::dispatch($id)->onQueue((string) config('rafeeq.outbox.queue'))->afterCommit();
            }
        });

        return ApiResponse::success([
            'token' => $undo->token,
            'expired' => true,
            'released' => count($ids),
        ]);
    }
}
