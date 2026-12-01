<?php

namespace App\Http\Controllers\Api\V1\Notification;

use App\Domains\Notification\Actions\UpdateNotificationPreferencesAction;
use App\Domains\Notification\Enums\NotificationChannel;
use App\Domains\Notification\Enums\NotificationGroup;
use App\Domains\Notification\Models\Notification;
use App\Domains\Notification\Support\NotificationPreferences;
use App\Domains\Shared\Support\ErrorCode;
use App\Http\Controllers\Controller;
use App\Http\OpenApi\ApiErrors;
use App\Http\Requests\Notification\DeleteNotificationsRequest;
use App\Http\Requests\Notification\MarkNotificationsReadRequest;
use App\Http\Requests\Notification\UpdateNotificationPreferencesRequest;
use App\Http\Resources\NotificationResource;
use App\Http\Responses\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The member's notification inbox and switches (Chapter 11, screen 22).
 *
 * In the `signed-in` tier, not `active`, deliberately: a member whose account was just put on
 * hold must still be able to read the notice that says so.
 */
final class NotificationController extends Controller
{
    /**
     * GET /v1/notifications — the inbox, newest first, with the unread count in `meta`.
     */
    public function index(Request $request): JsonResponse
    {
        $page = $this->inbox($request)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(ApiResponse::perPage($request));

        return ApiResponse::paginated(
            $page,
            NotificationResource::page($page->items(), $request->user()),
            ['unreadCount' => $this->unreadCount($request)],
        );
    }

    /**
     * PATCH /v1/notifications/read — mark some, or all, as read; with `read: false`, as unread.
     * Returns the new unread count.
     */
    public function markRead(MarkNotificationsReadRequest $request): JsonResponse
    {
        $read = $request->validated('read') ?? true;

        $this->inbox($request)
            ->when($read, fn (Builder $query) => $query->whereNull('read_at'), fn (Builder $query) => $query->whereNotNull('read_at'))
            ->when(! $request->boolean('all'), fn (Builder $query) => $query->whereIn('id', $request->validated('ids', [])))
            ->update(['read_at' => $read ? now() : null]);

        return ApiResponse::success(['unreadCount' => $this->unreadCount($request)]);
    }

    /**
     * DELETE /v1/notifications — remove some, or all, from the inbox. Ids that are not the
     * caller's are ignored. Returns the new unread count.
     */
    public function destroy(DeleteNotificationsRequest $request): JsonResponse
    {
        $this->inbox($request)
            ->when(! $request->boolean('all'), fn (Builder $query) => $query->whereIn('id', $request->validated('ids', [])))
            ->update(['dismissed_at' => now()]);

        return ApiResponse::success(['unreadCount' => $this->unreadCount($request)]);
    }

    public function preferences(Request $request): JsonResponse
    {
        $enabled = NotificationPreferences::all($request->user());
        $sections = [];

        foreach (['passenger' => NotificationGroup::PASSENGER, 'driver' => NotificationGroup::DRIVER] as $role => $groups) {
            $rows = [];

            foreach ($groups as $group) {
                $rows[] = [
                    'key' => $group->value,
                    'section' => [
                        'key' => $group->section($role),
                        'title' => (string) __("notification_groups.subsections.{$group->section($role)}"),
                    ],
                    'label' => (string) __("notification_groups.groups.{$group->value}.label"),
                    'description' => (string) __("notification_groups.groups.{$group->value}.description"),
                    'locked' => $group->isLocked(),
                    'enabled' => $enabled[$group->value],
                ];
            }

            $sections[] = [
                'role' => $role,
                'title' => (string) __("notification_groups.sections.{$role}"),
                'groups' => $rows,
            ];
        }

        return ApiResponse::success(['sections' => $sections]);
    }

    #[ApiErrors(ErrorCode::NotificationGroupLocked)]
    public function updatePreferences(UpdateNotificationPreferencesRequest $request, UpdateNotificationPreferencesAction $action): JsonResponse
    {
        $action->execute($request->user(), $request->groups());

        return $this->preferences($request);
    }

    /**
     * @return Builder<Notification>
     */
    private function inbox(Request $request): Builder
    {
        // In-app rows only: push rows are the delivery log, one per phone, not inbox items.
        return Notification::query()
            ->where('user_id', $request->user()->id)
            ->where('channel', NotificationChannel::InApp->value)
            ->whereNull('dismissed_at');
    }

    private function unreadCount(Request $request): int
    {
        return $this->inbox($request)->whereNull('read_at')->count();
    }
}
