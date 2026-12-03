# Alcance funcional — Agente de ventas: vender hablando o escribiendo

> **Estado (2026-12-03):** **la entrega 1 (modo simulado) está en staging y certificada.** Funciona
> de punta a punta con un simulador en lugar del modelo y del servicio de voz; falta conectar los
> servicios reales (entregas 2 y 3). El dueño la probó en staging y confirmó D11–D14 el mismo día.
> En producción no existe todavía. Recoge lo que el dueño definió
> el 2026-11-07 y el 2026-12-01. Lo que está marcado «propuesto» lo propone este documento y espera su
> visto bueno; lo marcado «decidido» ya lo dijo él.
>
> Documento hermano: `docs/Tecnico/agente-de-ventas.md`. El punto de partida fue
> `docs/Contexto Agente IA ejecutor para OSPOS (handoff a Claude Code).md`.

---

## 1. La idea, en una frase

El vendedor, parado en la pantalla de Ventas, **dice o escribe lo que va a vender** —«dos
hamburguesas clásicas y una limonada de coco»— y el sistema arma el pedido, se lo muestra y, **solo
cuando él lo aprueba**, lo carga en la cuenta. Vender tocando la pantalla sigue igual que hoy: el
agente es un camino más, no un reemplazo.

No es un asistente que explica cómo usar el sistema. No responde «¿cómo hago una devolución?». Hace
la operación.

## 2. Qué pasa hoy

Para vender, el cajero busca cada producto en el buscador, lo elige, y corrige la cantidad en la
línea. Con el local lleno, un pedido de seis productos son seis búsquedas y varias correcciones de
cantidad, con las manos ocupadas y la fila esperando.

## 3. Cómo funciona

### 3.1 Dónde está

En la pantalla de Ventas, encima del buscador de productos, aparece un panel «Agente» con una caja
para escribir y un botón de micrófono. Usa el mismo estilo del resto de la pantalla. Solo lo ve
quien tiene el permiso (§3.9) y solo en los negocios que lo tienen encendido.

*(Decidido 2026-12-03, D13: un panel dentro de la pantalla en vez de una ventana flotante. El pedido propuesto es
una tabla y necesita el ancho; y este sistema mantiene una sola línea visual.)*

### 3.2 Hablar

El vendedor **mantiene presionado** el botón del micrófono (o la tecla F9), dice el pedido y suelta.
Mientras lo mantiene, un indicador muestra que el micrófono está oyendo. Al soltar, el sistema
escribe en pantalla **lo que entendió**, para que el vendedor lo vea antes de cualquier otra cosa.

*(Decidido 2026-12-03, D11: «mantener presionado para hablar», y no un micrófono siempre abierto. En un restaurante
hay ruido y clientes hablando; el micrófono solo debe oír cuando el vendedor quiere, y la voz de los
clientes no tiene por qué salir del local.)*

El micrófono es uno **genérico de PC, por USB**. Esos micrófonos no necesitan instalar nada: el
computador los reconoce solos. La primera vez, el navegador pregunta si la página puede usar el
micrófono; se acepta una vez y queda guardado.

### 3.3 Escribir

Lo mismo, tecleando en la caja y oprimiendo Enter. Sirve cuando hay demasiado ruido, cuando el
micrófono falla, o por gusto. Voz y texto llegan al mismo sitio y se pueden mezclar en un mismo
pedido.

### 3.4 Cómo identifica los productos

El agente conoce la carta del negocio: nombres, categorías, precios y códigos. Con eso busca cada
cosa que el vendedor dijo:

| Lo que encuentra | Lo que hace |
|---|---|
| **Un solo producto** que corresponde | Lo pone en el pedido propuesto. |
| **Varios** que podrían ser («hamburguesa» y hay clásica, doble y de pollo) | **No escoge.** Muestra las opciones y el vendedor elige con un clic o diciendo cuál. |
| **Ninguno** | Lo dice («no encontré "pizza hawaiana"») y sigue con el resto del pedido. |
| Una referencia que no se puede saber («dos de lo de siempre») | Pregunta. Nunca supone. |

Entiende la forma en que se habla en el mostrador: «una coca» por «Coca-Cola 400 ml» si es la única
que hay, cantidades dichas en palabras, «media libra», «un par». Y tolera lo que el reconocimiento
de voz oye mal: si escuchó «jamburguesa clásica» y en la carta hay «Hamburguesa clásica», la
propone. Como todo pasa por la aprobación del vendedor, una interpretación equivocada se ve antes de
que llegue a la cuenta.

Si no se dice cantidad, es **una**. Si el producto se vende por peso y no se dijo cuánto, pregunta
el peso.

### 3.5 El pedido propuesto: el punto de control

Con lo que entendió, el agente muestra el **pedido propuesto** y **se detiene**:

```
 Pedido propuesto — cuenta: Mesa 4
 ┌────────────────────────────┬──────┬──────────┬───────────┐
 │ Producto                   │ Cant │ Precio   │ Subtotal  │
 ├────────────────────────────┼──────┼──────────┼───────────┤
 │ Hamburguesa clásica        │  2   │  24.000  │   48.000  │
 │ Limonada de coco           │  1   │   9.500  │    9.500  │
 │   ⚠ quedan 0 en inventario │      │          │           │
 └────────────────────────────┴──────┴──────────┴───────────┘
 ¿Cuál «papas»?   [Papas a la francesa]  [Papas en casco]  [Omitir]

 Total del pedido: 57.500          [ Aprobar ]  [ Cancelar ]
```

En ese momento **no se ha vendido ni cargado nada**. El vendedor puede:

- **Aprobar.** El pedido entra a la cuenta (§3.6).
- **Modificar.** Diciendo o escribiendo («que sean tres hamburguesas», «quita la limonada», «agrega
  un agua»), o directamente en la tabla: cambiar la cantidad o quitar una línea. El agente ajusta y
  vuelve a mostrar el pedido.
- **Cancelar.** No pasa nada. La cuenta queda como estaba.

Mientras haya una pregunta sin responder («¿cuál papas?»), el botón Aprobar está apagado: se
responde o se omite ese producto.

**La regla que no se negocia: solo el vendedor aprueba.** El agente arma, pregunta y corrige, pero
no tiene forma de aprobar por su cuenta. Es como una transacción lista en memoria: el «guardar» lo
da una persona.

*(Decidido 2026-12-03, D12: aprobar con el botón, o diciendo únicamente la palabra «aprobar» —o «confirmar»— con
el micrófono presionado. Una frase más larga que contenga esa palabra no aprueba: se toma como una
instrucción más. Igual con «cancelar». **Enter no aprueba:** el lector de códigos de barras pulsa
Enter después de cada lectura, y un pedido se cargaría sin que nadie lo mirara.)*

El total que muestra el punto de control es **exactamente** lo que el pedido le suma a la cuenta,
con impuestos y combos calculados como los calcula la caja.

### 3.6 Qué hace «Aprobar»

**En el piloto (decidido):** los productos del pedido entran a la **cuenta que está abierta en
pantalla** —la mesa, o la venta de mostrador—, exactamente como si el cajero los hubiera buscado
uno por uno: mismos precios, mismo descuento del cliente si hay uno, mismos combos con sus
ingredientes, mismo autoguardado de la mesa. Después **el cajero cobra como siempre.**

Se carga **exactamente lo que el vendedor tenía en pantalla**. Si entre que lo miró y que pulsó
«Aprobar» el pedido cambió (por ejemplo, una frase que tardó en procesarse agregó algo), no se carga
nada y el panel dice «El pedido cambió mientras lo revisaba: mírelo de nuevo antes de aprobar». Y un
pedido no puede entrar dos veces a la cuenta, ni recargando la página ni pulsando dos veces.

Los productos que se venden por unidad solo aceptan cantidades enteras («una hamburguesa y media»
se rechaza); los que se venden por peso aceptan decimales con coma o con punto.

**La meta (decidido):** que el agente llegue hasta el cobro. El vendedor diría «paga en efectivo con
cincuenta mil», el agente mostraría un segundo punto de control —total, medio de pago, cambio— y
con esa segunda aprobación cerraría la venta e imprimiría el recibo. Queda **fuera del piloto** y
diseñado como una ampliación de lo mismo, no como algo aparte (§5).

### 3.7 El inventario solo avisa

Si un producto del pedido no tiene existencias, el agente lo **avisa** en la línea y lo deja
agregar. Es lo que hace la caja hoy: avisa y no bloquea (decidido).

### 3.8 Cuando el pedido no corresponde a la cuenta

El pedido propuesto pertenece a la cuenta que estaba abierta cuando se empezó. Si el vendedor cambia
de mesa antes de aprobar, el pedido no se va detrás de él ni cae en la otra mesa: el panel avisa
«tienes un pedido sin aprobar para Mesa 4» y deja volver a esa mesa o cancelarlo.

Si entre proponer y aprobar alguien cambió un precio en la carta, el agente no carga el pedido con
el precio viejo ni con uno que el vendedor no vio: lo vuelve a mostrar con el precio nuevo y pide
aprobar otra vez.

Un pedido propuesto que nadie toca en 30 minutos se descarta solo.

### 3.9 Quién lo puede usar

- **Micronuba decide qué negocios pueden usarlo** (2026-12-02): el servicio de inteligencia
  artificial se paga con una sola cuenta para todos, y un negocio que lo encendiera por su cuenta
  gastaría por todos. Al salir a producción, solo Casaletto. Agregar un negocio es un cambio de
  configuración del servidor, sin programar nada.
- Dentro de eso, el **negocio** lo enciende con un interruptor en su Configuración (pestaña «Agente
  de ventas»). Apagado, la pantalla de Ventas es idéntica a la de hoy.
- El **empleado** necesita un permiso nuevo, «Agente de ventas», que se da desde Empleados, además
  del permiso de Ventas que ya tiene. Sin él no ve el panel.
- El agente actúa **como ese empleado**: no puede hacer nada que él no pueda. En el piloto no cambia
  precios ni da descuentos, tenga o no el empleado esos permisos.
- **Nace apagado en todos los negocios** y el permiso no se le da a nadie automáticamente: lo
  enciende y lo asigna el administrador a mano.
- Valores con que llega, que se pueden ajustar en esa pestaña: un **tope de 300 mensajes al día por
  negocio** (Micronuba fija el máximo; al llegar, el panel lo dice y la caja sigue igual), **una
  cantidad de más de 20 unidades** se resalta para que el vendedor la mire dos veces, y los mensajes
  se guardan **90 días** (ver §3.10).
- Cada vendedor puede enviar un mensaje a la vez y hasta 20 por minuto: evita gastos por un botón
  atascado o un uso indebido.

### 3.10 Lo que queda registrado

De cada pedido armado con el agente queda guardado: quién lo hizo, cuándo, en qué cuenta, qué dijo o
escribió (el texto; **el audio no se guarda**), qué propuso el agente, qué se aprobó, quién lo
aprobó y cómo (botón o voz), y a qué venta terminó perteneciendo. También los pedidos cancelados.
Con eso se puede responder «¿esta línea la digitó el cajero o la puso el agente, y quién la
aprobó?».

**Lo dicho o escrito se guarda 90 días** (ajustable) y después se borra solo. Conviene saber que es
texto libre: si el vendedor dicta «domicilio para Carlos, celular 300…», ese dato queda guardado ese
tiempo y viaja al servicio de inteligencia artificial para interpretarlo. Lo recomendable es dictar
solo los productos y dejar los datos del cliente en la caja, como hoy.

### 3.11 Si el agente falla

Si no hay internet, el servicio no responde o tarda demasiado, el panel dice «el agente no está
disponible; sigue por la caja» y **nada más cambia**: el buscador, el carrito y el cobro funcionan
como siempre. El agente nunca deja una venta a medias: o el pedido completo entra a la cuenta, o no
entra nada.

## 4. Lo que el piloto NO hace

- **No cobra ni cierra la venta** (es la meta, §3.6).
- **No toca lo que ya está en la cuenta.** Agrega. Para quitar o cambiar una línea que ya entró, el
  cajero usa la caja. «Modificar» se refiere al pedido propuesto, antes de aprobarlo.
- **No cambia precios, no da descuentos, no elige cliente.**
- **No hace devoluciones, cotizaciones, facturas ni entregas de preventa.** En esos modos el panel
  se muestra apagado.
- **No lee la báscula.** Un producto por peso se dicta con su peso.
- **No responde preguntas sobre el sistema ni sobre el negocio.**
- **No habla.** Muestra en pantalla; no hay voz de respuesta.

## 5. Decisiones

| # | Decisión | Estado |
|---|---|---|
| D1 | El agente ejecuta; no es un asistente de ayuda. | Decidido 2026-11-07 |
| D2 | Punto de control obligatorio: nada entra a la cuenta sin aprobación explícita del vendedor. | Decidido 2026-11-07 |
| D3 | El piloto sale con **texto y voz a la vez**. La voz no es una segunda fase. | Decidido 2026-12-01 |
| D4 | Micrófono genérico de PC por USB, sin instalar controladores. | Decidido 2026-12-01 |
| D5 | Un producto encontrado se propone; varios, elige el vendedor; el agente conoce la carta. | Decidido 2026-12-01 |
| D6 | En el piloto, aprobar carga la cuenta y el cajero cobra. La meta es que el agente llegue al cobro. | Decidido 2026-12-01 |
| D7 | El inventario solo avisa, como la caja hoy. | Decidido 2026-12-01 |
| D8 | El piloto es en Casaletto. | Decidido 2026-12-01 |
| D9 | El agente actúa con los permisos del empleado y deja rastro de quién aprobó. | Decidido 2026-11-07 |
| D10 | La caja manual siempre funciona, con o sin agente. | Decidido 2026-11-07 |
| D11 | Mantener presionado para hablar; el micrófono no queda abierto. | Decidido 2026-12-03 |
| D12 | Se puede aprobar por voz, solo con la palabra exacta. | Decidido 2026-12-03 |
| D13 | Panel dentro de la pantalla de Ventas, no ventana flotante. | Decidido 2026-12-03 |
| D14 | El audio no se guarda; el texto de lo dicho, sí. | Decidido 2026-12-03 |
| D15 | El agente usa el modelo más económico de Claude (Haiku 5.5): alrededor de USD 1 al mes al ritmo del piloto. Si en la prueba no entiende bien la carta, se sube al siguiente. | Decidido 2026-12-01 |

## 6. Lo que el dueño tiene que decidir

1. **Quién paga y quién enciende.** Cada pedido dictado le cuesta a Micronuba (el servicio de
   inteligencia artificial y el de voz a texto cobran por uso; órdenes de magnitud en el documento
   técnico §11). *Propuesto y ya construido así (2026-12-02):* Micronuba decide qué negocios pueden
   usarlo y el máximo diario; cada negocio lo enciende dentro de eso (§3.9). Falta que el dueño lo
   confirme.

   Acordado con infraestructura el 2026-12-02: una clave del servicio para staging y otra para
   producción (se puede anular una sin tocar la otra), y en la consola de Anthropic un espacio de
   trabajo propio con **tope de gasto mensual y aviso de consumo**, que es la vigilancia del costo
   durante el piloto.
2. **Con qué proveedor de voz a texto.** Hay varios buenos y baratos; cuál entiende mejor los
   nombres de la carta de Casaletto, con el ruido del local, **solo se sabe probando**. Antes de
   salir al piloto se hace una prueba corta con frases grabadas en el local (§7, Entrega 3), pasando
   las mismas grabaciones por tres proveedores (Deepgram, ElevenLabs y AssemblyAI). Los tres regalan
   saldo para probar, y con cualquiera la voz cuesta alrededor de USD 1 al mes: gana el que mejor
   entienda, no el más barato.
3. **Aprobar por voz (D12).** Es cómodo; el riesgo es una aprobación que el vendedor no quiso dar.
   En el piloto lo aprobado solo entra a la cuenta y todavía se cobra a mano, así que el daño
   posible es pequeño. Cuando el agente cobre, conviene volver a pensarlo.
4. **Avisar al personal.** La voz de un empleado es un dato personal. El audio no se guarda, pero sí
   sale del local hacia el proveedor para convertirse en texto. Conviene que los empleados lo sepan.
5. **Cuánto tiempo se guardan los mensajes.** Propuesto: 90 días (§3.10). Ajustable por negocio.
6. **Desde qué equipo se crean y se escriben las claves.** La regla vigente de infraestructura desde
   el incidente de noviembre es no crear ni manejar secretos nuevos desde el computador de
   administración. Propone crear las claves desde otro equipo o el celular y escribirlas en el
   servidor desde la terminal web del proveedor del servidor. Pendiente de decisión del dueño.

## 7. Alcance, en entregas

| Entrega | Qué trae | Qué ve el negocio |
|---|---|---|
| **1. El agente, completo, en modo simulado** | Panel, pedido propuesto, aprobar / modificar / cancelar, carga a la cuenta, registro, micrófono y mantener para hablar. Todavía sin los servicios de pago: el agente «entiende» con un simulador. | El dueño lo prueba en staging y confirma cómo se ve y cómo se usa. No hace falta abrir ninguna cuenta. |
| **2. El modelo real** | Se conecta Claude (Haiku 5.5) y se mide con frases reales sobre la carta de Casaletto. | Se prueba en staging, por texto. Hace falta la cuenta de Anthropic. |
| **3. La voz real** | Grabar unas 40 frases en Casaletto con el micrófono que se va a usar; pasarlas por tres proveedores; conectar el que mejor entienda. | **El piloto empieza aquí**, con texto y voz juntos (D3), en Casaletto. |
| **4. El cobro** (la meta, D6) | El agente recibe el pago, muestra el segundo punto de control y cierra la venta. | Se define con lo que enseñe el piloto. |

El piloto se mide con tres números: cuántos pedidos dictados se aprueban sin corregir, cuánto tarda
el agente en responder, y cuántas veces el cajero abandona el agente y termina por la caja.

**Estado y fechas (al 2026-12-03).** La construcción empezó el 2026-12-02, con agentes de
inteligencia artificial trabajando en paralelo sobre un diseño común. La entrega 1 llegó a staging
el 2026-12-02 y se certificó con el navegador el 2026-12-03, cuatro días antes de lo estimado. En
producción no hay nada todavía.

**Lo que se comprobó en staging el 2026-12-03** (negocio Casaletto, con un empleado de prueba):

- Escribir un pedido con productos que se parecen («2 sandwich casaletto y 1 jugo de mora») trae la
  pregunta «¿cuál de estos?» para cada uno; al elegir, el total del pedido es el correcto ($63.800).
- «Aprobar» carga a la cuenta los combos con su receta y el mismo total que mostraba el panel. Los
  avisos de inventario salen igual que cuando se vende a mano.
- Recargar la página después de aprobar no carga el pedido dos veces.
- Si el pedido cambia entre que se mira y se aprueba (otra pestaña, otro clic), no se carga: avisa
  «El pedido cambió mientras lo revisaba» y deja revisarlo de nuevo.
- Un pedido sin aprobar sigue ahí pasados más de 5 minutos.
- Mientras el agente piensa, la caja sigue respondiendo: el buscador de productos contestó en
  0,2 segundos con el agente ocupado. Una respuesta de 20 segundos llega completa.
- El lector de código de barras no aprueba el pedido sin querer, y Esc dentro del panel no cancela
  la venta.
- Hablar (mantener F9) graba, envía el audio y arma el pedido. Si el navegador no da permiso al
  micrófono, lo dice y deja escribir.
- Cancelar borra el pedido propuesto y no toca la cuenta.
- Con el agente apagado, la pantalla de Ventas queda exactamente como antes.
- Se cobró una venta con líneas cargadas por el agente sin ningún problema.

**La prueba del dueño (2026-12-03).** El dueño probó el panel en staging con su propia mano: escribió
un pedido, el agente lo encontró en la carta, y lo aprobó **diciendo «aprobar»** con F9 presionada;
el pedido entró a la cuenta. Para esa prueba el simulador de voz devolvía siempre «aprobar». Quedó
claro qué es real y qué es simulado en esta entrega: el micrófono **sí graba** y envía el audio; lo
que todavía no existe es quien lo convierta en texto (entrega 3), ni la inteligencia que entiende
frases libres (entrega 2): hoy el texto se empareja palabra por palabra con los nombres de la carta.
Con eso confirmó D11–D14.

| Entrega | Fecha estimada | Qué hace falta del dueño |
|---|---|---|
| 1. Modo simulado, en staging | **hecha (2026-12-03)** | Hecho: el dueño la probó el 2026-12-03 y confirmó D11–D14 |
| 2. Modelo real | 8 o 9 de diciembre | La clave de Anthropic (recarga mínima USD 5) |
| 3. Voz real y salida al piloto | prueba el 10; piloto entre el 14 y el 17 de diciembre | Las 40 frases grabadas, las cuentas de voz, la certificación en staging y autorizar la noche del despliegue |

El agente sale a producción apagado; encenderlo en Casaletto, en plena temporada de diciembre, lo
decide el dueño.
