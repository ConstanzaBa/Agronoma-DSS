# Módulo 3 - Comunicación y Sincronización

## Introducción

Agrónoma es un sistema distribuido compuesto por servicios independientes que intercambian información y coordinan operaciones sin compartir memoria ni bases de datos.

La arquitectura utiliza React como frontend y un API Gateway como punto de entrada hacia los servicios Auth, Campo, Silos, Mercado y Alertas. Cada microservicio mantiene su propia persistencia y se comunica con los demás mediante contratos definidos.

El sistema utiliza diferentes mecanismos según las necesidades de cada interacción:

- REST para operaciones que requieren una respuesta inmediata;
- eventos para procesamiento desacoplado;
- RabbitMQ como transporte de eventos cuando está configurado;
- Transactional Outbox para registrar eventos junto con las operaciones de negocio que los producen;
- HTTP como mecanismo alternativo de entrega de eventos;
- SSE para enviar nuevas alertas al frontend;
- webhooks para comunicaciones iniciadas por sistemas externos;
- idempotencia para controlar solicitudes y eventos repetidos;
- secuencias para ordenar lecturas de sensores;
- transacciones y bloqueos para proteger operaciones concurrentes.

No todas las operaciones se resuelven de la misma forma. La comunicación se elige según si el emisor necesita una respuesta inmediata, si el procesamiento puede continuar posteriormente o si existe un recurso compartido que debe protegerse.

## Comunicación síncrona

La comunicación síncrona se utiliza cuando un componente necesita obtener una respuesta antes de poder completar la operación en curso.

Agrónoma utiliza principalmente HTTP REST con intercambio de información en JSON.

El frontend se comunica exclusivamente con el API Gateway:

```text
Frontend (React)
       |
       | HTTPS / JSON
       v
   API Gateway
       |
       +--> Auth
       +--> Campo
       +--> Silos
       +--> Mercado
       +--> Alertas
```

El Gateway recibe las solicitudes externas, valida el acceso y las dirige al servicio responsable.

También existen comunicaciones síncronas entre servicios cuando una operación necesita información perteneciente a otro dominio.

Entre los principales casos se encuentran:

- El Gateway consulta a Auth para validar tokens.
- El Gateway consulta a Campo para resolver el contexto de cuenta, rol y establecimiento cuando corresponde.
- Auth solicita a Campo la creación de una cuenta durante la contratación.
- Auth y Campo coordinan el registro de empleados.
- Campo solicita información a Auth para emitir o revocar tokens de dispositivos y para determinadas operaciones de usuarios.
- Silos consulta a Campo para validar que un establecimiento pertenece a una cuenta y para verificar los tipos de cultivo.
- Mercado consulta a Silos para obtener la información necesaria para calcular el índice de oportunidad de venta.
- Mercado consulta a Campo para obtener el catálogo de cultivos y los límites de humedad correspondientes.
- Alertas consulta a Auth cuando necesita resolver los datos del administrador para enviar un correo de notificación.

Las operaciones internas utilizan endpoints protegidos que no forman parte de la API pública.

Las comunicaciones remotas utilizan límites de tiempo para evitar que una dependencia produzca esperas indefinidas. Cuando una dependencia necesaria no responde, el servicio puede rechazar la operación sin modificar sus datos.

### Coordinación entre Auth y Campo

La contratación es una operación que atraviesa dos servicios con persistencia independiente.

El flujo general es:

```text
Cliente
   |
   v
Gateway
   |
   v
Auth ----------------> Campo
 |                       |
 | crea administrador    | crea cuenta
 |                       |
 +<------ cuenta_id -----+
```

Auth crea al administrador y solicita a Campo la creación de la cuenta con el plan correspondiente.

Campo devuelve el identificador de la cuenta y Auth lo vincula al administrador.

Como las dos operaciones se realizan sobre bases diferentes, no existe una única transacción SQL capaz de confirmar o revertir todo el flujo.

Cada servicio utiliza su propia transacción local y existen mecanismos de compensación para evitar dejar cuentas o administradores huérfanos cuando una operación no puede completarse.

El registro de empleados utiliza una coordinación similar entre Auth y Campo. Campo valida el código de estancia y los límites correspondientes, mientras Auth administra la identidad del usuario.

Esta coordinación no constituye una transacción distribuida. Se resuelve mediante operaciones locales, comunicación HTTP y compensaciones cuando corresponde.

## Comunicación asíncrona

No todas las operaciones necesitan que el productor espere a que termine el procesamiento posterior.

Agrónoma utiliza eventos para separar la generación de determinados datos de las reacciones que estos pueden producir.

Campo, Silos y Mercado pueden publicar eventos que posteriormente son procesados por Alertas.

El flujo general es:

```text
Campo -----\
Silos ------+--> eventos --> Alertas
Mercado ---/
```

El servicio productor informa un hecho que ya ocurrió y continúa con su responsabilidad.

Alertas recibe el evento, valida su contenido, evita procesar duplicados, controla el orden correspondiente y aplica las reglas de generación de alertas.

De esta forma, los productores no necesitan incorporar la lógica propia del sistema de alertas.

La comunicación asíncrona permite reducir el acoplamiento entre los servicios, aunque introduce nuevas consideraciones relacionadas con la persistencia, la entrega, los reintentos y el procesamiento repetido.

## Transactional Outbox

Los servicios Campo, Silos y Mercado utilizan el patrón Transactional Outbox para registrar los eventos que deben entregar a otros componentes.

La idea consiste en guardar el cambio de negocio y el evento correspondiente dentro de una misma transacción de la base de datos local.

De esta manera, el sistema evita una situación en la que se confirme una operación de negocio pero no quede registrado el evento que debe comunicarla.

El esquema general es:

```text
Operación de negocio
        |
        v
  Transacción local
        |
        +--> Actualización de datos
        |
        +--> Registro en Outbox
                 |
                 v
             COMMIT
                 |
                 v
          Despacho posterior
```

La outbox no realiza por sí misma la entrega. Almacena los eventos pendientes para que un proceso de despacho intente enviarlos posteriormente.

En Agrónoma existen implementaciones de este mecanismo en los tres productores:

- Campo registra el evento `lectura.recibida` junto con la lectura del sensor.
- Silos registra el evento `silo.temperatura` junto con la actualización de las mediciones.
- Mercado registra los eventos `cotizacion.actualizada` e `indice.venta` junto con las operaciones correspondientes.

Cada servicio mantiene su propia tabla `eventos_salida`, independiente de las tablas de los demás microservicios.

El evento dispone de un identificador `event_id` que se conserva durante los diferentes intentos de entrega.

El uso de Transactional Outbox mejora la consistencia entre los datos locales y los eventos pendientes de publicar, pero no garantiza por sí solo la entrega final ni el procesamiento por parte del consumidor.

## Eventos del sistema

Los principales eventos utilizados en Agrónoma son:

| Productor | Evento | Origen |
|---|---|---|
| Campo | `lectura.recibida` | Nueva lectura de un dispositivo |
| Silos | `silo.temperatura` | Nueva medición de temperatura |
| Mercado | `cotizacion.actualizada` | Actualización de una cotización |
| Mercado | `indice.venta` | Cálculo de un índice de venta |

Los eventos utilizan un sobre estructurado que incluye:

- `event_id`: identificador único del evento.
- `tipo`: nombre del tipo de evento.
- `version`: versión del contrato.
- `ocurrido_en`: instante de generación.
- `datos`: información necesaria para procesar el evento.

La versión actual de los contratos es la versión 2.

Los eventos incluyen los identificadores de contexto necesarios para que Alertas pueda determinar a qué cuenta y establecimiento pertenecen.

En el caso de las lecturas, Campo obtiene la cuenta y el establecimiento desde su propia jerarquía. Estos valores no son proporcionados libremente por el dispositivo.

En los eventos de Silos y Mercado se utilizan los identificadores correspondientes al recurso y al contexto de la operación.

No todos los eventos son privados. Por ejemplo, `cotizacion.actualizada` es un evento global, mientras que `indice.venta` contiene el contexto de una cuenta y un establecimiento.

## RabbitMQ y respaldo HTTP

Los productores pueden publicar eventos mediante RabbitMQ.

Cuando `COLA_DRIVER=rabbitmq`, los servicios utilizan la API HTTP de gestión de RabbitMQ para publicar en el exchange `agrotech.eventos`.

La publicación se considera exitosa cuando la respuesta confirma que el mensaje fue enrutado (`routed: true`).

Si RabbitMQ falla, no acepta el mensaje o no confirma su enrutamiento, existe un mecanismo alternativo mediante un endpoint interno de Alertas.

```text
Campo / Silos / Mercado
          |
          v
    Transactional Outbox
          |
          v
       Despacho
          |
          v
       RabbitMQ
          |
          v
        Alertas

Si falla el transporte principal:

Productor --> HTTP interno --> Alertas

Si ambos mecanismos fallan:

Outbox --> pendiente --> nuevo intento
```

El respaldo HTTP utiliza el endpoint interno de recepción de eventos de Alertas.

Los productores envían el mismo `event_id` en todos los intentos para que el consumidor pueda reconocer una eventual entrega repetida.

Cuando el transporte configurado no es RabbitMQ, los productores utilizan HTTP directo hacia Alertas.

Este comportamiento permite mantener la comunicación entre los servicios sin depender exclusivamente del broker.

### Estados y reintentos de la Outbox

Los eventos registrados pueden encontrarse en distintos estados:

| Estado | Significado |
|---|---|
| `pendiente` | Todavía no se confirmó la entrega. |
| `enviado` | El transporte aceptó la entrega. |
| `fallido` | Se alcanzó el límite de intentos o se recibió un rechazo definitivo. |

Los intentos reprogramables utilizan backoff, es decir, intervalos de espera crecientes entre intentos.

La configuración habitual contempla hasta ocho intentos, con intervalos de 30, 120, 600, 1800, 3600, 7200 y 14400 segundos.

Los eventos que alcanzan el estado `fallido` no se reencolan automáticamente. Su recuperación requiere una acción manual mediante los mecanismos internos de despacho.

Los servicios no mantienen workers permanentes para realizar estos despachos. En el despliegue final sobre cPanel se utilizan ejecuciones acotadas y cron HTTP externo para invocar los endpoints internos correspondientes.

Por lo tanto, la existencia de un evento pendiente no significa que se esté ejecutando continuamente un proceso que intente entregarlo.

## Procesamiento de eventos en Alertas

Alertas es el consumidor de los eventos producidos por Campo, Silos y Mercado.

Puede recibirlos mediante dos caminos:

1. A través de RabbitMQ, utilizando la API HTTP de gestión para leer los mensajes.
2. Mediante el endpoint HTTP interno `POST /api/v1/interno/eventos`.

Ambos mecanismos convergen en el procesamiento del servicio Alertas.

```text
RabbitMQ --------\
                  \
                   +--> Recepción de eventos
                  /            |
HTTP interno ----/             v
                         Validación
                              |
                              v
                       Cola Laravel
                              |
                              v
                       ProcesarEvento
                              |
                              v
                     Manejador de eventos
                              |
                 +------------+------------+
                 |            |            |
                 v            v            v
             Deducción      Orden       Reglas
                 |            |            |
                 +------------+------------+
                              |
                              v
                        Generación de
                           alertas
                              |
                              v
                       Correo opcional
```

El endpoint HTTP valida el sobre del evento y la correspondencia entre el tipo y la routing key. Cuando el evento es válido, responde `202` y lo encola para su procesamiento.

Alertas utiliza una cola Laravel independiente de RabbitMQ, respaldada por la tabla `jobs`.

El job `ProcesarEvento` realiza la validación, deduplicación, control de orden y aplicación de las reglas de negocio.

El procesamiento de los eventos se realiza mediante pasadas acotadas de drenado, no mediante un worker permanente.

En el despliegue final, el funcionamiento de estas tareas debe contemplar las invocaciones programadas y los mecanismos de drenado disponibles.

La recepción de un evento y su procesamiento son etapas diferentes. Que Alertas haya aceptado un evento no significa necesariamente que la alerta ya esté creada.

## Procesamiento, deduplicación y orden de eventos

Alertas utiliza `event_id` para identificar los eventos que ya fueron procesados.

El registro del identificador y el procesamiento correspondiente se realizan dentro de una misma transacción.

La tabla `eventos_procesados` tiene una restricción de unicidad sobre `event_id`.

Si vuelve a recibirse un evento ya procesado, se descarta sin volver a generar el mismo efecto.

Si el procesamiento falla y se revierte la transacción, el evento puede volver a procesarse.

La deduplicación evita repetir efectos, pero no garantiza que el evento haya llegado. La entrega y el procesamiento idempotente son problemas diferentes.

### Orden de los eventos

Alertas también controla el orden de determinados eventos mediante la tabla `orden_eventos`.

El último instante aplicado se registra por entidad, por ejemplo:

- un lote;
- la temperatura de un silo;
- un índice de venta;
- una cotización de un cultivo.

Si llega un evento anterior al último ya aplicado para esa entidad, se descarta como obsoleto.

Esto evita que una notificación atrasada reemplace el resultado de una situación más reciente.

El orden se controla por entidad y no existe un orden global entre todos los eventos de los diferentes servicios.

## Idempotencia

Agrónoma utiliza distintos identificadores de idempotencia según el tipo de operación.

### Lecturas de sensores

Las lecturas de Campo se identifican mediante:

```text
(dispositivo_id, secuencia)
```

Si vuelve a recibirse una lectura con la misma combinación, Campo puede reconocerla como repetida.

Si la misma secuencia llega con datos incompatibles, puede tratarse como un conflicto en lugar de sobrescribir silenciosamente la información existente.

La restricción única en la base de datos constituye la garantía de unicidad de esta combinación.

### Registros de lluvia

Las cargas manuales de lluvia utilizan una `clave_idempotencia` para evitar que el reenvío de una misma operación cree registros duplicados.

### Movimientos de silo

Los movimientos y sus anulaciones utilizan una clave de idempotencia UUID.

El servicio compara la operación recibida con la previamente registrada.

Si se repite la misma operación, devuelve el resultado correspondiente sin volver a ejecutar el efecto.

Si la clave pertenece a otra operación o a otro silo, devuelve un conflicto.

La unicidad de la clave también está protegida mediante una restricción en la base de datos.

### Índice de oportunidad de venta

Mercado utiliza `clave_idempotencia` para identificar cada intención de cálculo.

La combinación entre cuenta y clave es única.

Una repetición de la misma operación no crea un nuevo resultado ni vuelve a generar el evento correspondiente.

### Webhook de Mercado

Los eventos recibidos mediante webhook utilizan `event_id`.

Mercado registra el identificador y el procesamiento de la cotización dentro de una misma transacción.

Una repetición de un evento ya procesado no vuelve a generar la actualización.

### Alertas

Alertas registra los identificadores de los eventos procesados y descarta aquellos que ya fueron tratados.

Cada dominio utiliza el identificador que mejor representa la operación que necesita proteger.

## Orden de las lecturas

Agrónoma evita depender exclusivamente del reloj físico de los dispositivos para determinar el orden de su telemetría.

Cada dispositivo mantiene una secuencia creciente.

Por ejemplo:

```text
Dispositivo 15

secuencia 101
secuencia 102
secuencia 103
```

Campo conserva la última secuencia conocida y utiliza la combinación entre dispositivo y secuencia para determinar si una lectura es nueva o repetida.

Una lectura anterior puede conservarse como parte del histórico sin reemplazar el estado más reciente del lote.

Además, las lecturas almacenan tanto la hora informada por el sensor como la hora en que fueron recibidas por el servidor.

La secuencia proporciona un orden lógico adecuado para las lecturas producidas por cada dispositivo sin requerir que todos los relojes físicos estén perfectamente sincronizados.

Este mecanismo tiene un límite: si el contador del dispositivo se reinicia y vuelve a enviar una secuencia ya utilizada, Campo puede rechazarla como conflicto. No existe un mecanismo automático para reconstruir la secuencia anterior.

## Exclusión mutua

Algunas operaciones necesitan proteger un recurso frente a accesos concurrentes.

El caso más importante se encuentra en el stock de Silos.

### Movimientos concurrentes

Dos solicitudes pueden intentar retirar stock del mismo silo al mismo tiempo:

```text
Solicitud A ----+
                +--> mismo silo
Solicitud B ----+
```

El stock se calcula a partir de los movimientos registrados.

Antes de validar y registrar una salida, Silos utiliza una transacción y `lockForUpdate()` sobre la fila del silo correspondiente.

El flujo general es:

1. comienza la transacción;
2. se bloquea el silo;
3. se comprueba la idempotencia;
4. se verifica que el silo no esté dado de baja;
5. se calcula el stock;
6. se valida que exista cantidad suficiente;
7. se registra el movimiento;
8. se confirma la transacción;
9. la siguiente operación continúa utilizando el nuevo estado.

Esto evita que dos solicitudes concurrentes aprueben salidas utilizando simultáneamente el mismo stock inicial.

El mismo mecanismo de bloqueo se utiliza en otras operaciones que necesitan proteger la consistencia del silo, como la edición, la baja, las anulaciones y las mediciones.

## Bloqueos de aplicación

Además de los bloqueos aplicados sobre la persistencia, determinados procesos utilizan mecanismos de lock para evitar ejecuciones simultáneas innecesarias.

Mercado utiliza locks mediante caché en procesos relacionados con las actualizaciones de información económica y el despacho de eventos.

También utiliza mecanismos de enfriamiento para evitar iniciar repetidamente actualizaciones externas.

Los bloqueos de despacho de las outbox impiden que dos ejecuciones del mismo proceso trabajen simultáneamente sobre el mismo conjunto de eventos.

La efectividad de estos bloqueos depende del almacén de caché utilizado por el entorno. En el despliegue actual, la caché basada en archivos es local al servidor y no constituye un mecanismo distribuido entre varias instancias independientes.

## Server-Sent Events

Alertas utiliza Server-Sent Events para proporcionar al frontend un flujo de nuevas alertas.

El endpoint interno del servicio es:

`GET /api/v1/alertas/feed`

El Gateway expone el flujo al frontend mediante su ruta pública:

`GET /v1/alertas/alertas/feed`

SSE mantiene una respuesta HTTP abierta temporalmente y permite enviar eventos desde el servidor hacia el navegador.

El flujo requerido en este caso es principalmente:

```text
Alertas --> API Gateway --> navegador
```

Por este motivo no se necesita una conexión bidireccional permanente.

La conexión se renueva periódicamente y el cliente puede utilizar `Last-Event-ID` para indicar el último evento observado.

El feed utiliza diferentes tipos de mensajes:

- `sync`: informa el estado inicial y el cursor.
- `alerta`: comunica una nueva alerta y contiene el identificador que permite avanzar el cursor.
- `alerta_escalada`: comunica un aumento de severidad de una alerta activa.
- `keep-alive`: mantiene activa la conexión.

Las notificaciones de escalamiento no modifican el cursor `Last-Event-ID`.

El feed no comunica todos los cambios de estado de las alertas. La API REST sigue siendo la fuente de verdad y el frontend debe consultar los datos actuales cuando carga la aplicación o cuando necesita recuperar información después de una desconexión.

El servicio mantiene conexiones de aproximadamente 25 segundos, mientras que el Gateway limita el flujo a 35 segundos.

El frontend utiliza `fetch` con autorización porque `EventSource` no permite establecer directamente la cabecera `Authorization`.

Si la conexión se interrumpe, puede reconectarse utilizando `Last-Event-ID`.

Si el hosting produce buffering e impide utilizar correctamente SSE, el frontend puede recurrir al endpoint REST de alertas mediante polling.

## Webhook de Mercado

Mercado dispone de un webhook para recibir información iniciada por un sistema externo.

A diferencia de las solicitudes normales realizadas por el frontend:

- la comunicación no pasa por el API Gateway;
- el proveedor inicia la solicitud;
- Mercado verifica una firma HMAC-SHA256 sobre el cuerpo recibido;
- el mensaje incluye un timestamp firmado;
- se comprueba una ventana temporal para limitar la reutilización de mensajes antiguos;
- existe un límite de solicitudes por IP;
- se valida la información antes de registrar el evento;
- `event_id` permite reconocer reenvíos.

El webhook procesa la validación, el registro del identificador, la actualización de la cotización y la generación del evento de salida dentro de una transacción.

Si el mismo evento ya fue procesado, la operación se reconoce como duplicada sin volver a generar sus efectos.

El webhook permite recibir información sin obligar a consultar permanentemente al proveedor.

La autenticación mediante HMAC permite verificar el origen y la integridad del mensaje sin depender de la sesión de un usuario de Agrónoma.

## Comunicación con servicios externos

Agrónoma también se comunica con proveedores independientes de la plataforma.

Entre las integraciones utilizadas se encuentran:

- Open-Meteo para información meteorológica;
- proveedores de información económica utilizados por Mercado, como granos.ar y DolarAPI;
- el proveedor externo que envía cotizaciones mediante el webhook firmado.

Las integraciones permanecen encapsuladas dentro del servicio que necesita esos datos.

Campo concentra las dependencias meteorológicas y Mercado las relacionadas con cotizaciones y divisas.

Las consultas externas utilizan timeouts y mecanismos de resiliencia. Cuando existe información anterior válida, algunos procesos pueden utilizarla como respaldo en lugar de interrumpir completamente la operación.

## REST, eventos, SSE y webhooks

Agrónoma combina diferentes mecanismos porque cada uno resuelve una necesidad diferente.

| Mecanismo | Uso principal |
|---|---|
| REST | Operaciones que requieren respuesta inmediata |
| Eventos | Procesamiento desacoplado de hechos del dominio |
| Transactional Outbox | Registro transaccional de eventos pendientes |
| RabbitMQ | Transporte de eventos cuando está configurado |
| HTTP interno | Respaldo de entrega y comunicación entre servicios |
| SSE | Flujo de nuevas alertas hacia el navegador |
| Webhook | Comunicación iniciada por un sistema externo |

No todas las operaciones se convierten en mensajes asíncronos ni todas se resuelven mediante llamadas REST.

La elección depende de si existe una dependencia inmediata entre los participantes.

Por ejemplo, Mercado necesita la respuesta de Silos para calcular el índice de oportunidad de venta. En cambio, la posterior evaluación de un evento por Alertas no necesita bloquear la respuesta del cálculo.

## Fallos de comunicación

Las comunicaciones remotas pueden fallar aunque el componente que inició la solicitud continúe funcionando.

Agrónoma utiliza diferentes mecanismos para contener estas situaciones:

- timeouts;
- circuit breakers;
- reintentos controlados;
- fallbacks cuando existe información anterior válida;
- compensaciones;
- idempotencia y deduplicación;
- bloqueos para evitar ejecuciones simultáneas;
- persistencia de eventos pendientes mediante Outbox.

Los reintentos automáticos del Gateway se limitan a las operaciones compatibles con esa política.

El Gateway permite hasta dos intentos para determinados GET cuando existe un fallo de conexión o una respuesta 5xx sin código de error de negocio. No reintenta después de agotar un timeout ni aplica esta política indiscriminadamente a escrituras.

Mercado utiliza circuit breakers para sus dependencias externas y para los transportes de eventos RabbitMQ y Alertas.

Los productores también utilizan circuit breakers donde corresponde para contener fallos de dependencias.

Un timeout tampoco permite asegurar que el destinatario no haya procesado una operación. Puede ocurrir que el efecto se haya producido y solamente se haya perdido o demorado la respuesta.

Por este motivo, idempotencia y reintentos deben diseñarse conjuntamente.

### Compensaciones

Cuando una operación atraviesa dos servicios con bases independientes, una falla puede dejar completada una parte del proceso y pendiente otra.

Agrónoma utiliza operaciones de compensación para revertir determinados efectos cuando no es posible completar el flujo original.

Por ejemplo, durante la contratación, si no puede completarse la operación posterior al alta del administrador, Auth puede eliminar al usuario y solicitar a Campo la compensación de la cuenta.

Estas acciones no equivalen a una transacción distribuida con rollback global. Son operaciones independientes que intentan restablecer un estado consistente.

## Coordinación y consenso

Agrónoma no utiliza algoritmos de consenso como Raft ni mantiene un clúster etcd propio.

La infraestructura actual no posee múltiples réplicas de una misma base o servicio que necesiten elegir un líder y mantener un log distribuido común.

Los problemas actuales de coordinación se resuelven mediante mecanismos más acotados:

- transacciones locales;
- bloqueos;
- secuencias;
- claves de idempotencia;
- eventos;
- Transactional Outbox;
- compensaciones.

El `lockForUpdate()` utilizado por Silos protege operaciones que compiten por un registro de una base concreta. No representa un algoritmo de consenso entre nodos independientes.

De la misma manera, Transactional Outbox permite coordinar la persistencia local con la publicación posterior de eventos, pero no establece un consenso entre los microservicios.

## Ejemplo completo: lectura de un sensor

El flujo de una lectura utiliza varios mecanismos de comunicación:

1. Un dispositivo envía una lectura.
2. La solicitud ingresa mediante el Gateway.
3. Campo identifica el dispositivo.
4. Campo verifica la secuencia recibida.
5. La combinación de dispositivo y secuencia permite detectar duplicados o conflictos.
6. Campo almacena la lectura.
7. Campo actualiza el estado más reciente del lote cuando corresponde.
8. En la misma transacción registra `lectura.recibida` en su outbox.
9. Campo responde al pedido.
10. El evento intenta entregarse a Alertas mediante RabbitMQ.
11. Si RabbitMQ falla o no enruta el mensaje, se utiliza el respaldo HTTP.
12. Si ambos mecanismos fallan, el evento permanece pendiente para un nuevo despacho.
13. Alertas recibe el evento y lo incorpora a su cola de procesamiento.
14. Alertas utiliza `event_id` para evitar reprocesar duplicados.
15. Se controla el orden del evento respecto de las lecturas anteriores del lote.
16. Se evalúan las reglas correspondientes.
17. Si se genera una alerta, esta puede aparecer posteriormente en el feed utilizado por el frontend.

El flujo combina una recepción síncrona de telemetría con procesamiento posterior mediante eventos.

La persistencia de la lectura y del evento en una misma transacción evita que ambos resultados locales queden separados por un fallo de escritura.

Sin embargo, la entrega y el procesamiento posterior siguen dependiendo de que se ejecuten los mecanismos de despacho y drenado.

## Ejemplo completo: índice de oportunidad de venta

El cálculo del índice combina comunicación síncrona y procesamiento posterior.

1. El usuario solicita el índice a Mercado mediante el Gateway.
2. Mercado valida el contexto recibido.
3. Mercado solicita a Silos el resumen necesario del silo.
4. Silos devuelve los datos del recurso cuando corresponde al contexto permitido.
5. Mercado verifica que el silo pertenezca a la cuenta solicitante.
6. Mercado obtiene la información del catálogo de Campo cuando la necesita.
7. Mercado combina esa información con sus datos económicos y los supuestos de margen.
8. Se calcula el índice de oportunidad de venta.
9. Mercado almacena el resultado y registra `indice.venta` en su outbox dentro de una misma transacción.
10. La respuesta del cálculo no espera a que Alertas procese el evento.
11. Mercado intenta entregar el evento mediante RabbitMQ y, si corresponde, utiliza el respaldo HTTP.
12. Alertas procesa posteriormente el evento.
13. Si el veredicto corresponde a `sell`, Alertas puede generar la notificación de mercado.

Mercado necesita la respuesta de Silos para realizar el cálculo, por lo que esa parte del flujo es síncrona.

La reacción posterior de Alertas se encuentra desacoplada mediante eventos.

## Limitaciones actuales

La comunicación distribuida actual tiene algunas limitaciones conocidas:

- La outbox protege la persistencia local del evento, pero no garantiza por sí sola su entrega final.
- Los eventos pendientes necesitan que se ejecute un despacho; no existe un worker permanente en los productores.
- Los eventos que alcanzan el estado `fallido` requieren reencolado manual.
- Si fallan todos los mecanismos de entrega y no se ejecutan nuevos despachos, los eventos pueden permanecer pendientes.
- Alertas utiliza una cola Laravel independiente y requiere que se ejecuten sus mecanismos de drenado.
- En la lectura desde RabbitMQ existe una ventana entre retirar un mensaje y persistirlo en la cola local de Alertas; un lote puede perderse durante esa transición.
- La cola de Alertas utiliza reintentos limitados y `failed_jobs`; su recuperación es selectiva y manual.
- La deduplicación evita repetir efectos, pero no garantiza la entrega.
- No existe un orden global entre los eventos de todos los servicios.
- El orden de las lecturas depende de la secuencia del dispositivo; un reinicio del contador puede producir conflictos.
- Los timeouts pueden dejar situaciones donde el emisor no conozca inmediatamente si una operación remota llegó a completarse.
- Los locks de aplicación dependen del almacén de caché configurado y, en el despliegue actual, no constituyen bloqueos distribuidos entre servidores independientes.
- SSE tiene una duración limitada por conexión y depende de que el hosting permita transmitir correctamente la respuesta.
- El webhook depende de una ventana temporal válida, de la sincronización del reloj y del límite por IP; no utiliza una lista de IP permitidas.
- Las compensaciones son operaciones independientes y no garantizan una reversión global atómica.
- No existe consenso distribuido porque la infraestructura actual no utiliza réplicas de estado que lo requieran.

Estas limitaciones forman parte de las características reales de la infraestructura y deben tenerse en cuenta al analizar los flujos que atraviesan varios servicios.