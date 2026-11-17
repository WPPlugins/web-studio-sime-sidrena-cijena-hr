<?php
/**
 * Translation and language helpers for Sidrena cijena HR.
 *
 * @package SidrenaCijenaHR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * Provides Croatian and English translation helpers for the plugin.
 */
final class SCHR_I18n {
	/**
	 * Returns the configured plugin interface language.
	 *
	 * @return string Language code.
	 */
	public static function language(): string {
		$stored   = get_option( 'schr_settings', array() );
		$stored   = is_array( $stored ) ? $stored : array();
		$language = isset( $stored['ui_language'] ) ? sanitize_key( (string) $stored['ui_language'] ) : 'hr';
		return 'en' === $language ? 'en' : 'hr';
	}

	/**
	 * Runs native gettext in the selected plugin locale, without changing the site.
	 *
	 * Literal English msgids and the domain live at each real UI call site.
	 * WordPress.org Croatian packs take precedence over the bundled fallback.
	 * The controller API exists in the declared minimum WordPress 6.5.
	 *
	 * @param callable $translate Native gettext callback returning a string.
	 * @param string   $language Optional explicit language for the Croatian public catalogue.
	 * @return string Translated text.
	 */
	public static function text( callable $translate, string $language = '' ): string {
		static $croatian_loaded = false;

		$controller = WP_Translation_Controller::get_instance();
		$previous   = $controller->get_locale();
		$language   = '' !== $language ? $language : self::language();
		try {
			if ( ! $croatian_loaded ) {
				$pack = WP_LANG_DIR . '/plugins/web-studio-sime-sidrena-cijena-hr-hr.mo';
				if ( is_readable( $pack ) ) {
					load_textdomain( 'web-studio-sime-sidrena-cijena-hr', $pack, 'hr' );
				}
				load_textdomain( 'web-studio-sime-sidrena-cijena-hr', SCHR_DIR . 'languages/web-studio-sime-sidrena-cijena-hr-hr.mo', 'hr' );
				$croatian_loaded = true;
			}
			$controller->set_locale( 'en' === $language ? 'en_US' : 'hr' );
			return (string) $translate();
		} finally {
			$controller->set_locale( $previous );
		}
	}

	/**
	 * Resolves fixed public label tokens, never translating stored business values.
	 *
	 * @param string $html Escaped markup with built-in label tokens.
	 * @return string Markup with the existing Croatian public labels.
	 */
	public static function resolve_public_tokens( string $html ): string {
		return strtr(
			$html,
			array(
				'__SCHR_PUBLIC_LABEL_ADDITIONAL__' => 'Dodatna cijena',
				'__SCHR_PUBLIC_LABEL_ANCHOR__'     => 'Bazna cijena',
				'__SCHR_PUBLIC_LABEL_MPC__'        => 'MPC na dan',
				'__SCHR_PUBLIC_LABEL_EXAMPLE__'    => 'npr. Referentna cijena',
			)
		);
	}

	/**
	 * Returns the render token for a built-in public price label.
	 *
	 * @param string $mode Label mode.
	 * @param string $fallback Fallback label.
	 * @return string Public label token or fallback.
	 */
	public static function public_label_token( string $mode, string $fallback = '' ): string {
		if ( 'additional' === $mode ) {
			return '__SCHR_PUBLIC_LABEL_ADDITIONAL__'; }
		if ( 'anchor' === $mode ) {
			return '__SCHR_PUBLIC_LABEL_ANCHOR__'; }
		if ( 'mpc' === $mode ) {
			return '__SCHR_PUBLIC_LABEL_MPC__'; }
		return $fallback;
	}

	/**
	 * Normalizes known legacy English public labels to Croatian defaults.
	 *
	 * @param string $label Public label value.
	 * @return string Normalized public label.
	 */
	public static function normalize_public_label( string $label ): string {
		$label = trim( $label );
		$known = array(
			'Additional price'     => 'Bazna cijena',
			'Anchor price'         => 'Bazna cijena',
			'Sidrena cijena'       => 'Bazna cijena',
			'Base price'           => 'Bazna cijena',
			'Retail price on date' => 'MPC na dan',
			'MPC on date'          => 'MPC na dan',
			'Dodatna cijena'       => 'Bazna cijena',
			'Bazna cijena'         => 'Bazna cijena',
			'MPC na dan'           => 'MPC na dan',
		);
		return $known[ $label ] ?? $label;
	}

	/**
	 * Normalizes known legacy English public catalog titles.
	 *
	 * @param string $title Public catalog title.
	 * @return string Normalized catalog title.
	 */
	public static function normalize_public_catalog_title( string $title ): string {
		$title = trim( $title );
		$known = array(
			'Digital price list'        => 'Digitalni cjenik',
			'Public Digital price list' => 'Digitalni cjenik',
			'Public digital price list' => 'Digitalni cjenik',
			'Digital price list page'   => 'Digitalni cjenik',
			'Digitalni cjenik'          => 'Digitalni cjenik',
		);
		return $known[ $title ] ?? $title;
	}

	/**
	 * Normalizes the legacy English special-sale default.
	 *
	 * @param string $name Special-sale name.
	 * @return string Normalized special-sale name.
	 */
	public static function normalize_special_sale_name( string $name ): string {
		$name = trim( $name );
		return 'Promotional sale' === $name ? 'Akcijska prodaja' : $name;
	}

	/**
	 * Returns a render token for a normalized built-in public label.
	 *
	 * @param string $label Public label value.
	 * @return string Render token or original label.
	 */
	public static function public_label_token_for_value( string $label ): string {
		$label = self::normalize_public_label( $label );
		if ( 'Dodatna cijena' === $label ) {
			return self::public_label_token( 'additional' ); }
		if ( 'Bazna cijena' === $label ) {
			return self::public_label_token( 'anchor' ); }
		if ( 'MPC na dan' === $label ) {
			return self::public_label_token( 'mpc' ); }
		return $label;
	}

	/**
	 * Returns translated strings used by the plugin JavaScript.
	 *
	 * @return array JavaScript translation strings.
	 */
	public static function js_strings(): array {
		return array(
			/* translators: Numbered placeholders contain the processed counts or the localized item count. */
			's30'       => self::text( static fn() => __( 'Import completed. Changed: %1$d, skipped: %2$d, rows with errors: %3$d.', 'web-studio-sime-sidrena-cijena-hr' ) ),
			/* translators: Numbered placeholders contain the processed counts or the localized item count. */
			's31'       => self::text( static fn() => __( 'The pre-import state was restored for %1$s.', 'web-studio-sime-sidrena-cijena-hr' ) ),
			/* translators: Numbered placeholders contain the processed counts or the localized item count. */
			's32'       => self::text( static fn() => __( 'The public price list will include %1$s. This does not affect reference-price validation; it is performed for all published WooCommerce items.', 'web-studio-sime-sidrena-cijena-hr' ) ),
			'language'  => self::language(),
			'itemForms' => array( self::item_template( 1 ), self::item_template( 2 ), self::item_template( 5 ) ),
			's0'        => self::text( static fn() => __( 'Copied', 'web-studio-sime-sidrena-cijena-hr' ) ),
			's1'        => self::text( static fn() => __( 'Copied to clipboard', 'web-studio-sime-sidrena-cijena-hr' ) ),
			's2'        => self::text( static fn() => __( 'The link was copied to the clipboard.', 'web-studio-sime-sidrena-cijena-hr' ) ),
			's3'        => self::text( static fn() => __( 'Processing is in progress. Do not close this tab until it finishes.', 'web-studio-sime-sidrena-cijena-hr' ) ),
			's4'        => self::text( static fn() => ' ' . __( 'processed', 'web-studio-sime-sidrena-cijena-hr' ) ),
			's5'        => self::text( static fn() => __( 'Processing stopped because the remaining items could not be changed automatically. Check them manually.', 'web-studio-sime-sidrena-cijena-hr' ) ),
			's6'        => self::text( static fn() => __( 'Finished', 'web-studio-sime-sidrena-cijena-hr' ) ),
			's7'        => self::text( static fn() => __( 'Bulk action completed. Refreshing the view…', 'web-studio-sime-sidrena-cijena-hr' ) ),
			's8'        => self::text( static fn() => __( 'Calculating the number of items in the public price list…', 'web-studio-sime-sidrena-cijena-hr' ) ),
			's9'        => self::text( static fn() => __( 'The item count could not be calculated. Export scope does not affect reference-price validation.', 'web-studio-sime-sidrena-cijena-hr' ) ),
			's10'       => self::text( static fn() => __( 'Checking bulk actions…', 'web-studio-sime-sidrena-cijena-hr' ) ),
			's11'       => self::text( static fn() => __( 'The action failed.', 'web-studio-sime-sidrena-cijena-hr' ) ),
			's12'       => self::text( static fn() => __( 'CSV values can replace already saved anchor/reference data. Current WooCommerce prices will not change. Continue?', 'web-studio-sime-sidrena-cijena-hr' ) ),
			's13'       => self::text( static fn() => __( 'Only empty fields will be filled from the CSV. Current WooCommerce prices will not change. Continue?', 'web-studio-sime-sidrena-cijena-hr' ) ),
			's14'       => self::text( static fn() => __( 'Import is in progress. Do not close this tab.', 'web-studio-sime-sidrena-cijena-hr' ) ),
			's18'       => self::text( static fn() => __( 'Restore is in progress. Do not close this tab.', 'web-studio-sime-sidrena-cijena-hr' ) ),
			's19'       => self::text( static fn() => ' ' . __( 'restored', 'web-studio-sime-sidrena-cijena-hr' ) ),
			's21'       => self::text( static fn() => __( 'No candidates.', 'web-studio-sime-sidrena-cijena-hr' ) ),
			's22'       => self::text( static fn() => __( 'No items for this action.', 'web-studio-sime-sidrena-cijena-hr' ) ),
			's27'       => self::text( static fn() => __( 'Starting processing…', 'web-studio-sime-sidrena-cijena-hr' ) ),
			's28'       => self::text( static fn() => __( 'The import API is unavailable.', 'web-studio-sime-sidrena-cijena-hr' ) ),
			's29'       => self::text( static fn() => __( 'Restore the state before the last import?', 'web-studio-sime-sidrena-cijena-hr' ) ),
		);
	}

	/**
	 * Formats an item count with native plural rules.
	 *
	 * @param int    $count Item count.
	 * @param string $language Optional explicit public language.
	 * @return string Localized count.
	 */
	public static function items( int $count, string $language = '' ): string {
		/* translators: %1$d: number of catalogue items. */
		$template = self::text( static fn() => _n( '%1$d item', '%1$d items', $count, 'web-studio-sime-sidrena-cijena-hr' ), $language );
		return sprintf( $template, $count );
	}

	/**
	 * Supplies native plural templates for the two explicitly supported JS locales.
	 *
	 * @param int $count Representative plural count.
	 * @return string Native gettext plural template.
	 */
	private static function item_template( int $count ): string {
		/* translators: %1$d: number of catalogue items. */
		return self::text( static fn() => _n( '%1$d item', '%1$d items', $count, 'web-studio-sime-sidrena-cijena-hr' ) );
	}

	/**
	 * Compatibility adapter for the released PRO add-on's help action link.
	 *
	 * @deprecated Use text() with literal native gettext at new call sites.
	 * @param string $legacy Existing add-on help label; other external text is returned unchanged.
	 * @return string Native help label or untouched external text.
	 */
	public static function tr( string $legacy ): string {
		if ( 'Pomoć / upute' === $legacy ) {
			return self::text( static fn() => __( 'Help / instructions', 'web-studio-sime-sidrena-cijena-hr' ) );
		}
		return $legacy;
	}
}
