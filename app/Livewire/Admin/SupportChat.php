<?php

namespace App\Livewire\Admin;

use App\Domains\Admin\Enums\AdminPermission;
use App\Domains\Admin\Models\AdminUser;
use App\Domains\Admin\Support\AdminActionLog;
use App\Domains\SupportChat\Actions\ReplyToSupportChatAction;
use App\Domains\SupportChat\Enums\SupportConversationStatus;
use App\Domains\SupportChat\Models\SupportCannedReply;
use App\Domains\SupportChat\Models\SupportConversation;
use App\Domains\SupportChat\Support\SupportHours;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * SUPPORT CHAT: members write from the app, staff answer here.
 *
 * Conversations on one side (open / waiting for us / mine / closed, and a name search), the
 * open conversation on the other with a reply box and saved replies. The page refreshes itself
 * every few seconds, so a new message appears without reloading.
 *
 * `ticket.view` reads; `ticket.resolve` replies, closes and manages saved replies — the same
 * split as support cases.
 */
#[Layout('components.layouts.admin')]
class SupportChat extends Component
{
    use WithPagination;

    public const array FILTERS = ['waiting', 'open', 'mine', 'closed'];

    #[Url(as: 'show', except: 'waiting')]
    public string $filter = 'waiting';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'c', except: '')]
    public string $selected = '';

    public string $reply = '';

    public string $cannedTitle = '';

    public string $cannedBody = '';

    public bool $managingCanned = false;

    public function mount(): void
    {
        $this->authorizeTo(AdminPermission::TicketView);
    }

    public function updatedFilter(): void
    {
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function select(string $id, ReplyToSupportChatAction $chat): void
    {
        $this->authorizeTo(AdminPermission::TicketView);

        $conversation = SupportConversation::query()->findOrFail($id);
        $this->selected = $conversation->id;
        $this->reply = '';
        $this->resetValidation();

        // Opening it is reading it — but only for somebody who can answer it.
        if ($this->may(AdminPermission::TicketResolve)) {
            $chat->markReadByStaff($conversation);
        }
    }

    public function send(ReplyToSupportChatAction $chat): void
    {
        $this->authorizeTo(AdminPermission::TicketResolve);

        $this->validate(['reply' => ['required', 'string', 'max:2000']], attributes: ['reply' => __('admin/support_chat.reply')]);

        $conversation = $this->current();
        $chat->reply($conversation, $this->admin(), trim($this->reply));
        AdminActionLog::record($this->admin(), 'support.reply', $conversation);

        $this->reply = '';
    }

    public function close(ReplyToSupportChatAction $chat): void
    {
        $this->authorizeTo(AdminPermission::TicketResolve);

        $chat->close($this->current(), $this->admin());
        session()->flash('status', __('admin/support_chat.closed_done'));
    }

    public function takeIt(ReplyToSupportChatAction $chat): void
    {
        $this->authorizeTo(AdminPermission::TicketResolve);

        $chat->assignTo($this->current(), $this->admin());
    }

    public function useCanned(string $id): void
    {
        $this->authorizeTo(AdminPermission::TicketResolve);

        $canned = SupportCannedReply::query()->findOrFail($id);
        $this->reply = trim($this->reply === '' ? $canned->body : $this->reply."\n".$canned->body);
    }

    public function saveCanned(): void
    {
        $this->authorizeTo(AdminPermission::TicketResolve);

        $this->validate([
            'cannedTitle' => ['required', 'string', 'max:80'],
            'cannedBody' => ['required', 'string', 'max:2000'],
        ], attributes: [
            'cannedTitle' => __('admin/support_chat.canned_title'),
            'cannedBody' => __('admin/support_chat.canned_body'),
        ]);

        SupportCannedReply::query()->create([
            'title' => trim($this->cannedTitle),
            'body' => trim($this->cannedBody),
            'created_by' => $this->admin()->id,
        ]);

        $this->reset('cannedTitle', 'cannedBody');
    }

    public function deleteCanned(string $id): void
    {
        $this->authorizeTo(AdminPermission::TicketResolve);

        SupportCannedReply::query()->whereKey($id)->delete();
    }

    private function current(): SupportConversation
    {
        return SupportConversation::query()->with('user')->findOrFail($this->selected);
    }

    private function admin(): AdminUser
    {
        /** @var AdminUser */
        return Auth::guard('admin')->user();
    }

    private function may(AdminPermission $permission): bool
    {
        return Auth::guard('admin')->user()?->can($permission->value) === true;
    }

    private function authorizeTo(AdminPermission $permission): void
    {
        abort_unless($this->may($permission), 403);
    }

    public function render()
    {
        $filter = in_array($this->filter, self::FILTERS, true) ? $this->filter : 'waiting';
        $search = trim($this->search);

        $conversations = SupportConversation::query()
            ->with(['user:id,full_name', 'assignee:id,name', 'latestMessage'])
            ->withCount(['messages as unread_count' => fn (Builder $q) => $q->where('sender', 'member')->whereNull('read_at')])
            ->when($filter === 'waiting', fn (Builder $q) => $q->where('status', SupportConversationStatus::Open->value)->whereNotNull('staff_unread_since'))
            ->when($filter === 'open', fn (Builder $q) => $q->where('status', SupportConversationStatus::Open->value))
            ->when($filter === 'mine', fn (Builder $q) => $q->where('status', SupportConversationStatus::Open->value)->where('assigned_admin_id', $this->admin()->id))
            ->when($filter === 'closed', fn (Builder $q) => $q->where('status', SupportConversationStatus::Closed->value))
            ->when($search !== '', fn (Builder $q) => $q->whereHas('user', fn (Builder $u) => $u->where('full_name', 'like', '%'.$search.'%')))
            // Waiting longest first while waiting; otherwise the latest activity first.
            ->when($filter === 'waiting', fn (Builder $q) => $q->orderBy('staff_unread_since'), fn (Builder $q) => $q->orderByDesc('last_message_at'))
            ->orderBy('id')
            ->paginate(25);

        $current = $this->selected === '' ? null : SupportConversation::query()->with(['user', 'assignee'])->find($this->selected);

        return view('livewire.admin.support-chat', [
            'conversations' => $conversations,
            'current' => $current,
            'messages' => $current?->messages()->with('admin:id,name')->latest('created_at')->latest('id')->limit(100)->get()->reverse()->values() ?? collect(),
            'canned' => SupportCannedReply::query()->orderBy('title')->get(),
            'counts' => [
                'waiting' => SupportConversation::query()->where('status', SupportConversationStatus::Open->value)->whereNotNull('staff_unread_since')->count(),
                'open' => SupportConversation::query()->where('status', SupportConversationStatus::Open->value)->count(),
            ],
            'mayReply' => $this->may(AdminPermission::TicketResolve),
            'mayOpenMember' => $this->may(AdminPermission::MemberView),
            'hours' => SupportHours::availability(),
            'activeFilter' => $filter,
        ])->title(__('admin/support_chat.title'));
    }
}
