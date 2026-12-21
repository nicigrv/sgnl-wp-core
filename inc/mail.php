<?php
/**
 * Zentraler E-Mail-Versand über Microsoft 365 (Graph).
 *
 * Einmal einrichten unter Einstellungen → E-Mail-Versand. Danach gehen ALLE Mails der Website, die über
 * wp_mail() laufen (WordPress, Contact Form 7, Datenänderungen, Chat …), von dieser einen Adresse raus.
 *
 * Nötig ist eine App-Registrierung in Entra mit der Anwendungsberechtigung „Mail.Send“ (Microsoft Graph)
 * und Administratorzustimmung. Der geheime Schlüssel liegt verschlüsselt in der Datenbank oder in der
 * wp-config.php: define( 'SGNL_MAIL_SECRET', '…' );
 *
 * @package sgnl-core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* =========================================================================
 * Einstellungen
 * ====================================================================== */

/** Einstellungen (ohne den geheimen Schlüssel, siehe sgnl_mail_secret) */
function sgnl_mail_settings() {
	$s = get_option( 'sgnl_mail', array() );
	$s = wp_parse_args( is_array( $s ) ? $s : array(), array(
		'tenant'   => '',
		'client'   => '',
		'secret'   => '',
		'absender' => '',
		'name'     => '',
		'gesendet' => '0',
		'ausweich' => '1',
	) );
	if ( '' === $s['name'] ) {
		$s['name'] = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
	}
	return $s;
}

/** Schlüssel zum Verschlüsseln (hängt an den Sicherheitsschlüsseln der wp-config.php) */
function sgnl_mail_crypt_key() {
	return hash( 'sha256', 'sgnl_mail|' . wp_salt( 'auth' ), true );
}

/**
 * Geheimen Schlüssel für die Datenbank verschlüsseln.
 *
 * @param string $klar Schlüssel.
 * @return string
 */
function sgnl_mail_encrypt( $klar ) {
	$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
	return base64_encode( $nonce . sodium_crypto_secretbox( $klar, $nonce, sgnl_mail_crypt_key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
}

/** Geheimer Schlüssel im Klartext ('' = fehlt oder nicht mehr lesbar) */
function sgnl_mail_secret() {
	if ( defined( 'SGNL_MAIL_SECRET' ) && SGNL_MAIL_SECRET ) {
		return (string) SGNL_MAIL_SECRET;
	}
	$raw = base64_decode( sgnl_mail_settings()['secret'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	if ( ! $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
		return '';
	}
	$n     = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
	$plain = sodium_crypto_secretbox_open( substr( $raw, $n ), substr( $raw, 0, $n ), sgnl_mail_crypt_key() );
	return false === $plain ? '' : $plain;
}

/** Ist der zentrale Versand vollständig eingerichtet? */
function sgnl_mail_ready() {
	$s = sgnl_mail_settings();
	return '' !== $s['tenant'] && '' !== $s['client'] && is_email( $s['absender'] ) && '' !== sgnl_mail_secret();
}

/**
 * Gehört die Adresse zur Domain der Website oder des Absenders?
 *
 * @param string $email Adresse.
 * @return bool
 */
function sgnl_mail_own_domain( $email ) {
	$dom  = strtolower( substr( (string) strrchr( $email, '@' ), 1 ) );
	$host = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( network_home_url(), PHP_URL_HOST ) ) );
	$abs  = strtolower( substr( (string) strrchr( sgnl_mail_settings()['absender'], '@' ), 1 ) );
	return in_array( $dom, array( $host, $abs ), true );
}

/* =========================================================================
 * Versand
 * ====================================================================== */

/* wp_mail() benutzt den vorhandenen $phpmailer, wenn es ein PHPMailer ist – hier unseren einsetzen. */
add_filter( 'wp_mail', function ( $atts ) {
	global $phpmailer;
	if ( sgnl_mail_ready() && ! ( $phpmailer instanceof SGNL_Graph_Mailer ) ) {
		require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
		require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
		require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
		require_once SGNL_CORE_DIR . 'inc/class-graph-mailer.php';
		$phpmailer = new SGNL_Graph_Mailer( true ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$phpmailer::$validator = static function ( $email ) {
			return (bool) is_email( $email );
		};
	}
	return $atts;
}, 999 );

/** Speicherschlüssel des Zugriffstokens (ändert sich mit den Zugangsdaten) */
function sgnl_mail_token_key() {
	$s = sgnl_mail_settings();
	return 'sgnl_mail_tok_' . md5( $s['tenant'] . '|' . $s['client'] . '|' . sgnl_mail_secret() );
}

/**
 * Zugriffstoken (zwischengespeichert, solange er gilt).
 *
 * @return string|WP_Error
 */
function sgnl_mail_token() {
	$tok = get_transient( sgnl_mail_token_key() );
	if ( $tok ) {
		return $tok;
	}
	$s   = sgnl_mail_settings();
	$res = wp_remote_post( 'https://login.microsoftonline.com/' . rawurlencode( $s['tenant'] ) . '/oauth2/v2.0/token', array(
		'timeout' => 15,
		'body'    => array(
			'client_id'     => $s['client'],
			'client_secret' => sgnl_mail_secret(),
			'scope'         => 'https://graph.microsoft.com/.default',
			'grant_type'    => 'client_credentials',
		),
	) );
	if ( is_wp_error( $res ) ) {
		return new WP_Error( 'sgnl_mail', __( 'Microsoft 365 ist nicht erreichbar:', 'sgnl-core' ) . ' ' . $res->get_error_message() );
	}
	$d = json_decode( (string) wp_remote_retrieve_body( $res ), true );
	if ( empty( $d['access_token'] ) ) {
		return new WP_Error( 'sgnl_mail', sgnl_mail_error_text( (int) wp_remote_retrieve_response_code( $res ), (string) ( $d['error_description'] ?? '' ) ) );
	}
	set_transient( sgnl_mail_token_key(), $d['access_token'], max( 60, (int) ( $d['expires_in'] ?? 3600 ) - 120 ) );
	return $d['access_token'];
}

/**
 * Mail an Graph übergeben.
 *
 * @param string $body Inhalt (JSON oder MIME in Base64).
 * @param string $type application/json oder text/plain.
 * @return true|WP_Error
 */
function sgnl_mail_graph_send( $body, $type ) {
	if ( strlen( (string) $body ) > 4 * MB_IN_BYTES ) {
		return new WP_Error( 'sgnl_mail', __( 'Die E-Mail ist mit Anhängen zu groß für Microsoft 365 (höchstens etwa 3 MB).', 'sgnl-core' ) );
	}
	for ( $i = 0; $i < 2; $i++ ) {
		$tok = sgnl_mail_token();
		if ( is_wp_error( $tok ) ) {
			return $tok;
		}
		$res = wp_remote_post( 'https://graph.microsoft.com/v1.0/users/' . rawurlencode( sgnl_mail_settings()['absender'] ) . '/sendMail', array(
			'timeout' => 20,
			'headers' => array( 'Authorization' => 'Bearer ' . $tok, 'Content-Type' => $type ),
			'body'    => $body,
		) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'sgnl_mail', __( 'Microsoft 365 ist nicht erreichbar:', 'sgnl-core' ) . ' ' . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 202 === $code ) {
			return true;
		}
		// Abgelaufenes oder zurückgezogenes Token: einmal neu anmelden.
		delete_transient( sgnl_mail_token_key() );
		if ( 401 !== $code ) {
			break;
		}
	}
	$d = json_decode( (string) wp_remote_retrieve_body( $res ), true );
	return new WP_Error( 'sgnl_mail', sgnl_mail_error_text( $code, trim( ( $d['error']['code'] ?? '' ) . ' ' . ( $d['error']['message'] ?? '' ) ) ) );
}

/**
 * Verständliche Fehlermeldung.
 *
 * @param int    $code HTTP-Code.
 * @param string $text Antwort von Microsoft.
 * @return string
 */
function sgnl_mail_error_text( $code, $text ) {
	$known = array(
		'AADSTS7000222'      => __( 'Der geheime Clientschlüssel ist abgelaufen. Bitte in Entra einen neuen anlegen und hier eintragen.', 'sgnl-core' ),
		'AADSTS7000215'      => __( 'Der geheime Clientschlüssel stimmt nicht. Einzutragen ist der „Wert“, nicht die „Geheime ID“.', 'sgnl-core' ),
		'AADSTS700016'       => __( 'Die Anwendungs-ID gibt es in diesem Verzeichnis nicht.', 'sgnl-core' ),
		'AADSTS90002'        => __( 'Die Verzeichnis-ID (Tenant) gibt es nicht.', 'sgnl-core' ),
		'AADSTS900023'       => __( 'Die Verzeichnis-ID (Tenant) ist ungültig.', 'sgnl-core' ),
		'ErrorAccessDenied'  => __( 'Der App fehlt das Recht, von diesem Postfach zu senden: Anwendungsberechtigung „Mail.Send“ mit Administratorzustimmung prüfen.', 'sgnl-core' ),
		'ErrorInvalidUser'   => __( 'Das Absender-Postfach gibt es in Microsoft 365 nicht.', 'sgnl-core' ),
		'MailboxNotEnabled'  => __( 'Die Absenderadresse hat kein Postfach in Exchange Online.', 'sgnl-core' ),
	);
	foreach ( $known as $k => $msg ) {
		if ( false !== strpos( $text, $k ) ) {
			return $msg . ' (' . $k . ')';
		}
	}
	return trim( sprintf( /* translators: 1: Code, 2: Antwort */ __( 'Microsoft 365 hat die E-Mail abgelehnt (HTTP %1$d). %2$s', 'sgnl-core' ), $code, mb_substr( wp_strip_all_tags( $text ), 0, 200 ) ) );
}

/**
 * Ergebnis merken (für Einstellungsseite und Hinweis im Dashboard).
 *
 * @param string $err '' = erfolgreich.
 */
function sgnl_mail_note( $err ) {
	$st = (array) get_option( 'sgnl_mail_status', array() );
	if ( '' === $err && empty( $st['fehler'] ) && (int) ( $st['ok'] ?? 0 ) > time() - HOUR_IN_SECONDS ) {
		return; // nicht bei jeder Mail in die Datenbank schreiben
	}
	update_option( 'sgnl_mail_status', '' === $err
		? array( 'ok' => time() )
		: array( 'ok' => (int) ( $st['ok'] ?? 0 ), 'fehler' => time(), 'text' => $err ), false );
}

/* =========================================================================
 * Einstellungsseite
 * ====================================================================== */

/** Adresse der Einstellungsseite */
function sgnl_mail_settings_url() {
	return admin_url( 'options-general.php?page=sgnl-mail' );
}

add_action( 'admin_menu', function () {
	add_options_page( __( 'E-Mail-Versand', 'sgnl-core' ), __( 'E-Mail-Versand', 'sgnl-core' ), 'manage_options', 'sgnl-mail', 'sgnl_mail_page' );
} );

/** Zugangsdaten, die bisher nur im Chat-Plugin stehen (oder null) */
function sgnl_mail_chat_credentials() {
	if ( ! function_exists( 'sgnl_chat_graph_ready' ) || ! function_exists( 'sgnl_chat_opt' ) || ! sgnl_chat_graph_ready() ) {
		return null;
	}
	$o = sgnl_chat_opt();
	return array( 'tenant' => $o['graph_tenant'], 'client' => $o['graph_client'], 'secret' => $o['graph_secret'], 'absender' => $o['graph_sender'] );
}

/**
 * Eingaben speichern. Leeres Schlüsselfeld = gespeicherten behalten.
 *
 * @param array $in Eingaben (ohne Slashes).
 */
function sgnl_mail_save( array $in ) {
	$old = get_option( 'sgnl_mail', array() );
	$sec = trim( (string) ( $in['secret'] ?? '' ) );
	update_option( 'sgnl_mail', array(
		'tenant'   => sanitize_text_field( $in['tenant'] ?? '' ),
		'client'   => sanitize_text_field( $in['client'] ?? '' ),
		'secret'   => ! empty( $in['secret_loeschen'] ) ? '' : ( '' !== $sec ? sgnl_mail_encrypt( $sec ) : (string) ( $old['secret'] ?? '' ) ),
		'absender' => sanitize_email( $in['absender'] ?? '' ),
		'name'     => sanitize_text_field( $in['name'] ?? '' ),
		'gesendet' => ! empty( $in['gesendet'] ) ? '1' : '0',
		'ausweich' => ! empty( $in['ausweich'] ) ? '1' : '0',
	), false );
	delete_option( 'sgnl_mail_status' );
}

/** Zugangsdaten aus dem Chat hierher verschieben */
function sgnl_mail_import_chat() {
	$c = sgnl_mail_chat_credentials();
	if ( ! $c ) {
		return false;
	}
	sgnl_mail_save( array_merge( $c, array( 'ausweich' => 1 ) ) );
	if ( ! sgnl_mail_ready() ) {
		return false;
	}
	// Der Schlüssel soll nur noch an einer Stelle liegen. Der Chat sendet ab jetzt über den zentralen Versand.
	$chat = (array) get_option( 'sgnl_chat', array() );
	$chat['graph_secret'] = has_filter( 'sanitize_option_sgnl_chat' ) ? '__delete__' : '';
	update_option( 'sgnl_chat', $chat );
	return true;
}

/**
 * Test-Mail senden – ohne Ausweichweg, damit der Test Microsoft 365 wirklich prüft.
 *
 * @param string $to Empfänger.
 * @return string '' = in Ordnung, sonst Fehlermeldung.
 */
function sgnl_mail_test( $to ) {
	if ( ! sgnl_mail_ready() ) {
		return __( 'Bitte zuerst alle Zugangsdaten eintragen.', 'sgnl-core' );
	}
	$err  = '';
	$fang = function ( $e ) use ( &$err ) {
		$err = $e->get_error_message();
	};
	add_action( 'wp_mail_failed', $fang );
	$GLOBALS['sgnl_mail_test'] = true;
	$s  = sgnl_mail_settings();
	$ok = wp_mail( $to, __( 'Test: E-Mail-Versand der Website', 'sgnl-core' ), sprintf( /* translators: 1: Absender, 2: Website */ __( "Hallo,\n\nder zentrale E-Mail-Versand funktioniert. Alle Mails von %2\$s kommen jetzt von %1\$s.\n", 'sgnl-core' ), $s['absender'], home_url( '/' ) ) );
	unset( $GLOBALS['sgnl_mail_test'] );
	remove_action( 'wp_mail_failed', $fang );
	return $ok ? '' : ( $err ? $err : __( 'Die Test-Mail konnte nicht verschickt werden.', 'sgnl-core' ) );
}

/** Seite „E-Mail-Versand“ */
function sgnl_mail_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$note = function ( $type, $text ) {
		echo '<div class="notice notice-' . esc_attr( $type ) . '"><p>' . esc_html( $text ) . '</p></div>';
	};
	echo '<div class="wrap"><h1>' . esc_html__( 'E-Mail-Versand', 'sgnl-core' ) . '</h1>';
	if ( isset( $_POST['sgnl_mail_aktion'] ) && check_admin_referer( 'sgnl_mail' ) ) {
		$aktion = sanitize_key( $_POST['sgnl_mail_aktion'] );
		if ( 'speichern' === $aktion ) {
			sgnl_mail_save( (array) wp_unslash( $_POST['sgnl_mail'] ?? array() ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$tok = sgnl_mail_ready() ? sgnl_mail_token() : '';
			if ( is_wp_error( $tok ) ) {
				$note( 'error', __( 'Gespeichert, aber die Anmeldung klappt nicht:', 'sgnl-core' ) . ' ' . $tok->get_error_message() );
			} else {
				$note( 'success', $tok ? __( 'Gespeichert. Die Anmeldung bei Microsoft 365 klappt – schick jetzt noch eine Test-Mail.', 'sgnl-core' ) : __( 'Gespeichert.', 'sgnl-core' ) );
			}
		} elseif ( 'chat' === $aktion ) {
			sgnl_mail_import_chat()
				? $note( 'success', __( 'Zugangsdaten aus dem Chat übernommen. Alle Mails der Website gehen jetzt über diese Adresse – schick am besten gleich eine Test-Mail.', 'sgnl-core' ) )
				: $note( 'error', __( 'Die Zugangsdaten konnten nicht übernommen werden.', 'sgnl-core' ) );
		} elseif ( 'test' === $aktion ) {
			$to  = sanitize_email( wp_unslash( $_POST['sgnl_mail_an'] ?? '' ) );
			$err = is_email( $to ) ? sgnl_mail_test( $to ) : __( 'Bitte eine gültige E-Mail-Adresse angeben.', 'sgnl-core' );
			$err ? $note( 'error', $err ) : $note( 'success', sprintf( /* translators: %s: E-Mail */ __( 'Test-Mail an %s ist raus. Bitte Posteingang (und Spam-Ordner) prüfen.', 'sgnl-core' ), $to ) );
		}
	}
	$s     = sgnl_mail_settings();
	$raw   = (array) get_option( 'sgnl_mail', array() );
	$ready = sgnl_mail_ready();
	$const = defined( 'SGNL_MAIL_SECRET' ) && SGNL_MAIL_SECRET;
	$st    = (array) get_option( 'sgnl_mail_status', array() );
	?>
	<p><?php esc_html_e( 'Einmal eintragen, überall verwendet: Alle E-Mails der Website gehen über dieses Microsoft-365-Postfach raus – Kontaktformulare, Datenänderungen, Chat, neue Passwörter und Benachrichtigungen von WordPress.', 'sgnl-core' ); ?></p>
	<p id="sgnl-mail-status">
		<?php if ( $ready ) : ?>
			<strong style="color:#00a32a">● <?php esc_html_e( 'Aktiv', 'sgnl-core' ); ?></strong> · <?php echo esc_html( sprintf( /* translators: %s: Adresse */ __( 'Absender ist überall %s', 'sgnl-core' ), $s['name'] . ' <' . $s['absender'] . '>' ) ); ?>
			<?php echo ! empty( $st['ok'] ) ? ' · ' . esc_html( sprintf( /* translators: %s: Datum */ __( 'zuletzt erfolgreich um den %s Uhr', 'sgnl-core' ), wp_date( 'd.m.Y, H:i', $st['ok'] ) ) ) : ''; ?>
		<?php else : ?>
			<strong style="color:#996800">● <?php esc_html_e( 'Nicht eingerichtet', 'sgnl-core' ); ?></strong> · <?php esc_html_e( 'Mails gehen über den Webserver.', 'sgnl-core' ); ?>
			<?php echo '' !== $s['secret'] && '' === sgnl_mail_secret() ? ' ' . esc_html__( 'Der gespeicherte Schlüssel ist nicht mehr lesbar (Sicherheitsschlüssel in der wp-config.php geändert?) – bitte neu eintragen.', 'sgnl-core' ) : ''; ?>
		<?php endif; ?>
	</p>
	<?php if ( ! $ready && sgnl_mail_chat_credentials() ) : ?>
		<form method="post" class="notice notice-info inline" style="padding:12px"><?php wp_nonce_field( 'sgnl_mail' ); ?>
			<p style="margin-top:0"><?php esc_html_e( 'Im Chat sind schon Zugangsdaten für Microsoft 365 hinterlegt. Du kannst sie hierher übernehmen und musst nichts neu eintippen.', 'sgnl-core' ); ?></p>
			<button class="button button-primary" name="sgnl_mail_aktion" value="chat"><?php esc_html_e( 'Zugangsdaten aus dem Chat übernehmen', 'sgnl-core' ); ?></button>
		</form>
	<?php endif; ?>
	<form method="post"><?php wp_nonce_field( 'sgnl_mail' ); ?>
		<h2><?php esc_html_e( 'Absender', 'sgnl-core' ); ?></h2>
		<table class="form-table" role="presentation"><tbody>
			<tr><th scope="row"><label for="sgnl-mail-absender"><?php esc_html_e( 'Absenderadresse', 'sgnl-core' ); ?></label></th><td><input type="email" id="sgnl-mail-absender" name="sgnl_mail[absender]" value="<?php echo esc_attr( $s['absender'] ); ?>" class="regular-text" placeholder="no-reply@sgnl.de" required>
				<p class="description"><?php esc_html_e( 'Muss ein Postfach in Microsoft 365 sein (auch ein freigegebenes). Antworten gehen weiter an die Adresse, die das jeweilige Formular vorgibt.', 'sgnl-core' ); ?></p></td></tr>
			<tr><th scope="row"><label for="sgnl-mail-name"><?php esc_html_e( 'Absendername', 'sgnl-core' ); ?></label></th><td><input type="text" id="sgnl-mail-name" name="sgnl_mail[name]" value="<?php echo esc_attr( $raw['name'] ?? '' ); ?>" class="regular-text" placeholder="<?php echo esc_attr( $s['name'] ); ?>"></td></tr>
		</tbody></table>
		<h2><?php esc_html_e( 'Zugangsdaten (App-Registrierung in Entra)', 'sgnl-core' ); ?></h2>
		<table class="form-table" role="presentation"><tbody>
			<tr><th scope="row"><label for="sgnl-mail-tenant"><?php esc_html_e( 'Verzeichnis-ID (Tenant)', 'sgnl-core' ); ?></label></th><td><input type="text" id="sgnl-mail-tenant" name="sgnl_mail[tenant]" value="<?php echo esc_attr( $s['tenant'] ); ?>" class="regular-text code" autocomplete="off" required></td></tr>
			<tr><th scope="row"><label for="sgnl-mail-client"><?php esc_html_e( 'Anwendungs-ID (Client)', 'sgnl-core' ); ?></label></th><td><input type="text" id="sgnl-mail-client" name="sgnl_mail[client]" value="<?php echo esc_attr( $s['client'] ); ?>" class="regular-text code" autocomplete="off" required></td></tr>
			<tr><th scope="row"><label for="sgnl-mail-secret"><?php esc_html_e( 'Geheimer Clientschlüssel', 'sgnl-core' ); ?></label></th><td>
				<?php if ( $const ) : ?>
					<code>SGNL_MAIL_SECRET</code> <?php esc_html_e( 'aus der wp-config.php', 'sgnl-core' ); ?>
				<?php else : ?>
					<input type="password" id="sgnl-mail-secret" name="sgnl_mail[secret]" value="" class="regular-text code" autocomplete="new-password" placeholder="<?php echo esc_attr( '' !== $s['secret'] ? __( 'gespeichert – leer lassen zum Behalten', 'sgnl-core' ) : '' ); ?>">
					<?php if ( '' !== $s['secret'] ) : ?>
						<label><input type="checkbox" name="sgnl_mail[secret_loeschen]" value="1"> <?php esc_html_e( 'löschen (Versand abschalten)', 'sgnl-core' ); ?></label>
					<?php endif; ?>
					<p class="description"><?php esc_html_e( 'Der „Wert“ des Schlüssels, nicht die „Geheime ID“. Wird verschlüsselt gespeichert.', 'sgnl-core' ); ?></p>
				<?php endif; ?>
				</td></tr>
		</tbody></table>
		<p class="description"><?php esc_html_e( 'Die App braucht die Anwendungsberechtigung „Mail.Send“ (Microsoft Graph) mit Administratorzustimmung.', 'sgnl-core' ); ?></p>
		<h2><?php esc_html_e( 'Verhalten', 'sgnl-core' ); ?></h2>
		<p><label><input type="checkbox" name="sgnl_mail[ausweich]" value="1" <?php checked( '1', $s['ausweich'] ); ?>> <?php esc_html_e( 'Klappt Microsoft 365 gerade nicht, die Mail über den Webserver schicken', 'sgnl-core' ); ?></label></p>
		<p><label><input type="checkbox" name="sgnl_mail[gesendet]" value="1" <?php checked( '1', $s['gesendet'] ); ?>> <?php esc_html_e( 'Kopien im Postfach unter „Gesendete Elemente“ ablegen (enthält dann auch Mitgliedsdaten und Bestätigungscodes)', 'sgnl-core' ); ?></label></p>
		<p><button class="button button-primary" name="sgnl_mail_aktion" value="speichern"><?php esc_html_e( 'Speichern und Anmeldung prüfen', 'sgnl-core' ); ?></button></p>
	</form>
	<h2><?php esc_html_e( 'Test-Mail', 'sgnl-core' ); ?></h2>
	<form method="post"><?php wp_nonce_field( 'sgnl_mail' ); ?>
		<p><label class="screen-reader-text" for="sgnl-mail-an"><?php esc_html_e( 'Empfänger', 'sgnl-core' ); ?></label><input type="email" id="sgnl-mail-an" name="sgnl_mail_an" value="<?php echo esc_attr( wp_get_current_user()->user_email ); ?>" class="regular-text" required>
		<button class="button" name="sgnl_mail_aktion" value="test"<?php disabled( ! $ready ); ?>><?php esc_html_e( 'Test-Mail senden', 'sgnl-core' ); ?></button></p>
	</form>
	<?php
	echo '</div>';
}

/* Hinweis im Dashboard, solange der letzte Versand fehlgeschlagen ist */
add_action( 'admin_notices', function () {
	$st = get_option( 'sgnl_mail_status' );
	if ( empty( $st['fehler'] ) || ! current_user_can( 'manage_options' ) || ! sgnl_mail_ready() ) {
		return;
	}
	printf(
		'<div class="notice notice-error"><p><strong>%s</strong> %s <a href="%s">%s</a></p></div>',
		esc_html( sprintf( /* translators: %s: Datum */ __( 'E-Mail-Versand über Microsoft 365 am %s Uhr fehlgeschlagen:', 'sgnl-core' ), wp_date( 'd.m.Y, H:i', (int) $st['fehler'] ) ) ),
		esc_html( $st['text'] ),
		esc_url( sgnl_mail_settings_url() ),
		esc_html__( 'E-Mail-Versand prüfen', 'sgnl-core' )
	);
} );
