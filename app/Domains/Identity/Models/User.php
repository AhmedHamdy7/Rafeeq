<?php

namespace App\Domains\Identity\Models;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Card\Support\UserState;
use App\Domains\Driver\Models\DriverProfile;
use App\Domains\Group\Models\GroupMember;
use App\Domains\Identity\Enums\AccountStatus;
use App\Domains\Identity\Enums\Gender;
use App\Domains\Identity\Enums\OrgType;
use App\Domains\Identity\Enums\PhotoStatus;
use App\Domains\Identity\Enums\ProfileStatus;
use App\Domains\Identity\Enums\RegisteredRole;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Notification\Models\Notification;
use App\Domains\Payment\Models\PaymentMethod;
use App\Domains\Safety\Models\BlockedUser;
use App\Domains\Safety\Models\EmergencyContact;
use App\Domains\Safety\Models\Incident;
use App\Domains\Verification\Models\TrustScore;
use App\Domains\Verification\Models\UserVerification;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * One account per person (Bible §1.4). There is deliberately no `password`
 * column: authentication is phone + OTP and nothing else.
 *
 * 🔴 What this account may DO is `user_capabilities`, not a column here.
 * `registered_role` records the intent declared once at sign-up and is
 * immutable history; the capability rows are the live authority. Driver
 * capability still requires an approved `DriverProfile` on top — enrolling
 * says what the person came for, not that they have been checked.
 *
 * (A local PIN was described here until the PIN left the MVP with Feature 01
 * v3 §10. Nothing on the server ever saw it, and nothing asks for one now.)
 */
#[Fillable([
    'phone_e164', 'full_name', 'public_first_name', 'profile_photo_path',
    'gender', 'date_of_birth', 'org_type', 'organization_id',
    'registered_role', 'preferred_language',
])]
// Hidden by DEFAULT so an accidental `return $user;` can never leak them
// (pitfall #21/#30). `gender` is never exposed about anyone else; only the
// account's own UserResource returns it. The other two are context-dependent: a Resource showing someone their OWN
// profile opts back in explicitly with ->makeVisible(), which keeps the
// exposure decision auditable in one place instead of hoping every future
// Resource remembers to strip them.
#[Hidden(['gender', 'phone_e164', 'full_name', 'date_of_birth', 'photo_path'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasUlids, Notifiable, SoftDeletes;

    protected static function booted(): void
    {
        static::created(fn (self $user) => UserState::ensure((string) $user->getKey()));
    }

    protected function casts(): array
    {
        return [
            'phone_verified_at' => 'datetime',
            'photo_status' => PhotoStatus::class,
            'photo_submitted_at' => 'datetime',
            'photo_checked_at' => 'datetime',
            'date_of_birth' => 'date',
            'gender' => Gender::class,
            'account_status' => AccountStatus::class,
            'profile_status' => ProfileStatus::class,
            'registered_role' => RegisteredRole::class,
            'initial_role_selected_at' => 'datetime',
            'org_type' => OrgType::class,
            'trust_level' => 'integer',
            'auto_share_trips' => 'boolean',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    /**
     * What this account is enrolled to do. Includes withdrawn rows — callers that mean "what may
     * she do now" use `->active()` on {@see UserCapability}, which is a scope precisely so the
     * three readers of this cannot disagree.
     */
    public function capabilities(): HasMany
    {
        return $this->hasMany(UserCapability::class);
    }

    /**
     * Cross-device UI state. Absent until something is chosen, so every reader must handle null —
     * a person who has never set a preference is the normal case, not an error.
     */
    public function preference(): HasOne
    {
        return $this->hasOne(UserPreference::class);
    }

    public function authSessions(): HasMany
    {
        return $this->hasMany(AuthSession::class);
    }

    public function securityEvents(): HasMany
    {
        return $this->hasMany(SecurityEvent::class);
    }

    public function consents(): HasMany
    {
        return $this->hasMany(UserConsent::class);
    }

    public function places(): HasMany
    {
        return $this->hasMany(UserPlace::class);
    }

    public function verifications(): HasMany
    {
        return $this->hasMany(UserVerification::class);
    }

    public function trustScore(): HasOne
    {
        return $this->hasOne(TrustScore::class);
    }

    /**
     * Reports filed ABOUT this person. Staff-side only: no member-facing endpoint may read
     * this direction (IncidentResource never names the subject to anybody).
     */
    public function reportsAbout(): HasMany
    {
        return $this->hasMany(Incident::class, 'reported_user_id');
    }

    /**
     * Every time staff put this account on hold, newest last. See AccountSuspension.
     */
    public function suspensions(): HasMany
    {
        return $this->hasMany(AccountSuspension::class);
    }

    /**
     * The hold in force right now, if any — the one screen 35 shows.
     */
    public function activeSuspension(): HasOne
    {
        return $this->hasOne(AccountSuspension::class)->whereNull('lifted_at')->latestOfMany('suspended_at');
    }

    /**
     * 🔒 A permanent ban, the only hold that keeps the Account restricted screen (AUTH-19,
     * follow-up F1-3). A suspension — conduct or otherwise — stays in the app.
     *
     * An account suspended before holds were recorded has no row to say either way, and is
     * treated as a suspension: the narrower reading, since the banner still blocks every write.
     */
    public function isBanned(): bool
    {
        return $this->account_status === AccountStatus::Suspended
            && $this->activeSuspension?->is_permanent === true;
    }

    public function driverProfile(): HasOne
    {
        return $this->hasOne(DriverProfile::class, 'user_id');
    }

    public function groupMemberships(): HasMany
    {
        return $this->hasMany(GroupMember::class);
    }

    public function commuteDemands(): HasMany
    {
        return $this->hasMany(CommuteDemand::class, 'passenger_user_id');
    }

    public function seatRequests(): HasMany
    {
        return $this->hasMany(SeatRequest::class, 'passenger_user_id');
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class, 'passenger_user_id');
    }

    public function paymentMethods(): HasMany
    {
        return $this->hasMany(PaymentMethod::class);
    }

    public function emergencyContacts(): HasMany
    {
        return $this->hasMany(EmergencyContact::class);
    }

    public function blockedUsers(): HasMany
    {
        return $this->hasMany(BlockedUser::class, 'blocker_user_id');
    }

    /**
     * Overrides Notifiable's own `notifications()` (which points at
     * Laravel's built-in `DatabaseNotification`) — Rafeeq uses its own
     * notification schema, not the framework's default one.
     */
    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class);
    }

    public function stats(): HasOne
    {
        return $this->hasOne(UserStat::class);
    }

    public function isActive(): bool
    {
        return $this->account_status === AccountStatus::Active;
    }
}
