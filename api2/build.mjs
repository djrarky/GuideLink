import { build } from 'esbuild'
import { copyFile, mkdir, readFile, writeFile } from 'node:fs/promises'

// The pending live planner needs one additional, host-specific permission.
// Keep a stock API 2.1 package until that permission is available upstream.
for (const native of [false, true]) {
  const output = native ? 'dist/native/guidelink-preview' : 'dist/guidelink-preview'
  await mkdir(output, { recursive: true })
  await build({
    entryPoints: ['src/plugin.ts'],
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
  await writeFile(output + '/plugin.json', JSON.stringify(manifest, null, 2) + '\n')
  await copyFile('node_modules/@noble/hashes/LICENSE', output + '/LICENSE-noble-hashes')
  await copyFile('../LICENSE.md', output + '/LICENSE.md')
}
