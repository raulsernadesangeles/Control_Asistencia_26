<?php
session_start();

if (!isset($_SESSION['usuario_id'])) {
    header('Location: login.php');
    exit;
}

$rolActual = $_SESSION['rol'] ?? '';

if ($rolActual === 'docente') {
    header('Location: docente/index.php');
    exit;
}

if ($rolActual === 'alumno') {
    header('Location: alumno/index.php');
    exit;
}

if ($rolActual !== 'administrador') {
    header('Location: login.php');
    exit;
}

date_default_timezone_set('America/Lima');

require_once __DIR__ . '/config/database.php';

$pagina = "Inicio";

// DATOS DEL ADMINISTRADOR
$stmtUsuario = $conexion->prepare("
    SELECT nombres, apellidos
    FROM usuarios
    WHERE id = ?
    LIMIT 1
");
$stmtUsuario->execute([$_SESSION['usuario_id']]);
$usuarioActual = $stmtUsuario->fetch();

$nombreAdministrador = $usuarioActual
    ? trim($usuarioActual['nombres'] . ' ' . $usuarioActual['apellidos'])
    : 'Administrador';

// FECHAS
$fechaHoy = date('Y-m-d');
$fechaInicioSemana = date('Y-m-d', strtotime('monday this week'));
$fechaInicioMes = date('Y-m-01');

// INDICADORES PRINCIPALES
$stmt = $conexion->query("
    SELECT COUNT(*)
    FROM estudiantes
    WHERE estado = 1
");
$totalEstudiantes = (int)$stmt->fetchColumn();

$stmt = $conexion->query("
    SELECT COUNT(*)
    FROM aulas
");
$totalAulas = (int)$stmt->fetchColumn();

// ASISTENCIA DE HOY
$stmt = $conexion->prepare("
    SELECT
        SUM(CASE WHEN estado IN ('asistio', 'tardanza') THEN 1 ELSE 0 END) AS asistencias,
        SUM(CASE WHEN estado IN ('falta', 'justificado') THEN 1 ELSE 0 END) AS inasistencias,
        SUM(CASE WHEN estado = 'asistio' THEN 1 ELSE 0 END) AS presentes,
        SUM(CASE WHEN estado = 'tardanza' THEN 1 ELSE 0 END) AS tardanzas,
        SUM(CASE WHEN estado = 'falta' THEN 1 ELSE 0 END) AS faltas,
        SUM(CASE WHEN estado = 'justificado' THEN 1 ELSE 0 END) AS justificados
    FROM asistencias
    WHERE fecha = ?
");
$stmt->execute([$fechaHoy]);
$datosHoy = $stmt->fetch();

$asistenciasHoy = (int)($datosHoy['asistencias'] ?? 0);
$inasistenciasHoy = (int)($datosHoy['inasistencias'] ?? 0);

$totalRegistrosHoy = $asistenciasHoy + $inasistenciasHoy;

$porcentajeAsistenciaHoy = $totalRegistrosHoy > 0
    ? round(($asistenciasHoy / $totalRegistrosHoy) * 100, 1)
    : 0;

$porcentajeInasistenciaHoy = $totalRegistrosHoy > 0
    ? round(($inasistenciasHoy / $totalRegistrosHoy) * 100, 1)
    : 0;

// ASISTENCIA SEMANAL
$diasSemana = [
    'Monday' => 'Lun',
    'Tuesday' => 'Mar',
    'Wednesday' => 'Mié',
    'Thursday' => 'Jue',
    'Friday' => 'Vie'
];

$asistenciaSemanal = [];

$stmtSemana = $conexion->prepare("
    SELECT
        fecha,
        COUNT(*) AS total,
        SUM(CASE WHEN estado IN ('asistio', 'tardanza') THEN 1 ELSE 0 END) AS asistencias
    FROM asistencias
    WHERE fecha BETWEEN ? AND ?
    GROUP BY fecha
");

$stmtSemana->execute([$fechaInicioSemana, $fechaHoy]);

$resultadosSemana = [];

foreach ($stmtSemana->fetchAll() as $fila) {
    $resultadosSemana[$fila['fecha']] = $fila;
}

for ($i = 0; $i < 5; $i++) {
    $fechaDia = date(
        'Y-m-d',
        strtotime($fechaInicioSemana . " +$i days")
    );

    $nombreDia = date('l', strtotime($fechaDia));
    $etiquetaDia = $diasSemana[$nombreDia];

    $totalDia = (int)($resultadosSemana[$fechaDia]['total'] ?? 0);
    $asistenciasDia = (int)($resultadosSemana[$fechaDia]['asistencias'] ?? 0);

    $porcentajeDia = $totalDia > 0
        ? round(($asistenciasDia / $totalDia) * 100, 1)
        : 0;

    $asistenciaSemanal[] = [
        'dia' => $etiquetaDia,
        'porcentaje' => $porcentajeDia,
        'fecha' => $fechaDia
    ];
}

// RESUMEN MENSUAL
$stmtMes = $conexion->prepare("
    SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN estado IN ('asistio', 'tardanza') THEN 1 ELSE 0 END) AS asistencias,
        SUM(CASE WHEN estado IN ('falta', 'justificado') THEN 1 ELSE 0 END) AS inasistencias
    FROM asistencias
    WHERE fecha BETWEEN ? AND ?
");

$stmtMes->execute([$fechaInicioMes, $fechaHoy]);
$datosMes = $stmtMes->fetch();

$totalRegistrosMes = (int)($datosMes['total'] ?? 0);
$totalAsistenciasMes = (int)($datosMes['asistencias'] ?? 0);
$totalInasistenciasMes = (int)($datosMes['inasistencias'] ?? 0);

$porcentajeMes = $totalRegistrosMes > 0
    ? round(($totalAsistenciasMes / $totalRegistrosMes) * 100, 1)
    : 0;

$porcentajeInasistenciaMes = $totalRegistrosMes > 0
    ? round(($totalInasistenciasMes / $totalRegistrosMes) * 100, 1)
    : 0;

// FECHA DEL DASHBOARD
$fechaActualTexto = date('d/m/Y');

$nombreMeses = [
    1 => 'enero',
    2 => 'febrero',
    3 => 'marzo',
    4 => 'abril',
    5 => 'mayo',
    6 => 'junio',
    7 => 'julio',
    8 => 'agosto',
    9 => 'septiembre',
    10 => 'octubre',
    11 => 'noviembre',
    12 => 'diciembre'
];

$mesActual = $nombreMeses[(int)date('n')] . ' ' . date('Y');
?>

<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Colegio Alpamayo | Panel principal</title>

    <link rel="stylesheet" href="assets/css/style.css">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        /* MENU LATERAL */

        .sidebar .menu {
            display: flex;
            flex-direction: column;
            gap: 7px;
            width: 100%;
        }

        .sidebar .menu .menu-item {
            display: flex;
            align-items: center;
            width: calc(100% - 26px);
            min-height: 42px;
            margin: 0 13px;
            padding: 11px 14px;
            color: #e8edf5;
            background: transparent;
            border: 1px solid transparent;
            border-radius: 6px;
            text-decoration: none;
            font-family: Arial, Helvetica, sans-serif;
            font-size: 13px;
            font-weight: 400;
            line-height: 1.35;
            white-space: nowrap;
            box-sizing: border-box;
        }

        .sidebar .menu .menu-item:hover {
            color: #ffffff;
            background: #244466;
            border-color: #456789;
        }

        .sidebar .menu .menu-item.active {
            color: #ffffff;
            background: #294f78;
            border-color: #6685a5;
        }

        /* LOGO DEL COLEGIO */

        .sidebar .brand {
            width: 100% !important;
            min-width: 0 !important;
            height: auto !important;
            min-height: 0 !important;
            display: flex !important;
            flex-direction: column !important;
            align-items: center !important;
            justify-content: center !important;
            gap: 0 !important;
            padding: 22px 10px 28px !important;
            margin: 0 !important;
            overflow: hidden !important;
            box-sizing: border-box !important;
        }

        .sidebar .brand .brand-icon {
            width: 76px !important;
            height: 76px !important;
            min-width: 76px !important;
            min-height: 76px !important;
            max-width: 76px !important;
            max-height: 76px !important;
            flex: 0 0 76px !important;
            display: flex !important;
            align-items: center !important;
            justify-content: center !important;
            margin: 0 auto 12px !important;
            padding: 4px !important;
            overflow: hidden !important;
            border-radius: 12px !important;
            background: transparent !important;
            box-sizing: border-box !important;
        }

        .sidebar .brand .brand-icon img {
            display: block !important;
            position: static !important;
            width: 100% !important;
            height: 100% !important;
            min-width: 0 !important;
            min-height: 0 !important;
            max-width: 100% !important;
            max-height: 100% !important;
            object-fit: contain !important;
            transform: none !important;
            margin: 0 !important;
        }

        .sidebar .brand h2 {
            display: block !important;
            width: 100% !important;
            margin: 0 !important;
            padding: 0 4px !important;
            color: #ffffff !important;
            font-size: 17px !important;
            font-weight: 800 !important;
            line-height: 1.3 !important;
            text-align: center !important;
            overflow-wrap: break-word !important;
            box-sizing: border-box !important;
        }

        /* LOGO DE LA BARRA SUPERIOR */

        .topbar .school-info {
            display: flex !important;
            align-items: center !important;
            gap: 12px !important;
            min-width: 0 !important;
        }

        .topbar .school-info .school-logo {
            width: 46px !important;
            height: 46px !important;
            min-width: 46px !important;
            min-height: 46px !important;
            max-width: 46px !important;
            max-height: 46px !important;
            flex: 0 0 46px !important;
            display: flex !important;
            align-items: center !important;
            justify-content: center !important;
            padding: 3px !important;
            margin: 0 !important;
            overflow: hidden !important;
            border-radius: 10px !important;
            background: #ffffff !important;
            box-sizing: border-box !important;
        }

        .topbar .school-info .school-logo img {
            display: block !important;
            position: static !important;
            width: 100% !important;
            height: 100% !important;
            min-width: 0 !important;
            min-height: 0 !important;
            max-width: 100% !important;
            max-height: 100% !important;
            object-fit: contain !important;
            transform: none !important;
            margin: 0 !important;
        }

        .topbar .school-info > div:not(.school-logo) {
            min-width: 0 !important;
        }

        .topbar .school-info h3 {
            margin: 0 !important;
            line-height: 1.3 !important;
        }

        .topbar .school-info p {
            margin-top: 4px !important;
        }

        @media (max-width: 760px) {
            .sidebar .brand {
                padding: 18px 8px 22px !important;
            }

            .sidebar .brand .brand-icon {
                width: 65px !important;
                height: 65px !important;
                min-width: 65px !important;
                min-height: 65px !important;
                max-width: 65px !important;
                max-height: 65px !important;
                flex-basis: 65px !important;
            }

            .topbar .school-info .school-logo {
                width: 40px !important;
                height: 40px !important;
                min-width: 40px !important;
                min-height: 40px !important;
                max-width: 40px !important;
                max-height: 40px !important;
                flex-basis: 40px !important;
            }
        }

        /* AJUSTE DEL ASISTENTE DE REPORTES */
        .dashboard-grid {
            align-items: start;
        }

        .right-column {
            align-self: start;
            height: auto;
            min-height: 0;
        }

        .ai-panel {
            height: auto !important;
            min-height: 0 !important;
            align-self: start;
        }

        .ai-message {
            display: none;
            height: auto;
            min-height: 0;
            margin-top: 15px;
            padding: 15px;
            line-height: 1.6;
            white-space: normal;
            overflow-wrap: break-word;
        }

        .ai-message:empty {
            display: none !important;
        }
/* PREGUNTAS SUGERIDAS: SIEMPRE EN VERTICAL */
#aiSuggestions {
    display: flex !important;
    flex-direction: column !important;
    flex-wrap: nowrap !important;
    align-items: flex-start !important;
    justify-content: flex-start !important;
    gap: 10px !important;
    width: 100% !important;
}

#aiSuggestions strong {
    display: block !important;
    width: 100% !important;
}

#aiSuggestions .suggestion {
    display: block !important;
    width: fit-content !important;
    max-width: 100% !important;
    flex: none !important;
    margin: 0 !important;
}
    </style>
</head>

<body>

<div class="layout">

    <!-- MENU LATERAL -->

    <aside class="sidebar" id="sidebar">

        <div class="brand">

            <div class="brand-icon">
                <img src="assets/img/LOGO_DE_COLEGIO.png" alt="Logo del Colegio Alpamayo">
            </div>

            <h2>Colegio Alpamayo</h2>

        </div>

        <!-- MENU DEL ADMINISTRADOR -->

        <nav class="menu">

            <a href="index.php" class="menu-item active">
                Inicio
            </a>

            <a href="modules/estudiantes/" class="menu-item">
                Estudiantes
            </a>

            <a href="modules/docentes/" class="menu-item">
                Docentes
            </a>

            <a href="modules/aulas/" class="menu-item">
                Aulas y Secciones
            </a>

            <a href="modules/reportes/" class="menu-item">
                Supervisión de asistencia
            </a>

            <a href="modules/estadisticas/" class="menu-item">
                Estadísticas
            </a>

            <a href="modules/usuarios/" class="menu-item">
                Usuarios
            </a>

            <a href="modules/solicitudes/" class="menu-item">
                Solicitudes
            </a>

            <a href="modules/configuracion/" class="menu-item">
                Configuración
            </a>

        </nav>

        <div class="sidebar-bottom">
            <p class="version">COLEGIO ALPAMAYO · 2026</p>
        </div>

    </aside>

    <!-- CONTENIDO PRINCIPAL -->

    <main class="main-content">

        <header class="topbar">

            <button class="menu-toggle" id="menuToggle">☰</button>

            <div class="school-info">

                <div class="school-logo">
                    <img src="assets/img/LOGO_DE_COLEGIO.png" alt="Logo del Colegio Alpamayo">
                </div>

                <div>
                    <h3>Colegio Alpamayo</h3>
                    <p>Ate, Lima - 2026</p>
                </div>

            </div>

            <div class="topbar-right">

                <div class="usuario-topbar">

                    <span class="rol-usuario">
                        Administrador
                    </span>

                    <a href="logout.php"
                       class="boton-cerrar-sesion"
                       onclick="return confirm('¿Deseas cerrar sesión?');">
                        Cerrar sesión
                    </a>

                </div>

            </div>

        </header>
        <section class="content">

            <!-- BIENVENIDA -->

            <div class="welcome">

                <div>
                    <span class="eyebrow">PANEL DE CONTROL</span>

                    <h1>
                        ¡Bienvenido, <?= htmlspecialchars($nombreAdministrador, ENT_QUOTES, 'UTF-8') ?>!
                    </h1>
                </div>

                <div class="date-box">

                    <span>FECHA ACTUAL</span>

                    <strong id="currentDate">
                        <?= htmlspecialchars($fechaActualTexto) ?>
                    </strong>

                </div>

            </div>

            <!-- INDICADORES PRINCIPALES -->

            <section class="stats-grid">

                <article class="stat-card blue">

                    <div>
                        <p>Estudiantes registrados</p>
                        <h2><?= number_format($totalEstudiantes) ?></h2>
                        <small>Estudiantes activos</small>
                    </div>

                </article>

                <article class="stat-card green">

                    <div>
                        <p>Aulas y secciones</p>
                        <h2><?= number_format($totalAulas) ?></h2>
                        <small>Secciones registradas</small>
                    </div>

                </article>

                <article class="stat-card purple">

                    <div>
                        <p>Asistencias de hoy</p>
                        <h2><?= number_format($asistenciasHoy) ?></h2>
                        <small><?= $porcentajeAsistenciaHoy ?>% de los registros de hoy</small>
                    </div>

                </article>

                <article class="stat-card red">

                    <div>
                        <p>Inasistencias de hoy</p>
                        <h2><?= number_format($inasistenciasHoy) ?></h2>
                        <small><?= $porcentajeInasistenciaHoy ?>% de los registros de hoy</small>
                    </div>

                </article>

            </section>

            <!-- GRAFICOS Y ASISTENTE IA -->

            <section class="dashboard-grid">

                <div class="left-column">

                    <!-- ASISTENCIA SEMANAL -->

                    <article class="panel">

                        <div class="panel-header">

                            <div>
                                <h3>Asistencia semanal</h3>
                            </div>

                            <span class="tag">Esta semana</span>

                        </div>

                        <div class="chart">

                            <div class="chart-labels">
                                <span>100%</span>
                                <span>75%</span>
                                <span>50%</span>
                                <span>25%</span>
                                <span>0%</span>
                            </div>

                            <div class="chart-area">

                                <div class="grid-lines">
                                    <i></i>
                                    <i></i>
                                    <i></i>
                                    <i></i>
                                    <i></i>
                                </div>

                                <div class="bars">

                                    <?php foreach ($asistenciaSemanal as $dia): ?>

                                        <div class="bar-column">

                                            <div
                                                class="bar <?= $dia['fecha'] === $fechaHoy ? 'today' : '' ?>"
                                                style="height: <?= max(0, min(100, $dia['porcentaje'])) ?>%"
                                                title="<?= $dia['porcentaje'] ?>% de asistencia"
                                            ></div>

                                            <span><?= htmlspecialchars($dia['dia']) ?></span>

                                        </div>

                                    <?php endforeach; ?>

                                </div>

                            </div>

                        </div>

                    </article>

                    <!-- RESUMEN MENSUAL -->

                    <article class="panel monthly-panel">

                        <div class="panel-header">

                            <div>
                                <h3>Resumen de asistencia</h3>
                            </div>

                            <span class="tag">
                                <?= htmlspecialchars($mesActual) ?>
                            </span>

                        </div>

                        <div class="monthly-content">

                            <div
                                class="donut"
                                style="background: conic-gradient(#3978ed 0% <?= $porcentajeMes ?>%, #ef5350 <?= $porcentajeMes ?>% 100%);"
                            >

                                <div>
                                    <strong><?= $porcentajeMes ?>%</strong>
                                    <span>Asistencia general</span>
                                </div>

                            </div>

                            <div class="legend">

                                <div>
                                    <i class="dot blue-dot"></i>
                                    <span>Asistencias</span>

                                    <strong>
                                        <?= number_format($totalAsistenciasMes) ?>
                                        (<?= $porcentajeMes ?>%)
                                    </strong>
                                </div>

                                <div>
                                    <i class="dot red-dot"></i>
                                    <span>Inasistencias</span>

                                    <strong>
                                        <?= number_format($totalInasistenciasMes) ?>
                                        (<?= $porcentajeInasistenciaMes ?>%)
                                    </strong>
                                </div>

                            </div>

                        </div>

                    </article>

                </div>
                <!-- ASISTENTE INTELIGENTE -->

                <div class="right-column">

                    <article class="panel ai-panel">

                        <div class="ai-heading">

                            <div>
                                <h3>Asistente de Reportes</h3>
                                <p>Consulta información sobre la asistencia de los estudiantes.</p>
                            </div>

                            <span class="ai-badge">IA</span>

                        </div>

                        <!-- FORMULARIO DE CONSULTA -->

                        <form class="ai-form" id="aiForm">

                            <input
                                type="text"
                                id="aiQuestion"
                                name="pregunta"
                                placeholder="Escribe una pregunta..."
                                autocomplete="off"
                            >

                            <button type="submit" id="aiSubmit">
                                Consultar
                            </button>

                            <button
                                type="button"
                                id="aiClear"
                                class="ai-clear-button"
                            >
                                Vaciar
                            </button>

                        </form>

                        <!-- PREGUNTAS SUGERIDAS -->

                        <div class="suggestions" id="aiSuggestions">

                            <strong>Preguntas sugeridas</strong>

                            <button
                                type="button"
                                class="suggestion"
                                data-question="¿Qué aula tiene más faltas?"
                            >
                                ¿Qué aula tiene más faltas?
                            </button>

                            <button
                                type="button"
                                class="suggestion"
                                data-question="¿Qué estudiantes llegaron tarde?"
                            >
                                ¿Qué estudiantes llegaron tarde?
                            </button>

                            <button
                                type="button"
                                class="suggestion"
                                data-question="¿Qué estudiantes faltaron?"
                            >
                                ¿Qué estudiantes faltaron?
                            </button>

                            <button
                                type="button"
                                class="suggestion"
                                data-question="¿Cuántos estudiantes asistieron hoy?"
                            >
                                ¿Cuántos estudiantes asistieron hoy?
                            </button>

                        </div>

                        <!-- RESULTADO DEL ASISTENTE -->

                        <div
                            id="aiMessage"
                            class="ai-message"
                            style="display:none;"
                            aria-live="polite"
                        ></div>

                    </article>

                </div>

            </section>

            <!-- PIE DE PAGINA -->

            <footer class="footer">

                <p>
                    © 2026 Colegio Alpamayo · Sistema de Control de Asistencia Estudiantil
                </p>

            </footer>

        </section>

    </main>

</div>

<script src="assets/js/main.js"></script>

</body>
</html>