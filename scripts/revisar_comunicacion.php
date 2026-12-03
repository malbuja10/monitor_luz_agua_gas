<?php
// Abre/cierra la alarma "Sin comunicación" según el tiempo sin reportar de cada medidor.
// Lo ejecuta cron cada 5 minutos (/etc/cron.d/medidores, lo crea deploy/instalar.sh):
//   */5 * * * * www-data php /var/www/medidores/scripts/revisar_comunicacion.php
// Con -v muestra los cambios.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../src/bootstrap.php';
$r = revisar_comunicacion();
if (in_array('-v', $argv, true)) {
    echo 'Abiertas: ', implode(', ', $r['abiertas']) ?: '-', "\n", 'Cerradas: ', implode(', ', $r['cerradas']) ?: '-', "\n";
}
