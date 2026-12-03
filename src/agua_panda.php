<?php
declare(strict_types=1);

/**
 * Medidores de agua ultrasónicos Panda PWM-S (LoRaWAN, vía ChirpStack). Protocolo tipo CJ/T188,
 * según el anexo "LoRaWAN data report uploads command protocol" del manual:
 *
 *   68 | 10 | dirección 7 B | 81 | largo | 90 12 00 | acumulado: unidad + 4 B BCD |
 *   acumulado del día: unidad + 4 B | flujo inverso: unidad + 4 B | caudal: unidad(35) + 4 B BCD (0,0001 m³/h) |
 *   temperatura 3 B BCD (0,01 °C) | fecha 7 B BCD (ss mm hh DD MM AA AA) | alarma 1 | reserva 2 | CS | 16
 *
 * Los números BCD van con el byte menos significativo primero.
 * Ejemplo del manual: ...901200 2C60130000 ... -> 13,60 m³.
 * Unidades de volumen: 2C = 0,01 m³, 2D = 0,1 m³, 2E = 1 m³ (manual); 2B = 0,001 m³ (visto en campo, por analogía).
 * CS = suma de los bytes desde 68 hasta antes de CS, módulo 256.
 *
 * Trama real (E0EDE717030F001D, dic-2026):
 *   68 10 82240650110423 81 24 901200 2C08020000 2B85200000 2C00000000 3500000000 041900 42102002122620 01 0200 46 16
 *   -> 2,08 m³ | 2,085 m³ | inverso 0 | 0 m³/h | 19,04 °C | 2026-12-02 20:10:42 | alarma 01 | 02 00
 * El byte de alarma (y la "reserva") no están descritos en el manual. En campo vale 01 con reserva 02 00.
 * Hipótesis por confirmar: bit n-1 = falla n del menú [E] (1 batería, 2 tubería vacía, 3 flujo inverso,
 * 4 fuera de rango, 5 temperatura, 6 EE, 7 sensor entrada, 8 sensor salida), o estado CJ/T188 (válvula/batería).
 * Mientras no se confirme NO se generan alarmas: solo se guardan alarma_hex y estado_hex.
 * Válvula, por bajada: 6810AAAAAAAAAAAAAA0404A01700 55|99 CS 16 (abrir|cerrar). Aún no está implementado.
 */

const PANDA_ALARMAS = [
    0 => 'bateria_baja', 1 => 'tuberia_vacia', 2 => 'flujo_inverso', 3 => 'fuera_de_rango',
    4 => 'falla_sensor_temperatura', 5 => 'falla_memoria', 6 => 'falla_sensor_entrada', 7 => 'falla_sensor_salida',
];

/** ¿Es una trama Panda/CJ-T188? (empieza en 68 y trae el identificador 90 12). */
function es_trama_panda(string $bin): bool
{
    return strlen($bin) >= 16 && ord($bin[0]) === 0x68 && substr($bin, 11, 2) === "\x90\x12";
}

/** BCD con el byte menos significativo primero -> entero (null si no es BCD válido). */
function bcd_le(string $b): ?int
{
    $hex = bin2hex(strrev($b));
    return ctype_digit($hex) ? (int) $hex : null;
}

/** Volumen: byte de unidad + 4 B BCD. */
function panda_volumen(string $b): ?float
{
    $factor = [0x2B => 0.001, 0x2C => 0.01, 0x2D => 0.1, 0x2E => 1.0][ord($b[0])] ?? null;
    $n = bcd_le(substr($b, 1, 4));
    return ($factor === null || $n === null) ? null : round($n * $factor, 3);
}

function decodificar_panda(string $bin): ?array
{
    if (!es_trama_panda($bin)) return null;
    $hex = bin2hex($bin);
    $largo = ord($bin[10]);
    $datos = substr($bin, 11, $largo);
    $fin = 11 + $largo;
    $cs_ok = strlen($bin) >= $fin + 2 && ord($bin[$fin]) === (array_sum(array_map('ord', str_split(substr($bin, 0, $fin)))) & 0xFF)
        && ord($bin[$fin + 1]) === 0x16;

    $direccion = bin2hex(strrev(substr($bin, 2, 7)));
    $d = [
        'tipo' => 'lectura', 'protocolo' => 'Panda CJ/T188', 'tipo_medidor' => sprintf('%02X', ord($bin[1])),
        'direccion' => $direccion, 'checksum_ok' => $cs_ok,
    ];
    // Sin checksum válido no se guarda como lectura (evita valores basura en el historial).
    if (!$cs_ok || strlen($datos) < 23) {
        $d['sin_decodificar'] = $hex;
        return ['evento' => 'otro', 'datos' => $d, 'raw' => $hex];
    }
    $acum = panda_volumen(substr($datos, 3, 5));
    $d['acumulado_m3'] = $acum;
    $d['acumulado_dia_m3'] = panda_volumen(substr($datos, 8, 5));
    $d['flujo_inverso_m3'] = panda_volumen(substr($datos, 13, 5));
    $q = bcd_le(substr($datos, 19, 4));
    $d['caudal_m3h'] = $q === null ? null : $q / 10000;
    if (strlen($datos) >= 26) {
        $t = bcd_le(substr($datos, 23, 3));
        $d['temperatura_c'] = $t === null ? null : $t / 100;
    }
    if (strlen($datos) >= 33) {
        $f = bin2hex(strrev(substr($datos, 26, 7))); // AAAAMMDDhhmmss
        if (ctype_digit($f)) {
            $d['fecha_medidor'] = sprintf('%s-%s-%s %s:%s:%s', substr($f, 0, 4), substr($f, 4, 2), substr($f, 6, 2),
                substr($f, 8, 2), substr($f, 10, 2), substr($f, 12, 2));
        }
    }
    // Sin generar alarmas hasta confirmar el significado (ver cabecera). PANDA_ALARMAS queda como hipótesis.
    $alarmas = [];
    if (strlen($datos) >= 34) $d['alarma_hex'] = sprintf('%02X', ord($datos[33]));
    if (strlen($datos) > 34) $d['estado_hex'] = strtoupper(bin2hex(substr($datos, 34)));

    $r = ['evento' => 'lectura', 'datos' => $d, 'raw' => $hex, 'alarmas' => $alarmas];
    if ($acum !== null) $r['valor'] = $acum;
    // La dirección se usa como nº de medidor solo si no es comodín (todo 0 o AA).
    if (!preg_match('/^(0+|a+)$/i', $direccion)) $r['numero'] = $direccion;
    return $r;
}

/**
 * Reensambla tramas Panda que llegan partidas en varios uplinks (con DR bajo en US915 solo caben 11 B):
 *   68 10 <dir> 81 24 | 90 12 00 2B.. | .. | .. 82 18 00 <fecha> | 00 02 00 CS 16
 * Un uplink que empieza en 68 sin ser una trama completa inicia el armado; los siguientes se añaden si su
 * fCnt es consecutivo (o, sin fCnt, si llegan en menos de 10 min). Cuando se completa el largo declarado
 * se devuelve la trama entera.
 * Devuelve ['completa', trama] | ['parcial', nº de bytes] | ['no', null] (no es un trozo: decodificar normal).
 */
function panda_reensamblar(string $dev, string $bin, ?int $fcnt): array
{
    $dev = strtoupper($dev);
    if ($bin !== '' && ord($bin[0]) === 0x68 && !panda_completa($bin)) {
        q('INSERT INTO lora_fragmentos (dev_eui, datos_hex, f_cnt, actualizado) VALUES (?, ?, ?, now())
           ON CONFLICT (dev_eui) DO UPDATE SET datos_hex = EXCLUDED.datos_hex, f_cnt = EXCLUDED.f_cnt, actualizado = now()',
          [$dev, bin2hex($bin), $fcnt]);
        return ['parcial', strlen($bin)];
    }
    $p = q("SELECT datos_hex, f_cnt, actualizado > now() - interval '10 minutes' AS reciente
            FROM lora_fragmentos WHERE dev_eui = ?", [$dev])->fetch();
    if (!$p) return ['no', null];
    $seguido = ($fcnt !== null && $p['f_cnt'] !== null) ? $fcnt === (int) $p['f_cnt'] + 1 : (bool) $p['reciente'];
    if (!$seguido) {
        q('DELETE FROM lora_fragmentos WHERE dev_eui = ?', [$dev]); // se perdió un trozo: descartar
        return ['no', null];
    }
    $buf = hex2bin($p['datos_hex']) . $bin;
    $total = strlen($buf) >= 11 ? 11 + ord($buf[10]) + 2 : PHP_INT_MAX;
    if (strlen($buf) >= $total) {
        q('DELETE FROM lora_fragmentos WHERE dev_eui = ?', [$dev]);
        return ['completa', substr($buf, 0, $total)];
    }
    if (strlen($buf) > 255) { q('DELETE FROM lora_fragmentos WHERE dev_eui = ?', [$dev]); return ['no', null]; }
    q('UPDATE lora_fragmentos SET datos_hex = ?, f_cnt = ?, actualizado = now() WHERE dev_eui = ?',
      [bin2hex($buf), $fcnt, $dev]);
    return ['parcial', strlen($buf)];
}

/** ¿Trama 68 completa (con todo el largo declarado)? */
function panda_completa(string $bin): bool
{
    return strlen($bin) >= 11 && strlen($bin) >= 11 + ord($bin[10]) + 2;
}
