<?php

namespace App\Domains\Support\Events;

use App\Domains\Outbox\Support\Outbox;
use App\Domains\Support\Models\SupportMessage;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class SupportMessageSent implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public string $recipientId, public SupportMessage $message) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel(Outbox::userChannel($this->recipientId));
    }

    public function broadcastAs(): string
    {
        return 'support.message';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'id' => $this->message->id,
            'type' => $this->broadcastAs(),
            'occurredAt' => $this->message->created_at->toIso8601String(),
            'payload' => ['conversationId' => (string) $this->message->support_conversation_id, 'messageId' => (string) $this->message->id],
        ];
    }
}
