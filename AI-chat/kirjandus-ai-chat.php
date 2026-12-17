<?php
/**
 * Plugin Name:       Kirjanduse vestlus
 * Description:       Vestlusaken, kus saab küsida küsimusi tõlkekirjanduse andmebaasi kohta. Lisa lehele lühikood [kirjandus_ai_chat]. Vastused kasutavad samu veerge, mida tagastab /api/v1/kirjandus/all.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 *
 * Install: copy the ai-chat folder to wp-content/plugins and activate
 * "Kirjanduse vestlus". Set the model under Settings → Kirjanduse vestlus,
 * then place [kirjandus_ai_chat] on a page.
 *
 * The API key stays on the server. Each question searches
 * wp_participants_database (the same columns as the public endpoint) and
 * sends only the matching rows to an OpenAI-compatible chat API.
 */

defined( 'ABSPATH' ) || exit;

define( 'KIRJANDUS_AI_VERSION', '1.0.0' );
define( 'KIRJANDUS_AI_FILE', __FILE__ );

add_action( 'admin_menu', 'kirjandus_ai_admin_menu' );
add_action( 'admin_init', 'kirjandus_ai_register_settings' );
add_action( 'rest_api_init', 'kirjandus_ai_register_route' );
add_shortcode( 'kirjandus_ai_chat', 'kirjandus_ai_shortcode' );
add_filter( 'plugin_action_links_' . plugin_basename( KIRJANDUS_AI_FILE ), 'kirjandus_ai_action_links' );
add_action( 'wp_enqueue_scripts', 'kirjandus_ai_maybe_enqueue' );

/**
 * Columns returned by /api/v1/kirjandus/all, in the same order.
 *
 * @return string[]
 */
function kirjandus_ai_columns() {
	if ( function_exists( 'kirjandus_api_columns' ) ) {
		$columns = kirjandus_api_columns();
		if ( is_array( $columns ) && $columns ) {
			return $columns;
		}
	}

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
 * Human labels sent to the model so column names stay meaningful.
 *
 * @return array<string, string>
 */
function kirjandus_ai_labels() {
	return array(
		'teaviku_laad'                    => 'Teaviku laad',
		'sihtrühm'                        => 'Sihtrühm',
		'pealkiri'                        => 'Pealkiri',
		'autor'                           => 'Autor',
		'originaal_pealkiri'              => 'Originaalpealkiri',
		'Žanr'                            => 'Žanr',
		'žanr'                            => 'Žanr',
		'tõlkija'                         => 'Tõlkija',
		'lähtekeel'                       => 'Lähtekeel',
		'lähtekirjandus'                  => 'Lähtekirjandus',
		'toimetaja'                       => 'Toimetaja',
		'ees__järelsõna_autor'            => 'Ees- või järelsõna autor',
		'ilmumiskoht'                     => 'Ilmumiskoht',
		'kirjastaja'                      => 'Kirjastaja',
		'ilmumisaasta'                    => 'Ilmumisaasta',
		'füüsiline_kirjeldus'             => 'Füüsiline kirjeldus',
		'trükikordus'                     => 'Trükikordus',
		'sarjaandmed'                     => 'Sarjaandmed',
		'arvustatava_tõlkeraamatu_autor'  => 'Arvustatava tõlkeraamatu autor',
		'väljaanne'                       => 'Väljaanne',
		'number_leheküljed'               => 'Number / leheküljed',
		'sisu'                            => 'Sisu',
		'märkused'                        => 'Märkused',
		'id'                              => 'ID',
	);
}

/**
 * @return array<string, mixed>
 */
function kirjandus_ai_settings() {
	$stored = get_option( 'kirjandus_ai_chat_settings', array() );
	if ( ! is_array( $stored ) ) {
		$stored = array();
	}

	$defaults = array(
		'api_base'     => 'https://api.openai.com/v1',
		'api_key'      => '',
		'model'        => 'gpt-4o-mini',
		'hourly_limit' => 20,
	);

	$settings = array_merge( $defaults, $stored );
	$settings['hourly_limit'] = (int) $settings['hourly_limit'];
	return $settings;
}

/**
 * @param mixed $input Raw settings.
 * @return array<string, mixed>
 */
function kirjandus_ai_sanitize_settings( $input ) {
	$current = kirjandus_ai_settings();
	$input   = is_array( $input ) ? $input : array();

	$base = isset( $input['api_base'] ) ? esc_url_raw( trim( (string) $input['api_base'] ) ) : '';
	$base = untrailingslashit( $base );
	if ( '' === $base || ! preg_match( '#^https?://#i', $base ) ) {
		$base = $current['api_base'];
	}

	$key = isset( $input['api_key'] ) ? trim( (string) $input['api_key'] ) : '';
	if ( '' === $key ) {
		$key = (string) $current['api_key'];
	}
	if ( ! empty( $input['clear_api_key'] ) ) {
		$key = '';
	}

	$model = isset( $input['model'] ) ? sanitize_text_field( (string) $input['model'] ) : '';
	if ( '' === $model ) {
		$model = 'gpt-4o-mini';
	}

	$limit = isset( $input['hourly_limit'] ) ? (int) $input['hourly_limit'] : 20;
	if ( $limit < 1 ) {
		$limit = 1;
	}
	if ( $limit > 200 ) {
		$limit = 200;
	}

	return array(
		'api_base'     => $base,
		'api_key'      => $key,
		'model'        => $model,
		'hourly_limit' => $limit,
	);
}

/**
 * @return void
 */
function kirjandus_ai_register_settings() {
	register_setting(
		'kirjandus_ai_chat',
		'kirjandus_ai_chat_settings',
		array(
			'type'              => 'array',
			'sanitize_callback' => 'kirjandus_ai_sanitize_settings',
		)
	);
}

/**
 * @return void
 */
function kirjandus_ai_admin_menu() {
	add_options_page(
		'Kirjanduse vestlus',
		'Kirjanduse vestlus',
		'manage_options',
		'kirjandus-ai-chat',
		'kirjandus_ai_render_settings'
	);
}

/**
 * @param string[] $links Plugin links.
 * @return string[]
 */
function kirjandus_ai_action_links( $links ) {
	$url = admin_url( 'options-general.php?page=kirjandus-ai-chat' );
	array_unshift( $links, '<a href="' . esc_url( $url ) . '">Seaded</a>' );
	return $links;
}

/**
 * @return void
 */
function kirjandus_ai_render_settings() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$settings = kirjandus_ai_settings();
	?>
	<div class="wrap">
		<h1>Kirjanduse vestlus</h1>
		<p>Lisa lehele lühikood <code>[kirjandus_ai_chat]</code>. Vestlus loeb samu veerge, mida tagastab <code>/api/v1/kirjandus/all</code>, ja saadab küsimuse koos leitud ridadega OpenAI-ühilduvale aadressile.</p>
		<form action="options.php" method="post">
			<?php settings_fields( 'kirjandus_ai_chat' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="kirjandus-ai-base">API aadress</label></th>
					<td>
						<input name="kirjandus_ai_chat_settings[api_base]" id="kirjandus-ai-base" type="url" class="regular-text" value="<?php echo esc_attr( $settings['api_base'] ); ?>" />
						<p class="description">OpenAI näide: <code>https://api.openai.com/v1</code>. Aadressi lõppu lisatakse <code>/chat/completions</code>.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="kirjandus-ai-key">API võti</label></th>
					<td>
						<input name="kirjandus_ai_chat_settings[api_key]" id="kirjandus-ai-key" type="password" class="regular-text" value="" autocomplete="new-password" />
						<p class="description">
							<?php if ( '' !== $settings['api_key'] ) : ?>
								Võti on salvestatud. Tühi väli jätab selle alles.
							<?php else : ?>
								Võtit pole veel salvestatud.
							<?php endif; ?>
						</p>
						<label>
							<input name="kirjandus_ai_chat_settings[clear_api_key]" type="checkbox" value="1" />
							Kustuta salvestatud võti
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="kirjandus-ai-model">Mudel</label></th>
					<td>
						<input name="kirjandus_ai_chat_settings[model]" id="kirjandus-ai-model" type="text" class="regular-text" value="<?php echo esc_attr( $settings['model'] ); ?>" />
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="kirjandus-ai-limit">Küsimusi tunnis</label></th>
					<td>
						<input name="kirjandus_ai_chat_settings[hourly_limit]" id="kirjandus-ai-limit" type="number" min="1" max="200" value="<?php echo esc_attr( (string) $settings['hourly_limit'] ); ?>" />
						<p class="description">Ühe IP-aadressi piir. Vestlus on avalik ja kasutab seda võtit.</p>
					</td>
				</tr>
			</table>
			<?php submit_button( 'Salvesta' ); ?>
		</form>
	</div>
	<?php
}

/**
 * @return void
 */
function kirjandus_ai_register_route() {
	register_rest_route(
		'kirjandus-ai/v1',
		'/chat',
		array(
			'methods'             => 'POST',
			'callback'            => 'kirjandus_ai_rest_chat',
			'permission_callback' => '__return_true',
			'args'                => array(
				'message' => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_textarea_field',
				),
			),
		)
	);
}

/**
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function kirjandus_ai_rest_chat( WP_REST_Request $request ) {
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 90 );
	}

	$message = trim( (string) $request->get_param( 'message' ) );
	if ( '' === $message ) {
		return new WP_Error( 'kirjandus_ai_empty', 'Kirjuta küsimus.', array( 'status' => 400 ) );
	}
	if ( kirjandus_ai_strlen( $message ) > 2000 ) {
		return new WP_Error( 'kirjandus_ai_long', 'Küsimus on liiga pikk.', array( 'status' => 400 ) );
	}

	$settings = kirjandus_ai_settings();
	if ( '' === $settings['api_key'] ) {
		return new WP_Error( 'kirjandus_ai_unconfigured', 'Vestlus pole veel seadistatud.', array( 'status' => 503 ) );
	}

	$limited = kirjandus_ai_check_rate_limit( (int) $settings['hourly_limit'] );
	if ( is_wp_error( $limited ) ) {
		return $limited;
	}

	$context = kirjandus_ai_context( $message );
	if ( is_wp_error( $context ) ) {
		return $context;
	}

	$messages = kirjandus_ai_messages( $message, kirjandus_ai_history( $request ), $context );
	$reply    = kirjandus_ai_complete( $settings, $messages );
	if ( is_wp_error( $reply ) ) {
		return $reply;
	}

	return rest_ensure_response(
		array(
			'reply' => $reply,
		)
	);
}

/**
 * @param int $limit Questions allowed per hour for this address.
 * @return true|WP_Error
 */
function kirjandus_ai_check_rate_limit( $limit ) {
	$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : 'unknown';
	$key = 'kirjandus_ai_' . md5( $ip );
	$count = (int) get_transient( $key );
	if ( $count >= $limit ) {
		return new WP_Error(
			'kirjandus_ai_rate_limit',
			'Liiga palju küsimusi. Proovi tunni pärast uuesti.',
			array( 'status' => 429 )
		);
	}
	set_transient( $key, $count + 1, HOUR_IN_SECONDS );
	return true;
}

/**
 * @param WP_REST_Request $request Request.
 * @return array<int, array{role: string, content: string}>
 */
function kirjandus_ai_history( WP_REST_Request $request ) {
	$history = $request->get_param( 'history' );
	if ( ! is_array( $history ) ) {
		return array();
	}

	$clean = array();
	foreach ( $history as $item ) {
		if ( ! is_array( $item ) ) {
			continue;
		}
		$role = isset( $item['role'] ) ? (string) $item['role'] : '';
		if ( 'user' !== $role && 'assistant' !== $role ) {
			continue;
		}
		$content = isset( $item['content'] ) ? sanitize_textarea_field( (string) $item['content'] ) : '';
		$content = trim( $content );
		if ( '' === $content ) {
			continue;
		}
		if ( kirjandus_ai_strlen( $content ) > 4000 ) {
			$content = kirjandus_ai_substr( $content, 0, 4000 );
		}
		$clean[] = array(
			'role'    => $role,
			'content' => $content,
		);
	}

	if ( count( $clean ) > 8 ) {
		$clean = array_slice( $clean, -8 );
	}
	return $clean;
}

/**
 * Records and counts the model is allowed to use.
 *
 * @param string $question User question.
 * @return array<string, mixed>|WP_Error
 */
function kirjandus_ai_context( $question ) {
	global $wpdb;

	$table = $wpdb->prefix . 'participants_database';
	if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
		return new WP_Error( 'kirjandus_ai_table', 'Andmetabelit ei leitud.', array( 'status' => 500 ) );
	}

	$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	if ( $found !== $table ) {
		return new WP_Error( 'kirjandus_ai_table', 'Andmetabelit ei leitud.', array( 'status' => 500 ) );
	}

	$actual = kirjandus_ai_actual_columns( $table );
	if ( ! $actual ) {
		return new WP_Error( 'kirjandus_ai_columns', 'Andmetabeli veerge ei saanud lugeda.', array( 'status' => 500 ) );
	}
	if ( ! isset( $actual['id'] ) ) {
		return new WP_Error( 'kirjandus_ai_id', 'Tabelis puudub id veerg.', array( 'status' => 500 ) );
	}

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is prefix plus a fixed suffix.
	$total = $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
	if ( null === $total ) {
		return new WP_Error( 'kirjandus_ai_count', 'Kirjeid ei saanud kokku lugeda.', array( 'status' => 500 ) );
	}

	$terms   = kirjandus_ai_terms( $question );
	$records = array();
	$matched = null;
	if ( $terms ) {
		$found_rows = kirjandus_ai_search( $table, $actual, $terms );
		if ( is_wp_error( $found_rows ) ) {
			return $found_rows;
		}
		$matched = $found_rows['count'];
		$records = $found_rows['records'];
	}

	$ranking = kirjandus_ai_ranking( $question, $table, $actual, $terms );

	return array(
		'total_count' => (int) $total,
		'match_count' => $matched,
		'terms'       => $terms,
		'records'     => $records,
		'ranking'     => $ranking,
		'columns'     => $actual,
	);
}

/**
 * Map requested columns onto the real table, ignoring case.
 *
 * @param string $table Table name.
 * @return string[] Lowercase name => actual column name. Includes id when present.
 */
function kirjandus_ai_actual_columns( $table ) {
	global $wpdb;

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is prefix plus a fixed suffix.
	$definitions = $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A );
	if ( ! is_array( $definitions ) ) {
		return array();
	}

	$present = array();
	foreach ( $definitions as $definition ) {
		$name = isset( $definition['Field'] ) ? (string) $definition['Field'] : '';
		if ( '' === $name || false !== strpos( $name, '`' ) ) {
			continue;
		}
		$present[ kirjandus_ai_lower( $name ) ] = $name;
	}

	$actual = array();
	foreach ( kirjandus_ai_columns() as $column ) {
		$key = kirjandus_ai_lower( $column );
		if ( isset( $present[ $key ] ) ) {
			$actual[ $key ] = $present[ $key ];
		}
	}
	if ( isset( $present['id'] ) ) {
		$actual['id'] = $present['id'];
	}
	return $actual;
}

/**
 * @param string   $table  Table name.
 * @param string[] $actual Lowercase name => actual column.
 * @param string[] $terms  Search words.
 * @return array{count: int, records: array<int, array<string, mixed>>}|WP_Error
 */
function kirjandus_ai_search( $table, $actual, $terms ) {
	global $wpdb;

	$searchable = array();
	foreach ( $actual as $key => $column ) {
		if ( 'id' === $key ) {
			continue;
		}
		$searchable[] = $column;
	}
	if ( ! $searchable ) {
		return array(
			'count'   => 0,
			'records' => array(),
		);
	}

	$where      = array();
	$where_args = array();
	$scores     = array();
	$score_args = array();
	foreach ( $terms as $term ) {
		$like = '%' . $wpdb->esc_like( $term ) . '%';
		$ors  = array();
		foreach ( $searchable as $column ) {
			$quoted         = kirjandus_ai_quote( $column );
			$ors[]          = "{$quoted} LIKE %s";
			$where_args[]   = $like;
			$weight         = (int) kirjandus_ai_weight( $column, $term );
			$scores[]       = "CASE WHEN {$quoted} LIKE %s THEN {$weight} ELSE 0 END";
			$score_args[]   = $like;
		}
		$where[] = '(' . implode( ' OR ', $ors ) . ')';
	}

	$select = array();
	foreach ( $actual as $column ) {
		$select[] = kirjandus_ai_quote( $column );
	}

	$where_sql = implode( ' AND ', $where );
	$sql       = 'SELECT * FROM ( SELECT ' . implode( ', ', $select ) . ', (' . implode( ' + ', $scores ) . ') AS relevance FROM ' . kirjandus_ai_quote( $table ) . ' WHERE ' . $where_sql . ' ) AS ranked WHERE relevance > 0 ORDER BY relevance DESC, ' . kirjandus_ai_quote( $actual['id'] ) . ' ASC LIMIT 25';

	// Score placeholders appear before the WHERE placeholders.
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders are assembled with the terms.
	$prepared = $wpdb->prepare( $sql, array_merge( $score_args, $where_args ) );
	$rows     = $wpdb->get_results( $prepared, ARRAY_A );
	if ( ! is_array( $rows ) ) {
		return new WP_Error( 'kirjandus_ai_search', 'Otsing ebaõnnestus.', array( 'status' => 500 ) );
	}

	$count_sql = 'SELECT COUNT(*) FROM ' . kirjandus_ai_quote( $table ) . ' WHERE ' . $where_sql;
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders are assembled with the terms.
	$count = $wpdb->get_var( $wpdb->prepare( $count_sql, $where_args ) );

	$records = array();
	foreach ( $rows as $row ) {
		$records[] = kirjandus_ai_trim_record( $row );
	}

	return array(
		'count'   => is_numeric( $count ) ? (int) $count : count( $records ),
		'records' => $records,
	);
}

/**
 * Whole-database ranking when the question asks who or what occurs most often.
 *
 * @param string   $question Question.
 * @param string   $table    Table name.
 * @param string[] $actual   Lowercase name => actual column.
 * @param string[] $terms    Remaining search words.
 * @return array<string, mixed>|null
 */
function kirjandus_ai_ranking( $question, $table, $actual, $terms ) {
	global $wpdb;

	$lower = kirjandus_ai_lower( $question );
	if ( ! preg_match( '/kõige\s+rohkem|kõige\s+sagedam|enim|most\s+often|top\b/u', $lower ) ) {
		return null;
	}
	if ( $terms ) {
		return null;
	}

	$aliases = array(
		'tõlkija'      => array( 'tõlkija', 'tolkija', 'tõlkinud', 'tolkinud', 'translator' ),
		'autor'        => array( 'autor', 'autori', 'autorid', 'author' ),
		'kirjastaja'   => array( 'kirjastaja', 'publisher' ),
		'lähtekeel'    => array( 'lähtekeel', 'lahtekeel', 'keel', 'language' ),
		'žanr'         => array( 'žanr', 'zanr', 'genre' ),
		'ilmumisaasta' => array( 'ilmumisaasta', 'aastal', 'aasta', 'year' ),
		'teaviku_laad' => array( 'teaviku', 'laad' ),
		'sihtrühm'     => array( 'sihtrühm', 'sihtruhm' ),
	);

	$matched = array();
	foreach ( $aliases as $column => $words ) {
		if ( ! isset( $actual[ $column ] ) && ! isset( $actual[ kirjandus_ai_lower( $column ) ] ) ) {
			continue;
		}
		foreach ( $words as $word ) {
			if ( preg_match( '/(?:^|[^\p{L}\p{N}])' . preg_quote( $word, '/' ) . '(?:$|[^\p{L}\p{N}])/u', $lower ) ) {
				$matched[ $column ] = true;
				break;
			}
		}
	}
	if ( 1 !== count( $matched ) ) {
		return null;
	}

	$lookup = kirjandus_ai_lower( (string) array_key_first( $matched ) );
	if ( ! isset( $actual[ $lookup ] ) ) {
		return null;
	}
	$column = $actual[ $lookup ];
	$quoted = kirjandus_ai_quote( $column );

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers are whitelisted column names.
	$sql  = "SELECT {$quoted} AS value, COUNT(*) AS total FROM " . kirjandus_ai_quote( $table ) . " WHERE {$quoted} IS NOT NULL AND {$quoted} <> '' GROUP BY {$quoted} ORDER BY total DESC LIMIT 12";
	$rows = $wpdb->get_results( $sql, ARRAY_A );
	if ( ! is_array( $rows ) ) {
		return null;
	}

	$items = array();
	foreach ( $rows as $row ) {
		$value = isset( $row['value'] ) ? $row['value'] : '';
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			continue;
		}
		$items[] = array(
			'value' => kirjandus_ai_substr( wp_check_invalid_utf8( $value ), 0, 200 ),
			'count' => isset( $row['total'] ) ? (int) $row['total'] : 0,
		);
	}

	$labels = kirjandus_ai_labels();
	return array(
		'column' => $column,
		'label'  => isset( $labels[ $lookup ] ) ? $labels[ $lookup ] : $column,
		'items'  => $items,
	);
}

/**
 * @param string $column Column name.
 * @param string $term   Search word.
 * @return int
 */
function kirjandus_ai_weight( $column, $term ) {
	$key = kirjandus_ai_lower( $column );
	if ( in_array( $key, array( 'pealkiri', 'autor', 'originaal_pealkiri', 'tõlkija' ), true ) ) {
		return 3;
	}
	if ( 'ilmumisaasta' === $key && preg_match( '/^\d{4}$/', $term ) ) {
		return 3;
	}
	return 1;
}

/**
 * Words used to find rows. Function words and ranking words are left out.
 *
 * @param string $question Question.
 * @return string[]
 */
function kirjandus_ai_terms( $question ) {
	$stop = array_flip(
		array(
			'ja', 'ning', 'või', 'voi', 'et', 'on', 'ei', 'ka', 'kui', 'mis', 'kes', 'mida', 'kuidas',
			'mitu', 'palju', 'milline', 'millised', 'millal', 'kus', 'see', 'seda', 'selle', 'need',
			'neid', 'oma', 'kohta', 'palun', 'näita', 'naita', 'leia', 'otsi', 'teos', 'teose',
			'teosed', 'teoseid', 'raamat', 'raamatu', 'raamatud', 'raamatuid', 'tõlge', 'tolge',
			'tõlked', 'tolked', 'tõlkeid', 'andmebaas', 'andmebaasis', 'andmebaasi', 'kirje',
			'kirjet', 			'kirjeid', 'oli', 'olid', 'kelle', 'mille', 'millest', 'aastast', 'aastal',
			'aasta', 'ilmus', 'ilmunud', 'the', 'an', 'of', 'in', 'and', 'or', 'what', 'which',
			'who', 'how', 'many', 'show', 'find', 'list', 'from', 'about', 'please', 'kõige',
			'rohkem', 'enim', 'sagedamini', 'sagedam', 'most', 'often', 'top',
			'tõlkija', 'tolkija', 'tõlkinud', 'tolkinud', 'translator', 'autor', 'autori',
			'autorid', 'author', 'kirjastaja', 'publisher', 'lähtekeel', 'lahtekeel', 'keel',
			'language', 'žanr', 'zanr', 'genre', 'ilmumisaasta', 'year', 'teaviku', 'laad',
			'sihtrühm', 'sihtruhm',
		)
	);

	$text  = kirjandus_ai_lower( $question );
	$text  = preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text );
	$parts = preg_split( '/\s+/', trim( (string) $text ) );
	if ( ! is_array( $parts ) ) {
		return array();
	}

	$terms = array();
	foreach ( $parts as $part ) {
		if ( isset( $stop[ $part ] ) ) {
			continue;
		}
		$length = kirjandus_ai_strlen( $part );
		if ( $length < 3 && ! preg_match( '/^\d{4}$/', $part ) ) {
			continue;
		}
		$terms[ $part ] = true;
		if ( count( $terms ) >= 6 ) {
			break;
		}
	}
	return array_keys( $terms );
}

/**
 * @param array<string, mixed> $row Database row.
 * @return array<string, mixed>
 */
function kirjandus_ai_trim_record( $row ) {
	$clean = array();
	foreach ( $row as $key => $value ) {
		if ( 'relevance' === $key || null === $value || '' === $value ) {
			continue;
		}
		if ( is_string( $value ) ) {
			$value = wp_check_invalid_utf8( $value );
			if ( kirjandus_ai_strlen( $value ) > 400 ) {
				$value = kirjandus_ai_substr( $value, 0, 400 ) . '…';
			}
		}
		$clean[ $key ] = 'id' === kirjandus_ai_lower( (string) $key ) && is_numeric( $value ) ? (int) $value : $value;
	}
	return $clean;
}

/**
 * @param string               $question Question.
 * @param array<int, array{role: string, content: string}> $history Prior turns.
 * @param array<string, mixed> $context  Retrieved data.
 * @return array<int, array{role: string, content: string}>
 */
function kirjandus_ai_messages( $question, $history, $context ) {
	$labels = kirjandus_ai_labels();
	$legend = array();
	foreach ( $context['columns'] as $key => $column ) {
		$legend[] = $column . ' = ' . ( isset( $labels[ $key ] ) ? $labels[ $key ] : $column );
	}

	$system = "You are a reference assistant for the Tallinn University Academic Library database of translated literature.\n"
		. "Answer only from the database excerpt attached to the latest user message.\n"
		. "total_count is the number of records in the whole database.\n"
		. "match_count is how many records contain every search term. It is null when no terms were searched.\n"
		. "records are at most 25 of those matching rows, highest relevance first, not the whole database.\n"
		. "ranking, when present, is a whole-database frequency list and is not filtered by a search.\n"
		. "Do not invent titles, people, years, or counts. If the excerpt does not support an answer, say so.\n"
		. "Reply in the same language as the question.\n"
		. "When you mention a work, include pealkiri, autor, and ilmumisaasta when those values are present.\n"
		. 'Columns: ' . implode( '; ', $legend ) . '.';

	$payload = array(
		'total_count' => $context['total_count'],
		'terms'       => $context['terms'],
		'match_count' => $context['match_count'],
		'records'     => $context['records'],
	);
	if ( is_array( $context['ranking'] ) ) {
		$payload['ranking'] = $context['ranking'];
	}

	$encoded = wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	if ( ! is_string( $encoded ) ) {
		$encoded = '{"total_count":' . (int) $context['total_count'] . '}';
	}
	if ( strlen( $encoded ) > 40000 ) {
		$payload['records'] = array_slice( $context['records'], 0, 8 );
		$payload['note']    = 'records were shortened to fit the request.';
		$encoded            = wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	$messages   = array();
	$messages[] = array(
		'role'    => 'system',
		'content' => $system,
	);
	foreach ( $history as $turn ) {
		$messages[] = $turn;
	}
	$messages[] = array(
		'role'    => 'user',
		'content' => "Database excerpt:\n" . $encoded . "\n\nQuestion:\n" . $question,
	);
	return $messages;
}

/**
 * @param array<string, mixed>                            $settings Settings.
 * @param array<int, array{role: string, content: string}> $messages Messages.
 * @return string|WP_Error
 */
function kirjandus_ai_complete( $settings, $messages ) {
	$url  = untrailingslashit( (string) $settings['api_base'] ) . '/chat/completions';
	$body = array(
		'model'       => (string) $settings['model'],
		'temperature' => 0.2,
		'messages'    => $messages,
		'max_tokens'  => 800,
	);

	$response = wp_remote_post(
		$url,
		array(
			'timeout' => 45,
			'headers' => array(
				'Authorization' => 'Bearer ' . (string) $settings['api_key'],
				'Content-Type'  => 'application/json',
			),
			'body'    => wp_json_encode( $body ),
		)
	);

	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'kirjandus_ai_http', 'Mudeli päring ebaõnnestus.', array( 'status' => 502 ) );
	}

	$status = (int) wp_remote_retrieve_response_code( $response );
	$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	if ( $status < 200 || $status >= 300 || ! is_array( $data ) ) {
		return new WP_Error( 'kirjandus_ai_upstream', 'Mudeli päring ebaõnnestus.', array( 'status' => 502 ) );
	}

	$content = '';
	if ( isset( $data['choices'][0]['message']['content'] ) ) {
		$content = $data['choices'][0]['message']['content'];
	}
	if ( is_array( $content ) ) {
		$text = '';
		foreach ( $content as $part ) {
			if ( is_array( $part ) && isset( $part['text'] ) ) {
				$text .= (string) $part['text'];
			}
		}
		$content = $text;
	}
	$content = trim( (string) $content );
	if ( '' === $content ) {
		return new WP_Error( 'kirjandus_ai_empty_reply', 'Mudel ei vastanud.', array( 'status' => 502 ) );
	}
	return $content;
}

/**
 * @param string $name Identifier already checked.
 * @return string
 */
function kirjandus_ai_quote( $name ) {
	return '`' . str_replace( '`', '``', $name ) . '`';
}

/**
 * @param string $text Text.
 * @return string
 */
function kirjandus_ai_lower( $text ) {
	if ( function_exists( 'mb_strtolower' ) ) {
		return mb_strtolower( $text, 'UTF-8' );
	}
	return strtolower( $text );
}

/**
 * @param string $text Text.
 * @return int
 */
function kirjandus_ai_strlen( $text ) {
	if ( function_exists( 'mb_strlen' ) ) {
		return (int) mb_strlen( $text, 'UTF-8' );
	}
	return strlen( $text );
}

/**
 * @param string $text  Text.
 * @param int    $start Start.
 * @param int    $length Length.
 * @return string
 */
function kirjandus_ai_substr( $text, $start, $length ) {
	if ( function_exists( 'mb_substr' ) ) {
		return (string) mb_substr( $text, $start, $length, 'UTF-8' );
	}
	return substr( $text, $start, $length );
}

/**
 * Load assets early when the shortcode is in the post content.
 *
 * @return void
 */
function kirjandus_ai_maybe_enqueue() {
	if ( ! is_singular() ) {
		return;
	}
	$post = get_post();
	if ( $post instanceof WP_Post && has_shortcode( $post->post_content, 'kirjandus_ai_chat' ) ) {
		kirjandus_ai_enqueue();
	}
}

/**
 * @return void
 */
function kirjandus_ai_enqueue() {
	static $done = false;
	if ( $done ) {
		return;
	}
	$done = true;

	wp_enqueue_style(
		'kirjandus-ai-chat',
		plugins_url( 'assets/chat.css', KIRJANDUS_AI_FILE ),
		array(),
		KIRJANDUS_AI_VERSION
	);
	wp_enqueue_script(
		'kirjandus-ai-chat',
		plugins_url( 'assets/chat.js', KIRJANDUS_AI_FILE ),
		array(),
		KIRJANDUS_AI_VERSION,
		true
	);
	wp_localize_script(
		'kirjandus-ai-chat',
		'kirjandusAiChat',
		array(
			'restUrl' => rest_url( 'kirjandus-ai/v1/chat' ),
		)
	);
}

/**
 * @return string
 */
function kirjandus_ai_shortcode() {
	kirjandus_ai_enqueue();

	ob_start();
	?>
	<section class="kirjandus-ai" data-kirjandus-ai aria-labelledby="kirjandus-ai-title">
		<header class="kirjandus-ai__header">
			<p class="kirjandus-ai__kicker">Tõlkekirjandus</p>
			<h2 id="kirjandus-ai-title">Küsi andmebaasist</h2>
			<p>Vastused põhinevad samadel kirjetel, mida näitab avalik andmebaas.</p>
		</header>
		<div class="kirjandus-ai__log" data-log role="log" aria-live="polite"></div>
		<form class="kirjandus-ai__form" data-form>
			<label class="kirjandus-ai__sr" for="kirjandus-ai-input">Küsimus</label>
			<textarea id="kirjandus-ai-input" data-input rows="3" maxlength="2000" placeholder="Näiteks: milliseid teoseid on tõlkinud…"></textarea>
			<div class="kirjandus-ai__actions">
				<button type="button" data-clear>Tühjenda</button>
				<button type="submit">Saada</button>
			</div>
		</form>
		<p class="kirjandus-ai__note">Kontrolli olulised nimed ja aastad andmebaasist. Vastus ei asenda kirjet ennast.</p>
	</section>
	<?php
	return (string) ob_get_clean();
}
