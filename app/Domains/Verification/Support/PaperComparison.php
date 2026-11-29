<?php

namespace App\Domains\Verification\Support;

use App\Domains\Driver\Models\VehicleDocument;
use App\Domains\Verification\Models\IdentityDocument;

final class PaperComparison
{
    private const array FIELDS = ['expiresOn', 'make', 'model', 'colour', 'seats', 'plate'];

    /**
     * @param  iterable<IdentityDocument|VehicleDocument>  $documents
     * @return list<array{id: string, label: string, confidence: int|null, nameMatches: bool|null, rows: list<array{field: string, read: string|null, typed: string|null, differs: bool}>}>
     */
    public static function of(iterable $documents): array
    {
        $papers = [];

        foreach ($documents as $document) {
            $rows = [];

            foreach (self::FIELDS as $field) {
                $read = $document->ocr_payload['fields'][$field] ?? null;
                $typed = $document->declared_payload[$field] ?? null;

                if ($read === null && $typed === null) {
                    continue;
                }

                $rows[] = [
                    'field' => $field,
                    'read' => $read === null ? null : (string) $read,
                    'typed' => $typed === null ? null : (string) $typed,
                    'differs' => $read !== null && $typed !== null && PaperText::key((string) $read) !== PaperText::key((string) $typed),
                ];
            }

            if ($rows === []) {
                continue;
            }

            $papers[] = [
                'id' => (string) $document->id,
                'label' => $document instanceof VehicleDocument
                    ? __('admin.details.values.'.$document->type->value)
                    : __('admin.files.kinds.'.$document->kind->value),
                'confidence' => $document->ocr_payload['confidence'] ?? null,
                'nameMatches' => $document->ocr_payload['nameMatches'] ?? null,
                'rows' => $rows,
            ];
        }

        return $papers;
    }
}
