// A baseline capture can preserve a focus ring around a text run even though
// it has no focus step to reproduce. Don't count that ring as an import defect
// when the text is unchanged and the raster difference is confined to the ring.
import fs from 'node:fs';
import path from 'node:path';
import { isDeepStrictEqual } from 'node:util';
import { PNG } from 'pngjs';
import pixelmatch from 'pixelmatch';

const regionPattern = /^pixel region (\d+),(\d+) (\d+)x(\d+) \(\d+ tiles?\)/;
const rectOf = (failure) => failure.match(regionPattern)?.slice(1).map(Number);
const color = ({ data, width }, x, y) => data.readUInt32BE((y * width + x) * 4);
const distance = (a, b) => Math.max(...[8, 16, 24].map((shift) => Math.abs(((a >>> shift) & 255) - ((b >>> shift) & 255))));

function rasters(capture, score) {
  const artifact = score.notes?.map((note) => /^pixel evidence → (.+[/\\]diff\.png)$/.exec(note)?.[1]).find(Boolean);
  if (!artifact) return null;
  try {
    const root = fs.realpathSync(path.join(capture, 'compare', 'materialization'));
    const read = (name) => {
      const file = fs.realpathSync(path.join(path.dirname(artifact), name));
      if (!file.startsWith(root + path.sep)) throw new Error('Compare raster is outside the current evaluation');
      const stat = fs.statSync(file);
      if (!stat.isFile() || stat.size > 32_000_000) throw new Error('Compare raster is not a bounded file');
      const bytes = fs.readFileSync(file);
      if (bytes.readUInt32BE(16) * bytes.readUInt32BE(20) > 32_000_000) throw new Error('Compare raster is too large');
      return PNG.sync.read(bytes);
    };
    const source = read('source.png'), copy = read('liberated.png');
    return source.width === copy.width ? { source, copy } : null;
  } catch { return null; }
}

// Require the contrasting inner and outer strokes of a focus halo, not just
// any rectangle. Sampling away from the corners allows for raster rounding.
function hasFrame(image, [left, top, right, bottom], padding) {
  const horizontal = (y) => [0.25, 0.5, 0.75].map((f) => color(image, Math.round(left + (right - left) * f), y));
  const vertical = (x) => [0.25, 0.5, 0.75].map((f) => color(image, x, Math.round(top + (bottom - top) * f)));
  const paints = (from, at) => Array.from({ length: 2 * padding + 1 }, (_, i) => at(from + i - padding))
    .filter(([a, b, c]) => a === b && b === c).map(([a]) => a);
  const edges = [paints(top, horizontal), paints(bottom, horizontal), paints(left, vertical), paints(right, vertical)];
  const paper = horizontal(top - padding - 1)[1];
  const shared = edges[0].filter((ink) => distance(ink, paper) > 8 && edges.every((edge) => edge.some((paint) => distance(ink, paint) <= 8)));
  return shared.some((a) => shared.some((b) => distance(a, b) > 96));
}

function onlyFrameDiff(source, copy, rect, frame, padding) {
  const [x, y, width, height] = rect;
  if (!width || !height || x + width > source.width || y + height > Math.min(source.height, copy.height) || width * height > 1_000_000) return false;
  const a = new PNG({ width, height }), b = new PNG({ width, height }), diff = new PNG({ width, height });
  PNG.bitblt(source, a, x, y, width, height, 0, 0);
  PNG.bitblt(copy, b, x, y, width, height, 0, 0);
  const changed = pixelmatch(a.data, b.data, diff.data, width, height, { diffMask: true });
  if (!changed) return false;
  const [left, top, right, bottom] = frame;
  for (let dy = 0; dy < height; dy++) for (let dx = 0; dx < width; dx++) {
    if (!diff.data[(dy * width + dx) * 4 + 3]) continue;
    const px = x + dx, py = y + dy;
    if (px < left - padding || px > right + padding || py < top - padding || py > bottom + padding) return false;
    if (px > left + padding && px < right - padding && py > top + padding && py < bottom - padding) return false;
  }
  return true;
}

export function withoutBaselineFocusPixels(capture, score) {
  const { source, liberated, failures } = score;
  if (score.state !== 'baseline' || !failures?.some((f) => regionPattern.test(f)) || !(source?.docWidth > 0) || source.docWidth !== liberated?.docWidth || source.docHeight !== liberated.docHeight) return score;
  const pair = rasters(capture, score);
  if (!pair) return score;
  const scale = pair.source.width / source.docWidth;
  if (!(scale >= 0.25 && scale <= 4)) return score;
  const padding = Math.ceil(5 * scale);
  const frames = (source.typography || []).flatMap((run) => {
    const { left, top, advance, lineHeight } = run;
    if (![left, top, advance, lineHeight].every(Number.isFinite) || advance < 4 * lineHeight || lineHeight <= 8 || !liberated.typography?.some((other) => isDeepStrictEqual(run, other))) return [];
    const frame = [left, top, left + advance, top + lineHeight].map((v) => Math.round(v * scale));
    const [x, y, r, b] = frame;
    if (x <= padding || y <= padding || r + padding >= pair.source.width || b + padding >= Math.min(pair.source.height, pair.copy.height)) return [];
    return [frame];
  });
  const kept = failures.filter((failure) => {
    const rect = rectOf(failure);
    return !rect || !frames.some((frame) => {
      const [x, y, w, h] = rect, [left, top, right, bottom] = frame;
      return x < right + padding && x + w > left - padding && y < bottom + padding && y + h > top - padding
        && hasFrame(pair.source, frame, padding) && !hasFrame(pair.copy, frame, padding)
        && onlyFrameDiff(pair.source, pair.copy, rect, frame, padding);
    });
  });
  return kept.length === failures.length ? score : {
    ...score,
    failures: kept,
    pass: kept.length === 0,
    notes: [...score.notes, `Excluded ${failures.length - kept.length} baseline pixel region(s): source-only focus halo around unchanged text`],
  };
}
