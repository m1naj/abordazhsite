<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = (string)($_GET['action'] ?? '');

if (!in_array($method, ['GET', 'POST'], true)) {
    json_out(['ok' => false, 'error' => 'Метод не поддерживается'], 405);
}

/** @var PDO $pdo */
$pdo = connect_db();


function clean_promo_image_path($value): string
{
    $value = clean_field($value, 255);
    if ($value === '') return '';
    $value = str_replace('\\', '/', $value);
    if (!preg_match('#^img/promos/[A-Za-z0-9._-]+\.(jpg|jpeg|png|webp|gif)$#', $value)) {
        return '';
    }
    return $value;
}

function delete_promo_image_file(string $path): void
{
    $path = clean_promo_image_path($path);
    if ($path === '') return;
    $full = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
    $base = realpath(__DIR__ . DIRECTORY_SEPARATOR . 'img' . DIRECTORY_SEPARATOR . 'promos');
    $real = realpath($full);
    if ($base === false || $real === false) return;
    if (strpos($real, $base) !== 0) return;
    if (is_file($real)) @unlink($real);
}

function save_promo_image(array $file): string
{
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE) return '';
    if ($err !== UPLOAD_ERR_OK) {
        json_out(['ok' => false, 'error' => 'Не удалось загрузить изображение'], 400);
    }

    $tmp = (string)($file['tmp_name'] ?? '');
    $size = (int)($file['size'] ?? 0);
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        json_out(['ok' => false, 'error' => 'Некорректный файл изображения'], 400);
    }
    if ($size <= 0 || $size > 5 * 1024 * 1024) {
        json_out(['ok' => false, 'error' => 'Изображение слишком большое (макс. 5 МБ)'], 400);
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string)$finfo->file($tmp);
    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
    ];
    if (!isset($allowed[$mime])) {
        json_out(['ok' => false, 'error' => 'Разрешены только JPG, PNG, WEBP или GIF'], 400);
    }

    $info = @getimagesize($tmp);
    if ($info === false) {
        json_out(['ok' => false, 'error' => 'Файл не является изображением'], 400);
    }

    $dir = __DIR__ . DIRECTORY_SEPARATOR . 'img' . DIRECTORY_SEPARATOR . 'promos';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        json_out(['ok' => false, 'error' => 'Не удалось создать папку для изображений'], 500);
    }

    $name = 'promo_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $allowed[$mime];
    $dest = $dir . DIRECTORY_SEPARATOR . $name;
    if (!@move_uploaded_file($tmp, $dest)) {
        json_out(['ok' => false, 'error' => 'Не удалось сохранить изображение'], 500);
    }
    @chmod($dest, 0644);
    return 'img/promos/' . $name;
}

/* ---------- Публичные действия ---------- */

if ($action === 'check_auth' && $method === 'GET') {
    $admin = current_admin();
    json_out([
        'ok'           => true,
        'authenticated' => $admin !== null,
        'csrf'         => ensure_csrf(),
    ]);
}

if ($action === 'login' && $method === 'POST') {
    require_csrf();

    $ip = 'login:' . client_ip();
    if (!throttle_check($pdo, $ip, 5, 900)) {
        json_out(['ok' => false, 'error' => 'Слишком много попыток. Подождите 15 минут.'], 429);
    }

    $data = read_json_body(4096);
    $username = clean_field($data['username'] ?? '', 150);
    $password = (string)($data['password'] ?? '');

    $stmt = $pdo->prepare('SELECT id, password_hash FROM admins WHERE username = ? LIMIT 1');
    $stmt->execute([$username]);
    $admin = $stmt->fetch();

    if ($admin && $password !== '' && password_verify($password, (string)$admin['password_hash'])) {
        throttle_clear($pdo, $ip);
        session_regenerate_id(true);
        $_SESSION['admin_id'] = (int)$admin['id'];
        $_SESSION['started'] = time();
        $_SESSION['last_activity'] = time();
        $_SESSION['ua_hash'] = ua_hash();
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        json_out(['ok' => true, 'csrf' => $_SESSION['csrf']]);
    }

    throttle_hit($pdo, $ip, 900);
    json_out(['ok' => false, 'error' => 'Неверный логин или пароль'], 401);
}

if ($action === 'submit_lead' && $method === 'POST') {
    $ip = 'submit:' . client_ip();
    if (!throttle_check($pdo, $ip, 6, 600)) {
        json_out(['ok' => false, 'error' => 'Слишком много заявок. Подождите немного.'], 429);
    }
    throttle_hit($pdo, $ip, 600);

    $data = read_json_body(16384);

    // honeypot: боты заполняют скрытое поле — человек нет
    if (clean_field($data['website'] ?? '', 150) !== '') {
        json_out(['ok' => true, 'id' => 0]);
    }

    $name = clean_field($data['name'] ?? '', 150);
    $contact = clean_field($data['contact'] ?? '', 150);
    $message = clean_field($data['message'] ?? '', 2000);

    if ($name === '' || $contact === '' || mb_strlen($contact) < 5) {
        json_out(['ok' => false, 'error' => 'Укажите имя и контакт'], 400);
    }
    if (strpos($contact, '@') !== false && !filter_var($contact, FILTER_VALIDATE_EMAIL)) {
        json_out(['ok' => false, 'error' => 'Проверьте адрес электронной почты'], 400);
    }

    try {
        $stmt = $pdo->prepare('INSERT INTO leads (name, contact, message, status, created_at) VALUES (?, ?, ?, \'new\', CURRENT_TIMESTAMP)');
        $stmt->execute([$name, $contact, $message]);
        $leadId = (int)$pdo->lastInsertId();
    } catch (PDOException $e) {
        error_log('Lead insert failed: ' . $e->getMessage());
        json_out(['ok' => false, 'error' => 'Не удалось сохранить заявку'], 500);
    }

    notify_telegram($name, $contact, $message, $leadId);
    json_out(['ok' => true, 'id' => $leadId]);
}

if ($action === 'get_promos' && $method === 'GET') {
    try {
        $rows = $pdo->query("SELECT id, title, description, price, old_price, badge, image, sort_order
            FROM promos WHERE is_active = 1 ORDER BY sort_order ASC, id DESC")->fetchAll();
        foreach ($rows as &$row) {
            $row['id'] = (int)$row['id'];
            $row['sort_order'] = (int)$row['sort_order'];
        }
        unset($row);
        json_out(['ok' => true, 'promos' => $rows]);
    } catch (PDOException $e) {
        error_log('Promos fetch failed: ' . $e->getMessage());
        json_out(['ok' => false, 'error' => 'Ошибка загрузки акций'], 500);
    }
}

/* ---------- Админские действия ---------- */

$adminActions = ['logout', 'get_leads', 'update_lead', 'delete_lead', 'clear_leads', 'get_promos_admin', 'save_promo', 'delete_promo'];
if (in_array($action, $adminActions, true) && current_admin() === null) {
    json_out(['ok' => false, 'error' => 'auth'], 401);
}

if ($action === 'logout' && $method === 'POST') {
    require_csrf();
    destroy_session();
    json_out(['ok' => true]);
}

if ($action === 'get_leads' && $method === 'GET') {
    try {
        $rows = $pdo->query('SELECT id, name, contact, message, status, created_at FROM leads ORDER BY created_at DESC, id DESC')->fetchAll();
        foreach ($rows as &$row) {
            $ts = strtotime((string)$row['created_at']);
            $row['date'] = $ts ? date('d.m.Y H:i', $ts) : (string)$row['created_at'];
            unset($row['created_at']);
            $row['id'] = (int)$row['id'];
            $row['status'] = $row['status'] === 'done' ? 'done' : 'new';
        }
        unset($row);
        json_out(['ok' => true, 'leads' => $rows]);
    } catch (PDOException $e) {
        error_log('Leads fetch failed: ' . $e->getMessage());
        json_out(['ok' => false, 'error' => 'Ошибка получения данных'], 500);
    }
}

if ($action === 'update_lead' && $method === 'POST') {
    require_csrf();
    $data = read_json_body(4096);
    $id = (int)($data['id'] ?? 0);
    $status = (string)($data['status'] ?? '');

    if ($id <= 0 || !in_array($status, ['new', 'done'], true)) {
        json_out(['ok' => false, 'error' => 'Некорректные данные'], 400);
    }
    $stmt = $pdo->prepare('UPDATE leads SET status = ? WHERE id = ?');
    $stmt->execute([$status, $id]);
    json_out(['ok' => true, 'affected' => $stmt->rowCount()]);
}

if ($action === 'delete_lead' && $method === 'POST') {
    require_csrf();
    $data = read_json_body(4096);
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) {
        json_out(['ok' => false, 'error' => 'Некорректный ID'], 400);
    }
    $stmt = $pdo->prepare('DELETE FROM leads WHERE id = ?');
    $stmt->execute([$id]);
    json_out(['ok' => true, 'affected' => $stmt->rowCount()]);
}

if ($action === 'clear_leads' && $method === 'POST') {
    require_csrf();
    $pdo->exec('DELETE FROM leads');
    json_out(['ok' => true]);
}

if ($action === 'get_promos_admin' && $method === 'GET') {
    try {
        $rows = $pdo->query("SELECT id, title, description, price, old_price, badge, image, is_active, sort_order, created_at
            FROM promos ORDER BY sort_order ASC, id DESC")->fetchAll();
        foreach ($rows as &$row) {
            $row['id'] = (int)$row['id'];
            $row['sort_order'] = (int)$row['sort_order'];
            $row['is_active'] = (int)$row['is_active'] === 1;
        }
        unset($row);
        json_out(['ok' => true, 'promos' => $rows]);
    } catch (PDOException $e) {
        error_log('Promos admin fetch failed: ' . $e->getMessage());
        json_out(['ok' => false, 'error' => 'Ошибка загрузки акций'], 500);
    }
}

if ($action === 'save_promo' && $method === 'POST') {
    require_csrf();
    $isMultipart = stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/form-data') !== false;
    $data = $isMultipart ? $_POST : read_json_body(32768);
    $id = (int)($data['id'] ?? 0);
    $title = clean_field($data['title'] ?? '', 200);
    $description = clean_field($data['description'] ?? '', 2000);
    $price = clean_field($data['price'] ?? '', 100);
    $oldPrice = clean_field($data['old_price'] ?? '', 100);
    $badge = clean_field($data['badge'] ?? '', 60);
    $sortOrder = (int)($data['sort_order'] ?? 0);
    $isActive = !empty($data['is_active']) && (string)$data['is_active'] !== '0' && (string)$data['is_active'] !== 'false' ? 1 : 0;
    $removeImage = !empty($data['remove_image']) && (string)$data['remove_image'] !== '0' && (string)$data['remove_image'] !== 'false';

    if ($title === '') $title = 'Спецпредложение';
    if ($description === '') $description = '';
    if ($sortOrder < -9999 || $sortOrder > 9999) $sortOrder = 0;

    $imagePath = '';
    $oldImage = '';
    if ($id > 0) {
        $stmt = $pdo->prepare('SELECT image FROM promos WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        if (!$existing) {
            json_out(['ok' => false, 'error' => 'Акция не найдена'], 404);
        }
        $oldImage = clean_promo_image_path($existing['image'] ?? '');
        $imagePath = $oldImage;
    }

    $uploadedImage = null;
    if (isset($_FILES['image']) && is_array($_FILES['image']) && (int)($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $uploadedImage = save_promo_image($_FILES['image']);
        $imagePath = $uploadedImage;
    } elseif ($removeImage) {
        $imagePath = '';
    }

    try {
        if ($id > 0) {
            $stmt = $pdo->prepare('UPDATE promos SET title=?, description=?, price=?, old_price=?, badge=?, image=?, is_active=?, sort_order=? WHERE id=?');
            $stmt->execute([$title, $description, $price, $oldPrice, $badge, $imagePath, $isActive, $sortOrder, $id]);
        } else {
            $stmt = $pdo->prepare('INSERT INTO promos (title, description, price, old_price, badge, image, is_active, sort_order, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)');
            $stmt->execute([$title, $description, $price, $oldPrice, $badge, $imagePath, $isActive, $sortOrder]);
            $id = (int)$pdo->lastInsertId();
        }
    } catch (PDOException $e) {
        if ($uploadedImage) delete_promo_image_file($uploadedImage);
        error_log('Promo save failed: ' . $e->getMessage());
        json_out(['ok' => false, 'error' => 'Не удалось сохранить акцию'], 500);
    }

    if ($oldImage !== '' && $oldImage !== $imagePath) {
        delete_promo_image_file($oldImage);
    }

    json_out(['ok' => true, 'id' => $id, 'image' => $imagePath]);
}

if ($action === 'delete_promo' && $method === 'POST') {
    require_csrf();
    $data = read_json_body(4096);
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) {
        json_out(['ok' => false, 'error' => 'Некорректный ID'], 400);
    }
    $stmt = $pdo->prepare('SELECT image FROM promos WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    $image = $row ? clean_promo_image_path($row['image'] ?? '') : '';

    $stmt = $pdo->prepare('DELETE FROM promos WHERE id = ?');
    $stmt->execute([$id]);
    if ($stmt->rowCount() > 0 && $image !== '') {
        delete_promo_image_file($image);
    }
    json_out(['ok' => true, 'affected' => $stmt->rowCount()]);
}

json_out(['ok' => false, 'error' => 'Неизвестное действие'], 404);
