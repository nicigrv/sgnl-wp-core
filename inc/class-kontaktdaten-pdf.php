<?php
/**
 * PDF „Änderung der Mitgliedsdaten“ – eine Online-Meldung als ausgefülltes Formular
 * (zum Ablegen oder Ausdrucken). Nutzt den kleinen PDF-Schreiber des Terminplans.
 *
 * @package sgnl-core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SGNL_Kontaktdaten_PDF extends SGNL_Events_PDF {

	/**
	 * PDF einer Meldung.
	 *
	 * @param int $id Meldung.
	 * @return string
	 */
	public static function meldung( $id ) {
		$pdf   = new self();
		$navy  = '#0B2A5B';
		$text  = '#2F3D55';
		$muted = '#5B6B83';
		$water = '#EEF5FA';
		$line  = '#DCE6F0';
		$club  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$d     = sgnl_kd_data( $id );
		$x0    = self::M;
		$tw    = self::W - 2 * self::M;
		$lw    = 150;
		$fs    = 10;
		$lead  = 13.5;
		$bottom = self::H - 60;
		$y     = 0;
		$eing  = get_the_date( 'd.m.Y, H:i', $id ) . ' Uhr';

		$new_page = function ( $first ) use ( $pdf, $club, $id, $eing, $x0, $tw, $navy, $muted, &$y ) {
			$pdf->add_page();
			if ( $first ) {
				$pdf->rect( 0, 0, self::W, 96, $navy );
				$pdf->text( $x0, 46, self::enc( 'Änderung der Mitgliedsdaten' ), 22, true, '#FFFFFF' );
				$pdf->text( $x0, 66, self::enc( $club ), 10.5, false, '#8FC9EC' );
				$nr = 'Meldung Nr. ' . $id;
				$pdf->text( self::W - self::M - self::tw( self::enc( $nr ), true, 10 ), 46, self::enc( $nr ), 10, true, '#FFFFFF' );
				$e = 'Eingang: ' . $eing;
				$pdf->text( self::W - self::M - self::tw( self::enc( $e ), false, 9 ), 66, self::enc( $e ), 9, false, '#FFFFFF' );
				$seg = array( '#D7263D', '#D7263D', '#1F44B8', '#8FC9EC', '#1F44B8', '#8FC9EC', '#1F44B8', '#8FC9EC', '#D7263D', '#D7263D' );
				$sw  = self::W / ( count( $seg ) * 6 );
				for ( $i = 0; $i < count( $seg ) * 6; $i++ ) {
					$pdf->rect( $i * $sw, 96, $sw * 0.82, 4, $seg[ (int) floor( $i / 6 ) ] );
				}
				$y = 126;
			} else {
				$pdf->text( $x0, 34, self::enc( $club . ' – Änderung der Mitgliedsdaten' ), 9, true, $navy );
				$nr = 'Meldung Nr. ' . $id;
				$pdf->text( self::W - self::M - self::tw( self::enc( $nr ), false, 8 ), 34, self::enc( $nr ), 8, false, $muted );
				$pdf->hline( $x0, $x0 + $tw, 42, '#DCE6F0', 0.8 );
				$y = 58;
			}
		};

		$new_page( true );

		$secs     = sgnl_kd_sections( $d );
		$pruefung = sgnl_kd_pruefung_rows( $id );
		if ( $pruefung ) {
			$secs[] = array( 'title' => 'Prüfung', 'rows' => $pruefung );
		}
		foreach ( $secs as $sec ) {
			$rows = array();
			foreach ( $sec['rows'] as $r ) {
				$label = self::wrap( self::enc( $r[0] ), false, 9, $lw - 14 );
				$value = self::wrap( self::enc( (string) $r[1] ), false, $fs, $tw - $lw - 10 );
				$rows[] = array( $label, $value, false, max( count( $label ), count( $value ) ) * $lead + 10 );
			}
			// Überschrift nicht allein am Seitenende.
			if ( $y + 22 + ( $rows ? $rows[0][3] : 0 ) > $bottom ) {
				$new_page( false );
			}
			$pdf->rect( $x0, $y, $tw, 22, $water );
			$pdf->text( $x0 + 8, $y + 14.8, self::enc( $sec['title'] ), 10.5, true, $navy );
			$y += 22;
			foreach ( $rows as $r ) {
				list( $label, $value, $bold, $h ) = $r;
				if ( $y + $h > $bottom ) {
					$new_page( false );
				}
				foreach ( $label as $i => $l ) {
					$pdf->text( $x0 + 8, $y + 15 + $i * $lead, $l, 9, false, $muted );
				}
				foreach ( $value as $i => $l ) {
					$pdf->text( $x0 + $lw, $y + 15 + $i * $lead, $l, $fs, $bold, $text );
				}
				$y += $h;
				$pdf->hline( $x0, $x0 + $tw, $y, $line, 0.6 );
			}
			$y += 16;
		}

		// Kästchen für den Verein.
		$status = get_post_meta( $id, '_sgnl_kd_status', true );
		$t      = (int) get_post_meta( $id, '_sgnl_kd_erledigt', true );
		$von    = (string) get_post_meta( $id, '_sgnl_kd_erledigt_von', true );
		$notiz  = (string) get_post_meta( $id, '_sgnl_kd_notiz', true );
		$nl     = '' !== trim( $notiz ) ? self::wrap( self::enc( $notiz ), false, 9.5, $tw - 24 ) : array();
		$box_h  = 86 + count( $nl ) * 13;
		if ( $y + $box_h > $bottom ) {
			$new_page( false );
		}
		$y += 4;
		$pdf->rect( $x0, $y, $tw, $box_h, '#F6F8FB' );
		$pdf->rect( $x0, $y, 4, $box_h, $navy );
		$pdf->text( $x0 + 14, $y + 20, self::enc( 'Bearbeitung im Verein' ), 10.5, true, $navy );
		$fy = $y + 52;
		$pdf->text( $x0 + 14, $fy, self::enc( 'Übernommen am:' ), 9, false, $muted );
		$pdf->hline( $x0 + 92, $x0 + 230, $fy + 3, '#9FB0C6', 0.6 );
		$pdf->text( $x0 + 250, $fy, self::enc( 'von:' ), 9, false, $muted );
		$pdf->hline( $x0 + 274, $x0 + $tw - 14, $fy + 3, '#9FB0C6', 0.6 );
		if ( 'erledigt' === $status && $t ) {
			$pdf->text( $x0 + 96, $fy - 2, self::enc( wp_date( 'd.m.Y', $t ) ), 10, true, $text );
			if ( '' !== $von ) {
				$pdf->text( $x0 + 278, $fy - 2, self::enc( $von ), 10, true, $text );
			}
		}
		if ( $nl ) {
			$pdf->text( $x0 + 14, $fy + 22, self::enc( 'Notiz:' ), 9, false, $muted );
			foreach ( $nl as $i => $l ) {
				$pdf->text( $x0 + 14, $fy + 36 + $i * 13, $l, 9.5, false, $text );
			}
		}

		// Fußzeilen.
		$total = count( $pdf->pages );
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$foot  = 'Online übermittelt über das Formular „Kontaktdaten ändern“ auf ' . $host . ' am ' . $eing . ( $pruefung ? ' – per E-Mail-Code bestätigt.' : ' – ohne Unterschrift.' );
		foreach ( $pdf->pages as $i => $pg ) {
			$pdf->p = $i;
			$pdf->hline( $x0, self::W - self::M, self::H - 38, $line, 0.6 );
			$pdf->text( $x0, self::H - 24, self::enc( $foot ), 7.5, false, $muted );
			$label = 'Seite ' . ( $i + 1 ) . ' von ' . $total;
			$pdf->text( self::W - self::M - self::tw( self::enc( $label ), false, 7.5 ), self::H - 24, self::enc( $label ), 7.5, false, $muted );
		}

		return $pdf->output( 'Änderung der Mitgliedsdaten – ' . trim( ( $d['vorname'] ?? '' ) . ' ' . ( $d['nachname'] ?? '' ) ) );
	}
}
