import { createHash } from 'node:crypto'
import FINGERPRINTS from '../data/oldPictures'

// IS THIS OLD WORDPRESS PICTURE ONE WE KNOW? (29 Dec 2026, Michael's B3.) Search engines still ask for some 14,000 pictures
// of the old shop that have no new address. Each ask went to core and its database to learn that. The 23,000 that DO have
// one (followed 49,000 times) are a fixed list, so the shop carries its fingerprints: a picture that is not on it is 410
// Gone at once, without core, and only a picture that is on it is looked up as before.
//
// A copy WordPress made of a picture (photo-300x300.jpg, photo-scaled.jpg, photo-e1712345678.jpg, photo.jpg.webp) goes where
// its original goes (core's OldImages), so what is compared is the picture's name without those endings and extension.
export function pictureStem(path) {
  return path
    .trim()
    .replace(/\/+$/, '')
    .toLowerCase()
    .replace(/\.(jpe?g|png|gif)\.webp$/, '.$1')
    .replace(/\.[a-z0-9]{2,5}$/, '')
    .replace(/(?:-\d{1,5}x\d{1,5}|-scaled|-e\d{9,13})+$/, '')
}

const SIZE = 5
const list = Buffer.from(FINGERPRINTS, 'base64')

/** false = certainly not in the map; true = ask core. An address that cannot be read is asked. */
export function knownOldPicture(pathname) {
  let path
  try {
    path = decodeURIComponent(pathname)
  } catch {
    return true
  }
  const want = createHash('sha1').update(pictureStem(path)).digest().subarray(0, SIZE)
  let low = 0
  let high = list.length / SIZE - 1
  while (low <= high) {
    const mid = (low + high) >> 1
    const order = list.compare(want, 0, SIZE, mid * SIZE, mid * SIZE + SIZE)
    if (order === 0) return true
    if (order < 0) low = mid + 1
    else high = mid - 1
  }
  return false
}
