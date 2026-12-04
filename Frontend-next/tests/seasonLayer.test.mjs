import { createHash } from 'node:crypto'
import { readFileSync } from 'node:fs'
import { beforeEach, describe, expect, it, vi } from 'vitest'

// THE SEASON'S LAYER (the Christmas release, 2026-11-29). A TWIN: the same checks hold each shop's own art, words and
// stylesheet to the spec's rules.
//   - a page's seasonal SVG stays under the spec's 15 KB, and every piece it draws is in the page;
//   - the stylesheet touches nothing with the season off (every rule under [data-season]), moves nothing unless the
//     shopper allows motion, and its address carries the version of its content;
//   - the layer asks core only while a season is on, and never serves an answer older than the stamp.

vi.mock('../src/lib/serverFetch', () => ({ default: { get: async () => ({ data: { data: {} } }) } }))

const { SEASON_GLOBAL } = await import('../src/lib/season.js')
const { getServerSeasonLayer, layerState } = await import('../src/lib/serverSeasonLayer.js')
const { seasonCopy, seasonEndDay } = await import('../src/season/copy.js')
const { SEASON_CSS_VERSION, seasonStylesheet } = await import('../src/season/stylesheet.js')
const { SEASON_SET_FILES, SEASON_MOVERS } = await import('../src/season/files.js')
const { DEFS, SYMBOLS, SETS, FILES, ACTIVE } = await import('../src/season/xmas/sprite.generated.js')
const { spriteMarkup } = await import('../src/Components/Season/SeasonSprite.jsx')

const BUDGET = 15_000
const css = readFileSync(new URL('../public/season/season-xmas.css', import.meta.url), 'utf8')

describe("the season's art", () => {
  it('keeps every page under 15 KB of SVG: the base set plus the page own set, with the tags that draw them', () => {
    const wrap = (markup) => `<svg class="ssn-sprite" aria-hidden="true" focusable="false" width="0" height="0" style="position:absolute"><defs>${markup}</defs></svg>`
    // the tags that draw a piece, as SeasonArt.jsx writes them: a piece with moving parts is its still drawing and one
    // small <svg> per part (a part's own name, name--K, is drawn inside its piece's tags, not on its own)
    const host = (name) => {
      if (/--\d+$/.test(name)) return ''
      const parts = SEASON_MOVERS.xmas[name] || ''
      if (!parts) return `<svg class="ssn-art ssn-art--${name}" aria-hidden="true" focusable="false"><use href="#ssn-${name}"></use></svg>`
      const movers = [...parts].map((kind, k) => `<svg class="ssn-mv ssn-mv--${kind}"><use href="#ssn-${name}--${k}"></use></svg>`)
      return `<span class="ssn-art ssn-mov ssn-art--${name}" aria-hidden="true"><svg class="ssn-st"><use href="#ssn-${name}"></use></svg><span class="ssn-fr">${movers.join('')}</span></span>`
    }
    const base = wrap(spriteMarkup('xmas', 'base')) + SETS.base.map(host).join('')
    expect(Buffer.byteLength(base)).toBeLessThan(BUDGET)
    for (const set of Object.keys(SETS).filter((s) => s !== 'base')) {
      const page = base + wrap(spriteMarkup('xmas', set)) + SETS[set].map(host).join('')
      expect(Buffer.byteLength(page), `the ${set} page`).toBeLessThan(BUDGET)
    }
  })

  it('draws only from what the page carries: every reference of a set resolves in that set or in the base', () => {
    const ids = (markup) => new Set([...markup.matchAll(/ id="([^"]+)"/g)].map((m) => m[1]))
    const refs = (markup) => [...markup.matchAll(/(?:href="#|url\(#)([^")]+)/g)].map((m) => m[1])
    const base = spriteMarkup('xmas', 'base')
    for (const set of Object.keys(SETS)) {
      const own = spriteMarkup('xmas', set)
      const have = new Set([...ids(base), ...ids(own)])
      for (const ref of refs(own)) expect(have.has(ref), `${set}: #${ref}`).toBe(true)
      // the colours that change in Hot Deals mode name patterns of the base set
      for (const name of SETS[set]) for (const value of Object.values(ACTIVE[name] || {})) for (const ref of refs(value)) expect(have.has(ref), `${name} ACTIVE: #${ref}`).toBe(true)
    }
    expect(Object.keys(DEFS).sort()).toEqual([...new Set([...Object.keys(SETS), ...Object.keys(FILES)])].sort())
    for (const names of Object.values(SETS)) for (const name of names) expect(SYMBOLS[name]?.viewBox, name).toMatch(/--\d+$/.test(name) ? /^-?[\d.]+ -?[\d.]+ [\d.]+ [\d.]+$/ : /^0 0 \d+ \d+$/)
  })

  it('draws each moving part as its own layer: its symbol right after its piece, its box in the stylesheet', () => {
    const lists = [...Object.values(SETS), ...Object.values(FILES).flatMap((screens) => Object.values(screens))]
    for (const [name, parts] of Object.entries(SEASON_MOVERS.xmas)) {
      expect(parts, name).toMatch(/^i?[ogth]*s*$/) // o ornament, g its glint, t tag, h hanging star, s star, i entrance
      expect(css, `${name}: the size of its drawing`).toContain(`.ssn-art--${name} {`)
      for (let k = 0; k < parts.length; k++) {
        expect(SYMBOLS[`${name}--${k}`]?.body, `${name}--${k}`).toBeTruthy()
        expect(css, `${name}--${k}: its box`).toContain(`.ssn-art--${name} .ssn-mv:nth-child(${k + 1}) {`)
      }
      // wherever the piece goes, its parts go with it, right after it
      for (const list of lists) if (list.includes(name)) expect(list.slice(list.indexOf(name) + 1, list.indexOf(name) + 1 + parts.length)).toEqual([...parts].map((_, k) => `${name}--${k}`))
    }
    // a part that would move inside the still drawing is gone from it: no symbol carries the old in-drawing classes
    for (const { body } of Object.values(SYMBOLS)) expect(body).not.toMatch(/class="ssn-(o|s|in)"/)
  })

  it('names no piece like a symbol the art shares (the wreath once drew the small ring ornament)', () => {
    const shared = new Set([...Object.values(DEFS).join('').matchAll(/<symbol id="ssn-([^"]+)"/g)].map((m) => m[1]))
    for (const name of Object.keys(SYMBOLS)) expect(shared.has(name), name).toBe(false)
  })

  it('holds no script, no image and nothing a pointer could reach', () => {
    const all = Object.keys(SETS).map((s) => spriteMarkup('xmas', s)).join('')
    expect(all).not.toMatch(/<script|<image|<foreignObject|<a[\s>]|\son[a-z]+=|javascript:|https?:/i)
  })

  it('serves each set outside a page as one file per screen: its pieces only, under its content version', () => {
    const ids = (markup) => new Set([...markup.matchAll(/ id="([^"]+)"/g)].map((m) => m[1]))
    const refs = (markup) => [...markup.matchAll(/(?:href="#|url\(#)([^")]+)/g)].map((m) => m[1])
    const base = spriteMarkup('xmas', 'base')
    const pageNames = new Set(Object.values(SETS).flat())
    for (const [set, screens] of Object.entries(FILES)) {
      expect(Object.keys(screens).sort(), set).toEqual(['phone', 'wide'])
      for (const [screen, names] of Object.entries(screens)) {
        const entry = SEASON_SET_FILES.xmas[set][screen]
        expect(entry.names, `${set} ${screen}`).toEqual(names)
        const file = readFileSync(new URL(`../public${entry.url.split('?')[0]}`, import.meta.url), 'utf8')
        const symbols = names.map((n) => `<symbol id="ssn-${n}" viewBox="${SYMBOLS[n].viewBox}">${SYMBOLS[n].body}</symbol>`).join('')
        expect(file).toBe(`<svg xmlns="http://www.w3.org/2000/svg"><defs>${DEFS[set] || ''}${symbols}</defs></svg>`)
        expect(entry.url).toBe(`/season/xmas-${set}-${screen === 'wide' ? 'd' : 'm'}.svg?v=${createHash('sha256').update(file).digest('hex').slice(0, 10)}`)
        // a file draws from the base set (on every page) and itself
        const have = new Set([...ids(base), ...ids(file)])
        for (const ref of refs(file)) expect(have.has(ref), `${set} ${screen}: #${ref}`).toBe(true)
        expect(file).not.toMatch(/<script|<image|<foreignObject|<a[\s>]|\son[a-z]+=|javascript:/i)
        // a piece below a page's first screen is in the file, not also in the page's HTML (a page set that is also a
        // file set, the Hot Deals hero, is the Hot Deals page's own and the home's file)
        if (!SETS[set]) for (const n of names) expect(pageNames.has(n), `${n} is in a page set too`).toBe(false)
      }
    }
  })
})

describe("the season's stylesheet", () => {
  // the rules, with comments and @keyframes bodies out of the way
  const plain = css.replace(/\/\*[\s\S]*?\*\//g, '')
  const noFrames = plain.replace(/@keyframes\s+[\w-]+\s*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}/g, '')

  it('is linked under the version of its content', () => {
    const version = createHash('sha256').update(readFileSync(new URL('../public/season/season-xmas.css', import.meta.url))).digest('hex').slice(0, 10)
    expect(SEASON_CSS_VERSION.xmas, `set SEASON_CSS_VERSION.xmas to '${version}' in src/season/stylesheet.js`).toBe(version)
    expect(seasonStylesheet('xmas')).toBe(`/season/season-xmas.css?v=${version}`)
    expect(seasonStylesheet(null)).toBe(null)
    expect(seasonStylesheet('easter')).toBe(null)
  })

  it('scopes every rule under [data-season="xmas"], so the shop is untouched with the season off', () => {
    const selectors = [...noFrames.matchAll(/(^|[{}])\s*([^{}@]+?)\s*\{/g)].map((m) => m[2].trim()).filter(Boolean)
    expect(selectors.length).toBeGreaterThan(20)
    // the parts of the sprite's symbols (ssn-o, ssn-s, ssn-in, ssn-sh) are styled by their class alone: a <use>'s copy is
    // matched by no selector through an ancestor, and those classes exist only in the season's sprite
    const part = /^\.ssn-(o|s|in|sh)$/
    for (const list of selectors) for (const one of list.split(/,(?![^()]*\))/)) if (!part.test(one.trim())) expect(one.trim(), one.trim()).toContain('[data-season="xmas"]')
  })

  it('moves nothing unless the shopper allows motion: every animation and transition sits in the no-preference block', () => {
    // cut out each @media (prefers-reduced-motion: no-preference) block, braces balanced
    let rest = ''
    let i = 0
    const open = /@media\s*\(prefers-reduced-motion:\s*no-preference\)\s*\{/g
    let m
    while ((m = open.exec(noFrames))) {
      rest += noFrames.slice(i, m.index)
      let depth = 1
      let j = open.lastIndex
      while (depth > 0 && j < noFrames.length) {
        if (noFrames[j] === '{') depth++
        else if (noFrames[j] === '}') depth--
        j++
      }
      i = j
      open.lastIndex = j
    }
    rest += noFrames.slice(i)
    expect(rest).not.toMatch(/(^|[;{\s])(animation|transition)(-[a-z-]+)?\s*:(?!\s*none)/)
  })

  it('starts the looping parts only once the page is idle: every infinite animation waits for data-ssn-live', () => {
    const rules = [...noFrames.matchAll(/([^{}]+)\{([^{}]*)\}/g)].filter((m) => /animation:[^;]*infinite/.test(m[2]))
    expect(rules.length).toBeGreaterThan(0)
    for (const [, selector] of rules) for (const one of selector.split(',')) expect(one.trim(), one.trim()).toContain('[data-ssn-live]')
  })

  it('animates transform and opacity only, and loads nothing from another host', () => {
    const frames = [...plain.matchAll(/@keyframes\s+[\w-]+\s*\{((?:[^{}]*\{[^{}]*\})*)[^{}]*\}/g)].map((m) => m[1])
    expect(frames.length).toBeGreaterThan(0)
    for (const body of frames) for (const [, prop] of body.matchAll(/([a-z-]+)\s*:/g)) expect(['transform', 'opacity', 'rotate']).toContain(prop) // rotate: the individual transform property, composited like transform
    expect(plain).not.toMatch(/url\(\s*['"]?(https?:)?\/\//)
    expect(plain).not.toMatch(/@import|@font-face/)
  })
})

describe("the season's words", () => {
  it('has the same lines in both languages, and none empty', () => {
    const en = seasonCopy('xmas', 'en')
    const ar = seasonCopy('xmas', 'ar')
    expect(Object.keys(ar).sort()).toEqual(Object.keys(en).sort())
    for (const words of [en, ar]) for (const [key, value] of Object.entries(words)) if (key !== 'ticker' && key !== 'bannerStamp') expect(JSON.stringify(value), key).not.toMatch(/""|\[\]|\{\}/)
    expect(seasonCopy('easter', 'en')).toEqual({})
  })

  it("names the season's last day from core's Cairo date, in the page's language", () => {
    expect(seasonEndDay('2027-01-08T00:00', 'en')).toBe('8 January')
    expect(seasonEndDay('2027-01-08T00:00', 'ar')).toBe('8 يناير')
    expect(seasonEndDay(null, 'en')).toBe('')
    expect(seasonEndDay('soon', 'en')).toBe('')
  })
})

describe('what the layer reads from core', () => {
  let asked
  let answer
  let clock
  beforeEach(() => {
    delete globalThis[SEASON_GLOBAL]
    asked = 0
    clock = 9_000_000
    answer = { season: 'xmas', ends_at: '2027-01-08T00:00', addon: { id: 3, name: { en: 'Gift wrapping', ar: 'تغليف' }, price: 75 }, gift_guide: [{ id: 1, title: { en: 'For him', ar: 'له' }, image: null, link: '/listing?gender=Men' }, { id: 2, title: { en: 'x', ar: 'x' }, link: '' }], gift_picks: { ids: [12, '15'], cards: [{ id: 12 }] } }
    layerState.held = null
    layerState.inflight = null
    layerState.now = () => clock
    layerState.ask = async () => {
      asked++
      if (answer instanceof Error) throw answer
      return answer
    }
  })

  it('asks nothing and answers null with no season', async () => {
    expect(await getServerSeasonLayer(null, 'en')).toBe(null)
    expect(asked).toBe(0)
  })

  it('hands the page the words, the add-on, the pick ids and the tiles that have a link', async () => {
    const got = await getServerSeasonLayer('xmas', 'en')
    expect(got.layer.addon).toEqual({ id: 3, name: { en: 'Gift wrapping', ar: 'تغليف' }, price: 75 })
    expect(got.layer.pickIds).toEqual([12, 15])
    expect(got.layer.guide).toBe(true)
    expect(got.layer.copy.eyebrow).toBe(seasonCopy('xmas', 'en').eyebrow)
    expect(got.tiles.map((t) => t.id)).toEqual([1])
    expect(got.pickCards).toEqual([{ id: 12 }])
  })

  it('serves one answer for as long as the stamp stands, and a fresh one after any write', async () => {
    globalThis[SEASON_GLOBAL] = { season: 'xmas', at: clock, stamp: 'a' }
    await getServerSeasonLayer('xmas', 'en')
    clock += 3_600_000
    await getServerSeasonLayer('xmas', 'ar')
    expect(asked).toBe(1)
    globalThis[SEASON_GLOBAL] = { season: 'xmas', at: clock, stamp: 'b' }
    answer = { ...answer, gift_picks: { ids: [], cards: [] } }
    expect((await getServerSeasonLayer('xmas', 'en')).layer.pickIds).toEqual([])
    expect(asked).toBe(2)
  })

  it('with no stamp on record, holds an answer for ten seconds', async () => {
    await getServerSeasonLayer('xmas', 'en')
    clock += 9_000
    await getServerSeasonLayer('xmas', 'en')
    expect(asked).toBe(1)
    clock += 2_000
    await getServerSeasonLayer('xmas', 'en')
    expect(asked).toBe(2)
  })

  it('keeps the last answer when core fails, and draws words alone when it never answered', async () => {
    answer = new Error('down')
    const bare = await getServerSeasonLayer('xmas', 'en')
    expect(bare.layer).toMatchObject({ addon: null, pickIds: [], guide: false })
    expect(bare.layer.copy.eyebrow).toBeTruthy()
    answer = { season: 'xmas', gift_picks: { ids: [7], cards: [] } }
    clock += 11_000
    expect((await getServerSeasonLayer('xmas', 'en')).layer.pickIds).toEqual([7])
    answer = new Error('down')
    clock += 11_000
    expect((await getServerSeasonLayer('xmas', 'en')).layer.pickIds).toEqual([7])
  })

  it("does not draw another season's data", async () => {
    answer = { ...answer, season: 'none' }
    const got = await getServerSeasonLayer('xmas', 'en')
    expect(got.layer).toMatchObject({ addon: null, pickIds: [], guide: false })
    expect(got.tiles).toEqual([])
  })
})
