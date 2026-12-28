# CLAUDE.md — Vitalfut Core (backend)

Sistema de gestión de la academia de fútbol **VitalFut** (Colombia). Este repositorio cumple dos papeles:

1. **Panel administrativo web** (Blade + Livewire + Jetstream) para admin, profesores y clientes.
2. **API REST** (`/api/*`, Sanctum) que consume la landing pública en Angular ubicada en `C:\projects\vitalfut-landing\`.

Idioma del dominio, de la BD y de los mensajes al usuario: **español**. Zona horaria `America/Bogota`, locale `es`, moneda COP.

## Stack

| Capa | Tecnología |
|---|---|
| Framework | Laravel 8.75 (PHP ^7.3 \| ^8.0; el dump se generó con PHP 7.4) |
| Auth | Jetstream 2 + Fortify (sesión web), Sanctum 2 (tokens API) |
| UI panel | Blade, Livewire 2, Alpine, Tailwind 3, Laravel Mix 6 |
| BD | MySQL 8 (`vitalfut.sql` es el esquema de referencia) |
| PDF / QR | barryvdh/laravel-dompdf, simplesoftwareio/simple-qrcode |
| CORS | fruitcake/laravel-cors |
| Pagos | PlacetoPay Webcheckout (Avalpay) vía `Http` (Guzzle); sin SDK |
| Entorno local | Laragon en Windows (`http://vitalfut.test`) |

## Comandos

```bash
composer install
npm install && npm run dev        # assets del panel (mix); npm run prod para producción
php artisan serve                 # o usar el vhost de Laragon
php artisan control:diario        # revisión diaria de planes + cumpleaños (ver abajo)
php artisan schedule:run          # el cron de producción dispara control:diario a las 07:00
php artisan suscripciones:cobrar  # débito automático: cobros del día y reintentos (06:00)
php artisan suscripciones:avisos  # aviso de próximo cobro y tarjeta por vencer (09:00)
php artisan pagos:sonda           # respaldo del webhook: resuelve pagos sin estado final (cada 10 min)
php artisan test                  # usa la BD `vitalfut_test`; necesita el cliente `mysql` en el PATH
```

Los tests **no** corren contra la BD de trabajo: `tests/CreatesApplication.php` aborta si el nombre de la base no termina en `_test`. La BD de pruebas se crea vacía (`CREATE DATABASE vitalfut_test`) y `migrate` carga `database/schema/mysql-schema.sql` + las migraciones posteriores. La pasarela se simula con `tests/Concerns/SimulaPlacetoPay.php`.

`GET /clear` (solo admin) limpia caché/config/vistas desde el navegador; existe porque el hosting no da acceso cómodo a consola.

## Estructura

```
app/Http/Controllers/Api/   Controladores de la API pública (Ciudad, Cliente, Plan, Checkout, webhook de PlacetoPay)
app/Services/Pagos/         Pasarela: PlacetoPay/ (cliente HTTP), CheckoutService, ProcesadorPagos, SuscripcionService, auditoría
app/Services/Ventas/        VentaPlanService: única implementación de la venta (per_plan + factura + correo)
app/Http/Controllers/       AuthController (login API) + controladores del panel
app/Http/Livewire/          Componentes del panel: Persona, PerPlanes, Ingreso, Plan, Sede, Empresa, Reportes
app/Http/Middleware/CheckRole.php   middleware `role:admin,profesor`
app/Http/Middleware/SoloSesionEnPanel.php   grupo `web`: el panel no admite tokens de la API ni al usuario de servicio
app/Console/Commands/       Revision (control:diario), CobrarSuscripciones, AvisosSuscripciones, SondaPagos
config/placetopay.php, config/pagos.php   credenciales (desde .env) y reglas de pagos
app/Models/                 Modelos Eloquent (app/Models_old/ es código muerto)
routes/api.php              API para la landing
routes/web.php              Panel, agrupado por rol
resources/views/            Blade; livewire/ para componentes; factura/ para PDFs
docs/API_EXAMPLES.md        Ejemplos de la API (ver "Diferencias con la documentación")
docs/API_PAGOS.md           Contrato de la API de pagos en línea (fuente de verdad para la landing)
docs/INTEGRACION_LANDING_PAGOS.md   Guía de cambios en la landing Angular
docs/PLAN_PASARELA_PLACETOPAY.md    Plan y hoja de ruta de la pasarela
docs/PLAN_CERTIFICACION_AVALPAY.md  Requisitos de la certificación Avalpay/PlacetoPay y cómo se cumplen
docs/PLR_Vitalfut_Comunidad_App.md  Propuesta de app móvil futura (no implementada)
vitalfut.sql                Dump de estructura completo
vitalfut_ajustes_pasarela_pagos.sql   Solo los cambios de la pasarela, para aplicar sobre una BD existente
vitalfut_ajustes_cobros_debito.sql    Descuento y pago en sede (suscripcion_cobros), para una BD que ya tiene la pasarela
database/schema/mysql-schema.sql      Esquema base congelado (anterior a la pasarela); lo carga `migrate` en una BD vacía
```

## Base de datos

**Las migraciones están incompletas**: solo cubren las tablas iniciales de 2022 y una de 2026. Tablas como `ciudades`, `planes_detalles`, `medida_*`, `sorteo*`, `torneo*`, `congelacion_planes`, `sede_user`, `pasarelas_pago`, `transacciones_pago` y varias columnas de `planes`/`sedes`/`per_planes` se crearon a mano. Para montar el proyecto se importa `vitalfut.sql` (trae registradas las migraciones, así `migrate` no repite nada). Alternativa: en una BD vacía, `php artisan migrate` carga `database/schema/mysql-schema.sql` (esquema base congelado, no editarlo) y aplica las migraciones posteriores. Si se cambia el esquema: crear la migración **y** actualizar `vitalfut.sql`; para producción (sin consola cómoda) entregar además un `.sql` de ajustes como `vitalfut_ajustes_pasarela_pagos.sql`. Sin `doctrine/dbal`: los cambios de tipo de columna van con `DB::statement`.

### Modelo de dominio

```
ciudades 1─N sedes 1─N planes 1─N planes_detalles
personas 1─1 users (users.persona_id)         users N─N sedes (sede_user)   sedes.user_id = profesor a cargo
personas 1─N per_planes N─1 planes            per_planes N─1 sedes
per_planes 1─N ingreso        (cada fila = una clase asistida)
per_planes 1─1 factura        (PDF en storage)
planes 1─N plan_tarifas                       (valor por mes del débito automático)
ordenes_pago N─1 planes                       (intento de compra web; 1─1 per_planes o suscripciones al aprobarse)
suscripciones N─1 personas / planes / tokens_pago     suscripciones 1─N suscripcion_cobros 1─N transacciones_pago
suscripciones 1─N per_planes                  (un per_plan por mes pagado)
transacciones_pago N─1 pasarelas_pago         (una fila por operación con la pasarela)
personas 1─N seguros
personas 1─N congelacion_planes
medida_sesiones 1─N medida_detalles N─1 personas
sorteo 1─N sorteo_jugadores / sorteo_equipos 1─N sorteo_equipo_jugador
torneo 1─N torneo_jugadores
```

| Tabla | Qué es | Notas |
|---|---|---|
| `personas` | Datos personales de todo el mundo (clientes y staff) | `documento` único; `direccion` y `correo` NOT NULL; `nombres`/`apellidos` máx. 25 caracteres |
| `users` | Cuenta de acceso | `rol`: `admin`, `profesor`, `recepcion`, `cliente`, `servicio` (usuario de la landing: solo API); `estado` 1/0 |
| `ciudades` | Ciudades | `codigo` único, `estado` 1/0 |
| `sedes` | Canchas/sedes | pertenece a ciudad; `user_id` profesor a cargo |
| `planes` | Catálogo de planes | `valor` (int COP), `descuento` % (0-100), `tipo_plan` `prepago` (pago único) \| `suscripcion` (débito automático), `visible_web`, `status`, `orden`; débito: `duracion_meses` (NULL = indefinido), `permanencia_meses`, `preaviso_cancelacion_dias`, `multa_cancelacion_valor`; seguro: `seguro_modo` `no_aplica\|opcional\|obligatorio`, `seguro_valor`, `seguro_dias_cobro`; `acceso_todas_sedes` |
| `planes_detalles` | Detalles del plan mostrados en la web | `icono`: clase Font Awesome 5 (`fas fa-futbol`), la landing la pinta tal cual; `tipo` (`PlanDetalle::TIPOS`) define el estilo en la tarjeta: `caracteristica` icono naranja, `beneficio` resaltado en verde, `restriccion` gris y al final |
| `per_planes` | Plan comprado por una persona (en débito automático, **un periodo mensual**) | `estado` 1 activo / 0 inactivo; `numero_clase` = clases **totales** compradas; `cantidad_plan` multiplicador; `origen` `panel\|web`; `suscripcion_id`, `orden_id` |
| `ingreso` | Asistencia a clase | `user_id` = quien registró |
| `factura` | Factura PDF de un `per_plan` | `ruta_factura` |
| `congelacion_planes` | Histórico de congelaciones | `tipo` `I` individual / `M` masivo |
| `medida_sesiones` / `medida_detalles` | Medidas corporales y tests físicos | único (`medida_sesion_id`,`persona_id`) |
| `sorteo*` | Sorteo de equipos balanceados por clasificación 1-5 | |
| `torneo*` | Torneos y jugadores inscritos | tablas en latin1 |
| `plan_tarifas` | Tramos de precio por mes de un plan | `mes_desde`, `mes_hasta` (NULL = en adelante), `valor` |
| `ordenes_pago` | Compra iniciada en la web | `uuid` público; `estado` `creada\|pendiente\|procesando\|aprobada\|rechazada\|expirada\|error`; `datos_cliente` cifrado; `condiciones` = foto del plan al crear la orden |
| `tokens_pago` | Tarjeta tokenizada por la pasarela | `token`/`subtoken` **cifrados con APP_KEY**; `estado` `activo\|invalidado\|vencido` |
| `suscripciones` | Débito automático | `estado` `activa\|en_mora\|cancelacion_programada\|cancelada\|finalizada` (`en_mora` = mensualidad rechazada **en reintento**, plan suspendido); `motivo_baja` `mora\|tarjeta_invalida\|cliente\|admin\|fin_plan`; `proximo_cobro`, `dia_cobro`, `tarifas` (foto del plan) |
| `suscripcion_cobros` | Cobro programado | `concepto` `mensualidad\|seguro\|multa`; único (`suscripcion_id`,`concepto`,`numero_ciclo`); `estado` `programado\|en_proceso\|aprobado\|fallido\|cancelado` (**`fallido` = estado FINAL**: agotó los 3 intentos o el rechazo no admite reintento; la tarjeta ya se invalidó); `intentos` (máx. 3); descuento del panel: `monto_original` (NULL = sin descuento), `descuento_motivo`, `descuento_por`; pago: `medio_pago` `tarjeta\|efectivo\|transferencia\|datafono\|otro`, `pago_referencia`, `pago_registrado_por` |
| `seguros` | Cobertura de seguro pagada | `vigente_desde` / `vigente_hasta` |
| `transacciones_pago` | Cada operación con la pasarela | `operacion` `sesion_pago\|sesion_token\|collect\|invalidate\|reverse`; `referencia` única por intento y **alfanumérica** (`VFO123AKHZ`, `…C1`, `VFS45M3I23F9A`); `request_data.initiatorIndicator` = indicador MIT/CIT enviado; sin tokens ni credenciales |
| `pasarelas_pago` | Catálogo de pasarelas | fila `placetopay`; **sin credenciales** (van en `.env`) |
| `webhooks_pasarela` / `pagos_auditoria` | Bitácoras de solo inserción | notificaciones recibidas y rastro de cada cambio de estado |

`Plan` expone accessors (no columnas): `precio_final = valor − valor·descuento/100`, `tiene_descuento`, `ahorro`.

### Reglas de negocio clave

- **Venta de plan** (`App\Services\Ventas\VentaPlanService`, usado por `Livewire/PerPlanes/Modal::guardar`, los pagos web y cada mensualidad del débito): `fecha_fin = fecha_inicio + cantidad_plan × numero_dias`; `numero_clase = cantidad_plan × numero_clases`; `total_plan = cantidad_plan × precio_final`. `registrar()` crea el `per_plan` (estado 1) y `emitirFactura()` genera el PDF en `storage/app/public/facturas/{documento}/`, guarda `factura` y encola el correo. El panel solo vende planes `prepago` con `status = 1` (validado en servidor). **El seguro solo existe en las compras por la web**: el modal "Asignar Plan" lo ignora aunque el plan lo tenga como obligatorio (no lo cobra, no va en la factura, no crea fila en `seguros` ni cobros programados); el formulario del plan lo advierte.
- **Formulario de planes** (`planes/create`, `planes/edit`, parcial `planes/_condiciones`): los campos de dinero (`data-moneda`) se muestran como `$ 149.900` y llegan así al servidor; `PlanController::normalizarDinero` los convierte a entero y deja intacto cualquier valor con decimales para que la validación lo rechace. La mensualidad es **automática** (`valor` menos `descuento`); solo si se marca "Cobrar un valor distinto al del plan" se envía `valor_mensual` (para cobros exactos que un porcentaje no da, p. ej. lista 149.900 y cobro 129.900). A eso se suman precios especiales "los primeros N meses a $X" (`promos[i][meses]`, `promos[i][valor]`); `PlanController::extraerTarifas` los convierte a los tramos de `plan_tarifas`. Sin mensualidad ni promociones no se guardan tramos y se cobra `precio_final`.
- **Una persona, un plan** (`ElegibilidadService`): no se vende si la persona tiene un `per_plan` activo, una suscripción vigente o una orden de pago en curso. Aplica al panel y a la web.
- **Débito automático** (`SuscripcionService`): la tarjeta se tokeniza una vez y el backend cobra cada mes con `collect`. Cada mensualidad aprobada cierra el `per_plan` anterior y abre el del nuevo periodo, con el valor del mes según `plan_tarifas`. Las condiciones (precios por mes, duración, permanencia, preaviso, multa y seguro) se copian a `ordenes_pago.condiciones` **al crear la orden** y de ahí a la suscripción al activarla: editar el plan no afecta ni a los débitos activos ni a una orden que el cliente está pagando en ese momento. Al cobrar el último mes (`duracion_meses`) se invalida el token. El seguro se cobra aparte a los `seguro_dias_cobro` días; un rechazo suyo no suspende el plan mientras quedan intentos.
- **Cobro rechazado (reglas de la certificación Avalpay; no relajarlas)**: **máximo 3 intentos por cobro**, **uno cada 3 días** (`pagos.reintentos_max`, tope 3 aunque el `.env` diga más; `pagos.reintento_intervalo_dias`: día 0, 3 y 6). El "cobrar ahora" del panel **cuenta** dentro de los 3. Al **primer** rechazo de una mensualidad el plan se suspende (`per_plan.estado = 0`, suscripción `en_mora`) y la tarjeta sigue inscrita mientras queden intentos. El rechazo es **definitivo** al tercer intento o al **primero** si el motivo no es recuperable (tarjeta robada, perdida, vencida, bloqueada, cancelada, inválida, con retención: `CodigosRechazo::esNoRecuperable`, por código —`pagos.rechazos_no_recuperables`— y por el texto de la pasarela). En un rechazo definitivo (`SuscripcionService::cobroFallido`) el cobro queda `fallido` (**estado final**: no se cobra, no se recibe en sede, no admite descuento) y **el token se invalida en la pasarela**:
  - mensualidad, o cualquier concepto con el débito ya `en_mora` → `darDeBaja` (`motivo_baja` `mora` o `tarjeta_invalida`): débito `cancelada`, el cliente se reinscribe por la web;
  - seguro o multa con el mes pagado → `terminarAlFinDelPeriodo`: sin más cobros, débito `cancelacion_programada` y **el plan sigue hasta el final del periodo ya pagado**.

  En mora la persona no puede comprar otro plan (`ElegibilidadService`) y el registro de ingreso avisa "plan suspendido". Respaldos: `pagos:sonda` invalida todo token activo sin nada por cobrar (`reintentarInvalidaciones`) y `suscripciones:cobrar` da de baja cualquier débito vigente con una mensualidad `fallido` (`finalizarVencidas`).
- **Pago tardío**: el periodo conserva sus fechas originales (los días de mora no se reponen). Excepción (`SuscripcionService::abrirNuevoPeriodo`): si se paga cuando ese mes ya pasó completo (`hoy >= periodo_hasta`), el periodo arranca el día del pago y `dia_cobro` se mueve a esa fecha, para no vender un mes ya vencido ni cobrar la cuota siguiente de inmediato. Sin tarjeta activa no se programa la cuota siguiente (`programarSiguienteMensualidad`): el débito termina al final de ese periodo.
- **Pago recibido en sede** (`SuscripcionService::registrarPagoManual`): el cliente paga en efectivo, transferencia o datáfono; el cobro vencido y `programado` (el del día o uno en reintento; **nunca** uno `fallido`) queda `aprobado` con `medio_pago` y quién lo registró, **sin transacción en la pasarela**, y el ciclo sigue igual que con un cobro aprobado (periodo nuevo, factura, siguiente mensualidad programada a la tarjeta). No se reciben pagos de cobros que aún no vencen ni de uno `en_proceso`.
- **Descuento a la mensualidad pendiente** (`SuscripcionService::aplicarDescuento`): cambia el `monto` de **ese** cobro (porcentaje o pesos), guardando `monto_original`, motivo y usuario; el mes siguiente vuelve a `plan_tarifas`. Solo baja el valor (mínimo `pagos.cobro_minimo`), nunca lo sube; se puede aplicar antes del vencimiento y retirar. Avisa al cliente por correo.
- **Auditoría del débito**: cobrar, recibir un pago, descuento, cancelar y congelar quedan en `pagos_auditoria` con `origen = admin`, `user_id` e IP (el punto de entrada llama `AuditoriaPagos::contexto('admin', $ip)`). Se consulta en `/suscripciones/auditoria` (filtros por usuario, acción, origen, fechas) y en el detalle de cada débito. Una acción nueva del módulo debe registrar su evento y añadirlo a `SuscripcionController::EVENTOS`.
- **Cancelación** (`PoliticaCancelacion`): efectiva tras `preaviso_cancelacion_dias`; se cobran las mensualidades anteriores a esa fecha; multa (`multa_cancelacion_valor`, hoy 0) si se cancela dentro de la permanencia. Con una mensualidad en mora: sin preaviso se anula y el débito termina; con preaviso sigue en reintento y, si se agotan los 3 intentos, el débito se da de baja como cualquier otro. **Multa**: es un cobro `multa` con fecha del día de la cancelación, a la tarjeta inscrita (o recibido en sede); el correo de cancelación la anuncia; no tiene factura ni admite descuento. **Sobrevive al cierre del débito** (`finalizarVencidas` no la anula ni invalida el token mientras esté pendiente): se sigue intentando hasta 3 veces aunque el servicio ya haya terminado, y el token se libera al pagarse o al quedar `fallido`. Sí se anula si el débito se da de baja por un rechazo definitivo (`darDeBaja`), porque ahí la tarjeta se invalida. La baja inmediata del panel no genera multa.
- **Clases restantes** = `per_planes.numero_clase − COUNT(ingreso)`. No hay contador almacenado.
- **Ingreso a clase** (`Livewire/Ingreso/Ingreso` y `QrScanner`): busca por documento un `per_plan` con estado 1 y registra una fila en `ingreso`.
- **`control:diario`** (07:00 Bogotá): por cada `per_plan` activo avisa por correo si vence hoy o si queda 1 clase, y lo pasa a `estado = 0` si la fecha venció o las clases se agotaron. **No** expira por fecha los `per_plan` de una suscripción que sigue cobrando (la renovación o la suspensión por mora la decide `suscripciones:cobrar`, que corre a las 06:00). Además envía el resumen de cumpleaños del día. La copia a administración sale de `config('pagos.correo_admin')`.
- **Congelación** (`CongelacionPlanesController@store`): suma los días congelados a `fecha_fin` de un plan (`I`) o de todos los activos (`M`) y deja registro. Los días se calculan **en el servidor** como `fecha_fin − fecha_inicio` (1 a 365); el campo `diferencia` que envía el navegador se ignora. En débito automático (`SuscripcionService::desplazarPorCongelacion`) corre los mismos días: `proximo_cobro`, el día de cobro y la mensualidad programada; el **primer cobro del seguro** si aún no se ha intentado; y la **permanencia** (`permanencia_hasta`) si todavía no se ha cumplido. No corre la renovación anual del seguro, que va atada al vencimiento de la cobertura ya pagada (`seguros.vigente_hasta`). **No se congela** un débito con un cobro en curso (`SuscripcionService::motivoNoCongelable`): en mora (además su plan ya está suspendido, así que la congelación ni lo encuentra activo), enviado a la pasarela sin respuesta, o con cancelación registrada y cobro pendiente. En la individual se rechaza con 422 y el motivo; en la masiva esos planes se omiten, se congela el resto y la respuesta los lista en `omitidos`.
- **Eliminar un plan asignado** (`Livewire/PerPlanes/Editar::eliminar`, solo admin): borra el `per_plan` con su `factura` y sus `ingreso` en una transacción. Si se pagó por la web, las filas de `transacciones_pago`, `ordenes_pago` y `suscripcion_cobros` **se conservan** y solo se les pone `per_plan_id = NULL` (sus llaves foráneas impiden borrar el plan si no); queda el evento `plan_eliminado` en `pagos_auditoria`. Eliminar el plan no devuelve el dinero. **No se elimina** el periodo de un débito automático vigente: primero se cancela el débito.
- **Solapamiento de fechas** (verify-plan): `fecha_inicio <= fin_solicitado AND fecha_fin >= inicio_solicitado`.

## Roles y rutas del panel (`routes/web.php`)

Todas bajo `auth:sanctum` + `verified`; el rol se controla con `role:` (`CheckRole`, aborta con 403).

| Rol | Acceso |
|---|---|
| todos | `/` dashboard |
| `cliente` | `/persona/historico`, `/mis-medidas` |
| `admin`, `profesor` | personas, ingreso (+ escáner QR), reportes, medidas, torneos, sorteos |
| `admin` | empresa, ciudades, sedes, planes (+ detalles, tarifas, seguro), tablero, usuarios, congelación, débito automático (`/suscripciones`: cobrar, recibir pago en sede, descuento, cancelar; `/suscripciones/auditoria`), pagos web (`/pagos-web`), `/clear` |

El rol `recepcion` existe como constante en `User` pero ninguna ruta lo usa.

El rol `servicio` (`User::ROL_SERVICIO`) es el del usuario con que la landing hace login en la API. Su contraseña es pública (va en el JavaScript de la landing), así que **no entra al panel**: el formulario de login lo rechaza (`FortifyServiceProvider`) y el middleware `SoloSesionEnPanel` (grupo `web`) devuelve 403 a cualquier petición con `Authorization: Bearer` —de cualquier usuario— y a una sesión de ese rol. Las rutas web siguen bajo `auth:sanctum`, pero un token de la API ya no sirve en ellas. **En producción el usuario de servicio debe tener `rol = 'servicio'`, nunca `admin`** (ver `docs/PLAN_CERTIFICACION_AVALPAY.md` B12).

Patrón habitual del panel: vista Blade + endpoint `.../getData` que devuelve JSON para DataTables; los CRUD nuevos (ciudades, sedes, planes) usan `Route::resource`, los antiguos usan Livewire con modales.

## API para la landing Angular (`routes/api.php`)

Base: `{APP_URL}/api`. Middleware `api` → `throttle:api` = **60 req/min** por usuario + IP (la landing comparte un usuario de servicio). Los endpoints de checkout tienen límites propios por IP y por documento (`RouteServiceProvider`). Respuestas con forma `{ success, data | message | errors }` (excepto login, staff y `/user`).

| Método | Ruta | Auth | Controlador | Uso en la landing |
|---|---|---|---|---|
| POST | `/login` | pública | `AuthController@login` | Sí, al arrancar la app |
| GET | `/ciudades` | pública | `Api\CiudadApiController@getCiudades` | Sí (selector de ciudad) |
| GET | `/user` | Sanctum | closure | No |
| POST | `/logout` | Sanctum | `AuthController@logout` | No (solo borra el token local) |
| GET | `/staff` | Sanctum | `UserController@getStaff` | Sí (sección staff del home) |
| GET | `/cliente/{documento}` | Sanctum | `Api\ClienteApiController@getByDocumento` | Sí (checkout, paso 1) |
| POST | `/verify-plan` | Sanctum | `Api\PlanApiController@verifyPlan` | Servicio escrito, **no se llama** |
| GET | `/planes/visibles` | Sanctum | `Api\PlanApiController@getPlanesVisibles` | Servicio escrito, **no se llama** |
| GET | `/ciudades/{ciudadId}/planes` | Sanctum | `Api\CiudadApiController@getPlanesByCiudad` | Sí (planes por ciudad) |
| POST | `/checkout/cliente` | Sanctum | `Api\CheckoutApiController@cliente` | Sí (checkout, paso 1; reemplaza `/cliente/{documento}`) |
| POST | `/checkout/ordenes` | Sanctum | `Api\CheckoutApiController@crearOrden` | Sí (crea la orden y redirige a la pasarela) |
| GET | `/checkout/ordenes/{uuid}` | Sanctum | `Api\CheckoutApiController@estadoOrden` | Sí (página de resultado) |
| GET | `/comercio` | Sanctum | `Api\CheckoutApiController@comercio` | Razón social, NIT y contacto (tabla `empresa`) para textos legales y avisos |
| POST | `/webhooks/placetopay` | pública (firma) | `Api\PlacetoPayWebhookController@recibir` | No (la llama PlacetoPay) |

Detalles que no son obvios:

- **Login**: body `{ email, password }` donde `password` viaja en **Base64** (`base64_decode` en el servidor). Devuelve `{ token, user: { name, email, rol } }`; el token se llama `vital-token` y vence a los `SANCTUM_EXPIRATION` minutos (720; la landing pide otro sola ante un 401). Valida las credenciales **sin abrir sesión web** y exige `estado = 1`. Cada login crea un token nuevo en `personal_access_tokens` y borra los ya vencidos de ese usuario; **no** borra los vigentes, porque todos los visitantes comparten el usuario de servicio.
- **`/cliente/{documento}`** (obsoleto): solo dígitos, máx. 20; hace join con `users` y exige `rol = 'cliente'`. Ya solo devuelve nombre y contacto **enmascarado** (antes exponía dirección, teléfono y correo de cualquier cédula).
- **Checkout** (detalle en `docs/API_PAGOS.md`): el servidor calcula precio, fechas, sede y URL de retorno a partir de `plan_id`; en pago único `fecha_inicio` va de hoy a **un mes después** (`CrearOrdenRequest::MESES_MAX_INICIO`, mismo valor que `MESES_MAX_INICIO` en la landing); exige cabecera `Idempotency-Key`; no devuelve datos personales. Valida el documento según su tipo, nombres solo con letras y celular `^3[0-9]{9}$` (`CrearOrdenRequest`). Con un pago en curso, el 409 `pago_pendiente` y `POST /checkout/cliente` traen `pago_pendiente {referencia, monto, moneda, fecha}`, `contacto` y el mensaje con la plantilla de la pasarela; la orden trae `contacto` y `detalle_estado` (`cancelada_por_usuario`). Los datos del comercio salen de `ComercioPresenter` (tabla `empresa`). Una orden solo se aprueba consultando la sesión en PlacetoPay (`ProcesadorPagos::resolverOrden`), la dispare el webhook, la página de resultado o la sonda.
- **`/verify-plan`**: `fecha_inicio >= hoy`, `fecha_fin > fecha_inicio`; busca la persona sin filtrar por rol.
- **`/staff`**: `{ members: [{ id, name, profile_photo_path }] }`. El primer miembro está fijo en el código con foto en `{APP_URL}/assets/img/vitalfut/...`; el resto son `users` con rol `profesor` y estado 1.
- **`/ciudades/{id}/planes`**: filtra `visible_web = 1`, `status = 1` y los tipos de `config('pagos.tipos_web')` (en uso: `PAGOS_TIPOS_WEB=suscripcion,prepago`, que muestra y permite pagar débito automático y pago único; si la variable falta se asume solo `suscripcion`; un mismo ajuste controla mostrar y pagar, ver `docs/API_PAGOS.md`). Ordena por `orden`, luego `valor`. La forma del plan sale de `PlanPresenter`; en débito automático `precio_final`, `tiene_descuento`, `ahorro` y `descuento` reflejan la mensualidad que realmente se cobra frente al precio de lista.
- **CORS** (`config/cors.php`): orígenes `http://localhost:4200`, `https://vitalfutclub.com`, `https://www.vitalfutclub.com`, `http://localhost:8100`; `supports_credentials = true`. Un origen nuevo hay que añadirlo aquí.

### Qué planes muestra y vende la web (`PAGOS_TIPOS_WEB`)

Valor en uso: **`PAGOS_TIPOS_WEB=suscripcion,prepago`** (en `.env`; se lee en `config/pagos.php` como `pagos.tipos_web`). La landing muestra y permite pagar en línea los planes de débito automático **y** los de pago único.

Un plan sale en `GET /ciudades/{id}/planes` y se acepta en `POST /checkout/ordenes` solo si cumple las tres condiciones:

| Condición | Dónde se controla |
|---|---|
| Su `tipo_plan` está en `PAGOS_TIPOS_WEB` | `.env` del backend |
| `visible_web = 1` | Panel → Planes ("Visible en página web") |
| `status = 1` | Panel → Planes |

| Valor de `PAGOS_TIPOS_WEB` | Efecto |
|---|---|
| `suscripcion,prepago` | Débito automático y pago único (**en uso**) |
| `suscripcion` | Solo débito automático; los de pago único desaparecen de la web y su compra responde 422 `plan_no_disponible` |
| `prepago` | Solo pago único |

- Un mismo ajuste controla mostrar y pagar: no existe "visible en la web pero sin pago en línea". Para ocultar un plan concreto, desmarcar "Visible en página web" en ese plan.
- **Si la variable falta en el `.env` se asume solo `suscripcion`**: al desplegar hay que definirla, o los planes de pago único dejan de salir en la landing.
- Tras cambiarla: `php artisan config:clear` (o `GET /clear` desde el panel).
- No afecta al panel: el modal "Asignar Plan" siempre vende los planes de pago único activos.
- En los tests el valor está fijo en `suscripcion` (`phpunit.xml`), sin importar el `.env` local; los tests que necesitan pago único lo activan con `config(['pagos.tipos_web' => [...]])`.

### Diferencias entre `docs/API_EXAMPLES.md` y el código

- El documento dice que todos los endpoints requieren token; `/login` y `/ciudades` son públicos.
- No documenta `/login`, `/logout`, `/staff` ni `/user`.
- Los ejemplos usan `"tipo": "premium"` en detalles; el enum real es `beneficio|restriccion|caracteristica`.
- La base URL de ejemplo es `http://localhost/api`; en local es `http://vitalfut.test/api`.

## La landing Angular (`C:\projects\vitalfut-landing\`)

Angular 18 con NgModules (plantilla "ng-outstock" adaptada), Bootstrap 5, GSAP, Swiper, ngx-toastr, EmailJS para el formulario de contacto. Build a `dist/vital-fut`, desplegada como SPA estática con `.htaccess` (dominio `vitalfutclub.com`).

| Pieza | Ubicación | Qué hace |
|---|---|---|
| Config | `src/environments/enviroments.prod.ts` (nombre con errata, único archivo de entorno) | `apiUrl`, `urlMultimedia` (URL del panel) y credenciales del usuario de servicio |
| Arranque | `src/app/app.component.ts` | Si no hay token, hace login con el usuario de servicio |
| Interceptor | `src/app/interceptors/auth.interceptor.ts` | Añade `Authorization: Bearer` desde `sessionStorage['token']`, salvo en `/login` |
| `AuthService` | `src/app/home/service/auth/` | Login con contraseña en `btoa()` |
| `PlanesService` | `src/app/shared/services/planes.service.ts` | Ciudades, planes por ciudad, cliente por documento, verify-plan |
| `StaffService` | `src/app/home/service/staff/` | `/staff` |
| `CheckoutService` | `src/app/shared/services/checkout.service.ts` | Estado del checkout en `localStorage['vitalfut_checkout_data']` |
| `SedesService` | `src/app/home/service/sedes/` | Lee `assets/data/sedes.json` (**no** usa el backend) |
| Tipos | `src/app/shared/types/plan-detail.ts`, `ciudad.ts` | Espejo de las respuestas de la API |

Rutas: `/home`, `/home/sede/:id`, `/home/torneos`, `/planes`, `/planes/plan-checkout`. `/login` redirige fuera de Angular al panel (`urlMultimedia`).

### Flujo de compra actual

1. `/planes` → `GET /ciudades` → el usuario elige ciudad → `GET /ciudades/{id}/planes`.
2. Elige plan → `/planes/plan-checkout`, pasos `documento → datos-cliente → fecha-inicio → confirmacion`.
3. Paso documento: `POST /checkout/cliente`. Si existe salta los datos personales; si no, los pide (solo viven en el navegador hasta crear la orden). Si no puede comprar muestra el motivo (con un pago pendiente: referencia, valor y contacto).
4. Confirmación: tres casillas de consentimiento, `POST /checkout/ordenes` con `Idempotency-Key` y control de doble clic; redirige a `process_url` (solo a hosts permitidos de la pasarela).
5. Retorno: `/planes/resultado/:orden` consulta `GET /checkout/ordenes/{uuid}` de forma periódica y muestra el resumen.

La landing **ya no** termina en WhatsApp (commits `687144f`, `08bfbc1` y `3a52d50` de su repositorio).

### Venta en línea: estado

- **Backend listo**: checkout, webhook, sonda, débito automático, seguro, cancelación, panel de administración, auditoría y las reglas de la certificación Avalpay (ver `docs/API_PAGOS.md` y `docs/PLAN_CERTIFICACION_AVALPAY.md`).
- **Landing integrada**: consume el checkout y tiene la página de resultado. Lo que le falta para certificar está en su `PLAN_CERTIFICACION_AVALPAY.md` (logo de Avalpay, preguntas frecuentes, textos legales aprobados, host de producción).
- **Falta con Avalpay/PlacetoPay**: registrar la URL del webhook (`{APP_URL}/api/webhooks/placetopay`), confirmar firma SHA-256, confirmar los códigos de rechazo no recuperables y los indicadores MIT/CIT, credenciales de producción y la certificación.
- **Fuera de alcance por ahora**: cambio de tarjeta por el cliente, cancelación autoservicio y factura electrónica DIAN.

### Contrato compartido

Un cambio en la forma de las respuestas de `Api\*Controller` obliga a actualizar `plan-detail.ts` / `ciudad.ts` y los componentes de `src/app/pages/planes/`. Las sedes de la landing (ids UUID en `sedes.json`) no están enlazadas con `sedes.id` del backend; el único vínculo real es `plan.sede` que llega en la API.

## Precauciones al editar

- **Nombre del modelo `PerPLanes`**: el archivo es `app/Models/PerPLanes.php` pero el código lo referencia también como `PerPlanes` y `Perplanes`. En Windows funciona; en Linux el autoload PSR-4 distingue mayúsculas. Usar siempre `PerPLanes` en código nuevo y no renombrar el archivo sin revisar todas las referencias.
- `PerPLanes::getClasesRestantesAttribute` usa `$this->plan`, pero la relación se llama `planes`; además trata `numero_clase` como clases usadas. No usar ese accessor: calcular con el conteo de `ingreso`.
- **PHP 7.4 en local y en el dump**: no usar sintaxis de PHP 8 (enums, `match`, promoción de propiedades en el constructor, `?->`).
- **Pagos**: el `secret_key` solo vive en `.env`; nunca en BD, logs ni en la landing. Los tokens de tarjeta se guardan cifrados con `APP_KEY`: **cambiar `APP_KEY` deja inservibles los débitos activos**. Todo lo que se guarde o se escriba en logs sobre la pasarela pasa por `App\Services\Pagos\Redactor`.
- **Pagos (certificación)**: máximo 3 intentos por cobro y token invalidado al tercer rechazo, o al primero si no es recuperable (ver "Cobro rechazado"). **No** volver a dejar un cobro `fallido` como "pendiente", no permitir un cuarto intento desde el panel ni quitar `darDeBaja`/`invalidarToken` del rechazo definitivo: la pasarela no responde por las sanciones de las marcas. `fallido` es un estado final; "pendiente" = `SuscripcionCobro::ESTADOS_PENDIENTES` = solo `programado`.
- **Pagos (certificación)**: la referencia que va a la pasarela es alfanumérica de máximo 32 (`PlacetoPayClient::PATRON_REFERENCIA`; sin guiones ni otros símbolos) y la que devuelve debe ser la misma que se guardó: si no coincide, el resultado no se aplica (`RegistroTransacciones::referenciaCoincide`). Toda sesión y todo cobro con token llevan su indicador MIT/CIT (`placetopay.indicadores`, `metadata.initiatorIndicator` en la raíz); una operación nueva con la pasarela debe definir el suyo.
- **Pagos**: cobrar con tarjeta, recibir un pago en sede y aplicar un descuento usan el mismo candado (`Cache::lock('pagos:cobro:{id}')`) para que nunca se crucen entre sí ni con el cron.
- **Pagos**: un error de red en un cobro con token **no** es un rechazo (el cargo pudo hacerse): el cobro queda `en_proceso` y se reenvía la misma referencia con el mismo indicador MIT/CIT; no generar una referencia nueva para reintentar por timeout, y ese reenvío no cuenta como intento.
- **Pagos**: no aprobar nada a partir del cuerpo del webhook ni de parámetros del navegador; siempre `ProcesadorPagos::resolverOrden`.
- **Pagos**: la pasarela devuelve los rechazos solo como código (p. ej. `51`). `RegistroTransacciones::aplicarRespuesta` guarda el código en `transacciones_pago.razon` y un texto claro en `mensaje` usando `App\Services\Pagos\CodigosRechazo` (fraude, pérdida o robo salen con un texto genérico). Para un código nuevo, agregarlo a `CodigosRechazo::MENSAJES`, sin punto final; si además la tarjeta no debe reintentarse, a `PAGOS_RECHAZOS_NO_RECUPERABLES`.
- `Factura`, `Ingreso`, `Sorteo*`, `Torneo*` y `SedeUser` no definen `$fillable`: se guardan asignando propiedades, no con `create()`.
- Muchas acciones destructivas del panel son rutas `GET` (`/torneo/delete/{id}`, `/users/delete/{id}`, ...). Mantener el patrón existente salvo que se pida refactorizar.
- Los correos se envían con `Mail::...->queue()`; con `QUEUE_CONNECTION=sync` salen en la misma petición. En pagos, un fallo de correo o de PDF nunca revierte el pago (se registra en el log `pagos`).
- `control:diario` hace `DB::reconnect()` solo fuera de una transacción (los tests corren dentro de una).
- **Rastro de los cron**: el programador descarta la salida de consola, así que cada comando programado escribe su resumen en un log **aunque no haya nada que procesar** (si un día falta la línea, el cron no corrió). `suscripciones:cobrar`, `suscripciones:avisos` y `pagos:sonda` (una línea cada 10 min) van al log `pagos` (`storage/logs/pagos-AAAA-MM-DD.log`, 180 días); `control:diario` va a `storage/logs/laravel.log`. Un comando programado nuevo debe hacer lo mismo.
- El CSS del panel (`public/css/app.css`) está purgado: una clase de Tailwind que no exista ya en el archivo no se pinta hasta correr `npm run dev`/`prod`.
- El usuario de servicio de la landing y su contraseña quedan dentro del bundle JS público. Cualquier endpoint bajo `auth:sanctum` de `routes/api.php` es, en la práctica, accesible por cualquiera: no exponer ahí datos sensibles ni operaciones de escritura sin una validación adicional. Ese usuario lleva `rol = 'servicio'`; no quitar `SoloSesionEnPanel` del grupo `web` ni usar `Auth::attempt` en el login de la API.
- No commitear `.env`. No copiar credenciales del `environment` de Angular a este repositorio.
- Mensajes de commit del repo: `feat(descripcion en español)` / `fix(...)`.
