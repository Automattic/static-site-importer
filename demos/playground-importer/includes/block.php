<?php
/**
 * Importer block registration and render callback.
 *
 * @package StaticSiteImporterPlaygroundDemo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register the Static Site Importer block.
 *
 * @return void
 */
function static_site_importer_playground_demo_register_block(): void {
	register_block_type(
		STATIC_SITE_IMPORTER_PLAYGROUND_DEMO_PATH . 'blocks/importer',
		array(
			'render_callback' => 'static_site_importer_playground_demo_render_block',
		)
	);
}

/**
 * Whether the installed importer can keep a design's own HTML.
 *
 * @return bool
 */
function static_site_importer_playground_demo_keeps_html(): bool {
	return class_exists( 'Static_Site_Importer_Original_Html_Import' ) && class_exists( 'Automattic\\BlocksEngine\\PhpTransformer\\OriginalHtml\\OriginalHtmlSite' );
}

/**
 * Sample designs packaged with this plugin.
 *
 * Only a build that adds their ZIPs has them, so the list can be empty.
 *
 * @return array<int,array{id:string,title:string,description:string}>
 */
function static_site_importer_playground_demo_samples(): array {
	$samples = wp_json_file_decode( STATIC_SITE_IMPORTER_PLAYGROUND_DEMO_PATH . 'samples.json', array( 'associative' => true ) );
	return array_values( array_filter( is_array( $samples ) ? $samples : array(), static fn( array $sample ): bool => is_file( STATIC_SITE_IMPORTER_PLAYGROUND_DEMO_PATH . 'samples/' . $sample['id'] . '.zip' ) ) );
}

/**
 * Open the front page in the editor, whichever page an import made it.
 *
 * @return void
 */
function static_site_importer_playground_demo_edit_home(): void {
	$link = get_edit_post_link( (int) get_option( 'page_on_front' ), 'raw' );
	wp_safe_redirect( $link ? $link : admin_url( 'edit.php?post_type=page' ) );
	exit;
}

/**
 * Keep the importer one click away after an import has replaced the site.
 *
 * @param WP_Admin_Bar $bar Admin bar.
 * @return void
 */
function static_site_importer_playground_demo_admin_bar( WP_Admin_Bar $bar ): void {
	$page = get_page_by_path( 'import' );
	if ( $page instanceof WP_Post ) {
		$bar->add_node(
			array(
				'id'    => 'static-site-importer-demo',
				'title' => __( 'Import another design', 'static-site-importer' ),
				'href'  => get_permalink( $page ),
			)
		);
	}
}

/**
 * Render the importer block UI.
 *
 * @return string
 */
function static_site_importer_playground_demo_render_block(): string {
	$figma_available = Static_Site_Importer_Figma_Import::zstd_decoder_available();
	$intro           = $figma_available
		? __( 'Capture a public site, upload a static site, ZIP, folder, or Figma file, or paste HTML. Static Site Importer will compile it into a block theme.', 'static-site-importer' )
		: __( 'Capture a public site, upload a static site, ZIP, or folder, or paste HTML. Static Site Importer will compile it into a block theme.', 'static-site-importer' );

	$keeps_html      = static_site_importer_playground_demo_keeps_html();
	$samples         = static_site_importer_playground_demo_samples();
	$kept            = $keeps_html && isset( $_GET['conversion'] ) && 'original_html' === $_GET['conversion']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only preselects a choice in the form.

	ob_start();
	?>
	<div class="ssi-importer" data-static-site-importer data-static-site-importer-rest-url="<?php echo esc_url( rest_url( 'static-site-importer/v1/imports' ) ); ?>" data-static-site-importer-figma-rest-url="<?php echo esc_url( rest_url( 'static-site-importer/v1/import-figma-file' ) ); ?>" data-static-site-importer-home-url="<?php echo esc_url( home_url( '/' ) ); ?>" data-static-site-importer-samples-url="<?php echo esc_url( plugins_url( 'samples/', STATIC_SITE_IMPORTER_PLAYGROUND_DEMO_PATH . 'samples.json' ) ); ?>" data-static-site-importer-figma-available="<?php echo $figma_available ? '1' : '0'; ?>" data-static-site-importer-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>">
		<section class="ssi-importer__panel" aria-labelledby="ssi-importer-title">
			<p class="ssi-importer__eyebrow"><?php esc_html_e( 'Static Site Importer', 'static-site-importer' ); ?></p>
			<h1 id="ssi-importer-title" class="ssi-importer__title"><?php esc_html_e( 'Bring a site into WordPress.', 'static-site-importer' ); ?></h1>
			<p class="ssi-importer__copy"><?php echo esc_html( $intro ); ?></p>

			<form class="ssi-importer__form" data-static-site-importer-form>
				<?php if ( $keeps_html ) : ?>
					<fieldset class="ssi-importer__field ssi-importer__choices">
						<legend class="ssi-importer__label"><?php esc_html_e( 'How to import', 'static-site-importer' ); ?></legend>
						<label class="ssi-importer__choice">
							<input type="radio" name="ssi_conversion" value="original_html" data-static-site-importer-conversion <?php checked( $kept ); ?>>
							<span><strong><?php esc_html_e( 'Keep the original HTML', 'static-site-importer' ); ?></strong> <?php esc_html_e( 'The design stays as it was written, scripts included. Its text and photos become blocks you can edit.', 'static-site-importer' ); ?></span>
						</label>
						<label class="ssi-importer__choice">
							<input type="radio" name="ssi_conversion" value="blocks" data-static-site-importer-conversion <?php checked( ! $kept ); ?>>
							<span><strong><?php esc_html_e( 'Normal conversion', 'static-site-importer' ); ?></strong> <?php esc_html_e( 'The design is rebuilt from WordPress blocks and theme styles.', 'static-site-importer' ); ?></span>
						</label>
					</fieldset>
				<?php endif; ?>

				<?php if ( $samples ) : ?>
					<fieldset class="ssi-importer__field ssi-importer__choices">
						<legend class="ssi-importer__label"><?php esc_html_e( 'Pick a sample design', 'static-site-importer' ); ?></legend>
						<?php foreach ( $samples as $sample ) : ?>
							<label class="ssi-importer__choice">
								<input type="radio" name="ssi_sample" value="<?php echo esc_attr( $sample['id'] ); ?>" data-static-site-importer-sample>
								<span><strong><?php echo esc_html( $sample['title'] ); ?></strong> <?php echo esc_html( $sample['description'] ); ?></span>
							</label>
						<?php endforeach; ?>
						<p class="ssi-importer__capability-notice"><?php esc_html_e( 'Or use your own design below.', 'static-site-importer' ); ?></p>
					</fieldset>
				<?php endif; ?>

				<label class="ssi-importer__field">
					<span class="ssi-importer__label"><?php esc_html_e( 'Capture a public site', 'static-site-importer' ); ?></span>
					<input type="url" name="ssi_source_url" placeholder="https://example.com" autocomplete="url" data-static-site-importer-source-url>
					<?php if ( $keeps_html ) : ?>
						<span class="ssi-importer__capability-notice" hidden data-static-site-importer-kept-notice><?php esc_html_e( 'Keeping the original HTML works with files, a ZIP or pasted HTML. For a public site or a Figma file, choose the normal conversion.', 'static-site-importer' ); ?></span>
					<?php endif; ?>
				</label>

				<fieldset class="ssi-importer__field ssi-importer__dropzone" data-static-site-importer-dropzone>
					<legend class="ssi-importer__label"><?php esc_html_e( 'Drop website source', 'static-site-importer' ); ?></legend>
					<p class="ssi-importer__upload-copy"><?php esc_html_e( 'Drag a folder, ZIP, or static site files here.', 'static-site-importer' ); ?></p>
				</fieldset>

				<fieldset class="ssi-importer__field ssi-importer__upload-controls">
					<legend class="ssi-importer__label"><?php esc_html_e( 'Choose website source', 'static-site-importer' ); ?></legend>
					<div class="ssi-importer__upload-row" role="group" aria-label="<?php echo esc_attr( __( 'Upload source type', 'static-site-importer' ) ); ?>">
						<button type="button" class="ssi-importer__upload-button" data-static-site-importer-upload-files><?php esc_html_e( 'File(s)', 'static-site-importer' ); ?></button>
						<button type="button" class="ssi-importer__upload-button" data-static-site-importer-upload-folder><?php esc_html_e( 'Folder', 'static-site-importer' ); ?></button>
						<button type="button" class="ssi-importer__upload-button" data-static-site-importer-upload-figma<?php echo $figma_available ? '' : ' disabled aria-disabled="true"'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static attributes. ?>><?php esc_html_e( 'Figma', 'static-site-importer' ); ?></button>
						<input type="file" name="ssi_static_upload[]" accept=".zip,application/zip,.html,.htm,text/html,text/css,text/javascript,application/javascript,application/json,application/xml,text/xml,image/*,font/*" multiple hidden data-static-site-importer-source-files>
						<input type="file" name="ssi_static_directory[]" multiple webkitdirectory hidden data-static-site-importer-source-directory>
						<input type="file" name="ssi_figma_file" accept=".fig" hidden data-static-site-importer-source-figma-file<?php echo $figma_available ? '' : ' disabled'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static attribute. ?>>
					</div>
					<p class="ssi-importer__selected" aria-live="polite" hidden data-static-site-importer-selected></p>
					<?php if ( ! $figma_available ) : ?>
						<p class="ssi-importer__capability-notice" data-static-site-importer-figma-unavailable><?php esc_html_e( 'Figma import requires zstd support, which is unavailable in this runtime. Other source types remain available.', 'static-site-importer' ); ?></p>
					<?php endif; ?>
				</fieldset>

				<details class="ssi-importer__field">
					<summary class="ssi-importer__label"><?php esc_html_e( 'Paste HTML', 'static-site-importer' ); ?></summary>
					<textarea name="ssi_html" rows="6" data-static-site-importer-source-html></textarea>
				</details>

				<p class="ssi-importer__capability-notice"><?php esc_html_e( 'This is a temporary WordPress in your browser. It is gone when you close or reload the tab, and it does not send email.', 'static-site-importer' ); ?></p>
				<p class="ssi-importer__capability-notice"><?php esc_html_e( 'Importing a design again replaces its pages here, with the changes you made in them.', 'static-site-importer' ); ?></p>
				<button type="button" class="ssi-importer__submit" data-static-site-importer-submit><?php esc_html_e( 'Generate WordPress Website', 'static-site-importer' ); ?></button>
			</form>
		</section>

		<section class="ssi-importer__report" aria-live="polite" hidden data-static-site-importer-status>
			<p hidden data-static-site-importer-progress></p>
			<div class="ssi-importer__result" hidden data-static-site-importer-result>
				<div class="ssi-importer__upload-row">
					<a class="ssi-importer__link" href="<?php echo esc_url( home_url( '/' ) ); ?>" data-static-site-importer-view-site><?php esc_html_e( 'View the site', 'static-site-importer' ); ?></a>
					<a class="ssi-importer__link" href="<?php echo esc_url( admin_url( 'admin-post.php?action=static_site_importer_demo_edit_home' ) ); ?>" data-static-site-importer-edit-home><?php esc_html_e( 'Edit the home page', 'static-site-importer' ); ?></a>
				</div>
				<ul data-static-site-importer-notes></ul>
			</div>
			<details class="ssi-importer__report-details">
				<summary><?php esc_html_e( 'Import report', 'static-site-importer' ); ?></summary>
				<textarea rows="10" readonly hidden aria-label="<?php esc_attr_e( 'Import report', 'static-site-importer' ); ?>" data-static-site-importer-report></textarea>
			</details>
		</section>
	</div>
	<?php

	return (string) ob_get_clean();
}
