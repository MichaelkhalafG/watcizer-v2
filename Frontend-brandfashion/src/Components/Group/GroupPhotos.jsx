import { smallPhotos } from '../../lib/productGroup'
import { pictureSources, optimized } from '../../utils/picture'
import './group.css'

// A group card's row of small photos, one per colour, then "+N" (2 Jan 2027). A TWIN. Not a choice: the whole card is
// one link to the group, and its words say the colours.
const SHOWN = 4

export default function GroupPhotos({ group, lang = 'en' }) {
  const all = smallPhotos(group, lang)
  if (!all.length) return null
  return (
    <span className="pg-photos" aria-hidden="true">
      {all.slice(0, SHOWN).map((p) => {
        const s = pictureSources(p.image.srcset, 200)
        return (
          <picture key={p.key}>
            {s.avif ? <source type="image/avif" srcSet={s.avif} sizes="28px" /> : null}
            {s.webp ? <source type="image/webp" srcSet={s.webp} sizes="28px" /> : null}
            <img src={s.avif || s.webp ? p.image.src : optimized(p.image.src)} alt="" width="28" height="28" loading="lazy" decoding="async" />
          </picture>
        )
      })}
      {all.length > SHOWN ? <span className="pg-photos__more">+{all.length - SHOWN}</span> : null}
    </span>
  )
}
