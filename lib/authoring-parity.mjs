import { randomUUID } from 'node:crypto';
import { readFileSync } from 'node:fs';

// Structural parity is deliberately independent of post text and image content.
export const AUTHORING_LANDMARKS = ['title', 'date', 'author', 'terms', 'sidebar', 'related', 'comments', 'contentLeft', 'contentWidth'];

// Archives list as many items as the term holds, so per-item landmarks
// (one date per listed post) compare by presence there, not by count.
export const ARCHIVE_ITEM_LANDMARKS = ['date', 'author', 'terms'];

export function compareAuthoringLandmarks(imported, newPost, { presence = [] } = {}) {
  const differences = AUTHORING_LANDMARKS.filter((key) => {
    const clamp = value => (presence.includes(key) && Number.isInteger(value) ? Math.min(value, 1) : value);
    const a = clamp(imported?.[key]);
    const b = clamp(newPost?.[key]);
    if (key === 'contentLeft' || key === 'contentWidth') return (a ?? null) === null && (b ?? null) === null ? false : !Number.isFinite(a) || !Number.isFinite(b) || Math.abs(a - b) > 4;
    return !Number.isInteger(a) || !Number.isInteger(b) || a < 0 || b < 0 || a !== b;
  });
  return { pass: differences.length === 0, differences };
}

export function authoringParityPasses(evidence) {
  return Array.isArray(evidence) && evidence.length > 0 && new Set(evidence.map(row => row?.cluster)).size === evidence.length && evidence.every(row =>
    typeof row?.cluster === 'string' && row.cluster.length > 0 && row.sibling &&
    typeof row.sibling_template === 'string' && row.sibling_template.length > 0 &&
    typeof row.probe_template === 'string' && row.probe_template.length > 0 &&
    row.pass === true && compareAuthoringLandmarks(row.landmarks?.imported, row.landmarks?.new_post, { presence: row.cluster.startsWith('taxonomy:') ? ARCHIVE_ITEM_LANDMARKS : [] }).pass);
}

// Executed in the frontend, not in the editor. Do not count global header/footer
// widgets as a sidebar or related query. Count regions, not their descendants.
export function authoringLandmarks(title) {
  const visible = el => el.getBoundingClientRect().width > 0 && el.getBoundingClientRect().height > 0 && getComputedStyle(el).visibility !== 'hidden' && getComputedStyle(el).display !== 'none';
  const main = document.querySelector('main, [role="main"]') || document.querySelector('.wp-site-blocks') || document.body;
  const outsideChrome = el => !el.closest('header, footer, [role="banner"], [role="contentinfo"]');
  const elements = selector => [...main.querySelectorAll(selector)].filter(el => visible(el) && (selector !== '.wp-block-query' || outsideChrome(el)));
  const regions = selector => elements(selector).filter(el => !el.parentElement.closest(selector) || !main.contains(el.parentElement.closest(selector))).length;
  // A query lists as many entries as it finds, so its per-entry landmarks
  // (one date per card) count once: the page's own, plus whether listed
  // entries show one.
  const entryRegions = selector => {
    const all = elements(selector).filter(el => !el.parentElement.closest(selector) || !main.contains(el.parentElement.closest(selector)));
    const listed = all.filter(el => el.closest('.wp-block-query'));
    return all.length - listed.length + (listed.length > 0 ? 1 : 0);
  };
  // The column is where body text renders. Themes may unwrap post content,
  // so measure the widest body paragraph (bylines and labels are narrower)
  // rather than a wrapper class.
  const body = [...main.querySelectorAll('p')].filter(el => visible(el) && outsideChrome(el) && !el.closest('aside, [role="complementary"], .wp-block-query, .wp-block-comments, form') && el.textContent.trim())
    .sort((a, b) => b.getBoundingClientRect().width - a.getBoundingClientRect().width)[0];
  const content = document.body.matches('.archive') ? main.querySelector('.wp-block-query') : body || main.querySelector('.wp-block-post-content, .entry-content');
  const rect = content && visible(content) ? content.getBoundingClientRect() : null;
  return {
    title: elements('h1, h2').filter(el => el.textContent.trim() === title).length,
    date: entryRegions('.wp-block-post-date, time'),
    author: entryRegions('.wp-block-post-author, .wp-block-post-author-name, [rel="author"]'),
    terms: entryRegions('.wp-block-post-terms, .cat-links, .tags-links'),
    sidebar: regions('aside, [role="complementary"], [class*="sidebar"]'),
    related: regions('.wp-block-query'),
    comments: regions('.wp-block-comments, .wp-block-post-comments-form, #comments'),
    contentLeft: rect ? rect.left : null,
    contentWidth: rect ? rect.width : null,
  };
}

// One browser-side orchestration serves both Codebox and the local import loop.
async function runAuthoringParity(endpoint, readLandmarks, compare, archivePresence) {
  const rpc = async (operation, sibling, evidence) => {
    const response = await fetch(endpoint, { method: 'POST', body: JSON.stringify({ operation, sibling, evidence }) });
    if (!response.ok) throw new Error(`Authoring parity endpoint failed: ${response.status}`);
    return response.json();
  };
  const frame = document.createElement('iframe');
  frame.style.cssText = 'width:1440px;height:900px;border:0;position:absolute;left:0;top:0';
  document.body.append(frame);
  const navigate = async item => {
    await new Promise((resolve, reject) => {
      const timer = setTimeout(() => reject(new Error(`Authoring parity navigation timed out: ${item.url}`)), 120000);
      frame.onload = () => { clearTimeout(timer); resolve(); };
      frame.src = item.url;
    });
    const win = frame.contentWindow;
    const observed = win.document.querySelector('meta[name="ssi-authoring-template"]');
    if (!observed?.content) throw new Error(`No served template for ${item.url}`);
    return { win, template: observed.content, frontPageId: observed.dataset.frontPageId };
  };
  const measure = async ({ win }, title) => {
    await win.document.fonts.ready;
    await new Promise(resolve => win.requestAnimationFrame(() => win.requestAnimationFrame(resolve)));
    return win.eval(`(${readLandmarks.toString()})(${JSON.stringify(title)})`);
  };
  const evidence = [];
  const clusters = new Set();
  let excluded = 0;
  try {
    const siblings = await rpc('list');
    const candidates = [...siblings.posts, ...siblings.terms];
    // An empty inventory is not evidence that a published route is out of scope.
    if (!candidates.length) throw new Error('No published authoring baseline');
    for (const sibling of candidates) {
      const imported = await navigate(sibling);
      // A newly authored page cannot enter WordPress's static front-page lifecycle.
      // Exclude the actual page, not other routes that use the same template.
      if (imported.frontPageId !== undefined) {
        if (sibling.taxonomy || sibling.type !== 'page' || imported.frontPageId !== String(sibling.id)) {
          throw new Error(`Unexpected static front page for ${sibling.url}`);
        }
        excluded++;
        continue;
      }
      const baseline = await measure(imported, sibling.title);
      const cluster = `${sibling.taxonomy ? `taxonomy:${sibling.taxonomy}` : sibling.type} × ${imported.template}`;
      if (clusters.has(cluster)) continue;
      clusters.add(cluster);
      try {
        const probe = await rpc('create', sibling);
        const authored = await navigate(probe);
        if (authored.frontPageId !== undefined) throw new Error(`Unexpected static front page for ${probe.url}`);
        const landmarks = { imported: baseline, new_post: await measure(authored, probe.title) };
        evidence.push({ cluster, sibling: sibling.url, sibling_template: imported.template, probe_template: authored.template, landmarks,
          ...compare(landmarks.imported, landmarks.new_post, { presence: sibling.taxonomy ? archivePresence : [] }) });
      } finally { await rpc('clean'); }
    }
  } finally {
    frame.remove();
    await rpc('clean');
  }
  await rpc('record', undefined, evidence);
  return { compared: evidence.length, excluded };
}

const phpValue = value => `json_decode(base64_decode('${Buffer.from(JSON.stringify(value)).toString('base64')}'), true)`;

export function authoringParityRuntime(token = randomUUID().replaceAll('-', ''), fixtureId = null) {
  if (!/^[a-f0-9]{32}$/.test(token)) throw new Error('Invalid authoring parity token');
  const name = `ssi-authoring-${token}.php`;
  const cleanup = `function ssi_authoring_cleanup() {
    foreach (get_posts(['post_type'=>get_post_types(),'post_status'=>array_keys(get_post_stati()),'numberposts'=>-1,'meta_key'=>'_ssi_authoring_probe','meta_value'=>'${token}']) as $post) { wp_delete_post($post->ID, true); }
    foreach (get_option('ssi_authoring_terms_${token}', []) as $term) { wp_delete_term($term[0], $term[1]); }
    delete_option('ssi_authoring_terms_${token}');
  }`;
  const observer = `<?php
${cleanup}
add_filter('template_include', function($path) {
  add_action('wp_head', function() use ($path) {
    global $_wp_current_template_id;
    $front_page = is_front_page() && is_page() ? ' data-front-page-id="' . esc_attr((string) get_queried_object_id()) . '"' : '';
    echo '<meta name="ssi-authoring-template" content="' . esc_attr($_wp_current_template_id ?: basename($path)) . '"' . $front_page . '>';
  });
  return $path;
}, PHP_INT_MAX);
`;
  const endpoint = readFileSync(new URL('./authoring-parity-runtime.php', import.meta.url), 'utf8').replaceAll('SSI_AUTHORING_TOKEN', token);
  return {
    path: `/${name}?token=${token}`,
    stage: `delete_option('ssi_authoring_evidence_${token}'); wp_mkdir_p(WPMU_PLUGIN_DIR); if (false === file_put_contents(WPMU_PLUGIN_DIR . '/${name}', ${phpValue(observer)}) || false === file_put_contents(ABSPATH . '${name}', ${phpValue(endpoint)})) { throw new Exception('Cannot stage authoring parity'); } echo wp_json_encode(['url'=>site_url('/${name}?token=${token}')]);`,
    cleanup: `echo wp_json_encode(['fixture_id'=>${phpValue(fixtureId)},'authoring_parity_evidence'=>get_option('ssi_authoring_evidence_${token}', null)]); delete_option('ssi_authoring_evidence_${token}'); if (!function_exists('ssi_authoring_cleanup')) { ${cleanup} } ssi_authoring_cleanup(); foreach ([ABSPATH . '${name}', WPMU_PLUGIN_DIR . '/${name}'] as $file) { if (is_file($file) && !unlink($file)) { throw new Exception('Cannot remove authoring parity file'); } }`,
  };
}

export function authoringParityExpression(endpoint) {
  return `(async () => { const AUTHORING_LANDMARKS = ${JSON.stringify(AUTHORING_LANDMARKS)}; return (${runAuthoringParity.toString()})(${JSON.stringify(endpoint)}, ${authoringLandmarks.toString()}, ${compareAuthoringLandmarks.toString()}, ${JSON.stringify(ARCHIVE_ITEM_LANDMARKS)}); })()`;
}

export async function collectAuthoringParity({ wp, browser }) {
  const runtime = authoringParityRuntime();
  let page;
  let evidence;
  let observed;
  try {
    const { url } = JSON.parse(wp('eval', runtime.stage));
    page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    await page.goto(url, { waitUntil: 'load', timeout: 120000 });
    observed = await page.evaluate(authoringParityExpression(url));
  } finally {
    try { await page?.close(); } finally {
      evidence = JSON.parse(wp('eval', runtime.cleanup)).authoring_parity_evidence;
    }
  }
  if (!Array.isArray(evidence)) {
    throw new Error('Missing recorded authoring parity evidence');
  }
  if (evidence.length !== observed?.compared) {
    throw new Error('Inconsistent recorded authoring parity evidence');
  }
  if (evidence.length) return { status: 'measured', evidence };
  if (Number.isInteger(observed.excluded) && observed.excluded > 0) {
    return { status: 'not_applicable', evidence };
  }
  throw new Error('No observed authoring baselines or exclusions');
}
