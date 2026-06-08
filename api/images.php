<?php
/**
 * File: api/images.php
 *
 * API для управления изображениями товаров.
 *
 * Обрабатывает POST-запросы для загрузки изображений и DELETE для удаления.
 * Поддерживает до 6 изображений на товар, проверяет авторизацию и CSRF.
 */

// Запуск сессии для проверки авторизации
session_start();

// Подключение конфигурационного файла
require_once __DIR__ . '/../config.php';

// Установка заголовка для JSON-ответа
header('Content-Type: application/json; charset=utf-8');

// Проверка авторизации и роли
if (!isset($_SESSION['logged_in']) || !in_array($_SESSION['role'] ?? '', ['admin', 'developer'])) {
    http_response_code(403);
    echo json_encode(['error' => 'Доступ запрещён']);
    exit;
}

// Проверка CSRF-токена
$input = ($_SERVER['REQUEST_METHOD'] === 'POST') ? $_POST : json_decode(file_get_contents('php://input'), true) ?? [];
$csrf_token = $input['csrf_token'] ?? '';
if (empty($csrf_token) || $csrf_token !== ($_SESSION['csrf_token'] ?? '')) {
    http_response_code(403);
    echo json_encode(['error' => 'CSRF проверка не пройдена']);
    exit;
}

// Путь к файлу с информацией об изображениями
$images_file = CACHE_DIR . 'images.json';

// Загрузка текущих данных об изображениях
$images_data = file_exists($images_file) ? json_decode(file_get_contents($images_file), true) ?? [] : [];

// Функция для обновления images.json и версии сайта
function updateImagesData($images_data, $images_file) {
    file_put_contents($images_file, json_encode($images_data, JSON_UNESCAPED_UNICODE));
    file_put_contents(CACHE_DIR . 'last_update.txt', time());
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Обработка загрузки изображения
    $product_id = $input['product_id'] ?? '';
    $index = (int)($input['index'] ?? 0);
    if (!$product_id || $index < 0 || $index > 5) {
        http_response_code(400);
        echo json_encode(['error' => 'Неверные параметры']);
        exit;
    }

    if (!isset($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
        http_response_code(400);
        echo json_encode(['error' => 'Ошибка загрузки файла']);
        exit;
    }

    // Проверка MIME-типа
    $allowed_types = [
        'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp', 
        'image/svg+xml', 'image/tiff', 'image/heic', 'image/avif'
    ];
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $_FILES['image']['tmp_name']);
    finfo_close($finfo);
    if (!in_array($mime, $allowed_types)) {
        http_response_code(400);
        echo json_encode(['error' => 'Недопустимый формат файла. Разрешены: jpg, jpeg, png, gif, bmp, webp, svg, tiff, heic, avif']);
        exit;
    }

    // Проверка размера файла (максимум 10 МБ)
    if ($_FILES['image']['size'] > 10 * 1024 * 1024) {
        http_response_code(400);
        echo json_encode(['error' => 'Файл слишком большой (максимум 10 МБ)']);
        exit;
    }

    // Генерация уникального имени файла
    $ext = pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION);
    $filename = uniqid('img_') . '.' . $ext;
    $destination = IMAGES_DIR . $filename;

    // Перемещение файла
    if (move_uploaded_file($_FILES['image']['tmp_name'], $destination)) {
        // Обновление images.json
        if (!isset($images_data[$product_id])) {
            $images_data[$product_id] = array_fill(0, 6, '');
        }

        // Удаление старого файла, если он существует
        if (!empty($images_data[$product_id][$index]) && file_exists(IMAGES_DIR . $images_data[$product_id][$index])) {
            unlink(IMAGES_DIR . $images_data[$product_id][$index]);
        }

        $images_data[$product_id][$index] = $filename;
        updateImagesData($images_data, $images_file);

        echo json_encode(['success' => true]);
    } else {
        http_response_code(500);
        echo json_encode(['error' => 'Ошибка при сохранении файла']);
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
    // Обработка удаления изображения
    $product_id = $input['product_id'] ?? '';
    $index = (int)($input['index'] ?? 0);
    if (!$product_id || $index < 0 || $index > 5) {
        http_response_code(400);
        echo json_encode(['error' => 'Неверные параметры']);
        exit;
    }

    if (isset($images_data[$product_id][$index]) && !empty($images_data[$product_id][$index])) {
        $filename = $images_data[$product_id][$index];
        if (file_exists(IMAGES_DIR . $filename)) {
            unlink(IMAGES_DIR . $filename);
        }
        $images_data[$product_id][$index] = '';
        updateImagesData($images_data, $images_file);

        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => true]); // Ничего не удаляем, если изображения нет
    }
} else {
    http_response_code(405);
    echo json_encode(['error' => 'Метод не поддерживается']);
}

exit;

?>