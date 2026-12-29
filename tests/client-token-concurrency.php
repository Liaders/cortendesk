<?php

// Local-only integration check. Uses an isolated temporary SQLite database.
$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';

use App\Models\ClientToken;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

$worker = ($argv[1] ?? '') === 'worker';
$database = $worker ? $argv[2] : tempnam(sys_get_temp_dir(), 'statusdesk-race-');
foreach ([
    'APP_ENV' => 'testing', 'APP_KEY' => 'base64:eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHg=',
    'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database, 'CACHE_STORE' => 'array',
    'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'BCRYPT_ROUNDS' => '4',
] as $name => $value) {
    putenv($name.'='.$value);
    $_ENV[$name] = $_SERVER[$name] = $value;
}
$app = require $root.'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();
config(['database.connections.sqlite.busy_timeout' => 10000]);

if ($worker) {
    $id = (int) $argv[3];
    $mode = $argv[4];
    $gate = $argv[5];
    Carbon::setTestNow('2026-12-01 10:00:00');
    $token = ClientToken::findOrFail($id);
    echo "ready\n";
    flush();
    $until = microtime(true) + 20;
    while (! file_exists($gate)) {
        if (microtime(true) > $until) {
            throw new RuntimeException('Timeout');
        } usleep(10000);
    }
    if ($mode === 'late') {
        Carbon::setTestNow('2026-12-01 11:00:00');
        $token->recordActivity();
        touch($gate.'.done');
    } elseif ($mode === 'revoke') {
        $token->delete();
        touch($gate.'.done');
    } else {
        while (! file_exists($gate.'.done')) {
            if (microtime(true) > $until) {
                throw new RuntimeException('Timeout');
            }usleep(10000);
        }
        $ok = $token->recordActivity();
        if ($mode === 'revoked' && $ok) {
            throw new RuntimeException('Revoked token accepted');
        }
    }
    exit;
}
$files = [$database];
$children = [];
try {
    Artisan::call('migrate', ['--force' => true]);
    Carbon::setTestNow('2026-12-01 10:00:00');
    $user = User::create(['username' => 'race-only', 'password' => 'test', 'is_active' => true]);
    foreach ([['late', 'old'], ['revoke', 'revoked']] as $jobs) {
        $token = ClientToken::issue($user);
        $gate = tempnam(sys_get_temp_dir(), 'token-gate-');
        unlink($gate);
        $files[] = $gate;
        $files[] = $gate.'.done';
        foreach ($jobs as $job) {
            $p = new Process([PHP_BINARY, 'tests/client-token-concurrency.php', 'worker', $database, (string) $token->id, $job, $gate]);
            $p->setTimeout(30);
            $p->start();
            $children[] = $p;
            $p->waitUntil(fn () => str_contains($p->getOutput(), 'ready'));
            if (! $p->isRunning()) {
                throw new RuntimeException($p->getErrorOutput());
            }
        }
        touch($gate);
        foreach ($children as $p) {
            $p->wait();
            if (! $p->isSuccessful()) {
                throw new RuntimeException($p->getErrorOutput());
            }
        }
        $children = [];
        if ($jobs[0] === 'late') {
            if ($token->fresh()->expires_at->format('Y-m-d H:i:s') !== '2026-12-31 11:00:00') {
                throw new RuntimeException('Deadline reduced');
            }
            if ($token->fresh()->last_used_at->format('H:i:s') !== '11:00:00') {
                throw new RuntimeException('Activity reduced');
            }
        } elseif ($token->fresh() !== null) {
            throw new RuntimeException('Token resurrected');
        }
        echo $jobs[0]." two-process PASS\n";
    }
} finally {
    foreach ($children as $p) {
        $p->stop();
    }
    DB::disconnect();
    foreach ($files as $f) {
        if (file_exists($f)) {
            unlink($f);
        }
    }
}
