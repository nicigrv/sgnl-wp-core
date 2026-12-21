<?php
/**
 * Team-Kacheln „Bahnkarte“ (Vorstand, Trainerteam, Ansprechpartner).
 *
 * Gilt für jede Gruppe mit der Klasse „sgnl-team“ (so sind die Seiten Vorstand und
 * Trainerteam gebaut) und für den Block „Personen“. Die Seiten müssen dafür nicht
 * umgebaut werden – die Karten werden beim Ausliefern angepasst:
 * - quer: Foto links (abgerundetes Quadrat), rechts Name, Aufgaben als Schilder, E-Mail
 * - Bahnleine als farbiger Streifen oben auf jeder Karte
 * - ohne Foto: Initialen in Vereinsblau statt leerer Fläche
 * - „1. Mannschaft / Schwimmschule“ wird zu zwei Schildern
 * - Karten ohne Foto, aber mit Knopf (z. B. „Dein Platz“) werden zu einem breiten Aufruf
 *
 * @package sgnl-core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'init', function () {
	wp_register_style( 'sgnl-team', SGNL_CORE_URL . 'assets/team.css', array(), sgnl_core_ver( 'assets/team.css' ) );
} );

// Im Kopf laden, wenn die Seite Team-Karten enthält (sonst erst beim Ausgeben)
add_action( 'wp_enqueue_scripts', function () {
	$p = is_singular() ? get_post() : null;
	if ( $p && ( false !== strpos( $p->post_content, 'sgnl-team' ) || has_block( 'sgnl/people', $p ) ) ) {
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
 * Aufgaben-Text in einzelne Schilder teilen.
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
 * Team-Karten in einer fertig ausgegebenen Gruppe umbauen.
 *
 * @param string $html HTML der Gruppe (äußerstes Element hat die Klasse sgnl-team).
 * @return string
 */
function sgnl_team_tiles( $html ) {
	if ( ! apply_filters( 'sgnl_team_tiles', true ) || false === strpos( $html, 'sgnl-team' ) || ! class_exists( 'DOMDocument' ) ) {
		return $html;
	}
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
	$changed = false;
	foreach ( $xp->query( './/div[contains(concat(" ", normalize-space(@class), " "), " sgnl-team ")]', $wrap ) as $team ) {
		if ( $has( $team, 'sgnl-team--bahn' ) ) {
			continue;
		}
		$add( $team, 'sgnl-team--bahn' );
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
			if ( $h3 ) {
				$add( $h3, 'sgnl-tile__name' );
				// Erster kurzer Absatz nach dem Namen = Aufgaben → Schilder
				for ( $n = $h3->nextSibling; $n; $n = $n->nextSibling ) {
					if ( ! $n instanceof DOMElement ) {
						continue;
					}
					if ( 'p' === $n->nodeName && ! $xp->query( './/a', $n )->length && mb_strlen( trim( $n->textContent ) ) <= 80 && ! $has( $n, 'sgnl-person__tel' ) ) {
						$tags = sgnl_team_tags( $n->textContent );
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
