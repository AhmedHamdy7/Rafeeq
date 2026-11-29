<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Shared\Support\ErrorCode;
use App\Domains\SupportChat\Actions\SendSupportMessageAction;
use App\Domains\SupportChat\Enums\SupportConversationStatus;
use App\Domains\SupportChat\Enums\SupportSender;
use App\Domains\SupportChat\Models\SupportConversation;
use App\Domains\SupportChat\Models\SupportMessage;
use App\Domains\SupportChat\Support\SupportHours;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Resources\SupportMessageResource;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The member's side of the support chat.
 *
 * One conversation at a time: GET returns the open one, or the most recent closed one as
 * history; the next message after a close starts a fresh conversation.
 */
final class SupportChatController extends Controller
{
    private const int PAGE = 30;

    /**
     * GET /v1/support/chat?before={messageId} — her conversation, newest 30 messages (oldest
     * first), and whether someone is answering right now. `before` pages back through history.
     */
    #[ApiErrors(ErrorCode::ValidationFailed)]
    public function show(Request $request): JsonResponse
    {
        $data = $request->validate(['before' => ['nullable', 'string', 'size:26']]);

        $conversation = SupportConversation::query()
            ->where('user_id', $request->user()->id)
            ->orderByRaw('status = ? desc', [SupportConversationStatus::Open->value])
            ->latest('last_message_at')
            ->first();

        $messages = collect();
        $hasMore = false;

        if ($conversation !== null) {
            $query = $conversation->messages()->with('admin')->latest('created_at')->latest('id');

            if (! empty($data['before'])) {
                $anchor = $conversation->messages()->whereKey($data['before'])->first();
                $query->when($anchor, fn ($q) => $q->where('created_at', '<=', $anchor->created_at)->whereKeyNot($anchor->id));
            }

            $page = $query->limit(self::PAGE + 1)->get();
            $hasMore = $page->count() > self::PAGE;
            $messages = $page->take(self::PAGE)->reverse()->values();
        }

        return ApiResponse::success([
            'conversation' => $conversation === null ? null : [
                'id' => $conversation->id,
                // `open`, or `closed` (staff ended it; writing again opens a new one).
                'status' => $conversation->status->value,
                'closedAt' => $conversation->closed_at?->toIso8601String(),
                'unread' => $conversation->messages()
                    ->where('sender', '!=', SupportSender::Member->value)
                    ->whereNull('read_at')
                    ->count(),
            ],
            'messages' => SupportMessageResource::collection($messages),
            'hasMore' => $hasMore,
            'availability' => SupportHours::availability(),
            'expectedReplyMinutes' => SupportHours::expectedReplyMinutes(),
        ]);
    }

    /**
     * POST /v1/support/chat/messages {body?, image?, context?} — 201 with the message as stored. Outside support
     * hours a `system` auto-reply follows, once per quiet spell, on the socket and in GET.
     */
    #[ApiErrors(ErrorCode::ValidationFailed, ErrorCode::TooManyRequests)]
    public function send(Request $request, SendSupportMessageAction $action): JsonResponse
    {
        // Input is trimmed and blank becomes null before this runs, so `required` refuses spaces.
        $data = $request->validate([
            'body' => ['required_without:image', 'nullable', 'string', 'max:2000'],
            'image' => ['sometimes', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:8192'],
            'context' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);

        $message = $action->execute($request->user(), $data['body'] ?? null, $request->file('image'), $data['context'] ?? null);

        return ApiResponse::success(new SupportMessageResource($message), status: 201);
    }

    /**
     * POST /v1/support/chat/read — she has seen everything staff (and the auto-reply) wrote.
     */
    public function read(Request $request): JsonResponse
    {
        $conversationIds = SupportConversation::query()->where('user_id', $request->user()->id)->pluck('id');

        $read = SupportMessage::query()
            ->whereIn('conversation_id', $conversationIds)
            ->where('sender', '!=', SupportSender::Member->value)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return ApiResponse::success(['read' => $read]);
    }
}
