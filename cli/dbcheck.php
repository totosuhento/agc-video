<?php
// Cek kondisi semua file database Nexora:  php cli/dbcheck.php
if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
$root = dirname(__DIR__) . '/storage';
$files = array_merge(glob($root . '/*.sqlite*') ?: [], glob($root . '/sites/*/*.sqlite*') ?: []);
if (!$files) {
    echo "Tidak ada file database di $root\n";
}
foreach ($files as $f) {
    $name = str_replace($root . '/', '', $f);
    $size = filesize($f);
    $head = (string)file_get_contents($f, false, null, 0, 16);
    if (str_ends_with($f, '.sqlite')) {
        $status = $size === 0 ? 'KOSONG' : (str_starts_with($head, 'SQLite format 3') ? 'OK' : 'RUSAK');
    } else {
        $status = 'file pendamping';
    }
    $preview = preg_replace('/[^\x20-\x7E]/', '.', $head);
    echo str_pad($name, 50), str_pad(number_format($size) . ' bytes', 18), str_pad($status, 16), "awal: $preview\n";
}
