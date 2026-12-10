-- ESQUEMA BASE CONGELADO (copia de vitalfut.sql al 2026-12-09, antes de la pasarela de pagos).
-- Laravel lo carga con `php artisan migrate` solo cuando la BD esta vacia (instalacion nueva o BD de pruebas)
-- y despues aplica las migraciones posteriores. NO editar: los cambios nuevos van en migraciones + vitalfut.sql.
-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Servidor: localhost:3306
-- Tiempo de generación: 07-12-2026 a las 00:24:37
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

DROP TABLE IF EXISTS `migrations`;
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
  `updated_at` timestamp NULL DEFAULT NULL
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
  `tipo_plan` enum('suscripcion','prepago') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'prepago' COMMENT 'Tipo: suscripcion (12 meses/365 días) o prepago (pago anticipado)'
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
  `persona_id` bigint UNSIGNED NOT NULL COMMENT 'Usuario que realiza el pago',
  `monto` decimal(10,2) NOT NULL COMMENT 'Monto de la transacción',
  `moneda` varchar(3) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'COP',
  `estado` enum('pendiente','aprobado','rechazado','cancelado','reembolsado') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pendiente',
  `tipo_transaccion` enum('compra','autorizacion','reembolso','anulacion') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'compra',
  `metodo_pago` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Tarjeta, PSE, efectivo, etc',
  `request_data` json DEFAULT NULL COMMENT 'Datos enviados a la pasarela',
  `response_data` json DEFAULT NULL COMMENT 'Respuesta de la pasarela',
  `referencia_externa` varchar(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'ID de transacción de la pasarela',
  `fecha_aprobacion` timestamp NULL DEFAULT NULL,
  `ip_address` varchar(45) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL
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
  ADD KEY `per_planes_sede_id_index` (`sede_id`);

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
  ADD KEY `idx_estado_fecha` (`estado`,`created_at`);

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
-- Migraciones ya contenidas en este esquema base
--
INSERT INTO `migrations` (`migration`, `batch`) VALUES
('2014_10_12_000000_create_users_table', 1),
('2014_10_12_100000_create_password_resets_table', 1),
('2014_10_12_200000_add_two_factor_columns_to_users_table', 1),
('2019_08_19_000000_create_failed_jobs_table', 1),
('2019_12_14_000001_create_personal_access_tokens_table', 1),
('2022_01_05_022810_create_personas_table', 1),
('2022_01_05_022909_create_sedes_table', 1),
('2022_01_05_023052_create_plans_table', 1),
('2022_01_05_023213_create_empresas_table', 1),
('2022_01_06_232716_create_sessions_table', 1),
('2022_02_01_025216_create_per_planes_table', 1),
('2022_02_01_025733_create_factura_table', 1),
('2022_02_01_025755_create_ingreso__table', 1),
('2026_04_13_000000_add_test_resistencia_to_medida_detalles', 1);
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
