// How long a check waits for a page of the imported site to load, front end or
// wp-admin. One budget for every page.goto: on a loaded host a page outlasted
// Playwright's 30 s default and left its whole check unmeasured. It only bounds
// the wait and judges nothing: a page that never loads is still unmeasured.
export const NAVIGATION_TIMEOUT_MS = 120_000;
