// Run after seeding tests/fixtures/html-section-editor.php via wp eval-file.
// SSI_HTML_FIXTURE is the JSON printed by the seeder; use a disposable site.
import assert from 'node:assert/strict';
import { chromium } from 'playwright';

const { id, markup, image } = JSON.parse(process.env.SSI_HTML_FIXTURE);
const base = process.env.SSI_EDITOR_WP_URL;
const browser = await chromium.launch(process.env.CHROMIUM_PATH ? { executablePath: process.env.CHROMIUM_PATH } : {});
try {
	const context = await browser.newContext({ viewport: { width: 1280, height: 1000 } });
	const page = await context.newPage();
	page.setDefaultTimeout(10000);
	const editor = `${base}/wp-admin/post.php?post=${id}&action=edit`;
	if (process.env.SSI_EDITOR_STUDIO) {
		await page.goto(`${base}/studio-auto-login?redirect_to=${encodeURIComponent(editor)}`);
	} else {
		await page.goto(`${base}/wp-login.php`);
		await page.locator('#user_login').fill(process.env.SSI_EDITOR_USER);
		await page.locator('#user_pass').fill(process.env.SSI_EDITOR_PASSWORD);
		await page.locator('#wp-submit').click();
		await page.goto(editor);
	}
	const frame = page.frameLocator('iframe[name="editor-canvas"]');
	const section = frame.locator('.ssi-edit-fixture');
	await section.waitFor();
	const welcome = page.getByRole('dialog', { name: /Welcome/ });
	if (await welcome.isVisible()) await welcome.getByRole('button', { name: /Close/ }).click();
	const read = () => page.evaluate((post) => wp.apiFetch({ path: `/wp/v2/pages/${post}?context=edit` }).then((p) => p.content.raw), id);
	const edited = () => page.evaluate(() => wp.data.select('core/editor').getEditedPostContent());
	const save = () => page.evaluate(() => wp.data.dispatch('core/editor').savePost());
	assert.equal(await edited(), markup);
	await save();
	assert.equal(await read(), markup);

	const front = await browser.newPage();
	const metrics = (locator) => locator.evaluate((node) => {
		const parent = node.getBoundingClientRect();
		const range = node.ownerDocument.createRange();
		range.selectNodeContents(node.querySelector('.loose'));
		const text = range.getBoundingClientRect();
		const content = node.closest('.wp-block-post-content').getBoundingClientRect();
		return [parent.x - content.x, parent.y - content.y, parent.width, parent.height, text.x - content.x, text.y - content.y, text.width];
	});
	for (const width of [1080, 768, 390]) {
		const sizing = await page.addStyleTag({ content: `iframe[name="editor-canvas"]{width:${width}px!important;min-width:${width}px!important;max-width:${width}px!important;flex:none!important}` });
		const canvasFrame = await (await page.locator('iframe[name="editor-canvas"]').elementHandle()).contentFrame();
		await canvasFrame.waitForFunction((w) => innerWidth === w, width);
		await front.setViewportSize({ width, height: 1000 });
		await front.goto(`${base}/?page_id=${id}`);
		const a = await metrics(section);
		const b = await metrics(front.locator('.ssi-edit-fixture'));
		assert.ok(a.every((n, i) => Math.abs(n - b[i]) <= 1), `geometry at ${width}: ${a} vs ${b}`);
		await sizing.evaluate((style) => style.remove());
	}
	await front.close();

	const popover = page.locator('.components-popover:not(.components-tooltip, .block-editor-block-popover)');
	const toolbar = () => page.getByRole('button', { name: 'Select element in this section', exact: true });
	const linkButton = page.getByRole('button', { name: 'Edit link', exact: true });
	const replaceButton = page.getByRole('button', { name: 'Replace', exact: true });
	const altButton = page.getByRole('button', { name: 'Alternative text', exact: true });
	const capture = async (name) => {
		if (process.env.SSI_HTML_SCREENSHOTS) await page.screenshot({ path: `${process.env.SSI_HTML_SCREENSHOTS}/${name}.png`, animations: 'disabled' });
	};
	const noPopover = async () => assert.deepEqual(await popover.filter({ visible: true }).evaluateAll((nodes) => nodes.map((node) => [node.className, node.innerText])), []);
	const paint = (locator) => locator.evaluate((node) => {
		const css = node.ownerDocument.defaultView.getComputedStyle(node);
		const box = node.getBoundingClientRect(), sectionBox = node.closest('section').getBoundingClientRect();
		return { box: [box.x - sectionBox.x, box.y - sectionBox.y, box.width, box.height], outline: css.outlineWidth, color: css.outlineColor };
	});
	const assertLightOutline = async (target, before) => {
		const during = await paint(target);
		assert.deepEqual(during.box, before.box);
		assert.equal(during.outline, '1px');
		assert.notEqual(during.color, 'rgb(255, 255, 255)');
	};
	const choose = async (label) => {
		if (!(await toolbar().count())) await section.locator('.star').click();
		await toolbar().focus();
		await page.keyboard.press('Enter');
		const item = page.getByRole('menuitem', { name: label, exact: false });
		await item.focus();
		await page.keyboard.press('Enter');
	};
	const loose = section.locator('.loose');
	const typeRun = async (locator, index, text) => {
		assert.ok(await locator.evaluate((node) => node.isContentEditable));
		await locator.evaluate((node, i) => node.ownerDocument.getSelection().setBaseAndExtent(node.childNodes[i], 0, node.childNodes[i], node.childNodes[i].length), index);
		if (text) await page.keyboard.type(text);
		else await page.keyboard.press('Backspace');
	};
	const nested = frame.locator('.outer-html wp-inner-block-slot .nested-html');
	for (const [selector, text] of [['button', 'Two words'], ['h2', 'Nested title'], ['a', 'Nested link'], ['[aria-hidden="true"]', '01 / 03']]) {
		const target = nested.locator(selector);
		if (selector === 'button') await target.evaluate((node) => {
			const win = node.ownerDocument.defaultView;
			win.ssiButtonActivations = 0;
			node.addEventListener('click', () => win.ssiButtonActivations++);
		});
		await target.click();
		await noPopover();
		if (selector === 'button' || selector === 'a') await capture(`nested-${selector}`);
		assert.ok(await target.evaluate((node) => node.isContentEditable), `${selector} is editable inside the nested HTML block`);
		await target.evaluate((node) => node.ownerDocument.getSelection().collapse(node.firstChild, node.firstChild.length));
		await page.keyboard.type('Q');
		await page.keyboard.press('Space');
		await page.keyboard.type('Z');
		assert.equal(await target.textContent(), `${text}Q Z`);
		assert.equal(await edited(), markup);
		await page.keyboard.press('Enter');
		assert.equal(await edited(), markup.replace(`>${text}<`, `>${text}Q Z<`));
		if (selector === 'button') assert.equal(await target.evaluate((node) => node.ownerDocument.defaultView.ssiButtonActivations), 0);
		await page.evaluate(() => wp.data.dispatch('core/editor').undo());
		assert.equal(await edited(), markup);
	}
	await nested.locator('img').click();
	await noPopover();
	await altButton.click();
	await popover.getByLabel('Alternative text').fill('Updated nested image');
	await popover.getByLabel('Alternative text').press('Enter');
	assert.equal(await edited(), markup.replace('alt="Nested image"', 'alt="Updated nested image"'));
	await page.evaluate(() => wp.data.dispatch('core/editor').undo());
	assert.equal(await edited(), markup);

	const clickPoint = await loose.evaluate((node) => {
		const range = node.ownerDocument.createRange();
		range.setStart(node.firstChild, 4);
		range.collapse(true);
		const caret = range.getBoundingClientRect(), box = node.getBoundingClientRect();
		return { x: caret.x - box.x, y: caret.y - box.y + caret.height / 2 };
	});
	await loose.click({ position: clickPoint });
	await page.keyboard.type('/');
	assert.equal(await loose.textContent(), 'Loos/e © text');
	await typeRun(loose, 0, 'Cancel / this edit');
	assert.equal(await loose.textContent(), 'Cancel / this edit');
	await page.keyboard.press('Escape');
	assert.equal(await loose.textContent(), 'Loose © text');
	assert.equal(await edited(), markup);
	await loose.click();
	await loose.evaluate((node) => {
		const text = node.firstChild;
		node.ownerDocument.getSelection().setBaseAndExtent(text, 0, text, text.length);
		const data = new DataTransfer();
		data.setData('text/plain', '<plain>');
		data.setData('text/html', '<b>formatted</b>');
		node.dispatchEvent(new ClipboardEvent('paste', { bubbles: true, cancelable: true, clipboardData: data }));
	});
	assert.equal(await loose.textContent(), '<plain>');
	assert.equal(await loose.locator('b').count(), 0);
	await page.keyboard.press('Escape');
	let expected = markup;
	for (const [selector, key, text, before, after, confirm, width] of [
		['h1', 'End', ' loved and', 'Made to be<br>', 'Made to be loved and<br>', true],
		['h1', 'Home', 'Originally ', 'Made to be', 'Originally Made to be', true],
		['h3', 'End', ' now', 'Before<em>', 'Before now<em>', true],
		['.loose', 'End', ' here', 'Loose &copy; text</div>', 'Loose &copy; text here</div>', true],
		// At this breakpoint the <br> is hidden, as in the imported design.
		['h1', 'End', ' loved and', 'Made to be<br>', 'Made to be loved and<br>', false, 550],
	]) {
		const sizing = width && await page.addStyleTag({ content: `iframe[name="editor-canvas"]{width:${width}px!important;min-width:${width}px!important;max-width:${width}px!important;flex:none!important}` });
		const target = section.locator(selector);
		if (sizing) await target.locator('br').waitFor({ state: 'hidden' });
		// Click partway through the first text run, not the adjacent inline element.
		const position = await target.evaluate((node) => {
			const range = node.ownerDocument.createRange();
			range.setStart(node.firstChild, 2);
			range.collapse(true);
			const caret = range.getBoundingClientRect(), box = node.getBoundingClientRect();
			return { x: caret.x - box.x, y: caret.y - box.y + caret.height / 2 };
		});
		const beforePaint = await paint(target);
		await target.click({ position });
		await noPopover();
		await assertLightOutline(target, beforePaint);
		if (selector === 'h1' && key === 'End' && !width) await capture('heading-typing');
		await page.keyboard.press(key);
		const firstRun = () => target.evaluate((node) => node.firstChild.data);
		const original = await firstRun();
		await page.keyboard.type(text, { delay: 5 });
		assert.equal(await firstRun(), key === 'Home' ? text + original : original + text);
		assert.equal(await edited(), markup);
		if (confirm) await page.keyboard.press('Enter');
		else await frame.getByText('Another block', { exact: true }).click();
		assert.equal(await edited(), markup.replace(before, after), `${selector} ${key} saves by ${confirm ? 'Enter' : 'click'}`);
		await page.evaluate(() => wp.data.dispatch('core/editor').undo());
		assert.equal(await edited(), markup);
		if (sizing) await sizing.evaluate((style) => style.remove());
	}
	const picker = toolbar();
	await picker.focus();
	await page.keyboard.press('Enter');
	for (const name of ['Made to be', 'Link: Explore the collection', 'Image: Old']) {
		await page.getByRole('menuitem', { name, exact: true }).waitFor();
	}
	await capture('element-picker');
	await page.keyboard.press('Escape');
	await choose('Loose © text');
	await typeRun(loose, 0, 'Loose © copy');
	// Browser helpers and screenshot tools can mark a live editing host.
	await loose.evaluate((node) => {
		node.style.outline = '1px solid red';
		node.setAttribute('data-gramm', 'false');
	});
	await page.keyboard.type(' here');
	await page.evaluate(() => wp.data.dispatch('core/block-editor').updateSettings({ ssiFixtureRerender: true }));
	assert.equal(await loose.textContent(), 'Loose © copy here');
	assert.equal(await edited(), expected);
	await page.keyboard.press('Enter');
	expected = expected.replace('Loose &copy; text', 'Loose &copy; copy here');
	assert.equal(await edited(), expected);
	assert.deepEqual(await loose.evaluate((node) => [node.getAttribute('style'), node.getAttribute('data-gramm')]), [null, null]);
	await page.evaluate(() => wp.data.dispatch('core/editor').undo());
	assert.equal(await edited(), markup);
	await page.evaluate(() => wp.data.dispatch('core/editor').redo());
	assert.equal(await edited(), expected);
	const heading = section.locator('h2').first();
	await heading.click();
	await heading.locator('.star').evaluate((node) => node.remove());
	await page.keyboard.press('Enter');
	assert.equal(await heading.locator('.star').count(), 1);
	await frame.getByRole('status').filter({ hasText: 'The HTML structure changed' }).waitFor();
	assert.equal(await edited(), expected);
	await heading.click();
	await typeRun(heading, 0, 'Start ');
	await typeRun(heading, 2, ' second & fourth');
	await page.keyboard.press('Enter');
	expected = expected.replace('First <i', 'Start <i').replace('second &amp; third', 'second &amp; fourth');
	assert.equal(await edited(), expected);
	await section.locator('.star').click();
	await noPopover();
	assert.equal(await heading.evaluate((node) => node.isContentEditable), false);
	await frame.locator('.closed td').click();
	assert.equal(await linkButton.count(), 0);
	assert.equal(await altButton.count(), 0);
	await noPopover();
	const afterLeaves = frame.locator('.after-leaves');
	await afterLeaves.click();
	await typeRun(afterLeaves, 0, 'Still editable');
	await frame.getByText('Another block', { exact: true }).click();
	expected = expected.replace('After closed leaves', 'Still editable');
	assert.equal(await edited(), expected);
	const cta = section.locator('.cta');
	await loose.click();
	await page.keyboard.press('End');
	await page.keyboard.type('!');
	const ctaPaint = await paint(cta);
	await cta.click({ position: { x: 45, y: 18 } });
	await assertLightOutline(cta, ctaPaint);
	expected = expected.replace('Loose &copy; copy here', 'Loose &copy; copy here!');
	assert.equal(await edited(), expected, 'Clicking a different target commits the previous text edit');
	assert.ok(await cta.evaluate((node) => node.isContentEditable), 'The first click starts editing the button label');
	await noPopover();
	await linkButton.waitFor();
	await capture('link-button-typing');
	await page.keyboard.press('End');
	await page.keyboard.type(' today');
	assert.equal(await cta.textContent(), 'Explore the collection today');
	await page.keyboard.press(process.platform === 'darwin' ? 'Meta+k' : 'Control+k');
	expected = expected.replace('>Explore the collection<', '>Explore the collection today<');
	assert.equal(await edited(), expected);
	const address = popover.getByRole('combobox');
	await address.waitFor();
	assert.equal(await address.inputValue(), '/original');
	await address.press('Escape');
	await address.waitFor({ state: 'hidden' });
	await linkButton.click();
	await address.waitFor();
	await capture('link-toolbar-control');
	await address.fill('/collection');
	await address.press('Enter');
	expected = expected.replace('href="/original"', 'href="/collection"');
	assert.equal(await edited(), expected);
	const badge = section.locator('.tag');
	await badge.click();
	await typeRun(badge, 0, '');
	await page.keyboard.press('Enter');
	expected = expected.replace('>New</b>', '></b>');
	assert.equal(await edited(), expected);
	const hero = section.locator('.hero');
	const heroPaint = await paint(hero);
	await hero.click();
	await noPopover();
	await assertLightOutline(hero, heroPaint);
	assert.equal(await linkButton.count(), 0);
	await capture('image-selected');
	await altButton.click();
	await popover.getByLabel('Alternative text').waitFor();
	await capture('image-alt-control');
	await popover.getByLabel('Alternative text').fill('New alt');
	await popover.getByLabel('Alternative text').press('Enter');
	expected = expected.replace('alt="Old"', 'alt="New alt"');
	assert.equal(await edited(), expected);
	await section.locator('.social').click();
	await noPopover();
	assert.equal(await replaceButton.count(), 0);
	await linkButton.click();
	const link = popover.getByRole('combobox');
	await link.fill('javascript:alert(1)');
	await link.press('Enter');
	assert.equal(await edited(), expected);
	if (!(await link.isVisible())) {
		await page.keyboard.press('Escape');
		await linkButton.click();
	}
	await link.fill('/different');
	await link.press('Enter');
	expected = expected.replace('href="/social"', 'href="/different"');
	assert.equal(await edited(), expected);
	for (const [label, before, after] of [
		['Image: New alt', `src='/old.svg' srcset="/old.svg 1x" sizes="100px" width="100" height="50" alt="New alt"`, `src='${image}' width="100" height="50" alt="Replacement"`],
		['Image: Picture', `srcset="/old.svg 1x" media="(min-width: 100px)"><img src="/old.svg" alt="Picture"`, `media="(min-width: 100px)"><img src="${image}" alt="Replacement"`],
	]) {
		await choose(label);
		if (label === 'Image: Picture') {
			await section.locator('picture img').click();
			await linkButton.waitFor();
			await noPopover();
			await capture('linked-image-selected');
			await linkButton.click();
			assert.equal(await address.inputValue(), '/picture');
			await address.fill('/new-picture');
			await address.press('Enter');
			expected = expected.replace('href="/picture"', 'href="/new-picture"');
			assert.equal(await edited(), expected);
		}
		await replaceButton.click();
		await page.getByRole('menuitem', { name: 'Open Media Library' }).waitFor();
		await capture('image-replace-control');
		await page.getByRole('menuitem', { name: 'Open Media Library' }).click();
		const library = page.locator('.media-modal');
		const libraryTab = library.getByRole('tab', { name: 'Media Library' });
		if (await libraryTab.isVisible()) await libraryTab.click();
		await library.getByRole('checkbox', { name: /SSI replacement/ }).first().click();
		await library.getByRole('button', { name: 'Select', exact: true }).click();
		expected = expected.replace(before, after);
		assert.equal(await edited(), expected);
	}
	await section.locator('picture img').evaluate((node) => node.decode());
	assert.equal(await section.locator('picture img').evaluate((node) => node.currentSrc), image);
	const native = section.locator('.wp-block-heading[contenteditable="true"]');
	await native.fill('Native heading updated');
	expected = expected.replace('>Native heading<', '>Native heading updated<');
	assert.equal(await edited(), expected);
	await save();
	assert.equal(await read(), expected);
	console.log('HTML section packaging, nested sections, in-place and keyboard editing, cancellation, rollback, byte preservation, undo/redo and three-width parity passed.');
} finally {
	await browser.close();
}
