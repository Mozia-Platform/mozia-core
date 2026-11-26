<?php

namespace App\Support\Security;

class SensitiveDataRedactor
{
    public const REDACTED = '[REDACTED]';

    public function redact(mixed $value, ?string $key = null): mixed
    {
        if ($key !== null && $this->isSensitiveKey($key)) {
            return self::REDACTED;
        }

        if (is_array($value)) {
            $redacted = [];

            foreach ($value as $itemKey => $item) {
                $redacted[$itemKey] = $this->redact($item, is_string($itemKey) ? $itemKey : null);
            }

            return $redacted;
        }

        if (is_string($value) && $this->looksLikeCredential($value)) {
            return self::REDACTED;
        }

        return $value;
    }

    /**
     * @param  array<int, mixed>  $bindings
     * @return array<int, array{type: string, redacted: true}>
     */
    public function redactBindings(array $bindings): array
    {
        return array_map(fn (mixed $binding): array => [
            'type' => get_debug_type($binding),
            'redacted' => true,
        ], $bindings);
    }

    /**
     * Redact literal values inlined into a database query plan.
     *
     * PostgreSQL's EXPLAIN renders bound parameters as quoted literals in the
     * plan text (for example `(data ->> 'name') = 'John'::text`), which would
     * otherwise defeat binding redaction. Every single-quoted literal is
     * replaced; node types, relation and index names, costs and row estimates
     * are unquoted and therefore preserved.
     *
     * Note the converse: unquoted scalar constants (integers, booleans, NULL)
     * are NOT redacted, because they are indistinguishable from the cost and
     * row estimates `analyzeIndexUsage()` parses. Only principals holding
     * `devtools.read` reach this output, and no key type carries that
     * capability, so the values they can observe are ones they submitted. Do
     * not grant `devtools.read` to a key type without revisiting this.
     *
     * @param  array<int, array<string, mixed>>  $explain
     * @return array<int, array<string, mixed>>
     */
    public function redactQueryPlan(array $explain): array
    {
        return array_map(
            fn (array $row): array => array_map($this->redactPlanValue(...), $row),
            $explain,
        );
    }

    private function redactPlanValue(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        return preg_replace("/'(?:[^']|'')*'/", "'[redacted]'", $value) ?? $value;
    }

    private function isSensitiveKey(string $key): bool
    {
        // `email` joined this list in AUTH-04. Logged response bodies are re-served by
        // the devtools API debugger under `devtools.read` alone, so an operator holding
        // `app_users.read` who fetched a relation include was persisting end-user
        // addresses into a page a different member could read without that grant. These
        // views are documented as sanitized; an address is exactly what that has to mean.
        // API keys P0: `x-mozia-app-key` (every app-key type, public ones included) and
        // the one-time `raw_key` / legacy `key_value` fields joined the list; before, a
        // JavaScript, client, file or webhook key in the request header was logged as is.
        return preg_match(
            '/(?:password|secret|token|authorization|cookie|private[_-]?key|api[_-]?key|app[_-]?key|raw[_-]?key|key[_-]?value|credential|e[_-]?mail)/i',
            $key,
        ) === 1;
    }

    private function looksLikeCredential(string $value): bool
    {
        // Every Mozia key format (mz_<type>_…), not only the secret types.
        return preg_match('/^(?:Bearer\s+|Basic\s+|sk_(?:test|live)_|whsec_|mz_[a-z]+_)/i', $value) === 1;
    }
}
