<?php

namespace App\Http\Resources;

use App\Domains\Rating\Enums\RatingKind;
use App\Domains\Rating\Models\Rating;
use App\Domains\Rating\Support\ReviewDate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Rating
 */
final class PublicReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'direction' => $this->direction->value,
            'kind' => $this->kind?->value,
            'stars' => $this->stars,
            'comment' => $this->comment,
            'tags' => $this->whenLoaded('tags', fn () => $this->tagValues(), []),
            'reviewerFirstName' => $this->reviewerFirstName(),
            'createdAt' => $this->created_at->toIso8601String(),
            'relativeDate' => ReviewDate::relative($this->created_at),
            'canReport' => $this->canReport($request),
            'wasEdited' => $this->edited_at !== null,
            'reportedByMe' => $this->when(array_key_exists('reported_by_me', $this->resource->getAttributes()), fn () => (bool) $this->reported_by_me),
            'report' => $this->when($this->resource->relationLoaded('reports'), fn () => $this->myReport()),
        ];
    }

    private function reviewerFirstName(): ?string
    {
        $name = $this->reviewer?->public_first_name;

        return $name === null ? null : (string) $name;
    }

    private function canReport(Request $request): bool
    {
        $viewer = $request->user();

        if ($viewer === null || $viewer->getKey() !== $this->reviewed_user_id || $this->kind === RatingKind::CanceledBooking) {
            return false;
        }

        return ! (bool) ($this->resource->getAttributes()['reported_by_me'] ?? false);
    }

    /**
     * @return array{id: string, status: string}|null
     */
    private function myReport(): ?array
    {
        $report = $this->reports->first();

        if ($report === null) {
            return null;
        }

        return [
            'id' => (string) $report->id,
            'status' => strtoupper($report->status->value),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function tagValues(): array
    {
        $values = [];

        foreach ($this->tags as $tag) {
            $values[] = $tag->tag->value;
        }

        return $values;
    }
}
