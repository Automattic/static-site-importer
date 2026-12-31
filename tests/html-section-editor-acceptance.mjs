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
	await page.goto(`${base}/wp-login.php`);
	await page.locator('#user_login').fill(process.env.SSI_EDITOR_USER);
	await page.locator('#user_pass').fill(process.env.SSI_EDITOR_PASSWORD);
	await page.locator('#wp-submit').click();
	await page.goto(`${base}/wp-admin/post.php?post=${id}&action=edit`);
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

	const picker = page.getByLabel('Section element');
	const toolbar = () => page.getByRole('button', { name: /Edit section element|^\d+\. (Text|Link address|Image):/ });
	const choose = async (label) => picker.selectOption({ label: (await picker.locator('option').allTextContents()).find((name) => name.includes(label)) });
	await section.locator('.loose').click();
	await picker.waitFor();
	await page.getByLabel('Text', { exact: true }).fill('Cancel this edit');
	await page.keyboard.press('Escape');
	assert.equal(await edited(), markup);
	await section.locator('.social').click();
	await picker.waitFor();
	await page.keyboard.press('Escape');
	await picker.waitFor({ state: 'hidden' });
	let expected = markup;
	const text = async (label, field, value, before, after) => {
		await toolbar().focus();
		await page.keyboard.press('Enter');
		await choose(label);
		await page.getByLabel(field, { exact: true }).fill(value);
		await page.getByLabel(field, { exact: true }).press('Enter');
		expected = expected.replace(before, after);
		assert.equal(await edited(), expected);
	};
	await text('Loose © text', 'Text', 'Loose © copy', 'Loose &copy; text', 'Loose &copy; copy');
	await page.evaluate(() => wp.data.dispatch('core/editor').undo());
	assert.equal(await edited(), markup);
	await page.evaluate(() => wp.data.dispatch('core/editor').redo());
	assert.equal(await edited(), expected);
	await text('second & third', 'Text', ' second & fourth', 'second &amp; third', 'second &amp; fourth');
	await text('Read more', 'Text', 'Learn more', '>Read more<', '>Learn more<');
	await text('Text: New', 'Text', 'Updated', '>New<', '>Updated<');
	await text('Image: Old', 'Alternative text', 'New alt', 'alt="Old"', 'alt="New alt"');
	await toolbar().click();
	await choose('Social');
	const link = page.getByRole('dialog').getByRole('combobox').last();
	await link.fill('javascript:alert(1)');
	await link.press('Enter');
	await picker.waitFor();
	assert.equal(await edited(), expected);
	await link.fill('/different');
	await link.press('Enter');
	expected = expected.replace('href="/social"', 'href="/different"');
	assert.equal(await edited(), expected);
	for (const [label, before, after] of [
		['Image: New alt', `src='/old.svg' srcset="/old.svg 1x" sizes="100px" width="100" height="50" alt="New alt"`, `src='${image}' width="100" height="50" alt="Replacement"`],
		['Image: Picture', `srcset="/old.svg 1x" media="(min-width: 100px)"><img src="/old.svg" alt="Picture"`, `media="(min-width: 100px)"><img src="${image}" alt="Replacement"`],
	]) {
		await toolbar().click();
		await choose(label);
		await page.getByRole('button', { name: 'Choose image' }).click();
		const library = page.locator('.media-modal');
		await library.getByRole('tab', { name: 'Media Library' }).click();
		await library.getByRole('checkbox', { name: /SSI replacement/ }).first().click();
		await library.getByRole('button', { name: 'Select', exact: true }).click();
		await page.getByRole('button', { name: 'Apply', exact: true }).click();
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
	console.log('HTML section packaging, byte preservation, undo, keyboard editing and three-width parity passed.');
} finally {
	await browser.close();
}
