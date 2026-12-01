<?php
// D-64 (revoca D-9, 2026-12-01): el Técnico ve y edita TODAS las órdenes, como un
// Administrador operativo, en TODOS los endpoints (lista, detalle, edición,
// búsquedas, contadores, alertas, adjuntos, refacciones y cotizaciones).
// D-9 exigía lo contrario (hallazgos H-06, P-H04, N-H01, D-H02/D-H03, H-16); este
// archivo prueba ahora el comportamiento opuesto, a propósito.
require_once __DIR__ . '/../backend/lib/incidencias_helpers.php';
require_once __DIR__ . '/../backend/lib/estadisticas_helpers.php';
require_once __DIR__ . '/../backend/lib/inventario_helpers.php';
require_once __DIR__ . '/../backend/lib/cotizaciones_helpers.php';

[$empT, $adminT] = empresaTemporal('Tecnico Ordenes');
$sx = bin2hex(random_bytes(2));
$nomA = "Tecnico Uno $sx";
$nomB = "Tecnico Dos $sx";
$tecA = usuarioTemporal($empT, 'Técnico', ['nombre' => $nomA]);
$tecB = usuarioTemporal($empT, 'Técnico', ['nombre' => $nomB]);
como($empT, $adminT, 'Administrador');

function ordenT(array $c = []): int {
    global $pdo;
    $f = $c + ['numero_incidente' => 'T9-' . bin2hex(random_bytes(3)), 'cliente' => 'CLIENTE T', 'contacto' => 'x', 'fecha' => date('Y-m-d', strtotime('-40 days')),
        'categoria' => 'General', 'estatus' => 'Asignado', 'falla' => 'x', 'tecnico' => '', 'notas' => 'original'];
    $cols = implode(', ', array_map(fn($k) => "`$k`", array_keys($f)));
    $pdo->prepare("INSERT INTO incidencias ($cols) VALUES (" . implode(',', array_fill(0, count($f), '?')) . ')')->execute(array_values($f));
    return (int)$pdo->lastInsertId();
}
function filaT(int $id): array {
    global $pdo;
    return $pdo->query("SELECT * FROM incidencias WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
}
function editarT(int $emp, int $u, string $rol, int $id, array $cambios): array {
    $f = filaT($id);
    return llamar($emp, $u, $rol, 'POST', 'backend/actualiza.php', ['post' => $cambios + [
        'id' => $id, 'version' => versionIncidencia($f), 'reporte_cliente' => '', 'cliente' => $f['cliente'], 'contacto' => $f['contacto'],
        'sucursal' => '', 'categoria' => $f['categoria'], 'fecha' => substr($f['fecha'], 0, 10), 'tecnico' => $f['tecnico'],
        'estatus' => $f['estatus'], 'falla' => $f['falla'], 'accion' => '', 'notas' => $f['notas']]]);
}
function idsDe(array $filas): array { return array_map('intval', array_column($filas, 'id')); }
function noVisible(array $r, string $msg): void {
    verdadero(in_array($r['http'], [403, 404], true) || (isset($r['json']['exito']) && !$r['json']['exito']), "$msg (HTTP {$r['http']}: " . mb_substr($r['texto'], 0, 120) . ')');
}

$miaA = ordenT(['tecnico' => $nomA]);
$deB = ordenT(['tecnico' => $nomB]);
$compartida = ordenT(['tecnico' => "$nomB/$nomA"]);
$sinTecnico = ordenT(['estatus' => 'Abierto']);

grupo('Ver y editar (D-64, revoca D-9)');

prueba('D-64: el Técnico abre el detalle de su orden, de una compartida, de una ajena y de una sin técnico', function () use ($empT, $tecA, $miaA, $compartida, $deB, $sinTecnico) {
    igual(200, llamar($empT, $tecA, 'Técnico', 'GET', 'backend/detalle.php', ['get' => ['id' => $miaA]])['http'], 'propia:');
    igual(200, llamar($empT, $tecA, 'Técnico', 'GET', 'backend/detalle.php', ['get' => ['id' => $compartida]])['http'], 'compartida:');
    igual(200, llamar($empT, $tecA, 'Técnico', 'GET', 'backend/detalle.php', ['get' => ['id' => $deB]])['http'], 'ajena:');
    igual(200, llamar($empT, $tecA, 'Técnico', 'GET', 'backend/detalle.php', ['get' => ['id' => $sinTecnico]])['http'], 'sin técnico:');
});

prueba('D-64: el Técnico edita su orden y también una ajena', function () use ($empT, $tecA, $adminT, $miaA, $deB) {
    igual(200, editarT($empT, $tecA, 'Técnico', $miaA, ['notas' => 'cambio propio'])['http'], 'propia:');
    $r = editarT($empT, $tecA, 'Técnico', $deB, ['notas' => 'cambio ajeno']);
    igual(200, $r['http'], 'ajena (' . mb_substr($r['texto'], 0, 120) . '):');
    como($empT, $adminT, 'Administrador');
    igual('cambio ajeno', filaT($deB)['notas'], 'notas de la ajena:');
});

prueba('D-64: el Administrador sigue viendo y editando todas', function () use ($empT, $adminT, $deB) {
    igual(200, llamar($empT, $adminT, 'Administrador', 'GET', 'backend/detalle.php', ['get' => ['id' => $deB]])['http'], 'detalle:');
    $r = llamar($empT, $adminT, 'Administrador', 'GET', 'backend/server.php');
    verdadero(in_array($deB, idsDe(isset($r['json'][0]) ? $r['json'] : []), true), 'falta una orden en la lista del Administrador');
});

grupo('Listas, búsquedas, contadores y alertas (D-64, revoca D-9)');

prueba('D-64: la lista principal del Técnico trae todas las órdenes de la empresa', function () use ($empT, $tecA, $miaA, $deB, $compartida, $sinTecnico) {
    $r = llamar($empT, $tecA, 'Técnico', 'GET', 'backend/server.php');
    $ids = idsDe(isset($r['json'][0]) ? $r['json'] : []);
    verdadero(in_array($miaA, $ids, true) && in_array($compartida, $ids, true), 'faltan sus órdenes');
    verdadero(in_array($deB, $ids, true) && in_array($sinTecnico, $ids, true), 'faltan órdenes de otros técnicos o sin técnico');
});

prueba('D-64: la búsqueda de órdenes del Técnico trae también las ajenas', function () use ($empT, $tecA, $miaA, $deB) {
    $r = llamar($empT, $tecA, 'Técnico', 'GET', 'backend/buscar_reportes.php', ['get' => ['cliente' => 'CLIENTE T']]);
    $filas = $r['json']['data'] ?? $r['json']['resultados'] ?? (isset($r['json'][0]) ? $r['json'] : []);
    $ids = idsDe($filas);
    verdadero(in_array($miaA, $ids, true), 'falta su orden: ' . mb_substr($r['texto'], 0, 120));
    verdadero(in_array($deB, $ids, true), 'falta una orden de otro técnico');
});

prueba('D-64: el buscador global y el contador del menú cuentan todas las órdenes', function () use ($empT, $tecA, $miaA, $deB) {
    $r = llamar($empT, $tecA, 'Técnico', 'GET', 'backend/inicio.php', ['get' => ['accion' => 'buscar', 'q' => 'CLIENTE T']]);
    $ids = idsDe($r['json']['incidencias'] ?? []);
    verdadero(in_array($miaA, $ids, true) && in_array($deB, $ids, true), 'el buscador global no muestra todas las órdenes');
    $c = llamar($empT, $tecA, 'Técnico', 'GET', 'backend/inicio.php', ['get' => ['accion' => 'contadores']]);
    igual(4, (int)$c['json']['incidencias'], 'activas de toda la empresa (miaA, deB, compartida, sinTecnico):');
});

prueba('D-64: las alertas de atraso del Técnico traen también las de otros técnicos', function () use ($empT, $tecA, $miaA, $deB) {
    $r = llamar($empT, $tecA, 'Técnico', 'GET', 'backend/alertas_incidentes.php');
    $ids = idsDe($r['json']['alertas'] ?? []);
    verdadero(in_array($miaA, $ids, true), 'falta su orden atrasada');
    verdadero(in_array($deB, $ids, true), 'falta una ajena atrasada');
});

grupo('Adjuntos, refacciones y cotizaciones (D-64 revoca D-9; D-12 y RP-17 sin cambio)');

prueba('D-64: el Técnico ve y borra adjuntos de una orden ajena, igual que los suyos', function () use ($empT, $tecA, $adminT, $miaA, $deB) {
    global $pdo;
    $dir = __DIR__ . '/../' . carpetaEmpresa('uploads');
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $ajeno = "inc{$deB}_" . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '_ajeno.jpg';
    $propio = "inc{$miaA}_" . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '_propio.jpg';
    foreach ([[$deB, $ajeno], [$miaA, $propio]] as [$o, $n]) {
        file_put_contents("$dir/$n", 'jpg');
        $pdo->prepare('INSERT INTO archivos_incidencias (incidencia_id, ruta_archivo) VALUES (?, ?)')->execute([$o, '../' . carpetaEmpresa('uploads') . "/$n"]);
    }
    try {
        igual(200, llamar($empT, $tecA, 'Técnico', 'GET', 'backend/archivo.php', ['get' => ['ruta' => carpetaEmpresa('uploads') . "/$ajeno"]])['http'], 'ver ajeno:');
        igual(200, llamar($empT, $tecA, 'Técnico', 'GET', 'backend/archivo.php', ['get' => ['ruta' => carpetaEmpresa('uploads') . "/$propio"]])['http'], 'ver propio:');
        $r = llamar($empT, $tecA, 'Técnico', 'POST', 'backend/eliminar_archivo.php', ['post' => ['id_incidencia' => $deB, 'url_archivo' => $ajeno]]);
        verdadero(!empty($r['json']['exito']), 'no pudo borrar un adjunto ajeno: ' . mb_substr($r['texto'], 0, 120));
        verdadero(!is_file("$dir/$ajeno"), 'el adjunto ajeno no se borró');
    } finally {
        @unlink("$dir/$ajeno"); @unlink("$dir/$propio");
        como($empT, $adminT, 'Administrador');
    }
});

prueba('D-64: el Técnico registra y consulta refacciones también en una orden ajena', function () use ($empT, $tecA, $adminT, $miaA, $deB) {
    global $pdo;
    $pdo->prepare("INSERT INTO inventario_articulos (sku, nombre, categoria, existencia, costo_unitario) VALUES (?, 'Ref T', 'Refacción', 10, 1)")->execute(['T' . bin2hex(random_bytes(4))]);
    $art = (int)$pdo->lastInsertId();
    $r1 = llamar($empT, $tecA, 'Técnico', 'POST', 'backend/inventario.php', ['get' => ['accion' => 'consumir_incidencia'], 'json' => ['incidencia_id' => $deB, 'articulo_id' => $art, 'cantidad' => 1]]);
    verdadero(!empty($r1['json']['exito']), 'no pudo consumir en una ajena: ' . mb_substr($r1['texto'], 0, 120));
    $r2 = llamar($empT, $tecA, 'Técnico', 'GET', 'backend/inventario.php', ['get' => ['accion' => 'consumos_incidencia', 'incidencia_id' => $deB]]);
    verdadero(!empty($r2['json']['exito']), 'no pudo consultar consumos de una ajena: ' . mb_substr($r2['texto'], 0, 120));
    $r = llamar($empT, $tecA, 'Técnico', 'POST', 'backend/inventario.php', ['get' => ['accion' => 'consumir_incidencia'], 'json' => ['incidencia_id' => $miaA, 'articulo_id' => $art, 'cantidad' => 1]]);
    como($empT, $adminT, 'Administrador');
    verdadero(!empty($r['json']['exito']), 'no pudo registrar una refacción en su propia orden: ' . mb_substr($r['texto'], 0, 120));
});

prueba('D-64 · RP-17: el Técnico crea cotizaciones en cualquier orden, pero "listar" y "ver" siguen limitados a las que él creó', function () use ($empT, $tecA, $adminT, $miaA, $deB) {
    global $pdo;
    $pdo->prepare('INSERT INTO clientes (nombre) VALUES (?)')->execute(['CLIENTE T']);
    // D-64: ya puede cotizar una orden de otro técnico (antes D-9 lo bloqueaba).
    $r = llamar($empT, $tecA, 'Técnico', 'POST', 'backend/cotizaciones.php', ['get' => ['accion' => 'crear_desde_incidencia'], 'json' => ['incidencia_id' => $deB]]);
    verdadero(!empty($r['json']['exito']), 'no pudo cotizar la orden de otro técnico: ' . mb_substr($r['texto'], 0, 140));
    // RP-17 (sin cambio): "listar" ya no lo bloquea el acceso a la orden, pero solo trae LAS QUE ÉL CREÓ.
    $listado = llamar($empT, $tecA, 'Técnico', 'GET', 'backend/cotizaciones.php', ['get' => ['accion' => 'listar', 'incidencia_id' => $deB]]);
    verdadero(!empty($listado['json']['exito']), 'no pudo listar cotizaciones de la orden ajena: ' . mb_substr($listado['texto'], 0, 140));
    $idsListado = idsDe($listado['json']['data'] ?? $listado['json']['cotizaciones'] ?? (isset($listado['json'][0]) ? $listado['json'] : []));
    verdadero(in_array((int)$r['json']['cotizacion']['id'], $idsListado, true), 'no aparece la que él mismo creó en esa orden');
    como($empT, $adminT, 'Administrador');
    $deAdmin = cotCrearDesdeIncidencia($pdo, $miaA);   // la crea el Administrador en una orden del Técnico
    noVisible(llamar($empT, $tecA, 'Técnico', 'GET', 'backend/cotizaciones.php', ['get' => ['accion' => 'detalle', 'id' => $deAdmin['id']]]), 'vio una cotización que no creó (RP-17)');
    $propia = llamar($empT, $tecA, 'Técnico', 'POST', 'backend/cotizaciones.php', ['get' => ['accion' => 'crear_desde_incidencia'], 'json' => ['incidencia_id' => $miaA]]);
    como($empT, $adminT, 'Administrador');
    verdadero(!empty($propia['json']['exito']), 'no pudo cotizar su propia orden: ' . mb_substr($propia['texto'], 0, 140));
});

grupo('Identidad del técnico (AS-7)');

prueba('H-16 · AS-7: un técnico con nombre o alias de 2 letras se reconoce', function () {
    igual(['JC'], separarTecnicos('JC'), 'separarTecnicos("JC"):');
    verdadero(tecnicoCoincide('JC', 'JC/Ana López'), 'tecnicoCoincide("JC", "JC/Ana López")');
});

grupo('Casos límite de la identidad (auditoría del paso 3)');

prueba('D-64: "Jose" ve las órdenes de "José" (ya no depende de que coincida el nombre)', function () use ($empT, $adminT) {
    // Antes esta prueba cazaba un bug de colación de acentos en el filtro de D-9. Con D-9
    // revocada el filtro ya no existe (D-64): "Jose" ve CUALQUIER orden, coincida o no el
    // nombre, así que el resultado es el mismo pero por una razón distinta.
    $sx = bin2hex(random_bytes(2));
    $jose = usuarioTemporal($empT, 'Técnico', ['nombre' => "Jose Perez $sx"]);
    $deJose2 = ordenT(['tecnico' => "José Pérez $sx"]);
    $r = llamar($empT, $jose, 'Técnico', 'GET', 'backend/server.php');
    como($empT, $adminT, 'Administrador');
    verdadero(in_array($deJose2, idsDe(isset($r['json'][0]) ? $r['json'] : []), true), 'Jose no ve la orden de José');
});

prueba('D-64: si reasignan la orden, el Técnico que creó el borrador lo sigue editando (RP-17 manda, no D-9)', function () use ($empT, $tecA, $adminT, $nomA, $nomB) {
    global $pdo;
    $orden = ordenT(['tecnico' => $nomA]);
    $r = llamar($empT, $tecA, 'Técnico', 'POST', 'backend/cotizaciones.php', ['get' => ['accion' => 'crear_desde_incidencia'], 'json' => ['incidencia_id' => $orden]]);
    como($empT, $adminT, 'Administrador');
    $cot = $r['json']['cotizacion'] ?? null;
    verdadero($cot !== null, 'no se creó el borrador: ' . mb_substr($r['texto'], 0, 120));
    $pdo->prepare('UPDATE incidencias SET tecnico = ? WHERE id = ?')->execute([$nomB, $orden]);
    $fila = cotFila($pdo, (int)$cot['id']);
    $_SESSION = ['user_id' => $tecA, 'rol' => 'Técnico', 'nombre' => $nomA, 'empresa_id' => $empT];
    $puede = cotPuedeEditar($fila);
    como($empT, $adminT, 'Administrador');
    verdadero($puede, 'el Técnico que creó el borrador ya no puede editarlo tras reasignar la orden');
});
