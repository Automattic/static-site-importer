<?php
/**
 * Capture evidence names this importer reads from a website artifact.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one place SSI names capture evidence written into captured HTML.
 *
 * Blocks Engine owns the producer-neutral capture vocabulary: any capture
 * producer writes these names, and every consumer reads them. The contract is
 * Automattic/blocks-engine php-transformer `docs/contracts/capture-evidence.md`,
 * published as `Contract\CaptureEvidence`. Every attribute and class shares
 * one prefix, `data-blocks-engine-capture-` (classes too: `blocks-engine-*`
 * classes are engine-generated, so capture classes stay outside them); values
 * and semantics belong to the contract.
 *
 * The literals stand in until the locked Blocks Engine package ships
 * `Contract\CaptureEvidence`; then each constant points at its Blocks Engine
 * counterpart and this holder stays the single SSI reference.
 */
final class Static_Site_Importer_Capture_Evidence {

	/** Marker on the script that selects a device document and activates its styles and viewport. */
	public const DEVICE_SELECTION = 'data-blocks-engine-capture-device-selection';

	/** Marker on the script that applies the selected device document's `<body>` attributes. */
	public const DEVICE_BODY = 'data-blocks-engine-capture-device-body';

	/** Device document key the selection script stamps on `<html>`. */
	public const SELECTED_DOCUMENT = 'data-blocks-engine-capture-selected-document';

	/** Device document key of a reconciled document wrapper the body script overlays. */
	public const DEVICE_DOCUMENT = 'data-blocks-engine-capture-device-document';

	/** Device document key recorded on `<html>` when that document has no viewport. */
	public const DOCUMENT_UNAVAILABLE = 'data-blocks-engine-capture-document-unavailable';

	/** Device document key an inert device stylesheet belongs to. */
	public const DEVICE_STYLE = 'data-blocks-engine-capture-device-style';

	/** Original `media` of an inert device stylesheet. */
	public const SOURCE_MEDIA = 'data-blocks-engine-capture-source-media';

	/** Classes of the document root that only a dropped startup script set, so content they hide stays readable. */
	public const SCRIPT_CLASS = 'data-blocks-engine-capture-script-class';

	/** Provider of a source member sign-in control. */
	public const MEMBER_LOGIN = 'data-blocks-engine-capture-member-login';

	/** Class prefix for a member sign-in control: `<prefix><provider>`, kept by block conversion. */
	public const MEMBER_LOGIN_CLASS_PREFIX = 'data-blocks-engine-capture-member-login-';

	/**
	 * A selector without its zero-specificity device-document gates.
	 *
	 * A device capture scopes every rule of a device stylesheet behind
	 * `:where([data-blocks-engine-capture-device-document="desktop"])`, which
	 * the imported document keeps on its device wrapper. The gate says which
	 * document a rule belongs to, not which element it styles, so
	 * `:where([…="desktop"]) .paint` owns the same subject as `.paint`.
	 *
	 * @param string $selector One selector from a rule's selector list.
	 * @return string
	 */
	public static function without_device_document_gate( string $selector ): string {
		$predicate = '\\[\\s*' . preg_quote( self::DEVICE_DOCUMENT, '/' ) . '\\s*=\\s*(?:"[^"\\r\\n]*"|\'[^\'\\r\\n]*\')\\s*\\]';
		return trim( (string) preg_replace( '/:where\\(\\s*' . $predicate . '(?:\\s*,\\s*' . $predicate . ')*\\s*\\)\\s*/i', '', $selector ) );
	}

	/**
	 * Inline every name this holder defines into PHP source as a literal.
	 *
	 * Generated themes and companion plugins carry their own copy of a runtime
	 * and run without this plugin, so the copy cannot reference this class.
	 *
	 * @param string $source PHP source referencing `Static_Site_Importer_Capture_Evidence::<NAME>`.
	 * @return string
	 */
	public static function inline( string $source ): string {
		$literals = array();
		foreach ( ( new ReflectionClass( self::class ) )->getConstants() as $name => $value ) {
			$literals[ self::class . '::' . $name ] = var_export( $value, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Generates PHP source.
		}

		return strtr( $source, $literals );
	}
}
