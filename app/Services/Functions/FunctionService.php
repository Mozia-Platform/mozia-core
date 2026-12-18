<?php

namespace App\Services\Functions;

use App\Enums\FunctionInvokeAuth;
use App\Models\FunctionRevision;
use App\Models\FunctionSecret;
use App\Models\MoziaFunction;
use App\Services\Functions\Isolation\FunctionIsolationGate;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;

/**
 * Control-plane management of functions (Core 1.6.0): CRUD, immutable revision deploys (sha256 digest),
 * fail-closed activation, and write-only secrets. No execution happens here. Activation is gated by the
 * isolation policy so a function can never be marked active unless a usable, policy-approved isolation
 * provider exists — otherwise there is nothing safe to run it in.
 */
final class FunctionService
{
    public function __construct(
        private readonly FunctionIsolationGate $gate,
        private readonly Config $config,
    ) {}

    /** @param array<string, mixed> $attrs */
    public function create(App $app, array $attrs, ?array $principal = null): MoziaFunction
    {
        $name = trim((string) ($attrs['name'] ?? ''));
        if ($name === '') {
            throw new FunctionException('FUNCTION_NAME_REQUIRED', 'A function name is required.');
        }
        if (MoziaFunction::query()->where('app_id', $app->id)->where('name', $name)->exists()) {
            throw new FunctionException('FUNCTION_EXISTS', "A function named '{$name}' already exists.", 409);
        }

        return MoziaFunction::query()->create($this->sanitize($attrs, [
            'app_id' => $app->id,
            'name' => $name,
            'runtime' => 'javascript',
            'active' => false,
            'created_by_type' => $principal['type'] ?? null,
            'created_by_id' => isset($principal['id']) ? (string) $principal['id'] : null,
        ]));
    }

    /** @param array<string, mixed> $attrs */
    public function update(MoziaFunction $function, array $attrs): MoziaFunction
    {
        $function->fill($this->sanitize($attrs, []));
        $function->save();

        return $function->refresh();
    }

    public function delete(MoziaFunction $function): void
    {
        $function->update(['active' => false, 'active_revision_id' => null]);
        $function->delete(); // soft delete
    }

    public function deployRevision(MoziaFunction $function, string $source, string $entrypoint, ?array $principal = null): FunctionRevision
    {
        $max = (int) $this->config->get('mozia.functions.max_source_bytes', 1048576);
        if (strlen($source) === 0) {
            throw new FunctionException('EMPTY_SOURCE', 'The function source is empty.');
        }
        if (strlen($source) > $max) {
            throw new FunctionException('SOURCE_TOO_LARGE', "The function artifact exceeds {$max} bytes.");
        }

        $digest = hash('sha256', $source);
        $entrypoint = basename(trim($entrypoint) ?: 'main.js');

        return DB::transaction(function () use ($function, $source, $entrypoint, $digest, $principal) {
            $existing = FunctionRevision::query()
                ->where('function_id', $function->id)->where('digest', $digest)->first();
            if ($existing !== null) {
                return $existing; // identical bytes → same immutable revision (idempotent deploy)
            }

            $next = (int) FunctionRevision::query()->where('function_id', $function->id)->max('revision') + 1;

            return FunctionRevision::query()->create([
                'function_id' => $function->id,
                'app_id' => $function->app_id,
                'revision' => $next,
                'digest' => $digest,
                'entrypoint' => $entrypoint,
                'source' => $source,
                'size_bytes' => strlen($source),
                'created_by_type' => $principal['type'] ?? null,
                'created_by_id' => isset($principal['id']) ? (string) $principal['id'] : null,
            ]);
        });
    }

    /** Activate a revision. FAIL-CLOSED: refuses unless the isolation policy approves a usable provider. */
    public function activate(MoziaFunction $function, int $revisionId): MoziaFunction
    {
        $decision = $this->gate->decide();
        if (! $decision->allowed) {
            throw FunctionException::isolationUnavailable($decision->reason ?? 'isolation unavailable');
        }

        $revision = FunctionRevision::query()
            ->where('function_id', $function->id)->whereKey($revisionId)->first();
        if ($revision === null) {
            throw new FunctionException('REVISION_NOT_FOUND', 'That revision does not belong to this function.', 404);
        }

        $function->update(['active_revision_id' => $revision->id, 'active' => true]);

        return $function->refresh();
    }

    public function deactivate(MoziaFunction $function): MoziaFunction
    {
        $function->update(['active' => false]);

        return $function->refresh();
    }

    public function setSecret(MoziaFunction $function, string $name, string $value, ?array $principal = null): FunctionSecret
    {
        $name = trim($name);
        if ($name === '' || ! preg_match('/^[A-Z][A-Z0-9_]{0,63}$/', $name)) {
            throw new FunctionException('INVALID_SECRET_NAME', 'Secret names must be UPPER_SNAKE_CASE (env-var style).');
        }
        // Enforce a minimum length so EVERY stored secret is above the log-redaction floor and can be
        // redacted from captured output. (A function can still deliberately return its own secret.)
        $min = (int) $this->config->get('mozia.functions.min_secret_bytes', 4);
        if (strlen($value) < $min) {
            throw new FunctionException('SECRET_TOO_SHORT', "A secret must be at least {$min} characters so it can be redacted from logs.");
        }

        $existing = FunctionSecret::query()->where('function_id', $function->id)->where('name', $name)->first();
        $version = $existing !== null ? (int) $existing->secret_version + 1 : 1;

        return FunctionSecret::query()->updateOrCreate(
            ['function_id' => $function->id, 'name' => $name],
            [
                'app_id' => $function->app_id,
                'value' => $value,
                'secret_version' => $version,
                'created_by_type' => $principal['type'] ?? null,
                'created_by_id' => isset($principal['id']) ? (string) $principal['id'] : null,
            ],
        );
    }

    public function deleteSecret(MoziaFunction $function, string $name): void
    {
        FunctionSecret::query()->where('function_id', $function->id)->where('name', $name)->delete();
    }

    /**
     * Whitelist + normalize writable attributes. Clamps limits; sanitizes invoke_auth (never public).
     *
     * @param  array<string, mixed>  $attrs
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    private function sanitize(array $attrs, array $base): array
    {
        $out = $base;

        if (array_key_exists('description', $attrs)) {
            $out['description'] = $attrs['description'] !== null ? (string) $attrs['description'] : null;
        }
        if (array_key_exists('timeout_ms', $attrs)) {
            $out['timeout_ms'] = max(100, min((int) $attrs['timeout_ms'], (int) $this->config->get('mozia.functions.max_timeout_ms', 60000)));
        }
        if (array_key_exists('memory_mb', $attrs)) {
            $out['memory_mb'] = max(16, min((int) $attrs['memory_mb'], (int) $this->config->get('mozia.functions.max_memory_mb', 512)));
        }
        if (array_key_exists('max_concurrency', $attrs)) {
            $out['max_concurrency'] = max(1, min((int) $attrs['max_concurrency'], (int) $this->config->get('mozia.functions.max_concurrency', 5)));
        }
        if (array_key_exists('invoke_auth', $attrs)) {
            $raw = is_array($attrs['invoke_auth']) ? $attrs['invoke_auth'] : [$attrs['invoke_auth']];
            $out['invoke_auth'] = implode(',', FunctionInvokeAuth::sanitize($raw));
        }
        if (array_key_exists('execution_identity', $attrs)) {
            $id = is_string($attrs['execution_identity']) ? $attrs['execution_identity'] : 'caller';
            $out['execution_identity'] = in_array($id, ['caller', 'service'], true) ? $id : 'caller';
        }
        if (array_key_exists('service_grants', $attrs)) {
            // Narrow, explicit grants for a service-scoped function: a subset of records.read/write only.
            $raw = is_array($attrs['service_grants']) ? $attrs['service_grants'] : [];
            $out['service_grants'] = array_values(array_intersect(['records.read', 'records.write'], $raw));
        }
        if (array_key_exists('app_user_access', $attrs)) {
            // Per-function app-user allow-list (M3). null = any app user of the app; otherwise a list of
            // app-user ids. Any other shape is dropped to null (deny-list-only policy, never public).
            $policy = $attrs['app_user_access'];
            if (is_array($policy) && isset($policy['app_user_ids']) && is_array($policy['app_user_ids'])) {
                $ids = array_values(array_unique(array_map('intval', array_filter($policy['app_user_ids'], 'is_numeric'))));
                $out['app_user_access'] = $ids === [] ? null : ['app_user_ids' => $ids];
            } else {
                $out['app_user_access'] = null;
            }
        }
        if (array_key_exists('allow_net', $attrs)) {
            $out['allow_net'] = (bool) $attrs['allow_net'];
        }
        if (array_key_exists('allow_env', $attrs) && is_array($attrs['allow_env'])) {
            $out['allow_env'] = array_values(array_filter($attrs['allow_env'], 'is_string'));
        }
        if (array_key_exists('env', $attrs) && is_array($attrs['env'])) {
            $clean = [];
            foreach ($attrs['env'] as $k => $v) {
                if (is_string($k) && is_scalar($v)) {
                    $clean[$k] = (string) $v;
                }
            }
            $out['env'] = $clean;
        }

        return $out;
    }
}
