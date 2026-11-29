'use client'

import Link from '../LocaleLink'
import { useSeasonLayer } from '../../Hooks/useSeason'
import SeasonArt from './SeasonArt'

// THE SEASON'S SMALL PIECES IN THE SHOP'S CHROME (the Christmas release, 2026-11-29). A TWIN.
//
// The header, the menu row, the phone drawer and the mega menu mount these where the design puts them; each draws
// NOTHING with no season, so the chrome's own markup is what it always was. Every look (colours, sizes, places, which
// shop shows a star and which a gift) is the season stylesheet's; nothing here is styled inline.

/** where the gift guide is: the home page's section (GiftGuide.jsx gives it this id) */
export const GIFT_GUIDE_HREF = '/#gift-guide'

/** a wrapped gift, 24 x 24: the design's own gift icon */
export function GiftIcon({ size = 16, className = '' }) {
  return (
    <svg className={`ssn-ico ssn-ico--gift${className ? ` ${className}` : ''}`} width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true" focusable="false">
      <rect x="3" y="9" width="18" height="12" />
      <path d="M2 9h20M12 9v12M12 9C9 3 4 5 7 8M12 9c3-6 8-4 5-1" />
    </svg>
  )
}

/** the four-point star, 24 x 24 */
export function StarIcon({ size = 12, className = '' }) {
  return (
    <svg className={`ssn-ico ssn-ico--star${className ? ` ${className}` : ''}`} width={size} height={size} viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false">
      <path d="M12 1l2.600 8.400L23 12l-8.400 2.600L12 23l-2.600-8.400L1 12l8.400-2.600z" />
    </svg>
  )
}

/** a piece of the base sprite in the chrome (the logo row's ornaments, the drawer's, a menu panel's): only in season */
export function ChromeArt({ name, className = '' }) {
  return useSeasonLayer() ? <SeasonArt name={name} className={className} /> : null
}

/** the menu row's last item, "Gift guide": only while the season is on and the guide has a tile to show */
export function GiftGuideNavItem({ onNavigate }) {
  const layer = useSeasonLayer()
  if (!layer?.guide) return null
  return (
    <li className="nav-item ssn-nav-item">
      <Link href={GIFT_GUIDE_HREF} className="nav-link-item ssn-nav-link" onClick={onNavigate}>
        <StarIcon size={11} />
        <GiftIcon size={14} />
        {layer.copy.menuItem}
      </Link>
    </li>
  )
}

/** the mega menu's sidebar row and the phone drawer's card, both to the gift guide */
export function GiftGuideRow({ className = '', onNavigate, card = false }) {
  const layer = useSeasonLayer()
  if (!layer?.guide) return null
  return (
    <Link href={GIFT_GUIDE_HREF} className={`${className}${card ? ' ssn-drawer-card' : ' ssn-guide-row'}`.trim()} onClick={onNavigate}>
      <span className="ssn-guide-row__ico">
        <GiftIcon size={card ? 20 : 16} />
      </span>
      <span className="ssn-guide-row__text">
        <span className="ssn-guide-row__name">{card ? layer.copy.drawerCard : layer.copy.menuItem}</span>
        {card ? <span className="ssn-guide-row__sub">{layer.copy.drawerCardSub}</span> : null}
      </span>
    </Link>
  )
}
