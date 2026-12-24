<?php
/**
 * Terminplan als PDF – kleiner eigener PDF-Schreiber (ohne Bibliothek, ohne Composer).
 *
 * Standard: A4 hochkant, Schrift Helvetica (in jedem PDF-Programm vorhanden), Umlaute über WinAnsi.
 * Der Terminplan ist A4 quer und bettet die Vereinsschrift Lexend und das Logo ein (assets/pdf).
 *
 * @package sgnl-core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SGNL_Events_PDF {

	const W = 595.28;
	const H = 841.89;
	const M = 40;

	/** Zeichenbreiten (1/1000 em) für Zeichen 32–255 in WinAnsi */
	const WIDTHS = array(
		'r' => array(278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584,761,556,0,222,556,333,1000,556,556,333,1000,667,333,1000,0,611,0,0,222,222,333,333,350,556,1000,333,1000,500,333,944,0,500,667,278,333,556,556,556,556,260,556,333,737,370,556,584,333,737,333,400,584,333,333,333,556,537,278,333,333,365,556,834,834,834,611,667,667,667,667,667,667,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,556,556,556,556,556,556,889,500,556,556,556,556,278,278,278,278,556,556,556,556,556,556,556,584,611,556,556,556,556,500,556,500),
		'b' => array(278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,611,611,389,556,333,611,556,778,556,556,500,389,280,389,584,761,556,0,278,556,500,1000,556,556,333,1000,667,333,1000,0,611,0,0,278,278,500,500,350,556,1000,333,1000,556,333,944,0,500,667,278,333,556,556,556,556,280,556,333,737,370,556,584,333,737,333,400,584,333,333,333,611,556,278,333,333,365,556,834,834,834,611,722,722,722,722,722,722,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,556,556,556,556,556,556,889,556,556,556,556,556,278,278,278,278,611,611,611,611,611,611,611,584,611,611,611,611,611,556,611,556)
	);

	/** @var array Seiten: [ 'ops' => string, 'links' => [] ] */
	protected $pages = array();
	/** @var int */
	protected $p = -1;
	/** @var float Seitenbreite und -höhe */
	protected $pw = self::W;
	protected $ph = self::H;
	/** @var array|null Kennwerte der eingebetteten Schriften (null = Helvetica) */
	protected $fonts = null;
	/** @var array Bilder: Datei => [ w, h, Daten ] */
	protected $images = array();

	/* ---------------- Grundfunktionen ---------------- */

	/**
	 * UTF-8 → WinAnsi.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	public static function enc( $s ) {
		$s = str_replace( array( "\u{2009}", "\u{202F}", "\u{00A0}" ), ' ', (string) $s );
		$o = function_exists( 'iconv' ) ? @iconv( 'UTF-8', 'Windows-1252//TRANSLIT', $s ) : false; // phpcs:ignore
		if ( false === $o && function_exists( 'mb_convert_encoding' ) ) {
			$o = mb_convert_encoding( $s, 'Windows-1252', 'UTF-8' );
		}
		return false === $o ? preg_replace( '/[^\x20-\x7E]/', '?', $s ) : $o;
	}

	/**
	 * UTF-8 → WinAnsi, ohne die wenigen Zeichen, die in der eingebetteten Schrift fehlen (š → s).
	 *
	 * @param string $s Text.
	 * @return string
	 */
	protected static function plain( $s ) {
		return self::enc( strtr( (string) $s, array( 'Š' => 'S', 'š' => 's', 'Ž' => 'Z', 'ž' => 'z', 'Ÿ' => 'Y', 'ƒ' => 'f', '†' => '+', '‡' => '+', '‰' => ' Promille' ) ) );
	}

	/** Seitengröße in pt (vor der ersten Seite setzen) */
	protected function page_size( $w, $h ) {
		$this->pw = $w;
		$this->ph = $h;
	}

	/**
	 * Vereinsschrift Lexend statt Helvetica verwenden.
	 *
	 * @return array|null Kennwerte, null wenn die Dateien fehlen (dann bleibt Helvetica).
	 */
	protected function use_lexend() {
		$dir = SGNL_CORE_DIR . 'assets/pdf/';
		if ( is_readable( $dir . 'fonts.php' ) ) {
			$f = require $dir . 'fonts.php';
			if ( is_readable( $dir . $f['r']['file'] ) && is_readable( $dir . $f['b']['file'] ) ) {
				$this->fonts = $f;
			}
		}
		return $this->fonts;
	}

	/**
	 * Textbreite in pt.
	 *
	 * @param string $s    WinAnsi-Text.
	 * @param bool   $bold Fett.
	 * @param float  $size Größe.
	 * @param array|null $fonts Eingebettete Schriften (use_lexend).
	 * @return float
	 */
	public static function tw( $s, $bold, $size, $fonts = null ) {
		$t = $fonts ? $fonts[ $bold ? 'b' : 'r' ]['widths'] : self::WIDTHS[ $bold ? 'b' : 'r' ];
		$w = 0;
		$n = strlen( $s );
		for ( $i = 0; $i < $n; $i++ ) {
			$c  = ord( $s[ $i ] );
			$w += $c >= 32 ? ( $t[ $c - 32 ] ? $t[ $c - 32 ] : 556 ) : 0;
		}
		return $w * $size / 1000;
	}

	/**
	 * Zeilenumbruch.
	 *
	 * @param string $s    WinAnsi-Text.
	 * @param bool   $bold Fett.
	 * @param float  $size Größe.
	 * @param float  $max  Breite.
	 * @param array|null $fonts Eingebettete Schriften (use_lexend).
	 * @return string[]
	 */
	public static function wrap( $s, $bold, $size, $max, $fonts = null ) {
		$lines = array();
		foreach ( preg_split( '/\r?\n/', trim( $s ) ) as $para ) {
			$line = '';
			foreach ( preg_split( '/ +/', $para ) as $word ) {
				$try = '' === $line ? $word : $line . ' ' . $word;
				if ( self::tw( $try, $bold, $size, $fonts ) <= $max ) {
					$line = $try;
					continue;
				}
				if ( '' !== $line ) {
					$lines[] = $line;
				}
				// Sehr lange Wörter hart trennen.
				while ( self::tw( $word, $bold, $size, $fonts ) > $max && strlen( $word ) > 1 ) {
					$cut = strlen( $word ) - 1;
					while ( $cut > 1 && self::tw( substr( $word, 0, $cut ), $bold, $size, $fonts ) > $max ) {
						$cut--;
					}
					$lines[] = substr( $word, 0, $cut );
					$word    = substr( $word, $cut );
				}
				$line = $word;
			}
			$lines[] = $line;
		}
		return $lines;
	}

	/** Neue Seite */
	public function add_page() {
		$this->pages[] = array( 'ops' => '', 'links' => array() );
		$this->p       = count( $this->pages ) - 1;
	}

	/**
	 * Farbe "#RRGGBB" → "r g b".
	 *
	 * @param string $hex Farbe.
	 * @return string
	 */
	protected static function rgb( $hex ) {
		$hex = ltrim( $hex, '#' );
		return sprintf( '%.3F %.3F %.3F', hexdec( substr( $hex, 0, 2 ) ) / 255, hexdec( substr( $hex, 2, 2 ) ) / 255, hexdec( substr( $hex, 4, 2 ) ) / 255 );
	}

	/**
	 * Rechteck füllen (y von oben gemessen).
	 */
	public function rect( $x, $y, $w, $h, $color ) {
		$this->pages[ $this->p ]['ops'] .= sprintf( "%s rg %.2F %.2F %.2F %.2F re f\n", self::rgb( $color ), $x, $this->ph - $y - $h, $w, $h );
	}

	/**
	 * Linie (waagerecht).
	 */
	public function hline( $x1, $x2, $y, $color, $width = 0.5 ) {
		$this->pages[ $this->p ]['ops'] .= sprintf( "%.2F w %s RG %.2F %.2F m %.2F %.2F l S\n", $width, self::rgb( $color ), $x1, $this->ph - $y, $x2, $this->ph - $y );
	}

	/**
	 * Text (y = Grundlinie, von oben gemessen). Text bereits WinAnsi.
	 */
	public function text( $x, $y, $s, $size, $bold = false, $color = '#2F3D55', $slant = false ) {
		$s = str_replace( array( '\\', '(', ')', "\r" ), array( '\\\\', '\\(', '\\)', '' ), $s );
		$this->pages[ $this->p ]['ops'] .= sprintf( "BT /%s %.2F Tf %s rg 1 0 %.2F 1 %.2F %.2F Tm (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, self::rgb( $color ), $slant ? 0.2 : 0, $x, $this->ph - $y, $s );
	}

	/**
	 * Bild (PNG, RGB 8 Bit ohne Transparenz und ohne Interlacing).
	 */
	public function image( $file, $x, $y, $w, $h ) {
		if ( ! isset( $this->images[ $file ] ) ) {
			$d = is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( "\x89PNG" !== substr( $d, 0, 4 ) || "\x08\x02\x00\x00\x00" !== substr( $d, 24, 5 ) ) {
				return;
			}
			$size = unpack( 'Nw/Nh', substr( $d, 16, 8 ) );
			$idat = '';
			for ( $o = 8; $o + 8 <= strlen( $d ); $o += $len + 12 ) {
				$len = unpack( 'N', substr( $d, $o, 4 ) )[1];
				if ( 'IDAT' === substr( $d, $o + 4, 4 ) ) {
					$idat .= substr( $d, $o + 8, $len );
				}
			}
			$this->images[ $file ] = array( $size['w'], $size['h'], $idat );
		}
		$nr = array_search( $file, array_keys( $this->images ), true ) + 1;
		$this->pages[ $this->p ]['ops'] .= sprintf( "q %.2F 0 0 %.2F %.2F %.2F cm /I%d Do Q\n", $w, $h, $x, $this->ph - $y - $h, $nr );
	}

	/**
	 * Klickbarer Bereich.
	 */
	public function link( $x, $y, $w, $h, $url ) {
		$this->pages[ $this->p ]['links'][] = array( $x, $this->ph - $y - $h, $x + $w, $this->ph - $y, $url );
	}

	/**
	 * Fertiges PDF.
	 *
	 * @param string $title Titel.
	 * @return string
	 */
	public function output( $title ) {
		$objs = array();
		$n    = count( $this->pages );
		// 1 Katalog, 2 Seitenbaum, 3/4 Schriften, 5 Info, danach je Seite: Seite, Inhalt, Links.
		$next  = 6;
		$kids  = array();
		$plan  = array();
		foreach ( $this->pages as $i => $pg ) {
			$pid    = $next++;
			$cid    = $next++;
			$lids   = array();
			foreach ( $pg['links'] as $l ) {
				$lids[] = $next++;
			}
			$kids[] = $pid . ' 0 R';
			$plan[]  = array( $pid, $cid, $lids );
		}
		$objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		$objs[2] = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . '] /Count ' . $n . ' >>';
		$objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
		$objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
		if ( $this->fonts ) {
			foreach ( array( 3 => 'r', 4 => 'b' ) as $oid => $k ) {
				$f    = $this->fonts[ $k ];
				$data = (string) file_get_contents( SGNL_CORE_DIR . 'assets/pdf/' . $f['file'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				$desc = $next++;
				$file = $next++;
				$objs[ $oid ]  = '<< /Type /Font /Subtype /TrueType /BaseFont /' . $f['name'] . ' /Encoding /WinAnsiEncoding /FirstChar 32 /LastChar 255 /Widths [' . implode( ' ', $f['widths'] ) . '] /FontDescriptor ' . $desc . ' 0 R >>';
				$objs[ $desc ] = '<< /Type /FontDescriptor /FontName /' . $f['name'] . ' /Flags 32 /FontBBox [' . implode( ' ', $f['bbox'] ) . '] /ItalicAngle 0 /Ascent ' . $f['ascent'] . ' /Descent ' . $f['descent'] . ' /CapHeight ' . $f['cap'] . ' /StemV ' . $f['stemv'] . ' /FontFile2 ' . $file . ' 0 R >>';
				$z             = function_exists( 'gzcompress' ) ? gzcompress( $data ) : $data;
				$objs[ $file ] = '<< /Length ' . strlen( $z ) . ' /Length1 ' . strlen( $data ) . ( function_exists( 'gzcompress' ) ? ' /Filter /FlateDecode' : '' ) . " >>\nstream\n" . $z . "\nendstream";
			}
		}
		$xobj = '';
		foreach ( array_values( $this->images ) as $i => $im ) {
			$iid          = $next++;
			$xobj        .= sprintf( ' /I%d %d 0 R', $i + 1, $iid );
			$objs[ $iid ] = sprintf( '<< /Type /XObject /Subtype /Image /Width %1$d /Height %2$d /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /FlateDecode /DecodeParms << /Predictor 15 /Colors 3 /BitsPerComponent 8 /Columns %1$d >> /Length %3$d >>', $im[0], $im[1], strlen( $im[2] ) ) . "\nstream\n" . $im[2] . "\nendstream";
		}
		$xobj    = $xobj ? ' /XObject <<' . $xobj . ' >>' : '';
		$objs[5] = '<< /Title ' . self::pdf_string( $title ) . ' /Author ' . self::pdf_string( get_bloginfo( 'name' ) ) . ' /Producer (SG Neptun Funktionen) /CreationDate (D:' . gmdate( 'YmdHis' ) . "Z) >>";
		foreach ( $this->pages as $i => $pg ) {
			list( $pid, $cid, $lids ) = $plan[ $i ];
			$annots = $lids ? ' /Annots [' . implode( ' ', array_map( function ( $id ) {
				return $id . ' 0 R';
			}, $lids ) ) . ']' : '';
			$objs[ $pid ] = sprintf( '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >>%s >> /Contents %d 0 R%s >>', $this->pw, $this->ph, $xobj, $cid, $annots );
			$stream       = function_exists( 'gzcompress' ) ? gzcompress( $pg['ops'] ) : $pg['ops'];
			$filter       = function_exists( 'gzcompress' ) ? ' /Filter /FlateDecode' : '';
			$objs[ $cid ] = '<< /Length ' . strlen( $stream ) . $filter . " >>\nstream\n" . $stream . "\nendstream";
			foreach ( $pg['links'] as $k => $l ) {
				$objs[ $lids[ $k ] ] = sprintf( '<< /Type /Annot /Subtype /Link /Rect [%.2F %.2F %.2F %.2F] /Border [0 0 0] /A << /S /URI /URI %s >> >>', $l[0], $l[1], $l[2], $l[3], self::pdf_string( $l[4], false ) );
			}
		}
		ksort( $objs );
		$out     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = array();
		foreach ( $objs as $id => $body ) {
			$offsets[ $id ] = strlen( $out );
			$out           .= $id . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref = strlen( $out );
		$max  = max( array_keys( $objs ) );
		$out .= "xref\n0 " . ( $max + 1 ) . "\n0000000000 65535 f \n";
		for ( $i = 1; $i <= $max; $i++ ) {
			$out .= sprintf( "%010d 00000 n \n", $offsets[ $i ] ?? 0 );
		}
		$out .= "trailer\n<< /Size " . ( $max + 1 ) . " /Root 1 0 R /Info 5 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
		return $out;
	}

	/**
	 * PDF-Zeichenkette.
	 *
	 * @param string $s   Text (UTF-8).
	 * @param bool   $enc Nach WinAnsi umwandeln.
	 * @return string
	 */
	protected static function pdf_string( $s, $enc = true ) {
		$s = $enc ? self::enc( $s ) : $s;
		return '(' . str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\(', '\\)' ), $s ) . ')';
	}

	/* ---------------- Terminplan ---------------- */

	/**
	 * Zeilen des Terminplans, nach Monaten gruppiert. Ferien über mehrere Monate
	 * stehen in jedem Monat (wie im gedruckten Terminplan des Vereins).
	 *
	 * @param array[] $events Termine (nach Datum sortiert).
	 * @return array Monat "JJJJ-MM" => Termine
	 */
	public static function months( array $events ) {
		$out = array();
		foreach ( array_values( $events ) as $i => $e ) {
			$first = substr( $e['start'], 0, 7 );
			$last  = in_array( 'ferien', (array) ( $e['cat_slugs'] ?? array() ), true ) && ! empty( $e['end'] ) ? substr( $e['end'], 0, 7 ) : $first;
			$m     = $first;
			for ( $n = 0; $n < 12 && $m <= $last; $n++ ) {
				// Fortsetzung: am Monatsanfang einsortieren.
				$out[ $m ][ ( $m === $first ? $e['start'] : $m . '-00' ) . sprintf( '%05d', $i ) ] = $e;
				$m = gmdate( 'Y-m', strtotime( $m . '-01 +1 month UTC' ) );
			}
		}
		ksort( $out );
		foreach ( $out as $m => $list ) {
			ksort( $list );
			$out[ $m ] = array_values( $list );
		}
		return $out;
	}

	/**
	 * Terminplan erzeugen: A4 quer, Aufbau wie der gedruckte Terminplan des Vereins
	 * (Titel und Logo, Tabelle mit Monatsbalken, Fußzeile mit Stand und Version).
	 *
	 * @param array[] $events  Kommende Termine.
	 * @param int     $updated Stand (Zeitstempel).
	 * @param string  $version Version, z. B. "26.18" ('' = ohne).
	 * @return string PDF
	 */
	public static function terminplan( array $events, $updated, $version = '' ) {
		$pdf   = new self();
		$fonts = $pdf->use_lexend();
		$pdf->page_size( self::H, self::W ); // quer
		$navy  = '#0B2A5B';
		$text  = '#2F3D55';
		$muted = '#5B6B83';
		$water = '#E3EEF7';
		$line  = '#DCE6F0';
		$blue  = '#1F44B8';
		$club  = 'SG Neptun Lampertheim';
		$logo  = SGNL_CORE_DIR . 'assets/pdf/logo.png';
		$tw    = function ( $s, $bold, $size ) use ( $fonts ) {
			return self::tw( $s, $bold, $size, $fonts );
		};

		$months = self::months( $events );
		$years  = array_values( array_unique( array_map( function ( $m ) {
			return substr( $m, 0, 4 );
		}, array_keys( $months ) ) ) );
		$title  = 'Terminplan ' . ( $years ? $years[0] . ( count( $years ) > 1 ? '/' . end( $years ) : '' ) : wp_date( 'Y' ) );

		$x0     = 42;
		$x1     = $pdf->pw - 42;
		$width  = $x1 - $x0;
		$pad    = 6;
		$fs     = 9;
		$lead   = 11.5;
		$top    = 70;
		$head   = 18;
		$bottom = $pdf->ph - 48;
		$cols   = array(
			array( 'date', 'Datum', 96 ),
			array( 'title', 'Veranstaltung', 304 ),
			array( 'ort', 'Ort', 118 ),
			array( 'bahn', 'Bahn', 58 ),
			array( 'team', 'Teilnehmer', $width - 576 ),
		);

		// Zeilen vorbereiten.
		$rows  = array();
		$units = 0; // Zeilen in Grundhöhe
		$extra = 0; // Zuschlag für umbrochene Texte
		foreach ( $months as $m => $list ) {
			$rows[] = array( 'month' => $m );
			$units++;
			foreach ( $list as $e ) {
				$bold  = ! empty( $e['hervorheben'] );
				$cells = array();
				$n     = 1;
				foreach ( $cols as $c ) {
					$val            = 'date' === $c[0] ? sgnl_event_date_label( $e ) : (string) $e[ $c[0] ];
					$cells[ $c[0] ] = '' === $val ? array() : self::wrap( self::plain( $val ), $bold, $fs, $c[2] - 2 * $pad, $fonts );
					$n              = max( $n, count( $cells[ $c[0] ] ) );
				}
				$rows[] = array(
					'month'  => '',
					'cells'  => $cells,
					'n'      => $n,
					'bold'   => $bold,
					'slant'  => in_array( 'ferien', (array) ( $e['cat_slugs'] ?? array() ), true ),
					'url'    => (string) ( $e['ausschreibung'] ?? '' ),
				);
				$units++;
				$extra += ( $n - 1 ) * $lead;
			}
		}
		// Zeilenhöhe so wählen, dass ein Jahresplan möglichst auf eine Seite passt.
		$rh = $units ? ( $bottom - $top - $head - $extra ) / $units : 18;
		$rh = $rh < 13 ? 15 : min( 18, $rh );

		$y        = 0;
		$new_page = function () use ( $pdf, $title, $logo, $cols, $x0, $x1, $width, $pad, $navy, $top, $head, &$y ) {
			$pdf->add_page();
			$pdf->text( $x0, 52, self::enc( $title ), 25, true, $navy );
			$pdf->image( $logo, $x1 - 123, 22, 123, 36 );
			$pdf->rect( $x0, $top, $width, $head, $navy );
			$x = $x0;
			foreach ( $cols as $c ) {
				$pdf->text( $x + $pad, $top + 12.2, self::enc( $c[1] ), 9, true, '#FFFFFF' );
				$x += $c[2];
			}
			$y = $top + $head;
		};
		$month_bar = function ( $m, $cont ) use ( $pdf, $years, $x0, $width, $pad, $water, $navy, $rh, &$y ) {
			$pdf->rect( $x0, $y, $width, $rh, $water );
			$label = sgnl_month_name( (int) substr( $m, 5, 2 ) ) . ( count( $years ) > 1 ? ' ' . substr( $m, 0, 4 ) : '' ) . ( $cont ? ' (Fortsetzung)' : '' );
			$pdf->text( $x0 + $pad, $y + $rh / 2 + 3.4, self::enc( $label ), 9.5, true, $navy );
			$y += $rh;
		};

		$new_page();
		if ( ! $rows ) {
			$pdf->text( $x0 + $pad, $y + 24, self::enc( 'Aktuell sind keine Termine eingetragen.' ), 10, false, $muted );
		}

		$month = '';
		foreach ( $rows as $i => $r ) {
			$h = isset( $r['n'] ) ? $rh + ( $r['n'] - 1 ) * $lead : $rh;
			if ( $r['month'] ) {
				$month = $r['month'];
				// Monat nicht allein am Seitenende.
				if ( $y + $rh + $rh + ( $rows[ $i + 1 ]['n'] - 1 ) * $lead > $bottom + 0.1 ) {
					$new_page();
				}
				$month_bar( $month, false );
				continue;
			}
			if ( $y + $h > $bottom + 0.1 ) {
				$new_page();
				$month_bar( $month, true );
			}
			$x = $x0;
			foreach ( $cols as $c ) {
				$link  = 'title' === $c[0] && '' !== $r['url'];
				$color = $link ? $blue : ( 'date' === $c[0] || $r['bold'] ? $navy : $text );
				foreach ( $r['cells'][ $c[0] ] as $li => $l ) {
					$by = $y + $rh / 2 + 3.2 + $li * $lead;
					$pdf->text( $x + $pad, $by, $l, $fs, $r['bold'], $color, 'title' === $c[0] && $r['slant'] );
					if ( $link ) {
						$pdf->link( $x + $pad, $by - 8, $tw( $l, $r['bold'], $fs ), 11, $r['url'] );
					}
				}
				$x += $c[2];
			}
			$y += $h;
			// Feine Linie, außer direkt vor einem Monatsbalken.
			if ( isset( $rows[ $i + 1 ]['n'] ) ) {
				$pdf->hline( $x0, $x1, $y, $line, 0.5 );
			}
		}

		// Fußzeilen.
		$total = count( $pdf->pages );
		$f1    = $pdf->ph - 30;
		$f2    = $pdf->ph - 18;
		$foot  = function ( $s, $align, $fy ) use ( $pdf, $tw, $x0, $x1, $muted ) {
			$s = self::enc( $s );
			$w = $tw( $s, false, 8 );
			$pdf->text( 'r' === $align ? $x1 - $w : ( 'c' === $align ? ( $x0 + $x1 - $w ) / 2 : $x0 ), $fy, $s, 8, false, $muted );
		};
		foreach ( array_keys( $pdf->pages ) as $i ) {
			$pdf->p = $i;
			$foot( $title, 'l', $f1 );
			$foot( '© ' . $club, 'l', $f2 );
			$foot( 'Stand: ' . wp_date( 'd.m.Y', $updated ), 'c', $f2 );
			$foot( 'Seite ' . ( $i + 1 ) . ' von ' . $total, 'r', $f1 );
			if ( '' !== $version ) {
				$foot( 'V. ' . $version, 'r', $f2 );
			}
		}

		return $pdf->output( $title . ' – ' . $club );
	}
}
