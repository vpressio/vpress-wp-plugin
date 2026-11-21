<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The SplFileObject reader must parse exactly as the fopen()/fgetcsv()
 * code it replaced: same records, same byte offsets, same end of file. The
 * reference implementations below are that code, verbatim apart from the
 * explicit escape character (its default value, named for PHP 8.4).
 */
final class CsvReaderTest extends TestCase {

	/** fgetcsv() with its defaults spelled out. */
	private static function ref_fgetcsv( $handle ) {
		return fgetcsv( $handle, 0, ',', '"', '\\' );
	}

	/** vpress_import_read_header() before SplFileObject. */
	private static function ref_read_header( string $path ) {
		$handle = fopen( $path, 'r' );
		$sample   = fread( $handle, 64 * KB_IN_BYTES );
		$encoding = vpress_import_detect_encoding( (string) $sample );
		rewind( $handle );
		$bom = fread( $handle, 3 );
		if ( $bom !== "\xEF\xBB\xBF" ) {
			rewind( $handle );
		}
		$header = self::ref_fgetcsv( $handle );
		if ( ! $header || count( array_filter( $header ) ) === 0 ) {
			fclose( $handle );
			return 'invalid_header';
		}
		if ( $encoding !== 'UTF-8' ) {
			$header = array_map(
				function ( $v ) use ( $encoding ) {
					return iconv( $encoding, 'UTF-8//TRANSLIT', (string) $v );
				},
				$header
			);
		}
		$data_offset = ftell( $handle );
		fclose( $handle );
		return array( $header, $encoding, $data_offset );
	}

	/** vpress_import_parse_slice() before SplFileObject. */
	private static function ref_parse_slice( string $path, int $offset, string $encoding, int $column_count, int $max_rows ): array {
		$handle = fopen( $path, 'r' );
		fseek( $handle, $offset );
		$rows = array();
		$eof  = false;
		while ( count( $rows ) < $max_rows ) {
			$data = self::ref_fgetcsv( $handle );
			if ( $data === false ) {
				$eof = true;
				break;
			}
			if ( $data === array( null ) ) {
				continue;
			}
			if ( $encoding !== 'UTF-8' ) {
				$data = array_map(
					function ( $v ) use ( $encoding ) {
						return iconv( $encoding, 'UTF-8//TRANSLIT', (string) $v );
					},
					$data
				);
			}
			$rows[] = array_slice( array_pad( $data, $column_count, '' ), 0, $column_count );
		}
		$new_offset = ftell( $handle );
		fclose( $handle );
		return array( 'rows' => $rows, 'offset' => (int) $new_offset, 'eof' => $eof );
	}

	public static function files(): array {
		$long = str_repeat( 'x', 20000 );
		$many = "id,valor\n";
		for ( $i = 1; $i <= 3000; $i++ ) {
			$many .= $i . ',"' . str_repeat( 'v', $i % 37 ) . ( 0 === $i % 250 ? "\n" : '' ) . "\"\n" . ( 0 === $i % 97 ? "\n" : '' );
		}
		return array(
			'trailing newline'       => array( "a,b\n1,2\n3,4\n" ),
			'no trailing newline'    => array( "a,b\n1,2\n3,4" ),
			'blank lines'            => array( "a,b\n\n1,2\n\n\n3,4\n\n" ),
			'leading blank lines'    => array( "\n\na,b\n1,2\n" ),
			'crlf'                   => array( "a,b\r\n1,2\r\n3,4\r\n" ),
			'bom'                    => array( "\xEF\xBB\xBFa,b\n1,2\n" ),
			'quoted line breaks'     => array( "a,b\n\"multi\nline\",2\n\"q\"\"uote\",3\n" ),
			'backslash escapes'      => array( "a,b\n\"back\\\\\",x\n\"es\\\"c\",y\n" ),
			'windows-1252'           => array( "nombre,estado\nGarc\xEDa,Le\xF3n\n" ),
			'ragged rows'            => array( "a,b,c\n1\n1,2,3,4,5\n,,\n" ),
			'header only'            => array( "a,b\n" ),
			'header without newline' => array( 'a,b' ),
			'empty file'             => array( '' ),
			'only a blank line'      => array( "\n" ),
			'empty header cells'     => array( ",,\n1,2,3\n" ),
			'lines over the buffer'  => array( "a,b\n$long,1\n2,$long\n" ),
			'3000 rows'              => array( $many ),
		);
	}

	private static function fixture( string $contents ): string {
		return vpress_test_csv( $contents );
	}

	#[DataProvider( 'files' )]
	public function test_records_and_offsets_match_fgetcsv( string $contents ): void {
		$path   = self::fixture( $contents );
		$handle = fopen( $path, 'r' );
		$file   = vpress_csv_open( $path );

		do {
			$expected = self::ref_fgetcsv( $handle );
			$actual   = vpress_csv_read( $file );
			$this->assertSame( $expected, $actual );
			$this->assertSame( ftell( $handle ), $file->ftell() );
		} while ( false !== $expected );

		// And it stays at the end.
		$this->assertFalse( vpress_csv_read( $file ) );
		fclose( $handle );
	}

	#[DataProvider( 'files' )]
	public function test_header_and_every_slicing_match_the_fgetcsv_importer( string $contents ): void {
		$path     = self::fixture( $contents );
		$expected = self::ref_read_header( $path );
		$actual   = vpress_import_read_header( $path );

		if ( ! is_array( $expected ) ) {
			$this->assertInstanceOf( WP_Error::class, $actual );
			$this->assertSame( $expected, $actual->get_error_code() );
			return;
		}
		$this->assertSame( $expected, $actual );

		list( $header, $encoding, $offset ) = $actual;
		foreach ( array( 1, 2, 3, 7, 5000 ) as $max_rows ) {
			$at = $offset;
			do {
				$want = self::ref_parse_slice( $path, $at, $encoding, count( $header ), $max_rows );
				$got  = vpress_import_parse_slice( $path, $at, $encoding, count( $header ), $max_rows );
				$this->assertSame( $want, $got, "max_rows $max_rows from byte $at" );
				$at = $got['offset'];
			} while ( ! $got['eof'] );
		}
	}

	public function test_a_missing_file_is_reported_not_warned_about(): void {
		$missing = $GLOBALS['vpress_test_upload_dir'] . '/no-such-file.csv';

		$this->assertNull( vpress_csv_open( $missing ) );
		$this->assertNull( vpress_csv_open( sys_get_temp_dir() ) );
		$this->assertSame( 'tmp_read_failed', vpress_import_read_header( $missing )->get_error_code() );
		$this->assertSame( 'tmp_read_failed', vpress_import_parse_slice( $missing, 0, 'UTF-8', 1, 10 )->get_error_code() );
		$this->assertFalse( vpress_import_looks_like_html( $missing ) );
	}

	public function test_html_sniffing_reads_the_first_bytes(): void {
		$this->assertTrue( vpress_import_looks_like_html( self::fixture( "\xEF\xBB\xBF \n<!DOCTYPE html><html>" ) ) );
		$this->assertTrue( vpress_import_looks_like_html( self::fixture( '<HTML lang="es">' ) ) );
		$this->assertFalse( vpress_import_looks_like_html( self::fixture( "a,b\n<html>,1\n" ) ) );
		$this->assertFalse( vpress_import_looks_like_html( self::fixture( '' ) ) );
	}
}
