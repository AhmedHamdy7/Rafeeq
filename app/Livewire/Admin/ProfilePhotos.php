<?php

namespace App\Livewire\Admin;

use App\Domains\Admin\Enums\AdminPermission;
use App\Domains\Admin\Support\AdminActionLog;
use App\Domains\Identity\Actions\ProfilePhotoAction;
use App\Domains\Identity\Enums\PhotoStatus;
use App\Domains\Identity\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('components.layouts.admin')]
class ProfilePhotos extends Component
{
    use WithPagination;

    public ?string $rejectingId = null;

    public string $reason = '';

    public function mount(): void
    {
        $this->authorizeTo(AdminPermission::VerificationView);
    }

    public function approve(string $userId, ProfilePhotoAction $action): void
    {
        $this->authorizeTo(AdminPermission::VerificationDecide);

        $member = $this->waiting($userId);
        $action->approve($member);
        AdminActionLog::record(Auth::guard('admin')->user(), 'member.approve_photo', $member, before: ['photo_status' => 'pending'], after: ['photo_status' => 'approved']);

        session()->flash('status', __('admin.profile_photos.approved', ['name' => $member->full_name]));
    }

    public function openRejection(string $userId): void
    {
        $this->authorizeTo(AdminPermission::VerificationDecide);

        $this->rejectingId = $userId;
        $this->reason = '';
        $this->resetErrorBag();
    }

    public function reject(ProfilePhotoAction $action): void
    {
        $this->authorizeTo(AdminPermission::VerificationDecide);

        $this->validate(['reason' => ['required', 'string', 'min:5', 'max:255']], attributes: ['reason' => __('admin.queue.reason')]);

        $member = $this->waiting((string) $this->rejectingId);
        $action->reject($member, $this->reason);
        AdminActionLog::record(Auth::guard('admin')->user(), 'member.reject_photo', $member, before: ['photo_status' => 'pending'], after: ['photo_status' => 'rejected'], reason: $this->reason);

        $this->rejectingId = null;
        $this->reason = '';
        session()->flash('status', __('admin.profile_photos.rejected', ['name' => $member->full_name]));
    }

    private function waiting(string $userId): User
    {
        $member = $this->queue()->whereKey($userId)->first();

        abort_if($member === null, 404);

        return $member;
    }

    /**
     * @return Builder<User>
     */
    private function queue(): Builder
    {
        return User::query()
            ->where('photo_status', PhotoStatus::Pending->value)
            ->whereNotNull('photo_path')
            ->with('driverProfile');
    }

    private function authorizeTo(AdminPermission $permission): void
    {
        abort_unless(Auth::guard('admin')->user()?->can($permission->value) === true, 403);
    }

    public function render()
    {
        $admin = Auth::guard('admin')->user();

        /** @var LengthAwarePaginator<int, User> $members */
        $members = $this->queue()->orderBy('photo_submitted_at')->orderBy('id')->paginate(10);

        return view('livewire.admin.profile-photos', [
            'members' => $members,
            'mayDecide' => $admin?->can(AdminPermission::VerificationDecide->value) === true,
            'maySeePhotos' => $admin?->can(AdminPermission::VerificationViewDocument->value) === true,
        ]);
    }
}
