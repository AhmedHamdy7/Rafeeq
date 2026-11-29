<?php

use App\Domains\Verification\Support\PaperText;
use App\Domains\Verification\Support\PaperTextParser;

const ARABIC_CAR_LICENCE = <<<'TXT'
جمهورية مصر العربية
رخصة تسيير سيارة خاصة
المالك: نور حسن علي
رقم اللوحة: ن ص ر ١٢٣٤
الماركة: تويوتا
الطراز: كورولا
الموديل: ٢٠١٩
اللون: فضي
عدد الركاب: ٤
تاريخ التحرير: ٢٠٢٤/٠٣/٠٢
نهاية الترخيص: ٢٠٢٧/٠٣/٠١
TXT;

it('reads an Arabic car licence with Arabic digits', function () {
    expect(PaperTextParser::parse(ARABIC_CAR_LICENCE, 'car_licence'))->toBe([
        'expiresOn' => '2027-03-01',
        'make' => 'تويوتا',
        'model' => 'كورولا',
        'colour' => 'فضي',
        'seats' => 4,
        'plate' => 'ن ص ر 1234',
    ]);
});

it('reads an English car licence with labels and values on separate lines', function () {
    $text = "VEHICLE LICENCE\nPlate Number\nABC 1234\nMake\nToyota\nModel: Corolla\nColour: Silver\nSeats: 5\nIssue date 02/03/2024\nValid until 01/03/2027";

    expect(PaperTextParser::parse($text, 'car_licence'))->toBe([
        'expiresOn' => '2027-03-01',
        'make' => 'Toyota',
        'model' => 'Corolla',
        'colour' => 'Silver',
        'seats' => 5,
        'plate' => 'ABC 1234',
    ]);
});

it('finds an Egyptian plate that has no label', function () {
    expect(PaperTextParser::parse("رخصة تسيير\nس ط ع 987\nاللون: أبيض", 'car_licence'))
        ->toMatchArray(['plate' => 'س ط ع 987', 'colour' => 'أبيض']);
});

it('takes the date beside the end-date label even when a later date is printed', function () {
    expect(PaperTextParser::parse("صالحة حتى 05/06/2026\nطبعت في 09/09/2029", 'driving_licence')['expiresOn'])->toBe('2026-06-05');
});

it('takes the latest of several unlabelled dates, and none when there is only one', function () {
    expect(PaperTextParser::parse("2020-01-10\n2030-01-09", 'driving_licence')['expiresOn'])->toBe('2030-01-09')
        ->and(PaperTextParser::parse('Date of birth 10/01/1990', 'driving_licence')['expiresOn'])->toBeNull();
});

it('reads car details only from a car licence', function () {
    expect(PaperTextParser::parse(ARABIC_CAR_LICENCE, 'driving_licence'))->toMatchArray([
        'expiresOn' => '2027-03-01', 'make' => null, 'model' => null, 'colour' => null, 'seats' => null, 'plate' => null,
    ]);
});

it('answers nothing for text it cannot use', function () {
    expect(array_filter(PaperTextParser::parse("smudge ??\n31/02/2027\nSeats: many\nPlate: —", 'car_licence')))->toBe([]);
});

it('does not take the next label as a missing value', function () {
    expect(PaperTextParser::parse("الماركة\nاللون: أحمر", 'car_licence'))->toMatchArray(['make' => null, 'colour' => 'أحمر']);
});

it('compares plates whatever the spacing and digits', function () {
    expect(PaperText::key('ن ص ر ١٢٣٤'))->toBe(PaperText::key('نصر-1234'))
        ->and(PaperText::key('abc 1234'))->toBe(PaperText::key('ABC1234'))
        ->and(PaperText::key('ABC 1234'))->not->toBe(PaperText::key('ABC 1235'));
});

it('finds a name only when every part of it is printed', function () {
    expect(PaperText::names(ARABIC_CAR_LICENCE, 'نور حسن'))->toBeTrue()
        ->and(PaperText::names(ARABIC_CAR_LICENCE, 'نور محمود'))->toBeFalse()
        ->and(PaperText::names(ARABIC_CAR_LICENCE, 'نور'))->toBeFalse();
});
