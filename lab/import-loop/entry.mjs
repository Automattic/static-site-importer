// True when the module at `url` is the script node was started with, so a
// module runs its command line only then. process.argv[1] is not always a
// path: `node -e` and `node --input-type=module -e` leave it to the caller's
// first argument (gates/tools.mjs passes a module URL), which is not the
// entry script and must not be resolved as one.
import fs from 'node:fs';
import { pathToFileURL } from 'node:url';

export function isEntry(url) {
  const script = process.argv[1];
  return Boolean(script) && fs.existsSync(script) && pathToFileURL(fs.realpathSync(script)).href === url;
}
