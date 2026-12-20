// The site paths of a front end's image srcs, for the saved-image Replace
// check to find the replacement in. An <img> with no src (src is ''), a dead
// blob: or data: src, or an unparseable one has no site path and cannot be
// the replaced image: skip it rather than crash the check on an unrelated
// image.
export const frontendImagePaths = (srcs, base) => srcs.flatMap((src) => {
  if (!src) return [];
  try {
    const url = new URL(src, base);
    return /^https?:$/.test(url.protocol) ? [url.pathname] : [];
  } catch { return []; }
});
