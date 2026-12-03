-- Medidores de prueba conocidos (ver CLAUDE.md). Idempotente.
INSERT INTO medidores (tipo, numero, dispositivo_id, nombre, comunicacion, modelo, tiene_corte) VALUES
  ('energia', '2026090100011', '8606280836067870', 'Energía 4G',   '4G (EG800G) Claro', 'DTSZY06', true),
  ('energia', '2026090100012', '88670403E1E080B0', 'Energía WiFi', 'WiFi 2,4 GHz',      'DTSZY06', true),
  ('agua',    '20260815000001', '040000003409060', 'Agua WiFi DN15', 'WiFi',            'ZYsmart DN15', true),
  ('agua',    '20260815000002', '860628083621547', 'Agua 4G DN20',   '4G',              'ZYsmart DN20', true),
  ('agua',    '20260815000003', '844C003201484BA4', 'Agua LoRaWAN DN25', 'LoRaWAN US915', 'ZYsmart DN25', false)
ON CONFLICT DO NOTHING;

-- GLP ZY-WL-V. Su nº de fábrica (TNO) coincide con el de los medidores de agua del mismo pedido,
-- por eso se registran con prefijo "GLP-" y se identifican por el ID de las tramas.
-- Antes de reconocer las tramas de GLP, el receptor UDP las tomaba como agua y daba de alta un medidor
-- "agua" con valores sin sentido: se convierte en el medidor de GLP y se borran esas lecturas/alarmas.
DELETE FROM lecturas WHERE medidor_id IN (SELECT id FROM medidores WHERE tipo = 'agua'
  AND dispositivo_id IN ('860628083735420', 'F42D0402930050B') AND nombre = 'Nuevo (alta automática)');
DELETE FROM alarmas WHERE medidor_id IN (SELECT id FROM medidores WHERE tipo = 'agua'
  AND dispositivo_id IN ('860628083735420', 'F42D0402930050B') AND nombre = 'Nuevo (alta automática)');
UPDATE medidores m SET tipo = 'gas', numero = v.numero, nombre = v.nombre, comunicacion = v.com,
       modelo = 'ZY-WL-V', ultimo_dato = NULL
  FROM (VALUES ('860628083735420', 'GLP-20260815000001', 'GLP 4G', '4G'),
               ('F42D0402930050B', 'GLP-20260815000002', 'GLP WiFi', 'WiFi')) AS v(dev, numero, nombre, com)
 WHERE m.dispositivo_id = v.dev AND m.tipo = 'agua' AND m.nombre = 'Nuevo (alta automática)';

INSERT INTO medidores (tipo, numero, dispositivo_id, nombre, comunicacion, modelo, tiene_corte) VALUES
  ('gas', 'GLP-20260815000001', '860628083735420', 'GLP 4G',   '4G',   'ZY-WL-V', false),
  ('gas', 'GLP-20260815000002', 'F42D0402930050B', 'GLP WiFi', 'WiFi', 'ZY-WL-V', false)
ON CONFLICT DO NOTHING;
