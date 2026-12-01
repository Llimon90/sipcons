<?php
/**
 * Sufijo numérico final de un folio de negocio (p. ej. "SIP-0750" -> 750,
 * "SIP-0750-123" -> 123 tras resolver un duplicado, "VT-00024" -> 24). 0 si
 * no hay dígitos al final. Se usa para inicializar el contador de folios
 * (e1_folios.ultimo) al migrar SIPCONS -> Servidesk.
 *
 * Se resuelve en PHP, NO con REGEXP_REPLACE/REGEXP_SUBSTR en SQL, porque el
 * MySQL de Hostinger (5.7) no los tiene (son de MySQL 8+). Mismo problema ya
 * corregido en database/tools/rutas_empresa.php (commit 2c1a0a0); el error que
 * da MySQL cuando no reconoce la función es "No database selected" (#1046),
 * porque intenta resolverla como procedimiento almacenado sin tener una base
 * por defecto en la conexión.
 *
 * Este archivo NO tiene efectos secundarios (solo define una función), así
 * que se puede incluir desde la herramienta de migración y desde los tests.
 */

function sufijoNumericoFolio(?string $folio): int {
    if ($folio !== null && preg_match('/(\d+)$/', $folio, $m)) {
        return (int)$m[1];
    }
    return 0;
}
