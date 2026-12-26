import { wikiUrl } from './wiki.ts'

export interface Transport {
  http: {
    get(url: string, options: { timeout: number }): {
      status: number, body: string, headers: Record<string, string>
    }
  }
  files: { read(path: string): string | null }
}

export function requestUrl(ctx: Transport, method: unknown) {
  if (method === 'direct') return wikiUrl
  if (method !== 'scrape_do') throw new Error('Select a TV Channel Lists download method')
  // Settings and run payloads are visible to operators. Keep the token
  // in the installation's private plugin-data directory instead.
  const token = ctx.files.read('scrape-do.token')?.trim()
  if (!token || /\s/.test(token)) throw new Error('Configure the private Scrape.do token file')
  return 'https://api.scrape.do/?token=' + encodeURIComponent(token) + '&url=' + encodeURIComponent(wikiUrl) +
    '&super=false&geoCode=GB&render=false&blockResources=false'
}

export interface Usage {
  requests: number
  http_status?: number
  credits_used: number | null
  credits_remaining?: number | null
}

export function download(ctx: Transport, url: string, usage: Usage) {
  const paid = url !== wikiUrl
  usage.requests = 1
  usage.credits_used = paid ? null : 0
  // The host may include the URL in a transport exception. Never pass
  // that exception, response text or arbitrary headers into a run result.
  const response = ctx.http.get(url, { timeout: 60 })
  usage.http_status = response.status
  if (paid) {
    const credits = (name: string) => {
      const value = Object.entries(response.headers).find(([k]) => k.toLowerCase() === name)?.[1]
      return value && /^\d+$/.test(value) && Number.isSafeInteger(Number(value)) ? Number(value) : null
    }
    usage.credits_used = credits('scrape.do-request-cost')
    usage.credits_remaining = credits('scrape.do-remaining-credits')
  }
  if (response.status !== 200) throw new Error('Source unavailable')
  return response.body
}
