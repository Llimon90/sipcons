# Cambios desplegados sin auditoría de Gemini 4 Argon (excepción D-38)

Mientras no haya cuota de Argon, los cambios de lógica de negocio se despliegan con la
suite en verde y se anotan aquí para la auditoría de repaso cuando Argon vuelva.
No se audita con modelos menores (la independencia es el objetivo). Ver `CLAUDE.md` regla 4.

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
