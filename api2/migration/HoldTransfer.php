<?php

declare(strict_types=1);

namespace GuideLink\Migration;

use PDO;

require_once __DIR__.'/Snapshot.php';
require_once __DIR__.'/Installation.php';

/** Administrator-only transfer on the same database. Never imported by the plugin. */
final class HoldTransfer
{
    public function __construct(private PDO $db) {}

    public function plan(array $export, array $exclude = []): array
    {
        $this->db->beginTransaction();
        try {
            $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');

            return $this->inspect($export, $exclude);
        } finally {
            $this->db->rollBack();
        }
    }

    public function apply(array $export, array $approved): int
    {
        $this->db->beginTransaction();
        try {
            // One offline cutover. Also block new links, imports or jobs for which
            // there is no existing row to lock. Never wait behind an active writer.
            $this->db->exec("SET LOCAL lock_timeout = '3s'");
            $this->db->exec(<<<'SQL'
                LOCK TABLE public.extension_plugins, public.users, public.playlists,
                    public.plugin_guidelink_links, public.plugin_guidelink_profiles,
                    public.sync_runs, public.channel_scrubbers, public.extension_plugin_runs,
                    public.channels, public.channel_failovers, public.plugin_guidelink_quarantines,
                    public.extension_plugin_channel_holds IN SHARE ROW EXCLUSIVE MODE NOWAIT
                SQL);
            $plan = $this->inspect($export, $approved['exclude'] ?? []);
            if ($plan !== $approved || ! $plan['ids']) {
                throw new Refused('Empty or changed plan. Run a fresh dry run and review it.');
            }
            $scope = $plan['identity'];
            // This receipt survives state resets, a revoked hold and re-exporting the old PHP rows.
            $this->db->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS public.guidelink_hold_transfers (
                    plugin_id bigint NOT NULL, playlist_id bigint NOT NULL, user_id bigint NOT NULL,
                    plan_digest text NOT NULL, transferred integer NOT NULL,
                    completed_at timestamptz NOT NULL DEFAULT now(),
                    PRIMARY KEY (plugin_id, playlist_id)
                )
                SQL);
            $receipt = $this->db->prepare('INSERT INTO public.guidelink_hold_transfers
                (plugin_id, playlist_id, user_id, plan_digest, transferred) VALUES (?, ?, ?, ?, ?)');
            $receipt->execute([$scope['plugin'], $scope['playlist'], $scope['user'], digest($plan), count($plan['ids'])]);

            // The IDs come from the locked query. Only ownership rows are inserted.
            $insert = $this->db->prepare(<<<'SQL'
                INSERT INTO public.extension_plugin_channel_holds (channel_id, extension_plugin_id, user_id)
                SELECT value::bigint, ?, ? FROM json_array_elements_text(CAST(? AS json))
                SQL);
            $insert->execute([$scope['plugin'], $scope['user'], encode($plan['ids'])]);
            if ($insert->rowCount() !== count($plan['ids'])) {
                throw new Refused('Incomplete ownership transfer.');
            }
            $this->db->commit();

            return count($plan['ids']);
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
        }
    }

    private function inspect(array $export, array $exclude): array
    {
        $this->db->exec('SET LOCAL search_path = pg_catalog, public');
        $this->db->exec("SET LOCAL TIME ZONE 'UTC'");
        if (($export['format'] ?? null) !== 'guidelink-holds-v1' || empty($export['snapshot']['identity'])
            || empty($export['captured']) || empty($export['php_version'])
            || ! preg_match('/^[a-f0-9]{64}$/D', $export['source_hash'] ?? '')) {
            throw new Refused('Expected a dedicated PHP hold export.');
        }
        $identity = $export['snapshot']['identity'];
        $plugin = positiveId($identity['plugin']);
        $playlist = positiveId($identity['playlist']);
        $tables = one($this->db, "SELECT to_regclass('public.extension_plugin_channel_holds') AS native,
            to_regclass('public.guidelink_hold_transfers') AS receipt");
        if (! $tables['native']) {
            throw new Refused('The native holds table is missing. Check the editor upgrade.');
        }
        if ($tables['receipt'] && one($this->db, 'SELECT EXISTS (SELECT 1 FROM public.guidelink_hold_transfers
            WHERE plugin_id = ? AND playlist_id = ?) AS done', [$plugin, $playlist])['done']) {
            throw new Refused('This playlist has already been transferred. Revoked holds cannot be reclaimed.');
        }
        $target = Installation::verify($this->db, $plugin);
        $current = Snapshot::read($this->db, $plugin, $playlist, positiveId($identity['region']));
        if ($current !== $export['snapshot']) {
            throw new Refused('Legacy evidence changed. Check the installation, profile, holds and feed identities.');
        }

        $query = $this->db->prepare(<<<'SQL'
            SELECT h.channel_id, h.extension_plugin_id, h.user_id
            FROM extension_plugin_channel_holds h JOIN plugin_guidelink_quarantines q ON q.channel_id = h.channel_id
            WHERE q.extension_plugin_id = ? AND q.playlist_id = ? ORDER BY h.channel_id
            SQL);
        $query->execute([$plugin, $playlist]);
        $existing = $query->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $exclude = array_map(positiveId(...), $exclude);
        sort($exclude, SORT_NUMERIC);
        $manual = array_fill_keys($exclude, true);
        if (count($manual) !== count($exclude) || array_diff_key($manual, $current['holds'])) {
            throw new Refused('Every exclusion must be a distinct channel ID in this export.');
        }
        $ids = $skipped = [];
        foreach ($current['holds'] as $id => $hold) {
            $reason = match (true) {
                isset($manual[$id]) => 'manual_exclusion',
                isset($existing[$id]) => 'existing_owner',
                default => $hold['skip'],
            };
            if ($reason === null) {
                $ids[] = $id;
            } else {
                $skipped[$id] = $reason;
            }
        }

        return [
            'format' => 'guidelink-transfer-v1', 'identity' => $identity, 'inventory' => $current['inventory'],
            'export_digest' => digest($export), 'target_hash' => $target, 'ownership_digest' => digest($existing),
            'exclude' => $exclude, 'legacy' => count($current['holds']), 'eligible' => count($ids),
            'skipped' => $skipped, 'ids' => $ids,
        ];
    }
}
