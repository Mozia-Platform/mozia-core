<?php

use App\Models\User;
use App\Support\PrincipalDTO;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Plugins\Search\SearchService;

/**
 * DB-7, D1 Unicode (contract 4.4): the guaranteed repertoire matches identically on every
 * engine -- case-insensitive by simple lowercase mapping, accent-sensitive, no
 * normalisation -- and the documented exclusions answer without error or cross-field leak.
 *
 * Guaranteed: case pairs of Basic Latin, Latin-1 Supplement and Latin Extended-A letters,
 * Greek and Coptic (no final sigma), Cyrillic; caseless scripts and emoji literally.
 * Compatibility forms (`ª`, `º`, superscripts, `µ`, fullwidth letters) are not case pairs
 * and are not in the guaranteed set.
 */
function sutFixture(array $values): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $collection = Collection::factory()->create(['app_id' => $app->id, 'name' => 'unicode']);

    $ids = [];
    foreach ($values as $label => $value) {
        $ids[$label] = Record::factory()->create([
            'app_id' => $app->id,
            'collection_id' => $collection->id,
            'data' => ['value' => $value],
        ])->id;
    }

    return [$app, $ids];
}

/** @return array<int, int> */
function sutSearch(App $app, string $term): array
{
    $master = new PrincipalDTO(type: 'key', appId: $app->id, isMasterKey: true);

    return app(SearchService::class)->search($app, $term, limit: 100, principal: $master)['items']
        ->pluck('id')->sort()->values()->all();
}

dataset('sut case pairs', [
    'Basic Latin' => ['QUICK BROWN FOX', 'quick brown fox'],
    'Latin-1' => ['ÉCOLE ÀÇÑÖÜÞ', 'école àçñöüþ'],
    'Latin Extended-A' => ['ŁÓDŹ ĞŞŒĀ', 'łódź ğşœā'],
    'Greek' => ['ΑΘΗΝΑ ΆΈΉ', 'αθηνα άέή'],
    'Cyrillic' => ['МОСКВА ЁЖЩ', 'москва ёжщ'],
]);

test('case pairs of the guaranteed repertoire match in both directions', function (string $upper, string $lower): void {
    [$app, $ids] = sutFixture(['upper' => "x {$upper} x", 'lower' => "y {$lower} y"]);
    $both = [$ids['upper'], $ids['lower']];
    sort($both);

    expect(sutSearch($app, $upper))->toBe($both)
        ->and(sutSearch($app, $lower))->toBe($both)
        ->and(sutSearch($app, mb_substr($lower, 1, 3)))->toBe($both);
})->with('sut case pairs')->group('db-differential');

test('caseless scripts and emoji match literally', function (): void {
    [$app, $ids] = sutFixture(['cjk' => '東京タワー', 'emoji' => 'party 🎉 time', 'arabic' => 'مرحبا']);

    expect(sutSearch($app, '京タ'))->toBe([$ids['cjk']])
        ->and(sutSearch($app, '🎉'))->toBe([$ids['emoji']])
        ->and(sutSearch($app, 'رحب'))->toBe([$ids['arabic']])
        ->and(sutSearch($app, '🎊'))->toBe([]);
})->group('db-differential');

test('matching is accent-sensitive and does not normalise', function (): void {
    [$app, $ids] = sutFixture([
        'precomposed' => "caf\u{00E9}",
        'decomposed' => "cafe\u{0301}",
        'plain' => 'cafe',
    ]);

    expect(sutSearch($app, "caf\u{00E9}"))->toBe([$ids['precomposed']])
        ->and(sutSearch($app, "CAF\u{00C9}"))->toBe([$ids['precomposed']])
        ->and(sutSearch($app, "e\u{0301}"))->toBe([$ids['decomposed']]);

    // "cafe" is a prefix of the decomposed spelling (e + U+0301) but of nothing accented.
    expect(sutSearch($app, 'cafe'))->not->toContain($ids['precomposed']);
})->group('db-differential');

test('the documented exclusions answer without error and match only their own field', function (string $value, string $term): void {
    [$app, $ids] = sutFixture(['subject' => $value, 'other' => 'unrelated text']);

    $found = sutSearch($app, $term);

    expect(array_diff($found, [$ids['subject']]))->toBe([]);
})->with([
    'sharp s' => ['STRASSE straße', 'ẞ'],
    'capital sharp s' => ['GROẞ', 'ß'],
    'Turkic dotted I' => ['İSTANBUL', 'i̇stanbul'],
    'Turkic dotless i' => ['ılık', 'ILIK'],
    'final sigma' => ['ΟΔΟΣ', 'οδος'],
    'titlecase digraph' => ['ǅemal', 'ǆemal'],
])->group('db-differential');
