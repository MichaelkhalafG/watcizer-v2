'use client'
import { useEffect, useRef } from 'react'
import Link from '../LocaleLink'
import { axesOf, chosenText, isChosen, memberOf, pick } from '../../lib/productGroup'
import { pictureSources, optimized } from '../../utils/picture'
import { productPath } from '../../utils/productUrl'
import './group.css'

// THE OPTIONS OF A PRODUCT GROUP (2 Jan 2027), where the old colour and size choice stood. A TWIN: each shop's own
// colours come from its tokens (group.css).
//
//  • on the GROUP'S page an option is a button: the page stays and shows that product (`onPick`);
//  • on a PRODUCT'S page an option is a link to that product's own page, in place of this one (`replace`), so Back
//    still leads to the list the shopper came from.
//
// A sold-out option is marked and can still be chosen: its page says so and offers "Notify me".

const STR = {
  en: { also: 'Also available in', soldOut: 'sold out', own: 'See this product’s own page', all: 'See all the options together' },
  ar: { also: 'متوفر أيضًا بـ', soldOut: 'نفد', own: 'افتح صفحة هذا المنتج', all: 'شاهد كل الاختيارات معًا' },
}

// a product's page is a new page: the option the shopper used would lose the keyboard's place. Kept for a moment here.
let lastUsed = null
const FRESH_MS = 15000

export default function GroupOptions({ group, selected, onPick = null, lang = 'en' }) {
  const t = STR[lang === 'ar' ? 'ar' : 'en']
  const axes = axesOf(group, lang)
  const box = useRef(null)
  useEffect(() => {
    if (!lastUsed || lastUsed.group !== group.id || Date.now() - lastUsed.at > FRESH_MS) return
    const axis = lastUsed.axis
    lastUsed = null
    box.current?.querySelector(`[data-axis="${axis}"] [aria-current="true"]`)?.focus({ preventScroll: true })
  }, [group.id])

  return (
    <div className="pg-opts" ref={box}>
      {onPick ? null : <p className="pg-opts__also">{t.also}</p>}
      {axes.map((axis) => {
        const now = axis.values.find((v) => isChosen(group, selected, axis.key, v.key))
        const photos = axis.key !== 'size' && axis.values.every((v) => v.image?.src)
        return (
          <div className="pg-opt" key={axis.key} data-axis={axis.key} role="group" aria-label={axis.label}>
            <div className="pg-opt__head">
              <span className="pg-opt__label">{axis.label}</span>
              <span className="pg-opt__value">{now?.name || ''}</span>
            </div>
            <div className="pg-opt__row">
              {axis.values.map((v) => {
                const id = pick(group, selected, axis.key, v.key)
                const member = memberOf(group, id)
                const on = v === now
                const sold = member?.stock?.in_stock !== true
                const sources = photos ? pictureSources(v.image.srcset, 200) : null
                const props = {
                  className: `pg-chip${photos ? ' pg-chip--photo' : ''}${on ? ' is-on' : ''}${sold ? ' is-sold' : ''}`,
                  'aria-current': on ? 'true' : undefined,
                  title: v.name,
                }
                const inside = (
                  <>
                    {photos ? (
                      <picture>
                        {sources.avif ? <source type="image/avif" srcSet={sources.avif} sizes="56px" /> : null}
                        {sources.webp ? <source type="image/webp" srcSet={sources.webp} sizes="56px" /> : null}
                        <img src={sources.avif || sources.webp ? v.image.src : optimized(v.image.src)} alt="" width="56" height="56" loading="lazy" decoding="async" draggable={false} />
                      </picture>
                    ) : axis.key === 'color' && v.hex ? (
                      <span className="pg-chip__dot" style={{ background: v.hex }} />
                    ) : null}
                    <span className={photos ? 'pg-sr' : 'pg-chip__text'}>{v.name}</span>
                    {sold ? <span className="pg-sr">, {t.soldOut}</span> : null}
                  </>
                )
                return onPick ? (
                  <button type="button" key={v.key} {...props} onClick={() => (on ? null : onPick(id))}>
                    {inside}
                  </button>
                ) : (
                  <Link
                    key={v.key}
                    {...props}
                    href={productPath(member?.slug)}
                    replace
                    scroll={false}
                    onClick={() => {
                      lastUsed = { group: group.id, axis: axis.key, at: Date.now() }
                    }}
                  >
                    {inside}
                  </Link>
                )
              })}
            </div>
          </div>
        )
      })}
      <Link className="pg-opts__link" href={productPath(onPick ? memberOf(group, selected)?.slug : group.slug)}>
        {onPick ? t.own : t.all}
      </Link>
    </div>
  )
}

/** The chosen option under the group's title. */
export function GroupChosen({ group, selected, lang = 'en' }) {
  const words = chosenText(group, selected, lang)
  return words ? <p className="pg-chosen" aria-live="polite">{words}</p> : null
}
