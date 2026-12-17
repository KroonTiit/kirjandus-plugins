<?php
/**
 * Plugin Name:       Kirjandus API
 * Description:       Public JSON endpoint at /api/v1/kirjandus/all. Returns every row from the Participants Database table, including its ID and the bibliographic fields.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 *
 * Install: copy the kirjandus-api folder to wp-content/plugins and activate
 * "Kirjandus API". Then open https://example.com/api/v1/kirjandus/all
 *
 * The plugin reads wp_participants_database (using the site's real table prefix)
 * and returns the columns listed in kirjandus_api_columns().
 */

defined( 'ABSPATH' ) || exit;

add_action( 'init', 'kirjandus_api_register_rewrite' );
add_filter( 'query_vars', 'kirjandus_api_query_vars' );
add_action( 'template_redirect', 'kirjandus_api_maybe_serve', 0 );
register_activation_hook( __FILE__, 'kirjandus_api_activate' );
register_deactivation_hook( __FILE__, 'kirjandus_api_deactivate' );

/**
 * Columns to expose, in response order.
 *
 * @return string[]
 */
function kirjandus_api_columns() {
	return array(
		'teaviku_laad',
		'sihtrühm',
		'pealkiri',
		'autor',
		'originaal_pealkiri',
		'Žanr',
		'tõlkija',
		'lähtekeel',
		'lähtekirjandus',
		'toimetaja',
		'ees__järelsõna_autor',
		'ilmumiskoht',
		'kirjastaja',
		'ilmumisaasta',
		'füüsiline_kirjeldus',
		'trükikordus',
		'sarjaandmed',
		'arvustatava_tõlkeraamatu_autor',
		'väljaanne',
		'number_leheküljed',
		'sisu',
		'märkused',
		'id',
	);
}

/**
 * @return void
 */
function kirjandus_api_register_rewrite() {
	add_rewrite_rule( '^api/v1/kirjandus/all/?$', 'index.php?kirjandus_api=1', 'top' );
	add_rewrite_rule( '^kirjandus/all/?$', 'index.php?kirjandus_api=1', 'top' );
}

/**
 * @param string[] $vars Query vars.
 * @return string[]
 */
function kirjandus_api_query_vars( $vars ) {
	$vars[] = 'kirjandus_api';
	return $vars;
}

/**
 * @return void
 */
function kirjandus_api_activate() {
	kirjandus_api_register_rewrite();
	flush_rewrite_rules();
}

/**
 * @return void
 */
function kirjandus_api_deactivate() {
	flush_rewrite_rules();
}

/**
 * @return void
 */
function kirjandus_api_maybe_serve() {
	if ( ! kirjandus_api_is_request() ) {
		return;
	}

	kirjandus_api_send_cors_headers();

	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
	if ( 'OPTIONS' === $method ) {
		status_header( 204 );
		exit;
	}
	if ( 'GET' !== $method ) {
		kirjandus_api_send(
			array(
				'error' => 'Method not allowed. Use GET.',
			),
			405
		);
	}

	kirjandus_api_serve();
}

/**
 * @return bool
 */
function kirjandus_api_is_request() {
	if ( get_query_var( 'kirjandus_api' ) ) {
		return true;
	}

	$path   = kirjandus_api_request_path();
	$routes = array( 'api/v1/kirjandus/all', 'kirjandus/all' );
	if ( in_array( $path, $routes, true ) ) {
		return true;
	}

	foreach ( array( home_url( '/' ), site_url( '/' ) ) as $url ) {
		$base = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		if ( '' === $base ) {
			continue;
		}
		foreach ( $routes as $route ) {
			if ( $path === $base . '/' . $route ) {
				return true;
			}
		}
	}

	return false;
}

/**
 * Public path of the current request, without a leading index.php.
 *
 * @return string
 */
function kirjandus_api_request_path() {
	$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
	$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
	$path = trim( $path, '/' );
	$path = preg_replace( '#^index\.php/?#', '', $path );
	return trim( (string) $path, '/' );
}

/**
 * @return void
 */
function kirjandus_api_send_cors_headers() {
	if ( headers_sent() ) {
		return;
	}
	header( 'Access-Control-Allow-Origin: *' );
	header( 'Access-Control-Allow-Methods: GET, OPTIONS' );
	header( 'Access-Control-Allow-Headers: Content-Type' );
}

/**
 * Stream every record as one JSON object.
 *
 * Rows are read in small batches so the full table is not held in memory twice.
 * PHP on the site is limited to 128MB, which the single-query export exhausted.
 *
 * @return void
 */
function kirjandus_api_serve() {
	global $wpdb;

	$records_table = $wpdb->prefix . 'participants_database';

	if ( ! kirjandus_api_table_exists( $records_table ) ) {
		kirjandus_api_send(
			array(
				'error' => 'Participants Database table was not found. Expected ' . $records_table . '.',
			),
			500
		);
	}

	$existing = kirjandus_api_table_columns( $records_table );
	if ( array() === $existing ) {
		kirjandus_api_send(
			array(
				'error' => 'Could not read columns from ' . $records_table . '.',
			),
			500
		);
	}

	$columns = array();
	$missing = array();
	foreach ( kirjandus_api_columns() as $column ) {
		if ( isset( $existing[ $column ] ) ) {
			$columns[] = $column;
			continue;
		}
		$missing[] = $column;
	}

	if ( ! in_array( 'id', $columns, true ) ) {
		kirjandus_api_send(
			array(
				'error' => 'The id column was not found on ' . $records_table . '.',
			),
			500
		);
	}

	$column_sql = implode(
		', ',
		array_map( 'kirjandus_api_quote_column', $columns )
	);

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is prefix plus a fixed suffix.
	$count = $wpdb->get_var( "SELECT COUNT(*) FROM `{$records_table}`" );
	if ( null === $count ) {
		kirjandus_api_send(
			array(
				'error' => 'Could not read records from ' . $records_table . '.',
			),
			500
		);
	}

	$flags        = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
	$missing_json = wp_json_encode( $missing, $flags );
	if ( ! is_string( $missing_json ) ) {
		kirjandus_api_send(
			array(
				'error' => 'Could not encode the field list.',
			),
			500
		);
	}

	$last_id   = 0;
	$separator = '';
	$batch     = 40;
	$started   = false;

	while ( true ) {
		$last_id = (int) $last_id;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers are whitelisted above; id and limit are integers.
		$sql  = "SELECT {$column_sql} FROM `{$records_table}` WHERE `id` > {$last_id} ORDER BY `id` ASC LIMIT {$batch}";
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		if ( ! is_array( $rows ) ) {
			if ( ! $started ) {
				kirjandus_api_send(
					array(
						'error' => 'Could not read records from ' . $records_table . '.',
					),
					500
				);
			}
			echo ']}';
			die;
		}

		if ( ! $started ) {
			kirjandus_api_start_json();
			echo '{"count":' . (int) $count . ',"missing_fields":' . $missing_json . ',"records":[';
			$started = true;
		}

		if ( array() === $rows ) {
			break;
		}

		$previous_id = $last_id;
		foreach ( $rows as $row ) {
			$json = wp_json_encode( kirjandus_api_format_record( $row, $columns ), $flags );
			echo $separator;
			echo is_string( $json ) ? $json : 'null';
			$separator = ',';
			if ( isset( $row['id'] ) && is_numeric( $row['id'] ) ) {
				$last_id = (int) $row['id'];
			}
		}
		if ( $last_id <= $previous_id ) {
			break;
		}

		$wpdb->flush();
		flush();
	}

	echo ']}';
	die;
}

/**
 * @param array<string, mixed> $row     Database row.
 * @param string[]             $columns Column names in response order.
 * @return array<string, mixed>
 */
function kirjandus_api_format_record( $row, $columns ) {
	$record = array();

	foreach ( $columns as $column ) {
		if ( ! array_key_exists( $column, $row ) ) {
			$record[ $column ] = null;
			continue;
		}
		$value = $row[ $column ];
		if ( 'id' === $column ) {
			$record[ $column ] = is_numeric( $value ) ? (int) $value : null;
			continue;
		}
		$record[ $column ] = is_string( $value ) ? wp_check_invalid_utf8( $value ) : $value;
	}

	return $record;
}

/**
 * Drop output buffers and send the JSON headers.
 *
 * @return void
 */
function kirjandus_api_start_json() {
	while ( ob_get_level() > 0 ) {
		ob_end_clean();
	}

	kirjandus_api_send_cors_headers();
	if ( ! headers_sent() ) {
		header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) );
		status_header( 200 );
	}
}

/**
 * @param string $table Table name.
 * @return array<string, true> Column name => true. Empty when the table cannot be read.
 */
function kirjandus_api_table_columns( $table ) {
	global $wpdb;

	if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
		return array();
	}

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is prefix plus a fixed suffix.
	$definitions = $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A );
	if ( ! is_array( $definitions ) ) {
		return array();
	}

	$columns = array();
	foreach ( $definitions as $definition ) {
		$name = isset( $definition['Field'] ) ? (string) $definition['Field'] : '';
		if ( '' === $name ) {
			continue;
		}
		$columns[ $name ] = true;
	}

	return $columns;
}

/**
 * @param string $column Column name from the fixed list.
 * @return string
 */
function kirjandus_api_quote_column( $column ) {
	return '`' . str_replace( '`', '``', $column ) . '`';
}

/**
 * @param string $table Table name.
 * @return bool
 */
function kirjandus_api_table_exists( $table ) {
	global $wpdb;

	if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
		return false;
	}

	$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	return $found === $table;
}

/**
 * @param array $payload Response body.
 * @param int   $status  HTTP status.
 * @return void
 */
function kirjandus_api_send( $payload, $status = 200 ) {
	kirjandus_api_send_cors_headers();
	wp_send_json( $payload, $status, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
}
