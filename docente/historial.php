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

$nombre = trim(
    ($_SESSION['nombres'] ?? '') . ' ' .
    ($_SESSION['apellidos'] ?? '')
);

function h($valor): string {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function formatoAula(array $aula): string {
    return ucfirst($aula['nivel']) . ' - ' .
        $aula['grado'] . '° ' . $aula['seccion'];
}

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

$aulaId = (int)($_GET['aula_id'] ?? 0);
$fechaDesde = trim($_GET['desde'] ?? '');
$fechaHasta = trim($_GET['hasta'] ?? '');
$estado = trim($_GET['estado'] ?? '');
$buscar = trim($_GET['buscar'] ?? '');

$estadosPermitidos = [
    'asistio',
    'falta',
    'tardanza',
    'justificado'
];

function fechaValida(string $fecha): bool {
    if ($fecha === '') {
        return true;
    }

    $formato = DateTime::createFromFormat('!Y-m-d', $fecha);

    return $formato && $formato->format('Y-m-d') === $fecha;
}

if (!fechaValida($fechaDesde) || !fechaValida($fechaHasta)) {
    $error = 'Una de las fechas seleccionadas no es válida.';
    $fechaDesde = '';
    $fechaHasta = '';
}

if ($fechaDesde !== '' && $fechaHasta !== '' && $fechaDesde > $fechaHasta) {
    $error = 'La fecha inicial no puede ser posterior a la fecha final.';
    $fechaDesde = '';
    $fechaHasta = '';
}

if ($estado !== '' && !in_array($estado, $estadosPermitidos, true)) {
    $estado = '';
    $error = 'El estado seleccionado no es válido.';
}

/* =====================================================
   VALIDAR AULA
===================================================== */

if ($aulaId > 0 && !in_array($aulaId, $aulasIds, true)) {
    $aulaId = 0;
    $error = 'El aula seleccionada no está asignada a tu cuenta.';
}

/* =====================================================
   CONSULTAR HISTORIAL REAL
===================================================== */

$sql = "
    SELECT
        asi.id,
        asi.fecha,
        asi.hora,
        asi.estado,
        asi.observacion,

        e.id AS estudiante_id,
        e.codigo,
        e.nombres,
        e.apellidos,

        a.grado,
        a.seccion,
        a.nivel

    FROM asistencias asi

    INNER JOIN estudiantes e
        ON e.id = asi.estudiante_id

    INNER JOIN aulas a
        ON a.id = e.aula_id

    INNER JOIN docente_aulas da
        ON da.aula_id = a.id
       AND da.docente_id = ?

    WHERE 1 = 1
";

$params = [$docenteId];

if ($aulaId > 0) {
    $sql .= " AND a.id = ?";
    $params[] = $aulaId;
}

if ($fechaDesde !== '') {
    $sql .= " AND asi.fecha >= ?";
    $params[] = $fechaDesde;
}

if ($fechaHasta !== '') {
    $sql .= " AND asi.fecha <= ?";
    $params[] = $fechaHasta;
}

if ($estado !== '') {
    $sql .= " AND asi.estado = ?";
    $params[] = $estado;
}

if ($buscar !== '') {
    $sql .= "
        AND (
            e.nombres LIKE ?
            OR e.apellidos LIKE ?
            OR e.codigo LIKE ?
        )
    ";

    $termino = '%' . $buscar . '%';

    $params[] = $termino;
    $params[] = $termino;
    $params[] = $termino;
}

$sql .= " ORDER BY asi.fecha DESC, asi.hora DESC, e.apellidos ASC";

$stmt = $conexion->prepare($sql);
$stmt->execute($params);

$historial = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* =====================================================
   CONTADORES DE RESULTADOS
===================================================== */

$total = count($historial);

$contadores = [
    'asistio' => 0,
    'falta' => 0,
    'tardanza' => 0,
    'justificado' => 0
];

foreach ($historial as $registro) {
    if (isset($contadores[$registro['estado']])) {
        $contadores[$registro['estado']]++;
    }
}

function textoEstado(string $estado): string {
    $textos = [
        'asistio' => 'Asistió',
        'falta' => 'Falta',
        'tardanza' => 'Tardanza',
        'justificado' => 'Justificado'
    ];

    return $textos[$estado] ?? ucfirst($estado);
}

?>

<!DOCTYPE html>
<html lang="es">

<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Historial de asistencia | Colegio Alpamayo</title>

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

/* MENÚ LATERAL */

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

/* CONTENIDO PRINCIPAL */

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

.botones-filtro {
    display: flex;
    gap: 9px;
    align-items: center;
}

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
    padding: 17px;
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

/* TABLA */

.tabla-contenedor {
    width: 100%;
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 850px;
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

.estado {
    display: inline-block;
    padding: 7px 10px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 600;
}

.estado.asistio {
    background: #e7f5ed;
    color: #166534;
}

.estado.falta {
    background: #fdeaea;
    color: #991b1b;
}

.estado.tardanza {
    background: #eaf2fc;
    color: #1d4ed8;
}

.estado.justificado {
    background: #fff3e4;
    color: #a65b0b;
}

.vacio {
    padding: 35px 20px;
    text-align: center;
    color: var(--muted);
    font-size: 13px;
}

.resultado-info {
    color: var(--muted);
    font-size: 12px;
    margin-bottom: 15px;
}

/* RESPONSIVE */

@media(max-width: 1100px) {
    .estadisticas {
        grid-template-columns: repeat(3, 1fr);
    }

    .filtros {
        grid-template-columns: repeat(2, 1fr);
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

    .encabezado {
        align-items: flex-start;
        flex-direction: column;
    }

    .encabezado h1 {
        font-size: 22px;
    }

    .filtros {
        grid-template-columns: 1fr;
    }

    .estadisticas {
        grid-template-columns: repeat(2, 1fr);
        gap: 10px;
    }

    .botones-filtro {
        flex-direction: column;
        align-items: stretch;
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

            <a href="historial.php" class="activo">
                Historial
            </a>

            <a href="reportes.php">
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

            <div class="encabezado">

                <div>
                    <div class="eyebrow">Control académico</div>

                    <h1>Historial de asistencia</h1>

                    <p>
                        Consulta los registros de asistencia de tus aulas asignadas.
                    </p>
                </div>

            </div>

            <?php if ($error !== ''): ?>
                <div class="error">
                    <?= h($error) ?>
                </div>
            <?php endif; ?>

            <!-- FILTROS -->

            <section class="panel">

                <h2>Filtros de búsqueda</h2>

                <form method="GET" action="historial.php" class="filtros">

                    <div class="campo">
                        <label for="aula_id">Aula</label>

                        <select name="aula_id" id="aula_id">

                            <option value="0">Todas mis aulas</option>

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
                        <label for="desde">Desde</label>

                        <input
                            type="date"
                            name="desde"
                            id="desde"
                            value="<?= h($fechaDesde) ?>"
                        >
                    </div>

                    <div class="campo">
                        <label for="hasta">Hasta</label>

                        <input
                            type="date"
                            name="hasta"
                            id="hasta"
                            value="<?= h($fechaHasta) ?>"
                        >
                    </div>

                    <div class="campo">
                        <label for="estado">Estado de asistencia</label>

                        <select name="estado" id="estado">

                            <option value="">Todos los estados</option>

                            <option value="asistio"
                                <?= $estado === 'asistio' ? 'selected' : '' ?>>
                                Asistió
                            </option>

                            <option value="falta"
                                <?= $estado === 'falta' ? 'selected' : '' ?>>
                                Falta
                            </option>

                            <option value="tardanza"
                                <?= $estado === 'tardanza' ? 'selected' : '' ?>>
                                Tardanza
                            </option>

                            <option value="justificado"
                                <?= $estado === 'justificado' ? 'selected' : '' ?>>
                                Justificado
                            </option>

                        </select>
                    </div>

                    <div class="campo">
                        <label for="buscar">Buscar estudiante</label>

                        <input
                            type="text"
                            name="buscar"
                            id="buscar"
                            placeholder="Nombre, apellido o código"
                            value="<?= h($buscar) ?>"
                        >
                    </div>

                    <div class="botones-filtro">

                        <button type="submit" class="btn">
                            Buscar registros
                        </button>

                        <a href="historial.php" class="btn btn-secundario">
                            Limpiar
                        </a>

                    </div>

                </form>

            </section>

            <!-- ESTADÍSTICAS -->

            <div class="estadisticas">

                <div class="estadistica">
                    <span>Total de registros</span>
                    <strong><?= $total ?></strong>
                </div>

                <div class="estadistica verde">
                    <span>Asistencias</span>
                    <strong><?= $contadores['asistio'] ?></strong>
                </div>

                <div class="estadistica rojo">
                    <span>Faltas</span>
                    <strong><?= $contadores['falta'] ?></strong>
                </div>

                <div class="estadistica azul">
                    <span>Tardanzas</span>
                    <strong><?= $contadores['tardanza'] ?></strong>
                </div>

                <div class="estadistica naranja">
                    <span>Justificados</span>
                    <strong><?= $contadores['justificado'] ?></strong>
                </div>

            </div>

            <!-- TABLA DEL HISTORIAL -->

            <section class="panel">

                <h2>Registros de asistencia</h2>

                <p class="resultado-info">
                    Se encontraron <?= $total ?> registros según los filtros seleccionados.
                </p>

                <div class="tabla-contenedor">

                    <table>

                        <thead>
                            <tr>
                                <th>N.º</th>
                                <th>Fecha</th>
                                <th>Hora</th>
                                <th>Código</th>
                                <th>Estudiante</th>
                                <th>Aula</th>
                                <th>Estado</th>
                                <th>Observación</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php if ($historial): ?>

                                <?php foreach ($historial as $indice => $registro): ?>

                                    <tr>

                                        <td><?= $indice + 1 ?></td>

                                        <td>
                                            <?= h(date('d/m/Y', strtotime($registro['fecha']))) ?>
                                        </td>

                                        <td>
                                            <?= $registro['hora']
                                                ? h(date('H:i', strtotime($registro['hora'])))
                                                : '-' ?>
                                        </td>

                                        <td>
                                            <?= h($registro['codigo']) ?>
                                        </td>

                                        <td>
                                            <?= h($registro['apellidos'] . ', ' . $registro['nombres']) ?>
                                        </td>

                                        <td>
                                            <?= h(formatoAula($registro)) ?>
                                        </td>

                                        <td>
                                            <span class="estado <?= h($registro['estado']) ?>">
                                                <?= h(textoEstado($registro['estado'])) ?>
                                            </span>
                                        </td>

                                        <td>
                                            <?= $registro['observacion'] !== null &&
                                                trim($registro['observacion']) !== ''
                                                ? h($registro['observacion'])
                                                : '-' ?>
                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            <?php else: ?>

                                <tr>
                                    <td colspan="8" class="vacio">
                                        No se encontraron registros de asistencia.
                                        Prueba cambiando los filtros o registra una asistencia primero.
                                    </td>
                                </tr>

                            <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </section>

        </section>

    </main>

</div>

</body>
</html>