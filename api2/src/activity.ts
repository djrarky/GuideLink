// Expected contention before any writes can wait until the next trigger.
// Invalid inputs, stale approvals and partial writes must remain failures.
export class Busy extends Error {
  constructor(readonly reason: 'writer' | 'playlist' | 'guide', message: string) {
    super(message)
  }
}
