<?php

namespace App\Domains\Undo\Models;

use App\Domains\Undo\Enums\UndoableAction;
use Database\Factories\UndoTokenFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

class UndoToken extends Model
{
    /** @use HasFactory<UndoTokenFactory> */
    use HasFactory, HasUlids, MassPrunable;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'action' => UndoableAction::class,
            'payload_json' => 'array',
            'until' => 'datetime',
            'undone_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function isOpen(): bool
    {
        return $this->undone_at === null && $this->until->isFuture();
    }

    /**
     * @return list<string>
     */
    public function outboxEventIds(): array
    {
        return array_values(array_map('strval', (array) ($this->payload_json['outboxEventIds'] ?? [])));
    }

    /**
     * @return array{token: string, until: string}
     */
    public function toUndo(): array
    {
        return ['token' => $this->token, 'until' => $this->until->toIso8601String()];
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subHours((int) config('rafeeq.undo.keep_hours')));
    }
}
