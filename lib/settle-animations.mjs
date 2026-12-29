// Runs in the page. Wait for finite motion, without letting a paused or
// long-running animation hold up the measurement indefinitely.
export async function settleAnimations({ freeze = false } = {}) {
  await document.fonts.ready;
  await new Promise(requestAnimationFrame);
  const animations = document.getAnimations();
  const pending = animations.filter((animation) => Number.isFinite(animation.effect?.getComputedTiming().endTime));
  let timer;
  try {
    await Promise.race([
      new Promise((resolve) => { timer = setTimeout(resolve, 5_000); }),
      Promise.all(pending.map((animation) => animation.finished.catch(() => {}))),
    ]);
  } finally { clearTimeout(timer); }
  if (freeze) {
    for (const animation of document.getAnimations()) {
      if (animation.playState === 'running') animation.pause();
    }
    await new Promise(requestAnimationFrame);
    return [...new Set([...animations, ...document.getAnimations()].map((animation) => animation.effect?.target).filter(Boolean))];
  }
}
