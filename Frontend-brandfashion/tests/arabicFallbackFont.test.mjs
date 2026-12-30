import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'

// The stand-in for the Arabic letters while El Messiri loads (29 Dec 2026). A TWIN. Without its own width the Arabic lines
// broke onto more rows when the font arrived and moved the page.
const css = readFileSync(new URL('../app/globals.css', import.meta.url), 'utf8').replace(/\r\n/g, '\n')
const faces = [...css.matchAll(/@font-face \{([^}]*)\}/g)].map((m) => m[1])

describe('the stand-ins for Android, which has no Arial', () => {
  const of = (name) => faces.filter((f) => f.includes(`'El Messiri ${name} Fallback'`))
  it('has a regular and a bold face for each font, from the device only (nothing is downloaded)', () => {
    for (const name of ['Naskh', 'Sans Arabic', 'Roboto']) {
      expect(of(name).map((f) => f.match(/font-weight: ([\d ]+);/)[1]), name).toEqual(['400 500', '600 700'])
      expect(of(name).every((f) => /src: local\(/.test(f) && !/url\(/.test(f)), name).toBe(true)
    }
  })
  it('gives Roboto no Arabic letters and the two Noto fonts nothing else', () => {
    expect(of('Roboto').some((f) => f.includes('unicode-range'))).toBe(false)
    expect([...of('Naskh'), ...of('Sans Arabic')].every((f) => /unicode-range: U\+0600-06FF/.test(f))).toBe(true)
  })
  it('keeps the line height of the real font at every width', () => {
    for (const f of [...of('Naskh'), ...of('Sans Arabic'), ...of('Roboto')]) {
      const n = (k) => Number(f.match(new RegExp(`${k}: ([\\d.]+)%`))[1])
      expect((n('ascent-override') * n('size-adjust')) / 100).toBeCloseTo(101.9, 0)
      expect((n('descent-override') * n('size-adjust')) / 100).toBeCloseTo(54.4, 0)
    }
  })
})

describe('the Arabic stand-in font', () => {
  const arabic = faces.filter((f) => f.includes("'El Messiri Arabic Fallback'"))
  it('has a regular and a bold face, for the Arabic letters only', () => {
    expect(arabic).toHaveLength(2)
    expect(arabic.every((f) => /unicode-range: U\+0600-06FF/.test(f) && !/U\+0000/.test(f))).toBe(true)
    expect(arabic.map((f) => f.match(/font-weight: ([\d ]+);/)[1])).toEqual(['400 500', '600 700'])
  })
  it('keeps the line height of the real font (101.9% and 54.4%) at its own width', () => {
    for (const f of arabic) {
      const n = (k) => Number(f.match(new RegExp(`${k}: ([\\d.]+)%`))[1])
      expect((n('ascent-override') * n('size-adjust')) / 100).toBeCloseTo(101.9, 0)
      expect((n('descent-override') * n('size-adjust')) / 100).toBeCloseTo(54.4, 0)
    }
  })
  it('stands before the Latin stand-in, which is unchanged', () => {
    const stack = css.match(/--font-el-messiri: ([^;]*);/)[1].match(/'[^']+'/g)
    expect(stack).toEqual(["'El Messiri Arabic Fallback'", "'El Messiri Naskh Fallback'", "'El Messiri Sans Arabic Fallback'", "'El Messiri Fallback'", "'El Messiri Roboto Fallback'"])
    expect(faces.find((f) => f.includes("'El Messiri Fallback'"))).toMatch(/size-adjust: 95\.78%/)
  })
})
