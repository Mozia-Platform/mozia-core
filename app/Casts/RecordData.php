<?php

namespace App\Casts;

use App\Support\Records\RecordJsonShape;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\ComparesCastableAttributes;
use Illuminate\Database\Eloquent\Casts\Json;
use Illuminate\Database\Eloquent\Model;

/**
 * Record `data`: decoded exactly as the `array` cast decodes it, stored by the record JSON
 * shape rules (RecordJsonShape): canonical below the top level (G3, G5) and a JSON object
 * at the top (G1). Every Eloquent write goes through it -- the service, factories, imports
 * -- so every engine stores the same document for the same write.
 *
 * @implements CastsAttributes<array<array-key, mixed>|null, mixed>
 */
class RecordData implements CastsAttributes, ComparesCastableAttributes
{
    /**
     * Non-ASCII characters and `/` are written as themselves, not as \u and \/ escapes
     * (probe run 175). MariaDB keeps the JSON text as written and its JSON functions
     * search and enumerate that text, so an escaped `é` was neither found by a search for
     * `é` nor equal to a hidden field name read back decoded. PostgreSQL (jsonb) and MySQL
     * (native JSON) parse the text and store the same value either way, and the decoded
     * value is identical. Numbers are untouched: no JSON_PRESERVE_ZERO_FRACTION (G5).
     */
    public const ENCODE_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return $value === null ? null : Json::decode($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = RecordJsonShape::canonical($value);

        return Json::encode(is_array($value) ? (object) $value : $value, self::ENCODE_FLAGS);
    }

    /**
     * Dirty when the decoded documents differ, as for the `array` cast: re-encoding the
     * same data as an object, or reading back an engine's own rendering, is not a change.
     */
    public function compare(Model $model, string $key, mixed $firstValue, mixed $secondValue): bool
    {
        return Json::decode($firstValue ?? '') === Json::decode($secondValue ?? '');
    }
}
