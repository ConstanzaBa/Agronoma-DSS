# Agrónoma DSS

Agrónoma es un **Sistema de Soporte a la Toma de Decisiones (DSS)** orientado a productores agropecuarios. La plataforma integra información de campo, telemetría, clima, almacenamiento y mercado para generar **indicadores, alertas y recomendaciones explicables y trazables**, orientadas a facilitar decisiones operativas y comerciales.

- **Aplicación:** [agronoma.site](https://agronoma.site)
- **Documentación de APIs:** [agronoma.site/docs](https://agronoma.site/docs)
- **Documentación académica:** [Carpeta Documentacion](https://github.com/ConstanzaBa/Agronoma-DSS/tree/a56ea87bdde2451dbcd6e683dbdd44d111b8c4a0/Documentacion)
- **DER:** [Diagrama en dbdiagram.io](https://dbdiagram.io/d/Agronoma-6ad3c942fe5cc8bda2e64285)

- **Presentación:** [agronoma.site/presentaciones/pdc.html](https://agronoma.site/presentaciones/pdc.html)
- **Informe de amenazas:** [informe-de-amenazas.pdf](https://agronoma.site/informes/informe-de-amenazas.pdf)
- **Informe de consultoría:** [Agrónoma DSS - Consultoría.pdf](https://agronoma.site/informes/Agr%C3%B3noma%20DSS%20-%20Consultor%C3%ADa.pdf)

### Tableros
- **Presentación:** [agronoma.site/presentaciones/infi.html](https://agronoma.site/presentaciones/infi.html)
- **Requerimientos del Tablero:** [Requerimientos Tablero Estratégico Agrónoma DSS.pdf](https://agronoma.site/informes/Requerimientos%20Tablero%20Estrat%C3%A9gico%20Agr%C3%B3noma%20DSS.pdf)
- **Anexo de Objetivos y KPI:** [Anexo - Objetivos y KPI del Tablero Agroproductivo.pdf](https://agronoma.site/informes/Anexo%20-%20Objetivos%20y%20KPI%20del%20Tablero%20Agroproductivo.pdf)

## Proyecto académico

Agrónoma fue desarrollado en el marco de la materia **Programación Distribuida y Componentes**.

**Integrantes:**

- Constanza Baigorria
- Valentina Rosales Mercado

## Problema que resuelve

La información necesaria para tomar decisiones agropecuarias suele encontrarse distribuida entre planillas, registros manuales y distintas fuentes externas. Datos como la humedad del suelo, las precipitaciones, la temperatura, el stock de los silos, las cotizaciones de granos y el tipo de cambio deben analizarse de manera conjunta para obtener información útil.

Agrónoma centraliza estos datos, los relaciona entre sí y aplica reglas de negocio explícitas para transformarlos en **indicadores, alertas y recomendaciones**. De esta manera, la plataforma permite identificar situaciones que requieren atención, como la necesidad de riego o intervención, posibles riesgos asociados al almacenamiento y oportunidades de comercialización.

**Objetivo general:** desarrollar una plataforma distribuida, segura y escalable, organizada en servicios independientes, que facilite la toma de decisiones agropecuarias mediante información integrada, reglas transparentes y resultados trazables.

## Funcionalidades principales

- **Cuentas y usuarios:** contratación simulada de planes, creación de la cuenta con su administrador, primer ingreso obligatorio, perfil, cambio y recuperación de contraseña.
- **Empleados:** incorporación mediante códigos de estancia con vencimiento, de un solo uso.
- **Campo:** gestión de establecimientos (estancias), lotes, sensores, lecturas y registros de lluvia. Las lecturas son idempotentes y toleran llegar fuera de orden. Incluye una simulación de sensores para el administrador, cuando está habilitada.
- **Clima:** consulta de clima y pronóstico mediante Open-Meteo, con respaldo en el último dato almacenado ante indisponibilidad del servicio externo.
- **Silos:** gestión de silos y silobolsas, mediciones de temperatura y humedad, movimientos de entrada y salida, capacidad y stock derivado, con control de concurrencia e idempotencia.
- **Mercado:** cotizaciones de soja, maíz y trigo, tipo de cambio e insumos; margen por hectárea por cuenta; **índice de oportunidad de venta** con historial y reglas explicables.
- **Alertas:** generación de alertas a partir de eventos de Campo, Silos y Mercado; objetivos de precio por cuenta; ciclo de vida de la alerta (`active` → `attended` → `resolved`); consulta por API, distribución en tiempo real mediante **Server-Sent Events (SSE)** y envío opcional por correo electrónico.
- **Tablero agregado:** el Gateway ofrece un resumen de lotes, silos y alertas activas en una sola consulta (`/v1/resumen`).

## Arquitectura

```
Frontend React
      |
      v
API Gateway
      |
      +--> Auth
      +--> Campo
      +--> Silos
      +--> Mercado
      +--> Alertas
```

El frontend consume exclusivamente el **API Gateway**, que es la única puerta de entrada pública del backend y mantiene desacoplados los servicios internos.

La plataforma está organizada en servicios independientes, cada uno con una responsabilidad delimitada y **su propia base de datos MySQL/MariaDB**. El Gateway no posee base de datos: solo mantiene estado efímero en caché (identidad de tokens, estado de circuit breakers y contadores de rate limit), que puede reiniciarse sin pérdida.

Los servicios no comparten tablas ni credenciales de base de datos, y no realizan `JOIN` entre bases. Las relaciones entre dominios se representan mediante **referencias lógicas**, como `cuenta_id`, `establecimiento_id`, `usuario_id` y `tipo_cultivo_id`. Cuando una operación requiere información de otro dominio, se consulta mediante las APIs correspondientes.

Los eventos fluyen en un solo sentido, de los productores hacia Alertas:

```
Campo ----+
Silos ----+--> outbox --> RabbitMQ (o HTTP) --> Alertas --> alertas / SSE / correo
Mercado --+
```

## Servicios

| Servicio | Responsabilidad principal |
|---|---|
| `api` | API Gateway. Valida tokens con Auth, resuelve identidad y contexto, construye las cabeceras internas, enruta a los cinco servicios, aplica CORS, rate limiting, timeouts, reintentos de `GET` y circuit breaker, emite el Request ID, bloquea `/interno/*`, sirve el proxy SSE y expone `/v1/resumen` y `/v1/estado`. Sin base de datos ni reglas de negocio. |
| `auth` | Identidad de personas y dispositivos: usuarios, login, tokens propios (de persona y de dispositivo), validación de tokens para otros servicios, contratación, primer ingreso, perfil, cambio y recuperación de contraseña, y registro de empleados. |
| `campo` | Dueño de la cuenta (plan y límites), estancias, lotes, empleados y su asignación, códigos de estancia, sensores, lecturas, lluvia, clima y catálogo de cultivos. Es la **autoridad de contexto** (cuenta, rol y estancia de cada usuario). |
| `silos` | Silos, mediciones de temperatura y humedad, movimientos y stock, con control de concurrencia. Ofrece un resumen interno por silo. |
| `mercado` | Cotizaciones, divisas e insumos (datos globales); supuestos de margen, margen por hectárea e índice de oportunidad de venta (datos privados por cuenta); webhook de cotizaciones. |
| `alertas` | Procesamiento de eventos, evaluación de reglas, generación y gestión de alertas, objetivos de precio, feed SSE y envío opcional de correo. |
| `front` | Aplicación web desarrollada con React. |

### Modelo de cuenta

La **cuenta** es la unidad principal de aislamiento de datos y pertenece al dominio de Campo; Auth solo conserva la referencia lógica en el usuario administrador.

Cada contratación crea una cuenta junto con su administrador (uno por cuenta). El administrador no es un empleado: no consume cupo y tiene permisos administrativos sobre todos los recursos de su cuenta.

Los empleados se incorporan mediante un **código de estancia** generado por el administrador. El código es aleatorio, de un solo uso, revocable y con vencimiento; se guarda únicamente como huella (HMAC-SHA256) y se muestra una sola vez, al crearlo. La cuenta y la estancia del empleado se determinan a partir del código, por lo que el cliente no puede elegirlas durante el registro.

Una **estancia** representa un establecimiento perteneciente a una cuenta. Los empleados operan solo sobre la estancia a la que fueron asignados; el administrador accede a todas las de su cuenta. La baja de una estancia o de un empleado es lógica y se coordina con Auth (Auth primero, Campo después).

Campo resuelve el contexto de acceso a partir de su propia base en cada pedido:

```
{ usuario_id, cuenta_id, rol, establecimiento_id }
```

(`establecimiento_id` es nulo para el administrador.) Los demás servicios reciben este contexto ya resuelto y lo usan para validar cuenta y, cuando corresponde, estancia.

### Planes y límites

| Plan | Estancias | Lotes | Sensores | Empleados |
|---|---|---|---|---|
| `core` | 1 | 5 | 10 | 2 |
| `pro` | 5 | 50 | 100 | 10 |
| `enterprise` | Sin límite | Sin límite | Sin límite | Sin límite |

Los límites son definidos y aplicados por Campo (`403 limite_plan` al excederlos). El cambio de plan es simulado: un cambio a un plan inferior (**downgrade**) se rechaza cuando el uso actual supera algún límite del nuevo plan (`409 plan_incompatible`), de modo que una cuenta nunca queda inconsistente con su plan.

## API Gateway

El Gateway concentra la seguridad de borde y la contención de fallos:

- **Autenticación:** valida cada Bearer token con Auth. Solo un `401 token_invalido` de Auth cierra la sesión; cualquier otro fallo de Auth produce `503`.
- **Identidad y contexto:** reconstruye desde cero las cabeceras `X-*` hacia los servicios; ninguna cabecera del cliente se copia. Para Silos, Mercado y Alertas (y para `/v1/resumen`) pide además el contexto de cuenta y estancia a Campo en cada pedido, sin caché y con falla cerrada.
- **Rutas:** tres rutas públicas (`login`, `registro`, `contratacion`); el resto exige Bearer. Las rutas de negocio siguen el esquema `/v1/{servicio}/{ruta}`.
- **Aislamiento de rutas internas:** cualquier ruta con el segmento `interno` (o intentos de evasión) responde `404` y no se reenvía.
- **Tokens de dispositivo:** el Gateway aplica sus permisos y solo les permite `POST /v1/campo/lecturas`.
- **Primer ingreso:** mientras esté pendiente, solo se permite consultar la identidad, completar el primer ingreso y cerrar sesión.
- **Rate limiting:** por IP en las rutas públicas, por persona o dispositivo en las autenticadas, y un límite específico para tokens rechazados por Auth. Responde `429` con `Retry-After`.
- **Resiliencia:** timeouts por servicio, reintento solo de `GET` (nunca tras agotar un timeout) y circuit breaker por servicio (ver [Tolerancia a fallos](#tolerancia-a-fallos-y-consistencia)).
- **Request ID:** el Gateway genera siempre un UUID por pedido y lo propaga a los servicios, a los logs y a la respuesta.
- **Fachadas propias:** `GET /v1/resumen` (consulta en paralelo lotes, silos y alertas activas; siempre responde con `parcial` y `omisiones` si algún bloque falla), `GET /v1/estado` (diagnóstico, deshabilitado por defecto y solo para administradores) y el proxy SSE de Alertas.
- **Sin autorización de negocio:** la autorización fina por rol y recurso la deciden los servicios.

## Autenticación y autorización

Auth es responsable de la autenticación y de la emisión y revocación de tokens.

Los tokens son **Bearer opacos** y Auth almacena únicamente su hash SHA-256. Existen dos tipos:

- **Tokens de persona:** vigencia de 24 horas, sin refresh; admiten múltiples sesiones.
- **Tokens de dispositivo (sensor):** poseen únicamente el permiso `lecturas:crear`, no vencen automáticamente, hay uno por dispositivo (emitir uno nuevo reemplaza al anterior) y pueden revocarse y regenerarse. Campo los solicita a Auth al dar de alta un sensor y los revoca al eliminar un lote o dar de baja una estancia.

El inicio de sesión limita los intentos fallidos (por correo e IP) para reducir el riesgo de fuerza bruta.

El **Gateway** mantiene una caché de corta duración de la validación (60 s para personas, 5 s para dispositivos; no se cachea una identidad con primer ingreso pendiente, y el logout borra la entrada). Una vez validada la identidad, construye las cabeceras internas. Los servicios de negocio confían únicamente en esas cabeceras y realizan sus propias validaciones de aislamiento: Silos, Mercado y Alertas filtran por cuenta y, para empleados, por estancia; Campo no usa las cabeceras de contexto y recalcula el contexto desde su base a partir del usuario.

Este esquema impide que un cliente falsifique `usuario_id`, `cuenta_id` o `establecimiento_id` mediante cabeceras HTTP.

### Roles y registro de empleados

El administrador de una cuenta **solo puede crearse mediante el proceso de contratación**. El endpoint `/registro` está reservado para la incorporación de empleados con código de estancia.

Los roles de empleado son:

- productor
- ingeniero_agronomo
- asesor_tecnico
- contratista
- otro

El rol funcional es una etiqueta inmutable: **no otorga permisos distintos** entre empleados. Los servicios solo distinguen entre administrador y no administrador.

## Contratación, correo y primer ingreso

La contratación es simulada y no utiliza una pasarela de pagos.

Durante el proceso, Auth crea al administrador con una contraseña temporal y solicita a Campo la creación de la cuenta. Una vez confirmada, se envía un correo de bienvenida con **Laravel Mail**. La operación se trata como una transacción distribuida con compensación: si el correo falla, la contratación se anula (se elimina el usuario y se compensa en Campo) y responde `503`.

Por ello, la contratación y la recuperación de contraseña requieren un transporte de correo real: con el mailer `log` o `array` ambas responden `503`.

El administrador se crea con `primer_ingreso_pendiente = true` y debe completar el primer ingreso con una contraseña **distinta de la temporal**.

**Contraseñas:** el cambio exige la contraseña actual y cierra las demás sesiones. La recuperación envía por correo un token de un solo uso con vigencia limitada; el pedido siempre responde `202` (sin revelar si el correo existe), se procesa después de responder y, al restablecer, cierra todas las sesiones. Ambos flujos tienen límite de intentos.

## Comunicación entre componentes

Las operaciones sincrónicas usan **HTTP/REST**. La comunicación orientada a eventos usa **RabbitMQ** como transporte principal, con **HTTP como respaldo**. Alertas procesa los eventos de forma asíncrona y expone un canal **SSE** hacia el frontend.

### REST y APIs internas

Las rutas públicas consumidas por el frontend siguen el esquema:

```
/v1/{servicio}/{ruta}
```

Las rutas `/interno/*` están destinadas a la coordinación entre servicios y a las tareas periódicas: obtención de contexto, validación de pertenencia de una estancia, validación de tokens, gestión de tokens de dispositivo, compensaciones, entrega de eventos, resumen de silo, procesamiento de la cola de Alertas y actualización de precios.

Están protegidas con `X-Gateway-Secret` y **no se exponen por el proxy del Gateway**. Los servicios adoptan el `X-Request-Id` recibido únicamente cuando el pedido trae un secreto válido y el identificador tiene formato seguro; de lo contrario, generan uno propio. Se registra en los logs y se propaga entre servicios para trazar una solicitud distribuida.

Dependencias síncronas entre servicios:

| Origen | Destino | Para qué |
|---|---|---|
| Gateway | Auth | Validar tokens |
| Gateway | Campo | Resolver el contexto de cuenta y estancia |
| Auth | Campo | Crear la cuenta, registrar empleados y compensar |
| Campo | Auth | Emitir y revocar tokens de dispositivo, desactivar usuarios |
| Silos | Campo | Validar la estancia y el cultivo al crear o editar silos |
| Mercado | Silos | Obtener el resumen del silo para calcular el índice |
| Mercado | Campo | Catálogo de cultivos (con caché y última copia buena) |
| Alertas | Auth | Resolver el destinatario del correo |

### Comunicación orientada a eventos

Campo, Silos y Mercado publican eventos que consume Alertas.

| Evento | Productor | Routing key |
|---|---|---|
| `lectura_recibida` | Campo | `lectura.recibida` |
| `silo_temperatura` | Silos | `silo.temperatura` |
| `cotizacion_actualizada` | Mercado | `cotizacion.actualizada` |
| `indice_venta_calculado` | Mercado | `indice.venta` |

Los eventos usan el contrato **v2**:

```
{
  event_id,
  tipo,
  version: 2,
  ocurrido_en,
  datos
}
```

`event_id` es un UUID que identifica al evento y habilita la deduplicación. Alertas identifica el evento por `tipo` y verifica que la routing key del transporte corresponda. Dentro de `datos` viajan:

- `cuenta_id`;
- `establecimiento_id`, excepto en `cotizacion_actualizada`, que es un evento global;
- `actor_usuario_id`, informativo;
- `destinatario_usuario_id`, donde `null` indica que el evento corresponde a toda la cuenta o estancia.

Alertas mantiene compatibilidad de lectura con eventos v1, que normaliza a la forma actual.

## Outbox y entrega de eventos

Campo, Silos y Mercado usan el patrón **Transactional Outbox**: cada evento se inserta en la tabla `eventos_salida` **dentro de la misma transacción de base de datos que modifica el estado de negocio**.

```
Transacción de negocio
        |
        +--> cambio de estado
        |
        +--> evento en eventos_salida
        |
        v
      COMMIT
        |
        v
   despacho posterior
```

El evento no depende de que RabbitMQ o Alertas estén disponibles durante la operación original: el despacho ocurre después. Se dispara tras responder el pedido que generó el evento y mediante un **cron HTTP externo** que invoca `POST /interno/despachar-eventos` en cada productor.

Estados del evento:

```
pendiente
    |
    +--> enviado
    |
    +--> fallido
```

Los envíos fallidos se reintentan con backoff creciente, hasta 8 intentos por defecto. Siempre se reenvía el mismo `event_id`. Un evento pasa a `fallido` tras agotar los intentos o ante un rechazo definitivo del receptor (HTTP `400` o `422`). Los eventos `fallido` **no se reencolan solos**: se recuperan manualmente con `reencolar_fallidos` en el mismo endpoint de despacho.

La garantía del productor es **at-least-once**: mientras el evento esté en la outbox, el sistema intenta entregarlo. No se garantiza entrega exactamente una vez, por eso Alertas deduplica mediante `event_id`.

## RabbitMQ / CloudAMQP

El transporte principal es **RabbitMQ** (CloudAMQP) cuando `COLA_DRIVER=rabbitmq`:

```
Exchange: agrotech.eventos
Queue:    alertas.eventos
```

La topología (exchange, cola y bindings) se declara en el broker, no en los servicios. Los productores publican mediante la API HTTP de gestión de RabbitMQ y consideran exitosa la publicación solo si el broker confirma que el mensaje fue **enrutado**. Alertas lee la cola mediante esa misma API: no mantiene un consumidor permanente.

## Fallback HTTP

Si RabbitMQ falla, rechaza el mensaje o no lo enruta, el productor envía el mismo evento por HTTP a:

```
POST /api/v1/interno/eventos
```

Si ambos canales fallan, el evento queda `pendiente` y se reintenta con backoff. Con cualquier valor de `COLA_DRIVER` distinto de `rabbitmq`, se usa únicamente HTTP. Mercado protege ambos canales con circuit breakers propios.

## Procesamiento de eventos en Alertas

Alertas es la única consumidora de los eventos. Los eventos recibidos por RabbitMQ o por HTTP convergen en una **cola Laravel respaldada por base de datos** (tablas `jobs` y `failed_jobs`) como jobs `ProcesarEvento`, con 3 intentos por job y backoff creciente. Si un mensaje no puede encolarse, queda registrado en `failed_jobs`.

No hay un worker permanente: la cola se drena en pasadas acotadas, protegidas por un candado para evitar ejecuciones superpuestas. Una pasada lee mensajes de RabbitMQ (si corresponde), procesa los jobs pendientes y realiza una purga diaria de la tabla de eventos procesados. Se dispara:

1. Tras `POST /interno/eventos`, unos segundos después de responder.
2. Con `POST /interno/procesar-cola`, que permite además recuperar selectivamente trabajos de `failed_jobs` (nunca eventos inválidos ni correos).
3. Mediante el comando programado `alertas:drenar`, si se ejecuta el Scheduler de Laravel.

### Consistencia e idempotencia

Cada evento se procesa en una única transacción que registra el `event_id`, avanza el control de orden y crea o escala las alertas; si algo falla, se revierte y el evento puede reprocesarse. Un `event_id` repetido se descarta sin error.

Además, Alertas mantiene el orden **por entidad** (lote, silo, índice, cotización): un evento anterior al último aplicado se descarta como obsoleto, sin alerta ni error. Esto evita que reintentos o desorden produzcan alertas repetidas o reviertan el estado.

Existe una limitación deliberada en la lectura de RabbitMQ: los mensajes se retiran del broker (`ack_requeue_false`) antes de persistirse como jobs. Si falla esa persistencia, el mensaje puede perderse o quedar en `failed_jobs`, y no se republica. El sistema prioriza **at-least-once en el productor y procesamiento idempotente en Alertas**, sin garantía absoluta de entrega.

## Server-Sent Events

Alertas expone un feed SSE para notificar al frontend. Es una **notificación, no un registro**: la fuente de verdad es la API REST.

El endpoint público, a través del Gateway, es:

```
GET /v1/alertas/alertas/feed
Authorization: Bearer <token>
```

Como el flujo usa Bearer token, el frontend lo consume con `fetch` y lectura del stream en lugar de `EventSource`, que no admite cabeceras personalizadas.

- **Duración acotada:** cada conexión dura unos 25 s en Alertas y hasta 35 s en el Gateway; el cliente reconecta.
- **Reanudación:** el cursor se fija con `Last-Event-ID` (o `desde_id`).
- **Eventos del feed:** `sync` al abrir, con el cursor y la ventana de escalados; `alerta` para alertas nuevas (el único que avanza `Last-Event-ID`); `alerta_escalada` cuando una alerta activa sube de severidad (ventana de 30 s al abrir, sin `id`); y mensajes `keep-alive` periódicos.
- **Sin cambios de estado:** el feed no informa atenciones ni resoluciones; los clientes convergen por REST.
- **Errores:** antes de iniciar el flujo, el Gateway responde errores HTTP reales; ya iniciado, emite un único `event: error` terminal y cierra la conexión.

```
retry: 3000
: keep-alive

id: <id>
event: alerta
data: <json>
```

Por esto el frontend combina SSE con **polling REST**, que además refresca el estado de las alertas existentes. Si el feed no está disponible, el cliente continúa solo con polling.

## Webhook de Mercado

Mercado expone un webhook para que un proveedor externo envíe cotizaciones:

```
POST /api/v1/webhooks/cotizaciones
```

Está **fuera del API Gateway** porque lo invoca un sistema externo, por lo que se autentica por el contenido y no por identidad de usuario:

- **HMAC-SHA256** sobre el cuerpo HTTP original, recibido en `X-Firma`; se valida antes de interpretar el JSON.
- **`timestamp` firmado** dentro del cuerpo, con una ventana de validez y una tolerancia limitada hacia el futuro.
- **Rate limiting por IP.**
- **Validación** de fecha, precio y cultivo (contra el catálogo de Campo) antes de consumir el `event_id`.
- **Deduplicación atómica** por `event_id`: la cotización, el evento de outbox y el marcado como procesado se confirman en una única transacción, por lo que los reintentos del proveedor no se procesan dos veces.

Las cotizaciones recibidas por esta vía se guardan con fuente `webhook` y publican `cotizacion_actualizada`.

## DSS

Agrónoma implementa un **DSS basado en reglas de negocio y ponderaciones explícitas**. No se utiliza Machine Learning: cada decisión puede inspeccionarse, explicarse y reproducirse a partir de los datos de entrada y las reglas aplicadas.

### Datos y precios

Los datos de Mercado se dividen en **globales** (cotizaciones, divisas, insumos: los lee cualquier usuario autenticado y ninguna cuenta los escribe) y **privados** (supuestos de margen e índice de venta: solo administrador, aislados por cuenta).

Los precios provienen de proveedores externos (granos.ar y DolarAPI), del webhook firmado y de carga manual por rutas internas (insumos y dólar). Cuando hay varias fuentes para el mismo dato, prevalece `manual`, luego `webhook` y luego `api`. Las respuestas indican la `fuente` y si el dato está `desactualizada`. Las rutas públicas de escritura de datos globales responden siempre `403 dato_global`.

### Reglas de alertas

Las reglas son globales y se cargan por seeders (no se editan por API). Cada tipo de alerta se emite con severidad `critical`, `warning` o `info`, y para cada tipo y entidad existe como máximo **una alerta activa**: una nueva evaluación puede escalarla a una severidad mayor, nunca degradarla.

| Regla | Origen | Criterio |
|---|---|---|
| `moisture` | Lectura de sensor | Humedad del suelo: `< 15 %` crítica, `< 25 %` advertencia |
| `no_rain` | Lectura de sensor | 15 días o más sin lluvia registrada manualmente: advertencia |
| `silo_temp` | Medición de silo | Temperatura del núcleo por encima del límite del silo: advertencia; más de 5 °C por encima: crítica |
| `market` | Índice de venta | Veredicto `sell`: informativa |
| `price_target` | Cotización | Cotización que cumple el objetivo de precio de la cuenta: informativa, con enfriamiento de 24 h |

Las alertas `market` y `price_target` son visibles solo para el administrador. Las lecturas simuladas generan alertas pero no envían correo.

### Índice de oportunidad de venta

Mercado calcula, para un silo, un puntaje de `0` a `100` como suma de cinco reglas ponderadas, cada una con su resultado y una pista:

| Regla | Peso |
|---|---|
| Margen por hectárea | 25 |
| Tendencia de precio (último precio vs. promedio de 30 días) | 25 |
| Humedad del grano (≤ límite del cultivo) | 20 |
| Temperatura del núcleo (≤ límite del silo) | 15 |
| Stock disponible | 15 |

```
0 ─────────────────────────────────────────── 100
        wait (< 50)   review (≥ 50)   sell (≥ 80)
```

El veredicto es `wait` siempre que no haya stock, y `sell` exige que pasen tanto el margen como la tendencia. El resultado incluye las reglas aplicadas, lo que permite explicar y auditar cada recomendación.

El margen por hectárea se calcula a partir de supuestos por cuenta y cultivo: ingreso bruto, retenciones, costos directos, fertilizante y comerciales.

### Persistencia e idempotencia del índice

```
GET  → consultar el último resultado persistido
POST → calcular y persistir un nuevo resultado
```

El `GET` solo consulta: no recalcula, no llama a otros servicios ni genera eventos. El `POST` usa una `clave_idempotencia` (UUID): repetir la misma operación devuelve el resultado ya guardado sin duplicar filas ni volver a publicar eventos, y reutilizar la clave en otro silo responde `409`. El cálculo no espera a los proveedores de precios.

## Tecnologías

### Backend

- PHP / Laravel
- MySQL / MariaDB
- REST / JSON
- Scramble (OpenAPI)
- RabbitMQ mediante CloudAMQP (API HTTP de gestión)
- Laravel Queue (cola en base de datos) para el procesamiento interno de Alertas
- Laravel Mail (SMTP)
- Server-Sent Events (SSE)

### Frontend

- React 18
- Vite
- React Router
- Tailwind CSS
- Leaflet / React Leaflet
- Lucide React

### Integraciones externas

- **Open-Meteo:** clima y pronósticos.
- **granos.ar:** cotizaciones de soja, maíz y trigo.
- **DolarAPI:** tipo de cambio oficial.

## Seguridad

La seguridad se distribuye entre el Gateway y los servicios de cada dominio.

- Contraseñas y tokens se almacenan solo como hash. Los tokens de persona vencen y todos son revocables.
- Los tokens de dispositivo tienen mínimo privilegio (`lecturas:crear`), se aplican también en el Gateway con falla cerrada y se revocan antes de eliminar un lote o dar de baja una estancia.
- El Gateway reconstruye las cabeceras de identidad y contexto: no se copia ninguna cabecera del cliente, ni siquiera el Request ID.
- Campo es la autoridad de contexto y no confía en cabeceras de cuenta, rol o estancia.
- Los servicios internos aceptan únicamente pedidos con `X-Gateway-Secret` (comparación en tiempo constante, falla cerrada) y el Gateway bloquea `/interno/*`.
- Los recursos se aíslan por cuenta en todos los servicios y por estancia para empleados en Campo, Silos y Alertas. Un recurso ajeno se trata como inexistente (`404`); como excepción, el historial del índice de venta de un silo ajeno devuelve `200` con `data: []`.
- El webhook de Mercado exige HMAC-SHA256, ventana temporal, rate limiting, validación de datos y deduplicación atómica; sus secretos son independientes de los demás.
- Los códigos de estancia son aleatorios, de un solo uso, con vencimiento y revocables, y se guardan solo como huella.
- Hay límites de intentos en login, cambio y recuperación de contraseña, y rate limiting por IP, persona y dispositivo en el Gateway.
- Recuperación de contraseña con respuesta uniforme, token hasheado de un solo uso y cierre de sesiones.
- CORS con orígenes permitidos explícitos.
- Respuestas de error JSON uniformes (`{codigo, mensaje, detalles?}`) sin trazas ni credenciales, y logs sin información sensible.

## Tolerancia a fallos y consistencia

- **Gateway:** timeouts por servicio; reintento solo de `GET` y nunca tras un timeout; **circuit breaker** por servicio (5 fallos consecutivos abren el circuito 30 s, luego una llamada de prueba). Los 5xx con `codigo` se propagan sin afectar al breaker. Cada capa termina en un `503 servicio_no_disponible` uniforme. Con la caché de validación, los tokens vigentes siguen funcionando si Auth cae.
- **Tablero degradable:** `/v1/resumen` devuelve los bloques disponibles e indica en `omisiones` los que fallaron.
- **Eventos:** Transactional Outbox, dos canales de entrega (RabbitMQ y HTTP) y reintentos con backoff; deduplicación por `event_id` y control de orden en Alertas.
- **Operaciones distribuidas:** contratación y registro de empleados se compensan entre Auth y Campo; las compensaciones son idempotentes y las bajas se coordinan con Auth primero.
- **Idempotencia y unicidad:** lecturas (`dispositivo` + `secuencia`), lluvia y movimientos de silo (`clave_idempotencia`), índice de venta (cuenta + clave) y eventos y webhooks (`event_id`).
- **Concurrencia:** los movimientos de stock usan transacción y `lockForUpdate()` sobre la fila del silo, por lo que dos salidas simultáneas se serializan. El stock no se almacena: se deriva de los movimientos y no puede desfasarse.
- **Proveedores externos:** clima y mercado usan timeouts, circuit breaker y el último dato almacenado (`desactualizada`). Las lecturas de Mercado responden con lo guardado y actualizan después de responder.
- **Salud:** cada servicio expone `GET /health/live` y `GET /health/ready`. En los servicios de negocio `ready` verifica la base de datos; en el Gateway, la configuración. `GET /v1/estado` ofrece un diagnóstico agregado.

## Despliegue

Todos los componentes se despliegan en **cPanel**, cada uno en su propio subdominio (ver [URLs públicas](#urls-públicas)), y cada servicio Laravel con su propia base MySQL/MariaDB. La configuración de cada servicio (secreto compartido entre servicios, URLs de los demás servicios, transporte de eventos, credenciales de base de datos, de RabbitMQ y de correo, origen permitido para CORS) se define mediante variables de entorno propias, cuyos valores **no forman parte del repositorio**.

Requisitos de infraestructura:

- **Un transporte de correo SMTP real**, necesario para la contratación y la recuperación de contraseña.
- **RabbitMQ (CloudAMQP)** con el exchange, la cola y los bindings de las cuatro routing keys declarados en el broker.
- **Base MySQL/MariaDB** por servicio; Silos depende de ella para el bloqueo de filas.

El hosting no ejecuta procesos permanentes: no hay workers ni un Scheduler continuo. Las tareas periódicas se disparan con **cron HTTP externos** que invocan los endpoints `/interno/*` de cada servicio, enviando el secreto compartido en `X-Gateway-Secret` (configurado en el servicio de cron, no en el repositorio). Como el Gateway bloquea `/interno/*`, estas llamadas se dirigen **directamente al subdominio del servicio**.

| Servicio | Tarea periódica | Endpoint interno |
|---|---|---|
| Campo | Despacho de la outbox (cada minuto) | `POST /interno/despachar-eventos` |
| Campo | Marcado de códigos de estancia vencidos (cada hora) | `POST /interno/marcar-codigos-vencidos` |
| Silos | Despacho de la outbox | `POST /interno/despachar-eventos` |
| Mercado | Despacho de la outbox | `POST /interno/despachar-eventos` |
| Mercado | Actualización de precios (con el modo diferido, también se actualiza tras responder las lecturas) | `POST /interno/actualizar-precios` |
| Alertas | Drenado de la cola y lectura de RabbitMQ | `POST /interno/procesar-cola` |

Además de los cron, el despacho y el drenado se activan oportunistamente tras los pedidos que generan eventos. Si no hay tráfico ni cron, los eventos permanecen en la outbox o en RabbitMQ hasta la siguiente oportunidad. Para Auth, la purga de tokens vencidos corre a diario si el planificador de Laravel está activo; de lo contrario, se ejecuta de forma ocasional durante los logins exitosos.

El webhook de Mercado se publica directamente en el subdominio de Mercado, sin pasar por el Gateway. El feed SSE se sirve a través del Gateway con conexiones de duración acotada y reconexión del cliente.

## Limitaciones conocidas

Las limitaciones responden al alcance del proyecto académico y a la infraestructura disponible.

- La contratación es simulada: sin pasarela de pago ni verificación de correo.
- No hay integración con sensores físicos reales: las lecturas se envían a la API con un token de dispositivo o se generan con la simulación.
- Se usa un **único secreto compartido** entre servicios, para tráfico de clientes e interno: quien lo posea puede declararse de cualquier cuenta. El bloqueo de `/interno/*` depende por completo del Gateway.
- La revocación de tokens no es instantánea por la caché de validación del Gateway: hasta 60 s para personas y 5 s para dispositivos (fuera de `/v1/auth/*`). Los tokens de persona no tienen refresh.
- Los tokens de dispositivo no vencen automáticamente (se revocan o regeneran).
- No hay workers ni scheduler permanente: la entrega de eventos y el drenado de Alertas dependen del tráfico y de los cron HTTP.
- Los eventos `fallido` no se reencolan automáticamente.
- Existe una ventana de pérdida potencial entre el retiro del mensaje de RabbitMQ y su persistencia como job en Alertas.
- El estado del Gateway (caché de tokens, breakers y rate limit) y la caché de los servicios son locales al servidor; los límites por IP se comparten detrás de un proxy.
- El feed SSE no informa cambios de estado de las alertas y no limita las conexiones simultáneas.
- La baja de una estancia y el borrado de un lote requieren que Auth confirme; si no, no se realizan.
- No hay reactivación ni reasignación de empleados, ni cambio de rol.
- Las cargas de datos globales de Mercado no tienen vía pública; la carga manual existe solo por rutas internas y no cubre cotizaciones de granos.
- Los seeders incluyen datos de demostración que no deben ejecutarse en producción.
- La infraestructura no cuenta con replicación ni alta disponibilidad completa.

## Estructura del repositorio

```
front/               Frontend React
api/                 API Gateway
auth/                Identidad y tokens
campo/               Cuenta, estructura agrícola, sensores y clima
silos/               Almacenamiento y stock
mercado/             DSS comercial
alertas/             Motor de alertas
documentacion-api/   Contratos OpenAPI
docs/                Documentación académica
```

Cada directorio principal corresponde a un componente de la arquitectura; la separación del repositorio refleja la separación de responsabilidades entre servicios.

## URLs públicas

| Componente | URL |
|---|---|
| Frontend | [https://agronoma.site](https://agronoma.site) |
| API Gateway | [https://api.agronoma.site](https://api.agronoma.site) |
| Auth | [https://auth.agronoma.site](https://auth.agronoma.site) |
| Campo | [https://campo.agronoma.site](https://campo.agronoma.site) |
| Silos | [https://silos.agronoma.site](https://silos.agronoma.site) |
| Mercado | [https://mercado.agronoma.site](https://mercado.agronoma.site) |
| Alertas | [https://alertas.agronoma.site](https://alertas.agronoma.site) |

El frontend se comunica exclusivamente con el **API Gateway**. Los demás subdominios corresponden a servicios internos y no forman parte de la superficie de acceso del cliente.

## Tablero Estratégico de Desempeño Agroproductivo

Agrónoma incorpora un **Tablero Estratégico de Desempeño Agroproductivo** que transforma datos de Campo, Silos, Alertas y Mercado en objetivos, KPI e indicadores orientados a priorizar decisiones.

El tablero diferencia entre:

- **Objetivo SMART:** define el resultado estratégico esperado, su meta y su horizonte temporal.
- **KPI:** mide directamente el cumplimiento de un objetivo estratégico. Tiene fórmula, unidad, meta, severidad, frecuencia, horizonte temporal y una decisión asociada.
- **Indicador de apoyo:** aporta contexto para explicar un KPI o facilitar una decisión, pero no tiene una meta estratégica propia.

En total se utilizan **5 objetivos SMART, 9 KPI y 8 indicadores de apoyo**.

### O1 · Confiabilidad de la información

**Objetivo SMART:** mantener al menos el **95 % de las lecturas esperadas durante los últimos 7 días** y no superar el **5 % de sensores sin actividad** en cada medición diaria.

**KPI**
- **1.1 · Cobertura de telemetría:** porcentaje de franjas esperadas que recibieron una lectura válida. **Meta ≥ 95 % · ventana móvil de 7 días.**
- **1.2 · Sensores sin actividad:** porcentaje de sensores activos que no transmitieron dentro del intervalo esperado. **Meta ≤ 5 % · estado actual.**

**Indicador de apoyo**
- **1.3 · Latencia de telemetría (P95):** percentil 95 del tiempo transcurrido entre medición y recepción. Se mide diariamente y muestra una tendencia de 7 días.

### O2 · Control hídrico

**Objetivo SMART:** conseguir que al menos el **90 % de las jornadas-lote evaluables de los últimos 15 días** transcurran sin una condición hídrica crítica sostenida sin atención.

**KPI**
- **2.1 · Jornadas-lote sin condición crítica sostenida:** proporción de jornadas-lote evaluables sin humedad inferior al 15 % durante 6 horas o más sin atención. **Meta ≥ 90 % · ventana móvil de 15 días.**

**Indicadores de apoyo**
- **2.2 · Horas bajo umbral crítico:** tiempo acumulado con humedad del suelo inferior al 15 %.
- **2.3 · Recurrencia hídrica:** cantidad de alertas de humedad y falta de lluvia durante el período.

### O3 · Respuesta ante condiciones críticas

**Objetivo SMART:** atender dentro de **24 horas al menos el 90 % de las alertas críticas evaluables durante los últimos 30 días** y no mantener ninguna alerta crítica sin atender durante más de **48 horas**.

**KPI**
- **3.1 · Alertas críticas atendidas en 24 h:** porcentaje de críticas evaluables atendidas dentro del plazo. **Meta ≥ 90 % · ventana móvil de 30 días.**
- **3.2 · Tiempo medio de atención:** promedio de horas entre el inicio de la condición crítica y su atención. **Meta ≤ 24 h · ventana móvil de 30 días.**
- **3.3 · Backlog crítico vencido:** cantidad de alertas críticas abiertas durante más de 48 horas. **Meta = 0 · estado actual.**

### O4 · Riesgo de almacenamiento

**Objetivo SMART:** mantener al menos el **95 % de las toneladas almacenadas en condición segura** y conseguir que toda condición crítica de almacenamiento genere una alerta durante la misma jornada.

**KPI**
- **4.1 · Toneladas en condición segura:** porcentaje del stock con medición vigente y sin condición crítica. **Meta ≥ 95 % · estado actual con tendencia de 7 días.**
- **4.4 · Condiciones críticas alertadas el mismo día:** porcentaje de episodios críticos que generaron una alerta durante la misma jornada. **Meta = 100 % · ventana móvil de 30 días.**

**Indicadores de apoyo**
- **4.2 · Toneladas bajo riesgo:** stock almacenado en silos con condición crítica.
- **4.3 · Utilización de capacidad:** relación entre stock actual y capacidad disponible.

### O5 · Cobertura para la decisión comercial

**Objetivo SMART:** disponer de **cotización vigente e índice de venta vigente para el 100 % del stock actual**.

**KPI**
- **5.1 · Cobertura comercial del stock:** porcentaje del stock con cotización de hasta 3 días e índice de venta de hasta 7 días. **Meta = 100 % · estado actual con tendencia de 7 días.**

**Indicadores de apoyo**
- **5.2 · Toneladas con señal de venta:** stock cuyo último índice recomienda revisar una oportunidad de venta.
- **5.3 · Valor de referencia del stock:** valor estimado según toneladas almacenadas y última cotización disponible.
- **5.4 · Margen esperado por hectárea:** ingreso estimado neto de retenciones y costes considerados por Mercado.

### Metas, evolución y severidad

Los KPI no se presentan únicamente como valores aislados. Cada resultado se compara con una **meta explícita** y, cuando corresponde, se representa mediante estados de **cumplimiento, desvío leve, medio o crítico**.

La evolución temporal también es explícita. Cada KPI utiliza el horizonte correspondiente al proceso que mide: **estado actual, 7, 15 o 30 días**. La frecuencia de medición, la vigencia del dato y el horizonte de evaluación son conceptos independientes.

El tablero complementa los KPI con **evolución gráfica, comparación con la meta, detalle progresivo (drill-down) y una matriz de priorización**, de modo que un desvío pueda relacionarse con el lote, silo, lectura o alerta que lo explica y con la decisión asociada.

### Telemetría de Campo

Agrónoma no dispone actualmente de sensores físicos. Campo utiliza sensores operativos simulados cuya telemetría forma parte de los datos de la cuenta. Esto es independiente del **Modo demostración del Tablero**, que utiliza un conjunto de datos alternativo y claramente identificado.


