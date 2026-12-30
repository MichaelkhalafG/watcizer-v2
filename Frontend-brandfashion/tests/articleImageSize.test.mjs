// W3 (29 Dec 2026): a photo inside an article keeps its room before it loads, so the words under it do not jump. A TWIN.
import { describe, expect, it } from 'vitest'
import { createElement } from 'react'
import { renderToStaticMarkup } from 'react-dom/server'
import { MarkdownBody } from '../src/lib/markdown.js'

const text = 'Before\n\n![A watch](/Uploads_Images/product/a.webp)\n\nAfter'
const html = (props) => renderToStaticMarkup(createElement(MarkdownBody, { text, assetBase: 'https://shop.test', ...props }))

describe('the photos of an article', () => {
  it('carry the size core knows', () => {
    const out = html({ imageSizes: { '/Uploads_Images/product/a.webp': [800, 600] } })
    expect(out).toContain('width="800"')
    expect(out).toContain('height="600"')
  })
  it('keep a square when core has no size for one', () => {
    const out = html({ imageSizes: {} })
    expect(out).toContain('width="1200"')
    expect(out).toContain('height="1200"')
  })
  it('are written as before where no sizes are given (the preview, a listing intro)', () => {
    const out = html({})
    expect(out).toContain('<img')
    expect(out).not.toContain('width=')
  })
})
