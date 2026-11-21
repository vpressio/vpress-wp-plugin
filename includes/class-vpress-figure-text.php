<?php
/**
 * Server-side text alternative for a chart figure.
 *
 * Runs the saved chart's query through the hardened REST query path (the
 * functions in api/services/, loaded at plugin boot) and turns the rows into
 * a deterministic one-paragraph description plus a data-table fallback, so
 * the figure is understandable without JavaScript, colour or a pointer.
 *
 * @package    Vpress
 * @subpackage Vpress/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Maximum rows printed in the data-table fallback. */
const VPRESS_FIGURE_TABLE_MAX_ROWS = 200;

/** Maximum rows the server fetches for the text alternative (the builder's LIMIT clamp). */
const VPRESS_FIGURE_QUERY_MAX_ROWS = 5000;

/**
 * Whether a result stopped at the row bound (so more rows may exist).
 *
 * @param array $rows Rows from vpress_figure_rows().
 * @return bool
 */
function vpress_figure_rows_truncated( array $rows ): bool {
	return count( $rows ) >= VPRESS_FIGURE_QUERY_MAX_ROWS;
}

/**
 * " (first 5,000 rows)", appended where a description or table is partial.
 *
 * @return string
 */
function vpress_figure_partial_suffix(): string {
	/* translators: %s: number of rows the description is based on. */
	return sprintf( __( ' (first %s rows)', 'vpress' ), number_format_i18n( VPRESS_FIGURE_QUERY_MAX_ROWS ) );
}

/**
 * The per-request rows cache, by reference (keyed by chart id and config).
 *
 * @return array
 */
function &vpress_figure_rows_cache(): array {
	static $cache = array();
	return $cache;
}

/**
 * Test-only: empties the rows cache.
 *
 * @return void
 */
function vpress_figure_rows_reset(): void {
	$cache = &vpress_figure_rows_cache();
	$cache = array();
}

/**
 * The saved chart's config (decoded `value`), or an empty array.
 *
 * @param object $chart Chart row.
 * @return array
 */
function vpress_figure_config( $chart ): array {
	$values = json_decode( (string) ( $chart->value ?? '' ), true );
	return is_array( $values ) ? $values : array();
}

/**
 * The chart's display title: `charts.title`, else `value.title`, else ''.
 *
 * @param object $chart Chart row.
 * @return string
 */
function vpress_figure_title( $chart ): string {
	if ( isset( $chart->title ) && '' !== trim( (string) $chart->title ) ) {
		return (string) $chart->title;
	}
	$values = vpress_figure_config( $chart );
	return isset( $values['title'] ) && is_string( $values['title'] ) ? $values['title'] : '';
}

/**
 * Run the saved chart's query and return its rows.
 *
 * Uses the same path as an anonymous `/chart/query` for a saved chart: the
 * dataset row by `chart.dataset_id`, `vpress_query_body_from_context()`, the
 * quoted physical table from the dataset slug, and the strict
 * `vpress_run_chart_query()` against the table's real columns. The caller has
 * already decided the visitor may see the chart (`vpress_get_public_chart()`).
 * Cached per request by chart id AND config: a story step queries the same
 * chart with its own filters (vpress_story_step_figure_html()), and those
 * rows must never answer for the saved chart's.
 *
 * @param object $chart Chart row from `{prefix}vpresscore_charts`.
 * @return array|WP_Error List of associative rows.
 */
function vpress_figure_rows( object $chart ) {
	global $wpdb;

	$key   = (int) ( $chart->id ?? 0 ) . '|' . (string) ( $chart->value ?? '' );
	$cache = &vpress_figure_rows_cache();
	if ( array_key_exists( $key, $cache ) ) {
		return $cache[ $key ];
	}

	$cache[ $key ] = vpress_figure_query_rows( $chart, $wpdb );
	return $cache[ $key ];
}

/**
 * Uncached body of vpress_figure_rows().
 *
 * @param object $chart Chart row.
 * @param wpdb   $wpdb  Database.
 * @return array|WP_Error
 */
function vpress_figure_query_rows( $chart, $wpdb ) {
	if ( ! function_exists( 'vpress_run_chart_query' ) || ! function_exists( 'vpress_query_body_from_context' ) ) {
		return new WP_Error( 'vpress_query_unavailable', __( 'The chart query service is not loaded.', 'vpress' ) );
	}

	$context = json_decode( (string) ( $chart->value ?? '' ), true );
	if ( ! is_array( $context ) ) {
		return new WP_Error( 'vpress_invalid_chart', __( 'Invalid chart configuration.', 'vpress' ) );
	}

	$dataset = $wpdb->get_row(
		$wpdb->prepare( "SELECT slug, source FROM {$wpdb->prefix}vpresscore_datasets WHERE id = %d", (int) ( $chart->dataset_id ?? 0 ) )
	);
	if ( ! $dataset ) {
		return new WP_Error( 'vpress_dataset_not_found', __( 'Dataset not found.', 'vpress' ) );
	}

	$table = vpress_guard_slug_table( (string) $dataset->slug );
	if ( null === $table ) {
		return vpress_guard_unknown_dataset();
	}

	$body = vpress_query_body_from_context( $context, (string) $dataset->slug, $dataset->source );
	if ( is_wp_error( $body ) ) {
		return $body;
	}
	$body['dataset'] = $table;
	// Bound the fetch; the builder clamps any limit to 1..5000 itself.
	if ( empty( $body['limit'] ) ) {
		$body['limit'] = VPRESS_FIGURE_QUERY_MAX_ROWS;
	}

	$rows = vpress_run_chart_query( $body, $wpdb, ARRAY_A );
	if ( is_wp_error( $rows ) ) {
		return $rows;
	}
	if ( $wpdb->last_error ) {
		return new WP_Error( 'db_error', (string) $wpdb->last_error );
	}

	return array_values( array_map( 'vpress_figure_row_array', is_array( $rows ) ? $rows : array() ) );
}

/**
 * Normalise one result row to an associative array of strings (or null).
 *
 * @param array|object $row Result row.
 * @return array
 */
function vpress_figure_row_array( $row ): array {
	$out = array();
	foreach ( (array) $row as $key => $value ) {
		$out[ (string) $key ] = null === $value ? null : (string) $value;
	}
	return $out;
}

/**
 * An axis of the chart config: slug, title, type and func (empty when unset).
 *
 * @param array  $values Chart config.
 * @param string $key    xAxis, yAxis, groupBy or collapseBy.
 * @return array{slug:string,title:string,type:string,func:string}
 */
function vpress_figure_axis( array $values, string $key ): array {
	$axis = isset( $values[ $key ] ) && is_array( $values[ $key ] ) ? $values[ $key ] : array();
	$slug = isset( $axis['slug'] ) && is_scalar( $axis['slug'] ) ? (string) $axis['slug'] : '';
	return array(
		'slug'  => $slug,
		'title' => isset( $axis['title'] ) && is_scalar( $axis['title'] ) && '' !== trim( (string) $axis['title'] ) ? (string) $axis['title'] : $slug,
		'type'  => isset( $axis['type'] ) && is_string( $axis['type'] ) ? $axis['type'] : '',
		'func'  => isset( $axis['func'] ) && is_string( $axis['func'] ) ? $axis['func'] : '',
	);
}

/**
 * Format a number with the chart's decimals, prefix and suffix.
 *
 * Without a configured `decimals`, whole numbers print with none and others
 * with two, so the output never depends on float noise.
 *
 * @param float|int|string $number Value.
 * @param array            $values Chart config.
 * @return string
 */
function vpress_figure_format_number( $number, array $values ): string {
	$number = (float) $number;
	if ( isset( $values['decimals'] ) && is_numeric( $values['decimals'] ) ) {
		$decimals = max( 0, min( 10, (int) $values['decimals'] ) );
	} else {
		$decimals = floor( $number ) === $number ? 0 : 2;
	}
	$prefix = isset( $values['preffix'] ) && is_scalar( $values['preffix'] ) ? (string) $values['preffix'] : '';
	$suffix = isset( $values['suffix'] ) && is_scalar( $values['suffix'] ) ? (string) $values['suffix'] : '';
	return $prefix . number_format_i18n( $number, $decimals ) . $suffix;
}

/**
 * How many decimals a value was written with ("2.1" → 1, 3925 → 0).
 *
 * @param mixed $value Number or numeric string.
 * @return int 0–10.
 */
function vpress_figure_value_decimals( $value ): int {
	$text = is_string( $value ) ? trim( $value ) : rtrim( rtrim( sprintf( '%.10F', (float) $value ), '0' ), '.' );
	$dot  = strpos( $text, '.' );
	if ( false === $dot || false !== stripos( $text, 'e' ) ) {
		return 0;
	}
	return min( 10, strlen( rtrim( substr( $text, $dot + 1 ), '0' ) ) );
}

/**
 * A value the author typed (an annotation's position), in the chart's format
 * but never with fewer decimals than it was written with: with decimals 0,
 * a line at 2.1 must not read "2".
 *
 * @param float|int|string $number Value.
 * @param array            $values Chart config.
 * @return string
 */
function vpress_figure_format_exact( $number, array $values ): string {
	$own = vpress_figure_value_decimals( $number );
	if ( $own > 0 && ( ! isset( $values['decimals'] ) || ! is_numeric( $values['decimals'] ) || (int) $values['decimals'] < $own ) ) {
		$values['decimals'] = $own;
	}
	return vpress_figure_format_number( $number, $values );
}

/**
 * A number with no chart formatting: no prefix, suffix or fixed decimals.
 * For an axis the chart's number format does not describe.
 *
 * @param float|int|string $number Value.
 * @return string
 */
function vpress_figure_format_plain( $number ): string {
	$number = (float) $number;
	return number_format_i18n( $number, floor( $number ) === $number ? 0 : 2 );
}

/**
 * Totals of a numeric column per category, in first-seen category order.
 *
 * Several rows per category (one per series when grouped) are combined the
 * way the axis aggregate combines: summed for sum/count (and no func),
 * min/max for min/max, averaged otherwise.
 *
 * @param array  $rows     Result rows.
 * @param string $category Category column.
 * @param string $measure  Numeric column.
 * @param string $func     Aggregate of the measure axis.
 * @return array<string,float>
 */
function vpress_figure_totals( array $rows, string $category, string $measure, string $func ): array {
	$groups = array();
	foreach ( $rows as $row ) {
		if ( ! isset( $row[ $measure ] ) || ! is_numeric( $row[ $measure ] ) ) {
			continue;
		}
		$key              = (string) ( $row[ $category ] ?? '' );
		$groups[ $key ][] = (float) $row[ $measure ];
	}

	$totals = array();
	foreach ( $groups as $key => $numbers ) {
		switch ( strtolower( $func ) ) {
			case 'min':
				$totals[ $key ] = min( $numbers );
				break;
			case 'max':
				$totals[ $key ] = max( $numbers );
				break;
			case 'mean':
			case 'avg':
				$totals[ $key ] = array_sum( $numbers ) / count( $numbers );
				break;
			default:
				$totals[ $key ] = array_sum( $numbers );
		}
	}
	return $totals;
}

/**
 * Key of the highest and lowest value (first one wins on ties).
 *
 * @param array<string,float> $totals Values by key.
 * @return array{0:string,1:string} [ max key, min key ]
 */
function vpress_figure_extremes( array $totals ): array {
	$max_key = null;
	$min_key = null;
	foreach ( $totals as $key => $value ) {
		if ( null === $max_key || $value > $totals[ $max_key ] ) {
			$max_key = $key;
		}
		if ( null === $min_key || $value < $totals[ $min_key ] ) {
			$min_key = $key;
		}
	}
	return array( (string) $max_key, (string) $min_key );
}

/**
 * Distinct non-empty values of a column, in first-seen order.
 *
 * @param array  $rows   Result rows.
 * @param string $column Column.
 * @return string[]
 */
function vpress_figure_distinct( array $rows, string $column ): array {
	$seen = array();
	foreach ( $rows as $row ) {
		if ( isset( $row[ $column ] ) && '' !== (string) $row[ $column ] ) {
			$seen[ (string) $row[ $column ] ] = true;
		}
	}
	return array_map( 'strval', array_keys( $seen ) );
}

/**
 * Numeric values of a column.
 *
 * @param array  $rows   Result rows.
 * @param string $column Column.
 * @return float[]
 */
function vpress_figure_numbers( array $rows, string $column ): array {
	$numbers = array();
	foreach ( $rows as $row ) {
		if ( isset( $row[ $column ] ) && is_numeric( $row[ $column ] ) ) {
			$numbers[] = (float) $row[ $column ];
		}
	}
	return $numbers;
}

/**
 * Deterministic text alternative for a chart (no LLM, no randomness).
 *
 * The result is plain text; escape it on output.
 *
 * @param object $chart Chart row.
 * @param array  $rows  Rows from vpress_figure_rows().
 * @return string
 */
function vpress_figure_alt_text( object $chart, array $rows ): string {
	if ( empty( $rows ) ) {
		return __( 'No data available for this chart.', 'vpress' );
	}

	$values = vpress_figure_config( $chart );
	$type   = isset( $values['chart'] ) && is_string( $values['chart'] ) ? $values['chart'] : 'bars';
	$x      = vpress_figure_axis( $values, 'xAxis' );
	$y      = vpress_figure_axis( $values, 'yAxis' );
	$fmt    = static function ( $number ) use ( $values ) {
		return vpress_figure_format_number( $number, $values );
	};

	$text = vpress_figure_alt_for_type( $type, $values, $rows, $x, $y, $fmt );
	if ( vpress_figure_rows_truncated( $rows ) ) {
		$text .= vpress_figure_partial_suffix();
	}

	// The whole point of an annotation is the editorial emphasis it carries,
	// so it has to reach a screen-reader user, who otherwise gets the numbers
	// and nothing else.
	$annotations = vpress_figure_alt_annotations( $values, $rows, $x, $y );
	return '' === $annotations ? $text : $text . ' ' . $annotations;
}

/**
 * The chart's annotations as one sentence, or '' when it has none.
 *
 * Only labelled annotations are named: an unlabelled rule says nothing a
 * reader could act on, and "(500)" on its own is noise, not emphasis.
 *
 * Each is placed the way the chart draws it (see
 * vpress_figure_annotation_position()), and one the chart does not draw,
 * on a category its data does not have, is left out.
 *
 * @param array $values Chart config.
 * @param array $rows   Rows.
 * @param array $x      x axis.
 * @param array $y      y axis.
 * @return string Plain text; escaped on output like the rest of the alt text.
 */
function vpress_figure_alt_annotations( array $values, array $rows, array $x, array $y ): string {
	$annotations = vpress_figure_annotations( $values );
	if ( empty( $annotations ) ) {
		return '';
	}

	$axes  = array(
		'x' => $x,
		'y' => $y,
	);
	$drawn = array();
	$dates = array();
	foreach ( $axes as $key => $axis ) {
		if ( 'ordinal' === $axis['type'] ) {
			$drawn[ $key ] = array_flip( vpress_figure_distinct( $rows, $axis['slug'] ) );
		} elseif ( 'date' === $axis['type'] ) {
			$dates[ $key ] = vpress_figure_date_labeler( vpress_figure_distinct( $rows, $axis['slug'] ), $values );
		}
	}

	// '' for a value with no usable position, null for one the chart does not draw.
	$label_for = static function ( string $key, $value ) use ( $axes, $drawn, $dates, $values ) {
		if ( ! is_scalar( $value ) || is_bool( $value ) || '' === trim( (string) $value ) ) {
			return '';
		}
		if ( isset( $drawn[ $key ] ) ) {
			$category = (string) $value;
			return isset( $drawn[ $key ][ $category ] ) ? sanitize_text_field( $category ) : null;
		}
		if ( isset( $dates[ $key ] ) ) {
			return sanitize_text_field( $dates[ $key ]( (string) $value ) );
		}
		return is_numeric( $value ) ? vpress_figure_format_exact( $value, $values ) : sanitize_text_field( (string) $value );
	};

	$parts = array();
	foreach ( $annotations as $annotation ) {
		// Not drawn outside a story, so not described either.
		if ( true === ( $annotation['storyOnly'] ?? null ) ) {
			continue;
		}
		$label = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) ( $annotation['label'] ?? '' ) ) ) );
		if ( '' === $label ) {
			continue;
		}
		$where = vpress_figure_annotation_position( $annotation, $axes, $label_for );
		if ( null === $where ) {
			continue;
		}
		if ( '' === $where ) {
			$parts[] = $label;
			continue;
		}
		/* translators: 1: annotation label, 2: where on the chart it sits. */
		$parts[] = sprintf( _x( '%1$s (%2$s)', 'annotation in a chart description', 'vpress' ), $label, $where );
	}

	if ( empty( $parts ) ) {
		return '';
	}

	return sprintf(
		/* translators: %s: the chart's annotations, separated by semicolons. */
		_n( 'Annotated: %s.', 'Annotated: %s.', count( $parts ), 'vpress' ),
		implode( '; ', $parts )
	);
}

/**
 * The chart's annotations, in config order, with unrenderable ones removed.
 *
 * Read-side only: the REST layer sanitises on write, so this exists for a
 * config hand-edited in the database or saved before that guard shipped.
 *
 * @param array $values Chart config.
 * @return array[]
 */
function vpress_figure_annotations( array $values ): array {
	if ( empty( $values['annotations'] ) || ! is_array( $values['annotations'] ) ) {
		return array();
	}
	$types = array( 'line', 'point', 'range', 'text' );
	return array_values(
		array_filter(
			$values['annotations'],
			static function ( $annotation ) use ( $types ) {
				return is_array( $annotation )
					&& isset( $annotation['type'] )
					&& in_array( $annotation['type'], $types, true );
			}
		)
	);
}

/**
 * Where one annotation sits, as text.
 *
 * - A text note on a category (a country on horizontal bars) names that
 *   category. On a number or date axis its x and y are only where the label
 *   is drawn, so "(150,000.0)" would describe the layout: there it is its
 *   words alone.
 * - A line sits at its `value`, and a range spans `from`/`to`, on their axis.
 * - A point is named by its category: the x on vertical bars and timelines,
 *   the y on horizontal bars, where the categories run down the side.
 *
 * @param array    $annotation One annotation.
 * @param array    $axes       ['x' => axis, 'y' => axis].
 * @param callable $label_for  fn( 'x'|'y', value ): string|null.
 * @return string|null '' when it has no usable position; null when the chart
 *                     does not draw it.
 */
function vpress_figure_annotation_position( array $annotation, array $axes, callable $label_for ): ?string {
	$axis = static function ( $key, string $fallback ): string {
		return 'x' === $key || 'y' === $key ? $key : $fallback;
	};

	$horizontal = 'linear' === $axes['x']['type'] && 'linear' !== $axes['y']['type'] && '' !== $axes['y']['type'];
	$category   = $horizontal ? 'y' : 'x';

	switch ( $annotation['type'] ) {
		case 'text':
			return 'ordinal' === $axes[ $category ]['type'] ? $label_for( $category, $annotation[ $category ] ?? null ) : '';
		case 'line':
			return $label_for( $axis( $annotation['axis'] ?? null, 'y' ), $annotation['value'] ?? null );
		case 'range':
			$key  = $axis( $annotation['axis'] ?? null, 'x' );
			$from = $label_for( $key, $annotation['from'] ?? null );
			$to   = $label_for( $key, $annotation['to'] ?? null );
			if ( '' === $from || '' === $to ) {
				return '';
			}
			if ( null === $from || null === $to ) {
				return null;
			}
			/* translators: 1: start of an annotated range, 2: its end. */
			return sprintf( _x( '%1$s to %2$s', 'annotated range in a chart description', 'vpress' ), $from, $to );
		default:
			return $label_for( $category, $annotation[ $category ] ?? null );
	}
}

/**
 * The per-type sentence of vpress_figure_alt_text().
 *
 * @param string   $type   Chart type.
 * @param array    $values Chart config.
 * @param array    $rows   Rows (non-empty).
 * @param array    $x      x axis.
 * @param array    $y      y axis.
 * @param callable $fmt    Number formatter.
 * @return string
 */
function vpress_figure_alt_for_type( string $type, array $values, array $rows, array $x, array $y, callable $fmt ): string {
	switch ( $type ) {
		case 'bars':
			return vpress_figure_alt_bars( $values, $rows, $x, $y, $fmt );
		case 'timeline':
			return vpress_figure_alt_timeline( $values, $rows, $x, $y, $fmt );
		case 'scatter':
			return vpress_figure_alt_scatter( $rows, $x, $y, $fmt );
		case 'heatmap':
			return vpress_figure_alt_heatmap( $values, $rows, $x, $y, $fmt );
		case 'map':
			return vpress_figure_alt_map( $rows, $x, $y, $fmt );
	}

	$names = array(
		/* translators: chart type name at the start of a sentence. */
		'spineplot' => __( 'Spine plot', 'vpress' ),
		/* translators: chart type name at the start of a sentence. */
		'treemap'   => __( 'Treemap', 'vpress' ),
	);
	$name = $names[ $type ] ?? __( 'Chart', 'vpress' );

	return sprintf(
		/* translators: 1: chart type, 2: measure title, 3: category title, 4: number of data points. */
		_n( '%1$s of %2$s by %3$s, %4$s data point.', '%1$s of %2$s by %3$s, %4$s data points.', count( $rows ), 'vpress' ),
		$name,
		$y['title'],
		$x['title'],
		number_format_i18n( count( $rows ) )
	);
}

/**
 * Bars (and stacked bars): the category axis is the non-linear one.
 *
 * @param array    $values Chart config.
 * @param array    $rows   Rows.
 * @param array    $x      x axis.
 * @param array    $y      y axis.
 * @param callable $fmt    Number formatter.
 * @return string
 */
function vpress_figure_alt_bars( array $values, array $rows, array $x, array $y, callable $fmt ): string {
	// Horizontal bars put the categories on y and the measure on x.
	$horizontal = 'linear' === $x['type'] && 'linear' !== $y['type'];
	$category   = $horizontal ? $y : $x;
	$measure    = $horizontal ? $x : $y;

	$totals = vpress_figure_totals( $rows, $category['slug'], $measure['slug'], $measure['func'] );
	$n      = count( $totals );
	if ( 0 === $n ) {
		return __( 'No data available for this chart.', 'vpress' );
	}
	list( $max_key, $min_key ) = vpress_figure_extremes( $totals );

	if ( 1 === $n ) {
		// One bar (a story step filtered to one category, say): name it once.
		$text = sprintf(
			/* translators: 1: measure title, 2: category title, 3: the category, 4: its value. */
			__( 'Bar chart of %1$s by %2$s, one category: %3$s (%4$s).', 'vpress' ),
			$measure['title'],
			$category['title'],
			$max_key,
			$fmt( $totals[ $max_key ] )
		);
	} else {
		$text = sprintf(
			/* translators: 1: measure title, 2: category title, 3: number of categories, 4: category with the highest value, 5: highest value, 6: category with the lowest value, 7: lowest value. */
			_n(
				'Bar chart of %1$s by %2$s, %3$s category. Highest: %4$s (%5$s); lowest: %6$s (%7$s).',
				'Bar chart of %1$s by %2$s, %3$s categories. Highest: %4$s (%5$s); lowest: %6$s (%7$s).',
				$n,
				'vpress'
			),
			$measure['title'],
			$category['title'],
			number_format_i18n( $n ),
			$max_key,
			$fmt( $totals[ $max_key ] ),
			$min_key,
			$fmt( $totals[ $min_key ] )
		);
	}

	$group = vpress_figure_axis( $values, 'groupBy' );
	if ( '' !== $group['slug'] && $group['slug'] !== $category['slug'] ) {
		$k     = count( vpress_figure_distinct( $rows, $group['slug'] ) );
		$text .= ' ' . ( empty( $values['stackedBars'] )
			? sprintf(
				/* translators: 1: grouping title, 2: number of series. */
				_n( 'Grouped by %1$s, %2$s series.', 'Grouped by %1$s, %2$s series.', $k, 'vpress' ),
				$group['title'],
				number_format_i18n( $k )
			)
			: sprintf(
				/* translators: 1: grouping title, 2: number of series. */
				_n( 'Stacked by %1$s, %2$s series.', 'Stacked by %1$s, %2$s series.', $k, 'vpress' ),
				$group['title'],
				number_format_i18n( $k )
			) );
	}

	return $text;
}

/**
 * A PHP date format for the d3-style one the editor stores ('%Y-%m-%d'),
 * or '' when the string carries a token this does not know.
 *
 * @param string $format d3 format string.
 * @return string
 */
function vpress_figure_php_date_format( string $format ): string {
	$php = strtr(
		trim( $format ),
		array(
			'%Y' => 'Y',
			'%y' => 'y',
			'%m' => 'm',
			'%d' => 'd',
			'%e' => 'j',
			'%b' => 'M',
			'%B' => 'F',
			'%H' => 'H',
			'%M' => 'i',
			'%S' => 's',
		)
	);
	return ( '' === $php || false !== strpos( $php, '%' ) ) ? '' : $php;
}

/**
 * Date formats the timeline tries, in order: the chart's own first, then
 * ISO, then the forms a CSV usually carries.
 *
 * Day-first before month-first, because the editor's own detector lists
 * '%d/%m/%Y' and the admin is Spanish — so an ambiguous '01/02/2026' is read
 * the way the chart itself drew it.
 *
 * @param array $values Chart config.
 * @return string[]
 */
function vpress_figure_date_formats( array $values ): array {
	$formats = array( 'Y-m-d', 'Y-m-d H:i:s', 'Y-m-d\TH:i:s', 'Y/m/d', 'd/m/Y', 'm/d/Y', 'd-m-Y', 'Y-n-j', 'j/n/Y', 'Y-m', 'Y' );
	$chart   = isset( $values['dateFormat'] ) && is_string( $values['dateFormat'] )
		? vpress_figure_php_date_format( $values['dateFormat'] )
		: '';
	if ( '' !== $chart ) {
		array_unshift( $formats, $chart );
	}
	return $formats;
}

/**
 * Timestamps for $keys under the first format that parses every one of them,
 * or null when none does.
 *
 * Each value is round-tripped through its format, so a near miss PHP would
 * otherwise coerce ('2026-13-40', or '5' read as the year 5) counts as a
 * failure rather than as a wrong date.
 *
 * @param string[] $keys    x values.
 * @param string[] $formats Candidate PHP date formats.
 * @return array<string,int>|null Timestamp by value.
 */
function vpress_figure_parse_dates( array $keys, array $formats ): ?array {
	foreach ( $formats as $format ) {
		$stamps = vpress_figure_parse_dates_as( $keys, $format );
		if ( null !== $stamps ) {
			return $stamps;
		}
	}
	return null;
}

/**
 * Timestamps for $keys under one format, or null when any fails to parse.
 *
 * @param string[] $keys   Values.
 * @param string   $format PHP date format.
 * @return array<string,int>|null
 */
function vpress_figure_parse_dates_as( array $keys, string $format ): ?array {
	$utc    = new DateTimeZone( 'UTC' );
	$stamps = array();
	foreach ( $keys as $key ) {
		// '!' zeroes every field the format does not set, so a value
		// carrying no time does not inherit the time of this request.
		$date = DateTime::createFromFormat( '!' . $format, $key, $utc );
		if ( false === $date || $date->format( $format ) !== $key ) {
			return null;
		}
		$stamps[ $key ] = $date->getTimestamp();
	}
	return $stamps;
}

/**
 * Turns a date axis's raw values into words: years when every value is 1
 * January (yearly data, stored as '1990-01-01'), else the site's date
 * format. The axis is read with ONE format, the first that parses all of
 * its values, so an ambiguous '01/02/2026' reads the way the axis does.
 * A value that format cannot read is returned as written.
 *
 * @param string[] $keys   The axis's values.
 * @param array    $values Chart config.
 * @return callable fn( string ): string
 */
function vpress_figure_date_labeler( array $keys, array $values ): callable {
	$format = null;
	$stamps = null;
	foreach ( vpress_figure_date_formats( $values ) as $candidate ) {
		$stamps = vpress_figure_parse_dates_as( $keys, $candidate );
		if ( null !== $stamps ) {
			$format = $candidate;
			break;
		}
	}
	if ( null === $format ) {
		return static function ( string $value ): string {
			return $value;
		};
	}

	$yearly = ! empty( $stamps );
	foreach ( (array) $stamps as $stamp ) {
		if ( '01-01 00:00:00' !== gmdate( 'm-d H:i:s', $stamp ) ) {
			$yearly = false;
			break;
		}
	}
	$out = $yearly ? 'Y' : (string) get_option( 'date_format', 'F j, Y' );

	return static function ( string $value ) use ( $format, $out ): string {
		$one = vpress_figure_parse_dates_as( array( $value ), $format );
		return null === $one ? $value : wp_date( $out, $one[ $value ], new DateTimeZone( 'UTC' ) );
	};
}

/**
 * Rose, fell or was flat, from the first value to the last.
 *
 * @param float $from First value.
 * @param float $to   Last value.
 * @return string
 */
function vpress_figure_trend( float $from, float $to ): string {
	if ( $to > $from ) {
		/* translators: the value went up over time. */
		return __( 'rose', 'vpress' );
	}
	if ( $to < $from ) {
		/* translators: the value went down over time. */
		return __( 'fell', 'vpress' );
	}
	/* translators: the value did not change over time. */
	return __( 'was flat', 'vpress' );
}

/**
 * Timeline: points ordered by x, one sentence for one line and a clause per
 * line when the chart is grouped.
 *
 * The order IS the sentence: it decides which point is first and which is
 * last, and so whether the measure is reported as having risen or fallen.
 * Dataset columns are created TEXT, so ordering the raw values as strings
 * puts '01/02/2026' before '31/01/2026' and can invert that claim. The values
 * are parsed as dates instead, and when they do not all parse the trend
 * clause is dropped rather than guessed — a screen-reader user is better
 * served by "3 points" than by a confident wrong direction.
 *
 * Lines are never added together: a chart of Mexico and the world does not
 * have a line at their sum.
 *
 * @param array    $values Chart config.
 * @param array    $rows   Rows.
 * @param array    $x      x axis.
 * @param array    $y      y axis.
 * @param callable $fmt    Number formatter.
 * @return string
 */
function vpress_figure_alt_timeline( array $values, array $rows, array $x, array $y, callable $fmt ): string {
	// A grouping that draws one line (a filter left one series) reads as one line.
	$group = vpress_figure_axis( $values, 'groupBy' );
	if ( '' !== $group['slug'] && $group['slug'] !== $x['slug'] && count( vpress_figure_distinct( $rows, $group['slug'] ) ) > 1 ) {
		return vpress_figure_alt_timeline_lines( $values, $rows, $x, $y, $group, $fmt );
	}

	$totals = vpress_figure_totals( $rows, $x['slug'], $y['slug'], $y['func'] );
	if ( empty( $totals ) ) {
		return __( 'No data available for this chart.', 'vpress' );
	}
	$keys   = array_map( 'strval', array_keys( $totals ) );
	$stamps = vpress_figure_parse_dates( $keys, vpress_figure_date_formats( $values ) );

	if ( null === $stamps ) {
		return sprintf(
			/* translators: 1: measure title, 2: time axis title, 3: number of points. */
			_n(
				'Line chart of %1$s over %2$s, %3$s point.',
				'Line chart of %1$s over %2$s, %3$s points.',
				count( $keys ),
				'vpress'
			),
			$y['title'],
			$x['title'],
			number_format_i18n( count( $keys ) )
		);
	}

	usort(
		$keys,
		static function ( $a, $b ) use ( $stamps ) {
			return $stamps[ $a ] <=> $stamps[ $b ];
		}
	);
	$first  = $keys[0];
	$last   = $keys[ count( $keys ) - 1 ];
	$y_from = $totals[ $first ];
	$y_to   = $totals[ $last ];
	$date   = vpress_figure_date_labeler( $keys, $values );

	return sprintf(
		/* translators: 1: measure title, 2: time axis title, 3: first x value, 4: last x value, 5: number of points, 6: rose/fell/was flat, 7: first value, 8: last value. */
		_n(
			'Line chart of %1$s over %2$s from %3$s to %4$s, %5$s point; %1$s %6$s from %7$s to %8$s.',
			'Line chart of %1$s over %2$s from %3$s to %4$s, %5$s points; %1$s %6$s from %7$s to %8$s.',
			count( $keys ),
			'vpress'
		),
		$y['title'],
		$x['title'],
		$date( $first ),
		$date( $last ),
		number_format_i18n( count( $keys ) ),
		vpress_figure_trend( $y_from, $y_to ),
		$fmt( $y_from ),
		$fmt( $y_to )
	);
}

/**
 * A grouped timeline: one clause per line, in first-seen order, the first
 * five named and the rest counted.
 *
 * @param array    $values Chart config.
 * @param array    $rows   Rows.
 * @param array    $x      x axis.
 * @param array    $y      y axis.
 * @param array    $group  groupBy axis.
 * @param callable $fmt    Number formatter.
 * @return string
 */
function vpress_figure_alt_timeline_lines( array $values, array $rows, array $x, array $y, array $group, callable $fmt ): string {
	$series = array();
	foreach ( vpress_figure_distinct( $rows, $group['slug'] ) as $name ) {
		$own    = array_values(
			array_filter(
				$rows,
				static function ( $row ) use ( $group, $name ) {
					return (string) ( $row[ $group['slug'] ] ?? '' ) === $name;
				}
			)
		);
		$totals = vpress_figure_totals( $own, $x['slug'], $y['slug'], $y['func'] );
		if ( $totals ) {
			$series[ $name ] = $totals;
		}
	}
	if ( empty( $series ) ) {
		return __( 'No data available for this chart.', 'vpress' );
	}

	$points = 0;
	$keys   = array();
	foreach ( $series as $totals ) {
		$points += count( $totals );
		$keys   += array_fill_keys( array_map( 'strval', array_keys( $totals ) ), true );
	}
	$keys   = array_keys( $keys );
	$stamps = vpress_figure_parse_dates( array_map( 'strval', $keys ), vpress_figure_date_formats( $values ) );

	$k          = count( $series );
	$lines_text = sprintf(
		/* translators: %s: number of lines in a line chart. */
		_n( '%s line', '%s lines', $k, 'vpress' ),
		number_format_i18n( $k )
	);
	$points_text = sprintf(
		/* translators: %s: number of points in a line chart. */
		_n( '%s point', '%s points', $points, 'vpress' ),
		number_format_i18n( $points )
	);

	if ( null === $stamps ) {
		return sprintf(
			/* translators: 1: measure title, 2: time axis title, 3: "2 lines", 4: grouping title, 5: "4 points". */
			__( 'Line chart of %1$s over %2$s, %3$s by %4$s, %5$s.', 'vpress' ),
			$y['title'],
			$x['title'],
			$lines_text,
			$group['title'],
			$points_text
		);
	}

	$by_time = static function ( $a, $b ) use ( $stamps ) {
		return $stamps[ (string) $a ] <=> $stamps[ (string) $b ];
	};
	usort( $keys, $by_time );
	$date = vpress_figure_date_labeler( array_map( 'strval', $keys ), $values );

	$clauses = array();
	foreach ( array_slice( $series, 0, 5, true ) as $name => $totals ) {
		$own = array_map( 'strval', array_keys( $totals ) );
		usort( $own, $by_time );
		$from      = $totals[ $own[0] ];
		$to        = $totals[ $own[ count( $own ) - 1 ] ];
		$clauses[] = sprintf(
			/* translators: 1: line name, 2: rose/fell/was flat, 3: first value, 4: last value. */
			_x( '%1$s %2$s from %3$s to %4$s', 'one line of a line chart', 'vpress' ),
			(string) $name,
			vpress_figure_trend( $from, $to ),
			$fmt( $from ),
			$fmt( $to )
		);
	}
	if ( $k > 5 ) {
		$clauses[] = sprintf(
			/* translators: %s: number of lines not named. */
			_n( 'and %s more line', 'and %s more lines', $k - 5, 'vpress' ),
			number_format_i18n( $k - 5 )
		);
	}

	return sprintf(
		/* translators: 1: measure title, 2: time axis title, 3: first x value, 4: last x value, 5: "2 lines", 6: grouping title, 7: "4 points", 8: one clause per line, separated by semicolons. */
		__( 'Line chart of %1$s over %2$s from %3$s to %4$s, %5$s by %6$s, %7$s. %8$s.', 'vpress' ),
		$y['title'],
		$x['title'],
		$date( (string) $keys[0] ),
		$date( (string) $keys[ count( $keys ) - 1 ] ),
		$lines_text,
		$group['title'],
		$points_text,
		implode( '; ', $clauses )
	);
}

/**
 * Scatter: ranges of both axes.
 *
 * @param array    $rows Rows.
 * @param array    $x    x axis.
 * @param array    $y    y axis.
 * @param callable $fmt  Number formatter.
 * @return string
 */
function vpress_figure_alt_scatter( array $rows, array $x, array $y, callable $fmt ): string {
	$xs = vpress_figure_numbers( $rows, $x['slug'] );
	$ys = vpress_figure_numbers( $rows, $y['slug'] );
	if ( empty( $xs ) || empty( $ys ) ) {
		return __( 'No data available for this chart.', 'vpress' );
	}

	return sprintf(
		/* translators: 1: y title, 2: x title, 3: number of points, 4: x minimum, 5: x maximum, 6: y minimum, 7: y maximum. */
		_n(
			'Scatter plot of %1$s against %2$s, %3$s point; %2$s ranges %4$s–%5$s, %1$s ranges %6$s–%7$s.',
			'Scatter plot of %1$s against %2$s, %3$s points; %2$s ranges %4$s–%5$s, %1$s ranges %6$s–%7$s.',
			count( $rows ),
			'vpress'
		),
		$y['title'],
		$x['title'],
		number_format_i18n( count( $rows ) ),
		// The chart's number format describes the measure (y), not x.
		vpress_figure_format_plain( min( $xs ) ),
		vpress_figure_format_plain( max( $xs ) ),
		$fmt( min( $ys ) ),
		$fmt( max( $ys ) )
	);
}

/**
 * Heat map: grid size and the hottest cell.
 *
 * @param array    $values Chart config.
 * @param array    $rows   Rows.
 * @param array    $x      x axis.
 * @param array    $y      y axis.
 * @param callable $fmt    Number formatter.
 * @return string
 */
function vpress_figure_alt_heatmap( array $values, array $rows, array $x, array $y, callable $fmt ): string {
	$value = vpress_figure_axis( $values, 'collapseBy' );
	$best  = null;
	foreach ( $rows as $row ) {
		if ( isset( $row[ $value['slug'] ] ) && is_numeric( $row[ $value['slug'] ] ) && ( null === $best || (float) $row[ $value['slug'] ] > (float) $best[ $value['slug'] ] ) ) {
			$best = $row;
		}
	}
	if ( null === $best ) {
		return __( 'No data available for this chart.', 'vpress' );
	}

	return sprintf(
		/* translators: 1: value title, 2: x title, 3: y title, 4: number of rows, 5: number of columns, 6: highest value, 7: its x, 8: its y. */
		__( 'Heat map of %1$s by %2$s and %3$s, %4$s×%5$s cells; highest %6$s at (%7$s,%8$s).', 'vpress' ),
		$value['title'],
		$x['title'],
		$y['title'],
		number_format_i18n( count( vpress_figure_distinct( $rows, $y['slug'] ) ) ),
		number_format_i18n( count( vpress_figure_distinct( $rows, $x['slug'] ) ) ),
		$fmt( $best[ $value['slug'] ] ),
		(string) ( $best[ $x['slug'] ] ?? '' ),
		(string) ( $best[ $y['slug'] ] ?? '' )
	);
}

/**
 * Map: regions are the x column, the fill value is the y column.
 *
 * @param array    $rows Rows.
 * @param array    $x    x axis (region).
 * @param array    $y    y axis (value).
 * @param callable $fmt  Number formatter.
 * @return string
 */
function vpress_figure_alt_map( array $rows, array $x, array $y, callable $fmt ): string {
	$totals = vpress_figure_totals( $rows, $x['slug'], $y['slug'], $y['func'] );
	$n      = count( $totals );
	if ( 0 === $n ) {
		return __( 'No data available for this chart.', 'vpress' );
	}
	list( $max_key, $min_key ) = vpress_figure_extremes( $totals );

	return sprintf(
		/* translators: 1: value title, 2: number of regions, 3: region with the highest value, 4: highest value, 5: region with the lowest value, 6: lowest value. */
		_n(
			'Map of %1$s by region, %2$s region; highest %3$s (%4$s), lowest %5$s (%6$s).',
			'Map of %1$s by region, %2$s regions; highest %3$s (%4$s), lowest %5$s (%6$s).',
			$n,
			'vpress'
		),
		$y['title'],
		number_format_i18n( $n ),
		$max_key,
		$fmt( $totals[ $max_key ] ),
		$min_key,
		$fmt( $totals[ $min_key ] )
	);
}

/**
 * Data-table fallback: a collapsed `<details>` with every column of the rows.
 *
 * Column headers use the axis titles where a slug matches, else the raw
 * slug. At most VPRESS_FIGURE_TABLE_MAX_ROWS rows are printed; a final row
 * says how many were left out. Numeric cells get a right-aligned class, and
 * values of the chart's measure columns use the chart's number format.
 *
 * @param object $chart Chart row.
 * @param array  $rows  Rows from vpress_figure_rows().
 * @return string Escaped markup, or '' when there are no rows.
 */
function vpress_figure_data_table( object $chart, array $rows ): string {
	if ( empty( $rows ) ) {
		return '';
	}

	$values  = vpress_figure_config( $chart );
	$labels  = array();
	$measure = array();
	foreach ( array( 'xAxis', 'yAxis', 'groupBy', 'collapseBy' ) as $key ) {
		$axis = vpress_figure_axis( $values, $key );
		if ( '' === $axis['slug'] ) {
			continue;
		}
		if ( ! isset( $labels[ $axis['slug'] ] ) ) {
			$labels[ $axis['slug'] ] = $axis['title'];
		}
		if ( 'linear' === $axis['type'] ) {
			$measure[ $axis['slug'] ] = true;
		}
	}

	$columns = array();
	foreach ( $rows as $row ) {
		foreach ( array_keys( $row ) as $column ) {
			$columns[ (string) $column ] = true;
		}
	}
	$columns = array_map( 'strval', array_keys( $columns ) );

	$title = vpress_figure_title( $chart );
	if ( '' === $title ) {
		/* translators: %d: chart id. */
		$title = sprintf( __( 'Chart %d', 'vpress' ), (int) ( $chart->id ?? 0 ) );
	}

	$html  = '<details class="vpress-figure__data"><summary>' . esc_html__( 'View data', 'vpress' ) . '</summary>';
	$html .= '<table class="vpress-figure__table"><caption>' . esc_html( $title ) . '</caption><thead><tr>';
	foreach ( $columns as $column ) {
		$html .= '<th scope="col">' . esc_html( $labels[ $column ] ?? $column ) . '</th>';
	}
	$html .= '</tr></thead><tbody>';

	foreach ( array_slice( $rows, 0, VPRESS_FIGURE_TABLE_MAX_ROWS ) as $row ) {
		$html .= '<tr>';
		foreach ( $columns as $column ) {
			$cell = isset( $row[ $column ] ) ? (string) $row[ $column ] : '';
			if ( '' !== $cell && is_numeric( $cell ) ) {
				$text  = isset( $measure[ $column ] ) ? vpress_figure_format_number( $cell, $values ) : $cell;
				$html .= '<td class="vpress-figure__num">' . esc_html( $text ) . '</td>';
			} else {
				$html .= '<td>' . esc_html( $cell ) . '</td>';
			}
		}
		$html .= '</tr>';
	}

	$more = count( $rows ) - VPRESS_FIGURE_TABLE_MAX_ROWS;
	if ( $more > 0 ) {
		$html .= '<tr><td colspan="' . esc_attr( (string) count( $columns ) ) . '">' . esc_html(
			sprintf(
				/* translators: %s: number of rows not shown. */
				_n( '… and %s more row', '… and %s more rows', $more, 'vpress' ),
				number_format_i18n( $more )
			) . ( vpress_figure_rows_truncated( $rows ) ? vpress_figure_partial_suffix() : '' )
		) . '</td></tr>';
	}

	$html .= '</tbody></table></details>';
	return $html;
}
