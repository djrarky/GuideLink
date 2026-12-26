<?php

declare(strict_types=1);

namespace GuideLink\Migration;

use PDO;

// Minimal PostgreSQL fixture. Use only in an empty disposable database.
function fixture(PDO $db, string $path, int $plugin): void
{
    // Exercise the actual sync manifest so the transfer cannot silently
    // fall behind a change to the plugin API or permissions.
    $package = __DIR__.'/../../dist/sync/guidelink';
    if (! is_file($package.'/plugin.json') || ! is_file($package.'/plugin.js')) {
        throw new \RuntimeException('Build the sync package with npm --prefix api2 test first.');
    }
    mkdir($path, 0700);
    copy($package.'/plugin.json', $path.'/plugin.json');
    copy($package.'/plugin.js', $path.'/plugin.js');
    $manifest = json_decode(file_get_contents($path.'/plugin.json'), true, 512, JSON_THROW_ON_ERROR);

    $db->exec(<<<'SQL'
        CREATE TABLE users (id bigint PRIMARY KEY);
        CREATE TABLE playlists (id bigint PRIMARY KEY, user_id bigint, uuid text, status text, processing json);
        CREATE TABLE extension_plugins (id bigint PRIMARY KEY, plugin_id text UNIQUE, api_version text, version text,
            entrypoint text, permissions json, path text, available boolean, enabled boolean, installation_status text,
            validation_status text, trust_state text, integrity_status text, trusted_hashes json,
            manifest_hash text, entrypoint_hash text, plugin_hash text);
        CREATE TABLE plugin_guidelink_links (id bigint PRIMARY KEY, extension_plugin_id bigint, playlist_id bigint,
            extension_plugin_profile_id bigint, enabled boolean);
        CREATE TABLE plugin_guidelink_profiles (id bigint PRIMARY KEY, extension_plugin_id bigint, enabled boolean, settings json);
        CREATE TABLE extension_plugin_runs (status text);
        CREATE TABLE channel_scrubbers (playlist_id bigint, processing boolean, status text);
        CREATE TABLE sync_runs (playlist_id bigint, status text);
        CREATE TABLE channels (id bigint PRIMARY KEY, playlist_id bigint, user_id bigint, uuid text, created_at timestamp,
            updated_at timestamp, source_id text, stream_id text, enabled boolean, can_merge boolean,
            is_vod boolean, is_aio_failover_clone boolean, aio_integration_id bigint, channel numeric, sort numeric);
        CREATE TABLE channel_failovers (id bigint PRIMARY KEY, channel_id bigint, channel_failover_id bigint, sort integer);
        CREATE TABLE plugin_guidelink_quarantines (id bigint PRIMARY KEY, extension_plugin_id bigint, playlist_id bigint,
            channel_id bigint, original_can_merge boolean, created_at timestamp, updated_at timestamp);
        CREATE TABLE extension_plugin_channel_holds (
            channel_id bigint PRIMARY KEY REFERENCES channels(id) ON DELETE CASCADE,
            extension_plugin_id bigint NOT NULL REFERENCES extension_plugins(id) ON DELETE RESTRICT,
            user_id bigint NOT NULL REFERENCES users(id) ON DELETE CASCADE
        );
        SQL);
    $hashes = ['entrypoint_hash' => hash_file('sha256', $path.'/plugin.js'),
        'manifest_hash' => hash_file('sha256', $path.'/plugin.json')];
    $hashes['plugin_hash'] = digest(['plugin.js' => $hashes['entrypoint_hash'], 'plugin.json' => $hashes['manifest_hash']]);
    $db->prepare("INSERT INTO extension_plugins VALUES
        (?, ?, ?, ?, ?, ?, ?, true, false, 'installed', 'valid', 'trusted', 'verified', ?, ?, ?, ?)")
        ->execute([$plugin, $manifest['id'], $manifest['api_version'], $manifest['version'], $manifest['entrypoint'],
            encode($manifest['permissions']), $path, encode($hashes), $hashes['manifest_hash'], $hashes['entrypoint_hash'],
            $hashes['plugin_hash']]);
}
