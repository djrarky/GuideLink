<?php

declare(strict_types=1);

namespace GuideLink\Migration;

use PDO;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Verify the registered production package, including its files on disk. */
final class Installation
{
    public static function verify(PDO $db, int $id): string
    {
        $plugin = one($db, <<<'SQL'
            SELECT id, path, entrypoint, api_version, version, permissions, trusted_hashes,
                   manifest_hash, entrypoint_hash, plugin_hash
            FROM extension_plugins WHERE plugin_id = 'guidelink'
                AND installation_status = 'installed' AND validation_status = 'valid'
                AND available AND enabled IS FALSE
                AND trust_state = 'trusted' AND integrity_status = 'verified'
            SQL);
        if ($plugin['id'] !== $id || $plugin['api_version'] !== '2.1.0' || ! $plugin['path']) {
            throw new Refused('Expected the original installation and the trusted, disabled API 2.1 production package.');
        }

        $root = realpath($plugin['path']);
        if (! $root || $root === '/' || ! is_dir($root)) {
            throw new Refused('Mount the installed GuideLink directory at the editor path.');
        }
        $files = self::hashes($root);
        $manifest = json_decode(file_get_contents($root.'/plugin.json'), true, 512, JSON_THROW_ON_ERROR);
        $permissions = json_decode($plugin['permissions'], true, 512, JSON_THROW_ON_ERROR);
        if (($manifest['id'] ?? null) !== 'guidelink' || ($manifest['entrypoint'] ?? null) !== 'plugin.js'
            || $plugin['entrypoint'] !== 'plugin.js' || $manifest['api_version'] !== $plugin['api_version']
            || $manifest['version'] !== $plugin['version'] || $manifest['permissions'] !== $permissions
            || array_diff(['db_read', 'live_policy'], $permissions)) {
            throw new Refused('The manifest, installed permissions or plugin ID are incompatible.');
        }
        $trusted = json_decode($plugin['trusted_hashes'], true, 512, JSON_THROW_ON_ERROR);
        foreach (['manifest_hash' => $files['plugin.json'] ?? null, 'entrypoint_hash' => $files['plugin.js'] ?? null,
            'plugin_hash' => digest($files)] as $key => $hash) {
            if (! $hash || $hash !== $plugin[$key] || $hash !== ($trusted[$key] ?? null)) {
                throw new Refused('Installed files differ from the trusted Rust package.');
            }
        }

        return $plugin['plugin_hash'];
    }

    /** Match the Rust editor's manifest::hashes file selection and sorted relative paths. */
    private static function hashes(string $root): array
    {
        $entries = new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS);
        $visible = new RecursiveCallbackFilterIterator($entries, static function ($entry): bool {
            if ($entry->isLink()) {
                throw new Refused('Symlinks in the installed package are unsupported.');
            }

            return ! str_starts_with($entry->getFilename(), '.');
        });
        $files = [];
        foreach (new RecursiveIteratorIterator($visible) as $file) {
            if (in_array($file->getExtension(), ['js', 'mjs', 'json'], true)) {
                $files[substr($file->getPathname(), strlen($root) + 1)] = hash_file('sha256', $file->getPathname());
            }
        }
        ksort($files, SORT_STRING);

        return $files;
    }
}
