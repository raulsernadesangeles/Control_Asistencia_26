
<?php
session_start();

require_once __DIR__ . '/../config/database.php';

// =====================================================
// SEGURIDAD
// =====================================================

if (!isset($_SESSION['usuario_id'])) {
    header('Location: ../login.php');
    exit;
}

if (($_SESSION['rol'] ?? '') !== 'docente') {
    header('Location: ../login.php');
    exit;
}

$usuarioId = (int) $_SESSION['usuario_id'];

$nombre = trim(
    ($_SESSION['nombres'] ?? '') . ' ' .
    ($_SESSION['apellidos'] ?? '')
);

date_default_timezone_set('America/Lima');

$hoy = date('Y-m-d');
$mensaje = '';
$error = '';

if (empty($_SESSION['csrf_asistencia'])) {
    $_SESSION['csrf_asistencia'] = bin2hex(random_bytes(32));
}

function h($valor): string {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function formatoAula(array $aula): string {
    return ucfirst($aula['nivel']) . ' - ' .
        $aula['grado'] . '° ' . $aula['seccion'];
}

// =====================================================
// OBTENER PERFIL DEL DOCENTE
// =====================================================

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

// =====================================================
// OBTENER SOLAMENTE SUS AULAS ASIGNADAS
// =====================================================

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

// =====================================================
// FILTROS
// =====================================================

$fecha = $_GET['fecha'] ?? $hoy;
$aulaId = (int)($_GET['aula_id'] ?? 0);

$fechaValida = DateTime::createFromFormat('!Y-m-d', $fecha);

if (
    !$fechaValida ||
    $fechaValida->format('Y-m-d') !== $fecha ||
    $fecha > $hoy
) {
    $fecha = $hoy;
}

// =====================================================
// GUARDAR ASISTENCIA
// =====================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['guardar'])) {

    try {

        if (
            !hash_equals(
                $_SESSION['csrf_asistencia'],
                $_POST['csrf_token'] ?? ''
            )
        ) {
            throw new Exception('La sesión del formulario ha caducado. Recarga la página.');
        }

        $aulaId = (int)($_POST['aula_id'] ?? 0);
        $fecha = $_POST['fecha'] ?? '';
        $estados = $_POST['estado'] ?? [];
        $observaciones = $_POST['observacion'] ?? [];

        // Validar fecha
        $fechaValida = DateTime::createFromFormat('!Y-m-d', $fecha);

        if (
            !$fechaValida ||
            $fechaValida->format('Y-m-d') !== $fecha
        ) {
            throw new Exception('La fecha seleccionada no es válida.');
        }

        if ($fecha > $hoy) {
            throw new Exception('No puedes registrar asistencia para una fecha futura.');
        }

        // Verificar que el aula pertenezca al docente
        $stmt = $conexion->prepare("
            SELECT a.id
            FROM docente_aulas da
            INNER JOIN aulas a ON a.id = da.aula_id
            WHERE da.docente_id = ?
              AND a.id = ?
            LIMIT 1
        ");

        $stmt->execute([$docenteId, $aulaId]);

        if (!$stmt->fetch()) {
            throw new Exception('No tienes autorización para registrar asistencia en esa aula.');
        }

        // Obtener estudiantes activos del aula
        $stmt = $conexion->prepare("
            SELECT id
            FROM estudiantes
            WHERE aula_id = ?
              AND estado = 1
            ORDER BY apellidos, nombres
        ");

        $stmt->execute([$aulaId]);
        $estudiantesIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (!$estudiantesIds) {
            throw new Exception('No hay estudiantes activos en esta aula.');
        }

        if (!is_array($estados) || count($estados) !== count($estudiantesIds)) {
            throw new Exception('Debes registrar el estado de todos los estudiantes.');
        }

        $permitidos = [
            'asistio',
            'falta',
            'tardanza',
            'justificado'
        ];

        // Comprobar que no se hayan enviado estudiantes ajenos al aula
        $idsValidos = array_map('intval', $estudiantesIds);

        foreach ($estados as $id => $estado) {

            $id = (int)$id;

            if (
                !in_array($id, $idsValidos, true) ||
                !in_array($estado, $permitidos, true)
            ) {
                throw new Exception('Se encontraron datos de asistencia no válidos.');
            }
        }

        $conexion->beginTransaction();

        $buscar = $conexion->prepare("
            SELECT id
            FROM asistencias
            WHERE estudiante_id = ?
              AND fecha = ?
            LIMIT 1
        ");

        $actualizar = $conexion->prepare("
            UPDATE asistencias
            SET hora = ?,
                estado = ?,
                observacion = ?,
                registrado_por = ?
            WHERE id = ?
        ");

        $insertar = $conexion->prepare("
            INSERT INTO asistencias
            (
                estudiante_id,
                fecha,
                hora,
                estado,
                observacion,
                registrado_por
            )
            VALUES (?, ?, ?, ?, ?, ?)
        ");

        $cantidad = 0;

        foreach ($estudiantesIds as $estudianteId) {

            $estudianteId = (int)$estudianteId;
            $estado = $estados[$estudianteId] ?? '';

            if (!in_array($estado, $permitidos, true)) {
                throw new Exception('Falta seleccionar un estado para un estudiante.');
            }

            $observacion = trim(
                $observaciones[$estudianteId] ?? ''
            );

            if (mb_strlen($observacion) > 500) {
                throw new Exception('Una observación supera los 500 caracteres.');
            }

            $observacion = $observacion !== ''
                ? $observacion
                : null;

            $hora = date('H:i:s');

            $buscar->execute([$estudianteId, $fecha]);
            $existente = $buscar->fetch(PDO::FETCH_ASSOC);

            if ($existente) {

                $actualizar->execute([
                    $hora,
                    $estado,
                    $observacion,
                    $usuarioId,
                    $existente['id']
                ]);

            } else {

                $insertar->execute([
                    $estudianteId,
                    $fecha,
                    $hora,
                    $estado,
                    $observacion,
                    $usuarioId
                ]);
            }

            $cantidad++;
        }

        $conexion->commit();

        // Evitar reenviar el formulario al actualizar el navegador
        header(
            'Location: asistencia.php?aula_id=' .
            $aulaId .
            '&fecha=' . urlencode($fecha) .
            '&guardado=' . $cantidad
        );

        exit;

    } catch (Throwable $e) {

        if ($conexion->inTransaction()) {
            $conexion->rollBack();
        }

        $error = $e->getMessage();
    }
}

// =====================================================
// MENSAJE DE CONFIRMACIÓN
// =====================================================

if (isset($_GET['guardado'])) {
    $cantidad = max(0, (int)$_GET['guardado']);
    $mensaje = "Se guardó correctamente la asistencia de {$cantidad} estudiantes.";
}

// =====================================================
// VERIFICAR AULA SELECCIONADA
// =====================================================

$aulaSeleccionada = null;

foreach ($aulas as $aula) {
    if ((int)$aula['id'] === $aulaId) {
        $aulaSeleccionada = $aula;
        break;
    }
}

if ($aulaId > 0 && !$aulaSeleccionada) {
    $aulaId = 0;
    $error = 'El aula seleccionada no está asignada a tu cuenta.';
}

// =====================================================
// OBTENER ESTUDIANTES Y ASISTENCIAS DEL DÍA
// =====================================================

$estudiantes = [];

if ($aulaSeleccionada) {

    $stmt = $conexion->prepare("
        SELECT
            e.id,
            e.codigo,
            e.nombres,
            e.apellidos,
            asi.estado AS estado_asistencia,
            asi.observacion,
            asi.hora
        FROM estudiantes e
        LEFT JOIN asistencias asi
            ON asi.estudiante_id = e.id
           AND asi.fecha = ?
        WHERE e.aula_id = ?
          AND e.estado = 1
        ORDER BY e.apellidos, e.nombres
    ");

    $stmt->execute([$fecha, $aulaId]);
    $estudiantes = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// =====================================================
// CONTADORES
// =====================================================

$total = count($estudiantes);

$contadores = [
    'asistio' => 0,
    'falta' => 0,
    'tardanza' => 0,
    'justificado' => 0
];

$registrados = 0;

foreach ($estudiantes as $estudiante) {

    $estado = $estudiante['estado_asistencia'];

    if ($estado !== null && isset($contadores[$estado])) {
        $contadores[$estado]++;
        $registrados++;
    }
}

?>

<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Registrar asistencia | Colegio Alpamayo</title>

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

.fecha-actual {
    background: white;
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 14px 18px;
    min-width: 170px;
}

.fecha-actual small {
    color: var(--muted);
    display: block;
    font-size: 10px;
    margin-bottom: 8px;
    text-transform: uppercase;
}

.fecha-actual strong {
    font-size: 13px;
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

.mensaje,
.error {
    padding: 14px 16px;
    border-radius: 8px;
    margin-bottom: 18px;
    font-size: 13px;
}

.mensaje {
    background: #e7f5ed;
    color: #166534;
    border: 1px solid #c8ead5;
}

.error {
    background: #fdeaea;
    color: #991b1b;
    border: 1px solid #f5cccc;
}

/* FILTROS */

.filtros {
    display: grid;
    grid-template-columns: 1fr 1fr auto;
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
.campo select,
.observacion {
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
.campo select:focus,
.observacion:focus {
    border-color: #347bb8;
    box-shadow: 0 0 0 3px rgba(52,123,184,.10);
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
    min-width: 750px;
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

.estado-select {
    width: 155px;
    padding: 10px;
    border: 1px solid #dce3ed;
    border-radius: 7px;
    background: white;
    font-size: 12px;
    color: var(--text);
}

.observacion {
    min-width: 180px;
    padding: 10px;
    font-size: 12px;
}

/* BOTÓN GUARDAR */

.acciones {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-top: 22px;
}

.contador {
    font-size: 12px;
    color: var(--muted);
}

.vacio {
    padding: 35px 20px;
    text-align: center;
    color: var(--muted);
    font-size: 13px;
}

/* RESPONSIVE */

@media(max-width: 1100px) {
    .estadisticas {
        grid-template-columns: repeat(3, 1fr);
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

    .fecha-actual {
        width: 100%;
    }

    .filtros {
        grid-template-columns: 1fr;
    }

    .estadisticas {
        grid-template-columns: repeat(2, 1fr);
        gap: 10px;
    }

    .acciones {
        align-items: stretch;
        flex-direction: column;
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

            <a href="asistencia.php" class="activo">
                Registrar asistencia
            </a>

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

                    <h1>Registrar asistencia</h1>

                    <p>
                        Registra y consulta la asistencia de los estudiantes
                        de tus aulas asignadas.
                    </p>
                </div>

                <div class="fecha-actual">
                    <small>Fecha actual</small>
                    <strong><?= date('d/m/Y') ?></strong>
                </div>

            </div>

            <?php if ($mensaje): ?>
                <div class="mensaje">
                    <?= h($mensaje) ?>
                </div>
            <?php endif; ?>

            <?php if ($error): ?>
                <div class="error">
                    <?= h($error) ?>
                </div>
            <?php endif; ?>

            <!-- SELECCIÓN DE AULA Y FECHA -->

            <section class="panel">

                <h2>Seleccionar aula y fecha</h2>

                <?php if (count($aulas) > 0): ?>

                    <form method="GET" class="filtros">

                        <div class="campo">

                            <label for="aula_id">
                                Aula asignada
                            </label>

                            <select name="aula_id"
                                    id="aula_id"
                                    required>

                                <option value="">
                                    Seleccionar aula
                                </option>

                                <?php foreach ($aulas as $aula): ?>

                                    <option
                                        value="<?= (int)$aula['id'] ?>"
                                        <?= $aulaId === (int)$aula['id'] ? 'selected' : '' ?>
                                    >
                                        <?= h(formatoAula($aula)) ?>
                                        (<?= (int)$aula['total_estudiantes'] ?> estudiantes)
                                    </option>

                                <?php endforeach; ?>

                            </select>

                        </div>

                        <div class="campo">

                            <label for="fecha">
                                Fecha de asistencia
                            </label>

                            <input
                                type="date"
                                name="fecha"
                                id="fecha"
                                value="<?= h($fecha) ?>"
                                max="<?= h($hoy) ?>"
                                required
                            >

                        </div>

                        <button type="submit" class="btn">
                            Consultar estudiantes
                        </button>

                    </form>

                <?php else: ?>

                    <div class="vacio">
                        Todavía no tienes aulas asignadas.
                        Comunícate con el administrador.
                    </div>

                <?php endif; ?>

            </section>

            <?php if ($aulaSeleccionada): ?>

                <!-- ESTADÍSTICAS -->

                <div class="estadisticas">

                    <div class="estadistica">
                        <span>Total estudiantes</span>
                        <strong><?= $total ?></strong>
                    </div>

                    <div class="estadistica verde">
                        <span>Presentes</span>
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

                <!-- LISTADO DE ESTUDIANTES -->

                <section class="panel">

                    <h2>
                        Lista de estudiantes
                        — <?= h(formatoAula($aulaSeleccionada)) ?>
                    </h2>

                    <?php if ($total > 0): ?>

                        <form method="POST">

                            <input type="hidden"
                                   name="csrf_token"
                                   value="<?= h($_SESSION['csrf_asistencia']) ?>">

                            <input type="hidden"
                                   name="aula_id"
                                   value="<?= $aulaId ?>">

                            <input type="hidden"
                                   name="fecha"
                                   value="<?= h($fecha) ?>">

                            <div class="tabla-contenedor">

                                <table>

                                    <thead>
                                        <tr>
                                            <th>N.º</th>
                                            <th>Código</th>
                                            <th>Apellidos y nombres</th>
                                            <th>Estado de asistencia</th>
                                            <th>Observación</th>
                                        </tr>
                                    </thead>

                                    <tbody>

                                        <?php foreach ($estudiantes as $i => $estudiante): ?>

                                            <?php
                                            $estadoActual =
                                                $estudiante['estado_asistencia'] ?? 'asistio';
                                            ?>

                                            <tr>

                                                <td><?= $i + 1 ?></td>

                                                <td>
                                                    <?= h($estudiante['codigo']) ?>
                                                </td>

                                                <td>
                                                    <?= h(
                                                        $estudiante['apellidos'] .
                                                        ', ' .
                                                        $estudiante['nombres']
                                                    ) ?>
                                                </td>

                                                <td>

                                                    <select
                                                        class="estado-select"
                                                        name="estado[<?= (int)$estudiante['id'] ?>]"
                                                        required
                                                    >

                                                        <option value="asistio"
                                                            <?= $estadoActual === 'asistio' ? 'selected' : '' ?>>
                                                            Presente
                                                        </option>

                                                        <option value="falta"
                                                            <?= $estadoActual === 'falta' ? 'selected' : '' ?>>
                                                            Falta
                                                        </option>

                                                        <option value="tardanza"
                                                            <?= $estadoActual === 'tardanza' ? 'selected' : '' ?>>
                                                            Tardanza
                                                        </option>

                                                        <option value="justificado"
                                                            <?= $estadoActual === 'justificado' ? 'selected' : '' ?>>
                                                            Justificado
                                                        </option>

                                                    </select>

                                                </td>

                                                <td>

                                                    <input
                                                        class="observacion"
                                                        type="text"
                                                        name="observacion[<?= (int)$estudiante['id'] ?>]"
                                                        placeholder="Escribir observación..."
                                                        maxlength="500"
                                                        value="<?= h($estudiante['observacion'] ?? '') ?>"
                                                    >

                                                </td>

                                            </tr>

                                        <?php endforeach; ?>

                                    </tbody>

                                </table>

                            </div>

                            <div class="acciones">

                                <span class="contador">
                                    Registros completados:
                                    <?= $registrados ?> de <?= $total ?>
                                </span>

                                <button
                                    type="submit"
                                    name="guardar"
                                    value="1"
                                    class="btn"
                                    onclick="return confirm('¿Deseas guardar la asistencia de todos los estudiantes de esta aula?')"
                                >
                                    Guardar asistencia
                                </button>

                            </div>

                        </form>

                    <?php else: ?>

                        <div class="vacio">
                            No hay estudiantes activos registrados en esta aula.
                        </div>

                    <?php endif; ?>

                </section>

            <?php else: ?>

                <section class="panel vacio">
                    Selecciona un aula y una fecha para visualizar
                    a los estudiantes.
                </section>

            <?php endif; ?>

        </section>

    </main>

</div>

</body>
</html>
