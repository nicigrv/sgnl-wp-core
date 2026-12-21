<?php
/**
 * Kontaktdaten ändern – Mitglieder melden neue Anschrift, Telefon oder E-Mail online.
 *
 * Eine neue Bankverbindung geht bewusst NICHT online: Das Formular verweist dafür auf eine E-Mail-Adresse
 * (Einstellungen → „Bankverbindung an“). Steht in einem Textfeld eine IBAN, wird die Meldung abgelehnt.
 *
 * - Block „Kontaktdaten ändern“ (bzw. [sgnl_kontaktdaten]) zeigt das Formular auf einer Seite.
 *   Funktioniert auch ohne JavaScript; mit JavaScript klappen nur die gewählten Bereiche auf.
 * - Vor dem Speichern bestätigt das Mitglied seine E-Mail-Adresse mit einem Code (inc/kontaktdaten-code.php).
 * - Jede bestätigte Meldung wird als Formular gespeichert: Dashboard → Datenänderungen (Status neu/erledigt,
 *   Notiz, PDF „Änderung der Mitgliedsdaten“ zum Ablegen oder Ausdrucken).
 * - Danach Mail an die eingestellten Empfänger (mit PDF), Bestätigung an die angegebene Adresse und Hinweis
 *   an die in der Mitgliederdatenbank hinterlegte Adresse.
 * - Erledigte Meldungen werden nach der eingestellten Frist automatisch gelöscht (Standard 180 Tage).
 * - Sehen und bearbeiten dürfen nur Administratoren und die Rolle „Mitgliederverwaltung“.
 * - Schutz vor Spam: verstecktes Feld, Mindestzeit zum Ausfüllen, höchstens 5 Meldungen pro Stunde je Anschluss.
 *
 * @package sgnl-core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/kontaktdaten-code.php';

/* =========================================================================
 * Einstellungen
 * ====================================================================== */

/** Einstellungen (Dashboard → Datenänderungen → Einstellungen) */
function sgnl_kd_settings() {
	$s = get_option( 'sgnl_kontaktdaten', array() );
	return wp_parse_args( is_array( $s ) ? $s : array(), array(
		'empfaenger'    => (string) get_option( 'admin_email' ),
		'mail_inhalt'   => 'voll',
		'loeschen_tage' => 180,
		'bank_email'    => '',
		'portal_schluessel' => '',
		'intro'         => __( 'Neue Anschrift, Telefonnummer oder E-Mail-Adresse? Hier kannst du die Änderung schnell online melden. Du bestätigst sie mit einem Code, den wir dir per E-Mail schicken. Wir tragen sie in die Mitgliederverwaltung ein.', 'sgnl-core' ),
	) );
}

/** Mindestzeit (Sekunden) zwischen Laden und Absenden – Schutz vor Spam-Programmen */
function sgnl_kd_min_seconds() {
	return (int) apply_filters( 'sgnl_kd_min_seconds', 3 );
}

/* =========================================================================
 * Felder und Prüfung
 * ====================================================================== */

/** Bereiche, die geändert werden können (Schlüssel => Bezeichnung) */
function sgnl_kd_bereiche() {
	return array(
		'anschrift' => __( 'Anschrift', 'sgnl-core' ),
		'telefon'   => __( 'Telefon', 'sgnl-core' ),
		'email'     => __( 'E-Mail-Adresse', 'sgnl-core' ),
		'sonstiges' => __( 'Sonstiges', 'sgnl-core' ),
	);
}

/** Bezeichnungen aller Felder */
function sgnl_kd_labels() {
	return array(
		'vorname'        => __( 'Vorname', 'sgnl-core' ),
		'nachname'       => __( 'Nachname', 'sgnl-core' ),
		'geburtsdatum'   => __( 'Geburtsdatum', 'sgnl-core' ),
		'mitgliedsnummer' => __( 'Mitgliedsnummer', 'sgnl-core' ),
		'wer'            => __( 'Gemeldet von', 'sgnl-core' ),
		'melder_name'    => __( 'Name der meldenden Person', 'sgnl-core' ),
		'bereiche'       => __( 'Was ändert sich?', 'sgnl-core' ),
		'strasse'        => __( 'Straße und Hausnummer', 'sgnl-core' ),
		'adresszusatz'   => __( 'Adresszusatz', 'sgnl-core' ),
		'plz'            => __( 'PLZ', 'sgnl-core' ),
		'ort'            => __( 'Ort', 'sgnl-core' ),
		'telefon'        => __( 'Telefon (Festnetz)', 'sgnl-core' ),
		'mobil'          => __( 'Mobil', 'sgnl-core' ),
		'email_neu'      => __( 'Neue E-Mail-Adresse', 'sgnl-core' ),
		'nachricht'      => __( 'Nachricht', 'sgnl-core' ),
		'familie'        => __( 'Gilt auch für', 'sgnl-core' ),
		'gueltig_ab'     => __( 'Gültig ab', 'sgnl-core' ),
		'kontakt_email'  => __( 'E-Mail-Adresse', 'sgnl-core' ),
		'datenschutz'    => __( 'Datenschutz', 'sgnl-core' ),
	);
}

/** Welche Felder gehören zu welchem Bereich */
function sgnl_kd_bereich_felder() {
	return array(
		'anschrift' => array( 'strasse', 'adresszusatz', 'plz', 'ort' ),
		'telefon'   => array( 'telefon', 'mobil' ),
		'email'     => array( 'email_neu' ),
		'sonstiges' => array( 'nachricht' ),
	);
}

/**
 * IBAN vereinheitlichen (ohne Leerzeichen, Großbuchstaben).
 *
 * @param string $iban IBAN.
 * @return string
 */
function sgnl_kd_iban_clean( $iban ) {
	return strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $iban ) );
}

/**
 * IBAN prüfen (Länge je Land für die üblichen Länder, Prüfziffer nach ISO 13616).
 *
 * @param string $iban IBAN.
 * @return bool
 */
function sgnl_kd_iban_valid( $iban ) {
	$iban = sgnl_kd_iban_clean( $iban );
	if ( ! preg_match( '/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/', $iban ) ) {
		return false;
	}
	$len = array( 'DE' => 22, 'AT' => 20, 'CH' => 21, 'LU' => 20, 'NL' => 18, 'BE' => 16, 'FR' => 27, 'IT' => 27, 'ES' => 24, 'PL' => 28, 'DK' => 18, 'LI' => 21 );
	$cc  = substr( $iban, 0, 2 );
	if ( isset( $len[ $cc ] ) && strlen( $iban ) !== $len[ $cc ] ) {
		return false;
	}
	$num = '';
	foreach ( str_split( substr( $iban, 4 ) . substr( $iban, 0, 4 ) ) as $ch ) {
		$num .= ctype_alpha( $ch ) ? (string) ( ord( $ch ) - 55 ) : $ch;
	}
	$rest = 0;
	foreach ( str_split( $num, 7 ) as $part ) {
		$rest = (int) ( $rest . $part ) % 97;
	}
	return 1 === $rest;
}

/**
 * Enthält ein Text eine (gültige) IBAN? Bankverbindungen gehen nicht über das Formular.
 *
 * @param string $text Text.
 * @return bool
 */
function sgnl_kd_has_iban( $text ) {
	if ( ! preg_match_all( '/\b[A-Za-z]{2}\s?\d{2}(?:\s?[A-Za-z0-9]){11,30}/', (string) $text, $m ) ) {
		return false;
	}
	foreach ( $m[0] as $cand ) {
		$c = sgnl_kd_iban_clean( $cand );
		// Auch längere Treffer (Text direkt dahinter) prüfen: alle passenden Längen ab 15 Zeichen.
		for ( $len = strlen( $c ); $len >= 15; $len-- ) {
			if ( sgnl_kd_iban_valid( substr( $c, 0, $len ) ) ) {
				return true;
			}
		}
	}
	return false;
}

/** E-Mail-Adresse für neue Bankverbindungen (Einstellung, sonst erster Empfänger, sonst Admin) */
function sgnl_kd_bank_email() {
	$s = sgnl_kd_settings();
	if ( is_email( $s['bank_email'] ) ) {
		return $s['bank_email'];
	}
	foreach ( array_map( 'trim', explode( ',', (string) $s['empfaenger'] ) ) as $m ) {
		if ( is_email( $m ) ) {
			return $m;
		}
	}
	return (string) get_option( 'admin_email' );
}

/**
 * Eingaben prüfen und bereinigen.
 *
 * @param array $in Rohdaten (ohne Slashes).
 * @return array { data: array, errors: array( feld => meldung ) }
 */
function sgnl_kd_validate( array $in ) {
	$err  = array();
	$txt  = function ( $k, $max = 100 ) use ( $in ) {
		$v = isset( $in[ $k ] ) && is_scalar( $in[ $k ] ) ? sanitize_text_field( (string) $in[ $k ] ) : '';
		return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, $max ) : substr( $v, 0, $max );
	};
	$area = function ( $k, $max = 2000 ) use ( $in ) {
		$v = isset( $in[ $k ] ) && is_scalar( $in[ $k ] ) ? sanitize_textarea_field( (string) $in[ $k ] ) : '';
		return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, $max ) : substr( $v, 0, $max );
	};
	$d = array(
		'vorname'         => $txt( 'vorname' ),
		'nachname'        => $txt( 'nachname' ),
		'geburtsdatum'    => $txt( 'geburtsdatum', 10 ),
		'mitgliedsnummer' => $txt( 'mitgliedsnummer', 30 ),
		'wer'             => 'eltern' === ( $in['wer'] ?? '' ) ? 'eltern' : 'selbst',
		'melder_name'     => $txt( 'melder_name' ),
		'bereiche'        => array(),
		'familie'         => $area( 'familie', 500 ),
		'gueltig_ab'      => $txt( 'gueltig_ab', 10 ),
		'kontakt_email'   => sanitize_email( $txt( 'kontakt_email', 150 ) ),
		'datenschutz'     => ! empty( $in['datenschutz'] ) ? '1' : '',
	);
	$chosen = isset( $in['bereiche'] ) ? (array) $in['bereiche'] : array();
	foreach ( array_keys( sgnl_kd_bereiche() ) as $b ) {
		if ( in_array( $b, $chosen, true ) ) {
			$d['bereiche'][] = $b;
		}
	}

	if ( '' === $d['vorname'] ) {
		$err['vorname'] = __( 'Bitte den Vornamen des Mitglieds angeben.', 'sgnl-core' );
	}
	if ( '' === $d['nachname'] ) {
		$err['nachname'] = __( 'Bitte den Nachnamen des Mitglieds angeben.', 'sgnl-core' );
	}
	$gd = DateTime::createFromFormat( '!Y-m-d', $d['geburtsdatum'] );
	if ( ! $gd || $gd->format( 'Y-m-d' ) !== $d['geburtsdatum'] || $d['geburtsdatum'] < '1900-01-01' || $d['geburtsdatum'] > wp_date( 'Y-m-d' ) ) {
		$err['geburtsdatum'] = __( 'Bitte das Geburtsdatum des Mitglieds angeben (damit wir es eindeutig zuordnen können).', 'sgnl-core' );
	}
	if ( 'eltern' === $d['wer'] && '' === $d['melder_name'] ) {
		$err['melder_name'] = __( 'Bitte deinen Namen angeben.', 'sgnl-core' );
	}
	if ( 'eltern' !== $d['wer'] ) {
		$d['melder_name'] = '';
	}
	if ( ! $d['bereiche'] ) {
		$err['bereiche'] = __( 'Bitte mindestens einen Bereich wählen, der sich ändert.', 'sgnl-core' );
	}

	if ( in_array( 'anschrift', $d['bereiche'], true ) ) {
		$d['strasse']      = $txt( 'strasse' );
		$d['adresszusatz'] = $txt( 'adresszusatz' );
		$d['plz']          = preg_replace( '/\s+/', '', $txt( 'plz', 10 ) );
		$d['ort']          = $txt( 'ort' );
		if ( '' === $d['strasse'] || ! preg_match( '/\d/', $d['strasse'] ) ) {
			$err['strasse'] = __( 'Bitte Straße und Hausnummer angeben.', 'sgnl-core' );
		}
		if ( ! preg_match( '/^\d{4,5}$/', $d['plz'] ) ) {
			$err['plz'] = __( 'Bitte eine gültige Postleitzahl angeben.', 'sgnl-core' );
		}
		if ( '' === $d['ort'] ) {
			$err['ort'] = __( 'Bitte den Ort angeben.', 'sgnl-core' );
		}
	}
	if ( in_array( 'telefon', $d['bereiche'], true ) ) {
		$d['telefon'] = $txt( 'telefon', 30 );
		$d['mobil']   = $txt( 'mobil', 30 );
		foreach ( array( 'telefon', 'mobil' ) as $k ) {
			if ( '' !== $d[ $k ] && ! preg_match( '#^\+?[0-9 ()/\-]{6,25}$#', $d[ $k ] ) ) {
				$err[ $k ] = __( 'Bitte nur Ziffern, Leerzeichen und + ( ) / - verwenden.', 'sgnl-core' );
			}
		}
		if ( '' === $d['telefon'] && '' === $d['mobil'] ) {
			$err['telefon'] = __( 'Bitte mindestens eine Telefonnummer angeben.', 'sgnl-core' );
		}
	}
	if ( in_array( 'email', $d['bereiche'], true ) ) {
		$d['email_neu'] = sanitize_email( $txt( 'email_neu', 150 ) );
		if ( ! is_email( $d['email_neu'] ) ) {
			$err['email_neu'] = __( 'Bitte eine gültige E-Mail-Adresse angeben.', 'sgnl-core' );
		}
	}
	if ( in_array( 'sonstiges', $d['bereiche'], true ) ) {
		$d['nachricht'] = $area( 'nachricht' );
		if ( '' === trim( $d['nachricht'] ) ) {
			$err['nachricht'] = __( 'Bitte beschreiben, was sich ändert.', 'sgnl-core' );
		}
	}

	foreach ( array( 'nachricht', 'familie' ) as $k ) {
		if ( ! empty( $d[ $k ] ) && sgnl_kd_has_iban( $d[ $k ] ) ) {
			$err[ $k ] = sprintf( /* translators: %s: E-Mail */ __( 'Bitte keine Bankverbindung ins Formular schreiben – eine neue Bankverbindung bitte per E-Mail an %s schicken.', 'sgnl-core' ), sgnl_kd_bank_email() );
		}
	}
	if ( '' !== $d['gueltig_ab'] ) {
		$ga = DateTime::createFromFormat( '!Y-m-d', $d['gueltig_ab'] );
		if ( ! $ga || $ga->format( 'Y-m-d' ) !== $d['gueltig_ab'] ) {
			$err['gueltig_ab'] = __( 'Bitte ein gültiges Datum angeben.', 'sgnl-core' );
		}
	}
	if ( '' === $d['kontakt_email'] && ! empty( $d['email_neu'] ) && ! isset( $err['email_neu'] ) ) {
		$d['kontakt_email'] = $d['email_neu'];
	}
	if ( ! is_email( $d['kontakt_email'] ) ) {
		$err['kontakt_email'] = __( 'Bitte deine E-Mail-Adresse angeben – dorthin schicken wir den Bestätigungscode.', 'sgnl-core' );
	}
	if ( '1' !== $d['datenschutz'] ) {
		$err['datenschutz'] = __( 'Bitte der Verarbeitung der Angaben zustimmen.', 'sgnl-core' );
	}
	return array( 'data' => $d, 'errors' => $err );
}

/**
 * Gespeicherte Angaben für Anzeige, Mail und PDF in Abschnitten.
 *
 * @param array $d    Daten.
 * @return array[] [ [ 'title' => …, 'rows' => [ [ label, value ], … ] ], … ]
 */
function sgnl_kd_sections( array $d ) {
	$l    = sgnl_kd_labels();
	$date = function ( $ymd ) {
		$t = $ymd ? strtotime( $ymd . ' 12:00:00' ) : false;
		return $t ? gmdate( 'd.m.Y', $t ) : '';
	};
	$out  = array();
	$add  = function ( $title, array $rows ) use ( &$out ) {
		$rows = array_values( array_filter( $rows, function ( $r ) {
			return '' !== trim( (string) $r[1] );
		} ) );
		if ( $rows ) {
			$out[] = array( 'title' => $title, 'rows' => $rows );
		}
	};
	$b = (array) ( $d['bereiche'] ?? array() );
	$add( __( 'Mitglied', 'sgnl-core' ), array(
		array( __( 'Name', 'sgnl-core' ), trim( ( $d['vorname'] ?? '' ) . ' ' . ( $d['nachname'] ?? '' ) ) ),
		array( $l['geburtsdatum'], $date( $d['geburtsdatum'] ?? '' ) ),
		array( $l['mitgliedsnummer'], $d['mitgliedsnummer'] ?? '' ),
		array( $l['wer'], 'eltern' === ( $d['wer'] ?? '' ) ? sprintf( /* translators: %s: Name */ __( '%s (Elternteil / erziehungsberechtigt)', 'sgnl-core' ), $d['melder_name'] ?? '' ) : __( 'dem Mitglied selbst', 'sgnl-core' ) ),
		array( $l['gueltig_ab'], $date( $d['gueltig_ab'] ?? '' ) ),
	) );
	if ( in_array( 'anschrift', $b, true ) ) {
		$add( __( 'Neue Anschrift', 'sgnl-core' ), array(
			array( $l['strasse'], $d['strasse'] ?? '' ),
			array( $l['adresszusatz'], $d['adresszusatz'] ?? '' ),
			array( __( 'PLZ und Ort', 'sgnl-core' ), trim( ( $d['plz'] ?? '' ) . ' ' . ( $d['ort'] ?? '' ) ) ),
		) );
	}
	if ( in_array( 'telefon', $b, true ) ) {
		$add( __( 'Neue Telefonnummer', 'sgnl-core' ), array(
			array( $l['telefon'], $d['telefon'] ?? '' ),
			array( $l['mobil'], $d['mobil'] ?? '' ),
		) );
	}
	if ( in_array( 'email', $b, true ) ) {
		$add( __( 'Neue E-Mail-Adresse', 'sgnl-core' ), array( array( __( 'E-Mail', 'sgnl-core' ), $d['email_neu'] ?? '' ) ) );
	}
	if ( in_array( 'sonstiges', $b, true ) ) {
		$add( __( 'Sonstige Änderung', 'sgnl-core' ), array( array( $l['nachricht'], $d['nachricht'] ?? '' ) ) );
	}
	$add( __( 'Weitere Angaben', 'sgnl-core' ), array(
		array( __( 'Gilt auch für (Familienmitglieder)', 'sgnl-core' ), $d['familie'] ?? '' ),
		array( $l['kontakt_email'], $d['kontakt_email'] ?? '' ),
	) );
	return $out;
}

/**
 * Kurze Zusammenfassung der geänderten Bereiche („Anschrift, Telefon“).
 *
 * @param array $d Daten.
 * @return string
 */
function sgnl_kd_bereiche_text( array $d ) {
	$names = sgnl_kd_bereiche();
	return implode( ', ', array_map( function ( $b ) use ( $names ) {
		return $names[ $b ] ?? $b;
	}, (array) ( $d['bereiche'] ?? array() ) ) );
}

/* =========================================================================
 * Inhaltstyp „Datenänderungen“ + Rechte
 * ====================================================================== */

/** Rechte für die Datenänderungen */
function sgnl_kd_caps() {
	return array( 'edit_sgnl_kontakte', 'edit_others_sgnl_kontakte', 'edit_published_sgnl_kontakte', 'edit_private_sgnl_kontakte', 'read_private_sgnl_kontakte', 'delete_sgnl_kontakte', 'delete_others_sgnl_kontakte', 'delete_published_sgnl_kontakte', 'delete_private_sgnl_kontakte', 'publish_sgnl_kontakte' );
}

add_action( 'init', function () {
	register_post_type( 'sgnl_kontakt', array(
		'labels'              => array(
			'name'               => __( 'Datenänderungen', 'sgnl-core' ),
			'singular_name'      => __( 'Datenänderung', 'sgnl-core' ),
			'menu_name'          => __( 'Datenänderungen', 'sgnl-core' ),
			'all_items'          => __( 'Alle Meldungen', 'sgnl-core' ),
			'edit_item'          => __( 'Meldung ansehen', 'sgnl-core' ),
			'search_items'       => __( 'Meldungen durchsuchen', 'sgnl-core' ),
			'not_found'          => __( 'Noch keine Meldungen.', 'sgnl-core' ),
			'not_found_in_trash' => __( 'Keine Meldungen im Papierkorb.', 'sgnl-core' ),
		),
		'public'              => false,
		'show_ui'             => true,
		'show_in_menu'        => true,
		'show_in_rest'        => false,
		'show_in_nav_menus'   => false,
		'exclude_from_search' => true,
		'publicly_queryable'  => false,
		'query_var'           => false,
		'rewrite'             => false,
		'menu_icon'           => 'dashicons-id-alt',
		'menu_position'       => 26,
		'supports'            => array( 'title' ),
		'capability_type'     => array( 'sgnl_kontakt', 'sgnl_kontakte' ),
		'map_meta_cap'        => true,
		'capabilities'        => array( 'create_posts' => 'do_not_allow' ),
	) );

	wp_register_style( 'sgnl-kontaktdaten', SGNL_CORE_URL . 'assets/kontaktdaten.css', array(), sgnl_core_ver( 'assets/kontaktdaten.css' ) );
	wp_register_script( 'sgnl-kontaktdaten', SGNL_CORE_URL . 'assets/kontaktdaten.js', array(), sgnl_core_ver( 'assets/kontaktdaten.js' ), true );
	wp_register_script(
		'sgnl-kontaktdaten-block',
		SGNL_CORE_URL . 'assets/kontaktdaten-block.js',
		array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render' ),
		sgnl_core_ver( 'assets/kontaktdaten-block.js' ),
		true
	);
	wp_localize_script( 'sgnl-kontaktdaten-block', 'sgnlKd', array(
		'list'     => admin_url( 'edit.php?post_type=sgnl_kontakt' ),
		'settings' => admin_url( 'edit.php?post_type=sgnl_kontakt&page=sgnl-kontaktdaten' ),
	) );

	register_block_type( 'sgnl/kontaktdaten', array(
		'api_version'     => 3,
		'title'           => __( 'Kontaktdaten ändern', 'sgnl-core' ),
		'description'     => __( 'Formular, mit dem Mitglieder neue Anschrift, Telefon oder E-Mail melden. Meldungen: Dashboard → Datenänderungen.', 'sgnl-core' ),
		'category'        => 'widgets',
		'icon'            => 'id-alt',
		'keywords'        => array( 'formular', 'adresse', 'mitglied', 'telefon', 'änderung', 'kontakt' ),
		'editor_script'   => 'sgnl-kontaktdaten-block',
		'style'           => 'sgnl-kontaktdaten',
		'editor_style'    => 'sgnl-kontaktdaten',
		'supports'        => array( 'html' => false, 'multiple' => false, 'align' => array( 'wide' ) ),
		'attributes'      => array( 'align' => array( 'type' => 'string', 'default' => '' ) ),
		'render_callback' => 'sgnl_kd_render',
	) );
	add_shortcode( 'sgnl_kontaktdaten', function () {
		return sgnl_kd_render();
	} );

	// Rechte einmalig verteilen: Administratoren + eigene Rolle „Mitgliederverwaltung“.
	if ( '1' !== get_option( 'sgnl_kd_caps' ) ) {
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( sgnl_kd_caps() as $c ) {
				$admin->add_cap( $c );
			}
		}
		remove_role( 'sgnl_mitgliederverwaltung' );
		add_role( 'sgnl_mitgliederverwaltung', __( 'Mitgliederverwaltung', 'sgnl-core' ), array_merge( array( 'read' => true ), array_fill_keys( sgnl_kd_caps(), true ) ) );
		update_option( 'sgnl_kd_caps', '1' );
	}
} );

/* =========================================================================
 * Speichern
 * ====================================================================== */

/**
 * Meldung speichern.
 *
 * @param array $d Geprüfte Daten.
 * @return int Beitrag oder 0.
 */
function sgnl_kd_save( array $d ) {
	$id = wp_insert_post( wp_slash( array(
		'post_type'   => 'sgnl_kontakt',
		'post_status' => 'publish',
		'post_title'  => trim( $d['nachname'] . ', ' . $d['vorname'], ', ' ),
		'post_author' => 0,
	) ), true );
	if ( ! $id || is_wp_error( $id ) ) {
		return 0;
	}
	update_post_meta( $id, '_sgnl_kd_data', wp_slash( $d ) );
	update_post_meta( $id, '_sgnl_kd_status', 'neu' );
	return (int) $id;
}

/**
 * Daten einer Meldung.
 *
 * @param int $id Beitrag.
 * @return array
 */
function sgnl_kd_data( $id ) {
	$d = get_post_meta( (int) $id, '_sgnl_kd_data', true );
	return is_array( $d ) ? $d : array();
}

/**
 * Status setzen (neu/erledigt).
 *
 * @param int    $id     Beitrag.
 * @param string $status neu|erledigt.
 */
function sgnl_kd_set_status( $id, $status ) {
	if ( 'erledigt' === $status ) {
		update_post_meta( $id, '_sgnl_kd_status', 'erledigt' );
		update_post_meta( $id, '_sgnl_kd_erledigt', time() );
		$u = wp_get_current_user();
		update_post_meta( $id, '_sgnl_kd_erledigt_von', $u && $u->exists() ? $u->display_name : '' );
	} else {
		update_post_meta( $id, '_sgnl_kd_status', 'neu' );
		delete_post_meta( $id, '_sgnl_kd_erledigt' );
		delete_post_meta( $id, '_sgnl_kd_erledigt_von' );
	}
	delete_transient( 'sgnl_kd_neu' );
}

/** Anzahl neuer Meldungen (für das Zähler-Bläschen im Menü) */
function sgnl_kd_count_new() {
	$n = get_transient( 'sgnl_kd_neu' );
	if ( false === $n ) {
		$q = new WP_Query( array(
			'post_type'      => 'sgnl_kontakt',
			'post_status'    => 'publish',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_key'       => '_sgnl_kd_status', // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'     => 'neu', // phpcs:ignore WordPress.DB.SlowDBQuery
		) );
		$n = (int) $q->found_posts;
		set_transient( 'sgnl_kd_neu', $n, HOUR_IN_SECONDS );
	}
	return (int) $n;
}

add_action( 'save_post_sgnl_kontakt', function () {
	delete_transient( 'sgnl_kd_neu' );
} );
add_action( 'deleted_post', function () {
	delete_transient( 'sgnl_kd_neu' );
} );
add_action( 'trashed_post', function () {
	delete_transient( 'sgnl_kd_neu' );
} );

/* =========================================================================
 * Formular auf der Website
 * ====================================================================== */

/**
 * Zeitstempel mit Unterschrift (für die Mindestzeit, ohne Sitzung/Cookie).
 *
 * @param int $t Zeit.
 * @return string
 */
function sgnl_kd_token( $t = 0 ) {
	$t = $t ? (int) $t : time();
	return $t . '.' . substr( hash_hmac( 'sha256', 'sgnl_kd|' . $t, wp_salt( 'nonce' ) ), 0, 16 );
}

/**
 * Prüft das versteckte Feld, die Mindestzeit und die Anzahl der Meldungen.
 *
 * @param array  $in Rohdaten.
 * @param string $ip Anschluss.
 * @return string '' = in Ordnung, sonst Grund.
 */
function sgnl_kd_spam_check( array $in, $ip ) {
	if ( '' !== trim( (string) ( $in['website'] ?? '' ) ) ) {
		return 'honeypot';
	}
	$parts = explode( '.', (string) ( $in['t'] ?? '' ) );
	if ( 2 !== count( $parts ) || ! hash_equals( sgnl_kd_token( (int) $parts[0] ), $parts[0] . '.' . $parts[1] ) ) {
		return 'token';
	}
	if ( time() - (int) $parts[0] < sgnl_kd_min_seconds() ) {
		return 'zu-schnell';
	}
	$key = 'sgnl_kd_rate_' . md5( (string) $ip );
	if ( (int) get_transient( $key ) >= (int) apply_filters( 'sgnl_kd_rate_limit', 5 ) ) {
		return 'zu-viele';
	}
	return '';
}

/**
 * Formular verarbeiten (ohne Weiterleitung – für die Website und die Tests).
 *
 * @param array  $in Rohdaten (ohne Slashes).
 * @param string $ip Anschluss.
 * @return array { ok: bool, token: string, errors: array, data: array } – token leer = Spam, nichts vorgemerkt
 */
function sgnl_kd_handle( array $in, $ip = '' ) {
	$spam = sgnl_kd_spam_check( $in, $ip );
	if ( 'zu-schnell' === $spam || 'token' === $spam ) {
		return array( 'ok' => false, 'id' => 0, 'data' => $in, 'errors' => array( '_form' => __( 'Das ging zu schnell – bitte noch einmal auf „Weiter“ klicken.', 'sgnl-core' ) ) );
	}
	if ( 'zu-viele' === $spam ) {
		return array( 'ok' => false, 'id' => 0, 'data' => $in, 'errors' => array( '_form' => __( 'Von diesem Anschluss kamen gerade viele Meldungen. Bitte später noch einmal versuchen.', 'sgnl-core' ) ) );
	}
	if ( 'honeypot' === $spam ) {
		// Spam-Programm: so tun, als wäre alles gut, aber nichts speichern.
		return array( 'ok' => true, 'id' => 0, 'data' => array(), 'errors' => array() );
	}
	$v = sgnl_kd_validate( $in );
	if ( $v['errors'] ) {
		return array( 'ok' => false, 'id' => 0, 'data' => $v['data'], 'errors' => $v['errors'] );
	}
	// Noch nichts speichern: erst den Code an die angegebene Adresse schicken.
	$start = sgnl_kd_start( $v['data'], $ip );
	if ( '' !== $start['error'] ) {
		return array( 'ok' => false, 'token' => '', 'data' => $v['data'], 'errors' => array( '_form' => $start['error'] ) );
	}
	return array( 'ok' => true, 'token' => $start['token'], 'data' => $v['data'], 'errors' => array() );
}

/* Absenden: vor der Ausgabe der Seite verarbeiten, bei Erfolg weiterleiten (kein doppeltes Absenden) */
add_action( 'template_redirect', function () {
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || empty( $_POST['sgnl_kd'] ) || ! is_array( $_POST['sgnl_kd'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		return;
	}
	$in  = wp_unslash( $_POST['sgnl_kd'] ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
	$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	$res = sgnl_kd_handle( $in, $ip );
	nocache_headers();
	if ( $res['ok'] ) {
		$url  = get_permalink() ? get_permalink() : home_url( '/' );
		$args = array( 'kontaktdaten' => 'code', 'vorgang' => $res['token'] ? $res['token'] : bin2hex( random_bytes( 16 ) ) );
		wp_safe_redirect( add_query_arg( $args, $url ) . '#kontaktdaten', 303 );
		exit;
	}
	$GLOBALS['sgnl_kd_state'] = $res;
} );

/**
 * Formular ausgeben.
 *
 * @param array $attrs Block-Attribute.
 * @return string
 */
function sgnl_kd_render( $attrs = array() ) {
	if ( function_exists( 'sgnl_cache_skip' ) ) {
		sgnl_cache_skip(); // Formular mit persönlichen Daten nie cachen
	}
	wp_enqueue_style( 'sgnl-kontaktdaten' );
	$s      = sgnl_kd_settings();
	$align  = ! empty( $attrs['align'] ) ? ' align' . sanitize_html_class( $attrs['align'] ) : '';
	$is_ssr = defined( 'REST_REQUEST' ) && REST_REQUEST;

	if ( ! $is_ssr && 'gesendet' === ( $_GET['kontaktdaten'] ?? '' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		return '<div id="kontaktdaten" class="sgnl-kd' . esc_attr( $align ) . '"><div class="sgnl-kd__done" role="status" tabindex="-1">'
			. '<span class="sgnl-kd__done-icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="28" height="28"><path d="M5 12.5l4.5 4.5L19 7.5" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></svg></span>'
			. '<h3>' . esc_html__( 'Vielen Dank – deine Änderung ist bestätigt.', 'sgnl-core' ) . '</h3>'
			. '<p>' . esc_html__( 'Sie ist jetzt bei der Mitgliederverwaltung und wird so bald wie möglich eingetragen. Eine Bestätigung ist per E-Mail unterwegs – auch an die bei uns hinterlegte Adresse, falls es eine andere ist.', 'sgnl-core' ) . '</p>'
			. '<p><a href="' . esc_url( remove_query_arg( 'kontaktdaten' ) ) . '#kontaktdaten">' . esc_html__( 'Weitere Änderung melden', 'sgnl-core' ) . '</a></p>'
			. '</div></div>';
	}

	wp_enqueue_script( 'sgnl-kontaktdaten' );
	if ( ! $is_ssr && 'code' === ( $_GET['kontaktdaten'] ?? '' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		return sgnl_kd_render_code( is_string( $_GET['vorgang'] ?? null ) ? sanitize_key( $_GET['vorgang'] ) : '', $align ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
	}
	$state  = $GLOBALS['sgnl_kd_state'] ?? array( 'data' => array(), 'errors' => array() );
	$d      = (array) $state['data'];
	$err    = (array) $state['errors'];
	$l      = sgnl_kd_labels();
	$chosen = isset( $d['bereiche'] ) ? (array) $d['bereiche'] : array();
	$val    = function ( $k ) use ( $d ) {
		$v = $d[ $k ] ?? '';
		return is_scalar( $v ) ? (string) $v : '';
	};
	$id     = function ( $k ) {
		return 'sgnl-kd-' . str_replace( '_', '-', $k );
	};
	$msg    = function ( $k ) use ( $err, $id ) {
		return isset( $err[ $k ] ) ? '<span class="sgnl-kd__err" id="' . esc_attr( $id( $k ) ) . '-err">' . esc_html( $err[ $k ] ) . '</span>' : '';
	};
	$field  = function ( $k, $type = 'text', $opt = array() ) use ( $l, $val, $id, $msg, $err ) {
		$req   = ! empty( $opt['req'] );
		$attrs = '';
		foreach ( (array) ( $opt['attr'] ?? array() ) as $a => $v ) {
			$attrs .= ' ' . $a . '="' . esc_attr( $v ) . '"';
		}
		if ( isset( $err[ $k ] ) ) {
			$attrs .= ' aria-invalid="true" aria-describedby="' . esc_attr( $id( $k ) ) . '-err"';
		}
		if ( $req ) {
			$attrs .= ! empty( $opt['sektion'] ) ? ' data-req="1"' : ' required';
		}
		$label = $opt['label'] ?? $l[ $k ];
		$hint  = ! empty( $opt['hint'] ) ? '<span class="sgnl-kd__hint">' . esc_html( $opt['hint'] ) . '</span>' : '';
		$input = 'textarea' === $type
			? '<textarea id="' . esc_attr( $id( $k ) ) . '" name="sgnl_kd[' . esc_attr( $k ) . ']" rows="4"' . $attrs . '>' . esc_textarea( $val( $k ) ) . '</textarea>'
			: '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( $id( $k ) ) . '" name="sgnl_kd[' . esc_attr( $k ) . ']" value="' . esc_attr( $val( $k ) ) . '"' . $attrs . '>';
		return '<p class="sgnl-kd__field' . ( isset( $opt['class'] ) ? ' ' . esc_attr( $opt['class'] ) : '' ) . ( isset( $err[ $k ] ) ? ' has-error' : '' ) . '"><label for="' . esc_attr( $id( $k ) ) . '">' . esc_html( $label ) . ( $req ? ' <span class="sgnl-kd__req" aria-hidden="true">*</span>' : '' ) . '</label>' . $input . $hint . $msg( $k ) . '</p>';
	};
	$privacy = get_privacy_policy_url();
	$privacy = $privacy ? $privacy : home_url( '/datenschutz/' );
	$action  = $is_ssr ? '' : remove_query_arg( array( 'kontaktdaten', 'vorgang', 'erneut' ) );

	ob_start();
	?>
	<div id="kontaktdaten" class="sgnl-kd<?php echo esc_attr( $align ); ?>">
		<?php if ( '' !== trim( (string) $s['intro'] ) ) : ?>
			<p class="sgnl-kd__intro"><?php echo esc_html( $s['intro'] ); ?></p>
		<?php endif; ?>
		<?php if ( $err ) : ?>
			<div class="sgnl-kd__alert" role="alert" tabindex="-1">
				<strong><?php echo esc_html( isset( $err['_form'] ) ? $err['_form'] : __( 'Bitte prüfe die markierten Angaben:', 'sgnl-core' ) ); ?></strong>
				<?php
				$list = array_diff_key( $err, array( '_form' => 1 ) );
				if ( $list ) {
					echo '<ul>';
					foreach ( $list as $k => $m ) {
						echo '<li><a href="#' . esc_attr( 'bereiche' === $k ? $id( 'b-anschrift' ) : $id( $k ) ) . '">' . esc_html( $m ) . '</a></li>';
					}
					echo '</ul>';
				}
				?>
			</div>
		<?php endif; ?>
		<form class="sgnl-kd__form" method="post" action="<?php echo esc_url( $action ); ?>#kontaktdaten" novalidate>
			<input type="hidden" name="sgnl_kd[t]" value="<?php echo esc_attr( sgnl_kd_token() ); ?>">
			<p class="sgnl-kd__hp" aria-hidden="true"><label>Website <input type="text" name="sgnl_kd[website]" value="" tabindex="-1" autocomplete="off"></label></p>

			<fieldset class="sgnl-kd__card">
				<legend><span class="sgnl-kd__num">1</span><?php esc_html_e( 'Um wen geht es?', 'sgnl-core' ); ?></legend>
				<div class="sgnl-kd__grid">
					<?php
					echo $field( 'vorname', 'text', array( 'req' => true, 'attr' => array( 'autocomplete' => 'given-name' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
					echo $field( 'nachname', 'text', array( 'req' => true, 'attr' => array( 'autocomplete' => 'family-name' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
					echo $field( 'geburtsdatum', 'date', array( 'req' => true, 'attr' => array( 'max' => wp_date( 'Y-m-d' ), 'min' => '1900-01-01' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
					echo $field( 'mitgliedsnummer', 'text', array( 'label' => __( 'Mitgliedsnummer (falls bekannt)', 'sgnl-core' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
					?>
				</div>
				<div class="sgnl-kd__choice" role="radiogroup" aria-label="<?php esc_attr_e( 'Wer meldet die Änderung?', 'sgnl-core' ); ?>">
					<span class="sgnl-kd__choice-title"><?php esc_html_e( 'Wer meldet die Änderung?', 'sgnl-core' ); ?></span>
					<label><input type="radio" name="sgnl_kd[wer]" value="selbst" <?php checked( 'eltern' !== $val( 'wer' ) ); ?>> <?php esc_html_e( 'Ich bin das Mitglied', 'sgnl-core' ); ?></label>
					<label><input type="radio" name="sgnl_kd[wer]" value="eltern" <?php checked( 'eltern', $val( 'wer' ) ); ?> data-sgnl-kd-eltern> <?php esc_html_e( 'Elternteil / erziehungsberechtigt', 'sgnl-core' ); ?></label>
				</div>
				<div class="sgnl-kd__section" data-sgnl-kd-for="eltern">
					<?php echo $field( 'melder_name', 'text', array( 'req' => true, 'sektion' => true, 'label' => __( 'Dein Name', 'sgnl-core' ), 'attr' => array( 'autocomplete' => 'name' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				</div>
			</fieldset>

			<fieldset class="sgnl-kd__card">
				<legend><span class="sgnl-kd__num">2</span><?php esc_html_e( 'Was ändert sich?', 'sgnl-core' ); ?></legend>
				<div class="sgnl-kd__chips<?php echo isset( $err['bereiche'] ) ? ' has-error' : ''; ?>">
					<?php foreach ( sgnl_kd_bereiche() as $b => $name ) : ?>
						<label class="sgnl-kd__chip"><input type="checkbox" id="<?php echo esc_attr( $id( 'b-' . $b ) ); ?>" name="sgnl_kd[bereiche][]" value="<?php echo esc_attr( $b ); ?>" data-sgnl-kd-bereich="<?php echo esc_attr( $b ); ?>" <?php checked( in_array( $b, $chosen, true ) ); ?>><span><?php echo esc_html( $name ); ?></span></label>
					<?php endforeach; ?>
				</div>
				<?php echo $msg( 'bereiche' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				<p class="sgnl-kd__bank">
					<svg aria-hidden="true" viewBox="0 0 24 24" width="22" height="22"><path d="M3 9.5 12 4l9 5.5M5 10v8M9.5 10v8M14.5 10v8M19 10v8M3.5 20.5h17" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
					<span><strong><?php esc_html_e( 'Neue Bankverbindung?', 'sgnl-core' ); ?></strong>
					<?php
					$bank = sgnl_kd_bank_email();
					printf(
						/* translators: %s: E-Mail-Link */
						esc_html__( 'Die kann aus Sicherheitsgründen nicht online geändert werden. Bitte schick sie per E-Mail an %s (Kontoinhaber/in, IBAN, Name des Mitglieds).', 'sgnl-core' ),
						'<a href="' . esc_url( 'mailto:' . $bank . '?subject=' . rawurlencode( __( 'Neue Bankverbindung', 'sgnl-core' ) ) ) . '">' . esc_html( $bank ) . '</a>'
					);
					?>
					</span>
				</p>

				<div class="sgnl-kd__section" data-sgnl-kd-for="anschrift">
					<h4><?php esc_html_e( 'Neue Anschrift', 'sgnl-core' ); ?></h4>
					<div class="sgnl-kd__grid">
						<?php
						echo $field( 'strasse', 'text', array( 'req' => true, 'sektion' => true, 'class' => 'is-wide', 'attr' => array( 'autocomplete' => 'street-address' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
						echo $field( 'adresszusatz', 'text', array( 'class' => 'is-wide', 'label' => __( 'Adresszusatz (optional)', 'sgnl-core' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
						echo $field( 'plz', 'text', array( 'req' => true, 'sektion' => true, 'class' => 'is-plz', 'attr' => array( 'inputmode' => 'numeric', 'autocomplete' => 'postal-code', 'maxlength' => '5' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
						echo $field( 'ort', 'text', array( 'req' => true, 'sektion' => true, 'attr' => array( 'autocomplete' => 'address-level2' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
						?>
					</div>
				</div>

				<div class="sgnl-kd__section" data-sgnl-kd-for="telefon">
					<h4><?php esc_html_e( 'Neue Telefonnummer', 'sgnl-core' ); ?></h4>
					<div class="sgnl-kd__grid">
						<?php
						echo $field( 'telefon', 'tel', array( 'attr' => array( 'autocomplete' => 'tel' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
						echo $field( 'mobil', 'tel', array( 'attr' => array( 'autocomplete' => 'tel' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
						?>
					</div>
					<p class="sgnl-kd__hint"><?php esc_html_e( 'Mindestens eine Nummer angeben.', 'sgnl-core' ); ?></p>
				</div>

				<div class="sgnl-kd__section" data-sgnl-kd-for="email">
					<h4><?php esc_html_e( 'Neue E-Mail-Adresse', 'sgnl-core' ); ?></h4>
					<?php echo $field( 'email_neu', 'email', array( 'req' => true, 'sektion' => true, 'attr' => array( 'autocomplete' => 'email' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				</div>

				<div class="sgnl-kd__section" data-sgnl-kd-for="sonstiges">
					<h4><?php esc_html_e( 'Sonstige Änderung', 'sgnl-core' ); ?></h4>
					<?php echo $field( 'nachricht', 'textarea', array( 'req' => true, 'sektion' => true, 'label' => __( 'Was ändert sich?', 'sgnl-core' ), 'hint' => __( 'z. B. neuer Name nach Heirat, zweite Telefonnummer für Notfälle', 'sgnl-core' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				</div>
			</fieldset>

			<fieldset class="sgnl-kd__card">
				<legend><span class="sgnl-kd__num">3</span><?php esc_html_e( 'Abschließen', 'sgnl-core' ); ?></legend>
				<div class="sgnl-kd__grid">
					<?php
					echo $field( 'gueltig_ab', 'date', array( 'label' => __( 'Gültig ab (optional)', 'sgnl-core' ), 'hint' => __( 'Leer lassen = ab sofort', 'sgnl-core' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
					echo $field( 'kontakt_email', 'email', array( 'label' => __( 'Deine E-Mail-Adresse', 'sgnl-core' ), 'hint' => __( 'Hierhin schicken wir den Bestätigungscode. Bei einer neuen E-Mail-Adresse oben kannst du das Feld leer lassen – der Code geht dann dorthin.', 'sgnl-core' ), 'attr' => array( 'autocomplete' => 'email' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
					echo $field( 'familie', 'textarea', array( 'class' => 'is-wide', 'label' => __( 'Gilt die Änderung auch für weitere Familienmitglieder? (optional)', 'sgnl-core' ), 'hint' => __( 'Vor- und Nachname, je eine Zeile', 'sgnl-core' ), 'attr' => array( 'rows' => '2' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
					?>
				</div>
				<p class="sgnl-kd__check<?php echo isset( $err['datenschutz'] ) ? ' has-error' : ''; ?>"><label><input type="checkbox" id="<?php echo esc_attr( $id( 'datenschutz' ) ); ?>" name="sgnl_kd[datenschutz]" value="1" required <?php checked( '1', $val( 'datenschutz' ) ); ?>> <span>
					<?php
					printf(
						/* translators: %s: Link Datenschutzerklärung */
						esc_html__( 'Ich bin einverstanden, dass meine Angaben zur Pflege der Mitgliedsdaten gespeichert und verarbeitet werden. Mehr dazu in der %s.', 'sgnl-core' ),
						'<a href="' . esc_url( $privacy ) . '" target="_blank" rel="noopener">' . esc_html__( 'Datenschutzerklärung', 'sgnl-core' ) . '</a>'
					);
					?>
				</span> <span class="sgnl-kd__req" aria-hidden="true">*</span></label><?php echo $msg( 'datenschutz' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></p>
				<p class="sgnl-kd__submit"><button type="submit"<?php echo $is_ssr ? ' disabled' : ''; ?>><?php esc_html_e( 'Weiter – Code anfordern', 'sgnl-core' ); ?></button> <span class="sgnl-kd__hint"><?php esc_html_e( '* Pflichtfeld', 'sgnl-core' ); ?></span></p>
			</fieldset>
		</form>
	</div>
	<?php
	return (string) ob_get_clean();
}

/* =========================================================================
 * Mails
 * ====================================================================== */

/**
 * Angaben als Text für Mails.
 *
 * @param array $d    Daten.
 * @return string
 */
function sgnl_kd_text( array $d ) {
	$out = '';
	foreach ( sgnl_kd_sections( $d ) as $sec ) {
		$out .= "\n" . ( function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $sec['title'] ) : strtoupper( $sec['title'] ) ) . "\n";
		foreach ( $sec['rows'] as $r ) {
			$out .= $r[0] . ': ' . str_replace( "\n", "\n    ", (string) $r[1] ) . "\n";
		}
	}
	return $out;
}

/** Empfänger der Meldungen beim Verein */
function sgnl_kd_recipients() {
	return array_values( array_filter( array_map( 'trim', explode( ',', (string) sgnl_kd_settings()['empfaenger'] ) ), 'is_email' ) );
}

/**
 * Angaben als Tabellen für HTML-Mails.
 *
 * @param array $d Daten.
 * @return string
 */
function sgnl_kd_html( array $d ) {
	$out = '';
	foreach ( sgnl_kd_sections( $d ) as $sec ) {
		$out .= sgnl_mail_table( $sec['title'], $sec['rows'] );
	}
	return $out;
}

/**
 * Nach der Bestätigung per Code: Hinweis an die hinterlegte Adresse, Formular an den Verein,
 * Bestätigung an die angegebene Adresse.
 *
 * @param int $id Meldung.
 */
function sgnl_kd_notify( $id ) {
	$s    = sgnl_kd_settings();
	$d    = sgnl_kd_data( $id );
	$club = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$name = trim( ( $d['vorname'] ?? '' ) . ' ' . ( $d['nachname'] ?? '' ) );
	$to   = sgnl_kd_recipients();
	$link = admin_url( 'post.php?post=' . (int) $id . '&action=edit' );

	// Zuerst die hinterlegte Adresse, damit das Ergebnis im Formular an den Verein steht.
	sgnl_kd_notify_stored( $id );
	$pr_rows  = sgnl_kd_pruefung_rows( $id );
	$pr_html  = $pr_rows ? sgnl_mail_table( __( 'Prüfung', 'sgnl-core' ), $pr_rows ) : '';
	$abs      = '<p style="margin:0 0 16px;">%s</p>';
	$pruefung = '';
	foreach ( $pr_rows as $r ) {
		$pruefung .= $r[0] . ': ' . $r[1] . "\n";
	}

	if ( $to ) {
		$subject = sprintf( /* translators: 1: Name, 2: Bereiche */ __( 'Datenänderung: %1$s (%2$s)', 'sgnl-core' ), $name, sgnl_kd_bereiche_text( $d ) );
		$headers = array();
		if ( is_email( $d['kontakt_email'] ?? '' ) ) {
			$wer       = 'eltern' === ( $d['wer'] ?? '' ) && ! empty( $d['melder_name'] ) ? $d['melder_name'] : $name;
			$headers[] = 'Reply-To: ' . str_replace( array( "\r", "\n", ',', '<', '>', '"' ), '', $wer ) . ' <' . $d['kontakt_email'] . '>';
		}
		$files = array();
		$html  = sprintf( $abs, esc_html( sprintf( /* translators: %s: Name */ __( 'Über das Formular „Kontaktdaten ändern“ auf der Website ist eine neue Meldung eingegangen (%s).', 'sgnl-core' ), $name ) ) );
		// Warnungen (Mitglied nicht gefunden, nicht geprüft …) gleich oben zeigen.
		if ( false !== strpos( $pruefung, 'ACHTUNG' ) ) {
			$html .= sgnl_mail_box( '<strong>' . esc_html__( 'Bitte vor dem Eintragen prüfen', 'sgnl-core' ) . '</strong><br>' . esc_html( end( $pr_rows )[1] ), 'warning' );
		}
		if ( 'voll' === $s['mail_inhalt'] ) {
			$body = sprintf( /* translators: %s: Name */ __( 'Über das Formular „Kontaktdaten ändern“ auf der Website ist eine neue Meldung eingegangen (%s).', 'sgnl-core' ), $name ) . "\n"
				. sgnl_kd_text( $d )
				. ( $pruefung ? "\nPRÜFUNG\n" . $pruefung : '' )
				. "\n" . __( 'Die vollständigen Angaben stehen im angehängten PDF und im Dashboard:', 'sgnl-core' ) . "\n" . $link . "\n";
			$html .= sgnl_kd_html( $d ) . $pr_html . sprintf( $abs, esc_html__( 'Das ausgefüllte Formular hängt als PDF an.', 'sgnl-core' ) );
			$pdf   = sgnl_kd_pdf( $id );
			$dir   = trailingslashit( get_temp_dir() ) . 'sgnl-kd-' . wp_generate_password( 12, false );
			if ( wp_mkdir_p( $dir ) ) {
				$file = $dir . '/' . sgnl_kd_pdf_name( $id );
				if ( false !== file_put_contents( $file, $pdf ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
					$files[] = $file;
				}
			}
		} else {
			$html .= sgnl_mail_table( '', array( array( __( 'Geändert', 'sgnl-core' ), sgnl_kd_bereiche_text( $d ) ) ) ) . $pr_html;
			$body  = sprintf( /* translators: %s: Name */ __( 'Über das Formular „Kontaktdaten ändern“ auf der Website ist eine neue Meldung eingegangen (%s).', 'sgnl-core' ), $name ) . "\n\n"
				. __( 'Geändert:', 'sgnl-core' ) . ' ' . sgnl_kd_bereiche_text( $d ) . "\n"
				. $pruefung . "\n"
				. __( 'Die Angaben stehen im Dashboard:', 'sgnl-core' ) . "\n" . $link . "\n";
		}
		$html .= sgnl_mail_button( __( 'Meldung im Dashboard öffnen', 'sgnl-core' ), $link );
		sgnl_mail_design( $to, $subject, sprintf( /* translators: %s: Name */ __( 'Datenänderung: %s', 'sgnl-core' ), $name ), $html, $body, $headers, $files );
		foreach ( $files as $f ) {
			wp_delete_file( $f );
			@rmdir( dirname( $f ) ); // phpcs:ignore
		}
	}

	if ( is_email( $d['kontakt_email'] ?? '' ) ) {
		$body = __( 'Hallo,', 'sgnl-core' ) . "\n\n"
			. sprintf( /* translators: %s: Verein */ __( 'vielen Dank – du hast deine Änderung der Mitgliedsdaten bei der %s bestätigt. Wir tragen sie so bald wie möglich ein.', 'sgnl-core' ), $club ) . "\n\n"
			. __( 'Das hast du uns gemeldet:', 'sgnl-core' ) . "\n"
			. sgnl_kd_text( $d )
			. "\n" . __( 'Stimmt etwas nicht? Dann antworte einfach auf diese E-Mail.', 'sgnl-core' ) . "\n\n"
			. __( 'Sportliche Grüße', 'sgnl-core' ) . "\n" . $club . "\n";
		$headers = array();
		if ( $to ) {
			$headers[] = 'Reply-To: ' . $to[0];
		}
		$html = sprintf( $abs, esc_html__( 'Hallo,', 'sgnl-core' ) )
			. sprintf( $abs, esc_html( sprintf( /* translators: %s: Verein */ __( 'vielen Dank – du hast deine Änderung der Mitgliedsdaten bei der %s bestätigt. Wir tragen sie so bald wie möglich ein.', 'sgnl-core' ), $club ) ) )
			. sprintf( $abs, '<strong>' . esc_html__( 'Das hast du uns gemeldet:', 'sgnl-core' ) . '</strong>' )
			. sgnl_kd_html( $d )
			. sgnl_mail_box( esc_html__( 'Stimmt etwas nicht? Dann antworte einfach auf diese E-Mail.', 'sgnl-core' ) )
			. sprintf( $abs, esc_html__( 'Sportliche Grüße', 'sgnl-core' ) . '<br>' . esc_html( $club ) );
		sgnl_mail_design( $d['kontakt_email'], sprintf( /* translators: %s: Verein */ __( 'Deine Datenänderung bei der %s', 'sgnl-core' ), $club ), __( 'Deine Änderung ist bestätigt', 'sgnl-core' ), $html, $body, $headers );
	}
}

/* =========================================================================
 * PDF „Änderung der Mitgliedsdaten“
 * ====================================================================== */

/**
 * Dateiname des PDFs.
 *
 * @param int $id Meldung.
 * @return string
 */
function sgnl_kd_pdf_name( $id ) {
	$d    = sgnl_kd_data( $id );
	$name = sanitize_file_name( remove_accents( ( $d['nachname'] ?? '' ) . '-' . ( $d['vorname'] ?? '' ) ) );
	return 'Datenaenderung-' . ( $name ? $name . '-' : '' ) . get_the_date( 'Y-m-d', $id ) . '.pdf';
}

/**
 * PDF einer Meldung.
 *
 * @param int $id Meldung.
 * @return string
 */
function sgnl_kd_pdf( $id ) {
	require_once SGNL_CORE_DIR . 'inc/class-events-pdf.php';
	require_once SGNL_CORE_DIR . 'inc/class-kontaktdaten-pdf.php';
	return SGNL_Kontaktdaten_PDF::meldung( (int) $id );
}

/* =========================================================================
 * Dashboard
 * ====================================================================== */

/* Zähler „neu“ am Menüpunkt */
add_action( 'admin_menu', function () {
	global $menu;
	if ( ! current_user_can( 'edit_sgnl_kontakte' ) || ! is_array( $menu ) ) {
		return;
	}
	$n = sgnl_kd_count_new();
	if ( ! $n ) {
		return;
	}
	foreach ( $menu as $i => $item ) {
		if ( 'edit.php?post_type=sgnl_kontakt' === ( $item[2] ?? '' ) ) {
			$menu[ $i ][0] .= ' <span class="awaiting-mod count-' . $n . '"><span class="pending-count">' . number_format_i18n( $n ) . '</span></span>'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
	}
}, 99 );

add_action( 'admin_menu', function () {
	add_submenu_page( 'edit.php?post_type=sgnl_kontakt', __( 'Einstellungen', 'sgnl-core' ), __( 'Einstellungen', 'sgnl-core' ), 'manage_options', 'sgnl-kontaktdaten', 'sgnl_kd_settings_page' );
} );

/* Liste */
add_filter( 'manage_sgnl_kontakt_posts_columns', function ( $cols ) {
	return array(
		'cb'             => $cols['cb'] ?? '',
		'title'          => __( 'Mitglied', 'sgnl-core' ),
		'sgnl_kd_was'    => __( 'Geändert', 'sgnl-core' ),
		'sgnl_kd_status' => __( 'Status', 'sgnl-core' ),
		'sgnl_kd_pdf'    => __( 'Formular', 'sgnl-core' ),
		'date'           => __( 'Eingang', 'sgnl-core' ),
	);
} );

add_action( 'manage_sgnl_kontakt_posts_custom_column', function ( $col, $id ) {
	$d = sgnl_kd_data( $id );
	if ( 'sgnl_kd_was' === $col ) {
		echo esc_html( sgnl_kd_bereiche_text( $d ) );
		if ( ! empty( $d['familie'] ) ) {
			echo '<br><span style="color:#646970">' . esc_html__( '+ Familienmitglieder', 'sgnl-core' ) . '</span>';
		}
	}
	if ( 'sgnl_kd_status' === $col ) {
		$done = 'erledigt' === get_post_meta( $id, '_sgnl_kd_status', true );
		$url  = wp_nonce_url( admin_url( 'admin-post.php?action=sgnl_kd_status&id=' . (int) $id . '&status=' . ( $done ? 'neu' : 'erledigt' ) ), 'sgnl_kd_status_' . $id );
		if ( $done ) {
			$t   = (int) get_post_meta( $id, '_sgnl_kd_erledigt', true );
			$von = (string) get_post_meta( $id, '_sgnl_kd_erledigt_von', true );
			printf( '<span style="color:#00a32a;font-weight:600">✔ %s</span><br><span style="color:#646970">%s</span><br><a href="%s">%s</a>', esc_html__( 'erledigt', 'sgnl-core' ), esc_html( trim( ( $t ? wp_date( 'd.m.Y', $t ) : '' ) . ( $von ? ' · ' . $von : '' ) ) ), esc_url( $url ), esc_html__( 'Wieder öffnen', 'sgnl-core' ) );
		} else {
			printf( '<span style="color:#d63638;font-weight:600">● %s</span><br><a href="%s">%s</a>', esc_html__( 'neu', 'sgnl-core' ), esc_url( $url ), esc_html__( 'Als erledigt markieren', 'sgnl-core' ) );
		}
	}
	if ( 'sgnl_kd_pdf' === $col ) {
		printf( '<a class="button button-small" href="%s">%s</a>', esc_url( sgnl_kd_pdf_url( $id ) ), esc_html__( 'PDF', 'sgnl-core' ) );
	}
}, 10, 2 );

/* Filter nach Status */
add_action( 'restrict_manage_posts', function ( $type ) {
	if ( 'sgnl_kontakt' !== $type ) {
		return;
	}
	$cur = sanitize_key( $_GET['sgnl_kd_status'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
	echo '<select name="sgnl_kd_status"><option value="">' . esc_html__( 'Alle Status', 'sgnl-core' ) . '</option>';
	foreach ( array( 'neu' => __( 'Neu', 'sgnl-core' ), 'erledigt' => __( 'Erledigt', 'sgnl-core' ) ) as $k => $n ) {
		echo '<option value="' . esc_attr( $k ) . '"' . selected( $cur, $k, false ) . '>' . esc_html( $n ) . '</option>';
	}
	echo '</select>';
} );

add_action( 'pre_get_posts', function ( $q ) {
	if ( ! is_admin() || ! $q->is_main_query() || 'sgnl_kontakt' !== $q->get( 'post_type' ) ) {
		return;
	}
	$st = sanitize_key( $_GET['sgnl_kd_status'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
	if ( in_array( $st, array( 'neu', 'erledigt' ), true ) ) {
		$q->set( 'meta_key', '_sgnl_kd_status' );
		$q->set( 'meta_value', $st );
	}
} );

/* Zeilen-Aktionen: kein „Ansehen“, keine Schnellbearbeitung */
add_filter( 'post_row_actions', function ( $actions, $post ) {
	if ( 'sgnl_kontakt' !== $post->post_type ) {
		return $actions;
	}
	unset( $actions['inline hide-if-no-js'], $actions['view'] );
	if ( isset( $actions['edit'] ) ) {
		$actions['edit'] = '<a href="' . esc_url( get_edit_post_link( $post->ID ) ) . '">' . esc_html__( 'Ansehen', 'sgnl-core' ) . '</a>';
	}
	return $actions;
}, 10, 2 );

add_filter( 'bulk_actions-edit-sgnl_kontakt', function ( $actions ) {
	unset( $actions['edit'] );
	return array_merge( array( 'sgnl_kd_erledigt' => __( 'Als erledigt markieren', 'sgnl-core' ) ), $actions );
} );

add_filter( 'handle_bulk_actions-edit-sgnl_kontakt', function ( $redirect, $action, $ids ) {
	if ( 'sgnl_kd_erledigt' !== $action ) {
		return $redirect;
	}
	foreach ( (array) $ids as $id ) {
		if ( current_user_can( 'edit_post', $id ) ) {
			sgnl_kd_set_status( (int) $id, 'erledigt' );
		}
	}
	return $redirect;
}, 10, 3 );

add_action( 'admin_post_sgnl_kd_status', function () {
	$id = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;
	check_admin_referer( 'sgnl_kd_status_' . $id );
	if ( ! $id || 'sgnl_kontakt' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
		wp_die( esc_html__( 'Keine Berechtigung.', 'sgnl-core' ) );
	}
	sgnl_kd_set_status( $id, 'erledigt' === ( $_GET['status'] ?? '' ) ? 'erledigt' : 'neu' );
	$back = wp_get_referer();
	wp_safe_redirect( $back ? $back : admin_url( 'edit.php?post_type=sgnl_kontakt' ) );
	exit;
} );

/**
 * Link zum PDF (nur für Berechtigte).
 *
 * @param int $id Meldung.
 * @return string
 */
function sgnl_kd_pdf_url( $id ) {
	return wp_nonce_url( admin_url( 'admin-post.php?action=sgnl_kd_pdf&id=' . (int) $id ), 'sgnl_kd_pdf_' . (int) $id );
}

add_action( 'admin_post_sgnl_kd_pdf', function () {
	$id = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;
	check_admin_referer( 'sgnl_kd_pdf_' . $id );
	if ( ! $id || 'sgnl_kontakt' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
		wp_die( esc_html__( 'Keine Berechtigung.', 'sgnl-core' ) );
	}
	$pdf = sgnl_kd_pdf( $id );
	nocache_headers();
	header( 'Content-Type: application/pdf' );
	header( 'Content-Disposition: inline; filename="' . sgnl_kd_pdf_name( $id ) . '"' );
	header( 'Content-Length: ' . strlen( $pdf ) );
	echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput
	exit;
} );

/* Ansicht einer Meldung: Angaben (nur lesen) + Bearbeitung (Status, Notiz) */
add_action( 'add_meta_boxes_sgnl_kontakt', function () {
	remove_meta_box( 'slugdiv', 'sgnl_kontakt', 'normal' );
	add_meta_box( 'sgnl-kd-angaben', __( 'Gemeldete Angaben', 'sgnl-core' ), 'sgnl_kd_box_angaben', 'sgnl_kontakt', 'normal', 'high' );
	add_meta_box( 'sgnl-kd-bearbeitung', __( 'Bearbeitung', 'sgnl-core' ), 'sgnl_kd_box_bearbeitung', 'sgnl_kontakt', 'side', 'high' );
} );

/**
 * Angaben als Tabelle.
 *
 * @param WP_Post $post Meldung.
 */
function sgnl_kd_box_angaben( $post ) {
	$d = sgnl_kd_data( $post->ID );
	if ( ! $d ) {
		echo '<p>' . esc_html__( 'Keine Angaben gespeichert.', 'sgnl-core' ) . '</p>';
		return;
	}
	echo '<p style="margin-top:0;color:#646970">' . esc_html( sprintf( /* translators: 1: Nummer, 2: Datum */ __( 'Meldung Nr. %1$d · eingegangen am %2$s Uhr über die Website', 'sgnl-core' ), $post->ID, get_the_date( 'd.m.Y, H:i', $post ) ) ) . '</p>';
	$secs = sgnl_kd_sections( $d );
	$pr   = sgnl_kd_pruefung_rows( $post->ID );
	if ( $pr ) {
		$secs[] = array( 'title' => __( 'Prüfung', 'sgnl-core' ), 'rows' => $pr );
	}
	foreach ( $secs as $sec ) {
		echo '<h3 style="margin:1.4em 0 .4em;font-size:14px">' . esc_html( $sec['title'] ) . '</h3><table class="widefat striped" style="max-width:760px"><tbody>';
		foreach ( $sec['rows'] as $r ) {
			$v = (string) $r[1];
			if ( is_email( $v ) ) {
				$v = '<a href="mailto:' . esc_attr( $v ) . '">' . esc_html( $v ) . '</a>';
			} else {
				$v = nl2br( esc_html( $v ) );
			}
			echo '<tr><th style="width:34%;font-weight:600">' . esc_html( $r[0] ) . '</th><td>' . $v . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</tbody></table>';
	}
}

/**
 * Status, Notiz und PDF.
 *
 * @param WP_Post $post Meldung.
 */
function sgnl_kd_box_bearbeitung( $post ) {
	wp_nonce_field( 'sgnl_kd_save', 'sgnl_kd_nonce' );
	$st   = get_post_meta( $post->ID, '_sgnl_kd_status', true );
	$t    = (int) get_post_meta( $post->ID, '_sgnl_kd_erledigt', true );
	$von  = (string) get_post_meta( $post->ID, '_sgnl_kd_erledigt_von', true );
	$tage = (int) sgnl_kd_settings()['loeschen_tage'];
	?>
	<p><label><input type="checkbox" name="sgnl_kd_erledigt" value="1" <?php checked( 'erledigt', $st ); ?>> <strong><?php esc_html_e( 'Erledigt – in die Mitgliederverwaltung übernommen', 'sgnl-core' ); ?></strong></label></p>
	<?php if ( 'erledigt' === $st && $t ) : ?>
		<p style="color:#646970"><?php echo esc_html( trim( sprintf( /* translators: %s: Datum */ __( 'am %s', 'sgnl-core' ), wp_date( 'd.m.Y, H:i', $t ) ) . ( $von ? ' · ' . $von : '' ) ) ); ?></p>
		<?php if ( $tage > 0 ) : ?>
			<p style="color:#646970"><?php echo esc_html( sprintf( /* translators: %s: Datum */ __( 'Wird am %s automatisch gelöscht.', 'sgnl-core' ), wp_date( 'd.m.Y', $t + $tage * DAY_IN_SECONDS ) ) ); ?></p>
		<?php endif; ?>
	<?php endif; ?>
	<p><label for="sgnl-kd-notiz"><strong><?php esc_html_e( 'Interne Notiz', 'sgnl-core' ); ?></strong></label>
		<textarea id="sgnl-kd-notiz" name="sgnl_kd_notiz" rows="4" style="width:100%"><?php echo esc_textarea( (string) get_post_meta( $post->ID, '_sgnl_kd_notiz', true ) ); ?></textarea></p>
	<p><a class="button" href="<?php echo esc_url( sgnl_kd_pdf_url( $post->ID ) ); ?>" target="_blank"><?php esc_html_e( 'Formular als PDF', 'sgnl-core' ); ?></a></p>
	<?php
}

add_action( 'save_post_sgnl_kontakt', function ( $post_id ) {
	if ( ! isset( $_POST['sgnl_kd_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sgnl_kd_nonce'] ) ), 'sgnl_kd_save' ) || ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}
	$was = get_post_meta( $post_id, '_sgnl_kd_status', true );
	$neu = ! empty( $_POST['sgnl_kd_erledigt'] ) ? 'erledigt' : 'neu';
	if ( $was !== $neu ) {
		sgnl_kd_set_status( $post_id, $neu );
	}
	update_post_meta( $post_id, '_sgnl_kd_notiz', sanitize_textarea_field( wp_unslash( $_POST['sgnl_kd_notiz'] ?? '' ) ) );
}, 10 );

/* Titel (Name des Mitglieds) nicht versehentlich ändern */
add_action( 'admin_head-post.php', function () {
	if ( 'sgnl_kontakt' !== get_post_type() ) {
		return;
	}
	echo '<style>#titlediv #title{background:#f6f7f7;pointer-events:none}#minor-publishing{display:none}</style>';
	echo '<script>document.addEventListener("DOMContentLoaded",function(){var t=document.getElementById("title");if(t){t.readOnly=true;}var b=document.getElementById("publish");if(b){b.value=' . wp_json_encode( __( 'Speichern', 'sgnl-core' ) ) . ';}});</script>';
} );

add_filter( 'post_updated_messages', function ( $m ) {
	$m['sgnl_kontakt'] = array_fill( 0, 11, __( 'Gespeichert.', 'sgnl-core' ) );
	$m['sgnl_kontakt'][0] = '';
	return $m;
} );

/* Einstellungen */
function sgnl_kd_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( isset( $_POST['sgnl_kd_settings'] ) && check_admin_referer( 'sgnl_kd_settings' ) ) {
		$in   = wp_unslash( $_POST['sgnl_kd_settings'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$mail = array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', (string) ( $in['empfaenger'] ?? '' ) ) ) ), 'is_email' );
		// Leeres Feld = gespeicherten Schlüssel behalten.
		$key = preg_replace( '/[^a-f0-9]/', '', strtolower( (string) ( $in['portal_schluessel'] ?? '' ) ) );
		$key = ! empty( $in['portal_trennen'] ) ? '' : ( $key ? $key : sgnl_kd_settings()['portal_schluessel'] );
		update_option( 'sgnl_kontaktdaten', array(
			'empfaenger'    => implode( ', ', $mail ),
			'mail_inhalt'   => 'hinweis' === ( $in['mail_inhalt'] ?? '' ) ? 'hinweis' : 'voll',
			'portal_schluessel' => $key,
			'loeschen_tage' => max( 0, min( 3650, (int) ( $in['loeschen_tage'] ?? 180 ) ) ),
			'bank_email'    => is_email( trim( (string) ( $in['bank_email'] ?? '' ) ) ) ? sanitize_email( trim( $in['bank_email'] ) ) : '',
			'intro'         => sanitize_textarea_field( $in['intro'] ?? '' ),
		) );
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Gespeichert.', 'sgnl-core' ) . '</p></div>';
		if ( '' !== sgnl_kd_portal_key() ) {
			$t = sgnl_kd_portal_request( array( 'aktion' => 'test' ) );
			if ( 200 === $t['code'] && ! empty( $t['data']['ok'] ) ) {
				echo '<div class="notice notice-success"><p>' . esc_html( sprintf( /* translators: %d: Anzahl */ __( 'Verbindung zum Anmeldeportal steht (%d Mitglieder in der Datenbank).', 'sgnl-core' ), (int) ( $t['data']['mitglieder'] ?? 0 ) ) ) . '</p></div>';
			} else {
				echo '<div class="notice notice-error"><p>' . esc_html( 403 === $t['code'] ? __( 'Das Anmeldeportal lehnt den Schlüssel ab. Bitte dort unter „Mitglieder“ einen neuen erzeugen und hier eintragen.', 'sgnl-core' ) : sprintf( /* translators: %d: Antwortcode */ __( 'Das Anmeldeportal antwortet nicht wie erwartet (Code %d).', 'sgnl-core' ), $t['code'] ) ) . '</p></div>';
			}
		}
	}
	if ( isset( $_POST['sgnl_kd_page'] ) && check_admin_referer( 'sgnl_kd_settings' ) ) {
		$pid = sgnl_kd_create_page();
		if ( $pid ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Die Seite wurde angelegt.', 'sgnl-core' ) . ' <a href="' . esc_url( get_permalink( $pid ) ) . '" target="_blank">' . esc_html__( 'Ansehen', 'sgnl-core' ) . '</a></p></div>';
		}
	}
	$s    = sgnl_kd_settings();
	$page = sgnl_kd_find_page();
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Kontaktdaten ändern – Einstellungen', 'sgnl-core' ); ?></h1>
		<form method="post">
			<?php wp_nonce_field( 'sgnl_kd_settings' ); ?>
			<table class="form-table" role="presentation"><tbody>
				<tr><th scope="row"><label for="sgnl-kd-to"><?php esc_html_e( 'Benachrichtigung an', 'sgnl-core' ); ?></label></th><td><input type="text" id="sgnl-kd-to" name="sgnl_kd_settings[empfaenger]" value="<?php echo esc_attr( $s['empfaenger'] ); ?>" class="large-text">
					<p class="description"><?php esc_html_e( 'Eine oder mehrere E-Mail-Adressen, mit Komma getrennt (z. B. Mitgliederverwaltung, Kassenwart). Leer = keine Mail, nur im Dashboard.', 'sgnl-core' ); ?></p></td></tr>
				<tr><th scope="row"><label for="sgnl-kd-bank"><?php esc_html_e( 'Bankverbindung an', 'sgnl-core' ); ?></label></th><td><input type="email" id="sgnl-kd-bank" name="sgnl_kd_settings[bank_email]" value="<?php echo esc_attr( $s['bank_email'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( sgnl_kd_bank_email() ); ?>">
					<p class="description"><?php esc_html_e( 'Neue Bankverbindungen gehen nicht über das Formular – es zeigt stattdessen diese Adresse an (z. B. Kassenwart). Leer = erster Empfänger oben.', 'sgnl-core' ); ?></p></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Inhalt der Mail', 'sgnl-core' ); ?></th><td>
					<label><input type="radio" name="sgnl_kd_settings[mail_inhalt]" value="voll" <?php checked( 'voll', $s['mail_inhalt'] ); ?>> <?php esc_html_e( 'Alle Angaben und das Formular als PDF im Anhang', 'sgnl-core' ); ?></label><br>
					<label><input type="radio" name="sgnl_kd_settings[mail_inhalt]" value="hinweis" <?php checked( 'hinweis', $s['mail_inhalt'] ); ?>> <?php esc_html_e( 'Nur ein Hinweis mit Link – die Angaben gibt es nur im Dashboard (datensparsam)', 'sgnl-core' ); ?></label></td></tr>
				<tr><th scope="row"><label for="sgnl-kd-portal"><?php esc_html_e( 'Schlüssel Anmeldeportal', 'sgnl-core' ); ?></label></th><td><input type="password" id="sgnl-kd-portal" name="sgnl_kd_settings[portal_schluessel]" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr( '' !== $s['portal_schluessel'] ? __( 'gespeichert – leer lassen zum Behalten', 'sgnl-core' ) : __( 'noch nicht eingerichtet', 'sgnl-core' ) ); ?>">
					<?php if ( '' !== $s['portal_schluessel'] ) : ?>
						<label><input type="checkbox" name="sgnl_kd_settings[portal_trennen]" value="1"> <?php esc_html_e( 'Verbindung trennen', 'sgnl-core' ); ?></label>
					<?php endif; ?>
					<p class="description"><?php esc_html_e( 'Damit findet die Website die in der Mitgliederdatenbank hinterlegte E-Mail-Adresse und schickt auch dorthin einen Hinweis. Den Schlüssel im Anmeldeportal unter Verwaltung → Mitglieder erzeugen. Beim Speichern wird die Verbindung geprüft.', 'sgnl-core' ); ?></p></td></tr>
				<tr><th scope="row"><label for="sgnl-kd-days"><?php esc_html_e( 'Automatisch löschen', 'sgnl-core' ); ?></label></th><td><input type="number" id="sgnl-kd-days" name="sgnl_kd_settings[loeschen_tage]" value="<?php echo esc_attr( (string) $s['loeschen_tage'] ); ?>" min="0" max="3650" class="small-text"> <?php esc_html_e( 'Tage nach „erledigt“', 'sgnl-core' ); ?>
					<p class="description"><?php esc_html_e( 'Erledigte Meldungen werden danach endgültig gelöscht (Datensparsamkeit). 0 = nie.', 'sgnl-core' ); ?></p></td></tr>
				<tr><th scope="row"><label for="sgnl-kd-intro"><?php esc_html_e( 'Text über dem Formular', 'sgnl-core' ); ?></label></th><td><textarea id="sgnl-kd-intro" name="sgnl_kd_settings[intro]" rows="3" class="large-text"><?php echo esc_textarea( $s['intro'] ); ?></textarea></td></tr>
			</tbody></table>
			<?php submit_button( __( 'Speichern', 'sgnl-core' ) ); ?>
		</form>
		<h2><?php esc_html_e( 'Seite mit dem Formular', 'sgnl-core' ); ?></h2>
		<?php if ( $page ) : ?>
			<p><?php esc_html_e( 'Das Formular steht auf der Seite', 'sgnl-core' ); ?> <a href="<?php echo esc_url( get_permalink( $page ) ); ?>" target="_blank"><?php echo esc_html( get_the_title( $page ) ); ?></a> (<?php echo esc_html( 'publish' === get_post_status( $page ) ? __( 'veröffentlicht', 'sgnl-core' ) : __( 'Entwurf', 'sgnl-core' ) ); ?>) · <a href="<?php echo esc_url( get_edit_post_link( $page ) ); ?>"><?php esc_html_e( 'Bearbeiten', 'sgnl-core' ); ?></a></p>
		<?php else : ?>
			<form method="post"><?php wp_nonce_field( 'sgnl_kd_settings' ); ?><p><?php esc_html_e( 'Noch keine Seite mit dem Block „Kontaktdaten ändern“. Mit einem Klick eine Seite „Kontaktdaten ändern“ anlegen (veröffentlicht, nicht im Menü) – oder den Block selbst auf einer Seite einfügen.', 'sgnl-core' ); ?></p><?php submit_button( __( 'Seite anlegen', 'sgnl-core' ), 'secondary', 'sgnl_kd_page', false ); ?></form>
		<?php endif; ?>
	</div>
	<?php
}

/** Seite mit dem Block (oder 0) */
function sgnl_kd_find_page() {
	global $wpdb;
	$id = $wpdb->get_var( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status IN ('publish','draft','private') AND ( post_content LIKE '%<!-- wp:sgnl/kontaktdaten%' OR post_content LIKE '%[sgnl_kontaktdaten%' ) ORDER BY post_status = 'publish' DESC, ID ASC LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	return (int) $id;
}

/** Seite „Kontaktdaten ändern“ anlegen (falls es noch keine gibt) */
function sgnl_kd_create_page() {
	$have = sgnl_kd_find_page();
	if ( $have ) {
		return $have;
	}
	$content = "<!-- wp:sgnl/kontaktdaten /-->";
	$id      = wp_insert_post( wp_slash( array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => __( 'Kontaktdaten ändern', 'sgnl-core' ),
		'post_name'    => 'kontaktdaten-aendern',
		'post_content' => $content,
	) ) );
	return is_wp_error( $id ) ? 0 : (int) $id;
}

/* Einmaliger Hinweis nach dem Update */
add_action( 'admin_notices', function () {
	if ( '1' === get_option( 'sgnl_kd_notice' ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	update_option( 'sgnl_kd_notice', '1' );
	if ( sgnl_kd_find_page() ) {
		return;
	}
	printf(
		'<div class="notice notice-info is-dismissible"><p>%s <a href="%s">%s</a></p></div>',
		esc_html__( 'Neu: Mitglieder können ihre Kontaktdaten online ändern. Seite anlegen und Empfänger der Meldungen einstellen:', 'sgnl-core' ),
		esc_url( admin_url( 'edit.php?post_type=sgnl_kontakt&page=sgnl-kontaktdaten' ) ),
		esc_html__( 'Datenänderungen → Einstellungen', 'sgnl-core' )
	);
} );

/* =========================================================================
 * Automatisch löschen (Datensparsamkeit)
 * ====================================================================== */

/**
 * Erledigte Meldungen nach Ablauf der Frist endgültig löschen.
 *
 * @param int $now Zeit (für Tests).
 * @return int Anzahl gelöschter Meldungen.
 */
function sgnl_kd_cleanup( $now = 0 ) {
	$tage = (int) sgnl_kd_settings()['loeschen_tage'];
	if ( $tage <= 0 ) {
		return 0;
	}
	$now  = $now ? (int) $now : time();
	$ids  = get_posts( array(
		'post_type'      => 'sgnl_kontakt',
		'post_status'    => 'any',
		'numberposts'    => 200,
		'fields'         => 'ids',
		'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery
			array( 'key' => '_sgnl_kd_status', 'value' => 'erledigt' ),
			array( 'key' => '_sgnl_kd_erledigt', 'value' => $now - $tage * DAY_IN_SECONDS, 'compare' => '<', 'type' => 'NUMERIC' ),
		),
	) );
	foreach ( $ids as $id ) {
		wp_delete_post( $id, true );
	}
	return count( $ids );
}

add_action( 'sgnl_kd_cleanup', 'sgnl_kd_cleanup' );
add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'sgnl_kd_cleanup' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'sgnl_kd_cleanup' );
	}
} );
register_deactivation_hook( SGNL_CORE_FILE, function () {
	wp_clear_scheduled_hook( 'sgnl_kd_cleanup' );
} );

/* Datenschutz-Werkzeuge von WordPress: Meldungen zu einer E-Mail-Adresse exportieren/löschen */
add_filter( 'wp_privacy_personal_data_exporters', function ( $ex ) {
	$ex['sgnl-kontaktdaten'] = array(
		'exporter_friendly_name' => __( 'Datenänderungen (SG Neptun)', 'sgnl-core' ),
		'callback'               => function ( $email ) {
			$items = array();
			foreach ( sgnl_kd_find_by_email( $email ) as $id ) {
				$data = array();
				foreach ( sgnl_kd_sections( sgnl_kd_data( $id ) ) as $sec ) {
					foreach ( $sec['rows'] as $r ) {
						$data[] = array( 'name' => $sec['title'] . ' – ' . $r[0], 'value' => $r[1] );
					}
				}
				$items[] = array( 'group_id' => 'sgnl-kontaktdaten', 'group_label' => __( 'Datenänderungen', 'sgnl-core' ), 'item_id' => 'sgnl-kd-' . $id, 'data' => $data );
			}
			return array( 'data' => $items, 'done' => true );
		},
	);
	return $ex;
} );
add_filter( 'wp_privacy_personal_data_erasers', function ( $er ) {
	$er['sgnl-kontaktdaten'] = array(
		'eraser_friendly_name' => __( 'Datenänderungen (SG Neptun)', 'sgnl-core' ),
		'callback'             => function ( $email ) {
			$ids = sgnl_kd_find_by_email( $email );
			foreach ( $ids as $id ) {
				wp_delete_post( $id, true );
			}
			return array( 'items_removed' => count( $ids ) > 0, 'items_retained' => false, 'messages' => array(), 'done' => true );
		},
	);
	return $er;
} );

/**
 * Meldungen zu einer E-Mail-Adresse.
 *
 * @param string $email E-Mail.
 * @return int[]
 */
function sgnl_kd_find_by_email( $email ) {
	$email = strtolower( trim( (string) $email ) );
	$out   = array();
	foreach ( get_posts( array( 'post_type' => 'sgnl_kontakt', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $id ) {
		$d = sgnl_kd_data( $id );
		if ( $email && ( strtolower( $d['kontakt_email'] ?? '' ) === $email || strtolower( $d['email_neu'] ?? '' ) === $email ) ) {
			$out[] = (int) $id;
		}
	}
	return $out;
}
