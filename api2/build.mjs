import { build } from 'esbuild'
import { copyFile, mkdir, readFile, writeFile } from 'node:fs/promises'

// The pending live planner needs one additional, host-specific permission.
// Keep a stock API 2.1 package until that permission is available upstream.
for (const variant of ['stock', 'native', 'sync']) {
  const native = variant !== 'stock'
  const sync = variant === 'sync'
  const output = sync ? 'dist/sync/guidelink' : native ? 'dist/native/guidelink-preview' : 'dist/guidelink-preview'
  await mkdir(output, { recursive: true })
  await build({
    entryPoints: [sync ? 'src/sync.ts' : 'src/plugin.ts'],
    outfile: output + '/plugin.js',
    bundle: true,
    define: { NATIVE_PLAN: JSON.stringify(native) },
    format: 'esm',
    platform: 'neutral',
    target: 'es2022',
    legalComments: 'inline',
  })
  const manifest = JSON.parse(await readFile('plugin.json', 'utf8'))
  if (native) manifest.permissions.push('live_policy')
  if (sync) {
    manifest.id = 'guidelink'
    manifest.name = 'GuideLink'
    manifest.description = 'Manually preview and apply verified Sky UK live selections on an isolated editor.'
    manifest.permissions.push('db_write', 'plugin_state', 'network_egress')
    manifest.settings = [
      { id: 'transport', type: 'select', label: 'TV Channel Lists download method', default: 'direct',
        options: { direct: 'Direct HTTPS', scrape_do: 'Scrape.do (standard request)' } },
      { id: 'source_cache_days', type: 'number', label: 'Reuse TV Channel Lists for (days)', default: 2 },
      { id: 'min_channels', type: 'number', label: 'Minimum lineup size', default: 100 },
      { id: 'max_drop_percent', type: 'number', label: 'Maximum lineup reduction (%)', default: 20 },
    ]
    manifest.actions.push({
      id: 'sync', label: 'Apply reviewed sync', dry_run: false,
      fields: [...manifest.actions[0].fields,
        { id: 'approval', type: 'text', label: 'Approval code from Preview sync', required: true }],
    })
    manifest.actions.push({
      id: 'import_baseline', label: 'Import PHP baseline once', dry_run: false,
      fields: manifest.actions[0].fields,
    })
    manifest.actions.push({
      id: 'refresh', label: 'Refresh TV Channel Lists', dry_run: false,
      fields: manifest.actions[0].fields,
    })
  }
  await writeFile(output + '/plugin.json', JSON.stringify(manifest, null, 2) + '\n')
  await copyFile('node_modules/@noble/hashes/LICENSE', output + '/LICENSE-noble-hashes')
  await copyFile('../LICENSE.md', output + '/LICENSE.md')
}
