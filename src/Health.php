<?php

namespace NickDeKruijk\Beacon;

use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Makes the /up route of Laravel say something about the site, not only that it boots. Laravel
 * dispatches DiagnosingHealth on /up, and an exception from a listener turns the answer into a
 * 500, "Application experiencing problems", after reporting it. That report reaches the
 * dashboard like any other exception, so the cause of an outage sits next to it.
 *
 * Each check leaves alone what the site does not use: no database configured, a cache that only
 * lives in memory, a queue that is not the database one. A site without those parts must not
 * turn red because of them.
 */
class Health
{
    public const CHECKS = ['database', 'cache', 'storage', 'queue'];

    public const OK = 'ok';

    public const SKIPPED = 'skipped';

    public function handle(DiagnosingHealth $event): void
    {
        $failed = array_filter($this->results(), fn (string $result) => ! in_array($result, [self::OK, self::SKIPPED], true));

        if ($failed !== []) {
            throw HealthCheckFailed::because($failed);
        }
    }

    /**
     * Every check that is switched on, with "ok", "skipped" or what went wrong.
     *
     * @return array<string, string>
     */
    public function results(): array
    {
        $results = [];

        foreach ($this->enabledChecks() as $check) {
            try {
                $results[$check] = $this->{$check}() ?? self::OK;
            } catch (Throwable $exception) {
                $results[$check] = Str::limit(class_basename($exception).': '.$exception->getMessage(), 300);
            }
        }

        return $results;
    }

    /**
     * @return list<string>
     */
    private function enabledChecks(): array
    {
        $checks = config('beacon.health.checks', self::CHECKS);

        if (is_string($checks)) {
            $checks = explode(',', $checks);
        }

        return array_values(array_intersect(self::CHECKS, array_map(trim(...), (array) $checks)));
    }

    /**
     * The default connection answers a query. Skipped without one, and for SQLite without its
     * file: a site that never made a database has nothing to check.
     */
    private function database(): ?string
    {
        $name = config('database.default');
        $connection = is_string($name) ? config('database.connections.'.$name) : null;

        if (! is_array($connection)) {
            return self::SKIPPED;
        }

        if (($connection['driver'] ?? null) === 'sqlite') {
            $file = (string) ($connection['database'] ?? '');

            if ($file !== ':memory:' && ! is_file($file)) {
                return self::SKIPPED;
            }
        }

        DB::connection()->select('select 1');

        return null;
    }

    /**
     * The default cache store keeps a value. Skipped for a store that keeps nothing between
     * requests anyway.
     */
    private function cache(): ?string
    {
        $store = config('cache.default');
        $driver = is_string($store) ? config('cache.stores.'.$store.'.driver') : null;

        if (! is_string($driver) || in_array($driver, ['array', 'null'], true)) {
            return self::SKIPPED;
        }

        $key = 'beacon:health:'.Str::random(12);
        $cache = Cache::store();

        $cache->put($key, 'up', 10);
        $kept = $cache->get($key) === 'up';
        $cache->forget($key);

        return $kept ? null : 'The cache store did not keep a value.';
    }

    /**
     * The directories Laravel writes to on every request can be written to. A deploy that left
     * them to another user breaks every page, while /up itself writes nothing.
     */
    private function storage(): ?string
    {
        $directories = [config('view.compiled'), storage_path('logs')];

        if (config('session.driver') === 'file') {
            $directories[] = config('session.files');
        }

        $directories = array_filter($directories, fn ($directory) => is_string($directory) && is_dir($directory));

        if ($directories === []) {
            return self::SKIPPED;
        }

        $locked = array_filter($directories, fn (string $directory) => ! is_writable($directory));

        return $locked === [] ? null : 'Not writable: '.implode(', ', $locked).'.';
    }

    /**
     * No job on the database queue has waited longer than beacon.health.queue_minutes: a worker
     * that stopped leaves its jobs behind without any error. Only the database driver, which
     * says how old its oldest job is in one cheap query.
     */
    private function queue(): ?string
    {
        $minutes = (int) config('beacon.health.queue_minutes', 15);
        $name = config('queue.default');
        $connection = is_string($name) ? config('queue.connections.'.$name) : null;

        if ($minutes <= 0 || ! is_array($connection) || ($connection['driver'] ?? null) !== 'database') {
            return self::SKIPPED;
        }

        $database = DB::connection($connection['connection'] ?? null);
        $table = (string) ($connection['table'] ?? 'jobs');

        if (! Schema::connection($database->getName())->hasTable($table)) {
            return self::SKIPPED;
        }

        $oldest = $database->table($table)
            ->whereNull('reserved_at')
            ->where('available_at', '<=', now()->subMinutes($minutes)->getTimestamp())
            ->min('available_at');

        if ($oldest === null) {
            return null;
        }

        $waiting = (int) floor((now()->getTimestamp() - (int) $oldest) / 60);

        return "The oldest job has waited {$waiting} minutes; is the worker running?";
    }
}
