<?php

namespace App\Servicios\EmptyLegs;

use RuntimeException;

/** Persistent simulator for isolated local HTTP integration tests only. */
final class LocalFileEmptyLegPaymentGateway implements EmptyLegPaymentGateway
{
    public function __construct(private readonly string $path) {}

    public static function enabledForCurrentTarget(): bool
    {
        $connection = config('database.connections.pgsql', []);
        $host = trim(explode(';', (string) ($connection['host'] ?? ''))[0]);

        return app()->environment('testing')
            && getenv('EMPTY_LEG_LOCAL_PAYMENT_GATEWAY') === 'file'
            && ! app()->configurationIsCached()
            && config('database.default') === 'pgsql'
            && ($connection['driver'] ?? null) === 'pgsql'
            && $host === '127.0.0.1'
            && (string) ($connection['port'] ?? '') === '5432'
            && in_array((string) ($connection['database'] ?? ''), ['empty_legs_8a_tests', 'empty_legs_8a1_profile'], true)
            && (string) ($connection['username'] ?? '') === 'sky_legs_7a_local'
            && ! filled($connection['url'] ?? null)
            && ! filled(env('DB_URL'))
            && ! filled(env('DATABASE_URL'));
    }

    public function createPaymentIntent(array $parameters, string $idempotencyKey, string $mode): object
    {
        return $this->mutate(function (array &$state) use ($parameters, $idempotencyKey, $mode): object {
            foreach ($state['intents'] as $intent) {
                if (($intent['idempotency_key'] ?? null) === $idempotencyKey) {
                    return $this->object($intent['value']);
                }
            }
            $id = 'pi_local_'.bin2hex(random_bytes(12));
            $value = ['id' => $id, 'object' => 'payment_intent', 'status' => 'requires_payment_method',
                'amount' => (int) $parameters['amount'], 'amount_received' => 0, 'currency' => strtolower((string) $parameters['currency']),
                'livemode' => $mode === 'live', 'created' => now('UTC')->timestamp,
                'metadata' => $parameters['metadata'], 'last_payment_error' => null];
            $state['intents'][] = ['idempotency_key' => $idempotencyKey, 'value' => $value];

            return $this->object($value);
        });
    }

    public function retrievePaymentIntent(string $paymentIntentId, string $mode): object
    {
        $intent = $this->find('intents', $paymentIntentId) ?? throw new RuntimeException('local_simulated_intent_not_found');
        if ((bool) ($intent->livemode ?? false) !== ($mode === 'live')) throw new RuntimeException('local_simulated_intent_mode_mismatch');
        return $intent;
    }

    public function findPaymentIntent(string $attemptUuid, string $mode): ?object
    {
        $intent = $this->findByMetadata('intents', 'payment_attempt_id', $attemptUuid);
        return $intent && (bool) ($intent->livemode ?? false) === ($mode === 'live') ? $intent : null;
    }

    public function createRefund(array $parameters, string $idempotencyKey, string $mode): object
    {
        return $this->mutate(function (array &$state) use ($parameters, $idempotencyKey, $mode): object {
            foreach ($state['refunds'] as $refund) {
                if (($refund['idempotency_key'] ?? null) === $idempotencyKey) {
                    return $this->object($refund['value']);
                }
            }
            $intent = $this->findIn($state, 'intents', (string) $parameters['payment_intent']);
            if (! $intent || (bool) ($intent['livemode'] ?? false) !== ($mode === 'live')) {
                throw new RuntimeException('local_simulated_intent_not_found');
            }
            $value = ['id' => 're_local_'.bin2hex(random_bytes(12)), 'object' => 'refund', 'status' => 'succeeded',
                'amount' => (int) $parameters['amount'], 'currency' => $intent['currency'], 'payment_intent' => $intent['id'],
                'metadata' => $parameters['metadata'], 'failure_reason' => null, 'livemode' => $mode === 'live'];
            $state['refunds'][] = ['idempotency_key' => $idempotencyKey, 'value' => $value];

            return $this->object($value);
        });
    }

    public function retrieveRefund(string $refundId, string $mode): object
    {
        $refund = $this->find('refunds', $refundId) ?? throw new RuntimeException('local_simulated_refund_not_found');
        if ((bool) ($refund->livemode ?? false) !== ($mode === 'live')) throw new RuntimeException('local_simulated_refund_mode_mismatch');
        return $refund;
    }

    public function findRefund(string $paymentIntentId, string $refundUuid, string $mode): ?object
    {
        return $this->mutate(function (array &$state) use ($paymentIntentId, $refundUuid, $mode): ?object {
            foreach ($state['refunds'] as $entry) {
                $refund = $entry['value'];
                if (($refund['payment_intent'] ?? null) === $paymentIntentId && ($refund['metadata']['empty_leg_refund_id'] ?? null) === $refundUuid
                    && (bool) ($refund['livemode'] ?? false) === ($mode === 'live')) {
                    return $this->object($refund);
                }
            }

            return null;
        }, false);
    }

    /** Test harness transition; never exposed as an HTTP endpoint. */
    public function markIntentSucceeded(string $id, ?int $received = null): object
    {
        return $this->mutate(function (array &$state) use ($id, $received): object {
            foreach ($state['intents'] as &$entry) {
                if (($entry['value']['id'] ?? null) === $id) {
                    $entry['value']['status'] = 'succeeded';
                    $entry['value']['amount_received'] = $received ?? (int) $entry['value']['amount'];

                    return $this->object($entry['value']);
                }
            }
            throw new RuntimeException('local_simulated_intent_not_found');
        });
    }

    /** Test harness transition by public attempt UUID; no payment identifiers are returned to the app. */
    public function markAttemptSucceeded(string $attemptUuid): object
    {
        return $this->mutate(function (array &$state) use ($attemptUuid): object {
            foreach ($state['intents'] as &$entry) {
                if (($entry['value']['metadata']['payment_attempt_id'] ?? null) === $attemptUuid) {
                    $entry['value']['status'] = 'succeeded';
                    $entry['value']['amount_received'] = (int) $entry['value']['amount'];

                    return $this->object($entry['value']);
                }
            }
            throw new RuntimeException('local_simulated_intent_not_found');
        });
    }

    private function find(string $collection, string $id): ?object
    {
        return $this->mutate(function (array &$state) use ($collection, $id): ?object {
            $found = $this->findIn($state, $collection, $id);

            return $found ? $this->object($found) : null;
        }, false);
    }

    private function findIn(array $state, string $collection, string $id): ?array
    {
        foreach ($state[$collection] ?? [] as $entry) {
            if (($entry['value']['id'] ?? null) === $id) {
                return $entry['value'];
            }
        }

        return null;
    }

    private function findByMetadata(string $collection, string $key, string $value): ?object
    {
        return $this->mutate(function (array &$state) use ($collection, $key, $value): ?object {
            foreach ($state[$collection] ?? [] as $entry) {
                if (($entry['value']['metadata'][$key] ?? null) === $value) {
                    return $this->object($entry['value']);
                }
            }

            return null;
        }, false);
    }

    private function mutate(callable $callback, bool $write = true): mixed
    {
        if (! self::enabledForCurrentTarget()) {
            throw new RuntimeException('local_payment_simulator_disabled');
        }
        $directory = dirname($this->path);
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('local_payment_store_unavailable');
        }
        $lock = fopen($this->path.'.lock', 'c');
        if (! $lock || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('local_payment_store_unavailable');
        }
        try {
            $state = is_file($this->path) ? json_decode((string) file_get_contents($this->path), true, 512, JSON_THROW_ON_ERROR) : ['intents' => [], 'refunds' => []];
            $result = $callback($state);
            if ($write) {
                $tmp = $this->path.'.tmp';
                if (file_put_contents($tmp, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX) === false) {
                    throw new RuntimeException('local_payment_store_write_failed');
                }
                chmod($tmp, 0600);
                if (! rename($tmp, $this->path)) {
                    throw new RuntimeException('local_payment_store_write_failed');
                }
                chmod($this->path, 0600);
            }

            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function object(array $value): object
    {
        if (($value['object'] ?? null) === 'payment_intent') {
            // Return a synthetic secret only in memory; never serialize it to the persistent test store.
            $value['client_secret'] = (string) $value['id'].'_secret_local_simulation';
        }

        return json_decode(json_encode($value, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
    }
}
