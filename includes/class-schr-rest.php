<?php
/**
 * Public REST API and machine-readable feed routing for Sidrena cijena HR.
 *
 * @package SidrenaCijenaHR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * Exposes public price-list endpoints and cached REST representations.
 */
final class SCHR_REST {
	private const PUBLIC_CACHE_TTL = 300;

	/**
	 * Registers public feed and REST API hooks.
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'add_rewrite_rules' ) );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'template_redirect', array( __CLASS__, 'serve_feed' ) );

		add_action(
			'rest_api_init',
			static function () {
				register_rest_route(
					'sidrena-cijena-hr/v1',
					'/cjenik',
					array(
						'methods'             => 'GET',
						'permission_callback' => array( __CLASS__, 'public_read_permission' ),
						'callback'            => array( __CLASS__, 'catalog_index' ),
					)
				);
				register_rest_route(
					'sidrena-cijena-hr/v1',
					'/cjenik/proizvodi',
					array(
						'methods'             => 'GET',
						'permission_callback' => array( __CLASS__, 'public_read_permission' ),
						'callback'            => array( __CLASS__, 'catalog_products' ),
						'args'                => self::paging_args(),
					)
				);
				register_rest_route(
					'sidrena-cijena-hr/v1',
					'/cjenik/usluge',
					array(
						'methods'             => 'GET',
						'permission_callback' => array( __CLASS__, 'public_read_permission' ),
						'callback'            => array( __CLASS__, 'catalog_services' ),
						'args'                => self::paging_args(),
					)
				);
				register_rest_route(
					'sidrena-cijena-hr/v1',
					'/manifest',
					array(
						'methods'             => 'GET',
						'permission_callback' => array( __CLASS__, 'public_read_permission' ),
						'callback'            => array( __CLASS__, 'manifest' ),
					)
				);
			}
		);
	}

	/**
	 * Returns validated pagination arguments for public REST collection routes.
	 *
	 * @return array
	 */
	private static function paging_args(): array {
		return array(
			'page'     => array(
				'type'              => 'integer',
				'default'           => 1,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
			),
			'per_page' => array(
				'type'              => 'integer',
				'default'           => 100,
				'minimum'           => 1,
				'maximum'           => 200,
				'sanitize_callback' => 'absint',
			),
		);
	}

	/**
	 * Allows anonymous access because the digital price lists are intentionally public resources.
	 *
	 * @return bool
	 */
	public static function public_read_permission(): bool {
		return true;
	}

	/**
	 * Registers public CSV/XML rewrite rules.
	 */
	public static function add_rewrite_rules(): void {
		add_rewrite_rule( '^sidrena-cijena-hr/(proizvodi|usluge)\.(csv|xml)$', 'index.php?schr_feed_kind=$matches[1]&schr_feed_format=$matches[2]', 'top' );
		// Legacy URL from pre-split RC builds. It never returns a mixed file.
		add_rewrite_rule( '^sidrena-cijena-hr/cjenik\.(csv|xml)$', 'index.php?schr_legacy_feed=$matches[1]', 'top' );
	}

	/**
	 * Adds public feed query variables.
	 *
	 * @param array $vars Existing public query variables.
	 *
	 * @return array
	 */
	public static function query_vars( array $vars ): array {
		$vars[] = 'schr_feed_kind';
		$vars[] = 'schr_feed_format';
		$vars[] = 'schr_download';
		$vars[] = 'schr_legacy_feed';
		return $vars;
	}

	/**
	 * Serves matching public CSV/XML feed requests.
	 */
	public static function serve_feed(): void {
		$legacy = (string) get_query_var( 'schr_legacy_feed' );
		if ( in_array( $legacy, array( 'csv', 'xml' ), true ) ) {
			self::serve_legacy_feed( $legacy );
		}

		$kind_slug = (string) get_query_var( 'schr_feed_kind' );
		$format    = (string) get_query_var( 'schr_feed_format' );
		if ( ! in_array( $kind_slug, array( 'proizvodi', 'usluge' ), true ) || ! in_array( $format, array( 'csv', 'xml' ), true ) ) {
			return;
		}

		$kind     = 'usluge' === $kind_slug ? 'service' : 'product';
		$download = get_query_var( 'schr_download' );
		self::serve_kind_feed( $kind, $format, '1' === $download );
	}

	/**
	 * Handles the legacy combined-feed URL and redirects when one item type exists.
	 *
	 * @param string $format Requested feed format.
	 */
	private static function serve_legacy_feed( string $format ): void {
		$prepared = SCHR_Exporter::prepare_current_rows();
		if ( is_wp_error( $prepared ) ) {
			status_header( 503 );
			nocache_headers();
			header( 'Retry-After: 2' );
			header( 'Content-Type: text/plain; charset=UTF-8' );
			echo esc_html( $prepared->get_error_code() );
			exit;
		}
		$counts = $prepared['counts'];
		if ( $counts['product'] > 0 && 0 === $counts['service'] ) {
			wp_safe_redirect( home_url( '/sidrena-cijena-hr/proizvodi.' . $format ), 301 );
			exit;
		}
		if ( $counts['service'] > 0 && 0 === $counts['product'] ) {
			wp_safe_redirect( home_url( '/sidrena-cijena-hr/usluge.' . $format ), 301 );
			exit;
		}

		nocache_headers();
		header( 'Content-Type: text/plain; charset=UTF-8' );
		if ( 0 === $counts['product'] && 0 === $counts['service'] ) {
			status_header( 404 );
			echo esc_html( SCHR_I18n::text( static fn() => __( 'There are no items in the public price list.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
			exit;
		}

		status_header( 409 );
		/* translators: %1$s: product feed path; %2$s: service feed path. */
		echo esc_html( sprintf( SCHR_I18n::text( static fn() => __( 'Product and service price lists are published separately. Use %1$s or %2$s.', 'web-studio-sime-sidrena-cijena-hr' ) ), '/sidrena-cijena-hr/proizvodi.' . $format, '/sidrena-cijena-hr/usluge.' . $format ) );
		exit;
	}

	/**
	 * Serves a product or service CSV/XML feed.
	 *
	 * @param string $kind   Item kind.
	 * @param string $format Requested feed format.
	 * @param bool   $download Whether to download the current feed as an attachment.
	 */
	private static function serve_kind_feed( string $kind, string $format, bool $download = false ): void {
		if ( ! SCHR_Plugin::file_naming_complete() ) {
			status_header( 503 );
			nocache_headers();
			header( 'Content-Type: text/plain; charset=UTF-8' );
			echo esc_html( SCHR_I18n::text( static fn() => __( 'The Digital price list is not fully configured yet. Complete the business and outlet details.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
			exit;
		}

		$prepared = SCHR_Exporter::prepare_current_rows();
		if ( is_wp_error( $prepared ) ) {
			status_header( 503 );
			nocache_headers();
			header( 'Retry-After: 2' );
			header( 'Content-Type: text/plain; charset=UTF-8' );
			echo esc_html( $prepared->get_error_code() );
			exit;
		}
		if ( $prepared['counts'][ $kind ] < 1 ) {
			status_header( 404 );
			nocache_headers();
			header( 'Content-Type: text/plain; charset=UTF-8' );
			echo esc_html( 'service' === $kind ? SCHR_I18n::text( static fn() => __( 'There are no services in the public price list.', 'web-studio-sime-sidrena-cijena-hr' ) ) : SCHR_I18n::text( static fn() => __( 'There are no products in the public price list.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
			exit;
		}

		status_header( 200 );
		nocache_headers();
		header( 'X-Robots-Tag: noindex, follow', true );
		header( 'X-Content-Type-Options: nosniff', true );

		if ( 'csv' === $format ) {
			header( 'Content-Type: text/csv; charset=UTF-8' );
			header( 'Content-Disposition: ' . ( $download ? 'attachment' : 'inline' ) . '; filename="' . sanitize_file_name( SCHR_Exporter::public_filename( 'csv', $kind ) ) . '"' );
			if ( true !== SCHR_Exporter::stream_cached_feed( 'csv', $kind ) ) {
				if ( ! headers_sent() ) {
					status_header( 503 );
				}
			}
			exit;
		}

		header( 'Content-Type: application/xml; charset=UTF-8' );
			header( 'Content-Disposition: ' . ( $download ? 'attachment' : 'inline' ) . '; filename="' . sanitize_file_name( SCHR_Exporter::public_filename( 'xml', $kind ) ) . '"' );
		if ( true !== SCHR_Exporter::stream_cached_feed( 'xml', $kind ) && ! headers_sent() ) {
			status_header( 503 );
		}
		exit;
	}

	/**
	 * Returns the public price-list API index.
	 *
	 * @return WP_REST_Response
	 */
	public static function catalog_index(): WP_REST_Response {
		if ( ! SCHR_Plugin::file_naming_complete() ) {
			return new WP_REST_Response(
				array(
					'code'    => 'schr_setup_incomplete',
					'message' => SCHR_I18n::text( static fn() => __( 'The Digital price list is not fully configured yet.', 'web-studio-sime-sidrena-cijena-hr' ) ),
				),
				503
			);
		}
		$prepared = SCHR_Exporter::prepare_current_rows();
		if ( is_wp_error( $prepared ) ) {
			$response = new WP_REST_Response( array( 'code' => $prepared->get_error_code() ), 503 );
			$response->header( 'Retry-After', '2' );
			return $response;
		}
		$counts = $prepared['counts'];
		return new WP_REST_Response(
			array(
				'generated' => current_datetime()->format( DATE_ATOM ),
				'currency'  => get_woocommerce_currency(),
				'products'  => array(
					'count'    => (int) $counts['product'],
					'json_url' => rest_url( 'sidrena-cijena-hr/v1/cjenik/proizvodi' ),
					'csv_url'  => home_url( '/sidrena-cijena-hr/proizvodi.csv' ),
					'xml_url'  => home_url( '/sidrena-cijena-hr/proizvodi.xml' ),
				),
				'services'  => array(
					'count'    => (int) $counts['service'],
					'json_url' => rest_url( 'sidrena-cijena-hr/v1/cjenik/usluge' ),
					'csv_url'  => home_url( '/sidrena-cijena-hr/usluge.csv' ),
					'xml_url'  => home_url( '/sidrena-cijena-hr/usluge.xml' ),
				),
			),
			200
		);
	}

	/**
	 * Invalidates cached public REST responses by incrementing the cache version.
	 */
	public static function invalidate_public_cache(): void {
		$version = absint( get_option( 'schr_public_cache_version', 1 ) );
		update_option( 'schr_public_cache_version', max( 1, $version + 1 ), false );
	}

	/**
	 * Builds a versioned transient key for a paginated public REST response.
	 *
	 * @param string $kind     Item kind.
	 * @param int    $page     Page number.
	 * @param int    $per_page Items per page.
	 * @param string $epoch    Confirmed public feed epoch.
	 *
	 * @return string
	 */
	private static function public_cache_key( string $kind, int $page, int $per_page, string $epoch ): string {
		$version  = absint( get_option( 'schr_public_cache_version', 1 ) );
		$settings = SCHR_Plugin::get_settings();
		$scope    = (string) ( $settings['catalog_scope'] ?? 'not_hidden' );
		return 'schr_rest_' . md5( implode( '|', array( $epoch, (string) $version, $scope, $kind, (string) $page, (string) $per_page ) ) );
	}

	/**
	 * Returns one paginated REST page of public product rows.
	 *
	 * @param WP_REST_Request $request Current REST request.
	 *
	 * @return WP_REST_Response
	 */
	public static function catalog_products( WP_REST_Request $request ): WP_REST_Response {
		return self::catalog_json_kind( $request, 'product' );
	}

	/**
	 * Returns one paginated REST page of public service rows.
	 *
	 * @param WP_REST_Request $request Current REST request.
	 *
	 * @return WP_REST_Response
	 */
	public static function catalog_services( WP_REST_Request $request ): WP_REST_Response {
		return self::catalog_json_kind( $request, 'service' );
	}

	/**
	 * Builds a cached paginated REST response for one public item kind.
	 *
	 * @param WP_REST_Request $request Current REST request.
	 * @param string          $kind    Item kind.
	 *
	 * @return WP_REST_Response
	 */
	private static function catalog_json_kind( WP_REST_Request $request, string $kind ): WP_REST_Response {
		if ( ! SCHR_Exporter::acquire_current_reader() ) {
			return new WP_REST_Response( array( 'code' => 'schr_feed_busy' ), 503 );
		}
		if ( ! SCHR_Plugin::file_naming_complete() ) {
			return new WP_REST_Response(
				array(
					'code'    => 'schr_setup_incomplete',
					'message' => SCHR_I18n::text( static fn() => __( 'The Digital price list is not fully configured yet.', 'web-studio-sime-sidrena-cijena-hr' ) ),
				),
				503
			);
		}

		$kind     = 'service' === $kind ? 'service' : 'product';
		$page     = max( 1, absint( null !== $request->get_param( 'page' ) ? $request->get_param( 'page' ) : 1 ) );
		$per_page = absint( null !== $request->get_param( 'per_page' ) ? $request->get_param( 'per_page' ) : 100 );
		$per_page = max( 1, min( 200, $per_page ) );
		$epoch    = SCHR_Exporter::public_feed_epoch();
		if ( is_wp_error( $epoch ) ) {
			return new WP_REST_Response(
				array(
					'code'    => $epoch->get_error_code(),
					'message' => $epoch->get_error_message(),
				),
				503
			);
		}
		$cache_key = self::public_cache_key( $kind, $page, $per_page, $epoch );
		$cached    = get_transient( $cache_key );

		if ( is_array( $cached ) ) {
			$current = SCHR_Exporter::public_feed_epoch();
			if ( $current !== $epoch ) {
				return new WP_REST_Response( array( 'code' => is_wp_error( $current ) ? $current->get_error_code() : 'schr_feed_epoch_changed' ), 503 );
			}
			$response = new WP_REST_Response( $cached, 200 );
			$response->header( 'Cache-Control', 'public, no-cache, must-revalidate' );
			return $response;
		}

		// Primary path: read the requested page from the cached canonical CSV.
		// This avoids repeatedly constructing every WooCommerce product object.
		$page_data = SCHR_Exporter::cached_public_page( $kind, $page, $per_page );

		if ( is_wp_error( $page_data ) ) {
			// Only the exporter may perform a protected, complete-spool fallback.
			return new WP_REST_Response(
				array(
					'code'    => $page_data->get_error_code(),
					'message' => $page_data->get_error_message(),
				),
				503
			);
		}
		$total = (int) $page_data['total'];
		$items = (array) $page_data['items'];

		$pages = max( 1, (int) ceil( $total / $per_page ) );
		$slug  = SCHR_Exporter::kind_slug( $kind );

		$payload = array(
			'generated' => current_datetime()->format( DATE_ATOM ),
			'type'      => $slug,
			'currency'  => get_woocommerce_currency(),
			'page'      => $page,
			'per_page'  => $per_page,
			'total'     => $total,
			'pages'     => $pages,
			'items'     => $items,
			'csv_url'   => home_url( '/sidrena-cijena-hr/' . $slug . '.csv' ),
			'xml_url'   => home_url( '/sidrena-cijena-hr/' . $slug . '.xml' ),
		);

		// A later invalidation makes this epoch-specific key unreachable.
		set_transient( $cache_key, $payload, self::PUBLIC_CACHE_TTL );
		$current = SCHR_Exporter::public_feed_epoch();
		if ( $current !== $epoch ) {
			return new WP_REST_Response( array( 'code' => is_wp_error( $current ) ? $current->get_error_code() : 'schr_feed_epoch_changed' ), 503 );
		}

		$response = new WP_REST_Response( $payload, 200 );
		$response->header( 'Cache-Control', 'public, no-cache, must-revalidate' );
		return $response;
	}

	/**
	 * Returns public metadata for archived machine-readable price-list snapshots.
	 *
	 * @return WP_REST_Response
	 */
	public static function manifest(): WP_REST_Response {
		if ( ! SCHR_Plugin::file_naming_complete() ) {
			return new WP_REST_Response(
				array(
					'code'    => 'schr_setup_incomplete',
					'message' => SCHR_I18n::text( static fn() => __( 'The Digital price list is not fully configured yet.', 'web-studio-sime-sidrena-cijena-hr' ) ),
				),
				503
			);
		}
		$snapshots = array_reverse( (array) get_option( 'schr_snapshots', array() ) );
		$public    = array_map(
			static function ( $s ) {
				return array(
					'created'       => $s['created'] ?? '',
					'sequence'      => $s['sequence'] ?? '',
					'product_count' => $s['product_count'] ?? '',
					'service_count' => $s['service_count'] ?? '',
					'products'      => array(
						'csv_url' => $s['product_csv_url'] ?? '',
						'xml_url' => $s['product_xml_url'] ?? '',
					),
					'services'      => array(
						'csv_url' => $s['service_csv_url'] ?? '',
						'xml_url' => $s['service_xml_url'] ?? '',
					),
					'legacy'        => array(
						'csv_url' => $s['csv_url'] ?? '',
						'xml_url' => $s['xml_url'] ?? '',
					),
				);
			},
			$snapshots
		);
		return new WP_REST_Response( array( 'snapshots' => $public ), 200 );
	}
}
