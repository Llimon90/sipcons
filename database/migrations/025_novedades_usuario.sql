-- 025: aviso de "qué hay de nuevo" tras un upgrade (D-66).
-- usuarios.novedades_version: NULL o la última versión de novedades que el usuario ya vio.
-- Si es distinta a la versión actual (NOVEDADES_VERSION en backend/lib/asistente_helpers.php)
-- y el usuario YA conocía el sistema (su asistente de onboarding no está pendiente), se le
-- muestra un recorrido corto de "qué cambió" en vez del recorrido completo de onboarding.
-- Se puede ejecutar más de una vez. Sin esta migración el sistema funciona como antes
-- (nadie ve el aviso de novedades).
SET NAMES utf8mb4;

DROP PROCEDURE IF EXISTS servidesk_025;

DELIMITER $$
CREATE PROCEDURE servidesk_025()
BEGIN
    IF (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND CONVERT(TABLE_NAME USING utf8mb4) = CONVERT('usuarios' USING utf8mb4)
        AND CONVERT(COLUMN_NAME USING utf8mb4) = CONVERT('novedades_version' USING utf8mb4)) = 0 THEN
        ALTER TABLE usuarios ADD COLUMN novedades_version VARCHAR(20) DEFAULT NULL
            COMMENT 'Última versión de "qué hay de nuevo" que vio (D-66)' AFTER asistente;
    END IF;
END$$
DELIMITER ;

CALL servidesk_025();
DROP PROCEDURE servidesk_025;
