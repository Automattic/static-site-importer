import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import test from 'node:test';
import { chromium } from 'playwright';

test('a single Woo photo respects its frame without resizing other gallery content', async () => {
  const overlay = JSON.parse(execFileSync('php', ['-r', `
    $core = require 'tests/fixtures/wordpress-core-root.php';
    define('ABSPATH', $core . '/');
    define('WPINC', 'wp-includes');
    require ABSPATH . 'wp-includes/plugin.php';
    require ABSPATH . 'wp-includes/functions.php';
    require 'tests/fixtures/core-html-api.php';
    require 'tests/fixtures/core-block-parser.php';
    ssi_test_require_core_block_parser($core);
    require 'includes/integrations/woocommerce/class-static-site-importer-product-field-blocks.php';
    $source = '<!-- wp:image {"className":"frame"} --><figure class="frame"><img src="photo.jpg"></figure><!-- /wp:image -->';
    $overlays = array();
    Static_Site_Importer_Product_Field_Blocks::bind_document($source, array('image' => 'photo.jpg'), $overlays);
    echo json_encode(Static_Site_Importer_Product_Presentation::validate_overlay($overlays[0]));
  `]));
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage();
    const photo = '<img class="wp-post-image" width="900" height="900" src="data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%22900%22 height=%22900%22/%3E">';
    const slide = `<div class="woocommerce-product-gallery__image"><a>${photo}</a><img class="zoomImg" style="position:absolute;height:900px"></div>`;
    const gallery = (slides) => `<div class="wp-block-woocommerce-product-image-gallery ${overlay.className}">
      <div class="woocommerce-product-gallery images"><div class="woocommerce-product-gallery__wrapper">${slides}</div></div>
    </div>`;
    await page.setContent(`<!doctype html><style>
      * { box-sizing:border-box }
      .frame { width:682px; max-width:304px; border:1px solid; aspect-ratio:4/3; overflow:hidden }
      .frame img { width:100%; height:100%; object-fit:contain; padding:14px }
      /* Imported pages layer the store styles so authored image heights win. */
      @layer woocommerce {
        .woocommerce div.product div.images img { display:block; width:100%; height:auto }
        .woocommerce .wp-block-woocommerce-product-image-gallery { position:relative; max-width:512px }
      }
      .crop, .padded { width:300px; overflow:hidden }
      .crop { height:200px }
      .padded { height:0; padding-bottom:75%; position:relative }
      .padded img { position:absolute; inset:0; object-fit:cover; height:100% }
      /* Also exercise the plain Woo rule when it wins the cascade. */
      .woocommerce div.product .padded div.images img { height:auto }
      a { display:block }
      ${overlay.context_css ?? ''}
      ${overlay.css}
    </style><main class="woocommerce"><div class="product">
      <div class="frame">${gallery(slide)}</div>
      <div class="frame" style="aspect-ratio:auto">${gallery(slide)}</div>
      <div class="frame">${gallery(slide + slide)}</div>
      <div class="crop">${gallery(slide)}</div>
      <div style="width:300px">
        <div class="padded">${gallery(slide)}</div>
        <div class="padded" style="height:auto">${gallery(slide)}</div>
      </div>
    </div></main>`);
    const sizes = await page.locator('.wp-post-image').evaluateAll(images =>
      images.map(image => [image.offsetWidth, image.offsetHeight, getComputedStyle(image).objectFit]));
    assert.deepEqual(sizes, [
      [302, 226, 'contain'],
      ...Array(3).fill([302, 302, 'contain']),
      [300, 300, 'fill'],
      [300, 300, 'cover'],
      [300, 300, 'cover'],
    ]);
    assert.equal(await page.locator('.zoomImg').first().evaluate(image => image.offsetHeight), 900);
  } finally {
    await browser.close();
  }
});
