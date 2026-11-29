import { beforeEach, describe, expect, it, vi } from 'vitest'

// CART ADD-ONS (the Christmas release, 2026-11-29). A TWIN. What the page reads out of core's cart answer, the sum it
// shows (the one core computes), and that a tick is core's to keep: a refused tick goes back to what core holds.

const calls = []
let answer
let refuse = false
vi.mock('../src/Context/api', () => ({
  default: {
    get: async (url, cfg) => {
      calls.push(['get', url, cfg])
      return { data: answer }
    },
    put: async (url, body, cfg) => {
      calls.push(['put', url, body, cfg])
      if (refuse) throw Object.assign(new Error('422'), { response: { status: 422, data: { error: 'addon_unavailable' } } })
      return { data: answer }
    },
  },
}))
vi.mock('../src/lib/env', () => ({ STOREFRONT_CODE: 'testshop' }))
vi.mock('../src/lib/coupon', () => ({ couponParams: () => ({}) }))

const { addonsOf, payableWithAddons, addonText, cartAddons } = await import('../src/lib/cartAddons.js')
const { cartSignature } = await import('../src/Hooks/useCartAddons.js')

const wrap = { id: 7, name: { en: 'Gift wrapping', ar: 'تغليف الهدايا' }, line: { en: 'One wrap for the whole order', ar: null }, image: null, price: 60, chosen: false }
const cart = (chosen) => ({
  data: {
    id: 1,
    items: [{ id: 5 }],
    addons: [{ ...wrap, chosen }],
    totals: { subtotal: 3000, addons: chosen ? { lines: [{ id: 7, name: wrap.name, price: 60 }], total: 60 } : { lines: [], total: 0 } },
  },
})

beforeEach(() => {
  calls.length = 0
  refuse = false
  answer = cart(false)
  cartAddons.__reset()
})

describe('what the page reads from the cart answer', () => {
  it('lists the offered add-ons, the ticked lines and their sum, from the whole body or its data', () => {
    for (const body of [cart(true), cart(true).data]) {
      const a = addonsOf(body)
      expect(a.offered).toEqual([{ id: 7, name: wrap.name, line: { en: 'One wrap for the whole order', ar: null }, image: null, price: 60, chosen: true }])
      expect(a.lines).toEqual([{ id: 7, name: wrap.name, price: 60 }])
      expect(a.total).toBe(60)
    }
  })

  it('is empty for an answer of a core that knows no add-ons, and for nothing at all', () => {
    for (const body of [{ data: { items: [], totals: { subtotal: 0 } } }, {}, null, undefined]) {
      expect(addonsOf(body)).toEqual({ offered: [], lines: [], total: 0 })
    }
  })

  it('takes an image address when there is one, and writes text in the page language with the other as a fallback', () => {
    expect(addonsOf({ addons: [{ ...wrap, image: { src: 'https://x/a.webp' } }] }).offered[0].image).toBe('https://x/a.webp')
    expect(addonText(wrap.name, true)).toBe('تغليف الهدايا')
    expect(addonText(wrap.name, false)).toBe('Gift wrapping')
    expect(addonText(wrap.line, true)).toBe('One wrap for the whole order')
    expect(addonText(null, true)).toBe('')
  })
})

describe('the sum the page shows', () => {
  it('adds the add-ons after the discount, so a discount never reaches them', () => {
    expect(payableWithAddons(3000, 0, 85, 60)).toBe(3145)
    expect(payableWithAddons(3000, 50, 85, 60)).toBe(3095)
    // a discount larger than the goods and the delivery: those go to zero, the add-on stays whole
    expect(payableWithAddons(100, 500, 85, 60)).toBe(60)
    expect(payableWithAddons(3000, 0, 0, 0)).toBe(3000)
    expect(payableWithAddons(10.1, 0, 0.2, 0.05)).toBe(10.35)
  })
})

describe('ticking', () => {
  it('asks core once for renders that arrive together, and keeps its answer', async () => {
    const [a, b] = await Promise.all([cartAddons.refresh(), cartAddons.refresh()])
    expect(a).toBe(b)
    expect(calls.filter((c) => c[0] === 'get')).toHaveLength(1)
    expect(calls[0][1]).toBe('v2/testshop/cart')
    expect(cartAddons.getSnapshot().loaded).toBe(true)
    expect(cartAddons.getSnapshot().offered[0].chosen).toBe(false)
  })

  it('puts the tick to core and takes the cart it answers with', async () => {
    await cartAddons.refresh()
    answer = cart(true)
    expect(await cartAddons.toggle(7, true)).toBe(true)
    expect(calls.at(-1).slice(0, 3)).toEqual(['put', 'v2/testshop/cart/addons/7', { on: true }])
    expect(cartAddons.getSnapshot().total).toBe(60)
    expect(cartAddons.getSnapshot().offered[0].chosen).toBe(true)
  })

  it('goes back to what core holds when core refuses the tick', async () => {
    await cartAddons.refresh()
    refuse = true
    expect(await cartAddons.toggle(7, true)).toBe(false)
    expect(cartAddons.getSnapshot().offered[0].chosen).toBe(false)
    expect(cartAddons.getSnapshot().total).toBe(0)
  })

  it('tells its listeners, and stops telling one that left', async () => {
    let n = 0
    const leave = cartAddons.subscribe(() => n++)
    await cartAddons.refresh()
    expect(n).toBe(1)
    leave()
    await cartAddons.refresh()
    expect(n).toBe(1)
  })
})

describe('when to ask again', () => {
  it('changes its word when a line is added, removed or its quantity changes, and for nothing else', () => {
    const a = cartSignature([{ id: 5, quantity: 1 }, { id: 6, quantity: 2 }])
    expect(cartSignature([{ id: 5, quantity: 1 }, { id: 6, quantity: 2 }])).toBe(a)
    expect(cartSignature([{ id: 5, quantity: 2 }, { id: 6, quantity: 2 }])).not.toBe(a)
    expect(cartSignature([{ id: 5, quantity: 1 }])).not.toBe(a)
    expect(cartSignature(null)).toBe('')
  })
})
