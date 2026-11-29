'use client'
import { useEffect, useSyncExternalStore } from 'react'
import { cartAddons } from '../lib/cartAddons'

// The cart's add-ons from the last cart answer (src/lib/cartAddons.js). A TWIN.
//
// `signature` is the cart's lines as the page holds them (ids and quantities): when it changes the answer is asked
// again a moment later, because what the add-ons add depends on the cart having something to buy, and a tick goes with
// an emptied cart. On the server, and until the first answer, there are none: the page renders as it always did.

/** a stable word for a list of cart lines: changes when a line is added, removed or its quantity changes */
export function cartSignature(items) {
  return (Array.isArray(items) ? items : []).map((i) => `${i.id ?? i.product_id}:${i.quantity}`).join(',')
}

/**
 * @param {string} signature cartSignature(items)
 * @returns {{ offered: Array, lines: Array, total: number, loaded: boolean }}
 */
export default function useCartAddons(signature = '') {
  const state = useSyncExternalStore(cartAddons.subscribe, cartAddons.getSnapshot, cartAddons.getServerSnapshot)
  useEffect(() => {
    const timer = setTimeout(() => cartAddons.refresh(), 250)
    return () => clearTimeout(timer)
  }, [signature])
  return state
}
