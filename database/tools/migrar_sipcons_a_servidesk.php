<?php
/**
 * Migración de datos: SIPCONS (una sola empresa, tablas sin prefijo) ->
 * Servidesk (empresa 1, tablas con prefijo e1_).
 *
 * Mueve los datos reales de producción de SIPCONS a la estructura de Servidesk,
 * conservando los IDs (para que las relaciones incidencia/venta/cliente/padrón
 * sigan cuadrando) y la numeración de folios (SIP-#### continúa sin chocar).
 *
 * NO es un endpoint ni toca la app: es una herramienta de línea de comandos que
 * se corre UNA vez por base, igual que los otros scripts de database/tools/.
 *
 * Es resistente a la versión del esquema destino: antes de cada INSERT consulta
 * las columnas que REALMENTE existen en la tabla destino y solo inserta esas
 * (el schema.sql de una instalación nueva tiene menos columnas que la plantilla
 * ya migrada: p. ej. sucursal_id/limite_credito las agregan migraciones de
 * Servidesk más tarde, con default, así que omitirlas aquí es seguro).
 *
 * ── Qué asume ───────────────────────────────────────────────────────────────
 *  - ORIGEN: esquema viejo de SIPCONS con datos reales (migraciones 001-014
 *    aplicadas: reporte_cliente / categoria / numero_serie).
 *  - DESTINO: esquema de Servidesk cargado con database/schema.sql (las tablas
 *    e1_* vacías; schema.sql crea sola la empresa 1 'demo', que este script
 *    convierte en la empresa de SIPCONS). Cargar SIN seed.sql.
 *  - Ambas bases en el mismo servidor MySQL.
 *
 * ── Cómo se corre ───────────────────────────────────────────────────────────
 *    C:\xampp\php\php.exe database\tools\migrar_sipcons_a_servidesk.php \
 *        --origen=sipcons_old --destino=servidesk_prod [--prefijo-folio=SIP] \
 *        [--migrar-auditoria] [--migrar-analytics] [--force]
 *
 * El repo es PÚBLICO: este archivo NO contiene datos de clientes; todo sale de
 * la base origen en tiempo de ejecución.
 *
 * ── PASO MANUAL OBLIGATORIO: mover los archivos físicos ─────────────────────
 * Esta herramienta reescribe en la BD las rutas de los adjuntos a la carpeta de
 * la empresa (uploads/ -> uploads/e<ID>/, manuales/ -> manuales/e<ID>/), porque
 * backend/archivo.php SOLO sirve uploads/e<ID>/... y manuales/e<ID>/... (da 404
 * a cualquier otra forma). Pero NO mueve los archivos del disco. Tras migrar,
 * en el servidor hay que mover físicamente el contenido viejo a la subcarpeta de
 * la empresa. Con empresa=1, por SSH:
 *     cd public_html/uploads && mkdir -p e1
 *     shopt -s dotglob; for f in *; do [ "$f" = e1 ] || [ "$f" = .htaccess ] || mv "$f" e1/; done
 *     cd ../manuales && mkdir -p e1
 *     shopt -s dotglob; for f in *; do [ "$f" = e1 ] || [ "$f" = .htaccess ] || mv "$f" e1/; done
 * (Sin SSH, el mismo movimiento desde el Administrador de archivos de cPanel.)
 * Verifica abriendo un adjunto de una orden y uno de una venta antes del go-live.
 */

declare(strict_types=1);
mb_internal_encoding('UTF-8');

// Reescritura de rutas de archivos (uploads/... -> uploads/e<ID>/...): sin esto,
// backend/archivo.php daría 404 a TODO adjunto migrado. Ver rutas_empresa.php.
require_once __DIR__ . '/rutas_empresa.php';
require_once __DIR__ . '/folios_empresa.php';

$opts = getopt('', ['origen:', 'destino:', 'host:', 'user:', 'pass:', 'empresa:', 'prefijo-folio:', 'force', 'migrar-auditoria', 'migrar-analytics', 'resolver-folios-duplicados']);
$ORIGEN   = $opts['origen']  ?? null;
$DESTINO  = $opts['destino'] ?? null;
$HOST     = $opts['host']    ?? '127.0.0.1';
$USER     = $opts['user']    ?? 'root';
$PASS     = $opts['pass']    ?? '';
$EMPRESA  = (int)($opts['empresa'] ?? 1);
$FORCE    = isset($opts['force']);
$MIG_AUD  = isset($opts['migrar-auditoria']);
$MIG_ANA  = isset($opts['migrar-analytics']);
$RESOLVER_DUP = isset($opts['resolver-folios-duplicados']);
$PREF_OVERRIDE = $opts['prefijo-folio'] ?? null;
$P = 'e' . $EMPRESA . '_';

if (!$ORIGEN || !$DESTINO) {
    fwrite(STDERR, "Faltan --origen y/o --destino.\n");
    fwrite(STDERR, "Ej: php database/tools/migrar_sipcons_a_servidesk.php --origen=sipcons_old --destino=servidesk_prod\n");
    exit(1);
}

try {
    $pdo = new PDO("mysql:host=$HOST;charset=utf8mb4", $USER, $PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo->exec('SET NAMES utf8mb4');
} catch (PDOException $e) {
    fwrite(STDERR, 'No se pudo conectar a MySQL: ' . $e->getMessage() . "\n");
    exit(1);
}

$o  = fn(string $t): string => "`$ORIGEN`.`$t`";
$d  = fn(string $t): string => "`$DESTINO`.`$P$t`";
$dc = fn(string $t): string => "`$DESTINO`.`$t`";

function existeTabla(PDO $pdo, string $base, string $tabla): bool {
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?');
    $st->execute([$base, $tabla]);
    return (bool)$st->fetchColumn();
}
function columnas(PDO $pdo, string $base, string $tabla): array {
    $st = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = ? AND table_name = ?');
    $st->execute([$base, $tabla]);
    return array_column($st->fetchAll(), 'COLUMN_NAME');
}
function cuenta(PDO $pdo, string $base, string $tabla): int {
    return existeTabla($pdo, $base, $tabla) ? (int)$pdo->query("SELECT COUNT(*) FROM `$base`.`$tabla`")->fetchColumn() : -1;
}

/**
 * INSERT..SELECT filtrando a las columnas que existen en la tabla destino.
 *  $map: [ columnaDestino => expresiónSQL sobre el SELECT del origen ].
 * Solo se insertan las columnas de $map que existan de verdad en el destino.
 */
function migrar(PDO $pdo, string $titulo, string $destBase, string $destTabla, string $fromSql, array $map): void {
    $existentes = columnas($pdo, $destBase, $destTabla);
    $cols = []; $exprs = [];
    foreach ($map as $col => $expr) {
        if (in_array($col, $existentes, true)) { $cols[] = "`$col`"; $exprs[] = "$expr AS `$col`"; }
    }
    if (!$cols) { echo "   $titulo: (sin columnas coincidentes, omitido)\n"; return; }
    $sql = "INSERT INTO `$destBase`.`$destTabla` (" . implode(', ', $cols) . ") SELECT " . implode(', ', $exprs) . " FROM $fromSql";
    $n = $pdo->exec($sql);
    echo "   $titulo: $n filas\n";
}

foreach ([$ORIGEN, $DESTINO] as $b) {
    $hay = $pdo->prepare('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = ?');
    $hay->execute([$b]);
    if (!$hay->fetchColumn()) { fwrite(STDERR, "La base '$b' no existe.\n"); exit(1); }
}
if (!existeTabla($pdo, $DESTINO, "{$P}incidencias")) {
    fwrite(STDERR, "El destino '$DESTINO' no tiene las tablas de Servidesk ({$P}incidencias). Carga database/schema.sql primero.\n");
    exit(1);
}
if (!$FORCE && cuenta($pdo, $DESTINO, "{$P}incidencias") > 0) {
    fwrite(STDERR, "El destino ya tiene datos en {$P}incidencias. Carga una base limpia (schema.sql sin seed) o usa --force.\n");
    exit(1);
}

echo "== Migración SIPCONS -> Servidesk ==\n";
echo "   Origen : $ORIGEN\n   Destino: $DESTINO (empresa $EMPRESA, prefijo $P)\n\n";

// Prefijo de folio: el indicado, o el de los folios existentes (SIP-0001 -> SIP), o SIP.
$prefijoFolio = $PREF_OVERRIDE;
if (!$prefijoFolio) {
    $f = $pdo->query("SELECT numero_incidente FROM {$o('incidencias')} WHERE numero_incidente IS NOT NULL AND numero_incidente <> '' ORDER BY id DESC LIMIT 1")->fetchColumn();
    if ($f && preg_match('/^([A-Za-z]+)/', (string)$f, $m)) $prefijoFolio = strtoupper($m[1]);
}
$prefijoFolio = $prefijoFolio ?: 'SIP';
echo "   Prefijo de folio: $prefijoFolio\n\n";

$categorias = $pdo->query("SELECT DISTINCT categoria FROM {$o('incidencias')} WHERE categoria IS NOT NULL AND categoria <> '' ORDER BY categoria")->fetchAll(PDO::FETCH_COLUMN);

// Roles viejos de SIPCONS -> roles de Servidesk
$mapRol = "CASE rol
             WHEN 'Administrador' THEN 'Administrador'
             WHEN 'Supervisor' THEN 'Supervisor'
             WHEN 'Administrativo' THEN 'Administrativo'
             WHEN 'Técnico' THEN 'Técnico'
             WHEN 'Programador' THEN 'Administrador'
             WHEN 'Técnico/Administrador' THEN 'Administrador'
             WHEN 'Técnico/Administrativo' THEN 'Supervisor'
             ELSE 'Técnico' END";

// Folios de incidencia duplicados: Servidesk exige numero_incidente único
// (uniq_numero_incidente en e1_incidencias). Si el origen trae duplicados, el
// INSERT haría rollback. Por defecto se detiene y los lista (no cambia un folio
// de negocio en silencio); con --resolver-folios-duplicados se conservan TODAS
// las incidencias y a las repetidas (salvo la de menor id) se les agrega el
// sufijo "-<id>" para que el folio quede único y no se pierda ninguna.
$dups = $pdo->query("SELECT numero_incidente, COUNT(*) n FROM {$o('incidencias')}
    WHERE numero_incidente IS NOT NULL AND numero_incidente <> ''
    GROUP BY numero_incidente HAVING n > 1")->fetchAll();
if ($dups) {
    $lista = implode(', ', array_map(fn($d) => $d['numero_incidente'] . " (x{$d['n']})", $dups));
    if (!$RESOLVER_DUP) {
        fwrite(STDERR, "\nHay folios de incidencia duplicados en el origen: $lista\n");
        fwrite(STDERR, "Servidesk exige numero_incidente único. Opciones:\n");
        fwrite(STDERR, "  - Corrige esos folios en el origen (decide cuál conservar), o\n");
        fwrite(STDERR, "  - Reejecuta con --resolver-folios-duplicados para conservar ambas\n");
        fwrite(STDERR, "    (a la de mayor id se le agrega el sufijo -<id> en el folio).\n");
        exit(1);
    }
    echo "AVISO: folios duplicados que se resolverán con sufijo -<id>: $lista\n";
}
// Expresión del folio: con la bandera, sufija las repetidas (salvo la de menor id).
$exprFolio = $RESOLVER_DUP
    ? "CASE WHEN EXISTS (SELECT 1 FROM {$o('incidencias')} i2
            WHERE i2.numero_incidente = i.numero_incidente AND i2.id < i.id)
         THEN CONCAT(i.numero_incidente, '-', i.id) ELSE i.numero_incidente END"
    : 'i.numero_incidente';

$pdo->beginTransaction();
try {
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

    // 0. Empresa: schema.sql ya creó la empresa 1 ('demo'); la volvemos la de SIPCONS.
    $marca = json_encode([
        'nombre' => 'SIPCONS', 'prefijo_folio' => $prefijoFolio,
        'categorias' => array_values($categorias), 'zona_horaria' => 'America/Tijuana',
    ], JSON_UNESCAPED_UNICODE);
    $pdo->prepare(
        "INSERT INTO {$dc('empresas')} (id, slug, nombre, estado, marca, creado_en)
         VALUES (?, 'sipcons', 'SIPCONS', 'activa', ?, NOW())
         ON DUPLICATE KEY UPDATE nombre = VALUES(nombre), estado = VALUES(estado), marca = VALUES(marca)"
    )->execute([$EMPRESA, $marca]);
    echo "0. empresa $EMPRESA lista (estado activa, marca SIPCONS).\n";

    echo "1. Catálogos y clientes\n";
    if (existeTabla($pdo, $ORIGEN, 'marcas'))
        migrar($pdo, 'marcas', $DESTINO, "{$P}marcas", $o('marcas'),
            ['id' => 'id', 'nombre' => 'nombre', 'activo' => 'COALESCE(activo,1)']);
    if (existeTabla($pdo, $ORIGEN, 'modelos'))
        migrar($pdo, 'modelos', $DESTINO, "{$P}modelos", $o('modelos'),
            ['id' => 'id', 'marca_id' => 'marca_id', 'nombre' => 'nombre',
             'tipo_equipo' => "COALESCE(NULLIF(tipo_equipo,''),'General')", 'activo' => 'COALESCE(activo,1)']);
    if (existeTabla($pdo, $ORIGEN, 'documentos')) {
        // La fecha de subida se llama `fecha_subida` en producción y en algunas
        // versiones `subido_en`; usamos la que exista en el origen.
        $colsDoc = columnas($pdo, $ORIGEN, 'documentos');
        $fechaDoc = in_array('fecha_subida', $colsDoc, true) ? 'fecha_subida'
                  : (in_array('subido_en', $colsDoc, true) ? 'subido_en' : 'NOW()');
        migrar($pdo, 'documentos', $DESTINO, "{$P}documentos", $o('documentos'), [
            'id' => 'id', 'modelo_id' => 'modelo_id',
            'tipo_documento' => "CASE LOWER(COALESCE(tipo_documento,''))
                WHEN 'manual' THEN 'manual' WHEN 'lista_partes' THEN 'lista_partes' WHEN 'tutorial' THEN 'tutorial'
                WHEN 'imagen' THEN 'imagen' WHEN 'diagrama' THEN 'diagrama' WHEN 'esquema' THEN 'esquema'
                WHEN 'firmware' THEN 'firmware' WHEN 'software' THEN 'software' ELSE 'otro' END",
            'nombre_archivo' => "COALESCE(NULLIF(nombre_archivo,''),'documento')", 'descripcion' => 'descripcion',
            'ruta_archivo' => sqlRutaConEmpresa("COALESCE(ruta_archivo,'')", $EMPRESA), 'fecha_subida' => "COALESCE($fechaDoc, NOW())"]);
    }
    migrar($pdo, 'clientes', $DESTINO, "{$P}clientes", $o('clientes'), [
        'id' => 'id', 'nombre' => 'nombre', 'rfc' => "COALESCE(rfc,'')", 'direccion' => "COALESCE(direccion,'')",
        'telefono' => "COALESCE(telefono,'')", 'contactos' => "COALESCE(contactos,'')", 'email' => "COALESCE(email,'')",
        'fecha_registro' => 'NOW()', 'dias_credito' => '0', 'limite_credito' => 'NULL']);
    if (existeTabla($pdo, $ORIGEN, 'cliente_contactos'))
        migrar($pdo, 'cliente_contactos', $DESTINO, "{$P}cliente_contactos", $o('cliente_contactos'),
            ['id' => 'id', 'cliente_id' => 'cliente_id', 'nombre' => 'nombre', 'telefono' => 'telefono', 'email' => 'email']);

    echo "2. Incidencias (órdenes de servicio) y archivos\n";
    migrar($pdo, 'incidencias', $DESTINO, "{$P}incidencias", "{$o('incidencias')} i", [
        'id' => 'i.id', 'reporte_cliente' => 'i.reporte_cliente', 'numero_incidente' => $exprFolio,
        'cliente' => 'i.cliente', 'contacto' => 'i.contacto', 'sucursal' => 'i.sucursal', 'sucursal_id' => 'NULL',
        'fecha' => 'i.fecha', 'tecnico' => 'i.tecnico', 'falla' => 'i.falla', 'categoria' => "COALESCE(i.categoria,'')",
        'numero_serie' => 'i.numero_serie', 'estatus' => 'i.estatus', 'motivo_estatus' => 'NULL',
        'accion' => 'i.accion', 'notas' => 'i.notas', 'clave_envio' => 'NULL']);
    if (existeTabla($pdo, $ORIGEN, 'archivos_incidencias'))
        migrar($pdo, 'archivos_incidencias', $DESTINO, "{$P}archivos_incidencias", $o('archivos_incidencias'),
            ['id' => 'id', 'incidencia_id' => 'incidencia_id', 'ruta_archivo' => sqlRutaConEmpresa("COALESCE(ruta_archivo,'')", $EMPRESA)]);

    echo "3. Ventas, detalles y archivos\n";
    migrar($pdo, 'ventas', $DESTINO, "{$P}ventas", $o('ventas'), [
        'id' => 'id', 'folio' => 'folio', 'cliente' => 'cliente',
        'fecha_registro' => 'COALESCE(fecha_registro, CURDATE())', 'fecha_actualizacion' => 'DATE(fecha_actualizacion)',
        'sucursal' => "COALESCE(sucursal,'')", 'sucursal_id' => 'NULL']);
    if (existeTabla($pdo, $ORIGEN, 'venta_detalles'))
        migrar($pdo, 'venta_detalles', $DESTINO, "{$P}venta_detalles", $o('venta_detalles'), [
            'id' => 'id', 'venta_id' => 'venta_id', 'articulo_id' => 'NULL', 'equipo' => 'equipo', 'marca' => 'marca',
            'modelo' => 'modelo', 'numero_serie' => "COALESCE(numero_serie,'')", 'garantia' => 'garantia',
            'calibracion' => 'COALESCE(calibracion,0)', 'servicio' => 'COALESCE(servicio,0)',
            'frecuencia_servicio' => 'COALESCE(frecuencia_servicio,0)', 'notas' => 'notas',
            'proxima_calibracion' => 'proxima_calibracion', 'proximo_servicio' => 'proximo_servicio']);
    if (existeTabla($pdo, $ORIGEN, 'venta_archivos'))
        migrar($pdo, 'venta_archivos', $DESTINO, "{$P}venta_archivos", $o('venta_archivos'),
            ['id' => 'id', 'venta_id' => 'venta_id', 'ruta_archivo' => sqlRutaConEmpresa("COALESCE(ruta_archivo,'')", $EMPRESA),
             'nombre_archivo' => 'nombre_archivo', 'tipo_archivo' => 'tipo_archivo']);

    // Ventas MONOLÍTICAS (producción vieja): el equipo vive DENTRO de `ventas`
    // (columnas equipo/marca/modelo/numero_serie/garantia/servicio/notas), no en
    // venta_detalles. Servidesk guarda el equipo solo en e1_venta_detalles, así que
    // generamos una partida de detalle por cada venta con equipo embebido que todavía
    // NO tenga filas en venta_detalles (para no duplicar las ventas que ya usan detalle).
    // El paso se omite solo cuando `ventas` no tiene columna `equipo` (esquema nuevo).
    $colsVentaOrigen = columnas($pdo, $ORIGEN, 'ventas');
    if (in_array('equipo', $colsVentaOrigen, true)) {
        // Sin id explícito: el AUTO_INCREMENT ya quedó sobre el MAX id migrado de
        // venta_detalles (los INSERT previos conservaron sus ids), así que las
        // partidas nuevas no chocan. NO se usa ALTER TABLE aquí: un DDL haría un
        // commit implícito y rompería la transacción de toda la migración.
        $fromMono = "{$o('ventas')} v
            WHERE COALESCE(NULLIF(TRIM(v.numero_serie),''), NULLIF(TRIM(v.equipo),'')) IS NOT NULL
              AND NOT EXISTS (SELECT 1 FROM {$o('venta_detalles')} d WHERE d.venta_id = v.id)";
        migrar($pdo, 'venta_detalles (equipo embebido en ventas)', $DESTINO, "{$P}venta_detalles", $fromMono, [
            'venta_id' => 'v.id', 'articulo_id' => 'NULL', 'equipo' => 'v.equipo', 'marca' => 'v.marca',
            'modelo' => 'v.modelo', 'numero_serie' => "COALESCE(v.numero_serie,'')", 'garantia' => 'v.garantia',
            'calibracion' => '0', 'servicio' => 'COALESCE(v.servicio,0)', 'frecuencia_servicio' => '0',
            'notas' => 'v.notas', 'proxima_calibracion' => 'NULL', 'proximo_servicio' => 'NULL']);

        // factura_path (archivo único del esquema viejo) -> e1_venta_archivos, si trae
        // ruta y la venta no tiene ya archivos migrados.
        if (in_array('factura_path', $colsVentaOrigen, true) && existeTabla($pdo, $ORIGEN, 'venta_archivos')) {
            $fromFact = "{$o('ventas')} v
                WHERE NULLIF(TRIM(v.factura_path),'') IS NOT NULL
                  AND NOT EXISTS (SELECT 1 FROM {$o('venta_archivos')} a WHERE a.venta_id = v.id)";
            migrar($pdo, 'venta_archivos (factura_path embebida)', $DESTINO, "{$P}venta_archivos", $fromFact, [
                'venta_id' => 'v.id', 'ruta_archivo' => sqlRutaConEmpresa("COALESCE(v.factura_path,'')", $EMPRESA),
                'nombre_archivo' => "'factura'", 'tipo_archivo' => 'NULL']);
        }
    }

    echo "4. Padrón de equipos\n";
    migrar($pdo, 'padron_equipos', $DESTINO, "{$P}padron_equipos", $o('padron_equipos'), [
        'id' => 'id', 'cliente' => 'cliente', 'sucursal' => 'sucursal', 'sucursal_id' => 'NULL',
        'equipo' => "COALESCE(NULLIF(equipo,''),'Equipo')", 'marca' => 'marca', 'modelo' => 'modelo',
        'numero_serie' => 'numero_serie', 'calibracion' => 'COALESCE(calibracion,0)', 'servicio' => 'COALESCE(servicio,0)',
        'frecuencia_servicio' => 'COALESCE(frecuencia_servicio,0)', 'garantia' => 'COALESCE(garantia,0)',
        'proxima_calibracion' => 'proxima_calibracion', 'proximo_servicio' => 'proximo_servicio',
        'origen' => "CASE WHEN origen = 'Venta SIPCONS' THEN 'Venta propia' ELSE 'Externo' END",
        'venta_id' => 'venta_id', 'venta_detalle_id' => 'venta_detalle_id', 'fecha_registro' => 'fecha_registro',
        'reemplazo_incidencia_id' => 'NULL', 'reemplazo_articulo_id' => 'NULL']);

    echo "5. Usuarios (tabla central con empresa_id) y permisos\n";
    $sinMapear = $pdo->query("SELECT DISTINCT rol FROM {$o('usuarios')}
        WHERE rol NOT IN ('Administrador','Supervisor','Administrativo','Técnico','Programador','Técnico/Administrador','Técnico/Administrativo')")->fetchAll(PDO::FETCH_COLUMN);
    if ($sinMapear) echo "   AVISO: roles no reconocidos (van a 'Técnico'): " . implode(', ', $sinMapear) . "\n";
    // Servidesk exige nombre único por empresa (uniq_empresa_nombre, insensible a
    // acentos: "Tomás" y "Tomas" chocan). A los nombres repetidos (salvo el de
    // menor id) se les agrega " (<usuario>)" para conservar TODOS los usuarios.
    $dupNom = $pdo->query("SELECT nombre, COUNT(*) n FROM {$o('usuarios')} GROUP BY nombre HAVING n > 1")->fetchAll();
    if ($dupNom) echo "   AVISO: nombres de usuario repetidos (se les agrega el login): "
        . implode(', ', array_map(fn($r) => $r['nombre'], $dupNom)) . "\n";
    $exprNombre = "CASE WHEN EXISTS (SELECT 1 FROM {$o('usuarios')} u2 WHERE u2.nombre = u.nombre AND u2.id < u.id)
                     THEN CONCAT(u.nombre, ' (', u.usuario, ')') ELSE u.nombre END";
    migrar($pdo, 'usuarios', $DESTINO, 'usuarios', "{$o('usuarios')} u", [
        'id' => 'u.id', 'empresa_id' => (string)$EMPRESA, 'nombre' => $exprNombre, 'alias_tecnico' => 'u.alias_tecnico',
        'correo' => "COALESCE(u.correo,'')", 'telefono' => "COALESCE(u.telefono,'')", 'usuario' => 'u.usuario',
        'password' => 'u.password', 'rol' => $mapRol, 'tema' => "COALESCE(NULLIF(u.tema,''),'claro')",
        'puede_cerrar' => '1', 'puede_autorizar_descuentos' => '0', 'debe_cambiar_password' => '0',
        'fecha_creacion' => 'NOW()']);
    // permisos_rol: el destino ya trae los defaults de Servidesk; INSERT IGNORE no los pisa.
    // Migramos los del origen solo donde no haya ya una regla (para no perder un permiso explícito que falte).
    if (existeTabla($pdo, $ORIGEN, 'permisos_rol')) {
        $n = $pdo->exec("INSERT IGNORE INTO {$d('permisos_rol')} (rol, modulo, permitido)
            SELECT $mapRol AS rol, modulo, MAX(permitido) AS permitido
            FROM {$o('permisos_rol')}
            WHERE modulo IN ('incidencias','reportes','clientes','ventas','inventario','usuarios','soporte','informes','historial','cotizaciones','finanzas')
            GROUP BY $mapRol, modulo");
        echo "   permisos_rol (añadidos sin pisar defaults): $n filas\n";
    }

    if ($MIG_AUD && existeTabla($pdo, $ORIGEN, 'auditoria')) {
        echo "6. Auditoría histórica\n";
        $tieneFolio = in_array('registro_folio', columnas($pdo, $ORIGEN, 'auditoria'), true);
        migrar($pdo, 'auditoria', $DESTINO, "{$P}auditoria", $o('auditoria'), [
            'id' => 'id', 'usuario_id' => 'usuario_id', 'usuario_nombre' => 'usuario_nombre', 'usuario_rol' => 'usuario_rol',
            'accion' => 'accion', 'tabla' => 'tabla', 'registro_id' => 'registro_id',
            'registro_folio' => $tieneFolio ? 'registro_folio' : 'NULL',
            'datos_anteriores' => 'datos_anteriores', 'datos_nuevos' => 'datos_nuevos',
            'ip_address' => 'ip_address', 'creado_en' => 'creado_en']);
    }

    if ($MIG_ANA && existeTabla($pdo, $ORIGEN, 'analytics_eventos')) {
        echo "6b. Analytics (telemetría de uso)\n";
        // Tabla CENTRAL (sin prefijo): mismas columnas que el origen + empresa_id.
        // migrar() solo inserta las columnas que existan de verdad en el destino.
        migrar($pdo, 'analytics_eventos', $DESTINO, 'analytics_eventos', $o('analytics_eventos'), [
            'id' => 'id', 'empresa_id' => (string)$EMPRESA, 'creado_en' => 'creado_en',
            'usuario_id' => 'usuario_id', 'usuario' => 'usuario', 'usuario_nombre' => 'usuario_nombre',
            'rol' => 'rol', 'sesion_id' => 'sesion_id', 'visita_id' => 'visita_id', 'tipo' => 'tipo',
            'pagina' => 'pagina', 'modulo' => 'modulo', 'elemento' => 'elemento', 'detalle' => 'detalle',
            'valor' => 'valor', 'extra' => 'extra', 'referrer_pagina' => 'referrer_pagina',
            'dispositivo' => 'dispositivo', 'navegador' => 'navegador', 'sistema' => 'sistema',
            'viewport' => 'viewport']);
    }

    echo "7. Inicializar contadores de folio (e1_folios)\n";
    // Portátil a propósito: el máximo sufijo numérico se calcula en PHP, no con
    // REGEXP_REPLACE en SQL (MySQL 5.7 de Hostinger no lo tiene, es de MySQL 8+;
    // el error que da es "No database selected" al no reconocer la función).
    $maxInc = 0;
    foreach ($pdo->query("SELECT numero_incidente FROM {$d('incidencias')}")->fetchAll(PDO::FETCH_COLUMN) as $f) {
        $maxInc = max($maxInc, sufijoNumericoFolio($f));
    }
    $maxVen = 0;
    foreach ($pdo->query("SELECT folio FROM {$d('ventas')}")->fetchAll(PDO::FETCH_COLUMN) as $f) {
        $maxVen = max($maxVen, sufijoNumericoFolio($f));
    }
    $pdo->prepare("INSERT INTO {$d('folios')} (clave, ultimo) VALUES ('incidencias', ?) ON DUPLICATE KEY UPDATE ultimo = GREATEST(ultimo, VALUES(ultimo))")->execute([$maxInc]);
    $pdo->prepare("INSERT INTO {$d('folios')} (clave, ultimo) VALUES ('ventas', ?) ON DUPLICATE KEY UPDATE ultimo = GREATEST(ultimo, VALUES(ultimo))")->execute([$maxVen]);
    echo "   folios: incidencias.ultimo=$maxInc, ventas.ultimo=$maxVen\n";

    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    $pdo->commit();
    echo "\nOK: migración aplicada (commit).\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, "\nERROR, se revirtió todo (rollback): " . $e->getMessage() . "\n");
    exit(1);
}

echo "\n== Verificación (origen -> destino) ==\n";
// Partidas de detalle y archivos generados desde ventas monolíticas: el destino
// tiene MÁS filas que el origen en esas dos tablas, y eso es correcto (no un error).
// Calculamos cuántas se agregaron para que el conteo esperado cuadre.
$embDet = 0; $embArch = 0;
if (in_array('equipo', columnas($pdo, $ORIGEN, 'ventas'), true)) {
    $embDet = (int)$pdo->query("SELECT COUNT(*) FROM {$o('ventas')} v
        WHERE COALESCE(NULLIF(TRIM(v.numero_serie),''), NULLIF(TRIM(v.equipo),'')) IS NOT NULL
          AND NOT EXISTS (SELECT 1 FROM {$o('venta_detalles')} d WHERE d.venta_id = v.id)")->fetchColumn();
    if (in_array('factura_path', columnas($pdo, $ORIGEN, 'ventas'), true) && existeTabla($pdo, $ORIGEN, 'venta_archivos')) {
        $embArch = (int)$pdo->query("SELECT COUNT(*) FROM {$o('ventas')} v
            WHERE NULLIF(TRIM(v.factura_path),'') IS NOT NULL
              AND NOT EXISTS (SELECT 1 FROM {$o('venta_archivos')} a WHERE a.venta_id = v.id)")->fetchColumn();
    }
}
// [origen, destino, filas_extra_esperadas_en_destino]
$pares = [
    ['clientes', "{$P}clientes", 0], ['cliente_contactos', "{$P}cliente_contactos", 0],
    ['incidencias', "{$P}incidencias", 0], ['archivos_incidencias', "{$P}archivos_incidencias", 0],
    ['ventas', "{$P}ventas", 0], ['venta_detalles', "{$P}venta_detalles", $embDet],
    ['venta_archivos', "{$P}venta_archivos", $embArch],
    ['padron_equipos', "{$P}padron_equipos", 0], ['marcas', "{$P}marcas", 0], ['modelos', "{$P}modelos", 0],
    ['documentos', "{$P}documentos", 0], ['usuarios', 'usuarios', 0],
];
$problemas = 0;
foreach ($pares as [$src, $dst, $extra]) {
    $co = cuenta($pdo, $ORIGEN, $src);
    $cd = $dst === 'usuarios'
        ? (int)$pdo->query("SELECT COUNT(*) FROM {$dc('usuarios')} WHERE empresa_id = $EMPRESA")->fetchColumn()
        : cuenta($pdo, $DESTINO, $dst);
    if ($co < 0) { printf("   %-22s (no existe en origen)\n", $src); continue; }
    $esperado = $co + $extra;
    if ($esperado !== $cd) $problemas++;
    $nota = $extra > 0 ? " (incluye +$extra de ventas monolíticas)" : '';
    printf("   %-22s %5d -> %-5d %s%s\n", $src, $co, $cd, $esperado === $cd ? 'OK' : '*** DIFERENTE ***', $nota);
}
echo $problemas === 0 ? "\nTodos los conteos cuadran.\n" : "\nHay $problemas tabla(s) con conteo distinto: revisar.\n";
exit($problemas === 0 ? 0 : 2);
