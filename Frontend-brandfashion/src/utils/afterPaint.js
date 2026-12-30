// Run `fn` right after the next paint: what a tap must SHOW is drawn first, the heavy rest follows (W3, 29 Dec 2026).
// A frame callback runs before the paint, a task queued from it after. A TWIN.
export const afterPaint = (fn) => {
  if (typeof requestAnimationFrame !== 'function') return void setTimeout(fn, 0)
  requestAnimationFrame(() => setTimeout(fn, 0))
}
