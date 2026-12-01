<?php
require_once __DIR__ . '/../auth/middleware.php';
require_once __DIR__ . '/../auth/permisos.php';
requirePermisoAlguno('reportes');
// buscar_reportes.php

ob_start(); 
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    
    header("Content-Type: application/json");
    header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
    header("Pragma: no-cache");

    $cliente          = isset($_GET['cliente']) ? trim($_GET['cliente']) : '';
    $fecha_inicio     = isset($_GET['fecha_inicio']) ? trim($_GET['fecha_inicio']) : '';
    $fecha_fin        = isset($_GET['fecha_fin']) ? trim($_GET['fecha_fin']) : '';
    $estatus          = isset($_GET['estatus']) ? trim($_GET['estatus']) : '';
    $sucursal         = isset($_GET['sucursal']) ? trim($_GET['sucursal']) : '';
    $tecnico          = isset($_GET['tecnico']) ? trim($_GET['tecnico']) : '';
    $tipo_equipo      = isset($_GET['tipo_equipo']) ? trim($_GET['tipo_equipo']) : '';
    $solo_activas     = isset($_GET['solo_activas']) ? trim($_GET['solo_activas']) : '';
    $solo_programadas = isset($_GET['solo_programadas']) ? trim($_GET['solo_programadas']) : '';

    $params = [];
    $types = "";

    // D-64: el Técnico ve todas las órdenes (D-9 revocada); los mantenimientos programados (sin
    // técnico, "Por asignar") no le corresponden.
    require_once __DIR__ . '/lib/incidencias_helpers.php';
    // A-H10: los programados siempre están "Por asignar": con filtro de técnico no hay ninguno
    if ((soloOrdenesPropias() || $tecnico !== '') && !empty($solo_programadas) && $solo_programadas === '1') {
        if (ob_get_length()) ob_clean();
        echo json_encode(["message" => "No se encontraron datos"]);
        exit;
    }

    if (!empty($solo_programadas) && $solo_programadas === '1') {
        // CORRECCIÓN: COALESCE(p.garantia, 0) añadido en el GROUP_CONCAT
        // LEFT JOIN a ventas para mostrar el folio real (VT-00001) y no el id
        // interno de la venta, así coincide con la nomenclatura de la tabla Ventas.
        $sql = "SELECT * FROM (
            SELECT
                MIN(p.id) as id,
                'PROG-CAL' as numero_incidente,
                IF(p.origen = 'Venta propia', CONCAT('Venta #', MAX(v.folio)), 'Equipo Externo') as reporte_cliente,
                p.cliente as cliente,
                p.sucursal as sucursal,
                CONCAT('Sin póliza: contactar para recomendar Mantenimiento de ', COUNT(p.id), ' equipo(s).') as falla,
                p.proxima_calibracion as fecha,
                'Programado' as estatus,
                MAX(p.equipo) as categoria,
                'Por asignar' as tecnico,
                GROUP_CONCAT(CONCAT_WS('~', p.marca, p.modelo, COALESCE(p.numero_serie, 'S/N'), COALESCE(p.calibracion, 0), COALESCE(p.frecuencia_servicio, 0), COALESCE(p.garantia, 0), COALESCE(DATE(p.fecha_registro), '')) SEPARATOR '||') as detalles_completos
            FROM padron_equipos p
            LEFT JOIN ventas v ON p.venta_id = v.id
            WHERE COALESCE(p.servicio, 0) = 0 AND p.calibracion > 0 AND p.proxima_calibracion IS NOT NULL
            GROUP BY p.venta_id, p.origen, p.cliente, p.sucursal, p.proxima_calibracion

            UNION ALL

            SELECT
                MIN(p.id) as id,
                'PROG-SERV' as numero_incidente,
                IF(p.origen = 'Venta propia', CONCAT('Venta #', MAX(v.folio)), 'Equipo Externo') as reporte_cliente,
                p.cliente as cliente,
                p.sucursal as sucursal,
                CONCAT('Póliza: Mantenimiento de ', COUNT(p.id), ' equipo(s).') as falla,
                p.proximo_servicio as fecha,
                'Programado' as estatus,
                MAX(p.equipo) as categoria,
                'Por asignar' as tecnico,
                GROUP_CONCAT(CONCAT_WS('~', p.marca, p.modelo, COALESCE(p.numero_serie, 'S/N'), COALESCE(p.calibracion, 0), COALESCE(p.frecuencia_servicio, 0), COALESCE(p.garantia, 0), COALESCE(DATE(p.fecha_registro), '')) SEPARATOR '||') as detalles_completos
            FROM padron_equipos p
            LEFT JOIN ventas v ON p.venta_id = v.id
            WHERE p.servicio = 1 AND p.frecuencia_servicio > 0 AND p.proximo_servicio IS NOT NULL
            GROUP BY p.venta_id, p.origen, p.cliente, p.sucursal, p.proximo_servicio
        ) AS programadas WHERE 1=1";
    } else {
        $sql = "SELECT id, numero_incidente, reporte_cliente, cliente, sucursal, falla, fecha, estatus, categoria, tecnico, '' as detalles_completos 
                FROM incidencias WHERE 1=1";
        if (soloOrdenesPropias()) {
            [$soloMias, $paramsMias] = filtroOrdenesSesion($pdo);
            $sql .= " AND $soloMias";
            foreach ($paramsMias as $pm) { $params[] = $pm; $types .= "s"; }
        }
                
        if (!empty($solo_activas) && $solo_activas === '1') {
            $sql .= ' AND ' . sqlOrdenActiva();  // D-4
        }
        if (!empty($estatus)) {
            $sql .= " AND estatus = ?";
            $params[] = $estatus;
            $types .= "s";
        }
        if (!empty($tecnico)) {
            // Técnico completo dentro de "A/B": "Ernesto Chávez" no atrapa a
            // su homónimo "Ernesto Chávez Rice" (ver sqlCoincideTecnico()).
            $sql .= " AND CONCAT('/', REPLACE(REPLACE(TRIM(tecnico), ' /', '/'), '/ ', '/'), '/') LIKE ?";
            $params[] = '%/' . addcslashes($tecnico, '%_' . chr(92)) . '/%';
            $types .= "s";
        }
    }

    if (!empty($cliente) && $cliente !== 'todos') {
        $sql .= " AND cliente = ?";
        $params[] = $cliente;
        $types .= "s";
    }
    if (!empty($fecha_inicio)) {
        $sql .= " AND fecha >= ?";
        $params[] = $fecha_inicio;
        $types .= "s";
    }
    if (!empty($fecha_fin)) {
        $sql .= " AND fecha <= ?";
        $params[] = $fecha_fin;
        $types .= "s";
    }
    if (!empty($sucursal)) {
        $sql .= " AND sucursal LIKE ?";
        $params[] = "%$sucursal%";
        $types .= "s";
    }
    if (!empty($tipo_equipo)) {
        $sql .= " AND categoria = ?";
        $params[] = $tipo_equipo;
        $types .= "s";
    }

    if (!empty($solo_programadas) && $solo_programadas === '1') {
        $sql .= " ORDER BY fecha ASC";
    } else {
        $sql .= " ORDER BY id DESC";
    }

    $stmt = $conn->prepare($sql);
    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    
    $stmt->execute();
    $result = $stmt->get_result();
    $incidencias = [];

    while ($fila = $result->fetch_assoc()) {
        $incidencias[] = $fila;
    }

    $incidencias = filtrarOrdenesVisibles($pdo, $incidencias);  // D-64 (ya es "ve todo")
    if (ob_get_length()) ob_clean();
    echo json_encode(empty($incidencias) ? ["message" => "No se encontraron datos"] : $incidencias);

    $stmt->close();
    $conn->close();

} catch (Exception $e) {
    if (ob_get_length()) ob_clean();
    echo json_encode(["error" => "Error atrapado en PHP: " . mensajeErrorPublico($e)]);
    exit;
}
?>