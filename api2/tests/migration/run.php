<?php

declare(strict_types=1);

namespace GuideLink\Migration;

use PDO;
use PDOException;
use RuntimeException;

require_once __DIR__.'/../../migration/HoldTransfer.php';
require_once __DIR__.'/fixture.php';

function check(bool $ok, string $description): void
{
    if (! $ok) {
        throw new RuntimeException($description);
    }
    echo "ok $description\n";
}

function refused(callable $action, string $reason): void
{
    try {
        $action();
    } catch (Refused $e) {
        check(str_contains($e->getMessage(), $reason), $reason);

        return;
    }
    throw new RuntimeException("Expected refusal for $reason");
}

function run(PDO $db, PDO $concurrent, string $path): void
{
    fixture($db, $path, 1);
    $db->exec(<<<'SQL'
        INSERT INTO users VALUES (5), (6);
        INSERT INTO playlists VALUES (3,5,'fixture','completed','{}');
        INSERT INTO plugin_guidelink_profiles VALUES (8,1,true,'{"provider":"sky","region":"7","guide_epg_id":9}');
        INSERT INTO plugin_guidelink_links VALUES (4,1,3,8,true);
        INSERT INTO extension_plugins (id,plugin_id) VALUES (2,'other');
        INSERT INTO channels
        SELECT n,3,5,NULL,now(),now(),n::text,'',false,false,false,false,NULL,NULL,NULL
        FROM generate_series(1,15) n;
        INSERT INTO plugin_guidelink_quarantines SELECT n,1,3,n,n<>2,now(),now() FROM generate_series(1,14) n;
        UPDATE channels SET user_id=6 WHERE id=3;
        UPDATE channels SET enabled=true WHERE id=4;
        UPDATE channels SET can_merge=true WHERE id=5;
        UPDATE channels SET is_vod=true WHERE id=6;
        UPDATE channels SET is_aio_failover_clone=true WHERE id=7;
        UPDATE channels SET aio_integration_id=12 WHERE id=8;
        UPDATE channels SET source_id='12' WHERE id=13;
        INSERT INTO channel_failovers VALUES (1,9,10,0);
        INSERT INTO extension_plugin_channel_holds VALUES (11,2,5);
        SQL);
    $tool = new HoldTransfer($db);
    $export = ['format' => 'guidelink-holds-v1', 'captured' => gmdate('c'), 'php_version' => 'test',
        'source_hash' => str_repeat('a', 64),
        'snapshot' => Snapshot::read($db, 1, 3, 7)];
    $plan = fn () => $tool->plan($export, [14]);
    $review = $plan();
    check($review['ids'] === [1] && $review['inventory']['unowned_disabled'] === 1, 'only the owned, eligible legacy row');
    check($review['skipped'] === [
        2 => 'originally_disabled', 3 => 'wrong_scope_or_missing', 4 => 'flags_changed', 5 => 'flags_changed',
        6 => 'unsupported_channel', 7 => 'unsupported_channel', 8 => 'unsupported_channel',
        9 => 'linked', 10 => 'linked', 11 => 'existing_owner', 12 => 'ambiguous_provider_id',
        13 => 'ambiguous_provider_id', 14 => 'manual_exclusion',
    ], 'manual choices, unsupported feeds, links and other plugins remain protected');
    $untouched = fn () => $db->query("SELECT to_regclass('public.guidelink_hold_transfers') IS NULL
        AND (SELECT count(*) FROM extension_plugin_channel_holds)=1")->fetchColumn();
    check($untouched(), 'dry run creates no rows or receipt');
    refused(fn () => $tool->plan($export, [15]), 'distinct channel ID');
    refused(fn () => $tool->plan(['version' => 3]), 'dedicated PHP hold export');
    $apply = fn () => $tool->apply($export, $review);
    foreach ([
        ["INSERT INTO sync_runs VALUES (3,'running')", 'DELETE FROM sync_runs', 'Wait for imports'],
        ["INSERT INTO channel_scrubbers VALUES (3,true,'idle')", 'DELETE FROM channel_scrubbers', 'Wait for imports'],
        ["INSERT INTO extension_plugin_runs VALUES ('pending')", 'DELETE FROM extension_plugin_runs', 'Wait for imports'],
        ["UPDATE extension_plugins SET plugin_id='guidelink-preview' WHERE id=1", "UPDATE extension_plugins SET plugin_id='guidelink' WHERE id=1", 'Missing or ambiguous'],
        ["UPDATE extension_plugins SET api_version='2.1.0' WHERE id=1", "UPDATE extension_plugins SET api_version='2.2.0' WHERE id=1", 'API 2.2 sync package'],
        ["UPDATE extension_plugins SET trust_state='blocked' WHERE id=1", "UPDATE extension_plugins SET trust_state='trusted' WHERE id=1", 'Missing or ambiguous'],
        ["UPDATE channels SET source_id='reused' WHERE id=1", "UPDATE channels SET source_id='1' WHERE id=1", 'evidence changed'],
        ["UPDATE channels SET stream_id='new' WHERE id=1", "UPDATE channels SET stream_id='' WHERE id=1", 'evidence changed'],
        ['UPDATE plugin_guidelink_quarantines SET id=99 WHERE id=1', 'UPDATE plugin_guidelink_quarantines SET id=1 WHERE id=99', 'evidence changed'],
        ['INSERT INTO channel_failovers VALUES (2,1,15,0)', 'DELETE FROM channel_failovers WHERE id=2', 'evidence changed'],
        ['INSERT INTO extension_plugin_channel_holds VALUES (1,2,5)', 'DELETE FROM extension_plugin_channel_holds WHERE channel_id=1', 'changed plan'],
    ] as [$change, $restore, $reason]) {
        $db->exec($change);
        refused($apply, $reason);
        $db->exec($restore);
    }
    file_put_contents($path.'/extra.js', '// modified');
    refused($apply, 'differ from the trusted');
    unlink($path.'/extra.js');
    $different = $export;
    $different['snapshot']['identity']['plugin'] = 5;
    refused(fn () => $tool->plan($different), 'original installation');
    $tampered = $review;
    $tampered['ids'][] = 14;
    refused(fn () => $tool->apply($export, $tampered), 'changed plan');
    $concurrent->beginTransaction();
    $concurrent->exec('UPDATE channels SET can_merge=true WHERE id=1');
    try {
        $apply();
        throw new RuntimeException('Concurrent edit was ignored.');
    } catch (PDOException $e) {
        check($e->getCode() === '55P03', 'active writer blocks the migration');
    } finally {
        $concurrent->rollBack();
    }
    $db->exec('ALTER TABLE extension_plugin_channel_holds ADD CONSTRAINT fail_test CHECK(channel_id <> 1)');
    try {
        $apply();
        throw new RuntimeException('Expected insert failure.');
    } catch (PDOException $e) {
        check($e->getCode() === '23514' && $untouched(), 'failed insert also rolls back the receipt');
    }
    $db->exec('ALTER TABLE extension_plugin_channel_holds DROP CONSTRAINT fail_test');
    $channels = fn () => $db->query('SELECT * FROM channels ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $before = $channels();
    check($apply() === 1 && $before === $channels(), 'only ownership is transferred');
    check($db->query('SELECT * FROM extension_plugin_channel_holds ORDER BY channel_id')->fetchAll(PDO::FETCH_NUM)
        === [[1, 1, 5], [11, 2, 5]], 'the original other owner is unchanged');
    $db->exec('DELETE FROM extension_plugin_channel_holds WHERE channel_id=1');
    refused($plan, 'already been transferred');
    refused($apply, 'already been transferred');
    check($db->query('SELECT count(*) FROM extension_plugin_channel_holds')->fetchColumn() === 1,
        'a revoked hold stays revoked');
}

if (PHP_SAPI !== 'cli' || getenv('PGDATABASE') !== 'guidelink_test') {
    file_put_contents('php://stderr', "Point PGDATABASE at an empty guidelink_test database.\n");
    exit(1);
}
$db = new PDO('pgsql:application_name=guidelink-test');
if ($db->query("SELECT EXISTS (SELECT 1 FROM pg_tables WHERE schemaname='public')")->fetchColumn()) {
    throw new RuntimeException('Use an empty, disposable database.');
}
$path = sys_get_temp_dir().'/guidelink-'.bin2hex(random_bytes(8));
try {
    run($db, new PDO('pgsql:application_name=guidelink-test'), $path);
} finally {
    if (is_dir($path)) {
        foreach (glob($path.'/*') as $file) {
            unlink($file);
        }
        rmdir($path);
    }
}
