<?php

namespace App\Domains\Verification\Jobs;

use App\Domains\Driver\Actions\AutoApproveCarRenewalAction;
use App\Domains\Driver\Models\VehicleDocument;
use App\Domains\Verification\Contracts\DocumentReader;
use App\Domains\Verification\Models\IdentityDocument;
use App\Domains\Verification\Support\DocumentStorage;
use App\Domains\Verification\Support\PaperText;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class RereadPaper implements ShouldQueue
{
    use Queueable;

    public const string VEHICLE = 'vehicle';

    public const string IDENTITY = 'identity';

    private const array RETRY_AFTER_SECONDS = [30, 120];

    public int $tries = 3;

    public function __construct(public readonly string $source, public readonly string $documentId) {}

    public function handle(DocumentReader $reader, DocumentStorage $storage, AutoApproveCarRenewalAction $autoApprove): void
    {
        $document = $this->source === self::VEHICLE
            ? VehicleDocument::query()->with('vehicle.driverProfile.user')->find($this->documentId)
            : IdentityDocument::query()->with('verification.user')->find($this->documentId);

        if ($document === null || $document->purged_at !== null) {
            return;
        }

        $type = $document instanceof VehicleDocument ? $document->type : $document->kind;

        if ($type->paperKind() === null) {
            return;
        }

        try {
            $read = $reader->reread((string) $storage->disk()->get($document->file_path), $type->paperKind(), $type->paperSide());
        } catch (Throwable $e) {
            if ($this->attempts() < $this->tries) {
                $this->release(self::RETRY_AFTER_SECONDS[$this->attempts() - 1] ?? 120);
            } else {
                report($e);
            }

            return;
        }

        $owner = $document instanceof VehicleDocument ? $document->vehicle?->driverProfile?->user : $document->verification?->user;

        $document->forceFill([
            'ocr_payload' => $read->found() ? [
                'fields' => $read->fields(),
                'confidence' => $read->confidence,
                'nameMatches' => PaperText::names($read->text, (string) $owner?->full_name),
            ] : null,
            'read_at' => now(),
        ])->save();

        if ($document instanceof VehicleDocument && $document->is_renewal) {
            $autoApprove->attempt((string) $document->vehicle_id);
        }
    }
}
