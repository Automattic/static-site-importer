import { createHash } from 'node:crypto';
import { parse } from '@wordpress/block-serialization-default-parser';

// Read the saved front page and its active theme without rendering blocks or
// changing the import. Only a theme-supplied template can verify this packet.
export const frontPageShellSnapshot = (wp) => JSON.parse(wp('eval', `
  if (!wp_is_block_theme() || 'page' !== get_option('show_on_front')) { echo 'null'; return; }
  $page = get_post((int) get_option('page_on_front'));
  if (!$page || 'page' !== $page->post_type || 'publish' !== $page->post_status || $page->post_password) {
    echo 'null'; return;
  }
  $slug = get_stylesheet();
  $template = get_block_template($slug . '//front-page');
  if (!$template || 'theme' !== $template->source) { echo 'null'; return; }
  $parts = array();
  foreach (get_block_templates(array(), 'wp_template_part') as $part) {
    if ($part->theme === $slug && 'theme' === $part->source && '' !== trim($part->content)) {
      $parts[$part->slug] = $part->area ?? '';
    }
  }
  echo wp_json_encode(array('slug' => $slug, 'id' => $page->ID, 'content' => $page->post_content,
    'template' => $template->content, 'parts' => (object) $parts));
`));

// Static layout wrappers preserve the current post. Don't infer rendering
// through a Query Loop, synced pattern, or another dynamic block.
function* layoutBlocks(blocks) {
  for (const block of blocks) {
    yield block;
    if (['core/group', 'core/columns', 'core/column'].includes(block.blockName)) {
      yield* layoutBlocks(block.innerBlocks);
    }
  }
}

// Older scorecards looked for shared parts in the template alone. Recheck
// only the missing front-page entry and only when the saved static front
// page, bound to the report by ID and content hash, supplies the shared part.
export function remeasureSharedShell(report, measured, readSnapshot) {
  const shellAreas = ['header', 'footer'];
  if (!readSnapshot || !Array.isArray(measured?.templates_missing_shell)
    || !measured.templates_missing_shell.includes('front-page')
    || !shellAreas.every((area) => Number.isInteger(measured[`${area}_variants`]))) return null;
  let snapshot;
  try { snapshot = readSnapshot(); } catch { return null; }
  if (!snapshot || snapshot.slug !== report.source_of_truth?.generated_theme?.slug) return null;
  const { id, content, template, parts, slug } = snapshot;
  if (!slug || !Number.isSafeInteger(id) || typeof content !== 'string' || typeof template !== 'string' || !parts) return null;
  const pages = report.source_of_truth?.desired?.pages;
  const hash = createHash('sha256').update(content).digest('hex');
  if (!Array.isArray(pages) || !pages.some((page) => page?.materialized_post_id === id && page.content_hash === hash)) return null;

  const templateBlocks = [...layoutBlocks(parse(template))];
  if (templateBlocks.filter((block) => block.blockName === 'core/post-content').length !== 1) return null;
  const areas = (blocks) => new Set(blocks.flatMap(({ blockName, attrs }) => {
    const name = attrs?.slug;
    if (blockName !== 'core/template-part' || typeof name !== 'string' || !Object.hasOwn(parts, name)
      || (attrs.theme != null && attrs.theme !== slug)) return [];
    return [parts[name]];
  }));
  const direct = areas(templateBlocks);
  const fromContent = areas([...layoutBlocks(parse(content))]);
  const missing = shellAreas.filter((area) => measured[`${area}_variants`] > 0 && !direct.has(area));
  if (!missing.length || !missing.every((area) => fromContent.has(area))) return null;
  return { ...measured, templates_missing_shell: measured.templates_missing_shell.filter((name) => name !== 'front-page') };
}
