<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/database.php';
date_default_timezone_set('America/Lima');

// SEGURIDAD
if (empty($_SESSION['usuario_id'])) {
    header('Location: ../login.php');
    exit;
}

if (($_SESSION['rol'] ?? '') !== 'docente') {
    http_response_code(403);
    exit('Acceso denegado.');
}

$usuarioId = (int) $_SESSION['usuario_id'];
$nombre = trim(($_SESSION['nombres'] ?? '') . ' ' . ($_SESSION['apellidos'] ?? ''));

// OBTENER PERFIL DEL DOCENTE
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

$docenteId = (int) $docente['id'];

// OBTENER SOLAMENTE LAS AULAS ASIGNADAS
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
    static fn($aula) => (int) $aula['id'],
    $aulas
);

// FILTROS
$aulaId = (int) ($_GET['aula_id'] ?? 0);
$busqueda = trim($_GET['buscar'] ?? '');

if ($aulaId > 0 && !in_array($aulaId, $aulasIds, true)) {
    $aulaId = 0;
    $busqueda = '';
}

$estudiantes = [];
$totalEstudiantes = 0;
$aulaSeleccionada = null;

foreach ($aulas as $aula) {
    if ((int) $aula['id'] === $aulaId) {
        $aulaSeleccionada = $aula;
        break;
    }
}

// CONSULTAR ESTUDIANTES ACTIVOS DEL AULA SELECCIONADA
if ($aulaSeleccionada) {
    $sql = "
        SELECT
            e.id,
            e.codigo,
            e.nombres,
            e.apellidos,
            e.estado,
            a.grado,
            a.seccion,
            a.nivel
        FROM estudiantes e
        INNER JOIN aulas a ON a.id = e.aula_id
        INNER JOIN docente_aulas da ON da.aula_id = a.id
        WHERE da.docente_id = ?
          AND a.id = ?
          AND e.estado = 1
    ";

    $params = [$docenteId, $aulaId];

    if ($busqueda !== '') {
        $sql .= "
            AND (
                e.codigo LIKE ?
                OR e.nombres LIKE ?
                OR e.apellidos LIKE ?
                OR CONCAT(e.nombres, ' ', e.apellidos) LIKE ?
            )
        ";
        $termino = '%' . $busqueda . '%';
        array_push($params, $termino, $termino, $termino, $termino);
    }

    $sql .= " ORDER BY e.apellidos ASC, e.nombres ASC";

    $stmt = $conexion->prepare($sql);
    $stmt->execute($params);
    $estudiantes = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $totalEstudiantes = count($estudiantes);
}

function h($valor): string {
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

function formatoAula(array $aula): string {
    return ucfirst($aula['nivel']) . ' - ' .
        $aula['grado'] . '° ' . $aula['seccion'];
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Mis estudiantes | Colegio Alpamayo</title>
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
/* ESTILOS ESPECÍFICOS DE MIS ESTUDIANTES */
.busqueda-ayuda {
    color: var(--muted);
    font-size: 12px;
    margin-top: 10px;
}
.estado-activo {
    display: inline-block;
    padding: 5px 10px;
    border-radius: 20px;
    background: #e7f5ed;
    color: #16834a;
    font-size: 11px;
    font-weight: 600;
}
@media(max-width:700px) {
    .filtros { grid-template-columns: 1fr; }
}
</style>
</head>
<body>
<div class="layout">

    <aside class="sidebar">
        <div class="brand">
            <img src="../assets/img/LOGO_DE_COLEGIO.png" alt="Logo Colegio Alpamayo">
            <div>
                <h2>Colegio Alpamayo</h2>
                <p>Panel del docente</p>
            </div>
        </div>

        <nav class="menu">
            <a href="index.php">Inicio</a>
            <a href="asistencia.php">Registrar asistencia</a>
            <a href="estudiantes.php" class="activo">Mis estudiantes</a>
            <a href="historial.php">Historial</a>
            <a href="reportes.php">Reportes</a>
        </nav>

        <div class="sidebar-footer">COLEGIO ALPAMAYO · 2026</div>
    </aside>

    <main class="main">
        <header class="topbar">
            <div class="school-info">
                <img src="../assets/img/LOGO_DE_COLEGIO.png" alt="Escudo">
                <div>
                    <strong>Colegio Alpamayo</strong>
                    <span>Ate, Lima · 2026</span>
                </div>
            </div>

            <div class="topbar-right">
                <div class="role">Docente</div>
                <a href="../logout.php" class="logout">Cerrar sesión</a>
            </div>
        </header>

        <section class="content">
            <div class="encabezado">
                <div>
                    <div class="eyebrow">Control académico</div>
                    <h1>Mis estudiantes</h1>
                    <p>Consulta los estudiantes activos de tus aulas asignadas.</p>
                </div>
                <div class="fecha-actual">
                    <small>Fecha actual</small>
                    <strong><?= date('d/m/Y') ?></strong>
                </div>
            </div>

            <section class="panel">
                <h2>Seleccionar aula y buscar estudiantes</h2>

                <?php if (!empty($aulas)): ?>
                    <form method="GET" class="filtros">
                        <div class="campo">
                            <label for="aula_id">Aula asignada</label>
                            <select name="aula_id" id="aula_id" required>
                                <option value="">Seleccionar aula</option>
                                <?php foreach ($aulas as $aula): ?>
                                    <option
                                        value="<?= (int) $aula['id'] ?>"
                                        <?= $aulaId === (int) $aula['id'] ? 'selected' : '' ?>
                                    >
                                        <?= h(formatoAula($aula)) ?>
                                        (<?= (int) $aula['total_estudiantes'] ?> estudiantes)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="campo">
                            <label for="buscar">Buscar estudiante</label>
                            <input
                                type="text"
                                name="buscar"
                                id="buscar"
                                placeholder="Nombre, apellido o código"
                                value="<?= h($busqueda) ?>"
                            >
                        </div>

                        <button type="submit" class="btn">Consultar estudiantes</button>
                    </form>
                    <p class="busqueda-ayuda">La búsqueda se realiza dentro del aula seleccionada.</p>
                <?php else: ?>
                    <div class="vacio">
                        Todavía no tienes aulas asignadas. Comunícate con el administrador.
                    </div>
                <?php endif; ?>
            </section>

            <?php if ($aulaSeleccionada): ?>
                <div class="estadisticas">
                    <div class="estadistica">
                        <span>Estudiantes encontrados</span>
                        <strong><?= $totalEstudiantes ?></strong>
                    </div>
                    <div class="estadistica azul">
                        <span>Aula seleccionada</span>
                        <strong style="font-size:20px;">
                            <?= h($aulaSeleccionada['grado']) ?>° <?= h($aulaSeleccionada['seccion']) ?>
                        </strong>
                    </div>
                </div>

                <section class="panel">
                    <h2>Lista de estudiantes — <?= h(formatoAula($aulaSeleccionada)) ?></h2>

                    <?php if ($estudiantes): ?>
                        <div class="tabla-contenedor">
                            <table>
                                <thead>
                                    <tr>
                                        <th>N.º</th>
                                        <th>Código</th>
                                        <th>Apellidos y nombres</th>
                                        <th>Grado</th>
                                        <th>Sección</th>
                                        <th>Estado</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($estudiantes as $i => $alumno): ?>
                                        <tr>
                                            <td><?= $i + 1 ?></td>
                                            <td><?= h($alumno['codigo']) ?></td>
                                            <td><?= h($alumno['apellidos'] . ', ' . $alumno['nombres']) ?></td>
                                            <td><?= h($alumno['grado']) ?></td>
                                            <td><?= h($alumno['seccion']) ?></td>
                                            <td><span class="estado-activo">Activo</span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="vacio">
                            No se encontraron estudiantes activos en esta aula
                            <?php if ($busqueda !== ''): ?>
                                con el criterio de búsqueda indicado.
                            <?php else: ?>
                                .
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </section>
            <?php else: ?>
                <section class="panel vacio">
                    Selecciona un aula para visualizar a tus estudiantes.
                </section>
            <?php endif; ?>
        </section>
    </main>
</div>
</body>
</html>
