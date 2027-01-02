<?php
/**
 * The import mode that keeps a design's own HTML.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\BlocksEngine\PhpTransformer\OriginalHtml\OriginalHtmlSite;

/**
 * Imports a site as its original HTML with core blocks inside.
 *
 * The native conversion rebuilds a design from blocks and theme styles. With
 * `conversion: "original_html"` this class carries the design instead: Blocks
 * Engine puts each section in one `core/html` block with core blocks in it, the
 * styles and scripts stay files of the theme, and a small theme prints each page
 * as the design wrote it. Nothing here runs unless the option asks for it.
 */
final class Static_Site_Importer_Original_Html_Import {

	public const CONVERSION = 'original_html';

	/** Post meta naming the design file a page came from. The generated theme reads it. */
	public const PAGE_META_KEY = '_imported_design_page';

	/** Marks the design's own icon in the media library. The generated theme reads it. */
	public const ICON_META_KEY = '_imported_design_icon';

	/** Where Jetpack looks for a page's description. The generated theme prints it from there. */
	public const DESCRIPTION_META_KEY = 'advanced_seo_description';

	public const UNAVAILABLE = 'static_site_importer_original_html_unavailable';
	public const REPORT_KEY  = 'conversion';

	private const THEME_SOURCE = __DIR__ . '/original-html-theme';

	/** What WordPress and its plugins add after the import, by the look of the design it gets, and its plain look when the design has no clear one. */
	private const SCOPE = ':is(.imported-design-added,.wp-site-blocks main)';
	private const ADDED = array(
		'width'   => array(
			'selectors' => array( '.imported-design-added', '.wp-site-blocks main.is-layout-constrained', '.wp-site-blocks > .is-layout-constrained' ),
			'plain'     => '',
		),
		'title'   => array(
			'selectors' => array( self::SCOPE . ' :is(h1,.wp-block-post-title):not(.wp-block-query *,.wp-block-post-template *)' ),
			'plain'     => '',
		),
		'heading' => array(
			'selectors' => array( '.imported-design-added :is(h2,h3,h4,h5,h6):not(.wp-block-post-title)', '.wp-site-blocks main .wp-block-heading:not(h1,.wp-block-post-title)', self::SCOPE . ' :is(.wp-block-query,.wp-block-post-template) .wp-block-post-title' ),
			'plain'     => '',
		),
		'button'  => array(
			'selectors' => array( ':root:root:root ' . self::SCOPE . ' :is(.wp-element-button,[type=submit]):not(.is-style-outline *,.wc-block-components-notice-banner *)' ),
			'plain'     => 'background:none;color:inherit;border:1px solid;border-radius:0;padding:.7em 1.4em;font:inherit;text-decoration:none',
		),
		'field'   => array(
			'selectors' => array( ':root:root:root ' . self::SCOPE . ' :is(' . self::FIELDS . ')' ),
			'plain'     => 'border:1px solid;font-family:inherit',
		),
	);

	/** Fields someone writes in or chooses from. */
	private const FIELDS = 'input:not(.wc-block-components-quantity-selector__input,[type=checkbox],[type=radio],[type=range],[type=color],[type=file],[type=image],[type=submit],[type=button],[type=reset]),textarea,select';
	private const PHOTO  = '/\.(?:avif|gif|jpe?g|png|webp)$/i';
	private const ICON   = '/\.(?:gif|ico|jpe?g|png|webp)$/i';

	/** @var array<string,mixed> Journaled materialization state. */
	private array $state;

	/** @var array<int,int> Pages that were not of this mode before. */
	private array $taken_over = array();

	/** @var array<string,array{id:int,url:string}|null> Photos already in the media library, by path. */
	private array $photos = array();

	/** @var array<string,array{format:?string,date:string}> Where articles go and their local dates, by source path. */
	private array $articles = array();

	/** The design's own icon in the media library, or 0. */
	private int $icon = 0;

	/** Whether WordPress receives what the design's forms send. */
	private bool $forms_stored = false;

	/**
	 * @param array<string,array<string,mixed>> $files  Admitted files by path in the site.
	 * @param array<string,mixed>               $args   Normalized import arguments.
	 * @param object|null                       $reader Canonical source payload reader.
	 * @param array<string,string>              $feeds  Text of the site's feeds by path. They are read and never published.
	 */
	private function __construct( private readonly array $files, private readonly array $args, private readonly ?object $reader, private readonly array $feeds ) {
		$this->state = array(
			'args'        => $args,
			'rollback'    => array(),
			'applied'     => array(
				'posts'       => array(),
				'attachments' => array(),
				'files'       => array(),
			),
			'diagnostics' => array(),
		);
	}

	/** @param array<string,mixed> $input Raw import input. */
	public static function is_requested( array $input ): bool {
		return self::CONVERSION === ( $input['conversion'] ?? '' );
	}

	/**
	 * Why this import cannot keep the original HTML, or '' when it can.
	 *
	 * @param array<string,mixed> $input     Raw import input.
	 * @param string              $type      Source type.
	 * @param string              $operation plan or apply.
	 */
	public static function unavailable_reason( array $input, string $type, string $operation ): string {
		$args = Static_Site_Importer_Website_Artifact_Import_Input::normalize( $input );
		return match ( true ) {
			! class_exists( OriginalHtmlSite::class ) => 'the installed Blocks Engine does not include it',
			// The pages hold raw HTML and the theme prints the design's scripts.
			! ( defined( 'WP_CLI' ) && WP_CLI ) && ! current_user_can( 'unfiltered_html' ) => 'this user may not publish unfiltered HTML',
			! in_array( $type, array( 'html', 'files', 'zip' ), true ) => sprintf( 'it does not support %s sources yet', $type ),
			'apply' !== $operation => 'it does not support plans yet',
			Static_Site_Importer_Import_Destination::GENERATED_THEME !== $args['destination'] => 'it always makes its own theme',
			'block' !== $args['theme_materialization'] => 'it always makes a block theme',
			! empty( $input['pages'] ) || ! empty( $input['page_routes'] ) => 'it always imports every page at its own address',
			default => '',
		};
	}

	/** @return array<string,mixed> The finding that says the normal conversion was used instead. */
	public static function unavailable_finding( string $reason ): array {
		return array(
			'code'        => self::UNAVAILABLE,
			'type'        => 'static-site-importer',
			'severity'    => 'warning',
			'stage'       => 'conversion',
			'reason_code' => 'original_html_unavailable',
			'message'     => sprintf( 'The original HTML could not be kept because %s, so the normal conversion to blocks was used.', $reason ),
		);
	}

	/**
	 * Import one normalized website artifact.
	 *
	 * @param array<string,mixed> $artifact Website artifact.
	 * @param array<string,mixed> $args     Normalized import arguments.
	 * @param object|null         $reader   Canonical source payload reader.
	 * @return array<string,mixed>|WP_Error Import result, before the response envelope.
	 */
	public static function run( array $artifact, array $args, ?object $reader = null ) {
		$admission = Static_Site_Importer_Content_Policy::admit_artifact( $artifact, $reader );
		if ( is_wp_error( $admission ) ) {
			return $admission;
		}
		$feeds    = self::feeds( $artifact, $reader );
		$artifact = $admission['artifact'];
		$args     = Static_Site_Importer_Content_Policy::with_intake_findings( $args, $admission['findings'] );
		$files    = self::site_files( $artifact );
		if ( is_wp_error( $files ) ) {
			return $files;
		}

		if ( '' === trim( $args['site_title'] ) ) {
			$args['site_title'] = Static_Site_Importer_Site_Identity::site_title_from_website_artifact( $artifact, $reader );
		}
		$identity     = Static_Site_Importer_Site_Identity::resolve(
			array(
				'slug'           => $args['slug'],
				'name'           => $args['name'],
				'site_title'     => $args['site_title'],
				'destination'    => $args['destination'],
				'artifact'       => $artifact,
				'payload_reader' => $reader,
			),
			true
		);
		$args['slug'] = $identity['slug'];
		$args['name'] = $identity['name'];
		$destination  = Static_Site_Importer_Import_Destination::normalize( $args );
		if ( is_wp_error( $destination ) ) {
			return $destination;
		}
		if ( is_dir( $destination['theme_dir'] ) && ! $args['overwrite'] ) {
			return new WP_Error( 'static_site_importer_original_html_theme_exists', sprintf( 'Theme "%s" was already imported. Import with overwrite to replace it.', $destination['slug'] ) );
		}

		return ( new self( $files, $args, $reader, $feeds ) )->materialize( $destination );
	}

	/**
	 * The files of the site by their path from its root.
	 *
	 * @param array<string,mixed> $artifact Admitted artifact.
	 * @return array<string,array<string,mixed>>|WP_Error
	 */
	private static function site_files( array $artifact ) {
		$entry   = Static_Site_Importer_Site_Identity::normalize_route_path( (string) ( $artifact['entrypoint'] ?? '' ) );
		$root    = str_contains( $entry, '/' ) ? substr( $entry, 0, (int) strrpos( $entry, '/' ) + 1 ) : '';
		$reports = Static_Site_Importer_Request_Bundle::declared_reports( is_array( $artifact['reports'] ?? null ) ? $artifact['reports'] : array() );
		$files   = array();
		foreach ( $artifact['files'] as $file ) {
			$path = ltrim( str_replace( '\\', '/', (string) $file['path'] ), '/' );
			if ( Static_Site_Importer_Request_Bundle::is_declared_report( (string) $file['path'], $reports ) || ! str_starts_with( $path, $root ) || in_array( '..', explode( '/', $path ), true ) ) {
				continue;
			}
			$files[ substr( $path, strlen( $root ) ) ] = $file;
		}
		$name = substr( $entry, strlen( $root ) );
		if ( ! isset( $files[ $name ] ) || ! preg_match( '/\.html?$/i', $name ) ) {
			return new WP_Error( 'static_site_importer_original_html_entry_missing', 'Keeping the original HTML needs an HTML home page.' );
		}
		if ( ! isset( $files['index.html'] ) ) {
			// The compiler takes index.html as the home page.
			$files['index.html'] = $files[ $name ];
			unset( $files[ $name ] );
		}
		return $files;
	}

	/**
	 * What the site's feeds say. A feed is not published, because browsers open it as a document,
	 * but it names the site's articles.
	 *
	 * @param array<string,mixed> $artifact Artifact as it was sent.
	 * @return array<string,string>
	 */
	private static function feeds( array $artifact, ?object $reader ): array {
		$files = self::site_files( $artifact );
		$feeds = array();
		foreach ( is_wp_error( $files ) ? array() : $files as $path => $file ) {
			if ( ! preg_match( '/\.(?:xml|rss|atom)$/i', $path ) ) {
				continue;
			}
			$content = Static_Site_Importer_Content_Policy::file_bytes( $file, $reader );
			if ( is_string( $content ) ) {
				$feeds[ $path ] = $content;
			}
		}
		return $feeds;
	}

	/** @return string|WP_Error */
	private function bytes( string $path ) {
		$bytes = Static_Site_Importer_Content_Policy::file_bytes( $this->files[ $path ], $this->reader );
		return $bytes ?? new WP_Error( 'static_site_importer_original_html_file_unreadable', sprintf( 'The file %s has no content.', $path ), array( 'path' => $path ) );
	}

	/**
	 * Write the theme, photos and pages, or put everything back.
	 *
	 * @param array<string,mixed> $destination Resolved theme destination.
	 * @return array<string,mixed>|WP_Error
	 */
	private function materialize( array $destination ) {
		$filtered = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $filtered ) {
			kses_remove_filters();
		}
		// WordPress takes a site for used once a page is published. Until the import is finished its sample pages are still nobody's.
		$keep = static fn( $value, $old ) => $old;
		add_filter( 'pre_update_option_fresh_site', $keep, 10, 2 );
		try {
			try {
				$result = $this->write( $destination );
			} catch ( Throwable $error ) {
				$result = new WP_Error( 'static_site_importer_original_html_failed', $error->getMessage() );
			}
			if ( is_wp_error( $result ) ) {
				$this->undo();
				$data = $result->get_error_data();
				$result->add_data( ( is_array( $data ) ? $data : array() ) + array( 'rolled_back' => empty( $this->state['rollback']['partial'] ) ) );
			}
		} finally {
			remove_filter( 'pre_update_option_fresh_site', $keep );
			// Undoing saves the owner's pages as well, so the filter waits for it.
			if ( $filtered ) {
				kses_init_filters();
			}
		}
		if ( ! is_wp_error( $result ) ) {
			update_option( 'fresh_site', '0', false );
		}
		return $result;
	}

	/** Put back everything that was written. */
	private function undo(): void {
		$before = array_column( array_column( $this->state['rollback']['posts'] ?? array(), 'post' ), 'post_name' );
		self::with_slugs( $before, fn() => Static_Site_Importer_Persistence_Journal::rollback( $this->state ) );
		$this->restore_dates();
		foreach ( $this->taken_over as $id ) {
			delete_post_meta( $id, self::PAGE_META_KEY );
		}
	}

	/**
	 * Put back what WordPress changes by itself when pages are saved.
	 *
	 * Undoing saves the old pages once more. The day of that would make an untouched
	 * sample page look like the owner's, and stop the next import.
	 */
	private function restore_dates(): void {
		global $wpdb;
		foreach ( $this->state['rollback']['posts'] ?? array() as $id => $before ) {
			if ( empty( $before['existing'] ) || ! get_post( $id ) ) {
				continue;
			}
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- WordPress always writes the present day here.
				$wpdb->posts,
				array_intersect_key( $before['post'], array_flip( array( 'post_modified', 'post_modified_gmt' ) ) ),
				array( 'ID' => $id )
			);
			clean_post_cache( $id );
		}
	}

	/**
	 * @param array<string,mixed> $destination Resolved theme destination.
	 * @return array<string,mixed>|WP_Error
	 */
	private function write( array $destination ) {
		$site = $this->compile( $destination, null );
		if ( is_wp_error( $site ) ) {
			return $site;
		}
		$seeds = $this->args['remove_default_content'] ? Static_Site_Importer_Default_Content::discover() : array();
		$pages = $this->plan_pages( $site['pages'], $destination, $seeds );
		if ( is_wp_error( $pages ) ) {
			return $pages;
		}

		$theirs = self::file_not_ours( $destination['theme_dir'], array_keys( $this->theme_files( $site ) ) );
		if ( '' !== $theirs ) {
			return new WP_Error( 'static_site_importer_original_html_file_not_ours', sprintf( 'The design has a file %s, and the theme already has one that no import made. Move or rename it, and import again.', $theirs ), array( 'path' => $theirs ) );
		}

		// The same permissions as for any other import, with the home page set by this one.
		$allowed = Static_Site_Importer_Current_Site_Capabilities::check_plan(
			array(
				'resolved'        => array(
					'writes'     => array( array() ),
					'operations' => array( 'front_page' ),
				),
				'ordered_pages'   => $pages,
				'default_content' => $seeds,
				'args'            => $this->args,
			)
		);
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		// Whether forms are received decides what the pages may say about them.
		$this->connect_forms( (int) ( $site['counts']['form'] ?? 0 ) );

		// Photos go to the media library first, so that the blocks name them.
		$site = Static_Site_Importer_Route_Slug_Reservation::during(
			array_values( array_map( static fn( array $page ): array => $page + array( 'parent_source_path' => $page['parent'] ), $pages ) ),
			fn() => $this->compile( $destination, fn( string $path ): ?array => $this->photo( $path, $destination['theme_dir'] ) )
		);
		if ( is_wp_error( $site ) ) {
			return $site;
		}
		$this->icon( $site['icons'], $destination['theme_dir'] );
		$files = $this->write_theme( $site, $destination );
		if ( is_wp_error( $files ) ) {
			return $files;
		}
		$ids = self::with_slugs( array_column( $pages, 'slug' ), fn() => $this->write_pages( $site['pages'], $pages, $destination['slug'] ) );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		$cleanup = $this->clean_up( $site, $destination, $ids, $files );
		if ( is_wp_error( $cleanup ) ) {
			return $cleanup;
		}
		if ( $this->args['activate'] ) {
			$activated = $this->activate( $destination['slug'], $ids['index.html'], $site );
			if ( is_wp_error( $activated ) ) {
				return $activated;
			}
		}
		$result = $this->result( $site, $destination, $ids, $files, $cleanup );
		foreach ( $site['photo_alts'] as $path => $alt ) {
			$photo = $this->photos[ $path ]['id'] ?? 0;
			// Words the owner gave a photo stay.
			if ( $photo && '' === (string) get_post_meta( $photo, '_wp_attachment_image_alt', true ) ) {
				update_post_meta( $photo, '_wp_attachment_image_alt', wp_slash( $alt ) );
			}
		}
		// Cleaning up comes last: it is the one step that cannot be undone.
		if ( $seeds ) {
			Static_Site_Importer_Default_Content::remove( $seeds );
		}
		return $result;
	}

	/**
	 * @param array<string,mixed> $destination Resolved theme destination.
	 * @return array<string,mixed>|WP_Error
	 */
	private function compile( array $destination, ?Closure $photo ) {
		$sources = array();
		foreach ( array_keys( $this->files ) as $path ) {
			$content = null;
			if ( preg_match( '/\.(?:html?|css|m?js)$/i', $path ) ) {
				$content = $this->bytes( $path );
				if ( is_wp_error( $content ) ) {
					return $content;
				}
			}
			$sources[ $path ] = $content;
		}
		$options = array(
			'asset_base'      => trailingslashit( wp_make_link_relative( $destination['theme_uri'] ) ) . 'assets/',
			'page_base'       => trailingslashit( wp_make_link_relative( home_url( '/' ) ) ),
			'slug'            => self::slug( ... ),
			'forms_connected' => $this->forms_stored,
			'feeds'           => $this->feeds,
			'article'         => fn( array $article ): ?string => $this->article_address( $article, $destination['slug'] ),
		);
		if ( ! function_exists( 'imported_design_safe_attribute' ) ) {
			require_once self::THEME_SOURCE . '/attributes.php';
		}
		// An element with an attribute the theme would not print stays HTML.
		$options['keeps'] = static fn( string $tag, string $name, string $value ): bool => imported_design_safe_attribute( $tag, $name, $value ) === $value;
		if ( null !== $photo ) {
			$options['photo'] = $photo;
		}
		return ( new OriginalHtmlSite() )->compile( $sources, $options );
	}

	/** @return array{id:int,url:string}|null The media library's copy of a photo. */
	private function photo( string $path, string $theme_dir, string $kinds = self::PHOTO ): ?array {
		if ( array_key_exists( $path, $this->photos ) ) {
			return $this->photos[ $path ];
		}
		$this->photos[ $path ] = null;
		if ( ! isset( $this->files[ $path ] ) || ! preg_match( $kinds, $path ) ) {
			return null;
		}
		$bytes = $this->bytes( $path );
		if ( is_wp_error( $bytes ) ) {
			return null;
		}
		$attachment = Static_Site_Importer_Media_Library_Materializer::plan_image_attachment( $theme_dir, 'assets/' . $path, $bytes, '' );
		if ( $attachment['created'] ) {
			$this->state['applied']['attachments'][] = $attachment['id'];
		}
		// The design's own file, not the smaller copy WordPress makes of a very large one.
		$url = $attachment['id'] > 0 ? wp_get_original_image_url( $attachment['id'] ) : false;
		$url = $attachment['id'] > 0 && ! $url ? wp_get_attachment_url( $attachment['id'] ) : $url;
		if ( is_string( $url ) ) {
			$this->photos[ $path ] = array(
				'id'  => $attachment['id'],
				'url' => wp_parse_url( $url, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST ) ? wp_make_link_relative( $url ) : $url,
			);
		}
		return $this->photos[ $path ];
	}

	/**
	 * Put the design's icon in the media library, for WordPress to use as the site's.
	 *
	 * @param array<int,string> $icons Icon files of the design.
	 */
	private function icon( array $icons, string $theme_dir ): void {
		foreach ( $icons as $path ) {
			$this->icon = $this->photo( $path, $theme_dir, self::ICON )['id'] ?? 0;
			if ( $this->icon ) {
				return;
			}
		}
		if ( $icons ) {
			$this->state['diagnostics'][] = array(
				'type'        => 'static-site-importer',
				'stage'       => 'identity',
				'reason_code' => 'original_html_icon_only_in_theme',
				'code'        => 'static_site_importer_original_html_icon_only_in_theme',
				'severity'    => 'info',
				'source_path' => $icons[0],
				'message'     => sprintf( 'Visitors see the design\'s icon, %s. WordPress takes no icon of this kind as the site\'s own, so its settings show none.', $icons[0] ),
			);
		}
	}

	/**
	 * The address an article has as a post, or null when it has to stay a page.
	 *
	 * @param array<string,mixed> $article Article of the design: `source_path`, `slug` and `date`.
	 */
	private function article_address( array $article, string $theme ): ?string {
		$source = $article['source_path'];
		if ( ! isset( $this->articles[ $source ] ) ) {
			$own     = $this->own_page( $theme, $source );
			$earlier = $own ? get_post( $own ) : null;
			$date    = match ( true ) {
				null === $article['date'] => $earlier->post_date ?? current_time( 'mysql' ),
				10 === strlen( $article['date'] ) => $article['date'] . ' 00:00:00',
				default => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) strtotime( $article['date'] ) ) ),
			};
			// A post dated later than now would be hidden from visitors. One day is a matter of time zones.
			$later  = $date > gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) . ' UTC' ) + DAY_IN_SECONDS );
			$format = self::post_format();
			$known  = str_contains( $format, '%postname%' ) && ! preg_match( '/%(?!(?:year|monthnum|day|hour|minute|second|postname)%)\w+%/', $format );
			if ( $later || ! $known ) {
				$this->state['diagnostics'][] = array(
					'type'        => 'static-site-importer',
					'code'        => 'static_site_importer_original_html_article_kept_as_page',
					'severity'    => 'warning',
					'source_path' => $source,
					'message'     => $later
						? 'The article has a date still to come, and WordPress would hide such a post. It stays a page.'
						: 'The address of a post cannot be known beforehand with this site\'s permalinks, so the article stays a page.',
				);
			}
			$this->articles[ $source ] = array(
				'format' => $later || ! $known ? null : $format,
				'date'   => min( $date, current_time( 'mysql' ) ),
			);
		}
		$planned = $this->articles[ $source ];
		return null === $planned['format'] ? null : self::post_path( $planned['format'], $planned['date'], $article['slug'] );
	}

	/** How the site makes the addresses of its posts, or will once the design is active. */
	private static function post_format(): string {
		global $wp_rewrite;
		return $wp_rewrite->using_permalinks() ? (string) $wp_rewrite->permalink_structure : '/%postname%/';
	}

	private static function post_path( string $format, string $date, string $slug ): string {
		return trim( strtr( $format, array_combine( array( '%year%', '%monthnum%', '%day%', '%hour%', '%minute%', '%second%' ), (array) preg_split( '/[-: ]/', $date ) ) + array( '%postname%' => $slug ) ), '/' );
	}

	/**
	 * The page or post at an address, also one that is not public yet.
	 *
	 * For a post that is any other of its name: WordPress renames one of the two when it is saved again, whatever their dates.
	 */
	private static function holder( string $path, string $slug, bool $is_post = false ): ?WP_Post {
		$post = Static_Site_Importer_Route_Occupant::find( $slug, 'post' );
		if ( $is_post && $post ) {
			return $post;
		}
		return Static_Site_Importer_Route_Occupant::find( $path, 'page' ) ?? ( $post && self::post_path( self::post_format(), $post->post_date, $slug ) === $path ? $post : null );
	}

	/**
	 * Find the page each design page replaces, before anything is written.
	 *
	 * @param array<int,array<string,mixed>> $pages Compiled pages.
	 * @param array<string,mixed>            $destination Resolved theme destination.
	 * @param array<string,mixed>            $seeds Untouched pages WordPress was installed with.
	 * @return array<string,array<string,mixed>>|WP_Error Planned pages by source path.
	 */
	private function plan_pages( array $pages, array $destination, array $seeds ) {
		$own     = array();
		$wanted  = array();
		$planned = array();
		// An overwritten theme may be one the normal conversion made. Its pages are the importer's as well.
		$converted = self::converted_pages( $destination['theme_dir'] );
		foreach ( $pages as $page ) {
			$source                           = (string) $page['source_path'];
			$original                         = ltrim( str_replace( '\\', '/', (string) $this->files[ $source ]['path'] ), '/' );
			$made                             = $this->own_page( $destination['slug'], $source );
			$own[ $source ]                   = $made ? $made : (int) array_search( $original, $converted, true );
			$wanted[ (string) $page['path'] ] = true;
			if ( $own[ $source ] && ! $this->args['overwrite'] ) {
				return new WP_Error(
					'static_site_importer_original_html_pages_exist',
					sprintf( 'The page %1$d was made from %2$s by an earlier import and may have been changed since. Import with overwrite to replace the pages of that import.', $own[ $source ], $source ),
					array(
						'path'    => $source,
						'post_id' => $own[ $source ],
					)
				);
			}
		}
		$converted = array_diff_key( $converted, array_flip( $own ) );
		foreach ( $pages as $page ) {
			$source   = (string) $page['source_path'];
			$existing = $own[ $source ];
			$path     = (string) $page['path'];
			$slug     = '' === $path ? self::front_slug( $existing, $wanted, $own ) : (string) $page['slug'];
			$holder   = '' === $path ? null : self::holder( $path, $slug, null !== $page['article'] );
			$reason   = 'reconciliation_identity_match';
			// A page of this design that has the address now gets its own back further on. A photo is shown nowhere by its name.
			if ( $holder && ! in_array( (int) $holder->ID, $own, true ) ) {
				$is_seed = Static_Site_Importer_Default_Content::is_untouched_seed( $seeds, $holder );
				if ( $existing || ! ( isset( $converted[ $holder->ID ] ) || $is_seed ) ) {
					return new WP_Error(
						'static_site_importer_original_html_address_taken',
						null !== $page['article'] && 'post' === $holder->post_type
							? sprintf( 'The name %s already belongs to another post (%d). Two posts cannot have the same name, also when their dates differ.', $slug, $holder->ID )
							: sprintf( 'The address /%s/ already belongs to another page (%d).', $path, $holder->ID ),
						array(
							'path'    => $source,
							'post_id' => $holder->ID,
						)
					);
				}
				$existing = (int) $holder->ID;
				$reason   = $is_seed ? 'default_content_seed_match' : $reason;
			}
			$plan = array(
				'reconciliation_identity'  => $source,
				'source_path'              => $source,
				'route'                    => array( 'path' => $path ),
				'post_type'                => null === $page['article'] ? 'page' : 'post',
				'slug'                     => $slug,
				'path'                     => $path,
				'parent'                   => (string) $page['parent'],
				'planned_existing_id'      => 0,
				'materialized_post_status' => $this->args['post_status'] ?? 'publish',
			);
			$post = $existing ? get_post( $existing ) : null;
			if ( $post instanceof WP_Post ) {
				$plan = Static_Site_Importer_Site_Plan_Preparation::plan_existing_page( $this->state, $plan, $post, $reason );
			}
			if ( ! empty( $plan['skip_materialization'] ) ) {
				return new WP_Error(
					'static_site_importer_original_html_page_protected',
					sprintf( 'The page %d is protected, so %s cannot replace it.', $existing, $source ),
					array(
						'path'    => $source,
						'post_id' => $existing,
					)
				);
			}
			$planned[ $source ] = $plan;
		}
		return $planned;
	}

	/**
	 * Let pages have the names planned for them.
	 *
	 * WordPress gives a page another name when its own is still held by a page that
	 * moves later in the same import, or by a photo, which has no address to defend.
	 *
	 * @template T
	 * @param array<int,string> $slugs    Names that were checked before.
	 * @param callable(): T     $callback Work that saves the pages.
	 * @return T
	 */
	private static function with_slugs( array $slugs, callable $callback ) {
		$keep = static fn( $override, $slug, $id, $status, $type ) => in_array( $type, array( 'page', 'post' ), true ) && in_array( $slug, $slugs, true ) ? $slug : $override;
		add_filter( 'pre_wp_unique_post_slug', $keep, 10, 5 );
		try {
			return $callback();
		} finally {
			remove_filter( 'pre_wp_unique_post_slug', $keep, 10 );
		}
	}

	/** The page an earlier import in this mode made from the same file, or 0. */
	private function own_page( string $theme, string $source ): int {
		$found = get_posts(
			array(
				'post_type'   => array( 'page', 'post' ),
				'post_status' => 'any',
				'numberposts' => 1,
				'fields'      => 'ids',
				'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One lookup per imported page.
					array(
						'key'   => self::PAGE_META_KEY,
						'value' => $source,
					),
					array(
						'key'   => '_static_site_importer_provenance',
						'value' => self::provenance( $theme, $source ),
					),
				),
			)
		);
		return (int) ( $found[0] ?? 0 );
	}

	/**
	 * Pages the normal conversion made for this theme.
	 *
	 * Both the theme's manifest and the page itself must say so, and a page the
	 * owner protects stays theirs.
	 *
	 * @return array<int,string> Source path by page id.
	 */
	private static function converted_pages( string $theme_dir ): array {
		$rows  = self::earlier_manifest( $theme_dir )['desired']['pages'] ?? array();
		$pages = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$post = is_array( $row ) && (int) ( $row['materialized_post_id'] ?? 0 ) > 0 ? get_post( (int) $row['materialized_post_id'] ) : null;
			if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, array( 'page', 'post' ), true ) || 'trash' === $post->post_status || Static_Site_Importer_Protected_Page_Policy::is_protected_page( $post ) ) {
				continue;
			}
			$provenance = json_decode( (string) get_post_meta( $post->ID, '_static_site_importer_provenance', true ), true );
			if ( is_array( $provenance ) && 'static-site-importer/page-provenance/v1' === ( $provenance['schema'] ?? '' ) && ( $provenance['source_path'] ?? null ) === ( $row['source_path'] ?? '' ) ) {
				$pages[ $post->ID ] = (string) $row['source_path'];
			}
		}
		return $pages;
	}

	/**
	 * A name for the home page. It is shown at the site's root, so any free one will do.
	 *
	 * @param array<string,true> $wanted Addresses of the design's other pages.
	 * @param array<string,int>  $own    Pages this import writes, by source path.
	 */
	private static function front_slug( int $existing, array $wanted, array $own ): string {
		for ( $number = 1; ; ++$number ) {
			$slug   = 1 === $number ? 'home' : 'home-' . $number;
			$holder = self::holder( $slug, $slug );
			if ( ! isset( $wanted[ $slug ] ) && ( ! $holder || (int) $holder->ID === $existing || in_array( (int) $holder->ID, $own, true ) ) ) {
				return $slug;
			}
		}
	}

	/** One part of an address, as WordPress will save it: it keeps some names for itself, such as `feed` and numbers. */
	private static function slug( string $name ): string {
		global $wp_rewrite;
		$slug = _truncate_post_slug( sanitize_title( $name ), 190 );
		return 'embed' === $slug || in_array( $slug, (array) $wp_rewrite->feeds, true ) || preg_match( '@^(?:' . preg_quote( $wp_rewrite->pagination_base, '@' ) . ')?\d+$@', $slug ) ? $slug . '-2' : $slug;
	}

	private static function provenance( string $theme, string $source ): string {
		return self::json(
			array(
				'schema'      => 'static-site-importer/page-provenance/v1',
				'conversion'  => self::CONVERSION,
				'theme_slug'  => $theme,
				'source_path' => $source,
			)
		);
	}

	/**
	 * @param array<string,mixed> $site Compiled site.
	 * @return array<string,?string> What the theme's files hold, by path. Null is a file of the design as it is.
	 */
	private function theme_files( array $site ): array {
		$has    = array_fill_keys( array_column( $site['template_parts'], 'slug' ), true );
		$header = isset( $has['header'] ) ? '<!-- wp:template-part {"slug":"header","area":"header"} /-->' . "\n\n" : '';
		$footer = isset( $has['footer'] ) ? "\n\n" . '<!-- wp:template-part {"slug":"footer","area":"footer"} /-->' : '';
		$around = static fn( string $main ): string => $header . '<!-- wp:group {"tagName":"main","layout":{"type":"constrained"}} -->' . "\n" . '<main class="wp-block-group">' . $main . '</main>' . "\n" . '<!-- /wp:group -->' . $footer . "\n";
		$name   = Static_Site_Importer_Generated_File::comment_header_value( $this->args['name'] );
		$writes = array(
			'style.css'                       => "/*\nTheme Name: {$name}\nDescription: An imported design: its own HTML, styles and scripts, with WordPress blocks inside.\nVersion: 1.0.0\n*/\n",
			'theme.json'                      => self::json(
				array(
					'$schema'         => 'https://schemas.wp.org/trunk/theme.json',
					'version'         => 3,
					'settings'        => array( 'appearanceTools' => false ),
					'templateParts'   => array_map(
						static fn( array $part ): array => array(
							'name'  => $part['slug'],
							'title' => ucwords( str_replace( '-', ' ', $part['slug'] ) ),
							'area'  => $part['area'],
						),
						$site['template_parts']
					),
					'customTemplates' => array(
						array(
							'name'      => 'no-header-footer',
							'title'     => __( 'No header or footer', 'static-site-importer' ),
							'postTypes' => array( 'page' ),
						),
					),
				)
			),
			'templates/page.html'             => "<!-- wp:post-content /-->\n",
			'templates/no-header-footer.html' => "<!-- wp:post-content /-->\n",
			'added.css'                       => self::added_css( $site['looks'] ?? array() ),
			'templates/single.html'           => $around( "<!-- wp:post-title {\"level\":1} /-->\n\n<!-- wp:post-content /-->" ),
			'templates/index.html'            => $around( "<!-- wp:query -->\n<div class=\"wp-block-query\"><!-- wp:post-template -->\n<!-- wp:post-title {\"isLink\":true} /-->\n\n<!-- wp:post-excerpt /-->\n<!-- /wp:post-template -->\n\n<!-- wp:query-pagination -->\n<!-- wp:query-pagination-previous /-->\n\n<!-- wp:query-pagination-next /-->\n<!-- /wp:query-pagination -->\n\n<!-- wp:query-no-results -->\n<!-- wp:paragraph -->\n<p class=\"wp-block-paragraph\">" . esc_html__( 'Nothing found.', 'static-site-importer' ) . "</p>\n<!-- /wp:paragraph -->\n<!-- /wp:query-no-results --></div>\n<!-- /wp:query -->" ),
			'frames.php'                      => "<?php\nif ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\nreturn " . var_export( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Writes a PHP file of the theme.
				self::json(
					array_map(
						static fn( array $page ): array => $page['frame'] + array(
							'title'          => $page['title'],
							'imported_title' => self::page_title( $page ),
							'description'    => $page['description'],
						) + self::made_of( $page['content'] ),
						array_column( $site['pages'], null, 'source_path' )
					)
				),
				true
			) . ";\n", // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Writes a string as code.
		);
		// functions.php needs the others, so an import that is cut off must not leave it alone.
		foreach ( array( 'attributes.php', 'tags.php', 'forms.php', 'added.php', 'canvas.php', 'message.js', 'review.js', 'toolbar.js', 'editor.js', 'editor.css', 'functions.php' ) as $file ) {
			$writes[ $file ] = (string) file_get_contents( self::THEME_SOURCE . '/' . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file of this plugin.
		}
		foreach ( $site['template_parts'] as $part ) {
			$writes[ 'parts/' . $part['slug'] . '.html' ] = $part['content'];
		}
		foreach ( $site['files'] as $path => $content ) {
			$writes[ 'assets/' . $path ] = $content;
		}
		return $writes;
	}

	/**
	 * What the theme has to know of a page to tell what is added to it later.
	 *
	 * @return array{parts:array<string,string>,made_of:array<int,string>,sections:array<int,string>} Its header and footer, and the kinds of block directly in it.
	 */
	private static function made_of( string $content ): array {
		$parts  = array();
		$find   = static function ( array $blocks ) use ( &$find, &$parts ): void {
			foreach ( $blocks as $block ) {
				$area = 'core/template-part' === $block['blockName'] ? ( $block['attrs']['area'] ?? '' ) : '';
				if ( in_array( $area, array( 'header', 'footer' ), true ) ) {
					$parts[ $area ] ??= $block['attrs']['slug'];
				}
				$find( $block['innerBlocks'] );
			}
		};
		$blocks = parse_blocks( $content );
		$find( $blocks );
		$sections = array();
		foreach ( $blocks as $block ) {
			if ( null !== $block['blockName'] && 'core/template-part' !== $block['blockName'] ) {
				$sections[] = md5( serialize_block( $block ) );
			}
		}
		return array(
			'parts'    => $parts,
			'sections' => $sections,
			'made_of'  => array_values( array_unique( array_filter( array_column( $blocks, 'blockName' ) ) ) ),
		);
	}

	/**
	 * The stylesheet for what is added after the import, in the design's own look where the engine could read it.
	 *
	 * @param array<string,array<int,array{media:string,state:string,style:string}>> $looks Rules of the design's width, headings, buttons and fields, in their order.
	 */
	private static function added_css( array $looks ): string {
		$css  = (string) file_get_contents( self::THEME_SOURCE . '/added.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file of this plugin.
		$css .= ':where(' . self::SCOPE . ') :where(' . self::FIELDS . "){padding:.7em .9em}\n";
		foreach ( self::ADDED as $name => $added ) {
			// Leave out values that aren't plain declarations.
			$rules = array_filter(
				$looks[ $name ] ?? array(),
				static fn( array $row ): bool => false === strpbrk( $row['media'] . $row['state'] . $row['style'], '{}<' )
			);
			if ( ! $rules ) {
				$rules = array(
					array(
						'media' => '',
						'state' => '',
						'style' => $added['plain'],
					),
				);
			}
			foreach ( $rules as $rule ) {
				$selector = implode( ',', array_map( static fn( string $one ): string => $one . $rule['state'], $added['selectors'] ) );
				$css     .= '' === $rule['style'] ? '' : ( '' === $rule['media'] ? '' : '@media ' . $rule['media'] . '{' ) . $selector . '{' . $rule['style'] . '}' . ( '' === $rule['media'] ? '' : '}' ) . "\n";
			}
		}
		return $css;
	}

	/** @return array<string,mixed> What earlier imports say they made of a theme. */
	private static function earlier_manifest( string $theme_dir ): array {
		$file     = $theme_dir . '/' . Static_Site_Importer_Import_Destination::MANIFEST_FILE;
		$manifest = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file this plugin wrote.
		return is_array( $manifest ) && Static_Site_Importer_Import_Destination::MANIFEST_SCHEMA === ( $manifest['schema'] ?? '' ) ? $manifest : array();
	}

	/**
	 * The first of these files that the theme has and no import made, or ''.
	 *
	 * @param array<int,string> $files Files to be written.
	 */
	private static function file_not_ours( string $theme_dir, array $files ): string {
		$made = Static_Site_Importer_Generated_State_Reconciliation::manifest_theme_file_paths( self::earlier_manifest( $theme_dir ) );
		foreach ( $files as $file ) {
			if ( ! isset( $made[ $file ] ) && is_file( $theme_dir . '/' . $file ) ) {
				return $file;
			}
		}
		return '';
	}

	/**
	 * @param array<string,mixed> $site        Compiled site.
	 * @param array<string,mixed> $destination Resolved theme destination.
	 * @return array<int,string>|WP_Error Written theme files.
	 */
	private function write_theme( array $site, array $destination ) {
		$writes = $this->theme_files( $site );
		// Written first, so that after an import that was cut off these files still count as its own.
		$manifest = Static_Site_Importer_Receipt_Projection::merge_previous_manifest( self::manifest( $destination['slug'], array(), array_keys( $writes ) ), self::earlier_manifest( $destination['theme_dir'] ) );
		$written  = $this->write_file( $destination['theme_dir'], Static_Site_Importer_Import_Destination::MANIFEST_FILE, self::json( $manifest ) );
		if ( is_wp_error( $written ) ) {
			return $written;
		}
		foreach ( $writes as $file => $content ) {
			$content ??= $this->bytes( substr( $file, strlen( 'assets/' ) ) );
			if ( is_wp_error( $content ) ) {
				return $content;
			}
			$written = $this->write_file( $destination['theme_dir'], $file, $content );
			if ( is_wp_error( $written ) ) {
				return $written;
			}
		}
		wp_clean_themes_cache();
		return array_keys( $writes );
	}

	/**
	 * What the theme says an import made.
	 *
	 * @param array<int,array<string,mixed>> $pages Written pages.
	 * @param array<int,string>              $files Theme files.
	 * @return array<string,mixed>
	 */
	private static function manifest( string $theme, array $pages, array $files ): array {
		$files[] = Static_Site_Importer_Import_Destination::MANIFEST_FILE;
		return array(
			'schema'     => Static_Site_Importer_Import_Destination::MANIFEST_SCHEMA,
			'conversion' => self::CONVERSION,
			'theme_slug' => $theme,
			'desired'    => array(
				'pages'  => $pages,
				'files'  => array_map( static fn( string $file ): array => array( 'path' => $file ), $files ),
				'assets' => array(),
			),
		);
	}

	/** @return true|WP_Error */
	private function write_file( string $theme_dir, string $file, string $content ) {
		$folder = dirname( $theme_dir . '/' . $file );
		while ( ! is_dir( $folder ) ) {
			// Left empty by a rollback, the theme's folder would block the next import.
			$this->state['rollback']['existing_theme_runtime_directories'][ $folder ] = $folder;

			$folder = dirname( $folder );
		}
		Static_Site_Importer_Persistence_Journal::journal_file( $this->state, $theme_dir . '/' . $file );
		$written = Static_Site_Importer_Site_Plan_Persistence::write_file(
			$theme_dir,
			array(
				'source_path' => $file,
				'target_path' => $file,
				'payload'     => array(
					'encoding' => 'utf8',
					'data'     => $content,
				),
			)
		);
		if ( is_wp_error( $written ) ) {
			return $written;
		}
		$this->state['applied']['files'][] = $written;
		return true;
	}

	/**
	 * Remove what an earlier import wrote and this design has no more, and write down what this one made.
	 *
	 * Only files named by the earlier import go. Its pages stay, or become drafts when asked.
	 *
	 * @param array<string,mixed> $site        Compiled site.
	 * @param array<string,mixed> $destination Resolved theme destination.
	 * @param array<string,int>   $ids         Page ids by source path.
	 * @param array<int,string>   $files       Written theme files.
	 * @return array<string,mixed>|WP_Error
	 */
	private function clean_up( array $site, array $destination, array $ids, array $files ) {
		$manifest = self::manifest(
			$destination['slug'],
			array_map(
				static fn( array $page ): array => array_intersect_key( $page, array_flip( array( 'source_path', 'path', 'slug', 'title' ) ) ) + array( 'materialized_post_id' => $ids[ $page['source_path'] ] ),
				$site['pages']
			),
			$files
		);
		// The cleaning up keeps its journal in a receipt.
		$receipt     = array( 'transaction' => (object) array( 'state' => $this->state ) );
		$cleanup     = Static_Site_Importer_Generated_State_Reconciliation::cleanup_stale_generated_theme_files( $destination['theme_dir'], $manifest, $this->args, $receipt );
		$this->state = $receipt['transaction']->state;
		if ( is_wp_error( $cleanup ) ) {
			return $cleanup;
		}
		foreach ( $cleanup['pages']['stale_pages'] as $page ) {
			if ( 'drafted' !== $page['action'] ) {
				// Until it is dealt with, a later import has to know of it.
				$manifest['desired']['pages'][] = array(
					'source_path'          => $page['source_path'],
					'slug'                 => $page['slug'],
					'materialized_post_id' => $page['post_id'],
				);
			}
			$this->state['diagnostics'][] = array(
				'type'        => 'static-site-importer',
				'stage'       => 'pages',
				'reason_code' => 'original_html_page_left',
				'code'        => 'static_site_importer_original_html_page_left',
				'severity'    => 'warning',
				'source_path' => $page['source_path'],
				'post_id'     => $page['post_id'],
				'message'     => 'drafted' === $page['action']
					? sprintf( 'The design has no page %s any more, so page %d is a draft now.', $page['source_path'], $page['post_id'] )
					: sprintf( 'The design has no page %s any more. Page %d is still there. Import with stale_page_action=draft to hide such pages.', $page['source_path'], $page['post_id'] ),
			);
		}
		foreach ( $site['template_parts'] as $part ) {
			if ( 'custom' === ( get_block_template( $destination['slug'] . '//' . $part['slug'], 'wp_template_part' )->source ?? '' ) ) {
				$this->state['diagnostics'][] = array(
					'type'        => 'static-site-importer',
					'stage'       => 'theme',
					'reason_code' => 'original_html_part_kept',
					'code'        => 'static_site_importer_original_html_part_kept',
					'severity'    => 'warning',
					'source_path' => 'index.html',
					'message'     => sprintf( 'The part "%s" was changed in the Site Editor. That version stays, so the one of the new design is not shown. Clear its customizations in the Site Editor to show the new one.', $part['slug'] ),
				);
			}
		}
		$written = $this->write_file( $destination['theme_dir'], Static_Site_Importer_Import_Destination::MANIFEST_FILE, self::json( $manifest ) );
		return is_wp_error( $written ) ? $written : $cleanup;
	}

	/**
	 * @param array<int,array<string,mixed>>    $pages   Compiled pages.
	 * @param array<string,array<string,mixed>> $planned Planned pages by source path.
	 * @return array<string,int>|WP_Error Page ids by source path.
	 */
	private function write_pages( array $pages, array $planned, string $theme ) {
		$ids     = array();
		$by_path = array();
		$own     = array_count_values( array_column( $pages, 'description' ) );
		usort( $pages, static fn( array $a, array $b ): int => substr_count( $a['path'], '/' ) <=> substr_count( $b['path'], '/' ) );
		foreach ( $pages as $page ) {
			$plan = $planned[ $page['source_path'] ];
			Static_Site_Importer_Persistence_Journal::journal_post( $this->state, $plan );
			if ( $plan['planned_existing_id'] && ! metadata_exists( 'post', $plan['planned_existing_id'], self::PAGE_META_KEY ) ) {
				$this->taken_over[] = $plan['planned_existing_id'];
			}
			$article = $page['article'];
			$marks   = array(
				self::PAGE_META_KEY                => $page['source_path'],
				'_static_site_importer_provenance' => self::provenance( $theme, $page['source_path'] ),
				Static_Site_Importer_Source_Route::META_KEY => Static_Site_Importer_Source_Route::public_source_route( $page['source_path'] ),
			);
			$values  = wp_slash(
				array(
					'ID'            => $plan['planned_existing_id'],
					'post_type'     => $plan['post_type'],
					'post_status'   => $plan['materialized_post_status'],
					'post_name'     => $plan['slug'],
					'post_parent'   => $by_path[ $plan['parent'] ] ?? 0,
					'post_title'    => self::page_title( $page ),
					'post_content'  => $page['content'],
					// The theme prints every page itself.
					'page_template' => 'default',
					// Saved with the page, so that an import cut off right after it finds the page again.
					'meta_input'    => $marks,
				)
				+ ( null === $article ? array() : array(
					'post_date'     => $this->articles[ $page['source_path'] ]['date'],
					'post_date_gmt' => get_gmt_from_date( $this->articles[ $page['source_path'] ]['date'] ),
				) )
				// The design has no place for comments.
				+ ( $plan['planned_existing_id'] ? array() : array(
					'comment_status' => 'closed',
					'ping_status'    => 'closed',
				) )
				// Words that describe this page only. Many designs give every page the same.
				+ ( '' !== $page['description'] && 1 === $own[ $page['description'] ] ? array( 'post_excerpt' => $page['description'] ) : array() )
			);
			$was_post = $plan['planned_existing_id'] && 'post' === get_post_type( $plan['planned_existing_id'] );
			// An update keeps what the import has no say in, such as the author and the date.
			$id = $plan['planned_existing_id'] ? wp_update_post( $values, true ) : wp_insert_post( $values, true );
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			$this->state['applied']['posts'][] = array(
				'id'          => $id,
				'source_path' => $page['source_path'],
			);
			if ( array_map( static fn( string $key ): string => (string) get_post_meta( $id, $key, true ), array_keys( $marks ) ) !== array_values( $marks ) ) {
				return new WP_Error( 'static_site_importer_original_html_page_not_saved', sprintf( 'The page %s could not be saved.', $page['source_path'] ), array( 'path' => $page['source_path'] ) );
			}
			clean_post_cache( $id );
			$saved = get_post( $id );
			if ( ! $saved instanceof WP_Post || $saved->post_content !== $page['content'] || ( '' !== $page['path'] && $saved->post_name !== $plan['slug'] ) ) {
				// Another plugin changed the page while it was saved, so it is no longer the design's.
				return new WP_Error( 'static_site_importer_original_html_page_changed', sprintf( 'WordPress changed the page %s while saving it.', $page['source_path'] ), array( 'path' => $page['source_path'] ) );
			}
			$this->describe( $id, $page['description'] );
			$sorted = null === $article ? true : $this->sort( $id, $article, $was_post );
			if ( is_wp_error( $sorted ) ) {
				return $sorted;
			}
			$ids[ $page['source_path'] ] = $id;
			if ( '' !== $page['path'] ) {
				$by_path[ $page['path'] ] = $id;
			}
		}
		return $ids;
	}

	/** Store the page's description where WordPress's SEO tools look for it. */
	private function describe( int $id, string $description ): void {
		$this->state['rollback']['route_seo'][ $id ] ??= array( self::DESCRIPTION_META_KEY => get_post_meta( $id, self::DESCRIPTION_META_KEY, false ) );
		if ( '' !== $description ) {
			update_post_meta( $id, self::DESCRIPTION_META_KEY, wp_slash( $description ) );
		}
	}

	/**
	 * Give a post the categories and tags of its article.
	 *
	 * @param array<string,mixed> $article  Article of the design.
	 * @param bool                $was_post Whether the owner may have sorted it already.
	 * @return true|WP_Error
	 */
	private function sort( int $id, array $article, bool $was_post ) {
		foreach ( array(
			'category' => $article['categories'],
			'post_tag' => $article['tags'],
		) as $taxonomy => $names ) {
			if ( ! $names ) {
				continue;
			}
			$terms = array();
			foreach ( $names as $name ) {
				$slashed = addslashes( $name );
				$term    = term_exists( $slashed, $taxonomy );
				if ( ! $term ) {
					$term = wp_insert_term( $slashed, $taxonomy );
					if ( is_wp_error( $term ) ) {
						return $term;
					}
					$this->state['rollback']['terms'][] = array(
						'term_id'  => (int) $term['term_id'],
						'taxonomy' => $taxonomy,
					);
				}
				$terms[] = (int) $term['term_id'];
			}
			if ( $was_post ) {
				$before                                        = wp_get_object_terms( $id, $taxonomy, array( 'fields' => 'ids' ) );
				$this->state['rollback']['term_memberships'][] = array(
					'post_id'  => $id,
					'taxonomy' => $taxonomy,
					'term_ids' => is_wp_error( $before ) ? array() : $before,
				);
			}
			// What the owner added to an earlier import stays.
			$set = wp_set_object_terms( $id, $terms, $taxonomy, $was_post );
			if ( is_wp_error( $set ) ) {
				return $set;
			}
		}
		return true;
	}

	/** @param array<string,mixed> $page Compiled page. */
	private static function page_title( array $page ): string {
		$title = (string) $page['name'];
		if ( '' === $page['path'] ) {
			return __( 'Home', 'static-site-importer' );
		}
		// As WordPress saves it.
		return '' !== $title ? $title : ucwords( str_replace( '-', ' ', (string) $page['slug'] ) );
	}

	/**
	 * @param array<string,mixed> $site Compiled site.
	 * @return true|WP_Error
	 */
	private function activate( string $theme, int $front, array $site ) {
		Static_Site_Importer_Persistence_Journal::journal_runtime( $this->state );
		if ( ! Static_Site_Importer_Site_Plan_Persistence::serve_source_routes( $this->state ) ) {
			return new WP_Error( 'permalink_structure_not_applied' );
		}
		$options = array(
			'show_on_front' => 'page',
			'page_on_front' => $front,
		);
		if ( $this->args['disable_smilies'] ) {
			$options['use_smilies'] = false;
		}
		if ( '' !== trim( $this->args['site_title'] ) ) {
			$options['blogname'] = sanitize_text_field( $this->args['site_title'] );
		}
		$icon = (int) get_option( 'site_icon', 0 );
		if ( $this->icon && ( ! $icon || 'attachment' !== get_post_type( $icon ) || get_post_meta( $icon, self::ICON_META_KEY, true ) ) ) {
			update_post_meta( $this->icon, self::ICON_META_KEY, $theme );
			$options['site_icon'] = $this->icon;
		}
		foreach ( $options as $option => $value ) {
			if ( ! Static_Site_Importer_Site_Plan_Persistence::write_option( $option, $value ) ) {
				return new WP_Error( 'static_site_importer_original_html_setting_not_applied', sprintf( 'The setting %s could not be saved.', $option ) );
			}
		}
		switch_theme( $theme );
		// The language the owner chose stays. The same code serves the normal conversion.
		$pages = array_column( $site['pages'], null, 'source_path' );

		$this->state['ordered_pages']            = array(
			array(
				'entrypoint'        => true,
				'document_metadata' => array( 'root_attributes' => array_intersect_key( $pages['index.html']['frame']['html'], array( 'lang' => true ) ) ),
			),
		);
		$this->state['applied']['site_language'] = Static_Site_Importer_Site_Language::materialize_site_language( $this->state );
		return Static_Site_Importer_Site_Plan_Persistence::active_theme_matches( $theme ) ? true : new WP_Error( 'activate_theme_not_applied' );
	}

	/**
	 * Make sure something receives the forms' messages.
	 *
	 * The pages do not depend on it: without Jetpack Forms each form looks as the
	 * design made it, and tells visitors that their message was not sent. So a missing provider is a warning here and not a failure.
	 */
	private function connect_forms( int $count ): void {
		if ( 0 === $count ) {
			return;
		}
		$adapter = Static_Site_Importer_Form_Seeder::adapter();
		if ( ! empty( $this->args[ $adapter['waiver_arg'] ] ) ) {
			$reason = 'Jetpack Forms was left out on request';
		} else {
			$prepared = Static_Site_Importer_Dependency_Manager::materialize_deferred_dependencies( $adapter, $this->args );
			$runtime  = Static_Site_Importer_Jetpack_Forms_Runtime::class;
			// Jetpack just activated is ready from the next request on, which is when a visitor comes.
			$ready  = ! is_wp_error( $prepared ) || ( $runtime::runtime_static_method_exists( 'Jetpack', 'is_module_active' ) && $runtime::invoke_runtime_static_method( 'Jetpack', 'is_module_active', array( 'contact-form' ) ) );
			$reason = $ready ? '' : $prepared->get_error_message();
		}
		$this->forms_stored           = '' === $reason;
		$this->state['diagnostics'][] = array(
			'type'        => 'static-site-importer',
			'stage'       => 'forms',
			'reason_code' => $this->forms_stored ? 'original_html_forms_connected' : 'original_html_forms_not_connected',
			'code'        => $this->forms_stored ? 'static_site_importer_original_html_forms_connected' : 'static_site_importer_original_html_forms_not_connected',
			'severity'    => $this->forms_stored ? 'info' : 'warning',
			'count'       => $count,
			'message'     => $this->forms_stored
				? sprintf( 'Forms connected: %d. WordPress stores their messages and mails them to the site owner. The words near them and on their buttons are as the design wrote them, so check that they are still true: the report lists those nearby.', $count )
				: sprintf( 'Forms not connected: %d. They look as the design made them, but WordPress does not receive their messages, and visitors who send one are told so, unless the form has a mail address to go to: %s', $count, $reason ),
		);
	}

	/**
	 * The result every import returns, with a report that knows this mode.
	 *
	 * @param array<string,mixed> $site        Compiled site.
	 * @param array<string,mixed> $destination Resolved theme destination.
	 * @param array<string,int>   $ids         Page ids by source path.
	 * @param array<int,string>   $files       Written theme files.
	 * @param array<string,mixed> $cleanup     What an earlier import left behind.
	 * @return array<string,mixed>
	 */
	private function result( array $site, array $destination, array $ids, array $files, array $cleanup ) {
		$report                                = Static_Site_Importer_Report_Diagnostics::new_conversion_report( 'index.html', $this->args['source_metadata'] );
		$report['theme_slug']                  = $destination['slug'];
		$report[ self::REPORT_KEY ]            = array(
			'mode'           => self::CONVERSION,
			'schema'         => $site['schema'],
			'blocks'         => $site['counts'],
			'template_parts' => array_column( $site['template_parts'], 'slug' ),
			'photos'         => count( $this->state['applied']['attachments'] ),
			'articles'       => array_values(
				array_filter(
					array_map(
						fn( array $page ): ?array => null === $page['article'] ? null : array(
							'source_path' => $page['source_path'],
							'post_id'     => $ids[ $page['source_path'] ],
							'date'        => $this->articles[ $page['source_path'] ]['date'],
						) + $page['article'],
						$site['pages']
					)
				)
			),
			'files'          => count( $files ),
			'cleanup'        => $cleanup,
			'site_language'  => $this->state['applied']['site_language'] ?? array( 'status' => 'not_requested' ),
			'forms'          => array(
				'count'  => (int) ( $site['counts']['form'] ?? 0 ),
				'stored' => $this->forms_stored,
			),
		);
		$report['diagnostics']                 = array_merge(
			array_values( array_filter( $this->args['source_metadata']['intake_findings'] ?? array(), 'is_array' ) ),
			array_map( static fn( array $row ): array => $row + array( 'type' => 'blocks-engine' ), $site['diagnostics'] ),
			$this->state['diagnostics']
		);
		$documents                             = $report->section( 'source_documents' );
		$documents['total_count']              = count( $ids );
		$documents['counts_by_format']['html'] = count( $ids );
		$report->set_section( 'source_documents', $documents );
		// Keeping the HTML is what was asked for, so its blocks count as blocks and not as fallbacks.
		$quality                = $report['quality'];
		$quality['block_count'] = array_sum( $site['counts'] );
		$report['quality']      = $quality;
		$quality                = Static_Site_Importer_Report_Diagnostics::finalize_report( $report, $this->args );

		return array(
			'status'                   => 'completed',
			'conversion'               => self::CONVERSION,
			'theme_slug'               => $destination['slug'],
			'theme_name'               => $this->args['name'],
			'theme_dir'                => $destination['theme_dir'],
			'manifest_path'            => $destination['theme_dir'] . '/' . Static_Site_Importer_Import_Destination::MANIFEST_FILE,
			'pages'                    => $ids,
			'import_report'            => $report->to_array(),
			'import_report_summary'    => $report['compact_summary'],
			'import_validation_result' => $report['import_validation_result'],
			'finding_packets'          => $report['finding_packets'],
			'quality'                  => $quality,
		);
	}

	/** @param array<mixed> $value */
	private static function json( array $value ): string {
		return json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Must fail rather than drop bytes.
	}
}
