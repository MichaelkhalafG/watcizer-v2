import { readFileSync } from 'node:fs'
import { describe, expect, it, vi } from 'vitest'
import { createElement as h } from 'react'
import { renderToStaticMarkup } from 'react-dom/server'

/*
 * BRAND FASHION'S CHRISTMAS BANNER ALWAYS HANGS FOUR THINGS (2026-12-05). The live banner's right half was empty at
 * ~1900 px because the shop had no gift pick on sale: a slot without a pick (fewer picks, a pick without a photo, none
 * at all) now gets a drawn present - not a link, hidden from screen readers. The banner's client pieces (the moving
 * art, the stamp's live campaign, the locale link) are stood in for: this test reads the banner's own markup.
 */
vi.mock('../src/Components/LocaleLink', () => ({
  default: ({ className, href, prefetch, children, ...rest }) => h('a', { className, href, ...rest }, children),
}))
vi.mock('../src/Components/Season/SeasonArt', () => ({ default: () => null }))
vi.mock('../src/Components/Season/SeasonChrome', () => ({ GIFT_GUIDE_HREF: '/gift-guide' }))
vi.mock('../src/season/xmas/BannerStamp', () => ({ default: () => null }))

const { default: Banner } = await import('../src/season/xmas/Banner.jsx')

const copy = { bannerHead: ['Gifts', 'for everyone'], eyebrow: 'Christmas', bannerSub: 'Picked by the team', bannerButton: 'Shop gifts' }
const card = (n, photo = true) => ({
  id: n,
  slug: `gift-pick-${n}`,
  title: { en: `Gift pick ${n}`, ar: `هدية ${n}` },
  image: photo ? { src: `http://127.0.0.1:8071/Uploads_Images/products/${n}.jpg` } : {},
})
const render = (cards, lang = 'en') => renderToStaticMarkup(h(Banner, { copy, tiles: [], cards, lang }))
const slots = (html) => [...html.matchAll(/<(a|span) class="ssn-bn__tag ssn-bn__tag--(\d)( ssn-bn__tag--drawn)?"/g)].map((m) => ({ tag: m[1], n: Number(m[2]), drawn: Boolean(m[3]) }))

describe('the season banner', () => {
  for (const picks of [0, 2, 4]) {
    it(`hangs four things with ${picks} gift picks: the picks first as links, drawn presents after`, () => {
      const html = render(Array.from({ length: picks }, (_, i) => card(i + 1)))
      const all = slots(html)
      expect(all.map((s) => s.n)).toEqual([1, 2, 3, 4])
      expect(all.filter((s) => !s.drawn).every((s) => s.tag === 'a')).toBe(true)
      expect(all.filter((s) => s.drawn).every((s) => s.tag === 'span')).toBe(true)
      expect(all.filter((s) => !s.drawn).length).toBe(picks)
      expect((html.match(/<img /g) || []).length).toBe(picks)
      expect((html.match(/<span class="ssn-bn__gift"><\/span>/g) || []).length).toBe(4 - picks)
    })
  }

  it('draws a present for a pick without a photo, never a broken photo or its link', () => {
    const html = render([card(1), card(2, false), card(3)])
    expect(slots(html).map((s) => (s.drawn ? 'gift' : 'pick'))).toEqual(['pick', 'pick', 'gift', 'gift'])
    expect(html).not.toContain('gift-pick-2')
  })

  it('shows four picks at most', () => {
    const html = render([1, 2, 3, 4, 5, 6].map((n) => card(n)))
    expect(slots(html).filter((s) => !s.drawn).length).toBe(4)
    expect(html).not.toContain('gift-pick-5')
  })

  it('keeps a drawn present out of reach: hidden from screen readers, no link, no photo, the same in Arabic', () => {
    for (const lang of ['en', 'ar']) {
      const html = render([], lang)
      expect((html.match(/ssn-bn__tag--drawn" aria-hidden="true"><span class="ssn-bn__string"><\/span><span class="ssn-bn__bow"><\/span><span class="ssn-bn__gift"><\/span><\/span>/g) || []).length).toBe(4)
      expect(html).not.toContain('<a class="ssn-bn__tag')
      expect(html).not.toContain('<img')
    }
  })

  it('has its drawing in the season stylesheet: every slot wrapped, and a present takes no pointer', () => {
    const css = readFileSync(new URL('../public/season/season-xmas.css', import.meta.url), 'utf8')
    for (const n of [1, 2, 3, 4]) expect(css).toContain(`[data-season="xmas"] .ssn-bn__tag--${n} .ssn-bn__gift { --ssn-wrap: `)
    expect(css).toMatch(/\[data-season="xmas"\] \.ssn-bn__tag--drawn \{\r?\n\s+pointer-events: none;/)
  })
})
