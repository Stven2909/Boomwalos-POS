<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PosRuntimeConfigTest extends TestCase
{
    public function test_sqlite_usa_wal_y_busy_timeout_por_defecto(): void
    {
        $sqlite = config('database.connections.sqlite');

        $this->assertGreaterThanOrEqual(5000, $sqlite['busy_timeout']);
        $this->assertSame('WAL', strtoupper((string) $sqlite['journal_mode']));
        $this->assertSame('NORMAL', strtoupper((string) $sqlite['synchronous']));
    }

    public function test_los_pragmas_sqlite_se_aplican_sobre_archivo_real(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'pos-sqlite-');
        $this->assertIsString($path);

        try {
            config([
                'database.connections.sqlite_probe' => array_merge(
                    config('database.connections.sqlite'),
                    ['database' => $path],
                ),
            ]);
            DB::purge('sqlite_probe');
            $connection = DB::connection('sqlite_probe');

            $journal = strtolower((string) $connection->selectOne('PRAGMA journal_mode')->journal_mode);
            $busyTimeout = (int) $connection->selectOne('PRAGMA busy_timeout')->timeout;
            $synchronous = (int) $connection->selectOne('PRAGMA synchronous')->synchronous;

            $this->assertSame('wal', $journal);
            $this->assertGreaterThanOrEqual(5000, $busyTimeout);
            $this->assertSame(1, $synchronous);
        } finally {
            DB::purge('sqlite_probe');
            @unlink($path);
            @unlink($path.'-wal');
            @unlink($path.'-shm');
        }
    }

    public function test_la_cola_database_reintenta_despues_del_timeout_del_worker(): void
    {
        $retryAfter = (int) config('queue.connections.database.retry_after');
        $script = (string) file_get_contents(resource_path('scripts/windows/queue-worker.cmd'));

        preg_match('/--timeout=(\d+)/', $script, $matches);
        $workerTimeout = isset($matches[1]) ? (int) $matches[1] : 0;

        $this->assertSame(90, $workerTimeout);
        $this->assertGreaterThan($workerTimeout, $retryAfter);
    }

    public function test_watchdog_verifica_worker_ausente_y_reserved_at(): void
    {
        $script = (string) file_get_contents(resource_path('scripts/windows/watchdog.ps1'));

        $this->assertStringContainsString('queue:(work|listen)', $script);
        $this->assertStringContainsString('reserved_at IS NOT NULL AND reserved_at <', $script);
        $this->assertStringContainsString("QueueWorkerCmd = 'C:\\pos\\boomwalos-pos\\resources\\scripts\\windows\\queue-worker.cmd'", $script);
        $this->assertStringContainsString('queue-worker.cmd', $script);
        $this->assertStringContainsString('queue:work', $script);
        $this->assertStringContainsString('PRAGMA busy_timeout', $script);
    }
}
