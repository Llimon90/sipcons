<?php
// #2 / D-41: la serie del equipo se captura en "Equipos atendidos", no en el encabezado
// de la OS. Al editar una orden, el formulario ya no manda numero_serie: la columna
// histórica NO se debe borrar. Solo se toca si el formulario lo manda explícitamente.
require_once __DIR__ . '/../backend/lib/incidencias_helpers.php';

grupo('#2: numero_serie del encabezado de la OS');

prueba('#2: si el formulario NO manda numero_serie, no se toca la columna (conserva el histórico)', function () {
    $d = incNumeroSerieAEscribir(['numero_serie' => 'SN-VIEJA'], ['estatus' => 'Abierto']);
    verdadero($d['tocar'] === false, 'no debe tocar la columna cuando el POST no trae numero_serie');
});

prueba('#2: si el formulario manda una serie, se guarda', function () {
    $d = incNumeroSerieAEscribir(['numero_serie' => 'SN-VIEJA'], ['numero_serie' => '  SN-9  ']);
    verdadero($d['tocar'] === true, 'debe tocar la columna');
    igual('SN-9', $d['valor']);
});

prueba('#2: si el formulario manda numero_serie vacío, se limpia a NULL', function () {
    $d = incNumeroSerieAEscribir(['numero_serie' => 'SN-VIEJA'], ['numero_serie' => '   ']);
    verdadero($d['tocar'] === true, 'debe tocar la columna');
    verdadero($d['valor'] === null, 'vacío explícito limpia a NULL');
});

prueba('#2: si la columna no existe (migración vieja), no se toca', function () {
    $d = incNumeroSerieAEscribir(['estatus' => 'Abierto'], ['numero_serie' => 'SN-9']);
    verdadero($d['tocar'] === false, 'sin columna no se puede escribir');
});
