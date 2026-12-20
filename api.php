<?php
/**
 * English Vocab Pro - Backend REST API
 * پشتیبانی از ثبت‌نام، ورود، الگوریتم مرور هوشمند (Spaced Repetition)، آزمون و تاریخچه کامل
 */

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/config.php';

function jsonResponse($data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function getTodayDate(): string {
    $offset = isset($_SESSION['day_offset']) ? (int)$_SESSION['day_offset'] : 0;
    return date('Y-m-d', strtotime(($offset >= 0 ? "+{$offset}" : "{$offset}") . " days"));
}

function getNowDateTime(): string {
    $offset = isset($_SESSION['day_offset']) ? (int)$_SESSION['day_offset'] : 0;
    return date('Y-m-d H:i:s', strtotime(($offset >= 0 ? "+{$offset}" : "{$offset}") . " days"));
}

function getDB(): PDO {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    try {
        if (DB_DRIVER === 'mysql') {
            $dsn = 'mysql:host=' . MYSQL_HOST . ';dbname=' . MYSQL_DB . ';charset=utf8mb4';
            $pdo = new PDO($dsn, MYSQL_USER, MYSQL_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        } else {
            $dir = dirname(SQLITE_PATH);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            $pdo = new PDO('sqlite:' . SQLITE_PATH, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $pdo->exec('PRAGMA foreign_keys = ON;');
            $pdo->exec('PRAGMA journal_mode = WAL;');
            $pdo->exec('PRAGMA busy_timeout = 5000;');
            $pdo->exec('PRAGMA synchronous = NORMAL;');
            $pdo->exec('PRAGMA temp_store = MEMORY;');
        }
    } catch (Throwable $e) {
        jsonResponse([
            'ok' => false,
            'error' => 'Database connection failed: ' . $e->getMessage()
        ], 500);
    }

    initSchemaAndSeed($pdo);
    return $pdo;
}

function ensureIndex(PDO $pdo, string $name, string $table, string $columns, bool $isMysql): void {
    try {
        if ($isMysql) {
            $pdo->exec("CREATE INDEX {$name} ON {$table} ({$columns})");
        } else {
            $pdo->exec("CREATE INDEX IF NOT EXISTS {$name} ON {$table} ({$columns})");
        }
    } catch (Throwable $e) {
        // Ignore if index already exists
    }
}

function initSchemaAndSeed(PDO $pdo): void {
    $targetSchemaVersion = '4';

    // Fast path: 1 primary-key lookup instead of running DDL + COUNT(*) scans on every request
    try {
        $stmtVer = $pdo->prepare("SELECT v FROM app_meta WHERE k = 'schema_version'");
        $stmtVer->execute();
        if ($stmtVer->fetchColumn() === $targetSchemaVersion) {
            return;
        }
    } catch (Throwable $e) {
        // app_meta does not exist yet; proceed with schema setup & migration
    }

    $isMysql = (DB_DRIVER === 'mysql');
    $autoInc = $isMysql ? 'INT PRIMARY KEY AUTO_INCREMENT' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $textType = $isMysql ? 'VARCHAR(191)' : 'TEXT';
    $metaKeyType = $isMysql ? 'VARCHAR(64)' : 'TEXT';

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS app_meta (
            k {$metaKeyType} PRIMARY KEY,
            v TEXT NOT NULL
        );
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id {$autoInc},
            username {$textType} NOT NULL UNIQUE,
            display_name {$textType} NOT NULL,
            password_hash TEXT NOT NULL,
            daily_goal INT DEFAULT 15,
            xp INT DEFAULT 0,
            streak_days INT DEFAULT 0,
            last_study_date {$textType} DEFAULT NULL,
            created_at {$textType} NOT NULL
        );
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS books (
            id {$autoInc},
            owner_user_id INT DEFAULT 0,
            slug {$textType} NOT NULL,
            title {$textType} NOT NULL,
            author {$textType} DEFAULT '',
            level {$textType} DEFAULT '',
            total_units INT DEFAULT 20,
            color {$textType} DEFAULT '#3b82f6',
            description TEXT,
            UNIQUE(owner_user_id, slug)
        );
    ");
    try {
        $pdo->query("SELECT owner_user_id FROM books LIMIT 1");
    } catch (Throwable $e) {
        try {
            $pdo->exec("ALTER TABLE books ADD COLUMN owner_user_id INT DEFAULT 0");
        } catch (Throwable $e2) {}
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS units (
            id {$autoInc},
            book_id INT NOT NULL,
            unit_number INT NOT NULL,
            title {$textType} NOT NULL,
            title_fa {$textType} DEFAULT '',
            skill {$textType} DEFAULT '',
            UNIQUE(book_id, unit_number)
        );
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS words (
            id {$autoInc},
            book_id INT NOT NULL,
            unit_id INT NOT NULL,
            owner_user_id INT DEFAULT 0,
            word {$textType} NOT NULL,
            part_of_speech {$textType} DEFAULT '',
            fa_meaning TEXT NOT NULL,
            en_definition TEXT NOT NULL,
            fa_definition TEXT,
            examples TEXT,
            collocations TEXT,
            UNIQUE(unit_id, owner_user_id, word)
        );
    ");

    // Migrate existing SQLite/MySQL installations seamlessly if owner_user_id or fa_definition column is missing
    try {
        $pdo->query("SELECT owner_user_id FROM words LIMIT 1");
    } catch (Throwable $e) {
        try {
            $pdo->exec("ALTER TABLE words ADD COLUMN owner_user_id INT DEFAULT 0");
        } catch (Throwable $e2) {}
    }
    try {
        $pdo->query("SELECT fa_definition FROM words LIMIT 1");
    } catch (Throwable $e) {
        try {
            $pdo->exec("ALTER TABLE words ADD COLUMN fa_definition TEXT");
        } catch (Throwable $e2) {}
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS user_progress (
            id {$autoInc},
            user_id INT NOT NULL,
            word_id INT NOT NULL,
            box_level INT DEFAULT 0,
            ease_factor REAL DEFAULT 2.5,
            interval_days INT DEFAULT 0,
            repetitions INT DEFAULT 0,
            correct_count INT DEFAULT 0,
            wrong_count INT DEFAULT 0,
            next_review_date {$textType} DEFAULT NULL,
            last_reviewed_at {$textType} DEFAULT NULL,
            is_bookmarked INT DEFAULT 0,
            user_note TEXT,
            UNIQUE(user_id, word_id)
        );
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS study_history (
            id {$autoInc},
            user_id INT NOT NULL,
            word_id INT NOT NULL,
            study_mode {$textType} NOT NULL,
            rating {$textType} NOT NULL,
            is_correct INT DEFAULT 1,
            next_interval INT DEFAULT 1,
            xp_earned INT DEFAULT 5,
            study_date {$textType} NOT NULL,
            created_at {$textType} NOT NULL
        );
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS study_tips (
            id {$autoInc},
            owner_user_id INT DEFAULT 0,
            book_slug {$textType} NOT NULL,
            unit_number INT NOT NULL,
            category {$textType} NOT NULL,
            title {$textType} NOT NULL,
            content TEXT NOT NULL,
            UNIQUE(owner_user_id, book_slug, unit_number, title)
        );
    ");
    try {
        $pdo->query("SELECT owner_user_id FROM study_tips LIMIT 1");
    } catch (Throwable $e) {
        try {
            $pdo->exec("ALTER TABLE study_tips ADD COLUMN owner_user_id INT DEFAULT 0");
        } catch (Throwable $e2) {}
    }

    // Normalize any legacy NULL owner_user_id values to 0 so index seeks work reliably
    try { $pdo->exec("UPDATE books SET owner_user_id = 0 WHERE owner_user_id IS NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("UPDATE words SET owner_user_id = 0 WHERE owner_user_id IS NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("UPDATE study_tips SET owner_user_id = 0 WHERE owner_user_id IS NULL"); } catch (Throwable $e) {}

    // Composite indexes for high-scale multi-user performance (O(log N) lookups)
    ensureIndex($pdo, 'idx_books_owner', 'books', 'owner_user_id, id', $isMysql);
    ensureIndex($pdo, 'idx_units_book', 'units', 'book_id, unit_number', $isMysql);
    ensureIndex($pdo, 'idx_words_owner_id', 'words', 'owner_user_id, id', $isMysql);
    ensureIndex($pdo, 'idx_words_book_owner', 'words', 'book_id, owner_user_id', $isMysql);
    ensureIndex($pdo, 'idx_words_unit_owner', 'words', 'unit_id, owner_user_id', $isMysql);
    ensureIndex($pdo, 'idx_up_user_review', 'user_progress', 'user_id, next_review_date', $isMysql);
    ensureIndex($pdo, 'idx_up_user_box', 'user_progress', 'user_id, box_level', $isMysql);
    ensureIndex($pdo, 'idx_up_word', 'user_progress', 'word_id', $isMysql);
    ensureIndex($pdo, 'idx_sh_user_date', 'study_history', 'user_id, study_date', $isMysql);
    ensureIndex($pdo, 'idx_sh_word', 'study_history', 'word_id', $isMysql);
    ensureIndex($pdo, 'idx_tips_owner_book', 'study_tips', 'owner_user_id, book_slug, unit_number', $isMysql);

    $markSchemaReady = function () use ($pdo, $targetSchemaVersion, $isMysql): void {
        try {
            if ($isMysql) {
                $stmt = $pdo->prepare("INSERT INTO app_meta (k, v) VALUES ('schema_version', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)");
                $stmt->execute([$targetSchemaVersion]);
            } else {
                $stmt = $pdo->prepare("INSERT OR REPLACE INTO app_meta (k, v) VALUES ('schema_version', ?)");
                $stmt->execute([$targetSchemaVersion]);
            }
        } catch (Throwable $e) {}
    };

    // همگام‌سازی خودکار کلمات از فایل seed_words.json بدون پاک شدن اطلاعات کاربران
    $seedFile = __DIR__ . '/data/seed_words.json';
    if (!file_exists($seedFile)) {
        $markSchemaReady();
        return;
    }

    $seedData = json_decode(file_get_contents($seedFile), true);
    if (!$seedData || empty($seedData['books'])) {
        $markSchemaReady();
        return;
    }

    $seedWordsCount = isset($seedData['words']) && is_array($seedData['words']) ? count($seedData['words']) : 0;
    $seedTipsCount = isset($seedData['tips']) && is_array($seedData['tips']) ? count($seedData['tips']) : 0;
    $seedUnitsCount = isset($seedData['units']) && is_array($seedData['units']) ? count($seedData['units']) : 0;
    $currentGlobalWords = (int)$pdo->query("SELECT COUNT(*) FROM words WHERE owner_user_id = 0")->fetchColumn();
    $missingFaCount = (int)$pdo->query("SELECT COUNT(*) FROM words WHERE owner_user_id = 0 AND (fa_meaning IS NULL OR fa_meaning = '' OR fa_definition IS NULL OR fa_definition = '')")->fetchColumn();
    $currentBooksCount = (int)$pdo->query("SELECT COUNT(*) FROM books WHERE owner_user_id = 0")->fetchColumn();
    $currentUnitsCount = (int)$pdo->query("SELECT COUNT(*) FROM units u JOIN books b ON b.id = u.book_id WHERE b.owner_user_id = 0")->fetchColumn();
    $currentTipsCount = (int)$pdo->query("SELECT COUNT(*) FROM study_tips WHERE owner_user_id = 0")->fetchColumn();
    if ($currentGlobalWords >= $seedWordsCount && $missingFaCount === 0 && $currentBooksCount >= count($seedData['books']) && $currentUnitsCount >= $seedUnitsCount && $currentTipsCount >= $seedTipsCount) {
        $markSchemaReady();
        return;
    }

    $pdo->beginTransaction();
    try {
        $bookMap = [];
        $stmtFindBook = $pdo->prepare("SELECT id FROM books WHERE slug = ? AND owner_user_id = 0");
        $stmtInsBook = $pdo->prepare("INSERT INTO books (owner_user_id, slug, title, author, level, total_units, color, description) VALUES (0, ?, ?, ?, ?, ?, ?, ?)");
        $stmtUpdBook = $pdo->prepare("UPDATE books SET title = ?, author = ?, level = ?, total_units = ?, color = ?, description = ? WHERE id = ?");

        foreach ($seedData['books'] as $b) {
            $stmtFindBook->execute([$b['slug']]);
            $bId = $stmtFindBook->fetchColumn();
            if (!$bId) {
                $stmtInsBook->execute([
                    $b['slug'],
                    $b['title'],
                    $b['author'] ?? '',
                    $b['level'] ?? '',
                    (int)($b['total_units'] ?? 20),
                    $b['color'] ?? '#3b82f6',
                    $b['description'] ?? ''
                ]);
                $bId = $pdo->lastInsertId();
            } else {
                $stmtUpdBook->execute([
                    $b['title'],
                    $b['author'] ?? '',
                    $b['level'] ?? '',
                    (int)($b['total_units'] ?? 20),
                    $b['color'] ?? '#3b82f6',
                    $b['description'] ?? '',
                    (int)$bId
                ]);
            }
            $bookMap[$b['slug']] = (int)$bId;
        }

        $unitMap = [];
        $stmtFindUnit = $pdo->prepare("SELECT id FROM units WHERE book_id = ? AND unit_number = ?");
        $stmtInsUnit = $pdo->prepare("INSERT INTO units (book_id, unit_number, title, title_fa, skill) VALUES (?, ?, ?, ?, ?)");

        foreach ($seedData['units'] ?? [] as $u) {
            $bId = $bookMap[$u['book_slug']] ?? null;
            if (!$bId) continue;
            $stmtFindUnit->execute([$bId, (int)$u['unit_number']]);
            $uId = $stmtFindUnit->fetchColumn();
            if (!$uId) {
                $stmtInsUnit->execute([
                    $bId,
                    (int)$u['unit_number'],
                    $u['title'],
                    $u['title_fa'] ?? '',
                    $u['skill'] ?? ''
                ]);
                $uId = $pdo->lastInsertId();
            }
            $unitMap[$u['book_slug'] . '_' . (int)$u['unit_number']] = (int)$uId;
        }

        $stmtFindWord = $pdo->prepare("SELECT id, fa_meaning, fa_definition FROM words WHERE unit_id = ? AND owner_user_id = 0 AND word = ?");
        $stmtInsWord = $pdo->prepare("INSERT INTO words (book_id, unit_id, owner_user_id, word, part_of_speech, fa_meaning, en_definition, fa_definition, examples, collocations) VALUES (?, ?, 0, ?, ?, ?, ?, ?, ?, ?)");
        $stmtUpdFa = $pdo->prepare("UPDATE words SET fa_meaning = ?, fa_definition = ? WHERE id = ?");

        foreach ($seedData['words'] ?? [] as $w) {
            $bId = $bookMap[$w['book_slug']] ?? null;
            $uId = $unitMap[$w['book_slug'] . '_' . (int)$w['unit_number']] ?? null;
            if (!$bId || !$uId) continue;

            $stmtFindWord->execute([$uId, $w['word']]);
            $existing = $stmtFindWord->fetch();
            if (!$existing) {
                $stmtInsWord->execute([
                    $bId,
                    $uId,
                    $w['word'],
                    $w['part_of_speech'] ?? '',
                    $w['fa_meaning'] ?? '',
                    $w['en_definition'],
                    $w['fa_definition'] ?? '',
                    $w['examples'] ?? '',
                    $w['collocations'] ?? ''
                ]);
            } elseif (empty($existing['fa_meaning']) || empty($existing['fa_definition'])) {
                $stmtUpdFa->execute([
                    $w['fa_meaning'] ?? '',
                    $w['fa_definition'] ?? '',
                    (int)$existing['id']
                ]);
            }
        }
        if (!empty($seedData['tips']) && is_array($seedData['tips'])) {
            $stmtFindTip = $pdo->prepare("SELECT id FROM study_tips WHERE owner_user_id = 0 AND book_slug = ? AND unit_number = ? AND title = ?");
            $stmtInsTip = $pdo->prepare("INSERT INTO study_tips (owner_user_id, book_slug, unit_number, category, title, content) VALUES (0, ?, ?, ?, ?, ?)");
            foreach ($seedData['tips'] as $t) {
                $stmtFindTip->execute([$t['book_slug'], (int)$t['unit_number'], $t['title']]);
                if (!$stmtFindTip->fetchColumn()) {
                    $stmtInsTip->execute([
                        $t['book_slug'],
                        (int)$t['unit_number'],
                        $t['category'] ?? 'Exam Tip',
                        $t['title'],
                        $t['content']
                    ]);
                }
            }
        }
        $pdo->commit();
        $markSchemaReady();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}

function getInput(): array {
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true);
    if (is_array($json)) {
        return $json;
    }
    return $_POST;
}

function requireAuth(PDO $pdo): array {
    if (empty($_SESSION['user_id'])) {
        jsonResponse(['ok' => false, 'auth_required' => true, 'error' => 'Please sign in to continue.'], 401);
    }
    $stmt = $pdo->prepare("SELECT id, username, display_name, daily_goal, xp, streak_days, last_study_date, created_at FROM users WHERE id = ?");
    $stmt->execute([(int)$_SESSION['user_id']]);
    $user = $stmt->fetch();
    if (!$user) {
        session_destroy();
        jsonResponse(['ok' => false, 'auth_required' => true, 'error' => 'User account not found.'], 401);
    }
    return $user;
}

/**
 * محاسبه زمان مرور بعدی بر اساس میزان یادگیری کاربر (الگوریتم هوشمند ترکیبی SM-2 و لایتنر)
 * - اگر کاربر یاد نگرفته باشد (again / hard): فردا (۱ روز بعد) دوباره پرسیده می‌شود.
 * - اگر یاد گرفته باشد (good): فردا پرسیده نمی‌شود و با فاصله هوشمند (۳ -> ۷ -> ۱۴ -> ۳۰ روز) مرور می‌شود.
 * - اگر کاملاً مسلط باشد (easy): جهش سریع‌تر به بازه‌های طولانی‌تر (۷ -> ۱۵ -> ۳۵ روز).
 */
function calculateNextSchedule(array $current, string $rating, string $today): array {
    $box = (int)($current['box_level'] ?? 0);
    $ease = (float)($current['ease_factor'] ?? 2.5);
    $interval = (int)($current['interval_days'] ?? 0);
    $reps = (int)($current['repetitions'] ?? 0);
    $correct = (int)($current['correct_count'] ?? 0);
    $wrong = (int)($current['wrong_count'] ?? 0);

    $isCorrect = 1;
    $xp = 5;

    switch ($rating) {
        case 'again': // بلد نبودم -> پرسش مجدد فردا
            $box = 1;
            $reps = 0;
            $interval = 1;
            $ease = max(1.3, $ease - 0.2);
            $wrong++;
            $isCorrect = 0;
            $xp = 3;
            break;

        case 'hard': // سخت بود -> برای تثبیت، فردا دوباره پرسیده شود
            $box = max(1, min(2, $box == 0 ? 1 : $box));
            $reps = max(1, $reps);
            $interval = 1;
            $ease = max(1.3, $ease - 0.15);
            $correct++;
            $xp = 7;
            break;

        case 'good': // یاد گرفتم -> فردا نپرس! برو سراغ بازه‌های استاندارد حافظه بلندمدت
            $reps++;
            $box = min(5, $box + 1);
            if ($box <= 1) {
                $box = 2; // چون یاد گرفته مستقیم وارد جعبه ۲ (مرور ۳ روزه) می‌شود
            }
            if ($reps === 1) {
                $interval = 3;
            } elseif ($reps === 2) {
                $interval = 7;
            } elseif ($reps === 3) {
                $interval = 14;
            } else {
                $interval = max(15, (int)round($interval * $ease));
            }
            $correct++;
            $xp = 12;
            break;

        case 'easy': // کاملاً مسلطم -> جهش بلندمدت
            $reps += 2;
            $box = min(5, max(3, $box + 2));
            $ease = min(3.0, $ease + 0.15);
            if ($interval < 7) {
                $interval = 7;
            } elseif ($interval < 15) {
                $interval = 16;
            } else {
                $interval = (int)round($interval * $ease * 1.2);
            }
            $correct++;
            $xp = 15;
            break;
    }

    $interval = min(120, max(1, $interval));
    $nextDate = date('Y-m-d', strtotime($today . " +{$interval} days"));

    return [
        'box_level' => $box,
        'ease_factor' => round($ease, 2),
        'interval_days' => $interval,
        'repetitions' => $reps,
        'correct_count' => $correct,
        'wrong_count' => $wrong,
        'next_review_date' => $nextDate,
        'is_correct' => $isCorrect,
        'xp_earned' => $xp
    ];
}

function slugifyBookTitle(string $title): string {
    $slug = strtolower(trim($title));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
    $slug = trim($slug, '-');
    if ($slug === '') {
        $slug = 'book-' . substr(md5($title . microtime(true)), 0, 6);
    }
    if ($slug === 'custom') {
        $slug = 'custom-book';
    }
    return substr($slug, 0, 80);
}

function parseUploadedBookFile(string $rawContent, string $ext, array $meta): array {
    // Strip UTF-8 BOM if present
    $rawContent = preg_replace('/^\xEF\xBB\xBF/', '', $rawContent);
    $fallbackTitle = trim($meta['title'] ?? '');
    if ($fallbackTitle === '') {
        $fallbackTitle = trim($meta['filename_base'] ?? '');
        $fallbackTitle = str_replace(['_', '-'], ' ', $fallbackTitle);
        $fallbackTitle = trim(preg_replace('/\s+/', ' ', $fallbackTitle));
    }
    if ($fallbackTitle === '') {
        $fallbackTitle = 'Imported Vocabulary Book';
    }

    $overrideColor = trim($meta['color'] ?? '');
    $defaultColor = preg_match('/^#[0-9a-fA-F]{6}$/', $overrideColor) ? $overrideColor : '#3b82f6';
    $defaultAuthor = trim($meta['author'] ?? '');
    $defaultLevel = trim($meta['level'] ?? '');
    $defaultDesc = trim($meta['description'] ?? '');

    if ($ext === 'json') {
        $decoded = json_decode($rawContent, true);
        if (!is_array($decoded) || json_last_error() !== JSON_ERROR_NONE) {
            throw new InvalidArgumentException('Invalid JSON file. Please check the file syntax and try again.');
        }

        // Format 1: Multi-book pack { books: [...], units: [...], words: [...], tips?: [...] }
        if (isset($decoded['books']) && is_array($decoded['books'])) {
            $books = array_values(array_filter($decoded['books'], function ($b) {
                if (!is_array($b)) return false;
                $slug = strtolower(trim($b['slug'] ?? ''));
                return $slug !== 'custom' && (trim($b['title'] ?? '') !== '' || $slug !== '');
            }));
            if (empty($books)) {
                throw new InvalidArgumentException('No importable books found in this JSON file (the built-in "custom" deck is skipped).');
            }
            $words = isset($decoded['words']) && is_array($decoded['words']) ? $decoded['words'] : [];
            $units = isset($decoded['units']) && is_array($decoded['units']) ? $decoded['units'] : [];
            $tips  = isset($decoded['tips']) && is_array($decoded['tips']) ? $decoded['tips'] : [];

            $validWords = array_values(array_filter($words, fn($w) => is_array($w) && trim((string)($w['word'] ?? '')) !== ''));
            if (empty($validWords)) {
                throw new InvalidArgumentException('This book file contains no valid vocabulary words.');
            }

            if (count($books) === 1) {
                if (trim($meta['title'] ?? '') !== '') $books[0]['title'] = trim($meta['title']);
                if ($defaultAuthor !== '') $books[0]['author'] = $defaultAuthor;
                if ($defaultLevel !== '') $books[0]['level'] = $defaultLevel;
                if ($overrideColor !== '' && preg_match('/^#[0-9a-fA-F]{6}$/', $overrideColor)) $books[0]['color'] = $overrideColor;
                if ($defaultDesc !== '') $books[0]['description'] = $defaultDesc;
            }

            return [
                'books' => $books,
                'units' => $units,
                'words' => $validWords,
                'tips'  => $tips,
            ];
        }

        // Format 2: Single-book object { book: {...}, units?: [...], words: [...], tips?: [...] }
        if (isset($decoded['book']) && is_array($decoded['book']) && isset($decoded['words']) && is_array($decoded['words'])) {
            $b = $decoded['book'];
            $title = trim($meta['title'] ?? '') !== '' ? trim($meta['title']) : trim($b['title'] ?? $fallbackTitle);
            $slugRaw = trim($b['slug'] ?? '');
            $slug = $slugRaw !== '' ? slugifyBookTitle($slugRaw) : slugifyBookTitle($title);
            $book = [
                'slug'        => $slug,
                'title'       => $title,
                'author'      => $defaultAuthor !== '' ? $defaultAuthor : trim($b['author'] ?? ''),
                'level'       => $defaultLevel !== '' ? $defaultLevel : trim($b['level'] ?? ''),
                'total_units' => isset($b['total_units']) ? (int)$b['total_units'] : 0,
                'color'       => ($overrideColor !== '' && preg_match('/^#[0-9a-fA-F]{6}$/', $overrideColor)) ? $overrideColor : (trim($b['color'] ?? '') ?: '#3b82f6'),
                'description' => $defaultDesc !== '' ? $defaultDesc : trim($b['description'] ?? ''),
            ];

            $units = [];
            foreach (($decoded['units'] ?? []) as $u) {
                if (!is_array($u)) continue;
                $uNum = max(1, (int)($u['unit_number'] ?? 1));
                $units[] = [
                    'book_slug'   => $slug,
                    'unit_number' => $uNum,
                    'title'       => trim($u['title'] ?? ('Unit ' . $uNum)),
                    'title_fa'    => trim($u['title_fa'] ?? ''),
                    'skill'       => trim($u['skill'] ?? 'All Skills'),
                ];
            }

            $words = [];
            foreach ($decoded['words'] as $w) {
                if (!is_array($w) || trim((string)($w['word'] ?? '')) === '') continue;
                $words[] = [
                    'book_slug'      => $slug,
                    'unit_number'    => max(1, (int)($w['unit_number'] ?? $w['unit'] ?? 1)),
                    'word'           => trim((string)$w['word']),
                    'part_of_speech' => trim((string)($w['part_of_speech'] ?? $w['pos'] ?? '')),
                    'fa_meaning'     => trim((string)($w['fa_meaning'] ?? '')),
                    'en_definition'  => trim((string)($w['en_definition'] ?? $w['definition'] ?? '')),
                    'fa_definition'  => trim((string)($w['fa_definition'] ?? '')),
                    'examples'       => trim((string)($w['examples'] ?? '')),
                    'collocations'   => trim((string)($w['collocations'] ?? '')),
                ];
            }

            if (empty($words)) {
                throw new InvalidArgumentException('This book file contains no valid vocabulary words.');
            }

            $tips = [];
            foreach (($decoded['tips'] ?? []) as $t) {
                if (!is_array($t) || trim((string)($t['title'] ?? '')) === '' || trim((string)($t['content'] ?? '')) === '') continue;
                $tips[] = [
                    'book_slug'   => $slug,
                    'unit_number' => max(1, (int)($t['unit_number'] ?? 1)),
                    'category'    => trim((string)($t['category'] ?? 'Exam Tip')),
                    'title'       => trim((string)$t['title']),
                    'content'     => trim((string)$t['content']),
                ];
            }

            return ['books' => [$book], 'units' => $units, 'words' => $words, 'tips' => $tips];
        }

        // Format 3: Flat array of word objects [ { word, en_definition, ... }, ... ]
        $isList = array_keys($decoded) === range(0, count($decoded) - 1);
        if ($isList && !empty($decoded)) {
            $slug = slugifyBookTitle($fallbackTitle);
            $unitTitles = [];
            $words = [];
            foreach ($decoded as $w) {
                if (!is_array($w) || trim((string)($w['word'] ?? '')) === '') continue;
                $uNum = max(1, (int)($w['unit_number'] ?? $w['unit'] ?? 1));
                if (!isset($unitTitles[$uNum])) {
                    $unitTitles[$uNum] = [
                        'book_slug'   => $slug,
                        'unit_number' => $uNum,
                        'title'       => trim((string)($w['unit_title'] ?? "Unit {$uNum}")),
                        'title_fa'    => trim((string)($w['unit_title_fa'] ?? '')),
                        'skill'       => trim((string)($w['skill'] ?? 'All Skills')),
                    ];
                }
                $words[] = [
                    'book_slug'      => $slug,
                    'unit_number'    => $uNum,
                    'word'           => trim((string)$w['word']),
                    'part_of_speech' => trim((string)($w['part_of_speech'] ?? $w['pos'] ?? '')),
                    'fa_meaning'     => trim((string)($w['fa_meaning'] ?? '')),
                    'en_definition'  => trim((string)($w['en_definition'] ?? $w['definition'] ?? '')),
                    'fa_definition'  => trim((string)($w['fa_definition'] ?? '')),
                    'examples'       => trim((string)($w['examples'] ?? '')),
                    'collocations'   => trim((string)($w['collocations'] ?? '')),
                ];
            }

            if (empty($words)) {
                throw new InvalidArgumentException('No valid word entries found in the JSON array.');
            }

            return [
                'books' => [[
                    'slug'        => $slug,
                    'title'       => $fallbackTitle,
                    'author'      => $defaultAuthor,
                    'level'       => $defaultLevel,
                    'total_units' => count($unitTitles),
                    'color'       => $defaultColor,
                    'description' => $defaultDesc,
                ]],
                'units' => array_values($unitTitles),
                'words' => $words,
                'tips'  => [],
            ];
        }

        throw new InvalidArgumentException('Unsupported JSON format. Use a book pack ({books, units, words}), a single book ({book, words}), or an array of words.');
    }

    if ($ext === 'csv') {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $rawContent);
        rewind($stream);

        $header = fgetcsv($stream, 0, ',', '"', '\\');
        if (!$header || empty($header)) {
            fclose($stream);
            throw new InvalidArgumentException('The CSV file is empty or missing a header row.');
        }

        $headerMap = [];
        foreach ($header as $idx => $col) {
            $key = strtolower(trim((string)$col));
            $key = preg_replace('/[^a-z0-9_]/', '_', $key);
            if ($key !== '') {
                $headerMap[$key] = $idx;
            }
        }

        if (!isset($headerMap['word'])) {
            fclose($stream);
            throw new InvalidArgumentException('CSV must contain a "word" column header.');
        }

        $getCol = function (array $row, array $keys) use ($headerMap): string {
            foreach ($keys as $k) {
                if (isset($headerMap[$k]) && isset($row[$headerMap[$k]])) {
                    $val = trim((string)$row[$headerMap[$k]]);
                    if ($val !== '') return $val;
                }
            }
            return '';
        };

        $slug = slugifyBookTitle($fallbackTitle);
        $unitMap = [];
        $words = [];

        while (($row = fgetcsv($stream, 0, ',', '"', '\\')) !== false) {
            $word = $getCol($row, ['word']);
            if ($word === '') continue;

            $uNumRaw = $getCol($row, ['unit_number', 'unit']);
            $uNum = $uNumRaw !== '' ? max(1, (int)$uNumRaw) : 1;
            $uTitle = $getCol($row, ['unit_title']);
            $skill = $getCol($row, ['skill']);

            if (!isset($unitMap[$uNum])) {
                $unitMap[$uNum] = [
                    'book_slug'   => $slug,
                    'unit_number' => $uNum,
                    'title'       => $uTitle !== '' ? $uTitle : "Unit {$uNum}",
                    'title_fa'    => '',
                    'skill'       => $skill !== '' ? $skill : 'All Skills',
                ];
            } elseif ($uTitle !== '' && $unitMap[$uNum]['title'] === "Unit {$uNum}") {
                $unitMap[$uNum]['title'] = $uTitle;
            }

            $words[] = [
                'book_slug'      => $slug,
                'unit_number'    => $uNum,
                'word'           => $word,
                'part_of_speech' => $getCol($row, ['part_of_speech', 'pos']),
                'fa_meaning'     => $getCol($row, ['fa_meaning']),
                'en_definition'  => $getCol($row, ['en_definition', 'definition']),
                'fa_definition'  => $getCol($row, ['fa_definition']),
                'examples'       => $getCol($row, ['examples', 'example']),
                'collocations'   => $getCol($row, ['collocations', 'collocation']),
            ];
        }
        fclose($stream);

        if (empty($words)) {
            throw new InvalidArgumentException('No valid word rows found in the CSV file.');
        }

        return [
            'books' => [[
                'slug'        => $slug,
                'title'       => $fallbackTitle,
                'author'      => $defaultAuthor,
                'level'       => $defaultLevel,
                'total_units' => count($unitMap),
                'color'       => $defaultColor,
                'description' => $defaultDesc,
            ]],
            'units' => array_values($unitMap),
            'words' => $words,
            'tips'  => [],
        ];
    }

    throw new InvalidArgumentException('Unsupported file type. Please upload a .json or .csv file.');
}

function importBookDataset(PDO $pdo, array $dataset, int $ownerUserId): array {
    @set_time_limit(120);

    $books = $dataset['books'] ?? [];
    $units = $dataset['units'] ?? [];
    $words = $dataset['words'] ?? [];
    $tips  = $dataset['tips'] ?? [];

    $toLower = function (string $s): string {
        return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
    };

    $unitCountBySlug = [];
    foreach ($units as $u) {
        if (!is_array($u)) continue;
        $s = trim((string)($u['book_slug'] ?? ''));
        $n = (int)($u['unit_number'] ?? 0);
        if ($s !== '' && $n > 0) {
            $unitCountBySlug[$s][$n] = true;
        }
    }
    foreach ($words as $w) {
        if (!is_array($w)) continue;
        $s = trim((string)($w['book_slug'] ?? ''));
        $n = max(1, (int)($w['unit_number'] ?? 1));
        if ($s !== '') {
            $unitCountBySlug[$s][$n] = true;
        }
    }

    $summary = [
        'books'          => 0,
        'book_titles'    => [],
        'book_slugs'     => [],
        'units'          => 0,
        'words_imported' => 0,
        'words_updated'  => 0,
        'tips'           => 0,
    ];

    $pdo->beginTransaction();
    try {
        $bookMap = [];
        $slugMap = [];
        $isNewBook = [];
        $stmtFindBook = $pdo->prepare("SELECT id FROM books WHERE slug = ? AND owner_user_id = ?");
        $stmtInsBook  = $pdo->prepare("INSERT INTO books (owner_user_id, slug, title, author, level, total_units, color, description) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmtUpdBook  = $pdo->prepare("UPDATE books SET title = ?, author = ?, level = ?, total_units = ?, color = ?, description = ? WHERE id = ? AND owner_user_id = ?");

        foreach ($books as $b) {
            if (!is_array($b)) continue;
            $rawSlug = trim((string)($b['slug'] ?? ''));
            $title = trim((string)($b['title'] ?? $rawSlug));
            if ($title === '') continue;
            $baseSlug = $rawSlug !== '' ? slugifyBookTitle($rawSlug) : slugifyBookTitle($title);
            if ($baseSlug === 'custom' || strtolower($rawSlug) === 'custom') continue;

            // Namespace slug per user so legacy UNIQUE(slug) and multi-user imports never collide
            $storedSlug = "u{$ownerUserId}-" . substr($baseSlug, 0, 64);

            $computedUnits = isset($unitCountBySlug[$rawSlug]) ? count($unitCountBySlug[$rawSlug]) : (isset($unitCountBySlug[$baseSlug]) ? count($unitCountBySlug[$baseSlug]) : 1);
            $totalUnits = max($computedUnits, (int)($b['total_units'] ?? 0));
            $color = preg_match('/^#[0-9a-fA-F]{6}$/', trim((string)($b['color'] ?? ''))) ? trim((string)$b['color']) : '#3b82f6';

            $stmtFindBook->execute([$storedSlug, $ownerUserId]);
            $bId = $stmtFindBook->fetchColumn();
            if (!$bId) {
                $stmtInsBook->execute([
                    $ownerUserId,
                    $storedSlug,
                    $title,
                    trim((string)($b['author'] ?? '')),
                    trim((string)($b['level'] ?? '')),
                    $totalUnits,
                    $color,
                    trim((string)($b['description'] ?? '')),
                ]);
                $bId = (int)$pdo->lastInsertId();
                $isNewBook[$bId] = true;
            } else {
                $bId = (int)$bId;
                $isNewBook[$bId] = false;
                $stmtUpdBook->execute([
                    $title,
                    trim((string)($b['author'] ?? '')),
                    trim((string)($b['level'] ?? '')),
                    $totalUnits,
                    $color,
                    trim((string)($b['description'] ?? '')),
                    $bId,
                    $ownerUserId,
                ]);
            }

            $bookMap[$storedSlug] = $bId;
            $bookMap[$baseSlug] = $bId;
            $slugMap[$storedSlug] = $storedSlug;
            $slugMap[$baseSlug] = $storedSlug;
            if ($rawSlug !== '') {
                $bookMap[$rawSlug] = $bId;
                $slugMap[$rawSlug] = $storedSlug;
            }
            $summary['books']++;
            $summary['book_titles'][] = $title;
            $summary['book_slugs'][] = $storedSlug;
        }

        if (empty($bookMap)) {
            $pdo->rollBack();
            throw new InvalidArgumentException('No valid books to import.');
        }

        $singleBookId = ($summary['books'] === 1) ? reset($bookMap) : null;
        $singleBookSlug = ($summary['books'] === 1) ? $summary['book_slugs'][0] : '';

        // Load existing units per book in 1 query per existing book (0 queries for new books)
        $unitMap = [];
        $stmtLoadUnits = $pdo->prepare("SELECT id, unit_number FROM units WHERE book_id = ?");
        foreach (array_unique(array_values($bookMap)) as $bId) {
            if (empty($isNewBook[$bId])) {
                $stmtLoadUnits->execute([$bId]);
                foreach ($stmtLoadUnits->fetchAll() as $row) {
                    $unitMap[$bId . '_' . (int)$row['unit_number']] = (int)$row['id'];
                }
            }
        }

        $stmtInsUnit = $pdo->prepare("INSERT INTO units (book_id, unit_number, title, title_fa, skill) VALUES (?, ?, ?, ?, ?)");
        foreach ($units as $u) {
            if (!is_array($u)) continue;
            $rawSlug = trim((string)($u['book_slug'] ?? ''));
            $bId = $bookMap[$rawSlug] ?? ($bookMap[slugifyBookTitle($rawSlug)] ?? $singleBookId);
            if (!$bId) continue;
            $uNum = max(1, (int)($u['unit_number'] ?? 1));
            $uKey = $bId . '_' . $uNum;
            if (!isset($unitMap[$uKey])) {
                $stmtInsUnit->execute([
                    $bId,
                    $uNum,
                    trim((string)($u['title'] ?? "Unit {$uNum}")),
                    trim((string)($u['title_fa'] ?? '')),
                    trim((string)($u['skill'] ?? 'All Skills')),
                ]);
                $unitMap[$uKey] = (int)$pdo->lastInsertId();
                $summary['units']++;
            }
        }

        // Load existing words in 1 query per existing book (0 queries for new books)
        $existingWords = [];
        $stmtLoadWords = $pdo->prepare("SELECT id, unit_id, word, part_of_speech, fa_meaning, en_definition, fa_definition, examples, collocations FROM words WHERE book_id = ? AND owner_user_id = ?");
        foreach (array_unique(array_values($bookMap)) as $bId) {
            if (empty($isNewBook[$bId])) {
                $stmtLoadWords->execute([$bId, $ownerUserId]);
                foreach ($stmtLoadWords->fetchAll() as $row) {
                    $existingWords[(int)$row['unit_id'] . "\0" . $toLower((string)$row['word'])] = $row;
                }
            }
        }

        $flushWordBatch = function (array &$batch) use ($pdo): void {
            if (empty($batch)) return;
            $placeholders = implode(', ', array_fill(0, count($batch), '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'));
            $params = [];
            foreach ($batch as $row) {
                foreach ($row as $val) {
                    $params[] = $val;
                }
            }
            $pdo->prepare("INSERT INTO words (book_id, unit_id, owner_user_id, word, part_of_speech, fa_meaning, en_definition, fa_definition, examples, collocations) VALUES {$placeholders}")->execute($params);
            $batch = [];
        };

        $stmtUpdWord = $pdo->prepare("UPDATE words SET part_of_speech = ?, fa_meaning = ?, en_definition = ?, fa_definition = ?, examples = ?, collocations = ? WHERE id = ? AND owner_user_id = ?");
        $wordBatch = [];
        $seenWordKeys = [];

        foreach ($words as $w) {
            if (!is_array($w)) continue;
            $wordText = trim((string)($w['word'] ?? ''));
            if ($wordText === '') continue;

            $rawSlug = trim((string)($w['book_slug'] ?? ''));
            $bId = $bookMap[$rawSlug] ?? ($bookMap[slugifyBookTitle($rawSlug)] ?? $singleBookId);
            if (!$bId) continue;

            $uNum = max(1, (int)($w['unit_number'] ?? 1));
            $uKey = $bId . '_' . $uNum;
            if (!isset($unitMap[$uKey])) {
                $stmtInsUnit->execute([$bId, $uNum, "Unit {$uNum}", '', 'All Skills']);
                $unitMap[$uKey] = (int)$pdo->lastInsertId();
                $summary['units']++;
            }
            $uId = $unitMap[$uKey];

            $wKey = $uId . "\0" . $toLower($wordText);
            if (isset($seenWordKeys[$wKey])) continue;
            $seenWordKeys[$wKey] = true;

            $pos       = trim((string)($w['part_of_speech'] ?? ''));
            $faMeaning = trim((string)($w['fa_meaning'] ?? ''));
            $enDef     = trim((string)($w['en_definition'] ?? ''));
            $faDef     = trim((string)($w['fa_definition'] ?? ''));
            $examples  = trim((string)($w['examples'] ?? ''));
            $collocs   = trim((string)($w['collocations'] ?? ''));

            if (!isset($existingWords[$wKey])) {
                $wordBatch[] = [$bId, $uId, $ownerUserId, $wordText, $pos, $faMeaning, $enDef, $faDef, $examples, $collocs];
                $summary['words_imported']++;
                if (count($wordBatch) >= 50) {
                    $flushWordBatch($wordBatch);
                }
            } else {
                $existing = $existingWords[$wKey];
                $newPos = ($existing['part_of_speech'] ?? '') !== '' ? $existing['part_of_speech'] : $pos;
                $newFa  = ($existing['fa_meaning'] ?? '') !== '' ? $existing['fa_meaning'] : $faMeaning;
                $newEn  = ($existing['en_definition'] ?? '') !== '' ? $existing['en_definition'] : $enDef;
                $newFaD = ($existing['fa_definition'] ?? '') !== '' ? $existing['fa_definition'] : $faDef;
                $newEx  = ($existing['examples'] ?? '') !== '' ? $existing['examples'] : $examples;
                $newCol = ($existing['collocations'] ?? '') !== '' ? $existing['collocations'] : $collocs;

                if ($newPos !== ($existing['part_of_speech'] ?? '') || $newFa !== ($existing['fa_meaning'] ?? '') || $newEn !== ($existing['en_definition'] ?? '') || $newFaD !== ($existing['fa_definition'] ?? '') || $newEx !== ($existing['examples'] ?? '') || $newCol !== ($existing['collocations'] ?? '')) {
                    $stmtUpdWord->execute([$newPos, $newFa, $newEn, $newFaD, $newEx, $newCol, (int)$existing['id'], $ownerUserId]);
                    $summary['words_updated']++;
                }
            }
        }
        $flushWordBatch($wordBatch);

        if (!empty($tips) && is_array($tips)) {
            $existingTips = [];
            $stmtLoadTips = $pdo->prepare("SELECT unit_number, title FROM study_tips WHERE owner_user_id = ? AND book_slug = ?");
            foreach (array_unique($summary['book_slugs']) as $sSlug) {
                $bId = $bookMap[$sSlug] ?? null;
                if ($bId && empty($isNewBook[$bId])) {
                    $stmtLoadTips->execute([$ownerUserId, $sSlug]);
                    foreach ($stmtLoadTips->fetchAll() as $row) {
                        $existingTips[$sSlug . "\0" . (int)$row['unit_number'] . "\0" . $row['title']] = true;
                    }
                }
            }

            $flushTipBatch = function (array &$batch) use ($pdo): void {
                if (empty($batch)) return;
                $placeholders = implode(', ', array_fill(0, count($batch), '(?, ?, ?, ?, ?, ?)'));
                $params = [];
                foreach ($batch as $row) {
                    foreach ($row as $val) {
                        $params[] = $val;
                    }
                }
                $pdo->prepare("INSERT INTO study_tips (owner_user_id, book_slug, unit_number, category, title, content) VALUES {$placeholders}")->execute($params);
                $batch = [];
            };

            $tipBatch = [];
            foreach ($tips as $t) {
                if (!is_array($t)) continue;
                $rawSlug = trim((string)($t['book_slug'] ?? ''));
                $storedSlug = $slugMap[$rawSlug] ?? ($slugMap[slugifyBookTitle($rawSlug)] ?? $singleBookSlug);
                if ($storedSlug === '') continue;

                $uNum = max(1, (int)($t['unit_number'] ?? 1));
                $title = trim((string)($t['title'] ?? ''));
                $content = trim((string)($t['content'] ?? ''));
                if ($title === '' || $content === '') continue;

                $tKey = $storedSlug . "\0" . $uNum . "\0" . $title;
                if (isset($existingTips[$tKey])) continue;
                $existingTips[$tKey] = true;

                $tipBatch[] = [
                    $ownerUserId,
                    $storedSlug,
                    $uNum,
                    trim((string)($t['category'] ?? 'Exam Tip')),
                    $title,
                    $content,
                ];
                $summary['tips']++;
                if (count($tipBatch) >= 50) {
                    $flushTipBatch($tipBatch);
                }
            }
            $flushTipBatch($tipBatch);
        }

        $pdo->commit();
        return $summary;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

$pdo = getDB();
$action = $_GET['action'] ?? '';

switch ($action) {
    case 'register': {
        $in = getInput();
        $username = trim(strtolower($in['username'] ?? ''));
        $displayName = trim($in['display_name'] ?? '');
        $password = $in['password'] ?? '';
        $dailyGoal = max(5, min(100, (int)($in['daily_goal'] ?? 15)));

        if (strlen($username) < 3 || !preg_match('/^[a-z0-9_]+$/', $username)) {
            jsonResponse(['ok' => false, 'error' => 'Username must be at least 3 characters (letters, numbers, underscore).'], 400);
        }
        if (preg_match('/^.{2}/us', $displayName) !== 1) {
            jsonResponse(['ok' => false, 'error' => 'Please enter your display name.'], 400);
        }
        if (strlen($password) < 4) {
            jsonResponse(['ok' => false, 'error' => 'Password must be at least 4 characters.'], 400);
        }

        $check = $pdo->prepare("SELECT id FROM users WHERE username = ?");
        $check->execute([$username]);
        if ($check->fetch()) {
            jsonResponse(['ok' => false, 'error' => 'This username is already taken.'], 409);
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("INSERT INTO users (username, display_name, password_hash, daily_goal, created_at) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$username, $displayName, $hash, $dailyGoal, getNowDateTime()]);

        $_SESSION['user_id'] = (int)$pdo->lastInsertId();
        $_SESSION['day_offset'] = 0;

        jsonResponse(['ok' => true, 'message' => 'Account created successfully! Welcome aboard.']);
    }

    case 'login': {
        $in = getInput();
        $username = trim(strtolower($in['username'] ?? ''));
        $password = $in['password'] ?? '';

        $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            jsonResponse(['ok' => false, 'error' => 'Invalid username or password.'], 401);
        }

        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['day_offset'] = 0;
        jsonResponse(['ok' => true, 'message' => 'Welcome back!']);
    }

    case 'demo_login': {
        $username = 'english_demo';
        $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        if (!$user) {
            $hash = password_hash('demo1234', PASSWORD_DEFAULT);
            $ins = $pdo->prepare("INSERT INTO users (username, display_name, password_hash, daily_goal, xp, streak_days, created_at) VALUES (?, ?, ?, 15, 0, 0, ?)");
            $ins->execute([$username, 'Demo Candidate', $hash, getNowDateTime()]);
            $demoId = (int)$pdo->lastInsertId();
        } else {
            $demoId = (int)$user['id'];
            // Reset demo account memory completely on every sign-in so it stays fresh & stateless
            $pdo->prepare("DELETE FROM study_history WHERE user_id = ?")->execute([$demoId]);
            $pdo->prepare("DELETE FROM user_progress WHERE user_id = ?")->execute([$demoId]);
            $pdo->prepare("DELETE FROM study_tips WHERE owner_user_id = ?")->execute([$demoId]);
            $pdo->prepare("DELETE FROM words WHERE owner_user_id = ?")->execute([$demoId]);
            $pdo->prepare("DELETE FROM units WHERE book_id IN (SELECT id FROM books WHERE owner_user_id = ?)")->execute([$demoId]);
            $pdo->prepare("DELETE FROM books WHERE owner_user_id = ?")->execute([$demoId]);
            $pdo->prepare("UPDATE users SET xp = 0, streak_days = 0, last_study_date = NULL WHERE id = ?")->execute([$demoId]);
        }
        $_SESSION['user_id'] = $demoId;
        $_SESSION['day_offset'] = 0;
        jsonResponse(['ok' => true, 'message' => 'Signed in with fresh Demo Account (no memory saved between sessions).']);
    }

    case 'logout': {
        if (!empty($_SESSION['user_id'])) {
            $stmtChk = $pdo->prepare("SELECT id, username FROM users WHERE id = ?");
            $stmtChk->execute([(int)$_SESSION['user_id']]);
            $u = $stmtChk->fetch();
            if ($u && $u['username'] === 'english_demo') {
                $demoId = (int)$u['id'];
                $pdo->prepare("DELETE FROM study_history WHERE user_id = ?")->execute([$demoId]);
                $pdo->prepare("DELETE FROM user_progress WHERE user_id = ?")->execute([$demoId]);
                $pdo->prepare("DELETE FROM study_tips WHERE owner_user_id = ?")->execute([$demoId]);
                $pdo->prepare("DELETE FROM words WHERE owner_user_id = ?")->execute([$demoId]);
                $pdo->prepare("DELETE FROM units WHERE book_id IN (SELECT id FROM books WHERE owner_user_id = ?)")->execute([$demoId]);
                $pdo->prepare("DELETE FROM books WHERE owner_user_id = ?")->execute([$demoId]);
                $pdo->prepare("UPDATE users SET xp = 0, streak_days = 0, last_study_date = NULL WHERE id = ?")->execute([$demoId]);
            }
        }
        session_destroy();
        jsonResponse(['ok' => true]);
    }

    case 'dashboard': {
        $user = requireAuth($pdo);
        $uid = (int)$user['id'];
        $today = getTodayDate();
        $dayOffset = isset($_SESSION['day_offset']) ? (int)$_SESSION['day_offset'] : 0;

        $stmtTotal = $pdo->prepare("SELECT COUNT(*) FROM words WHERE owner_user_id IN (0, ?)");
        $stmtTotal->execute([$uid]);
        $totalWords = (int)$stmtTotal->fetchColumn();

        $stmtProg = $pdo->prepare("
            SELECT 
                COUNT(*) AS seen_count,
                SUM(CASE WHEN box_level >= 4 THEN 1 ELSE 0 END) AS mastered_count,
                SUM(CASE WHEN box_level BETWEEN 1 AND 3 THEN 1 ELSE 0 END) AS learning_count,
                SUM(CASE WHEN next_review_date IS NOT NULL AND next_review_date <= ? THEN 1 ELSE 0 END) AS due_today,
                SUM(CASE WHEN next_review_date = ? THEN 1 ELSE 0 END) AS due_tomorrow,
                SUM(CASE WHEN is_bookmarked = 1 THEN 1 ELSE 0 END) AS bookmarked_count,
                SUM(CASE WHEN wrong_count > 0 THEN 1 ELSE 0 END) AS weak_count,
                SUM(correct_count) AS total_correct,
                SUM(wrong_count) AS total_wrong
            FROM user_progress
            WHERE user_id = ?
        ");
        $tomorrow = date('Y-m-d', strtotime($today . ' +1 day'));
        $stmtProg->execute([$today, $tomorrow, $uid]);
        $pStats = $stmtProg->fetch();

        $seenCount = (int)($pStats['seen_count'] ?? 0);
        $masteredCount = (int)($pStats['mastered_count'] ?? 0);
        $learningCount = (int)($pStats['learning_count'] ?? 0);
        $newCount = max(0, $totalWords - $seenCount);
        $dueToday = (int)($pStats['due_today'] ?? 0);
        $dueTomorrow = (int)($pStats['due_tomorrow'] ?? 0);
        $totalAns = (int)($pStats['total_correct'] ?? 0) + (int)($pStats['total_wrong'] ?? 0);
        $accuracy = $totalAns > 0 ? round(((int)$pStats['total_correct'] / $totalAns) * 100) : 100;

        // تعداد مطالعه امروز
        $stmtToday = $pdo->prepare("SELECT COUNT(*) FROM study_history WHERE user_id = ? AND study_date = ?");
        $stmtToday->execute([$uid, $today]);
        $studiedToday = (int)$stmtToday->fetchColumn();

        // تفکیک جعبه لایتنر ۱ تا ۵
        $boxes = [0 => $newCount, 1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
        $stmtBoxes = $pdo->prepare("SELECT box_level, COUNT(*) AS cnt FROM user_progress WHERE user_id = ? AND box_level > 0 GROUP BY box_level");
        $stmtBoxes->execute([$uid]);
        foreach ($stmtBoxes->fetchAll() as $row) {
            $b = min(5, max(1, (int)$row['box_level']));
            $boxes[$b] = (int)$row['cnt'];
        }

        // نمودار فعالیت ۷ روز اخیر
        $chart = [];
        $stmtChart = $pdo->prepare("SELECT study_date, COUNT(*) AS cnt FROM study_history WHERE user_id = ? AND study_date >= ? AND study_date <= ? GROUP BY study_date");
        $start7 = date('Y-m-d', strtotime($today . ' -6 days'));
        $stmtChart->execute([$uid, $start7, $today]);
        $map7 = [];
        foreach ($stmtChart->fetchAll() as $r) {
            $map7[$r['study_date']] = (int)$r['cnt'];
        }
        for ($i = 6; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime($today . " -{$i} days"));
            $chart[] = [
                'date' => $d,
                'label' => ($i === 0) ? 'Today' : (($i === 1) ? 'Yest.' : date('M j', strtotime($d))),
                'count' => $map7[$d] ?? 0
            ];
        }

        // خلاصه وضعیت کتاب‌ها
        $stmtBooks = $pdo->prepare("
            SELECT 
                b.*,
                (SELECT COUNT(*) FROM words w WHERE w.book_id = b.id AND w.owner_user_id IN (0, ?)) AS word_count,
                (SELECT COUNT(*) FROM units u WHERE u.book_id = b.id) AS loaded_units,
                (SELECT COUNT(*) FROM user_progress up JOIN words w2 ON w2.id = up.word_id WHERE up.user_id = ? AND w2.book_id = b.id AND w2.owner_user_id IN (0, ?) AND up.box_level >= 1) AS started_words,
                (SELECT COUNT(*) FROM user_progress up JOIN words w3 ON w3.id = up.word_id WHERE up.user_id = ? AND w3.book_id = b.id AND w3.owner_user_id IN (0, ?) AND up.box_level >= 4) AS mastered_words
            FROM books b
            WHERE b.owner_user_id IN (0, ?)
            ORDER BY b.id ASC
        ");
        $stmtBooks->execute([$uid, $uid, $uid, $uid, $uid, $uid]);
        $books = $stmtBooks->fetchAll();

        // آخرین فعالیت‌ها
        $stmtRecent = $pdo->prepare("
            SELECT sh.*, w.word, w.fa_meaning, b.title AS book_title, b.slug AS book_slug, up.box_level, up.next_review_date
            FROM study_history sh
            JOIN words w ON w.id = sh.word_id
            JOIN books b ON b.id = w.book_id
            LEFT JOIN user_progress up ON up.word_id = w.id AND up.user_id = sh.user_id
            WHERE sh.user_id = ?
            ORDER BY sh.id DESC
            LIMIT 8
        ");
        $stmtRecent->execute([$uid]);

        jsonResponse([
            'ok' => true,
            'user' => $user,
            'today' => $today,
            'day_offset' => $dayOffset,
            'stats' => [
                'total_words' => $totalWords,
                'new_words' => $newCount,
                'learning_words' => $learningCount,
                'mastered_words' => $masteredCount,
                'due_today' => $dueToday,
                'due_tomorrow' => $dueTomorrow,
                'studied_today' => $studiedToday,
                'bookmarked_count' => (int)($pStats['bookmarked_count'] ?? 0),
                'weak_count' => (int)($pStats['weak_count'] ?? 0),
                'accuracy' => $accuracy
            ],
            'boxes' => $boxes,
            'chart' => $chart,
            'books' => $books,
            'recent_history' => $stmtRecent->fetchAll()
        ]);
    }

    case 'books': {
        $user = requireAuth($pdo);
        $uid = (int)$user['id'];
        $today = getTodayDate();

        $stmtBooksList = $pdo->prepare("SELECT * FROM books WHERE owner_user_id IN (0, ?) ORDER BY id ASC");
        $stmtBooksList->execute([$uid]);
        $books = $stmtBooksList->fetchAll();
        $stmtUnits = $pdo->prepare("
            SELECT 
                u.*,
                (SELECT COUNT(*) FROM words w WHERE w.unit_id = u.id AND w.owner_user_id IN (0, ?)) AS word_count,
                (SELECT COUNT(*) FROM user_progress up JOIN words w2 ON w2.id = up.word_id WHERE up.user_id = ? AND w2.unit_id = u.id AND w2.owner_user_id IN (0, ?) AND up.box_level >= 1) AS seen_count,
                (SELECT COUNT(*) FROM user_progress up JOIN words w3 ON w3.id = up.word_id WHERE up.user_id = ? AND w3.unit_id = u.id AND w3.owner_user_id IN (0, ?) AND up.box_level >= 4) AS mastered_count,
                (SELECT COUNT(*) FROM user_progress up JOIN words w4 ON w4.id = up.word_id WHERE up.user_id = ? AND w4.unit_id = u.id AND w4.owner_user_id IN (0, ?) AND up.next_review_date <= ?) AS due_count
            FROM units u
            WHERE u.book_id = ?
            ORDER BY u.unit_number ASC
        ");

        foreach ($books as &$b) {
            $stmtUnits->execute([$uid, $uid, $uid, $uid, $uid, $uid, $uid, $today, (int)$b['id']]);
            $b['units'] = $stmtUnits->fetchAll();
        }

        jsonResponse(['ok' => true, 'books' => $books]);
    }

    case 'words': {
        $user = requireAuth($pdo);
        $uid = (int)$user['id'];
        $today = getTodayDate();

        $bookFilter = $_GET['book_id'] ?? '0';
        $personalOnly = $bookFilter === 'personal';
        $bookId = (int)$bookFilter;
        $unitId = isset($_GET['unit_id']) ? (int)$_GET['unit_id'] : 0;
        $status = $_GET['status'] ?? 'all';
        $search = trim($_GET['search'] ?? '');

        $sql = "
            SELECT 
                w.*,
                b.title AS book_title,
                b.slug AS book_slug,
                b.color AS book_color,
                u.unit_number,
                u.title AS unit_title,
                u.title_fa AS unit_title_fa,
                COALESCE(up.box_level, 0) AS box_level,
                COALESCE(up.interval_days, 0) AS interval_days,
                COALESCE(up.correct_count, 0) AS correct_count,
                COALESCE(up.wrong_count, 0) AS wrong_count,
                up.next_review_date,
                COALESCE(up.is_bookmarked, 0) AS is_bookmarked,
                COALESCE(up.user_note, '') AS user_note
            FROM words w
            JOIN books b ON b.id = w.book_id
            JOIN units u ON u.id = w.unit_id
            LEFT JOIN user_progress up ON up.word_id = w.id AND up.user_id = :uid
            WHERE w.owner_user_id IN (0, :uid_owner)
              AND b.owner_user_id IN (0, :uid_book_owner)
        ";
        $params = [':uid' => $uid, ':uid_owner' => $uid, ':uid_book_owner' => $uid];

        if ($personalOnly) {
            $sql .= " AND b.slug = 'custom' AND w.owner_user_id = :uid_personal";
            $params[':uid_personal'] = $uid;
        }
        if ($bookId > 0) {
            $sql .= " AND w.book_id = :book_id";
            $params[':book_id'] = $bookId;
        }
        if ($unitId > 0) {
            $sql .= " AND w.unit_id = :unit_id";
            $params[':unit_id'] = $unitId;
        }
        if ($search !== '') {
            $sql .= " AND (w.word LIKE :q OR w.fa_meaning LIKE :q OR w.fa_definition LIKE :q OR w.en_definition LIKE :q OR w.collocations LIKE :q)";
            $params[':q'] = '%' . $search . '%';
        }

        if ($status === 'new') {
            $sql .= " AND (up.box_level IS NULL OR up.box_level = 0)";
        } elseif ($status === 'learning') {
            $sql .= " AND up.box_level BETWEEN 1 AND 3";
        } elseif ($status === 'mastered') {
            $sql .= " AND up.box_level >= 4";
        } elseif ($status === 'due') {
            $sql .= " AND up.next_review_date IS NOT NULL AND up.next_review_date <= :today";
            $params[':today'] = $today;
        } elseif ($status === 'bookmarked') {
            $sql .= " AND up.is_bookmarked = 1";
        } elseif ($status === 'weak') {
            $sql .= " AND up.wrong_count > 0";
        }

        $sql .= $personalOnly ? " ORDER BY w.id DESC" : " ORDER BY w.book_id ASC, u.unit_number ASC, w.id ASC";
        $limit = isset($_GET['limit']) ? min(500, max(20, (int)$_GET['limit'])) : 120;
        $offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;

        // Get total matching count
        $countSql = "SELECT COUNT(*) FROM words w JOIN books b ON b.id = w.book_id JOIN units u ON u.id = w.unit_id LEFT JOIN user_progress up ON up.word_id = w.id AND up.user_id = :uid WHERE w.owner_user_id IN (0, :uid_owner) AND b.owner_user_id IN (0, :uid_book_owner)";
        if ($personalOnly) $countSql .= " AND b.slug = 'custom' AND w.owner_user_id = :uid_personal";
        if ($bookId > 0) $countSql .= " AND w.book_id = :book_id";
        if ($unitId > 0) $countSql .= " AND w.unit_id = :unit_id";
        if ($search !== '') $countSql .= " AND (w.word LIKE :q OR w.fa_meaning LIKE :q OR w.fa_definition LIKE :q OR w.en_definition LIKE :q OR w.collocations LIKE :q)";
        if ($status === 'new') $countSql .= " AND (up.box_level IS NULL OR up.box_level = 0)";
        elseif ($status === 'learning') $countSql .= " AND up.box_level BETWEEN 1 AND 3";
        elseif ($status === 'mastered') $countSql .= " AND up.box_level >= 4";
        elseif ($status === 'due') $countSql .= " AND up.next_review_date IS NOT NULL AND up.next_review_date <= :today";
        elseif ($status === 'bookmarked') $countSql .= " AND up.is_bookmarked = 1";
        elseif ($status === 'weak') $countSql .= " AND up.wrong_count > 0";

        $stmtCnt = $pdo->prepare($countSql);
        $stmtCnt->execute($params);
        $totalMatched = (int)$stmtCnt->fetchColumn();

        $sql .= " LIMIT {$limit} OFFSET {$offset}";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        jsonResponse(['ok' => true, 'words' => $stmt->fetchAll(), 'total' => $totalMatched, 'limit' => $limit, 'offset' => $offset, 'today' => $today]);
    }

    case 'study_session': {
        $user = requireAuth($pdo);
        $uid = (int)$user['id'];
        $today = getTodayDate();

        $source = $_GET['source'] ?? 'daily'; // daily | unit | book | weak | bookmarked
        $unitId = isset($_GET['unit_id']) ? (int)$_GET['unit_id'] : 0;
        $bookId = isset($_GET['book_id']) ? (int)$_GET['book_id'] : 0;
        $includeNew = isset($_GET['include_new']) ? (int)$_GET['include_new'] : 1;

        $baseSelect = "
            SELECT 
                w.*,
                b.title AS book_title,
                b.slug AS book_slug,
                b.color AS book_color,
                u.unit_number,
                u.title AS unit_title,
                u.title_fa AS unit_title_fa,
                COALESCE(up.box_level, 0) AS box_level,
                COALESCE(up.ease_factor, 2.5) AS ease_factor,
                COALESCE(up.interval_days, 0) AS interval_days,
                COALESCE(up.repetitions, 0) AS repetitions,
                COALESCE(up.correct_count, 0) AS correct_count,
                COALESCE(up.wrong_count, 0) AS wrong_count,
                up.next_review_date,
                COALESCE(up.is_bookmarked, 0) AS is_bookmarked,
                COALESCE(up.user_note, '') AS user_note
            FROM words w
            JOIN books b ON b.id = w.book_id
            JOIN units u ON u.id = w.unit_id
            LEFT JOIN user_progress up ON up.word_id = w.id AND up.user_id = ?
        ";

        $queue = [];

        if ($source === 'unit' && $unitId > 0) {
            $stmt = $pdo->prepare($baseSelect . " WHERE w.unit_id = ? AND b.owner_user_id IN (0, ?) AND w.owner_user_id IN (0, ?) ORDER BY COALESCE(up.box_level, 0) ASC, w.id ASC");
            $stmt->execute([$uid, $unitId, $uid, $uid]);
            $queue = $stmt->fetchAll();
        } elseif ($source === 'book' && $bookId > 0) {
            $stmt = $pdo->prepare($baseSelect . " WHERE w.book_id = ? AND b.owner_user_id IN (0, ?) AND w.owner_user_id IN (0, ?) ORDER BY COALESCE(up.box_level, 0) ASC, w.id ASC LIMIT 25");
            $stmt->execute([$uid, $bookId, $uid, $uid]);
            $queue = $stmt->fetchAll();
        } elseif ($source === 'weak') {
            $stmt = $pdo->prepare($baseSelect . " WHERE up.wrong_count > 0 AND b.owner_user_id IN (0, ?) AND w.owner_user_id IN (0, ?) ORDER BY up.wrong_count DESC, up.box_level ASC LIMIT 25");
            $stmt->execute([$uid, $uid, $uid]);
            $queue = $stmt->fetchAll();
        } elseif ($source === 'bookmarked') {
            $stmt = $pdo->prepare($baseSelect . " WHERE up.is_bookmarked = 1 AND b.owner_user_id IN (0, ?) AND w.owner_user_id IN (0, ?) ORDER BY up.box_level ASC");
            $stmt->execute([$uid, $uid, $uid]);
            $queue = $stmt->fetchAll();
        } else {
            // حالت هوشمند مرور روزانه: ابتدا تمام کلماتی که موعد مرورشان امروز یا گذشته است
            $stmtDue = $pdo->prepare($baseSelect . " WHERE up.next_review_date IS NOT NULL AND up.next_review_date <= ? AND b.owner_user_id IN (0, ?) AND w.owner_user_id IN (0, ?) ORDER BY up.next_review_date ASC, up.box_level ASC");
            $stmtDue->execute([$uid, $today, $uid, $uid]);
            $queue = $stmtDue->fetchAll();

            // اگر کلمات موعد مرور کمتر از هدف روزانه بود و کاربر اجازه اضافه شدن کلمه جدید داده بود
            if ($includeNew && count($queue) < (int)$user['daily_goal']) {
                $needed = max(5, (int)$user['daily_goal'] - count($queue));
                $stmtNew = $pdo->prepare($baseSelect . " WHERE (up.box_level IS NULL OR up.box_level = 0) AND b.owner_user_id IN (0, ?) AND w.owner_user_id IN (0, ?) ORDER BY CASE WHEN b.slug = 'custom' AND w.owner_user_id = ? THEN 0 ELSE 1 END, w.id ASC LIMIT " . (int)$needed);
                $stmtNew->execute([$uid, $uid, $uid, $uid]);
                $newWords = $stmtNew->fetchAll();
                $queue = array_merge($queue, $newWords);
            }
        }

        $stmtPool = $pdo->prepare("SELECT id, word, en_definition, fa_meaning, fa_definition FROM words WHERE owner_user_id IN (0, ?) ORDER BY id ASC LIMIT 400");
        $stmtPool->execute([$uid]);
        $allPool = $stmtPool->fetchAll();

        foreach ($queue as &$item) {
            $item['schedule_preview'] = [
                'again' => calculateNextSchedule($item, 'again', $today)['interval_days'],
                'hard'  => calculateNextSchedule($item, 'hard', $today)['interval_days'],
                'good'  => calculateNextSchedule($item, 'good', $today)['interval_days'],
                'easy'  => calculateNextSchedule($item, 'easy', $today)['interval_days'],
            ];

            $distractors = array_values(array_filter($allPool, fn($p) => (int)$p['id'] !== (int)$item['id']));
            shuffle($distractors);
            $picked = array_slice($distractors, 0, 3);

            $defOptions = [['id' => (int)$item['id'], 'text' => $item['en_definition'] ?: ($item['fa_meaning'] ?: $item['fa_definition']), 'correct' => true]];
            $enOptions  = [['id' => (int)$item['id'], 'text' => $item['word'], 'correct' => true]];

            foreach ($picked as $d) {
                $defOptions[] = ['id' => (int)$d['id'], 'text' => $d['en_definition'] ?: ($d['fa_meaning'] ?: $d['fa_definition']), 'correct' => false];
                $enOptions[]  = ['id' => (int)$d['id'], 'text' => $d['word'], 'correct' => false];
            }
            shuffle($defOptions);
            shuffle($enOptions);

            $item['quiz_def_options'] = $defOptions;
            $item['quiz_en_options']  = $enOptions;
        }

        jsonResponse([
            'ok' => true,
            'today' => $today,
            'count' => count($queue),
            'queue' => $queue
        ]);
    }

    case 'submit_review': {
        $user = requireAuth($pdo);
        $uid = (int)$user['id'];
        $in = getInput();

        $wordId = (int)($in['word_id'] ?? 0);
        $rating = $in['rating'] ?? 'good'; // again | hard | good | easy
        $studyMode = $in['study_mode'] ?? 'flashcard'; // flashcard | quiz | spelling

        if ($wordId <= 0 || !in_array($rating, ['again', 'hard', 'good', 'easy'], true)) {
            jsonResponse(['ok' => false, 'error' => 'Invalid request parameters.'], 400);
        }

        $today = getTodayDate();
        $now = getNowDateTime();

        $stmtCur = $pdo->prepare("SELECT * FROM user_progress WHERE user_id = ? AND word_id = ?");
        $stmtCur->execute([$uid, $wordId]);
        $current = $stmtCur->fetch() ?: [];

        $sched = calculateNextSchedule($current, $rating, $today);

        if (!empty($current['id'])) {
            $stmtUpd = $pdo->prepare("
                UPDATE user_progress
                SET box_level = ?, ease_factor = ?, interval_days = ?, repetitions = ?,
                    correct_count = ?, wrong_count = ?, next_review_date = ?, last_reviewed_at = ?
                WHERE id = ?
            ");
            $stmtUpd->execute([
                $sched['box_level'],
                $sched['ease_factor'],
                $sched['interval_days'],
                $sched['repetitions'],
                $sched['correct_count'],
                $sched['wrong_count'],
                $sched['next_review_date'],
                $now,
                (int)$current['id']
            ]);
        } else {
            $stmtIns = $pdo->prepare("
                INSERT INTO user_progress (user_id, word_id, box_level, ease_factor, interval_days, repetitions, correct_count, wrong_count, next_review_date, last_reviewed_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmtIns->execute([
                $uid,
                $wordId,
                $sched['box_level'],
                $sched['ease_factor'],
                $sched['interval_days'],
                $sched['repetitions'],
                $sched['correct_count'],
                $sched['wrong_count'],
                $sched['next_review_date'],
                $now
            ]);
        }

        // ثبت در تاریخچه یادگیری کاربر
        $stmtHist = $pdo->prepare("
            INSERT INTO study_history (user_id, word_id, study_mode, rating, is_correct, next_interval, xp_earned, study_date, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmtHist->execute([
            $uid,
            $wordId,
            $studyMode,
            $rating,
            $sched['is_correct'],
            $sched['interval_days'],
            $sched['xp_earned'],
            $today,
            $now
        ]);

        // بروزرسانی امتیاز XP و زنجیره مطالعه روزانه (Streak)
        $streak = (int)$user['streak_days'];
        $lastDate = $user['last_study_date'];
        $yesterday = date('Y-m-d', strtotime($today . ' -1 day'));

        if ($lastDate !== $today) {
            if ($lastDate === $yesterday) {
                $streak++;
            } else {
                $streak = 1;
            }
        }

        $stmtUser = $pdo->prepare("UPDATE users SET xp = xp + ?, streak_days = ?, last_study_date = ? WHERE id = ?");
        $stmtUser->execute([$sched['xp_earned'], $streak, $today, $uid]);

        jsonResponse([
            'ok' => true,
            'schedule' => $sched,
            'streak_days' => $streak,
            'new_xp' => (int)$user['xp'] + $sched['xp_earned']
        ]);
    }

    case 'toggle_bookmark': {
        $user = requireAuth($pdo);
        $uid = (int)$user['id'];
        $in = getInput();
        $wordId = (int)($in['word_id'] ?? 0);

        $stmt = $pdo->prepare("SELECT id, is_bookmarked FROM user_progress WHERE user_id = ? AND word_id = ?");
        $stmt->execute([$uid, $wordId]);
        $row = $stmt->fetch();

        if ($row) {
            $newState = ((int)$row['is_bookmarked'] === 1) ? 0 : 1;
            $pdo->prepare("UPDATE user_progress SET is_bookmarked = ? WHERE id = ?")->execute([$newState, (int)$row['id']]);
        } else {
            $newState = 1;
            $pdo->prepare("INSERT INTO user_progress (user_id, word_id, is_bookmarked) VALUES (?, ?, 1)")->execute([$uid, $wordId]);
        }

        jsonResponse(['ok' => true, 'is_bookmarked' => $newState]);
    }

    case 'save_note': {
        $user = requireAuth($pdo);
        $uid = (int)$user['id'];
        $in = getInput();
        $wordId = (int)($in['word_id'] ?? 0);
        $note = trim($in['note'] ?? '');

        $stmt = $pdo->prepare("SELECT id FROM user_progress WHERE user_id = ? AND word_id = ?");
        $stmt->execute([$uid, $wordId]);
        $row = $stmt->fetch();

        if ($row) {
            $pdo->prepare("UPDATE user_progress SET user_note = ? WHERE id = ?")->execute([$note, (int)$row['id']]);
        } else {
            $pdo->prepare("INSERT INTO user_progress (user_id, word_id, user_note) VALUES (?, ?, ?)")->execute([$uid, $wordId, $note]);
        }

        jsonResponse(['ok' => true, 'note' => $note]);
    }

    case 'history': {
        $user = requireAuth($pdo);
        $uid = (int)$user['id'];

        $stmt = $pdo->prepare("
            SELECT 
                sh.*,
                w.word,
                w.part_of_speech,
                w.fa_meaning,
                b.title AS book_title,
                b.slug AS book_slug,
                u.unit_number,
                COALESCE(up.box_level, 0) AS box_level,
                up.next_review_date
            FROM study_history sh
            JOIN words w ON w.id = sh.word_id
            JOIN books b ON b.id = w.book_id
            JOIN units u ON u.id = w.unit_id
            LEFT JOIN user_progress up ON up.word_id = w.id AND up.user_id = sh.user_id
            WHERE sh.user_id = ?
            ORDER BY sh.id DESC
            LIMIT 100
        ");
        $stmt->execute([$uid]);

        jsonResponse(['ok' => true, 'history' => $stmt->fetchAll()]);
    }

    case 'add_custom_word':
    case 'edit_custom_word': {
        $user = requireAuth($pdo);
        $uid = (int)$user['id'];
        $in = getInput();

        $word = trim($in['word'] ?? '');
        $pos = trim($in['part_of_speech'] ?? 'noun');
        $enDef = trim($in['en_definition'] ?? '');
        $examples = trim(preg_replace('/\R/u', '|', $in['examples'] ?? ''));
        $collocations = trim(preg_replace('/\R/u', '|', $in['collocations'] ?? ''));
        $faMeaning = trim($in['fa_meaning'] ?? '');
        $faDef = trim($in['fa_definition'] ?? '');
        $unitId = (int)($in['unit_id'] ?? 0);
        $editing = $action === 'edit_custom_word';
        $wordId = $editing ? (int)($in['word_id'] ?? 0) : 0;

        if ($word === '') {
            jsonResponse(['ok' => false, 'error' => 'Please enter the English word or phrase.'], 400);
        }
        if ($enDef === '' && $faMeaning === '' && $faDef === '') {
            jsonResponse(['ok' => false, 'error' => 'Enter an English definition, Persian meaning, or Persian explanation.'], 400);
        }

        try {
            $fields = [$word, $pos, $faMeaning, $enDef, $faDef, $examples, $collocations];
            if ($editing) {
                $stmtWord = $pdo->prepare("SELECT book_id, unit_id FROM words WHERE id = ? AND owner_user_id = ?");
                $stmtWord->execute([$wordId, $uid]);
                $existing = $stmtWord->fetch();
                if (!$existing) {
                    jsonResponse(['ok' => false, 'error' => 'Personal word not found.'], 404);
                }
                $customBookId = (int)$existing['book_id'];
                $unitId = (int)$existing['unit_id'];
            } else {
                // Ensure Custom Book exists
                $stmtBook = $pdo->prepare("SELECT id FROM books WHERE slug = 'custom'");
                $stmtBook->execute();
                $customBookId = (int)$stmtBook->fetchColumn();
                if (!$customBookId) {
                    $pdo->prepare("INSERT INTO books (slug, title, author, level, total_units, color, description) VALUES ('custom', 'My Custom Vocabulary', 'Personal Deck', 'All Levels', 1, '#10b981', 'Add your own English words, idioms, and phrases from articles, essays, or study notes. Automatically included in your Daily Smart Review.')")->execute();
                    $customBookId = (int)$pdo->lastInsertId();
                }

                // Ensure default Unit 1 exists for custom book if unit_id not provided
                if ($unitId <= 0) {
                    $stmtUnit = $pdo->prepare("SELECT id FROM units WHERE book_id = ? ORDER BY unit_number ASC LIMIT 1");
                    $stmtUnit->execute([$customBookId]);
                    $unitId = (int)$stmtUnit->fetchColumn();
                    if (!$unitId) {
                        $pdo->prepare("INSERT INTO units (book_id, unit_number, title, title_fa, skill) VALUES (?, 1, 'My Personal Wordlist', '', 'All Skills')")->execute([$customBookId]);
                        $unitId = (int)$pdo->lastInsertId();
                    }
                } else {
                    // Verify unit belongs to custom book
                    $stmtCheckUnit = $pdo->prepare("SELECT id FROM units WHERE id = ? AND book_id = ?");
                    $stmtCheckUnit->execute([$unitId, $customBookId]);
                    if (!$stmtCheckUnit->fetchColumn()) {
                        jsonResponse(['ok' => false, 'error' => 'Invalid custom deck unit.'], 400);
                    }
                }
            }

            // Prevent duplicate word for same user in same unit
            $stmtDup = $pdo->prepare("SELECT id FROM words WHERE unit_id = ? AND owner_user_id = ? AND LOWER(word) = LOWER(?) AND id <> ?");
            $stmtDup->execute([$unitId, $uid, $word, $wordId]);
            if ($stmtDup->fetchColumn()) {
                jsonResponse(['ok' => false, 'error' => 'You already added this word to your Custom Vocabulary book.'], 409);
            }

            if ($editing) {
                $stmtUpdate = $pdo->prepare("UPDATE words SET word = ?, part_of_speech = ?, fa_meaning = ?, en_definition = ?, fa_definition = ?, examples = ?, collocations = ? WHERE id = ? AND owner_user_id = ?");
                $stmtUpdate->execute([...$fields, $wordId, $uid]);
            } else {
                $stmtIns = $pdo->prepare("INSERT INTO words (book_id, unit_id, owner_user_id, word, part_of_speech, fa_meaning, en_definition, fa_definition, examples, collocations) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmtIns->execute([$customBookId, $unitId, $uid, ...$fields]);
                $wordId = (int)$pdo->lastInsertId();
            }

            jsonResponse(['ok' => true, 'word_id' => $wordId, 'book_id' => $customBookId, 'message' => "\"{$word}\" saved to My Custom Vocabulary!"]);
        } catch (PDOException $e) {
            error_log($e->getMessage());
            jsonResponse(['ok' => false, 'error' => 'The database could not save this word. Please try again.'], 500);
        }
    }

    case 'delete_custom_word': {
        $user = requireAuth($pdo);
        $uid = (int)$user['id'];
        $in = getInput();
        $wordId = (int)($in['word_id'] ?? 0);

        $stmt = $pdo->prepare("SELECT id FROM words WHERE id = ? AND owner_user_id = ?");
        $stmt->execute([$wordId, $uid]);
        if (!$stmt->fetchColumn()) {
            jsonResponse(['ok' => false, 'error' => 'Word not found or cannot be deleted.'], 403);
        }

        $pdo->prepare("DELETE FROM study_history WHERE word_id = ? AND user_id = ?")->execute([$wordId, $uid]);
        $pdo->prepare("DELETE FROM user_progress WHERE word_id = ? AND user_id = ?")->execute([$wordId, $uid]);
        $pdo->prepare("DELETE FROM words WHERE id = ? AND owner_user_id = ?")->execute([$wordId, $uid]);

        jsonResponse(['ok' => true, 'message' => 'Custom word removed.']);
    }

    case 'import_book': {
        $user = requireAuth($pdo);
        $uid = (int)$user['id'];
        $maxBytes = 10 * 1024 * 1024; // 10 MB

        try {
            $meta = [
                'title'         => trim($_POST['title'] ?? ''),
                'author'        => trim($_POST['author'] ?? ''),
                'level'         => trim($_POST['level'] ?? ''),
                'color'         => trim($_POST['color'] ?? ''),
                'description'   => trim($_POST['description'] ?? ''),
                'filename_base' => '',
            ];

            if (!empty($_FILES['book_file']) && is_array($_FILES['book_file'])) {
                $file = $_FILES['book_file'];
                if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    jsonResponse(['ok' => false, 'error' => 'File upload failed. Please choose a valid .json or .csv file.'], 400);
                }
                if (($file['size'] ?? 0) <= 0 || $file['size'] > $maxBytes) {
                    jsonResponse(['ok' => false, 'error' => 'File must be between 1 byte and 10 MB.'], 400);
                }
                $origName = (string)($file['name'] ?? '');
                $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                if (!in_array($ext, ['json', 'csv'], true)) {
                    jsonResponse(['ok' => false, 'error' => 'Only .json and .csv files are supported.'], 400);
                }
                $meta['filename_base'] = pathinfo($origName, PATHINFO_FILENAME);
                $rawContent = file_get_contents($file['tmp_name']);
                if ($rawContent === false) {
                    jsonResponse(['ok' => false, 'error' => 'Could not read the uploaded file.'], 500);
                }
                $dataset = parseUploadedBookFile($rawContent, $ext, $meta);
            } else {
                $rawBody = file_get_contents('php://input');
                if ($rawBody === false || trim($rawBody) === '') {
                    jsonResponse(['ok' => false, 'error' => 'Please select a .json or .csv book file to upload.'], 400);
                }
                if (strlen($rawBody) > $maxBytes) {
                    jsonResponse(['ok' => false, 'error' => 'Payload exceeds the 10 MB limit.'], 400);
                }
                $dataset = parseUploadedBookFile($rawBody, 'json', $meta);
            }

            $summary = importBookDataset($pdo, $dataset, $uid);
            $parts = [];
            $parts[] = $summary['books'] . ' book' . ($summary['books'] === 1 ? '' : 's');
            if ($summary['units'] > 0) $parts[] = $summary['units'] . ' new unit' . ($summary['units'] === 1 ? '' : 's');
            $parts[] = $summary['words_imported'] . ' word' . ($summary['words_imported'] === 1 ? '' : 's') . ' added';
            if ($summary['words_updated'] > 0) $parts[] = $summary['words_updated'] . ' updated';
            if ($summary['tips'] > 0) $parts[] = $summary['tips'] . ' tip' . ($summary['tips'] === 1 ? '' : 's');

            jsonResponse([
                'ok'      => true,
                'message' => 'Imported ' . implode(', ', $parts) . '!',
                'summary' => $summary,
            ]);
        } catch (InvalidArgumentException $e) {
            jsonResponse(['ok' => false, 'error' => $e->getMessage()], 400);
        } catch (Throwable $e) {
            error_log($e->getMessage());
            $msg = $e->getMessage();
            $lower = strtolower($msg);
            if (strpos($lower, 'readonly') !== false || strpos($lower, 'read-only') !== false) {
                $friendly = 'Database is not writable. Please grant write permissions to the data/ folder.';
            } elseif (strpos($lower, 'locked') !== false || strpos($lower, 'busy') !== false) {
                $friendly = 'Database is temporarily busy. Please try again in a moment.';
            } else {
                $friendly = 'Failed to import book into database (' . $e->getCode() . '): ' . substr($msg, 0, 140);
            }
            jsonResponse(['ok' => false, 'error' => $friendly], 500);
        }
    }

    case 'delete_book': {
        $user = requireAuth($pdo);
        $uid = (int)$user['id'];
        $in = getInput();
        $bookId = (int)($in['book_id'] ?? 0);
        if ($bookId <= 0) {
            jsonResponse(['ok' => false, 'error' => 'Invalid book ID.'], 400);
        }

        $stmt = $pdo->prepare("SELECT id, slug, title FROM books WHERE id = ? AND owner_user_id = ?");
        $stmt->execute([$bookId, $uid]);
        $book = $stmt->fetch();
        if (!$book) {
            jsonResponse(['ok' => false, 'error' => 'Book not found or you do not have permission to remove it.'], 404);
        }
        if ($book['slug'] === 'custom') {
            jsonResponse(['ok' => false, 'error' => 'The built-in Personal Custom Vocabulary deck cannot be deleted.'], 403);
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare("DELETE FROM study_history WHERE word_id IN (SELECT id FROM words WHERE book_id = ?)")->execute([$bookId]);
            $pdo->prepare("DELETE FROM user_progress WHERE word_id IN (SELECT id FROM words WHERE book_id = ?)")->execute([$bookId]);
            $pdo->prepare("DELETE FROM words WHERE book_id = ?")->execute([$bookId]);
            $pdo->prepare("DELETE FROM units WHERE book_id = ?")->execute([$bookId]);
            $pdo->prepare("DELETE FROM study_tips WHERE book_slug = ? AND owner_user_id = ?")->execute([$book['slug'], $uid]);
            $pdo->prepare("DELETE FROM books WHERE id = ? AND owner_user_id = ?")->execute([$bookId, $uid]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log($e->getMessage());
            jsonResponse(['ok' => false, 'error' => 'Could not remove the book. Please try again.'], 500);
        }

        jsonResponse(['ok' => true, 'message' => "\"{$book['title']}\" has been removed."]);
    }

    case 'tips': {
        $user = requireAuth($pdo);
        $uid = (int)$user['id'];
        $bookSlug = trim($_GET['book_slug'] ?? '');
        $category = trim($_GET['category'] ?? '');
        $search = trim($_GET['search'] ?? '');

        $sql = "SELECT st.*, COALESCE(b.title, st.book_slug) AS book_title FROM study_tips st LEFT JOIN books b ON b.slug = st.book_slug AND b.owner_user_id IN (0, ?) WHERE st.owner_user_id IN (0, ?)";
        $params = [$uid, $uid];
        if ($bookSlug !== '' && $bookSlug !== 'all') {
            $sql .= " AND st.book_slug = ?";
            $params[] = $bookSlug;
        }
        if ($category !== '' && $category !== 'all') {
            $sql .= " AND st.category = ?";
            $params[] = $category;
        }
        if ($search !== '') {
            $sql .= " AND (st.title LIKE ? OR st.content LIKE ?)";
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
        }
        $sql .= " ORDER BY st.book_slug ASC, st.unit_number ASC, st.id ASC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        jsonResponse(['ok' => true, 'tips' => $stmt->fetchAll()]);
    }

    case 'time_travel': {
        requireAuth($pdo);
        $in = getInput();
        $step = $in['step'] ?? 'next';
        if ($step === 'reset') {
            $_SESSION['day_offset'] = 0;
        } else {
            $_SESSION['day_offset'] = (isset($_SESSION['day_offset']) ? (int)$_SESSION['day_offset'] : 0) + 1;
        }
        jsonResponse([
            'ok' => true,
            'day_offset' => $_SESSION['day_offset'],
            'today' => getTodayDate()
        ]);
    }

    default:
        jsonResponse(['ok' => false, 'error' => 'Unknown API endpoint.'], 404);
}
