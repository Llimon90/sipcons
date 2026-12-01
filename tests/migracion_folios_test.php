<?php
// Migración SIPCONS -> Servidesk, paso 7 (inicializar contador de folios):
// usaba REGEXP_REPLACE en SQL, que no existe en MySQL 5.7 (Hostinger). El
// error resultante era "No database selected" (#1046), porque MySQL intenta
// resolver la función desconocida como procedimiento almacenado y la conexión
// de la migración no tiene una base por defecto. Bug encontrado en el ensayo
// de migración a producción del 2026-12-01.

require_once __DIR__ . '/../database/tools/folios_empresa.php';

grupo('Migración: sufijo numérico de folios (portátil a MySQL 5.7)');

prueba('Folio simple: toma el número final', function () {
    igual(750, sufijoNumericoFolio('SIP-0750'));
    igual(24, sufijoNumericoFolio('VT-00024'));
    igual(1, sufijoNumericoFolio('SIP-0001'));
});

prueba('Folio con sufijo de duplicado resuelto (-<id>): toma el id, no el folio original', function () {
    igual(123, sufijoNumericoFolio('SIP-0750-123'));
});

prueba('Sin dígitos al final: 0', function () {
    igual(0, sufijoNumericoFolio('SIN-NUMERO'));
    igual(0, sufijoNumericoFolio(''));
});

prueba('Valor nulo: 0', function () {
    igual(0, sufijoNumericoFolio(null));
});

prueba('Ceros a la izquierda no se pierden como significado (se compara como entero)', function () {
    igual(24, sufijoNumericoFolio('VT-00024'));
    verdadero(sufijoNumericoFolio('VT-00099') < sufijoNumericoFolio('VT-00100'), 'VT-00099 < VT-00100 numéricamente');
});
