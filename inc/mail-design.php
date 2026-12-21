<?php
/**
 * E-Mails im Vereinsdesign (HTML) – gleiches Aussehen wie die Mails des Anmeldeportals.
 *
 * - Mails mit eigenem Aufbau (Tabellen, Code, Knöpfe): sgnl_mail_design().
 * - Alle anderen Mails der Website, die nur aus Text bestehen (WordPress, Contact Form 7 …), bekommen
 *   automatisch denselben Rahmen. Mails, die schon HTML sind, bleiben unverändert.
 * - Der Text ist als Alternative dabei, soweit der Versandweg das kann.
 *
 * Nur Tabellen, Inline-Styles und feste Farben, damit es auch in Outlook passt.
 *
 * @package sgnl-core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rahmen: Logo, Titel, Bahnleine, Inhalt, Vereinsangaben.
 *
 * @param string $title Titel.
 * @param string $inner Inhalt (fertiges HTML).
 * @return string
 */
function sgnl_mail_template( $title, $inner ) {
	$font = "'Lexend',-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
	$wide = "'Lexend Exa','Lexend',Verdana,Geneva,'Segoe UI',Arial,sans-serif";
	$logo = (string) apply_filters( 'sgnl_mail_logo', 'https://sgnl-portal.de/logo.png' );
	$rope = '';
	foreach ( array( '#D7263D', '#D7263D', '#1F44B8', '#8FC9EC', '#1F44B8', '#8FC9EC', '#1F44B8', '#8FC9EC', '#D7263D', '#D7263D' ) as $i => $c ) {
		$rope .= '<td width="10%" height="6" bgcolor="' . $c . '" style="background:' . $c . ';height:6px;font-size:0;line-height:0;border-left:' . ( $i ? '2px solid #ffffff' : '0' ) . ';">&nbsp;</td>';
	}
	$t = esc_html( $title );
	return '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="x-apple-disable-message-reformatting"><meta name="color-scheme" content="light"><title>' . $t . '</title>'
		. '<!--[if mso]><style>body, table, td, a, h1, p, div { font-family: Arial, sans-serif !important; }</style><![endif]--></head>'
		. '<body style="margin:0;padding:0;background:#EEF5FA;font-family:' . $font . ';color:#2F3D55;">'
		. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#EEF5FA" style="background:#EEF5FA;padding:28px 12px;"><tr><td align="center">'
		. '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;width:100%;">'
		. '<tr><td bgcolor="#ffffff" style="background:#ffffff;border-radius:18px 18px 0 0;padding:20px 28px;border-bottom:1px solid #DCE6F0;"><img src="' . esc_url( $logo ) . '" alt="SG Neptun Lampertheim" width="150" height="44" style="height:44px;width:150px;max-width:100%;display:block;border:0;"></td></tr>'
		. '<tr><td bgcolor="#0B2A5B" style="background:#0B2A5B;padding:30px 32px 26px;"><div style="font-family:' . $wide . ';font-size:11px;font-weight:600;color:#8FC9EC;letter-spacing:0.18em;text-transform:uppercase;">SG Neptun Lampertheim</div>'
		. '<h1 style="margin:10px 0 0;font-family:' . $wide . ';color:#ffffff;font-size:24px;line-height:1.25;font-weight:600;">' . $t . '</h1></td></tr>'
		. '<tr><td style="padding:0;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;"><tr>' . $rope . '</tr></table></td></tr>'
		. '<tr><td bgcolor="#ffffff" style="background:#ffffff;padding:32px 32px 26px;"><div style="font-size:15px;line-height:1.7;color:#2F3D55;word-break:break-word;">' . $inner . '</div></td></tr>'
		. '<tr><td bgcolor="#071D40" style="background:#071D40;padding:22px 32px 24px;border-radius:0 0 18px 18px;"><div style="font-family:' . $wide . ';color:#ffffff;font-size:12px;font-weight:600;letter-spacing:0.14em;text-transform:uppercase;">SG Neptun Lampertheim e.V.</div>'
		. '<div style="margin-top:6px;font-size:13.5px;line-height:1.7;color:#C7D4E8;">Sophie-Scholl-Str. 53 · 68623 Lampertheim<br><a href="https://sgnl.de" style="color:#8FC9EC;text-decoration:none;font-weight:600;">sgnl.de</a></div></td></tr>'
		. '<tr><td style="text-align:center;padding:18px 12px 4px;font-size:12px;color:#5B6B83;line-height:1.6;">Diese E-Mail wurde automatisch erstellt.<br>© ' . esc_html( wp_date( 'Y' ) ) . ' SG Neptun Lampertheim e.V.</td></tr>'
		. '</table></td></tr></table></body></html>';
}

/**
 * Text als HTML: Absätze, Zeilenumbrüche, anklickbare Links.
 *
 * @param string $text Text.
 * @return string
 */
function sgnl_mail_text_html( $text ) {
	$text = trim( str_replace( array( "\r\n", "\r" ), "\n", (string) $text ) );
	$out  = '';
	foreach ( preg_split( '/\n{2,}/', $text ) as $abs ) {
		// WordPress setzt Links in spitze Klammern: <https://…>
		$teile = preg_split( '~<?(https?://[^\s<>"]+)>?~i', $abs, -1, PREG_SPLIT_DELIM_CAPTURE );
		$html  = '';
		foreach ( $teile as $i => $s ) {
			if ( $i % 2 ) {
				$url   = rtrim( $s, '.,;:!?)' );
				$html .= '<a href="' . esc_url( $url ) . '" style="color:#1F44B8;font-weight:600;">' . esc_html( $url ) . '</a>' . esc_html( substr( $s, strlen( $url ) ) );
			} else {
				$html .= esc_html( $s );
			}
		}
		$out .= '<p style="margin:0 0 16px;">' . nl2br( $html ) . '</p>';
	}
	return $out;
}

/**
 * Tabelle mit Überschrift.
 *
 * @param string  $title Überschrift ('' = keine).
 * @param array[] $rows  [ [ Bezeichnung, Wert ], … ].
 * @return string
 */
function sgnl_mail_table( $title, array $rows ) {
	$h = '' !== $title ? '<div style="margin:24px 0 8px;font-size:16px;font-weight:600;color:#0B2A5B;">' . esc_html( $title ) . '</div>' : '';
	$h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;border-collapse:separate;border-spacing:0;margin:0 0 20px;border:1px solid #DCE6F0;border-radius:12px;overflow:hidden;">';
	foreach ( array_values( $rows ) as $i => $r ) {
		$bg  = $i % 2 ? '#F4F8FC' : '#ffffff';
		$css = 'background:' . $bg . ';' . ( $i ? 'border-top:1px solid #DCE6F0;' : '' ) . 'padding:11px 16px;vertical-align:top;';
		$h  .= '<tr><td bgcolor="' . $bg . '" style="' . $css . 'width:38%;color:#5B6B83;font-size:13.5px;font-weight:600;">' . esc_html( $r[0] ) . '</td><td bgcolor="' . $bg . '" style="' . $css . 'color:#0B2A5B;font-size:15px;font-weight:500;">' . nl2br( esc_html( (string) $r[1] ) ) . '</td></tr>';
	}
	return $h . '</table>';
}

/**
 * Hinweiskasten.
 *
 * @param string $html Inhalt (HTML).
 * @param string $art  info|success|warning.
 * @return string
 */
function sgnl_mail_box( $html, $art = 'info' ) {
	$p = array( 'info' => array( '#E8F4FA', '#0B86B5', '#0A5C7E' ), 'success' => array( '#E7F6EF', '#13895B', '#0B5E3D' ), 'warning' => array( '#FFF7E0', '#E0A100', '#7A5300' ) );
	$c = $p[ $art ] ?? $p['info'];
	return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:20px 0;border-collapse:separate;"><tr><td bgcolor="' . $c[0] . '" style="background:' . $c[0] . ';padding:15px 18px;border-radius:12px;border-left:4px solid ' . $c[1] . ';color:' . $c[2] . ';font-size:14.5px;line-height:1.6;">' . $html . '</td></tr></table>';
}

/**
 * Runder Vereins-Knopf.
 *
 * @param string $text Beschriftung.
 * @param string $url  Adresse.
 * @return string
 */
function sgnl_mail_button( $text, $url ) {
	return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center" style="margin:26px auto;"><tr><td align="center" bgcolor="#1F44B8" style="background:#1F44B8;border-radius:999px;"><a href="' . esc_url( $url ) . '" style="display:inline-block;padding:14px 30px;color:#ffffff;text-decoration:none;border-radius:999px;font-weight:600;font-size:15px;">' . esc_html( $text ) . '</a></td></tr></table>';
}

/**
 * Mail im Vereinsdesign verschicken (über wp_mail und damit über den zentralen Versand).
 *
 * @param string|string[] $to      Empfänger.
 * @param string          $subject Betreff.
 * @param string          $title   Titel im Kopf der Mail.
 * @param string          $inner   Inhalt (HTML).
 * @param string          $text    Derselbe Inhalt als Text.
 * @param string[]        $headers Kopfzeilen.
 * @param string[]        $files   Anhänge.
 * @return bool
 */
function sgnl_mail_design( $to, $subject, $title, $inner, $text, array $headers = array(), array $files = array() ) {
	$GLOBALS['sgnl_mail_html'] = sgnl_mail_template( $title, $inner );
	$ok = wp_mail( $to, $subject, $text, $headers, $files );
	unset( $GLOBALS['sgnl_mail_html'] );
	return (bool) $ok;
}

/* Textmails bekommen beim Versand den Rahmen, der Text bleibt als Alternative erhalten. */
add_action( 'phpmailer_init', function ( $mail ) {
	$html = $GLOBALS['sgnl_mail_html'] ?? '';
	unset( $GLOBALS['sgnl_mail_html'] );
	if ( 'text/plain' !== strtolower( (string) $mail->ContentType ) || '' !== (string) $mail->AltBody || '' === trim( (string) $mail->Body ) ) {
		return;
	}
	if ( '' === $html ) {
		if ( ! apply_filters( 'sgnl_mail_design_auto', true, $mail ) ) {
			return;
		}
		// „[SG Neptun Lampertheim] Passwort zurücksetzen“ → der Vereinsname steht schon im Kopf
		$title = trim( preg_replace( '/^\[[^\]]*\]\s*/u', '', (string) $mail->Subject ) );
		$html  = sgnl_mail_template( '' !== $title ? $title : (string) $mail->Subject, sgnl_mail_text_html( $mail->Body ) );
	}
	$text = $mail->Body;
	$mail->isHTML( true );
	$mail->Body    = $html;
	$mail->AltBody = $text;
}, 1 );
