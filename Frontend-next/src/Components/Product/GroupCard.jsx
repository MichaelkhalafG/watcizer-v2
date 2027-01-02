'use client'
import Link from '@/src/Components/LocaleLink'
import { useUIStore } from '../../Store/uiStore'
import { getImageUrl, PLACEHOLDER_IMG } from '../../utils/imageUrl'
import { pictureSources, hasRenditions, SIZES, CARD_MAX } from '../../utils/picture'
import { productUrl } from '../../utils/productUrl'
import { useLivePrices } from '../../Hooks/queries/usePromo'
import { countText, fromText, groupPrice } from '../../lib/productGroup'
import GroupPhotos from '../Group/GroupPhotos'
import GiftOfferBadge from '../Gifts/GiftOfferBadge'
import './ProductCard.css'

// A PRODUCT GROUP'S CARD in a list (2 Jan 2027), in the product card's own frame and clearly not one: a label
// ("4 colours"), small photos, the lowest price, and "Choose" - a group cannot be added to the cart, its products can.
export default function GroupCard({ product, showBrand = true, eager = false, first = false }) {
  const isRTL = useUIStore((s) => s.language) === 'ar'
  const lang = isRTL ? 'ar' : 'en'
  const group = product.group
  const price = groupPrice(group, useLivePrices())
  const write = (v) => `${Math.round(Number(v) || 0).toLocaleString(isRTL ? 'ar-EG' : 'en-US')} ${isRTL ? 'ج.م' : 'EGP'}`
  const name = product.title?.[lang] || product.title?.en || product.product_title || ''
  const brand = typeof product.brand === 'string' ? product.brand : product.brand?.name?.[lang] || product.brand?.name?.en || ''
  const label = countText(group, lang)
  const src = getImageUrl(product.image, 'Product') || PLACEHOLDER_IMG
  const sources = hasRenditions(product.image_srcset) ? pictureSources(product.image_srcset, CARD_MAX) : null
  return (
    <article className={`wz-pc wz-pc--group${price.inStock ? '' : ' wz-pc--out'}`} dir={isRTL ? 'rtl' : 'ltr'}>
      <Link href={productUrl(product)} aria-label={`${name}, ${label}`} className="wz-pc__link" style={{ position: 'absolute', inset: 0, zIndex: 1 }} />
      <div className="wz-pc__media">
        <GiftOfferBadge product={{ family: product.family, stock: { in_stock: price.inStock } }} price={price.amount} lang={lang} />
        <picture className="wz-pc__picture">
          {sources?.avif ? <source type="image/avif" srcSet={sources.avif} sizes={SIZES.card} /> : null}
          {sources?.webp ? <source type="image/webp" srcSet={sources.webp} sizes={SIZES.card} /> : null}
          <img src={src} alt={name} loading={eager ? 'eager' : 'lazy'} fetchPriority={first ? 'high' : undefined} decoding="async" className="wz-pc__img" />
        </picture>
        <span className="wz-pc__badge wz-pc__badge--group">{label}</span>
        {price.inStock ? null : (
          <div className="wz-pc__soldout">
            <span>{isRTL ? 'نفذ المخزون' : 'Sold Out'}</span>
          </div>
        )}
      </div>
      <div className="wz-pc__body">
        {showBrand && brand ? <p className="wz-pc__brand">{brand}</p> : null}
        <h3 className="wz-pc__title" title={name}>{name}</h3>
        <div className="wz-pc__prices">
          <div className="wz-pc__price-main">
            <span className="wz-pc__price">{fromText(price, lang, write)}</span>
          </div>
        </div>
        <div className="wz-pc__bottom">
          <div className="wz-pc__photos">
            <GroupPhotos group={group} lang={lang} />
          </div>
          {/* the whole card is the link; this says what it does */}
          <span className="wz-pc__add wz-pc__choose" aria-hidden="true">{isRTL ? 'اختر' : 'Choose'}</span>
        </div>
      </div>
    </article>
  )
}
