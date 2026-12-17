<?php
/**
 * Plugin Name:       Kirjandus API
 * Description:       Public JSON endpoint at /kirjandus/all. Returns every row from the Participants Database table, including its ID and the bibliographic fields.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 *
 * Install: copy the kirjandus-api folder to wp-content/plugins and activate
 * "Kirjandus API". Then open https://example.com/kirjandus/all
 *
 * Field titles in Participants Database must match the labels below. The plugin
 * reads wp_participants_database (using the site's real table prefix) and maps
 * those titles to the internal column names.
 */

defined( 'ABSPATH' ) || exit;

add_action( 'init', 'kirjandus_api_register_rewrite' );
add_filter( 'query_vars', 'kirjandus_api_query_vars' );
add_action( 'template_redirect', 'kirjandus_api_maybe_serve', 0 );
register_activation_hook( __FILE__, 'kirjandus_api_activate' );
register_deactivation_hook( __FILE__, 'kirjandus_api_deactivate' );

/**
 * Titles to expose, in response order. These are Participants Database field
 * titles, matched to columns through wp_participants_database_fields.
 *
 * @return string[]
 */
function kirjandus_api_fields() {
	return array(
		'Teaviku laad',
		'Sihtrühm',
		'Pealkiri',
		'Autor',
		'Originaalpealkiri',
		'Žanr',
		'Tõlkija',
		'Lähtekeel',
		'Lähtekirjandus',
		'Toimetaja',
		'Ees- või järelsõna autor',
		'Ilmumiskoht',
		'Kirjastaja',
		'Ilmumisaasta',
		'Füüsiline kirjeldus',
		'Trükikordus',
		'Sarjaandmed',
		'Arvustatava tõlkeraamatu autor',
		'Väljaanne',
		'Number / leheküljed',
		'Sisu',
		'Märkused',
	);
}

/**
 * @return void
 */
function kirjandus_api_register_rewrite() {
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

	$path = kirjandus_api_request_path();
	if ( 'kirjandus/all' === $path ) {
		return true;
	}

	foreach ( array( home_url( '/' ), site_url( '/' ) ) as $url ) {
		$base = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		if ( '' !== $base && $path === $base . '/kirjandus/all' ) {
			return true;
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
 * Load every record and print the JSON object.
 *
 * @return void
 */
function kirjandus_api_serve() {
	global $wpdb;

	$records_table = $wpdb->prefix . 'participants_database';
	$fields_table  = $wpdb->prefix . 'participants_database_fields';

	if ( ! kirjandus_api_table_exists( $records_table ) || ! kirjandus_api_table_exists( $fields_table ) ) {
		kirjandus_api_send(
			array(
				'error' => 'Participants Database tables were not found. Expected ' . $records_table . ' and ' . $fields_table . '.',
			),
			500
		);
	}

	$columns = kirjandus_api_resolve_columns( $fields_table );
	$missing = array();
	$select  = array( 'id' => true );

	foreach ( kirjandus_api_fields() as $title ) {
		if ( empty( $columns[ $title ] ) ) {
			$missing[] = $title;
			continue;
		}
		$select[ $columns[ $title ] ] = true;
	}

	$column_sql = implode(
		', ',
		array_map(
			static function ( $column ) {
				return '`' . $column . '`';
			},
			array_keys( $select )
		)
	);

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers are whitelisted above.
	$sql  = "SELECT {$column_sql} FROM `{$records_table}` ORDER BY `id` ASC";
	$rows = $wpdb->get_results( $sql, ARRAY_A );

	if ( ! is_array( $rows ) ) {
		kirjandus_api_send(
			array(
				'error' => 'Could not read records from ' . $records_table . '.',
			),
			500
		);
	}

	$records = array();
	foreach ( $rows as $row ) {
		$record = array(
			'ID' => isset( $row['id'] ) && is_numeric( $row['id'] ) ? (int) $row['id'] : null,
		);
		foreach ( kirjandus_api_fields() as $title ) {
			$column = isset( $columns[ $title ] ) ? $columns[ $title ] : '';
			if ( '' === $column || ! array_key_exists( $column, $row ) ) {
				$record[ $title ] = null;
				continue;
			}
			$value = $row[ $column ];
			$record[ $title ] = is_string( $value ) ? wp_check_invalid_utf8( $value ) : $value;
		}
		$records[] = $record;
	}

	kirjandus_api_send(
		array(
			'count'          => count( $records ),
			'missing_fields' => $missing,
			'records'        => $records,
		)
	);
}

/**
 * Map each requested title to a safe Participants Database column name.
 *
 * @param string $fields_table Fields definition table.
 * @return array<string, string> Title => column name. Missing titles are omitted.
 */
function kirjandus_api_resolve_columns( $fields_table ) {
	global $wpdb;

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is prefix plus a fixed suffix.
	$definitions = $wpdb->get_results( "SELECT `name`, `title` FROM `{$fields_table}`", ARRAY_A );
	if ( ! is_array( $definitions ) ) {
		return array();
	}

	$by_title  = array();
	$by_folded = array();

	foreach ( $definitions as $definition ) {
		$name = isset( $definition['name'] ) ? (string) $definition['name'] : '';
		if ( ! kirjandus_api_is_safe_column( $name ) ) {
			continue;
		}

		$title = kirjandus_api_normalize_title( isset( $definition['title'] ) ? $definition['title'] : '' );
		if ( '' === $title || isset( $by_title[ $title ] ) ) {
			continue;
		}
		$by_title[ $title ] = $name;

		$folded = kirjandus_api_fold_title( $title );
		if ( ! isset( $by_folded[ $folded ] ) ) {
			$by_folded[ $folded ] = array();
		}
		$by_folded[ $folded ][] = $name;
	}

	$resolved = array();
	foreach ( kirjandus_api_fields() as $title ) {
		$normalized = kirjandus_api_normalize_title( $title );
		if ( isset( $by_title[ $normalized ] ) ) {
			$resolved[ $title ] = $by_title[ $normalized ];
			continue;
		}

		$folded = kirjandus_api_fold_title( $normalized );
		if ( isset( $by_folded[ $folded ] ) && 1 === count( $by_folded[ $folded ] ) ) {
			$resolved[ $title ] = $by_folded[ $folded ][0];
		}
	}

	return $resolved;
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
 * @param string $column Column identifier from the field definition table.
 * @return bool
 */
function kirjandus_api_is_safe_column( $column ) {
	return 1 === preg_match( '/^[A-Za-z0-9_]+$/', $column );
}

/**
 * @param string $title Field title.
 * @return string
 */
function kirjandus_api_normalize_title( $title ) {
	$title = wp_strip_all_tags( (string) $title );
	$title = preg_replace( '/\s+/u', ' ', trim( $title ) );
	if ( function_exists( 'mb_strtolower' ) ) {
		return mb_strtolower( (string) $title, 'UTF-8' );
	}
	return strtolower( (string) $title );
}

/**
 * Compare titles when only diacritics differ (Sihtruhm vs Sihtrühm).
 *
 * @param string $title Normalized title.
 * @return string
 */
function kirjandus_api_fold_title( $title ) {
	return strtr(
		$title,
		array(
			'ä' => 'a',
			'ö' => 'o',
			'õ' => 'o',
			'ü' => 'u',
			'š' => 's',
			'ž' => 'z',
		)
	);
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
