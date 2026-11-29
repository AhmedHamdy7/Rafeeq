<?php

namespace App\Domains\SupportChat\Actions;

use App\Domains\Admin\Models\AdminUser;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\SupportChat\Enums\SupportConversationStatus;
use App\Domains\SupportChat\Enums\SupportSender;
use App\Domains\SupportChat\Events\SupportMessageSent;
use App\Domains\SupportChat\Models\SupportConversation;
use App\Domains\SupportChat\Models\SupportMessage;
use Illuminate\Support\Facades\DB;

/**
 * Staff answer, open and close support conversations (the dashboard's Support chat page).
 *
 * A reply reaches the member three ways: in the chat itself (GET /support/chat), live on her
 * socket (`support.message`), and as a `support_reply` push + inbox row for when the app is shut.
 * Replying also reads everything she wrote and takes the conversation if nobody has it.
 */
final class ReplyToSupportChatAction
{
    public function reply(SupportConversation $conversation, AdminUser $admin, string $body): SupportMessage
    {
        $message = DB::transaction(function () use ($conversation, $admin, $body): SupportMessage {
            $this->markReadByStaff($conversation);

            $message = $conversation->messages()->create([
                'sender' => SupportSender::Staff,
                'admin_id' => $admin->id,
                'body' => $body,
            ]);

            $conversation->forceFill([
                'status' => SupportConversationStatus::Open,
                'closed_at' => null,
                'closed_by' => null,
                'assigned_admin_id' => $conversation->assigned_admin_id ?? $admin->id,
                'last_message_at' => $message->created_at,
            ])->save();

            if ($conversation->user !== null) {
                Notifier::send($conversation->user, NotificationType::SupportReply, params: [
                    'name' => strtok((string) $admin->name, ' ') ?: 'YuGo',
                ], data: ['conversationId' => $conversation->id], dedupeKey: "support_reply:{$message->id}");
            }

            return $message;
        });

        $message->setRelation('admin', $admin);
        SupportMessageSent::dispatch($conversation->user_id, $message);

        return $message;
    }

    /** Everything the member wrote is read; the unread badge clears. */
    public function markReadByStaff(SupportConversation $conversation): void
    {
        $conversation->messages()
            ->where('sender', SupportSender::Member->value)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        $conversation->forceFill(['staff_unread_since' => null])->save();
    }

    public function close(SupportConversation $conversation, AdminUser $admin): void
    {
        $this->markReadByStaff($conversation);

        $conversation->forceFill([
            'status' => SupportConversationStatus::Closed,
            'closed_at' => now(),
            'closed_by' => $admin->id,
        ])->save();
    }

    public function assignTo(SupportConversation $conversation, ?AdminUser $admin): void
    {
        $conversation->forceFill(['assigned_admin_id' => $admin?->id])->save();
    }
}
