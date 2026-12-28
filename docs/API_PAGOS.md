# API de pagos en línea — VitalFut Core

Contrato de los endpoints que usa la landing Angular para vender planes con PlacetoPay (Avalpay): débito automático con tarjeta inscrita y pagos únicos. La guía paso a paso para el front está en [INTEGRACION_LANDING_PAGOS.md](INTEGRACION_LANDING_PAGOS.md).

## 1. Reglas generales

| Tema | Regla |
|---|---|
| Base URL | `{APP_URL}/api` (local: `http://vitalfut.test/api`) |
| Autenticación | `Authorization: Bearer {token}` del usuario de servicio (el mismo de `/login`). El webhook no lleva token. |
| Formato | JSON. Enviar `Accept: application/json` y `Content-Type: application/json`. |
| Respuesta | `{ "success": true, "data": {...} }` o `{ "success": false, "code": "...", "message": "...", "errors": {...} }` |
| Dinero | Enteros en pesos colombianos (COP), sin decimales. |
| Fechas | `AAAA-MM-DD`; fechas con hora en ISO 8601 con zona (`2026-12-09T10:15:00-05:00`). |
| Quién calcula | **El servidor.** Precio, fechas, sede y URL de retorno salen del `plan_id`. Cualquier valor de precio que envíe el navegador se ignora. |
| Datos personales | Ningún endpoint devuelve correo, teléfono o dirección completos. |

El front **nunca** habla con PlacetoPay ni conoce sus credenciales: solo redirige al usuario a la `process_url` que entrega este backend.

## 2. Flujo

```
Landing                         Backend                               PlacetoPay
  │ GET /ciudades/{id}/planes ───▶│
  │ POST /checkout/cliente ──────▶│  ¿existe? ¿puede comprar?
  │ POST /checkout/ordenes ──────▶│── crea sesión ──────────────────────▶│
  │◀──────── process_url ─────────│◀─────── requestId + processUrl ──────│
  │ redirige al usuario ─────────────────────────────────────────────────▶│ paga / inscribe tarjeta
  │◀──────────────── vuelve a /planes/resultado/{orden} ──────────────────│
  │                               │◀────────── webhook (firmado) ────────│
  │ GET /checkout/ordenes/{orden}▶│── consulta la sesión ───────────────▶│
  │◀──────── estado final ────────│   (débito: cobra el mes 1 con el token)
```

Tres caminos llevan la orden a su estado final y son equivalentes: el webhook, la consulta desde la página de resultado y la sonda (`pagos:sonda`, cada 10 min). Ninguno puede duplicar el plan.

## 3. Planes

### `GET /ciudades/{ciudadId}/planes`

Devuelve los planes activos (`status = 1`), visibles (`visible_web = 1`) y de un tipo habilitado para la web (ver "Qué planes salen en la web" más abajo). Campos nuevos respecto a la versión anterior:

| Campo | Tipo | Significado |
|---|---|---|
| `comprable_en_linea` | bool | Se puede enviar a `POST /checkout/ordenes`. |
| `cobro_hoy` | int | Lo que se cobra al comprar: mes 1 (débito) o `precio_final` (pago único). |
| `valor_recurrente` | int \| null | Mensualidad después de la promoción. `null` en pago único. |
| `tarifas` | array | Tramos `{ mes_desde, mes_hasta, valor }`; `mes_hasta: null` = en adelante. Vacío = `precio_final` todos los meses. |
| `duracion_meses` | int \| null | Total de meses que se cobran. `null` = hasta que el cliente cancele. |
| `permanencia_meses` | int | Fidelidad mínima (0 = sin permanencia). |
| `preaviso_cancelacion_dias` | int | Días de preaviso para cancelar. |
| `acceso_todas_sedes` | bool | Permite entrenar en cualquier sede. |
| `clases_ilimitadas` | bool | `numero_clases >= 999`. |
| `seguro.modo` | string | `no_aplica`, `opcional` (el cliente decide) u `obligatorio`. |
| `seguro.valor` | int | Valor del seguro. |
| `seguro.dias_cobro` | int | Débito: días después del primer pago en que se cobra (aparte, con la tarjeta inscrita). En pago único es 0: se suma al pago inicial. |
| `seguro.vigencia_meses` | int | Meses de cobertura. |

`valor` es el precio de lista (para mostrarlo tachado). En débito automático:

- `precio_final` es la mensualidad normal que se cobra (igual a `valor_recurrente`), y `tiene_descuento`, `ahorro` y `descuento` se calculan frente a `valor`. En el panel la mensualidad es automática (valor menos descuento) salvo que se fije un valor exacto distinto; en ambos casos estos campos reflejan lo que realmente se cobra.
- `numero_dias` ya no es 365: es solo la referencia del ciclo (30).

```json
{
  "success": true,
  "ciudad": { "id": 1, "nombre": "Bucaramanga", "codigo": "BGA" },
  "data": [{
    "id": 12, "nombre_plan": "Vitalfutbolero", "tipo_plan": "suscripcion",
    "numero_clases": 999, "numero_dias": 30,
    "valor": 149000, "precio_final": 119900, "descuento": "19.53", "tiene_descuento": true, "ahorro": 29100,
    "descripcion_corta": "Entrena cuando quieras en cualquier sede", "visible_web": true, "orden": 1,
    "comprable_en_linea": true, "cobro_hoy": 75000, "valor_recurrente": 119900,
    "tarifas": [
      { "mes_desde": 1, "mes_hasta": 2, "valor": 75000 },
      { "mes_desde": 3, "mes_hasta": null, "valor": 119900 }
    ],
    "duracion_meses": null, "permanencia_meses": 6, "preaviso_cancelacion_dias": 30,
    "acceso_todas_sedes": true, "clases_ilimitadas": true,
    "seguro": { "modo": "opcional", "valor": 59000, "dias_cobro": 15, "vigencia_meses": 12 },
    "sede": { "id": 3, "nombre_sede": "Sede Norte", "direccion": "...", "telefono": "...", "persona_cargo": "..." },
    "detalles": [{ "id": 1, "plan_id": 12, "titulo": "Sin inscripción", "descripcion": null, "icono": "fas fa-check", "orden": 1, "tipo": "beneficio" }]
  }]
}
```

`detalles` llega ordenado por `orden`. La tarjeta del plan pinta cada uno con su `icono` (clase de Font Awesome 5 elegida en el panel) y según su `tipo`:

| `tipo` | Qué es | Cómo se ve en la tarjeta |
|---|---|---|
| `caracteristica` | Lo que incluye el plan | Icono naranja, texto normal |
| `beneficio` | Ventaja que se quiere resaltar | Icono verde, texto en negrita |
| `restriccion` | Condición o límite | Gris y al final de la lista, junto a permanencia y seguro |

### Qué planes salen en la web

Un plan aparece en este endpoint, y se puede pagar con `POST /checkout/ordenes`, solo si cumple las tres condiciones:

| Condición | Dónde se controla |
|---|---|
| Su tipo está habilitado | `PAGOS_TIPOS_WEB` en el `.env` del backend |
| Está marcado "Visible en página web" | Panel → Planes → editar plan |
| Está activo | Panel → Planes → editar plan |

`PAGOS_TIPOS_WEB` acepta una lista separada por comas:

| Valor | Efecto |
|---|---|
| `suscripcion,prepago` | **Valor en uso.** Se muestran y se pueden pagar en línea los planes de débito automático y los de pago único. |
| `suscripcion` | Solo débito automático. Los de pago único desaparecen de la web y el servidor rechaza su compra (`plan_no_disponible`). |
| `prepago` | Solo pago único. |

- Es un solo ajuste para mostrar y para pagar: no existe "visible en la web pero sin pago en línea". Para ocultar un plan concreto se desmarca "Visible en página web" en ese plan.
- Si la variable no está en el `.env`, el sistema asume `suscripcion`. Al desplegar hay que definirla explícitamente.
- Después de cambiarla, limpiar la configuración en caché (`php artisan config:clear` o `GET /clear` desde el panel).
- Los planes de pago único siguen pudiéndose asignar desde el panel sin importar este valor.

Diferencias para el front entre los dos tipos:

| | Débito automático (`suscripcion`) | Pago único (`prepago`) |
|---|---|---|
| Qué pasa en la pasarela | Inscribe la tarjeta; el backend cobra el mes 1 | Paga el total una sola vez |
| `cobro_hoy` | Valor del mes 1 | `precio_final` (+ seguro si se incluye) |
| Fecha de inicio | El día del pago (no se envía) | `fecha_inicio`, de hoy a un mes después |
| Seguro | Cobro aparte, días después | Se suma al pago inicial |
| Autorización de débito | Obligatoria | No aplica |
| `suscripcion` en la orden | Objeto con tarjeta y próximo cobro | `null` |

## 4. Checkout

### `POST /checkout/cliente` — paso 1: documento

Límite: 10 por minuto por IP.

```json
{ "documento": "1098765432" }
```

`documento`: solo dígitos, 4 a 16 (aquí aún no se conoce el tipo; el formato por tipo se valida al crear la orden).

```json
{
  "success": true,
  "data": {
    "existe": true,
    "nombre": "María J. R.",
    "correo": "ma*********@gmail.com",
    "telefono": "******4567",
    "puede_comprar": false,
    "motivo_bloqueo": "plan_activo",
    "mensaje_bloqueo": "Este documento ya tiene un plan activo.",
    "pago_pendiente": null,
    "contacto": null
  }
}
```

Con `motivo_bloqueo: "pago_pendiente"` llegan además la transacción en curso y a dónde acudir (requisito de la certificación de la pasarela); `mensaje_bloqueo` ya trae el texto completo para mostrar:

```json
{
  "puede_comprar": false,
  "motivo_bloqueo": "pago_pendiente",
  "mensaje_bloqueo": "En este momento tu pago con referencia VFO123AKHZ por $ 75.000 COP se encuentra PENDIENTE de confirmación por parte de tu entidad financiera. Espera unos minutos y vuelve a consultar más tarde para verificar si fue confirmado; no realices un nuevo pago mientras tanto. Si necesitas más información sobre el estado de tu operación, comunícate con nosotros al teléfono 3170000000 o al correo contacto@ejemplo.com y pregunta por la transacción con esa referencia.",
  "pago_pendiente": { "referencia": "VFO123AKHZ", "monto": 75000, "moneda": "COP", "fecha": "2026-12-09T10:10:00-05:00" },
  "contacto": { "telefono": "3170000000", "correo": "contacto@ejemplo.com" }
}
```

`pago_pendiente` y `contacto` son `null` en cualquier otro caso. No son datos personales: es la referencia y el valor de una orden.

- `existe: false` → pedir los datos personales (nombre, correo, celular, fecha de nacimiento).
- `existe: true` → **no** pedir datos; se usan los registrados. Mostrar solo lo enmascarado.
- `puede_comprar: false` → detener el checkout y mostrar `mensaje_bloqueo`. Motivos: `plan_activo`, `suscripcion_activa`, `pago_pendiente`.

> `GET /cliente/{documento}` queda obsoleto. Sigue respondiendo para no romper la landing publicada, pero ya solo entrega nombre y contacto enmascarado.

### `POST /checkout/ordenes` — crear la orden

Límites: 6 por minuto por IP y 5 cada 10 minutos por documento.

Cabecera obligatoria: `Idempotency-Key: {16 a 80 caracteres [A-Za-z0-9_-]}`. Generarla una vez por intento de compra (p. ej. `crypto.randomUUID()`) y reutilizarla si se reintenta la misma petición por un error de red: el servidor devuelve la misma orden en vez de crear otra.

| Campo | Obligatorio | Regla |
|---|---|---|
| `plan_id` | sí | Entero. |
| `documento` | sí | Solo dígitos. Con `tipo_doc` debe cumplir el formato de ese tipo: CC `^[1-9][0-9]{3,9}$`, TI `^[1-9][0-9]{4,11}$`, CE `^[1-9][0-9]{3,7}$`, PPN `^[0-9]{4,16}$`. Sin `tipo_doc`: 4 a 16 dígitos. |
| `tipo_doc` | cliente nuevo | `CC`, `CE`, `TI`, `PPN` (también acepta las etiquetas largas actuales del front). |
| `cliente.nombres`, `cliente.apellidos` | cliente nuevo | Solo letras (con tildes y ñ) y espacios, `^[\p{L}\s]+$`; 2 a **25** caracteres. Ya no se admiten `'`, `.` ni `-`. |
| `cliente.correo` | cliente nuevo | Correo válido, máx. 150. |
| `cliente.telefono` | cliente nuevo | Celular colombiano: `^3[0-9]{9}$`. |
| `cliente.fecha_nacimiento` | cliente nuevo | `AAAA-MM-DD`, no futura. |
| `cliente.direccion` | no | Máx. 150. |
| `incluir_seguro` | no | Solo tiene efecto si `seguro.modo = opcional`. |
| `fecha_inicio` | no | Solo pago único: de hoy a un mes después (mes calendario; 31 de enero → 28 de febrero). El débito inicia el día del pago. |
| `acepta_terminos` | sí | Debe ser `true`. |
| `acepta_tratamiento_datos` | sí | Debe ser `true`. |
| `acepta_debito_automatico` | débito | Debe ser `true` en planes `suscripcion`. |

Si el documento ya existe, `tipo_doc` y `cliente` se ignoran.

```json
{
  "plan_id": 12,
  "documento": "1090123456",
  "tipo_doc": "CC",
  "cliente": {
    "nombres": "Carlos", "apellidos": "Pérez", "correo": "carlos@example.com",
    "telefono": "3001234567", "fecha_nacimiento": "1998-03-10"
  },
  "incluir_seguro": true,
  "acepta_terminos": true,
  "acepta_tratamiento_datos": true,
  "acepta_debito_automatico": true
}
```

**201** — misma forma que la consulta de la orden (sección siguiente), con `estado: "pendiente"` y `process_url`. El front redirige de inmediato a `process_url`.

Errores:

| HTTP | `code` | Qué hacer en el front |
|---|---|---|
| 400 | `idempotencia_requerida` | Falta la cabecera (error de programación). |
| 401 | — | Token ausente o vencido: volver a hacer login de servicio y reintentar. |
| 409 | `plan_activo`, `suscripcion_activa` | Mostrar `message`; no ofrecer pago. |
| 409 | `pago_pendiente` | Hay un pago en curso para ese documento. Mostrar `message` (plantilla de la pasarela) con `pago_pendiente.referencia`, el valor y `contacto`; no ofrecer otro pago. Ver el cuerpo abajo. |
| 409 | `orden_ya_procesada`, `idempotencia_en_conflicto` | Generar una llave nueva e iniciar otra compra. |
| 422 | `datos_invalidos` | Mostrar `errors` campo por campo. |
| 422 | `datos_cliente_requeridos` | El documento no existe y faltan datos; `errors` dice cuáles. |
| 422 | `consentimientos_requeridos` | Falta marcar una autorización. |
| 422 | `plan_no_disponible` | El plan ya no se vende en línea; recargar la lista. |
| 429 | — | Demasiadas peticiones; reintentar después de `Retry-After` segundos. |
| 503 | `pasarela_no_disponible` | No se pudo abrir la sesión; reintentar más tarde con una llave nueva. |

Cuerpo del 409 `pago_pendiente` (los dos campos extra van en la raíz, junto a `code` y `message`; los demás 409 no los traen):

```json
{
  "success": false,
  "code": "pago_pendiente",
  "message": "En este momento tu pago con referencia VFO123AKHZ por $ 75.000 COP se encuentra PENDIENTE de confirmación por parte de tu entidad financiera. Espera unos minutos y vuelve a consultar…",
  "pago_pendiente": { "referencia": "VFO123AKHZ", "monto": 75000, "moneda": "COP", "fecha": "2026-12-09T10:10:00-05:00" },
  "contacto": { "telefono": "3170000000", "correo": "contacto@ejemplo.com" }
}
```

### `GET /checkout/ordenes/{orden}` — estado (página de resultado)

`{orden}` es el UUID devuelto al crear. Límite: 40 por minuto por IP. Mientras la orden no tenga estado final, cada llamada puede consultar a la pasarela (como máximo una vez cada 5 segundos).

```json
{
  "success": true,
  "data": {
    "orden": "3f1c2a9e-6f0e-4d5b-9a3e-2f6c1b7d8e90",
    "estado": "aprobada",
    "es_final": true,
    "tipo": "suscripcion",
    "mensaje": "¡Listo! Tu tarjeta quedó inscrita y tu plan ya está activo.",
    "detalle_estado": null,
    "referencia": "VFO123AKHZ",
    "fecha": "2026-12-09T10:15:00-05:00",
    "moneda": "COP",
    "monto_total": 75000,
    "monto_cobrado": 75000,
    "plan": { "id": 12, "nombre_plan": "Vitalfutbolero", "tipo_plan": "suscripcion" },
    "pago": {
      "estado": "aprobado", "autorizacion": "999999", "franquicia": "Visa",
      "banco": "Banco de Pruebas", "ultimos_digitos": "1111", "fecha": "2026-12-09T10:15:00-05:00"
    },
    "suscripcion": {
      "activa": true, "tarjeta": "Visa terminada en 1111",
      "proximo_cobro": "2027-01-09", "valor_proximo_cobro": 75000, "permanencia_hasta": "2027-06-09"
    },
    "seguro": { "incluido": true, "valor": 59000, "cobrado_en_este_pago": false, "fecha_cobro": "2026-12-24" },
    "process_url": null,
    "expira_en": "2026-12-09T10:30:00-05:00",
    "puede_reintentar": false,
    "contacto": { "telefono": "3170000000", "correo": "contacto@ejemplo.com" }
  }
}
```

`suscripcion` es `null` en pago único. `pago` es `null` mientras no haya una transacción.

- `referencia`, `estado`, `fecha`, `moneda` y `monto_total` vienen en **todos** los estados: la página de resultado debe mostrarlos siempre, no solo cuando el pago se aprueba (certificación de la pasarela).
- `detalle_estado`: matiz del estado, sin crear estados nuevos. Hoy solo `"cancelada_por_usuario"` (la orden llega `rechazada` porque el pagador eligió "No deseo continuar" en la pasarela); `null` en los demás casos.
- `contacto`: teléfono y correo del comercio (Panel → Empresa). Mostrarlo en `pendiente`, `procesando` y `error`. Cualquiera de los dos puede ser `null`.
- `pago.autorizacion` trae el número de autorización (en PSE, el CUS) y `pago.banco` el banco.

| `estado` | Final | Qué mostrar |
|---|---|---|
| `pendiente` | no | "Esperando la confirmación…". Si `process_url` no es `null`, ofrecer "Continuar con el pago". Seguir consultando. |
| `procesando` | no | Mostrar `mensaje`: ya es la plantilla de pago pendiente con referencia, valor y contacto. **No** permitir otro pago. Seguir consultando; si pasa el tiempo de espera, decir que se avisará por correo (el backend avisa también si termina rechazado). |
| `aprobada` | sí | Resumen: referencia, fecha, valor, autorización, tarjeta y próximo cobro. |
| `rechazada` | sí | `mensaje` + botón para intentar de nuevo (`puede_reintentar: true`). Con `detalle_estado: "cancelada_por_usuario"`, rotular "Cancelado por el usuario". |
| `expirada` | sí | "El tiempo para pagar terminó" + intentar de nuevo. |
| `error` | sí | "Tu pago presentó una novedad, te contactaremos". **No** ofrecer reintento. |

404 `orden_no_encontrada` si el UUID no existe.

### `GET /comercio` — datos del comercio

Para los textos legales, la página de resultado y los avisos de pago pendiente. **Única fuente: Panel → "Configurar datos de la empresa"** (la misma de la factura); no copiarlos a mano en la landing.

```json
{
  "success": true,
  "data": {
    "razon_social": "GRUPO MEDICO Y DEPORTIVO VITAL FUT SAS",
    "nit": "901000000-1",
    "direccion": "Calle 1 # 2-3",
    "telefono": "3170000000",
    "correo": "contacto@ejemplo.com"
  }
}
```

Cualquier campo puede ser `null` si no está diligenciado. Sin datos de empresa solo llega `correo` (el de administración). No expone el representante legal.

## 5. Webhook (informativo para el front)

`POST /webhooks/placetopay` — lo llama PlacetoPay, no la landing. Es público, valida la firma (`sha256(requestId + status.status + status.date + secretKey)`), nunca confía en el cuerpo (re-consulta la sesión) y responde 200. Firma inválida → 401 y queda registrada en `webhooks_pasarela`. Si el `reference` del cuerpo no es el de la operación guardada para ese `requestId`, no se procesa, se audita (`referencia_no_coincide`) y se avisa a administración.

**URL a registrar con Avalpay/PlacetoPay por cada ambiente:** `{APP_URL}/api/webhooks/placetopay` (HTTPS).

## 6. Qué pasa después de la compra (débito automático)

| Momento | Qué hace el sistema |
|---|---|
| Día del pago | Cobra el mes 1, crea la persona y el usuario (si era nueva), activa el plan y envía la factura. Si ese primer cobro se rechaza, la tarjeta se elimina de inmediato y no hay débito. |
| + `seguro.dias_cobro` días | Cobra el seguro con la tarjeta inscrita (si aplica). |
| Cada mes, mismo día | Cobra la mensualidad con la tarifa de ese mes (o con el descuento que se le haya puesto desde el panel) y abre un nuevo periodo. |
| Primer rechazo de la mensualidad | **El plan se suspende de inmediato** (el cliente no puede ingresar a clases) y se avisa por correo con el número de intento. |
| Reintentos | **Máximo 3 intentos por cobro**, uno cada 3 días (día 0, 3 y 6). El "cobrar ahora" del panel cuenta como intento. Si uno se aprueba, el plan se reactiva con el periodo original. |
| Tercer rechazo de la mensualidad | **Baja total**: el cobro queda `fallido` (estado final), se invalida el token en la pasarela, el débito queda `cancelada` (motivo `mora`) y el cliente puede inscribirse de nuevo por la web. No existe un cuarto intento. |
| Rechazo **no recuperable** (tarjeta robada, perdida, vencida, bloqueada, cancelada, inválida, con orden de retención o de uso restringido) | Lo mismo, **al primer rechazo y sin reintentos** (motivo `tarjeta_invalida`). Al cliente no se le detalla la causa. |
| Seguro (o multa) rechazado 3 veces, o con rechazo no recuperable | Se invalida el token y no se cobra nada más; **el plan sigue hasta el final del mes ya pagado** (`cancelacion_programada`) y luego se cierra. Si el débito ya estaba en mora, baja total. |
| Pago en la sede | Solo mientras el cobro está vencido y **en reintento**: el admin registra el pago (efectivo, transferencia, datáfono), no se cobra la tarjeta, el plan se activa y se programa la siguiente mensualidad. |
| Último mes (`duracion_meses`) | Baja de la tarjeta al cobrar; el servicio va hasta el fin del periodo. |
| Cancelación | Desde el panel. Aplica el preaviso y la multa configurados en el plan (multa hoy en 0). Siempre termina con `instrument/invalidate`. |

**Qué rechazo no admite reintento** lo decide `CodigosRechazo::esNoRecuperable`: primero por el código de la pasarela (lista en `PAGOS_RECHAZOS_NO_RECUPERABLES`, editable sin desplegar) y, si el código no está, por el texto que envía la pasarela. La lista inicial (`04, 07, 14, 15, 33, 34, 36, 41, 43, 54, 59, 62, 78`) es una aproximación por el significado ISO 8583 de cada código: **hay que confirmarla con Avalpay**.

Si la pasarela no responde al invalidar, la baja del débito no se detiene: el token queda marcado y `pagos:sonda` lo reintenta (barre todo token activo que ya no tiene nada por cobrar). El cron, además, da de baja cualquier débito vigente que tenga una mensualidad `fallido` (caída a mitad del proceso o registros de la lógica anterior).

Si el cliente paga tarde, el periodo conserva sus fechas originales (los días de mora no se reponen). Única excepción: si paga cuando ese mes ya pasó completo, el periodo arranca el día del pago y el día de cobro se mueve a esa fecha.

## 7. Operación (backend)

Variables de entorno (ver `.env.example`):

| Variable | Uso |
|---|---|
| `PLACETOPAY_BASE_URL`, `PLACETOPAY_LOGIN`, `PLACETOPAY_SECRET_KEY` | Credenciales del sitio. Solo en `.env`. |
| `PLACETOPAY_EXPIRACION_MINUTOS` | Vigencia de la sesión (20). La certificación exige de 10 a 30: un valor fuera del rango se ajusta al límite. |
| `PLACETOPAY_IP_SERVIDOR` | IP de respaldo para los cobros iniciados por el servidor. Vacía = `127.0.0.1`. Normalmente no se usa: el cobro informa la IP y el navegador con que el cliente inscribió la tarjeta. |
| `PLACETOPAY_INDICADOR_SESION_SUSCRIPCION`, `…_PRIMER_COBRO`, `…_COBRO_RECURRENTE`, `…_SESION_PAGO` | Indicador MIT/CIT de cada operación (ver "Certificación"). Por defecto `CARDHOLDER_COF`, `CARDHOLDER_COF`, `MERCHANT_COF` y vacío (no se envía). |
| `PLACETOPAY_ACEPTAR_SHA1` | `false` cuando PlacetoPay confirme firma SHA-256. |
| `PAGOS_FRONT_URL` | URL de la landing; con ella se arma el retorno `/planes/resultado/{orden}`. |
| `PAGOS_TIPOS_WEB` | Tipos de plan que la web muestra y permite pagar. **En uso: `suscripcion,prepago`.** Si falta, se asume `suscripcion`. Ver "Qué planes salen en la web". |
| `PAGOS_REINTENTOS_MAX`, `PAGOS_REINTENTO_INTERVALO_DIAS` | Intentos por cobro (3, contando el del día de cobro y los del panel; **nunca más de 3**, aunque la variable diga otra cosa) y días entre uno y otro (3). |
| `PAGOS_RECHAZOS_NO_RECUPERABLES` | Códigos de rechazo que invalidan la tarjeta al primer intento, separados por coma. |
| `SANCTUM_EXPIRATION` | Minutos de vida del token de la API (720). La landing pide otro sola ante un 401. |
| `PAGOS_COBRO_MINIMO` | Valor mínimo en COP al que puede quedar un cobro con descuento (1000). |
| `PAGOS_CORREO_ADMIN` | Copia de los avisos. |
| `TRUSTED_PROXIES` | Si hay un proxy/CDN delante (Hostinger): sin esto `ordenes_pago.ip` guarda la IP del proxy y no la del comprador, que es la que se informa a la pasarela. |

Cron en Hostinger (uno solo): `* * * * * cd /ruta/al/proyecto && php artisan schedule:run >> /dev/null 2>&1`

| Comando | Cuándo | Qué hace |
|---|---|---|
| `suscripciones:cobrar` | 06:00 | Cobra lo que vence hoy y los reintentos programados; nunca envía un intento más allá del máximo. Da de baja los débitos con la mensualidad `fallido`. Acepta `--fecha=AAAA-MM-DD` para recuperar un día caído. Su línea de log incluye cuántos débitos hay en mora. |
| `control:diario` | 07:00 | Revisión diaria existente (no expira planes de débito que siguen cobrando). |
| `suscripciones:avisos` | 09:00 | Aviso 3 días antes del cobro y de tarjetas por vencer. |
| `pagos:sonda` | cada 10 min | Resuelve órdenes y cobros sin estado final; invalida en la pasarela todo token activo que ya no tiene nada por cobrar. (La certificación pide una sonda cada 15 min como máximo.) |

Dónde mirar: panel → **Débito automático** (suscripciones, cobros, intentos, auditoría) y **Pagos web**; log `storage/logs/pagos-AAAA-MM-DD.log`; tablas `pagos_auditoria`, `transacciones_pago`, `webhooks_pasarela`.

Gestión de un cobro desde el panel (detalle del débito, solo rol admin):

| Acción | Cuándo | Qué hace |
|---|---|---|
| **Cobrar ahora / Reintentar cobro** | Cobro vencido: el del día o en reintento | Cobra con la tarjeta inscrita. Muestra "Intento N de 3" y **cuenta dentro de los 3**: si es el último y se rechaza, se da de baja el débito y se elimina la tarjeta (el panel pide confirmación). |
| **Recibir pago por otro medio** | Mismo caso (no aplica a un cobro `fallido`) | Marca el cobro como pagado (efectivo, transferencia, datáfono, otro) sin tocar la tarjeta; activa el plan, factura y programa la siguiente cuota. Guarda recibo, observación y quién lo registró. |
| **Descuento a la mensualidad pendiente** | Antes de que se pague (incluso antes del vencimiento) | Baja el valor de **ese** cobro, por porcentaje o en pesos; nunca lo sube. Exige motivo, avisa al cliente y el mes siguiente vuelve a su tarifa. |
| **Auditoría** (`/suscripciones/auditoria`) | Siempre | Quién cobró, recibió pagos, aplicó descuentos, canceló o congeló, con fecha, IP y detalle. Filtros por usuario, acción, origen y fechas. |

### Certificación Avalpay/PlacetoPay: qué se envía y qué queda como evidencia

| Requisito | Cómo se cumple |
|---|---|
| Indicador MIT/CIT | `metadata.initiatorIndicator` en la **raíz** de la petición. Sesión de tokenización y primer cobro: `CARDHOLDER_COF`; cobros del cron y del panel: `MERCHANT_COF`; sesión de pago único: no se envía. Cada uno se cambia con su variable de entorno; un valor que la pasarela no admite detiene la operación antes de enviarla. Queda guardado en `transacciones_pago.request_data.initiatorIndicator`. |
| Referencia alfanumérica (máx. 32) | Orden `VFO{id}{4 letras}` (`VFO123AKHZ`), primer cobro `…C1`, cobros `VFS{id}{M\|S\|X}{ciclo}I{intento}{sufijo}` (`VFS45M3I23F9A`). El cliente HTTP no envía una referencia con otro formato. |
| Referencia enviada = guardada = devuelta | Si la pasarela (o el webhook) devuelve otra referencia, el resultado **no se aplica**: la operación queda en proceso, no se reenvía, se audita `referencia_no_coincide` y se avisa a administración. |
| Máximo 3 intentos e invalidación del token | Sección 6. Evidencia: 3 filas `collect` (`…I1`, `…I2`, `…I3`) y una fila `invalidate` aprobada en `transacciones_pago`. |
| IP y navegador del usuario final | Sesiones: los del comprador. Cobros con token: los que se guardaron al inscribir la tarjeta (`ordenes_pago.ip`, `user_agent`). |
| Reverso | Solo automático, ante un pago aprobado que no se puede convertir en plan. |
| Logs | `storage/logs/pagos-*.log` y `transacciones_pago` nunca guardan `secretKey`, `tranKey` ni tokens (`Redactor`). |

Al desplegar el cambio de formato de las referencias conviene no tener órdenes abiertas; si queda alguna con el formato anterior (`VFO123-A7K2`), su primer cobro sale igualmente con una referencia alfanumérica (`VFO123A7K2C1`).

Base de datos: `php artisan migrate`, o importar sobre una base existente `vitalfut_ajustes_pasarela_pagos.sql` (pasarela) y luego `vitalfut_ajustes_cobros_debito.sql` (descuento y pago en sede). Las dos vías dejan el mismo esquema.

## 8. Pruebas

- Automáticas: `php artisan test` (usa la base `vitalfut_test`; requiere el cliente `mysql` en el PATH). La pasarela se simula con `Http::fake()`.
- Sandbox: con las credenciales de prueba en `.env`, crear una orden y abrir la `process_url`. El webhook necesita una URL HTTPS pública; en local la orden se resuelve igual al consultar `GET /checkout/ordenes/{orden}` o con `php artisan pagos:sonda`.
- Simular meses: `php artisan suscripciones:cobrar --fecha=AAAA-MM-DD` solo acepta fechas pasadas o de hoy; para probar ciclos, mover `proximo_cobro` y `fecha_programada` en la base de pruebas.
- Las reglas de la certificación están cubiertas en `tests/Feature/Pagos/CertificacionPasarelaTest.php` (indicador, referencias, pago pendiente, validaciones), `CicloSuscripcionTest.php` y `PanelSuscripcionesTest.php` (3 intentos, rechazos no recuperables, invalidación).
