import { describe, expect, it } from 'vitest'
import { fixedRedirect } from '../src/lib/fixedRedirects.js'

// SHORT ADDRESSES THAT HAD NO PAGE (2026-12-04). Brand Fashion's own test since M4 (the same day): the rules live in the
// middleware's table, not in next.config.js as on Watchizer. /blog (and /ar/blog, asked 13 times), /about and /contact
// answer one permanent redirect to the page that exists, in both languages; an article and the blog's feed are not
// touched by the rule. And the WordPress shop's address of the Tommy Hilfiger 1791479 goes to the product's address here.
describe('the short addresses', () => {
  it('send /blog, /about and /contact to their pages, with the /ar twins', () => {
    const expected = { '/blog': '/blogs', '/about': '/about-us', '/contact': '/contact-us' }
    for (const [source, destination] of Object.entries(expected)) {
      expect(fixedRedirect(source, '', '')).toEqual({ status: 308, location: destination })
      expect(fixedRedirect(`/ar${source}`, '', '')).toEqual({ status: 308, location: `/ar${destination}` })
      expect(fixedRedirect(`${source}/`, '?a=1', '')).toEqual({ status: 308, location: `${destination}?a=1` })
    }
  })

  it('leave an article, the feed and the long names alone', () => {
    for (const path of ['/blog/some-article', '/blog/feed', '/blogs', '/about-us', '/contact-us', '/ar/blog/some-article']) {
      expect(fixedRedirect(path, '', '')).toBeNull()
    }
  })

  it('sends the old Tommy Hilfiger 1791479 address to the product, in both languages', () => {
    const to = '/product/tommy-hilfigermens-analog-wrist-watch-45-mm-black-1791479'
    expect(fixedRedirect('/product/tommy-hilfiger-watch-for-men-1791479', '', '')).toEqual({ status: 308, location: to })
    expect(fixedRedirect('/ar/product/tommy-hilfiger-watch-for-men-1791479', '', '')).toEqual({ status: 308, location: `/ar${to}` })
  })
})
