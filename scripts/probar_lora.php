<?php
// Prueba los decodificadores LoRaWAN (ZYsmart y Panda) sin tocar la base de datos.
// Uso:
//   php scripts/probar_lora.php <payload_hex> [...]
//   php scripts/probar_lora.php --log [DevEUI] [/var/log/apache2/medidores_error.log]
//     (toma las tramas registradas por chirpstack.php: "up OK dev=... payload=...", opcionalmente de un DevEUI)
declare(strict_types=1);
require __DIR__ . '/../src/agua_lora.php';
require __DIR__ . '/../src/agua_panda.php';

$args = array_slice($argv, 1);
$tramas = [];
if (($args[0] ?? '') === '--log') {
    $resto = array_slice($args, 1);
    $filtro = '';
    if ($resto && preg_match('/^[0-9a-fA-F]{16}$/', $resto[0])) $filtro = strtoupper(array_shift($resto));
    $log = $resto[0] ?? '/var/log/apache2/medidores_error.log';
    foreach (file($log) ?: [] as $l) {
        if (preg_match('/dev=([0-9a-fA-F]+).*payload=([0-9a-fA-F]+)/', $l, $m)
            && ($filtro === '' || strtoupper($m[1]) === $filtro)) $tramas[strtolower($m[2])] = strtoupper($m[1]);
    }
    $tramas = array_slice($tramas, -10, null, true); // las 10 últimas distintas
} else {
    foreach ($args as $a) $tramas[strtolower(preg_replace('/\s+/', '', $a))] = '';
}
if (!$tramas) { fwrite(STDERR, "Sin tramas. Uso: php scripts/probar_lora.php <hex> | --log [archivo]\n"); exit(1); }

foreach ($tramas as $hex => $dev) {
    $bin = (string) hex2bin($hex);
    $panda = es_trama_panda($bin);
    $r = $panda ? decodificar_panda($bin) : decodificar_agua_lora($bin);
    echo ($dev ? "DevEUI $dev  " : '') . ($panda ? '[Panda] ' : '[ZYsmart] ') . $hex . "\n";
    echo json_encode($r['datos'] ?? $r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n\n";
}
