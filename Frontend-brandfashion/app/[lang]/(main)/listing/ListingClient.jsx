'use client'
import { startTransition, useState, useEffect, useMemo, useRef, useCallback, useDeferredValue } from 'react'
import { usePathname, useSearchParams } from 'next/navigation'
import { barePath, localizeHref } from '@/src/utils/localePath'
import { useRouter } from '@/src/Hooks/useLocaleRouter'
import { FiSliders, FiX, FiChevronDown, FiSearch, FiChevronLeft, FiChevronRight } from 'react-icons/fi'
import { useTables } from '@/src/Hooks/queries/useTables'
import { useListing, useCardsOf } from '@/src/Hooks/queries/useListing'
import { useUIStore } from '@/src/Store/uiStore'
import { buildListingParams, parseListingParams, paramsKey } from '@/src/utils/listingParams'
import ProductCard from '@/src/Components/Product/ProductCard'
import { trackViewItemList } from '@/src/scripts/pixels'
import SideBar from '@/src/Components/SideBar/SideBar'
import SmartSuggestions from '@/src/Components/Listing/SmartSuggestions'
import BfEmptyResult from '@/src/Components/Listing/BfEmptyResult'
import BackToTop from '@/src/Components/BackToTop/BackToTop'
import './Listing.css'

const PAGE_SIZE = 24
const PRICE_MAX = 99999999

// English gender name → Arabic label (mirrors SmartSuggestions).
const GENDER_AR = { Men: 'رجالي', Women: 'نسائي', Unisex: 'للجنسين', Kids: 'أطفال' }

// localized table name: current language → English fallback
const trName = (item, key, language) =>
  item?.translations?.find((t) => t.locale === language)?.[key] ??
  item?.translations?.find((t) => t.locale === 'en')?.[key] ??
  ''

// page list with ellipsis, max 5 numbers + first/last
function pageList(current, total) {
  if (total <= 7) return Array.from({ length: total }, (_, i) => i + 1)
  const pages = [1]
  const start = Math.max(2, current - 1)
  const end = Math.min(total - 1, current + 1)
  if (start > 2) pages.push('…')
  for (let i = start; i <= end; i++) pages.push(i)
  if (end < total - 1) pages.push('…')
  pages.push(total)
  return pages
}

// ListingClient — ported from Frontend Listing.jsx. react-router hooks are
// swapped for next/navigation; the URL is updated via window.history (which the
// App Router patches to sync usePathname/useSearchParams) so filter/sort/
// pagination changes stay client-side with no server round-trip.
//
// Two modes:
//   • canonical /listing (seedParams == null): the URL query string is the
//     shareable source of truth — full URL <-> store bidirectional sync.
//   • facet alias routes (seedParams = "brand=<id>" etc.): the server-resolved
//     facet seeds the store once per navigation; URL <-> store sync is off.
//
// Pre-hydration (SSR + first client paint) the pipeline reads filters/page from
// the URL/seed directly, so the server HTML already reflects ?brands=… . After
// mount the Zustand store (written by SideBar/SmartSuggestions) takes over — the
// URL→store effect seeds the store to match, so the two agree with no flash.
// `heading` (2026-11-14): a page that names itself — the Original watches collection — sets its H1, { en, ar }
// `lead` (2026-11-14, SEO Phase 2): what a brand, category or landing page shows between its H1 and the products — its
// intro and, on a brand page, the links to its landing pages (FacetLead); server-rendered by the page, passed through
export default function ListingClient({ seedParams = null, heading = null, lead = null }) {
  const { data: tables = {} } = useTables()
  const {
    language,
    currentPage: storeCurrentPage,
    setCurrentPage,
    filters: storeFilters,
    setFilters,
  } = useUIStore()
  const isRTL = language === 'ar'
  const router = useRouter()
  const pathname = usePathname()
  const urlSearchParams = useSearchParams()

  const syncUrl = seedParams == null

  const [drawerOpen, setDrawerOpen] = useState(false)
  // THE DRAWER'S FILTERS ARE BUILT WHEN IT IS FIRST OPENED (the performance pass, 2026-11-05). The drawer holds a
  // second copy of the whole sidebar — about 330 elements — and it was rendered, sent and hydrated on every listing
  // page, on a computer too, where the drawer is never opened. It is built by the tap that opens it, and stays.
  const [drawerBuilt, setDrawerBuilt] = useState(false)
  // The desktop sidebar on a phone (2026-11-13, the INP pass): CSS hides it below 769 px, but React still rendered it
  // again on every filter change — a second full facet list behind the drawer's. It is in the server HTML (a computer
  // needs it at once) and is dropped after mount when the screen is a phone's, in a render that yields.
  const [asideOn, setAsideOn] = useState(true)
  useEffect(() => {
    const mq = window.matchMedia('(min-width: 769px)')
    const apply = () => startTransition(() => setAsideOn(mq.matches))
    apply()
    mq.addEventListener('change', apply)
    return () => mq.removeEventListener('change', apply)
  }, [])

  // Hydration flag: false during SSR + the first client render (so both agree),
  // then true — handing the source of truth to the client store.
  const [hydrated, setHydrated] = useState(false)
  useEffect(() => {
    // One-shot SSR hydration flag flip — intentional.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setHydrated(true)
  }, [])

  const tablesReady = !!(tables && Object.keys(tables).length)

  // Live URL params drive q/sort (and, on /listing, the filter seed too).
  const parsed = useMemo(() => parseListingParams(urlSearchParams, tables), [urlSearchParams, tables])
  // Facet seed (alias routes) — a query string resolved on the server.
  const seed = useMemo(
    () => (seedParams != null ? parseListingParams(new URLSearchParams(seedParams), tables) : parsed),
    [seedParams, parsed, tables],
  )

  // Pre-hydration read straight from URL/seed; post-hydration from the store.
  const filters = hydrated ? storeFilters : seed.filters
  const currentPage = hydrated ? storeCurrentPage : seed.page

  // ── Facet alias → store: seed once per navigation (i.e. seedParams change) ──
  const seededRef = useRef(null)
  useEffect(() => {
    if (syncUrl || !tablesReady) return
    if (seededRef.current === seedParams) return
    seededRef.current = seedParams
    setFilters(seed.filters)
    setCurrentPage(seed.page || 1)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [seedParams, tablesReady, syncUrl])

  // Update the URL without a server round-trip; useSearchParams() re-renders.
  // Accepts a URLSearchParams or a (prev) => URLSearchParams updater.
  const setSearchParams = useCallback(
    (next, opts = {}) => {
      const current = new URLSearchParams(urlSearchParams.toString())
      const params = typeof next === 'function' ? next(current) : next
      const qs = params.toString()
      const url = qs ? `${pathname}?${qs}` : pathname
      if (opts.replace) window.history.replaceState(null, '', url)
      else window.history.pushState(null, '', url)
    },
    [urlSearchParams, pathname],
  )

  // Guards the store→URL effect from echoing a URL→store change.
  const skipStoreToUrl = useRef(false)

  // ── URL → store (canonical /listing only) ──
  useEffect(() => {
    if (!syncUrl || !tablesReady) return
    skipStoreToUrl.current = true
    setFilters(parsed.filters)
    setCurrentPage(parsed.page)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [urlSearchParams, syncUrl, tablesReady])

  // ── store → URL (canonical /listing only) ──
  useEffect(() => {
    if (!syncUrl || !tablesReady) return
    if (skipStoreToUrl.current) {
      skipStoreToUrl.current = false
      return
    }
    const target = buildListingParams(
      storeFilters,
      { q: parsed.q, sort: parsed.sort, page: storeCurrentPage },
      tables,
    )
    if (paramsKey(target) !== paramsKey(urlSearchParams)) {
      setSearchParams(target, { replace: false })
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [storeFilters, storeCurrentPage, syncUrl, tablesReady])

  // ── The page, its total and the facet counts: core's `catalog/listing` (C-1 stage 3) ──
  // It searches, filters, sorts, pages and counts on the server — what this component used to do
  // over the whole downloaded catalogue. The server page prefetches the same request (the same
  // builder, src/lib/listingRequest.js), so the SERVER render already has the first page.
  const listing = useListing({
    filters,
    q: parsed.q,
    sort: parsed.sort,
    page: currentPage,
    lang: language,
  })
  const { data: answered, isError, refetch } = listing
  // The tick shows first, the grid follows (W3, 29 Dec 2026): a result already held (a filter taken off again) used to
  // redraw the whole page inside the tap, 0.4 s on a phone.
  const listingData = useDeferredValue(answered)
  const displayedProducts = useCardsOf(listingData, language)
  const facets = listingData?.facets
  // the pages are made of products; a group's card (2 Jan 2027) comes beside them and is one more result
  const totalPages = Math.max(1, Math.ceil((listingData?.total ?? 0) / PAGE_SIZE))
  const resultCount = (listingData?.total ?? 0) + (listingData?.groups ?? 0)

  // ── Sort dropdown (writes to URL directly) ──
  const handleSort = useCallback(
    (e) => {
      const sort = e.target.value
      setSearchParams((prev) => {
        const p = new URLSearchParams(prev)
        if (!sort || sort === 'default') p.delete('sort')
        else p.set('sort', sort)
        p.delete('page')
        return p
      })
    },
    [setSearchParams],
  )

  const goToPage = useCallback(
    (value) => {
      if (value < 1 || value > totalPages || value === currentPage) return
      setCurrentPage(value)
      window.scrollTo({ top: 0, behavior: 'smooth' })
    },
    [totalPages, currentPage, setCurrentPage],
  )

  // A page's own address (2026-11-14, item 6): the listing's address and query with ?page=N (page 1 without it), in the
  // page's language. On a facet route (/brand/x) the query is the page alone — the route reads nothing else.
  const pageHref = useCallback(
    (p) => {
      const params = new URLSearchParams(syncUrl ? urlSearchParams.toString() : '')
      if (p > 1) params.set('page', String(p))
      else params.delete('page')
      const qs = params.toString()
      const bare = barePath(pathname || '/')
      return localizeHref(qs ? `${bare}?${qs}` : bare, language)
    },
    [syncUrl, urlSearchParams, pathname, language],
  )

  // ── Active filter tags ──
  const nameMap = useMemo(() => {
    const m = (arr, key) =>
      Object.fromEntries((arr || []).map((it) => [it.id, trName(it, key, language)]))
    return {
      brands: m(tables?.brands, 'brand_name'),
      categories: m(tables?.categoryTypes, 'category_type_name'),
      subTypes: m(tables?.subTypes, 'sub_type_name'),
      colors: m(tables?.colors, 'color_name'),
      materials: m(tables?.materials, 'material_name'),
      movements: m(tables?.movementTypes, 'movement_type_name'),
      shapes: m(tables?.shapes, 'shape_name'),
      displayTypes: m(tables?.displayTypes, 'display_type_name'),
      grades: m(tables?.grades, 'grade_name'),
    }
  }, [tables, language])

  const removeArr = useCallback(
    (key, id) => {
      setCurrentPage(1)
      setFilters((prev) => ({ ...prev, [key]: (prev[key] || []).filter((x) => x !== id) }))
    },
    [setCurrentPage, setFilters],
  )

  const activeTags = useMemo(() => {
    const tags = []
    const push = (label, onRemove) => label && tags.push({ label, onRemove })
    ;(filters.brands || []).forEach((id) =>
      push(nameMap.brands[id], () => removeArr('brands', id)),
    )
    ;(filters.categories || []).forEach((id) =>
      push(nameMap.categories[id], () => removeArr('categories', id)),
    )
    ;(filters.subTypes || []).forEach((id) =>
      push(nameMap.subTypes[id], () => removeArr('subTypes', id)),
    )
    ;(filters.genders || []).forEach((g) =>
      push(isRTL ? GENDER_AR[g] || g : g, () => removeArr('genders', g)),
    )
    ;(filters.dialColors || []).forEach((id) =>
      push(nameMap.colors[id], () => removeArr('dialColors', id)),
    )
    ;(filters.bandColors || []).forEach((id) =>
      push(nameMap.colors[id], () => removeArr('bandColors', id)),
    )
    ;(filters.materials || []).forEach((id) =>
      push(nameMap.materials[id], () => removeArr('materials', id)),
    )
    ;(filters.movements || []).forEach((id) =>
      push(nameMap.movements[id], () => removeArr('movements', id)),
    )
    ;(filters.shapes || []).forEach((id) =>
      push(nameMap.shapes[id], () => removeArr('shapes', id)),
    )
    ;(filters.displayTypes || []).forEach((id) =>
      push(nameMap.displayTypes[id], () => removeArr('displayTypes', id)),
    )
    // Brand Fashion (round 5, 2026-10-18): the SALE chip — a product's own discount (`sale=1`). Offers are a page.
    if (filters.sale) {
      // 2026-10-19: the chip names the minimum when there is one ("Sale 30%+")
      const d = Number(filters.discount) || 0
      push(isRTL ? (d ? `تخفيضات ${d}%+` : 'تخفيضات') : d ? `Sale ${d}%+` : 'Sale', () =>
        setFilters((prev) => ({ ...prev, sale: false, discount: 0 })),
      )
    }
    if (filters.inStock)
      push(isRTL ? 'المتوفر فقط' : 'In stock', () => setFilters((prev) => ({ ...prev, inStock: false })))
    const [pmin, pmax] = filters.price || [0, PRICE_MAX]
    if (pmin > 0 || pmax < PRICE_MAX) {
      const label = `${isRTL ? 'السعر' : 'Price'}: ${pmin.toLocaleString()} - ${
        pmax >= PRICE_MAX ? '∞' : pmax.toLocaleString()
      }`
      push(label, () => setFilters((prev) => ({ ...prev, price: [0, PRICE_MAX] })))
    }
    return tags
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [filters, nameMap, isRTL])

  const clearAll = useCallback(() => {
    setCurrentPage(1)
    setFilters({
      categories: [],
      brands: [],
      subTypes: [],
      genders: [],
      offers: false,
      sale: false,
      discount: 0,
      inStock: false,
      price: [0, PRICE_MAX],
      dialColors: [],
      bandColors: [],
      materials: [],
      movements: [],
      shapes: [],
      displayTypes: [],
      grades: [],
    })
  }, [setCurrentPage, setFilters])

  // body scroll lock while the mobile drawer is open
  useEffect(() => {
    document.body.style.overflow = drawerOpen ? 'hidden' : ''
    return () => {
      document.body.style.overflow = ''
    }
  }, [drawerOpen])

  // ── Breadcrumb label ──
  const crumb = useMemo(() => {
    if (heading) return heading[isRTL ? 'ar' : 'en'] || heading.en
    if ((filters.categories || []).length === 1) return nameMap.categories[filters.categories[0]]
    if ((filters.subTypes || []).length === 1) return nameMap.subTypes[filters.subTypes[0]]
    if ((filters.brands || []).length === 1) return nameMap.brands[filters.brands[0]]
    // /grade/{g} printed "All Products" (found 2026-10-08): the grade had no branch here.
    if ((filters.grades || []).length === 1 && nameMap.grades[filters.grades[0]]) return nameMap.grades[filters.grades[0]]
    // Brand Fashion (2026-10-19): the Sale page says so — the header's Sale item and the deals band's "See all" land here
    if (filters.sale) return isRTL ? 'تخفيضات' : 'Sale'
    // and a search says what was searched for
    if ((parsed.q || '').trim()) return isRTL ? `نتائج «${parsed.q.trim()}»` : `Results for “${parsed.q.trim()}”`
    return isRTL ? 'كل المنتجات' : 'All Products'
  }, [filters, nameMap, isRTL, parsed.q, heading])

  // GA4 view_item_list (2026-10-22): once per result set — the page, the sort, the filters — the cards in the
  // order they are drawn (the first 50). Keyed by the ids: the array is a new object on every render.
  // real products only: a group's card is not one, and its products are in the same list
  const listedProducts = displayedProducts.filter((p) => !p.group)
  const listKey = listedProducts.map((p) => p.id).join(',')
  useEffect(() => {
    if (!listedProducts.length) return
    const q = urlSearchParams?.toString()
    trackViewItemList({
      listId: `${pathname}${q ? `?${q}` : ''}`,
      listName: crumb,
      contents: listedProducts.map((p) => {
        const selling = Number(p.selling_price) || 0
        const sale = Number(p.sale_price) || 0
        return { id: p.id, name: p.product_title || p.name, price: sale > 0 && sale < selling ? sale : selling }
      }),
    })
    // eslint-disable-next-line react-hooks/exhaustive-deps -- once per result set, by its ids
  }, [listKey])

  // Nothing yet (first load, no prefetched page): skeletons. A later filter change keeps the previous
  // page on screen until the next one arrives (keepPreviousData), so there is no skeleton flash.
  const showSkeleton = !listingData && !isError

  return (
    <div className="wz-listing" dir={isRTL ? 'rtl' : 'ltr'}>
      <div className="wz-listing-inner">
        {/* Breadcrumb */}
        <nav className="wz-bc" aria-label="Breadcrumb">
          <button className="wz-bc-link" onClick={() => router.push('/')}>
            {isRTL ? 'الرئيسية' : 'Home'}
          </button>
          <span className="wz-bc-sep">/</span>
          <span className="wz-bc-current">{crumb}</span>
        </nav>

        {/* Page heading (SEO H1) — reflects the active category/brand/subtype context */}
        <h1 className="wz-listing-h1">{crumb}</h1>
        {lead}

        {/* Brand Fashion (DIVERGED 2026-10-18 — the ONE line this storefront adds to Watchizer's listing; F9, Michael,
            2026-10-17): when the served stock split says nothing in this result is in stock, say so under the title in
            ordinary retail words. The grid stays a normal grid of cards. Nothing else in this file differs. */}
        {resultCount > 0 && listingData?.facets?.in_stock && Number(listingData.facets.in_stock.in) === 0 ? (
          <p className="wz-listing-note" role="status">
            {isRTL
              ? 'كل منتجات هذا القسم نفدت حاليًا. اضغط «نبّهني» على أي منتج لنخبرك عند توفره.'
              : 'Everything in this section is out of stock right now. “Notify me” on any product tells you when it is back.'}
          </p>
        ) : null}

        {/* Smart suggestions */}
        <SmartSuggestions facets={facets} />

        {/* Body: sidebar + content */}
        <div className="wz-listing-body">
          <aside className="wz-listing-aside">
            {asideOn ? <SideBar facets={facets} /> : null}
          </aside>

          <div className="wz-listing-main">
            {/* Toolbar */}
            <div className="wz-toolbar">
              <button
                className="wz-toolbar-filter"
                onClick={() => {
                  setDrawerBuilt(true)
                  setDrawerOpen(true)
                }}
              >
                <FiSliders />
                <span>{isRTL ? 'الفلاتر' : 'Filters'}</span>
                {activeTags.length > 0 && <span className="wz-toolbar-badge">{activeTags.length}</span>}
              </button>

              <span className="wz-toolbar-count">
                {isRTL
                  ? `عرض ${displayedProducts.length} من ${resultCount} منتج`
                  : `Showing ${displayedProducts.length} of ${resultCount} ${
                      resultCount === 1 ? 'product' : 'products'
                    }`}
              </span>

              <div className="wz-toolbar-sort">
                <span className="wz-toolbar-sort-label">{isRTL ? 'ترتيب' : 'Sort'}</span>
                <div className="wz-select">
                  <select value={parsed.sort} onChange={handleSort} aria-label={isRTL ? 'ترتيب' : 'Sort by'}>
                    <option value="default">{isRTL ? 'الافتراضي' : 'Default'}</option>
                    <option value="price_asc">{isRTL ? 'السعر: من الأقل' : 'Price: Low to High'}</option>
                    <option value="price_desc">{isRTL ? 'السعر: من الأعلى' : 'Price: High to Low'}</option>
                    <option value="newest">{isRTL ? 'الأحدث' : 'Newest'}</option>
                    <option value="rating">{isRTL ? 'الأعلى تقييماً' : 'Top Rated'}</option>
                  </select>
                  <FiChevronDown className="wz-select-icon" />
                </div>
              </div>
            </div>

            {/* Active filter tags */}
            {activeTags.length > 0 && (
              <div className="wz-tags">
                {activeTags.map((t, i) => (
                  <button key={`${t.label}-${i}`} className="wz-tag" onClick={t.onRemove}>
                    <span>{t.label}</span>
                    <FiX />
                  </button>
                ))}
                <button className="wz-tags-clear" onClick={clearAll}>
                  {isRTL ? 'مسح الكل' : 'Clear all'}
                </button>
              </div>
            )}

            {/* Grid / skeleton / fetch-error / empty */}
            {showSkeleton ? (
              <div className="wz-listing-grid">
                {Array.from({ length: 8 }).map((_, i) => (
                  <div className="wz-skel-card" key={i}>
                    <div className="wz-skel-img" />
                    <div className="wz-skel-line wz-skel-brand" />
                    <div className="wz-skel-line wz-skel-name" />
                    <div className="wz-skel-line wz-skel-price" />
                  </div>
                ))}
              </div>
            ) : isError && resultCount === 0 ? (
              /* Fetch failure ≠ "no products match filters" — show the real
                 reason + a retry, not the empty-filter state. */
              <div className="wz-empty" role="alert">
                <FiX className="wz-empty-icon" />
                <h3 className="wz-empty-title">
                  {isRTL ? 'تعذّر تحميل المنتجات' : "Couldn't load products"}
                </h3>
                <p className="wz-empty-sub">
                  {isRTL ? 'تحقّق من اتصالك وحاول مرة أخرى' : 'Check your connection and try again'}
                </p>
                <button className="wz-empty-btn" onClick={refetch}>
                  {isRTL ? 'إعادة المحاولة' : 'Retry'}
                </button>
              </div>
            ) : resultCount === 0 ? (
              // Brand Fashion (2026-10-19, B8): the search's words or the one-chip fix, ways in, a rail
              <BfEmptyResult
                q={parsed.q}
                lang={isRTL ? 'ar' : 'en'}
                lastTag={activeTags.length ? activeTags[activeTags.length - 1] : null}
                hasFilters={activeTags.length > 0}
                onClearAll={clearAll}
              />
            ) : (
              <>
                {/* a heading between the page's h1 and the cards' h3 (Lighthouse: heading-order), for a screen reader only */}
                <h2 className="wz-sr-only">{isRTL ? 'المنتجات' : 'Products'}</h2>
                <div
                  className="wz-listing-grid wz-fade"
                  key={`${currentPage}-${parsed.sort}-${resultCount}`}
                >
                  {/* the first TWO rows' photos are on the screen of a computer when the page opens, and one of them is
                      the page's largest paint (Lighthouse: lcp-lazy-loaded): they are not lazy; the first is asked for first */}
                  {displayedProducts.map((product, index) => (
                    <ProductCard key={product.id} product={product} eager={index < 8} first={index === 0} />
                  ))}
                </div>

                {/* Pagination — real links (2026-11-14, SEO Phase 1 item 6): every page number is an <a href> to that page's own
                    address (?page=N; page 1 the bare address), so a crawler reaches every product of a listing; a click
                    still turns the page in place, without a reload. The arrows at either end are plain text when there
                    is nowhere to go — and hidden from screen readers then (2026-11-17, Lighthouse aria-prohibited-attr: a
                    span may not carry a name; a dead end is not a control). */}
                {totalPages > 1 && (
                  <nav className="wz-pager" aria-label={isRTL ? 'الصفحات' : 'Pages'}>
                    {currentPage > 1 ? (
                      <a
                        className="wz-pager-btn wz-pager-edge"
                        href={pageHref(currentPage - 1)}
                        rel="prev"
                        onClick={(e) => {
                          e.preventDefault()
                          goToPage(currentPage - 1)
                        }}
                        /* the name stays: on a phone the word is hidden and the button is an arrow (Lighthouse: button-name) */
                        aria-label={isRTL ? 'السابق' : 'Previous'}
                      >
                        {isRTL ? <FiChevronRight /> : <FiChevronLeft />}
                        <span>{isRTL ? 'السابق' : 'Prev'}</span>
                      </a>
                    ) : (
                      <span className="wz-pager-btn wz-pager-edge" aria-hidden="true">
                        {isRTL ? <FiChevronRight /> : <FiChevronLeft />}
                        <span>{isRTL ? 'السابق' : 'Prev'}</span>
                      </span>
                    )}

                    {pageList(currentPage, totalPages).map((p, i) =>
                      p === '…' ? (
                        <span className="wz-pager-dots" key={`e${i}`}>
                          …
                        </span>
                      ) : (
                        <a
                          key={p}
                          className={`wz-pager-num${p === currentPage ? ' is-active' : ''}`}
                          href={pageHref(p)}
                          aria-current={p === currentPage ? 'page' : undefined}
                          onClick={(e) => {
                            e.preventDefault()
                            goToPage(p)
                          }}
                        >
                          {p}
                        </a>
                      ),
                    )}

                    {currentPage < totalPages ? (
                      <a
                        className="wz-pager-btn wz-pager-edge"
                        href={pageHref(currentPage + 1)}
                        rel="next"
                        onClick={(e) => {
                          e.preventDefault()
                          goToPage(currentPage + 1)
                        }}
                        aria-label={isRTL ? 'التالي' : 'Next'}
                      >
                        <span>{isRTL ? 'التالي' : 'Next'}</span>
                        {isRTL ? <FiChevronLeft /> : <FiChevronRight />}
                      </a>
                    ) : (
                      <span className="wz-pager-btn wz-pager-edge" aria-hidden="true">
                        <span>{isRTL ? 'التالي' : 'Next'}</span>
                        {isRTL ? <FiChevronLeft /> : <FiChevronRight />}
                      </span>
                    )}
                  </nav>
                )}
              </>
            )}
          </div>
        </div>
      </div>

      {/* Mobile filter drawer */}
      <div
        className={`wz-fdrawer-overlay${drawerOpen ? ' is-open' : ''}`}
        onClick={() => setDrawerOpen(false)}
      />
      <aside
        className={`wz-fdrawer${drawerOpen ? ' is-open' : ''}`}
        dir={isRTL ? 'rtl' : 'ltr'}
        inert={!drawerOpen ? true : undefined}
      >
        <div className="wz-fdrawer-head">
          <span className="wz-fdrawer-title">{isRTL ? 'الفلاتر' : 'Filters'}</span>
          <button className="wz-fdrawer-clear" onClick={clearAll}>
            {isRTL ? 'مسح الكل' : 'Clear all'}
          </button>
          <button
            className="wz-fdrawer-close"
            onClick={() => setDrawerOpen(false)}
            aria-label={isRTL ? 'إغلاق' : 'Close'}
          >
            <FiX />
          </button>
        </div>
        <div className="wz-fdrawer-body">{drawerBuilt ? <SideBar facets={facets} steady={drawerOpen} /> : null}</div>
        <div className="wz-fdrawer-foot">
          <button className="wz-fdrawer-apply" onClick={() => setDrawerOpen(false)}>
            {isRTL ? `عرض ${resultCount} منتج` : `Show ${resultCount} results`}
          </button>
        </div>
      </aside>

      <BackToTop />
    </div>
  )
}
