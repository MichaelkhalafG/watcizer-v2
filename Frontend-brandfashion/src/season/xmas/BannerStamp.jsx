'use client'

import { useLiveCampaign } from '@/src/Hooks/queries/usePromo'

// THE BANNER'S STAMP, "up to N% off" (the Christmas release, 2026-11-29). This shop's own.
//
// N is the live Hot Deals campaign's REAL biggest discount (the campaigns the (main) layout already seeds, so it is in
// the server's HTML). With no Hot Deals campaign, or one without a discount, there is no stamp: never a made-up number.
// It is absolutely placed by the season stylesheet, so its coming or going moves nothing.
export default function BannerStamp({ words = [] }) {
  const { campaign } = useLiveCampaign('hot_deals')
  const pct = Number(campaign?.max_discount || 0)
  if (!(pct > 0)) return null
  return (
    <span className="ssn-bn__stamp">
      <span>{words[0]}</span>
      <strong dir="ltr">{pct}%</strong>
      {words[1] ? <span>{words[1]}</span> : null}
    </span>
  )
}
