# Cambios desplegados sin auditoría de Gemini 4 Argon (excepción D-38)

Mientras no haya cuota de Argon, los cambios de lógica de negocio se despliegan con la
suite en verde y se anotan aquí para la auditoría de repaso cuando Argon vuelva.
No se audita con modelos menores (la independencia es el objetivo). Ver `CLAUDE.md` regla 4.

## 2026-12-05 — D-67: el alta de cliente regresaba id 0 (lastInsertId tras un SELECT)

Reportado por el dueño en producción real: un cliente recién creado quedaba en la auditoría
con `registro_id = 0`, aunque el cliente sí se guardó bien con su id real (298 en el caso
reportado). Reproducido de forma determinista en local (no es un problema exclusivo de la
base migrada): `backend/guardar-cliente.php` leía `$pdo->lastInsertId()` **después** de
`cliSoltarCandado()` (`SELECT RELEASE_LOCK(...)`), y esa consulta posterior reinicia a 0 el
id recordado por el driver de MySQL. Corregido capturando el id inmediatamente después del
`INSERT`. Prueba nueva: `tests/clientes_test.php` (D-67). Suite completa: 432/432.
**Punto a mirar con lupa:** revisé los demás usos de `lastInsertId()` en el backend que
comparten el patrón de candado (`cliCandado`/`cliSoltarCandado`) y ninguno tiene el mismo
problema de orden (`backend/lib/importar_helpers.php` ya capturaba el id antes de soltar el
candado al final del lote).

## 2026-12-01 — Corte a producción real + `schema.sql` no reflejaba las migraciones 017/018/024

Corte real de SIPCONS → Servidesk en `sipcons1_servidesk` (empresa 1), vía
`migrar_sipcons_a_servidesk.php` + `verificar_migracion.php` (✅ PASA, conteos exactos en
todas las tablas mapeadas). `master` corregido (`DEPLOYPATH` apuntaba a `apptest`, ahora
`/app`) y mergeado con `pruebas`. Suite completa: **431/431**.

**Hallazgo del dueño, confirmado con evidencia:** `database/schema.sql` **no incluía** las
migraciones 017 (`sucursal_id` en incidencias/padrón/ventas/cotizaciones + tablas
`cliente_sucursales` e `incidencia_equipos`), 018 (`clientes.limite_credito`,
`cobros.tipo`, `inventario_articulos.controla_serie`,
`inventario_movimientos.numero_serie`) y 024 (`inventario_articulos.moneda`/`tasa_iva`),
pese a que la convención del proyecto (`CLAUDE.md`/`DEPLOY.md`) dice que cada migración se
refleja ahí. Se corrigió `schema.sql` para incluirlas (verificado: 431/431 sigue en verde
cargando el esquema limpio). **Punto a mirar con lupa:** confirmar que ninguna otra
migración (001-026) tenga el mismo hueco — se revisaron manualmente 013-024 contra el
código real de cada migración; 025/026 se cancelan entre sí (D-66, revocada el mismo día).

## 2026-12-01 — Aviso de "qué hay de nuevo" (D-66, REVOCADA el mismo día) y atajo "Nuevo cliente" en Inicio

El tramo de D-66 descrito abajo **se revocó y revirtió por completo el mismo día**, tras la prueba en vivo
del dueño (ver `docs/REGLAS_NEGOCIO.md`, D-66 tachada). Código y esquema quedan idénticos a antes de D-66
(migración `026_revertir_novedades_usuario.sql` quita `usuarios.novedades_version`). Solo queda vigente el
atajo "Nuevo cliente" en Inicio y el arreglo de tema oscuro de "Mis métricas" — ninguno de los dos estaba
en duda. Nada que auditar aquí sobre D-66: ya no existe en el código. Suite completa tras revertir: 435/435
(el mismo conteo: D-66 agregaba y quitaba el mismo número de pruebas).

- **D-66:** nueva columna `usuarios.novedades_version` (migración 025) + `backend/lib/asistente_helpers.php`
  (`novedadesDisponible`, `novedadesPendientes`, `novedadesGuardar`) + `backend/asistente.php` (ahora también
  acepta `estado: 'novedades_vista'` y el GET regresa `novedades: bool`). Un usuario que ya conocía el sistema
  ve en Inicio (`scripts/asistente.js`, `iniciarNovedades`) un recorrido corto con lo que cambió; un usuario
  nuevo no (ya ve el onboarding completo de D-20). **Punto a mirar con lupa:** es solo lectura/UI, no toca
  permisos ni dinero; el riesgo real es de UX (que se sienta invasivo), por eso es explícitamente revertible.
- **Atajo "Nuevo cliente" en Inicio:** faltaba en el patrón ya existente (O-10) junto a "Nueva orden",
  "Nueva cotización" y "Nuevo artículo" — se agregó siguiendo el mismo patrón (`index.html` + `scripts/inicio.js`),
  sin tocar backend.

## 2026-12-01 — Revoca D-9 (D-64) + 3 bloqueantes P0 de la auditoría (D-65)

Trabajo hecho de forma desatendida a petición del dueño, mientras probaba en vivo el
ensayo de migración a producción. Suite completa: **431/431** en verde al cierre.

- **D-64 (revoca D-9):** el Técnico ve y edita TODAS las órdenes de la empresa, como un
  Administrador operativo. Decisión global, no configurable por empresa. 6 archivos de test
  reescritos invirtiendo cada aserción, verificando primero en el código que cada una
  realmente dependía de D-9 (un caso, S-9 en `seguridad2_test.php`, NO dependía y se dejó igual).
  **Punto a mirar con lupa:** confirmar que ningún flujo nuevo de Servidesk (fuera de los 15
  archivos backend revisados) tenga su propia copia de la lógica de D-9 sin pasar por
  `soloOrdenesPropias()`/`ordenVisiblePorId()`/`filtroOrdenesSesion()`/`filtrarOrdenesVisibles()`.
- **D-65 (3 P0 de la auditoría del 2026-11-30):**
  - P0-1: `finConceptosDeOrden` convierte USD→MXN con el tipo de cambio de Mi empresa; si no
    está configurado, excluye el concepto (no lo trata 1:1) y avisa (`usd_sin_convertir`).
  - P0-3: `cotDescuentosExcedidos` ahora también cuenta el descuento implícito de bajar
    `precio_unitario` sin declarar `descuento_pct`; `costo_unitario` de una partida existente
    solo se acepta de quien ve margen (`cotVeMargen()`).
  - P0-4: el tipo de cambio de una cotización ya no lo acepta el servidor del cliente; usa
    siempre el de Mi empresa (`$cfg['tipo_cambio']`).
  **Puntos a mirar con lupa:** P0-2 (restricción de cierre de "Ariana") y P0-5 (migración no
  deja la empresa en `demo`) de esa misma auditoría ya se resolvieron en el ensayo de
  migración (D-63 y el propio script). El resto de los hallazgos P1/P2/P3 del triage
  (`auditorias` — Artifact del 2026-11-30, no versionado en el repo) sigue pendiente de
  revisar con el dueño.

## 2026-11-28 — IVA, moneda y N/S en cotizaciones y órdenes (D-61)

Suite completa: **419/419** en verde al cierre.

- **`backend/lib/cotizaciones_helpers.php` · `cotCrearDesdeIncidencia`** — corrige un descuadre
  de dinero: "Cotizar lo aplicado" trataba los precios **congelados netos** como si incluyeran
  IVA (nuevo default `precios_incluyen_iva=1`) y les restaba el 16% (ej. $310 → $267.24). Ahora
  fuerza `precios_incluyen_iva=0` en ese camino: el IVA va por encima. Regresión introducida este
  ciclo por el trabajo de moneda/IVA; detectada al correr la suite completa (solo se habían corrido
  subconjuntos filtrados). Cubre: `tests/cobro_orden_test.php` H-10/D-51 y D-55 (×4).
- **IVA de cotización (#6 → D-61):** la cotización usa el IVA de Mi empresa, no el `tasa_iva` por
  artículo; este último aplica solo al cobro directo de OS. Test reconciliado: `INV-IVA-1` en
  `tests/cotizaciones_test.php`.
- **N/S opcional (#3a → D-61):** `invSeriesExigidas` acepta de 0 a `cantidad` series (sin repetir,
  no más que piezas). Test reconciliado: `D-45` en `tests/credito_series_test.php`.
- **N/S del encabezado de la OS (#2 → D-61):** retirado del detalle (se captura en "Equipos
  atendidos", D-41); `actualiza.php` ya no borra el histórico si el formulario no manda el campo
  (helper `incNumeroSerieAEscribir`). Test: `tests/numero_serie_orden_test.php`.
- **Migraciones 017 y 024:** corregido el choque de collation `#1267` en Hostinger (convierten
  ambos lados del `=` a utf8mb4 antes de comparar contra `information_schema`). Verificado en una
  BD con el default de Hostinger (`utf8_unicode_ci`).

**Puntos a mirar con lupa en el repaso de Argon:**
- El tipo de cambio de Mi empresa (`tipo_cambio=0` = sin configurar) al convertir USD→MXN en
  cotizaciones y en la valuación de inventario.
- Que ningún otro camino que construya cotizaciones desde precios congelados herede
  `precios_incluyen_iva=1` por error.

## 2026-11-29 — Migración 018, campo de tipo de cambio y renombre de concepto (D-62)

Suite completa: **419/419** en verde al cierre.

- **Migración 018 (`018_credito_series.sql`)** — mismo choque de collation `#1267` que 017/024:
  `servidesk_018_columna` comparaba `TABLE_NAME = CONCAT(p, tabla)` y `COLUMN_NAME = columna`
  (parámetros VARCHAR con la collation por defecto de la BD) contra `information_schema`
  (`utf8_general_ci`). En Hostinger (`utf8_unicode_ci`) `CALL servidesk_018()` reventaba, así que
  la columna `inventario_articulos.controla_serie` **nunca se creó**: por eso el frontend no pedía
  el N/S de una refacción con control de serie (los equipos de reemplazo sí, porque su serie es
  independiente de esa columna). Corregido con `CONVERT(... USING utf8mb4)` en ambos lados.
  Reproducido y verificado en una BD con el default de Hostinger (`utf8_unicode_ci`).
- **Cotización sin campo de tipo de cambio (D-62):** se retiró el campo manual del editor;
  USD usa siempre el tipo de cambio de Mi empresa. Revisar que la conversión en vivo y el guardado
  tomen bien `estado.config.tipo_cambio` (frontend `scripts/cotizacion.js`), y el aviso cuando
  `tipo_cambio=0`.
- **Renombre "equipo de reemplazo" → "instalación de equipo nuevo" (D-62):** solo textos de UI.
  El valor almacenado del origen (`Reemplazo`) y la clave de API (`reemplazo`) no cambian.
