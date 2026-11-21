<?php
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-vpress-query-guard.php';
require_once __DIR__ . '/class-vpress-debug-output.php';
require_once __DIR__ . '/class-vpress-csv.php';

function vpress_clean_string($string) {
  $string = str_replace(' ', '', $string);
  //Replace not allowed characters with _ 
  $string = preg_replace('/[^A-Za-z0-9_]/', '_', $string);
  if(!$string) $string = 'empty';
  return strtolower($string);
}

/**
 * True when every registry row for the dataset behind $table is public
 * (duplicate slugs share one physical table, so one private row wins).
 *
 * Stricter than vpress_anonymous_can_read_dataset() on purpose: /dataset/data
 * returns the raw rows, so a public chart on a dataset (which only exposes
 * the chart's own aggregate query) does not make its rows readable.
 */
function vpress_dataset_is_public( string $table ): bool {
	global $wpdb;
	$slug    = substr( vpress_guard_unquote( $table ), strlen( 'vpress_' ) );
	$private = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}vpresscore_datasets WHERE slug = %s AND (permissions IS NULL OR permissions <> 'public')",
			$slug
		)
	);
	return 0 === (int) $private;
}

function vpress_get_dataset_data( $request ) {
	global $wpdb;

	$external = apply_filters( 'vpress_external_dataset_data', null, $request );
	if ( null !== $external ) {
		return $external;
	}
	if ( 'wordpress' !== $request->get_param( 'dataSource' ) ) {
		return new WP_Error( 'vpress_unsupported_source', __( 'Unsupported data source.', 'vpress' ), array( 'status' => 400 ) );
	}

	$table = vpress_guard_dataset_slug( (string) $request['dataset'] );
	if ( is_wp_error( $table ) ) {
		return $table;
	}
	if ( ! current_user_can( 'edit_posts' ) && ! vpress_dataset_is_public( $table ) ) {
		return new WP_Error( 'vpress_forbidden', __( 'This dataset is private.', 'vpress' ), array( 'status' => 403 ) );
	}

	$page     = max( 1, (int) $request->get_param( 'page' ) );
	$per_page = min( 500, max( 1, (int) $request->get_param( 'perPage' ) ) );
	// The guard returned the registry-checked table quoted; %i quotes it again.
	$table    = vpress_guard_unquote( $table );
	$data     = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i LIMIT %d, %d', $table, ( $page - 1 ) * $per_page, $per_page ) );
	$query    = $wpdb->last_query;
	$total    = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) AS total FROM %i', $table ) );

	if ( $wpdb->last_error ) {
		return vpress_db_error( $wpdb->last_error );
	}
	return array(
		'data'  => $data,
		'query' => vpress_debug_sql( $query ),
		'total' => (int) $total,
	);
}

/**
 * Build (or extend) a dataset table from a CSV header row and return the
 * cleaned, deduplicated column list. Shared by the legacy one-shot upload
 * and the chunked import pipeline (finish-upload).
 */
function vpress_prepare_dataset_table( $table_name, $header_row ) {
  global $wpdb;
  $charset_collate = $wpdb->get_charset_collate();
  require_once ABSPATH . 'wp-admin/includes/upgrade.php';

  $sql_create_dataset = "CREATE TABLE IF NOT EXISTS $table_name (";
  $data = array_map( 'vpress_clean_string', $header_row );
  foreach ( $data as $value ) {
    $duplicates = array_keys( $data, $value );
    if ( count( $duplicates ) > 1 ) {
      foreach ( $duplicates as $k => $v ) {
        $i = $k + 1;
        $data[ $v ] .= "_{$i}";
      }
    }
  }
  foreach ( array_filter( $data ) as $value ) {
    $sql_create_dataset .= "`$value` TEXT NULL, ";
  }
  $sql_create_dataset .= "created TIMESTAMP DEFAULT CURRENT_TIMESTAMP, ";
  $sql_create_dataset .= "updated TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP";
  $sql_create_dataset = rtrim( $sql_create_dataset, ", " );
  $sql_create_dataset .= ") $charset_collate;";
  dbDelta( $sql_create_dataset );

  return array_values( array_filter( $data ) );
}

/**
 * Portable bulk insert used by the CSV upload.
 *
 * Replaces LOAD DATA LOCAL INFILE, which requires `local_infile` on the
 * MySQL server AND `mysqli.allow_local_infile` in PHP — flags shared
 * hostings do not grant. Batched multi-row INSERTs run anywhere WP runs.
 */
function vpress_insert_rows( $table_name, $columns, $rows ) {
  global $wpdb;
  if ( empty( $columns ) || empty( $rows ) ) {
    return 0;
  }
  $values = array();
  foreach ( $rows as $row ) {
    foreach ( $row as $value ) {
      $values[] = (string) $value;
    }
  }
  // The table and every column are bound as %i identifiers and every cell as
  // %s: the statement itself is nothing but placeholders.
  $result = $wpdb->query(
    $wpdb->prepare(
      'INSERT INTO %i (' . implode( ', ', array_fill( 0, count( $columns ), '%i' ) ) . ') VALUES '
        . implode( ', ', array_fill( 0, count( $rows ), '(' . implode( ', ', array_fill( 0, count( $columns ), '%s' ) ) . ')' ) ),
      array_merge( array( $table_name ), array_values( $columns ), $values )
    )
  );
  return $result === false ? 0 : $result;
}

function vpress_upload_dataset( $request ) {
  $permittedExtension = 'csv';
  $permittedTypes = ['text/csv', 'text/plain'];

  $files = $request->get_file_params();
  $headers = $request->get_headers();
  if ( !empty( $files ) && !empty( $files['file'] ) ) {
    $file = $files['file'];
  }
  try {
     // smoke/sanity check
    if (! $file ) {
      throw new Exception( 'Error' );
    }
    // confirm file uploaded via POST
    if (! is_uploaded_file( $file['tmp_name'] ) ) {
      throw new Exception( 'File upload check failed ');
    }
    // confirm no file errors
    if (! $file['error'] === UPLOAD_ERR_OK ) {
      throw new Exception( 'Upload error: ' . $file['error'] );
    }
    // confirm extension meets requirements
    $ext = pathinfo( $file['name'], PATHINFO_EXTENSION );
    if ( $ext !== $permittedExtension ) {
      throw new Exception( 'Invalid extension. ');
    }
    // check type
    $mimeType = mime_content_type($file['tmp_name']);
    if ( !in_array( $file['type'], $permittedTypes )
        || !in_array( $mimeType, $permittedTypes ) ) {
          throw new Exception( 'Invalid mime type' );
    }
    // we've passed our checks, now read and process the file
    $csv = vpress_csv_open( $file['tmp_name'] );
    if ( ! $csv ) {
      throw new Exception( 'Could not read the uploaded file.' );
    }
    $headerFlag = true;
    $header = null;
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();
    require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );

    $file_name = explode('.', $file['name'])[0];
    $table_name = "vpress_" . vpress_clean_string($file_name);

    $columns = array();
    $pending_rows = array();
    $inserted = 0;
    $batch_size = 500;

    while ( ( $data = vpress_csv_read( $csv ) ) !== FALSE ) {
      if ( $headerFlag ) {
        $header = $data;
       
        $headerFlag = false;
        $columns = vpress_prepare_dataset_table( $table_name, $data );
        continue;
      }

      // Skip blank lines (they read as array(null)).
      if ( $data === array( null ) ) {
        continue;
      }

      // Normalize row width to the header, then queue for batched insert.
      $pending_rows[] = array_slice( array_pad( $data, count( $columns ), '' ), 0, count( $columns ) );

      if ( count( $pending_rows ) >= $batch_size ) {
        $inserted += vpress_insert_rows( $table_name, $columns, $pending_rows );
        $pending_rows = array();
      }
    }
    if ( count( $pending_rows ) > 0 ) {
      $inserted += vpress_insert_rows( $table_name, $columns, $pending_rows );
    }

    $csv = null;

    if($wpdb->last_error ) {
      throw new Exception($wpdb->last_error);
    }
    $response = array(
      'data' => $file_name,
      'upload_max_filesize' => ini_get('upload_max_filesize'),
      'query' => "batched INSERT: {$inserted} rows"
    );
    return $response;
  } catch (Exception $e) {
    return vpress_db_error( $e->getMessage() );
  }


}

/**
 * Whether a caller without edit_posts may read dataset $id: it is public,
 * or a public chart is built on it (its viewers need the dataset row).
 *
 * Covers the registry row only (get and dataset-charts). The raw rows behind
 * /dataset/data use the stricter vpress_dataset_is_public(), which a public
 * chart does not satisfy.
 */
function vpress_anonymous_can_read_dataset( int $id, $permissions ): bool {
  global $wpdb;
  if ( 'public' === $permissions ) {
    return true;
  }
  return '1' === (string) $wpdb->get_var( $wpdb->prepare(
    "SELECT EXISTS (SELECT 1 FROM {$wpdb->prefix}vpresscore_charts WHERE dataset_id = %d AND permissions = 'public')",
    $id
  ) );
}

/** The visibility values a dataset row may carry. */
function vpress_dataset_permission_values(): array {
  return array( 'public', 'private' );
}

/**
 * Drops fields only editors may see from a registry row (in place).
 *
 * last_refresh_error can carry fetch diagnostics (host names, transport
 * errors) and is never public.
 *
 * source_url is public provenance for an uploaded dataset and for a plain
 * `url` source — the figure's source line and the schema.org metadata are
 * built on it — but NOT for `gsheet`. A sheet shared as "anyone with the
 * link" is protected by nothing but that link's secrecy, so the URL is the
 * credential rather than a citation: publishing it hands every anonymous
 * caller access to the whole workbook, not just the tab that was imported.
 */
function vpress_dataset_hide_private_fields( $row ): void {
  if ( is_object( $row ) && ! current_user_can( 'edit_posts' ) ) {
    unset( $row->last_refresh_error );
    if ( isset( $row->source_type ) && 'gsheet' === $row->source_type ) {
      unset( $row->source_url );
    }
  }
}

function vpress_get_dataset( $request ) {
  try {
    global $wpdb;
    $id = (int)$request->get_param('id');

    $data = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}vpresscore_datasets WHERE id = %d", $id ) );
    if ($wpdb->last_error) {
      throw new Exception($wpdb->last_error);
    }
    if ( $data && ! current_user_can( 'edit_posts' ) && ! vpress_anonymous_can_read_dataset( $id, $data->permissions ) ) {
      return new WP_Error( 'vpress_forbidden', __( 'This dataset is private.', 'vpress' ), array( 'status' => 403 ) );
    }
    vpress_dataset_hide_private_fields( $data );
    $response = array(
      'data' => $data,
      'query' => vpress_debug_sql( $wpdb->last_query ),
    );
    return $response;
  } catch (Exception $e) {
    return vpress_db_error( $e->getMessage() );
  }
}

function vpress_list_datasets( $request ) {
  try {
    global $wpdb;
    $page = (int)$request->get_param('page');
    $per_page = (int)$request->get_param('perPage');
    $q = strtolower((string)$request->get_param('q'));
    $start_at = $per_page * ($page - 1);

    // Both filters are bound as values, so the statements are fixed text.
    // $see_all: 1 lifts the public-only filter (edit_posts), 0 keeps it.
    // $like: '' when there is no search term, which disables the search.
    $see_all = current_user_can( 'edit_posts' ) ? 1 : 0;
    $like    = $q ? '%' . $wpdb->esc_like( $q ) . '%' : '';

    $total = $wpdb->get_var( $wpdb->prepare(
      "SELECT COUNT(*) AS total FROM {$wpdb->prefix}vpresscore_datasets as d"
        . " WHERE (%d = 1 OR d.permissions = 'public')"
        . " AND (%s = '' OR lower(d.slug) LIKE %s OR lower(d.name) LIKE %s OR lower(d.description) LIKE %s OR lower(d.tag) LIKE %s)",
      array( $see_all, $like, $like, $like, $like, $like )
    ) );
    $data = $wpdb->get_results( $wpdb->prepare(
    "SELECT
      d.*,
      CASE
        WHEN (DATA_LENGTH + INDEX_LENGTH) >= 1048576
          THEN  CONCAT(TRUNCATE((DATA_LENGTH + INDEX_LENGTH) / 1024 / 1024, 1),' ' , 'MB')
        WHEN (DATA_LENGTH + INDEX_LENGTH) < 1048576 AND (DATA_LENGTH + INDEX_LENGTH) >= 1024
          THEN CONCAT(TRUNCATE((DATA_LENGTH + INDEX_LENGTH) / 1024, 1),' ' , 'KB')
        WHEN (DATA_LENGTH + INDEX_LENGTH) < 1024 AND (DATA_LENGTH + INDEX_LENGTH) >= 1024
          THEN CONCAT((DATA_LENGTH + INDEX_LENGTH),' ' , 'Bytes')
      END AS size,
      TABLE_ROWS AS `rows`
    FROM {$wpdb->prefix}vpresscore_datasets as d
    LEFT JOIN information_schema.tables as i
    ON d.slug = SUBSTRING_INDEX(TABLE_NAME, '_', -1)"
        . " WHERE (%d = 1 OR d.permissions = 'public')"
        . " AND (%s = '' OR lower(d.slug) LIKE %s OR lower(d.name) LIKE %s OR lower(d.description) LIKE %s OR lower(d.tag) LIKE %s)"
        . ' ORDER BY updated DESC LIMIT %d, %d',
      array( $see_all, $like, $like, $like, $like, $like, $start_at, $per_page )
    ) );
    if ($wpdb->last_error) {
      throw new Exception($wpdb->last_error );
    }
    foreach ( (array) $data as $row ) {
      vpress_dataset_hide_private_fields( $row );
    }
    $response = array(
      'data' => $data,
      'total' => (int)$total,
      'query' => vpress_debug_sql( $wpdb->last_query ),
    );
    return $response;
  } catch (Exception $e) {
    return vpress_db_error( $e->getMessage() );
  }
}

function vpress_create_dataset( $request ) {
  try {
    global $wpdb;
    $table_name = $wpdb->prefix.'vpresscore_datasets';
    $permissions = $request->get_param('permissions');
    $name = $request->get_param('name');
    $slug = $request->get_param('slug');
    $description = $request->get_param('description');
    $tag = $request->get_param('tag');
    $source = $request->get_param('source');
    $owner_id = (int)$request->get_param('owner_id');
  
    $data = $wpdb->insert( 
      $table_name, 
      array( 
        'permissions' => $permissions, 
        'name' => $name,
        'slug' => vpress_clean_string($slug),
        'description' => $description,
        'tag' => $tag,
        'source' => $source,
        'owner_id' => $owner_id,
      ), 
      array( 
        '%s',
        '%s',
        '%s',
        '%s',
        '%s',
        '%s',
        '%d'
      )
    );
  
    $data = $wpdb->get_results( $wpdb->prepare( "SELECT
      d.*,
      CASE
        WHEN (DATA_LENGTH + INDEX_LENGTH) >= 1048576
          THEN  CONCAT(TRUNCATE((DATA_LENGTH + INDEX_LENGTH) / 1024 / 1024, 1),' ' , 'MB')
        WHEN (DATA_LENGTH + INDEX_LENGTH) < 1048576 AND (DATA_LENGTH + INDEX_LENGTH) >= 1024
          THEN CONCAT(TRUNCATE((DATA_LENGTH + INDEX_LENGTH) / 1024, 1),' ' , 'KB')
        WHEN (DATA_LENGTH + INDEX_LENGTH) < 1024 AND (DATA_LENGTH + INDEX_LENGTH) >= 1024
          THEN CONCAT((DATA_LENGTH + INDEX_LENGTH),' ' , 'Bytes')
      END AS size,
      TABLE_ROWS AS `rows`
    FROM {$wpdb->prefix}vpresscore_datasets as d
    LEFT JOIN information_schema.tables as i
    ON d.slug = SUBSTRING_INDEX(TABLE_NAME, '_', -1)
    WHERE id = %d", $wpdb->insert_id ) );
    if($wpdb->last_error){
      throw new Exception($wpdb->last_error);
    }
    $response = array(
      'data' => $data,
      'query' => vpress_debug_sql( $wpdb->last_query )
    );
    return $response;
  } catch (Exception $e) {
    return vpress_db_error( $e->getMessage() );
  }
}

/** Characters the dataset licence column holds (`license VARCHAR(255)`). */
const VPRESS_LICENSE_MAX_LENGTH = 255;

/**
 * A `Y-m-d` calendar date, or null for an empty value.
 *
 * @param mixed $value Raw request value.
 * @return string|null|WP_Error The date, null to clear, or a 400 error.
 */
function vpress_provenance_date( $value ) {
  $value = is_scalar( $value ) ? trim( (string) $value ) : '';
  if ( '' === $value ) {
    return null;
  }
  if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
    return $value;
  }
  return new WP_Error( 'vpress_bad_date', __( 'The data date must be a valid YYYY-MM-DD date.', 'vpress' ), array( 'status' => 400 ) );
}

/**
 * The provenance columns /dataset/update may write, sanitised.
 *
 * Only fields the client sent are returned, so a caller that knows nothing
 * about provenance — the dataset card's inline title/description/tag edit
 * sends only those — never clears it; an empty string clears a field (stored
 * as NULL). `source_url` is accepted only for uploaded datasets: for live
 * sources it is the refresh URL, which only /dataset/from-url sets (after
 * normalising it).
 *
 * @param object $request REST request.
 * @param int    $id      Dataset id.
 * @return array|WP_Error column => value.
 */
function vpress_dataset_provenance_input( $request, int $id ) {
  global $wpdb;
  $fields = array();

  $name = $request->get_param( 'source_name' );
  if ( null !== $name ) {
    $fields['source_name'] = sanitize_text_field( (string) $name );
  }
  $license = $request->get_param( 'license' );
  if ( null !== $license ) {
    $license = sanitize_text_field( (string) $license );
    // Refused, never cut: a cut licence reads as the whole licence under every chart.
    if ( mb_strlen( $license ) > VPRESS_LICENSE_MAX_LENGTH ) {
      return new WP_Error(
        'vpress_license_too_long',
        /* translators: %d: maximum number of characters. */
        sprintf( __( 'The licence can be at most %d characters. Put the full terms in the source notes.', 'vpress' ), VPRESS_LICENSE_MAX_LENGTH ),
        array( 'status' => 400 )
      );
    }
    $fields['license'] = $license;
  }
  $date = $request->get_param( 'retrieved_at' );
  if ( null !== $date ) {
    $date = vpress_provenance_date( $date );
    if ( is_wp_error( $date ) ) {
      return $date;
    }
    $fields['retrieved_at'] = $date;
  }
  $notes = $request->get_param( 'source_notes' );
  if ( null !== $notes ) {
    $fields['source_notes'] = sanitize_textarea_field( (string) $notes );
  }
  $url = $request->get_param( 'source_url' );
  if ( null !== $url ) {
    $type = $wpdb->get_var( $wpdb->prepare( "SELECT source_type FROM {$wpdb->prefix}vpresscore_datasets WHERE id = %d", $id ) );
    if ( null === $type || 'upload' === $type ) {
      $fields['source_url'] = esc_url_raw( (string) $url );
    }
  }

  foreach ( $fields as $column => $value ) {
    if ( '' === $value ) {
      $fields[ $column ] = null;
    }
  }
  return $fields;
}

function vpress_update_dataset( $request ) {
  try {
    global $wpdb;
    $table_name = $wpdb->prefix.'vpresscore_datasets';

    $id = (int)$request->get_param('id');

    // Only what the caller actually sent is written. A partial payload used to
    // clear every column it omitted, so the Fuente dialog could not save the
    // source without also re-writing (and so flushing, or reverting) the
    // title, description and tags the editor might be part-way through.
    $fields = array();
    foreach ( array( 'permissions', 'name', 'description', 'tag', 'source' ) as $key ) {
      $value = $request->get_param( $key );
      if ( null !== $value ) {
        $fields[ $key ] = (string) $value;
      }
    }
    $owner_id = $request->get_param( 'owner_id' );
    if ( null !== $owner_id ) {
      $fields['owner_id'] = (int) $owner_id;
    }

    $provenance = vpress_dataset_provenance_input( $request, $id );
    if ( is_wp_error( $provenance ) ) {
      return $provenance;
    }
    $fields = array_merge( $fields, $provenance );

    if ( ! $fields ) {
      return array( 'data' => 0, 'query' => null );
    }

    // Formats are derived from the keys, so adding a column can never shift
    // a positional list out of alignment with its values.
    $formats = array();
    foreach ( array_keys( $fields ) as $column ) {
      $formats[] = 'owner_id' === $column ? '%d' : '%s';
    }

    $data = $wpdb->update( $table_name, $fields, array( 'id' => $id ), $formats, array( '%d' ) );
    if($wpdb->last_error){
      throw new Exception($wpdb->last_error);
    }
    $response = array(
      'data' => $data,
      'query' => vpress_debug_sql( $wpdb->last_query ),
    );
    return $response;
  } catch (Exception $e) {
    return vpress_db_error( $e->getMessage() );
  }
}

function vpress_delete_dataset( $request ) {
  try {
    global $wpdb;
    $id = (int)$request->get_param('id');
    $table_name = $wpdb->prefix.'vpresscore_datasets';
  
    $table = $wpdb->get_row( $wpdb->prepare( "SELECT slug FROM {$wpdb->prefix}vpresscore_datasets WHERE id = %d", $id ) );
    $slug = $table ? 'vpress_' . $table->slug : '';
    if ( ! vpress_guard_identifier( $slug ) ) {
      return new WP_Error( 'vpress_unknown_dataset', __( 'Unknown dataset.', 'vpress' ), array( 'status' => 400 ) );
    }
    $data = $wpdb->delete( $table_name, array( 'id' => $id ), array( '%d' ) );
    $charts = $wpdb->delete( $wpdb->prefix.'vpresscore_charts', array( 'dataset_id' => $id ), array( '%d' ) );
    $remove = $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $slug ) );
  
    if($wpdb->last_error){
      throw new Exception($wpdb->last_error);
    }
    $response = array(
      'data' => $data,
      'query' => vpress_debug_sql( $wpdb->last_query )
    );
    return $response;
  } catch (Exception $e) {
    return vpress_db_error( $e->getMessage() );
  }
}

function vpress_datasets_charts( $request ) {
  try {
    global $wpdb;
    $id = (int)$request->get_param('id');

    // 1 lifts the public-only filter (edit_posts), 0 keeps it; bound as a
    // value so both statements are fixed text.
    $see_all = 1;
    if ( ! current_user_can( 'edit_posts' ) ) {
      $dataset = $wpdb->get_row( $wpdb->prepare( "SELECT permissions FROM {$wpdb->prefix}vpresscore_datasets WHERE id = %d", $id ) );
      if ( $dataset && ! vpress_anonymous_can_read_dataset( $id, $dataset->permissions ) ) {
        return new WP_Error( 'vpress_forbidden', __( 'This dataset is private.', 'vpress' ), array( 'status' => 403 ) );
      }
      $see_all = 0;
    }

    $total = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) AS total FROM {$wpdb->prefix}vpresscore_charts WHERE dataset_id = %d AND (%d = 1 OR permissions = 'public')", $id, $see_all ) );
    $data = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}vpresscore_charts WHERE dataset_id = %d AND (%d = 1 OR permissions = 'public') ORDER BY updated DESC LIMIT 10", $id, $see_all ) );
  
    if($wpdb->last_error){
      throw new Exception($wpdb->last_error);
    }
    $response = array(
      'data' => $data,
      'total' => (int)$total,
      'query' => vpress_debug_sql( $wpdb->last_query )
    );
    return $response;
  } catch (Exception $e) {
    return vpress_db_error( $e->getMessage() );
  }
}

/**
 * Resolves a column-op target: the guarded dataset table plus one of its
 * real columns.
 *
 * @return array|WP_Error array( quoted table, bare table, bare column ).
 */
function vpress_dataset_column_target( $dataset, $column ) {
  $table = vpress_guard_dataset_slug( (string) $dataset );
  if ( is_wp_error( $table ) ) {
    return $table;
  }
  if ( ! is_string( $column ) || ! in_array( $column, vpress_guard_columns( $table ), true ) ) {
    return vpress_dataset_bad_column();
  }
  return array( $table, vpress_guard_unquote( $table ), $column );
}

function vpress_dataset_bad_column(): WP_Error {
  return new WP_Error( 'vpress_bad_column', __( 'Unknown column.', 'vpress' ), array( 'status' => 400 ) );
}

/**
 * The 400 for a column type outside the allowed list.
 */
function vpress_dataset_bad_type(): WP_Error {
	return new WP_Error( 'vpress_bad_type', __( 'Unsupported column type.', 'vpress' ), array( 'status' => 400 ) );
}

/*
 * A column type is an SQL keyword. $wpdb->prepare() binds values (%s) and
 * identifiers (%i) but has no placeholder for a keyword, so each type below
 * gets its own fixed statement and any other type never reaches the database.
 */

/**
 * `ALTER TABLE … CHANGE` to one of the types the admin data table offers.
 *
 * @param string $table  Bare dataset table, already resolved by the guard.
 * @param string $column A real column of $table.
 * @param string $type   text, int, date or boolean.
 * @return int|bool|WP_Error What $wpdb->query() returns, or a 400.
 */
function vpress_dataset_change_column_type( string $table, string $column, string $type ) {
	global $wpdb;
	switch ( $type ) {
		case 'text':
			return $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i CHANGE %i %i text NULL DEFAULT NULL;', $table, $column, $column ) );
		case 'int':
			return $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i CHANGE %i %i int NULL DEFAULT NULL;', $table, $column, $column ) );
		case 'date':
			return $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i CHANGE %i %i date NULL DEFAULT NULL;', $table, $column, $column ) );
		case 'boolean':
			return $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i CHANGE %i %i boolean NULL DEFAULT NULL;', $table, $column, $column ) );
	}
	return vpress_dataset_bad_type();
}

/**
 * `ALTER TABLE … CHANGE` that renames a column and keeps its type.
 *
 * $type is the column's INFORMATION_SCHEMA DATA_TYPE. Only the types a
 * Vpress dataset table can hold are accepted: TEXT (imported columns),
 * TIMESTAMP (`created`, `updated`) and what vpress_dataset_change_column_type()
 * produces (int, date, and boolean, which MySQL stores as tinyint).
 *
 * @param string $table    Bare dataset table, already resolved by the guard.
 * @param string $old      A real column of $table.
 * @param string $new_name The new name, already a guarded identifier.
 * @param string $type     DATA_TYPE of $old.
 * @return int|bool|WP_Error What $wpdb->query() returns, or a 400.
 */
function vpress_dataset_rename_column_as( string $table, string $old, string $new_name, string $type ) {
	global $wpdb;
	switch ( $type ) {
		case 'text':
			return $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i CHANGE %i %i text;', $table, $old, $new_name ) );
		case 'int':
			return $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i CHANGE %i %i int;', $table, $old, $new_name ) );
		case 'date':
			return $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i CHANGE %i %i date;', $table, $old, $new_name ) );
		case 'tinyint':
			return $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i CHANGE %i %i tinyint;', $table, $old, $new_name ) );
		case 'timestamp':
			return $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i CHANGE %i %i timestamp;', $table, $old, $new_name ) );
	}
	return vpress_dataset_bad_type();
}

function vpress_delete_column( $request ) {
  try {
    global $wpdb;
    $target = vpress_dataset_column_target( $request['dataset'], $request->get_param('column') );
    if ( is_wp_error( $target ) ) {
      return $target;
    }
    list( , $table, $column ) = $target;

    $sql = $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN %i;', $table, $column ) );
    $query = $wpdb->last_query;

    if($wpdb->last_error){
      throw new Exception($wpdb->last_error);
    }
    $response = array(
      'data' => $sql,
      'query' => vpress_debug_sql( $query )
    );
    return $response;
  } catch (Exception $e) {
    return vpress_db_error( $e->getMessage() );
  }
}

function vpress_rename_column( $request ) {
  try {
    global $wpdb;
    $new = $request->get_param('new');
    $target = vpress_dataset_column_target( $request['dataset'], $request->get_param('old') );
    if ( is_wp_error( $target ) ) {
      return $target;
    }
    if ( ! is_string( $new ) || ! vpress_guard_identifier( $new ) ) {
      return vpress_dataset_bad_column();
    }
    list( , $table, $old ) = $target;

    $type = $wpdb->get_var( $wpdb->prepare(
      'SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE table_name = %s AND COLUMN_NAME = %s;',
      $table,
      $old
    ) );
    $sql = vpress_dataset_rename_column_as( $table, $old, $new, is_string( $type ) ? $type : '' );
    if ( is_wp_error( $sql ) ) {
      return $sql;
    }
    $query = $wpdb->last_query;

    if($wpdb->last_error){
      throw new Exception($wpdb->last_error);
    }
    $response = array(
      'data' => $sql,
      'query' => vpress_debug_sql( $query ),
    );
    return $response;
  } catch (Exception $e) {
    return vpress_db_error( $e->getMessage() );
  }
}

function vpress_change_data_type_column( $request ) {
  try {
    global $wpdb;
    $type = $request->get_param('type');
    $target = vpress_dataset_column_target( $request['dataset'], $request->get_param('column') );
    if ( is_wp_error( $target ) ) {
      return $target;
    }
    // The column types the admin data table offers.
    if ( ! in_array( $type, array( 'text', 'int', 'date', 'boolean' ), true ) ) {
      return vpress_dataset_bad_type();
    }
    list( , $table, $column ) = $target;

    $sql = vpress_dataset_change_column_type( $table, $column, $type );
    if ( is_wp_error( $sql ) ) {
      return $sql;
    }
    $query = $wpdb->last_query;

    if($wpdb->last_error){
      throw new Exception($wpdb->last_error);
    }
    $response = array(
      'data' => $sql,
      'query' => vpress_debug_sql( $query ),
    );
    return $response;
  } catch (Exception $e) {
    return vpress_db_error( $e->getMessage() );
  }
}

/**
 * Stamps the outcome of a live-source refresh on every registry row of
 * $slug (duplicate slugs share one physical table).
 *
 * "When did the rows last change" and "is the dataset healthy" are separate
 * facts, so they are separate arguments. $data_replaced stamps
 * last_refreshed_at; $error stores a message (null clears it). Column drift is
 * the case that needs both: the swap completed, so the rows ARE new, but the
 * saved charts no longer match the schema.
 *
 * $data_replaced defaults to false so that forgetting it costs a redundant
 * refresh rather than a false claim that the data is current. Stamping it on a
 * failed fetch would be the lie; NOT stamping it after a completed swap is
 * also a bug — vpress_source_is_due() reads last_refreshed_at, so a drifted
 * source would stay permanently due and re-download on every cron sweep.
 */
function vpress_dataset_record_refresh( string $slug, ?WP_Error $error = null, bool $data_replaced = false ): void {
	global $wpdb;
	$fields = array( 'last_refresh_error' => null === $error ? null : $error->get_error_message() );
	if ( $data_replaced ) {
		$fields['last_refreshed_at'] = current_time( 'mysql', true );
	}
	$wpdb->update( $wpdb->prefix . 'vpresscore_datasets', $fields, array( 'slug' => $slug ) );
}

/**
 * The column names of a physical table, in declaration order.
 */
function vpress_dataset_table_columns( string $table ): array {
	global $wpdb;
	if ( ! vpress_guard_identifier( $table ) ) {
		return array();
	}
	return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ) );
}

/**
 * The error describing a refresh whose columns no longer match the live
 * table, or null when they still do.
 *
 * A renamed, dropped or added column breaks every saved chart on the dataset:
 * each one whitelists its columns against the table, and the figure's text
 * alternative is built from the same query. The refresh cannot repair that,
 * but it must not report a clean success either — that is what left the UI
 * saying "Actualizado hace 2 minutos" over charts that no longer render.
 *
 * Compared as SETS: charts name their columns, so a source that reorders the
 * same columns changes nothing and is not drift.
 */
function vpress_dataset_column_drift( array $live, array $fresh ): ?WP_Error {
	$added   = array_values( array_diff( $fresh, $live ) );
	$removed = array_values( array_diff( $live, $fresh ) );
	if ( ! $added && ! $removed ) {
		return null;
	}

	$parts = array();
	if ( $added ) {
		/* translators: %s: comma-separated column names. */
		$parts[] = sprintf( __( 'added %s', 'vpress' ), implode( ', ', $added ) );
	}
	if ( $removed ) {
		/* translators: %s: comma-separated column names. */
		$parts[] = sprintf( __( 'removed %s', 'vpress' ), implode( ', ', $removed ) );
	}

	return new WP_Error(
		'vpress_source_columns_changed',
		sprintf(
			/* translators: %s: what changed, e.g. "added ingresos; removed ventas". */
			__( 'The source changed its columns (%s). The new rows were imported, but charts built on the old columns will not render until they are updated.', 'vpress' ),
			implode( '; ', $parts )
		),
		array( 'status' => 409 )
	);
}

/**
 * Replaces the rows of dataset $slug with the CSV at $tmp_csv_path without
 * a window where readers see a partial table: import into
 * vpress_<slug>__new, swap both names in one RENAME TABLE (atomic in MySQL),
 * then drop the old copy. Any failure drops __new only; the live table is
 * never touched. The outcome is recorded on the registry row; errors are
 * returned, never thrown. The CSV is deleted either way.
 *
 * A source whose column set changed is swapped in anyway — the new rows are
 * what the source says — but returns vpress_dataset_column_drift()'s error
 * rather than a success, so nothing claims the dataset is healthy.
 *
 * @return true|WP_Error
 */
function vpress_dataset_replace_table( string $slug, string $tmp_csv_path ) {
	global $wpdb;
	$live = 'vpress_' . $slug;
	$new  = $live . '__new';
	$old  = $live . '__old';

	if ( ! vpress_guard_identifier( $slug ) || ! vpress_guard_identifier( $new ) || ! vpress_guard_identifier( $old ) ) {
		wp_delete_file( $tmp_csv_path );
		$error = vpress_guard_unknown_dataset();
		vpress_dataset_record_refresh( $slug, $error );
		return $error;
	}

	// Leftovers of an interrupted refresh: a stale __new would be appended
	// to (CREATE TABLE IF NOT EXISTS), a stale __old would block the RENAME.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $new ) );
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $old ) );

	$drift = null;
	$error = vpress_import_from_file( $tmp_csv_path, $new );
	if ( true === $error ) {
		$error       = null;
		$live_exists = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $live ) ) === $live );
		if ( $live_exists ) {
			// Both reads must happen before the swap renames either table.
			$drift = vpress_dataset_column_drift(
				vpress_dataset_table_columns( $live ),
				vpress_dataset_table_columns( $new )
			);
		}
		if ( $live_exists ) {
			$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i, %i TO %i', $live, $old, $new, $live ) );
		} else {
			$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $new, $live ) );
		}
		if ( $wpdb->last_error ) {
			$error = vpress_db_error( $wpdb->last_error, 500, 'vpress_swap_failed' );
		} elseif ( $live_exists ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $old ) );
		}
	}

	if ( null !== $error ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $new ) );
		vpress_dataset_record_refresh( $slug, $error );
		return $error;
	}
	// The rows are in place; the schema underneath the saved charts is not.
	// Stamped as replaced so the sweep does not treat it as permanently due.
	if ( null !== $drift ) {
		vpress_dataset_record_refresh( $slug, $drift, true );
		return $drift;
	}
	vpress_dataset_record_refresh( $slug, null, true );
	return true;
}
