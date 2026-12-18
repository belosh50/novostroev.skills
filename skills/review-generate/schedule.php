<?php
// Stable daily shuffle keeps the same slots when a run is retried.
if (PHP_SAPI !== 'cli') exit(1);
$day = new DateTimeImmutable('today', new DateTimeZone('Europe/Moscow'));
$urls = file(__DIR__ . '/daily.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
if (count(array_unique($urls)) !== 6 || count($urls) !== 6) throw new RuntimeException('Expected six buildings');
$plan = [];
foreach ([[8, 12], [12, 17], [17, 22]] as [$start, $end]) {
    $key = $day->format('Y-m-d') . '-' . $start;
    $order = [];
    foreach ($urls as $url) {
        $order[hash('sha256', $key . $url)] = $url;
    }
    ksort($order);
    $step = ($end - $start) * 10;
    foreach (array_values($order) as $index => $url) {
        $offset = hexdec(substr(hash('sha256', $url . $key), 0, 6)) % ($step - 10);
        $time = $day->setTime($start, $step * $index + 5 + $offset);
        $plan[] = [
            'file' => 'daily-' . $key . '-' . basename($url) . '.json',
            'publish_at' => $time->format(DATE_ATOM),
            'url' => $url,
        ];
    }
}
echo json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
