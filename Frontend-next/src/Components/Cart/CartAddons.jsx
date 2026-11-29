'use client'
import { useState } from 'react'
import { cartAddons, addonText } from '../../lib/cartAddons'
import './CartAddons.css'

// THE CART'S ADD-ON ROWS AND THEIR SUMMARY LINES (the Christmas release, 2026-11-29). A TWIN.
//
// One full-width row per active add-on, under the cart's items: a real checkbox (the whole row is its label, at least
// 44px tall), the add-on's picture (or a wrapped-box icon), its name, its short line and its price. Ticked: the brand's
// border and a tinted ground. The look here is each shop's normal one, from its own tokens; while a season is on, the
// shop's season stylesheet restyles the same markup under [data-season].
//
// <AddonLines> are the order summary's lines: one per ticked add-on, directly under delivery; absent when none is
// ticked, so nothing in the summary moves for a cart without one.

function BoxIcon() {
  return (
    <svg className="wz-addon__icon" viewBox="0 0 44 44" width="44" height="44" aria-hidden="true" focusable="false">
      <rect x="7" y="18" width="30" height="20" rx="2" fill="none" stroke="currentColor" strokeWidth="2" />
      <rect x="5" y="12" width="34" height="7" rx="2" fill="none" stroke="currentColor" strokeWidth="2" />
      <path d="M22 12v26" stroke="currentColor" strokeWidth="2" />
      <path d="M22 12c-3-7-11-6-9-1 1 2 5 2 9 1zm0 0c3-7 11-6 9-1-1 2-5 2-9 1z" fill="none" stroke="currentColor" strokeWidth="2" strokeLinejoin="round" />
    </svg>
  )
}

/**
 * @param {{ addons: { offered: Array }, isRTL: boolean, money: (value: number) => string }} props
 *   `money` writes an amount as the page writes every other amount (digits and currency are the page's own).
 */
export default function CartAddons({ addons, isRTL, money }) {
  const [busy, setBusy] = useState(null)
  if (!addons?.offered?.length) return null

  const onChange = async (addon, on) => {
    setBusy(addon.id)
    await cartAddons.toggle(addon.id, on)
    setBusy(null)
  }

  return (
    <div className="wz-addons" data-testid="cart-addons">
      {rows(addons.offered, isRTL, money, busy, onChange)}
    </div>
  )
}

function rows(offered, isRTL, money, busy, onChange) {
  return offered.map((addon) => {
    const line = addonText(addon.line, isRTL)
    return (
      <label key={addon.id} className={`wz-addon${addon.chosen ? ' is-on' : ''}`}>
        <input
          type="checkbox"
          className="wz-addon__box"
          checked={addon.chosen}
          disabled={busy === addon.id}
          onChange={(event) => onChange(addon, event.target.checked)}
        />
        {addon.image ? (
          // eslint-disable-next-line @next/next/no-img-element -- add-on picture, asset-host URL
          <img className="wz-addon__img" src={addon.image} alt="" width="44" height="44" loading="lazy" decoding="async" />
        ) : (
          <BoxIcon />
        )}
        <span className="wz-addon__text">
          <span className="wz-addon__name">{addonText(addon.name, isRTL)}</span>
          {line ? <span className="wz-addon__line">{line}</span> : null}
        </span>
        <span className="wz-addon__price">
          <bdi dir="ltr">+{money(addon.price)}</bdi>
        </span>
      </label>
    )
  })
}

/**
 * The summary's lines, one per ticked add-on. `className` is the page's own summary row class.
 * @param {{ lines: Array, isRTL: boolean, money: (value: number) => string, className: string, valueClassName?: string }} props
 */
export function AddonLines({ lines, isRTL, money, className, valueClassName }) {
  if (!lines?.length) return null
  return lines.map((line) => (
    <div className={`${className} wz-addon-line`} key={`addon-${line.id}`}>
      <span>{addonText(line.name, isRTL)}</span>
      <span className={valueClassName}>
        <bdi dir="ltr">+{money(line.price)}</bdi>
      </span>
    </div>
  ))
}
