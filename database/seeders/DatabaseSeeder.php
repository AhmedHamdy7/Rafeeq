<?php

namespace Database\Seeders;

use App\Domains\Admin\Actions\SyncAdminRolesAction;
use App\Domains\Admin\Enums\AdminRole;
use App\Domains\Admin\Models\AdminUser;
use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\MeetingPreference;
use App\Domains\Booking\Enums\PaymentStatus;
use App\Domains\Booking\Enums\PaymentType;
use App\Domains\Booking\Enums\PointSource;
use App\Domains\Booking\Enums\SeatRequestCommitment;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Enums\CommuteAudience;
use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\CommuteRuleKey;
use App\Domains\Commute\Enums\CommuteType;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\CommuteLocation;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\CommuteRule;
use App\Domains\Commute\Models\CommuteSchedule;
use App\Domains\Commute\Models\CommuteWeekdaySchedule;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Commute\Support\DepartureTimeCalculator;
use App\Domains\Commute\Support\SeatPricing;
use App\Domains\Driver\Enums\VehicleVerificationStatus;
use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Geo\Contracts\GeoQueryEngine;
use App\Domains\Geo\Enums\CorridorStatus;
use App\Domains\Geo\Enums\PlaceType;
use App\Domains\Geo\Models\Corridor;
use App\Domains\Geo\Models\Place;
use App\Domains\Geo\ValueObjects\BoundingBox;
use App\Domains\Group\Enums\CommuteGroupStatus;
use App\Domains\Group\Enums\GroupMemberRole;
use App\Domains\Group\Enums\GroupMemberStatus;
use App\Domains\Group\Models\CommuteGroup;
use App\Domains\Group\Models\GroupMember;
use App\Domains\Identity\Enums\AccountStatus;
use App\Domains\Identity\Enums\OrgType;
use App\Domains\Identity\Enums\ProfileStatus;
use App\Domains\Identity\Enums\RegisteredRole;
use App\Domains\Identity\Models\Organization;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Models\Conversation;
use App\Domains\Safety\Enums\IncidentCategory;
use App\Domains\Safety\Enums\SafetySeverity;
use App\Domains\Safety\Models\Incident;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Shared\ValueObjects\DaysMask;
use App\Domains\Shared\ValueObjects\Distance;
use App\Domains\Verification\Enums\PublicTrustTier;
use App\Domains\Verification\Enums\VerificationStatus;
use App\Domains\Verification\Enums\VerificationType;
use App\Domains\Verification\Models\TrustScore;
use App\Domains\Verification\Models\UserVerification;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Spatie\Permission\Models\Role;

/**
 * The reference scenario from Engineering Bible §Part 2, built once every
 * Phase 1 group exists: Nour (an approved driver) publishes Rehab → Smart
 * Village; Mariam (a verified passenger) requests and is approved for a
 * trial seat; a corridor, a verification queue, and one open safety case
 * round out a realistic starting state for manual QA and demos.
 */
class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        $this->assertDatabaseIsEmpty();

        $this->seedAdminRoles();

        $admin = $this->seedAdmin();
        $organization = $this->seedOrganization();
        [$originPlace, $destinationPlace] = $this->seedPlaces();
        $corridor = $this->seedCorridor($originPlace, $destinationPlace);

        $nour = $this->seedNour($organization, $admin);
        $mariam = $this->seedMariam($organization);

        $offer = $this->seedCommuteOffer($nour, $corridor, $originPlace, $destinationPlace);
        $schedule = $this->seedSchedule($offer);
        $this->seedRules($offer);
        $group = $this->seedGroup($offer, $nour);
        $trip = $this->seedScheduledTrip($offer, $schedule);

        $this->seedMariamsBooking($mariam, $offer, $trip, $group);
        $this->seedVerificationQueue($admin);
        $this->seedOpenSafetyCase($mariam, $nour);
        $this->call(HelpTopicsSeeder::class);

        $this->announceCredentials($admin, $nour, $mariam);
    }

    /**
     * 🔴 Refuses to run on a database that already has people in it.
     *
     * Nothing below uses `firstOrCreate` — it is twelve `create()` calls building one interlinked
     * story, and making all of it idempotent would mean inventing a natural key for every row. So a
     * second run collides on the first unique column it reaches (a phone number, a plate, the
     * admin's email) and stops **halfway**, leaving a partly-built scenario that looks like a bug
     * in the application rather than a seeder that was run twice.
     *
     * Refusing up front, by name, costs nothing and says what to do instead.
     */
    private function assertDatabaseIsEmpty(): void
    {
        if (! User::query()->exists() && ! AdminUser::query()->exists()) {
            return;
        }

        throw new RuntimeException(
            'This database already has accounts in it, and the seeder is not idempotent — '
            ."a second run would collide on a unique column and stop halfway.\n\n"
            ."  · To rebuild a disposable environment:  php artisan migrate:fresh --seed --force\n"
            ."  · To keep what is there:                do nothing; the scenario is already seeded.\n\n"
            .'⚠️  `migrate:fresh` DROPS EVERY TABLE. It is refused on APP_ENV=production, and '
            .'nothing stops it on staging — so be certain which database this is first.'
        );
    }

    /**
     * What somebody needs to actually sign in after seeding.
     *
     * 🔴 Printed because without it the dashboard is unreachable. The admin guard requires a second
     * factor, the factory generates a REAL base32 TOTP secret, and it is random on every run — so
     * the only way in was to read `mfa_secret` out of the database by hand. A demo environment
     * nobody can open is not a demo environment.
     *
     * 🔒 Console output only, and only ever for a seeded demo account. This must never grow into
     * printing a real admin's secret.
     */
    private function announceCredentials(AdminUser $admin, User $nour, User $mariam): void
    {
        $command = $this->command;

        if ($command === null) {
            return;
        }

        $command->newLine();
        $command->info('Seeded. Dashboard sign-in (/admin/login):');
        $command->line("  email     {$admin->email}");
        $command->line('  password  '.self::DEMO_ADMIN_PASSWORD);
        $command->line('  TOTP      '.self::DEMO_ADMIN_TOTP_SECRET);
        $command->line('  enrol     '.app(Google2FA::class)->getQRCodeUrl(
            (string) config('app.name'),
            $admin->email,
            self::DEMO_ADMIN_TOTP_SECRET,
        ));
        $command->line('            paste that URI into an authenticator app, or get a code now with:');
        $command->line('            php artisan rafeeq:admin-code');
        $command->newLine();
        $command->line('Mobile test accounts — request an OTP for either phone:');
        $command->line("  {$nour->phone_e164}  Nour    approved driver, published commute");
        $command->line("  {$mariam->phone_e164}  Mariam  verified passenger, trial booking");
        $command->line('           the OTP goes to the LOG, not to the phone. Set RAFEEQ_DEV_OTP_CODE');
        $command->line('           to a fixed 6-digit code to sign in without reading logs.');
        $command->newLine();
    }

    /**
     * The 6 RBAC roles from Bible §Group 13, **with their permissions attached**.
     *
     * 🔴 Through `SyncAdminRolesAction`, not `Role::findOrCreate()`. That distinction was a real
     * bug: creating the roles by name gave every seeded admin a role with ZERO permissions, so a
     * `super_admin` signed in successfully, passed both middleware, and then got a bare 403 on
     * every page — because each one checks a named permission the role did not actually hold.
     *
     * Nothing in that failure points at permissions. It reads as a broken page, or a broken
     * session, and the role name on the account says the opposite of the truth.
     *
     * The Action is also what the application itself runs, so the roles a demo gets are the roles
     * production would define rather than a second list that can drift.
     */
    private function seedAdminRoles(): void
    {
        app(SyncAdminRolesAction::class)->execute();
    }

    /**
     * 🔴 FIXED credentials, and a FIXED authenticator secret.
     *
     * The factory generates a random base32 secret, which is right for a test and wrong for a demo
     * environment: the dashboard requires a second factor, so a secret nobody can predict meant
     * reading `mfa_secret` out of the database after every seed before anybody could sign in.
     *
     * 🔒 These are public, well-known credentials — a known email, the password `password`, and a
     * secret written down in a source file. On an instance holding real data that is a complete
     * dashboard takeover: this surface approves drivers and reads every identity document on the
     * platform. So it refuses to exist in production rather than relying on anybody remembering.
     * The same shape of guard as `RAFEEQ_DEV_OTP_CODE`, for the same reason.
     *
     * For a real deployment use `php artisan admin:create`, which prompts for a password and
     * prints a freshly generated secret once.
     */
    private const DEMO_ADMIN_EMAIL = 'admin@admin.com';

    private const DEMO_ADMIN_PASSWORD = 'password';

    /** Base32, so an authenticator app can take it. Shared with the team on purpose. */
    private const DEMO_ADMIN_TOTP_SECRET = 'UDCLQGYXRTMI24GLWCEI2WV6GUA5R235';

    private function seedAdmin(): AdminUser
    {
        if (app()->isProduction()) {
            throw new RuntimeException(
                'This seeder creates a well-known admin account ('.self::DEMO_ADMIN_EMAIL.' / '
                ."password, with a published authenticator secret) and will not do that in production.\n\n"
                .'Use `php artisan admin:create` instead — it prompts for a password and prints a '
                .'fresh secret once.'
            );
        }

        $admin = AdminUser::factory()->create([
            'name' => 'Rafeeq Admin',
            'email' => self::DEMO_ADMIN_EMAIL,
            'password_hash' => Hash::make(self::DEMO_ADMIN_PASSWORD),
            // Encrypted at rest by the model's cast; assigned here in the clear.
            'mfa_secret' => self::DEMO_ADMIN_TOTP_SECRET,
        ]);

        // Super admin, not just verification: a demo account that cannot open half the dashboard
        // sends somebody hunting for a permissions bug that is not there.
        $admin->assignRole(AdminRole::SuperAdmin->value);

        return $admin;
    }

    private function seedOrganization(): Organization
    {
        return Organization::factory()->create([
            'name' => 'Smart Village',
            'name_ar' => 'القرية الذكية',
            'email_domain' => 'smartvillage.com.eg',
        ]);
    }

    /**
     * @return array{0: Place, 1: Place}
     */
    private function seedPlaces(): array
    {
        $origin = Place::factory()->create([
            'name' => 'Rehab Gate 2',
            'name_ar' => 'الرحاب بوابة ٢',
            'type' => PlaceType::CompoundGate,
            'point' => new Coordinate(lat: 30.0602, lng: 31.4915),
            'lat' => 30.0602,
            'lng' => 31.4915,
            'district' => 'القاهرة الجديدة',
        ]);

        $destination = Place::factory()->create([
            'name' => 'Smart Village B6',
            'name_ar' => 'القرية الذكية مبنى B6',
            'type' => PlaceType::Office,
            'point' => new Coordinate(lat: 30.0724, lng: 31.0116),
            'lat' => 30.0724,
            'lng' => 31.0116,
            'district' => '6 أكتوبر',
        ]);

        return [$origin, $destination];
    }

    private function seedCorridor(Place $origin, Place $destination): Corridor
    {
        return Corridor::factory()->create([
            'name' => 'Rehab → Smart Village',
            'name_ar' => 'الرحاب ← القرية الذكية',
            'origin_place_id' => $origin->id,
            'destination_place_id' => $destination->id,
            'window_start' => '06:45:00',
            'window_end' => '08:00:00',
            'days_mask' => DaysMask::weekdaysSunToThu()->value,
            'status' => CorridorStatus::Healthy,
            'drivers_count' => 46,
            'seekers_count' => 128,
            'seat_fill_pct' => 92.0,
        ]);
    }

    private function seedNour(Organization $organization, AdminUser $admin): User
    {
        $nour = User::factory()->woman()->create([
            /*
             * 🔴 A FIXED number, not the factory's random one. These two accounts exist so the
             * mobile team has something to sign in as, and a phone that changes on every seed
             * means looking it up in the database first — which is the moment a demo environment
             * stops being used.
             */
            'phone_e164' => '+201011112222',
            'full_name' => 'نور حسن محمد',
            'public_first_name' => 'نور',
            'org_type' => OrgType::Work,
            'organization_id' => $organization->id,
            'registered_role' => RegisteredRole::Driver,
            'account_status' => AccountStatus::Active,
            'profile_status' => ProfileStatus::BasicComplete,
            'trust_level' => 4,
        ]);

        foreach ([VerificationType::Phone, VerificationType::GovernmentId, VerificationType::Selfie, VerificationType::Organization] as $type) {
            UserVerification::factory()->approved()->create([
                'user_id' => $nour->id,
                'type' => $type,
                'reviewed_by' => $admin->id,
            ]);
        }

        TrustScore::factory()->create([
            'user_id' => $nour->id,
            'score' => 96,
            'public_tier' => PublicTrustTier::HighlyTrusted,
        ]);

        $driverProfile = DriverProfile::factory()->approved()->create([
            'user_id' => $nour->id,
            'reviewer_id' => $admin->id,
            'completed_trips_count' => 318,
            'cancellation_rate' => 2.10,
            'on_time_rate' => 98.00,
        ]);

        Vehicle::factory()->create([
            'driver_profile_id' => $driverProfile->user_id,
            'make' => 'Kia',
            'model' => 'Sportage',
            'year' => 2021,
            'colour' => 'فضي',
            'plate_number' => 'ق ط 421',
            'plate_normalized' => Vehicle::normalizePlate('ق ط 421'),
            'seats' => 4,
            'is_active' => true,
            'verification_status' => VehicleVerificationStatus::Approved,
        ]);

        return $nour;
    }

    private function seedMariam(Organization $organization): User
    {
        $mariam = User::factory()->woman()->create([
            // Fixed, like Nour's — see the note there.
            'phone_e164' => '+201033334444',
            'full_name' => 'مريم أحمد سيد',
            'public_first_name' => 'مريم',
            'org_type' => OrgType::Work,
            'organization_id' => $organization->id,
            'registered_role' => RegisteredRole::Passenger,
            'account_status' => AccountStatus::Active,
            'profile_status' => ProfileStatus::BasicComplete,
            'trust_level' => 2,
        ]);

        UserVerification::factory()->approved()->create([
            'user_id' => $mariam->id,
            'type' => VerificationType::GovernmentId,
        ]);

        TrustScore::factory()->create([
            'user_id' => $mariam->id,
            'score' => 78,
            'public_tier' => PublicTrustTier::Trusted,
        ]);

        return $mariam;
    }

    private function seedCommuteOffer(User $nour, Corridor $corridor, Place $origin, Place $destination): CommuteOffer
    {
        $driverProfile = $nour->driverProfile;
        $vehicle = $driverProfile->vehicles()->first();

        $offer = CommuteOffer::create([
            'driver_profile_id' => $driverProfile->user_id,
            'vehicle_id' => $vehicle->id,
            'corridor_id' => $corridor->id,
            'commute_type' => CommuteType::Recurring,
            'status' => CommuteOfferStatus::Active,
            'direction' => CommuteDirection::Going,
            'seats_total' => 3,
            'max_detour_minutes' => 10,
            'max_walk_minutes' => 10,
            'audience' => CommuteAudience::WomenOnly,
            'allows_custom_pickup' => true,
            /*
             * 🔴 Computed by the same engine publishing uses, never a pasted string. A hand-written
             * polyline (a truncated example from the encoding's documentation) used to sit here:
             * it decoded to a latitude of 1232, and every search on this corridor answered 500.
             */
            ...self::seededRoute($origin, $destination),
            /*
             * 🔴 COMPUTED from the two places, never written by hand.
             *
             * The hand-written box that used to be here had `bbox_max_lng => 31.49` while the
             * origin sits at `31.4915` — fifteen ten-thousandths of a degree OUTSIDE its own box.
             * The bounding box is the search's first filter, so every seeded commute was invisible
             * to a search starting from its own origin, and the only symptom was an empty result
             * list that reads as a broken endpoint.
             *
             * Two sets of magic numbers that have to agree with each other is how that happens.
             * `BoundingBox::around()` is what the application itself uses, margin included.
             */
            ...BoundingBox::around(
                [
                    new Coordinate(lat: $origin->lat, lng: $origin->lng),
                    new Coordinate(lat: $destination->lat, lng: $destination->lng),
                ],
                Distance::fromMetres((int) config('rafeeq.matching.search_margin_metres')),
            )->toColumns(),
            'published_at' => now(),
        ]);

        // The commute's cache of its current automatic price (P-1), as publishing writes it.
        $quote = SeatPricing::quote((int) $offer->route_distance_meters, $vehicle);

        $offer->forceFill([
            'seat_price_piastres' => $quote->seatPricePiastres,
            'driver_share_piastres' => $quote->driverSharePiastres,
        ])->save();

        CommuteLocation::create([
            'commute_offer_id' => $offer->id,
            'place_id' => $origin->id,
            'type' => CommuteLocationType::Origin,
            'point' => new Coordinate(lat: $origin->lat, lng: $origin->lng),
            'lat' => $origin->lat,
            'lng' => $origin->lng,
            'address' => 'الرحاب، بوابة ٢',
            'sequence' => 0,
        ]);

        CommuteLocation::create([
            'commute_offer_id' => $offer->id,
            'place_id' => $destination->id,
            'type' => CommuteLocationType::Destination,
            'point' => new Coordinate(lat: $destination->lat, lng: $destination->lng),
            'lat' => $destination->lat,
            'lng' => $destination->lng,
            'address' => 'القرية الذكية، مبنى B6',
            'sequence' => 999,
        ]);

        return $offer;
    }

    private function seedSchedule(CommuteOffer $offer): CommuteSchedule
    {
        $schedule = CommuteSchedule::create([
            'commute_offer_id' => $offer->id,
            'days_mask' => DaysMask::weekdaysSunToThu()->value,
            'departure_time' => '07:05:00',
            'timezone' => 'Africa/Cairo',
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonths(4)->toDateString(),
        ]);

        CommuteWeekdaySchedule::fillFromSchedule($schedule);

        return $schedule;
    }

    private function seedRules(CommuteOffer $offer): void
    {
        foreach ([CommuteRuleKey::NonSmoking, CommuteRuleKey::Quiet, CommuteRuleKey::Ac] as $key) {
            CommuteRule::create([
                'commute_offer_id' => $offer->id,
                'rule_key' => $key,
                'rule_value' => true,
            ]);
        }
    }

    private function seedGroup(CommuteOffer $offer, User $nour): CommuteGroup
    {
        $group = CommuteGroup::create([
            'commute_offer_id' => $offer->id,
            'name' => 'الرحاب ← سمارت فيلدج · صباحًا',
            'status' => CommuteGroupStatus::Active,
            'min_commitment_days_per_week' => 3,
            'on_time_pct' => 98.00,
            'rides_together_count' => 42,
            'seats_open' => 2,
        ]);

        GroupMember::create([
            'commute_group_id' => $group->id,
            'user_id' => $nour->id,
            'role' => GroupMemberRole::Driver,
            'status' => GroupMemberStatus::Active,
            'joined_at' => now()->subMonths(3),
        ]);

        return $group;
    }

    private function seedScheduledTrip(CommuteOffer $offer, CommuteSchedule $schedule): ScheduledTrip
    {
        $tripDate = now()->next('Sunday')->toDateString();

        $trip = new ScheduledTrip;

        $trip->fill([
            'commute_offer_id' => $offer->id,
            'commute_schedule_id' => $schedule->id,
            'trip_date' => $tripDate,
            'departure_at' => DepartureTimeCalculator::toUtc($tripDate, $schedule->departure_time, $schedule->timezone),
            'departure_local' => "{$tripDate} 07:05:00",
            'seats_total' => $offer->seats_total,
        ]);

        // Priced by the same quote the generator uses (P-1); these columns are not fillable.
        $trip->forceFill([
            'seats_taken' => 0,
            'status' => ScheduledTripStatus::Scheduled,
            ...SeatPricing::quote((int) $offer->route_distance_meters, $offer->vehicle)->toTripColumns(),
        ])->save();

        return $trip;
    }

    private function seedMariamsBooking(User $mariam, CommuteOffer $offer, ScheduledTrip $trip, CommuteGroup $group): void
    {
        $pickup = new Coordinate(30.0624, 31.3614);
        $dropoff = new Coordinate(30.0684, 31.1015);

        /*
         * Built and filled before the first save, not created and then updated.
         *
         * 🔴 The two points Feature 03 v5 §2 requires are NOT NULL columns and are deliberately
         * outside the fillable list — in the running system they are resolved and validated
         * server-side rather than posted. So they cannot go in a `create()` array, and they cannot
         * wait for a second `save()` either: the first INSERT would have no value for them and the
         * database refuses it.
         */
        $seatRequest = new SeatRequest;

        $seatRequest->fill([
            'passenger_user_id' => $mariam->id,
            'commute_offer_id' => $offer->id,
            'scheduled_trip_id' => $trip->id,
            'commitment' => SeatRequestCommitment::OneRide,
            'seats' => 1,
            'meeting_preference' => MeetingPreference::Gate,
            'intro_message' => 'أهلاً نور! بتنقل يوميًا نفس الطريق وحابة أجرب مجموعتك.',
            'agreed_to_rules_at' => now(),
            'payment_type' => PaymentType::Cash,
        ]);

        $seatRequest->forceFill([
            'status' => SeatRequestStatus::Approved,
            'responded_by' => $offer->driverProfile->user_id,
            'responded_at' => now(),

            'requested_pickup_point' => $pickup,
            'requested_pickup_lat' => $pickup->lat,
            'requested_pickup_lng' => $pickup->lng,
            'requested_pickup_label' => 'بوابة الرحاب 2',
            'requested_pickup_source' => PointSource::CustomMap->value,

            'requested_dropoff_point' => $dropoff,
            'requested_dropoff_lat' => $dropoff->lat,
            'requested_dropoff_lng' => $dropoff->lng,
            'requested_dropoff_label' => 'المحور، الشيخ زايد',
            'requested_dropoff_source' => PointSource::CustomMap->value,
        ])->save();

        $booking = Booking::create([
            'scheduled_trip_id' => $trip->id,
            'passenger_user_id' => $mariam->id,
            'driver_profile_id' => $offer->driver_profile_id,
            'commute_group_id' => $group->id,
            'seat_request_id' => $seatRequest->id,
            'seats_reserved' => 1,
            'price_snapshot_piastres' => $trip->seat_price_piastres,
            'platform_fee_snapshot_piastres' => $trip->commission_piastres,
            'driver_amount_snapshot_piastres' => $trip->driver_share_piastres,
            'payment_type' => PaymentType::Cash,
            'payment_status' => PaymentStatus::NotDue,
            'status' => BookingStatus::Confirmed,
        ]);

        // The agreed snapshot, as `CreateBookingAction` writes it for a real approval.
        $booking->forceFill([
            'pickup_point' => $pickup,
            'pickup_label' => $seatRequest->requested_pickup_label,
            'pickup_lat' => $pickup->lat,
            'pickup_lng' => $pickup->lng,
            'dropoff_point' => $dropoff,
            'dropoff_label' => $seatRequest->requested_dropoff_label,
            'dropoff_lat' => $dropoff->lat,
            'dropoff_lng' => $dropoff->lng,
        ])->save();

        $trip->increment('seats_taken');

        GroupMember::create([
            'commute_group_id' => $group->id,
            'user_id' => $mariam->id,
            'role' => GroupMemberRole::OneRide,
            'status' => GroupMemberStatus::Active,
            'joined_at' => now(),
        ]);

        Conversation::create([
            'booking_id' => $booking->id,
            'opened_at' => now(),
        ]);
    }

    /**
     * A few pending government-ID verifications, so the admin dashboard's queue is not empty
     * (Bible §Part 2 / Master Plan Phase 1 DoD). Six rather than the 24 of the story: enough to
     * page through and act on, without filling a small staging database with fake people.
     */
    private function seedVerificationQueue(AdminUser $admin): void
    {
        User::factory()->count(6)->create()->each(function (User $user) {
            UserVerification::factory()->create([
                'user_id' => $user->id,
                'type' => VerificationType::GovernmentId,
                'status' => VerificationStatus::Pending,
            ]);
        });
    }

    /** One open safety case, so the admin dashboard's Safety section isn't empty. */
    private function seedOpenSafetyCase(User $reporter, User $reported): void
    {
        Incident::factory()->create([
            'reporter_user_id' => $reporter->id,
            'reported_user_id' => $reported->id,
            'category' => IncidentCategory::UnsafeDriving,
            'severity' => SafetySeverity::High,
            'description' => 'السائقة كانت بتسرع جدًا وبتتخطى إشارات المرور.',
            'sla_due_at' => now()->addHours(24),
        ]);
    }

    /**
     * The route publishing would store for a straight run between two places.
     *
     * @return array{route_polyline: string, route_distance_meters: int, route_duration_seconds: int, route_fetched_at: Carbon}
     */
    private static function seededRoute(Place $origin, Place $destination): array
    {
        $route = app(GeoQueryEngine::class)->routeBetween(
            new Coordinate(lat: (float) $origin->lat, lng: (float) $origin->lng),
            new Coordinate(lat: (float) $destination->lat, lng: (float) $destination->lng),
        );

        return [
            'route_polyline' => $route->polyline,
            'route_distance_meters' => $route->distance->metres,
            'route_duration_seconds' => $route->durationSeconds,
            'route_fetched_at' => now(),
        ];
    }
}
