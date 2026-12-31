// The live source of a site, shared by everything one evaluation asks of it.
// The site belongs to a customer and answers other visitors meanwhile: pages
// are opened one at a time, and once it answers that it is too busy it is left
// alone for the rest of the evaluation.

const REFUSED = 'live_source_refused';

export function liveSource(url) {
  let last = Promise.resolve(), refusal = null;
  const refused = () => Object.assign(new Error(`${REFUSED}_${refusal}`), { code: REFUSED });
  return {
    href: (route) => new URL(route, url).href,
    get refused() { return refusal !== null; },
    // Runs `visit(watch)` once every earlier visit has ended. `watch` has to be
    // given the visit's browser context before it loads anything.
    visit(work) {
      const turn = last.then(async () => {
        if (refusal !== null) throw refused();
        let stop;
        const stopped = new Promise((resolve, reject) => { stop = reject; });
        stopped.catch(() => {});
        const watch = (context) => context.on('response', (response) => {
          const status = response.status();
          // Another host's 503 says nothing about the source.
          if (status !== 429 && !(status === 503 && new URL(response.url()).host === new URL(url).host)) return;
          refusal ??= status;
          stop(refused());
          // Ends the visit's own requests as well.
          context.close().catch(() => {});
        });
        try { return await Promise.race([work(watch), stopped]); } catch (error) { throw refusal === null ? error : refused(); }
      });
      last = turn.catch(() => {});
      return turn;
    },
  };
}
