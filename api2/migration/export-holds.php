<?php

declare(strict_types=1);

namespace GuideLink\Migration;

use App\Models\Plugin;
use App\Plugins\PluginIntegrityService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Throwable;

require_once __DIR__.'/Snapshot.php';

if (PHP_SAPI !== 'cli' || $argc !== 3 || ! is_file('bootstrap/app.php')) {
    file_put_contents('php://stderr', "Run from the PHP editor root with the playlist ID and Sky region.\n");
    exit(1);
}

try {
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $db = DB::connection()->getPdo();
    $db->beginTransaction();
    try {
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $db->exec("SET LOCAL TIME ZONE 'UTC'");
        $plugin = Plugin::where('plugin_id', 'guidelink')->sole();
        if (! $plugin->isTrusted() || ! $plugin->hasVerifiedIntegrity() || ! $plugin->isInstalled()
            || ! $plugin->available || $plugin->validation_status !== 'valid' || $plugin->entrypoint !== 'Plugin.php'
            || $plugin->hasActiveRuns()) {
            throw new Refused('Check the PHP installation, integrity and running jobs.');
        }
        $hashes = $app->make(PluginIntegrityService::class)->hashesForPlugin($plugin->path, $plugin->entrypoint);
        foreach (['manifest_hash', 'entrypoint_hash', 'plugin_hash'] as $key) {
            if (! $hashes[$key] || $hashes[$key] !== $plugin->$key || $hashes[$key] !== ($plugin->trusted_hashes[$key] ?? null)) {
                throw new Refused('PHP files differ from the trusted installation.');
            }
        }
        $snapshot = Snapshot::read($db, $plugin->id, positiveId($argv[1]), positiveId($argv[2]));
        $export = [
            'format' => 'guidelink-holds-v1', 'captured' => gmdate('c'),
            'php_version' => $plugin->version, 'source_hash' => $plugin->plugin_hash, 'snapshot' => $snapshot,
        ];
    } finally {
        $db->rollBack();
    }
    echo encode($export), PHP_EOL;
} catch (Throwable $e) {
    file_put_contents('php://stderr', ($e instanceof Refused ? $e->getMessage() : 'Hold export failed. Check the PHP editor and legacy schema.').PHP_EOL);
    exit(1);
}
