# Módulo 6 - Patrones y Escalabilidad

## Introducción

Agrónoma utiliza una arquitectura distribuida para separar responsabilidades, reducir el acoplamiento entre componentes y controlar la propagación de fallos. La solución está compuesta por un frontend React, un API Gateway y los servicios Auth, Campo, Silos, Mercado y Alertas. Cada servicio mantiene su propia base de datos y se comunica con los demás mediante APIs REST internas; determinados hechos de negocio se propagan mediante eventos.

Los principales patrones y mecanismos que pueden identificarse en la implementación son:

- API Gateway;
- Proxy;
- Fachada;
- Adaptador, en integraciones concretas;
- Circuit Breaker;
- publicación y observación de eventos;
- separación entre eventos y comandos;
- Transactional Outbox y entrega mediante RabbitMQ con respaldo HTTP.

La separación por servicios también permite analizar de forma independiente qué componentes pueden experimentar mayor crecimiento de datos o carga.

Es importante distinguir la aplicación real de los patrones de sus posibles usos teóricos. Agrónoma no implementa escalado horizontal dinámico, balanceo entre réplicas, replicación de bases de datos ni sharding. Estas estrategias se presentan como posibles evoluciones si la carga o los requisitos de disponibilidad las justifican.

## API Gateway

El servicio `api` constituye el punto de entrada utilizado por el frontend React. El Gateway enruta las solicitudes hacia Auth, Campo, Silos, Mercado y Alertas.

Centraliza responsabilidades transversales como:

- validación de tokens con Auth;
- control inicial de acceso y restricciones de primer ingreso;
- CORS;
- rate limiting;
- enrutamiento hacia los servicios;
- resolución del contexto de cuenta y estancia mediante Campo para las rutas de Silos, Mercado y Alertas;
- propagación de identidad y contexto mediante cabeceras internas construidas por el propio Gateway;
- generación y propagación de `X-Request-Id`;
- bloqueo del acceso público a rutas `/interno/*`;
- timeouts, reintentos controlados y circuit breakers;
- fachadas para el resumen y el feed SSE de Alertas.

El frontend utiliza una única URL base y no necesita conocer las direcciones individuales de los servicios. Las reglas propias de cada dominio permanecen en los servicios correspondientes.

El Gateway no tiene base de datos propia, no guarda usuarios, cuentas ni tokens y no contiene las reglas de negocio de Campo, Silos o Mercado. Mantiene estado efímero en la caché configurada, como la validación temporal de tokens, circuit breakers y contadores de rate limit.

## Patrón Proxy

El Gateway actúa como Proxy cuando recibe una solicitud y la reenvía al servicio responsable.

El flujo general es:

**Frontend React → API Gateway → Servicio**

Antes de realizar el reenvío, el Gateway puede:

- validar la identidad con Auth;
- aplicar restricciones de acceso;
- resolver el contexto del usuario cuando corresponde;
- construir las cabeceras internas necesarias;
- aplicar rate limiting;
- comprobar el estado del circuit breaker;
- aplicar los límites de tiempo configurados.

El Gateway descarta las cabeceras `X-*` enviadas por el cliente y construye las que transmite a los servicios a partir de la información validada. También evita que el proxy público permita acceder a las rutas `/interno/*`.

El Gateway actúa como intermediario, pero no reemplaza al servicio de dominio. Silos continúa siendo responsable del stock; Campo, de la estructura productiva; Mercado, de la lógica comercial; Alertas, del procesamiento de alertas. Auth mantiene la identidad y los tokens.

No todas las llamadas internas pasan por el Gateway. Los servicios también se comunican directamente cuando sus flujos lo requieren, por ejemplo Auth con Campo, Mercado con Silos y Campo con Auth o Alertas.

## Patrón Fachada

Agrónoma utiliza el Gateway como Fachada mediante `GET /v1/resumen`.

Esta operación ofrece una única interfaz para obtener información de distintos dominios. El Gateway consulta Campo, Silos y Alertas en paralelo y agrupa los resultados.

Conceptualmente:

```text
                 +--> Campo
Frontend --> API +--> Silos
                 +--> Alertas
                      |
                      v
             respuesta agrupada
```

El frontend no necesita coordinar individualmente esas tres solicitudes.

La respuesta incluye los bloques disponibles y señala los que no pudieron obtenerse mediante `parcial` y `omisiones`. Si una dependencia falla o devuelve una respuesta inválida, el bloque correspondiente puede quedar en `null`; el Gateway no inventa información para completar el resumen. La operación responde `200` con el resultado parcial, salvo que falle la resolución del contexto.

El resumen no consulta Mercado. Además, el Gateway ofrece una fachada para el feed SSE de Alertas, que transmite el flujo del servicio hacia el cliente.

El mismo Gateway puede actuar como Proxy en las solicitudes que simplemente reenvía y como Fachada en aquellas que coordinan varios componentes.

## Patrón Adaptador

El patrón Adaptador permite integrar componentes externos cuyos contratos o formatos no coinciden directamente con los utilizados por el sistema. En Agrónoma se identifican adaptaciones concretas en integraciones de proveedores, especialmente en Mercado.

### Clima en Campo

Campo encapsula la comunicación con Open-Meteo. El servicio consulta al proveedor con un timeout y utiliza su propia representación de los datos para responder a la aplicación. El resto del sistema consume la API de Campo y no necesita invocar directamente a Open-Meteo.

Campo mantiene una caché de 30 minutos con clave por coordenadas y conserva historial en `registros_clima`. Si el proveedor no está disponible, puede utilizar el último dato guardado e indicar `desactualizada: true`; si no existe un dato anterior, responde `503 clima_no_disponible`.

Esta encapsulación cumple una función de adaptación de la integración, aunque no debe afirmarse que toda la comunicación entre servicios utiliza un patrón Adapter formal.

### Mercado

Mercado concentra la integración con proveedores externos de información económica, entre ellos granos.ar y DolarAPI. Los adaptadores de proveedores aíslan los detalles de consulta y transformación de esos datos respecto de las reglas comerciales internas.

Mercado mantiene los datos globales de cotizaciones, divisas e insumos en su propia base. Las lecturas responden normalmente con lo almacenado y la actualización se realiza de forma diferida, después de responder; en un arranque sin datos guardados, determinadas consultas `GET` pueden esperar al proveedor.

La actualización diferida utiliza un candado y un período de enfriamiento. Si el proveedor falla, Mercado conserva y puede servir el último dato disponible, indicando su estado de desactualización. También existe actualización mediante cron HTTP externo.

Mercado consulta el catálogo de cultivos de Campo mediante una API REST. Mantiene una caché temporal de diez minutos y una última copia válida, con refresco posterior a la respuesta y candado. Esto evita que cada operación dependa necesariamente de una consulta nueva al catálogo, aunque si no hay copia válida y Campo no responde, las operaciones que necesitan el catálogo pueden fallar.

## Circuit Breaker

El Circuit Breaker evita insistir continuamente sobre una dependencia que está fallando. Puede abrir el circuito durante un período y permitir luego una llamada de prueba.

En Agrónoma este mecanismo está implementado en el Gateway y en integraciones concretas de Mercado. No es un mecanismo único y global para todas las comunicaciones entre servicios.

### Cerrado

Las solicitudes se procesan normalmente y los fallos relevantes se contabilizan.

### Abierto

Después de alcanzar el umbral configurado, las nuevas solicitudes hacia la dependencia afectada fallan rápidamente sin volver a esperar el timeout completo.

### Semiabierto

Una vez transcurrido el período configurado, se permite una solicitud de prueba.

Si la operación funciona, el circuito vuelve al estado cerrado. Si vuelve a fallar, permanece abierto.

En el Gateway, la configuración por defecto abre el circuito tras cinco fallos consecutivos y lo mantiene abierto durante 30 segundos antes de permitir la llamada de prueba. Existe un circuito por servicio y otro para las rutas públicas de Auth. El estado se conserva en la caché local configurada.

La clasificación de respuestas es relevante: las excepciones, los timeouts, los fallos de conexión y los 5xx sin `codigo` cuentan como fallos. Los errores 5xx que incluyen un `codigo` no vacío se propagan, pero no incrementan ni limpian el contador.

Mercado mantiene circuit breakers específicos en sus integraciones con Campo, Silos, RabbitMQ, Alertas y proveedores externos, con umbrales y períodos que dependen de cada integración. Por ejemplo, los circuitos de publicación hacia RabbitMQ y de respaldo hacia Alertas tienen sus propias condiciones.

El Circuit Breaker contiene fallos, pero no repara el servicio remoto ni aumenta su capacidad. Según el flujo, la respuesta ante una dependencia afectada puede ser un error controlado, una respuesta parcial o un fallback basado en información válida previamente almacenada.

## Observador distribuido

Campo, Silos y Mercado pueden producir eventos que posteriormente procesa Alertas. Este mecanismo permite que los productores informen hechos ocurridos sin incorporar directamente las reglas internas de Alertas.

El flujo general es:

```text
Campo -----\
Silos ------+--> eventos --> Alertas
Mercado ---/
```

Entre los eventos utilizados se encuentran:

- `lectura.recibida`;
- `silo.temperatura`;
- `cotizacion.actualizada`;
- `indice.venta`.

Alertas recibe estos eventos y decide qué reglas y acciones corresponden. Por ejemplo, puede generar una alerta de humedad a partir de una lectura de Campo, una alerta de temperatura a partir de un evento de Silos o una alerta comercial a partir de eventos de Mercado.

La separación reduce el acoplamiento entre el dominio que produce la información y el componente encargado de reaccionar ante ella. Los productores conocen el contrato del evento y el mecanismo de entrega, pero no las reglas internas de Alertas.

### Transactional Outbox y transporte

Los productores registran primero los eventos en su tabla local `eventos_salida`, dentro de la misma transacción que el cambio de negocio correspondiente. Esto vincula atómicamente el cambio local y el registro pendiente de publicación.

Después intentan entregar el evento mediante RabbitMQ, utilizando el exchange `agrotech.eventos`. Si RabbitMQ falla, no enruta el mensaje o el circuito está abierto, se utiliza como respaldo un endpoint HTTP interno de Alertas. Los productores conservan el mismo `event_id` durante los reintentos y aplican backoff. Los intentos tienen un máximo configurado (ocho por defecto); los rechazos HTTP 400/422 se consideran definitivos. Los eventos que quedan en estado `fallido` requieren recuperación manual mediante los mecanismos internos disponibles.

Alertas puede recibir eventos por RabbitMQ o por `POST /api/v1/interno/eventos`. Ambas vías convergen en su cola Laravel, almacenada en la tabla `jobs`, y en el job `ProcesarEvento`. Alertas valida el contrato, normaliza el evento, deduplica por `event_id`, controla el orden por entidad y aplica sus reglas.

Es importante no confundir las dos colas llamadas `alertas.eventos`: una es la cola de RabbitMQ y otra es la cola interna de Laravel. La primera se lee mediante la API HTTP de gestión de RabbitMQ cuando está configurado ese transporte; la segunda persiste los jobs en la base de Alertas.

Alertas utiliza `eventos_procesados.event_id` con restricción única y registra el avance del orden junto con los cambios de alerta en una transacción. Los eventos anteriores al último aplicado para su entidad se descartan como obsoletos.

### Alcance real del patrón

La implementación utiliza publicación de eventos y un consumidor que observa hechos de otros dominios. No debe interpretarse como un Observer clásico en memoria ni como una notificación instantánea garantizada.

La entrega puede demorarse, agotar sus intentos o quedar en estado `fallido`. En RabbitMQ, el consumidor retira el mensaje antes de persistir el job en la cola Laravel; existe una ventana de pérdida entre ambos pasos si falla esa persistencia. Los fallos quedan registrados en `failed_jobs` de la conexión RabbitMQ, sin republicación automática.

Además, el despliegue final no utiliza workers permanentes. El despacho de outbox y el drenado de Alertas dependen de solicitudes que disparan el proceso o de cron HTTP externo, según el servicio. Por eso la propagación es asíncrona y condicionada por los mecanismos de ejecución disponibles.

## Mensaje-comando

Agrónoma diferencia entre informar un hecho y solicitar una acción concreta.

Un evento describe algo que ya ocurrió. Por ejemplo:

- se recibió una lectura;
- cambió la temperatura de un silo;
- se actualizó una cotización;
- se calculó un índice de venta.

El envío de un correo asociado a una alerta representa, en cambio, una acción concreta que debe ejecutarse. Esta separación permite mantener la lógica de notificación fuera del productor que originó el evento.

Dentro de Alertas, los jobs de la cola interna de Laravel, como `ProcesarEvento` y `EnviarCorreoAlerta`, representan trabajos concretos que el servicio debe ejecutar. Tienen reintentos y registro de fallos en `failed_jobs`.

El uso de jobs no significa que Agrónoma disponga de un sistema de workers permanentes en producción. El procesamiento de la cola de Alertas se realiza mediante pasadas acotadas disparadas tras la recepción HTTP, por el Scheduler disponible en el servicio o mediante el endpoint interno de procesamiento. En el despliegue final en cPanel, la ejecución periódica se apoya en cron HTTP externo y no en un worker residente.

## Eventos y comandos

La diferencia principal está en la intención:

| Tipo | Intención | Ejemplo |
| --- | --- | --- |
| Evento | Informa un hecho ocurrido | `lectura.recibida` |
| Comando | Solicita ejecutar una acción | Procesar un evento o enviar el correo de una alerta |

Los productores de eventos no necesitan conocer todas las posibles reacciones. Un comando, en cambio, tiene una acción y un responsable más concretos.

En Agrónoma, los eventos se utilizan para comunicar cambios entre dominios y los jobs de Laravel representan tareas concretas que Alertas debe ejecutar. No todos los eventos se traducen necesariamente en una alerta ni todos los trabajos son comandos distribuidos entre microservicios.

## Desacoplamiento

Los patrones utilizados buscan reducir cuánto necesita conocer un componente sobre la implementación de otro.

- El frontend conoce el Gateway, pero no necesita conocer las URLs internas individuales de los servicios.
- Auth administra identidades y tokens; Campo administra cuentas, planes, estancias, lotes y dispositivos.
- Los servicios de dominio utilizan APIs REST cuando necesitan información de otro dominio y no consultan directamente sus tablas.
- Los productores conocen el contrato de los eventos, pero no las reglas internas de Alertas.
- Las integraciones externas permanecen encapsuladas dentro del servicio que las consume.
- Cada servicio mantiene su propia base de datos y utiliza identificadores lógicos para referirse a entidades de otros servicios, sin claves foráneas entre esas bases.

Esta separación permite modificar implementaciones manteniendo estables los contratos utilizados por otros componentes. No elimina las dependencias: por ejemplo, Mercado necesita consultar Silos para calcular un índice de venta y necesita el catálogo de Campo en determinados flujos.

## Escalabilidad

La división por servicios permite analizar la capacidad de cada dominio de forma independiente. No todos los componentes tienen el mismo perfil de carga o crecimiento.

### Campo

Las lecturas de sensores representan uno de los conjuntos de datos con mayor potencial de crecimiento, ya que los dispositivos pueden generar registros continuamente. Campo también conserva historial de clima y registros de lluvia.

### Alertas

Su carga depende de los eventos recibidos, las reglas evaluadas, las alertas generadas, las notificaciones y los trabajos de su cola interna, almacenada en su propia base.

### Silos

Su carga depende de las operaciones de stock, movimientos, mediciones y consultas de los silos. Las operaciones que modifican un mismo silo utilizan transacciones y bloqueos de fila para coordinar concurrencia.

### Mercado

Su carga depende de consultas económicas, cálculos del índice de venta, historial e integraciones con proveedores externos. Las cotizaciones y divisas son datos globales, mientras que los supuestos y resultados del índice son privados por cuenta.

### Auth

Su actividad se relaciona principalmente con usuarios, autenticaciones, tokens, recuperación de contraseña y validaciones solicitadas por el Gateway y otros servicios.

Esta separación permite identificar qué componente presenta problemas de capacidad antes de intentar escalar toda la plataforma. Sin embargo, la separación lógica en servicios no implica que la infraestructura actual pueda aumentar automáticamente la cantidad de instancias.

## Escalado vertical

Una primera posibilidad de crecimiento consiste en aumentar los recursos disponibles para una instancia existente.

Esto puede incluir más CPU, memoria o capacidad del entorno de alojamiento. Es una alternativa que no requiere distribuir la carga entre varias instancias, pero mantiene el mismo componente como punto individual de ejecución y posee límites físicos y económicos.

En Agrónoma, el despliegue final se realiza en cPanel. El escalado vertical dependería de los recursos que permita el plan de alojamiento o de una migración a un entorno con mayor capacidad. No debe confundirse con una capacidad automática ya implementada por la aplicación.

## Escalado horizontal

El escalado horizontal consiste en disponer de varias instancias equivalentes de un servicio y distribuir el tráfico entre ellas.

La infraestructura productiva actual de Agrónoma no implementa escalado horizontal dinámico. El despliegue está adaptado al hosting disponible mediante cPanel y no existe actualmente un conjunto de réplicas de cada microservicio administrado automáticamente.

Por tanto, la utilización de microservicios no implica por sí misma que Agrónoma escale horizontalmente. La separación por dominios permite que esa estrategia pueda evaluarse de forma independiente para cada componente si en el futuro existe una necesidad real y una infraestructura apropiada.

## Estado y múltiples instancias

Agregar réplicas no consiste únicamente en copiar una aplicación. Antes de desplegar varias instancias sería necesario revisar los estados que actualmente utilizan componentes como:

- caché;
- rate limiting;
- circuit breakers;
- locks;
- colas;
- procesamiento de trabajos;
- tareas periódicas.

En el despliegue actual, varias de estas funciones utilizan caché de archivos local al servidor. Por ejemplo, el Gateway mantiene allí la caché temporal de validación de tokens, los circuit breakers y los contadores de rate limit. Mercado utiliza caché y candados para coordinar actualizaciones; Campo mantiene caché de clima y del estado del lote. Alertas utiliza su propia base para la cola Laravel y los registros de procesamiento.

Ese estado local no debe suponerse compartido entre futuras réplicas. Para escalar horizontalmente sería necesario definir qué estado debe centralizarse o coordinarse y cómo se evitarían ejecuciones duplicadas.

El diseño utiliza tokens Bearer en lugar de mantener una sesión de usuario exclusivamente en la memoria del Gateway, pero esto no resuelve por sí solo la distribución de cachés, locks, colas ni tareas periódicas.

## Balanceo de carga

Agrónoma no utiliza actualmente un balanceador propio para distribuir solicitudes entre varias instancias de un mismo microservicio.

Si en una futura infraestructura se desplegaran múltiples réplicas, sería necesario incorporar un mecanismo capaz de repartir el tráfico y evitar dirigir nuevas solicitudes hacia instancias no disponibles.

El balanceo deberá incorporarse junto con una estrategia coherente para el estado compartido, las tareas periódicas, las colas y los bloqueos. No es una solución aislada ni una característica que se derive automáticamente de tener un API Gateway.

## Escalabilidad de bases de datos

Actualmente cada servicio mantiene su propia base de datos MySQL o MariaDB según su configuración documentada. Las bases son independientes y no existen réplicas productivas documentadas para ellas.

Separar el backend en microservicios no hace automáticamente escalable la persistencia. Si aumenta considerablemente el volumen, será necesario analizar por servicio:

- cantidad de lecturas y escrituras;
- crecimiento de tablas;
- índices;
- conexiones;
- consultas frecuentes;
- almacenamiento;
- copias de seguridad;
- posibles necesidades de replicación o particionamiento.

La estrategia adecuada depende del cuello de botella que se identifique. La separación de bases permite analizar y evolucionar la persistencia de cada dominio sin convertirla en una única base compartida.

## Sharding

Agrónoma no utiliza sharding actualmente.

La tabla de lecturas de sensores de Campo representa uno de los conjuntos de información con mayor potencial de crecimiento debido a la generación continua de telemetría. Si ese volumen creciera hasta convertirse en un problema real, podría evaluarse una estrategia de particionamiento o distribución de datos.

La decisión de cómo dividir los datos debería basarse en las consultas y patrones de escritura observados, así como en las capacidades del motor y de la infraestructura elegida.

El sharding se considera una posibilidad de evolución y no una característica de la infraestructura productiva actual.

## Sharding y replicación

El particionamiento y la replicación solucionan problemas diferentes.

El sharding divide un conjunto de información entre distintos fragmentos. La replicación mantiene copias del mismo estado, por ejemplo para disponibilidad o distribución de lecturas.

Agrónoma no utiliza actualmente ninguna de estas estrategias en sus bases de datos de negocio. Una evolución futura deberá decidir cuál de ellas resulta necesaria según se busque aumentar capacidad, disponibilidad o ambas.

La existencia de bases independientes por servicio no constituye replicación ni sharding: responde a la separación de responsabilidades y propiedad de los datos.

## Procesamiento asíncrono

Los eventos y trabajos permiten separar determinadas tareas del camino principal de una solicitud. En Agrónoma, los productores registran eventos en una outbox dentro de la transacción local y realizan su entrega después de responder o mediante los endpoints de despacho. Alertas procesa los eventos recibidos mediante una cola interna de Laravel (`database`) y separa también el envío de correo.

El transporte de eventos utiliza RabbitMQ con respaldo HTTP directo a Alertas. La outbox conserva el evento pendiente cuando no se logra entregar y aplica reintentos con backoff. Los eventos que agotan sus intentos o son rechazados definitivamente pueden quedar `fallido` y requieren recuperación manual en los servicios que ofrecen esa operación.

Sin embargo, desacoplar una tarea no significa disponer de capacidad ilimitada ni garantiza ejecución inmediata. El despliegue final en cPanel no utiliza workers permanentes. Campo, Silos y Mercado despachan sus outbox mediante llamadas disparadas por el flujo o por cron HTTP externo. Alertas realiza pasadas acotadas de drenado y su ejecución periódica depende del mecanismo configurado para el entorno.

Una infraestructura futura con procesos persistentes permitiría evaluar el aumento independiente de consumidores según la cantidad de trabajo pendiente. Esa posibilidad no describe el despliegue actual.

## Integraciones externas

Los proveedores externos también pueden limitar la capacidad del sistema. Las llamadas externas incorporan:

- latencia;
- dependencia de disponibilidad;
- posibles límites o cuotas;
- riesgo de propagar fallos;
- cambios en formatos o contratos.

Agrónoma reduce parte de esta dependencia encapsulando las integraciones en los servicios que las necesitan, aplicando timeouts, circuit breakers, validación y almacenamiento de datos anteriores cuando corresponde.

Campo conserva datos meteorológicos y Mercado conserva cotizaciones y divisas. Mercado también utiliza caché del catálogo de Campo. Estos mecanismos permiten responder con información previamente obtenida cuando la dependencia falla, siempre que exista una copia válida y que el flujo permita utilizarla.

Aumentar la cantidad de instancias de un servicio propio no elimina las restricciones impuestas por una API externa.

## Observabilidad

Antes de intentar aumentar capacidad es necesario identificar qué componente constituye realmente el cuello de botella.

Agrónoma dispone de mecanismos básicos de diagnóstico:

- logs de aplicación;
- `X-Request-Id`;
- health checks;
- códigos de error controlados;
- información de trabajos fallidos (`failed_jobs`);
- estado de eventos pendientes o fallidos en `eventos_salida`;
- endpoint de diagnóstico del Gateway, habilitable para administradores.

El Gateway genera un `X-Request-Id` nuevo por solicitud, lo registra y lo propaga a las llamadas internas correspondientes. Los servicios pueden adoptarlo cuando reciben una solicitud interna autenticada y con formato válido. Sin embargo, el identificador no se incorpora al contenido de los eventos ni viaja por RabbitMQ, por lo que la correlación se interrumpe al pasar al transporte asíncrono.

La infraestructura actual no dispone de una plataforma centralizada completa de métricas y trazas distribuidas. La observabilidad puede ampliarse en una futura evolución para analizar de forma conjunta:

- latencia;
- tráfico;
- errores;
- saturación de recursos;
- profundidad y antigüedad de las colas;
- tiempos de entrega y procesamiento de eventos.

Los health checks de los servicios tampoco comprueban todas las dependencias externas. Por ejemplo, las comprobaciones de readiness de los servicios de dominio verifican principalmente su propia base de datos; no equivalen a una prueba integral de todo el sistema.

## Pruebas de carga

La escalabilidad debe validarse mediante mediciones. Una prueba de carga debería utilizar un escenario reproducible y observar, entre otros valores:

- percentiles de latencia;
- throughput;
- tasa de error;
- utilización de los recursos que puedan estar limitando la capacidad;
- comportamiento de las colas y del procesamiento asíncrono.

No se dispone en las fichas técnicas finales de resultados verificados que permitan afirmar una mejora cuantitativa concreta mediante escalado horizontal. Por este motivo, no se afirma que la escalabilidad horizontal haya sido demostrada mediante mediciones.

Las pruebas de carga son una práctica de validación posible, no una funcionalidad de runtime de Agrónoma.

## CI/CD

La integración y entrega continuas (CI/CD) permiten automatizar verificaciones y despliegues, algo especialmente útil en una solución compuesta por varios servicios.

Sin embargo, las fichas técnicas finales utilizadas como fuente de verdad para este módulo no documentan un pipeline de CI/CD operativo ni permiten confirmar un flujo concreto de GitHub Actions. Por lo tanto, no corresponde afirmar que Agrónoma tenga actualmente automatizadas sus pruebas o despliegues mediante esa herramienta.

La automatización de verificaciones y despliegues puede considerarse una mejora futura. Cualquier descripción de pipelines deberá ajustarse a los workflows que estén efectivamente presentes y utilizados en el repositorio.

## Resiliencia

Agrónoma incorpora mecanismos orientados a contener fallos y permitir recuperaciones controladas, entre ellos:

- timeouts;
- reintentos acotados para operaciones seleccionadas;
- circuit breakers;
- fallbacks basados en información anterior válida;
- health checks;
- idempotencia;
- transacciones y bloqueos en operaciones concretas;
- compensaciones entre servicios;
- Transactional Outbox;
- RabbitMQ con respaldo HTTP;
- deduplicación y control de orden de eventos;
- registro de trabajos y eventos fallidos.

Estos mecanismos permiten tratar determinados fallos de forma controlada, pero no garantizan disponibilidad permanente ni entrega de eventos exactamente una vez. Actualmente no se documenta una campaña completa de pruebas de chaos engineering o inyección sistemática de fallos, por lo que ese tipo de validación queda como una posible evolución del proyecto.

## Limitaciones actuales

La infraestructura mantiene algunas restricciones conocidas:

- un único API Gateway como punto público de entrada;
- despliegue en cPanel;
- ausencia de escalado horizontal dinámico;
- ausencia de balanceo propio entre réplicas de microservicios;
- bases de datos independientes por servicio, sin replicación productiva documentada;
- ausencia de sharding productivo;
- cachés, contadores y parte del estado de resiliencia locales al servidor;
- ausencia de workers permanentes;
- despacho de outbox y drenado de Alertas dependientes de solicitudes y cron HTTP externo, según el servicio;
- eventos que pueden quedar `fallido` y requieren recuperación manual;
- una ventana de pérdida posible entre la lectura desde RabbitMQ y la persistencia del job en la cola Laravel de Alertas;
- dependencia de proveedores externos;
- observabilidad distribuida todavía básica;
- `X-Request-Id` que no se propaga dentro de los eventos ni por RabbitMQ;
- ausencia de resultados cuantitativos verificados que demuestren escalado horizontal;
- CI/CD no confirmado por las fichas técnicas como pipeline operativo.

Estas limitaciones permiten diferenciar las capacidades actualmente implementadas de las posibles evoluciones futuras de la infraestructura.
