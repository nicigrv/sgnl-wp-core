<?php
/**
 * Kontaktdaten ändern – Bestätigung per Code und Abgleich mit der hinterlegten E-Mail-Adresse.
 *
 * Ablauf:
 * 1. Das Mitglied füllt das Formular aus und gibt seine E-Mail-Adresse an. Die Angaben werden nur
 *    vorgemerkt (höchstens 30 Minuten), an diese Adresse geht ein 6-stelliger Code.
 * 2. Erst mit dem richtigen Code wird die Meldung gespeichert (Dashboard → Datenänderungen).
 * 3. Danach gehen die Mails raus: Bestätigung an die angegebene Adresse, Hinweis an die in der
 *    Mitgliederdatenbank (Anmeldeportal) hinterlegte Adresse, Formular als PDF an die Mitgliederverwaltung.
 *
 * Wer den Code nicht eingibt, löst nichts aus: keine Meldung, keine Mail an den Verein.
 *
 * @package sgnl-core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SGNL_KD_CODE_MINUTEN  = 30; // So lange gilt eine vorgemerkte Änderung
const SGNL_KD_CODE_VERSUCHE = 5;  // Falsche Eingaben je Code
const SGNL_KD_CODE_MAILS    = 3;  // Codes je Meldung (erster + erneut senden)
const SGNL_KD_CODE_PAUSE    = 60; // Sekunden zwischen zwei Codes

/* =========================================================================
 * Vorgemerkte Änderung
 * ====================================================================== */

/**
 * Speicherschlüssel zu einer Vorgangskennung (die Kennung selbst wird nicht gespeichert).
 *
 * @param string $token Kennung aus der Adresse.
 * @return string '' bei ungültiger Kennung.
 */
function sgnl_kd_pending_key( $token ) {
	return is_string( $token ) && preg_match( '/^[a-f0-9]{32}$/', $token ) ? 'sgnl_kd_v_' . substr( hash( 'sha256', $token ), 0, 40 ) : '';
}

/**
 * Vorgemerkte Änderung lesen.
 *
 * @param string $token Kennung.
 * @return array|null
 */
function sgnl_kd_pending_get( $token ) {
	$key = sgnl_kd_pending_key( $token );
	$p   = $key ? get_transient( $key ) : false;
	return is_array( $p ) && (int) $p['bis'] > time() ? $p : null;
}

/**
 * Vorgemerkte Änderung schreiben (die Frist verlängert sich dabei nicht).
 *
 * @param string $token Kennung.
 * @param array  $p     Vorgang.
 */
function sgnl_kd_pending_set( $token, array $p ) {
	set_transient( sgnl_kd_pending_key( $token ), $p, max( 1, (int) $p['bis'] - time() ) );
}

/**
 * Prüfsumme eines Codes (gespeichert wird nie der Code selbst).
 *
 * @param string $token Kennung.
 * @param string $code  Code.
 * @return string
 */
function sgnl_kd_code_hash( $token, $code ) {
	return hash_hmac( 'sha256', $token . '|' . $code, wp_salt( 'auth' ) );
}

/**
 * E-Mail-Adresse verkürzt anzeigen (m•••@example.org).
 *
 * @param string $email E-Mail.
 * @return string
 */
function sgnl_kd_mask( $email ) {
	$at = strrpos( (string) $email, '@' );
	return $at ? substr( $email, 0, 1 ) . '•••' . substr( $email, $at ) : '';
}

/**
 * Zähler je Stunde (Anschluss oder E-Mail-Adresse) erhöhen.
 *
 * @param string $art  rate|mail.
 * @param string $wert Kennung.
 */
function sgnl_kd_rate_add( $art, $wert ) {
	$key = 'sgnl_kd_' . $art . '_' . md5( strtolower( (string) $wert ) );
	set_transient( $key, (int) get_transient( $key ) + 1, HOUR_IN_SECONDS );
}

/**
 * Geprüfte Angaben vormerken und den Code verschicken.
 *
 * @param array  $d  Geprüfte Daten.
 * @param string $ip Anschluss.
 * @return array { token: string, error: string }
 */
function sgnl_kd_start( array $d, $ip ) {
	// Niemand soll über das Formular fremde Postfächer mit Codes füllen können.
	if ( (int) get_transient( 'sgnl_kd_mail_' . md5( strtolower( $d['kontakt_email'] ) ) ) >= (int) apply_filters( 'sgnl_kd_mail_limit', 6 ) ) {
		return array( 'token' => '', 'error' => __( 'An diese E-Mail-Adresse wurden gerade schon mehrere Codes geschickt. Bitte in einer Stunde noch einmal versuchen.', 'sgnl-core' ) );
	}
	sgnl_kd_rate_add( 'rate', $ip );
	$token = bin2hex( random_bytes( 16 ) );
	$p     = array(
		'data'     => $d,
		'bis'      => time() + SGNL_KD_CODE_MINUTEN * MINUTE_IN_SECONDS,
		'mails'    => 0,
		'versuche' => 0,
		'gesendet' => 0,
		'code'     => '',
	);
	if ( ! sgnl_kd_send_code( $token, $p ) ) {
		delete_transient( sgnl_kd_pending_key( $token ) );
		return array( 'token' => '', 'error' => __( 'Der Bestätigungscode konnte gerade nicht verschickt werden. Bitte später noch einmal versuchen.', 'sgnl-core' ) );
	}
	return array( 'token' => $token, 'error' => '' );
}

/**
 * Neuen Code erzeugen, vormerken und verschicken. Ein früherer Code gilt danach nicht mehr.
 *
 * @param string $token Kennung.
 * @param array  $p     Vorgang.
 * @return bool
 */
function sgnl_kd_send_code( $token, array $p ) {
	$code          = (string) apply_filters( 'sgnl_kd_code', str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT ) );
	$p['code']     = sgnl_kd_code_hash( $token, $code );
	$p['versuche'] = 0;
	$p['gesendet'] = time();
	++$p['mails'];
	sgnl_kd_pending_set( $token, $p );
	$to  = $p['data']['kontakt_email'];
	$bis = $p['bis'];
	sgnl_kd_rate_add( 'mail', $to );

	$club = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	// Bewusst ohne die eingegebenen Angaben: Die Adresse ist noch nicht bestätigt.
	$body = __( 'Hallo,', 'sgnl-core' ) . "\n\n"
		. sprintf( /* translators: %s: Verein */ __( 'mit dieser E-Mail-Adresse wurde auf der Website der %s eine Änderung von Mitgliedsdaten eingetragen. Dein Bestätigungscode lautet:', 'sgnl-core' ), $club ) . "\n\n"
		. '    ' . $code . "\n\n"
		. sprintf( /* translators: %s: Uhrzeit */ __( 'Bitte gib ihn auf der Website ein, solange die Seite noch offen ist (gültig bis %s Uhr). Erst danach wird die Änderung weitergegeben.', 'sgnl-core' ), wp_date( 'H:i', $p['bis'] ) ) . "\n\n"
		. __( 'Du hast nichts eingetragen? Dann kannst du diese E-Mail ignorieren – ohne den Code passiert nichts. Gib den Code bitte an niemanden weiter.', 'sgnl-core' ) . "\n\n"
		. __( 'Sportliche Grüße', 'sgnl-core' ) . "\n" . $club . "\n";
	$p    = '<p style="margin:0 0 16px;">%s</p>';
	$html = sprintf( $p, esc_html__( 'Hallo,', 'sgnl-core' ) )
		. sprintf( $p, esc_html( sprintf( /* translators: %s: Verein */ __( 'mit dieser E-Mail-Adresse wurde auf der Website der %s eine Änderung von Mitgliedsdaten eingetragen. Dein Bestätigungscode lautet:', 'sgnl-core' ), $club ) ) )
		. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:22px 0;"><tr><td align="center" bgcolor="#EEF5FA" style="background:#EEF5FA;border:1px solid #DCE6F0;border-radius:14px;padding:20px 12px;font-size:34px;line-height:1.2;font-weight:700;letter-spacing:8px;color:#0B2A5B;">' . esc_html( $code ) . '</td></tr></table>'
		. sprintf( $p, esc_html( sprintf( /* translators: %s: Uhrzeit */ __( 'Bitte gib ihn auf der Website ein, solange die Seite noch offen ist (gültig bis %s Uhr). Erst danach wird die Änderung weitergegeben.', 'sgnl-core' ), wp_date( 'H:i', $bis ) ) ) )
		. sgnl_mail_box( esc_html__( 'Du hast nichts eingetragen? Dann kannst du diese E-Mail ignorieren – ohne den Code passiert nichts. Gib den Code bitte an niemanden weiter.', 'sgnl-core' ) )
		. sprintf( $p, esc_html__( 'Sportliche Grüße', 'sgnl-core' ) . '<br>' . esc_html( $club ) );
	return sgnl_mail_design( $to, sprintf( /* translators: %s: Verein */ __( 'Dein Bestätigungscode – %s', 'sgnl-core' ), $club ), __( 'Dein Bestätigungscode', 'sgnl-core' ), $html, $body );
}

/**
 * Code erneut senden.
 *
 * @param string $token Kennung.
 * @return array { ok: bool, status: string, error: string }
 */
function sgnl_kd_resend( $token ) {
	$p = sgnl_kd_pending_get( $token );
	if ( ! $p ) {
		return array( 'ok' => false, 'status' => 'abgelaufen', 'error' => '' );
	}
	if ( $p['mails'] >= SGNL_KD_CODE_MAILS ) {
		return array( 'ok' => false, 'status' => 'offen', 'error' => __( 'Es wurden schon mehrere Codes verschickt. Bitte schau auch im Spam-Ordner nach oder beginne neu.', 'sgnl-core' ) );
	}
	if ( time() - $p['gesendet'] < SGNL_KD_CODE_PAUSE ) {
		return array( 'ok' => false, 'status' => 'offen', 'error' => __( 'Der letzte Code ist gerade erst unterwegs. Bitte warte eine Minute, bevor du einen neuen anforderst.', 'sgnl-core' ) );
	}
	if ( ! sgnl_kd_send_code( $token, $p ) ) {
		return array( 'ok' => false, 'status' => 'offen', 'error' => __( 'Der Bestätigungscode konnte gerade nicht verschickt werden. Bitte später noch einmal versuchen.', 'sgnl-core' ) );
	}
	return array( 'ok' => true, 'status' => 'offen', 'error' => '' );
}

/**
 * Code prüfen. Stimmt er, wird die Meldung gespeichert und alle Mails gehen raus.
 *
 * @param string $token Kennung.
 * @param string $code  Eingabe.
 * @return array { ok: bool, id: int, status: string, error: string }
 */
function sgnl_kd_verify( $token, $code ) {
	$out = array( 'ok' => false, 'id' => 0, 'status' => 'offen', 'error' => '' );
	$p   = sgnl_kd_pending_get( $token );
	if ( ! $p ) {
		$out['status'] = 'abgelaufen';
		return $out;
	}
	if ( $p['versuche'] >= SGNL_KD_CODE_VERSUCHE ) {
		$out['error'] = __( 'Zu viele falsche Eingaben. Bitte fordere einen neuen Code an.', 'sgnl-core' );
		return $out;
	}
	$code = preg_replace( '/\D+/', '', (string) $code );
	if ( 6 !== strlen( $code ) ) {
		$out['error'] = __( 'Bitte den 6-stelligen Code aus der E-Mail eingeben.', 'sgnl-core' );
		return $out;
	}
	if ( ! hash_equals( $p['code'], sgnl_kd_code_hash( $token, $code ) ) ) {
		++$p['versuche'];
		sgnl_kd_pending_set( $token, $p );
		$rest         = SGNL_KD_CODE_VERSUCHE - $p['versuche'];
		$out['error'] = $rest > 0
			? sprintf( /* translators: %d: Anzahl */ _n( 'Der Code stimmt nicht. Du hast noch %d Versuch.', 'Der Code stimmt nicht. Du hast noch %d Versuche.', $rest, 'sgnl-core' ), $rest )
			: __( 'Zu viele falsche Eingaben. Bitte fordere einen neuen Code an.', 'sgnl-core' );
		return $out;
	}
	// Löschen gelingt nur einmal – ein Doppelklick erzeugt keine zweite Meldung.
	if ( ! delete_transient( sgnl_kd_pending_key( $token ) ) ) {
		$out['status'] = 'abgelaufen';
		return $out;
	}
	$id = sgnl_kd_save( $p['data'] );
	if ( ! $id ) {
		sgnl_kd_pending_set( $token, $p );
		$out['error'] = __( 'Die Meldung konnte gerade nicht gespeichert werden. Bitte später noch einmal versuchen.', 'sgnl-core' );
		return $out;
	}
	update_post_meta( $id, '_sgnl_kd_pruefung', array( 'email' => $p['data']['kontakt_email'], 'zeit' => time(), 'db' => '', 'an' => array() ) );
	sgnl_kd_notify( $id );
	return array( 'ok' => true, 'id' => $id, 'status' => 'fertig', 'error' => '' );
}

/* =========================================================================
 * Hinterlegte E-Mail-Adresse (Mitgliederdatenbank im Anmeldeportal)
 * ====================================================================== */

/** Schlüssel für die Abfrage im Portal (Einstellung oder Konstante SGNL_PORTAL_SCHLUESSEL) */
function sgnl_kd_portal_key() {
	return defined( 'SGNL_PORTAL_SCHLUESSEL' ) ? (string) SGNL_PORTAL_SCHLUESSEL : (string) sgnl_kd_settings()['portal_schluessel'];
}

/**
 * Anfrage an das Portal.
 *
 * @param array $felder Felder.
 * @return array { code: int, data: array }
 */
function sgnl_kd_portal_request( array $felder ) {
	$r = wp_remote_post( sgnl_portal_url() . '/api_mitglied_mail', array(
		'timeout'     => 8,
		'redirection' => 0,
		// Strato reicht den Authorization-Header nicht immer durch, deshalb steht der Schlüssel im Inhalt.
		'body'        => array_merge( $felder, array( 'schluessel' => sgnl_kd_portal_key() ) ),
	) );
	$data = is_wp_error( $r ) ? null : json_decode( (string) wp_remote_retrieve_body( $r ), true );
	return array( 'code' => is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r ), 'data' => is_array( $data ) ? $data : array() );
}

/**
 * Hinterlegte Adressen eines Mitglieds suchen.
 *
 * @param array $d Daten der Meldung.
 * @return array { status: gefunden|nicht_gefunden|keine_mail|nicht_eingerichtet|fehler, emails: string[] }
 */
function sgnl_kd_portal_lookup( array $d ) {
	if ( '' === sgnl_kd_portal_key() ) {
		return array( 'status' => 'nicht_eingerichtet', 'emails' => array() );
	}
	$r = sgnl_kd_portal_request( array(
		'vorname'         => $d['vorname'] ?? '',
		'nachname'        => $d['nachname'] ?? '',
		'geburtsdatum'    => $d['geburtsdatum'] ?? '',
		'mitgliedsnummer' => $d['mitgliedsnummer'] ?? '',
	) );
	if ( 200 !== $r['code'] || ! isset( $r['data']['gefunden'] ) ) {
		return array( 'status' => 'fehler', 'emails' => array() );
	}
	if ( ! $r['data']['gefunden'] ) {
		return array( 'status' => 'nicht_gefunden', 'emails' => array() );
	}
	$mails = array();
	foreach ( (array) ( $r['data']['emails'] ?? array() ) as $m ) {
		$m = is_string( $m ) ? strtolower( trim( $m ) ) : '';
		if ( is_email( $m ) ) {
			$mails[ $m ] = $m;
		}
	}
	return array( 'status' => $mails ? 'gefunden' : 'keine_mail', 'emails' => array_values( $mails ) );
}

/**
 * Hinweis an die hinterlegte Adresse schicken und das Ergebnis zur Meldung merken.
 *
 * Der Hinweis nennt nur, WAS geändert wurde, nicht die neuen Angaben: Die hinterlegte Adresse kann
 * veraltet sein oder jemand anderem gehören (z. B. getrennt lebender Elternteil).
 *
 * @param int $id Meldung.
 */
function sgnl_kd_notify_stored( $id ) {
	$pr = get_post_meta( $id, '_sgnl_kd_pruefung', true );
	if ( ! is_array( $pr ) ) {
		return;
	}
	$d    = sgnl_kd_data( $id );
	$res  = sgnl_kd_portal_lookup( $d );
	$own  = strtolower( (string) ( $d['kontakt_email'] ?? '' ) );
	$to   = array_values( array_diff( $res['emails'], array( $own ) ) );
	$pr['db']     = 'gefunden' === $res['status'] && in_array( $own, $res['emails'], true ) ? 'gleich' : $res['status'];
	$pr['an']     = array();
	$pr['fehler'] = array();

	$club  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$name  = trim( ( $d['vorname'] ?? '' ) . ' ' . ( $d['nachname'] ?? '' ) );
	$reply = sgnl_kd_recipients();
	$body  = __( 'Hallo,', 'sgnl-core' ) . "\n\n"
		. sprintf( /* translators: 1: Verein, 2: Name, 3: Bereiche, 4: Datum */ __( 'auf der Website der %1$s wurde am %4$s Uhr eine Änderung der Mitgliedsdaten von %2$s eingetragen und bestätigt. Geändert: %3$s.', 'sgnl-core' ), $club, $name, sgnl_kd_bereiche_text( $d ), wp_date( 'd.m.Y, H:i', (int) $pr['zeit'] ) ) . "\n\n"
		. __( 'Du bekommst diese E-Mail, weil deine Adresse bei uns für dieses Mitglied hinterlegt ist. Aus Datenschutzgründen stehen die neuen Angaben nicht in dieser E-Mail.', 'sgnl-core' ) . "\n\n"
		. __( 'Ist das in Ordnung, musst du nichts tun. Weißt du nichts von der Änderung, antworte bitte möglichst bald auf diese E-Mail.', 'sgnl-core' ) . "\n\n"
		. __( 'Sportliche Grüße', 'sgnl-core' ) . "\n" . $club . "\n";
	$abs  = '<p style="margin:0 0 16px;">%s</p>';
	$html = sprintf( $abs, esc_html__( 'Hallo,', 'sgnl-core' ) )
		. sprintf( $abs, esc_html( sprintf( /* translators: %s: Verein */ __( 'auf der Website der %s wurde eine Änderung von Mitgliedsdaten eingetragen und bestätigt:', 'sgnl-core' ), $club ) ) )
		. sgnl_mail_table( '', array(
			array( __( 'Mitglied', 'sgnl-core' ), $name ),
			array( __( 'Geändert', 'sgnl-core' ), sgnl_kd_bereiche_text( $d ) ),
			array( __( 'Eingetragen am', 'sgnl-core' ), wp_date( 'd.m.Y, H:i', (int) $pr['zeit'] ) . ' Uhr' ),
		) )
		. sprintf( $abs, esc_html__( 'Du bekommst diese E-Mail, weil deine Adresse bei uns für dieses Mitglied hinterlegt ist. Aus Datenschutzgründen stehen die neuen Angaben nicht in dieser E-Mail.', 'sgnl-core' ) )
		. sgnl_mail_box( esc_html__( 'Ist das in Ordnung, musst du nichts tun. Weißt du nichts von der Änderung, antworte bitte möglichst bald auf diese E-Mail.', 'sgnl-core' ), 'warning' )
		. sprintf( $abs, esc_html__( 'Sportliche Grüße', 'sgnl-core' ) . '<br>' . esc_html( $club ) );
	foreach ( $to as $m ) {
		$ok = sgnl_mail_design( $m, sprintf( /* translators: %s: Verein */ __( 'Änderung deiner Mitgliedsdaten bei der %s', 'sgnl-core' ), $club ), __( 'Änderung deiner Mitgliedsdaten', 'sgnl-core' ), $html, $body, $reply ? array( 'Reply-To: ' . $reply[0] ) : array() );
		$pr[ $ok ? 'an' : 'fehler' ][] = sgnl_kd_mask( $m );
	}
	update_post_meta( $id, '_sgnl_kd_pruefung', $pr );
}

/**
 * Ergebnis der Prüfung – nur für den Verein (Mail, PDF, Dashboard), nie für die meldende Person.
 *
 * @param int $id Meldung.
 * @return array[] [ [ label, value ], … ] (leer bei Meldungen aus früheren Versionen)
 */
function sgnl_kd_pruefung_rows( $id ) {
	$pr = get_post_meta( (int) $id, '_sgnl_kd_pruefung', true );
	if ( ! is_array( $pr ) ) {
		return array();
	}
	$texte = array(
		'gleich'             => __( 'stimmt mit der bestätigten Adresse überein', 'sgnl-core' ),
		'gefunden'           => __( 'weicht von der bestätigten Adresse ab', 'sgnl-core' ),
		'nicht_gefunden'     => __( 'ACHTUNG: Kein passendes Mitglied gefunden (Name und Geburtsdatum) – bitte vor dem Eintragen prüfen', 'sgnl-core' ),
		'keine_mail'         => __( 'ACHTUNG: Für das Mitglied ist keine E-Mail-Adresse hinterlegt – bitte vor dem Eintragen prüfen', 'sgnl-core' ),
		'nicht_eingerichtet' => __( 'ACHTUNG: nicht geprüft (Verbindung zum Anmeldeportal ist nicht eingerichtet)', 'sgnl-core' ),
		'fehler'             => __( 'ACHTUNG: nicht geprüft (Anmeldeportal war nicht erreichbar) – bitte vor dem Eintragen prüfen', 'sgnl-core' ),
	);
	$db = $texte[ $pr['db'] ?? '' ] ?? '';
	if ( ! empty( $pr['an'] ) ) {
		$db .= ' · ' . sprintf( /* translators: %s: Adressen */ __( 'Hinweis geschickt an %s', 'sgnl-core' ), implode( ', ', $pr['an'] ) );
	}
	if ( ! empty( $pr['fehler'] ) ) {
		$db .= ' · ' . sprintf( /* translators: %s: Adressen */ __( 'ACHTUNG: Hinweis an %s konnte nicht verschickt werden', 'sgnl-core' ), implode( ', ', $pr['fehler'] ) );
	}
	return array(
		array( __( 'Bestätigt per Code', 'sgnl-core' ), sprintf( /* translators: 1: E-Mail, 2: Datum */ __( '%1$s am %2$s Uhr', 'sgnl-core' ), $pr['email'] ?? '', wp_date( 'd.m.Y, H:i', (int) ( $pr['zeit'] ?? 0 ) ) ) ),
		array( __( 'Hinterlegte E-Mail', 'sgnl-core' ), $db ),
	);
}

/* =========================================================================
 * Seite „Code eingeben“
 * ====================================================================== */

/**
 * Formular für den Code (oder Hinweis, dass der Vorgang abgelaufen ist).
 *
 * @param string $token Kennung.
 * @param string $align Zusätzliche Klasse.
 * @return string
 */
function sgnl_kd_render_code( $token, $align = '' ) {
	$p     = sgnl_kd_pending_get( $token );
	$state = $GLOBALS['sgnl_kd_code_state'] ?? array( 'error' => '' );
	$neu   = remove_query_arg( array( 'kontaktdaten', 'vorgang', 'erneut' ) );
	$open  = '<div id="kontaktdaten" class="sgnl-kd' . esc_attr( $align ) . '"><div class="sgnl-kd__done sgnl-kd__code" tabindex="-1">';
	if ( ! $p ) {
		return $open . '<h3>' . esc_html__( 'Dieser Vorgang ist abgelaufen.', 'sgnl-core' ) . '</h3><p>'
			. esc_html( sprintf( /* translators: %d: Minuten */ __( 'Der Code gilt %d Minuten und nur einmal. Falls du ihn noch nicht eingegeben hattest, wurde nichts geändert – bitte trag die Änderung noch einmal ein.', 'sgnl-core' ), SGNL_KD_CODE_MINUTEN ) )
			. '</p><p><a href="' . esc_url( $neu ) . '#kontaktdaten">' . esc_html__( 'Änderung neu eintragen', 'sgnl-core' ) . '</a></p></div></div>';
	}
	$action = add_query_arg( array( 'kontaktdaten' => 'code', 'vorgang' => $token ), $neu ) . '#kontaktdaten';
	$err    = (string) $state['error'];
	ob_start();
	echo $open; // phpcs:ignore WordPress.Security.EscapeOutput
	?>
		<h3><?php esc_html_e( 'Fast geschafft – bitte bestätige deine E-Mail-Adresse.', 'sgnl-core' ); ?></h3>
		<p><?php echo esc_html( sprintf( /* translators: 1: E-Mail, 2: Uhrzeit */ __( 'Wir haben einen 6-stelligen Code an %1$s geschickt. Er gilt bis %2$s Uhr. Erst wenn du ihn hier eingibst, geht deine Änderung an die Mitgliederverwaltung.', 'sgnl-core' ), sgnl_kd_mask( $p['data']['kontakt_email'] ), wp_date( 'H:i', $p['bis'] ) ) ); ?></p>
		<?php if ( '' === $err && ! empty( $_GET['erneut'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
			<p class="sgnl-kd__info" role="status"><?php esc_html_e( 'Ein neuer Code ist unterwegs. Der vorherige gilt nicht mehr.', 'sgnl-core' ); ?></p>
		<?php endif; ?>
		<form class="sgnl-kd__codeform" method="post" action="<?php echo esc_url( $action ); ?>">
			<input type="hidden" name="sgnl_kd_code[vorgang]" value="<?php echo esc_attr( $token ); ?>">
			<label for="sgnl-kd-code"><?php esc_html_e( 'Bestätigungscode', 'sgnl-core' ); ?></label>
			<input type="text" id="sgnl-kd-code" name="sgnl_kd_code[code]" inputmode="numeric" autocomplete="one-time-code" maxlength="10" required autofocus<?php echo '' !== $err ? ' aria-invalid="true" aria-describedby="sgnl-kd-code-err"' : ''; ?>>
			<?php if ( '' !== $err ) : ?>
				<span class="sgnl-kd__err" id="sgnl-kd-code-err" role="alert"><?php echo esc_html( $err ); ?></span>
			<?php endif; ?>
			<p class="sgnl-kd__submit"><button type="submit"><?php esc_html_e( 'Änderung bestätigen', 'sgnl-core' ); ?></button></p>
		</form>
		<form class="sgnl-kd__resend" method="post" action="<?php echo esc_url( $action ); ?>">
			<input type="hidden" name="sgnl_kd_code[vorgang]" value="<?php echo esc_attr( $token ); ?>">
			<input type="hidden" name="sgnl_kd_code[erneut]" value="1">
			<p><?php esc_html_e( 'Kein Code angekommen? Schau auch im Spam-Ordner nach.', 'sgnl-core' ); ?>
			<button type="submit"><?php esc_html_e( 'Code erneut senden', 'sgnl-core' ); ?></button> · <a href="<?php echo esc_url( $neu ); ?>#kontaktdaten"><?php esc_html_e( 'Neu beginnen', 'sgnl-core' ); ?></a></p>
		</form>
	</div></div>
	<?php
	return (string) ob_get_clean();
}

/* Code absenden bzw. erneut anfordern */
add_action( 'template_redirect', function () {
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || empty( $_POST['sgnl_kd_code'] ) || ! is_array( $_POST['sgnl_kd_code'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		return;
	}
	$in    = wp_unslash( $_POST['sgnl_kd_code'] ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
	$token = is_string( $in['vorgang'] ?? null ) ? $in['vorgang'] : '';
	$url   = get_permalink() ? get_permalink() : home_url( '/' );
	nocache_headers();
	if ( ! empty( $in['erneut'] ) ) {
		$res  = sgnl_kd_resend( $token );
		$args = array( 'kontaktdaten' => 'code', 'vorgang' => rawurlencode( $token ), 'erneut' => 1 );
	} else {
		$res  = sgnl_kd_verify( $token, is_scalar( $in['code'] ?? null ) ? (string) $in['code'] : '' );
		$args = array( 'kontaktdaten' => 'gesendet' );
	}
	if ( $res['ok'] ) {
		wp_safe_redirect( add_query_arg( $args, $url ) . '#kontaktdaten', 303 );
		exit;
	}
	$GLOBALS['sgnl_kd_code_state'] = $res;
} );

/* Die Vorgangskennung nicht an andere Seiten weitergeben */
add_action( 'send_headers', function () {
	if ( isset( $_GET['vorgang'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		header( 'Referrer-Policy: same-origin' );
		nocache_headers();
	}
} );
