<?php

use App\Domains\Admin\Enums\AdminRole;
use App\Domains\Admin\Models\AdminAction;
use App\Domains\Admin\Models\PlatformSetting;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Models\Notification;
use App\Domains\Outbox\Models\OutboxEvent;
use App\Domains\SupportChat\Events\SupportMessageSent;
use App\Domains\SupportChat\Models\SupportCannedReply;
use App\Domains\SupportChat\Models\SupportConversation;
use App\Domains\SupportChat\Models\SupportMessage;
use App\Domains\SupportChat\Support\SupportHours;
use App\Livewire\Admin\SupportChat as SupportChatPage;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * Support chat: the member's three endpoints, the out-of-hours auto-reply, and the dashboard page
 * where staff answer.
 */

/** Inside support hours (Cairo noon), so no auto-reply unless a test wants one. */
function supportChatAtNoon(): void
{
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-28 12:00', 'Africa/Cairo'));
    Carbon::setTestNow(Carbon::parse('2026-11-28 12:00', 'Africa/Cairo'));
}

afterEach(function () {
    CarbonImmutable::setTestNow();
    Carbon::setTestNow();
});

it('shows an empty chat with the hours before she writes', function () {
    supportChatAtNoon();
    $token = verifiedPassenger('01112223344');

    $this->withToken($token)->getJson('/api/v1/support/chat')
        ->assertOk()
        ->assertJsonPath('data.conversation', null)
        ->assertJsonPath('data.messages', [])
        ->assertJsonPath('data.availability.open', true)
        ->assertJsonPath('data.availability.opensAt', '09:00')
        ->assertJsonPath('data.availability.closesAt', '21:00');
});

it('opens a conversation on her first message and keeps using it', function () {
    supportChatAtNoon();
    $token = verifiedPassenger('01112223344');

    $this->withToken($token)->postJson('/api/v1/support/chat/messages', ['body' => 'My driver did not come.'])
        ->assertStatus(201)
        ->assertJsonPath('data.sender', 'member')
        ->assertJsonPath('data.mine', true);

    $this->withToken($token)->postJson('/api/v1/support/chat/messages', ['body' => 'Booking from this morning.'])->assertStatus(201);

    expect(SupportConversation::query()->count())->toBe(1);

    $this->withToken($token)->getJson('/api/v1/support/chat')
        ->assertOk()
        ->assertJsonPath('data.conversation.status', 'open')
        ->assertJsonCount(2, 'data.messages')
        ->assertJsonPath('data.messages.0.body', 'My driver did not come.')
        ->assertJsonPath('data.messages.1.body', 'Booking from this morning.');
});

it('refuses an empty message', function () {
    $token = verifiedPassenger('01112223344');

    $this->withToken($token)->postJson('/api/v1/support/chat/messages', ['body' => '   '])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');
});

it('answers once outside support hours, not on every message', function () {
    Event::fake([SupportMessageSent::class]);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-28 23:30', 'Africa/Cairo'));
    Carbon::setTestNow(Carbon::parse('2026-11-28 23:30', 'Africa/Cairo'));
    $token = verifiedPassenger('01112223344');

    $this->withToken($token)->postJson('/api/v1/support/chat/messages', ['body' => 'Hello?'])->assertStatus(201);
    $this->withToken($token)->postJson('/api/v1/support/chat/messages', ['body' => 'Anyone there?'])->assertStatus(201);

    $messages = $this->withToken($token)->getJson('/api/v1/support/chat')->assertOk()->json('data.messages');

    expect(collect($messages)->where('sender', 'system'))->toHaveCount(1)
        ->and(collect($messages)->where('sender', 'member'))->toHaveCount(2);

    Event::assertDispatchedTimes(SupportMessageSent::class, 1);
});

it('follows the hours set on the dashboard, including a window past midnight', function () {
    PlatformSetting::query()->create(['setting_key' => 'support.chat_opens_hour', 'setting_value' => 20, 'value_type' => 'integer']);
    PlatformSetting::query()->create(['setting_key' => 'support.chat_closes_hour', 'setting_value' => 2, 'value_type' => 'integer']);

    expect(SupportHours::isOpen(CarbonImmutable::parse('2026-11-28 23:00', 'Africa/Cairo')))->toBeTrue()
        ->and(SupportHours::isOpen(CarbonImmutable::parse('2026-11-29 01:30', 'Africa/Cairo')))->toBeTrue()
        ->and(SupportHours::isOpen(CarbonImmutable::parse('2026-11-28 12:00', 'Africa/Cairo')))->toBeFalse();
});

it('is open to a suspended member', function () {
    supportChatAtNoon();
    $token = verifiedPassenger('01112223344');
    User::query()->where('phone_e164', '+201112223344')->update(['account_status' => 'suspended']);

    $this->withToken($token)->postJson('/api/v1/support/chat/messages', ['body' => 'Why was I suspended?'])->assertStatus(201);
});

// ---- Staff ---------------------------------------------------------------------------------

it('lets staff reply: live on her socket, as a notification, and in her chat', function () {
    supportChatAtNoon();
    Event::fake([SupportMessageSent::class]);
    $token = verifiedPassenger('01112223344');
    $this->withToken($token)->postJson('/api/v1/support/chat/messages', ['body' => 'Help please.'])->assertStatus(201);
    $conversation = SupportConversation::query()->sole();

    $agent = actingAsAdmin(adminWithRole(AdminRole::Support, ['name' => 'Mona Adel']));

    Livewire::test(SupportChatPage::class)
        ->assertSee('Help please.')
        ->call('select', $conversation->id)
        ->set('reply', 'Hi, checking your booking now.')
        ->call('send')
        ->assertHasNoErrors();

    $conversation->refresh();

    expect($conversation->assigned_admin_id)->toBe($agent->id)
        ->and($conversation->staff_unread_since)->toBeNull();

    Event::assertDispatched(SupportMessageSent::class, fn ($event) => $event->userId === $conversation->user_id && $event->message->body === 'Hi, checking your booking now.');

    expect(Notification::query()->where('user_id', $conversation->user_id)->where('type', NotificationType::SupportReply->value)->exists())->toBeTrue();

    $this->withToken($token)->getJson('/api/v1/support/chat')
        ->assertJsonPath('data.messages.1.sender', 'staff')
        // 🔒 First name only.
        ->assertJsonPath('data.messages.1.staffName', 'Mona')
        ->assertJsonPath('data.conversation.unread', 1);

    $this->withToken($token)->postJson('/api/v1/support/chat/read')->assertOk()->assertJsonPath('data.read', 1);
    $this->withToken($token)->getJson('/api/v1/support/chat')->assertJsonPath('data.conversation.unread', 0);
});

it('starts a new conversation when she writes after staff closed the last one', function () {
    supportChatAtNoon();
    $token = verifiedPassenger('01112223344');
    $this->withToken($token)->postJson('/api/v1/support/chat/messages', ['body' => 'First problem.'])->assertStatus(201);
    $first = SupportConversation::query()->sole();

    actingAsAdmin(adminWithRole(AdminRole::Support));
    Livewire::test(SupportChatPage::class)->call('select', $first->id)->call('close');

    expect($first->refresh()->status->value)->toBe('closed');

    $this->withToken($token)->postJson('/api/v1/support/chat/messages', ['body' => 'Second problem.'])->assertStatus(201);

    expect(SupportConversation::query()->count())->toBe(2);
});

it('puts a saved reply into the reply box', function () {
    actingAsAdmin(adminWithRole(AdminRole::Support));
    $canned = SupportCannedReply::factory()->create(['title' => 'Hi', 'body' => 'Welcome to YuGo support.']);

    Livewire::test(SupportChatPage::class)
        ->set('cannedTitle', 'Refund')
        ->set('cannedBody', 'Refunds take 3 working days.')
        ->call('saveCanned')
        ->assertHasNoErrors()
        ->call('useCanned', $canned->id)
        ->assertSet('reply', 'Welcome to YuGo support.');

    expect(SupportCannedReply::query()->count())->toBe(2);
});

it('lets operations read the chat but not answer it', function () {
    supportChatAtNoon();
    $token = verifiedPassenger('01112223344');
    $this->withToken($token)->postJson('/api/v1/support/chat/messages', ['body' => 'Help please.'])->assertStatus(201);
    $conversation = SupportConversation::query()->sole();

    actingAsAdmin(adminWithRole(AdminRole::Operations));

    Livewire::test(SupportChatPage::class)
        ->call('select', $conversation->id)
        ->assertSee('Help please.')
        ->set('reply', 'Trying to answer.')
        ->call('send')
        ->assertForbidden();
});

it('is closed to roles without ticket.view', function (AdminRole $role) {
    actingAsAdmin(adminWithRole($role));

    Livewire::test(SupportChatPage::class)->assertForbidden();
})->with([AdminRole::Finance, AdminRole::Verification]);

it('tells her how long a person usually takes to answer (A-10)', function () {
    supportChatAtNoon();
    $token = verifiedPassenger('01112223344');

    $this->withToken($token)->getJson('/api/v1/support/chat')->assertOk()->assertJsonPath('data.expectedReplyMinutes', 60);

    PlatformSetting::query()->create(['setting_key' => 'support.expected_reply_minutes', 'setting_value' => 15, 'value_type' => 'integer']);

    $this->withToken($token)->getJson('/api/v1/support/chat')->assertJsonPath('data.expectedReplyMinutes', 15);
});

it('takes a photo and what she is asking about, with or without text (A-10, D-09)', function () {
    Storage::fake('documents');
    supportChatAtNoon();
    $token = verifiedPassenger('01112223344');

    $this->withToken($token)->post('/api/v1/support/chat/messages', [
        'context' => 'verification:driving_licence',
        'image' => UploadedFile::fake()->image('licence.png', 400, 300),
    ], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.body', null)
        ->assertJsonPath('data.hasImage', true)
        ->assertJsonPath('data.context', 'verification:driving_licence');

    $this->withToken($token)->getJson('/api/v1/support/chat')
        ->assertJsonPath('data.messages.0.hasImage', true)
        ->assertJsonPath('data.messages.0.context', 'verification:driving_licence');

    $path = SupportMessage::query()->sole()->image_path;

    Storage::disk('documents')->assertExists($path);
    expect(getimagesizefromstring(Storage::disk('documents')->get($path))['mime'])->toBe('image/jpeg');

    $this->withToken($token)->postJson('/api/v1/support/chat/messages', ['context' => 'profile'])->assertStatus(422);
    $this->withToken($token)->postJson('/api/v1/support/chat/messages', ['body' => 'Hi', 'context' => str_repeat('a', 121)])->assertStatus(422);
});

it('shows staff the context and the photo, and audits each opening and reply', function () {
    Storage::fake('documents');
    supportChatAtNoon();
    $token = verifiedPassenger('01112223344');
    $this->withToken($token)->post('/api/v1/support/chat/messages', [
        'context' => 'verification:driving_licence',
        'image' => UploadedFile::fake()->image('licence.jpg', 400, 300),
    ], ['Accept' => 'application/json'])->assertCreated();
    $message = SupportMessage::query()->sole();

    actingAsAdmin(adminWithRole(AdminRole::Support));

    Livewire::test(SupportChatPage::class)
        ->assertSee(__('admin/support_chat.photo'))
        ->call('select', $message->conversation_id)
        ->assertSee('verification:driving_licence')
        ->assertSeeHtml(route('admin.files.support-image', $message->id))
        ->set('reply', 'We can see it.')
        ->call('send')
        ->assertHasNoErrors();

    $this->get(route('admin.files.support-image', $message->id))->assertOk();

    $reply = SupportMessage::query()->where('sender', 'staff')->sole();

    expect(AdminAction::query()->whereIn('action', ['support.reply', 'support.view_image'])->distinct()->count('action'))->toBe(2)
        ->and(OutboxEvent::query()->where('dedupe_key', "support_reply:{$reply->id}")->exists())->toBeTrue();
});
