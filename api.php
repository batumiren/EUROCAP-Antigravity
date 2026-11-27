<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/db.php';

$cfg = InventoryDB::getConfig();

$sessionLifetime = (int)($cfg['session_lifetime'] ?? 28800);

// Configure secure PHP session (8-hour expiration)
if (session_status() === PHP_SESSION_NONE) {
    session_name($cfg['session_name'] ?? 'euro2000_inv_sess');
    ini_set('session.gc_maxlifetime', (string)$sessionLifetime);
    session_set_cookie_params([
        'lifetime' => $sessionLifetime,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(24));
}

function checkSessionExpiry(int $lifetime): bool
{
    if (empty($_SESSION['user_id'])) {
        return false;
    }
    $now = time();
    $loginAt = (int)($_SESSION['login_at'] ?? $now);
    $lastAct = (int)($_SESSION['last_activity'] ?? $now);
    if (($now - $loginAt) > $lifetime || ($now - $lastAct) > $lifetime) {
        $_SESSION = [];
        return true;
    }
    $_SESSION['last_activity'] = $now;
    return false;
}

function jsonResponse(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function getJsonBody(): array
{
    $raw = file_get_contents('php://input');
    if (!$raw) {
        return $_POST;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : $_POST;
}

function requireAuth(): array
{
    global $sessionLifetime;
    if (checkSessionExpiry($sessionLifetime) || empty($_SESSION['user_id'])) {
        jsonResponse(['ok' => false, 'error' => 'სესია ამოიწურა ან არ ხართ ავტორიზებული.', 'unauthenticated' => true], 401);
    }
    return [
        'id' => (int)$_SESSION['user_id'],
        'username' => (string)($_SESSION['username'] ?? 'admin'),
        'display_name' => (string)($_SESSION['display_name'] ?? 'ადმინისტრატორი'),
        'email' => (string)($_SESSION['email'] ?? ''),
        'role' => (string)($_SESSION['role'] ?? 'admin'),
    ];
}

function requireAdmin(array $user): void
{
    if (($user['role'] ?? 'admin') !== 'admin') {
        jsonResponse(['ok' => false, 'error' => 'ამ მოქმედებისთვის საჭიროა ადმინისტრატორის უფლებები.'], 403);
    }
}

function verifyCsrf(array $body = []): void
{
    $headerToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $bodyToken = (string)($body['csrf_token'] ?? ($_POST['csrf_token'] ?? ''));
    $token = $headerToken !== '' ? $headerToken : $bodyToken;
    if ($token === '' || !hash_equals((string)$_SESSION['csrf_token'], $token)) {
        jsonResponse(['ok' => false, 'error' => 'უსაფრთხოების ტოკენი არასწორია. გთხოვთ განაახლოთ გვერდი.'], 403);
    }
}

function qCol(string $col, string $driver): string
{
    if ($col === 'condition') {
        return $driver === 'mysql' ? '`condition`' : '"condition"';
    }
    return $col;
}

function collectMeta(PDO $pdo, string $driver): array
{
    $catRows = $pdo->query('SELECT category, value, COALESCE(archived, 0) AS archived FROM catalog_options ORDER BY value ASC')->fetchAll();
    $byCat = [
        'room' => [],
        'condition' => [],
        'status' => [],
        'responsible_person' => [],
    ];
    $archivedRooms = [];
    foreach ($catRows as $r) {
        $c = $r['category'];
        $v = trim((string)$r['value']);
        if ($v === '' || !isset($byCat[$c])) {
            continue;
        }
        if ($c === 'room' && (int)$r['archived'] === 1) {
            $archivedRooms[$v] = true;
        } else {
            $byCat[$c][$v] = true;
        }
    }

    $condCol = qCol('condition', $driver);
    foreach (['room' => 'room', 'condition' => $condCol, 'status' => 'status', 'responsible_person' => 'responsible_person'] as $key => $colSql) {
        $vals = $pdo->query("SELECT DISTINCT {$colSql} AS val FROM items WHERE {$colSql} != '' ORDER BY {$colSql} ASC")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($vals as $v) {
            $vt = trim((string)$v);
            if ($vt !== '') {
                if ($key === 'room' && isset($archivedRooms[$vt])) {
                    continue;
                }
                $byCat[$key][$vt] = true;
            }
        }
    }

    $archVals = ['აქტიური' => true, 'არქივირებული' => true];
    foreach ($pdo->query("SELECT DISTINCT archive_status FROM items WHERE archive_status != ''")->fetchAll(PDO::FETCH_COLUMN) as $av) {
        $archVals[trim((string)$av)] = true;
    }

    $rooms = array_keys($byCat['room']);
    sort($rooms, SORT_STRING);
    $persons = array_keys($byCat['responsible_person']);
    sort($persons, SORT_STRING);
    $archRoomList = array_keys($archivedRooms);
    sort($archRoomList, SORT_STRING);

    return [
        'rooms' => $rooms,
        'archived_rooms' => $archRoomList,
        'conditions' => array_keys($byCat['condition']),
        'statuses' => array_keys($byCat['status']),
        'responsible_persons' => $persons,
        'archive_statuses' => array_keys($archVals),
        'next_code' => InventoryDB::nextItemCode($pdo),
        'georgian_now' => InventoryDB::georgianNow(),
    ];
}

function computeDashboard(PDO $pdo, string $driver): array
{
    $condCol = qCol('condition', $driver);

    $kpis = $pdo->query("
        SELECT
            COUNT(*) AS total_all,
            SUM(CASE WHEN archive_status = 'აქტიური' THEN 1 ELSE 0 END) AS total_active,
            SUM(CASE WHEN archive_status != 'აქტიური' THEN 1 ELSE 0 END) AS total_archived,
            SUM(CASE WHEN archive_status = 'აქტიური' THEN quantity ELSE 0 END) AS active_quantity,
            SUM(CASE WHEN archive_status = 'აქტიური' AND status = 'გამოყენებაში' THEN 1 ELSE 0 END) AS in_use,
            SUM(CASE WHEN archive_status = 'აქტიური' AND status = 'საწყობში' THEN 1 ELSE 0 END) AS in_storage,
            SUM(CASE WHEN archive_status = 'აქტიური' AND status = 'მცირეფასიანი მარაგები' THEN 1 ELSE 0 END) AS low_value,
            SUM(CASE WHEN archive_status = 'აქტიური' AND ({$condCol} = 'დაზიანებული' OR room = 'ჩამოსაწერი' OR status = 'ჩამოწერილი') THEN 1 ELSE 0 END) AS damaged_or_writeoff,
            SUM(CASE WHEN archive_status = 'აქტიური' AND last_check_date != '' THEN 1 ELSE 0 END) AS checked_count,
            SUM(CASE WHEN archive_status = 'აქტიური' AND responsible_person != '' THEN 1 ELSE 0 END) AS assigned_count
        FROM items
    ")->fetch();

    $byRoom = $pdo->query("
        SELECT
            CASE WHEN room = '' THEN '(უთითებელი)' ELSE room END AS label,
            room AS raw_value,
            COUNT(*) AS count,
            SUM(quantity) AS total_qty,
            SUM(CASE WHEN {$condCol} = 'დაზიანებული' THEN 1 ELSE 0 END) AS damaged_count
        FROM items
        WHERE archive_status = 'აქტიური'
        GROUP BY room
        ORDER BY count DESC, room ASC
    ")->fetchAll();

    $byStatus = $pdo->query("
        SELECT status AS label, COUNT(*) AS count
        FROM items
        WHERE archive_status = 'აქტიური'
        GROUP BY status
        ORDER BY count DESC
    ")->fetchAll();

    $byCondition = $pdo->query("
        SELECT {$condCol} AS label, COUNT(*) AS count
        FROM items
        WHERE archive_status = 'აქტიური'
        GROUP BY {$condCol}
        ORDER BY count DESC
    ")->fetchAll();

    $topNames = $pdo->query("
        SELECT name AS label, COUNT(*) AS count, SUM(quantity) AS total_qty
        FROM items
        WHERE archive_status = 'აქტიური'
        GROUP BY name
        ORDER BY count DESC
        LIMIT 15
    ")->fetchAll();

    $recentLogs = $pdo->query("
        SELECT id, item_id, item_code, action, user_name, summary, changes_json, created_at
        FROM audit_logs
        ORDER BY id DESC
        LIMIT 12
    ")->fetchAll();

    return [
        'kpis' => array_map(fn($v) => (int)($v ?? 0), $kpis ?: []),
        'by_room' => $byRoom,
        'by_status' => $byStatus,
        'by_condition' => $byCondition,
        'top_names' => $topNames,
        'recent_logs' => $recentLogs,
    ];
}

/**
 * Build WHERE clause & parameters from filter inputs
 */
function buildItemsWhere(array $params, string $driver): array
{
    $condCol = qCol('condition', $driver);
    $where = [];
    $bind = [];

    $arch = trim((string)($params['archive_status'] ?? 'აქტიური'));
    if ($arch !== '' && $arch !== 'all') {
        $where[] = 'archive_status = ?';
        $bind[] = $arch;
    }

    $room = (string)($params['room'] ?? '');
    if ($room !== '') {
        if ($room === '__empty__') {
            $where[] = "room = ''";
        } else {
            $where[] = 'room = ?';
            $bind[] = $room;
        }
    }

    $condition = (string)($params['condition'] ?? '');
    if ($condition !== '') {
        $where[] = "{$condCol} = ?";
        $bind[] = $condition;
    }

    $status = (string)($params['status'] ?? '');
    if ($status !== '') {
        $where[] = 'status = ?';
        $bind[] = $status;
    }

    $resp = (string)($params['responsible_person'] ?? '');
    if ($resp !== '') {
        if ($resp === '__empty__') {
            $where[] = "responsible_person = ''";
        } elseif ($resp === '__assigned__') {
            $where[] = "responsible_person != ''";
        } else {
            $where[] = 'responsible_person = ?';
            $bind[] = $resp;
        }
    }

    $checkedState = (string)($params['checked_state'] ?? '');
    if ($checkedState === 'checked') {
        $where[] = "last_check_date != ''";
    } elseif ($checkedState === 'unchecked') {
        $where[] = "last_check_date = ''";
    }

    $codeFrom = InventoryDB::normalizeCodeBound((string)($params['code_from'] ?? ''));
    $codeTo = InventoryDB::normalizeCodeBound((string)($params['code_to'] ?? ''));
    if ($codeFrom !== '') {
        $where[] = 'item_code >= ?';
        $bind[] = $codeFrom;
    }
    if ($codeTo !== '') {
        $where[] = 'item_code <= ?';
        $bind[] = $codeTo;
    }

    $q = InventoryDB::normalizeGeorgianSearch((string)($params['q'] ?? ''));
    if ($q !== '') {
        // Support inline range syntax e.g. "EUR-000005..EUR-000030" or "EUR-000005 - EUR-000030"
        if (preg_match('/^(EUR-?\d+|\d+)\s*(?:\.\.|-|—)\s*(EUR-?\d+|\d+)$/i', $q, $rm)) {
            $b1 = InventoryDB::normalizeCodeBound($rm[1]);
            $b2 = InventoryDB::normalizeCodeBound($rm[2]);
            if ($b1 > $b2) {
                [$b1, $b2] = [$b2, $b1];
            }
            $where[] = '(item_code >= ? AND item_code <= ?)';
            $bind[] = $b1;
            $bind[] = $b2;
        } else {
            $like = '%' . $q . '%';
            $where[] = '(item_code LIKE ? OR name LIKE ? OR room LIKE ? OR description LIKE ? OR responsible_person LIKE ? OR registration_date LIKE ? OR last_check_date LIKE ?)';
            array_push($bind, $like, $like, $like, $like, $like, $like, $like);
        }
    }

    $sql = count($where) > 0 ? ('WHERE ' . implode(' AND ', $where)) : '';
    return [$sql, $bind];
}

try {
    $pdo = InventoryDB::conn();
    $driver = $cfg['db_driver'] ?? 'sqlite';
    $action = (string)($_GET['action'] ?? 'boot');

    if ($action === 'boot') {
        if (checkSessionExpiry($sessionLifetime) || empty($_SESSION['user_id'])) {
            jsonResponse([
                'ok' => true,
                'authenticated' => false,
                'school_name' => $cfg['school_name'],
                'portal_title' => $cfg['portal_title'],
                'csrf_token' => $_SESSION['csrf_token'],
            ]);
        }
        $user = requireAuth();
        jsonResponse([
            'ok' => true,
            'authenticated' => true,
            'school_name' => $cfg['school_name'],
            'portal_title' => $cfg['portal_title'],
            'user' => $user,
            'csrf_token' => $_SESSION['csrf_token'],
            'meta' => collectMeta($pdo, $driver),
            'dashboard' => computeDashboard($pdo, $driver),
        ]);
    }

    if ($action === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = getJsonBody();
        $username = trim((string)($body['username'] ?? ''));
        $password = (string)($body['password'] ?? '');

        if ($username === '' || $password === '') {
            jsonResponse(['ok' => false, 'error' => 'შეიყვანეთ მომხმარებელი და პაროლი.'], 400);
        }

        // Login rate-limit protection (5 failed attempts -> 5-minute lock)
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'local');
        $attemptKey = sha1($ip . '|' . strtolower($username));
        $attStmt = $pdo->prepare('SELECT failures, locked_until FROM login_attempts WHERE attempt_key = ?');
        $attStmt->execute([$attemptKey]);
        $att = $attStmt->fetch();
        $nowTs = time();
        if ($att && (int)$att['locked_until'] > $nowTs) {
            $waitSec = (int)$att['locked_until'] - $nowTs;
            $waitMin = (int)ceil($waitSec / 60);
            jsonResponse(['ok' => false, 'error' => "ძალიან ბევრი წარუმატებელი მცდელობა. სცადეთ {$waitMin} წუთში."], 429);
        }

        $stmt = $pdo->prepare('SELECT * FROM users WHERE username = ? LIMIT 1');
        $stmt->execute([$username]);
        $u = $stmt->fetch();

        if (!$u || !password_verify($password, $u['password_hash'])) {
            $failures = $att ? ((int)$att['failures'] + 1) : 1;
            $lockedUntil = $failures >= 5 ? ($nowTs + 300) : 0;
            $upAtt = $pdo->prepare(
                $driver === 'mysql'
                    ? 'INSERT INTO login_attempts (attempt_key, failures, locked_until, last_attempt) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE failures = VALUES(failures), locked_until = VALUES(locked_until), last_attempt = VALUES(last_attempt)'
                    : 'INSERT INTO login_attempts (attempt_key, failures, locked_until, last_attempt) VALUES (?, ?, ?, ?) ON CONFLICT(attempt_key) DO UPDATE SET failures = excluded.failures, locked_until = excluded.locked_until, last_attempt = excluded.last_attempt'
            );
            $upAtt->execute([$attemptKey, $failures, $lockedUntil, $nowTs]);
            jsonResponse(['ok' => false, 'error' => 'მომხმარებლის სახელი ან პაროლი არასწორია.'], 401);
        }

        $pdo->prepare('DELETE FROM login_attempts WHERE attempt_key = ?')->execute([$attemptKey]);

        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$u['id'];
        $_SESSION['username'] = (string)$u['username'];
        $_SESSION['display_name'] = (string)$u['display_name'];
        $_SESSION['email'] = (string)($u['email'] ?? '');
        $_SESSION['role'] = (string)($u['role'] ?? 'admin');
        $_SESSION['login_at'] = $nowTs;
        $_SESSION['last_activity'] = $nowTs;
        $_SESSION['csrf_token'] = bin2hex(random_bytes(24));

        jsonResponse([
            'ok' => true,
            'authenticated' => true,
            'user' => [
                'id' => (int)$u['id'],
                'username' => (string)$u['username'],
                'display_name' => (string)$u['display_name'],
                'email' => (string)($u['email'] ?? ''),
                'role' => (string)($u['role'] ?? 'admin'),
            ],
            'csrf_token' => $_SESSION['csrf_token'],
            'meta' => collectMeta($pdo, $driver),
            'dashboard' => computeDashboard($pdo, $driver),
        ]);
    }

    if ($action === 'logout' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], (bool)$p['secure'], (bool)$p['httponly']);
        }
        session_destroy();
        jsonResponse(['ok' => true]);
    }

    // All endpoints below require authentication
    $user = requireAuth();

    if ($action === 'change_credentials' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = getJsonBody();
        verifyCsrf($body);

        $currentPassword = (string)($body['current_password'] ?? '');
        $newUsername = trim((string)($body['new_username'] ?? $user['username']));
        $newDisplayName = trim((string)($body['new_display_name'] ?? $user['display_name']));
        $newEmail = trim((string)($body['new_email'] ?? $user['email']));
        $newPassword = (string)($body['new_password'] ?? '');

        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$user['id']]);
        $dbUser = $stmt->fetch();

        if (!$dbUser || !password_verify($currentPassword, $dbUser['password_hash'])) {
            jsonResponse(['ok' => false, 'error' => 'მიმდინარე პაროლი არასწორია.'], 400);
        }
        if ($newUsername === '') {
            jsonResponse(['ok' => false, 'error' => 'მომხმარებლის სახელი არ შეიძლება იყოს ცარიელი.'], 400);
        }

        $chk = $pdo->prepare('SELECT id FROM users WHERE username = ? AND id != ?');
        $chk->execute([$newUsername, $user['id']]);
        if ($chk->fetch()) {
            jsonResponse(['ok' => false, 'error' => 'ეს მომხმარებლის სახელი უკვე დაკავებულია.'], 400);
        }

        $hash = $newPassword !== '' ? password_hash($newPassword, PASSWORD_DEFAULT) : $dbUser['password_hash'];
        $upd = $pdo->prepare('UPDATE users SET username = ?, display_name = ?, email = ?, password_hash = ?, updated_at = ? WHERE id = ?');
        $upd->execute([$newUsername, $newDisplayName ?: $newUsername, $newEmail, $hash, date('Y-m-d H:i:s'), $user['id']]);

        $_SESSION['username'] = $newUsername;
        $_SESSION['display_name'] = $newDisplayName ?: $newUsername;
        $_SESSION['email'] = $newEmail;

        InventoryDB::logAudit(null, 'AUTH', 'პარამეტრები', $newDisplayName ?: $newUsername, 'მომხმარებლის პროფილი განახლდა', []);

        jsonResponse([
            'ok' => true,
            'user' => [
                'id' => $user['id'],
                'username' => $newUsername,
                'display_name' => $_SESSION['display_name'],
                'email' => $newEmail,
                'role' => $user['role'],
            ],
        ]);
    }

    if ($action === 'users_list') {
        requireAdmin($user);
        $rows = $pdo->query('SELECT id, username, display_name, email, role, created_at, updated_at FROM users ORDER BY id ASC')->fetchAll();
        jsonResponse(['ok' => true, 'users' => $rows]);
    }

    if ($action === 'user_save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        requireAdmin($user);
        $body = getJsonBody();
        verifyCsrf($body);

        $uid = (int)($body['id'] ?? 0);
        $uname = trim((string)($body['username'] ?? ''));
        $dname = trim((string)($body['display_name'] ?? ''));
        $email = trim((string)($body['email'] ?? ''));
        $role = in_array((string)($body['role'] ?? 'inspector'), ['admin', 'inspector'], true) ? (string)$body['role'] : 'inspector';
        $pw = (string)($body['password'] ?? '');

        if ($uname === '') {
            jsonResponse(['ok' => false, 'error' => 'მომხმარებლის სახელი სავალდებულოა.'], 400);
        }
        $now = date('Y-m-d H:i:s');

        if ($uid > 0) {
            $chk = $pdo->prepare('SELECT id FROM users WHERE username = ? AND id != ?');
            $chk->execute([$uname, $uid]);
            if ($chk->fetch()) {
                jsonResponse(['ok' => false, 'error' => 'ეს მომხმარებლის სახელი უკვე დაკავებულია.'], 400);
            }
            if ($pw !== '') {
                $pdo->prepare('UPDATE users SET username = ?, display_name = ?, email = ?, role = ?, password_hash = ?, updated_at = ? WHERE id = ?')
                    ->execute([$uname, $dname ?: $uname, $email, $role, password_hash($pw, PASSWORD_DEFAULT), $now, $uid]);
            } else {
                $pdo->prepare('UPDATE users SET username = ?, display_name = ?, email = ?, role = ?, updated_at = ? WHERE id = ?')
                    ->execute([$uname, $dname ?: $uname, $email, $role, $now, $uid]);
            }
        } else {
            if (strlen($pw) < 4) {
                jsonResponse(['ok' => false, 'error' => 'ახალი მომხმარებლის პაროლი უნდა შედგებოდეს მინიმუმ 4 სიმბოლოსგან.'], 400);
            }
            $chk = $pdo->prepare('SELECT id FROM users WHERE username = ?');
            $chk->execute([$uname]);
            if ($chk->fetch()) {
                jsonResponse(['ok' => false, 'error' => 'ეს მომხმარებლის სახელი უკვე არსებობს.'], 400);
            }
            $pdo->prepare('INSERT INTO users (username, password_hash, display_name, email, role, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$uname, password_hash($pw, PASSWORD_DEFAULT), $dname ?: $uname, $email, $role, $now, $now]);
        }

        $rows = $pdo->query('SELECT id, username, display_name, email, role, created_at, updated_at FROM users ORDER BY id ASC')->fetchAll();
        jsonResponse(['ok' => true, 'users' => $rows]);
    }

    if ($action === 'user_delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        requireAdmin($user);
        $body = getJsonBody();
        verifyCsrf($body);
        $uid = (int)($body['id'] ?? 0);
        if ($uid === $user['id']) {
            jsonResponse(['ok' => false, 'error' => 'საკუთარი ანგარიშის წაშლა შეუძლებელია.'], 400);
        }
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
        $rows = $pdo->query('SELECT id, username, display_name, email, role, created_at, updated_at FROM users ORDER BY id ASC')->fetchAll();
        jsonResponse(['ok' => true, 'users' => $rows]);
    }

    if ($action === 'dashboard') {
        jsonResponse([
            'ok' => true,
            'dashboard' => computeDashboard($pdo, $driver),
            'meta' => collectMeta($pdo, $driver),
        ]);
    }

    if ($action === 'items') {
        [$whereSql, $bind] = buildItemsWhere($_GET, $driver);
        $condCol = qCol('condition', $driver);
        $grouped = !empty($_GET['grouped']) && $_GET['grouped'] !== '0';

        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = min(500, max(10, (int)($_GET['per_page'] ?? 50)));
        $offset = ($page - 1) * $perPage;

        $cntStmt = $pdo->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(quantity), 0) AS qty_sum FROM items {$whereSql}");
        $cntStmt->execute($bind);
        $totals = $cntStmt->fetch();
        $total = (int)($totals['cnt'] ?? 0);
        $totalQty = (int)($totals['qty_sum'] ?? 0);

        if ($grouped) {
            $gCntStmt = $pdo->prepare("SELECT COUNT(DISTINCT name) FROM items {$whereSql}");
            $gCntStmt->execute($bind);
            $groupTotal = (int)$gCntStmt->fetchColumn();

            $gStmt = $pdo->prepare("
                SELECT
                    name,
                    COUNT(*) AS item_count,
                    COALESCE(SUM(quantity), 0) AS total_quantity,
                    COUNT(DISTINCT room) AS rooms_count,
                    SUM(CASE WHEN {$condCol} = 'დაზიანებული' THEN 1 ELSE 0 END) AS damaged_count,
                    MIN(item_code) AS first_code,
                    MAX(item_code) AS last_code
                FROM items
                {$whereSql}
                GROUP BY name
                ORDER BY item_count DESC, name ASC
                LIMIT {$perPage} OFFSET {$offset}
            ");
            $gStmt->execute($bind);

            jsonResponse([
                'ok' => true,
                'grouped' => true,
                'groups' => $gStmt->fetchAll(),
                'items' => [],
                'total' => $groupTotal,
                'raw_total' => $total,
                'total_quantity' => $totalQty,
                'page' => $page,
                'per_page' => $perPage,
                'total_pages' => max(1, (int)ceil($groupTotal / $perPage)),
            ]);
        }

        $allowedSorts = [
            'id' => 'id',
            'item_code' => 'item_code',
            'name' => 'name',
            'room' => 'room',
            'quantity' => 'quantity',
            'condition' => $condCol,
            'status' => 'status',
            'last_check_date' => 'last_check_date',
            'responsible_person' => 'responsible_person',
            'registration_date' => 'registration_date',
            'archive_status' => 'archive_status',
            'updated_at' => 'updated_at',
        ];
        $sortByKey = (string)($_GET['sort_by'] ?? 'item_code');
        $sortCol = $allowedSorts[$sortByKey] ?? 'item_code';
        $sortDir = strtoupper((string)($_GET['sort_dir'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';

        $orderSql = $sortByKey === 'item_code'
            ? "LENGTH(item_code) {$sortDir}, item_code {$sortDir}"
            : "{$sortCol} {$sortDir}, id ASC";

        $dataStmt = $pdo->prepare("
            SELECT id, item_code, name, room, quantity, {$condCol} AS \"condition\", status, last_check_date, description, responsible_person, registration_date, archive_status, updated_at
            FROM items
            {$whereSql}
            ORDER BY {$orderSql}
            LIMIT {$perPage} OFFSET {$offset}
        ");
        $dataStmt->execute($bind);
        $items = $dataStmt->fetchAll();

        jsonResponse([
            'ok' => true,
            'grouped' => false,
            'items' => $items,
            'total' => $total,
            'total_quantity' => $totalQty,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => max(1, (int)ceil($total / $perPage)),
        ]);
    }

    if ($action === 'item_detail') {
        $condCol = qCol('condition', $driver);
        $id = (int)($_GET['id'] ?? 0);
        $code = trim((string)($_GET['code'] ?? ''));

        if ($id > 0) {
            $stmt = $pdo->prepare("SELECT id, item_code, name, room, quantity, {$condCol} AS \"condition\", status, last_check_date, description, responsible_person, registration_date, archive_status, updated_at FROM items WHERE id = ?");
            $stmt->execute([$id]);
        } else {
            $normCode = InventoryDB::normalizeCodeBound($code);
            $stmt = $pdo->prepare("SELECT id, item_code, name, room, quantity, {$condCol} AS \"condition\", status, last_check_date, description, responsible_person, registration_date, archive_status, updated_at FROM items WHERE UPPER(item_code) = UPPER(?) OR UPPER(item_code) = UPPER(?) LIMIT 1");
            $stmt->execute([$code, $normCode]);
        }

        $item = $stmt->fetch();
        if (!$item) {
            jsonResponse(['ok' => false, 'error' => 'ნივთი ვერ მოიძებნა.'], 404);
        }

        $hStmt = $pdo->prepare('SELECT id, item_id, item_code, action, user_name, summary, changes_json, created_at FROM audit_logs WHERE item_id = ? OR item_code = ? ORDER BY id DESC LIMIT 100');
        $hStmt->execute([(int)$item['id'], $item['item_code']]);
        $history = $hStmt->fetchAll();

        $pStmt = $pdo->prepare('SELECT id, item_id, item_code, original_name, size_bytes, uploaded_by, created_at FROM item_photos WHERE item_id = ? ORDER BY id ASC');
        $pStmt->execute([(int)$item['id']]);
        $photos = $pStmt->fetchAll();

        jsonResponse([
            'ok' => true,
            'item' => $item,
            'history' => $history,
            'photos' => $photos,
        ]);
    }

    if ($action === 'create_item' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        requireAdmin($user);
        $body = getJsonBody();
        verifyCsrf($body);

        $batchCount = min(500, max(1, (int)($body['batch_count'] ?? 1)));
        $name = trim((string)($body['name'] ?? ''));
        if ($name === '') {
            jsonResponse(['ok' => false, 'error' => 'ნივთის დასახელება სავალდებულოა.'], 400);
        }

        $room = trim((string)($body['room'] ?? 'საწყობის ოთახი'));
        $qty = max(0, (int)($body['quantity'] ?? 1));
        $condition = trim((string)($body['condition'] ?? 'კარგი')) ?: 'კარგი';
        $status = trim((string)($body['status'] ?? 'საწყობში')) ?: 'საწყობში';
        $lastCheck = trim((string)($body['last_check_date'] ?? ''));
        $desc = trim((string)($body['description'] ?? ''));
        $resp = trim((string)($body['responsible_person'] ?? ''));
        $regDate = trim((string)($body['registration_date'] ?? '')) ?: InventoryDB::georgianNow();
        $archStatus = trim((string)($body['archive_status'] ?? 'აქტიური')) ?: 'აქტიური';
        $now = date('Y-m-d H:i:s');

        $condCol = qCol('condition', $driver);
        $pdo->beginTransaction();
        try {
            $createdCodes = [];
            $firstId = null;

            $ins = $pdo->prepare("
                INSERT INTO items (item_code, name, room, quantity, {$condCol}, status, last_check_date, description, responsible_person, registration_date, archive_status, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $requestedCode = trim((string)($body['item_code'] ?? ''));
            $chkCode = $pdo->prepare('SELECT id FROM items WHERE item_code = ?');

            for ($i = 0; $i < $batchCount; $i++) {
                if ($batchCount === 1 && $requestedCode !== '') {
                    $code = $requestedCode;
                } elseif ($i === 0 && $requestedCode !== '' && preg_match('/^EUR-(\d+)$/i', $requestedCode, $m)) {
                    $code = sprintf('EUR-%06d', (int)$m[1]);
                } elseif ($i > 0 && isset($m[1])) {
                    $code = sprintf('EUR-%06d', (int)$m[1] + $i);
                } else {
                    $code = InventoryDB::nextItemCode($pdo);
                }

                $chkCode->execute([$code]);
                if ($chkCode->fetch()) {
                    throw new RuntimeException("ნივთის კოდი '{$code}' უკვე არსებობს ბაზაში.");
                }

                $ins->execute([
                    $code,
                    $name,
                    $room,
                    $qty,
                    $condition,
                    $status,
                    $lastCheck,
                    $desc,
                    $resp,
                    $regDate,
                    $archStatus,
                    $now,
                ]);

                $newId = (int)$pdo->lastInsertId();
                if ($firstId === null) {
                    $firstId = $newId;
                }
                $createdCodes[] = $code;

                InventoryDB::logAudit(
                    $newId,
                    $code,
                    'შექმნა',
                    $user['display_name'],
                    "დაემატა ახალი ნივთი: {$name} ({$room})",
                    [
                        'დასახელება' => ['from' => '', 'to' => $name],
                        'ოთახი' => ['from' => '', 'to' => $room],
                        'სტატუსი' => ['from' => '', 'to' => $status],
                    ]
                );
            }

            InventoryDB::registerCatalogValue($pdo, 'room', $room);
            InventoryDB::registerCatalogValue($pdo, 'condition', $condition);
            InventoryDB::registerCatalogValue($pdo, 'status', $status);
            InventoryDB::registerCatalogValue($pdo, 'responsible_person', $resp);

            $pdo->commit();

            jsonResponse([
                'ok' => true,
                'created_count' => count($createdCodes),
                'codes' => $createdCodes,
                'first_id' => $firstId,
                'meta' => collectMeta($pdo, $driver),
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonResponse(['ok' => false, 'error' => $e->getMessage()], 400);
        }
    }

    if (($action === 'update_item' || $action === 'inline_update') && $_SERVER['REQUEST_METHOD'] === 'POST') {
        requireAdmin($user);
        $body = getJsonBody();
        verifyCsrf($body);

        $id = (int)($body['id'] ?? 0);
        if ($id <= 0) {
            jsonResponse(['ok' => false, 'error' => 'არასწორი ნივთის ID.'], 400);
        }

        $condCol = qCol('condition', $driver);
        $curStmt = $pdo->prepare("SELECT id, item_code, name, room, quantity, {$condCol} AS \"condition\", status, last_check_date, description, responsible_person, registration_date, archive_status FROM items WHERE id = ?");
        $curStmt->execute([$id]);
        $existing = $curStmt->fetch();
        if (!$existing) {
            jsonResponse(['ok' => false, 'error' => 'ნივთი ვერ მოიძებნა.'], 404);
        }

        $editableFields = array_keys(InventoryDB::FIELD_LABELS);
        $updated = $existing;

        if ($action === 'inline_update') {
            $field = (string)($body['field'] ?? '');
            if (!in_array($field, $editableFields, true)) {
                jsonResponse(['ok' => false, 'error' => 'არასწორი ველი.'], 400);
            }
            $val = $field === 'quantity' ? max(0, (int)($body['value'] ?? 1)) : trim((string)($body['value'] ?? ''));
            $updated[$field] = $val;
        } else {
            foreach ($editableFields as $f) {
                if (array_key_exists($f, $body)) {
                    $updated[$f] = $f === 'quantity' ? max(0, (int)$body[$f]) : trim((string)$body[$f]);
                }
            }
        }

        if ((string)$updated['item_code'] === '') {
            jsonResponse(['ok' => false, 'error' => 'ნივთის კოდი სავალდებულოა.'], 400);
        }
        if ((string)$updated['name'] === '') {
            jsonResponse(['ok' => false, 'error' => 'ნივთის დასახელება სავალდებულოა.'], 400);
        }

        if ($updated['item_code'] !== $existing['item_code']) {
            $dup = $pdo->prepare('SELECT id FROM items WHERE item_code = ? AND id != ?');
            $dup->execute([$updated['item_code'], $id]);
            if ($dup->fetch()) {
                jsonResponse(['ok' => false, 'error' => "ნივთის კოდი '{$updated['item_code']}' უკვე გამოყენებულია."], 400);
            }
        }

        $changes = [];
        foreach ($editableFields as $f) {
            $oldVal = (string)$existing[$f];
            $newVal = (string)$updated[$f];
            if ($oldVal !== $newVal) {
                $label = InventoryDB::FIELD_LABELS[$f];
                $changes[$label] = ['from' => $oldVal, 'to' => $newVal];
            }
        }

        if (count($changes) > 0) {
            $now = date('Y-m-d H:i:s');
            $updStmt = $pdo->prepare("
                UPDATE items
                SET item_code = ?, name = ?, room = ?, quantity = ?, {$condCol} = ?, status = ?, last_check_date = ?, description = ?, responsible_person = ?, registration_date = ?, archive_status = ?, updated_at = ?
                WHERE id = ?
            ");
            $updStmt->execute([
                $updated['item_code'],
                $updated['name'],
                $updated['room'],
                (int)$updated['quantity'],
                $updated['condition'],
                $updated['status'],
                $updated['last_check_date'],
                $updated['description'],
                $updated['responsible_person'],
                $updated['registration_date'],
                $updated['archive_status'],
                $now,
                $id,
            ]);

            InventoryDB::registerCatalogValue($pdo, 'room', (string)$updated['room']);
            InventoryDB::registerCatalogValue($pdo, 'condition', (string)$updated['condition']);
            InventoryDB::registerCatalogValue($pdo, 'status', (string)$updated['status']);
            InventoryDB::registerCatalogValue($pdo, 'responsible_person', (string)$updated['responsible_person']);

            $changedLabels = implode(', ', array_keys($changes));
            $logAction = isset($changes['არქივის მდგომარეობა']) && count($changes) === 1 ? 'არქივაცია' : 'რედაქტირება';
            InventoryDB::logAudit(
                $id,
                (string)$updated['item_code'],
                $logAction,
                $user['display_name'],
                "განახლდა ({$changedLabels})",
                $changes
            );

            if ((string)$existing['room'] !== (string)$updated['room']) {
                $tComment = trim((string)($body['transfer_comment'] ?? ''));
                InventoryDB::logTransfer(
                    $id,
                    (string)$updated['item_code'],
                    (string)$updated['name'],
                    (string)$existing['room'],
                    (string)$updated['room'],
                    $tComment,
                    $user['display_name']
                );
            }
        }

        $curStmt->execute([$id]);
        jsonResponse([
            'ok' => true,
            'item' => $curStmt->fetch(),
            'changed_count' => count($changes),
            'meta' => collectMeta($pdo, $driver),
        ]);
    }

    if ($action === 'quick_check' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = getJsonBody();
        verifyCsrf($body);

        $id = (int)($body['id'] ?? 0);
        $condCol = qCol('condition', $driver);
        $curStmt = $pdo->prepare("SELECT id, item_code, name, room, quantity, {$condCol} AS \"condition\", status, last_check_date, description, responsible_person, registration_date, archive_status FROM items WHERE id = ?");
        $curStmt->execute([$id]);
        $existing = $curStmt->fetch();
        if (!$existing) {
            jsonResponse(['ok' => false, 'error' => 'ნივთი ვერ მოიძებნა.'], 404);
        }

        $newCheckDate = trim((string)($body['last_check_date'] ?? '')) ?: InventoryDB::georgianNow();
        $newRoom = array_key_exists('room', $body) ? trim((string)$body['room']) : $existing['room'];
        $newCondition = array_key_exists('condition', $body) ? trim((string)$body['condition']) : $existing['condition'];
        $newStatus = array_key_exists('status', $body) ? trim((string)$body['status']) : $existing['status'];
        $newResp = array_key_exists('responsible_person', $body) ? trim((string)$body['responsible_person']) : $existing['responsible_person'];
        $newDesc = array_key_exists('description', $body) ? trim((string)$body['description']) : $existing['description'];

        $changes = [];
        $pairs = [
            'last_check_date' => $newCheckDate,
            'room' => $newRoom,
            'condition' => $newCondition,
            'status' => $newStatus,
            'responsible_person' => $newResp,
            'description' => $newDesc,
        ];
        foreach ($pairs as $f => $val) {
            if ((string)$existing[$f] !== (string)$val) {
                $changes[InventoryDB::FIELD_LABELS[$f]] = ['from' => (string)$existing[$f], 'to' => (string)$val];
            }
        }

        $upd = $pdo->prepare("UPDATE items SET last_check_date = ?, room = ?, {$condCol} = ?, status = ?, responsible_person = ?, description = ?, updated_at = ? WHERE id = ?");
        $upd->execute([$newCheckDate, $newRoom, $newCondition, $newStatus, $newResp, $newDesc, date('Y-m-d H:i:s'), $id]);

        InventoryDB::registerCatalogValue($pdo, 'room', $newRoom);
        InventoryDB::registerCatalogValue($pdo, 'condition', $newCondition);
        InventoryDB::registerCatalogValue($pdo, 'status', $newStatus);
        InventoryDB::registerCatalogValue($pdo, 'responsible_person', $newResp);

        InventoryDB::logAudit(
            $id,
            $existing['item_code'],
            'შემოწმება',
            $user['display_name'],
            "შემოწმდა ნივთი ({$newCheckDate})",
            $changes
        );

        if ((string)$existing['room'] !== (string)$newRoom) {
            InventoryDB::logTransfer($id, $existing['item_code'], $existing['name'], (string)$existing['room'], $newRoom, 'სწრაფი შემოწმებისას გადატანა', $user['display_name']);
        }

        $curStmt->execute([$id]);
        jsonResponse([
            'ok' => true,
            'item' => $curStmt->fetch(),
            'meta' => collectMeta($pdo, $driver),
        ]);
    }

    if ($action === 'bulk_update' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        requireAdmin($user);
        $body = getJsonBody();
        verifyCsrf($body);

        $applyFiltered = !empty($body['apply_to_filtered']);
        $ids = array_values(array_filter(array_map('intval', (array)($body['ids'] ?? [])), fn($n) => $n > 0));

        $condCol = qCol('condition', $driver);
        if ($applyFiltered) {
            [$whereSql, $bind] = buildItemsWhere((array)($body['filter'] ?? []), $driver);
            $selStmt = $pdo->prepare("SELECT id, item_code, name, room, quantity, {$condCol} AS \"condition\", status, last_check_date, description, responsible_person, archive_status FROM items {$whereSql}");
            $selStmt->execute($bind);
            $targets = $selStmt->fetchAll();
        } else {
            if (empty($ids)) {
                jsonResponse(['ok' => false, 'error' => 'აირჩიეთ მინიმუმ ერთი ნივთი.'], 400);
            }
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $selStmt = $pdo->prepare("SELECT id, item_code, name, room, quantity, {$condCol} AS \"condition\", status, last_check_date, description, responsible_person, archive_status FROM items WHERE id IN ({$placeholders})");
            $selStmt->execute($ids);
            $targets = $selStmt->fetchAll();
        }

        if (empty($targets)) {
            jsonResponse(['ok' => false, 'error' => 'შესაბამისი ნივთები ვერ მოიძებნა.'], 404);
        }

        $updates = (array)($body['updates'] ?? []);
        $allowedBulk = ['room', 'condition', 'status', 'responsible_person', 'archive_status', 'quantity', 'last_check_date', 'description'];
        $fieldsToApply = [];
        foreach ($allowedBulk as $f) {
            if (array_key_exists($f, $updates)) {
                $fieldsToApply[$f] = $f === 'quantity' ? max(0, (int)$updates[$f]) : trim((string)$updates[$f]);
            }
        }
        if (!empty($updates['mark_checked_today'])) {
            $fieldsToApply['last_check_date'] = InventoryDB::georgianNow();
        }
        $descMode = (string)($updates['description_mode'] ?? 'replace'); // replace | append

        if (empty($fieldsToApply)) {
            jsonResponse(['ok' => false, 'error' => 'მიუთითეთ მინიმუმ ერთი შესაცვლელი ველი.'], 400);
        }

        $now = date('Y-m-d H:i:s');
        $pdo->beginTransaction();
        try {
            $updStmt = $pdo->prepare("
                UPDATE items
                SET room = ?, {$condCol} = ?, status = ?, responsible_person = ?, archive_status = ?, quantity = ?, last_check_date = ?, description = ?, updated_at = ?
                WHERE id = ?
            ");
            $auditStmt = $pdo->prepare('
                INSERT INTO audit_logs (item_id, item_code, action, user_name, summary, changes_json, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ');

            $modifiedCount = 0;
            foreach ($targets as $item) {
                $next = $item;
                $changes = [];

                foreach ($fieldsToApply as $f => $val) {
                    if ($f === 'description' && $descMode === 'append' && $val !== '') {
                        $combined = $item['description'] !== '' ? ($item['description'] . ' | ' . $val) : $val;
                        $next['description'] = $combined;
                    } else {
                        $next[$f] = $val;
                    }

                    if ((string)$item[$f] !== (string)$next[$f]) {
                        $changes[InventoryDB::FIELD_LABELS[$f]] = [
                            'from' => (string)$item[$f],
                            'to' => (string)$next[$f],
                        ];
                    }
                }

                if (count($changes) > 0) {
                    $updStmt->execute([
                        $next['room'],
                        $next['condition'],
                        $next['status'],
                        $next['responsible_person'],
                        $next['archive_status'],
                        (int)$next['quantity'],
                        $next['last_check_date'],
                        $next['description'],
                        $now,
                        (int)$item['id'],
                    ]);
                    $summaryLabels = implode(', ', array_keys($changes));
                    $auditStmt->execute([
                        (int)$item['id'],
                        $item['item_code'],
                        'მასობრივი განახლება',
                        $user['display_name'],
                        "მასობრივი განახლება ({$summaryLabels})",
                        json_encode($changes, JSON_UNESCAPED_UNICODE),
                        $now,
                    ]);
                    if ((string)$item['room'] !== (string)$next['room']) {
                        $tComment = trim((string)($updates['transfer_comment'] ?? 'მასობრივი გადაადგილება'));
                        $pdo->prepare('INSERT INTO transfers (item_id, item_code, item_name, from_room, to_room, comment, user_name, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                            ->execute([(int)$item['id'], $item['item_code'], $item['name'], (string)$item['room'], (string)$next['room'], $tComment, $user['display_name'], $now]);
                    }
                    $modifiedCount++;
                }
            }

            if (isset($fieldsToApply['room'])) {
                InventoryDB::registerCatalogValue($pdo, 'room', (string)$fieldsToApply['room']);
            }
            if (isset($fieldsToApply['condition'])) {
                InventoryDB::registerCatalogValue($pdo, 'condition', (string)$fieldsToApply['condition']);
            }
            if (isset($fieldsToApply['status'])) {
                InventoryDB::registerCatalogValue($pdo, 'status', (string)$fieldsToApply['status']);
            }
            if (isset($fieldsToApply['responsible_person'])) {
                InventoryDB::registerCatalogValue($pdo, 'responsible_person', (string)$fieldsToApply['responsible_person']);
            }

            $pdo->commit();

            jsonResponse([
                'ok' => true,
                'targeted_count' => count($targets),
                'modified_count' => $modifiedCount,
                'meta' => collectMeta($pdo, $driver),
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }

    if ($action === 'delete_items' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        requireAdmin($user);
        $body = getJsonBody();
        verifyCsrf($body);

        $ids = array_values(array_filter(array_map('intval', (array)($body['ids'] ?? [])), fn($n) => $n > 0));
        if (empty($ids)) {
            jsonResponse(['ok' => false, 'error' => 'აირჩიეთ წასაშლელი ნივთი.'], 400);
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sel = $pdo->prepare("SELECT id, item_code, name, room FROM items WHERE id IN ({$placeholders})");
        $sel->execute($ids);
        $rows = $sel->fetchAll();

        $pdo->beginTransaction();
        try {
            $del = $pdo->prepare("DELETE FROM items WHERE id IN ({$placeholders})");
            $del->execute($ids);

            foreach ($rows as $r) {
                InventoryDB::logAudit(
                    null,
                    $r['item_code'],
                    'წაშლა',
                    $user['display_name'],
                    "წაიშალა ნივთი: {$r['name']} ({$r['room']})",
                    []
                );
            }
            $pdo->commit();

            jsonResponse([
                'ok' => true,
                'deleted_count' => count($rows),
                'meta' => collectMeta($pdo, $driver),
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }

    if ($action === 'audit_logs') {
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = min(200, max(20, (int)($_GET['per_page'] ?? 50)));
        $offset = ($page - 1) * $perPage;

        $where = [];
        $bind = [];
        $q = InventoryDB::normalizeGeorgianSearch((string)($_GET['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where[] = '(item_code LIKE ? OR summary LIKE ? OR user_name LIKE ? OR changes_json LIKE ?)';
            array_push($bind, $like, $like, $like, $like);
        }
        $actType = trim((string)($_GET['action_type'] ?? ''));
        if ($actType !== '') {
            $where[] = 'action = ?';
            $bind[] = $actType;
        }
        $whereSql = count($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

        $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM audit_logs {$whereSql}");
        $cntStmt->execute($bind);
        $total = (int)$cntStmt->fetchColumn();

        $stmt = $pdo->prepare("SELECT id, item_id, item_code, action, user_name, summary, changes_json, created_at FROM audit_logs {$whereSql} ORDER BY id DESC LIMIT {$perPage} OFFSET {$offset}");
        $stmt->execute($bind);

        jsonResponse([
            'ok' => true,
            'logs' => $stmt->fetchAll(),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => max(1, (int)ceil($total / $perPage)),
        ]);
    }

    if ($action === 'catalog') {
        $meta = collectMeta($pdo, $driver);
        $roomCounts = [];
        foreach ($pdo->query("SELECT room, COUNT(*) AS cnt FROM items WHERE room != '' AND archive_status = 'აქტიური' GROUP BY room")->fetchAll() as $r) {
            $roomCounts[$r['room']] = (int)$r['cnt'];
        }
        $personCounts = [];
        foreach ($pdo->query("SELECT responsible_person, COUNT(*) AS cnt FROM items WHERE responsible_person != '' AND archive_status = 'აქტიური' GROUP BY responsible_person")->fetchAll() as $r) {
            $personCounts[$r['responsible_person']] = (int)$r['cnt'];
        }

        $roomsDetailed = array_map(fn($name) => ['value' => $name, 'count' => $roomCounts[$name] ?? 0, 'archived' => 0], $meta['rooms']);
        $archivedDetailed = array_map(fn($name) => ['value' => $name, 'count' => $roomCounts[$name] ?? 0, 'archived' => 1], $meta['archived_rooms'] ?? []);
        $personsDetailed = array_map(fn($name) => ['value' => $name, 'count' => $personCounts[$name] ?? 0], $meta['responsible_persons']);

        jsonResponse([
            'ok' => true,
            'rooms' => array_merge($roomsDetailed, $archivedDetailed),
            'responsible_persons' => $personsDetailed,
        ]);
    }

    if ($action === 'catalog_add' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        requireAdmin($user);
        $body = getJsonBody();
        verifyCsrf($body);
        $category = (string)($body['category'] ?? '');
        $value = trim((string)($body['value'] ?? ''));
        if (!in_array($category, ['room', 'responsible_person', 'condition', 'status'], true) || $value === '') {
            jsonResponse(['ok' => false, 'error' => 'შეიყვანეთ მნიშვნელობა.'], 400);
        }
        InventoryDB::registerCatalogValue($pdo, $category, $value);
        $pdo->prepare('UPDATE catalog_options SET archived = 0 WHERE category = ? AND value = ?')->execute([$category, $value]);
        jsonResponse(['ok' => true, 'meta' => collectMeta($pdo, $driver)]);
    }

    if ($action === 'catalog_archive' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        requireAdmin($user);
        $body = getJsonBody();
        verifyCsrf($body);
        $val = trim((string)($body['value'] ?? ''));
        $archive = !empty($body['archived']) ? 1 : 0;
        if ($val === '') {
            jsonResponse(['ok' => false, 'error' => 'ოთახის სახელი არასწორია.'], 400);
        }
        if ($archive === 1) {
            $chk = $pdo->prepare("SELECT COUNT(*) FROM items WHERE room = ? AND archive_status = 'აქტიური'");
            $chk->execute([$val]);
            $activeCnt = (int)$chk->fetchColumn();
            if ($activeCnt > 0) {
                jsonResponse(['ok' => false, 'error' => "ოთახში ირიცხება {$activeCnt} აქტიური ნივთი. არქივაციამდე გადაიტანეთ ისინი სხვა ოთახში."], 400);
            }
        }
        InventoryDB::registerCatalogValue($pdo, 'room', $val);
        $pdo->prepare('UPDATE catalog_options SET archived = ? WHERE category = ? AND value = ?')->execute([$archive, 'room', $val]);
        InventoryDB::logAudit(null, 'ROOM', $archive ? 'არქივაცია' : 'აღდგენა', $user['display_name'], $archive ? "ოთახი დაარქივდა: {$val}" : "ოთახი აღდგა არქივიდან: {$val}", []);
        jsonResponse(['ok' => true, 'meta' => collectMeta($pdo, $driver)]);
    }

    if ($action === 'room_passport') {
        $room = trim((string)($_GET['room'] ?? ''));
        if ($room === '') {
            jsonResponse(['ok' => false, 'error' => 'მიუთითეთ ოთახი.'], 400);
        }
        $condCol = qCol('condition', $driver);
        $stmt = $pdo->prepare("
            SELECT id, item_code, name, quantity, {$condCol} AS \"condition\", status, responsible_person, last_check_date, description
            FROM items
            WHERE room = ? AND archive_status = 'აქტიური'
            ORDER BY name ASC, LENGTH(item_code) ASC, item_code ASC
        ");
        $stmt->execute([$room]);
        $items = $stmt->fetchAll();

        $totalQty = 0;
        $persons = [];
        foreach ($items as $it) {
            $totalQty += (int)$it['quantity'];
            $rp = trim((string)$it['responsible_person']);
            if ($rp !== '') {
                $persons[$rp] = true;
            }
        }

        jsonResponse([
            'ok' => true,
            'room' => $room,
            'school_name' => $cfg['school_name'],
            'generated_at' => InventoryDB::georgianNow(),
            'total_records' => count($items),
            'total_quantity' => $totalQty,
            'responsible_persons' => array_keys($persons),
            'items' => $items,
        ]);
    }

    if ($action === 'catalog_rename' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        requireAdmin($user);
        $body = getJsonBody();
        verifyCsrf($body);
        $category = (string)($body['category'] ?? '');
        $oldVal = trim((string)($body['old_value'] ?? ''));
        $newVal = trim((string)($body['new_value'] ?? ''));
        if (!in_array($category, ['room', 'responsible_person'], true) || $oldVal === '' || $newVal === '') {
            jsonResponse(['ok' => false, 'error' => 'არასწორი პარამეტრები.'], 400);
        }

        $pdo->beginTransaction();
        try {
            $col = $category === 'room' ? 'room' : 'responsible_person';
            $upd = $pdo->prepare("UPDATE items SET {$col} = ?, updated_at = ? WHERE {$col} = ?");
            $upd->execute([$newVal, date('Y-m-d H:i:s'), $oldVal]);
            $affected = $upd->rowCount();

            $pdo->prepare('DELETE FROM catalog_options WHERE category = ? AND value = ?')->execute([$category, $oldVal]);
            InventoryDB::registerCatalogValue($pdo, $category, $newVal);

            $label = $category === 'room' ? 'ოთახი' : 'პასუხისმგებელი პირი';
            InventoryDB::logAudit(null, 'CATALOG', 'რედაქტირება', $user['display_name'], "{$label} გადაერქვა: '{$oldVal}' -> '{$newVal}' ({$affected} ნივთზე)", []);
            $pdo->commit();

            jsonResponse(['ok' => true, 'affected' => $affected, 'meta' => collectMeta($pdo, $driver)]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }

    if ($action === 'catalog_delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        requireAdmin($user);
        $body = getJsonBody();
        verifyCsrf($body);
        $category = (string)($body['category'] ?? '');
        $val = trim((string)($body['value'] ?? ''));
        if (!in_array($category, ['room', 'responsible_person'], true) || $val === '') {
            jsonResponse(['ok' => false, 'error' => 'არასწორი პარამეტრები.'], 400);
        }
        $col = $category === 'room' ? 'room' : 'responsible_person';
        $chk = $pdo->prepare("SELECT COUNT(*) FROM items WHERE {$col} = ?");
        $chk->execute([$val]);
        $inUse = (int)$chk->fetchColumn();
        if ($inUse > 0) {
            jsonResponse(['ok' => false, 'error' => "ეს ჩანაწერი გამოყენებულია {$inUse} ნივთზე. ჯერ გადაიტანეთ ნივთები ან გადაარქვით სახელი."], 400);
        }
        $pdo->prepare('DELETE FROM catalog_options WHERE category = ? AND value = ?')->execute([$category, $val]);
        jsonResponse(['ok' => true, 'meta' => collectMeta($pdo, $driver)]);
    }

    if ($action === 'export') {
        requireAdmin($user);
        $format = strtolower((string)($_GET['format'] ?? 'xlsx')) === 'csv' ? 'csv' : 'xlsx';
        $scope = (string)($_GET['scope'] ?? 'filtered');
        $condCol = qCol('condition', $driver);

        if ($scope === 'selected' && !empty($_GET['ids'])) {
            $ids = array_values(array_filter(array_map('intval', explode(',', (string)$_GET['ids'])), fn($n) => $n > 0));
            if (empty($ids)) {
                jsonResponse(['ok' => false, 'error' => 'ნივთები არ არის მონიშნული.'], 400);
            }
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $pdo->prepare("SELECT item_code, name, room, quantity, {$condCol}, status, last_check_date, description, responsible_person, registration_date, archive_status FROM items WHERE id IN ({$placeholders}) ORDER BY LENGTH(item_code) ASC, item_code ASC");
            $stmt->execute($ids);
        } elseif ($scope === 'all') {
            $stmt = $pdo->query("SELECT item_code, name, room, quantity, {$condCol}, status, last_check_date, description, responsible_person, registration_date, archive_status FROM items ORDER BY LENGTH(item_code) ASC, item_code ASC");
        } else {
            [$whereSql, $bind] = buildItemsWhere($_GET, $driver);
            $stmt = $pdo->prepare("SELECT item_code, name, room, quantity, {$condCol}, status, last_check_date, description, responsible_person, registration_date, archive_status FROM items {$whereSql} ORDER BY LENGTH(item_code) ASC, item_code ASC");
            $stmt->execute($bind);
        }

        $rows = [SimpleXlsxCsv::HEADERS];
        while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
            $rows[] = $row;
        }

        $dateTag = date('Y-m-d_H-i');
        if ($format === 'csv') {
            $csvBin = SimpleXlsxCsv::buildCsv($rows);
            header('Content-Type: text/csv; charset=UTF-8');
            header("Content-Disposition: attachment; filename=\"EURO2000_Inventory_{$dateTag}.csv\"");
            header('Content-Length: ' . strlen($csvBin));
            echo $csvBin;
            exit;
        } else {
            $xlsxBin = SimpleXlsxCsv::buildXlsx($rows, 'ინვენტარი');
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header("Content-Disposition: attachment; filename=\"EURO2000_Inventory_{$dateTag}.xlsx\"");
            header('Content-Length: ' . strlen($xlsxBin));
            echo $xlsxBin;
            exit;
        }
    }

    if ($action === 'import' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        requireAdmin($user);
        verifyCsrf($_POST);
        if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            jsonResponse(['ok' => false, 'error' => 'ფაილის ატვირთვა ვერ მოხერხდა.'], 400);
        }

        $origName = strtolower((string)$_FILES['file']['name']);
        $tmpPath = $_FILES['file']['tmp_name'];
        $mode = (string)($_POST['mode'] ?? 'upsert'); // upsert | insert_only

        if (substr($origName, -5) === '.xlsx') {
            $rows = SimpleXlsxCsv::parseXlsxFile($tmpPath);
        } elseif (substr($origName, -4) === '.csv') {
            $rows = SimpleXlsxCsv::parseCsvFile($tmpPath);
        } else {
            jsonResponse(['ok' => false, 'error' => 'მხარდაჭერილია მხოლოდ .xlsx და .csv ფორმატის ფაილები.'], 400);
        }

        if (count($rows) < 2) {
            jsonResponse(['ok' => false, 'error' => 'ფაილი ცარიელია ან არ შეიცავს მონაცემებს.'], 400);
        }

        // Map headers by Georgian name or fallback to default column indices
        $headerRow = $rows[0];
        $headerMap = [
            'ნივთის კოდი' => 0,
            'დასახელება' => 1,
            'ოთახი' => 2,
            'რაოდენობა' => 3,
            'მდგომარეობა' => 4,
            'სტატუსი' => 5,
            'ბოლო შემოწმების თარიღი' => 6,
            'აღწერა / შენიშვნა' => 7,
            'პასუხისმგებელი პირი' => 8,
            'რეგისტრაციის თარიღი' => 9,
            'არქივის მდგომარეობა' => 10,
        ];
        $colIndex = [];
        foreach ($headerMap as $hName => $defaultIdx) {
            $found = array_search($hName, $headerRow, true);
            $colIndex[$hName] = ($found !== false) ? (int)$found : $defaultIdx;
        }

        $condCol = qCol('condition', $driver);
        $now = date('Y-m-d H:i:s');
        $georgianNow = InventoryDB::georgianNow();

        $selCode = $pdo->prepare('SELECT id FROM items WHERE item_code = ?');
        $insStmt = $pdo->prepare("
            INSERT INTO items (item_code, name, room, quantity, {$condCol}, status, last_check_date, description, responsible_person, registration_date, archive_status, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $updStmt = $pdo->prepare("
            UPDATE items
            SET name = ?, room = ?, quantity = ?, {$condCol} = ?, status = ?, last_check_date = ?, description = ?, responsible_person = ?, registration_date = ?, archive_status = ?, updated_at = ?
            WHERE id = ?
        ");

        $inserted = 0;
        $updated = 0;
        $skipped = 0;

        $pdo->beginTransaction();
        try {
            for ($i = 1, $len = count($rows); $i < $len; $i++) {
                $r = $rows[$i];
                $code = trim($r[$colIndex['ნივთის კოდი']] ?? '');
                $name = trim($r[$colIndex['დასახელება']] ?? '');
                if ($code === '' && $name === '') {
                    continue;
                }
                if ($code === '') {
                    $code = InventoryDB::nextItemCode($pdo);
                }
                if ($name === '') {
                    $skipped++;
                    continue;
                }

                $room = trim($r[$colIndex['ოთახი']] ?? '');
                $qtyRaw = trim($r[$colIndex['რაოდენობა']] ?? '1');
                $qty = is_numeric($qtyRaw) ? max(0, (int)$qtyRaw) : 1;
                $cond = trim($r[$colIndex['მდგომარეობა']] ?? '') ?: 'კარგი';
                $stat = trim($r[$colIndex['სტატუსი']] ?? '') ?: 'საწყობში';
                $lastCheck = trim($r[$colIndex['ბოლო შემოწმების თარიღი']] ?? '');
                $desc = trim($r[$colIndex['აღწერა / შენიშვნა']] ?? '');
                $resp = trim($r[$colIndex['პასუხისმგებელი პირი']] ?? '');
                $regDate = trim($r[$colIndex['რეგისტრაციის თარიღი']] ?? '') ?: $georgianNow;
                $arch = trim($r[$colIndex['არქივის მდგომარეობა']] ?? '') ?: 'აქტიური';

                $selCode->execute([$code]);
                $existingId = $selCode->fetchColumn();

                if ($existingId !== false) {
                    if ($mode === 'upsert') {
                        $updStmt->execute([$name, $room, $qty, $cond, $stat, $lastCheck, $desc, $resp, $regDate, $arch, $now, (int)$existingId]);
                        $updated++;
                    } else {
                        $skipped++;
                    }
                } else {
                    $insStmt->execute([$code, $name, $room, $qty, $cond, $stat, $lastCheck, $desc, $resp, $regDate, $arch, $now]);
                    $inserted++;
                }
            }

            InventoryDB::logAudit(
                null,
                'IMPORT',
                'იმპორტი',
                $user['display_name'],
                "ფაილის იმპორტი ({$_FILES['file']['name']}): დაემატა {$inserted}, განახლდა {$updated}, გამოტოვდა {$skipped}",
                []
            );
            $pdo->commit();

            jsonResponse([
                'ok' => true,
                'inserted' => $inserted,
                'updated' => $updated,
                'skipped' => $skipped,
                'meta' => collectMeta($pdo, $driver),
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonResponse(['ok' => false, 'error' => 'იმპორტის შეცდომა: ' . $e->getMessage()], 500);
        }
    }

    if ($action === 'labels_data') {
        $condCol = qCol('condition', $driver);
        if (!empty($_GET['ids'])) {
            $ids = array_values(array_filter(array_map('intval', explode(',', (string)$_GET['ids'])), fn($n) => $n > 0));
            $ids = array_slice($ids, 0, 500);
            if (empty($ids)) {
                jsonResponse(['ok' => true, 'items' => []]);
            }
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $pdo->prepare("SELECT id, item_code, name, room, responsible_person FROM items WHERE id IN ({$placeholders}) ORDER BY LENGTH(item_code) ASC, item_code ASC");
            $stmt->execute($ids);
            jsonResponse(['ok' => true, 'items' => $stmt->fetchAll()]);
        } else {
            [$whereSql, $bind] = buildItemsWhere($_GET, $driver);
            $limit = min(500, max(1, (int)($_GET['limit'] ?? 100)));
            $stmt = $pdo->prepare("SELECT id, item_code, name, room, responsible_person FROM items {$whereSql} ORDER BY LENGTH(item_code) ASC, item_code ASC LIMIT {$limit}");
            $stmt->execute($bind);
            jsonResponse(['ok' => true, 'items' => $stmt->fetchAll()]);
        }
    }

    if ($action === 'import_preview' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        requireAdmin($user);
        verifyCsrf($_POST);
        if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            jsonResponse(['ok' => false, 'error' => 'ფაილის ატვირთვა ვერ მოხერხდა.'], 400);
        }

        $origName = (string)$_FILES['file']['name'];
        $lowerName = strtolower($origName);
        $tmpPath = $_FILES['file']['tmp_name'];
        $mode = (string)($_POST['mode'] ?? 'upsert'); // upsert | insert_only | update_only

        if (substr($lowerName, -5) === '.xlsx') {
            $rows = SimpleXlsxCsv::parseXlsxFile($tmpPath);
        } elseif (substr($lowerName, -4) === '.csv') {
            $rows = SimpleXlsxCsv::parseCsvFile($tmpPath);
        } else {
            jsonResponse(['ok' => false, 'error' => 'მხარდაჭერილია მხოლოდ .xlsx და .csv ფორმატის ფაილები.'], 400);
        }

        if (count($rows) < 2) {
            jsonResponse(['ok' => false, 'error' => 'ფაილი ცარიელია ან არ შეიცავს მონაცემებს.'], 400);
        }

        $headerRow = $rows[0];
        $headerMap = [
            'ნივთის კოდი' => 0,
            'დასახელება' => 1,
            'ოთახი' => 2,
            'რაოდენობა' => 3,
            'მდგომარეობა' => 4,
            'სტატუსი' => 5,
            'ბოლო შემოწმების თარიღი' => 6,
            'აღწერა / შენიშვნა' => 7,
            'პასუხისმგებელი პირი' => 8,
            'რეგისტრაციის თარიღი' => 9,
            'არქივის მდგომარეობა' => 10,
        ];
        $colIndex = [];
        foreach ($headerMap as $hName => $defaultIdx) {
            $found = array_search($hName, $headerRow, true);
            $colIndex[$hName] = ($found !== false) ? (int)$found : $defaultIdx;
        }

        $condCol = qCol('condition', $driver);
        $existingMap = [];
        foreach ($pdo->query("SELECT id, item_code, name, room, quantity, {$condCol} AS \"condition\", status, last_check_date, description, responsible_person, registration_date, archive_status FROM items")->fetchAll() as $er) {
            $existingMap[$er['item_code']] = $er;
        }

        $seenCodes = [];
        $errors = [];
        $parsedOps = [];
        $toInsert = 0;
        $toUpdate = 0;
        $unchanged = 0;
        $skipped = 0;
        $sampleChanges = [];
        $georgianNow = InventoryDB::georgianNow();
        $nextOffset = 0;

        for ($i = 1, $len = count($rows); $i < $len; $i++) {
            $r = $rows[$i];
            $rowNum = $i + 1;
            $code = trim($r[$colIndex['ნივთის კოდი']] ?? '');
            $name = trim($r[$colIndex['დასახელება']] ?? '');
            if ($code === '' && $name === '') {
                continue;
            }
            if ($code === '') {
                $code = InventoryDB::nextItemCode($pdo, $nextOffset++);
            }
            if ($name === '') {
                $errors[] = "სტრიქონი {$rowNum} ({$code}): დასახელება ცარიელია.";
                continue;
            }
            if (isset($seenCodes[$code])) {
                $errors[] = "სტრიქონი {$rowNum}: დუბლიკატი კოდი ფაილში ({$code}).";
                continue;
            }
            $seenCodes[$code] = true;

            $qtyRaw = trim($r[$colIndex['რაოდენობა']] ?? '1');
            if ($qtyRaw !== '' && (!is_numeric($qtyRaw) || (int)$qtyRaw < 0)) {
                $errors[] = "სტრიქონი {$rowNum} ({$code}): არასწორი რაოდენობა ('{$qtyRaw}').";
                continue;
            }
            $qty = $qtyRaw === '' ? 1 : (int)$qtyRaw;

            $rec = [
                'item_code' => $code,
                'name' => $name,
                'room' => trim($r[$colIndex['ოთახი']] ?? ''),
                'quantity' => $qty,
                'condition' => trim($r[$colIndex['მდგომარეობა']] ?? '') ?: 'კარგი',
                'status' => trim($r[$colIndex['სტატუსი']] ?? '') ?: 'საწყობში',
                'last_check_date' => trim($r[$colIndex['ბოლო შემოწმების თარიღი']] ?? ''),
                'description' => trim($r[$colIndex['აღწერა / შენიშვნა']] ?? ''),
                'responsible_person' => trim($r[$colIndex['პასუხისმგებელი პირი']] ?? ''),
                'registration_date' => trim($r[$colIndex['რეგისტრაციის თარიღი']] ?? '') ?: $georgianNow,
                'archive_status' => trim($r[$colIndex['არქივის მდგომარეობა']] ?? '') ?: 'აქტიური',
            ];

            if (isset($existingMap[$code])) {
                if ($mode === 'insert_only') {
                    $skipped++;
                    continue;
                }
                $ex = $existingMap[$code];
                $diffFields = [];
                foreach (['name', 'room', 'quantity', 'condition', 'status', 'last_check_date', 'description', 'responsible_person', 'archive_status'] as $f) {
                    if ((string)$ex[$f] !== (string)$rec[$f]) {
                        $diffFields[] = InventoryDB::FIELD_LABELS[$f];
                    }
                }
                if (empty($diffFields)) {
                    $unchanged++;
                    continue;
                }
                $toUpdate++;
                $parsedOps[] = ['op' => 'update', 'id' => (int)$ex['id'], 'data' => $rec];
                if (count($sampleChanges) < 25) {
                    $sampleChanges[] = ['type' => 'განახლება', 'code' => $code, 'name' => $name, 'detail' => implode(', ', $diffFields)];
                }
            } else {
                if ($mode === 'update_only') {
                    $errors[] = "სტრიქონი {$rowNum}: კოდი '{$code}' ვერ მოიძებნა ბაზაში (მხოლოდ განახლების რეჟიმი).";
                    continue;
                }
                $toInsert++;
                $parsedOps[] = ['op' => 'insert', 'data' => $rec];
                if (count($sampleChanges) < 25) {
                    $sampleChanges[] = ['type' => 'დამატება', 'code' => $code, 'name' => $name, 'detail' => $rec['room'] ?: 'ახალი'];
                }
            }
        }

        $previewId = bin2hex(random_bytes(12));
        $dbVersion = InventoryDB::dbVersionHash($pdo);
        $_SESSION['import_previews'] = [
            $previewId => [
                'filename' => $origName,
                'db_version' => $dbVersion,
                'ops' => $parsedOps,
                'created_at' => time(),
            ],
        ];

        jsonResponse([
            'ok' => true,
            'preview_id' => $previewId,
            'filename' => $origName,
            'to_insert' => $toInsert,
            'to_update' => $toUpdate,
            'unchanged' => $unchanged,
            'skipped' => $skipped,
            'error_count' => count($errors),
            'errors' => array_slice($errors, 0, 30),
            'sample_changes' => $sampleChanges,
        ]);
    }

    if ($action === 'import_commit' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        requireAdmin($user);
        $body = getJsonBody();
        verifyCsrf($body);
        $previewId = (string)($body['preview_id'] ?? '');
        $preview = $_SESSION['import_previews'][$previewId] ?? null;
        if (!$preview) {
            jsonResponse(['ok' => false, 'error' => 'იმპორტის წინასწარი მონაცემები ვერ მოიძებნა. ატვირთეთ ფაილი ხელახლა.'], 400);
        }

        $currentVersion = InventoryDB::dbVersionHash($pdo);
        if (!hash_equals((string)$preview['db_version'], $currentVersion)) {
            unset($_SESSION['import_previews'][$previewId]);
            jsonResponse(['ok' => false, 'error' => 'კონფლიქტი: ბაზაში მონაცემები შეიცვალა წინასწარი შემოწმების შემდეგ. გთხოვთ თავიდან ატვირთოთ ფაილი.'], 409);
        }

        $condCol = qCol('condition', $driver);
        $now = date('Y-m-d H:i:s');
        $insStmt = $pdo->prepare("
            INSERT INTO items (item_code, name, room, quantity, {$condCol}, status, last_check_date, description, responsible_person, registration_date, archive_status, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $updStmt = $pdo->prepare("
            UPDATE items
            SET name = ?, room = ?, quantity = ?, {$condCol} = ?, status = ?, last_check_date = ?, description = ?, responsible_person = ?, registration_date = ?, archive_status = ?, updated_at = ?
            WHERE id = ?
        ");

        $inserted = 0;
        $updated = 0;
        $pdo->beginTransaction();
        try {
            foreach ($preview['ops'] as $op) {
                $d = $op['data'];
                if ($op['op'] === 'update') {
                    $updStmt->execute([$d['name'], $d['room'], $d['quantity'], $d['condition'], $d['status'], $d['last_check_date'], $d['description'], $d['responsible_person'], $d['registration_date'], $d['archive_status'], $now, (int)$op['id']]);
                    $updated++;
                } else {
                    $insStmt->execute([$d['item_code'], $d['name'], $d['room'], $d['quantity'], $d['condition'], $d['status'], $d['last_check_date'], $d['description'], $d['responsible_person'], $d['registration_date'], $d['archive_status'], $now]);
                    $inserted++;
                }
            }
            InventoryDB::logAudit(null, 'IMPORT', 'იმპორტი', $user['display_name'], "ფაილის იმპორტი ({$preview['filename']}): დაემატა {$inserted}, განახლდა {$updated}", []);
            $pdo->commit();
            unset($_SESSION['import_previews'][$previewId]);

            jsonResponse([
                'ok' => true,
                'inserted' => $inserted,
                'updated' => $updated,
                'meta' => collectMeta($pdo, $driver),
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonResponse(['ok' => false, 'error' => 'იმპორტის შეცდომა: ' . $e->getMessage()], 500);
        }
    }

    if ($action === 'transfers') {
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = 50;
        $offset = ($page - 1) * $perPage;
        $where = [];
        $bind = [];
        $q = InventoryDB::normalizeGeorgianSearch((string)($_GET['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where[] = '(item_code LIKE ? OR item_name LIKE ? OR comment LIKE ? OR user_name LIKE ?)';
            array_push($bind, $like, $like, $like, $like);
        }
        $room = trim((string)($_GET['room'] ?? ''));
        if ($room !== '') {
            $where[] = '(from_room = ? OR to_room = ?)';
            array_push($bind, $room, $room);
        }
        $df = trim((string)($_GET['date_from'] ?? ''));
        if ($df !== '') {
            $where[] = 'created_at >= ?';
            $bind[] = $df . ' 00:00:00';
        }
        $dt = trim((string)($_GET['date_to'] ?? ''));
        if ($dt !== '') {
            $where[] = 'created_at <= ?';
            $bind[] = $dt . ' 23:59:59';
        }
        $whereSql = count($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

        $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM transfers {$whereSql}");
        $cntStmt->execute($bind);
        $total = (int)$cntStmt->fetchColumn();

        $stmt = $pdo->prepare("SELECT * FROM transfers {$whereSql} ORDER BY id DESC LIMIT {$perPage} OFFSET {$offset}");
        $stmt->execute($bind);

        jsonResponse([
            'ok' => true,
            'transfers' => $stmt->fetchAll(),
            'total' => $total,
            'page' => $page,
            'total_pages' => max(1, (int)ceil($total / $perPage)),
        ]);
    }

    if ($action === 'transfer_items' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        requireAdmin($user);
        $body = getJsonBody();
        verifyCsrf($body);
        $ids = array_values(array_filter(array_map('intval', (array)($body['ids'] ?? [])), fn($n) => $n > 0));
        $toRoom = trim((string)($body['to_room'] ?? ''));
        $comment = trim((string)($body['comment'] ?? ''));
        if (empty($ids) || $toRoom === '') {
            jsonResponse(['ok' => false, 'error' => 'აირჩიეთ ნივთები და დანიშნულების ოთახი.'], 400);
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sel = $pdo->prepare("SELECT id, item_code, name, room FROM items WHERE id IN ({$placeholders})");
        $sel->execute($ids);
        $rows = $sel->fetchAll();
        $now = date('Y-m-d H:i:s');

        $pdo->beginTransaction();
        try {
            $upd = $pdo->prepare('UPDATE items SET room = ?, updated_at = ? WHERE id = ?');
            $moved = 0;
            foreach ($rows as $r) {
                if ((string)$r['room'] === $toRoom) {
                    continue;
                }
                $upd->execute([$toRoom, $now, (int)$r['id']]);
                InventoryDB::logTransfer((int)$r['id'], $r['item_code'], $r['name'], (string)$r['room'], $toRoom, $comment, $user['display_name']);
                InventoryDB::logAudit((int)$r['id'], $r['item_code'], 'გადაადგილება', $user['display_name'], "გადატანილია: {$r['room']} → {$toRoom}" . ($comment ? " ({$comment})" : ''), ['ოთახი' => ['from' => (string)$r['room'], 'to' => $toRoom]]);
                $moved++;
            }
            InventoryDB::registerCatalogValue($pdo, 'room', $toRoom);
            $pdo->commit();
            jsonResponse(['ok' => true, 'moved_count' => $moved, 'meta' => collectMeta($pdo, $driver)]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }

    if ($action === 'inspection_sessions') {
        $rows = $pdo->query('SELECT * FROM inspection_sessions ORDER BY id DESC LIMIT 60')->fetchAll();
        jsonResponse(['ok' => true, 'sessions' => $rows]);
    }

    if ($action === 'inspection_start' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = getJsonBody();
        verifyCsrf($body);
        $room = trim((string)($body['room'] ?? ''));
        if ($room === '') {
            jsonResponse(['ok' => false, 'error' => 'აირჩიეთ შესამოწმებელი ოთახი.'], 400);
        }

        $condCol = qCol('condition', $driver);
        $itemsStmt = $pdo->prepare("SELECT id, item_code, name, room, quantity, {$condCol} AS \"condition\" FROM items WHERE room = ? AND archive_status = 'აქტიური' ORDER BY LENGTH(item_code) ASC, item_code ASC");
        $itemsStmt->execute([$room]);
        $roomItems = $itemsStmt->fetchAll();

        $now = date('Y-m-d H:i:s');
        $pdo->beginTransaction();
        try {
            $insSess = $pdo->prepare("INSERT INTO inspection_sessions (room, inspector_name, status, total_expected, confirmed_count, missing_count, wrong_room_count, discrepancy_count, notes, started_at) VALUES (?, ?, 'active', ?, 0, ?, 0, 0, '', ?)");
            $insSess->execute([$room, $user['display_name'], count($roomItems), count($roomItems), $now]);
            $sessionId = (int)$pdo->lastInsertId();

            $insItem = $pdo->prepare("INSERT INTO inspection_items (session_id, item_id, item_code, item_name, expected_room, actual_room, expected_qty, actual_qty, expected_condition, actual_condition, state, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', '')");
            foreach ($roomItems as $ri) {
                $insItem->execute([$sessionId, (int)$ri['id'], $ri['item_code'], $ri['name'], $room, $room, (int)$ri['quantity'], (int)$ri['quantity'], $ri['condition'], $ri['condition']]);
            }
            $pdo->commit();

            $sess = $pdo->query("SELECT * FROM inspection_sessions WHERE id = {$sessionId}")->fetch();
            $lines = $pdo->query("SELECT * FROM inspection_items WHERE session_id = {$sessionId} ORDER BY id ASC")->fetchAll();
            jsonResponse(['ok' => true, 'session' => $sess, 'items' => $lines]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }

    if ($action === 'inspection_detail') {
        $sid = (int)($_GET['id'] ?? 0);
        $sess = $pdo->prepare('SELECT * FROM inspection_sessions WHERE id = ?');
        $sess->execute([$sid]);
        $sRow = $sess->fetch();
        if (!$sRow) {
            jsonResponse(['ok' => false, 'error' => 'ინსპექტირების სესია ვერ მოიძებნა.'], 404);
        }
        $itemsStmt = $pdo->prepare('SELECT * FROM inspection_items WHERE session_id = ? ORDER BY CASE state WHEN "wrong_room" THEN 0 WHEN "pending" THEN 1 ELSE 2 END, id ASC');
        $itemsStmt->execute([$sid]);
        jsonResponse(['ok' => true, 'session' => $sRow, 'items' => $itemsStmt->fetchAll()]);
    }

    if ($action === 'inspection_confirm' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = getJsonBody();
        verifyCsrf($body);
        $sid = (int)($body['session_id'] ?? 0);
        $sessStmt = $pdo->prepare('SELECT * FROM inspection_sessions WHERE id = ?');
        $sessStmt->execute([$sid]);
        $sess = $sessStmt->fetch();
        if (!$sess || $sess['status'] !== 'active') {
            jsonResponse(['ok' => false, 'error' => 'აქტიური ინსპექტირება ვერ მოიძებნა.'], 400);
        }

        $lineId = (int)($body['inspection_item_id'] ?? 0);
        $rawCode = trim((string)($body['code'] ?? ''));
        $normCode = InventoryDB::normalizeCodeBound($rawCode);
        $now = InventoryDB::georgianNow();
        $wrongRoomDetected = false;

        if ($lineId > 0) {
            $lStmt = $pdo->prepare('SELECT * FROM inspection_items WHERE id = ? AND session_id = ?');
            $lStmt->execute([$lineId, $sid]);
            $line = $lStmt->fetch();
        } else {
            $lStmt = $pdo->prepare('SELECT * FROM inspection_items WHERE session_id = ? AND (UPPER(item_code) = UPPER(?) OR UPPER(item_code) = UPPER(?)) LIMIT 1');
            $lStmt->execute([$sid, $rawCode, $normCode]);
            $line = $lStmt->fetch();
        }

        if ($line) {
            $newState = ($line['state'] === 'wrong_room') ? 'wrong_room' : 'confirmed';
            $actQty = array_key_exists('actual_qty', $body) ? max(0, (int)$body['actual_qty']) : (int)$line['actual_qty'];
            $actCond = array_key_exists('actual_condition', $body) ? trim((string)$body['actual_condition']) : (string)$line['actual_condition'];
            $note = array_key_exists('note', $body) ? trim((string)$body['note']) : (string)$line['note'];

            $pdo->prepare('UPDATE inspection_items SET state = ?, actual_qty = ?, actual_condition = ?, note = ?, confirmed_at = ? WHERE id = ?')
                ->execute([$newState, $actQty, $actCond, $note, $now, (int)$line['id']]);
        } else {
            // Check if this item exists in ANOTHER room (Wrong-room detection)
            $condCol = qCol('condition', $driver);
            $itStmt = $pdo->prepare("SELECT id, item_code, name, room, quantity, {$condCol} AS \"condition\" FROM items WHERE UPPER(item_code) = UPPER(?) OR UPPER(item_code) = UPPER(?) LIMIT 1");
            $itStmt->execute([$rawCode, $normCode]);
            $foundItem = $itStmt->fetch();
            if (!$foundItem) {
                jsonResponse(['ok' => false, 'error' => "კოდი '{$rawCode}' ბაზაში ვერ მოიძებნა."], 404);
            }
            $wrongRoomDetected = true;
            $pdo->prepare("INSERT INTO inspection_items (session_id, item_id, item_code, item_name, expected_room, actual_room, expected_qty, actual_qty, expected_condition, actual_condition, state, confirmed_at, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'wrong_room', ?, 'ნაპოვნია სხვა ოთახში')")
                ->execute([$sid, (int)$foundItem['id'], $foundItem['item_code'], $foundItem['name'], $foundItem['room'], $sess['room'], (int)$foundItem['quantity'], (int)$foundItem['quantity'], $foundItem['condition'], $foundItem['condition'], $now]);
        }

        // Recompute session statistics
        $stats = $pdo->prepare("
            SELECT
                SUM(CASE WHEN state = 'confirmed' THEN 1 ELSE 0 END) AS confirmed_cnt,
                SUM(CASE WHEN state = 'pending' THEN 1 ELSE 0 END) AS missing_cnt,
                SUM(CASE WHEN state = 'wrong_room' THEN 1 ELSE 0 END) AS wrong_cnt,
                SUM(CASE WHEN state != 'pending' AND (actual_qty != expected_qty OR actual_condition != expected_condition) THEN 1 ELSE 0 END) AS disc_cnt
            FROM inspection_items WHERE session_id = ?
        ");
        $stats->execute([$sid]);
        $st = $stats->fetch();
        $pdo->prepare('UPDATE inspection_sessions SET confirmed_count = ?, missing_count = ?, wrong_room_count = ?, discrepancy_count = ? WHERE id = ?')
            ->execute([(int)$st['confirmed_cnt'], (int)$st['missing_cnt'], (int)$st['wrong_cnt'], (int)$st['disc_cnt'], $sid]);

        $sessStmt->execute([$sid]);
        $lines = $pdo->prepare('SELECT * FROM inspection_items WHERE session_id = ? ORDER BY CASE state WHEN "wrong_room" THEN 0 WHEN "pending" THEN 1 ELSE 2 END, id ASC');
        $lines->execute([$sid]);

        jsonResponse([
            'ok' => true,
            'wrong_room' => $wrongRoomDetected,
            'session' => $sessStmt->fetch(),
            'items' => $lines->fetchAll(),
        ]);
    }

    if ($action === 'inspection_complete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = getJsonBody();
        verifyCsrf($body);
        $sid = (int)($body['session_id'] ?? 0);
        $sessStmt = $pdo->prepare('SELECT * FROM inspection_sessions WHERE id = ?');
        $sessStmt->execute([$sid]);
        $sess = $sessStmt->fetch();
        if (!$sess) {
            jsonResponse(['ok' => false, 'error' => 'სესია ვერ მოიძებნა.'], 404);
        }

        $gNow = InventoryDB::georgianNow();
        $now = date('Y-m-d H:i:s');
        $condCol = qCol('condition', $driver);

        $pdo->beginTransaction();
        try {
            $lines = $pdo->prepare("SELECT * FROM inspection_items WHERE session_id = ? AND state = 'confirmed'");
            $lines->execute([$sid]);
            $updItem = $pdo->prepare("UPDATE items SET last_check_date = ?, {$condCol} = ?, quantity = ?, updated_at = ? WHERE id = ?");
            foreach ($lines->fetchAll() as $ln) {
                if ((int)$ln['item_id'] > 0) {
                    $updItem->execute([$gNow, $ln['actual_condition'], (int)$ln['actual_qty'], $now, (int)$ln['item_id']]);
                }
            }
            $pdo->prepare("UPDATE inspection_sessions SET status = 'completed', completed_at = ? WHERE id = ?")->execute([$now, $sid]);
            InventoryDB::logAudit(null, 'INSPECTION', 'შემოწმება', $user['display_name'], "დასრულდა ოთახის ინვენტარიზაცია ({$sess['room']}): დადასტურდა {$sess['confirmed_count']}, დანაკლისი {$sess['missing_count']}, სხვა ოთახის {$sess['wrong_room_count']}", []);
            $pdo->commit();
            $sessStmt->execute([$sid]);
            jsonResponse(['ok' => true, 'session' => $sessStmt->fetch()]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }

    if ($action === 'upload_photo' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        requireAdmin($user);
        verifyCsrf($_POST);
        $itemId = (int)($_POST['item_id'] ?? 0);
        $itStmt = $pdo->prepare('SELECT id, item_code FROM items WHERE id = ?');
        $itStmt->execute([$itemId]);
        $item = $itStmt->fetch();
        if (!$item) {
            jsonResponse(['ok' => false, 'error' => 'ნივთი ვერ მოიძებნა.'], 404);
        }

        $cntStmt = $pdo->prepare('SELECT COUNT(*) FROM item_photos WHERE item_id = ?');
        $cntStmt->execute([$itemId]);
        if ((int)$cntStmt->fetchColumn() >= 30) {
            jsonResponse(['ok' => false, 'error' => 'ერთ ნივთზე დაშვებულია მაქსიმუმ 30 ფოტო.'], 400);
        }

        if (empty($_FILES['photo']) || $_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
            jsonResponse(['ok' => false, 'error' => 'ფოტოს ატვირთვა ვერ მოხერხდა.'], 400);
        }

        $tmp = $_FILES['photo']['tmp_name'];
        $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;
        $mime = $finfo ? (string)finfo_file($finfo, $tmp) : '';
        if ($finfo) {
            finfo_close($finfo);
        }
        $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if (!isset($extMap[$mime])) {
            jsonResponse(['ok' => false, 'error' => 'მხარდაჭერილია მხოლოდ JPEG, PNG და WebP სურათები.'], 400);
        }

        $dir = InventoryDB::ensurePhotosDir();
        $safeFile = $item['item_code'] . '_' . bin2hex(random_bytes(8)) . '.' . $extMap[$mime];
        $dest = $dir . '/' . $safeFile;
        if (!move_uploaded_file($tmp, $dest)) {
            jsonResponse(['ok' => false, 'error' => 'ფოტოს შენახვა ვერ მოხერხდა.'], 500);
        }

        $sizeBytes = (int)filesize($dest);
        $pdo->prepare('INSERT INTO item_photos (item_id, item_code, filename, original_name, size_bytes, uploaded_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$itemId, $item['item_code'], $safeFile, basename((string)$_FILES['photo']['name']), $sizeBytes, $user['display_name'], date('Y-m-d H:i:s')]);
        InventoryDB::logAudit($itemId, $item['item_code'], 'ფოტო', $user['display_name'], 'დაემატა ფოტო', []);

        $pStmt = $pdo->prepare('SELECT id, item_id, item_code, original_name, size_bytes, uploaded_by, created_at FROM item_photos WHERE item_id = ? ORDER BY id ASC');
        $pStmt->execute([$itemId]);
        jsonResponse(['ok' => true, 'photos' => $pStmt->fetchAll()]);
    }

    if ($action === 'photo') {
        $pid = (int)($_GET['id'] ?? 0);
        $pStmt = $pdo->prepare('SELECT filename FROM item_photos WHERE id = ?');
        $pStmt->execute([$pid]);
        $row = $pStmt->fetch();
        if (!$row) {
            http_response_code(404);
            exit;
        }
        $path = InventoryDB::ensurePhotosDir() . '/' . basename((string)$row['filename']);
        if (!is_file($path)) {
            http_response_code(404);
            exit;
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = $ext === 'png' ? 'image/png' : ($ext === 'webp' ? 'image/webp' : 'image/jpeg');
        header('Content-Type: ' . $mime);
        header('Cache-Control: private, max-age=86400');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }

    if ($action === 'delete_photo' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        requireAdmin($user);
        $body = getJsonBody();
        verifyCsrf($body);
        $pid = (int)($body['id'] ?? 0);
        $pStmt = $pdo->prepare('SELECT * FROM item_photos WHERE id = ?');
        $pStmt->execute([$pid]);
        $row = $pStmt->fetch();
        if (!$row) {
            jsonResponse(['ok' => false, 'error' => 'ფოტო ვერ მოიძებნა.'], 404);
        }
        $path = InventoryDB::ensurePhotosDir() . '/' . basename((string)$row['filename']);
        if (is_file($path)) {
            @unlink($path);
        }
        $pdo->prepare('DELETE FROM item_photos WHERE id = ?')->execute([$pid]);
        InventoryDB::logAudit((int)$row['item_id'], $row['item_code'], 'ფოტო', $user['display_name'], 'წაიშალა ფოტო', []);

        $listStmt = $pdo->prepare('SELECT id, item_id, item_code, original_name, size_bytes, uploaded_by, created_at FROM item_photos WHERE item_id = ? ORDER BY id ASC');
        $listStmt->execute([(int)$row['item_id']]);
        jsonResponse(['ok' => true, 'photos' => $listStmt->fetchAll()]);
    }

    if ($action === 'backup_json') {
        requireAdmin($user);
        $condCol = qCol('condition', $driver);
        $snapshot = [
            'app' => 'EURO2000_INVENTORY',
            'exported_at' => date('Y-m-d H:i:s'),
            'exported_by' => $user['display_name'],
            'items' => $pdo->query("SELECT id, item_code, name, room, quantity, {$condCol} AS \"condition\", status, last_check_date, description, responsible_person, registration_date, archive_status, updated_at FROM items ORDER BY id ASC")->fetchAll(),
            'catalog_options' => $pdo->query('SELECT category, value, COALESCE(archived, 0) AS archived FROM catalog_options ORDER BY id ASC')->fetchAll(),
            'transfers' => $pdo->query('SELECT * FROM transfers ORDER BY id ASC')->fetchAll(),
            'inspection_sessions' => $pdo->query('SELECT * FROM inspection_sessions ORDER BY id ASC')->fetchAll(),
            'inspection_items' => $pdo->query('SELECT * FROM inspection_items ORDER BY id ASC')->fetchAll(),
            'audit_logs' => $pdo->query('SELECT * FROM audit_logs ORDER BY id ASC')->fetchAll(),
        ];
        $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $dateTag = date('Y-m-d_H-i');
        header('Content-Type: application/json; charset=UTF-8');
        header("Content-Disposition: attachment; filename=\"EURO2000_Backup_{$dateTag}.json\"");
        header('Content-Length: ' . strlen($json));
        echo $json;
        exit;
    }

    if ($action === 'restore_json' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        requireAdmin($user);
        verifyCsrf($_POST);
        if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            jsonResponse(['ok' => false, 'error' => 'სარეზერვო ფაილის ატვირთვა ვერ მოხერხდა.'], 400);
        }
        $data = json_decode((string)file_get_contents($_FILES['file']['tmp_name']), true);
        if (!is_array($data) || ($data['app'] ?? '') !== 'EURO2000_INVENTORY' || !isset($data['items'])) {
            jsonResponse(['ok' => false, 'error' => 'არასწორი JSON სარეზერვო ფაილი.'], 400);
        }

        $condCol = qCol('condition', $driver);
        $pdo->beginTransaction();
        try {
            $pdo->exec('DELETE FROM items');
            $pdo->exec('DELETE FROM catalog_options');
            $pdo->exec('DELETE FROM transfers');
            $pdo->exec('DELETE FROM inspection_items');
            $pdo->exec('DELETE FROM inspection_sessions');
            $pdo->exec('DELETE FROM audit_logs');

            $insItem = $pdo->prepare("INSERT INTO items (id, item_code, name, room, quantity, {$condCol}, status, last_check_date, description, responsible_person, registration_date, archive_status, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            foreach ((array)$data['items'] as $it) {
                $insItem->execute([(int)$it['id'], $it['item_code'], $it['name'], $it['room'] ?? '', (int)($it['quantity'] ?? 1), $it['condition'] ?? 'კარგი', $it['status'] ?? 'საწყობში', $it['last_check_date'] ?? '', $it['description'] ?? '', $it['responsible_person'] ?? '', $it['registration_date'] ?? '', $it['archive_status'] ?? 'აქტიური', $it['updated_at'] ?? date('Y-m-d H:i:s')]);
            }

            $insCat = $pdo->prepare($driver === 'mysql' ? 'INSERT IGNORE INTO catalog_options (category, value, archived) VALUES (?, ?, ?)' : 'INSERT OR IGNORE INTO catalog_options (category, value, archived) VALUES (?, ?, ?)');
            foreach ((array)($data['catalog_options'] ?? []) as $co) {
                $insCat->execute([$co['category'], $co['value'], (int)($co['archived'] ?? 0)]);
            }

            $insTr = $pdo->prepare('INSERT INTO transfers (item_id, item_code, item_name, from_room, to_room, comment, user_name, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ((array)($data['transfers'] ?? []) as $tr) {
                $insTr->execute([$tr['item_id'] ?? null, $tr['item_code'], $tr['item_name'], $tr['from_room'] ?? '', $tr['to_room'] ?? '', $tr['comment'] ?? '', $tr['user_name'] ?? '', $tr['created_at'] ?? date('Y-m-d H:i:s')]);
            }

            $insLog = $pdo->prepare('INSERT INTO audit_logs (item_id, item_code, action, user_name, summary, changes_json, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ((array)($data['audit_logs'] ?? []) as $lg) {
                $insLog->execute([$lg['item_id'] ?? null, $lg['item_code'] ?? '', $lg['action'] ?? '', $lg['user_name'] ?? '', $lg['summary'] ?? '', $lg['changes_json'] ?? '{}', $lg['created_at'] ?? date('Y-m-d H:i:s')]);
            }

            InventoryDB::logAudit(null, 'RESTORE', 'აღდგენა', $user['display_name'], 'ბაზა აღდგა JSON სარეზერვო ფაილიდან (' . count($data['items']) . ' ნივთი)', []);
            $pdo->commit();
            jsonResponse(['ok' => true, 'restored_items' => count($data['items']), 'meta' => collectMeta($pdo, $driver)]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonResponse(['ok' => false, 'error' => 'აღდგენის შეცდომა: ' . $e->getMessage()], 500);
        }
    }

    jsonResponse(['ok' => false, 'error' => 'უცნობი მოთხოვნა: ' . $action], 400);
} catch (Throwable $e) {
    jsonResponse(['ok' => false, 'error' => 'სერვერის შეცდომა: ' . $e->getMessage()], 500);
}
