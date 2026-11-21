<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Schema-changing endpoints (column delete/rename/type, dataset delete)
 * only ever interpolate guarded identifiers.
 */
final class ColumnOpsTest extends TestCase {

	private FakeWpdb $wpdb;

	protected function setUp(): void {
		vpress_guard_columns_reset();
		$this->wpdb      = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;
		$this->wpdb->on( "/vpresscore_datasets WHERE slug = 'colops' LIMIT 1/", array( array( '1' => '1' ) ) );
		$this->wpdb->on( '/^SHOW COLUMNS FROM `vpress_colops`$/', array( 'estado', 'ventas' ) );
		$this->wpdb->on( '/^SELECT DATA_TYPE/', 'text' );
		$this->wpdb->on( '/^ALTER TABLE/', true );
	}

	private function assertWpError( string $code, $result ): void {
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );
	}

	private function alters(): array {
		return array_values( preg_grep( '/^(ALTER|DROP|DELETE)/', $this->wpdb->queries ) );
	}

	public function test_delete_column_quotes_a_real_column(): void {
		vpress_delete_column( new FakeRestRequest( array( 'dataset' => 'colops', 'column' => 'ventas' ) ) );

		$this->assertSame( array( 'ALTER TABLE `vpress_colops` DROP COLUMN `ventas`;' ), $this->alters() );
	}

	public function test_delete_column_rejects_unknown_dataset_and_column(): void {
		$this->assertWpError( 'vpress_unknown_dataset', vpress_delete_column( new FakeRestRequest( array( 'dataset' => 'colops`; DROP TABLE wp_users; --', 'column' => 'ventas' ) ) ) );
		$this->assertWpError( 'vpress_bad_column', vpress_delete_column( new FakeRestRequest( array( 'dataset' => 'colops', 'column' => 'ventas`; DROP TABLE wp_users; --' ) ) ) );
		$this->assertSame( array(), $this->alters() );
	}

	public function test_rename_column_binds_the_type_lookup_and_quotes_both_names(): void {
		vpress_rename_column( new FakeRestRequest( array( 'dataset' => 'colops', 'old' => 'ventas', 'new' => 'ventas_mxn' ) ) );

		$this->assertContains( "SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE table_name = 'vpress_colops' AND COLUMN_NAME = 'ventas';", $this->wpdb->queries );
		$this->assertSame( array( 'ALTER TABLE `vpress_colops` CHANGE `ventas` `ventas_mxn` text;' ), $this->alters() );
	}

	public function test_rename_column_rejects_bad_names(): void {
		$this->assertWpError( 'vpress_bad_column', vpress_rename_column( new FakeRestRequest( array( 'dataset' => 'colops', 'old' => 'nope', 'new' => 'x' ) ) ) );
		$this->assertWpError( 'vpress_bad_column', vpress_rename_column( new FakeRestRequest( array( 'dataset' => 'colops', 'old' => 'ventas', 'new' => 'x` TEXT, DROP COLUMN `estado' ) ) ) );
		$this->assertSame( array(), $this->alters() );
	}

	public function test_change_data_type_allows_only_the_admin_types(): void {
		vpress_change_data_type_column( new FakeRestRequest( array( 'dataset' => 'colops', 'column' => 'ventas', 'type' => 'int' ) ) );
		$this->assertSame( array( 'ALTER TABLE `vpress_colops` CHANGE `ventas` `ventas` int NULL DEFAULT NULL;' ), $this->alters() );

		$this->assertWpError( 'vpress_bad_type', vpress_change_data_type_column( new FakeRestRequest( array( 'dataset' => 'colops', 'column' => 'ventas', 'type' => 'int; DROP TABLE wp_users' ) ) ) );
		$this->assertWpError( 'vpress_bad_column', vpress_change_data_type_column( new FakeRestRequest( array( 'dataset' => 'colops', 'column' => 'nope', 'type' => 'int' ) ) ) );
		$this->assertCount( 1, $this->alters() );
	}

	public function test_delete_dataset_drops_only_a_guarded_table(): void {
		$this->wpdb->on( '/SELECT slug FROM wp_vpresscore_datasets WHERE id = 3$/', (object) array( 'slug' => 'colops' ) );

		vpress_delete_dataset( new FakeRestRequest( array( 'id' => '3' ) ) );

		$this->assertSame( 'DROP TABLE IF EXISTS `vpress_colops`', end( $this->wpdb->queries ) );
	}

	public function test_delete_dataset_with_a_hostile_slug_deletes_nothing(): void {
		$this->wpdb->on( '/SELECT slug FROM wp_vpresscore_datasets WHERE id = 4$/', (object) array( 'slug' => 'x, wp_users' ) );

		$this->assertWpError( 'vpress_unknown_dataset', vpress_delete_dataset( new FakeRestRequest( array( 'id' => '4' ) ) ) );
		$this->assertSame( array(), $this->alters() );
	}

	/** A fresh double whose INFORMATION_SCHEMA lookup answers $type for every column. */
	private function with_data_type( $type ): void {
		vpress_guard_columns_reset();
		$this->wpdb      = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;
		$this->wpdb->on( "/vpresscore_datasets WHERE slug = 'colops' LIMIT 1/", array( array( '1' => '1' ) ) );
		$this->wpdb->on( '/^SHOW COLUMNS FROM `vpress_colops`$/', array( 'estado', 'ventas', 'created' ) );
		$this->wpdb->on( '/^SELECT DATA_TYPE/', $type );
		$this->wpdb->on( '/^ALTER TABLE/', true );
	}

	public static function dataset_column_types(): array {
		return array(
			'imported column' => array( 'text' ),
			'retyped to int'  => array( 'int' ),
			'retyped to date' => array( 'date' ),
			'boolean'         => array( 'tinyint' ),
			'created/updated' => array( 'timestamp' ),
		);
	}

	#[DataProvider( 'dataset_column_types' )]
	public function test_rename_column_keeps_every_type_a_dataset_table_holds( string $type ): void {
		$this->with_data_type( $type );
		$result = vpress_rename_column( new FakeRestRequest( array( 'dataset' => 'colops', 'old' => 'ventas', 'new' => 'ventas_mxn' ) ) );

		$this->assertIsArray( $result );
		$this->assertSame( array( "ALTER TABLE `vpress_colops` CHANGE `ventas` `ventas_mxn` $type;" ), $this->alters() );
	}

	public static function refused_data_types(): array {
		return array(
			// Needs a length: the old pass-through produced invalid SQL for it anyway.
			'varchar'           => array( 'varchar' ),
			'not a plugin type' => array( 'longblob' ),
			'hostile'           => array( 'text; DROP TABLE wp_users' ),
			'upper case'        => array( 'TEXT' ),
			'column vanished'   => array( null ),
		);
	}

	#[DataProvider( 'refused_data_types' )]
	public function test_rename_column_refuses_any_other_type_before_altering( $type ): void {
		$this->with_data_type( $type );

		$this->assertWpError( 'vpress_bad_type', vpress_rename_column( new FakeRestRequest( array( 'dataset' => 'colops', 'old' => 'ventas', 'new' => 'ventas_mxn' ) ) ) );
		$this->assertSame( array(), $this->alters() );
	}

	public function test_change_data_type_writes_each_admin_type_as_a_keyword(): void {
		foreach ( array( 'text', 'int', 'date', 'boolean' ) as $type ) {
			vpress_change_data_type_column( new FakeRestRequest( array( 'dataset' => 'colops', 'column' => 'ventas', 'type' => $type ) ) );
		}

		$this->assertSame(
			array(
				'ALTER TABLE `vpress_colops` CHANGE `ventas` `ventas` text NULL DEFAULT NULL;',
				'ALTER TABLE `vpress_colops` CHANGE `ventas` `ventas` int NULL DEFAULT NULL;',
				'ALTER TABLE `vpress_colops` CHANGE `ventas` `ventas` date NULL DEFAULT NULL;',
				'ALTER TABLE `vpress_colops` CHANGE `ventas` `ventas` boolean NULL DEFAULT NULL;',
			),
			$this->alters()
		);
	}

	public function test_column_type_helpers_refuse_unknown_types_on_their_own(): void {
		$this->assertWpError( 'vpress_bad_type', vpress_dataset_change_column_type( 'vpress_colops', 'ventas', 'varchar(255)' ) );
		$this->assertWpError( 'vpress_bad_type', vpress_dataset_rename_column_as( 'vpress_colops', 'ventas', 'x', 'int, DROP COLUMN estado' ) );
		$this->assertSame( array(), $this->alters() );
	}

	public function test_a_real_column_with_a_backtick_in_its_name_stays_one_identifier(): void {
		vpress_guard_columns_reset();
		$this->wpdb      = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;
		$this->wpdb->on( "/vpresscore_datasets WHERE slug = 'colops' LIMIT 1/", array( array( '1' => '1' ) ) );
		$this->wpdb->on( '/^SHOW COLUMNS FROM `vpress_colops`$/', array( 'we`ird' ) );

		vpress_delete_column( new FakeRestRequest( array( 'dataset' => 'colops', 'column' => 'we`ird' ) ) );

		// %i doubles the backtick, as wpdb does, so the name cannot end the quote.
		$this->assertSame( array( 'ALTER TABLE `vpress_colops` DROP COLUMN `we``ird`;' ), $this->alters() );
	}
}
