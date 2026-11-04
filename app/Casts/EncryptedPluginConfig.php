<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class EncryptedPluginConfig implements CastsAttributes
{
    public const ENVELOPE_KEY = '__mozia_encrypted_config';

    /**
     * Cast the given value.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): array
    {
        $decoded = self::decodeDatabaseValue($value);

        if (! isset($decoded[self::ENVELOPE_KEY])) {
            return $decoded;
        }

        $plaintext = Crypt::decryptString((string) $decoded[self::ENVELOPE_KEY]);
        $config = json_decode($plaintext, true);

        return is_array($config) ? $config : [];
    }

    /**
     * Prepare the given value for storage.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        return self::encode(is_array($value) ? $value : []);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function encode(array $config): string
    {
        return json_encode([
            self::ENVELOPE_KEY => Crypt::encryptString(json_encode($config, JSON_THROW_ON_ERROR)),
        ], JSON_THROW_ON_ERROR);
    }

    public static function isEncrypted(mixed $value): bool
    {
        return isset(self::decodeDatabaseValue($value)[self::ENVELOPE_KEY]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function decodeDatabaseValue(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value) || $value === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }
}
