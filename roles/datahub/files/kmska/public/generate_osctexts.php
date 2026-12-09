<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    return;
}

require_once dirname(__DIR__) . '/kmska.php';

$db = kmskaDatabase();
$languageIds = [1 => 'en', 2 => 'nl', 3 => 'fr', 4 => 'es', 5 => 'de',
    6 => 'it', 10 => 'ru', 16 => 'ar', 17 => 'zh'];
$languagePostfixes = ['ENG' => 'en', 'DUT' => 'nl', 'FRE' => 'fr', 'SPA' => 'es', 'GER' => 'de',
    'ITA' => 'it', 'RUS' => 'ru', 'ARA' => 'ar', 'CHI' => 'zh'];
$texts = [];
foreach ($db->query('SELECT * FROM vosctexts') as $row) {
    $eventName = $row['eventName'];
    $language = $languageIds[$row['languageID']] ?? 'default';
    $textType = (string) $row['textType'];
    if (preg_match('/^.*_[A-Z]{2,3}$/', $textType)) {
        $index = strrpos($textType, '_');
        $langPostfix = substr($textType, $index + 1);
        $textType = substr($textType, 0, $index);
        if ($language === 'default' && array_key_exists($langPostfix, $languagePostfixes)) {
            $language = $languagePostfixes[$langPostfix];
        }
    }
    $texts[$eventName][$textType][$language] = $row['textEntry'];
}

publishKmskaJson('osctexts.json', $texts);
