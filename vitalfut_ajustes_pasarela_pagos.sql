-- ============================================================================
-- VitalFut - Ajustes de base de datos para la pasarela de pagos (PlacetoPay)
-- Débito automático, pagos únicos en línea, seguro y auditoría.
-- Fecha: 2026-12-09
--
-- PARA QUÉ SIRVE
--   Actualiza una base de datos EXISTENTE (creada desde un vitalfut.sql anterior
--   al 2026-12-09) al esquema actual. Equivale a correr las migraciones
--   2026_12_09_000001 a 000005 con `php artisan migrate`.
--
-- CÓMO USARLO
--   1. Haz una copia de seguridad de la base de datos.
--   2. Ejecútalo UNA sola vez (phpMyAdmin > Importar, o `mysql < archivo`).
--      No es re-ejecutable: una segunda corrida falla en el primer ALTER
--      ("Duplicate column name") sin dañar nada.
--   3. NO lo ejecutes si ya corriste `php artisan migrate`, ni sobre una base
--      creada desde el vitalfut.sql actual (ya trae estos cambios).
--
-- Al final registra las migraciones como aplicadas para que un
-- `php artisan migrate` posterior no intente repetirlas.
-- No borra ni modifica datos existentes: solo agrega columnas y tablas.
-- ============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ----------------------------------------------------------------------------
-- 1. planes: condiciones del débito automático y del seguro
-- ----------------------------------------------------------------------------
ALTER TABLE `planes`
  MODIFY `tipo_plan` enum('suscripcion','prepago') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'prepago' COMMENT 'Tipo: suscripcion (débito automático mensual) o prepago (pago único)',
  ADD COLUMN `duracion_meses` smallint UNSIGNED DEFAULT NULL COMMENT 'Débito automático: total de meses a cobrar. NULL = indefinido hasta cancelar',
  ADD COLUMN `permanencia_meses` smallint UNSIGNED NOT NULL DEFAULT '0' COMMENT 'Fidelidad mínima en meses (0 = sin permanencia)',
  ADD COLUMN `preaviso_cancelacion_dias` smallint UNSIGNED NOT NULL DEFAULT '30' COMMENT 'Días de preaviso para cancelar el débito automático',
  ADD COLUMN `multa_cancelacion_valor` int UNSIGNED NOT NULL DEFAULT '0' COMMENT 'Multa en COP por cancelar sin cumplir permanencia o preaviso',
  ADD COLUMN `seguro_modo` enum('no_aplica','opcional','obligatorio') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'no_aplica' COMMENT 'Si el plan cobra seguro: no aplica, lo elige el cliente o es obligatorio',
  ADD COLUMN `seguro_valor` int UNSIGNED NOT NULL DEFAULT '59000' COMMENT 'Valor del seguro en COP',
  ADD COLUMN `seguro_dias_cobro` smallint UNSIGNED NOT NULL DEFAULT '15' COMMENT 'Días después del primer pago en que se cobra el seguro',
  ADD COLUMN `seguro_vigencia_meses` smallint UNSIGNED NOT NULL DEFAULT '12' COMMENT 'Meses de cobertura de cada cobro de seguro',
  ADD COLUMN `acceso_todas_sedes` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1 = el plan permite entrenar en cualquier sede';

-- ----------------------------------------------------------------------------
-- 2. per_planes: enlace con la suscripción / orden web que lo originó
-- ----------------------------------------------------------------------------
ALTER TABLE `per_planes`
  ADD COLUMN `suscripcion_id` bigint UNSIGNED DEFAULT NULL COMMENT 'Suscripción (débito automático) a la que pertenece este periodo',
  ADD COLUMN `orden_id` bigint UNSIGNED DEFAULT NULL COMMENT 'Orden de pago web que originó el plan',
  ADD COLUMN `origen` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'panel' COMMENT 'panel o web',
  ADD KEY `per_planes_suscripcion_id_index` (`suscripcion_id`),
  ADD KEY `per_planes_orden_id_index` (`orden_id`);

-- ----------------------------------------------------------------------------
-- 3. transacciones_pago: una fila por operación con la pasarela
-- ----------------------------------------------------------------------------
ALTER TABLE `transacciones_pago`
  MODIFY `persona_id` bigint UNSIGNED DEFAULT NULL COMMENT 'Persona que paga (NULL si aún no existe)',
  MODIFY `estado` enum('pendiente','aprobado','rechazado','cancelado','reembolsado','error') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pendiente';

ALTER TABLE `transacciones_pago`
  ADD COLUMN `orden_id` bigint UNSIGNED DEFAULT NULL,
  ADD COLUMN `suscripcion_id` bigint UNSIGNED DEFAULT NULL,
  ADD COLUMN `suscripcion_cobro_id` bigint UNSIGNED DEFAULT NULL,
  ADD COLUMN `token_id` bigint UNSIGNED DEFAULT NULL,
  ADD COLUMN `operacion` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'sesion_pago' COMMENT 'sesion_pago, sesion_token, collect, invalidate, reverse',
  ADD COLUMN `request_id` bigint UNSIGNED DEFAULT NULL COMMENT 'requestId de la pasarela',
  ADD COLUMN `internal_reference` bigint UNSIGNED DEFAULT NULL COMMENT 'internalReference de la transacción',
  ADD COLUMN `intento` tinyint UNSIGNED NOT NULL DEFAULT '1',
  ADD COLUMN `autorizacion` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  ADD COLUMN `franquicia` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  ADD COLUMN `banco` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  ADD COLUMN `ultimos_digitos` varchar(4) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  ADD COLUMN `estado_pasarela` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  ADD COLUMN `razon` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  ADD COLUMN `mensaje` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  ADD KEY `transacciones_pago_orden_id_index` (`orden_id`),
  ADD KEY `transacciones_pago_suscripcion_id_index` (`suscripcion_id`),
  ADD KEY `transacciones_pago_suscripcion_cobro_id_index` (`suscripcion_cobro_id`),
  ADD KEY `transacciones_pago_request_id_index` (`request_id`);

-- ----------------------------------------------------------------------------
-- 4. Tablas nuevas
--    plan_tarifas, tokens_pago, ordenes_pago, suscripciones,
--    suscripcion_cobros, seguros, webhooks_pasarela, pagos_auditoria
-- ----------------------------------------------------------------------------
CREATE TABLE `plan_tarifas` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `plan_id` bigint unsigned NOT NULL,
  `mes_desde` smallint unsigned NOT NULL COMMENT 'Primer mes (ciclo) al que aplica, desde 1',
  `mes_hasta` smallint unsigned DEFAULT NULL COMMENT 'Último mes al que aplica. NULL = en adelante',
  `valor` int unsigned NOT NULL COMMENT 'Valor a cobrar en COP en cada mes del rango',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_plan_tarifas_plan_mes` (`plan_id`,`mes_desde`),
  CONSTRAINT `plan_tarifas_plan_id_foreign` FOREIGN KEY (`plan_id`) REFERENCES `planes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `tokens_pago` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `pasarela_id` bigint unsigned NOT NULL,
  `persona_id` bigint unsigned DEFAULT NULL,
  `token` text COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Token de la pasarela, cifrado con APP_KEY',
  `subtoken` text COLLATE utf8mb4_unicode_ci COMMENT 'Subtoken de la pasarela, cifrado con APP_KEY',
  `token_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'SHA-256 del token para búsquedas sin descifrar',
  `franquicia` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `franquicia_nombre` varchar(60) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `banco` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ultimos_digitos` varchar(4) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `valido_hasta` date DEFAULT NULL,
  `estado` enum('activo','invalidado','vencido') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'activo',
  `invalidado_at` datetime DEFAULT NULL,
  `motivo_invalidacion` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `tokens_pago_pasarela_id_foreign` (`pasarela_id`),
  KEY `tokens_pago_persona_id_foreign` (`persona_id`),
  KEY `tokens_pago_token_hash_index` (`token_hash`),
  KEY `tokens_pago_estado_index` (`estado`),
  CONSTRAINT `tokens_pago_pasarela_id_foreign` FOREIGN KEY (`pasarela_id`) REFERENCES `pasarelas_pago` (`id`),
  CONSTRAINT `tokens_pago_persona_id_foreign` FOREIGN KEY (`persona_id`) REFERENCES `personas` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `ordenes_pago` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `uuid` char(36) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Identificador público de la orden (página de resultado)',
  `referencia` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Referencia enviada a la pasarela',
  `pasarela_id` bigint unsigned NOT NULL,
  `plan_id` bigint unsigned NOT NULL,
  `sede_id` bigint unsigned DEFAULT NULL,
  `persona_id` bigint unsigned DEFAULT NULL,
  `tipo` enum('pago_unico','suscripcion') COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo_doc` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `documento` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `datos_cliente` text COLLATE utf8mb4_unicode_ci COMMENT 'Datos del cliente nuevo (JSON cifrado con APP_KEY)',
  `cliente_existia` tinyint(1) NOT NULL DEFAULT '0',
  `fecha_inicio` date DEFAULT NULL COMMENT 'Solo pago único; el débito inicia el día del pago',
  `monto_plan` int unsigned NOT NULL COMMENT 'Valor del plan cobrado en el pago inicial',
  `monto_seguro` int unsigned NOT NULL DEFAULT '0' COMMENT 'Seguro incluido en el pago inicial',
  `monto_total` int unsigned NOT NULL,
  `incluye_seguro` tinyint(1) NOT NULL DEFAULT '0',
  `moneda` char(3) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'COP',
  `condiciones` json DEFAULT NULL COMMENT 'Condiciones del plan al crear la orden (tarifas, duración, permanencia, cancelación, seguro)',
  `estado` enum('creada','pendiente','procesando','aprobada','rechazada','expirada','error') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'creada',
  `request_id` bigint unsigned DEFAULT NULL COMMENT 'requestId de la sesión en la pasarela',
  `process_url` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `estado_pasarela` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `mensaje` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `expira_en` datetime DEFAULT NULL,
  `idempotency_key` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `acepta_terminos_at` datetime DEFAULT NULL,
  `acepta_datos_at` datetime DEFAULT NULL,
  `acepta_debito_at` datetime DEFAULT NULL,
  `version_textos` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ip` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_agent` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `token_id` bigint unsigned DEFAULT NULL,
  `per_plan_id` bigint unsigned DEFAULT NULL,
  `suscripcion_id` bigint unsigned DEFAULT NULL,
  `ultima_consulta_at` datetime DEFAULT NULL,
  `resuelta_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ordenes_pago_uuid_unique` (`uuid`),
  UNIQUE KEY `ordenes_pago_referencia_unique` (`referencia`),
  UNIQUE KEY `ordenes_pago_idempotency_key_unique` (`idempotency_key`),
  KEY `ordenes_pago_pasarela_id_foreign` (`pasarela_id`),
  KEY `ordenes_pago_plan_id_foreign` (`plan_id`),
  KEY `ordenes_pago_sede_id_foreign` (`sede_id`),
  KEY `ordenes_pago_persona_id_foreign` (`persona_id`),
  KEY `ordenes_pago_token_id_foreign` (`token_id`),
  KEY `ordenes_pago_per_plan_id_foreign` (`per_plan_id`),
  KEY `idx_ordenes_estado_expira` (`estado`,`expira_en`),
  KEY `ordenes_pago_documento_index` (`documento`),
  KEY `ordenes_pago_estado_index` (`estado`),
  KEY `ordenes_pago_request_id_index` (`request_id`),
  KEY `ordenes_pago_suscripcion_id_index` (`suscripcion_id`),
  CONSTRAINT `ordenes_pago_pasarela_id_foreign` FOREIGN KEY (`pasarela_id`) REFERENCES `pasarelas_pago` (`id`),
  CONSTRAINT `ordenes_pago_per_plan_id_foreign` FOREIGN KEY (`per_plan_id`) REFERENCES `per_planes` (`id`),
  CONSTRAINT `ordenes_pago_persona_id_foreign` FOREIGN KEY (`persona_id`) REFERENCES `personas` (`id`),
  CONSTRAINT `ordenes_pago_plan_id_foreign` FOREIGN KEY (`plan_id`) REFERENCES `planes` (`id`),
  CONSTRAINT `ordenes_pago_sede_id_foreign` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`id`),
  CONSTRAINT `ordenes_pago_token_id_foreign` FOREIGN KEY (`token_id`) REFERENCES `tokens_pago` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `suscripciones` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `uuid` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `persona_id` bigint unsigned NOT NULL,
  `plan_id` bigint unsigned NOT NULL,
  `sede_id` bigint unsigned DEFAULT NULL,
  `orden_id` bigint unsigned DEFAULT NULL,
  `token_id` bigint unsigned DEFAULT NULL,
  `estado` enum('activa','en_mora','cancelacion_programada','cancelada','finalizada') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'activa',
  `fecha_inicio` date NOT NULL,
  `dia_cobro` tinyint unsigned NOT NULL COMMENT 'Día del mes en que se cobra (aniversario del inicio)',
  `proximo_cobro` date DEFAULT NULL COMMENT 'Fecha de la próxima mensualidad',
  `ciclo_actual` smallint unsigned NOT NULL DEFAULT '0' COMMENT 'Mensualidades pagadas',
  `duracion_meses` smallint unsigned DEFAULT NULL COMMENT 'Copia del plan al contratar. NULL = indefinido',
  `permanencia_hasta` date DEFAULT NULL,
  `preaviso_cancelacion_dias` smallint unsigned NOT NULL DEFAULT '30',
  `multa_cancelacion_valor` int unsigned NOT NULL DEFAULT '0',
  `tarifas` json NOT NULL COMMENT 'Copia de plan_tarifas al contratar',
  `seguro_incluido` tinyint(1) NOT NULL DEFAULT '0',
  `seguro_valor` int unsigned NOT NULL DEFAULT '0',
  `seguro_dias_cobro` smallint unsigned NOT NULL DEFAULT '15',
  `seguro_vigencia_meses` smallint unsigned NOT NULL DEFAULT '12',
  `fecha_fin` date DEFAULT NULL COMMENT 'Fecha en que terminó o terminará el servicio',
  `cancelacion_solicitada_at` datetime DEFAULT NULL,
  `cancelacion_efectiva` date DEFAULT NULL,
  `cancelacion_multa` int unsigned NOT NULL DEFAULT '0',
  `motivo_baja` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'mora, cliente, admin, fin_plan',
  `observacion` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cancelada_por` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `suscripciones_uuid_unique` (`uuid`),
  KEY `suscripciones_plan_id_foreign` (`plan_id`),
  KEY `suscripciones_sede_id_foreign` (`sede_id`),
  KEY `suscripciones_orden_id_foreign` (`orden_id`),
  KEY `suscripciones_token_id_foreign` (`token_id`),
  KEY `suscripciones_cancelada_por_foreign` (`cancelada_por`),
  KEY `idx_suscripciones_persona_estado` (`persona_id`,`estado`),
  KEY `suscripciones_estado_index` (`estado`),
  KEY `suscripciones_proximo_cobro_index` (`proximo_cobro`),
  CONSTRAINT `suscripciones_cancelada_por_foreign` FOREIGN KEY (`cancelada_por`) REFERENCES `users` (`id`),
  CONSTRAINT `suscripciones_orden_id_foreign` FOREIGN KEY (`orden_id`) REFERENCES `ordenes_pago` (`id`),
  CONSTRAINT `suscripciones_persona_id_foreign` FOREIGN KEY (`persona_id`) REFERENCES `personas` (`id`),
  CONSTRAINT `suscripciones_plan_id_foreign` FOREIGN KEY (`plan_id`) REFERENCES `planes` (`id`),
  CONSTRAINT `suscripciones_sede_id_foreign` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`id`),
  CONSTRAINT `suscripciones_token_id_foreign` FOREIGN KEY (`token_id`) REFERENCES `tokens_pago` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `suscripcion_cobros` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `suscripcion_id` bigint unsigned NOT NULL,
  `concepto` enum('mensualidad','seguro','multa') COLLATE utf8mb4_unicode_ci NOT NULL,
  `numero_ciclo` smallint unsigned NOT NULL COMMENT 'Mes del plan (mensualidad) o consecutivo del concepto',
  `periodo_desde` date DEFAULT NULL,
  `periodo_hasta` date DEFAULT NULL,
  `monto` int unsigned NOT NULL,
  `fecha_programada` date NOT NULL,
  `estado` enum('programado','en_proceso','aprobado','fallido','cancelado') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'programado',
  `intentos` tinyint unsigned NOT NULL DEFAULT '0',
  `proximo_intento` date DEFAULT NULL,
  `ultimo_intento_at` datetime DEFAULT NULL,
  `per_plan_id` bigint unsigned DEFAULT NULL,
  `transaccion_id` bigint unsigned DEFAULT NULL COMMENT 'Transacción aprobada',
  `aprobado_at` datetime DEFAULT NULL,
  `mensaje` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cobro_suscripcion_concepto_ciclo` (`suscripcion_id`,`concepto`,`numero_ciclo`),
  KEY `suscripcion_cobros_per_plan_id_foreign` (`per_plan_id`),
  KEY `suscripcion_cobros_fecha_programada_index` (`fecha_programada`),
  KEY `suscripcion_cobros_estado_index` (`estado`),
  KEY `suscripcion_cobros_proximo_intento_index` (`proximo_intento`),
  CONSTRAINT `suscripcion_cobros_per_plan_id_foreign` FOREIGN KEY (`per_plan_id`) REFERENCES `per_planes` (`id`),
  CONSTRAINT `suscripcion_cobros_suscripcion_id_foreign` FOREIGN KEY (`suscripcion_id`) REFERENCES `suscripciones` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `seguros` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `persona_id` bigint unsigned NOT NULL,
  `suscripcion_id` bigint unsigned DEFAULT NULL,
  `suscripcion_cobro_id` bigint unsigned DEFAULT NULL,
  `orden_id` bigint unsigned DEFAULT NULL,
  `valor` int unsigned NOT NULL,
  `vigente_desde` date NOT NULL,
  `vigente_hasta` date NOT NULL,
  `estado` enum('vigente','anulado') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'vigente',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `seguros_suscripcion_id_foreign` (`suscripcion_id`),
  KEY `seguros_suscripcion_cobro_id_foreign` (`suscripcion_cobro_id`),
  KEY `seguros_orden_id_foreign` (`orden_id`),
  KEY `idx_seguros_persona_vigencia` (`persona_id`,`vigente_hasta`),
  CONSTRAINT `seguros_orden_id_foreign` FOREIGN KEY (`orden_id`) REFERENCES `ordenes_pago` (`id`),
  CONSTRAINT `seguros_persona_id_foreign` FOREIGN KEY (`persona_id`) REFERENCES `personas` (`id`),
  CONSTRAINT `seguros_suscripcion_cobro_id_foreign` FOREIGN KEY (`suscripcion_cobro_id`) REFERENCES `suscripcion_cobros` (`id`),
  CONSTRAINT `seguros_suscripcion_id_foreign` FOREIGN KEY (`suscripcion_id`) REFERENCES `suscripciones` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `webhooks_pasarela` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `pasarela_id` bigint unsigned DEFAULT NULL,
  `request_id` bigint unsigned DEFAULT NULL,
  `referencia` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `estado_notificado` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `payload` json DEFAULT NULL,
  `firma_valida` tinyint(1) NOT NULL DEFAULT '0',
  `procesado` tinyint(1) NOT NULL DEFAULT '0',
  `procesado_at` datetime DEFAULT NULL,
  `resultado` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ip` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `webhooks_pasarela_pasarela_id_foreign` (`pasarela_id`),
  KEY `webhooks_pasarela_request_id_index` (`request_id`),
  CONSTRAINT `webhooks_pasarela_pasarela_id_foreign` FOREIGN KEY (`pasarela_id`) REFERENCES `pasarelas_pago` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pagos_auditoria` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `entidad_tipo` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'orden, suscripcion, cobro, token, transaccion, seguro',
  `entidad_id` bigint unsigned NOT NULL,
  `evento` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL,
  `estado_anterior` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `estado_nuevo` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `detalle` json DEFAULT NULL,
  `origen` enum('web','webhook','cron','admin','sistema') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'sistema',
  `user_id` bigint unsigned DEFAULT NULL,
  `ip` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `pagos_auditoria_user_id_foreign` (`user_id`),
  KEY `idx_auditoria_entidad` (`entidad_tipo`,`entidad_id`),
  CONSTRAINT `pagos_auditoria_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. Pasarela (solo catálogo: las credenciales van en el .env, no aquí)
-- ----------------------------------------------------------------------------
INSERT INTO `pasarelas_pago` (`nombre`, `codigo`, `activo`, `configuracion`, `created_at`, `updated_at`)
SELECT 'PlacetoPay', 'placetopay', 1, NULL, NOW(), NOW()
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `codigo` FROM `pasarelas_pago`) p WHERE p.codigo = 'placetopay');

-- ----------------------------------------------------------------------------
-- 6. Migraciones de Laravel ya contenidas en este esquema
-- ----------------------------------------------------------------------------
SET @lote := (SELECT IFNULL(MAX(`batch`), 0) + 1 FROM `migrations`);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT m.migration, @lote
FROM (
  SELECT '2014_10_12_000000_create_users_table' AS migration
  UNION ALL SELECT '2014_10_12_100000_create_password_resets_table' AS migration
  UNION ALL SELECT '2014_10_12_200000_add_two_factor_columns_to_users_table' AS migration
  UNION ALL SELECT '2019_08_19_000000_create_failed_jobs_table' AS migration
  UNION ALL SELECT '2019_12_14_000001_create_personal_access_tokens_table' AS migration
  UNION ALL SELECT '2022_01_05_022810_create_personas_table' AS migration
  UNION ALL SELECT '2022_01_05_022909_create_sedes_table' AS migration
  UNION ALL SELECT '2022_01_05_023052_create_plans_table' AS migration
  UNION ALL SELECT '2022_01_05_023213_create_empresas_table' AS migration
  UNION ALL SELECT '2022_01_06_232716_create_sessions_table' AS migration
  UNION ALL SELECT '2022_02_01_025216_create_per_planes_table' AS migration
  UNION ALL SELECT '2022_02_01_025733_create_factura_table' AS migration
  UNION ALL SELECT '2022_02_01_025755_create_ingreso__table' AS migration
  UNION ALL SELECT '2026_04_13_000000_add_test_resistencia_to_medida_detalles' AS migration
  UNION ALL SELECT '2026_12_09_000001_add_debito_y_seguro_to_planes' AS migration
  UNION ALL SELECT '2026_12_09_000002_create_tablas_de_pagos_en_linea' AS migration
  UNION ALL SELECT '2026_12_09_000003_create_bitacoras_de_pagos' AS migration
  UNION ALL SELECT '2026_12_09_000004_adapt_transacciones_y_per_planes_para_pasarela' AS migration
  UNION ALL SELECT '2026_12_09_000005_add_condiciones_to_ordenes_pago' AS migration
) m
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `migration` FROM `migrations`) x WHERE x.migration = m.migration);

SET FOREIGN_KEY_CHECKS = 1;
