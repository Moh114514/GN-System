<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDO;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class PermissionDatabaseConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_system_identity_and_business_role_cannot_commit_concurrently(): void
    {
        $pdo = $this->connection();
        $userId = (int) $pdo->query("INSERT INTO users (name,email,password,role,is_super_admin,is_active,created_at,updated_at) VALUES ('Concurrency','permission-'||gen_random_uuid()::text||'@example.test','unused','customer_service',false,true,now(),now()) RETURNING id")->fetchColumn();
        try {
            $roleId = (int) $pdo->query("SELECT id FROM business_roles WHERE key='customer_service'")->fetchColumn();
            $this->race(
                ['UPDATE users SET system_role=? WHERE id=?', ['operations_director', $userId]],
                ['INSERT INTO user_business_roles (user_id,role_id) VALUES (?,?)', [$userId, $roleId]],
            );
            $row = $pdo->query('SELECT system_role, (SELECT count(*) FROM user_business_roles WHERE user_id=users.id) AS roles FROM users WHERE id='.$userId)->fetch(PDO::FETCH_ASSOC);
            $this->assertTrue($row['system_role'] === null || (int) $row['roles'] === 0);
        } finally {
            $pdo->exec('DELETE FROM user_business_roles WHERE user_id='.$userId);
            $pdo->exec('DELETE FROM users WHERE id='.$userId);
        }
    }

    public function test_parent_period_and_child_position_cannot_commit_an_invalid_interval_concurrently(): void
    {
        $pdo = $this->connection();
        $userId = (int) $pdo->query("INSERT INTO users (name,email,password,role,is_super_admin,is_active,created_at,updated_at) VALUES ('Period','period-'||gen_random_uuid()::text||'@example.test','unused','customer_service',false,true,now(),now()) RETURNING id")->fetchColumn();
        $groupId = (int) $pdo->query("INSERT INTO business_groups (code,name,is_active,created_at,updated_at) VALUES ('period-'||substr(gen_random_uuid()::text,1,12),'Period',true,now(),now()) RETURNING id")->fetchColumn();
        $membershipId = (int) $pdo->query("INSERT INTO business_group_memberships (business_group_id,user_id,member_role,effective_from,reason,created_at,updated_at) VALUES ($groupId,$userId,NULL,'2026-01-01','Concurrency test',now(),now()) RETURNING id")->fetchColumn();
        try {
            $this->race(
                ['UPDATE business_group_memberships SET effective_until=? WHERE id=?', ['2026-02-01', $membershipId]],
                ['INSERT INTO business_group_membership_roles (membership_id,business_group_id,role_key,effective_from,reason,created_at,updated_at) VALUES (?,?,?,?,?,now(),now())', [$membershipId, $groupId, 'customer_service', '2026-03-01', 'Concurrency test']],
            );
            $invalid = (int) $pdo->query("SELECT count(*) FROM business_group_membership_roles p JOIN business_group_memberships m ON m.id=p.membership_id WHERE m.id=$membershipId AND NOT (daterange(m.effective_from,m.effective_until+1,'[)') @> daterange(p.effective_from,p.effective_until+1,'[)'))")->fetchColumn();
            $this->assertSame(0, $invalid);
        } finally {
            $pdo->exec('DELETE FROM business_group_membership_roles WHERE membership_id='.$membershipId);
            $pdo->exec('DELETE FROM business_group_memberships WHERE id='.$membershipId);
            $pdo->exec('DELETE FROM business_groups WHERE id='.$groupId);
            $pdo->exec('DELETE FROM users WHERE id='.$userId);
        }
    }

    public function test_override_writer_waiting_on_a_row_lock_rechecks_the_committed_version(): void
    {
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $pdo = $this->connection();
        $config = DB::connection()->getConfig();
        $writer = new Process([PHP_BINARY, '-r', <<<'PHP'
$config = json_decode(fgets(STDIN), true, 512, JSON_THROW_ON_ERROR);
$pdo = new PDO($config['dsn'], $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->beginTransaction();
$pdo->prepare('UPDATE users SET permission_version=permission_version+1 WHERE id=?')->execute([$config['user']]);
$pdo->prepare("INSERT INTO user_permission_overrides (user_id,permission_key,effect,scope_keys,reason) VALUES (?,'offline.customers.view','deny','[]','First writer')")->execute([$config['user']]);
echo "READY\n"; flush();
$blocked = $pdo->prepare('SELECT pg_backend_pid() = ANY(pg_blocking_pids(?))');
$deadline = microtime(true) + 10;
do {
    $blocked->execute([$config['waiter']]);
    if ($blocked->fetchColumn()) {
        $pdo->commit();
        exit(0);
    }
    usleep(10000);
} while (microtime(true) < $deadline);
throw new RuntimeException('The second editor never waited on the first editor.');
PHP]);
        $writer->setTimeout(15);
        $userId = (int) $pdo->query("INSERT INTO users (name,email,password,role,is_super_admin,is_active,created_at,updated_at) VALUES ('Editor','edit-'||gen_random_uuid()::text||'@example.test','unused','customer_service',false,true,now(),now()) RETURNING id")->fetchColumn();
        DB::beginTransaction();
        try {
            $expected = (int) DB::table('users')->where('id', $userId)->value('permission_version');
            $writer->setInput(json_encode(['dsn' => $this->dsn(), 'username' => $config['username'], 'password' => $config['password'],
                'user' => $userId, 'waiter' => DB::scalar('SELECT pg_backend_pid()')], JSON_THROW_ON_ERROR)."\n");
            $writer->start();
            $this->assertTrue($writer->waitUntil(fn (): bool => str_contains($writer->getOutput(), 'READY')), $writer->getErrorOutput());
            try {
                app(PermissionManagementGateway::class)->setOverride($userId, 'offline.customers.view', 'inherit', [], 'Second writer', $admin->id, $expected);
                $this->fail('The waiting editor overwrote a concurrent deny.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('version', $e->errors());
            }
            $this->assertSame(0, $writer->wait(), $writer->getErrorOutput());
            $this->assertDatabaseHas('users', ['id' => $userId, 'permission_version' => $expected + 1]);
            $this->assertDatabaseHas('user_permission_overrides', ['user_id' => $userId, 'effect' => 'deny', 'reason' => 'First writer']);
        } finally {
            if ($writer->isRunning()) {
                $writer->stop();
            }
            DB::rollBack();
            $pdo->exec('DELETE FROM users WHERE id='.$userId);
        }
    }

    private function connection(): PDO
    {
        $config = DB::connection()->getConfig();
        $this->assertMatchesRegularExpression('/(?:^gn_system_test$|_test$|_testing$)/', (string) $config['database']);

        return new PDO($this->dsn(), $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private function dsn(): string
    {
        $config = DB::connection()->getConfig();

        return sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']);
    }

    /** @param array{string, list<int|string>} $first @param array{string, list<int|string>} $second */
    private function race(array $first, array $second): void
    {
        $worker = <<<'PHP'
$config = json_decode(fgets(STDIN), true, 512, JSON_THROW_ON_ERROR);
$pdo = new PDO($config['dsn'], $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("SET lock_timeout = '10s'");
try {
    $pdo->beginTransaction();
    $pdo->prepare($config['statement'][0])->execute($config['statement'][1]);
    echo "READY\n"; flush();
    $deadline = microtime(true) + 15;
    while (! file_exists($config['barrier'])) {
        if (microtime(true) > $deadline) { throw new RuntimeException('Concurrent commit barrier timed out.'); }
        usleep(10000);
    }
    $pdo->commit();
    echo "RESULT:committed\n";
} catch (PDOException $exception) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    echo 'RESULT:'.$exception->getCode()."\n";
}
PHP;
        $processes = [];
        $barrier = sys_get_temp_dir().'/gn-permission-race-'.bin2hex(random_bytes(16));
        try {
            foreach ([$first, $second] as $statement) {
                $process = new Process([PHP_BINARY, '-r', $worker]);
                $process->setTimeout(20);
                $config = DB::connection()->getConfig();
                $process->setInput(json_encode(['barrier' => $barrier, 'dsn' => $this->dsn(), 'username' => $config['username'], 'password' => $config['password'], 'statement' => $statement], JSON_THROW_ON_ERROR)."\n");
                $process->start();
                $processes[] = $process;
                $this->assertTrue($process->waitUntil(fn (): bool => str_contains($process->getOutput(), 'READY')), $process->getErrorOutput());
            }
            touch($barrier);
            $outcomes = [];
            foreach ($processes as $process) {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput());
                preg_match('/RESULT:([^\s]+)/', $process->getOutput(), $matches);
                $outcomes[] = $matches[1] ?? 'missing';
            }
            $this->assertContains('committed', $outcomes);
            $this->assertCount(1, array_filter($outcomes, fn (string $result): bool => in_array($result, ['23514', '40P01'], true)), json_encode($outcomes, JSON_THROW_ON_ERROR));
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
            if (file_exists($barrier)) {
                unlink($barrier);
            }
        }
    }
}
