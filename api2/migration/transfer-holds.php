<?php

declare(strict_types=1);

namespace GuideLink\Migration;

use PDO;
use Throwable;

require_once __DIR__.'/HoldTransfer.php';

function readPrivate(string $path): array
{
    if (! is_file($path) || (fileperms($path) & 0077) !== 0) {
        throw new Refused('Use a private local file with mode 0600.');
    }

    return json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
}

try {
    if (PHP_SAPI !== 'cli' || ! getenv('PGDATABASE') || ! getenv('PGHOST') || ! getenv('PGUSER')) {
        throw new Refused('Run from a CLI with PGHOST, PGDATABASE and PGUSER configured.');
    }
    $transfer = new HoldTransfer(new PDO('pgsql:application_name=guidelink-holds'));
    if (($argv[1] ?? '') === 'plan' && $argc >= 3) {
        $plan = $transfer->plan(readPrivate($argv[2]), array_slice($argv, 3));
        echo encode($plan), PHP_EOL;
        fprintf(STDERR, "Dry run: %d legacy, %d eligible, %d skipped. No writes.\n",
            $plan['legacy'], $plan['eligible'], count($plan['skipped']));
    } elseif (($argv[1] ?? '') === 'apply' && $argc === 4) {
        $approved = readPrivate($argv[3]);
        $count = $transfer->apply(readPrivate($argv[2]), $approved);
        echo encode(['transferred' => $count, 'plan_digest' => digest($approved)]), PHP_EOL;
    } else {
        throw new Refused('Use plan EXPORT [EXCLUDED_CHANNEL_ID ...] or apply EXPORT REVIEWED_PLAN.');
    }
} catch (Throwable $e) {
    file_put_contents('php://stderr', ($e instanceof Refused ? $e->getMessage()
        : 'Transfer stopped. Check the private files, PostgreSQL schema, privileges and editor activity.').PHP_EOL);
    exit(1);
}
