<?php

namespace App\Http\Resources;

use App\Domains\SupportChat\Enums\SupportSender;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One message in the member's support chat, from the member's side.
 *
 * 🔒 Staff appear by first name only ("Mona from YuGo support"), never surname or email.
 */
final class SupportMessageResource extends JsonResource
{
    public function toArray(?Request $request = null): array
    {
        $sender = $this->sender;

        return [
            'id' => $this->id,
            // `member` (hers) · `staff` · `system` (the out-of-hours auto-reply).
            'sender' => $sender->value,
            'mine' => $sender === SupportSender::Member,
            'staffName' => $sender === SupportSender::Staff
                ? (strtok((string) $this->admin?->name, ' ') ?: null)
                : null,
            'body' => $this->body,
            'hasImage' => $this->image_path !== null,
            'context' => $this->context,
            // Her messages: when staff read them. Staff messages: when she read them.
            'readAt' => $this->read_at?->toIso8601String(),
            'sentAt' => $this->created_at->toIso8601String(),
        ];
    }
}
