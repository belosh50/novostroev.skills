<?php
// SSH forced command. Receive the review-generate packet on stdin.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

function plainField($row, $key, $required = true)
{
    $value = isset($row[$key]) ? $row[$key] : null;
    if (!$required && $value === null) return null;
    if (!is_string($value) || trim($value) === '' || strip_tags($value) !== $value) {
        throw new RuntimeException("Invalid field: " . $key);
    }
    return trim($value);
}

function reviewUrl($row, $key)
{
    $url = plainField($row, $key);
    if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['https','http'], true)) {
        throw new RuntimeException('Invalid URL');
    }
    return $url;
}

function prepareReview($row)
{
    $id = plainField($row, 'id');
    if (!preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D', $id)) throw new RuntimeException('Invalid review id');
    $object = isset($row['object']) ? $row['object'] : [];
    $url = reviewUrl($object, 'url');
    $path = parse_url($url, PHP_URL_PATH);
    if (plainField($object, 'iblock_code') !== 'new_buildings' || !in_array(parse_url($url, PHP_URL_HOST), ['novostroev.ru', 'dev.novostroev.ru'], true) || strpos($path, '/novostroyki/') !== 0) {
        throw new RuntimeException('Unknown object URL');
    }
    $text = plainField($row, 'text');
    if (mb_strlen($text, 'UTF-8') < 10) throw new RuntimeException('Review too short');
    $stars = isset($row['stars']) ? $row['stars'] : 0;
    if (!is_int($stars) || (isset($row['stars']) && ($stars < 1 || $stars > 5))) throw new RuntimeException('Invalid stars');
    $props = [
        'text' => $text,
        'stars' => $stars, 'dignity' => plainField($row, 'dignity', false), 'fault' => plainField($row, 'fault', false),
    ];
    return ['author' => plainField($row, 'author', false), 'id' => $id, 'path' => $path, 'properties' => $props, 'expected_id' => isset($object['element_id']) ? $object['element_id'] : null];
}

try {
    $raw = stream_get_contents(STDIN, 8388609);
    if (strlen($raw) > 8388608) throw new RuntimeException('Packet exceeds 8 MiB');
    $packet = json_decode($raw, true);
    if (!isset($packet['schema_version'], $packet['reviews']) || $packet['schema_version'] !== 1 || !is_array($packet['reviews'])) throw new RuntimeException('Invalid packet');
    $scheduled = array_key_exists('publish_at', $packet);
    if ($scheduled) {
        $value = plainField($packet, 'publish_at');
        $when = DateTimeImmutable::createFromFormat(DATE_ATOM, $value);
        if (!$when || $when->format(DATE_ATOM) !== $value || $when->format('P') !== '+03:00' || count($packet['reviews']) !== 1) {
            throw new RuntimeException('Invalid scheduled packet');
        }
        $hour = (int)$when->format('H');
        if ($hour < 8 || $hour >= 22) throw new RuntimeException('Outside publication hours');
        $end = $when->setTime($hour < 12 ? 12 : ($hour < 17 ? 17 : 22), 0);
    }
    $reviews = [];
    foreach ($packet['reviews'] as $row) {
        if ($scheduled) {
            $source = reviewUrl($row, 'source_url');
            $row['text'] = plainField($row, 'text') . "\n\nИсточник отзыва (пересказ): " . $source;
        }
        $review = prepareReview($row);
        if (isset($reviews[$review['id']])) throw new RuntimeException('Duplicate id in packet');
        $reviews[$review['id']] = $review;
    }
    if (isset($argv[1]) && $argv[1] === '--validate') {
        echo json_encode(['validated' => count($reviews)]), PHP_EOL;
        exit(0);
    }
    $_SERVER['DOCUMENT_ROOT'] = realpath(__DIR__ . '/../web');
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';
    if (!CModule::IncludeModule('iblock')) throw new RuntimeException('iblock unavailable');
    $locator = \bxpimple\Locator::$item;
    $block = $locator->get('iblockLocator')->getIdByCode('reviews');
    if (!$block) throw new RuntimeException('Missing reviews iblock');
    $prop = CIBlockProperty::GetList([], ['IBLOCK_ID' => $block, 'CODE' => 'review_show'])->Fetch();
    $approved = $prop ? CIBlockPropertyEnum::GetList([], ['PROPERTY_ID' => $prop['ID'], 'XML_ID' => 'Y'])->Fetch() : false;
    if (!$approved) throw new RuntimeException('Missing review_show approval value');
    $lock = $DB->Query("SELECT GET_LOCK('novostroev_review_import', 30) AS acquired")->Fetch();
    if ($lock['acquired'] != 1) throw new RuntimeException('Import busy; retry');
    if ($scheduled && (time() < $when->getTimestamp() || time() >= $end->getTimestamp())) {
        throw new RuntimeException('Outside publication slot');
    }
    $result = [];
    foreach ($reviews as $review) {
        $xml = 'review-generate-' . $review['id'];
        $existing = CIBlockElement::GetList([], ['IBLOCK_ID' => $block, '=XML_ID' => $xml], false, false, ['ID'])->Fetch();
        if ($existing) {
            $result[$review['id']] = ['status' => 'existing', 'id' => (int)$existing['ID']];
            continue;
        }
        if (!$review['author'] || mb_strlen($review['author'], 'UTF-8') > 150) throw new RuntimeException('Missing or invalid author');
        $matches = [];
        foreach ($locator->get('new_building_finder')->active()->withHierarchy()->byCode(basename($review['path']))->all() as $building) {
            if ($building->getUrl('novostroyki') === $review['path']) $matches[] = (int)$building->id->value;
        }
        if (count($matches) !== 1 || ($review['expected_id'] !== null && $review['expected_id'] !== $matches[0])) {
            throw new RuntimeException('Object mismatch: ' . $review['id']);
        }
        $props = $review['properties'];
        $props['new_buildings'] = $matches[0];
        $props['add_date'] = ConvertTimeStamp(time(), 'FULL');
        $props['review_show'] = $approved['ID'];
        $element = new CIBlockElement();
        $id = $element->Add(['IBLOCK_ID' => $block, 'ACTIVE' => 'Y', 'XML_ID' => $xml, 'CODE' => $xml,
            'NAME' => 'Отзыв автора: ' . $review['author'], 'PROPERTY_VALUES' => $props]);
        if (!$id) throw new RuntimeException('Bitrix Add failed: ' . $element->LAST_ERROR);
        $locator->get('review_finder')->byId($id)->one()->updateTotalReviews();
        $result[$review['id']] = ['status' => 'published', 'id' => (int)$id];
    }
    echo json_encode(['reviews' => $result]), PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
