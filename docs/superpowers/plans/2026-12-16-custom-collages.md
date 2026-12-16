# Varios collages custom en el generador — plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Que el generador de collage (Admin → Generator) guarde, cargue, renombre y elimine varios collages custom con nombre en `private/collage/layouts/<orientación>/`, con opción 2x y botón para quitar fotos.

**Architecture:** La lógica de archivos va en una clase nueva `Photobooth\Service\CustomCollageService` (sin dependencias globales, testeable con un directorio temporal). `admin/generator/index.php` solo lee la petición, llama al servicio y actualiza la configuración de Admin. `assets/js/admin/generator.js` añade los controles y la validación en el navegador. No se toca `src/Collage.php` ni `api/getCollageLayouts.php`.

**Tech Stack:** PHP 8.4, PHPUnit (en `tools/phpunit`), jQuery, gulp (compila `assets/js` a `resources/js`), Docker (`webdevops/php-apache:8.4`).

**Spec:** `docs/superpowers/specs/2026-12-16-custom-collages-design.md`

## Global Constraints

- No modificar `src/Collage.php`, `api/getCollageLayouts.php` ni `template/collage/`.
- Ruta de guardado: `private/collage/layouts/<orientation>/<id>.json`, `orientation` ∈ `landscape|portrait`.
- `id` = slug del Nombre (`a-z0-9` y `-`). Con "Duplicar": empieza con `2x`. Sin "Duplicar": nunca empieza con `2x`.
- **Cambio posterior (16 dic):** el Nombre no puede empezar con `2x` (aviso bajo el campo, guardar desactivado, `error_name_2x` en el servidor); solo la casilla "Duplicar" añade `2x-`. Lo que este plan dice sobre forzar la casilla con nombres `2x` quedó reemplazado.
- El campo `name` del JSON guarda el Nombre tal como lo escribió el usuario.
- El generador no vuelve a escribir `private/collage.json`. Solo se puede abrir para "Guardar como nuevo".
- Textos nuevos en `resources/lang/en.json` y `resources/lang/es.json`, con prefijo `collage:generator:`.
- No hay PHP en el Mac: todos los comandos PHP corren en Docker (ver "Entorno de tests" en la Task 1).
- Los commits llevan al final: `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Review Focus

1. Nombre con acentos, espacios o símbolos ("Navidad 2 + 2 (Option 1)", "Boda Ñandú") → id legible (`navidad-2-2-option-1`, `boda-nandu`). Un nombre que solo tiene símbolos ("+++") se rechaza. — Task 1.
2. Nombre que empieza con "2x" ("2x4 Boda") enviado con `duplicate=false` (p. ej. la casilla se desbloqueó a mano) → id `2x4-boda` y se aplica la validación de número par igual que con la casilla marcada. — Task 1 y Task 2.
3. Guardar un collage sin cambiar nada (mismo id y misma orientación) → sobrescribe en el sitio, no da error de "ya existe" consigo mismo. — Task 2.
4. Una petición con `../` u orientación inválida → se rechaza, no escribe fuera de `private/collage/layouts`. — Task 1 y Task 2.
5. Renombrar el collage activo en Admin → `collage.layout` y `collage.layouts_enabled` apuntan al id nuevo, y el número de fotos se recalcula. — Task 3 y Task 4.

---

### Task 1: `CustomCollageService`: ids, validación, listar y cargar

**Files:**
- Create: `src/Service/CustomCollageService.php`
- Create: `src/Exception/CustomCollageException.php` (si `src/Exception/` no existe, créala)
- Test: `tests/Unit/Service/CustomCollageServiceTest.php`

**Interfaces:**
- Produces:
  - `final class CustomCollageException extends \RuntimeException` con `__construct(string $translationKey, array $context = [])`, `getTranslationKey(): string`, `getContext(): array`. El mensaje (`getMessage()`) es la clave de traducción.
  - `final class CustomCollageService`
    - `public const ORIENTATIONS = ['landscape', 'portrait'];`
    - `public function __construct(string $layoutsDir)`. Ruta absoluta de `private/collage/layouts`.
    - `public static function slugify(string $name): string`
    - `public static function forcesDuplicate(string $name): bool`. Devuelve `true` si `slugify($name)` empieza con `2x`.
    - `public static function buildId(string $name, bool $duplicate): string`. Lanza `CustomCollageException('collage:generator:error_invalid_name')` si el slug queda vacío.
    - `public function list(): array`. Lista de `['orientation' => string, 'id' => string, 'name' => string]`, ordenada por orientación (`landscape` primero) y después por `name` (`strnatcasecmp`). `name` = campo `name` del JSON, o el id si no hay. Ignora los archivos que no son JSON válido.
    - `public function load(string $orientation, string $id): array`. Devuelve el JSON decodificado. Lanza `CustomCollageException('collage:generator:error_not_found')` si no existe.
    - `public function path(string $orientation, string $id): string`. Valida y devuelve la ruta. Lanza `CustomCollageException('collage:generator:error_invalid_request')` si la orientación no está en `ORIENTATIONS` o si el id no cumple `^[a-z0-9][a-z0-9-]*$`.

**Entorno de tests** (una sola vez, desde la raíz del repo; `vendor/` y `tools/*/vendor` están en `.gitignore`):

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 sh -c "composer install --ignore-platform-reqs --no-scripts -q && composer install --working-dir=tools/phpunit --ignore-platform-reqs -q"
```

Comando de tests (`$PHPUNIT` en el resto del plan):

```bash
docker run --rm -v "$PWD":/app -w /app webdevops/php-apache:8.4 php tools/phpunit/vendor/bin/phpunit
```

- [ ] **Step 1: Escribir los tests que fallan**

`tests/Unit/Service/CustomCollageServiceTest.php`, namespace `Photobooth\Tests\Unit\Service`. Cada test crea su propio directorio temporal (`sys_get_temp_dir() . '/cc-' . uniqid()`) y lo borra en `tearDown`.

```php
#[DataProvider('slugProvider')]
public function testSlugify(string $name, string $expected): void
{
    $this->assertSame($expected, CustomCollageService::slugify($name));
}
public static function slugProvider(): array
{
    return [
        ['Navidad 2 + 2 (Option 1)', 'navidad-2-2-option-1'],
        ['Boda Ñandú', 'boda-nandu'],
        ['  Mi   Collage  ', 'mi-collage'],
        ['+++', ''],
    ];
}

#[DataProvider('idProvider')]
public function testBuildId(string $name, bool $duplicate, string $expected): void
{
    $this->assertSame($expected, CustomCollageService::buildId($name, $duplicate));
}
public static function idProvider(): array
{
    return [
        ['Boda Ana', false, 'boda-ana'],
        ['Boda Ana', true, '2x-boda-ana'],
        ['2x4 Boda', true, '2x4-boda'],
        ['2x4 Boda', false, '2x4-boda'],
        ['2x Boda', true, '2x-boda'],
    ];
}

public function testForcesDuplicate(): void
// forcesDuplicate('2x4 Boda') true; forcesDuplicate('2X Boda') true; forcesDuplicate('Boda 2x') false

public function testBuildIdRejectsEmptySlug(): void
{
    $this->expectException(CustomCollageException::class);
    $this->expectExceptionMessage('collage:generator:error_invalid_name');
    CustomCollageService::buildId('+++', false);
}

public function testListReadsBothOrientationsSortedByName(): void
// escribe landscape/b.json {"name":"Zeta","layout":[]}, landscape/a.json {"layout":[]},
// portrait/c.json {"name":"Alfa","layout":[]}, landscape/rota.json "no json"
// assertSame([
//   ['orientation'=>'landscape','id'=>'a','name'=>'a'],
//   ['orientation'=>'landscape','id'=>'b','name'=>'Zeta'],
//   ['orientation'=>'portrait','id'=>'c','name'=>'Alfa'],
// ], $service->list());

public function testListOnMissingDirectoryIsEmpty(): void      // assertSame([], ...)
public function testLoadReturnsDecodedJson(): void             // load('landscape','a') === ['layout'=>[]]
public function testLoadMissingThrowsNotFound(): void          // mensaje 'collage:generator:error_not_found'

#[DataProvider('badPathProvider')]
public function testPathRejectsInvalidInput(string $orientation, string $id): void
// expectExceptionMessage('collage:generator:error_invalid_request')
public static function badPathProvider(): array
{
    return [['landscape', '../x'], ['landscape', 'a/b'], ['diagonal', 'a'], ['landscape', ''], ['landscape', 'A']];
}
```

- [ ] **Step 2: Ejecutar los tests y verificar que fallan**

Run: `$PHPUNIT --filter CustomCollageServiceTest`
Expected: FAIL con `Class "Photobooth\Service\CustomCollageService" not found`.

- [ ] **Step 3: Implementar `CustomCollageException` y `CustomCollageService` (métodos de arriba)**

`slugify`: transliterar con `iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', ...)` (si devuelve `false`, usar el texto original). En Alpine/musl `iconv` translitera mal, pero la imagen es Debian 12. Después, minúsculas, cambiar `[^a-z0-9]+` por `-` y quitar los `-` de los extremos.
`buildId`: `$slug = slugify($name)`. Vacío → excepción. Si `$slug` empieza con `2x` se queda igual (con o sin duplicate). Si no: con duplicate `'2x-' . $slug`, sin duplicate `$slug`.

- [ ] **Step 4: Ejecutar los tests y verificar que pasan**

Run: `$PHPUNIT --filter CustomCollageServiceTest`
Expected: PASS (todos).

- [ ] **Step 5: Commit**

```bash
git add src/Service/CustomCollageService.php src/Exception/CustomCollageException.php tests/Unit/Service/CustomCollageServiceTest.php
git commit -m "feat: add CustomCollageService with ids, listing and loading"
```

---

### Task 2: `CustomCollageService`: guardar, renombrar y eliminar

**Files:**
- Modify: `src/Service/CustomCollageService.php`
- Test: `tests/Unit/Service/CustomCollageServiceTest.php`

**Interfaces:**
- Consumes: `buildId`, `path`, `load` y `CustomCollageException` de la Task 1.
- Produces:
  - `public function save(array $collage, string $name, string $orientation, bool $duplicate, ?string $originalOrientation = null, ?string $originalId = null): array`. Devuelve `['orientation' => string, 'id' => string]`.
    - `$collage` es el JSON del generador. Se guarda con `name` = `$name` (sin espacios en los extremos) y `JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`.
    - Nombre vacío después de `trim` → `CustomCollageException('collage:generator:error_invalid_name')`.
    - Primero `$duplicate = $duplicate || self::forcesDuplicate($name)`.
    - `$duplicate` y un número impar de elementos en `$collage['layout']` (o `layout` vacío) → `CustomCollageException('collage:generator:error_odd_images')`.
    - Destino = `path($orientation, buildId($name, $duplicate))`. Si existe y no es el original → `CustomCollageException('collage:generator:error_exists', ['name' => <name del existente>, 'orientation' => $orientation])`.
    - Con original (`$originalId !== null`) y destino distinto del original: escribe el destino y después borra el original. Si el original no existe → `error_not_found`.
    - Crea la carpeta de la orientación si no existe (`mkdir(..., 0775, true)`).
    - Si falla la escritura → `CustomCollageException('collage:generator:configuration_saving_error')`.
  - `public function delete(string $orientation, string $id): void`. Lanza `error_not_found` si no existe.

- [ ] **Step 1: Escribir los tests que fallan**

```php
public function testSaveNewWritesFileWithName(): void
// save(['layout'=>[[1],[2]]], 'Boda Ana', 'landscape', false) === ['orientation'=>'landscape','id'=>'boda-ana']
// load('landscape','boda-ana')['name'] === 'Boda Ana'

public function testSaveNewRejectsExistingNameAndReportsIt(): void
// crea 'Boda Ana'; save otra vez 'boda  ana!' → CustomCollageException
// getTranslationKey() === 'collage:generator:error_exists'
// getContext() === ['name'=>'Boda Ana','orientation'=>'landscape']

public function testSameNameInOtherOrientationIsAllowed(): void
// 'Boda Ana' landscape y portrait → los dos existen

public function testSaveExistingWithoutChangesOverwritesInPlace(): void
// crea; save($nuevoLayout, 'Boda Ana', 'landscape', false, 'landscape', 'boda-ana') === mismo ref; layout actualizado

public function testRenameByNameMovesFile(): void
// original boda-ana → nombre 'Boda Ana y Luis' → ref id 'boda-ana-y-luis'; boda-ana.json ya no existe

public function testToggleDuplicateRenamesFileBothWays(): void
// 'Boda' sin dup → con dup: id '2x-boda', 'boda.json' borrado; otra vez sin dup: id 'boda', '2x-boda.json' borrado

public function testChangeOrientationMovesFile(): void
// landscape/boda → portrait: portrait/boda.json existe, landscape/boda.json no

public function testRenameOntoAnotherCollageIsRejectedAndKeepsBoth(): void
// existen 'Uno' y 'Dos'; renombrar 'Uno' a 'Dos' → error_exists con name 'Dos'; uno.json y dos.json siguen igual

public function testDuplicateWithOddImagesIsRejected(): void
// layout de 3 elementos con duplicate=true → error_odd_images; no se crea archivo

public function testNameStartingWith2xForcesOddValidation(): void
// save(layout de 3, '2x Boda', 'landscape', false) → error_odd_images

public function testEmptyNameIsRejected(): void        // '   ' → error_invalid_name

public function testDeleteRemovesFile(): void
public function testDeleteMissingThrowsNotFound(): void
```

- [ ] **Step 2: Ejecutar los tests y verificar que fallan**

Run: `$PHPUNIT --filter CustomCollageServiceTest`
Expected: FAIL en los tests nuevos (`Call to undefined method ...::save()`).

- [ ] **Step 3: Implementar `save()` y `delete()` según la interfaz**

- [ ] **Step 4: Ejecutar los tests y verificar que pasan**

Run: `$PHPUNIT --filter CustomCollageServiceTest`
Expected: PASS (todos, también los de la Task 1).

- [ ] **Step 5: Commit**

```bash
git add src/Service/CustomCollageService.php tests/Unit/Service/CustomCollageServiceTest.php
git commit -m "feat: save, rename and delete custom collages"
```

---

### Task 3: Actualizar la configuración de Admin al renombrar o eliminar

**Files:**
- Modify: `src/Service/CustomCollageService.php`
- Test: `tests/Unit/Service/CustomCollageServiceTest.php`

**Interfaces:**
- Produces (funciones puras sobre la sección `collage` de la configuración):
  - `public static function renameInConfig(array $collageConfig, string $oldId, string $newId): array`. Cambia `layout` si es igual a `$oldId` y cada aparición de `$oldId` en `layouts_enabled`. Compara también con `"$oldId.json"` y escribe `$newId` (sin `.json`).
  - `public static function removeFromConfig(array $collageConfig, string $id): array`. Quita `$id` y `"$id.json"` de `layouts_enabled` y reindexa con `array_values`. No toca `layout`.
  - `public static function isActive(array $collageConfig, string $orientation, string $id): bool`. Devuelve `true` si `layout` (sin `.json`) === `$id` y `orientation` === `$orientation`.

- [ ] **Step 1: Escribir los tests que fallan**

```php
public function testRenameInConfigUpdatesLayoutAndEnabled(): void
// ['layout'=>'boda','layouts_enabled'=>['2+2-1','boda']] → ['layout'=>'2x-boda','layouts_enabled'=>['2+2-1','2x-boda']]
public function testRenameInConfigLeavesOtherLayoutsAlone(): void
// ['layout'=>'2+2-1','layouts_enabled'=>['2+2-1']] sin cambios
public function testRenameInConfigHandlesJsonSuffix(): void
// ['layout'=>'boda.json','layouts_enabled'=>['boda.json']] → 'boda-ana' en ambos
public function testRemoveFromConfig(): void
// ['layout'=>'2+2-1','layouts_enabled'=>['boda','2+2-1']] → layouts_enabled === ['2+2-1']
public function testIsActive(): void
// layout 'boda', orientation 'landscape': isActive(...,'landscape','boda') true; ('portrait','boda') false; ('landscape','otro') false
```

- [ ] **Step 2: Ejecutar los tests y verificar que fallan**

Run: `$PHPUNIT --filter CustomCollageServiceTest`
Expected: FAIL (`Call to undefined method ...::renameInConfig()`).

- [ ] **Step 3: Implementar las tres funciones**

- [ ] **Step 4: Ejecutar los tests y verificar que pasan**

Run: `$PHPUNIT`
Expected: PASS (toda la suite).

- [ ] **Step 5: Commit**

```bash
git add src/Service/CustomCollageService.php tests/Unit/Service/CustomCollageServiceTest.php
git commit -m "feat: keep admin collage config in sync with renamed or deleted collages"
```

---

### Task 4: Página del generador (PHP): acciones, carga por URL y textos

**Files:**
- Modify: `admin/generator/index.php`
- Modify: `resources/lang/en.json`, `resources/lang/es.json`

**Interfaces:**
- Consumes: todo `CustomCollageService` (Tasks 1-3), `Collage::calculateLimit(array $collageConfig, $logger): array` (devuelve `['limit' => int, 'placeholderEnabled' => bool]`), `ConfigurationService::update(array)`, `LanguageService::translate(string)`.
- Produces (lo que usa el JS de la Task 5):
  - GET `?layout=<orientation>/<id>` carga ese collage. GET `?layout=legacy` carga `private/collage.json`. Sin parámetro, collage en blanco.
  - Inputs ocultos en `.general_settings`: `#current_config` (JSON del collage cargado o `''`), `#start_preloaded` (`'1'` si hay collage cargado), `#loaded_ref` (`'<orientation>/<id>'`, `'legacy'` o `''`).
  - Lista `<select id="collage_list">`: `<option value="">` en blanco, `<optgroup>` "Horizontal"/"Vertical" con `value="<orientation>/<id>"` y el `name` como texto, y `<option value="legacy">collage.json (antiguo)</option>` si existe `private/collage.json`. La opción del collage cargado va `selected`.
  - Campos: `input[name='collage_name']` (valor = `name` cargado), `select[name='collage_orientation']` (`landscape`/`portrait`; valor = carpeta del cargado; sin collage, la orientación de Admin `$config['collage']['orientation']`), `input[type=checkbox][name='collage_duplicate']` (marcado si el id cargado empieza con `2x`).
  - Botones: `#loadCollage`, `#newCollage`, `#deleteCollage`, `#saveCollage`, `#saveCollageAsNew`.
  - El formulario oculto `#configuration_form` ahora envía: `action` (`save`|`save_as`|`delete`), `new-configuration`, `collage-name`, `collage-orientation`, `collage-duplicate` (`'1'`/`'0'`), `original-ref` (`'<orientation>/<id>'` o `''`).

- [ ] **Step 1: Quitar el uso de `private/collage.json` como destino**

Quitar el bloque `if (isset($_POST['new-configuration']))` actual (líneas ~39-87) y el aviso `please_enable_write` sobre `collage.json`. El botón "Load current configuration" (líneas ~244-250) desaparece: lo reemplaza la lista.

- [ ] **Step 2: Manejar las acciones POST**

`$service = new CustomCollageService(PathUtility::getAbsolutePath('private/collage/layouts'));`
- `save`: `original-ref` obligatorio y distinto de `legacy`. Si no se cumple → `error_invalid_request`.
- `save` / `save_as`: `json_decode($_POST['new-configuration'], true)` (si no es array → `error_invalid_request`). Llamar a `$service->save(...)`. Si el id cambió y el original no era legacy → `$config['collage'] = CustomCollageService::renameInConfig(...)`. Después, si `isActive($config['collage'], ref.orientation, ref.id)` → `calculateLimit` y poner `limit` y `placeholder` como hace `api/admin.php:281-290`. Si la configuración cambió, `ConfigurationService::update($config)`. Responder con redirect `303` a `?layout=<orientation>/<id>&saved=1`.
- `delete`: si `isActive(...)` → error `collage:generator:error_delete_active`. Si no, `$service->delete(...)`, `removeFromConfig`, `update` si cambió, y redirect a la página sin parámetros con `&deleted=1`.
- `CustomCollageException` → mostrar `translate($e->getTranslationKey())` con `%name%` y `%orientation%` sustituidos desde `getContext()` (orientación traducida con `collage:generator:orientation_landscape|portrait`). Usar el mecanismo de error que ya tiene la página (`$error` + el mensaje que se muestra hoy para `configuration_saving_error`). En vez de un booleano, guardar el texto en `$errorMessage`. Volver a mostrar el JSON enviado para no perder lo editado: `#current_config` = el JSON del POST, `#start_preloaded` = `'1'`, y los campos con lo que envió el usuario.
- `?saved=1` → mensaje `collage:generator:configuration_saved`. `?deleted=1` → `collage:generator:collage_deleted`.

- [ ] **Step 3: Carga por GET y controles de la parte de arriba**

Resolver `?layout=` con `$service->load()` (o `private/collage.json` para `legacy`). Si `load` lanza `error_not_found`, mostrar el error y empezar en blanco. Pintar la lista, los campos y los botones de **Produces** al principio de `.general_settings`, con los helpers de `AdminInput` que ya usa la página (`renderInput`, `renderSelect`/`renderCheckbox`, `renderCta`). `#saveCollage` se pinta desactivado si `#loaded_ref` es `''` o `legacy`. `#deleteCollage` también.

- [ ] **Step 4: Arreglar el botón "−" de cada foto**

En el bucle de `#layout_containers` (línea ~604): quitar `hidden` del `div.absolute.top-1.right-1` y añadirle la clase `remove-image`. Cambiar el `onclick` a `onclick="hideImage('picture-<?=$i?>')"` (sin barras invertidas).

- [ ] **Step 5: Textos**

Añadir a `en.json` y `es.json` (y `manual:` solo en `en.json` si el script `format:lang` lo exige):

| clave | en | es |
|---|---|---|
| `collage:generator:saved_collages` | Saved collages | Collages guardados |
| `collage:generator:load` | Load | Cargar |
| `collage:generator:new` | New | Nuevo |
| `collage:generator:delete` | Delete | Eliminar |
| `collage:generator:save` | Save | Guardar |
| `collage:generator:save_as_new` | Save as new | Guardar como nuevo |
| `collage:generator:name` | Name | Nombre |
| `collage:generator:orientation` | Orientation | Orientación |
| `collage:generator:orientation_landscape` | Landscape | Horizontal |
| `collage:generator:orientation_portrait` | Portrait | Vertical |
| `collage:generator:duplicate` | Duplicate photos (2x strip) | Duplicar fotos (tira 2x) |
| `collage:generator:legacy` | collage.json (old) | collage.json (antiguo) |
| `collage:generator:confirm_delete` | Delete this collage? | ¿Eliminar este collage? |
| `collage:generator:collage_deleted` | Collage deleted | Collage eliminado |
| `collage:generator:error_invalid_name` | Enter a name with letters or numbers | Escribe un nombre con letras o números |
| `collage:generator:error_exists` | A collage named "%name%" (%orientation%) already exists | Ya existe un collage «%name%» (%orientation%) |
| `collage:generator:error_odd_images` | A 2x strip needs an even number of photos | Una tira 2x necesita un número par de fotos |
| `collage:generator:error_not_found` | Collage not found | No se encontró el collage |
| `collage:generator:error_invalid_request` | Invalid request | Petición no válida |
| `collage:generator:error_delete_active` | This collage is active in Admin; choose another layout before deleting it | Este collage está activo en Admin; elige otro layout antes de eliminarlo |

- [ ] **Step 6: Verificar el PHP**

Run: `docker run --rm -v "$PWD":/app -w /app webdevops/php-apache:8.4 php -l admin/generator/index.php`
Expected: `No syntax errors detected`.
Run: `$PHPUNIT`
Expected: PASS.

- [ ] **Step 7: Commit**

```bash
git add admin/generator/index.php resources/lang/en.json resources/lang/es.json
git commit -m "feat: generator page saves, loads and deletes named custom collages"
```

---

### Task 5: Generador (JS): controles, validación 2x y quitar fotos

**Files:**
- Modify: `assets/js/admin/generator.js`

**Interfaces:**
- Consumes: los ids, inputs y campos del formulario de la Task 4.
- Produces:
  - `saveConfiguration(action)` con `action` = `'save'` | `'save_as'`. Reemplaza la función `saveConfiguration()` actual (línea ~433). El botón redondo que hoy llama a `saveConfiguration()` (index.php ~729) pasa a llamar a `saveConfiguration(loadedRef && loadedRef !== 'legacy' ? 'save' : 'save_as')`.
  - `updateRemoveButtons()`. Muestra el botón `.remove-image` de cada foto visible y lo oculta si solo queda una visible.

- [ ] **Step 1: Botones de la lista**

- `#loadCollage` → `window.location.search = '?layout=' + encodeURIComponent(<valor de #collage_list>)`. No hace nada si el valor está vacío.
- `#newCollage` → `window.location.search = ''`.
- `#deleteCollage` → `confirm(<texto de confirm_delete>)`. Si se acepta, enviar el formulario con `action=delete` y `original-ref=#loaded_ref`. Pasar el texto traducido desde PHP en un `data-confirm` del botón.

- [ ] **Step 2: `saveConfiguration(action)`**

Igual que la función actual para construir `configuration` (incluido `layout` con las fotos visibles), y además:
- Si `collage_name` está vacío → abrir el modal de `photoboothTools` con el texto de `error_invalid_name` y no enviar.
- Si `collage_duplicate` está marcado y `configuration.layout.length % 2 !== 0` → modal con `error_odd_images` y no enviar.
- Rellenar `action`, `new-configuration`, `collage-name`, `collage-orientation`, `collage-duplicate`, `original-ref` (= `#loaded_ref` solo si `action === 'save'`; si no, `''`) y enviar `#configuration_form`.
- Los textos de los dos errores llegan desde PHP como `data-` en `#configuration_form` (`data-error-name`, `data-error-odd`).
- Quitar la rama de `#can_submit` / `enable_write_message` (los errores de escritura los devuelve el servidor).

- [ ] **Step 3: Forzar "Duplicar" con nombres que empiezan con 2x**

Función `syncDuplicateWithName()`, llamada en cada `input` de `collage_name` y al cargar la página. Si el nombre, pasado a minúsculas y sin espacios al principio, empieza con `2x`, marca `collage_duplicate` y lo desactiva (`disabled`). Si no, lo vuelve a activar y, si la marca la había puesto el nombre, la quita. Al enviar, `collage-duplicate` sale de `.prop('checked')`, que también funciona con la casilla desactivada.

- [ ] **Step 4: Quitar fotos**

`hideImage(containerId)` llama a `updateRemoveButtons()` al final. `#addImage` también la llama después de mostrar el hueco. `loadCurrentConfig()` la llama al terminar. En la carga inicial se llama siempre. Después de ocultar una foto también hay que refrescar la vista previa: llamar a lo mismo que llama hoy un cambio en los ajustes (`changeGeneralSetting()`).

- [ ] **Step 5: Lint**

Run: `docker run --rm -v "$PWD":/app -w /app node:20 sh -c "npm ci --ignore-scripts -s && npx eslint assets/js/admin/generator.js && npx prettier --check assets/js/admin/generator.js"`
Expected: sin errores. Si prettier se queja, `npx prettier --write` sobre ese archivo y volver a ejecutar.

- [ ] **Step 6: Commit**

```bash
git add assets/js/admin/generator.js admin/generator/index.php
git commit -m "feat: generator UI for named collages, 2x validation and removing photos"
```

---

### Task 6: Prueba de punta a punta en la imagen Docker

**Files:** ninguno (solo verificación). Si aparece un bug, se arregla en el archivo que corresponda, con su test si es del servicio, y se hace commit aparte.

- [ ] **Step 1: Compilar y arrancar**

Run: `docker compose up -d --build` y después `curl -s -o /dev/null -w '%{http_code}' http://localhost/admin/generator/`
Expected: la imagen compila (incluye `npm run build`, que compila `generator.js`). El curl devuelve `200` o el `302` del login de Admin.

- [ ] **Step 2: Recorrido en el navegador** (`http://localhost/admin/generator/`, con login si lo pide)

Comprobar, en este orden:
1. Collage nuevo con 4 fotos, nombre "Navidad 2 + 2", Horizontal → Guardar como nuevo. La URL termina en `?layout=landscape/navidad-2-2&saved=1` y el archivo existe: `docker compose exec photobooth ls /app/private/collage/layouts/landscape`.
2. Quitar una foto con "−" → quedan 3 en ajustes y en la vista previa. Con 1 sola, el "−" no se ve.
3. Con 3 fotos, marcar Duplicar → Guardar → aviso de número par, no se envía.
4. Con 4 fotos y Duplicar → Guardar → el archivo pasa a `2x-navidad-2-2.json` y el viejo ya no está.
5. Escribir "2x Prueba" como nombre → la casilla Duplicar se marca sola y no se puede desmarcar. Borrar el "2x" → se puede desmarcar otra vez.
6. Guardar como nuevo con el mismo nombre → aviso «Ya existe un collage «Navidad 2 + 2» (Horizontal)».
7. En Admin → Collage, elegir el layout "Navidad 2 + 2" y guardar. Volver al generador, cambiar el nombre a "Navidad Fiesta" y Guardar → en Admin el layout seleccionado sigue siendo ese collage, ahora con el nombre nuevo. El número de fotos es 2 (2x de 4 huecos).
8. Eliminar ese collage → aviso de que está activo. Elegir otro layout en Admin, volver y Eliminar → desaparece de la lista.
9. Sacar un collage desde Photobooth con un layout custom guardado → se genera sin errores (`docker compose logs --tail 50`).

- [ ] **Step 3: Apagar**

Run: `docker compose down` (**sin** `-v`).

---

## Después del plan (no es parte de la implementación)
- Hacer merge de `custom-collages` en `docker-wsl-camera` cuando el usuario lo apruebe.
