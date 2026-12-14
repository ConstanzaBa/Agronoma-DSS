# Módulo 4 - Middleware y Componentes Distribuidos

## Introducción

Agrónoma utiliza distintas capas de middleware para comunicar el frontend, los servicios internos, las bases de datos y las integraciones externas, manteniendo separadas sus responsabilidades.

La arquitectura utiliza React como frontend y un API Gateway como punto de entrada hacia cinco microservicios independientes:

- Auth: identidad y autenticación.
- Campo: cuentas, establecimientos, lotes, sensores, lecturas y clima.
- Silos: almacenamiento, stock y mediciones.
- Mercado: información económica y decisiones comerciales.
- Alertas: procesamiento de eventos, generación de alertas y notificaciones.

El sistema utiliza diferentes mecanismos de intermediación y comunicación según las necesidades de cada componente:

- API Gateway para enrutar y proteger las solicitudes.
- REST y JSON para interoperabilidad.
- Laravel/Eloquent/PDO para el acceso a datos.
- APIs internas para la coordinación entre servicios.
- Variables de entorno y DNS para localizar servicios.
- RabbitMQ y HTTP para la entrega de eventos.
- Transactional Outbox para registrar eventos junto con las operaciones de negocio.
- Middleware de autenticación, autorización de entrada, contexto y seguridad.
- OpenAPI mediante Scramble para documentar contratos.
- Health checks para comprobar el estado de los componentes.

Cada microservicio mantiene su propia persistencia y sus responsabilidades de negocio. El Gateway no reemplaza a los servicios ni contiene las reglas específicas de cada dominio.

## API Gateway como middleware

El servicio `api` se ubica entre el frontend y los servicios internos:

```text
Frontend (React)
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

El frontend utiliza una única interfaz de acceso y no necesita conocer directamente la ubicación ni las particularidades internas de cada servicio.

El Gateway centraliza responsabilidades transversales como:

- autenticación de solicitudes mediante Auth;
- control del primer ingreso;
- restricciones de acceso para dispositivos;
- CORS;
- rate limiting;
- enrutamiento;
- resolución de contexto;
- propagación de identidad;
- generación de `X-Request-Id`;
- protección de rutas internas;
- timeouts;
- reintentos controlados;
- circuit breakers;
- operaciones agregadas como `/v1/resumen`;
- proxy del feed SSE de Alertas.

Sin embargo, el Gateway no centraliza toda la autorización del sistema. Los servicios continúan siendo responsables de las reglas de acceso y de negocio correspondientes a sus dominios.

Por ejemplo, el Gateway valida la identidad de un usuario y obtiene su contexto, pero Campo determina qué establecimientos y lotes pertenecen a ese usuario. Silos, Mercado y Alertas aplican después sus propias restricciones.

El Gateway no tiene base de datos propia. Utiliza una caché local de archivos para almacenar temporalmente identidades de tokens, contadores de rate limiting y estados de circuit breakers.

Esta información es efímera y puede perderse al reiniciar o limpiar la caché sin afectar la persistencia de los servicios.

## Flujo de middleware del Gateway

Las solicitudes atraviesan diferentes capas antes de llegar al servicio de destino.

El flujo general es:

```text
Solicitud HTTP
      |
      v
    CORS
      |
      v
  Request ID
      |
      v
¿Ruta pública?
   /       \
  Sí       No
  |         |
Rate limit  Autenticación
público     |
  |         v
  |     Primer ingreso
  |         |
  |         v
  |     Rate limit usuario
  |         |
  |         v
  |     Validación de ruta
  |         |
  |         v
  |     Permisos de sensor
  |         |
  |         v
  |     Contexto en Campo
  |         |
  |         v
  |     Circuit breaker
  |         |
  +---------+
       |
       v
   Reenvío HTTP
       |
       v
   Respuesta
```

No todos los pasos se ejecutan para todas las solicitudes.

Las rutas públicas de autenticación no necesitan un Bearer y se reenvían a Auth después de aplicar el límite correspondiente.

Las solicitudes autenticadas pasan por la validación de identidad y las restricciones de primer ingreso.

La resolución de contexto en Campo se realiza únicamente cuando el servicio de destino lo necesita.

Las solicitudes de salud y las operaciones preflight de CORS tienen tratamientos particulares.

## Enrutamiento

Las operaciones públicas utilizan rutas bajo `/v1`.

El Gateway determina qué servicio debe atender cada solicitud y la reenvía al destino correspondiente.

Conceptualmente:

```text
/v1/{servicio}/{ruta}
        |
        v
servicio correspondiente
```

Por ejemplo:

- Las operaciones de identidad se dirigen a Auth.
- Las operaciones productivas se dirigen a Campo.
- Las operaciones de almacenamiento se dirigen a Silos.
- Las operaciones económicas se dirigen a Mercado.
- Las consultas y operaciones de alertas se dirigen a Alertas.

Los destinos se mantienen en una lista permitida de servicios y sus URL se obtienen mediante configuración del servidor.

El frontend utiliza una única URL base y no conoce las direcciones internas de los microservicios.

El Gateway también dispone de rutas propias, como `/v1/resumen` y `/v1/estado`, que no son simples reenvíos a un servicio.

## APIs públicas e internas

Agrónoma diferencia entre los contratos disponibles para el frontend y las operaciones utilizadas exclusivamente para coordinación entre componentes.

Las APIs públicas son accedidas mediante el Gateway.

Las APIs internas se utilizan, entre otros casos, para:

- validar identidad;
- resolver contexto;
- crear o compensar cuentas;
- coordinar el registro de empleados;
- validar establecimientos;
- obtener información resumida de un silo;
- emitir y revocar tokens de sensores;
- desactivar usuarios;
- recibir eventos mediante HTTP;
- despachar eventos pendientes de la outbox;
- ejecutar procesos de mantenimiento.

Las llamadas internas utilizan un secreto compartido entre los servicios.

El Gateway no permite utilizar su proxy público para acceder a rutas que contengan el segmento `interno`. Las solicitudes que intentan acceder a esas rutas se rechazan.

El Gateway utiliza directamente sus propios clientes HTTP para comunicarse con los endpoints internos que necesita, como la validación de tokens de Auth y la resolución de contexto de Campo.

Esta separación evita exponer al cliente operaciones destinadas exclusivamente a la colaboración entre servicios.

Existe una limitación importante: el secreto compartido es el principal mecanismo de protección de las APIs internas. No se utilizan credenciales independientes para cada relación entre servicios.

Por lo tanto, un componente que posee ese secreto puede autenticarse frente a las rutas internas que lo aceptan.

## Propagación de identidad

Las cabeceras de identidad recibidas desde el cliente no se consideran una fuente confiable para determinar cuenta, rol o establecimiento.

El Gateway valida primero el Bearer mediante Auth y obtiene la identidad asociada.

Después construye las cabeceras internas correspondientes utilizando los datos devueltos por Auth y, cuando corresponde, por Campo.

Entre las cabeceras utilizadas se encuentran:

- `X-Gateway-Secret`;
- `X-Usuario-Id`;
- `X-Cuenta-Id`;
- `X-Usuario-Rol`;
- `X-Establecimiento-Id`;
- `X-Autenticable-Tipo`;
- `X-Autenticable-Id`;
- `X-Request-Id`.

El Gateway descarta las cabeceras internas enviadas por el cliente y las reconstruye desde cero.

La identidad de persona y la identidad de dispositivo tienen tratamientos diferentes.

Para una persona, Auth devuelve el identificador del usuario y su rol de identidad.

Para un dispositivo, Auth devuelve el identificador del dispositivo y sus permisos.

Los permisos del token de dispositivo sí son evaluados por el Gateway. Actualmente, el permiso admitido es `lecturas:crear`, que permite realizar `POST /v1/campo/lecturas`.

Los permisos ausentes o desconocidos producen un rechazo.

El Bearer se reenvía únicamente a Auth. Los demás servicios reciben la identidad mediante cabeceras internas y no necesitan validar directamente el token del usuario.

## Autenticación y caché de tokens

Auth es responsable de emitir y validar los tokens.

El Gateway consulta su endpoint interno de validación cuando necesita autenticar una solicitud.

Para reducir las consultas repetidas, almacena temporalmente los resultados satisfactorios en caché.

Existen dos tiempos diferentes:

| Tipo de identidad | Duración de caché |
|---|---:|
| Persona | 60 segundos |
| Dispositivo | 5 segundos |

Las claves de caché se construyen utilizando el hash SHA-256 del token.

El Gateway no conserva el token en claro como clave de caché.

La identidad con primer ingreso pendiente no se almacena como una identidad autenticada normal.

Cuando un usuario cierra sesión y Auth confirma correctamente el logout, el Gateway elimina el token correspondiente de su caché.

La caché reduce las consultas a Auth, pero introduce una ventana limitada de revocación: un token revocado fuera de una operación de logout puede continuar siendo reconocido hasta que expire su entrada de caché.

Por este motivo, la caché de autenticación es temporal y no constituye una fuente independiente de identidad.

## Resolución de contexto

Campo mantiene la información necesaria para establecer el contexto funcional de cada usuario.

Es la autoridad sobre:

- cuenta;
- rol operativo;
- establecimiento asignado;
- relación entre usuarios y cuentas.

El Gateway consulta el endpoint interno de contexto de Campo cuando una solicitud se dirige a Silos, Mercado o Alertas.

También realiza esa consulta para construir el resumen agregado.

El contexto no se almacena en una caché del Gateway.

Campo devuelve información como:

- usuario;
- cuenta;
- rol;
- establecimiento, cuando corresponde.

Un administrador puede no tener un establecimiento asociado, ya que opera sobre los recursos permitidos de su cuenta.

Un empleado debe tener una asignación activa a una estancia para obtener el contexto correspondiente.

Si Campo no puede resolver el contexto, la solicitud no continúa normalmente hacia el servicio de destino.

Este mecanismo evita duplicar en el Gateway la lógica que determina la pertenencia de los usuarios a las cuentas y establecimientos.

### Diferencia entre Campo y los demás servicios

Campo tiene un comportamiento particular respecto de las cabeceras de contexto.

Para sus rutas propias, Campo utiliza `X-Usuario-Id` y resuelve cuenta, rol y establecimiento directamente desde su propia base de datos.

Ignora `X-Cuenta-Id`, `X-Usuario-Rol` y `X-Establecimiento-Id` recibidos.

En cambio, Silos, Mercado y Alertas reciben el contexto resuelto por el Gateway mediante las cabeceras internas correspondientes.

Esta diferencia refleja una decisión arquitectónica: Campo es el propietario de la información de contexto, mientras que los demás servicios reciben esa información para aplicar sus propias reglas.

## Identificación de solicitudes

Cada solicitud procesada por el Gateway recibe un `X-Request-Id` nuevo.

El identificador se genera en el Gateway y no se adopta directamente el enviado por el cliente.

El valor permite relacionar registros pertenecientes a una misma petición cuando la operación atraviesa varios componentes.

El identificador se propaga en las llamadas internas y se devuelve en la respuesta al frontend.

También se utiliza en los registros de diagnóstico y en los errores emitidos dentro del flujo SSE.

Los servicios adoptan el identificador recibido únicamente cuando la solicitud incluye un `X-Gateway-Secret` válido y el valor cumple el formato permitido. Si no se cumplen esas condiciones, generan uno propio.

Las llamadas internas pueden conservar el identificador para facilitar el seguimiento de una operación.

Sin embargo, `X-Request-Id` no se incorpora al sobre de los eventos ni se envía a RabbitMQ.

El identificador de solicitud y el identificador de evento tienen finalidades diferentes:

- `X-Request-Id` relaciona una solicitud HTTP.
- `event_id` identifica un evento de negocio durante sus intentos de entrega y procesamiento.

## CORS

El Gateway centraliza la política CORS utilizada entre el frontend y el backend.

Los orígenes permitidos se mantienen mediante configuración y se comparan de forma exacta.

El navegador puede realizar solicitudes preflight mediante `OPTIONS`, que reciben una respuesta `204`.

La política define los métodos y cabeceras admitidos, entre ellos:

- `GET`;
- `POST`;
- `PUT`;
- `PATCH`;
- `DELETE`;
- `OPTIONS`;
- `Authorization`;
- `Content-Type`;
- `Accept`;
- `Last-Event-ID`.

También expone al navegador cabeceras como `X-Request-Id` y `Retry-After`.

CORS permite controlar qué orígenes pueden realizar solicitudes desde el navegador, pero no reemplaza la autenticación ni la autorización.

Una solicitud que supera la política CORS todavía debe atravesar los controles de seguridad correspondientes.

## Rate limiting

El Gateway aplica límites de solicitudes antes de alcanzar los servicios internos.

Las políticas distinguen diferentes grupos:

| Grupo | Alcance |
|---|---|
| Público | Login, registro y contratación, por IP |
| Usuario | Solicitudes autenticadas, por persona o dispositivo |
| Autenticación fallida | Intentos de autenticación rechazados, por IP |

Los límites habituales son:

- 10 solicitudes por minuto para el grupo público;
- 120 solicitudes por minuto para el grupo autenticado;
- 30 solicitudes por minuto para intentos de autenticación fallidos.

Los valores pueden modificarse mediante configuración.

Cuando una solicitud supera el límite correspondiente, el Gateway responde `429 demasiadas_solicitudes` y proporciona `Retry-After`.

Las rutas de salud y las solicitudes preflight no utilizan estos límites.

Los contadores se almacenan en la caché configurada, que en el despliegue actual utiliza almacenamiento local de archivos.

Por esta razón, los contadores no constituyen un mecanismo distribuido entre múltiples servidores independientes.

Además, la configuración actual de proxies de confianza no está habilitada. Por lo tanto, la IP utilizada para determinados límites puede corresponder al proxy que realiza la llamada y no necesariamente a la IP original del cliente.

## Acceso a datos

Los servicios Laravel utilizan Eloquent/PDO para acceder a sus respectivas bases MySQL.

Esta capa permite trabajar con la persistencia desde las abstracciones proporcionadas por el framework.

Cada servicio accede únicamente a los datos pertenecientes a su dominio:

- Auth utiliza su persistencia para usuarios y tokens.
- Campo utiliza su persistencia para cuentas, establecimientos, lotes, sensores y lecturas.
- Silos utiliza su persistencia para silos, movimientos y mediciones.
- Mercado utiliza su persistencia para cotizaciones, supuestos y resultados comerciales.
- Alertas utiliza su persistencia para reglas, alertas, eventos procesados y colas de trabajo.

El Gateway no utiliza Eloquent ni tiene base de datos propia.

Mantiene únicamente estado efímero en caché para autenticación, rate limiting y circuit breakers.

Las relaciones entre servicios utilizan identificadores lógicos. No existen claves foráneas que relacionen directamente las tablas de bases pertenecientes a distintos microservicios.

Un servicio no utiliza Eloquent para realizar JOIN directamente sobre las tablas de otro microservicio.

Cuando necesita datos externos a su dominio utiliza el contrato correspondiente.

Por ejemplo, Mercado solicita a Silos un resumen de almacenamiento mediante una API interna. No consulta directamente las tablas de Silos.

De manera similar, Campo solicita a Auth la emisión o revocación de tokens de dispositivos en lugar de modificar sus tablas.

## REST y JSON

Agrónoma utiliza REST sobre HTTP para sus comunicaciones síncronas y JSON como representación principal de los datos intercambiados.

Este mecanismo se utiliza tanto entre frontend y Gateway como en las APIs internas que necesitan una respuesta inmediata.

Los contratos HTTP permiten que productor y consumidor compartan una interfaz sin depender de las clases PHP ni de la estructura interna de las tablas del otro componente.

La comunicación REST permite mantener independientes los servicios y facilita la sustitución o modificación de sus implementaciones internas mientras se respeten los contratos.

## Contratos

Las comunicaciones entre componentes se consideran contratos explícitos.

Cada operación define aspectos como:

- método;
- ruta;
- parámetros;
- cuerpo;
- respuesta;
- códigos HTTP;
- autenticación;
- contexto necesario.

Agrónoma mantiene contratos REST para las APIs y contratos de eventos para las comunicaciones asíncronas.

Los contratos internos establecen qué información proporciona cada servicio y qué condiciones debe cumplir una solicitud.

Por ejemplo, el resumen de Silos utilizado por Mercado requiere el secreto interno y el identificador de cuenta correspondiente.

El servicio verifica que el silo pertenezca a esa cuenta antes de devolver los datos.

Esta forma de comunicación permite que cada componente conserve el control sobre su información.

## OpenAPI y Scramble

Las APIs Laravel utilizan Scramble para generar documentación OpenAPI.

Los contratos OpenAPI permiten documentar:

- rutas;
- métodos;
- parámetros;
- cuerpos;
- respuestas.

También permiten describir las interfaces públicas e internas según las rutas y las validaciones implementadas.

Cada servicio genera su propia documentación OpenAPI.

El Gateway tiene una documentación independiente que describe sus rutas propias y el proxy público, pero no reemplaza la documentación de Auth, Campo, Silos, Mercado o Alertas.

La documentación generada se obtiene a partir de las rutas, validaciones y respuestas del código.

No obstante, puede presentar diferencias puntuales respecto del comportamiento real, como determinadas respuestas de validación o códigos de éxito.

Por ese motivo, OpenAPI debe interpretarse como una representación del contrato documentado y contrastarse con la implementación cuando se necesita conocer el comportamiento exacto.

Los README explican las responsabilidades generales y la arquitectura, mientras que OpenAPI permite consultar los detalles técnicos de las interfaces.

## Versionado

Las APIs de los microservicios utilizan el prefijo:

`/api/v1`

El Gateway expone las operaciones públicas bajo:

`/v1`

El versionado hace explícita la versión del contrato utilizada por los consumidores.

Los cambios de una API deben considerar su impacto sobre el frontend y sobre otros servicios.

Agregar información opcional puede mantener la compatibilidad, mientras que eliminar campos, cambiar sus tipos o modificar su significado puede afectar a los consumidores existentes.

Los eventos también tienen su propio versionado. Los contratos actuales de eventos utilizan la versión 2 y Alertas conserva compatibilidad de recepción con eventos de versión 1, que normaliza a la estructura actual.

El versionado de eventos es independiente del versionado de las rutas REST.

## Contratos internos principales

### Gateway → Auth

El Gateway utiliza Auth para validar la identidad asociada al Bearer y obtener la información necesaria del usuario o dispositivo autenticado.

También reenvía las operaciones públicas de login, registro y contratación, y las operaciones autenticadas de perfil y sesión.

La validación de tokens se realiza mediante una ruta interna protegida por el secreto compartido.

El Gateway no administra los usuarios ni genera los tokens.

### Gateway → Campo

El Gateway consulta Campo para obtener el contexto funcional requerido por Silos, Mercado y Alertas.

Campo determina la cuenta, el rol y la estancia a partir de su propia base.

El Gateway propaga ese contexto a los servicios que lo necesitan.

### Auth → Campo

Auth utiliza operaciones internas de Campo durante la contratación y el registro de empleados.

Campo es responsable de crear la cuenta, aplicar los límites del plan y asociar al empleado con una estancia mediante un código.

Cuando una coordinación falla, también pueden intervenir operaciones de compensación.

### Campo → Auth

Campo utiliza Auth para:

- emitir tokens de dispositivos;
- regenerar tokens;
- revocar tokens;
- desactivar usuarios.

Las operaciones que requieren confirmación de Auth pueden impedir que Campo complete una baja o eliminación cuando el servicio de identidad no responde correctamente.

### Silos → Campo

Silos utiliza Campo para validar que un establecimiento pertenece a la cuenta correspondiente y para verificar los tipos de cultivo.

Las referencias de cuenta, establecimiento y cultivo se mantienen como identificadores lógicos, sin acceso directo a la base de Campo.

### Mercado → Silos

Mercado obtiene mediante una API interna la información necesaria de un silo para calcular el índice de oportunidad de venta.

El resumen incluye datos como stock, cultivo, humedad y temperatura.

Mercado valida la cuenta recibida y utiliza la información devuelta sin consultar directamente las tablas de Silos.

### Mercado → Campo

Mercado utiliza el catálogo de cultivos de Campo.

El catálogo permite relacionar cultivos con cotizaciones y obtener los límites de humedad utilizados en determinadas evaluaciones comerciales.

Mercado mantiene una caché temporal del catálogo y puede utilizar una copia válida anterior mientras se actualiza la información.

### Alertas → Auth

Alertas consulta Auth únicamente cuando necesita resolver información del administrador para enviar un correo.

Auth no interviene en la decisión de a quién pertenece una alerta ni en las reglas de visibilidad de las alertas.

### Productores → Alertas

Campo, Silos y Mercado pueden generar eventos que posteriormente procesa Alertas.

El productor conoce el contrato del evento, pero no necesita ejecutar las reglas internas del consumidor.

Alertas valida el sobre, procesa el evento, controla duplicados y aplica las reglas correspondientes.

## Comunicación mediante eventos

Los eventos permiten separar los servicios que originan información del componente encargado de reaccionar ante ella.

El flujo general es:

```text
Campo -----\
Silos ------+--> eventos --> Alertas
Mercado ---/
```

Los productores utilizan Transactional Outbox para registrar los eventos junto con sus operaciones de negocio.

La entrega puede realizarse mediante RabbitMQ o mediante un respaldo HTTP hacia Alertas.

Alertas recibe los eventos y los incorpora a su cola Laravel para su procesamiento.

El Gateway no publica ni consume eventos de mensajería.

Su participación se limita a las operaciones de entrada del frontend y al proxy del feed SSE de Alertas.

## Localización de servicios

Agrónoma utiliza una estrategia de localización acorde con su infraestructura actual.

El Gateway obtiene las direcciones mediante configuración del lado servidor:

```text
SERVICIO_AUTH_URL
SERVICIO_CAMPO_URL
SERVICIO_SILOS_URL
SERVICIO_MERCADO_URL
SERVICIO_ALERTAS_URL
```

En producción existen subdominios estables y DNS resuelve esas direcciones.

Los servicios que necesitan comunicarse directamente con otros utilizan sus propias variables de configuración.

Por ejemplo:

- Campo utiliza la dirección de Auth y Alertas.
- Silos utiliza las direcciones de Campo y Alertas.
- Mercado utiliza las direcciones de Campo, Silos y Alertas.
- Alertas utiliza la dirección de Auth para resolver información de correo.

El frontend solo necesita conocer al Gateway.

Actualmente no se utiliza un registro dinámico como Consul o etcd porque la infraestructura no mantiene conjuntos dinámicos de réplicas que aparezcan y desaparezcan durante la ejecución.

La localización es estática y depende de las URL configuradas y de la resolución DNS.

## Health checks

Los servicios disponen de mecanismos para comprobar su estado.

Se diferencian dos comprobaciones:

### Liveness

`GET /health/live`

Permite comprobar que la aplicación está respondiendo.

En la implementación actual, los servicios devuelven una respuesta satisfactoria sin realizar una comprobación completa de todas sus dependencias.

### Readiness

`GET /health/ready`

Permite comprobar si el servicio cumple los requisitos básicos para atender solicitudes.

Los servicios que utilizan bases de datos verifican su conexión mediante una consulta simple.

Alertas también informa datos relacionados con los trabajos pendientes y fallidos.

El Gateway, que no tiene base de datos, verifica la configuración necesaria y la presencia de las URL de los cinco servicios.

Las comprobaciones no son equivalentes:

| Componente | Comprobación principal |
|---|---|
| Gateway | Configuración y URL necesarias |
| Auth | Base de datos |
| Campo | Base de datos |
| Silos | Base de datos |
| Mercado | Base de datos |
| Alertas | Base de datos e información de trabajos |

Un resultado correcto de readiness no significa que absolutamente todas las integraciones externas estén funcionando.

Por ejemplo, la comprobación de Alertas no verifica que RabbitMQ esté disponible ni que Auth responda.

De la misma manera, Campo no consulta Open-Meteo durante su health check.

Los health checks permiten comprobar condiciones básicas del servicio, pero no constituyen un sistema completo de monitoreo de todas las dependencias.

## Estado del sistema

El Gateway dispone de una operación de estado accesible para administradores cuando está habilitada mediante configuración.

Esta operación consulta los health checks de los servicios y presenta información agregada sobre la disponibilidad de los componentes.

También considera el estado local de los circuit breakers.

El resultado puede indicar un estado general correcto o degradado y permite identificar qué servicios no pudieron verificarse.

La operación `/v1/estado` es un mecanismo de diagnóstico, no una sonda de readiness del Gateway.

Por otro lado, `/v1/resumen` es una operación funcional que combina información productiva, de almacenamiento y de alertas.

Ambas operaciones tienen finalidades diferentes.

## Componentes distribuidos

Cada componente mantiene una responsabilidad específica:

- `auth`: identidad y autenticación;
- `campo`: estructura productiva, usuarios operativos, dispositivos, lecturas y clima;
- `silos`: almacenamiento y movimientos;
- `mercado`: información económica y DSS comercial;
- `alertas`: procesamiento de eventos, reglas y alertas;
- `api`: intermediación entre frontend y backend.

Los componentes se relacionan mediante contratos explícitos y no mediante memoria compartida o acceso directo a las tablas de otros microservicios.

La independencia de las bases permite que cada servicio mantenga su propio modelo de datos y evolucione sin modificar directamente la persistencia de los demás.

## Concurrencia

Agrónoma no utiliza un modelo de actores.

Los problemas actuales de concurrencia se resuelven mediante mecanismos adaptados a cada caso:

- transacciones;
- bloqueo de registros con `lockForUpdate()`;
- claves de idempotencia;
- secuencias;
- locks de aplicación;
- eventos.

Por ejemplo, Silos utiliza bloqueo dentro de una transacción para proteger el stock frente a salidas simultáneas.

El stock no se guarda como un contador independiente, sino que se calcula a partir de los movimientos registrados.

El bloqueo de la fila del silo permite serializar las operaciones que necesitan leer el stock y registrar un nuevo movimiento.

Campo utiliza secuencias y restricciones de unicidad para reconocer lecturas repetidas de sensores.

Estos mecanismos resuelven problemas concretos de concurrencia sin incorporar una infraestructura adicional de actores.

## Resiliencia del middleware

Las comunicaciones remotas pueden fallar aunque el componente que inició la solicitud continúe funcionando.

Por este motivo, el Gateway y los servicios utilizan mecanismos de resiliencia.

### Timeouts

Las llamadas HTTP tienen tiempos máximos de espera.

Los valores dependen del servicio y del tipo de operación.

El Gateway, por ejemplo, utiliza tiempos diferentes para las operaciones públicas de autenticación y las llamadas a los servicios de negocio.

Una operación que supera su timeout no puede considerarse automáticamente fallida desde el punto de vista del efecto remoto: el destinatario podría haber completado el procesamiento sin que el emisor recibiera la respuesta.

### Circuit breakers

El Gateway mantiene un circuito por servicio y un circuito independiente para las operaciones públicas de Auth.

El circuito puede pasar por tres estados:

- cerrado;
- abierto;
- semiabierto.

Cuando se acumulan cinco fallos consecutivos, el circuito se abre durante aproximadamente 30 segundos.

Durante ese período, las solicitudes se rechazan sin realizar una nueva llamada remota.

Después se permite una llamada de prueba para determinar si la dependencia volvió a responder.

La clasificación de errores es importante:

- Las excepciones, timeouts, errores de conexión y determinados 5xx sin código de negocio se consideran fallos.
- Las respuestas 2xx, 3xx y 4xx se consideran respuestas satisfactorias para el estado del circuito.
- Los 5xx que incluyen un código de error de negocio se propagan, pero no necesariamente abren el circuito.

Los servicios también utilizan mecanismos de circuit breaker para determinadas dependencias externas y transportes.

### Reintentos

El Gateway no reintenta indiscriminadamente todas las operaciones.

La política permite hasta dos intentos para determinados GET cuando existe una conexión rechazada o una respuesta 5xx sin código de negocio recibida rápidamente.

No reintenta después de agotar un timeout.

Las operaciones de escritura como POST, PUT, PATCH y DELETE no se reintentan automáticamente.

Esta distinción evita repetir operaciones que podrían haber producido efectos en el servicio remoto.

Cuando una operación necesita ser repetible, debe utilizar los mecanismos de idempotencia correspondientes.

## Fachadas del Gateway

El Gateway no se limita a reenviar solicitudes.

También contiene operaciones propias que agregan información de diferentes servicios.

### Resumen

`GET /v1/resumen`

El resumen consulta información de Campo, Silos y Alertas.

Las consultas se realizan en paralelo y el Gateway construye una respuesta agregada.

Si alguno de los servicios no responde correctamente, el bloque correspondiente puede aparecer como `null` y se registra la omisión.

La respuesta incluye:

- lotes;
- silos;
- alertas;
- `parcial`;
- `omisiones`.

El resumen puede devolver HTTP 200 aun cuando parte de la información no esté disponible.

Si falla la resolución del contexto en Campo, la operación no puede continuar normalmente y devuelve un error de disponibilidad.

El resumen no incluye información de Mercado.

### SSE

El Gateway también funciona como intermediario del feed de Alertas.

El frontend no necesita conocer la URL interna de Alertas.

El flujo es:

```text
Frontend
   |
   v
Gateway
   |
   v
Alertas
```

El Gateway utiliza una conexión HTTP de transmisión para obtener los eventos del servicio y devolverlos al navegador.

La conexión tiene un timeout de establecimiento y un límite total de aproximadamente 35 segundos.

Una vez iniciado el flujo, los errores no pueden devolverse como una respuesta HTTP convencional. Por eso, el Gateway puede emitir un único evento SSE terminal de error.

El cliente debe interpretar ese evento y decidir si corresponde reconectar.

El frontend utiliza `fetch` con autorización porque `EventSource` no permite establecer directamente la cabecera `Authorization`.

También debe respetar el cursor `Last-Event-ID` para continuar desde el último evento recibido.

## Limitaciones del despliegue

La infraestructura productiva de Agrónoma está adaptada a cPanel.

Por este motivo, el sistema utiliza mecanismos compatibles con las capacidades reales del entorno:

- HTTP/HTTPS;
- REST;
- JSON;
- DNS;
- variables de entorno;
- servicios Laravel independientes;
- tareas programadas mediante cron HTTP externo.

El despliegue no utiliza workers permanentes.

Los procesos que necesitan ejecución periódica se invocan mediante mecanismos programados y ejecuciones acotadas.

Campo utiliza cron HTTP externo para despachar eventos y marcar códigos de estancia vencidos.

Silos y Mercado disponen de endpoints internos para despachar sus eventos pendientes.

Alertas realiza pasadas acotadas de drenado de su cola Laravel mediante los mecanismos disponibles, incluyendo su Scheduler o el endpoint interno de procesamiento.

Por lo tanto, no debe suponerse que existe un proceso residente ejecutándose continuamente en segundo plano.

Actualmente no se utilizan gRPC, Consul, etcd, Kubernetes ni service mesh.

La localización de servicios es configurada y no dinámica, y los health checks no sustituyen un sistema completo de orquestación.

Estas decisiones mantienen la infraestructura alineada con las necesidades actuales del proyecto y evitan incorporar componentes adicionales que no son necesarios para su despliegue.

## Ejemplo de interoperabilidad: índice de oportunidad de venta

El cálculo del índice permite observar cómo colaboran distintos dominios sin compartir sus bases:

```text
Frontend
   |
Gateway
   |
Mercado ----> Silos
   |
   +----> Campo
   |
   +--> cálculo del índice
   |
   +--> Outbox --> RabbitMQ / HTTP --> Alertas
```

El frontend realiza la solicitud al Gateway.

El Gateway autentica al usuario y obtiene el contexto desde Campo.

Mercado recibe las cabeceras internas y solicita a Silos los datos necesarios del recurso.

Silos sigue siendo propietario de la información del almacenamiento y Mercado utiliza únicamente los datos definidos por ese contrato.

Mercado también consulta el catálogo de Campo cuando necesita información de cultivos.

Con esos datos y su propia información económica, calcula el índice y guarda el resultado.

La operación utiliza una clave de idempotencia para evitar cálculos duplicados ante reintentos de la misma intención.

El resultado y el evento correspondiente se registran dentro de una transacción local.

Posteriormente, Alertas recibe el evento y aplica sus reglas de negocio.

Este ejemplo muestra cómo los componentes pueden colaborar mediante middleware y contratos sin compartir sus bases de datos ni mezclar sus responsabilidades.

## Decisiones de arquitectura

Las principales decisiones de middleware y componentes distribuidos de Agrónoma son:

- Mantener un único punto de entrada público mediante el Gateway.
- Separar autenticación de autorización de negocio.
- Utilizar Auth como autoridad de identidad.
- Utilizar Campo como autoridad de cuenta y contexto.
- Reconstruir las cabeceras internas para evitar confiar en datos enviados por el cliente.
- Mantener las APIs internas protegidas mediante un secreto compartido.
- Conservar bases de datos independientes.
- Utilizar contratos REST para las comunicaciones síncronas.
- Utilizar eventos y Transactional Outbox para procesamiento desacoplado.
- Documentar las interfaces mediante OpenAPI.
- Utilizar DNS y variables de entorno para localizar servicios.
- Aplicar timeouts y circuit breakers para contener fallos.
- Mantener el despliegue compatible con cPanel mediante ejecuciones programadas.

Estas decisiones buscan equilibrar separación de responsabilidades, seguridad, interoperabilidad y simplicidad operativa.

## Conclusión

El middleware y los componentes distribuidos de Agrónoma permiten que diferentes servicios colaboren sin perder su independencia funcional y de persistencia.

El API Gateway centraliza el acceso externo y determinadas responsabilidades transversales, mientras que Auth, Campo, Silos, Mercado y Alertas conservan la autoridad sobre sus respectivos dominios.

Los contratos REST, la propagación controlada de identidad, las APIs internas, los eventos, los mecanismos de resiliencia y la documentación OpenAPI permiten integrar los componentes de manera explícita.

La arquitectura no requiere incorporar todos los mecanismos posibles de middleware distribuido. Utiliza aquellos que responden a las necesidades reales del sistema y a las condiciones de su infraestructura productiva.