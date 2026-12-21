<?php
/**
 * Weihnachten & Silvester auf der Website.
 *
 * - Weihnachtszeit (1.–30. Dezember): Schneefall, Schneedecke auf der Kopfzeile und auf
 *   der Startseite ein Weihnachtsmann mit Rentieren und Banner „Frohe Weihnachten!“, der auf
 *   der Welle unter dem Kopfbild entlangrodelt.
 * - Silvester (31. Dezember): Countdown bis Mitternacht, um 0 Uhr Feuerwerk.
 * - Neujahr (1.–6. Januar): „Happy New Year“ mit Feuerwerk (Startseite, einmal pro Besuch).
 *
 * Besucher können die Effekte unten links ausschalten. Wer im Betriebssystem
 * „Bewegung reduzieren“ eingestellt hat, bekommt keine Animationen.
 * Einstellung: Design → Weihnachten & Silvester.
 *
 * @package sgnl-core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Modus: auto | off | xmas | newyear.
 *
 * @return string
 */
function sgnl_season_mode() {
	$m = (string) get_option( 'sgnl_season_mode', 'auto' );
	return in_array( $m, array( 'auto', 'off', 'xmas', 'newyear' ), true ) ? $m : 'auto';
}

/**
 * Liegt ein Datum (Zeitzone der Website) in der Saison? Mit einem Tag Puffer,
 * weil Besucher in anderen Zeitzonen sein können – das Skript entscheidet genau.
 *
 * @param int|null $ts Zeitpunkt.
 * @return bool
 */
function sgnl_season_active( $ts = null ) {
	$mode = sgnl_season_mode();
	if ( 'off' === $mode ) {
		return false;
	}
	if ( 'auto' !== $mode ) {
		return true;
	}
	$md = (int) wp_date( 'nd', null === $ts ? time() : $ts );
	return $md >= 1130 || $md <= 107;
}

add_action( 'wp_enqueue_scripts', function () {
	if ( ! sgnl_season_active() || is_admin() || is_feed() || is_embed() ) {
		return;
	}
	wp_enqueue_style( 'sgnl-season', SGNL_CORE_URL . 'assets/seasonal.css', array(), sgnl_core_ver( 'assets/seasonal.css' ) );
	wp_enqueue_script( 'sgnl-season', SGNL_CORE_URL . 'assets/seasonal.js', array(), sgnl_core_ver( 'assets/seasonal.js' ), array(
		'in_footer' => true,
		'strategy'  => 'defer',
	) );
	wp_localize_script( 'sgnl-season', 'sgnlSeason', array(
		'mode'  => sgnl_season_mode(),
		'front' => is_front_page() ? 1 : 0,
		'name'  => 'SG Neptun',
	) );
} );

/* =========================================================================
 * Einstellung: Design → Weihnachten & Silvester
 * ====================================================================== */

add_action( 'admin_init', function () {
	register_setting( 'sgnl_season', 'sgnl_season_mode', array(
		'type'              => 'string',
		'default'           => 'auto',
		'sanitize_callback' => function ( $v ) {
			return in_array( $v, array( 'auto', 'off', 'xmas', 'newyear' ), true ) ? $v : 'auto';
		},
	) );
} );

add_action( 'admin_menu', function () {
	add_theme_page( __( 'Weihnachten & Silvester', 'sgnl-core' ), __( 'Weihnachten & Silvester', 'sgnl-core' ), 'edit_theme_options', 'sgnl-season', 'sgnl_season_page' );
} );

add_filter( 'option_page_capability_sgnl_season', function () {
	return 'edit_theme_options';
} );

/** Einstellungsseite. */
function sgnl_season_page() {
	$mode = sgnl_season_mode();
	$opts = array(
		'auto'    => __( 'Automatisch – Weihnachtszeit 1.–30. Dezember, Silvester-Countdown am 31. Dezember, „Happy New Year“ 1.–6. Januar', 'sgnl-core' ),
		'off'     => __( 'Aus', 'sgnl-core' ),
		'xmas'    => __( 'Immer Weihnachten (zum Ausprobieren)', 'sgnl-core' ),
		'newyear' => __( 'Immer „Happy New Year“ mit Feuerwerk (zum Ausprobieren)', 'sgnl-core' ),
	);
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Weihnachten & Silvester', 'sgnl-core' ); ?></h1>
		<p><?php esc_html_e( 'In der Weihnachtszeit schneit es auf der Website und auf der Startseite rodelt einmal pro Besuch der Weihnachtsmann mit einem Banner „Frohe Weihnachten!“ auf der Welle unter dem Kopfbild entlang. An Silvester läuft ein Countdown, um Mitternacht und in den ersten Januartagen gibt es „Happy New Year“ mit Feuerwerk.', 'sgnl-core' ); ?></p>
		<p><?php esc_html_e( 'Besucher können die Effekte unten links ausschalten. Wer auf seinem Gerät „Bewegung reduzieren“ eingestellt hat, sieht keine Animationen.', 'sgnl-core' ); ?></p>
		<form method="post" action="options.php">
			<?php settings_fields( 'sgnl_season' ); ?>
			<fieldset>
				<?php foreach ( $opts as $k => $label ) : ?>
					<p><label><input type="radio" name="sgnl_season_mode" value="<?php echo esc_attr( $k ); ?>" <?php checked( $mode, $k ); ?>> <?php echo esc_html( $label ); ?></label></p>
				<?php endforeach; ?>
			</fieldset>
			<?php submit_button(); ?>
		</form>
		<p><a href="<?php echo esc_url( home_url( '/' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Startseite ansehen', 'sgnl-core' ); ?></a></p>
	</div>
	<?php
}
