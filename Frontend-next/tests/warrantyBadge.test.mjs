import { readFileSync } from 'node:fs'
import { createElement } from 'react'
import { renderToStaticMarkup } from 'react-dom/server'
import { describe, expect, it } from 'vitest'
import WarrantyBadge, { warrantyBadgeText } from '../src/Components/Product/WarrantyBadge.jsx'

// D2 (Michael, 6 Dec 2026): THE WARRANTY BADGE. A TWIN. Only a length that is in the data (core's warranty_recorded),
// the real length, a link to /warranty, AR and EN; nothing for a product without one.
const html = (product, lang) => renderToStaticMarkup(createElement(WarrantyBadge, { product, lang }))

describe('the warranty badge', () => {
  it('shows the recorded length, in English and Arabic, with who gives it for a screen reader', () => {
    const p = { warranty_years: 2, warranty_recorded: true, warranty_provider: 'agent' }
    expect(warrantyBadgeText(p, 'en')).toEqual({ label: '2-year warranty', spoken: "2-year warranty, the brand agent's warranty" })
    expect(warrantyBadgeText(p, 'ar')).toEqual({ label: 'ضمان سنتين', spoken: 'ضمان سنتين, ضمان وكيل الماركة' })
    expect(warrantyBadgeText({ ...p, warranty_years: 1 }, 'ar').label).toBe('ضمان سنة')
    expect(warrantyBadgeText({ ...p, warranty_years: 3, warranty_provider: null }, 'ar')).toEqual({ label: 'ضمان 3 سنوات', spoken: 'ضمان 3 سنوات' })
    const en = html(p, 'en')
    expect(en).toContain('href="/warranty"')
    expect(en).toContain('>2-year warranty<')
    expect(html(p, 'ar')).toContain('href="/ar/warranty"')
  })

  it('shows nothing without a recorded warranty: the shop fallback, zero, none, or no product', () => {
    expect(warrantyBadgeText({ warranty_years: 1, warranty_recorded: false }, 'en')).toBeNull()
    expect(warrantyBadgeText({ warranty_years: 0, warranty_recorded: true }, 'en')).toBeNull()
    expect(warrantyBadgeText({ warranty_years: null, warranty_recorded: true }, 'ar')).toBeNull()
    expect(warrantyBadgeText({ warranty_years: 2 }, 'en')).toBeNull()      // an older core that does not say: nothing
    expect(html(null, 'en')).toBe('')
    expect(html({ warranty_years: 1, warranty_recorded: false }, 'ar')).toBe('')
  })

  it('is mounted on the product page, under the breadcrumb', () => {
    const page = readFileSync(new URL('../' + (process.cwd().includes('brandfashion') ? 'src/Components/Product/BfProductPage.jsx' : 'src/Components/Product/ProductDetailClient.jsx'), import.meta.url), 'utf8')
    expect(page).toMatch(/<WarrantyBadge product=\{(v2Product|p)\}/)
  })
})
