<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Ai;

/** Where AI work waits for a worker: the site's ordinary queue, unless the site names another for it. */
final class AiQueue
{
    public static function connection(): ?string
    {
        return self::setting('connection');
    }

    public static function name(): ?string
    {
        return self::setting('name');
    }

    /** Whether jobs run at once, inside the request that asked for them. */
    public static function runsAtOnce(): bool
    {
        $connection = self::connection() ?? config('queue.default');

        return is_string($connection) && config('queue.connections.' . $connection . '.driver', $connection) === 'sync';
    }

    /** What a developer runs to have AI work done. */
    public static function workerCommand(): string
    {
        $connection = self::connection();
        $name = self::name();

        return 'php artisan queue:work' . ($connection === null ? '' : ' ' . $connection) . ($name === null ? '' : ' --queue=' . $name . ',default');
    }

    private static function setting(string $key): ?string
    {
        $value = config('capell-ai-orchestrator.queue.' . $key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
