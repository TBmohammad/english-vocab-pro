<?php
/**
 * Database configuration for English Vocab Pro
 *
 * Defaults to 'sqlite' for zero-config deployment on any PHP host.
 * To use MySQL instead, change DB_DRIVER to 'mysql' and fill in your credentials.
 */

define('DB_DRIVER', 'sqlite'); // 'sqlite' or 'mysql'

// SQLite database file path (created automatically)
define('SQLITE_PATH', __DIR__ . '/data/english_vocab.sqlite');

// MySQL connection settings (used when DB_DRIVER is 'mysql')
define('MYSQL_HOST', 'localhost');
define('MYSQL_DB',   'english_vocab');
define('MYSQL_USER', 'root');
define('MYSQL_PASS', '');

// Default timezone
date_default_timezone_set('Asia/Tehran');
