<?php
/**
 * Mediathek-Ordner (ersetzt FileBird).
 *
 * Ordner sind eine eigene, hierarchische Taxonomie „sgnl_ordner“ für Anhänge – jede Datei liegt in
 * höchstens einem Ordner. In der Mediathek (Raster und Liste) steht links der Ordnerbaum, in der
 * Medienauswahl (Block-Editor) ebenfalls (auf schmalen Bildschirmen ein Auswahlfeld). Dateien und
 * Ordner lassen sich per Drag & Drop verschieben, neue Uploads landen im gerade gewählten Ordner.
 * Bestehende FileBird-Ordner werden automatisch übernommen.
 *
 * @package sgnl-core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SGNL_MF_TAX', 'sgnl_ordner' );

/* =========================================================================
 * Registrierung & Rechte
 * ====================================================================== */

add_action( 'init', 'sgnl_mf_register' );

/** Taxonomie registrieren. */
function sgnl_mf_register() {
	register_taxonomy( SGNL_MF_TAX, 'attachment', array(
		'labels'                => array(
			'name'          => __( 'Ordner', 'sgnl-core' ),
			'singular_name' => __( 'Ordner', 'sgnl-core' ),
		),
		'hierarchical'          => true,
		'public'                => false,
		'show_ui'               => false,
		'show_in_rest'          => false,
		'show_admin_column'     => false,
		'query_var'             => false,
		'rewrite'               => false,
		'update_count_callback' => '_update_generic_term_count',
		'capabilities'          => array(
			'manage_terms' => sgnl_mf_manage_cap(),
			'edit_terms'   => sgnl_mf_manage_cap(),
			'delete_terms' => sgnl_mf_manage_cap(),
			'assign_terms' => 'upload_files',
		),
	) );
}

/** Recht zum Anlegen, Umbenennen, Verschieben und Löschen von Ordnern. */
function sgnl_mf_manage_cap() {
	return apply_filters( 'sgnl_media_folders_manage_cap', 'edit_others_posts' );
}

/** Darf Ordner verwalten? */
function sgnl_mf_can_manage() {
	return current_user_can( sgnl_mf_manage_cap() );
}

/** Darf Ordner sehen und Dateien einsortieren? */
function sgnl_mf_can_use() {
	return current_user_can( 'upload_files' );
}

/** Ist FileBird (Lite oder Pro) noch aktiv? */
function sgnl_mf_filebird_active() {
	foreach ( (array) get_option( 'active_plugins', array() ) as $p ) {
		if ( 0 === strpos( (string) $p, 'filebird' ) ) {
			return true;
		}
	}
	return false;
}

/** Eigene Oberfläche zeigen? (Solange FileBird aktiv ist, nicht – sonst zwei Ordnerbäume.) */
function sgnl_mf_ui_enabled() {
	return (bool) apply_filters( 'sgnl_media_folders_ui', ! sgnl_mf_filebird_active() );
}

/* =========================================================================
 * Daten
 * ====================================================================== */

/**
 * Existiert der Ordner?
 *
 * @param int $id Ordner-ID.
 * @return bool
 */
function sgnl_mf_exists( $id ) {
	$id = (int) $id;
	if ( $id <= 0 ) {
		return false;
	}
	$t = get_term( $id, SGNL_MF_TAX );
	return $t && ! is_wp_error( $t );
}

/**
 * Lesbarer Name (WordPress speichert z. B. „&“ als „&amp;“).
 *
 * @param string $name Name aus der Datenbank.
 * @return string
 */
function sgnl_mf_plain( $name ) {
	return html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' );
}

/**
 * Eingegebenen Namen bereinigen.
 *
 * @param string $name Name.
 * @return string
 */
function sgnl_mf_clean_name( $name ) {
	$name = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( sgnl_mf_plain( $name ) ) ) );
	return function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 190 ) : substr( $name, 0, 190 );
}

/**
 * Zuordnung Ordner → übergeordneter Ordner.
 *
 * @return array<int,int>
 */
function sgnl_mf_parent_map() {
	$m = get_terms( array( 'taxonomy' => SGNL_MF_TAX, 'hide_empty' => false, 'fields' => 'id=>parent' ) );
	if ( is_wp_error( $m ) ) {
		return array();
	}
	$out = array();
	foreach ( $m as $id => $parent ) {
		$out[ (int) $id ] = (int) $parent;
	}
	return $out;
}

/**
 * Alle Unterordner (beliebig tief).
 *
 * @param int        $id  Ordner-ID.
 * @param array|null $map Ergebnis von sgnl_mf_parent_map().
 * @return int[]
 */
function sgnl_mf_descendants( $id, $map = null ) {
	$map   = null === $map ? sgnl_mf_parent_map() : $map;
	$out   = array();
	$queue = array( (int) $id );
	while ( $queue ) {
		$p = array_shift( $queue );
		foreach ( $map as $c => $pp ) {
			if ( $pp === $p && ! in_array( $c, $out, true ) && $c !== (int) $id ) {
				$out[]   = $c;
				$queue[] = $c;
			}
		}
	}
	return $out;
}

/**
 * Anzahl Dateien direkt in jedem Ordner (ohne Unterordner, wie bei FileBird).
 *
 * @return array<int,int>
 */
function sgnl_mf_direct_counts() {
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT tt.term_id AS id, COUNT(DISTINCT p.ID) AS n
		 FROM {$wpdb->term_relationships} tr
		 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
		 INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
		 WHERE tt.taxonomy = %s AND p.post_type = 'attachment' AND p.post_status <> 'trash'
		 GROUP BY tt.term_id",
		SGNL_MF_TAX
	) );
	$out = array();
	foreach ( (array) $rows as $r ) {
		$out[ (int) $r->id ] = (int) $r->n;
	}
	return $out;
}

/**
 * Alle Dateien und Dateien ohne Ordner zählen.
 *
 * @return array{total:int, none:int}
 */
function sgnl_mf_totals() {
	global $wpdb;
	$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status <> 'trash'" );
	$none  = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*) FROM {$wpdb->posts} p
		 WHERE p.post_type = 'attachment' AND p.post_status <> 'trash'
		 AND NOT EXISTS (
			SELECT 1 FROM {$wpdb->term_relationships} tr
			INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			WHERE tr.object_id = p.ID AND tt.taxonomy = %s
		 )",
		SGNL_MF_TAX
	) );
	return array( 'total' => $total, 'none' => $none );
}

/**
 * Alle Ordner, sortiert (Reihenfolge, dann Name).
 *
 * @return array<int, array{id:int, name:string, parent:int, ord:int, count:int}>
 */
function sgnl_mf_folders() {
	$terms = get_terms( array( 'taxonomy' => SGNL_MF_TAX, 'hide_empty' => false ) );
	if ( is_wp_error( $terms ) ) {
		return array();
	}
	$counts = sgnl_mf_direct_counts();
	$out    = array();
	foreach ( $terms as $t ) {
		$out[] = array(
			'id'     => (int) $t->term_id,
			'name'   => sgnl_mf_plain( $t->name ),
			'parent' => (int) $t->parent,
			'ord'    => (int) get_term_meta( $t->term_id, 'sgnl_ord', true ),
			'count'  => isset( $counts[ (int) $t->term_id ] ) ? $counts[ (int) $t->term_id ] : 0,
		);
	}
	usort( $out, function ( $a, $b ) {
		if ( $a['ord'] !== $b['ord'] ) {
			return $a['ord'] < $b['ord'] ? -1 : 1;
		}
		return strnatcasecmp( $a['name'], $b['name'] );
	} );
	return $out;
}

/**
 * Ordner als flache Liste in Baum-Reihenfolge (für Auswahlfelder).
 *
 * @return array<int, array{id:int, name:string, depth:int}>
 */
function sgnl_mf_flat() {
	$folders  = sgnl_mf_folders();
	$children = array();
	$ids      = array();
	foreach ( $folders as $f ) {
		$ids[ $f['id'] ] = true;
	}
	foreach ( $folders as $f ) {
		$p                = isset( $ids[ $f['parent'] ] ) ? $f['parent'] : 0;
		$children[ $p ][] = $f;
	}
	$out  = array();
	$walk = function ( $pid, $depth ) use ( &$walk, &$out, $children ) {
		foreach ( isset( $children[ $pid ] ) ? $children[ $pid ] : array() as $f ) {
			$out[] = array( 'id' => $f['id'], 'name' => $f['name'], 'depth' => $depth );
			if ( $depth < 50 ) {
				$walk( $f['id'], $depth + 1 );
			}
		}
	};
	$walk( 0, 0 );
	return $out;
}

/**
 * Alles, was der Ordnerbaum braucht.
 *
 * @return array
 */
function sgnl_mf_tree() {
	$t = sgnl_mf_totals();
	return array(
		'folders' => sgnl_mf_folders(),
		'total'   => $t['total'],
		'none'    => $t['none'],
	);
}

/**
 * Ordner einer Datei.
 *
 * @param int $attachment_id Anhang.
 * @return int 0 = ohne Ordner.
 */
function sgnl_mf_folder_of( $attachment_id ) {
	$t = get_the_terms( (int) $attachment_id, SGNL_MF_TAX );
	return ( $t && ! is_wp_error( $t ) ) ? (int) $t[0]->term_id : 0;
}

/**
 * Freien Namen unter einem Ordner finden („Name (2)“ …).
 *
 * @param string $name   Wunschname.
 * @param int    $parent Übergeordneter Ordner.
 * @param int    $except Diesen Ordner nicht mitzählen (Umbenennen/Verschieben).
 * @return string
 */
function sgnl_mf_unique_name( $name, $parent, $except = 0 ) {
	$lower = function ( $s ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s ) : strtolower( $s );
	};
	$taken    = array();
	$siblings = get_terms( array( 'taxonomy' => SGNL_MF_TAX, 'hide_empty' => false, 'parent' => (int) $parent, 'fields' => 'id=>name' ) );
	if ( ! is_wp_error( $siblings ) ) {
		foreach ( $siblings as $id => $n ) {
			if ( (int) $id !== (int) $except ) {
				$taken[] = $lower( sgnl_mf_plain( $n ) );
			}
		}
	}
	$try = $name;
	$i   = 2;
	while ( in_array( $lower( $try ), $taken, true ) ) {
		$try = $name . ' (' . $i++ . ')';
	}
	return $try;
}

/**
 * Nächste freie Position unter einem Ordner.
 *
 * @param int $parent Übergeordneter Ordner.
 * @return int
 */
function sgnl_mf_next_ord( $parent ) {
	$max = 0;
	foreach ( sgnl_mf_folders() as $f ) {
		if ( $f['parent'] === (int) $parent ) {
			$max = max( $max, $f['ord'] );
		}
	}
	return $max + 1;
}

/**
 * Ordner anlegen.
 *
 * @param string $name   Name.
 * @param int    $parent Übergeordneter Ordner (0 = oberste Ebene).
 * @return int|WP_Error Neue Ordner-ID.
 */
function sgnl_mf_create( $name, $parent = 0 ) {
	$name   = sgnl_mf_clean_name( $name );
	$parent = (int) $parent;
	if ( '' === $name ) {
		return new WP_Error( 'sgnl_mf_name', __( 'Bitte einen Namen für den Ordner eingeben.', 'sgnl-core' ) );
	}
	if ( $parent && ! sgnl_mf_exists( $parent ) ) {
		return new WP_Error( 'sgnl_mf_parent', __( 'Der übergeordnete Ordner existiert nicht mehr.', 'sgnl-core' ) );
	}
	$r = wp_insert_term( sgnl_mf_unique_name( $name, $parent ), SGNL_MF_TAX, array( 'parent' => max( 0, $parent ) ) );
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	$id = (int) $r['term_id'];
	update_term_meta( $id, 'sgnl_ord', sgnl_mf_next_ord( $parent ) );
	return $id;
}

/**
 * Ordner umbenennen.
 *
 * @param int    $id   Ordner-ID.
 * @param string $name Neuer Name.
 * @return true|WP_Error
 */
function sgnl_mf_rename( $id, $name ) {
	$id   = (int) $id;
	$name = sgnl_mf_clean_name( $name );
	if ( ! sgnl_mf_exists( $id ) ) {
		return new WP_Error( 'sgnl_mf_missing', __( 'Den Ordner gibt es nicht mehr.', 'sgnl-core' ) );
	}
	if ( '' === $name ) {
		return new WP_Error( 'sgnl_mf_name', __( 'Bitte einen Namen für den Ordner eingeben.', 'sgnl-core' ) );
	}
	$term = get_term( $id, SGNL_MF_TAX );
	$r    = wp_update_term( $id, SGNL_MF_TAX, array( 'name' => sgnl_mf_unique_name( $name, (int) $term->parent, $id ) ) );
	return is_wp_error( $r ) ? $r : true;
}

/**
 * Ordner samt Unterordnern löschen. Die Dateien bleiben erhalten (danach „ohne Ordner“).
 *
 * @param int $id Ordner-ID.
 * @return int|WP_Error Anzahl gelöschter Ordner.
 */
function sgnl_mf_delete( $id ) {
	$id = (int) $id;
	if ( ! sgnl_mf_exists( $id ) ) {
		return new WP_Error( 'sgnl_mf_missing', __( 'Den Ordner gibt es nicht mehr.', 'sgnl-core' ) );
	}
	$ids = array_merge( array( $id ), sgnl_mf_descendants( $id ) );
	$n   = 0;
	// Tiefste zuerst, damit WordPress keine Unterordner nach oben hängt.
	foreach ( array_reverse( $ids ) as $t ) {
		if ( true === wp_delete_term( $t, SGNL_MF_TAX ) ) {
			$n++;
		}
	}
	return $n;
}

/**
 * Ordner verschieben und/oder neu sortieren.
 *
 * @param int   $id     Ordner-ID.
 * @param int   $parent Neuer übergeordneter Ordner (0 = oberste Ebene).
 * @param int[] $order  Gewünschte Reihenfolge der Ordner auf dieser Ebene (leer = ans Ende).
 * @return true|WP_Error
 */
function sgnl_mf_move( $id, $parent, array $order = array() ) {
	$id     = (int) $id;
	$parent = max( 0, (int) $parent );
	if ( ! sgnl_mf_exists( $id ) ) {
		return new WP_Error( 'sgnl_mf_missing', __( 'Den Ordner gibt es nicht mehr.', 'sgnl-core' ) );
	}
	if ( $parent && ! sgnl_mf_exists( $parent ) ) {
		return new WP_Error( 'sgnl_mf_parent', __( 'Der Zielordner existiert nicht mehr.', 'sgnl-core' ) );
	}
	if ( $parent === $id || in_array( $parent, sgnl_mf_descendants( $id ), true ) ) {
		return new WP_Error( 'sgnl_mf_loop', __( 'Ein Ordner kann nicht in sich selbst oder in einen seiner Unterordner verschoben werden.', 'sgnl-core' ) );
	}
	$term = get_term( $id, SGNL_MF_TAX );
	if ( (int) $term->parent !== $parent ) {
		$r = wp_update_term( $id, SGNL_MF_TAX, array(
			'parent' => $parent,
			'name'   => sgnl_mf_unique_name( sgnl_mf_plain( $term->name ), $parent, $id ),
		) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
	}
	// Geschwister in bisheriger Reihenfolge
	$siblings = array();
	foreach ( sgnl_mf_folders() as $f ) {
		if ( $f['parent'] === $parent && $f['id'] !== $id ) {
			$siblings[] = $f['id'];
		}
	}
	$order = array_values( array_unique( array_map( 'intval', $order ) ) );
	$final = array();
	foreach ( $order as $o ) {
		if ( $o === $id || in_array( $o, $siblings, true ) ) {
			$final[] = $o;
		}
	}
	foreach ( $siblings as $s ) {
		if ( ! in_array( $s, $final, true ) ) {
			$final[] = $s;
		}
	}
	if ( ! in_array( $id, $final, true ) ) {
		$final[] = $id;
	}
	foreach ( $final as $i => $fid ) {
		update_term_meta( $fid, 'sgnl_ord', $i + 1 );
	}
	return true;
}

/**
 * Dateien in einen Ordner legen.
 *
 * @param int[] $ids    Anhänge.
 * @param int   $folder Ordner (0 = ohne Ordner).
 * @return int|WP_Error Anzahl verschobener Dateien.
 */
function sgnl_mf_assign( array $ids, $folder ) {
	$folder = (int) $folder;
	if ( $folder && ! sgnl_mf_exists( $folder ) ) {
		return new WP_Error( 'sgnl_mf_missing', __( 'Den Ordner gibt es nicht mehr.', 'sgnl-core' ) );
	}
	$n = 0;
	foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
		if ( $id <= 0 || 'attachment' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			continue;
		}
		wp_set_object_terms( $id, $folder > 0 ? array( $folder ) : array(), SGNL_MF_TAX );
		$n++;
	}
	return $n;
}

/**
 * Bedingung für WP_Query aus dem Ordner-Filter.
 *
 * @param mixed $value null/'' = alle, -1 = ohne Ordner, ID = dieser Ordner (ohne Unterordner).
 * @return array|null
 */
function sgnl_mf_tax_query( $value ) {
	if ( null === $value || '' === $value || 'all' === $value || ! is_scalar( $value ) ) {
		return null;
	}
	$value = (int) $value;
	if ( -1 === $value ) {
		return array( 'taxonomy' => SGNL_MF_TAX, 'operator' => 'NOT EXISTS' );
	}
	if ( $value > 0 ) {
		return array( 'taxonomy' => SGNL_MF_TAX, 'field' => 'term_id', 'terms' => array( $value ), 'include_children' => false );
	}
	return null;
}

/* =========================================================================
 * Mediathek-Abfragen
 * ====================================================================== */

// Raster und Medienauswahl (admin-ajax „query-attachments“). WordPress filtert unbekannte
// Schlüssel vorher heraus, deshalb direkt aus der Anfrage lesen.
add_filter( 'ajax_query_attachments_args', function ( $query ) {
	$raw = null;
	if ( isset( $_REQUEST['query'] ) && is_array( $_REQUEST['query'] ) && isset( $_REQUEST['query']['sgnl_ordner'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		$raw = sanitize_text_field( wp_unslash( $_REQUEST['query']['sgnl_ordner'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
	}
	$tq = sgnl_mf_tax_query( $raw );
	if ( $tq ) {
		$existing             = isset( $query['tax_query'] ) && is_array( $query['tax_query'] ) ? $query['tax_query'] : array();
		$existing[]           = $tq;
		$query['tax_query']   = $existing; // phpcs:ignore WordPress.DB.SlowDBQuery
	}
	return $query;
} );

// Listenansicht (upload.php?mode=list&sgnl_ordner=…)
add_action( 'pre_get_posts', function ( $q ) {
	global $pagenow;
	if ( ! is_admin() || ! $q->is_main_query() || 'upload.php' !== $pagenow || ! isset( $_GET['sgnl_ordner'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		return;
	}
	$tq = sgnl_mf_tax_query( sanitize_text_field( wp_unslash( $_GET['sgnl_ordner'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
	if ( $tq ) {
		$existing   = $q->get( 'tax_query' );
		$existing   = is_array( $existing ) ? $existing : array();
		$existing[] = $tq;
		$q->set( 'tax_query', $existing );
	}
} );

// Ordner im JSON jeder Datei (für die Medienansichten)
add_filter( 'wp_prepare_attachment_for_js', function ( $response, $attachment ) {
	$response['sgnlOrdner'] = sgnl_mf_folder_of( $attachment->ID );
	return $response;
}, 10, 2 );

// Neue Uploads landen im gerade gewählten Ordner
add_action( 'add_attachment', function ( $id ) {
	if ( empty( $_POST['sgnl_ordner'] ) || ! sgnl_mf_can_use() ) { // phpcs:ignore WordPress.Security.NonceVerification
		return;
	}
	$folder = absint( wp_unslash( $_POST['sgnl_ordner'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
	if ( $folder && sgnl_mf_exists( $folder ) ) {
		wp_set_object_terms( $id, array( $folder ), SGNL_MF_TAX );
	}
} );

/**
 * <option>-Liste aller Ordner.
 *
 * @param int $selected Gewählter Ordner.
 * @return string
 */
function sgnl_mf_options_html( $selected ) {
	$html = '<option value="0"' . selected( 0, (int) $selected, false ) . '>' . esc_html__( '– ohne Ordner –', 'sgnl-core' ) . '</option>';
	foreach ( sgnl_mf_flat() as $f ) {
		$html .= '<option value="' . (int) $f['id'] . '"' . selected( $f['id'], (int) $selected, false ) . '>' . esc_html( str_repeat( '— ', $f['depth'] ) . $f['name'] ) . '</option>';
	}
	return $html;
}

// Feld „Ordner“ in den Datei-Details (Medienauswahl, Mediathek, Bearbeiten-Seite)
add_filter( 'attachment_fields_to_edit', function ( $fields, $post ) {
	if ( ! sgnl_mf_ui_enabled() || ! sgnl_mf_can_use() ) {
		return $fields;
	}
	$id                    = (int) $post->ID;
	$fields['sgnl_ordner'] = array(
		'label' => __( 'Ordner', 'sgnl-core' ),
		'input' => 'html',
		'html'  => '<select class="sgnl-mf-field" name="attachments[' . $id . '][sgnl_ordner]" id="attachments-' . $id . '-sgnl_ordner">' . sgnl_mf_options_html( sgnl_mf_folder_of( $id ) ) . '</select>',
	);
	return $fields;
}, 10, 2 );

add_filter( 'attachment_fields_to_save', function ( $post, $attachment ) {
	if ( isset( $attachment['sgnl_ordner'] ) && ! empty( $post['ID'] ) && current_user_can( 'edit_post', (int) $post['ID'] ) ) {
		$folder = absint( $attachment['sgnl_ordner'] );
		if ( ! $folder || sgnl_mf_exists( $folder ) ) {
			wp_set_object_terms( (int) $post['ID'], $folder ? array( $folder ) : array(), SGNL_MF_TAX );
		}
	}
	return $post;
}, 10, 2 );

/* =========================================================================
 * AJAX (Ordnerbaum)
 * ====================================================================== */

add_action( 'wp_ajax_sgnl_mf', 'sgnl_mf_ajax' );

/** Alle Aktionen des Ordnerbaums. */
function sgnl_mf_ajax() {
	check_ajax_referer( 'sgnl_mf', 'nonce' );
	if ( ! sgnl_mf_can_use() ) {
		wp_send_json_error( array( 'message' => __( 'Dafür fehlt die Berechtigung.', 'sgnl-core' ) ), 403 );
	}
	$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
	if ( in_array( $op, array( 'create', 'rename', 'delete', 'move' ), true ) && ! sgnl_mf_can_manage() ) {
		wp_send_json_error( array( 'message' => __( 'Ordner anlegen und ändern dürfen nur Redakteure und Administratoren.', 'sgnl-core' ), 'tree' => sgnl_mf_tree() ), 403 );
	}
	$id    = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
	$extra = array();
	switch ( $op ) {
		case 'tree':
			$r = true;
			break;
		case 'create':
			$r = sgnl_mf_create( isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '', isset( $_POST['parent'] ) ? absint( $_POST['parent'] ) : 0 );
			if ( ! is_wp_error( $r ) ) {
				$extra['id'] = $r;
			}
			break;
		case 'rename':
			$r = sgnl_mf_rename( $id, isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '' );
			break;
		case 'delete':
			$r = sgnl_mf_delete( $id );
			break;
		case 'move':
			$order = isset( $_POST['order'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['order'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$r     = sgnl_mf_move( $id, isset( $_POST['parent'] ) ? absint( $_POST['parent'] ) : 0, $order );
			break;
		case 'assign':
			$ids = isset( $_POST['ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$r   = sgnl_mf_assign( $ids, isset( $_POST['folder'] ) ? absint( $_POST['folder'] ) : 0 );
			if ( ! is_wp_error( $r ) ) {
				$extra['moved'] = $r;
			}
			break;
		default:
			$r = new WP_Error( 'sgnl_mf_op', __( 'Unbekannte Aktion.', 'sgnl-core' ) );
	}
	if ( is_wp_error( $r ) ) {
		wp_send_json_error( array( 'message' => $r->get_error_message(), 'tree' => sgnl_mf_tree() ) );
	}
	if ( function_exists( 'sgnl_log' ) && in_array( $op, array( 'create', 'rename', 'delete' ), true ) ) {
		$name = 'create' === $op ? sgnl_mf_clean_name( isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '' ) : '';
		$msgs = array(
			/* translators: %s: Ordner */
			'create' => sprintf( __( 'Mediathek-Ordner „%s“ angelegt', 'sgnl-core' ), $name ),
			/* translators: %s: Ordner */
			'rename' => sprintf( __( 'Mediathek-Ordner umbenannt in „%s“', 'sgnl-core' ), sgnl_mf_clean_name( isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '' ) ),
			'delete' => __( 'Mediathek-Ordner gelöscht', 'sgnl-core' ),
		);
		sgnl_log( 'medien', 'folder_' . $op, $msgs[ $op ] );
	}
	wp_send_json_success( array_merge( $extra, array( 'tree' => sgnl_mf_tree() ) ) );
}

/* =========================================================================
 * Oberfläche (Skript + Styles)
 * ====================================================================== */

add_action( 'wp_enqueue_media', 'sgnl_mf_enqueue' );
add_action( 'admin_enqueue_scripts', function ( $hook ) {
	if ( 'upload.php' === $hook ) {
		sgnl_mf_enqueue();
	}
} );

/** Ordner-Oberfläche laden (Mediathek und überall, wo die Medienauswahl genutzt wird). */
function sgnl_mf_enqueue() {
	static $done = false;
	if ( $done || ! is_admin() || ! sgnl_mf_can_use() || ! sgnl_mf_ui_enabled() ) {
		return;
	}
	$done = true;
	global $pagenow;
	$page = 'other';
	$deps = array( 'jquery' );
	if ( did_action( 'wp_enqueue_media' ) ) {
		$deps[] = 'media-views';
	}
	if ( 'upload.php' === $pagenow ) {
		$page = did_action( 'wp_enqueue_media' ) ? 'grid' : 'list';
		if ( 'grid' === $page ) {
			$deps[] = 'media-grid';
		}
	}
	$current = null;
	if ( 'list' === $page && isset( $_GET['sgnl_ordner'] ) && '' !== $_GET['sgnl_ordner'] ) { // phpcs:ignore WordPress.Security.NonceVerification
		$current = (int) $_GET['sgnl_ordner']; // phpcs:ignore WordPress.Security.NonceVerification
	}
	wp_enqueue_style( 'sgnl-media-folders', SGNL_CORE_URL . 'assets/media-folders.css', array( 'dashicons' ), sgnl_core_ver( 'assets/media-folders.css' ) );
	wp_enqueue_script( 'sgnl-media-folders', SGNL_CORE_URL . 'assets/media-folders.js', $deps, sgnl_core_ver( 'assets/media-folders.js' ), true );
	wp_localize_script( 'sgnl-media-folders', 'sgnlMF', array(
		'ajax'      => admin_url( 'admin-ajax.php' ),
		'nonce'     => wp_create_nonce( 'sgnl_mf' ),
		'tree'      => sgnl_mf_tree(),
		'canManage' => sgnl_mf_can_manage(),
		'page'      => $page,
		'current'   => $current,
		'i18n'      => array(
			'folders'       => __( 'Ordner', 'sgnl-core' ),
			'newFolder'     => __( 'Neuer Ordner', 'sgnl-core' ),
			'search'        => __( 'Ordner suchen …', 'sgnl-core' ),
			'allFiles'      => __( 'Alle Dateien', 'sgnl-core' ),
			'noFolder'      => __( 'Ohne Ordner', 'sgnl-core' ),
			'allFolders'    => __( 'Alle Ordner', 'sgnl-core' ),
			'newSub'        => __( 'Unterordner anlegen', 'sgnl-core' ),
			'rename'        => __( 'Umbenennen', 'sgnl-core' ),
			'del'           => __( 'Löschen', 'sgnl-core' ),
			'toggle'        => __( 'Auf- oder zuklappen', 'sgnl-core' ),
			/* translators: %s: Ordnername */
			'actions'       => __( 'Aktionen für %s', 'sgnl-core' ),
			/* translators: %s: Ordnername */
			'confirmDelete' => __( 'Ordner „%s“ löschen? Unterordner werden mitgelöscht. Die Dateien bleiben erhalten und landen in „Ohne Ordner“.', 'sgnl-core' ),
			'placeholder'   => __( 'Name des Ordners', 'sgnl-core' ),
			'empty'         => __( 'Noch keine Ordner.', 'sgnl-core' ),
			'noMatch'       => __( 'Kein Ordner gefunden.', 'sgnl-core' ),
			'filterLabel'   => __( 'Nach Ordner filtern', 'sgnl-core' ),
			'oneFile'       => __( '1 Datei', 'sgnl-core' ),
			/* translators: %d: Anzahl */
			'nFiles'        => __( '%d Dateien', 'sgnl-core' ),
			/* translators: 1: „3 Dateien“, 2: Ordnername */
			'movedTo'       => __( '%1$s nach „%2$s“ verschoben', 'sgnl-core' ),
			/* translators: %s: „3 Dateien“ */
			'movedNone'     => __( '%s aus dem Ordner genommen', 'sgnl-core' ),
			'dragHint'      => __( 'Dateien per Drag & Drop auf einen Ordner ziehen', 'sgnl-core' ),
			'error'         => __( 'Das hat nicht geklappt. Bitte die Seite neu laden und es noch einmal versuchen.', 'sgnl-core' ),
		),
	) );
}

/* =========================================================================
 * Übernahme aus FileBird
 * ====================================================================== */

/**
 * FileBird-Tabellen, falls vorhanden.
 *
 * @return array{0:string,1:string|null}|null Ordner-Tabelle, Zuordnungs-Tabelle.
 */
function sgnl_mf_fbv_tables() {
	global $wpdb;
	$f = $wpdb->prefix . 'fbv';
	$r = $wpdb->prefix . 'fbv_attachment_folder';
	if ( $f !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $f ) ) ) ) {
		return null;
	}
	$has_r = $r === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $r ) ) );
	return array( $f, $has_r ? $r : null );
}

/**
 * Ordner und Zuordnungen aus FileBird übernehmen.
 *
 * Mehrfach ausführbar: schon übernommene FileBird-Ordner werden nicht doppelt angelegt – und auch
 * nicht wieder angelegt, wenn sie hier inzwischen gelöscht wurden.
 *
 * @param bool $mirror true = FileBird ist die Vorlage (Namen, Ebenen und Zuordnungen wie dort; solange
 *                     FileBird noch genutzt wird), false = nur Neues ergänzen (Dateien ohne Ordner).
 * @return array{folders:int, files:int, total:int}|null null = keine FileBird-Daten.
 */
function sgnl_mf_import_filebird( $mirror = false ) {
	global $wpdb;
	$tables = sgnl_mf_fbv_tables();
	if ( ! $tables ) {
		return null;
	}
	list( $ft, $rt ) = $tables;
	@set_time_limit( 300 ); // phpcs:ignore
	$res  = array( 'folders' => 0, 'files' => 0, 'total' => 0 );
	$rows = (array) $wpdb->get_results( "SELECT * FROM `{$ft}`", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL

	$res['total'] = count( $rows );
	$by_id        = array();
	foreach ( $rows as $r ) {
		$by_id[ (int) $r['id'] ] = $r;
	}

	// Bereits übernommene FileBird-Ordner
	$map = array();
	$ids = get_terms( array( 'taxonomy' => SGNL_MF_TAX, 'hide_empty' => false, 'fields' => 'ids', 'meta_key' => '_sgnl_fbv_id' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
	foreach ( is_wp_error( $ids ) ? array() : $ids as $tid ) {
		$map[ (int) get_term_meta( $tid, '_sgnl_fbv_id', true ) ] = (int) $tid;
	}
	$seen = array_map( 'intval', (array) get_option( 'sgnl_mf_fbv_seen', array() ) );

	// Eltern vor Kindern (Breitensuche ab der obersten Ebene, Rest = kaputte Verweise)
	$children = array();
	foreach ( $by_id as $fid => $r ) {
		$p                  = (int) $r['parent'];
		$p                  = ( $p && $p !== $fid && isset( $by_id[ $p ] ) ) ? $p : 0;
		$children[ $p ][]   = $fid;
	}
	$order = array();
	$queue = isset( $children[0] ) ? $children[0] : array();
	while ( $queue ) {
		$fid = array_shift( $queue );
		if ( isset( $order[ $fid ] ) ) {
			continue;
		}
		$order[ $fid ] = true;
		foreach ( isset( $children[ $fid ] ) ? $children[ $fid ] : array() as $c ) {
			$queue[] = $c;
		}
	}
	foreach ( array_keys( $by_id ) as $fid ) {
		$order[ $fid ] = true;
	}

	wp_defer_term_counting( true );
	foreach ( array_keys( $order ) as $fid ) {
		$r      = $by_id[ $fid ];
		$p      = (int) $r['parent'];
		$parent = ( $p && isset( $map[ $p ] ) ) ? $map[ $p ] : 0;
		$name   = sgnl_mf_clean_name( (string) $r['name'] );
		if ( '' === $name ) {
			/* translators: %d: FileBird-ID */
			$name = sprintf( __( 'Ordner %d', 'sgnl-core' ), $fid );
		}
		if ( isset( $map[ $fid ] ) ) {
			// Schon übernommen – solange FileBird die Vorlage ist, Name und Ebene angleichen
			if ( $mirror && sgnl_mf_exists( $map[ $fid ] ) ) {
				$term = get_term( $map[ $fid ], SGNL_MF_TAX );
				if ( (int) $term->parent !== $parent && ! in_array( $parent, sgnl_mf_descendants( $map[ $fid ] ), true ) ) {
					wp_update_term( $map[ $fid ], SGNL_MF_TAX, array( 'parent' => $parent, 'name' => sgnl_mf_unique_name( $name, $parent, $map[ $fid ] ) ) );
				} elseif ( sgnl_mf_plain( $term->name ) !== $name && 0 !== strpos( sgnl_mf_plain( $term->name ), $name . ' (' ) ) {
					wp_update_term( $map[ $fid ], SGNL_MF_TAX, array( 'name' => sgnl_mf_unique_name( $name, (int) $term->parent, $map[ $fid ] ) ) );
				}
				update_term_meta( $map[ $fid ], 'sgnl_ord', (int) $r['ord'] );
			}
			continue;
		}
		if ( in_array( $fid, $seen, true ) ) {
			continue; // hier bewusst gelöscht
		}
		$t = wp_insert_term( sgnl_mf_unique_name( $name, $parent ), SGNL_MF_TAX, array( 'parent' => $parent ) );
		if ( is_wp_error( $t ) ) {
			continue;
		}
		$tid = (int) $t['term_id'];
		update_term_meta( $tid, '_sgnl_fbv_id', $fid );
		update_term_meta( $tid, 'sgnl_ord', isset( $r['ord'] ) ? (int) $r['ord'] : 0 );
		$map[ $fid ] = $tid;
		$seen[]      = $fid;
		$res['folders']++;
	}

	// Zuordnungen
	if ( $rt ) {
		$want = array();
		$rels = (array) $wpdb->get_results( "SELECT r.folder_id, r.attachment_id FROM `{$rt}` r INNER JOIN {$wpdb->posts} p ON p.ID = r.attachment_id AND p.post_type = 'attachment' ORDER BY r.attachment_id, r.folder_id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $rels as $rel ) {
			$a = (int) $rel['attachment_id'];
			$f = (int) $rel['folder_id'];
			if ( ! isset( $want[ $a ] ) && isset( $map[ $f ] ) ) {
				$want[ $a ] = $map[ $f ];
			}
		}
		$have = array();
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT tr.object_id AS a, tt.term_id AS f FROM {$wpdb->term_relationships} tr
			 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			 WHERE tt.taxonomy = %s",
			SGNL_MF_TAX
		) );
		foreach ( $rows as $row ) {
			$have[ (int) $row->a ] = (int) $row->f;
		}
		$fbv_terms = array_flip( $map );
		foreach ( $want as $a => $f ) {
			if ( isset( $have[ $a ] ) && ( ! $mirror || $have[ $a ] === $f ) ) {
				continue;
			}
			wp_set_object_terms( $a, array( $f ), SGNL_MF_TAX );
			$res['files']++;
		}
		if ( $mirror ) {
			// In FileBird wieder „ohne Ordner“ → hier auch (nur Ordner, die aus FileBird stammen)
			foreach ( $have as $a => $f ) {
				if ( ! isset( $want[ $a ] ) && isset( $fbv_terms[ $f ] ) ) {
					wp_set_object_terms( $a, array(), SGNL_MF_TAX );
				}
			}
		}
	}
	wp_defer_term_counting( false );

	update_option( 'sgnl_mf_fbv_seen', array_values( array_unique( $seen ) ), false );
	update_option( 'sgnl_mf_fbv_import', array_merge( array( 'time' => time() ), $res ), false );
	return $res;
}

// Einmalig automatisch übernehmen (beim ersten Aufruf des Dashboards nach dem Update)
add_action( 'admin_init', function () {
	if ( wp_doing_ajax() || ! current_user_can( 'upload_files' ) || get_option( 'sgnl_mf_fbv_import' ) ) {
		return;
	}
	if ( ! sgnl_mf_fbv_tables() ) {
		update_option( 'sgnl_mf_fbv_import', array( 'none' => true ), false );
		return;
	}
	if ( ! add_option( 'sgnl_mf_fbv_lock', time(), '', 'no' ) ) {
		if ( (int) get_option( 'sgnl_mf_fbv_lock' ) < time() - 600 ) {
			delete_option( 'sgnl_mf_fbv_lock' );
		}
		return;
	}
	$r = sgnl_mf_import_filebird( sgnl_mf_filebird_active() );
	delete_option( 'sgnl_mf_fbv_lock' );
	if ( $r ) {
		set_transient( 'sgnl_mf_import_notice', $r, DAY_IN_SECONDS );
	}
} );

// Beim Deaktivieren von FileBird noch einmal abgleichen (Änderungen seit der ersten Übernahme)
add_action( 'deactivated_plugin', function ( $plugin ) {
	if ( 0 === strpos( (string) $plugin, 'filebird' ) ) {
		sgnl_mf_import_filebird( true );
	}
} );

add_action( 'admin_notices', function () {
	global $pagenow;
	if ( ! current_user_can( 'upload_files' ) ) {
		return;
	}
	$done = get_transient( 'sgnl_mf_import_notice' );
	if ( $done && current_user_can( 'manage_options' ) ) {
		delete_transient( 'sgnl_mf_import_notice' );
		printf(
			'<div class="notice notice-success is-dismissible"><p><strong>%s</strong> %s</p></div>',
			esc_html__( 'Mediathek-Ordner:', 'sgnl-core' ),
			esc_html( sprintf(
				/* translators: 1: Ordner, 2: Dateien */
				__( '%1$d Ordner und %2$d Zuordnungen aus FileBird übernommen.', 'sgnl-core' ),
				$done['folders'],
				$done['files']
			) )
		);
	}
	if ( 'upload.php' === $pagenow && sgnl_mf_filebird_active() ) {
		printf(
			'<div class="notice notice-info"><p>%s %s</p></div>',
			esc_html__( 'Die Mediathek-Ordner sind jetzt in „SG Neptun Funktionen“ eingebaut und aus FileBird übernommen. Sobald FileBird deaktiviert ist, erscheinen sie hier links.', 'sgnl-core' ),
			current_user_can( 'activate_plugins' ) ? '<a href="' . esc_url( admin_url( 'tools.php?page=sgnl-migration#sgnl-mf' ) ) . '">' . esc_html__( 'FileBird deaktivieren', 'sgnl-core' ) . '</a>' : ''
		);
	}
} );

/**
 * Inhalte, die noch den Galerie-Block von FileBird nutzen.
 *
 * @return int
 */
function sgnl_mf_filebird_block_count() {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status IN ('publish','draft','private','future','pending') AND post_type NOT IN ('revision') AND post_content LIKE %s",
		'%' . $wpdb->esc_like( '<!-- wp:filebird/' ) . '%'
	) );
}

/** Karte auf Werkzeuge → SG Neptun Umstellung. */
function sgnl_mf_migration_card() {
	$info   = get_option( 'sgnl_mf_fbv_import' );
	$tables = sgnl_mf_fbv_tables();
	$active = sgnl_mf_filebird_active();
	$blocks = sgnl_mf_filebird_block_count();
	?>
	<div class="card" id="sgnl-mf">
		<h2><span class="step">8</span><?php esc_html_e( 'Mediathek-Ordner (ersetzt FileBird)', 'sgnl-core' ); ?></h2>
		<p><?php esc_html_e( 'Die Ordner sind jetzt eingebaut: links in Medien → Mediathek (Raster und Liste) und in der Medienauswahl im Editor. Dateien per Drag & Drop auf einen Ordner ziehen (mehrere: erst auswählen), Ordner über „…“ bzw. Rechtsklick anlegen, umbenennen und löschen, per Drag & Drop umsortieren. Neue Uploads landen im gerade gewählten Ordner. Beim Löschen eines Ordners bleiben die Dateien erhalten.', 'sgnl-core' ); ?></p>
		<?php if ( $tables ) : ?>
			<?php if ( is_array( $info ) && isset( $info['time'] ) ) : ?>
				<p class="ok"><?php echo esc_html( sprintf(
					/* translators: 1: Datum, 2: Ordner, 3: Dateien */
					__( 'Aus FileBird übernommen (zuletzt %1$s): %2$d neue Ordner, %3$d Zuordnungen.', 'sgnl-core' ),
					wp_date( 'd.m.Y H:i', (int) $info['time'] ),
					(int) $info['folders'],
					(int) $info['files']
				) ); ?></p>
			<?php endif; ?>
			<?php if ( $active ) : ?>
				<p class="warn"><?php esc_html_e( 'FileBird ist noch aktiv – bitte bei Schritt 3 deaktivieren. Beim Deaktivieren werden die Ordner noch einmal mit FileBird abgeglichen; danach erscheint der neue Ordnerbaum in der Mediathek.', 'sgnl-core' ); ?></p>
			<?php endif; ?>
			<?php if ( $blocks ) : ?>
				<p class="warn"><?php echo esc_html( sprintf(
					/* translators: %d: Anzahl Inhalte */
					_n( '%d Inhalt nutzt noch den Block „FileBird-Galerie“. Er funktioniert ohne FileBird nicht mehr – bitte vorher durch einen normalen Galerie-Block ersetzen.', '%d Inhalte nutzen noch den Block „FileBird-Galerie“. Er funktioniert ohne FileBird nicht mehr – bitte vorher durch einen normalen Galerie-Block ersetzen.', $blocks, 'sgnl-core' ),
					$blocks
				) ); ?></p>
			<?php endif; ?>
			<form method="post">
				<?php wp_nonce_field( 'sgnl_migration' ); ?>
				<button class="button" name="sgnl_action" value="mf_import"><?php esc_html_e( 'Ordner erneut aus FileBird übernehmen', 'sgnl-core' ); ?></button>
				<p class="description"><?php echo $active ? esc_html__( 'Solange FileBird aktiv ist, gilt FileBird als Vorlage.', 'sgnl-core' ) : esc_html__( 'Ergänzt nur noch Ordner und Dateien, die hier noch keinen Ordner haben – Änderungen im neuen Ordnerbaum bleiben erhalten.', 'sgnl-core' ); ?></p>
			</form>
		<?php else : ?>
			<p><?php esc_html_e( 'Keine FileBird-Daten gefunden – die Ordner können direkt in der Mediathek angelegt werden.', 'sgnl-core' ); ?></p>
		<?php endif; ?>
		<p><a class="button button-primary" href="<?php echo esc_url( admin_url( 'upload.php' ) ); ?>"><?php esc_html_e( 'Zur Mediathek', 'sgnl-core' ); ?></a></p>
	</div>
	<?php
}
