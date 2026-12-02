<?php
// Asistente guiado por rol (D-20). El progreso vive en usuarios.asistente (migración 013):
// NULL = pendiente (se abre solo), 'cerrado' o 'terminado' (ya no se abre solo; se puede
// volver a abrir desde Ayuda -> Recorrido guiado). Requiere $pdo.

const ASISTENTE_ESTADOS = ['cerrado', 'terminado'];

function asistenteDisponible(PDO $pdo): bool {
    static $hay = null;
    if ($hay === null) {
        try {
            $hay = (bool)$pdo->query("SHOW COLUMNS FROM usuarios LIKE 'asistente'")->fetch();
        } catch (Throwable $e) {
            $hay = false;
        }
    }
    return $hay;
}

/** 'nuevo', 'cerrado' o 'terminado'; null si falta la migración 013 o el usuario no es de la empresa. */
function asistenteEstado(PDO $pdo, int $usuarioId, int $empresaId): ?string {
    if (!asistenteDisponible($pdo)) return null;
    $st = $pdo->prepare('SELECT asistente FROM usuarios WHERE id = ? AND empresa_id = ?');
    $st->execute([$usuarioId, $empresaId]);
    $valor = $st->fetchColumn();
    if ($valor === false) return null;
    return in_array($valor, ASISTENTE_ESTADOS, true) ? $valor : 'nuevo';
}

/** Guarda el progreso del usuario (solo dentro de su empresa). */
function asistenteGuardar(PDO $pdo, int $usuarioId, int $empresaId, string $estado): void {
    if (!in_array($estado, ASISTENTE_ESTADOS, true)) throw new InvalidArgumentException('Estado del asistente no válido.');
    if (!asistenteDisponible($pdo)) return;
    $pdo->prepare('UPDATE usuarios SET asistente = ? WHERE id = ? AND empresa_id = ?')->execute([$estado, $usuarioId, $empresaId]);
}

// ---------------------------------------------------------------------
// D-66 (2026-12-01): aviso corto de "qué hay de nuevo" tras un upgrade, separado del
// onboarding completo (D-20). usuarios.novedades_version (migración 025) guarda la última
// versión de novedades que el usuario ya vio. Solo le toca a quien YA conocía el sistema
// (su asistente de onboarding no está pendiente); un usuario nuevo ya ve todo en el
// recorrido completo, así que no se le duplica. Sube NOVEDADES_VERSION en cada ronda de
// novedades para que vuelva a aparecer una sola vez más.
// ---------------------------------------------------------------------
const NOVEDADES_VERSION = '2026-12-01';

function novedadesDisponible(PDO $pdo): bool {
    static $hay = null;
    if ($hay === null) {
        try {
            $hay = (bool)$pdo->query("SHOW COLUMNS FROM usuarios LIKE 'novedades_version'")->fetch();
        } catch (Throwable $e) {
            $hay = false;
        }
    }
    return $hay;
}

/** true si a este usuario le toca ver el aviso de "qué hay de nuevo". */
function novedadesPendientes(PDO $pdo, int $usuarioId, int $empresaId, ?string $estadoAsistente): bool {
    if (!novedadesDisponible($pdo)) return false;
    if ($estadoAsistente === 'nuevo' || $estadoAsistente === null) return false;
    $st = $pdo->prepare('SELECT novedades_version FROM usuarios WHERE id = ? AND empresa_id = ?');
    $st->execute([$usuarioId, $empresaId]);
    $actual = $st->fetchColumn();
    if ($actual === false) return false;
    return $actual !== NOVEDADES_VERSION;
}

/** Marca las novedades actuales como vistas (solo dentro de su empresa). */
function novedadesGuardar(PDO $pdo, int $usuarioId, int $empresaId): void {
    if (!novedadesDisponible($pdo)) return;
    $pdo->prepare('UPDATE usuarios SET novedades_version = ? WHERE id = ? AND empresa_id = ?')
        ->execute([NOVEDADES_VERSION, $usuarioId, $empresaId]);
}
