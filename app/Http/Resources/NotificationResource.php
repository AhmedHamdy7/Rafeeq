<?php

namespace App\Http\Resources;

use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Models\Notification;
use App\Domains\Notification\Support\NotificationTargets;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Notification
 */
final class NotificationResource extends JsonResource
{
    /** @var array{kind: string, id: string, card: array<string, mixed>|null}|null */
    private ?array $target = null;

    private bool $resolved = false;

    /**
     * @param  list<Notification>  $rows
     */
    public static function page(array $rows, User $viewer): AnonymousResourceCollection
    {
        $targets = NotificationTargets::for($rows, $viewer);
        $items = [];

        foreach ($rows as $row) {
            $item = new self($row);
            $item->target = $targets[(string) $row->id] ?? null;
            $item->resolved = true;
            $items[] = $item;
        }

        return new AnonymousResourceCollection($items, self::class);
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'category' => $this->category->value,
            'group' => $this->groupKey(),
            'title' => $this->title,
            'body' => $this->body,
            'data' => (object) ($this->data ?? []),
            'target' => $this->target(),
            'isRead' => $this->read_at !== null,
            'readAt' => $this->read_at?->toIso8601String(),
            'createdAt' => $this->created_at->toIso8601String(),
        ];
    }

    private function groupKey(): ?string
    {
        return NotificationType::tryFrom((string) $this->type)?->group()->value;
    }

    /**
     * @return array{kind: string, id: string, card: array{tag: string, reason: string, steps: list<string>, stepIndex: int, stepLabel: string|null, priority: int, updatedAt: string|null}|null}|null
     */
    private function target(): ?array
    {
        if (! $this->resolved) {
            $viewer = request()->user();
            $this->target = $viewer instanceof User ? (NotificationTargets::for([$this->resource], $viewer)[(string) $this->id] ?? null) : null;
            $this->resolved = true;
        }

        return $this->target;
    }
}
