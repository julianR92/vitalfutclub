-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Servidor: localhost:3306
-- Tiempo de generación: 07-12-2026 a las 00:24:37
-- Actualizado el 09-12-2026: pasarela de pagos PlacetoPay (débito automático,
--   pagos en línea, seguro y auditoría). Para llevar una base ya existente a
--   este esquema usar vitalfut_ajustes_pasarela_pagos.sql.
-- Actualizado el 21-12-2026: descuento y pago en sede en suscripcion_cobros.
--   Sobre una base que ya tiene la pasarela usar vitalfut_ajustes_cobros_debito.sql.
-- Versión del servidor: 8.0.30
-- Versión de PHP: 7.4.19

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Base de datos: `vitalfut`
--

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `ciudades`
--

CREATE TABLE `ciudades` (
  `id` bigint UNSIGNED NOT NULL,
  `nombre` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `codigo` varchar(10) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Código único de ciudad',
  `estado` tinyint(1) NOT NULL DEFAULT '1' COMMENT '1=activo, 0=inactivo',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `congelacion_planes`
--

CREATE TABLE `congelacion_planes` (
  `id` bigint NOT NULL,
  `persona_id` bigint UNSIGNED NOT NULL,
  `tipo` varchar(2) NOT NULL COMMENT 'I=individual, M=Masivo',
  `fecha_inicio` date NOT NULL,
  `fecha_fin` date NOT NULL,
  `dif_dias` int NOT NULL,
  `observacion` varchar(255) DEFAULT NULL,
  `user_id` bigint UNSIGNED NOT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `empresa`
--

CREATE TABLE `empresa` (
  `id` bigint UNSIGNED NOT NULL,
  `nit` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Nit de la empresa',
  `razon_social` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Nombre de la empresa',
  `direccion` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Dirección de la empresa',
  `representante` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Representante legal',
  `telefono` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'teléfono',
  `correo` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Correo electrónico',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `factura`
--

CREATE TABLE `factura` (
  `id` bigint UNSIGNED NOT NULL,
  `per_plan_id` bigint UNSIGNED NOT NULL COMMENT 'Llave foranea de la tabla per_planes',
  `fecha_factura` date NOT NULL,
  `ruta_factura` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `failed_jobs`
--

CREATE TABLE `failed_jobs` (
  `id` bigint UNSIGNED NOT NULL,
  `uuid` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `connection` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `queue` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `payload` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `exception` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `failed_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `ingreso`
--

CREATE TABLE `ingreso` (
  `id` bigint UNSIGNED NOT NULL,
  `per_plan_id` bigint UNSIGNED NOT NULL COMMENT 'Llave foranea de la tabla per_plan',
  `fecha_ingreso` datetime NOT NULL,
  `user_id` bigint UNSIGNED DEFAULT NULL COMMENT 'user id de quien registra el ingreso',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `medida_detalles`
--

CREATE TABLE `medida_detalles` (
  `id` bigint UNSIGNED NOT NULL,
  `medida_sesion_id` bigint UNSIGNED NOT NULL,
  `persona_id` bigint UNSIGNED NOT NULL,
  `altura_cm` decimal(5,2) DEFAULT NULL,
  `peso_kg` decimal(6,2) DEFAULT NULL,
  `circunferencia_brazo` decimal(5,2) DEFAULT NULL,
  `circunferencia_cintura` decimal(5,2) DEFAULT NULL,
  `circunferencia_muslo` decimal(5,2) DEFAULT NULL,
  `porcentaje_grasa` decimal(5,2) DEFAULT NULL,
  `porcentaje_musculo` decimal(5,2) DEFAULT NULL,
  `grasa_visceral` int DEFAULT NULL,
  `imc` decimal(5,2) DEFAULT NULL COMMENT 'Calculado: peso / (altura_m)^2',
  `metabolismo_basal` int DEFAULT NULL COMMENT 'Harris-Benedict revisada para hombres',
  `edad_al_momento` int DEFAULT NULL COMMENT 'Edad en años a la fecha de la sesión',
  `sentadillas` int DEFAULT NULL COMMENT '#numero de sentadillas',
  `abdominales` int DEFAULT NULL COMMENT '#numero de abdominales',
  `flexiones` int DEFAULT NULL COMMENT '#numero de flexiones',
  `elasticidad` int DEFAULT NULL,
  `test_resistencia` decimal(3,1) DEFAULT NULL COMMENT 'test de cooper\r\n',
  `orden` int NOT NULL DEFAULT '0',
  `completado` tinyint(1) NOT NULL DEFAULT '0',
  `status` tinyint NOT NULL DEFAULT '1',
  `notas` text COLLATE utf8mb4_general_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `medida_sesiones`
--

CREATE TABLE `medida_sesiones` (
  `id` bigint UNSIGNED NOT NULL,
  `user_id` bigint UNSIGNED NOT NULL,
  `sede_id` bigint UNSIGNED NOT NULL,
  `fecha` date NOT NULL,
  `nota` text COLLATE utf8mb4_general_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `migrations`
--

CREATE TABLE `migrations` (
  `id` int UNSIGNED NOT NULL,
  `migration` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `batch` int NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `pasarelas_pago`
--

CREATE TABLE `pasarelas_pago` (
  `id` bigint UNSIGNED NOT NULL,
  `nombre` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Ej: PayU, Mercadopago, Stripe',
  `codigo` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Código identificador único',
  `activo` tinyint(1) NOT NULL DEFAULT '1',
  `configuracion` json DEFAULT NULL COMMENT 'Credenciales y configuración específica',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `password_resets`
--

CREATE TABLE `password_resets` (
  `email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `token` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `personal_access_tokens`
--

CREATE TABLE `personal_access_tokens` (
  `id` bigint UNSIGNED NOT NULL,
  `tokenable_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tokenable_id` bigint UNSIGNED NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `token` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `abilities` text COLLATE utf8mb4_unicode_ci,
  `last_used_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `personas`
--

CREATE TABLE `personas` (
  `id` bigint UNSIGNED NOT NULL,
  `tipo_doc` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Tipo de documento',
  `documento` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Número de documento',
  `nombres` varchar(25) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Nombres',
  `apellidos` varchar(25) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Apellidos',
  `fecha_nacimiento` date DEFAULT NULL COMMENT 'fecha de nacimiento',
  `direccion` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Dirección residencia',
  `telefono` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Teléfono',
  `correo` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Correo para notificaciones',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `per_planes`
--

CREATE TABLE `per_planes` (
  `id` bigint UNSIGNED NOT NULL,
  `persona_id` bigint UNSIGNED NOT NULL COMMENT 'Llave foranea de la tabla persona',
  `plan_id` bigint UNSIGNED NOT NULL COMMENT 'Llave foranea de la tabla planes',
  `sede_id` bigint UNSIGNED DEFAULT NULL COMMENT 'Llave foránea de la tabla sedes',
  `fecha_inicio` date NOT NULL,
  `fecha_fin` date NOT NULL,
  `numero_clase` smallint NOT NULL,
  `cantidad_plan` smallint NOT NULL,
  `total_plan` int DEFAULT NULL COMMENT 'Total de Factura',
  `estado` tinyint(1) NOT NULL,
  `observacion` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `suscripcion_id` bigint UNSIGNED DEFAULT NULL COMMENT 'Suscripción (débito automático) a la que pertenece este periodo',
  `orden_id` bigint UNSIGNED DEFAULT NULL COMMENT 'Orden de pago web que originó el plan',
  `origen` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'panel' COMMENT 'panel o web'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `planes`
--

CREATE TABLE `planes` (
  `id` bigint UNSIGNED NOT NULL,
  `nombre_plan` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Nombre del plan',
  `numero_clases` int NOT NULL COMMENT 'Número de clases que contiene el plan',
  `numero_dias` int NOT NULL COMMENT 'Número de dias',
  `valor` int NOT NULL COMMENT 'Valor del plan',
  `sede_id` bigint UNSIGNED NOT NULL COMMENT 'Llave foranea de la sede',
  `ciudad_id` bigint UNSIGNED DEFAULT NULL COMMENT 'Llave foránea de ciudad',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `descripcion_corta` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Descripción corta para web',
  `visible_web` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1=visible en web, 0=no visible',
  `status` tinyint(1) NOT NULL DEFAULT '1' COMMENT 'estado de los planes 1 activo  inactivo',
  `orden` smallint NOT NULL DEFAULT '0' COMMENT 'Orden de visualización en web',
  `descuento` decimal(5,2) NOT NULL DEFAULT '0.00' COMMENT 'Porcentaje de descuento (0-100)',
  `tipo_plan` enum('suscripcion','prepago') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'prepago' COMMENT 'Tipo: suscripcion (débito automático mensual) o prepago (pago único)',
  `duracion_meses` smallint UNSIGNED DEFAULT NULL COMMENT 'Débito automático: total de meses a cobrar. NULL = indefinido hasta cancelar',
  `permanencia_meses` smallint UNSIGNED NOT NULL DEFAULT '0' COMMENT 'Fidelidad mínima en meses (0 = sin permanencia)',
  `preaviso_cancelacion_dias` smallint UNSIGNED NOT NULL DEFAULT '30' COMMENT 'Días de preaviso para cancelar el débito automático',
  `multa_cancelacion_valor` int UNSIGNED NOT NULL DEFAULT '0' COMMENT 'Multa en COP por cancelar sin cumplir permanencia o preaviso',
  `seguro_modo` enum('no_aplica','opcional','obligatorio') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'no_aplica' COMMENT 'Si el plan cobra seguro: no aplica, lo elige el cliente o es obligatorio',
  `seguro_valor` int UNSIGNED NOT NULL DEFAULT '59000' COMMENT 'Valor del seguro en COP',
  `seguro_dias_cobro` smallint UNSIGNED NOT NULL DEFAULT '15' COMMENT 'Días después del primer pago en que se cobra el seguro',
  `seguro_vigencia_meses` smallint UNSIGNED NOT NULL DEFAULT '12' COMMENT 'Meses de cobertura de cada cobro de seguro',
  `acceso_todas_sedes` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1 = el plan permite entrenar en cualquier sede'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `planes_detalles`
--

CREATE TABLE `planes_detalles` (
  `id` bigint UNSIGNED NOT NULL,
  `plan_id` bigint UNSIGNED NOT NULL COMMENT 'Llave foránea del plan',
  `titulo` varchar(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Título del detalle/beneficio',
  `descripcion` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci COMMENT 'Descripción detallada',
  `icono` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Clase del ícono o nombre',
  `orden` smallint NOT NULL DEFAULT '0' COMMENT 'Orden de visualización',
  `tipo` enum('beneficio','restriccion','caracteristica') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'beneficio',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `sedes`
--

CREATE TABLE `sedes` (
  `id` bigint UNSIGNED NOT NULL,
  `ciudad_id` bigint UNSIGNED DEFAULT NULL COMMENT 'Llave foránea de ciudad',
  `user_id` bigint UNSIGNED DEFAULT NULL COMMENT 'Llave foránea del profesor a cargo',
  `nombre_sede` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Nombre de la sede',
  `direccion` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Dirección de la sede',
  `telefono` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Teléfono',
  `persona_cargo` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Nombre de la persona a cargod de la sede',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `sede_user`
--

CREATE TABLE `sede_user` (
  `id` bigint NOT NULL,
  `user_id` bigint UNSIGNED NOT NULL,
  `sede_id` bigint UNSIGNED NOT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `sessions`
--

CREATE TABLE `sessions` (
  `id` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` bigint UNSIGNED DEFAULT NULL,
  `ip_address` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_agent` text COLLATE utf8mb4_unicode_ci,
  `payload` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `last_activity` int NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `sorteo`
--

CREATE TABLE `sorteo` (
  `id` bigint NOT NULL,
  `sede_id` bigint UNSIGNED NOT NULL,
  `descripcion` varchar(100) COLLATE utf8mb4_general_ci NOT NULL,
  `jugadores_completos` int DEFAULT '0' COMMENT '0 = faltan jugadores por ingresar 1 = jugadores completos',
  `numero_equipos` int NOT NULL DEFAULT '0' COMMENT '0= sin definir 1 definido',
  `clasificacion_validada` int NOT NULL DEFAULT '0' COMMENT '0 = clasificación sin validar 1 = clasificación validada',
  `sorteo_finalizado` int NOT NULL DEFAULT '0' COMMENT '0 sin finalizar 1 = finalizado',
  `status` tinyint(1) NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `sorteo_equipos`
--

CREATE TABLE `sorteo_equipos` (
  `id` bigint NOT NULL,
  `sorteo_id` bigint NOT NULL COMMENT 'llave foranea de la tabla sorteo',
  `nombre_equipo` varchar(25) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `sorteo_equipo_jugador`
--

CREATE TABLE `sorteo_equipo_jugador` (
  `id` bigint NOT NULL,
  `equipo_id` bigint NOT NULL COMMENT 'llave foránea de la tabla sorteo_equipos',
  `jugador_id` bigint UNSIGNED NOT NULL COMMENT 'llave foránea de la tabla personas',
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `sorteo_jugadores`
--

CREATE TABLE `sorteo_jugadores` (
  `id` bigint NOT NULL,
  `sorteo_id` bigint NOT NULL COMMENT 'llave foranea de la tabla sorteos',
  `jugador_id` bigint UNSIGNED NOT NULL COMMENT 'llave foranea de la tabla personas',
  `clasificacion` int DEFAULT NULL COMMENT 'clasificacion de 1 a 5',
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `torneo`
--

CREATE TABLE `torneo` (
  `id` bigint NOT NULL,
  `nombre` varchar(40) NOT NULL COMMENT 'nombre del campeonato',
  `ciudad` varchar(100) NOT NULL COMMENT 'ciudad del torneo',
  `año` year NOT NULL COMMENT 'año del campeonato',
  `numero` varchar(20) NOT NULL COMMENT 'numero del campeonato',
  `status` tinyint(1) NOT NULL COMMENT '1 activo 0 inactivo',
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `torneo_jugadores`
--

CREATE TABLE `torneo_jugadores` (
  `id` bigint NOT NULL,
  `torneo_id` bigint NOT NULL,
  `jugador_id` bigint UNSIGNED NOT NULL COMMENT 'fk de la tabla personas',
  `status` tinytext NOT NULL COMMENT '1 activo 0 inactivo',
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `transacciones_pago`
--

CREATE TABLE `transacciones_pago` (
  `id` bigint UNSIGNED NOT NULL,
  `referencia` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Referencia única de transacción',
  `per_plan_id` bigint UNSIGNED DEFAULT NULL COMMENT 'Relación con el plan comprado',
  `pasarela_id` bigint UNSIGNED NOT NULL COMMENT 'Pasarela utilizada',
  `persona_id` bigint UNSIGNED DEFAULT NULL COMMENT 'Persona que paga (NULL si aún no existe)',
  `monto` decimal(10,2) NOT NULL COMMENT 'Monto de la transacción',
  `moneda` varchar(3) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'COP',
  `estado` enum('pendiente','aprobado','rechazado','cancelado','reembolsado','error') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pendiente',
  `tipo_transaccion` enum('compra','autorizacion','reembolso','anulacion') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'compra',
  `metodo_pago` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Tarjeta, PSE, efectivo, etc',
  `request_data` json DEFAULT NULL COMMENT 'Datos enviados a la pasarela',
  `response_data` json DEFAULT NULL COMMENT 'Respuesta de la pasarela',
  `referencia_externa` varchar(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'ID de transacción de la pasarela',
  `fecha_aprobacion` timestamp NULL DEFAULT NULL,
  `ip_address` varchar(45) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `orden_id` bigint UNSIGNED DEFAULT NULL,
  `suscripcion_id` bigint UNSIGNED DEFAULT NULL,
  `suscripcion_cobro_id` bigint UNSIGNED DEFAULT NULL,
  `token_id` bigint UNSIGNED DEFAULT NULL,
  `operacion` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'sesion_pago' COMMENT 'sesion_pago, sesion_token, collect, invalidate, reverse',
  `request_id` bigint UNSIGNED DEFAULT NULL COMMENT 'requestId de la pasarela',
  `internal_reference` bigint UNSIGNED DEFAULT NULL COMMENT 'internalReference de la transacción',
  `intento` tinyint UNSIGNED NOT NULL DEFAULT '1',
  `autorizacion` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `franquicia` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `banco` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ultimos_digitos` varchar(4) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `estado_pasarela` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `razon` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `mensaje` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `users`
--

CREATE TABLE `users` (
  `id` bigint UNSIGNED NOT NULL,
  `persona_id` bigint UNSIGNED NOT NULL,
  `name` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `email` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `email_verified_at` timestamp NULL DEFAULT NULL,
  `password` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `two_factor_secret` text COLLATE utf8mb4_unicode_ci,
  `two_factor_recovery_codes` text COLLATE utf8mb4_unicode_ci,
  `remember_token` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `current_team_id` bigint UNSIGNED DEFAULT NULL,
  `profile_photo_path` varchar(2048) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `estado` tinyint(1) NOT NULL,
  `rol` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Índices para tablas volcadas
--

--
-- Indices de la tabla `ciudades`
--
ALTER TABLE `ciudades`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `codigo` (`codigo`);

--
-- Indices de la tabla `congelacion_planes`
--
ALTER TABLE `congelacion_planes`
  ADD PRIMARY KEY (`id`),
  ADD KEY `fk_cong_per` (`persona_id`),
  ADD KEY `fk_cong_user` (`user_id`);

--
-- Indices de la tabla `empresa`
--
ALTER TABLE `empresa`
  ADD PRIMARY KEY (`id`);

--
-- Indices de la tabla `factura`
--
ALTER TABLE `factura`
  ADD PRIMARY KEY (`id`),
  ADD KEY `factura_per_plan_id_index` (`per_plan_id`);

--
-- Indices de la tabla `failed_jobs`
--
ALTER TABLE `failed_jobs`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `failed_jobs_uuid_unique` (`uuid`);

--
-- Indices de la tabla `ingreso`
--
ALTER TABLE `ingreso`
  ADD PRIMARY KEY (`id`),
  ADD KEY `ingreso_per_plan_id_index` (`per_plan_id`),
  ADD KEY `ingreso_user` (`user_id`);

--
-- Indices de la tabla `medida_detalles`
--
ALTER TABLE `medida_detalles`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_sesion_persona` (`medida_sesion_id`,`persona_id`),
  ADD KEY `idx_sesion` (`medida_sesion_id`),
  ADD KEY `idx_completado` (`completado`),
  ADD KEY `fk_detalle_persona` (`persona_id`);

--
-- Indices de la tabla `medida_sesiones`
--
ALTER TABLE `medida_sesiones`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_user_sede_fecha` (`user_id`,`sede_id`,`fecha`),
  ADD KEY `fk_sesion_sede` (`sede_id`);

--
-- Indices de la tabla `migrations`
--
ALTER TABLE `migrations`
  ADD PRIMARY KEY (`id`);

--
-- Indices de la tabla `pasarelas_pago`
--
ALTER TABLE `pasarelas_pago`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `codigo` (`codigo`);

--
-- Indices de la tabla `password_resets`
--
ALTER TABLE `password_resets`
  ADD KEY `password_resets_email_index` (`email`);

--
-- Indices de la tabla `personal_access_tokens`
--
ALTER TABLE `personal_access_tokens`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `personal_access_tokens_token_unique` (`token`),
  ADD KEY `personal_access_tokens_tokenable_type_tokenable_id_index` (`tokenable_type`,`tokenable_id`);

--
-- Indices de la tabla `personas`
--
ALTER TABLE `personas`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `personas_documento_unique` (`documento`);

--
-- Indices de la tabla `per_planes`
--
ALTER TABLE `per_planes`
  ADD PRIMARY KEY (`id`),
  ADD KEY `per_planes_plan_id_index` (`plan_id`),
  ADD KEY `per_planes_persona_id_index` (`persona_id`),
  ADD KEY `per_planes_sede_id_index` (`sede_id`),
  ADD KEY `per_planes_suscripcion_id_index` (`suscripcion_id`),
  ADD KEY `per_planes_orden_id_index` (`orden_id`);

--
-- Indices de la tabla `planes`
--
ALTER TABLE `planes`
  ADD PRIMARY KEY (`id`),
  ADD KEY `planes_sede_id_foreign` (`sede_id`),
  ADD KEY `fk_planes_ciudad` (`ciudad_id`),
  ADD KEY `idx_visible_web` (`visible_web`,`ciudad_id`);

--
-- Indices de la tabla `planes_detalles`
--
ALTER TABLE `planes_detalles`
  ADD PRIMARY KEY (`id`),
  ADD KEY `fk_planes_detalles_plan` (`plan_id`);

--
-- Indices de la tabla `sedes`
--
ALTER TABLE `sedes`
  ADD PRIMARY KEY (`id`),
  ADD KEY `fk_sedes_ciudad` (`ciudad_id`),
  ADD KEY `fk_sedes_user` (`user_id`),
  ADD KEY `idx_sedes_user_id` (`user_id`);

--
-- Indices de la tabla `sede_user`
--
ALTER TABLE `sede_user`
  ADD PRIMARY KEY (`id`),
  ADD KEY `fk_sede_id` (`sede_id`),
  ADD KEY `fk_user_id` (`user_id`);

--
-- Indices de la tabla `sessions`
--
ALTER TABLE `sessions`
  ADD PRIMARY KEY (`id`),
  ADD KEY `sessions_user_id_index` (`user_id`),
  ADD KEY `sessions_last_activity_index` (`last_activity`);

--
-- Indices de la tabla `sorteo`
--
ALTER TABLE `sorteo`
  ADD PRIMARY KEY (`id`),
  ADD KEY `fk_sorteo_sede` (`sede_id`);

--
-- Indices de la tabla `sorteo_equipos`
--
ALTER TABLE `sorteo_equipos`
  ADD PRIMARY KEY (`id`),
  ADD KEY `fk_sorteo_equipos` (`sorteo_id`);

--
-- Indices de la tabla `sorteo_equipo_jugador`
--
ALTER TABLE `sorteo_equipo_jugador`
  ADD PRIMARY KEY (`id`),
  ADD KEY `fk_jugador_equipo` (`equipo_id`),
  ADD KEY `fk_equipo_jugador` (`jugador_id`);

--
-- Indices de la tabla `sorteo_jugadores`
--
ALTER TABLE `sorteo_jugadores`
  ADD PRIMARY KEY (`id`),
  ADD KEY `fk_personas_jugador` (`jugador_id`),
  ADD KEY `fk_sorteo_jugador` (`sorteo_id`);

--
-- Indices de la tabla `torneo`
--
ALTER TABLE `torneo`
  ADD PRIMARY KEY (`id`);

--
-- Indices de la tabla `torneo_jugadores`
--
ALTER TABLE `torneo_jugadores`
  ADD PRIMARY KEY (`id`),
  ADD KEY `fk_jugador_torneo` (`torneo_id`),
  ADD KEY `fk_torneo_jugadores` (`jugador_id`);

--
-- Indices de la tabla `transacciones_pago`
--
ALTER TABLE `transacciones_pago`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `referencia` (`referencia`),
  ADD KEY `fk_transacciones_per_plan` (`per_plan_id`),
  ADD KEY `fk_transacciones_pasarela` (`pasarela_id`),
  ADD KEY `fk_transacciones_persona` (`persona_id`),
  ADD KEY `idx_estado_fecha` (`estado`,`created_at`),
  ADD KEY `transacciones_pago_orden_id_index` (`orden_id`),
  ADD KEY `transacciones_pago_suscripcion_id_index` (`suscripcion_id`),
  ADD KEY `transacciones_pago_suscripcion_cobro_id_index` (`suscripcion_cobro_id`),
  ADD KEY `transacciones_pago_request_id_index` (`request_id`);

--
-- Indices de la tabla `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `users_email_unique` (`email`),
  ADD KEY `users_persona_id_index` (`persona_id`);

--
-- AUTO_INCREMENT de las tablas volcadas
--

--
-- AUTO_INCREMENT de la tabla `ciudades`
--
ALTER TABLE `ciudades`
  MODIFY `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `congelacion_planes`
--
ALTER TABLE `congelacion_planes`
  MODIFY `id` bigint NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `empresa`
--
ALTER TABLE `empresa`
  MODIFY `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `factura`
--
ALTER TABLE `factura`
  MODIFY `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `failed_jobs`
--
ALTER TABLE `failed_jobs`
  MODIFY `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `ingreso`
--
ALTER TABLE `ingreso`
  MODIFY `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `medida_detalles`
--
ALTER TABLE `medida_detalles`
  MODIFY `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `medida_sesiones`
--
ALTER TABLE `medida_sesiones`
  MODIFY `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `migrations`
--
ALTER TABLE `migrations`
  MODIFY `id` int UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `pasarelas_pago`
--
ALTER TABLE `pasarelas_pago`
  MODIFY `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `personal_access_tokens`
--
ALTER TABLE `personal_access_tokens`
  MODIFY `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `personas`
--
ALTER TABLE `personas`
  MODIFY `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `per_planes`
--
ALTER TABLE `per_planes`
  MODIFY `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `planes`
--
ALTER TABLE `planes`
  MODIFY `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `planes_detalles`
--
ALTER TABLE `planes_detalles`
  MODIFY `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `sedes`
--
ALTER TABLE `sedes`
  MODIFY `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `sede_user`
--
ALTER TABLE `sede_user`
  MODIFY `id` bigint NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `sorteo`
--
ALTER TABLE `sorteo`
  MODIFY `id` bigint NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `sorteo_equipos`
--
ALTER TABLE `sorteo_equipos`
  MODIFY `id` bigint NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `sorteo_equipo_jugador`
--
ALTER TABLE `sorteo_equipo_jugador`
  MODIFY `id` bigint NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `sorteo_jugadores`
--
ALTER TABLE `sorteo_jugadores`
  MODIFY `id` bigint NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `torneo`
--
ALTER TABLE `torneo`
  MODIFY `id` bigint NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `torneo_jugadores`
--
ALTER TABLE `torneo_jugadores`
  MODIFY `id` bigint NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `transacciones_pago`
--
ALTER TABLE `transacciones_pago`
  MODIFY `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `users`
--
ALTER TABLE `users`
  MODIFY `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- Restricciones para tablas volcadas
--

--
-- Filtros para la tabla `congelacion_planes`
--
ALTER TABLE `congelacion_planes`
  ADD CONSTRAINT `fk_cong_per` FOREIGN KEY (`persona_id`) REFERENCES `personas` (`id`) ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_cong_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE;

--
-- Filtros para la tabla `factura`
--
ALTER TABLE `factura`
  ADD CONSTRAINT `factura_per_plan_id_foreign` FOREIGN KEY (`per_plan_id`) REFERENCES `per_planes` (`id`);

--
-- Filtros para la tabla `ingreso`
--
ALTER TABLE `ingreso`
  ADD CONSTRAINT `ingreso_per_plan_id_foreign` FOREIGN KEY (`per_plan_id`) REFERENCES `per_planes` (`id`),
  ADD CONSTRAINT `ingreso_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);

--
-- Filtros para la tabla `medida_detalles`
--
ALTER TABLE `medida_detalles`
  ADD CONSTRAINT `fk_detalle_persona` FOREIGN KEY (`persona_id`) REFERENCES `personas` (`id`) ON DELETE RESTRICT,
  ADD CONSTRAINT `fk_detalle_sesion` FOREIGN KEY (`medida_sesion_id`) REFERENCES `medida_sesiones` (`id`) ON DELETE CASCADE;

--
-- Filtros para la tabla `medida_sesiones`
--
ALTER TABLE `medida_sesiones`
  ADD CONSTRAINT `fk_sesion_sede` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`id`) ON DELETE RESTRICT,
  ADD CONSTRAINT `fk_sesion_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT;

--
-- Filtros para la tabla `per_planes`
--
ALTER TABLE `per_planes`
  ADD CONSTRAINT `per_planes_persona_id_foreign` FOREIGN KEY (`persona_id`) REFERENCES `personas` (`id`),
  ADD CONSTRAINT `per_planes_plan_id_foreign` FOREIGN KEY (`plan_id`) REFERENCES `planes` (`id`),
  ADD CONSTRAINT `per_planes_sede_id_foreign` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`id`) ON DELETE SET NULL ON UPDATE CASCADE;

--
-- Filtros para la tabla `planes`
--
ALTER TABLE `planes`
  ADD CONSTRAINT `fk_planes_ciudad` FOREIGN KEY (`ciudad_id`) REFERENCES `ciudades` (`id`),
  ADD CONSTRAINT `planes_sede_id_foreign` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`id`);

--
-- Filtros para la tabla `planes_detalles`
--
ALTER TABLE `planes_detalles`
  ADD CONSTRAINT `fk_planes_detalles_plan` FOREIGN KEY (`plan_id`) REFERENCES `planes` (`id`) ON DELETE CASCADE;

--
-- Filtros para la tabla `sedes`
--
ALTER TABLE `sedes`
  ADD CONSTRAINT `fk_sedes_ciudad` FOREIGN KEY (`ciudad_id`) REFERENCES `ciudades` (`id`),
  ADD CONSTRAINT `fk_sedes_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Filtros para la tabla `sede_user`
--
ALTER TABLE `sede_user`
  ADD CONSTRAINT `fk_sede_id` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`id`) ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_user_id` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE;

--
-- Filtros para la tabla `sorteo`
--
ALTER TABLE `sorteo`
  ADD CONSTRAINT `fk_sorteo_sede` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT;

--
-- Filtros para la tabla `sorteo_equipos`
--
ALTER TABLE `sorteo_equipos`
  ADD CONSTRAINT `fk_sorteo_equipos` FOREIGN KEY (`sorteo_id`) REFERENCES `sorteo` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Filtros para la tabla `sorteo_equipo_jugador`
--
ALTER TABLE `sorteo_equipo_jugador`
  ADD CONSTRAINT `fk_equipo_jugador` FOREIGN KEY (`jugador_id`) REFERENCES `personas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_jugador_equipo` FOREIGN KEY (`equipo_id`) REFERENCES `sorteo_equipos` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Filtros para la tabla `sorteo_jugadores`
--
ALTER TABLE `sorteo_jugadores`
  ADD CONSTRAINT `fk_personas_jugador` FOREIGN KEY (`jugador_id`) REFERENCES `personas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_sorteo_jugador` FOREIGN KEY (`sorteo_id`) REFERENCES `sorteo` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Filtros para la tabla `torneo_jugadores`
--
ALTER TABLE `torneo_jugadores`
  ADD CONSTRAINT `fk_jugador_torneo` FOREIGN KEY (`torneo_id`) REFERENCES `torneo` (`id`) ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_torneo_jugadores` FOREIGN KEY (`jugador_id`) REFERENCES `personas` (`id`) ON UPDATE CASCADE;

--
-- Filtros para la tabla `transacciones_pago`
--
ALTER TABLE `transacciones_pago`
  ADD CONSTRAINT `fk_transacciones_pasarela` FOREIGN KEY (`pasarela_id`) REFERENCES `pasarelas_pago` (`id`),
  ADD CONSTRAINT `fk_transacciones_per_plan` FOREIGN KEY (`per_plan_id`) REFERENCES `per_planes` (`id`);

--
-- Filtros para la tabla `users`
--
ALTER TABLE `users`
  ADD CONSTRAINT `users_persona_id_foreign` FOREIGN KEY (`persona_id`) REFERENCES `personas` (`id`);
--
-- ============================================================================
-- Pasarela de pagos PlacetoPay (2026-12-09)
-- Tablas: plan_tarifas, tokens_pago, ordenes_pago, suscripciones,
--         suscripcion_cobros, seguros, webhooks_pasarela, pagos_auditoria
-- ============================================================================
--

SET FOREIGN_KEY_CHECKS = 0;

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
  `monto_original` int unsigned DEFAULT NULL COMMENT 'Valor antes del descuento aplicado desde el panel. NULL = sin descuento',
  `descuento_motivo` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `descuento_por` bigint unsigned DEFAULT NULL,
  `descuento_at` datetime DEFAULT NULL,
  `fecha_programada` date NOT NULL,
  `estado` enum('programado','en_proceso','aprobado','fallido','cancelado') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'programado',
  `intentos` tinyint unsigned NOT NULL DEFAULT '0',
  `proximo_intento` date DEFAULT NULL,
  `ultimo_intento_at` datetime DEFAULT NULL,
  `per_plan_id` bigint unsigned DEFAULT NULL,
  `transaccion_id` bigint unsigned DEFAULT NULL COMMENT 'Transacción aprobada',
  `aprobado_at` datetime DEFAULT NULL,
  `medio_pago` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Cómo se pagó: tarjeta (pasarela), efectivo, transferencia, datafono, otro. NULL = sin pagar',
  `pago_referencia` varchar(60) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Número de recibo o comprobante del pago recibido en sede',
  `pago_observacion` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `pago_registrado_por` bigint unsigned DEFAULT NULL,
  `mensaje` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cobro_suscripcion_concepto_ciclo` (`suscripcion_id`,`concepto`,`numero_ciclo`),
  KEY `suscripcion_cobros_per_plan_id_foreign` (`per_plan_id`),
  KEY `suscripcion_cobros_fecha_programada_index` (`fecha_programada`),
  KEY `suscripcion_cobros_estado_index` (`estado`),
  KEY `suscripcion_cobros_proximo_intento_index` (`proximo_intento`),
  KEY `suscripcion_cobros_descuento_por_foreign` (`descuento_por`),
  KEY `suscripcion_cobros_pago_registrado_por_foreign` (`pago_registrado_por`),
  CONSTRAINT `suscripcion_cobros_descuento_por_foreign` FOREIGN KEY (`descuento_por`) REFERENCES `users` (`id`),
  CONSTRAINT `suscripcion_cobros_pago_registrado_por_foreign` FOREIGN KEY (`pago_registrado_por`) REFERENCES `users` (`id`),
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

SET FOREIGN_KEY_CHECKS = 1;

--
-- Migraciones de Laravel ya contenidas en este esquema (así `php artisan migrate`
-- no intenta crear de nuevo lo que este archivo ya trae)
--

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
  UNION ALL SELECT '2026_12_21_000001_add_descuento_y_pago_manual_to_suscripcion_cobros' AS migration
) m
WHERE NOT EXISTS (SELECT 1 FROM (SELECT `migration` FROM `migrations`) x WHERE x.migration = m.migration);
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
