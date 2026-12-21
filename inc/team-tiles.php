<?php
/**
 * Team-Karten (Vorstand, Trainerteam, Ansprechpartner).
 *
 * Gilt für jede Gruppe mit der Klasse „sgnl-team“ (so sind die Seiten Vorstand und
 * Trainerteam gebaut) und für den Block „Personen“. Die Seiten müssen dafür nicht
 * umgebaut werden – die Karten werden beim Ausliefern angepasst.
 *
 * Darstellung (Personen → Darstellung):
 * - „Startblock“ (Standard): Farbband je Bereich (Vorstand blau-dunkel, Trainer blau,
 *   Jugend rot) mit Beschriftung, rundes Foto ragt ins Band, Name, Aufgabe, Knopf
 *   (E-Mail bzw. bei Trainern „Trainingszeiten“)
 * - „Bahnkarte“: quer, Foto links, Aufgaben als Schilder, Bahnleine oben
 * - „Klassisch“: unverändert wie im Theme
 * Immer: ohne Foto Initialen statt leerer Fläche; Karte ohne Foto, aber mit Knopf
 * (z. B. „Dein Platz“) wird zu einem breiten Aufruf.
 *
 * @package sgnl-core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gewählte Darstellung.
 *
 * @return string start|bahn|classic
 */
function sgnl_team_style() {
	$s = (string) get_option( 'sgnl_team_style', 'start' );
	return in_array( $s, array( 'start', 'bahn', 'classic' ), true ) ? $s : 'start';
}

add_action( 'init', function () {
	wp_register_style( 'sgnl-team', SGNL_CORE_URL . 'assets/team.css', array(), sgnl_core_ver( 'assets/team.css' ) );
} );

// Im Kopf laden, wenn die Seite Team-Karten enthält (sonst erst beim Ausgeben)
add_action( 'wp_enqueue_scripts', function () {
	$p = is_singular() ? get_post() : null;
	if ( 'classic' !== sgnl_team_style() && $p && ( false !== strpos( $p->post_content, 'sgnl-team' ) || has_block( 'sgnl/people', $p ) ) ) {
		wp_enqueue_style( 'sgnl-team' );
	}
} );

/**
 * Initialen eines Namens.
 *
 * @param string $name Name.
 * @return string
 */
function sgnl_team_initials( $name ) {
	$name  = trim( preg_replace( '/[^\p{L}\s\-]/u', '', (string) $name ) );
	$parts = preg_split( '/[\s\-]+/u', $name, -1, PREG_SPLIT_NO_EMPTY );
	if ( ! $parts ) {
		return '';
	}
	$i = mb_substr( $parts[0], 0, 1 ) . ( count( $parts ) > 1 ? mb_substr( end( $parts ), 0, 1 ) : '' );
	return mb_strtoupper( $i );
}

/**
 * Aufgaben-Text in einzelne Teile zerlegen.
 *
 * @param string $text „1. Mannschaft / Schwimmschule“.
 * @return string[]
 */
function sgnl_team_tags( $text ) {
	$text = trim( html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	if ( '' === $text ) {
		return array();
	}
	$parts = preg_split( '#\s+(?:/|·|\||&|und)\s+|\s*,\s*#u', $text );
	return array_values( array_filter( array_map( 'trim', $parts ), 'strlen' ) );
}

/**
 * Bereich einer Karte (für Farbe und Beschriftung des Bands).
 *
 * @param string $role Aufgabe.
 * @param string $hint Bereich der ganzen Übersicht (vorstand|trainer|'' = unbekannt).
 * @return string vorstand|trainer|jugend
 */
function sgnl_team_kind( $role, $hint = '' ) {
	if ( preg_match( '/jugend/iu', $role ) ) {
		return 'jugend';
	}
	if ( 'trainer' === $hint || preg_match( '/mannschaft|bambini|schwimmschule|masters|trainer|übungsleit|kraul|wettkampf/iu', $role ) ) {
		return 'trainer';
	}
	return 'vorstand';
}

/**
 * Bereich der Übersicht aus der aktuellen Seite (Titel/Adresse enthält „Trainer“).
 *
 * @return string trainer|''
 */
function sgnl_team_page_hint() {
	$p = get_post();
	if ( $p && preg_match( '/trainer|übungsleit/iu', $p->post_title . ' ' . $p->post_name ) ) {
		return 'trainer';
	}
	return '';
}

/**
 * Beschriftungen der Bänder.
 *
 * @return string[]
 */
function sgnl_team_kind_labels() {
	return apply_filters( 'sgnl_team_kind_labels', array(
		'vorstand' => __( 'Vorstand', 'sgnl-core' ),
		'trainer'  => __( 'Trainerteam', 'sgnl-core' ),
		'jugend'   => __( 'Jugend', 'sgnl-core' ),
	) );
}

/**
 * Team-Karten in einer fertig ausgegebenen Gruppe umbauen.
 *
 * @param string $html HTML der Gruppe (äußerstes Element hat die Klasse sgnl-team).
 * @param string $hint Bereich (vorstand|trainer|'' = aus der Seite bzw. Aufgabe erkennen).
 * @return string
 */
function sgnl_team_tiles( $html, $hint = '' ) {
	$style = sgnl_team_style();
	if ( 'classic' === $style || ! apply_filters( 'sgnl_team_tiles', true ) || false === strpos( $html, 'sgnl-team' ) || ! class_exists( 'DOMDocument' ) ) {
		return $html;
	}
	$hint = '' !== $hint ? $hint : sgnl_team_page_hint();
	$doc  = new DOMDocument();
	$prev = libxml_use_internal_errors( true );
	$ok   = $doc->loadHTML( '<?xml encoding="utf-8"?><div id="sgnl-team-wrap">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
	libxml_clear_errors();
	libxml_use_internal_errors( $prev );
	if ( ! $ok ) {
		return $html;
	}
	$xp   = new DOMXPath( $doc );
	$wrap = $doc->getElementById( 'sgnl-team-wrap' );
	if ( ! $wrap ) {
		return $html;
	}
	$has = function ( DOMElement $el, $class ) {
		return in_array( $class, preg_split( '/\s+/', (string) $el->getAttribute( 'class' ) ), true );
	};
	$add = function ( DOMElement $el, $class ) use ( $has ) {
		if ( ! $has( $el, $class ) ) {
			$el->setAttribute( 'class', trim( $el->getAttribute( 'class' ) . ' ' . $class ) );
		}
	};
	$labels   = sgnl_team_kind_labels();
	$training = null;
	$changed  = false;
	foreach ( $xp->query( './/div[contains(concat(" ", normalize-space(@class), " "), " sgnl-team ")]', $wrap ) as $team ) {
		if ( $has( $team, 'sgnl-team--bahn' ) || $has( $team, 'sgnl-team--start' ) ) {
			continue;
		}
		$add( $team, 'sgnl-team--tiles' );
		$add( $team, 'sgnl-team--' . $style );
		$changed = true;
		foreach ( iterator_to_array( $team->childNodes ) as $card ) {
			if ( ! $card instanceof DOMElement || 'div' !== $card->nodeName ) {
				continue;
			}
			$add( $card, 'sgnl-tile' );
			$fig  = $xp->query( './/figure', $card )->item( 0 );
			$h3   = $xp->query( './/h3|.//h4', $card )->item( 0 );
			$btns = $xp->query( './/*[contains(concat(" ", normalize-space(@class), " "), " wp-block-buttons ")]', $card )->item( 0 );
			// Aufruf („Dein Platz“): kein Foto, aber ein Knopf
			if ( ! $fig && $btns ) {
				$add( $card, 'sgnl-tile--cta' );
				continue;
			}
			if ( $fig ) {
				$add( $fig, 'sgnl-tile__img' );
			} elseif ( $h3 ) {
				// Ohne Foto: Initialen
				$fig = $doc->createElement( 'figure' );
				$fig->setAttribute( 'class', 'sgnl-tile__img sgnl-tile__img--initialen' );
				$fig->setAttribute( 'aria-hidden', 'true' );
				$fig->appendChild( $doc->createTextNode( sgnl_team_initials( $h3->textContent ) ) );
				$h3->parentNode->insertBefore( $fig, $h3 );
			}
			$role = '';
			if ( $h3 ) {
				$add( $h3, 'sgnl-tile__name' );
				// Erster kurzer Absatz nach dem Namen = Aufgaben → einzelne Schilder
				for ( $n = $h3->nextSibling; $n; $n = $n->nextSibling ) {
					if ( ! $n instanceof DOMElement ) {
						continue;
					}
					if ( 'p' === $n->nodeName && ! $xp->query( './/a', $n )->length && mb_strlen( trim( $n->textContent ) ) <= 80 && ! $has( $n, 'sgnl-person__tel' ) ) {
						$role = trim( $n->textContent );
						$tags = sgnl_team_tags( $role );
						if ( $tags ) {
							while ( $n->firstChild ) {
								$n->removeChild( $n->firstChild );
							}
							$add( $n, 'sgnl-tile__tags' );
							foreach ( $tags as $t ) {
								$s = $doc->createElement( 'span' );
								$s->setAttribute( 'class', 'sgnl-tag' );
								$s->appendChild( $doc->createTextNode( $t ) );
								$n->appendChild( $s );
								$n->appendChild( $doc->createTextNode( ' ' ) );
							}
						}
					}
					break;
				}
			}
			if ( 'start' === $style ) {
				// Farbband mit Bereich
				$kind = sgnl_team_kind( $role, $hint );
				$add( $card, 'sgnl-tile--' . $kind );
				$band = $doc->createElement( 'span' );
				$band->setAttribute( 'class', 'sgnl-tile__band' );
				$band->appendChild( $doc->createTextNode( $labels[ $kind ] ?? '' ) );
				$card->insertBefore( $band, $card->firstChild );
				// Trainer ohne E-Mail-Knopf: Knopf „Trainingszeiten“
				if ( ! $btns && 'trainer' === $kind ) {
					if ( null === $training ) {
						$training = function_exists( 'sgnl_training_page_url' ) ? (string) sgnl_training_page_url() : '';
					}
					if ( '' !== $training ) {
						$a = $doc->createElement( 'a' );
						$a->setAttribute( 'class', 'sgnl-tile__link' );
						$a->setAttribute( 'href', $training );
						$a->appendChild( $doc->createTextNode( __( 'Trainingszeiten', 'sgnl-core' ) ) );
						$card->appendChild( $a );
					}
				}
			}
			if ( $btns ) {
				$add( $btns, 'sgnl-tile__actions' );
			}
		}
	}
	if ( ! $changed ) {
		return $html;
	}
	wp_enqueue_style( 'sgnl-team' );
	$out = '';
	foreach ( $wrap->childNodes as $c ) {
		$out .= $doc->saveHTML( $c );
	}
	return $out;
}

// Gruppen-Blöcke mit der Klasse „sgnl-team“ (Seiten Vorstand, Trainerteam …)
add_filter( 'render_block', function ( $html, $block ) {
	if ( is_admin() || 'core/group' !== ( $block['blockName'] ?? '' ) || false === strpos( (string) ( $block['attrs']['className'] ?? '' ), 'sgnl-team' ) ) {
		return $html;
	}
	return sgnl_team_tiles( $html );
}, 20, 2 );

/* -------------------------------------------------------------------------
 * Einstellung: Personen → Darstellung
 * ---------------------------------------------------------------------- */
add_action( 'admin_menu', function () {
	add_submenu_page( 'edit.php?post_type=sgnl_person', __( 'Darstellung der Team-Karten', 'sgnl-core' ), __( 'Darstellung', 'sgnl-core' ), 'edit_pages', 'sgnl-team-style', 'sgnl_team_style_page' );
} );

add_action( 'admin_post_sgnl_team_style', function () {
	if ( ! current_user_can( 'edit_pages' ) ) {
		wp_die( esc_html__( 'Keine Berechtigung.', 'sgnl-core' ) );
	}
	check_admin_referer( 'sgnl_team_style' );
	$s = sanitize_key( $_POST['style'] ?? 'start' );
	update_option( 'sgnl_team_style', in_array( $s, array( 'start', 'bahn', 'classic' ), true ) ? $s : 'start' );
	if ( function_exists( 'sgnl_cache_purge_later' ) ) {
		sgnl_cache_purge_later();
	}
	wp_safe_redirect( admin_url( 'edit.php?post_type=sgnl_person&page=sgnl-team-style&saved=1' ) );
	exit;
} );

/** Seite: Darstellung wählen. */
function sgnl_team_style_page() {
	$cur  = sgnl_team_style();
	$opts = array(
		'start'   => array( __( 'Startblock', 'sgnl-core' ), __( 'Farbband je Bereich (Vorstand, Trainerteam, Jugend), rundes Foto, darunter Name, Aufgabe und Knopf. 4 Karten nebeneinander, auf dem Handy 2.', 'sgnl-core' ) ),
		'bahn'    => array( __( 'Bahnkarte', 'sgnl-core' ), __( 'Quer: Foto links, rechts Name und Aufgaben als Schilder, Bahnleine oben. 3 nebeneinander, auf dem Handy 1.', 'sgnl-core' ) ),
		'classic' => array( __( 'Klassisch', 'sgnl-core' ), __( 'Wie bisher im Theme (große runde Fotos, 3 nebeneinander).', 'sgnl-core' ) ),
	);
	echo '<div class="wrap"><h1>' . esc_html__( 'Darstellung der Team-Karten', 'sgnl-core' ) . '</h1>';
	if ( isset( $_GET['saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Gespeichert.', 'sgnl-core' ) . '</p></div>';
	}
	echo '<p>' . esc_html__( 'Gilt für alle Team-Karten der Website (z. B. Vorstand und Trainerteam) und den Block „Personen“. Die Seiten selbst bleiben unverändert.', 'sgnl-core' ) . '</p>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'sgnl_team_style' );
	echo '<input type="hidden" name="action" value="sgnl_team_style"><fieldset>';
	foreach ( $opts as $k => $o ) {
		echo '<p><label><input type="radio" name="style" value="' . esc_attr( $k ) . '" ' . checked( $cur, $k, false ) . '> <strong>' . esc_html( $o[0] ) . '</strong> – ' . esc_html( $o[1] ) . '</label></p>';
	}
	echo '</fieldset>';
	submit_button();
	echo '</form></div>';
}
