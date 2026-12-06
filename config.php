<?php
declare(strict_types=1);

/**
 * Единая точка инициализации приложения.
 * Секреты не хранятся в коде: они читаются из окружения или из .env (не коммитится).
 * Если БД не настроена — используется локальный SQLite Outside webroot.
 */

const SESSION_NAME     = 'abordazh_session';
const SESSION_IDLE     = 1800;   // 30 минут
const SESSION_ABSOLUTE = 28800;  // 8 часов

/* ---------- Окружение ---------- */

function load_dotenv(string $file): void
{
    if (!is_file($file)) {
        return;
    }
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || strpos($line, '#') === 0) {
            continue;
        }
        if (strpos($line, '=') === false) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        if ($key === '' || getenv($key) !== false) {
            continue;
        }
        if (strlen($value) >= 2 && (($value[0] === '"' && substr($value, -1) === '"') || ($value[0] === "'" && substr($value, -1) === "'"))) {
            $value = substr($value, 1, -1);
        }
        putenv($key . '=' . $value);
        $_ENV[$key] = $value;
    }
}

load_dotenv(__DIR__ . '/.env');

function env(string $key, string $default = ''): string
{
    $value = getenv($key);
    return $value === false ? $default : (string)$value;
}

function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    return strtolower((string)(env('HTTP_X_FORWARDED_PROTO') ?: ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))) === 'https';
}

function data_dir(): string
{
    $dir = env('ABORDAZH_DATA_DIR') ?: dirname(__DIR__) . DIRECTORY_SEPARATOR . 'abordazh-data';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        http_response_code(500);
        exit(json_encode(['ok' => false, 'error' => 'Не удалось создать каталог данных'], JSON_UNESCAPED_UNICODE));
    }
    return rtrim($dir, DIRECTORY_SEPARATOR);
}

/* ---------- Сессия ---------- */

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');
ini_set('session.gc_maxlifetime', (string)SESSION_ABSOLUTE);

session_name(SESSION_NAME);
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'domain'   => '',
    'secure'   => is_https(),
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

function ua_hash(): string
{
    return hash('sha256', (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
}

function ensure_csrf(): string
{
    if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function destroy_session(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $p['path'],
            'domain'   => $p['domain'],
            'secure'   => $p['secure'],
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }
    session_destroy();
}

function current_admin(): ?int
{
    if (empty($_SESSION['admin_id'])) {
        return null;
    }
    $now = time();
    $idle = (int)($_SESSION['last_activity'] ?? 0);
    $born = (int)($_SESSION['started'] ?? 0);
    if (($now - $idle > SESSION_IDLE) || ($born > 0 && $now - $born > SESSION_ABSOLUTE)) {
        destroy_session();
        return null;
    }
    if (!hash_equals((string)($_SESSION['ua_hash'] ?? ''), ua_hash())) {
        destroy_session();
        return null;
    }
    $_SESSION['last_activity'] = $now;
    return (int)$_SESSION['admin_id'];
}

function require_csrf(): void
{
    $token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($token === '' || !hash_equals(ensure_csrf(), $token)) {
        json_out(['ok' => false, 'error' => 'CSRF-токен недействителен'], 403);
    }
}

/* ---------- Ответы ---------- */

function json_out(array $payload, int $status = 200)
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Frame-Options: DENY');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function read_json_body(int $maxBytes = 65536): array
{
    $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if (strpos($contentType, 'application/json') === false) {
        json_out(['ok' => false, 'error' => 'Ожидается application/json'], 415);
    }
    $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
    if ($raw === false || strlen($raw) > $maxBytes) {
        json_out(['ok' => false, 'error' => 'Слишком большой запрос'], 413);
    }
    try {
        $data = json_decode($raw ?: '{}', true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        json_out(['ok' => false, 'error' => 'Некорректный JSON'], 400);
    }
    if (!is_array($data)) {
        json_out(['ok' => false, 'error' => 'Некорректный JSON'], 400);
    }
    return $data;
}

function clean_field($value, int $max = 150): string
{
    if (!is_scalar($value)) {
        return '';
    }
    $value = strip_tags((string)$value);
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
    $value = trim($value);
    return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
}

function client_ip(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 64);
}

/* ---------- База данных ---------- */

function connect_db(): PDO
{
    $host = env('DB_HOST');
    $name = env('DB_NAME');
    $user = env('DB_USER');

    if ($host !== '' && $name !== '' && $user !== '') {
        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $host, $name);
        $pass = env('DB_PASS');
    } else {
        $dsn = 'sqlite:' . data_dir() . DIRECTORY_SEPARATOR . 'abordazh.sqlite';
        $pass = '';
    }

    try {
        $pdo = new PDO($dsn, $user ?? '', $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch (PDOException $e) {
        error_log('DB connection failed: ' . $e->getMessage());
        json_out(['ok' => false, 'error' => 'Внутренняя ошибка сервера'], 500);
    }

    init_schema($pdo);
    return $pdo;
}

function init_schema(PDO $pdo): void
{
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
    $now = $sqlite ? 'TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP' : 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP';
    $suffix = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

    $sql = [
        "CREATE TABLE IF NOT EXISTS leads (
            id {$id},
            name VARCHAR(150) NOT NULL,
            contact VARCHAR(150) NOT NULL,
            message TEXT NOT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'new',
            created_at {$now}
        ){$suffix}",
        "CREATE TABLE IF NOT EXISTS admins (
            id {$id},
            username VARCHAR(150) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL
        ){$suffix}",
        "CREATE TABLE IF NOT EXISTS throttles (
            k VARCHAR(191) NOT NULL PRIMARY KEY,
            attempts INT NOT NULL DEFAULT 0,
            reset_at BIGINT NOT NULL DEFAULT 0
        ){$suffix}",
        "CREATE TABLE IF NOT EXISTS promos (
            id {$id},
            title VARCHAR(200) NOT NULL,
            description TEXT NOT NULL,
            price VARCHAR(100) NOT NULL DEFAULT '',
            old_price VARCHAR(100) NOT NULL DEFAULT '',
            badge VARCHAR(60) NOT NULL DEFAULT '',
            image VARCHAR(255) NOT NULL DEFAULT '',
            is_active INTEGER NOT NULL DEFAULT 1,
            sort_order INTEGER NOT NULL DEFAULT 0,
            created_at {$now}
        ){$suffix}",
    ];

    try {
        foreach ($sql as $statement) {
            $pdo->exec($statement);
        }
        ensure_promos_image_column($pdo, $sqlite);
        if ($sqlite) {
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_leads_created ON leads(created_at DESC)');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_promos_active ON promos(is_active, sort_order, id)');
        }
    } catch (PDOException $e) {
        error_log('Schema init failed: ' . $e->getMessage());
        json_out(['ok' => false, 'error' => 'Внутренняя ошибка сервера'], 500);
    }

    if ($sqlite) {
        ensure_local_admin($pdo);
    }
}

/**
 * Для локального режима создаём случайного администратора один раз.
 * Пароль сохраняется в каталоге данных вне webroot — его нужно забрать и сменить.
 */
function ensure_promos_image_column(PDO $pdo, bool $sqlite): void
{
    try {
        if ($sqlite) {
            $cols = $pdo->query("PRAGMA table_info(promos)")->fetchAll();
            foreach ($cols as $col) {
                if ((string)($col['name'] ?? '') === 'image') return;
            }
            $pdo->exec("ALTER TABLE promos ADD COLUMN image VARCHAR(255) NOT NULL DEFAULT ''");
            return;
        }
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'promos' AND column_name = 'image'");
        $stmt->execute();
        if ((int)$stmt->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE promos ADD COLUMN image VARCHAR(255) NOT NULL DEFAULT ''");
        }
    } catch (Throwable $e) {
        error_log('Promo image column migration failed: ' . $e->getMessage());
    }
}
function ensure_local_admin(PDO $pdo): void
{
    if ((int)$pdo->query('SELECT COUNT(*) FROM admins')->fetchColumn() > 0) {
        return;
    }
    $user = 'captain';
    $pass = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    $hash = password_hash($pass, PASSWORD_DEFAULT);
    $pdo->prepare('INSERT INTO admins (username, password_hash) VALUES (?, ?)')->execute([$user, $hash]);

    $file = data_dir() . DIRECTORY_SEPARATOR . 'admin-credentials.txt';
    file_put_contents($file, "Логин: {$user}\nПароль: {$pass}\n\nСмените пароль после первого входа.\n", LOCK_EX);
    @chmod($file, 0600);
}

/* ---------- Ограничение частоты запросов ---------- */

function throttle_check(PDO $pdo, string $key, int $limit, int $window): bool
{
    $now = time();
    $stmt = $pdo->prepare('SELECT attempts, reset_at FROM throttles WHERE k = ?');
    $stmt->execute([$key]);
    $row = $stmt->fetch();
    if (!$row || (int)$row['reset_at'] <= $now) {
        return true;
    }
    return (int)$row['attempts'] < $limit;
}

function throttle_hit(PDO $pdo, string $key, int $window): void
{
    $now = time();
    $stmt = $pdo->prepare('SELECT attempts, reset_at FROM throttles WHERE k = ?');
    $stmt->execute([$key]);
    $row = $stmt->fetch();
    $expired = !$row || (int)$row['reset_at'] <= $now;
    $attempts = $expired ? 1 : (int)$row['attempts'] + 1;
    $reset = $expired ? $now + $window : (int)$row['reset_at'];

    $upsert = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'INSERT INTO throttles (k, attempts, reset_at) VALUES (?, ?, ?)
           ON CONFLICT(k) DO UPDATE SET attempts = excluded.attempts, reset_at = excluded.reset_at'
        : 'INSERT INTO throttles (k, attempts, reset_at) VALUES (?, ?, ?)
           ON DUPLICATE KEY UPDATE attempts = VALUES(attempts), reset_at = VALUES(reset_at)';
    $pdo->prepare($upsert)->execute([$key, $attempts, $reset]);
}

function throttle_clear(PDO $pdo, string $key): void
{
    $pdo->prepare('DELETE FROM throttles WHERE k = ?')->execute([$key]);
}

/* ---------- Уведомление в Telegram ---------- */

function notify_telegram(string $name, string $contact, string $message, int $leadId): void
{
    $token = env('TELEGRAM_BOT_TOKEN');
    $chat = env('TELEGRAM_CHAT_ID');
    if ($token === '' || $chat === '') {
        return;
    }

    $text = "Новая заявка с сайта «Абордаж» (#{$leadId})\n"
          . "Имя: {$name}\n"
          . "Контакт: {$contact}\n"
          . "Сообщение: " . ($message !== '' ? $message : '—');

    $payload = json_encode(['chat_id' => $chat, 'text' => $text], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $url = 'https://api.telegram.org/bot' . $token . '/sendMessage';

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT        => 5,
        ]);
        curl_exec($ch);
        if (curl_errno($ch)) {
            error_log('Telegram send failed: ' . curl_error($ch));
        }
        curl_close($ch);
        return;
    }

    $ctx = stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/json\r\n",
        'content'       => $payload,
        'timeout'       => 5,
        'ignore_errors' => true,
    ]]);
    @file_get_contents($url, false, $ctx);
}
