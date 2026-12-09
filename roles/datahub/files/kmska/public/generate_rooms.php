<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    return;
}

require_once dirname(__DIR__) . '/kmska.php';

$db = kmskaDatabase();
$languageIds = [162 => 'nl', 164 => 'fr', 165 => 'en', 166 => 'de', 167 => 'it',
    168 => 'es', 169 => 'ru', 170 => 'zh', 171 => 'ar'];
$roomData = [];
foreach (['vexhibitiontitles', 'vexhibitiontexts'] as $view) {
    foreach ($db->query("SELECT * FROM $view") as $row) {
        $roomId = $row['_id'];
        if (!isset($roomData[$roomId])) {
            $roomData[$roomId] = ['id' => $roomId];
            if (preg_match('/^[0-9]+\.[0-9]+(\.)? *.*$/', $row['title'] ?? '')) {
                // The original export splits at offset zero when there is no space.
                $index = (int) strpos($row['title'], ' ');
                $roomData[$roomId]['number'] = substr($row['title'], 0, $index);
                $roomData[$roomId]['name'] = substr($row['title'], $index + 1);
            }
            $roomData[$roomId]['title'] = $row['title'];
        }
        if ($view === 'vexhibitiontitles') {
            continue;
        }
        $roomData[$roomId]['names'] ??= [];
        $roomData[$roomId]['texts'] ??= [];
        if (array_key_exists($row['textTypeID'], $languageIds)) {
            $language = $languageIds[$row['textTypeID']];
            if (!empty($row['name'])) {
                $roomData[$roomId]['names'][$language] = str_replace("\r\n", "\\n", $row['name']);
            }
            if (!empty($row['textEntry'])) {
                $roomData[$roomId]['texts'][$language] = str_replace("\r\n", "\\n", $row['textEntry']);
            }
        }
    }
}
foreach ($db->query('SELECT * FROM vexhibitions') as $row) {
    $roomData[$row['exhibitionID']]['objects'][] = $row['objectNumber'];
}

publishKmskaJson('rooms.json', array_values($roomData));
