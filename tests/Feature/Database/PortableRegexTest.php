<?php

use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\Engine;
use App\Support\Query\QueryDTO;
use App\Support\Query\RecordQueryParser;
use App\Support\Query\Regex\PortableRegex;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Repositories\RecordRepository;

/**
 * D3 -- a portable `$regex` matches exactly what the reference says, on this engine.
 *
 * Every engine in CI runs this file against the same corpus, and every engine is compared
 * with the same oracle: PortableRegex::matches(), PHP PCRE over the value as this engine
 * stores it and reads it back. Equal to the oracle on PostgreSQL, MySQL and MariaDB means
 * equal to each other (PRB-12 pins the same on the bare servers).
 *
 * Strings only (PGC-3): a number, a boolean, a container, JSON null and a missing key never
 * match, whatever their rendering would.
 */
beforeEach(function (): void {
    $owner = \App\Models\User::factory()->create();
    $this->moziaApp = App::factory()->create(['owner_id' => $owner->id]);
    $this->collection = Collection::factory()->create(['app_id' => $this->moziaApp->id]);
    $this->repository = app(RecordRepository::class);
    $this->parser = app(RecordQueryParser::class);
});

/** @return array<string, mixed> label => stored value of `s` */
function prtSubjects(): array
{
    return [
        'empty' => '',
        'a' => 'a',
        'A' => 'A',
        'abc' => 'abc',
        'ABC' => 'ABC',
        'aaa' => 'aaa',
        'ab' => 'ab',
        'newline inside' => "a\nb",
        'trailing newline' => "line\n",
        'crlf' => "a\r\nb",
        'tab' => "tab\there",
        'precomposed' => 'é',
        'upper accented' => 'É',
        'decomposed' => "e\u{0301}",
        'emoji' => '😀',
        'dot' => 'a.b',
        'slash' => 'a/b',
        'hyphen' => 'a-b',
        'space' => 'a b',
        'digits' => '123',
        'braces' => 'x{2}',
        'brackets' => '[a]',
        'backslash' => '\\d',
        'name' => 'John Smith',
        // Never a match, whatever the pattern: not strings.
        'number' => 123,
        'float' => 1.5,
        'true' => true,
        'list' => ['a', 'b'],
        'object' => ['a' => 'abc'],
        'json null' => null,
    ];
}

/** @return array<int, string> */
function prtPatterns(): array
{
    return [
        '', '^$', 'a', 'A', '^a$', '^A$', '^.$', '^..$', 'a.b', '^a.b$', '^a..b$', 'b$', '^line$',
        'line$', "\n", "^a\r", '^tab.here$', 'é', 'É', '^e', '😀', '^.{1}$', '^[a-z]+$',
        '^[^a-z]+$', '[0-9]{3}', '^1', '^tr', '^a{2,3}$', 'a|é', '^(ab|c)+$', 'a+', 'a*', '\\.',
        'a\\/b', 'a/b', 'a\\-b', 'x\\{2\\}', '\\[a\\]', '\\\\d', ' ', '^J.*h$', 'abc|ABC', '(a)(b)',
        '^[A-Z][a-z]+ [A-Z]', '[.]', '[\\-/]', '^[^\\]]+$',
    ];
}

it('matches exactly what the reference matches, strings only', function (): void {
    $ids = [];
    foreach (prtSubjects() as $label => $value) {
        $ids[$label] = Record::query()->create([
            'app_id' => $this->moziaApp->id,
            'collection_id' => $this->collection->id,
            'data' => ['s' => $value],
        ])->id;
    }
    $ids['missing'] = Record::query()->create([
        'app_id' => $this->moziaApp->id,
        'collection_id' => $this->collection->id,
        'data' => ['other' => 'a'],
    ])->id;

    // What this engine stores, read back: the oracle judges that, not the PHP literal.
    $stored = Record::query()->whereIn('id', array_values($ids))->get()
        ->mapWithKeys(fn (Record $r) => [$r->id => $r->data['s'] ?? null]);

    // Accepted engine difference (PRB-12 db5, probe run 178; documented, post-launch): in
    // dot-all mode MySQL's ICU matches CR LF as ONE character with `.`, so on "a\r\nb" the
    // patterns that count characters across it disagree with the reference. Asserted as
    // MySQL's own behaviour, not skipped; every other subject and pattern stays exact.
    $icuCrlf = app(DialectResolver::class)->for()->engine() === Engine::MySql;
    $crlfAsOne = ['a.b' => true, '^a.b$' => true, '^a..b$' => false];

    foreach (prtPatterns() as $pattern) {
        $regex = PortableRegex::parse($pattern);
        $expected = $stored
            ->filter(fn (mixed $value): bool => is_string($value) && $regex->matches($value))
            ->keys()->all();

        if ($icuCrlf && array_key_exists($pattern, $crlfAsOne)) {
            $expected = array_values(array_diff($expected, [$ids['crlf']]));
            if ($crlfAsOne[$pattern]) {
                $expected[] = $ids['crlf'];
            }
        }

        sort($expected);

        $parsed = $this->parser->parseFromArray(['s' => ['$regex' => $pattern]], 'id');
        $actual = $this->repository->query($this->collection, new QueryDTO(conditions: $parsed->conditions, orders: $parsed->orders, limit: 100))['items']
            ->map(fn (Record $r) => $r->id)->values()->all();

        expect($actual)->toBe($expected, 'pattern '.json_encode($pattern));
    }

    // Spot checks of the meaning itself, so the oracle cannot drift silently.
    $match = fn (string $pattern): array => $this->repository->query(
        $this->collection,
        new QueryDTO(conditions: $this->parser->parseFromArray(['s' => ['$regex' => $pattern]])->conditions, limit: 100),
    )['items']->map(fn (Record $r) => $r->id)->sort()->values()->all();

    expect($match('^a.b$'))->toEqualCanonicalizing([
        $ids['newline inside'], $ids['dot'], $ids['slash'], $ids['hyphen'], $ids['space'],
        ...($icuCrlf ? [$ids['crlf']] : []),
    ])
        ->and($match('^line$'))->toBe([])
        ->and($match('^A$'))->toBe([$ids['A']])
        ->and($match('^1'))->toBe([$ids['digits']])
        ->and($match('^tr'))->toBe([])
        ->and($match('é'))->toBe([$ids['precomposed']]);
});

it('refuses a pattern outside the subset through the API with its reason', function (): void {
    $owner = \App\Models\User::query()->findOrFail($this->moziaApp->owner_id);
    $this->moziaApp->users()->attach($owner->id, ['role' => 'admin']);
    $where = urlencode(json_encode(['s' => ['$regex' => '^\\w+$']]));

    $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$this->moziaApp->id}/collections/{$this->collection->id}/records?where={$where}")
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('errors.where.0', '$regex for s cannot use \\w: class escapes are not portable; use a bracket expression such as [0-9] or [a-zA-Z0-9_] (at position 2).');
});
