<?php

namespace App\Domains\SupportChat\Events;

use App\Domains\Outbox\Support\Outbox;
use App\Domains\SupportChat\Models\SupportMessage;
use App\Http\Resources\SupportMessageResource;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * `support.message` on `private-user.{userId}`: a staff reply (or the out-of-hours auto-reply)
 * arrived in the member's support chat. Same shape as one item of GET /support/chat `messages`.
 */
final class SupportMessageSent implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public string $userId, public SupportMessage $message) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel(Outbox::userChannel($this->userId));
    }

    public function broadcastAs(): string
    {
        return 'support.message';
    }

    public function broadcastWith(): array
    {
        return [
            'id' => $this->message->id,
            'type' => $this->broadcastAs(),
            'occurredAt' => $this->message->created_at->toIso8601String(),
            'payload' => [
                'conversationId' => $this->message->conversation_id,
                'message' => (new SupportMessageResource($this->message))->resolve(),
            ],
        ];
    }
}
