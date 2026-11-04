<?php

namespace App\Support\Realtime;

/**
 * Can this deployment actually deliver a realtime event?
 *
 * Mozia's realtime feature needs a Pusher-protocol service to publish to -- Reverb,
 * Soketi, or Pusher itself. Plenty of supported deployments have none: shared hosting
 * cannot run a persistent WebSocket process, and `BROADCAST_CONNECTION` defaults to
 * `null` precisely so that nothing is required to run.
 *
 * What is not acceptable is answering as though it works. QA-02 measured the old
 * behaviour: `/realtime/subscribe` returned 201 with a channel name on a server with no
 * broadcaster, and the failure surfaced one call later when `/broadcasting/auth`
 * answered 503. A client was handed a channel that could never carry anything.
 *
 * So this is asked *before* a subscription is created, and the answer is explicit:
 * realtime is available, or it is unavailable and says why.
 */
class RealtimeAvailability
{
    /**
     * Drivers that accept a broadcast and deliver it nowhere a client can reach.
     *
     * `log` writes to the log, `null` discards. Both are legitimate configurations --
     * they are simply not realtime.
     */
    protected const NON_DELIVERING_DRIVERS = ['null', 'log'];

    /**
     * What each driver needs before it can sign a channel.
     *
     * Per driver, not one rule for all of them: Ably ships with a `key` and no `secret`
     * at all, so demanding both would have refused every subscription on a perfectly
     * working Ably deployment.
     */
    protected const REQUIRED_CREDENTIALS = [
        // `app_id` belongs here as much as the other two: the Pusher client's
        // constructor is typed `string`, so a null one throws from the container rather
        // than failing a check. Before PROD-02 removed the unused scaffold channel that
        // resolved the broadcaster during boot, that exception took the whole
        // application down -- including this command.
        'reverb' => ['key', 'secret', 'app_id'],
        'pusher' => ['key', 'secret', 'app_id'],
        'ably' => ['key'],
    ];

    public function isAvailable(): bool
    {
        return $this->unavailableReason() === null;
    }

    /**
     * Why realtime cannot be served, or null when it can.
     *
     * This is operator-facing detail. It goes to `mozia:deployment-check` and to the
     * log, never to a client: a public app key is embedded in a web page, so anything
     * returned from `/realtime/subscribe` is readable by anyone who views source.
     */
    public function unavailableReason(): ?string
    {
        if ($this->isExplicitlyDisabled()) {
            return 'Realtime is disabled for this deployment (mozia.realtime.enabled is false).';
        }

        $connection = (string) config('broadcasting.default', 'null');
        $config = config("broadcasting.connections.{$connection}");

        if (! is_array($config)) {
            return "Broadcast connection '{$connection}' is not configured.";
        }

        // The *driver*, not the connection name. `broadcasting.default` is a key into
        // the connections array and may be called anything; a connection named
        // `realtime` whose driver is `null` delivers exactly as much as one named
        // `null`, and testing the name would have called it available.
        $driver = (string) ($config['driver'] ?? $connection);

        if (in_array($driver, self::NON_DELIVERING_DRIVERS, true)) {
            return "This deployment has no realtime transport: broadcast connection '{$connection}' uses the '{$driver}' driver, which delivers to no client.";
        }

        foreach (self::REQUIRED_CREDENTIALS[$driver] ?? [] as $required) {
            $value = $config[$required] ?? null;

            if (! is_string($value) || $value === '') {
                return "Broadcast connection '{$connection}' is missing its {$required}.";
            }
        }

        return null;
    }

    /**
     * Has the deployment *claimed* realtime?
     *
     * A claim that cannot be honoured is the failure worth shouting about: the operator
     * believes the feature is on, and every client silently receives nothing.
     */
    public function isExplicitlyEnabled(): bool
    {
        return config('mozia.realtime.enabled') === true;
    }

    public function isExplicitlyDisabled(): bool
    {
        return config('mozia.realtime.enabled') === false;
    }

    /**
     * The deployment claims realtime but cannot deliver it.
     *
     * @return list<string>
     */
    public function unmetClaims(): array
    {
        if (! $this->isExplicitlyEnabled()) {
            return [];
        }

        $reason = $this->unavailableReason();

        return $reason === null ? [] : [$reason];
    }
}
