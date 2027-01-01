<?php
/**
 * Static URL intake.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-static-site-importer-url-fetcher-native-handle.php';
require_once __DIR__ . '/class-static-site-importer-ip-classifier.php';

/**
 * Fetches one public HTML URL into an importer work directory.
 */
class Static_Site_Importer_URL_Fetcher {

	private const MAX_REDIRECTS              = 5;
	private const DEFAULT_TIMEOUT            = 10;
	private const DEFAULT_MAX_BYTES          = 5242880;
	private const MAX_RESPONSE_BYTES         = 10485760;
	private const HTML_CONTENT_TYPES         = array( 'text/html', 'application/xhtml+xml' );
	private const REDIRECT_STATUSES          = array( 301, 302, 303, 307, 308 );
	private const BODY_READ_CHUNK            = 8192;
	private const HEADER_MAX_BYTES           = 65536;
	private const CONNECT_TIMEOUT_FLOOR      = 1;
	private const DEFAULT_CONCURRENCY        = 4;
	private const DEFAULT_ORIGIN_CONCURRENCY = 2;

	/**
	 * Fetch a public HTML URL and write it as index.html.
	 *
	 * @param string $url      Source URL.
	 * @param string $work_dir Importer work directory.
	 * @param array  $args     Fetch args.
	 * @return array{html_path:string,metadata:array<string,mixed>}|WP_Error
	 */
	public static function fetch_to_work_dir( string $url, string $work_dir, array $args = array() ) {
		$fetch = self::fetch( $url, $args );
		if ( is_wp_error( $fetch ) ) {
			return $fetch;
		}

		$source_diagnostic = self::html_source_diagnostic( $fetch['body'] );
		if ( ! empty( $source_diagnostic ) && 'error' === ( $source_diagnostic['severity'] ?? '' ) ) {
			return new WP_Error(
				'static_site_importer_url_client_rendered_app',
				'This URL appears to be a JavaScript-rendered application shell. Static Site Importer can import server-rendered HTML, but this page needs a browser-rendered capture before it can produce WordPress blocks.',
				array(
					'status'     => 422,
					'diagnostic' => $source_diagnostic,
				)
			);
		}

		wp_mkdir_p( $work_dir );
		$html_path = trailingslashit( $work_dir ) . 'index.html';
		$written   = file_put_contents( $html_path, $fetch['body'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writes fetched static HTML to the importer source fixture.
		if ( false === $written ) {
			return new WP_Error( 'static_site_importer_url_write_failed', 'Failed to write fetched HTML to the import work directory.' );
		}

		return array(
			'html_path' => $html_path,
			'metadata'  => $fetch['metadata'],
		);
	}

	/**
	 * Fetch one public resource using the URL intake safety policy.
	 *
	 * @param string $url  Public resource URL.
	 * @param array  $args Fetch args. `content_types` limits accepted MIME types;
	 *                     `headers` is supported when `follow_redirects` is false.
	 * @return array{body:string,metadata:array<string,mixed>}|WP_Error
	 */
	public static function fetch( string $url, array $args = array() ) {
		if ( isset( $args['deadline'] ) || isset( $args['transport'] ) || isset( $args['follow_redirects'] ) || isset( $args['headers'] ) ) {
			$many_args = array_intersect_key( $args, array_flip( array( 'deadline', 'clock', 'transport' ) ) );
			$results   = self::fetch_many(
				array(
					'fetch' => array(
						'url'  => $url,
						'args' => $args,
					),
				),
				$many_args
			);
			return $results['fetch'];
		}
		$timeout               = max( self::CONNECT_TIMEOUT_FLOOR, (int) ( $args['timeout'] ?? self::DEFAULT_TIMEOUT ) );
		$max_bytes             = min( self::MAX_RESPONSE_BYTES, max( 1, (int) ( $args['max_bytes'] ?? self::DEFAULT_MAX_BYTES ) ) );
		$has_content_types_arg = isset( $args['content_types'] ) && is_array( $args['content_types'] );
		$content_types         = $has_content_types_arg ? array_values( array_filter( array_map( static fn ( $value ): string => strtolower( (string) $value ), $args['content_types'] ) ) ) : self::HTML_CONTENT_TYPES;
		$initial               = self::normalize_url( $url );
		$current               = $initial;
		$started               = gmdate( 'c' );
		$redirects             = array();

		for ( $attempt = 0; $attempt <= self::MAX_REDIRECTS; $attempt++ ) {
			$validation = self::validate_url( $current );
			if ( is_wp_error( $validation ) ) {
				return $validation;
			}

			$response = self::request_once( $validation, $timeout, $max_bytes );
			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$status = (int) $response['status_code'];
			if ( in_array( $status, self::REDIRECT_STATUSES, true ) ) {
				$location = self::first_header( $response['headers'], 'location' );
				if ( '' === $location ) {
					return new WP_Error( 'static_site_importer_url_redirect_missing_location', 'The URL returned a redirect without a Location header.' );
				}

				if ( $attempt >= self::MAX_REDIRECTS ) {
					return new WP_Error( 'static_site_importer_url_redirect_limit', 'The URL exceeded the redirect limit.' );
				}

				$next_url = self::resolve_redirect_url( $current, $location );
				if ( is_wp_error( $next_url ) ) {
					return $next_url;
				}

				$redirects[] = array(
					'from'        => $current,
					'to'          => $next_url,
					'status_code' => $status,
				);
				$current     = $next_url;
				continue;
			}

			if ( $status < 200 || $status >= 300 ) {
				return new WP_Error( 'static_site_importer_url_http_status', sprintf( 'The URL returned HTTP status %d.', $status ), array( 'status' => $status ) );
			}

			$content_type            = self::first_header( $response['headers'], 'content-type' );
			$normalized_content_type = strtolower( trim( explode( ';', $content_type, 2 )[0] ) );
			$content_type_allowed    = $has_content_types_arg ? empty( $content_types ) || in_array( $normalized_content_type, $content_types, true ) : self::is_html_content_type( $content_type );
			if ( ! $content_type_allowed ) {
				if ( ! $has_content_types_arg ) {
					return new WP_Error( 'static_site_importer_url_non_html', 'The URL did not return an HTML content type.' );
				}
				return new WP_Error( 'static_site_importer_url_unexpected_content_type', sprintf( 'The URL returned unsupported content type %s.', '' !== $content_type ? $content_type : '(missing)' ) );
			}

			// An explicit empty accepted-type list is used for optional binary/text assets.
			// HTML and explicitly requested HTML responses must still contain a document.
			if ( '' === trim( $response['body'] ) && ( ! $has_content_types_arg || ! empty( $content_types ) ) ) {
				return new WP_Error( 'static_site_importer_url_empty_body', $has_content_types_arg ? 'The URL returned an empty response.' : 'The URL returned an empty HTML response.' );
			}

			return array(
				'body'     => $response['body'],
				'metadata' => array(
					'source_type'     => 'url',
					'source_url'      => $initial,
					'final_url'       => $current,
					'status_code'     => $status,
					'content_type'    => $content_type,
					'fetch_started'   => $started,
					'fetch_completed' => gmdate( 'c' ),
					'bytes'           => strlen( $response['body'] ),
					'redirects'       => $redirects,
				),
			);
		}

		return new WP_Error( 'static_site_importer_url_redirect_limit', 'The URL exceeded the redirect limit.' );
	}

	/**
	 * Fetch bounded public resources concurrently without changing result order.
	 *
	 * Requests are keyed by caller identity. Each value is a URL string or an
	 * array with `url` and optional per-request `args`. The optional transport is
	 * deliberately a small start/poll/cancel driver so tests can control progress
	 * without ever bypassing URL validation or response policy.
	 *
	 * @param array<string,string|array{url:string,args?:array}> $requests Requests keyed by identity.
	 * @param array                                              $args     Transport arguments: concurrency, per_origin_concurrency, deadline, clock, transport.
	 * @return array<string,array{body:string,metadata:array<string,mixed>}|WP_Error>
	 */
	public static function fetch_many( array $requests, array $args = array() ): array {
		$global_limit = max( 1, (int) ( $args['concurrency'] ?? self::DEFAULT_CONCURRENCY ) );
		$origin_limit = max( 1, (int) ( $args['per_origin_concurrency'] ?? self::DEFAULT_ORIGIN_CONCURRENCY ) );
		$clock        = isset( $args['clock'] ) && is_callable( $args['clock'] ) ? $args['clock'] : static fn(): float => microtime( true );
		$deadline     = isset( $args['deadline'] ) ? (float) $args['deadline'] : null;
		$transport    = $args['transport'] ?? ( function_exists( 'apply_filters' ) ? apply_filters( 'static_site_importer_url_transport', null ) : null );
		$driver       = is_array( $transport ) ? $transport : null;
		$pending      = array();
		$active       = array();
		$origins      = array();
		$results      = array();

		foreach ( $requests as $key => $request ) {
			$identity   = (string) $key;
			$url        = is_array( $request ) ? (string) $request['url'] : (string) $request;
			$fetch_args = is_array( $request ) ? (array) ( $request['args'] ?? array() ) : array();
			$validation = self::validate_url( $url );
			if ( is_wp_error( $validation ) ) {
				$results[ $identity ] = $validation;
				continue;
			}
			$pending[] = array(
				'key'       => $identity,
				'initial'   => $validation['url'],
				'current'   => $validation['url'],
				'target'    => $validation,
				'args'      => $fetch_args,
				'started'   => gmdate( 'c' ),
				'redirects' => array(),
				'attempt'   => 0,
			);
		}

		while ( $pending || $active ) {
			if ( null !== $deadline && $clock() >= $deadline ) {
				foreach ( $active as $state ) {
					self::cancel_transport( $driver, $state['handle'], 'deadline_exhausted' );
					$results[ $state['key'] ] = new WP_Error( 'static_site_importer_url_deadline_exhausted', 'The URL request deadline was exhausted.' );
				}
				foreach ( $pending as $state ) {
					$results[ $state['key'] ] = new WP_Error( 'static_site_importer_url_deadline_exhausted', 'The URL request deadline was exhausted.' );
				}
				break;
			}

			$started = false;
			foreach ( $pending as $index => $state ) {
				$origin = self::origin_key( $state['target'] );
				if ( count( $active ) >= $global_limit || ( $origins[ $origin ] ?? 0 ) >= $origin_limit ) {
					continue;
				}
				unset( $pending[ $index ] );
				$state['handle']    = self::start_transport( $driver, $state['target'], self::request_options( $state['args'], $deadline, $clock ) );
				$active[]           = $state;
				$origins[ $origin ] = ( $origins[ $origin ] ?? 0 ) + 1;
				$started            = true;
			}
			$pending = array_values( $pending );

			foreach ( $active as $index => $state ) {
				$response = self::poll_transport( $driver, $state['handle'] );
				if ( null === $response ) {
					continue;
				}
				if ( null !== $deadline && $clock() >= $deadline ) {
					$response = new WP_Error( 'static_site_importer_url_deadline_exhausted', 'The URL request deadline was exhausted.' );
				}
				unset( $active[ $index ] );
				$origin = self::origin_key( $state['target'] );
				--$origins[ $origin ];
				if ( is_wp_error( $response ) ) {
					$results[ $state['key'] ] = $response;
					continue;
				}
				$outcome = self::finish_many_response( $state, $response );
				if ( isset( $outcome['pending'] ) ) {
					$pending[] = $outcome['pending'];
				} else {
					$results[ $state['key'] ] = $outcome['result'];
				}
			}
			$active = array_values( $active );
			if ( ! $started && $active ) {
				usleep( 1000 );
			}
		}

		// Preserve caller identity order rather than completion order.
		$ordered = array();
		foreach ( $requests as $key => $_request ) {
			$ordered[ (string) $key ] = $results[ (string) $key ] ?? new WP_Error( 'static_site_importer_url_cancelled', 'The URL request was cancelled.' );
		}
		/** @var array<string,array{body:string,metadata:array<string,mixed>}|WP_Error> $ordered */
		return $ordered;
	}

	/**
	 * Normalize request options and clamp the timeout to the remaining budget.
	 *
	 * @param array         $args     Fetch options.
	 * @param float|null    $deadline Absolute deadline.
	 * @param callable|null $clock    Clock used for deadline checks.
	 * @return array{timeout:float,max_bytes:int,has_content_types_arg:bool,content_types:array<int,string>,headers:array,deadline:?float,clock:?callable,deadline_limited:bool}
	 */
	private static function request_options( array $args, ?float $deadline = null, ?callable $clock = null ): array {
		$has_content_types_arg = isset( $args['content_types'] ) && is_array( $args['content_types'] );
		$requested_timeout     = max( self::CONNECT_TIMEOUT_FLOOR, (int) ( $args['timeout'] ?? self::DEFAULT_TIMEOUT ) );
		$timeout               = $requested_timeout;
		$deadline_limited      = false;
		if ( null !== $deadline && null !== $clock ) {
			$remaining        = $deadline - $clock();
			$deadline_limited = $remaining < $requested_timeout;
			$timeout          = max( 0.001, min( $timeout, $remaining ) );
		}
		return array(
			'timeout'               => $timeout,
			'max_bytes'             => min( self::MAX_RESPONSE_BYTES, max( 1, (int) ( $args['max_bytes'] ?? self::DEFAULT_MAX_BYTES ) ) ),
			'has_content_types_arg' => $has_content_types_arg,
			'headers'               => false === ( $args['follow_redirects'] ?? true ) ? (array) ( $args['headers'] ?? array() ) : array(),
			'content_types'         => $has_content_types_arg ? array_values( array_filter( array_map( static fn( $value ): string => strtolower( (string) $value ), $args['content_types'] ) ) ) : self::HTML_CONTENT_TYPES,
			'deadline'              => $deadline,
			'clock'                 => $clock,
			'deadline_limited'      => $deadline_limited,
		);
	}

	/** @return array{result:array|WP_Error}|array{pending:array} */
	private static function finish_many_response( array $state, array $response ): array {
		$status  = (int) ( $response['status_code'] ?? 0 );
		$headers = is_array( $response['headers'] ?? null ) ? $response['headers'] : array();
		$body    = (string) ( $response['body'] ?? '' );
		$options = self::request_options( $state['args'] );
		if ( strlen( $body ) > $options['max_bytes'] ) {
			return array( 'result' => new WP_Error( 'static_site_importer_url_too_large', 'The URL response exceeded the maximum allowed size.', array( 'limit' => 'body' ) ) );
		}
		if ( ( $state['args']['follow_redirects'] ?? true ) && in_array( $status, self::REDIRECT_STATUSES, true ) ) {
			$location = self::first_header( $headers, 'location' );
			if ( '' === $location ) {
				return array( 'result' => new WP_Error( 'static_site_importer_url_redirect_missing_location', 'The URL returned a redirect without a Location header.' ) );
			}
			if ( $state['attempt'] >= self::MAX_REDIRECTS ) {
				return array( 'result' => new WP_Error( 'static_site_importer_url_redirect_limit', 'The URL exceeded the redirect limit.' ) );
			}
			$next   = self::resolve_redirect_url( $state['current'], $location );
			$target = is_wp_error( $next ) ? $next : self::validate_url( $next );
			if ( is_wp_error( $target ) ) {
				return array( 'result' => $target );
			}
			$state['redirects'][] = array(
				'from'        => $state['current'],
				'to'          => $target['url'],
				'status_code' => $status,
			);
			$state['current']     = $target['url'];
			$state['target']      = $target;
			++$state['attempt'];
			unset( $state['handle'] );
			return array( 'pending' => $state );
		}
		if ( $status < 200 || $status >= 300 ) {
			return array( 'result' => new WP_Error( 'static_site_importer_url_http_status', sprintf( 'The URL returned HTTP status %d.', $status ), array( 'status' => $status ) ) );
		}
		$content_type            = self::first_header( $headers, 'content-type' );
		$normalized_content_type = strtolower( trim( explode( ';', $content_type, 2 )[0] ) );
		$allowed                 = $options['has_content_types_arg'] ? ( empty( $options['content_types'] ) || in_array( $normalized_content_type, $options['content_types'], true ) ) : self::is_html_content_type( $content_type );
		if ( ! $allowed ) {
			// ssi-error-class: representability:route
			return array( 'result' => new WP_Error( $options['has_content_types_arg'] ? 'static_site_importer_url_unexpected_content_type' : 'static_site_importer_url_non_html', $options['has_content_types_arg'] ? sprintf( 'The URL returned unsupported content type %s.', '' !== $content_type ? $content_type : '(missing)' ) : 'The URL did not return an HTML content type.' ) );
		}
		if ( '' === trim( $body ) && ( ! $options['has_content_types_arg'] || ! empty( $options['content_types'] ) ) ) {
			return array( 'result' => new WP_Error( 'static_site_importer_url_empty_body', $options['has_content_types_arg'] ? 'The URL returned an empty response.' : 'The URL returned an empty HTML response.' ) );
		}
		return array(
			'result' => array(
				'body'     => $body,
				'metadata' => array(
					'source_type'     => 'url',
					'source_url'      => $state['initial'],
					'final_url'       => $state['current'],
					'status_code'     => $status,
					'content_type'    => $content_type,
					'fetch_started'   => $state['started'],
					'fetch_completed' => gmdate( 'c' ),
					'bytes'           => strlen( $body ),
					'redirects'       => $state['redirects'],
				),
			),
		);
	}

	private static function origin_key( array $target ): string {
		return $target['scheme'] . '://' . $target['host'] . ':' . $target['port'];
	}

	private static function start_transport( ?array $driver, array $target, array $options ) {
		if ( $driver && isset( $driver['start'] ) && is_callable( $driver['start'] ) ) {
			return $driver['start']( $target, $options );
		}
		return self::native_start( $target, $options );
	}

	private static function poll_transport( ?array $driver, $handle ) {
		if ( $driver && isset( $driver['poll'] ) && is_callable( $driver['poll'] ) ) {
			return $driver['poll']( $handle );
		}
		return self::native_poll( $handle );
	}

	private static function cancel_transport( ?array $driver, $handle, string $reason ): void {
		if ( $driver && isset( $driver['cancel'] ) && is_callable( $driver['cancel'] ) ) {
			$driver['cancel']( $handle, $reason );
			return;
		}
		if ( $handle instanceof Static_Site_Importer_URL_Fetcher_Native_Handle && null !== $handle->multi && null !== $handle->curl ) {
			curl_multi_remove_handle( $handle->multi, $handle->curl ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_remove_handle -- wp_remote_get() cannot pin a connection to the pre-validated IP, which is the control that keeps this transport inside the public-address boundary.
			curl_multi_close( $handle->multi ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_close -- wp_remote_get() cannot pin a connection to the pre-validated IP, which is the control that keeps this transport inside the public-address boundary.
			$handle->curl  = null;
			$handle->multi = null;
			return;
		}
		if ( is_object( $handle ) && isset( $handle->socket ) && is_resource( $handle->socket ) ) {
			fclose( $handle->socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes a validated public HTTP socket.
		}
	}

	/** Start an IP-pinned native request, preferring curl_multi for bounded TLS progress. */
	private static function native_start( array $target, array $options ): Static_Site_Importer_URL_Fetcher_Native_Handle {
		if ( function_exists( 'curl_multi_init' ) ) {
			return self::native_curl_start( $target, $options );
		}
		return self::native_stream_start( $target, $options );
	}

	/** Start the no-curl nonblocking stream fallback. */
	private static function native_stream_start( array $target, array $options ): Static_Site_Importer_URL_Fetcher_Native_Handle {
		$ip               = $target['ips'][0];
		$remote           = sprintf( 'tcp://%s:%d', str_contains( $ip, ':' ) ? '[' . $ip . ']' : $ip, $target['port'] );
		$context          = self::tls_context( $target['host'] );
		$errno            = 0;
		$errstr           = '';
		$socket           = @stream_socket_client( $remote, $errno, $errstr, $options['timeout'], STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT, $context ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Nonblocking connection failure is returned through $errno/$errstr.
		$handle           = new Static_Site_Importer_URL_Fetcher_Native_Handle();
		$handle->socket   = $socket;
		$handle->target   = $target;
		$handle->options  = $options;
		$handle->started  = microtime( true );
		$handle->outbound = '';
		$handle->raw      = '';
		$handle->crypto   = 'https' !== $target['scheme'];
		$handle->error    = '';
		$handle->ip_index = 0;
		if ( false === $socket ) {
			$handle->error = sprintf( 'Could not connect to %s: %s', $target['host'], $errstr );
			return $handle;
		}
		stream_set_blocking( $socket, false );
		$headers          = self::request_headers( $target, $options['headers'] ?? array() );
		$handle->outbound = 'GET ' . $target['path'] . " HTTP/1.1\r\n" . implode( "\r\n", $headers ) . "\r\n\r\n";
		return $handle;
	}

	/** Start a curl request pinned to one already validated IP without changing Host or SNI. */
	private static function native_curl_start( array $target, array $options, ?Static_Site_Importer_URL_Fetcher_Native_Handle $handle = null ): Static_Site_Importer_URL_Fetcher_Native_Handle {
		$handle                 ??= new Static_Site_Importer_URL_Fetcher_Native_Handle();
		$handle->response_headers = '';
		$handle->peer_checked     = false;
		$handle->body             = '';
		$handle->limit_error      = '';

		$handle->target   = $target;
		$handle->options  = $options;
		$handle->started  = microtime( true );
		$handle->ip_index = 0;
		$handle->multi    = curl_multi_init(); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_init -- wp_remote_get() cannot pin a connection to the pre-validated IP, which is the control that keeps this transport inside the public-address boundary.
		$handle->curl     = curl_init(); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- wp_remote_get() cannot pin a connection to the pre-validated IP, which is the control that keeps this transport inside the public-address boundary.
		$ip               = $target['ips'][0];
		$host             = $target['host'];
		$resolved_ip      = str_contains( $ip, ':' ) ? '[' . $ip . ']' : $ip;
		$timeout_ms       = max( 1, (int) ceil( $options['timeout'] * 1000 ) );
		$url_host         = str_contains( $host, ':' ) ? '[' . $host . ']' : $host;
		$url              = $target['scheme'] . '://' . $url_host . ( ( 'https' === $target['scheme'] ? 443 : 80 ) === $target['port'] ? '' : ':' . $target['port'] ) . $target['path'];

		$curl_options = array(
			CURLOPT_URL                    => $url,
			CURLOPT_HTTPGET                => true,
			CURLOPT_PROXY                  => '',
			CURLOPT_NOPROXY                => '*',
			CURLOPT_FOLLOWLOCATION         => false,
			CURLOPT_MAXREDIRS              => 0,
			CURLOPT_HTTP_TRANSFER_DECODING => false,
			CURLOPT_CONNECTTIMEOUT_MS      => $timeout_ms,
			CURLOPT_TIMEOUT_MS             => $timeout_ms,
			CURLOPT_SSL_VERIFYPEER         => true,
			CURLOPT_SSL_VERIFYHOST         => 2,
			CURLOPT_HTTPHEADER             => self::request_headers( $target, $options['headers'] ?? array() ),
			CURLOPT_HEADERFUNCTION         => static function( $curl, string $data ) use ( $handle ): int {
				if ( strlen( $handle->response_headers ) + strlen( $data ) > self::HEADER_MAX_BYTES ) {
					$handle->limit_error = 'headers';
					return 0;
				}
				$handle->response_headers .= $data;
				return strlen( $data );
			},
			CURLOPT_WRITEFUNCTION          => static function( $curl, string $data ) use ( $handle ): int {
				if ( strlen( $handle->body ) + strlen( $data ) > $handle->options['max_bytes'] ) {
					$handle->limit_error = 'body';
					return 0;
				}
				$handle->body .= $data;
				return strlen( $data );
			},
		);
		if ( false === filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$curl_options[ CURLOPT_RESOLVE ] = array( $host . ':' . $target['port'] . ':' . $resolved_ip );
		}
		$ca_bundle = self::ca_bundle( 'curl.cainfo' );
		if ( is_readable( $ca_bundle ) ) {
			$curl_options[ CURLOPT_CAINFO ] = $ca_bundle;
		}
		if ( ! curl_setopt_array( $handle->curl, $curl_options ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- Require all IP-pinning options to be installed before connecting.
			$handle->curl  = null;
			$handle->multi = null;
			$handle->error = 'Could not configure the pinned URL request.';
			return $handle;
		}
		curl_multi_add_handle( $handle->multi, $handle->curl ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_add_handle -- wp_remote_get() cannot pin a connection to the pre-validated IP, which is the control that keeps this transport inside the public-address boundary.
		return $handle;
	}

	/**
	 * Build request headers without letting caller headers override the target or framing.
	 *
	 * @param array $target Validated target.
	 * @param array $extra  Caller headers.
	 * @return string[]
	 */
	private static function request_headers( array $target, array $extra ): array {
		$host    = str_contains( $target['host'], ':' ) ? '[' . $target['host'] . ']' : $target['host'];
		$headers = array(
			'host'       => $host . ( ( 'https' === $target['scheme'] ? 443 : 80 ) === $target['port'] ? '' : ':' . $target['port'] ),
			'user-agent' => 'StaticSiteImporter/1.0',
			'accept'     => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.1',
			'connection' => 'close',
		);
		foreach ( $extra as $name => $value ) {
			$name = strtolower( (string) $name );
			if ( preg_match( '/\A[a-z0-9-]+\z/', $name ) && is_string( $value ) && ! preg_match( '/[\x00-\x1f\x7f]/', $value ) && ! in_array( $name, array( 'host', 'connection', 'content-length', 'transfer-encoding' ), true ) ) {
				$headers[ $name ] = $value;
			}
		}
		$lines = array();
		foreach ( $headers as $name => $value ) {
			$lines[] = $name . ': ' . $value;
		}
		return $lines;
	}

	/** Build the verified TLS context used by IP-pinned connections. */
	private static function tls_context( string $host ) {
		return stream_context_create( array(
			'ssl' => array(
				'SNI_enabled'      => true,
				'peer_name'        => $host,
				'verify_peer'      => true,
				'verify_peer_name' => true,
				'cafile'           => self::ca_bundle( 'openssl.cafile' ),
			),
		) );
	}

	/**
	 * The certificates this server trusts: its own list when PHP is configured
	 * with one, else WordPress's. A server that reaches the web through a
	 * gateway with its own certificate (WordPress Playground) names it there.
	 */
	private static function ca_bundle( string $setting ): string {
		$configured = (string) ini_get( $setting );

		return '' !== $configured && is_readable( $configured ) ? $configured : ABSPATH . WPINC . '/certificates/ca-bundle.crt';
	}

	/** Poll a nonblocking connection. Null means it remains in flight. */
	private static function native_poll( Static_Site_Importer_URL_Fetcher_Native_Handle $handle ) {
		if ( null !== $handle->multi ) {
			return self::native_curl_poll( $handle );
		}
		if ( '' !== $handle->error ) {
			if ( self::native_retry( $handle ) ) {
				return null;
			}
			return new WP_Error( 'static_site_importer_url_connect_failed', $handle->error );
		}
		if ( self::native_deadline_exhausted( $handle ) || microtime( true ) - $handle->started >= $handle->options['timeout'] ) {
			$deadline_exhausted = self::native_deadline_exhausted( $handle ) || ! empty( $handle->options['deadline_limited'] );
			if ( self::native_retry( $handle ) ) {
				return null;
			}
			// ssi-error-class: operational
			return new WP_Error( $deadline_exhausted ? 'static_site_importer_url_deadline_exhausted' : 'static_site_importer_url_timeout', $deadline_exhausted ? 'The URL request deadline was exhausted.' : 'The URL request timed out.' );
		}
		if ( ! $handle->crypto && ! empty( $handle->options['deadline_limited'] ) ) {
			// No cancellable transport for TLS under a clamped deadline.
			// stream_socket_enable_crypto cannot be interrupted in PHP.wasm
			// once entered (run_b303502076684 inv 2 blocked 121s).
			// See #979 comment 5298861024: readiness polling was disproved.
			if ( self::native_retry( $handle ) ) {
				return null;
			}
			return new WP_Error( 'static_site_importer_url_deadline_exhausted', 'The URL request deadline was exhausted.' );
		}
		if ( ! $handle->crypto ) {
			$crypto = @stream_socket_enable_crypto( $handle->socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- TLS failures are returned as a reason-coded URL error.
			if ( false === $crypto ) {
				if ( self::native_retry( $handle ) ) {
					return null;
				}
				return new WP_Error( 'static_site_importer_url_tls_failed', 'Could not establish a verified TLS connection to the URL.' );
			}
			if ( 0 === $crypto ) {
				return null;
			}
			$handle->crypto = true;
		}
		if ( '' !== $handle->outbound ) {
			$written = @fwrite( $handle->socket, $handle->outbound ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writes an HTTP request to a validated public socket.
			if ( false === $written ) {
				if ( self::native_retry( $handle ) ) {
					return null;
				}
				return new WP_Error( 'static_site_importer_url_connect_failed', 'Could not write the URL request.' );
			}
			$handle->outbound = (string) substr( $handle->outbound, $written );
			return null;
		}
		while ( ! feof( $handle->socket ) ) {
			$chunk = @fread( $handle->socket, self::BODY_READ_CHUNK ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Nonblocking reads return no bytes until the validated socket is ready.
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$handle->raw .= $chunk;
			if ( strlen( $handle->raw ) > $handle->options['max_bytes'] + self::HEADER_MAX_BYTES ) {
				self::cancel_transport( null, $handle, 'too_large' );
				return new WP_Error( 'static_site_importer_url_too_large', 'The URL response exceeded the maximum allowed size.', array( 'limit' => 'body' ) );
			}
			$separator = strpos( $handle->raw, "\r\n\r\n" );
			if ( false !== $separator && strlen( $handle->raw ) - $separator - 4 > $handle->options['max_bytes'] ) {
				self::cancel_transport( null, $handle, 'too_large' );
				return new WP_Error( 'static_site_importer_url_too_large', 'The URL response exceeded the maximum allowed size.', array( 'limit' => 'body' ) );
			}
			if ( ( false === $separator && strlen( $handle->raw ) > self::HEADER_MAX_BYTES ) || ( false !== $separator && $separator + 4 > self::HEADER_MAX_BYTES ) ) {
				self::cancel_transport( null, $handle, 'too_large' );
				return new WP_Error( 'static_site_importer_url_too_large', 'The URL response exceeded the maximum allowed size.', array( 'limit' => 'headers' ) );
			}
		}
		if ( ! feof( $handle->socket ) ) {
			return null;
		}
		self::cancel_transport( null, $handle, 'completed' );
		$separator = strpos( $handle->raw, "\r\n\r\n" );
		if ( false === $separator ) {
			return new WP_Error( 'static_site_importer_url_malformed_response', 'The URL returned a malformed HTTP response.' );
		}
		$body = substr( $handle->raw, $separator + 4 );
		if ( strlen( $body ) > $handle->options['max_bytes'] ) {
			return new WP_Error( 'static_site_importer_url_too_large', 'The URL response exceeded the maximum allowed size.', array( 'limit' => 'body' ) );
		}
		return self::parse_response( substr( $handle->raw, 0, $separator ), $body );
	}

	/** Advance curl without blocking; completion is collected from its per-request multi handle. */
	private static function native_curl_poll( Static_Site_Importer_URL_Fetcher_Native_Handle $handle ) {
		if ( self::native_deadline_exhausted( $handle ) ) {
			self::cancel_transport( null, $handle, 'deadline_exhausted' );
			return new WP_Error( 'static_site_importer_url_deadline_exhausted', 'The URL request deadline was exhausted.' );
		}
		do {
			$status = curl_multi_exec( $handle->multi, $running ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_exec -- wp_remote_get() cannot pin a connection to the pre-validated IP, which is the control that keeps this transport inside the public-address boundary.
		} while ( CURLM_CALL_MULTI_PERFORM === $status );
		if ( CURLM_OK !== $status ) {
			self::cancel_transport( null, $handle, 'curl_multi_failed' );
			return new WP_Error( 'static_site_importer_url_connect_failed', 'Could not progress the URL request.' );
		}
		if ( ! $handle->peer_checked && '' !== $handle->response_headers ) {
			$primary_ip = curl_getinfo( $handle->curl, CURLINFO_PRIMARY_IP ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- Verify the connected peer matches an approved address.
			if ( ! self::primary_ip_matches( (string) $primary_ip, $handle->target['ips'] ) ) {
				self::cancel_transport( null, $handle, 'peer_mismatch' );
				return new WP_Error( 'static_site_importer_url_peer_mismatch', 'The URL connection did not use a validated IP address.' );
			}
			$handle->peer_checked = true;
		}
		$info = curl_multi_info_read( $handle->multi ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_info_read -- wp_remote_get() cannot pin a connection to the pre-validated IP, which is the control that keeps this transport inside the public-address boundary.
		if ( false === $info ) {
			return null;
		}
		$result = (int) $info['result'];
		if ( '' !== $handle->limit_error ) {
			self::cancel_transport( null, $handle, 'too_large' );
			return new WP_Error( 'static_site_importer_url_too_large', 'The URL response exceeded the maximum allowed size.', array( 'limit' => $handle->limit_error ) );
		}
		if ( CURLE_OK !== $result ) {
			$error              = curl_error( $handle->curl ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error -- wp_remote_get() cannot pin a connection to the pre-validated IP, which is the control that keeps this transport inside the public-address boundary.
			$deadline_exhausted = ! empty( $handle->options['deadline_limited'] );
			if ( self::native_retry( $handle ) ) {
				return null;
			}
			self::cancel_transport( null, $handle, 'curl_failed' );
			if ( CURLE_OPERATION_TIMEDOUT === $result ) {
				// ssi-error-class: operational
				return new WP_Error( $deadline_exhausted ? 'static_site_importer_url_deadline_exhausted' : 'static_site_importer_url_timeout', $deadline_exhausted ? 'The URL request deadline was exhausted.' : 'The URL request timed out.' );
			}
			return new WP_Error( 'static_site_importer_url_connect_failed', '' !== $error ? $error : 'Could not connect to the URL.' );
		}
		self::cancel_transport( null, $handle, 'completed' );
		$headers = preg_split( "/\r\n\r\n|\n\n|\r\r/", trim( $handle->response_headers ) );
		$header  = is_array( $headers ) ? (string) end( $headers ) : '';
		return self::parse_response( $header, $handle->body );
	}

	/**
	 * Compare the connected address with the canonical validated addresses.
	 *
	 * @param string   $primary_ip Connected peer address.
	 * @param string[] $ips        Validated addresses.
	 * @return bool
	 */
	private static function primary_ip_matches( string $primary_ip, array $ips ): bool {
		$canonical = Static_Site_Importer_IP_Classifier::normalize( $primary_ip );
		return null !== $canonical && in_array( $canonical, $ips, true );
	}

	private static function native_deadline_exhausted( Static_Site_Importer_URL_Fetcher_Native_Handle $handle ): bool {
		return null !== $handle->options['deadline'] && is_callable( $handle->options['clock'] ) && call_user_func( $handle->options['clock'] ) >= $handle->options['deadline'];
	}

	/** Retry another already validated DNS address without re-resolving the hostname. */
	private static function native_retry( Static_Site_Importer_URL_Fetcher_Native_Handle $handle ): bool {
		self::cancel_transport( null, $handle, 'retry_ip' );
		if ( self::native_deadline_exhausted( $handle ) ) {
			return false;
		}
		$next_ip = $handle->ip_index + 1;
		if ( ! isset( $handle->target['ips'][ $next_ip ] ) ) {
			return false;
		}
		$target                = $handle->target;
		$connect_target        = $target;
		$connect_target['ips'] = array_slice( $target['ips'], $next_ip );
		$options               = $handle->options;
		if ( null !== $options['deadline'] && is_callable( $options['clock'] ) ) {
			$options['timeout'] = max( 0.001, min( $options['timeout'], $options['deadline'] - call_user_func( $options['clock'] ) ) );
		}
		if ( function_exists( 'curl_multi_init' ) ) {
			self::native_curl_start( $connect_target, $options, $handle );
		} else {
			$next = self::native_stream_start( $connect_target, $options );
			foreach ( get_object_vars( $next ) as $name => $value ) {
				$handle->$name = $value;
			}
		}
		$handle->target   = $target;
		$handle->ip_index = $next_ip;
		return true;
	}

	/**
	 * Normalize operator-entered public URLs before validation.
	 *
	 * @param string $url URL or bare host/path such as example.com/about.
	 * @return string
	 */
	public static function normalize_url( string $url ): string {
		$url = trim( $url );
		if ( '' === $url || preg_match( '/^[a-z][a-z0-9+.-]*:/i', $url ) ) {
			return $url;
		}

		if ( preg_match( '/^[A-Za-z0-9.-]+\.[A-Za-z]{2,}(?::\d+)?(?:[\/?#]|$)/', $url ) ) {
			return 'https://' . $url;
		}

		return $url;
	}

	/**
	 * Detect source HTML that is present but not statically importable.
	 *
	 * @param string $html Source HTML.
	 * @return array<string,mixed>
	 */
	public static function html_source_diagnostic( string $html ): array {
		$markup_bytes     = strlen( $html );
		$script_count     = 0;
		$mount_id         = '';
		$content_elements = 0;
		$text             = '';
		$template_depth   = 0;
		$processor        = new WP_HTML_Tag_Processor( $html );
		while ( $processor->next_token() ) {
			$token = $processor->get_token_type();
			if ( '#tag' === $token ) {
				$tag = $processor->get_tag();
				if ( 'TEMPLATE' === $tag ) {
					$template_depth = max( 0, $template_depth + ( $processor->is_tag_closer() ? -1 : 1 ) );
					continue;
				}
				if ( $processor->is_tag_closer() ) {
					continue;
				}
				$script_count += 'SCRIPT' === $tag ? 1 : 0;
				$id            = $processor->get_attribute( 'id' );
				$mount_id      = '' === $mount_id && in_array( $id, array( 'root', 'app', '__next', 'gatsby-focus-wrapper', 'mount' ), true ) ? $id : $mount_id;
				if ( 0 === $template_depth && in_array( $tag, array( 'MAIN', 'ARTICLE', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'P', 'FIGURE', 'PICTURE', 'IMG', 'VIDEO' ), true ) ) {
					++$content_elements;
				}
			} elseif ( '#text' === $token && 0 === $template_depth ) {
				// SCRIPT, STYLE and TITLE contents belong to their tag token, so only visible text reaches here.
				$text .= ' ' . $processor->get_modifiable_text();
			}
		}
		$text       = trim( preg_replace( '/\s+/', ' ', $text ) );
		$text_chars = strlen( $text );
		$text_ratio = $markup_bytes > 0 ? $text_chars / $markup_bytes : 0;

		if ( ( $script_count >= 20 && $text_chars < 1000 && $text_ratio < 0.02 && 0 === $content_elements ) || ( $script_count >= 1 && $text_chars < 200 && 0 === $content_elements && '' !== $mount_id ) ) {
			return array(
				'type'          => 'client_rendered_app_shell',
				'severity'      => 'error',
				'message'       => 'Fetched HTML is dominated by JavaScript with little server-visible page content.',
				'script_count'  => $script_count,
				'mount_id'      => $mount_id,
				'text_chars'    => $text_chars,
				'markup_bytes'  => $markup_bytes,
				'text_ratio'    => $text_ratio,
				'repair_bucket' => 'browser_rendered_capture_required',
			);
		}

		return array();
	}

	/**
	 * Validate a URL before connecting.
	 *
	 * @param string $url URL.
	 * @return array{url:string,scheme:string,host:string,port:int,path:string,ips:array<int,string>}|WP_Error
	 */
	public static function validate_url( string $url ) {
		$url   = self::normalize_url( $url );
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return new WP_Error( 'static_site_importer_url_invalid', 'Enter a valid URL.' );
		}

		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return new WP_Error( 'static_site_importer_url_scheme', 'Only http and https URLs are supported.' );
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return new WP_Error( 'static_site_importer_url_credentials', 'URLs with embedded credentials are not supported.' );
		}

		$host = self::canonical_host( (string) ( $parts['host'] ?? '' ) );
		if ( null === $host ) {
			return new WP_Error( 'static_site_importer_url_host', 'Enter a valid hostname or IP address.' );
		}
		if ( 'localhost' === $host || str_ends_with( $host, '.localhost' ) ) {
			return new WP_Error( 'static_site_importer_url_host', 'Localhost URLs are not supported.' );
		}

		$port = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );
		// The URL parser rejects out-of-range ports but accepts zero.
		if ( 0 === $port ) {
			return new WP_Error( 'static_site_importer_url_invalid', 'Enter a valid URL port.' );
		}

		$ips = self::resolve_host_ips( $host );
		if ( is_wp_error( $ips ) ) {
			return $ips;
		}

		$targets = array();
		foreach ( $ips as $ip ) {
			$canonical = Static_Site_Importer_IP_Classifier::normalize( $ip );
			if ( null === $canonical || ! Static_Site_Importer_IP_Classifier::is_public( $canonical ) ) {
				return new WP_Error( 'static_site_importer_url_private_ip', 'The URL resolves to a private, loopback, link-local, or otherwise reserved IP address.' );
			}

			$targets[] = $canonical;
		}

		$path = (string) ( $parts['path'] ?? '/' );
		if ( '' === $path ) {
			$path = '/';
		}
		if ( isset( $parts['query'] ) && '' !== (string) $parts['query'] ) {
			$path .= '?' . (string) $parts['query'];
		}

		return array(
			'url'    => $url,
			'scheme' => $scheme,
			'host'   => $host,
			'port'   => $port,
			'path'   => str_replace( ' ', '%20', $path ),
			'ips'    => array_values( array_unique( $targets ) ),
		);
	}

	/**
	 * Normalize the exact host used by DNS, TLS and the HTTP transport.
	 *
	 * @param string $host Parsed host.
	 * @return string|null
	 */
	private static function canonical_host( string $host ): ?string {
		if ( str_starts_with( $host, '[' ) && str_ends_with( $host, ']' ) ) {
			$literal = substr( $host, 1, -1 );
			return filter_var( $literal, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? strtolower( $literal ) : null;
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return $host;
		}
		if ( preg_match( '/[^a-z0-9.\x80-\xff-]/i', $host ) ) {
			return null;
		}
		if ( preg_match( '/[\x80-\xff]/', $host ) ) {
			$host = function_exists( 'idn_to_ascii' ) ? idn_to_ascii( $host, IDNA_USE_STD3_RULES | IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46 ) : false;
			if ( false === $host ) {
				return null;
			}
		}
		$host = strtolower( str_ends_with( $host, '.' ) ? substr( $host, 0, -1 ) : $host );
		// Reject noncanonical numeric addresses that URL parsers may treat as IP literals.
		if ( strlen( $host ) > 253 || preg_match( '/\A(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+))*\z/', $host ) ) {
			return null;
		}
		foreach ( explode( '.', $host ) as $label ) {
			if ( ! preg_match( '/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $label ) ) {
				return null;
			}
		}
		return $host;
	}

	/**
	 * Perform one HTTP request to a prevalidated target.
	 *
	 * @param array $target    Validated target.
	 * @param int   $timeout   Timeout in seconds.
	 * @param int   $max_bytes Maximum response body size.
	 * @return array{status_code:int,headers:array<string,array<int,string>>,body:string}|WP_Error
	 */
	private static function request_once( array $target, int $timeout, int $max_bytes ) {
		$last_error = '';
		foreach ( $target['ips'] as $ip ) {
			$response = self::request_ip( $target, $ip, $timeout, $max_bytes );
			if ( ! is_wp_error( $response ) ) {
				return $response;
			}

			$last_error = $response->get_error_message();
		}

		return new WP_Error( 'static_site_importer_url_connect_failed', '' !== $last_error ? $last_error : 'Could not connect to the URL.' );
	}

	/**
	 * Perform one HTTP request to a resolved IP.
	 *
	 * @param array  $target    Validated target.
	 * @param string $ip        Resolved public IP.
	 * @param int    $timeout   Timeout in seconds.
	 * @param int    $max_bytes Maximum response body size.
	 * @return array{status_code:int,headers:array<string,array<int,string>>,body:string}|WP_Error
	 */
	private static function request_ip( array $target, string $ip, int $timeout, int $max_bytes ) {
		$remote  = sprintf( 'tcp://%s:%d', str_contains( $ip, ':' ) ? '[' . $ip . ']' : $ip, $target['port'] );
		$context = self::tls_context( $target['host'] );
		$errno   = 0;
		$errstr  = '';
		$socket  = stream_socket_client( $remote, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context );
		if ( false === $socket ) {
			return new WP_Error( 'static_site_importer_url_connect_failed', sprintf( 'Could not connect to %s: %s', $target['host'], $errstr ) );
		}

		stream_set_timeout( $socket, $timeout );
		if ( 'https' === $target['scheme'] ) {
			if ( ! stream_socket_enable_crypto( $socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT ) ) {
				fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes a validated public HTTP socket, not a filesystem handle.
				return new WP_Error( 'static_site_importer_url_tls_failed', 'Could not establish a verified TLS connection to the URL.' );
			}
		}

		$host_header  = str_contains( $target['host'], ':' ) ? '[' . $target['host'] . ']' : $target['host'];
		$default_port = 'https' === $target['scheme'] ? 443 : 80;
		if ( $target['port'] !== $default_port ) {
			$host_header .= ':' . $target['port'];
		}

		$request = 'GET ' . $target['path'] . " HTTP/1.1\r\n"
			. 'Host: ' . $host_header . "\r\n"
			. 'User-Agent: StaticSiteImporter/1.0' . "\r\n"
			. 'Accept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.1' . "\r\n"
			. "Connection: close\r\n\r\n";
		fwrite( $socket, $request ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writes an HTTP request to a validated public socket.

		$raw = '';
		while ( ! feof( $socket ) ) {
			$raw .= fread( $socket, self::BODY_READ_CHUNK ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Reads a bounded HTTP response from a validated public socket.
			if ( strlen( $raw ) > $max_bytes + self::HEADER_MAX_BYTES ) {
				fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes a validated public HTTP socket, not a filesystem handle.
				return new WP_Error( 'static_site_importer_url_too_large', 'The URL response exceeded the maximum allowed size.' );
			}
			$separator = strpos( $raw, "\r\n\r\n" );
			if ( ( false === $separator && strlen( $raw ) > self::HEADER_MAX_BYTES ) || ( false !== $separator && $separator + 4 > self::HEADER_MAX_BYTES ) ) {
				fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes a validated public HTTP socket, not a filesystem handle.
				return new WP_Error( 'static_site_importer_url_too_large', 'The URL response exceeded the maximum allowed size.' );
			}
		}

		$meta = stream_get_meta_data( $socket );
		fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes a validated public HTTP socket, not a filesystem handle.
		if ( ! empty( $meta['timed_out'] ) ) {
			return new WP_Error( 'static_site_importer_url_timeout', 'The URL request timed out.' );
		}

		$separator = strpos( $raw, "\r\n\r\n" );
		if ( false === $separator ) {
			return new WP_Error( 'static_site_importer_url_malformed_response', 'The URL returned a malformed HTTP response.' );
		}

		$header_block = substr( $raw, 0, $separator );
		$body         = substr( $raw, $separator + 4 );
		if ( strlen( $body ) > $max_bytes ) {
			return new WP_Error( 'static_site_importer_url_too_large', 'The URL response exceeded the maximum allowed size.' );
		}

		return self::parse_response( $header_block, $body );
	}

	/**
	 * Parse an HTTP response.
	 *
	 * @param string $header_block Raw response headers.
	 * @param string $body         Raw response body.
	 * @return array{status_code:int,headers:array<string,array<int,string>>,body:string}|WP_Error
	 */
	private static function parse_response( string $header_block, string $body ) {
		$lines = preg_split( "/\r\n|\n|\r/", $header_block );
		if ( ! is_array( $lines ) ) {
			return new WP_Error( 'static_site_importer_url_malformed_response', 'The URL returned malformed HTTP headers.' );
		}

		$status_line = (string) array_shift( $lines );
		if ( ! preg_match( '/^HTTP\/\d(?:\.\d)?\s+(\d{3})\b/', $status_line, $matches ) ) {
			return new WP_Error( 'static_site_importer_url_malformed_response', 'The URL returned a malformed HTTP status line.' );
		}

		$headers = array();
		foreach ( $lines as $line ) {
			if ( ! str_contains( $line, ':' ) ) {
				continue;
			}

			list( $name, $value ) = explode( ':', $line, 2 );
			$name                 = strtolower( trim( $name ) );
			if ( '' === $name ) {
				continue;
			}

			$headers[ $name ][] = trim( $value );
		}

		return array(
			'status_code' => (int) $matches[1],
			'headers'     => $headers,
			'body'        => self::decode_body( $headers, $body ),
		);
	}

	/**
	 * Decode simple transfer encodings.
	 *
	 * @param array<string,array<int,string>> $headers Headers.
	 * @param string                          $body    Body.
	 * @return string
	 */
	private static function decode_body( array $headers, string $body ): string {
		$encoding = strtolower( self::first_header( $headers, 'transfer-encoding' ) );
		if ( str_contains( $encoding, 'chunked' ) ) {
			$decoded = '';
			$offset  = 0;
			while ( true ) {
				$line_end = strpos( $body, "\r\n", $offset );
				if ( false === $line_end ) {
					return $body;
				}

				$size = (int) hexdec( trim( substr( $body, $offset, $line_end - $offset ) ) );
				if ( 0 === $size ) {
					return $decoded;
				}

				$offset   = $line_end + 2;
				$decoded .= substr( $body, $offset, $size );
				$offset  += $size + 2;
			}
		}

		return $body;
	}

	/**
	 * Resolve a host and return all A/AAAA records.
	 *
	 * @param string $host Host.
	 * @return array<int,string>|WP_Error
	 */
	private static function resolve_host_ips( string $host ) {
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return array( $host );
		}

		$provided = function_exists( 'apply_filters' ) ? apply_filters( 'static_site_importer_url_resolved_ips', null, $host ) : null;
		if ( is_wp_error( $provided ) ) {
			return $provided;
		}
		if ( null !== $provided && ! is_array( $provided ) ) {
			return new WP_Error( 'static_site_importer_url_dns_provider_invalid', 'The URL host resolver returned an invalid response.' );
		}

		$ips = is_array( $provided ) ? $provided : array();
		if ( null === $provided && function_exists( 'dns_get_record' ) ) {
			$records = @dns_get_record( $host, DNS_A + DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unsupported runtimes may expose dns_get_record() while warning and returning no records; the fail-closed fallback handles that outcome.
			if ( is_array( $records ) ) {
				foreach ( $records as $record ) {
					if ( isset( $record['ip'] ) ) {
						$ips[] = (string) $record['ip'];
					}
					if ( isset( $record['ipv6'] ) ) {
						$ips[] = (string) $record['ipv6'];
					}
				}
			}
		}

		if ( null === $provided && ! $ips ) {
			$records = @gethostbynamel( $host ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- DNS failure is converted to a reason-coded, fail-closed URL error below.
			if ( is_array( $records ) ) {
				$ips = $records;
			}
		}

		$ips = array_values( array_unique( array_filter( $ips, static fn ( string $ip ): bool => (bool) filter_var( $ip, FILTER_VALIDATE_IP ) ) ) );
		if ( ! $ips ) {
			return new WP_Error( 'static_site_importer_url_dns_failed', 'The URL host could not be resolved.' );
		}

		return $ips;
	}

	/**
	 * Resolve redirect locations relative to the current URL.
	 *
	 * @param string $base_url Current URL.
	 * @param string $location Redirect Location header.
	 * @return string|WP_Error
	 */
	private static function resolve_redirect_url( string $base_url, string $location ) {
		$location = trim( $location );
		if ( '' === $location ) {
			return new WP_Error( 'static_site_importer_url_redirect_missing_location', 'The URL returned an empty redirect Location header.' );
		}

		if ( preg_match( '/^[a-z][a-z0-9+.-]*:/i', $location ) ) {
			return $location;
		}

		$base = wp_parse_url( $base_url );
		if ( ! is_array( $base ) || empty( $base['scheme'] ) || empty( $base['host'] ) ) {
			return new WP_Error( 'static_site_importer_url_redirect_invalid_base', 'The redirect base URL is invalid.' );
		}

		if ( str_starts_with( $location, '//' ) ) {
			return strtolower( (string) $base['scheme'] ) . ':' . $location;
		}

		$origin = strtolower( (string) $base['scheme'] ) . '://' . (string) $base['host'];
		if ( isset( $base['port'] ) ) {
			$origin .= ':' . (int) $base['port'];
		}

		if ( str_starts_with( $location, '/' ) ) {
			return $origin . $location;
		}

		$path = isset( $base['path'] ) ? (string) $base['path'] : '/';
		$dir  = preg_replace( '#/[^/]*$#', '/', $path );

		return $origin . ( '' !== $dir ? $dir : '/' ) . $location;
	}

	/**
	 * Read the first matching header.
	 *
	 * @param array<string,array<int,string>> $headers Headers.
	 * @param string                          $name    Header name.
	 * @return string
	 */
	private static function first_header( array $headers, string $name ): string {
		$name = strtolower( $name );
		return isset( $headers[ $name ][0] ) ? (string) $headers[ $name ][0] : '';
	}

	/**
	 * Determine whether a Content-Type is HTML.
	 *
	 * @param string $content_type Content-Type header.
	 * @return bool
	 */
	private static function is_html_content_type( string $content_type ): bool {
		$type = strtolower( trim( explode( ';', $content_type )[0] ) );
		return in_array( $type, self::HTML_CONTENT_TYPES, true ) || str_ends_with( $type, '+html' );
	}
}
