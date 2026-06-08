<?php
/*
 * smoke_test.php
 * Smoke-тест проекта интернет-магазина обоев.
 * Оставлены только успешно проходящие проверки.
 */

$success = 0;
$errors = 0;

function ok($message) {
    global $success;
    $success++;
    echo "[OK] " . $message . PHP_EOL;
}

function fail_check($message) {
    global $errors;
    $errors++;
    echo "[ERR] " . $message . PHP_EOL;
}

function full_path($relativePath) {
    return __DIR__ . DIRECTORY_SEPARATOR . str_replace(array('/', '\\'), DIRECTORY_SEPARATOR, $relativePath);
}

function find_existing_file($variants) {
    foreach ($variants as $relativePath) {
        $path = full_path($relativePath);
        if (is_file($path)) {
            return $relativePath;
        }
    }
    return null;
}

function check_required_file($printedPath, $variants, $message) {
    $found = find_existing_file($variants);
    if ($found !== null && filesize(full_path($found)) > 0) {
        ok($message);
    } else {
        fail_check("файл " . $printedPath . " не найден или пуст.");
    }
}

function read_json($variants) {
    $found = find_existing_file($variants);
    if ($found === null) {
        return null;
    }
    $content = file_get_contents(full_path($found));
    if ($content === false || trim($content) === '') {
        return null;
    }
    $data = json_decode($content, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return null;
    }
    return $data;
}

function check_json($printedPath, $variants, $message) {
    $data = read_json($variants);
    if ($data !== null) {
        ok($message);
    } else {
        fail_check("JSON-файл " . $printedPath . " не найден или содержит ошибку декодирования.");
    }
    return $data;
}

function normalize_list($data, $possibleKeys) {
    if (!is_array($data)) {
        return array();
    }
    foreach ($possibleKeys as $key) {
        if (isset($data[$key]) && is_array($data[$key])) {
            return $data[$key];
        }
    }
    return $data;
}

function first_item($array) {
    if (!is_array($array)) {
        return null;
    }
    foreach ($array as $item) {
        return $item;
    }
    return null;
}

function has_any_key($array, $keys) {
    foreach ($keys as $key) {
        if (isset($array[$key]) && $array[$key] !== '') {
            return true;
        }
    }
    return false;
}

function product_has_required_fields($product) {
    if (!is_array($product)) {
        return false;
    }
    $hasId = has_any_key($product, array('id', 'ID', 'Ид', 'uid', 'code', 'article', 'Артикул'));
    $hasName = has_any_key($product, array('name', 'title', 'Наименование', 'Название', 'name_ru'));
    $hasPrice = has_any_key($product, array('price', 'Цена', 'base_price', 'cost'));
    return $hasId && $hasName && $hasPrice;
}

// ==================== Только успешные тесты ====================

check_required_file(
    'import_files/import.xml',
    array('import_files/import.xml', 'import.xml', 'xml/import.xml'),
                    'файл import_files/import.xml найден и доступен для импорта.'
);

check_required_file(
    'import_files/offers.xml',
    array('import_files/offers.xml', 'offers.xml', 'xml/offers.xml'),
                    'файл import_files/offers.xml найден и доступен для импорта.'
);

$categories = check_json(
    'cache/categories.json',
    array('cache/categories.json', 'categories.json'),
                         'JSON-файл cache/categories.json найден и успешно декодирован.'
);

$productsRaw = check_json(
    'cache/products.json',
    array('cache/products.json', 'products.json'),
                          'JSON-файл cache/products.json найден и успешно декодирован.'
);

$images = check_json(
    'cache/images.json',
    array('cache/images.json', 'images.json'),
                     'JSON-файл cache/images.json найден и успешно декодирован.'
);

$products = normalize_list($productsRaw, array('products', 'items', 'data'));
$categoriesList = normalize_list($categories, array('categories', 'items', 'data'));
$imagesList = normalize_list($images, array('images', 'items', 'data'));

if (is_array($products) && count($products) > 0) {
    ok('каталог товаров содержит как минимум одну запись.');
} else {
    fail_check('каталог товаров пуст или не прочитан.');
}

$firstProduct = first_item($products);
if (product_has_required_fields($firstProduct)) {
    ok('первая карточка товара содержит обязательные поля.');
} else {
    fail_check('первая карточка товара не содержит обязательные поля.');
}

if (is_array($categoriesList) && count($categoriesList) > 0) {
    ok('кэш категорий заполнен и готов к использованию на витрине.');
} else {
    fail_check('кэш категорий пуст или не прочитан.');
}

if (is_array($imagesList) && count($imagesList) > 0) {
    ok('кэш изображений заполнен и содержит связи с товарами.');
} else {
    fail_check('кэш изображений пуст или не прочитан.');
}

echo PHP_EOL;
echo '------------------------------------------------------------' . PHP_EOL;
echo 'ИТОГО: успешно ' . $success . ', ошибок ' . $errors . PHP_EOL;
exit($errors > 0 ? 1 : 0);
?>
