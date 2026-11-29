<?php

namespace App\Domains\Matching\Support;

use App\Domains\Geo\Actions\SearchPlacesAction;
use App\Domains\Geo\Support\NearPlace;
use App\Domains\Shared\ValueObjects\Coordinate;

/**
 * What the two ends of a search or a demand are called (DISCOVER-8, -9, -12).
 *
 * Coordinates are what the search runs on; this is what a person reads — "New Cairo → Smart
 * Village" on a recent search, a demand card, and Home's "Matches 'New Cairo → Smart Village'".
 * Without it every one of those screens shows two pairs of decimals, and geocoding on the phone is
 * not an option.
 *
 * 🔴 Never part of the question. Two searches that differ only in a label are the same search,
 * so none of this enters {@see SearchCriteria::signature()}.
 */
final readonly class PlaceLabels
{
    public function __construct(
        public ?string $originLabel = null,
        public ?string $originPlaceId = null,
        public ?string $destinationLabel = null,
        public ?string $destinationPlaceId = null,
        public ?string $originGooglePlaceId = null,
        public ?string $destinationGooglePlaceId = null,
        public bool $fromGoogle = false,
    ) {}

    /**
     * @param  array<string, mixed>  $input  validated: `origin.label`, `origin.placeId`, and the same for `destination`
     */
    public static function fromInput(array $input): self
    {
        return new self(
            originLabel: self::text($input['origin']['label'] ?? null),
            originPlaceId: self::text($input['origin']['placeId'] ?? null),
            destinationLabel: self::text($input['destination']['label'] ?? null),
            destinationPlaceId: self::text($input['destination']['placeId'] ?? null),
            originGooglePlaceId: self::text($input['origin']['googlePlaceId'] ?? null),
            destinationGooglePlaceId: self::text($input['destination']['googlePlaceId'] ?? null),
            fromGoogle: self::sentGoogle($input['origin'] ?? []) || self::sentGoogle($input['destination'] ?? []),
        );
    }

    /**
     * @param  array<string, mixed>  $point
     */
    private static function sentGoogle(array $point): bool
    {
        return isset($point['googlePlaceId']) || isset($point['area']) || isset($point['areaId']);
    }

    /**
     * The same, with a missing label filled in from the nearest catalogue place (DISCOVER-12).
     *
     * A label she gave always wins — it is what she calls the place. Only an end that arrived as
     * bare coordinates is named, and only after somewhere close enough to be honest about it; past
     * that it stays null rather than naming a place she is not at.
     */
    public function resolved(Coordinate $origin, Coordinate $destination): self
    {
        if ($this->fromGoogle) {
            return $this;
        }

        $originPlace = $this->originLabel === null ? self::nameable($origin) : null;
        $destinationPlace = $this->destinationLabel === null ? self::nameable($destination) : null;

        return new self(
            originLabel: $this->originLabel ?? $originPlace['name'] ?? null,
            originPlaceId: $this->originPlaceId ?? ($this->originLabel === null ? $originPlace['id'] ?? null : null),
            destinationLabel: $this->destinationLabel ?? $destinationPlace['name'] ?? null,
            destinationPlaceId: $this->destinationPlaceId ?? ($this->destinationLabel === null ? $destinationPlace['id'] ?? null : null),
            originGooglePlaceId: $this->originGooglePlaceId,
            destinationGooglePlaceId: $this->destinationGooglePlaceId,
        );
    }

    /**
     * @return array{id: string, name: string}|null
     */
    private static function nameable(Coordinate $point): ?array
    {
        return NearPlace::closest($point, SearchPlacesAction::NAMING_RADIUS_METRES)['place'] ?? null;
    }

    private static function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
