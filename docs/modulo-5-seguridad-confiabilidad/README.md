# Módulo 5 - Seguridad y Confiabilidad

## Introducción

Agrónoma es un sistema distribuido que procesa información de usuarios, cuentas, establecimientos, lotes, sensores, silos, cotizaciones y alertas. Sus componentes se comunican mediante APIs REST y, para determinados procesos, mediante eventos.

Al existir varios servicios y bases de datos independientes, la seguridad no depende únicamente del inicio de sesión. También es necesario proteger las comunicaciones, controlar el acceso a los recursos, validar los datos intercambiados y definir cómo responde el sistema cuando una dependencia falla.

La confiabilidad tampoco significa que todos los componentes estén siempre disponibles ni que cada evento llegue necesariamente a destino. Consiste en reducir fallos evitables, limitar su propagación, conservar información recuperable y hacer explícitas las condiciones en las que una operación puede completarse.

La estrategia de seguridad y confiabilidad incluye mecanismos implementados, otros aplicados parcialmente y conceptos que no forman parte de la arquitectura actual. Esta distinción es importante: la presencia de una técnica en la teoría no demuestra por sí sola que Agrónoma la implemente.

## Confidencialidad

La confidencialidad busca que la información solo sea accesible para identidades y componentes autorizados. Incluye la protección de credenciales, tokens, comunicaciones y datos pertenecientes a distintas cuentas.

**Aplicación en Agrónoma: implementada, con límites conocidos.**

- El acceso público al sistema utiliza HTTPS.
- Auth almacena las contraseñas mediante hash.
- Los tokens de acceso se guardan como huellas SHA-256, no como valores reutilizables en claro.
- Los códigos de estancia se almacenan mediante HMAC-SHA256 protegido con `APP_KEY`; el código original se muestra una sola vez al generarse.
- Los secretos de comunicación interna y las credenciales de proveedores se configuran fuera del código, mediante variables de entorno.
- Los servicios mantienen bases independientes y utilizan identificadores lógicos para referirse a datos pertenecientes a otros servicios.
- El aislamiento por cuenta y, cuando corresponde, por establecimiento limita la exposición de recursos ajenos.

La protección no es absoluta. El acceso a las rutas internas depende de un secreto compartido entre componentes. Además, los códigos de estancia tienen una huella protegida, pero el secreto compartido y la configuración del entorno siguen siendo elementos críticos.

## Integridad

La integridad procura que los datos no sean alterados de manera indebida y que las operaciones mantengan estados coherentes, incluso ante errores, concurrencia o reintentos.

**Aplicación en Agrónoma: implementada en operaciones concretas.**

Se utilizan:

- validación de solicitudes;
- restricciones e índices únicos en las bases de datos;
- transacciones locales;
- `lockForUpdate()` en operaciones concurrentes de stock y en otras operaciones que requieren serialización;
- secuencias y restricciones de unicidad para lecturas de sensores;
- claves de idempotencia;
- `event_id` para deduplicación de eventos;
- HMAC para autenticar el webhook de Mercado;
- comprobaciones de pertenencia de recursos;
- compensaciones cuando una operación involucra más de una base de datos.

La integridad también contempla errores funcionales producidos por reintentos o concurrencia, no únicamente modificaciones maliciosas. Sin embargo, no existe una transacción SQL única que abarque las bases de todos los servicios.

## Disponibilidad

La disponibilidad busca que el sistema pueda atender solicitudes y recuperarse de fallos. En una arquitectura distribuida, una dependencia puede dejar de responder aunque los demás componentes sigan funcionando.

**Aplicación en Agrónoma: parcial.**

Se utilizan:

- health checks;
- timeouts en comunicaciones HTTP;
- reintentos acotados;
- rate limiting;
- circuit breakers;
- fallbacks cuando existe información anterior válida;
- respuestas controladas ante indisponibilidad;
- procesamiento desacoplado mediante eventos y colas.

Estos mecanismos reducen la propagación de fallos, pero no convierten a Agrónoma en una plataforma de alta disponibilidad. El despliegue final es en cPanel, no utiliza workers permanentes y no dispone de replicación automática ni failover de las bases de negocio. Algunas tareas dependen de cron HTTP externo y de que ese mecanismo se ejecute correctamente.

## Autenticación

La autenticación determina quién realiza una solicitud. En Agrónoma está centralizada en Auth, mientras que el API Gateway consulta ese servicio antes de permitir el acceso a las rutas protegidas.

**Aplicación en Agrónoma: implementada.**

Auth gestiona:

- usuarios administradores y empleados;
- contraseñas;
- tokens de acceso de personas;
- tokens de dispositivos;
- vencimiento y revocación de tokens;
- primer ingreso;
- perfil y cambio de contraseña;
- recuperación de contraseña.

El cliente utiliza un Bearer para acceder a las operaciones protegidas. El Gateway valida el token con Auth y construye la identidad que propaga a los servicios.

Los tokens de usuario tienen una vigencia de 24 horas y no existe refresh token. Los tokens de dispositivo tienen el permiso mínimo `lecturas:crear`, no vencen automáticamente y pueden revocarse o regenerarse. El Gateway aplica ese permiso para limitar los dispositivos a `POST /v1/campo/lecturas`.

No existe un registro público para crear administradores. El administrador se crea mediante la contratación. Los empleados se registran con un código de estancia generado previamente por el administrador.

El login limita los intentos fallidos repetidos y devuelve HTTP 429 cuando se supera el límite. También existen límites para el cambio y la recuperación de contraseña.

## Contratación y primer ingreso

La contratación de Agrónoma es académica y no incorpora una pasarela de pago real. Sí forman parte del sistema la creación del administrador, la coordinación con Campo y el proceso de primer ingreso.

Durante la contratación:

1. Auth crea al administrador con primer ingreso pendiente.
2. Se genera una contraseña temporal y se almacena mediante hash.
3. Auth coordina con Campo la creación de la cuenta y la asociación lógica del administrador.
4. Campo devuelve el identificador de la cuenta.
5. Auth confirma su operación local y envía el correo de bienvenida.
6. Si el envío falla, Auth elimina el usuario creado y solicita la compensación de la cuenta en Campo; la operación responde con indisponibilidad.
7. El administrador debe completar el primer ingreso con una contraseña distinta de la temporal.

Mientras el primer ingreso permanece pendiente, el Gateway limita las operaciones disponibles mediante una lista de rutas permitidas. El cambio de contraseña y el primer ingreso también revocan las sesiones que corresponda.

La contratación requiere un transporte de correo real: si el mailer está configurado para escribir en logs o en memoria (`log` o `array`), la operación se rechaza para no exponer la contraseña temporal fuera del envío previsto.

## Registro de empleados

Los empleados se incorporan mediante un código generado por el administrador para una estancia de la cuenta.

El código es aleatorio, de un solo uso, tiene vencimiento y puede revocarse. Campo guarda su huella protegida y determina a partir de él la cuenta y la estancia correspondientes. El código en claro se muestra únicamente al crearlo.

El cliente no puede elegir libremente `cuenta_id` ni asociarse a otra estancia mediante el cuerpo de la solicitud. El registro no permite crear usuarios con rol `admin`.

Auth crea la identidad y coordina con Campo su incorporación. Si la coordinación falla, se aplican rollback local y compensaciones según el punto alcanzado. La compensación de un registro devuelve el código a estado activo y es idempotente.

## Autenticación y autorización

La autenticación determina quién realiza una solicitud. La autorización determina qué recursos y operaciones puede utilizar esa identidad.

**Aplicación en Agrónoma: implementada, distribuida entre Gateway y servicios.**

La autorización depende del tipo de identidad, rol, cuenta, estancia, pertenencia del recurso y restricciones propias de cada ruta. Un token válido no concede acceso general al sistema.

### Administradores

El administrador está asociado a una cuenta y puede operar sobre los recursos permitidos de esa cuenta. No queda limitado a una única estancia. Campo es el dueño de la cuenta, del plan, de los límites y de las estancias.

### Empleados

Los empleados pertenecen a la cuenta que los incorporó y quedan asociados a una estancia. Sus operaciones se restringen a los recursos de esa estancia y a las operaciones habilitadas para empleados.

Los roles funcionales (`productor`, `ingeniero_agronomo`, `asesor_tecnico`, `contratista` y `otro`) se registran, pero no establecen una matriz de permisos diferenciada en Campo: las reglas actuales distinguen principalmente entre administrador y empleado.

### Dispositivos

Los dispositivos utilizan tokens específicos con permiso `lecturas:crear`. El Gateway solo permite con ellos la operación de recepción de lecturas. Campo obtiene desde su propia base el dispositivo, el lote, la estancia y la cuenta; no confía en una cuenta o estancia elegida por el dispositivo.

El token de dispositivo no vence, pero puede revocarse y regenerarse. Campo solicita a Auth la revocación de los tokens de los sensores al eliminar un lote o dar de baja una estancia.

## Aislamiento de recursos

La cuenta es la principal unidad de aislamiento de Agrónoma. Cada servicio aplica el aislamiento sobre los datos de los que es propietario.

Campo es la autoridad de contexto: determina desde su propia persistencia la cuenta, el rol y la estancia de una persona. El Gateway consulta ese contexto para las rutas de Silos, Mercado y Alertas, y lo propaga mediante cabeceras internas construidas por él.

Silos, Mercado y Alertas utilizan las cabeceras de contexto recibidas para limitar las consultas. Campo, en cambio, vuelve a resolver el contexto desde su base a partir de `X-Usuario-Id`; no confía en `X-Cuenta-Id`, `X-Usuario-Rol` ni `X-Establecimiento-Id` para sus rutas propias.

Cuando un usuario intenta acceder a un recurso que no pertenece a su contexto, los servicios pueden responder como si el recurso no existiera (HTTP 404), evitando revelar información sobre recursos ajenos. La revocación de personas puede tardar hasta 60 segundos en reflejarse en la caché de validación del Gateway; Campo vuelve a comprobar el contexto en cada petición a sus propias rutas.

## Protección frente a suplantación de contexto

Las cabeceras internas enviadas originalmente por el cliente no se consideran confiables.

Después de validar el token y, cuando corresponde, consultar el contexto en Campo, el Gateway construye las cabeceras que envía a los servicios, entre ellas:

- `X-Usuario-Id`;
- `X-Cuenta-Id`;
- `X-Usuario-Rol`;
- `X-Establecimiento-Id`;
- `X-Autenticable-Tipo`;
- `X-Autenticable-Id`;
- `X-Request-Id`;
- `X-Gateway-Secret`.

El Gateway no copia las cabeceras `X-*` del cliente. De esta forma, un cliente no puede obtener permisos adicionales simplemente enviando un rol, una cuenta o una estancia diferente.

Campo utiliza `X-Autenticable-Tipo` y `X-Autenticable-Id` únicamente para identificar al dispositivo que envía una lectura. Para las rutas de personas resuelve el contexto desde su propia base.

## Protección de servicios internos

Los endpoints `/interno/*` están destinados a la coordinación entre componentes y no deben exponerse a clientes finales.

El Gateway bloquea el acceso a esas rutas a través de su proxy público. Las llamadas internas utilizan `X-Gateway-Secret`, comparado de forma segura, para comprobar que proceden de un componente que conoce el secreto. Los servicios fallan de forma cerrada cuando el secreto falta o no coincide.

El `X-Request-Id` recibido por un servicio solo se adopta si la solicitud presenta el secreto válido y el identificador tiene un formato aceptado.

El secreto se configura mediante variables de entorno y no debe publicarse en el repositorio ni en documentación. Agrónoma utiliza un secreto compartido entre componentes: esto simplifica la coordinación, pero amplía el impacto potencial si se compromete.

## Rate limiting

El rate limiting limita la cantidad de solicitudes que puede realizar un origen o una identidad durante un intervalo. Su objetivo es reducir abusos, intentos automatizados y consumo excesivo de recursos.

**Aplicación en Agrónoma: implementada en puntos concretos.**

El Gateway aplica límites diferenciados:

- rutas públicas de login, registro y contratación: límite por IP;
- operaciones autenticadas: límite por persona o dispositivo;
- determinados intentos de autenticación fallida: límite adicional por IP.

Auth también limita los intentos de login, cambio de contraseña y solicitudes de recuperación. Mercado aplica un límite por IP al webhook externo.

Cuando se supera un límite, la solicitud se rechaza con HTTP 429 y puede incluir `Retry-After`.

Estos límites operan en la capa de aplicación. No sustituyen las defensas de infraestructura frente a ataques volumétricos. Además, los contadores dependen de la caché configurada; en el despliegue actual con caché de archivos su alcance es local al servidor.

## Seguridad del webhook

Un webhook permite que un sistema externo inicie una comunicación con Agrónoma. Como no existe una sesión de usuario ni un Bearer convencional, es necesario autenticar el mensaje de otra manera.

**Aplicación en Agrónoma: implementada en Mercado.**

El endpoint `POST /api/v1/webhooks/cotizaciones` utiliza:

- HMAC-SHA256 sobre el cuerpo crudo de la solicitud;
- la firma enviada en `X-Firma`;
- un secreto específico configurado fuera del código;
- un `timestamp` dentro del cuerpo firmado y una ventana temporal;
- un límite de solicitudes por IP;
- validación de fecha, precio y cultivo;
- `event_id` para reconocer reenvíos.

La firma se verifica antes de interpretar el JSON. La comparación se realiza de forma segura. El webhook no utiliza autenticación Bearer y no pasa por el Gateway.

La firma permite comprobar que el contenido fue generado por alguien que conoce el secreto y que no fue modificado. La ventana temporal limita la reutilización tardía de mensajes y la deduplicación evita procesar dos veces un mismo `event_id`. No existe una lista de IP autorizadas para el webhook.

## Validación y errores

Los servicios validan las solicitudes antes de utilizar la información recibida. La validación comprueba tipos, formatos, rangos y reglas de negocio, además de las condiciones de pertenencia y autorización que correspondan.

Los errores controlados suelen mantener una estructura común con información como:

- `codigo`;
- `mensaje`;
- `detalles`.

No todos los errores tienen necesariamente esa estructura: las excepciones no controladas y algunos errores de método pueden conservar el formato de Laravel.

En producción se utiliza `APP_DEBUG=false` para evitar exponer información interna innecesaria. Las respuestas y los logs no deben incluir contraseñas, secretos, tokens completos, consultas SQL ni valores sensibles de configuración.

## Idempotencia

La idempotencia permite que una misma operación pueda recibirse más de una vez sin repetir su efecto funcional. Es especialmente importante cuando una comunicación falla y el emisor no sabe si el receptor llegó a procesar la solicitud.

**Aplicación en Agrónoma: implementada en operaciones concretas; no es una garantía global de todas las APIs.**

| Operación | Mecanismo |
| --- | --- |
| Lecturas de sensores en Campo | Unicidad por `(dispositivo_id, secuencia)` |
| Registros de lluvia en Campo | `clave_idempotencia` |
| Movimientos y anulaciones de Silos | `clave_idempotencia` UUID, restricción `UNIQUE` y comparación de la operación |
| Cálculo del índice de venta en Mercado | `clave_idempotencia` por cuenta |
| Webhook de Mercado | `event_id` con registro atómico |
| Eventos de la outbox | El mismo `event_id` en cada intento de entrega |
| Eventos procesados por Alertas | `event_id` único en `eventos_procesados` |

La idempotencia evita repetir el efecto de una operación ya reconocida. No garantiza que una solicitud o evento llegue a destino, ni significa que todos los endpoints acepten reintentos indistintamente.

## Concurrencia

La concurrencia aparece cuando dos o más operaciones intentan modificar simultáneamente un mismo recurso. Sin coordinación, ambas podrían leer el mismo estado inicial y producir un resultado inválido.

**Aplicación en Agrónoma: implementada en operaciones específicas.**

Silos protege los movimientos de stock mediante una transacción y `lockForUpdate()` sobre la fila del silo. El bloqueo se obtiene antes de calcular el stock y validar la operación. De esta manera, dos salidas simultáneas sobre el mismo silo se serializan: la segunda calcula el stock después de que la primera haya terminado.

El bloqueo también se utiliza en edición, baja, anulación y medición. La protección se limita al recurso y a las operaciones en las que el código aplica ese mecanismo; no es un bloqueo distribuido general entre microservicios.

Campo también utiliza transacciones y bloqueos en operaciones concretas, como el control de cupos y la recepción de lecturas. No debe inferirse que toda escritura de Agrónoma está protegida por `lockForUpdate()`.

## Health checks

Los health checks permiten consultar el estado básico de una aplicación sin ejecutar una operación de negocio.

**Aplicación en Agrónoma: implementada, con alcances diferentes según el componente.**

### Liveness

`GET /health/live`

Indica que la aplicación está respondiendo. En los servicios documentados devuelve una respuesta positiva sin comprobar todas las dependencias.

### Readiness

`GET /health/ready`

Comprueba condiciones básicas para atender operaciones. En los servicios de dominio normalmente verifica la conexión con su propia base de datos. En Alertas también informa sobre trabajos pendientes y fallidos, aunque estos contadores no hacen que por sí solos la respuesta deje de estar lista. El Gateway comprueba su configuración necesaria, no la disponibilidad de todos los servicios.

Un servicio puede estar vivo y, sin embargo, no encontrarse listo para trabajar correctamente. Los health checks no comprueban necesariamente todas las APIs externas, RabbitMQ ni todos los caminos funcionales.

## Timeouts

Un timeout establece cuánto tiempo puede esperar una operación una respuesta de otra aplicación. Evita que una solicitud permanezca bloqueada indefinidamente ante una dependencia que no responde.

**Aplicación en Agrónoma: implementada.**

Las comunicaciones HTTP entre servicios y proveedores tienen límites de tiempo. Por ejemplo, el Gateway utiliza timeouts diferenciados para Auth, Campo, Silos, Mercado y Alertas; las llamadas de Silos y Mercado a Campo y Silos también tienen límites definidos. Auth, Campo y Alertas establecen sus propios timeouts en las llamadas internas y externas.

El valor depende de la operación: no existe un único timeout global para toda Agrónoma. Algunos límites del Gateway están definidos en el código y no se configuran por entorno.

La expiración del timeout no demuestra que el servicio remoto no haya ejecutado la operación. Puede haberse producido el efecto y haberse perdido o retrasado solamente la respuesta. Por este motivo, los reintentos de operaciones con efectos deben tratarse con especial cuidado.

## Reintentos

Los reintentos permiten volver a intentar una comunicación cuando el fallo parece transitorio. Deben tener límites y condiciones claras para no multiplicar solicitudes ni repetir efectos.

**Aplicación en Agrónoma: parcial y condicionada al tipo de operación.**

El Gateway reintenta determinadas solicitudes `GET` ante fallos de conexión o respuestas 5xx sin `codigo`, pero no reintenta después de agotar un timeout. No reintenta automáticamente escrituras (`POST`, `PUT`, `PATCH`, `DELETE`), ni flujos como validación de token, resolución de contexto, resumen o SSE.

En las escrituras, la decisión de repetir corresponde al cliente o al mecanismo específico del servicio. Cuando la operación admite repetición, se utiliza idempotencia si está implementada.

En las outbox, los productores reintentan la entrega de eventos con backoff y un máximo configurado (ocho intentos por defecto). Los rechazos HTTP 400/422 se consideran definitivos. Los eventos que alcanzan el estado `fallido` no se reencolan automáticamente en todos los productores; la recuperación es manual mediante los endpoints internos que la contemplan.

## Circuit breaker

El circuit breaker evita insistir continuamente sobre una dependencia que está fallando. Puede abrir el circuito durante un período y permitir luego una llamada de prueba.

**Aplicación en Agrónoma: implementada en el Gateway y en determinadas integraciones de Mercado.**

Los estados conceptuales son:

- **Cerrado:** las solicitudes se procesan normalmente y se contabilizan los fallos según la política.
- **Abierto:** se rechazan temporalmente nuevas llamadas a la dependencia.
- **Semiabierto:** se permite una llamada de prueba para comprobar si la dependencia se recuperó.

El Gateway mantiene circuit breakers por servicio y para las rutas públicas de Auth. En su política, cinco fallos consecutivos abren el circuito durante 30 segundos. La clasificación de respuestas importa: los 5xx sin `codigo` cuentan como fallo, mientras que los errores controlados con `codigo` se propagan sin incrementar el contador.

Mercado mantiene circuit breakers en llamadas a Campo, Silos, proveedores, RabbitMQ y Alertas; sus umbrales y períodos dependen de cada integración. No existe un único circuito global que proteja todas las comunicaciones de Agrónoma.

## Fallback y degradación controlada

Un fallback ofrece una alternativa cuando una dependencia no está disponible. Solo es correcto si la alternativa contiene información válida y se comunica al consumidor que puede estar desactualizada o incompleta.

**Aplicación en Agrónoma: implementada en algunos flujos y no aplicable a otros.**

### Clima en Campo

Si Open-Meteo no está disponible y Campo conserva información anterior, puede devolver ese dato indicando que está desactualizado. Si no existe información previa, devuelve `503 clima_no_disponible`.

### Precios en Mercado

Mercado conserva las cotizaciones en su base de datos. Cuando un proveedor falla, puede servir el último dato disponible e indicar `desactualizada: true`. La base funciona como almacenamiento y respaldo; no existe una caché general de respuestas de precios. Si no hay ningún dato previo, puede responder `404 sin_datos`.

### Catálogo de cultivos en Mercado

Mercado mantiene una caché temporal del catálogo de Campo y una última copia válida. Si Campo no responde, puede utilizar esa copia cuando existe. Sin una copia válida, la operación que necesita el catálogo falla con `503`.

### Resumen del Gateway

`GET /v1/resumen` consulta Campo, Silos y Alertas en paralelo. Si una fuente falla o devuelve una respuesta inválida, conserva los bloques disponibles, marca `parcial` y describe la omisión. No incluye Mercado.

### Dependencias indispensables

Cuando una operación necesita obligatoriamente información que no puede obtener y no existe una alternativa válida, devuelve un error. Por ejemplo, Mercado no calcula el índice de venta si no puede obtener el resumen del silo correspondiente. No se generan precios, stocks ni mediciones ficticias para sustituir datos ausentes.

## Compensaciones

Una transacción SQL garantiza atomicidad dentro de una misma base de datos. Sin embargo, Auth y Campo mantienen persistencias independientes; por eso una operación que atraviesa ambos servicios no puede depender de una única transacción SQL distribuida.

**Aplicación en Agrónoma: implementada mediante rollback local y compensaciones de mejor esfuerzo.**

### Contratación

Auth crea al administrador y coordina con Campo la creación de la cuenta. Si el correo de bienvenida falla después de la creación, Auth elimina el usuario local y solicita a Campo eliminar la cuenta, siempre que Campo permita esa compensación. La compensación no equivale a una transacción distribuida y puede fallar si la cuenta ya tiene recursos asociados.

### Registro de empleados

Auth crea la identidad y Campo valida el código y mantiene la relación del empleado con la cuenta y la estancia. Si Campo no confirma la operación, Auth revierte su transacción local. Cuando corresponde, se ejecuta la compensación de Campo, que elimina el registro y devuelve el código a estado activo.

### Altas y bajas coordinadas

Campo también coordina con Auth la emisión o revocación de tokens de dispositivos y la desactivación de usuarios. En algunas bajas, Campo exige que Auth confirme primero; si no lo hace, la operación se detiene sin modificar los datos locales. En flujos que abarcan varias personas o recursos pueden existir fallos parciales que requieren reintentar o revisar el estado.

Las compensaciones permiten recuperar determinados fallos distribuidos sin compartir una transacción entre bases. No garantizan revertir cualquier operación ni sustituyen una revisión del estado cuando el resultado es incierto.

## Confiabilidad de eventos

Campo, Silos y Mercado producen eventos que posteriormente procesa Alertas. Los eventos permiten separar la operación que genera un cambio del procesamiento posterior que puede originar una alerta o una notificación.

**Aplicación en Agrónoma: implementada mediante Transactional Outbox, RabbitMQ y respaldo HTTP, con garantías limitadas.**

Cada productor registra el evento en su tabla `eventos_salida` dentro de la misma transacción que el cambio de negocio correspondiente. De esta forma, el cambio y el registro del evento se confirman o revierten juntos en la base de ese productor.

Luego se intenta entregar el evento mediante RabbitMQ (exchange `agrotech.eventos`). Si RabbitMQ falla, no enruta el mensaje o el circuito está abierto, se utiliza como respaldo un endpoint HTTP interno de Alertas. Los productores conservan el mismo `event_id` en los distintos intentos y aplican backoff. El máximo habitual es de ocho intentos; los rechazos 400/422 se consideran definitivos. Los eventos `fallido` requieren recuperación manual donde el servicio ofrece esa posibilidad.

Alertas recibe los eventos por RabbitMQ o por `POST /api/v1/interno/eventos`. Ambas vías convergen en la cola Laravel almacenada en la tabla `jobs` y en el job `ProcesarEvento`. Alertas valida el contrato, normaliza el evento, deduplica por `event_id`, controla el orden por entidad y aplica las reglas de generación, escalado u omisión de alertas.

Alertas utiliza `eventos_procesados.event_id` con restricción única y registra el avance de orden junto con los cambios de alerta en una transacción. Los eventos anteriores al último aplicado para su entidad se descartan como obsoletos. Los trabajos Laravel tienen tres intentos con esperas de 10, 60 y 300 segundos; los fallos definitivos quedan en `failed_jobs`.

Es importante distinguir las garantías de cada tramo:

- El registro en la outbox es atómico con el cambio de negocio local.
- Los productores realizan intentos de entrega con el mismo `event_id`; esto permite deduplicar, pero no garantiza entrega final.
- En la vía HTTP, una respuesta `202` de Alertas significa que el trabajo fue incorporado a la tabla `jobs`; no significa que la alerta ya haya sido procesada.
- En la vía RabbitMQ, `routed:true` indica que el broker enrutó el mensaje. Alertas lo retira con `ack_requeue_false` y luego intenta guardarlo en `jobs`. Existe una ventana de pérdida entre ambos pasos: si no puede persistirlo, termina en `failed_jobs` de la conexión `rabbitmq` y no se republica automáticamente.
- La deduplicación protege frente a reentregas, pero no sustituye el mecanismo de entrega.
- No hay workers permanentes en el despliegue final. El despacho de outbox y el drenado de Alertas dependen de solicitudes que disparan el proceso o de cron HTTP externo. Los eventos fallidos no se reencolan automáticamente en todos los servicios.

Por estas razones, Agrónoma no debe describirse como un sistema con entrega exactamente una vez ni como un sistema de eventos con garantía absoluta de no pérdida.

## Notificaciones

Alertas puede enviar correos mediante trabajos separados del camino principal que originó la alerta. La decisión de generar y guardar una alerta no depende de que el proveedor de correo responda en ese mismo momento.

Los trabajos se ejecutan mediante la cola Laravel de Alertas (`database`), con tres intentos y esperas de 10, 60 y 300 segundos; los fallos definitivos quedan en `failed_jobs`. El envío consulta Auth para resolver el correo del administrador y puede utilizar el destinatario de la alerta como respaldo cuando corresponde.

El procesamiento de esos trabajos requiere que se ejecute un drenado. En el despliegue final no existe un worker permanente: se utiliza el mecanismo de ejecución acotada disparado por tráfico o por cron HTTP externo. Por lo tanto, no debe afirmarse que los correos se procesan continuamente en segundo plano.

## Consistencia entre componentes

En un sistema distribuido, no todos los cambios se reflejan simultáneamente en todos los componentes. La consistencia eventual describe una situación en la que las réplicas o consumidores pueden observar estados diferentes durante un período, pero convergen cuando la propagación pendiente se completa.

**Aplicación en Agrónoma: parcial y condicionada.**

La separación de bases y el procesamiento asíncrono hacen que ciertos cambios se observen después en otros servicios. Por ejemplo, una lectura puede quedar guardada en Campo y su evento procesarse posteriormente en Alertas. Las cachés y los datos externos también pueden quedar temporalmente desactualizados.

Sin embargo, la convergencia no está garantizada en todos los casos: pueden agotarse los intentos, existir eventos `fallido`, producirse la ventana de pérdida en el consumo RabbitMQ→`jobs` o no ejecutarse el cron HTTP. Por eso es correcto hablar de propagación asíncrona y consistencia eventual condicionada, no de convergencia automática garantizada.

## Trazabilidad

La trazabilidad permite relacionar solicitudes y operaciones para investigar errores. En Agrónoma se utiliza `X-Request-Id`.

El Gateway genera un identificador nuevo para cada solicitud, lo registra en sus logs, lo devuelve en la respuesta y lo propaga a los servicios llamados. Los servicios internos solo adoptan un identificador recibido cuando la solicitud incluye el secreto válido y el formato es aceptado; de lo contrario generan uno propio.

El identificador se propaga en distintas llamadas HTTP internas. No se incluye en el contenido de los eventos ni viaja por RabbitMQ. Por eso la correlación puede interrumpirse al pasar del flujo HTTP al transporte asíncrono.

Los logs deben aportar información suficiente para investigar errores sin registrar contraseñas, secretos, firmas, tokens completos ni otros valores sensibles.

## Recuperación ante fallos

La recuperación ante fallos comienza por identificar qué componente o dependencia dejó de responder y cuál fue el último estado confirmado de la operación.

En Agrónoma, el diagnóstico puede apoyarse en:

- health checks;
- logs y `X-Request-Id`;
- estado de la base de datos correspondiente;
- estado de proveedores externos;
- estado de circuit breakers;
- trabajos fallidos (`failed_jobs`);
- eventos `pendiente` o `fallido` en `eventos_salida`;
- endpoints internos de despacho y drenado, ejecutados mediante cron HTTP externo o recuperación manual.

La recuperación debe evitar modificaciones manuales de datos de negocio sin conocer el estado real de la operación. Antes de repetir una escritura hay que determinar si el efecto pudo haberse producido y si existe una clave de idempotencia o una compensación adecuada.

## Replicación y alta disponibilidad

La replicación mantiene copias de datos en más de un nodo y puede permitir continuidad ante la caída de una instancia. La alta disponibilidad requiere además mecanismos de detección, conmutación y operación que reduzcan el tiempo de interrupción.

**Aplicación en Agrónoma: no implementada como arquitectura de alta disponibilidad.**

Cada servicio mantiene su propia base de datos independiente. El despliegue final en cPanel no utiliza replicación activa o pasiva de las bases de negocio ni failover automático entre réplicas. Tampoco se implementa un protocolo propio de heartbeats entre microservicios.

Los health checks, timeouts, circuit breakers, fallbacks y mecanismos de recuperación mejoran la tolerancia a fallos parciales, pero no equivalen a redundancia de infraestructura ni garantizan continuidad ante la caída del servidor o de una base de datos.

La replicación y la redundancia automática son posibilidades de evolución futura, no características actuales de Agrónoma.

## Limitaciones actuales

La seguridad y confiabilidad del sistema tienen límites conocidos:

- se utiliza un secreto compartido para proteger comunicaciones internas; su compromiso puede afectar a varios componentes;
- los tokens de usuario vencen a las 24 horas, pero su revocación puede tardar hasta 60 segundos en reflejarse en la caché del Gateway; para dispositivos la caché es de 5 segundos;
- los tokens de dispositivos no vencen automáticamente, aunque son revocables y regenerables;
- los códigos de estancia se guardan mediante HMAC-SHA256 y no en texto plano; cambiar `APP_KEY` invalida los códigos activos;
- los contadores de rate limiting y parte del estado de circuit breakers dependen de cachés locales al servidor;
- los health checks no verifican necesariamente todas las dependencias externas;
- no existen réplicas automáticas de las bases ni failover;
- el Gateway continúa siendo la puerta pública principal;
- los reintentos del Gateway no se aplican indiscriminadamente a escrituras y nunca se realizan después de agotar un timeout;
- la outbox no cuenta con un worker permanente: los despachos dependen del tráfico o de cron HTTP externo; los eventos `fallido` requieren recuperación manual;
- Alertas no tiene un worker permanente en el despliegue final; el drenado de su cola depende de tráfico o cron HTTP externo;
- en la lectura desde RabbitMQ existe una ventana entre retirar el mensaje del broker y persistir el job en `jobs`; si falla ese paso, queda en `failed_jobs` sin republicación automática;
- la deduplicación de eventos no garantiza su entrega;
- `X-Request-Id` no viaja dentro de los eventos ni por RabbitMQ, por lo que la trazabilidad se interrumpe en el transporte asíncrono;
- las compensaciones entre servicios son de mejor esfuerzo y no equivalen a una transacción distribuida;
- no todas las operaciones disponen de idempotencia ni de mecanismos de concurrencia equivalentes.

Estas limitaciones forman parte del estado actual de la plataforma. Identificarlas permite explicar con precisión qué garantías ofrece Agrónoma y qué mejoras podrían evaluarse en una evolución futura, sin atribuir al sistema comportamientos que todavía no implementa.
