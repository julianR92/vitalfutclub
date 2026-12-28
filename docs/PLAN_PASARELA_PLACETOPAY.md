# Plan: pasarela PlacetoPay (Avalpay) — débito automático y pagos únicos en VitalFut

## 1. Contexto

Hoy la landing Angular (`C:\projects\vitalfut-landing\`) termina la compra abriendo WhatsApp y no envía nada al backend. Se quiere cobrar en línea con PlacetoPay Webcheckout (host de pruebas `checkout.test.avalpaycenter.com`, sitio "Vital Fut Club - WC - Pruebas"):

- **Débito automático** (planes `suscripcion`): se tokeniza la tarjeta y **el backend cobra mes a mes**, con valores distintos por mes (promo de los primeros meses), 3 intentos, baja del plan y del token si fallan, baja del token al terminar el plan, y auditoría completa.
- **Pago único** (planes `prepago`): lógica lista pero **oculta en la web** por ahora.
- **Seguro** opcional, valor y día de cobro configurables (por defecto 15 días después del primer pago).
- **Cancelación** con preaviso (30 días) y multa: lógica lista, valores en 0.
- Validar que la cédula no tenga plan activo antes de vender.
- Este repo es el backend; la landing consume la API. Hosting: Hostinger (hay cron jobs).

Decisiones ya confirmadas contigo: reintentos 1 por día x 3 días **con acceso**; el plan inicia el día del pago y se cobra en el aniversario mensual; la persona + usuario se crean **solo cuando el pago queda aprobado**.

> **Cambio del 21-12-2026 (reemplaza la política de reintentos de arriba y de §5.2):** el plan se **suspende desde el primer rechazo**; los cobros automáticos son 3, **uno cada 3 días**; agotados **no hay baja**: el débito queda en mora con la tarjeta inscrita hasta que desde el panel se cobre, se reciba el pago por otro medio o se cancele. Un rechazo nunca elimina la tarjeta (solo se da de baja al terminar el débito o con la baja inmediata). Se añadieron el pago recibido en sede, el descuento sobre la mensualidad pendiente y la página de auditoría del módulo. Detalle vigente en `docs/API_PAGOS.md` §6 y §7.

> **Cambio del 24-12-2026 (certificación Avalpay; reemplaza la nota del 21-12-2026 y los párrafos "Tercer fallo" y "Seguro" de §5.2):** la pasarela exige **máximo 3 intentos por cobro e invalidar el token al tercero**, y hacerlo al **primer** rechazo cuando el motivo no es recuperable (tarjeta robada, perdida, vencida, bloqueada, inválida…). Por eso: tercer rechazo de la mensualidad, o primer rechazo no recuperable → cobro `fallido` (estado final), token invalidado y débito `cancelada`; el cliente se reinscribe por la web. Seguro o multa en la misma situación → token invalidado y el plan termina al final del mes ya pagado. El "cobrar ahora" del panel cuenta dentro de los 3 intentos; el pago en sede y el descuento solo aplican mientras el cobro está en reintento. La landing **ya no** termina en WhatsApp: crea la orden y redirige a la pasarela. Detalle y evidencias: [PLAN_CERTIFICACION_AVALPAY.md](PLAN_CERTIFICACION_AVALPAY.md) y [API_PAGOS.md](API_PAGOS.md) §6–7.

## 2. Qué dice la documentación de PlacetoPay (verificado)

| Tema | Hecho |
|---|---|
| Autenticación | `auth{login, tranKey, nonce, seed}`; `tranKey = base64(sha256(nonceCrudo + seed + secretKey, binario))`, `nonce = base64(nonceCrudo)`, `seed` ISO 8601 con máx. 5 min de desfase. Solo desde servidor, TLS 1.2+. |
| Crear sesión | `POST /api/session` → `requestId` + `processUrl`. Requeridos: `auth`, `ipAddress`, `userAgent`, `returnUrl` + (`payment` **o** `subscription`). `expiration` mín. 5 min (30 por defecto). `payment.reference` máx. 32 caracteres. |
| Consultar | `POST /api/session/{requestId}` → `status`, `payment[]`, `subscription.instrument[]` (`token`, `subtoken`, `franchise`, `lastDigits`, `validUntil`…). |
| Estados de sesión | `PENDING`, `APPROVED` (final), `REJECTED` (final), `APPROVED_PARTIAL`, `PARTIAL_EXPIRED` (final). |
| Cobro con token | `POST /api/collect` con `instrument.token.token`, `payer`, `payment`, `ipAddress`, `userAgent`. Respuesta puede ser APPROVED / PENDING / REJECTED. **Sin 3DS: el contracargo lo asume el comercio.** Misma `reference` + `total` + `currency` en 24 h = un solo cobro. |
| Invalidar token | `POST /api/instrument/invalidate`. |
| Reverso | `POST /api/transaction` con `action: reverse` + `internalReference`. |
| Webhook | `POST` JSON `{status{status,reason,message,date}, requestId, reference, signature}`. Firma: `sha256(requestId + status.status + status.date + secretKey)` con prefijo `sha256:` (sin prefijo = SHA-1 heredado). **No se reintenta nunca**; responder 2xx rápido. |
| Campos adicionales | `fields[]{keyword(50), value(255), displayOn}`, máx. 50. No vienen en el webhook, sí en la consulta. |

### Opción elegida y por qué

| Opción | Veredicto |
|---|---|
| `payment.recurring` (PlacetoPay cobra solo) | **Descartada**: monto fijo, solo se cancela desde la consola de PlacetoPay. No sirve para "$75.000 los 2 primeros meses y luego $119.900". |
| Autopay | **Descartada por ahora**: producto y host distintos (`api.placetopay.com`), cancelación irreversible, no pude confirmar monto variable. |
| `payment` + `subscribe: true` | **Descartada**: guardar la tarjeta es opcional para el usuario; podría pagar sin dejar token. |
| **Sesión `subscription` (solo tokeniza) + `collect` inmediato del primer mes + `collect` mensual por cron** | **Elegida.** El token es obligatorio, el backend decide el monto de cada cobro y controla reintentos y bajas. |
| Pago único | Sesión `payment` normal (redirección). |

### A confirmar con Avalpay/PlacetoPay (no bloquea el desarrollo en sandbox)

1. Dónde se registra la URL de notificación (la doc no trae campo por sesión; normalmente la configura soporte por sitio).
2. Si un `collect` dispara webhook y si su `requestId` se consulta con `POST /api/session/{id}` (el plan no depende de ello: hay sonda).
3. Que la firma SHA-256 esté activa en el sitio; qué medios se pueden tokenizar (se asume solo tarjetas).
4. Códigos `reason` de rechazo, tarjetas de prueba, URL base de producción y checklist de certificación.

## 3. Hallazgos del código que condicionan el diseño

- **PHP 7.4 / Laravel 8.78**: nada de sintaxis PHP 8 (enums, `match`, promoción en constructor).
- La venta vive en `app/Http/Livewire/PerPlanes/Modal.php::guardar` (L70-129): sin transacción, la factura (`resources/views/factura/factura.blade.php`) lista **todos** los planes activos de la persona y toma el total de `[0]`, y el correo de administración está fijo en el código.
- `transacciones_pago` / `pasarelas_pago` existen sin uso; `transacciones_pago.persona_id` es NOT NULL y no hay columna para `requestId`, token ni suscripción.
- `control:diario` (`app/Console/Commands/Revision.php`) expira todo por fecha/clases, sin distinguir suscripciones. `Ingreso` toma un `per_plan` activo cualquiera: no pueden coexistir dos activos.
- La regla "un plan activo por persona" hoy solo existe en la vista.
- `PlanController` fuerza `numero_dias = 365` para `suscripcion`; `getPlanesByCiudad` no filtra `status` ni `tipo_plan`.
- `QUEUE_CONNECTION=sync`, no hay tabla `jobs`; `TrustProxies` sin configurar (la IP del pagador llegaría mal).
- `phpunit.xml` apunta a la BD real y los tests usan `RefreshDatabase`: **correr `php artisan test` hoy puede borrar la BD local**.
- **Seguridad (crítico)**: las credenciales del usuario de servicio están en el bundle público y en git de la landing; `/api/cliente/{documento}` entrega dirección, teléfono, correo y fecha de nacimiento de cualquier cédula. El interceptor de Angular envía el Bearer a cualquier dominio (p. ej. `ipapi.co`). No hay términos, política de datos ni casillas de consentimiento.

## 4. Diseño de base de datos

Cada cambio va en migración **y** en `vitalfut.sql`.

### 4.1 `planes` (columnas nuevas)

| Columna | Uso |
|---|---|
| `duracion_meses` smallint NULL | Total de meses del débito; `NULL` = indefinido ("inicia y termina cuando quieras"). Al cobrar el último ciclo se invalida el token. |
| `permanencia_meses` smallint DEFAULT 0 | Fidelidad mínima (6 en Vitalfutbolero). |
| `preaviso_cancelacion_dias` smallint DEFAULT 30 | Preaviso de cancelación. |
| `multa_cancelacion_valor` int DEFAULT 0 | Multa (queda en 0). |
| `seguro_modo` enum(`no_aplica`,`opcional`,`obligatorio`) DEFAULT `no_aplica` | El seguro no siempre aplica. |
| `seguro_valor` int DEFAULT 59000, `seguro_dias_cobro` smallint DEFAULT 15, `seguro_vigencia_meses` smallint DEFAULT 12 | Valor y día de cobro configurables por plan. |
| `acceso_todas_sedes` tinyint DEFAULT 0 | Vitalfutbolero / Premium. |

`tipo_plan` se mantiene: `suscripcion` = débito automático, `prepago` = pago único. Se elimina el forzado de 365 días. `valor` queda como precio de lista (el tachado); clases ilimitadas siguen la convención actual del front (`numero_clases >= 999`).

### 4.2 Tablas nuevas

| Tabla | Contenido clave |
|---|---|
| `plan_tarifas` | `plan_id`, `mes_desde`, `mes_hasta` NULL, `valor`. Ej. Vitalfutbolero: (1–2 → 75.000), (3–∞ → 119.900). Mes a mes: (1–∞ → 129.900). |
| `ordenes_pago` | Intento de compra web: `uuid` público, `plan_id`, `sede_id`, `persona_id` NULL, `documento`, `datos_cliente` (JSON **cifrado**), `tipo` (`pago_unico`/`suscripcion`), `monto`, `incluye_seguro`, `estado` (`creada`,`pendiente`,`procesando`,`aprobada`,`rechazada`,`expirada`,`error`), `referencia` UNIQUE, `request_id`, `process_url`, `expira_en`, `idempotency_key` UNIQUE, consentimientos (fecha + versión del texto), `ip`, `user_agent`. |
| `tokens_pago` | `persona_id`, `token` y `subtoken` **cifrados** (cast `encrypted`), `franquicia`, `ultimos_digitos`, `valido_hasta`, `estado` (`activo`,`invalidado`,`vencido`), `invalidado_at`, `motivo`. |
| `suscripciones` | `uuid`, `persona_id`, `plan_id`, `sede_id`, `orden_id`, `token_id`, `estado` (`activa`,`en_mora`,`cancelacion_programada`,`cancelada`,`finalizada`), `fecha_inicio`, `proximo_cobro`, `ciclo_actual`, `duracion_meses`, `permanencia_hasta`, `tarifas` (JSON, **foto** de las tarifas al contratar), datos de cancelación (`solicitada_at`, `efectiva`, `multa_valor`, `motivo`). |
| `suscripcion_cobros` | Un renglón por ciclo y concepto: `concepto` (`mensualidad`,`seguro`,`multa`), `numero_ciclo`, `periodo_desde/hasta`, `monto`, `fecha_programada`, `estado` (`programado`,`en_proceso`,`aprobado`,`fallido`,`cancelado`), `intentos`, `proximo_intento`, `per_plan_id`. UNIQUE (`suscripcion_id`,`concepto`,`numero_ciclo`). |
| `seguros` | Cobertura: `persona_id`, origen (cobro u orden), `valor`, `vigente_desde`, `vigente_hasta`. |
| `webhooks_pasarela` | Bitácora cruda: `request_id`, `reference`, `payload`, `firma_valida`, `procesado`, `ip`. |
| `pagos_auditoria` | Solo inserción: entidad (tipo + id), `evento`, estado anterior/nuevo, `detalle` JSON, `origen` (`web`,`webhook`,`cron`,`admin`), `user_id`, `ip`. |

### 4.3 Tablas existentes

- `transacciones_pago` (una fila por **operación con la pasarela**, incluido cada intento): + `orden_id`, `suscripcion_cobro_id`, `operacion` (`sesion_pago`,`sesion_token`,`collect`,`invalidate`,`reverse`), `request_id`, `internal_reference`, `intento`, `autorizacion`, `franquicia`, `ultimos_digitos`, `estado_pasarela`, `razon`, `mensaje`; `persona_id` pasa a NULL. `request_data`/`response_data` se guardan **sin** `auth` ni token.
- `per_planes`: + `suscripcion_id` NULL, `orden_id` NULL, `origen` (`panel`,`web`).
- `pasarelas_pago`: fila `placetopay` solo como catálogo. **Las credenciales van en `.env`, no en `configuracion`.**

### 4.4 Decisión de modelo: un `per_plan` por periodo pagado

Cada cobro mensual aprobado cierra el `per_plan` anterior y crea uno nuevo (periodo = aniversario a aniversario, `total_plan` = lo cobrado, su factura y su correo). Así ingreso, clases restantes, histórico, facturas y reportes siguen funcionando sin cambios, y las clases se reinician cada mes.

## 5. Flujos

### 5.1 Débito automático (alta)

1. Landing → `POST /api/checkout/ordenes`. El backend valida elegibilidad (sin `per_plan` activo, sin suscripción activa, sin orden pendiente para la cédula), recalcula todo desde `plan_id`, crea la orden y una sesión `subscription`; responde `process_url`.
2. El usuario inscribe la tarjeta en PlacetoPay y vuelve a `{FRONT_URL}/planes/resultado/{uuid}`.
3. Webhook **o** consulta desde la página de resultado **o** sonda → `ProcesadorPagos::resolverOrden` (idempotente, con `lockForUpdate`): consulta la sesión; si `APPROVED` guarda el token cifrado y hace `collect` del mes 1.
4. `collect` aprobado → transacción única de BD: crea persona + usuario `cliente` si no existían, la suscripción, el cobro del ciclo 1, el `per_plan` + factura + correo (vía `VentaPlanService`) y programa el seguro (`fecha_inicio + seguro_dias_cobro`) si aplica.
5. `collect` rechazado → invalida el token, orden `rechazada`. `PENDING` → orden `procesando`; la resuelve la sonda.

### 5.2 Cobro mensual (`suscripciones:cobrar`, diario 06:00, antes de `control:diario`)

- Toma cobros con `fecha_programada`/`proximo_intento <= hoy`, bloquea la fila, la marca `en_proceso` y llama `collect` con referencia determinística `VF-S{id}-C{ciclo}-I{intento}` (protege de doble cobro junto con la regla de 24 h de PlacetoPay).
- **Aprobado**: cierra el `per_plan` anterior, crea el del nuevo periodo, programa el siguiente ciclo con la tarifa de ese mes (`addMonthsNoOverflow` desde `fecha_inicio`). Si era el último ciclo (`duracion_meses`) → invalida el token y la suscripción queda `finalizada` al terminar el periodo.
- **Rechazado** (vigente desde el 21-12-2026): `intentos++`, estado `en_mora`, `per_plan.estado = 0` (**plan suspendido desde el primer rechazo**), `proximo_intento = hoy + 3 días`, correo al cliente. El token no se toca.
- **Tercer fallo**: el cobro queda `fallido` (pendiente de pago) y la suscripción sigue `en_mora`; no hay baja ni se invalida el token. Se resuelve desde el panel: cobrar de nuevo, recibir el pago por otro medio o cancelar.
- Seguro: mismo motor con concepto `seguro`; si falla 3 veces se marca `fallido` y se avisa a administración **sin** suspender el plan; el cobro queda pendiente en el panel.

### 5.3 Pago único (listo, oculto)

Sesión `payment` por `precio_final` (+ seguro si aplica, como ítem). Aprobado → `VentaPlanService`. Se habilita con `PAGOS_TIPOS_WEB=suscripcion,prepago` y `visible_web` por plan; el servidor rechaza tipos no habilitados aunque el front los envíe.

### 5.4 Cancelación

`PoliticaCancelacion::evaluar(suscripcion, fecha)` devuelve `{fecha_efectiva, cumple_preaviso, dentro_de_permanencia, multa}` usando las columnas del plan (multa 0). Cancelar = estado `cancelacion_programada`, se dejan de programar cobros, se invalida el token en la fecha efectiva y, si multa > 0, se crea un cobro `multa`. Disponible en el panel admin; el cliente la ve en su histórico.

### 5.5 Respaldo (`pagos:sonda`, cada 10 min)

Consulta en PlacetoPay toda orden/transacción `pendiente`/`procesando` y expira las órdenes vencidas. Es obligatorio porque el webhook no se reintenta.

## 6. Backend: qué se construye

**Configuración**: `config/placetopay.php` (`base_url`, `login`, `secret_key`, `timeout`, `locale`, `expiracion_minutos`) y `config/pagos.php` (`front_url`, `tipos_web`, `reintentos_max=3`, `reintento_intervalo_dias=3`, `cobro_minimo=1000`, `correo_admin`, versión de textos legales). Claves nuevas en `.env.example` sin valores; las credenciales de prueba de la captura van solo en `.env` local. Canal de log `pagos` (diario, 180 días, sin secretos ni tokens). `TrustProxies` según Hostinger.

**Servicios** (`app/Services/`):
- `Pagos/PlacetoPay/PlacetoPayClient.php`: `crearSesionPago`, `crearSesionSuscripcion`, `consultarSesion`, `cobrarConToken`, `invalidarToken`, `reversar`; usa la fachada `Http` (Guzzle ya instalado) con timeouts; registra cada llamada en `transacciones_pago`.
- `Pagos/ElegibilidadService.php`, `Pagos/TarifaCalculator.php`, `Pagos/CheckoutService.php`, `Pagos/ProcesadorPagos.php`, `Pagos/SuscripcionService.php`, `Pagos/PoliticaCancelacion.php`, `Pagos/AuditoriaPagos.php`.
- `Ventas/VentaPlanService.php`: se **extrae** de `PerPlanes/Modal::guardar` (per_plan + factura PDF + `factura` + correo `App\Mail\Notificaciones`), con transacción y con la factura del `per_plan` concreto. `Modal::guardar` pasa a usarlo y además valida en servidor que el plan sea `prepago`, esté activo y que la persona no tenga plan activo.

**API** (`routes/api.php`, controladores en `app/Http/Controllers/Api/`, validación con FormRequest, mismo formato `{success, data|message|errors}`):

| Método y ruta | Qué hace |
|---|---|
| `GET /ciudades/{id}/planes` (se amplía) | + `tarifas[]`, `cobro_hoy`, `valor_recurrente`, `duracion_meses`, `permanencia_meses`, `seguro{modo,valor,dias_cobro}`, `acceso_todas_sedes`. Filtra `status = 1` y tipos habilitados. |
| `POST /checkout/cliente` | `{documento}` → `{existe, nombre, correo y teléfono **enmascarados**, tiene_plan_activo, tiene_pago_pendiente}`. Reemplaza a `GET /cliente/{documento}`, que deja de devolver datos personales completos. |
| `POST /checkout/ordenes` | Crea la orden. Cabecera `Idempotency-Key`. Cuerpo: `plan_id`, `documento`, `tipo_doc`, `cliente{…}` (solo si no existe), `incluir_seguro`, `fecha_inicio` (solo pago único), tres aceptaciones (términos, tratamiento de datos, autorización de débito). 201 → `{orden, process_url, expira_en, resumen}`; 409 si hay plan activo o pago pendiente. |
| `GET /checkout/ordenes/{uuid}` | Estado para la página de resultado: `estado`, `mensaje`, `referencia`, `fecha`, `monto`, `plan`, `autorizacion`, `franquicia`, `ultimos_digitos`, `proximo_cobro`. Si sigue pendiente, consulta a PlacetoPay (con límite de frecuencia). |
| `POST /webhooks/placetopay` | Pública, sin Sanctum. Valida firma con `hash_equals`, guarda en `webhooks_pasarela`, re-consulta la sesión (nunca confía en el cuerpo) y responde 200. |

`returnUrl`/`cancelUrl` se arman en servidor desde `config('pagos.front_url')`. Limitadores nuevos en `RouteServiceProvider`: `checkout` (por IP y por documento) y `webhook`.

**Comandos** (`app/Console/Kernel.php`, todos con `withoutOverlapping`): `pagos:sonda` (cada 10 min), `suscripciones:cobrar` (06:00), `suscripciones:avisos` (aviso 3 días antes del cobro y de tarjeta por vencer). Ajuste en `Revision.php` para suscripciones en mora. Cron de Hostinger: `* * * * * php artisan schedule:run`.

**Panel admin**: campos nuevos + editor de tarifas en `planes/create|edit|show.blade.php` y `PlanController`; módulo Suscripciones (lista, detalle con cobros, intentos y auditoría, cancelar, reintentar cobro); lista de transacciones; estado de la suscripción en `persona/historico`. La congelación desplaza también `proximo_cobro`.

**Correos**: compra aprobada (factura existente), cobro fallido, baja por mora, próximo cobro, cancelación.

## 7. Landing Angular: qué cambia

Documentación para el front (se entrega en la fase 6): `docs/API_PAGOS.md` (contrato, ejemplos, errores, estados) y `docs/INTEGRACION_LANDING_PAGOS.md` (flujo de pantallas, tipos TypeScript, casos de borde); se actualizan `docs/API_EXAMPLES.md` y ambos `CLAUDE.md`.

- **Checkout** (`src/app/pages/planes/plan-checkout/`): para suscripción se quita el paso de fecha; se añade seguro (si `opcional`), resumen "hoy pagas X / luego Y al mes / seguro Z el día N", tres casillas de consentimiento y botón "Pagar" → `POST /checkout/ordenes` → `window.location.href = process_url` (solo si el host está en la lista permitida).
- **Página de resultado** nueva `/planes/resultado/:uuid`: consulta el estado cada 3 s hasta 2 min; muestra aprobado / rechazado / pendiente con referencia, fecha, valor y autorización; espera el token de sesión antes de consultar.
- **Tarjetas de plan**: precio de lista tachado, promo de primeros meses, permanencia, seguro.
- **Seguridad del front**: Bearer solo hacia `apiUrl`; re-login ante 401; quitar `SECRET_KEY` y dejar de versionar el archivo de entorno (con `fileReplacements`); datos del checkout en `sessionStorage` con expiración y sin datos personales del cliente existente; eliminar rutas de la plantilla (`/planes/login` registra contraseñas en consola); CSP, HSTS y redirección HTTPS en `.htaccess`; actualizar Angular 18 y Swiper por las vulnerabilidades de `npm audit`; páginas de términos, política de datos y condiciones del débito.
- **Backend relacionado**: usuario de servicio sin acceso al panel, token con expiración, rotar su contraseña (hoy está expuesta en git).

## 8. Hoja de ruta

| Fase | Entregable | Cómo se comprueba |
|---|---|---|
| **0. Preparación** | BD de pruebas separada y `phpunit.xml` corregido; `.env` con credenciales de prueba; túnel HTTPS o subdominio de staging para el webhook; enviar a Avalpay las preguntas de §2. | `php artisan test` corre sin tocar la BD local. |
| **1. Esquema y catálogo** | Migraciones + `vitalfut.sql`; modelos; `PlanController` y vistas con tarifas, seguro, permanencia; planes reales cargados. | Crear los 5 planes del brief desde el panel. |
| **2. Cliente PlacetoPay** | `PlacetoPayClient` + config + log `pagos`. | Tests con `Http::fake()`; en tinker: crear sesión real y abrir `processUrl`. |
| **3. Venta reutilizable** | `VentaPlanService`; `Modal::guardar` refactorizado. | Venta manual desde el panel sigue generando factura y correo. |
| **4. Pago único de punta a punta** | Órdenes, endpoints de checkout, webhook, sonda, procesador. Es el flujo más simple y valida toda la tubería. | Pago aprobado, rechazado y pendiente en sandbox; webhook con firma inválida → rechazado. |
| **5. Débito automático** | Tokenización + primer `collect`, suscripciones, cobros, reintentos, baja, seguro, último mes, cancelación, avisos. | Simular ciclos moviendo `proximo_cobro`; 3 fallos → baja + token invalidado; auditoría completa. |
| **6. Panel y documentación** | Módulo Suscripciones, transacciones, `docs/API_PAGOS.md`, guía de la landing. | Revisión contigo del contrato antes de tocar el front. |
| **7. Landing** | Checkout, página de resultado, endurecimiento de seguridad, textos legales. | Compra completa desde `localhost:4200` contra sandbox. |
| **8. Certificación y salida** | Checklist de PlacetoPay, credenciales de producción, cron en Hostinger, URL de webhook registrada, solo `suscripcion` visible. | Primer cobro real de bajo valor y su reverso. |

## 9. Supuestos que conviene que confirmes

1. **Seguro**: por plan se define si no aplica, es opcional (el cliente lo marca) u obligatorio; se cobra aparte con el token a los `seguro_dias_cobro` días; se renueva cada 12 meses mientras la suscripción siga activa; si su cobro falla no se da de baja el plan. En pago único (sin token) se suma al pago inicial.
2. Los planes de débito son de clases ilimitadas (`numero_clases = 999`).
3. No se envía IVA a la pasarela (confirmar con contabilidad). La "factura" sigue siendo el PDF interno, no factura electrónica DIAN.
4. Fuera de alcance por ahora: cambio de tarjeta por el cliente y cancelación autoservicio desde la web.

## 10. Verificación de extremo a extremo

- Tests de feature con `Http::fake()`: cálculo de `tranKey`, firma del webhook (SHA-256, SHA-1, inválida), idempotencia (webhook + retorno simultáneos no duplican `per_plan`), elegibilidad (409 con plan activo), tarifas por mes, reintentos y baja, último ciclo, política de cancelación.
- Sandbox: alta de débito con tarjeta de prueba aprobada y rechazada; `suscripciones:cobrar` manual con fechas adelantadas; `pagos:sonda` resolviendo una orden pendiente con el webhook apagado.
- Revisión de `storage/logs/pagos-*.log` y de `transacciones_pago` para confirmar que no quedan `secretKey`, `tranKey` ni tokens en claro.
- Regresión del panel: venta manual, ingreso por QR, `control:diario`, histórico del cliente.
