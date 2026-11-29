<?php

namespace App\Domains\Support\Actions;

use App\Domains\Admin\Models\AdminUser;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Support\Events\SupportMessageSent;
use App\Domains\Support\Models\SupportConversation;
use App\Domains\Support\Models\SupportMessage;
use App\Domains\Verification\Support\DocumentStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class SupportChatAction
{
    public function __construct(private DocumentStorage $storage) {}

    public function conversationFor(User $user): SupportConversation
    {
        return SupportConversation::query()->firstOrCreate(['user_id' => $user->id]);
    }

    public function fromMember(User $user, ?string $body, ?UploadedFile $image, ?string $context): SupportMessage
    {
        $path = null;

        if ($image !== null) {
            $path = sprintf('support/%s/%s.jpg', $user->id, Str::ulid());
            $this->storage->disk()->put($path, (string) (self::jpeg((string) $image->get()) ?? $image->get()));
        }

        return DB::transaction(function () use ($user, $body, $path, $context): SupportMessage {
            $conversation = $this->conversationFor($user);
            $message = $conversation->messages()->create([
                'author' => SupportMessage::MEMBER,
                'body' => $body,
                'image_path' => $path,
                'context' => $context,
            ]);
            $conversation->forceFill(['last_message_at' => now(), 'staff_read_at' => null])->save();

            return $message;
        });
    }

    public function fromStaff(SupportConversation $conversation, AdminUser $admin, string $body): SupportMessage
    {
        return DB::transaction(function () use ($conversation, $admin, $body): SupportMessage {
            $message = $conversation->messages()->create([
                'author' => SupportMessage::STAFF,
                'admin_user_id' => $admin->id,
                'body' => $body,
            ]);
            $conversation->forceFill(['last_message_at' => now(), 'staff_read_at' => now()])->save();
            $member = $conversation->user;

            if ($member !== null) {
                Notifier::send($member, NotificationType::SupportReply, data: ['conversationId' => (string) $conversation->id], dedupeKey: "support_reply:{$message->id}");
                SupportMessageSent::dispatch((string) $member->id, $message);
            }

            return $message;
        });
    }

    public function markRead(User $user): void
    {
        SupportMessage::query()
            ->whereIn('support_conversation_id', SupportConversation::query()->where('user_id', $user->id)->select('id'))
            ->where('author', SupportMessage::STAFF)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }

    private static function jpeg(string $contents): ?string
    {
        $source = @imagecreatefromstring($contents);

        if ($source === false) {
            return null;
        }

        ob_start();
        imagejpeg($source, null, 85);
        imagedestroy($source);

        return (string) ob_get_clean();
    }
}
