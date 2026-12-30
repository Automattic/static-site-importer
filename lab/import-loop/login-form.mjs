// WordPress prints its login form's markup: the label wording, "Remember Me",
// the missing log in/sign up tabs and the place of the registration link are
// not the import's to choose. Where a captured login form was imported as that
// form, inside the group that carries the author's box, and still has the
// author's look, compare measures the page with the source form's content back
// in that group. The browser lays the page out again, so everything outside
// the form, and the group's own box, is compared as strictly as on any page,
// without the height the form's content differs by. In every other case the
// page is compared as served.
import path from 'node:path';
import { parse } from 'parse5';
import { CAPTURE_ORIGIN, serveCapture } from './capture-pages.mjs';
import { readCaptureHtml } from './capture-includes.mjs';
import { routeDocument } from './lib.mjs';

const hasLoginForm = (node, form = false) => {
  const inForm = form || node.tagName === 'form';
  if (inForm && node.tagName === 'input' && node.attrs.some(({ name, value }) => name === 'type' && value.trim().toLowerCase() === 'password')) return true;
  return (node.childNodes || []).some((child) => hasLoginForm(child, inForm));
};

// The routes whose captured page has a form with a password field.
export const loginFormRoutes = (website, routes) => routes.filter((route) => {
  const file = routeDocument(website, route);
  return file && hasLoginForm(parse(readCaptureHtml(website, file)));
});

// Runs in the page. Measures the one visible login form: the captured one, or
// WordPress's own inside a login/out block. `reason` says why it is not one.
// With `copy`, also returns the form's content with its computed styles inline.
function readLoginForm({ wordpress, copy }) {
  const SIGN_UP = /\b(?:register|registration|sign[\s_-]*up|create[\s_-]*(?:an?[\s_-]*)?account)\b/i;
  const SIGN_IN = /^(?:log|sign)[\s_-]*in$/i;
  const shown = (el) => el.checkVisibility({ visibilityProperty: true }) && el.getClientRects().length > 0;
  const textOf = (el) => (el.value && el.matches('input') ? el.value : el.textContent).replace(/\s+/g, ' ').trim();
  const all = (root, selector) => [...root.querySelectorAll(selector)].filter(shown);
  // The form element itself can be `display: contents`.
  const forms = [...document.forms].filter((form) => all(form, 'input[type=password]').length);
  if (forms.length !== 1) return { reason: `${forms.length} visible forms with a password field` };
  const [form] = forms;
  const passwords = all(form, 'input[type=password]');
  const fields = all(form, 'input:not([type=password],[type=checkbox],[type=submit],[type=button]), select, textarea');
  const submits = all(form, 'button:not([type=button],[type=reset]), input[type=submit]');
  const checkboxes = all(form, 'input[type=checkbox]');
  if (passwords.length !== 1 || fields.length !== 1 || !fields[0].matches('input:not([type]), input[type=text], input[type=email]') || submits.length !== 1 || checkboxes.length > 1) return { reason: 'not a login form: one name or email field, one password field and one submit' };
  const parts = { username: fields[0], password: passwords[0], submit: submits[0], ...(checkboxes[0] ? { remember: checkboxes[0] } : {}) };
  let card = form;
  if (wordpress) {
    const block = form.closest('.wp-block-loginout');
    const action = new URL(form.action, location.href);
    if (!block || form.method !== 'post' || action.origin !== location.origin || !action.pathname.endsWith('/wp-login.php') || fields[0].name !== 'log' || passwords[0].name !== 'pwd') return { reason: "the import does not render WordPress's own login form" };
    card = block.parentElement;
    const links = [...card.children].filter((child) => child !== block).flatMap((child) => {
      const [link, ...more] = child.querySelectorAll('a');
      const target = link && new URL(link.href);
      return child.matches('.wp-block-buttons') && !more.length && textOf(child) === textOf(link) && target.pathname.endsWith('/wp-login.php') && target.searchParams.get('action') === 'register' ? [link] : [null];
    });
    if (!card.matches('.wp-block-group') || links.length > 1 || links.includes(null)) return { reason: 'the login form is not in a group of its own' };
    if (links.length) parts.register = links[0];
  } else {
    if (SIGN_UP.test(textOf(parts.submit))) return { reason: 'the source form registers an account' };
    // Anything WordPress's form has no place for is content the import lost.
    const known = [...form.querySelectorAll('label')].filter((label) => Object.values(parts).includes(label.control));
    for (const button of all(form, 'button[type=button]')) {
      if (SIGN_UP.test(textOf(button)) && !parts.register) parts.register = button;
      else if (!SIGN_IN.test(textOf(button))) return { reason: `the source form has another control: "${textOf(button)}"` };
      known.push(button);
    }
    known.push(parts.submit);
    const texts = document.createTreeWalker(form, NodeFilter.SHOW_TEXT);
    while (texts.nextNode()) {
      const node = texts.currentNode;
      if (node.data.trim() && shown(node.parentElement) && !known.some((el) => el.contains(node))) return { reason: `the source form has other content: "${node.data.trim().slice(0, 80)}"` };
    }
    if (all(form, 'img, picture, svg, video, canvas, iframe, object').length) return { reason: 'the source form has an image' };
  }

  const box = card.getBoundingClientRect();
  const SIDES = ['top', 'right', 'bottom', 'left'];
  const look = (el, { sized = true, text = true } = {}) => {
    const style = getComputedStyle(el), rect = el.getBoundingClientRect();
    return {
      ...(sized ? { x: rect.x - box.x, width: rect.width, height: rect.height } : {}),
      background: `${style.backgroundColor} ${style.backgroundImage}`, shadow: style.boxShadow, opacity: style.opacity,
      ...Object.fromEntries(SIDES.map((side) => [`border-${side}`, parseFloat(style[`border-${side}-width`]) ? ['width', 'style', 'color'].map((part) => style[`border-${side}-${part}`]).join(' ') : 'none'])),
      ...Object.fromEntries(['top-left', 'top-right', 'bottom-right', 'bottom-left'].map((corner) => [`radius-${corner}`, style[`border-${corner}-radius`]])),
      ...(text ? Object.fromEntries(['color', 'font-family', 'font-size', 'font-weight', 'font-style', ...(sized ? ['text-align'] : [])].map((name) => [name, style[name]])) : {}),
    };
  };
  // The card's place on the page depends on the form's height: compare checks
  // it once the source's content is back.
  const measured = { card: { ...look(card, { sized: false, text: false }), width: box.width, ...Object.fromEntries(SIDES.map((side) => [`padding-${side}`, getComputedStyle(card)[`padding-${side}`]])) } };
  for (const [name, el] of Object.entries(parts)) measured[name] = look(el, { sized: name !== 'register' });
  for (const name of ['username', 'password']) {
    const label = [...parts[name].labels].find(shown);
    if (!label) continue;
    const style = getComputedStyle(label);
    measured[`${name} label`] = Object.fromEntries(['color', 'font-family', 'font-size', 'font-weight', 'font-style', 'text-transform', 'letter-spacing'].map((key) => [key, style[key]]));
    const range = document.createRange();
    const text = [...label.childNodes].find((node) => node.nodeType === 3 && node.data.trim());
    if (text) {
      range.selectNodeContents(text);
      const rect = range.getBoundingClientRect();
      Object.assign(measured[`${name} label`], { x: rect.x - box.x, gap: parts[name].getBoundingClientRect().y - rect.bottom,
        ...(name === 'password' ? { above: rect.y - parts.username.getBoundingClientRect().bottom } : {}) });
    }
  }
  const result = { measured, height: box.height };
  if (!copy) {
    if (wordpress) card.setAttribute('data-import-loop-login-form', '');
    return result;
  }

  // The content as it is painted: pseudo-elements need rules, the rest is inline.
  const rules = [];
  const declarations = (style) => [...style].filter((name) => !/^(?:animation|transition)/.test(name)).map((name) => `${name}:${style.getPropertyValue(name)}!important`).join(';') + ';animation:none!important;transition:none!important';
  const clone = (el) => {
    const twin = el.cloneNode(false);
    for (const { name } of [...twin.attributes]) if (!['type', 'value', 'placeholder', 'hidden', 'size', 'rows', 'cols', 'checked', 'viewBox', 'd'].includes(name)) twin.removeAttribute(name);
    const id = String(rules.length);
    twin.setAttribute('data-import-loop-source', id);
    twin.setAttribute('style', declarations(getComputedStyle(el)));
    const pseudos = ['::before', '::after', '::placeholder'].filter((pseudo) => pseudo === '::placeholder' ? el.placeholder : !['none', 'normal'].includes(getComputedStyle(el, pseudo).content));
    rules.push(pseudos.map((pseudo) => `[data-import-loop-source="${id}"]${pseudo}{${declarations(getComputedStyle(el, pseudo))}}`).join(''));
    for (const child of el.childNodes) {
      if (child.nodeType === 3) twin.append(child.data);
      else if (child.nodeType === 1 && !child.matches('script, style, template, noscript')) twin.append(clone(child));
    }
    return twin;
  };
  const inner = clone(form);
  // The box is the group's: only the space inside it is the content's.
  const style = getComputedStyle(form), size = (name) => parseFloat(style[name]) || 0;
  const inset = (a, b) => size(`padding-${a}`) + size(`padding-${b}`) + size(`border-${a}-width`) + size(`border-${b}-width`);
  const own = {
    margin: '0', padding: '0', border: '0', 'border-radius': '0', background: 'none', 'box-shadow': 'none', opacity: '1', transform: 'none',
    position: 'relative', inset: 'auto', float: 'none', 'box-sizing': 'content-box', 'min-width': '0', 'max-width': 'none', 'min-height': '0', 'max-height': 'none',
    width: `${box.width - inset('left', 'right')}px`, height: `${box.height - inset('top', 'bottom')}px`,
  };
  const content = document.createElement('div');
  // Last in the attribute, so it also wins over the logical properties.
  content.setAttribute('style', `${inner.getAttribute('style')};${Object.entries(own).map(([name, value]) => `${name}:${value}!important`).join(';')}`);
  content.append(...inner.childNodes);
  return { ...result, html: content.outerHTML, css: rules.join('') };
}

// Runs in the imported page, after readLoginForm marked the group.
function showSourceContent({ html, css }) {
  const card = document.querySelector('[data-import-loop-login-form]');
  card.innerHTML = html;
  const style = document.createElement('style');
  style.textContent = css;
  document.head.append(style);
}

// One notation for one color: `color-mix()` computes to `color(srgb …)`.
const plain = (value) => typeof value !== 'string' ? value : value.replace(/color\(srgb ([\d.e-]+) ([\d.e-]+) ([\d.e-]+)(?: \/ ([\d.e-]+))?\)/g, (_, r, g, b, alpha) => {
  const channels = [r, g, b].map((channel) => Math.round(channel * 255)).join(', ');
  return alpha == null ? `rgb(${channels})` : `rgba(${channels}, ${alpha})`;
});
const number = (value) => typeof value === 'number' ? value : /^-?[\d.]+px$/.test(value) ? parseFloat(value) : null;
// What differs between the two forms' looks. Lengths may round by a pixel.
export function lookDifferences(source, copy) {
  return Object.keys(source).flatMap((part) => {
    // WordPress always prints both labels; the source may have none to compare.
    if (!copy[part]) return [`${part}: missing in the import`];
    return Object.keys(source[part]).filter((key) => {
      const a = plain(source[part][key]), b = plain(copy[part][key]);
      return number(a) != null && number(b) != null ? Math.abs(number(a) - number(b)) > 1 : a !== b;
    }).map((key) => `${part} ${key}: source ${source[part][key]}, import ${copy[part][key]}`);
  });
}

// `page` shows the import. Returns what to record: `accepted` once the source's
// content stands in the group, else why the page is compared as served.
export async function acceptLoginForm(page, newPage, { website, route }) {
  const sourcePage = await newPage();
  try {
    await page.waitForLoadState('load', { timeout: 60_000 });
    const file = routeDocument(website, route);
    await serveCapture(sourcePage, path.resolve(website), new Map([[route, readCaptureHtml(website, file)]]));
    await sourcePage.goto(CAPTURE_ORIGIN + route, { waitUntil: 'load', timeout: 60_000 });
    for (const target of [sourcePage, page]) await target.evaluate(() => document.fonts.ready.then(() => {}));
    const source = await sourcePage.evaluate(readLoginForm, { wordpress: false, copy: true });
    if (source.reason) return { accepted: false, reason: source.reason };
    const copy = await page.evaluate(readLoginForm, { wordpress: true });
    if (copy.reason) return { accepted: false, reason: copy.reason };
    const differences = lookDifferences(source.measured, copy.measured);
    if (differences.length) return { accepted: false, reason: "the form does not have the source's look", differences };
    await page.evaluate(showSourceContent, source);
    return { accepted: true, reason: 'WordPress prints its own login form', source_height: source.height, imported_height: copy.height };
  } catch (error) {
    return { accepted: false, reason: `not measured: ${error.message.split('\n')[0]}` };
  } finally { await sourcePage.close(); }
}
