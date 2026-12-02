# Agente de ventas — contratos de construcción

> **Estado (2026-12-02):** vigente mientras se construye el MVP en la rama `feat/sales_agent`.
> Fija los nombres, las firmas y los formatos que comparten los carriles que construyen en paralelo.
> El porqué de cada cosa está en `docs/Tecnico/agente-de-ventas.md`; aquí solo está el qué.
> Si un carril necesita cambiar algo de este archivo, **no lo cambia por su cuenta**: lo dice en su
> entrega y lo cambia quien integra.

## 1. Reglas para todo el que construye

- Rama propia `feat/sales_agent_<carril>` salida de `feat/sales_agent`. Nunca `develop` ni `master`.
- Cada carril toca **solo** los archivos de su lista (§8). Lo que necesite de otro carril lo usa por
  la firma que está aquí.
- No se despliega, no se aprueba ningún PR (aprobar despliega a staging) y no se declara nada
  certificado. Se entrega código, pruebas y una nota de lo que cambió para la documentación.
- **Las pruebas corren en GitHub Actions**, no en local: `git push` y luego
  `gh run list --branch <rama>`. «PHPUnit Tests» tarda unos 3 minutos y corre PHP 8.2, 8.3 y 8.4. Se
  sube por bloques coherentes, no por intento. Un fallo al bajar la imagen de MariaDB es
  infraestructura: `gh run rerun <id> --failed`.
- `php-cs-fixer` **solo sobre los archivos propios**:
  `vendor/bin/php-cs-fixer fix --config=.php-cs-fixer.no-header.php <archivos>`. Sin rutas reescribe
  unos 1.400 archivos heredados.
- Código y tablas en inglés y `snake_case`, como el archivo vecino. Comentarios con el porqué.
- Textos en `es-MX`, `es-ES` y `en`. La aplicación corre en `es-MX`: un texto solo en `es-ES` no se
  ve.
- Nada puede lanzar una excepción hacia la pantalla de Ventas: lo que la caja llama se envuelve en
  `try`/`catch (Throwable)`, se registra con `log_message('critical', …)` y responde el valor
  inofensivo. Molde: `Order_ticket_register`.
- Ninguna clave en el repositorio. Los mensajes de error que se guardan o se registran llevan la
  clave redactada.
- **Pruebas:**
  - La base de pruebas es compartida entre archivos. Quien escriba `app_config` la guarda **entera**
    en `setUp()` y la devuelve entera en `tearDown()` (molde: `ConfigWiringLockTest.php:57-88`), y
    luego `resetDataCache()`.
  - Se borran los artículos, permisos, turnos de caja y pedidos que la prueba creó.
  - No se borran tablas. Para probar «sin tablas» se usa un doble que responde `false` en
    `tables_present()` (molde: `tests/Libraries/OrderTicketRegisterTest.php:30`).
  - El empleado 1 **no** tiene `sales_agent`: la prueba inserta el permiso y lo quita al final.
  - `model(X::class, false)` cuando se necesita una instancia fresca.
  - Una migración lleva `down()` real: hay clases de prueba que devuelven el esquema a cero.

## 2. Tablas (prefijo `ospos_`, en el esquema de cada negocio)

Molde de estilo: las migraciones de comandas y `20261007020000_AddPresalesModule.php`.

### `sales_agent_orders`

| Columna | Tipo | Nota |
|---|---|---|
| `sales_agent_order_id` | INT, PK, autoincremental | |
| `employee_id` | INT | |
| `session_token_hash` | CHAR(64) | SHA-256 del testigo `sales_agent_token` de la sesión |
| `dinner_table_id` | INT NULL | La cuenta para la que se armó |
| `sale_id` | INT NULL | Se escribe al cargar (mesa real) o al cerrar la venta |
| `status` | VARCHAR(10) | `open`, `applied`, `cancelled`, `expired`, `failed` |
| `pending_questions` | TEXT NULL | JSON (§5) |
| `next_question_id` | INT, por defecto 1 | Los ids de pregunta no se reutilizan dentro de un pedido |
| `approved_via` | VARCHAR(10) NULL | `button`, `voice` |
| `created_at`, `updated_at` | DATETIME | |
| `applied_at` | DATETIME NULL | |

Índices: (`session_token_hash`, `status`), (`sale_id`).

### `sales_agent_order_lines`

| Columna | Tipo |
|---|---|
| `sales_agent_order_line_id` | INT, PK, autoincremental |
| `sales_agent_order_id` | INT, índice |
| `item_id` | INT |
| `quantity` | DECIMAL(15,3) |
| `unit_price_shown` | DECIMAL(15,2) |
| `heard` | VARCHAR(255) |
| `created_at` | DATETIME |

### `sales_agent_messages`

| Columna | Tipo |
|---|---|
| `sales_agent_message_id` | INT, PK, autoincremental |
| `sales_agent_order_id` | INT, índice |
| `seq` | INT |
| `channel` | VARCHAR(5): `text`, `voice` |
| `utterance` | TEXT |
| `model_output` | TEXT NULL |
| `rejected_ops` | TEXT NULL |
| `stt_provider` | VARCHAR(20) NULL |
| `stt_ms`, `model_ms` | INT NULL |
| `model` | VARCHAR(40) NULL |
| `input_tokens`, `cached_tokens`, `output_tokens` | INT NULL |
| `error` | VARCHAR(255) NULL |
| `created_at` | DATETIME, índice |

### Configuración (`app_config`, sin sobrescribir valores existentes)

| Clave | Valor sembrado | Se lee con |
|---|---|---|
| `sales_agent_enable` | `'0'` | `?? '0'` |
| `sales_agent_daily_limit` | `'300'` (mensajes por día y negocio; recortado por `SALES_AGENT_MAX_DAILY`) | `?? '300'` |
| `sales_agent_retention_days` | `'90'` (migración `AddSalesAgentRetentionKey`) | `?? '90'` |
| `sales_agent_quantity_alert` | `'20'` | `?? '20'` |

### Permiso

`sales_agent`, subpermiso del módulo `sales` (`permissions.module_id = 'sales'`), **sin concederlo a
nadie**. Etiqueta en el formulario de empleados: clave `Sales.agent` en los tres idiomas
(«Agente de ventas» / «Sales agent»). Se comprueba siempre con `has_grant('sales_agent', $id)` **y**
`has_grant('sales', $id)`; nunca con `has_module_grant()`, que resuelve por prefijo.

## 3. Variables de entorno

| Variable | Valores | Quién la lee |
|---|---|---|
| `ANTHROPIC_API_KEY` | la clave | el cliente real |
| `SALES_AGENT_MODEL` | por defecto `claude-haiku-5-5` | el cliente real |
| `SALES_AGENT_AI_DRIVER` | vacío o `claude` (real), `fake` (simulado) | `Services::sales_agent_ai_client()` |
| `SALES_AGENT_STT_DRIVER` | vacío (sin voz), `fake`; el real se agrega al elegir proveedor | `Services::sales_agent_speech_to_text()` |
| `SALES_AGENT_TENANTS` | `*`, o nombres de esquema separados por comas; vacía = ninguno. Prod: `ospos`; staging: `*` | `Sales_agent_gate::is_tenant_allowed()` |
| `SALES_AGENT_MAX_DAILY` | entero, por defecto 300 | techo del tope diario de cada negocio |
| `SALES_AGENT_FAKE_DELAY_MS` | entero, por defecto `0`; solo tiene efecto con un controlador `fake` | `Ai_client_fake` y `Speech_to_text_fake` esperan ese tiempo antes de responder. Sirve para que infraestructura mida en staging una respuesta lenta (20 s) a través del proxy, y para ver el panel esperando |

Tiempos: voz a texto 10 s, modelo 15 s, **totales** por petición (no solo de conexión), y **cero
reintentos** en el SDK y en el intérprete. Son el único tope real en reloj: `set_time_limit()` no
cuenta la espera de red en Linux.

## 4. Clases y firmas

Todas en `app/Libraries/` salvo que se diga otra cosa. `array{…}` describe las claves del arreglo.

### Cimientos (Fase 0)

```php
// app/Libraries/Sales_agent_gate.php — nunca lanza
class Sales_agent_gate
{
    public const SESSION_TOKEN_KEY = 'sales_agent_token';
    public const SESSION_APPLIED_KEY = 'sales_agent_applied';   // id del pedido cargado a una cuenta sin venta todavía

    public function is_enabled(): bool;          // interruptor del negocio
    public function has_ai(): bool;              // hay clave, o el controlador es `fake`
    public function has_voice(): bool;           // SALES_AGENT_STT_DRIVER no está vacío
    protected function tables_present(): bool;   // en caché por petición; protegido para el doble de prueba
    public function can_use(int $person_id): bool;   // todo lo anterior + sales + sales_agent
    /** 'ready' | 'disabled' | 'no_permission' | 'no_ai' | 'no_tables' */
    public function status(int $person_id): string;
    /** El testigo de la sesión; lo crea si falta. Hay que llamarlo ANTES de Session::close(). */
    public function session_token(): string;
    public function session_token_hash(): string;    // hash('sha256', session_token())
}

// app/Libraries/Register_line_adder.php — la función común que usan comandas y el agente
class Register_line_adder
{
    /**
     * Un producto al carrito de $sale_lib, como lo agrega la caja. Siempre con Item::id_token().
     * $options: include_deleted (bool, false) · discount (string, '0') · discount_type (int, 0)
     *           merge_kit_discount (bool, false): combina el descuento recibido con el del combo
     *           como Sales::postAdd() :755-762. Con false, un combo usa solo su propio descuento.
     */
    public function add(Sale_lib $sale_lib, int $item_id, string $quantity, int $item_location, array $options = []): bool;
}

// app/Libraries/Sales_agent_pricing.php — no toca la sesión
class Sales_agent_pricing
{
    /**
     * Cuánto le suma el pedido a la cuenta, exacto (combos e impuestos como la caja).
     * @param array $base_cart  copia del carrito de la cuenta (Sale_lib::get_cart())
     * @param list<array{line_id:int, item_id:int, quantity:string}> $lines
     * @return array{added:string, base_total:string, total:string, failed:list<int>}
     *         failed = line_id de las líneas que la caja no pudo agregar
     */
    public function quote(array $base_cart, array $lines, int $item_location, int $customer_id, string $discount, int $discount_type): array;
}
```

`app/Models/Item.php`:

```php
/** get_orderable() devuelve además `unit_of_measure` y `item_number`. */
public function get_orderable(int $item_id): ?array;
/**
 * Todo el catálogo vendible, ordenado por item_id, para la carta del modelo.
 * @return list<array{item_id:string, name:string, category:string, unit_price:string, unit_of_measure:?string, item_number:?string, item_type:string}>
 */
public function get_orderable_catalog(): array;
```

Modelos (`app/Models/`), métodos mínimos; el carril A puede agregar los que necesite:

```php
class Sales_agent_order extends Model
{
    public const STATUS_OPEN = 'open'; // … APPLIED, CANCELLED, EXPIRED, FAILED
    public const EXPIRY_MINUTES = 30;
    public const MAX_LINES = 50;

    public function get_order(int $order_id): ?array;
    /** El pedido open de este testigo. Si venció, lo marca expired y devuelve null. */
    public function get_open(string $session_token_hash): ?array;
    public function create_open(int $employee_id, string $session_token_hash, ?int $dinner_table_id): int;
    public function touch(int $order_id): void;
    public function save_questions(int $order_id, array $questions, int $next_question_id): void;
    public function set_status(int $order_id, string $status, array $extra = []): void;   // extra: approved_via, applied_at, sale_id
}

class Sales_agent_order_line extends Model
{
    public function get_lines(int $order_id): array;
    public function add_line(int $order_id, int $item_id, string $quantity, string $unit_price_shown, string $heard): int;
    public function set_quantity(int $order_id, int $line_id, string $quantity): bool;
    public function set_price_shown(int $order_id, int $line_id, string $unit_price): bool;
    public function remove_line(int $order_id, int $line_id): bool;
}

class Sales_agent_message extends Model
{
    public function log_message(array $row): int;          // pone seq y created_at
    public function recent(int $order_id, int $limit = 6): array;
    public function count_today(): int;                    // para el tope diario del negocio
}
```

`app/Config/Services.php`:

```php
public static function sales_agent_ai_client(bool $getShared = true): Ai_client_interface;
public static function sales_agent_speech_to_text(bool $getShared = true): ?Speech_to_text_interface;   // null = sin voz
```

Las pruebas inyectan dobles con `Services::injectMock('sales_agent_ai_client', $doble)`.

### Carril B — intérprete

```php
interface Ai_client_interface
{
    /**
     * Una llamada, una respuesta estructurada.
     * @param list<array{text:string, cache:bool}> $system  bloques de sistema, en orden
     * @param array $schema  esquema JSON de la salida
     * @return array{data:?array, stop_reason:string, model:string, input_tokens:int, cached_tokens:int, output_tokens:int, ms:int}
     *         data es null cuando stop_reason no es 'end_turn'
     * @throws Ai_client_exception  red, autenticación, tiempo agotado; el mensaje ya viene redactado
     */
    public function complete(array $system, string $user, array $schema): array;
}

class Ai_client_claude implements Ai_client_interface {}   // SDK oficial; modelo de SALES_AGENT_MODEL; effort low
class Ai_client_fake   implements Ai_client_interface {}   // determinista, sin red: empareja palabras con la carta

class Sales_agent_interpreter
{
    /**
     * @param array $order_state  el estado de §5 (líneas y preguntas con sus ids)
     * @param list<array{channel:string, utterance:string}> $recent
     * @return array{operations:list<array>, message:string, raw:string, stop_reason:string, usage:array{model:string, input_tokens:int, cached_tokens:int, output_tokens:int, ms:int}}
     * @throws Ai_client_exception
     */
    public function interpret(array $order_state, array $recent, string $utterance): array;
}
```

**Construido (carril B):** `interpret()` devuelve además `malformed`
(`list<array{op:mixed, reason:string}>`, `reason` empieza por `malformed: `), con la misma forma que
los descartes de A, para guardarlos juntos en `rejected_ops`. Si `stop_reason` no es `end_turn`, o el
texto no es JSON válido, lanza `Ai_client_exception` (sin uso de fichas). `usage.input_tokens` =
entrada sin caché + escrita en caché; `cached_tokens` = leída de caché; `output_tokens` incluye el
razonamiento. `raw` = el JSON de `data`, para `model_output`. Las operaciones llegan normalizadas:
ids enteros positivos, `quantity` texto con punto decimal o null (sin validar: eso es de A), `heard`
de hasta 255.

Las operaciones son las de `docs/Tecnico/agente-de-ventas.md` §5.2: `add`, `ask_choice`,
`not_found`, `set_quantity`, `remove`, `answer`. El intérprete devuelve lo que dijo el modelo **sin
validar contra la base**: validar es del carril A.

`Ai_client_fake` es también el modo simulado de staging: lee la carta del segundo bloque de sistema
y lo dicho del mensaje de usuario, y responde con las mismas operaciones (una coincidencia → `add`,
varias → `ask_choice`, ninguna → `not_found`; un número delante es la cantidad).

### Carril A — el pedido propuesto

```php
class Sales_agent_orders
{
    /** El pedido open de la sesión, o null. */
    public function current(string $session_token_hash): ?array;
    public function open(int $employee_id, string $session_token_hash, ?int $dinner_table_id): array;
    /**
     * Valida cada operación del modelo y aplica las que pasan.
     * @return list<array{op:array, reason:string}>  las descartadas
     */
    public function apply_operations(int $order_id, array $operations): array;
    /** El vendedor eligió un candidato ($item_id) o dio un peso ($quantity); con ambos null, la omite. */
    public function answer_question(int $order_id, int $question_id, ?int $item_id, ?string $quantity): bool;
    public function set_line_quantity(int $order_id, int $line_id, string $quantity): bool;
    public function remove_line(int $order_id, int $line_id): bool;
    public function cancel(int $order_id): void;
    /**
     * El estado para el panel (§5).
     * @param array{item_location:int, cart:array, customer_id:int, discount:string, discount_type:int, dinner_table_id:?int} $context
     */
    public function state(int $order_id, array $context): array;
}
```

Los avisos de existencias **no** usan `Sale_lib::out_of_stock()`: resuelve el id por código impreso
primero (el mismo defecto de §7.3 del técnico). Se leen de `Item_quantity::get_item_quantity()` con
la misma regla (negativo → `Sales.quantity_less_than_zero`; bajo el punto de pedido →
`Sales.quantity_less_than_reorder_level`; solo si `stock_type == HAS_STOCK`).

### Carril D — carga a la cuenta

```php
class Sales_agent_register
{
    /**
     * Comprueba y carga, todo o nada, en el carrito de $sale_lib. No autoguarda: eso lo hace Sales.
     * @param array{item_location:int, customer_id:int, discount:string, discount_type:int, dinner_table_id:?int, mode:string, session_token_hash:string} $context
     * @return array{ok:bool, error:string, warnings:list<string>, order:?array}
     *         error = '' | 'not_found' | 'not_open' | 'expired' | 'pending_questions' | 'empty'
     *               | 'wrong_mode' | 'wrong_account' | 'price_changed' | 'add_failed'
     */
    public function apply(Sale_lib $sale_lib, int $order_id, array $context): array;
    public function mark_applied(int $order_id, string $approved_via, ?int $sale_id): void;
    /** Al cerrar una venta cuyo carrito vivía solo en la sesión. */
    public function link_sale(int $order_id, int $sale_id): void;
}
```

**Construido (carril D): reclamo atómico.** Estado nuevo `Sales_agent_order::STATUS_APPLYING =
'applying'`. Cuando todas las comprobaciones pasan y **antes** de tocar el carrito, `apply()` hace un
UPDATE condicional `open → applying` (`claim_for_apply($order_id, $hash)`, solo si afectó una fila); si
no lo consigue responde `not_open`. Si una línea falla, el carrito vuelve a como estaba y el pedido a
`open`. Si sale bien, el pedido queda en `applying` y **quien llama** lo termina con `mark_applied()` o,
si el autoguardado falla, con `release(int $order_id)` (`applying → open`, `release_claim()`). Un
pedido que se queda en `applying` (proceso muerto, o `mark_applied` que falló) no se vuelve a ofrecer:
`get_open()` solo devuelve `open`, y el vendedor lo dicta de nuevo. Así ni un F5 ni dos peticiones
seguidas cargan el mismo pedido dos veces.

`Sales::postAgentApply()`: recibe `order_id`, `approved_via` y el testigo de un solo uso
(`Order_ticket_request_guard`); llama `_refuse_on_presale_delivery()`; guarda el carrito de antes;
`apply()`; si la mesa es real, `_autosave_open_tab()` y, si falla, devuelve el carrito de antes;
termina en `_reload()`.

`Sales::_reload()` le pasa a la vista `$data['sales_agent']` (§6).

### Carril G — voz en el servidor

```php
interface Speech_to_text_interface
{
    /**
     * @param list<string> $hints  nombres de la carta, como vocabulario preferente
     * @return array{text:string, provider:string, ms:int}
     * @throws Speech_to_text_exception  mensaje ya redactado
     */
    public function transcribe(string $audio_path, string $mime, string $language, array $hints): array;
}

class Speech_to_text_fake implements Speech_to_text_interface {}

class Sales_agent_voice
{
    public const MAX_BYTES = 1048576;
    /** Valida la subida (tipo real, tamaño) y devuelve la ruta temporal, o null. */
    public function accept_upload(?\CodeIgniter\HTTP\Files\UploadedFile $file): ?array;   // array{path:string, mime:string}
    /** 'approve' | 'cancel' | null. Solo la frase completa, normalizada. */
    public function command(string $transcript): ?string;
}
```

### Carril E — controlador

`app/Controllers/Sales_agent.php`, extiende `Secure_Controller` con el módulo `sales`. Acciones
`postMessage`, `postAnswer`, `postEdit`, `postCancel`. Todas responden JSON (§6).

**Construido (con las correcciones de seguridad):** orden de `postMessage`: puertas (lista de la
plataforma, interruptor, permiso, modelo, tablas, modo) y lectura de la sesión con el testigo →
`session()->close()` → `GET_LOCK` por negocio y empleado (`throttled`) → tope diario efectivo y 20
por minuto contados en la base → validar la entrada y **reservar la fila del mensaje** → voz a texto
(audio borrado al terminar; vacío `empty`; > 500 caracteres `too_long`; orden de voz sin modelo) →
modelo, `open()` si no había pedido, `apply_operations()`, completar la fila, estado → `RELEASE_LOCK`.
Códigos de error agregados al construir: `not_found`, `rejected`, `bad_quantity`, `not_open`
(`answer`/`edit` leen `Sales_agent_orders::last_error()`). Ya no se usa el `Throttler`.
`has_voice()` es cierto solo si `Services::sales_agent_speech_to_text()` devuelve un servicio.

Diseño original: `postMessage`: puertas (`Sales_agent_gate`), tope diario y `Throttler` (la clave lleva el negocio y
el empleado), lee de la sesión lo que necesita y crea el testigo, **`session()->close()`**, voz a
texto si llegó audio (`Sales_agent_voice::accept_upload()`; si devuelve null, el error es `last_error()`: `too_long` o `bad_audio`; el temporal se borra con `unlink` **apenas termina la transcripción**, antes de llamar al modelo; transcripción vacía → error `empty`), orden de voz si la hay (`command()`), intérprete, `apply_operations()`, registra el mensaje,
responde el estado.

## 5. El estado del pedido (lo que viaja al panel y al modelo)

```json
{
  "order_id": 12,
  "status": "open",
  "dinner_table_id": 5,
  "dinner_table_name": "Mesa 4",
  "matches_account": true,
  "lines": [
    {"line_id": 7, "item_id": 123, "name": "Hamburguesa clásica", "quantity": "2",
     "quantity_display": "2", "unit_price": "18000.00", "unit_price_display": "$18.000",
     "by_weight": false, "unit": "", "stock_warning": "", "unusual_quantity": false,
     "price_changed": false, "heard": "dos clásicas"}
  ],
  "questions": [
    {"question_id": 2, "kind": "choice", "heard": "papas", "quantity": "1",
     "candidates": [{"item_id": 41, "name": "Papas a la francesa", "unit_price_display": "$8.000", "stock_warning": ""}]},
    {"question_id": 3, "kind": "weight", "item_id": 50, "name": "Queso campesino", "unit": "kg", "heard": "queso"},
    {"question_id": 4, "kind": "not_found", "heard": "pizza hawaiana"}
  ],
  "total": "57500.00",
  "total_display": "$57.500",
  "can_apply": true
}
```

- `dinner_table_name`: el nombre de la cuenta para la que se armó el pedido (el que muestra la barra
  de pestañas de la caja), para que el aviso de «este pedido es de otra cuenta» diga cuál.
- `version`: huella del pedido (SHA-256 de `line_id:item_id:cantidad:precio_mostrado` ordenados, `#`
  y los `question_id` abiertos; `Sales_agent_orders::version_of()`). El panel la devuelve como
  `order_version` al aprobar; si al cargar no coincide, `apply()` responde `changed`.
- `can_apply` es verdadero con al menos una línea, sin preguntas `choice` ni `weight` abiertas (las
  `not_found` no bloquean: son avisos que el vendedor descarta) y con `matches_account`.
- Los `*_display` los formatea el servidor con los ayudantes de la aplicación (`to_currency()`,
  `to_quantity_decimals()`); el panel no formatea números.
- En la base, `pending_questions` guarda lo mínimo: `{question_id, kind, heard, quantity,
  candidate_item_ids | item_id}`. Nombres, precios y existencias se leen al armar el estado.

## 6. Respuestas JSON del controlador y datos para la vista

```json
{"ok": true,  "state": { }, "heard": "dos clásicas y una limonada", "message": "", "command": null}
{"ok": false, "error": "unavailable", "message": "texto para el vendedor", "state": null}
```

- `command`: `"approve"` o `"cancel"` cuando la voz fue exactamente esa orden; el panel ejecuta la
  misma acción que el botón.
- `error`: `disabled`, `no_permission`, `limit_reached`, `throttled`, `unavailable`, `empty`,
  `too_long`, `bad_audio`, `wrong_mode`. El `message` ya viene traducido.
- Peticiones (lo que envía el panel ya construido):
  - `sales_agent/message`: `text`, **o** un `FormData` con el archivo `audio` (nombre `order.webm`,
    `.ogg` o `.m4a`) y el campo CSRF.
  - `sales_agent/answer`: `question_id`, `item_id`, `quantity`. **Un campo vacío (`''`) es nulo**:
    elegir un candidato manda `item_id` y `quantity=''`; dar un peso manda `item_id=''` y la
    cantidad; omitir (o descartar un «no encontrado») manda los dos vacíos.
  - `sales_agent/edit`: `line_id` y `quantity` (`'0'` quita la línea).
  - `sales_agent/cancel`: nada.
  - `sales/agentApply`: formulario clásico con `order_id`, `approved_via` (`button` o `voice`),
    `request_token` y el campo CSRF.
- **Las cantidades llegan como las teclea el vendedor**, en formato local («0,735» o «0.735»). Se
  leen con `Sale_lib::normalize_weight_input()`, como lo que teclea el cajero en la caja; **nunca con
  `parse_decimals()`/`parse_quantity()`**, que con `number_locale = es_CO` toman el punto como
  separador de miles y convierten «0.735» en 735 (`Sales.php` ~836). Null → cantidad inválida.
- CSRF: el mecanismo de `partial/header_js.php`. En la subida de audio (`FormData`) el panel agrega
  el testigo a mano con `csrf_form_base()`.

`$sales_agent` en `register.php` / `agent_panel.php`:

```php
[
    'status'      => 'ready' | 'disabled' | 'no_permission' | 'no_ai' | 'no_tables',   // Sales_agent_gate::status()
    'usable'      => bool,     // false en devolución, cotización, orden de trabajo, factura o entrega de preventa
    'voice'       => bool,
    'state'       => array|null,   // §5, el pedido open de la sesión
    'apply_token' => string,       // testigo de un solo uso para sales/agentApply
]
```

El panel **no se dibuja** si `status` no es `ready`. Con `usable` en falso se dibuja apagado, con una
línea que lo explica.

## 7. Textos

Archivo nuevo `app/Language/{en,es-MX,es-ES}/Sales_agent.php`. Cada carril agrega sus claves dentro
de su bloque, marcado con un comentario (`// --- gate ---`, `// --- orders ---`, `// --- apply ---`,
`// --- controller ---`, `// --- panel ---`, `// --- voice ---`, `// --- config ---`). Las claves
empiezan por el nombre del bloque (`orders_not_found`, `panel_approve`, …).

## 8. Dueño de cada archivo

| Carril | Archivos |
|---|---|
| **0a** | las tres migraciones; `app/Models/Sales_agent_*.php`; `app/Libraries/Sales_agent_gate.php`; esqueleto de `app/Language/*/Sales_agent.php`; clave `agent` en `app/Language/*/Sales.php`; `Item::get_orderable()` y `get_orderable_catalog()`; los dos métodos de `app/Config/Services.php` y las interfaces `Ai_client_interface`, `Speech_to_text_interface` y sus excepciones; sus pruebas |
| **0b** | `app/Libraries/Register_line_adder.php`; `app/Libraries/Sales_agent_pricing.php`; `app/Libraries/Order_ticket_register.php` (solo `add_line`); sus pruebas |
| **A** | `app/Libraries/Sales_agent_orders.php`; métodos extra en los modelos; bloque `orders` de idiomas; sus pruebas |
| **B** | `Ai_client_claude.php`, `Ai_client_fake.php`, `Sales_agent_interpreter.php`; `composer.json`, `composer.lock`; sus pruebas |
| **D** | `app/Libraries/Sales_agent_register.php`; `app/Controllers/Sales.php`; `app/Libraries/Sale_lib.php`; bloque `apply` de idiomas; sus pruebas |
| **E** | `app/Controllers/Sales_agent.php`; `app/Controllers/Config.php`; `app/Views/configs/*`; `app/Language/*/Config.php`; bloques `controller` y `config`; sus pruebas |
| **F** | `app/Views/sales/agent_panel.php`; la línea que lo incluye en `app/Views/sales/register.php`; bloque `panel` |
| **G** | `Speech_to_text_fake.php`, `Sales_agent_voice.php`; bloque `voice`; sus pruebas |
| **Integración** | archivos compose, `.env.example`, documentos, este archivo |
