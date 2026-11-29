<?php

use App\Domains\Admin\Enums\AdminRole;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Models\Notification;
use App\Domains\Support\Models\SupportConversation;
use App\Domains\Support\Models\SupportMessage;
use App\Livewire\Admin\SupportChats;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('documents');
    $this->token = passenger('01112224455');
    $this->user = User::query()->where('phone_e164', '+201112224455')->sole();
});

it('opens one support conversation per member with the expected reply time (A-10)', function () {
    $first = test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/support/conversation')->assertOk()->json('data');
    $again = test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/support/conversation')->assertOk()->json('data');

    expect($first['id'])->toBe($again['id'])
        ->and($first['unreadCount'])->toBe(0)
        ->and($first['expectedReplyMinutes'])->toBeInt()
        ->and(SupportConversation::query()->where('user_id', $this->user->id)->count())->toBe(1);
});

it('sends a member message with an optional photo and context', function () {
    $sent = test()->flushHeaders()->withToken($this->token)->post('/api/v1/support/conversation/messages', [
        'body' => 'My driver did not come',
        'context' => 'trip:123',
        'image' => UploadedFile::fake()->image('shot.jpg', 400, 400),
    ], ['Accept' => 'application/json'])->assertCreated()->json('data');

    expect($sent)->toMatchArray(['mine' => true, 'body' => 'My driver did not come', 'hasImage' => true, 'context' => 'trip:123']);

    test()->flushHeaders()->withToken($this->token)->postJson('/api/v1/support/conversation/messages', [])->assertStatus(422);
});

it('lets staff answer from the dashboard and the member reads it', function () {
    test()->flushHeaders()->withToken($this->token)->postJson('/api/v1/support/conversation/messages', ['body' => 'Hello'])->assertCreated();
    $conversation = SupportConversation::query()->where('user_id', $this->user->id)->sole();

    actingAsAdmin(adminWithRole(AdminRole::Support));

    Livewire::test(SupportChats::class)
        ->assertSee($this->user->full_name)
        ->call('open', $conversation->id)
        ->assertSee('Hello')
        ->set('reply', 'We are on it')
        ->call('send')
        ->assertHasNoErrors();

    expect(SupportMessage::query()->where('author', SupportMessage::STAFF)->value('body'))->toBe('We are on it')
        ->and(Notification::query()->where('user_id', $this->user->id)->where('type', 'support_reply')->exists())->toBeTrue();

    expect(test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/support/conversation')->json('data.unreadCount'))->toBe(1);

    $messages = test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/support/conversation/messages')->assertOk()->json('data');

    expect($messages[0])->toMatchArray(['mine' => false, 'body' => 'We are on it'])
        ->and(test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/support/conversation')->json('data.unreadCount'))->toBe(0);
});

it('keeps the support chat away from staff without the support permission', function () {
    actingAsAdmin(adminWithRole(AdminRole::Finance));

    Livewire::test(SupportChats::class)->assertForbidden();
});

it('requires a reply before sending', function () {
    $conversation = SupportConversation::factory()->create(['user_id' => $this->user->id]);
    actingAsAdmin(adminWithRole(AdminRole::Support));

    Livewire::test(SupportChats::class)
        ->call('open', $conversation->id)
        ->set('reply', '')
        ->call('send')
        ->assertHasErrors(['reply' => 'required']);
});
