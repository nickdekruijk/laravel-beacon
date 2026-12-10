<?php

namespace NickDeKruijk\Beacon\Tests;

use Illuminate\Cache\NullStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Foundation\Http\HealthCheck;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use NickDeKruijk\Beacon\Health;
use NickDeKruijk\Beacon\HealthCheckFailed;
use NickDeKruijk\Beacon\QueueWaiting;
use Orchestra\Testbench\Attributes\DefineEnvironment;

class HealthTest extends TestCase
{
    private ?string $lockedDirectory = null;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.debug', false);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $app['config']->set('queue.default', 'sync');
    }

    /**
     * The /up route as the framework defines it: a controller since Laravel 13, which also
     * answers in JSON, and before that a closure in ApplicationBuilder::withRouting(), copied
     * here without its view.
     */
    protected function defineRoutes($router): void
    {
        if ($this->upSpeaksJson()) {
            $router->get('up', HealthCheck::class);

            return;
        }

        $router->get('up', function () {
            $exception = null;

            try {
                Event::dispatch(new DiagnosingHealth);
            } catch (\Throwable $e) {
                report($e);

                $exception = $e->getMessage();
            }

            return response('Application '.($exception ? 'experiencing problems' : 'up'), $exception ? 500 : 200);
        });
    }

    private function upSpeaksJson(): bool
    {
        return class_exists(HealthCheck::class);
    }

    protected function tearDown(): void
    {
        if ($this->lockedDirectory !== null) {
            chmod($this->lockedDirectory, 0755);
            rmdir($this->lockedDirectory);
        }

        parent::tearDown();
    }

    private function health(): Health
    {
        return $this->app->make(Health::class);
    }

    private function useDatabaseQueue(): void
    {
        config()->set('queue.default', 'database');
        config()->set('queue.connections.database', ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default']);

        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue');
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
    }

    private function queueJob(int $minutesAgo, ?int $reservedAt = null): void
    {
        $at = now()->subMinutes($minutesAgo)->getTimestamp();

        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => $reservedAt, 'available_at' => $at, 'created_at' => $at]);
    }

    public function test_a_site_with_a_database_passes_and_skips_what_it_does_not_use(): void
    {
        $this->assertSame([
            'database' => Health::OK,
            'cache' => Health::SKIPPED,
            'storage' => Health::OK,
            'queue' => Health::SKIPPED,
        ], $this->health()->results());
    }

    public function test_the_database_is_skipped_for_sqlite_without_its_file(): void
    {
        config()->set('database.connections.testing.database', '/nowhere/database.sqlite');

        $this->assertSame(Health::SKIPPED, $this->health()->results()['database']);
    }

    public function test_a_database_that_cannot_be_reached_fails(): void
    {
        config()->set('database.connections.testing', ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'none', 'username' => 'none', 'password' => '']);
        DB::purge('testing');

        $this->assertStringContainsString('QueryException', $this->health()->results()['database']);
    }

    public function test_a_cache_store_that_keeps_values_passes(): void
    {
        config()->set('cache.default', 'file');

        $this->assertSame(Health::OK, $this->health()->results()['cache']);
    }

    public function test_a_cache_store_that_forgets_fails(): void
    {
        Cache::extend('forgetful', fn () => Cache::repository(new NullStore));
        config()->set('cache.stores.forgetful', ['driver' => 'forgetful']);
        config()->set('cache.default', 'forgetful');

        $this->assertSame('The cache store did not keep a value.', $this->health()->results()['cache']);
    }

    public function test_a_directory_laravel_cannot_write_to_fails(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('Root writes everywhere.');
        }

        $this->lockedDirectory = sys_get_temp_dir().'/beacon-views-'.uniqid();
        mkdir($this->lockedDirectory, 0555);
        config()->set('view.compiled', $this->lockedDirectory);

        $this->assertSame('Not writable: '.$this->lockedDirectory.'.', $this->health()->results()['storage']);
    }

    public function test_a_job_that_waited_too_long_fails_the_queue(): void
    {
        $this->useDatabaseQueue();
        $this->queueJob(minutesAgo: 20);

        $this->assertSame('The oldest job has waited 20 minutes; is the worker running?', $this->health()->results()['queue']);
    }

    public function test_recent_delayed_and_reserved_jobs_pass_the_queue(): void
    {
        $this->useDatabaseQueue();
        $this->queueJob(minutesAgo: 5);
        $this->queueJob(minutesAgo: -60);
        $this->queueJob(minutesAgo: 60, reservedAt: now()->getTimestamp());

        $this->assertSame(Health::OK, $this->health()->results()['queue']);
    }

    public function test_the_queue_check_follows_its_minutes_and_can_be_switched_off(): void
    {
        $this->useDatabaseQueue();
        $this->queueJob(minutesAgo: 20);

        config()->set('beacon.health.queue_minutes', 30);
        $this->assertSame(Health::OK, $this->health()->results()['queue']);

        config()->set('beacon.health.queue_minutes', 0);
        $this->assertSame(Health::SKIPPED, $this->health()->results()['queue']);
    }

    public function test_a_database_queue_without_its_table_is_skipped(): void
    {
        config()->set('queue.default', 'database');
        config()->set('queue.connections.database', ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default']);

        $this->assertSame(Health::SKIPPED, $this->health()->results()['queue']);
    }

    public function test_the_checks_can_be_narrowed(): void
    {
        config()->set('beacon.health.checks', 'storage, database');

        $this->assertSame(['database', 'storage'], array_keys($this->health()->results()));
    }

    public function test_up_answers_200_when_everything_passes(): void
    {
        $this->get('up')->assertOk()->assertSee('Application up');

        if ($this->upSpeaksJson()) {
            $this->getJson('up')->assertOk()->assertExactJson(['status' => 'up']);
        }
    }

    public function test_up_answers_500_and_reports_why_when_a_check_fails(): void
    {
        config()->set('database.connections.testing', ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'username' => 'x', 'password' => 'x']);
        DB::purge('testing');

        $this->get('up')->assertStatus(500)->assertSee('Application experiencing problems');
        $this->app->terminate();

        $report = $this->lastReport();
        $this->assertSame(HealthCheckFailed::class, $report['exception']['class']);
        $this->assertStringStartsWith('Health check failed. database: QueryException: SQLSTATE[HY000] [2002]', $report['exception']['message']);
    }

    public function test_a_waiting_queue_is_reported_while_up_stays_200(): void
    {
        $this->useDatabaseQueue();
        $this->queueJob(minutesAgo: 20);

        $this->get('up')->assertOk()->assertSee('Application up');
        $this->app->terminate();

        $this->assertCount(1, $this->reports());
        $this->assertSame(QueueWaiting::class, $this->lastReport()['exception']['class']);
        $this->assertSame('The oldest job has waited 20 minutes; is the worker running?', $this->lastReport()['exception']['message']);
    }

    public function test_a_waiting_queue_is_reported_once_an_hour(): void
    {
        $this->useDatabaseQueue();
        $this->queueJob(minutesAgo: 20);

        $this->get('up');
        $this->travel(59)->minutes();
        $this->get('up');
        $this->app->terminate();
        $this->assertCount(1, $this->reports());

        $this->travel(2)->minutes();
        $this->get('up');
        $this->app->terminate();
        $this->assertCount(2, $this->reports());
    }

    public function test_a_queue_that_cannot_be_read_still_makes_up_fail(): void
    {
        config()->set('queue.default', 'database');
        config()->set('queue.connections.database', ['driver' => 'database', 'connection' => 'gone', 'table' => 'jobs']);
        config()->set('database.connections.gone', ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'username' => 'x', 'password' => 'x']);

        $this->get('up')->assertStatus(500);
        $this->app->terminate();

        $this->assertCount(1, $this->reports());
        $this->assertStringStartsWith('Health check failed. queue: QueryException', $this->lastReport()['exception']['message']);
    }

    protected function healthSwitchedOff(): void
    {
        $this->beaconConfig['health.enabled'] = false;
    }

    #[DefineEnvironment('healthSwitchedOff')]
    public function test_up_only_says_the_site_boots_when_health_is_switched_off(): void
    {
        $this->useDatabaseQueue();
        $this->queueJob(minutesAgo: 20);

        $this->get('up')->assertOk();
        $this->artisan('beacon:test')->expectsOutputToContain('switched off');
    }

    public function test_beacon_test_shows_what_up_checks(): void
    {
        $this->useDatabaseQueue();
        $this->queueJob(minutesAgo: 20);

        $this->artisan('beacon:test')
            ->expectsOutputToContain('Health: database')
            ->expectsOutputToContain('The oldest job has waited 20 minutes')
            ->assertSuccessful();
    }
}
