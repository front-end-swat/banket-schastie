<?php
declare(strict_types=1);

require __DIR__ . '/private/storage.php';
require __DIR__ . '/private/notifications.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');

final class RequestError extends RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}

function respond(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function requestData(): array
{
    $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
    if ($type !== 'application/json') {
        throw new RequestError(415, 'Ожидаются данные в формате JSON.');
    }
    $raw = file_get_contents('php://input', length: 20481);
    if ($raw === false || strlen($raw) > 20480) {
        throw new RequestError(413, 'Превышен допустимый размер данных.');
    }
    try {
        $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RequestError(400, 'Неверный формат данных.');
    }
    if (!is_array($data)) {
        throw new RequestError(400, 'Неверный формат данных.');
    }
    return $data;
}

function field(mixed $value, int $size): string
{
    return is_string($value) ? mb_substr(trim($value), 0, $size, 'UTF-8') : '';
}

function openSession(): void
{
    $https = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_name('schastie_admin');
    session_start([
        'use_strict_mode' => 1,
        'use_only_cookies' => 1,
        'cookie_secure' => $https,
        'cookie_httponly' => true,
        'cookie_samesite' => 'Strict',
        'cookie_path' => '/api/',
    ]);
}

function requireAdmin(): void
{
    openSession();
    $token = $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '';
    if (!isset($_SESSION['token'], $_SESSION['expires']) || $_SESSION['expires'] <= time()
        || !hash_equals($_SESSION['token'], $token)) {
        throw new RequestError(401, 'Войдите в административную панель.');
    }
}

function createBooking(PDO $database, array $data, ?Closure $transport): never
{
    $name = field($data['name'] ?? null, 100);
    $phone = field($data['phone'] ?? null, 30);
    $email = field($data['email'] ?? null, 200);
    $date = field($data['date'] ?? null, 32);
    $guests = field($data['guests'] ?? null, 20);
    $message = field($data['message'] ?? null, 2000);
    $serviceId = $data['service_id'] ?? '';
    $eventTime = $data['event_time'] ?? '';
    $eventType = $data['event_type'] ?? '';
    if (!$name || !preg_match('/^\+?[0-9 ()-]{10,20}$/D', $phone)
        || !preg_match('/^\d{10,15}$/D', preg_replace('/\D/', '', $phone))) {
        throw new RequestError(400, 'Введите имя и корректный номер телефона.');
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new RequestError(400, 'Укажите корректную электронную почту.');
    }
    if ($date !== '') {
        $moscow = new DateTimeZone('Europe/Moscow');
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $moscow);
        if (!$parsed || $parsed->format('Y-m-d') !== $date || $parsed < new DateTimeImmutable('today', $moscow)) {
            throw new RequestError(400, 'Выберите сегодняшнюю или будущую дату мероприятия.');
        }
    }
    if (!in_array($guests, ['', '10-20', '20-50', '50-100', '100+'], true)) {
        throw new RequestError(400, 'Выберите допустимое количество гостей.');
    }
    if (!is_string($eventTime) || ($eventTime !== '' && !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $eventTime))) {
        throw new RequestError(400, 'Укажите корректное время в формате ЧЧ:ММ.');
    }
    if (!in_array($eventType, ['', 'Свадьба', 'Корпоратив', 'День рождения или юбилей', 'Другое'], true)) {
        throw new RequestError(400, 'Выберите формат мероприятия из списка.');
    }
    $service = '';
    if ($serviceId !== '') {
        $id = filter_var($serviceId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new RequestError(400, 'Выберите доступный пакет услуг.');
        }
        $query = $database->prepare('SELECT name FROM services WHERE id = ?');
        $query->execute([$id]);
        $service = $query->fetchColumn();
        if ($service === false) {
            throw new RequestError(400, 'Выберите доступный пакет услуг.');
        }
    }

    consumeAttempt($database, rateKey('booking'), 3600, 10);
    $database->beginTransaction();
    try {
        $query = $database->prepare('INSERT INTO bookings
            (name, phone, email, date, event_time, event_type, guests, message, service_name)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $query->execute([$name, $phone, $email, $date, $eventTime, $eventType, $guests, $message, $service]);
        $id = (int) $database->lastInsertId();
        $database->prepare('INSERT INTO booking_notifications (booking_id) VALUES (?)')->execute([$id]);
        $database->commit();
    } catch (Throwable $error) {
        $database->rollBack();
        throw $error;
    }

    if ($transport !== null) {
        try {
            deliverBookingNotification($database, $id, $transport);
        } catch (Throwable) {
            error_log('Unable to complete booking notification #' . $id);
        }
    }
    respond(['ok' => true, 'id' => $id], 201);
}

function editBooking(PDO $database, int $id, array $data): void
{
    $status = $data['status'] ?? '';
    if (!in_array($status, ['new', 'in_progress', 'closed'], true)) {
        throw new RequestError(400, 'Выберите допустимый статус заявки.');
    }
    $query = $database->prepare('UPDATE bookings SET status = ? WHERE id = ?');
    $query->execute([$status, $id]);
    if (!$query->rowCount()) {
        throw new RequestError(404, 'Заявка не найдена.');
    }
}

function createReview(PDO $database, array $data): never
{
    $author = field($data['author'] ?? null, 100);
    $event = field($data['event'] ?? null, 150);
    $text = field($data['text'] ?? null, 2000);
    $stars = filter_var($data['stars'] ?? null, FILTER_VALIDATE_INT);
    if (!$author || !$text || $stars === false || $stars < 1 || $stars > 5) {
        throw new RequestError(400, 'Проверьте автора, текст и оценку от 1 до 5.');
    }
    $query = $database->prepare('INSERT INTO reviews (author, event, text, stars) VALUES (?, ?, ?, ?)');
    $query->execute([$author, $event, $text, $stars]);
    respond(['ok' => true], 201);
}

function editService(PDO $database, int $id, array $data): void
{
    $name = field($data['name'] ?? null, 100);
    $badge = field($data['badge'] ?? null, 100);
    $price = filter_var($data['price'] ?? null, FILTER_VALIDATE_INT);
    if (!$name || $price === false || $price < 1 || $price > 10000000) {
        throw new RequestError(400, 'Проверьте название и цену услуги.');
    }
    $features = is_array($data['features'] ?? null) ? $data['features'] : [];
    $features = array_slice(array_values(array_filter(
        array_map(static fn ($value) => field($value, 200), $features),
        static fn (string $value) => $value !== ''
    )), 0, 20);
    $query = $database->prepare('UPDATE services SET name=?, price=?, badge=?, features=?, is_featured=? WHERE id=?');
    $query->execute([$name, $price, $badge, json_encode($features, JSON_THROW_ON_ERROR), empty($data['is_featured']) ? 0 : 1, $id]);
    if (!$query->rowCount()) {
        throw new RequestError(404, 'Услуга не найдена.');
    }
}

function signIn(PDO $database, array $data, array $config): never
{
    $hash = $config['admin_password_hash'];
    if (!$hash) {
        throw new RequestError(503, 'Вход администратора ещё не настроен.');
    }
    $key = rateKey('admin');
    consumeAttempt($database, $key, 900, 5);
    $login = field($data['login'] ?? null, 100);
    $password = is_string($data['password'] ?? null) ? $data['password'] : '';
    $valid = strlen($password) <= 1024 && password_verify($password, $hash);
    if (!hash_equals($config['admin_login'], $login) || !$valid) {
        throw new RequestError(401, 'Неверный логин или пароль.');
    }
    $database->prepare('DELETE FROM request_limits WHERE key = ?')->execute([$key]);

    openSession();
    session_regenerate_id(true);
    $_SESSION['token'] = bin2hex(random_bytes(32));
    $_SESSION['expires'] = time() + 7200;
    respond(['token' => $_SESSION['token']]);
}

try {
    $config = [
        'admin_login' => getenv('ADMIN_LOGIN') ?: 'admin',
        'admin_password_hash' => getenv('ADMIN_PASSWORD_HASH') ?: '',
        'demo_content' => true,
        'mail_host' => getenv('BOOKING_MAIL_HOST') ?: 'smtp.mail.ru',
        'mail_port' => (int) (getenv('BOOKING_MAIL_PORT') ?: 587),
        'mail_user' => getenv('BOOKING_MAIL_USER') ?: '',
        'mail_password' => getenv('BOOKING_MAIL_PASSWORD') ?: '',
        'mail_recipient' => getenv('BOOKING_MAIL_RECIPIENT') ?: '',
        'mail_admin_url' => getenv('BOOKING_MAIL_ADMIN_URL') ?: '',
    ];
    $local = __DIR__ . '/private/config.php';
    if (is_file($local)) {
        $config = array_replace($config, require $local);
    }
    $db = openDatabase($config['demo_content']);
    $transport = notificationTransport($config);
    $method = $_SERVER['REQUEST_METHOD'];
    $route = $_GET['route'] ?? '';
    if (!is_string($route)) {
        throw new RequestError(400, 'Недопустимый маршрут.');
    }

    switch ($method . ' ' . $route) {
        case 'GET health':
            $db->query('SELECT 1');
            respond(['ok' => true]);
        case 'GET services':
            respond($db->query('SELECT * FROM services ORDER BY id')->fetchAll());
        case 'GET reviews':
            respond($db->query('SELECT * FROM reviews ORDER BY created_at DESC, id DESC')->fetchAll());
        case 'POST login':
            signIn($db, requestData(), $config);
        case 'POST logout':
            requireAdmin();
            $_SESSION = [];
            session_destroy();
            respond(['ok' => true]);
        case 'GET bookings':
            requireAdmin();
            $query = $db->prepare("
                SELECT b.*, CASE
                    WHEN n.status = 'sending' AND n.last_attempt_at < :stale THEN 'failed'
                    ELSE n.status
                END AS notification_status, n.attempts AS notification_attempts,
                :enabled AS notifications_enabled
                FROM bookings b
                LEFT JOIN booking_notifications n ON n.booking_id = b.id
                ORDER BY b.created_at DESC, b.id DESC
            ");
            $query->bindValue(':stale', time() - NOTIFICATION_RETRY_AFTER, PDO::PARAM_INT);
            $query->bindValue(':enabled', $transport !== null, PDO::PARAM_BOOL);
            $query->execute();
            respond($query->fetchAll());
        case 'POST bookings':
            createBooking($db, requestData(), $transport);
        case 'POST reviews':
            requireAdmin();
            createReview($db, requestData());
    }

    if ($method === 'POST' && preg_match('~^bookings/([1-9][0-9]{0,17})/notification$~D', $route, $parts)) {
        requireAdmin();
        session_write_close();
        if ($transport === null) {
            throw new RequestError(503, 'Канал уведомлений пока не настроен.');
        }
        $status = deliverBookingNotification($db, (int) $parts[1], $transport);
        if ($status === null) {
            throw new RequestError(404, 'Уведомление для этой заявки не найдено.');
        }
        respond(['status' => $status]);
    }

    if (!preg_match('~^(bookings|reviews|services)/([1-9][0-9]{0,17})$~D', $route, $parts)) {
        throw new RequestError(404, 'Маршрут не найден.');
    }

    [, $area, $id] = $parts;
    $action = $method . ' ' . $area;
    if (!in_array($action, ['PATCH bookings', 'DELETE bookings', 'DELETE reviews', 'PUT services'], true)) {
        throw new RequestError(405, 'Метод не поддерживается.');
    }
    requireAdmin();
    if ($action === 'PATCH bookings') {
        editBooking($db, (int) $id, requestData());
    } elseif ($action === 'PUT services') {
        editService($db, (int) $id, requestData());
    } else {
        $sql = $area === 'bookings' ? 'DELETE FROM bookings WHERE id = ?' : 'DELETE FROM reviews WHERE id = ?';
        $query = $db->prepare($sql);
        $query->execute([(int) $id]);
        if (!$query->rowCount()) {
            throw new RequestError(404, 'Запись не найдена.');
        }
    }
    respond(['ok' => true]);
} catch (RequestError $error) {
    respond(['error' => $error->getMessage()], $error->status);
} catch (Throwable $error) {
    error_log($error::class . ' in ' . basename($error->getFile()) . ':' . $error->getLine());
    respond(['error' => 'Внутренняя ошибка сервера.'], 500);
}
