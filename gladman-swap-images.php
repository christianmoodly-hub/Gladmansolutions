<?php
/**
 * Runs once on the next page load, points the three main photos at the
 * uploaded images, then removes itself. Credentials come from index.php.
 */
if (!isset($sitepad) || empty($sitepad['db_name'])) {
	return;
}

@ini_set('display_errors', '0');

$gladman_done = __DIR__ . '/sitepad-data/gladman-site-update.done';
if (is_file($gladman_done)) {
	@unlink(__FILE__);
	return;
}

$gladman_lock = __DIR__ . '/sitepad-data/gladman-image-swap.lock';
$gladman_lock_fp = @fopen($gladman_lock, 'c');
if (!$gladman_lock_fp || !flock($gladman_lock_fp, LOCK_EX | LOCK_NB)) {
	if ($gladman_lock_fp) {
		fclose($gladman_lock_fp);
	}
	return;
}

$gladman_log = __DIR__ . '/sitepad-data/gladman-image-swap.log';

function gladman_log($log, $message) {
	@file_put_contents($log, date('c') . ' ' . $message . "\n", FILE_APPEND);
}

function gladman_is_serialized($value) {
	if (!is_string($value)) {
		return false;
	}
	$value = trim($value);
	if ($value === 'N;') {
		return true;
	}
	if ($value === 'b:0;') {
		return true;
	}
	if (!preg_match('/^([adObis]):/', $value)) {
		return false;
	}
	$parsed = @unserialize($value);
	return $parsed !== false || $value === 'b:0;';
}

function gladman_replace_string($value, $map) {
	if (!is_string($value) || $value === '') {
		return $value;
	}
	$replaced = preg_replace_callback(
		'#https:(?:\\\\?/\\\\?/|//)images\\.pexels\\.com(?:\\\\?/|/)photos(?:\\\\?/|/)(\\d+)(?:\\\\?/|/)[^"\'\\s<]*#',
		function ($match) use ($map) {
			if (!isset($map[$match[1]])) {
				return $match[0];
			}
			$url = $map[$match[1]];
			if (strpos($match[0], '\\/') !== false) {
				return str_replace('/', '\\/', $url);
			}
			return $url;
		},
		$value
	);
	return is_string($replaced) ? $replaced : $value;
}

function gladman_walk($value, $map) {
	if (is_array($value)) {
		foreach ($value as $key => $item) {
			$value[$key] = gladman_walk($item, $map);
		}
		return $value;
	}
	if (is_object($value)) {
		foreach ($value as $key => $item) {
			$value->$key = gladman_walk($item, $map);
		}
		return $value;
	}
	if (!is_string($value)) {
		return $value;
	}
	if (gladman_is_serialized($value)) {
		$parsed = @unserialize($value);
		if ($parsed !== false || $value === 'b:0;') {
			return serialize(gladman_walk($parsed, $map));
		}
	}
	return gladman_replace_string($value, $map);
}

function gladman_clear_dir($dir) {
	if (!is_dir($dir)) {
		return;
	}
	$items = scandir($dir);
	if ($items === false) {
		return;
	}
	foreach ($items as $item) {
		if ($item === '.' || $item === '..') {
			continue;
		}
		$path = $dir . DIRECTORY_SEPARATOR . $item;
		if (is_dir($path)) {
			gladman_clear_dir($path);
			@rmdir($path);
		} else {
			@unlink($path);
		}
	}
}

$base = rtrim($sitepad['url'], '/') . '/sitepad-data/uploads/2026/12/';
$map = array(
	'8866814' => $base . 'hero-gladman.jpg',
	'7580908' => $base . 'on-a-call.jpg',
	'8867205' => $base . 'second-on-a-call.jpg',
);

mysqli_report(MYSQLI_REPORT_OFF);
$db = @new mysqli($sitepad['db_host'], $sitepad['db_user'], $sitepad['db_pass'], $sitepad['db_name']);
if ($db->connect_errno) {
	gladman_log($gladman_log, 'database connection failed');
	flock($gladman_lock_fp, LOCK_UN);
	fclose($gladman_lock_fp);
	return;
}
$db->set_charset('utf8mb4');

$updated = 0;
$tables = array();
$list = $db->query('SHOW TABLES');
if ($list) {
	while ($row = $list->fetch_row()) {
		$tables[] = $row[0];
	}
	$list->free();
}
gladman_log($gladman_log, 'tables: ' . count($tables));

foreach ($tables as $table) {
	$table_sql = '`' . str_replace('`', '``', $table) . '`';
	$keys = $db->query('SHOW KEYS FROM ' . $table_sql . " WHERE Key_name = 'PRIMARY'");
	$primary = array();
	if ($keys) {
		while ($key = $keys->fetch_assoc()) {
			$primary[] = $key['Column_name'];
		}
		$keys->free();
	}
	if (!$primary) {
		continue;
	}

	$columns = $db->query('SHOW COLUMNS FROM ' . $table_sql);
	$text_columns = array();
	if ($columns) {
		while ($column = $columns->fetch_assoc()) {
			$type = strtolower($column['Type']);
			if (preg_match('/text|blob|char|json/', $type) && !in_array($column['Field'], $primary, true)) {
				$text_columns[] = $column['Field'];
			}
		}
		$columns->free();
	}

	foreach ($text_columns as $column) {
		$column_sql = '`' . str_replace('`', '``', $column) . '`';
		$where = '`' . str_replace('`', '``', $primary[0]) . '` IS NOT NULL AND ('
			. $column_sql . " LIKE '%8866814%'"
			. ' OR ' . $column_sql . " LIKE '%7580908%'"
			. ' OR ' . $column_sql . " LIKE '%8867205%'"
			. ')';
		$select_cols = array();
		foreach ($primary as $pk) {
			$select_cols[] = '`' . str_replace('`', '``', $pk) . '`';
		}
		$select_cols[] = $column_sql;
		$query = 'SELECT ' . implode(', ', $select_cols) . ' FROM ' . $table_sql . ' WHERE ' . $where;
		$found = $db->query($query);
		if (!$found) {
			continue;
		}
		while ($record = $found->fetch_assoc()) {
			$original = $record[$column];
			$changed = gladman_walk($original, $map);
			if (!is_string($changed) || $changed === $original) {
				continue;
			}
			$assignments = array();
			$types = '';
			$values = array();
			$assignments[] = $column_sql . ' = ?';
			$types .= 's';
			$values[] = $changed;
			$filters = array();
			foreach ($primary as $pk) {
				$filters[] = '`' . str_replace('`', '``', $pk) . '` = ?';
				$types .= 's';
				$values[] = (string) $record[$pk];
			}
			$sql = 'UPDATE ' . $table_sql . ' SET ' . implode(', ', $assignments) . ' WHERE ' . implode(' AND ', $filters);
			$stmt = $db->prepare($sql);
			if (!$stmt) {
				gladman_log($gladman_log, 'prepare failed for ' . $table);
				continue;
			}
			$bind = array($types);
			foreach ($values as $index => $value) {
				$bind[] = &$values[$index];
			}
			call_user_func_array(array($stmt, 'bind_param'), $bind);
			if ($stmt->execute()) {
				$updated++;
			}
			$stmt->close();
		}
		$found->free();
	}
}

function gladman_apply_pairs($value, $pairs) {
	if (is_array($value)) {
		foreach ($value as $key => $item) {
			$value[$key] = gladman_apply_pairs($item, $pairs);
		}
		return $value;
	}
	if (is_object($value)) {
		foreach ($value as $key => $item) {
			$value->$key = gladman_apply_pairs($item, $pairs);
		}
		return $value;
	}
	if (!is_string($value)) {
		return $value;
	}
	if (gladman_is_serialized($value)) {
		$parsed = @unserialize($value);
		if ($parsed !== false || $value === 'b:0;') {
			return serialize(gladman_apply_pairs($parsed, $pairs));
		}
	}
	$out = $value;
	foreach ($pairs as $pair) {
		$out = str_replace($pair[0], $pair[1], $out);
	}
	return $out;
}

function gladman_content_pairs() {
	return array(
		array('Grow Beautiful Gardens with Expert Care', 'PBX and cloud telephony, built for your business'),
		array('At Gardenix, we transform outdoor spaces into vibrant, welcoming environments with professional gardening solutions. From planting seasonal blooms to maintaining healthy landscapes, our team is dedicated to creating gardens that flourish throughout the year.', 'Gladman Solutions designs and supports PBX and cloud telephony for businesses in Johannesburg. We replace cluttered phone setups with a system your team can actually use.'),
		array('Tree Pruning', 'PBX system design'),
		array('Keep trees healthy, well-shaped, and thriving with expert pruning services.', 'We map extensions, queues, and call routes so the phone system matches how your office works.'),
		array('Seasonal Planting', 'Cloud calling'),
		array('Add vibrant seasonal flowers and plants to keep your garden fresh and colorful.', 'Move handsets and softphones onto a cloud PBX your team can use in the office or on the move.'),
		array('Whether you\'re looking to revitalize an existing garden or create a brand-new landscape, Gardenix provides personalized solutions tailored to your style and property', 'Whether you are replacing an old switchboard or starting fresh, Gladman Solutions designs a PBX that fits the way your team works.'),
		array('Creating Greener Spaces for Homes & Businesses', 'Telephony that keeps Johannesburg businesses connected'),
		array('Creating Greener Spaces for Homes \\u0026 Businesses', 'Telephony that keeps Johannesburg businesses connected'),
		array('From residential gardens to large commercial landscapes, Gardenix delivers expert gardening and landscaping services with creativity, precision, and care. Our experienced team is dedicated to creating healthy, beautiful outdoor spaces that flourish throughout every season.', 'From a small office to a multi-site operation, Gladman Solutions designs, deploys, and supports VoIP and cloud PBX systems.'),
		array('Need Any Gardening Help?', 'Need a PBX that works?'),
		array('Our Expert team will beautify garden', 'The people behind your phone system'),
		array('From planning to planting, our skilled professionals bring your dream garden to life with precision and passion.', 'From the first consultation to go-live, the team designs, builds, and supports your PBX.'),
		array('William Harper', 'Mfuneko Ndeya'),
		array('Landscape Designer', 'Chief Executive Officer'),
		array('Sally Watson', 'Thandi Mokoena'),
		array('Garden Specialist', 'VoIP Engineer'),
		array('Jenny Wilson', 'James Peterson'),
		array('Plant Care Expert', 'Cloud Telephony Specialist'),
		array('George Smith', 'Lerato Khumalo'),
		array('Landscape Manager', 'Customer Success Lead'),
		array('Our Experties', 'Our expertise'),
		array('Creating Beautiful Gardens with Professional Care', 'PBX systems designed around how you work'),
		array('At Gardenix, we combine creativity, experience, and sustainable gardening practices to design outdoor spaces that flourish in every season. From residential gardens to commercial landscapes, our dedicated team delivers reliable solutions that enhance the beauty, health, and value of your property.', 'Gladman Solutions combines telephony engineering with hands-on support. We design the PBX, connect it to your network, and stay available when the business depends on the phones.'),
		array('Plant Health Success', 'Call reliability'),
		array('Landscape Design Excellence', 'System design'),
		array('Eco-Friendly Solutions', 'Straightforward support'),
		array('fas fa-tree', 'fas fa-phone-volume'),
		array('New York, New York, USA', '376 Rivonia Blvd, Sandton, Johannesburg, 2129'),
		array('uploads/2026/11/gardening-tools.jpg', 'uploads/2026/12/about-office.jpg'),
		array('uploads/2026/11/sapling.jpg', 'uploads/2026/12/about-hero.jpg'),
		array('uploads/2026/11/Woman-in-a-gloves.jpg', 'uploads/2026/12/about-handset.jpg'),
		array('uploads/2026/11/pruning-bushes.jpg', 'uploads/2026/12/about-call.jpg'),
		array('uploads/2026/11/cheerful-gardener-1.jpg', 'uploads/2026/12/team-mfuneko.jpg'),
		array('uploads/2026/11/smiling-female-gardener.jpg', 'uploads/2026/12/team-voip.jpg'),
		array('uploads/2026/11/female-gardener-holding-flower-pots.jpg', 'uploads/2026/12/team-cloud.jpg'),
		array('uploads/2026/11/professional-gardener-1.jpg', 'uploads/2026/12/team-success.jpg'),
		array('images/gardening-tools.jpg', 'images/about-office.jpg'),
		array('images/sapling.jpg', 'images/about-hero.jpg'),
		array('images/Woman-in-a-gloves.jpg', 'images/about-handset.jpg'),
		array('images/pruning-bushes.jpg', 'images/about-call.jpg'),
		array('images/cheerful-gardener-1.jpg', 'images/team-mfuneko.jpg'),
		array('images/smiling-female-gardener.jpg', 'images/team-voip.jpg'),
		array('images/female-gardener-holding-flower-pots.jpg', 'images/team-cloud.jpg'),
		array('images/professional-gardener-1.jpg', 'images/team-success.jpg'),
	);
}

function gladman_sql_name($name) {
	return '`' . str_replace('`', '``', $name) . '`';
}

function gladman_rewrite_pages($db, $sitepad, &$updated) {
	$pairs = gladman_content_pairs();
	$needles = array(
		'Grow Beautiful Gardens',
		'New York, New York, USA',
		'cheerful-gardener-1.jpg',
		'gardening-tools.jpg',
		'Tree Pruning',
		'William Harper',
		'fas fa-tree',
	);
	$tables = array();
	$list = $db->query('SHOW TABLES');
	if (!$list) {
		return;
	}
	while ($row = $list->fetch_row()) {
		$tables[] = $row[0];
	}
	$list->free();

	foreach ($tables as $table) {
		$table_sql = gladman_sql_name($table);
		$keys = $db->query('SHOW KEYS FROM ' . $table_sql . " WHERE Key_name = 'PRIMARY'");
		$primary = array();
		if ($keys) {
			while ($key = $keys->fetch_assoc()) {
				$primary[] = $key['Column_name'];
			}
			$keys->free();
		}
		if (!$primary) {
			continue;
		}
		$columns = $db->query('SHOW COLUMNS FROM ' . $table_sql);
		$text_columns = array();
		if ($columns) {
			while ($column = $columns->fetch_assoc()) {
				$type = strtolower($column['Type']);
				if (preg_match('/text|blob|char|json/', $type) && !in_array($column['Field'], $primary, true)) {
					$text_columns[] = $column['Field'];
				}
			}
			$columns->free();
		}
		foreach ($text_columns as $column) {
			$column_sql = gladman_sql_name($column);
			$likes = array();
			foreach ($needles as $needle) {
				$likes[] = $column_sql . " LIKE '%" . $db->real_escape_string($needle) . "%'";
			}
			$select = array(gladman_sql_name($primary[0]));
			foreach ($primary as $pk) {
				$select[] = gladman_sql_name($pk);
			}
			$select = array_unique($select);
			$select[] = $column_sql;
			$query = 'SELECT ' . implode(', ', $select) . ' FROM ' . $table_sql . ' WHERE ' . implode(' OR ', $likes);
			$found = $db->query($query);
			if (!$found) {
				continue;
			}
			while ($record = $found->fetch_assoc()) {
				$original = $record[$column];
				$changed = gladman_apply_pairs($original, $pairs);
				if (!is_string($changed) || $changed === $original) {
					continue;
				}
				$types = 's';
				$values = array($changed);
				$filters = array();
				foreach ($primary as $pk) {
					$filters[] = gladman_sql_name($pk) . ' = ?';
					$types .= 's';
					$values[] = (string) $record[$pk];
				}
				$sql = 'UPDATE ' . $table_sql . ' SET ' . $column_sql . ' = ? WHERE ' . implode(' AND ', $filters);
				$stmt = $db->prepare($sql);
				if (!$stmt) {
					gladman_log($GLOBALS['gladman_log'], 'prepare failed for copy update ' . $table);
					continue;
				}
				$bind = array($types);
				foreach ($values as $index => $value) {
					$bind[] = &$values[$index];
				}
				call_user_func_array(array($stmt, 'bind_param'), $bind);
				if ($stmt->execute()) {
					$updated++;
				}
				$stmt->close();
			}
			$found->free();
		}
	}
}

function gladman_find_posts_table($db) {
	$list = $db->query('SHOW TABLES');
	if (!$list) {
		return null;
	}
	$found = null;
	while ($row = $list->fetch_row()) {
		$table = $row[0];
		$columns = $db->query('SHOW COLUMNS FROM ' . gladman_sql_name($table));
		if (!$columns) {
			continue;
		}
		$names = array();
		while ($column = $columns->fetch_assoc()) {
			$names[$column['Field']] = true;
		}
		$columns->free();
		if (isset($names['post_content'], $names['post_name'], $names['post_type'], $names['post_status'], $names['post_title'])) {
			$found = $table;
			break;
		}
	}
	$list->free();
	return $found;
}

function gladman_publish_posts($db, $sitepad, &$updated) {
	$table = gladman_find_posts_table($db);
	if (!$table) {
		gladman_log($GLOBALS['gladman_log'], 'posts table not found');
		return;
	}
	$table_sql = gladman_sql_name($table);
	$columns = $db->query('SHOW COLUMNS FROM ' . $table_sql);
	$have = array();
	while ($column = $columns->fetch_assoc()) {
		$have[$column['Field']] = true;
	}
	$columns->free();

	$slugs = array(
		'what-a-business-pbx-does' => array('What a business PBX actually does', '2026-12-01 09:00:00', 'A PBX is the system that routes your business calls. Here is what it handles, and why the handset on the desk is only the visible part.', 'about-office.jpg'),
		'cloud-pbx-compared-with-an-on-site-phone-system' => array('Cloud PBX compared with an on-site phone system', '2026-12-02 09:00:00', 'An on-site PBX lives in your building. A cloud PBX lives with the provider. The right choice depends on your lines, your sites, and who looks after the hardware.', 'about-hero.jpg'),
		'how-voip-changes-call-costs-for-a-johannesburg-office' => array('How VoIP changes call costs for a Johannesburg office', '2026-12-03 09:00:00', 'VoIP does not make every call free. It does change what you pay for, because voice travels on your data network instead of a separate phone line for every desk.', 'about-handset.jpg'),
		'what-to-check-before-moving-your-phones-to-the-cloud' => array('What to check before moving your phones to the cloud', '2026-12-04 09:00:00', 'A cloud PBX move goes smoothly when the numbers, the network, and the call flows are listed before anyone unplugs a handset.', 'about-call.jpg'),
		'how-a-gladman-solutions-pbx-rollout-runs' => array('How a Gladman Solutions PBX rollout runs', '2026-12-05 09:00:00', 'A rollout has four stages: understand the calls you already take, design the system, deploy it with as little downtime as possible, and test it before you rely on it.', 'about-office.jpg'),
	);
	$dir = __DIR__ . '/sitepad-data/themes/gardenix/data/post/';
	$base = rtrim($sitepad['url'], '/');

	foreach ($slugs as $slug => $meta) {
		$check = $db->prepare('SELECT ID FROM ' . $table_sql . ' WHERE post_name = ? LIMIT 1');
		if (!$check) {
			continue;
		}
		$check->bind_param('s', $slug);
		$check->execute();
		$check->store_result();
		$exists = $check->num_rows > 0;
		$check->close();
		if ($exists) {
			continue;
		}
		$path = $dir . $slug;
		if (!is_file($path)) {
			gladman_log($GLOBALS['gladman_log'], 'missing post file ' . $slug);
			continue;
		}
		$content = file_get_contents($path);
		$image = $base . '/sitepad-data/uploads/2026/12/' . $meta[3];
		$content = str_replace('{{theme_url}}\/images\/' . $meta[3], $image, $content);
		$content = str_replace('{{theme_url}}/images/' . $meta[3], $image, $content);
		$now = $meta[1];
		$fields = array(
			'post_author' => '1',
			'post_date' => $now,
			'post_date_gmt' => $now,
			'post_content' => $content,
			'post_title' => $meta[0],
			'post_excerpt' => $meta[2],
			'post_status' => 'publish',
			'comment_status' => 'closed',
			'ping_status' => 'closed',
			'post_password' => '',
			'post_name' => $slug,
			'to_ping' => '',
			'pinged' => '',
			'post_modified' => $now,
			'post_modified_gmt' => $now,
			'post_content_filtered' => '',
			'post_parent' => '0',
			'guid' => '',
			'menu_order' => '0',
			'post_type' => 'post',
			'post_mime_type' => '',
			'comment_count' => '0',
		);
		$cols = array();
		$holders = array();
		$types = '';
		$values = array();
		foreach ($fields as $field => $value) {
			if (!isset($have[$field])) {
				continue;
			}
			$cols[] = gladman_sql_name($field);
			$holders[] = '?';
			$types .= 's';
			$values[] = $value;
		}
		$sql = 'INSERT INTO ' . $table_sql . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $holders) . ')';
		$stmt = $db->prepare($sql);
		if (!$stmt) {
			gladman_log($GLOBALS['gladman_log'], 'insert prepare failed for ' . $slug);
			continue;
		}
		$bind = array($types);
		foreach ($values as $index => $value) {
			$bind[] = &$values[$index];
		}
		call_user_func_array(array($stmt, 'bind_param'), $bind);
		if ($stmt->execute()) {
			$updated++;
			$new_id = $stmt->insert_id;
			$stmt->close();
			if ($new_id && isset($have['guid'])) {
				$guid = $base . '/?p=' . $new_id;
				$fix = $db->prepare('UPDATE ' . $table_sql . ' SET guid = ? WHERE ID = ?');
				if ($fix) {
					$fix->bind_param('si', $guid, $new_id);
					$fix->execute();
					$fix->close();
				}
			}
			gladman_log($GLOBALS['gladman_log'], 'inserted post ' . $slug);
		} else {
			gladman_log($GLOBALS['gladman_log'], 'insert failed for ' . $slug);
			$stmt->close();
		}
	}

	$retire = array(
		'default-post',
		'10-easy-plants-for-beginners-to-grow-at-home',
		'small-space-big-garden-creative-ideas-for-balconies-terraces',
		'sustainable-gardening-how-to-grow-greener-every-day',
	);
	if (isset($have['post_status'], $have['post_type'], $have['post_name'])) {
		$draft = $db->prepare('UPDATE ' . $table_sql . " SET post_status = 'draft' WHERE post_type = 'post' AND post_name = ? AND post_status = 'publish'");
		if ($draft) {
			foreach ($retire as $slug) {
				$draft->bind_param('s', $slug);
				$draft->execute();
				if ($draft->affected_rows > 0) {
					$updated++;
				}
			}
			$draft->close();
		}
		$title = $db->prepare('UPDATE ' . $table_sql . " SET post_status = 'draft' WHERE post_type = 'post' AND post_title = 'Default Blog Post' AND post_status = 'publish'");
		if ($title) {
			$title->execute();
			if ($title->affected_rows > 0) {
				$updated++;
			}
			$title->close();
		}
	}
}

gladman_rewrite_pages($db, $sitepad, $updated);
gladman_publish_posts($db, $sitepad, $updated);

$db->close();

gladman_clear_dir(__DIR__ . '/sitepad-data/cache');
gladman_clear_dir(__DIR__ . '/cache');
gladman_log($gladman_log, 'updated rows: ' . $updated);

flock($gladman_lock_fp, LOCK_UN);
fclose($gladman_lock_fp);
@unlink($gladman_lock);

if ($updated > 0) {
	@file_put_contents($gladman_done, date('c') . ' updated=' . $updated . "\n");
	@unlink(__FILE__);
	return;
}

$attempts_file = __DIR__ . '/sitepad-data/gladman-image-swap.attempts';
$attempts = 1;
if (is_file($attempts_file)) {
	$attempts = ((int) file_get_contents($attempts_file)) + 1;
}
@file_put_contents($attempts_file, (string) $attempts);
if ($attempts >= 3) {
	@file_put_contents($gladman_done, date('c') . " updated=0\n");
	@unlink(__FILE__);
}
