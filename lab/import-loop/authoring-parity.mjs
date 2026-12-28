#!/usr/bin/env node
import { chromium } from 'playwright';
import { collectAuthoringParity, notApplicable, withAuthoringProbe } from '../../lib/authoring-parity.mjs';
import { wordpressRunner } from './wordpress.mjs';
import { isEntry } from './entry.mjs';
import { listingNewPost } from './listing-new-post.mjs';

// Only an empty, successful collection can use this exemption. Verify the
// published inventory, not the number of capture routes or a failed probe.
export function frontPageOnly(site, wpCli) {
  const inventory = JSON.parse(wordpressRunner(site, wpCli)('eval', `
    $items = get_posts(['post_type'=>get_post_types(['public'=>true]),'post_status'=>'publish','numberposts'=>-1,'fields'=>'ids']);
    echo wp_json_encode(['pages'=>count($items),'front_page_only'=>count($items) === 1 && get_option('show_on_front') === 'page' && (int) get_option('page_on_front') === (int) $items[0] && get_post_type($items[0]) === 'page']);
  `));
  return inventory.front_page_only && inventory.pages === 1 ? { pages: 1 } : null;
}

export async function authoringParity(site, wpCli, routes) {
  if (routes?.length === 0) return [];
  const browser = await chromium.launch();
  try { return await collectAuthoringParity({ wp: wordpressRunner(site, wpCli), browser, routes }); }
  finally { await browser.close(); }
}

export async function authoringListing(site, wpCli, inputs) {
  const browser = await chromium.launch();
  try {
    const { result } = await withAuthoringProbe({ wp: wordpressRunner(site, wpCli), browser },
      (page, endpoint) => listingNewPost({ ...inputs, browser, page, endpoint }));
    return result;
  } finally { await browser.close(); }
}

if (isEntry(import.meta.url)) {
  const [site, wpCli = 'wp'] = process.argv.slice(2);
  if (!site) throw new Error('Usage: node lab/import-loop/authoring-parity.mjs <site-path> [wp-cli]');
  const evidence = await authoringParity(site, wpCli);
  console.log(JSON.stringify(evidence, null, 2));
  const compared = evidence.filter(row => !notApplicable(row));
  process.exitCode = compared.length && compared.every(row => row.pass) ? 0 : 1;
}
