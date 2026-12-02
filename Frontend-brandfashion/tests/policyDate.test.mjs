import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

// The privacy policy's and the terms' "Last updated" date (2 Dec, Michael: one constant, changed in one place). A TWIN.
// Each shop is its own app, so each has the constant once, in its own src/content/trustPages.js (split); this test
// reads both shops' lines and fails while they differ, so a date changed in one shop only cannot be pushed unnoticed.

const repo = join(dirname(fileURLToPath(import.meta.url)), '..', '..')
const dateOf = (app) => {
  const text = readFileSync(join(repo, app, 'src', 'content', 'trustPages.js'), 'utf8')
  const all = [...text.matchAll(/^export const TRUST_UPDATED = '([^']*)'/gm)].map((m) => m[1])
  expect(all, `${app}: TRUST_UPDATED once`).toHaveLength(1)
  return all[0]
}

describe('the policy pages\' "Last updated" date', () => {
  it('is a real day, written YYYY-MM-DD', () => {
    const day = dateOf('Frontend-next')
    expect(day).toMatch(/^\d{4}-\d{2}-\d{2}$/)
    expect(new Date(`${day}T00:00:00Z`).toISOString().slice(0, 10)).toBe(day)
  })

  it('is the same day in both shops', () => {
    expect(dateOf('Frontend-brandfashion')).toBe(dateOf('Frontend-next'))
  })
})
