// THE SEASON'S WORDS ON BRAND FASHION (the Christmas release, 2026-11-29). This shop's own file, not a twin.
//
// The spec's copy table, English and Arabic. Read on the SERVER (src/lib/serverSeasonLayer.js) and handed to the page
// in its language, so with no season none of it is in any script the browser loads.
// `{price}` in a line is replaced where it is shown, by the add-on's real price in the page's own number format.

const MONTHS = {
  en: ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
  ar: ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'],
}

/** "8 January" from core's Cairo date-time ("2027-01-08T00:00"), or '' */
export function seasonEndDay(endsAt, lang) {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(endsAt || '')
  if (!m) return ''
  const month = MONTHS[lang][Number(m[2]) - 1]
  return month ? `${Number(m[3])} ${month}` : ''
}

const XMAS = {
  en: {
    // Brand Fashion has no ticker bar (the spec adds none)
    ticker: () => [],
    eyebrow: 'Merry Christmas',
    // `title` on the campaign page's hero (title case, as the design); `band` on the home's band (sentence case, as the design)
    hot_deals: {
      title: 'Christmas Hot Deals',
      band: 'Christmas hot deals',
      sub: 'A gift for everyone on your list, at their deal prices, until the timer runs out.',
    },
    flash_sale: { title: 'Christmas Flash Sale', band: 'Christmas flash sale', sub: 'A short sale on a chosen set of gifts. It ends when the timer does.' },
    bannerHead: ['The Gift Shop', 'is open'],
    bannerSub: 'Watches, bags, perfumes and accessories, picked for everyone on your list.',
    bannerButton: 'Shop the gifts',
    bannerStamp: ['up to', 'off'],
    guideEyebrow: 'Find the right gift in one step',
    guideTitle: 'The Christmas gift guide',
    shopNow: 'Shop now',
    menuItem: 'Gift guide',
    cardTag: 'Gift pick',
    productBadge: 'Christmas gift pick',
    productLine: 'A perfect gift this Christmas',
    noticeTitle: 'Gift wrapping available',
    noticeLine: 'Add it in your cart for +{price}. One wrap covers the whole order.',
    drawerCard: 'Christmas gift guide',
    drawerCardSub: 'For him, for her, perfumes, watches',
  },
  ar: {
    ticker: () => [],
    eyebrow: 'ميلاد مجيد وسنة سعيدة',
    hot_deals: { title: 'عروض الكريسماس الساخنة', sub: 'هدية لكل حد في قايمتك، بأسعار العرض، لحد ما العدّاد يخلص.' },
    flash_sale: { title: 'عرض الكريسماس الخاطف', sub: 'عرض قصير على مجموعة هدايا مختارة. بينتهي مع العدّاد.' },
    bannerHead: ['موسم الهدايا', 'بدأ'],
    bannerSub: 'ساعات، شنط، عطور وإكسسوارات.. هدية لكل حد في قايمتك.',
    bannerButton: 'تسوّق الهدايا',
    bannerStamp: ['خصم لحد', ''],
    guideEyebrow: 'اختار الهدية المناسبة في خطوة',
    guideTitle: 'دليل هدايا الكريسماس',
    shopNow: 'تسوّق دلوقتي',
    menuItem: 'دليل الهدايا',
    cardTag: 'اختيار هدية',
    productBadge: 'اختيار هدية الكريسماس',
    productLine: 'هدية مثالية في الكريسماس',
    noticeTitle: 'تغليف الهدايا متاح',
    noticeLine: 'تقدر تضيفه من السلة بـ +{price}. تغليفة واحدة للطلب كله.',
    drawerCard: 'دليل هدايا الكريسماس',
    drawerCardSub: 'له، لها، عطور، ساعات',
  },
}

const COPY = { xmas: XMAS }

/** the season's words in one language, as plain data (it crosses to the browser); {} for a season with none */
export function seasonCopy(season, lang, { endsAt = null } = {}) {
  const words = COPY[season]?.[lang]
  if (!words) return {}
  return { ...words, ticker: words.ticker(seasonEndDay(endsAt, lang)) }
}
