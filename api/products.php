<?php
/**
 * File: api/products.php
 *
 * API для получения списка товаров и сохранения описаний.
 *
 * Обрабатывает GET-запросы для получения товаров с фильтрами (категория, поиск, сортировка, пагинация, ID)
 * и POST-запросы для сохранения описаний товаров (только для админов).
 */
// Подключение конфигурационного файла
require_once __DIR__ . '/../config.php';
// Запуск сессии для проверки роли пользователя
session_start();
// Установка заголовка для JSON-ответа
header('Content-Type: application/json; charset=utf-8');
// Парсинг параметров запроса для GET
$category_id = isset($_GET['category']) ? (string)$_GET['category'] : '';
$search = $_GET['search'] ?? '';
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = max(1, (int)($_GET['limit'] ?? 30));
$sort = $_GET['sort'] ?? '';
$sort_photo = $_GET['sort_photo'] ?? ''; // Новая сортировка по фото
$show_zero = isset($_GET['show_zero']) && $_GET['show_zero'] === '1'; // Флаг показа нулевых остатков (по умолчанию false)
$show_sale = isset($_GET['show_sale']) && $_GET['show_sale'] === '1'; // Новый флаг показа только распродажи
$product_id = isset($_GET['id']) ? (string)$_GET['id'] : '';
$debug = isset($_GET['debug']);
// Пути к файлам кэша
$products_file = CACHE_DIR . 'products.json';
$categories_file = CACHE_DIR . 'categories.json';
$images_file = CACHE_DIR . 'images.json';
$descriptions_file = CACHE_DIR . 'descriptions.json';
// Проверка роли пользователя
$is_admin = isset($_SESSION['logged_in']) && in_array($_SESSION['role'] ?? '', ['admin', 'developer']);
// Функция для загрузки JSON-файла
function loadJson($file) {
    return file_exists($file) ? json_decode(file_get_contents($file), true) ?? [] : [];
}
// Обработка POST-запроса
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!$input) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid JSON input']);
        exit;
    }
    $csrf_token = $input['csrf_token'] ?? '';
    if ($csrf_token !== ($_SESSION['csrf_token'] ?? '')) {
        http_response_code(403);
        echo json_encode(['error' => 'CSRF token mismatch']);
        exit;
    }
    if (!$is_admin) {
        http_response_code(403);
        echo json_encode(['error' => 'Access denied']);
        exit;
    }
    $action = $input['action'] ?? '';
    $products = loadJson($products_file);
    $descriptions = loadJson($descriptions_file);
    if ($action === 'batch_description') {
        // Массовое обновление описания для категории
        $category_id = $input['category_id'] ?? '';
        $description = $input['description'] ?? '';
        if (!$category_id) {
            http_response_code(400);
            echo json_encode(['error' => 'Category ID required']);
            exit;
        }
        // Загрузка категорий
        $categories_raw = loadJson($categories_file);
        // Построение карты потомков категорий
        $childrenMap = [];
        foreach ($categories_raw as $cat_id => $cat) {
            $pid = $cat['parent_id'] ?? '';
            if (!isset($childrenMap[$pid])) $childrenMap[$pid] = [];
            $childrenMap[$pid][] = $cat_id;
        }
        // Сбор всех подкатегорий
        $allowedCategories = collectDescendants($category_id, $childrenMap);
        // Обновление описаний для товаров в категории и подкатегориях
        foreach ($products as $p) {
            if (in_array($p['category_id'] ?? '', $allowedCategories)) {
                if ($description !== '') {
                    $descriptions[$p['id']] = $description;
                } else {
                    unset($descriptions[$p['id']]);
                }
            }
        }
    } else {
        // Одиночное обновление описания
        $product_id = $input['product_id'] ?? '';
        $description = $input['description'] ?? '';
        if (!$product_id) {
            http_response_code(400);
            echo json_encode(['error' => 'Product ID required']);
            exit;
        }
        $found = false;
        foreach ($products as $p) {
            if ($p['id'] == $product_id) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            http_response_code(404);
            echo json_encode(['error' => 'Product not found']);
            exit;
        }
        if ($description !== '') {
            $descriptions[$product_id] = $description;
        } else {
            unset($descriptions[$product_id]);
        }
    }
    // Сохранение обновленных описаний
    if (file_put_contents($descriptions_file, json_encode($descriptions, JSON_UNESCAPED_UNICODE))) {
        // Обновляем глобальную версию сайта
        file_put_contents(CACHE_DIR . 'last_update.txt', time());
        echo json_encode(['success' => true]);
    } else {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to save descriptions']);
    }
    exit;
}
// Проверка существования файла продуктов
if (!file_exists($products_file)) {
    http_response_code(500);
    echo json_encode(['error' => 'products.json not found']);
    exit;
}
// Загрузка данных
$products = loadJson($products_file);
$categories_raw = loadJson($categories_file);
$images_data = loadJson($images_file);
$descriptions_data = loadJson($descriptions_file);
// Нормализация списка категорий
$categories_list = [];
if (!empty($categories_raw)) {
    $keys = array_keys($categories_raw);
    $is_assoc = ($keys !== range(0, count($categories_raw) - 1));
    if ($is_assoc) {
        foreach ($categories_raw as $key => $val) {
            if (!is_array($val)) {
                $categories_list[] = ['id' => (string)$key, 'parent_id' => '', 'name' => $val];
                continue;
            }
            $id = isset($val['id']) ? (string)$val['id'] : (string)$key;
            $parent = isset($val['parent_id']) ? (string)$val['parent_id'] : (isset($val['parent']) ? (string)$val['parent'] : '');
            $name = isset($val['name']) ? (string)$val['name'] : (string)$key;
            $categories_list[] = ['id' => trim($id), 'parent_id' => trim($parent), 'name' => trim($name)];
        }
    } else {
        $stack = $categories_raw;
        while (!empty($stack)) {
            $node = array_pop($stack);
            if (!is_array($node)) continue;
            $id = isset($node['id']) ? (string)$node['id'] : (isset($node['Ид']) ? (string)$node['Ид'] : '');
            $parent = isset($node['parent_id']) ? (string)$node['parent_id'] : (isset($node['parent']) ? (string)$node['parent'] : (isset($node['parentId']) ? (string)$node['parentId'] : ''));
            $name = isset($node['name']) ? (string)$node['name'] : '';
            if ($id !== '') {
                $categories_list[] = ['id' => trim($id), 'parent_id' => trim($parent), 'name' => trim($name)];
            }
            if (isset($node['children']) && is_array($node['children'])) {
                foreach ($node['children'] as $child) {
                    if (is_array($child) && !isset($child['parent_id']) && isset($node['id'])) {
                        if (!isset($child['parent_id'])) $child['parent_id'] = $node['id'];
                    }
                    $stack[] = $child;
                }
            }
        }
    }
}
// Построение карты потомков категорий
$childrenMap = [];
foreach ($categories_list as $cat) {
    $cid = (string)($cat['id'] ?? '');
    $pid = (string)($cat['parent_id'] ?? '');
    if ($cid === '') continue;
    if (!isset($childrenMap[$pid])) $childrenMap[$pid] = [];
    if (!in_array($cid, $childrenMap[$pid], true)) $childrenMap[$pid][] = $cid;
}
/**
 * Рекурсивно собирает всех потомков категории.
 *
 * @param string $startId ID стартовой категории.
 * @param array $childrenMap Карта потомков категорий.
 * @return array Массив ID потомков.
 */
function collectDescendants($startId, $childrenMap) {
    $startId = (string)$startId;
    $result = [];
    $stack = [$startId];
    while (!empty($stack)) {
        $cur = array_pop($stack);
        if ($cur === '') continue;
        if (!in_array($cur, $result, true)) {
            $result[] = $cur;
            if (isset($childrenMap[$cur])) {
                foreach ($childrenMap[$cur] as $child) {
                    if (!in_array($child, $result, true)) {
                        $stack[] = $child;
                    }
                }
            }
        }
    }
    return $result;
}
// Вычисление даты последнего изменения import.xml
$import_file = IMPORT_DIR . 'import.xml';
$import_date = file_exists($import_file) ? date('d.m.Y', filemtime($import_file)) : 'неизвестна';
// Обработка запроса на конкретный товар
if ($product_id) {
    $product = null;
    foreach ($products as $p) {
        if ($p['id'] == $product_id && (isset($p['quantity']) && $p['quantity'] > 0 || $show_zero)) {
            $product = $p;
            break;
        }
    }
    if (!$product) {
        http_response_code(404);
        echo json_encode(['error' => 'Product not found or out of stock']);
        exit;
    }
    // Замена фамилий в артикуле для не-админов
    $product['article'] = replaceArticle($product['article'] ?? '', $is_admin);
    $images = isset($images_data[$product_id]) ? array_pad($images_data[$product_id], 6, '') : array_fill(0, 6, '');
    $product['images'] = array_map(function($img) {
        return $img && file_exists(IMAGES_DIR . $img) ? 'images/' . $img : 'linear-gradient(135deg, #00a6df, #59c3ff)';
    }, $images);
    $product['description'] = $descriptions_data[$product_id] ?? null;
    $product['category_name'] = null;
    foreach ($categories_list as $cat) {
        if ($cat['id'] == ($product['category_id'] ?? '')) {
            $product['category_name'] = $cat['name'] ?: 'Без названия';
            break;
        }
    }
    $product['import_date'] = $import_date;
    echo json_encode(['product' => $product], JSON_UNESCAPED_UNICODE);
    exit;
}
// Фильтрация категорий
$allowedCategories = null;
if ($category_id !== '') {
    $category_id = trim((string)$category_id);
    $allIds = array_column($categories_list, 'id');
    if (in_array($category_id, $allIds, true) || isset($childrenMap[$category_id])) {
        $allowedCategories = collectDescendants($category_id, $childrenMap);
    } else {
        $allowedCategories = [$category_id];
    }
    $allowedCategories = array_values(array_unique(array_map('trim', $allowedCategories)));
}
/**
 * Нормализует строку для поиска (удаляет лишние пробелы, приводит к нижнему регистру).
 *
 * @param string $str Исходная строка.
 * @return string Нормализованная строка.
 */
function normalizeString($str) {
    if (!is_string($str)) return '';
    $str = trim(preg_replace('/\s+/', ' ', $str));
    if (function_exists('normalizer_normalize')) {
        $str = normalizer_normalize($str, Normalizer::FORM_C);
    }
    return mb_strtolower($str, 'UTF-8');
}
// Фильтрация продуктов
$filtered = [];
$search_normalized = normalizeString($search);
$search_words = array_filter(explode(' ', $search_normalized));
foreach ($products as $p) {
    if (!$show_zero && (!isset($p['quantity']) || $p['quantity'] <= 0)) continue;
    if ($allowedCategories !== null) {
        $pid = isset($p['category_id']) ? (string)trim($p['category_id']) : '';
        if ($pid === '' || !in_array($pid, $allowedCategories, true)) {
            continue;
        }
    }
    if ($search) {
        $name = normalizeString($p['name'] ?? '');
        $article = normalizeString($p['article'] ?? '');
        $match = false;
        foreach ($search_words as $word) {
            if ($word === '') continue;
            if (strpos($name, $word) !== false || strpos($article, $word) !== false) {
                $match = true;
                break;
            }
        }
        if (!$match) continue;
    }
    // Новый фильтр: только распродажа
    if ($show_sale) {
        $name_normalized = normalizeString($p['name'] ?? '');
        if (strpos($name_normalized, 'распродажа') === false) continue;
    }
    $p['main_image'] = isset($images_data[$p['id']][0]) && !empty($images_data[$p['id']][0]) && file_exists(IMAGES_DIR . $images_data[$p['id']][0])
        ? 'images/' . $images_data[$p['id']][0]
        : 'linear-gradient(135deg, #00a6df, #59c3ff)';
   
    $p['description'] = $descriptions_data[$p['id']] ?? null;
   
    // Замена фамилий в артикуле для не-админов
    $p['article'] = replaceArticle($p['article'] ?? '', $is_admin);
    $p['import_date'] = $import_date;
   
    $filtered[] = $p;
}
// Сортировка продуктов
if ($sort === 'price_asc') {
    usort($filtered, function($a, $b) {
        return ($a['price'] ?? 0) <=> ($b['price'] ?? 0);
    });
} elseif ($sort === 'price_desc') {
    usort($filtered, function($a, $b) {
        return ($b['price'] ?? 0) <=> ($a['price'] ?? 0);
    });
}
// Дополнительная сортировка по фото (после сортировки по цене)
if ($sort_photo === 'with_photo') {
    usort($filtered, function($a, $b) {
        $a_has_photo = $a['main_image'] !== 'linear-gradient(135deg, #00a6df, #59c3ff)';
        $b_has_photo = $b['main_image'] !== 'linear-gradient(135deg, #00a6df, #59c3ff)';
        if ($a_has_photo === $b_has_photo) return 0;
        return $a_has_photo ? -1 : 1; // Сначала с фото
    });
} elseif ($sort_photo === 'no_photo') {
    usort($filtered, function($a, $b) {
        $a_has_photo = $a['main_image'] !== 'linear-gradient(135deg, #00a6df, #59c3ff)';
        $b_has_photo = $b['main_image'] !== 'linear-gradient(135deg, #00a6df, #59c3ff)';
        if ($a_has_photo === $b_has_photo) return 0;
        return $a_has_photo ? 1 : -1; // Сначала без фото
    });
}
// Пагинация
$total = count($filtered);
$total_pages = (int)ceil($total / $limit);
$offset = ($page - 1) * $limit;
$paged = array_slice($filtered, $offset, $limit);
// Формирование ответа
$response = [
    'products' => array_values($paged),
    'page' => $page,
    'pages' => $total_pages,
    'total' => $total,
];
if ($debug) {
    $response['debug'] = [
        'requested_category' => $category_id,
        'allowedCategories' => $allowedCategories,
        'categories_list_count' => count($categories_list),
        'childrenMap_sample' => array_slice($childrenMap, 0, 10, true),
        'matched_by_allowed_count' => array_reduce($allowedCategories ?? [], function($carry, $cid) use ($products) {
            $cnt = 0;
            foreach ($products as $p) {
                if ((string)trim($p['category_id'] ?? '') === (string)$cid) $cnt++;
            }
            return $carry + $cnt;
        }, 0)
    ];
    error_log("api/products debug: category={$category_id}; allowedCount=" . count($allowedCategories ?? []) . "; matched_by_allowed=" . ($response['debug']['matched_by_allowed_count'] ?? 0));
}
echo json_encode($response, JSON_UNESCAPED_UNICODE);
exit;
?>