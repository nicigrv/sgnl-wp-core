<?php
/**
 * Dokumente immer in einem neuen Tab öffnen.
 *
 * Jeder Link auf ein Dokument (PDF, Word, Excel, PowerPoint, OpenDocument, ZIP …),
 * auf eine Datei aus der Mediathek (außer Bildern) oder auf den Terminplan als PDF
 * bekommt target="_blank" – auf allen Seiten, egal ob er aus einem Beitrag, einem
 * Block, dem Theme oder einem Widget kommt.
 *
 * - Serverseitig: die fertige Seite wird einmal durchgesehen (läuft vor dem Seiten-Cache,
 *   der Cache speichert also schon die korrigierten Links).
 * - Im Browser: ein kleines Skript fängt zusätzlich Links ab, die erst später per
 *   JavaScript entstehen (Live-Bereich, Vereinsdatenbank im Rahmen).
 *
 * @package sgnl-core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Dateiendungen, die als Dokument gelten. */
const SGNL_DOC_EXT = 'pdf|docx?|docm|dotx?|xlsx?|xlsm|xltx?|pptx?|ppsx?|odt|ods|odp|odg|rtf|csv|txt|zip|rar|7z|epub';

/**
 * Ist das ein Link auf ein Dokument?
 *
 * @param string $url Adresse.
 * @return bool
 */
function sgnl_is_doc_url( $url ) {
	$url = trim( html_entity_decode( (string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	if ( '' === $url || preg_match( '#^(\#|mailto:|tel:|sms:|javascript:|data:)#i', $url ) ) {
		return false;
	}
	// Endung im Pfad oder in einem Parameter (…/download.php?datei=plan.pdf)
	if ( preg_match( '#\.(' . SGNL_DOC_EXT . ')(?=$|[?\#&/;])#i', $url ) ) {
		return true;
	}
	// Terminplan als PDF
	if ( preg_match( '#[?&]sgnl-terminplan=pdf(&|\#|$)#i', $url ) ) {
		return true;
	}
	// Dateien aus der Mediathek – Bilder und Videos ausgenommen (die öffnen z. B. in der Galerie)
	if ( false !== stripos( $url, '/wp-content/uploads/' ) && sgnl_is_own_host( $url ) ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return ! preg_match( '#\.(jpe?g|png|gif|webp|avif|svg|heic|bmp|ico|mp4|m4v|webm|mov|mp3|m4a|ogg|wav)$#i', $path ) && (bool) preg_match( '#\.[a-z0-9]{2,5}$#i', $path );
	}
	return false;
}

/**
 * Alle Dokument-Links in einem HTML-Stück auf "neuer Tab" stellen.
 *
 * @param string $html HTML.
 * @return string
 */
function sgnl_doc_links_filter( $html ) {
	if ( ! is_string( $html ) || '' === $html || false === stripos( $html, '<a' ) || ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
		return $html;
	}
	$p       = new WP_HTML_Tag_Processor( $html );
	$changed = false;
	while ( $p->next_tag( 'A' ) ) {
		$href = $p->get_attribute( 'href' );
		if ( ! is_string( $href ) || null !== $p->get_attribute( 'download' ) ) {
			continue;
		}
		$doc = sgnl_is_doc_url( $href ) || $p->has_class( 'sgnl-doc' );
		if ( ! $doc ) {
			continue;
		}
		if ( '_blank' !== strtolower( (string) $p->get_attribute( 'target' ) ) ) {
			$p->set_attribute( 'target', '_blank' );
			$changed = true;
		}
		$rel  = strtolower( (string) $p->get_attribute( 'rel' ) );
		$rels = preg_split( '/\s+/', trim( $rel ) );
		if ( ! in_array( 'noopener', $rels, true ) ) {
			$p->set_attribute( 'rel', trim( $rel . ' noopener' ) );
			$changed = true;
		}
	}
	return $changed ? $p->get_updated_html() : $html;
}

/**
 * Das Skript für den Browser (auch für die Vereinsdatenbank im Rahmen).
 *
 * @return string <script>…</script>
 */
function sgnl_doc_links_script() {
	$js = '(function(){var re=/\.(' . SGNL_DOC_EXT . ')(?=$|[?#&\/;])/i,img=/\.(jpe?g|png|gif|webp|avif|svg|heic|bmp|ico|mp4|m4v|webm|mov|mp3|m4a|ogg|wav)$/i;'
		. 'function doc(a){var h=a.getAttribute("href")||"";if(!h||/^(#|mailto:|tel:|sms:|javascript:|data:)/i.test(h)||a.hasAttribute("download"))return false;'
		. 'if(a.classList.contains("sgnl-doc")||re.test(h)||/[?&]sgnl-terminplan=pdf/i.test(h))return true;'
		. 'try{var u=new URL(a.href,location.href);return u.host===location.host&&u.pathname.indexOf("/wp-content/uploads/")>-1&&!img.test(u.pathname)&&/\.[a-z0-9]{2,5}$/i.test(u.pathname)}catch(e){return false}}'
		. 'function fix(ev){var a=ev.target&&ev.target.closest?ev.target.closest("a[href]"):null;if(!a||!doc(a))return;'
		. 'if(a.target!=="_blank")a.target="_blank";if(!/\bnoopener\b/i.test(a.rel))a.rel=(a.rel+" noopener").trim()}'
		. 'document.addEventListener("click",fix,true);document.addEventListener("auxclick",fix,true);document.addEventListener("keydown",function(e){if(e.key==="Enter")fix(e)},true)})();';
	return '<script id="sgnl-doc-links">' . $js . '</script>';
}

/* Fertige Seite durchsehen – Puffer startet nach dem des Seiten-Caches, läuft also vorher. */
add_action( 'template_redirect', function () {
	if ( is_admin() || is_feed() || is_robots() || is_trackback() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! apply_filters( 'sgnl_doc_links', true ) ) {
		return;
	}
	ob_start( function ( $html, $phase = PHP_OUTPUT_HANDLER_FINAL ) {
		static $buf = '';
		$buf .= $html;
		if ( ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) ) {
			return '';
		}
		$out = $buf;
		$buf = '';
		foreach ( headers_list() as $h ) {
			if ( 0 === stripos( $h, 'content-type:' ) && false === stripos( $h, 'text/html' ) ) {
				return $out;
			}
		}
		return sgnl_doc_links_filter( $out );
	} );
}, PHP_INT_MAX );

/* Zusätzlich für Links, die erst später im Browser entstehen */
add_action( 'wp_footer', function () {
	if ( apply_filters( 'sgnl_doc_links', true ) ) {
		echo sgnl_doc_links_script(); // phpcs:ignore WordPress.Security.EscapeOutput
	}
}, 99 );
