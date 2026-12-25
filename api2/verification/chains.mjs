import { isDeepStrictEqual } from 'node:util'

export function compareChains(expected, projected) {
  const numbers = new Set([...Object.keys(expected), ...Object.keys(projected)])
  const primary = [], membership = [], order = []
  for (const n of numbers) {
    const a = expected[n] ?? [], b = projected[n] ?? []
    if (a[0] !== b[0]) primary.push(n)
    if (!isDeepStrictEqual(a.slice(1).sort(), b.slice(1).sort())) membership.push(n)
    else if (!isDeepStrictEqual(a.slice(1), b.slice(1))) order.push(n)
  }
  return { primary, membership, order }
}
