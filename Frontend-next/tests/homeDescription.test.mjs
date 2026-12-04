import { readFileSync } from 'node:fs'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

// THE HOME'S DESCRIPTIONS FIT (2026-12-04). A TWIN. Search engines cut a description past about 155 characters and
// call one under 120 short (Bing's report); both languages of the home stay inside that range.
const root = join(dirname(fileURLToPath(import.meta.url)), '..')

describe("the home's meta descriptions", () => {
  it('are between 120 and 155 characters, in English and in Arabic', () => {
    const src = readFileSync(join(root, 'app', '[lang]', '(main)', 'page.jsx'), 'utf8')
    const found = [...src.matchAll(/description:\s*\r?\n\s*'([^']+)'/g)].map((m) => m[1])
    expect(found.length).toBe(2)
    for (const text of found) {
      expect([...text].length).toBeGreaterThanOrEqual(120)
      expect([...text].length).toBeLessThanOrEqual(155)
    }
  })
})
