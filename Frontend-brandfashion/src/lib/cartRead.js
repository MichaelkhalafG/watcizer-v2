// HOW THE READ OF THE SERVER'S CART WENT (29 Dec 2026). A TWIN. Display only: the checkout used to say "Your cart is
// empty" while the cart was still loading, and when it could not be loaded at all. An empty copy means an empty cart only
// after core has answered once in this tab; a later read that fails takes nothing back.
export const CART_LOADING = 'loading'
export const CART_READ = 'read'
export const CART_FAILED = 'failed'

export const readStarted = (read) => (read === CART_FAILED ? CART_LOADING : read)
export const readFailed = (read) => (read === CART_READ ? CART_READ : CART_FAILED)

// what the checkout draws: lines on hand always win - the form never waits and never goes away for a read. `placed`: the order
// went through and its confirmation page is opening; the cart is empty by then, and "Your cart is empty" flashed in between
export const checkoutView = (lines, read, placed = false) => (lines > 0 ? 'form' : placed ? 'placed' : read === CART_READ ? 'empty' : read === CART_FAILED ? 'failed' : 'loading')
