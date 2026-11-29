'use client'

import { useSeasonLayer, isGiftPick } from '../../Hooks/useSeason'
import { GiftIcon } from './SeasonChrome'

// THE SEASON'S THREE LINES ON A PRODUCT PAGE (the Christmas release, 2026-11-29). A TWIN.
//
// Each draws NOTHING with no season, so a product page's own markup is what it always was. Where each sits, and on
// which screen, is each shop's product page and the season stylesheet; the page's price, add-to-cart, photos and trust
// list are not touched (the spec), and nothing here makes them move.
//
//   GiftPickTag     "Gift pick" on a product CARD the team flagged (each shop's card mounts it in its photo box)
//   GiftBadge       "Christmas gift pick", only on a product the team flagged as a gift pick
//   PerfectGift     "A perfect gift this Christmas", on every product page while the season is on
//   GiftWrapNotice  "Gift wrapping available" with the add-on's REAL price, only while the shop has an active cart
//                   add-on (core's answer); `format` writes the price as the page writes its own prices

export function GiftPickTag({ productId }) {
  const layer = useSeasonLayer()
  if (!isGiftPick(layer, productId) || !layer.copy.cardTag) return null
  return <span className="ssn-pick">{layer.copy.cardTag}</span>
}

export function GiftBadge({ productId, className = '' }) {
  const layer = useSeasonLayer()
  if (!isGiftPick(layer, productId) || !layer.copy.productBadge) return null
  return (
    <span className={`ssn-badge${className ? ` ${className}` : ''}`}>
      <GiftIcon size={13} />
      {layer.copy.productBadge}
    </span>
  )
}

export function PerfectGift({ className = '' }) {
  const layer = useSeasonLayer()
  if (!layer?.copy?.productLine) return null
  return (
    <p className={`ssn-perfect${className ? ` ${className}` : ''}`}>
      <GiftIcon size={14} />
      {layer.copy.productLine}
    </p>
  )
}

export function GiftWrapNotice({ format, className = '' }) {
  const layer = useSeasonLayer()
  if (!layer?.addon || !layer.copy.noticeTitle) return null
  const [before, after] = String(layer.copy.noticeLine || '').split('{price}')
  return (
    <div className={`ssn-notice${className ? ` ${className}` : ''}`}>
      <span className="ssn-notice__ico">
        <GiftIcon size={22} />
      </span>
      <p className="ssn-notice__text">
        <strong className="ssn-notice__title">{layer.copy.noticeTitle}</strong>
        <span className="ssn-notice__line">
          {before}
          {/* the price reads left to right inside Arabic too (the spec) */}
          <span dir="ltr" className="ssn-notice__price">
            {format(layer.addon.price)}
          </span>
          {after}
        </span>
      </p>
    </div>
  )
}
