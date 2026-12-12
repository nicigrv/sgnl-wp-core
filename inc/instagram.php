<?php
/**
 * Instagram-Feed (Block „Instagram“).
 *
 * Datenschutzfreundlich: Die Beiträge werden im Hintergrund über die offizielle Instagram-API
 * (Instagram API with Instagram Login, Profi-Konto) geholt und die Bilder auf dem eigenen Server
 * gespeichert. Besucher laden nichts von Instagram – erst ein Klick auf einen Beitrag öffnet Instagram.
 * Der Zugangsschlüssel (60 Tage gültig) wird automatisch verlängert.
 *
 * @package sgnl-core
 */

defined( 'ABSPATH' ) || exit;

const SGNL_INSTA_OPT   = 'sgnl_insta';
const SGNL_INSTA_POSTS = 'sgnl_insta_posts';
const SGNL_INSTA_MAX   = 12;

/**
 * API-Adresse (Version änderbar über Filter).
 * „instagram“ = Instagram-Login (Schlüssel IGAA…, läuft nach 60 Tagen ab),
 * „facebook“  = Unified Login / Systemnutzer / Facebook-Login (Schlüssel EAA…, über graph.facebook.com).
 *
 * @param string $modus instagram|facebook (leer = gespeicherter Modus).
 */
function sgnl_insta_api_base( $modus = '' ) {
	$modus = '' !== $modus ? $modus : sgnl_insta_settings()['modus'];
	return 'facebook' === $modus
		? apply_filters( 'sgnl_insta_api_base_fb', 'https://graph.facebook.com/v26.0' )
		: apply_filters( 'sgnl_insta_api_base', 'https://graph.instagram.com/v26.0' );
}

/** Art des Schlüssels am Anfang erkennen */
function sgnl_insta_token_modus( $token ) {
	return 0 === strpos( (string) $token, 'EAA' ) ? 'facebook' : 'instagram';
}

/**
 * Einstellungen.
 *
 * @return array token, token_set, expires, user_id, username, last_fetch, last_error, error_since
 */
function sgnl_insta_settings() {
	$s = get_option( SGNL_INSTA_OPT, array() );
	return wp_parse_args( is_array( $s ) ? $s : array(), array(
		'token'       => '',
		'modus'       => 'instagram',
		'ig_id'       => '',
		'token_set'   => 0,
		'expires'     => 0,
		'user_id'     => '',
		'username'    => '',
		'last_fetch'  => 0,
		'last_error'  => '',
		'error_since' => 0,
	) );
}

/** @param array $s Einstellungen (Teil) */
function sgnl_insta_save( $s ) {
	update_option( SGNL_INSTA_OPT, array_merge( sgnl_insta_settings(), $s ), false );
}

/** Gespeicherte Beiträge */
function sgnl_insta_posts() {
	$p = get_option( SGNL_INSTA_POSTS, array() );
	return is_array( $p ) ? $p : array();
}

/**
 * GET an die Instagram-API.
 *
 * @param string $url   Voll oder Pfad (ab Basis).
 * @param array  $args  Query.
 * @param string $modus instagram|facebook (leer = gespeichert).
 * @return array|WP_Error
 */
function sgnl_insta_get( $url, $args = array(), $modus = '' ) {
	if ( 0 !== strpos( $url, 'https://' ) ) {
		$url = sgnl_insta_api_base( $modus ) . '/' . ltrim( $url, '/' );
	}
	$res = wp_remote_get( add_query_arg( array_map( 'rawurlencode', $args ), $url ), array( 'timeout' => 20 ) );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$code = (int) wp_remote_retrieve_response_code( $res );
	$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
	if ( 200 !== $code || ! is_array( $body ) ) {
		$msg = is_array( $body ) && isset( $body['error']['message'] ) ? (string) $body['error']['message'] : 'HTTP ' . $code;
		return new WP_Error( 'sgnl_insta', $msg );
	}
	return $body;
}

/**
 * Zugangsschlüssel speichern und prüfen.
 *
 * @param string $token Zugangsschlüssel (IGAA… oder EAA…).
 * @param string $ig_id Instagram-Konto-ID (nur EAA…; leer = automatisch suchen).
 * @return true|WP_Error
 */
function sgnl_insta_connect( $token, $ig_id = '' ) {
	$token = trim( (string) $token );
	$ig_id = preg_replace( '/\D/', '', (string) $ig_id );
	if ( ! preg_match( '/^[A-Za-z0-9_\-.|]{20,}$/', $token ) ) {
		return new WP_Error( 'sgnl_insta', __( 'Das sieht nicht nach einem Zugangsschlüssel aus.', 'sgnl-core' ) );
	}
	$modus = sgnl_insta_token_modus( $token );
	if ( 'facebook' === $modus ) {
		if ( '' === $ig_id ) {
			$ig_id = sgnl_insta_find_account( $token );
		}
		if ( '' === $ig_id ) {
			return new WP_Error( 'sgnl_insta', __( 'Das Instagram-Konto wurde nicht automatisch gefunden. Bitte die Instagram-Konto-ID eintragen (Business-Portfolio → Einstellungen → Konten → Instagram-Konten).', 'sgnl-core' ) );
		}
		$me = sgnl_insta_get( $ig_id, array( 'fields' => 'id,username', 'access_token' => $token ), 'facebook' );
	} else {
		$me = sgnl_insta_get( 'me', array( 'fields' => 'user_id,username', 'access_token' => $token ), 'instagram' );
	}
	if ( is_wp_error( $me ) ) {
		return $me;
	}
	sgnl_insta_save( array(
		'token'       => $token,
		'modus'       => $modus,
		'ig_id'       => 'facebook' === $modus ? $ig_id : '',
		'token_set'   => time(),
		'expires'     => 'facebook' === $modus ? 0 : time() + 60 * DAY_IN_SECONDS,
		'user_id'     => (string) ( $me['user_id'] ?? $me['id'] ?? '' ),
		'username'    => (string) ( $me['username'] ?? '' ),
		'last_error'  => '',
		'error_since' => 0,
	) );
	return sgnl_insta_fetch();
}

/**
 * Instagram-Konto zu einem EAA…-Schlüssel suchen (Facebook-Seiten bzw. zugewiesene Konten).
 *
 * @param string $token Schlüssel.
 * @return string ID oder ''
 */
function sgnl_insta_find_account( $token ) {
	$versuche = array(
		array( 'me/accounts', array( 'fields' => 'instagram_business_account' ) ),
		array( 'me/assigned_instagram_accounts', array( 'fields' => 'id' ) ),
		array( 'me/instagram_accounts', array( 'fields' => 'id' ) ),
	);
	foreach ( $versuche as $v ) {
		$r = sgnl_insta_get( $v[0], array_merge( $v[1], array( 'access_token' => $token ) ), 'facebook' );
		if ( is_wp_error( $r ) ) {
			continue;
		}
		foreach ( (array) ( $r['data'] ?? array() ) as $row ) {
			$id = (string) ( $row['instagram_business_account']['id'] ?? ( 'me/accounts' === $v[0] ? '' : ( $row['id'] ?? '' ) ) );
			if ( '' !== $id ) {
				return preg_replace( '/\D/', '', $id );
			}
		}
	}
	return '';
}

/** Verbindung trennen: Schlüssel, Beiträge und Bilder entfernen */
function sgnl_insta_disconnect() {
	foreach ( sgnl_insta_posts() as $p ) {
		sgnl_insta_delete_file( $p['file'] ?? '' );
	}
	delete_option( SGNL_INSTA_POSTS );
	delete_option( SGNL_INSTA_OPT );
}

/** Ordner für die Bilder */
function sgnl_insta_dir() {
	$u = wp_upload_dir( null, false );
	return array( 'path' => trailingslashit( $u['basedir'] ) . 'sgnl-instagram', 'url' => trailingslashit( $u['baseurl'] ) . 'sgnl-instagram' );
}

/** @param string $file Dateiname im Ordner */
function sgnl_insta_delete_file( $file ) {
	$file = basename( (string) $file );
	if ( '' !== $file ) {
		$path = sgnl_insta_dir()['path'] . '/' . $file;
		if ( file_exists( $path ) ) {
			wp_delete_file( $path );
		}
	}
}

/**
 * Bild herunterladen und verkleinert speichern.
 *
 * @param string $url Bildadresse bei Instagram.
 * @param string $id  Beitrags-ID.
 * @return array|null file, w, h
 */
function sgnl_insta_store_image( $url, $id ) {
	$dir = sgnl_insta_dir();
	if ( ! wp_mkdir_p( $dir['path'] ) ) {
		return null;
	}
	$file = preg_replace( '/[^0-9A-Za-z_]/', '', (string) $id ) . '.jpg';
	$path = $dir['path'] . '/' . $file;
	if ( file_exists( $path ) ) {
		$size = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return array( 'file' => $file, 'w' => (int) ( $size[0] ?? 0 ), 'h' => (int) ( $size[1] ?? 0 ) );
	}
	require_once ABSPATH . 'wp-admin/includes/file.php';
	$tmp = download_url( $url, 30 );
	if ( is_wp_error( $tmp ) ) {
		return null;
	}
	$ok = false;
	$ed = wp_get_image_editor( $tmp );
	if ( ! is_wp_error( $ed ) ) {
		$ed->resize( 720, 720, false );
		$ed->set_quality( 82 );
		$ok = ! is_wp_error( $ed->save( $path, 'image/jpeg' ) );
	}
	if ( ! $ok ) {
		$info = @getimagesize( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$ok   = $info && in_array( $info['mime'] ?? '', array( 'image/jpeg', 'image/png', 'image/webp' ), true ) && copy( $tmp, $path );
	}
	wp_delete_file( $tmp );
	if ( ! $ok || ! file_exists( $path ) ) {
		return null;
	}
	$size = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	return array( 'file' => $file, 'w' => (int) ( $size[0] ?? 0 ), 'h' => (int) ( $size[1] ?? 0 ) );
}

/**
 * Neueste Beiträge holen. Bei Fehlern bleiben die bisherigen Beiträge stehen.
 *
 * @return true|WP_Error
 */
function sgnl_insta_fetch() {
	$s = sgnl_insta_settings();
	if ( '' === $s['token'] ) {
		return new WP_Error( 'sgnl_insta', __( 'Kein Instagram-Konto verbunden.', 'sgnl-core' ) );
	}
	$res = sgnl_insta_get( 'facebook' === $s['modus'] ? $s['ig_id'] . '/media' : 'me/media', array(
		'fields'       => 'id,caption,media_type,media_url,thumbnail_url,permalink,timestamp',
		'limit'        => (string) SGNL_INSTA_MAX,
		'access_token' => $s['token'],
	) );
	if ( is_wp_error( $res ) ) {
		sgnl_insta_save( array( 'last_error' => $res->get_error_message(), 'error_since' => $s['error_since'] ? $s['error_since'] : time() ) );
		return $res;
	}
	$alt   = array();
	foreach ( sgnl_insta_posts() as $p ) {
		$alt[ $p['id'] ] = $p;
	}
	$neu = array();
	foreach ( (array) ( $res['data'] ?? array() ) as $m ) {
		$id   = (string) ( $m['id'] ?? '' );
		$link = (string) ( $m['permalink'] ?? '' );
		$type = (string) ( $m['media_type'] ?? 'IMAGE' );
		$src  = 'VIDEO' === $type ? (string) ( $m['thumbnail_url'] ?? '' ) : (string) ( $m['media_url'] ?? '' );
		if ( '' === $id || '' === $src || 0 !== strpos( $link, 'https://www.instagram.com/' ) ) {
			continue;
		}
		$img = sgnl_insta_store_image( $src, $id );
		if ( ! $img ) {
			if ( isset( $alt[ $id ] ) ) {
				$neu[] = $alt[ $id ];
			}
			continue;
		}
		$neu[] = array(
			'id'      => $id,
			'link'    => esc_url_raw( $link ),
			'type'    => in_array( $type, array( 'IMAGE', 'VIDEO', 'CAROUSEL_ALBUM' ), true ) ? $type : 'IMAGE',
			'caption' => wp_strip_all_tags( (string) ( $m['caption'] ?? '' ) ),
			'time'    => strtotime( (string) ( $m['timestamp'] ?? '' ) ) ?: time(),
			'file'    => $img['file'],
			'w'       => $img['w'],
			'h'       => $img['h'],
		);
	}
	// Bilder entfernen, die nicht mehr im Feed sind
	$behalten = wp_list_pluck( $neu, 'file' );
	foreach ( $alt as $p ) {
		if ( ! in_array( $p['file'], $behalten, true ) ) {
			sgnl_insta_delete_file( $p['file'] );
		}
	}
	update_option( SGNL_INSTA_POSTS, $neu, false );
	sgnl_insta_save( array( 'last_fetch' => time(), 'last_error' => '', 'error_since' => 0 ) );
	return true;
}

/**
 * Zugangsschlüssel verlängern, wenn er in weniger als 20 Tagen abläuft (frühestens 24 h nach dem letzten Mal).
 *
 * @param bool $force Unabhängig vom Ablauf.
 * @return bool|WP_Error true = verlängert, false = nicht nötig
 */
function sgnl_insta_maybe_refresh( $force = false ) {
	$s = sgnl_insta_settings();
	if ( '' === $s['token'] || 'facebook' === $s['modus'] || time() - (int) $s['token_set'] < DAY_IN_SECONDS ) {
		return false; // EAA…-Schlüssel (Systemnutzer) laufen nicht ab
	}
	if ( ! $force && (int) $s['expires'] - time() > 20 * DAY_IN_SECONDS ) {
		return false;
	}
	$r = sgnl_insta_get( 'https://graph.instagram.com/refresh_access_token', array( 'grant_type' => 'ig_refresh_token', 'access_token' => $s['token'] ) );
	if ( is_wp_error( $r ) || empty( $r['access_token'] ) ) {
		$err = is_wp_error( $r ) ? $r : new WP_Error( 'sgnl_insta', 'refresh' );
		sgnl_insta_save( array( 'last_error' => $err->get_error_message(), 'error_since' => $s['error_since'] ? $s['error_since'] : time() ) );
		return $err;
	}
	sgnl_insta_save( array(
		'token'     => (string) $r['access_token'],
		'token_set' => time(),
		'expires'   => time() + (int) ( $r['expires_in'] ?? 60 * DAY_IN_SECONDS ),
	) );
	return true;
}

/* Hintergrund: stündlich prüfen, alle 2 Stunden neue Beiträge holen */
add_action( 'init', 'sgnl_insta_schedule' );
/** Hintergrund-Lauf ein- bzw. ausplanen */
function sgnl_insta_schedule() {
	$verbunden = '' !== sgnl_insta_settings()['token'];
	$geplant   = wp_next_scheduled( 'sgnl_insta_cron' );
	if ( $verbunden && ! $geplant ) {
		wp_schedule_event( time() + 300, 'hourly', 'sgnl_insta_cron' );
	} elseif ( ! $verbunden && $geplant ) {
		wp_clear_scheduled_hook( 'sgnl_insta_cron' );
	}
}
add_action( 'sgnl_insta_cron', 'sgnl_insta_cron' );
/** Cron-Lauf */
function sgnl_insta_cron() {
	sgnl_insta_maybe_refresh();
	$s = sgnl_insta_settings();
	if ( '' !== $s['token'] && time() - (int) $s['last_fetch'] >= (int) apply_filters( 'sgnl_insta_interval', 2 * HOUR_IN_SECONDS ) ) {
		sgnl_insta_fetch();
	}
}

/* =========================================================================
 * Block „Instagram“
 * ====================================================================== */
add_action( 'init', function () {
	wp_register_style( 'sgnl-instagram', SGNL_CORE_URL . 'assets/instagram.css', array(), sgnl_core_ver( 'assets/instagram.css' ) );
	wp_register_script( 'sgnl-instagram-block', SGNL_CORE_URL . 'assets/instagram-block.js', array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render' ), sgnl_core_ver( 'assets/instagram-block.js' ), true );
	wp_localize_script( 'sgnl-instagram-block', 'sgnlInsta', array(
		'settingsUrl' => admin_url( 'options-general.php?page=sgnl-instagram' ),
	) );
	register_block_type( 'sgnl/instagram', array(
		'api_version'     => 3,
		'title'           => __( 'Instagram', 'sgnl-core' ),
		'description'     => __( 'Die neuesten Instagram-Beiträge des Vereins als Bilder-Raster – ohne Verbindung der Besucher zu Instagram.', 'sgnl-core' ),
		'category'        => 'media',
		'icon'            => 'instagram',
		'keywords'        => array( 'instagram', 'insta', 'feed', 'social', 'fotos' ),
		'editor_script'   => 'sgnl-instagram-block',
		'style'           => 'sgnl-instagram',
		'supports'        => array( 'align' => array( 'wide', 'full' ), 'html' => false ),
		'attributes'      => array(
			'anzahl' => array( 'type' => 'number', 'default' => 6 ),
			'kopf'   => array( 'type' => 'boolean', 'default' => true ),
			'text'   => array( 'type' => 'string', 'default' => '' ),
			'align'  => array( 'type' => 'string' ),
		),
		'render_callback' => 'sgnl_insta_render',
	) );
} );

/** Kleine Symbole */
function sgnl_insta_icon( $name ) {
	$i = array(
		'logo'     => '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><rect x="3" y="3" width="18" height="18" rx="5.2" fill="none" stroke="currentColor" stroke-width="2"/><circle cx="12" cy="12" r="4.1" fill="none" stroke="currentColor" stroke-width="2"/><circle cx="17.3" cy="6.7" r="1.25" fill="currentColor"/></svg>',
		'video'    => '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M8 5.5v13l11-6.5z" fill="currentColor"/></svg>',
		'carousel' => '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><rect x="7.5" y="3" width="13.5" height="13.5" rx="2.5" fill="none" stroke="currentColor" stroke-width="2"/><path d="M16.5 19.5v.5a1 1 0 0 1-1 1H5a2 2 0 0 1-2-2V8.5a1 1 0 0 1 1-1h.5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>',
	);
	return $i[ $name ] ?? '';
}

/**
 * Ausgabe.
 *
 * @param array $a Attribute.
 * @return string
 */
function sgnl_insta_render( $a = array() ) {
	$s      = sgnl_insta_settings();
	$posts  = sgnl_insta_posts();
	$anzahl = max( 1, min( SGNL_INSTA_MAX, (int) ( $a['anzahl'] ?? 6 ) ) );
	$admin  = current_user_can( 'edit_pages' );
	if ( '' === $s['token'] || ! $posts ) {
		if ( ! $admin ) {
			return '';
		}
		$msg = '' === $s['token']
			? __( 'Instagram ist noch nicht verbunden – Einstellungen → Instagram.', 'sgnl-core' )
			: __( 'Noch keine Instagram-Beiträge geladen – Einstellungen → Instagram → „Jetzt aktualisieren“.', 'sgnl-core' );
		return '<p class="sgnl-insta__leer">' . esc_html( $msg ) . ' <span>' . esc_html__( '(Nur für angemeldete Redakteure sichtbar.)', 'sgnl-core' ) . '</span></p>';
	}
	$posts = array_slice( $posts, 0, $anzahl );
	$dir   = sgnl_insta_dir();
	$user  = $s['username'];
	$prof  = '' !== $user ? 'https://www.instagram.com/' . rawurlencode( $user ) . '/' : '';
	$al    = (string) ( $a['align'] ?? '' );
	$cls   = 'sgnl-insta' . ( in_array( $al, array( 'wide', 'full' ), true ) ? ' align' . $al : '' ) . ' sgnl-insta--' . count( $posts );
	$h     = '<section class="' . esc_attr( $cls ) . '" aria-label="' . esc_attr__( 'Instagram', 'sgnl-core' ) . '">';
	if ( ! empty( $a['kopf'] ) || ! isset( $a['kopf'] ) ) {
		$text = trim( (string) ( $a['text'] ?? '' ) );
		$text = '' !== $text ? $text : __( 'Neues aus dem Vereinsleben', 'sgnl-core' );
		$h   .= '<div class="sgnl-insta__kopf"><div class="sgnl-insta__konto"><span class="sgnl-insta__logo">' . sgnl_insta_icon( 'logo' ) . '</span><span class="sgnl-insta__name">'
			. ( '' !== $user ? '<strong>@' . esc_html( $user ) . '</strong>' : '<strong>Instagram</strong>' )
			. '<span>' . esc_html( $text ) . '</span></span></div>';
		if ( $prof ) {
			$h .= '<a class="sgnl-insta__folgen wp-element-button" href="' . esc_url( $prof ) . '" target="_blank" rel="noopener">' . esc_html__( 'Auf Instagram folgen', 'sgnl-core' ) . '</a>';
		}
		$h .= '</div>';
	}
	$h .= '<ul class="sgnl-insta__grid" role="list">';
	foreach ( $posts as $i => $p ) {
		$cap   = trim( preg_replace( '/\s+/u', ' ', (string) $p['caption'] ) );
		$kurz  = '' !== $cap ? wp_html_excerpt( $cap, 120, ' …' ) : '';
		$datum = wp_date( 'j. F Y', (int) $p['time'] );
		$alt   = '' !== $kurz ? $kurz : sprintf( /* translators: %s Datum */ __( 'Instagram-Beitrag vom %s', 'sgnl-core' ), $datum );
		$typ   = 'VIDEO' === $p['type'] ? 'video' : ( 'CAROUSEL_ALBUM' === $p['type'] ? 'carousel' : '' );
		$h    .= '<li><a class="sgnl-insta__post" href="' . esc_url( $p['link'] ) . '" target="_blank" rel="noopener">'
			. '<img src="' . esc_url( $dir['url'] . '/' . $p['file'] ) . '" alt="' . esc_attr( $alt ) . '"'
			. ( $p['w'] && $p['h'] ? ' width="' . (int) $p['w'] . '" height="' . (int) $p['h'] . '"' : '' )
			. ' loading="' . ( $i < 3 ? 'eager' : 'lazy' ) . '" decoding="async">'
			. ( $typ ? '<span class="sgnl-insta__typ" title="' . esc_attr( 'video' === $typ ? __( 'Video', 'sgnl-core' ) : __( 'Mehrere Bilder', 'sgnl-core' ) ) . '">' . sgnl_insta_icon( $typ ) . '</span>' : '' )
			. '<span class="sgnl-insta__info" aria-hidden="true"><span class="sgnl-insta__datum">' . esc_html( $datum ) . '</span>' . ( '' !== $kurz ? '<span class="sgnl-insta__text">' . esc_html( $kurz ) . '</span>' : '' ) . '</span>'
			. '</a></li>';
	}
	$h .= '</ul></section>';
	return $h;
}

/* =========================================================================
 * Einstellungen → Instagram
 * ====================================================================== */
add_action( 'admin_menu', function () {
	add_options_page( __( 'Instagram', 'sgnl-core' ), __( 'Instagram', 'sgnl-core' ), 'manage_options', 'sgnl-instagram', 'sgnl_insta_admin_page' );
} );

add_action( 'admin_post_sgnl_insta', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Keine Berechtigung.', 'sgnl-core' ) );
	}
	check_admin_referer( 'sgnl_insta' );
	$was = sanitize_key( $_POST['was'] ?? '' );
	$msg = '';
	$ok  = true;
	if ( 'verbinden' === $was ) {
		$r = sgnl_insta_connect( (string) wp_unslash( $_POST['token'] ?? '' ), (string) wp_unslash( $_POST['ig_id'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$ok  = ! is_wp_error( $r );
		$msg = $ok ? __( 'Verbunden – die Beiträge sind geladen.', 'sgnl-core' ) : $r->get_error_message();
	} elseif ( 'laden' === $was ) {
		sgnl_insta_maybe_refresh();
		$r   = sgnl_insta_fetch();
		$ok  = ! is_wp_error( $r );
		$msg = $ok ? __( 'Beiträge aktualisiert.', 'sgnl-core' ) : $r->get_error_message();
	} elseif ( 'trennen' === $was ) {
		sgnl_insta_disconnect();
		$msg = __( 'Verbindung getrennt, gespeicherte Bilder gelöscht.', 'sgnl-core' );
	}
	set_transient( 'sgnl_insta_msg_' . get_current_user_id(), array( $ok, $msg ), 60 );
	wp_safe_redirect( admin_url( 'options-general.php?page=sgnl-instagram' ) );
	exit;
} );

/** Hinweis, wenn der Feed nicht mehr aktualisiert werden kann */
add_action( 'admin_notices', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$s = sgnl_insta_settings();
	if ( '' === $s['token'] ) {
		return;
	}
	$abgelaufen = $s['expires'] && $s['expires'] < time();
	if ( $abgelaufen || ( $s['error_since'] && time() - $s['error_since'] > DAY_IN_SECONDS ) ) {
		echo '<div class="notice notice-warning"><p><strong>Instagram:</strong> '
			. esc_html( $abgelaufen ? __( 'Der Zugangsschlüssel ist abgelaufen – der Feed zeigt die zuletzt geladenen Beiträge.', 'sgnl-core' ) : __( 'Die Beiträge können seit über einem Tag nicht aktualisiert werden.', 'sgnl-core' ) )
			. ' <a href="' . esc_url( admin_url( 'options-general.php?page=sgnl-instagram' ) ) . '">' . esc_html__( 'Zu den Einstellungen', 'sgnl-core' ) . '</a></p></div>';
	}
} );

/** Seite Einstellungen → Instagram */
function sgnl_insta_admin_page() {
	$s     = sgnl_insta_settings();
	$posts = sgnl_insta_posts();
	$msg   = get_transient( 'sgnl_insta_msg_' . get_current_user_id() );
	delete_transient( 'sgnl_insta_msg_' . get_current_user_id() );
	$fmt   = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
	wp_enqueue_style( 'sgnl-instagram' );
	?>
	<div class="wrap sgnl-insta-admin">
		<h1><?php esc_html_e( 'Instagram', 'sgnl-core' ); ?></h1>
		<?php if ( $msg ) : ?>
			<div class="notice notice-<?php echo $msg[0] ? 'success' : 'error'; ?> is-dismissible"><p><?php echo esc_html( $msg[1] ); ?></p></div>
		<?php endif; ?>
		<p style="max-width:760px"><?php esc_html_e( 'Der Block „Instagram“ zeigt die neuesten Beiträge als Bilder-Raster, z. B. auf der Startseite. Die Bilder werden alle zwei Stunden im Hintergrund geholt und auf diesem Server gespeichert – Besucher laden nichts von Instagram, ein Cookie-Hinweis ist dafür nicht nötig. Erst ein Klick auf ein Bild öffnet Instagram.', 'sgnl-core' ); ?></p>

		<?php if ( '' !== $s['token'] ) : ?>
			<table class="widefat striped" style="max-width:760px;margin:16px 0">
				<tbody>
					<tr><th style="width:220px"><?php esc_html_e( 'Konto', 'sgnl-core' ); ?></th><td><strong>@<?php echo esc_html( $s['username'] ); ?></strong></td></tr>
					<tr><th><?php esc_html_e( 'Zuletzt aktualisiert', 'sgnl-core' ); ?></th><td><?php echo $s['last_fetch'] ? esc_html( wp_date( $fmt, $s['last_fetch'] ) ) : '–'; ?> · <?php echo esc_html( sprintf( /* translators: %d Anzahl */ _n( '%d Beitrag gespeichert', '%d Beiträge gespeichert', count( $posts ), 'sgnl-core' ), count( $posts ) ) ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Zugang gültig bis', 'sgnl-core' ); ?></th><td><?php if ( $s['expires'] ) : ?><?php echo esc_html( wp_date( get_option( 'date_format' ), $s['expires'] ) ); ?> <span class="description"><?php esc_html_e( '(wird automatisch verlängert)', 'sgnl-core' ); ?></span><?php else : ?><?php esc_html_e( 'unbegrenzt', 'sgnl-core' ); ?><?php endif; ?></td></tr>
					<?php if ( '' !== $s['last_error'] ) : ?>
						<tr><th><?php esc_html_e( 'Letzter Fehler', 'sgnl-core' ); ?></th><td style="color:#b32d2e"><?php echo esc_html( $s['last_error'] ); ?></td></tr>
					<?php endif; ?>
				</tbody>
			</table>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px">
				<?php wp_nonce_field( 'sgnl_insta' ); ?><input type="hidden" name="action" value="sgnl_insta"><input type="hidden" name="was" value="laden">
				<button class="button button-primary"><?php esc_html_e( 'Jetzt aktualisieren', 'sgnl-core' ); ?></button>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block" onsubmit="return confirm('<?php echo esc_js( __( 'Verbindung trennen? Der Block zeigt dann nichts mehr an.', 'sgnl-core' ) ); ?>');">
				<?php wp_nonce_field( 'sgnl_insta' ); ?><input type="hidden" name="action" value="sgnl_insta"><input type="hidden" name="was" value="trennen">
				<button class="button"><?php esc_html_e( 'Verbindung trennen', 'sgnl-core' ); ?></button>
			</form>
			<?php if ( $posts ) : ?>
				<h2 style="margin-top:28px"><?php esc_html_e( 'Vorschau', 'sgnl-core' ); ?></h2>
				<div style="max-width:760px"><?php echo sgnl_insta_render( array( 'anzahl' => 6 ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
			<?php endif; ?>
			<details style="margin-top:24px;max-width:760px"><summary><?php esc_html_e( 'Neuen Zugangsschlüssel eintragen', 'sgnl-core' ); ?></summary>
		<?php else : ?>
			<div>
		<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:16px 0;max-width:760px">
				<?php wp_nonce_field( 'sgnl_insta' ); ?><input type="hidden" name="action" value="sgnl_insta"><input type="hidden" name="was" value="verbinden">
				<p><label for="sgnl-insta-token"><strong><?php esc_html_e( 'Zugangsschlüssel (Access Token)', 'sgnl-core' ); ?></strong></label><br>
				<input type="password" id="sgnl-insta-token" name="token" class="large-text" autocomplete="off" spellcheck="false" required></p>
				<p><label for="sgnl-insta-igid"><strong><?php esc_html_e( 'Instagram-Konto-ID', 'sgnl-core' ); ?></strong> <span class="description"><?php esc_html_e( '(nur bei Schlüsseln, die mit „EAA“ beginnen – leer lassen, dann wird gesucht)', 'sgnl-core' ); ?></span></label><br>
				<input type="text" id="sgnl-insta-igid" name="ig_id" class="regular-text" inputmode="numeric" autocomplete="off" value="<?php echo esc_attr( $s['ig_id'] ); ?>"></p>
				<p><button class="button button-primary"><?php esc_html_e( 'Verbinden und Beiträge laden', 'sgnl-core' ); ?></button></p>
			</form>
			<h2><?php esc_html_e( 'So bekommst du den Zugangsschlüssel (einmalig)', 'sgnl-core' ); ?></h2>
			<ol style="max-width:760px">
				<li><?php esc_html_e( 'Das Instagram-Konto des Vereins muss ein Profi-Konto sein (in der App gibt es dann das „Profi-Dashboard“).', 'sgnl-core' ); ?></li>
				<li><?php esc_html_e( 'Auf developers.facebook.com eine App mit dem Anwendungsfall „Nachrichten und Inhalte auf Instagram verwalten“ anlegen und ein Business-Portfolio des Vereins verknüpfen.', 'sgnl-core' ); ?></li>
				<li><?php esc_html_e( 'Im Business-Portfolio (business.facebook.com → Einstellungen): unter „Konten → Instagram-Konten“ das Vereinskonto hinzufügen; unter „Nutzer → Systemnutzer“ einen Systemnutzer anlegen, ihm die App und das Instagram-Konto zuweisen und „Token generieren“ (Ablauf: Nie, Berechtigung instagram_basic).', 'sgnl-core' ); ?></li>
				<li><?php esc_html_e( 'Den Schlüssel (beginnt mit EAA…) oben einfügen. Die Instagram-Konto-ID steht bei „Instagram-Konten“; wird sie nicht automatisch gefunden, dort abschreiben.', 'sgnl-core' ); ?></li>
			</ol>
		<?php echo '' !== $s['token'] ? '</details>' : '</div>'; ?>
	</div>
	<?php
}
