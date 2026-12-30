import axios from 'axios'
import { API_BASE, PUBLIC_API_KEY } from './env'

// SERVER-SIDE axios for SSR prefetch. Talks to the internal Laravel origin with
// only the public Api-Code header — NO JWT / guest token (there is no session on
// the server). Falls back to the public API base if LARAVEL_ORIGIN is unset.
const ORIGIN = process.env.LARAVEL_ORIGIN || ''
const baseURL = ORIGIN ? `${ORIGIN.replace(/\/$/, '')}/api` : API_BASE

// A timeout, so a core that hangs becomes a FAILURE (retried, then the last good copy or the error
// page — see coreRead.js) instead of a page render that never finishes (2026-09-30).
//
// 15 seconds since 2026-12-04 (it was 5). A core that is SLOW for a few seconds is not a core that is down: in the local
// load, core answered in 5 to 12 seconds for about ten seconds around each catalog:warm run, both attempts of a page
// that had no copy here timed out, and the visitor got the error page - 17 to 35 pages in that minute. With 15 seconds
// the first attempt is answered, late, and nothing is asked twice (a retry adds load exactly when core has none to
// spare). What it costs: when core is really down, a page with no last good copy shows the error after 15 seconds at
// most (a timed-out read is not asked again, W2, 29 Dec 2026).
export const SERVER_TIMEOUT_MS = 15000
const serverHttp = axios.create({ baseURL, timeout: SERVER_TIMEOUT_MS })

// The server's own rate limit at core (2026-09-30, option b): a SECRET from the server's environment
// only. Not NEXT_PUBLIC_, so Next never inlines it into a browser bundle, and this module is imported
// only by server code (serverCatalog.js, serverBlogs.js). Unset = no header = the per-IP limit.
const SERVER_KEY = process.env.STOREFRONT_SERVER_KEY || ''

serverHttp.interceptors.request.use((config) => {
  config.headers['Api-Code'] = PUBLIC_API_KEY
  if (SERVER_KEY) config.headers['X-Storefront-Server-Key'] = SERVER_KEY
  return config
})

// whether this server HAS the key (2026-11-14, the 404 monitor reports only then) — the key itself stays in this file
export const HAS_SERVER_KEY = SERVER_KEY !== ''

export default serverHttp
