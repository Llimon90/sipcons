-- 026: revierte la migración 025 (D-66, dado de baja a petición del dueño: 2026-12-01).
-- Quita usuarios.novedades_version si existe. Se puede ejecutar más de una vez.
SET NAMES utf8mb4;

DROP PROCEDURE IF EXISTS servidesk_026;

DELIMITER $$
CREATE PROCEDURE servidesk_026()
BEGIN
    IF (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND CONVERT(TABLE_NAME USING utf8mb4) = CONVERT('usuarios' USING utf8mb4)
        AND CONVERT(COLUMN_NAME USING utf8mb4) = CONVERT('novedades_version' USING utf8mb4)) > 0 THEN
        ALTER TABLE usuarios DROP COLUMN novedades_version;
    END IF;
END$$
DELIMITER ;

CALL servidesk_026();
DROP PROCEDURE servidesk_026;
