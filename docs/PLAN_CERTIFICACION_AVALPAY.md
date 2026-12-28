# Plan: certificación Avalpay/PlacetoPay — tokenización, rechazos y brechas de front y back

**Estado:** plan aprobado el 23-12-2026. **Backend implementado el 24-12-2026** (B1–B12, con sus tests; `php artisan test` en verde). Falta lo que no es código de este repositorio: aplicar B12 en producción, la landing (sección 4), la evidencia en sandbox y los pendientes de la sección 7. Lo que cambió respecto al plan aprobado está en la sección 8.
**Fuentes:** correo de Avalpay del 23-12-2026 ("Proceso de implementación pasarela AVALPAY", analista de implementación) y "Guía de certificación WC" v1.1 (febrero 2025).
**Plan de la landing:** `C:\projects\vitalfut-landing\PLAN_CERTIFICACION_AVALPAY.md`.

## 1. Contexto

Avalpay definió qué va a validar en la certificación del flujo de **tokenización + cobro con token (collect)**. Al comparar con el código aparecen tres problemas:

1. **El commit `8c4c8c2` rompió una regla obligatoria.** Tras el tercer rechazo la tarjeta sigue inscrita, el cobro queda `fallido` "pendiente" y el panel puede cobrarla un 4.º, 5.º… intento (`PanelSuscripcionesTest` afirma `intentos === 4`). La certificación exige máximo 3 intentos e invalidar el token al tercero; de lo contrario "la pasarela no se hace responsable de multas o sanciones impuestas por las marcas".
2. **No existe la distinción recuperable / no recuperable.** Una tarjeta robada, perdida, vencida o bloqueada debe invalidarse al primer rechazo, sin reintentos.
3. **Faltan requisitos nuevos:** indicador MIT/CIT (`metadata.initiatorIndicator`), mensaje de pago pendiente con referencia y contacto, validaciones por tipo de documento, referencia alfanumérica, resumen completo en los estados no aprobados, logo de Avalpay y preguntas frecuentes.

**La documentación del repo está desactualizada respecto a la landing.** `CLAUDE.md` y `docs/PLAN_PASARELA_PLACETOPAY.md` dicen que la landing termina la compra en WhatsApp. No es así: desde los commits `687144f`, `08bfbc1` y `3a52d50` la landing crea la orden, redirige a `process_url`, envía `Idempotency-Key`, tiene la página `/planes/resultado/:orden` con consulta periódica, tres casillas de consentimiento y control de doble clic. Lo que le falta es acotado (sección 4).

### Decisiones confirmadas (23-12-2026)

| Tema | Decisión |
|---|---|
| Mensualidad: 3.er rechazo recuperable, o 1.er rechazo no recuperable | **Baja total, como antes del commit `8c4c8c2`**: token invalidado en la pasarela, débito `cancelada`, el cliente se reinscribe por la web |
| Antes del 3.er rechazo | **Se mantiene lo actual**: plan suspendido desde el 1.er rechazo, intentos los días 0, 3 y 6 |
| Seguro (o multa): 3 rechazos, o rechazo no recuperable | Token invalidado; **el plan termina al final del mes ya pagado** |
| Pago en sede, descuento y "cobrar ahora" del panel | Se conservan **solo mientras el cobro está en reintento**; "cobrar ahora" cuenta dentro de los 3 intentos |

## 2. Estado frente a la certificación

| Requisito | Hoy | Acción |
|---|---|---|
| Resumen al volver (aprobado): referencia, estado, valor, fecha | Cumple | — |
| Resumen al volver (cancelado / rechazado / pendiente) | Parcial: la landing no muestra fecha ni valor | L1 |
| Referencia del collect = referencia guardada en BD | Cumple al enviar; no se valida la que devuelve la pasarela | B4 |
| Indicador MIT/CIT | **Falta** | B3 |
| Cancelar la suscripción + `instrument/invalidate` | Cumple (panel admin) | B2 (barrido de respaldo) |
| Máximo 3 intentos e invalidar al tercero | **Incumple** | B1, B2 |
| Invalidación inmediata en rechazos no recuperables | **Falta** | B1, B2 |
| Expiración de la sesión entre 10 y 30 min | Cumple con 20; la configuración admite 5 | B8 |
| Consulta de la sesión al retornar; collect final sin re-consultar | Cumple | — |
| Control de doble clic en el botón de pago | Cumple (landing, cuatro capas) | — |
| Pago pendiente: mensaje con referencia, valor y contacto | **Falta** | B5, L2 |
| Referencia alfanumérica de máximo 32 caracteres | Parcial: lleva guiones | B4 |
| Validación de campos (nombre, documento por tipo, celular, correo) | Parcial | B6, L3 |
| IP y user agent del usuario final | Parcial: el cron envía `127.0.0.1` | B7 |
| Webhook con firma + sonda | Cumple (sonda cada 10 min) | Informar al analista |
| Logo de Avalpay en el resumen previo; T&C y política de datos aceptados | Parcial: sin logo; textos "en revisión" | L4, L6 |
| Preguntas frecuentes con mención a Avalpay | **Falta** | L5 |
| Histórico de transacciones (recomendado) | Solo en el panel admin | B10 |
| PSE (ya habilitado por el banco) | Parcial: un rechazo tardío no avisa al cliente | B9, L7 |
| Impuestos, reverso, credenciales en `.env`, logs sin secretos | Cumple | Informar el reverso automático |

## 3. Backend

Sin cambios de esquema: `suscripciones.motivo_baja` es `varchar(30)` y no se necesitan columnas nuevas. PHP 7.4 (sin sintaxis de PHP 8).

### B1. Clasificación de rechazos — `app/Services/Pagos/CodigosRechazo.php`

- Nuevo `esNoRecuperable(?string $razon, ?string $mensajeCrudo = null): bool`:
  - primero por **código**: lista en `config('pagos.rechazos_no_recuperables')` (env `PAGOS_RECHAZOS_NO_RECUPERABLES`, editable sin desplegar);
  - respaldo por **texto** de la pasarela (la guía pide basarse en el motivo recibido): patrones `robada`, `perdida`, `vencida`, `bloqueada`, `cancelada`, `inválida` cuando el texto habla de la tarjeta, y `retención|retener|capturar`, `uso restringido` siempre (sección 8, punto 6).
- Lista inicial de códigos: `04, 07, 14, 15, 33, 34, 36, 41, 43, 54, 59, 62, 78`. `51` (fondos insuficientes) y los demás son recuperables.
  - **Es una aproximación por el significado ISO 8583 de cada código.** La tabla oficial de PlacetoPay no está accesible públicamente; hay que confirmarla con Avalpay (sección 7) antes de certificar.
- `SuscripcionService::aplicarResultado` calcula la clasificación con el mensaje crudo de `RespuestaPasarela`, antes de que `RegistroTransacciones::aplicarRespuesta` lo traduzca, y la pasa a `cobroRechazado`.

Motivos que Avalpay exige tratar como no recuperables: tarjeta vencida con orden de retención; bloqueada o cancelada; vencida; robada; inválida; perdida; bloqueada en el archivo de tarjetas de uso restringido; tipo de tarjeta inválida; bloqueada retener/capturar.

### B2. Camino del rechazo — `app/Services/Pagos/SuscripcionService.php`

`cobroRechazado($cobro, $transaccion, bool $noRecuperable)`:

- `$definitivo = $noRecuperable || $cobro->intentos >= config('pagos.reintentos_max')`.
- **No definitivo** (igual que hoy): cobro `programado` con `proximo_intento` a 3 días; si es mensualidad, `suspenderPlan`. El correo pasa a decir "intento N de 3… si los 3 fallan daremos de baja el plan y eliminaremos tu tarjeta". Se añade aviso al cliente también en los rechazos del seguro (hoy no recibe ninguno).
- **Definitivo**: cobro `fallido`, que vuelve a ser un estado **final**; auditoría `fallido` con `razon`, `intento` y `no_recuperable`. Después:
  - mensualidad, o cualquier concepto con el débito ya `en_mora` → `darDeBaja($suscripcion, BAJA_MORA | BAJA_TARJETA, …)`;
  - seguro o multa con el mes pagado → nuevo `terminarAlFinDelPeriodo()`: `invalidarToken`, cancela los cobros `programado`, deja el débito en `cancelacion_programada` con su `motivo_baja` y reutiliza `cerrarCobros($suscripcion, $proximo_cobro)`. `finalizarVencidas` y `control:diario` cierran cuando vence el periodo. Correo al cliente (hasta qué fecha entrena) y a administración.

Cambios de apoyo:

- `Suscripcion`: nueva `BAJA_TARJETA = 'tarjeta_invalida'`; `BAJA_MORA` vuelve a usarse.
- `SuscripcionCobro::ESTADOS_PENDIENTES` pasa a `[programado]`. Se conserva la constante: los usos en `cancelar`, `finalizarVencidas`, `motivoNoCongelable`, `motivoNoGestionable` y `suscripciones/show.blade.php` quedan correctos sin tocarlos.
- `darDeBaja`: el correo depende del motivo. Mora: "después de 3 intentos no fue posible cobrar… eliminamos los datos de tu tarjeta. Puedes inscribirte de nuevo". Tarjeta: texto genérico, sin detallar robo o pérdida (mismo criterio de `CodigosRechazo`).
- `procesarCobro`: ya no cobra un `fallido`. Guarda dura: con `intentos >= reintentos_max` no se envía nada a la pasarela. `$manual` queda solo para la auditoría.
- `programarSiguienteMensualidad`: sin token activo no programa y llama `cerrarCobros`. Evita que un débito sin tarjeta quede con acceso indefinido.
- **Barrido de respaldo**, para cuando la pasarela no responde al invalidar:
  - `reintentarInvalidaciones` (sonda) amplía su criterio a "token activo sin nada por cobrar": sin orden abierta y sin suscripción con `proximo_cobro` o cobros `programado` / `en_proceso`. Hoy solo cubre tokens sin suscripción vigente.
  - `finalizarVencidas` reemplaza la rama `canceladasSinPago` por una reconciliación: suscripción vigente con mensualidad `fallido` y sin cobro `en_proceso` → `darDeBaja(BAJA_MORA)`. Cubre una caída a mitad del proceso y los registros `en_mora + fallido` que la lógica actual haya dejado en local o en sandbox.
- El alta no cambia: si el primer collect se rechaza, el token se invalida de inmediato (`ProcesadorPagos::continuarPrimerCobro`).

Caso borde a cubrir con test: un cobro `en_proceso` que se aprueba cuando el token ya fue invalidado por otro cobro. El periodo se abre, pero no se programa la cuota siguiente.

Panel — `SuscripcionController::reintentarCobro`, `resources/views/suscripciones/show.blade.php`, `index.blade.php`:

- "Cobrar ahora" solo sobre un cobro `programado` vencido. Muestra "Intento N de 3" y pide confirmación en el último ("si se rechaza se da de baja el débito y se elimina la tarjeta").
- Se retiran los textos "la tarjeta sigue inscrita" y "cobra de nuevo cuando el cliente confirme". Un cobro `fallido` muestra la baja y su motivo.
- `SuscripcionController::EVENTOS`: añadir `fin_por_tarjeta` y `referencia_no_coincide`.

### B3. Indicador MIT/CIT — `app/Services/Pagos/PlacetoPay/PlacetoPayClient.php`, `config/placetopay.php`

- `metadata` va en la **raíz** de la petición, al nivel de `auth` y `payment` (documentación de PlacetoPay): `'metadata' => ['initiatorIndicator' => …]`. Se añade en `cuerpoSesion()` y `cobrarConToken()` a partir de `$datos['iniciador']`. Un valor fuera de la lista admitida lanza excepción antes de enviar (la API rechaza valores no permitidos).
- Valores admitidos: `AGENT`, `CARDHOLDER_COF`, `CARDHOLDER_RECURRING_VARIABLE_AMOUNT`, `CARDHOLDER_RECURRING_FIXED_AMOUNT`, `CARDHOLDER_WITH_INSTALLMENTS`, `MERCHANT_COF`, `MERCHANT_RECURRING_VARIABLE_AMOUNT`, `MERCHANT_RECURRING_FIXED_AMOUNT`, `MERCHANT_WITH_INSTALLMENTS`.
- `config('placetopay.indicadores')`, con una variable de entorno por clave:

| Operación | Quién la dispara | Valor por defecto |
|---|---|---|
| Sesión de suscripción (tokenización) | `CheckoutService` | `CARDHOLDER_COF` |
| Primer collect (mes 1, cliente presente) | `ProcesadorPagos::continuarPrimerCobro` | `CARDHOLDER_COF` *(confirmar con Avalpay)* |
| Collect del cron y "cobrar ahora" del panel | `SuscripcionService::enviarCobro` | `MERCHANT_COF` |
| Sesión de pago único | `CheckoutService` | no se envía *(confirmar con Avalpay)* |

- Los valores `*_COF` son los de los ejemplos que envió Avalpay. Quedan en configuración para cambiarlos sin desplegar si el analista pide otros.
- El indicador se guarda en `transacciones_pago.request_data` como evidencia; verificar que `Redactor` no lo elimine. El reenvío por timeout usa la misma referencia y el mismo indicador.

### B4. Referencias — `CheckoutService` (~L178), `ProcesadorPagos` (L262), `SuscripcionService::referenciaCobro`

- Formato sin guiones, `^[A-Za-z0-9]{1,32}$`:

| Operación | Hoy | Nuevo |
|---|---|---|
| Orden / sesión | `VFO123-A7K2` | `VFO123AKHZ` (sufijo de 4 letras, ver sección 8) |
| Primer collect | `VFO123-A7K2-C1` | `VFO123AKHZC1` |
| Collect mensual, seguro o multa | `VFS45-M3-I2-3F9A` | `VFS45M3I23F9A` |

- `PlacetoPayClient` valida el patrón antes de enviar.
- Validar la referencia devuelta: `RespuestaPasarela` expone `referenciaPago()`. Si no coincide con `transaccion->referencia` no se aplica el resultado: el cobro queda `en_proceso`, se audita `referencia_no_coincide` y se avisa a administración. Lo mismo en `PlacetoPayWebhookController` con el `reference` del cuerpo.
- Órdenes abiertas al desplegar: el primer cobro conserva la referencia de su transacción si ya se envió y normaliza la de una orden con el formato anterior (sección 8, punto 5).

### B5. Pago pendiente con referencia, valor y contacto

- `ElegibilidadService::bloqueoPorDocumento`: devuelve además `pago_pendiente {referencia, monto, moneda, fecha}` de la orden abierta.
- **Datos del comercio: única fuente, la tabla `empresa`** (modelo `App\Models\Empresa`), que el admin ya edita en Panel → "Configurar datos de la empresa" y que ya usa la factura (`VentaPlanService.php:98`). No se crean variables de entorno ni se copian los datos a mano en la landing.
  - Nuevo `ComercioPresenter`: `{razon_social, nit, direccion, telefono, correo}`. No expone `representante`.
  - Nuevo `GET /api/comercio` (Sanctum, como el resto de la API de la landing): lo consume la landing para los textos legales y la página de resultado.
  - El bloque `contacto` del 409 y de la orden sale del mismo presenter.
  - Si la fila no existe: respaldo `config('pagos.correo_admin')` para el correo y el resto vacío.
- `CheckoutApiController` / `CheckoutService`: el 409 `pago_pendiente` y `POST /checkout/cliente` incluyen ese bloque, `contacto` y el mensaje con la plantilla de la guía: "En este momento tu pago con referencia X por $Y se encuentra PENDIENTE de confirmación por parte de tu entidad financiera. Espera unos minutos y vuelve a consultar…".
- `OrdenPagoPresenter`: añade `contacto` y `detalle_estado` (`cancelada_por_usuario` cuando la sesión trae la razón `?C`), sin crear estados nuevos.
- Son campos aditivos: no rompen la landing actual. No exponen datos personales (referencia y valor de una orden, por documento).

### B6. Validación de entrada — `app/Http/Requests/CrearOrdenRequest.php` (y la de `/checkout/cliente`)

- Documento por tipo, con los patrones de PlacetoPay restringidos a dígitos (el panel y el ingreso por QR trabajan con documento numérico):

| Tipo | Patrón |
|---|---|
| CC | `^[1-9][0-9]{3,9}$` |
| TI | `^[1-9][0-9]{4,11}$` |
| CE | `^[1-9][0-9]{3,7}$` |
| PPN | `^[0-9]{4,16}$` |

- Nombres y apellidos: `^[\pL\s]+$` (letras, tildes, ñ y espacios). Hoy también admite `'`, `.` y `-`.
- Celular: `^3[0-9]{9}$`. Hoy acepta de 7 a 12 dígitos, y un teléfono fijo se omite sin aviso al enviarlo a la pasarela.
- `Pagador::desdePersona`: sanea los nombres de personas antiguas antes de enviarlos.
- Limitación conocida: un pasaporte o una cédula de extranjería con letras siguen sin poder usarse. Admitirlos implica revisar el panel y el ingreso; queda fuera de este plan.

### B7. IP y user agent en collect

- El cron y el panel envían la IP y el user agent con que el cliente inscribió la tarjeta (`suscripcion → orden.ip / user_agent`); respaldo `placetopay.ip_servidor`.
- `config/placetopay.php`: `env('PLACETOPAY_IP_SERVIDOR') ?: '127.0.0.1'`. Hoy, con la variable vacía (así viene en `.env.example`), `ipAddress` sale vacío.
- Despliegue: definir `TRUSTED_PROXIES` según Hostinger para que `ordenes_pago.ip` sea la IP real del comprador.

### B8. Ajustes menores

- `config/placetopay.php`: `expiracion_minutos` acotado a 10–30.
- Sonda: se mantiene cada 10 min, más frecuente que los 15 que pide la certificación. Se informa al analista.

### B9. PSE (solo pago único)

- `ProcesadorPagos::rechazar`: si la orden estaba `procesando` (el cliente ya salió de la página), correo al cliente con referencia y valor. Hay que leer el correo antes de limpiar `datos_cliente`. Hoy la landing promete "te avisaremos por correo" y un rechazo tardío no avisa.
- Confirmar con Avalpay que la sesión `subscription` solo ofrece tarjetas: el código y los textos del débito asumen tarjeta.
- La respuesta de la orden ya trae `pago.banco` y `autorizacion` (CUS).

### B10. Histórico del cliente (recomendado) — `Livewire/Persona/Historico` y su vista

- "Mis pagos en línea": últimas 5 transacciones (`sesion_pago`, `collect`) con fecha y hora, referencia, autorización/CUS, estado y `COP $valor`. Además, estado del débito y tarjeta inscrita (franquicia y últimos 4 dígitos).
- Vistas de administración (`pagos-web`, detalle del débito): columnas de moneda y autorización.

### B11. Tests y documentación

- `tests/Concerns/SimulaPlacetoPay.php`: código de rechazo por intento (hoy es uno global, `51`), invalidación fallida simulable, captura del cuerpo enviado para afirmar `metadata`, eco de `reference`.
- Reescribir:
  - `CicloSuscripcionTest`: 3.er rechazo → baja, token invalidado y `puede_comprar`; no recuperable al 1.er intento; seguro → fin al cierre del periodo; cobro en proceso aprobado con el token ya invalidado.
  - `PanelSuscripcionesTest`: se elimina el caso `intentos === 4`; el cobro manual cuenta en los 3; pago en sede solo durante el reintento.
  - `CongelacionPlanesTest`.
- Nuevos: `CodigosRechazoTest::esNoRecuperable`; cliente (indicador por operación, patrón de referencia, referencia devuelta distinta); checkout (409 con referencia, valor y contacto; documento por tipo; nombres; celular); sonda (barrido de tokens).
- Documentación: `CLAUDE.md` (regla "Mensualidad rechazada", la precaución que hoy prohíbe invalidar en el rechazo, estado real de la landing), `docs/API_PAGOS.md` §6–7 y campos nuevos, `docs/INTEGRACION_LANDING_PAGOS.md`, nota de cambio en `docs/PLAN_PASARELA_PLACETOPAY.md`, `.env.example`. Subir `PAGOS_VERSION_TEXTOS` junto con la landing.

### B12. Usuario de servicio de la landing con rol `admin` — **urgente, independiente de la certificación**

Hallazgo del 23-12-2026, en la base local: el usuario con que la landing hace login en la API (`environment.username`) tiene `rol = admin`, `estado = 1` y 144 tokens sin expirar. Su contraseña viaja dentro del JavaScript público de la landing, porque la necesita para el login. En consecuencia, cualquier visitante puede extraerla y:

- entrar al panel por el formulario de login como administrador: `User` no implementa `MustVerifyEmail`, así que el middleware `verified` no lo frena aunque su correo no esté verificado;
- o usar el token de `/api/login` como `Bearer` contra las rutas web, que también están bajo `auth:sanctum`.

Con eso se accede a los datos personales de todos los clientes, a las rutas `GET` que borran registros y al módulo de débito automático (cobrar, cancelar, registrar pagos). **Falta comprobar el rol en producción** (Panel → Usuarios).

Corrección inmediata, sin código (ni la API ni la landing leen el rol de este usuario; `users.rol` es `varchar(20)`):

```sql
-- 1. Ver el rol actual (en producción)
SELECT id, name, email, rol, estado FROM users WHERE email = 'api@vitalfutclub.com';

-- 2. Quitarle el acceso al panel
UPDATE users SET rol = 'servicio' WHERE email = 'api@vitalfutclub.com';

-- 3. Borrar los tokens de API acumulados (la landing pide uno nuevo al cargar)
DELETE FROM personal_access_tokens
WHERE tokenable_type = 'App\\Models\\User'
  AND tokenable_id = (SELECT id FROM users WHERE email = 'api@vitalfutclub.com');

-- Para deshacer el paso 2:
-- UPDATE users SET rol = 'admin' WHERE email = 'api@vitalfutclub.com';
```

`servicio` no figura en ningún `role:` de `routes/web.php`: solo le queda el dashboard vacío.

Comprobado el 23-12-2026 en local, simulando el rol en memoria (sin guardar en la base):

| Prueba | Resultado |
|---|---|
| `/api/user`, `/api/ciudades`, `/api/ciudades/{id}/planes`, `/api/staff`, `/api/planes/visibles` | 200: la landing sigue funcionando |
| Las 35 rutas GET del panel protegidas por rol y sin parámetros | 403 en todas |
| Rutas del panel con parámetros, rutas POST y endpoints de checkout | No ejecutadas; usan el mismo filtro de rol (panel) o ninguno (API) |

Después de aplicarlo en producción:

1. Abrir la landing y cargar los planes de una ciudad (confirma que la API responde).
2. Intentar entrar al panel con ese usuario: solo debe verse el inicio vacío.
3. Cambiarle la contraseña y volver a publicar la landing con la nueva: la actual pudo haber sido copiada mientras el usuario era admin.

Endurecimiento con código:

- `User::ROL_SERVICIO`; rechazarlo en el login web (Fortify `authenticateUsing`) y en el grupo del dashboard.
- `AuthController::login`: token con `abilities` limitadas a la landing, borrar los tokens **vencidos** del usuario en cada login (no los vigentes: ver sección 8) y definir `sanctum.expiration`.
- Rutas web del panel: sesión obligatoria (`SoloSesionEnPanel`), para que un token de API nunca sirva en el panel.
- Test: el usuario de servicio recibe 403 en `/personas`, `/suscripciones` y `/users`, con sesión y con token.

## 4. Landing (resumen)

El detalle está en `C:\projects\vitalfut-landing\PLAN_CERTIFICACION_AVALPAY.md`.

| # | Cambio |
|---|---|
| L1 | Página de resultado: referencia, estado, fecha y hora, valor y moneda en **todos** los estados; razón social y NIT; contacto en pendiente, procesando y error |
| L2 | 409 `pago_pendiente`: mostrar referencia, valor y contacto |
| L3 | Validaciones iguales a B6 |
| L4 | Logo de Avalpay en el resumen previo al pago |
| L5 | Página de preguntas frecuentes con el documento de Avalpay |
| L6 | Textos legales definitivos: hoy contradicen al backend sobre los reintentos |
| L7 | Textos de medio de pago (tarjeta o PSE en pago único; tarjeta en débito) |
| L8 | Tipos, `<noscript>`, sincronizar copias de la documentación |
| L9 | Specs de las utilidades puras |
| L10 | Host real de Avalpay en `hostsPasarela` al salir a producción |

## 5. Orden de ejecución

1. **Rechazos y token** (B1, B2 y sus tests): es el incumplimiento que bloquea la certificación.
2. **MIT/CIT y referencias** (B3, B4 y sus tests).
3. **Contrato del checkout** (B5, B6, B7, B8, B9) y actualización de `docs/API_PAGOS.md`.
4. **Landing** (L1–L9) contra el backend ya actualizado.
5. **Histórico del cliente y documentación** (B10, B11).
6. **Evidencia en sandbox** y envío al analista: URL del sitio de pruebas, URL de notificación y cuenta de prueba.

Commits por fase con el formato del repo (`fix(...)` / `feat(...)`).

## 6. Verificación

- `php artisan test` (BD `vitalfut_test`): toda la suite de `tests/Feature/Pagos` y `tests/Unit/Pagos`.
- Sandbox, moviendo fechas con `php artisan suscripciones:cobrar --fecha=`:
  - tokenización aprobada y "No deseo continuar" → resumen con referencia, estado, valor y fecha;
  - 3 rechazos recuperables → 3 filas `collect` (I1 a I3), 1 fila `invalidate` aprobada, débito `cancelada` y ningún 4.º intento posible desde el panel;
  - rechazo no recuperable → `invalidate` inmediato, sin reintento programado;
  - seguro rechazado 3 veces → token invalidado y plan activo hasta el fin del periodo;
  - cancelación desde el panel → `invalidate` aprobado.
- `transacciones_pago.request_data`: `metadata.initiatorIndicator` correcto por operación; referencia enviada = guardada = devuelta.
- `storage/logs/pagos-*.log`: sin `secretKey`, `tranKey` ni tokens.
- Landing: ver su plan.

## 7. Pendientes que no dependen del código

**Del comercio**

- Documento de preguntas frecuentes que envió Avalpay (L5).
- **Revisar los datos de Panel → Empresa antes de certificar**, porque de ahí saldrán en la landing, en el mensaje de pago pendiente y en la factura (B5, L1, L6):
  - **Razón social:** hoy dice "VitalFut", que es el nombre comercial. En los correos de Avalpay el comercio figura como "GRUPO MEDICO Y DEPORTIVO VITAL FUT SAS". En los textos legales debe ir la razón social registrada.
  - **NIT:** confirmar que el registrado es el de la sociedad que firmó con el banco.
  - Teléfono y correo: ya están y coinciden con los que publica la landing.
- URL pública de pruebas del sitio y del webhook, y una cuenta de prueba para el analista.
- Aprobar los textos legales (términos, tratamiento de datos, condiciones del débito). La guía deja su contenido a cargo del comercio; mientras no se aprueben, la landing muestra "Documento en revisión" (L6).
- Confirmar con contabilidad si el servicio causa IVA. Hoy no se envía ningún impuesto a la pasarela; si aplica, la guía (punto 1) obliga a discriminarlo en cada pago.
- Definir quién atiende reclamos y contracargos. Los cobros con token no llevan 3D Secure: ante un contracargo la responsabilidad es del comercio (punto 6 del correo de Avalpay).
- Enviar a Avalpay, en el hilo y con copia a todos, las preguntas de la lista siguiente.

**La certificación se hace sobre producción** (decisión del 23-12-2026: no hay planes visibles en la web ni débitos reales, así que el público no puede comprar). Cuidados mientras dure:

- El analista necesita al menos un plan visible para comprar: crear planes de prueba con nombre inequívoco y valor mínimo, y ocultarlos al terminar. Mientras estén visibles, cualquiera puede comprarlos con una tarjeta de prueba.
- No publicar planes reales hasta tener las credenciales de producción.
- Usar documentos de prueba identificables, para poder borrar después personas, planes y facturas ficticias.
- No dar al analista un usuario admin (vería los datos personales de los clientes reales): mostrar la cancelación del débito en una sesión técnica compartiendo pantalla.
- Antes de cambiar a las credenciales de producción: dar de baja inmediata todos los débitos de prueba, para que sus tokens se invaliden en el ambiente de pruebas y el cron no intente cobrarlos contra la pasarela real.

**Del comercio, antes de producción (no bloquean la certificación)**

- Rotar la contraseña del usuario de servicio después de aplicar B12. Estuvo versionada en `src/environments/enviroments.prod.ts` de la landing hasta el commit `687144f`; el repositorio es privado.
- Con las credenciales de producción que entregue Avalpay: `.env` del backend, `hostsPasarela` de la landing (L10) y tarea programada del hosting activa.

**Preguntar a Avalpay en el hilo de correo**

1. Código `reason` de cada uno de los 9 motivos no recuperables.
2. `initiatorIndicator` del primer collect tras tokenizar y de la sesión de pago único; si prefieren `*_RECURRING_VARIABLE_AMOUNT`, dado que el valor mensual cambia con las promociones.
3. ~~Si la sesión `subscription` muestra PSE y cómo limitarla a tarjetas.~~ **Resuelto el 27-12-2026 en pruebas:** la sesión de suscripción solo ofrece tarjeta de crédito/débito; la de pago único ofrece tarjeta y PSE. No hay que limitar nada.
4. Qué `ipAddress` esperan en un collect iniciado por el comercio.
5. Tarjetas de prueba que simulen cada motivo de rechazo en collect (la página pública de tarjetas de prueba solo distingue "rechaza" y "pendiente").
6. Registro de la URL de notificación y activación de la firma SHA-256.
7. Informar que el reverso por API solo se usa de forma automática ante incidencias (pago aprobado que no se puede convertir en plan).
8. Cómo y a qué correo notifican un contracargo, qué plazo hay para responder y qué soportes piden.

## 8. Implementación (24-12-2026) y ajustes al plan

### Qué quedó hecho en este repositorio

| Punto | Estado | Dónde |
|---|---|---|
| B1 Clasificación de rechazos | Hecho | `CodigosRechazo::esNoRecuperable`, `config/pagos.php` (`rechazos_no_recuperables`) |
| B2 Máximo 3 intentos, invalidación y bajas | Hecho | `SuscripcionService` (`cobroRechazado`, `cobroFallido`, `terminarAlFinDelPeriodo`, `finalizarVencidas`, `reintentarInvalidaciones`), panel de suscripciones |
| B3 Indicador MIT/CIT | Hecho | `PlacetoPayClient` (`INDICADORES`, `indicador()`), `config/placetopay.php` (`indicadores`) |
| B4 Referencias | Hecho | `CheckoutService::referenciaOrden`, `SuscripcionService::referenciaCobro`, `RegistroTransacciones::referenciaCoincide`, webhook |
| B5 Pago pendiente y datos del comercio | Hecho | `ElegibilidadService`, `ComercioPresenter`, `GET /api/comercio`, `OrdenPagoPresenter` |
| B6 Validación de entrada | Hecho | `CrearOrdenRequest`, `ConsultarClienteRequest`, `Pagador::soloLetras` |
| B7 IP y user agent en collect | Hecho (código) | `SuscripcionService::enviarCobro`. **Falta definir `TRUSTED_PROXIES` en producción** |
| B8 Expiración 10–30 min | Hecho | `config/placetopay.php` |
| B9 Rechazo tardío (PSE) | Hecho | `ProcesadorPagos::rechazar`, `NotificadorPagos::avisarCorreo` |
| B10 Histórico del cliente | Hecho | `Livewire/Persona/Historico`, vistas `pagos` y detalle del débito |
| B11 Tests y documentación | Hecho | `CertificacionPasarelaTest`, `CicloSuscripcionTest`, `PanelSuscripcionesTest`, `CodigosRechazoTest`, `UsuarioServicioTest`; `CLAUDE.md`, `docs/API_PAGOS.md`, `.env.example` |
| B12 Usuario de servicio | Hecho el endurecimiento con código. **El `UPDATE` del rol en producción sigue pendiente** (es un cambio de datos, no de código) | `User::ROL_SERVICIO`, `SoloSesionEnPanel`, `AuthController`, `FortifyServiceProvider`, `config/sanctum.php` |

No se subió `PAGOS_VERSION_TEXTOS`: debe cambiar el mismo día en que la landing publique los textos legales aprobados (L6).

### Ajustes respecto al plan aprobado

Al implementar aparecieron casos que el plan no cubría o que, tal como estaban escritos, habrían causado un problema:

1. **B12, tokens del login.** El plan decía "borrar los tokens anteriores del usuario en cada login". Todos los visitantes de la landing comparten el usuario de servicio: cada visita nueva habría dejado sin token a las que estaban comprando. Se borran solo los tokens **vencidos**; los vigentes vencen solos a las 12 horas (`SANCTUM_EXPIRATION`), y la landing ya pide otro ante un 401.
2. **B12, panel solo con sesión.** En lugar de cambiar las rutas a `auth:web` (que habría obligado a tocar todas las rutas y los tests del panel), el middleware `SoloSesionEnPanel` del grupo `web` rechaza cualquier petición con `Authorization: Bearer` y cualquier sesión del rol `servicio`. Además el login de la API ya no usa `Auth::attempt`: abría una sesión del panel cuando la petición llegaba desde un dominio "stateful".
3. **B4, formato de la orden.** El sufijo de la orden es de 4 **letras** (`VFO123AKHZ`), no de letras y números (`VFO123A7K2`): sin guion, un sufijo con dígitos permitía que el primer cobro de una orden (`…C1`) coincidiera con la referencia de otra, y la referencia es la llave con que se recupera la transacción.
4. **B4, referencia distinta.** Además de no aplicar el resultado, la operación **deja de reenviarse**: la pasarela solo evita el cargo doble durante 24 horas, y un cobro detenido que la sonda reenviara indefinidamente podría terminar cobrándose dos veces. Queda para revisión manual (se avisa una sola vez). También se valida la referencia de las sesiones, no solo la de los cobros con token.
5. **B4, órdenes abiertas al desplegar.** Ya no hace falta desplegar sin órdenes abiertas: el primer cobro reutiliza la referencia de su transacción si ya se envió y, si la orden tiene el formato anterior, le quita el guion.
6. **B1, texto de la pasarela.** Las palabras ambiguas ("inválida", "cancelada", "vencida", "bloqueada") solo cuentan si el texto habla de la **tarjeta**: "Transacción inválida" o "Transacción cancelada" son rechazos corrientes y, con el patrón literal del plan, habrían invalidado tarjetas sanas. "Retención", "retener", "capturar" y "uso restringido" cuentan siempre.
7. **B1, mensaje al cliente.** Un texto de la pasarela que revela robo, pérdida, fraude o retención ya no llega al cliente aunque el código sea desconocido (antes solo se ocultaba por código).
8. **B2, tope de intentos.** `PAGOS_REINTENTOS_MAX` no puede pasar de 3 aunque se cambie en el `.env`.
9. **B2, cobro en proceso.** Un débito sin más cobros no se cierra mientras tenga un cobro enviado y sin respuesta (si resulta aprobado, abre un periodo nuevo). Y una multa rechazada de forma definitiva sobre un débito que ya terminó solo invalida la tarjeta.
10. **B3, valor mal configurado.** El indicador se valida **antes** de crear la orden o de contar el intento: un valor que la pasarela no admite no deja una orden a medias ni consume uno de los 3 intentos.
11. **B6, documento sin tipo.** Cuando el cliente ya existe la landing no envía `tipo_doc`; ahí se acepta cualquier documento de 4 a 16 dígitos (la unión de los cuatro formatos).
12. **B9.** El aviso de rechazo tardío aplica a cualquier orden que estaba `procesando`, también a la de un débito cuyo primer cobro quedó en validación.

### Qué falta, en orden

1. **Producción, hoy:** ejecutar el SQL de B12 (rol `servicio` y borrado de tokens) y cambiar la contraseña del usuario de servicio. Sin el `UPDATE`, el endurecimiento del código no impide que ese usuario entre al panel con su sesión de administrador.
2. **Avalpay:** confirmar los códigos no recuperables y los indicadores (preguntas 1 y 2 de la sección 7). Los dos se ajustan por `.env`, sin desplegar.
3. **Despliegue:** `php artisan config:clear`, definir `TRUSTED_PROXIES` y las variables nuevas de `.env.example`. No hay cambios de esquema. La primera corrida de `suscripciones:cobrar` da de baja los débitos que hayan quedado `en_mora` con la mensualidad `fallido` (hoy solo existen en local o sandbox).
4. **Landing** (sección 4) y, después, la evidencia en sandbox de la sección 6.
