'use client'
import { IoIosSearch } from 'react-icons/io'
import { useState, useEffect, useRef, memo } from 'react'
import { useListing, useCardsOf } from '../../../Hooks/queries/useListing'
import { useUIStore } from '../../../Store/uiStore'
import { useRouter } from '@/src/Hooks/useLocaleRouter'
import { getImageUrl, handleImgError, PLACEHOLDER_IMG } from '../../../utils/imageUrl'
import { productUrl } from '../../../utils/productUrl'
import { useLivePrices } from '../../../Hooks/queries/usePromo'
import { liveFields } from '../../../lib/campaign'
import { countText, fromText, groupPrice } from '../../../lib/productGroup'
import { money } from '../../../lib/cardData'

const MAX_RESULTS = 6
// One letter matches nearly the whole catalogue: the dropdown starts answering at two (2026-09-28).
const MIN_LETTERS = 2

// The dropdown asks core's `catalog/listing` with the typed text (C-1 stage 3) — the SAME search
// `/listing?q=` runs, so "View all results (N)" is exactly what the listing then shows. It used to
// search the whole downloaded catalogue in the browser.
function SearchBox() {
  const language = useUIStore((s) => s.language)
  const livePriceMap = useLivePrices()
  const [searchTerm, setSearchTerm] = useState('')
  const [debounced, setDebounced] = useState('')
  const [open, setOpen] = useState(false)
  const wrapperRef = useRef(null)
  const router = useRouter()
  const isRTL = language === 'ar'

  useEffect(() => {
    const t = setTimeout(() => setDebounced(searchTerm), 300)
    return () => clearTimeout(t)
  }, [searchTerm])

  // The dropdown is an answer to what is in the box NOW (2026-09-28). It used to keep the previous
  // search's results on screen while the next one loaded — the listing grid's no-flash setting — so
  // with "ro" typed it still showed the answer for "r": 799 results, effectively every watch. Here
  // there is no placeholder data, and nothing is shown while the text and the answer disagree.
  const typed = searchTerm.trim()
  const term = debounced.trim()
  const tooShort = typed.length < MIN_LETTERS
  const { data, isError } = useListing(
    { q: term, perPage: MAX_RESULTS, lang: language },
    { enabled: term.length >= MIN_LETTERS, placeholderData: undefined },
  )
  // Still typing (the debounce has not caught up), or this text's answer not back yet.
  const waiting = !tooShort && (typed !== term || (!data && !isError))
  const results = useCardsOf(!tooShort && !waiting ? data : null, language)
  const total = !tooShort && !waiting ? (data?.total ?? 0) + (data?.groups ?? 0) : 0

  const handleSearch = () => {
    if (searchTerm.trim() !== '') {
      setOpen(false)
      router.push(`/listing?q=${encodeURIComponent(searchTerm)}`)
    }
  }

  const showDropdown = open && searchTerm.trim() !== ''

  // Close the dropdown when clicking outside the search box.
  useEffect(() => {
    const onDocClick = (e) => {
      if (wrapperRef.current && !wrapperRef.current.contains(e.target)) setOpen(false)
    }
    document.addEventListener('mousedown', onDocClick)
    return () => document.removeEventListener('mousedown', onDocClick)
  }, [])

  const goToProduct = (product) => {
    setOpen(false)
    router.push(productUrl(product))
  }

  // Brand Fashion (DIVERGED 2026-10-18, round 4 Part 6.5 — G2): a price as the card prints it, spec §5 — `EGP 3,900` in
  // English, `3,900 ج.م` in Arabic, Western digits in both (`money`, src/lib/cardData.js). The twin printed `3,900 EGP`
  // and, through the ar-EG locale, Eastern digits in Arabic.
  const price = (v) => money(Math.round(Number(v) || 0), isRTL ? 'ar' : 'en')

  return (
    <div className="wz-search" ref={wrapperRef}>
      <input
        type="text"
        value={searchTerm}
        onChange={(e) => setSearchTerm(e.target.value)}
        onFocus={() => setOpen(true)}
        onKeyDown={(e) => e.key === 'Enter' && handleSearch()}
        placeholder={language === 'ar' ? 'البحث عن المنتجات' : 'Search'}
        className="wz-search-input"
      />
      <button
        type="submit"
        className="wz-search-btn"
        onClick={handleSearch}
        title="search"
        aria-label="search"
      >
        <IoIosSearch />
      </button>

      {showDropdown && (
        <div className="wz-search-results">
          {results.length > 0 ? (
            <>
              {results.map((raw) => {
                // the price as it holds now (a campaign price follows its campaign, 2026-11-10)
                const product = liveFields(raw, livePriceMap)
                const hasDiscount = Number(product.percentage_discount) > 0
                return (
                  <button
                    type="button"
                    key={product.id ?? product.product_title}
                    className="wz-search-result"
                    onClick={() => goToProduct(product)}
                  >
                    <img
                      className="wz-search-result-img"
                      src={getImageUrl(product.image) || PLACEHOLDER_IMG}
                      alt={product.product_title}
                      loading="lazy"
                      onError={handleImgError}
                    />
                    <span className="wz-search-result-info">
                      <span className="wz-search-result-name">{product.product_title}</span>
                      <span className="wz-search-result-price">
                        {product.group ? (
                          // a product group: what it covers and its lowest price (2 Jan 2027)
                          <span className="wz-search-price-sale">
                            {countText(product.group, isRTL ? 'ar' : 'en')} · {fromText(groupPrice(product.group, livePriceMap), isRTL ? 'ar' : 'en', price)}
                          </span>
                        ) : hasDiscount ? (
                          <>
                            <span className="wz-search-price-sale">
                              {price(product.sale_price_after_discount)}
                            </span>
                            <span className="wz-search-price-old">
                              {price(product.selling_price)}
                            </span>
                          </>
                        ) : (
                          <span className="wz-search-price-sale">
                            {price(product.selling_price)}
                          </span>
                        )}
                      </span>
                    </span>
                  </button>
                )
              })}
              <button type="button" className="wz-search-viewall" onClick={handleSearch}>
                {isRTL
                  ? `عرض كل النتائج (${total})`
                  : `View all results (${total})`}
              </button>
            </>
          ) : (
            <div className="wz-search-empty">
              {tooShort
                ? isRTL
                  ? 'اكتب حرفين على الأقل'
                  : 'Type at least 2 letters'
                : waiting
                ? isRTL
                  ? 'جارٍ البحث…'
                  : 'Searching…'
                : isError
                  ? isRTL
                    ? 'تعذّر البحث الآن'
                    : "Couldn't search right now"
                  : isRTL
                    ? 'لا توجد نتائج'
                    : 'No results found'}
            </div>
          )}
        </div>
      )}
    </div>
  )
}

// memo (W3, 29 Dec 2026): the header draws again when its menu or search opens, on scroll and with the cart; this part does not
export default memo(SearchBox)
