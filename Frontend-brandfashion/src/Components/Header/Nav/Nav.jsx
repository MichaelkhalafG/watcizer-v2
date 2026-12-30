'use client'
import { useState, useRef, useMemo, useLayoutEffect, memo } from 'react'
import Link from '@/src/Components/LocaleLink'
import { usePathname } from 'next/navigation'
import { GiftGuideNavItem } from '@/src/Components/Season/SeasonChrome'
import { MdOutlineKeyboardArrowDown, MdOutlineDiamond } from 'react-icons/md'
// Watch / fashion / category icons (verified against react-icons@5.5.0)
import {
  GiPocketWatch,
  GiStopwatch,
  GiRunningShoe,
  GiDivingDagger,
  GiAirplane,
  GiGears,
  GiCrown,
  GiDiamondRing,
  GiBilledCap, // substitute for GiCapBack
  GiBelt,
  GiWallet,
  GiHandBag,
  GiPerfumeBottle, // substitute for PiPerfumeFill
  GiSunglasses,
  GiNecklace,
  GiGemChain, // substitute for GiBracelet
  GiClothes, // substitute for GiScarf
  GiKey,
} from 'react-icons/gi'
import { BsSmartwatch, BsWatch } from 'react-icons/bs'
import { TbShirt, TbShoppingBag, TbCategory, TbBuildingStore } from 'react-icons/tb'
import { RiPercentLine } from 'react-icons/ri'
import { useTables } from '../../../Hooks/queries/useTables'
import { useNav } from '../../../Hooks/queries/useNav'
import { useHasOffers } from '../../../Hooks/queries/useRunningOffers'
import { useUIStore } from '../../../Store/uiStore'
import { getImageUrl } from '../../../utils/imageUrl'
import { buildListingParams } from '../../../utils/listingParams'
import { brandSlug, categorySlug, subTypeSlug } from '../../../utils/slugs'
import { menuChildHref, nodeSlug } from '../../../lib/menuLinks'
import { subTypesByName } from '../../../utils/subTypeGroups'
import MegaMenu from '../MegaMenu/MegaMenu'
import { megaBus, megaItemProps } from '../MegaMenu/megaBus'

// Map a sub-type name (English key) to a React Icon. Falls back to a generic
// category icon. Exact match first, then partial (substring) match.
const getSubTypeIcon = (name, size = 15) => {
  if (!name) return <TbCategory size={size} />
  const key = name.toLowerCase().trim()

  const iconMap = {
    // Watches
    chronograph: <GiStopwatch size={size} />,
    chrono: <GiStopwatch size={size} />,
    classic: <BsWatch size={size} />,
    sport: <GiRunningShoe size={size} />,
    sports: <GiRunningShoe size={size} />,
    dress: <BsWatch size={size} />,
    diver: <GiDivingDagger size={size} />,
    diving: <GiDivingDagger size={size} />,
    pilot: <GiAirplane size={size} />,
    aviation: <GiAirplane size={size} />,
    automatic: <GiGears size={size} />,
    mechanical: <GiGears size={size} />,
    smart: <BsSmartwatch size={size} />,
    digital: <BsSmartwatch size={size} />,
    limited: <GiCrown size={size} />,
    luxury: <GiCrown size={size} />,
    pocket: <GiPocketWatch size={size} />,

    // Fashion
    caps: <GiBilledCap size={size} />,
    cap: <GiBilledCap size={size} />,
    hat: <GiBilledCap size={size} />,
    belts: <GiBelt size={size} />,
    belt: <GiBelt size={size} />,
    wallets: <GiWallet size={size} />,
    wallet: <GiWallet size={size} />,
    bags: <TbShoppingBag size={size} />,
    bag: <TbShoppingBag size={size} />,
    handbag: <GiHandBag size={size} />,
    perfumes: <GiPerfumeBottle size={size} />,
    perfume: <GiPerfumeBottle size={size} />,
    fragrance: <GiPerfumeBottle size={size} />,
    sunglasses: <GiSunglasses size={size} />,
    glasses: <GiSunglasses size={size} />,
    jewelry: <GiDiamondRing size={size} />,
    jewellery: <GiDiamondRing size={size} />,
    diamond: <MdOutlineDiamond size={size} />,
    bracelets: <GiGemChain size={size} />,
    bracelet: <GiGemChain size={size} />,
    scarves: <GiClothes size={size} />,
    scarf: <GiClothes size={size} />,
    keychains: <GiKey size={size} />,
    keychain: <GiKey size={size} />,
    accessories: <TbShirt size={size} />,
    necklace: <GiNecklace size={size} />,
  }

  if (iconMap[key]) return iconMap[key]
  for (const [k, icon] of Object.entries(iconMap)) {
    if (key.includes(k)) return icon
  }
  return <TbCategory size={size} />
}

const getCategoryIcon = (name, size = 16) => {
  if (!name) return <TbCategory size={size} />
  const key = name.toLowerCase()
  if (key.includes('watch')) return <BsWatch size={size} />
  if (key.includes('fashion')) return <TbShirt size={size} />
  if (key.includes('sport')) return <GiRunningShoe size={size} />
  if (key.includes('luxury')) return <GiCrown size={size} />
  return <TbCategory size={size} />
}

function Nav() {
  // The lookup tables for names and the menu's facts from core (C-1 stage 2) — not the catalogue.
  const { data: tables = {} } = useTables()
  const { data: nav } = useNav()
  const { language, setCurrentPage } = useUIStore()
  // Offers only while one runs (Michael, 2026-10-19) — it comes back by itself when the dashboard starts one
  const hasOffers = useHasOffers()
  const pathname = usePathname()

  // Which top-level dropdown is open, and which brand row's nested menu is open.
  const [openKey, setOpenKey] = useState(null)
  const [openBrand, setOpenBrand] = useState(null)
  const closeTimer = useRef(null)
  const brandTimer = useRef(null)
  // Refs to the currently-open first-level dropdown and nested flyout (only one
  // of each is mounted at a time, so a single ref each is enough).
  const dropRef = useRef(null)
  const nestedRef = useRef(null)

  const isRTL = language === 'ar'
  const categoryTypes = tables?.categoryTypes || []
  const allSubTypes = tables?.subTypes || []

  // Translated label: current language → English fallback → flat field.
  const label = (item, key) =>
    item?.translations?.find((t) => t.locale === language)?.[key] ??
    item?.translations?.find((t) => t.locale === 'en')?.[key] ??
    item?.[key] ??
    ''
  // Stable English name (kept for reference / accessibility).
  const enName = (item, key) => item?.translations?.find((t) => t.locale === 'en')?.[key] ?? ''

  // Brand logo URL (full URL as-is, or relative filename → asset base + Brand folder).
  const brandLogo = (b) => getImageUrl(b?.image, 'Brand')

  // Sub-types that actually have products inside a given category type (core's
  // `catalog/nav`, derived from the same rows as the listing). When a category
  // type has no products yet (fresh catalog), fall back to classifying sub-types
  // by their English name so the Watches / Fashion dropdowns still populate.
  const subTypesFor = (ct) => {
    const ids = nav?.sub_types_by_category?.[ct.id] || []
    const byProducts = allSubTypes.filter((st) => ids.includes(st.id))
    return byProducts.length ? byProducts : subTypesByName(ct, allSubTypes)
  }
  // Brands that have at least one product (avoids dead filter links).
  const brands = useMemo(() => {
    const ids = new Set(nav?.brand_ids || [])
    return (tables?.brands || []).filter((b) => ids.has(b.id))
  }, [nav, tables])

  // Brands grouped by the category type(s) their products live in — a brand can
  // appear under several category types. Empty groups are dropped.
  const brandsByCategory = useMemo(
    () =>
      (tables?.categoryTypes || [])
        .map((cat) => {
          const ids = new Set(nav?.brands_by_category?.[cat.id] || [])
          return { category: cat, brands: brands.filter((b) => ids.has(b.id)) }
        })
        .filter((g) => g.brands.length > 0),
    [nav, tables, brands],
  )

  // Genders are not in `tables`: core lists every gender a product carries, with both
  // names. `en` is the filter value, `label` the name in the current language.
  const genders = (nav?.genders || []).map((g) => ({
    en: g.en,
    label: isRTL ? g.ar || g.en : g.en,
  }))

  // ── hover open/close with a 300ms grace delay (time to reach the dropdown) ──
  const openMenu = (key) => {
    if (closeTimer.current) clearTimeout(closeTimer.current)
    setOpenKey(key)
  }
  const scheduleClose = () => {
    if (closeTimer.current) clearTimeout(closeTimer.current)
    closeTimer.current = setTimeout(() => {
      setOpenKey(null)
      setOpenBrand(null)
    }, 300)
  }
  // Nested brand→gender menu uses its OWN timer so it doesn't fight the parent.
  const openBrandMenu = (id) => {
    if (brandTimer.current) clearTimeout(brandTimer.current)
    setOpenBrand(id)
  }
  const scheduleBrandClose = () => {
    if (brandTimer.current) clearTimeout(brandTimer.current)
    brandTimer.current = setTimeout(() => setOpenBrand(null), 300)
  }

  // Flip the open first-level dropdown to its trigger's opposite inline edge if
  // it would run off the right (or left, in RTL) edge of the viewport.
  useLayoutEffect(() => {
    const el = dropRef.current
    if (!openKey || !el) return
    el.style.insetInlineStart = ''
    el.style.insetInlineEnd = ''
    const rect = el.getBoundingClientRect()
    const vw = window.innerWidth
    if (rect.right > vw - 16 || rect.left < 16) {
      el.style.insetInlineStart = 'auto'
      el.style.insetInlineEnd = '0'
    }
  }, [openKey])

  // Position the nested brand→gender flyout as fixed (so it escapes the scrollable
  // brands dropdown) and flip it to whichever side has room.
  useLayoutEffect(() => {
    const el = nestedRef.current
    if (!openBrand || !el) return
    const row = el.parentElement
    if (!row) return
    const r = row.getBoundingClientRect()
    const vw = window.innerWidth
    const vh = window.innerHeight
    const w = el.offsetWidth || 220
    const fitsRight = r.right + w <= vw - 16
    const fitsLeft = r.left - w >= 16
    const openRight = isRTL ? !fitsLeft && fitsRight : fitsRight || !fitsLeft
    el.style.top = Math.max(8, r.top - 8) + 'px'
    el.style.maxHeight = Math.min(vh - r.top - 16, 360) + 'px'
    if (openRight) {
      el.style.left = r.right + 'px'
      el.style.right = 'auto'
      el.style.boxShadow = '8px 8px 32px rgba(0, 0, 0, 0.14)'
    } else {
      el.style.left = r.left - w + 'px'
      el.style.right = 'auto'
      el.style.boxShadow = '-8px 8px 32px rgba(0, 0, 0, 0.14)'
    }
  }, [openBrand, isRTL])

  // ── navigation: encode the selected filters into a /listing URL. These render
  // as <Link href> (NOT router.push) so Next PREFETCHES them on hover — otherwise
  // each click is a blocking server round-trip (the Listing page re-renders on the
  // server per query string), which is what made filtering feel frozen for
  // seconds. The URL stays the shareable, refresh-safe source of truth (the
  // Listing page reads the filters back from it). ──
  const hrefFor = (newFilters) => {
    const params = buildListingParams(
      {
        categories: [],
        brands: [],
        subTypes: [],
        genders: [],
        offers: false,
        price: [0, 99999999],
        ...newFilters,
      },
      {},
      tables,
    )
    const qs = params.toString()
    return qs ? `/listing?${qs}` : '/listing'
  }
  // Close any open dropdown when a filter link is clicked.
  const closeMenus = () => {
    if (closeTimer.current) clearTimeout(closeTimer.current)
    if (brandTimer.current) clearTimeout(brandTimer.current)
    setOpenKey(null)
    setOpenBrand(null)
  }

  const goHome = () => {
    setCurrentPage(1)
    setOpenKey(null)
    setOpenBrand(null)
  }
  // Category, sub-type and brand entries link the CLEAN routes (2026-10-08): those are the pages that
  // are indexable. Linking the /listing?… form taught Google ~124 filter URLs (doubled in Arabic) it
  // was then told not to index. Each clean route resolves by the same slug function used here, and
  // shows the same products as the filter URL it replaced (browser pass, all entries, EN + AR).
  // Gender and gender × brand stay query links: they have no clean route, and they carry
  // `noindex, follow` (listingSeo.js) — the developer's decision, no nofollow, no buttons.
  const catHref = (ct) => `/category/${categorySlug(ct)}`
  const catSubHref = (_ct, st) => `/subtypes/${subTypeSlug(st)}`
  const genderHref = (g) => hrefFor({ genders: [g.en] })
  const genderBrandHref = (g, b) => hrefFor({ genders: [g.en], brands: [b.id] })
  const brandHref = (b) => `/brand/${brandSlug(b)}`
  const brandGenderHref = (b, g) => hrefFor({ brands: [b.id], genders: [g.en] })
  // Offers is a page (round 5, 2026-10-18): the dashboard's offers for this storefront — not the discount
  // listing, which is "Sale" (`/listing?sale=1`).
  const offersHref = () => '/offers'

  const linkClass = (path) => `nav-link-item${pathname === path ? ' active' : ''}`

  // Fixed 36×36 logo box: every brand gets the same footprint so text labels
  // start at one x-position. Falls back to 2-letter initials when no image.
  const brandLogoBox = (b) => {
    const logo = brandLogo(b)
    const initials = (enName(b, 'brand_name') || label(b, 'brand_name') || '?')
      .substring(0, 2)
      .toUpperCase()
    return (
      <span className="wz-brand-logo-box">
        {logo ? (
          <img
            src={logo}
            alt={enName(b, 'brand_name')}
            loading="lazy"
            onError={(e) => {
              e.target.onerror = null
              e.target.style.display = 'none'
              const fallback = document.createElement('span')
              fallback.className = 'wz-brand-logo-initials'
              fallback.textContent = initials
              e.target.parentElement.appendChild(fallback)
            }}
          />
        ) : (
          <span className="wz-brand-logo-initials">{initials}</span>
        )}
      </span>
    )
  }

  // Brand name + (optional) logo cell — logo box + flex-grow text label.
  const brandCell = (b, text) => (
    <>
      {brandLogoBox(b)}
      <span className="wz-brand-text">{text}</span>
    </>
  )

  // Watchizer's menu row for a category or a sub-type (Brand Fashion, round 4, 2026-10-18): the SAME anatomy as the
  // brand rows — a 36 px media box (the item's icon where a brand has its logo) + the name — so every header panel is
  // one menu: a group header with its icon, then these rows.
  const iconCell = (icon, text) => (
    <>
      <span className="wz-brand-logo-box wz-icon-box" aria-hidden="true">
        {icon}
      </span>
      <span className="wz-brand-text">{text}</span>
    </>
  )
  const groupHeader = (cat) => (
    <>
      <span className="nav-brand-group-icon">
        {getCategoryIcon(enName(cat, 'category_type_name') || label(cat, 'category_type_name'), 13)}
      </span>
      <span>{label(cat, 'category_type_name')}</span>
    </>
  )

  // "Rolex for Men" with the gender part dimmed and kept inline.
  const forGenderNode = (brandName, g) => (
    <>
      {brandName}
      <span style={{ opacity: 0.45 }}>{isRTL ? ` ${g.label}` : ` for ${g.label}`}</span>
    </>
  )

  return (
    <nav className="Nav">
      <div className="nav-inner">
        <ul className="nav-ul">
          {/* 1 — HOME */}
          <li className="nav-item">
            <Link href="/" className={linkClass('/')} onClick={goHome}>
              {isRTL ? 'الرئيسية' : 'Home'}
            </Link>
          </li>

          {/*
            2 — THE MEGA MENU (the twelve updates, Part 4, 2026-11-05). It replaces the "Shop" dropdown, which was
            one narrow column that scrolled inside itself: a rail of the top level, the pointed entry's
            sub-categories as picture tiles, its brands, and a featured product. The twin component draws it from
            `/api/v2/{storefront}/menu`; this Nav only hands it the links that are this shop's own (a gender, a
            gender's sub-category, the sale page) — the listing URL scheme lives here.
          */}
          {/* no "All categories" button on a computer (the review of 2026-11-05): every entry below opens the panel
              on itself; the menu is mounted here without its trigger. A phone reaches all categories from its drawer. */}
          <li className="nav-item nav-item--mega nav-item--mega-bare">
            <MegaMenu
              trigger={false}
              onNavigate={closeMenus}
              hrefs={{
                child: (c, parent) => menuChildHref(c, parent, tables),
                gender: (g) => hrefFor({ genders: [g.name?.en] }),
                genderChild: (g, child) => {
                  const st = (tables?.subTypes || []).find((s) => subTypeSlug(s) === nodeSlug(child))
                  return hrefFor(st ? { genders: [g.name?.en], subTypes: [st.id] } : { genders: [g.name?.en] })
                },
                sale: () => '/listing?sale=1',
                saleCategory: (c) => `${hrefFor({ categories: [c.legacy_id] })}&sale=1`,
                saleBrand: (b) => {
                  const brand = (tables?.brands || []).find((x) => brandSlug(x) === b.slug)
                  return brand ? `${hrefFor({ brands: [brand.id] })}&sale=1` : '/listing?sale=1'
                },
              }}
            />
          </li>

          {/*
            3 — THE TOP LEVEL, ONE MENU (the developer's review, 2026-11-05). Each entry is a plain link to its own page,
            and pointing at it — or focusing it and pressing the down arrow — opens THE SAME mega panel on that entry
            (megaItemProps, the twin menu's handle). There is no second, narrow dropdown anywhere in this row.
          */}
          {categoryTypes.map((ct) => (
            <li key={`ct-${ct.id}`} className="nav-item" {...megaItemProps({ kind: 'category', legacyId: ct.id, slug: categorySlug(ct) })}>
              <Link href={catHref(ct)} className="nav-link-item" onClick={closeMenus}>
                {label(ct, 'category_type_name')}
                <MdOutlineKeyboardArrowDown style={{ fontSize: '15px' }} aria-hidden="true" />
              </Link>
            </li>
          ))}
          {genders.map((g) => (
            <li key={`g-${g.en}`} className="nav-item" {...megaItemProps({ kind: 'gender', name: g.en })}>
              <Link href={genderHref(g)} className="nav-link-item" onClick={closeMenus}>
                {g.label}
                <MdOutlineKeyboardArrowDown style={{ fontSize: '15px' }} aria-hidden="true" />
              </Link>
            </li>
          ))}
          <li className="nav-item" {...megaItemProps({ kind: 'brands' })}>
            <button type="button" className="nav-link-item" aria-haspopup="true" onClick={() => megaBus.open({ kind: 'brands' }, { focus: true })}>
              <TbBuildingStore size={14} style={{ opacity: 0.7 }} aria-hidden="true" />
              {isRTL ? 'العلامات التجارية' : 'Brands'}
              <MdOutlineKeyboardArrowDown style={{ fontSize: '15px' }} aria-hidden="true" />
            </button>
          </li>
          {/* SALE — everything discounted: a product's own discount (the listing's Sale page). Its panel: the live
              campaigns, then the discounts by category and by brand. */}
          <li className="nav-item" {...megaItemProps({ kind: 'sale' })}>
            <Link href="/listing?sale=1" className="nav-link-item" onClick={closeMenus}>
              <RiPercentLine size={14} style={{ color: '#ea2b0f' }} aria-hidden="true" />
              {isRTL ? 'تخفيضات' : 'Sale'}
              <MdOutlineKeyboardArrowDown style={{ fontSize: '15px' }} aria-hidden="true" />
            </Link>
          </li>
          {/* 6 — OFFERS (the dashboard's offers, the /offers page) — only while one runs */}
          {hasOffers ? (
            <li className="nav-item">
              <Link href={offersHref()} className="nav-link-item" onClick={closeMenus}>
                {isRTL ? 'العروض' : 'Offers'}
              </Link>
            </li>
          ) : null}
          {/* the season's "Gift guide", last; nothing with no season */}
          <GiftGuideNavItem onNavigate={closeMenus} />
        </ul>
      </div>
    </nav>
  )
}

// memo (W3, 29 Dec 2026): the header draws again when its menu or search opens, on scroll and with the cart; this part does not
export default memo(Nav)
