// Filtered issue comments and PR attempt notes as Cook prompt lines. Both
// prompt builders (triage.mjs for findings, import-failed-cook.mjs for import
// failures) take comment bodies from here.
//
// Homeboy refuses a Cook prompt that names an absolute host path it was not
// declared as evidence (`unix-host-root`). A Cook note that mentions one (for
// example `/usr/bin/google-chrome`) would make every later prompt for that
// finding invalid, so host paths in comment text become `host:usr/bin/…`:
// readable, but no longer an absolute path. `/dev/null` and URL paths
// (`/media/a.webp`, `/contact.html`) stay unchanged.
export const HOST_ROOTS = ['bin', 'boot', 'dev', 'etc', 'home', 'lib', 'lib64', 'mnt', 'opt', 'private', 'proc', 'root', 'run', 'sbin', 'srv', 'sys', 'tmp', 'usr', 'var', 'Users', 'Volumes', 'workspace'];

const HOST_PATH = new RegExp(`(?<![\\w./:~-])/((?:${HOST_ROOTS.join('|')})(?![\\w.-])(?:/[^\\s\`'"()<>\\[\\]{},;]*)?)`, 'g');

export function hostPathsAsText(text) {
  return String(text ?? '').replace(HOST_PATH, (match, rest) => (rest.replace(/[.:!?]+$/, '') === 'dev/null' ? match : `host:${rest}`));
}

export const promptComments = (comments) => comments.map((comment) => `${comment.author?.login ?? 'Deleted account'}:\n${hostPathsAsText(comment.body)}`);
