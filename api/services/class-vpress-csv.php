<?php
/**
 * Seekable CSV reading for the importers.
 *
 * The chunked import parses an uploaded CSV in slices that resume from a byte
 * offset: seek to it, read rows, report where the slice ended. WP_Filesystem
 * has no seek or tell, so the files are read through SplFileObject, with
 * exactly the rules fgetcsv() applied before. Plain functions, no hooks.
 *
 * @package Vpress
 */

defined( 'ABSPATH' ) || exit;

/**
 * Opens $path for reading CSV, or returns null when it cannot be opened.
 *
 * Comma, double quote and backslash escape: fgetcsv()'s defaults, spelled
 * out because PHP 8.4 deprecates relying on the default escape character.
 *
 * @param string $path Local file.
 * @return SplFileObject|null
 */
function vpress_csv_open( $path ): ?SplFileObject {
	try {
		$file = new SplFileObject( (string) $path, 'r' );
	} catch ( RuntimeException | LogicException $e ) {
		return null;
	}
	$file->setCsvControl( ',', '"', '\\' );
	return $file;
}

/**
 * The next CSV record, or false at the end of the file, as fgetcsv() returns.
 *
 * SplFileObject::fgetcsv() reports the end of a file that ends with a line
 * break as one more empty record, array( null ), before it returns false. A
 * real blank line consumes at least its line break, so a record that read no
 * bytes is that end marker, not data.
 *
 * @param SplFileObject $file Open file.
 * @return array|false
 */
function vpress_csv_read( SplFileObject $file ) {
	$start = $file->ftell();
	$row   = $file->fgetcsv();
	if ( ! is_array( $row ) || $file->ftell() === $start ) {
		return false;
	}
	return $row;
}
