// Editor-open recipe step for the Static Site Importer fixture matrix.
// Captures real block-editor canvas evidence for an imported page surface.
/**
 * Internal dependencies
 */
import { EDITOR_HEIGHT_LIMIT } from '../../import-loop/editor-breakage.mjs';
import {
  EDITOR_OPEN_COMMAND,
  DEFAULT_EDITOR_VALIDATION_TARGET,
} from '../shared/constants.mjs';
import { firstPresent, fixtureStepMetadata } from './shared.mjs';

export function editorOpenStep(input = {}) {
  const fixture = input.fixture || {};
  const surface = input.surface || null;

  const postId = firstPresent([input.postId, input.post_id, fixture.editor_post_id, fixture.editorPostId, fixture.post_id, fixture.postId]);
  const postSlug = firstPresent([input.postSlug, input.post_slug, surface?.post_slug, fixture.editor_post_slug, fixture.editorPostSlug]);
  const postType = firstPresent([input.postType, input.post_type, surface?.post_type, fixture.editor_post_type, fixture.editorPostType]) || 'page';
  const url = firstPresent([input.url, input.editorOpenUrl, input.editor_open_url, surface?.url, fixture.editor_url, fixture.editorUrl]);
  const target = firstPresent([input.target, input.editorOpenTarget, input.editor_open_target, surface?.target, fixture.editor_target, fixture.editorTarget, fixture.target]);
  const artifactPrefix = firstPresent([input.artifactPrefix, input.artifact_prefix, surface?.artifact_prefix]) || `files/browser/editor-open/${fixture.id}`;
  const requestedPresentationUrl = firstPresent([input.presentationUrl, input.presentation_url, surface?.target, fixture.target]);
  const presentationUrl = requestedPresentationUrl === 'front-page' ? '/' : requestedPresentationUrl || '/';

  const args = [];
  if (postId !== undefined) {
    args.push(`post-id=${postId}`);
  } else if (postSlug !== undefined) {
    args.push(`post-type=${postType}`, `post-slug=${postSlug}`);
  } else if (url !== undefined) {
    args.push(`url=${url}`);
  } else if (target !== undefined) {
    args.push(`target=${target}`);
  } else {
    args.push(`target=${DEFAULT_EDITOR_VALIDATION_TARGET}`);
  }

  const waitSelector = firstPresent([input.waitSelector, input.wait_selector, fixture.editor_wait_selector, fixture.editorWaitSelector]);
  if (waitSelector !== undefined) {
    args.push(`wait-selector=${waitSelector}`);
  }
  // The first editor load on a fresh Playground can take longer than the
  // command's own 15 seconds.
  const waitTimeout = firstPresent([input.waitTimeout, input.wait_timeout, fixture.editor_wait_timeout, fixture.editorWaitTimeout]) ?? '60s';
  args.push(`wait-timeout=${waitTimeout}`);

  args.push('capture=screenshot,editor-state,editor-validity');
  args.push(`presentation-url=${presentationUrl}`);
  args.push(`presentation-dimension-drift-threshold=${EDITOR_HEIGHT_LIMIT}`);
  // Compare the outermost of the page's <main> and its post content. A <main>
  // the template keeps around the content belongs to the page, and the theme
  // renders that content without a box of its own, so its class is only in the
  // editor. Template-locked editors show the same <main>.
  args.push('presentation-frontend-selector=main, .wp-block-post-content');
  args.push('presentation-editor-selector=main, .wp-block-post-content');
  args.push(`artifact-prefix=${artifactPrefix}`);

  return {
    command: EDITOR_OPEN_COMMAND,
    allowFailure: true,
    args,
    metadata: fixtureStepMetadata(fixture, 'editor-open', {
      artifact_prefix: artifactPrefix,
      ...(surface?.id ? { surface_id: surface.id } : {}),
      ...(surface?.source_entry ? { source_entry: surface.source_entry } : {}),
      ...(surface?.target ? { route: surface.target } : {}),
      ...(postId !== undefined ? { post_id: postId } : {}),
      ...(postSlug !== undefined ? { post_type: postType, post_slug: postSlug } : {}),
      ...(url !== undefined ? { url } : {}),
      ...(target !== undefined ? { target } : { target: DEFAULT_EDITOR_VALIDATION_TARGET }),
    }),
  };
}
