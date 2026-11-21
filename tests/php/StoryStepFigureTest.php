<?php
/**
 * What the figure says about its data while a story step changes that data.
 *
 * The figure's description, its "View data" table and its JSON download are
 * printed once, for the saved chart. A step that filters the chart or draws
 * it as another type shows different data, so it carries its own description
 * and table (in an inert <template> the front end swaps in), and the JSON
 * export takes the step's signed token to export what the step shows.
 *
 * @package Vpress
 */

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * The figure keeps per-request statics (render counter, rows and dataset
 * caches), so each test starts from a clean process.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class StoryStepFigureTest extends TestCase {

	private FakeWpdb $wpdb;

	protected function setUp(): void {
		$this->seed();
	}

	/**
	 * Chart #1 on dataset #2. Queries filtered to Jalisco answer with its
	 * three rows; any other query on the table answers with all 24.
	 */
	private function seed( array $chart = array() ): void {
		vpress_guard_columns_reset();
		$all  = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/chart-1-rows.json' ), true );
		$this->wpdb      = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;
		$this->wpdb->on(
			'/vpresscore_charts WHERE id = 1$/',
			(object) array_merge(
				array(
					'id'          => '1',
					'dataset_id'  => '2',
					'title'       => 'Ventas por estado',
					'description' => '',
					'permissions' => 'public',
					'value'       => VpressFixtures::CHART_1_VALUE,
				),
				$chart
			)
		);
		$this->wpdb->on( '/vpresscore_datasets WHERE id = 2$/', (object) array( 'id' => '2', 'name' => 'Ventas', 'slug' => VpressFixtures::DATASET_SLUG, 'source' => null ) );
		$this->wpdb->on( "/vpresscore_datasets WHERE slug = 'vpress_test_ventas' LIMIT 1/", array( array( '1' => '1' ) ) );
		$this->wpdb->on( '/^SHOW COLUMNS FROM `vpress_vpress_test_ventas`$/', VpressFixtures::real_columns() );
		$this->wpdb->on(
			"/^SELECT .* FROM `vpress_vpress_test_ventas` as f1 WHERE `estado` IN \\('Jalisco'\\)/",
			array_values( array_filter( $all, static fn( $row ) => 'Jalisco' === $row['estado'] ) )
		);
		$this->wpdb->on( '/^SELECT .* FROM `vpress_vpress_test_ventas` as f1/', $all );
	}

	private static function jalisco(): array {
		return array( 'filters' => array( array( 'slug' => 'estado', 'type' => 'ordinal', 'value' => array( 'Jalisco' ) ) ) );
	}

	/** The step's <template>, or '' when it printed none. */
	private static function figure_state( string $html ): string {
		return preg_match( '#<template class="vpress-story__figure-state" data-vpress-step-figure="">.*?</template>#s', $html, $m ) ? $m[0] : '';
	}

	private static function alt_of( string $html ): ?string {
		return preg_match( '#<p data-vpress-step-alt="">(.*?)</p>#s', $html, $m ) ? html_entity_decode( $m[1], ENT_QUOTES ) : null;
	}

	private static function body_rows( string $html ): int {
		return preg_match( '#<tbody>(.*?)</tbody>#s', $html, $m ) ? substr_count( $m[1], '<tr>' ) : 0;
	}

	/* ------------------------------------------------------------ the step's markup */

	public function test_a_step_that_filters_carries_the_description_and_table_of_what_it_shows(): void {
		$state = self::figure_state( vpress_story_step_html( array( 'heading' => 'Solo Jalisco', 'overrides' => self::jalisco() ), '', 1 ) );

		$this->assertNotSame( '', $state, 'a step that changes the data says what the chart shows during it' );
		$alt = self::alt_of( $state );
		$this->assertNotNull( $alt );
		$this->assertStringContainsString( 'Jalisco', $alt );
		$this->assertStringNotContainsString( 'Ciudad de México', $alt, 'no state the step filtered out' );
		$this->assertSame( 3, self::body_rows( $state ), "the table lists the step's rows, not the saved chart's 24" );
		$this->assertStringNotContainsString( 'Sonora', $state );
	}

	public function test_the_saved_figure_still_describes_the_saved_chart_after_a_step_rendered(): void {
		// WordPress renders inner blocks first: every step before the figure.
		vpress_story_step_html( array( 'overrides' => self::jalisco() ), '', 1 );

		$figure = vpress_render_figure( 1 );

		$this->assertSame( 24, self::body_rows( $figure ), "a step's rows must not leak into the saved chart's table" );
	}

	public function test_a_step_that_changes_the_chart_type_is_described_as_that_type(): void {
		$saved = self::alt_of( self::figure_state( vpress_story_step_html( array( 'overrides' => self::jalisco() ), '', 1 ) ) );
		$state = self::figure_state( vpress_story_step_html( array( 'overrides' => array( 'chartType' => 'heatmap' ) ), '', 1 ) );

		$this->assertNotSame( '', $state );
		$this->assertMatchesRegularExpression( '/heat ?map/i', (string) self::alt_of( $state ) );
		$this->assertDoesNotMatchRegularExpression( '/heat ?map/i', (string) $saved, 'the bar step is still described as bars' );
	}

	public function test_a_step_that_changes_no_data_carries_no_figure_state(): void {
		$html = vpress_story_step_html( array( 'overrides' => array( 'show' => array( 'a1' ), 'emphasize' => array( 'a1' ) ) ), '', 1 );

		$this->assertSame( '', self::figure_state( $html ), 'the saved figure already says what this step shows' );
		$this->assertStringNotContainsString( '<template', $html );
	}

	public function test_the_step_description_is_not_the_authors_description_of_the_saved_chart(): void {
		$this->seed( array( 'description' => 'Ciudad de México vende más que nadie.' ) );

		$alt = (string) self::alt_of( self::figure_state( vpress_story_step_html( array( 'overrides' => self::jalisco() ), '', 1 ) ) );

		$this->assertStringNotContainsString( 'Ciudad de México vende', $alt, 'the author described the saved chart, not this step' );
		$this->assertStringContainsString( 'Jalisco', $alt );
	}

	/** Chart #1 with notes on Jalisco, so a Jalisco step draws all of them. */
	private function seed_with_notes( array $notes ): void {
		$value                = json_decode( VpressFixtures::CHART_1_VALUE, true );
		$value['annotations'] = $notes;
		$this->seed( array( 'value' => wp_json_encode( $value ) ) );
	}

	private static function note( string $id, string $label, array $extra = array() ): array {
		return array_merge( array( 'id' => $id, 'type' => 'point', 'x' => 'Jalisco', 'y' => 300000, 'label' => $label ), $extra );
	}

	private function step_alt( array $overrides ): string {
		return (string) self::alt_of( self::figure_state( vpress_story_step_html( array( 'overrides' => self::jalisco() + $overrides ), '', 1 ) ) );
	}

	public function test_the_step_description_names_only_the_notes_the_step_shows(): void {
		$this->seed_with_notes( array( self::note( 'a1', 'El pico' ), self::note( 'a2', 'La meta' ) ) );

		$alt = $this->step_alt( array( 'show' => array( 'a1' ) ) );

		$this->assertStringContainsString( 'El pico', $alt );
		$this->assertStringNotContainsString( 'La meta', $alt, 'the step hides it, so the reader is not told about it' );
	}

	public function test_a_story_only_note_the_step_shows_is_described(): void {
		$this->seed_with_notes( array( self::note( 'a1', 'Solo en la historia', array( 'storyOnly' => true ) ) ) );

		$this->assertStringContainsString( 'Solo en la historia', $this->step_alt( array( 'show' => array( 'a1' ) ) ) );
	}

	public function test_without_a_show_list_story_only_notes_stay_out_and_hide_wins(): void {
		$this->seed_with_notes(
			array(
				self::note( 'a1', 'Solo en la historia', array( 'storyOnly' => true ) ),
				self::note( 'a2', 'Siempre' ),
				self::note( 'a3', 'Escondida' ),
			)
		);

		$alt = $this->step_alt( array( 'hide' => array( 'a3' ) ) );

		$this->assertStringContainsString( 'Siempre', $alt );
		$this->assertStringNotContainsString( 'Solo en la historia', $alt );
		$this->assertStringNotContainsString( 'Escondida', $alt );
	}

	public function test_the_steps_table_is_captioned_with_the_steps_title(): void {
		$state = self::figure_state( vpress_story_step_html( array( 'overrides' => self::jalisco() + array( 'title' => 'Solo Jalisco, 2026' ) ), '', 1 ) );

		$this->assertStringContainsString( '<caption>Solo Jalisco, 2026</caption>', $state );
	}

	public function test_a_step_on_a_chart_the_visitor_cannot_see_carries_nothing(): void {
		$this->seed( array( 'permissions' => 'private' ) );

		$html = vpress_story_step_html( array( 'overrides' => self::jalisco() ), '', 1 );

		$this->assertSame( '', self::figure_state( $html ) );
		$this->assertStringNotContainsString( 'Jalisco</td>', $html, 'no private rows in the markup' );
	}

	public function test_a_step_whose_query_fails_says_nothing_rather_than_the_saved_charts_text(): void {
		$this->wpdb->fail_on( "/WHERE `estado` IN \\('Jalisco'\\)/", 'Table is locked' );

		$state = self::figure_state( vpress_story_step_html( array( 'overrides' => self::jalisco() ), '', 1 ) );

		$this->assertNotSame( '', $state, 'the step still replaces the saved description, which would be wrong for it' );
		$this->assertSame( '', self::alt_of( $state ) );
		$this->assertStringNotContainsString( '<table', $state );
	}

	public function test_the_step_description_is_escaped(): void {
		$GLOBALS['vpress_test_filters']['vpress_figure_alt_text'] = static function () {
			return '<img src=x onerror=alert(1)>';
		};

		$state = self::figure_state( vpress_story_step_html( array( 'overrides' => self::jalisco() ), '', 1 ) );

		$this->assertStringNotContainsString( '<img', $state );
		$this->assertStringContainsString( '&lt;img', $state );
	}

	/* ------------------------------------------------------------ export.json */

	public function test_the_export_with_a_step_token_exports_what_the_step_shows(): void {
		$token = vpress_story_step_token( 1, self::jalisco() );

		$response = vpress_export_chart( new FakeRestRequest( array( 'id' => '1', 'story_step' => $token ) ) );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$data = $response->get_data();
		$this->assertCount( 3, $data['rows'] );
		$this->assertSame( array( 'Jalisco' ), array_values( array_unique( array_column( $data['rows'], 'estado' ) ) ) );
		$this->assertSame( self::jalisco()['filters'], $data['chart']['value']['filters'], 'the config is the one the step draws' );
		$this->assertSame( array( 'filters' => self::jalisco()['filters'], 'chartType' => '' ), $data['story_step'], 'and says it is a step, not the saved chart' );
	}

	public function test_the_export_without_a_token_is_the_saved_chart(): void {
		$data = vpress_export_chart( new FakeRestRequest( array( 'id' => '1' ) ) )->get_data();

		$this->assertCount( 24, $data['rows'] );
		$this->assertArrayNotHasKey( 'story_step', $data );
	}

	public function test_an_empty_token_is_the_saved_chart(): void {
		$data = vpress_export_chart( new FakeRestRequest( array( 'id' => '1', 'story_step' => '' ) ) )->get_data();

		$this->assertCount( 24, $data['rows'] );
	}

	public function test_the_export_refuses_a_forged_step(): void {
		$result = vpress_export_chart( new FakeRestRequest( array( 'id' => '1', 'story_step' => bin2hex( '{}' ) . '.' . str_repeat( '0', 64 ) ) ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'vpress_story_step_invalid', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	public function test_the_export_refuses_a_step_token_made_for_another_chart(): void {
		$token = vpress_story_step_token( 2, self::jalisco() );

		$result = vpress_export_chart( new FakeRestRequest( array( 'id' => '1', 'story_step' => $token ) ) );

		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	public function test_a_step_token_does_not_open_a_private_chart(): void {
		$this->seed( array( 'permissions' => 'private' ) );
		$token = vpress_story_step_token( 1, self::jalisco() );

		$result = vpress_export_chart( new FakeRestRequest( array( 'id' => '1', 'story_step' => $token ) ) );

		$this->assertSame( 404, $result->get_error_data()['status'], 'same answer as without a token: no existence oracle' );
	}
}
