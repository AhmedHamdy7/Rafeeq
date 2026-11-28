<?php

namespace App\Domains\Commute\Support;

use App\Domains\Commute\Enums\CommuteAudience;
use App\Domains\Commute\Enums\CommuteRuleKey;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\CommuteRule;
use Illuminate\Validation\Rule;

final readonly class RideRules
{
    public const string EVERYONE = 'everyone';

    public const string WOMEN_ONLY = 'women_only';

    public const array FLAGS = [
        'noSmoking' => CommuteRuleKey::NonSmoking,
        'acOn' => CommuteRuleKey::Ac,
        'quiet' => CommuteRuleKey::Quiet,
        'smallBags' => CommuteRuleKey::Luggage,
    ];

    public const array CHIPS = [
        'quiet' => 'quiet',
        'noSmoking' => 'no_smoking',
        'acOn' => 'ac_on',
        'smallBags' => 'small_bags',
    ];

    public function __construct(
        public bool $womenOnly = false,
        public bool $noSmoking = false,
        public bool $acOn = false,
        public bool $quiet = false,
        public bool $smallBags = false,
    ) {}

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function validation(string $prefix = 'rules'): array
    {
        return [
            $prefix => ['sometimes', 'array:whoCanRide,noSmoking,acOn,quiet,smallBags'],
            "{$prefix}.whoCanRide" => ['sometimes', 'string', Rule::in([self::EVERYONE, self::WOMEN_ONLY])],
            "{$prefix}.noSmoking" => ['sometimes', 'boolean'],
            "{$prefix}.acOn" => ['sometimes', 'boolean'],
            "{$prefix}.quiet" => ['sometimes', 'boolean'],
            "{$prefix}.smallBags" => ['sometimes', 'boolean'],
        ];
    }

    public static function forOffer(CommuteOffer $offer): self
    {
        $rules = $offer->relationLoaded('rules') ? $offer->rules : $offer->rules()->get();
        $flag = fn (CommuteRuleKey $key): bool => (bool) $rules->first(fn (CommuteRule $rule): bool => $rule->rule_key === $key)?->rule_value;

        return new self(
            womenOnly: $offer->audience === CommuteAudience::WomenOnly,
            noSmoking: $flag(CommuteRuleKey::NonSmoking),
            acOn: $offer->runsAc(),
            quiet: $flag(CommuteRuleKey::Quiet),
            smallBags: $flag(CommuteRuleKey::Luggage),
        );
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function with(array $input): self
    {
        return new self(
            womenOnly: isset($input['whoCanRide']) ? $input['whoCanRide'] === self::WOMEN_ONLY : $this->womenOnly,
            noSmoking: (bool) ($input['noSmoking'] ?? $this->noSmoking),
            acOn: (bool) ($input['acOn'] ?? $this->acOn),
            quiet: (bool) ($input['quiet'] ?? $this->quiet),
            smallBags: (bool) ($input['smallBags'] ?? $this->smallBags),
        );
    }

    public function audience(): CommuteAudience
    {
        return $this->womenOnly ? CommuteAudience::WomenOnly : CommuteAudience::AnyVerified;
    }

    /**
     * @return array{whoCanRide: string, noSmoking: bool, acOn: bool, quiet: bool, smallBags: bool}
     */
    public function toArray(): array
    {
        return [
            'whoCanRide' => $this->womenOnly ? self::WOMEN_ONLY : self::EVERYONE,
            'noSmoking' => $this->noSmoking,
            'acOn' => $this->acOn,
            'quiet' => $this->quiet,
            'smallBags' => $this->smallBags,
        ];
    }

    /**
     * @return list<string>
     */
    public function chips(): array
    {
        $chips = [];

        foreach (self::CHIPS as $flag => $chip) {
            if ($this->{$flag}) {
                $chips[] = $chip;
            }
        }

        if ($this->womenOnly) {
            $chips[] = self::WOMEN_ONLY;
        }

        return $chips;
    }

    public function equals(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }

    public function applyTo(CommuteOffer $offer): void
    {
        CommuteGuards::assertDriverMayUseAudience((string) $offer->driver_profile_id, $this->audience());
        CommuteGuards::assertCarAllowsAc($offer->vehicle()->first(), $this->acOn);

        $offer->forceFill(['audience' => $this->audience()->value])->save();

        $offer->rules()->whereIn('rule_key', array_map(fn (CommuteRuleKey $key): string => $key->value, self::FLAGS))->delete();

        foreach (self::FLAGS as $flag => $key) {
            $rule = new CommuteRule;
            $rule->forceFill(['commute_offer_id' => $offer->id, 'rule_key' => $key->value, 'rule_value' => $this->{$flag}])->save();
        }

        $offer->unsetRelation('rules');
    }
}
