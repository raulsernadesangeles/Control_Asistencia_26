<?php
session_start();
date_default_timezone_set('America/Lima');

if (!isset($_SESSION['usuario_id']) || ($_SESSION['rol'] ?? '') !== 'administrador') {
    header('Location: ../../login.php');
    exit;
}

require_once __DIR__ . '/../../config/database.php';

/* =====================================================
   FECHAS DEL REPORTE
===================================================== */

$hoy = date('Y-m-d');
$fechaFin = $_GET['hasta'] ?? $hoy;
$fechaInicio = $_GET['desde'] ?? date('Y-m-01');

$inicioValido = DateTime::createFromFormat('!Y-m-d', $fechaInicio);
$finValido = DateTime::createFromFormat('!Y-m-d', $fechaFin);

if (
    !$inicioValido || $inicioValido->format('Y-m-d') !== $fechaInicio ||
    !$finValido || $finValido->format('Y-m-d') !== $fechaFin ||
    $fechaInicio > $fechaFin ||
    $fechaFin > $hoy
) {
    $fechaInicio = date('Y-m-01');
    $fechaFin = $hoy;
}

/* =====================================================
   RESUMEN GENERAL: ASISTENCIAS REALES
===================================================== */

$stmt = $conexion->prepare("
    SELECT
        COUNT(*) AS total,
        COALESCE(SUM(estado = 'asistio'), 0) AS presentes,
        COALESCE(SUM(estado = 'tardanza'), 0) AS tardanzas,
        COALESCE(SUM(estado = 'falta'), 0) AS faltas,
        COALESCE(SUM(estado = 'justificado'), 0) AS justificados
    FROM asistencias
    WHERE fecha BETWEEN ? AND ?
");
$stmt->execute([$fechaInicio, $fechaFin]);
$general = $stmt->fetch(PDO::FETCH_ASSOC);

$totalRegistros = (int)($general['total'] ?? 0);
$presentes = (int)($general['presentes'] ?? 0);
$tardanzas = (int)($general['tardanzas'] ?? 0);
$faltas = (int)($general['faltas'] ?? 0);
$justificados = (int)($general['justificados'] ?? 0);
$totalAsistencias = $presentes + $tardanzas;
$totalInasistencias = $faltas + $justificados;

$porcentajeAsistencia = $totalRegistros > 0
    ? round(($totalAsistencias / $totalRegistros) * 100, 1)
    : 0;

/* =====================================================
   RESUMEN POR AULA
===================================================== */

$stmtAulas = $conexion->prepare("
    SELECT
        a.id,
        a.nivel,
        a.grado,
        a.seccion,
        COUNT(asi.id) AS total_registros,
        COALESCE(SUM(asi.estado = 'asistio'), 0) AS asistencias,
        COALESCE(SUM(asi.estado = 'tardanza'), 0) AS tardanzas,
        COALESCE(SUM(asi.estado = 'falta'), 0) AS faltas,
        COALESCE(SUM(asi.estado = 'justificado'), 0) AS justificados,
        COALESCE(SUM(asi.estado IN ('falta', 'justificado')), 0) AS inasistencias
    FROM aulas a
    LEFT JOIN estudiantes e ON e.aula_id = a.id
    LEFT JOIN asistencias asi
        ON asi.estudiante_id = e.id
        AND asi.fecha BETWEEN ? AND ?
    GROUP BY a.id, a.nivel, a.grado, a.seccion
    ORDER BY
        inasistencias DESC,
        CASE
            WHEN a.nivel = 'primaria' THEN 1
            WHEN a.nivel = 'secundaria' THEN 2
            ELSE 3
        END,
        CAST(a.grado AS UNSIGNED),
        a.seccion
");
$stmtAulas->execute([$fechaInicio, $fechaFin]);
$aulas = $stmtAulas->fetchAll(PDO::FETCH_ASSOC);

/* =====================================================
   ESTUDIANTES QUE REQUIEREN SEGUIMIENTO
===================================================== */

$stmtEstudiantes = $conexion->prepare("
    SELECT
        e.id,
        e.codigo,
        e.nombres,
        e.apellidos,
        a.nivel,
        a.grado,
        a.seccion,
        COALESCE(SUM(asi.estado = 'tardanza'), 0) AS tardanzas,
        COALESCE(SUM(asi.estado = 'falta'), 0) AS faltas,
        COALESCE(SUM(asi.estado = 'justificado'), 0) AS justificados,
        COUNT(asi.id) AS registros
    FROM estudiantes e
    LEFT JOIN aulas a ON a.id = e.aula_id
    INNER JOIN asistencias asi ON asi.estudiante_id = e.id
    WHERE e.estado = 1
      AND asi.fecha BETWEEN ? AND ?
    GROUP BY
        e.id, e.codigo, e.nombres, e.apellidos,
        a.nivel, a.grado, a.seccion
    HAVING
        SUM(asi.estado = 'tardanza') > 0
        OR SUM(asi.estado = 'falta') > 0
    ORDER BY
        (SUM(asi.estado = 'tardanza') + SUM(asi.estado = 'falta')) DESC,
        SUM(asi.estado = 'falta') DESC,
        CAST(a.grado AS UNSIGNED)
    LIMIT 10
");
$stmtEstudiantes->execute([$fechaInicio, $fechaFin]);
$estudiantes = $stmtEstudiantes->fetchAll(PDO::FETCH_ASSOC);

/* =====================================================
   DÍAS CON MÁS FALTAS
===================================================== */

$stmtDias = $conexion->prepare("
    SELECT
        DAYOFWEEK(fecha) AS numero_dia,
        COUNT(*) AS total_faltas
    FROM asistencias
    WHERE fecha BETWEEN ? AND ?
      AND estado = 'falta'
    GROUP BY DAYOFWEEK(fecha)
    ORDER BY total_faltas DESC
");
$stmtDias->execute([$fechaInicio, $fechaFin]);
$dias = $stmtDias->fetchAll(PDO::FETCH_ASSOC);

$nombresDias = [
    1 => 'Domingo',
    2 => 'Lunes',
    3 => 'Martes',
    4 => 'Miércoles',
    5 => 'Jueves',
    6 => 'Viernes',
    7 => 'Sábado'
];

$recomendaciones = [];

if ($totalRegistros === 0) {
    $recomendaciones[] = 'No existen registros de asistencia en el periodo seleccionado.';
} else {
    if (!empty($aulas) && (int)$aulas[0]['inasistencias'] > 0) {
        $recomendaciones[] = 'El aula con más inasistencias es ' .
            ucfirst($aulas[0]['nivel']) . ' ' .
            $aulas[0]['grado'] . '° ' . $aulas[0]['seccion'] .
            ', con ' . (int)$aulas[0]['inasistencias'] . ' inasistencias.';
    }

    if (!empty($estudiantes)) {
        $recomendaciones[] = 'Dar seguimiento a ' .
            $estudiantes[0]['nombres'] . ' ' . $estudiantes[0]['apellidos'] .
            ', con ' . ((int)$estudiantes[0]['faltas'] + (int)$estudiantes[0]['tardanzas']) .
            ' faltas y tardanzas acumuladas.';
    }

    if (!empty($dias)) {
        $recomendaciones[] = 'El día con más faltas es ' .
            $nombresDias[(int)$dias[0]['numero_dia']] .
            ', con ' . (int)$dias[0]['total_faltas'] . ' registros.';
    }
}

function h($valor): string {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Supervisión de asistencia | Colegio Alpamayo</title>

<style>
* { box-sizing: border-box; margin: 0; padding: 0; }

body {
    font-family: Arial, Helvetica, sans-serif;
    background: #f3f6fb;
    color: #253047;
}

.layout { display: flex; min-height: 100vh; }

/* MENÚ AZUL DEL ADMINISTRADOR */
.sidebar {
    width: 245px;
    flex: 0 0 245px;
    min-height: 100vh;
    position: fixed;
    inset: 0 auto 0 0;
    z-index: 20;
    display: flex;
    flex-direction: column;
    background: #173852;
    color: white;
    padding: 20px 0;
}

.brand {
    text-align: center;
    padding: 10px 15px 28px;
}

.brand img {
    width: 76px;
    height: 76px;
    object-fit: contain;
    display: block;
    margin: 0 auto 12px;
}

.brand h2 { font-size: 17px; color: white; }

.menu {
    display: flex;
    flex-direction: column;
    gap: 7px;
    padding: 0 13px;
}

.menu a {
    display: block;
    color: #e8edf5;
    text-decoration: none;
    font-size: 13px;
    padding: 12px 14px;
    border-radius: 6px;
    border: 1px solid transparent;
}

.menu a:hover,
.menu a.active {
    color: white;
    background: #294f78;
    border-color: #456789;
}

.sidebar-bottom {
    margin-top: auto;
    padding: 18px 12px 5px;
    text-align: center;
    color: #c7d3df;
    font-size: 10px;
}

/* CONTENIDO PRINCIPAL Y BARRA SUPERIOR */
.main-content {
    width: calc(100% - 245px);
    margin-left: 245px;
    min-width: 0;
}

.topbar {
    height: 74px;
    background: white;
    border-bottom: 1px solid #e5eaf1;
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 28px;
}

.school-info { display: flex; align-items: center; gap: 12px; }

.school-logo {
    width: 45px;
    height: 45px;
    display: flex;
    align-items: center;
    justify-content: center;
}

.school-logo img { width: 100%; height: 100%; object-fit: contain; }

.school-info h3 { font-size: 14px; }
.school-info p { font-size: 12px; color: #7b8797; margin-top: 4px; }

.topbar-right { display: flex; align-items: center; gap: 14px; }

.rol-usuario {
    background: #edf3fa;
    color: #173852;
    padding: 9px 14px;
    border-radius: 7px;
    font-size: 12px;
    font-weight: bold;
}

.logout {
    color: white;
    background: #c83c3c;
    text-decoration: none;
    padding: 10px 14px;
    border-radius: 7px;
    font-size: 12px;
    font-weight: bold;
}

.menu-toggle {
    display: none;
    border: 0;
    background: #173852;
    color: white;
    border-radius: 6px;
    padding: 9px 11px;
    cursor: pointer;
}

.content {
    width: 100%;
    max-width: 1500px;
    padding: 28px;
    margin: 0 auto;
}

/* ENCABEZADO Y FILTROS */
.page-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
    margin-bottom: 22px;
}

.page-heading h1 { color: #172b4d; font-size: 25px; }

.panel {
    background: white;
    border-radius: 12px;
    padding: 21px;
    box-shadow: 0 3px 14px rgba(0,0,0,.045);
    margin-bottom: 20px;
}

.filtros {
    display: grid;
    grid-template-columns: 1fr 1fr auto;
    gap: 14px;
    align-items: end;
}

label {
    display: block;
    font-size: 12px;
    font-weight: bold;
    margin-bottom: 7px;
}

input[type="date"] {
    width: 100%;
    padding: 11px;
    border: 1px solid #dce3ed;
    border-radius: 7px;
    background: white;
}

.btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border: 0;
    border-radius: 7px;
    padding: 11px 17px;
    background: #2563eb;
    color: white;
    font-size: 12px;
    font-weight: bold;
    text-decoration: none;
    cursor: pointer;
}

.btn:hover { background: #1d4ed8; }

.stats {
    display: grid;
    grid-template-columns: repeat(5, minmax(0, 1fr));
    gap: 12px;
    margin-bottom: 20px;
}

.stat {
    background: white;
    border-radius: 10px;
    padding: 17px;
    box-shadow: 0 3px 12px rgba(0,0,0,.035);
}

.stat span { display: block; color: #718096; font-size: 12px; margin-bottom: 8px; }
.stat strong { font-size: 24px; color: #253047; }
.stat.present strong { color: #26965d; }
.stat.late strong { color: #347bb8; }
.stat.absent strong { color: #d74747; }
.stat.justified strong { color: #d18a2d; }

.section-title { font-size: 17px; margin-bottom: 15px; }

.summary-line {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 28px;
    font-size: 13px;
    line-height: 1.6;
}

.summary-line strong { color: #2563eb; font-size: 18px; }

.two-columns {
    display: grid;
    grid-template-columns: 1.15fr .85fr;
    gap: 18px;
}

.table-wrap { width: 100%; overflow-x: auto; }

table { width: 100%; border-collapse: collapse; min-width: 540px; }

th, td {
    text-align: left;
    padding: 11px 9px;
    border-bottom: 1px solid #edf0f5;
    font-size: 12px;
}

th {
    background: #f8fafc;
    color: #64748b;
    font-size: 10px;
    text-transform: uppercase;
}

tbody tr:hover { background: #fafcff; }

.red { color: #dc2626; font-weight: bold; }
.orange { color: #ca8a04; font-weight: bold; }
.green { color: #26965d; font-weight: bold; }

.empty {
    text-align: center;
    color: #718096;
    padding: 25px 12px;
    font-size: 12px;
}

.recommendation {
    background: #f8fafc;
    border-left: 3px solid #3978ed;
    padding: 12px 14px;
    border-radius: 6px;
    font-size: 12px;
    line-height: 1.5;
    margin-bottom: 9px;
}

/* ENCABEZADO DEL PDF: solo se muestra al imprimir */
.pdf-header { display: none; }

/* PDF: logo y solo la información importante */
@media print {
    @page { size: A4 landscape; margin: 9mm; }

    html, body { background: white !important; }
    .sidebar, .topbar, .filtros-panel, .page-heading, .no-print {
        display: none !important;
    }

    .main-content {
        width: 100% !important;
        margin: 0 !important;
    }

    .content {
        max-width: none !important;
        padding: 0 !important;
    }

    .pdf-header {
        display: flex !important;
        align-items: center;
        justify-content: center;
        gap: 15px;
        padding-bottom: 10px;
        margin-bottom: 12px;
        border-bottom: 1px solid #cbd5e1;
    }

    .pdf-header img {
        display: block;
        width: 62px;
        height: 62px;
        object-fit: contain;
    }

    .pdf-header h1 { font-size: 18px; margin-bottom: 3px; }
    .pdf-header h2 { font-size: 13px; margin-bottom: 3px; }
    .pdf-header p { font-size: 9px; margin-top: 2px; }

    .panel {
        box-shadow: none !important;
        border: 0 !important;
        border-radius: 0 !important;
        padding: 7px 3px !important;
        margin-bottom: 9px !important;
        break-inside: avoid;
    }

    .stats {
        grid-template-columns: repeat(5, 1fr);
        gap: 8px;
        margin-bottom: 8px;
    }

    .stat {
        box-shadow: none !important;
        border-bottom: 1px solid #dce3ed;
        border-radius: 0;
        padding: 7px 4px;
    }

    .stat span { font-size: 9px; margin-bottom: 3px; }
    .stat strong { font-size: 16px; }

    .section-title { font-size: 12px; margin-bottom: 7px; }
    .summary-line { font-size: 10px; gap: 18px; }
    .summary-line strong { font-size: 14px; }

    .two-columns { grid-template-columns: 1.15fr .85fr; gap: 12px; }
    table { min-width: 0; }
    th, td { font-size: 8px; padding: 5px; }
    .recommendation { font-size: 9px; padding: 6px 8px; margin-bottom: 5px; }

    * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
}

@media(max-width: 1000px) {
    .sidebar { width: 215px; flex-basis: 215px; }
    .main-content { width: calc(100% - 215px); margin-left: 215px; }
    .content { padding: 20px; }
    .stats { grid-template-columns: repeat(3, 1fr); }
    .two-columns { grid-template-columns: 1fr; }
}

@media(max-width: 700px) {
    .sidebar {
        position: relative;
        width: 100%;
        min-height: auto;
        padding: 12px 0;
    }

    .layout { display: block; }
    .brand { padding: 8px 10px 15px; }
    .brand img { width: 55px; height: 55px; }
    .menu { display: grid; grid-template-columns: repeat(2, 1fr); }
    .sidebar-bottom { display: none; }

    .main-content { width: 100%; margin: 0; }
    .topbar { padding: 12px 15px; height: auto; }
    .rol-usuario { display: none; }
    .content { padding: 16px 12px; }

    .filtros { grid-template-columns: 1fr; }
    .stats { grid-template-columns: repeat(2, 1fr); }
    .page-heading { align-items: flex-start; }
}
</style>
</head>

<body>
<div class="layout">

    <aside class="sidebar">
        <div class="brand">
            <img src="../../assets/img/LOGO_DE_COLEGIO.png" alt="Logo del Colegio Alpamayo">
            <h2>Colegio Alpamayo</h2>
        </div>

        <nav class="menu">
            <a href="../../index.php">Inicio</a>
            <a href="../estudiantes/">Estudiantes</a>
            <a href="../docentes/">Docentes</a>
            <a href="../aulas/">Aulas y Secciones</a>
            <a href="./" class="active">Supervisión de asistencia</a>
            <a href="../estadisticas/">Estadísticas</a>
            <a href="../usuarios/">Usuarios</a>
            <a href="../solicitudes/">Solicitudes</a>
            <a href="../configuracion/">Configuración</a>
        </nav>

        <div class="sidebar-bottom">COLEGIO ALPAMAYO · 2026</div>
    </aside>

    <main class="main-content">

        <header class="topbar">
            <button type="button" class="menu-toggle" id="menuToggle" aria-label="Abrir menú">☰</button>

            <div class="school-info">
                <div class="school-logo">
                    <img src="../../assets/img/LOGO_DE_COLEGIO.png" alt="Logo del Colegio Alpamayo">
                </div>
                <div>
                    <h3>Colegio Alpamayo</h3>
                    <p>Ate, Lima - 2026</p>
                </div>
            </div>

            <div class="topbar-right">
                <span class="rol-usuario">Administrador</span>
                <a href="../../logout.php" class="logout"
                   onclick="return confirm('¿Deseas cerrar sesión?');">Cerrar sesión</a>
            </div>
        </header>

        <section class="content">

            <!-- Encabezado que solo aparece en el PDF -->
            <div class="pdf-header">
                <img src="../../assets/img/LOGO_DE_COLEGIO.png" alt="Logo del Colegio Alpamayo">
                <div>
                    <h1>COLEGIO ALPAMAYO</h1>
                    <h2>REPORTE GENERAL DE ASISTENCIA</h2>
                    <p>
                        Periodo:
                        <?= h(date('d/m/Y', strtotime($fechaInicio))) ?>
                        al
                        <?= h(date('d/m/Y', strtotime($fechaFin))) ?>
                    </p>
                    <p>Administración escolar · Ate, Lima</p>
                </div>
            </div>

            <div class="page-heading">
                <h1>Reportes Inteligentes</h1>
                <button type="button" class="btn no-print" onclick="prepararImpresion()">
                    Descargar PDF
                </button>
            </div>

            <section class="panel filtros-panel no-print">
                <form method="GET" action="" class="filtros">
                    <div>
                        <label for="desde">Fecha inicial</label>
                        <input type="date" id="desde" name="desde"
                               value="<?= h($fechaInicio) ?>" max="<?= h($hoy) ?>" required>
                    </div>

                    <div>
                        <label for="hasta">Fecha final</label>
                        <input type="date" id="hasta" name="hasta"
                               value="<?= h($fechaFin) ?>" max="<?= h($hoy) ?>" required>
                    </div>

                    <button type="submit" class="btn">Generar análisis</button>
                </form>
            </section>

            <section class="stats">
                <article class="stat">
                    <span>Total de registros</span>
                    <strong><?= $totalRegistros ?></strong>
                </article>
                <article class="stat present">
                    <span>Presentes</span>
                    <strong><?= $presentes ?></strong>
                </article>
                <article class="stat late">
                    <span>Tardanzas</span>
                    <strong><?= $tardanzas ?></strong>
                </article>
                <article class="stat absent">
                    <span>Faltas</span>
                    <strong><?= $faltas ?></strong>
                </article>
                <article class="stat justified">
                    <span>Justificados</span>
                    <strong><?= $justificados ?></strong>
                </article>
            </section>

            <section class="panel">
                <h2 class="section-title">Resumen general</h2>
                <div class="summary-line">
                    <span>Porcentaje de asistencia: <strong><?= $porcentajeAsistencia ?>%</strong></span>
                    <span>Total de inasistencias: <strong><?= $totalInasistencias ?></strong></span>
                    <span>Periodo: <?= h(date('d/m/Y', strtotime($fechaInicio))) ?> – <?= h(date('d/m/Y', strtotime($fechaFin))) ?></span>
                </div>
            </section>

            <div class="two-columns">

                <section class="panel">
                    <h2 class="section-title">Resumen por aula</h2>

                    <?php if ($aulas): ?>
                        <div class="table-wrap">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Aula</th>
                                        <th>Asistencias</th>
                                        <th>Faltas</th>
                                        <th>Tardanzas</th>
                                        <th>Inasistencias</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($aulas as $aula): ?>
                                        <tr>
                                            <td>
                                                <?= h(ucfirst($aula['nivel'])) ?>
                                                <?= h($aula['grado']) ?>° <?= h($aula['seccion']) ?>
                                            </td>
                                            <td class="green"><?= (int)$aula['asistencias'] ?></td>
                                            <td class="red"><?= (int)$aula['faltas'] ?></td>
                                            <td class="orange"><?= (int)$aula['tardanzas'] ?></td>
                                            <td><?= (int)$aula['inasistencias'] ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="empty">No hay aulas registradas.</div>
                    <?php endif; ?>
                </section>

                <section class="panel">
                    <h2 class="section-title">Días con más faltas</h2>

                    <?php if ($dias): ?>
                        <div class="table-wrap">
                            <table>
                                <thead>
                                    <tr><th>Día</th><th>Total de faltas</th></tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($dias as $dia): ?>
                                        <tr>
                                            <td><?= h($nombresDias[(int)$dia['numero_dia']]) ?></td>
                                            <td class="red"><?= (int)$dia['total_faltas'] ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="empty">No hay faltas registradas en este periodo.</div>
                    <?php endif; ?>
                </section>

            </div>

            <section class="panel">
                <h2 class="section-title">Estudiantes que necesitan seguimiento</h2>

                <?php if ($estudiantes): ?>
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Código</th>
                                    <th>Estudiante</th>
                                    <th>Aula</th>
                                    <th>Faltas</th>
                                    <th>Tardanzas</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($estudiantes as $estudiante): ?>
                                    <tr>
                                        <td><?= h($estudiante['codigo']) ?></td>
                                        <td><?= h($estudiante['apellidos'] . ', ' . $estudiante['nombres']) ?></td>
                                        <td><?= h($estudiante['grado'] . '° ' . $estudiante['seccion']) ?></td>
                                        <td class="red"><?= (int)$estudiante['faltas'] ?></td>
                                        <td class="orange"><?= (int)$estudiante['tardanzas'] ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="empty">No se encontraron estudiantes con faltas o tardanzas.</div>
                <?php endif; ?>
            </section>

            <section class="panel">
                <h2 class="section-title">Conclusiones principales</h2>
                <?php foreach ($recomendaciones as $recomendacion): ?>
                    <div class="recommendation"><?= h($recomendacion) ?></div>
                <?php endforeach; ?>
            </section>

        </section>
    </main>
</div>

<script>
async function prepararImpresion() {
    const logo = document.querySelector('.pdf-header img');

    if (logo && !(logo.complete && logo.naturalWidth > 0)) {
        await new Promise(resolve => {
            logo.onload = resolve;
            logo.onerror = resolve;
        });
    }

    window.print();
}
</script>
</body>
</html>
