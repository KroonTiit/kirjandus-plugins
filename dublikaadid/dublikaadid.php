<?php
/**
 * Plugin Name: Dublikaadid
 * Description: Leiab valitud väljade järgi dubleerivad read ja näitab need aadressil /dublikaadid.
 * Version: 1.4.0
 * Requires at least: 5.8
 * Requires PHP: 7.2
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Leave empty to use the table that has teaviku_laad, pealkiri and autor.
 * Set this only when more than one table matches and the largest one is wrong.
 */
if (!defined('DUBLIKAADID_TABLE')) {
	define('DUBLIKAADID_TABLE', '');
}

const DUBLIKAADID_PER_PAGE = 40;
const DUBLIKAADID_ROWS_PER_GROUP = 30;

/**
 * Columns from the example export. These are the only fields offered and shown.
 */
function dublikaadid_labels() {
	return array(
		'teaviku_laad' => 'Teaviku laad',
		'sihtrühm' => 'Sihtrühm',
		'pealkiri' => 'Pealkiri',
		'autor' => 'Autor',
		'originaal_pealkiri' => 'Originaalpealkiri',
		'žanr' => 'Žanr',
		'tõlkija' => 'Tõlkija',
		'lähtekeel' => 'Lähtekeel',
		'lähtekirjandus' => 'Lähtekirjandus',
		'toimetaja' => 'Toimetaja',
		'ees__järelsõna_autor' => 'Ees- või järelsõna autor',
		'ilmumiskoht' => 'Ilmumiskoht',
		'kirjastaja' => 'Kirjastaja',
		'ilmumisaasta' => 'Ilmumisaasta',
		'füüsiline_kirjeldus' => 'Füüsiline kirjeldus',
		'trükikordus' => 'Trükikordus',
		'sarjaandmed' => 'Sarjaandmed',
		'arvustatava_tõlkeraamatu_autor' => 'Arvustatava tõlkeraamatu autor',
		'väljaanne' => 'Väljaanne',
		'number_leheküljed' => 'Number / leheküljed',
		'sisu' => 'Sisu',
		'märkused' => 'Märkused',
	);
}

function dublikaadid_lower($value) {
	$value = (string) $value;
	if (function_exists('mb_strtolower')) {
		return mb_strtolower($value, 'UTF-8');
	}
	return strtolower($value);
}

function dublikaadid_ident($name) {
	return '`' . str_replace('`', '``', $name) . '`';
}

function dublikaadid_register_rewrite() {
	add_rewrite_rule('^dublikaadid/?$', 'index.php?dublikaadid=1', 'top');
	add_rewrite_tag('%dublikaadid%', '([0-9]+)');
}
add_action('init', 'dublikaadid_register_rewrite', 10);

function dublikaadid_flush_rewrite_once() {
	if (get_option('dublikaadid_rewrite_version') === '1') {
		return;
	}
	flush_rewrite_rules(false);
	update_option('dublikaadid_rewrite_version', '1', false);
}
add_action('init', 'dublikaadid_flush_rewrite_once', 20);

function dublikaadid_activate() {
	dublikaadid_register_rewrite();
	flush_rewrite_rules(false);
	update_option('dublikaadid_rewrite_version', '1', false);
}
register_activation_hook(__FILE__, 'dublikaadid_activate');

function dublikaadid_deactivate() {
	delete_option('dublikaadid_rewrite_version');
	flush_rewrite_rules(false);
}
register_deactivation_hook(__FILE__, 'dublikaadid_deactivate');

function dublikaadid_action_links($links) {
	$url = home_url('/dublikaadid/');
	array_unshift($links, '<a href="' . esc_url($url) . '">Ava aruanne</a>');
	return $links;
}
add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'dublikaadid_action_links');

function dublikaadid_admin_menu() {
	add_management_page(
		'Dublikaadid',
		'Dublikaadid',
		'manage_options',
		'dublikaadid',
		'dublikaadid_admin_redirect'
	);
}
add_action('admin_menu', 'dublikaadid_admin_menu');

function dublikaadid_admin_redirect() {
	wp_safe_redirect(home_url('/dublikaadid/'));
	exit;
}

function dublikaadid_is_request() {
	if (get_query_var('dublikaadid')) {
		return true;
	}

	$request_path = '';
	if (isset($_SERVER['REQUEST_URI'])) {
		$request_path = wp_parse_url(wp_unslash($_SERVER['REQUEST_URI']), PHP_URL_PATH);
	}
	$request_path = trim((string) $request_path, '/');

	$home_path = trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
	if ($home_path !== '' && ($request_path === $home_path || strpos($request_path, $home_path . '/') === 0)) {
		$request_path = trim(substr($request_path, strlen($home_path)), '/');
	}

	return $request_path === 'dublikaadid';
}

function dublikaadid_maybe_render() {
	if (!dublikaadid_is_request()) {
		return;
	}

	if (!defined('DONOTCACHEPAGE')) {
		define('DONOTCACHEPAGE', true);
	}
	nocache_headers();

	if (!is_user_logged_in()) {
		auth_redirect();
	}
	if (!current_user_can('manage_options')) {
		wp_die('Sul pole õigust seda lehte vaadata.', 'Dublikaadid', array('response' => 403));
	}

	if (function_exists('set_time_limit')) {
		set_time_limit(180);
	}

	dublikaadid_render();
	exit;
}
add_action('template_redirect', 'dublikaadid_maybe_render', 0);

function dublikaadid_find_tables() {
	global $wpdb;

	$tables = $wpdb->get_col('SHOW TABLES');
	if (!is_array($tables)) {
		return array();
	}

	$matches = array();
	foreach ($tables as $table) {
		$columns = $wpdb->get_col('SHOW COLUMNS FROM ' . dublikaadid_ident($table));
		if (!is_array($columns)) {
			continue;
		}
		$names = array();
		foreach ($columns as $column) {
			$names[dublikaadid_lower($column)] = true;
		}
		if (isset($names['teaviku_laad'], $names['pealkiri'], $names['autor'])) {
			$matches[] = $table;
		}
	}

	return $matches;
}

function dublikaadid_column_meta($table) {
	global $wpdb;
	$columns = $wpdb->get_results('SHOW COLUMNS FROM ' . dublikaadid_ident($table), ARRAY_A);
	return is_array($columns) ? $columns : array();
}

/**
 * Id and timestamp columns stay out of the comparison so two imported copies still match.
 */
function dublikaadid_split_columns($columns) {
	$skip = array(
		'id' => true,
		'created_at' => true,
		'updated_at' => true,
		'created' => true,
		'modified' => true,
		'date_created' => true,
		'date_modified' => true,
	);

	$compare = array();
	$id_columns = array();
	foreach ($columns as $column) {
		$name = $column['Field'];
		$extra = isset($column['Extra']) ? $column['Extra'] : '';
		$is_auto = stripos($extra, 'auto_increment') !== false;
		if ($is_auto || isset($skip[dublikaadid_lower($name)])) {
			$id_columns[] = $name;
			continue;
		}
		if (!dublikaadid_is_example_field($name)) {
			continue;
		}
		$compare[] = $name;
	}

	return array(dublikaadid_order_example($compare), $id_columns);
}

function dublikaadid_hash_expr($columns, $alias = '') {
	$parts = array();
	foreach ($columns as $column) {
		$field = dublikaadid_ident($column);
		if ($alias !== '') {
			$field = dublikaadid_ident($alias) . '.' . $field;
		}
		$parts[] = 'IFNULL(' . $field . ", '')";
	}
	if (!$parts) {
		return "SHA2('', 256)";
	}
	return 'SHA2(CONCAT(' . implode(', CHAR(31), ', $parts) . '), 256)';
}

function dublikaadid_query($sql) {
	global $wpdb;
	$wpdb->last_error = '';
	$result = $wpdb->get_results($sql, ARRAY_A);
	if (!is_array($result)) {
		return new WP_Error('dublikaadid_query', $wpdb->last_error ? $wpdb->last_error : 'Päring ebaõnnestus.');
	}
	if ($wpdb->last_error) {
		return new WP_Error('dublikaadid_query', $wpdb->last_error);
	}
	return $result;
}

function dublikaadid_var($sql) {
	global $wpdb;
	$wpdb->last_error = '';
	$value = $wpdb->get_var($sql);
	if ($wpdb->last_error) {
		return new WP_Error('dublikaadid_query', $wpdb->last_error);
	}
	return $value;
}

function dublikaadid_results_url($table, $multiple, $fields, $page) {
	$args = array();
	if ($multiple) {
		$args['tabel'] = $table;
	}
	if ($fields) {
		$args['otsi'] = '1';
		$args['valjad'] = array_values($fields);
	}
	if ($page > 1) {
		$args['leht'] = $page;
	}
	return add_query_arg($args, home_url('/dublikaadid/'));
}

function dublikaadid_requested_fields($source, $matchable) {
	$raw = array();
	if ($source === 'post' && isset($_POST['valjad']) && is_array($_POST['valjad'])) {
		$raw = wp_unslash($_POST['valjad']);
	} elseif ($source === 'get' && isset($_GET['valjad']) && is_array($_GET['valjad'])) {
		$raw = wp_unslash($_GET['valjad']);
	}

	$allowed = array();
	foreach ($matchable as $column) {
		$allowed[dublikaadid_lower($column)] = $column;
	}

	$chosen = array();
	foreach ($raw as $name) {
		$key = dublikaadid_lower($name);
		if (isset($allowed[$key])) {
			$chosen[$allowed[$key]] = true;
		}
	}

	$ordered = array();
	foreach ($matchable as $column) {
		if (isset($chosen[$column])) {
			$ordered[] = $column;
		}
	}
	return $ordered;
}

function dublikaadid_primary_key($columns) {
	$primary = array();
	$auto = '';
	foreach ($columns as $column) {
		$extra = isset($column['Extra']) ? $column['Extra'] : '';
		if ($auto === '' && stripos($extra, 'auto_increment') !== false) {
			$auto = $column['Field'];
		}
		if (isset($column['Key']) && $column['Key'] === 'PRI') {
			$primary[] = $column['Field'];
		}
	}
	if ($auto !== '') {
		return $auto;
	}
	if (count($primary) === 1) {
		return $primary[0];
	}
	return '';
}

function dublikaadid_valid_id($id) {
	$id = (string) $id;
	return $id !== '' && strlen($id) <= 64 && preg_match('/^[A-Za-z0-9_-]+$/', $id);
}

function dublikaadid_redirect($table, $multiple, $fields, $page, $teade, $arv = 0) {
	$url = dublikaadid_results_url($table, $multiple, $fields, $page);
	$args = array('teade' => $teade);
	if ($arv > 0) {
		$args['arv'] = $arv;
	}
	wp_safe_redirect(add_query_arg($args, $url));
	exit;
}

function dublikaadid_label($column) {
	$labels = dublikaadid_labels();
	$key = dublikaadid_lower($column);
	if (isset($labels[$key])) {
		return $labels[$key];
	}
	return ucfirst(str_replace('_', ' ', $column));
}

function dublikaadid_is_example_field($name) {
	$allowed = array();
	foreach (array_keys(dublikaadid_labels()) as $field) {
		$allowed[dublikaadid_lower($field)] = true;
	}
	return isset($allowed[dublikaadid_lower($name)]);
}

function dublikaadid_order_example($columns) {
	$by_lower = array();
	foreach ($columns as $column) {
		$by_lower[dublikaadid_lower($column)] = $column;
	}
	$ordered = array();
	foreach (array_keys(dublikaadid_labels()) as $field) {
		$key = dublikaadid_lower($field);
		if (isset($by_lower[$key])) {
			$ordered[] = $by_lower[$key];
		}
	}
	return $ordered;
}

function dublikaadid_sort_ids($ids) {
	usort(
		$ids,
		function ($a, $b) {
			if (is_numeric($a) && is_numeric($b)) {
				return (float) $a <=> (float) $b;
			}
			return strcmp((string) $a, (string) $b);
		}
	);
	return $ids;
}

function dublikaadid_id_is_duplicate($table, $id_column, $hash, $id) {
	global $wpdb;

	$table_sql = dublikaadid_ident($table);
	$id_sql = dublikaadid_ident($id_column);
	$sql = $wpdb->prepare(
		"SELECT COUNT(*) FROM {$table_sql} WHERE {$hash} = (SELECT {$hash} FROM {$table_sql} WHERE {$id_sql} = %s)",
		(string) $id
	);
	$count = dublikaadid_var($sql);
	if (is_wp_error($count)) {
		return $count;
	}
	return (int) $count >= 2;
}

function dublikaadid_delete_ids($table, $id_column, $ids) {
	global $wpdb;

	$clean = array();
	foreach ($ids as $id) {
		if (dublikaadid_valid_id($id)) {
			$clean[(string) $id] = true;
		}
	}
	$clean = array_keys($clean);
	if (!$clean) {
		return 0;
	}

	$table_sql = dublikaadid_ident($table);
	$id_sql = dublikaadid_ident($id_column);
	$deleted = 0;
	foreach (array_chunk($clean, 200) as $chunk) {
		$placeholders = implode(', ', array_fill(0, count($chunk), '%s'));
		$sql = $wpdb->prepare(
			"DELETE FROM {$table_sql} WHERE {$id_sql} IN ($placeholders)",
			...$chunk
		);
		$wpdb->last_error = '';
		$result = $wpdb->query($sql);
		if ($result === false || $wpdb->last_error) {
			$message = $wpdb->last_error ? $wpdb->last_error : 'Kustutamine ebaõnnestus.';
			if ($deleted > 0) {
				$message = 'Kustutasin ' . $deleted . ' rida, siis tekkis viga: ' . $message;
			}
			return new WP_Error('dublikaadid_delete', $message);
		}
		$deleted += (int) $result;
	}
	return $deleted;
}

function dublikaadid_delete_all_duplicates($table, $fields) {
	global $wpdb;

	$table_sql = dublikaadid_ident($table);
	$hash = dublikaadid_hash_expr($fields);
	$hash_dest = dublikaadid_hash_expr($fields, 'dest');
	$sql = "DELETE dest FROM {$table_sql} dest
		INNER JOIN (
			SELECT h FROM (
				SELECT {$hash} AS h
				FROM {$table_sql}
			) raw
			GROUP BY h
			HAVING COUNT(*) > 1
		) dups ON {$hash_dest} = dups.h";

	$wpdb->last_error = '';
	$result = $wpdb->query($sql);
	if ($result === false || $wpdb->last_error) {
		return new WP_Error('dublikaadid_delete', $wpdb->last_error ? $wpdb->last_error : 'Kustutamine ebaõnnestus.');
	}
	return (int) $wpdb->rows_affected;
}

function dublikaadid_fail_redirect($table, $multiple, $fields, $page, $error) {
	set_transient('dublikaadid_error_' . get_current_user_id(), $error->get_error_message(), 60);
	dublikaadid_redirect($table, $multiple, $fields, $page, 'viga');
}

function dublikaadid_handle_post($table, $multiple, $matchable, $id_column) {
	if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
		return;
	}
	if (!isset($_POST['dublikaadid_action'])) {
		return;
	}

	check_admin_referer('dublikaadid_delete');

	$action = sanitize_key(wp_unslash($_POST['dublikaadid_action']));
	$fields = dublikaadid_requested_fields('post', $matchable);
	$page = isset($_POST['leht']) ? absint(wp_unslash($_POST['leht'])) : 1;
	if ($page < 1) {
		$page = 1;
	}

	if (!$fields) {
		dublikaadid_redirect($table, $multiple, array(), 1, 'vali');
	}
	if ($id_column === '') {
		dublikaadid_redirect($table, $multiple, $fields, $page, 'pole_id');
	}

	if ($action === 'delete') {
		$row_id = isset($_POST['row_id']) ? wp_unslash($_POST['row_id']) : '';
		if (!dublikaadid_valid_id($row_id)) {
			dublikaadid_redirect($table, $multiple, $fields, $page, 'ei_ole');
		}
		$check = dublikaadid_id_is_duplicate($table, $id_column, dublikaadid_hash_expr($fields), $row_id);
		if (is_wp_error($check)) {
			dublikaadid_fail_redirect($table, $multiple, $fields, $page, $check);
		}
		if (!$check) {
			dublikaadid_redirect($table, $multiple, $fields, $page, 'ei_ole');
		}
		$deleted = dublikaadid_delete_ids($table, $id_column, array($row_id));
		if (is_wp_error($deleted)) {
			dublikaadid_fail_redirect($table, $multiple, $fields, $page, $deleted);
		}
		dublikaadid_redirect($table, $multiple, $fields, $page, 'kustutatud', (int) $deleted);
	}

	if ($action === 'delete_all') {
		$deleted = dublikaadid_delete_all_duplicates($table, $fields);
		if (is_wp_error($deleted)) {
			dublikaadid_fail_redirect($table, $multiple, $fields, 1, $deleted);
		}
		dublikaadid_redirect($table, $multiple, $fields, 1, 'kustutatud', (int) $deleted);
	}

	dublikaadid_redirect($table, $multiple, $fields, $page, 'vali');
}

function dublikaadid_ids_by_hash($table, $id_column, $hash, $hashes) {
	global $wpdb;

	$by_hash = array();
	if (!$hashes) {
		return $by_hash;
	}

	$table_sql = dublikaadid_ident($table);
	$id_sql = dublikaadid_ident($id_column);
	foreach (array_chunk($hashes, 50) as $chunk) {
		$placeholders = implode(', ', array_fill(0, count($chunk), '%s'));
		$sql = $wpdb->prepare(
			"SELECT row_id, h FROM (
				SELECT {$id_sql} AS row_id, {$hash} AS h
				FROM {$table_sql}
			) raw
			WHERE h IN ($placeholders)",
			...$chunk
		);
		$found = dublikaadid_query($sql);
		if (is_wp_error($found)) {
			return $found;
		}
		foreach ($found as $row) {
			if (!isset($by_hash[$row['h']])) {
				$by_hash[$row['h']] = array();
			}
			$by_hash[$row['h']][] = (string) $row['row_id'];
		}
	}
	return $by_hash;
}

function dublikaadid_rows_by_ids($table, $id_column, $ids) {
	global $wpdb;

	$by_id = array();
	if (!$ids) {
		return $by_id;
	}

	$table_sql = dublikaadid_ident($table);
	$id_sql = dublikaadid_ident($id_column);
	foreach (array_chunk($ids, 200) as $chunk) {
		$placeholders = implode(', ', array_fill(0, count($chunk), '%s'));
		$sql = $wpdb->prepare(
			"SELECT * FROM {$table_sql} WHERE {$id_sql} IN ($placeholders)",
			...$chunk
		);
		$rows = dublikaadid_query($sql);
		if (is_wp_error($rows)) {
			return $rows;
		}
		foreach ($rows as $row) {
			$by_id[(string) $row[$id_column]] = $row;
		}
	}
	return $by_id;
}

function dublikaadid_rows_by_hashes($table, $hash, $hashes) {
	global $wpdb;

	$by_hash = array();
	if (!$hashes) {
		return $by_hash;
	}

	$table_sql = dublikaadid_ident($table);
	foreach (array_chunk($hashes, 20) as $chunk) {
		$placeholders = implode(', ', array_fill(0, count($chunk), '%s'));
		$sql = $wpdb->prepare(
			"SELECT * FROM (
				SELECT *, {$hash} AS dublikaadid_hash
				FROM {$table_sql}
			) raw
			WHERE dublikaadid_hash IN ($placeholders)",
			...$chunk
		);
		$rows = dublikaadid_query($sql);
		if (is_wp_error($rows)) {
			return $rows;
		}
		foreach ($rows as $row) {
			$hash_value = $row['dublikaadid_hash'];
			unset($row['dublikaadid_hash']);
			if (!isset($by_hash[$hash_value])) {
				$by_hash[$hash_value] = array();
			}
			$by_hash[$hash_value][] = $row;
		}
	}
	return $by_hash;
}

function dublikaadid_load_report($table, $fields, $id_column, $name_map, $page) {
	global $wpdb;

	$table_sql = dublikaadid_ident($table);
	$hash = dublikaadid_hash_expr($fields);
	$pealkiri = dublikaadid_ident($name_map['pealkiri']);
	$autor = dublikaadid_ident($name_map['autor']);

	$summary = dublikaadid_query(
		"SELECT COUNT(*) AS groups_n, COALESCE(SUM(c), 0) AS rows_n
		FROM (
			SELECT COUNT(*) AS c
			FROM (
				SELECT {$hash} AS h
				FROM {$table_sql}
			) raw
			GROUP BY h
			HAVING COUNT(*) > 1
		) grouped"
	);
	if (is_wp_error($summary)) {
		return $summary;
	}
	if (!isset($summary[0])) {
		return new WP_Error('dublikaadid_query', 'Koondpäring ei tagastanud tulemust.');
	}

	$group_count = (int) $summary[0]['groups_n'];
	$duplicate_rows = (int) $summary[0]['rows_n'];
	$pages = max(1, (int) ceil($group_count / DUBLIKAADID_PER_PAGE));
	if ($page < 1) {
		$page = 1;
	}
	if ($page > $pages) {
		$page = $pages;
	}
	$offset = ($page - 1) * DUBLIKAADID_PER_PAGE;

	$groups = array();
	$rows_by_hash = array();
	if ($group_count > 0) {
		$limit_sql = $wpdb->prepare('LIMIT %d OFFSET %d', DUBLIKAADID_PER_PAGE, $offset);
		$groups = dublikaadid_query(
			"SELECT h, c, pealkiri, autor
			FROM (
				SELECT h, COUNT(*) AS c, MIN(pealkiri) AS pealkiri, MIN(autor) AS autor
				FROM (
					SELECT {$hash} AS h, {$pealkiri} AS pealkiri, {$autor} AS autor
					FROM {$table_sql}
				) raw
				GROUP BY h
				HAVING COUNT(*) > 1
			) grouped
			ORDER BY pealkiri ASC, autor ASC
			{$limit_sql}"
		);
		if (is_wp_error($groups)) {
			return $groups;
		}

		$hashes = array();
		$page_rows = 0;
		foreach ($groups as $group) {
			$page_rows += (int) $group['c'];
			if (isset($group['h']) && preg_match('/^[a-f0-9]{64}$/i', $group['h'])) {
				$hashes[] = $group['h'];
			}
		}

		if ($id_column !== '' && $hashes) {
			$ids_by_hash = dublikaadid_ids_by_hash($table, $id_column, $hash, $hashes);
			if (is_wp_error($ids_by_hash)) {
				return $ids_by_hash;
			}
			$show_ids = array();
			$sliced = array();
			foreach ($hashes as $hash_value) {
				$ids = isset($ids_by_hash[$hash_value]) ? dublikaadid_sort_ids($ids_by_hash[$hash_value]) : array();
				$sliced[$hash_value] = array_slice($ids, 0, DUBLIKAADID_ROWS_PER_GROUP);
				$show_ids = array_merge($show_ids, $sliced[$hash_value]);
			}
			$full_rows = dublikaadid_rows_by_ids($table, $id_column, $show_ids);
			if (is_wp_error($full_rows)) {
				return $full_rows;
			}
			foreach ($sliced as $hash_value => $ids) {
				$rows_by_hash[$hash_value] = array();
				foreach ($ids as $id) {
					if (isset($full_rows[$id])) {
						$rows_by_hash[$hash_value][] = $full_rows[$id];
					}
				}
			}
		} elseif ($hashes && $page_rows <= 800) {
			$rows_by_hash = dublikaadid_rows_by_hashes($table, $hash, $hashes);
			if (is_wp_error($rows_by_hash)) {
				return $rows_by_hash;
			}
			foreach ($rows_by_hash as $hash_value => $rows) {
				$rows_by_hash[$hash_value] = array_slice($rows, 0, DUBLIKAADID_ROWS_PER_GROUP);
			}
		}
	}

	return array(
		'group_count' => $group_count,
		'duplicate_rows' => $duplicate_rows,
		'page' => $page,
		'pages' => $pages,
		'groups' => $groups,
		'rows_by_hash' => $rows_by_hash,
	);
}

function dublikaadid_largest_table($tables) {
	$best = $tables[0];
	$best_count = -1;
	foreach ($tables as $table) {
		$count = dublikaadid_var('SELECT COUNT(*) FROM ' . dublikaadid_ident($table));
		if (is_wp_error($count)) {
			continue;
		}
		$count = (int) $count;
		if ($count > $best_count) {
			$best_count = $count;
			$best = $table;
		}
	}
	return $best;
}

function dublikaadid_resolve_table($tables) {
	if (DUBLIKAADID_TABLE !== '') {
		$forced = array();
		foreach ($tables as $table) {
			if ($table === DUBLIKAADID_TABLE) {
				$forced[] = $table;
			}
		}
		if (!$forced) {
			return new WP_Error(
				'dublikaadid_table',
				'Konstant DUBLIKAADID_TABLE viitab tabelile ' . DUBLIKAADID_TABLE . ', aga sellel tabelil pole veerge teaviku_laad, pealkiri ja autor.'
			);
		}
		$tables = $forced;
	}

	$requested = '';
	if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['tabel'])) {
		$requested = wp_unslash($_POST['tabel']);
	} elseif (isset($_GET['tabel'])) {
		$requested = wp_unslash($_GET['tabel']);
	}

	$table = $tables[0];
	if ($requested !== '' && in_array($requested, $tables, true)) {
		$table = $requested;
	} elseif (count($tables) > 1 && $requested === '') {
		$table = dublikaadid_largest_table($tables);
	}

	return array($tables, $table);
}

function dublikaadid_render() {
	$tables = dublikaadid_find_tables();
	if (!$tables) {
		dublikaadid_layout_start('Dublikaadid');
		echo '<h1>Dublikaadid</h1>';
		echo '<p>Ei leidnud tabelit, millel on veerud <code>teaviku_laad</code>, <code>pealkiri</code> ja <code>autor</code>.</p>';
		dublikaadid_layout_end();
		return;
	}

	$resolved = dublikaadid_resolve_table($tables);
	if (is_wp_error($resolved)) {
		dublikaadid_layout_start('Dublikaadid');
		echo '<h1>Dublikaadid</h1><p>' . esc_html($resolved->get_error_message()) . '</p>';
		dublikaadid_layout_end();
		return;
	}

	list($tables, $table) = $resolved;
	$columns = dublikaadid_column_meta($table);
	list($matchable, $id_columns) = dublikaadid_split_columns($columns);
	if (!$matchable) {
		dublikaadid_layout_start('Dublikaadid');
		echo '<h1>Dublikaadid</h1><p>Tabelil <code>' . esc_html($table) . '</code> pole võrreldavaid veerge.</p>';
		dublikaadid_layout_end();
		return;
	}

	$id_column = dublikaadid_primary_key($columns);
	$multiple = count($tables) > 1;
	$name_map = array();
	foreach ($columns as $column) {
		$name_map[dublikaadid_lower($column['Field'])] = $column['Field'];
	}

	dublikaadid_handle_post($table, $multiple, $matchable, $id_column);

	$searched = isset($_GET['otsi']) && (string) wp_unslash($_GET['otsi']) === '1';
	$fields = $searched ? dublikaadid_requested_fields('get', $matchable) : array();
	$page = isset($_GET['leht']) ? absint(wp_unslash($_GET['leht'])) : 1;

	$total_rows = dublikaadid_var('SELECT COUNT(*) FROM ' . dublikaadid_ident($table));
	$report = null;
	$query_error = '';
	if ($searched && $fields) {
		$report = dublikaadid_load_report($table, $fields, $id_column, $name_map, $page);
		if (is_wp_error($report)) {
			$query_error = $report->get_error_message();
			$report = null;
		}
	}

	dublikaadid_layout_start('Dublikaadid');
	echo '<h1>Dublikaadid</h1>';
	if (!is_wp_error($total_rows)) {
		echo '<p class="lead">Tabel <code>' . esc_html($table) . '</code> · ridu tabelis <strong>' . esc_html(number_format_i18n((int) $total_rows)) . '</strong></p>';
	}
	dublikaadid_render_switcher($tables, $table, $fields);
	dublikaadid_render_notice();
	if ($query_error !== '') {
		echo '<p class="notice error">' . esc_html($query_error) . '</p>';
	}
	dublikaadid_render_form($table, $multiple, $matchable, $fields, $id_column);
	if ($searched && !$fields) {
		echo '<p class="empty">Vali vähemalt üks väli.</p>';
	}
	if ($report) {
		dublikaadid_render_report($table, $multiple, $fields, $id_column, $report);
	}
	dublikaadid_layout_end();
}

function dublikaadid_render_switcher($tables, $table, $fields) {
	if (count($tables) < 2) {
		return;
	}
	echo '<p class="switch">Tabel: ';
	$links = array();
	foreach ($tables as $candidate) {
		$url = esc_url(dublikaadid_results_url($candidate, true, $fields, 1));
		if ($candidate === $table) {
			$links[] = '<strong>' . esc_html($candidate) . '</strong>';
		} else {
			$links[] = '<a href="' . $url . '">' . esc_html($candidate) . '</a>';
		}
	}
	echo implode(' · ', $links);
	echo '</p>';
}

function dublikaadid_render_notice() {
	if (!isset($_GET['teade'])) {
		return;
	}
	$teade = sanitize_key(wp_unslash($_GET['teade']));
	$arv = isset($_GET['arv']) ? absint(wp_unslash($_GET['arv'])) : 0;
	if ($teade === 'kustutatud') {
		echo '<p class="notice">Kustutasin <strong>' . esc_html(number_format_i18n($arv)) . '</strong> rida.</p>';
		return;
	}
	if ($teade === 'ei_ole') {
		echo '<p class="notice error">Rida jäi alles, sest see ei ole valitud väljade järgi enam dublikaat.</p>';
		return;
	}
	if ($teade === 'pole_id') {
		echo '<p class="notice error">Tabelil pole ühte id-veergu, seega ridu ei saa kustutada.</p>';
		return;
	}
	if ($teade === 'vali') {
		echo '<p class="notice error">Vali vähemalt üks väli.</p>';
		return;
	}
	if ($teade === 'viga') {
		$message = get_transient('dublikaadid_error_' . get_current_user_id());
		delete_transient('dublikaadid_error_' . get_current_user_id());
		if (!$message) {
			$message = 'Kustutamine ebaõnnestus.';
		}
		echo '<p class="notice error">' . esc_html($message) . '</p>';
	}
}

function dublikaadid_render_form($table, $multiple, $matchable, $fields, $id_column) {
	$checked = array();
	foreach ($fields as $field) {
		$checked[$field] = true;
	}

	echo '<form class="chooser" method="get" action="' . esc_url(home_url('/dublikaadid/')) . '">';
	echo '<input type="hidden" name="otsi" value="1">';
	if ($multiple) {
		echo '<input type="hidden" name="tabel" value="' . esc_attr($table) . '">';
	}
	echo '<fieldset id="dublikaadid-fields"><legend>Millised väljad peavad kattuma?</legend>';
	echo '<div class="fields">';
	foreach ($matchable as $column) {
		echo '<label><input type="checkbox" name="valjad[]" value="' . esc_attr($column) . '"';
		if (isset($checked[$column])) {
			echo ' checked';
		}
		echo '> ' . esc_html(dublikaadid_label($column)) . '</label>';
	}
	echo '</div></fieldset>';
	echo '<p class="hint">Tühi väli ja NULL loetakse samaks. Kaks rida on dublikaadid, kui kõik valitud väljad kattuvad. Id-d võrdlusse ei võeta.</p>';
	if ($id_column === '') {
		echo '<p class="hint">Sellel tabelil pole ühte id-veergu, seega leitud ridu ei saa siit kustutada.</p>';
	}
	echo '<p class="field-actions">';
	echo '<button type="button" id="dublikaadid-all">Vali kõik</button>';
	echo '<button type="button" id="dublikaadid-none">Tühjenda</button>';
	echo '<button type="submit" class="primary">Näita dublikaate</button>';
	echo '</p></form>';
	echo '<script>
		(function () {
			var box = document.getElementById("dublikaadid-fields");
			function setAll(state) {
				var inputs = box.querySelectorAll("input[type=checkbox]");
				for (var i = 0; i < inputs.length; i++) inputs[i].checked = state;
			}
			document.getElementById("dublikaadid-all").onclick = function () { setAll(true); };
			document.getElementById("dublikaadid-none").onclick = function () { setAll(false); };
		})();
	</script>';
}

function dublikaadid_echo_hidden_state($table, $multiple, $fields, $page) {
	if ($multiple) {
		echo '<input type="hidden" name="tabel" value="' . esc_attr($table) . '">';
	}
	foreach ($fields as $field) {
		echo '<input type="hidden" name="valjad[]" value="' . esc_attr($field) . '">';
	}
	if ($page > 1) {
		echo '<input type="hidden" name="leht" value="' . esc_attr((string) $page) . '">';
	}
}

function dublikaadid_echo_post_form($table, $multiple, $fields, $page, $confirm, $class) {
	$action = dublikaadid_results_url($table, $multiple, $fields, $page);
	$onsubmit = "return confirm('" . esc_js($confirm) . "');";
	echo '<form method="post" class="' . esc_attr($class) . '" action="' . esc_url($action) . '" onsubmit="' . esc_attr($onsubmit) . '">';
	wp_nonce_field('dublikaadid_delete');
	dublikaadid_echo_hidden_state($table, $multiple, $fields, $page);
}

function dublikaadid_render_bulk_form($table, $multiple, $fields, $duplicate_rows) {
	$confirm = 'Kustutan kõik ' . number_format_i18n($duplicate_rows) . ' leitud rida? Ühtegi koopiat ei jäeta alles.';
	dublikaadid_echo_post_form($table, $multiple, $fields, 1, $confirm, 'bulk');
	echo '<input type="hidden" name="dublikaadid_action" value="delete_all">';
	echo '<button type="submit" class="danger">Kustuta kõik leitud read (' . esc_html(number_format_i18n($duplicate_rows)) . ')</button>';
	echo '<p class="hint">See kustutab kõik koopiad, ka rühma viimase rea, kõigil lehtedel. Kui valitud väli on paljudel tühi, võib nimekiri olla peaaegu kogu tabel.</p>';
	echo '</form>';
}

function dublikaadid_render_report($table, $multiple, $fields, $id_column, $report) {
	$group_count = (int) $report['group_count'];
	$duplicate_rows = (int) $report['duplicate_rows'];
	$page = (int) $report['page'];
	$pages = (int) $report['pages'];

	echo '<p class="lead">Dublikaadirühmi <strong>' . esc_html(number_format_i18n($group_count)) . '</strong> · dubleerivaid ridu <strong>' . esc_html(number_format_i18n($duplicate_rows)) . '</strong></p>';
	echo '<p class="hint">Võrreldud väljad: ' . esc_html(implode(', ', array_map('dublikaadid_label', $fields))) . '.</p>';

	if ($group_count === 0) {
		echo '<p class="empty">Nende väljade järgi dublikaate ei ole.</p>';
		return;
	}

	if ($id_column === '') {
		echo '<p class="notice error">Tulemusi saab vaadata, aga kustutada ei saa, sest tabelil pole ühte id-veergu.</p>';
	} else {
		dublikaadid_render_bulk_form($table, $multiple, $fields, $duplicate_rows);
	}

	if ($pages > 1) {
		dublikaadid_pager($page, $pages, $table, $multiple, $fields);
	}

	foreach ($report['groups'] as $group) {
		$hash = $group['h'];
		$rows = isset($report['rows_by_hash'][$hash]) ? $report['rows_by_hash'][$hash] : array();
		dublikaadid_render_group($rows, (int) $group['c'], $table, $multiple, $fields, $id_column, $page);
	}

	if ($pages > 1) {
		dublikaadid_pager($page, $pages, $table, $multiple, $fields);
	}

	if ($id_column !== '' && $duplicate_rows > 0) {
		dublikaadid_render_bulk_form($table, $multiple, $fields, $duplicate_rows);
	}
}

function dublikaadid_row_value($row, $column) {
	if (array_key_exists($column, $row)) {
		return $row[$column];
	}
	foreach ($row as $name => $value) {
		if (dublikaadid_lower($name) === dublikaadid_lower($column)) {
			return $value;
		}
	}
	return '';
}

function dublikaadid_render_group($rows, $count, $table, $multiple, $fields, $id_column, $page) {
	$title = 'Rühm';
	if (dublikaadid_has_lower($fields, 'pealkiri')) {
		foreach ($rows as $row) {
			foreach ($row as $column => $value) {
				if (dublikaadid_lower($column) === 'pealkiri' && trim((string) $value) !== '') {
					$title = trim((string) $value);
					break 2;
				}
			}
		}
	}

	$candidates = array();
	foreach ($fields as $field) {
		if (dublikaadid_is_example_field($field)) {
			$candidates[] = $field;
		}
	}
	foreach ($rows as $row) {
		foreach ($row as $column => $value) {
			if ($id_column !== '' && $column === $id_column) {
				continue;
			}
			if (!dublikaadid_is_example_field($column) || trim((string) $value) === '') {
				continue;
			}
			$candidates[] = $column;
		}
	}
	$visible = array();
	foreach (dublikaadid_order_example($candidates) as $column) {
		$visible[$column] = true;
	}

	echo '<article class="group">';
	echo '<h2>' . esc_html($title) . '</h2>';
	echo '<p class="meta">' . esc_html(number_format_i18n($count)) . ' rida kõrvuti';
	if (count($rows) > 0 && count($rows) < $count) {
		echo '. Näitan ' . esc_html(number_format_i18n(count($rows))) . '.';
	}
	echo ' Kattuv väärtus on esile tõstetud.</p>';

	if (!$rows) {
		echo '<p>Selle rühma ridu siin ei kuvata. „Kustuta kõik leitud read” kustutab ka need.</p></article>';
		return;
	}

	dublikaadid_render_pair($rows, $visible, $table, $multiple, $fields, $id_column, $page);
	echo '</article>';
}

function dublikaadid_render_pair($rows, $visible, $table, $multiple, $fields, $id_column, $page) {
	echo '<div class="pair"><table class="compare"><thead><tr><th class="field"></th>';
	foreach ($rows as $index => $row) {
		$row_id = ($id_column !== '' && isset($row[$id_column])) ? (string) $row[$id_column] : '';
		echo '<th>';
		echo '<span class="side">' . esc_html('Rida ' . ($index + 1)) . '</span>';
		if ($row_id !== '') {
			echo '<strong>ID ' . esc_html($row_id) . '</strong>';
		}
		if ($id_column !== '' && dublikaadid_valid_id($row_id)) {
			$confirm = 'Kustutan rea ' . $row_id . '? Seda ei saa tagasi võtta.';
			dublikaadid_echo_post_form($table, $multiple, $fields, $page, $confirm, 'inline');
			echo '<input type="hidden" name="dublikaadid_action" value="delete">';
			echo '<input type="hidden" name="row_id" value="' . esc_attr($row_id) . '">';
			echo '<button type="submit" class="danger">Kustuta see</button></form>';
		}
		echo '</th>';
	}
	echo '</tr></thead><tbody>';

	foreach ($visible as $column => $unused) {
		$values = array();
		foreach ($rows as $row) {
			$values[] = trim((string) dublikaadid_row_value($row, $column));
		}
		$any = false;
		foreach ($values as $value) {
			if ($value !== '') {
				$any = true;
				break;
			}
		}
		if (!$any) {
			continue;
		}
		$counts = array_count_values($values);
		$is_match = dublikaadid_has_lower($fields, $column);
		echo '<tr>';
		echo '<th class="field">' . esc_html(dublikaadid_label($column));
		if ($is_match) {
			echo ' <span class="tag">võrdlus</span>';
		}
		echo '</th>';
		foreach ($values as $text) {
			$classes = array();
			if ($text !== '' && isset($counts[$text]) && $counts[$text] > 1) {
				$classes[] = 'overlap';
			}
			if (dublikaadid_lower($column) === 'sisu' || dublikaadid_lower($column) === 'märkused' || strlen($text) > 280) {
				$classes[] = 'long';
			}
			echo '<td' . ($classes ? ' class="' . esc_attr(implode(' ', $classes)) . '"' : '') . '>' . ($text === '' ? '—' : esc_html($text)) . '</td>';
		}
		echo '</tr>';
	}
	echo '</tbody></table></div>';
}

function dublikaadid_has_lower($fields, $column) {
	$needle = dublikaadid_lower($column);
	foreach ($fields as $field) {
		if (dublikaadid_lower($field) === $needle) {
			return true;
		}
	}
	return false;
}

function dublikaadid_pager($page, $pages, $table, $multiple, $fields) {
	echo '<nav class="pager">';
	if ($page > 1) {
		echo '<a href="' . esc_url(dublikaadid_results_url($table, $multiple, $fields, $page - 1)) . '">Eelmine</a>';
	}
	echo '<span>Leht ' . esc_html((string) $page) . ' / ' . esc_html((string) $pages) . '</span>';
	if ($page < $pages) {
		echo '<a href="' . esc_url(dublikaadid_results_url($table, $multiple, $fields, $page + 1)) . '">Järgmine</a>';
	}
	echo '</nav>';
}

function dublikaadid_layout_start($title) {
	status_header(200);
	header('Content-Type: text/html; charset=' . get_bloginfo('charset'));
	echo '<!DOCTYPE html><html lang="et"><head><meta charset="' . esc_attr(get_bloginfo('charset')) . '">';
	echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
	echo '<meta name="robots" content="noindex, nofollow">';
	echo '<title>' . esc_html($title) . '</title>';
	echo '<style>
		body { margin: 0; font: 16px/1.45 "Segoe UI", sans-serif; color: #1c1917; background: #f6f4f1; }
		main { max-width: 100%; margin: 0 auto; padding: 2rem 1.25rem 4rem; }
		h1 { font-size: 1.8rem; margin: 0 0 0.5rem; }
		h2 { font-size: 1.15rem; margin: 0 0 0.35rem; }
		.lead, .switch, .hint { color: #44403c; }
		code { font-family: Consolas, monospace; font-size: 0.92em; }
		fieldset { border: 0; margin: 0; padding: 0; }
		legend { font-weight: 650; margin-bottom: 0.6rem; }
		.fields { display: grid; grid-template-columns: repeat(auto-fill, minmax(16rem, 1fr)); gap: 0.4rem 1rem; background: #fff; border: 1px solid #e7e5e4; border-radius: 8px; padding: 0.9rem 1rem; }
		.fields label { display: flex; gap: 0.45rem; align-items: flex-start; }
		.field-actions, .pager, .row-actions { display: flex; gap: 0.8rem; align-items: center; flex-wrap: wrap; }
		button { font: inherit; cursor: pointer; border-radius: 6px; padding: 0.4rem 0.8rem; }
		button.primary { background: #9a3412; color: #fff; border: 0; }
		button.danger { background: #fff; color: #9f1239; border: 1px solid #fda4af; }
		form.bulk { margin: 1rem 0; }
		form.inline { margin: 0; }
		.notice { background: #ecfccb; border: 1px solid #65a30d; padding: 0.7rem 1rem; border-radius: 8px; }
		.notice.error { background: #fee2e2; border-color: #b91c1c; }
		article.group { background: #fff; border: 1px solid #e7e5e4; border-radius: 8px; padding: 1rem 1.1rem; margin: 0 0 0.8rem; }
		.pair { overflow-x: auto; }
		table.compare { width: max-content; min-width: 100%; border-collapse: separate; border-spacing: 0; }
		.compare th, .compare td { vertical-align: top; text-align: left; padding: 0.45rem 0.7rem; border-bottom: 1px solid #f5f5f4; overflow-wrap: anywhere; white-space: pre-wrap; background: #fff; }
		.compare thead th { border-bottom: 1px solid #e7e5e4; min-width: 16rem; max-width: 24rem; }
		.compare th.field { position: sticky; left: 0; z-index: 2; min-width: 11rem; max-width: 14rem; width: 11rem; color: #57534e; font-weight: 550; box-shadow: 1px 0 0 #e7e5e4; }
		.compare .side { display: block; font-size: 0.78rem; font-weight: 650; letter-spacing: 0.04em; text-transform: uppercase; color: #9a3412; }
		.compare thead strong { display: block; margin: 0.15rem 0 0.45rem; }
		.compare td.overlap { background: #fde68a; }
		.compare td.long { max-height: 9rem; overflow: auto; }
		.tag { font-size: 0.72rem; font-weight: 650; color: #9a3412; }
		.meta { margin: 0 0 0.8rem; color: #57534e; }
		.empty { background: #fff; border: 1px solid #e7e5e4; border-radius: 8px; padding: 1rem; }
		a { color: #9a3412; }
		@media (max-width: 700px) { .compare th.field { min-width: 8.5rem; width: 8.5rem; } .compare thead th { min-width: 14rem; } }
	</style></head><body><main>';
}

function dublikaadid_layout_end() {
	echo '</main></body></html>';
}
