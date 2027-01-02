// "Is my order paid yet?" - the page that says "Payment being confirmed" asks core by itself (2 Jan 2027).
//
// A plain GET to our own API with the payment's ticket (core: ReturnTicket); the answer is yes or no. Never the payment
// provider, and no header of ours, so the browser sends ONE request and no preflight. At once, then every 5 seconds for a
// minute, then every 15 seconds up to 5 minutes: 29 questions at most. A hidden tab asks nothing and goes on when it is
// seen again. A failed or refused question is silent: the next one comes at its own time.
import { API_BASE, STOREFRONT_CODE } from './env'

export const MAX_CHECKS = 29
const EVERY_5_SECONDS = 12

/** The pause after question `n` (1 = the first), in milliseconds; null = that was the last one. */
export const pauseAfter = (n) => (n >= MAX_CHECKS ? null : n <= EVERY_5_SECONDS ? 5000 : 15000)

/** true = paid, false = not yet or no answer, null = core knows no such ticket (stop asking). */
export async function askPaid(ticket, { fetcher = fetch } = {}) {
  try {
    const res = await fetcher(`${API_BASE}/v2/${STOREFRONT_CODE}/orders/${encodeURIComponent(ticket)}/payment`, {
      cache: 'no-store',
      credentials: 'omit',
      signal: AbortSignal.timeout(10000),
    })
    if (res.status === 404) return null
    return res.ok ? (await res.json())?.data?.paid === true : false
  } catch {
    return false
  }
}

/** Ask until the order is paid, the questions are used up, or the page is left. Returns the function that stops it. */
export function watchPayment(ticket, onPaid, { ask = askPaid, doc = document } = {}) {
  let stopped = false
  let timer = null
  let asked = 0
  let waiting = false

  const next = async () => {
    if (stopped) return
    if (doc.hidden) {
      waiting = true
      return
    }
    asked += 1
    const paid = await ask(ticket)
    if (stopped) return
    if (paid) {
      stop()
      onPaid()
      return
    }
    const pause = paid === null ? null : pauseAfter(asked)
    if (pause === null) stop()
    else timer = setTimeout(next, pause)
  }
  const seen = () => {
    if (!doc.hidden && waiting) {
      waiting = false
      next()
    }
  }
  const stop = () => {
    stopped = true
    clearTimeout(timer)
    doc.removeEventListener('visibilitychange', seen)
  }
  doc.addEventListener('visibilitychange', seen)
  next()
  return stop
}
