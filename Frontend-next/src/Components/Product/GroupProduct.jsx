'use client'
import { useMemo, useState } from 'react'
import { fromV2Product } from '../../lib/v2Product'
import { opensOn } from '../../lib/productGroup'
import ProductDetailClient from './ProductDetailClient'

// A PRODUCT GROUP'S PAGE (2 Jan 2027): the product page, with the product chosen held here. Core sent every product's
// whole record with the page (`group.details`), so choosing an option asks for nothing. WATCHIZER ONLY: Brand Fashion's
// product page (BfProductPage.jsx) does the same in its own file.
export default function GroupProduct({ group, pickup = null }) {
  const [picked, setPicked] = useState(null)
  const product = group.details[picked] || group.details[opensOn(group)]
  const adapted = useMemo(() => fromV2Product({ product }), [product])
  return (
    <ProductDetailClient
      param={group.slug}
      productPayload={adapted.payload}
      v2Specs={adapted.specs}
      v2Product={product}
      searchClass={product.search ?? null}
      pickup={pickup}
      group={group}
      onPick={setPicked}
    />
  )
}
