<?php

namespace App\Domains\Reliability\Support;

use App\Domains\Admin\Models\AdminUser;
use App\Domains\Identity\Models\User;
use App\Domains\Payment\Enums\DebtEntryType;
use App\Domains\Payment\Enums\DebtSide;
use App\Domains\Payment\Models\DebtEntry;
use App\Domains\Payment\Models\FeeAppeal;
use App\Domains\Payment\Support\DebtLedger;
use App\Domains\Payment\Support\DriverFees;
use App\Domains\Reliability\Enums\ReliabilityEventKind;
use App\Domains\Reliability\Models\ReliabilityEvent;
use App\Domains\Trip\Enums\DisputeResolution;
use Illuminate\Database\Eloquent\Builder;

final class EventFee
{
    public static function feeKinds(ReliabilityEventKind $kind): array
    {
        return match ($kind) {
            ReliabilityEventKind::DriverCancelledBooking => [DriverFees::CANCEL, DriverFees::DELETE],
            ReliabilityEventKind::DriverDisplacedPassenger => [DriverFees::CANCEL, DriverFees::PAUSE],
            ReliabilityEventKind::DriverCancelledDay => [DriverFees::CANCEL],
            ReliabilityEventKind::DriverAbandonedActiveTrip => [DriverFees::ACTIVE_CANCEL],
            ReliabilityEventKind::DriverLateCausedExit => [DriverFees::LATE],
            ReliabilityEventKind::DriverLate => [DriverFees::NO_SHOW, DriverFees::LATE],
            ReliabilityEventKind::DriverFalseUnpaidReport => [DriverFees::PAYMENT_LIE],
            default => [],
        };
    }

    public static function entryFor(ReliabilityEvent $event): ?DebtEntry
    {
        $kinds = self::feeKinds($event->kind);

        if ($kinds === [] || $event->booking_id === null) {
            return null;
        }

        $entries = DebtEntry::query()
            ->where('user_id', $event->user_id)
            ->where('side', DebtSide::Driver->value)
            ->where('type', DebtEntryType::Fee->value)
            ->where(fn ($query) => self::matchKeys($query, $kinds, (string) $event->booking_id))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        foreach ($kinds as $kind) {
            foreach ($entries as $entry) {
                if (self::keyKind((string) $entry->idempotency_key, (string) $event->booking_id) === $kind && ! self::isVoided($entry)) {
                    return $entry;
                }
            }
        }

        return null;
    }

    public static function forEvents(iterable $events): array
    {
        $wanted = [];

        foreach ($events as $event) {
            if ($event->booking_id === null) {
                continue;
            }

            foreach (self::feeKinds($event->kind) as $kind) {
                $wanted[(string) $event->booking_id][$kind] = true;
            }
        }

        if ($wanted === []) {
            return [];
        }

        $entries = DebtEntry::query()
            ->where('side', DebtSide::Driver->value)
            ->where('type', DebtEntryType::Fee->value)
            ->where(function ($query) use ($wanted): void {
                foreach ($wanted as $bookingId => $kinds) {
                    $query->orWhere(fn ($one) => self::matchKeys($one, array_keys($kinds), (string) $bookingId));
                }
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $keys = [];

        foreach ($events as $event) {
            foreach (self::feeKinds($event->kind) as $kind) {
                foreach ($entries as $entry) {
                    if ($event->booking_id !== null && self::keyKind((string) $entry->idempotency_key, (string) $event->booking_id) === $kind) {
                        $keys[(string) $event->getKey()][] = (string) $entry->idempotency_key;
                    }
                }
            }
        }

        $all = $keys === [] ? [] : array_values(array_unique(array_merge(...array_values($keys))));
        $entries = $entries->keyBy('idempotency_key');

        if ($entries->isEmpty()) {
            return [];
        }

        $voided = DebtEntry::query()
            ->whereIn('idempotency_key', array_map(fn (string $key): string => "void:{$key}", $all))
            ->pluck('idempotency_key')
            ->flip();

        $ids = $entries->pluck('id');

        $credited = DebtEntry::query()
            ->whereIn('idempotency_key', $ids->map(fn (string $id): string => "reliability_appeal_reversal:{$id}")->all())
            ->pluck('idempotency_key')
            ->flip();

        $appeals = FeeAppeal::query()->whereIn('debt_entry_id', $ids->all())->get()->keyBy('debt_entry_id');

        $fees = [];

        foreach ($events as $event) {
            foreach ($keys[(string) $event->getKey()] ?? [] as $key) {
                $entry = $entries->get($key);

                if ($entry === null || $entry->user_id !== $event->user_id || $voided->has("void:{$key}")) {
                    continue;
                }

                $fees[(string) $event->getKey()] = [
                    'debtEntryId' => (string) $entry->id,
                    'amountPiastres' => (int) $entry->amount_piastres,
                    'reversed' => $credited->has("reliability_appeal_reversal:{$entry->id}")
                        || $appeals->get($entry->id)?->resolution === DisputeResolution::Overturned,
                ];

                break;
            }
        }

        return $fees;
    }

    public static function eventFor(DebtEntry $entry): ?ReliabilityEvent
    {
        if ($entry->booking_id === null) {
            return null;
        }

        $kinds = array_filter(
            ReliabilityEventKind::cases(),
            fn (ReliabilityEventKind $kind): bool => in_array((string) $entry->reason_code, self::feeKinds($kind), true),
        );

        return ReliabilityEvent::query()
            ->where('user_id', $entry->user_id)
            ->where('booking_id', $entry->booking_id)
            ->whereIn('kind', array_map(fn (ReliabilityEventKind $kind): string => $kind->value, $kinds))
            ->first();
    }

    public static function isReversed(DebtEntry $entry): bool
    {
        return DebtEntry::query()->where('idempotency_key', self::reversalKey($entry))->exists()
            || FeeAppeal::query()
                ->where('debt_entry_id', $entry->id)
                ->where('resolution', DisputeResolution::Overturned->value)
                ->exists();
    }

    public static function reverse(ReliabilityEvent $event, AdminUser $admin, string $note): void
    {
        $entry = self::entryFor($event);

        if ($entry === null || self::isReversed($entry)) {
            return;
        }

        $driver = User::query()->find($event->user_id);

        if ($driver === null) {
            return;
        }

        DebtLedger::credit(
            $driver,
            DebtEntryType::Credit,
            (int) $entry->amount_piastres,
            'appeal_upheld',
            meta: ['rule' => 'PAY-10', 'feeEntryId' => $entry->id, 'reliabilityEventId' => (string) $event->getKey()],
            side: DebtSide::Driver,
            idempotencyKey: self::reversalKey($entry),
        );

        FeeAppeal::query()
            ->where('debt_entry_id', $entry->id)
            ->whereNull('resolution')
            ->get()
            ->each(fn (FeeAppeal $appeal) => $appeal->forceFill([
                'resolution' => DisputeResolution::Overturned,
                'resolved_by_admin_id' => $admin->getKey(),
                'resolved_at' => now(),
                'resolution_note' => mb_substr($note, 0, 255),
            ])->save());
    }

    /**
     * @param  list<string>  $kinds
     */
    private static function matchKeys(Builder $query, array $kinds, string $bookingId): void
    {
        foreach ($kinds as $kind) {
            $query->orWhere('idempotency_key', "{$kind}:{$bookingId}");

            if (in_array($kind, [DriverFees::PAUSE, DriverFees::DELETE], true)) {
                $query->orWhere('idempotency_key', 'like', "{$kind}:{$bookingId}:%");
            }
        }
    }

    private static function keyKind(string $key, string $bookingId): ?string
    {
        foreach ([DriverFees::CANCEL, DriverFees::PAUSE, DriverFees::DELETE, DriverFees::ACTIVE_CANCEL, DriverFees::LATE, DriverFees::NO_SHOW, DriverFees::PAYMENT_LIE] as $kind) {
            if ($key === "{$kind}:{$bookingId}" || str_starts_with($key, "{$kind}:{$bookingId}:")) {
                return $kind;
            }
        }

        return null;
    }

    private static function reversalKey(DebtEntry $entry): string
    {
        return "reliability_appeal_reversal:{$entry->id}";
    }

    private static function isVoided(DebtEntry $entry): bool
    {
        return DebtEntry::query()->where('idempotency_key', "void:{$entry->idempotency_key}")->exists();
    }
}
