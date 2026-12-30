import { TRAP_ID } from '../../lib/pickupForm'

// The hidden field of a pickup (2026-12-29): out of sight, out of the tab order and out of a screen reader's way, so only
// a program filling every field it finds fills it. Taken out of the flow, so it moves nothing. A TWIN.
const AWAY = { position: 'absolute', width: 1, height: 1, overflow: 'hidden', clipPath: 'inset(50%)', whiteSpace: 'nowrap' }

export default function PickupTrap() {
  return (
    <div style={AWAY} aria-hidden="true">
      <label htmlFor={TRAP_ID}>Website</label>
      <input id={TRAP_ID} name="website" type="text" tabIndex={-1} autoComplete="off" defaultValue="" data-1p-ignore="" data-lpignore="true" data-bwignore="" />
    </div>
  )
}
