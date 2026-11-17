<?php
/**
 * Public digital price-list page and shortcode helpers for Sidrena cijena HR.
 *
 * @package SidrenaCijenaHR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * Public human-readable digital price-list page and shortcode.
 */
final class SCHR_Public_Catalog {
	/**
	 * Registers the public catalogue hooks and shortcode.
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'add_rewrite_rules' ) );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_filter( 'pre_handle_404', array( __CLASS__, 'pre_handle_404' ), 10, 2 );
		add_filter( 'redirect_canonical', array( __CLASS__, 'prevent_canonical_redirect' ), 10, 1 );
		add_filter( 'template_include', array( __CLASS__, 'template_include' ), 99 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'wp_head', array( __CLASS__, 'robots_meta' ) );
		add_filter( 'pre_get_document_title', array( __CLASS__, 'document_title' ) );
		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar_menu' ), 999 );
		add_shortcode( 'sidrena_cijena_hr_cjenik', array( __CLASS__, 'shortcode' ) );
	}

	/**
	 * Registers the virtual public catalogue rewrite rule.
	 */
	public static function add_rewrite_rules(): void {
		$settings = SCHR_Plugin::get_settings();
		$slug     = self::sanitize_slug( (string) ( $settings['public_catalog_slug'] ?? 'digitalni-cjenik' ) );
		if ( 'yes' === ( $settings['public_catalog_enabled'] ?? 'yes' ) && $slug ) {
			add_rewrite_rule( '^' . preg_quote( $slug, '/' ) . '/?$', 'index.php?schr_public_catalog=1', 'top' );
		}
	}

	/**
	 * Adds the public catalogue query variable.
	 *
	 * @param array $vars Existing public query variables.
	 *
	 * @return array
	 */
	public static function query_vars( array $vars ): array {
		$vars[] = 'schr_public_catalog';
		return $vars;
	}

	/**
	 * Checks whether the current request is the public catalogue endpoint.
	 *
	 * @return bool
	 */
	public static function is_public_page(): bool {
		if ( '1' === (string) get_query_var( 'schr_public_catalog' ) ) {
			return true;
		}
		return self::request_matches_public_path();
	}

	/**
	 * Checks the raw request path against the configured public catalogue slug.
	 *
	 * @return bool
	 */
	private static function request_matches_public_path(): bool {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}

		$settings = SCHR_Plugin::get_settings();
		if ( 'yes' !== ( $settings['public_catalog_enabled'] ?? 'yes' ) ) {
			return false;
		}

		$slug = self::sanitize_slug( (string) ( $settings['public_catalog_slug'] ?? 'digitalni-cjenik' ) );
		if ( ! $slug || empty( $_SERVER['REQUEST_URI'] ) ) {
			return false;
		}

		$request_uri  = sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) );
		$request_path = (string) wp_parse_url( $request_uri, PHP_URL_PATH );
		$home_path    = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$home_path    = '/' . trim( $home_path, '/' );
		$home_path    = '/' === $home_path ? '' : $home_path;
		$expected     = $home_path . '/' . $slug;

		return untrailingslashit( $request_path ) === untrailingslashit( $expected );
	}

	/**
	 * Converts the virtual catalogue request into a successful WordPress query.
	 *
	 * @param mixed    $preempt Existing pre-handle-404 value.
	 * @param WP_Query $query   Current main query.
	 *
	 * @return mixed
	 */
	public static function pre_handle_404( $preempt, WP_Query $query ) {
		if ( ! self::is_public_page() ) {
			return $preempt;
		}

		$query->set( 'schr_public_catalog', '1' );
		self::prepare_virtual_query( $query );
		status_header( 200 );
		return true;
	}

	/**
	 * Prevents canonical redirects for the virtual catalogue endpoint.
	 *
	 * @param string|false $redirect_url Canonical redirect URL or false.
	 *
	 * @return string|false
	 */
	public static function prevent_canonical_redirect( $redirect_url ) {
		if ( self::is_public_page() ) {
			return false;
		}
		return $redirect_url;
	}

	/**
	 * Neutralizes post-related state for the virtual catalogue endpoint.
	 *
	 * @param WP_Query $query Current main query.
	 */
	private static function prepare_virtual_query( WP_Query $query ): void {
		$query->posts             = array();
		$query->post              = null;
		$query->post_count        = 0;
		$query->current_post      = -1;
		$query->queried_object    = null;
		$query->queried_object_id = 0;
		$query->is_404            = false;
		$query->is_home           = false;
		$query->is_posts_page     = false;
		$query->is_single         = false;
		$query->is_page           = false;
		$query->is_singular       = false;
		$query->is_archive        = false;
		$query->is_search         = false;
		$query->is_feed           = false;
	}

	/**
	 * Removes stale edit links from the admin bar on the virtual catalogue page.
	 *
	 * @param WP_Admin_Bar $wp_admin_bar WordPress admin bar instance.
	 */
	public static function admin_bar_menu( WP_Admin_Bar $wp_admin_bar ): void {
		if ( self::is_public_page() ) {
			// A virtual price-list page has no post to edit. Prevent a stale
			// "Uredi objavu" link inherited from another queried post.
			$wp_admin_bar->remove_node( 'edit' );
		}
	}

	/**
	 * Returns the public catalogue URL.
	 *
	 * @return string
	 */
	public static function public_url(): string {
		$settings = SCHR_Plugin::get_settings();
		$slug     = self::sanitize_slug( (string) ( $settings['public_catalog_slug'] ?? 'digitalni-cjenik' ) );
		return home_url( '/' . $slug . '/' );
	}

	/**
	 * Loads the plugin template for the virtual public catalogue endpoint.
	 *
	 * @param string $template Current template path.
	 *
	 * @return string
	 */
	public static function template_include( string $template ): string {
		if ( ! self::is_public_page() ) {
			return $template;
		}
		$settings = SCHR_Plugin::get_settings();
		if ( 'yes' !== ( $settings['public_catalog_enabled'] ?? 'yes' ) ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			$not_found_template = get_404_template();
			return $not_found_template ? $not_found_template : $template;
		}

		global $wp_query;
		if ( $wp_query instanceof WP_Query ) {
			self::prepare_virtual_query( $wp_query );
		}
		status_header( 200 );
		return SCHR_DIR . 'templates/public-catalog.php';
	}

	/**
	 * Enqueues public catalogue styles when required.
	 */
	public static function enqueue_assets(): void {
		$should_load = self::is_public_page();
		if ( ! $should_load && is_singular() ) {
			global $post;
			if ( $post instanceof WP_Post && has_shortcode( (string) $post->post_content, 'sidrena_cijena_hr_cjenik' ) ) {
				$should_load = true;
			}
		}
		if ( $should_load ) {
			wp_enqueue_style( 'schr-public-catalog', SCHR_URL . 'assets/public-catalog.css', array(), SCHR_VERSION );
		}
	}

	/**
	 * Filters the document title for the virtual catalogue page.
	 *
	 * @param string $title Current document title.
	 *
	 * @return string
	 */
	public static function document_title( string $title ): string {
		if ( ! self::is_public_page() ) {
			return $title; }
		$settings   = SCHR_Plugin::get_settings();
		$page_title = SCHR_I18n::normalize_public_catalog_title( trim( (string) ( $settings['public_catalog_title'] ?? SCHR_I18n::text( static fn() => __( 'Digital price list', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ) ) );
		return ( '' !== $page_title ? $page_title : SCHR_I18n::text( static fn() => __( 'Digital price list', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ) . ' – ' . get_bloginfo( 'name' );
	}

	/**
	 * Adds a body class to the virtual catalogue page.
	 *
	 * @param array $classes Current body classes.
	 *
	 * @return array
	 */
	public static function body_class( array $classes ): array {
		if ( self::is_public_page() ) {
			$classes[] = 'schr-digitalni-cjenik'; }
		return $classes;
	}

	/**
	 * Outputs robots metadata for the public catalogue page.
	 */
	public static function robots_meta(): void {
		if ( self::is_public_page() ) {
			echo "\n<meta name=\"robots\" content=\"noindex,follow\">\n";
		}
	}

	/**
	 * Renders the public catalogue shortcode.
	 *
	 * @return string
	 */
	public static function shortcode(): string {
		return self::content_html();
	}

	/**
	 * Builds the human-readable public catalogue HTML.
	 *
	 * @return string
	 */
	public static function content_html(): string {
		$prepared = SCHR_Exporter::prepare_current_rows();
		if ( is_wp_error( $prepared ) ) {
			return '<section class="schr-public-wrap"><div class="schr-public-card" role="status"><p>' . esc_html( $prepared->get_error_message() ) . '</p></div></section>';
		}
		$settings   = SCHR_Plugin::get_settings();
		$title      = SCHR_I18n::normalize_public_catalog_title( trim( (string) ( $settings['public_catalog_title'] ?? SCHR_I18n::text( static fn() => __( 'Digital price list', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ) ) );
		$title      = '' !== $title ? $title : SCHR_I18n::text( static fn() => __( 'Digital price list', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' );
		$counts     = $prepared['counts'];
		$row_count  = (int) $counts['product'] + (int) $counts['service'];
		$last       = get_option( 'schr_last_snapshot', array() );
		$last_label = SCHR_I18n::text( static fn() => __( 'Not generated yet', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' );
		if ( is_array( $last ) && ! empty( $last['timestamp'] ) ) {
			$last_label = wp_date( 'd.m.Y. \u H:i', (int) $last['timestamp'], wp_timezone() );
		}

		$site_name        = get_bloginfo( 'name' );
		$business_name    = trim( (string) ( $settings['business_name'] ?? '' ) );
		$business_address = SCHR_Plugin::registered_address( $settings );

		ob_start();
		?>
		<section class="schr-public-wrap" aria-labelledby="schr-public-title">
			<header class="schr-public-hero">
				<div>
					<p class="schr-public-kicker"><?php echo esc_html( $site_name ); ?></p>
					<h1 id="schr-public-title"><?php echo esc_html( $title ); ?></h1>
					<p class="schr-public-lead"><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Current machine-readable price lists for products and services.', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></p>
				</div>
				<div class="schr-public-meta" aria-label="<?php echo esc_attr( SCHR_I18n::text( static fn() => __( 'Publisher details', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?>">
					<?php
					if ( $business_name ) :
						?>
						<span><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Published by:', 'web-studio-sime-sidrena-cijena-hr' ) . ' ', 'hr' ) ); ?><strong><?php echo esc_html( $business_name ); ?></strong></span><?php endif; ?>
					<?php
					if ( $business_address ) :
						?>
						<span><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Registered office:', 'web-studio-sime-sidrena-cijena-hr' ) . ' ', 'hr' ) ); ?><strong><?php echo esc_html( $business_address ); ?></strong></span><?php endif; ?>
				</div>
			</header>

			<div class="schr-public-summary" aria-label="<?php echo esc_attr( SCHR_I18n::text( static fn() => __( 'Digital price list summary', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?>">
				<div class="schr-public-stat"><span><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Total items', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></span><strong><?php echo esc_html( (string) $row_count ); ?></strong></div>
				<div class="schr-public-stat"><span><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Products', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></span><strong><?php echo esc_html( (string) $counts['product'] ); ?></strong></div>
				<div class="schr-public-stat"><span><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Services', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></span><strong><?php echo esc_html( (string) $counts['service'] ); ?></strong></div>
				<div class="schr-public-stat is-wide"><span><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Last archived snapshot', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></span><strong><?php echo esc_html( $last_label ); ?></strong></div>
			</div>

			<?php if ( 0 === $row_count ) : ?>
				<div class="schr-public-card"><h2><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'No items', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></h2><p><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'There are currently no products or services within the public digital price list scope.', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></p></div>
			<?php else : ?>
				<div class="schr-public-catalog-grid">
					<div class="schr-public-current-cards">
					<?php if ( $counts['product'] > 0 ) : ?>
						<?php echo self::current_kind_card( 'product', $settings, is_array( $last ) ? $last : array(), (int) $counts['product'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php endif; ?>
					<?php if ( $counts['service'] > 0 ) : ?>
						<?php echo self::current_kind_card( 'service', $settings, is_array( $last ) ? $last : array(), (int) $counts['service'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php endif; ?>
					</div>
					<?php echo self::live_card( $counts ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</div>
			<?php endif; ?>

			<?php if ( 'yes' === ( $settings['public_show_archive'] ?? 'yes' ) ) : ?>
				<?php echo self::archive_html( absint( $settings['public_archive_days'] ?? 35 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php endif; ?>

			<div class="schr-public-note">
				<strong><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Note', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></strong>
				<p><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Product and service price lists are published separately because they contain different data sets and have different update schedules.', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></p>
			</div>
		</section>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Builds the current product or service catalogue card.
	 *
	 * @param string $kind     Item kind.
	 * @param array  $settings Plugin settings.
	 * @param array  $last     Last snapshot metadata.
	 * @param int    $count    Number of items.
	 *
	 * @return string
	 */
	private static function current_kind_card( string $kind, array $settings, array $last, int $count ): string {
		$is_service       = 'service' === $kind;
		$label            = $is_service ? SCHR_I18n::text( static fn() => __( 'Service price list', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) : SCHR_I18n::text( static fn() => __( 'Product price list', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' );
		$slug             = $is_service ? 'usluge' : 'proizvodi';
		$realtime_csv_url = home_url( '/sidrena-cijena-hr/' . $slug . '.csv' );
		$realtime_xml_url = home_url( '/sidrena-cijena-hr/' . $slug . '.xml' );
		$csv_url          = add_query_arg( 'schr_download', '1', $realtime_csv_url );
		$xml_url          = add_query_arg( 'schr_download', '1', $realtime_xml_url );

		ob_start();
		?>
		<div class="schr-public-card schr-public-kind-card is-<?php echo esc_attr( $slug ); ?>">
			<p class="schr-public-status"><span class="schr-public-badge is-live"><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Live', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></span></p>
			<div class="schr-public-card-head">
				<div>
					<h2><?php echo esc_html( $label ); ?></h2>
					<p><?php echo esc_html( $is_service ? SCHR_I18n::text( static fn() => __( 'Separate service price list · 4 columns · updated after each change.', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) : SCHR_I18n::text( static fn() => __( 'Separate product price list · 11 columns · updated daily by 11:00.', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></p>
				</div>
				<span class="schr-public-badge"><?php echo esc_html( SCHR_I18n::items( $count, 'hr' ) ); ?></span>
			</div>
			<div class="schr-public-actions">
				<?php if ( 'yes' === ( $settings['public_show_xml'] ?? 'yes' ) ) : ?>
					<a class="schr-public-button" href="<?php echo esc_url( $xml_url ); ?>"><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Download XML', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></a>
				<?php endif; ?>
				<?php if ( 'yes' === ( $settings['public_show_csv'] ?? 'yes' ) ) : ?>
					<a class="schr-public-button is-secondary" href="<?php echo esc_url( $csv_url ); ?>"><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Download CSV', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></a>
				<?php endif; ?>
			</div>
			<p class="schr-public-endpoints"><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Automated real-time retrieval:', 'web-studio-sime-sidrena-cijena-hr' ) . "\n\t\t\t\t", 'hr' ) ); ?><a href="<?php echo esc_url( $realtime_csv_url ); ?>">CSV</a> ·
				<a href="<?php echo esc_url( $realtime_xml_url ); ?>">XML</a>
			</p>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Lists existing current feeds without introducing new API routes.
	 *
	 * @param array $counts Public item counts by kind.
	 * @return string Escaped card markup.
	 */
	private static function live_card( array $counts ): string {
		ob_start();
		?>
		<aside class="schr-public-card schr-public-live" aria-labelledby="schr-public-live-title">
			<div class="schr-public-card-head">
				<h2 id="schr-public-live-title"><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Automated retrieval', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></h2>
				<span class="schr-public-badge is-live"><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Live', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></span>
			</div>
			<p><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Current data is available to software tools in real time.', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></p>
			<?php
			foreach ( array(
				'product' => 'proizvodi',
				'service' => 'usluge',
			) as $kind => $slug ) :
				?>
					<?php
					if ( empty( $counts[ $kind ] ) ) {
						continue; }
					?>
				<h3><?php echo esc_html( 'product' === $kind ? SCHR_I18n::text( static fn() => __( 'Products', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) : SCHR_I18n::text( static fn() => __( 'Services', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></h3>
					<?php
					foreach ( array(
						'CSV'      => home_url( '/sidrena-cijena-hr/' . $slug . '.csv' ),
						'XML'      => home_url( '/sidrena-cijena-hr/' . $slug . '.xml' ),
						'JSON API' => rest_url( 'sidrena-cijena-hr/v1/cjenik/' . $slug ),
					) as $label => $url ) {
						echo self::live_url_row( $label, $url ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					}
					?>
			<?php endforeach; ?>
			<?php echo self::live_url_row( 'Manifest', rest_url( 'sidrena-cijena-hr/v1/manifest' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		</aside>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Renders a labelled, readable endpoint and its matching action.
	 *
	 * @param string $label Endpoint format.
	 * @param string $url   Existing public endpoint.
	 * @return string Escaped row markup.
	 */
	private static function live_url_row( string $label, string $url ): string {
		return '<div class="schr-public-live-row"><strong>' . esc_html( $label ) . '</strong><code>' . esc_html( $url ) . '</code><a href="' . esc_url( $url ) . '">' . esc_html( SCHR_I18n::text( static fn() => __( 'Open', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ) . '</a></div>';
	}

	/**
	 * Builds the public archive table.
	 *
	 * @param int $days Number of archive days to display.
	 *
	 * @return string
	 */
	private static function archive_html( int $days ): string {
		$days      = max( 1, $days );
		$cutoff    = time() - DAY_IN_SECONDS * $days;
		$snapshots = array_reverse( (array) get_option( 'schr_snapshots', array() ) );
		$items     = array();
		foreach ( $snapshots as $snapshot ) {
			$ts = isset( $snapshot['timestamp'] ) ? (int) $snapshot['timestamp'] : 0;
			if ( $ts && $ts < $cutoff ) {
				continue; }
			$items[] = $snapshot;
		}

		ob_start();
		?>
		<div class="schr-public-card schr-public-archive">
			<p class="schr-public-status"><span class="schr-public-badge"><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Archive', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></span></p>
			<div class="schr-public-card-head">
				<div>
					<h2><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Price-list archive', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></h2>
					<p><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Previously generated versions are available for the last', 'web-studio-sime-sidrena-cijena-hr' ) . ' ', 'hr' ) ); ?><?php echo esc_html( (string) $days ); ?><?php echo esc_html( SCHR_I18n::text( static fn() => ' ' . __( 'days.', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></p>
				</div>
				<span class="schr-public-badge"><?php echo esc_html( SCHR_I18n::items( count( $items ), 'hr' ) ); ?></span>
			</div>
			<?php if ( ! $items ) : ?>
				<p class="schr-public-empty"><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'There are no archived price-list versions yet.', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></p>
			<?php else : ?>
				<div class="schr-public-table-wrap">
					<table class="schr-public-table">
						<caption class="screen-reader-text"><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Archive of previously generated digital price lists', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></caption>
						<thead><tr><th scope="col"><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Date and time', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></th><th scope="col"><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Storage number', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></th><th scope="col"><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Products', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></th><th scope="col"><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Services', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></th><th scope="col"><?php echo esc_html( SCHR_I18n::text( static fn() => __( 'Legacy format', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) ); ?></th></tr></thead>
						<tbody>
						<?php
						foreach ( $items as $snapshot ) :
							$ts   = ! empty( $snapshot['timestamp'] ) ? (int) $snapshot['timestamp'] : 0;
							$when = $ts ? wp_date( 'd.m.Y. H:i:s', $ts, wp_timezone() ) : (string) ( $snapshot['created'] ?? '' );
							?>
							<tr>
								<td><?php echo esc_html( $when ); ?></td>
								<td>#<?php echo esc_html( (string) ( $snapshot['sequence'] ?? '' ) ); ?></td>
								<td class="schr-public-file-links"><?php echo self::archive_kind_links( $snapshot, 'product', $when ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
								<td class="schr-public-file-links"><?php echo self::archive_kind_links( $snapshot, 'service', $when ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
								<td class="schr-public-file-links"><?php echo self::archive_legacy_links( $snapshot, $when ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Builds archive links for a product or service snapshot.
	 *
	 * @param array  $snapshot Snapshot metadata.
	 * @param string $kind     Item kind.
	 * @param string $when     Human-readable snapshot time.
	 *
	 * @return string
	 */
	private static function archive_kind_links( array $snapshot, string $kind, string $when ): string {
		$links = array();
		$label = 'service' === $kind ? 'usluge' : 'proizvodi';
		if ( ! empty( $snapshot[ $kind . '_xml_url' ] ) ) {
			$links[] = '<a href="' . esc_url( $snapshot[ $kind . '_xml_url' ] ) . '" aria-label="XML ' . esc_attr( $label . ', ' . $when ) . '">XML</a>';
		}
		if ( ! empty( $snapshot[ $kind . '_csv_url' ] ) ) {
			$links[] = '<a href="' . esc_url( $snapshot[ $kind . '_csv_url' ] ) . '" aria-label="CSV ' . esc_attr( $label . ', ' . $when ) . '">CSV</a>';
		}
		return ! empty( $links ) ? implode( ' ', $links ) : '—';
	}

	/**
	 * Builds archive links for a legacy combined snapshot.
	 *
	 * @param array  $snapshot Snapshot metadata.
	 * @param string $when     Human-readable snapshot time.
	 *
	 * @return string
	 */
	private static function archive_legacy_links( array $snapshot, string $when ): string {
		if ( ! empty( $snapshot['format'] ) && 'split-v1' === $snapshot['format'] ) {
			return '—'; }
		$links = array();
		if ( ! empty( $snapshot['xml_url'] ) ) {
			/* translators: %1$s: archived price-list date and time. */
			$links[] = '<a href="' . esc_url( $snapshot['xml_url'] ) . '" aria-label="' . esc_attr( sprintf( SCHR_I18n::text( static fn() => __( 'Older XML price list, %1$s', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ), $when ) ) . '">XML</a>';
		}
		if ( ! empty( $snapshot['csv_url'] ) ) {
			/* translators: %1$s: archived price-list date and time. */
			$links[] = '<a href="' . esc_url( $snapshot['csv_url'] ) . '" aria-label="' . esc_attr( sprintf( SCHR_I18n::text( static fn() => __( 'Older CSV price list, %1$s', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ), $when ) ) . '">CSV</a>';
		}
		return ! empty( $links ) ? implode( ' ', $links ) : '—';
	}

	/**
	 * Sanitizes the configured public catalogue slug.
	 *
	 * @param string $slug Requested slug.
	 *
	 * @return string
	 */
	public static function sanitize_slug( string $slug ): string {
		$slug = sanitize_title( $slug );
		return '' !== $slug ? $slug : 'digitalni-cjenik';
	}
}
