<?php

namespace App\Domains\Verification\Support;

use App\Domains\Admin\Models\PlatformSetting;

final readonly class PaperRead
{
    public function __construct(
        public ?string $expiresOn = null,
        public ?string $make = null,
        public ?string $model = null,
        public ?string $colour = null,
        public ?int $seats = null,
        public ?string $plate = null,
        public int $confidence = 0,
        public string $text = '',
    ) {}

    public static function nothing(): self
    {
        return new self;
    }

    public static function autoApproveConfidence(): int
    {
        return (int) PlatformSetting::value('verification.auto_approve_confidence_percent', config('rafeeq.verification.auto_approve_confidence_percent'));
    }

    public function autoApproves(): bool
    {
        return $this->confidence > 0 && $this->confidence >= self::autoApproveConfidence();
    }

    public function found(): bool
    {
        return array_filter($this->fields(), fn (mixed $value): bool => $value !== null) !== [];
    }

    /**
     * @return array{expiresOn: string|null, make: string|null, model: string|null, colour: string|null, seats: int|null, plate: string|null}
     */
    public function fields(): array
    {
        return [
            'expiresOn' => $this->expiresOn,
            'make' => $this->make,
            'model' => $this->model,
            'colour' => $this->colour,
            'seats' => $this->seats,
            'plate' => $this->plate,
        ];
    }

    public function hasEnded(): bool
    {
        return $this->expiresOn !== null && $this->expiresOn < now('Africa/Cairo')->toDateString();
    }

    /**
     * @return array{fields: array{expiresOn: string|null, make: string|null, model: string|null, colour: string|null, seats: int|null, plate: string|null}, confidence: int, autoApproves: bool}
     */
    public function toArray(): array
    {
        return [
            'fields' => $this->fields(),
            'confidence' => $this->confidence,
            'autoApproves' => $this->autoApproves(),
        ];
    }
}
