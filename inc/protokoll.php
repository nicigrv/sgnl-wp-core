<?php
/**
 * Protokoll (ersetzt Simple History).
 *
 * Schreibt mit, wer wann was auf der Website geändert hat: Anmeldungen, Inhalte, Medien, Benutzer,
 * Plugins/Themes/WordPress-Updates, wichtige Einstellungen und Menüs. Ansicht unter Dashboard → Protokoll
 * (nur Administratoren) und als Dashboard-Widget. IP-Adressen werden gekürzt gespeichert, alte Einträge
 * nach einstellbarer Zeit gelöscht. Vorhandene Einträge aus Simple History werden übernommen.
 *
 * @package sgnl-core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SGNL_LOG_DB_VERSION', 1 );

/** Tabellenname. */
function sgnl_log_table() {
	global $wpdb;
	return $wpdb->prefix . 'sgnl_log';
}

/** Tabelle anlegen bzw. aktualisieren. */
function sgnl_log_install() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$t       = sgnl_log_table();
	$charset = $wpdb->get_charset_collate();
	dbDelta( "CREATE TABLE {$t} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  updated datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  user_name varchar(100) NOT NULL DEFAULT '',
  initiator varchar(16) NOT NULL DEFAULT '',
  ip varchar(45) NOT NULL DEFAULT '',
  area varchar(20) NOT NULL DEFAULT '',
  action varchar(60) NOT NULL DEFAULT '',
  level varchar(12) NOT NULL DEFAULT 'info',
  object_type varchar(40) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  message text NOT NULL,
  context longtext NULL,
  count int(10) unsigned NOT NULL DEFAULT 1,
  source varchar(20) NOT NULL DEFAULT '',
  source_id bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY created (created),
  KEY updated (updated),
  KEY area (area),
  KEY user_id (user_id),
  KEY source (source,source_id)
) {$charset};" );
	update_option( 'sgnl_log_db', SGNL_LOG_DB_VERSION );
	if ( ! get_option( 'sgnl_log_started' ) ) {
		// Ab hier schreibt das eigene Protokoll mit – ältere Einträge kommen aus Simple History
		update_option( 'sgnl_log_started', current_time( 'mysql', true ), false );
	}
}

add_action( 'plugins_loaded', function () {
	if ( (int) get_option( 'sgnl_log_db' ) < SGNL_LOG_DB_VERSION ) {
		sgnl_log_install();
	}
}, 5 );

/* =========================================================================
 * Schreiben
 * ====================================================================== */

/** Bereiche (Schlüssel → Bezeichnung). */
function sgnl_log_areas() {
	return array(
		'anmeldung'     => __( 'Anmeldung', 'sgnl-core' ),
		'inhalt'        => __( 'Inhalte', 'sgnl-core' ),
		'medien'        => __( 'Medien', 'sgnl-core' ),
		'benutzer'      => __( 'Benutzer', 'sgnl-core' ),
		'plugins'       => __( 'Plugins & Themes', 'sgnl-core' ),
		'system'        => __( 'WordPress', 'sgnl-core' ),
		'einstellungen' => __( 'Einstellungen', 'sgnl-core' ),
		'menues'        => __( 'Menüs', 'sgnl-core' ),
		'sonstiges'     => __( 'Sonstiges', 'sgnl-core' ),
	);
}

/**
 * IP-Adresse kürzen (IPv4: letzter Block 0, IPv6: nur die ersten 4 Blöcke).
 *
 * @param string $ip IP.
 * @return string
 */
function sgnl_log_anonymize_ip( $ip ) {
	$ip = trim( (string) $ip );
	if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
		return preg_replace( '/\.\d+$/', '.0', $ip );
	}
	if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
		$full = inet_ntop( inet_pton( $ip ) );
		$p    = explode( ':', $full );
		return implode( ':', array_slice( $p, 0, 4 ) ) . '::';
	}
	return '';
}

/**
 * Eintrag schreiben.
 *
 * @param string $area    Bereich (siehe sgnl_log_areas()).
 * @param string $action  Kurzer Schlüssel, z. B. „post_updated“.
 * @param string $message Meldung (fertiger Text).
 * @param array  $args    object_type, object_id, level, context (Array), user_id, merge (Sekunden: gleiche
 *                        Meldung desselben Benutzers innerhalb dieser Zeit wird nur hochgezählt).
 * @return int ID des Eintrags (0 = nicht geschrieben).
 */
function sgnl_log( $area, $action, $message, array $args = array() ) {
	global $wpdb;
	if ( ! apply_filters( 'sgnl_log_enabled', true, $area, $action ) || (int) get_option( 'sgnl_log_db' ) < 1 ) {
		return 0;
	}
	$args    = wp_parse_args( $args, array(
		'object_type' => '',
		'object_id'   => 0,
		'level'       => 'info',
		'context'     => array(),
		'user_id'     => null,
		'merge'       => 0,
	) );
	$user_id = null === $args['user_id'] ? get_current_user_id() : (int) $args['user_id'];
	$user    = $user_id ? get_userdata( $user_id ) : null;
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		$initiator = 'wp_cli';
	} elseif ( $user ) {
		$initiator = 'wp_user';
	} elseif ( wp_doing_cron() ) {
		$initiator = 'wp';
	} else {
		$initiator = 'web_user';
	}
	$ip  = ( 'wp_cli' === $initiator || 'wp' === $initiator ) ? '' : sgnl_log_anonymize_ip( isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '' );
	$now = current_time( 'mysql', true );
	$t   = sgnl_log_table();

	if ( $args['merge'] > 0 ) {
		$since = gmdate( 'Y-m-d H:i:s', time() - (int) $args['merge'] );
		$id    = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$t} WHERE updated >= %s AND user_id = %d AND area = %s AND action = %s AND object_type = %s AND object_id = %d AND message = %s AND source = '' ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL
			$since, $user_id, $area, $action, (string) $args['object_type'], (int) $args['object_id'], $message
		) );
		if ( $id ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET count = count + 1, updated = %s WHERE id = %d", $now, $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			return $id;
		}
	}
	$wpdb->insert( $t, array(
		'created'     => $now,
		'updated'     => $now,
		'user_id'     => $user ? $user_id : 0,
		'user_name'   => $user ? $user->display_name . ( $user->display_name !== $user->user_login ? ' (' . $user->user_login . ')' : '' ) : '',
		'initiator'   => $initiator,
		'ip'          => $ip,
		'area'        => $area,
		'action'      => substr( $action, 0, 60 ),
		'level'       => $args['level'],
		'object_type' => substr( (string) $args['object_type'], 0, 40 ),
		'object_id'   => (int) $args['object_id'],
		'message'     => wp_strip_all_tags( $message ),
		'context'     => $args['context'] ? wp_json_encode( $args['context'] ) : null,
		'count'       => 1,
	) );
	return (int) $wpdb->insert_id;
}

/**
 * Text kürzen (für Werte in Meldungen).
 *
 * @param mixed $v   Wert.
 * @param int   $len Länge.
 * @return string
 */
function sgnl_log_short( $v, $len = 80 ) {
	if ( is_bool( $v ) ) {
		$v = $v ? __( 'an', 'sgnl-core' ) : __( 'aus', 'sgnl-core' );
	} elseif ( is_array( $v ) || is_object( $v ) ) {
		$v = wp_json_encode( $v );
	}
	$v = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $v ) ) );
	if ( function_exists( 'mb_strlen' ) && mb_strlen( $v ) > $len ) {
		return mb_substr( $v, 0, $len - 1 ) . '…';
	}
	return strlen( $v ) > $len ? substr( $v, 0, $len - 1 ) . '…' : $v;
}

/* =========================================================================
 * Was mitgeschrieben wird
 * ====================================================================== */

/** Inhaltstypen, die nicht protokolliert werden. */
function sgnl_log_skip_post_type( $type ) {
	$skip = array( 'revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache', 'user_request', 'attachment', 'sgnl_kontakt', 'wp_navigation' );
	return in_array( $type, (array) apply_filters( 'sgnl_log_skip_post_types', $skip ), true );
}

/**
 * „Seite „Titel““ o. ä.
 *
 * @param WP_Post $post Beitrag.
 * @return string
 */
function sgnl_log_post_label( $post ) {
	$obj   = get_post_type_object( $post->post_type );
	$type  = $obj ? $obj->labels->singular_name : $post->post_type;
	$title = '' !== trim( $post->post_title ) ? sgnl_log_short( $post->post_title ) : __( '(ohne Titel)', 'sgnl-core' );
	/* translators: 1: Typ, 2: Titel */
	return sprintf( __( '%1$s „%2$s“', 'sgnl-core' ), $type, $title );
}

// Anmeldung
add_action( 'wp_login', function ( $login, $user ) {
	/* translators: %s: Name */
	sgnl_log( 'anmeldung', 'user_logged_in', sprintf( __( '%s hat sich angemeldet', 'sgnl-core' ), $user->display_name ), array( 'user_id' => $user->ID, 'object_type' => 'user', 'object_id' => $user->ID ) );
}, 10, 2 );

add_action( 'wp_login_failed', function ( $username ) {
	$username = sgnl_log_short( $username, 60 );
	$user     = get_user_by( 'login', $username );
	if ( ! $user && is_email( $username ) ) {
		$user = get_user_by( 'email', $username );
	}
	if ( $user ) {
		/* translators: %s: Benutzername */
		$msg = sprintf( __( 'Anmeldung als „%s“ fehlgeschlagen (falsches Passwort)', 'sgnl-core' ), $user->user_login );
	} else {
		/* translators: %s: eingegebener Benutzername */
		$msg = sprintf( __( 'Anmeldung mit unbekanntem Benutzernamen „%s“ fehlgeschlagen', 'sgnl-core' ), $username );
	}
	sgnl_log( 'anmeldung', $user ? 'user_login_failed' : 'user_unknown_login_failed', $msg, array( 'level' => 'warning', 'user_id' => 0, 'object_type' => 'user', 'object_id' => $user ? $user->ID : 0, 'merge' => HOUR_IN_SECONDS ) );
} );

add_action( 'wp_logout', function ( $user_id = 0 ) {
	$user = get_userdata( $user_id ? $user_id : get_current_user_id() );
	if ( $user ) {
		/* translators: %s: Name */
		sgnl_log( 'anmeldung', 'user_logged_out', sprintf( __( '%s hat sich abgemeldet', 'sgnl-core' ), $user->display_name ), array( 'user_id' => $user->ID, 'object_type' => 'user', 'object_id' => $user->ID ) );
	}
} );

add_action( 'retrieve_password', function ( $login ) {
	/* translators: %s: Benutzername */
	sgnl_log( 'anmeldung', 'user_requested_password_reset_link', sprintf( __( 'Link zum Zurücksetzen des Passworts für „%s“ angefordert', 'sgnl-core' ), sgnl_log_short( $login, 60 ) ), array( 'user_id' => 0 ) );
} );

add_action( 'after_password_reset', function ( $user ) {
	/* translators: %s: Benutzername */
	sgnl_log( 'anmeldung', 'user_password_reseted', sprintf( __( 'Passwort von „%s“ zurückgesetzt', 'sgnl-core' ), $user->user_login ), array( 'user_id' => $user->ID, 'object_type' => 'user', 'object_id' => $user->ID ) );
} );

// Inhalte
add_action( 'transition_post_status', function ( $new, $old, $post ) {
	if ( sgnl_log_skip_post_type( $post->post_type ) || 'auto-draft' === $new || 'inherit' === $new || wp_is_post_revision( $post ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
		return;
	}
	$label = sgnl_log_post_label( $post );
	$args  = array( 'object_type' => 'post', 'object_id' => $post->ID, 'context' => array( 'post_type' => $post->post_type, 'status' => $new, 'old_status' => $old ) );
	if ( in_array( $old, array( 'new', 'auto-draft' ), true ) ) {
		if ( in_array( $post->post_type, array( 'wp_global_styles', 'wp_template', 'wp_template_part' ), true ) ) {
			return; // legt WordPress beim ersten Öffnen des Editors selbst an
		}
		$action = 'publish' === $new ? 'post_published' : 'post_created';
		/* translators: %s: „Seite „Titel““ */
		$msg = 'publish' === $new ? sprintf( __( '%s erstellt und veröffentlicht', 'sgnl-core' ), $label ) : sprintf( __( '%s erstellt', 'sgnl-core' ), $label );
	} elseif ( 'trash' === $new && 'trash' !== $old ) {
		$action = 'post_trashed';
		/* translators: %s: „Seite „Titel““ */
		$msg = sprintf( __( '%s in den Papierkorb gelegt', 'sgnl-core' ), $label );
	} elseif ( 'trash' === $old && 'trash' !== $new ) {
		$action = 'post_restored';
		/* translators: %s: „Seite „Titel““ */
		$msg = sprintf( __( '%s aus dem Papierkorb geholt', 'sgnl-core' ), $label );
	} elseif ( 'publish' === $new && 'publish' !== $old ) {
		$action = 'post_published';
		/* translators: %s: „Seite „Titel““ */
		$msg = 'future' === $old ? sprintf( __( '%s planmäßig veröffentlicht', 'sgnl-core' ), $label ) : sprintf( __( '%s veröffentlicht', 'sgnl-core' ), $label );
	} elseif ( $new !== $old ) {
		$action   = 'post_status';
		$statuses = get_post_statuses();
		$st       = isset( $statuses[ $new ] ) ? $statuses[ $new ] : ( 'future' === $new ? __( 'Geplant', 'sgnl-core' ) : $new );
		/* translators: 1: „Seite „Titel““, 2: Status */
		$msg = sprintf( __( '%1$s auf „%2$s“ gesetzt', 'sgnl-core' ), $label, $st );
	} else {
		$action        = 'post_updated';
		$args['merge'] = 10 * MINUTE_IN_SECONDS;
		/* translators: %s: „Seite „Titel““ */
		$msg = sprintf( __( '%s bearbeitet', 'sgnl-core' ), $label );
	}
	sgnl_log( 'inhalt', $action, $msg, $args );
}, 10, 3 );

add_action( 'before_delete_post', function ( $post_id ) {
	$post = get_post( $post_id );
	if ( ! $post || sgnl_log_skip_post_type( $post->post_type ) || 'auto-draft' === $post->post_status ) {
		return;
	}
	/* translators: %s: „Seite „Titel““ */
	sgnl_log( 'inhalt', 'post_deleted', sprintf( __( '%s endgültig gelöscht', 'sgnl-core' ), sgnl_log_post_label( $post ) ), array( 'object_type' => 'post', 'object_id' => $post->ID, 'context' => array( 'post_type' => $post->post_type ) ) );
} );

// Medien
add_action( 'add_attachment', function ( $id ) {
	$p = get_post( $id );
	/* translators: %s: Dateiname */
	sgnl_log( 'medien', 'attachment_created', sprintf( __( 'Datei „%s“ hochgeladen', 'sgnl-core' ), sgnl_log_short( $p ? ( $p->post_title ? $p->post_title : basename( (string) get_attached_file( $id ) ) ) : $id ) ), array( 'object_type' => 'attachment', 'object_id' => $id ) );
}, 20 );

add_action( 'attachment_updated', function ( $id, $after ) {
	/* translators: %s: Dateiname */
	sgnl_log( 'medien', 'attachment_updated', sprintf( __( 'Datei „%s“ bearbeitet', 'sgnl-core' ), sgnl_log_short( $after->post_title ) ), array( 'object_type' => 'attachment', 'object_id' => $id, 'merge' => 10 * MINUTE_IN_SECONDS ) );
}, 10, 2 );

add_action( 'delete_attachment', function ( $id ) {
	$p = get_post( $id );
	/* translators: %s: Dateiname */
	sgnl_log( 'medien', 'attachment_deleted', sprintf( __( 'Datei „%s“ gelöscht', 'sgnl-core' ), sgnl_log_short( $p ? $p->post_title : $id ) ), array( 'object_type' => 'attachment', 'object_id' => $id ) );
} );

// Benutzer
add_action( 'user_register', function ( $id ) {
	$u = get_userdata( $id );
	if ( $u ) {
		/* translators: 1: Benutzername, 2: Rolle */
		sgnl_log( 'benutzer', 'user_created', sprintf( __( 'Benutzer „%1$s“ angelegt (%2$s)', 'sgnl-core' ), $u->user_login, implode( ', ', array_map( 'sgnl_log_role_name', (array) $u->roles ) ) ), array( 'object_type' => 'user', 'object_id' => $id ) );
	}
}, 20 );

/**
 * Rollenname auf Deutsch.
 *
 * @param string $role Rolle.
 * @return string
 */
function sgnl_log_role_name( $role ) {
	$roles = wp_roles()->get_names();
	return isset( $roles[ $role ] ) ? translate_user_role( $roles[ $role ] ) : (string) $role;
}

add_action( 'profile_update', function ( $id ) {
	// Nur echte Bearbeitungen (nicht z. B. Anmelde-Plugins, die bei jeder Anmeldung Daten abgleichen)
	if ( ! is_admin() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return;
	}
	if ( doing_action( 'wp_login' ) || ! get_current_user_id() ) {
		return;
	}
	$u = get_userdata( $id );
	if ( $u ) {
		$msg = (int) $id === get_current_user_id()
			? __( 'Eigenes Profil bearbeitet', 'sgnl-core' )
			/* translators: %s: Benutzername */
			: sprintf( __( 'Profil von „%s“ bearbeitet', 'sgnl-core' ), $u->user_login );
		sgnl_log( 'benutzer', 'user_updated_profile', $msg, array( 'object_type' => 'user', 'object_id' => $id, 'merge' => 10 * MINUTE_IN_SECONDS ) );
	}
} );

add_action( 'set_user_role', function ( $id, $role, $old_roles ) {
	if ( empty( $old_roles ) ) {
		return; // neuer Benutzer – steht schon bei „angelegt“
	}
	$u = get_userdata( $id );
	/* translators: 1: Benutzername, 2: alte Rolle, 3: neue Rolle */
	sgnl_log( 'benutzer', 'user_role_changed', sprintf( __( 'Rolle von „%1$s“ geändert: %2$s → %3$s', 'sgnl-core' ), $u ? $u->user_login : $id, implode( ', ', array_map( 'sgnl_log_role_name', (array) $old_roles ) ), sgnl_log_role_name( $role ) ), array( 'object_type' => 'user', 'object_id' => $id ) );
}, 10, 3 );

add_action( 'delete_user', function ( $id ) {
	$u = get_userdata( $id );
	/* translators: %s: Benutzername */
	sgnl_log( 'benutzer', 'user_deleted', sprintf( __( 'Benutzer „%s“ gelöscht', 'sgnl-core' ), $u ? $u->user_login : $id ), array( 'object_type' => 'user', 'object_id' => $id, 'level' => 'notice' ) );
} );

// Plugins, Themes, WordPress
/**
 * Name eines Plugins.
 *
 * @param string $file Plugin-Datei.
 * @return string
 */
function sgnl_log_plugin_name( $file ) {
	if ( ! function_exists( 'get_plugin_data' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	$path = WP_PLUGIN_DIR . '/' . $file;
	if ( file_exists( $path ) ) {
		$d = get_plugin_data( $path, false, false );
		if ( ! empty( $d['Name'] ) ) {
			return $d['Name'];
		}
	}
	return dirname( (string) $file ) !== '.' ? dirname( (string) $file ) : (string) $file;
}

add_action( 'activated_plugin', function ( $file ) {
	/* translators: %s: Plugin */
	sgnl_log( 'plugins', 'plugin_activated', sprintf( __( 'Plugin „%s“ aktiviert', 'sgnl-core' ), sgnl_log_plugin_name( $file ) ), array( 'object_type' => 'plugin', 'context' => array( 'plugin' => $file ) ) );
} );

add_action( 'deactivated_plugin', function ( $file ) {
	/* translators: %s: Plugin */
	sgnl_log( 'plugins', 'plugin_deactivated', sprintf( __( 'Plugin „%s“ deaktiviert', 'sgnl-core' ), sgnl_log_plugin_name( $file ) ), array( 'object_type' => 'plugin', 'context' => array( 'plugin' => $file ) ) );
} );

add_action( 'delete_plugin', function ( $file ) {
	$GLOBALS['sgnl_log_deleting_plugin'][ $file ] = sgnl_log_plugin_name( $file );
} );
add_action( 'deleted_plugin', function ( $file, $deleted ) {
	if ( $deleted ) {
		$name = isset( $GLOBALS['sgnl_log_deleting_plugin'][ $file ] ) ? $GLOBALS['sgnl_log_deleting_plugin'][ $file ] : $file;
		/* translators: %s: Plugin */
		sgnl_log( 'plugins', 'plugin_deleted', sprintf( __( 'Plugin „%s“ gelöscht', 'sgnl-core' ), $name ), array( 'object_type' => 'plugin', 'level' => 'notice', 'context' => array( 'plugin' => $file ) ) );
	}
}, 10, 2 );

add_action( 'upgrader_process_complete', function ( $upgrader, $extra ) {
	$type   = isset( $extra['type'] ) ? $extra['type'] : '';
	$action = isset( $extra['action'] ) ? $extra['action'] : '';
	if ( 'plugin' === $type ) {
		$files = isset( $extra['plugins'] ) ? (array) $extra['plugins'] : ( isset( $extra['plugin'] ) ? array( $extra['plugin'] ) : array() );
		if ( 'install' === $action && ! $files && is_object( $upgrader ) && method_exists( $upgrader, 'plugin_info' ) ) {
			$files = array_filter( array( $upgrader->plugin_info() ) );
		}
		foreach ( $files as $file ) {
			$ver = '';
			if ( file_exists( WP_PLUGIN_DIR . '/' . $file ) ) {
				if ( ! function_exists( 'get_plugin_data' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				$d   = get_plugin_data( WP_PLUGIN_DIR . '/' . $file, false, false );
				$ver = isset( $d['Version'] ) ? $d['Version'] : '';
			}
			$name = sgnl_log_plugin_name( $file );
			if ( 'install' === $action ) {
				/* translators: 1: Plugin, 2: Version */
				$msg = sprintf( __( 'Plugin „%1$s“ %2$s installiert', 'sgnl-core' ), $name, $ver );
			} else {
				/* translators: 1: Plugin, 2: Version */
				$msg = sprintf( __( 'Plugin „%1$s“ auf Version %2$s aktualisiert', 'sgnl-core' ), $name, $ver );
			}
			sgnl_log( 'plugins', 'install' === $action ? 'plugin_installed' : 'plugin_updated', trim( preg_replace( '/\s+/', ' ', $msg ) ), array( 'object_type' => 'plugin', 'context' => array( 'plugin' => $file, 'version' => $ver ) ) );
		}
	} elseif ( 'theme' === $type ) {
		$themes = isset( $extra['themes'] ) ? (array) $extra['themes'] : ( isset( $extra['theme'] ) ? array( $extra['theme'] ) : array() );
		foreach ( $themes as $slug ) {
			$th = wp_get_theme( $slug );
			/* translators: 1: Theme, 2: Version */
			$msg = 'install' === $action ? sprintf( __( 'Theme „%1$s“ %2$s installiert', 'sgnl-core' ), $th->get( 'Name' ), $th->get( 'Version' ) ) : sprintf( __( 'Theme „%1$s“ auf Version %2$s aktualisiert', 'sgnl-core' ), $th->get( 'Name' ), $th->get( 'Version' ) );
			sgnl_log( 'plugins', 'install' === $action ? 'theme_installed' : 'theme_updated', $msg, array( 'object_type' => 'theme', 'context' => array( 'theme' => $slug ) ) );
		}
	}
}, 10, 2 );

add_action( 'switch_theme', function ( $name, $new, $old ) {
	/* translators: 1: altes Theme, 2: neues Theme */
	sgnl_log( 'plugins', 'theme_switched', sprintf( __( 'Theme gewechselt: „%1$s“ → „%2$s“', 'sgnl-core' ), $old ? $old->get( 'Name' ) : '?', $name ), array( 'object_type' => 'theme', 'level' => 'notice' ) );
}, 10, 3 );

add_action( '_core_updated_successfully', function ( $version ) {
	/* translators: %s: Version */
	sgnl_log( 'system', 'core_updated', sprintf( __( 'WordPress auf Version %s aktualisiert', 'sgnl-core' ), $version ), array( 'level' => 'notice' ) );
} );

// Einstellungen (nur die wichtigen Grundeinstellungen, nur bei Änderungen im Dashboard)
/** Protokollierte Einstellungen (Option → Bezeichnung). */
function sgnl_log_watched_options() {
	return apply_filters( 'sgnl_log_watched_options', array(
		'blogname'             => __( 'Titel der Website', 'sgnl-core' ),
		'blogdescription'      => __( 'Untertitel', 'sgnl-core' ),
		'siteurl'              => __( 'WordPress-Adresse', 'sgnl-core' ),
		'home'                 => __( 'Website-Adresse', 'sgnl-core' ),
		'admin_email'          => __( 'E-Mail-Adresse der Verwaltung', 'sgnl-core' ),
		'new_admin_email'      => __( 'Neue E-Mail-Adresse der Verwaltung', 'sgnl-core' ),
		'users_can_register'   => __( 'Jeder kann sich registrieren', 'sgnl-core' ),
		'default_role'         => __( 'Standardrolle neuer Benutzer', 'sgnl-core' ),
		'WPLANG'               => __( 'Sprache', 'sgnl-core' ),
		'timezone_string'      => __( 'Zeitzone', 'sgnl-core' ),
		'date_format'          => __( 'Datumsformat', 'sgnl-core' ),
		'time_format'          => __( 'Zeitformat', 'sgnl-core' ),
		'start_of_week'        => __( 'Woche beginnt am', 'sgnl-core' ),
		'show_on_front'        => __( 'Startseite zeigt', 'sgnl-core' ),
		'page_on_front'        => __( 'Startseite', 'sgnl-core' ),
		'page_for_posts'       => __( 'Beitragsseite', 'sgnl-core' ),
		'posts_per_page'       => __( 'Beiträge pro Seite', 'sgnl-core' ),
		'blog_public'          => __( 'Sichtbarkeit für Suchmaschinen', 'sgnl-core' ),
		'permalink_structure'  => __( 'Permalinks', 'sgnl-core' ),
		'default_comment_status' => __( 'Kommentare erlauben', 'sgnl-core' ),
		'wp_page_for_privacy_policy' => __( 'Datenschutzseite', 'sgnl-core' ),
		'site_icon'            => __( 'Website-Icon', 'sgnl-core' ),
	) );
}

add_action( 'updated_option', function ( $option, $old, $new ) {
	$watched = sgnl_log_watched_options();
	if ( ! isset( $watched[ $option ] ) || ! is_admin() || ! get_current_user_id() || $old === $new ) {
		return;
	}
	if ( in_array( $option, array( 'page_on_front', 'page_for_posts', 'wp_page_for_privacy_policy' ), true ) ) {
		$old = $old ? get_the_title( (int) $old ) : '–';
		$new = $new ? get_the_title( (int) $new ) : '–';
	}
	/* translators: 1: Einstellung, 2: alt, 3: neu */
	sgnl_log( 'einstellungen', 'option_updated', sprintf( __( 'Einstellung „%1$s“ geändert: „%2$s“ → „%3$s“', 'sgnl-core' ), $watched[ $option ], sgnl_log_short( $old, 60 ), sgnl_log_short( $new, 60 ) ), array( 'object_type' => 'option', 'context' => array( 'option' => $option ) ) );
}, 10, 3 );

// Menüs
add_action( 'wp_create_nav_menu', function ( $id, $data = array() ) {
	$name = isset( $data['menu-name'] ) ? $data['menu-name'] : $id;
	/* translators: %s: Menü */
	sgnl_log( 'menues', 'created_menu', sprintf( __( 'Menü „%s“ angelegt', 'sgnl-core' ), sgnl_log_short( $name ) ), array( 'object_type' => 'menu', 'object_id' => $id ) );
}, 10, 2 );

add_action( 'wp_update_nav_menu', function ( $id, $data = array() ) {
	if ( doing_action( 'wp_create_nav_menu' ) || ! get_current_user_id() ) {
		return;
	}
	$m = wp_get_nav_menu_object( $id );
	/* translators: %s: Menü */
	sgnl_log( 'menues', 'edited_menu', sprintf( __( 'Menü „%s“ bearbeitet', 'sgnl-core' ), sgnl_log_short( $m ? $m->name : $id ) ), array( 'object_type' => 'menu', 'object_id' => $id, 'merge' => 10 * MINUTE_IN_SECONDS ) );
}, 10, 2 );

add_action( 'delete_term', function ( $term_id, $tt_id, $taxonomy, $deleted ) {
	if ( 'nav_menu' === $taxonomy ) {
		/* translators: %s: Menü */
		sgnl_log( 'menues', 'deleted_menu', sprintf( __( 'Menü „%s“ gelöscht', 'sgnl-core' ), sgnl_log_short( is_object( $deleted ) ? $deleted->name : $term_id ) ), array( 'object_type' => 'menu', 'object_id' => $term_id ) );
	}
}, 10, 4 );

/* =========================================================================
 * Aufbewahrung
 * ====================================================================== */

/** Wie viele Tage Einträge behalten werden. */
function sgnl_log_days() {
	$d = (int) get_option( 'sgnl_log_days', 60 );
	return in_array( $d, array( 30, 60, 90, 180, 365 ), true ) ? $d : 60;
}

/**
 * Alte Einträge löschen.
 *
 * @param int|null $now Zeitpunkt (Tests).
 * @return int Gelöschte Einträge.
 */
function sgnl_log_purge( $now = null ) {
	global $wpdb;
	$now = null === $now ? time() : (int) $now;
	$t   = sgnl_log_table();
	return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE updated < %s", gmdate( 'Y-m-d H:i:s', $now - sgnl_log_days() * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
}
add_action( 'sgnl_log_purge', 'sgnl_log_purge' );
add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'sgnl_log_purge' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'sgnl_log_purge' );
	}
} );

/* =========================================================================
 * Lesen
 * ====================================================================== */

/**
 * Einträge abfragen.
 *
 * @param array $f area, user (ID oder 'system'/'besucher'), s (Suche), days, per_page, page.
 * @return array{rows:array, total:int}
 */
function sgnl_log_query( array $f = array() ) {
	global $wpdb;
	$f     = wp_parse_args( $f, array( 'area' => '', 'user' => '', 's' => '', 'days' => 0, 'per_page' => 50, 'page' => 1 ) );
	$t     = sgnl_log_table();
	$where = array( '1=1' );
	$args  = array();
	if ( $f['area'] && isset( sgnl_log_areas()[ $f['area'] ] ) ) {
		$where[] = 'area = %s';
		$args[]  = $f['area'];
	}
	if ( 'system' === $f['user'] ) {
		$where[] = "user_id = 0 AND initiator IN ('wp','wp_cli','')";
	} elseif ( 'besucher' === $f['user'] ) {
		$where[] = "user_id = 0 AND initiator = 'web_user'";
	} elseif ( (int) $f['user'] > 0 ) {
		$where[] = 'user_id = %d';
		$args[]  = (int) $f['user'];
	}
	if ( '' !== trim( (string) $f['s'] ) ) {
		$like    = '%' . $wpdb->esc_like( trim( (string) $f['s'] ) ) . '%';
		$where[] = '(message LIKE %s OR user_name LIKE %s OR ip LIKE %s)';
		array_push( $args, $like, $like, $like );
	}
	if ( (int) $f['days'] > 0 ) {
		$where[] = 'updated >= %s';
		$args[]  = gmdate( 'Y-m-d H:i:s', time() - (int) $f['days'] * DAY_IN_SECONDS );
	}
	$w     = implode( ' AND ', $where );
	$per   = max( 1, min( 500, (int) $f['per_page'] ) );
	$off   = ( max( 1, (int) $f['page'] ) - 1 ) * $per;
	$total = (int) $wpdb->get_var( $args ? $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE {$w}", $args ) : "SELECT COUNT(*) FROM {$t} WHERE {$w}" ); // phpcs:ignore WordPress.DB.PreparedSQL
	$sql   = "SELECT * FROM {$t} WHERE {$w} ORDER BY updated DESC, id DESC LIMIT {$per} OFFSET {$off}";
	$rows  = $wpdb->get_results( $args ? $wpdb->prepare( $sql, $args ) : $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
	return array( 'rows' => (array) $rows, 'total' => $total );
}

/**
 * Wer (für die Anzeige).
 *
 * @param object $r Eintrag.
 * @return string
 */
function sgnl_log_who( $r ) {
	if ( '' !== $r->user_name ) {
		return $r->user_name;
	}
	if ( 'web_user' === $r->initiator ) {
		return __( 'Besucher', 'sgnl-core' );
	}
	if ( 'wp_cli' === $r->initiator ) {
		return __( 'WP-CLI', 'sgnl-core' );
	}
	return __( 'System', 'sgnl-core' );
}

/**
 * Link zum betroffenen Objekt (falls es noch existiert).
 *
 * @param object $r Eintrag.
 * @return string
 */
function sgnl_log_object_link( $r ) {
	$id = (int) $r->object_id;
	if ( ! $id ) {
		return '';
	}
	if ( in_array( $r->object_type, array( 'post', 'attachment' ), true ) && get_post( $id ) && current_user_can( 'edit_post', $id ) ) {
		return (string) get_edit_post_link( $id, 'raw' );
	}
	if ( 'user' === $r->object_type && get_userdata( $id ) && current_user_can( 'edit_user', $id ) ) {
		return get_edit_user_link( $id );
	}
	if ( 'menu' === $r->object_type && is_nav_menu( $id ) ) {
		return admin_url( 'nav-menus.php?action=edit&menu=' . $id );
	}
	return '';
}

/* =========================================================================
 * Dashboard → Protokoll
 * ====================================================================== */

add_action( 'admin_menu', function () {
	add_dashboard_page( __( 'Protokoll', 'sgnl-core' ), __( 'Protokoll', 'sgnl-core' ), 'manage_options', 'sgnl-protokoll', 'sgnl_log_page' );
} );

// Simple History hatte dieselbe Stelle – alte Lesezeichen weiterleiten
add_action( 'admin_init', function () {
	global $pagenow;
	if ( 'index.php' === $pagenow && isset( $_GET['page'] ) && 'simple_history_page' === $_GET['page'] && ! sgnl_log_sh_active() ) { // phpcs:ignore WordPress.Security.NonceVerification
		wp_safe_redirect( admin_url( 'index.php?page=sgnl-protokoll' ) );
		exit;
	}
} );

/** Einstellungen speichern / CSV. */
add_action( 'admin_init', function () {
	if ( isset( $_POST['sgnl_log_days'] ) && current_user_can( 'manage_options' ) && check_admin_referer( 'sgnl_log_settings' ) ) {
		$d = absint( $_POST['sgnl_log_days'] );
		if ( in_array( $d, array( 30, 60, 90, 180, 365 ), true ) ) {
			update_option( 'sgnl_log_days', $d );
		}
		wp_safe_redirect( admin_url( 'index.php?page=sgnl-protokoll&saved=1' ) );
		exit;
	}
} );

add_action( 'admin_post_sgnl_log_csv', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Dafür fehlt die Berechtigung.', 'sgnl-core' ) );
	}
	check_admin_referer( 'sgnl_log_csv' );
	$f        = sgnl_log_filters_from_request();
	$f['per_page'] = 500;
	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="protokoll-' . gmdate( 'Y-m-d' ) . '.csv"' );
	$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	fputcsv( $out, array( 'Datum', 'Benutzer', 'Bereich', 'Meldung', 'Anzahl', 'IP' ), ';' );
	$areas = sgnl_log_areas();
	for ( $p = 1; $p < 200; $p++ ) {
		$f['page'] = $p;
		$res       = sgnl_log_query( $f );
		foreach ( $res['rows'] as $r ) {
			fputcsv( $out, array( get_date_from_gmt( $r->updated, 'd.m.Y H:i:s' ), sgnl_log_who( $r ), isset( $areas[ $r->area ] ) ? $areas[ $r->area ] : $r->area, $r->message, (int) $r->count, $r->ip ), ';' );
		}
		if ( count( $res['rows'] ) < $f['per_page'] ) {
			break;
		}
	}
	fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	exit;
} );

/** Filter aus der Adresse. */
function sgnl_log_filters_from_request() {
	// phpcs:disable WordPress.Security.NonceVerification
	return array(
		'area' => isset( $_GET['bereich'] ) ? sanitize_key( wp_unslash( $_GET['bereich'] ) ) : '',
		'user' => isset( $_GET['wer'] ) ? sanitize_key( wp_unslash( $_GET['wer'] ) ) : '',
		's'    => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
		'days' => isset( $_GET['tage'] ) ? absint( $_GET['tage'] ) : 0,
		'page' => isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1,
	);
	// phpcs:enable
}

/**
 * „vor 5 Minuten“.
 *
 * @param string $gmt Datum (GMT).
 * @return string
 */
function sgnl_log_ago( $gmt ) {
	$ts = strtotime( $gmt . ' UTC' );
	if ( time() - $ts < 7 * DAY_IN_SECONDS ) {
		/* translators: %s: Zeitspanne */
		return sprintf( __( 'vor %s', 'sgnl-core' ), human_time_diff( $ts, time() ) );
	}
	return '';
}

/** Farben der Bereiche. */
function sgnl_log_area_color( $area ) {
	$c = array( 'anmeldung' => '#1F44B8', 'inhalt' => '#00796b', 'medien' => '#8e44ad', 'benutzer' => '#c0392b', 'plugins' => '#d35400', 'system' => '#2c3e50', 'einstellungen' => '#7f6000', 'menues' => '#16a085' );
	return isset( $c[ $area ] ) ? $c[ $area ] : '#646970';
}

/**
 * Eine Zeile ausgeben.
 *
 * @param object $r       Eintrag.
 * @param bool   $compact Für das Dashboard-Widget.
 */
function sgnl_log_row_html( $r, $compact = false ) {
	$areas = sgnl_log_areas();
	$link  = sgnl_log_object_link( $r );
	$local = get_date_from_gmt( $r->updated, 'd.m.Y H:i' );
	$ago   = sgnl_log_ago( $r->updated );
	$who   = sgnl_log_who( $r );
	$lvl   = in_array( $r->level, array( 'warning', 'error', 'critical', 'alert', 'emergency' ), true ) ? ' is-warn' : '';
	echo '<tr class="sgnl-log__row' . esc_attr( $lvl ) . '">';
	echo '<td class="sgnl-log__when" title="' . esc_attr( $local ) . '">' . esc_html( $ago ? $ago : $local ) . ( $ago && ! $compact ? '<br><small>' . esc_html( $local ) . '</small>' : '' ) . '</td>';
	echo '<td class="sgnl-log__who">' . ( $r->user_id ? get_avatar( (int) $r->user_id, 24 ) : '<span class="dashicons dashicons-' . ( 'web_user' === $r->initiator ? 'admin-site-alt3' : 'wordpress' ) . '"></span>' ) . '<span>' . esc_html( $who ) . '</span></td>';
	if ( ! $compact ) {
		echo '<td><span class="sgnl-log__area" style="--c:' . esc_attr( sgnl_log_area_color( $r->area ) ) . '">' . esc_html( isset( $areas[ $r->area ] ) ? $areas[ $r->area ] : $r->area ) . '</span></td>';
	}
	echo '<td class="sgnl-log__msg">' . ( $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $r->message ) . '</a>' : esc_html( $r->message ) );
	if ( (int) $r->count > 1 ) {
		/* translators: %d: Anzahl */
		echo ' <span class="sgnl-log__count" title="' . esc_attr( sprintf( __( '%d-mal, zuerst %s', 'sgnl-core' ), (int) $r->count, get_date_from_gmt( $r->created, 'd.m.Y H:i' ) ) ) . '">×' . (int) $r->count . '</span>';
	}
	if ( 'simple_history' === $r->source && ! $compact ) {
		echo ' <span class="sgnl-log__src">' . esc_html__( 'aus Simple History', 'sgnl-core' ) . '</span>';
	}
	echo '</td>';
	if ( ! $compact ) {
		echo '<td class="sgnl-log__ip">' . esc_html( $r->ip ) . '</td>';
	}
	echo '</tr>';
}

/** Gemeinsame Styles. */
function sgnl_log_styles() {
	?>
	<style>
		.sgnl-log table { border-collapse: collapse; }
		.sgnl-log__when { white-space: nowrap; width: 9.5em; color: #50575e; }
		.sgnl-log__when small { color: #8c8f94; }
		.sgnl-log__who { white-space: nowrap; }
		.sgnl-log__who img, .sgnl-log__who .dashicons { border-radius: 50%; vertical-align: middle; margin-right: 6px; color: #8c8f94; }
		.sgnl-log__area { display: inline-block; padding: 1px 8px; border-radius: 99px; background: color-mix(in srgb, var(--c) 12%, #fff); color: var(--c); font-size: 12px; font-weight: 600; white-space: nowrap; }
		.sgnl-log__count { display: inline-block; padding: 0 6px; border-radius: 99px; background: #f0f0f1; color: #50575e; font-size: 11px; font-weight: 600; }
		.sgnl-log__src { color: #8c8f94; font-size: 11px; }
		.sgnl-log__ip { color: #8c8f94; font-size: 12px; white-space: nowrap; }
		.sgnl-log__row.is-warn .sgnl-log__msg { color: #b32d2e; }
		.sgnl-log__filters { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin: 12px 0; }
		.sgnl-log__filters input[type=search] { min-width: 220px; }
		.sgnl-log__foot { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 12px; margin-top: 12px; }
		#sgnl_log_widget .inside { padding: 0; margin: 0; }
		#sgnl_log_widget table { border: 0; }
		#sgnl_log_widget td { padding: 6px 10px; }
		#sgnl_log_widget .sgnl-log__more { padding: 8px 12px; margin: 0; border-top: 1px solid #f0f0f1; }
	</style>
	<?php
}

/** Seite ausgeben. */
function sgnl_log_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	global $wpdb;
	$f     = sgnl_log_filters_from_request();
	$res   = sgnl_log_query( $f );
	$areas = sgnl_log_areas();
	$t     = sgnl_log_table();
	$users = $wpdb->get_results( "SELECT user_id, MAX(user_name) AS name FROM {$t} WHERE user_id > 0 GROUP BY user_id ORDER BY name" ); // phpcs:ignore WordPress.DB.PreparedSQL
	$pages = (int) ceil( $res['total'] / 50 );
	$base  = remove_query_arg( array( 'paged', 'saved' ) );
	?>
	<div class="wrap sgnl-log">
		<?php sgnl_log_styles(); ?>
		<h1 class="wp-heading-inline"><?php esc_html_e( 'Protokoll', 'sgnl-core' ); ?></h1>
		<p class="description"><?php echo esc_html( sprintf(
			/* translators: %d: Tage */
			__( 'Wer hat wann was geändert – Anmeldungen, Inhalte, Medien, Benutzer, Plugins, Updates, wichtige Einstellungen und Menüs. Einträge werden nach %d Tagen gelöscht, IP-Adressen gekürzt gespeichert.', 'sgnl-core' ),
			sgnl_log_days()
		) ); ?></p>
		<?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Gespeichert.', 'sgnl-core' ); ?></p></div>
		<?php endif; ?>
		<?php if ( sgnl_log_sh_tables() && ! get_option( 'sgnl_log_sh_done' ) ) : ?>
			<div class="notice notice-info"><p><?php esc_html_e( 'Die Einträge aus Simple History werden gerade übernommen – beim nächsten Neuladen sind es mehr.', 'sgnl-core' ); ?></p></div>
		<?php endif; ?>
		<form method="get" class="sgnl-log__filters">
			<input type="hidden" name="page" value="sgnl-protokoll">
			<label class="screen-reader-text" for="sgnl-log-area"><?php esc_html_e( 'Bereich', 'sgnl-core' ); ?></label>
			<select name="bereich" id="sgnl-log-area">
				<option value=""><?php esc_html_e( 'Alle Bereiche', 'sgnl-core' ); ?></option>
				<?php foreach ( $areas as $k => $l ) : ?>
					<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $f['area'], $k ); ?>><?php echo esc_html( $l ); ?></option>
				<?php endforeach; ?>
			</select>
			<label class="screen-reader-text" for="sgnl-log-who"><?php esc_html_e( 'Wer', 'sgnl-core' ); ?></label>
			<select name="wer" id="sgnl-log-who">
				<option value=""><?php esc_html_e( 'Alle', 'sgnl-core' ); ?></option>
				<?php foreach ( (array) $users as $u ) : ?>
					<option value="<?php echo (int) $u->user_id; ?>" <?php selected( $f['user'], (string) $u->user_id ); ?>><?php echo esc_html( $u->name ); ?></option>
				<?php endforeach; ?>
				<option value="besucher" <?php selected( $f['user'], 'besucher' ); ?>><?php esc_html_e( 'Besucher (nicht angemeldet)', 'sgnl-core' ); ?></option>
				<option value="system" <?php selected( $f['user'], 'system' ); ?>><?php esc_html_e( 'System', 'sgnl-core' ); ?></option>
			</select>
			<label class="screen-reader-text" for="sgnl-log-days"><?php esc_html_e( 'Zeitraum', 'sgnl-core' ); ?></label>
			<select name="tage" id="sgnl-log-days">
				<option value="0"><?php esc_html_e( 'Gesamter Zeitraum', 'sgnl-core' ); ?></option>
				<?php foreach ( array( 1 => __( 'Letzte 24 Stunden', 'sgnl-core' ), 7 => __( 'Letzte 7 Tage', 'sgnl-core' ), 30 => __( 'Letzte 30 Tage', 'sgnl-core' ) ) as $d => $l ) : ?>
					<option value="<?php echo (int) $d; ?>" <?php selected( $f['days'], $d ); ?>><?php echo esc_html( $l ); ?></option>
				<?php endforeach; ?>
			</select>
			<label class="screen-reader-text" for="sgnl-log-s"><?php esc_html_e( 'Suchen', 'sgnl-core' ); ?></label>
			<input type="search" name="s" id="sgnl-log-s" value="<?php echo esc_attr( $f['s'] ); ?>" placeholder="<?php esc_attr_e( 'Suchen …', 'sgnl-core' ); ?>">
			<button class="button"><?php esc_html_e( 'Filtern', 'sgnl-core' ); ?></button>
			<?php if ( $f['area'] || $f['user'] || $f['s'] || $f['days'] ) : ?>
				<a href="<?php echo esc_url( admin_url( 'index.php?page=sgnl-protokoll' ) ); ?>"><?php esc_html_e( 'Filter zurücksetzen', 'sgnl-core' ); ?></a>
			<?php endif; ?>
		</form>
		<table class="widefat striped sgnl-log__table">
			<thead><tr><th><?php esc_html_e( 'Wann', 'sgnl-core' ); ?></th><th><?php esc_html_e( 'Wer', 'sgnl-core' ); ?></th><th><?php esc_html_e( 'Bereich', 'sgnl-core' ); ?></th><th><?php esc_html_e( 'Was', 'sgnl-core' ); ?></th><th><?php esc_html_e( 'IP', 'sgnl-core' ); ?></th></tr></thead>
			<tbody>
			<?php
			if ( ! $res['rows'] ) {
				echo '<tr><td colspan="5">' . esc_html__( 'Keine Einträge.', 'sgnl-core' ) . '</td></tr>';
			}
			foreach ( $res['rows'] as $r ) {
				sgnl_log_row_html( $r );
			}
			?>
			</tbody>
		</table>
		<div class="sgnl-log__foot">
			<div>
				<?php echo esc_html( sprintf( _n( '%d Eintrag', '%d Einträge', $res['total'], 'sgnl-core' ), $res['total'] ) ); ?>
				<?php
				if ( $pages > 1 ) {
					echo ' · ' . wp_kses_post( paginate_links( array(
						'base'      => add_query_arg( 'paged', '%#%', $base ),
						'format'    => '',
						'current'   => $f['page'],
						'total'     => $pages,
						'prev_text' => '‹',
						'next_text' => '›',
					) ) );
				}
				?>
			</div>
			<div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap">
				<a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array_merge( array( 'action' => 'sgnl_log_csv' ), array_filter( array( 'bereich' => $f['area'], 'wer' => $f['user'], 's' => $f['s'], 'tage' => $f['days'] ) ) ), admin_url( 'admin-post.php' ) ), 'sgnl_log_csv' ) ); ?>"><?php esc_html_e( 'Als CSV herunterladen', 'sgnl-core' ); ?></a>
				<form method="post" style="display:flex;gap:6px;align-items:center">
					<?php wp_nonce_field( 'sgnl_log_settings' ); ?>
					<label for="sgnl-log-keep"><?php esc_html_e( 'Aufbewahren:', 'sgnl-core' ); ?></label>
					<select name="sgnl_log_days" id="sgnl-log-keep">
						<?php foreach ( array( 30, 60, 90, 180, 365 ) as $d ) : ?>
							<option value="<?php echo (int) $d; ?>" <?php selected( sgnl_log_days(), $d ); ?>><?php echo esc_html( sprintf( __( '%d Tage', 'sgnl-core' ), $d ) ); ?></option>
						<?php endforeach; ?>
					</select>
					<button class="button"><?php esc_html_e( 'Speichern', 'sgnl-core' ); ?></button>
				</form>
			</div>
		</div>
	</div>
	<?php
}

// Dashboard-Widget
add_action( 'wp_dashboard_setup', function () {
	if ( current_user_can( 'manage_options' ) ) {
		wp_add_dashboard_widget( 'sgnl_log_widget', __( 'Protokoll – zuletzt geändert', 'sgnl-core' ), function () {
			$res = sgnl_log_query( array( 'per_page' => 8 ) );
			echo '<div class="sgnl-log">';
			sgnl_log_styles();
			echo '<table class="widefat striped"><tbody>';
			if ( ! $res['rows'] ) {
				echo '<tr><td>' . esc_html__( 'Noch keine Einträge.', 'sgnl-core' ) . '</td></tr>';
			}
			foreach ( $res['rows'] as $r ) {
				sgnl_log_row_html( $r, true );
			}
			echo '</tbody></table><p class="sgnl-log__more"><a href="' . esc_url( admin_url( 'index.php?page=sgnl-protokoll' ) ) . '">' . esc_html__( 'Ganzes Protokoll', 'sgnl-core' ) . ' →</a></p></div>';
		} );
	}
} );

/* =========================================================================
 * Übernahme aus Simple History
 * ====================================================================== */

/** Ist Simple History aktiv? */
function sgnl_log_sh_active() {
	foreach ( (array) get_option( 'active_plugins', array() ) as $p ) {
		if ( 0 === strpos( (string) $p, 'simple-history/' ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Simple-History-Tabellen, falls vorhanden.
 *
 * @return array{0:string,1:string|null}|null
 */
function sgnl_log_sh_tables() {
	global $wpdb;
	$h = $wpdb->prefix . 'simple_history';
	$c = $wpdb->prefix . 'simple_history_contexts';
	if ( $h !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $h ) ) ) ) {
		return null;
	}
	$has_c = $c === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $c ) ) );
	return array( $h, $has_c ? $c : null );
}

/**
 * Meldung aus Simple History auf Deutsch (soweit bekannt), sonst die englische mit eingesetzten Werten.
 *
 * @param string $logger  Logger.
 * @param string $message Englische Vorlage mit {platzhaltern}.
 * @param array  $ctx     Kontext.
 * @return array{area:string, action:string, message:string, object_type:string, object_id:int}
 */
function sgnl_log_sh_map( $logger, $message, array $ctx ) {
	$key  = isset( $ctx['_message_key'] ) ? (string) $ctx['_message_key'] : '';
	$pick = function () use ( $ctx ) {
		foreach ( func_get_args() as $k ) {
			if ( isset( $ctx[ $k ] ) && '' !== (string) $ctx[ $k ] ) {
				return (string) $ctx[ $k ];
			}
		}
		return null;
	};
	$area_by_logger = array(
		'SimplePostLogger'        => 'inhalt',
		'SimpleCommentsLogger'    => 'inhalt',
		'SimpleCategoriesLogger'  => 'inhalt',
		'SimpleMediaLogger'       => 'medien',
		'SimpleUserLogger'        => 'benutzer',
		'SimplePluginLogger'      => 'plugins',
		'SimpleThemeLogger'       => 'plugins',
		'PluginUserSwitchingLogger' => 'benutzer',
		'SimpleCoreUpdatesLogger' => 'system',
		'AvailableUpdatesLogger'  => 'system',
		'SimpleOptionsLogger'     => 'einstellungen',
		'SimpleMenuLogger'        => 'menues',
		'SimpleExportLogger'      => 'system',
		'PrivacyLogger'           => 'system',
		'FileEditsLogger'         => 'plugins',
	);
	$area = isset( $area_by_logger[ $logger ] ) ? $area_by_logger[ $logger ] : 'sonstiges';
	if ( 'SimpleUserLogger' === $logger && preg_match( '/logged_in|logged_out|login_failed|password_reset|password_reseted|reset_link/', $key ) ) {
		$area = 'anmeldung';
	}

	// Typ-Bezeichnung eines Inhalts
	$pt   = $pick( 'post_type' );
	$pto  = $pt ? get_post_type_object( $pt ) : null;
	$type = $pto ? $pto->labels->singular_name : ( $pt ? $pt : __( 'Inhalt', 'sgnl-core' ) );
	$name = $pick( '_user_login', 'user_login' );

	$v = array(
		'typ'    => $type,
		'titel'  => $pick( 'post_title' ),
		'datei'  => $pick( 'attachment_title', 'attachment_filename' ),
		'name'   => $name,
		'login'  => $pick( 'login', 'login_user_login', 'user_login' ),
		'unbek'  => $pick( 'failed_username', 'failed_login_username', 'login' ),
		'neu'    => $pick( 'created_user_login', 'created_user_email' ),
		'weg'    => $pick( 'deleted_user_login', 'deleted_user_email' ),
		'prof'   => $pick( 'edited_user_login', 'edited_user_email' ),
		'plugin' => $pick( 'plugin_name', 'plugin_slug' ),
		'pver'   => $pick( 'plugin_version', 'plugin_new_version' ),
		'pneu'   => $pick( 'plugin_new_version' ),
		'theme'  => $pick( 'theme_name', 'theme_new_name' ),
		'tver'   => $pick( 'theme_version', 'theme_new_version' ),
		'wp'     => $pick( 'new_version', 'wp_core_new_version' ),
		'option' => $pick( 'option' ),
		'menu'   => $pick( 'menu_name', 'term_name' ),
		'term'   => $pick( 'term_name', 'to_term_name' ),
		'tax'    => $pick( 'term_taxonomy' ),
	);
	$tpl = array(
		'post_created'                       => '{typ} „{titel}“ erstellt',
		'post_updated'                       => '{typ} „{titel}“ bearbeitet',
		'post_restored'                      => '{typ} „{titel}“ aus dem Papierkorb geholt',
		'post_deleted'                       => '{typ} „{titel}“ endgültig gelöscht',
		'post_trashed'                       => '{typ} „{titel}“ in den Papierkorb gelegt',
		'attachment_created'                 => 'Datei „{datei}“ hochgeladen',
		'attachment_updated'                 => 'Datei „{datei}“ bearbeitet',
		'attachment_deleted'                 => 'Datei „{datei}“ gelöscht',
		'user_logged_in'                     => '{name} hat sich angemeldet',
		'user_logged_out'                    => '{name} hat sich abgemeldet',
		'user_unknown_logged_in'             => 'Unbekannter Benutzer hat sich angemeldet',
		'user_login_failed'                  => 'Anmeldung als „{login}“ fehlgeschlagen (falsches Passwort)',
		'user_unknown_login_failed'          => 'Anmeldung mit unbekanntem Benutzernamen „{unbek}“ fehlgeschlagen',
		'user_created'                       => 'Benutzer „{neu}“ angelegt',
		'user_deleted'                       => 'Benutzer „{weg}“ gelöscht',
		'user_updated_profile'               => 'Profil von „{prof}“ bearbeitet',
		'user_password_reseted'              => 'Passwort von „{prof}“ zurückgesetzt',
		'user_requested_password_reset_link' => 'Link zum Zurücksetzen des Passworts für „{login}“ angefordert',
		'plugin_activated'                   => 'Plugin „{plugin}“ aktiviert',
		'plugin_deactivated'                 => 'Plugin „{plugin}“ deaktiviert',
		'plugin_installed'                   => 'Plugin „{plugin}“ installiert',
		'plugin_updated'                     => 'Plugin „{plugin}“ auf Version {pver} aktualisiert',
		'plugin_bulk_updated'                => 'Plugin „{plugin}“ auf Version {pver} aktualisiert',
		'plugin_deleted'                     => 'Plugin „{plugin}“ gelöscht',
		'plugin_update_available'            => 'Update für Plugin „{plugin}“ verfügbar ({pneu})',
		'theme_switched'                     => 'Theme gewechselt zu „{theme}“',
		'theme_installed'                    => 'Theme „{theme}“ installiert',
		'theme_updated'                      => 'Theme „{theme}“ aktualisiert',
		'theme_deleted'                      => 'Theme „{theme}“ gelöscht',
		'theme_update_available'             => 'Update für Theme „{theme}“ verfügbar',
		'core_updated'                       => 'WordPress auf Version {wp} aktualisiert',
		'core_auto_updated'                  => 'WordPress automatisch auf Version {wp} aktualisiert',
		'core_update_available'              => 'WordPress-Update auf Version {wp} verfügbar',
		'option_updated'                     => 'Einstellung „{option}“ geändert',
		'created_menu'                       => 'Menü „{menu}“ angelegt',
		'edited_menu'                        => 'Menü „{menu}“ bearbeitet',
		'deleted_menu'                       => 'Menü „{menu}“ gelöscht',
		'created_term'                       => 'Begriff „{term}“ ({tax}) angelegt',
		'edited_term'                        => 'Begriff „{term}“ ({tax}) bearbeitet',
		'deleted_term'                       => 'Begriff „{term}“ ({tax}) gelöscht',
	);
	$text = null;
	if ( isset( $tpl[ $key ] ) ) {
		$ok   = true;
		$text = preg_replace_callback( '/\{(\w+)\}/', function ( $m ) use ( $v, &$ok ) {
			if ( ! isset( $v[ $m[1] ] ) || null === $v[ $m[1] ] ) {
				$ok = false;
				return '';
			}
			return sgnl_log_short( $v[ $m[1] ] );
		}, $tpl[ $key ] );
		if ( ! $ok ) {
			$text = null;
		}
	}
	if ( null === $text ) {
		// Unbekannt: englische Vorlage von Simple History mit eingesetzten Werten
		$text = preg_replace_callback( '/\{([\w\-]+)\}/', function ( $m ) use ( $ctx ) {
			return isset( $ctx[ $m[1] ] ) && is_scalar( $ctx[ $m[1] ] ) ? sgnl_log_short( $ctx[ $m[1] ] ) : $m[0];
		}, (string) $message );
	}

	$object_type = '';
	$object_id   = 0;
	if ( isset( $ctx['post_id'] ) ) {
		$object_type = 'post';
		$object_id   = (int) $ctx['post_id'];
	} elseif ( isset( $ctx['attachment_id'] ) ) {
		$object_type = 'attachment';
		$object_id   = (int) $ctx['attachment_id'];
	} elseif ( preg_match( '/^user_/', $key ) ) {
		$object_type = 'user';
		foreach ( array( 'edited_user_id', 'created_user_id', 'deleted_user_id', 'user_id', '_user_id' ) as $k ) {
			if ( ! empty( $ctx[ $k ] ) ) {
				$object_id = (int) $ctx[ $k ];
				break;
			}
		}
	}
	return array(
		'area'        => $area,
		'action'      => $key ? $key : strtolower( $logger ),
		'message'     => trim( $text ),
		'object_type' => $object_type,
		'object_id'   => $object_id,
	);
}

/**
 * Einträge aus Simple History übernehmen (in Paketen, mehrfach aufrufbar).
 *
 * Übernommen wird alles bis zum Start des eigenen Protokolls – danach schreibt das eigene Protokoll mit.
 *
 * @param int $limit Höchstens so viele Einträge pro Aufruf.
 * @return array{imported:int, done:bool}|null null = keine Simple-History-Daten.
 */
function sgnl_log_import_sh( $limit = 1500 ) {
	global $wpdb;
	$tables = sgnl_log_sh_tables();
	if ( ! $tables ) {
		return null;
	}
	if ( (int) get_option( 'sgnl_log_db' ) < 1 ) {
		sgnl_log_install();
	}
	list( $ht, $ct ) = $tables;
	$cut  = (string) get_option( 'sgnl_log_started', current_time( 'mysql', true ) );
	$last = (int) get_option( 'sgnl_log_sh_last', 0 );
	$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$ht}` WHERE id > %d AND date < %s ORDER BY id ASC LIMIT %d", $last, $cut, (int) $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	if ( ! $rows ) {
		update_option( 'sgnl_log_sh_done', time(), false );
		return array( 'imported' => 0, 'done' => true );
	}
	$ids = array_map( 'intval', wp_list_pluck( $rows, 'id' ) );
	$ctx = array();
	if ( $ct ) {
		$in = implode( ',', $ids );
		foreach ( (array) $wpdb->get_results( "SELECT history_id, `key`, value FROM `{$ct}` WHERE history_id IN ({$in})", ARRAY_A ) as $c ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$ctx[ (int) $c['history_id'] ][ $c['key'] ] = $c['value'];
		}
	}
	$t   = sgnl_log_table();
	$n   = 0;
	$max = $last;
	foreach ( $rows as $r ) {
		$id  = (int) $r['id'];
		$max = max( $max, $id );
		$c   = isset( $ctx[ $id ] ) ? $ctx[ $id ] : array();
		$m   = sgnl_log_sh_map( (string) ( isset( $r['logger'] ) ? $r['logger'] : '' ), (string) ( isset( $r['message'] ) ? $r['message'] : '' ), $c );
		$uid = isset( $c['_user_id'] ) ? (int) $c['_user_id'] : 0;
		$un  = '';
		if ( $uid ) {
			$u  = get_userdata( $uid );
			$un = $u ? $u->display_name . ( $u->display_name !== $u->user_login ? ' (' . $u->user_login . ')' : '' ) : ( isset( $c['_user_login'] ) ? $c['_user_login'] : '#' . $uid );
		}
		$keep = array();
		foreach ( $c as $k => $val ) {
			if ( 0 !== strpos( $k, '_server_' ) && 0 !== strpos( $k, '_user_' ) && strlen( (string) $val ) < 2000 ) {
				$keep[ $k ] = $val;
			}
		}
		$date = ! empty( $r['date'] ) ? $r['date'] : current_time( 'mysql', true );
		$wpdb->insert( $t, array(
			'created'     => $date,
			'updated'     => $date,
			'user_id'     => $uid,
			'user_name'   => $un,
			'initiator'   => isset( $r['initiator'] ) ? substr( (string) $r['initiator'], 0, 16 ) : '',
			'ip'          => isset( $c['_server_remote_addr'] ) ? substr( sgnl_log_anonymize_ip( $c['_server_remote_addr'] ), 0, 45 ) : '',
			'area'        => $m['area'],
			'action'      => substr( $m['action'], 0, 60 ),
			'level'       => isset( $r['level'] ) ? substr( (string) $r['level'], 0, 12 ) : 'info',
			'object_type' => $m['object_type'],
			'object_id'   => $m['object_id'],
			'message'     => $m['message'],
			'context'     => $keep ? wp_json_encode( $keep ) : null,
			'count'       => 1,
			'source'      => 'simple_history',
			'source_id'   => $id,
		) );
		$n++;
	}
	update_option( 'sgnl_log_sh_last', $max, false );
	$done = count( $rows ) < $limit;
	if ( $done ) {
		update_option( 'sgnl_log_sh_done', time(), false );
	}
	update_option( 'sgnl_log_sh_count', (int) get_option( 'sgnl_log_sh_count', 0 ) + $n, false );
	return array( 'imported' => $n, 'done' => $done );
}

/**
 * Übernahme mit Zeitlimit vollständig durchlaufen lassen.
 *
 * @param int $seconds Höchstdauer.
 * @return int Übernommene Einträge.
 */
function sgnl_log_import_sh_all( $seconds = 20 ) {
	$start = microtime( true );
	$total = 0;
	do {
		$r = sgnl_log_import_sh();
		if ( ! $r ) {
			return $total;
		}
		$total += $r['imported'];
	} while ( ! $r['done'] && microtime( true ) - $start < $seconds );
	return $total;
}

// Automatisch im Hintergrund der Verwaltung übernehmen (paketweise, bis alles da ist)
add_action( 'admin_init', function () {
	if ( wp_doing_ajax() || ! current_user_can( 'manage_options' ) || get_option( 'sgnl_log_sh_done' ) || get_option( 'sgnl_log_sh_none' ) ) {
		return;
	}
	if ( ! sgnl_log_sh_tables() ) {
		update_option( 'sgnl_log_sh_none', 1, false );
		return;
	}
	if ( ! add_option( 'sgnl_log_sh_lock', time(), '', 'no' ) ) {
		if ( (int) get_option( 'sgnl_log_sh_lock' ) < time() - 300 ) {
			delete_option( 'sgnl_log_sh_lock' );
		}
		return;
	}
	sgnl_log_import_sh_all( 8 );
	delete_option( 'sgnl_log_sh_lock' );
}, 20 );

// Beim Deaktivieren von Simple History den Rest übernehmen
add_action( 'deactivated_plugin', function ( $plugin ) {
	if ( 0 === strpos( (string) $plugin, 'simple-history/' ) && ! get_option( 'sgnl_log_sh_done' ) ) {
		sgnl_log_import_sh_all( 60 );
	}
} );

/** Karte auf Werkzeuge → SG Neptun Umstellung. */
function sgnl_log_migration_card() {
	$tables = sgnl_log_sh_tables();
	$done   = get_option( 'sgnl_log_sh_done' );
	$count  = (int) get_option( 'sgnl_log_sh_count', 0 );
	?>
	<div class="card" id="sgnl-log">
		<h2><span class="step">9</span><?php esc_html_e( 'Protokoll (ersetzt Simple History)', 'sgnl-core' ); ?></h2>
		<p><?php esc_html_e( 'Das Protokoll ist jetzt eingebaut: Dashboard → Protokoll und als Widget auf dem Dashboard. Es schreibt Anmeldungen (auch fehlgeschlagene), Inhalte, Medien, Benutzer, Plugins, Themes, WordPress-Updates, wichtige Einstellungen und Menüs mit. IP-Adressen werden gekürzt gespeichert, alte Einträge automatisch gelöscht (einstellbar).', 'sgnl-core' ); ?></p>
		<?php if ( $tables ) : ?>
			<?php if ( $done ) : ?>
				<p class="ok"><?php echo esc_html( sprintf(
					/* translators: %d: Anzahl */
					__( '%d Einträge aus Simple History übernommen.', 'sgnl-core' ),
					$count
				) ); ?></p>
			<?php else : ?>
				<p><?php echo esc_html( sprintf(
					/* translators: %d: Anzahl */
					__( 'Übernahme läuft: bisher %d Einträge.', 'sgnl-core' ),
					$count
				) ); ?></p>
				<form method="post">
					<?php wp_nonce_field( 'sgnl_migration' ); ?>
					<button class="button" name="sgnl_action" value="log_import"><?php esc_html_e( 'Rest jetzt übernehmen', 'sgnl-core' ); ?></button>
				</form>
			<?php endif; ?>
			<?php if ( sgnl_log_sh_active() ) : ?>
				<p class="warn"><?php esc_html_e( 'Simple History ist noch aktiv – bitte bei Schritt 3 deaktivieren. Seit dem Update schreibt das eigene Protokoll mit, doppelte Einträge entstehen nicht.', 'sgnl-core' ); ?></p>
			<?php endif; ?>
		<?php else : ?>
			<p><?php esc_html_e( 'Keine Simple-History-Daten gefunden.', 'sgnl-core' ); ?></p>
		<?php endif; ?>
		<p><a class="button button-primary" href="<?php echo esc_url( admin_url( 'index.php?page=sgnl-protokoll' ) ); ?>"><?php esc_html_e( 'Zum Protokoll', 'sgnl-core' ); ?></a></p>
	</div>
	<?php
}
