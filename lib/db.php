<?php
declare(strict_types=1);

require_once __DIR__ . '/xlsx.php';

class InventoryDB
{
    private static ?PDO $pdo = null;
    private static array $config = [];

    public const FIELD_LABELS = [
        'item_code' => 'ნივთის კოდი',
        'name' => 'დასახელება',
        'room' => 'ოთახი',
        'quantity' => 'რაოდენობა',
        'condition' => 'მდგომარეობა',
        'status' => 'სტატუსი',
        'last_check_date' => 'ბოლო შემოწმების თარიღი',
        'description' => 'აღწერა / შენიშვნა',
        'responsible_person' => 'პასუხისმგებელი პირი',
        'registration_date' => 'რეგისტრაციის თარიღი',
        'archive_status' => 'არქივის მდგომარეობა',
    ];

    public static function getConfig(): array
    {
        if (empty(self::$config)) {
            self::$config = require __DIR__ . '/../config.php';
            date_default_timezone_set(self::$config['timezone'] ?? 'Asia/Tbilisi');
        }
        return self::$config;
    }

    public static function conn(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $cfg = self::getConfig();
        $driver = $cfg['db_driver'] ?? 'sqlite';

        if ($driver === 'mysql') {
            $m = $cfg['mysql'];
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $m['host'],
                (int)$m['port'],
                $m['dbname'],
                $m['charset'] ?? 'utf8mb4'
            );
            $pdo = new PDO($dsn, $m['username'], $m['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        } else {
            $sqlitePath = $cfg['sqlite_path'];
            $dir = dirname($sqlitePath);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            $pdo = new PDO('sqlite:' . $sqlitePath, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $pdo->exec('PRAGMA journal_mode = WAL;');
            $pdo->exec('PRAGMA synchronous = NORMAL;');
            $pdo->exec('PRAGMA foreign_keys = ON;');
        }

        self::$pdo = $pdo;
        self::migrateAndSeed($pdo, $driver, $cfg);

        return $pdo;
    }

    private static function migrateAndSeed(PDO $pdo, string $driver, array $cfg): void
    {
        if ($driver === 'mysql') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS users (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    username VARCHAR(100) NOT NULL UNIQUE,
                    password_hash VARCHAR(255) NOT NULL,
                    display_name VARCHAR(150) NOT NULL DEFAULT 'ადმინისტრატორი',
                    email VARCHAR(200) NOT NULL DEFAULT '',
                    role VARCHAR(32) NOT NULL DEFAULT 'admin',
                    created_at VARCHAR(40) NOT NULL,
                    updated_at VARCHAR(40) NOT NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

                CREATE TABLE IF NOT EXISTS items (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    item_code VARCHAR(64) NOT NULL UNIQUE,
                    name VARCHAR(500) NOT NULL,
                    room VARCHAR(255) NOT NULL DEFAULT '',
                    quantity INT NOT NULL DEFAULT 1,
                    `condition` VARCHAR(100) NOT NULL DEFAULT 'კარგი',
                    status VARCHAR(100) NOT NULL DEFAULT 'საწყობში',
                    last_check_date VARCHAR(100) NOT NULL DEFAULT '',
                    description TEXT NOT NULL,
                    responsible_person VARCHAR(255) NOT NULL DEFAULT '',
                    registration_date VARCHAR(100) NOT NULL DEFAULT '',
                    archive_status VARCHAR(100) NOT NULL DEFAULT 'აქტიური',
                    updated_at VARCHAR(40) NOT NULL DEFAULT '',
                    INDEX idx_room (room),
                    INDEX idx_condition (`condition`),
                    INDEX idx_status (status),
                    INDEX idx_resp (responsible_person),
                    INDEX idx_arch (archive_status)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

                CREATE TABLE IF NOT EXISTS catalog_options (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    category VARCHAR(50) NOT NULL,
                    value VARCHAR(255) NOT NULL,
                    archived TINYINT NOT NULL DEFAULT 0,
                    UNIQUE KEY uniq_cat_val (category, value)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

                CREATE TABLE IF NOT EXISTS transfers (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    item_id INT NULL,
                    item_code VARCHAR(64) NOT NULL,
                    item_name VARCHAR(500) NOT NULL,
                    from_room VARCHAR(255) NOT NULL DEFAULT '',
                    to_room VARCHAR(255) NOT NULL DEFAULT '',
                    comment TEXT NOT NULL,
                    user_name VARCHAR(150) NOT NULL DEFAULT 'admin',
                    created_at VARCHAR(40) NOT NULL,
                    INDEX idx_tr_code (item_code),
                    INDEX idx_tr_from (from_room),
                    INDEX idx_tr_to (to_room),
                    INDEX idx_tr_time (created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

                CREATE TABLE IF NOT EXISTS inspection_sessions (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    room VARCHAR(255) NOT NULL,
                    inspector_name VARCHAR(150) NOT NULL,
                    status VARCHAR(32) NOT NULL DEFAULT 'active',
                    total_expected INT NOT NULL DEFAULT 0,
                    confirmed_count INT NOT NULL DEFAULT 0,
                    missing_count INT NOT NULL DEFAULT 0,
                    wrong_room_count INT NOT NULL DEFAULT 0,
                    discrepancy_count INT NOT NULL DEFAULT 0,
                    notes TEXT NOT NULL,
                    started_at VARCHAR(40) NOT NULL,
                    completed_at VARCHAR(40) NOT NULL DEFAULT ''
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

                CREATE TABLE IF NOT EXISTS inspection_items (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    session_id INT NOT NULL,
                    item_id INT NULL,
                    item_code VARCHAR(64) NOT NULL,
                    item_name VARCHAR(500) NOT NULL,
                    expected_room VARCHAR(255) NOT NULL DEFAULT '',
                    actual_room VARCHAR(255) NOT NULL DEFAULT '',
                    expected_qty INT NOT NULL DEFAULT 1,
                    actual_qty INT NOT NULL DEFAULT 1,
                    expected_condition VARCHAR(100) NOT NULL DEFAULT 'კარგი',
                    actual_condition VARCHAR(100) NOT NULL DEFAULT 'კარგი',
                    state VARCHAR(32) NOT NULL DEFAULT 'pending',
                    confirmed_at VARCHAR(40) NOT NULL DEFAULT '',
                    note TEXT NOT NULL,
                    INDEX idx_insp_sess (session_id),
                    INDEX idx_insp_code (item_code)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

                CREATE TABLE IF NOT EXISTS item_photos (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    item_id INT NOT NULL,
                    item_code VARCHAR(64) NOT NULL,
                    filename VARCHAR(255) NOT NULL,
                    original_name VARCHAR(255) NOT NULL DEFAULT '',
                    size_bytes INT NOT NULL DEFAULT 0,
                    uploaded_by VARCHAR(150) NOT NULL DEFAULT '',
                    created_at VARCHAR(40) NOT NULL,
                    INDEX idx_photo_item (item_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

                CREATE TABLE IF NOT EXISTS login_attempts (
                    attempt_key VARCHAR(128) PRIMARY KEY,
                    failures INT NOT NULL DEFAULT 0,
                    locked_until INT NOT NULL DEFAULT 0,
                    last_attempt INT NOT NULL DEFAULT 0
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

                CREATE TABLE IF NOT EXISTS audit_logs (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    item_id INT NULL,
                    item_code VARCHAR(64) NOT NULL DEFAULT '',
                    action VARCHAR(100) NOT NULL,
                    user_name VARCHAR(150) NOT NULL DEFAULT 'admin',
                    summary TEXT NOT NULL,
                    changes_json LONGTEXT NOT NULL,
                    created_at VARCHAR(40) NOT NULL,
                    INDEX idx_audit_code (item_code),
                    INDEX idx_audit_item (item_id),
                    INDEX idx_audit_time (created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
            ");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS users (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    username TEXT NOT NULL UNIQUE,
                    password_hash TEXT NOT NULL,
                    display_name TEXT NOT NULL DEFAULT 'ადმინისტრატორი',
                    email TEXT NOT NULL DEFAULT '',
                    role TEXT NOT NULL DEFAULT 'admin',
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL
                );

                CREATE TABLE IF NOT EXISTS items (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    item_code TEXT NOT NULL UNIQUE,
                    name TEXT NOT NULL,
                    room TEXT NOT NULL DEFAULT '',
                    quantity INTEGER NOT NULL DEFAULT 1,
                    \"condition\" TEXT NOT NULL DEFAULT 'კარგი',
                    status TEXT NOT NULL DEFAULT 'საწყობში',
                    last_check_date TEXT NOT NULL DEFAULT '',
                    description TEXT NOT NULL DEFAULT '',
                    responsible_person TEXT NOT NULL DEFAULT '',
                    registration_date TEXT NOT NULL DEFAULT '',
                    archive_status TEXT NOT NULL DEFAULT 'აქტიური',
                    updated_at TEXT NOT NULL DEFAULT ''
                );

                CREATE INDEX IF NOT EXISTS idx_items_code ON items(item_code);
                CREATE INDEX IF NOT EXISTS idx_items_name ON items(name);
                CREATE INDEX IF NOT EXISTS idx_items_room ON items(room);
                CREATE INDEX IF NOT EXISTS idx_items_condition ON items(\"condition\");
                CREATE INDEX IF NOT EXISTS idx_items_status ON items(status);
                CREATE INDEX IF NOT EXISTS idx_items_resp ON items(responsible_person);
                CREATE INDEX IF NOT EXISTS idx_items_arch ON items(archive_status);

                CREATE TABLE IF NOT EXISTS catalog_options (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    category TEXT NOT NULL,
                    value TEXT NOT NULL,
                    archived INTEGER NOT NULL DEFAULT 0,
                    UNIQUE(category, value)
                );

                CREATE TABLE IF NOT EXISTS transfers (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    item_id INTEGER NULL,
                    item_code TEXT NOT NULL,
                    item_name TEXT NOT NULL,
                    from_room TEXT NOT NULL DEFAULT '',
                    to_room TEXT NOT NULL DEFAULT '',
                    comment TEXT NOT NULL DEFAULT '',
                    user_name TEXT NOT NULL DEFAULT 'admin',
                    created_at TEXT NOT NULL
                );
                CREATE INDEX IF NOT EXISTS idx_tr_code ON transfers(item_code);
                CREATE INDEX IF NOT EXISTS idx_tr_from ON transfers(from_room);
                CREATE INDEX IF NOT EXISTS idx_tr_to ON transfers(to_room);
                CREATE INDEX IF NOT EXISTS idx_tr_time ON transfers(created_at DESC);

                CREATE TABLE IF NOT EXISTS inspection_sessions (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    room TEXT NOT NULL,
                    inspector_name TEXT NOT NULL,
                    status TEXT NOT NULL DEFAULT 'active',
                    total_expected INTEGER NOT NULL DEFAULT 0,
                    confirmed_count INTEGER NOT NULL DEFAULT 0,
                    missing_count INTEGER NOT NULL DEFAULT 0,
                    wrong_room_count INTEGER NOT NULL DEFAULT 0,
                    discrepancy_count INTEGER NOT NULL DEFAULT 0,
                    notes TEXT NOT NULL DEFAULT '',
                    started_at TEXT NOT NULL,
                    completed_at TEXT NOT NULL DEFAULT ''
                );

                CREATE TABLE IF NOT EXISTS inspection_items (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    session_id INTEGER NOT NULL,
                    item_id INTEGER NULL,
                    item_code TEXT NOT NULL,
                    item_name TEXT NOT NULL,
                    expected_room TEXT NOT NULL DEFAULT '',
                    actual_room TEXT NOT NULL DEFAULT '',
                    expected_qty INTEGER NOT NULL DEFAULT 1,
                    actual_qty INTEGER NOT NULL DEFAULT 1,
                    expected_condition TEXT NOT NULL DEFAULT 'კარგი',
                    actual_condition TEXT NOT NULL DEFAULT 'კარგი',
                    state TEXT NOT NULL DEFAULT 'pending',
                    confirmed_at TEXT NOT NULL DEFAULT '',
                    note TEXT NOT NULL DEFAULT ''
                );
                CREATE INDEX IF NOT EXISTS idx_insp_sess ON inspection_items(session_id);
                CREATE INDEX IF NOT EXISTS idx_insp_code ON inspection_items(item_code);

                CREATE TABLE IF NOT EXISTS item_photos (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    item_id INTEGER NOT NULL,
                    item_code TEXT NOT NULL,
                    filename TEXT NOT NULL,
                    original_name TEXT NOT NULL DEFAULT '',
                    size_bytes INTEGER NOT NULL DEFAULT 0,
                    uploaded_by TEXT NOT NULL DEFAULT '',
                    created_at TEXT NOT NULL
                );
                CREATE INDEX IF NOT EXISTS idx_photo_item ON item_photos(item_id);

                CREATE TABLE IF NOT EXISTS login_attempts (
                    attempt_key TEXT PRIMARY KEY,
                    failures INTEGER NOT NULL DEFAULT 0,
                    locked_until INTEGER NOT NULL DEFAULT 0,
                    last_attempt INTEGER NOT NULL DEFAULT 0
                );

                CREATE TABLE IF NOT EXISTS audit_logs (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    item_id INTEGER NULL,
                    item_code TEXT NOT NULL DEFAULT '',
                    action TEXT NOT NULL,
                    user_name TEXT NOT NULL DEFAULT 'admin',
                    summary TEXT NOT NULL DEFAULT '',
                    changes_json TEXT NOT NULL DEFAULT '{}',
                    created_at TEXT NOT NULL
                );

                CREATE INDEX IF NOT EXISTS idx_audit_code ON audit_logs(item_code);
                CREATE INDEX IF NOT EXISTS idx_audit_item ON audit_logs(item_id);
                CREATE INDEX IF NOT EXISTS idx_audit_created ON audit_logs(created_at DESC);
            ");
        }

        self::ensureColumn($pdo, $driver, 'users', 'email', "VARCHAR(200) NOT NULL DEFAULT ''", "TEXT NOT NULL DEFAULT ''");
        self::ensureColumn($pdo, $driver, 'users', 'role', "VARCHAR(32) NOT NULL DEFAULT 'admin'", "TEXT NOT NULL DEFAULT 'admin'");
        self::ensureColumn($pdo, $driver, 'catalog_options', 'archived', "TINYINT NOT NULL DEFAULT 0", "INTEGER NOT NULL DEFAULT 0");

        // Seed default admin user if users table is empty
        $userCount = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        if ($userCount === 0) {
            $now = date('Y-m-d H:i:s');
            $stmt = $pdo->prepare('INSERT INTO users (username, password_hash, display_name, created_at, updated_at) VALUES (?, ?, ?, ?, ?)');
            $stmt->execute([
                $cfg['default_admin_username'] ?? 'admin',
                password_hash($cfg['default_admin_password'] ?? 'euro2000', PASSWORD_DEFAULT),
                $cfg['default_admin_display_name'] ?? 'ადმინისტრატორი',
                $now,
                $now,
            ]);
        }

        // Seed initial items from CSV if items table is empty
        $itemCount = (int)$pdo->query('SELECT COUNT(*) FROM items')->fetchColumn();
        if ($itemCount === 0 && !empty($cfg['seed_csv_path']) && is_file($cfg['seed_csv_path'])) {
            self::seedFromCsv($pdo, $cfg['seed_csv_path']);
        }

        // Ensure helpful default catalog options exist
        $optCount = (int)$pdo->query('SELECT COUNT(*) FROM catalog_options')->fetchColumn();
        if ($optCount === 0) {
            $defaults = [
                ['condition', 'კარგი'],
                ['condition', 'ახალი'],
                ['condition', 'საშუალო'],
                ['condition', 'დაზიანებული'],
                ['condition', 'სარემონტო'],
                ['status', 'გამოყენებაში'],
                ['status', 'საწყობში'],
                ['status', 'მცირეფასიანი მარაგები'],
                ['status', 'რემონტში'],
                ['status', 'ჩამოწერილი'],
                ['room', '200 - დირექცია'], ['room', '201 - კანცელარია'], ['room', '202 - სააქტო დარბაზი'], ['room', '203 - ბუღალტერია'],
                ['room', '204 - მუსიკა'], ['room', '205 - არქივი'], ['room', '206 - ხელოვნება'], ['room', '207 - საკლასო ოთახი'],
                ['room', '208 - საკლასო ოთახი'], ['room', '209 - საკლასო ოთახი'], ['room', '210 - საკლასო ოთახი'], ['room', '211 - საკლასო ოთახი'], ['room', '212 - საკლასო ოთახი'],
                ['room', '300 - ვერანდა'], ['room', '301 - საკლასო ოთახი'], ['room', '302 - საკლასო ოთახი'], ['room', '303 - საკლასო ოთახი'],
                ['room', '304 - საკლასო ოთახი'], ['room', '305 - საკლასო ოთახი'], ['room', '306 - საკლასო ოთახი'], ['room', '307 - დაწყებითების სამასწავლებლო'],
                ['room', '308 - საკლასო ოთახი'], ['room', '309 - საკლასო ოთახი'], ['room', '310 - საკლასო ოთახი'], ['room', '311 - საკლასო ოთახი'], ['room', '312 - საკლასო ოთახი'],
                ['room', '400 - ფსიქოლოგი'], ['room', '401 - საკლასო ოთახი'], ['room', '402 - საკლასო ოთახი'], ['room', '403 - საკლასო ოთახი'],
                ['room', '404 - საკლასო ოთახი'], ['room', '405 - საკლასო ოთახი'], ['room', '406 - საკლასო ოთახი'], ['room', '407 - ექიმი'],
                ['room', '408 - საკლასო ოთახი'], ['room', '409 - საკლასო ოთახი'], ['room', '410 - საკლასო ოთახი'], ['room', '411 - საკლასო ოთახი'], ['room', '412 - საკლასო ოთახი'],
                ['room', '500 - ხარისხის მართვა'], ['room', '501 - საკლასო ოთახი'], ['room', '502 - საკლასო ოთახი'], ['room', '503 - საკლასო ოთახი'],
                ['room', '504 - საკლასო ოთახი'], ['room', '505 - საკლასო ოთახი'], ['room', '506 - საკლასო ოთახი'], ['room', '507 - საკლასო ოთახი'],
                ['room', '508 - საკლასო ოთახი'], ['room', '509 - საკლასო ოთახი'], ['room', '510 - საკლასო ოთახი'], ['room', '511 - საკლასო ოთახი'], ['room', '512 - საკლასო ოთახი'],
                ['room', '600 - მოსწავლის მხარდამჭ.სამსახ.'], ['room', '601 - სამასწავლებლო (საბაზო,საშუალო)'], ['room', '602 - საკლასო ოთახი'], ['room', '603 - საკლასო ოთახი'],
                ['room', '604 - საკლასო ოთახი'], ['room', '605 - საკლასო ოთახი'], ['room', '606 - საკლასო ოთახი'], ['room', '607 - საკლასო ოთახი'],
                ['room', '608 - საკლასო ოთახი'], ['room', '609 - საკლასო ოთახი'], ['room', '610 - საკლასო ოთახი'], ['room', '611 - საკლასო ოთახი'], ['room', '612 - საკლასო ოთახი'],
                ['room', '700 - საკლასო ოთახი'], ['room', '701 - ბიბლიოთეკა'], ['room', '702 - საკლასო ოთახი'], ['room', '703 - საკლასო ოთახი'],
                ['room', '704 - საკლასო ოთახი'], ['room', '705 - საკლასო ოთახი'], ['room', '706 - საკლასო ოთახი'], ['room', '707 - საკლასო ოთახი'],
                ['room', '708 - საკლასო ოთახი'], ['room', '709 - საკლასო ოთახი'], ['room', '710 - საკლასო ოთახი'], ['room', '711 - საკლასო ოთახი'], ['room', '712 - მათემატიკის კათედრა'],
                ['room', '800 - საკლასო ოთახი'], ['room', '801 - დარბაზი (ცეკვა,სპორტი)'], ['room', '802 - საკლასო ოთახი'], ['room', '803 - საკლასო ოთახი'],
                ['room', '804 - საკლასო ოთახი'], ['room', '805 - საკლასო ოთახი'], ['room', '806 - საკლასო ოთახი'], ['room', '807 - საკლასო ოთახი'],
                ['room', '808 - საკლასო ოთახი'], ['room', '809 - ქ.მარინას კაბინეტი'], ['room', '810 - საკლასო ოთახი'], ['room', '811 - საკლასო ოთახი'], ['room', '812 - ინფორმატიკის ოთახი'],
                ['room', '901 - ბიოლოგია, ქიმია, ფიზიკა'], ['room', '902 - სპორტის ოთახი'], ['room', '908 - ინფორმატიკის ოთახი'], ['room', '909 - ბიჭების კაბინეტი'],
                ['room', 'საწყობის ოთახი'], ['room', 'მცირე ფასიანი მატერიალური მარაგის ოთახი'], ['room', 'ჩამოსაწერი'], ['room', 'ჩამოწერილი'],
            ];
            $ins = $pdo->prepare(
                $driver === 'mysql'
                    ? 'INSERT IGNORE INTO catalog_options (category, value) VALUES (?, ?)'
                    : 'INSERT OR IGNORE INTO catalog_options (category, value) VALUES (?, ?)'
            );
            foreach ($defaults as [$cat, $val]) {
                $ins->execute([$cat, $val]);
            }
        }
    }

    public static function seedFromCsv(PDO $pdo, string $csvPath): int
    {
        $rows = SimpleXlsxCsv::parseCsvFile($csvPath);
        if (count($rows) <= 1) {
            return 0;
        }
        $now = date('Y-m-d H:i:s');
        $driver = self::getConfig()['db_driver'] ?? 'sqlite';
        $sql = $driver === 'mysql'
            ? 'INSERT IGNORE INTO items (item_code, name, room, quantity, `condition`, status, last_check_date, description, responsible_person, registration_date, archive_status, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            : 'INSERT OR IGNORE INTO items (item_code, name, room, quantity, "condition", status, last_check_date, description, responsible_person, registration_date, archive_status, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare($sql);
            $inserted = 0;
            foreach ($rows as $idx => $r) {
                if ($idx === 0) {
                    continue; // header
                }
                $code = trim($r[0] ?? '');
                if ($code === '') {
                    continue;
                }
                $qty = is_numeric($r[3] ?? '') ? max(0, (int)$r[3]) : 1;
                $stmt->execute([
                    $code,
                    trim($r[1] ?? ''),
                    trim($r[2] ?? ''),
                    $qty,
                    trim($r[4] ?? '') ?: 'კარგი',
                    trim($r[5] ?? '') ?: 'საწყობში',
                    trim($r[6] ?? ''),
                    trim($r[7] ?? ''),
                    trim($r[8] ?? ''),
                    trim($r[9] ?? ''),
                    trim($r[10] ?? '') ?: 'აქტიური',
                    $now,
                ]);
                $inserted++;
            }
            $pdo->commit();
            self::logAudit(null, 'SYSTEM', 'იმპორტი', 'სისტემა', "საწყისი ბაზის ჩატვირთვა: {$inserted} ნივთი", []);
            return $inserted;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public static function georgianNow(): string
    {
        $months = [
            1 => 'იან.',
            2 => 'თებ.',
            3 => 'მარ.',
            4 => 'აპრ.',
            5 => 'მაი.',
            6 => 'ივნ.',
            7 => 'ივლ.',
            8 => 'აგვ.',
            9 => 'სექ.',
            10 => 'ოქტ.',
            11 => 'ნოე.',
            12 => 'დეკ.',
        ];
        $d = (int)date('j');
        $m = $months[(int)date('n')] ?? '';
        $y = date('Y');
        $hm = date('H:i');
        return "{$d} {$m} {$y}, {$hm}";
    }

    /**
     * Convert Georgian Mtavruli (uppercase) characters to Mkhedruli so search always matches
     */
    public static function normalizeGeorgianSearch(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        return preg_replace_callback('/[\x{1C90}-\x{1CBA}]/u', function ($m) {
            $cp = mb_ord($m[0], 'UTF-8');
            return mb_chr($cp - 0x1C90 + 0x10D0, 'UTF-8');
        }, $text) ?? $text;
    }

    /**
     * Compute next available EUR-XXXXXX item code
     */
    public static function nextItemCode(PDO $pdo, int $offset = 0): string
    {
        $stmt = $pdo->query("SELECT item_code FROM items WHERE item_code LIKE 'EUR-%' ORDER BY LENGTH(item_code) DESC, item_code DESC LIMIT 1");
        $last = $stmt ? (string)$stmt->fetchColumn() : '';
        $num = 0;
        if (preg_match('/^EUR-(\d+)$/i', $last, $m)) {
            $num = (int)$m[1];
        } else {
            $total = (int)$pdo->query('SELECT COUNT(*) FROM items')->fetchColumn();
            $num = $total;
        }
        return sprintf('EUR-%06d', $num + 1 + $offset);
    }

    public static function normalizeCodeBound(string $code): string
    {
        $c = strtoupper(trim($code));
        if ($c === '') {
            return '';
        }
        if (preg_match('/^\d+$/', $c)) {
            return sprintf('EUR-%06d', (int)$c);
        }
        if (preg_match('/^EUR-?(\d+)$/', $c, $m)) {
            return sprintf('EUR-%06d', (int)$m[1]);
        }
        return $c;
    }

    public static function logAudit(?int $itemId, string $itemCode, string $action, string $userName, string $summary, array $changes = []): void
    {
        $pdo = self::conn();
        $stmt = $pdo->prepare('
            INSERT INTO audit_logs (item_id, item_code, action, user_name, summary, changes_json, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute([
            $itemId,
            $itemCode,
            $action,
            $userName,
            $summary,
            json_encode($changes, JSON_UNESCAPED_UNICODE),
            date('Y-m-d H:i:s'),
        ]);
    }

    public static function registerCatalogValue(PDO $pdo, string $category, string $value): void
    {
        $v = trim($value);
        if ($v === '') {
            return;
        }
        $driver = self::getConfig()['db_driver'] ?? 'sqlite';
        $sql = $driver === 'mysql'
            ? 'INSERT IGNORE INTO catalog_options (category, value) VALUES (?, ?)'
            : 'INSERT OR IGNORE INTO catalog_options (category, value) VALUES (?, ?)';
        $pdo->prepare($sql)->execute([$category, $v]);
    }

    private static function ensureColumn(PDO $pdo, string $driver, string $table, string $column, string $mysqlDef, string $sqliteDef): void
    {
        if ($driver === 'mysql') {
            $stmt = $pdo->prepare("SHOW COLUMNS FROM `{$table}` LIKE ?");
            $stmt->execute([$column]);
            if (!$stmt->fetch()) {
                $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$mysqlDef}");
            }
        } else {
            $cols = $pdo->query("PRAGMA table_info({$table})")->fetchAll();
            $exists = false;
            foreach ($cols as $c) {
                if (($c['name'] ?? '') === $column) {
                    $exists = true;
                    break;
                }
            }
            if (!$exists) {
                $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$sqliteDef}");
            }
        }
    }

    public static function dbVersionHash(PDO $pdo): string
    {
        $row = $pdo->query('SELECT COUNT(*) AS c, COALESCE(MAX(id), 0) AS mid, COALESCE(MAX(updated_at), "") AS mu FROM items')->fetch();
        return sha1(($row['c'] ?? 0) . '|' . ($row['mid'] ?? 0) . '|' . ($row['mu'] ?? ''));
    }

    public static function logTransfer(?int $itemId, string $itemCode, string $itemName, string $fromRoom, string $toRoom, string $comment, string $userName): void
    {
        $pdo = self::conn();
        $stmt = $pdo->prepare('
            INSERT INTO transfers (item_id, item_code, item_name, from_room, to_room, comment, user_name, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute([
            $itemId,
            $itemCode,
            $itemName,
            $fromRoom,
            $toRoom,
            $comment,
            $userName,
            date('Y-m-d H:i:s'),
        ]);
    }

    public static function ensurePhotosDir(): string
    {
        $cfg = self::getConfig();
        $dir = $cfg['photos_dir'] ?? (__DIR__ . '/../data/photos');
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        return $dir;
    }
}
