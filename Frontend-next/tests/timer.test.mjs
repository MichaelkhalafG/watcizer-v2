import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import { timerCell, timerView } from '../src/lib/campaign.js'

// B5 (Michael, 6 Dec 2026): THE ONE TIMER FORMATTER. A TWIN. Days and hours over 48 h, HH:MM:SS below, urgent under one
// hour, a screen-reader text that changes once a minute, and every countdown of the shop drawing it.
const H = 3600e3
const at = (h, m = 0, s = 0) => h * H + m * 60e3 + s * 1e3

describe('the timer', () => {
  it('shows days and hours when more than 48 hours are left, never seconds', () => {
    const v = timerView(at(25 * 24 + 3, 14, 59), 'en')
    expect(v).toMatchObject({ mode: 'days', cells: '25d 03h', urgent: false, spoken: 'Ends in 25 days and 3 hours' })
    expect(v.boxes).toEqual([['25', 'days'], ['03', 'hrs']])
    expect(timerView(at(25 * 24 + 3), 'ar')).toMatchObject({ cells: '25ي 03س', spoken: 'ينتهي خلال 25 يوم و3 ساعة' })
    // one second over 48 h is still days; 48 h itself is the clock
    expect(timerView(at(48, 0, 1)).mode).toBe('days')
    expect(timerView(at(48)).cells).toBe('48:00:00')
  })

  it('shows HH:MM:SS from 48 hours down, the days carried into the hours', () => {
    expect(timerView(at(47, 59, 59), 'en')).toMatchObject({ mode: 'clock', cells: '47:59:59', urgent: false, spoken: 'Ends in 47 hours and 59 minutes' })
    expect(timerView(at(47, 59, 59), 'ar').spoken).toBe('ينتهي خلال 47 ساعة و59 دقيقة')
    expect(timerView(at(47, 59, 59)).boxes).toEqual([['47', 'hrs'], ['59', 'min'], ['59', 'sec']])
  })

  it('is urgent in the last hour, and says minutes only', () => {
    expect(timerView(at(0, 59, 59), 'en')).toMatchObject({ cells: '00:59:59', urgent: true, spoken: 'Ends in 59 minutes' })
    expect(timerView(at(0, 0, 20), 'ar')).toMatchObject({ urgent: true, spoken: 'ينتهي خلال 1 دقيقة' })
    expect(timerView(at(1)).urgent).toBe(false)
  })

  it('says ended at zero or below, in both languages', () => {
    expect(timerView(0, 'en')).toMatchObject({ mode: 'ended', cells: '00:00:00', boxes: [], spoken: 'Ended' })
    expect(timerView(-5000, 'ar').spoken).toBe('انتهى')
    expect(timerView(NaN).mode).toBe('ended')
  })

  it('keeps the spoken text still within a minute, and the width still within a mode', () => {
    const a = timerView(at(5, 10, 59)), b = timerView(at(5, 10, 1))
    expect(a.spoken).toBe(b.spoken)
    expect(timerView(at(9, 59, 59)).cells.length).toBe(timerView(at(10)).cells.length)
    expect(['4', ':', ' ', 'd', 'ي'].map(timerCell)).toEqual(['d', 's', 's', 'u', 'u'])
  })

  it('is the only formatter the countdowns draw', () => {
    const read = (p) => readFileSync(new URL('../' + p, import.meta.url), 'utf8')
    for (const p of ['src/Components/Promo/Countdown.jsx', 'src/Components/Promo/OfferStrip.jsx']) {
      const src = read(p)
      expect(src, p).toContain('timerView(')
      expect(src, p).not.toMatch(/clockText|countdownText|countdownParts/)
    }
  })
})
