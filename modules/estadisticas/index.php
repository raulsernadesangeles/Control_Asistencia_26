
<?php
require_once __DIR__ . '/../../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function es($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function porcentaje($parte, $total) {
    if ($total <= 0) {
        return 0;
    }

    return round(($parte / $total) * 100, 1);
}

// =====================================================
// FILTROS
// =====================================================

$fechaInicio = $_GET['fecha_inicio'] ?? date('Y-m-01');
$fechaFin = $_GET['fecha_fin'] ?? date('Y-m-d');
$nivel = $_GET['nivel'] ?? '';

$fechaValida = function ($fecha) {
    $d = DateTime::createFromFormat('Y-m-d', $fecha);
    return $d && $d->format('Y-m-d') === $fecha;
};

if (!$fechaValida($fechaInicio)) {
    $fechaInicio = date('Y-m-01');
}

if (!$fechaValida($fechaFin)) {
    $fechaFin = date('Y-m-d');
}

if ($fechaInicio > $fechaFin) {
    $temporal = $fechaInicio;
    $fechaInicio = $fechaFin;
    $fechaFin = $temporal;
}

if (!in_array($nivel, ['', 'primaria', 'secundaria'], true)) {
    $nivel = '';
}

$condicionNivel = '';
$paramsNivel = [];

if ($nivel !== '') {
    $condicionNivel = " AND a.nivel = ?";
    $paramsNivel[] = $nivel;
}

// =====================================================
// RESUMEN GENERAL
// =====================================================

// Estudiantes activos
$sqlEstudiantes = "
    SELECT COUNT(*)
    FROM estudiantes e
    LEFT JOIN aulas a ON a.id = e.aula_id
    WHERE e.estado = 1
";

if ($nivel !== '') {
    $sqlEstudiantes .= " AND a.nivel = ?";
}

$stmt = $conexion->prepare($sqlEstudiantes);
$stmt->execute($paramsNivel);
$totalEstudiantes = (int)$stmt->fetchColumn();

// Total de aulas
$sqlAulas = "SELECT COUNT(*) FROM aulas a WHERE 1=1";

if ($nivel !== '') {
    $sqlAulas .= " AND a.nivel = ?";
}

$stmt = $conexion->prepare($sqlAulas);
$stmt->execute($paramsNivel);
$totalAulas = (int)$stmt->fetchColumn();

// Total de docentes
$stmt = $conexion->query("
    SELECT COUNT(DISTINCT d.id)
    FROM docentes d
    INNER JOIN usuarios u ON u.id = d.usuario_id
    WHERE u.rol = 'docente'
");
$totalDocentes = (int)$stmt->fetchColumn();

// Total de usuarios activos
$stmt = $conexion->query(
    "SELECT COUNT(*) FROM usuarios WHERE estado = 1"
);
$totalUsuarios = (int)$stmt->fetchColumn();

// =====================================================
// RESUMEN DE ASISTENCIAS
// =====================================================

$sqlAsistencias = "
    SELECT
        COUNT(asi.id) AS total,
        COALESCE(SUM(asi.estado = 'asistio'), 0) AS presentes,
        COALESCE(SUM(asi.estado = 'tardanza'), 0) AS tardanzas,
        COALESCE(SUM(asi.estado = 'falta'), 0) AS faltas,
        COALESCE(SUM(asi.estado = 'justificado'), 0) AS justificados
    FROM asistencias asi
    INNER JOIN estudiantes e ON e.id = asi.estudiante_id
    LEFT JOIN aulas a ON a.id = e.aula_id
    WHERE asi.fecha BETWEEN ? AND ?
    $condicionNivel
";

$stmt = $conexion->prepare($sqlAsistencias);
$stmt->execute(array_merge(
    [$fechaInicio, $fechaFin],
    $paramsNivel
));

$resumen = $stmt->fetch();

$totalRegistros = (int)$resumen['total'];
$presentes = (int)$resumen['presentes'];
$tardanzas = (int)$resumen['tardanzas'];
$faltas = (int)$resumen['faltas'];
$justificados = (int)$resumen['justificados'];

$totalAsistencias = $presentes + $tardanzas;
$totalInasistencias = $faltas + $justificados;

$porcentajeAsistencia = porcentaje(
    $totalAsistencias,
    $totalRegistros
);

$porcentajeFaltas = porcentaje(
    $faltas,
    $totalRegistros
);

$porcentajeTardanzas = porcentaje(
    $tardanzas,
    $totalRegistros
);

$porcentajeJustificados = porcentaje(
    $justificados,
    $totalRegistros
);

// =====================================================
// ESTADÍSTICAS POR AULA
// =====================================================

$sqlAulasEstadisticas = "
    SELECT
        a.id,
        a.nivel,
        a.grado,
        a.seccion,
        COUNT(asi.id) AS registros,
        COALESCE(SUM(asi.estado = 'asistio'), 0) AS presentes,
        COALESCE(SUM(asi.estado = 'tardanza'), 0) AS tardanzas,
        COALESCE(SUM(asi.estado = 'falta'), 0) AS faltas,
        COALESCE(SUM(asi.estado = 'justificado'), 0) AS justificados
    FROM aulas a
    LEFT JOIN estudiantes e
        ON e.aula_id = a.id
        AND e.estado = 1
    LEFT JOIN asistencias asi
        ON asi.estudiante_id = e.id
        AND asi.fecha BETWEEN ? AND ?
    WHERE 1=1
    $condicionNivel
    GROUP BY a.id, a.nivel, a.grado, a.seccion
    ORDER BY
        CASE
            WHEN a.nivel = 'primaria' THEN 1
            WHEN a.nivel = 'secundaria' THEN 2
            ELSE 3
        END ASC,
        CAST(a.grado AS UNSIGNED) ASC,
        a.seccion ASC
";

$stmt = $conexion->prepare($sqlAulasEstadisticas);
$stmt->execute(array_merge(
    [$fechaInicio, $fechaFin],
    $paramsNivel
));

$aulasEstadisticas = $stmt->fetchAll();

// =====================================================
// ESTADÍSTICAS POR NIVEL
// =====================================================

$sqlNiveles = "
    SELECT
        a.nivel,
        COUNT(asi.id) AS registros,
        COALESCE(SUM(asi.estado = 'asistio'), 0) AS presentes,
        COALESCE(SUM(asi.estado = 'tardanza'), 0) AS tardanzas,
        COALESCE(SUM(asi.estado = 'falta'), 0) AS faltas,
        COALESCE(SUM(asi.estado = 'justificado'), 0) AS justificados
    FROM aulas a
    LEFT JOIN estudiantes e
        ON e.aula_id = a.id
        AND e.estado = 1
    LEFT JOIN asistencias asi
        ON asi.estudiante_id = e.id
        AND asi.fecha BETWEEN ? AND ?
    WHERE 1=1
    $condicionNivel
    GROUP BY a.nivel
    ORDER BY
        CASE
            WHEN a.nivel = 'primaria' THEN 1
            WHEN a.nivel = 'secundaria' THEN 2
            ELSE 3
        END
";

$stmt = $conexion->prepare($sqlNiveles);
$stmt->execute(array_merge(
    [$fechaInicio, $fechaFin],
    $paramsNivel
));

$estadisticasNiveles = $stmt->fetchAll();

// =====================================================
// EVOLUCIÓN DIARIA
// =====================================================

$sqlEvolucion = "
    SELECT
        asi.fecha,
        COUNT(asi.id) AS registros,
        COALESCE(SUM(asi.estado = 'asistio'), 0) AS presentes,
        COALESCE(SUM(asi.estado = 'tardanza'), 0) AS tardanzas,
        COALESCE(SUM(asi.estado = 'falta'), 0) AS faltas
    FROM asistencias asi
    INNER JOIN estudiantes e ON e.id = asi.estudiante_id
    LEFT JOIN aulas a ON a.id = e.aula_id
    WHERE asi.fecha BETWEEN ? AND ?
    $condicionNivel
    GROUP BY asi.fecha
    ORDER BY asi.fecha ASC
";

$stmt = $conexion->prepare($sqlEvolucion);
$stmt->execute(array_merge(
    [$fechaInicio, $fechaFin],
    $paramsNivel
));

$evolucion = $stmt->fetchAll();

$maxRegistros = 1;

foreach ($evolucion as $dia) {
    $maxRegistros = max(
        $maxRegistros,
        (int)$dia['registros']
    );
}

?>

<!DOCTYPE html>
<html lang="es">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Estadísticas | Colegio Alpamayo</title>

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, Helvetica, sans-serif;
    background: #f3f5f8;
    color: #29394d;
}


/* PANEL ADMINISTRATIVO: menú lateral azul compartido */
.layout-admin { display: flex; min-height: 100vh; }
.sidebar-admin {
    width: 245px; flex: 0 0 245px; min-height: 100vh;
    position: fixed; inset: 0 auto 0 0; z-index: 30;
    display: flex; flex-direction: column;
    background: #173852; color: #fff; padding: 20px 0;
}
.brand-admin { text-align: center; padding: 10px 15px 28px; }
.brand-admin img {
    width: 76px; height: 76px; object-fit: contain;
    display: block; margin: 0 auto 12px;
}
.brand-admin h2 { color: #fff; font-size: 17px; margin: 0; }
.menu-admin { display: flex; flex-direction: column; gap: 7px; padding: 0 13px; }
.menu-admin a {
    display: block; color: #e8edf5; text-decoration: none;
    font-size: 13px; padding: 12px 14px; border-radius: 6px;
    border: 1px solid transparent;
}
.menu-admin a:hover, .menu-admin a.active {
    color: #fff; background: #294f78; border-color: #456789;
}
.sidebar-bottom-admin {
    margin-top: auto; padding: 18px 12px 5px;
    text-align: center; color: #c7d3df; font-size: 10px;
}
.main-admin { width: calc(100% - 245px); margin-left: 245px; min-width: 0; }
.topbar-admin {
    height: 74px; background: #fff; border-bottom: 1px solid #e5eaf1;
    display: flex; align-items: center; justify-content: space-between;
    padding: 0 28px;
}
.school-admin { display: flex; align-items: center; gap: 12px; }
.school-admin .logo-admin {
    width: 45px; height: 45px; display: flex; align-items: center; justify-content: center;
}
.school-admin img { width: 100%; height: 100%; object-fit: contain; }
.school-admin h3 { font-size: 14px; margin: 0; }
.school-admin p { font-size: 12px; color: #7b8797; margin: 4px 0 0; }
.topbar-right-admin { display: flex; align-items: center; gap: 14px; }
.rol-admin {
    background: #edf3fa; color: #173852; padding: 9px 14px;
    border-radius: 7px; font-size: 12px; font-weight: bold;
}
.logout-admin {
    color: #fff; background: #c83c3c; text-decoration: none;
    padding: 10px 14px; border-radius: 7px; font-size: 12px; font-weight: bold;
}
.menu-toggle-admin {
    display: none; border: 0; background: #173852; color: #fff;
    border-radius: 6px; padding: 9px 11px; cursor: pointer;
}
@media(max-width: 700px) {
    .layout-admin { display: block; }
    .sidebar-admin {
        position: relative; width: 100%; min-height: auto; padding: 12px 0;
    }
    .brand-admin { padding: 8px 10px 15px; }
    .brand-admin img { width: 55px; height: 55px; }
    .menu-admin { display: grid; grid-template-columns: repeat(2, 1fr); }
    .sidebar-bottom-admin { display: none; }
    .main-admin { width: 100%; margin: 0; }
    .topbar-admin { padding: 12px 15px; height: auto; }
    .rol-admin { display: none; }
    .contenedor { margin: 20px auto; padding: 0 13px; }
}

.contenedor {
    max-width: 1450px;
    margin: 30px auto;
    padding: 0 25px;
}

.encabezado {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 25px;
}

.encabezado h1 {
    margin: 0 0 8px;
    color: #203650;
    font-size: 27px;
}

.encabezado p {
    margin: 0;
    color: #718096;
    font-size: 13px;
}

.filtros {
    display: flex;
    flex-wrap: wrap;
    align-items: end;
    gap: 13px;
    margin-bottom: 22px;
    padding: 20px;
    background: white;
    border: 1px solid #dce3eb;
    border-radius: 7px;
}

.campo {
    display: flex;
    flex-direction: column;
    gap: 7px;
}

.campo label {
    color: #53677f;
    font-size: 12px;
    font-weight: 600;
}

.campo input,
.campo select {
    min-width: 180px;
    padding: 11px;
    color: #29394d;
    background: white;
    border: 1px solid #bdc9d8;
    border-radius: 5px;
    font-family: inherit;
}

.boton {
    padding: 11px 18px;
    color: white;
    background: #294d73;
    border: 1px solid #294d73;
    border-radius: 5px;
    cursor: pointer;
    font-size: 13px;
    text-decoration: none;
}

.boton:hover {
    background: #1d3b5c;
}

.tarjetas {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 16px;
    margin-bottom: 22px;
}

.tarjeta {
    padding: 21px;
    background: white;
    border: 1px solid #dce3eb;
    border-radius: 7px;
}

.tarjeta .titulo {
    display: block;
    color: #718096;
    font-size: 12px;
}

.tarjeta h2 {
    margin: 12px 0 6px;
    color: #203650;
    font-size: 28px;
}

.tarjeta small {
    color: #718096;
    font-size: 11px;
}

.panel {
    margin-bottom: 22px;
    padding: 23px;
    background: white;
    border: 1px solid #dce3eb;
    border-radius: 7px;
}

.panel h2 {
    margin: 0 0 20px;
    color: #29394d;
    font-size: 18px;
}

.panel-descripcion {
    margin-top: -12px;
    margin-bottom: 20px;
    color: #718096;
    font-size: 12px;
}

.resumen-asistencia {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 14px;
}

.indicador {
    padding: 17px;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 6px;
}

.indicador span {
    display: block;
    margin-bottom: 8px;
    color: #718096;
    font-size: 12px;
}

.indicador strong {
    display: block;
    color: #203650;
    font-size: 23px;
}

.indicador small {
    color: #718096;
    font-size: 11px;
}

.barra-fondo {
    width: 100%;
    height: 8px;
    margin-top: 12px;
    overflow: hidden;
    background: #e8edf3;
    border-radius: 10px;
}

.barra {
    height: 100%;
    border-radius: 10px;
}

.barra-presente {
    background: #2875bd;
}

.barra-tardanza {
    background: #d99a20;
}

.barra-falta {
    background: #d94a4a;
}

.barra-justificado {
    background: #6384a7;
}

.tabla-contenedor {
    width: 100%;
    overflow-x: auto;
}

table {
    width: 100%;
    min-width: 720px;
    border-collapse: collapse;
}

th,
td {
    padding: 14px 12px;
    text-align: left;
    border-bottom: 1px solid #e1e6ed;
    font-size: 12px;
}

th {
    color: #53677f;
    background: #f3f5f8;
    font-weight: 600;
}

td {
    color: #29394d;
}

.numero-falta {
    color: #d73535;
    font-weight: 600;
}

.numero-tardanza {
    color: #b87900;
    font-weight: 600;
}

.numero-presente {
    color: #2875bd;
    font-weight: 600;
}

.nivel {
    display: inline-block;
    padding: 5px 9px;
    color: #294d73;
    background: #edf2f7;
    border: 1px solid #cbd4df;
    border-radius: 4px;
    font-size: 11px;
}

.vacio {
    padding: 25px;
    color: #718096;
    text-align: center;
}

.lista-evolucion {
    display: flex;
    flex-direction: column;
    gap: 16px;
}

.dia {
    display: grid;
    grid-template-columns: 105px 1fr 45px;
    align-items: center;
    gap: 12px;
}

.dia-fecha {
    color: #53677f;
    font-size: 12px;
}

.dia-barra-fondo {
    height: 13px;
    overflow: hidden;
    background: #edf1f5;
    border-radius: 5px;
}

.dia-barra {
    height: 100%;
    min-width: 2px;
    background: #326da5;
    border-radius: 5px;
}

.dia-total {
    color: #29394d;
    font-size: 12px;
    text-align: right;
}

.pie {
    padding: 15px 0;
    color: #718096;
    font-size: 11px;
    text-align: center;
}

@media(max-width: 1000px) {
    .tarjetas {
        grid-template-columns: repeat(2, 1fr);
    }

    .resumen-asistencia {
        grid-template-columns: repeat(2, 1fr);
    }
}

@media(max-width: 650px) {
    .contenedor {
        margin: 20px auto;
        padding: 0 13px;
    }

    .encabezado {
        align-items: flex-start;
        flex-direction: column;
    }

    .tarjetas,
    .resumen-asistencia {
        grid-template-columns: 1fr;
    }

    .filtros {
        align-items: stretch;
        flex-direction: column;
    }

    .campo input,
    .campo select {
        width: 100%;
    }

    .dia {
        grid-template-columns: 85px 1fr 35px;
    }
}

</style>

</head>

<body>

<div class="layout-admin">
    <aside class="sidebar-admin">
        <div class="brand-admin">
            <img src="../../assets/img/LOGO_DE_COLEGIO.png" alt="Logo del Colegio Alpamayo">
            <h2>Colegio Alpamayo</h2>
        </div>

        <nav class="menu-admin">
            <a href="../../index.php">Inicio</a>
            <a href="../estudiantes/">Estudiantes</a>
            <a href="../docentes/">Docentes</a>
            <a href="../aulas/">Aulas y Secciones</a>
            <a href="../reportes/" >Supervisión de asistencia</a>
            <a href="./" class="active">Estadísticas</a>
            <a href="../usuarios/">Usuarios</a>
            <a href="../solicitudes/">Solicitudes</a>
            <a href="../configuracion/">Configuración</a>
        </nav>

        <div class="sidebar-bottom-admin">COLEGIO ALPAMAYO · 2026</div>
    </aside>

    <main class="main-admin">
        <header class="topbar-admin">
            <button type="button" class="menu-toggle-admin" id="menuToggleAdmin">☰</button>
            <div class="school-admin">
                <div class="logo-admin">
                    <img src="../../assets/img/LOGO_DE_COLEGIO.png" alt="Logo del Colegio Alpamayo">
                </div>
                <div>
                    <h3>Colegio Alpamayo</h3>
                    <p>Ate, Lima - 2026</p>
                </div>
            </div>
            <div class="topbar-right-admin">
                <span class="rol-admin">Administrador</span>
                <a href="../../logout.php" class="logout-admin"
                   onclick="return confirm('¿Deseas cerrar sesión?');">Cerrar sesión</a>
            </div>
        </header>

<div class="contenedor">

    <!-- ENCABEZADO -->

    <div class="encabezado">

        <div>
            <h1>Estadísticas generales</h1>
            <p>
                Análisis del rendimiento y la asistencia estudiantil
                del Colegio Alpamayo.
            </p>
        </div>

        

    </div>

    <!-- FILTROS -->

    <form method="GET" class="filtros">

        <div class="campo">
            <label>Fecha inicial</label>
            <input
                type="date"
                name="fecha_inicio"
                value="<?= es($fechaInicio) ?>"
                required
            >
        </div>

        <div class="campo">
            <label>Fecha final</label>
            <input
                type="date"
                name="fecha_fin"
                value="<?= es($fechaFin) ?>"
                required
            >
        </div>

        <div class="campo">
            <label>Nivel educativo</label>

            <select name="nivel">

                <option value="">Todos los niveles</option>

                <option
                    value="primaria"
                    <?= $nivel === 'primaria' ? 'selected' : '' ?>
                >
                    Primaria
                </option>

                <option
                    value="secundaria"
                    <?= $nivel === 'secundaria' ? 'selected' : '' ?>
                >
                    Secundaria
                </option>

            </select>
        </div>

        <button type="submit" class="boton">
            Aplicar filtros
        </button>

        <a href="index.php" class="boton">
            Limpiar
        </a>

    </form>

    <!-- TARJETAS GENERALES -->

    <div class="tarjetas">

        <div class="tarjeta">
            <span class="titulo">Estudiantes activos</span>
            <h2><?= $totalEstudiantes ?></h2>
            <small>Estudiantes registrados</small>
        </div>

        <div class="tarjeta">
            <span class="titulo">Docentes registrados</span>
            <h2><?= $totalDocentes ?></h2>
            <small>Personal docente</small>
        </div>

        <div class="tarjeta">
            <span class="titulo">Aulas registradas</span>
            <h2><?= $totalAulas ?></h2>
            <small>Grados y secciones</small>
        </div>

        <div class="tarjeta">
            <span class="titulo">Usuarios activos</span>
            <h2><?= $totalUsuarios ?></h2>
            <small>Cuentas habilitadas</small>
        </div>

    </div>

    <!-- RESUMEN DE ASISTENCIA -->

    <div class="panel">

        <h2>Resumen de asistencia</h2>

        <p class="panel-descripcion">
            Registros comprendidos entre
            <?= es(date('d/m/Y', strtotime($fechaInicio))) ?>
            y
            <?= es(date('d/m/Y', strtotime($fechaFin))) ?>.
        </p>

        <div class="resumen-asistencia">

            <div class="indicador">

                <span>Asistencia general</span>

                <strong>
                    <?= $porcentajeAsistencia ?>%
                </strong>

                <small>
                    <?= $totalAsistencias ?> registros
                </small>

                <div class="barra-fondo">
                    <div
                        class="barra barra-presente"
                        style="width: <?= $porcentajeAsistencia ?>%"
                    ></div>
                </div>

            </div>

            <div class="indicador">

                <span>Faltas</span>

                <strong>
                    <?= $faltas ?>
                </strong>

                <small>
                    <?= $porcentajeFaltas ?>% de los registros
                </small>

                <div class="barra-fondo">
                    <div
                        class="barra barra-falta"
                        style="width: <?= $porcentajeFaltas ?>%"
                    ></div>
                </div>

            </div>

            <div class="indicador">

                <span>Tardanzas</span>

                <strong>
                    <?= $tardanzas ?>
                </strong>

                <small>
                    <?= $porcentajeTardanzas ?>% de los registros
                </small>

                <div class="barra-fondo">
                    <div
                        class="barra barra-tardanza"
                        style="width: <?= $porcentajeTardanzas ?>%"
                    ></div>
                </div>

            </div>

            <div class="indicador">

                <span>Justificadas</span>

                <strong>
                    <?= $justificados ?>
                </strong>

                <small>
                    <?= $porcentajeJustificados ?>% de los registros
                </small>

                <div class="barra-fondo">
                    <div
                        class="barra barra-justificado"
                        style="width: <?= $porcentajeJustificados ?>%"
                    ></div>
                </div>

            </div>

        </div>

        <p class="panel-descripcion" style="margin-top:20px; margin-bottom:0">
            Total de registros de asistencia: <strong><?= $totalRegistros ?></strong>.
            Las tardanzas se incluyen dentro del porcentaje de asistencia.
            Las faltas justificadas se muestran por separado.
        </p>

    </div>

    <!-- ESTADÍSTICAS POR NIVEL -->

    <div class="panel">

        <h2>Estadísticas por nivel educativo</h2>

        <div class="tabla-contenedor">

            <table>

                <thead>
                    <tr>
                        <th>Nivel</th>
                        <th>Registros</th>
                        <th>Presentes</th>
                        <th>Tardanzas</th>
                        <th>Faltas</th>
                        <th>Justificadas</th>
                        <th>Asistencia</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if (count($estadisticasNiveles) > 0): ?>

                        <?php foreach ($estadisticasNiveles as $n): ?>

                            <?php
                            $asistenciaNivel = porcentaje(
                                (int)$n['presentes'] + (int)$n['tardanzas'],
                                (int)$n['registros']
                            );
                            ?>

                            <tr>

                                <td>
                                    <span class="nivel">
                                        <?= es(ucfirst($n['nivel'])) ?>
                                    </span>
                                </td>

                                <td><?= (int)$n['registros'] ?></td>

                                <td class="numero-presente">
                                    <?= (int)$n['presentes'] ?>
                                </td>

                                <td class="numero-tardanza">
                                    <?= (int)$n['tardanzas'] ?>
                                </td>

                                <td class="numero-falta">
                                    <?= (int)$n['faltas'] ?>
                                </td>

                                <td><?= (int)$n['justificados'] ?></td>

                                <td>
                                    <strong><?= $asistenciaNivel ?>%</strong>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="7" class="vacio">
                                No hay datos disponibles para este filtro.
                            </td>
                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

    <!-- ESTADÍSTICAS POR AULA -->

    <div class="panel">

        <h2>Estadísticas por aula</h2>

        <p class="panel-descripcion">
            Las aulas se muestran en orden de nivel, grado y sección.
        </p>

        <div class="tabla-contenedor">

            <table>

                <thead>
                    <tr>
                        <th>Aula</th>
                        <th>Registros</th>
                        <th>Presentes</th>
                        <th>Tardanzas</th>
                        <th>Faltas</th>
                        <th>Justificadas</th>
                        <th>Asistencia</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if (count($aulasEstadisticas) > 0): ?>

                        <?php foreach ($aulasEstadisticas as $a): ?>

                            <?php
                            $asistenciaAula = porcentaje(
                                (int)$a['presentes'] + (int)$a['tardanzas'],
                                (int)$a['registros']
                            );
                            ?>

                            <tr>

                                <td>
                                    <?= es(ucfirst($a['nivel'])) ?>
                                    <?= es($a['grado']) ?>°
                                    <?= es($a['seccion']) ?>
                                </td>

                                <td><?= (int)$a['registros'] ?></td>

                                <td class="numero-presente">
                                    <?= (int)$a['presentes'] ?>
                                </td>

                                <td class="numero-tardanza">
                                    <?= (int)$a['tardanzas'] ?>
                                </td>

                                <td class="numero-falta">
                                    <?= (int)$a['faltas'] ?>
                                </td>

                                <td><?= (int)$a['justificados'] ?></td>

                                <td>
                                    <strong><?= $asistenciaAula ?>%</strong>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="7" class="vacio">
                                No hay aulas registradas.
                            </td>
                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

    <!-- EVOLUCIÓN DIARIA -->

    <div class="panel">

        <h2>Evolución diaria de registros</h2>

        <p class="panel-descripcion">
            Cantidad de registros de asistencia por día en el período seleccionado.
        </p>

        <?php if (count($evolucion) > 0): ?>

            <div class="lista-evolucion">

                <?php foreach ($evolucion as $dia): ?>

                    <?php
                    $ancho = porcentaje(
                        (int)$dia['registros'],
                        $maxRegistros
                    );
                    ?>

                    <div class="dia">

                        <span class="dia-fecha">
                            <?= es(date(
                                'd/m/Y',
                                strtotime($dia['fecha'])
                            )) ?>
                        </span>

                        <div class="dia-barra-fondo">
                            <div
                                class="dia-barra"
                                style="width: <?= $ancho ?>%"
                            ></div>
                        </div>

                        <span class="dia-total">
                            <?= (int)$dia['registros'] ?>
                        </span>

                    </div>

                <?php endforeach; ?>

            </div>

        <?php else: ?>

            <div class="vacio">
                No hay registros de asistencia durante el período seleccionado.
            </div>

        <?php endif; ?>

    </div>

    <div class="pie">
        Colegio Alpamayo - Sistema de Control de Asistencia Estudiantil
    </div>

</div>
    </main>
</div>

<script>
/* Actualiza los indicadores consultando nuevamente MySQL cada 30 segundos.
   Conserva los filtros de fecha y nivel que estén seleccionados. */
setInterval(() => {
    if (document.visibilityState === 'visible') {
        window.location.reload();
    }
}, 30000);
</script>

</body>
</html>
