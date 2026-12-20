<?php
/**
 * تنظیمات دیتابیس پلتفرم آموزش واژگان انگلیسی (English Vocab Pro)
 * 
 * به صورت پیش‌فرض روی 'sqlite' تنظیم شده است تا بدون هیچ تنظیماتی روی هر هاست PHP
 * بلافاصله پس از آپلود کار کند. اگر تمایل به استفاده از MySQL هاست دارید،
 * مقدار DB_DRIVER را به 'mysql' تغییر داده و مشخصات دیتابیس را وارد کنید.
 */

define('DB_DRIVER', 'sqlite'); // 'sqlite' یا 'mysql'

// مسیر فایل دیتابیس در حالت SQLite (خودکار ساخته می‌شود)
define('SQLITE_PATH', __DIR__ . '/data/english_vocab.sqlite');

// تنظیمات در صورت انتخاب MySQL هاست
define('MYSQL_HOST', 'localhost');
define('MYSQL_DB',   'english_vocab');
define('MYSQL_USER', 'root');
define('MYSQL_PASS', '');

// تنظیم منطقه زمانی
date_default_timezone_set('Asia/Tehran');
