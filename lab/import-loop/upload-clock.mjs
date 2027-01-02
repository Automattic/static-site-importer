// Loaded before the capture client's Playwright. Freeze page time, not Node's
// timers or the site's scripts: the original still runs normally in the browser.
import { createRequire } from 'node:module';

const { IMPORT_LOOP_CLIENT_ENTRY: entry, IMPORT_LOOP_UPLOAD_DATE: date } = process.env;
const { chromium } = createRequire(entry)('playwright');
const launch = chromium.launch.bind(chromium);
chromium.launch = async (...args) => {
  const browser = await launch(...args);
  const newContext = browser.newContext.bind(browser);
  browser.newContext = async (...options) => {
    const context = await newContext(...options);
    await context.addInitScript((time) => {
      const RealDate = Date;
      globalThis.Date = new Proxy(RealDate, {
        apply: () => new RealDate(time).toString(),
        construct: (target, args, receiver) => Reflect.construct(target, args.length ? args : [time], receiver),
        get: (target, key, receiver) => key === 'now' ? () => time : Reflect.get(target, key, receiver),
      });
    }, Date.parse(date));
    return context;
  };
  return browser;
};
