import http from 'node:http'
import { afterAll, beforeAll, describe, expect, it } from 'vitest'
import { installServiceUnavailable, mapStatus, RETRY_AFTER_S } from '../src/lib/serviceUnavailable.js'

// A PAGE'S 500 IS A 503 (Michael's 1(d), 2026-12-06). A TWIN. A real HTTP server with its own response class, so the
// wrapper is proven on Node's writeHead - written and implicit - without touching the process-wide prototype.

class Res extends http.ServerResponse {}
let server
let base
beforeAll(async () => {
  expect(installServiceUnavailable(Res.prototype)).toBe(true)
  expect(installServiceUnavailable(Res.prototype)).toBe(false) // once
  server = http.createServer({ ServerResponse: Res }, (req, res) => {
    const how = new URL(req.url, 'http://x').searchParams.get('how')
    if (how === 'implicit') {
      res.statusCode = 500
      res.end('failed')
    } else if (how === 'explicit') {
      res.writeHead(500, { 'Content-Type': 'text/plain' })
      res.end('failed')
    } else if (how === 'message') {
      res.writeHead(500, 'Internal Server Error', ['Content-Type', 'text/plain'])
      res.end('failed')
    } else if (how === 'notfound') {
      res.statusCode = 404
      res.end('none')
    } else {
      res.end('ok')
    }
  })
  await new Promise((r) => server.listen(0, '127.0.0.1', r))
  base = `http://127.0.0.1:${server.address().port}`
})
afterAll(() => new Promise((r) => server.close(r)))

describe('the status map', () => {
  it('maps 500 to 503 for GET and HEAD only', () => {
    expect(mapStatus(500, 'GET')).toEqual([503, RETRY_AFTER_S])
    expect(mapStatus(500, 'head')).toEqual([503, RETRY_AFTER_S])
    expect(mapStatus(500, 'POST')).toEqual([500, null])
    expect(mapStatus(500, undefined)).toEqual([500, null])
    expect(mapStatus(404, 'GET')).toEqual([404, null])
    expect(mapStatus(502, 'GET')).toEqual([502, null])
    expect(RETRY_AFTER_S).toBe(60)
  })
})

describe('on a real server', () => {
  for (const how of ['implicit', 'explicit', 'message']) {
    it(`answers a GET's 500 (${how}) with 503 and Retry-After: 60`, async () => {
      const r = await fetch(`${base}/?how=${how}`)
      expect([r.status, r.headers.get('retry-after'), await r.text()]).toEqual([503, '60', 'failed'])
    })
  }

  it('answers a HEAD the same way', async () => {
    const r = await fetch(`${base}/?how=implicit`, { method: 'HEAD' })
    expect([r.status, r.headers.get('retry-after')]).toEqual([503, '60'])
  })

  it('leaves a POST\'s 500 alone (the cart and the checkout keep their answers)', async () => {
    const r = await fetch(`${base}/?how=implicit`, { method: 'POST', body: 'x' })
    expect([r.status, r.headers.get('retry-after')]).toEqual([500, null])
  })

  it('leaves every other status alone', async () => {
    const nf = await fetch(`${base}/?how=notfound`)
    const ok = await fetch(`${base}/`)
    expect([nf.status, nf.headers.get('retry-after'), ok.status]).toEqual([404, null, 200])
  })
})
