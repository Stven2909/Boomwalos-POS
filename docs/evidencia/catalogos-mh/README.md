# Evidencia · Catálogos MH geográficos y CAT-019 para CCF (`REQ-EX-21` / `REQ-EX-22`)

Esta carpeta conserva la fuente oficial y la fuente auxiliar usadas para construir
`resources/catalogos/cat-geo-mh-2026-07-01.json` y
`resources/catalogos/cat-actividad-mh-2026-07-01.json`, y permite reproducir la
verificación con `php artisan catalogo:geo:verificar` y
`php artisan catalogo:actividad:verificar`.

## 1. Archivo oficial del MH

| Dato | Valor |
|---|---|
| Nombre original | `Catálogos - Facturación Electrónica.xlsx` |
| Nombre canónico local | `catalogos-facturacion-electronica-2026-07-01.xlsx` |
| Tamaño | 92,223 bytes |
| SHA-256 | `e86d7edc503d876564cd2bf9b251fb100f838199330c0c513048f4075669b2c6` |
| Página oficial | https://factura.gob.sv/informacion-tecnica-y-funcional/ |
| URL directa de descarga | https://factura.gob.sv/download/catalogo-actualizado-del-sistema-de-facturacion-version-1-2/?wpdmdl=5353 |
| Fecha de publicación en el índice | 2026-07-01 (el índice no muestra número de versión) |
| Portada interna del libro | `CATÁLOGOS - FACTURACIÓN ELECTRÓNICA - V 1.1` |
| Fecha de creación del libro | 2025-10-08 |
| Fecha de modificación del libro | 2026-06-29 |

**Sobre la versión:** la etiqueta “v1.2” proviene únicamente del slug de descarga
(`...version-1-2...`). El archivo no declara ser v1.2: su portada interna dice
**V 1.1**. Por eso la identidad real del archivo es su **SHA-256** y el JSON del
catálogo guarda por separado `version_interna: "1.1"`, `version_slug: "1.2"` y
`fecha_publicacion: "2026-07-01"`. La UI muestra “Catálogo MH publicado el
01/07/2026”, sin afirmar una versión interna.

El archivo se movió desde la raíz del repositorio a esta carpeta. La copia
duplicada que existía en `docs/systempos/Catalogos-Fac/` tenía el mismo hash y se
eliminó para dejar una sola copia canónica. El libro histórico
`docs/systempos/Catalogos-Fac/Catálogos del Sistema de Transmisión V 1.2-09-10-2025.xlsx`
es distinto (84,019 bytes, SHA-256 `6DED8089A4E7902CC0E95C3B2C13459D828C4005C9CB27C35AC5AA57370729B4`)
y no se usa para este catálogo.

### Contenido verificado en el XLSX

| Catálogo | Filas con `00` | Filas nacionales | Uso |
|---|---:|---:|---|
| CAT-012 Departamento | 1 | 14 | Departamentos |
| CAT-013 Municipio | 1 | 44 | Municipios (código único dentro del departamento) |
| CAT-008 Distrito | 1 | 262 | Distritos (sin relación a municipio dentro del XLSX) |

El XLSX no contiene la relación distrito → municipio; CAT-008 solo trae código y
nombre del distrito. Esa agrupación se verificó contra el Manual Funcional del MH
(ver sección 2) usando el dataset auxiliar como propuesta.

## 2. Manual Funcional MH 2026 (Anexo 1, jerarquía completa)

| Dato | Valor |
|---|---|
| Documento | `700-DGII-MN-2026-010.pdf` (14 páginas; Anexo 1 en páginas 9–14) |
| Archivo local | `docs/evidencia/catalogos-mh/700-DGII-MN-2026-010.pdf` |
| Tamaño | 2,643,313 bytes |
| SHA-256 | `45736a7563843ea3481cbc683e987cf0d549f720aaff1a71912d97b96f2cd729` |
| URL usada | https://transparencia.mh.gob.sv/downloads/pdf/700-DGII-MN-2026-010.pdf |
| Descargado | 20/12/2026 (el dominio `transparenciafiscal.gob.sv` respondió 403 a la descarga automatizada) |

**El PDF no tiene capa de texto** (las páginas son imágenes). Para que el árbol
completo sea verificable de forma reproducible se incluye también la
transcripción íntegra del Anexo 1:

| Dato | Valor |
|---|---|
| Archivo local | `docs/evidencia/catalogos-mh/anexo1-manual-700-DGII-MN-2026-010.json` |
| Contenido | 14 departamentos, 44 municipios y 262 distritos, con la página del manual en cada nivel |
| SHA-256 | `ed5f01e661b1c55f6b298fe9d24914833c530a0792e4ec60449d259b347d5c5f` |

El comando `catalogo:geo:verificar` comprueba el hash del PDF y el de la
transcripción (`manual_pdf_sha256` y `manual_anexo_sha256` en el archivo de
verificación) y coteja el árbol del catálogo contra **los 262 distritos** de la
transcripción, incluida su pertenencia a cada municipio. Los nombres se comparan
normalizados (mayúsculas, tildes y signos) o mediante la lista versionada de 37
diferencias del manual (`alias_manual`: abreviaturas como `STA`/`SANTA`,
`SN`/`SAN`, `STGO`/`SANTIAGO`, elisiones o leyendas más largas del manual). El
comando falla si aparece cualquier diferencia no listada o si la lista no
coincide exactamente con las diferencias reales. Cada fila de la transcripción
incluye su página para poder cotejarla manualmente contra el PDF incluido. La
transcripción es la fuente independiente contra la que se valida el catálogo;
el comando no lee el PDF para extraer texto porque es imagen sin capa de texto.

- La página 2 del instructivo confirma que los campos geográficos usan códigos de
  acuerdo con las tablas anexas (ejemplos `06`, `23`, `14`).
- Confirmaciones explícitas: `06 / 23 / 14` = San Salvador / San Salvador Centro /
  San Salvador; `09 / 10` = Cabañas Este con distritos `02, 05, 06, 08, 09`
  (Sensuntepeque = `06`); `09 / 11` = Cabañas Oeste con distritos `01, 03, 04, 07`
  (Ilobasco = `03`).

## 3. Dataset auxiliar (solo para la agrupación distrito → municipio)

| Dato | Valor |
|---|---|
| Archivo local | `fuente-auxiliar-catalogo-geo-dte-v2.json` |
| Origen | https://github.com/chivichi3143/catalogo-geo-dte-el-salvador (`catalogo_geo_dte_v2.json`) |
| Tamaño | 171,946 bytes |
| SHA-256 | `7b02ea3c2613898d8233affedd6cc8b9c9fb487870edd0050079b1e682643fc8` |
| Licencia | PDDL 1.0 (`fuente-auxiliar-LICENSE.txt`, SHA-256 `4ac3b7dfc5887e7d6d9dd9813f5ad92903ce6390dba3d9f2ee4e185b5cb8897e`) |

Es un dataset de terceros **no oficial**; se usó para construir la propuesta de
agrupación y sus nombres completos, y esa agrupación quedó cotejada contra la
transcripción del Anexo 1 del Manual Funcional (sección 2), que es la fuente que
valida `catalogo:geo:verificar`. El JSON del catálogo registra este origen y su
hash en `meta.fuente_arbol`.

Correcciones aplicadas al construir el catálogo local:

1. **Cabañas:** el auxiliar traía intercambiados los dos municipios completos
   (`10` con el grupo de Ilobasco y `11` con el grupo de Sensuntepeque). Se
   intercambiaron los objetos completos para dejar `10 = Cabañas Este`
   (`02, 05, 06, 08, 09`) y `11 = Cabañas Oeste` (`01, 03, 04, 07`), según el
   manual y CAT-013.
2. **Presentación:** los nombres de municipio venían en mayúsculas sin tildes
   (`SAN SALVADOR CENTRO`). Se muestran como `<Departamento> <Sufijo>`
   (`San Salvador Centro`) usando el nombre con tildes del departamento. Los
   códigos no cambian.

## 4. Nombres y alias aceptados

La verificación compara **códigos y jerarquía de forma exacta**. Para los nombres
normaliza mayúsculas/minúsculas, tildes y signos. Hay dos listas versionadas de
alias en `resources/catalogos/cat-geo-mh-2026-07-01-verificacion.json`:

- **`alias` (contra el XLSX, 51 diferencias):** CAT-008 usa abreviaturas del MH
  (`STA ROSA GUACHI`, `SN MIG MERCEDES`, `CONCEP DE OTE`, etc.) frente a los nombres
  completos del catálogo local.
- **`alias_manual` (contra el Anexo 1 del Manual, 37 diferencias):** el manual usa
  sus propias abreviaturas, elisiones o leyendas (`STA`/`SANTA`, `SN`/`SAN`,
  `STGO`/`SANTIAGO`, `SAN JOSE` por `San José La Fuente`,
  `SAN SALVADOR Y CAPITAL DE LA REPUBLICA` por `San Salvador`, etc.).

El comando falla si alguna de las dos listas no coincide exactamente con las
diferencias reales, o si aparece un nombre que no es igual ni alias aceptado.

## 5. Conteos por departamento (pinned para dividir el XLSX)

El XLSX no trae columna de departamento en CAT-013/CAT-008; los bloques se
reconstruyen con estos conteos, guardados en el archivo de verificación:

| Departamento | Municipios | Distritos |
|---|---:|---:|
| 01 Ahuachapán | 3 | 12 |
| 02 Santa Ana | 4 | 13 |
| 03 Sonsonate | 4 | 16 |
| 04 Chalatenango | 3 | 33 |
| 05 La Libertad | 6 | 22 |
| 06 San Salvador | 5 | 19 |
| 07 Cuscatlán | 2 | 16 |
| 08 La Paz | 3 | 22 |
| 09 Cabañas | 2 | 9 |
| 10 San Vicente | 2 | 13 |
| 11 Usulután | 3 | 23 |
| 12 San Miguel | 3 | 20 |
| 13 Morazán | 2 | 26 |
| 14 La Unión | 2 | 18 |
| **Total** | **44** | **262** |

## 6. Cómo reproducir la verificación

```bash
php artisan catalogo:geo:verificar
```

Opcionalmente `--archivo=`, `--manual=` y `--anexo=` permiten verificar copias en
otras rutas (sin cambiar los hashes esperados del archivo de verificación).

El comando:

1. Calcula el SHA-256 del XLSX, del PDF del Manual Funcional y de la
   transcripción del Anexo 1, y los compara con sus pines del archivo de
   verificación (y el del manual también con el declarado en la transcripción).
2. Lee el XLSX con `ZipArchive` + `SimpleXML` (sin dependencias adicionales).
3. Extrae CAT-012, CAT-013 y CAT-008 y exige 14/44/262 filas nacionales más una
   fila `00` en cada catálogo.
4. Divide CAT-013 y CAT-008 por departamento con los conteos de la sección 5.
5. Compara códigos exactos, nombres normalizados o alias versionados contra el XLSX.
6. Verifica la **jerarquía completa** contra la transcripción del Anexo 1 del
   Manual (páginas 9–14): departamentos, municipios, distritos, pertenencia
   distrito → municipio, nombres de departamento/municipio normalizados y nombres
   de distrito normalizados o `alias_manual`, además de la exactitud de esa lista.
7. Verifica el árbol completo y las combinaciones explícitas de Cabañas
   (`09/10/06` y `09/11/03` válidas; `09/10/03` y `09/11/06` inválidas).
8. Verifica que `CatalogoGeoMh` excluya `00` de los listados del formulario y lo
   conserve en el catálogo (`00/00/00` válido solo con `incluirExtranjero`).

Resultado de la última ejecución (2026-12-20):

```text
Catálogo geográfico MH verificado correctamente.
XLSX: docs/evidencia/catalogos-mh/catalogos-facturacion-electronica-2026-07-01.xlsx
Bytes: 92223 · SHA-256: e86d7edc503d876564cd2bf9b251fb100f838199330c0c513048f4075669b2c6
Conteos verificados: 14 departamentos, 44 municipios, 262 distritos (+ 00/00/00 extranjero).
Alias versionados aceptados contra el XLSX: 51.
Manual Funcional MH (Anexo 1, págs. 9–14): jerarquía completa verificada — 14 departamentos, 44 municipios, 262 distritos.
Manual: docs/evidencia/catalogos-mh/700-DGII-MN-2026-010.pdf · SHA-256: 45736a7563843ea3481cbc683e987cf0d549f720aaff1a71912d97b96f2cd729
Alias versionados aceptados contra el Manual: 37.
Cabañas: 09/10 = Cabañas Este (02,05,06,08,09) · 09/11 = Cabañas Oeste (01,03,04,07).
```

### Pruebas automatizadas

```bash
vendor/bin/phpunit tests/Unit/CatalogoGeoMhTest.php tests/Feature/Pos/ChargeOrderFiscalUiTest.php
```

Incluyen la verificación completa del árbol contra la transcripción, el rechazo
de una transcripción alterada (tanto por hash como por jerarquía), la corrección
persistente del frecuente legado al guardar el CCF y su conservación cuando se
desmarca “Guardar en contribuyentes frecuentes”.

> Nota de entorno: este equipo tiene `sys_temp_dir=C:\laragon\tmp` con archivos
> `sf_proc_*.lock` residuales de ejecuciones anteriores. Si al lanzar procesos hijos
> (por ejemplo `php artisan test`) aparecen errores de archivos temporales, usar
> `vendor/bin/phpunit` directo o un directorio temporal limpio:
> `php -d sys_temp_dir="C:\Users\steve\AppData\Local\Temp\opencode" vendor\bin\phpunit ...`.

## 7. Catálogo CAT-019 de actividad económica y búsqueda en el POS (`REQ-EX-22`)

El bloque **CAT-019** del mismo XLSX oficial (SHA-256
`e86d7edc503d876564cd2bf9b251fb100f838199330c0c513048f4075669b2c6`)
se versionó como lista de objetos en
`resources/catalogos/cat-actividad-mh-2026-07-01.json` (100,919 bytes;
SHA-256 `21023cc1e648efb00a9c2eff48a3800bb93097afcacd856068c60d37f119aff5`).
Cada objeto conserva `codigo` y `nombre` como texto, en el orden oficial, para no
perder ceros iniciales:

```json
{ "codigo": "01111", "nombre": "Cultivo de cereales excepto arroz y para forrajes" }
```

Conteos verificados contra el XLSX:

| Dato | Valor |
|---|---:|
| Actividades únicas | 774 |
| Códigos con cero inicial | 79 |
| Filas de grupo sin código ignoradas | 111 |
| Longitud mínima/máxima de descripción | 5 / 144 caracteres |

El comando `catalogo:actividad:verificar` recalcula el SHA-256 y el tamaño del
XLSX, extrae el bloque CAT-019, comprueba los conteos y exige que la lista JSON
versionada coincida exactamente (mismo orden, códigos y descripciones) con el
XLSX. También valida que `CatalogoActividadMh` busque `62010` sin acentos y
conserve `01111` como código de texto. Resultado de la última ejecución
(2026-12-20):

```text
Catálogo de actividad económica MH (CAT-019) verificado correctamente.
XLSX: docs/evidencia/catalogos-mh/catalogos-facturacion-electronica-2026-07-01.xlsx
Bytes: 92223 · SHA-256: e86d7edc503d876564cd2bf9b251fb100f838199330c0c513048f4075669b2c6
Conteos verificados: 774 actividades únicas, 79 con cero inicial y 111 filas de grupo ignoradas; descripciones de 5 a 144 caracteres.
Catálogo local: catalogos/cat-actividad-mh-2026-07-01.json (100919 bytes).
```

Reglas aplicadas en el modal CCF (DTE-03):

- La actividad se elige desde un buscador por código o descripción que no
  distingue mayúsculas ni acentos; no hay entradas libres ni un `<select>` de 774
  opciones.
- Al seleccionar un resultado se fijan de forma atómica `codActividad` y
  `descActividad` con la pareja oficial. La ayuda del modal aclara que la
  selección confirma pertenencia a CAT-019, **no** correspondencia con el NRC del
  receptor.
- Un código inexistente en un frecuente legado se avisa y se limpia al cargarlo;
  guardar y cobrar quedan bloqueados hasta seleccionar una actividad válida. El
  registro frecuente solo se corrige en BD si se guarda con “Guardar en
  contribuyentes frecuentes” marcado.
- Un código válido con descripción distinta se avisa con la descripción oficial
  propuesta y exige que el operador pulse “Aplicar descripción oficial” o elija
  otra actividad; no se reescribe en silencio. La validación también se aplica
  en `CobroService::validateCcfReceptor()` (rama DTE-03) y al cobrar desde el POS.
- No se modificó el esquema del DTE ni se añadieron migraciones.

Pruebas automatizadas:

```bash
vendor/bin/phpunit tests/Unit/CatalogoActividadMhTest.php tests/Feature/Pos/ChargeOrderFiscalUiTest.php
```

Cubren la verificación contra el XLSX y su fallo ante un catálogo alterado, la
búsqueda normalizada, la selección atómica, el rechazo de códigos inexistentes,
el aviso con propuesta oficial sin reescritura silenciosa, la conservación de
ceros iniciales al cobrar y la persistencia condicionada del frecuente.

## 8. Decisiones de alcance del producto

- **Caso `00`:** `fe-ccf-v4.json` exige `receptor.nit` como cadena y `receptor.nrc`
  como propiedad (admite nulo), y sus campos geográficos son cadenas sin enum ni
  patrón; el esquema **no excluye explícitamente** `00`. La exclusión de `00` en el
  modal CCF es una **decisión de alcance del POS**: el formulario atiende solo
  receptores nacionales. El catálogo conserva `00/00/00` con `extranjero: true`
  para fidelidad y reutilización futura.
- **Limpieza jerárquica de frecuentes legados:** `CatalogoGeoMh::depurar()` conserva
  el primer nivel válido y limpia desde el primer nivel inválido hacia abajo al
  cargar el frecuente; el aviso se muestra en el modal. El registro en BD no se
  modifica solo por seleccionarlo: al guardar el CCF con “Guardar en contribuyentes
  frecuentes” marcado (por defecto) se actualiza con los códigos vigentes y el aviso
  ya no reaparece al volver a seleccionarlo. Si se desmarca, el registro legado se
  conserva sin cambios y vuelve a avisar la próxima vez.
- **Fuera de alcance:** modal de invalidación `01 → CCF`, Portal, ApiFact,
  pagos mixtos (`REQ-EX-20`) y cualquier cambio al payload del DTE.
