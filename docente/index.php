
<?php
session_start();

require_once __DIR__ . '/../config/database.php';

// ============================================
// SEGURIDAD Y PERMISOS
// ============================================

if (!isset($_SESSION['usuario_id'])) {
    header('Location: ../login.php');
    exit;
}

if (($_SESSION['rol'] ?? '') !== 'docente') {
    if (($_SESSION['rol'] ?? '') === 'administrador') {
        header('Location: ../index.php');
    } else {
        header('Location: ../login.php');
    }
    exit;
}

$usuarioId = (int) $_SESSION['usuario_id'];

$nombre = trim(
    ($_SESSION['nombres'] ?? '') . ' ' .
    ($_SESSION['apellidos'] ?? '')
);

$fechaHoy = date('Y-m-d');
$mesActual = date('Y-m');

// ============================================
// OBTENER DOCENTE
// ============================================

$stmt = $conexion->prepare("
    SELECT id
    FROM docentes
    WHERE usuario_id = ?
    LIMIT 1
");
$stmt->execute([$usuarioId]);

$docente = $stmt->fetch();

if (!$docente) {
    http_response_code(403);
    exit('No existe un perfil docente asociado a esta cuenta.');
}

$docenteId = (int) $docente['id'];

// ============================================
// OBTENER AULAS ASIGNADAS
// ============================================

$stmt = $conexion->prepare("
    SELECT
        a.id,
        a.grado,
        a.seccion,
        a.nivel,
        COUNT(e.id) AS total_estudiantes
    FROM docente_aulas da
    INNER JOIN aulas a ON a.id = da.aula_id
    LEFT JOIN estudiantes e
        ON e.aula_id = a.id
       AND e.estado = 1
    WHERE da.docente_id = ?
    GROUP BY a.id, a.grado, a.seccion, a.nivel
    ORDER BY a.nivel, a.grado
");

$stmt->execute([$docenteId]);
$aulas = $stmt->fetchAll();

$aulaIds = array_map(
    fn($aula) => (int)$aula['id'],
    $aulas
);

$totalAulas = count($aulas);

$totalEstudiantes = array_sum(
    array_map(
        fn($aula) => (int)$aula['total_estudiantes'],
        $aulas
    )
);

// ============================================
// ESTADÍSTICAS DEL MES
// ============================================

$estadisticas = [
    'asistio' => 0,
    'falta' => 0,
    'tardanza' => 0,
    'justificado' => 0
];

if ($totalAulas > 0) {

    $marcas = implode(',', array_fill(0, $totalAulas, '?'));

    $sql = "
        SELECT
            estado,
            COUNT(*) AS total
        FROM asistencias
        WHERE fecha LIKE ?
          AND estudiante_id IN (
              SELECT id
              FROM estudiantes
              WHERE aula_id IN ($marcas)
                AND estado = 1
          )
        GROUP BY estado
    ";

    $stmt = $conexion->prepare($sql);
    $stmt->execute(array_merge(
        [$mesActual . '%'],
        $aulaIds
    ));

    foreach ($stmt->fetchAll() as $fila) {
        if (array_key_exists($fila['estado'], $estadisticas)) {
            $estadisticas[$fila['estado']] = (int)$fila['total'];
        }
    }
}

$totalRegistros = array_sum($estadisticas);

// ============================================
// ASISTENCIAS DE HOY
// ============================================

$asistenciaHoy = [
    'asistio' => 0,
    'falta' => 0,
    'tardanza' => 0,
    'justificado' => 0
];

if ($totalAulas > 0) {

    $marcas = implode(',', array_fill(0, $totalAulas, '?'));

    $sql = "
        SELECT estado, COUNT(*) AS total
        FROM asistencias
        WHERE fecha = ?
          AND estudiante_id IN (
              SELECT id
              FROM estudiantes
              WHERE aula_id IN ($marcas)
                AND estado = 1
          )
        GROUP BY estado
    ";

    $stmt = $conexion->prepare($sql);
    $stmt->execute(array_merge([$fechaHoy], $aulaIds));

    foreach ($stmt->fetchAll() as $fila) {
        if (array_key_exists($fila['estado'], $asistenciaHoy)) {
            $asistenciaHoy[$fila['estado']] = (int)$fila['total'];
        }
    }
}

// ============================================
// ÚLTIMOS REGISTROS
// ============================================

$ultimosRegistros = [];

if ($totalAulas > 0) {

    $marcas = implode(',', array_fill(0, $totalAulas, '?'));

    $sql = "
        SELECT
            e.nombres,
            e.apellidos,
            a.grado,
            a.seccion,
            asi.fecha,
            asi.hora,
            asi.estado,
            asi.observacion
        FROM asistencias asi
        INNER JOIN estudiantes e
            ON e.id = asi.estudiante_id
        INNER JOIN aulas a
            ON a.id = e.aula_id
        WHERE e.aula_id IN ($marcas)
        ORDER BY asi.fecha DESC, asi.hora DESC
        LIMIT 8
    ";

    $stmt = $conexion->prepare($sql);
    $stmt->execute($aulaIds);
    $ultimosRegistros = $stmt->fetchAll();
}

// ============================================
// FUNCIONES DE PRESENTACIÓN
// ============================================

function h($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function nombreAula($aula) {
    return $aula['grado'] . '° ' . $aula['seccion'];
}

function estadoTexto($estado) {
    $nombres = [
        'asistio' => 'Asistencia',
        'falta' => 'Falta',
        'tardanza' => 'Tardanza',
        'justificado' => 'Justificada'
    ];

    return $nombres[$estado] ?? ucfirst($estado);
}

function estadoClase($estado) {
    $clases = [
        'asistio' => 'verde',
        'falta' => 'rojo',
        'tardanza' => 'azul',
        'justificado' => 'naranja'
    ];

    return $clases[$estado] ?? '';
}

$mesNombre = [
    'January' => 'enero',
    'February' => 'febrero',
    'March' => 'marzo',
    'April' => 'abril',
    'May' => 'mayo',
    'June' => 'junio',
    'July' => 'julio',
    'August' => 'agosto',
    'September' => 'septiembre',
    'October' => 'octubre',
    'November' => 'noviembre',
    'December' => 'diciembre'
];

$mesTexto = $mesNombre[date('F')] . ' ' . date('Y');

?>

<!DOCTYPE html>
<html lang="es">

<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Panel docente | Colegio Alpamayo</title>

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
    font-weight: 700;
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

.welcome {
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

.welcome h1 {
    font-size: 26px;
    margin-bottom: 7px;
}

.welcome p {
    color: var(--muted);
    font-size: 14px;
}

.date-box {
    background: white;
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 14px 18px;
    min-width: 180px;
}

.date-box small {
    color: var(--muted);
    display: block;
    font-size: 10px;
    margin-bottom: 8px;
    text-transform: uppercase;
}

.date-box strong {
    font-size: 13px;
}

/* TARJETAS */

.stats {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 16px;
    margin-bottom: 24px;
}

.stat-card {
    background: white;
    border: 1px solid var(--border);
    border-radius: 11px;
    padding: 21px;
    min-height: 115px;
}

.stat-card .label {
    color: #707d8c;
    font-size: 13px;
    margin-bottom: 10px;
}

.stat-card .number {
    font-size: 29px;
    font-weight: 700;
}

.stat-card .detail {
    color: var(--muted);
    font-size: 11px;
    margin-top: 8px;
}

.stat-card.verde .number {
    color: var(--green);
}

.stat-card.rojo .number {
    color: var(--red);
}

.stat-card.azul .number {
    color: var(--blue);
}

.stat-card.naranja .number {
    color: var(--orange);
}

/* PANELES */

.grid-main {
    display: grid;
    grid-template-columns: 1.1fr .9fr;
    gap: 20px;
    align-items: start;
}

.panel {
    background: white;
    border: 1px solid var(--border);
    border-radius: 11px;
    padding: 22px;
    margin-bottom: 20px;
}

.panel-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 20px;
    gap: 10px;
}

.panel-header h2 {
    font-size: 16px;
}

.panel-header span {
    font-size: 11px;
    color: var(--muted);
}

/* AULAS */

.aulas-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 12px;
}

.aula {
    border: 1px solid var(--border);
    border-radius: 9px;
    padding: 16px;
    background: #fff;
}

.aula h3 {
    font-size: 16px;
    color: var(--navy);
    margin-bottom: 6px;
}

.aula p {
    color: var(--muted);
    font-size: 12px;
}

.aula .total {
    margin-top: 15px;
    font-size: 13px;
    font-weight: 600;
}

/* RESUMEN */

.resumen {
    display: flex;
    flex-direction: column;
    gap: 17px;
}

.resumen-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-size: 13px;
}

.resumen-left {
    display: flex;
    align-items: center;
    gap: 9px;
}

.punto {
    width: 9px;
    height: 9px;
    border-radius: 50%;
}

.punto.verde { background: var(--green); }
.punto.rojo { background: var(--red); }
.punto.azul { background: var(--blue); }
.punto.naranja { background: var(--orange); }

.resumen-row strong {
    font-size: 14px;
}

/* TABLA */

.table-wrap {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    font-size: 12px;
    white-space: nowrap;
}

th {
    background: #f7f8fa;
    color: #657386;
    text-align: left;
    padding: 13px 11px;
    font-weight: 600;
}

td {
    padding: 14px 11px;
    border-bottom: 1px solid #edf0f3;
}

.estado {
    display: inline-block;
    padding: 6px 9px;
    border-radius: 5px;
    font-size: 11px;
    font-weight: 600;
}

.estado.verde {
    background: #e7f5ed;
    color: var(--green);
}

.estado.rojo {
    background: #fdeaea;
    color: var(--red);
}

.estado.azul {
    background: #e9f2fb;
    color: var(--blue);
}

.estado.naranja {
    background: #fff2e3;
    color: var(--orange);
}

.vacio {
    padding: 25px;
    color: var(--muted);
    text-align: center;
    font-size: 13px;
}

/* RESPONSIVE */

@media(max-width: 1100px) {
    .stats {
        grid-template-columns: repeat(2, 1fr);
    }

    .grid-main {
        grid-template-columns: 1fr;
    }
}

@media(max-width: 700px) {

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

    .brand p {
        margin-top: 3px;
    }

    .menu {
        display: grid;
        grid-template-columns: repeat(2, 1fr);
    }

    .menu a {
        padding: 10px;
        font-size: 12px;
    }

    .sidebar-footer {
        display: none;
    }

    .layout {
        display: block;
    }

    .main {
        width: 100%;
        margin-left: 0;
    }

    .topbar {
        height: auto;
        padding: 14px;
    }

    .role {
        display: none;
    }

    .content {
        padding: 18px 14px;
    }

    .welcome {
        align-items: flex-start;
        flex-direction: column;
    }

    .welcome h1 {
        font-size: 22px;
    }

    .date-box {
        width: 100%;
    }

    .stats {
        gap: 10px;
    }

    .stat-card {
        padding: 15px;
        min-height: 105px;
    }

    .stat-card .number {
        font-size: 24px;
    }

    .aulas-grid {
        grid-template-columns: 1fr;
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

            <img
                src="../assets/img/LOGO_DE_COLEGIO.png"
                alt="Logo Colegio Alpamayo"
            >

            <div>
                <h2>Colegio Alpamayo</h2>
                <p>Panel del docente</p>
            </div>

        </div>

        <nav class="menu">

            <a href="index.php" class="activo">Inicio</a>

            <a href="asistencia.php">Registrar asistencia</a>

            <a href="estudiantes.php">Mis estudiantes</a>

            <a href="historial.php">Historial</a>

            <a href="reportes.php">Reportes</a>

        </nav>

        <div class="sidebar-footer">
            COLEGIO ALPAMAYO · 2026
        </div>

    </aside>

    <!-- CONTENIDO PRINCIPAL -->

    <main class="main">

        <header class="topbar">

            <div class="school-info">

                <img
                    src="../assets/img/LOGO_DE_COLEGIO.png"
                    alt="Escudo"
                >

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

            <div class="welcome">

                <div>
                    <div class="eyebrow">Panel de control</div>

                    <h1>¡Bienvenido, <?= h($nombre) ?>!</h1>

                </div>

                <div class="date-box">

                    <small>Fecha actual</small>

                    <strong>
                        <?= date('d/m/Y') ?>
                    </strong>

                </div>

            </div>

            <!-- ESTADÍSTICAS DEL MES -->

            <div class="panel-header">
                <h2>Asistencia del mes</h2>
                <span><?= h(ucfirst($mesTexto)) ?></span>
            </div>

            <div class="stats">

                <div class="stat-card verde">

                    <div class="label">Asistencia</div>

                    <div class="number">
                        <?= $estadisticas['asistio'] ?>
                    </div>

                    <div class="detail">Registros del mes</div>

                </div>

                <div class="stat-card rojo">

                    <div class="label">Falta</div>

                    <div class="number">
                        <?= $estadisticas['falta'] ?>
                    </div>

                    <div class="detail">Registros del mes</div>

                </div>

                <div class="stat-card azul">

                    <div class="label">Tardanzas</div>

                    <div class="number">
                        <?= $estadisticas['tardanza'] ?>
                    </div>

                    <div class="detail">Registros del mes</div>

                </div>

                <div class="stat-card naranja">

                    <div class="label">Justificadas</div>

                    <div class="number">
                        <?= $estadisticas['justificado'] ?>
                    </div>

                    <div class="detail">Registros del mes</div>

                </div>

            </div>

            <div class="grid-main">

                <div>

                    <!-- AULAS ASIGNADAS -->

                    <section class="panel">

                        <div class="panel-header">
                            <h2>Mis aulas asignadas</h2>
                            <span><?= $totalAulas ?> aulas</span>
                        </div>

                        <?php if ($aulas): ?>

                            <div class="aulas-grid">

                                <?php foreach ($aulas as $aula): ?>

                                    <div class="aula">

                                        <h3>
                                            <?= h(nombreAula($aula)) ?>
                                        </h3>

                                        <p>
                                            <?= h(ucfirst($aula['nivel'])) ?>
                                        </p>

                                        <div class="total">
                                            <?= (int)$aula['total_estudiantes'] ?>
                                            estudiantes activos
                                        </div>

                                    </div>

                                <?php endforeach; ?>

                            </div>

                        <?php else: ?>

                            <div class="vacio">
                                Todavía no tienes aulas asignadas.
                                Comunícate con el administrador.
                            </div>

                        <?php endif; ?>

                    </section>

                    <!-- ÚLTIMOS REGISTROS -->

                    <section class="panel">

                        <div class="panel-header">
                            <h2>Últimos registros de asistencia</h2>
                            <span>Actividad reciente</span>
                        </div>

                        <?php if ($ultimosRegistros): ?>

                            <div class="table-wrap">

                                <table>

                                    <thead>
                                        <tr>
                                            <th>Estudiante</th>
                                            <th>Aula</th>
                                            <th>Fecha</th>
                                            <th>Estado</th>
                                        </tr>
                                    </thead>

                                    <tbody>

                                        <?php foreach ($ultimosRegistros as $registro): ?>

                                            <tr>

                                                <td>
                                                    <?= h($registro['nombres'] . ' ' . $registro['apellidos']) ?>
                                                </td>

                                                <td>
                                                    <?= h($registro['grado'] . '° ' . $registro['seccion']) ?>
                                                </td>

                                                <td>
                                                    <?= date('d/m/Y', strtotime($registro['fecha'])) ?>
                                                </td>

                                                <td>
                                                    <span class="estado <?= h(estadoClase($registro['estado'])) ?>">
                                                        <?= h(estadoTexto($registro['estado'])) ?>
                                                    </span>
                                                </td>

                                            </tr>

                                        <?php endforeach; ?>

                                    </tbody>

                                </table>

                            </div>

                        <?php else: ?>

                            <div class="vacio">
                                Todavía no existen registros de asistencia.
                            </div>

                        <?php endif; ?>

                    </section>

                </div>

                <div>

                    <!-- RESUMEN DEL MES -->

                    <section class="panel">

                        <div class="panel-header">
                            <h2>Resumen del mes</h2>
                            <span><?= $totalRegistros ?> registros</span>
                        </div>

                        <div class="resumen">

                            <div class="resumen-row">
                                <div class="resumen-left">
                                    <span class="punto verde"></span>
                                    <span>Asistencias</span>
                                </div>
                                <strong><?= $estadisticas['asistio'] ?></strong>
                            </div>

                            <div class="resumen-row">
                                <div class="resumen-left">
                                    <span class="punto rojo"></span>
                                    <span>Faltas</span>
                                </div>
                                <strong><?= $estadisticas['falta'] ?></strong>
                            </div>

                            <div class="resumen-row">
                                <div class="resumen-left">
                                    <span class="punto azul"></span>
                                    <span>Tardanzas</span>
                                </div>
                                <strong><?= $estadisticas['tardanza'] ?></strong>
                            </div>

                            <div class="resumen-row">
                                <div class="resumen-left">
                                    <span class="punto naranja"></span>
                                    <span>Justificadas</span>
                                </div>
                                <strong><?= $estadisticas['justificado'] ?></strong>
                            </div>

                        </div>

                    </section>

                    <!-- ASISTENCIA DE HOY -->

                    <section class="panel">

                        <div class="panel-header">
                            <h2>Asistencia de hoy</h2>
                            <span><?= date('d/m/Y') ?></span>
                        </div>

                        <div class="resumen">

                            <div class="resumen-row">
                                <span>Asistieron</span>
                                <strong><?= $asistenciaHoy['asistio'] ?></strong>
                            </div>

                            <div class="resumen-row">
                                <span>Faltaron</span>
                                <strong><?= $asistenciaHoy['falta'] ?></strong>
                            </div>

                            <div class="resumen-row">
                                <span>Llegaron tarde</span>
                                <strong><?= $asistenciaHoy['tardanza'] ?></strong>
                            </div>

                            <div class="resumen-row">
                                <span>Justificadas</span>
                                <strong><?= $asistenciaHoy['justificado'] ?></strong>
                            </div>

                        </div>

                    </section>

                    <!-- TOTAL DE ESTUDIANTES -->

                    <section class="panel">

                        <div class="panel-header">
                            <h2>Mis estudiantes</h2>
                        </div>

                        <div class="number" style="font-size:34px;font-weight:700;">
                            <?= $totalEstudiantes ?>
                        </div>

                        <p style="font-size:12px;color:#8490a0;margin-top:7px;">
                            Estudiantes activos en tus aulas asignadas.
                        </p>

                    </section>

                </div>

            </div>

        </section>

    </main>

</div>

</body>
</html>
