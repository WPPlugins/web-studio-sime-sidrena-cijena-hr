<?php
/**
 * NN 132/2026 rules; historical prices are never inferred from today's price.
 *
 * @package Sidrena_Cijena_HR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; }
/** Pure legal rules, safe serialization and merchant configuration. */
final class SCHR_Legal {
	/** Independent scope decisions: a base-price exception need not exclude a feed row.
	 *
	 * @param string $reason Reason.
	 */
	public static function exception( string $reason ): bool {
		return in_array( $reason, array( 'regulated', 'consumer_group', 'payment_method', 'personalised', 'dynamic_incomparable', 'vending', 'intermediary' ), true );
	}
	/** Required historical evidence; never substitute the current selling price.
	 *
	 * @param string $group Group.
	 * @param string $kind Kind.
	 * @param bool   $introduced Introduced.
	 * @param string $date Date.
	 * @param bool   $sale Sale.
	 */
	public static function base_rule( string $group, string $kind, bool $introduced, string $date, bool $sale ): array {
		$reference = 'product' === $kind && '2025' === $group ? '2025-05-02' : '2026-09-10';
		$valid     = self::date_valid( $date );
		$effective = $introduced ? $date : $reference;
		return array(
			'reference_date' => $reference,
			'effective_date' => $effective,
			'valid'          => ! $introduced || ( $valid && $date > $reference && $date <= wp_date( 'Y-m-d' ) ),
			'source'         => $sale ? ( '2025-05-02' === $reference ? 'minimum_30_days_before_sale' : 'previous_retail_price' ) : ( $introduced ? 'first_offered_retail_price' : 'reference_day_retail_price' ),
		);
	}
	/** Strict ISO calendar dates, including leap years.
	 *
	 * @param string $date Date.
	 */
	public static function date_valid( string $date ): bool {
		return 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}
	/** Ordered fields; sale information is an explicit adjacent field within its group.
	 *
	 * @param string $kind Kind.
	 */
	public static function columns( string $kind ): array {
		return 'service' === $kind
			? array( 'naziv', 'maloprodajna_cijena', 'posebni_oblik_prodaje', 'bazna_cijena' )
			: array( 'naziv', 'sifra', 'marka', 'neto_kolicina', 'jedinica_mjere', 'maloprodajna_cijena', 'posebni_oblik_prodaje', 'cijena_za_jedinicu_mjere', 'barkod', 'ean_barkod', 'bazna_cijena' );
	}
	/** Canonical statutory row; no availability or internal/customer data added.
	 *
	 * @param array  $r R.
	 * @param string $kind Kind.
	 */
	public static function row( array $r, string $kind ): array {
		$out = array();
		foreach ( self::columns( $kind ) as $key ) {
			$out[ $key ] = (string) ( $r[ $key ] ?? '' );
		}
		return $out;
	}
	/** Keep the original byte value recoverable while guarding spreadsheet formulas.
	 *
	 * @param string $value Value.
	 */
	public static function csv_cell( string $value ): string {
		$guard = "\u{200B}";
		return str_starts_with( $value, $guard ) || preg_match( '/^[\x00-\x20]*[=+\-@＝＋－＠]/u', $value ) ? $guard . $value : $value;
	}
	/** A record remains available at least 15 days after replacement, not creation.
	 *
	 * @param int $replaced_at Replaced at.
	 * @param int $now Now.
	 * @param int $days Days.
	 */
	public static function can_expire( int $replaced_at, int $now, int $days ): bool {
		return $replaced_at > 0 && $now >= $replaced_at + max( 15, $days ) * DAY_IN_SECONDS;
	}
	/** Merchant-supplied legal form and identifier are mandatory; do not infer MBO from OIB.
	 *
	 * @param array             $identity Identity.
	 * @param string            $kind Kind.
	 * @param int               $sequence Sequence.
	 * @param DateTimeImmutable $published Published.
	 */
	public static function filename( array $identity, string $kind, int $sequence, DateTimeImmutable $published ): string|WP_Error {
		$type = (string) ( $identity['legal_form'] ?? '' );
		$id   = (string) ( $identity[ 'legal' === $type ? 'oib' : 'registration_number' ] ?? '' );
		if ( ! in_array( $type, array( 'legal', 'natural' ), true ) || ! preg_match( '/^[0-9]+$/D', $id ) || ( 'legal' === $type && 11 !== strlen( $id ) ) || ( 'natural' === $type && (string) ( $identity['oib'] ?? '' ) === $id ) || 32 < strlen( $id ) || $sequence < 1 ) {
			return new WP_Error( 'identity_incomplete', 'Confirm the legal form and business identifier before publication.' );
		}
		if ( ! empty( $identity['all_locations'] ) ) {
			$location = 'ZA_SVA_PRODAJNA_MJESTA';
		} else {
			$parts = array();
			foreach ( array( 'location_type', 'address', 'location_code' ) as $key ) {
				$value = sanitize_title( trim( (string) ( $identity[ $key ] ?? '' ) ) );
				if ( '' === $value ) {
					return new WP_Error( 'location_incomplete', 'Complete the sales location identity.' ); }
				$parts[] = $value;
			}
			$location = implode( '_', $parts );
		}
		return $id . '_' . $location . '_' . ( 'service' === $kind ? 'usluge' : 'roba' ) . '_' . $sequence . '_' . $published->format( 'Ymd_Hi' );
	}

	/** Preserve unknown legacy settings and require an explicit legal-form decision.
	 *
	 * @param array $s S.
	 */
	public static function identity( array $s ): array {
		return array(
			'legal_form'          => $s['legal_form'] ?? '',
			'oib'                 => $s['business_oib'] ?? '',
			'registration_number' => $s['registration_number'] ?? '',
			'all_locations'       => 'yes' === ( $s['all_locations'] ?? 'no' ),
			'location_type'       => $s['object_form'] ?? '',
			'address'             => SCHR_Plugin::effective_object_address( $s ),
			'location_code'       => $s['object_code'] ?? '',
		);
	}
	/** Called only inside the existing capability and nonce-checked settings handler.
	 *
	 * @param array $input Input.
	 * @param array $current Current.
	 */
	public static function identity_input( array $input, array $current ): array {
		$out = array();
		foreach ( array( 'legal_form', 'registration_number', 'all_locations' ) as $key ) {
			$value       = $input[ $key ] ?? ( $current[ $key ] ?? '' );
			$out[ $key ] = is_scalar( $value ) ? sanitize_text_field( wp_unslash( (string) $value ) ) : (string) ( $current[ $key ] ?? '' );
		}
		$out['legal_form']          = in_array( $out['legal_form'], array( 'legal', 'natural' ), true ) ? $out['legal_form'] : '';
		$out['all_locations']       = 'yes' === $out['all_locations'] ? 'yes' : 'no';
		$out['registration_number'] = trim( $out['registration_number'] );
		return $out;
	}
	/** Existing settings form supplies its own action, capability and nonce.
	 *
	 * @param array $s S.
	 */
	public static function identity_fields( array $s ): void {
		$hr = 'en' !== ( $s['ui_language'] ?? 'hr' );
		echo '<fieldset><legend>NN 132/2026</legend><p>' . esc_html( $hr ? 'Potvrdite pravni oblik i identifikator. Za obrt upišite matični broj obrta s obrtnice. Zajednički cjenik odaberite samo ako je cjenik isti na svim prodajnim mjestima.' : 'Confirm legal form and identifier. For a craft business, enter the registration number shown on the craft certificate. Use a common list only when the entire price list is identical at all sales locations.' ) . '</p>';
		echo '<label>' . esc_html( $hr ? 'Pravni oblik' : 'Legal form' ) . ' <select name="legal_form">';
		foreach ( array(
			''        => $hr ? 'Odaberite' : 'Select',
			'legal'   => $hr ? 'Pravna osoba (OIB)' : 'Legal entity (OIB)',
			'natural' => $hr ? 'Fizička osoba / obrt (matični broj)' : 'Natural person / craft (registration number)',
		) as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '" ' . selected( $s['legal_form'] ?? '', $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label><p><label>' . esc_html( $hr ? 'Matični broj fizičke osobe (npr. MBO obrta)' : 'Natural person registration number (e.g. MBO)' ) . ' <input name="registration_number" inputmode="numeric" value="' . esc_attr( $s['registration_number'] ?? '' ) . '"></label></p>';
		echo '<label>' . esc_html( $hr ? 'Obuhvat prodajnih mjesta' : 'Sales location scope' ) . ' <select name="all_locations">';
		foreach ( array(
			'no'  => $hr ? 'Ovo prodajno mjesto' : 'This sales location',
			'yes' => $hr ? 'Isti cjenik za sva prodajna mjesta' : 'Identical price list at all sales locations',
		) as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '" ' . selected( $s['all_locations'] ?? 'no', $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label></fieldset>';
	}

	/** Extra evidence never substitutes today's price for missing history. */
	public static function item_fields(): array {
		return array( 'price_on_request', 'reference_group', 'reference_sale', 'reference_sale_start', 'base_evidence', 'base_exception', 'list_exception', 'exception_note', 'net_quantity', 'ean_barcode' );
	}
	/** Sanitize only supplied fields, preserving legacy and omitted values.
	 *
	 * @param array $src Src.
	 * @param array $stored Stored.
	 */
	public static function item_input( array $src, array $stored = array() ): array {
		$out = $stored;
		foreach ( self::item_fields() as $key ) {
			if ( array_key_exists( $key, $src ) && is_scalar( $src[ $key ] ) ) {
				$out[ $key ] = substr( sanitize_text_field( wp_unslash( (string) $src[ $key ] ) ), 0, 500 );
			}
		}
		foreach ( array( 'base_exception', 'list_exception' ) as $key ) {
			if ( ! self::exception( $out[ $key ] ?? '' ) ) {
				$out[ $key ] = ''; }
		}
		$out['reference_group']  = '2025' === ( $out['reference_group'] ?? '' ) ? '2025' : '2026';
		$out['reference_sale']   = 'yes' === ( $out['reference_sale'] ?? '' ) ? 'yes' : 'no';
		$out['price_on_request'] = 'yes' === ( $out['price_on_request'] ?? '' ) ? 'yes' : 'no';
		return $out;
	}
	/** Descriptions distinguish historical reference discounts from current promotions.
	 *
	 * @param bool $hr Hr.
	 */
	public static function field_labels( bool $hr ): array {
		return $hr ? array(
			'price_on_request'     => 'Model cijene',
			'reference_group'      => 'Referentna skupina robe',
			'reference_sale'       => 'Popust na referentni dan / dan prvog uvrštenja',
			'reference_sale_start' => 'Početak te povijesne akcije',
			'base_evidence'        => 'Dokaz / izvor ručno unesene bazne cijene',
			'base_exception'       => 'Iznimka samo za baznu cijenu',
			'list_exception'       => 'Iznimka za ovu javnu cijenu u cjeniku',
			'exception_note'       => 'Obrazloženje iznimke (interno)',
			'net_quantity'         => 'Neto količina',
			'ean_barcode'          => 'EAN barkod',
		) : array(
			'price_on_request'     => 'Pricing model',
			'reference_group'      => 'Reference goods group',
			'reference_sale'       => 'Discount on reference / first listing date',
			'reference_sale_start' => 'Start of that historical sale',
			'base_evidence'        => 'Evidence / source for manually entered base price',
			'base_exception'       => 'Base-price exception only',
			'list_exception'       => 'Exception for this public price in the price list',
			'exception_note'       => 'Exception rationale (internal)',
			'net_quantity'         => 'Net quantity',
			'ean_barcode'          => 'EAN barcode',
		);
	}
	/** Explicit price-level exceptions; never infer from virtual status or category names.
	 *
	 * @param string $key Key.
	 * @param bool   $hr Hr.
	 */
	public static function options( string $key, bool $hr ): array {
		if ( 'reference_group' === $key ) {
			return array(
				'2026' => $hr ? 'Ostala roba / usluge: 10.09.2026.' : 'Other goods / services: 10 September 2026',
				'2025' => $hr ? 'Hrana, piće, kozmetika, čišćenje, toaletne i kućanske potrepštine: 02.05.2025.' : 'Food, drink, cosmetics, cleaning, toiletries, household goods: 2 May 2025',
			); }
		if ( 'price_on_request' === $key ) {
			return array(
				'no'  => $hr ? 'Redovna cijena iz WooCommercea' : 'Standard WooCommerce price',
				'yes' => $hr ? 'Cijena na upit' : 'Price on request',
			);
		}
		if ( 'reference_sale' === $key ) {
			return array(
				'no'  => $hr ? 'Ne' : 'No',
				'yes' => $hr ? 'Da' : 'Yes',
			); }
		if ( ! in_array( $key, array( 'base_exception', 'list_exception' ), true ) ) {
			return array(); }
		return $hr ? array(
			''                     => 'Nema iznimke',
			'regulated'            => 'Cijena određena posebnim propisom',
			'consumer_group'       => 'Isključivo cijena za posebnu skupinu potrošača',
			'payment_method'       => 'Isključivo cijena za poseban način plaćanja',
			'personalised'         => 'Isključivo personalizirana cijena',
			'dynamic_incomparable' => 'Dinamička cijena bez objektivno usporedivih elemenata',
			'vending'              => 'Cijena na automatu',
			'intermediary'         => 'Posrednički kanal',
		) : array(
			''                     => 'No exception',
			'regulated'            => 'Price set by specific legislation',
			'consumer_group'       => 'Exclusive consumer-group price',
			'payment_method'       => 'Exclusive payment-method price',
			'personalised'         => 'Exclusively personalised price',
			'dynamic_incomparable' => 'Dynamic price without objectively comparable elements',
			'vending'              => 'Vending machine price',
			'intermediary'         => 'Intermediary channel',
		);
	}
	/** Merchant instruction is also displayed next to the base-price evidence fields.
	 *
	 * @param bool $hr Hr.
	 */
	public static function evidence_help( bool $hr ): string {
		return $hr ? 'Baznu cijenu unesite iz vlastite povijesne evidencije. Ako je na referentni dan ili prvi dan uvrštenja postojao popust: za skupinu 2025 unesite najnižu cijenu u 30 dana PRIJE POČETKA tadašnje akcije; za ostalu robu i usluge prethodno primijenjenu maloprodajnu cijenu. Današnji 30-dnevni minimum nije dokaz te vrijednosti. Iznimka vrijedi samo za označenu cijenu; običnu javnu cijenu nemojte izuzeti zbog dodatnih pogodnosti za pojedine kupce.' : 'Enter the base price from your historical records. If discounted on the reference or first listing date: for the 2025 group enter the lowest price in the 30 days BEFORE THE START of that sale; for other goods and services enter the previously applied retail price. Today’s 30-day minimum does not establish that value. An exception applies only to the marked price; do not exclude a regular public price merely because some customers receive additional benefits.';
	}

	/** Explain the migration and missing merchant inputs without inventing identifiers. */
	public static function admin_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return; }
		$s        = SCHR_Plugin::get_settings();
		$hr       = 'en' !== $s['ui_language'];
		$identity = self::filename( self::identity( $s ), 'service', 1, current_datetime() );
		if ( is_wp_error( $identity ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( $hr ? 'Sidrena cijena HR — NN 132/2026: u postavkama potvrdite pravni oblik, OIB pravne osobe ili matični broj fizičke osobe te prodajno mjesto. Nazivi datoteka još nisu potpuni. Postojeće cijene i arhive su sačuvane.' : 'Sidrena cijena HR — NN 132/2026: confirm legal form, legal entity OIB or natural person registration number, and sales location in settings. File names are not yet complete. Existing prices and archives are preserved.' ) . '</p></div>';
		}
	}

	/** Compare an observed timestamp with the deadline in the site's timezone.
	 *
	 * @param int $timestamp Observed Unix timestamp.
	 * @return bool Whether the local 11:00 boundary has been reached.
	 */
	public static function after_deadline( int $timestamp ): bool {
		return wp_date( 'H:i:s', $timestamp, wp_timezone() ) >= '11:00:00';
	}
}
