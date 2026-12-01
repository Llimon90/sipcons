<?php
// Migración SIPCONS -> Servidesk: permisos_rol. Decisión del dueño 2026-12-01
// (reemplaza la del 2026-11-26): los permisos del ORIGEN pisan el default de
// Servidesk cuando coinciden rol+módulo. Antes se usaba INSERT IGNORE, que
// nunca pisaba un default, así que la migración real portó 0 filas aunque el
// origen sí tenía permisos propios. Bug encontrado en el ensayo de migración
// a producción del 2026-12-01.

require_once __DIR__ . '/../database/tools/permisos_empresa.php';

grupo('Migración: permisos_rol (el origen pisa el default donde opina)');

prueba('El origen pisa el default cuando coincide rol+módulo; un módulo sin opinión del origen conserva el default', function () {
    global $pdo;
    $sufijo = bin2hex(random_bytes(4));
    $origen = "mig_perm_o_$sufijo";
    $destino = "mig_perm_d_$sufijo";
    $pdo->exec("CREATE DATABASE `$origen`");
    $pdo->exec("CREATE DATABASE `$destino`");
    try {
        $pdo->exec("CREATE TABLE `$origen`.`permisos_rol` (rol VARCHAR(30), modulo VARCHAR(30), permitido TINYINT(1))");
        $pdo->exec("CREATE TABLE `$destino`.`e1_permisos_rol` (rol VARCHAR(30), modulo VARCHAR(30), permitido TINYINT(1), PRIMARY KEY (rol, modulo))");
        // Default de Servidesk: Técnico NO ve finanzas ni cotizaciones (cotizaciones no existía en SIPCONS).
        $pdo->exec("INSERT INTO `$destino`.`e1_permisos_rol` (rol, modulo, permitido) VALUES ('Técnico','finanzas',0), ('Técnico','cotizaciones',0)");
        // El SIPCONS de este cliente SÍ le daba finanzas al Técnico (decisión propia, ya en producción).
        $pdo->exec("INSERT INTO `$origen`.`permisos_rol` (rol, modulo, permitido) VALUES ('Técnico','finanzas',1)");

        $sql = sqlUpsertPermisosRol("`$destino`.`e1_permisos_rol`", "`$origen`.`permisos_rol`", 'rol', ['finanzas', 'cotizaciones']);
        $pdo->exec($sql);

        $leer = fn($modulo) => (int)$pdo->query("SELECT permitido FROM `$destino`.`e1_permisos_rol` WHERE rol='Técnico' AND modulo='$modulo'")->fetchColumn();
        igual(1, $leer('finanzas'), 'finanzas: el origen pisa el default (0 -> 1)');
        igual(0, $leer('cotizaciones'), 'cotizaciones: el origen no opinó, se conserva el default de Servidesk');
    } finally {
        $pdo->exec("DROP DATABASE `$origen`");
        $pdo->exec("DROP DATABASE `$destino`");
    }
});
