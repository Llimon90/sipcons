<?php
/**
 * SQL para fusionar permisos_rol al migrar SIPCONS -> Servidesk: los permisos
 * del ORIGEN pisan el default de Servidesk cuando coinciden rol+módulo; un
 * módulo que el origen nunca tuvo opinión (p. ej. "cotizaciones", que no
 * existía en SIPCONS) conserva el default de Servidesk, porque el UPSERT solo
 * toca las combinaciones que de verdad vienen en el SELECT del origen.
 *
 * Decisión del dueño 2026-12-01: reemplaza la del 2026-11-26 ("se quedan los
 * defaults, no se portan los del origen" — ver docs/REGLAS_NEGOCIO.md sección
 * 0). Antes se usaba INSERT IGNORE, que nunca pisaba un default; por eso la
 * migración real portó 0 filas aunque el origen sí tenía permisos propios.
 *
 * Este archivo NO tiene efectos secundarios (solo arma el texto SQL), así que
 * se puede incluir desde la herramienta de migración y desde los tests.
 */
function sqlUpsertPermisosRol(string $destTablaCalificada, string $origenTablaCalificada, string $mapRolExpr, array $modulosPermitidos): string {
    $lista = implode(',', array_map(fn($m) => "'" . addslashes($m) . "'", $modulosPermitidos));
    return "INSERT INTO $destTablaCalificada (rol, modulo, permitido)
            SELECT $mapRolExpr AS rol, modulo, MAX(permitido) AS permitido
            FROM $origenTablaCalificada
            WHERE modulo IN ($lista)
            GROUP BY $mapRolExpr, modulo
            ON DUPLICATE KEY UPDATE permitido = VALUES(permitido)";
}
