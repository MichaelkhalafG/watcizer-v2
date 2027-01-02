import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import { axesOf, chosenText, countText, firstPhotoOf, fromText, galleryOf, groupLd, groupMeta, groupPrice, inGroupLd, isChosen, opensOn, pick, smallPhotos } from '../src/lib/productGroup'
import { withGroups } from '../src/lib/groupOrder'
import { arrangeDeals, categoryChips, discountSteps, slimCampaigns } from '../src/lib/campaign'
import { v2ListingRequest, fromV2Listing } from '../src/lib/v2Listing'

// PRODUCT GROUPS (2 Jan 2027): what the shops do with core's group. A TWIN.
const colour = (id, en, ar) => ({ id, hex: '#000', name: { en, ar } })
const size = (id, name, sort) => ({ id, sort, name: { en: name, ar: `م ${name}` } })
const BLACK = colour(1, 'Black', 'أسود')
const BROWN = colour(2, 'Brown', 'بني')
const member = (id, options, price, stock = true, extra = {}) => ({
  id, slug: `shoe-${id}`, image: { src: `/p${options.color?.id ?? id}.webp`, srcset: [] }, options: { color: null, size: null, other: null, ...options },
  price: { amount: price, sale_amount: null, has_sale: false }, stock: { express: stock ? 2 : 0, market: 0, in_stock: stock }, search: null, canonical: null, ...extra,
})
const shoe = () => ({
  id: 5, slug: 'classic-shoe', title: { en: 'Classic shoe', ar: 'حذاء كلاسيك' }, description: {}, meta: { title: {}, description: {} }, by: ['color', 'size'], other_name: null, opens_on: 12, search: null,
  members: [
    member(11, { color: BLACK, size: size(90, '43', 3) }, 1000),
    member(12, { color: BLACK, size: size(91, '42', 2) }, 900),
    member(13, { color: BROWN, size: size(91, '42', 2) }, 1200, false),
    member(14, { color: BROWN, size: size(90, '43', 3) }, 1100),
  ],
})

describe('the options of a group', () => {
  it('are the values its products have, sizes in their own order, each once', () => {
    const [c, s] = axesOf(shoe(), 'en')
    expect(c.values.map((v) => [v.name, v.ids])).toEqual([['Black', [11, 12]], ['Brown', [13, 14]]])
    expect(s.values.map((v) => v.name)).toEqual(['42', '43'])
    expect(axesOf(shoe(), 'ar')[0]).toMatchObject({ label: 'اللون', values: [{ name: 'أسود' }, { name: 'بني' }] })
  })
  it('leave out what every product shares, unless nothing else is left', () => {
    const g = shoe()
    g.members = g.members.slice(0, 2) // both black
    expect(axesOf(g).map((a) => a.key)).toEqual(['size'])
    g.by = ['color']
    expect(axesOf(g).map((a) => a.key)).toEqual(['color'])
  })
  it('keep the other choice, even when that product is sold out', () => {
    expect(pick(shoe(), 12, 'color', 2)).toBe(13) // black 42 -> brown 42, sold out: its page says so
    expect(pick(shoe(), 11, 'color', 2)).toBe(14)
  })
  it('move to the nearest product in stock when the exact one does not exist', () => {
    const g = shoe()
    g.members = g.members.filter((m) => m.id !== 13)
    expect(pick(g, 12, 'color', 2)).toBe(14)
  })
  it('work with the team’s own labels, whatever their capitals', () => {
    const g = { ...shoe(), by: ['other'], other_name: { en: 'Strap', ar: 'السوار' }, members: [member(1, { other: { en: 'Leather', ar: 'جلد' } }, 5), member(2, { other: { en: 'Steel', ar: 'ستيل' } }, 5)] }
    expect(axesOf(g, 'ar')[0]).toMatchObject({ label: 'السوار', values: [{ name: 'جلد' }, { name: 'ستيل' }] })
    expect(pick(g, 1, 'other', 'steel')).toBe(2)
    expect(isChosen(g, 1, 'other', 'leather')).toBe(true)
  })
  it('say what is chosen', () => {
    expect(chosenText(shoe(), 12, 'en')).toBe('Black · 42')
    expect(chosenText(shoe(), 12, 'ar')).toBe('أسود · 42')
    expect(chosenText(shoe(), 999)).toBe('')
  })
  it('open on core’s product, else on the first the shop still shows', () => {
    expect(opensOn(shoe())).toBe(12)
    expect(opensOn({ ...shoe(), opens_on: 99 })).toBe(11)
  })
})

describe('another option on a product’s page', () => {
  it('leaves the page where it is, with the keyboard on the option', () => {
    const src = readFileSync(new URL('../src/Components/ScrollToTop/ScrollToTop.jsx', import.meta.url), 'utf8')
    const stay = src.indexOf("if (document.activeElement?.closest?.('.pg-opts')) return")
    expect(stay).toBeGreaterThan(0)
    expect(stay).toBeLessThan(src.indexOf('window.scrollTo(0, 0)'))
  })
})

describe('the card', () => {
  it('counts what there is to choose, in both languages', () => {
    expect(countText(shoe(), 'en')).toBe('2 colours · 2 sizes')
    expect(countText(shoe(), 'ar')).toBe('لونان · مقاسان')
    const many = { ...shoe(), by: ['color'], members: Array.from({ length: 11 }, (_, i) => member(i + 1, { color: colour(i + 1, `C${i}`, `ل${i}`) }, 10)) }
    expect(countText(many, 'ar')).toBe('11 لونًا')
    expect(countText({ ...many, members: many.members.slice(0, 4) }, 'ar')).toBe('4 ألوان')
  })
  it('shows the lowest price a customer pays now, among the products in stock', () => {
    expect(groupPrice(shoe())).toEqual({ amount: 900, single: false, inStock: true })
    // a campaign price follows its campaign
    expect(groupPrice(shoe(), { 14: { sale_amount: 700, discount_pct: 36 } })).toMatchObject({ amount: 700 })
    // a cheaper product that is sold out does not set the price
    const g = shoe()
    g.members[1].stock.in_stock = false
    expect(groupPrice(g)).toMatchObject({ amount: 1000, inStock: true })
    g.members.forEach((m) => { m.stock.in_stock = false })
    expect(groupPrice(g)).toMatchObject({ amount: 900, inStock: false })
  })
  it('says "From" only when the prices differ', () => {
    const write = (n) => `EGP ${n}`
    expect(fromText({ amount: 900, single: false }, 'en', write)).toBe('From EGP 900')
    expect(fromText({ amount: 900, single: false }, 'ar', write)).toBe('من EGP 900')
    expect(fromText({ amount: 900, single: true }, 'en', write)).toBe('EGP 900')
  })
  it('has one small photo per colour, and none for sizes alone', () => {
    expect(smallPhotos(shoe()).map((p) => p.image.src)).toEqual(['/p1.webp', '/p2.webp'])
    expect(smallPhotos({ ...shoe(), by: ['size'] })).toEqual([])
  })
})

describe('the group page’s gallery', () => {
  const g = { ...shoe(), details: { 11: { id: 11, images: [{ id: 1, src: 'a' }, { id: 2, src: 'shared' }] }, 12: { id: 12, images: [{ id: 3, src: 'b' }, { id: 4, src: 'shared' }] }, 13: { id: 13, images: [], image: { src: 'c' } } } }
  it('opens on the first product’s photos, holds every photo once, and finds each product’s', () => {
    const all = galleryOf(g)
    expect(all.map((i) => i.src)).toEqual(['b', 'shared', 'a', 'c'])
    expect(all[2]).toMatchObject({ owner: { id: 11 }, at: 0, of: 2 })
    expect(firstPhotoOf(all, g, 12)).toBe(0)
    expect(firstPhotoOf(all, g, 11)).toBe(2)
    expect(firstPhotoOf(all, g, 13)).toBe(3)
    expect(firstPhotoOf(all, g, 14)).toBe(0) // no record: the first
  })
})

describe('the lists', () => {
  const card = (id, pct, group) => ({ id, price: { amount: 100, sale_amount: 100 - pct, has_sale: pct > 0, discount_pct: pct }, stock: { express: 1, market: 0 }, primary_category: { path: 'watches/x' }, ...(group ? { group } : {}) })
  it('ask core for the group cards and count them beside the products', () => {
    expect(v2ListingRequest({})).toContain('groups=1')
    expect(fromV2Listing({ data: [], meta: { total: 38, groups: 2 } })).toMatchObject({ total: 38, groups: 2 })
    expect(fromV2Listing({ data: [], meta: { total: 38 } }).groups).toBe(0)
  })
  it('keep a group before the first of its products, however the shopper sorts and filters', () => {
    const list = [card('g5', 0, shoe()), card(11, 10), card(3, 50), card(14, 60)]
    expect(arrangeDeals(list).map((c) => c.id)).toEqual(['g5', 14, 3, 11])
    expect(arrangeDeals(list, { minDiscount: 50 }).map((c) => c.id)).toEqual(['g5', 14, 3])
    expect(withGroups([card(3, 50)], [card('g5', 0, shoe())]).map((c) => c.id)).toEqual([3]) // none of its products here
  })
  it('never count a group as one more product in the filters', () => {
    const list = [card('g5', 0, shoe()), card(11, 30), card(3, 50)]
    expect(categoryChips(list).map((c) => c.count)).toEqual([2])
    expect(discountSteps(list)).toEqual(discountSteps(list.slice(1)))
  })
  it('carry a group in the campaign page’s first cards, slimmed', () => {
    const body = { hot_deals: { cards: [card(3, 50)], page_ids: ['g5', 3, 'x'], page_cards: [card('g5', 0, shoe())] } }
    const { hot_deals: hot } = slimCampaigns(body)
    expect(hot.page_ids).toEqual(['g5', 3])
    expect(hot.page_cards[0].group.members).toHaveLength(4)
    expect(countText(hot.page_cards[0].group)).toBe('2 colours · 2 sizes')
    expect(hot.cards[0]).not.toHaveProperty('group')
  })
})

describe('what search engines read', () => {
  const ldOf = (p) => ({ '@context': 'https://schema.org/', '@type': 'Product', name: `P${p.id}`, brand: { '@type': 'Brand', name: 'Acme' }, offers: { price: p.price } })
  const g = () => ({ ...shoe(), details: Object.fromEntries([11, 12, 13, 14].map((id) => [id, { id, price: id }])) })
  const call = (group) => groupLd({ group, lang: 'en', url: 'https://x/product/classic-shoe', name: 'Classic shoe', description: '', ldOf })
  it('is a ProductGroup holding each product’s own record', () => {
    const ld = call(g())
    expect(ld).toMatchObject({ '@type': 'ProductGroup', productGroupID: 'g5', url: 'https://x/product/classic-shoe', variesBy: ['https://schema.org/color', 'https://schema.org/size'], brand: { name: 'Acme' } })
    expect(ld.hasVariant).toHaveLength(4)
    expect(ld.hasVariant[0]).toMatchObject({ name: 'P11', color: 'Black', size: '43', offers: { price: 11 }, inProductGroupWithID: 'g5' })
    expect(ld.hasVariant[0]).not.toHaveProperty('@context')
  })
  it('leaves out a product kept from search, and the whole record of a group kept from it', () => {
    const one = g()
    one.members[0].search = 'hidden'
    expect(call(one).hasVariant.map((v) => v.name)).toEqual(['P12', 'P13', 'P14'])
    expect(call({ ...g(), search: 'hidden' })).toBeNull()
  })
  it('ties a product’s own page to its group', () => {
    expect(inGroupLd({ group: g(), id: 13, lang: 'ar', url: 'u' })).toMatchObject({ color: 'بني', size: '42', isVariantOf: { '@type': 'ProductGroup', productGroupID: 'g5', name: 'حذاء كلاسيك', url: 'u' } })
    expect(inGroupLd({ group: null, id: 13, lang: 'ar', url: 'u' })).toEqual({})
  })
  it('titles the page with the team’s words, else with what it covers', () => {
    const write = (n) => `EGP ${n}`
    expect(groupMeta(shoe(), 'en', write)).toEqual({ title: 'Classic shoe - 2 colours · 2 sizes', description: 'Classic shoe: 2 colours · 2 sizes. From EGP 900.' })
    expect(groupMeta({ ...shoe(), meta: { title: { en: 'Shoes!' }, description: { en: '<b>All</b>  of them' } } }, 'en', write)).toEqual({ title: 'Shoes!', description: 'All of them' })
  })
})
