<?php
declare(strict_types=1);

require_once __DIR__ . '/kmska.php';

$sql = "SELECT vdatapids._id, vdatapids.dataPid
        FROM vworkpids INNER JOIN vdatapids USING (ID)
        WHERE workPid IS NOT NULL AND workPid <> '' AND workPid NOT LIKE '%not assigned%'
        ORDER BY ID * 1";
$pids = [];
foreach (kmskaDatabase()->query($sql) as $row) {
    $parts = explode('/', (string) $row['dataPid']);
    $pids[$row['_id']] = end($parts);
}
if (!$pids) {
    return;
}

$base = 'https://datahub.kmska.be/oai/?verb=GetRecord&metadataPrefix=oai_lido&identifier=oai:datahub.kmska.be:kmska.be:';
$html = '<html><head><meta charset="utf-8"><title>KMSKA inventarisnummers &gt; PIDs</title>'
    . '<style>th { text-align: left; }</style></head><body><table>'
    . '<tr><th>Inventarisnummer</th><th>PID</th><th>Datahub Record</th></tr>';
$csv = "inventarisnummer,pid,url\n";
foreach ($pids as $inventory => $pid) {
    $url = $base . rawurlencode($pid);
    $link = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
    $html .= '<tr><td>' . htmlspecialchars((string) $inventory, ENT_QUOTES, 'UTF-8') . '</td><td>'
        . htmlspecialchars($pid, ENT_QUOTES, 'UTF-8') . '</td><td><a href="' . $link . '">' . $link . "</a></td></tr>\n";
    $csv .= '"' . implode('","', str_replace('"', '""', [$inventory, $pid, $url])) . "\"\n";
}

publishKmskaFile(__DIR__ . '/public/pids.html', $html . '</table></body></html>', 0644);
publishKmskaFile(__DIR__ . '/public/pids.csv', $csv, 0644);
