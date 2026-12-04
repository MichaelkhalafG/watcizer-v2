// TESTING MODE, AS A SHOP SEES IT (2026-12-04). A TWIN.
//
// During an update core closes every write for a few minutes (the cart, checkout, the account, reviews, the wheel,
// forms) and answers each with 503, the code `testing_mode` and a short message in both languages. Reading is not
// affected: the shop is browsed as always. This picks the message for the page's language out of such an answer, or
// null for any other failure - so the one place every write goes through (src/Context/api.jsx) can say it, once,
// whatever asked. Nothing here asks core anything: the shop learns the mode from the refusal itself.

export const TESTING_MODE_CODE = 'testing_mode'

/**
 * The words to show for an answer's status and body, or null when it is not a Testing Mode refusal. For the few forms
 * that post with fetch (the two review forms): `testingModeWords(res.status, await res.json().catch(() => null), lang)`.
 */
export function testingModeWords(status, data, lang) {
  if (status !== 503 || !data || data.code !== TESTING_MODE_CODE) return null
  const words = data.messages && typeof data.messages === 'object' ? data.messages : {}
  const own = typeof words[lang === 'ar' ? 'ar' : 'en'] === 'string' ? words[lang === 'ar' ? 'ar' : 'en'] : ''
  const any = typeof data.message === 'string' ? data.message : ''
  return own || any || (lang === 'ar' ? 'نُحدّث المتجر الآن. حاول بعد قليل.' : 'We are updating the shop. Please try again shortly.')
}

/** the same for a failed request of the shared client (an axios error) */
export function testingModeMessage(error, lang) {
  const res = error?.response
  return res ? testingModeWords(res.status, res.data, lang) : null
}
