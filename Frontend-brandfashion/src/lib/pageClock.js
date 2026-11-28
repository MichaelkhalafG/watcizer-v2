// the time a page is rendered at, for RenderClock (src/lib/renderClock.jsx) - read by the root layout, a server
// component; a function, so the render itself calls no clock
export const renderedAt = () => Date.now()
