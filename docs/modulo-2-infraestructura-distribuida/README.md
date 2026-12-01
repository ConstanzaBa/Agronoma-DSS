# Módulo 2 - Infraestructura Distribuida

## Introducción

Agrónoma es un Sistema de Soporte a la Toma de Decisiones (DSS) para productores agropecuarios cuya infraestructura está organizada de forma distribuida.

El sistema separa sus responsabilidades en servicios independientes que se comunican mediante la red. El frontend actúa como cliente, mientras que el backend está compuesto por un API Gateway y servicios especializados en autenticación, campo, almacenamiento, mercado y alertas.

Esta distribución permite mantener separados los distintos dominios del sistema y establecer contratos explícitos para la comunicación entre ellos.

## Arquitectura distribuida

Agrónoma utiliza una arquitectura distribuida basada principalmente en el modelo cliente-servidor.

El frontend React funciona como cliente y utiliza una única dirección de acceso al backend.

Las solicitudes ingresan a través del servicio `api`, que actúa como API Gateway y dirige cada operación al servicio correspondiente.

Los principales componentes son:

| Componente | Responsabilidad                                                                       |
| ---------- | ------------------------------------------------------------------------------------- |
| Frontend   | Interfaz utilizada por el productor                                                   |
| `api`      | API Gateway y punto de entrada al backend                                             |
| `auth`     | Identidad, usuarios, dispositivos y autenticación                                     |
| `campo`    | Cuentas, planes, establecimientos, empleados, lotes, dispositivos, telemetría y clima |
| `silos`    | Almacenamiento, mediciones, movimientos y stock                                       |
| `mercado`  | Cotizaciones, divisas, insumos, márgenes e índice de oportunidad de venta             |
| `alertas`  | Eventos, reglas, alertas, objetivos de precio y notificaciones                        |

Los servicios se comunican mediante interfaces de red, no comparten memoria entre sí y pueden fallar de manera independiente.

### Modelos de infraestructura en Agrónoma

| Concepto del módulo | Estado en Agrónoma | Aplicación concreta |
| --- | --- | --- |
| Procesamiento distribuido | Aplica | Servicios autónomos por subdominio, sin memoria compartida, que se comunican por HTTP y mensajería. |
| Cliente-servidor | Aplica | Frontend → Gateway, Gateway → servicios y servicio → servicio (por ejemplo, Mercado → Silos). |
| Microservicios | Aplica | Cada servicio expone una API de red y mantiene su propia base de datos. Se despliegan por separado (un subdominio por servicio), pero no se escalan de forma independiente ni dinámica. |
| Procesamiento centralizado | Aplica en parte | No hay un servidor único, pero el Gateway concentra el acceso y Auth y Campo son dependencias duras de otros servicios. |
| Procesamiento paralelo | No aplica | No se utiliza cómputo intensivo sobre memoria compartida. |
| Peer-to-peer | No aplica | Todos los nodos tienen un rol definido en una jerarquía cliente-servidor. |
| Alta disponibilidad | No implementada | No hay replicación ni redundancia de instancias (ver [Distribución y disponibilidad](#distribución-y-disponibilidad)). |

## Distribución por dominio

La división de Agrónoma responde a las distintas responsabilidades del negocio.

Cada servicio controla su propia lógica y, cuando corresponde, su propia persistencia.

### Auth

Centraliza la identidad de personas y dispositivos.

Gestiona usuarios, contraseñas (incluyendo su cambio y su recuperación), login, tokens de acceso, tokens de dispositivos, primer ingreso y perfil. También valida los tokens a pedido de los demás servicios.

También coordina con Campo los procesos que necesitan crear una cuenta o incorporar un empleado.

Los administradores se crean mediante el proceso de contratación. Los empleados se registran mediante un código de estancia generado previamente en Campo (de un solo uso, con vencimiento y revocable).

### Campo

Concentra la información productiva y la estructura principal de las cuentas.

Gestiona:

- cuentas y planes;
- establecimientos rurales;
- empleados;
- lotes;
- cultivos;
- dispositivos;
- lecturas de sensores;
- registros de lluvia;
- clima.

También es responsable de resolver el contexto funcional de los usuarios y relacionarlos con su cuenta, rol y establecimiento.

### Silos

Gestiona el almacenamiento de granos.

Mantiene:

- silos y silobolsas;
- capacidad;
- cultivo almacenado;
- humedad;
- temperatura;
- movimientos de entrada y salida;
- stock.

Los recursos se aíslan según el contexto de cuenta y establecimiento, que Silos recibe ya resuelto desde el Gateway.

Cuando necesita comprobar la pertenencia de un establecimiento o la existencia de un cultivo, consulta a Campo mediante una operación interna.

### Mercado

Concentra las funciones económicas y de soporte a decisiones comerciales.

Gestiona:

- cotizaciones;
- divisas;
- precios de insumos;
- supuestos de margen;
- cálculo de margen;
- índice de oportunidad de venta;
- historial del índice.

Para calcular el índice de oportunidad de venta solicita a Silos la información necesaria del almacenamiento mediante su API interna, y consulta a Campo el catálogo de cultivos.

También concentra las integraciones con proveedores externos de información económica.

### Alertas

Procesa eventos producidos por otros servicios y aplica las reglas configuradas.

Gestiona:

- reglas;
- alertas;
- estados de atención y resolución;
- objetivos de precio;
- eventos procesados;
- notificaciones.

Las alertas se relacionan con la cuenta y, cuando corresponde, con establecimientos, lotes o silos.

Para enviar un correo, Alertas consulta a Auth la dirección del destinatario.

### API Gateway

Centraliza el acceso externo y oculta al frontend la ubicación de los servicios internos.

El Gateway conoce las direcciones configuradas de los servicios y decide a qué destino debe enviar cada solicitud.

Las reglas de negocio continúan implementadas dentro del dominio correspondiente.

## Modelo cliente-servidor

Desde el punto de vista del usuario, Agrónoma mantiene una relación cliente-servidor sencilla:

```text
Frontend React
      |
      | HTTP/HTTPS
      v
API Gateway
      |
      +--> Auth
      +--> Campo
      +--> Silos
      +--> Mercado
      +--> Alertas
```

El frontend realiza las solicitudes al Gateway y no necesita conocer dónde está desplegado cada servicio interno.

El mismo modelo aparece entre servicios.

Por ejemplo, Mercado actúa como cliente de Silos cuando solicita los datos necesarios para calcular un índice, mientras que Silos actúa como servidor de esa operación.

Por tanto, cliente y servidor representan el rol que cada componente cumple dentro de una interacción determinada.

## Independencia de datos

Los servicios que necesitan persistencia mantienen bases de datos independientes.

Un servicio no realiza JOIN sobre las tablas de otro dominio ni utiliza directamente sus credenciales de base de datos.

Las relaciones que atraviesan servicios se representan mediante identificadores lógicos, entre ellos:

- `usuario_id`;
- `cuenta_id`;
- `establecimiento_id`;
- `lote_id`;
- `silo_id`.

Cuando un servicio necesita información perteneciente a otro dominio, utiliza una API interna protegida o el mecanismo de comunicación correspondiente.

Por ejemplo:

- Auth conserva la referencia de la cuenta creada por Campo.
- Silos mantiene referencias lógicas a cuenta y establecimiento.
- Mercado referencia los silos necesarios para su historial de índices.
- Alertas conserva referencias a usuarios, establecimientos, lotes o silos sin acceder a las bases de esos dominios.

Esta separación mantiene la propiedad de los datos dentro del servicio responsable.

## Comunicación entre nodos

Los componentes se coordinan mediante diferentes mecanismos según la operación.

### REST

Se utiliza cuando el emisor necesita una respuesta para poder continuar.

Entre los principales casos se encuentran:

- frontend → Gateway;
- Gateway → servicios;
- Gateway → Auth para validar el token;
- Gateway → Campo para resolver el contexto (solo en las rutas de Silos, Mercado y Alertas y en el resumen agregado);
- Auth → Campo durante la contratación;
- Auth ↔ Campo durante el registro de empleados;
- Campo → Auth para emitir y revocar tokens de dispositivo y para desactivar usuarios;
- Silos → Campo para validar establecimientos y cultivos;
- Mercado → Silos para obtener información del silo;
- Mercado → Campo para consultar el catálogo de cultivos;
- Alertas → Auth para obtener el destinatario de un correo.

### Eventos

Campo, Silos y Mercado generan eventos que posteriormente procesa Alertas.

El productor comunica el hecho ocurrido y Alertas decide qué reglas aplicar.

Cada productor guarda el evento en una outbox (`eventos_salida`) de su propia base y lo entrega, después de responder, por RabbitMQ (CloudAMQP) o, como respaldo, por HTTP interno hacia Alertas. Si ambos canales fallan, el evento queda pendiente y se reintenta con espera creciente.

Alertas no mantiene un consumidor permanente: lee los mensajes de RabbitMQ en pasadas acotadas y los procesa mediante una cola interna de Laravel.

### Server-Sent Events

Alertas dispone de un feed SSE para comunicar nuevas alertas al frontend, que se consume mediante el Gateway.

Cada conexión tiene una duración acotada y el cliente reconecta. El feed es una notificación y no un registro: informa alertas nuevas y escaladas, pero no cambios de estado.

Por eso el frontend complementa SSE con consultas REST periódicas, que son la fuente de verdad y también el respaldo cuando el flujo no está disponible.

### Webhooks

Mercado puede recibir información iniciada por un proveedor externo mediante un webhook que no pasa por el Gateway y se protege con firma HMAC, ventana temporal, límite de solicitudes y deduplicación.

### Tareas periódicas

Como el despliegue no utiliza workers ni un planificador permanente, las tareas periódicas se disparan mediante cron HTTP externo contra rutas internas de cada servicio, protegidas con un secreto compartido. Un ejemplo es el despacho de la outbox de Campo cada minuto.

Estas llamadas se dirigen directamente a los servicios, porque el Gateway no expone las rutas internas.

De esta forma, Agrónoma utiliza distintos mecanismos de comunicación según las necesidades de cada flujo.

## Coordinación entre Auth y Campo

La creación de una cuenta necesita coordinar dos servicios con persistencia independiente.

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

Campo devuelve el identificador de la nueva cuenta y Auth lo asocia al administrador.

Como no existe una única transacción SQL que abarque ambas bases, cada servicio utiliza sus propias transacciones y el flujo incorpora operaciones de compensación cuando es necesario recuperar una ejecución incompleta. Por ejemplo, si el correo de bienvenida falla después de crear la cuenta, la contratación se anula y se compensa en Campo.

Las compensaciones son de mejor esfuerzo: un fallo múltiple puede requerir revisión manual.

## Transparencia de acceso

El usuario no necesita conocer qué servicio atiende cada operación para autenticarse, enviar solicitudes ni interpretar los errores.

El frontend utiliza una única interfaz proporcionada por el API Gateway, con un esquema uniforme de autenticación y de respuestas de error, independientemente de si la operación termina siendo atendida por Auth, Campo, Silos, Mercado o Alertas.

La transparencia es parcial: las rutas siguen el esquema `/v1/{servicio}/{ruta}`, por lo que el cliente conoce la división lógica en servicios, y el webhook de Mercado y las tareas periódicas no pasan por el Gateway.

## Transparencia de ubicación

El frontend no necesita conocer la dirección individual de los servicios.

Las URLs utilizadas por el Gateway se mantienen mediante variables de entorno del servidor.

Esto permite modificar la ubicación de un servicio sin incorporar esa dirección directamente en la lógica del frontend.

### Resumen de transparencias

| Transparencia | Estado en Agrónoma | Aplicación concreta |
| --- | --- | --- |
| Acceso | Aplica en parte | Entrada única, autenticación y errores uniformes; las rutas nombran el servicio y hay accesos fuera del Gateway. |
| Ubicación | Aplica | El frontend no conoce las URLs de los servicios; el Gateway las toma de la configuración. |
| Concurrencia | Aplica en parte | Silos serializa las operaciones sobre un silo con bloqueo y Campo bloquea cupos y registros; el cliente debe enviar claves de idempotencia y manejar conflictos (`409`). |
| Fallos | Aplica en parte | Timeouts, circuit breakers, reintentos, fallbacks y compensaciones ocultan parte de los fallos; pero el cliente puede recibir un `503` y existen dependencias duras. |
| Replicación | No aplica | No hay réplicas de servicios ni de bases de datos. |
| Migración | No aplica | No hay movimiento dinámico de recursos entre nodos; cambiar un destino requiere modificar la configuración. |
| Escalado | No aplica | No hay escalado horizontal automático. |

## Concurrencia

La distribución permite que varias operaciones se ejecuten al mismo tiempo.

Un caso importante aparece en Silos.

Dos solicitudes pueden intentar registrar salidas sobre el mismo silo de forma concurrente.

Antes de validar el stock disponible, Silos utiliza una transacción y bloqueo del registro correspondiente. Así, las operaciones que compiten por el mismo silo no calculan simultáneamente sus salidas utilizando el mismo estado inicial.

Otros servicios aplican el mismo criterio a sus recursos: Campo bloquea el cupo del plan y el registro de empleados con un código, y utiliza restricciones de unicidad para las lecturas; Mercado y Alertas se apoyan en restricciones de unicidad dentro de transacciones.

La concurrencia se resuelve dentro del servicio propietario del recurso.

## Manejo de fallos

Una comunicación de red puede fallar aunque los demás componentes sigan funcionando.

Agrónoma contempla esta situación mediante distintos mecanismos:

- timeouts en las llamadas entre servicios para limitar cuánto se espera una dependencia;
- circuit breakers en el Gateway (uno por servicio) y en Mercado (frente a Silos, Campo, proveedores, RabbitMQ y Alertas); Campo y Silos no los utilizan y responden con un error controlado cuando una dependencia no contesta;
- reintentos controlados: de las solicitudes `GET` en el Gateway (nunca tras agotar un timeout), de los eventos desde la outbox con espera creciente y de los jobs de Alertas;
- respuestas controladas ante indisponibilidad (`servicio_no_disponible`);
- fallbacks cuando existe un dato anterior que sigue siendo útil, y el canal HTTP como respaldo de RabbitMQ;
- degradación parcial en las consultas agregadas: el resumen del Gateway devuelve los bloques disponibles e informa los omitidos;
- compensaciones en determinadas operaciones distribuidas.

Por ejemplo, Campo puede conservar información climática previamente almacenada y Mercado puede mantener información económica obtenida anteriormente.

Si una operación necesita obligatoriamente una dependencia y no existe una alternativa válida, se devuelve un error en lugar de generar información ficticia. Es el caso de la creación de silos, que requiere que Campo confirme el establecimiento, o de la baja de una estancia, que requiere que Auth confirme.

## Orden de las lecturas

Los dispositivos mantienen una secuencia asociada a sus lecturas.

Campo utiliza la combinación entre identificador del dispositivo y secuencia para detectar repeticiones y determinar qué información es más reciente: solo la secuencia más nueva actualiza el estado del lote.

Este orden no depende de que los relojes físicos de los nodos estén sincronizados.

Otros mecanismos sí utilizan marcas de tiempo. Alertas ordena los eventos por entidad usando los instantes que informan los productores y descarta los anteriores al último aplicado, y rechaza eventos con un adelanto mayor a una tolerancia. El webhook de Mercado exige que el reloj del emisor esté dentro de una ventana. Agrónoma no utiliza relojes lógicos.

## Infraestructura física

En producción, los principales componentes se publican mediante dominios y subdominios independientes:

| Componente | Dominio                 |
| ---------- | ----------------------- |
| Frontend   | `agronoma.site`         |
| Gateway    | `api.agronoma.site`     |
| Auth       | `auth.agronoma.site`    |
| Campo      | `campo.agronoma.site`   |
| Silos      | `silos.agronoma.site`   |
| Mercado    | `mercado.agronoma.site` |
| Alertas    | `alertas.agronoma.site` |

Los servicios se encuentran desplegados en cPanel, adaptados al entorno disponible, sin workers ni planificador permanentes.

La existencia de subdominios diferentes no implica necesariamente que cada servicio se ejecute sobre una máquina física distinta. La arquitectura distribuida se basa en la independencia de los componentes y en su comunicación mediante red.

Las direcciones de los servicios se mantienen mediante variables de entorno, en lugar de quedar fijadas directamente en el código del frontend.

Fuera de esos subdominios, el sistema depende de componentes externos que también pueden fallar de manera independiente: RabbitMQ (CloudAMQP), un transporte de correo SMTP, los proveedores de clima y de información económica, y el servicio de cron HTTP que dispara las tareas periódicas.

## Bases de datos por dominio

Los servicios que requieren persistencia mantienen sus propias bases:

- Auth;
- Campo;
- Silos;
- Mercado;
- Alertas.

El Gateway no tiene base de datos propia; solo utiliza una caché efímera, local a su servidor.

Esta separación permite que cada dominio conserve el control de sus datos, aunque obliga a coordinar explícitamente las operaciones que necesitan información de más de un servicio.

## Distribución y disponibilidad

Agrónoma es un sistema distribuido, pero la infraestructura productiva actual no implementa alta disponibilidad completa.

Actualmente no se utilizan:

- réplicas automáticas de bases de datos;
- múltiples instancias dinámicas de cada servicio;
- balanceo propio entre réplicas;
- orquestación mediante Kubernetes.

Esto significa que todavía existen puntos únicos de fallo y que separar los servicios agrega dependencias entre ellos.

Por ejemplo:

- la indisponibilidad del Gateway afecta el acceso general al backend;
- si Auth no responde, no pueden validarse tokens nuevos, aunque los ya validados siguen aceptándose mientras dure la caché del Gateway;
- si Campo no responde, las rutas de Silos, Mercado y Alertas y el resumen agregado no pueden resolver el contexto del usuario;
- la caída de una base puede impedir el funcionamiento del dominio que depende de ella.

Sí existen mecanismos que reducen el impacto de un fallo parcial: la persistencia separada, la outbox que conserva los eventos mientras el destino no está disponible, el uso del último dato almacenado y la degradación parcial del resumen.

La arquitectura separa los componentes y sus responsabilidades, pero la redundancia deberá incorporarse de forma independiente si los requisitos futuros necesitan mayor disponibilidad.

## Ejemplo de funcionamiento distribuido

La recepción de una lectura permite observar la colaboración entre varios componentes:

1. Un dispositivo genera una lectura.
2. La solicitud ingresa mediante el Gateway.
3. El Gateway valida con Auth el token del dispositivo, comprueba que solo se use para enviar lecturas y dirige la petición a Campo.
4. Campo identifica el dispositivo y almacena la lectura.
5. La secuencia permite controlar duplicados y orden.
6. Campo actualiza el estado correspondiente cuando la lectura es la más reciente.
7. Campo registra el evento de lectura recibida en su outbox junto con la lectura, y después de responder lo entrega a Alertas (RabbitMQ o, como respaldo, HTTP). Si no puede entregarlo, lo reintenta más tarde (el cron HTTP de Campo dispara el despacho cada minuto).
8. Alertas lo procesa posteriormente, en una pasada de su cola, y evalúa sus reglas.
9. Si corresponde, se genera una alerta.
10. La información queda disponible para el usuario desde el frontend, mediante el feed SSE o las consultas REST.

El flujo atraviesa componentes independientes sin requerir memoria compartida ni una única base de datos para todo el sistema.

## Limitaciones de infraestructura

La infraestructura actual está condicionada por el entorno disponible para el proyecto.

No se utilizan actualmente mecanismos como:

- replicación activa o pasiva de las bases;
- procesamiento peer-to-peer;
- Kubernetes;
- descubrimiento dinámico mediante un registro de servicios;
- edge computing;
- serverless;
- escalado horizontal automático;
- workers ni planificador permanentes (se reemplazan por cron HTTP externo).

Estas capacidades no son necesarias para el funcionamiento actual de Agrónoma y pueden evaluarse en una evolución futura si aparecen requisitos de carga, disponibilidad o despliegue que lo justifiquen.

Como consecuencia, la entrega de eventos y el procesamiento de la cola de Alertas dependen del tráfico y de los cron: si estos se detienen, la entrega se demora, aunque los eventos se conservan.

La arquitectura actual prioriza la separación de dominios, la comunicación explícita y el tratamiento controlado de fallos dentro de las posibilidades del entorno productivo.
