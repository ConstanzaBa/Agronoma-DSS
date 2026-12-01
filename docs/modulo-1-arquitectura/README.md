# Módulo 1 - Arquitectura

## Objetivo

Este módulo documenta la arquitectura de **Agrónoma**, un Sistema de Soporte a la Toma de Decisiones (DSS) orientado al ámbito agropecuario.

La arquitectura separa las distintas responsabilidades del sistema en servicios independientes e integra información de campo, almacenamiento de granos, mercado y alertas detrás de un único punto de entrada.

Para describir la solución se utiliza el **modelo 4+1 de Kruchten**, analizando el sistema desde las vistas lógica, de desarrollo, de procesos y física, y relacionándolas mediante escenarios concretos de funcionamiento.

## Clasificación de la arquitectura

Agrónoma puede analizarse desde dos ejes diferentes:

| Eje             | Clasificación                 |
| --------------- | ----------------------------- |
| Infraestructura | Distribuida, cliente-servidor |
| Desarrollo      | Microservicios por dominio    |

La infraestructura es distribuida porque los servicios funcionan como componentes independientes, se comunican mediante la red, no comparten memoria y pueden fallar de manera independiente.

Desde el punto de vista del desarrollo, las responsabilidades están separadas por dominio. Cada servicio administra su propia lógica y, cuando corresponde, su propia persistencia.

### Qué aplica Agrónoma y qué no

| Concepto del módulo | Estado en Agrónoma | Aplicación concreta |
| --- | --- | --- |
| Modelo 4+1 (cuatro vistas y escenarios) | Aplica | Este documento describe las cuatro vistas y los recorre con escenarios reales. |
| Infraestructura distribuida | Aplica | Seis servicios backend más el frontend, cada uno en su propio subdominio, sin memoria compartida y con comunicación por HTTP y mensajería. |
| Cliente-servidor | Aplica | Frontend → Gateway, Gateway → servicios y servicio → servicio (por ejemplo, Mercado → Silos). |
| Desarrollo por microservicios | Aplica | Auth, Campo, Silos, Mercado y Alertas, cada uno con su base de datos y su API; el Gateway no tiene base de datos. |
| Infraestructura centralizada | Aplica en parte | No hay un servidor único, pero el Gateway es el punto de entrada común, y Auth (validación de tokens) y Campo (contexto de cuenta) son dependencias duras de otros servicios. |
| Redundancia y alta disponibilidad | No implementada | El despliegue no incluye replicación ni alta disponibilidad: separar servicios no evita que la caída de uno de ellos afecte a las rutas que dependen de él. |
| Procesamiento paralelo | No aplica | No se usa cómputo sobre memoria compartida; el sistema es de uso transaccional y de reglas, no de cálculo intensivo. |

## Arquitectura general

El usuario interactúa con una aplicación web desarrollada en React.

El frontend no accede directamente a los servicios internos. Sus solicitudes, al igual que las de los dispositivos, pasan primero por `api`, que cumple el rol de **API Gateway**.

La estructura general es:

**Frontend React → API Gateway → servicios de dominio**

Los servicios principales son:

- `auth`
- `campo`
- `silos`
- `mercado`
- `alertas`

Además existen comunicaciones directas entre determinados servicios cuando una operación necesita información de otro dominio.

Campo, Silos y Mercado también producen eventos que posteriormente procesa Alertas.

Existen dos accesos que no pasan por el Gateway, porque no son del frontend: el webhook de cotizaciones que recibe Mercado de un sistema externo (autenticado por firma HMAC) y las tareas periódicas, que se disparan mediante cron HTTP externo contra rutas internas protegidas con un secreto compartido.

Las integraciones con terceros quedan encapsuladas en el dominio correspondiente. Campo consume información meteorológica y Mercado concentra las integraciones relacionadas con precios y divisas.

El Gateway funciona como punto central de acceso, mientras que los servicios mantienen las responsabilidades de sus respectivos dominios.

## Componentes principales

### Frontend

Aplicación web desarrollada en React y responsable de presentar la información al usuario.

Consume el backend exclusivamente mediante el API Gateway y permite visualizar y operar sobre la información proporcionada por los diferentes servicios. Para las novedades de alertas combina el feed SSE con consultas REST periódicas.

### API Gateway (`api`)

Es la puerta de entrada utilizada por el frontend y por los dispositivos para acceder al backend.

Entre sus responsabilidades se encuentran:

- enrutar solicitudes;
- validar la autenticación mediante Auth (con una caché corta de la validación);
- aplicar CORS;
- aplicar limitación de solicitudes (para rutas públicas, para personas y dispositivos autenticados y para tokens rechazados);
- resolver mediante Campo el contexto del usuario (cuenta, rol y establecimiento), únicamente para las rutas de Silos, Mercado y Alertas y para `/v1/resumen`;
- propagar identidad, cuenta, rol y establecimiento cuando corresponde;
- reconstruir las cabeceras internas en lugar de confiar en las enviadas por el cliente;
- generar un `X-Request-Id` por solicitud y propagarlo a los servicios;
- impedir la exposición pública de las rutas `/interno/*`;
- aplicar timeouts por servicio y circuit breakers frente a fallos;
- reintentar únicamente solicitudes `GET`, y nunca después de agotar un timeout;
- limitar los tokens de dispositivo a la operación de enviar lecturas;
- proporcionar operaciones propias: el resumen agregado `/v1/resumen`, el diagnóstico `/v1/estado` (deshabilitado por defecto) y el proxy del feed SSE de Alertas.

El Gateway no posee base de datos propia (solo utiliza una caché efímera para la validación de tokens, los límites y los circuit breakers) y no concentra las reglas de los distintos dominios.

### `auth`

Centraliza la identidad y autenticación de usuarios y dispositivos.

Gestiona:

- usuarios;
- contraseñas, incluyendo su cambio y su recuperación;
- login;
- tokens de acceso;
- tokens de dispositivos;
- validación de tokens para los demás servicios;
- primer ingreso;
- perfil;
- registro de empleados;
- coordinación del flujo de contratación.

Los administradores no disponen de un registro público. Se crean mediante la contratación de una cuenta.

Durante ese flujo, Auth crea al administrador y coordina con Campo la creación de la cuenta y su plan. El administrador recibe una contraseña temporal que deberá reemplazar durante el primer ingreso.

Los empleados se registran mediante un código de estancia generado previamente por el administrador en Campo (de un solo uso, con vencimiento y revocable) y quedan asociados a la cuenta y al establecimiento correspondientes.

### `campo`

Gestiona el núcleo productivo de Agrónoma:

- cuentas;
- planes;
- establecimientos rurales;
- empleados;
- códigos de estancia;
- lotes;
- cultivos;
- dispositivos;
- lecturas de sensores;
- lluvia;
- clima.

También es la fuente utilizada para resolver el contexto funcional de los usuarios.

A partir del identificador del usuario puede determinar la cuenta, el rol operativo y el establecimiento correspondiente. Campo recalcula ese contexto desde su propia base en cada pedido y no confía en las cabeceras de contexto recibidas.

Campo integra además la información meteorológica (con caché y respaldo en el último dato almacenado) y genera eventos relacionados con la telemetría recibida, que registra en su outbox (`eventos_salida`).

### `silos`

Gestiona:

- silos y silobolsas;
- capacidad;
- cultivo almacenado;
- humedad y temperatura;
- movimientos de entrada y salida;
- stock.

El stock se obtiene a partir del historial de movimientos.

Las operaciones críticas utilizan transacciones y bloqueo de registros para evitar inconsistencias cuando varias solicitudes intentan modificar simultáneamente el mismo silo.

Los datos se aíslan mediante el contexto de cuenta y establecimiento, que Silos recibe ya resuelto desde el Gateway.

Cuando es necesario, Silos consulta a Campo para validar que un establecimiento pertenece a la cuenta correspondiente y que el cultivo existe.

Cada medición registra un evento de temperatura en la outbox de Silos, y el servicio ofrece un resumen interno por silo que consume Mercado.

### `mercado`

Concentra las funciones económicas y de soporte a la decisión.

Gestiona:

- cotizaciones de granos;
- divisas;
- precios de insumos;
- supuestos de margen;
- margen estimado;
- índice de oportunidad de venta;
- historial de resultados.

Las cotizaciones, divisas e insumos funcionan como información global de referencia.

Los precios se actualizan de forma diferida: Mercado responde con el último dato almacenado y actualiza después, conservando el último valor si el proveedor falla. Solo cuando no hay ningún dato guardado las consultas esperan al proveedor.

Los supuestos, márgenes e índices se relacionan con la cuenta correspondiente y son de uso exclusivo del administrador.

Para calcular el índice de oportunidad de venta, Mercado solicita a Silos la información necesaria del almacenamiento y verifica que el recurso corresponda a la cuenta. También consulta a Campo el catálogo de cultivos (con caché) para resolver los cultivos cotizados y el límite de humedad.

El índice se genera mediante un `POST` idempotente y se consulta mediante un `GET`, que devuelve el último resultado almacenado sin recalcular.

También encapsula las integraciones externas utilizadas para obtener información económica y recibe cotizaciones mediante un webhook firmado.

### `alertas`

Procesa eventos producidos por otros servicios y aplica reglas para generar alertas.

Entre sus responsabilidades se encuentran:

- reglas de alerta;
- alertas activas;
- atención y resolución;
- objetivos de precio;
- procesamiento de eventos (con deduplicación, control de orden y una cola interna de Laravel que se drena sin worker permanente);
- notificaciones, incluido el correo opcional;
- feed de novedades hacia el frontend.

Las alertas se relacionan con la cuenta y, cuando corresponde, con el establecimiento, lote o silo involucrado.

El administrador puede acceder a las alertas correspondientes a su cuenta. Los empleados quedan restringidos a la estancia que les corresponde y no ven las alertas de mercado ni de objetivo de precio.

Los objetivos de precio pertenecen a la cuenta.

## Modelo 4+1

### Vista lógica

La vista lógica representa las funcionalidades disponibles para el usuario y los conceptos principales del dominio.

En Agrónoma aparecen, entre otros:

- cuentas y planes;
- administradores y empleados;
- establecimientos;
- lotes;
- cultivos;
- dispositivos;
- lecturas;
- lluvia y clima;
- silos;
- movimientos y stock;
- cotizaciones;
- márgenes;
- índices de venta;
- objetivos de precio;
- reglas;
- alertas.

Cada conjunto de conceptos se encuentra asociado al servicio responsable de su dominio.

### Vista de desarrollo

El código se organiza en proyectos independientes según responsabilidad:

- `front/`
- `api/`
- `auth/`
- `campo/`
- `silos/`
- `mercado/`
- `alertas/`

El frontend utiliza React y los servicios backend utilizan Laravel/PHP.

La interacción entre dominios no se resuelve mediante acceso directo a las tablas de otros servicios.

Las relaciones se mantienen mediante identificadores lógicos y la comunicación se realiza mediante APIs, endpoints internos protegidos o eventos.

### Vista de procesos

Durante la ejecución, Agrónoma combina distintos mecanismos de comunicación y coordinación:

- REST/HTTP para operaciones que necesitan una respuesta inmediata;
- eventos v2 para procesamiento desacoplado, registrados en una outbox transaccional y transportados mediante RabbitMQ con respaldo HTTP;
- Laravel Queue (cola en base de datos) para el procesamiento interno de los eventos en Alertas;
- SSE para novedades de alertas;
- un webhook firmado (HMAC) para recibir cotizaciones de un sistema externo;
- transacciones y bloqueos para operaciones concurrentes;
- idempotencia para operaciones que pueden repetirse;
- timeouts en las llamadas entre servicios, circuit breakers en el Gateway y en Mercado, y rate limiting en el Gateway;
- un `X-Request-Id` propagado entre servicios para trazar una solicitud distribuida.

El Gateway recibe las solicitudes externas y las dirige al dominio correspondiente.

Campo, Silos y Mercado producen eventos que posteriormente consume Alertas, evitando que los productores tengan que conocer su lógica interna. La entrega es *at-least-once*: se reintenta con el mismo identificador de evento y Alertas deduplica.

El despliegue no utiliza workers ni un planificador permanente. El despacho de la outbox y el procesamiento de la cola de Alertas se disparan después de responder los pedidos que generan eventos y mediante tareas periódicas por cron HTTP externo (por ejemplo, el despacho de la outbox de Campo cada minuto). Si no hay tráfico ni cron, los eventos esperan en la outbox hasta la siguiente oportunidad.

### Vista física

En producción, los componentes se publican en cPanel, mediante dominios o subdominios independientes:

- `agronoma.site`
- `api.agronoma.site`
- `auth.agronoma.site`
- `campo.agronoma.site`
- `silos.agronoma.site`
- `mercado.agronoma.site`
- `alertas.agronoma.site`

Los servicios de dominio mantienen persistencia separada y el Gateway no posee base de datos propia.

Fuera de esos subdominios, el sistema depende de componentes externos que pueden fallar de manera independiente:

- RabbitMQ (CloudAMQP) como transporte de eventos;
- un transporte de correo SMTP;
- proveedores de clima (Open-Meteo) e información económica (granos.ar y DolarAPI);
- un servicio de cron HTTP que dispara las tareas periódicas.

El despliegue no incluye replicación ni alta disponibilidad.

## Modelo de cuenta

La **cuenta** es la principal unidad de organización y aislamiento de Agrónoma.

Cada contratación crea:

- una cuenta;
- un plan;
- un único administrador inicial.

La jerarquía principal es:

**Cuenta → establecimientos → lotes → dispositivos**

Las personas se relacionan con ella de la siguiente forma:

**Cuenta → administrador / empleados → estancia (establecimiento)**

Además:

- una cuenta puede tener múltiples establecimientos;
- el administrador opera sobre los recursos de su cuenta;
- el administrador es único por cuenta y no es un empleado;
- los empleados pertenecen a la misma cuenta y quedan asociados a una única estancia (establecimiento) mediante un código de registro de un solo uso, con vencimiento y revocable;
- un establecimiento puede tener múltiples lotes;
- un lote puede tener múltiples dispositivos.

Auth conserva la identidad del usuario y Campo mantiene la información funcional de la cuenta y su estructura productiva.

Las relaciones entre ambos servicios se mantienen mediante identificadores lógicos y APIs internas, no mediante claves foráneas entre sus bases.

## Escenarios principales

### Recepción de una lectura de sensor

1. Un dispositivo envía una lectura con su token de dispositivo, que solo permite crear lecturas.
2. La solicitud ingresa mediante el Gateway, que valida el token con Auth, comprueba ese permiso y la reenvía a Campo.
3. Campo identifica el dispositivo y, a partir de él, el lote, la estancia y la cuenta. Rechaza las lecturas de sensores inactivos, de estancias dadas de baja o de cuentas no activas.
4. La secuencia, única por dispositivo, permite detectar duplicados (se responde sin repetir el efecto) y mantener el orden: solo la lectura más reciente actualiza el estado del lote.
5. Campo registra el evento de lectura recibida en su outbox, dentro de la misma transacción que la lectura.
6. Después de responder, Campo intenta entregar el evento: primero por RabbitMQ y, si falla, por HTTP. Si ambos canales fallan, el evento queda pendiente y se reintenta más tarde (el cron HTTP de Campo dispara el despacho cada minuto).
7. Alertas encola el evento, descarta duplicados y eventos fuera de orden, y evalúa sus reglas.

La recepción de la lectura y el procesamiento de la alerta quedan separados.

### Dos salidas simultáneas de un silo

Dos solicitudes pueden intentar retirar stock del mismo silo al mismo tiempo.

Silos protege la operación mediante una transacción y bloqueo del registro antes de calcular y validar el stock.

De esta forma, las operaciones que compiten por el mismo silo se procesan una a una: la segunda calcula con el stock ya reducido y no puede retirar, junto con la primera, más cantidad de la disponible.

Además, cada movimiento lleva una clave de idempotencia, de modo que un reintento del mismo pedido no se registra dos veces.

### Contratación de una cuenta

1. Se solicita una contratación indicando el plan y los datos del administrador.
2. Auth crea al administrador, con primer ingreso pendiente y una contraseña temporal almacenada mediante hash, dentro de una transacción local.
3. Auth solicita a Campo la creación de la cuenta, y Campo valida el plan.
4. Campo crea la cuenta con el plan correspondiente.
5. Auth vincula al administrador con el identificador de la cuenta y confirma su transacción.
6. Recién entonces se envía la contraseña temporal mediante Laravel Mail, lo que requiere un transporte de correo real. Si el envío falla, la contratación se anula (se elimina el usuario y se compensa la cuenta en Campo) y se responde que el servicio no está disponible.
7. Si la coordinación falla antes de completarse, se aplican operaciones de rollback y compensación para evitar dejar recursos huérfanos. Las compensaciones son de mejor esfuerzo.
8. El administrador inicia sesión con la contraseña temporal y debe completar el primer ingreso con una contraseña nueva.

### Objetivo de precio

1. Mercado obtiene una cotización, ya sea de un proveedor externo o del webhook firmado, y la almacena.
2. Mercado registra en su outbox el evento de cotización actualizada, que es global: no lleva cuenta ni establecimiento.
3. El evento se entrega a Alertas por RabbitMQ o, como respaldo, por HTTP.
4. Alertas, como el evento no pertenece a una cuenta, recorre los objetivos de precio activos de ese cultivo. No los evalúa si el dato está desactualizado.
5. Por cada cuenta cuyo objetivo se cumple, genera una alerta informativa, con un enfriamiento de 24 horas, que solo ve el administrador.
6. La nueva alerta queda disponible mediante la API, el feed SSE y, si está habilitado, el correo.

## Decisiones arquitectónicas principales

### API Gateway como punto de entrada

El frontend se comunica con una única API.

El Gateway concentra las responsabilidades comunes de acceso y oculta al cliente la distribución interna de los servicios.

Las reglas de negocio continúan implementadas en cada dominio.

### Datos separados por dominio

Cada servicio administra únicamente sus propios datos.

No se realizan JOIN entre las bases de servicios diferentes ni un servicio utiliza directamente las credenciales de base de otro.

Cuando es necesario relacionar información se utilizan identificadores lógicos y contratos explícitos.

### Comunicación síncrona cuando es necesaria

Las APIs internas se utilizan cuando una operación necesita confirmar información perteneciente a otro dominio antes de continuar.

Por ejemplo, el Gateway valida los tokens con Auth y pide el contexto a Campo, Mercado consulta Silos para calcular el índice de oportunidad de venta y Silos consulta Campo para validar un establecimiento.

Esta dependencia tiene un costo: si el servicio consultado no responde, la operación falla de forma controlada (por ejemplo, con un error de servicio no disponible) y no se continúa sin la confirmación.

### Eventos para procesamiento desacoplado

Los hechos que pueden procesarse posteriormente se comunican mediante eventos.

Esto permite que Campo, Silos y Mercado produzcan información sin incorporar directamente las reglas responsables de generar alertas.

Cada productor persiste el evento en una outbox (`eventos_salida`) dentro de la misma transacción del cambio de negocio y lo entrega a Alertas mediante RabbitMQ o, como respaldo, mediante HTTP. Alertas descarta duplicados y eventos fuera de orden.

La entrega no es perfecta: sin workers permanentes depende del tráfico y de los cron HTTP, y los eventos que agotan sus reintentos se recuperan de forma manual.

### Integraciones externas aisladas

Las dependencias de terceros permanecen dentro del dominio que las utiliza.

Campo concentra el acceso a la información meteorológica y Mercado las fuentes de información económica.

Esto evita distribuir el contrato específico de un proveedor por diferentes partes del sistema.

### Consistencia y concurrencia

Las operaciones que atraviesan distintas bases utilizan transacciones locales y compensaciones cuando corresponde.

Las operaciones concurrentes dentro de un mismo dominio utilizan mecanismos de base de datos para proteger el estado compartido: transacciones, bloqueo de filas y restricciones de unicidad. Las operaciones que pueden repetirse se protegen con idempotencia.

De esta forma, la arquitectura mantiene separados los servicios sin dejar de contemplar los problemas de consistencia derivados de esa separación.
