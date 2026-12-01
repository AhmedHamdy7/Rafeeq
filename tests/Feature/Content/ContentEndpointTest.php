<?php

use App\Domains\Admin\Models\ContentPage;
use Database\Seeders\HelpTopicsSeeder;

/**
 * GET /v1/content/{key}: the texts staff write on the dashboard, for Help & legal.
 */
it('returns a written text in both languages with its version', function () {
    $this->token = verifiedPassenger('01112229911');
    ContentPage::factory()->create(['key' => 'support_contact', 'body_ar' => 'واتساب', 'body_en' => 'WhatsApp', 'version' => 3]);

    $this->withToken($this->token)->getJson('/api/v1/content/support_contact')
        ->assertOk()
        ->assertJsonPath('data.key', 'support_contact')
        ->assertJsonPath('data.version', 3)
        ->assertJsonPath('data.ar', 'واتساب')
        ->assertJsonPath('data.en', 'WhatsApp');
});

it('answers 404 for a text nobody has written, and for an unknown key', function () {
    $this->token = verifiedPassenger('01112229911');
    $this->withToken($this->token)->getJson('/api/v1/content/terms')->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
    $this->withToken($this->token)->getJson('/api/v1/content/secrets')->assertNotFound();
});

it('is readable before sign-in, for terms, privacy and the help topics', function () {
    foreach (['terms', 'privacy', 'help_verification', 'help_contributions', 'help_cancellations'] as $key) {
        ContentPage::factory()->create(['key' => $key, 'body_ar' => 'ع', 'body_en' => 'e']);
        $this->getJson("/api/v1/content/{$key}")->assertOk()->assertJsonPath('data.key', $key)->assertJsonPath('data.en', 'e');
    }
});

it('serves the nine help topics from their seeder without touching a text staff already wrote', function () {
    ContentPage::factory()->create(['key' => 'help_price', 'body_ar' => 'ع', 'body_en' => 'written by staff']);

    $this->seed(HelpTopicsSeeder::class);

    foreach (array_keys(HelpTopicsSeeder::TOPICS) as $key) {
        expect(ContentPage::KEYS)->toContain($key);
        $this->getJson("/api/v1/content/{$key}")->assertOk()->assertJsonPath('data.key', $key);
    }

    $this->getJson('/api/v1/content/help_price')->assertJsonPath('data.en', 'written by staff');
    $this->getJson('/api/v1/content/help_seat_requests')
        ->assertJsonPath('data.en', HelpTopicsSeeder::TOPICS['help_seat_requests']['en'])
        ->assertJsonPath('data.version', 1);

    foreach (HelpTopicsSeeder::TOPICS as $text) {
        expect(strtolower($text['en']))->not->toContain('commute')
            ->and($text['ar'])->not->toContain('مشوار');
    }
});
