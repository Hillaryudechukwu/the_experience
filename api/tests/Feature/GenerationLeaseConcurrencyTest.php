<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Bookings\Models\IdempotencyKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * PR99-04 GEN10/GEN11: genuine concurrency. Each attempt runs in its own PHP
 * process with its own database connection, against the configured test
 * database (PostgreSQL or MariaDB), and commits for real. Rows are scoped by
 * a random key prefix and removed afterwards; no other data is touched.
 */
class GenerationLeaseConcurrencyTest extends TestCase
{
    private string $prefix;

    protected function setUp(): void
    {
        parent::setUp();
        $database = (string) config('database.connections.'.config('database.default').'.database');
        if (! str_contains($database, 'test')) {
            $this->markTestSkipped('Concurrency tests commit rows: they only run against a test database.');
        }
        Artisan::call('migrate', ['--force' => true]);
        $this->prefix = 'lease-'.Str::random(10).'-';
    }

    protected function tearDown(): void
    {
        DB::table('idempotency_keys')->where('key', 'like', $this->prefix.'%')->delete();
        parent::tearDown();
    }

    /** GEN10: two simultaneous attempts at one operation: exactly one runs and publishes. */
    public function test_gen10_simultaneous_attempts_publish_once(): void
    {
        $key = $this->prefix.'same';
        $a = $this->spawn($key, 1500, 'A');
        usleep(300_000);
        $b = $this->spawn($key, 0, 'B');

        $results = [$this->finish($a), $this->finish($b)];
        $outcomes = array_column($results, 'outcome');
        sort($outcomes);

        $this->assertSame(['in_progress', 'performed'], $outcomes, json_encode($results));
        $this->assertSame(1, $this->published($key));
        $this->assertSame('completed', IdempotencyKey::where('key', $key)->value('status'));
        $this->assertSame('A', IdempotencyKey::where('key', $key)->first()->response['itinerary_id']);
    }

    /** GEN11: a worker taken over as stale cannot publish over its successor. */
    public function test_gen11_superseded_worker_cannot_commit(): void
    {
        $key = $this->prefix.'stale';
        $slow = $this->spawn($key, 3000, 'SLOW');
        $this->waitForKey($key);

        /* The slow worker stopped renewing long ago, as far as the row says. */
        DB::table('idempotency_keys')->where('key', $key)->update(['locked_at' => CarbonImmutable::now()->subMinutes(10)]);

        $fresh = $this->finish($this->spawn($key, 0, 'FRESH'));
        $late = $this->finish($slow);

        $this->assertSame('performed', $fresh['outcome'], json_encode($fresh));
        $this->assertSame('lease_lost', $late['outcome'], json_encode($late));
        $this->assertSame(1, $this->published($key), 'Only the successor published.');
        $this->assertSame(1, DB::table('idempotency_keys')->where('scope', 'lease-test-publish')->where('key', $key.'|FRESH')->count());
        $row = IdempotencyKey::where('key', $key)->first();
        $this->assertSame('completed', $row->status);
        $this->assertSame('FRESH', $row->response['itinerary_id']);

        /* A retry of the same operation now replays the successor's result. */
        $replay = $this->finish($this->spawn($key, 0, 'RETRY'));
        $this->assertSame(['outcome' => 'replayed', 'itinerary_id' => 'FRESH'], $replay);
    }

    private function published(string $key): int
    {
        return DB::table('idempotency_keys')->where('scope', 'lease-test-publish')->where('key', 'like', $key.'|%')->count();
    }

    private function waitForKey(string $key): void
    {
        for ($i = 0; $i < 100; $i++) {
            if (IdempotencyKey::where('key', $key)->exists()) {
                return;
            }
            usleep(50_000);
        }
        $this->fail('The first worker never started.');
    }

    /** @return array{0: resource, 1: array<int, resource>} */
    private function spawn(string $key, int $holdMs, string $label): array
    {
        $connection = config('database.connections.'.config('database.default'));
        $env = array_merge(getenv(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => (string) config('database.default'),
            'DB_HOST' => (string) ($connection['host'] ?? '127.0.0.1'),
            'DB_PORT' => (string) ($connection['port'] ?? ''),
            'DB_DATABASE' => (string) $connection['database'],
            'DB_USERNAME' => (string) ($connection['username'] ?? ''),
            'DB_PASSWORD' => (string) ($connection['password'] ?? ''),
            'DB_URL' => '',
        ]);
        $command = [PHP_BINARY, base_path('tests/Support/workers/generation-lease-worker.php'), $key, (string) $holdMs, $label];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
        $this->assertIsResource($process);

        return [$process, $pipes];
    }

    private function finish(array $handle): array
    {
        [$process, $pipes] = $handle;
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $lines = array_values(array_filter(explode("\n", trim((string) $out))));
        $decoded = $lines === [] ? null : json_decode(end($lines), true);
        $this->assertIsArray($decoded, 'Worker output: '.$out.' '.$err);

        return $decoded;
    }
}
