'use client'
import Link from '@/src/Components/LocaleLink'
import { PLACEHOLDER_IMG } from '@/src/utils/imageUrl'
import { pictureSources, optimized, optimizedSet, SIZES, CARD_MAX } from '@/src/utils/picture'
import { txt, money } from '@/src/lib/cardData'
import { useLivePrices } from '@/src/Hooks/queries/usePromo'
import { countText, fromText, groupPrice } from '@/src/lib/productGroup'
import GroupPhotos from '@/src/Components/Group/GroupPhotos'
import GiftOfferBadge from '../Gifts/GiftOfferBadge'
import { productPath } from '../../utils/productUrl'
import './BfProductCard.css'

// A PRODUCT GROUP'S CARD in a list (2 Jan 2027), in the product card's own frame and clearly not one: a label
// ("4 colours"), small photos, the lowest price, and "Choose" - a group cannot be added to the cart, its products can.
// `card` is core's v2 card row as fromLegacyCard hands it over.
export default function GroupCard({ card, lang = 'en', eager = false, first = false }) {
  const group = card.group
  const price = groupPrice(group, useLivePrices())
  const title = txt(card.title, lang)
  const label = countText(group, lang)
  const src = card.image?.src || PLACEHOLDER_IMG
  const isPhoto = src !== PLACEHOLDER_IMG
  const sources = pictureSources(card.image_srcset, CARD_MAX)
  const plain = isPhoto && !sources.avif && !sources.webp
  return (
    <article className={`bf-card bf-card--group${price.inStock ? '' : ' is-sold-out'}`} dir={lang === 'ar' ? 'rtl' : 'ltr'} lang={lang} data-family={card.family}>
      <Link className="bf-card__link" href={productPath(card.slug)}>
        <div className="bf-card__tile" aria-hidden="true">
          <GiftOfferBadge product={{ family: card.family, stock: { in_stock: price.inStock } }} price={price.amount} lang={lang} />
          <picture className="bf-card__picture">
            {sources.avif ? <source type="image/avif" srcSet={sources.avif} sizes={SIZES.cardDense} /> : null}
            {sources.webp ? <source type="image/webp" srcSet={sources.webp} sizes={SIZES.cardDense} /> : null}
            <img className={`bf-card__img ${isPhoto ? 'is-photo' : 'is-placeholder'}`} src={plain ? optimized(src) : src} srcSet={plain ? optimizedSet(src) : undefined} alt={isPhoto ? title : ''} loading={eager ? 'eager' : 'lazy'} fetchPriority={first ? 'high' : undefined} decoding="async" />
          </picture>
          <span className={`bf-card__badge bf-card__badge--${price.inStock ? 'group' : 'sold-out'}`}>{price.inStock ? label : lang === 'ar' ? 'نفد' : 'Sold out'}</span>
        </div>
        <div className="bf-card__body">
          {price.inStock ? null : <span className="wz-sr-only">{lang === 'ar' ? 'نفد' : 'Sold out'}, </span>}
          <div className="bf-card__brand">{txt(card.brand?.name, lang)}</div>
          <h3 className="bf-card__title">{title}</h3>
          <div className="bf-card__colours">{label}</div>
          <div className="bf-card__price">
            <span className="bf-card__now">{fromText(price, lang, (n) => money(n, lang))}</span>
          </div>
          <div className="bf-card__photos">
            <GroupPhotos group={group} lang={lang} />
          </div>
        </div>
      </Link>
      <div className="bf-card__cta">
        <Link className="bf-card__btn bf-card__btn--secondary" href={productPath(card.slug)} tabIndex={-1} aria-hidden="true">{lang === 'ar' ? 'اختر' : 'Choose'}</Link>
      </div>
    </article>
  )
}
