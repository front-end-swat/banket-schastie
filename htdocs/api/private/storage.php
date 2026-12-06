<?php
declare(strict_types=1);

function openDatabase(bool $demo): PDO
{
    $file = getenv('DB_PATH') ?: __DIR__ . '/site.sqlite3';
    $database = new PDO('sqlite:' . $file, options: [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $database->exec('PRAGMA busy_timeout = 5000');
    $database->exec('PRAGMA foreign_keys = ON');
    if ((int) $database->query('PRAGMA user_version')->fetchColumn() >= 3) {
        return $database;
    }

    $database->exec('BEGIN IMMEDIATE');
    try {
        $version = (int) $database->query('PRAGMA user_version')->fetchColumn();
        if ($version < 2) {
            $database->exec(file_get_contents(__DIR__ . '/schema.sql'));
        }
        $columns = array_column($database->query('PRAGMA table_info(bookings)')->fetchAll(), 'name');
        if ($version < 1) {
            if (!in_array('status', $columns, true)) {
                $database->exec("ALTER TABLE bookings ADD COLUMN status TEXT NOT NULL DEFAULT 'new'
                    CHECK (status IN ('new', 'in_progress', 'closed'))");
            }
            if (!in_array('service_name', $columns, true)) {
                $database->exec("ALTER TABLE bookings ADD COLUMN service_name TEXT NOT NULL DEFAULT ''");
            }
            seedCatalog($database, $demo);
        }
        if ($version < 3) {
            if (!in_array('event_time', $columns, true)) {
                $database->exec("ALTER TABLE bookings ADD COLUMN event_time TEXT NOT NULL DEFAULT ''");
            }
            if (!in_array('event_type', $columns, true)) {
                $database->exec("ALTER TABLE bookings ADD COLUMN event_type TEXT NOT NULL DEFAULT ''");
            }
            $database->exec('PRAGMA user_version = 3');
        }
        $database->exec('COMMIT');
    } catch (Throwable $error) {
        $database->exec('ROLLBACK');
        throw $error;
    }
    return $database;
}

function seedCatalog(PDO $database, bool $demo): void
{
    if (!(int) $database->query('SELECT COUNT(*) FROM services')->fetchColumn()) {
        $insert = $database->prepare('INSERT INTO services (name, price, badge, features, is_featured) VALUES (?, ?, ?, ?, ?)');
        $insert->execute(['Базовый', 1500, 'Базовый', json_encode(['Банкетное меню', 'Официанты', 'Оформление стола'], JSON_THROW_ON_ERROR), 0]);
        $insert->execute(['Популярный', 2500, 'Популярный', json_encode(['Расширенное меню', 'Бармен', 'Свет и звук', 'Фотозона'], JSON_THROW_ON_ERROR), 1]);
        $insert->execute(['Премиум', 4000, 'Премиум', json_encode(['Премиум-меню', 'Персональный менеджер', 'Оформление зала', 'Фотосъёмка'], JSON_THROW_ON_ERROR), 0]);
    }

    $hasReviews = $database->query("SELECT seq FROM sqlite_sequence WHERE name = 'reviews'")->fetchColumn() !== false;
    if ($demo && !$hasReviews) {
        $insert = $database->prepare('INSERT INTO reviews (author, event, text, stars) VALUES (?, ?, ?, ?)');
        $insert->execute(['Учебный пример', 'Свадьба', 'Удобная рассадка и отличное обслуживание.', 5]);
        $insert->execute(['Учебный пример', 'Корпоратив', 'Подошли меню и техническое оснащение.', 5]);
        $insert->execute(['Учебный пример', 'День рождения', 'Понравились оформление и подача блюд.', 5]);
    }
}

function rateKey(string $scope): string
{
    return hash('sha256', $scope . ':' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
}

function consumeAttempt(PDO $database, string $key, int $window, int $maximum): void
{
    $now = time();
    $database->prepare('DELETE FROM request_limits WHERE started < ?')->execute([$now - 3600]);
    $database->exec('BEGIN IMMEDIATE');
    try {
        $read = $database->prepare('SELECT started, attempts FROM request_limits WHERE key = ?');
        $read->execute([$key]);
        $old = $read->fetch();
        $isCurrent = $old && (int) $old['started'] > $now - $window;
        $count = $isCurrent ? (int) $old['attempts'] : 0;
        if ($count >= $maximum) {
            throw new RequestError(429, 'Слишком много попыток. Попробуйте позже.');
        }
        $save = $database->prepare('INSERT INTO request_limits (key, started, attempts) VALUES (?, ?, ?)
            ON CONFLICT(key) DO UPDATE SET started = excluded.started, attempts = excluded.attempts');
        $save->execute([$key, $isCurrent ? $old['started'] : $now, $count + 1]);
        $database->exec('COMMIT');
    } catch (Throwable $error) {
        $database->exec('ROLLBACK');
        throw $error;
    }
}
