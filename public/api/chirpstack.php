<?php
// Integración HTTP de ChirpStack (v4 y v3) para los medidores LoRaWAN.
// En ChirpStack: Aplicación -> Integrations -> HTTP
//   Payload encoding: JSON
//   Event endpoint URL: https://dev.minkafab.com:8450/api/chirpstack.php
//   Headers: X-Ingest-Token = 'chirpstack_token' de config/config.php (o 'ingest_token' si no existe)
// ChirpStack envía cada evento con ?event=up|join|status|ack|txack|log; solo se procesan los "up".
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require __DIR__ . '/../../src/ingesta.php';
require __DIR__ . '/../../src/agua_lora.php';

$esperado = (string) (config('chirpstack_token') ?: config('ingest_token'));
// mod_php no siempre expone Authorization en $_SERVER: se lee también de getallheaders().
$cab = array_change_key_case(function_exists('getallheaders') ? (getallheaders() ?: []) : [], CASE_LOWER);
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $cab['authorization'] ?? '';
$tok = $_SERVER['HTTP_X_INGEST_TOKEN'] ?? $cab['x-ingest-token'] ?? preg_replace('/^Bearer\s+/i', '', $auth);
if ($esperado === '' || $esperado === 'CAMBIAR' || !hash_equals($esperado, (string) $tok)) {
    json_out(['error' => 'token inválido'], 403);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'usar POST'], 405);

$evento = $_GET['event'] ?? 'up';
if ($evento !== 'up') json_out(['ok' => true, 'ignorado' => $evento]);

$in = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($in)) json_out(['error' => 'JSON inválido (configure "Payload encoding: JSON")'], 400);

// DevEUI: v4 deviceInfo.devEui (hex); v3 devEUI (base64).
$dev = $in['deviceInfo']['devEui'] ?? null;
if ($dev === null && isset($in['devEUI'])) {
    $dev = ctype_xdigit($in['devEUI']) ? $in['devEUI'] : bin2hex((string) base64_decode($in['devEUI'], true));
}
$data = base64_decode((string) ($in['data'] ?? ''), true);
if (!$dev || $data === false || $data === '') json_out(['ok' => true, 'ignorado' => 'sin devEui o sin datos']);

$r = decodificar_agua_lora($data);
if ($r === null) json_out(['ok' => true, 'ignorado' => 'payload vacío']);

// Mejor señal entre las pasarelas que recibieron la trama.
$rssi = null; $snr = null;
foreach (($in['rxInfo'] ?? []) as $rx) {
    if (isset($rx['rssi']) && ($rssi === null || $rx['rssi'] > $rssi)) {
        $rssi = (int) $rx['rssi'];
        $snr = $rx['snr'] ?? $rx['loRaSNR'] ?? null;
    }
}
$r['tipo'] = 'agua';
$r['dispositivo_id'] = strtoupper((string) $dev);
$r['desde'] = 'chirpstack' . (isset($in['fCnt']) ? ' fCnt=' . (int) $in['fCnt'] : '');
if ($rssi !== null) {
    $r['rssi'] = $rssi;
    $r['datos']['rssi'] = $rssi;
    $r['datos']['snr'] = $snr;
}
$r['datos']['f_port'] = $in['fPort'] ?? null;
$r['datos']['f_cnt'] = $in['fCnt'] ?? null;

try {
    $res = procesar_reporte($r);
    // La bajada por LoRaWAN (cola de ChirpStack) aún no está implementada: no dejar comandos "enviados" sin enviar.
    foreach ($res['comandos'] as $c) {
        registrar_envio(['id' => $c['id'], 'error' => 'bajada LoRaWAN aún no implementada']);
    }
    json_out(['ok' => true, 'medidor_id' => $res['medidor_id']]);
} catch (InvalidArgumentException $e) {
    json_out(['error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    error_log('chirpstack: ' . $e->getMessage());
    json_out(['error' => 'error interno'], 500);
}
