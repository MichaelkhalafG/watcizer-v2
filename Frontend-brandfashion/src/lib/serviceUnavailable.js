// A PAGE'S 500 IS A 503 (2026-12-06, Michael's 1(d)). A TWIN. Next has no supported way to answer a failed render with
// 503, so the status is mapped in the server process: installed once from instrumentation.js (Node runtime only), it
// wraps ServerResponse.prototype.writeHead - the one door every answer's status line goes through, written or implicit.
//
// WHAT CHANGES: a 500 to a GET or HEAD becomes 503 Service Unavailable with `Retry-After: 60` - "come back in a minute",
// the honest answer while core fails, and the one crawlers are told to retry. Nothing else: every other status as it
// was, and NEVER a POST or any other method (the cart, the checkout, the account forms keep their answers exactly - the
// money path does not move). Google treats 500 and 503 alike for a short outage; the stale page (cache-handler.js) is
// what keeps most visitors from seeing either.
//
// AND A GONE ADDRESS IS A 410 (item 14 (b), 2026-12-11): a 404 to a GET or HEAD whose address the page marked gone
// (goneMark.js: core's redirect map said no product will ever answer it) goes out as 410 Gone. Unmarked 404s stay 404.
//
// It never throws: if the wrapper cannot read the request, the answer goes out as Next wrote it.
import http from 'node:http'
import { takeGone } from './goneMark.js'

const INSTALLED = Symbol.for('storefront.serviceUnavailable')
export const RETRY_AFTER_S = 60

/** the status (and Retry-After) a response gets: [status, retryAfter|null]; `url` only for a 404 (was it marked gone?) */
export function mapStatus(status, method, url, take = takeGone) {
  const m = String(method || '').toUpperCase()
  if (status === 500 && (m === 'GET' || m === 'HEAD')) return [503, RETRY_AFTER_S]
  if (status === 404 && (m === 'GET' || m === 'HEAD') && url !== undefined && take(url)) return [410, null]
  return [status, null]
}

export function installServiceUnavailable(proto = http.ServerResponse.prototype) {
  if (proto[INSTALLED]) return false
  const original = proto.writeHead
  proto.writeHead = function writeHead(statusCode, ...rest) {
    try {
      const [status, retry] = mapStatus(statusCode, this.req?.method, this.req?.url)
      if (status !== statusCode) {
        if (typeof rest[0] === 'string') rest[0] = status === 410 ? 'Gone' : 'Service Unavailable'
        const headers = typeof rest[0] === 'string' ? rest[1] : rest[0]
        if (retry !== null) {
          if (Array.isArray(headers)) headers.push('Retry-After', String(retry))
          else if (!this.headersSent) this.setHeader('Retry-After', String(retry))
        }
        this.statusCode = status
        return original.call(this, status, ...rest)
      }
    } catch {
      // the answer goes out as written
    }
    return original.call(this, statusCode, ...rest)
  }
  proto[INSTALLED] = true
  return true
}
