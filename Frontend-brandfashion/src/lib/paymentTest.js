import http from '../Context/api'

/*
 * THE TEST CHECKOUT (30 Dec 2026, core's App\Domain\Payment\TestPass). Brand Fashion only.
 *
 * A payment contract in TEST mode is never in a customer's list. The person who manages payments opens this page from
 * dashboard > Payments; the address then ends in `#paytest=<pass>`, a part no browser sends to a server. It is taken out
 * of the address bar here at once, kept for this tab with a random key of this browser, and sent with the two requests
 * that need it: the methods list and the order. Core decides everything: without a valid pass the page is exactly what
 * every customer sees, and nothing here can make a test method appear or be accepted.
 *
 * While a pass is held no analytics event leaves this page: a test is not a checkout.
 */
const KEY = 'bf_payment_test'
const HOUR = 60 * 60 * 1000
const PATHS = /(^|\/)v2\/[a-z0-9_-]+\/(payment-methods|orders)$/i

const hex = (bytes) => Array.from(window.crypto.getRandomValues(new Uint8Array(bytes)), (b) => b.toString(16).padStart(2, '0')).join('')

/** Take the pass out of the address, once. */
export function takePaymentTest() {
  try {
    const m = /^#paytest=([a-f0-9]{48})$/.exec(window.location.hash)
    if (!m) return
    window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search)
    window.sessionStorage.setItem(KEY, JSON.stringify({ pass: `${m[1]}.${hex(24)}`, until: Date.now() + HOUR }))
  } catch {
    // no storage or no crypto: this tab stays a customer's page
  }
}

/** The pass this tab holds, or null. */
export function paymentTestPass() {
  try {
    const held = JSON.parse(window.sessionStorage.getItem(KEY) || 'null')
    if (held && typeof held.pass === 'string' && held.until > Date.now()) return held.pass
    if (held) window.sessionStorage.removeItem(KEY)
  } catch {
    // unreadable: no pass
  }
  return null
}

/** The request as it leaves: the header only on the two paths, only while a pass is held. */
export function withPaymentTest(config) {
  if (typeof window === 'undefined' || !PATHS.test(String(config.url || '').split('?')[0])) return config
  const pass = paymentTestPass()
  if (pass) config.headers['X-Payment-Test'] = pass
  return config
}

if (typeof window !== 'undefined') {
  takePaymentTest() // before the page asks for the list
  http.interceptors.request.use(withPaymentTest)
}
