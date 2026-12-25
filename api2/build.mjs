import { build } from 'esbuild'
import { copyFile, mkdir } from 'node:fs/promises'

const output = 'dist/guidelink-preview'
await mkdir(output, { recursive: true })
await build({
  entryPoints: ['src/plugin.ts'],
  outfile: output + '/plugin.js',
  bundle: true,
  format: 'esm',
  platform: 'neutral',
  target: 'es2022',
  legalComments: 'inline',
})
await copyFile('plugin.json', output + '/plugin.json')
await copyFile('node_modules/@noble/hashes/LICENSE', output + '/LICENSE-noble-hashes')
await copyFile('../LICENSE.md', output + '/LICENSE.md')
