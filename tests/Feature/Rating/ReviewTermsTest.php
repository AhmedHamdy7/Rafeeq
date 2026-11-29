<?php

use App\Domains\Admin\Models\ContentPage;

function reviewTermsMigration(): object
{
    return require database_path('migrations/2026_11_29_110100_add_review_names_to_terms_and_privacy.php');
}

it('tells members in the terms and the privacy text that reviews show a first name and a relative date', function () {
    ContentPage::factory()->create(['key' => 'terms', 'body_en' => 'Terms.', 'body_ar' => 'الشروط.', 'version' => 3]);
    ContentPage::factory()->create(['key' => 'privacy', 'body_en' => 'Privacy.', 'body_ar' => 'الخصوصية.', 'version' => 1]);

    reviewTermsMigration()->up();
    reviewTermsMigration()->up();

    $terms = test()->getJson('/api/v1/content/terms')->assertOk()->json('data');
    $privacy = test()->getJson('/api/v1/content/privacy')->assertOk()->json('data');

    expect($terms['version'])->toBe(4)
        ->and($terms['en'])->toStartWith('Terms.')
        ->toContain('first name and when it was written (this week, last week, or the month)')
        ->and($terms['ar'])->toContain('الاسم الأول')
        ->and($privacy['version'])->toBe(2)
        ->and($privacy['en'])->toContain('your first name and when it was written')
        ->and($privacy['ar'])->toContain('باسمك الأول');

    reviewTermsMigration()->down();

    expect(ContentPage::query()->find('terms')->body_en)->toBe('Terms.')
        ->and(ContentPage::query()->find('privacy')->body_ar)->toBe('الخصوصية.');
});

it('leaves a text staff have not written yet alone', function () {
    reviewTermsMigration()->up();

    expect(ContentPage::query()->count())->toBe(0);
});
