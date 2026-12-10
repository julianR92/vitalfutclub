# PLR – Planteamiento de Requerimientos Técnicos
## Proyecto: **Vitalfut Comunidad** – App móvil multiplataforma + Panel web administrativo

| Campo | Valor |
|---|---|
| Versión | 1.0 (borrador para revisión de costos) |
| Fecha | 2026-11-04 |
| Sistema base analizado | Vitalfut Core (Laravel 8, MySQL, Jetstream/Livewire 2, Sanctum) |
| Audiencia | Comité de costos, arquitectura, proveedor de desarrollo |
| Estado | Pendiente de validación con el negocio (ver sección 16) |

---

## Índice

1. Resumen ejecutivo
2. Objetivos y alcance
3. Análisis del sistema actual (Vitalfut Core)
4. Tipos de usuario y modelo de vinculación
5. Arquitectura propuesta
6. Estrategia de datos (relacional + no relacional)
7. Modelo de datos
8. Requerimientos funcionales – App móvil
9. Requerimientos funcionales – Panel web administrativo
10. Reglas de negocio
11. Integraciones externas
12. Procesos automáticos (jobs y schedulers)
13. Requerimientos no funcionales, seguridad y cumplimiento legal
14. Inventario de pantallas y endpoints
15. Fases de entrega y estimación de esfuerzo
16. Costos recurrentes, riesgos, supuestos y preguntas abiertas
17. Matriz de trazabilidad

---

## 1. Resumen ejecutivo

Se propone construir **Vitalfut Comunidad**, una plataforma compuesta por:

1. **App móvil** (Android e iOS, un solo código base) abierta a cualquier persona, que crea una comunidad de "vitalfutboleros": perfil de jugador, descubrimiento de otros jugadores, eventos (partidos y torneos) con inscripción, billetera virtual en pesos colombianos, acreditación por QR, calificaciones y notificaciones.
2. **Panel web administrativo** para gestionar usuarios, ciudades, escenarios, eventos, finanzas de eventos, estadísticas de uso, moderación y control de ingreso.
3. **Backend API** nuevo, desacoplado del core actual, que se integra con Vitalfut Core para validar si un usuario pertenece a la "familia Vitalfut" (plan activo) y traer su información (planes, medidas, sede).

La app distingue dos poblaciones: **usuarios externos** y **usuarios Vitalfut** (persona registrada en el core). Dentro de los Vitalfut, solo quienes tienen **plan vigente** reciben beneficios: descuento en eventos (10 % por defecto), perfil de negocio/profesión, aparición en el directorio y visualización de sus planes y medidas.

Decisiones de arquitectura recomendadas (detalle en sección 5):

| Componente | Recomendación | Alternativa |
|---|---|---|
| App móvil | Flutter | React Native (Expo) |
| Backend API | Laravel 11/12 + PHP 8.3, servicio nuevo | Módulo dentro del core (requiere upgrade previo) |
| Panel admin | Laravel + Filament (panel admin) | SPA Vue 3 / React |
| BD transaccional | MySQL 8 (nueva BD `comunidad`) | PostgreSQL 15 |
| BD no relacional | MongoDB Atlas (feed, notificaciones, analítica, auditoría) | Firestore |
| Cache / presencia / colas | Redis | — |
| Push | Firebase Cloud Messaging (FCM, cubre Android e iOS/APNs) | OneSignal |
| Pagos PSE / tarjeta | Pasarela colombiana con checkout alojado (Wompi, PayU, ePayco o PlacetoPay) | — |

Esfuerzo total estimado: **1.900 – 2.700 horas** (6 a 8 meses calendario con un equipo de 5-6 personas). Desglose en la sección 15.

---

## 2. Objetivos y alcance

### 2.1 Objetivos de negocio

- Crear una comunidad digital alrededor de la marca Vitalfut que atraiga público externo y fidelice a los clientes con plan activo.
- Monetizar eventos (partidos de pago) con cobro anticipado vía billetera.
- Dar visibilidad comercial a los miembros Vitalfut (perfil de negocio/profesión y directorio).
- Obtener datos de uso (quién entra, cuándo, qué consume) para decisiones comerciales.

### 2.2 Alcance incluido

| Subsistema | Incluido |
|---|---|
| App móvil (usuario final) | Registro, perfil de jugador, ubicación, perfil de negocio, info Vitalfut, feed de jugadores, billetera, eventos e inscripciones, QR de acreditación, directorio, calificaciones y comentarios, notificaciones, eliminación/desactivación de cuenta, reporte/bloqueo de usuarios |
| Panel web admin | CRUD usuarios, ciudades/departamentos, escenarios, eventos, gestión de inscripciones y reembolsos, estadísticas, comentarios/calificaciones, calificación admin de jugadores, márgenes de eventos, usuarios en línea, control de ingreso (escáner QR), trofeos, términos y condiciones, auditoría |
| Backend | API REST para app y admin, integración con Vitalfut Core, jobs automáticos, pasarela de pagos, push |
| Vitalfut Core | Ajustes menores: nuevos endpoints internos, token máquina-a-máquina, webhook/sync de planes |

### 2.3 Fuera de alcance (esta versión)

- Retiro de dinero de la billetera a cuentas bancarias (ver riesgo legal en 16.2).
- Creación de eventos por usuarios finales (solo administradores).
- Chat entre usuarios.
- Venta de planes Vitalfut desde la app (solo visualización). Puede ser fase posterior.
- Gestión de torneos con fixture/resultados dentro de la app (los torneos se promocionan y se inscriben; la operación del torneo sigue en el core o fuera de la app).
- Versión web de la app de usuario (solo móvil).

---

## 3. Análisis del sistema actual (Vitalfut Core)

### 3.1 Stack

| Aspecto | Estado actual | Observación para el proyecto |
|---|---|---|
| Framework | Laravel 8.75, PHP ^7.3 / ^8.0 | Ambas versiones fuera de soporte. No conviene construir la comunidad encima sin upgrade. |
| UI | Jetstream + Livewire 2 + Tailwind | Panel admin interno para staff (admin, profesor, recepción) y clientes web. |
| Auth | Sanctum (sesión web y tokens API) | Existe `POST /api/login` que recibe la clave en base64: **no reutilizar** para la app. |
| BD | MySQL | Sin migraciones completas en el repo (varias tablas creadas fuera de migraciones). |
| Colas / broadcast | `QUEUE_CONNECTION=sync`, `BROADCAST_DRIVER=log` | El core no tiene workers; el nuevo backend sí necesitará Redis + workers. |
| Correo | SMTP con plantilla `Notificaciones` | Reutilizable como referencia de marca. |
| PDF / QR | dompdf + simple-qrcode | El QR actual codifica `{documento, numero_factura}` en JSON sin firma. |
| Scheduler | `control:diario` a las 07:00 America/Bogota | Desactiva planes vencidos o sin clases, envía correos de vencimiento y cumpleaños. |

### 3.2 Entidades del core relevantes para la app

| Tabla / Modelo | Campos clave | Uso en la comunidad |
|---|---|---|
| `personas` | `documento` (único), `tipo_doc`, nombres, apellidos, `fecha_nacimiento`, teléfono, correo, dirección | **Llave de vinculación**: la app busca por `documento` para saber si la persona existe en Vitalfut. |
| `users` | `rol` (admin, profesor, recepcion, cliente), `persona_id`, `estado` | Son cuentas del core (staff y clientes web). **No se reutilizan** como cuentas de la app. |
| `per_planes` | `persona_id`, `plan_id`, `sede_id`, `fecha_inicio`, `fecha_fin`, `numero_clase`, `estado` | Plan vigente = `estado = 1` **y** `fecha_fin >= hoy`. Define el beneficio "familia Vitalfut activa". |
| `planes` + `planes_detalles` | nombre, clases, días, valor, descuento, `visible_web`, `ciudad_id`, `sede_id`, detalles/beneficios | Mostrar al usuario "mis planes" y catálogo. |
| `ingreso` | `per_plan_id`, `fecha_ingreso` | Clases consumidas; se muestra como "asistencias" en la app. |
| `sedes` | nombre, dirección, teléfono, `ciudad_id`, profesor (`user_id`) | Las sedes son escenarios candidatos para eventos. |
| `ciudades` | nombre, código, estado | No existe tabla de departamentos; la app necesita departamento + ciudad (DANE). |
| `medida_sesiones` + `medida_detalles` | altura, peso, IMC, % grasa, % músculo, grasa visceral, metabolismo basal, sentadillas, abdominales, flexiones, elasticidad, test de resistencia | Se expone en modo lectura al usuario Vitalfut ("mis medidas"). |
| `congelacion_planes` | persona, tipo, fechas, días | Afecta vigencia; el estado final ya queda reflejado en `per_planes`. |
| `torneo`, `sorteo*` | torneos internos y sorteos de equipos | Lógica interna del core; la comunidad maneja sus propios "eventos". |
| `pasarelas_pago`, `transacciones_pago` | configuración JSON, referencias, estados | Existen tablas pero **no hay integración implementada** con ninguna pasarela. |

### 3.3 API existente reutilizable (requiere token Sanctum)

| Endpoint | Uso propuesto |
|---|---|
| `GET /api/cliente/{documento}` | Buscar persona por documento al registrarse o sincronizar. |
| `POST /api/verify-plan` | Validar plan activo en un rango de fechas. |
| `GET /api/planes/visibles`, `GET /api/ciudades/{id}/planes` | Catálogo de planes a mostrar en la app. |
| `GET /api/ciudades` (público) | Ciudades del core (se mapearán a las ciudades DANE de la app). |

Faltantes en el core (a construir, ~40-80 h): endpoint de planes históricos y vigentes por documento, endpoint de medidas por documento, endpoint de sedes, token máquina-a-máquina con alcance limitado, y un webhook o job de sincronización de cambios de estado de plan.

---

## 4. Tipos de usuario y modelo de vinculación

### 4.1 Usuarios de la app móvil

| Tipo (`tipo_vinculo`) | Definición | Beneficios |
|---|---|---|
| `externo` | Persona que no existe en `personas` del core (o no quiso vincular documento). | Perfil de jugador, feed, eventos (precio lleno), billetera, calificaciones. |
| `vital_inactivo` | Existe en el core pero **no** tiene plan vigente. | Igual que externo + se le muestra historial de planes y medidas, y CTA para renovar. |
| `vital_activo` | Existe en el core y tiene al menos un `per_planes` vigente. | Descuento en eventos (10 % o el que defina el admin), perfil de negocio/profesión, aparece en el directorio, insignia "Familia Vitalfut" en el feed, planes y medidas completos. |

El estado se recalcula: (a) al registrarse, (b) en cada login (con cache de 1 h), (c) por job diario a las 07:30 después del `control:diario` del core, (d) opcionalmente por webhook del core cuando se crea/desactiva un plan.

### 4.2 Verificación de identidad al vincular documento

Riesgo: un externo digita el documento de un cliente real para obtener descuentos. Mitigación propuesta (elegir una, ver 16.3):

- **Opción A (recomendada):** al coincidir el documento, enviar un código OTP al correo o teléfono registrado en el core; sólo se vincula si el código es válido.
- **Opción B:** exigir coincidencia de fecha de nacimiento + aprobación manual del admin.

### 4.3 Usuarios del panel web

| Rol | Permisos |
|---|---|
| `superadmin` | Todo + configuración global (porcentaje de descuento, términos, pasarela). |
| `admin` | Usuarios, eventos, escenarios, finanzas, estadísticas, moderación. |
| `operador` | Crear/editar eventos, gestionar inscripciones, ver comentarios. |
| `staff_ingreso` | Solo escáner de control de ingreso y lista de inscritos del evento. |

---

## 5. Arquitectura propuesta

### 5.1 Diagrama lógico

```
┌──────────────────────┐        ┌──────────────────────┐
│  App móvil (Flutter) │        │ Panel admin (Filament)│
│  Android / iOS       │        │ Web                   │
└──────────┬───────────┘        └──────────┬───────────┘
           │ HTTPS / JSON (REST)            │ HTTPS (sesión)
           ▼                                ▼
┌────────────────────────────────────────────────────────┐
│          Backend "Vitalfut Comunidad" (Laravel 11/12)   │
│  API REST · Auth · Reglas de negocio · Jobs · Webhooks  │
├───────────────┬───────────────┬────────────────────────┤
│ MySQL 8       │ MongoDB Atlas │ Redis                   │
│ transaccional │ feed, notif., │ cache, presencia,       │
│ (billetera,   │ analítica,    │ colas, locks, rate-limit│
│ eventos, etc.)│ auditoría     │ websockets (Reverb)     │
└───────┬───────┴───────────────┴────────────────────────┘
        │ API interna (token M2M)        ▲ webhooks
        ▼                                │
┌──────────────────────┐   ┌─────────────┴─────────────┐
│  Vitalfut Core       │   │ Pasarela de pagos (PSE /   │
│  (Laravel 8, MySQL)  │   │ tarjeta) · FCM · S3 · SMTP │
└──────────────────────┘   └───────────────────────────┘
```

### 5.2 Decisiones y justificación

**Backend nuevo y separado del core (recomendado).**
- El core está en Laravel 8 / PHP 7.3-8.0 (sin soporte). Construir encima obliga a un upgrade previo y mezcla la operación del gimnasio con una app pública de alto tráfico.
- Un servicio independiente aísla riesgos (una caída de la comunidad no afecta recepción/ingreso del gimnasio), permite escalar por separado y tener su propia BD.
- La integración se hace por la API interna existente, ampliada con 3-4 endpoints y un token máquina-a-máquina (M2M).
- Alternativa: módulo dentro del core tras upgrade a Laravel 11 (ahorra ~80-120 h de infraestructura, pero suma ~120-200 h de upgrade y pruebas de regresión del core). No recomendada.

**App móvil en Flutter.**
- Un código base para Android e iOS con rendimiento nativo y control total de UI (requisito 20: "rápida y bonita").
- Ecosistema maduro para FCM, pagos vía webview/deep links, cámara/QR, mapas y caché local.
- Alternativa React Native/Expo: válida si el proveedor tiene más experiencia JS; costo similar.

**Panel admin con Laravel + Filament.**
- Filament genera CRUDs, tablas, filtros, formularios y dashboards con mucho menos esfuerzo que una SPA a medida (ahorro estimado 30-40 % en el módulo admin).
- Vive en el mismo backend, comparte modelos y políticas de autorización.
- Alternativa: SPA Vue 3 + API (más flexible visualmente, +150-250 h).

**MySQL 8 como BD transaccional.** Billetera, inscripciones y cupos exigen transacciones ACID, llaves foráneas y bloqueos de fila. Mantener el mismo motor que el core simplifica operación y respaldos.

**MongoDB para datos de alto volumen o esquema flexible.** Detalle en la sección 6.

**Redis** para presencia en línea (requisito admin 8), cache de sesión/estado Vitalfut, colas de jobs, bloqueos distribuidos para cupos y canal de WebSockets (Laravel Reverb) para el panel admin en tiempo real.

**Pagos con checkout alojado por la pasarela.** La app nunca manipula datos de tarjeta (alcance PCI-DSS SAQ-A). PSE redirige al banco; el retorno a la app se hace con deep link y la confirmación real llega por webhook.

### 5.3 Entornos

| Entorno | Propósito |
|---|---|
| `dev` | Desarrollo; pasarela en sandbox; core de pruebas. |
| `staging` | QA, pruebas de aceptación, builds TestFlight / Play Internal Testing. |
| `prod` | Producción; BD gestionadas; respaldos diarios; monitoreo. |

CI/CD: pipelines para backend (tests, migraciones, despliegue), app (build firmado Android/iOS, distribución a tiendas) y admin.

---

## 6. Estrategia de datos (relacional + no relacional)

### 6.1 Criterio de ubicación

| Pregunta | Si la respuesta es sí → |
|---|---|
| ¿Involucra dinero, cupos o integridad referencial fuerte? | MySQL |
| ¿Es alto volumen de escritura, esquema variable o necesita expirar sola (TTL)? | MongoDB |
| ¿Es efímero (segundos/minutos) o necesita lectura sub-milisegundo? | Redis |

### 6.2 Distribución propuesta

| Dato | Motor | Justificación |
|---|---|---|
| Usuarios, perfiles, negocio, ciudades, escenarios, eventos, inscripciones, billetera, movimientos, recargas, calificaciones, trofeos, términos | **MySQL** | ACID, FK, reportes financieros, auditoría contable. |
| `player_cards` (tarjeta desnormalizada de cada jugador para el feed infinito) | **MongoDB** | Un documento por jugador con foto, posición, rating, ciudad, trofeos, última actividad. Evita joins de 5-6 tablas por página de scroll. Se actualiza por eventos de dominio. |
| `notificaciones` (bandeja in-app) | **MongoDB** | Millones de registros pequeños, lectura por usuario, TTL de 180 días. |
| `actividad_usuario` (analítica: aperturas, pantallas, logins, acciones) | **MongoDB** | Escritura masiva, esquema flexible, agregaciones para "quién entra más", TTL 13 meses + colección de agregados diarios. |
| `auditoria_admin` (quién cambió qué) | **MongoDB** | Documentos con diff libre, solo lectura, retención larga. |
| Presencia en línea (`online:{user_id}` con TTL 120 s), cache de estado Vitalfut, locks de cupo, rate limiting, colas | **Redis** | Efímero y de muy alta frecuencia. |
| Fotos de perfil, imágenes de eventos y negocios | **Almacenamiento de objetos (S3 o compatible) + CDN** | Nunca en BD. |

### 6.3 Opción de reducción de costo

Para el MVP es viable arrancar **solo con MySQL + Redis** (notificaciones y analítica en tablas MySQL con particionado por fecha) y migrar a MongoDB cuando la analítica supere ~5-10 millones de eventos. Ahorro: ~60-100 USD/mes y ~60-80 h de desarrollo. Costo diferido: migración posterior (~80-120 h). Se recomienda decidirlo según el volumen esperado de usuarios (pregunta abierta 16.3).

---

## 7. Modelo de datos

### 7.1 MySQL – BD `comunidad`

Notación: `PK` llave primaria, `FK` llave foránea, `U` único. Montos en **enteros COP** (sin decimales). Fechas en UTC, mostradas en America/Bogota.

**Geografía**

| Tabla | Campos principales |
|---|---|
| `departamentos` | id PK, codigo_dane U, nombre |
| `ciudades` | id PK, departamento_id FK, codigo_dane U, nombre, estado, `core_ciudad_id` (mapeo a `ciudades` del core, nullable) |

**Identidad y perfiles**

| Tabla | Campos principales |
|---|---|
| `app_users` | id (UUID) PK, email U, telefono U nullable, password_hash nullable, proveedor (`email`, `google`, `apple`), proveedor_id, nombres, apellidos, tipo_doc, documento (índice), fecha_nacimiento, ciudad_id FK, foto_url, estado (`activo`, `desactivado`, `bloqueado`, `eliminacion_pendiente`, `eliminado`), `tipo_vinculo` (`externo`, `vital_inactivo`, `vital_activo`), `core_persona_id` nullable, `vital_verificado_at`, `vital_sync_at`, terminos_version, terminos_aceptados_at, terminos_ip, last_login_at, deleted_at, timestamps |
| `perfiles_jugador` | user_id PK/FK, apodo, pierna_habil (`derecha`, `izquierda`, `ambas`), posicion_principal, posicion_secundaria, numero_camiseta, altura_cm, nivel_autodeclarado, bio, rating_promedio (cache), rating_total, partidos_jugados, rating_admin (cache) |
| `posiciones` | id, codigo (`ARQ`, `DEF`, `LAT`, `MED`, `VOL`, `EXT`, `DEL`), nombre, orden |
| `trofeos` | id, codigo U, nombre, descripcion, icono_url, tipo (`automatico`, `manual`), regla (JSON, p. ej. `{"partidos_jugados":10}`) |
| `user_trofeos` | id, user_id FK, trofeo_id FK, evento_id FK nullable, otorgado_por (admin) nullable, otorgado_at; U(user_id, trofeo_id) |
| `categorias_negocio` | id, nombre, icono, orden |
| `perfiles_negocio` | user_id PK/FK, nombre_negocio, categoria_id FK, profesion, descripcion, servicios (JSON lista), telefono, whatsapp, direccion, ciudad_id FK, sitio_web, redes (JSON), fotos (JSON), visible, created_at |
| `dispositivos` | id, user_id FK, plataforma, fcm_token U, app_version, modelo, last_seen_at |
| `bloqueos_usuario` | id, bloqueador_id FK, bloqueado_id FK, created_at; U(par) |
| `reportes_usuario` | id, reportante_id, reportado_id, motivo, detalle, estado (`pendiente`, `revisado`, `accion_tomada`), resuelto_por, timestamps |
| `terminos_versiones` | id, version U, url_documento, resumen_cambios, vigente_desde |

**Eventos**

| Tabla | Campos principales |
|---|---|
| `escenarios` | id, nombre, tipo (`sede_vital`, `externo`), `core_sede_id` nullable, direccion, ciudad_id FK, lat, lng, capacidad, fotos (JSON), estado |
| `eventos` | id, tipo (`partido`, `torneo`, `otro`), titulo, descripcion, imagen_url, escenario_id FK, ciudad_id FK, fecha_inicio, fecha_fin, cierre_inscripciones_at, cupo_total, cupo_minimo, cupos_por_posicion (JSON nullable, p. ej. `{"ARQ":2,"DEF":8,"MED":8,"DEL":4}`), precio (COP), es_gratuito, descuento_vital_pct (default 10), costo_evento (COP, para margen), link_externo (torneos), estado (`borrador`, `publicado`, `confirmado`, `cancelado`, `finalizado`), motivo_cancelacion, confirmado_at, cancelado_at, created_by, timestamps |
| `inscripciones` | id, evento_id FK, user_id FK, posicion_id FK nullable, estado (`confirmada`, `cancelada_usuario`, `cancelada_admin`, `cancelada_sistema`, `asistio`, `no_asistio`), precio_lista, descuento_pct, monto_pagado, movimiento_pago_id FK nullable, movimiento_reembolso_id FK nullable, qr_token_hash, check_in_at, check_in_by, cancelada_at, motivo, timestamps; **U(evento_id, user_id)** |
| `lista_espera` (fase 3, opcional) | id, evento_id, user_id, posicion_id, created_at |
| `comentarios_evento` | id, evento_id FK, user_id FK, texto, estado (`visible`, `oculto`), moderado_por, timestamps |
| `calificaciones` | id, evento_id FK, evaluador_id FK, evaluado_id FK, estrellas (1-5), comentario, estado (`visible`, `oculto`), timestamps; **U(evento_id, evaluador_id, evaluado_id)** |
| `calificaciones_admin` | id, user_id FK, admin_id FK, estrellas, comentario, timestamps |

**Billetera (libro mayor inmutable)**

| Tabla | Campos principales |
|---|---|
| `billeteras` | id, user_id U/FK, saldo (COP, cache verificable), estado (`activa`, `bloqueada`), timestamps |
| `movimientos_billetera` | id, billetera_id FK, tipo (`recarga`, `pago_evento`, `reembolso`, `ajuste_credito`, `ajuste_debito`), monto (siempre positivo), signo (+/-), saldo_anterior, saldo_posterior, referencia_tipo (`recarga`, `inscripcion`, `admin`), referencia_id, descripcion, idempotency_key U, created_by, created_at. **Solo inserción**, nunca update/delete. |
| `recargas` | id, user_id FK, pasarela (`wompi`, `payu`, ...), referencia_interna U, referencia_pasarela, metodo (`pse`, `tarjeta`, `nequi`, ...), monto, comision_pasarela (si la informa), estado (`pendiente`, `aprobada`, `rechazada`, `anulada`, `expirada`), payload_solicitud (JSON), payload_respuesta (JSON), aprobada_at, timestamps |
| `webhooks_pasarela` | id, pasarela, evento, referencia, payload (JSON), firma_valida, procesado_at, created_at (para idempotencia y auditoría) |

**Administración**

| Tabla | Campos principales |
|---|---|
| `admin_users` | id, nombre, email U, password_hash, rol, estado, 2FA opcional, timestamps |
| `configuracion` | clave U, valor (JSON): descuento_vital_default, horas_cancelacion_usuario (24), horas_autocancelacion (12), recarga_minima, recarga_maxima_dia, version_terminos_vigente, etc. |

### 7.2 MongoDB – BD `comunidad_nosql`

| Colección | Documento (resumen) | Índices |
|---|---|---|
| `player_cards` | `{ user_id, nombres, apodo, foto_url, ciudad: {id, nombre, departamento}, posicion_principal, pierna_habil, tipo_vinculo, rating_promedio, rating_total, partidos_jugados, trofeos: [...], tiene_negocio, categoria_negocio, last_active_at, estado }` | `{ciudad.id:1, last_active_at:-1}`, `{tipo_vinculo:1}`, `{user_id:1}` único |
| `notificaciones` | `{ user_id, tipo, titulo, cuerpo, data: {evento_id, ...}, leida: false, enviada_push: true, created_at }` | `{user_id:1, created_at:-1}`, TTL 180 días |
| `actividad_usuario` | `{ user_id, accion, pantalla, props: {...}, plataforma, app_version, ts }` | `{user_id:1, ts:-1}`, `{accion:1, ts:-1}`, TTL 395 días |
| `metricas_diarias` | `{ fecha, dau, registros, logins, por_ciudad: {...}, top_usuarios: [...] }` (pre-agregado nocturno) | `{fecha:1}` único |
| `auditoria_admin` | `{ admin_id, accion, entidad, entidad_id, antes: {...}, despues: {...}, ip, ts }` | `{entidad:1, entidad_id:1}`, `{ts:-1}` |

### 7.3 Redis – llaves principales

| Patrón | TTL | Uso |
|---|---|---|
| `online:{user_id}` | 120 s (renovado por heartbeat cada 60 s) | Usuario en línea (admin 8). `SCARD`/`SCAN` para conteo. |
| `vital:{user_id}` | 1 h | Cache del estado de vinculación y resumen de plan. |
| `lock:evento:{id}` | 5 s | Bloqueo al inscribir para no sobrevender cupos (complementa `SELECT ... FOR UPDATE`). |
| `ratelimit:*` | 1 min | Límite de peticiones por IP/usuario. |
| colas `default`, `pagos`, `notificaciones` | — | Jobs. |

---

## 8. Requerimientos funcionales – App móvil

Formato: **ID** · Título · Descripción · Criterios de aceptación (CA) · Notas técnicas (NT) · Fase.

### RF-APP-01 · Registro y autenticación

Registro con correo + contraseña, Google y Apple (Apple exige "Sign in with Apple" si se ofrece otro login social). Verificación de correo o teléfono (OTP). Aceptación obligatoria de términos y política de datos con registro de versión, fecha, hora e IP. Paso opcional de vinculación Vitalfut por documento (RF-APP-02).

- CA1: No se puede completar el registro sin aceptar términos vigentes.
- CA2: Si cambian los términos, en el siguiente login se exige re-aceptación.
- CA3: Login persistente con tokens de acceso (corta vida) + refresh; cierre de sesión por dispositivo.
- CA4: Recuperación de contraseña por correo.
- NT: Sanctum o JWT; contraseñas con bcrypt/argon2; rate limit 5 intentos/min; biometría opcional en el dispositivo.
- Fase 1.

### RF-APP-02 · Vinculación con Vitalfut ("¿eres de la familia?")

El usuario ingresa tipo y número de documento. El backend consulta el core; si existe, precarga nombres, apellidos, fecha de nacimiento, teléfono y correo, y verifica identidad (OTP al contacto registrado en el core, ver 4.2). Se asigna `tipo_vinculo`.

- CA1: Documento inexistente en el core → `externo`, el usuario llena sus datos manualmente.
- CA2: Documento existente + plan vigente → `vital_activo` con insignia visible.
- CA3: Documento existente sin plan vigente → `vital_inactivo` con mensaje "renueva tu plan para activar beneficios".
- CA4: Un documento sólo puede estar vinculado a una cuenta de la app.
- CA5: El estado se re-sincroniza según 4.1; cambios generan notificación ("tu plan venció, perdiste beneficios" / "bienvenido de nuevo").
- NT: Integración M2M con `GET /api/cliente/{documento}` y endpoint nuevo de planes vigentes. Respuestas del core cacheadas 1 h en Redis.
- Fase 1.

### RF-APP-03 · Perfil de jugador

Foto (recorte y compresión en el dispositivo), apodo, pierna hábil, posición principal y secundaria, número de camiseta, altura, nivel autodeclarado, bio. Vitrina de trofeos (automáticos: primer partido, 5/10/25 partidos, calificación ≥ 4,5 con mínimo 10 votos; manuales: otorgados por admin). Estadísticas: partidos jugados, rating promedio, calificaciones recibidas.

- CA1: Foto obligatoria para aparecer en el feed (moderable por admin).
- CA2: Perfil público visible por otros usuarios; teléfono/correo nunca se exponen salvo en perfil de negocio.
- NT: Imágenes a S3 con URL firmada; redimensionado a 3 tamaños.
- Fase 1 (trofeos automáticos fase 3).

### RF-APP-04 · Ubicación

Selección de departamento y ciudad (catálogo DANE). Opción de sugerir por GPS (permiso opcional). La ciudad determina qué eventos puede ver e inscribir el usuario.

- CA1: Cambio de ciudad permitido; queda registrado en auditoría de usuario.
- Fase 1.

### RF-APP-05 · Perfil de negocio / profesión (solo `vital_activo`)

Nombre del negocio o profesión, categoría, descripción, lista de servicios, teléfono, WhatsApp, dirección, ciudad, sitio web, redes, hasta 5 fotos. Aparece en el directorio (RF-APP-13).

- CA1: Si el usuario pasa a `vital_inactivo`, el perfil de negocio se oculta automáticamente (no se borra) y se notifica.
- CA2: El admin puede ocultar un perfil de negocio por moderación.
- Fase 3.

### RF-APP-06 · Mi información Vitalfut (solo vinculados)

Pestaña "Mi Vital": planes vigentes e históricos (nombre, sede, fechas, clases usadas/restantes, días restantes), asistencias, congelaciones, y "mis medidas" (evolución de peso, IMC, % grasa, % músculo, fuerza, elasticidad, resistencia con gráficas por fecha).

- CA1: Solo lectura. Datos cacheados; botón "actualizar".
- CA2: Catálogo de planes visibles con CTA de contacto (sin compra en esta versión).
- NT: Endpoints nuevos en el core: planes por documento y medidas por documento.
- Fase 2.

### RF-APP-07 · Feed de jugadores (scroll infinito)

Lista de tarjetas de jugadores activos, ordenada por ciudad del usuario primero y luego por actividad reciente; filtros por ciudad, posición, pierna hábil y "solo familia Vitalfut". Al tocar, abre el perfil público.

- CA1: Paginación por cursor (no por offset), 20 tarjetas por página, latencia p95 < 300 ms.
- CA2: No se muestran usuarios desactivados, bloqueados ni los que el usuario haya bloqueado.
- NT: Lee de `player_cards` en MongoDB; invalidación por eventos de dominio.
- Fase 1.

### RF-APP-08 · Billetera virtual

Saldo en COP, historial de movimientos y recarga por PSE o tarjeta (y otros métodos que la pasarela ofrezca, p. ej. Nequi). Flujo: elegir monto → checkout de la pasarela (webview o navegador) → retorno por deep link → estado "pendiente" hasta webhook → saldo acreditado y notificación.

- CA1: Monto mínimo y máximo diario configurables por admin.
- CA2: Nunca se acredita saldo sin webhook confirmado y firma válida; la pantalla puede mostrar "pendiente".
- CA3: Idempotencia: un mismo webhook procesado dos veces no duplica saldo.
- CA4: El saldo mostrado siempre coincide con la suma del libro mayor (verificación nocturna).
- CA5: No existen retiros a cuentas bancarias (ver 16.2).
- NT: Débito con `SELECT ... FOR UPDATE` sobre `billeteras`; transacciones de BD; conciliación diaria contra la pasarela.
- Fase 2.

### RF-APP-09 · Eventos e inscripción

Lista de eventos (partidos, torneos, otros) en la ciudad del usuario con fecha, escenario, precio, cupos disponibles por posición e insignia "gratis". Detalle con mapa, descripción, inscritos (nombre + foto) y botón de inscripción. Inscripción:

1. Validar evento `publicado` o `confirmado`, antes del cierre de inscripciones y en la ciudad del usuario.
2. Validar cupo total y, si aplica, cupo de la posición elegida.
3. Calcular precio: `precio_lista × (1 − descuento_vital_pct/100)` si `vital_activo`, si no `precio_lista`.
4. Si es de pago: debitar billetera; si no hay saldo, llevar a recarga y mantener la intención 10 minutos.
5. Crear inscripción `confirmada`, generar QR, notificar.

- CA1: Un usuario no puede inscribirse dos veces al mismo evento.
- CA2: Dos usuarios no pueden tomar el último cupo simultáneamente (prueba de concurrencia).
- CA3: El precio y el descuento aplicados quedan "congelados" en la inscripción.
- CA4: Torneos con `link_externo` muestran botón "Inscribirme / Más información" además o en lugar de la inscripción interna (configurable por evento).
- Fase 1 (eventos gratuitos), Fase 2 (eventos de pago).

### RF-APP-10 · Cancelación por el usuario

El usuario puede cancelar su inscripción hasta **24 horas antes** de `fecha_inicio` con reembolso del 100 % a la billetera. Después de ese límite el botón se deshabilita y se informa la política.

- CA1: El reembolso crea un movimiento `reembolso` referenciando la inscripción original.
- CA2: El cupo se libera inmediatamente; si hay lista de espera (fase 3) se notifica al primero.
- Fase 2.

### RF-APP-11 · Acreditación / QR

Para cada inscripción confirmada la app muestra un QR y un código corto alfanumérico (respaldo manual). El QR funciona sin conexión (se cachea en el dispositivo).

- CA1: El QR contiene un token firmado (HMAC/JWT) con inscripción, evento, usuario y expiración = fin del evento; no contiene datos personales.
- CA2: Un QR solo se puede validar una vez (`check_in_at`); un segundo intento muestra "ya ingresó" con hora.
- CA3: El QR rota cada 60 s (código tipo TOTP) para evitar compartir capturas de pantalla (opcional, recomendado).
- Fase 1 (QR estático), Fase 3 (rotación).

### RF-APP-12 · Calificaciones y comentarios

Después de que el evento pasa a `finalizado`, los inscritos con estado `asistio` pueden calificar a cada compañero con 1-5 estrellas y comentario opcional, durante 72 horas. Pueden ver los comentarios generales del evento y escribir el suyo.

- CA1: Una calificación por par (evaluador, evaluado, evento); editable dentro de la ventana.
- CA2: El evaluado ve el promedio y los comentarios, no quién lo calificó (anónimo), salvo decisión contraria del negocio.
- CA3: Comentarios con filtro básico de lenguaje ofensivo y opción de reportar; el admin puede ocultar.
- Fase 3.

### RF-APP-13 · Directorio "Familia Vitalfut"

Listado y buscador de usuarios `vital_activo` con perfil de negocio visible, filtrable por categoría y ciudad; acceso a WhatsApp/llamada/sitio web.

- CA1: Visible para todos los usuarios de la app (decisión a confirmar: ¿o solo para vinculados?).
- Fase 3.

### RF-APP-14 · Notificaciones

Push (FCM) + bandeja in-app + correo de respaldo para transacciones. Eventos disparadores:

| Disparador | Canal |
|---|---|
| Nuevo evento publicado en mi ciudad | Push + bandeja |
| Inscripción confirmada / cancelada / reembolsada | Push + bandeja + correo |
| Evento confirmado (cupo mínimo alcanzado) | Push |
| Recordatorio 24 h y 2 h antes | Push |
| Evento cancelado (admin o automático) | Push + bandeja + correo |
| Cambio de fecha/hora/escenario | Push + bandeja + correo |
| Cupos por agotarse (≤ 3) en evento donde no estoy inscrito | Push (opcional, controlado por preferencia) |
| Recarga acreditada | Push + bandeja |
| Nueva calificación o trofeo recibido | Push + bandeja |
| Cambio de estado Vitalfut (activo/inactivo) | Push + bandeja |
| Mensajes masivos del admin (segmentados por ciudad/tipo) | Push + bandeja |

- CA1: Preferencias de notificación por categoría; opt-out respetado.
- CA2: Deep links desde la notificación a la pantalla correspondiente.
- Fase 1 (base), Fase 2-3 (disparadores adicionales).

### RF-APP-15 · Desactivar o eliminar cuenta

Desactivar: el perfil desaparece del feed y directorio; puede reactivarse al iniciar sesión. Eliminar: confirmación con contraseña/OTP, periodo de gracia de 15 días, luego anonimización de datos personales; se conservan registros financieros y de inscripción anonimizados por obligación contable.

- CA1: No se permite eliminar con inscripciones futuras activas sin cancelarlas primero.
- CA2: Si hay saldo en billetera se informa la política (saldo se pierde / se mantiene N días / contacto a soporte, a definir).
- CA3: Requisito obligatorio de App Store y Google Play.
- Fase 1.

### RF-APP-16 · Reportar y bloquear usuarios

Desde cualquier perfil o comentario: reportar (motivo) y bloquear. Requisito de las tiendas para apps con contenido generado por usuarios.

- Fase 1.

### RF-APP-17 · Experiencia (UX/UI)

- Diseño nativo-like, modo claro/oscuro, animaciones ligeras, accesibilidad básica (contraste, tamaños de fuente).
- Arranque en frío < 2 s en gama media; listas con esqueletos de carga; caché local para feed, eventos y QR.
- Idioma: español (Colombia). Estructura preparada para i18n.
- Fase 0 (diseño) y transversal.

---

## 9. Requerimientos funcionales – Panel web administrativo

### RF-ADM-01 · Gestión de usuarios de la app
Listado con búsqueda y filtros (tipo de vínculo, ciudad, estado, con negocio, en línea ahora), ficha completa (perfil, billetera y movimientos, inscripciones, calificaciones, dispositivos, reportes), acciones: activar, desactivar, bloquear, editar datos básicos, forzar re-sincronización con el core, otorgar trofeo, calificar jugador (RF-ADM-07), ajustar saldo (con motivo y doble confirmación, queda en auditoría). Exportación CSV. Fase 1.

### RF-ADM-02 · Geografía y escenarios
CRUD de departamentos/ciudades (carga inicial DANE), mapeo a ciudades del core, CRUD de escenarios con geolocalización, fotos y vínculo opcional a sede Vitalfut. Fase 1.

### RF-ADM-03 · Gestión de eventos
Crear/editar/duplicar eventos (todos los campos de 7.1), publicar, confirmar, cancelar con motivo, cambiar fecha/hora/escenario (dispara notificación a inscritos), cerrar inscripciones, marcar finalizado. Vista de inscritos por posición, con acciones: retirar jugador (reembolso automático + notificación), marcar asistencia manual, reenviar QR. Fase 1 (base), Fase 2 (pagos/reembolsos).

### RF-ADM-04 · Estadísticas de uso
Dashboard con: registros por día, usuarios activos diarios/semanales/mensuales, usuarios en línea ahora (tiempo real vía WebSocket), ranking de usuarios por sesiones y por partidos, distribución por ciudad y tipo de vínculo, retención a 7/30 días, embudo registro → vinculación → primera inscripción. Filtros por fecha y ciudad; exportación. Fase 2 (base), Fase 3 (avanzado).

### RF-ADM-05 · Comentarios y calificaciones
Listado global y por evento; ocultar/restaurar; ver reportes de usuarios y resolverlos; estadísticas de rating por jugador. Fase 3.

### RF-ADM-06 · Finanzas de eventos y margen
Por evento de pago: precio de lista, inscritos, descuentos otorgados (COP), recaudado neto, reembolsos, costo del evento (campo manual), comisión estimada de pasarela (prorrateada), margen = recaudado − costo − comisión. Consolidado por rango de fechas y ciudad. Reporte de billeteras: saldo total en circulación (pasivo), recargas por método y estado, conciliación con la pasarela. Fase 2.

### RF-ADM-07 · Calificación administrativa de jugadores
El admin asigna estrellas y comentario interno a un jugador (visible en la ficha y, opcionalmente, como "sello Vitalfut" en el perfil público). Fase 3.

### RF-ADM-08 · Presencia en línea
Indicador "en línea" en el listado de usuarios y contador global en tiempo real; historial de último acceso. Fase 2.

### RF-ADM-09 · Control de ingreso a escenarios
Pantalla de escáner (cámara del portátil/tablet/celular desde el navegador) por evento: valida el QR contra el backend, muestra foto, nombre, posición y estado; registra `check_in_at`. Modo manual por código corto o documento. Lista de inscritos con estado de ingreso en tiempo real y conteo. Modo degradado sin internet: lista descargada previamente y sincronización posterior. Alternativa adicional (fase 3): "modo staff" dentro de la app móvil para el rol `staff_ingreso`. Fase 1.

### RF-ADM-10 · Configuración y contenido
Parámetros globales (descuento Vitalfut, ventanas de 24 h/12 h, límites de recarga), gestión de versiones de términos y políticas, categorías de negocio, catálogo de trofeos, plantillas de notificación, envío de notificaciones masivas segmentadas. Fase 1-2.

### RF-ADM-11 · Roles, auditoría y seguridad
Roles de 4.3, autenticación con 2FA opcional, registro de auditoría de toda acción administrativa (quién, qué, antes/después). Fase 1.

---

## 10. Reglas de negocio

| ID | Regla | Parámetro |
|---|---|---|
| RN-01 | Un usuario es `vital_activo` si existe en el core por documento y tiene al menos un `per_planes` con `estado = 1` y `fecha_fin >= hoy`. | Sync diaria 07:30 + login + webhook |
| RN-02 | Descuento para `vital_activo` en eventos de pago: porcentaje por evento, por defecto el global. | 10 % |
| RN-03 | Solo se puede inscribir a eventos cuya ciudad coincida con la ciudad del usuario. | — |
| RN-04 | Cupos: `inscripciones confirmadas < cupo_total`; si hay `cupos_por_posicion`, también `confirmadas en la posición < cupo de la posición`. | — |
| RN-05 | Cancelación por el usuario con reembolso 100 % a billetera si `ahora <= fecha_inicio − 24 h`. Después, no reembolsable (configurable: porcentaje de penalidad). | 24 h |
| RN-06 | Cancelación automática: si en `fecha_inicio − 12 h` las confirmadas son `< cupo_minimo`, el evento pasa a `cancelado`, se reembolsa el 100 % a todos y se notifica. | 12 h |
| RN-07 | Retiro de jugador por el admin o cancelación del evento por el admin: reembolso 100 % + notificación, sin importar la ventana. | — |
| RN-08 | Las inscripciones se cierran en `cierre_inscripciones_at` (por defecto `fecha_inicio − 1 h`). | 1 h |
| RN-09 | Un evento pasa a `confirmado` automáticamente al alcanzar `cupo_minimo`. | — |
| RN-10 | Un evento pasa a `finalizado` automáticamente en `fecha_fin + 1 h`; inscritos sin `check_in` quedan `no_asistio`. | 1 h |
| RN-11 | Solo quienes tengan estado `asistio` pueden calificar y ser calificados, dentro de 72 h tras finalizar. | 72 h |
| RN-12 | Los movimientos de billetera son inmutables; toda corrección es un nuevo movimiento con motivo. | — |
| RN-13 | Las recargas solo se acreditan por webhook con firma válida; las pendientes expiran a las 24 h. | 24 h |
| RN-14 | El saldo de la billetera no es retirable ni transferible entre usuarios; no genera intereses; vigencia según términos. | — |
| RN-15 | El perfil de negocio sólo es visible mientras el usuario sea `vital_activo`. | — |
| RN-16 | Los QR de acreditación expiran al terminar el evento y son de uso único. | — |
| RN-17 | Eliminar cuenta requiere no tener inscripciones futuras; datos personales se anonimizan a los 15 días; registros financieros se conservan según la ley. | 15 días |
| RN-18 | Trofeos automáticos por hitos: 1, 5, 10, 25, 50 partidos con `asistio`; "Crack" con rating ≥ 4,5 y ≥ 10 votos. | — |

---

## 11. Integraciones externas

| Integración | Propósito | Notas técnicas | Costo |
|---|---|---|---|
| **Vitalfut Core API** | Validación de documento, planes, medidas, sedes, ciudades | Token M2M (Sanctum con abilities), lista blanca de IP, timeouts 3 s, circuit breaker; webhook core→comunidad firmado con HMAC para cambios de plan | Desarrollo en el core (40-80 h) |
| **Pasarela de pagos** (Wompi, PayU, ePayco o PlacetoPay) | Recargas PSE, tarjeta y otros | Checkout alojado o widget; webhook firmado; conciliación diaria por API; ambiente sandbox | Comisión por transacción según tarifa vigente del proveedor (típicamente porcentaje + valor fijo + IVA); verificar al elegir |
| **Firebase Cloud Messaging** | Push Android e iOS (vía APNs) | Tokens por dispositivo; topics por ciudad; manejo de tokens inválidos | Gratuito |
| **Apple Developer / Google Play Console** | Publicación | Cuentas a nombre de Vitalfut; Sign in with Apple; revisión de tiendas | 99 USD/año + 25 USD único |
| **Google Sign-In / Apple Sign-In** | Registro social | OAuth; verificación de id_token en backend | Gratuito |
| **Almacenamiento de objetos + CDN** (S3/Cloudflare R2 + CDN) | Fotos | URLs firmadas, redimensionado en job | Variable, bajo |
| **Correo transaccional** (SES, Mailgun, Brevo) | Confirmaciones, recuperación, reembolsos | Plantillas con marca | Bajo |
| **SMS/WhatsApp OTP** (opcional: Twilio, Infobip, proveedor local) | Verificación de teléfono y vinculación Vitalfut | Puede sustituirse por OTP a correo para reducir costo | Por mensaje |
| **Mapas** (Google Maps SDK / OpenStreetMap) | Ubicación de escenarios | Clave con restricción por app | Gratuito en volúmenes bajos |
| **Monitoreo** (Sentry, Crashlytics) | Errores app y backend | — | Gratuito/bajo |

---

## 12. Procesos automáticos (jobs y schedulers)

| Job | Frecuencia | Acción |
|---|---|---|
| `SincronizarVinculoVital` | Diario 07:30 (después del `control:diario` del core) + bajo demanda | Recalcula `tipo_vinculo` de todos los usuarios con documento; notifica cambios; refresca `player_cards`. |
| `AutoCancelarEventos` | Cada 10 min | RN-06: cancela eventos sin cupo mínimo a 12 h, reembolsa y notifica. |
| `ConfirmarEventos` | Cada 10 min / por evento de dominio | RN-09. |
| `CerrarInscripciones` | Cada 10 min | RN-08. |
| `FinalizarEventos` | Cada 10 min | RN-10 y apertura de ventana de calificación; dispara trofeos automáticos. |
| `RecordatoriosEvento` | Cada 10 min | Push a 24 h y 2 h. |
| `ExpirarRecargasPendientes` | Cada hora | RN-13. |
| `ConciliarPasarela` | Diario 02:00 | Compara recargas con el reporte de la pasarela; alerta diferencias. |
| `VerificarIntegridadBilleteras` | Diario 03:00 | Suma del libro mayor vs `saldo`; alerta si difiere. |
| `AgregarMetricasDiarias` | Diario 01:00 | Construye `metricas_diarias` desde `actividad_usuario`. |
| `AnonimizarCuentasEliminadas` | Diario | RN-17. |
| `LimpiarTokensFCMInvalidos` | Semanal | Mantenimiento. |
| `ReconstruirPlayerCards` | Semanal + bajo demanda | Reconstrucción completa de la proyección en MongoDB. |

Infraestructura: supervisor/systemd con 2-3 workers por cola; cola `pagos` con reintentos exponenciales y "dead letter".

---

## 13. Requerimientos no funcionales, seguridad y cumplimiento legal

### 13.1 Rendimiento y capacidad (supuestos a validar)

| Métrica | Objetivo |
|---|---|
| Usuarios registrados año 1 | 10.000 – 30.000 |
| Usuarios concurrentes pico | 1.000 (lanzamiento de evento popular) |
| Latencia API p95 | < 300 ms lecturas, < 800 ms escrituras con pago |
| Disponibilidad | 99,5 % mensual (excluye mantenimientos anunciados) |
| Tiempo de entrega push | < 30 s |
| Arranque en frío app | < 2 s en gama media |
| Tamaño de app | < 60 MB |

### 13.2 Seguridad

- TLS 1.2+ obligatorio; certificate pinning opcional en la app.
- Tokens de acceso de 15-60 min + refresh con rotación; revocación por dispositivo.
- Contraseñas con bcrypt/argon2id; política mínima 8 caracteres.
- Rate limiting por IP y usuario; protección contra enumeración de documentos (respuestas uniformes + OTP).
- Validación y saneamiento de entradas; subida de imágenes con verificación de tipo y re-codificación.
- Secretos en gestor de secretos; nunca en el repositorio.
- Webhooks con verificación de firma y ventana de tiempo; idempotencia por referencia.
- Alcance PCI-DSS SAQ-A: nunca se almacena, transmite ni procesa PAN/CVV en sistemas propios.
- Pruebas: análisis estático, dependencias (Composer/pub audit), prueba de penetración básica antes de producción (OWASP ASVS nivel 1 y MASVS-L1).
- Auditoría de acciones administrativas y de movimientos financieros.
- Respaldos diarios cifrados de MySQL y MongoDB con retención 30 días; prueba de restauración trimestral.

### 13.3 Cumplimiento legal (Colombia)

- **Ley 1581 de 2012 y Decreto 1377 de 2013 (Habeas Data):** política de tratamiento de datos, autorización expresa en el registro (versión, fecha, IP), canal para derechos ARCO (acceso, rectificación, cancelación, oposición), registro de bases de datos ante la SIC si aplica.
- **Términos y condiciones** específicos para: billetera (naturaleza prepago cerrada, no retirable, vigencia), política de cancelaciones y reembolsos, conducta en eventos, contenido generado por usuarios y moderación.
- **Billetera:** revisar con asesoría legal/financiera que el esquema de saldo prepago de uso exclusivo en la plataforma no constituya captación ni actividad vigilada por la Superintendencia Financiera (ver 16.2). Mantener contabilidad del pasivo por saldos.
- **Facturación:** definir si cada inscripción de pago requiere factura electrónica DIAN a nombre del usuario o si se factura por recarga; impacto en integración (fuera de alcance salvo decisión contraria).
- **Tiendas:** políticas de Apple (1.2 contenido de usuarios: reportar/bloquear; 5.1.1 eliminación de cuenta; 4.8 Sign in with Apple) y Google Play (Data safety, eliminación de cuenta).
- **Menores de edad:** definir edad mínima (recomendado 18, o 14 con autorización de acudiente) y validarla por fecha de nacimiento.

### 13.4 Observabilidad y operación

- Logs estructurados centralizados; trazas de peticiones con ID de correlación.
- Métricas: latencia, errores, colas, webhooks fallidos, saldos, eventos cancelados.
- Alertas: caída de API, cola atascada, diferencia en conciliación, picos de errores de pago.
- Runbooks: reembolso manual, reprocesar webhook, reconstruir `player_cards`, rotar secretos.

---

## 14. Inventario de pantallas y endpoints

### 14.1 App móvil (aprox. 38 pantallas)

| Módulo | Pantallas |
|---|---|
| Onboarding y auth (7) | Splash, bienvenida/tour, registro, login, OTP, recuperar contraseña, términos |
| Vinculación Vitalfut (3) | Ingreso de documento, confirmación de datos, OTP de vinculación |
| Perfil (6) | Mi perfil, editar perfil, foto, trofeos, perfil público de otro jugador, reportar/bloquear |
| Ubicación (1) | Selección departamento/ciudad |
| Mi Vital (3) | Resumen de planes, detalle de plan, mis medidas (gráficas) |
| Negocio (2) | Crear/editar negocio, vista pública |
| Feed (2) | Lista infinita, filtros |
| Eventos (6) | Lista, detalle, selección de posición y pago, confirmación, mis inscripciones, QR de acreditación |
| Billetera (4) | Saldo e historial, recargar, checkout (webview), resultado |
| Calificaciones (2) | Calificar compañeros, comentarios del evento |
| Directorio (2) | Lista/buscador, detalle de negocio |
| Notificaciones (2) | Bandeja, preferencias |
| Cuenta (2) | Ajustes, desactivar/eliminar cuenta |

### 14.2 Panel admin (aprox. 22 vistas)

Dashboard, usuarios (lista, ficha, ajuste de saldo), departamentos/ciudades, escenarios, eventos (lista, formulario, inscritos, finanzas del evento), control de ingreso (escáner, lista en vivo), estadísticas de uso, usuarios en línea, comentarios/calificaciones, reportes de usuarios, trofeos, categorías de negocio, configuración, términos, notificaciones masivas, auditoría, administradores y roles.

### 14.3 API REST (resumen por recurso)

| Recurso | Endpoints principales |
|---|---|
| Auth | `POST /auth/register`, `POST /auth/login`, `POST /auth/social`, `POST /auth/refresh`, `POST /auth/logout`, `POST /auth/otp/send`, `POST /auth/otp/verify`, `POST /auth/password/forgot|reset`, `POST /auth/terms/accept` |
| Vinculación | `POST /vital/link` (documento), `POST /vital/link/verify` (OTP), `GET /vital/me` (planes, medidas, asistencias), `POST /vital/resync` |
| Perfil | `GET|PUT /me`, `PUT /me/photo`, `GET /me/trophies`, `GET /users/{id}` (público), `POST /users/{id}/report`, `POST|DELETE /users/{id}/block` |
| Geografía | `GET /departamentos`, `GET /departamentos/{id}/ciudades`, `PUT /me/ciudad` |
| Negocio | `GET|PUT|DELETE /me/business`, `GET /directory?categoria&ciudad&q&cursor` |
| Feed | `GET /players?cursor&ciudad&posicion&pierna&vital` |
| Eventos | `GET /events?ciudad&tipo&desde&cursor`, `GET /events/{id}`, `POST /events/{id}/enroll` (posición), `DELETE /events/{id}/enroll`, `GET /me/enrollments`, `GET /enrollments/{id}/qr`, `GET /events/{id}/comments`, `POST /events/{id}/comments`, `POST /events/{id}/ratings` |
| Billetera | `GET /wallet`, `GET /wallet/movements?cursor`, `POST /wallet/topups` (crea intención y URL de checkout), `GET /wallet/topups/{ref}`, `POST /webhooks/{pasarela}` (público, firmado) |
| Notificaciones | `GET /notifications?cursor`, `PUT /notifications/{id}/read`, `PUT /notifications/read-all`, `GET|PUT /me/notification-preferences`, `POST /devices` (FCM token), `DELETE /devices/{id}` |
| Presencia | `POST /me/heartbeat` (cada 60 s en primer plano) |
| Cuenta | `POST /me/deactivate`, `POST /me/reactivate`, `POST /me/delete` |
| Admin (prefijo `/admin`, sesión web) | CRUD de todos los recursos de la sección 9, `POST /admin/events/{id}/cancel`, `POST /admin/enrollments/{id}/remove`, `POST /admin/enrollments/{id}/checkin`, `POST /admin/checkin/scan` (token QR), `GET /admin/stats/*`, `GET /admin/finance/*`, `POST /admin/wallets/{id}/adjust`, `POST /admin/notifications/broadcast` |
| Core (nuevos, en Vitalfut Core) | `GET /api/internal/personas/{documento}`, `GET /api/internal/personas/{documento}/planes`, `GET /api/internal/personas/{documento}/medidas`, `GET /api/internal/sedes`, webhook saliente `plan.cambio_estado` |

Convenciones: JSON, versionado `/v1`, paginación por cursor, errores con código y mensaje en español, `Idempotency-Key` en operaciones de dinero.

---

## 15. Fases de entrega y estimación de esfuerzo

### 15.1 Fases

| Fase | Contenido | Duración estimada |
|---|---|---|
| **0 – Descubrimiento y diseño** | Talleres de requerimientos, decisiones abiertas (16.3), arquitectura detallada, diseño UX/UI de las ~38 pantallas + admin, prototipo navegable, plan de pruebas | 4-5 semanas |
| **1 – MVP comunidad** | Infra y CI/CD, auth y registro, vinculación Vitalfut, perfil, ubicación, feed, eventos gratuitos e inscripción, QR y control de ingreso, notificaciones base, admin: usuarios, geografía, escenarios, eventos, roles, auditoría, términos; reportar/bloquear; eliminar cuenta. Publicación beta cerrada (TestFlight/Internal). | 10-12 semanas |
| **2 – Monetización y Vital** | Billetera y pasarela, eventos de pago con descuento, cancelación 24 h y auto-cancelación 12 h, reembolsos, finanzas y márgenes, Mi Vital (planes y medidas), presencia en línea, estadísticas base, conciliación. Publicación en tiendas. | 8-10 semanas |
| **3 – Comunidad avanzada** | Calificaciones y comentarios, moderación, directorio y perfil de negocio, trofeos automáticos, calificación admin, QR rotativo, estadísticas avanzadas, lista de espera, modo staff en la app. | 6-8 semanas |
| **Estabilización** | Soporte post-lanzamiento, correcciones, ajustes de rendimiento | 4 semanas |

Total calendario: **6 a 8 meses** con equipo paralelo.

### 15.2 Esfuerzo por módulo (horas, rango)

Incluye backend, app, admin y pruebas unitarias del módulo. QA integral y gestión se listan aparte.

| # | Módulo | Mín | Máx |
|---|---|---|---|
| 1 | Descubrimiento, arquitectura, diseño UX/UI y prototipo | 180 | 260 |
| 2 | Infraestructura, entornos, CI/CD, observabilidad, seguridad base | 90 | 130 |
| 3 | Autenticación, registro, social login, OTP, términos | 120 | 170 |
| 4 | Vinculación Vitalfut + endpoints nuevos en el core + sync/webhook | 100 | 150 |
| 5 | Perfil de jugador, foto, ubicación, trofeos (base) | 100 | 140 |
| 6 | Feed de jugadores (proyección MongoDB, filtros, scroll) | 70 | 100 |
| 7 | Mi Vital (planes, asistencias, medidas con gráficas) | 70 | 100 |
| 8 | Admin: usuarios, geografía, escenarios, roles, auditoría, configuración | 150 | 200 |
| 9 | Eventos: CRUD admin, listado y detalle app, cupos y posiciones | 150 | 200 |
| 10 | Inscripciones y reglas (ciudad, cupos, concurrencia, cancelación 24 h, auto-cancelación 12 h, jobs de ciclo de vida) | 140 | 200 |
| 11 | Billetera, pasarela (PSE/tarjeta), webhooks, libro mayor, reembolsos, conciliación | 190 | 270 |
| 12 | QR de acreditación y control de ingreso (app + escáner web + modo manual) | 90 | 130 |
| 13 | Notificaciones push, bandeja, preferencias, correo, masivas | 90 | 130 |
| 14 | Calificaciones, comentarios, moderación, reportes/bloqueos | 100 | 140 |
| 15 | Perfil de negocio y directorio | 80 | 110 |
| 16 | Estadísticas de uso, presencia en línea, finanzas y márgenes | 150 | 210 |
| 17 | Cuenta: desactivar/eliminar, anonimización, privacidad | 40 | 60 |
| 18 | QA integral: pruebas funcionales, regresión, concurrencia, carga, seguridad (pentest básico), dispositivos | 170 | 250 |
| 19 | Publicación en tiendas, fichas, revisión, estabilización post-lanzamiento | 70 | 110 |
| 20 | Gestión de proyecto, reuniones, documentación (≈ 10 %) | 170 | 250 |
| | **Total** | **2.320** | **3.210** |

Nota: aplicando reutilización de Filament y librerías Flutter maduras, el rango esperado de ejecución real es **1.900 – 2.700 h**; el rango superior de la tabla cubre contingencia del 15-20 %.

### 15.3 Equipo sugerido

| Rol | Dedicación |
|---|---|
| Líder técnico / arquitecto | 30 % |
| Desarrollador backend Laravel (2) | 100 % |
| Desarrollador móvil Flutter (2) | 100 % |
| Diseñador UX/UI | 100 % fase 0, 30 % después |
| QA | 50 % fases 1-2, 100 % cierre |
| DevOps | 20 % |
| Gerente de proyecto / analista funcional | 30-40 % |

### 15.4 Ajustes al core Vitalfut (incluidos en módulo 4)

- Endpoints internos nuevos (personas, planes, medidas, sedes) con token M2M y abilities.
- Webhook saliente al cambiar estado de `per_planes` (o job posterior a `control:diario`).
- No se requiere upgrade del core para este proyecto, pero se recomienda planearlo por separado (Laravel 8/PHP 7.3-8.0 sin soporte de seguridad).

---

## 16. Costos recurrentes, riesgos, supuestos y preguntas abiertas

### 16.1 Costos recurrentes estimados (orden de magnitud, verificar con proveedores)

| Concepto | Rango mensual aprox. (USD) |
|---|---|
| Hosting backend + admin (2 instancias, balanceador) | 80 – 250 |
| MySQL gestionado con respaldos | 50 – 150 |
| Redis gestionado | 15 – 50 |
| MongoDB Atlas (M10 o equivalente) | 60 – 120 (0 si se difiere, ver 6.3) |
| Almacenamiento de objetos + CDN | 5 – 40 |
| Correo transaccional | 0 – 30 |
| SMS/WhatsApp OTP (opcional) | según volumen |
| Monitoreo (Sentry/Crashlytics) | 0 – 30 |
| Pasarela de pagos | comisión por transacción (porcentaje + fijo + IVA) |
| Apple Developer | 99/año |
| Google Play | 25 único |
| Dominio, certificados | < 5 |
| **Total infraestructura** | **≈ 220 – 700 USD/mes** más comisiones de pasarela |

### 16.2 Riesgos

| Riesgo | Impacto | Mitigación |
|---|---|---|
| Naturaleza legal de la billetera (saldo prepago) | Alto | Saldo cerrado, no retirable, no transferible; revisión jurídica antes de fase 2; términos claros; contabilidad del pasivo. |
| Suplantación al vincular documento | Alto | OTP al contacto registrado en el core; auditoría; posibilidad de desvincular desde admin. |
| Sobreventa de cupos en eventos populares | Medio | Bloqueo transaccional + prueba de concurrencia automatizada. |
| Webhooks de pasarela perdidos o duplicados | Alto | Idempotencia, reintentos, conciliación diaria, consulta activa de estado. |
| Rechazo en revisión de tiendas | Medio | Cumplir desde fase 1: eliminar cuenta, reportar/bloquear, Sign in with Apple, política de privacidad. |
| Dependencia del core (Laravel 8) | Medio | Cache de 1 h y modo degradado: si el core no responde, se conserva el último estado conocido. |
| Baja adopción por fricción en registro | Medio | Registro social, vinculación opcional y posterior, onboarding corto. |
| Contenido ofensivo en comentarios | Medio | Filtro de palabras, reporte, moderación, ventana de 72 h. |
| Alcance creciente (torneos completos, chat, venta de planes) | Medio | Control de cambios; backlog de fase 4. |

### 16.3 Supuestos y preguntas abiertas (a resolver en fase 0)

1. **Pasarela:** ¿Vitalfut tiene cuenta activa con alguna pasarela (Wompi, PayU, ePayco, PlacetoPay)? ¿Se requiere Nequi/Daviplata?
2. **Billetera:** ¿Se confirma que no habrá retiros? ¿Qué pasa con el saldo al eliminar la cuenta? ¿Vigencia del saldo?
3. **Penalidad:** ¿Cancelación con menos de 24 h = 0 % de reembolso, o porcentaje parcial?
4. **Verificación de identidad** al vincular documento: ¿OTP a correo/teléfono del core (recomendado) o aprobación manual?
5. **Edad mínima** de usuarios de la app.
6. **Directorio:** ¿visible para todos los usuarios o solo para la familia Vitalfut?
7. **Calificaciones:** ¿anónimas para el evaluado? ¿Visibles públicamente los comentarios de jugadores?
8. **Torneos:** ¿inscripción dentro de la app (con cobro) o solo promoción con enlace externo?
9. **Control de ingreso:** ¿quién escanea (staff Vitalfut, organizador) y con qué dispositivo? ¿Se necesita modo offline?
10. **Ciudades iniciales** y si los eventos pueden ser "multi-ciudad" o por radio en km.
11. **Facturación electrónica** por inscripciones o recargas: ¿requerida?
12. **Volumen esperado** de usuarios y eventos por mes (define si MongoDB entra en el MVP, sección 6.3).
13. **Marca y diseño:** ¿existe manual de marca o sistema de diseño para la app?
14. **Upgrade del core:** ¿se aprueba un proyecto paralelo de actualización de Laravel 8?
15. **Notificaciones masivas:** ¿frecuencia esperada y necesidad de programarlas?

---

## 17. Matriz de trazabilidad

### 17.1 Requerimientos del usuario (app móvil)

| # original | Requerimiento del negocio | RF | Fase |
|---|---|---|---|
| 1 | Registro, carga de datos si está en Vitalfut, términos, distinguir externo/familia | RF-APP-01, RF-APP-02 | 1 |
| 2 | Perfil de jugador (pierna, posición, foto, trofeos) | RF-APP-03 | 1 / 3 |
| 3 | Ubicación (departamento, ciudad) | RF-APP-04 | 1 |
| 4 | Perfil de negocio/profesión (solo plan activo) | RF-APP-05 | 3 |
| 5 | Mostrar planes, medidas e información Vitalfut | RF-APP-06 | 2 |
| 6 | Ver jugadores activos en scroll infinito | RF-APP-07 | 1 |
| 7 | Billetera con recarga PSE/tarjeta | RF-APP-08 | 2 |
| 8 | Ver eventos, inscribirse si es en mi ciudad, gratuitos y de pago | RF-APP-09, RN-03 | 1 / 2 |
| 9 | Validar cupo y posición | RF-APP-09, RN-04 | 1 |
| 10 | Descuento 10 % o el que defina el admin | RN-02 | 2 |
| 11 | Cancelar con 24 h y reembolso a billetera | RF-APP-10, RN-05 | 2 |
| 12 | Cancelación automática 12 h antes si no hay cupo | RN-06, job `AutoCancelarEventos` | 2 |
| 13 | Acreditación/QR por evento | RF-APP-11 | 1 |
| 14 | Directorio de la familia Vitalfut con plan activo | RF-APP-13 | 3 |
| 15 | Borrar o desactivar cuenta | RF-APP-15 | 1 |
| 16 | Calificar compañeros (estrellas y comentarios) | RF-APP-12 | 3 |
| 17 | Ver comentarios de eventos a los que asistí | RF-APP-12 | 3 |
| 18 | Notificaciones de eventos | RF-APP-14 | 1-3 |
| 19 | Control de ingreso a escenarios | RF-APP-11, RF-ADM-09 | 1 |
| 20 | App rápida y bonita (UX/UI) | RF-APP-17, 13.1 | 0 y transversal |
| — | Reportar/bloquear usuarios (requisito de tiendas, no listado) | RF-APP-16 | 1 |

### 17.2 Requerimientos del administrador (web)

| # original | Requerimiento del negocio | RF | Fase |
|---|---|---|---|
| 1 | CRUD de usuarios, filtrar Vitalfut activos y externos | RF-ADM-01 | 1 |
| 2 | Crear ciudades, canchas, eventos | RF-ADM-02, RF-ADM-03 | 1 |
| 3 | Editar/cancelar eventos, quitar jugadores con devolución y notificación | RF-ADM-03, RN-07 | 1 / 2 |
| 4 | Estadísticas de uso, quién entra más | RF-ADM-04 | 2 / 3 |
| 5 | Ver comentarios y calificaciones de todos los eventos | RF-ADM-05 | 3 |
| 6 | Calificar jugadores (estrellas en el perfil) | RF-ADM-07 | 3 |
| 7 | Margen de ganancias: precio real vs recaudado | RF-ADM-06 | 2 |
| 8 | Ver usuarios en línea | RF-ADM-08 | 2 |
| 9 | Control de ingreso a escenarios | RF-ADM-09 | 1 |
| — | Configuración, términos, roles, auditoría (necesarios, no listados) | RF-ADM-10, RF-ADM-11 | 1 |

---

*Documento generado a partir del análisis del repositorio Vitalfut Core (modelos, migraciones, rutas, API y comandos programados) y de los requerimientos funcionales entregados por el negocio. Requiere validación de las preguntas abiertas de la sección 16.3 antes de cerrar la estimación.*
