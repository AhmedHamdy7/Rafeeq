<?php

namespace App\Livewire\Admin;

use App\Domains\Admin\Enums\AdminPermission;
use App\Domains\Identity\Enums\OtpStatus;
use App\Domains\Identity\Models\OtpChallenge;
use App\Domains\Shared\ValueObjects\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Throwable;

/**
 * OTP LOGS: every sign-in code requested in the last days — how many were asked for, how many
 * worked, and for one number, what happened to each of its codes. The answer to "I never got
 * the code".
 *
 * `member.view` — support, operations, verification and safety all field that question.
 *
 * 🔒 What is shown: the number masked to its last four digits, the purpose, the status, attempts
 * and resends, and Akedly's reference (to look the send up in Akedly's own logs). Never the
 * code — only its hash is stored — and never the IP or device, which are kept hashed.
 * Searching needs the FULL number, so the page cannot be used to browse who signs in.
 *
 * Codes are pruned after 7 days (OtpChallenge::prunable), so the report covers at most that.
 */
#[Layout('components.layouts.admin')]
class OtpLogs extends Component
{
    use WithPagination;

    public const array RANGES = ['today' => 0, '24h' => 1, '7d' => 7];

    #[Url(as: 'range', except: '24h')]
    public string $range = '24h';

    #[Url(as: 'status', except: '')]
    public string $status = '';

    #[Url(as: 'phone', except: '')]
    public string $phone = '';

    public function mount(): void
    {
        abort_unless(Auth::guard('admin')->user()?->can(AdminPermission::MemberView->value) === true, 403);
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    /** The full number in E.164, or null when what was typed is not a phone number. */
    private function searchedPhone(): ?string
    {
        if (trim($this->phone) === '') {
            return null;
        }

        try {
            return PhoneNumber::fromRaw(trim($this->phone))->e164;
        } catch (Throwable) {
            return null;
        }
    }

    private function since(): CarbonImmutable
    {
        $days = self::RANGES[$this->range] ?? 1;

        return $days === 0
            ? CarbonImmutable::now('Africa/Cairo')->startOfDay()->utc()
            : CarbonImmutable::now()->subDays($days);
    }

    public static function mask(string $e164): string
    {
        // +201112498878 → +20 111 *** 8878: enough to tell two numbers apart, not to dial one.
        return strlen($e164) > 8
            ? substr($e164, 0, 3).' '.substr($e164, 3, 3).' *** '.substr($e164, -4)
            : '***'.substr($e164, -4);
    }

    public function render()
    {
        $since = $this->since();
        $phone = $this->searchedPhone();
        $badPhone = trim($this->phone) !== '' && $phone === null;

        $base = fn (): Builder => OtpChallenge::query()
            ->where('created_at', '>=', $since)
            ->when($phone !== null, fn (Builder $q) => $q->where('phone_e164', $phone));

        $counts = $base()
            ->selectRaw('status, COUNT(*) as n')
            ->groupBy('status')
            ->pluck('n', 'status')
            ->map(fn ($n) => (int) $n);

        $total = (int) $counts->sum();
        $verified = $counts->get(OtpStatus::Verified->value, 0);

        $rows = $badPhone ? null : $base()
            ->when(in_array($this->status, array_column(OtpStatus::cases(), 'value'), true), fn (Builder $q) => $q->where('status', $this->status))
            ->latest('created_at')
            ->latest('id')
            ->paginate(30);

        return view('livewire.admin.otp-logs', [
            'rows' => $rows,
            'badPhone' => $badPhone,
            'searching' => $phone !== null,
            'stats' => [
                'total' => $total,
                'verified' => $verified,
                'rate' => $total > 0 ? (int) round($verified / $total * 100) : null,
                'pending' => $counts->get(OtpStatus::Pending->value, 0),
                'expired' => $counts->get(OtpStatus::Expired->value, 0),
                'blocked' => $counts->get(OtpStatus::Blocked->value, 0),
                // Asked for but never handed to Akedly: no provider reference came back.
                'unsent' => $base()->whereNull('provider_reference')->where('status', '!=', OtpStatus::Verified->value)->count(),
            ],
            'driver' => (string) config('rafeeq.auth.otp.driver'),
        ])->title(__('admin/otp_logs.title'));
    }
}
