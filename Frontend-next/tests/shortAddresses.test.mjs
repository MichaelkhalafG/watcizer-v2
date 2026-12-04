import { createRequire } from 'node:module'
import { describe, expect, it } from 'vitest'

const require = createRequire(import.meta.url)
const config = require('../next.config.js')

// SHORT ADDRESSES THAT HAD NO PAGE (2026-12-04). A TWIN. /blog (and /ar/blog, asked 13 times), /about and /contact answer
// one 301 to the page that exists, in both languages; an article and the blog's feed are not touched by the rule.
describe('the short addresses', () => {
  it('send /blog, /about and /contact to their pages, with the /ar twins', async () => {
    const rules = await config.redirects()
    const to = (source) => rules.find((r) => r.source === source)
    const expected = { '/blog': '/blogs', '/about': '/about-us', '/contact': '/contact-us' }
    for (const [source, destination] of Object.entries(expected)) {
      expect(to(source)).toMatchObject({ destination, permanent: true })
      expect(to(`/ar${source}`)).toMatchObject({ destination: `/ar${destination}`, permanent: true })
    }
  })

  it('leave an article, the feed and the long names alone', async () => {
    const rules = await config.redirects()
    const { pathToRegexp } = require('next/dist/compiled/path-to-regexp')
    const hit = (path) => rules.filter((r) => ['/blog', '/about', '/contact', '/ar/blog', '/ar/about', '/ar/contact'].includes(r.source)).some((r) => pathToRegexp(r.source).test(path))
    for (const path of ['/blog', '/ar/blog', '/about', '/ar/contact']) expect(hit(path)).toBe(true)
    for (const path of ['/blog/some-article', '/blog/feed', '/blogs', '/about-us', '/contact-us', '/ar/blog/some-article']) expect(hit(path)).toBe(false)
  })
})
