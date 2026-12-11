<?php
/**
 * Verknüpfung Terminplan ↔ Anmeldeportal (sgnl-portal.de).
 *
 * Optional kann ein Termin mit einem Event/Kurs im Anmeldeportal verknüpft werden (Feld „Anmeldung“,
 * Link oder Event-Nummer). Dann bekommt der Termin automatisch einen Knopf „Zur Anmeldung“.
 * Der Status kommt aus dem Portal (api_event?id=…, 10 Minuten zwischengespeichert):
 * offen → „Zur Anmeldung“, bald → „Anmeldung ab …“, Warteliste → „Warteliste“,
 * ausgebucht → Hinweis ohne Link, Anmeldeschluss vorbei oder Event nicht freigeschaltet → kein Knopf.
 * Ist das Portal nicht erreichbar, erscheint einfach „Zur Anmeldung“.
 *
 * @package sgnl-core
 */

defined( 'ABSPATH' ) || exit;

/** Adresse des Anmeldeportals (Filter „sgnl_portal_url“). */
function sgnl_portal_url() {
	return untrailingslashit( (string) apply_filters( 'sgnl_portal_url', 'https://sgnl-portal.de' ) );
}

/**
 * Eingabe im Feld „Anmeldung“ vereinheitlichen: Event-Nummer → Portal-Link, sonst http(s)-Link.
 *
 * @param string $v Eingabe.
 * @return string
 */
function sgnl_anmeldung_normalisieren( $v ) {
	$v = trim( (string) $v );
	if ( '' === $v ) {
		return '';
	}
	if ( preg_match( '/^#?(\d{1,7})$/', $v, $m ) ) {
		return sgnl_portal_url() . '/event?id=' . (int) $m[1];
	}
	if ( ! preg_match( '#^https?://#i', $v ) ) {
		$v = 'https://' . ltrim( $v, '/' );
	}
	$url = esc_url_raw( $v, array( 'http', 'https' ) );
	// Portal-Links einheitlich als kurze Adresse (event.php → event)
	$id = sgnl_portal_event_id( $url );
	return $id ? sgnl_portal_url() . '/event?id=' . $id : $url;
}

/**
 * Event-Nummer, wenn der Link ins Anmeldeportal zeigt, sonst 0.
 *
 * @param string $url Link.
 * @return int
 */
function sgnl_portal_event_id( $url ) {
	$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	$portal = strtolower( (string) wp_parse_url( sgnl_portal_url(), PHP_URL_HOST ) );
	if ( '' === $host || preg_replace( '/^www\./', '', $host ) !== preg_replace( '/^www\./', '', $portal ) ) {
		return 0;
	}
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( ! preg_match( '#/event(\.php)?/?$#', $path ) ) {
		return 0;
	}
	parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
	return isset( $q['id'] ) ? max( 0, (int) $q['id'] ) : 0;
}

/**
 * Status eines Portal-Events (zwischengespeichert).
 *
 * @param int $id Event-Nummer.
 * @return array|null  Daten aus dem Portal, array( 'status' => 'nicht_gefunden' ) oder null (Portal nicht erreichbar).
 */
function sgnl_portal_status( $id ) {
	$id = (int) $id;
	if ( $id <= 0 ) {
		return null;
	}
	$key    = 'sgnl_portal_ev_' . $id;
	$cached = get_transient( $key );
	if ( is_array( $cached ) ) {
		return empty( $cached['_fehler'] ) ? $cached : null;
	}
	$r    = wp_remote_get( sgnl_portal_url() . '/api_event?id=' . $id, array( 'timeout' => 4, 'redirection' => 2 ) );
	$code = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
	if ( 404 === $code ) {
		$data = array( 'status' => 'nicht_gefunden' );
	} else {
		$data = 200 === $code ? json_decode( (string) wp_remote_retrieve_body( $r ), true ) : null;
		if ( ! is_array( $data ) || empty( $data['status'] ) ) {
			set_transient( $key, array( '_fehler' => 1 ), 5 * MINUTE_IN_SECONDS );
			return null;
		}
	}
	set_transient( $key, $data, 10 * MINUTE_IN_SECONDS );
	return $data;
}

/**
 * Knopf zur Anmeldung für einen kommenden Termin – oder '' (kein Link, vorbei, geschlossen).
 *
 * @param array $e     Termin.
 * @param bool  $tiles Kachelansicht (Knopf hervorgehoben).
 * @return string
 */
function sgnl_event_anmeldung_link( array $e, $tiles = false ) {
	$url = (string) ( $e['anmeldung'] ?? '' );
	if ( '' === $url || ! empty( $e['past'] ) ) {
		return '';
	}
	$label = __( 'Zur Anmeldung', 'sgnl-core' );
	$id    = sgnl_portal_event_id( $url );
	$s     = $id ? sgnl_portal_status( $id ) : null;
	$state = $s['status'] ?? '';
	if ( 'nicht_gefunden' === $state || 'geschlossen' === $state ) {
		return '';
	}
	if ( 'voll' === $state ) {
		return '<span class="sgnl-doc sgnl-anm is-voll">' . sgnl_events_icon( 'pen' ) . '<span>' . esc_html__( 'Ausgebucht', 'sgnl-core' ) . '</span></span>';
	}
	if ( 'bald' === $state && ! empty( $s['anmeldung_start'] ) ) {
		$ts = strtotime( $s['anmeldung_start'] );
		/* translators: %s: Datum */
		$label = $ts ? sprintf( __( 'Anmeldung ab %s', 'sgnl-core' ), wp_date( 'd.m.', $ts ) ) : $label;
	} elseif ( 'warteliste' === $state ) {
		$label = __( 'Anmeldung (Warteliste)', 'sgnl-core' );
	}
	$class = 'sgnl-anm' . ( $tiles ? ' is-primary' : '' ) . ( 'bald' === $state ? ' is-bald' : '' );
	return '<a class="sgnl-doc ' . esc_attr( $class ) . '" href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . sgnl_events_icon( 'pen' ) . '<span>' . esc_html( $label ) . '</span></a>';
}

/* Beim Speichern eines Termins den zwischengespeicherten Status verwerfen (frisch abfragen) */
add_action( 'save_post_sgnl_event', function ( $post_id ) {
	$id = sgnl_portal_event_id( (string) get_post_meta( $post_id, '_sgnl_anmeldung', true ) );
	if ( $id ) {
		delete_transient( 'sgnl_portal_ev_' . $id );
	}
}, 20 );
