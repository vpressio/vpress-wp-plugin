<?php

use PHPUnit\Framework\TestCase;

/**
 * Dataset statements are prepared templates: identifiers go through %i,
 * values through %s/%d, and nothing user-shaped is spliced into the SQL text.
 */
final class DatasetQueriesTest extends TestCase {

	private FakeWpdb $wpdb;

	protected function setUp(): void {
		vpress_guard_columns_reset();
		$this->wpdb      = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;
	}

	protected function tearDown(): void {
		$GLOBALS['vpress_test_caps'] = array();
	}

	public function test_the_wpdb_double_quotes_identifiers_like_wpdb(): void {
		// wpdb::prepare() %i: wrapped in backticks, inner backticks doubled.
		$this->assertSame( 'SELECT `a` FROM `b``; DROP TABLE x; --`', $this->wpdb->prepare( 'SELECT %i FROM %i', 'a', 'b`; DROP TABLE x; --' ) );
		$this->assertSame( "`t` = 'v' AND 3", $this->wpdb->prepare( '%i = %s AND %d', array( 't', 'v', '3' ) ) );
	}

	public function test_insert_rows_binds_the_table_and_columns_as_identifiers_and_cells_as_values(): void {
		$inserted = vpress_insert_rows( 'vpress_ventas', array( 'estado', 'ventas' ), array( array( "Nuevo León", "10'); DROP TABLE wp_users; --" ), array( 'Jal', '' ) ) );

		$this->assertSame( 0, $inserted );
		$this->assertSame(
			array( "INSERT INTO `vpress_ventas` (`estado`, `ventas`) VALUES ('Nuevo León', '10\\'); DROP TABLE wp_users; --'), ('Jal', '')" ),
			$this->wpdb->queries
		);
	}

	public function test_insert_rows_cannot_be_broken_out_of_by_a_column_name(): void {
		vpress_insert_rows( 'vpress_ventas', array( 'a`) VALUES (1); DROP TABLE wp_users; --' ), array( array( 'x' ) ) );

		$this->assertSame( array( "INSERT INTO `vpress_ventas` (`a``) VALUES (1); DROP TABLE wp_users; --`) VALUES ('x')" ), $this->wpdb->queries );
	}

	public function test_insert_rows_with_nothing_to_insert_runs_nothing(): void {
		$this->assertSame( 0, vpress_insert_rows( 'vpress_ventas', array(), array( array( 'x' ) ) ) );
		$this->assertSame( 0, vpress_insert_rows( 'vpress_ventas', array( 'a' ), array() ) );
		$this->assertSame( array(), $this->wpdb->queries );
	}

	public function test_create_dataset_reads_the_new_row_back_by_a_bound_id(): void {
		$this->wpdb->insert_id = 41;
		vpress_create_dataset( new FakeRestRequest( array( 'name' => 'Ventas', 'slug' => 'ventas', 'permissions' => 'private' ) ) );

		$read = end( $this->wpdb->queries );
		$this->assertStringStartsWith( 'SELECT', $read );
		$this->assertStringContainsString( 'FROM wp_vpresscore_datasets as d', $read );
		$this->assertStringEndsWith( 'WHERE id = 42', $read );
	}

	public function test_dataset_data_page_and_count_run_on_the_guarded_table(): void {
		$GLOBALS['vpress_test_caps'] = array( 'edit_posts' );
		$this->wpdb->on( "/vpresscore_datasets WHERE slug = 'ventas' LIMIT 1/", array( array( '1' => '1' ) ) );

		$response = vpress_get_dataset_data( new FakeRestRequest( array( 'dataset' => 'ventas', 'page' => '2', 'perPage' => '25', 'dataSource' => 'wordpress' ) ) );

		$this->assertSame( 'SELECT * FROM `vpress_ventas` LIMIT 25, 25', $response['query'] );
		$this->assertSame(
			array( 'SELECT * FROM `vpress_ventas` LIMIT 25, 25', 'SELECT COUNT(*) AS total FROM `vpress_ventas`' ),
			array_slice( $this->wpdb->queries, -2 )
		);
	}

	public function test_table_columns_refuses_a_non_identifier_and_quotes_a_good_one(): void {
		$this->wpdb->on( '/^SHOW COLUMNS FROM `vpress_ventas`$/', array( 'estado' ) );

		$this->assertSame( array(), vpress_dataset_table_columns( 'vpress_ventas`; DROP TABLE x' ) );
		$this->assertSame( array( 'estado' ), vpress_dataset_table_columns( 'vpress_ventas' ) );
		$this->assertSame( array( 'SHOW COLUMNS FROM `vpress_ventas`' ), $this->wpdb->queries );
	}
}
