import { readFile } from 'node:fs/promises'
import { compareMerge } from './verification/check.mjs'

const files = process.argv.slice(2)
if (files.length !== 3) throw new Error('Supply snapshots before merge, after merge and after GuideLink')
const [baseline, native, synced] = await Promise.all(files.map(async path => JSON.parse(await readFile(path, 'utf8'))))
const result = { native: compareMerge(baseline, native), synced: compareMerge(baseline, synced) }
console.log(JSON.stringify(result, null, 2))
if (!result.native.stable || !result.synced.stable) process.exitCode = 1
