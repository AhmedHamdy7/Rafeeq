<?php

namespace App\Domains\Admin\Actions;

use App\Domains\Admin\Enums\AdminPermission;
use App\Domains\Admin\Enums\SupportTicketPriority;
use App\Domains\Admin\Models\AdminUser;
use App\Domains\Admin\Models\MemberNote;
use App\Domains\Admin\Models\SupportTicket;
use App\Domains\Admin\Support\AdminActionLog;
use App\Domains\Commute\Actions\ChangeCommuteStatusAction;
use App\Domains\Identity\Enums\Gender;
use App\Domains\Identity\Models\OtpChallenge;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Payment\Enums\DebtEntryType;
use App\Domains\Payment\Enums\DebtSide;
use App\Domains\Payment\Support\DebtLedger;
use App\Domains\Payment\Support\DebtStanding;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The user detail's "More actions" (D16, D17, D18, D22). Each checks its own permission,
 * asks for a reason, and writes one audit row with what it changed.
 *
 * - correct()       D17 · fix name, gender or date of birth. A woman changed to another
 *                    gender has her women-only commutes paused for review (COM-45), the same
 *                    way the app does it when she changes it herself.
 * - writeOff()      D18 · forgive everything owed on one side, as a write_off ledger line.
 * - unlockSignIn()  D22 · lift the sign-in code lock on her number now, not at its expiry.
 * - escalate()      D16 · a support case for an Admin, with the note on the member.
 * - message()       D19 · a message in her app inbox (never a push), kept in the audit log.
 */
final class ManageMemberAction
{
    /**
     * @param  array{full_name?: string, gender?: string, date_of_birth?: string}  $changes
     */
    public function correct(AdminUser $by, User $user, array $changes, string $reason): User
    {
        $this->authorize($by, AdminPermission::MemberSuspend);

        $before = [];
        $after = [];

        foreach (['full_name', 'gender', 'date_of_birth'] as $field) {
            if (! array_key_exists($field, $changes) || $changes[$field] === null || $changes[$field] === '') {
                continue;
            }

            $old = $user->{$field};
            $old = $old instanceof \BackedEnum ? $old->value : ($old instanceof \DateTimeInterface ? $old->format('Y-m-d') : $old);
            $new = $field === 'gender' ? Gender::from($changes[$field])->value : trim((string) $changes[$field]);

            if ((string) $old !== (string) $new) {
                $before[$field] = $old;
                $after[$field] = $new;
            }
        }

        if ($after === []) {
            throw ValidationException::withMessages(['correct' => __('admin/actions.nothing_changed')]);
        }

        return DB::transaction(function () use ($by, $user, $before, $after, $reason) {
            $wasWoman = $user->gender === Gender::Woman;

            $user->forceFill($after)->save();

            if ($wasWoman && $user->refresh()->gender !== Gender::Woman) {
                app(ChangeCommuteStatusAction::class)->pauseWomenOnlyForReview((string) $user->id);
            }

            AdminActionLog::record($by, 'member.correct', $user, $before, $after, $reason);

            return $user;
        });
    }

    public function writeOff(AdminUser $by, User $user, DebtSide $side, string $reason): int
    {
        $this->authorize($by, AdminPermission::DebtManage);

        $owed = DebtStanding::of($user, $side)->owedPiastres();

        if ($owed === 0) {
            throw ValidationException::withMessages(['debt' => __('admin/actions.nothing_owed')]);
        }

        DB::transaction(function () use ($by, $user, $side, $owed, $reason) {
            DebtLedger::record(
                $user->getKey(),
                $side,
                DebtEntryType::WriteOff,
                -$owed,
                'staff_write_off',
                adminId: $by->id,
                meta: ['note' => $reason],
            );

            AdminActionLog::record($by, 'debt.write_off', $user, ['owed_piastres' => $owed, 'side' => $side->value], ['owed_piastres' => 0], $reason);
        });

        return $owed;
    }

    public function unlockSignIn(AdminUser $by, User $user, string $reason): int
    {
        $this->authorize($by, AdminPermission::MemberSuspend);

        return DB::transaction(function () use ($by, $user, $reason) {
            $lifted = OtpChallenge::query()
                ->where('phone_e164', $user->phone_e164)
                ->where('locked_until', '>', now())
                ->update(['locked_until' => now()]);

            if ($lifted === 0) {
                throw ValidationException::withMessages(['unlock' => __('admin/actions.not_locked')]);
            }

            AdminActionLog::record($by, 'account.unlock_sign_in', $user, null, ['locks_lifted' => $lifted], $reason);

            return $lifted;
        });
    }

    public function escalate(AdminUser $by, User $user, string $note): SupportTicket
    {
        $this->authorize($by, AdminPermission::MemberView);

        return DB::transaction(function () use ($by, $user, $note) {
            $ticket = SupportTicket::query()->create([
                'user_id' => $user->id,
                'category' => 'escalation',
                'priority' => SupportTicketPriority::High,
                'sla_due_at' => CarbonImmutable::now()->addHours(4),
                'related_entity_type' => 'user',
                'related_entity_id' => $user->id,
            ]);

            MemberNote::query()->create(['user_id' => $user->id, 'admin_id' => $by->id, 'body' => __('admin/actions.escalated_note', ['note' => trim($note)])]);

            AdminActionLog::record($by, 'member.escalate', $user, null, ['ticket' => $ticket->id], $note);

            return $ticket;
        });
    }

    /** Whether her number is locked out of sign-in right now. */
    public static function isSignInLocked(User $user): bool
    {
        return OtpChallenge::query()->where('phone_e164', $user->phone_e164)->where('locked_until', '>', now())->exists();
    }

    /**
     * D19 · staff write to one member. It lands in her inbox like any notification (type
     * `staff_message`, which she cannot switch off). The full text is kept in the audit log.
     *
     * A push only when staff ask for one (`$push`), and even then only between PUSH_FROM and
     * PUSH_UNTIL, Cairo time — the reason D19 kept it inbox-only still holds: a person on the
     * team must not be able to wake somebody up. Outside those hours it goes to the inbox alone.
     *
     * @return bool whether it also went out as a push
     */
    public function message(AdminUser $by, User $user, string $title, string $body, bool $push = false): bool
    {
        $this->authorize($by, AdminPermission::MemberView);

        $title = trim($title);
        $body = trim($body);
        $pushed = $push && self::mayPushNow();

        DB::transaction(function () use ($by, $user, $title, $body, $pushed): void {
            Notifier::send($user, NotificationType::StaffMessage, params: ['title' => $title, 'body' => $body], quiet: ! $pushed);
            AdminActionLog::record($by, 'member.message', $user, null, ['title' => $title, 'body' => $body, 'push' => $pushed]);
        });

        return $pushed;
    }

    public const int PUSH_FROM = 9;

    public const int PUSH_UNTIL = 21;

    /** Daytime in Cairo: when a message from the team may make a phone buzz. */
    public static function mayPushNow(): bool
    {
        $hour = now('Africa/Cairo')->hour;

        return $hour >= self::PUSH_FROM && $hour < self::PUSH_UNTIL;
    }

    /**
     * D20 · a formal warning (ADM-05, SAFE-05). It reaches her inbox as a staff message titled
     * "A warning from RAFEEQ" in her language, never as a push, and is kept in the audit log with
     * the team's reason, which she does not see. It changes nothing else: no fee, no score, no
     * suspension. What a warning leads to is the monthly review's decision (Q-072).
     */
    public function warn(AdminUser $by, User $user, string $text, string $reason): void
    {
        $this->authorize($by, AdminPermission::MemberSuspend);

        $text = trim($text);
        $title = __('admin/actions.warning_title', locale: $user->preferred_language === 'en' ? 'en' : 'ar');

        DB::transaction(function () use ($by, $user, $text, $title, $reason): void {
            Notifier::send($user, NotificationType::StaffMessage, params: ['title' => $title, 'body' => $text], quiet: true);
            AdminActionLog::record($by, 'member.warn', $user, null, ['title' => $title, 'body' => $text], trim($reason));
        });
    }

    private function authorize(AdminUser $by, AdminPermission $permission): void
    {
        if (! $by->can($permission->value)) {
            throw new AuthorizationException;
        }
    }
}
