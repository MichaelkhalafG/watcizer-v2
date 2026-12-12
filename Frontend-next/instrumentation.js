// Next calls register() once when the server starts (2026-10-30): the process-level log lines, src/lib/processLog.js.
// Node runtime only — the middleware's edge runtime has no process events, and the import stays out of its bundle.
export async function register() {
  if (process.env.NEXT_RUNTIME === 'nodejs') {
    const { installProcessLog } = await import('./src/lib/processLog.js')
    installProcessLog()
    // a page's 500 answered as 503 + Retry-After (Michael's 1(d), 2026-12-06): GET/HEAD only, src/lib/serviceUnavailable.js
    const { installServiceUnavailable } = await import('./src/lib/serviceUnavailable.js')
    installServiceUnavailable()
  }
}
