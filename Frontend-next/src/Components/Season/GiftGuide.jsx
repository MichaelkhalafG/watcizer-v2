'use client'

import Link from '../LocaleLink'

// THE GIFT GUIDE SECTION OF THE HOME (the Christmas release, 2026-11-29). A TWIN. A CLIENT component (30 Nov): as a server
// component it made the home page's script the place of LocaleLink's reference, and every page that renders a link
// from the server (the not-found boundary is in every page) then loaded the home's whole script, season or not
// (Lighthouse: the product page's LCP +280 ms with the season off). Its props are plain data.
//
// A heading and the team's tiles (the dashboard's Gift guide page: a title in both languages, a photo, a link, an
// order; core's GET /api/v2/{shop}/season sends the active ones). The home page renders it under its banner ONLY while
// a season is on and at least one tile is active; the menu's "Gift guide" item links to this section's id.
// Each shop's look (pine tiles with a gold ribbon, cream tiles with a double frame) is its season stylesheet's.
//
// The photos are below the first screen: lazy, with their box fixed by width and height so nothing moves when they
// arrive. A tile without a photo keeps the same box, empty. Links are the team's own paths on this shop.

export const GIFT_GUIDE_ID = 'gift-guide'

export default function GiftGuide({ tiles, copy, lang = 'en' }) {
  const shown = (tiles || []).filter((t) => t?.link && (t.title?.[lang] || t.title?.en))
  if (!shown.length) return null
  const rtl = lang === 'ar'
  return (
    <section id={GIFT_GUIDE_ID} className="ssn-guide" dir={rtl ? 'rtl' : 'ltr'} lang={lang} aria-labelledby="ssn-guide-title">
      <div className="ssn-guide__inner">
        <header className="ssn-guide__head">
          {copy.guideEyebrow ? <p className="ssn-guide__eyebrow">{copy.guideEyebrow}</p> : null}
          <h2 className="ssn-guide__title" id="ssn-guide-title">
            {copy.guideTitle}
          </h2>
        </header>
        <ul className={`ssn-guide__tiles ssn-guide__tiles--${Math.min(shown.length, 4)}`}>
          {shown.map((tile) => (
            <li key={tile.id}>
              <Link className="ssn-tile" href={tile.link} prefetch={false}>
                <span className="ssn-tile__bow" aria-hidden="true" />
                <span className="ssn-tile__pic">
                  {tile.image?.src ? (
                    // eslint-disable-next-line @next/next/no-img-element -- the team's tile photo, asset-host URL, shown at 120 x 128
                    <img src={tile.image.src} alt="" width={240} height={256} loading="lazy" decoding="async" />
                  ) : null}
                </span>
                <span className="ssn-tile__text">
                  <span className="ssn-tile__name">{tile.title[lang] || tile.title.en}</span>
                  <span className="ssn-tile__go">
                    {copy.shopNow} <span aria-hidden="true">{rtl ? '‹' : '›'}</span>
                  </span>
                </span>
              </Link>
            </li>
          ))}
        </ul>
      </div>
    </section>
  )
}
