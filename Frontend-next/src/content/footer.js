import { FACEBOOK, INSTAGRAM, TIKTOK } from './social'

// WATCHIZER'S PART OF THE FOOTER (2026-11-19). SPLIT: each shop has its own; the layout is the twin
// src/Components/Footer/SiteFooter.jsx. The logo, the tagline, the Shop column and the social accounts.
export const FOOTER = {
  name: 'Watchizer',
  // next/image (2026-10-11): reuses the header logo's bytes and loads lazily. The file's own shape (1265 x 851), so the
  // footer does not grow when it arrives (W3, 29 Dec 2026; it said 38 high and opened to 87)
  logo: { src: '/logo.webp', width: 130, height: 87, next: true },
  tagline: {
    en: "Egypt's premier destination for authentic luxury timepieces",
    ar: 'وجهتك الأولى للساعات الفاخرة الأصلية في مصر',
  },
  // the Shop column (until 2026-11-19 buttons that pushed the route; now real links)
  shop: [
    { href: '/category/watches', en: 'Watches', ar: 'ساعات' },
    { href: '/category/fashion', en: 'Fashion', ar: 'أزياء' },
    { href: '/offers', en: 'Offers', ar: 'العروض' },
    { href: '/listing?sort=newest', en: 'New Arrivals', ar: 'وصل حديثاً' },
    { href: '/listing', en: 'All Products', ar: 'كل المنتجات' },
  ],
  ShopExtra: null,
  social: () => [
    { href: FACEBOOK, label: 'Facebook', icon: 'facebook' },
    { href: INSTAGRAM, label: 'Instagram', icon: 'instagram' },
    { href: TIKTOK, label: 'TikTok', icon: 'tiktok' },
  ],
}
