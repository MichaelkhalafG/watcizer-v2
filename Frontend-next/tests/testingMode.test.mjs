import { describe, expect, it } from 'vitest'
import { testingModeMessage, testingModeWords, TESTING_MODE_CODE } from '../src/lib/testingMode'

/*
 * TESTING MODE, AS A SHOP SEES IT (2026-12-04). A TWIN.
 * Core's refusal of a write during an update: 503 + the code + both languages. Only that answer is a Testing Mode
 * refusal; every other failure keeps its own handling.
 */
const refusal = (data, status = 503) => ({ response: { status, data } })
const both = { ar: 'نُحدّث المتجر الآن لبضع دقائق.', en: 'We are updating the shop for a few minutes.' }

describe('a write refused in Testing Mode', () => {
  it('is told in the language of the page', () => {
    const error = refusal({ code: TESTING_MODE_CODE, message: both.en, messages: both })
    expect(testingModeMessage(error, 'ar')).toBe(both.ar)
    expect(testingModeMessage(error, 'en')).toBe(both.en)
  })

  it('falls back to the one message, then to its own words, never to nothing', () => {
    expect(testingModeMessage(refusal({ code: TESTING_MODE_CODE, message: both.en }), 'ar')).toBe(both.en)
    expect(testingModeMessage(refusal({ code: TESTING_MODE_CODE }), 'en')).toMatch(/updating the shop/)
    expect(testingModeMessage(refusal({ code: TESTING_MODE_CODE }), 'ar')).not.toBe('')
  })

  it('is nothing else: another 503, another code, a network failure', () => {
    expect(testingModeMessage(refusal({ message: 'Service Unavailable' }), 'en')).toBeNull()
    expect(testingModeMessage(refusal({ code: TESTING_MODE_CODE, messages: both }, 422), 'en')).toBeNull()
    expect(testingModeMessage(refusal({ code: 'payment_method_unavailable' }), 'en')).toBeNull()
    expect(testingModeMessage({ code: 'ECONNABORTED' }, 'en')).toBeNull()
    expect(testingModeMessage(null, 'en')).toBeNull()
  })

  it('reads the same out of a fetch answer (the review forms)', () => {
    expect(testingModeWords(503, { code: TESTING_MODE_CODE, messages: both }, 'ar')).toBe(both.ar)
    expect(testingModeWords(503, null, 'en')).toBeNull()
    expect(testingModeWords(429, { code: TESTING_MODE_CODE, messages: both }, 'en')).toBeNull()
  })
})
