# Plataforma de medidores Zhongyi — Minkafab

Contexto para Claude Code. Viene de los chats del proyecto "Configuraciones medidores" en claude.ai.
Responde en español.

## Qué es este repo
Sitio web de monitoreo (energía, agua, gas) + receptores Node de los medidores inteligentes Zhongyi
(energía DTSZY06 y agua ultrasónicos ZYsmart) que reportan a nuestro servidor propio. Ver README.md.

- Web: Ubuntu + Apache2 + PHP 8 (sin frameworks) + PostgreSQL. Publicado en https://dev.minkafab.com:8450/
  (VirtualHost propio `sites-available/medidores.conf`, código en `/var/www/medidores`, base y usuario `monitor_medidores`; la base `monitor` NO es de esta plataforma).
  En el mismo servidor hay otro sitio (monitoreo de dispositivos, puerto 8445): no tocar sus recursos.
- Instalar/actualizar: `sudo bash deploy/instalar.sh --receptores` (idempotente; se detiene ante conflictos).
- `src/ingesta.php` es la única puerta de entrada de datos: los receptores Node hacen POST a
  `public/api/ingest.php` (localhost + token) y reciben los comandos en cola en la respuesta.
- Alarma `sin_comunicacion`: `revisar_comunicacion()` (cron cada 5 min, `/etc/cron.d/medidores`) la abre cuando un
  medidor activo que ya reportó supera `minutos_sin_comunicacion` (propio del medidor, o el predeterminado de
  config.php = 120; 0 = sin alarma); inicio = último reporte. La ingesta la cierra con cualquier trama.
- Acciones de comando genéricas: `conectar` (abrir válvula / reconectar relé), `cortar`, `consultar`, `ciclo`.
  Cada receptor traduce la acción a la trama de su protocolo.

## Servidor
- `dev.minkafab.com` (135.181.100.95), procesos con `pm2`.
- `zy-receiver.js` — medidores de energía, **TCP 10091**. Réplica opcional a Zhongyi por UDP:
  `pm2 start zy-receiver.js --name zy-receiver -- 10091 udp:58.215.245.18:20131`
  (`FORWARD_DOWNLINK=0` bloquea comandos de Zhongyi hacia el medidor). Está en `receivers/zy-receiver.js`
  e integrado con la web (reportes 0x12 → BD; comandos en cola → `0A ..`; respuestas `0A fn código 01` → confirmación
  por acción, porque no llevan FID).
- `receivers/zy-water-udp.js` — medidores de agua, **UDP 10091**, log en `zy-water.jsonl`. Convive con el TCP.

## Medidores de energía DTSZY06 (big-endian)
| Medidor | Comunicación | ID en tramas |
|---|---|---|
| 2026090100011 | 4G (EG800G), Claro | 8606280836067870 |
| 2026090100012 | WiFi 2,4 GHz | 88670403E1E080B0 |

- Login: `ZY-IOT` 01 01 + largo(2) + ID ASCII + CRC16/MODBUS (BE).
- Latido (solo WiFi): `ZY-IOT` 01 03 0000 CRC + ID 8 B.
- Reporte: ID(8) 12 tipo(02) paquete + energía 4 | congelado 4 | saldo 4 | FP 2 | alarma 4 | estado 1 |
  batería 2 | V 3×2 | I 3×2 | P 3×2 + checksum add8 + 01.
- Unidades: energía 0,01 kWh; V 0,01 V; I 0,001 A; P ~0,001 W (2 B, revisar con cargas > 65 W).
- Bajada: 0A + función + datos + 01. Relé `0A 01 01/00 01`; ciclo `0A 02 <seg 4 B> 01`; lectura `0A 04 00 01`.
- En campo (nov-2026) ambos envían latidos `ZY-IOT` tipo 3 cada 60 s. Login y latidos se informan a la web
  (actualizan la última conexión) y en ellos se entregan los comandos en cola, sin esperar al reporte 0x12.

## Medidores de agua ZYsmart (little-endian)
| Medidor | Comunicación | ID |
|---|---|---|
| 20260815000001 | WiFi, DN15, válvula | IMEI 040000003409060 |
| 20260815000002 | 4G, DN20, válvula | IMEI 860628083621547 |
| 20260815000003 | LoRaWAN US915, DN25 | DevEUI 844C003201484BA4 |

- Trama de lectura (31 B): ID 8 B (IMEI+'0') | CMD 02 | nº medidor 7 B | acumulado 4 | recarga 4 |
  estado 1 | alarma 1 | batería 2 | RSSI | SNR | FID. Argumento real = 21 B (el manual dice 13).
- Ejemplo: `0400000034090600 02 01000015082620 00000000 50c30000 00 20 5e01 00 00 00`
  → 0,000 m³, recarga 50,000 m³, válvula abierta, alarma 0x20 (sensor de flujo), batería 3,50 V.
- LoRaWAN (DN25): mismo protocolo sin ID de 8 B ni RSSI/SNR. Trama real (fPort 10, 25 B):
  `02 03000015082620 00000000 50c30000 c700 00 20 6301 d80a 00` → nº 20260815000003, 0,000 m³,
  recarga 50 m³, ? , válvula abierta, alarma 0x20, 3,55 V, ?, ?.
- Variante LoRa sin el campo `?` de 2 B tras la recarga: medidor **del cliente**, versión anterior de Zhongyi
  (8E20843201064F85, nº 20250707000001, 23 B):
  `02 01000007072520 21000000 50c30000 00 20 7d01 f60a 00` → 0,033 m³, abierta, 0x20, 3,81 V, 28,06 °C.
  El último u16 (2776/2778/2806) se muestra como temperatura ×100 (por confirmar).
- Bajada (manual): 02 FID consulta; 04 55/99 FID válvula abrir/cerrar; 05 flujo; 06 ciclo; 0E hora.
  Implementado en `tramaBajada()`; `WATER_DOWNLINK_ID=1` antepone el ID de 8 B.

## Medidores de agua Panda PWM-S (LoRaWAN, del cliente, en ChirpStack)
- DevEUI conocidos: E0EDE717030F001D, FF24000000007ADC (dados de alta solos por la integración de ChirpStack).
- `chirpstack.php` usa `src/agua_panda.php` si el payload empieza en 68 y trae DI 90 12; si no, el decodificador ZYsmart.
- Trama CJ/T188 (manual, anexo): 68 | 10 | dirección 7 B | 81 | largo | 90 12 00 | acumulado (unidad + 4 B BCD LE) |
  acumulado del día | flujo inverso | caudal 35 + 4 B BCD (0,0001 m³/h) | temperatura 3 B BCD (0,01 °C) |
  fecha 7 B BCD (ss mm hh DD MM AAAA) | alarma | reserva 2 | CS (suma mod 256) | 16. Unidad 2C=0,01 2D=0,1 2E=1 m³.
- Ejemplo del manual: `6810000000000000008124 9012002C601300002C000000002C00000000355635370004360030301611111920000000 B8 16`
  → 13,60 m³, 37,3556 m³/h, 36,04 °C, 2019-11-11 16:30:30. Sin checksum válido no se guarda como lectura.
- Trama real (E0EDE717030F001D, cada 30 min): `68 10 82240650110423 81 24 901200 2C08020000 2B85200000 2C00000000
  3500000000 041900 42102002122620 01 0200 46 16` → 2,08 m³, acumulado diario 2,085 m³ (unidad 2B = 0,001 m³,
  no está en el manual), 0 m³/h, 19,04 °C, 2026-12-02 20:10:42, alarma 01, estado 02 00.
- Sin batería en la trama. Byte de alarma (01 en campo) y los 2 B siguientes (02 00) sin documentar: **no se generan
  alarmas** hasta confirmarlos (hipótesis en `PANDA_ALARMAS`: bit n-1 = falla n del menú [E]; o estado CJ/T188).
- **FF24000000007ADC envía la trama partida en uplinks de 11 B** (DR bajo US915): `6810<dir>8124` | `9012002b…` |
  … | `00 821800 27102002122620` | `00 0200 CS 16`. `panda_reensamblar()` junta los trozos por DevEUI en la tabla
  `lora_fragmentos` (fCnt consecutivo; sin fCnt, < 10 min) y decodifica al completar el largo declarado.
  Si se pierde un trozo, se descarta esa trama. Los trozos intermedios solo actualizan la conexión.
- Válvula (bajada, no implementada): `6810AAAAAAAAAAAAAA0404A01700 55|99 CS 16`.
- Probar tramas: `php scripts/probar_lora.php <hex>` o `--log` (lee las registradas en medidores_error.log).

## Medidores de GLP ZY-WL-V (little-endian, protocolo ZYMSG V3.3.0)
| Medidor (nº en la web) | Comunicación | ID |
|---|---|---|
| GLP-20260815000001 | 4G | IMEI 860628083735420 |
| GLP-20260815000002 | WiFi | F42D0402930050B (en trama F42D0402930050B0) |

- Sus TNO de fábrica (20260815000001/2) coinciden con los del agua: en la web llevan prefijo `GLP-` y se identifican
  por ID. La ingesta solo vincula por nº a un medidor del mismo tipo.
- Llegan al mismo UDP 10091 que el agua (`zy-water-udp.js`); la lectura 02 se distingue por el largo del argumento
  (agua 21 B, GLP 33 B, más si trae GPS). Las demás tramas usan el tipo aprendido de la última lectura de ese ID.
- Lectura (43 B): ID 8 | 02 | nº 14 B ASCII | acumulado 4 (0,001 m³) | comprado 4 | temperatura i16 (0,01 °C) |
  presión u16 (0,01 kPa) | estado 1 | alarma 1 | sin uso 1 | batería 2 (0,01 V) | RSSI i8 | SNR | FID.
- Ejemplo: `F42D0402930050B0 02 3230323630383135303030303032 00000000 00000000 CA07 6E1C 00 01 00 5102 D2 00 00`
  → 0 m³, 19,94 °C, 72,78 kPa, válvula abierta, alarma 0x01, 5,93 V, −46 dBm.

## Pendientes
- Confirmar con Zhongyi: si la bajada de agua lleva prefijo IMEI+0 y si el medidor espera ACK
  (reporta cada ~10 s, posible reenvío por falta de respuesta).
- Confirmar formato UDP esperado por Zhongyi y alta de medidores en en.energy.zhongyismart.com.
- Energía: en banco solo llega L3 (probable Err-002); bits de alarma/estado; escala de potencia.
  Mientras `estado_hex`/`alarma_hex` no estén descifrados, la web no los interpreta: el estado del relé mostrado
  es el del último comando de corte confirmado, y no se generan alarmas de energía.
- GLP: alarma 0x01 (bit 0 = sobreflujo según tabla) aparece en banco con saldo 0: confirmar significado real;
  el resto de bits se muestran como «Alarma GLP bit N». Bajada (válvula) sin confirmar: `tiene_corte = false`.
- LoRaWAN (agua DN25): recepción hecha vía integración HTTP de ChirpStack (`public/api/chirpstack.php`,
  decodificador `src/agua_lora.php`). Falta la bajada (cola de ChirpStack) y confirmar los campos
  `campo_15_u16` (0x00C7=199, 0x00A9=169) y que el último u16 sea la temperatura ×100.
- Panda: significado del byte de alarma (01) y de los 2 B de «reserva» (02 00).

## Convenciones
- PHP sin dependencias; consultas siempre con parámetros (`q()`), salida con `h()`, formularios con `csrf_campo()`.
- Node.js, sin dependencias salvo que sea necesario.
- Probar cada decodificador con las tramas reales de arriba antes de desplegar.
