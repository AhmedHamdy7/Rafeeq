<?php

namespace App\Domains\SupportChat\Models;

use App\Domains\Admin\Models\AdminUser;
use App\Domains\Identity\Models\User;
use App\Domains\SupportChat\Enums\SupportConversationStatus;
use Database\Factories\SupportConversationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A member's conversation with support. One open at a time per member; the next message after
 * it is closed starts a new one, so a closed thread stays as it was.
 */
#[Fillable(['user_id', 'status'])]
class SupportConversation extends Model
{
    /** @use HasFactory<SupportConversationFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'status' => SupportConversationStatus::class,
            'last_message_at' => 'datetime',
            'staff_unread_since' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'assigned_admin_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(SupportMessage::class, 'conversation_id');
    }

    /** The newest message, for the preview line in the dashboard's list. */
    public function latestMessage(): HasOne
    {
        return $this->hasOne(SupportMessage::class, 'conversation_id')->latestOfMany('created_at');
    }

    public function isOpen(): bool
    {
        return $this->status === SupportConversationStatus::Open;
    }
}
