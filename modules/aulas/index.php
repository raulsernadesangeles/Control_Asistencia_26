
<?php
require_once __DIR__ . '/../../config/database.php';

$mensaje = '';
$error = '';
$editar = null;

// Escapar texto HTML
function e($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

// PROCESAR FORMULARIOS
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $accion = $_POST['accion'] ?? '';

    try {

        // REGISTRAR O EDITAR AULA
        if ($accion === 'guardar') {

            $id = (int)($_POST['id'] ?? 0);
            $grado = trim($_POST['grado'] ?? '');
            $seccion = trim($_POST['seccion'] ?? '');
            $nivel = $_POST['nivel'] ?? '';

            if ($grado === '' || $seccion === '' || $nivel === '') {
                throw new Exception('Completa todos los campos.');
            }

            if (!in_array($nivel, ['primaria', 'secundaria'], true)) {
                throw new Exception('Selecciona un nivel válido.');
            }

            if (mb_strlen($grado) > 30 || mb_strlen($seccion) > 10) {
                throw new Exception('El grado o la sección supera el límite permitido.');
            }

            // Evitar aulas duplicadas
            $sql = "SELECT id FROM aulas
                    WHERE grado = ?
                    AND seccion = ?
                    AND nivel = ?";

            $parametros = [$grado, $seccion, $nivel];

            if ($id > 0) {
                $sql .= " AND id != ?";
                $parametros[] = $id;
            }

            $stmt = $conexion->prepare($sql);
            $stmt->execute($parametros);

            if ($stmt->fetch()) {
                throw new Exception(
                    'Ya existe un aula con ese grado, sección y nivel.'
                );
            }

            if ($id > 0) {

                $stmt = $conexion->prepare(
                    "UPDATE aulas
                     SET grado = ?, seccion = ?, nivel = ?
                     WHERE id = ?"
                );

                $stmt->execute([$grado, $seccion, $nivel, $id]);

                header('Location: index.php?ok=actualizado');
                exit;

            } else {

                $stmt = $conexion->prepare(
                    "INSERT INTO aulas (grado, seccion, nivel)
                     VALUES (?, ?, ?)"
                );

                $stmt->execute([$grado, $seccion, $nivel]);

                header('Location: index.php?ok=registrado');
                exit;
            }
        }

        // ELIMINAR AULA
        elseif ($accion === 'eliminar') {

            $id = (int)($_POST['id'] ?? 0);

            if ($id <= 0) {
                throw new Exception('Aula no válida.');
            }

            // Comprobar si existen estudiantes asignados
            $stmt = $conexion->prepare(
                "SELECT COUNT(*) FROM estudiantes WHERE aula_id = ?"
            );

            $stmt->execute([$id]);

            $cantidad = (int)$stmt->fetchColumn();

            if ($cantidad > 0) {
                throw new Exception(
                    'No se puede eliminar esta aula porque tiene estudiantes asignados.'
                );
            }

            $stmt = $conexion->prepare(
                "DELETE FROM aulas WHERE id = ?"
            );

            $stmt->execute([$id]);

            header('Location: index.php?ok=eliminado');
            exit;
        }

    } catch (PDOException $ex) {

        if ($ex->getCode() === '23000') {
            $error = 'No se puede completar la operación porque existen registros relacionados.';
        } else {
            $error = 'Ocurrió un error al procesar la información.';
        }

    } catch (Exception $ex) {
        $error = $ex->getMessage();
    }
}

// MENSAJES
if (isset($_GET['ok'])) {

    $mensajes = [
        'registrado' => 'Aula registrada correctamente.',
        'actualizado' => 'Aula actualizada correctamente.',
        'eliminado' => 'Aula eliminada correctamente.'
    ];

    $mensaje = $mensajes[$_GET['ok']] ?? '';
}

// OBTENER AULA PARA EDITAR
if (isset($_GET['editar'])) {

    $stmt = $conexion->prepare(
        "SELECT * FROM aulas WHERE id = ?"
    );

    $stmt->execute([(int)$_GET['editar']]);
    $editar = $stmt->fetch();

    if (!$editar) {
        $error = 'No se encontró el aula seleccionada.';
    }
}

// BÚSQUEDA
$busqueda = trim($_GET['buscar'] ?? '');

$sql = "SELECT
            a.id,
            a.grado,
            a.seccion,
            a.nivel,
            (
                SELECT COUNT(*)
                FROM estudiantes e
                WHERE e.aula_id = a.id
            ) AS cantidad_estudiantes
        FROM aulas a";

if ($busqueda !== '') {
    $sql .= " WHERE
                a.grado LIKE ?
                OR a.seccion LIKE ?
                OR a.nivel LIKE ?";
}

$sql .= " ORDER BY
            CASE
                WHEN a.nivel = 'primaria' THEN 1
                WHEN a.nivel = 'secundaria' THEN 2
                ELSE 3
            END,
            CAST(a.grado AS UNSIGNED) ASC,
            a.seccion ASC";

$stmt = $conexion->prepare($sql);

if ($busqueda !== '') {
    $termino = "%$busqueda%";
    $stmt->execute([$termino, $termino, $termino]);
} else {
    $stmt->execute();
}

$aulas = $stmt->fetchAll();

// CONTADORES
$total = count($aulas);

$primaria = count(array_filter(
    $aulas,
    fn($aula) => $aula['nivel'] === 'primaria'
));

$secundaria = count(array_filter(
    $aulas,
    fn($aula) => $aula['nivel'] === 'secundaria'
));

?>

<!DOCTYPE html>
<html lang="es">

<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Aulas | SmartAttendance AI</title>

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, sans-serif;
    background: #f4f6fc;
    color: #17233e;
}

.contenedor {
    max-width: 1250px;
    margin: 35px auto;
    padding: 0 25px;
}

.encabezado {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 25px;
    gap: 15px;
}

.encabezado h1 {
    margin: 0 0 8px;
    font-size: 27px;
}

.encabezado p {
    color: #78849b;
    margin: 0;
}

.boton {
    display: inline-block;
    border: 0;
    padding: 11px 17px;
    border-radius: 8px;
    background: #2864e8;
    color: white;
    cursor: pointer;
    text-decoration: none;
    font-size: 14px;
}

.boton:hover {
    background: #174fc8;
}

.secundario {
    background: #e9eef8;
    color: #263b60;
}

.secundario:hover {
    background: #dce4f3;
}

/* BOTÓN VOLVER AL INICIO */
.volver-inicio {
    background: #172b4d !important;
    color: #ffffff !important;
    padding: 12px 18px;
    border-radius: 8px;
    text-decoration: none;
    font-weight: bold;
    display: inline-block;
    transition: background 0.2s ease;
}

.volver-inicio:hover {
    background: #263f66 !important;
    color: #ffffff !important;
}

.tarjetas {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 18px;
    margin-bottom: 25px;
}

.tarjeta {
    background: white;
    padding: 22px;
    border-radius: 13px;
    border: 1px solid #e8edf5;
}

.tarjeta span {
    color: #78849b;
    font-size: 13px;
}

.tarjeta h2 {
    font-size: 28px;
    margin: 12px 0 0;
}

.panel {
    background: white;
    padding: 24px;
    border-radius: 13px;
    border: 1px solid #e8edf5;
    margin-bottom: 22px;
}

.panel h2 {
    font-size: 19px;
    margin: 0 0 20px;
}

.formulario {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 17px;
}

.campo label {
    display: block;
    margin-bottom: 8px;
    font-size: 13px;
    font-weight: bold;
}

.campo input,
.campo select {
    width: 100%;
    padding: 12px;
    border: 1px solid #dce3ef;
    border-radius: 8px;
    outline: none;
    background: white;
}

.campo input:focus,
.campo select:focus {
    border-color: #2864e8;
}

.acciones {
    grid-column: 1 / -1;
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}

.busqueda {
    display: flex;
    gap: 10px;
    margin-bottom: 20px;
}

.busqueda input {
    flex: 1;
    min-width: 0;
    padding: 12px;
    border: 1px solid #dce3ef;
    border-radius: 8px;
}

.tabla-contenedor {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 750px;
}

th, td {
    text-align: left;
    padding: 14px 12px;
    border-bottom: 1px solid #edf0f6;
    font-size: 13px;
}

th {
    color: #71809a;
    background: #f8f9fc;
}

.nivel {
    display: inline-block;
    padding: 6px 10px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: bold;
}

.nivel-primaria {
    background: #dcfce9;
    color: #16834a;
}

.nivel-secundaria {
    background: #dbeafe;
    color: #1d4ed8;
}

.enlace {
    color: #2864e8;
    text-decoration: none;
    font-weight: bold;
    margin-right: 9px;
}

.enlace:hover {
    text-decoration: underline;
}

.btn-eliminar {
    border: 0;
    background: none;
    cursor: pointer;
    color: #dc2626;
    font-weight: bold;
    font-size: 13px;
    padding: 0;
}

.btn-eliminar:hover {
    text-decoration: underline;
}

.alerta {
    padding: 13px;
    border-radius: 8px;
    margin-bottom: 18px;
    background: #dcfce9;
    color: #16834a;
}

.alerta.error {
    background: #fee2e2;
    color: #bd3434;
}

.sin-datos {
    padding: 30px;
    text-align: center;
    color: #78849b;
}

@media(max-width: 700px) {

    .contenedor {
        margin: 20px auto;
        padding: 0 13px;
    }

    .tarjetas {
        grid-template-columns: 1fr;
    }

    .formulario {
        grid-template-columns: 1fr;
    }

    .encabezado {
        align-items: flex-start;
        flex-direction: column;
    }

    .acciones,
    .busqueda {
        flex-wrap: wrap;
    }

    .busqueda input {
        flex-basis: 100%;
    }
}



/* PANEL ADMINISTRATIVO: MISMA ESTRUCTURA DE ESTUDIANTES Y DOCENTES */
html, body { min-height: 100%; }
body { background: #f2f5fb; }
.app-shell { min-height: 100vh; }
.sidebar {
    position: fixed; inset: 0 auto 0 0; width: 204px;
    background: #173852; color: #fff; padding: 22px 11px;
    display: flex; flex-direction: column; z-index: 100;
}
.sidebar-brand { text-align: center; margin-bottom: 24px; }
.sidebar-brand img {
    width: 64px; height: 64px; object-fit: contain;
    background: #fff; padding: 5px; display: block; margin: 0 auto 10px;
}
.sidebar-brand strong { color: #fff; font-size: 14px; }
.sidebar-nav { display: flex; flex-direction: column; gap: 5px; }
.sidebar-nav a {
    display: block; padding: 11px 10px; border-radius: 7px;
    color: #edf4fb; text-decoration: none; font-size: 12px;
    transition: background .15s ease;
}
.sidebar-nav a:hover { background: rgba(255,255,255,.12); }
.sidebar-nav a.active {
    background: #2b5277; border: 1px solid rgba(255,255,255,.14);
}
.main-area { margin-left: 204px; min-height: 100vh; }
.topbar {
    height: 60px; background: #fff; border-bottom: 1px solid #e5eaf2;
    display: flex; align-items: center; padding: 0 28px; gap: 12px;
}
.topbar img { width: 34px; height: 34px; object-fit: contain; }
.topbar-info strong { display: block; color: #17233e; font-size: 13px; }
.topbar-info small { color: #78849b; font-size: 11px; }
.page-content { padding: 1px 24px 28px; }
.contenedor { max-width: 1350px; width: 100%; margin: 28px auto; padding: 0 10px; }
@media (max-width: 760px) {
    .sidebar { width: 68px; padding: 14px 6px; }
    .sidebar-brand strong, .sidebar-nav a span { display: none; }
    .sidebar-brand img { width: 46px; height: 46px; }
    .sidebar-nav a { text-align: center; font-size: 0; padding: 12px 3px; }
    .sidebar-nav a::first-letter { font-size: 13px; }
    .main-area { margin-left: 68px; }
    .topbar { padding: 0 14px; }
    .page-content { padding: 1px 10px 20px; }
    .contenedor { padding: 0; margin-top: 18px; }
}

</style>
</head>

<body>
<div class="app-shell">
    <aside class="sidebar">
        <div class="sidebar-brand">
            <img src="../../assets/img/LOGO_DE_COLEGIO.png" alt="Logo Colegio Alpamayo">
            <strong>Colegio Alpamayo</strong>
        </div>
        <nav class="sidebar-nav">
            <a href="../../index.php"><span>Inicio</span></a>
            <a href="../estudiantes/"><span>Estudiantes</span></a>
            <a href="../docentes/"><span>Docentes</span></a>
            <a href="./" class="active"><span>Aulas y Secciones</span></a>
            <a href="../reportes/">Supervisión de asistencia</a>
            <a href="../estadisticas/"><span>Estadísticas</span></a>
            <a href="../usuarios/"><span>Usuarios</span></a>
            <a href="../solicitudes/"><span>Solicitudes</span></a>
            <a href="../configuracion/"><span>Configuración</span></a>
        </nav>
    </aside>
    <div class="main-area">
        <header class="topbar">
            <img src="../../assets/img/LOGO_DE_COLEGIO.png" alt="">
            <div class="topbar-info">
                <strong>Colegio Alpamayo</strong>
                <small>Ate, Lima · 2026</small>
            </div>
        </header>
        <main class="page-content">
<div class="contenedor">

    <!-- ENCABEZADO -->
    <div class="encabezado">

        <div>
            <h1>Gestión de aulas y secciones</h1>
        </div>

        <a href="../../index.php" class="boton volver-inicio">
            Volver al inicio
        </a>

    </div>

    <!-- MENSAJES -->
    <?php if ($mensaje): ?>
        <div class="alerta">
            <?= e($mensaje) ?>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alerta error">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <!-- TARJETAS -->
    <div class="tarjetas">

        <div class="tarjeta">
            <span>Aulas encontradas</span>
            <h2><?= $total ?></h2>
        </div>

        <div class="tarjeta">
            <span>Aulas de primaria</span>
            <h2><?= $primaria ?></h2>
        </div>

        <div class="tarjeta">
            <span>Aulas de secundaria</span>
            <h2><?= $secundaria ?></h2>
        </div>

    </div>

    <!-- REGISTRO Y EDICIÓN -->
    <div class="panel">

        <h2>
            <?= $editar ? 'Editar aula' : 'Registrar nueva aula' ?>
        </h2>

        <form method="POST" class="formulario">

            <input type="hidden" name="accion" value="guardar">

            <input
                type="hidden"
                name="id"
                value="<?= e($editar['id'] ?? '') ?>"
            >

            <div class="campo">

                <label>Grado</label>

                <input
                    type="text"
                    name="grado"
                    maxlength="30"
                    required
                    placeholder="Ejemplo: 1"
                    value="<?= e($editar['grado'] ?? '') ?>"
                >

            </div>

            <div class="campo">

                <label>Sección</label>

                <input
                    type="text"
                    name="seccion"
                    maxlength="10"
                    required
                    placeholder="Ejemplo: A"
                    value="<?= e($editar['seccion'] ?? '') ?>"
                >

            </div>

            <div class="campo">

                <label>Nivel educativo</label>

                <select name="nivel" required>

                    <option value="">Seleccionar nivel</option>

                    <option
                        value="primaria"
                        <?= ($editar['nivel'] ?? '') === 'primaria'
                            ? 'selected' : '' ?>
                    >
                        Primaria
                    </option>

                    <option
                        value="secundaria"
                        <?= ($editar['nivel'] ?? '') === 'secundaria'
                            ? 'selected' : '' ?>
                    >
                        Secundaria
                    </option>

                </select>

            </div>

            <div class="acciones">

                <button type="submit" class="boton">
                    <?= $editar ? 'Guardar cambios' : 'Registrar aula' ?>
                </button>

                <?php if ($editar): ?>

                    <a href="index.php" class="boton secundario">
                        Cancelar
                    </a>

                <?php endif; ?>

            </div>

        </form>

    </div>

    <!-- LISTADO DE AULAS -->
    <div class="panel">

        <h2>Listado de aulas</h2>

        <form method="GET" class="busqueda">

            <input
                type="text"
                name="buscar"
                placeholder="Buscar por grado, sección o nivel..."
                value="<?= e($busqueda) ?>"
            >

            <button type="submit" class="boton">
                Buscar
            </button>

            <?php if ($busqueda !== ''): ?>

                <a href="index.php" class="boton secundario">
                    Limpiar
                </a>

            <?php endif; ?>

        </form>

        <div class="tabla-contenedor">

            <table>

                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Nivel</th>
                        <th>Grado</th>
                        <th>Sección</th>
                        <th>Estudiantes</th>
                        <th>Acciones</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if (count($aulas) > 0): ?>

                        <?php foreach ($aulas as $aula): ?>

                            <tr>

                                <td><?= e($aula['id']) ?></td>

                                <td>

                                    <span class="nivel nivel-<?= e($aula['nivel']) ?>">
                                        <?= e(ucfirst($aula['nivel'])) ?>
                                    </span>

                                </td>

                                <td><?= e($aula['grado']) ?></td>

                                <td><?= e($aula['seccion']) ?></td>

                                <td><?= e($aula['cantidad_estudiantes']) ?></td>

                                <td>

                                    <a
                                        href="index.php?editar=<?= e($aula['id']) ?>"
                                        class="enlace"
                                    >
                                        Editar
                                    </a>

                                    <form
                                        method="POST"
                                        style="display:inline"
                                        onsubmit="return confirm('¿Estás seguro de eliminar esta aula?')"
                                    >

                                        <input
                                            type="hidden"
                                            name="accion"
                                            value="eliminar"
                                        >

                                        <input
                                            type="hidden"
                                            name="id"
                                            value="<?= e($aula['id']) ?>"
                                        >

                                        <button
                                            type="submit"
                                            class="btn-eliminar"
                                        >
                                            Eliminar
                                        </button>

                                    </form>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="6" class="sin-datos">
                                No se encontraron aulas registradas.
                            </td>
                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

</div>
        </main>
    </div>
</div>

</body>
</html>
