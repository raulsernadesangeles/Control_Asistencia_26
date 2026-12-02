
<?php
session_start();

require_once __DIR__ . '/../config/database.php';

date_default_timezone_set('America/Lima');

/* =====================================================
   SEGURIDAD
===================================================== */

if (!isset($_SESSION['usuario_id']) || ($_SESSION['rol'] ?? '') !== 'docente') {
    header('Location: ../login.php');
    exit;
}

$usuarioId = (int)$_SESSION['usuario_id'];

function h($valor): string {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function formatoAula(array $aula): string {
    return ucfirst($aula['nivel']) . ' - ' .
        $aula['grado'] . '° ' . $aula['seccion'];
}

function fechaValida(string $fecha): bool {
    $formato = DateTime::createFromFormat('!Y-m-d', $fecha);
    return $formato && $formato->format('Y-m-d') === $fecha;
}

function porcentaje($cantidad, $total): float {
    return $total > 0 ? round(($cantidad / $total) * 100, 1) : 0;
}

$hoy = date('Y-m-d');
$primerDiaMes = date('Y-m-01');

$error = '';

/* =====================================================
   OBTENER PERFIL DEL DOCENTE
===================================================== */

$stmt = $conexion->prepare("
    SELECT id
    FROM docentes
    WHERE usuario_id = ?
    LIMIT 1
");

$stmt->execute([$usuarioId]);
$docente = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$docente) {
    http_response_code(403);
    exit('No existe un perfil docente asociado a esta cuenta.');
}

$docenteId = (int)$docente['id'];

/* =====================================================
   OBTENER AULAS ASIGNADAS
===================================================== */

$stmt = $conexion->prepare("
    SELECT
        a.id,
        a.grado,
        a.seccion,
        a.nivel
    FROM docente_aulas da
    INNER JOIN aulas a ON a.id = da.aula_id
    WHERE da.docente_id = ?
    ORDER BY
        FIELD(a.nivel, 'primaria', 'secundaria'),
        CAST(a.grado AS UNSIGNED),
        a.seccion
");

$stmt->execute([$docenteId]);
$aulas = $stmt->fetchAll(PDO::FETCH_ASSOC);

$aulasIds = array_map(
    fn($aula) => (int)$aula['id'],
    $aulas
);

/* =====================================================
   FILTROS
===================================================== */

$fechaDesde = $_GET['desde'] ?? $primerDiaMes;
$fechaHasta = $_GET['hasta'] ?? $hoy;
$aulaId = (int)($_GET['aula_id'] ?? 0);

if (!fechaValida($fechaDesde) || !fechaValida($fechaHasta)) {
    $fechaDesde = $primerDiaMes;
    $fechaHasta = $hoy;
    $error = 'Las fechas seleccionadas no son válidas.';
}

if ($fechaDesde > $fechaHasta) {
    $fechaDesde = $primerDiaMes;
    $fechaHasta = $hoy;
    $error = 'La fecha inicial no puede ser posterior a la fecha final.';
}

if ($fechaHasta > $hoy) {
    $fechaHasta = $hoy;
    $error = 'La fecha final no puede ser futura.';
}

if ($aulaId > 0 && !in_array($aulaId, $aulasIds, true)) {
    $aulaId = 0;
    $error = 'El aula seleccionada no está asignada a tu cuenta.';
}

/* =====================================================
   CONDICIONES DE CONSULTA
===================================================== */

$condicionAula = '';
$paramsAula = [];

if ($aulaId > 0) {
    $condicionAula = " AND a.id = ? ";
    $paramsAula[] = $aulaId;
}

$paramsBase = [
    $docenteId,
    $fechaDesde,
    $fechaHasta
];

$paramsConsulta = array_merge($paramsBase, $paramsAula);

/* =====================================================
   CONSULTA GENERAL DE ASISTENCIAS
===================================================== */

$sqlResumen = "
    SELECT
        COUNT(*) AS total,
        SUM(asi.estado = 'asistio') AS asistio,
        SUM(asi.estado = 'falta') AS falta,
        SUM(asi.estado = 'tardanza') AS tardanza,
        SUM(asi.estado = 'justificado') AS justificado

    FROM asistencias asi

    INNER JOIN estudiantes e
        ON e.id = asi.estudiante_id

    INNER JOIN aulas a
        ON a.id = e.aula_id

    INNER JOIN docente_aulas da
        ON da.aula_id = a.id
       AND da.docente_id = ?

    WHERE asi.fecha BETWEEN ? AND ?
    $condicionAula
";

$stmt = $conexion->prepare($sqlResumen);
$stmt->execute($paramsConsulta);

$resumen = $stmt->fetch(PDO::FETCH_ASSOC);

$total = (int)($resumen['total'] ?? 0);
$asistio = (int)($resumen['asistio'] ?? 0);
$falta = (int)($resumen['falta'] ?? 0);
$tardanza = (int)($resumen['tardanza'] ?? 0);
$justificado = (int)($resumen['justificado'] ?? 0);

/*
   Se considera asistencia efectiva:
   asistió + tardanza + justificado.
*/

$totalPresentes = $asistio + $tardanza + $justificado;
$porcentajeAsistencia = porcentaje($totalPresentes, $total);

/* =====================================================
   TOTAL DE ESTUDIANTES ACTIVOS
===================================================== */

$sqlEstudiantes = "
    SELECT COUNT(DISTINCT e.id)
    FROM estudiantes e

    INNER JOIN aulas a
        ON a.id = e.aula_id

    INNER JOIN docente_aulas da
        ON da.aula_id = a.id
       AND da.docente_id = ?

    WHERE e.estado = 1
";

$paramsEstudiantes = [$docenteId];

if ($aulaId > 0) {
    $sqlEstudiantes .= " AND a.id = ?";
    $paramsEstudiantes[] = $aulaId;
}

$stmt = $conexion->prepare($sqlEstudiantes);
$stmt->execute($paramsEstudiantes);

$totalEstudiantes = (int)$stmt->fetchColumn();

/* =====================================================
   ASISTENCIA POR AULA
===================================================== */

$sqlAulas = "
    SELECT
        a.id,
        a.grado,
        a.seccion,
        a.nivel,

        COUNT(asi.id) AS total,

        SUM(asi.estado = 'asistio') AS asistio,
        SUM(asi.estado = 'falta') AS falta,
        SUM(asi.estado = 'tardanza') AS tardanza,
        SUM(asi.estado = 'justificado') AS justificado

    FROM docente_aulas da

    INNER JOIN aulas a
        ON a.id = da.aula_id

    LEFT JOIN estudiantes e
        ON e.aula_id = a.id

    LEFT JOIN asistencias asi
        ON asi.estudiante_id = e.id
       AND asi.fecha BETWEEN ? AND ?

    WHERE da.docente_id = ?
";

$paramsAulas = [
    $fechaDesde,
    $fechaHasta,
    $docenteId
];

if ($aulaId > 0) {
    $sqlAulas .= " AND a.id = ?";
    $paramsAulas[] = $aulaId;
}

$sqlAulas .= "
    GROUP BY a.id, a.grado, a.seccion, a.nivel
    ORDER BY
        FIELD(a.nivel, 'primaria', 'secundaria'),
        CAST(a.grado AS UNSIGNED),
        a.seccion
";

$stmt = $conexion->prepare($sqlAulas);
$stmt->execute($paramsAulas);

$estadisticasAulas = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* =====================================================
   ASISTENCIA POR DÍA
===================================================== */

$sqlDias = "
    SELECT
        asi.fecha,
        COUNT(*) AS total,
        SUM(asi.estado = 'asistio') AS asistio,
        SUM(asi.estado = 'falta') AS falta,
        SUM(asi.estado = 'tardanza') AS tardanza,
        SUM(asi.estado = 'justificado') AS justificado

    FROM asistencias asi

    INNER JOIN estudiantes e
        ON e.id = asi.estudiante_id

    INNER JOIN aulas a
        ON a.id = e.aula_id

    INNER JOIN docente_aulas da
        ON da.aula_id = a.id
       AND da.docente_id = ?

    WHERE asi.fecha BETWEEN ? AND ?
    $condicionAula

    GROUP BY asi.fecha
    ORDER BY asi.fecha ASC
";

$stmt = $conexion->prepare($sqlDias);
$stmt->execute($paramsConsulta);

$estadisticasDias = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* =====================================================
   ESTUDIANTES CON MAYOR INASISTENCIA
===================================================== */

$sqlEstudiantesRiesgo = "
    SELECT
        e.id,
        e.codigo,
        e.nombres,
        e.apellidos,
        a.grado,
        a.seccion,
        a.nivel,

        COUNT(asi.id) AS registros,

        SUM(asi.estado = 'falta') AS faltas,
        SUM(asi.estado = 'tardanza') AS tardanzas,
        SUM(asi.estado = 'asistio') AS asistencias,
        SUM(asi.estado = 'justificado') AS justificados

    FROM asistencias asi

    INNER JOIN estudiantes e
        ON e.id = asi.estudiante_id

    INNER JOIN aulas a
        ON a.id = e.aula_id

    INNER JOIN docente_aulas da
        ON da.aula_id = a.id
       AND da.docente_id = ?

    WHERE asi.fecha BETWEEN ? AND ?
    $condicionAula

    GROUP BY
        e.id,
        e.codigo,
        e.nombres,
        e.apellidos,
        a.grado,
        a.seccion,
        a.nivel

    ORDER BY faltas DESC, tardanzas DESC
    LIMIT 10
";

$stmt = $conexion->prepare($sqlEstudiantesRiesgo);
$stmt->execute($paramsConsulta);

$estudiantesRiesgo = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* =====================================================
   MÁXIMOS PARA LOS GRÁFICOS
===================================================== */

$maxAula = 1;
foreach ($estadisticasAulas as $dato) {
    $maxAula = max($maxAula, (int)$dato['total']);
}

$maxDia = 1;
foreach ($estadisticasDias as $dato) {
    $maxDia = max($maxDia, (int)$dato['total']);
}

$nombreAulaFiltro = 'Todas mis aulas';

foreach ($aulas as $aula) {
    if ((int)$aula['id'] === $aulaId) {
        $nombreAulaFiltro = formatoAula($aula);
        break;
    }
}

?>

<!DOCTYPE html>
<html lang="es">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Reportes | Colegio Alpamayo</title>

<style>

:root {
    --navy: #173852;
    --navy-light: #244e70;
    --background: #f3f5f8;
    --text: #26364a;
    --muted: #8490a0;
    --border: #e5e9ef;
    --green: #26965d;
    --red: #d74747;
    --blue: #347bb8;
    --orange: #e18a32;
}

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
    font-family: Arial, Helvetica, sans-serif;
}

body {
    background: var(--background);
    color: var(--text);
    min-height: 100vh;
}

.layout {
    display: flex;
    min-height: 100vh;
}

/* SIDEBAR */

.sidebar {
    width: 236px;
    background: var(--navy);
    color: white;
    position: fixed;
    top: 0;
    bottom: 0;
    left: 0;
    padding: 26px 20px;
    display: flex;
    flex-direction: column;
}

.brand {
    text-align: center;
    margin-bottom: 38px;
}

.brand img {
    width: 76px;
    height: 76px;
    object-fit: contain;
    background: white;
    padding: 7px;
    margin-bottom: 15px;
}

.brand h2 {
    font-size: 19px;
}

.brand p {
    font-size: 12px;
    color: #c4d2df;
    margin-top: 7px;
}

.menu {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.menu a {
    text-decoration: none;
    color: #e3ebf3;
    padding: 13px 14px;
    border-radius: 8px;
    font-size: 14px;
    transition: .2s;
}

.menu a:hover,
.menu a.activo {
    background: #2a5275;
    color: white;
}

.sidebar-footer {
    margin-top: auto;
    color: #c4d2df;
    text-align: center;
    font-size: 11px;
}

/* CONTENIDO */

.main {
    width: calc(100% - 236px);
    margin-left: 236px;
}

.topbar {
    height: 72px;
    background: white;
    border-bottom: 1px solid var(--border);
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 0 30px;
}

.school-info {
    display: flex;
    align-items: center;
    gap: 12px;
}

.school-info img {
    width: 42px;
    height: 42px;
    object-fit: contain;
}

.school-info strong {
    display: block;
    font-size: 14px;
}

.school-info span {
    display: block;
    font-size: 12px;
    color: var(--muted);
    margin-top: 4px;
}

.topbar-right {
    display: flex;
    align-items: center;
    gap: 12px;
}

.role {
    background: #173f70;
    color: white;
    padding: 12px 23px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 600;
}

.logout {
    background: #c83c3c;
    color: white;
    text-decoration: none;
    padding: 12px 18px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 600;
}

.content {
    padding: 30px;
    max-width: 1700px;
    margin: auto;
}

/* ENCABEZADO */

.encabezado {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 20px;
    margin-bottom: 25px;
}

.eyebrow {
    color: var(--navy-light);
    font-size: 11px;
    letter-spacing: 1.5px;
    margin-bottom: 9px;
    text-transform: uppercase;
}

.encabezado h1 {
    font-size: 26px;
    margin-bottom: 7px;
}

.encabezado p {
    color: var(--muted);
    font-size: 14px;
}

/* BOTONES */

.btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border: none;
    border-radius: 8px;
    padding: 12px 19px;
    background: #2563eb;
    color: white;
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
    text-decoration: none;
    transition: .2s;
}

.btn:hover {
    background: #1d4ed8;
}

.btn-secundario {
    background: #e9eef7;
    color: #26364a;
}

.btn-secundario:hover {
    background: #dce5f1;
}

/* PANELES */

.panel {
    background: white;
    border: 1px solid var(--border);
    border-radius: 11px;
    padding: 22px;
    margin-bottom: 20px;
    box-shadow: 0 2px 8px rgba(20, 40, 65, .025);
}

.panel h2 {
    font-size: 17px;
    margin-bottom: 18px;
}

.panel-subtitulo {
    color: var(--muted);
    font-size: 12px;
    margin-top: -10px;
    margin-bottom: 18px;
}

/* FILTROS */

.filtros {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 16px;
    align-items: end;
}

.campo label {
    display: block;
    font-size: 13px;
    font-weight: 600;
    margin-bottom: 8px;
}

.campo input,
.campo select {
    width: 100%;
    padding: 12px;
    border: 1px solid #dce3ed;
    border-radius: 8px;
    background: white;
    color: var(--text);
    font-size: 13px;
    outline: none;
}

.campo input:focus,
.campo select:focus {
    border-color: #347bb8;
    box-shadow: 0 0 0 3px rgba(52,123,184,.10);
}

.acciones-filtro {
    display: flex;
    gap: 9px;
}

/* MENSAJES */

.error {
    padding: 14px 16px;
    border-radius: 8px;
    margin-bottom: 18px;
    font-size: 13px;
    background: #fdeaea;
    color: #991b1b;
    border: 1px solid #f5cccc;
}

/* ESTADÍSTICAS */

.estadisticas {
    display: grid;
    grid-template-columns: repeat(5, minmax(0, 1fr));
    gap: 14px;
    margin-bottom: 20px;
}

.estadistica {
    background: white;
    border: 1px solid var(--border);
    border-radius: 11px;
    padding: 18px;
}

.estadistica span {
    display: block;
    color: #718096;
    font-size: 12px;
    margin-bottom: 9px;
}

.estadistica strong {
    font-size: 25px;
}

.estadistica.verde strong { color: var(--green); }
.estadistica.rojo strong { color: var(--red); }
.estadistica.azul strong { color: var(--blue); }
.estadistica.naranja strong { color: var(--orange); }

/* PORCENTAJE */

.progreso {
    height: 9px;
    background: #edf0f4;
    border-radius: 20px;
    overflow: hidden;
    margin-top: 12px;
}

.progreso div {
    height: 100%;
    background: var(--green);
    border-radius: 20px;
}

/* GRÁFICOS */

.graficos {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 20px;
}

.grafico-fila {
    margin-bottom: 18px;
}

.grafico-titulo {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    font-size: 12px;
    margin-bottom: 8px;
}

.grafico-titulo strong {
    font-size: 12px;
}

.barra-fondo {
    height: 12px;
    background: #edf0f4;
    border-radius: 20px;
    overflow: hidden;
}

.barra {
    height: 100%;
    border-radius: 20px;
    min-width: 0;
}

.barra-asistio { background: #26965d; }
.barra-falta { background: #d74747; }
.barra-tardanza { background: #347bb8; }
.barra-justificado { background: #e18a32; }

.leyenda {
    display: flex;
    flex-wrap: wrap;
    gap: 14px;
    margin-top: 18px;
    font-size: 11px;
    color: var(--muted);
}

.leyenda span {
    display: flex;
    align-items: center;
    gap: 6px;
}

.punto {
    width: 9px;
    height: 9px;
    border-radius: 50%;
    display: inline-block;
}

.punto-verde { background: #26965d; }
.punto-rojo { background: #d74747; }
.punto-azul { background: #347bb8; }
.punto-naranja { background: #e18a32; }

/* TABLAS */

.tabla-contenedor {
    width: 100%;
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 700px;
}

th {
    background: #f7f8fa;
    color: #657386;
    text-align: left;
    padding: 14px 12px;
    font-size: 12px;
    font-weight: 600;
}

td {
    padding: 13px 12px;
    border-bottom: 1px solid #edf0f3;
    font-size: 13px;
    vertical-align: middle;
}

tbody tr:hover {
    background: #fafcff;
}

.vacio {
    padding: 30px 20px;
    text-align: center;
    color: var(--muted);
    font-size: 13px;
}

.encabezado-impresion {
    display: none;
}

@media print {

    @page {
        size: landscape;
        margin: 12mm;
    }

    body {
        background: white;
    }

    .sidebar,
    .topbar,
    .filtros-panel,
    .boton-pdf,
    .no-imprimir {
        display: none !important;
    }

    .main {
        width: 100%;
        margin: 0;
    }

    .content {
        padding: 0;
        max-width: none;
    }

/* =========================================
   DISEÑO DEL REPORTE PDF - UNA SOLA HOJA
========================================= */

.encabezado-impresion {
    display: none;
}

@media print {

    @page {
        size: A4 landscape;
        margin: 7mm;
    }

    body {
        background: white !important;
        color: #26364a;
        font-size: 9px;
    }

    .sidebar,
    .topbar,
    .filtros-panel,
    .boton-pdf,
    .no-imprimir {
        display: none !important;
    }

    .layout,
    .main {
        display: block;
        width: 100%;
        margin: 0;
    }

    .content {
        width: 100%;
        max-width: none;
        padding: 0;
        margin: 0;
        zoom: 0.72;
    }


.encabezado-impresion {
    display: none;
}

@media print {

    @page {
        size: A4 landscape;
        margin: 7mm;
    }

    html, body {
        width: 100%;
        margin: 0 !important;
        padding: 0 !important;
        background: white !important;
    }

    .sidebar,
    .topbar,
    .filtros-panel,
    .boton-pdf,
    .no-imprimir {
        display: none !important;
    }

    .layout,
    .main {
        display: block !important;
        width: 100% !important;
        margin: 0 !important;
    }

    .content {
        width: 100% !important;
        max-width: none !important;
        padding: 0 !important;
        margin: 0 !important;

        /* Ajuste para que entre en una hoja */
        zoom: 0.60;
    }

    /* ENCABEZADO DEL INFORME */

    .encabezado-impresion {
        display: flex !important;
        align-items: center;
        justify-content: center;
        gap: 18px;
        text-align: left;
        margin-bottom: 14px;
        padding-bottom: 10px;
        border-bottom: 1px solid #aab4c0;
    }

    .encabezado-impresion img {
        display: block !important;
        width: 65px !important;
        height: 65px !important;
        object-fit: contain;
    }

    .datos-impresion h1 {
        font-size: 20px;
        margin-bottom: 4px;
    }

    .datos-impresion h2 {
        font-size: 14px;
        margin-bottom: 5px;
    }

    .datos-impresion p {
        font-size: 10px;
        margin-top: 3px;
    }

    .encabezado:not(.encabezado-impresion) {
        display: none !important;
    }

    /* ESTADÍSTICAS */

    .estadisticas {
        display: grid !important;
        grid-template-columns: repeat(5, 1fr);
        gap: 15px;
        margin: 12px 0 16px;
    }

    .estadistica {
        background: white !important;
        border: none !important;
        border-bottom: 1px solid #d8dee6 !important;
        border-radius: 0 !important;
        padding: 8px 5px !important;
        box-shadow: none !important;
    }

    .estadistica span {
        font-size: 10px;
        margin-bottom: 5px;
    }

    .estadistica strong {
        font-size: 18px;
    }

    /* PANELES SIN RECUADROS */

    .panel {
        background: white !important;
        border: none !important;
        border-radius: 0 !important;
        box-shadow: none !important;
        padding: 9px 5px !important;
        margin-bottom: 12px !important;
    }

    .panel h2 {
        font-size: 13px;
        margin-bottom: 8px;
    }

    .panel-subtitulo {
        font-size: 9px;
        margin-top: 0;
        margin-bottom: 10px;
    }

    /* PORCENTAJE */

    .progreso {
        height: 7px;
        margin-top: 8px;
    }

    /* GRÁFICOS */

    .graficos {
        display: grid !important;
        grid-template-columns: 1fr 1fr;
        gap: 22px;
        margin-bottom: 10px;
    }

    .grafico-fila {
        margin-bottom: 12px;
    }

    .grafico-titulo {
        font-size: 10px;
        margin-bottom: 5px;
    }

    .grafico-titulo strong,
    .grafico-titulo span {
        font-size: 10px;
    }

    .barra-fondo {
        height: 7px;
    }

    .grafico-fila div[style*="font-size:11px"] {
        font-size: 9px !important;
        margin-top: 4px !important;
    }

    /* TABLAS */

    .tabla-contenedor {
        overflow: visible !important;
    }

    table {
        width: 100% !important;
        min-width: 0 !important;
        border-collapse: collapse;
    }

    th {
        background: #edf1f5 !important;
        color: #26364a !important;
        font-size: 9px;
        padding: 6px 7px;
    }

    td {
        font-size: 9px;
        padding: 6px 7px;
    }

    /* NO FORZAR SALTOS DE PÁGINA */

    .panel,
    .graficos,
    tr {
        break-inside: auto !important;
        page-break-inside: auto !important;
    }

    * {
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
}

@media(max-width: 1100px) {
    .estadisticas {
        grid-template-columns: repeat(3, 1fr);
    }

    .filtros {
        grid-template-columns: repeat(2, 1fr);
    }

    .graficos {
        grid-template-columns: 1fr;
    }
}

@media(max-width: 700px) {

    .layout {
        display: block;
    }

    .sidebar {
        width: 100%;
        height: auto;
        position: relative;
        padding: 15px;
    }

    .brand {
        display: flex;
        align-items: center;
        gap: 12px;
        text-align: left;
        margin-bottom: 15px;
    }

    .brand img {
        width: 45px;
        height: 45px;
        margin: 0;
    }

    .brand h2 {
        font-size: 16px;
    }

    .menu {
        display: grid;
        grid-template-columns: repeat(2, 1fr);
    }

    .menu a {
        padding: 10px;
        font-size: 12px;
    }

    .sidebar-footer,
    .role {
        display: none;
    }

    .main {
        width: 100%;
        margin-left: 0;
    }

    .topbar {
        height: auto;
        padding: 14px;
    }

    .content {
        padding: 18px 14px;
    }

    .encabezado h1 {
        font-size: 22px;
    }

    .filtros {
        grid-template-columns: 1fr;
    }

    .acciones-filtro {
        flex-direction: column;
    }

    .estadisticas {
        grid-template-columns: repeat(2, 1fr);
    }

    .panel {
        padding: 16px;
    }

    .logout {
        padding: 10px;
        font-size: 11px;
    }
}

</style>

</head>

<body>

<div class="layout">

    <!-- MENÚ LATERAL -->

    <aside class="sidebar">

        <div class="brand">

            <img src="../assets/img/LOGO_DE_COLEGIO.png"
                 alt="Logo Colegio Alpamayo">

            <div>
                <h2>Colegio Alpamayo</h2>
                <p>Panel del docente</p>
            </div>

        </div>

        <nav class="menu">

            <a href="index.php">Inicio</a>

            <a href="asistencia.php">
                Registrar asistencia
            </a>

            <a href="estudiantes.php">
                Mis estudiantes
            </a>

            <a href="historial.php">
                Historial
            </a>

            <a href="reportes.php" class="activo">
                Reportes
            </a>

        </nav>

        <div class="sidebar-footer">
            COLEGIO ALPAMAYO · 2026
        </div>

    </aside>

    <!-- CONTENIDO PRINCIPAL -->

    <main class="main">

        <header class="topbar">

            <div class="school-info">

                <img src="../assets/img/LOGO_DE_COLEGIO.png"
                     alt="Escudo">

                <div>
                    <strong>Colegio Alpamayo</strong>
                    <span>Ate, Lima · 2026</span>
                </div>

            </div>

            <div class="topbar-right">

                <div class="role">Docente</div>

                <a href="../logout.php" class="logout">
                    Cerrar sesión
                </a>

            </div>

        </header>

        <section class="content">

            <!-- ENCABEZADO -->

            <div class="encabezado">

                <div>

                    <div class="eyebrow">
                        Control académico
                    </div>

                    <h1>Reportes de asistencia</h1>

                    <p>
                        Analiza la asistencia y el comportamiento de tus aulas asignadas.
                    </p>

                </div>

                <button
                    type="button"
                    class="btn boton-pdf"
                    onclick="prepararImpresion()"
                >
                    Descargar reporte PDF
                </button>

            </div>

            <?php if ($error !== ''): ?>

                <div class="error">
                    <?= h($error) ?>
                </div>

            <?php endif; ?>

            <!-- FILTROS -->

            <section class="panel filtros-panel">

                <h2>Periodo de consulta</h2>

                <form method="GET" action="reportes.php" class="filtros">

                    <div class="campo">

                        <label for="aula_id">Aula</label>

                        <select name="aula_id" id="aula_id">

                            <option value="0">
                                Todas mis aulas
                            </option>

                            <?php foreach ($aulas as $aula): ?>

                                <option
                                    value="<?= (int)$aula['id'] ?>"
                                    <?= $aulaId === (int)$aula['id'] ? 'selected' : '' ?>
                                >
                                    <?= h(formatoAula($aula)) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                    <div class="campo">

                        <label for="desde">Fecha inicial</label>

                        <input
                            type="date"
                            name="desde"
                            id="desde"
                            value="<?= h($fechaDesde) ?>"
                            required
                        >

                    </div>

                    <div class="campo">

                        <label for="hasta">Fecha final</label>

                        <input
                            type="date"
                            name="hasta"
                            id="hasta"
                            value="<?= h($fechaHasta) ?>"
                            max="<?= h($hoy) ?>"
                            required
                        >

                    </div>

                    <div class="acciones-filtro">

                        <button type="submit" class="btn">
                            Generar reporte
                        </button>

                        <a href="reportes.php" class="btn btn-secundario">
                            Limpiar
                        </a>

                    </div>

                </form>

            </section>

            <!-- RESUMEN -->

            <div class="estadisticas">

                <div class="estadistica">

                    <span>Estudiantes activos</span>

                    <strong>
                        <?= $totalEstudiantes ?>
                    </strong>

                </div>

                <div class="estadistica verde">

                    <span>Asistencias</span>

                    <strong>
                        <?= $asistio ?>
                    </strong>

                </div>

                <div class="estadistica rojo">

                    <span>Faltas</span>

                    <strong>
                        <?= $falta ?>
                    </strong>

                </div>

                <div class="estadistica azul">

                    <span>Tardanzas</span>

                    <strong>
                        <?= $tardanza ?>
                    </strong>

                </div>

                <div class="estadistica naranja">

                    <span>Justificados</span>

                    <strong>
                        <?= $justificado ?>
                    </strong>

                </div>

            </div>

            <!-- PORCENTAJE DE ASISTENCIA -->

            <section class="panel">

                <h2>Porcentaje de asistencia</h2>

                <div style="display:flex;justify-content:space-between;align-items:center;gap:15px;">

                    <div>

                        <strong style="font-size:32px;color:#26965d;">
                            <?= $porcentajeAsistencia ?>%
                        </strong>

                        <p style="font-size:12px;color:#8490a0;margin-top:6px;">
                            Asistencias, tardanzas y justificados sobre el total de registros.
                        </p>

                    </div>

                    <div style="text-align:right;">

                        <strong style="font-size:20px;">
                            <?= $total ?>
                        </strong>

                        <p style="font-size:12px;color:#8490a0;margin-top:5px;">
                            Registros encontrados
                        </p>

                    </div>

                </div>

                <div class="progreso">

                    <div style="width:<?= $porcentajeAsistencia ?>%;"></div>

                </div>

            </section>

            <!-- GRÁFICOS -->

            <div class="graficos">

                <!-- COMPARACIÓN DE AULAS -->

                <section class="panel">

                    <h2>Asistencia por aula</h2>

                    <p class="panel-subtitulo">
                        Cantidad de registros por aula en el periodo seleccionado.
                    </p>

                    <?php if ($estadisticasAulas): ?>

                        <?php foreach ($estadisticasAulas as $dato): ?>

                            <?php
                            $porcentajeBarra = porcentaje(
                                (int)$dato['total'],
                                $maxAula
                            );
                            ?>

                            <div class="grafico-fila">

                                <div class="grafico-titulo">

                                    <strong>
                                        <?= h(formatoAula($dato)) ?>
                                    </strong>

                                    <span>
                                        <?= (int)$dato['total'] ?> registros
                                    </span>

                                </div>

                                <div class="barra-fondo">

                                    <div
                                        class="barra barra-asistio"
                                        style="width:<?= $porcentajeBarra ?>%;"
                                    ></div>

                                </div>

                                <div style="font-size:11px;color:#8490a0;margin-top:6px;">
                                    Faltas: <?= (int)$dato['falta'] ?>
                                    · Tardanzas: <?= (int)$dato['tardanza'] ?>
                                </div>

                            </div>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <div class="vacio">
                            No hay aulas asignadas.
                        </div>

                    <?php endif; ?>

                </section>

                <!-- EVOLUCIÓN POR DÍA -->

                <section class="panel">

                    <h2>Registros por día</h2>

                    <p class="panel-subtitulo">
                        Distribución diaria de los registros de asistencia.
                    </p>

                    <?php if ($estadisticasDias): ?>

                        <?php foreach ($estadisticasDias as $dato): ?>

                            <?php
                            $porcentajeBarra = porcentaje(
                                (int)$dato['total'],
                                $maxDia
                            );
                            ?>

                            <div class="grafico-fila">

                                <div class="grafico-titulo">

                                    <strong>
                                        <?= h(date('d/m/Y', strtotime($dato['fecha']))) ?>
                                    </strong>

                                    <span>
                                        <?= (int)$dato['total'] ?> registros
                                    </span>

                                </div>

                                <div class="barra-fondo">

                                    <div
                                        class="barra barra-falta"
                                        style="width:<?= $porcentajeBarra ?>%;"
                                    ></div>

                                </div>

                                <div style="font-size:11px;color:#8490a0;margin-top:6px;">
                                    Faltas: <?= (int)$dato['falta'] ?>
                                    · Asistencias: <?= (int)$dato['asistio'] ?>
                                </div>

                            </div>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <div class="vacio">
                            No existen registros para este periodo.
                        </div>

                    <?php endif; ?>

                </section>

            </div>

            <!-- ESTUDIANTES CON MAYOR INASISTENCIA -->

            <section class="panel">

                <h2>Estudiantes que necesitan seguimiento</h2>

                <p class="panel-subtitulo">
                    Estudiantes ordenados según la cantidad de faltas y tardanzas registradas.
                </p>

                <div class="tabla-contenedor">

                    <table>

                        <thead>

                            <tr>
                                <th>N.º</th>
                                <th>Código</th>
                                <th>Estudiante</th>
                                <th>Aula</th>
                                <th>Asistencias</th>
                                <th>Faltas</th>
                                <th>Tardanzas</th>
                                <th>Justificados</th>
                            </tr>

                        </thead>

                        <tbody>

                            <?php if ($estudiantesRiesgo): ?>

                                <?php foreach ($estudiantesRiesgo as $indice => $estudiante): ?>

                                    <tr>

                                        <td>
                                            <?= $indice + 1 ?>
                                        </td>

                                        <td>
                                            <?= h($estudiante['codigo']) ?>
                                        </td>

                                        <td>
                                            <?= h(
                                                $estudiante['apellidos'] . ', ' .
                                                $estudiante['nombres']
                                            ) ?>
                                        </td>

                                        <td>
                                            <?= h(formatoAula($estudiante)) ?>
                                        </td>

                                        <td>
                                            <?= (int)$estudiante['asistencias'] ?>
                                        </td>

                                        <td style="color:#d74747;font-weight:600;">
                                            <?= (int)$estudiante['faltas'] ?>
                                        </td>

                                        <td style="color:#347bb8;font-weight:600;">
                                            <?= (int)$estudiante['tardanzas'] ?>
                                        </td>

                                        <td>
                                            <?= (int)$estudiante['justificados'] ?>
                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            <?php else: ?>

                                <tr>

                                    <td colspan="8" class="vacio">
                                        No se encontraron registros de estudiantes en este periodo.
                                    </td>

                                </tr>

                            <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </section>

            <!-- DETALLE POR AULA -->

            <section class="panel">

                <h2>Resumen detallado por aula</h2>

                <div class="tabla-contenedor">

                    <table>

                        <thead>

                            <tr>
                                <th>Aula</th>
                                <th>Total de registros</th>
                                <th>Asistencias</th>
                                <th>Faltas</th>
                                <th>Tardanzas</th>
                                <th>Justificados</th>
                            </tr>

                        </thead>

                        <tbody>

                            <?php if ($estadisticasAulas): ?>

                                <?php foreach ($estadisticasAulas as $dato): ?>

                                    <tr>

                                        <td>
                                            <?= h(formatoAula($dato)) ?>
                                        </td>

                                        <td>
                                            <?= (int)$dato['total'] ?>
                                        </td>

                                        <td>
                                            <?= (int)$dato['asistio'] ?>
                                        </td>

                                        <td>
                                            <?= (int)$dato['falta'] ?>
                                        </td>

                                        <td>
                                            <?= (int)$dato['tardanza'] ?>
                                        </td>

                                        <td>
                                            <?= (int)$dato['justificado'] ?>
                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            <?php else: ?>

                                <tr>
                                    <td colspan="6" class="vacio">
                                        No hay información disponible.
                                    </td>
                                </tr>

                            <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </section>

            <p class="no-imprimir" style="text-align:center;color:#8490a0;font-size:11px;margin-top:20px;">
                Los resultados se consultan directamente desde la base de datos.
            </p>

        </section>

    </main>

</div>
<script>
async function prepararImpresion() {

    const imagenes = Array.from(document.images);

    await Promise.all(
        imagenes.map(img => {
            if (img.complete && img.naturalWidth > 0) {
                return Promise.resolve();
            }

            return new Promise(resolve => {
                img.onload = resolve;
                img.onerror = resolve;
            });
        })
    );

    window.print();
}
</script>

</body>
</html>
