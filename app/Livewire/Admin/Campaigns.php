<?php

namespace App\Livewire\Admin;

use App\Domains\Admin\Enums\AdminPermission;
use App\Domains\Admin\Enums\AnnouncementAudience;
use App\Domains\Admin\Models\AdminUser;
use App\Domains\Admin\Models\Announcement;
use App\Domains\Admin\Support\AdminActionLog;
use App\Domains\Campaign\Enums\CampaignKind;
use App\Domains\Campaign\Enums\CampaignPurpose;
use App\Domains\Campaign\Enums\CampaignTrigger;
use App\Domains\Campaign\Models\Campaign;
use App\Domains\Campaign\Support\CampaignRunner;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * CAMPAIGNS: notifications that send themselves — once at a time, on chosen weekdays, or to each
 * member who comes to match a trigger (signed up and never booked, gone quiet, approved driver
 * with no commute).
 *
 * `settings.manage` (super admin), like announcements' sending side. Every create, pause, resume
 * and delete is audited. A campaign that has reached anybody cannot be deleted, only paused, so
 * its numbers stay.
 */
#[Layout('components.layouts.admin')]
class Campaigns extends Component
{
    public bool $composing = false;

    public string $name = '';

    public string $kind = 'once';

    public string $purpose = 'service';

    public string $audience = 'everyone';

    public string $trigger = 'signed_up_no_booking';

    public string $triggerDays = '3';

    /** Cairo wall clock from <input type="datetime-local">; empty means "now". */
    public string $scheduleAt = '';

    /** @var array<int, string> weekday numbers, 0 = Sunday */
    public array $days = ['4'];

    public string $sendTime = '10:00';

    public string $titleAr = '';

    public string $titleEn = '';

    public string $bodyAr = '';

    public string $bodyEn = '';

    public string $link = '';

    public bool $push = true;

    public function mount(): void
    {
        $this->authorizeTo();
    }

    public function save(): void
    {
        $this->authorizeTo();

        $this->validate([
            'name' => ['required', 'string', 'max:120'],
            'kind' => ['required', Rule::enum(CampaignKind::class)],
            'purpose' => ['required', Rule::enum(CampaignPurpose::class)],
            'audience' => ['required', Rule::enum(AnnouncementAudience::class)],
            'trigger' => ['required_if:kind,trigger', Rule::enum(CampaignTrigger::class)],
            'triggerDays' => ['required_if:kind,trigger', 'nullable', 'integer', 'min:1', 'max:365'],
            'scheduleAt' => ['nullable', 'date'],
            'days' => ['required_if:kind,recurring', 'array'],
            'days.*' => ['integer', 'min:0', 'max:6'],
            'sendTime' => ['required_if:kind,recurring', 'nullable', 'date_format:H:i'],
            'titleAr' => ['required', 'string', 'max:120'],
            'titleEn' => ['required', 'string', 'max:120'],
            'bodyAr' => ['required', 'string', 'max:1000'],
            'bodyEn' => ['required', 'string', 'max:1000'],
            'link' => ['nullable', 'string', Rule::in(Announcement::LINKS)],
        ], attributes: [
            'name' => __('admin/campaigns.name'),
            'titleAr' => __('admin/communication.title_ar'),
            'titleEn' => __('admin/communication.title_en'),
            'bodyAr' => __('admin/campaigns.body_ar'),
            'bodyEn' => __('admin/campaigns.body_en'),
            'days' => __('admin/campaigns.days'),
            'sendTime' => __('admin/campaigns.send_time'),
            'triggerDays' => __('admin/campaigns.trigger_days'),
        ]);

        if ($this->kind === 'recurring' && $this->days === []) {
            $this->addError('days', __('admin/campaigns.pick_a_day'));

            return;
        }

        $admin = $this->admin();

        $campaign = DB::transaction(function () use ($admin): Campaign {
            $campaign = Campaign::query()->create($this->attributes() + ['created_by' => $admin->id, 'active' => true]);

            AdminActionLog::record($admin, 'campaign.create', $campaign, after: [
                'name' => $campaign->name,
                'kind' => $campaign->kind->value,
                'purpose' => $campaign->purpose->value,
                'audience' => $campaign->audience->value,
            ]);

            return $campaign;
        });

        session()->flash('status', __('admin/campaigns.saved', ['name' => $campaign->name]));

        $this->resetForm();
    }

    public function toggle(string $id): void
    {
        $this->authorizeTo();

        $campaign = Campaign::query()->findOrFail($id);
        abort_if($campaign->finished_at !== null, 409);

        $campaign->forceFill(['active' => ! $campaign->active])->save();

        AdminActionLog::record($this->admin(), $campaign->active ? 'campaign.resume' : 'campaign.pause', $campaign,
            before: ['active' => ! $campaign->active], after: ['active' => $campaign->active]);
    }

    public function delete(string $id): void
    {
        $this->authorizeTo();

        $campaign = Campaign::query()->findOrFail($id);
        // Once it has reached anybody it stays, so what was sent and to how many stays answerable.
        abort_if($campaign->sent_count > 0, 409);

        AdminActionLog::record($this->admin(), 'campaign.delete', $campaign, before: ['name' => $campaign->name]);
        $campaign->delete();
    }

    public function cancel(): void
    {
        $this->resetForm();
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(): array
    {
        $kind = CampaignKind::from($this->kind);

        return [
            'name' => trim($this->name),
            'kind' => $kind,
            'purpose' => CampaignPurpose::from($this->purpose),
            'audience' => AnnouncementAudience::from($this->audience),
            'trigger' => $kind === CampaignKind::Trigger ? CampaignTrigger::from($this->trigger) : null,
            'trigger_days' => $kind === CampaignKind::Trigger ? (int) $this->triggerDays : null,
            'scheduled_for' => $kind === CampaignKind::Once && trim($this->scheduleAt) !== ''
                ? CarbonImmutable::parse($this->scheduleAt, CampaignRunner::TIMEZONE)->utc()
                : ($kind === CampaignKind::Once ? now() : null),
            'days_mask' => $kind === CampaignKind::Recurring
                ? array_reduce($this->days, fn (int $mask, $day) => $mask | (1 << (int) $day), 0)
                : null,
            'send_time' => $kind === CampaignKind::Recurring ? $this->sendTime : null,
            'title_ar' => trim($this->titleAr),
            'title_en' => trim($this->titleEn),
            'body_ar' => trim($this->bodyAr),
            'body_en' => trim($this->bodyEn),
            'link' => $this->link !== '' ? $this->link : null,
            'push' => $this->push,
        ];
    }

    private function resetForm(): void
    {
        $this->resetValidation();
        $this->reset('composing', 'name', 'kind', 'purpose', 'audience', 'trigger', 'triggerDays', 'scheduleAt',
            'days', 'sendTime', 'titleAr', 'titleEn', 'bodyAr', 'bodyEn', 'link', 'push');
    }

    private function admin(): AdminUser
    {
        /** @var AdminUser */
        return Auth::guard('admin')->user();
    }

    private function authorizeTo(): void
    {
        abort_unless(Auth::guard('admin')->user()?->can(AdminPermission::SettingsManage->value) === true, 403);
    }

    public function render(CampaignRunner $runner)
    {
        $campaigns = Campaign::query()
            ->with('creator:id,name')
            ->withCount(['deliveries as read_count' => fn ($q) => $q->join('notifications', 'notifications.id', '=', 'campaign_deliveries.notification_id')->whereNotNull('notifications.read_at')])
            ->orderByDesc('active')
            ->latest()
            ->get();

        // The draft's reach right now, so staff see who they are about to message before saving.
        $estimate = null;

        if ($this->composing && CampaignKind::tryFrom($this->kind) && AnnouncementAudience::tryFrom($this->audience)) {
            $draft = new Campaign([
                'kind' => CampaignKind::from($this->kind),
                'audience' => AnnouncementAudience::from($this->audience),
                'trigger' => CampaignTrigger::tryFrom($this->trigger),
                'trigger_days' => max(1, (int) $this->triggerDays),
            ]);
            $estimate = $runner->estimate($draft);
        }

        return view('livewire.admin.campaigns', [
            'campaigns' => $campaigns,
            'estimate' => $estimate,
            'links' => Announcement::LINKS,
            'weekdays' => Campaign::WEEKDAYS,
        ])->title(__('admin/campaigns.title'));
    }
}
