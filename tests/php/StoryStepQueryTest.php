<?php
/**
 * A story step's filters and chart type reach readers who are not logged in.
 *
 * Anonymous /chart/query callers never choose their own query: the server
 * rebuilds it from the saved chart. A step that filters the chart therefore
 * needs a way to say "these filters too" that a visitor cannot forge. The
 * server signs each step's query part when it prints the step, and accepts
 * it back only with a valid signature, for the chart it was printed for.
 *
 * @package Vpress
 */

use PHPUnit\Framework\TestCase;

final class StoryStepQueryTest extends TestCase {

	private FakeWpdb $wpdb;

	protected function setUp(): void {
		vpress_guard_columns_reset();
		$this->wpdb      = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;
		$this->wpdb->on( '/vpresscore_charts WHERE id = 1$/', (object) array( 'id' => '1', 'dataset_id' => '2', 'permissions' => 'public', 'value' => VpressFixtures::CHART_1_VALUE ) );
		$this->wpdb->on( '/vpresscore_datasets WHERE id = 2$/', (object) array( 'slug' => VpressFixtures::DATASET_SLUG, 'source' => null ) );
		$this->wpdb->on( "/vpresscore_datasets WHERE slug = 'vpress_test_ventas' LIMIT 1/", array( array( '1' => '1' ) ) );
		$this->wpdb->on( '/^SHOW COLUMNS FROM `vpress_vpress_test_ventas`$/', VpressFixtures::real_columns() );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['vpress_test_salt'] );
	}

	private static function step_filters(): array {
		return array(
			array(
				'slug'  => 'estado',
				'type'  => 'ordinal',
				'value' => array( 'Jalisco', 'Nuevo León' ),
			),
		);
	}

	private function assertWpError( string $code, int $status, $result ): void {
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( array( 'status' => $status ), $result->get_error_data() );
	}

	/* ------------------------------------------------------------ token */

	public function test_a_step_that_changes_no_rows_gets_no_token(): void {
		$this->assertSame( '', vpress_story_step_token( 1, array() ) );
		$this->assertSame( '', vpress_story_step_token( 1, array( 'show' => array( 'a1' ), 'title' => 'Otro' ) ) );
	}

	public function test_a_step_with_no_chart_gets_no_token(): void {
		$this->assertSame( '', vpress_story_step_token( 0, array( 'filters' => self::step_filters() ) ) );
	}

	public function test_a_token_reads_back_the_filters_and_chart_type_it_was_made_with(): void {
		$token = vpress_story_step_token( 1, array( 'filters' => self::step_filters(), 'chartType' => 'scatter' ) );

		$this->assertSame(
			array( 'filters' => self::step_filters(), 'chartType' => 'scatter' ),
			vpress_story_step_from_token( $token, 1 )
		);
	}

	public function test_a_token_is_refused_for_another_chart(): void {
		$token = vpress_story_step_token( 1, array( 'filters' => self::step_filters() ) );

		$this->assertWpError( 'vpress_story_step_invalid', 403, vpress_story_step_from_token( $token, 2 ) );
	}

	public function test_a_token_with_edited_filters_is_refused(): void {
		$token            = vpress_story_step_token( 1, array( 'filters' => self::step_filters() ) );
		list( , $sig )    = explode( '.', $token );
		$forged_payload   = bin2hex( (string) wp_json_encode( array( 'c' => 1, 'f' => array( array( 'slug' => 'estado', 'type' => 'ordinal', 'value' => array( 'Sonora' ) ) ) ) ) );

		$this->assertWpError( 'vpress_story_step_invalid', 403, vpress_story_step_from_token( $forged_payload . '.' . $sig, 1 ) );
	}

	public function test_a_token_signed_with_another_secret_is_refused(): void {
		$GLOBALS['vpress_test_salt'] = 'another-site';
		$token                       = vpress_story_step_token( 1, array( 'filters' => self::step_filters() ) );
		unset( $GLOBALS['vpress_test_salt'] );

		$this->assertWpError( 'vpress_story_step_invalid', 403, vpress_story_step_from_token( $token, 1 ) );
	}

	public function test_garbage_is_refused(): void {
		foreach ( array( '', 'abc', 'a.b', '.', 'abc.' . str_repeat( 'a', 64 ), str_repeat( 'a', 9000 ) . '.' . str_repeat( 'a', 64 ), array( 'f' => 1 ), 17, null ) as $junk ) {
			$this->assertWpError( 'vpress_story_step_invalid', 403, vpress_story_step_from_token( $junk, 1 ) );
		}
	}

	/* ------------------------------------------------------------ resolver */

	public function test_anonymous_reader_gets_the_steps_filters(): void {
		$token = vpress_story_step_token( 1, array( 'filters' => self::step_filters() ) );

		$resolved = vpress_resolve_chart_query( array( 'chart_id' => 1, 'story_step' => $token ), false );

		$this->assertIsArray( $resolved );
		$this->assertSame(
			array(
				array(
					'op'     => 'IN',
					'column' => 'estado',
					'value'  => array( 'Jalisco', 'Nuevo León' ),
				),
			),
			$resolved['where']
		);
		$this->assertSame( '`vpress_vpress_test_ventas`', $resolved['dataset'] );
	}

	public function test_a_step_filter_replaces_the_charts_own_filter_on_the_same_column_and_keeps_the_others(): void {
		$value              = json_decode( VpressFixtures::CHART_1_VALUE, true );
		$value['filters']   = array(
			array( 'slug' => 'estado', 'type' => 'ordinal', 'value' => array( 'Sonora' ) ),
			array( 'slug' => 'canal', 'type' => 'ordinal', 'value' => array( 'web' ) ),
		);
		$this->wpdb->on( '/vpresscore_charts WHERE id = 3$/', (object) array( 'id' => '3', 'dataset_id' => '2', 'permissions' => 'public', 'value' => wp_json_encode( $value ) ) );
		$token = vpress_story_step_token( 3, array( 'filters' => self::step_filters() ) );

		$resolved = vpress_resolve_chart_query( array( 'chart_id' => 3, 'story_step' => $token ), false );

		$this->assertSame(
			array(
				array( 'op' => 'IN', 'column' => 'canal', 'value' => array( 'web' ) ),
				array( 'op' => 'IN', 'column' => 'estado', 'value' => array( 'Jalisco', 'Nuevo León' ) ),
			),
			$resolved['where']
		);
	}

	public function test_a_steps_date_range_reaches_the_query_as_a_range(): void {
		$token = vpress_story_step_token( 1, array( 'filters' => array( array( 'slug' => 'fecha', 'type' => 'date', 'value' => array( '2010-01-01', '2023-01-01' ) ) ) ) );

		$resolved = vpress_resolve_chart_query( array( 'chart_id' => 1, 'story_step' => $token ), false );

		$this->assertSame( array( array( 'op' => 'BETWEEN', 'column' => 'fecha', 'value' => array( '2010-01-01', '2023-01-01' ) ) ), $resolved['where'] );
	}

	public function test_anonymous_reader_gets_the_steps_chart_type(): void {
		$token = vpress_story_step_token( 1, array( 'chartType' => 'heatmap' ) );

		$resolved = vpress_resolve_chart_query( array( 'chart_id' => 1, 'story_step' => $token ), false );

		$this->assertSame( 'heatmap', $resolved['chart_type'] );
	}

	public function test_anonymous_reader_with_a_forged_step_is_refused_not_shown_the_wrong_chart(): void {
		$this->assertWpError(
			'vpress_story_step_invalid',
			403,
			vpress_resolve_chart_query( array( 'chart_id' => 1, 'story_step' => bin2hex( '{}' ) . '.' . str_repeat( '0', 64 ) ), false )
		);
	}

	public function test_client_filters_without_a_token_are_still_ignored(): void {
		$body = array(
			'chart_id' => 1,
			'where'    => array( array( 'op' => 'IN', 'column' => 'estado', 'value' => array( 'Sonora' ) ) ),
			'context'  => array( 'filters' => self::step_filters() ),
		);

		$resolved = vpress_resolve_chart_query( $body, false );

		$this->assertArrayNotHasKey( 'where', $resolved );
	}

	public function test_editors_keep_sending_their_own_body(): void {
		$token = vpress_story_step_token( 1, array( 'filters' => self::step_filters() ) );
		$body  = array_merge( VpressFixtures::chart_1_flat_body(), array( 'story_step' => $token ) );

		$resolved = vpress_resolve_chart_query( $body, true );

		$this->assertArrayNotHasKey( 'where', $resolved, 'an editor body already carries its filters; the token adds none' );
	}
}
