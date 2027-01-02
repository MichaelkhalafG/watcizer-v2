import { livePrice, payOf } from './campaign.js'

// PRODUCT GROUPS (2 Jan 2027). A TWIN: both shops read it.
//
// A group is a set of real products shown together: one shoe in seven sizes, one bag in four colours. Every one of them
// keeps its own page, price, photos and stock; the group adds a card and a page that open them all. Core answers the
// group as `{ id, slug, title, by, other_name, from, opens_on, members: [{ id, slug, price, stock, options }] }`, on a
// list card (`card.group`), on a product of the group and on the group's own page (there with `page: true` and
// `details`, each product's whole record).
//
// What is chosen is always ONE PRODUCT, never a pair of values: the cart, the price, the stock, the specs and the events
// are that product's own. Pure functions: tests/productGroup.test.mjs proves them without a browser.

const text = (v, lang) => (v && typeof v === 'object' ? v[lang] || v.en || v.ar || '' : v || '')
const AXES = ['color', 'size', 'other']
const AXIS_WORDS = { color: ['Colour', 'اللون'], size: ['Size', 'المقاس'] }

/** What makes two products share an option: the colour's or size's id, or the typed label. */
function keyOf(axis, member) {
  const v = member?.options?.[axis]
  if (!v) return null
  if (axis !== 'other') return v.id ?? null
  return (v.en || v.ar || '').trim().toLowerCase() || null
}

const inStock = (m) => m?.stock?.in_stock === true

/** The option's name as the page writes it. A size is a code, not a word: the English one in both languages. */
const nameOf = (axis, member, lang) => {
  const v = member?.options?.[axis]
  if (!v) return ''
  return axis === 'other' ? text(v, lang) : axis === 'size' ? text(v.name, 'en') : text(v.name, lang)
}

/** The id core and the ad catalogs know a group by. */
export const groupCode = (group) => `g${group?.id}`

export const memberOf = (group, id) => (group?.members || []).find((m) => m.id === id) || null

/** The product a group's page shows first: core's choice, as long as the shop still shows it. */
export const opensOn = (group) => (memberOf(group, group?.opens_on) || group?.members?.[0])?.id ?? null

/**
 * The options to draw: `[{ key, values: [{ key, name, hex, image, ids }] }]`. An option every product shares is left out
 * (there is nothing to choose), unless it is the only one. Sizes keep the dashboard's order, the rest the team's.
 */
export function axesOf(group, lang = 'en') {
  const members = group?.members || []
  const all = []
  for (const axis of AXES) {
    if (!(group?.by || []).includes(axis)) continue
    const values = new Map()
    for (const m of members) {
      const key = keyOf(axis, m)
      if (key === null) continue
      const seen = values.get(key)
      if (seen) seen.ids.push(m.id)
      else values.set(key, { key, name: nameOf(axis, m, lang), hex: m.options[axis]?.hex || null, sort: m.options[axis]?.sort ?? 0, ids: [m.id] })
    }
    const list = [...values.values()]
    if (!list.length) continue
    for (const v of list) {
      const own = v.ids.map((id) => memberOf(group, id))
      v.image = (own.find((m) => inStock(m) && m.image?.src) || own.find((m) => m.image?.src))?.image || null
    }
    if (axis === 'size') list.sort((a, b) => a.sort - b.sort)
    all.push({ key: axis, label: axis === 'other' ? text(group.other_name, lang) || (lang === 'ar' ? 'الاختيار' : 'Option') : AXIS_WORDS[axis][lang === 'ar' ? 1 : 0], values: list })
  }
  const real = all.filter((a) => a.values.length > 1)
  return real.length ? real : all.slice(0, 1)
}

/**
 * The product a tap on one value opens: the one that keeps the other choices (even when it is sold out: the page then
 * says so and offers "Notify me"), else the nearest one in stock, else the first.
 */
export function pick(group, currentId, axis, key) {
  const now = memberOf(group, currentId)
  const has = (group?.members || []).filter((m) => keyOf(axis, m) === key)
  const others = AXES.filter((a) => a !== axis && (group?.by || []).includes(a))
  const kept = (m) => others.filter((a) => keyOf(a, m) === keyOf(a, now)).length
  const best = [...has].sort((a, b) => kept(b) - kept(a) || (kept(a) === others.length ? 0 : Number(inStock(b)) - Number(inStock(a))))[0]
  return best?.id ?? null
}

/** Is this value the one on the page now? */
export const isChosen = (group, currentId, axis, key) => keyOf(axis, memberOf(group, currentId)) === key

/** The chosen product's options in one line: "Black · 42". */
export function chosenText(group, id, lang = 'en') {
  const m = memberOf(group, id)
  return m ? AXES.filter((a) => (group.by || []).includes(a)).map((a) => nameOf(a, m, lang)).filter(Boolean).join(' · ') : ''
}

/**
 * The lowest price a customer pays now among the products in stock (all of them when none is): `{ amount, single,
 * inStock }`. `prices` is the page's map of live campaign prices, so a card held from before a sale follows it too.
 */
export function groupPrice(group, prices = null) {
  const members = group?.members || []
  const sellable = members.filter(inStock)
  const paid = (sellable.length ? sellable : members).map((m) => payOf(livePrice(m.price, m.id, prices))).filter((n) => n > 0)
  if (!paid.length) return { amount: Number(group?.from?.amount) || 0, single: group?.from?.single !== false, inStock: group?.from?.in_stock === true }
  const low = Math.min(...paid)
  return { amount: low, single: low === Math.max(...paid), inStock: sellable.length > 0 }
}

/** "From EGP 900", or the plain price when every product costs the same. */
export const fromText = (price, lang, write) => (price.single ? write(price.amount) : lang === 'ar' ? `من ${write(price.amount)}` : `From ${write(price.amount)}`)

const COUNTED = {
  color: { en: ['colour', 'colours'], ar: ['لون', 'لونان', 'ألوان', 'لونًا'] },
  size: { en: ['size', 'sizes'], ar: ['مقاس', 'مقاسان', 'مقاسات', 'مقاسًا'] },
  other: { en: ['option', 'options'], ar: ['اختيار', 'اختياران', 'اختيارات', 'اختيارًا'] },
}
function counted(axis, n, lang) {
  const w = COUNTED[axis]
  if (lang !== 'ar') return `${n} ${w.en[n === 1 ? 0 : 1]}`
  return n === 1 ? w.ar[0] : n === 2 ? w.ar[1] : `${n} ${w.ar[n % 100 >= 3 && n % 100 <= 10 ? 2 : n % 100 > 10 ? 3 : 0]}`
}

/** What the card says instead of a colour line: "4 colours", "4 colours · 7 sizes", «4 ألوان». */
export const countText = (group, lang = 'en') => axesOf(group, lang).map((a) => counted(a.key, a.values.length, lang)).join(' · ')

/** The card's small photos: one per colour (or other option) when they differ; none for a group of sizes alone. */
export function smallPhotos(group, lang = 'en') {
  const axis = axesOf(group, lang).find((a) => a.key !== 'size')
  const seen = new Set()
  const out = (axis?.values || []).filter((v) => v.image?.src && !seen.has(v.image.src) && seen.add(v.image.src))
  return out.length > 1 ? out.map((v) => ({ key: v.key, name: v.name, image: v.image })) : []
}

/**
 * The group page's ONE gallery: every product's photos, the first shown product's first so the page opens on photo 1.
 * Each photo carries `owner` (the product it belongs to) and `at`, its place among that product's own.
 */
export function galleryOf(group) {
  const first = opensOn(group)
  const order = [first, ...(group?.members || []).map((m) => m.id).filter((id) => id !== first)]
  const out = []
  const seen = new Set()
  for (const id of order) {
    const product = group?.details?.[id]
    if (!product) continue
    const own = (Array.isArray(product.images) && product.images.length ? product.images : [product.image]).filter((i) => i?.src)
    own.forEach((image, at) => {
      if (seen.has(image.src)) return // two products may share a file
      seen.add(image.src)
      out.push({ ...image, owner: product, at, of: own.length })
    })
  }
  return out
}

/** Where a product's photos begin in that gallery (a shared photo counts where it stands). */
export function firstPhotoOf(gallery, group, id) {
  const product = group?.details?.[id]
  const srcs = [...(product?.images || []), product?.image].map((i) => i?.src).filter(Boolean)
  for (const src of srcs) {
    const at = gallery.findIndex((g) => g.src === src)
    if (at !== -1) return at
  }
  return 0
}

// ── what search engines read ────────────────────────────────────────────────────────────────────────────────

const VARIES = { color: 'https://schema.org/color', size: 'https://schema.org/size' }

/** The options schema.org has a name for, on the product itself (a free label is not one of them). */
function optionFields(group, id, lang) {
  const m = memberOf(group, id)
  const color = (group.by || []).includes('color') ? nameOf('color', m, lang) : ''
  const size = (group.by || []).includes('size') ? nameOf('size', m, lang) : ''
  return { ...(color ? { color } : {}), ...(size ? { size } : {}) }
}

const variesBy = (group) => {
  const list = (group.by || []).map((a) => VARIES[a]).filter(Boolean)
  return list.length ? { variesBy: list } : {}
}

/**
 * The group page's structured data: a ProductGroup holding each product's own (`ldOf(product)`, the same the product's
 * page prints), so the price, stock and address Google reads are that product's. A product kept from search engines is
 * left out; null when none is left.
 */
export function groupLd({ group, lang, url, name, description, images = [], ldOf }) {
  if (group.search === 'hidden') return null
  const variants = []
  for (const m of group.members || []) {
    const product = group.details?.[m.id]
    const ld = product && m.search !== 'hidden' ? ldOf(product) : null
    if (!ld) continue
    const own = { ...ld, ...optionFields(group, m.id, lang), inProductGroupWithID: groupCode(group) }
    delete own['@context']
    variants.push(own)
  }
  if (!variants.length) return null
  const brand = variants.every((v) => v.brand?.name && v.brand.name === variants[0].brand?.name) ? variants[0].brand : null
  return {
    '@context': 'https://schema.org/',
    '@type': 'ProductGroup',
    productGroupID: groupCode(group),
    name,
    ...(description ? { description } : {}),
    url,
    ...(images.length ? { image: images } : {}),
    ...(brand ? { brand } : {}),
    ...variesBy(group),
    hasVariant: variants,
  }
}

/** What a product's own structured data gains for being in a group: nothing when the group's page is not in search. */
export function inGroupLd({ group, id, lang, url }) {
  if (!group || group.search === 'hidden') return {}
  return {
    ...optionFields(group, id, lang),
    inProductGroupWithID: groupCode(group),
    isVariantOf: { '@type': 'ProductGroup', productGroupID: groupCode(group), name: text(group.title, lang), url, ...variesBy(group) },
  }
}

/** The group page's <title> text and description: the team's words, else its name with what it covers. */
export function groupMeta(group, lang, write) {
  const title = text(group.meta?.title, lang) || `${text(group.title, lang)} - ${countText(group, lang)}`
  const price = groupPrice(group)
  const own = text(group.meta?.description, lang) || text(group.description, lang)
  const built = `${text(group.title, lang)}: ${countText(group, lang)}. ${price.amount ? `${fromText(price, lang, write)}.` : ''}`.trim()
  return { title, description: (own || built).replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 160) }
}
