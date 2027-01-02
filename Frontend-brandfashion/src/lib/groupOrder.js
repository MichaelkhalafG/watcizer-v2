// Where a product group's card stands in a list the browser sorts (2 Jan 2027). A TWIN. Its own file because both
// campaign.js and productGroup.js need it or each other.

/** Lists that sort in the browser: each group just before the first of its products that is in the list, as core does. */
export function withGroups(products, groups) {
  if (!groups.length) return products
  const left = new Set(groups)
  const out = []
  for (const p of products) {
    for (const g of left) {
      if ((g.group.members || []).some((m) => m.id === p.id)) {
        out.push(g)
        left.delete(g)
      }
    }
    out.push(p)
  }
  return out
}
