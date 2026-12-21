<?php
/**
 * Seiten-Cache (wie WP Super Cache, eingebaut).
 *
 * Besucher ohne Anmeldung bekommen fertige HTML-Dateien statt einer frisch gebauten Seite.
 * - Die Dateien liegen in wp-content/cache/sgnl/<Tag>/<Host>/<Pfad>/index.html.
 * - Apache liefert sie per .htaccess direkt aus (ohne PHP). Klappt das auf einem Server nicht,
 *   liefert das Plugin sie selbst aus, bevor WordPress die Seite baut.
 * - Jeden Tag gibt es einen neuen Ordner: Seiten sind also nie älter als bis Mitternacht
 *   (wichtig für „nächste Termine“, Hinweise mit Zeitraum usw.).
 * - Bei Änderungen (Inhalte, Termine, Menüs, Einstellungen, Updates …) wird alles geleert.
 * - Nie gecacht: angemeldete Benutzer, Formular-Absendungen, Adressen mit „?“, Fehlerseiten, Suche,
 *   Feeds, Vorschau, passwortgeschützte Seiten und Seiten, die DONOTCACHEPAGE setzen
 *   (z. B. „Kontaktdaten ändern“).
 *
 * @package sgnl-core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SGNL_CACHE_DIR', WP_CONTENT_DIR . '/cache/sgnl' );
define( 'SGNL_CACHE_RULES_VERSION', 1 );

/** Cache eingeschaltet? */
function sgnl_cache_enabled() {
	return '0' !== (string) get_option( 'sgnl_cache_enabled', '1' ) && (bool) apply_filters( 'sgnl_cache_enabled', true );
}

/** Aktuelle Seite nicht cachen (Standard-Konstante, die auch andere Cache-Plugins kennen). */
function sgnl_cache_skip() {
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true );
	}
}

/**
 * Tagesordner. Kommt von Apache (damit beide denselben Tag benutzen), sonst aus der Zeitzone der Website.
 *
 * @return string JJJJMMTT
 */
function sgnl_cache_day() {
	foreach ( array( 'SGNL_DAY', 'REDIRECT_SGNL_DAY', 'REDIRECT_REDIRECT_SGNL_DAY' ) as $k ) {
		if ( ! empty( $_SERVER[ $k ] ) && preg_match( '/^\d{8}$/', (string) $_SERVER[ $k ] ) ) {
			return (string) $_SERVER[ $k ];
		}
	}
	return wp_date( 'Ymd' );
}

/**
 * Cache-Datei einer Adresse.
 *
 * @param string|null $uri  Pfad (Standard: aktuelle Anfrage).
 * @param string|null $host Host (Standard: aktuelle Anfrage).
 * @param string|null $day  Tag (Standard: heute).
 * @return string Leer, wenn die Adresse nicht gecacht werden kann.
 */
function sgnl_cache_file( $uri = null, $host = null, $day = null ) {
	$host = null === $host ? ( isset( $_SERVER['HTTP_HOST'] ) ? (string) $_SERVER['HTTP_HOST'] : '' ) : (string) $host; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	$uri  = null === $uri ? ( isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '' ) : (string) $uri; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	if ( ! preg_match( '/^[A-Za-z0-9.\-]+(:\d+)?$/', $host ) ) {
		return '';
	}
	// Nur die eigene Adresse (keine Ordner für fremde Host-Angaben)
	$own = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	if ( strtolower( preg_replace( '/:\d+$/', '', $host ) ) !== $own ) {
		return '';
	}
	if ( false !== strpos( $uri, '?' ) || false !== strpos( $uri, '#' ) ) {
		return '';
	}
	$path = rawurldecode( $uri ); // Apache vergleicht den dekodierten Pfad
	if ( '' === $path || '/' !== $path[0] || '/' !== substr( $path, -1 ) || false !== strpos( $path, '..' ) || false !== strpos( $path, '//' ) || preg_match( '/[\x00-\x1f\x7f\\\\]/', $path ) ) {
		return '';
	}
	// WordPress-Bereiche und Schnittstellen nie
	$rest = '/' . trim( rest_get_url_prefix(), '/' ) . '/';
	$base = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
	$rel  = '' !== $base && 0 === strpos( $path, $base ) ? substr( $path, strlen( $base ) ) : $path;
	if ( preg_match( '#^/(wp-admin|wp-includes|wp-content|wp-json|feed|comments/feed)(/|$)#', $rel ) || 0 === strpos( $rel, $rest ) || preg_match( '#/feed/$#', $rel ) ) {
		return '';
	}
	if ( strlen( $path ) > 400 ) {
		return '';
	}
	return SGNL_CACHE_DIR . '/' . ( null === $day ? sgnl_cache_day() : $day ) . '/' . $host . $path . 'index.html';
}

/**
 * Darf diese Anfrage aus dem Cache kommen bzw. in den Cache?
 *
 * @return bool
 */
function sgnl_cache_request_ok() {
	if ( ! sgnl_cache_enabled() || defined( 'DONOTCACHEPAGE' ) ) {
		return false;
	}
	if ( 'GET' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) || ! empty( $_GET ) || ! empty( $_POST ) ) { // phpcs:ignore WordPress.Security
		return false;
	}
	if ( ! empty( $_SERVER['QUERY_STRING'] ) ) {
		return false;
	}
	foreach ( array_keys( $_COOKIE ) as $k ) {
		if ( preg_match( '/^(wordpress_logged_in_|wordpress_sec_|wp-postpass_|comment_author_|sgnl_nocache)/', (string) $k ) ) {
			return false;
		}
	}
	if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		return false;
	}
	return '' !== sgnl_cache_file();
}

/* =========================================================================
 * Ausliefern (wenn Apache es nicht schon direkt getan hat)
 * ====================================================================== */

/** Gecachte Seite ausliefern – läuft beim Laden des Plugins, also bevor WordPress die Seite baut. */
function sgnl_cache_serve() {
	if ( ! sgnl_cache_request_ok() ) {
		return;
	}
	$file = sgnl_cache_file();
	if ( ! is_readable( $file ) ) {
		return;
	}
	header( 'Content-Type: text/html; charset=UTF-8' );
	header( 'X-SGNL-Cache: HIT-PHP' );
	header( 'Cache-Control: no-cache' );
	header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', (int) filemtime( $file ) ) . ' GMT' );
	readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	exit;
}
sgnl_cache_serve();

/* =========================================================================
 * Speichern
 * ====================================================================== */

add_action( 'template_redirect', function () {
	if ( ! sgnl_cache_request_ok() || is_user_logged_in() ) {
		return;
	}
	if ( is_404() || is_search() || is_feed() || is_preview() || is_trackback() || is_robots() || is_embed() || ( is_singular() && post_password_required() ) ) {
		return;
	}
	ob_start( 'sgnl_cache_buffer' );
}, 999999 );

/**
 * Fertige Seite speichern.
 *
 * @param string $html  Ausgabe.
 * @param int    $phase Phase des Puffers.
 * @return string Unveränderte Ausgabe.
 */
function sgnl_cache_buffer( $html, $phase = PHP_OUTPUT_HANDLER_FINAL ) {
	static $broken = false;
	if ( ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) ) {
		$broken = true; // zwischendurch geleert → unvollständig, nicht speichern
		return $html;
	}
	if ( $broken || defined( 'DONOTCACHEPAGE' ) || 200 !== http_response_code() || strlen( $html ) < 255 || false === stripos( $html, '</html>' ) ) {
		return $html;
	}
	foreach ( headers_list() as $h ) {
		if ( 0 === stripos( $h, 'set-cookie:' ) || ( 0 === stripos( $h, 'content-type:' ) && false === stripos( $h, 'text/html' ) ) ) {
			return $html;
		}
	}
	$file = sgnl_cache_file();
	if ( $file ) {
		sgnl_cache_put( $file, $html . "\n<!-- SG Neptun Seiten-Cache: " . wp_date( 'd.m.Y H:i:s' ) . ' -->' );
	}
	return $html;
}

/**
 * Datei sicher schreiben (erst temporär, dann umbenennen).
 *
 * @param string $file Ziel.
 * @param string $html Inhalt.
 * @return bool
 */
function sgnl_cache_put( $file, $html ) {
	sgnl_cache_prepare_dir();
	if ( ! wp_mkdir_p( dirname( $file ) ) ) {
		return false;
	}
	$tmp = $file . '.' . wp_generate_password( 6, false ) . '.tmp';
	if ( false === file_put_contents( $tmp, $html, LOCK_EX ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
		return false;
	}
	if ( @rename( $tmp, $file ) ) { // phpcs:ignore
		return true;
	}
	@unlink( $tmp ); // phpcs:ignore
	return false;
}

/** Cache-Ordner mit Schutz und Kopfzeilen anlegen. */
function sgnl_cache_prepare_dir() {
	if ( ! wp_mkdir_p( SGNL_CACHE_DIR ) ) {
		return;
	}
	$ht = SGNL_CACHE_DIR . '/.htaccess';
	if ( ! file_exists( $ht ) ) {
		file_put_contents( $ht, implode( "\n", array( // phpcs:ignore WordPress.WP.AlternativeFunctions
			'# SG Neptun Seiten-Cache',
			'Options -Indexes',
			'AddDefaultCharset UTF-8',
			'<IfModule mod_expires.c>',
			'ExpiresActive Off',
			'</IfModule>',
			'<IfModule mod_headers.c>',
			'Header set X-SGNL-Cache "HIT"',
			'Header set Cache-Control "no-cache"',
			'</IfModule>',
			'',
		) ) );
	}
	if ( ! file_exists( SGNL_CACHE_DIR . '/index.php' ) ) {
		file_put_contents( SGNL_CACHE_DIR . '/index.php', "<?php // Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
}

/* =========================================================================
 * Leeren
 * ====================================================================== */

/**
 * Ordner rekursiv löschen.
 *
 * @param string $dir Ordner.
 */
function sgnl_cache_rmdir( $dir ) {
	if ( ! is_dir( $dir ) || is_link( $dir ) ) {
		return;
	}
	foreach ( (array) scandir( $dir ) as $e ) {
		if ( '.' === $e || '..' === $e ) {
			continue;
		}
		$p = $dir . '/' . $e;
		if ( is_dir( $p ) && ! is_link( $p ) ) {
			sgnl_cache_rmdir( $p );
		} else {
			@unlink( $p ); // phpcs:ignore
		}
	}
	@rmdir( $dir ); // phpcs:ignore
}

/**
 * Cache leeren.
 *
 * @param bool $old_only Nur Ordner vergangener Tage löschen.
 * @return int Gelöschte Tagesordner.
 */
function sgnl_cache_purge( $old_only = false ) {
	if ( ! is_dir( SGNL_CACHE_DIR ) ) {
		return 0;
	}
	// „Alt“ = vor gestern (Puffer, falls Server und Website die Mitternacht unterschiedlich sehen)
	$d     = DateTime::createFromFormat( '!Ymd', sgnl_cache_day() );
	$keep  = $d ? $d->modify( '-1 day' )->format( 'Ymd' ) : '00000000';
	$n     = 0;
	foreach ( (array) scandir( SGNL_CACHE_DIR ) as $e ) {
		if ( ! preg_match( '/^\d{8}$/', (string) $e ) || ( $old_only && strcmp( (string) $e, $keep ) >= 0 ) ) {
			continue;
		}
		sgnl_cache_rmdir( SGNL_CACHE_DIR . '/' . $e );
		$n++;
	}
	if ( ! $old_only ) {
		do_action( 'sgnl_cache_purged' );
	}
	return $n;
}

/** Am Ende der Anfrage einmal leeren (statt bei jeder einzelnen Änderung). */
function sgnl_cache_purge_later() {
	if ( empty( $GLOBALS['sgnl_cache_purge_queued'] ) ) {
		$GLOBALS['sgnl_cache_purge_queued'] = true;
		add_action( 'shutdown', function () {
			sgnl_cache_purge();
		}, 0 );
	}
}

/**
 * Anzahl gecachter Seiten (heute).
 *
 * @return int
 */
function sgnl_cache_count() {
	$dir = SGNL_CACHE_DIR . '/' . sgnl_cache_day();
	if ( ! is_dir( $dir ) ) {
		return 0;
	}
	$n = 0;
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $f ) {
		if ( 'index.html' === $f->getFilename() ) {
			$n++;
		}
	}
	return $n;
}

// Inhalte (nur, wenn etwas Veröffentlichtes betroffen ist)
add_action( 'transition_post_status', function ( $new, $old, $post ) {
	if ( in_array( $post->post_type, array( 'revision', 'sgnl_kontakt', 'customize_changeset', 'oembed_cache', 'user_request' ), true ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
		return;
	}
	if ( 'publish' === $new || 'publish' === $old ) {
		sgnl_cache_purge_later();
	}
}, 10, 3 );
add_action( 'before_delete_post', function ( $id ) {
	$p = get_post( $id );
	if ( $p && ( 'publish' === $p->post_status || 'attachment' === $p->post_type ) && 'sgnl_kontakt' !== $p->post_type ) {
		sgnl_cache_purge_later();
	}
} );
foreach ( array( 'edit_attachment', 'delete_attachment', 'wp_update_nav_menu', 'wp_delete_nav_menu', 'switch_theme', 'customize_save_after', 'upgrader_process_complete', 'activated_plugin', 'deactivated_plugin', '_core_updated_successfully', 'update_option_sidebars_widgets' ) as $sgnl_hook ) {
	add_action( $sgnl_hook, 'sgnl_cache_purge_later' );
}
unset( $sgnl_hook );
foreach ( array( 'created_term', 'edited_term', 'delete_term' ) as $sgnl_hook ) {
	add_action( $sgnl_hook, function ( $term_id, $tt_id = 0, $taxonomy = '' ) {
		if ( 'sgnl_ordner' !== $taxonomy ) {
			sgnl_cache_purge_later();
		}
	}, 10, 3 );
}
unset( $sgnl_hook );

/**
 * Betrifft eine Einstellung die Website?
 *
 * @param string $option Name.
 * @return bool
 */
function sgnl_cache_option_matters( $option ) {
	$core = array( 'blogname', 'blogdescription', 'home', 'siteurl', 'show_on_front', 'page_on_front', 'page_for_posts', 'posts_per_page', 'date_format', 'time_format', 'timezone_string', 'gmt_offset', 'WPLANG', 'permalink_structure', 'site_icon', 'sticky_posts', 'wp_page_for_privacy_policy', 'stylesheet', 'template' );
	if ( in_array( $option, $core, true ) || 0 === strpos( $option, 'theme_mods_' ) || 0 === strpos( $option, 'widget_' ) ) {
		return true;
	}
	if ( 0 !== strpos( $option, 'sgnl_' ) ) {
		return false;
	}
	// Interne Zustände des Plugins ändern nichts an der Website
	return ! preg_match( '/^sgnl_(log_|mf_|cache_|kd_|mail$|mail_|migration|db_|people_backup|insta$|.*_caps$|.*_imported$|.*_version$|.*_setup$|.*_lock$|.*_notice$)/', $option );
}
add_action( 'updated_option', function ( $option ) {
	if ( sgnl_cache_option_matters( $option ) ) {
		sgnl_cache_purge_later();
	}
} );
add_action( 'added_option', function ( $option ) {
	if ( sgnl_cache_option_matters( $option ) ) {
		sgnl_cache_purge_later();
	}
} );

// Täglich alte Tagesordner aufräumen
add_action( 'sgnl_cache_cleanup', function () {
	sgnl_cache_purge( true );
} );
add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'sgnl_cache_cleanup' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'sgnl_cache_cleanup' );
	}
} );

/* =========================================================================
 * .htaccess (direkte Auslieferung durch Apache)
 * ====================================================================== */

/**
 * Regeln für die .htaccess.
 *
 * @return string[]
 */
function sgnl_cache_rules() {
	$dir = str_replace( '\\', '/', SGNL_CACHE_DIR );
	$url = rtrim( (string) wp_parse_url( content_url( '/cache/sgnl' ), PHP_URL_PATH ), '/' );
	$day = '%{TIME_YEAR}%{TIME_MON}%{TIME_DAY}';
	return array(
		'<IfModule mod_rewrite.c>',
		'RewriteEngine On',
		'RewriteRule ^ - [E=SGNL_DAY:' . $day . ']',
		'RewriteCond %{REQUEST_METHOD} =GET',
		'RewriteCond %{QUERY_STRING} ^$',
		'RewriteCond %{HTTP:Cookie} !(wordpress_logged_in_|wordpress_sec_|wp-postpass_|comment_author_|sgnl_nocache) [NC]',
		'RewriteCond %{REQUEST_URI} /$',
		'RewriteCond "' . $dir . '/' . $day . '/%{HTTP_HOST}%{REQUEST_URI}index.html" -f',
		'RewriteRule ^ "' . $url . '/' . $day . '/%{HTTP_HOST}%{REQUEST_URI}index.html" [L]',
		'</IfModule>',
	);
}

/** Pfad der .htaccess der Website. */
function sgnl_cache_htaccess_file() {
	if ( ! function_exists( 'get_home_path' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	return get_home_path() . '.htaccess';
}

/**
 * Regeln eintragen (ganz oben, vor WordPress) oder entfernen.
 *
 * @param bool        $enable Eintragen?
 * @param string|null $file   .htaccess (Tests).
 * @return bool Erfolgreich.
 */
function sgnl_cache_write_htaccess( $enable, $file = null ) {
	$file = null === $file ? sgnl_cache_htaccess_file() : $file;
	if ( file_exists( $file ) ? ! is_writable( $file ) : ! is_writable( dirname( $file ) ) ) {
		return false;
	}
	$old = file_exists( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
	$new = preg_replace( '/# BEGIN SGNL Cache.*?# END SGNL Cache\R*/s', '', $old );
	if ( $enable ) {
		$new = "# BEGIN SGNL Cache\n# Seiten-Cache von „SG Neptun Funktionen“ – wird automatisch verwaltet\n" . implode( "\n", sgnl_cache_rules() ) . "\n# END SGNL Cache\n\n" . ltrim( $new );
	}
	if ( $new === $old ) {
		return true;
	}
	return false !== file_put_contents( $file, $new, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions
}

// Regeln nach Updates bzw. beim ersten Mal eintragen
add_action( 'admin_init', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$want = sgnl_cache_enabled() ? SGNL_CACHE_RULES_VERSION : 0;
	if ( (int) get_option( 'sgnl_cache_rules', -1 ) === $want ) {
		return;
	}
	if ( $want ) {
		sgnl_cache_prepare_dir();
	}
	$ok = sgnl_cache_write_htaccess( (bool) $want );
	update_option( 'sgnl_cache_rules', $ok ? $want : -2, false );
	update_option( 'sgnl_cache_htaccess_ok', $ok ? 1 : 0, false );
} );

register_deactivation_hook( SGNL_CORE_FILE, function () {
	sgnl_cache_write_htaccess( false );
	sgnl_cache_purge();
	delete_option( 'sgnl_cache_rules' );
} );

/* =========================================================================
 * Einstellungen → Seiten-Cache, „Cache leeren“ in der Werkzeugleiste
 * ====================================================================== */

add_action( 'admin_menu', function () {
	add_options_page( __( 'Seiten-Cache', 'sgnl-core' ), __( 'Seiten-Cache', 'sgnl-core' ), 'manage_options', 'sgnl-cache', 'sgnl_cache_page' );
} );

add_action( 'admin_bar_menu', function ( $bar ) {
	if ( ! sgnl_cache_enabled() || ! current_user_can( 'edit_pages' ) ) {
		return;
	}
	$bar->add_node( array(
		'id'    => 'sgnl-cache',
		'title' => '<span class="ab-icon dashicons dashicons-update" style="top:2px"></span>' . esc_html__( 'Cache leeren', 'sgnl-core' ),
		'href'  => wp_nonce_url( admin_url( 'admin-post.php?action=sgnl_cache_purge' ), 'sgnl_cache_purge' ),
		'meta'  => array( 'title' => __( 'Seiten-Cache leeren – Besucher sehen danach sofort den neuesten Stand', 'sgnl-core' ) ),
	) );
}, 90 );

add_action( 'admin_post_sgnl_cache_purge', function () {
	if ( ! current_user_can( 'edit_pages' ) ) {
		wp_die( esc_html__( 'Dafür fehlt die Berechtigung.', 'sgnl-core' ) );
	}
	check_admin_referer( 'sgnl_cache_purge' );
	sgnl_cache_purge();
	if ( function_exists( 'sgnl_log' ) ) {
		sgnl_log( 'system', 'cache_purged', __( 'Seiten-Cache geleert', 'sgnl-core' ) );
	}
	set_transient( 'sgnl_cache_msg_' . get_current_user_id(), __( 'Seiten-Cache geleert.', 'sgnl-core' ), 60 );
	$back = wp_get_referer();
	wp_safe_redirect( $back ? $back : admin_url( 'options-general.php?page=sgnl-cache' ) );
	exit;
} );

add_action( 'admin_notices', function () {
	$m = get_transient( 'sgnl_cache_msg_' . get_current_user_id() );
	if ( $m ) {
		delete_transient( 'sgnl_cache_msg_' . get_current_user_id() );
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $m ) . '</p></div>';
	}
} );

add_action( 'admin_post_sgnl_cache_settings', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Dafür fehlt die Berechtigung.', 'sgnl-core' ) );
	}
	check_admin_referer( 'sgnl_cache_settings' );
	$on = ! empty( $_POST['sgnl_cache_enabled'] ) ? '1' : '0';
	update_option( 'sgnl_cache_enabled', $on );
	if ( '1' === $on ) {
		sgnl_cache_prepare_dir();
	} else {
		sgnl_cache_purge();
	}
	$ok = sgnl_cache_write_htaccess( '1' === $on );
	update_option( 'sgnl_cache_rules', $ok ? ( '1' === $on ? SGNL_CACHE_RULES_VERSION : 0 ) : -2, false );
	update_option( 'sgnl_cache_htaccess_ok', $ok ? 1 : 0, false );
	if ( function_exists( 'sgnl_log' ) ) {
		sgnl_log( 'einstellungen', 'cache_toggled', '1' === $on ? __( 'Seiten-Cache eingeschaltet', 'sgnl-core' ) : __( 'Seiten-Cache ausgeschaltet', 'sgnl-core' ) );
	}
	wp_safe_redirect( admin_url( 'options-general.php?page=sgnl-cache&saved=1' ) );
	exit;
} );

/**
 * Prüfen, wer ausliefert: Testseite anlegen und von außen abrufen.
 *
 * @return string 'apache' | 'php' | 'aus' | 'fehler'
 */
function sgnl_cache_selftest() {
	if ( ! sgnl_cache_enabled() ) {
		return 'aus';
	}
	$uri  = trailingslashit( (string) wp_parse_url( home_url( '/sgnl-cache-test/' ), PHP_URL_PATH ) );
	$host = (string) wp_parse_url( home_url(), PHP_URL_HOST ) . ( wp_parse_url( home_url(), PHP_URL_PORT ) ? ':' . wp_parse_url( home_url(), PHP_URL_PORT ) : '' );
	$mark = 'sgnl-cache-test-' . wp_generate_password( 10, false );
	$out  = 'fehler';
	$days = array_unique( array( wp_date( 'Ymd' ), gmdate( 'Ymd' ), gmdate( 'Ymd', time() + DAY_IN_SECONDS ), gmdate( 'Ymd', time() - DAY_IN_SECONDS ) ) );
	$files = array();
	foreach ( $days as $d ) {
		$f = sgnl_cache_file( $uri, $host, $d );
		if ( $f && sgnl_cache_put( $f, '<!doctype html><html><body>' . $mark . '</body></html>' ) ) {
			$files[] = $f;
		}
	}
	$r = wp_remote_get( home_url( '/sgnl-cache-test/' ), array( 'timeout' => 10, 'redirection' => 0, 'sslverify' => false, 'cookies' => array() ) );
	if ( ! is_wp_error( $r ) && false !== strpos( (string) wp_remote_retrieve_body( $r ), $mark ) ) {
		$out = 'HIT-PHP' === wp_remote_retrieve_header( $r, 'x-sgnl-cache' ) ? 'php' : 'apache';
	}
	foreach ( $files as $f ) {
		@unlink( $f ); // phpcs:ignore
		@rmdir( dirname( $f ) ); // phpcs:ignore
	}
	update_option( 'sgnl_cache_selftest', array( 'result' => $out, 'time' => time() ), false );
	return $out;
}

/** Seite ausgeben. */
function sgnl_cache_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification
	$test = isset( $_GET['test'] ) ? sgnl_cache_selftest() : null;
	$last = get_option( 'sgnl_cache_selftest' );
	$on   = sgnl_cache_enabled();
	$res  = null !== $test ? $test : ( is_array( $last ) ? $last['result'] : '' );
	$texts = array(
		'apache' => array( 'ok', __( 'Bestens: Der Server liefert gecachte Seiten direkt aus – ganz ohne PHP und Datenbank.', 'sgnl-core' ) ),
		'php'    => array( 'ok', __( 'Gecachte Seiten werden vom Plugin ausgeliefert (die .htaccess-Regeln greifen auf diesem Server nicht). Schon deutlich schneller, aber nicht ganz so schnell wie direkt über den Server.', 'sgnl-core' ) ),
		'fehler' => array( 'warn', __( 'Der Test konnte die Testseite nicht abrufen (der Server erreicht sich evtl. nicht selbst). Ob der Cache greift, siehst du im Quelltext einer Seite (ohne Anmeldung) ganz unten: „SG Neptun Seiten-Cache“.', 'sgnl-core' ) ),
		'aus'    => array( 'warn', __( 'Der Cache ist ausgeschaltet.', 'sgnl-core' ) ),
	);
	?>
	<div class="wrap sgnl-cache">
		<style>.sgnl-cache .card{max-width:760px}.sgnl-cache .ok{color:#007017;font-weight:600}.sgnl-cache .warn{color:#996800}</style>
		<h1><?php esc_html_e( 'Seiten-Cache', 'sgnl-core' ); ?></h1>
		<?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Gespeichert.', 'sgnl-core' ); ?></p></div>
		<?php endif; ?>
		<div class="card">
			<p><?php esc_html_e( 'Besucher ohne Anmeldung bekommen fertige Seiten statt frisch gebauter – das macht die Website deutlich schneller. Angemeldete Benutzer (also auch du) sehen immer den aktuellen Stand und merken vom Cache nichts.', 'sgnl-core' ); ?></p>
			<p><?php esc_html_e( 'Der Cache leert sich automatisch, sobald etwas geändert wird (Seiten, Beiträge, Termine, Tabellen, Personen, Menüs, Einstellungen, Updates) und spätestens um Mitternacht. Formulare mit persönlichen Daten werden nie gecacht.', 'sgnl-core' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'sgnl_cache_settings' ); ?>
				<input type="hidden" name="action" value="sgnl_cache_settings">
				<p><label><input type="checkbox" name="sgnl_cache_enabled" value="1" <?php checked( $on ); ?>> <strong><?php esc_html_e( 'Seiten-Cache einschalten', 'sgnl-core' ); ?></strong></label></p>
				<p><button class="button button-primary"><?php esc_html_e( 'Speichern', 'sgnl-core' ); ?></button></p>
			</form>
		</div>
		<?php if ( $on ) : ?>
			<div class="card">
				<h2><?php esc_html_e( 'Status', 'sgnl-core' ); ?></h2>
				<p><?php echo esc_html( sprintf(
					/* translators: %d: Anzahl */
					_n( 'Heute %d Seite im Cache.', 'Heute %d Seiten im Cache.', sgnl_cache_count(), 'sgnl-core' ),
					sgnl_cache_count()
				) ); ?></p>
				<?php if ( ! get_option( 'sgnl_cache_htaccess_ok', 1 ) ) : ?>
					<p class="warn"><?php esc_html_e( 'Die .htaccess konnte nicht geschrieben werden – die Seiten kommen deshalb über das Plugin (etwas langsamer).', 'sgnl-core' ); ?></p>
				<?php endif; ?>
				<?php if ( $res && isset( $texts[ $res ] ) ) : ?>
					<p class="<?php echo esc_attr( $texts[ $res ][0] ); ?>"><?php echo esc_html( $texts[ $res ][1] ); ?></p>
				<?php endif; ?>
				<p>
					<a class="button" href="<?php echo esc_url( admin_url( 'options-general.php?page=sgnl-cache&test=1' ) ); ?>"><?php esc_html_e( 'Auslieferung testen', 'sgnl-core' ); ?></a>
					<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sgnl_cache_purge' ), 'sgnl_cache_purge' ) ); ?>"><?php esc_html_e( 'Cache jetzt leeren', 'sgnl-core' ); ?></a>
				</p>
			</div>
		<?php endif; ?>
	</div>
	<?php
}
