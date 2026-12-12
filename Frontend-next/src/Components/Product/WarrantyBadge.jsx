import { localizeHref } from '../../utils/localePath'
import { WARRANTY_BY } from '../../lib/v2Product'
import './warrantyBadge.css'

// THE WARRANTY BADGE ON A PRODUCT PAGE (D2, Michael 6 Dec 2026). A TWIN. Under the breadcrumb, above the photos.
// Drawn ONLY when core says the length is in the data (`warranty_recorded`: the product's own length or its brand's
// default) - never the shop-wide fallback, never an invented one - with that real length, and a link to /warranty.
// Season-independent (its own stylesheet, not the season's); server-rendered with the page, so nothing shifts.

/** the badge's words, or null when nothing is recorded */
export function warrantyBadgeText(product, lang = 'en') {
  const n = Number(product?.warranty_years)
  if (product?.warranty_recorded !== true || !Number.isInteger(n) || n <= 0) return null
  const ar = lang === 'ar'
  const label = ar ? (n === 1 ? 'ضمان سنة' : n === 2 ? 'ضمان سنتين' : n <= 10 ? `ضمان ${n} سنوات` : `ضمان ${n} سنة`) : `${n}-year warranty`
  const by = WARRANTY_BY[product?.warranty_provider]?.[ar ? 'ar' : 'en']
  return { label, spoken: by ? `${label}, ${by}` : label }
}

export default function WarrantyBadge({ product, lang = 'en', className = '' }) {
  const text = warrantyBadgeText(product, lang)
  if (!text) return null
  return (
    <a href={localizeHref('/warranty', lang)} className={`pd-warranty${className ? ` ${className}` : ''}`} aria-label={text.spoken} title={text.spoken}>
      <svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true" focusable="false">
        <path d="M12 2 4 5v6c0 5 3.4 9.4 8 11 4.6-1.6 8-6 8-11V5l-8-3Z" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinejoin="round" />
        <path d="m8.5 12 2.4 2.4 4.6-4.8" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" />
      </svg>
      <span>{text.label}</span>
    </a>
  )
}
