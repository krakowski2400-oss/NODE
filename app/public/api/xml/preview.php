<?php
declare(strict_types=1);

require_once __DIR__ . '/../_bootstrap.php';

require_method('POST');
rate_limit('xml_preview');

$xmlUrl = trim((string) ($_POST['xml_url'] ?? ''));
$hasFile = isset($_FILES['xml_file']) && is_uploaded_file($_FILES['xml_file']['tmp_name']);

if ($xmlUrl === '' && !$hasFile) {
    $body = read_json_body();
    $xmlUrl = trim((string) ($body['xml_url'] ?? ''));
}

if ($xmlUrl === '' && !$hasFile) {
    error_response('Podaj URL feedu albo wgraj plik XML.');
}

if ($xmlUrl !== '') {
    validate_remote_url($xmlUrl, 'URL feedu XML');
}

$xmlContent = '';
if ($hasFile) {
    $xmlContent = (string) file_get_contents($_FILES['xml_file']['tmp_name']);
} elseif ($xmlUrl !== '') {
    $context = stream_context_create([
        'http' => [
            'timeout' => 12,
            'follow_location' => 1,
            'user_agent' => 'ProductCreativeGenerator/0.1',
        ],
    ]);
    $downloaded = @file_get_contents($xmlUrl, false, $context);
    if ($downloaded === false) {
        error_response('Nie udało się pobrać feedu XML.');
    }
    $xmlContent = $downloaded;
}

if (strlen($xmlContent) > (int) APP_CONFIG['max_xml_bytes']) {
    error_response('Feed XML jest za duży. Limit MVP to 5 MB.');
}

$products = parse_feed_products($xmlContent);
if (count($products) === 0) {
    error_response('Nie znaleziono produktów ze zdjęciami w feedzie XML.');
}

$feedToken = make_token('feed');

write_json_file(feed_path($feedToken), [
    'feed_token' => $feedToken,
    'source' => $xmlUrl !== '' ? 'url' : 'file',
    'xml_url' => $xmlUrl,
    'products' => $products,
    'created_at' => date(DATE_ATOM),
]);

json_response([
    'feed_token' => $feedToken,
    'products' => $products,
]);

function parse_feed_products(string $xmlContent): array
{
    libxml_use_internal_errors(true);
    $xml = simplexml_load_string($xmlContent, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
    if (!$xml) {
        error_response('Nieprawidłowy plik XML.');
    }

    register_feed_namespaces($xml);
    $nodes = $xml->xpath('//item') ?: [];
    $productNodes = $xml->xpath('//product') ?: [];
    $nodes = array_merge($nodes, $productNodes);

    if (count($nodes) === 0) {
        $nodes = [$xml];
    }

    $products = [];
    $seenItemIds = [];
    foreach ($nodes as $index => $node) {
        $imageUrls = extract_image_urls($node);
        if (count($imageUrls) === 0) {
            continue;
        }

        $itemId = first_text($node, ['g:id', 'id', 'item_id', 'sku', 'mpn']);
        $sourceItemId = $itemId !== '' ? $itemId : 'item_' . ($index + 1);
        $seenItemIds[$sourceItemId] = ($seenItemIds[$sourceItemId] ?? 0) + 1;
        $xmlKey = $seenItemIds[$sourceItemId] === 1
            ? $sourceItemId
            : $sourceItemId . '__' . $seenItemIds[$sourceItemId];
        $name = first_text($node, ['g:title', 'title', 'name']);

        $products[] = [
            'item_id' => $xmlKey,
            'source_item_id' => $sourceItemId,
            'name' => $name !== '' ? $name : 'Produkt ' . ($index + 1),
            'product_url' => first_text($node, ['g:link', 'link', 'url', 'product_url']),
            'image_urls' => array_slice($imageUrls, 0, (int) APP_CONFIG['max_product_images']),
            'price' => first_text($node, ['g:price', 'price', 'sale_price']),
            'brand' => first_text($node, ['g:brand', 'brand', 'manufacturer']),
            'category' => first_text($node, ['g:product_type', 'g:google_product_category', 'category', 'product_type']),
        ];

        $maxPreviewProducts = (int) APP_CONFIG['max_preview_products'];
        if ($maxPreviewProducts > 0 && count($products) >= $maxPreviewProducts) {
            break;
        }
    }

    return $products;
}

function first_text(SimpleXMLElement $node, array $paths): string
{
    register_feed_namespaces($node);

    foreach ($paths as $path) {
        $result = $node->xpath($path);
        if (is_array($result) && isset($result[0])) {
            $value = trim((string) $result[0]);
            if ($value !== '') {
                return $value;
            }
        }
    }

    return '';
}

function extract_image_urls(SimpleXMLElement $node): array
{
    register_feed_namespaces($node);

    $urls = [];
    $descendants = $node->xpath('.//*') ?: [];

    foreach ($descendants as $element) {
        $tag = $element->getName();
        $text = trim((string) $element);

        if ($text !== '' && str_starts_with($text, 'http') && (
            str_contains($tag, 'image_link') ||
            str_contains($tag, 'additional_image_link') ||
            str_contains($tag, 'image')
        )) {
            $urls[] = $text;
        }

        foreach ($element->attributes() as $attributeName => $attributeValue) {
            $value = trim((string) $attributeValue);
            if ((string) $attributeName === 'url' && str_starts_with($value, 'http')) {
                $urls[] = $value;
            }
        }
    }

    return array_values(array_unique($urls));
}

function register_feed_namespaces(SimpleXMLElement $node): void
{
    $node->registerXPathNamespace('g', 'http://base.google.com/ns/1.0');
}
