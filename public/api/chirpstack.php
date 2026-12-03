<?php
// Integración HTTP de ChirpStack (v4 y v3) para los medidores LoRaWAN de agua:
// ZYsmart (src/agua_lora.php) y Panda PWM-S (src/agua_panda.php, tramas 68 ... 16).
// En ChirpStack: Aplicación -> Integrations -> HTTP
//   Payload encoding: JSON
//   Event endpoint URL: https://dev.minkafab.com:8450/api/chirpstack.php
//   Headers: X-Ingest-Token = 'chirpstack_token' de config/config.php (o 'ingest_token' si no existe)
// ChirpStack envía cada evento con ?event=up|join|status|ack|txack|log; solo se procesan los "up".
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require __DIR__ . '/../../src/ingesta.php';
require __DIR__ . '/../../src/agua_lora.php';
require __DIR__ . '/../../src/agua_panda.php';

// Cada llamada deja una línea en el registro de errores del sitio (medidores_error.log) para diagnóstico.
function cs_log(string $msg): void
{
    // Sin tildes: Apache escapa los caracteres no ASCII del registro (\xc3\xa1...).
    $msg = strtr($msg, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n']);
    error_log('chirpstack: ' . $msg . ' (desde ' . ip_cliente() . ')');
}

$esperado = (string) (config('chirpstack_token') ?: config('ingest_token'));
// mod_php no siempre expone Authorization en $_SERVER: se lee también de getallheaders().
$cab = array_change_key_case(function_exists('getallheaders') ? (getallheaders() ?: []) : [], CASE_LOWER);
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $cab['authorization'] ?? '';
$tok = $_SERVER['HTTP_X_INGEST_TOKEN'] ?? $cab['x-ingest-token'] ?? preg_replace('/^Bearer\s+/i', '', $auth);
// Tolerar espacios, comillas o saltos de línea copiados junto al valor.
$tok = trim((string) $tok, " \t\r\n\"'");
if ($esperado === '' || $esperado === 'CAMBIAR' || !hash_equals($esperado, $tok)) {
    // Diagnóstico sin revelar el token: nombres de cabeceras recibidas y largo del valor.
    $comunes = ['host', 'content-length', 'content-type', 'accept', 'accept-encoding', 'user-agent', 'connection'];
    $recibidas = array_values(array_diff(array_keys($cab), $comunes));
    cs_log('RECHAZADO token invalido o ausente. Cabeceras recibidas: ' . (implode(', ', $recibidas) ?: 'ninguna extra')
        . '. Largo del token recibido: ' . strlen($tok) . ', esperado: ' . strlen($esperado));
    json_out(['error' => 'token inválido'], 403);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'usar POST'], 405);

$evento = $_GET['event'] ?? 'up';
if ($evento !== 'up') { cs_log("evento '$evento' ignorado"); json_out(['ok' => true, 'ignorado' => $evento]); }

$in = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($in)) {
    cs_log('RECHAZADO cuerpo no JSON (en la integración HTTP elija "Payload encoding: JSON", no Protobuf)');
    json_out(['error' => 'JSON inválido (configure "Payload encoding: JSON")'], 400);
}

// DevEUI: v4 deviceInfo.devEui (hex); v3 devEUI (base64).
$dev = $in['deviceInfo']['devEui'] ?? null;
if ($dev === null && isset($in['devEUI'])) {
    $dev = ctype_xdigit($in['devEUI']) ? $in['devEUI'] : bin2hex((string) base64_decode($in['devEUI'], true));
}
$data = base64_decode((string) ($in['data'] ?? ''), true);
if (!$dev || $data === false || $data === '') {
    cs_log('up sin devEui o sin datos: ' . substr(json_encode(array_keys($in)), 0, 200));
    json_out(['ok' => true, 'ignorado' => 'sin devEui o sin datos']);
}

$fcnt = isset($in['fCnt']) ? (int) $in['fCnt'] : null;
// Panda con DR bajo: la trama 68...16 llega partida en varios uplinks de 11 B.
[$frag, $frag_dato] = panda_reensamblar((string) $dev, $data, $fcnt);
if ($frag === 'completa') $data = $frag_dato;
$panda = es_trama_panda($data);
if ($frag === 'parcial') {
    // Trozo intermedio: solo actualiza la conexión (RSSI, hora) hasta que llegue la trama completa.
    $r = ['evento' => 'otro', 'datos' => ['fragmento_bytes' => $frag_dato], 'raw' => bin2hex($data)];
} else {
    $r = $panda ? decodificar_panda($data) : decodificar_agua_lora($data);
}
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
    // Completar modelo y comunicación de los medidores dados de alta solos (no pisa lo editado a mano).
    // Solo con una lectura reconocida: una trama desconocida no dice de qué fabricante es.
    if (($r['evento'] ?? '') === 'lectura') q("UPDATE medidores SET modelo = CASE WHEN modelo = '' THEN ? ELSE modelo END,
              comunicacion = CASE WHEN comunicacion = '' THEN 'LoRaWAN' ELSE comunicacion END
       WHERE id = ?", [$panda ? 'Panda PWM-S' : 'ZYsmart', $res['medidor_id']]);
    // La bajada por LoRaWAN (cola de ChirpStack) aún no está implementada: no dejar comandos "enviados" sin enviar.
    foreach ($res['comandos'] as $c) {
        registrar_envio(['id' => $c['id'], 'error' => 'bajada LoRaWAN aún no implementada']);
    }
    $nota = $frag === 'parcial' ? " (trozo, $frag_dato B acumulados)" : ($frag === 'completa' ? ' (reensamblada)' : '');
    cs_log("up OK dev=$dev fCnt=" . ($in['fCnt'] ?? '?') . ' payload=' . bin2hex($data) . $nota . " medidor_id={$res['medidor_id']}");
    json_out(['ok' => true, 'medidor_id' => $res['medidor_id']]);
} catch (InvalidArgumentException $e) {
    cs_log('RECHAZADO ' . $e->getMessage());
    json_out(['error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    cs_log('ERROR ' . $e->getMessage());
    json_out(['error' => 'error interno'], 500);
}
