<?php
/**
 * Integrationstests für SG Neptun Funktionen (+ Theme).
 *
 * Läuft auf GitHub Actions in einer frischen WordPress-Installation:
 *   wp eval-file wp-content/plugins/sgnl-core/tests/run.php
 * Legt Testinhalte an (keine echten Daten) und prüft alle Funktionen.
 * Schreibt am Ende tests/ci/urls.txt für die HTTP- und Browser-Tests.
 *
 * @package sgnl-core
 */

require __DIR__ . '/lib.php';

/** Alle Inhalts-Streams eines PDFs entpacken */
function gzuncompress_all( $pdf ) {
	preg_match_all( '/stream\n(.*?)\nendstream/s', $pdf, $m );
	$out = '';
	foreach ( $m[1] as $s ) {
		$d    = @gzuncompress( $s ); // phpcs:ignore
		$out .= false === $d ? $s : $d;
	}
	return $out;
}
require_once SGNL_CORE_DIR . 'inc/migration/class-events-import.php';
require_once SGNL_CORE_DIR . 'inc/migration/class-gallery-setup.php';
require_once SGNL_CORE_DIR . 'inc/migration/class-db-import.php';
require_once SGNL_CORE_DIR . 'inc/class-events-pdf.php';

wp_set_current_user( 1 );
kses_remove_filters();
$urls = array();

/* =========================================================================
 * Grundlagen
 * ====================================================================== */
t_section( 'Grundlagen' );
t_ok( post_type_exists( 'sgnl_event' ), 'Inhaltstyp Termine ist registriert' );
t_ok( post_type_exists( 'sgnl_table' ), 'Inhaltstyp Tabellen ist registriert' );
t_ok( taxonomy_exists( 'sgnl_event_cat' ), 'Kategorien sind registriert' );
foreach ( array( 'wettkampf', 'veranstaltung', 'ferien', 'jugend' ) as $slug ) {
	t_ok( (bool) term_exists( $slug, 'sgnl_event_cat' ), "Standard-Kategorie {$slug} existiert" );
}
$role = get_role( 'sgnl_terminverwaltung' );
t_ok( $role && $role->has_cap( 'edit_sgnl_events' ) && ! $role->has_cap( 'edit_pages' ), 'Rolle Terminverwaltung darf Termine, aber keine Seiten bearbeiten' );
t_ok( get_role( 'administrator' )->has_cap( 'edit_others_sgnl_events' ), 'Administrator darf Termine bearbeiten' );
foreach ( array( 'sgnl/events', 'sgnl/table', 'sgnl/albums', 'sgnl/live', 'sgnl/datenbank', 'sgnl/iframe' ) as $b ) {
	t_ok( WP_Block_Type_Registry::get_instance()->is_registered( $b ), "Block {$b} ist registriert" );
}

/* =========================================================================
 * Tabellen
 * ====================================================================== */
t_section( 'Tabellen' );
$tid  = sgnl_table_create( 'Testtabelle', array( 'rows' => array( array( 'A', 'B', 'C' ), array( 'Oktober', '', '' ), array( '1', '<a href="https://example.org">x</a>', '3' ) ), 'head' => true ) );
$html = sgnl_table_render( $tid );
t_has( $html, '<thead>', 'Kopfzeile wird ausgegeben' );
t_has( $html, 'is-group-row', 'Zwischenüberschrift (nur erste Zelle) wird erkannt' );
t_has( $html, 'href="https://example.org"', 'Links in Zellen bleiben erhalten' );
$csv = sgnl_table_parse_csv( "\xEF\xBB\xBFDatum;Name\n01.02.;Test \"A\"\n" );
t_eq( count( $csv ), 2, 'CSV mit BOM und Semikolon wird gelesen' );

/* =========================================================================
 * Termine: Daten, Datum, Kategorien, mehrere am selben Tag
 * ====================================================================== */
t_section( 'Termine' );
$a = t_event( 'Test A', array( 'start' => t_day( 10 ), 'end' => t_day( 11 ), 'start_time' => '08:30', 'end_time' => '25:00', 'ort' => 'Lampertheim' ) );
$e = sgnl_event_get( $a );
t_eq( $e['start_time'], '08:30', 'Uhrzeit wird gespeichert' );
t_eq( $e['end_time'], '', 'Ungültige Uhrzeit wird verworfen' );
$b = t_event( 'Test B', array( 'start' => t_day( 10 ), 'end' => t_day( 5 ) ) );
t_eq( sgnl_event_get( $b )['end'], '', 'Ende vor Beginn wird verworfen' );
$c = t_event( 'Test C', array( 'start' => '2026-02-30' ) );
t_eq( sgnl_event_get( $c )['start'], '', 'Ungültiges Datum wird verworfen' );
t_eq( sgnl_event_date_label( array( 'start' => '2026-09-26', 'end' => '2026-09-27' ) ), '26.09. – 27.09.', 'Zeitraum im Jahr' );
t_eq( sgnl_event_date_label( array( 'start' => '2026-12-30', 'end' => '2027-01-02' ) ), '30.12.2026 – 02.01.2027', 'Zeitraum über den Jahreswechsel' );

// Mehrere Termine am selben Tag und Ort
$same1 = t_event( 'Bezirksmeisterschaften Masters', array( 'start' => t_day( 40 ), 'ort' => 'Viernheim' ) );
$same2 = t_event( 'Kreismeisterschaften', array( 'start' => t_day( 40 ), 'ort' => 'Viernheim' ) );
$up    = wp_list_pluck( sgnl_events_query( 'upcoming' ), 'id' );
t_ok( in_array( $same1, $up, true ) && in_array( $same2, $up, true ), 'Zwei Termine am selben Tag und Ort erscheinen beide' );

// Ohne Unterlagen + Kategorien
$fer  = t_event( 'Herbstferien Test', array( 'start' => t_day( -20 ), 'end' => t_day( -10 ) ), 'ferien' );
$jug  = t_event( 'Jugendtreff Test', array( 'start' => t_day( -5 ) ), 'jugend' );
$wk   = t_event( 'Alter Wettkampf Test', array( 'start' => t_day( -5 ), 'protokoll' => 'https://example.org/p.pdf' ), 'wettkampf' );
$none = t_event( 'Ohne Kategorie Test', array( 'start' => t_day( -5 ) ), '' );
$year = (int) substr( t_day( -5 ), 0, 4 );
$arch = wp_list_pluck( sgnl_events_query( 'archive', $year ), 'id' );
t_ok( in_array( $wk, $arch, true ), 'Vergangener Wettkampf steht im Archiv' );
t_ok( in_array( $none, $arch, true ), 'Termin ohne Kategorie steht im Archiv' );
t_ok( ! in_array( $jug, $arch, true ), 'Jugendtermin wird nach dem Termin ausgeblendet' );
t_ok( ! in_array( $fer, $arch, true ), 'Ferien werden nach dem Termin ausgeblendet' );
$fut = t_event( 'Ferien kommend Test', array( 'start' => t_day( 20 ), 'end' => t_day( 30 ) ), 'ferien' );
t_ok( in_array( $fut, wp_list_pluck( sgnl_events_query( 'upcoming' ), 'id' ), true ), 'Kommende Ferien ohne Unterlagen stehen im Terminplan' );
t_ok( in_array( $fut, wp_list_pluck( sgnl_events_query( 'upcoming', 0, array( 'ferien' ) ), 'id' ), true ), 'Filter nach Kategorie (Ferien)' );
t_ok( ! in_array( $a, wp_list_pluck( sgnl_events_query( 'upcoming', 0, array( 'ferien' ) ), 'id' ), true ), 'Filter schließt andere Kategorien aus' );

// Verknüpfung mit dem Anmeldeportal (Portal-Antworten werden hier vorgetäuscht)
t_eq( sgnl_anmeldung_normalisieren( '21' ), 'https://sgnl-portal.de/event?id=21', 'Event-Nummer wird zum Portal-Link' );
t_eq( sgnl_anmeldung_normalisieren( 'https://sgnl-portal.de/event.php?id=7&x=1' ), 'https://sgnl-portal.de/event?id=7', 'Alter Portal-Link wird zur kurzen Adresse' );
t_eq( sgnl_anmeldung_normalisieren( 'example.org/anmeldung' ), 'https://example.org/anmeldung', 'Fremder Link bleibt erhalten' );
t_eq( sgnl_portal_event_id( 'https://example.org/event?id=3' ), 0, 'Fremde Seite ist kein Portal-Event' );
$GLOBALS['sgnl_t_portal'] = array(
	21 => array( 200, array( 'status' => 'offen', 'name' => 'Schwimmkurs', 'kurs_nummer' => 'SK-27-01' ) ),
	22 => array( 200, array( 'status' => 'bald', 'anmeldung_start' => '2030-03-01T10:00:00+01:00' ) ),
	23 => array( 200, array( 'status' => 'geschlossen' ) ),
	24 => array( 404, array() ),
	25 => array( 200, array( 'status' => 'voll' ) ),
);
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( preg_match( '#sgnl-portal\.de/api_event\?id=(\d+)#', $url, $m ) && isset( $GLOBALS['sgnl_t_portal'][ (int) $m[1] ] ) ) {
		list( $code, $body ) = $GLOBALS['sgnl_t_portal'][ (int) $m[1] ];
		return array( 'headers' => array(), 'body' => wp_json_encode( $body ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	}
	return $pre;
}, 10, 3 );
foreach ( array( 21, 22, 23, 24, 25 ) as $pid ) {
	delete_transient( 'sgnl_portal_ev_' . $pid );
}
$anm = t_event( 'Schwimmkurs Test', array( 'start' => t_day( 30 ), 'anmeldung' => '21' ) );
t_eq( sgnl_event_get( $anm )['anmeldung'], 'https://sgnl-portal.de/event?id=21', 'Anmeldung wird als Portal-Link gespeichert' );
t_has( sgnl_events_doc_links( sgnl_event_get( $anm ), true ), 'Zur Anmeldung', 'Offene Anmeldung: Knopf „Zur Anmeldung“' );
t_has( sgnl_events_doc_links( sgnl_event_get( $anm ), true ), 'is-primary', '… hervorgehoben' );
t_has( sgnl_event_anmeldung_link( array( 'anmeldung' => 'https://sgnl-portal.de/event?id=22' ) ), 'Anmeldung ab 01.03.', 'Anmeldung öffnet später: Datum steht am Knopf' );
t_eq( sgnl_event_anmeldung_link( array( 'anmeldung' => 'https://sgnl-portal.de/event?id=23' ) ), '', 'Anmeldeschluss vorbei: kein Knopf' );
t_eq( sgnl_event_anmeldung_link( array( 'anmeldung' => 'https://sgnl-portal.de/event?id=24' ) ), '', 'Nicht freigeschaltet: kein Knopf' );
t_has( sgnl_event_anmeldung_link( array( 'anmeldung' => 'https://sgnl-portal.de/event?id=25' ) ), 'Ausgebucht', 'Ausgebucht: Hinweis statt Link' );
t_eq( sgnl_event_anmeldung_link( array( 'anmeldung' => 'https://sgnl-portal.de/event?id=21', 'past' => true ) ), '', 'Vergangener Termin: kein Knopf' );
t_has( sgnl_event_anmeldung_link( array( 'anmeldung' => 'https://example.org/anmeldung' ) ), 'https://example.org/anmeldung', 'Fremder Anmelde-Link wird direkt verlinkt' );
t_has( sgnl_next_events_render( array( 'count' => 10 ) ), 'sgnl-next__anm', 'Nächste Termine zeigen den Anmelde-Knopf' );

$r = sgnl_events_render( array() );
t_has( $r, 'sgnl-events__filter', 'Kategorie-Filter wird angezeigt' );
t_has( $r, 'data-cat="ferien"', 'Termine tragen ihre Kategorie' );
t_has( $r, 'sgnl-events__tiles', 'Kachelansicht wird ausgegeben' );
t_has( $r, 'sgnl-terminplan=pdf', 'PDF-Button ist da' );
$ra = sgnl_events_render( array( 'mode' => 'archive', 'year' => $year ) );
t_not( $ra, 'Jugendtreff Test', 'Archiv-Ausgabe enthält keine Jugendtermine' );

t_section( 'Zuordnung gleicher Veranstaltungen' );
t_ok( sgnl_event_match_score( 'Bezirksmeisterschaften Masters', 'Viernheim', 'Bezirks-Masters-Meisterschaften 2026', 'Viernheim' ) >= 50, 'Bezirks-Masters wird erkannt' );
t_ok( sgnl_event_match_score( 'Kreismeisterschaften', 'Viernheim', 'Bezirks-Masters-Meisterschaften 2026', 'Viernheim' ) < 50, 'Kreismeisterschaften ≠ Bezirks-Masters (gleicher Ort)' );
t_ok( sgnl_event_match_score( 'Kreismeisterschaften', 'Viernheim', 'Kreismeisterschaften 2026 d. Kreis Bergstraße', 'Viernheim' ) >= 50, 'Kreismeisterschaften werden erkannt' );
t_ok( sgnl_event_match_score( 'Hessische (Jahrgangs-)Meisterschaften auf der Kurzbahn', 'Wiesbaden', 'Hessische Kurzbahnmeisterschaften 2026', 'Wiesbaden' ) >= 50, 'Hessische Kurzbahn wird erkannt' );

/* =========================================================================
 * Übernahme Terminplan- und Archiv-Tabellen
 * ====================================================================== */
t_section( 'Übernahme aus Tabellen' );
$fmt   = function ( $ymd ) {
	return substr( $ymd, 8, 2 ) . '.' . substr( $ymd, 5, 2 ) . '.';
};
$d1    = t_day( 35 );
$d2    = t_day( 41 );
$d3    = t_day( 45 );
$d4    = t_day( 50 );
$d5    = t_day( 60 );
$tp    = sgnl_table_create( 'Terminplan', array(
	'head' => true,
	'rows' => array(
		array( 'Datum', 'Veranstaltung', 'Ort', 'Bahn', 'Mannschaften', 'Ausschreibung' ),
		array( sgnl_month_name( (int) substr( $d1, 5, 2 ) ), '', '', '', '', '' ),
		array( $fmt( $d1 ), 'Sprintpokal Test', 'Worms', '25 m', '1. Mannschaft', '<a href="https://example.org/ausschreibung-sprint.pdf">Ausschreibung</a>' ),
		array( $fmt( $d2 ), 'Bezirksmeisterschaften Masters', 'Viernheim', '25 m', 'Masters', '' ),
		array( $fmt( $d2 ), 'Kreismeisterschaften', 'Viernheim', '25 m', 'Alle WK-Mannschaften', '' ),
		array( $fmt( $d3 ), 'Halloweenparty', 'Vereinsheim', '', 'Jugend', '' ),
		array( $fmt( $d4 ) . ' - ' . $fmt( $d5 ), 'Herbstferien', '', '', '', '' ),
	),
) );
$y2    = (int) substr( $d2, 0, 4 );
$ar    = sgnl_table_create( 'Archiv ' . $y2, array(
	'head' => true,
	'rows' => array(
		array( 'Datum', 'Ort', 'Veranstaltung', 'Protkoll', 'Ergebnisse' ),
		array( $fmt( $d2 ), 'Viernheim', 'Bezirks-Masters-Meisterschaften', '<a href="https://example.org/proto-bm.pdf">Protokoll</a>', '<a href="https://example.org/erg-bm.pdf">Ergebnisse</a>' ),
		array( $fmt( $d1 ), 'Woanders', 'Archivtest', '<a href="https://example.org/Ausschreibung-Archivtest.pdf">Protokoll</a>', '' ),
	),
) );
$archiv_parent = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Archiv', 'post_name' => 'archiv', 'post_content' => '<!-- wp:paragraph --><p>Archiv</p><!-- /wp:paragraph -->' ) );
$archiv_page   = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Archiv ' . $y2, 'post_name' => 'archiv-' . $y2, 'post_parent' => $archiv_parent, 'post_content' => "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Archiv {$y2}</h2>\n<!-- /wp:heading -->\n\n<!-- wp:sgnl/table {\"id\":{$ar},\"align\":\"wide\"} /-->" ) );
$tp_page       = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Terminplan', 'post_name' => 'terminplan', 'post_content' => "<!-- wp:sgnl/table {\"id\":{$tp},\"align\":\"wide\"} /-->\n\n<!-- wp:spacer {\"height\":\"30px\"} -->\n<div style=\"height:30px\" aria-hidden=\"true\" class=\"wp-block-spacer\"></div>\n<!-- /wp:spacer -->\n\n<!-- wp:group {\"className\":\"is-style-sgnl-box\",\"layout\":{\"type\":\"flex\"}} -->\n<div class=\"wp-block-group is-style-sgnl-box\"><!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">Terminplan Herunterladen</h3>\n<!-- /wp:heading --></div>\n<!-- /wp:group -->" ) );

// Menü mit Archiv-Untermenü (für automatische Archivseiten und Galerie)
$menu    = wp_create_nav_menu( 'Hauptmenü Test' );
$m_arch  = wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'Archiv', 'menu-item-url' => '#', 'menu-item-type' => 'custom', 'menu-item-status' => 'publish' ) );
wp_update_nav_menu_item( $menu, 0, array( 'menu-item-object-id' => $archiv_page, 'menu-item-object' => 'page', 'menu-item-type' => 'post_type', 'menu-item-parent-id' => $m_arch, 'menu-item-status' => 'publish' ) );
$m_db    = wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'Online Datenbank', 'menu-item-url' => 'https://datenbank.sgnl.de/#live', 'menu-item-type' => 'custom', 'menu-item-status' => 'publish' ) );
set_theme_mod( 'nav_menu_locations', array( 'primary' => $menu ) );

$plan = SGNL_Events_Import::plan();
t_eq( count( $plan['sources'] ), 2, 'Beide Tabellen werden erkannt' );
$byname = array();
foreach ( $plan['events'] as $ev ) {
	$byname[ $ev['title'] ][] = $ev;
}
t_ok( isset( $byname['Kreismeisterschaften'] ), 'Kreismeisterschaften bleiben ein eigener Termin' );
t_eq( $byname['Sprintpokal Test'][0]['start'] ?? '', $d1, 'Jahr wird für den Terminplan richtig ergänzt' );
t_eq( $byname['Herbstferien'][0]['end'] ?? '', $d5, 'Zeitraum „von – bis“ wird gelesen' );
t_eq( $byname['Sprintpokal Test'][0]['ausschreibung'] ?? '', 'https://example.org/ausschreibung-sprint.pdf', 'Ausschreibungslink wird übernommen' );
$on_d2 = array_values( array_filter( $plan['events'], function ( $x ) use ( $d2 ) {
	return $x['start'] === $d2;
} ) );
t_eq( count( $on_d2 ), 2, 'Am ' . $d2 . ' gibt es genau zwei Termine (Archiv-Eintrag zusammengeführt, keine Dublette)' );
$bm = array_values( array_filter( $on_d2, function ( $x ) {
	return '' !== $x['protokoll'];
} ) )[0] ?? array();
t_eq( $bm['protokoll'] ?? '', 'https://example.org/proto-bm.pdf', 'Gleiche Veranstaltung aus dem Archiv wird zusammengeführt (Protokoll)' );
t_eq( $bm['bahn'] ?? '', '25 m', '… und behält die Angaben aus dem Terminplan (Bahn)' );
t_eq( $bm['team'] ?? '', 'Masters', '… mit der richtigen Mannschaft (nicht mit den Kreismeisterschaften vermischt)' );
t_eq( $byname['Archivtest'][0]['ausschreibung'] ?? '', 'https://example.org/Ausschreibung-Archivtest.pdf', 'Als Protokoll verlinkte Ausschreibung wird richtig einsortiert' );

$res = SGNL_Events_Import::run();
t_ok( $res['created'] >= 6, 'Termine werden angelegt (' . $res['created'] . ')' );
$tp_content = get_post( $tp_page )->post_content;
t_has( $tp_content, '<!-- wp:sgnl/events {"align":"wide"} /-->', 'Terminplan-Seite zeigt den Block Termine' );
t_not( $tp_content, 'wp:sgnl/table', 'Tabelle ist von der Terminplan-Seite entfernt' );
t_not( $tp_content, 'Terminplan Herunterladen', 'Alte Download-Box ist entfernt' );
t_not( $tp_content, 'wp:spacer', 'Abstand vor der Download-Box ist entfernt' );
t_has( get_post( $archiv_page )->post_content, '"mode":"archive","year":' . $y2, 'Archivseite zeigt das Archiv des Jahres' );
t_eq( get_post_status( $tp ), 'draft', 'Alte Tabelle bleibt als Entwurf erhalten' );
$hw = t_find( 'Halloweenparty' );
t_eq( $hw ? wp_get_object_terms( $hw[0], 'sgnl_event_cat', array( 'fields' => 'slugs' ) ) : array(), array( 'jugend' ), 'Halloweenparty → Jugendveranstaltungen' );
$hf = t_find( 'Herbstferien' );
t_eq( $hf ? wp_get_object_terms( $hf[0], 'sgnl_event_cat', array( 'fields' => 'slugs' ) ) : array(), array( 'ferien' ), 'Herbstferien → Ferien' );
t_ok( ! SGNL_Events_Import::pending(), 'Nichts mehr zu übernehmen' );

SGNL_Events_Import::undo();
t_has( get_post( $tp_page )->post_content, 'wp:sgnl/table', 'Rückgängig: Tabelle ist wieder da' );
t_eq( get_post_status( $tp ), 'publish', 'Rückgängig: Tabelle wieder veröffentlicht' );
t_eq( count( t_find( 'Halloweenparty' ) ), 0, 'Rückgängig: übernommene Termine im Papierkorb' );
SGNL_Events_Import::run();
t_eq( count( get_posts( array( 'post_type' => 'sgnl_event', 'title' => 'Halloweenparty', 'post_status' => 'publish' ) ) ), 1, 'Erneut übernommen ohne Dubletten' );

/* =========================================================================
 * Galerien
 * ====================================================================== */
t_section( 'Galerien' );
$imgs = array();
for ( $i = 1; $i <= 3; $i++ ) {
	$att = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => "Bild {$i}", 'post_status' => 'inherit' ), "test-{$i}.jpg" );
	wp_update_attachment_metadata( $att, array( 'width' => 1200, 'height' => 800, 'file' => "test-{$i}.jpg", 'sizes' => array() ) );
	$imgs[] = $att;
}
$gal = function ( array $ids ) {
	$h = "<!-- wp:gallery {\"linkTo\":\"none\"} -->\n<figure class=\"wp-block-gallery has-nested-images columns-default is-cropped\">";
	foreach ( $ids as $id ) {
		$url = wp_get_attachment_url( $id );
		$h  .= "<!-- wp:image {\"id\":{$id},\"sizeSlug\":\"large\",\"linkDestination\":\"none\"} -->\n<figure class=\"wp-block-image size-large\"><img src=\"{$url}\" alt=\"\" class=\"wp-image-{$id}\"/></figure>\n<!-- /wp:image -->\n\n";
	}
	return $h . "</figure>\n<!-- /wp:gallery -->";
};
$y0       = (int) wp_date( 'Y' ) - 1;
$gal_page = wp_insert_post( array(
	'post_type'    => 'page',
	'post_status'  => 'publish',
	'post_title'   => 'Galerie ' . $y0,
	'post_name'    => 'galerie-' . $y0,
	'post_parent'  => $archiv_parent,
	'post_content' => "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Drei-Länder-Pokal {$y0}</h2>\n<!-- /wp:heading -->\n\n" . $gal( array( $imgs[0], $imgs[1] ) ) . "\n\n<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Vereinsmeisterschaften</h2>\n<!-- /wp:heading -->\n\n" . $gal( array( $imgs[2] ) ),
) );
wp_update_nav_menu_item( $menu, 0, array( 'menu-item-object-id' => $gal_page, 'menu-item-object' => 'page', 'menu-item-type' => 'post_type', 'menu-item-parent-id' => $m_arch, 'menu-item-status' => 'publish' ) );
$old_gal_url = wp_make_link_relative( get_permalink( $gal_page ) );

// Lightbox für Galeriebilder ohne Link
$out = do_blocks( $gal( array( $imgs[0] ) ) );
t_ok( false !== strpos( $out, 'wp-lightbox-container' ) || false !== strpos( $out, 'data-wp-interactive' ), 'Galeriebilder lassen sich per Klick vergrößern' );

$gp = SGNL_Gallery_Setup::plan();
t_eq( array_keys( $gp['years'] ), array( $y0 ), 'Jahr der Galerie wird erkannt' );
t_eq( wp_list_pluck( $gp['years'][ $y0 ], 'slug' ), array( 'dlp', 'vereinsmeisterschaften' ), 'Alben + kurze Adresse /dlp/' );
SGNL_Gallery_Setup::run();
$root  = get_page_by_path( 'galerie' );
$yp    = get_page_by_path( 'galerie/' . $y0 );
$dlp   = get_page_by_path( 'galerie/' . $y0 . '/dlp' );
t_ok( $root && $yp && $dlp, 'Seiten /galerie/, /galerie/' . $y0 . '/ und /dlp/ existieren' );
t_eq( $yp ? $yp->post_name : '', (string) $y0, 'Jahresseite hat die Jahreszahl als Adresse' );
t_eq( $dlp ? (int) get_post_thumbnail_id( $dlp ) : 0, $imgs[0], 'Titelbild = erstes Foto' );
t_eq( get_post_status( $gal_page ), 'draft', 'Alte Galerie-Seite ist Entwurf' );
t_ok( in_array( $old_gal_url, wp_list_pluck( sgnl_get_redirects(), 'from' ), true ), 'Alte Adresse leitet weiter' );
$tiles = sgnl_albums_render( $root->ID );
t_has( $tiles, (string) $y0, 'Auswahlseite zeigt das Jahr als Kachel' );
t_has( $tiles, '3 Fotos', 'Kachel zählt die Fotos' );
t_has( sgnl_albums_render( $yp->ID ), 'Drei-Länder-Pokal', 'Jahresseite zeigt die Alben' );
$urls[] = '/galerie/';
$urls[] = '/galerie/' . $y0 . '/';
$urls[] = '/galerie/' . $y0 . '/dlp/';
file_put_contents( __DIR__ . '/ci/redirect.txt', $old_gal_url . ' /galerie/' . $y0 . '/' );

/* =========================================================================
 * Mannschaften-Übersicht
 * ====================================================================== */
t_section( 'Mannschaften' );
$card = function ( $img, $name ) {
	$url = wp_get_attachment_url( $img );
	return "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:image {\"id\":{$img},\"className\":\"is-style-sgnl-portrait\"} -->\n<figure class=\"wp-block-image is-style-sgnl-portrait\"><img src=\"{$url}\" alt=\"\" class=\"wp-image-{$img}\"/></figure>\n<!-- /wp:image -->\n\n<!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">{$name}</h3>\n<!-- /wp:heading --></div>\n<!-- /wp:group -->";
};
$team_grid = function ( $cards, $extra = '' ) {
	$cls = trim( 'sgnl-team ' . $extra );
	return "<!-- wp:group {\"align\":\"wide\",\"className\":\"{$cls}\",\"layout\":{\"type\":\"grid\",\"minimumColumnWidth\":\"15rem\"}} -->\n<div class=\"wp-block-group alignwide {$cls}\">" . implode( "\n\n", $cards ) . "</div>\n<!-- /wp:group -->";
};
$ueber = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Über uns', 'post_name' => 'ueber-uns' ) );
$teams = wp_insert_post( array(
	'post_type'    => 'page',
	'post_status'  => 'publish',
	'post_title'   => 'Unsere Mannschaften',
	'post_name'    => 'unsere-mannschaften',
	'post_parent'  => $ueber,
	'post_content' => "<!-- wp:paragraph -->\n<p>Unsere Trainingsgruppen im Überblick.</p>\n<!-- /wp:paragraph -->",
) );
$photo_url = wp_get_attachment_url( $imgs[1] );
$t1 = wp_insert_post( array(
	'post_type'    => 'page',
	'post_status'  => 'publish',
	'post_title'   => '1. Mannschaft',
	'post_name'    => '1-mannschaft',
	'post_parent'  => $teams,
	'menu_order'   => 1,
	'post_content' => "<!-- wp:paragraph -->\n<p>Die aktive Leistungsmannschaft.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:image {\"id\":{$imgs[1]},\"sizeSlug\":\"large\"} -->\n<figure class=\"wp-block-image size-large\"><img src=\"{$photo_url}\" alt=\"\" class=\"wp-image-{$imgs[1]}\"/></figure>\n<!-- /wp:image -->\n\n<!-- wp:image {\"id\":{$imgs[2]},\"sizeSlug\":\"large\"} -->\n<figure class=\"wp-block-image size-large\"><img src=\"" . wp_get_attachment_url( $imgs[2] ) . "\" alt=\"\" class=\"wp-image-{$imgs[2]}\"/></figure>\n<!-- /wp:image -->\n\n<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Trainer der 1. Mannschaft</h2>\n<!-- /wp:heading -->\n\n" . $team_grid( array( $card( $imgs[0], 'Uschi Bischer' ), $card( $imgs[2], 'Christel Mörstedt' ) ) )
		. "\n\n<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Linksbündig</h2>\n<!-- /wp:heading -->\n\n" . $team_grid( array( $card( $imgs[0], 'Anna Links' ), $card( $imgs[2], 'Ben Links' ) ), 'is-team-left' ),
) );
set_post_thumbnail( $t1, $imgs[2] );
$t2 = wp_insert_post( array(
	'post_type'    => 'page',
	'post_status'  => 'publish',
	'post_title'   => 'Bambinis',
	'post_name'    => 'bambinis',
	'post_parent'  => $teams,
	'menu_order'   => 2,
	'post_content' => $team_grid( array( $card( $imgs[0], 'Clara Klein' ) ) ),
) );
set_post_thumbnail( $t2, $imgs[2] );
$i1 = sgnl_team_info( get_post( $t1 ) );
t_eq( $i1['photo'], $imgs[1], 'Mannschaftsfoto = Foto auf der Seite (nicht Porträt, nicht Beitragsbild)' );
t_eq( array_slice( $i1['trainers'], 0, 2 ), array( 'Uschi Bischer', 'Christel Mörstedt' ), 'Trainer aus den Team-Karten' );
$i2 = sgnl_team_info( get_post( $t2 ) );
t_eq( $i2['photo'], $imgs[2], 'Ohne Foto auf der Seite: Beitragsbild' );
$tt = sgnl_albums_render( $teams, 'wide', 'teams' );
t_has( $tt, 'is-teams', 'Mannschaften-Kacheln' );
t_has( $tt, '1. Mannschaft', 'Kachel mit Mannschaftsname' );
t_has( $tt, 'Trainer: Uschi Bischer, Christel Mörstedt', 'Kachel nennt die Trainer' );
t_ok( strpos( $tt, '1. Mannschaft' ) < strpos( $tt, 'Bambinis' ), 'Reihenfolge nach „Reihenfolge“ der Seiten' );
t_has( $tt, basename( (string) wp_get_attachment_url( $imgs[1] ) ), 'Kachelbild ist das Mannschaftsfoto' );
t_eq( sgnl_team_info( get_post( $t1 ), 2 )['photo'], $imgs[2], 'Einstellung „2. Foto“' );
t_eq( sgnl_team_info( get_post( $t1 ), 5 )['photo'], $imgs[2], 'Weniger Fotos als gewünscht: das letzte' );
$tm = sgnl_albums_render( $teams, 'wide', 'teams', array( 'photo' => 1, 'images' => array( (string) $t1 => $imgs[0] ) ) );
t_has( $tm, basename( (string) wp_get_attachment_url( $imgs[0] ) ), 'Selbst gewähltes Bild wird verwendet' );
t_not( $tm, basename( (string) wp_get_attachment_url( $imgs[1] ) ), '… statt des automatischen' );
t_ok( sgnl_teams_page_insert(), 'Übersicht wird in „Unsere Mannschaften“ eingesetzt' );
t_ok( ! sgnl_teams_page_insert(), 'Nur einmal eingesetzt' );
t_has( get_post( $teams )->post_content, 'wp:sgnl/albums {"align":"wide","mode":"teams"}', 'Block im Seiteninhalt' );
t_has( get_post( $teams )->post_content, 'Unsere Trainingsgruppen im Überblick', 'Vorhandener Text bleibt' );
$urls[] = '/ueber-uns/unsere-mannschaften/';
$urls[] = '/ueber-uns/unsere-mannschaften/1-mannschaft/';

// Team-Karten „Bahnkarte“ (Vorstand / Trainerteam)
$bahn_card = function ( $name, $rolle, $img = 0, $mail = '' ) {
	$h = "<!-- wp:group -->\n<div class=\"wp-block-group\">";
	if ( $img ) {
		$h .= "<!-- wp:image {\"id\":{$img},\"className\":\"is-style-sgnl-portrait\"} -->\n<figure class=\"wp-block-image is-style-sgnl-portrait\"><img src=\"" . wp_get_attachment_url( $img ) . "\" alt=\"\" class=\"wp-image-{$img}\"/></figure>\n<!-- /wp:image -->\n\n";
	}
	$h .= "<!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">{$name}</h3>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>{$rolle}</p>\n<!-- /wp:paragraph -->";
	if ( $mail ) {
		$h .= "\n\n<!-- wp:buttons -->\n<div class=\"wp-block-buttons\"><!-- wp:button {\"className\":\"is-style-sgnl-mail\"} -->\n<div class=\"wp-block-button is-style-sgnl-mail\"><a class=\"wp-block-button__link wp-element-button\" href=\"mailto:{$mail}\">E-Mail</a></div>\n<!-- /wp:button --></div>\n<!-- /wp:buttons -->";
	}
	return $h . "</div>\n<!-- /wp:group -->";
};
update_option( 'sgnl_team_style', 'bahn' );
$bahn = do_blocks( $team_grid( array(
	$bahn_card( 'Uschi Bischer', '1. Mannschaft / Schwimmschule', $imgs[0] ),
	$bahn_card( 'Heike Grosse', 'Masters' ),
	$bahn_card( 'Dein Platz 👉', 'Wir suchen Trainer und Betreuer für unsere Mannschaften. Wenn du dir vorstellen kannst, uns zu unterstützen, schreib uns eine Mail an info@sgnl.de 💪', 0, 'info@sgnl.de' ),
) ) );
t_has( $bahn, 'sgnl-team--bahn', 'Team-Karten werden zu Bahnkarten' );
update_option( 'sgnl_team_style', 'start' );
$start = do_blocks( $team_grid( array(
	$bahn_card( 'Paula Vorne', 'Vorsitzende', $imgs[0], 'vorne@example.org' ),
	$bahn_card( 'Jana Jung', 'Jugendsprecherin / IT', $imgs[2] ),
	$bahn_card( 'Tim Trainer', '1. Mannschaft / Schwimmschule' ),
) ) );
t_has( $start, 'sgnl-team--start', 'Standard-Darstellung: Startblock' );
t_has( $start, 'sgnl-tile--vorstand', 'Startblock: Band „Vorstand“' );
t_has( $start, 'sgnl-tile--jugend', '… „Jugend“ an der Aufgabe erkannt' );
t_has( $start, 'sgnl-tile--trainer', '… „Trainerteam“ an der Gruppe (Mannschaft/Schwimmschule) erkannt' );
t_has( $start, '<span class="sgnl-tile__band">Vorstand</span>', 'Band mit Beschriftung' );
t_ok( (bool) preg_match( '#sgnl-tile__img--initialen[^>]*>TT</figure>#', $start ), 'Startblock: Initialen ohne Foto' );
update_option( 'sgnl_team_style', 'classic' );
t_not( do_blocks( $team_grid( array( $bahn_card( 'Klassisch Test', 'Kasse', $imgs[0] ) ) ) ), 'sgnl-tile', 'Klassisch: Karten bleiben wie im Theme' );
update_option( 'sgnl_team_style', 'bahn' );
t_eq( substr_count( $bahn, 'sgnl-tile ' ) + substr_count( $bahn, 'sgnl-tile"' ), 3, 'Jede Karte ist eine Bahnkarte' );
t_has( $bahn, '<span class="sgnl-tag">1. Mannschaft</span> <span class="sgnl-tag">Schwimmschule</span>', '„1. Mannschaft / Schwimmschule“ wird zu zwei Schildern' );
t_ok( (bool) preg_match( '#sgnl-tile__img--initialen[^>]*>HG</figure>\s*<h3[^>]*>Heike Grosse#u', $bahn ), 'Ohne Foto: Initialen statt leerer Fläche' );
t_has( $bahn, 'sgnl-tile--cta', '„Dein Platz“ wird zum breiten Aufruf' );
t_has( $bahn, 'Wir suchen Trainer und Betreuer', '… Text des Aufrufs bleibt unverändert' );
t_has( $bahn, '💪', 'Emojis bleiben erhalten' );
t_has( $bahn, 'wp-image-' . $imgs[0], 'Fotos bleiben erhalten' );
t_eq( sgnl_team_tags( 'Jugendsprecher / IT' ), array( 'Jugendsprecher', 'IT' ), 'Aufgaben werden an „/“ geteilt' );
t_eq( sgnl_team_tags( 'Stv. Vorsitzende' ), array( 'Stv. Vorsitzende' ), 'Einzelne Aufgabe bleibt ein Schild' );
t_eq( sgnl_team_initials( 'Sandra Roos-Greulich' ), 'SG', 'Initialen: Vor- und letzter Nachname' );
wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Trainerteam', 'post_name' => 'trainerteam-test', 'post_parent' => $ueber, 'post_content' => $team_grid( array(
	$bahn_card( 'Petra Bahn', '1. Mannschaft / Schwimmschule', $imgs[0] ),
	$bahn_card( 'Klaus Bahn', '2. Mannschaft', $imgs[2] ),
	$bahn_card( 'Mira Bahn', '3. Mannschaft / 4. Mannschaft', $imgs[1] ),
	$bahn_card( 'Lena Bahn', 'Masters' ),
	$bahn_card( 'Dein Platz 👉', 'Wir suchen Trainer und Betreuer für unsere Mannschaften. Schreib uns eine Mail an info@sgnl.de 💪', 0, 'info@sgnl.de' ),
) ) ) );
$urls[] = '/ueber-uns/trainerteam-test/';
update_option( 'sgnl_team_style', 'bahn' ); // für die folgenden Prüfungen; Seiten im Browser-Test: Startblock (siehe Ende)

/* =========================================================================
 * Trainingszeiten
 * ====================================================================== */
t_section( 'Trainingszeiten' );
delete_option( SGNL_TRAINING_OPTION );
$td = sgnl_training_get();
t_eq( count( $td['sessions'] ), 19, 'Stand vom 15.10.2026 ist hinterlegt (19 Einheiten)' );
t_eq( $td['valid_from'], '2026-10-19', 'Gültig ab 19.10.2026' );
$tg = array_keys( sgnl_training_groups( $td ) );
t_eq( array_slice( $tg, 0, 4 ), array( '1. Mannschaft', '2. Mannschaft', '3. Mannschaft', '4. Mannschaft' ), 'Gruppen: Mannschaften zuerst' );
t_ok( in_array( 'Bambini', $tg, true ) && in_array( 'Masters', $tg, true ), 'Bambini und Masters als Gruppen' );
$clean = sgnl_training_sanitize( array(
	'valid_from' => '2026-11-01',
	'sessions'   => array(
		array( 'day' => 3, 'start' => '18.30', 'end' => '20', 'group' => 'B', 'place' => 'Halle', 'trainers' => 'Anna, Ben' ),
		array( 'day' => 1, 'start' => '9', 'end' => '10:00', 'group' => 'A<script>', 'place' => '', 'trainers' => '' ),
		array( 'day' => 1, 'start' => '', 'end' => '', 'group' => '', 'place' => '', 'trainers' => '' ),
		array( 'day' => 9, 'start' => '25:00', 'end' => '', 'group' => 'C', 'place' => '', 'trainers' => "X\r\nY" ),
	),
	'groups'     => array( 'B' => array( 'color' => '#123456' ), 'A' => array( 'color' => 'rot' ) ),
) );
t_eq( count( $clean['sessions'] ), 3, 'Leere Zeilen fallen weg' );
t_eq( $clean['sessions'][0]['start'] . '|' . $clean['sessions'][0]['group'], '09:00|A', 'Sortiert nach Tag und Uhrzeit, Zeit „9“ → 09:00, HTML entfernt' );
t_eq( $clean['sessions'][1]['start'] . '-' . $clean['sessions'][1]['end'], '18:30-20:00', 'Zeit „18.30“ → 18:30' );
t_eq( $clean['sessions'][1]['trainers'], "Anna\nBen", 'Übungsleiter mit Komma → eine Zeile je Name' );
t_eq( $clean['sessions'][2]['day'] . '|' . $clean['sessions'][2]['start'], '7|', 'Ungültiger Tag/Zeit abgefangen' );
t_eq( $clean['groups'], array( 'B' => array( 'color' => '#123456' ) ), 'Nur gültige Farben' );
$tr = sgnl_training_render( array( 'view' => 'days', 'filter' => true ) );
t_has( $tr, 'Gültig ab 19. Oktober 2026', 'Plan zeigt „Gültig ab“' );
t_has( $tr, '>Montag', 'Tage als Karten' );
t_not( $tr, '>Sonntag', 'Tage ohne Training fehlen' );
t_has( $tr, 'sgnl-training__chip', 'Filter nach Gruppe' );
t_has( $tr, 'Okt. – März', 'Zusatz (Saison) wird angezeigt' );
t_has( $tr, 'href="' . get_permalink( $t1 ), 'Gruppe verlinkt auf die Mannschaftsseite' );
t_eq( sgnl_training_group_url( 'Bambini' ), get_permalink( $t2 ), '„Bambini“ findet die Seite „Bambinis“' );
$one = sgnl_training_render( array( 'group' => '1. Mannschaft' ) );
t_eq( substr_count( $one, 'class="sgnl-tr"' ), 3, 'Nur eine Gruppe: 3 Einheiten der 1. Mannschaft' );
t_not( $one, 'sgnl-training__chip', '… ohne Filter' );
update_option( SGNL_TRAINING_OPTION, $td );
sgnl_training_store( array_merge( $td, array( 'note' => 'In den Ferien kein Training.' ) ) );
t_eq( count( (array) get_option( 'sgnl_training_history' ) ), 1, 'Vorheriger Stand wird aufbewahrt' );
t_has( sgnl_training_render( array() ), 'In den Ferien kein Training.', 'Hinweis unter dem Plan' );

/* =========================================================================
 * Personen und Gruppen (Übernahme aus Trainingszeiten und Team-Karten)
 * ====================================================================== */
t_section( 'Personen' );
$vorstand = wp_insert_post( array(
	'post_type'    => 'page',
	'post_status'  => 'publish',
	'post_title'   => 'Vorstand',
	'post_parent'  => $ueber,
	'post_content' => $team_grid( array(
		str_replace( "<!-- /wp:heading --></div>", "<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>Kassenwartin</p>\n<!-- /wp:paragraph --></div>", $card( $imgs[0], 'Erika Muster' ) ),
		"<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">Max Vorsitz</h3>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>1. Vorsitzender</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:buttons -->\n<div class=\"wp-block-buttons\"><!-- wp:button {\"className\":\"is-style-sgnl-mail\"} -->\n<div class=\"wp-block-button is-style-sgnl-mail\"><a class=\"wp-block-button__link wp-element-button\" href=\"mailto:max@example.org\">E-Mail</a></div>\n<!-- /wp:button --></div>\n<!-- /wp:buttons --></div>\n<!-- /wp:group -->",
		"<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">Vorname Nachname</h3>\n<!-- /wp:heading --></div>\n<!-- /wp:group -->",
	) ),
) );
$vor_inhalt = get_post( $vorstand )->post_content;
delete_option( 'sgnl_people_version' );
delete_option( 'sgnl_people_backup' );
delete_option( SGNL_TRAINING_OPTION );
update_option( SGNL_TRAINING_OPTION, sgnl_training_defaults(), false );
$plan_vorher = sgnl_training_render( array( 'view' => 'days' ) );
$mig = sgnl_people_migrate();
$alle = wp_list_pluck( sgnl_people_all(), 'post_title' );
t_ok( count( $alle ) >= 12 && in_array( 'Clara Klein', $alle, true ) && in_array( 'Anna Links', $alle, true ), 'Übungsleiter und Karten als Personen übernommen (' . count( $alle ) . ')' );
t_ok( is_array( get_option( 'sgnl_people_backup' ) ) && ! empty( get_option( 'sgnl_people_backup' )['training'] ), 'Vorher gesichert' );
$g1 = sgnl_people_group_by_name( '1. Mannschaft' );
t_ok( $g1 && 'training' === $g1->art && '' !== $g1->farbe, '„1. Mannschaft“ ist Trainingsgruppe mit Farbe' );
$gt = sgnl_people_group_by_name( 'Trainerteam' );
t_ok( $gt && 'team' === $gt->art && $gt->auto, '„Trainerteam“ enthält automatisch alle Trainer' );
$gv = sgnl_people_group_by_name( 'Vorstand' );
t_ok( $gv && 'team' === $gv->art, '„Vorstand“ als Team' );
t_eq( sgnl_people_group_by_name( 'Bambinis' ), null, 'Seite „Bambinis“ legt keine zweite Gruppe neben „Bambini“ an' );
$christel = sgnl_people_find( 'christel mörstedt' );
t_ok( $christel > 0, 'Person „Christel Mörstedt“ angelegt' );
$cg = wp_get_object_terms( $christel, 'sgnl_gruppe', array( 'fields' => 'names' ) );
t_ok( in_array( '1. Mannschaft', $cg, true ) && in_array( '2. Mannschaft', $cg, true ) && in_array( 'Athletiktraining', $cg, true ), 'Christel ist in ihren Trainingsgruppen' );
t_ok( in_array( $christel, wp_list_pluck( sgnl_people_in_group( 'Trainerteam' ), 'ID' ), true ), '… und damit automatisch im Trainerteam' );
t_eq( (int) get_post_thumbnail_id( $christel ), (int) $imgs[2], 'Foto aus der Team-Karte übernommen' );
$erika = sgnl_person_data( sgnl_people_find( 'Erika Muster' ) );
t_eq( $erika['rolle'] . '|' . implode( ',', $erika['gruppen'] ), 'Kassenwartin|Vorstand', 'Karte vom Vorstand: Aufgabe und Gruppe' );
t_eq( sgnl_person_data( sgnl_people_find( 'Max Vorsitz' ) )['email'], 'max@example.org', 'E-Mail aus dem Mail-Knopf' );
t_eq( sgnl_people_find( 'Vorname Nachname' ), 0, 'Platzhalter aus der Vorlage wird ignoriert' );
t_eq( get_post( $vorstand )->post_content, $vor_inhalt, 'Seite selbst bleibt unverändert' );
$td2 = sgnl_training_get();
t_ok( ! empty( $td2['sessions'][0]['group_id'] ) && ! empty( $td2['sessions'][0]['trainer_ids'] ), 'Trainingszeiten zeigen jetzt auf Gruppen und Personen' );
t_eq( sgnl_training_render( array( 'view' => 'days' ) ), $plan_vorher, 'Trainingsplan sieht genau gleich aus wie vorher' );
$anzahl = count( sgnl_people_all() );
sgnl_people_migrate( true );
t_eq( count( sgnl_people_all() ), $anzahl, 'Erneute Übernahme legt nichts doppelt an' );
// Umbenennen wirkt sofort im Trainingsplan
wp_update_post( array( 'ID' => $christel, 'post_title' => 'Christel M. Test' ) );
sgnl_training_refresh_names();
t_has( sgnl_training_render( array() ), 'Christel M. Test', 'Neuer Name steht im Trainingsplan' );
wp_update_post( array( 'ID' => $christel, 'post_title' => 'Christel Mörstedt' ) );
sgnl_training_refresh_names();
// Speichern aus der Maske: Gruppe per Auswahl, Übungsleiter per Haken, Namen ohne Person bleiben erhalten
$uschi = sgnl_people_find( 'Uschi Bischer' );
$neu   = sgnl_training_sanitize( array( 'sessions' => array( array( 'day' => 2, 'start' => '18:00', 'end' => '19:00', 'group_id' => $g1->term_id, 'group' => '', 'trainer_ids' => array( 0, $uschi, $christel ), 'trainers_rest' => 'Gast Trainer' ) ) ) );
t_eq( $neu['sessions'][0]['group'], '1. Mannschaft', 'Gruppe aus der Auswahl' );
t_eq( $neu['sessions'][0]['trainers'], "Uschi Bischer\nChristel Mörstedt\nGast Trainer", 'Übungsleiter aus Personen + Name ohne Person' );
// Block „Personen“
$pb = sgnl_people_render( array( 'group' => $gv->slug ) );
t_has( $pb, 'Erika Muster', 'Block zeigt die Personen der Gruppe' );
t_has( $pb, 'Kassenwartin', '… mit Aufgabe' );
t_has( $pb, 'mailto:', '… und E-Mail-Knopf' );
t_has( $pb, 'sgnl-team', '… im Aussehen der Team-Karten' );
t_has( $pb, 'sgnl-team--bahn', '… in der gewählten Darstellung' );
t_has( $pb, '<span class="sgnl-tag">Kassenwartin</span>', '… Aufgabe als Schild' );
$pt = sgnl_people_render( array( 'group' => $gt->slug ) );
t_has( $pt, 'Christel Mörstedt', 'Trainerteam zeigt automatisch die Trainer' );
t_not( $pt, 'Erika Muster', '… aber nicht den Vorstand' );
// Doppelfunktion: Vorstand + Trainer – Aufgabe je Gruppe, E-Mail nur beim Vorstand
$doppel = sgnl_people_ensure( 'Doppel Funktion', array( 'rolle' => 'Jugendsprecher', 'email' => 'doppel@example.org' ), array( (int) $gv->term_id, (int) sgnl_people_group_by_name( 'Bambini' )->term_id ) );
$gv = sgnl_people_group_by_name( 'Vorstand' );
$gt = sgnl_people_group_by_name( 'Trainerteam' );
t_eq( sgnl_person_role( $doppel, $gv ), 'Jugendsprecher', 'Doppelfunktion: im Vorstand die allgemeine Aufgabe' );
t_eq( sgnl_person_role( $doppel, $gt ), 'Trainer/in · Bambini', '… im Trainerteam nicht „Jugendsprecher“, sondern Trainer/in mit Gruppe' );
t_eq( sgnl_person_role( $christel, sgnl_people_group_by_name( '1. Mannschaft' ) ), 'Trainer/in', 'Nur Trainerin: Trainer/in' );
update_post_meta( $doppel, '_sgnl_p_rollen', array( (int) $gt->term_id => 'Schwimmschule Bambini' ) );
t_eq( sgnl_person_role( $doppel, $gt ), 'Schwimmschule Bambini', 'Eigene Aufgabe fürs Trainerteam' );
t_eq( sgnl_person_role( $doppel, $gv ), 'Jugendsprecher', '… Vorstand bleibt' );
$pv2 = sgnl_people_render( array( 'group' => $gv->slug ) );
$pt2 = sgnl_people_render( array( 'group' => $gt->slug ) );
t_has( $pv2, 'Jugendsprecher', 'Vorstandsübersicht zeigt Aufgabe A' );
t_has( $pt2, 'Schwimmschule Bambini', 'Trainerübersicht zeigt Aufgabe B' );
t_not( $pt2, 'Jugendsprecher', '… und nicht Aufgabe A' );
t_ok( $gv->mail && ! $gt->mail && ! sgnl_people_group_by_name( 'Bambini' )->mail, 'E-Mail-Knopf: Vorstand ja, Trainerteam und Trainingsgruppen nein' );
t_not( $pt2, 'mailto:', 'Trainerübersicht ohne E-Mail-Knöpfe' );
t_not( sgnl_people_render( array( 'group' => 'bambini' ) ), 'mailto:', 'Trainingsgruppe ohne E-Mail-Knöpfe' );
update_term_meta( $gt->term_id, 'mail', '1' );
t_has( sgnl_people_render( array( 'group' => $gt->slug ) ), 'mailto:', 'Einstellbar je Gruppe' );
update_term_meta( $gt->term_id, 'mail', '0' );
wp_delete_post( $doppel, true );
t_has( sgnl_teams_render( $teams ), 'Trainer:', 'Mannschafts-Kacheln nennen weiter die Trainer' );
wp_update_nav_menu_item( $menu, 0, array( 'menu-item-object-id' => $teams, 'menu-item-object' => 'page', 'menu-item-type' => 'post_type', 'menu-item-status' => 'publish' ) );
// Bringt die Installation (z. B. die Startseite des Themes) schon eine Seite mit dem Block mit,
// diese für den Anlegetest kurz auf Entwurf setzen und danach wiederherstellen
$tr_vorhanden = array();
foreach ( get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => -1 ) ) as $vorhanden ) {
	if ( false !== strpos( $vorhanden->post_content, '<!-- wp:sgnl/training' ) ) {
		$tr_vorhanden[] = $vorhanden->ID;
		wp_update_post( array( 'ID' => $vorhanden->ID, 'post_status' => 'draft' ) );
	}
}
$tp_id = sgnl_training_create_page();
t_ok( $tp_id > 0, 'Seite „Trainingszeiten“ angelegt' );
t_eq( (int) wp_get_post_parent_id( $tp_id ), (int) $ueber, '… unter „Über uns“' );
t_eq( sgnl_training_create_page(), 0, '… nur einmal' );
t_ok( in_array( $tp_id, array_map( 'intval', wp_list_pluck( wp_get_nav_menu_items( $menu ), 'object_id' ) ), true ), '… und im Menü neben „Unsere Mannschaften“' );
$urls[] = '/ueber-uns/trainingszeiten/';
foreach ( $tr_vorhanden as $vid ) {
	wp_update_post( array( 'ID' => $vid, 'post_status' => 'publish' ) );
}

/* =========================================================================
 * Übernahme der alten Datenbank (SQL-Export)
 * ====================================================================== */
t_section( 'Datenbank-Übernahme' );
$day7 = t_day( 7 );
$bm7  = t_event( 'Bezirksmeisterschaften Masters', array( 'start' => $day7, 'ort' => 'Teststadt' ) );
$km7  = t_event( 'Kreismeisterschaften', array( 'start' => $day7, 'ort' => 'Teststadt' ) );
$sql  = strtr( file_get_contents( __DIR__ . '/fixtures/wettkaempfe.sql' ), array(
	'__S1__' => sgnl_event_ts( $day7, '08:00' ),
	'__E1__' => sgnl_event_ts( $day7, '12:00' ),
	'__E2__' => sgnl_event_ts( $day7, '17:00' ),
	'__S3__' => time() - HOUR_IN_SECONDS,
	'__E3__' => time() + HOUR_IN_SECONDS,
	'__S4__' => sgnl_event_ts( t_day( 30 ), '09:00' ),
	'__E4__' => sgnl_event_ts( t_day( 30 ), '18:00' ),
) );
$rows = SGNL_DB_Import::parse( $sql );
t_eq( count( $rows ), 4, 'Vier Wettkämpfe gelesen' );
t_eq( $rows[2]['title'] ?? '', 'Laufender Wettkampf "Lange Strecken"', 'Anführungszeichen im Namen' );
t_eq( $rows[3]['title'] ?? '', "Brandneuer Wettkampf mit O'Brien", 'Apostroph im Namen' );
t_eq( $rows[3]['ort'] ?? 'x', '', 'NULL wird leer' );
t_eq( count( $rows[2]['nachrichten'] ?? array() ), 2, 'Nachrichten werden zugeordnet' );
t_ok( false !== strpos( $rows[2]['nachrichten'][0]['text'] ?? '', "\n" ), 'Zeilenumbruch in Nachricht' );
t_eq( $rows[0]['start_time'] ?? '', '08:00', 'Uhrzeit aus dem Zeitstempel' );
$map = SGNL_DB_Import::assign( $rows );
t_eq( $map[1], $bm7, 'Bezirks-Masters → vorhandener Termin' );
t_eq( $map[2], $km7, 'Kreismeisterschaften → vorhandener Termin (gleicher Tag und Ort)' );
t_eq( $map[4], 0, 'Unbekannter Wettkampf → neu' );
$res = SGNL_DB_Import::run( $rows );
t_eq( $res['merged'] + $res['created'], 4, 'Alle Wettkämpfe übernommen' );
$e = sgnl_event_get( $bm7 );
t_eq( $e['meldeergebnis'], 'https://example.org/meldeergebnis-1.pdf', 'Meldeergebnis ergänzt' );
t_eq( $e['end_time'], '12:00', 'Uhrzeit Ende ergänzt' );
$run_id = t_find( 'Laufender Wettkampf "Lange Strecken"' );
t_ok( (bool) $run_id, 'Neuer Wettkampf angelegt' );
t_eq( $run_id ? wp_get_object_terms( $run_id[0], 'sgnl_event_cat', array( 'fields' => 'slugs' ) ) : array(), array( 'wettkampf' ), 'Neuer Wettkampf hat Kategorie Wettkämpfe' );
SGNL_DB_Import::run( $rows );
t_eq( count( sgnl_event_messages( $run_id[0] ) ), 2, 'Erneutes Einlesen erzeugt keine doppelten Nachrichten' );

// Seite /datenbank/ einrichten
$post_with_link = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Startseite', 'post_name' => 'startseite', 'post_content' => "<!-- wp:group {\"tagName\":\"section\",\"align\":\"full\",\"backgroundColor\":\"water\",\"layout\":{\"type\":\"constrained\"}} -->\n<section class=\"wp-block-group alignfull has-water-background-color has-background\"><!-- wp:paragraph -->\n<p><a href=\"https://datenbank.sgnl.de/index.html/#live\">Live</a></p>\n<!-- /wp:paragraph --></section>\n<!-- /wp:group -->\n\n<!-- wp:group {\"align\":\"wide\",\"className\":\"sgnl-cards\",\"layout\":{\"type\":\"grid\",\"minimumColumnWidth\":\"18rem\"}} -->\n<div class=\"wp-block-group alignwide sgnl-cards\"><!-- wp:group {\"className\":\"is-style-sgnl-card\"} -->\n<div class=\"wp-block-group is-style-sgnl-card\"><!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">Terminplan</h3>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>Alle Wettkämpfe und Termine.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:buttons -->\n<div class=\"wp-block-buttons\"><!-- wp:button -->\n<div class=\"wp-block-button\"><a class=\"wp-block-button__link wp-element-button\" href=\"/terminplan/\">Zum Terminplan</a></div>\n<!-- /wp:button --></div>\n<!-- /wp:buttons --></div>\n<!-- /wp:group -->\n\n<!-- wp:group {\"className\":\"is-style-sgnl-card\"} -->\n<div class=\"wp-block-group is-style-sgnl-card\"><!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">Training</h3>\n<!-- /wp:heading --></div>\n<!-- /wp:group --></div>\n<!-- /wp:group -->" ) );
update_option( 'show_on_front', 'page' );
update_option( 'page_on_front', $post_with_link );
$su = SGNL_DB_Import::setup( 'trainer-test' );
$db = get_page_by_path( 'datenbank' );
t_ok( (bool) $db, 'Seite /datenbank/ angelegt' );
t_eq( get_post( $su['trainer'] )->post_password, 'trainer-test', 'Trainerbereich ist passwortgeschützt' );
t_has( get_post_meta( $m_db, '_menu_item_url', true ), '/datenbank/#live', 'Menüpunkt zeigt auf /datenbank/#live' );
t_has( get_post( $post_with_link )->post_content, '/datenbank/#live', 'Link im Inhalt umgestellt' );
$dbh = sgnl_db_render( array( 'tabs' => 'live,termine,ergebnisse,bestenliste,rekorde' ) );
foreach ( array( 'live', 'termine', 'ergebnisse', 'bestenliste', 'rekorde' ) as $tab ) {
	t_has( $dbh, 'data-tab="' . $tab . '"', "Reiter {$tab}" );
}
t_not( $dbh, 'oeffentlich-termine-ex.php', 'Kein webclub-Terminplan' );
t_not( $dbh, 'webclub', 'Keine webclub-Adresse auf der Seite' );
t_not( $dbh, 'data-act="open"', 'Kein Link „Neues Fenster“' );
t_has( $dbh, 'data-src="' . home_url( '/vereinsdaten/oeffentlich-ergebnisse-ex.php' ) . '"', 'Ergebnisse kommen über die eigene Website' );
t_not( $dbh, 'data-role="gate"', 'Keine Zustimmung nötig (nichts Externes)' );

t_section( 'Vereinsdaten über die eigene Website' );
t_eq( sgnl_wc_target( '/vereinsdaten/oeffentlich-ergebnisse-ex.php' ), array( 'https://sgnl.webclub.app/oeffentlich-ergebnisse-ex.php', false ), 'Seite wird weitergereicht' );
t_eq( sgnl_wc_target( '/vereinsdaten/ajax.php' ), array( 'https://sgnl.webclub.app/ajax.php', false ), 'Datenabfrage wird weitergereicht' );
t_eq( sgnl_wc_target( '/oeffentlich-schwimmer-ex.php' ), array( 'https://sgnl.webclub.app/oeffentlich-schwimmer-ex.php', false ), 'Sprung zur Schwimmerseite funktioniert' );
t_eq( sgnl_wc_target( '/vereinsdaten/cdn/v1.79/js/jquery.min.js' ), array( 'https://cdn.webclub.app/v1.79/js/jquery.min.js', true ), 'Skripte/Bilder kommen über die eigene Website' );
t_eq( sgnl_wc_target( '/vereinsdaten/intern-mitglieder.php' ), null, 'Interne webclub-Seiten werden nicht weitergereicht' );
t_eq( sgnl_wc_target( '/vereinsdaten/cdn/../etc/passwd' ), null, 'Kein Ausbrechen aus dem Pfad' );
t_eq( sgnl_wc_target( '/wp-login.php' ), null, 'Normale Seiten bleiben unberührt' );
$rw = sgnl_wc_rewrite( '<html><head><link href="https://cdn.webclub.app/v1/css/a.css"></head><body><a href="https://sgnl.webclub.app/x.php">x</a></body></html>', 'text/html; charset=utf-8' );
t_not( $rw, 'webclub', 'Alle webclub-Adressen werden umgeschrieben' );
t_has( $rw, home_url( '/vereinsdaten/cdn/v1/css/a.css' ), 'CDN-Adresse zeigt auf die eigene Website' );
t_has( $rw, 'id="sgnl-wc"', 'Eigene Gestaltung wird eingefügt' );
$ifr = render_block( array( 'blockName' => 'sgnl/iframe', 'attrs' => array( 'src' => 'https://sgnl.webclub.app/oeffentlich-rekorde-ex.php', 'height' => 900 ), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) );
t_has( $ifr, home_url( '/vereinsdaten/oeffentlich-rekorde-ex.php' ), 'Block „Eingebettete Seite“ mit webclub-Adresse → eigene Website' );
t_has( $ifr, 'data-sgnl-fit', '… mit automatischer Höhe' );
t_not( $ifr, 'sgnl-gate', '… ohne Zustimmungs-Hinweis' );
$urls[] = '/datenbank/';
$urls[] = '/datenbank/trainer/';

/* =========================================================================
 * Startseite: nächste Termine in der Kachel "Terminplan"
 * ====================================================================== */
t_section( 'Startseite: nächste Termine' );
t_ok( sgnl_events_home_insert(), 'Block wird in die Kachel „Terminplan“ eingesetzt' );
$home = get_post( $post_with_link )->post_content;
t_has( $home, '<!-- wp:sgnl/next-events {"showLink":false} /-->', '… ohne doppelten Link (Kachel hat schon einen Button)' );
t_ok( strpos( $home, 'wp:sgnl/next-events' ) < strpos( $home, 'Zum Terminplan</a>' ) && strpos( $home, 'wp:sgnl/next-events' ) > strpos( $home, 'Alle Wettkämpfe' ), '… zwischen Text und Button' );
t_eq( substr_count( $home, 'wp:sgnl/next-events' ), 1, '… nur in der Terminplan-Kachel' );
t_ok( ! sgnl_events_home_insert(), 'Kein zweites Einsetzen' );
t_eq( count( parse_blocks( $home ) ), count( parse_blocks( get_post_meta( $post_with_link, '_sgnl_backup_home', true ) ) ), 'Aufbau der Startseite bleibt erhalten' );
$next = sgnl_next_events_render( array( 'count' => 3 ) );
t_eq( substr_count( $next, 'sgnl-next__item' ), 3, 'Genau 3 Termine' );
$first = sgnl_events_query( 'upcoming' )[0];
t_has( $next, esc_html( $first['title'] ), 'Beginnt mit dem nächsten Termin' );
t_has( $next, 'Zum Terminplan', 'Link zum Terminplan' );
t_has( $next, wp_make_link_relative( sgnl_events_plan_url() ) === '/terminplan/' ? '/terminplan/' : 'terminplan', 'Link zeigt auf die Terminplan-Seite' );

/* =========================================================================
 * Live
 * ====================================================================== */
t_section( 'Live' );
$ferien_now = t_event( 'Ferien jetzt Test', array( 'start' => t_day( -1 ), 'end' => t_day( 1 ) ), 'ferien' );
$wk_now     = t_event( 'Wettkampf heute ohne Links', array( 'start' => t_day( 0 ) ), 'wettkampf' );
$old_link   = t_event( 'Vor drei Tagen mit Link', array( 'start' => t_day( -4 ), 'livetiming' => 'https://example.org/l' ), 'wettkampf' );
$res        = rest_do_request( new WP_REST_Request( 'GET', '/sgnl/v1/live' ) );
t_eq( $res->get_status(), 200, 'REST-Endpunkt antwortet' );
$names = wp_list_pluck( $res->get_data()['events'], 'name' );
t_ok( in_array( 'Laufender Wettkampf "Lange Strecken"', $names, true ), 'Laufender Wettkampf erscheint (Name ohne HTML-Zeichen)' );
t_ok( in_array( 'Wettkampf heute ohne Links', $names, true ), 'Laufender Wettkampf ohne Links erscheint' );
t_ok( in_array( 'Bezirksmeisterschaften Masters', $names, true ), 'Kommender Wettkampf mit Meldeergebnis erscheint' );
t_ok( ! in_array( "Brandneuer Wettkampf mit O'Brien", $names, true ), 'Kommender Wettkampf ohne Links erscheint nicht' );
t_ok( ! in_array( 'Ferien jetzt Test', $names, true ), 'Laufende Ferien erscheinen nicht als Live' );
t_ok( ! in_array( 'Vor drei Tagen mit Link', $names, true ), 'Älter als 48 Stunden erscheint nicht' );
$lr = sgnl_live_render();
t_has( $lr, 'live-card--now', 'Laufender Wettkampf ist als „Live jetzt“ markiert' );
t_has( $lr, 'Wichtige Info', 'Nachricht wird angezeigt' );

// Startseite: Karte „Meldeergebnisse“ bekommt direkte Links
$home_btn = "<!-- wp:buttons -->\n<div class=\"wp-block-buttons\"><!-- wp:button -->\n<div class=\"wp-block-button\"><a class=\"wp-block-button__link wp-element-button\" href=\"https://sgnl.de/datenbank/#live\">Meldeergebnisse</a></div>\n<!-- /wp:button --></div>\n<!-- /wp:buttons -->";
$home_out = do_blocks( $home_btn );
t_has( $home_out, 'sgnl-home-live', 'Startseite: Karte „Meldeergebnisse“ zeigt anstehende Wettkämpfe' );
t_has( $home_out, 'href="https://example.org/meldeergebnis-1.pdf" target="_blank"', 'Startseite: direkter Link zum Meldeergebnis (neuer Tab)' );
t_has( $home_out, 'datenbank/#live', 'Startseite: Knopf zur Übersicht bleibt stehen' );
t_not( $home_out, 'Vor drei Tagen mit Link', 'Startseite: vergangene Wettkämpfe erscheinen nicht in der Karte' );
t_not( do_blocks( str_replace( '/datenbank/#live', '/terminplan/', $home_btn ) ), 'sgnl-home-live', 'Startseite: andere Knöpfe bekommen keine Links' );

/* =========================================================================
 * Dokumente in neuem Tab
 * ====================================================================== */
t_section( 'Dokumente in neuem Tab' );
t_ok( sgnl_is_doc_url( 'https://sgnl.de/wp-content/uploads/2026/12/Ausschreibung.pdf' ), 'PDF aus der Mediathek ist ein Dokument' );
t_ok( sgnl_is_doc_url( 'https://example.org/meldeergebnis.PDF?x=1' ), 'Externes PDF (mit Parameter, Großbuchstaben) ist ein Dokument' );
t_ok( sgnl_is_doc_url( '/wp-content/uploads/plan.docx' ), 'Word-Datei ist ein Dokument' );
t_ok( sgnl_is_doc_url( home_url( '/?sgnl-terminplan=pdf' ) ), 'Terminplan-PDF ist ein Dokument' );
t_ok( ! sgnl_is_doc_url( home_url( '/wp-content/uploads/2026/12/bild.jpg' ) ), 'Bilder sind kein Dokument' );
t_ok( ! sgnl_is_doc_url( home_url( '/terminplan/' ) ), 'Normale Seiten sind kein Dokument' );
t_ok( ! sgnl_is_doc_url( 'mailto:info@sgnl.de' ), 'E-Mail-Links sind kein Dokument' );
$dl = sgnl_doc_links_filter( '<p><a href="/wp-content/uploads/a.pdf">A</a> <a href="/x.pdf" target="_self" rel="nofollow">B</a> <a href="/seite/">C</a> <a href="/b.pdf" download>D</a></p>' );
t_ok( (bool) preg_match( '#<a (?=[^>]*href="/wp-content/uploads/a\.pdf")(?=[^>]*target="_blank")(?=[^>]*rel="noopener")[^>]*>A</a>#', $dl ), 'PDF-Link bekommt target="_blank"' );
t_ok( (bool) preg_match( '#<a (?=[^>]*href="/x\.pdf")(?=[^>]*target="_blank")(?=[^>]*rel="nofollow noopener")[^>]*>B</a>#', $dl ), 'Vorhandenes target="_self" wird ersetzt, rel bleibt erhalten' );
t_has( $dl, '<a href="/seite/">C</a>', 'Normale Links bleiben unverändert' );
t_has( $dl, '<a href="/b.pdf" download>', 'Download-Links bleiben unverändert' );
t_has( sgnl_events_doc_link( home_url( '/wp-content/uploads/m.pdf' ), 'Meldeergebnis' ), 'target="_blank"', 'Unterlagen eines Termins (eigene PDFs) öffnen in neuem Tab' );
t_has( sgnl_wc_rewrite( '<html><head></head><body><a href="x.pdf">P</a></body></html>', 'text/html' ), 'id="sgnl-doc-links"', 'Vereinsdatenbank im Rahmen: Dokumente öffnen ebenfalls in neuem Tab' );

/* =========================================================================
 * Weihnachten & Silvester
 * ====================================================================== */
t_section( 'Weihnachten & Silvester' );
update_option( 'sgnl_season_mode', 'auto' );
t_ok( sgnl_season_active( strtotime( '2026-12-20 12:00:00' ) ), 'Automatisch: im Dezember aktiv' );
t_ok( sgnl_season_active( strtotime( '2027-01-03 12:00:00' ) ), 'Automatisch: Anfang Januar aktiv' );
t_ok( ! sgnl_season_active( strtotime( '2027-03-10 12:00:00' ) ), 'Automatisch: im März aus' );
update_option( 'sgnl_season_mode', 'off' );
t_ok( ! sgnl_season_active( strtotime( '2026-12-20 12:00:00' ) ), 'Ausgeschaltet: auch im Dezember aus' );
update_option( 'sgnl_season_mode', 'xmas' );
t_ok( sgnl_season_active( strtotime( '2027-06-10 12:00:00' ) ), 'Vorschau Weihnachten: immer aktiv' );
update_option( 'sgnl_season_mode', 'auto' );

/* =========================================================================
 * PDF
 * ====================================================================== */
t_section( 'PDF' );
$many = sgnl_events_query( 'upcoming' );
for ( $i = 0; $i < 70; $i++ ) {
	$many[] = array_merge( $many[0], array( 'title' => "Füllwettkampf {$i} mit Umlauten äöüß und einem sehr langen Namen", 'start' => t_day( 100 + $i * 3 ), 'end' => '', 'ausschreibung' => $i % 2 ? 'https://example.org/a.pdf' : '' ) );
}
$pdf = SGNL_Events_PDF::terminplan( $many, time() );
t_eq( substr( $pdf, 0, 8 ), '%PDF-1.4', 'PDF-Kopf' );
t_eq( substr( $pdf, -5 ), '%%EOF', 'PDF-Ende' );
t_ok( preg_match_all( '#/Type /Page /Parent#', $pdf ) > 1, 'Mehrere Seiten' );
t_ok( substr_count( $pdf, '/S /URI' ) >= 35, 'Ausschreibungen sind verlinkt' );
t_ok( ! preg_match( '/^BT .*&#.* Tj ET$/m', gzuncompress_all( $pdf ) ), 'Keine HTML-Zeichen (&#…) im PDF' );
file_put_contents( __DIR__ . '/ci/test.pdf', $pdf );
t_has( $pdf, '/MediaBox [0 0 841.89 595.28]', 'Terminplan ist A4 quer' );
t_has( $pdf, '/BaseFont /Lexend-SemiBold', 'Vereinsschrift ist eingebettet' );
t_has( $pdf, '/Subtype /Image', 'Logo ist eingebettet' );
$fer = SGNL_Events_PDF::months( array(
	array( 'title' => 'Ferien', 'start' => '2026-06-29', 'end' => '2026-08-09', 'cat_slugs' => array( 'ferien' ) ),
	array( 'title' => 'Lager', 'start' => '2026-07-30', 'end' => '2026-08-02', 'cat_slugs' => array( 'wettkampf' ) ),
) );
t_eq( array_map( 'count', $fer ), array( '2026-06' => 1, '2026-07' => 2, '2026-08' => 1 ), 'Ferien stehen in jedem Monat, andere Termine nur im ersten' );
delete_option( 'sgnl_events_pdf_version' );
$st = strtotime( '2027-02-01 12:00:00 UTC' );
t_eq( sgnl_events_pdf_version( $st ), '27.01', 'PDF-Version beginnt im Jahr bei 1' );
t_eq( sgnl_events_pdf_version( $st ), '27.01', '… bleibt ohne Änderung gleich' );
t_eq( sgnl_events_pdf_version( $st + 60 ), '27.02', '… und zählt nach einer Änderung weiter' );
delete_option( 'sgnl_events_pdf_version' );
$fett = t_event( 'Hervorgehobener Termin', array( 'start' => t_day( 20 ), 'hervorheben' => '1' ) );
t_eq( sgnl_event_get( $fett )['hervorheben'], '1', 'Hervorhebung wird gespeichert' );
wp_delete_post( $fett, true );

/* =========================================================================
 * Archivseiten automatisch
 * ====================================================================== */
t_section( 'Archivseite für ein neues Jahr' );
$yy = (int) wp_date( 'Y' ) - 3;
t_event( 'Sehr alter Wettkampf', array( 'start' => $yy . '-06-01' ), 'wettkampf' );
$created = sgnl_events_maybe_create_archive_pages();
t_ok( in_array( $yy, $created, true ), "Seite Archiv {$yy} wird angelegt" );
$pages = sgnl_events_archive_pages();
t_ok( isset( $pages[ $yy ] ) && (int) get_post( $pages[ $yy ] )->post_parent === $archiv_parent, '… unter der Seite Archiv' );
$in_menu = false;
foreach ( wp_get_nav_menu_items( $menu ) as $it ) {
	$in_menu = $in_menu || ( 'page' === $it->object && (int) $it->object_id === (int) ( $pages[ $yy ] ?? 0 ) );
}
t_ok( $in_menu, '… und im Menü' );
t_eq( sgnl_events_maybe_create_archive_pages(), array(), 'Keine doppelte Archivseite' );

/* =========================================================================
 * Offizielle Ankündigungen
 * ====================================================================== */
t_section( 'Offizielle Ankündigungen' );
// Startseite bekommt einen News-Abschnitt (wie auf sgnl.de).
wp_update_post( wp_slash( array(
	'ID'           => $post_with_link,
	'post_content' => get_post( $post_with_link )->post_content . "\n\n<!-- wp:group {\"tagName\":\"section\",\"align\":\"full\",\"anchor\":\"news\",\"layout\":{\"type\":\"constrained\"}} -->\n<section class=\"wp-block-group alignfull\" id=\"news\"><!-- wp:heading {\"textAlign\":\"center\",\"className\":\"is-style-sgnl-lane\"} -->\n<h2 class=\"wp-block-heading has-text-align-center is-style-sgnl-lane\">News</h2>\n<!-- /wp:heading -->\n\n<!-- wp:query {\"queryId\":1,\"query\":{\"perPage\":3,\"pages\":0,\"offset\":0,\"postType\":\"post\",\"order\":\"desc\",\"orderBy\":\"date\",\"inherit\":false},\"align\":\"wide\",\"className\":\"sgnl-news\"} -->\n<div class=\"wp-block-query alignwide sgnl-news\"><!-- wp:post-template {\"layout\":{\"type\":\"grid\",\"columnCount\":3}} -->\n<!-- wp:post-title {\"level\":3,\"isLink\":true} /-->\n<!-- /wp:post-template --></div>\n<!-- /wp:query --></section>\n<!-- /wp:group -->",
) ) );
update_option( 'sgnl_announcements_setup', '1' ); // Kein zweites Anlegen beim ersten Aufruf des Dashboards.
sgnl_ann_seed();
$anns = get_posts( array( 'post_type' => 'sgnl_announce', 'numberposts' => -1, 'orderby' => 'menu_order', 'order' => 'ASC' ) );
t_eq( count( $anns ), 2, 'Weihnachtsfeier und außerordentliche Mitgliederversammlung angelegt' );
t_eq( count( sgnl_ann_items( '2026-11-20' ) ), 2, 'Beide werden vor dem Termin gezeigt' );
t_eq( count( sgnl_ann_items( '2026-12-05' ) ), 2, 'Am Tag des Termins noch sichtbar' );
t_eq( count( sgnl_ann_items( '2026-12-06' ) ), 0, 'Nach dem Termin automatisch ausgeblendet' );
$ah = sgnl_ann_render();
if ( wp_date( 'Y-m-d' ) <= '2026-12-05' ) {
	t_has( $ah, '>Offizielle Ankündigungen</h2>', 'Überschrift des Bereichs' );
	t_eq( substr_count( $ah, '<article class="sgnl-ann__card">' ), 2, 'Zwei Karten' );
	t_has( $ah, '15:00 Uhr', 'Uhrzeit mit „Uhr“' );
	t_has( $ah, 'Mensa der Alfred-Delp-Schule', 'Ort' );
	t_has( $ah, 'href="https://sgnl-portal.de/event.php?id=20"', 'Button zur Anmeldung' );
	t_has( $ah, 'sgnl-ann__pdf', 'PDF-Einladung gekennzeichnet' );
	t_has( $ah, 'Alle Infos', 'Link zur ganzen Ankündigung (Tagesordnung)' );
	t_ok( strpos( $ah, 'Weihnachtsfeier' ) < strpos( $ah, 'Mitgliederversammlung</h3>' ), 'Reihenfolge wie eingestellt' );
	update_post_meta( $anns[1]->ID, '_sgnl_ann_active', '0' );
	t_has( sgnl_ann_render(), 'is-count-1', 'Einzeln ausschaltbar' );
	update_post_meta( $anns[1]->ID, '_sgnl_ann_active', '1' );
	update_option( 'sgnl_announcements', array( 'enabled' => '0', 'title' => 'Offizielle Ankündigungen', 'intro' => '' ) );
	t_eq( sgnl_ann_render(), '', 'Bereich ganz ausschaltbar' );
	update_option( 'sgnl_announcements', array( 'enabled' => '1', 'title' => 'Offizielle Ankündigungen', 'intro' => '' ) );
}
$before = get_post( $post_with_link )->post_content;
// Stand von 1.10.0: Block steht über den News → wird unter die News verschoben.
$news_pos = strpos( $before, '<!-- wp:group {"tagName":"section","align":"full","anchor":"news"' );
wp_update_post( wp_slash( array( 'ID' => $post_with_link, 'post_content' => substr( $before, 0, $news_pos ) . "<!-- wp:sgnl/announcements /-->\n\n" . substr( $before, $news_pos ) ) ) );
t_ok( sgnl_ann_insert_front(), 'Block von über den News verschoben' );
$fc = get_post( $post_with_link )->post_content;
t_eq( substr_count( $fc, 'wp:sgnl/announcements' ), 1, 'Block nur einmal auf der Seite' );
t_ok( strpos( $fc, 'id="news"' ) < strpos( $fc, '<!-- wp:sgnl/announcements /-->' ), 'Direkt unter den News' );
t_ok( ! sgnl_ann_insert_front(), 'Steht er unter den News, bleibt er dort' );
wp_update_post( wp_slash( array( 'ID' => $post_with_link, 'post_content' => $before ) ) );
t_ok( sgnl_ann_insert_front(), 'Block auf der Startseite eingefügt' );
$fc = get_post( $post_with_link )->post_content;
t_ok( strpos( $fc, 'id="news"' ) < strpos( $fc, '<!-- wp:sgnl/announcements /-->' ) && false !== strpos( $fc, '<!-- wp:sgnl/announcements /-->' ), 'Neu eingefügt: direkt unter den News' );
t_eq( parse_blocks( $fc )[0]['attrs']['backgroundColor'] ?? '', 'water', 'Erster Abschnitt bleibt unverändert' );
t_ok( ! sgnl_ann_insert_front(), 'Kein zweites Einfügen' );
$urls[] = wp_make_link_relative( get_permalink( $anns[1] ) );

/* =========================================================================
 * Instagram (API simuliert)
 * ====================================================================== */
t_section( 'Instagram' );
$GLOBALS['sgnl_t_ig'] = array(
	'fail'    => false,
	'refresh' => 0,
	'bilder'  => 0,
	'media'   => array(
		array( 'id' => '1801', 'media_type' => 'IMAGE', 'media_url' => 'https://scontent.cdninstagram.com/v/1801.jpg?x=1', 'permalink' => 'https://www.instagram.com/p/AAA1/', 'caption' => 'Super Wettkampf in Mannheim! #sgneptun', 'timestamp' => '2026-12-10T15:00:00+0000' ),
		array( 'id' => '1802', 'media_type' => 'VIDEO', 'media_url' => 'https://scontent.cdninstagram.com/v/1802.mp4', 'thumbnail_url' => 'https://scontent.cdninstagram.com/v/1802t.jpg', 'permalink' => 'https://www.instagram.com/reel/AAA2/', 'caption' => '', 'timestamp' => '2026-12-08T10:00:00+0000' ),
		array( 'id' => '1803', 'media_type' => 'CAROUSEL_ALBUM', 'media_url' => 'https://scontent.cdninstagram.com/v/1803.jpg', 'permalink' => 'https://www.instagram.com/p/AAA3/', 'caption' => 'Weihnachtsfeier <script>x</script>', 'timestamp' => '2026-12-01T10:00:00+0000' ),
		array( 'id' => '1804', 'media_type' => 'IMAGE', 'media_url' => 'https://scontent.cdninstagram.com/v/1804.jpg', 'permalink' => 'https://evil.example/p/1/', 'caption' => 'fremder Link', 'timestamp' => '2026-11-01T10:00:00+0000' ),
	),
);
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$antwort = function ( $code, $body ) {
		return array( 'headers' => array(), 'body' => wp_json_encode( $body ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	};
	$st = &$GLOBALS['sgnl_t_ig'];
	if ( 0 === strpos( $url, 'https://scontent.cdninstagram.com/' ) ) {
		$st['bilder']++;
		$img = imagecreatetruecolor( 1080, 1080 );
		imagefill( $img, 0, 0, imagecolorallocate( $img, 31, 68, 184 ) );
		imagejpeg( $img, $args['filename'], 80 );
		return array( 'headers' => array( 'content-type' => 'image/jpeg' ), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => $args['filename'] );
	}
	parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
	if ( 0 === strpos( $url, 'https://graph.facebook.com/' ) ) {
		$st['fb'][] = preg_replace( '/\?.*/', '', $url );
		if ( 'EAAsystemnutzer0123456789abcdef' !== ( $q['access_token'] ?? '' ) ) {
			return $antwort( 400, array( 'error' => array( 'message' => 'Invalid OAuth access token' ) ) );
		}
		if ( preg_match( '#/me/assigned_instagram_accounts$#', preg_replace( '/\?.*/', '', $url ) ) ) {
			return $antwort( 200, array( 'data' => array( array( 'id' => '17841400000000001' ) ) ) );
		}
		if ( preg_match( '#/me/#', $url ) ) {
			return $antwort( 400, array( 'error' => array( 'message' => 'Unsupported get request' ) ) );
		}
		if ( preg_match( '#/17841400000000001/media\?#', $url ) ) {
			return $antwort( 200, array( 'data' => $st['media'] ) );
		}
		if ( preg_match( '#/17841400000000001\?#', $url ) ) {
			return $antwort( 200, array( 'id' => '17841400000000001', 'username' => 'sgneptun_test' ) );
		}
		return $antwort( 400, array( 'error' => array( 'message' => 'Unknown path' ) ) );
	}
	if ( 0 !== strpos( $url, 'https://graph.instagram.com/' ) ) {
		return $pre;
	}
	if ( $st['fail'] || ! in_array( $q['access_token'] ?? '', array( 'IGAAtesttoken0123456789abcdef', 'IGAAneuertoken0123456789abcdef' ), true ) ) {
		return $antwort( 400, array( 'error' => array( 'message' => 'Invalid OAuth access token' ) ) );
	}
	if ( false !== strpos( $url, '/refresh_access_token' ) ) {
		$st['refresh']++;
		return $antwort( 200, array( 'access_token' => 'IGAAneuertoken0123456789abcdef', 'token_type' => 'bearer', 'expires_in' => 5184000 ) );
	}
	if ( preg_match( '#/me/media\?#', $url ) ) {
		return $antwort( 200, array( 'data' => $st['media'] ) );
	}
	if ( preg_match( '#/me\?#', $url ) ) {
		return $antwort( 200, array( 'user_id' => '1784', 'username' => 'sgneptun_test' ) );
	}
	return $antwort( 404, array() );
}, 10, 3 );
sgnl_insta_disconnect();
wp_set_current_user( 0 );
t_eq( sgnl_insta_render( array() ), '', 'Nicht verbunden: Besucher sehen nichts' );
t_ok( is_wp_error( sgnl_insta_connect( 'kurz' ) ), 'Unsinniger Schlüssel wird abgelehnt' );
t_ok( is_wp_error( sgnl_insta_connect( 'IGAAfalsch0123456789abcdefghij' ) ) && '' === sgnl_insta_settings()['token'], 'Falscher Schlüssel wird nicht gespeichert' );
t_eq( sgnl_insta_connect( 'IGAAtesttoken0123456789abcdef' ), true, 'Verbinden mit gültigem Schlüssel' );
$ig = sgnl_insta_settings();
t_eq( $ig['username'], 'sgneptun_test', 'Kontoname übernommen' );
$igp = sgnl_insta_posts();
t_eq( implode( ',', wp_list_pluck( $igp, 'id' ) ), '1801,1802,1803', 'Beiträge geladen (fremder Link aussortiert)' );
t_ok( in_array( $GLOBALS['wpdb']->get_var( "SELECT autoload FROM {$GLOBALS['wpdb']->options} WHERE option_name = 'sgnl_insta'" ), array( 'no', 'off' ), true ), 'Schlüssel wird nicht bei jedem Seitenaufruf geladen' );
$igdir = sgnl_insta_dir();
t_ok( file_exists( $igdir['path'] . '/1801.jpg' ) && file_exists( $igdir['path'] . '/1802.jpg' ), 'Bilder liegen auf dem eigenen Server' );
t_ok( $igp[0]['w'] <= 720 && $igp[0]['w'] > 0, 'Bilder verkleinert (' . $igp[0]['w'] . ' px)' );
$igr = sgnl_insta_render( array( 'anzahl' => 6 ) );
t_has( $igr, $igdir['url'] . '/1801.jpg', 'Block zeigt das lokale Bild' );
t_not( $igr, 'cdninstagram', 'Keine Bilder direkt von Instagram' );
t_not( $igr, 'graph.instagram', '… und keine API-Adresse' );
t_has( $igr, 'https://www.instagram.com/p/AAA1/', 'Bild verlinkt den Beitrag' );
t_has( $igr, 'https://www.instagram.com/sgneptun_test/', 'Knopf „Folgen“ zum Profil' );
t_has( $igr, 'Super Wettkampf in Mannheim!', 'Beschriftung als Alternativtext' );
t_has( $igr, 'sgnl-insta__typ', 'Video/mehrere Bilder gekennzeichnet' );
t_not( $igr, '<script>', 'Beschriftung wird entschärft' );
t_ok( false === strpos( $igr, 'IGAA' ), 'Schlüssel taucht nirgends auf' );
t_eq( substr_count( sgnl_insta_render( array( 'anzahl' => 2 ) ), '<li>' ), 2, 'Anzahl einstellbar' );
t_not( sgnl_insta_render( array( 'kopf' => false ) ), 'sgnl-insta__kopf', 'Kopfzeile abschaltbar' );
// Erneut laden: vorhandene Bilder werden nicht nochmal geholt, entfernte gelöscht
$vorher = $GLOBALS['sgnl_t_ig']['bilder'];
array_splice( $GLOBALS['sgnl_t_ig']['media'], 2, 1 ); // 1803 entfernt
sgnl_insta_fetch();
t_eq( $GLOBALS['sgnl_t_ig']['bilder'], $vorher, 'Vorhandene Bilder werden nicht erneut geladen' );
t_ok( ! file_exists( $igdir['path'] . '/1803.jpg' ), 'Gelöschter Beitrag: Bild entfernt' );
// Fehler: alte Beiträge bleiben
$GLOBALS['sgnl_t_ig']['fail'] = true;
t_ok( is_wp_error( sgnl_insta_fetch() ), 'API-Fehler wird gemeldet' );
t_eq( count( sgnl_insta_posts() ), 2, '… die Beiträge bleiben stehen' );
t_has( sgnl_insta_settings()['last_error'], 'Invalid', '… Fehler wird für die Einstellungen gemerkt' );
$GLOBALS['sgnl_t_ig']['fail'] = false;
// Schlüssel verlängern
t_eq( sgnl_insta_maybe_refresh(), false, 'Frischer Schlüssel wird nicht verlängert' );
sgnl_insta_save( array( 'token_set' => time() - 3 * DAY_IN_SECONDS, 'expires' => time() + 50 * DAY_IN_SECONDS ) );
t_eq( sgnl_insta_maybe_refresh(), false, 'Noch lange gültig: nicht verlängern' );
sgnl_insta_save( array( 'expires' => time() + 10 * DAY_IN_SECONDS, 'last_fetch' => 0 ) );
do_action( 'sgnl_insta_cron' );
$ig = sgnl_insta_settings();
t_ok( 1 === $GLOBALS['sgnl_t_ig']['refresh'] && 'IGAAneuertoken0123456789abcdef' === $ig['token'] && $ig['expires'] > time() + 55 * DAY_IN_SECONDS, 'Läuft bald ab: automatisch verlängert' );
t_ok( $ig['last_fetch'] > time() - 60 && '' === $ig['last_error'], 'Hintergrund-Lauf holt neue Beiträge' );
sgnl_insta_schedule();
t_ok( (bool) wp_next_scheduled( 'sgnl_insta_cron' ), 'Hintergrund-Lauf ist eingeplant' );
wp_set_current_user( 1 );
t_has( sgnl_insta_render( array() ), 'sgnl-insta__grid', 'Redakteure sehen den Feed' );
// Trennen
sgnl_insta_disconnect();
t_ok( '' === sgnl_insta_settings()['token'] && ! sgnl_insta_posts() && ! file_exists( $igdir['path'] . '/1801.jpg' ), 'Trennen löscht Schlüssel, Beiträge und Bilder' );
t_has( sgnl_insta_render( array() ), 'noch nicht verbunden', 'Redakteure sehen einen Hinweis' );
// Neuere Meta-Apps: Systemnutzer-Schlüssel (EAA…) über graph.facebook.com
t_ok( is_wp_error( sgnl_insta_connect( 'EAAfalsch0123456789abcdefghij' ) ), 'EAA: falscher Schlüssel wird abgelehnt' );
t_eq( sgnl_insta_connect( 'EAAsystemnutzer0123456789abcdef' ), true, 'EAA: Systemnutzer-Schlüssel, Konto automatisch gefunden' );
$ig = sgnl_insta_settings();
t_eq( $ig['modus'] . '|' . $ig['ig_id'] . '|' . $ig['username'] . '|' . $ig['expires'], 'facebook|17841400000000001|sgneptun_test|0', 'EAA: Modus, Konto-ID, Name, läuft nicht ab' );
t_eq( count( sgnl_insta_posts() ), 2, 'EAA: Beiträge geladen' );
t_ok( in_array( 'https://graph.facebook.com/v26.0/17841400000000001/media', $GLOBALS['sgnl_t_ig']['fb'], true ), 'EAA: Beiträge über graph.facebook.com' );
sgnl_insta_save( array( 'token_set' => time() - 3 * DAY_IN_SECONDS ) );
t_eq( sgnl_insta_maybe_refresh( true ), false, 'EAA: kein Verlängern nötig' );
sgnl_insta_disconnect();
t_eq( sgnl_insta_connect( 'EAAsystemnutzer0123456789abcdef', '17841 40000 0000001' ), true, 'EAA: Konto-ID von Hand (Leerzeichen egal)' );
sgnl_insta_disconnect();
sgnl_insta_schedule();
t_ok( ! wp_next_scheduled( 'sgnl_insta_cron' ), '… und der Hintergrund-Lauf ist ausgeplant' );
// Für den Browser-Test wieder verbinden und eine Seite mit dem Block anlegen
sgnl_insta_connect( 'IGAAtesttoken0123456789abcdef' );
$ig_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Instagram Test', 'post_content' => "<!-- wp:heading {\"className\":\"is-style-sgnl-lane\"} -->\n<h2 class=\"wp-block-heading is-style-sgnl-lane\">Folge uns</h2>\n<!-- /wp:heading -->\n\n<!-- wp:sgnl/instagram {\"align\":\"wide\"} /-->" ) );
$urls[]  = wp_make_link_relative( get_permalink( $ig_page ) );

/* =========================================================================
 * Kontaktdaten ändern
 * ====================================================================== */
t_section( 'Kontaktdaten ändern' );
t_ok( post_type_exists( 'sgnl_kontakt' ), 'Inhaltstyp Datenänderungen ist registriert' );
t_ok( WP_Block_Type_Registry::get_instance()->is_registered( 'sgnl/kontaktdaten' ), 'Block sgnl/kontaktdaten ist registriert' );
t_ok( shortcode_exists( 'sgnl_kontaktdaten' ), 'Kurzcode [sgnl_kontaktdaten] ist registriert' );
$kd_role = get_role( 'sgnl_mitgliederverwaltung' );
t_ok( $kd_role && $kd_role->has_cap( 'edit_sgnl_kontakte' ) && ! $kd_role->has_cap( 'edit_pages' ), 'Rolle Mitgliederverwaltung darf Meldungen, aber keine Seiten bearbeiten' );
t_ok( get_role( 'administrator' )->has_cap( 'edit_others_sgnl_kontakte' ), 'Administrator darf Meldungen sehen' );
t_ok( ! get_role( 'editor' )->has_cap( 'edit_sgnl_kontakte' ), 'Redakteure sehen keine Mitgliedsdaten' );
t_ok( ! get_post_type_object( 'sgnl_kontakt' )->public && ! get_post_type_object( 'sgnl_kontakt' )->show_in_rest, 'Meldungen sind nicht öffentlich und nicht in der REST-API' );

t_ok( sgnl_kd_iban_valid( 'DE89 3704 0044 0532 0130 00' ), 'IBAN: gültige deutsche IBAN' );
t_ok( sgnl_kd_iban_valid( 'at61 1904 3002 3457 3201' ), 'IBAN: österreichische IBAN, Kleinbuchstaben' );
t_ok( ! sgnl_kd_iban_valid( 'DE89 3704 0044 0532 0130 01' ), 'IBAN: falsche Prüfziffer wird erkannt' );
t_ok( ! sgnl_kd_iban_valid( 'DE89 3704 0044 0532 0130' ), 'IBAN: zu kurz wird erkannt' );
t_ok( sgnl_kd_has_iban( "Neue Bankverbindung: DE89 3704 0044 0532 0130 00 bitte ab Januar" ), 'IBAN im Freitext wird erkannt' );
t_ok( ! sgnl_kd_has_iban( "Neue Handynummer 0170 1234567, Lena (DE-Kader 2026)" ) && ! sgnl_kd_has_iban( '' ), '… normaler Text ist keine IBAN' );

$kd_base = array( 'vorname' => 'Erika', 'nachname' => 'Testfrau', 'geburtsdatum' => '2013-05-04', 'wer' => 'eltern', 'melder_name' => 'Max Testfrau', 'datenschutz' => '1' );
$v = sgnl_kd_validate( $kd_base );
t_ok( isset( $v['errors']['bereiche'], $v['errors']['kontakt_email'] ), 'Prüfung: ohne Bereich und ohne E-Mail für Rückfragen' );
$v = sgnl_kd_validate( array_merge( $kd_base, array( 'bereiche' => array( 'anschrift', 'bank' ), 'strasse' => 'Musterweg', 'plz' => '6862x', 'ort' => 'Lampertheim', 'iban' => 'DE89370400440532013000', 'kontakt_email' => 'max@example.org' ) ) );
t_ok( isset( $v['errors']['strasse'], $v['errors']['plz'] ), 'Prüfung: Hausnummer und PLZ' );
t_ok( ! in_array( 'bank', $v['data']['bereiche'], true ) && ! isset( $v['data']['iban'] ), 'Bankverbindung geht nicht online: Bereich und IBAN werden nicht übernommen' );
t_ok( ! array_key_exists( 'bank', sgnl_kd_bereiche() ), 'Kein Bereich „Bankverbindung“ im Formular' );
$v = sgnl_kd_validate( array_merge( $kd_base, array( 'bereiche' => array( 'sonstiges' ), 'nachricht' => 'Neues Konto DE89 3704 0044 0532 0130 00', 'familie' => 'Lena', 'kontakt_email' => 'max@example.org' ) ) );
t_ok( isset( $v['errors']['nachricht'] ) && false !== strpos( $v['errors']['nachricht'], 'per E-Mail' ), 'IBAN unter „Sonstiges“ → abgelehnt mit Hinweis auf E-Mail' );
$v = sgnl_kd_validate( array_merge( $kd_base, array( 'geburtsdatum' => ( (int) wp_date( 'Y' ) + 1 ) . '-01-01', 'bereiche' => array( 'telefon' ), 'kontakt_email' => 'max@example.org' ) ) );
t_ok( isset( $v['errors']['geburtsdatum'], $v['errors']['telefon'] ), 'Prüfung: Geburtsdatum in der Zukunft, keine Telefonnummer' );
$v = sgnl_kd_validate( array_merge( $kd_base, array( 'wer' => 'selbst', 'bereiche' => array( 'email', 'unsinn' ), 'email_neu' => 'erika.neu@example.org', 'iban' => 'DE89370400440532013000' ) ) );
t_eq( $v['errors'], array(), 'Neue E-Mail-Adresse: gültig ohne extra E-Mail für Rückfragen' );
t_eq( $v['data']['kontakt_email'], 'erika.neu@example.org', '… Rückfragen gehen an die neue Adresse' );
t_eq( $v['data']['bereiche'], array( 'email' ), 'Unbekannte Bereiche werden ignoriert' );
t_ok( ! isset( $v['data']['iban'] ) && '' === $v['data']['melder_name'], 'Felder nicht gewählter Bereiche werden nicht gespeichert' );
$v = sgnl_kd_validate( array_merge( $kd_base, array( 'datenschutz' => '', 'bereiche' => array( 'sonstiges' ), 'nachricht' => ' ', 'kontakt_email' => 'max@example.org' ) ) );
t_ok( isset( $v['errors']['datenschutz'], $v['errors']['nachricht'] ), 'Prüfung: Datenschutz-Zustimmung und Text bei „Sonstiges“' );

// Mails abfangen
$GLOBALS['t_mails'] = array();
$kd_mail = function ( $null, $atts ) {
	$atts['pdf_ok'] = array();
	foreach ( (array) $atts['attachments'] as $f ) {
		$atts['pdf_ok'][] = is_file( $f ) && 0 === strpos( (string) file_get_contents( $f ), '%PDF' );
	}
	$GLOBALS['t_mails'][] = $atts;
	return true;
};
add_filter( 'pre_wp_mail', $kd_mail, 10, 2 );
update_option( 'sgnl_kontaktdaten', array( 'empfaenger' => 'mitglieder@example.org, kasse@example.org', 'mail_inhalt' => 'voll', 'portal_schluessel' => str_repeat( 'a', 64 ), 'loeschen_tage' => 180, 'bank_email' => '', 'intro' => 'Testtext über dem Formular' ) );
t_eq( sgnl_kd_bank_email(), 'mitglieder@example.org', 'Bankverbindung an: ohne Einstellung der erste Empfänger' );
$kd_ok = array_merge( $kd_base, array(
	'bereiche'      => array( 'anschrift', 'telefon' ),
	'strasse'       => 'Biedensandstraße 12',
	'plz'           => '68623',
	'ort'           => 'Lampertheim',
	'mobil'         => '0170 1234567',
	'familie'       => "Paul Testfrau\nLena Testfrau",
	'kontakt_email' => 'max@example.org',
	'website'       => '',
) );
$before = wp_count_posts( 'sgnl_kontakt' )->publish;
$r = sgnl_kd_handle( array_merge( $kd_ok, array( 't' => sgnl_kd_token() ) ), '198.51.100.1' );
t_ok( ! $r['ok'] && isset( $r['errors']['_form'] ), 'Zu schnell abgeschickt → Hinweis, nichts gespeichert' );
$r = sgnl_kd_handle( array_merge( $kd_ok, array( 't' => ( time() - 30 ) . '.falsch' ) ), '198.51.100.1' );
t_ok( ! $r['ok'], 'Gefälschter Zeitstempel → nichts gespeichert' );
$r = sgnl_kd_handle( array_merge( $kd_ok, array( 't' => sgnl_kd_token( time() - 30 ), 'website' => 'http://spam.example' ) ), '198.51.100.1' );
t_ok( $r['ok'] && empty( $r['token'] ), 'Verstecktes Feld ausgefüllt (Spam) → „erfolgreich“, aber nichts gespeichert' );
t_eq( (int) wp_count_posts( 'sgnl_kontakt' )->publish, (int) $before, '… keine Meldung angelegt' );
t_eq( count( $GLOBALS['t_mails'] ), 0, '… und keine Mail verschickt' );

// Portal vortäuschen
$GLOBALS['t_portal'] = array( 200, array( 'gefunden' => true, 'emails' => array( 'alt@example.org', 'Max@example.org' ) ) );
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( false === strpos( $url, '/api_mitglied_mail' ) ) {
		return $pre;
	}
	$GLOBALS['t_portal_req'] = $args['body'];
	return array( 'headers' => array(), 'body' => wp_json_encode( $GLOBALS['t_portal'][1] ), 'response' => array( 'code' => $GLOBALS['t_portal'][0], 'message' => '' ), 'cookies' => array(), 'filename' => null );
}, 10, 3 );
$kd_code = function () {
	preg_match( '/^ {4}(\d{6})$/m', end( $GLOBALS['t_mails'] )['message'] ?? '', $m );
	return $m[1] ?? '';
};
$kd_falsch = function ( $c ) {
	return '000000' === $c ? '000001' : '000000';
};

// Bestätigung per Code
$r  = sgnl_kd_handle( array_merge( $kd_ok, array( 't' => sgnl_kd_token( time() - 30 ) ) ), '198.51.100.1' );
$tk = $r['token'] ?? '';
t_ok( $r['ok'] && 32 === strlen( $tk ), 'Gültige Angaben werden vorgemerkt' );
t_eq( (int) wp_count_posts( 'sgnl_kontakt' )->publish, (int) $before, '… aber noch nicht gespeichert' );
t_eq( count( $GLOBALS['t_mails'] ), 1, '… nur eine Mail: der Code' );
t_eq( $GLOBALS['t_mails'][0]['to'] ?? '', 'max@example.org', 'Code geht an die angegebene Adresse' );
t_not( $GLOBALS['t_mails'][0]['message'] ?? '', 'Biedensand', 'Code-Mail enthält keine eingegebenen Angaben' );
$c1 = $kd_code();
t_eq( strlen( $c1 ), 6, 'Code ist 6-stellig' );
t_not( serialize( get_transient( sgnl_kd_pending_key( $tk ) ) ), $c1, 'Code wird nicht im Klartext gespeichert' );
$v = sgnl_kd_verify( $tk, $kd_falsch( $c1 ) );
t_ok( ! $v['ok'] && false !== strpos( $v['error'], 'noch 4' ), 'Falscher Code → abgelehnt, 4 Versuche übrig' );
t_eq( count( $GLOBALS['t_mails'] ), 1, '… keine weitere Mail' );
t_ok( ! sgnl_kd_resend( $tk )['ok'], 'Erneut senden: erst nach einer Minute' );
for ( $i = 0; $i < 4; $i++ ) {
	sgnl_kd_verify( $tk, $kd_falsch( $c1 ) );
}
t_ok( ! sgnl_kd_verify( $tk, $c1 )['ok'], 'Nach 5 falschen Eingaben gilt auch der richtige Code nicht mehr' );
$kd_p = sgnl_kd_pending_get( $tk );
$kd_p['gesendet'] -= 61;
sgnl_kd_pending_set( $tk, $kd_p );
t_ok( sgnl_kd_resend( $tk )['ok'], 'Neuer Code nach einer Minute' );
$c2 = $kd_code();
if ( $c1 !== $c2 ) {
	t_ok( ! sgnl_kd_verify( $tk, $c1 )['ok'], 'Der alte Code gilt nicht mehr' );
}
$_GET = array_merge( $_GET, array( 'kontaktdaten' => 'code', 'vorgang' => $tk ) );
$html = sgnl_kd_render();
t_has( $html, 'autocomplete="one-time-code"', 'Seite „Code eingeben“' );
t_ok( false !== strpos( $html, 'm•••@example.org' ) && false === strpos( $html, 'max@example.org' ), '… Adresse nur verkürzt' );
t_not( $html, 'Biedensand', '… ohne die eingegebenen Angaben' );
$_GET['vorgang'] = str_repeat( 'f', 32 );
t_has( sgnl_kd_render(), 'abgelaufen', 'Unbekannter Vorgang → abgelaufen' );
unset( $_GET['kontaktdaten'], $_GET['vorgang'] );

$GLOBALS['t_mails'] = array();
$v     = sgnl_kd_verify( $tk, ' ' . substr( $c2, 0, 3 ) . ' ' . substr( $c2, 3 ) );
$kd_id = (int) $v['id'];
t_ok( $v['ok'] && $kd_id > 0, 'Richtiger Code → Meldung wird gespeichert (Leerzeichen egal)' );
t_eq( sgnl_kd_verify( $tk, $c2 )['status'], 'abgelaufen', 'Code gilt nur einmal' );
t_ok( str_repeat( 'a', 64 ) === ( $GLOBALS['t_portal_req']['schluessel'] ?? '' ) && '2013-05-04' === ( $GLOBALS['t_portal_req']['geburtsdatum'] ?? '' ), 'Portal wird mit Schlüssel und Geburtsdatum gefragt' );
t_eq( get_the_title( $kd_id ), 'Testfrau, Erika', 'Titel: Nachname, Vorname' );
t_eq( get_post_meta( $kd_id, '_sgnl_kd_status', true ), 'neu', 'Status „neu“' );
$kd_d = sgnl_kd_data( $kd_id );
t_eq( $kd_d['mobil'] ?? '', '0170 1234567', 'Telefonnummer gespeichert' );
t_ok( ! isset( $kd_d['iban'] ), 'Keine Bankdaten gespeichert' );
t_eq( sgnl_kd_count_new(), 1, 'Zähler im Menü: 1 neue Meldung' );
t_eq( count( $GLOBALS['t_mails'] ), 3, 'Drei Mails: hinterlegte Adresse, Verein, angegebene Adresse' );
$m0 = $GLOBALS['t_mails'][0] ?? array();
$m1 = $GLOBALS['t_mails'][1] ?? array();
$m2 = $GLOBALS['t_mails'][2] ?? array();
t_eq( $m0['to'] ?? '', 'alt@example.org', 'Hinweis an die hinterlegte Adresse (gleiche Adresse nicht doppelt)' );
t_has( $m0['message'] ?? '', 'Geändert: Anschrift, Telefon', '… nennt die geänderten Bereiche' );
t_ok( false === strpos( $m0['message'] ?? '', 'Biedensand' ) && false === strpos( $m0['message'] ?? '', '0170' ), '… aber nicht die neuen Angaben' );
t_has( $m1['message'] ?? '', 'Bestätigt per Code: max@example.org', 'Mail an den Verein: bestätigte Adresse' );
t_has( $m1['message'] ?? '', 'Hinweis geschickt an a•••@example.org', '… und Hinweis an die hinterlegte Adresse' );
t_ok( false === strpos( $m2['message'] ?? '', 'a•••' ) && false === strpos( $m2['message'] ?? '', 'alt@' ), 'Bestätigung an die meldende Person verrät die hinterlegte Adresse nicht' );
t_eq( (array) ( $m1['to'] ?? array() ), array( 'mitglieder@example.org', 'kasse@example.org' ), 'Mail an beide eingestellten Empfänger' );
t_has( $m1['subject'] ?? '', 'Erika Testfrau (Anschrift, Telefon)', 'Betreff mit Name und Bereichen' );
t_has( implode( "\n", (array) ( $m1['headers'] ?? array() ) ), 'Reply-To: Max Testfrau <max@example.org>', 'Antworten gehen an das Mitglied' );
t_has( $m1['message'] ?? '', 'Biedensandstraße 12', 'Mail enthält die neue Anschrift' );
t_has( $m1['message'] ?? '', '0170 1234567', 'Mail enthält die neue Telefonnummer' );

t_ok( 1 === count( $m1['pdf_ok'] ?? array() ) && $m1['pdf_ok'][0], 'PDF hängt an der Mail' );
t_eq( $m2['to'] ?? '', 'max@example.org', 'Bestätigung an die angegebene Adresse' );
t_has( $m2['message'] ?? '', 'Biedensandstraße 12', 'Bestätigung nennt die gemeldete Anschrift' );
$tmp_left = glob( trailingslashit( get_temp_dir() ) . 'sgnl-kd-*' );
t_eq( $tmp_left ? count( $tmp_left ) : 0, 0, 'Vorübergehende PDF-Datei wieder gelöscht' );

$pdf = sgnl_kd_pdf( $kd_id );
$raw = gzuncompress_all( $pdf );
t_ok( 0 === strpos( $pdf, '%PDF-1.4' ), 'PDF „Änderung der Mitgliedsdaten“ wird erzeugt' );
t_has( $raw, SGNL_Events_PDF::enc( 'Änderung der Mitgliedsdaten' ), 'PDF: Überschrift' );
t_not( $raw, 'IBAN', 'PDF: keine Bankdaten' );
t_has( $raw, SGNL_Events_PDF::enc( 'Biedensandstraße 12' ), 'PDF: Anschrift mit Umlaut' );
t_has( $raw, 'Lena Testfrau', 'PDF: Familienmitglieder' );
file_put_contents( __DIR__ . '/ci/kontaktdaten.pdf', $pdf );
t_has( sgnl_kd_pdf_name( $kd_id ), 'Datenaenderung-Testfrau-Erika-', 'PDF-Dateiname' );

// Höchstens n Meldungen pro Stunde je Anschluss
$kd_limit = function () {
	return 1;
};
add_filter( 'sgnl_kd_rate_limit', $kd_limit );
$r = sgnl_kd_handle( array_merge( $kd_ok, array( 't' => sgnl_kd_token( time() - 30 ) ) ), '198.51.100.1' );
t_ok( ! $r['ok'] && isset( $r['errors']['_form'] ), 'Zu viele Meldungen vom selben Anschluss → abgelehnt' );
$r = sgnl_kd_handle( array_merge( $kd_ok, array( 't' => sgnl_kd_token( time() - 30 ), 'bereiche' => array( 'email' ), 'email_neu' => 'erika@example.org', 'kontakt_email' => '' ) ), '198.51.100.2' );
t_ok( $r['ok'] && $r['token'], '… anderer Anschluss geht' );
$GLOBALS['t_portal'] = array( 200, array( 'gefunden' => false ) );
$kd_id2 = (int) sgnl_kd_verify( $r['token'], $kd_code() )['id'];
t_ok( $kd_id2 > 0, 'Kein passendes Mitglied: Meldung kommt trotzdem an' );
t_has( sgnl_kd_pruefung_rows( $kd_id2 )[1][1], 'ACHTUNG: Kein passendes Mitglied', '… mit Warnung für die Mitgliederverwaltung' );
$GLOBALS['t_portal'] = array( 500, array() );
t_eq( sgnl_kd_portal_lookup( $kd_ok )['status'], 'fehler', 'Portal nicht erreichbar wird erkannt' );
$kd_mlimit = function () {
	return 1;
};
add_filter( 'sgnl_kd_mail_limit', $kd_mlimit );
$r = sgnl_kd_handle( array_merge( $kd_ok, array( 't' => sgnl_kd_token( time() - 30 ) ) ), '198.51.100.3' );
t_ok( ! $r['ok'] && isset( $r['errors']['_form'] ), 'Zu viele Codes an dieselbe Adresse → abgelehnt' );
remove_filter( 'sgnl_kd_mail_limit', $kd_mlimit );
remove_filter( 'sgnl_kd_rate_limit', $kd_limit );

// Nur Hinweis in der Mail (datensparsam), ohne Bestätigung
$GLOBALS['t_mails'] = array();
update_option( 'sgnl_kontaktdaten', array_merge( sgnl_kd_settings(), array( 'mail_inhalt' => 'hinweis' ) ) );
sgnl_kd_notify( $kd_id );
t_eq( count( $GLOBALS['t_mails'] ), 2, 'Portal nicht erreichbar: Mail an den Verein und Bestätigung gehen trotzdem raus' );
t_ok( empty( $GLOBALS['t_mails'][0]['attachments'] ) && false === strpos( $GLOBALS['t_mails'][0]['message'], 'Biedensand' ) && false !== strpos( $GLOBALS['t_mails'][0]['message'], 'post.php?post=' . $kd_id ), 'Nur Hinweis: kein PDF, keine Angaben, Link ins Dashboard' );
update_option( 'sgnl_kontaktdaten', array_merge( sgnl_kd_settings(), array( 'mail_inhalt' => 'voll', 'portal_schluessel' => '', 'empfaenger' => 'mitglieder@example.org' ) ) );
remove_filter( 'pre_wp_mail', $kd_mail, 10 );

// Formular
$html = sgnl_kd_render();
t_has( $html, 'Testtext über dem Formular', 'Formular: Text aus den Einstellungen' );
t_not( $html, 'sgnl_kd[iban]', 'Formular: kein IBAN-Feld' );
t_has( $html, 'Neue Bankverbindung?', 'Formular: Hinweis zur Bankverbindung' );
t_has( $html, 'href="mailto:mitglieder@example.org?subject=Neue%20Bankverbindung"', '… mit E-Mail-Link' );
update_option( 'sgnl_kontaktdaten', array_merge( sgnl_kd_settings(), array( 'bank_email' => 'kasse@example.org' ) ) );
t_has( sgnl_kd_render(), 'mailto:kasse@example.org', 'Bankverbindung an: eigene Adresse aus den Einstellungen' );
t_has( $html, 'name="sgnl_kd[website]"', 'Formular: verstecktes Spam-Feld' );
t_has( $html, 'href="' . esc_url( get_privacy_policy_url() ? get_privacy_policy_url() : home_url( '/datenschutz/' ) ) . '"', 'Formular: Link zur Datenschutzerklärung' );
$GLOBALS['sgnl_kd_state'] = array( 'data' => array( 'vorname' => 'Erika<script>', 'bereiche' => array( 'anschrift' ) ), 'errors' => array( 'plz' => 'Bitte eine gültige Postleitzahl angeben.' ) );
$html = sgnl_kd_render();
t_has( $html, 'role="alert"', 'Fehler: Hinweis oben' );
t_has( $html, 'aria-invalid="true" aria-describedby="sgnl-kd-plz-err"', 'Fehler: Feld markiert' );
t_has( $html, 'value="Erika&lt;script&gt;"', 'Eingaben bleiben erhalten (maskiert)' );
t_ok( (bool) preg_match( '/value="anschrift"[^>]*checked/', $html ), 'Gewählter Bereich bleibt angehakt' );
unset( $GLOBALS['sgnl_kd_state'] );
$_GET['kontaktdaten'] = 'gesendet';
t_has( sgnl_kd_render(), 'Vielen Dank', 'Nach dem Absenden: Danke-Meldung' );
unset( $_GET['kontaktdaten'] );

// Erledigt + automatisch löschen + Datenschutz-Werkzeuge
sgnl_kd_set_status( $kd_id, 'erledigt' );
t_eq( get_post_meta( $kd_id, '_sgnl_kd_status', true ), 'erledigt', 'Als erledigt markiert' );
t_ok( (int) get_post_meta( $kd_id, '_sgnl_kd_erledigt', true ) > 0 && 'admin' === get_post_meta( $kd_id, '_sgnl_kd_erledigt_von', true ), '… mit Datum und Bearbeiter' );
t_ok( (bool) preg_match( '/\(' . preg_quote( wp_date( 'd.m.Y' ), '/' ) . '\) Tj ET\n[^\n]*\(admin\) Tj/', gzuncompress_all( sgnl_kd_pdf( $kd_id ) ) ), 'PDF: Übernahmedatum und Bearbeiter eingetragen' );
t_eq( sgnl_kd_count_new(), 1, 'Zähler: nur noch die zweite Meldung ist neu' );
$exp = apply_filters( 'wp_privacy_personal_data_exporters', array() );
$ex  = call_user_func( $exp['sgnl-kontaktdaten']['callback'], 'max@example.org', 1 );
t_eq( count( $ex['data'] ), 1, 'Datenschutz-Export findet die Meldung zur E-Mail-Adresse' );
t_eq( sgnl_kd_cleanup(), 0, 'Löschen: frisch erledigte Meldung bleibt' );
t_eq( sgnl_kd_cleanup( time() + 181 * DAY_IN_SECONDS ), 1, 'Löschen: nach 180 Tagen endgültig gelöscht' );
t_ok( null === get_post( $kd_id ) && get_post( $kd_id2 ), '… die offene Meldung bleibt' );
t_ok( (bool) wp_next_scheduled( 'sgnl_kd_cleanup' ), 'Täglicher Löschlauf ist eingeplant' );

// Seite anlegen (für HTTP- und Browser-Tests)
$kd_page = sgnl_kd_create_page();
t_ok( $kd_page && false !== strpos( get_post_field( 'post_content', $kd_page ), '<!-- wp:sgnl/kontaktdaten /-->' ), 'Seite „Kontaktdaten ändern“ wird angelegt' );
t_eq( sgnl_kd_create_page(), $kd_page, '… nur einmal' );
t_eq( sgnl_kd_find_page(), $kd_page, 'Einstellungen finden die Seite' );
$urls[] = wp_make_link_relative( get_permalink( $kd_page ) );
// Browser-Tests: fester Code und keine echten Mails
wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents( WPMU_PLUGIN_DIR . '/sgnl-kd-test.php', "<?php\nadd_filter( 'sgnl_kd_code', function () { return '123456'; } );\nadd_filter( 'pre_wp_mail', '__return_true' );\n" );

/* =========================================================================
 * Zentraler E-Mail-Versand (Microsoft 365)
 * ====================================================================== */
t_section( 'E-Mail-Versand' );
t_ok( ! sgnl_mail_ready(), 'Ohne Zugangsdaten: nicht aktiv' );
$gm_calls = array();
$gm_send  = array( 202, '' );
$gm_http  = function ( $pre, $args, $url ) use ( &$gm_calls, &$gm_send ) {
	$is_tok = false !== strpos( $url, 'login.microsoftonline.com' );
	if ( ! $is_tok && false === strpos( $url, 'graph.microsoft.com' ) ) {
		return $pre;
	}
	$gm_calls[] = array( $is_tok ? 'token' : 'send', $url, $args['body'], $args['headers'] );
	$r = $is_tok ? array( 200, '{"access_token":"tok123","expires_in":3600}' ) : $gm_send;
	return array( 'headers' => array(), 'body' => $r[1], 'response' => array( 'code' => $r[0], 'message' => '' ), 'cookies' => array(), 'filename' => null );
};
add_filter( 'pre_http_request', $gm_http, 5, 3 );
sgnl_mail_save( array( 'tenant' => 'tenant-id', 'client' => 'client-id', 'secret' => 'sehr-geheim', 'absender' => 'no-reply@sgnl.example', 'name' => 'SG Neptun Lampertheim' ) );
t_ok( sgnl_mail_ready(), 'Mit Zugangsdaten: aktiv' );
t_not( serialize( get_option( 'sgnl_mail' ) ), 'sehr-geheim', 'Schlüssel steht nicht im Klartext in der Datenbank' );
t_eq( sgnl_mail_secret(), 'sehr-geheim', '… und lässt sich wieder lesen' );
sgnl_mail_save( array( 'tenant' => 'tenant-id', 'client' => 'client-id', 'secret' => '', 'absender' => 'no-reply@sgnl.example', 'name' => 'SG Neptun Lampertheim' ) );
t_eq( sgnl_mail_secret(), 'sehr-geheim', 'Leeres Schlüsselfeld behält den gespeicherten' );

$gm_file = trailingslashit( get_temp_dir() ) . 'sgnl-anhang.txt';
file_put_contents( $gm_file, 'Anhang-Inhalt' );
$ok = wp_mail( array( 'Erika <erika@example.org>', 'max@example.org' ), 'Grüße aus dem Bad', "Hallo\nWelt", array( 'From: WordPress <wordpress@127.0.0.1>', 'Cc: cc@example.org', 'Bcc: bcc@example.org', 'Reply-To: Team <team@example.org>', 'X-Test: ja' ), array( $gm_file ) );
t_ok( true === $ok, 'wp_mail läuft über Microsoft 365' );
t_has( $gm_calls[0][1] ?? '', '/tenant-id/oauth2/v2.0/token', 'Anmeldung im richtigen Mandanten' );
t_has( $gm_calls[1][1] ?? '', '/users/no-reply%40sgnl.example/sendMail', 'Zentrales Absender-Postfach' );
$gj = json_decode( $gm_calls[1][2] ?? '', true );
$gn = $gj['message'] ?? array();
t_eq( $gn['from']['emailAddress'] ?? '', array( 'address' => 'no-reply@sgnl.example', 'name' => 'SG Neptun Lampertheim' ), 'Absender ist überall die zentrale Adresse' );
t_eq( array( $gn['toRecipients'][0]['emailAddress'] ?? '', $gn['toRecipients'][1]['emailAddress']['address'] ?? '' ), array( array( 'address' => 'erika@example.org', 'name' => 'Erika' ), 'max@example.org' ), 'Alle Empfänger' );
t_eq( array( $gn['ccRecipients'][0]['emailAddress']['address'] ?? '', $gn['bccRecipients'][0]['emailAddress']['address'] ?? '', $gn['replyTo'][0]['emailAddress']['address'] ?? '' ), array( 'cc@example.org', 'bcc@example.org', 'team@example.org' ), 'Cc, Bcc und Antwortadresse' );
t_eq( array( $gn['subject'] ?? '', $gn['body']['contentType'] ?? '' ), array( 'Grüße aus dem Bad', 'HTML' ), 'Betreff mit Umlauten, Textmail wird zu HTML' );
t_ok( false !== strpos( $gn['body']['content'] ?? '', '>Grüße aus dem Bad</h1>' ) && false !== strpos( $gn['body']['content'] ?? '', "Hallo<br />\nWelt" ), '… im Vereinsdesign mit Titel und Text' );
t_eq( array( $gn['attachments'][0]['name'] ?? '', base64_decode( $gn['attachments'][0]['contentBytes'] ?? '' ) ), array( 'sgnl-anhang.txt', 'Anhang-Inhalt' ), 'Anhang' );
t_eq( $gn['internetMessageHeaders'] ?? '', array( array( 'name' => 'X-Test', 'value' => 'ja' ) ), 'Eigene X-Kopfzeile' );
t_eq( $gj['saveToSentItems'] ?? '', false, 'Standard: keine Kopie in „Gesendete Elemente“' );

$gm_calls = array();
wp_mail( 'erika@example.org', 'Zwei', '<p>Hallo</p>', array( 'Content-Type: text/html; charset=UTF-8', 'From: Besucher <besucher@fremd.example>' ) );
$gn = json_decode( $gm_calls[0][2] ?? '', true )['message'] ?? array();
t_eq( count( $gm_calls ), 1, 'Zugriffstoken wird wiederverwendet' );
t_eq( $gn['body'] ?? '', array( 'contentType' => 'HTML', 'content' => '<p>Hallo</p>' ), 'Fertige HTML-Mail bleibt unverändert' );
t_eq( array( $gn['from']['emailAddress']['address'] ?? '', $gn['replyTo'][0]['emailAddress']['address'] ?? '' ), array( 'no-reply@sgnl.example', 'besucher@fremd.example' ), 'Fremder Absender wird zur Antwortadresse' );
t_ok( empty( $gn['ccRecipients'] ) && empty( $gn['attachments'] ), 'Nichts aus der vorigen Mail übrig' );

$gm_calls = array();
wp_mail( 'erika@example.org', 'Teile', "--abc\r\nContent-Type: text/plain\r\n\r\nx\r\n--abc--", array( 'Content-Type: multipart/alternative; boundary="abc"', 'Bcc: bcc@example.org' ) );
$gmime = (string) base64_decode( $gm_calls[0][2] ?? '' );
t_ok( 'text/plain' === ( $gm_calls[0][3]['Content-Type'] ?? '' ) && false !== strpos( $gmime, 'To: erika@example.org' ) && false !== strpos( $gmime, 'Bcc: bcc@example.org' ) && false !== strpos( $gmime, 'no-reply@sgnl.example' ), 'Mehrteilige Mail geht unverändert als MIME raus' );

// Vereinsdesign
$gm_txt = sgnl_mail_text_html( "Link:\r\n<https://sgnl.de/wp-login.php?action=rp&key=abc&login=x>\r\n\r\nSiehe https://sgnl.de/termine. <script>alert(1)</script>" );
t_ok( false !== strpos( $gm_txt, 'href="https://sgnl.de/wp-login.php?action=rp&#038;key=abc&#038;login=x"' ) && false === strpos( $gm_txt, '&lt;https' ), 'Link zum Zurücksetzen des Passworts bleibt vollständig' );
t_ok( false !== strpos( $gm_txt, 'href="https://sgnl.de/termine"' ) && false === strpos( $gm_txt, '<script' ), 'Satzzeichen gehört nicht zum Link, HTML wird maskiert' );
$gm_calls = array();
$GLOBALS['t_mails'] = array();
add_filter( 'sgnl_kd_code', $gm_code = function () {
	return '654321';
} );
$gm_kd = sgnl_kd_start( sgnl_kd_validate( array_merge( $kd_ok, array( 'nachricht' => '' ) ) )['data'], '198.51.100.77' );
sgnl_kd_verify( $gm_kd['token'], '654321' );
remove_filter( 'sgnl_kd_code', $gm_code );
$gm_all = array();
foreach ( $gm_calls as $c ) {
	if ( 'send' === $c[0] ) {
		$gm_all[] = json_decode( $c[2], true )['message'];
	}
}
t_eq( count( $gm_all ), 3, 'Datenänderung: Code, Verein und Bestätigung gehen über den zentralen Versand' );
t_has( $gm_all[0]['body']['content'] ?? '', '>654321</td>', 'Code-Mail: Code groß im Kasten' );
t_ok( false !== strpos( $gm_all[1]['body']['content'] ?? '', 'Biedensandstraße 12</td>' ) && false !== strpos( $gm_all[1]['body']['content'] ?? '', 'Meldung im Dashboard öffnen' ) && 'application/pdf' === ( $gm_all[1]['attachments'][0]['contentType'] ?? '' ), 'Mail an den Verein: Tabelle, Knopf und PDF' );
t_has( $gm_all[1]['body']['content'] ?? '', 'Bitte vor dem Eintragen prüfen', '… Warnung steht oben' );
t_ok( 'HTML' === ( $gm_all[2]['body']['contentType'] ?? '' ) && false !== strpos( $gm_all[2]['body']['content'], 'Biedensandstraße 12</td>' ) && false === strpos( $gm_all[2]['body']['content'], 'Hinterlegte E-Mail' ), 'Bestätigung: Tabelle, aber ohne internes Prüfergebnis' );
foreach ( $gm_all as $i => $m ) {
	file_put_contents( __DIR__ . '/ci/mail-' . $i . '.html', $m['body']['content'] );
}
foreach ( get_posts( array( 'post_type' => 'sgnl_kontakt', 'post_status' => 'any', 'numberposts' => 1, 'orderby' => 'ID', 'order' => 'DESC' ) ) as $gp ) {
	wp_delete_post( $gp->ID, true );
}

// Fehler
$gm_calls = array();
$gm_send  = array( 403, '{"error":{"code":"ErrorAccessDenied","message":"Access is denied."}}' );
t_ok( false === wp_mail( 'erika@example.org', 'Fehler', 'x' ), 'Ohne Ausweichweg: Fehler wird gemeldet' );
t_has( get_option( 'sgnl_mail_status' )['text'] ?? '', 'Mail.Send', '… mit verständlichem Grund' );
$gm_user = get_current_user_id();
wp_set_current_user( 1 );
ob_start();
do_action( 'admin_notices' );
t_has( ob_get_clean(), 'E-Mail-Versand über Microsoft 365 am', 'Hinweis im Dashboard' );
t_has( sgnl_mail_test( 'erika@example.org' ), 'Mail.Send', 'Test-Mail zeigt den Grund' );
$gm_calls = array();
$gm_send  = array( 401, '{}' );
wp_mail( 'erika@example.org', 'Token', 'x' );
t_eq( array_column( $gm_calls, 0 ), array( 'token', 'send', 'token', 'send' ), 'Ungültiges Token: einmal neu anmelden, dann aufgeben' );
t_has( sgnl_mail_error_text( 401, 'AADSTS7000222: expired' ), 'abgelaufen', 'Abgelaufener Schlüssel wird erkannt' );

// Ausweichweg über den Webserver (hier ein Skript statt sendmail)
$gm_out = trailingslashit( get_temp_dir() ) . 'sgnl-sendmail.out';
$gm_bin = trailingslashit( get_temp_dir() ) . 'sgnl-sendmail.sh';
file_put_contents( $gm_bin, "#!/bin/sh\ncat > $gm_out\n" );
chmod( $gm_bin, 0755 );
$gm_init = function ( $p ) use ( $gm_bin ) {
	$p->isSendmail();
	$p->Sendmail = $gm_bin;
};
add_action( 'phpmailer_init', $gm_init );
sgnl_mail_save( array( 'tenant' => 'tenant-id', 'client' => 'client-id', 'absender' => 'no-reply@sgnl.example', 'name' => 'SG Neptun Lampertheim', 'ausweich' => '1' ) );
$gm_send = array( 503, '' );
t_ok( wp_mail( 'erika@example.org', 'Ausweich', '<b>HTML-Inhalt</b>', array( 'Content-Type: text/html' ) ), 'Microsoft 365 gestört: Mail geht über den Webserver raus' );
$gm_raw = is_file( $gm_out ) ? (string) file_get_contents( $gm_out ) : '';
t_ok( false !== strpos( $gm_raw, 'HTML-Inhalt' ) && false !== strpos( $gm_raw, 'From: SG Neptun Lampertheim <no-reply@sgnl.example>' ) && false !== strpos( $gm_raw, 'text/html' ), '… vollständig und mit derselben Absenderadresse' );
t_ok( ! empty( get_option( 'sgnl_mail_status' )['fehler'] ), '… Störung bleibt im Dashboard sichtbar' );
@unlink( $gm_out );
t_ok( '' !== sgnl_mail_test( 'erika@example.org' ) && ! is_file( $gm_out ), 'Test-Mail nimmt nie den Ausweichweg' );
remove_action( 'phpmailer_init', $gm_init );
$gm_send = array( 202, '' );
t_eq( sgnl_mail_test( 'erika@example.org' ), '', 'Test-Mail klappt wieder' );
t_ok( empty( get_option( 'sgnl_mail_status' )['fehler'] ), '… Hinweis verschwindet' );
t_ok( ! sgnl_cache_option_matters( 'sgnl_mail_status' ) && ! sgnl_cache_option_matters( 'sgnl_mail' ), 'Mailversand leert den Seiten-Cache nicht' );
ob_start();
sgnl_mail_page();
$gm_html = ob_get_clean();
t_has( $gm_html, 'no-reply@sgnl.example', 'Einstellungsseite zeigt den Absender' );
t_not( $gm_html, 'sehr-geheim', '… aber nie den Schlüssel' );
wp_set_current_user( $gm_user );
foreach ( array( $gm_file, $gm_bin, $gm_out ) as $f ) {
	@unlink( $f );
}
remove_filter( 'pre_http_request', $gm_http, 5 );
delete_transient( sgnl_mail_token_key() );
delete_option( 'sgnl_mail' );
delete_option( 'sgnl_mail_status' );

/* =========================================================================
 * Mediathek-Ordner (ersetzt FileBird)
 * ====================================================================== */
t_section( 'Mediathek-Ordner' );
require_once SGNL_CORE_DIR . 'inc/migration/class-migration.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
global $wpdb;
t_ok( taxonomy_exists( SGNL_MF_TAX ) && is_taxonomy_hierarchical( SGNL_MF_TAX ), 'Ordner-Taxonomie ist registriert (hierarchisch)' );
t_ok( isset( SGNL_Migration::replaced_plugins()['filebird/filebird.php'] ), 'FileBird steht bei den ersetzten Plugins' );

// Testbilder (echte PNGs, damit die Mediathek Vorschaubilder zeigt)
$mf = array();
foreach ( array( 'Training-1', 'Training-2', 'Wettkampf-1', 'Wettkampf-2', 'Fest-1', 'Logo' ) as $i => $n ) {
	$im = imagecreatetruecolor( 300, 200 );
	imagefilledrectangle( $im, 0, 0, 299, 199, imagecolorallocate( $im, 31 + $i * 30, 68 + $i * 10, 184 - $i * 20 ) );
	imagestring( $im, 5, 24, 90, $n, imagecolorallocate( $im, 255, 255, 255 ) );
	ob_start();
	imagepng( $im );
	$png = ob_get_clean();
	imagedestroy( $im );
	$up  = wp_upload_bits( 'sgnl-mf-' . strtolower( $n ) . '.png', null, $png );
	$aid = wp_insert_attachment( array( 'post_title' => $n, 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ), $up['file'] );
	wp_update_attachment_metadata( $aid, wp_generate_attachment_metadata( $aid, $up['file'] ) );
	$mf[ $n ] = (int) $aid;
}

// FileBird-Tabellen wie im Original (FileBird 6)
$fbv = $wpdb->prefix . 'fbv';
$fbr = $wpdb->prefix . 'fbv_attachment_folder';
$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$fbv}` ( id int(11) NOT NULL AUTO_INCREMENT, name varchar(250) NOT NULL, parent int(11) NOT NULL DEFAULT 0, type int(2) NOT NULL DEFAULT 0, ord int(11) NULL DEFAULT 0, created_by int(11) NULL DEFAULT 0, PRIMARY KEY (id) )" );
$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$fbr}` ( folder_id int(11) unsigned NOT NULL, attachment_id bigint(20) unsigned NOT NULL, UNIQUE KEY folder_id (folder_id, attachment_id) )" );
foreach ( array(
	array( 1, 'Training', 0, 1, 0 ),
	array( 2, 'Wettkämpfe', 0, 0, 0 ),
	array( 3, '2025', 2, 0, 0 ),
	array( 4, '2026', 2, 1, 0 ),
	array( 5, 'Training', 0, 2, 2 ),    // gleicher Name auf gleicher Ebene (FileBird „je Nutzer“)
	array( 6, 'Verwaist', 99, 3, 0 ),   // übergeordneter Ordner fehlt
	array( 7, 'Fest &amp; Feier', 4, 0, 0 ),
) as $r ) {
	$wpdb->insert( $fbv, array( 'id' => $r[0], 'name' => $r[1], 'parent' => $r[2], 'type' => 0, 'ord' => $r[3], 'created_by' => $r[4] ) );
}
foreach ( array( array( 1, 'Training-1' ), array( 1, 'Training-2' ), array( 3, 'Wettkampf-1' ), array( 4, 'Wettkampf-2' ), array( 7, 'Fest-1' ) ) as $r ) {
	$wpdb->insert( $fbr, array( 'folder_id' => $r[0], 'attachment_id' => $mf[ $r[1] ] ) );
}
$wpdb->insert( $fbr, array( 'folder_id' => 1, 'attachment_id' => 999999 ) ); // gelöschte Datei

$res = sgnl_mf_import_filebird( false );
t_eq( $res['folders'], 7, 'FileBird: alle 7 Ordner übernommen' );
t_eq( $res['files'], 5, 'FileBird: 5 Zuordnungen übernommen (gelöschte Datei übersprungen)' );
$by = array();
foreach ( sgnl_mf_folders() as $f ) {
	$by[ $f['name'] ] = $f;
}
$top = array_values( array_map( function ( $f ) { return $f['name']; }, array_filter( sgnl_mf_folders(), function ( $f ) { return 0 === $f['parent']; } ) ) );
t_eq( $top, array( 'Wettkämpfe', 'Training', 'Training (2)', 'Verwaist' ), 'Oberste Ebene in FileBird-Reihenfolge, doppelter Name eindeutig gemacht, verwaister Ordner oben' );
t_ok( isset( $by['2026'], $by['Fest & Feier'] ) && $by['2026']['parent'] === $by['Wettkämpfe']['id'] && $by['Fest & Feier']['parent'] === $by['2026']['id'], 'Unterordner (auch zweite Ebene) hängen richtig, „&“ korrekt' );
t_eq( sgnl_mf_folder_of( $mf['Training-1'] ), $by['Training']['id'], 'Datei liegt im übernommenen Ordner' );
t_eq( $by['Training']['count'], 2, 'Zähler: Training hat 2 Dateien' );
t_eq( $by['Wettkämpfe']['count'], 0, 'Zähler zählt nur direkte Dateien (wie FileBird)' );
$tree = sgnl_mf_tree();
t_eq( $tree['total'] - $tree['none'], 5, 'Alle Dateien / ohne Ordner stimmen' );
$res2 = sgnl_mf_import_filebird( false );
t_ok( 0 === $res2['folders'] && 0 === $res2['files'], 'Zweite Übernahme legt nichts doppelt an' );
t_ok( isset( SGNL_Migration::leftover_tables()[ $fbv ] ) && ! SGNL_Migration::leftover_tables()[ $fbv ]['default'], 'Aufräumen: FileBird-Tabelle wird angeboten, aber nicht vorausgewählt' );

// Anlegen, Umbenennen, Verschieben
$jugend = sgnl_mf_create( 'Jugend' );
t_ok( is_int( $jugend ) && $jugend > 0, 'Ordner anlegen' );
t_eq( get_term( sgnl_mf_create( 'Training' ), SGNL_MF_TAX )->name, 'Training (3)', 'Gleicher Name wird eindeutig gemacht' );
$bambini = sgnl_mf_create( 'Bambini', $jugend );
t_eq( (int) get_term( $bambini, SGNL_MF_TAX )->parent, $jugend, 'Unterordner anlegen' );
t_ok( is_wp_error( sgnl_mf_create( '   ' ) ), 'Leerer Name wird abgelehnt' );
t_ok( true === sgnl_mf_rename( $by['Training (2)']['id'], 'Masters' ) && 'Masters' === get_term( $by['Training (2)']['id'], SGNL_MF_TAX )->name, 'Umbenennen' );
t_ok( is_wp_error( sgnl_mf_move( $by['Wettkämpfe']['id'], $by['2026']['id'] ) ), 'Ordner kann nicht in eigenen Unterordner' );
t_ok( true === sgnl_mf_move( $bambini, 0, array( $bambini ) ), 'Ordner auf oberste Ebene verschieben' );
$top = array_values( array_map( function ( $f ) { return $f['name']; }, array_filter( sgnl_mf_folders(), function ( $f ) { return 0 === $f['parent']; } ) ) );
t_eq( $top[0], 'Bambini', '… an die gewünschte Position (ganz oben)' );

// Dateien einsortieren
t_eq( sgnl_mf_assign( array( $mf['Logo'] ), $bambini ), 1, 'Datei in Ordner legen' );
t_eq( sgnl_mf_folder_of( $mf['Logo'] ), $bambini, '… liegt dort' );
sgnl_mf_assign( array( $mf['Logo'] ), 0 );
t_eq( sgnl_mf_folder_of( $mf['Logo'] ), 0, 'Datei aus dem Ordner nehmen' );

// Filter der Mediathek (wie admin-ajax „query-attachments“)
$mf_query = function ( $value ) {
	$_REQUEST['query'] = array( 'sgnl_ordner' => (string) $value );
	$args              = apply_filters( 'ajax_query_attachments_args', array( 'post_type' => 'attachment', 'post_status' => 'inherit,private', 'posts_per_page' => -1, 'fields' => 'ids' ) );
	unset( $_REQUEST['query'] );
	$ids = array_map( 'intval', get_posts( $args ) );
	sort( $ids );
	return $ids;
};
$exp = array( $mf['Training-1'], $mf['Training-2'] );
sort( $exp );
t_eq( $mf_query( $by['Training']['id'] ), $exp, 'Filter: Ordner zeigt genau seine Dateien' );
$none = $mf_query( -1 );
t_ok( in_array( $mf['Logo'], $none, true ) && ! in_array( $mf['Training-1'], $none, true ), 'Filter: „Ohne Ordner“' );
t_eq( $mf_query( $by['Wettkämpfe']['id'] ), array(), 'Filter: Unterordner-Dateien nicht im übergeordneten Ordner' );

// JSON, Feld in den Details, Upload in Ordner
t_eq( wp_prepare_attachment_for_js( $mf['Training-1'] )['sgnlOrdner'], $by['Training']['id'], 'Ordner steht im JSON der Datei' );
$fields = apply_filters( 'attachment_fields_to_edit', array(), get_post( $mf['Training-1'] ) );
t_has( $fields['sgnl_ordner']['html'] ?? '', '— Fest &amp; Feier', 'Feld „Ordner“ in den Datei-Details mit eingerückten Unterordnern' );
apply_filters( 'attachment_fields_to_save', get_post( $mf['Logo'], ARRAY_A ), array( 'sgnl_ordner' => (string) $jugend ) );
t_eq( sgnl_mf_folder_of( $mf['Logo'] ), $jugend, 'Feld „Ordner“ speichert' );
$_POST['sgnl_ordner'] = (string) $bambini;
$upl                  = wp_insert_attachment( array( 'post_title' => 'Upload', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ), 'upload-test.png' );
unset( $_POST['sgnl_ordner'] );
t_eq( sgnl_mf_folder_of( $upl ), $bambini, 'Upload landet im gewählten Ordner' );
wp_delete_attachment( $upl, true );

// Löschen: Unterordner mit, Dateien bleiben
$n = sgnl_mf_delete( $by['Wettkämpfe']['id'] );
t_eq( $n, 4, 'Ordner samt 3 Unterordnern gelöscht' );
t_ok( get_post( $mf['Wettkampf-2'] ) && 0 === sgnl_mf_folder_of( $mf['Wettkampf-2'] ), 'Dateien bleiben erhalten (jetzt ohne Ordner)' );
$res3 = sgnl_mf_import_filebird( false );
t_eq( $res3['folders'], 0, 'Erneute Übernahme holt hier gelöschte Ordner nicht zurück' );

// FileBird als Vorlage (solange FileBird aktiv ist): Änderung dort wird übernommen
$wpdb->update( $fbr, array( 'folder_id' => 5 ), array( 'attachment_id' => $mf['Training-2'] ) );
$wpdb->insert( $fbv, array( 'id' => 8, 'name' => 'Neu in FileBird', 'parent' => 1, 'ord' => 0 ) );
$res4 = sgnl_mf_import_filebird( true );
t_ok( 1 === $res4['folders'] && sgnl_mf_folder_of( $mf['Training-2'] ) === $by['Training (2)']['id'], 'Abgleich: neuer FileBird-Ordner und verschobene Datei übernommen' );
t_eq( get_term( $by['Training (2)']['id'], SGNL_MF_TAX )->name, 'Training (2)', 'Abgleich: Name wieder wie in FileBird' );

// Zustand für die Browser-Tests
$ziel = sgnl_mf_create( 'E2E Ziel' );
sgnl_mf_assign( array( $mf['Logo'] ), 0 );
file_put_contents( __DIR__ . '/ci/mf.json', wp_json_encode( array( 'training' => $by['Training']['id'], 'ziel' => $ziel, 'masters' => $by['Training (2)']['id'] ) ) );

/* =========================================================================
 * Protokoll (ersetzt Simple History)
 * ====================================================================== */
t_section( 'Protokoll' );
$lt = $wpdb->prefix . 'sgnl_log';
t_eq( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $lt ) ), $lt, 'Tabelle für das Protokoll ist angelegt' );
t_ok( isset( SGNL_Migration::replaced_plugins()['simple-history/index.php'] ), 'Simple History steht bei den ersetzten Plugins' );
t_eq( sgnl_log_anonymize_ip( '203.0.113.77' ), '203.0.113.0', 'IPv4 wird gekürzt' );
t_eq( sgnl_log_anonymize_ip( '2001:db8:1:2:3:4:5:6' ), '2001:db8:1:2::', 'IPv6 wird gekürzt' );
$last_log = function ( $where = '1=1' ) use ( $wpdb, $lt ) {
	return $wpdb->get_row( "SELECT * FROM {$lt} WHERE {$where} ORDER BY id DESC LIMIT 1" ); // phpcs:ignore
};
$lp = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Protokoll-Test' ) );
$r  = $last_log( "object_id = {$lp} AND area = 'inhalt'" );
t_has( $r ? $r->message : '', '„Protokoll-Test“ erstellt und veröffentlicht', 'Neue Seite wird protokolliert' );
t_ok( $r && 1 === (int) $r->user_id && '' !== $r->user_name, '… mit Benutzer' );
wp_update_post( array( 'ID' => $lp, 'post_content' => 'a' ) );
wp_update_post( array( 'ID' => $lp, 'post_content' => 'b' ) );
$r = $last_log( "object_id = {$lp} AND action = 'post_updated'" );
t_ok( $r && 2 === (int) $r->count && false !== strpos( $r->message, '„Protokoll-Test“ bearbeitet' ), 'Mehrfaches Speichern = ein Eintrag mit Zähler (×2)' );
wp_trash_post( $lp );
t_has( $last_log( "object_id = {$lp}" )->message, 'in den Papierkorb gelegt', 'Papierkorb wird protokolliert' );
do_action( 'wp_login', 'admin', get_user_by( 'id', 1 ) );
t_eq( $last_log( "action = 'user_logged_in'" )->area, 'anmeldung', 'Anmeldung wird protokolliert' );
do_action( 'wp_login_failed', 'gibtsnicht' );
do_action( 'wp_login_failed', 'gibtsnicht' );
$r = $last_log( "action = 'user_unknown_login_failed'" );
t_ok( $r && 2 === (int) $r->count && 'warning' === $r->level && false !== strpos( $r->message, '„gibtsnicht“' ), 'Fehlgeschlagene Anmeldungen zusammengefasst (×2, Warnung)' );
do_action( 'activated_plugin', 'hello.php' );
t_has( $last_log( "action = 'plugin_activated'" )->message, 'Plugin „hello.php“ aktiviert', 'Plugin aktiviert wird protokolliert' );
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
set_current_screen( 'options-general' );
$old_name = get_option( 'blogname' );
update_option( 'blogname', 'Neuer Titel' );
t_has( $last_log( "action = 'option_updated'" )->message, '„Neuer Titel“', 'Geänderte Grundeinstellung mit altem und neuem Wert' );
update_option( 'blogname', $old_name );
$GLOBALS['current_screen'] = null;
$q = sgnl_log_query( array( 'area' => 'anmeldung' ) );
t_ok( $q['total'] >= 2 && ! array_filter( $q['rows'], function ( $x ) { return 'anmeldung' !== $x->area; } ), 'Filter nach Bereich' );
$q = sgnl_log_query( array( 's' => 'gibtsnicht' ) );
t_eq( $q['total'], 1, 'Suche' );
$wpdb->insert( $lt, array( 'created' => gmdate( 'Y-m-d H:i:s', time() - 400 * DAY_IN_SECONDS ), 'updated' => gmdate( 'Y-m-d H:i:s', time() - 400 * DAY_IN_SECONDS ), 'area' => 'sonstiges', 'action' => 'alt', 'message' => 'uralt' ) );
t_ok( sgnl_log_purge() >= 1 && null === $last_log( "message = 'uralt'" ), 'Alte Einträge werden gelöscht' );

// Übernahme aus Simple History (Tabellen wie Simple History 5)
$sh  = $wpdb->prefix . 'simple_history';
$shc = $wpdb->prefix . 'simple_history_contexts';
$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$sh}` ( id bigint(20) NOT NULL AUTO_INCREMENT, date datetime NOT NULL, logger varchar(30) DEFAULT NULL, level varchar(20) DEFAULT NULL, message varchar(255) DEFAULT NULL, occasionsID varchar(32) DEFAULT NULL, initiator varchar(16) DEFAULT NULL, PRIMARY KEY (id), KEY date (date) )" );
$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$shc}` ( context_id bigint(20) unsigned NOT NULL AUTO_INCREMENT, history_id bigint(20) unsigned NOT NULL, `key` varchar(255) DEFAULT NULL, value longtext, PRIMARY KEY (context_id), KEY history_id (history_id) )" );
$sh_rows = array(
	array( 3, 'SimplePostLogger', 'info', 'Updated {post_type} "{post_title}"', 'wp_user', array( '_message_key' => 'post_updated', 'post_type' => 'page', 'post_title' => 'Über uns', 'post_id' => $lp, '_user_id' => 1, '_user_login' => 'admin', '_server_remote_addr' => '198.51.100.23' ) ),
	array( 3, 'SimpleUserLogger', 'info', 'Logged in', 'wp_user', array( '_message_key' => 'user_logged_in', '_user_id' => 1, '_user_login' => 'admin' ) ),
	array( 2, 'SimpleUserLogger', 'warning', 'Failed to login with username "{login}" (incorrect password entered)', 'web_user', array( '_message_key' => 'user_login_failed', 'login' => 'admin', '_server_remote_addr' => '198.51.100.99' ) ),
	array( 2, 'SimplePluginLogger', 'info', 'Updated plugin "{plugin_name}" to version {plugin_version}', 'wp_user', array( '_message_key' => 'plugin_updated', 'plugin_name' => 'Contact Form 7', 'plugin_version' => '6.2.6', '_user_id' => 1 ) ),
	array( 1, 'SimpleMediaLogger', 'info', 'Created {post_type} "{attachment_title}"', 'wp_user', array( '_message_key' => 'attachment_created', 'attachment_title' => 'Logo.png', '_user_id' => 1 ) ),
	array( 1, 'SimpleLogger', 'info', 'Custom {thing} happened', 'wp', array( 'thing' => 'Ding' ) ),
	array( -1, 'SimpleUserLogger', 'info', 'Logged in', 'wp_user', array( '_message_key' => 'user_logged_in', '_user_id' => 1 ) ), // nach dem Start des eigenen Protokolls
);
foreach ( $sh_rows as $x ) {
	$wpdb->insert( $sh, array( 'date' => gmdate( 'Y-m-d H:i:s', time() - $x[0] * DAY_IN_SECONDS ), 'logger' => $x[1], 'level' => $x[2], 'message' => $x[3], 'initiator' => $x[4], 'occasionsID' => md5( $x[3] ) ) );
	$hid = $wpdb->insert_id;
	foreach ( $x[5] as $k => $v ) {
		$wpdb->insert( $shc, array( 'history_id' => $hid, 'key' => $k, 'value' => $v ) );
	}
}
delete_option( 'sgnl_log_sh_done' );
delete_option( 'sgnl_log_sh_none' );
$imp = sgnl_log_import_sh();
t_ok( 6 === $imp['imported'] && $imp['done'], 'Simple History: 6 Einträge übernommen (der nach dem Start des eigenen Protokolls nicht – sonst doppelt)' );
$shm = $wpdb->get_col( "SELECT message FROM {$lt} WHERE source = 'simple_history' ORDER BY source_id" ); // phpcs:ignore
t_has( $shm[0] ?? '', '„Über uns“ bearbeitet', 'Simple History: Meldung auf Deutsch (Inhalt)' );
t_eq( $shm[1] ?? '', 'admin hat sich angemeldet', 'Simple History: Anmeldung auf Deutsch' );
t_eq( $shm[2] ?? '', 'Anmeldung als „admin“ fehlgeschlagen (falsches Passwort)', 'Simple History: fehlgeschlagene Anmeldung' );
t_eq( $shm[3] ?? '', 'Plugin „Contact Form 7“ auf Version 6.2.6 aktualisiert', 'Simple History: Plugin-Update' );
t_eq( $shm[4] ?? '', 'Datei „Logo.png“ hochgeladen', 'Simple History: Medien' );
t_eq( $shm[5] ?? '', 'Custom Ding happened', 'Simple History: unbekannte Meldung mit eingesetzten Werten' );
$r = $last_log( "source = 'simple_history' AND action = 'post_updated'" );
t_ok( $r && 1 === (int) $r->user_id && '198.51.100.0' === $r->ip && 'inhalt' === $r->area && $r->created < gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ), 'Simple History: Benutzer, gekürzte IP, Bereich und Datum übernommen' );
t_eq( $last_log( "source = 'simple_history' AND action = 'user_login_failed'" )->area, 'anmeldung', 'Simple History: Anmeldungen im Bereich „Anmeldung“' );
$imp2 = sgnl_log_import_sh();
t_eq( $imp2['imported'], 0, 'Zweite Übernahme legt nichts doppelt an' );
t_ok( isset( SGNL_Migration::leftover_tables()[ $sh ] ) && ! SGNL_Migration::leftover_tables()[ $sh ]['default'], 'Aufräumen: Simple-History-Tabelle wird angeboten, aber nicht vorausgewählt' );

/* =========================================================================
 * Seiten-Cache
 * ====================================================================== */
t_section( 'Seiten-Cache' );
$ch = (string) wp_parse_url( home_url(), PHP_URL_HOST ) . ( wp_parse_url( home_url(), PHP_URL_PORT ) ? ':' . wp_parse_url( home_url(), PHP_URL_PORT ) : '' );
t_ok( sgnl_cache_enabled(), 'Cache ist eingeschaltet' );
t_eq( sgnl_cache_file( '/terminplan/', $ch, '20261213' ), SGNL_CACHE_DIR . '/20261213/' . $ch . '/terminplan/index.html', 'Dateipfad je Tag, Host und Adresse' );
t_eq( sgnl_cache_file( '/terminplan/?x=1', $ch ), '', 'Adressen mit „?“ nie' );
t_eq( sgnl_cache_file( '/terminplan', $ch ), '', 'Ohne Schrägstrich am Ende nie' );
t_eq( sgnl_cache_file( '/wp-admin/', $ch ), '', 'Verwaltung nie' );
t_eq( sgnl_cache_file( '/wp-json/sgnl/', $ch ), '', 'Schnittstelle nie' );
t_eq( sgnl_cache_file( '/x/', 'boese.example.org' ), '', 'Fremde Host-Angabe nie' );
t_eq( sgnl_cache_file( '/a/../b/', $ch ), '', 'Kein Ausbrechen aus dem Ordner' );
t_has( sgnl_cache_file( '/%C3%BCber-uns/', $ch, '20261213' ), '/über-uns/index.html', 'Umlaute wie Apache dekodiert' );
$ht = tempnam( sys_get_temp_dir(), 'ht' );
file_put_contents( $ht, "# BEGIN WordPress\nRewriteEngine On\nRewriteRule . /index.php [L]\n# END WordPress\n" );
sgnl_cache_write_htaccess( true, $ht );
$c = file_get_contents( $ht );
t_ok( 0 === strpos( $c, '# BEGIN SGNL Cache' ) && strpos( $c, '# BEGIN WordPress' ) > 0, '.htaccess: Regeln stehen vor denen von WordPress' );
t_has( $c, '%{TIME_YEAR}%{TIME_MON}%{TIME_DAY}', '.htaccess: Tagesordner' );
t_has( $c, 'wordpress_logged_in_', '.htaccess: Angemeldete bekommen nie den Cache' );
sgnl_cache_write_htaccess( true, $ht );
t_eq( substr_count( file_get_contents( $ht ), '# BEGIN SGNL Cache' ), 1, '.htaccess: Regeln nur einmal' );
sgnl_cache_write_htaccess( false, $ht );
$c = file_get_contents( $ht );
t_ok( false === strpos( $c, 'SGNL Cache' ) && 0 === strpos( $c, '# BEGIN WordPress' ), '.htaccess: Regeln wieder entfernt, WordPress-Teil bleibt' );
@unlink( $ht );
$cf = sgnl_cache_file( '/cache-test/', $ch );
t_ok( sgnl_cache_put( $cf, '<html>x</html>' ) && file_exists( $cf ) && file_exists( SGNL_CACHE_DIR . '/.htaccess' ), 'Seite speichern (mit Schutz-.htaccess im Cache-Ordner)' );
t_ok( sgnl_cache_option_matters( 'sgnl_redirects' ) && sgnl_cache_option_matters( 'sgnl_insta_posts' ) && sgnl_cache_option_matters( 'blogname' ), 'Einstellungen der Website leeren den Cache' );
t_ok( ! sgnl_cache_option_matters( 'sgnl_log_sh_last' ) && ! sgnl_cache_option_matters( 'sgnl_mf_fbv_seen' ) && ! sgnl_cache_option_matters( 'sgnl_insta' ) && ! sgnl_cache_option_matters( 'cron' ), '… interne Zustände nicht' );
unset( $GLOBALS['sgnl_cache_purge_queued'] );
wp_update_post( array( 'ID' => $tp_page, 'post_excerpt' => 'Cache-Test' ) );
t_ok( ! empty( $GLOBALS['sgnl_cache_purge_queued'] ), 'Änderung an einer veröffentlichten Seite leert den Cache' );
unset( $GLOBALS['sgnl_cache_purge_queued'] );
wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Entwurf' ) );
t_ok( empty( $GLOBALS['sgnl_cache_purge_queued'] ), 'Entwürfe leeren den Cache nicht' );
$old = SGNL_CACHE_DIR . '/20200101/' . $ch . '/alt/index.html';
sgnl_cache_put( $old, '<html>alt</html>' );
sgnl_cache_purge( true );
t_ok( ! file_exists( $old ) && file_exists( $cf ), 'Aufräumen: alte Tagesordner weg, heutiger bleibt' );
sgnl_cache_purge();
t_ok( ! file_exists( $cf ), 'Cache leeren' );

/* =========================================================================
 * Theme
 * ====================================================================== */
t_section( 'Theme' );
if ( function_exists( 'sgnl_first_section_color' ) ) {
	$GLOBALS['wp_query']     = new WP_Query( array( 'page_id' => $post_with_link ) );
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
	t_eq( sgnl_first_section_color(), 'var(--wp--preset--color--water)', 'Welle übernimmt die Farbe des ersten Abschnitts' );
	ob_start();
	sgnl_wave();
	t_has( ob_get_clean(), 'fill:var(--wp--preset--color--water)', 'Welle wird eingefärbt' );
	wp_reset_query();
} else {
	t_ok( false, 'Theme SG Neptun ist aktiv' );
}


// Bilder (Theme ab 2.2.0)
if ( function_exists( 'sgnl_img_defer' ) ) {
	$dfr = sgnl_img_defer( '<img src="a.jpg" srcset="a.jpg 100w" sizes="100vw" loading="eager" fetchpriority="low" class="x">' );
	t_ok( false !== strpos( $dfr, 'data-src="a.jpg"' ) && false !== strpos( $dfr, 'data-srcset="a.jpg 100w"' ) && false !== strpos( $dfr, 'data-sizes="100vw"' ) && false !== strpos( $dfr, 'src="data:image/gif' ) && false === strpos( $dfr, 'loading=' ), 'Theme: weitere Kopfbilder werden erst später geladen' );
	set_theme_mod( 'custom_logo', $mf['Logo'] );
	t_has( get_custom_logo(), 'sizes="(max-width: 600px) 63px, 78px"', 'Theme: Logo in Anzeigegröße (sizes)' );
	remove_theme_mod( 'custom_logo' );
	$lurl = wp_get_attachment_url( $mf['Training-1'] );
	$lhtml = '<figure class="wp-block-image sgnl-logo"><img src="' . esc_url( $lurl ) . '" alt=""/></figure>';
	$lout  = render_block( array( 'blockName' => 'core/image', 'attrs' => array( 'className' => 'sgnl-logo' ), 'innerHTML' => $lhtml, 'innerContent' => array( $lhtml ), 'innerBlocks' => array() ) );
	t_ok( false !== strpos( $lout, 'loading="lazy"' ) && false !== strpos( $lout, 'width="300" height="200"' ), 'Theme: alte Bilder ohne Größenangabe bekommen Breite/Höhe und laden erst beim Scrollen' );
}

/* =========================================================================
 * Ergebnis
 * ====================================================================== */
update_option( 'sgnl_team_style', 'start' );
$urls = array_merge( array( '/', '/terminplan/', '/archiv/archiv-' . $y2 . '/', '/wp-json/sgnl/v1/live', '/?sgnl-terminplan=pdf' ), $urls );
file_put_contents( __DIR__ . '/ci/urls.txt', implode( "\n", $urls ) . "\n" );
$ids = array( $tp_page, $archiv_page, $root->ID, $yp->ID, $dlp->ID, $db->ID, $post_with_link, $tp_id, $anns[1]->ID, $kd_page, $teams ); // Mannschaften muss am Ende stehen (e2e)
file_put_contents( __DIR__ . '/ci/editor-ids.txt', implode( ' ', $ids ) . "\n" );

$t = $GLOBALS['sgnl_t'];
echo "\n" . $t['pass'] . ' Prüfungen bestanden, ' . count( $t['fail'] ) . " fehlgeschlagen.\n";
if ( $t['fail'] ) {
	echo "\nFehlgeschlagen:\n - " . implode( "\n - ", $t['fail'] ) . "\n";
	exit( 1 );
}
