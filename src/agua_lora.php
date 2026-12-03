<?php
declare(strict_types=1);

/**
 * Decodifica el payload LoRaWAN (FRMPayload, ya descifrado por ChirpStack) de los medidores de agua
 * ZYsmart. Es el mismo protocolo que WiFi/4G pero SIN el ID de 8 bytes delante y sin RSSI/SNR
 * (esos vienen de la pasarela en rxInfo).
 *
 * Trama de lectura real (DN25, 2026-12-02), 25 bytes:
 *   02 | 03 00 00 15 08 26 20 | 00 00 00 00 | 50 c3 00 00 | c7 00 | 00 | 20 | 63 01 | d8 0a | 00
 *   cmd  nº medidor (BCD inv.)  acumulado     recarga       ?       est. alarm batería  ?       ?
 *   -> nº 20260815000003, 0,000 m³, recarga 50,000 m³, válvula abierta, alarma 0x20, 3,55 V
 * Otra variante (8E20843201064F85, nº 20250707000001), 23 bytes, SIN el campo "?" de 2 B tras la recarga:
 *   02 | 01 00 00 07 07 25 20 | 21 00 00 00 | 50 c3 00 00 | 00 | 20 | 7d 01 | f6 0a | 00
 *   -> 0,033 m³, válvula abierta, alarma 0x20, 3,81 V, 28,06 °C
 * El primer "?" (0x00C7 = 199, 0x00A9 = 169) sigue sin confirmar y se guarda en crudo. El último u16
 * (2776, 2778, 2806) se toma como temperatura en centésimas de °C (por confirmar con Zhongyi).
 *
 * Devuelve un reporte normalizado para procesar_reporte() (sin tipo/dispositivo_id) o null.
 */
function decodificar_agua_lora(string $bin): ?array
{
    if ($bin === '') return null;
    $cmd = ord($bin[0]);
    $arg = substr($bin, 1);
    $hex = bin2hex($bin);
    $u16 = fn(int $o) => unpack('v', substr($arg, $o, 2))[1];
    $u32 = fn(int $o) => unpack('V', substr($arg, $o, 4))[1];

    if ($cmd === 0x02 && strlen($arg) >= 21) {
        $o = strlen($arg) >= 24 ? 2 : 0; // con / sin el campo de 2 B después de la recarga
        $estado = ord($arg[15 + $o]);
        $alarma = ord($arg[16 + $o]);
        $valvula = [0 => 'abierta', 1 => 'cerrada', 3 => 'anormal'][$estado & 0x03] ?? 'desconocido';
        $alarmas = alarmas_agua($alarma);
        if (($estado & 0x04) && !in_array('bateria_baja', $alarmas, true)) $alarmas[] = 'bateria_baja';
        $numero = bin2hex(strrev(substr($arg, 0, 7)));
        $datos = [
            'tipo' => 'lectura', 'cmd' => '02', 'medidor' => $numero,
            'acumulado_m3' => $u32(7) / 1000, 'recarga_m3' => $u32(11) / 1000,
            'estado' => ['valvula' => $valvula, 'bateria_baja' => (bool) ($estado & 0x04)],
            'alarma_hex' => sprintf('%02X', $alarma), 'alarmas' => $alarmas,
            'bateria_v' => $u16(17 + $o) / 100,
        ];
        if ($o) $datos['campo_15_u16'] = $u16(15); // sin confirmar
        if (strlen($arg) >= 21 + $o) $datos['temperatura_c'] = unpack('s', substr($arg, 19 + $o, 2))[1] / 100; // por confirmar
        if (strlen($arg) > 21 + $o) $datos['resto_hex'] = bin2hex(substr($arg, 21 + $o));
        return [
            'evento' => 'lectura', 'numero' => $numero, 'valor' => $u32(7) / 1000, 'corte' => $valvula,
            'bateria_v' => $u16(17 + $o) / 100, 'alarmas' => $alarmas, 'datos' => $datos, 'raw' => $hex,
        ];
    }
    if (($cmd === 0x00 || $cmd === 0x01) && strlen($arg) >= 1) {
        return ['evento' => 'ack', 'ack' => ['ok' => $cmd === 0x01, 'fid' => ord($arg[strlen($arg) - 1])],
                'datos' => ['cmd' => sprintf('%02x', $cmd), 'respuesta_a' => sprintf('%02x', ord($arg[0]))], 'raw' => $hex];
    }
    if ($cmd === 0x09 && strlen($arg) >= 1) {
        $v = [0 => 'abierta', 1 => 'cerrada', 3 => 'anormal'][ord($arg[0]) & 0x03] ?? 'desconocido';
        return ['evento' => 'otro', 'corte' => $v, 'datos' => ['cmd' => '09'], 'raw' => $hex];
    }
    if ($cmd === 0x0A && strlen($arg) >= 1) {
        return ['evento' => 'otro', 'alarmas' => alarmas_agua(ord($arg[0])), 'datos' => ['cmd' => '0a'], 'raw' => $hex];
    }
    return ['evento' => 'otro', 'datos' => ['cmd' => sprintf('%02x', $cmd), 'sin_decodificar' => $hex], 'raw' => $hex];
}

function alarmas_agua(int $a): array
{
    $bits = [0 => 'bateria_baja', 1 => 'flujo_inverso', 2 => 'falla_valvula', 3 => 'fuga',
             4 => 'falla_sensor_temperatura', 5 => 'falla_sensor_flujo_o_ATC', 6 => 'instalado_al_reves'];
    $out = [];
    foreach ($bits as $b => $n) if ($a & (1 << $b)) $out[] = $n;
    return $out;
}
