# Contrato de eventos hacia Alertas (v2)

Cubre B-07 (contrato único), B-08 (orden) y, en el Grupo 4, la retención de `eventos_procesados`, la visibilidad de `market`/`price_target` y los campos de trazabilidad. Descripción formal: `resources/contratos/eventos.v2.schema.json`.
Fuente de verdad en código: `App\Servicios\ContratoEventos` (tipos, routing keys, normalización) y `ValidadorEventos` (reglas).
`tests/Unit/ContratoEventosTest` falla si el schema, el validador y el registro dejan de coincidir.

## Sobre

| Campo | Regla |
|---|---|
| `event_id` | UUID (v2). Alertas deduplica por él. |
| `tipo` | `lectura_recibida`, `silo_temperatura`, `indice_venta_calculado`, `cotizacion_actualizada`. Alertas decide **por `tipo`**. |
| `version` | `2`. Alertas también acepta `1` (ver "Compatibilidad"). |
| `ocurrido_en` | UTC con microsegundos (`2026-11-28T13:23:45.123456Z`), fijado por el productor al crear el evento. No puede estar más de `EVENTOS_TOLERANCIA_FUTURO_SEGUNDOS` (300) en el futuro. |
| `datos` | Según el tipo (abajo). |

## `tipo` ↔ `routing_key`

| tipo | routing_key | productor | entidad de orden |
|---|---|---|---|
| `lectura_recibida` | `lectura.recibida` | Campo | `lote:{lote_id}` |
| `silo_temperatura` | `silo.temperatura` | Silos | `silo_temp:{silo_id}` |
| `indice_venta_calculado` | `indice.venta` | Mercado | `indice:{silo_id}` |
| `cotizacion_actualizada` | `cotizacion.actualizada` | Mercado | `cotizacion:{tipo_cultivo_id}` |

La routing key del transporte se comprueba contra esta tabla: `routing_key` del cuerpo en `POST /interno/eventos` (si no corresponde → `422 validacion`, detalle `routing_key`) y `routing_key` del mensaje en RabbitMQ (→ `failed_jobs`). Si el transporte no la informa, no se comprueba.

## Campos de identidad y pertenencia (iguales en todos los tipos)

| Campo | Significado | Nunca se usa para |
|---|---|---|
| `cuenta_id` | Cuenta propietaria. **Obligatorio** en los tres eventos de cuenta; **debe ser `null`/ausente** en `cotizacion_actualizada` (global). Lo fija el productor, nunca el cliente. | — |
| `establecimiento_id` | Estancia. **Obligatorio** en los tres eventos de cuenta; `null`/ausente en el global. Define quién la ve entre los empleados. | — |
| `actor_usuario_id` | Quien originó el evento: quien registró la medición (Silos), calculó el índice (Mercado) o cargó la cotización a mano. `null` = sensor o sistema. Informativo. | Pertenencia, visibilidad ni destinatario. |
| `destinatario_usuario_id` | Usuario concreto al que va dirigida la alerta. `null` = toda la cuenta/estancia (el caso de los productores actuales). Se guarda en `alertas.usuario_id`. En `cotizacion_actualizada` debe ser `null`: el reparto lo decide Alertas con `objetivos_precio` (ahí el destinatario es el dueño del objetivo). | — |

`usuario_id` **ya no existe** en v2 (tenía tres significados: administrador de la cuenta en Campo, creador del silo en Silos, quien calculó en Mercado). Si llega en un evento v2, se ignora.

## `datos` por tipo (v2)

- `lectura_recibida`: `lote_id`, `dispositivo_id`, `cuenta_id`, `establecimiento_id`, `actor_usuario_id`?, `destinatario_usuario_id`?, `humedad_suelo_pct` (0–100), `dias_sin_lluvia`?, `medido_en`, `simulada`? (**nuevo**, booleano; ausente o `null` = `false`).
- `silo_temperatura`: `silo_id`, `cuenta_id`, `establecimiento_id`, `actor_usuario_id`?, `destinatario_usuario_id`?, `temperatura_nucleo_c`, `temperatura_limite_c`, `medido_en` (**nuevo**).
- `indice_venta_calculado`: `silo_id`, `cuenta_id`, `establecimiento_id`, `actor_usuario_id`?, `destinatario_usuario_id`?, `puntaje` (0–100), `veredicto` (`sell|review|wait`).
- `cotizacion_actualizada`: `tipo_cultivo_id`, `fecha` (`Y-m-d`), `precio_usd_tn` (>0), `precio_ars_tn`?, `fuente`, `desactualizada`?, `actor_usuario_id`?.

(`?` = opcional/nullable.)

### Campos requeridos usados para trazabilidad

`dispositivo_id` (`lectura_recibida`, Campo), `fecha` y `fuente` (`cotizacion_actualizada`, Mercado) **son requeridos** en el contrato aunque Alertas no los utilice internamente: identifican el origen físico de la lectura, el día de la cotización y su procedencia. Es una decisión deliberada: no se hacen opcionales ni se retiran. Un evento sin ellos es inválido (`422` por HTTP; `failed_jobs` por RabbitMQ, sin reintento).

## Compatibilidad v1

Alertas **conserva v1 de forma deliberada** (no es una tarea pendiente): puede haber eventos v1 en vuelo (outbox de los productores, RabbitMQ, `jobs`) o recuperables a mano desde `failed_jobs`, y retirarlo los volvería inválidos sin posibilidad de recuperación. Cada vez que Alertas acepta un evento v1 registra un `Log::warning` («Evento v1 aceptado (contrato histórico)», con `event_id`, `tipo` y `routing_key`) para tener evidencia operativa de si aún llega. Se normaliza a la forma canónica antes de procesar:

- `simulada` no forma parte de v1: no se define ni se valida ahí (los productores v1 nunca la enviaron).
- `usuario_id` → `destinatario_usuario_id` (el efecto que ya tenía: dueño de la alerta y respaldo del correo). En `indice_venta_calculado` también → `actor_usuario_id`.
- `cuenta_id`/`establecimiento_id` siguen siendo opcionales en v1 (comportamiento histórico: sin cuenta, la alerta solo la ve el admin que la originó).
- `event_id` solo con 36 caracteres (sin exigir formato UUID); `silo_temperatura` v1 no trae `medido_en` (se ordena por `ocurrido_en`).

## Orden de eventos (B-08)

Para cada entidad (tabla arriba) Alertas guarda en `orden_eventos` el instante del último evento aplicado. Un evento **anterior** se descarta: no crea ni escala alertas, y queda en `eventos_procesados` con `resultado = 'obsoleto'` (log `warning`). No es un error: no hay reintento ni `failed_jobs`.

- **Instante** = `min(datos.medido_en, ocurrido_en)`; sin `medido_en` (índice, cotización, silo v1), `ocurrido_en`. El tope `ocurrido_en` evita que el reloj adelantado de un sensor deje a un lote "en el futuro".
- **Empate** → se procesa. Las marcas v1 tienen precisión de segundos, y descartar por igualdad perdería eventos legítimos.
- La comparación y el avance son un solo `UPDATE ... WHERE ordenado_en <= :instante` dentro de la **misma transacción** que crea las alertas: si algo falla, el orden no avanza y el job reintenta.
- La deduplicación por `event_id` sigue primero: una reentrega de un evento obsoleto se descarta como duplicado mientras su fila siga en `eventos_procesados`; pasada la purga, lo descarta el orden como `obsoleto`.
- `orden_eventos` crece con la cantidad de entidades, no de eventos: no requiere purga.

## Retención de `eventos_procesados`

La tabla deduplica por `event_id`. Se purga **una vez al día**, dentro del drenado periódico existente (sin Scheduler ni workers), por lotes:

- Retención: `EVENTOS_RETENCION_DIAS` (**30** por defecto; el código aplica un **mínimo de 7**).
- Se borran las filas más viejas que la retención **salvo** las cuyo `event_id` siga referenciado en `orden_eventos.event_id` (el último evento aplicado de cada entidad).
- Seguridad: un evento retrasado cuyo `event_id` ya fue purgado es anterior al último aplicado de su entidad (lo descarta `orden_eventos` como `obsoleto`, sin alertas ni correo) o es ese último (sigue deduplicado). Hueco residual: empate exacto de instante con un evento que no sea el último (sobre todo marcas v1), acotado por la retención.
- Los eventos recuperados a mano de `failed_jobs` pasan por la misma deduplicación y orden: lo que falló nunca se registró y se procesa; lo ya aplicado es duplicado u obsoleto.
- Un fallo de la purga se registra y no interrumpe el drenado.

## Consecuencias observables

- **`market` y `price_target` son solo admin:** los empleados no las ven (ni en listado, detalle, acciones ni feed), aunque la alerta lleve su `establecimiento_id` (`Alerta::TIPOS_SOLO_ADMIN` en `visiblesPara`).
- **Escalados:** cuando una alerta activa sube de severidad se fija `alertas.escalada_en` (misma transacción) y el feed SSE emite `event: alerta_escalada` con la alerta completa y sin `id:`. No hay evento SSE para atender/resolver. El feed abre además con `event: sync`; el estado vigente siempre se consulta por REST (ver `Agronoma_-_Alertas.md` §13).
- `alertas.usuario_id` puede ser `null` (columna ahora nullable). Las alertas nuevas de lectura, silo y mercado salen con `null`; las de `price_target` conservan el dueño del objetivo.
- El correo se envía al administrador de la cuenta resuelto en Auth. Si Auth no lo resuelve y la alerta no tiene destinatario, **no se envía** (antes se usaba el `usuario_id` del evento).
- Los productores envían `medido_en` en `silo_temperatura` y `ocurrido_en` con microsegundos.
- **Lecturas simuladas.** Campo marca `datos.simulada = true` en `lectura_recibida` cuando la lectura la generó la simulación de sensores («Sincronizar sensores» o el simulador interno) y no un sensor físico. Es el mismo evento, con la misma routing key y el mismo flujo: se valida, deduplica, ordena y escala igual que una lectura real, y sus alertas se crean y son visibles con normalidad. Dos diferencias: (1) `alertas.datos` guarda `simulada` (`true`/`false`) en las alertas `moisture` y `no_rain`, sin migración (columna JSON); (2) **no se envía correo** por ellas (log `info`: «Correo omitido: la alerta proviene de una lectura simulada»). La marca de una alerta refleja el último evento que la creó o escaló: si una lectura real escala una alerta creada por una simulada, queda `simulada = false` y se avisa por correo; si una simulada escala una real, el escalado no avisa. Ausente o `null` equivale a `false` (los eventos emitidos antes de este cambio siguen siendo válidos).

## Despliegue

1. **Alertas primero**: `php artisan migrate` (crea `orden_eventos`, agrega `eventos_procesados.resultado`, vuelve nullable `alertas.usuario_id`; Grupo 4: agrega `alertas.escalada_en` con índice e índice en `eventos_procesados.procesado_en`). Acepta v1 y v2.
2. Después Campo, Silos y Mercado (emiten v2). Lo que ya esté en sus outbox como v1 se entrega igual.
3. El soporte v1 (`DATOS_V1` y la rama v1 de `normalizar`) se **conserva deliberadamente**; el `Log::warning` al aceptar v1 documenta si aún llega.

Variables (opcionales): `EVENTOS_TOLERANCIA_FUTURO_SEGUNDOS` (300) y `EVENTOS_RETENCION_DIAS` (30; mínimo 7 en código).
