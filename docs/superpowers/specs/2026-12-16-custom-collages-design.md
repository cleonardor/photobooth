# Varios collages custom en el generador — diseño

## Intención
El generador de collage (Admin → Generator) solo guarda un collage, en `private/collage.json`, y cada
guardado pisa el anterior. Queremos crear varios collages custom, cada uno con nombre, y poder
volver a abrir cualquiera para editarlo. Es solo para la instalación del usuario. Si más adelante se
manda como PR al proyecto oficial, se ajusta entonces.

## Lo que ya existe y no se toca
- Photobooth ya lista y usa los JSON de `private/collage/layouts/<orientación>/`: aparecen en el
  selector de layouts de Admin y en el selector de los invitados (`api/getCollageLayouts.php`,
  `Collage::getCollageConfigPath`). El id de un layout es el nombre del archivo sin `.json`.
- El campo `name` del JSON es el nombre que se muestra en esos selectores.
- Un layout es "tira 2x" (fotos duplicadas, línea de corte, texto repetido) cuando su id empieza
  con `2x` (`src/Collage.php`). El número de huecos tiene que ser par.
- `Collage::calculateLimit()` calcula el número de fotos de un layout (2x y placeholder incluidos).

## Objetivos
- Guardar varios collages con nombre, cada uno en su orientación.
- Cargar cualquiera en el generador, editarlo y guardarlo de nuevo.
- Opción "Duplicar fotos (tira 2x)" con validación de número par de huecos.
- Dejar de usar `private/collage.json` en el generador.
- Poder quitar fotos del collage desde el generador.

## No objetivos
- No cambiar `src/Collage.php` ni cómo se genera el collage.
- No cambiar `api/getCollageLayouts.php` ni los selectores de Admin o de los invitados.
- No editar las plantillas de serie (`template/collage/`).

## Anti-objetivos
- Un cambio de nombre de archivo que deje la configuración de Admin apuntando a un layout que ya no existe.
- Perder el `collage.json` que el usuario ya tiene.

## Enfoques considerados (2x)
- **A. Campo `"duplicate": true` en el JSON.** Nombre de archivo libre y opción explícita, pero toca 4
  sitios de `src/Collage.php`.
- **B. El generador pone el prefijo `2x-` al nombre del archivo.** No toca el código que genera el
  collage. La opción depende del nombre del archivo. **Elegida por el usuario** (menos cambios).

## Diseño

### Lo que ve el usuario (parte de arriba del generador)
```
Collages guardados: [ Collage nuevo / Horizontal ▸ Boda Ana ▾ ]
Editando: Boda Ana
[Nuevo] [Eliminar]
Nombre:       [ Boda Ana               ]
Orientación:  ( Horizontal ▾ )
[x] Duplicar fotos (tira 2x)
                                   [Guardar]  [Guardar como nuevo]
```
- La lista empieza con "Collage nuevo" y agrupa los guardados por orientación (Horizontal / Vertical),
  con el `name` de cada collage (el id si no tiene). Si existe `private/collage.json`, aparece como
  "collage.json (antiguo)".
- **Elegir un collage en la lista lo abre** (no hay botón Cargar). "Collage nuevo" o **Nuevo** dejan
  el generador en blanco. Debajo de la lista, "Editando: <nombre>" o "Collage nuevo" dice qué está abierto.
- **Eliminar** borra el collage abierto; desactivado con un collage nuevo o el antiguo.
- Si hay cambios sin guardar (ajustes, fotos añadidas o quitadas), cambiar de collage, pulsar Nuevo o
  salir de la página pide confirmación ("Tienes cambios sin guardar. ¿Descartarlos?").
- Abrir el generador empieza en blanco. La URL lleva el collage abierto (`?layout=<orientación>/<id>`),
  así que después de guardar se vuelve a abrir el mismo collage.

### Archivo y nombre
- Ruta: `private/collage/layouts/<orientation>/<id>.json` (crea las carpetas si no existen).
- `id` = nombre pasado a minúsculas, sin acentos, con lo que no sea `a-z0-9` cambiado por `-`.
  Con "Duplicar" marcado: `2x-<id>`. Sin marcar: `<id>`. Solo la casilla decide si es tira 2x.
- **El nombre no puede empezar con "2x"** (tampoco "2×" ni "２ｘ"), porque el prefijo `2x` del
  archivo es lo que marca la tira 2x. Mientras empiece así, sale un aviso debajo del campo y los
  botones de guardar se desactivan; el servidor también lo rechaza.
- El id siempre sale del Nombre y de la casilla "Duplicar": cambiar el **Nombre** de un collage ya
  guardado también cambia el nombre del archivo. Así el nombre que ve el usuario y el archivo
  siempre coinciden, y un choque de nombres se puede explicar con el nombre visible.
- Al cargar un collage, "Duplicar" se marca si el id empieza con `2x` y la orientación sale de la carpeta.

### Guardar como nuevo
- Solo con un collage guardado abierto: hace una copia con otro nombre. Con un collage nuevo o el
  antiguo, **Guardar** ya lo crea (y el botón redondo hace lo mismo).
- El nombre es obligatorio. Si ya existe un collage con ese id en esa orientación, no se guarda y se
  avisa nombrando el collage con el que choca (su `name` y su orientación).
- Tampoco se puede usar un id que ya tiene una plantilla de serie (`template/collage/`, en cualquier
  orientación), porque Photobooth busca primero en `private/` y la taparía. Se avisa con el nombre de la plantilla.

### Guardar
- Con un collage nuevo o `collage.json (antiguo)` abierto, crea el collage (como "Guardar como nuevo").
- Con un collage guardado abierto, lo sobrescribe:
- Si se cambió el Nombre, se marcó o desmarcó "Duplicar", o se cambió la orientación, el archivo cambia
  de nombre o de carpeta: `boda` → `boda-ana`, `2x-boda` ↔ `boda`, `landscape/` ↔ `portrait/`.
  - Si el destino ya existe (otro collage), no se guarda y se avisa nombrando ese collage.
  - Se escribe el archivo nuevo y se borra el viejo.
  - Si el id cambió, en la configuración de Admin se reemplaza el id viejo por el nuevo en
    `collage.layout` (solo si Admin usa la orientación de la que venía el collage) y en
    `collage.layouts_enabled` (si queda otro collage con el id viejo en la otra orientación, se
    mantiene el viejo y se añade el nuevo).
  - No se puede cambiar la orientación del collage activo en Admin (se avisa), igual que no se
    puede eliminar.

### Validación 2x
- Con "Duplicar" marcado, el número de huecos del collage tiene que ser par. Si no, no se guarda y se
  avisa. Se valida en el navegador antes de enviar y otra vez en el servidor.

### Después de guardar
- Si el collage guardado es el activo en Admin (`collage.layout` = id), se recalcula el número de fotos
  con `Collage::calculateLimit()` y se guarda la configuración (como hace `api/admin.php`). Reemplaza el
  cálculo propio que hoy hace `admin/generator/index.php` para `collage.json`.

### Eliminar
- Pide confirmación. Si el collage es el activo en Admin (`collage.layout`), no se elimina y se avisa.
  Si está en `collage.layouts_enabled`, se quita de esa lista.
- `collage.json (antiguo)` no se puede eliminar desde aquí.

### Quitar fotos
- Hoy cada foto del generador ya trae un botón "−" (`admin/generator/index.php:604-606`), pero nunca se
  ve (su contenedor tiene la clase `hidden`) y su `onclick` lleva comillas escapadas que no funcionan.
  `hideImage()` en `assets/js/admin/generator.js` ya oculta la foto y su vista previa, y al guardar solo
  se guardan las fotos visibles (`div.image_layout:visible`).
- Cambio: mostrar ese botón en cada foto y arreglar el `onclick`. Al quitar una foto desaparece de los
  ajustes y de la vista previa, y no se guarda.
- No se puede quitar la última foto que queda (el botón se oculta cuando solo hay una).
- Al pulsar "Añadir foto" después de quitar una, reaparece el primer hueco libre. Si fue uno del medio,
  vuelve en esa posición. El orden de las fotos en el JSON es el orden en pantalla (importa en los 2x:
  la primera mitad es la original y la segunda, la copia).
- La validación de número par (2x) cuenta las fotos visibles al guardar.

### collage.json
- El generador ya no lo escribe. Solo se puede abrir para "Guardar como nuevo".
- Si Admin sigue con `collage.layout = collage.json`, el collage se sigue generando igual (no se toca
  `src/Collage.php`).

## Restricciones
- PHP 8.4, el JS del generador en `assets/js/admin/generator.js` (revisar si hay que compilar los assets).
- Validar en el servidor el id y la orientación (sin `/`, `\`, `..`; orientación en `landscape|portrait`)
  para que no se pueda escribir fuera de `private/collage/layouts`.
- El usuario escribe los comandos a mano en la laptop; los cambios llegan por la imagen Docker de
  `docker-wsl-camera`.

## Decisiones mías (el usuario puede corregirlas)
- Un nombre que ya existe se rechaza (diciendo con qué collage choca) en lugar de preguntar si se sobrescribe.
- No se puede eliminar el collage activo.
- Textos nuevos en `resources/lang/en.json` y `es.json`.
- La lógica de archivos (listar, guardar, renombrar, eliminar, actualizar la configuración) va en una
  clase propia con tests unitarios, y `admin/generator/index.php` solo la llama.

## Para quien lo construya
- Cómo enviar las acciones (Guardar / Guardar como nuevo / Eliminar) desde el formulario actual del generador.
- Detalles de la interfaz siguiendo el estilo actual del generador.
