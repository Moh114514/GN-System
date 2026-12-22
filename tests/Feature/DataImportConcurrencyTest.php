<?php

namespace Tests\Feature;

use App\Infrastructure\Concurrency\SettlementPeriodLock;
use DateTimeInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Real multi-connection concurrency checks for historical import rollback and
 * import upsert. Only the isolated gn_system_test database is ever used:
 * the test process, raw PDO fixtures and child processes all assert the
 * database name before touching any row.
 */
final class DataImportConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_concurrent_rollbacks_of_the_same_batch_only_one_succeeds(): void
    {
        $pdo = $this->connection();
        $userId = null;
        $batchId = null;
        $processes = [];

        try {
            $userId = $this->insertUser($pdo);
            $completedAt = now()->subMinutes(5);
            $batchId = $this->insertBatch($pdo, $userId, $completedAt, now()->addHours(23));
            $this->insertInstitution($pdo, $batchId, $completedAt->subMinute());
            $config = $this->workerConfig([
                'action' => 'rollback',
                'batch_id' => $batchId,
                'user_id' => $userId,
            ]);

            // Hold the batch row so both rollback workers reach their lock in a
            // known state before either can commit. Without the batch-row lock
            // both workers read Completed and can commit a second rollback.
            $pdo->beginTransaction();
            $pdo->prepare('SELECT id FROM import_batches WHERE id = ? FOR UPDATE')->execute([$batchId]);
            foreach ([0, 1] as $ignored) {
                $processes[] = $this->startWorker($config);
            }
            $pids = array_map(fn (Process $process): int => $this->waitForWorkerPid($process), $processes);
            $this->waitForWorkersBlocked($pdo, $processes, $pids);
            $pdo->commit();

            $outcomes = array_map(fn (Process $process): array => $this->waitForOutcome($process), $processes);
            $states = array_column($outcomes, 'state');
            sort($states);
            $this->assertSame(
                ['blocked', 'committed'],
                $states,
                json_encode($outcomes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            );

            foreach ($outcomes as $outcome) {
                if ($outcome['state'] === 'committed') {
                    $this->assertSame(2, $outcome['version'], 'A successful rollback must bump the report data version after commit.');
                } else {
                    $this->assertSame(1, $outcome['version'], 'A blocked rollback must not bump the report data version.');
                    $this->assertStringContainsString('RuntimeException', $outcome['message']);
                    $this->assertMatchesRegularExpression('/回滚窗口|状态已改变/u', $outcome['message']);
                }
            }

            $this->assertSame(
                'rolled_back',
                (string) $pdo->query('SELECT status FROM import_batches WHERE id = '.$pdo->quote($batchId))->fetchColumn(),
            );
            $this->assertSame(
                0,
                (int) $pdo->query('SELECT count(*) FROM institutions WHERE import_batch_id = '.$pdo->quote($batchId))->fetchColumn(),
            );
            $this->assertSame(
                1,
                (int) $pdo->query('SELECT count(*) FROM activity_log WHERE causer_id = '.$userId)->fetchColumn(),
                'Exactly one rollback may write its audit entry.',
            );
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
            if ($userId !== null) {
                $this->deleteRows($pdo, 'DELETE FROM activity_log WHERE causer_id = ?', [$userId]);
            }
            if ($batchId !== null) {
                $this->deleteRows($pdo, 'DELETE FROM institutions WHERE import_batch_id = ?', [$batchId]);
                $this->deleteRows($pdo, 'DELETE FROM import_batches WHERE id = ?', [$batchId]);
            }
            if ($userId !== null) {
                $this->deleteRows($pdo, 'DELETE FROM users WHERE id = ?', [$userId]);
            }
        }
    }

    public function test_rollback_waits_for_the_agent_month_period_lock_before_deleting(): void
    {
        $pdo = $this->connection();
        $userId = null;
        $batchId = null;
        $agentId = null;
        $typeCode = null;
        $process = null;

        try {
            $userId = $this->insertUser($pdo);
            $batchId = $this->insertBatch($pdo, $userId, now()->subMinutes(5), now()->addHours(23));
            [$agentId, $typeCode] = $this->insertAgent($pdo, 'LK');
            $this->insertMonthlyDetailRow($pdo, $batchId, 'LK-'.$typeCode, '2026-07-16');
            $scope = SettlementPeriodLock::agentMonth($agentId, '2026-07');

            $pdo->beginTransaction();
            $pdo->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))')->execute([$scope]);
            $process = $this->startWorker($this->workerConfig([
                'action' => 'rollback',
                'batch_id' => $batchId,
                'user_id' => $userId,
            ]));
            $pid = $this->waitForWorkerPid($process);
            $this->waitForAdvisoryLockWait($pdo, $pid, $process, 'rollback did not wait for the imported agent-month period lock');
            $pdo->commit();

            $outcome = $this->waitForOutcome($process);
            $this->assertSame('committed', $outcome['state'], $outcome['message']);
            $this->assertSame(2, $outcome['version'], 'A successful rollback must bump the report data version after commit.');
            $this->assertSame(
                'rolled_back',
                (string) $pdo->query('SELECT status FROM import_batches WHERE id = '.$pdo->quote($batchId))->fetchColumn(),
            );
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($process !== null && $process->isRunning()) {
                $process->stop();
            }
            if ($userId !== null) {
                $this->deleteRows($pdo, 'DELETE FROM activity_log WHERE causer_id = ?', [$userId]);
            }
            if ($batchId !== null) {
                $this->deleteRows($pdo, 'DELETE FROM import_batches WHERE id = ?', [$batchId]);
            }
            if ($userId !== null) {
                $this->deleteRows($pdo, 'DELETE FROM users WHERE id = ?', [$userId]);
            }
            if ($agentId !== null) {
                $this->deleteRows($pdo, 'DELETE FROM agents WHERE id = ?', [$agentId]);
            }
            if ($typeCode !== null) {
                $this->deleteRows($pdo, 'DELETE FROM agent_type_codes WHERE code = ?', [$typeCode]);
            }
        }
    }

    public function test_imported_settlement_upsert_waits_for_the_agent_month_period_lock(): void
    {
        $pdo = $this->connection();
        $agentId = null;
        $typeCode = null;
        $batchId = (string) Str::uuid();
        $process = null;

        try {
            [$agentId, $typeCode] = $this->insertAgent($pdo, 'UP');
            $scope = SettlementPeriodLock::agentMonth($agentId, '2026-07');

            $pdo->beginTransaction();
            $pdo->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))')->execute([$scope]);
            $process = $this->startWorker($this->workerConfig([
                'action' => 'upsert_settlement',
                'agent_id' => $agentId,
                'batch_id' => $batchId,
            ]));
            $pid = $this->waitForWorkerPid($process);
            $this->waitForAdvisoryLockWait($pdo, $pid, $process, 'settlement upsert did not wait for the agent-month period lock');
            $pdo->commit();

            $outcome = $this->waitForOutcome($process);
            $this->assertSame('committed', $outcome['state'], $outcome['message']);
            $this->assertStringStartsWith('settlement-', $outcome['message']);

            $statement = $pdo->prepare('SELECT agent_id, status, generation_status FROM settlements WHERE import_batch_id = ?');
            $statement->execute([$batchId]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            $this->assertIsArray($row);
            $this->assertSame($agentId, (int) $row['agent_id']);
            $this->assertSame('draft', $row['status']);
            $this->assertSame('not_applicable', $row['generation_status']);
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($process !== null && $process->isRunning()) {
                $process->stop();
            }
            $this->deleteRows($pdo, 'DELETE FROM settlements WHERE import_batch_id = ?', [$batchId]);
            if ($agentId !== null) {
                $this->deleteRows($pdo, 'DELETE FROM agents WHERE id = ?', [$agentId]);
            }
            if ($typeCode !== null) {
                $this->deleteRows($pdo, 'DELETE FROM agent_type_codes WHERE code = ?', [$typeCode]);
            }
        }
    }

    private function connection(): PDO
    {
        $config = DB::connection()->getConfig();
        $this->assertMatchesRegularExpression('/(?:^gn_system_test$|_test$|_testing$)/', (string) $config['database']);

        return new PDO($this->dsn(), (string) $config['username'], (string) ($config['password'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }

    private function dsn(): string
    {
        $config = DB::connection()->getConfig();

        return sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']);
    }

    /** @param array<string, mixed> $overrides @return array<string, mixed> */
    private function workerConfig(array $overrides): array
    {
        $config = DB::connection()->getConfig();

        return array_replace([
            'base_path' => base_path(),
            'host' => (string) $config['host'],
            'port' => (int) $config['port'],
            'database' => (string) $config['database'],
            'username' => (string) $config['username'],
            'password' => (string) ($config['password'] ?? ''),
            'app_key' => (string) config('app.key'),
        ], $overrides);
    }

    /** @return array<string, string> */
    private function workerEnvironment(): array
    {
        $config = DB::connection()->getConfig();
        $environment = getenv();
        if (! is_array($environment)) {
            $environment = [];
        }

        return array_replace($environment, [
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'true',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => (string) $config['host'],
            'DB_PORT' => (string) $config['port'],
            'DB_DATABASE' => (string) $config['database'],
            'DB_USERNAME' => (string) $config['username'],
            'DB_PASSWORD' => (string) ($config['password'] ?? ''),
            'DB_URL' => '',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'BROADCAST_CONNECTION' => 'null',
            'MAIL_MAILER' => 'array',
        ]);
    }

    /** @param array<string, mixed> $config */
    private function startWorker(array $config): Process
    {
        $process = new Process(
            [PHP_BINARY, '-r', $this->workerScript()],
            base_path(),
            $this->workerEnvironment(),
            null,
            30,
        );
        $process->setInput(json_encode($config, JSON_THROW_ON_ERROR)."\n");
        $process->start();

        return $process;
    }

    private function workerScript(): string
    {
        return <<<'PHP'
$config = json_decode((string) fgets(STDIN), true, 512, JSON_THROW_ON_ERROR);
foreach ([
    'APP_ENV' => 'testing',
    'APP_DEBUG' => 'true',
    'APP_KEY' => $config['app_key'],
    'DB_CONNECTION' => 'pgsql',
    'DB_HOST' => $config['host'],
    'DB_PORT' => (string) $config['port'],
    'DB_DATABASE' => $config['database'],
    'DB_USERNAME' => $config['username'],
    'DB_PASSWORD' => (string) $config['password'],
    'DB_URL' => '',
    'CACHE_STORE' => 'array',
    'SESSION_DRIVER' => 'array',
    'QUEUE_CONNECTION' => 'sync',
    'BROADCAST_CONNECTION' => 'null',
    'MAIL_MAILER' => 'array',
] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}
require $config['base_path'].'/vendor/autoload.php';
$app = require $config['base_path'].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$database = (string) Illuminate\Support\Facades\DB::selectOne('SELECT current_database() AS name')->name;
if (preg_match('/(?:^gn_system_test$|_test$|_testing$)/', $database) !== 1) {
    fwrite(STDERR, 'Unsafe database: '.$database."\n");
    exit(2);
}
$applicationName = $config['action'] === 'rollback' ? 'gn-import-rollback-worker' : 'gn-import-upsert-worker';
Illuminate\Support\Facades\DB::statement("SET application_name = '".$applicationName."'");
$pid = (int) Illuminate\Support\Facades\DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
echo 'READY pid='.$pid."\n";
flush();
try {
    if ($config['action'] === 'rollback') {
        app(App\Modules\DataImport\Application\Services\ImportBatchRollback::class)->rollback(
            App\Modules\DataImport\Infrastructure\Models\ImportBatch::query()->findOrFail($config['batch_id']),
            (int) $config['user_id'],
        );
        echo 'RESULT:committed version='.App\Infrastructure\Reporting\ReportDataVersion::current()." message=rolled-back\n";
    } else {
        $settlementId = app(App\Modules\Settlement\Application\Contracts\SettlementImportGateway::class)->upsertSettlement(
            new App\Modules\Settlement\Application\Data\SettlementImportData(
                agentId: (int) $config['agent_id'],
                periodStart: Carbon\CarbonImmutable::parse('2026-07-01'),
                periodEnd: Carbon\CarbonImmutable::parse('2026-07-31'),
                settledOn: null,
                exchangeRateKrwPerCny: null,
                totalConsumptionKrw: 0,
                totalCommissionKrw: 0,
                payoutAmountCnyFen: 0,
                status: 'draft',
                importBatchId: $config['batch_id'],
                agentSnapshot: null,
            ),
        );
        echo 'RESULT:committed version=0 message=settlement-'.$settlementId."\n";
    }
} catch (Throwable $exception) {
    echo 'RESULT:blocked version='.App\Infrastructure\Reporting\ReportDataVersion::current().' message='.get_class($exception).' '.str_replace(["\r", "\n"], ' ', $exception->getMessage())."\n";
}
PHP;
    }

    /**
     * Wait until every worker has a non-granted lock in pg_locks. Both the
     * batch-row lock (fixed) and the batch UPDATE / institution DELETE
     * contention (unfixed) leave the worker waiting on another transaction.
     *
     * @param  list<Process>  $processes
     * @param  list<int>  $pids
     */
    private function waitForWorkersBlocked(PDO $pdo, array $processes, array $pids, float $timeout = 20.0): void
    {
        $deadline = microtime(true) + $timeout;
        $statement = $pdo->prepare('SELECT count(*) FROM pg_locks WHERE pid = ? AND NOT granted');
        do {
            $blocked = 0;
            foreach ($pids as $pid) {
                $statement->execute([$pid]);
                if ((int) $statement->fetchColumn() > 0) {
                    $blocked++;
                }
            }
            if ($blocked >= count($pids)) {
                return;
            }
            foreach ($processes as $process) {
                if (! $process->isRunning()) {
                    $this->fail('Rollback worker exited before the concurrency barrier: '.$process->getOutput().$process->getErrorOutput());
                }
            }
            usleep(20000);
        } while (microtime(true) < $deadline);

        $this->fail('Rollback workers did not block on the batch row lock: '.implode(' | ', array_map(
            static fn (Process $process): string => $process->getOutput().$process->getErrorOutput(),
            $processes,
        )));
    }

    private function waitForWorkerPid(Process $process, float $timeout = 20.0): int
    {
        $deadline = microtime(true) + $timeout;
        do {
            if (preg_match('/READY pid=(\d+)/', $process->getOutput(), $matches) === 1) {
                return (int) $matches[1];
            }
            if (! $process->isRunning()) {
                $this->fail('Worker exited before READY: '.$process->getOutput().$process->getErrorOutput());
            }
            usleep(10000);
        } while (microtime(true) < $deadline);

        $this->fail('Worker did not become ready: '.$process->getErrorOutput());
    }

    private function waitForAdvisoryLockWait(PDO $pdo, int $pid, Process $process, string $failureMessage, float $timeout = 15.0): void
    {
        $deadline = microtime(true) + $timeout;
        $statement = $pdo->prepare("SELECT count(*) FROM pg_locks WHERE pid = ? AND locktype = 'advisory' AND NOT granted");
        do {
            $statement->execute([$pid]);
            if ((int) $statement->fetchColumn() > 0) {
                return;
            }
            if (! $process->isRunning()) {
                $this->fail($failureMessage.': '.$process->getOutput().$process->getErrorOutput());
            }
            usleep(10000);
        } while (microtime(true) < $deadline);

        $this->fail($failureMessage.' before the timeout.');
    }

    /** @return array{state: string, version: int, message: string} */
    private function waitForOutcome(Process $process): array
    {
        $this->assertSame(0, $process->wait(), $process->getErrorOutput());
        $output = $process->getOutput();
        $this->assertMatchesRegularExpression('/RESULT:(committed|blocked) version=(\d+) message=(.*)/', $output);
        preg_match('/RESULT:(committed|blocked) version=(\d+) message=(.*)/', $output, $matches);

        return [
            'state' => $matches[1],
            'version' => (int) $matches[2],
            'message' => trim($matches[3]),
        ];
    }

    private function insertUser(PDO $pdo): int
    {
        $statement = $pdo->prepare(
            'INSERT INTO users (name, email, password, role, is_super_admin, system_role, is_active, invitation_status, created_at, updated_at) '
            ."VALUES ('Import concurrency', ?, 'unused', 'super_admin', true, 'super_admin', true, 'accepted', now(), now()) RETURNING id",
        );
        $statement->execute(['import-concurrency-'.bin2hex(random_bytes(8)).'@example.test']);
        $id = (int) $statement->fetchColumn();
        $this->assertGreaterThan(0, $id);

        return $id;
    }

    private function insertBatch(PDO $pdo, int $userId, DateTimeInterface $completedAt, DateTimeInterface $expiresAt): string
    {
        $batchId = (string) Str::uuid();
        $now = now()->format('Y-m-d H:i:s');
        $statement = $pdo->prepare(
            'INSERT INTO import_batches (id, created_by, kind, status, total_rows, valid_rows, completed_at, rollback_expires_at, created_at, updated_at) '
            ."VALUES (?, ?, 'historical', 'completed', 0, 0, ?, ?, ?, ?)",
        );
        $statement->execute([
            $batchId,
            $userId,
            $completedAt->format('Y-m-d H:i:s'),
            $expiresAt->format('Y-m-d H:i:s'),
            $now,
            $now,
        ]);

        return $batchId;
    }

    private function insertInstitution(PDO $pdo, string $batchId, DateTimeInterface $timestamp): void
    {
        $statement = $pdo->prepare(
            'INSERT INTO institutions (code, name, is_active, import_batch_id, created_at, updated_at) VALUES (?, ?, true, ?, ?, ?)',
        );
        $statement->execute([
            'CONC-'.strtoupper(bin2hex(random_bytes(4))),
            'Concurrency imported institution',
            $batchId,
            $timestamp->format('Y-m-d H:i:s'),
            $timestamp->format('Y-m-d H:i:s'),
        ]);
    }

    /** @return array{int, string} */
    private function insertAgent(PDO $pdo, string $prefix): array
    {
        $typeCode = strtoupper(bin2hex(random_bytes(2)));
        $agentCode = $prefix.'-'.$typeCode;
        $now = now()->format('Y-m-d H:i:s');

        $statement = $pdo->prepare(
            'INSERT INTO agent_type_codes (code, name, is_system, is_active, created_at, updated_at) '
            ."VALUES (?, 'Concurrency lock type', true, true, ?, ?) RETURNING id",
        );
        $statement->execute([$typeCode, $now, $now]);
        $typeId = (int) $statement->fetchColumn();

        $statement = $pdo->prepare(
            'INSERT INTO agents (agent_type_code_id, code, name, cooperation_status, created_at, updated_at) '
            ."VALUES (?, ?, 'Concurrency lock agent', 'active', ?, ?) RETURNING id",
        );
        $statement->execute([$typeId, $agentCode, $now, $now]);
        $agentId = (int) $statement->fetchColumn();

        return [$agentId, $typeCode];
    }

    private function insertMonthlyDetailRow(PDO $pdo, string $batchId, string $agentCode, string $occurredOn): void
    {
        $now = now()->format('Y-m-d H:i:s');
        $file = $pdo->prepare(
            'INSERT INTO import_files (import_batch_id, original_name, extension, mime_type, size_bytes, sha256, encrypted_path, status, created_at, updated_at) '
            ."VALUES (?, 'concurrency.csv', 'csv', 'text/csv', 10, ?, 'imports/concurrency.enc', 'parsed', ?, ?) RETURNING id",
        );
        $file->execute([$batchId, hash('sha256', $batchId), $now, $now]);
        $fileId = (int) $file->fetchColumn();

        $row = $pdo->prepare(
            'INSERT INTO import_rows (import_batch_id, import_file_id, source_row, profile, status, normalized_data, created_at, updated_at) '
            ."VALUES (?, ?, 2, 'monthly_detail', 'valid', ?, ?, ?)",
        );
        $row->execute([
            $batchId,
            $fileId,
            json_encode(['agent_code' => $agentCode, 'occurred_on' => $occurredOn], JSON_THROW_ON_ERROR),
            $now,
            $now,
        ]);
    }

    /** @param list<scalar> $parameters */
    private function deleteRows(PDO $pdo, string $sql, array $parameters): void
    {
        $pdo->prepare($sql)->execute($parameters);
    }
}
