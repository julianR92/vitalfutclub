# Guía de integración de pagos para la landing Angular

Qué cambiar en `C:\projects\vitalfut-landing\` para vender planes con débito automático. El contrato completo de cada endpoint está en [API_PAGOS.md](API_PAGOS.md); aquí va el orden de trabajo, los tipos y las reglas de seguridad.

## 1. Flujo de pantallas

| Paso | Pantalla | Llamada | Notas |
|---|---|---|---|
| 1 | `/planes` | `GET /ciudades/{id}/planes` | Solo llegan planes comprables. Mostrar promo, permanencia y seguro. |
| 2 | Checkout: documento | `POST /checkout/cliente` | Si `puede_comprar` es `false`, mostrar `mensaje_bloqueo` y detenerse. |
| 3 | Checkout: datos | — | Solo si `existe` es `false`. |
| 4 | Checkout: confirmación | `POST /checkout/ordenes` | Resumen, seguro opcional, tres autorizaciones, botón "Pagar". |
| 5 | PlacetoPay | redirección a `process_url` | El usuario sale del sitio. |
| 6 | `/planes/resultado/:orden` | `GET /checkout/ordenes/{orden}` | Consulta hasta tener estado final. |

La web vende los dos tipos de plan (`PAGOS_TIPOS_WEB=suscripcion,prepago` en el backend), así que el checkout debe manejar ambos según `plan.tipo_plan`:

| | Débito automático (`suscripcion`) | Pago único (`prepago`) |
|---|---|---|
| Paso de fecha de inicio | No: empieza el día del pago | Sí: enviar `fecha_inicio` (de hoy a un mes después) |
| Casilla de autorización de débito | Obligatoria | No se muestra |
| Texto del botón | "Inscribir tarjeta y pagar" | "Pagar" |
| Seguro | "Se cobrará aparte el día N" | Se suma al total de hoy |
| Página de resultado | Muestra tarjeta y próximo cobro | Sin bloque de suscripción (`suscripcion: null`) |

Si más adelante el backend deja solo `suscripcion`, los planes de pago único simplemente dejan de llegar en la lista: el front no necesita cambios.

## 2. Tipos (`src/app/shared/types/`)

```ts
// plan-detail.ts — campos nuevos de PlanAPI
export interface TarifaPlan { mes_desde: number; mes_hasta: number | null; valor: number; }

export interface SeguroPlan {
  modo: 'no_aplica' | 'opcional' | 'obligatorio';
  valor: number;
  dias_cobro: number;      // débito: días después del primer pago
  vigencia_meses: number;
}

export interface PlanAPI {
  // ...campos actuales...
  tipo_plan: 'suscripcion' | 'prepago';
  comprable_en_linea: boolean;
  cobro_hoy: number;
  valor_recurrente: number | null;
  tarifas: TarifaPlan[];
  duracion_meses: number | null;
  permanencia_meses: number;
  preaviso_cancelacion_dias: number;
  acceso_todas_sedes: boolean;
  clases_ilimitadas: boolean;
  seguro: SeguroPlan;
}
```

```ts
// checkout.ts — nuevo
export interface ClienteCheckout {
  existe: boolean;
  nombre: string | null;      // enmascarado
  correo: string | null;      // enmascarado
  telefono: string | null;    // enmascarado
  puede_comprar: boolean;
  motivo_bloqueo: 'plan_activo' | 'suscripcion_activa' | 'pago_pendiente' | null;
  mensaje_bloqueo: string | null;
}

export interface CrearOrdenPayload {
  plan_id: number;
  documento: string;
  tipo_doc?: 'CC' | 'CE' | 'TI' | 'PPN';
  cliente?: { nombres: string; apellidos: string; correo: string; telefono: string; fecha_nacimiento: string; direccion?: string; };
  incluir_seguro?: boolean;
  fecha_inicio?: string;                // solo pago único
  acepta_terminos: boolean;
  acepta_tratamiento_datos: boolean;
  acepta_debito_automatico?: boolean;   // obligatorio en suscripcion
}

export type EstadoOrden = 'pendiente' | 'procesando' | 'aprobada' | 'rechazada' | 'expirada' | 'error';

export interface OrdenPago {
  orden: string;
  estado: EstadoOrden;
  es_final: boolean;
  tipo: 'suscripcion' | 'pago_unico';
  mensaje: string;
  detalle_estado: 'cancelada_por_usuario' | null;   // matiz de "rechazada"
  referencia: string;
  fecha: string;
  moneda: 'COP';
  monto_total: number;
  monto_cobrado: number;
  plan: { id: number; nombre_plan: string; tipo_plan: string } | null;
  pago: { estado: string; autorizacion: string | null; franquicia: string | null; banco: string | null; ultimos_digitos: string | null; fecha: string | null } | null;
  suscripcion: { activa: boolean; tarjeta: string | null; proximo_cobro: string | null; valor_proximo_cobro: number | null; permanencia_hasta: string | null } | null;
  seguro: { incluido: boolean; valor: number; cobrado_en_este_pago: boolean; fecha_cobro: string | null };
  process_url: string | null;
  expira_en: string | null;
  puede_reintentar: boolean;
  contacto: ContactoComercio;                         // mostrar en pendiente, procesando y error
}

export interface ContactoComercio { telefono: string | null; correo: string | null; }
export interface PagoPendiente { referencia: string; monto: number; moneda: string; fecha: string | null; }
export interface Comercio { razon_social: string | null; nit: string | null; direccion: string | null; telefono: string | null; correo: string | null; }

export interface ErrorApi {
  success: false; code?: string; message: string; errors?: Record<string, string[]>;
  pago_pendiente?: PagoPendiente;   // solo en el 409 pago_pendiente
  contacto?: ContactoComercio;      // ídem
}
```

## 3. Servicio (`PlanesService` o un `PagosService` nuevo)

```ts
consultarCliente(documento: string) {
  return this.http.post<{ success: true; data: ClienteCheckout }>(`${this.apiUrl}/checkout/cliente`, { documento });
}

crearOrden(payload: CrearOrdenPayload, llave: string) {
  return this.http.post<{ success: true; data: OrdenPago }>(`${this.apiUrl}/checkout/ordenes`, payload, {
    headers: { 'Idempotency-Key': llave },
  });
}

consultarOrden(orden: string) {
  return this.http.get<{ success: true; data: OrdenPago }>(`${this.apiUrl}/checkout/ordenes/${orden}`);
}
```

- La llave de idempotencia se genera **una vez** al entrar a la confirmación (`crypto.randomUUID()`) y se reutiliza si el `POST` falla por red. Se cambia solo cuando el usuario inicia una compra nueva.
- Dejar de usar `getClientePorDocumento` (`GET /cliente/{documento}`) y `verificarPlanActivo`: `POST /checkout/cliente` responde las dos cosas.

## 4. Checkout (`pages/planes/plan-checkout`)

**Paso documento.** Con `existe: true` saltar directo a la confirmación mostrando `nombre`, `correo` y `telefono` tal como llegan (ya enmascarados). No guardar nada más del cliente.

**Paso datos (cliente nuevo).** Ajustar las validaciones a las del servidor:

| Campo | Regla |
|---|---|
| Tipo de documento | Enviar el código: `CC`, `CE`, `TI`, `PPN`. |
| Nombres y apellidos | Máximo **25** caracteres cada uno (hoy el front permite 50). |
| Celular | Solo dígitos, 7 a 12. |
| Fecha de nacimiento | `AAAA-MM-DD`, no futura. |
| Dirección | Opcional, máximo 150. |

**Confirmación.** Mostrar, con los valores que vienen del plan:

- "Hoy pagas `cobro_hoy`."
- Si hay promoción (`tarifas.length > 1`): "Meses `mes_desde`–`mes_hasta`: `valor`; después `valor_recurrente` al mes."
- Permanencia: "Fidelidad mínima de `permanencia_meses` meses" (si es mayor que 0).
- Seguro: si `modo` es `opcional`, casilla "Agregar seguro por `valor`"; si es `obligatorio`, informarlo. En débito: "Se cobrará el `seguro.valor` a tu tarjeta `dias_cobro` días después".
- Tres casillas sin marcar por defecto, todas obligatorias: términos y condiciones, tratamiento de datos personales, y autorización de débito automático ("Autorizo a VitalFut a cobrar mensualmente a mi tarjeta el valor del plan hasta que cancele"), cada una con enlace a su texto.
- Botón "Pagar" deshabilitado mientras se envía (evita doble clic).

**Al recibir la orden (201):**

```ts
const url = new URL(orden.process_url!);
if (url.protocol !== 'https:' || !environment.hostsPasarela.includes(url.host)) {
  throw new Error('URL de pago no reconocida');
}
this.checkoutService.clearCheckout();        // no dejar datos personales en el navegador
sessionStorage.setItem('vitalfut_orden', orden.orden);
window.location.href = orden.process_url!;
```

`environment.hostsPasarela`: `['checkout.test.avalpaycenter.com']` en pruebas y el host de producción que entregue Avalpay. No es un secreto.

**Errores.** Mostrar `message`; con `errors`, pintarlos junto al campo (`cliente.nombres`, `acepta_terminos`, …). Ver la tabla de códigos en [API_PAGOS.md](API_PAGOS.md).

## 5. Página de resultado (`/planes/resultado/:orden`)

1. Ruta nueva en `PagesRoutingModule` (queda en `/planes/resultado/:orden`) con su propio componente y estilos (el presupuesto de estilos por componente es de 15 kb). Agregar `Disallow: /planes/resultado/` en `robots.txt` y `noindex`.
2. Validar que `:orden` tenga forma de UUID antes de llamar a la API.
3. **Esperar el token**: al volver de la pasarela en la misma pestaña el token sigue en `sessionStorage`, pero si la pestaña es nueva hay que esperar el login de servicio antes de consultar.
4. Consultar `GET /checkout/ordenes/{orden}` cada 3 segundos hasta `es_final: true` o hasta 2 minutos (el límite es 40 por minuto).
5. Pintar según el estado (tabla de [API_PAGOS.md](API_PAGOS.md), sección 4). Si a los 2 minutos sigue `pendiente` o `procesando`: "Tu pago sigue en validación, te avisaremos por correo" y dejar de consultar.
6. Con `aprobada`, mostrar el comprobante: comercio, referencia, fecha, valor, autorización, tarjeta (`franquicia` + `ultimos_digitos`), plan, próximo cobro y seguro.
7. Con `pendiente` y `process_url` distinto de `null`, botón "Continuar con el pago" (misma validación de host).
8. Nunca decidir el resultado por parámetros de la URL: solo por lo que responde la API.

### Retomar un pago que quedó sin terminar

**El problema.** Si el cliente llega a la pasarela y se sale sin pagar ni cancelar (cierra la pestaña o da "atrás"), la orden queda `pendiente` hasta que vence la sesión (20 minutos). Mientras tanto `POST /checkout/cliente` responde `puede_comprar: false` con `motivo_bloqueo: "pago_pendiente"`, y sin más ayuda el cliente solo puede esperar.

**La solución.** La landing recuerda la última orden que creó y, si el bloqueo es por esa orden, le ofrece volver a la misma sesión de pago. No requiere nada nuevo del backend: `GET /checkout/ordenes/{orden}` ya devuelve `process_url` mientras la sesión siga vigente.

1. **Al crear la orden** (201), guardar en `localStorage` solo el identificador, sin datos personales:

   ```ts
   localStorage.setItem('vitalfut_orden_abierta', JSON.stringify({ orden: orden.orden, documento, creada: Date.now() }));
   ```

   Se usa `localStorage` y no `sessionStorage` porque debe sobrevivir a que el cliente cierre la pestaña.

2. **Cuando `POST /checkout/cliente` responde `pago_pendiente`**, revisar si hay una orden recordada para ese mismo documento. Si no la hay (otro navegador u otro equipo), mostrar el mensaje actual: "Ya hay un pago en proceso… espera unos minutos" y el botón de ayuda.

3. **Si la hay**, consultar `GET /checkout/ordenes/{orden}` y actuar según el estado:

   | Estado | Qué hacer |
   |---|---|
   | `pendiente` con `process_url` | Mostrar "Tienes un pago sin terminar" con dos botones: **Continuar con el pago** (redirige a `process_url`, con la misma validación de host) y **Usar otro documento**. Opcional: mostrar hasta qué hora puede retomarlo con `expira_en`. |
   | `pendiente` sin `process_url` | La sesión acaba de vencer. Borrar la orden recordada y volver a llamar `POST /checkout/cliente`: ya debe responder `puede_comprar: true`. |
   | `procesando` | "Tu pago está siendo validado". No ofrecer otro pago; llevar a `/planes/resultado/{orden}`. |
   | `aprobada` | Llevar a `/planes/resultado/{orden}`. |
   | `rechazada`, `expirada` | Borrar la orden recordada y volver a llamar `POST /checkout/cliente` para continuar con una compra nueva. |
   | `error` | Mostrar el `mensaje` y el botón de ayuda. No ofrecer otro pago. |
   | 404 | Borrar la orden recordada y mostrar el mensaje normal de bloqueo. |

4. **Limpiar la orden recordada** en cuanto la página de resultado reciba un estado final (`es_final: true`), y descartarla si tiene más de 24 horas.

Notas:

- Retomar la sesión **no** crea otra orden ni usa otra `Idempotency-Key`: es la misma sesión de la pasarela.
- La orden conserva las condiciones del plan del momento en que se creó. Si el plan cambió de precio entretanto, al retomar se cobra lo que el cliente vio al iniciar.
- Para que el cliente no quede bloqueado, conviene explicarle en la pasarela que use **"No deseo continuar"** si se arrepiente: eso lo devuelve al sitio y la orden queda rechazada al instante, lista para un nuevo intento.
## 6. Seguridad del front (obligatorio antes de publicar)

| # | Cambio | Por qué |
|---|---|---|
| 1 | `auth.interceptor.ts`: agregar `Authorization` **solo** si la URL empieza por `environment.apiUrl`. | Hoy el token viaja a terceros (p. ej. `ipapi.co`). |
| 2 | Ante un 401, repetir el login de servicio una vez y reintentar la petición. | Hoy un token revocado deja la pestaña inservible. |
| 3 | Quitar `SECRET_KEY` de `enviroments.prod.ts` y borrar `encryption.service.ts`. | Todo lo del entorno queda en el bundle público. |
| 4 | Dejar de versionar el archivo de entorno (hoy el `.gitignore` tiene otro nombre), usar `fileReplacements` y **rotar la contraseña del usuario de servicio**. | La contraseña actual está en el historial de git. |
| 5 | Estado del checkout en `sessionStorage`, con vencimiento, y sin datos del cliente existente. | Hoy quedan datos personales en `localStorage` sin límite de tiempo. |
| 6 | Eliminar rutas y componentes de la plantilla (`login`, `register`, `checkout`, `blog-*`) y agregar una página 404 real. | `/planes/login` escribe contraseñas en la consola; `**` muestra los planes. |
| 7 | `.htaccess`: forzar HTTPS, `Strict-Transport-Security`, `Content-Security-Policy` (propio + API + Google Analytics + fuentes) y `Permissions-Policy`. | Hoy no hay CSP ni HSTS. |
| 8 | Actualizar Angular 18 al último parche y Swiper. | `npm audit` reporta 1 vulnerabilidad crítica y 4 altas. |
| 9 | No usar `innerHTML` ni `enableHtml` de toastr con textos de la API. | Evita XSS si algún mensaje trae HTML. |
| 10 | Nada de PlacetoPay en el front: ni login, ni secret, ni llamadas directas. | La pasarela exige que todo sea servidor a servidor. |

## 7. Textos legales (bloquean la salida a producción)

Páginas nuevas enlazadas desde el checkout y el pie de página:

- Términos y condiciones de la compra (incluye la frase del comprobante: "una vez cancelado no es reembolsable ni congelable", si sigue vigente).
- Política de tratamiento de datos personales (Ley 1581 de 2012).
- Condiciones del débito automático: valor por mes, día de cobro, permanencia, preaviso de cancelación y qué pasa si el cobro falla: el plan se suspende desde el primer rechazo; se hacen hasta 3 intentos (días 0, 3 y 6); si los 3 fallan, o el banco indica que la tarjeta ya no se puede cobrar (vencida, bloqueada, reportada), se da de baja el plan y se eliminan los datos de la tarjeta, y el cliente puede inscribirse de nuevo; si lo que falla es el seguro, se elimina la tarjeta y el plan termina al final del mes ya pagado. Mientras el cobro está en reintento también se puede pagar en la sede.

La versión aceptada se guarda en cada orden (`PAGOS_VERSION_TEXTOS` en el backend): al cambiar los textos, avisar para subir la versión.

## 8. Lista de verificación

- [ ] Compra de cliente nuevo y de cliente existente en sandbox.
- [ ] Documento con plan activo: no llega a la pasarela.
- [ ] Doble clic en "Pagar": una sola orden.
- [ ] Cerrar la pestaña en la pasarela y volver a `/planes/resultado/{orden}`: muestra el estado correcto.
- [ ] Salir de la pasarela sin pagar y volver al checkout con el mismo documento: ofrece "Continuar con el pago" y regresa a la misma sesión.
- [ ] Tarjeta rechazada: mensaje claro y opción de reintentar.
- [ ] Recargar la página de resultado: no cambia nada ni repite cobros.
- [ ] Sin datos personales en `localStorage` después de pagar.
- [ ] El token de servicio no aparece en peticiones a otros dominios.

## 8. Certificación Avalpay/PlacetoPay (24-12-2026)

Cambios del backend que la landing debe reflejar. El detalle por archivo está en `PLAN_CERTIFICACION_AVALPAY.md` del repositorio de la landing; el contrato, en [API_PAGOS.md](API_PAGOS.md).

| Qué | Dónde llega | Qué hace la landing |
|---|---|---|
| Resumen completo en todos los estados | `referencia`, `estado`, `fecha`, `moneda`, `monto_total` de la orden | Mostrarlos también en rechazada, expirada, pendiente, procesando y error. |
| Cancelación del usuario | `detalle_estado: "cancelada_por_usuario"` | Rotular "Cancelado por el usuario" (la orden sigue llegando `rechazada`). |
| Contacto del comercio | `contacto` en la orden, en el 409 `pago_pendiente` y en `POST /checkout/cliente` | Mostrarlo en pendiente, procesando, error y en el aviso de pago pendiente. No escribirlo a mano. |
| Pago pendiente | `pago_pendiente {referencia, monto, moneda, fecha}` + `message` con la plantilla de la pasarela | Mostrar el mensaje, la referencia, el valor y el contacto. |
| Datos del comercio | `GET /comercio` | Razón social, NIT, dirección, teléfono y correo de los textos legales y de la página de resultado. |
| Validaciones | Documento por tipo, nombres solo letras, celular `^3[0-9]{9}$` | Las mismas reglas en el formulario (ver API_PAGOS.md §4). |
| Token de servicio | Vence a las 12 horas (`SANCTUM_EXPIRATION`) | Nada nuevo: el interceptor ya repite el login ante un 401. |

Pendientes que no dependen del código: logo oficial de Avalpay en el resumen previo al pago, página de preguntas frecuentes con el documento de Avalpay, textos legales aprobados y host real de la pasarela al salir a producción.
