# Registro de Requerimientos Extras — Boomwalos POS / ApiFact / Portal

> **Propósito:** Llevar un registro formal, cronológico y auditable de todas las funcionalidades, ajustes operativos y cambios solicitados **fuera del alcance inicial** del proyecto para **INVERSIONES TICAS S. A. DE C. V. (Los Boomwalos Restaurante)**.
>
> **Última actualización:** 21 de diciembre de 2026

---

## Resumen de Estado

| Estado | Cantidad |
| :--- | :---: |
| ✅ Implementado y verificado | 21 |
| 🟡 Nuevo — Documentado / pendiente de aprobación e implementación | 1 |

---

## 1. Requerimientos Extras YA Implementados (fuera del alcance inicial)

| ID | Fecha | Requerimiento solicitado | Sistema(s) | Estado | Evidencia / Commit |
| :--- | :--- | :--- | :--- | :---: | :--- |
| **REQ-EX-01** | 01/12/2026 | **Rol `contador` multi-empresa** con aislamiento estricto por emisor, descarga exclusiva de DTE sellados (`PDF`/`JSON`) y auditoría de descargas (`posfact:contador:create`). | `ST_ApiFact` | ✅ Hecho | `95aa68f` |
| **REQ-EX-02** | 14/12/2026 | **Facturación electrónica automática 100 %** (efectivo y tarjeta en DTE-01), **Comprobante de pago no fiscal**, correo opcional (`1D · 3A · 4A · 5A · 6B`), catálogo de **Contribuyentes Frecuentes** para CCF (`03`), Art. 119 (`>\$25,000`), reimpresión de DTE, **Invalidación `01 → 03`** y JSON oficial con `firmaElectronica` + `selloRecibido` en Portal WebFact. | `ST_ApiFact`, `Boomwalos-POS`, `Boomwalos-Portal` | ✅ Hecho | `6efad9c`..`3a565f1`, `eeec4d4`..`86b7c79`, `a39a110` |
| **REQ-EX-03** | 15/12/2026 | **Razón social legal** (`INVERSIONES TICAS S. A. DE C. V.`) en encabezado de tickets, pre-cuenta, corte de caja y reportes. | `Boomwalos-POS` | ✅ Hecho | `b0c243f` |
| **REQ-EX-04** | 15/12/2026 | **Módulo de gastos de caja** (registro durante el turno y al cierre, resta automática en efectivo esperado, detalle en corte y resumen mensual `Efectivo + Tarjeta - Gastos`). | `Boomwalos-POS` | ✅ Hecho | `b0c243f`, `43afca7` |
| **REQ-EX-05** | 15/12/2026 | **PDF formal de venta diaria / por turno** (`?sesion_caja_id=`) para entrega de efectivo, **ticket 80 mm de ventas** y **ticket resumido `CORTE DE CAJA` automático siempre al cerrar caja** (visible en Monitor de Impresión incluso con impresora global). | `Boomwalos-POS` | ✅ Hecho | `b0c243f`, `43afca7`, `3edb3ef`, `c19687d` |
| **REQ-EX-06** | 15/12/2026 | **Edición post-comanda producto por producto** (restar/quitar con motivo obligatorio e impresión de anulación a cocina, agregar productos adicionales; bloqueado al pasar a cobro; restringido a Administrador con PIN). | `Boomwalos-POS` | ✅ Hecho | `b0c243f`, `43afca7` |
| **REQ-EX-07** | 15/12/2026 | **Cambio de precio puntual en el pedido** (solo Administrador con PIN, auditado con precio anterior/nuevo y motivo, bloqueado al pasar a cobro). | `Boomwalos-POS` | ✅ Hecho | `43afca7` |
| **REQ-EX-08** | 15/12/2026 | **Descuento general a la factura/pedido** (presets + monto/porcentaje manual, motivo obligatorio, tope `< 100 %`, prorrateo al centavo por ítem en DTE, solo Administrador con PIN). | `Boomwalos-POS`, `ST_ApiFact` | ✅ Hecho | `b0c243f`, `43afca7`, `ec38430` |
| **REQ-EX-09** | 15/12/2026 | **Pre-cuenta** (`DOCUMENTO NO FISCAL` para que el cliente revise su detalle antes de pagar, sin folio fiscal ni QR). | `Boomwalos-POS` | ✅ Hecho | `43afca7` |
| **REQ-EX-10** | 15–16/12/2026 | **Propina automática 10 % en Mesa** (0 % en Mostrador), botón de 1 toque sin PIN para quitar/activar, desglose en Pre-cuenta, Comprobante, Corte, Reportes, PDF, Portal WebFact y DTE (`noGravado`, Art. 49 Ley IVA) + retiro del aviso `"Propina voluntaria"` en la Pre-cuenta. | `Boomwalos-POS`, `ST_ApiFact`, `Boomwalos-Portal` | ✅ Hecho | `c6257e9`, `183d594`, `6c53181`, `8e4e224`, `022f948`, `79ed7f7` |
| **REQ-EX-11** | 15/12/2026 | **Traducción completa al español** de interfaz, botones de Filament (`Create`, `Create & create another`, etc.) y fechas (`Carbon`). | `Boomwalos-POS` | ✅ Hecho | `e8e817f` |
| **REQ-EX-12** | 15/12/2026 | **Corrección del pitido ESC/POS por impresora** (escritura directa al conector sin pasar por buffer de texto) y **endurecimiento operativo del worker en `POS-NUEVO`** (`run-hidden.vbs`, `watchdog.ps1`, `queue-worker.cmd` con log rotativo). | `Boomwalos-POS` + PC local | ✅ Hecho | `d0e95bf` + scripts `C:\pos\` |
| **REQ-EX-13** | 16/12/2026 | **Nuevo formato de comandas por área** (`COMANDA A COCINA / PUPUSAS / BAR`, fecha/hora, `MESA :`, `ORDEN :`, `MESERO :`, `CLIENTE :` opcional, separadores `<----------------------->` / `-------------------------`, productos en MAYÚSCULAS y pie `<---Última Línea--->`). | `Boomwalos-POS` | ✅ Hecho | `f09688a` |
| **REQ-EX-14** | 16/12/2026 | **Múltiples cuentas abiertas en una misma mesa ocupada** (consumo en mesa o para llevar, liberación de mesa solo al cobrar la última cuenta) + **Separar cuenta en caja (*Split Bill*)** por productos y cantidades sin reenviar a cocina, recalculando propina/descuentos, con distintivo visual (`Cuenta separada (de #N)`) y encadenando el cobro. | `Boomwalos-POS` | ✅ Hecho | `f09688a`, `d6cb908`, `748ef8e` |
| **REQ-EX-15** | 17/12/2026 | **Comentarios táctiles para cocina, pupusas y bar** (por producto individual —ej. `BC`, `RES`, `SIN AGUACATE`, `POLLO`, `HONGOS`, `CHORIZO`, `SIN HIELO`— y comentario general de la orden) con 14 chips rápidos + teclado QWERTY táctil en pantalla, sin fusionar líneas con notas distintas y saliendo impresos en todas las comandas. | `Boomwalos-POS` | ✅ Hecho | `600d4a5` (desplegado en `POS-NUEVO`) |
| **REQ-EX-16** | 16–17/12/2026 | **Alta de 3 encargados con doble rol (`administrador` + `cajero`)** (*Alfredo Martinez*, *Jose F. Martinez*, *Francisco Martinez*) en sucursal Los Boomwalos (`establecimiento_id = 2`) para turnos rotativos con entrada rápida táctil por código + PIN de 4 dígitos y permisos completos de administración. | `Boomwalos-POS` (PC local) | ✅ Hecho | Verificado en `POS-NUEVO` |
| **REQ-EX-17** | 17/12/2026 | **Instalación remota y puesta en marcha de ticketera USB dedicada para `RECIBOS`** en `POS-NUEVO` (migración de puerto `USB003 → USB005`, limpieza de 22 trabajos atascados en spooler, retiro de `WorkOffline`, share `\\POS-NUEVO\RECIBOS`, prueba física de papel y corte automático OK). | `POS-NUEVO` (Windows + POS) | ✅ Hecho | Verificado en papel físico |
| **REQ-EX-18** | 17/12/2026 | **Correo DTE en producción + PDF garantizado + plantilla HTML rediseñada:** configuración de cuenta Gmail dedicada de facturación vía `smtps:465` (con `Reply-To` al correo del restaurante), corrección de `DteMailable` para regenerar/adjuntar siempre el PDF (`ensurePdfContent`) junto al JSON oficial, rediseño de `dte.blade.php` con tablas compatibles con Gmail/Outlook/móvil y desglose de propina no gravada. | `ST_ApiFact` (Cloudways) | ✅ Hecho | `6ae4f0a` (verificado `EMAIL_SENT` con PDF + JSON) |
| **REQ-EX-19** | 17/12/2026 | **Nuevas categorías de menú (`Desayunos` y `Postres`)** en sucursal Los Boomwalos (`establecimiento_id = 2`, `parent_id = null`, `area = COCINA`, sin emojis) para que el encargado cargue *Desayuno Buffet*, *Desayuno Buffet Kids* y postres. | `Boomwalos-POS` (PC local) | ✅ Hecho | Creadas en `POS-NUEVO` |
| **REQ-EX-21** | 18/12/2026 | **Actualizar los códigos geográficos del formulario CCF del cobro:** sustituir departamento, municipio y distrito de texto libre por desplegables dependientes basados en los catálogos MH actuales; validar combinaciones y avisar/limpiar códigos antiguos inválidos al cargar contribuyentes frecuentes. | `Boomwalos-POS` | ✅ Hecho | `6db53da` (desplegado en `POS-NUEVO`) · `CatalogoGeoMh`, `catalogo:geo:verificar` |
| **REQ-EX-22** | 20/12/2026 | **Buscador y validación de la actividad económica (CAT-019) del receptor en el modal CCF:** reemplazar los campos de texto libre de código y descripción de actividad por un buscador con resultados seleccionables; elegir una actividad completa ambos campos, validar la pareja contra CAT-019 en servidor y tratar de forma explícita los frecuentes legados. El conteo agregado de frecuentes es el primer paso para dimensionar el impacto. | `Boomwalos-POS` (`ChargeOrder`, `CobroService`, catálogo CAT-019 local) | ✅ Hecho | `19c0136` (desplegado en `POS-NUEVO`) · `CatalogoActividadMh`, `catalogo:actividad:verificar` |

---

## 2. Requerimientos Nuevos (pendientes de aprobación e implementación)

| ID | Fecha | Requerimiento solicitado | Sistema(s) | Estado |
| :--- | :--- | :--- | :--- | :---: |
| **REQ-EX-20** | 18/12/2026 | **Pago mixto (efectivo + tarjeta) en un mismo cobro:** ingresar la parte en efectivo (ej. `$3.52`), calcular automáticamente el resto para tarjeta, registrar el desglose de pagos por método, mostrar desglose en ticket y Portal, y emitir **un solo DTE por el total del pedido** con `resumen.pagos` detallado (CAT-017) y `condicionOperacion = 1` (contado). | `Boomwalos-POS`, `ST_ApiFact` (DTE/representación), `Boomwalos-Portal` | 🟡 Documentado — pendiente de aprobación e implementación |

### REQ-EX-20 · Detalle y validaciones (18/12/2026)

- **Solicitud textual del cliente:**
  > *"Hay clientes que a veces me dicen: mira te voy a pagar por ejemplo ahí como le mandé la foto va $3.52 en efectivo y lo demás en tarjeta, entonces veo que no me da la opción de agregar los $3.52 en efectivo y posterior cobrar lo demás en tarjeta."*

#### Decisiones confirmadas
1. **Un solo cobro en el mismo momento:** sí; puede ser `$3.52` en efectivo y el resto en tarjeta (o viceversa). No incluye abonos parciales ni cuentas con saldo pendiente.
2. **Monto en efectivo = “efectivo a aplicar”:** el campo captura el monto que se aplica al pedido (no “efectivo recibido” con cambio automático).
3. **Alcance de uso:** solo aplicarlo **a la hora de cobrar** (pantallas de cobro), no en toma de pedido ni en cuentas abiertas.
4. **Portal:** debe mostrar el desglose del pago mixto cuando aplique.
5. **Validación fiscal aportada por el usuario (contrastada con el repositorio y catálogo CAT-017):**
   - **`resumen.pagos` es un arreglo:** cada medio de pago es un objeto con `codigo` (CAT-017), `montoPago`, `referencia`, `plazo`, `periodo`.
   - **Condición de operación (CAT-016):** para pago mixto **solo de contado** (efectivo + tarjeta) corresponde **`condicionOperacion = 1` (Contado)**, con `plazo` y `periodo` en `null`. No aplica `3` (Otro / mixto contado+crédito) porque no hay saldo a crédito.
   - **Suma exacta:** la suma de `montoPago` debe ser igual a `totalPagar` (incluida la propina no gravada). Códigos CAT-017: `01` Billetes y monedas (efectivo), `02` Tarjeta Débito, `03` Tarjeta Crédito, `04` Cheque, `05` Transferencia/depósito, etc. Coincide con `App\Support\FormaPagoCatalogo` de `ST_ApiFact` (incluye `01`–`05`, `08`, `09`, `11`–`14`, `99`).
   - **Representación gráfica:** el PDF debe imprimir todas las líneas de `resumen.pagos`, no solo la primera.
   - **Cobros posteriores de crédito:** no aplican a este requerimiento (solo contado mixto).

#### Validación en el Manual Oficial del MH (pág. 105, `700-DGII-MN-2023-002.pdf`)

Fuente revisada: `https://transparencia.mh.gob.sv/downloads/pdf/700-DGII-MN-2023-002.pdf` (pág. 105, campos 153–156; esquemas oficiales `resources/schemas/mh/fe-f-v2.json` y `fe-ccf-v4.json` en `ST_ApiFact`):

| Campo MH | Validación oficial (pág. 105) |
| :--- | :--- |
| **153 Condición de la Operación** | Requerido; solo códigos del catálogo CAT-016. Si el total a pagar es `$0.00` debe usarse `1` (Contado). Para efectivo + tarjeta al contado corresponde **`1`**. |
| **154 Código de forma de pago** | CAT-017. **Puede contener “n” formas de pago** (se repite el campo `condición de la operación` y la referencia por cada forma indicada). Requerido cuando la condición es `1` (contado) o `3` (otro); `null` cuando es `2` (crédito). |
| **155 Monto por forma de pago** | Valor monetario `>= 0` aplicado a cada forma de pago. **La suma de las “n” formas de pago debe dar como resultado el Total a Pagar** (en CDE, el Total de la Donación). |
| **156 Referencia de modalidad de pago** | **Dos cláusulas del manual no coinciden del todo:**<br>• **Validaciones (pág. 105):** punto 3 valida `null` para `01` (billetes y monedas) solo en **CDE** (campo “Forma en que se entrega el efectivo donado”); punto 5 exige referencia cuando la condición es `1` o `3` en **FE, CCFE, FEXE y FSEE**.<br>• **Definición del campo (pág. 73–74, tabla de campos):** “podrá ser null cuando… la forma de pago sea ‘Billetes y Monedas’” y enumera **FE, CCFE, FEXE, FSEE y CDE**; también `null` con condición `2` (crédito) o donación código `2`/`3`. Longitud máxima **50**, alfanumérico.<br>**Criterio:** dejar abierto si el efectivo `01` en FE/CCF lleva referencia o `null`; documentar ambas cláusulas y validar el comportamiento real de Hacienda en prueba controlada/sandbox. No afirmar que el efectivo necesariamente debe llevar referencia. |
| **157–158 Plazo / Periodo de plazo** | Requeridos solo con condición `2` (crédito); con condición distinta de `2` deben enviarse `null`. |

**Contraste con el esquema JSON oficial en `ST_ApiFact`:**
- `resumen.pagos` es un **arreglo** (`minItems: 1`; sin `maxItems`). `fe-ccf-v4.json` tiene un `"maxLength": 3` ubicado dentro de `pagos.items` (que es un objeto), no sobre el arreglo; `maxLength` solo aplica a cadenas y no limita la cantidad de pagos. `fe-f-v2.json` no incluye `maxLength` en `pagos`. El manual admite “n” formas de pago.
- Cada objeto de `pagos` exige `codigo`, `montoPago`, `referencia`, `plazo` y `periodo`; `referencia` admite `string | null` con `maxLength: 50`.
- **Referencia en la práctica:** el emisor actual envía `referencia: null` en todos los pagos (ya existe DTE sellado en producción con ese emisor). Para pago mixto se recomienda enviar la autorización real del datáfono cuando exista y definir el tratamiento del efectivo `01` según el resultado de la prueba controlada con MH.
- `condicionOperacion` es numérico y el emisor actual arma un solo `metodoPago`/`pagos[0]`; el soporte de pago mixto requiere cambios coordinados en ambos sistemas.

#### Modelo de datos recomendado (revisado 18/12/2026)

Se evaluó la propuesta de **no eliminar la restricción de un pago por pedido** y se recomienda adoptarla por ser más segura para la emisión del DTE único:

- **Conservar `pagos` con una sola fila por pedido** (se mantiene el índice único `uk_pago_pedido`, `Pedido::pago()` como `hasOne`, la deduplicación fiscal por `pago_id` en `FiscalSaleRegistrar` y el cálculo de totales por `monto_recibido - cambio_devuelto`).
- Agregar una tabla de **detalles del pago** (ej. `pago_detalles`): `id`, `pago_id` (FK), `metodo_pago`, `monto_aplicado`, `referencia` (opcional, máx. 50), `tarjeta_aprobada`/datos de autorización si aplica y `timestamps`. En pagos mixtos la suma de `monto_aplicado` debe coincidir exactamente con el neto/total del `pago`; cada monto debe ser `> 0` y el método válido (`EFECTIVO`/`TARJETA`).
- **Compatibilidad con pagos existentes:** no es obligatorio un backfill histórico si la capa de lectura sintetiza un único detalle desde los campos actuales del `pago` (`metodo_pago`, `monto_recibido - cambio_devuelto`) cuando no existen filas en `pago_detalles`. Los pagos nuevos (simples y mixtos) deben escribir siempre sus detalles. Las consultas SQL agregadas de reportes deben combinar los históricos con `UNION ALL` y excluir los pagos que ya tengan detalles (`NOT EXISTS` sobre `pago_detalles`) —o usar lógica equivalente— para evitar omisiones y dobles conteos; un backfill idempotente queda como opción posterior. Los DTE y snapshots ya emitidos no se alteran.
- **Impacto en consumidores:** `CierreCajaService`, `ReportesService` (totales por método, resumen financiero y detalle de ventas), `RenderCustomerTicket`, `PortalSnapshotRegistrar`, `PortalFiscalService` y `FiscalOutboxService` pasan a leer el desglose desde `pago_detalles` (el DTE único se arma con el arreglo `pagos` de los detalles, manteniendo el total del pedido).
- **Alternativa evaluada (descartada por ahora):** registrar una fila `pagos` por método eliminando `uk_pago_pedido`; es viable para caja/reportes, pero obliga a cambiar `Pedido::pago()`, `FiscalSaleRegistrar` (deduplicación por pedido), portal, ticket y a blindar la emisión de un único DTE por pedido. Queda como plan B si se quiere evitar la tabla de detalles.

#### Validación contra el código actual (sin modificar código en esta fase)
| Punto | Estado actual verificado | Ajuste necesario al implementar |
| :--- | :--- | :--- |
| `pagos` en BD (`Boomwalos-POS`) | Índice único `uk_pago_pedido` sobre `pedido_id`; `Pedido::pago()` es `hasOne`; `FiscalSaleRegistrar` deduplica la venta fiscal por `pago_id` | **Mantener** el pago único por pedido; agregar tabla `pago_detalles` con desglose por método (método agregado `MIXTO` si se conserva `pagos.metodo_pago`) y lectura compatible con pagos históricos sin backfill obligatorio (backfill opcional/idempotente) |
| `CobroService` / pantallas de cobro | Cobro único con un `MetodoPago` y un monto; `ChargeOrder` y `OrderEntry` solo Efectivo/Tarjeta | Recibir desglose (efectivo a aplicar + resto tarjeta), validar suma = total, crear el `Pago` agregado y sus `pago_detalles` en la misma transacción, un solo ticket y una sola venta fiscal |
| `FiscalOutboxService` (`Boomwalos-POS`) | Registra una `VentaFiscalPos` por `Pago`, envía `metodoPago` singular y calcula el monto con `neto($pago)`; `condicionOperacion` ya está fijo en `1` | Mantener una `VentaFiscalPos` por pedido por el total y enviar arreglo `pagos` armado desde los detalles (ej. `01` por `$3.52` + `02` por el resto) |
| `ST_ApiFact` (`PosController` / `DteTranslatorService`) | Valida `metodoPago` como string (`max:5`) y arma `resumen.pagos` con **un solo elemento** (`montoPago = totalPagar`); `condicionOperacion` ya acepta `1,2,3` | Aceptar arreglo `pagos`, emitir varios objetos en `resumen.pagos`, validar que la suma coincida con `totalPagar` y conservar `metodoPago` por compatibilidad |
| `ST_ApiFact` (`resources/views/dtes/representation.blade.php`) | Muestra únicamente `pagos.0.codigo` | Recorrer todo `resumen.pagos` e imprimir método, referencia y monto |
| Ticket (`RenderCustomerTicket`) | Muestra un solo `PAGO <método>` | Mostrar **PAGO MIXTO** con desglose por método y total |
| Corte de caja / reportes | Suma por filas de `pagos` agrupando por `metodo_pago` | Leer `pago_detalles` para separar efectivo/tarjeta; definir si el detalle se muestra por pedido o por línea de pago |
| Portal (`PortalSnapshotRegistrar` / `PortalFiscalService`) | Envía un único `metodo_pago` y calcula totales desde `pedido->pago` | Enviar desglose de pagos en el snapshot y ajustar el portal para mostrarlo |

#### Pendientes menores a definir antes de implementar
- **Tarjeta débito vs. crédito (CAT-017):** hoy el POS mapea `TARJETA → 02` (Débito). Confirmar si se mantiene `02` o si se distingue `02` (débito) / `03` (crédito).
- **Referencia del pago:** el manual tiene dos cláusulas que no encajan (pág. 105 exige referencia para condición `1`/`3` en FE/CCFE/FEXE/FSEE; la descripción del campo 156 permite `null` si la forma de pago es “Billetes y Monedas” en FE/CCFE/FEXE/FSEE/CDE). Dejar abierto el tratamiento del efectivo `01` y validar el comportamiento de Hacienda en prueba controlada/sandbox; enviar la referencia real del datáfono cuando exista.
- **Ticket y portal:** confirmar formato exacto del desglose (`EFECTIVO $3.52` + `TARJETA $5.48`).

### REQ-EX-21 · Códigos geográficos actualizados en el formulario CCF (18/12/2026) — ✅ Implementado 20/12/2026

- **Solicitud textual del cliente:**
  > *"Buenas noches. Para esta semana voy a necesitar que me ayude con los códigos actualizados de los departamentos y municipios".*
  > El ajuste solicitado es para el formulario de creación del CCF, donde departamento, municipio y distrito todavía se escriben manualmente.
- **Estado:** ✅ Implementado y verificado en `Boomwalos-POS` (20/12/2026), con aprobación del cliente.

#### Alcance implementado

- Aplicado únicamente al **modal CCF usado al cobrar desde `ChargeOrder`** (`app/Filament/Pages/Pos/ChargeOrder.php` y `resources/views/filament/admin/pages/pos/charge-order.blade.php`).
- Los tres campos de texto se sustituyeron por selects Livewire dependientes departamento → municipio → distrito (`wire:model.live`), con etiquetas `código — nombre` y códigos de dos caracteres como valores. Municipio y distrito quedan deshabilitados hasta tener el padre seleccionado; al cambiar un padre se limpian los descendientes (`updated()`).
- `guardarDatosCcf()` valida la combinación jerárquica completa contra `CatalogoGeoMh`, con mensaje específico por nivel (CAT-012, CAT-013, CAT-008). `charge()` agrega una validación defensiva para no transmitir combinaciones incompletas o fuera de catálogo.
- **Contribuyentes frecuentes legados:** al seleccionar un frecuente o abrir el modal se aplica `CatalogoGeoMh::depurar()`, que conserva el primer nivel válido y limpia desde el primer nivel inválido hacia abajo (departamento inválido → limpia los tres; municipio inválido → conserva departamento y limpia municipio + distrito; distrito inválido → conserva departamento y municipio y limpia distrito), conservando NIT/NRC/nombre/dirección/teléfono/correo y mostrando un aviso.
- **Payload y persistencia:** se mantienen `emptyCcf()` y la estructura del payload; `cliente.departamento`, `cliente.municipio` y `cliente.distrito` siguen enviándose como códigos de dos caracteres.
- Fuera de alcance, sin cambios: modal de invalidación `01 → CCF`, Portal, ApiFact, pagos mixtos (`REQ-EX-20`), impresión, borradores y estados de pedido.

#### Decisión de alcance sobre el caso `00`

`fe-ccf-v4.json` exige `receptor.nit` como cadena y `receptor.nrc` como propiedad (admite nulo), y sus campos geográficos son cadenas sin enum ni patrón; el esquema **no excluye explícitamente** `00`. Por **decisión de alcance del producto**, el modal CCF del POS atiende únicamente receptores nacionales y no ofrece `00` en los selects; `guardarDatosCcf()` y `charge()` lo rechazan con un mensaje explícito. El catálogo conserva `00/00/00` con `extranjero: true` para fidelidad y reutilización futura.

#### Evidencia y versionado

- **Copia canónica oficial:** `docs/evidencia/catalogos-mh/catalogos-facturacion-electronica-2026-07-01.xlsx` (92,223 bytes, SHA-256 `e86d7edc503d876564cd2bf9b251fb100f838199330c0c513048f4075669b2c6`), publicada en el índice del MH con fecha 2026-07-01.
- **Versión:** la portada interna del libro dice **V 1.1**, mientras el slug de descarga dice `version-1-2`; no se afirma que el archivo declare ser v1.2. El JSON guarda por separado `version_interna: "1.1"`, `version_slug: "1.2"` y `fecha_publicacion: "2026-07-01"`; la UI muestra “Catálogo MH publicado el 01/07/2026”.
- **Fuente oficial:** [MH — Información técnica y funcional](https://factura.gob.sv/informacion-tecnica-y-funcional/), catálogo “Catálogos – Facturación Electrónica”. Detalle completo de URLs, hashes, licencia auxiliar y conteos por departamento en `docs/evidencia/catalogos-mh/README.md`.
- **Verificación de la jerarquía:** el XLSX confirma 14 departamentos, 44 municipios y 262 distritos (+ `00` en cada catálogo), pero CAT-008 no contiene la relación distrito → municipio. La agrupación se tomó del dataset auxiliar vendorizado (`fuente-auxiliar-catalogo-geo-dte-v2.json`, PDDL 1.0, SHA-256 `7b02ea3c2613898d8233affedd6cc8b9c9fb487870edd0050079b1e682643fc8`) y se contrastó visualmente contra el **Anexo 1 del Manual Funcional MH 2026** (`700-DGII-MN-2026-010.pdf`, páginas 9–14, documento sin capa de texto): coinciden los 14/44/262 por código y pertenencia. Se corrigió el intercambio de Cabañas del auxiliar: `09/10 = Cabañas Este` (`02,05,06,08,09`) y `09/11 = Cabañas Oeste` (`01,03,04,07`).
- **Verificación reproducible:** `php artisan catalogo:geo:verificar` (`app/Console/Commands/CatalogoGeoVerificar.php`) valida el SHA-256 del XLSX, del PDF del Manual Funcional y de la transcripción íntegra del Anexo 1 (`anexo1-manual-700-DGII-MN-2026-010.json`, 14 departamentos / 44 municipios / 262 distritos con página del manual), lee el XLSX con `ZipArchive` + `SimpleXML`, reconstruye los bloques por departamento, compara códigos exactos y nombres normalizados o con las listas versionadas de **51 alias** contra el XLSX y **37 alias** contra el manual (`resources/catalogos/cat-geo-mh-2026-07-01-verificacion.json`), valida la pertenencia completa distrito → municipio y comprueba Cabañas y las combinaciones explícitas. Resultado al 20/12/2026: en verde.
- **Contribuyentes frecuentes:** al guardar el CCF se actualiza el frecuente seleccionado con los códigos vigentes (y el NIT normalizado); si se desmarca “Guardar en contribuyentes frecuentes”, el registro legado se conserva. Si se intenta cambiar el NIT del frecuente seleccionado por otro ya registrado en el mismo establecimiento (comparando el NIT normalizado a dígitos, aunque el registro existente sea legado con formato), el guardado se rechaza con un error de validación en el modal y no se modifica ninguna de las dos filas.

#### Archivos y pruebas

- `resources/catalogos/cat-geo-mh-2026-07-01.json`: catálogo departamento → municipios → distritos con metadatos de fuente, versión y hashes; `00/00/00` marcado `extranjero: true`.
- `app/Support/CatalogoGeoMh.php`: `departamentos()`, `municipios($dep)`, `distritos($dep,$mun)`, `existe($dep,$mun,$dis,$incluirExtranjero)`, `depurar($dep,$mun,$dis)`, `version()`, `etiqueta()`.
- `tests/Unit/CatalogoGeoMhTest.php`: cardinalidades 14/44/262, exclusión de `00`, `06/23/14` válido, `06/14/14` y `06/23/01` inválidos, Cabañas `09/10/06` y `09/11/03` válidos con `09/10/03` y `09/11/06` inválidos, `depurar()` por nivel, comando de verificación en verde y rechazo de transcripción alterada (hash y jerarquía).
- `tests/Feature/Pos/ChargeOrderFiscalUiTest.php`: selects dependientes y limpieza de descendientes, rechazo de combinaciones inválidas y de `00`, guardado válido de `06/23/14` y de `09/10/06` (Cabañas), saneamiento de frecuentes legados por departamento/municipio/distrito sin transmitir códigos inválidos, corrección persistente del frecuente seleccionado, conservación al desmarcar el guardado y rechazo de NIT duplicado en el mismo establecimiento.
- `PortalQrTest` e `InvalidacionCcfTest` usan `06/23/14` y se mantienen como regresión.

#### Seguimientos fuera de alcance

- Revisar posteriormente el formulario `VentaFiscalPosResource` de invalidación `01 → CCF`, que todavía permite texto libre.
- Confirmar el flujo completo en ApiFact: `DteTranslatorService::normalizeMunicipio()` conserva códigos de dos dígitos, pero para un nombre que no sea código usa el fallback `14`. El POS actual envía el código, así que este fallback no invalida el alcance propuesto; sí debe corregirse antes de depender de nombres enviados por el Portal.
- El Portal mantiene municipio en texto libre y requiere un cambio independiente para usar códigos vigentes de municipio y distrito.

### REQ-EX-22 · Actividad económica CAT-019 del receptor en el modal CCF (20/12/2026) — ✅ Implementado 20/12/2026

- **Estado:** ✅ Implementado, commiteado (`19c0136`) y desplegado en `POS-NUEVO` (20–21/12/2026), incluyendo navegación por teclado (`↑`/`↓`/`Enter`/`Escape`) y semántica ARIA de combobox/listbox, más las tres precisiones acordadas: conservar las dos regresiones de NIT duplicado de `REQ-EX-21`, aclarar en la ayuda que la selección confirma pertenencia a CAT-019 pero no correspondencia con el NRC, y validar dentro de `CobroService::validateCcfReceptor()` sin cambiar su firma (ya se invoca solo en la rama DTE-03).
- **Solicitud del cliente:**
  > *"Asimismo, deberíamos hacer lo mismo que hicimos con departamentos, municipio y distrito con el código de actividad y la descripción de la actividad."*
- **Alcance:** únicamente los campos `codActividad` y `descActividad` del receptor en el modal CCF de cobro (`ChargeOrder`). Incluye la validación defensiva en `guardarDatosCcf()`, en `charge()` y en `CobroService::validateCcfReceptor()` cuando `tipo_dte = '03'`. **Fuera de alcance, sin cambios:** actividad del emisor, impresoras, invalidación `01 → CCF`, Portal, ApiFact, `REQ-EX-20`, rama de factura `01`, esquema del DTE y migraciones de BD.

#### Fuente y resumen verificado de CAT-019

Fuente: pestaña `CAT-019 Código de Actividad Económica` del XLSX oficial ya versionado en `docs/evidencia/catalogos-mh/catalogos-facturacion-electronica-2026-07-01.xlsx` (SHA-256 `e86d7edc…`, 92,223 bytes). Se verificó que contiene:

- **774 códigos únicos**, todos de **5 dígitos** y sin duplicados; **79 códigos inician con cero**.
- **111 filas de encabezado de grupo** sin código (aparte de la fila de encabezados de columnas) que no son actividades y deben ignorarse.
- Descripciones de **5 a 144 caracteres** (caben en `descActividad` del esquema `fe-ccf-v4.json`, `maxLength: 150`, y en la columna `desc_actividad`).

Referencia funcional: Manual Funcional MH, campos del receptor, página 44 (`https://transparencia.mh.gob.sv/downloads/pdf/700-DGII-MN-2023-002.pdf#page=44`): la actividad del receptor debe corresponder a una actividad registrada según su NRC y la descripción debe describir esa actividad.

#### Criterios aprobados

1. **Catálogo local versionado:** generar un JSON estático de CAT-019 como **lista de objetos** `[{codigo: "01111", nombre: "..."}]`, conservando códigos como texto y sin pérdida de ceros iniciales; verificar hash y conteos contra el XLSX de forma reproducible (extractor específico para CAT-019, sin leer el XLSX en cada request).
2. **UX de búsqueda:** reemplazar los dos inputs de texto libre por un buscador con resultados seleccionables por **código o descripción** (sin distinguir mayúsculas ni acentos), con lista acotada de resultados y navegación por teclado. No usar un desplegable nativo de 774 opciones.
3. **Selección conjunta:** elegir una actividad completa `codActividad` y `descActividad` de forma atómica; el servidor valida que la pareja coincida exactamente con CAT-019 antes de guardar y de cobrar.
4. **Presentación responsable:** mostrar la actividad seleccionada como una **opción del catálogo MH**, no como confirmación de que corresponde al NRC del receptor; el catálogo ayuda a seleccionar y estandarizar, pero la correspondencia con el contribuyente es responsabilidad del operador/contribuyente.
5. **Frecuentes legados — código inexistente:** avisar y bloquear guardado/cobro hasta seleccionar una actividad válida.
6. **Frecuentes legados — descripción distinta con código válido:** mostrar aviso y **proponer** la descripción oficial; la corrección requiere acción explícita del operador y nunca se reescribe la descripción guardada en silencio. Persistir solo cuando “Guardar en contribuyentes frecuentes” esté marcado; si está desmarcado, conservar el registro legado.
7. **Validación defensiva:** `CobroService::validateCcfReceptor()` valida CAT-019 únicamente para `tipo_dte = '03'`, sin afectar el flujo normal de factura `01`.
8. **Conteo agregado como primer paso:** antes de implementar, consultar en producción (solo lectura) `contribuyentes_frecuentes` agrupado por `cod_actividad` y `desc_actividad` con conteos, **sin exponer NIT, NRC, nombres, correos, teléfonos, direcciones, IDs ni nombres de establecimientos**. Con esa salida se estima cuántos frecuentes tienen coincidencia exacta, descripción distinta o código inexistente frente a CAT-019.
9. **Pruebas a incluir:** código con cero inicial (`01111`), búsqueda sin acentos, selección conjunta, código inexistente, descripción legada distinta sin reescritura silenciosa, persistencia/no persistencia en frecuentes, rechazo defensivo en cobros CCF y no afectación de factura `01`.

#### Conteo agregado en producción (solo lectura)

Consulta agregada por `cod_actividad` y `desc_actividad` sobre `contribuyentes_frecuentes`, sin exponer datos personales ni nombres de establecimientos: **2 frecuentes** en total.

- `56101 / RESTAURANTES`: código existente; la descripción solo difiere en mayúsculas de la oficial `Restaurantes`.
- `56101 / CONSTRUCCION DE EDIFICIOS RESIDENCIALES`: código existente con descripción incoherente; requiere corrección explícita.
- **0** frecuentes con código inexistente. No se realizó backfill ni se modificó producción.

#### Alcance implementado

- **Catálogo local versionado:** `resources/catalogos/cat-actividad-mh-2026-07-01.json` (100,919 bytes; SHA-256 `21023cc1e648efb00a9c2eff48a3800bb93097afcacd856068c60d37f119aff5`) como lista JSON `actividades: [{codigo, nombre}]` en orden oficial, con códigos de 5 dígitos como texto (conserva los 79 ceros iniciales), 774 actividades únicas y 111 filas de grupo descartadas. La etiqueta de versión es `Catálogo MH CAT-019 publicado el 01/07/2026` (fecha de publicación del XLSX).
- **Soporte:** `app/Support/CatalogoActividadMh.php` (`actividades()`, `buscar()` por tokens en código/descripción sin distinguir mayúsculas ni acentos con límite de 40 resultados, `coincidencias()`, `existe()`, `descripcion()`, `esOficial()` exacta, `validar()`, `etiqueta()`, `version()`).
- **Verificación reproducible:** `php artisan catalogo:actividad:verificar` (`app/Console/Commands/CatalogoActividadVerificar.php`) valida SHA-256, tamaño del XLSX, extrae el bloque CAT-019, comprueba 774/79/111 y longitudes 5–144, exige coincidencia exacta y en el mismo orden de la lista JSON, y valida la API de `CatalogoActividadMh`. Resultado al 20/12/2026: en verde.
- **UI del modal CCF (`charge-order.blade.php`):** se reemplazaron los dos inputs de texto libre por una tarjeta de actividad seleccionada con botón “Cambiar” y un buscador (`wire:model.live.debounce.200ms="busquedaActividad"`) con semántica ARIA (`role="combobox"`, `role="listbox"`, `aria-activedescendant`) y navegación completa por teclado (`↑`/`↓` para recorrer, `Enter` para seleccionar, `Escape` para cerrar la lista), sin `<select>` de 774 opciones. La nota de ayuda indica que seleccionar confirma que código y descripción pertenecen a CAT-019, **no** que correspondan al NRC del receptor.
- **Selección conjunta:** `seleccionarActividad()` asigna de forma atómica `codActividad` y `descActividad` oficiales; un código inexistente se rechaza sin modificar la pareja. `guardarDatosCcf()` y la rama `tipoDte === '03'` de `charge()` validan la pareja con `CatalogoActividadMh::validar()` antes de geografía y de invocar el cobro.
- **Frecuentes legados:** `seleccionarContribuyente()`, `abrirModalCcf()` y los cambios de departamento/municipio ejecutan la depuración de actividad: código inexistente avisa, limpia código y descripción y bloquea guardar/cobrar; descripción distinta con código válido avisa con la descripción oficial propuesta y muestra el botón “Aplicar descripción oficial”, sin reescribir en silencio. La persistencia del frecuente solo ocurre si “Guardar en contribuyentes frecuentes” está marcado; si se desmarca, el registro legado se conserva intacto (comportamiento cubierto por prueba).
- **Validación defensiva:** `CobroService::validateCcfReceptor()` sustituye la regex de formato por `CatalogoActividadMh::validar()`; conserva su firma y solo se ejecuta en la rama DTE-03, sin afectar la factura `01`.
- **Regresiones `REQ-EX-21`:** se conservan sin cambios las pruebas de rechazo de NIT duplicado normalizado (`test_guardar_ccf_rechaza_cambiar_el_nit_a_uno_ya_registrado_aunque_el_existente_sea_legado_con_formato` y `test_guardar_ccf_rechaza_cambiar_el_nit_a_uno_que_choca_con_la_restriccion_unica`).
- **Esquema y migraciones:** sin cambios; `emptyCcf()` y la estructura del payload se mantienen.

#### Archivos y pruebas

- `app/Support/CatalogoActividadMh.php`, `app/Console/Commands/CatalogoActividadVerificar.php`, `resources/catalogos/cat-actividad-mh-2026-07-01.json`.
- `app/Filament/Pages/Pos/ChargeOrder.php`, `resources/views/filament/admin/pages/pos/charge-order.blade.php`, `resources/css/filament/admin/theme.css`.
- `app/Services/CobroService.php`.
- `tests/Unit/CatalogoActividadMhTest.php`: comando verificador en verde, 774 actividades con orden y ceros iniciales, búsqueda normalizada por acentos/mayúsculas, validación exacta de la pareja y fallo del verificador ante catálogo alterado.
- `tests/Feature/Pos/ChargeOrderFiscalUiTest.php`: búsqueda y selección atómica (`62010`, `01111`), rechazo de código inexistente al guardar y cobrar, legado con descripción distinta con aviso y corrección explícita sin reescritura silenciosa, persistencia condicionada del frecuente, código inexistente en frecuente que se limpia y bloquea, conservación de cero inicial en BD y payload, y regresiones de NIT duplicado.
- `tests/Feature/Fiscal/AlertarPlazosContingenciaTest.php`: rechazo defensivo en `CobroService` de código inexistente y descripción no oficial, más validación de distrito.
- Fixtures CCF actualizados a parejas oficiales en `tests/Feature/Pos/ChargeOrderFiscalUiTest.php`, `tests/Feature/Fiscal/FacturacionAutomaticaConsumidorFinalTest.php`, `tests/Feature/Fiscal/InvalidacionCcfTest.php` y `tests/Feature/Fiscal/AlertarPlazosContingenciaTest.php`.
- Evidencia y detalle del XLSX en `docs/evidencia/catalogos-mh/README.md`.

---

## 3. Detalle Técnico de `REQ-EX-13` y `REQ-EX-14` (Implementados en `f09688a`)

---

### REQ-EX-13 · Nuevo formato de comandas por área (estilo sistema anterior)

- **Fecha de solicitud:** 16/12/2026
- **Estado:** ✅ Implementado y verificado (`f09688a`)
- **Solicitud textual del cliente:**
  > *"Lo otro necesito que cambien el formato de comandas de cada área."*
  > Mostrar el área, qué mesero tomó la orden, el cliente y con el diseño de la comanda de referencia entregada por el local.

#### Formato objetivo (según fotografía de referencia del local)
```text
COMANDA A COCINA
14/12/2026 20:07
MESA : B-16
ORDEN : 446291
PERSONAS : 1
MESERO : YAMILETH
CLIENTE : RAMON MARTINEZ
<----------------------->
-------------------------
2   BURRITO DE RES
1   CHICHARRON 10 ONZ
1   CUAJADA SALVADOREÑA
<---Última Línea--->
```

#### Comparación vs. formato actual (`RenderKitchenComanda.php`)
| Dato | Hoy en `Boomwalos-POS` | Nuevo formato solicitado |
| :--- | :--- | :--- |
| Título de área | `COMANDA - COCINA` (debajo del nombre del local) | `COMANDA A COCINA` / `COMANDA A PUPUSAS` / `COMANDA A BAR` (primera línea destacada) |
| Fecha y hora | `Fecha: 16/12/2026 17:50` | `14/12/2026 20:07` (sin prefijo, justo debajo del título) |
| Destino | `MESA B-16` o `PARA LLEVAR · MOSTRADOR` | `MESA : B-16` (o `PARA LLEVAR : MOSTRADOR` / `LLEVAR` si es para llevar) |
| Número de orden | `Pedido: 28` | `ORDEN : 28` (o número de seguimiento / código corto) |
| Personas | ❌ No existe en BD ni en UI | `PERSONAS : 1` (requiere definir si se captura campo opcional `cantidad_personas` en `pedidos` o si se omite cuando no aplica) |
| Mesero | ❌ No se imprime en comanda | `MESERO : YAMILETH` (nombre del usuario autenticado que tomó/envió la orden, en mayúsculas) |
| Cliente | ❌ No se imprime en comanda | `CLIENTE : RAMON MARTINEZ` (desde `pedidos.nombre_cliente`, en mayúsculas; omitir o mostrar `PUBLICO GENERAL` si viene vacío) |
| Separador | `--------------------------------` | `<----------------------->` seguido de línea `-------------------------` |
| Productos | `2 x Burrito de Res` | `2   BURRITO DE RES` (cantidad alineada a la izquierda + nombre en MAYÚSCULAS; conservando debajo `Masa:`, detalle de combos y `* notas de cocina`) |
| Cierre | `--------------------------------` + footer comercial | `<---Última Línea--->` |

#### Archivos impactados estimados
- `app/Application/Printing/RenderKitchenComanda.php` (y `EscPosPrintService.php` si se ajusta negrita/tamaño de encabezado y `<---Última Línea--->`).
- Si se aprueba capturar `PERSONAS`: nueva migración `cantidad_personas` en `pedidos`, campo rápido en `OrderEntry` / `TableSelection` (opcional con default `1` en mesas).
- Comanda de anulación post-comanda (revisar si mantiene el mismo encabezado con `ANULACION A <ÁREA>`).
- Pruebas unitarias/feature de comandas (`ComandaAreaDispatchTest`, `PosTicketDemoTest`, etc.).

---

### REQ-EX-14 · Múltiples cuentas en mesa ocupada + Separar cuenta en caja (*Split Bill*)

- **Fecha de solicitud:** 16/12/2026
- **Estado:** ✅ Implementado y verificado (`f09688a`)
- **Solicitud textual del cliente:**
  > *"La opción de crear nueva cuenta en la misma mesa ocupada. Ya que hay clientes que piden para llevar pero cuentas separadas, y a veces piden que se las separen acá en caja."*

Este requerimiento abarca **dos flujos reales distintos** que se complementan:

#### Flujo A — Crear nueva cuenta en una mesa ya ocupada (al tomar el pedido)
- **Caso de uso:** Una mesa (ej. `B-16`) ya está ocupada con la cuenta de Ramón, y otra persona de la misma mesa pide su consumo aparte o pide un pedido **para llevar** en una cuenta independiente.
- **Cómo funciona hoy (limitación):**
  - En `TableSelection::selectTable()`, al tocar una mesa ocupada redirige automáticamente al único pedido abierto (`$mesa->pedidos->first()`).
  - `PedidoService` y `CobroService` asumen una relación 1 mesa ↔ 1 pedido abierto y marcan la mesa como `LIBRE` apenas se cobra o cancela ese pedido.
- **Cómo debe quedar:**
  1. Una misma mesa ocupada puede tener **N cuentas abiertas simultáneas** (ej. `Mesa B-16 · Cuenta #1 (Ramón)` y `Mesa B-16 · Cuenta #2 (Para llevar / Ana)`).
  2. Al tocar una mesa ocupada en `TableSelection`:
     - Si tiene **1 o más cuentas**, mostrar un **modal / selector rápido de cuentas de la mesa** con:
       - Lista de cuentas abiertas de esa mesa (código, cliente, estado `Abierta` / `En cobro`, total) para entrar a cualquiera con 1 toque.
       - Botón **`+ Nueva cuenta en esta mesa`** (permitiendo elegir si es consumo en **Mesa** —con propina 10 %— o **Para llevar** vinculado a esa mesa —sin propina—).
  3. La tarjeta de la mesa en el mapa muestra un badge con el número de cuentas activas cuando hay más de una (ej. `2 cuentas`).
  4. **Regla de liberación de mesa:** la mesa solo vuelve a estado `LIBRE` cuando **todas** sus cuentas abiertas hayan sido cobradas o canceladas (nunca antes).
  5. En **comandas** (`REQ-EX-13`), cada cuenta imprime su propio `ORDEN :` y `CLIENTE :` (y si es para llevar, etiqueta `PARA LLEVAR`), así cocina distingue perfectamente qué plato va a qué cuenta de la mesa `B-16`.

#### Flujo B — Separar una cuenta existente al llegar a caja (*Split Bill*)
- **Caso de uso:** Una familia o grupo ordenó todo junto en una sola cuenta (`Mesa B-16`), ya se envió a cocina y consumieron; al llegar a pagar en caja piden *"cóbrame estos productos aparte y el resto en otra cuenta"*.
- **Cómo debe quedar:**
  1. Botón **`Separar cuenta`** disponible en la pantalla de **Cobro (`ChargeOrder`)** (y opcionalmente en `OrderEntry`) **antes de cobrar**, solo cuando la cuenta tiene más de 1 unidad total de productos activos.
  2. Al abrir **`Separar cuenta`**, aparece un modal táctil (compatible con `1024×768`) con todas las líneas activas de la cuenta y controles `-` / `+` / `Todo` para seleccionar exactamente **qué productos y cuántas unidades** se mueven a la nueva cuenta (ej. si habían pedido `3x Pupusa revuelta`, poder mover `1` a la nueva cuenta y dejar `2` en la original).
  3. Opcionalmente ingresar el **nombre del cliente** de la nueva cuenta separada.
  4. Al confirmar la separación (dentro de una transacción atómica `DB::transaction`):
     - Se crea un **nuevo pedido** en la misma mesa (o como cuenta independiente en estado `PENDIENTE_COBRO`, heredando sucursal, mesa y configuración de propina).
     - Las unidades elegidas se mueven al nuevo pedido **conservando su estado de ya enviadas a cocina** (NO se vuelve a imprimir ninguna comanda en cocina/pupusas/bar).
     - Si la línea tenía cantidad parcial (ej. `3 → 2 + 1`), se descuenta `1` de la línea original y se crea la línea de `1` en la cuenta nueva conservando exactamente su `precio_unitario`, `configuracion_producto` (masa), `seleccion_combo` y notas.
     - Se **recalculan subtotales, propina y descuentos** en ambas cuentas (si la cuenta original tenía descuento fijo en dólares, se valida o recalcula para que no exceda el nuevo subtotal).
     - Se registra auditoría (`cuenta_separada`) vinculando `pedido_origen_id` y `pedido_destino_id` con el usuario que la separó.
  5. **Facturación electrónica (DTE) limpia y 100 % legal ante Hacienda:**
     - Como cada cuenta resultante es un `Pedido` independiente, **cada persona recibe su propio Comprobante de pago y su propio DTE-01 (o CCF-03)** por exactamente lo que pagó, con su propio método de pago (uno puede pagar en efectivo y el otro con tarjeta), su propio correo y su propia propina.
     - Si quieren volver a cobrar la cuenta restante, aparece automáticamente en la misma mesa / lista de pedidos pendientes de cobro (y al cobrar la cuenta separada podemos ofrecer botón directo **"Cobrar cuenta restante de Mesa B-16"**).

#### Complejidad y alcance técnico de `REQ-EX-14`
- **Impacto:** Alto (toca el ciclo de vida de mesas, `PedidoService`, `CobroService`, `TableSelection`, `OrderEntry`, `ChargeOrder`, `ListaPedidos`, cálculo de propina/descuentos, auditoría y suite de pruebas).
- **No afecta a `ST_ApiFact` ni a `Boomwalos-Portal`:** ambos ya operan por `Pedido` / `tracking` individual, por lo que cada cuenta separada genera su propio DTE y tracking de forma transparente.

---

## 4. Decisiones Cerradas para `REQ-EX-13` y `REQ-EX-14`

| # | Extra | Decisión cerrada |
| :-: | :--- | :--- |
| **1** | `REQ-EX-13` | Se omite la línea `PERSONAS :` para no agregar pasos al mesero en horas pico. |
| **2** | `REQ-EX-13` | `ORDEN :` usa `codigo_corto` diario del POS para mantener consistencia con cocina, pre-cuenta y caja. |
| **3** | `REQ-EX-13` | `CLIENTE :` se imprime solo si el pedido tiene nombre de cliente; si viene vacío, se omite. |
| **4** | `REQ-EX-14` | Cualquier cajero/mesero puede separar una cuenta en caja sin PIN de administrador (queda auditado en `cuenta_separada` / `cuenta_creada_por_separacion`). |
| **5** | `REQ-EX-14` | Separación exclusivamente por productos y cantidades (cada cuenta resultante genera su propio DTE-01 / CCF-03 con ítems reales ante Hacienda). |

---

## 5. Hito de Validación en Producción Real (17/12/2026)

- **Primer día oficial de facturación electrónica en vivo** en Los Boomwalos (`AMBIENTE: PRODUCCIÓN`):
  - **Hacienda (`MH`) validó y selló DTE-01 con propina no gravada (Art. 49 Ley IVA):** comprobado en consulta pública oficial (`DTE-01-M001P001-000000000000012`, `Monto Total de la Operación: \$16.50`, `Total Valores no Afectos: \$1.65`, `Total de Operación: \$18.15`, `Transmitido Satisfactoriamente`, `Documento ajustado: NO`). Cierra definitivamente la validación pendiente `M3`.
  - **Correo DTE en vivo:** entrega real confirmada (`EMAIL_SENT`) con nueva plantilla compatible con Gmail/Outlook y ambos adjuntos canónicos (`<codigoGeneracion>.pdf` + `<codigoGeneracion>.json`).
  - **Hardware de impresión:** ticketeras físicas de Cocina, Bar y Recibos (`\\POS-NUEVO\RECIBOS`) confirmadas imprimiendo en papel.
  - **Nota operativa confirmada:** el cobro con **Tarjeta en Mostrador / Para llevar** ya está disponible en la columna derecha de `OrderEntry` (pestaña `Tarjeta` → `Datáfono aprobado` → `COBRAR`, y también en el botón `Descuento / CCF / Correo`).

---

## 6. Historial de Actualizaciones del Documento

| Fecha | Cambio |
| :--- | :--- |
| 16/12/2026 | Creación del registro formal: consolidados 12 extras ya entregados (`REQ-EX-01` a `REQ-EX-12`) + documentados `REQ-EX-13` y `REQ-EX-14`. |
| 16/12/2026 | Cerradas las 5 decisiones e implementados y verificados `REQ-EX-13` y `REQ-EX-14` en `Boomwalos-POS` (commit `f09688a`; 55/55 pruebas en verde + Pint limpio). |
| 16/12/2026 | Centrado fijo de modales (`d6cb908`) y distintivo visual en cobro, mesas y pedidos para cuentas separadas (`748ef8e`, columna `pedidos.pedido_origen_id`). |
| 17/12/2026 | Implementado y verificado `REQ-EX-15` (comentarios táctiles por producto y por orden para comandas de Cocina, Pupusas y Bar, commit `600d4a5`, columna `pedidos.comentario_cocina`). |
| 17/12/2026 | Registrados `REQ-EX-16` (3 encargados doble rol), `REQ-EX-17` (ticketera USB dedicada `RECIBOS`), `REQ-EX-18` (correo DTE en producción + PDF garantizado + plantilla Gmail `6ae4f0a`), `REQ-EX-19` (categorías `Desayunos` y `Postres`) y validación en producción real con Hacienda (`DTE-01-...012` con propina sellado). |
| 18/12/2026 | Documentado `REQ-EX-20` (**pago mixto efectivo + tarjeta**): decisiones confirmadas (un solo cobro, efectivo a aplicar, solo en cobro, portal con desglose). Validación contra el Manual Oficial MH (validaciones pág. 105, campos 153–156; definición del campo 156 en pág. 73–74) y esquemas `fe-f-v2`/`fe-ccf-v4`: `pagos` es arreglo sin límite efectivo de cantidad (`maxLength: 3` está en `pagos.items` objeto y no aplica), suma = total, `condicionOperacion = 1`, referencia máx. 50. Queda **abierto** el criterio de referencia del efectivo `01` por contradicción entre pág. 105 y la definición del campo 156 (se valida con prueba controlada). Se ajusta el modelo recomendado a **pago agregado único por pedido + tabla `pago_detalles`** con lectura compatible con históricos sin backfill obligatorio (`UNION ALL` excluyendo pagos con detalles). Sin cambios de código en esta fase. |
| 18/12/2026 | Registrado `REQ-EX-21` (**dropdowns geográficos dependientes para el modal CCF de cobro**), pendiente de aprobación e implementación; se documentan fuente MH, verificación de `06/23/14` y Cabañas `10/11`, normalización de frecuentes legados y seguimientos separados para invalidación, ApiFact y Portal. Sin cambios de código. |
| 20/12/2026 | **Implementado y verificado `REQ-EX-21`** en `Boomwalos-POS`: catálogo `resources/catalogos/cat-geo-mh-2026-07-01.json` con evidencia oficial en `docs/evidencia/catalogos-mh/` (XLSX 92,223 bytes, SHA-256 `e86d7edc…`; portada V 1.1 / slug v1.2), `CatalogoGeoMh`, comando `catalogo:geo:verificar` en verde (14/44/262 + `00`, 51 alias versionados, Cabañas `09/10` Este y `09/11` Oeste), selects dependientes en el modal CCF de `ChargeOrder`, validación jerárquica, exclusión de `00` como decisión de alcance del producto y saneamiento de frecuentes legados con aviso. Pruebas unitarias y feature dirigidas en verde. `REQ-EX-20` sigue pendiente. |
| 20/12/2026 | Registrado `REQ-EX-22` (**buscador y validación de actividad económica CAT-019 del receptor en el modal CCF**) como pendiente, sin implementar: catálogo local versionado de 774 códigos (79 con cero inicial, 111 filas de grupo a ignorar), búsqueda por código/descripción, selección conjunta, validación defensiva en cobros CCF (`tipo_dte = '03'`) y tratamiento explícito de frecuentes legados sin reescritura silenciosa. El conteo agregado de frecuentes en producción es el primer paso y la actividad se presenta como opción del catálogo, no como confirmación de correspondencia con el NRC. Sin cambios de código. |
| 20/12/2026 | **Implementado y verificado localmente `REQ-EX-22`** en `Boomwalos-POS` (sin commit, push ni despliegue): catálogo `resources/catalogos/cat-actividad-mh-2026-07-01.json` (774 actividades, 79 ceros iniciales, 111 grupos ignorados; 100,919 bytes; SHA-256 `21023cc1…`), `CatalogoActividadMh`, comando `catalogo:actividad:verificar` en verde, buscador y selección atómica CAT-019 en el modal CCF con nota de que no confirma correspondencia con el NRC, aviso con propuesta oficial y corrección explícita para legados sin reescritura silenciosa, limpieza y bloqueo ante código inexistente, validación defensiva en `CobroService::validateCcfReceptor()` solo DTE-03 y conservación del legado si no se guarda el frecuente. Conteo producción: 2 frecuentes (descripción solo en mayúsculas / descripción incoherente) y 0 con código inexistente; sin backfill. Regresiones `REQ-EX-21` de NIT duplicado conservadas. Pruebas unitarias, de `tests/Feature/Pos` y fiscales dirigidas en verde; suite completa con única falla ajena conocida `PosFlowConfigurationTest::test_counter_payment_prints_only_lines_not_sent_before`. |
