<?php

declare(strict_types=1);

use App\Modules\Settlement\Application\Services\SettlementLateService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\ConsoleOutputInterface;

/**
 * Real Laravel-bootstrapped worker used by Phase 2 concurrency tests.
 *
 * Reads one JSON payload from STDIN, boots the application against the
 * explicit test database configuration, waits for the barrier file written by
 * the parent test, invokes one SettlementLateService write and prints a single
 * RESULT:<json> line. All messages are single-line JSON so the parent can
 * parse them reliably.
 */
$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';

$raw = stream_get_contents(STDIN);
$config = json_decode($raw === false ? '' : $raw, true, 512, JSON_THROW_ON_ERROR);

$env = [
    'APP_ENV' => 'testing',
    'APP_KEY' => (string) ($config['app_key'] ?? ''),
    'APP_DEBUG' => 'true',
    'DB_CONNECTION' => 'pgsql',
    'DB_HOST' => (string) $config['database']['host'],
    'DB_PORT' => (string) $config['database']['port'],
    'DB_DATABASE' => (string) $config['database']['database'],
    'DB_USERNAME' => (string) $config['database']['username'],
    'DB_PASSWORD' => (string) ($config['database']['password'] ?? ''),
    'CACHE_STORE' => 'array',
    'SESSION_DRIVER' => 'array',
    'QUEUE_CONNECTION' => 'sync',
    'BROADCAST_CONNECTION' => 'null',
    'MAIL_MAILER' => 'array',
    'DINGTALK_ENABLED' => 'false',
];
foreach ($env as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

try {
    $app = require $root.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
} catch (Throwable $exception) {
    echo 'RESULT:'.json_encode([
        'ok' => false,
        'class' => $exception::class,
        'message' => 'bootstrap: '.$exception->getMessage(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
    exit(1);
}

/** @var ConsoleOutputInterface|null $unused */
config([
    'database.default' => 'pgsql',
    'database.connections.pgsql' => [
        ...(array) config('database.connections.pgsql'),
        ...$config['database'],
        'name' => 'pgsql',
    ],
    'settlements.late_write_enabled' => (bool) ($config['late_write_enabled'] ?? true),
    'queue.default' => 'sync',
    'dingtalk.enabled' => false,
    'services.settlement_exchange_rate.enabled' => false,
]);
DB::purge('pgsql');
CarbonImmutable::setTestNow((string) $config['test_now']);

try {
    Auth::loginUsingId((int) $config['actor_id']);
    if ((int) Auth::id() !== (int) $config['actor_id']) {
        throw new RuntimeException('Worker could not authenticate actor '.$config['actor_id']);
    }
} catch (Throwable $exception) {
    echo 'RESULT:'.json_encode([
        'ok' => false,
        'class' => $exception::class,
        'message' => 'auth: '.$exception->getMessage(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
    exit(1);
}

echo "READY\n";
flush();

$barrier = (string) $config['barrier_file'];
$deadline = microtime(true) + 15.0;
while (! file_exists($barrier)) {
    if (microtime(true) > $deadline) {
        echo 'RESULT:'.json_encode([
            'ok' => false,
            'class' => RuntimeException::class,
            'message' => 'barrier timeout',
        ])."\n";
        exit(1);
    }
    usleep(2000);
}

try {
    $late = app(SettlementLateService::class);
    $args = $config['args'];
    if ($config['action'] === 'revise') {
        $case = $late->revisePosted(
            (int) $args['case_id'],
            (int) $args['new_consumption_krw'],
            (int) $args['new_commission_krw'],
            (string) $args['reason'],
            (int) $args['expected_revision'],
            (string) $args['request_id'],
            (string) $args['preview_token'],
        );
    } elseif ($config['action'] === 'reverse') {
        $case = $late->reversePosted(
            (int) $args['case_id'],
            (string) $args['reason'],
            (int) $args['expected_revision'],
            (string) $args['request_id'],
            (string) $args['preview_token'],
        );
    } else {
        throw new RuntimeException('Unknown worker action: '.$config['action']);
    }
    echo 'RESULT:'.json_encode([
        'ok' => true,
        'result' => [
            'id' => (int) $case->id,
            'status' => (string) $case->status,
            'revision' => (int) $case->revision,
            'confirmed_consumption_krw' => (int) $case->confirmed_consumption_krw,
            'confirmed_commission_krw' => (int) $case->confirmed_commission_krw,
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
} catch (Throwable $exception) {
    echo 'RESULT:'.json_encode([
        'ok' => false,
        'class' => $exception::class,
        'message' => $exception->getMessage(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
}
flush();
exit(0);
