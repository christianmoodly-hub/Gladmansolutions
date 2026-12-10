<?php
/**
 * Runs once on the next page load, points the three main photos at the
 * uploaded images, then removes itself. Credentials come from index.php.
 */
if (!isset($sitepad) || empty($sitepad['db_name'])) {
	return;
}

@ini_set('display_errors', '0');

$gladman_done = __DIR__ . '/sitepad-data/gladman-image-swap.done';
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
	'7580825' => $base . 'second-on-a-call.jpg',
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
		if (strpos($row[0], $sitepad['db_table_prefix']) === 0) {
			$tables[] = $row[0];
		}
	}
	$list->free();
}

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
			. ' OR ' . $column_sql . " LIKE '%7580825%'"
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
