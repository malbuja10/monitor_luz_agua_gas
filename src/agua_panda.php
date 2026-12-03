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
 * Unidades de volumen: 2C = 0,01 m³, 2D = 0,1 m³, 2E = 1 m³.
 * CS = suma de los bytes desde 68 hasta antes de CS, módulo 256.
 *
 * El byte de alarma no está descrito en el manual. Se supone que el bit n-1 corresponde al código de
 * falla n del menú [E]: 1 batería, 2 tubería vacía, 3 flujo inverso, 4 fuera de rango, 5 temperatura,
 * 6 memoria EE, 7 sensor de entrada, 8 sensor de salida. Hay que confirmarlo con un medidor real.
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
    $factor = [0x2C => 0.01, 0x2D => 0.1, 0x2E => 1.0][ord($b[0])] ?? null;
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
    $alarmas = [];
    if (strlen($datos) >= 34) {
        $a = ord($datos[33]);
        $d['alarma_hex'] = sprintf('%02X', $a);
        foreach (PANDA_ALARMAS as $bit => $nombre) if ($a & (1 << $bit)) $alarmas[] = $nombre;
        $d['alarmas'] = $alarmas;
    }
    if (strlen($datos) > 34) $d['resto_hex'] = bin2hex(substr($datos, 34));

    $r = ['evento' => 'lectura', 'datos' => $d, 'raw' => $hex, 'alarmas' => $alarmas];
    if ($acum !== null) $r['valor'] = $acum;
    // La dirección se usa como nº de medidor solo si no es comodín (todo 0 o AA).
    if (!preg_match('/^(0+|a+)$/i', $direccion)) $r['numero'] = $direccion;
    return $r;
}
