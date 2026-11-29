<?php

namespace App\Http\Controllers\Api\V1\Support;

use App\Domains\Admin\Models\PlatformSetting;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Support\Actions\SupportChatAction;
use App\Domains\Support\Models\SupportMessage;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Support\SendSupportMessageRequest;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SupportConversationController extends Controller
{
    public function show(Request $request, SupportChatAction $chat): JsonResponse
    {
        $conversation = $chat->conversationFor($request->user());

        return ApiResponse::success([
            'id' => (string) $conversation->id,
            'expectedReplyMinutes' => (int) PlatformSetting::value('support.expected_reply_minutes', config('rafeeq.support.expected_reply_minutes')),
            'unreadCount' => $conversation->messages()->where('author', SupportMessage::STAFF)->whereNull('read_at')->count(),
            'lastMessageAt' => $conversation->last_message_at?->toIso8601String(),
        ]);
    }

    public function messages(Request $request, SupportChatAction $chat): JsonResponse
    {
        $conversation = $chat->conversationFor($request->user());
        $page = $conversation->messages()->orderByDesc('created_at')->orderByDesc('id')->cursorPaginate(ApiResponse::perPage($request));
        $chat->markRead($request->user());
        $items = [];

        foreach ($page->items() as $message) {
            $items[] = self::message($message);
        }

        return ApiResponse::success($items, meta: ['nextCursor' => $page->nextCursor()?->encode()]);
    }

    #[ApiErrors(ErrorCode::ValidationFailed)]
    public function send(SendSupportMessageRequest $request, SupportChatAction $chat): JsonResponse
    {
        $message = $chat->fromMember($request->user(), $request->validated('body'), $request->file('image'), $request->validated('context'));

        return ApiResponse::success(self::message($message), status: 201);
    }

    /**
     * @return array{id: string, mine: bool, body: string|null, hasImage: bool, context: string|null, readAt: string|null, sentAt: string}
     */
    private static function message(SupportMessage $message): array
    {
        return [
            'id' => (string) $message->id,
            'mine' => $message->author === SupportMessage::MEMBER,
            'body' => $message->body,
            'hasImage' => $message->image_path !== null,
            'context' => $message->context,
            'readAt' => $message->read_at?->toIso8601String(),
            'sentAt' => $message->created_at->toIso8601String(),
        ];
    }
}
