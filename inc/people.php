<?php
/**
 * Personen und Gruppen.
 *
 * Personen (Trainer, Vorstand …) werden zentral unter „Personen“ gepflegt und Gruppen zugeordnet
 * (Personen → Gruppen). Gruppen haben eine Art:
 *  - „training“: Trainingsgruppe (1. Mannschaft, Bambini …) – Auswahl bei den Trainingszeiten, mit Farbe
 *  - „team“:     Team (Vorstand, Trainerteam …); mit „auto“ enthält ein Team automatisch alle Personen,
 *                die einer Trainingsgruppe zugeordnet sind (so entsteht das Trainerteam von selbst).
 * Block „Personen“ zeigt eine Gruppe als Karten (gleiches Aussehen wie die Team-Karten des Themes).
 *
 * Beim ersten Laden werden einmalig übernommen (sgnl_people_migrate): Gruppen und Übungsleiter aus den
 * Trainingszeiten sowie die Team-Karten auf den Seiten. Seiten bleiben unverändert, vorher wird gesichert.
 *
 * @package sgnl-core
 */

defined( 'ABSPATH' ) || exit;

const SGNL_PEOPLE_VERSION = 1;

/* -------------------------------------------------------------------------
 * Beitragstyp und Taxonomie
 * ---------------------------------------------------------------------- */
add_action( 'init', function () {
	register_post_type( 'sgnl_person', array(
		'labels'          => array(
			'name'               => __( 'Personen', 'sgnl-core' ),
			'singular_name'      => __( 'Person', 'sgnl-core' ),
			'add_new'            => __( 'Person anlegen', 'sgnl-core' ),
			'add_new_item'       => __( 'Neue Person', 'sgnl-core' ),
			'edit_item'          => __( 'Person bearbeiten', 'sgnl-core' ),
			'all_items'          => __( 'Alle Personen', 'sgnl-core' ),
			'search_items'       => __( 'Personen durchsuchen', 'sgnl-core' ),
			'not_found'          => __( 'Keine Personen gefunden.', 'sgnl-core' ),
			'featured_image'     => __( 'Foto', 'sgnl-core' ),
			'set_featured_image' => __( 'Foto wählen', 'sgnl-core' ),
			'remove_featured_image' => __( 'Foto entfernen', 'sgnl-core' ),
			'use_featured_image' => __( 'Als Foto verwenden', 'sgnl-core' ),
		),
		'public'          => false,
		'show_ui'         => true,
		'show_in_menu'    => true,
		'show_in_rest'    => false,
		'menu_position'   => 26,
		'menu_icon'       => 'dashicons-groups',
		'supports'        => array( 'title', 'thumbnail', 'page-attributes' ),
		'capability_type' => 'page',
		'map_meta_cap'    => true,
	) );
	register_taxonomy( 'sgnl_gruppe', 'sgnl_person', array(
		'labels'            => array(
			'name'          => __( 'Gruppen', 'sgnl-core' ),
			'singular_name' => __( 'Gruppe', 'sgnl-core' ),
			'add_new_item'  => __( 'Neue Gruppe', 'sgnl-core' ),
			'edit_item'     => __( 'Gruppe bearbeiten', 'sgnl-core' ),
			'search_items'  => __( 'Gruppen durchsuchen', 'sgnl-core' ),
			'not_found'     => __( 'Keine Gruppen gefunden.', 'sgnl-core' ),
			'back_to_items' => __( '← Zurück zu den Gruppen', 'sgnl-core' ),
		),
		'public'            => false,
		'show_ui'           => true,
		'show_in_rest'      => false,
		'show_admin_column' => true,
		'hierarchical'      => true, // Haken statt Freitext in der Person
		'rewrite'           => false,
		'capabilities'      => array(
			'manage_terms' => 'edit_pages',
			'edit_terms'   => 'edit_pages',
			'delete_terms' => 'edit_pages',
			'assign_terms' => 'edit_pages',
		),
	) );

	wp_register_script( 'sgnl-people-block', SGNL_CORE_URL . 'assets/people-block.js', array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render' ), sgnl_core_ver( 'assets/people-block.js' ), true );
	register_block_type( 'sgnl/people', array(
		'api_version'     => 3,
		'title'           => __( 'Personen', 'sgnl-core' ),
		'description'     => __( 'Personen einer Gruppe als Karten mit Foto, Aufgabe und E-Mail – gepflegt unter „Personen“.', 'sgnl-core' ),
		'category'        => 'widgets',
		'icon'            => 'groups',
		'keywords'        => array( 'personen', 'trainer', 'vorstand', 'team', 'ansprechpartner' ),
		'editor_script'   => 'sgnl-people-block',
		'supports'        => array( 'html' => false, 'align' => array( 'wide', 'full' ) ),
		'attributes'      => array(
			'group' => array( 'type' => 'string', 'default' => '' ),
			'align' => array( 'type' => 'string', 'default' => 'wide' ),
		),
		'render_callback' => 'sgnl_people_render',
	) );
} );

add_action( 'enqueue_block_editor_assets', function () {
	if ( ! wp_script_is( 'sgnl-people-block', 'registered' ) ) {
		return;
	}
	$opts = array();
	foreach ( sgnl_people_groups() as $g ) {
		$opts[] = array( 'value' => $g->slug, 'label' => $g->name . ( 'training' === $g->art ? ' (Trainingsgruppe)' : '' ) );
	}
	wp_localize_script( 'sgnl-people-block', 'sgnlPeople', array(
		'groups' => $opts,
		'admin'  => admin_url( 'edit.php?post_type=sgnl_person' ),
	) );
} );

/* -------------------------------------------------------------------------
 * Daten
 * ---------------------------------------------------------------------- */

/** Vergleichsschlüssel für Namen (Groß/klein, Leerzeichen, Akzente egal) */
function sgnl_people_key( $s ) {
	return preg_replace( '/[^a-z0-9]/', '', remove_accents( mb_strtolower( wp_strip_all_tags( html_entity_decode( (string) $s, ENT_QUOTES, 'UTF-8' ) ) ) ) );
}

/**
 * Gruppen (sortiert nach Reihenfolge, dann Name), mit ->art, ->farbe, ->auto, ->reihenfolge.
 *
 * @param string $art '' = alle, 'training' oder 'team'.
 * @return WP_Term[]
 */
function sgnl_people_groups( $art = '' ) {
	$terms = get_terms( array( 'taxonomy' => 'sgnl_gruppe', 'hide_empty' => false ) );
	if ( is_wp_error( $terms ) ) {
		return array();
	}
	$out = array();
	foreach ( $terms as $t ) {
		$t->art         = 'training' === get_term_meta( $t->term_id, 'art', true ) ? 'training' : 'team';
		$t->farbe       = (string) get_term_meta( $t->term_id, 'farbe', true );
		$t->auto        = '1' === (string) get_term_meta( $t->term_id, 'auto', true );
		$t->reihenfolge = (int) get_term_meta( $t->term_id, 'reihenfolge', true );
		$t->mail        = sgnl_people_group_mail( $t->term_id );
		if ( '' === $art || $art === $t->art ) {
			$out[] = $t;
		}
	}
	usort( $out, function ( $a, $b ) {
		return array( $a->reihenfolge, $a->name ) <=> array( $b->reihenfolge, $b->name );
	} );
	return $out;
}

/**
 * Zeigt die Gruppe E-Mail-Knöpfe? Eingestellt in der Gruppe; ohne Einstellung nur bei Teams wie dem Vorstand
 * (nicht bei Trainingsgruppen und nicht beim automatischen Trainerteam).
 *
 * @param int $term_id Gruppe.
 * @return bool
 */
function sgnl_people_group_mail( $term_id ) {
	$m = (string) get_term_meta( $term_id, 'mail', true );
	if ( '' !== $m ) {
		return '1' === $m;
	}
	return 'training' !== get_term_meta( $term_id, 'art', true ) && '1' !== (string) get_term_meta( $term_id, 'auto', true );
}

/**
 * Aufgabe einer Person in einer Gruppe.
 * 1. eigene Aufgabe für genau diese Gruppe
 * 2. Trainingsgruppe/Trainerteam: allgemeine Aufgabe nur, wenn die Person in keinem Team (z. B. Vorstand) ist –
 *    sonst „Trainer/in“ (im Trainerteam mit ihren Gruppen)
 * 3. Team: allgemeine Aufgabe
 *
 * @param int     $person_id Person.
 * @param WP_Term $group     Gruppe (aus sgnl_people_groups()).
 * @return string
 */
function sgnl_person_role( $person_id, $group ) {
	$rollen = get_post_meta( $person_id, '_sgnl_p_rollen', true );
	if ( is_array( $rollen ) && '' !== trim( (string) ( $rollen[ $group->term_id ] ?? '' ) ) ) {
		return trim( (string) $rollen[ $group->term_id ] );
	}
	$allg = (string) get_post_meta( $person_id, '_sgnl_p_rolle', true );
	if ( 'training' !== $group->art && empty( $group->auto ) ) {
		return $allg;
	}
	$eigene   = wp_get_object_terms( $person_id, 'sgnl_gruppe', array( 'fields' => 'ids' ) );
	$eigene   = is_wp_error( $eigene ) ? array() : array_map( 'intval', $eigene );
	$im_team  = false;
	$training = array();
	foreach ( sgnl_people_groups() as $g ) {
		if ( ! in_array( (int) $g->term_id, $eigene, true ) ) {
			continue;
		}
		if ( 'training' === $g->art ) {
			$training[] = $g->name;
		} elseif ( ! $g->auto ) {
			$im_team = true;
		}
	}
	if ( '' !== $allg && ! $im_team ) {
		return $allg;
	}
	if ( ! empty( $group->auto ) && $training ) {
		return __( 'Trainer/in', 'sgnl-core' ) . ' · ' . implode( ', ', $training );
	}
	return __( 'Trainer/in', 'sgnl-core' );
}

/**
 * Gruppe zu einem Namen (Schreibweise egal) oder null.
 *
 * @param string $name Name.
 * @return WP_Term|null
 */
function sgnl_people_group_by_name( $name ) {
	$k = sgnl_people_key( $name );
	foreach ( sgnl_people_groups() as $g ) {
		if ( sgnl_people_key( $g->name ) === $k ) {
			return $g;
		}
	}
	return null;
}

/**
 * Daten einer Person.
 *
 * @param WP_Post|int $p Person.
 * @return array id, name, rolle, email, telefon, foto, gruppen (Namen)
 */
function sgnl_person_data( $p ) {
	$p = get_post( $p );
	if ( ! $p || 'sgnl_person' !== $p->post_type ) {
		return array();
	}
	$terms = wp_get_object_terms( $p->ID, 'sgnl_gruppe', array( 'fields' => 'names' ) );
	return array(
		'id'      => (int) $p->ID,
		'name'    => html_entity_decode( get_the_title( $p ), ENT_QUOTES, 'UTF-8' ),
		'rolle'   => (string) get_post_meta( $p->ID, '_sgnl_p_rolle', true ),
		'rollen'  => is_array( get_post_meta( $p->ID, '_sgnl_p_rollen', true ) ) ? get_post_meta( $p->ID, '_sgnl_p_rollen', true ) : array(),
		'email'   => (string) get_post_meta( $p->ID, '_sgnl_p_email', true ),
		'telefon' => (string) get_post_meta( $p->ID, '_sgnl_p_telefon', true ),
		'foto'    => (int) get_post_thumbnail_id( $p ),
		'gruppen' => is_wp_error( $terms ) ? array() : $terms,
	);
}

/**
 * Alle Personen (Reihenfolge, dann Name).
 *
 * @return WP_Post[]
 */
function sgnl_people_all() {
	return get_posts( array(
		'post_type'   => 'sgnl_person',
		'post_status' => array( 'publish', 'draft', 'pending', 'private' ),
		'numberposts' => -1,
		'orderby'     => array( 'menu_order' => 'ASC', 'title' => 'ASC' ),
	) );
}

/**
 * Personen einer Gruppe. Ein Team mit „auto“ enthält zusätzlich alle Personen aus Trainingsgruppen.
 *
 * @param WP_Term|string $group Gruppe oder Slug/Name.
 * @return WP_Post[]
 */
function sgnl_people_in_group( $group ) {
	if ( ! $group instanceof WP_Term ) {
		$g = null;
		foreach ( sgnl_people_groups() as $t ) {
			if ( $t->slug === $group || sgnl_people_key( $t->name ) === sgnl_people_key( $group ) ) {
				$g = $t;
				break;
			}
		}
		$group = $g;
	}
	if ( ! $group ) {
		return array();
	}
	$ids = array( (int) $group->term_id );
	if ( ! empty( $group->auto ) ) {
		foreach ( sgnl_people_groups( 'training' ) as $t ) {
			$ids[] = (int) $t->term_id;
		}
	}
	return get_posts( array(
		'post_type'   => 'sgnl_person',
		'post_status' => 'publish',
		'numberposts' => -1,
		'orderby'     => array( 'menu_order' => 'ASC', 'title' => 'ASC' ),
		'tax_query'   => array( array( 'taxonomy' => 'sgnl_gruppe', 'field' => 'term_id', 'terms' => array_unique( $ids ), 'include_children' => false ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
	) );
}

/**
 * Person zum Namen finden (Schreibweise egal).
 *
 * @param string $name Name.
 * @return int ID oder 0
 */
function sgnl_people_find( $name ) {
	$k = sgnl_people_key( $name );
	if ( '' === $k ) {
		return 0;
	}
	foreach ( sgnl_people_all() as $p ) {
		if ( sgnl_people_key( $p->post_title ) === $k ) {
			return (int) $p->ID;
		}
	}
	return 0;
}

/**
 * Gruppe anlegen oder vorhandene zurückgeben.
 *
 * @param string $name Name.
 * @param string $art  training|team.
 * @param array  $meta farbe, auto, reihenfolge (nur für neue Gruppen bzw. leere Werte).
 * @return int term_id (0 bei Fehler)
 */
function sgnl_people_ensure_group( $name, $art = 'team', $meta = array() ) {
	$name = trim( wp_strip_all_tags( html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' ) ) );
	if ( '' === $name ) {
		return 0;
	}
	$g = sgnl_people_group_by_name( $name );
	if ( $g ) {
		$id = (int) $g->term_id;
	} else {
		$r = wp_insert_term( $name, 'sgnl_gruppe' );
		if ( is_wp_error( $r ) ) {
			return 0;
		}
		$id = (int) $r['term_id'];
		update_term_meta( $id, 'art', 'training' === $art ? 'training' : 'team' );
	}
	foreach ( array( 'farbe', 'auto', 'reihenfolge' ) as $k ) {
		if ( isset( $meta[ $k ] ) && '' === (string) get_term_meta( $id, $k, true ) ) {
			update_term_meta( $id, $k, $meta[ $k ] );
		}
	}
	return $id;
}

/**
 * Person anlegen oder ergänzen (leere Angaben werden gefüllt, Gruppen hinzugefügt – nie etwas überschrieben).
 *
 * @param string $name    Name.
 * @param array  $fields  rolle, email, telefon, foto.
 * @param int[]  $gruppen term_ids.
 * @return int ID
 */
function sgnl_people_ensure( $name, $fields = array(), $gruppen = array() ) {
	$name = trim( wp_strip_all_tags( html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' ) ) );
	if ( '' === $name ) {
		return 0;
	}
	$id = sgnl_people_find( $name );
	if ( ! $id ) {
		$id = (int) wp_insert_post( array( 'post_type' => 'sgnl_person', 'post_status' => 'publish', 'post_title' => $name ) );
		if ( ! $id ) {
			return 0;
		}
	}
	foreach ( array( 'rolle', 'email', 'telefon' ) as $k ) {
		$v = trim( (string) ( $fields[ $k ] ?? '' ) );
		if ( '' !== $v && '' === (string) get_post_meta( $id, '_sgnl_p_' . $k, true ) ) {
			update_post_meta( $id, '_sgnl_p_' . $k, 'email' === $k ? sanitize_email( $v ) : sanitize_text_field( $v ) );
		}
	}
	if ( ! empty( $fields['foto'] ) && ! get_post_thumbnail_id( $id ) && wp_attachment_is_image( (int) $fields['foto'] ) ) {
		set_post_thumbnail( $id, (int) $fields['foto'] );
	}
	$gruppen = array_filter( array_map( 'intval', (array) $gruppen ) );
	if ( $gruppen ) {
		wp_set_object_terms( $id, $gruppen, 'sgnl_gruppe', true );
	}
	return $id;
}

/* -------------------------------------------------------------------------
 * Ausgabe: Block „Personen“
 * ---------------------------------------------------------------------- */

/**
 * Gruppe mit gleichem oder fast gleichem Namen („Bambinis“ ↔ „Bambini“).
 *
 * @param string $name Name.
 * @return WP_Term|null
 */
function sgnl_people_group_similar( $name ) {
	$g = sgnl_people_group_by_name( $name );
	if ( $g ) {
		return $g;
	}
	$k = sgnl_people_key( $name );
	foreach ( sgnl_people_groups() as $t ) {
		$tk = sgnl_people_key( $t->name );
		if ( strlen( $k ) > 4 && ( 0 === strpos( $tk, $k ) || 0 === strpos( $k, $tk ) ) && abs( strlen( $tk ) - strlen( $k ) ) <= 2 ) {
			return $t;
		}
	}
	return null;
}

/**
 * Personen einer Gruppe als Karten (Markup wie die Team-Karten des Themes).
 *
 * @param array $a Attribute: group (Slug oder Name), align.
 * @return string
 */
function sgnl_people_render( $a = array() ) {
	$slug  = (string) ( $a['group'] ?? '' );
	$al    = (string) ( $a['align'] ?? 'wide' );
	$align = in_array( $al, array( 'wide', 'full' ), true ) ? ' align' . $al : '';
	$group = null;
	foreach ( sgnl_people_groups() as $g ) {
		if ( $g->slug === $slug || ( '' !== $slug && sgnl_people_key( $g->name ) === sgnl_people_key( $slug ) ) ) {
			$group = $g;
			break;
		}
	}
	if ( ! $group ) {
		return current_user_can( 'edit_pages' ) ? '<p class="sgnl-people__empty">' . esc_html__( 'Bitte im Block eine Gruppe auswählen.', 'sgnl-core' ) . '</p>' : '';
	}
	$people = sgnl_people_in_group( $group );
	if ( ! $people ) {
		return current_user_can( 'edit_pages' ) ? '<p class="sgnl-people__empty">' . esc_html( sprintf( __( 'Noch keine Personen in „%s“ – unter „Personen“ zuordnen.', 'sgnl-core' ), $group->name ) ) . '</p>' : '';
	}
	$h = '<div class="wp-block-group sgnl-team sgnl-people' . esc_attr( $align ) . '" data-gruppe="' . esc_attr( $group->slug ) . '">';
	foreach ( $people as $p ) {
		$d     = sgnl_person_data( $p );
		$rolle = sgnl_person_role( $d['id'], $group );
		$h .= '<div class="wp-block-group sgnl-person">';
		$h .= '<figure class="wp-block-image is-style-sgnl-portrait">'
			. ( $d['foto'] ? wp_get_attachment_image( $d['foto'], 'medium', false, array( 'alt' => $d['name'], 'loading' => 'lazy' ) ) : '<span class="sgnl-person__initialen" aria-hidden="true">' . esc_html( sgnl_people_initials( $d['name'] ) ) . '</span>' )
			. '</figure>';
		$h .= '<h3 class="wp-block-heading">' . esc_html( $d['name'] ) . '</h3>';
		if ( '' !== $rolle ) {
			$h .= '<p>' . esc_html( $rolle ) . '</p>';
		}
		if ( '' !== $d['telefon'] ) {
			$h .= '<p class="sgnl-person__tel"><a href="tel:' . esc_attr( preg_replace( '/[^0-9+]/', '', $d['telefon'] ) ) . '">' . esc_html( $d['telefon'] ) . '</a></p>';
		}
		if ( $group->mail && '' !== $d['email'] && is_email( $d['email'] ) ) {
			$h .= '<div class="wp-block-buttons"><div class="wp-block-button is-style-sgnl-mail"><a class="wp-block-button__link wp-element-button" href="mailto:' . esc_attr( antispambot( $d['email'] ) ) . '">' . esc_html__( 'E-Mail', 'sgnl-core' ) . '</a></div></div>';
		}
		$h .= '</div>';
	}
	$h .= '</div>';
	$hint = ( 'training' === $group->art || ! empty( $group->auto ) ) ? 'trainer' : 'vorstand';
	return ( function_exists( 'sgnl_team_tiles' ) ? sgnl_team_tiles( $h, $hint ) : $h ) . sgnl_people_css();
}

/** Initialen, wenn kein Foto da ist */
function sgnl_people_initials( $name ) {
	$parts = preg_split( '/\s+/', trim( $name ) );
	$i     = mb_substr( $parts[0] ?? '', 0, 1 ) . ( count( $parts ) > 1 ? mb_substr( end( $parts ), 0, 1 ) : '' );
	return mb_strtoupper( $i );
}

/** Kleine Ergänzung zum Theme: Platzhalter ohne Foto (einmal je Seite) */
function sgnl_people_css() {
	static $done = false;
	if ( $done ) {
		return '';
	}
	$done = true;
	return '<style>.sgnl-person__initialen{display:flex;align-items:center;justify-content:center;width:148px;height:148px;margin:0 auto;border-radius:999px;background:var(--water,#EEF5FA);color:var(--navy,#0B2A5B);font-size:2.4rem;font-weight:700;box-shadow:0 0 0 5px #fff,0 0 0 7px var(--water,#EEF5FA)}.sgnl-person__tel{margin-top:.25rem!important}.sgnl-people__empty{color:#5B6B83}</style>';
}

/* -------------------------------------------------------------------------
 * Verwaltung: Person bearbeiten
 * ---------------------------------------------------------------------- */
add_filter( 'enter_title_here', function ( $t, $post ) {
	return 'sgnl_person' === $post->post_type ? __( 'Vorname Nachname', 'sgnl-core' ) : $t;
}, 10, 2 );

add_action( 'add_meta_boxes_sgnl_person', function () {
	add_meta_box( 'sgnl-person', __( 'Angaben', 'sgnl-core' ), function ( $post ) {
		wp_nonce_field( 'sgnl_person_save', 'sgnl_person_nonce' );
		$v = function ( $k ) use ( $post ) {
			return esc_attr( (string) get_post_meta( $post->ID, '_sgnl_p_' . $k, true ) );
		};
		?>
		<table class="form-table" role="presentation">
			<tr><th><label for="sgnl-p-rolle"><?php esc_html_e( 'Aufgabe', 'sgnl-core' ); ?></label></th>
				<td><input type="text" id="sgnl-p-rolle" name="sgnl_p[rolle]" value="<?php echo $v( 'rolle' ); // phpcs:ignore ?>" class="regular-text" placeholder="<?php esc_attr_e( 'z. B. 1. Vorsitzender, Jugendsprecher', 'sgnl-core' ); ?>">
				<p class="description"><?php esc_html_e( 'Steht unter dem Namen, z. B. beim Vorstand. Ist die Person auch Trainer/in, steht in den Trainer-Übersichten „Trainer/in“ – oder was du unten je Gruppe einträgst.', 'sgnl-core' ); ?></p></td></tr>
			<?php sgnl_person_roles_fields( $post ); ?>
			<tr><th><label for="sgnl-p-email"><?php esc_html_e( 'E-Mail', 'sgnl-core' ); ?></label></th>
				<td><input type="email" id="sgnl-p-email" name="sgnl_p[email]" value="<?php echo $v( 'email' ); // phpcs:ignore ?>" class="regular-text" placeholder="vorname.nachname@sgnl.de">
				<p class="description"><?php esc_html_e( 'Optional – dann gibt es einen Knopf „E-Mail“ auf der Karte.', 'sgnl-core' ); ?></p></td></tr>
			<tr><th><label for="sgnl-p-telefon"><?php esc_html_e( 'Telefon', 'sgnl-core' ); ?></label></th>
				<td><input type="text" id="sgnl-p-telefon" name="sgnl_p[telefon]" value="<?php echo $v( 'telefon' ); // phpcs:ignore ?>" class="regular-text">
				<p class="description"><?php esc_html_e( 'Optional – wird öffentlich angezeigt, wenn eingetragen.', 'sgnl-core' ); ?></p></td></tr>
		</table>
		<p class="description"><?php esc_html_e( 'Gruppen rechts ankreuzen (z. B. 1. Mannschaft, Vorstand). Wer einer Trainingsgruppe angehört, ist automatisch im Trainerteam. Das Foto setzt du rechts unter „Foto“. Der E-Mail-Knopf erscheint nur in Gruppen, bei denen das eingestellt ist (z. B. Vorstand, nicht Trainerteam).', 'sgnl-core' ); ?></p>
		<?php
	}, 'sgnl_person', 'normal', 'high' );
} );

/**
 * Felder „Aufgabe je Gruppe“: Gruppen der Person (und Trainerteam) offen, alle anderen eingeklappt.
 *
 * @param WP_Post $post Person.
 */
function sgnl_person_roles_fields( $post ) {
	$gruppen = sgnl_people_groups();
	if ( ! $gruppen ) {
		return;
	}
	$rollen = get_post_meta( $post->ID, '_sgnl_p_rollen', true );
	$rollen = is_array( $rollen ) ? $rollen : array();
	$eigene = wp_get_object_terms( $post->ID, 'sgnl_gruppe', array( 'fields' => 'ids' ) );
	$eigene = is_wp_error( $eigene ) ? array() : array_map( 'intval', $eigene );
	$trainer = false;
	foreach ( $gruppen as $g ) {
		$trainer = $trainer || ( 'training' === $g->art && in_array( (int) $g->term_id, $eigene, true ) );
	}
	$zeile = function ( $g ) use ( $post, $rollen ) {
		$std = $post->ID ? sgnl_person_role( $post->ID, (object) array( 'term_id' => -1, 'art' => $g->art, 'auto' => $g->auto ) ) : '';
		return '<label class="sgnl-p-rz"><span>' . esc_html( $g->name ) . ( $g->mail ? '' : ' <small title="' . esc_attr__( 'In dieser Gruppe wird keine E-Mail angezeigt', 'sgnl-core' ) . '">· ' . esc_html__( 'ohne E-Mail', 'sgnl-core' ) . '</small>' ) . '</span>'
			. '<input type="text" name="sgnl_p[rollen][' . (int) $g->term_id . ']" value="' . esc_attr( (string) ( $rollen[ $g->term_id ] ?? '' ) ) . '" placeholder="' . esc_attr( '' !== $std ? $std : __( '– keine Aufgabe –', 'sgnl-core' ) ) . '"></label>';
	};
	$offen = '';
	$rest  = '';
	foreach ( $gruppen as $g ) {
		$dabei = in_array( (int) $g->term_id, $eigene, true ) || ( $g->auto && $trainer ) || '' !== (string) ( $rollen[ $g->term_id ] ?? '' );
		$dabei ? $offen .= $zeile( $g ) : $rest .= $zeile( $g );
	}
	echo '<tr><th>' . esc_html__( 'Aufgabe je Gruppe', 'sgnl-core' ) . '</th><td>';
	echo '<p class="description" style="margin-top:0">' . esc_html__( 'Optional, für Doppelfunktionen: z. B. beim Vorstand „Jugendsprecher“, im Trainerteam „Schwimmschule Bambini“. Leer = grau angezeigter Text.', 'sgnl-core' ) . '</p>';
	echo $offen ? '<div class="sgnl-p-rollen">' . $offen . '</div>' : ''; // phpcs:ignore WordPress.Security.EscapeOutput
	if ( $rest ) {
		echo '<details' . ( $offen ? '' : ' open' ) . '><summary>' . esc_html__( 'Weitere Gruppen', 'sgnl-core' ) . '</summary><div class="sgnl-p-rollen">' . $rest . '</div></details>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}
	echo '</td></tr>';
	echo '<style>.sgnl-p-rollen{display:grid;gap:6px;margin:8px 0;max-width:640px}.sgnl-p-rz{display:grid;grid-template-columns:200px 1fr;gap:10px;align-items:center}.sgnl-p-rz small{color:#787c82}.sgnl-p-rz input{width:100%}</style>';
}

add_action( 'save_post_sgnl_person', function ( $post_id ) {
	if ( ! isset( $_POST['sgnl_person_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['sgnl_person_nonce'] ), 'sgnl_person_save' ) || ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}
	$in = wp_unslash( $_POST['sgnl_p'] ?? array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	foreach ( array( 'rolle', 'email', 'telefon' ) as $k ) {
		$v = trim( (string) ( $in[ $k ] ?? '' ) );
		$v = 'email' === $k ? sanitize_email( $v ) : sanitize_text_field( $v );
		'' === $v ? delete_post_meta( $post_id, '_sgnl_p_' . $k ) : update_post_meta( $post_id, '_sgnl_p_' . $k, $v );
	}
	$rollen = array();
	foreach ( (array) ( $in['rollen'] ?? array() ) as $tid => $r ) {
		$r = sanitize_text_field( (string) $r );
		if ( (int) $tid > 0 && '' !== $r ) {
			$rollen[ (int) $tid ] = $r;
		}
	}
	$rollen ? update_post_meta( $post_id, '_sgnl_p_rollen', $rollen ) : delete_post_meta( $post_id, '_sgnl_p_rollen' );
} );

/* Liste: Spalten Foto, Aufgabe, E-Mail; Filter nach Gruppe; Sortierung Reihenfolge/Name */
add_filter( 'manage_sgnl_person_posts_columns', function ( $cols ) {
	$neu = array( 'cb' => $cols['cb'], 'sgnl_foto' => __( 'Foto', 'sgnl-core' ), 'title' => __( 'Name', 'sgnl-core' ), 'sgnl_rolle' => __( 'Aufgabe', 'sgnl-core' ) );
	foreach ( $cols as $k => $v ) {
		if ( 0 === strpos( $k, 'taxonomy-' ) ) {
			$neu[ $k ] = $v;
		}
	}
	$neu['sgnl_email'] = __( 'E-Mail', 'sgnl-core' );
	return $neu;
} );
add_action( 'manage_sgnl_person_posts_custom_column', function ( $col, $id ) {
	if ( 'sgnl_foto' === $col ) {
		echo get_post_thumbnail_id( $id ) ? wp_get_attachment_image( get_post_thumbnail_id( $id ), array( 40, 40 ), false, array( 'style' => 'border-radius:999px;width:40px;height:40px;object-fit:cover' ) ) : '<span style="display:inline-flex;width:40px;height:40px;border-radius:999px;background:#EEF5FA;align-items:center;justify-content:center;font-weight:600;color:#0B2A5B">' . esc_html( sgnl_people_initials( get_the_title( $id ) ) ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput
	} elseif ( 'sgnl_rolle' === $col ) {
		echo esc_html( (string) get_post_meta( $id, '_sgnl_p_rolle', true ) );
		$rollen = get_post_meta( $id, '_sgnl_p_rollen', true );
		if ( is_array( $rollen ) ) {
			foreach ( $rollen as $tid => $r ) {
				$t = get_term( (int) $tid, 'sgnl_gruppe' );
				if ( $t && ! is_wp_error( $t ) ) {
					echo '<br><small style="color:#646970">' . esc_html( $t->name . ': ' . $r ) . '</small>';
				}
			}
		}
	} elseif ( 'sgnl_email' === $col ) {
		echo esc_html( (string) get_post_meta( $id, '_sgnl_p_email', true ) );
	}
}, 10, 2 );
add_action( 'restrict_manage_posts', function ( $type ) {
	if ( 'sgnl_person' !== $type ) {
		return;
	}
	$cur = sanitize_title( wp_unslash( $_GET['sgnl_gruppe'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
	echo '<select name="sgnl_gruppe"><option value="">' . esc_html__( 'Alle Gruppen', 'sgnl-core' ) . '</option>';
	foreach ( sgnl_people_groups() as $g ) {
		echo '<option value="' . esc_attr( $g->slug ) . '"' . selected( $cur, $g->slug, false ) . '>' . esc_html( $g->name ) . '</option>';
	}
	echo '</select>';
} );
add_action( 'pre_get_posts', function ( $q ) {
	if ( is_admin() && $q->is_main_query() && 'sgnl_person' === $q->get( 'post_type' ) && ! $q->get( 'orderby' ) ) {
		$q->set( 'orderby', array( 'menu_order' => 'ASC', 'title' => 'ASC' ) );
	}
} );

/* -------------------------------------------------------------------------
 * Verwaltung: Gruppen (Art, Farbe, Reihenfolge, automatisch alle Trainer)
 * ---------------------------------------------------------------------- */
function sgnl_people_group_fields( $term = null ) {
	$art   = $term ? ( 'training' === get_term_meta( $term->term_id, 'art', true ) ? 'training' : 'team' ) : 'training';
	$farbe = $term ? (string) get_term_meta( $term->term_id, 'farbe', true ) : '';
	$auto  = $term ? '1' === (string) get_term_meta( $term->term_id, 'auto', true ) : false;
	$rf    = $term ? (int) get_term_meta( $term->term_id, 'reihenfolge', true ) : 0;
	$mail  = $term ? sgnl_people_group_mail( $term->term_id ) : false;
	$pal   = function_exists( 'sgnl_training_palette' ) ? sgnl_training_palette() : array( '#1F44B8' );
	if ( '' === $farbe ) {
		$farbe = $pal[ count( sgnl_people_groups( 'training' ) ) % count( $pal ) ];
	}
	wp_nonce_field( 'sgnl_gruppe_save', 'sgnl_gruppe_nonce' );
	$rows = array(
		'art'         => array( __( 'Art', 'sgnl-core' ), '<select name="sgnl_g[art]" id="sgnl-g-art"><option value="training"' . selected( $art, 'training', false ) . '>' . esc_html__( 'Trainingsgruppe (Auswahl bei den Trainingszeiten)', 'sgnl-core' ) . '</option><option value="team"' . selected( $art, 'team', false ) . '>' . esc_html__( 'Team (z. B. Vorstand)', 'sgnl-core' ) . '</option></select>' ),
		'farbe'       => array( __( 'Farbe im Trainingsplan', 'sgnl-core' ), '<input type="color" name="sgnl_g[farbe]" value="' . esc_attr( $farbe ) . '">' ),
		'auto'        => array( __( 'Automatisch', 'sgnl-core' ), '<label><input type="checkbox" name="sgnl_g[auto]" value="1"' . checked( $auto, true, false ) . '> ' . esc_html__( 'Enthält automatisch alle Personen aus Trainingsgruppen (Trainerteam)', 'sgnl-core' ) . '</label>' ),
		'mail'        => array( __( 'E-Mail', 'sgnl-core' ), '<label><input type="checkbox" name="sgnl_g[mail]" value="1"' . checked( $mail, true, false ) . '> ' . esc_html__( 'E-Mail-Knopf auf den Karten zeigen (z. B. Vorstand – nicht bei Trainer-Übersichten)', 'sgnl-core' ) . '</label>' ),
		'reihenfolge' => array( __( 'Reihenfolge', 'sgnl-core' ), '<input type="number" name="sgnl_g[reihenfolge]" value="' . (int) $rf . '" step="1" style="width:6em"> <span class="description">' . esc_html__( 'Kleinere Zahl = weiter vorn (im Trainingsplan und in Auswahllisten).', 'sgnl-core' ) . '</span>' ),
	);
	foreach ( $rows as $k => $r ) {
		if ( $term ) {
			echo '<tr class="form-field sgnl-g-' . esc_attr( $k ) . '"><th scope="row">' . esc_html( $r[0] ) . '</th><td>' . $r[1] . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		} else {
			echo '<div class="form-field sgnl-g-' . esc_attr( $k ) . '"><label>' . esc_html( $r[0] ) . '</label>' . $r[1] . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}
	echo '<style>.term-parent-wrap,.term-description-wrap,.term-slug-wrap{display:none}</style>';
}
add_action( 'sgnl_gruppe_add_form_fields', function () { sgnl_people_group_fields(); } );
add_action( 'sgnl_gruppe_edit_form_fields', function ( $term ) { sgnl_people_group_fields( $term ); } );
$sgnl_people_save_group = function ( $term_id ) {
	if ( ! isset( $_POST['sgnl_gruppe_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['sgnl_gruppe_nonce'] ), 'sgnl_gruppe_save' ) || ! current_user_can( 'edit_pages' ) ) {
		return;
	}
	$in = wp_unslash( $_POST['sgnl_g'] ?? array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	update_term_meta( $term_id, 'art', 'training' === ( $in['art'] ?? '' ) ? 'training' : 'team' );
	$farbe = sanitize_hex_color( (string) ( $in['farbe'] ?? '' ) );
	$farbe ? update_term_meta( $term_id, 'farbe', $farbe ) : delete_term_meta( $term_id, 'farbe' );
	update_term_meta( $term_id, 'auto', ! empty( $in['auto'] ) ? '1' : '0' );
	update_term_meta( $term_id, 'reihenfolge', (int) ( $in['reihenfolge'] ?? 0 ) );
	update_term_meta( $term_id, 'mail', ! empty( $in['mail'] ) ? '1' : '0' );
};
add_action( 'created_sgnl_gruppe', $sgnl_people_save_group );
add_action( 'edited_sgnl_gruppe', $sgnl_people_save_group );

add_filter( 'manage_edit-sgnl_gruppe_columns', function ( $cols ) {
	unset( $cols['description'], $cols['slug'] );
	$cols['posts']    = __( 'Personen', 'sgnl-core' );
	$cols['sgnl_art'] = __( 'Art', 'sgnl-core' );
	return $cols;
} );
add_filter( 'manage_sgnl_gruppe_custom_column', function ( $out, $col, $term_id ) {
	if ( 'sgnl_art' !== $col ) {
		return $out;
	}
	$art = get_term_meta( $term_id, 'art', true );
	$f   = (string) get_term_meta( $term_id, 'farbe', true );
	if ( 'training' === $art ) {
		return '<span style="display:inline-block;width:12px;height:12px;border-radius:3px;vertical-align:middle;margin-right:6px;background:' . esc_attr( $f ? $f : '#1F44B8' ) . '"></span>' . esc_html__( 'Trainingsgruppe', 'sgnl-core' );
	}
	return esc_html__( 'Team', 'sgnl-core' ) . ( sgnl_people_group_mail( $term_id ) ? ' · ' . esc_html__( 'mit E-Mail', 'sgnl-core' ) : '' ) . ( '1' === (string) get_term_meta( $term_id, 'auto', true ) ? ' · ' . esc_html( sprintf( /* translators: %d Anzahl */ __( 'automatisch alle Trainer (%d)', 'sgnl-core' ), count( sgnl_people_in_group( (string) get_term( $term_id, 'sgnl_gruppe' )->slug ) ) ) ) : '' );
}, 10, 3 );

/* Namensänderungen sofort in den Trainingszeiten (gespeicherte Namen) übernehmen */
add_action( 'edited_sgnl_gruppe', function () {
	if ( function_exists( 'sgnl_training_refresh_names' ) ) {
		sgnl_training_refresh_names();
	}
}, 20 );
add_action( 'save_post_sgnl_person', function () {
	if ( function_exists( 'sgnl_training_refresh_names' ) ) {
		sgnl_training_refresh_names();
	}
}, 20 );

/* -------------------------------------------------------------------------
 * Einmalige Übernahme (Trainingszeiten + Team-Karten auf Seiten)
 * ---------------------------------------------------------------------- */

/**
 * Personen und Gruppen aus vorhandenen Daten anlegen. Idempotent – läuft je Version einmal.
 *
 * @param bool $force Auch wenn schon gelaufen (für Tests/erneutes Einlesen).
 * @return array Zähler: gruppen, personen, einheiten, karten
 */
function sgnl_people_migrate( $force = false ) {
	if ( ! $force && (int) get_option( 'sgnl_people_version', 0 ) >= SGNL_PEOPLE_VERSION ) {
		return array();
	}
	$vorher = array( 'personen' => count( sgnl_people_all() ), 'gruppen' => count( sgnl_people_groups() ) );
	$karten = 0;
	$einh   = 0;

	// Sicherung (einmal, nicht überschreiben)
	if ( false === get_option( 'sgnl_people_backup', false ) ) {
		update_option( 'sgnl_people_backup', array( 'time' => time(), 'training' => get_option( SGNL_TRAINING_OPTION, null ) ), false );
	}

	// 1) Trainingszeiten: Gruppen → Trainingsgruppen, Übungsleiter → Personen
	if ( function_exists( 'sgnl_training_get' ) ) {
		$data = sgnl_training_get();
		$i    = 0;
		foreach ( sgnl_training_groups( $data ) as $name => $color ) {
			sgnl_people_ensure_group( $name, 'training', array( 'farbe' => $color, 'reihenfolge' => 10 * ++$i ) );
		}
		foreach ( $data['sessions'] as &$s ) {
			$g = '' !== $s['group'] ? sgnl_people_group_by_name( $s['group'] ) : null;
			if ( $g ) {
				$s['group_id'] = (int) $g->term_id;
			}
			$ids = array();
			foreach ( array_filter( array_map( 'trim', explode( "\n", (string) $s['trainers'] ) ) ) as $n ) {
				$pid = sgnl_people_ensure( $n, array(), $g ? array( (int) $g->term_id ) : array() );
				if ( $pid ) {
					$ids[] = $pid;
				}
			}
			if ( $ids ) {
				$s['trainer_ids'] = array_values( array_unique( $ids ) );
			}
			$einh++;
		}
		unset( $s );
		if ( false !== get_option( SGNL_TRAINING_OPTION, false ) ) {
			sgnl_training_store( $data );
		}
	}

	// 2) Teams: Trainerteam (automatisch alle Trainer) und Vorstand
	sgnl_people_ensure_group( 'Trainerteam', 'team', array( 'auto' => '1', 'reihenfolge' => 900 ) );
	sgnl_people_ensure_group( 'Vorstand', 'team', array( 'reihenfolge' => 910 ) );

	// 3) Team-Karten auf veröffentlichten Seiten (Seiten bleiben unverändert)
	$teams_parent = function_exists( 'sgnl_teams_page' ) ? sgnl_teams_page() : null;
	$pages        = get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => -1, 's' => 'sgnl-team' ) );
	foreach ( $pages as $page ) {
		$cards = sgnl_people_cards_from_content( $page->post_content );
		if ( ! $cards ) {
			continue;
		}
		$ist_mannschaft = $teams_parent && (int) $page->post_parent === (int) $teams_parent->ID;
		$titel          = html_entity_decode( get_the_title( $page ), ENT_QUOTES, 'UTF-8' );
		$aehnlich       = $ist_mannschaft ? sgnl_people_group_similar( $titel ) : null; // „Bambinis“ ↔ „Bambini“
		$gid            = $aehnlich ? (int) $aehnlich->term_id : sgnl_people_ensure_group( $titel, $ist_mannschaft ? 'training' : 'team', array( 'reihenfolge' => $ist_mannschaft ? 500 : 950 ) );
		foreach ( $cards as $c ) {
			if ( sgnl_people_ensure( $c['name'], $c, $gid ? array( $gid ) : array() ) ) {
				$karten++;
			}
		}
	}

	update_option( 'sgnl_people_version', SGNL_PEOPLE_VERSION );
	return array(
		'gruppen'   => count( sgnl_people_groups() ) - $vorher['gruppen'],
		'personen'  => count( sgnl_people_all() ) - $vorher['personen'],
		'einheiten' => $einh,
		'karten'    => $karten,
	);
}

/**
 * Team-Karten (Gruppe .sgnl-team → je Karte: Bild, Überschrift, Absatz, Mail-Knopf) aus Seiteninhalt lesen.
 *
 * @param string $content Inhalt.
 * @return array[] name, rolle, email, foto
 */
function sgnl_people_cards_from_content( $content ) {
	$out  = array();
	$walk = function ( array $blocks ) use ( &$walk, &$out ) {
		foreach ( $blocks as $b ) {
			$class = (string) ( $b['attrs']['className'] ?? '' );
			if ( 'core/group' === $b['blockName'] && preg_match( '/(^|\s)sgnl-team(\s|$)/', $class ) ) {
				foreach ( $b['innerBlocks'] as $card ) {
					$c = array( 'name' => '', 'rolle' => '', 'email' => '', 'foto' => 0 );
					$scan = function ( array $bl ) use ( &$scan, &$c ) {
						foreach ( $bl as $x ) {
							$html = (string) $x['innerHTML'];
							if ( 'core/heading' === $x['blockName'] && '' === $c['name'] ) {
								$c['name'] = trim( wp_strip_all_tags( $html ) );
							} elseif ( 'core/paragraph' === $x['blockName'] && '' === $c['rolle'] ) {
								$c['rolle'] = trim( wp_strip_all_tags( $html ) );
							} elseif ( 'core/image' === $x['blockName'] && ! $c['foto'] ) {
								$c['foto'] = (int) ( $x['attrs']['id'] ?? 0 );
								if ( ! $c['foto'] && preg_match( '/wp-image-(\d+)/', $html, $m ) ) {
									$c['foto'] = (int) $m[1];
								}
							}
							if ( '' === $c['email'] && preg_match( '/href="mailto:([^"?]+)/i', $html, $m ) ) {
								$c['email'] = rawurldecode( $m[1] );
							}
							if ( ! empty( $x['innerBlocks'] ) ) {
								$scan( $x['innerBlocks'] );
							}
						}
					};
					$scan( array( $card ) );
					$c['name'] = html_entity_decode( $c['name'], ENT_QUOTES, 'UTF-8' );
					if ( '' !== $c['name'] && 'Vorname Nachname' !== $c['name'] ) {
						if ( 'Aufgabe im Verein' === $c['rolle'] ) {
							$c['rolle'] = '';
						}
						if ( 'info@sgnl.de' === strtolower( $c['email'] ) ) {
							$c['email'] = ''; // Platzhalter aus der Vorlage
						}
						$out[] = $c;
					}
				}
			} elseif ( ! empty( $b['innerBlocks'] ) ) {
				$walk( $b['innerBlocks'] );
			}
		}
	};
	$walk( parse_blocks( (string) $content ) );
	return $out;
}

add_action( 'admin_init', function () {
	if ( ! current_user_can( 'edit_pages' ) || (int) get_option( 'sgnl_people_version', 0 ) >= SGNL_PEOPLE_VERSION ) {
		return;
	}
	$r = sgnl_people_migrate();
	if ( $r ) {
		set_transient( 'sgnl_people_notice', $r, DAY_IN_SECONDS );
	}
} );

add_action( 'admin_notices', function () {
	$r = get_transient( 'sgnl_people_notice' );
	if ( ! is_array( $r ) || ! current_user_can( 'edit_pages' ) ) {
		return;
	}
	delete_transient( 'sgnl_people_notice' );
	printf(
		'<div class="notice notice-success is-dismissible"><p><strong>%s</strong> %s <a href="%s">%s</a> · <a href="%s">%s</a></p></div>',
		esc_html__( 'Neu: Personen und Gruppen.', 'sgnl-core' ),
		esc_html( sprintf( __( 'Aus den Trainingszeiten und den Team-Karten auf deinen Seiten wurden %1$d Personen und %2$d Gruppen übernommen. Die Seiten selbst sind unverändert.', 'sgnl-core' ), (int) $r['personen'], (int) $r['gruppen'] ) ),
		esc_url( admin_url( 'edit.php?post_type=sgnl_person' ) ),
		esc_html__( 'Personen ansehen', 'sgnl-core' ),
		esc_url( admin_url( 'edit-tags.php?taxonomy=sgnl_gruppe&post_type=sgnl_person' ) ),
		esc_html__( 'Gruppen einstellen', 'sgnl-core' )
	);
} );
