<?php
/**
 * Import and export helpers for Sidrena cijena HR.
 *
 * @package SidrenaCijenaHR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * Safe import/export of historical/reference price metadata.
 * Current WooCommerce regular/sale prices are never modified by this class.
 */
final class SCHR_Import_Export {
	private const PREVIEW_PREFIX  = 'schr_import_preview_';
	private const BACKUP_PREFIX   = 'schr_import_backup_';
	private const NOTICE_PREFIX   = 'schr_import_notice_';
	private const LAST_TOKEN_META = '_schr_last_import_token';
	private const PREVIEW_TTL     = 2 * HOUR_IN_SECONDS;
	private const BACKUP_TTL      = 7 * DAY_IN_SECONDS;
	private const BATCH_SIZE      = 50;
	private const MAX_FILE_SIZE   = 10485760; // 10 MB.
	private const MAX_COLUMNS     = 64;
	private const MAX_CELL_LEN    = 16384;

	/**
	 * Registers import/export hooks.
	 */
	public static function init(): void {
		add_action( 'admin_post_schr_export_history', array( __CLASS__, 'download_export' ) );
		add_action( 'admin_post_schr_export_template', array( __CLASS__, 'download_template' ) );
		add_action( 'wp_ajax_schr_import_apply', array( __CLASS__, 'ajax_apply' ) );
		add_action( 'wp_ajax_schr_import_rollback', array( __CLASS__, 'ajax_rollback' ) );
	}

	/**
	 * Renders the import/export administration tab.
	 */
	public static function render_tab(): void {
		// Read-only preview token used only to display an already-authorized import preview.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$preview_token = isset( $_GET['preview'] ) ? sanitize_key( wp_unslash( $_GET['preview'] ) ) : '';
		$preview       = $preview_token ? self::get_preview( $preview_token ) : null;

		echo '<section class="schr-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Historical / reference prices', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Export existing data, edit it in a table and safely import it back. Import does not change the current WooCommerce regular or sale price.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div>';
		echo '<div class="schr-doc-callout is-info"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Typical use case', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'The store installed the plugin after the reference date and today\'s prices are no longer the same. Download the working CSV table, enter the actual historical values and review them before applying the import.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		echo '<div class="schr-import-actions">';
		echo '<a class="button button-primary" href="' . esc_url( self::export_url( false ) ) . '">' . esc_html( SCHR_I18n::text( static fn() => __( 'Export current data', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a>';
		echo '<a class="button" href="' . esc_url( self::export_url( true ) ) . '">' . esc_html( SCHR_I18n::text( static fn() => __( 'Download working CSV table', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a>';
		echo '</div>';
		echo '<div class="schr-doc-callout is-info" style="margin-top:14px"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Public price-list templates (XLSX)', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'To prepare a price list from scratch, you can use the original Web Studio Šime templates for products and services. The first row of the data sheet matches the public price-list structure; after completing it, save the sheet as CSV UTF-8 for machine-readable publication.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p><p class="schr-import-actions"><a class="button" href="' . esc_url( SCHR_URL . 'assets/templates/sidrena-cijena-hr-predlozak-proizvodi.xlsx' ) . '" download>' . esc_html( SCHR_I18n::text( static fn() => __( 'Product price-list template (XLSX)', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a><a class="button" href="' . esc_url( SCHR_URL . 'assets/templates/sidrena-cijena-hr-predlozak-usluge.xlsx' ) . '" download>' . esc_html( SCHR_I18n::text( static fn() => __( 'Service price-list template (XLSX)', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a></p><p><small>' . esc_html( SCHR_I18n::text( static fn() => __( 'The templates were created from scratch for Sidrena cijena HR / Web Studio Šime. The instructions in the files include a link to the official HOK information as a reference.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</small></p></div>';
		echo '</section>';

		echo '<div class="schr-two-col schr-import-top">';
		echo '<section class="schr-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( '1. Upload CSV', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'CSV files separated by comma, semicolon or tab are supported. The maximum file size is 10 MB.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div>';
		echo '<form method="post" enctype="multipart/form-data" class="schr-settings-form">';
		wp_nonce_field( 'schr_admin_action', 'schr_nonce' );
		echo '<input type="hidden" name="schr_action" value="import_preview"><input type="hidden" name="schr_tab" value="import">';
		echo '<label class="schr-file-drop"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'CSV with historical prices', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><input type="file" name="history_csv" accept=".csv,text/csv,text/plain" required><span>' . esc_html( SCHR_I18n::text( static fn() => __( 'The safest option is to start with the working CSV table generated by this plugin for your existing catalog.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span></label>';
		echo '<p><button class="button button-primary">' . esc_html( SCHR_I18n::text( static fn() => __( 'Review import', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</button></p>';
		echo '</form></section>';

		echo '<section class="schr-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'How are items matched?', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'The plugin first uses the WooCommerce ID, then the SKU if the ID is unavailable.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div>';
		echo '<ul class="schr-doc-list"><li><strong>product_id</strong>' . esc_html( SCHR_I18n::text( static fn() => ' ' . __( '— the most reliable matching method.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</li><li><strong>sku</strong>' . esc_html( SCHR_I18n::text( static fn() => ' ' . __( '— the fallback matching method.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</li><li><strong>sidrena_cijena</strong>' . esc_html( SCHR_I18n::text( static fn() => ' ' . __( '— the historical price on the reference date.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</li><li><strong>referentni_datum</strong>' . esc_html( SCHR_I18n::text( static fn() => ' ' . __( '— e.g. 2026-09-10 or 10.09.2026.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</li><li><strong>uvedeno_nakon_referentnog_datuma</strong>' . esc_html( SCHR_I18n::text( static fn() => ' ' . __( '— YES/NO.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</li><li><strong>naziv_posebnog_oblika_prodaje</strong> / <strong>tip_stavke</strong>' . esc_html( SCHR_I18n::text( static fn() => ' ' . __( '— optional data.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</li></ul>';
		echo '<div class="schr-doc-callout is-warning"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Important', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'The WooCommerce regular or sale price is not imported. Columns with current prices are present only as a verification aid.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		echo '</section></div>';

		if ( is_array( $preview ) ) {
			self::render_preview( $preview_token, $preview );
		}

		self::render_last_backup();
	}

	/**
	 * Validates an uploaded CSV file and creates an import preview.
	 *
	 * @return string|WP_Error
	 */
	public static function handle_preview_upload(): string|WP_Error {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers the manage_woocommerce capability.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return new WP_Error( 'permission', SCHR_I18n::text( static fn() => __( 'You do not have permission to import.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		}
		check_admin_referer( 'schr_admin_action', 'schr_nonce' );
		// Uploaded-file metadata cannot be sanitized as one scalar value; each field is validated below.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( empty( $_FILES['history_csv'] ) || ! is_array( $_FILES['history_csv'] ) ) {
			return new WP_Error( 'missing_file', SCHR_I18n::text( static fn() => __( 'Select a CSV file.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		}
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$file = $_FILES['history_csv'];
		if ( ! empty( $file['error'] ) ) {
			return new WP_Error( 'upload_error', SCHR_I18n::text( static fn() => __( 'CSV upload failed.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		}
		if ( empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'invalid_upload', SCHR_I18n::text( static fn() => __( 'The CSV file is not a valid upload.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		}
		$size = (int) ( $file['size'] ?? 0 );
		if ( $size <= 0 ) {
			return new WP_Error( 'empty_upload', SCHR_I18n::text( static fn() => __( 'The CSV file is empty.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		}
		if ( $size > self::MAX_FILE_SIZE ) {
			return new WP_Error( 'file_too_large', SCHR_I18n::text( static fn() => __( 'The CSV file is larger than the allowed 10 MB.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		}
		$name = sanitize_file_name( (string) ( $file['name'] ?? '' ) );
		if ( 'csv' !== strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) ) {
			return new WP_Error( 'bad_extension', SCHR_I18n::text( static fn() => __( 'The file must have a .csv extension.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		}

		if ( ! class_exists( 'WP_Filesystem_Direct' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		}

		$filesystem    = new WP_Filesystem_Direct( null );
		$file_contents = $filesystem->get_contents( $file['tmp_name'] );
		$sample        = false === $file_contents ? false : substr( $file_contents, 0, 4096 );
		if ( false === $sample || false !== strpos( $sample, "\0" ) ) {
			return new WP_Error( 'binary_upload', SCHR_I18n::text( static fn() => __( 'The file does not appear to be a text CSV.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		}

		$parsed = self::parse_csv_file( $file['tmp_name'], $name );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		$token   = strtolower( wp_generate_password( 24, false, false ) );
		$payload = array(
			'user_id'   => get_current_user_id(),
			'created'   => time(),
			'filename'  => $name,
			'started'   => false,
			'delimiter' => $parsed['delimiter'],
			'rows'      => $parsed['rows'],
			'summary'   => $parsed['summary'],
		);
		set_transient( self::preview_key( $token ), $payload, self::PREVIEW_TTL );
		return $token;
	}

	/**
	 * Stores a short-lived import notice for the current user.
	 *
	 * @param string $message Notice message.
	 */
	public static function set_notice( string $message ): void {
		set_transient( self::NOTICE_PREFIX . get_current_user_id(), sanitize_text_field( $message ), 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Gets and removes the current user's import notice.
	 *
	 * @return string
	 */
	public static function pull_notice(): string {
		$key = self::NOTICE_PREFIX . get_current_user_id();
		$msg = (string) get_transient( $key );
		delete_transient( $key );
		return $msg;
	}

	/**
	 * Downloads the current import/export data as CSV.
	 */
	public static function download_export(): void {
		self::authorize_download( 'schr_export_history' );
		self::send_csv( false );
	}

	/**
	 * Downloads the import template as CSV.
	 */
	public static function download_template(): void {
		self::authorize_download( 'schr_export_template' );
		self::send_csv( true );
	}

	/**
	 * Streams an export or template CSV to the browser.
	 *
	 * @param bool $blank_history Whether historical fields should be blank.
	 */
	private static function send_csv( bool $blank_history ): void {
		nocache_headers();
		$suffix   = $blank_history ? 'predlozak' : 'povijesne-cijene';
		$filename = 'sidrena-cijena-hr-' . $suffix . '-' . wp_date( 'Ymd-His', time(), wp_timezone() ) . '.csv';
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'X-Content-Type-Options: nosniff' );

		$out = fopen( 'php://output', 'w' );
		if ( ! $out ) {
			exit; }
		// Streaming directly to the HTTP response avoids buffering large catalog exports in memory.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, self::headers(), ';' );
		SCHR_Data::walk_managed_products(
			static function ( WC_Product $product ) use ( $out, $blank_history ) {
				$anchor       = $blank_history ? '' : SCHR_Data::anchor_price( $product );
				$date         = $blank_history ? '' : (string) $product->get_meta( SCHR_Data::META_ANCHOR_DATE, true );
				$introduced   = $blank_history ? '' : ( 'yes' === $product->get_meta( SCHR_Data::META_INTRODUCED_LATER, true ) ? 'DA' : 'NE' );
				$sale_name    = $blank_history ? '' : (string) $product->get_meta( SCHR_Data::META_SPECIAL_SALE_NAME, true );
				$lowest_30d   = $blank_history ? '' : (string) $product->get_meta( SCHR_Price_History::META_MANUAL, true );
				$item_kind    = $blank_history ? '' : SCHR_Data::item_kind( $product );
				$legal_values = array();
				foreach ( SCHR_Legal::item_fields() as $field ) {
					$key            = 'ean_barcode' === $field ? SCHR_Data::META_EAN : '_schr_' . $field;
					$legal_values[] = $blank_history ? '' : self::spreadsheet_safe_text( (string) $product->get_meta( $key, true ) );
				}
				fputcsv(
					$out,
					array_merge(
						array(
							$product->get_id(),
							$product->get_parent_id(),
							self::spreadsheet_safe_text( (string) $product->get_sku() ),
							self::spreadsheet_safe_text( SCHR_Data::display_name( $product ) ),
							self::spreadsheet_safe_text( (string) $product->get_type() ),
							$product->get_regular_price(),
							$product->get_sale_price(),
							$anchor,
							$date,
							$introduced,
							self::spreadsheet_safe_text( $sale_name ),
							$lowest_30d,
							self::spreadsheet_safe_text( $item_kind ),
						),
						$legal_values
					),
					';'
				);
				return true;
			}
		);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out );
		exit;
	}

	/**
	 * Applies a validated import preview through AJAX.
	 */
	public static function ajax_apply(): void {
		self::authorize_ajax();
		// authorize_ajax() performs capability and nonce verification before these values are read.
        // phpcs:disable WordPress.Security.NonceVerification.Missing
		$token  = sanitize_key( wp_unslash( $_POST['token'] ?? '' ) );
		$mode   = sanitize_key( wp_unslash( $_POST['mode'] ?? 'fill_missing' ) );
		$offset = filter_var( wp_unslash( $_POST['offset'] ?? '' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
        // phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( false === $offset || ! in_array( $mode, array( 'fill_missing', 'overwrite' ), true ) ) {
			wp_send_json_error( array( 'message' => SCHR_I18n::text( static fn() => __( 'Invalid import offset or mode.', 'web-studio-sime-sidrena-cijena-hr' ) ) ), 400 );
		}
		$preview = self::get_preview( $token );
		if ( ! is_array( $preview ) ) {
			wp_send_json_error( array( 'message' => SCHR_I18n::text( static fn() => __( 'Import preview expired. Upload the CSV again.', 'web-studio-sime-sidrena-cijena-hr' ) ) ), 410 );
		}
		if ( ! array_key_exists( 'started', $preview ) ) {
			wp_send_json_error( array( 'message' => SCHR_I18n::text( static fn() => __( 'This legacy preview has no reliable start marker. Continuation was rejected; check the existing backup before starting a new import.', 'web-studio-sime-sidrena-cijena-hr' ) ) ), 409 );
		}
		$backup = self::get_backup( $token );
		if ( ! is_array( $backup ) ) {
			if ( 0 !== $offset || ! empty( $preview['started'] ) || (string) get_user_meta( get_current_user_id(), self::LAST_TOKEN_META, true ) === $token ) {
				wp_send_json_error( array( 'message' => SCHR_I18n::text( static fn() => __( 'The backup for the started import is missing. Continuation was rejected; do not create a new initial backup from modified data.', 'web-studio-sime-sidrena-cijena-hr' ) ) ), 409 );
			}
			if ( ! self::create_backup( $token, $preview['rows'] ) ) {
				wp_send_json_error( array( 'message' => SCHR_I18n::text( static fn() => __( 'The backup was not saved. The import has not started.', 'web-studio-sime-sidrena-cijena-hr' ) ) ), 500 );
			}
			$backup = self::get_backup( $token );
		}
		if ( ! is_array( $backup ) || ! isset( $backup['import_progress'] ) || ! in_array( $backup['status'], array( 'incomplete', 'completed' ), true ) ) {
			wp_send_json_error( array( 'message' => SCHR_I18n::text( static fn() => __( 'This import cannot continue. Use the available rollback.', 'web-studio-sime-sidrena-cijena-hr' ) ) ), 409 );
		}
		$progress = $backup['import_progress'];
		if ( null !== $progress['pending'] || ( null !== $progress['mode'] && $mode !== $progress['mode'] ) ) {
			wp_send_json_error( array( 'message' => SCHR_I18n::text( static fn() => __( 'The batch is unconfirmed or the mode has changed. Stop the import and use rollback.', 'web-studio-sime-sidrena-cijena-hr' ) ) ), 409 );
		}
		if ( is_array( $progress['last'] ) && $offset === $progress['last']['start'] ) {
			wp_send_json_success( $progress['last']['result'] );
		}
		if ( 'completed' === $backup['status'] || $offset !== $progress['next'] ) {
			wp_send_json_error(
				array(
					'message'         => SCHR_I18n::text( static fn() => __( 'The import is completed or the offset is unexpected.', 'web-studio-sime-sidrena-cijena-hr' ) ),
					'expected_offset' => $progress['next'],
				),
				409
			);
		}
		$rows          = $preview['rows'];
		$slice         = array_slice( $rows, $offset, self::BATCH_SIZE );
		$backed_up_ids = array_map( 'intval', array_column( $backup['rows'], 'product_id' ) );
		foreach ( $slice as $row ) {
			$id = (int) ( $row['target_id'] ?? 0 );
			if ( empty( $row['errors'] ) && in_array( $id, $backed_up_ids, true ) ) {
				$backup['started_ids'][] = $id;
			}
		}
		$backup['started_ids']                = array_values( array_unique( $backup['started_ids'] ) );
		$backup['import_progress']['pending'] = $offset;
		$backup['import_progress']['mode']    = $mode;
		if ( ! self::store_backup( $token, $backup ) ) {
			wp_send_json_error( array( 'message' => SCHR_I18n::text( static fn() => __( 'The recovery scope and batch start were not saved. No changes were applied.', 'web-studio-sime-sidrena-cijena-hr' ) ) ), 500 );
		}
		update_user_meta( get_current_user_id(), self::LAST_TOKEN_META, $token );
		if ( (string) get_user_meta( get_current_user_id(), self::LAST_TOKEN_META, true ) !== $token ) {
			wp_send_json_error( array( 'message' => SCHR_I18n::text( static fn() => __( 'The backup link was not saved. No changes were applied.', 'web-studio-sime-sidrena-cijena-hr' ) ) ), 500 );
		}
		if ( empty( $preview['started'] ) ) {
			$preview['started'] = true;
			if ( ! set_transient( self::preview_key( $token ), $preview, self::PREVIEW_TTL ) || self::get_preview( $token ) !== $preview ) {
				wp_send_json_error( array( 'message' => SCHR_I18n::text( static fn() => __( 'The import start marker was not saved. No changes were applied.', 'web-studio-sime-sidrena-cijena-hr' ) ) ), 500 );
			}
		}
		$changed = 0;
		$skipped = 0;
		$errors  = 0;
		foreach ( $slice as $row ) {
			if ( ! empty( $row['errors'] ) || empty( $row['target_id'] ) || ! in_array( (int) $row['target_id'], $backed_up_ids, true ) ) {
				++$errors;
				continue;
			}
			$product = wc_get_product( (int) $row['target_id'] );
			if ( ! $product ) {
				++$errors;
				continue;
			}
			$did_change = self::apply_row( $product, $row, $mode );
			if ( $did_change ) {
				++$changed;
			} else {
				++$skipped; }
		}

		$next = $offset + count( $slice );
		$done = count( $rows ) === $next;
		if ( $changed > 0 ) {
			SCHR_Exporter::after_direct_data_change();
		}
		$result                               = array(
			'offset'        => $next,
			'total'         => count( $rows ),
			'done'          => $done,
			'batch_changed' => $changed,
			'batch_skipped' => $skipped,
			'batch_errors'  => $errors,
		);
		$backup['import_progress']['next']    = $next;
		$backup['import_progress']['pending'] = null;
		$backup['import_progress']['last']    = array(
			'start'  => $offset,
			'result' => $result,
		);
		$backup['status']                     = $done ? 'completed' : 'incomplete';
		if ( ! self::store_backup( $token, $backup ) ) {
			wp_send_json_error( array( 'message' => SCHR_I18n::text( static fn() => __( 'Data was processed, but progress was not confirmed. Do not repeat the operation; check the backup and use rollback.', 'web-studio-sime-sidrena-cijena-hr' ) ) ), 500 );
		}
		wp_send_json_success( $result );
	}

	/**
	 * Rolls back the last import through AJAX.
	 */
	public static function ajax_rollback(): void {
		self::authorize_ajax();
		// authorize_ajax() performs capability and nonce verification before these values are read.
        // phpcs:disable WordPress.Security.NonceVerification.Missing
		$token  = sanitize_key( wp_unslash( $_POST['token'] ?? '' ) );
		$offset = filter_var( wp_unslash( $_POST['offset'] ?? '' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
        // phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( false === $offset ) {
			wp_send_json_error( array( 'message' => SCHR_I18n::text( static fn() => __( 'Invalid rollback offset.', 'web-studio-sime-sidrena-cijena-hr' ) ) ), 400 );
		}
		$backup = self::get_backup( $token );
		if ( ! is_array( $backup ) ) {
			wp_send_json_error( array( 'message' => SCHR_I18n::text( static fn() => __( 'The backup has expired or is unavailable.', 'web-studio-sime-sidrena-cijena-hr' ) ) ), 410 );
		}
		$rows = $backup['rows'];
		if ( isset( $backup['started_ids'] ) ) {
			$rows = array_values( array_filter( $rows, static fn( $row ) => in_array( (int) $row['product_id'], $backup['started_ids'], true ) ) );
		}
		$progress = $backup['rollback_progress'] ?? array(
			'next'    => 0,
			'pending' => null,
			'last'    => null,
		);
		if ( 'rolled_back' === ( $backup['status'] ?? '' ) ) {
			// Retry only this token's cleanup after a terminal-state interruption.
			delete_transient( self::preview_key( $token ) );
			delete_user_meta( get_current_user_id(), self::LAST_TOKEN_META, $token );
			wp_send_json_success(
				array(
					'offset'        => $progress['next'],
					'total'         => count( $rows ),
					'done'          => true,
					'batch_changed' => 0,
				)
			);
		}
		if ( null === $progress['pending'] && is_array( $progress['last'] ) && $offset === $progress['last']['start'] ) {
			wp_send_json_success( $progress['last']['result'] );
		}
		if ( $offset < $progress['next'] ) {
			// An old client may catch up, but must not restore confirmed rows again.
			wp_send_json_success(
				array(
					'offset'        => $progress['next'],
					'total'         => count( $rows ),
					'done'          => false,
					'batch_changed' => 0,
				)
			);
		}
		if ( $offset !== $progress['next'] || ( null !== $progress['pending'] && $offset !== $progress['pending'] ) ) {
			wp_send_json_error(
				array(
					'message'         => SCHR_I18n::text( static fn() => __( 'Unexpected rollback offset.', 'web-studio-sime-sidrena-cijena-hr' ) ),
					'expected_offset' => $progress['next'],
				),
				409
			);
		}
		if ( null === $progress['pending'] ) {
			$progress['pending']         = $offset;
			$backup['rollback_progress'] = $progress;
			$backup['status']            = 'rolling_back';
			if ( ! self::store_backup( $token, $backup ) ) {
				wp_send_json_error( array( 'message' => SCHR_I18n::text( static fn() => __( 'The rollback start was not saved. No changes were applied.', 'web-studio-sime-sidrena-cijena-hr' ) ) ), 500 );
			}
		}
		// A pending rollback retries only this same slice from the immutable backup.
		$slice   = array_slice( $rows, $offset, self::BATCH_SIZE );
		$changed = 0;
		foreach ( $slice as $row ) {
			$product = wc_get_product( (int) ( $row['product_id'] ?? 0 ) );
			if ( ! $product ) {
				continue; }
			foreach ( array(
				SCHR_Data::META_ANCHOR_PRICE      => 'anchor_price',
				SCHR_Data::META_ANCHOR_DATE       => 'anchor_date',
				SCHR_Data::META_INTRODUCED_LATER  => 'introduced_later',
				SCHR_Data::META_SPECIAL_SALE_NAME => 'special_sale_name',
				SCHR_Price_History::META_MANUAL   => 'lowest_30d_price',
				SCHR_Data::META_ITEM_KIND         => 'item_kind',
			) as $meta_key => $row_key ) {
				$value = (string) ( $row[ $row_key ] ?? '' );
				if ( '' === $value ) {
					$product->delete_meta_data( $meta_key );
				} else {
					$product->update_meta_data( $meta_key, $value );
				}
			}
			// Old backups have no legal_meta: never clear newer data on their rollback.
			foreach ( SCHR_Legal::item_fields() as $field ) {
				$key = 'ean_barcode' === $field ? SCHR_Data::META_EAN : '_schr_' . $field;
				if ( isset( $row['legal_meta'] ) && array_key_exists( $key, $row['legal_meta'] ) ) {
					$value = (string) $row['legal_meta'][ $key ];
					if ( '' === $value ) {
						$product->delete_meta_data( $key );
					} else {
						$product->update_meta_data( $key, $value );
					}
				}
			}
			$product->save_meta_data();
			++$changed;
		}
		$next = $offset + count( $slice );
		$done = count( $rows ) === $next;
		if ( $changed > 0 ) {
			SCHR_Exporter::after_direct_data_change();
		}
		$result                      = array(
			'offset'        => $next,
			'total'         => count( $rows ),
			'done'          => $done,
			'batch_changed' => $changed,
		);
		$backup['rollback_progress'] = array(
			'next'    => $next,
			'pending' => null,
			'last'    => array(
				'start'  => $offset,
				'result' => $result,
			),
		);
		$backup['status']            = $done ? 'rolled_back' : 'rolling_back';
		if ( ! self::store_backup( $token, $backup ) ) {
			wp_send_json_error( array( 'message' => SCHR_I18n::text( static fn() => __( 'The rollback batch was not confirmed. The backup was retained; repeat the same rollback batch.', 'web-studio-sime-sidrena-cijena-hr' ) ) ), 500 );
		}
		if ( $done ) {
			// Keep the terminal record and recovery data until expiry for safe retries.
			delete_transient( self::preview_key( $token ) );
			delete_user_meta( get_current_user_id(), self::LAST_TOKEN_META, $token );
		}
		wp_send_json_success( $result );
	}

	/**
	 * Applies one normalized import row to a WooCommerce product.
	 *
	 * @param WC_Product $product Target product.
	 * @param array      $row     Normalized import row.
	 * @param string     $mode    Import mode.
	 *
	 * @return bool
	 */
	private static function apply_row( WC_Product $product, array $row, string $mode ): bool {
		$changed = false;
		$import  = $row['import'];

		foreach ( (array) ( $import['legal_present'] ?? array() ) as $field ) {
			if ( ! in_array( $field, SCHR_Legal::item_fields(), true ) ) {
				continue; }
			$key   = 'ean_barcode' === $field ? SCHR_Data::META_EAN : '_schr_' . $field;
			$value = (string) ( $import['legal_fields'][ $field ] ?? '' );
			if ( 'overwrite' === $mode || '' === (string) $product->get_meta( $key, true ) ) {
				$product->update_meta_data( $key, $value );
				$changed = true; }
		}
		if ( '' !== $import['anchor_price'] && ( 'overwrite' === $mode || '' === SCHR_Data::anchor_price( $product ) ) ) {
			$product->update_meta_data( SCHR_Data::META_ANCHOR_PRICE, $import['anchor_price'] );
			$changed = true;
		}
		if ( '' !== $import['anchor_date'] ) {
			$current_meta_date = (string) $product->get_meta( SCHR_Data::META_ANCHOR_DATE, true );
			if ( 'overwrite' === $mode || '' === $current_meta_date ) {
				$product->update_meta_data( SCHR_Data::META_ANCHOR_DATE, $import['anchor_date'] );
				$changed = true;
			}
		}
		if ( null !== $import['introduced_later'] ) {
			$current = (string) $product->get_meta( SCHR_Data::META_INTRODUCED_LATER, true );
			$wanted  = $import['introduced_later'] ? 'yes' : 'no';
			if ( 'overwrite' === $mode || '' === $current ) {
				if ( $import['introduced_later'] ) {
					$product->update_meta_data( SCHR_Data::META_INTRODUCED_LATER, 'yes' );
				} else {
					$product->delete_meta_data( SCHR_Data::META_INTRODUCED_LATER );
				}
				$changed = true;
			}
		}
		if ( '' !== $import['special_sale_name'] ) {
			$current = (string) $product->get_meta( SCHR_Data::META_SPECIAL_SALE_NAME, true );
			if ( 'overwrite' === $mode || '' === $current ) {
				$product->update_meta_data( SCHR_Data::META_SPECIAL_SALE_NAME, $import['special_sale_name'] );
				$changed = true;
			}
		}
		if ( '' !== $import['lowest_30d_price'] ) {
			$current = (string) $product->get_meta( SCHR_Price_History::META_MANUAL, true );
			if ( 'overwrite' === $mode || '' === $current ) {
				$product->update_meta_data( SCHR_Price_History::META_MANUAL, $import['lowest_30d_price'] );
				$changed = true;
			}
		}
		if ( in_array( $import['item_kind'], array( 'product', 'service' ), true ) ) {
			$current = (string) $product->get_meta( SCHR_Data::META_ITEM_KIND, true );
			if ( 'overwrite' === $mode || '' === $current ) {
				$product->update_meta_data( SCHR_Data::META_ITEM_KIND, $import['item_kind'] );
				$changed = true;
			}
		}
		if ( $changed ) {
			$product->save_meta_data();
		}
		return $changed;
	}

	/**
	 * Parses and validates an uploaded CSV file.
	 *
	 * @param string $path Uploaded temporary file path.
	 * @param string $filename Original sanitized filename.
	 *
	 * @return array|WP_Error
	 */
	private static function parse_csv_file( string $path, string $filename ): array|WP_Error {
		/*
		 * CSV parsing is intentionally streamed from the verified upload temp file so a
		 * maximum-size import does not need to be duplicated in PHP memory.
		 */
        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$fh = fopen( $path, 'rb' );
		if ( ! $fh ) {
			return new WP_Error( 'open_failed', SCHR_I18n::text( static fn() => __( 'The CSV file cannot be opened.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		}
		$first = fgets( $fh );
		if ( false === $first ) {
			fclose( $fh );
			return new WP_Error( 'empty_file', SCHR_I18n::text( static fn() => __( 'The CSV file is empty.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		}
		$first     = preg_replace( '/^\xEF\xBB\xBF/', '', $first );
		$delimiter = self::detect_delimiter( $first );
		rewind( $fh );
		$headers = fgetcsv( $fh, 0, $delimiter );
		if ( ! is_array( $headers ) ) {
			fclose( $fh );
			return new WP_Error( 'header_failed', SCHR_I18n::text( static fn() => __( 'The CSV header cannot be read.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		}
		if ( count( $headers ) > self::MAX_COLUMNS ) {
			fclose( $fh );
			return new WP_Error( 'too_many_columns', SCHR_I18n::text( static fn() => __( 'The CSV contains too many columns.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		}
		if ( isset( $headers[0] ) ) {
			$headers[0] = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $headers[0] );
		}
		$map = self::map_headers( $headers );
		if ( ! isset( $map['product_id'] ) && ! isset( $map['sku'] ) ) {
			fclose( $fh );
			return new WP_Error( 'missing_identifier', SCHR_I18n::text( static fn() => __( 'The CSV must contain a product_id or sku column.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		}
		if ( ! isset( $map['anchor_price'] ) && ! isset( $map['introduced_later'] ) ) {
			fclose( $fh );
			return new WP_Error( 'missing_history', SCHR_I18n::text( static fn() => __( 'The CSV must contain sidrena_cijena or uvedeno_nakon_referentnog_datuma.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		}

		$rows    = array();
		$summary = array(
			'total'    => 0,
			'valid'    => 0,
			'errors'   => 0,
			'warnings' => 0,
		);
		$seen    = array();
		$line    = 1;
		while ( true ) {
			$cols = fgetcsv( $fh, 0, $delimiter );
			if ( false === $cols ) {
				break;
			}
			++$line;
			if ( count( $cols ) > self::MAX_COLUMNS ) {
				fclose( $fh );
				return new WP_Error( 'too_many_columns', SCHR_I18n::text( static fn() => __( 'The CSV has a row with too many columns (row', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) . $line . ').' );
			}
			foreach ( $cols as $cell ) {
				if ( strlen( (string) $cell ) > self::MAX_CELL_LEN ) {
					fclose( $fh );
					return new WP_Error( 'cell_too_long', SCHR_I18n::text( static fn() => __( 'The CSV has an unusually long field (row', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) . $line . ').' );
				}
			}
			if ( 1 === count( $cols ) && '' === trim( (string) $cols[0] ) ) {
				continue; }
			++$summary['total'];
			$assoc = array();
			foreach ( $map as $key => $index ) {
				$assoc[ $key ] = isset( $cols[ $index ] ) ? trim( (string) $cols[ $index ] ) : '';
			}
			$row = self::normalize_import_row( $assoc, $line );
			if ( $row['target_id'] && isset( $seen[ $row['target_id'] ] ) ) {
				$row['errors'][] = SCHR_I18n::text( static fn() => __( 'The same WooCommerce item appears more than once in the CSV.', 'web-studio-sime-sidrena-cijena-hr' ) );
			}
			if ( $row['target_id'] ) {
				$seen[ $row['target_id'] ] = true; }
			if ( $row['errors'] ) {
				++$summary['errors'];
			} else {
				++$summary['valid']; }
			if ( $row['warnings'] ) {
				++$summary['warnings']; }
			$rows[] = $row;
			if ( count( $rows ) > 20000 ) {
				fclose( $fh );
				return new WP_Error( 'too_many_rows', SCHR_I18n::text( static fn() => __( 'The CSV contains more than 20,000 rows. Split the import into smaller files.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
			}
		}
		fclose( $fh );
		if ( ! $rows ) {
			return new WP_Error( 'no_rows', SCHR_I18n::text( static fn() => __( 'The CSV contains no data rows.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		}
        // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return array(
			'delimiter' => $delimiter,
			'rows'      => $rows,
			'summary'   => $summary,
			'filename'  => $filename,
		);
	}

	/**
	 * Normalizes and validates one imported CSV row.
	 *
	 * @param array $raw  Raw mapped CSV row.
	 * @param int   $line CSV line number.
	 *
	 * @return array
	 */
	private static function normalize_import_row( array $raw, int $line ): array {
		$errors     = array();
		$warnings   = array();
		$product_id = absint( $raw['product_id'] ?? 0 );
		$sku        = self::limit_text( sanitize_text_field( self::strip_spreadsheet_guard( (string) ( $raw['sku'] ?? '' ) ) ), 200 );
		$target_id  = 0;
		if ( $product_id ) {
			$p = wc_get_product( $product_id );
			if ( $p ) {
				$target_id = $product_id;
			} elseif ( '' !== $sku ) {
				$target_id = (int) wc_get_product_id_by_sku( $sku );
				if ( $target_id ) {
					$warnings[] = SCHR_I18n::text( static fn() => __( 'product_id was not found; the item was matched by SKU.', 'web-studio-sime-sidrena-cijena-hr' ) ); } else {
					$errors[] = SCHR_I18n::text( static fn() => __( 'The WooCommerce ID does not exist and the SKU was not found.', 'web-studio-sime-sidrena-cijena-hr' ) ); }
			} else {
				$errors[] = SCHR_I18n::text( static fn() => __( 'The WooCommerce ID does not exist.', 'web-studio-sime-sidrena-cijena-hr' ) );
			}
		} elseif ( '' !== $sku ) {
			$target_id = (int) wc_get_product_id_by_sku( $sku );
			if ( ! $target_id ) {
				$errors[] = SCHR_I18n::text( static fn() => __( 'SKU was not found.', 'web-studio-sime-sidrena-cijena-hr' ) ); }
		} else {
			$errors[] = SCHR_I18n::text( static fn() => __( 'product_id and SKU are missing.', 'web-studio-sime-sidrena-cijena-hr' ) );
		}
		$product = $target_id ? wc_get_product( $target_id ) : false;
		if ( $product && 'publish' !== get_post_status( $target_id ) ) {
			$warnings[] = SCHR_I18n::text( static fn() => __( 'The item is not published.', 'web-studio-sime-sidrena-cijena-hr' ) );
		}

		$anchor_price_raw = trim( (string) ( $raw['anchor_price'] ?? '' ) );
		$anchor_price     = '';
		if ( '' !== $anchor_price_raw ) {
			$anchor_price = self::normalize_decimal( $anchor_price_raw );
			if ( '' === $anchor_price ) {
				$errors[] = SCHR_I18n::text( static fn() => __( 'The base price is not a valid number.', 'web-studio-sime-sidrena-cijena-hr' ) ); }
		}
		$lowest_30d_raw   = trim( (string) ( $raw['lowest_30d_price'] ?? '' ) );
		$lowest_30d_price = '';
		if ( '' !== $lowest_30d_raw ) {
			$lowest_30d_price = self::normalize_decimal( $lowest_30d_raw );
			if ( '' === $lowest_30d_price ) {
				$errors[] = SCHR_I18n::text( static fn() => __( 'The lowest price in the previous 30 days is not a valid number.', 'web-studio-sime-sidrena-cijena-hr' ) ); }
		}

		$date_raw    = trim( (string) ( $raw['anchor_date'] ?? '' ) );
		$anchor_date = '';
		if ( '' !== $date_raw ) {
			$anchor_date = self::normalize_date( $date_raw );
			if ( '' === $anchor_date ) {
				$errors[] = SCHR_I18n::text( static fn() => __( 'The reference date was not recognized.', 'web-studio-sime-sidrena-cijena-hr' ) ); }
		} elseif ( $product && '' !== (string) $product->get_meta( SCHR_Data::META_ANCHOR_DATE, true ) ) {
			$anchor_date = (string) $product->get_meta( SCHR_Data::META_ANCHOR_DATE, true );
		} elseif ( '' !== $anchor_price ) {
			$settings    = SCHR_Plugin::get_settings();
			$anchor_date = (string) $settings['default_anchor_date'];
			$warnings[]  = SCHR_I18n::text( static fn() => __( 'The reference date is missing; the default date will be used', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) . $anchor_date . '.';
		}

		$introduced = self::normalize_bool( $raw['introduced_later'] ?? '' );
		if ( '' === $anchor_price && true !== $introduced && ! array_intersect_key( $raw, array_flip( SCHR_Legal::item_fields() ) ) ) {
			$errors[] = SCHR_I18n::text( static fn() => __( 'The base price or the flag that the item was introduced after the reference date is missing.', 'web-studio-sime-sidrena-cijena-hr' ) );
		}
		if ( '' !== $anchor_price && true === $introduced && ! SCHR_Data::is_first_listing_date( $anchor_date, (string) ( $raw['reference_group'] ?? ( $product ? SCHR_Data::reference_group( $product ) : '2026' ) ) ) ) {
			$warnings[] = SCHR_I18n::text( static fn() => __( 'The row contains both a base price and a flag that the item was introduced later; review the data.', 'web-studio-sime-sidrena-cijena-hr' ) );
		}

		$item_kind_raw = strtolower( trim( remove_accents( (string) ( $raw['item_kind'] ?? '' ) ) ) );
		$item_kind     = '';
		if ( in_array( $item_kind_raw, array( 'product', 'proizvod' ), true ) ) {
			$item_kind = 'product';
		} elseif ( in_array( $item_kind_raw, array( 'service', 'usluga' ), true ) ) {
			$item_kind = 'service';
		} elseif ( '' !== $item_kind_raw ) {
			$warnings[] = SCHR_I18n::text( static fn() => __( 'tip_stavke is not product/proizvod or service/usluga and will be ignored.', 'web-studio-sime-sidrena-cijena-hr' ) );
		}

		if ( '' !== $anchor_date ) {
			$effective_kind       = '' !== $item_kind ? $item_kind : ( $product ? SCHR_Data::item_kind( $product ) : (string) ( SCHR_Plugin::get_settings()['default_item_kind'] ?? 'service' ) );
			$effective_introduced = true === $introduced || ( null === $introduced && $product && 'yes' === $product->get_meta( SCHR_Data::META_INTRODUCED_LATER, true ) );
			if ( $effective_introduced ) {
				if ( ! SCHR_Data::is_first_listing_date( $anchor_date, (string) ( $raw['reference_group'] ?? ( $product ? SCHR_Data::reference_group( $product ) : '2026' ) ) ) ) {
					$errors[] = SCHR_I18n::text( static fn() => __( 'Verify the first listing date for the item introduced after the reference date.', 'web-studio-sime-sidrena-cijena-hr' ) );
				}
			} elseif ( 'service' === $effective_kind && '2026-09-10' !== $anchor_date ) {
				$errors[] = SCHR_I18n::text( static fn() => __( 'For a service, the reference date must be 10.09.2026.', 'web-studio-sime-sidrena-cijena-hr' ) );
			} elseif ( 'product' === $effective_kind && ! in_array( $anchor_date, array( '2026-09-10', '2025-05-02' ), true ) ) {
				$errors[] = SCHR_I18n::text( static fn() => __( 'The product reference date must be 10.09.2026. or, only for applicable previously covered categories, 02.05.2025.', 'web-studio-sime-sidrena-cijena-hr' ) );
			}
		}

		if ( $product && '' !== $anchor_price && null === $introduced && 'yes' === (string) $product->get_meta( SCHR_Data::META_INTRODUCED_LATER, true ) ) {
			$warnings[] = SCHR_I18n::text( static fn() => __( 'The item is currently marked as introduced after the reference date. To restore it to a base price, enter NE in the uvedeno_nakon_referentnog_datuma column.', 'web-studio-sime-sidrena-cijena-hr' ) );
		}

		return array(
			'line'      => $line,
			'target_id' => $target_id,
			'name'      => $product ? SCHR_Data::display_name( $product ) : sanitize_text_field( $raw['name'] ?? '' ),
			'sku'       => $product ? (string) $product->get_sku() : $sku,
			'current'   => $product ? array(
				'anchor_price'     => SCHR_Data::anchor_price( $product ),
				'anchor_date'      => (string) $product->get_meta( SCHR_Data::META_ANCHOR_DATE, true ),
				'regular_price'    => (string) $product->get_regular_price(),
				'lowest_30d_price' => (string) $product->get_meta( SCHR_Price_History::META_MANUAL, true ),
			) : array(
				'anchor_price'     => '',
				'anchor_date'      => '',
				'regular_price'    => '',
				'lowest_30d_price' => '',
			),
			'import'    => array(
				'legal_fields'      => SCHR_Legal::item_input( array_intersect_key( $raw, array_flip( SCHR_Legal::item_fields() ) ) ),
				'legal_present'     => array_keys( array_intersect_key( $raw, array_flip( SCHR_Legal::item_fields() ) ) ),
				'anchor_price'      => $anchor_price,
				'anchor_date'       => $anchor_date,
				'introduced_later'  => $introduced,
				'special_sale_name' => self::limit_text( sanitize_text_field( self::strip_spreadsheet_guard( (string) ( $raw['special_sale_name'] ?? '' ) ) ), 160 ),
				'lowest_30d_price'  => $lowest_30d_price,
				'item_kind'         => $item_kind,
			),
			'errors'    => $errors,
			'warnings'  => $warnings,
		);
	}

	/**
	 * Renders the validated import preview.
	 *
	 * @param string $token   Preview token.
	 * @param array  $preview Preview payload.
	 */
	private static function render_preview( string $token, array $preview ): void {
		$s = $preview['summary'];
		echo '<section class="schr-panel schr-import-preview" id="schr-import-preview"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( '2. Preview before importing', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'File:', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) ) . '<strong>' . esc_html( $preview['filename'] ) . '</strong>' . esc_html( SCHR_I18n::text( static fn() => __( '. Nothing has been changed yet.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div>';
		echo '<div class="schr-grid schr-stats schr-import-stats">';
		self::mini_stat( SCHR_I18n::text( static fn() => __( 'Rows', 'web-studio-sime-sidrena-cijena-hr' ) ), (int) $s['total'] );
		self::mini_stat( SCHR_I18n::text( static fn() => __( 'Valid', 'web-studio-sime-sidrena-cijena-hr' ) ), (int) $s['valid'], 'success' );
		self::mini_stat( SCHR_I18n::text( static fn() => __( 'With errors', 'web-studio-sime-sidrena-cijena-hr' ) ), (int) $s['errors'], (int) $s['errors'] ? 'warning' : 'success' );
		self::mini_stat( SCHR_I18n::text( static fn() => __( 'Warnings', 'web-studio-sime-sidrena-cijena-hr' ) ), (int) $s['warnings'], (int) $s['warnings'] ? 'warning' : '' );
		echo '</div>';

		echo '<div class="schr-import-mode"><h3>' . esc_html( SCHR_I18n::text( static fn() => __( 'Application mode', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3>';
		echo '<label><input type="radio" name="schr_import_mode" value="fill_missing" checked> <strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Fill only empty fields', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><span>' . esc_html( SCHR_I18n::text( static fn() => __( 'Safest option. Already saved historical values remain untouched.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span></label>';
		echo '<label><input type="radio" name="schr_import_mode" value="overwrite"> <strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Replace existing values with CSV values', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><span>' . esc_html( SCHR_I18n::text( static fn() => __( 'Use when the CSV contains verified historical data that should correct existing values.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span></label>';
		echo '</div>';

		echo '<div class="schr-table-scroll"><table class="widefat striped schr-import-table schr-mobile-cards"><caption class="screen-reader-text">' . esc_html( SCHR_I18n::text( static fn() => __( 'Preview rows before importing reference prices', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</caption><thead><tr><th scope="col">' . esc_html( SCHR_I18n::text( static fn() => __( 'Row', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</th><th scope="col">' . esc_html( SCHR_I18n::text( static fn() => __( 'Item', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</th><th scope="col">' . esc_html( SCHR_I18n::text( static fn() => __( 'Current base price', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</th><th scope="col">' . esc_html( SCHR_I18n::text( static fn() => __( 'Import', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</th><th scope="col">' . esc_html( SCHR_I18n::text( static fn() => __( 'Status', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</th></tr></thead><tbody>';
		$shown = 0;
		foreach ( $preview['rows'] as $row ) {
			if ( $shown >= 100 ) {
				break; }
			++$shown;
			$status         = $row['errors'] ? '<span class="schr-badge is-error">' . esc_html( SCHR_I18n::text( static fn() => __( 'Error', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span>' : ( $row['warnings'] ? '<span class="schr-badge is-warning">' . esc_html( SCHR_I18n::text( static fn() => __( 'Review', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span>' : '<span class="schr-badge is-success">' . esc_html( SCHR_I18n::text( static fn() => __( 'Ready', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span>' );
			$messages       = array_merge( $row['errors'], $row['warnings'] );
			$row_name       = ! empty( $row['name'] ) ? (string) $row['name'] : SCHR_I18n::text( static fn() => __( 'Unknown item', 'web-studio-sime-sidrena-cijena-hr' ) );
			$row_sku        = ! empty( $row['sku'] ) ? (string) $row['sku'] : '';
			$current_anchor = '' !== (string) $row['current']['anchor_price'] ? (string) $row['current']['anchor_price'] : '—';
			$current_date   = (string) $row['current']['anchor_date'];
			$regular_price  = (string) $row['current']['regular_price'];
			$import_anchor  = '' !== (string) $row['import']['anchor_price'] ? (string) $row['import']['anchor_price'] : ( true === $row['import']['introduced_later'] ? SCHR_I18n::text( static fn() => __( 'Introduced later', 'web-studio-sime-sidrena-cijena-hr' ) ) : '—' );
			$import_date    = (string) $row['import']['anchor_date'];

			echo '<tr><td data-label="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Row', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '">' . esc_html( (string) $row['line'] ) . '</td><td data-label="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Item', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '"><strong>' . esc_html( $row_name ) . '</strong><small>ID ' . esc_html( (string) $row['target_id'] ) . ( '' !== $row_sku ? ' · SKU ' . esc_html( $row_sku ) : '' ) . '</small></td>';
			echo '<td data-label="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Current base price', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '">' . esc_html( $current_anchor ) . '<small>' . esc_html( $current_date ) . ( '' !== $regular_price ? esc_html( ' ' . SCHR_I18n::text( static fn() => __( '· regular price', 'web-studio-sime-sidrena-cijena-hr' ) ) . ' ' ) . esc_html( $regular_price ) : '' ) . '</small></td>';
			echo '<td data-label="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Import', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '">' . esc_html( $import_anchor ) . '<small>' . esc_html( $import_date ) . '</small></td>';
			echo '<td data-label="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Status', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '">' . wp_kses_post( $status );
			if ( $messages ) {
				echo '<details><summary>' . esc_html( SCHR_I18n::text( static fn() => __( 'Details', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</summary><ul>';
				foreach ( $messages as $m ) {
					echo '<li>' . esc_html( $m ) . '</li>';
				} echo '</ul></details>'; }
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		if ( count( $preview['rows'] ) > 100 ) {
			echo '<p class="description">' . esc_html( SCHR_I18n::text( static fn() => __( 'Showing the first 100 of', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) ) . '' . esc_html( (string) count( $preview['rows'] ) ) . '' . esc_html( SCHR_I18n::text( static fn() => ' ' . __( 'rows. All rows will be processed.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p>';
		}

		echo '<div class="schr-import-safety"><div><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Download a backup before applying.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'The export contains current base prices and metadata. The plugin also keeps a temporary copy before import for rollback.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div><a class="button" href="' . esc_url( self::export_url( false ) ) . '">' . esc_html( SCHR_I18n::text( static fn() => __( 'Download backup', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a></div>';
		if ( (int) $s['errors'] > 0 ) {
			echo '<div class="schr-doc-callout is-warning"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Import contains errors', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Rows with errors will not be applied. Correcting the CSV and uploading it again is recommended before continuing.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		}
		echo '<div id="schr-import-message" class="schr-bulk-message" role="status" aria-live="polite" aria-atomic="true"></div>';
		echo '<div class="schr-progress" id="schr-import-progress" hidden role="progressbar" aria-label="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Import progress', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><div class="schr-progress-track" aria-hidden="true"><span></span></div><div class="schr-progress-text">' . esc_html( SCHR_I18n::text( static fn() => __( 'Preparing…', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</div></div>';
		echo '<p><button type="button" class="button button-primary button-hero" id="schr-import-apply" data-token="' . esc_attr( $token ) . '"' . ( 0 === (int) $s['valid'] ? ' disabled' : '' ) . '>' . esc_html( SCHR_I18n::text( static fn() => __( 'Apply valid rows', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</button></p>';
		echo '</section>';
	}

	/**
	 * Renders the rollback panel for the last import backup.
	 */
	private static function render_last_backup(): void {
		$token = sanitize_key( (string) get_user_meta( get_current_user_id(), self::LAST_TOKEN_META, true ) );
		if ( ! $token ) {
			return; }
		$backup = self::get_backup( $token );
		if ( ! is_array( $backup ) ) {
			return; }
		echo '<section class="schr-panel schr-import-rollback"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Rollback last import', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'The temporary backup is available for 7 days. Rollback restores only data managed by this plugin; WooCommerce regular/sale prices were not changed.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div>';
		$status = (string) ( $backup['status'] ?? '' );
		if ( 'rolled_back' === $status ) {
			echo '<p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Rollback completed.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></section>';
			return;
		}
		$label = 'completed' === $status ? SCHR_I18n::text( static fn() => __( 'The import is confirmed as completed.', 'web-studio-sime-sidrena-cijena-hr' ) ) : ( 'rolling_back' === $status ? SCHR_I18n::text( static fn() => __( 'Rollback is incomplete.', 'web-studio-sime-sidrena-cijena-hr' ) ) : SCHR_I18n::text( static fn() => __( 'The import is not confirmed as completed.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		if ( isset( $backup['import_progress'] ) ) {
			$label .= SCHR_I18n::text( static fn() => ' ' . __( 'Confirmed import rows:', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) . (int) $backup['import_progress']['next'] . '.';
			if ( null !== $backup['import_progress']['pending'] ) {
				$label .= SCHR_I18n::text( static fn() => ' ' . __( 'The batch started but is unconfirmed; further application was rejected. Stop the active request before rollback.', 'web-studio-sime-sidrena-cijena-hr' ) );
			}
		} else {
			$label .= SCHR_I18n::text( static fn() => ' ' . __( 'The legacy backup has no confirmed progress and is available for rollback only.', 'web-studio-sime-sidrena-cijena-hr' ) );
		}
		echo '<p>' . esc_html( $label ) . '</p>';
		echo '<p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Rollback overwrites the saved fields of affected items with their pre-import state, including any later manual changes. Stop imports in other tabs before rollback.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p>';
		echo '<div id="schr-rollback-message" class="schr-bulk-message" role="status" aria-live="polite" aria-atomic="true"></div><div class="schr-progress" id="schr-rollback-progress" hidden role="progressbar" aria-label="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Rollback progress', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><div class="schr-progress-track" aria-hidden="true"><span></span></div><div class="schr-progress-text">' . esc_html( SCHR_I18n::text( static fn() => __( 'Preparing…', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</div></div>';
		echo '<p><button type="button" class="button schr-danger-action" id="schr-import-rollback" data-token="' . esc_attr( $token ) . '" data-confirm="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Restore the data state before the last import?', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '">' . esc_html( SCHR_I18n::text( static fn() => __( 'Restore state before last import', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</button></p></section>';
	}

	/**
	 * Creates a temporary backup for rows targeted by an import.
	 *
	 * @param string $token Import token.
	 * @param array  $rows  Normalized preview rows.
	 *
	 * @return bool Whether the backup was stored and read back.
	 */
	private static function create_backup( string $token, array $rows ): bool {
		$backup_rows = array();
		$seen        = array();
		foreach ( $rows as $row ) {
			$id = (int) ( $row['target_id'] ?? 0 );
			if ( ! $id || isset( $seen[ $id ] ) || ! empty( $row['errors'] ) ) {
				continue; }
			$seen[ $id ] = true;
			$p           = wc_get_product( $id );
			if ( ! $p ) {
				continue; }
			$legal = array();
			foreach ( SCHR_Legal::item_fields() as $field ) {
				$key           = 'ean_barcode' === $field ? SCHR_Data::META_EAN : '_schr_' . $field;
				$legal[ $key ] = (string) $p->get_meta( $key, true );
			}
			$backup_rows[] = array(
				'legal_meta'        => $legal,
				'product_id'        => $id,
				'anchor_price'      => (string) $p->get_meta( SCHR_Data::META_ANCHOR_PRICE, true ),
				'anchor_date'       => (string) $p->get_meta( SCHR_Data::META_ANCHOR_DATE, true ),
				'introduced_later'  => (string) $p->get_meta( SCHR_Data::META_INTRODUCED_LATER, true ),
				'special_sale_name' => (string) $p->get_meta( SCHR_Data::META_SPECIAL_SALE_NAME, true ),
				'lowest_30d_price'  => (string) $p->get_meta( SCHR_Price_History::META_MANUAL, true ),
				'item_kind'         => (string) $p->get_meta( SCHR_Data::META_ITEM_KIND, true ),
			);
		}
		// started_ids is recovery scope; next confirms rows, pending marks an unconfirmed batch.
		// last retains one acknowledged response; mode is fixed before the first write.
		// rollback_progress is initialized separately when a rollback starts.
		return self::store_backup(
			$token,
			array(
				'user_id'         => get_current_user_id(),
				'created'         => time(),
				'rows'            => $backup_rows,
				'status'          => 'incomplete',
				'started_ids'     => array(),
				'import_progress' => array(
					'next'    => 0,
					'pending' => null,
					'last'    => null,
					'mode'    => null,
				),
			)
		);
	}

	/**
	 * Saves recovery state before accepting a state transition.
	 *
	 * @param string $token  Import token.
	 * @param array  $backup Recovery state owned by the current user.
	 *
	 * @return bool Whether storage and read-back succeeded.
	 */
	private static function store_backup( string $token, array $backup ): bool {
		return set_transient( self::backup_key( $token ), $backup, self::BACKUP_TTL ) && self::get_backup( $token ) === $backup;
	}

	/**
	 * Gets a preview that belongs to the current user.
	 *
	 * @param string $token Preview token.
	 *
	 * @return ?array
	 */
	private static function get_preview( string $token ): ?array {
		if ( ! $token ) {
			return null; }
		$data = get_transient( self::preview_key( $token ) );
		if ( ! is_array( $data ) || (int) ( $data['user_id'] ?? 0 ) !== get_current_user_id() ) {
			return null; }
		return $data;
	}

	/**
	 * Gets a backup that belongs to the current user.
	 *
	 * @param string $token Backup token.
	 *
	 * @return ?array
	 */
	private static function get_backup( string $token ): ?array {
		if ( ! $token ) {
			return null; }
		$data = get_transient( self::backup_key( $token ) );
		if ( ! is_array( $data ) || (int) ( $data['user_id'] ?? 0 ) !== get_current_user_id() ) {
			return null; }
		return $data;
	}

	/**
	 * Builds the transient key for an import preview.
	 *
	 * @param string $token Preview token.
	 *
	 * @return string
	 */
	private static function preview_key( string $token ): string {
		return self::PREVIEW_PREFIX . get_current_user_id() . '_' . $token; }
	/**
	 * Builds the transient key for an import backup.
	 *
	 * @param string $token Backup token.
	 *
	 * @return string
	 */
	private static function backup_key( string $token ): string {
		return self::BACKUP_PREFIX . get_current_user_id() . '_' . $token; }

	/**
	 * Builds a nonce-protected export URL.
	 *
	 * @param bool $template Whether to request the blank template.
	 *
	 * @return string
	 */
	private static function export_url( bool $template ): string {
		$action = $template ? 'schr_export_template' : 'schr_export_history';
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . $action ), $action );
	}

	/**
	 * Authorizes a protected download action.
	 *
	 * @param string $action Admin-post action name.
	 */
	private static function authorize_download( string $action ): void {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers the manage_woocommerce capability.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html( SCHR_I18n::text( static fn() => __( 'You do not have permission for this action.', 'web-studio-sime-sidrena-cijena-hr' ) ) ), '', array( 'response' => 403 ) ); }
		check_admin_referer( $action );
	}

	/**
	 * Authorizes protected import AJAX requests.
	 */
	private static function authorize_ajax(): void {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers the manage_woocommerce capability.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => SCHR_I18n::text( static fn() => __( 'You do not have permission for this action.', 'web-studio-sime-sidrena-cijena-hr' ) ) ), 403 ); }
		check_ajax_referer( 'schr_import_nonce', 'nonce' );
	}

	/**
	 * Returns the import/export CSV column headers.
	 *
	 * @return array
	 */
	private static function headers(): array {
		return array_merge(
			array(
				'product_id',
				'parent_id',
				'sku',
				'naziv',
				'woocommerce_tip',
				'trenutna_regularna_cijena',
				'trenutna_akcijska_cijena',
				'sidrena_cijena',
				'referentni_datum',
				'uvedeno_nakon_referentnog_datuma',
				'naziv_posebnog_oblika_prodaje',
				'najniza_cijena_30_dana',
				'tip_stavke',
			),
			SCHR_Legal::item_fields()
		);
	}

	/**
	 * Maps supported CSV header aliases to normalized field names.
	 *
	 * @param array $headers CSV header row.
	 *
	 * @return array
	 */
	private static function map_headers( array $headers ): array {
		$aliases = array(
			'product_id'        => array( 'product_id', 'id', 'proizvod_id' ),
			'sku'               => array( 'sku', 'sifra', 'šifra' ),
			'name'              => array( 'naziv', 'name' ),
			'anchor_price'      => array( 'bazna_cijena', 'sidrena_cijena', 'referentna_cijena', 'anchor_price' ),
			'anchor_date'       => array( 'referentni_datum', 'datum_sidrene_cijene', 'anchor_date' ),
			'introduced_later'  => array( 'uvedeno_nakon_referentnog_datuma', 'introduced_later' ),
			'special_sale_name' => array( 'naziv_posebnog_oblika_prodaje', 'special_sale_name' ),
			'lowest_30d_price'  => array( 'najniza_cijena_30_dana', 'najniža_cijena_30_dana', 'lowest_30d_price' ),
			'item_kind'         => array( 'tip_stavke', 'item_kind' ),
		);
		foreach ( SCHR_Legal::item_fields() as $field ) {
			$aliases[ $field ] = array( $field ); }
		$normalized = array();
		foreach ( $headers as $i => $header ) {
			$key              = strtolower( trim( remove_accents( (string) $header ) ) );
			$key              = preg_replace( '/[^a-z0-9_]+/', '_', $key );
			$normalized[ $i ] = trim( $key, '_' );
		}
		$map = array();
		foreach ( $aliases as $key => $names ) {
			foreach ( $names as $name ) {
				$needle = strtolower( trim( remove_accents( $name ) ) );
				$needle = preg_replace( '/[^a-z0-9_]+/', '_', $needle );
				$index  = array_search( $needle, $normalized, true );
				if ( false !== $index ) {
					$map[ $key ] = $index;
					break; }
			}
		}
		return $map;
	}

	/**
	 * Detects the most likely CSV delimiter.
	 *
	 * @param string $line First CSV line.
	 *
	 * @return string
	 */
	private static function detect_delimiter( string $line ): string {
		$scores = array(
			','  => substr_count( $line, ',' ),
			';'  => substr_count( $line, ';' ),
			"\t" => substr_count( $line, "\t" ),
		);
		arsort( $scores );
		$delimiter = (string) array_key_first( $scores );
		return (int) reset( $scores ) > 0 ? $delimiter : ';';
	}

	/**
	 * Normalizes a localized decimal value for WooCommerce.
	 *
	 * @param string $value Raw decimal value.
	 *
	 * @return string
	 */
	private static function normalize_decimal( string $value ): string {
		$value = str_replace( array( "\xc2\xa0", ' ' ), '', trim( $value ) );
		$value = preg_replace( '/[^0-9,.-]/u', '', $value );
		if ( ! is_string( $value ) || '' === $value ) {
			return ''; }
		$comma = strrpos( $value, ',' );
		$dot   = strrpos( $value, '.' );
		if ( false !== $comma && false !== $dot ) {
			if ( $comma > $dot ) {
				$value = str_replace( '.', '', $value );
				$value = str_replace( ',', '.', $value );
			} else {
				$value = str_replace( ',', '', $value );
			}
		} elseif ( false !== $comma ) {
			$value = str_replace( ',', '.', $value );
		}
		if ( ! is_numeric( $value ) || (float) $value < 0 ) {
			return ''; }
		return wc_format_decimal( $value, wc_get_price_decimals() );
	}

	/**
	 * Normalizes a supported date format to Y-m-d.
	 *
	 * @param string $value Raw date value.
	 *
	 * @return string
	 */
	private static function normalize_date( string $value ): string {
		$value = trim( $value );
		foreach ( array( 'Y-m-d', 'd.m.Y.', 'd.m.Y', 'd/m/Y' ) as $format ) {
			$date = DateTime::createFromFormat( $format, $value );
			if ( $date instanceof DateTime && $date->format( $format ) === $value ) {
				return $date->format( 'Y-m-d' ); }
		}
		return '';
	}

	/**
	 * Normalizes localized boolean input.
	 *
	 * @param string $value Raw boolean value.
	 *
	 * @return ?bool
	 */
	private static function normalize_bool( string $value ): ?bool {
		$v = strtolower( trim( remove_accents( $value ) ) );
		if ( '' === $v ) {
			return null; }
		if ( in_array( $v, array( 'da', 'yes', '1', 'true', 'y' ), true ) ) {
			return true; }
		if ( in_array( $v, array( 'ne', 'no', '0', 'false', 'n' ), true ) ) {
			return false; }
		return null;
	}

	/**
	 * Guards exported text against spreadsheet formula execution.
	 *
	 * @param string $value Text to guard.
	 *
	 * @return string
	 */
	private static function spreadsheet_safe_text( string $value ): string {
		if ( preg_match( '/^[\x00-\x20]*[=+\-@]/u', $value ) ) {
			return "'" . $value;
		}
		return $value;
	}

	/**
	 * Removes a previously added spreadsheet formula guard.
	 *
	 * @param string $value Guarded text.
	 *
	 * @return string
	 */
	private static function strip_spreadsheet_guard( string $value ): string {
		if ( isset( $value[0], $value[1] ) && "'" === $value[0] && in_array( $value[1], array( '=', '+', '-', '@' ), true ) ) {
			return substr( $value, 1 );
		}
		return $value;
	}

	/**
	 * Limits text to the requested maximum length.
	 *
	 * @param string $value   Text to limit.
	 * @param int    $max_len Maximum length.
	 *
	 * @return string
	 */
	private static function limit_text( string $value, int $max_len ): string {
		$value = trim( $value );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max_len ) : substr( $value, 0, $max_len );
	}

	/**
	 * Renders a compact import statistic.
	 *
	 * @param string $label Statistic label.
	 * @param int    $value Statistic value.
	 * @param string $tone  Optional visual tone.
	 */
	private static function mini_stat( string $label, int $value, string $tone = '' ): void {
		echo '<div class="schr-stat ' . ( $tone ? 'is-' . esc_attr( $tone ) : '' ) . '"><span>' . esc_html( $label ) . '</span><strong>' . esc_html( (string) $value ) . '</strong></div>';
	}
}
