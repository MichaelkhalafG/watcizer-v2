import CampaignPage from '@/src/Components/Promo/CampaignPage'
import { CAMPAIGN_META } from '@/src/content/campaignPages'
import { requestLang, alternatesFor } from '@/src/lib/requestLang'
import { getServerV2Menu } from '@/src/lib/serverV2'
import { idleMenu } from '@/src/lib/menuData'
import { withDefaultOg } from '@/src/lib/defaultOg'
import { getServerSeason } from '@/src/lib/serverSeason'
import SeasonSprite from '@/src/Components/Season/SeasonSprite'

// /flash-sale and /ar/flash-sale — the Flash Sale page (Part 2.2, 2026-11-05). A TWIN. See hot-deals/page.jsx: the
// same page in the storm identity, permanent and indexable, with its idle state's categories from this server render.

// Rendered for every request, never cached (2026-11-28, Michael's M3: only the anonymous catalogue pages are -
// cache-handler.js names them).
export const dynamic = 'force-dynamic'

export async function generateMetadata() {
  const { urlLang } = await requestLang()
  const meta = CAMPAIGN_META.flash_sale
  const t = meta[urlLang] ?? meta.en
  // the shop's share picture (2026-11-17): this openGraph replaces the root layout's, picture and all
  return withDefaultOg({
    title: t.title,
    description: t.description,
    alternates: alternatesFor(meta.path, urlLang),
    openGraph: { title: t.title, description: t.description, type: 'website' },
  })
}

export default async function Page() {
  const menu = await getServerV2Menu().then((body) => idleMenu(body?.data || null), () => null)
  // the season's art for this page's hero (2026-11-29), in the HTML only while a season is on
  const season = await getServerSeason()
  return (
    <>
      {season ? <SeasonSprite season={season} set="flash" /> : null}
      <CampaignPage presentation="flash_sale" menu={menu} />
    </>
  )
}
