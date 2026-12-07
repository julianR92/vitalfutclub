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
| Entorno local | Laragon en Windows (`http://vitalfut.test`) |

## Comandos

```bash
composer install
npm install && npm run dev        # assets del panel (mix); npm run prod para producción
php artisan serve                 # o usar el vhost de Laragon
php artisan control:diario        # revisión diaria de planes + cumpleaños (ver abajo)
php artisan schedule:run          # el cron de producción dispara control:diario a las 07:00
php artisan test                  # solo existen los tests por defecto de Jetstream
```

`GET /clear` (solo admin) limpia caché/config/vistas desde el navegador; existe porque el hosting no da acceso cómodo a consola.

## Estructura

```
app/Http/Controllers/Api/   Controladores de la API pública (Ciudad, Cliente, Plan)
app/Http/Controllers/       AuthController (login API) + controladores del panel
app/Http/Livewire/          Componentes del panel: Persona, PerPlanes, Ingreso, Plan, Sede, Empresa, Reportes
app/Http/Middleware/CheckRole.php   middleware `role:admin,profesor`
app/Console/Commands/Revision.php   comando control:diario
app/Models/                 Modelos Eloquent (app/Models_old/ es código muerto)
routes/api.php              API para la landing
routes/web.php              Panel, agrupado por rol
resources/views/            Blade; livewire/ para componentes; factura/ para PDFs
docs/API_EXAMPLES.md        Ejemplos de la API (ver "Diferencias con la documentación")
docs/PLR_Vitalfut_Comunidad_App.md  Propuesta de app móvil futura (no implementada)
vitalfut.sql                Dump de estructura completo
```

## Base de datos

**Las migraciones están incompletas**: solo cubren las tablas iniciales de 2022 y una de 2026. Tablas como `ciudades`, `planes_detalles`, `medida_*`, `sorteo*`, `torneo*`, `congelacion_planes`, `sede_user`, `pasarelas_pago`, `transacciones_pago` y varias columnas de `planes`/`sedes`/`per_planes` se crearon a mano. Para montar el proyecto se importa `vitalfut.sql`; no confiar en `migrate:fresh`. Si se cambia el esquema, crear la migración **y** actualizar el dump.

### Modelo de dominio

```
ciudades 1─N sedes 1─N planes 1─N planes_detalles
personas 1─1 users (users.persona_id)         users N─N sedes (sede_user)   sedes.user_id = profesor a cargo
personas 1─N per_planes N─1 planes            per_planes N─1 sedes
per_planes 1─N ingreso        (cada fila = una clase asistida)
per_planes 1─1 factura        (PDF en storage)
per_planes 1─N transacciones_pago N─1 pasarelas_pago   (aún sin uso)
personas 1─N congelacion_planes
medida_sesiones 1─N medida_detalles N─1 personas
sorteo 1─N sorteo_jugadores / sorteo_equipos 1─N sorteo_equipo_jugador
torneo 1─N torneo_jugadores
```

| Tabla | Qué es | Notas |
|---|---|---|
| `personas` | Datos personales de todo el mundo (clientes y staff) | `documento` único; `direccion` y `correo` NOT NULL; `nombres`/`apellidos` máx. 25 caracteres |
| `users` | Cuenta de acceso | `rol`: `admin`, `profesor`, `recepcion`, `cliente`; `estado` 1/0 |
| `ciudades` | Ciudades | `codigo` único, `estado` 1/0 |
| `sedes` | Canchas/sedes | pertenece a ciudad; `user_id` profesor a cargo |
| `planes` | Catálogo de planes | `valor` (int COP), `descuento` % (0-100), `tipo_plan` `prepago`\|`suscripcion`, `visible_web`, `status`, `orden` |
| `planes_detalles` | Beneficios mostrados en la web | `tipo`: `beneficio`\|`restriccion`\|`caracteristica` |
| `per_planes` | Plan comprado por una persona | `estado` 1 activo / 0 inactivo; `numero_clase` = clases **totales** compradas; `cantidad_plan` multiplicador |
| `ingreso` | Asistencia a clase | `user_id` = quien registró |
| `factura` | Factura PDF de un `per_plan` | `ruta_factura` |
| `congelacion_planes` | Histórico de congelaciones | `tipo` `I` individual / `M` masivo |
| `medida_sesiones` / `medida_detalles` | Medidas corporales y tests físicos | único (`medida_sesion_id`,`persona_id`) |
| `sorteo*` | Sorteo de equipos balanceados por clasificación 1-5 | |
| `torneo*` | Torneos y jugadores inscritos | tablas en latin1 |
| `pasarelas_pago` / `transacciones_pago` | Preparadas para pagos en línea | modelos creados, **sin controladores ni rutas** |

`Plan` expone accessors (no columnas): `precio_final = valor − valor·descuento/100`, `tiene_descuento`, `ahorro`.

### Reglas de negocio clave

- **Venta de plan** (`Livewire/PerPlanes/Modal::guardar`): `fecha_fin = fecha_inicio + cantidad_plan × numero_dias`; `numero_clase = cantidad_plan × numero_clases`; `total_plan = cantidad_plan × precio_final`. Crea `per_planes` (estado 1), genera la factura PDF en `storage/app/public/facturas/{documento}/`, guarda `factura` y encola un correo con adjunto. Solo ofrece planes `prepago` con `status = 1`.
- **Clases restantes** = `per_planes.numero_clase − COUNT(ingreso)`. No hay contador almacenado.
- **Ingreso a clase** (`Livewire/Ingreso/Ingreso` y `QrScanner`): busca por documento un `per_plan` con estado 1 y registra una fila en `ingreso`.
- **`control:diario`** (07:00 Bogotá): por cada `per_plan` activo avisa por correo si vence hoy o si queda 1 clase, y lo pasa a `estado = 0` si la fecha venció o las clases se agotaron. Además envía el resumen de cumpleaños del día. Los correos van también a una dirección de administración fija en el código.
- **Congelación**: suma `diferencia` días a `fecha_fin` de un plan (`I`) o de todos los activos (`M`) y deja registro.
- **Solapamiento de fechas** (verify-plan): `fecha_inicio <= fin_solicitado AND fecha_fin >= inicio_solicitado`.

## Roles y rutas del panel (`routes/web.php`)

Todas bajo `auth:sanctum` + `verified`; el rol se controla con `role:` (`CheckRole`, aborta con 403).

| Rol | Acceso |
|---|---|
| todos | `/` dashboard |
| `cliente` | `/persona/historico`, `/mis-medidas` |
| `admin`, `profesor` | personas, ingreso (+ escáner QR), reportes, medidas, torneos, sorteos |
| `admin` | empresa, ciudades, sedes, planes (+ detalles), tablero, usuarios, congelación, `/clear` |

El rol `recepcion` existe como constante en `User` pero ninguna ruta lo usa.

Patrón habitual del panel: vista Blade + endpoint `.../getData` que devuelve JSON para DataTables; los CRUD nuevos (ciudades, sedes, planes) usan `Route::resource`, los antiguos usan Livewire con modales.

## API para la landing Angular (`routes/api.php`)

Base: `{APP_URL}/api`. Middleware `api` → `throttle:api` = **60 req/min** por usuario o IP. Respuestas con forma `{ success, data | message | errors }` (excepto login, staff y `/user`).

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

Detalles que no son obvios:

- **Login**: body `{ email, password }` donde `password` viaja en **Base64** (`base64_decode` en el servidor). Devuelve `{ token, user: { name, email, rol } }`; el token se llama `vital-token` y no expira (`sanctum.expiration = null`). Cada login crea un token nuevo en `personal_access_tokens`.
- **`/cliente/{documento}`**: solo dígitos, máx. 20; hace join con `users` y exige `rol = 'cliente'`. Una persona sin usuario o con otro rol responde 404.
- **`/verify-plan`**: `fecha_inicio >= hoy`, `fecha_fin > fecha_inicio`; busca la persona sin filtrar por rol.
- **`/staff`**: `{ members: [{ id, name, profile_photo_path }] }`. El primer miembro está fijo en el código con foto en `{APP_URL}/assets/img/vitalfut/...`; el resto son `users` con rol `profesor` y estado 1.
- **`/ciudades/{id}/planes`**: filtra `visible_web = 1` pero **no** `status = 1` (a diferencia de `/planes/visibles`). Ordena por `orden`, luego `valor`.
- **CORS** (`config/cors.php`): orígenes `http://localhost:4200`, `https://vitalfutclub.com`, `http://localhost:8100`; `supports_credentials = true`. Un origen nuevo hay que añadirlo aquí.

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
3. Paso documento: `GET /cliente/{documento}`. Con 200 salta a fecha de inicio; con 404 pide los datos personales (solo se guardan en el navegador).
4. Confirmación: arma un payload `{ plan, sede_id, cliente, fecha_inicio, fecha_fin }` con `fecha_fin = fecha_inicio + numero_dias` y **termina abriendo WhatsApp** con el resumen. No se envía nada al backend.

### Pendiente para cerrar la venta en línea

- No existe endpoint para crear `personas`/`users` desde la web ni para crear un `per_plan`.
- La pasarela de pago no está integrada: faltan rutas, controladores y webhook sobre `pasarelas_pago` / `transacciones_pago`.
- `verify-plan` debería llamarse antes de confirmar para evitar planes solapados.
- Al implementarlo, reutilizar la lógica de `PerPlanes/Modal::guardar` (cálculo de fechas, factura, correo) en lugar de duplicarla; el payload del front ya trae los campos necesarios, pero el servidor debe recalcular precio y fechas a partir de `plan_id`.

### Contrato compartido

Un cambio en la forma de las respuestas de `Api\*Controller` obliga a actualizar `plan-detail.ts` / `ciudad.ts` y los componentes de `src/app/pages/planes/`. Las sedes de la landing (ids UUID en `sedes.json`) no están enlazadas con `sedes.id` del backend; el único vínculo real es `plan.sede` que llega en la API.

## Precauciones al editar

- **Nombre del modelo `PerPLanes`**: el archivo es `app/Models/PerPLanes.php` pero el código lo referencia también como `PerPlanes` y `Perplanes`. En Windows funciona; en Linux el autoload PSR-4 distingue mayúsculas. Usar siempre `PerPLanes` en código nuevo y no renombrar el archivo sin revisar todas las referencias.
- `PerPLanes::getClasesRestantesAttribute` usa `$this->plan`, pero la relación se llama `planes`; además trata `numero_clase` como clases usadas. No usar ese accessor: calcular con el conteo de `ingreso`.
- `PlanApiController@getPlanesVisibles` hace `orderBy('precio_final')` en la consulta SQL y `precio_final` es un accessor, no una columna; por lectura del código debería fallar con 500 (no se ejecutó para confirmarlo). La landing no lo usa hoy.
- `Factura`, `Ingreso`, `Sorteo*`, `Torneo*` y `SedeUser` no definen `$fillable`: se guardan asignando propiedades, no con `create()`.
- Muchas acciones destructivas del panel son rutas `GET` (`/torneo/delete/{id}`, `/users/delete/{id}`, ...). Mantener el patrón existente salvo que se pida refactorizar.
- Los correos se envían con `Mail::...->queue()`; con `QUEUE_CONNECTION=sync` salen en la misma petición.
- El usuario de servicio de la landing y su contraseña quedan dentro del bundle JS público. Cualquier endpoint bajo `auth:sanctum` de `routes/api.php` es, en la práctica, accesible por cualquiera: no exponer ahí datos sensibles ni operaciones de escritura sin una validación adicional.
- No commitear `.env`. No copiar credenciales del `environment` de Angular a este repositorio.
- Mensajes de commit del repo: `feat(descripcion en español)` / `fix(...)`.
