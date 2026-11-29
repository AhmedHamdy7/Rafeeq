<?php

namespace App\Livewire\Admin;

use App\Domains\Admin\Enums\AdminPermission;
use App\Domains\Admin\Support\AdminActionLog;
use App\Domains\Support\Actions\SupportChatAction;
use App\Domains\Support\Models\SupportConversation;
use App\Domains\Support\Models\SupportMessage;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('components.layouts.admin')]
class SupportChats extends Component
{
    use WithPagination;

    public const int THREAD = 50;

    #[Url(as: 'chat')]
    public ?string $openId = null;

    public string $reply = '';

    public function mount(): void
    {
        $this->authorizeTo(AdminPermission::TicketView);

        if ($this->openId !== null) {
            $this->open($this->openId);
        }
    }

    public function open(string $conversationId): void
    {
        $this->authorizeTo(AdminPermission::TicketView);

        $conversation = SupportConversation::query()->findOrFail($conversationId);
        $conversation->forceFill(['staff_read_at' => now()])->save();
        $this->openId = (string) $conversation->id;
        $this->reply = '';
        $this->resetErrorBag();
    }

    public function send(SupportChatAction $chat): void
    {
        $this->authorizeTo(AdminPermission::TicketResolve);

        $this->validate(['reply' => ['required', 'string', 'max:2000']], attributes: ['reply' => __('admin.support_chats.reply')]);

        $conversation = SupportConversation::query()->findOrFail((string) $this->openId);
        $admin = Auth::guard('admin')->user();
        $chat->fromStaff($conversation, $admin, trim($this->reply));
        AdminActionLog::record($admin, 'support.reply', $conversation);

        $this->reply = '';
        session()->flash('status', __('admin.support_chats.sent'));
    }

    private function authorizeTo(AdminPermission $permission): void
    {
        abort_unless(Auth::guard('admin')->user()?->can($permission->value) === true, 403);
    }

    public function render()
    {
        $admin = Auth::guard('admin')->user();

        /** @var LengthAwarePaginator<int, SupportConversation> $conversations */
        $conversations = SupportConversation::query()
            ->whereNotNull('last_message_at')
            ->with('user:id,full_name')
            ->orderByRaw('case when staff_read_at is null or staff_read_at < last_message_at then 0 else 1 end')
            ->orderByDesc('last_message_at')
            ->orderBy('id')
            ->paginate(20);

        $open = $this->openId === null ? null : SupportConversation::query()->with('user:id,full_name')->find($this->openId);

        /** @var Collection<int, SupportMessage> $messages */
        $messages = $open === null ? collect() : $open->messages()
            ->with('admin:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::THREAD)
            ->get()
            ->reverse()
            ->values();

        return view('livewire.admin.support-chats', [
            'conversations' => $conversations,
            'open' => $open,
            'messages' => $messages,
            'mayReply' => $admin?->can(AdminPermission::TicketResolve->value) === true,
        ]);
    }
}
