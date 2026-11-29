<?php

namespace App\Domains\SupportChat\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\SupportChat\Enums\SupportConversationStatus;
use App\Domains\SupportChat\Enums\SupportSender;
use App\Domains\SupportChat\Events\SupportMessageSent;
use App\Domains\SupportChat\Models\SupportConversation;
use App\Domains\SupportChat\Models\SupportMessage;
use App\Domains\SupportChat\Support\SupportHours;
use App\Domains\SupportChat\Support\SupportImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * A member writes to support (POST /v1/support/chat/messages).
 *
 * Goes into her open conversation, or opens a new one when there is none (the last was closed).
 * Outside support hours the message is still taken, and the conversation gets ONE auto-reply
 * saying when someone will answer — one per quiet period, not one per message.
 */
final class SendSupportMessageAction
{
    /** A second auto-reply only after this long without one, so a burst of messages gets one. */
    private const int AWAY_REPLY_EVERY_HOURS = 8;

    public function __construct(private readonly SupportImage $images) {}

    public function execute(User $user, ?string $body, ?UploadedFile $image = null, ?string $context = null): SupportMessage
    {
        $path = $image === null ? null : $this->images->store($user, $image);

        return DB::transaction(function () use ($user, $body, $path, $context): SupportMessage {
            $conversation = SupportConversation::query()
                ->where('user_id', $user->id)
                ->where('status', SupportConversationStatus::Open->value)
                ->lockForUpdate()
                ->first()
                ?? SupportConversation::query()->create([
                    'user_id' => $user->id,
                    'status' => SupportConversationStatus::Open,
                ]);

            $message = $conversation->messages()->create([
                'sender' => SupportSender::Member,
                'body' => $body,
                'image_path' => $path,
                'context' => $context,
            ]);

            $conversation->forceFill([
                'last_message_at' => $message->created_at,
                // The badge counts from the OLDEST unread message, so it is kept, not moved.
                'staff_unread_since' => $conversation->staff_unread_since ?? $message->created_at,
            ])->save();

            if (! SupportHours::isOpen() && ! $this->recentlyAwayReplied($conversation)) {
                $away = $conversation->messages()->create([
                    'sender' => SupportSender::System,
                    'body' => __('support_chat.away', [
                        'opens' => sprintf('%02d:00', SupportHours::opensHour()),
                        'closes' => sprintf('%02d:00', SupportHours::closesHour() % 24),
                    ], $user->preferred_language ?: config('app.locale')),
                ]);

                SupportMessageSent::dispatch($user->id, $away);
            }

            return $message;
        });
    }

    private function recentlyAwayReplied(SupportConversation $conversation): bool
    {
        return $conversation->messages()
            ->where('sender', SupportSender::System->value)
            ->where('created_at', '>=', now()->subHours(self::AWAY_REPLY_EVERY_HOURS))
            ->exists();
    }
}
