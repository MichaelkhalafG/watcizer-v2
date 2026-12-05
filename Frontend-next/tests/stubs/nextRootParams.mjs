// next/root-params OUTSIDE Next (vitest, 2026-12-05): in a build Next's compiler replaces the module with one function
// per root segment; a test runs no route, so asking for the segment throws - as unstable_rootParams() did here before
// Next 16 - and requestLang() answers English. vitest.config.mjs points next/root-params at this file.
export async function lang() {
  throw new Error('next/root-params: no route in a test (tests/stubs/nextRootParams.mjs)')
}
