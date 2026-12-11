<?php

namespace Tests\Concerns;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Concurrency tests need committed data that separate processes can see, so they do not use
 * the per-test transaction. The test database is truncated and re-seeded before and after
 * each test, leaving the same baseline the transactional tests expect.
 */
trait RunsConcurrentWorkers
{
    protected function setUpCommittedDatabase(): void
    {
        if (! RefreshDatabaseState::$migrated) {
            Artisan::call('migrate:fresh', ['--seed' => true, '--force' => true]);
            RefreshDatabaseState::$migrated = true;
        }

        $this->resetCommittedDatabase();
        $this->beforeApplicationDestroyed(fn () => $this->resetCommittedDatabase());
    }

    protected function resetCommittedDatabase(): void
    {
        $tables = collect(DB::select('SELECT table_name AS name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = ?', ['BASE TABLE']))
            ->pluck('name')
            ->reject(fn (string $table): bool => $table === 'migrations');

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach ($tables as $table) {
            DB::statement("TRUNCATE TABLE `{$table}`");
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        $this->seed(DatabaseSeeder::class);
    }

    /**
     * Runs the scenario in $workers parallel PHP processes and returns their decoded outcomes.
     *
     * @param  callable(int): array<string, mixed>  $argumentsForWorker
     * @return list<array{ok: int, rejected: list<string>, values: list<mixed>}>
     */
    protected function runWorkers(string $scenario, int $workers, callable $argumentsForWorker): array
    {
        $connection = config('database.connections.'.config('database.default'));
        $environment = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => config('database.default'),
            'DB_HOST' => $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_DATABASE' => $connection['database'],
            'DB_USERNAME' => $connection['username'],
            'DB_PASSWORD' => $connection['password'],
            'CACHE_STORE' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'LOG_API_REQUESTS' => 'false',
            'BCRYPT_ROUNDS' => '4',
        ];

        $startAt = microtime(true) + 3.0;
        $processes = [];
        for ($worker = 0; $worker < $workers; $worker++) {
            $arguments = ['worker' => $worker, 'start_at' => $startAt] + $argumentsForWorker($worker);
            $processes[] = Process::env($environment)
                ->path(base_path())
                ->timeout(120)
                ->start([PHP_BINARY, 'tests/Support/concurrency-worker.php', $scenario, json_encode($arguments, JSON_THROW_ON_ERROR)]);
        }

        return array_map(function ($process): array {
            $result = $process->wait();
            if (! $result->successful()) {
                throw new RuntimeException("Worker failed: {$result->errorOutput()}{$result->output()}");
            }
            $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $result->output()))));
            $last = (string) end($lines);

            try {
                return json_decode($last, true, flags: JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new RuntimeException('Unexpected worker output: '.substr($result->output(), 0, 2000));
            }
        }, $processes);
    }
}
