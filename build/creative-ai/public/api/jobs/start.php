<?php
declare(strict_types=1);

require_once __DIR__ . '/../_bootstrap.php';

require_method('POST');
rate_limit('jobs_start', (int) APP_CONFIG['rate_limit_max_job_starts']);

$isMultipart = str_starts_with((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/form-data');
$payload = $isMultipart
    ? json_decode((string) ($_POST['payload_json'] ?? ''), true)
    : read_json_body();

if (!is_array($payload)) {
    error_response('Nieprawidłowe dane zadania.');
}

$source = (string) ($payload['source'] ?? '');
$products = $payload['products'] ?? [];
$brief = $payload['creativeBrief'] ?? null;

if (!in_array($source, ['manual', 'xml'], true)) {
    error_response('Nieprawidłowe źródło produktów.');
}

if (!is_array($brief)) {
    error_response('Brak briefu reklamy.');
}

if ($source === 'xml') {
    $feedToken = safe_token((string) ($payload['feedToken'] ?? ''), 'feed');
    if (!is_file(feed_path($feedToken))) {
        error_response('Nie znaleziono feedu XML.', 404);
    }

    $feed = read_json_file(feed_path($feedToken));
    $selectedIds = $payload['selectedProductIds'] ?? [];
    if (!is_array($selectedIds) || count($selectedIds) === 0) {
        error_response('Wybierz przynajmniej jeden produkt z feedu.');
    }

    $feedProducts = $feed['products'] ?? [];
    $productsById = [];
    foreach ($feedProducts as $product) {
        if (isset($product['item_id']) || isset($product['xml_key'])) {
            $productKey = (string) ($product['xml_key'] ?? $product['item_id']);
            $productsById[$productKey] = $product;
        }
    }

    $products = [];
    foreach ($selectedIds as $selectedId) {
        $selectedId = (string) $selectedId;
        if (isset($productsById[$selectedId])) {
            $products[] = $productsById[$selectedId];
        }
    }

    if (count($products) === 0) {
        error_response('Nie znaleziono wybranych produktów w zapisanym feedzie XML.');
    }

    $payload['products'] = $products;
} elseif (!is_array($products) || count($products) === 0) {
    error_response('Brak produktów do wygenerowania.');
}

validate_job_limits($products, $brief);

$jobToken = make_token('job');
$jobDir = APP_JOBS . DIRECTORY_SEPARATOR . $jobToken;
$inputDir = $jobDir . DIRECTORY_SEPARATOR . 'input';
ensure_directory($jobDir);
ensure_directory($inputDir);

$storedFiles = [];
$styleReferenceFile = null;
$brandLogoFile = null;
if ($isMultipart && isset($_FILES['style_reference_file']) && is_array($_FILES['style_reference_file'])) {
    $file = $_FILES['style_reference_file'];
    if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if ((int) $file['error'] !== UPLOAD_ERR_OK) {
            error_response(upload_error_message((int) $file['error']));
        }

        if ((int) ($file['size'] ?? 0) > (int) APP_CONFIG['max_upload_bytes']) {
            error_response('Referencja stylu przekracza limit rozmiaru.');
        }

        $mimeType = detect_upload_mime((string) $file['tmp_name']);
        if (!str_starts_with($mimeType, 'image/')) {
            error_response('Referencja stylu musi być prawdziwym plikiem graficznym.');
        }

        $styleReferenceDir = $inputDir . DIRECTORY_SEPARATOR . 'style_reference';
        ensure_directory($styleReferenceDir);
        $safeName = sanitize_filename((string) $file['name']);
        $targetPath = $styleReferenceDir . DIRECTORY_SEPARATOR . 'style_reference_' . $safeName;
        if (!move_uploaded_file((string) $file['tmp_name'], $targetPath)) {
            error_response('Nie udało się zapisać referencji stylu.');
        }

        $styleReferenceFile = [
            'original_name' => (string) $file['name'],
            'path' => 'storage/jobs/' . $jobToken . '/input/style_reference/' . basename($targetPath),
            'mime_type' => $mimeType,
            'size_bytes' => (int) ($file['size'] ?? 0),
        ];
    }
}
if ($isMultipart && isset($_FILES['brand_logo_file']) && is_array($_FILES['brand_logo_file'])) {
    $file = $_FILES['brand_logo_file'];
    if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if ((int) $file['error'] !== UPLOAD_ERR_OK) {
            error_response(upload_error_message((int) $file['error']));
        }

        if ((int) ($file['size'] ?? 0) > (int) APP_CONFIG['max_upload_bytes']) {
            error_response('Logo marki przekracza limit rozmiaru.');
        }

        $mimeType = detect_upload_mime((string) $file['tmp_name']);
        if (!str_starts_with($mimeType, 'image/')) {
            error_response('Logo marki musi być prawdziwym plikiem graficznym.');
        }

        $brandLogoDir = $inputDir . DIRECTORY_SEPARATOR . 'logo_reference';
        ensure_directory($brandLogoDir);
        $safeName = sanitize_filename((string) $file['name']);
        $targetPath = $brandLogoDir . DIRECTORY_SEPARATOR . 'logo_reference_' . $safeName;
        if (!move_uploaded_file((string) $file['tmp_name'], $targetPath)) {
            error_response('Nie udało się zapisać logo marki.');
        }

        $brandLogoFile = [
            'original_name' => (string) $file['name'],
            'path' => 'storage/jobs/' . $jobToken . '/input/logo_reference/' . basename($targetPath),
            'mime_type' => $mimeType,
            'size_bytes' => (int) ($file['size'] ?? 0),
        ];
    }
}

if ($source === 'manual') {
    $filesPerProduct = [];

    foreach ($_FILES as $fieldName => $file) {
        if (in_array($fieldName, ['style_reference_file', 'brand_logo_file'], true)) {
            continue;
        }

        if (!isset($file['tmp_name'], $file['error'], $file['name'])) {
            continue;
        }

        if ((int) $file['error'] !== UPLOAD_ERR_OK) {
            error_response(upload_error_message((int) $file['error']));
        }

        if ((int) ($file['size'] ?? 0) > (int) APP_CONFIG['max_upload_bytes']) {
            error_response('Plik przekracza limit rozmiaru.');
        }

        if (!preg_match('/^product_(\d+)_file_(\d+)$/', (string) $fieldName, $matches)) {
            error_response('Nieprawidłowe pole uploadu.');
        }

        $productIndex = (int) $matches[1];
        $product = $products[$productIndex] ?? null;
        if (!is_array($product)) {
            error_response('Upload nie pasuje do produktu.');
        }

        $filesPerProduct[$productIndex] = ($filesPerProduct[$productIndex] ?? 0) + 1;
        if ($filesPerProduct[$productIndex] > (int) APP_CONFIG['max_product_images']) {
            error_response('Za dużo plików dla jednego produktu. Limit: ' . (int) APP_CONFIG['max_product_images'] . '.');
        }

        $mimeType = detect_upload_mime((string) $file['tmp_name']);
        if (!str_starts_with($mimeType, 'image/')) {
            error_response('Dozwolone są tylko prawdziwe pliki graficzne.');
        }

        $itemToken = sanitize_filename((string) ($product['id'] ?? ('product_' . ($productIndex + 1))));
        $productInputDir = $inputDir . DIRECTORY_SEPARATOR . $itemToken;
        ensure_directory($productInputDir);

        $safeName = sanitize_filename((string) $file['name']);
        $targetPath = $productInputDir . DIRECTORY_SEPARATOR . $fieldName . '_' . $safeName;
        if (!move_uploaded_file((string) $file['tmp_name'], $targetPath)) {
            error_response('Nie udało się przenieść uploadowanego pliku.');
        }

        $storedFiles[] = [
            'field' => $fieldName,
            'product_index' => $productIndex,
            'item_token' => $itemToken,
            'original_name' => (string) $file['name'],
            'path' => 'storage/jobs/' . $jobToken . '/input/' . $itemToken . '/' . basename($targetPath),
            'mime_type' => $mimeType,
            'size_bytes' => (int) ($file['size'] ?? 0),
        ];
    }

    if (count($storedFiles) === 0) {
        error_response('Brak plików graficznych do zapisania.');
    }
}

$job = [
    'job_token' => $jobToken,
    'source' => $source,
    'status' => 'pending',
    'current_step' => 'pending',
    'progress' => 0,
    'label' => 'Oczekuje w kolejce',
    'download_url' => null,
    'errors' => [],
    'stored_files' => $storedFiles,
    'payload' => $payload,
    'created_at' => date(DATE_ATOM),
    'updated_at' => date(DATE_ATOM),
];

write_json_file(job_path($jobToken), $job);

$pdo = db();
$pdo->beginTransaction();

try {
    $stmt = $pdo->prepare("
        INSERT INTO jobs (
            public_token,
            source,
            status,
            current_step,
            progress_current,
            progress_total,
            input_json,
            result_json,
            error_json,
            started_at
        ) VALUES (
            :public_token,
            :source,
            'pending',
            'pending',
            0,
            100,
            :input_json,
            NULL,
            JSON_ARRAY(),
            NULL
        )
    ");
    $stmt->execute([
        'public_token' => $jobToken,
        'source' => $source,
        'input_json' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);

    $jobId = (int) $pdo->lastInsertId();
    $itemStmt = $pdo->prepare("
        INSERT INTO job_items (
            job_id,
            item_token,
            product_name,
            status,
            input_json
        ) VALUES (
            :job_id,
            :item_token,
            :product_name,
            'pending',
            :input_json
        )
    ");

    $itemIdsByToken = [];
    $itemIdsByIndex = [];
    foreach ($products as $index => $product) {
        $itemToken = (string) ($product['item_id'] ?? $product['id'] ?? ('product_' . ($index + 1)));
        $itemStmt->execute([
            'job_id' => $jobId,
            'item_token' => $itemToken,
            'product_name' => (string) ($product['name'] ?? 'Produkt ' . ($index + 1)),
            'input_json' => json_encode($product, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $itemIdsByToken[$itemToken] = (int) $pdo->lastInsertId();
        $itemIdsByIndex[$index] = (int) $pdo->lastInsertId();
    }

    if ($storedFiles) {
        $fileStmt = $pdo->prepare("
            INSERT INTO job_files (
                job_id,
                job_item_id,
                type,
                path,
                original_name,
                mime_type,
                size_bytes
            ) VALUES (
                :job_id,
                :job_item_id,
                'input',
                :path,
                :original_name,
                :mime_type,
                :size_bytes
            )
        ");

        foreach ($storedFiles as $file) {
            $jobItemId = $itemIdsByIndex[(int) $file['product_index']] ?? $itemIdsByToken[(string) $file['item_token']] ?? null;
            $fileStmt->execute([
                'job_id' => $jobId,
                'job_item_id' => $jobItemId,
                'path' => $file['path'],
                'original_name' => $file['original_name'],
                'mime_type' => $file['mime_type'],
                'size_bytes' => $file['size_bytes'],
            ]);
        }
    }

    if ($styleReferenceFile) {
        $styleFileStmt = $pdo->prepare("
            INSERT INTO job_files (
                job_id,
                job_item_id,
                type,
                path,
                original_name,
                mime_type,
                size_bytes
            ) VALUES (
                :job_id,
                NULL,
                'style_reference',
                :path,
                :original_name,
                :mime_type,
                :size_bytes
            )
        ");
        $styleFileStmt->execute([
            'job_id' => $jobId,
            'path' => $styleReferenceFile['path'],
            'original_name' => $styleReferenceFile['original_name'],
            'mime_type' => $styleReferenceFile['mime_type'],
            'size_bytes' => $styleReferenceFile['size_bytes'],
        ]);
    }

    if ($brandLogoFile) {
        $brandLogoStmt = $pdo->prepare("
            INSERT INTO job_files (
                job_id,
                job_item_id,
                type,
                path,
                original_name,
                mime_type,
                size_bytes
            ) VALUES (
                :job_id,
                NULL,
                'logo_reference',
                :path,
                :original_name,
                :mime_type,
                :size_bytes
            )
        ");
        $brandLogoStmt->execute([
            'job_id' => $jobId,
            'path' => $brandLogoFile['path'],
            'original_name' => $brandLogoFile['original_name'],
            'mime_type' => $brandLogoFile['mime_type'],
            'size_bytes' => $brandLogoFile['size_bytes'],
        ]);
    }

    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    error_response('Nie udało się zapisać joba w bazie danych.', 500, [
        'details' => $e->getMessage(),
    ]);
}

json_response([
    'job_token' => $jobToken,
    'status' => 'pending',
]);

function detect_upload_mime(string $path): string
{
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    if ($finfo === false) {
        return 'application/octet-stream';
    }

    $mimeType = finfo_file($finfo, $path) ?: 'application/octet-stream';
    finfo_close($finfo);

    return strtolower((string) $mimeType);
}

function upload_error_message(int $error): string
{
    return match ($error) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Plik przekracza limit rozmiaru uploadu.',
        UPLOAD_ERR_PARTIAL => 'Plik został przesłany tylko częściowo.',
        UPLOAD_ERR_NO_FILE => 'Nie wybrano pliku.',
        UPLOAD_ERR_NO_TMP_DIR => 'Brak katalogu tymczasowego uploadu na serwerze.',
        UPLOAD_ERR_CANT_WRITE => 'Serwer nie może zapisać uploadowanego pliku.',
        UPLOAD_ERR_EXTENSION => 'Upload został przerwany przez rozszerzenie PHP.',
        default => 'Nie udało się zapisać jednego z plików.',
    };
}
