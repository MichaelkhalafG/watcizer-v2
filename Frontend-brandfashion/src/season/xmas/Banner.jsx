import Link from '@/src/Components/LocaleLink'
import SeasonArt from '@/src/Components/Season/SeasonArt'
import { GIFT_GUIDE_HREF } from '@/src/Components/Season/SeasonChrome'
import { pictureSources, optimized, optimizedSet, CARD_MAX } from '@/src/utils/picture'
import BannerStamp from './BannerStamp'
import { productPath } from '../../utils/productUrl'

// BRAND FASHION'S CHRISTMAS CAMPAIGN BANNER (the Christmas release, 2026-11-29). This shop's own. A SERVER component.
//
// It takes the home's hero slot while the season is on (the spec: the same slot and size, 1384 x 483 at 1440; on a
// phone the 358 x 190 card). Built in CSS and SVG: the cream paper, the fir fringe and the hanging stars are one <use>
// of the home's sprite; the words, the button, the chips and the product tags are HTML.
//
//   the product tags   the first four of the team's GIFT PICKS that are on sale now (core sends their cards); their
//                      photos are the catalogue's own. ALWAYS FOUR THINGS HANG (2026-12-05): a slot without a pick
//                      (fewer than four picks, a pick without a photo, none at all) gets a drawn present in CSS -
//                      not a link, hidden from screen readers - so the banner's right half is never empty.
//   the chips          the gift guide's tiles (the team's titles and links)
//   the stamp          "up to N% off": the live Hot Deals campaign's real biggest discount; no campaign, no stamp
//
// ITS HEIGHT IS RESERVED FROM THE FIRST PAINT: the box's size is the season stylesheet's (an aspect ratio on wide
// screens, a fixed height on phones), every photo has its width and height, and nothing in it arrives later.

const SIZES = '(max-width: 768px) 96px, 170px'
const SLOTS = 4

/** an empty slot: the same string and bow as a tag, a drawn present where the photo would be (the season stylesheet) */
function Gift({ index }) {
  return (
    <span className={`ssn-bn__tag ssn-bn__tag--${index + 1} ssn-bn__tag--drawn`} aria-hidden="true">
      <span className="ssn-bn__string" />
      <span className="ssn-bn__bow" />
      <span className="ssn-bn__gift" />
    </span>
  )
}

function Tag({ card, lang, index }) {
  const sources = pictureSources(card.image?.srcset, CARD_MAX)
  const plain = !sources.avif && !sources.webp
  const title = card.title?.[lang] || card.title?.en || ''
  return (
    <Link className={`ssn-bn__tag ssn-bn__tag--${index + 1}`} href={productPath(card.slug)} prefetch={false} aria-label={title}>
      <span className="ssn-bn__string" aria-hidden="true" />
      <span className="ssn-bn__bow" aria-hidden="true" />
      <picture>
        {sources.avif ? <source type="image/avif" srcSet={sources.avif} sizes={SIZES} /> : null}
        {sources.webp ? <source type="image/webp" srcSet={sources.webp} sizes={SIZES} /> : null}
        {/* the catalogue's photo on its white ground; the first is in the first screen, the rest are lazy (the spec) */}
        <img
          src={plain ? optimized(card.image?.src) : card.image?.src}
          srcSet={plain ? optimizedSet(card.image?.src) : undefined}
          sizes={plain ? SIZES : undefined}
          alt=""
          width={340}
          height={360}
          loading={index === 0 ? 'eager' : 'lazy'}
          decoding="async"
        />
      </picture>
    </Link>
  )
}

export default function Banner({ copy, tiles = [], cards = [], lang = 'en' }) {
  const rtl = lang === 'ar'
  const [head1, head2] = copy.bannerHead || []
  const tags = cards.filter((c) => c?.slug && c.image?.src).slice(0, SLOTS)
  return (
    <section className={`ssn-bn ssn-bn--tags-${tags.length}`} dir={rtl ? 'rtl' : 'ltr'} lang={lang} aria-labelledby="ssn-bn-title">
      <SeasonArt name="banner" loop scope=".ssn-bn" />
      <SeasonArt name="banner-m" loop scope=".ssn-bn" />
      <div className="ssn-bn__copy">
        <p className="ssn-bn__shop" lang="en">
          Brand Fashion · Egypt
        </p>
        <p className="ssn-bn__eyebrow">{copy.eyebrow}</p>
        <h2 className="ssn-bn__title" id="ssn-bn-title">
          <span>{head1}</span> <em>{head2}</em>
        </h2>
        <p className="ssn-bn__sub">{copy.bannerSub}</p>
        <div className="ssn-bn__actions">
          <Link className="ssn-bn__cta" href={tiles.length ? GIFT_GUIDE_HREF : '/listing'}>
            {copy.bannerButton} <span aria-hidden="true">{rtl ? '‹' : '›'}</span>
          </Link>
          <BannerStamp words={copy.bannerStamp} />
        </div>
      </div>
      <div className="ssn-bn__tags">
        {tags.map((card, i) => (
          <Tag key={card.id} card={card} lang={lang} index={i} />
        ))}
        {Array.from({ length: SLOTS - tags.length }, (_, k) => (
          <Gift key={`gift-${tags.length + k}`} index={tags.length + k} />
        ))}
      </div>
      {tiles.length ? (
        <ul className="ssn-bn__chips">
          {tiles.slice(0, 4).map((tile) => (
            <li key={tile.id}>
              <Link className="ssn-bn__chip" href={tile.link} prefetch={false}>
                {tile.title[lang] || tile.title.en}
              </Link>
            </li>
          ))}
        </ul>
      ) : null}
    </section>
  )
}
