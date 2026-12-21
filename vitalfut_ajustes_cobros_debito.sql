-- ============================================================================
-- VitalFut - Ajustes de base de datos: gestión de cobros del débito automático
-- Descuento sobre un cobro pendiente y pago recibido en sede.
-- Fecha: 2026-12-21
--
-- PARA QUÉ SIRVE
--   Actualiza una base de datos que YA tiene la pasarela de pagos
--   (vitalfut_ajustes_pasarela_pagos.sql o las migraciones 2026_12_09_*) al
--   esquema actual. Equivale a correr la migración
--   2026_12_21_000001_add_descuento_y_pago_manual_to_suscripcion_cobros
--   con `php artisan migrate`.
--
-- CÓMO USARLO
--   1. Haz una copia de seguridad de la base de datos.
--   2. Ejecútalo UNA sola vez (phpMyAdmin > Importar, o `mysql < archivo`).
--      No es re-ejecutable: una segunda corrida falla en el ALTER
--      ("Duplicate column name") sin dañar nada.
--   3. NO lo ejecutes si ya corriste `php artisan migrate`, ni sobre una base
--      creada desde el vitalfut.sql actual (ya trae estos cambios).
--
-- Al final registra la migración como aplicada para que un
-- `php artisan migrate` posterior no intente repetirla.
-- No borra datos: agrega columnas a suscripcion_cobros y marca los cobros ya
-- aprobados como pagados con tarjeta.
--
-- DESPUÉS DE APLICARLO (en el servidor)
--   - En el .env: PAGOS_REINTENTO_INTERVALO_DIAS=3 (si la variable existe con
--     otro valor, cámbiala; si no existe, el valor por defecto ya es 3).
--   - Limpia la configuración: GET /clear desde el panel (o
--     `php artisan config:clear`).
-- ============================================================================

SET NAMES utf8mb4;

-- ----------------------------------------------------------------------------
-- 1. suscripcion_cobros: descuento y pago recibido en sede
-- ----------------------------------------------------------------------------
ALTER TABLE `suscripcion_cobros`
  ADD COLUMN `monto_original` int UNSIGNED DEFAULT NULL COMMENT 'Valor antes del descuento aplicado desde el panel. NULL = sin descuento' AFTER `monto`,
  ADD COLUMN `descuento_motivo` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `monto_original`,
  ADD COLUMN `descuento_por` bigint UNSIGNED DEFAULT NULL AFTER `descuento_motivo`,
  ADD COLUMN `descuento_at` datetime DEFAULT NULL AFTER `descuento_por`,
  ADD COLUMN `medio_pago` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Cómo se pagó: tarjeta (pasarela), efectivo, transferencia, datafono, otro. NULL = sin pagar' AFTER `aprobado_at`,
  ADD COLUMN `pago_referencia` varchar(60) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Número de recibo o comprobante del pago recibido en sede' AFTER `medio_pago`,
  ADD COLUMN `pago_observacion` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `pago_referencia`,
  ADD COLUMN `pago_registrado_por` bigint UNSIGNED DEFAULT NULL AFTER `pago_observacion`,
  ADD KEY `suscripcion_cobros_descuento_por_foreign` (`descuento_por`),
  ADD KEY `suscripcion_cobros_pago_registrado_por_foreign` (`pago_registrado_por`),
  ADD CONSTRAINT `suscripcion_cobros_descuento_por_foreign` FOREIGN KEY (`descuento_por`) REFERENCES `users` (`id`),
  ADD CONSTRAINT `suscripcion_cobros_pago_registrado_por_foreign` FOREIGN KEY (`pago_registrado_por`) REFERENCES `users` (`id`);

-- ----------------------------------------------------------------------------
-- 2. Todo lo cobrado hasta hoy se pagó con la tarjeta inscrita
-- ----------------------------------------------------------------------------
UPDATE `suscripcion_cobros` SET `medio_pago` = 'tarjeta' WHERE `estado` = 'aprobado';

-- ----------------------------------------------------------------------------
-- 3. Migración de Laravel ya contenida en este archivo
-- ----------------------------------------------------------------------------
SET @lote := (SELECT IFNULL(MAX(`batch`), 0) + 1 FROM `migrations`);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT m.migration, @lote
FROM (
  SELECT '2026_12_21_000001_add_descuento_y_pago_manual_to_suscripcion_cobros' AS migration
) m
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `migration` FROM `migrations`) x WHERE x.migration = m.migration);
