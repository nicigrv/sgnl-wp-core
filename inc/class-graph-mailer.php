<?php
/**
 * PHPMailer, der über Microsoft 365 (Graph) statt über den Webserver sendet.
 *
 * wp_mail() bereitet jede Mail wie gewohnt vor (Empfänger, Kopien, Antwortadresse, Anhänge) und ruft dann
 * send() auf – erst dort greift diese Klasse ein. Deshalb funktionieren alle Plugins ohne Anpassung.
 *
 * @package sgnl-core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SGNL_Graph_Mailer extends PHPMailer\PHPMailer\PHPMailer {

	/** @var string Inhaltstyp, bevor PHPMailer ihn beim Vorbereiten ändert */
	private $typ = '';

	/** @var string Ursprünglicher Versandweg (für den Ausweichweg) */
	private $weg = 'mail';

	/** Vorbereiten: überall die zentrale Absenderadresse verwenden */
	public function preSend() {
		if ( ! sgnl_mail_ready() ) {
			return parent::preSend();
		}
		$s    = sgnl_mail_settings();
		$von  = (string) $this->From;
		$name = (string) $this->FromName;
		// Hatte die Mail einen fremden Absender (z. B. den Besucher eines Formulars), bleibt er als Antwortadresse erhalten.
		if ( ! $this->getReplyToAddresses() && is_email( $von ) && ! sgnl_mail_own_domain( $von ) ) {
			$this->addReplyTo( $von, $name );
		}
		$this->From     = $s['absender'];
		$this->FromName = $s['name'];
		$this->Sender   = $s['absender'];
		$this->typ      = strtolower( (string) $this->ContentType );
		$this->weg      = $this->Mailer;
		$this->Mailer   = 'sendmail'; // damit An, Betreff und Bcc in den Kopfzeilen stehen (nur für den MIME-Weg nötig)
		return parent::preSend();
	}

	/** Senden: über Graph, bei Fehlern je nach Einstellung über den normalen Weg */
	public function postSend() {
		if ( ! sgnl_mail_ready() ) {
			return parent::postSend();
		}
		$res = false !== strpos( $this->typ, 'multipart/' )
			? sgnl_mail_graph_send( base64_encode( $this->getSentMIMEMessage() ), 'text/plain' ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			: sgnl_mail_graph_send( wp_json_encode( $this->graph_json() ), 'application/json' );
		if ( true === $res ) {
			sgnl_mail_note( '' );
			return true;
		}
		$err = $res->get_error_message();
		sgnl_mail_note( $err );
		if ( '1' === sgnl_mail_settings()['ausweich'] && empty( $GLOBALS['sgnl_mail_test'] ) ) {
			$this->Mailer      = $this->weg;
			$this->ContentType = $this->typ;
			if ( parent::preSend() && parent::postSend() ) {
				return true;
			}
		}
		$this->setError( $err );
		throw new PHPMailer\PHPMailer\Exception( $err ); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/** Mail im Format von Graph */
	private function graph_json() {
		$adr  = function ( array $list ) {
			return array_values( array_map( function ( $a ) {
				$e = array( 'address' => $a[0] );
				if ( '' !== (string) ( $a[1] ?? '' ) ) {
					$e['name'] = $a[1];
				}
				return array( 'emailAddress' => $e );
			}, $list ) );
		};
		$html = false !== strpos( $this->typ, 'html' ) || '' !== (string) $this->AltBody;
		$msg  = array(
			'subject'      => (string) $this->Subject,
			'body'         => array( 'contentType' => $html ? 'HTML' : 'Text', 'content' => (string) $this->Body ),
			'from'         => array( 'emailAddress' => array( 'address' => $this->From, 'name' => $this->FromName ) ),
			'toRecipients' => $adr( $this->getToAddresses() ),
		);
		foreach ( array( 'ccRecipients' => $this->getCcAddresses(), 'bccRecipients' => $this->getBccAddresses(), 'replyTo' => $this->getReplyToAddresses() ) as $k => $list ) {
			if ( $list ) {
				$msg[ $k ] = $adr( $list );
			}
		}
		// Graph erlaubt nur eigene Kopfzeilen, die mit „X-“ beginnen (höchstens 5).
		foreach ( $this->getCustomHeaders() as $h ) {
			if ( 0 === stripos( $h[0], 'x-' ) && count( $msg['internetMessageHeaders'] ?? array() ) < 5 ) {
				$msg['internetMessageHeaders'][] = array( 'name' => $h[0], 'value' => trim( (string) $h[1] ) );
			}
		}
		foreach ( $this->getAttachments() as $a ) {
			$raw = $a[5] ? $a[0] : file_get_contents( $a[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$att = array(
				'@odata.type'  => '#microsoft.graph.fileAttachment',
				'name'         => '' !== (string) $a[2] ? $a[2] : $a[1],
				'contentType'  => $a[4],
				'contentBytes' => base64_encode( (string) $raw ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			);
			if ( 'inline' === $a[6] ) {
				$att['isInline']  = true;
				$att['contentId'] = $a[7];
			}
			$msg['attachments'][] = $att;
		}
		return array( 'message' => $msg, 'saveToSentItems' => '1' === sgnl_mail_settings()['gesendet'] );
	}
}
