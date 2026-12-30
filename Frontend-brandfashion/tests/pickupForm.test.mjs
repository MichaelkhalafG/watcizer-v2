import { afterEach, beforeEach, expect, it, vi } from 'vitest'

// The pickup checks' fields and Meta's browser ids (2026-12-29, src/lib/pickupForm.js and src/lib/metaIds.js). A TWIN.

const get = vi.fn()
vi.mock('../src/Context/api', () => ({ default: { get: (...a) => get(...a) } }))

let jar
let trap
const store = new Map()

beforeEach(() => {
  vi.resetModules()
  get.mockReset()
  jar = {}
  trap = ''
  store.clear()
  vi.stubGlobal('window', {
    location: { search: '', protocol: 'https:' },
    crypto: { randomUUID: () => '0b9a6f0e-1111-4222-8333-444455556666' },
    localStorage: { getItem: (k) => store.get(k) ?? null, setItem: (k, v) => store.set(k, String(v)) },
  })
  vi.stubGlobal('document', {
    get cookie() {
      return Object.entries(jar).map(([k, v]) => `${k}=${v}`).join('; ')
    },
    set cookie(line) {
      const [pair] = line.split('; ')
      jar[pair.split('=')[0]] = pair.slice(pair.indexOf('=') + 1)
    },
    getElementById: () => ({ value: trap }),
  })
})

afterEach(() => {
  vi.unstubAllGlobals()
  vi.useRealTimers()
  delete process.env.NEXT_PUBLIC_META_PIXEL_ID
})

it('sends core\'s own stamp and one device id that stays the same, and writes no cookie before a pickup is placed', async () => {
  get.mockResolvedValue({ data: { data: { enabled: true, stamp: '1766923200.abc' } } })
  const { openPickupForm, pickupFormFields } = await import('../src/lib/pickupForm.js')
  await openPickupForm()
  expect(jar).toEqual({})
  expect(get.mock.calls[0][1].params.t).toBeGreaterThan(0)
  const first = pickupFormFields()
  expect(first).toEqual({ pickup_stamp: '1766923200.abc', device: '0b9a6f0e-1111-4222-8333-444455556666' })
  window.crypto.randomUUID = () => 'another-random-id-0000'
  expect(pickupFormFields().device).toBe(first.device)
})

it('still sends the order\'s fields when the stamp could not be read, and the hidden field only when it is filled', async () => {
  get.mockRejectedValue(new Error('down'))
  const { openPickupForm, pickupFormFields } = await import('../src/lib/pickupForm.js')
  await openPickupForm()
  expect(Object.keys(pickupFormFields())).toEqual(['device'])
  trap = 'https://spam.example'
  expect(pickupFormFields().website).toBe('https://spam.example')
})

const meta = async (pixel = '123456789012345') => {
  process.env.NEXT_PUBLIC_META_PIXEL_ID = pixel
  return import('../src/lib/metaIds.js')
}

it('sends the pixel\'s own two cookies as they are', async () => {
  jar = { _fbp: 'fb.1.1766923200000.1098115397', _fbc: 'fb.1.1766923200000.AbCdEf_123-x' }
  const { metaIdFields } = await meta()
  expect(metaIdFields()).toEqual({ fbp: 'fb.1.1766923200000.1098115397', fbc: 'fb.1.1766923200000.AbCdEf_123-x' })
})

it('builds the click id from the landing address when the cookie is missing, with the time of the click, for 90 days', async () => {
  vi.useFakeTimers()
  vi.setSystemTime(new Date('2026-12-29T10:00:00Z'))
  const clicked = Date.now()
  window.location.search = '?utm_source=fb&fbclid=IwAR0abc_DEF-123'
  const { rememberMetaClick, metaIdFields } = await meta()
  rememberMetaClick()
  vi.setSystemTime(new Date('2026-12-30T10:00:00Z'))
  rememberMetaClick() // the same click on a reload keeps its first time
  expect(metaIdFields()).toEqual({ fbc: `fb.1.${clicked}.IwAR0abc_DEF-123` })
  jar = { _fbc: 'fb.1.1766923200000.PixelsOwn_1' }
  expect(metaIdFields().fbc).toBe('fb.1.1766923200000.PixelsOwn_1')
  jar = {}
  vi.setSystemTime(new Date('2027-03-30T10:00:01Z'))
  expect(metaIdFields()).toEqual({})
})

it('sends nothing for a value that is not Meta\'s, or on a shop without a pixel', async () => {
  jar = { _fbp: '<script>', _fbc: 'x' }
  window.location.search = '?fbclid=%3Cscript%3E'
  const a = await meta()
  a.rememberMetaClick()
  expect(a.metaIdFields()).toEqual({})
  vi.resetModules()
  jar = { _fbp: 'fb.1.1766923200000.1098115397' }
  const b = await meta('')
  expect(b.metaIdFields()).toEqual({})
})
