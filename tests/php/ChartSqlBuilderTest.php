<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChartSqlBuilderTest extends TestCase {

	private FakeWpdb $wpdb;

	protected function setUp(): void {
		vpress_guard_columns_reset();
		$this->wpdb = new FakeWpdb();
	}

	/** The statement as it reaches MySQL: the built template, prepared. */
	private function build( array $overrides, array $base = array() ) {
		$query = $this->template( $overrides, $base );
		return is_wp_error( $query ) ? $query : $this->wpdb->prepare( $query['sql'], $query['args'] );
	}

	private function template( array $overrides, array $base = array() ) {
		$body = array_merge( array( 'dataset' => '`vpress_vpress_test_ventas`' ), $base, $overrides );
		return vpress_build_chart_query( $body, VpressFixtures::real_columns() );
	}

	private function assertWpError( string $code, $result ): void {
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );
	}

	public static function legacy_cases(): array {
		return VpressFixtures::legacy_chart_sql_cases();
	}

	#[DataProvider( 'legacy_cases' )]
	public function test_matches_legacy_sql_for_valid_input( array $body, string $legacy ): void {
		$sql = $this->build( array( 'dataset' => '`vpress_vpress_test_ventas`' ), $body );

		$this->assertIsString( $sql );
		$this->assertSame( vpress_test_normalize_sql( $legacy ), vpress_test_normalize_sql( $sql ) );
	}

	public function test_chart_1_selects_from_the_quoted_physical_table(): void {
		$sql = $this->build( array(), VpressFixtures::chart_1_flat_body() );

		$this->assertSame(
			'SELECT f1.`estado`,f1.`canal`,SUM(`ventas`) AS `ventas` FROM `vpress_vpress_test_ventas` as f1 GROUP BY f1.`estado`,f1.`canal` ORDER BY `ventas` ASC',
			$sql
		);
	}

	public function test_accepts_backtick_quoted_columns_from_the_admin(): void {
		$sql = $this->build( array( 'column_head' => '`estado`', 'order_by' => '`estado` DESC' ) );

		$this->assertSame( 'SELECT f1.`estado` FROM `vpress_vpress_test_ventas` as f1 GROUP BY f1.`estado` ORDER BY `estado` DESC', $sql );
	}

	public static function unknown_column_bodies(): array {
		return array(
			'column_head'           => array( array( 'column_head' => 'password' ) ),
			'column_2 injection'    => array( array( 'column_head' => 'estado', 'column_2' => 'estado FROM wp_users --' ) ),
			'aggregate_column_2'    => array( array( 'aggregate_2' => 'SUM', 'aggregate_column_2' => 'user_pass' ) ),
			'linear_column_3'       => array( array( 'linear_column_3' => 'nope' ) ),
			'function_operation'    => array( array( 'function_operation_head' => 'MIN(user_pass)', 'function_alias_head' => 'min' ) ),
			'where column'          => array( array( 'column_head' => 'estado', 'where' => array( array( 'op' => 'IN', 'column' => '1=1 OR canal', 'value' => array( 'a' ) ) ) ) ),
			'order_by column'       => array( array( 'column_head' => 'estado', 'order_by' => 'nope ASC' ) ),
		);
	}

	#[DataProvider( 'unknown_column_bodies' )]
	public function test_rejects_columns_not_in_the_table( array $body ): void {
		$this->assertWpError( 'vpress_bad_column', $this->build( $body ) );
	}

	public function test_filter_value_is_bound_and_cannot_break_out(): void {
		$sql = $this->build(
			array(
				'column_head' => 'estado',
				'where'       => array(
					array( 'op' => 'IN', 'column' => 'canal', 'value' => array( "x' OR 1=1 --" ) ),
					array( 'op' => 'EQ', 'column' => 'producto', 'value' => "y' OR '1'='1" ),
					array( 'op' => 'BETWEEN', 'column' => 'ventas', 'value' => array( "0' OR 1=1 --", '5' ) ),
				),
			)
		);

		$this->assertStringContainsString( "WHERE `canal` IN ('x\\' OR 1=1 --')", $sql );
		$this->assertStringContainsString( "AND `producto` = 'y\\' OR \\'1\\'=\\'1'", $sql );
		$this->assertStringContainsString( "AND `ventas` BETWEEN '0\\' OR 1=1 --' AND '5'", $sql );
		$outside_literals = preg_replace( "/'(?:\\\\.|[^'\\\\])*'/", "''", $sql );
		$this->assertStringNotContainsString( 'OR', $outside_literals );
	}

	public function test_a_numeric_range_compares_numbers_not_text(): void {
		// Imported columns are TEXT: as text, '149171' sorts between '0' and
		// '20000', and '5000' sorts after it.
		$sql = $this->build( array( 'column_head' => 'estado', 'where' => array( array( 'op' => 'BETWEEN', 'column' => 'ventas', 'value' => array( '0', '20000' ) ) ) ) );

		$this->assertStringContainsString(
			"WHERE CAST(NULLIF(TRIM(`ventas`), '') AS DECIMAL(65,10)) BETWEEN CAST('0' AS DECIMAL(65,10)) AND CAST('20000' AS DECIMAL(65,10))",
			$sql
		);
	}

	public function test_numeric_bounds_sent_as_numbers_compare_as_numbers(): void {
		$sql = $this->build( array( 'column_head' => 'estado', 'where' => array( array( 'op' => 'BETWEEN', 'column' => 'ventas', 'value' => array( -1.5, 1e5 ) ) ) ) );

		$this->assertStringContainsString( "BETWEEN CAST('-1.5' AS DECIMAL(65,10)) AND CAST('100000' AS DECIMAL(65,10))", $sql );
	}

	public function test_a_date_range_stays_a_text_range(): void {
		// ISO dates sort correctly as text; CAST would turn them into 2010 and 2023.
		$sql = $this->build( array( 'column_head' => 'estado', 'where' => array( array( 'op' => 'BETWEEN', 'column' => 'fecha', 'value' => array( '2010-01-01', '2023-01-01' ) ) ) ) );

		$this->assertStringContainsString( "WHERE `fecha` BETWEEN '2010-01-01' AND '2023-01-01'", $sql );
	}

	public function test_literal_percent_in_a_value_survives(): void {
		$sql = $this->build( array( 'column_head' => 'estado', 'where' => array( array( 'op' => 'EQ', 'column' => 'producto', 'value' => '100%' ) ) ) );

		$this->assertStringContainsString( "`producto` = '100%'", $sql );
	}

	public function test_rejects_bad_filters(): void {
		$base = array( 'column_head' => 'estado' );
		foreach ( array(
			array( 'op' => 'LIKE', 'column' => 'canal', 'value' => array( 'a' ) ),
			array( 'op' => 'BETWEEN', 'column' => 'ventas', 'value' => array( '1' ) ),
			array( 'op' => 'EQ', 'column' => 'canal', 'value' => array( 'a' ) ),
			array( 'op' => 'IN', 'column' => 'canal', 'value' => array( array( 'nested' ) ) ),
			'not-a-clause',
		) as $clause ) {
			$this->assertWpError( 'vpress_bad_filter', $this->build( array( 'where' => array( $clause ) ), $base ) );
		}
	}

	public function test_rejects_aggregate_outside_whitelist(): void {
		$this->assertWpError( 'vpress_bad_aggregate', $this->build( array( 'aggregate_2' => 'SLEEP(5)', 'aggregate_column_2' => 'ventas' ) ) );
	}

	public function test_function_operations_allow_only_count_star_and_single_column_aggregates(): void {
		foreach ( array( 'COUNT(*)' => '(COUNT(*))', 'min(ventas)' => '(MIN(`ventas`))', 'MAX(`ventas`)' => '(MAX(`ventas`))', 'AVG(ventas)' => '(AVG(`ventas`))', 'SUM( ventas )' => '(SUM(`ventas`))' ) as $op => $rendered ) {
			$sql = $this->build( array( 'function_operation_head' => $op, 'function_alias_head' => 'm' ) );
			$this->assertSame( "SELECT $rendered AS `m` FROM `vpress_vpress_test_ventas` as f1", $sql, $op );
		}
		foreach ( array( 'SLEEP(5)', 'COUNT(ventas)', 'MIN(ventas) + 1', '(SELECT 1)', 'MIN(ventas), user()' ) as $bad ) {
			$this->assertWpError( 'vpress_bad_function', $this->build( array( 'function_operation_head' => $bad, 'function_alias_head' => 'm' ) ) );
		}
	}

	public function test_rejects_bad_alias(): void {
		$this->assertWpError( 'vpress_bad_alias', $this->build( array( 'function_operation_head' => 'COUNT(*)', 'function_alias_head' => 'x FROM wp_users --' ) ) );
	}

	public function test_order_by_accepts_select_aliases_and_rejects_anything_else(): void {
		$sql = $this->build( array( 'column_head' => 'estado', 'function_operation_2' => 'COUNT(*)', 'function_alias_2' => 'total_count', 'order_by' => 'total_count desc' ) );
		$this->assertStringEndsWith( 'ORDER BY `total_count` DESC', $sql );

		foreach ( array( 'estado', 'estado ASC, (SELECT 1)', 'estado ASC; DROP TABLE x', 'SLEEP(5) ASC' ) as $bad ) {
			$this->assertWpError( 'vpress_bad_order', $this->build( array( 'column_head' => 'estado', 'order_by' => $bad ) ), $bad );
		}
	}

	public function test_limit_is_cast_and_clamped(): void {
		foreach ( array( '10; DROP TABLE x' => 10, 99999 => 5000, -3 => 1, 250 => 250 ) as $in => $out ) {
			$sql = $this->build( array( 'column_head' => 'estado', 'limit' => $in ) );
			$this->assertStringEndsWith( "LIMIT $out", $sql, (string) $in );
		}
		// Like the legacy builder, an empty limit means no LIMIT clause.
		$this->assertStringNotContainsString( 'LIMIT', $this->build( array( 'column_head' => 'estado', 'limit' => '0' ) ) );
		$this->assertWpError( 'vpress_bad_limit', $this->build( array( 'column_head' => 'estado', 'limit' => array( 1 ) ) ) );
	}

	public function test_rejects_an_unquotable_dataset(): void {
		$this->assertWpError( 'vpress_unknown_dataset', $this->build( array( 'dataset' => 'x; DROP TABLE y', 'column_head' => 'estado' ) ) );
	}

	public function test_rejects_a_query_with_nothing_selected(): void {
		$this->assertWpError( 'vpress_empty_query', $this->build( array() ) );
	}

	public function test_the_template_is_fixed_sql_and_placeholders_only(): void {
		$query = $this->template(
			array(
				'column_head'             => '`estado`',
				'aggregate_2'             => 'mean',
				'aggregate_column_2'      => 'ventas',
				'aggregate_3'             => 'total_count',
				'aggregate_column_3'      => 'canal',
				'linear_column_head'      => 'producto',
				'function_operation_head' => 'max( ventas )',
				'function_alias_head'     => 'tope',
				'where'                   => array(
					array( 'op' => 'IN', 'column' => 'canal', 'value' => array( 'a', 'b' ) ),
					array( 'op' => 'EQ', 'column' => 'producto', 'value' => "x' OR 1=1 --" ),
				),
				'order_by'                => 'tope DESC',
				'limit'                   => '25',
			)
		);

		$this->assertSame(
			'SELECT f1.%i,AVG(%i) AS %i,COUNT(*) AS %i,f1.%i,(MAX(%i)) AS %i FROM %i as f1 WHERE %i IN (%s, %s) AND %i = %s GROUP BY f1.%i ORDER BY %i DESC LIMIT %d',
			$query['sql']
		);
		$this->assertSame(
			array( 'estado', 'ventas', 'ventas', 'canal', 'producto', 'ventas', 'tope', 'vpress_vpress_test_ventas', 'canal', 'a', 'b', 'producto', "x' OR 1=1 --", 'estado', 'tope', 25 ),
			$query['args']
		);
	}

	public function test_aggregates_render_as_before(): void {
		$rendered = array(
			'sum'         => 'SUM(`ventas`) AS `ventas`',
			'AVG'         => 'AVG(`ventas`) AS `ventas`',
			'mean'        => 'AVG(`ventas`) AS `ventas`',
			'min'         => 'MIN(`ventas`) AS `ventas`',
			'max'         => 'MAX(`ventas`) AS `ventas`',
			'count'       => 'COUNT(`ventas`) AS `ventas`',
			'total_count' => 'COUNT(*) AS `ventas`',
			' '           => '(`ventas`) AS `ventas`',
		);
		foreach ( $rendered as $func => $select ) {
			$sql = $this->build( array( 'aggregate_head' => $func, 'aggregate_column_head' => 'ventas' ) );
			$this->assertSame( "SELECT $select FROM `vpress_vpress_test_ventas` as f1", $sql, (string) $func );
		}
	}

	public function test_run_chart_query_stops_at_a_builder_error_without_querying(): void {
		$wpdb            = new FakeWpdb();
		$GLOBALS['wpdb'] = $wpdb;
		$wpdb->on( '/^SHOW COLUMNS FROM `vpress_vpress_test_ventas`$/', VpressFixtures::real_columns() );

		$result = vpress_run_chart_query( array( 'dataset' => '`vpress_vpress_test_ventas`', 'column_head' => 'user_pass' ), $wpdb );

		$this->assertWpError( 'vpress_bad_column', $result );
		$this->assertSame( array( 'SHOW COLUMNS FROM `vpress_vpress_test_ventas`' ), $wpdb->queries );
	}

	public function test_run_chart_query_prepares_and_runs_the_template(): void {
		$wpdb            = new FakeWpdb();
		$GLOBALS['wpdb'] = $wpdb;
		$wpdb->on( '/^SHOW COLUMNS FROM `vpress_vpress_test_ventas`$/', VpressFixtures::real_columns() );
		$wpdb->on( '/^SELECT f1/', array( array( 'estado' => 'Jalisco' ) ) );

		$rows = vpress_run_chart_query( array( 'dataset' => '`vpress_vpress_test_ventas`', 'column_head' => 'estado', 'limit' => 3 ), $wpdb, ARRAY_A );

		$this->assertSame( array( array( 'estado' => 'Jalisco' ) ), $rows );
		$this->assertSame( 'SELECT f1.`estado` FROM `vpress_vpress_test_ventas` as f1 GROUP BY f1.`estado` LIMIT 3', $wpdb->last_query );
	}
}
