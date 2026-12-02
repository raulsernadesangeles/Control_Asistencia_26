
<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../../config/database.php';

if (empty($_SESSION['usuario_id'])) {
    header('Location: ../../login.php');
    exit;
}

if (($_SESSION['rol'] ?? '') !== 'administrador') {
    http_response_code(403);
    exit('Acceso denegado.');
}

$mensaje = '';
$error = '';

if (empty($_SESSION['csrf_configuracion'])) {
    $_SESSION['csrf_configuracion'] = bin2hex(random_bytes(32));
}

function e($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

// Valores predeterminados
$config = [
    'nombre_colegio' => 'Colegio Alpamayo',
    'direccion' => 'Ate, Lima',
    'anio_academico' => '2026',
    'hora_entrada' => '07:30',
    'minutos_tolerancia' => '10',
    'hora_limite_tardanza' => '07:40'
];

// Cargar configuración guardada
try {
    $stmt = $conexion->query(
        "SELECT clave, valor FROM configuracion"
    );

    foreach ($stmt->fetchAll() as $fila) {
        if (array_key_exists($fila['clave'], $config)) {
            $config[$fila['clave']] = $fila['valor'];
        }
    }
} catch (PDOException $ex) {
    $error = 'No se pudo cargar la configuración. Verifica que exista la tabla configuracion.';
}

// Guardar configuración
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_configuracion'], $token)) {
        $error = 'La solicitud no pudo validarse. Recarga la página.';
    } else {

    $nombre = trim($_POST['nombre_colegio'] ?? '');
    $direccion = trim($_POST['direccion'] ?? '');
    $anio = trim($_POST['anio_academico'] ?? '');
    $horaEntrada = trim($_POST['hora_entrada'] ?? '');
    $tolerancia = trim($_POST['minutos_tolerancia'] ?? '');
    $horaTardanza = trim($_POST['hora_limite_tardanza'] ?? '');

    try {

        if (
            $nombre === '' ||
            $direccion === '' ||
            $anio === '' ||
            $horaEntrada === '' ||
            $tolerancia === '' ||
            $horaTardanza === ''
        ) {
            throw new Exception('Completa todos los campos.');
        }

        if (!preg_match('/^\d{4}$/', $anio)) {
            throw new Exception('El año académico debe tener cuatro dígitos.');
        }

        if (
            !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $horaEntrada) ||
            !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $horaTardanza)
        ) {
            throw new Exception('Ingresa horas válidas en formato HH:MM.');
        }

        if ($horaTardanza < $horaEntrada) {
            throw new Exception('La hora límite de tardanza no puede ser anterior a la hora de entrada.');
        }

        if (
            (int)$tolerancia < 0 ||
            (int)$tolerancia > 120 ||
            !ctype_digit($tolerancia)
        ) {
            throw new Exception('La tolerancia debe estar entre 0 y 120 minutos.');
        }

        $nuevosValores = [
            'nombre_colegio' => $nombre,
            'direccion' => $direccion,
            'anio_academico' => $anio,
            'hora_entrada' => $horaEntrada,
            'minutos_tolerancia' => $tolerancia,
            'hora_limite_tardanza' => $horaTardanza
        ];

        $conexion->beginTransaction();

        $stmt = $conexion->prepare(
            "INSERT INTO configuracion (clave, valor)
             VALUES (?, ?)
             ON DUPLICATE KEY UPDATE valor = VALUES(valor)"
        );

        foreach ($nuevosValores as $clave => $valor) {
            $stmt->execute([$clave, $valor]);
        }

        $conexion->commit();

        header('Location: index.php?ok=guardado');
        exit;

    } catch (Exception $ex) {

        if ($conexion->inTransaction()) {
            $conexion->rollBack();
        }

        $error = $ex->getMessage();

    } catch (PDOException $ex) {

        if ($conexion->inTransaction()) {
            $conexion->rollBack();
        }

        $error = 'Ocurrió un error al guardar la configuración.';
    }
    }
}

// Mensaje de confirmación
if (isset($_GET['ok']) && $_GET['ok'] === 'guardado') {
    $mensaje = 'La configuración se guardó correctamente.';
}

// Volver a cargar los valores después de guardar
if ($mensaje !== '') {
    $stmt = $conexion->query(
        "SELECT clave, valor FROM configuracion"
    );

    foreach ($stmt->fetchAll() as $fila) {
        if (array_key_exists($fila['clave'], $config)) {
            $config[$fila['clave']] = $fila['valor'];
        }
    }
}
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Configuración | Colegio Alpamayo</title>

    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: Arial, Helvetica, sans-serif;
            background: #f3f5fa;
            color: #26364b;
        }
        .app-shell { min-height: 100vh; display: flex; }
        .sidebar {
            position: fixed; inset: 0 auto 0 0; width: 204px; min-height: 100vh;
            padding: 22px 11px; background: #173852; color: #fff; z-index: 10;
        }
        .sidebar-brand { text-align: center; margin-bottom: 24px; }
        .sidebar-brand img {
            display: block; width: 64px; height: 64px; object-fit: contain;
            background: #fff; padding: 5px; margin: 0 auto 10px;
        }
        .sidebar-brand strong { color: #fff; font-size: 14px; }
        .sidebar-nav { display: flex; flex-direction: column; gap: 5px; }
        .sidebar-nav a {
            display: block; padding: 11px 10px; border: 1px solid transparent;
            border-radius: 7px; color: #edf4fb; text-decoration: none; font-size: 12px;
        }
        .sidebar-nav a:hover { background: rgba(255,255,255,.12); }
        .sidebar-nav a.active { background: #2b5277; border-color: rgba(255,255,255,.14); }
        .main-area { width: calc(100% - 204px); min-height: 100vh; margin-left: 204px; }
        .topbar {
            height: 60px; display: flex; align-items: center; gap: 12px;
            padding: 0 28px; background: #fff; border-bottom: 1px solid #e5eaf2;
        }
        .topbar img { width: 34px; height: 34px; object-fit: contain; }
        .topbar-info strong { display: block; color: #17233e; font-size: 13px; }
        .topbar-info small { color: #78849b; font-size: 11px; }
        .page-content { width: 100%; padding: 1px 24px 28px; }
        .contenedor { max-width: 1100px; margin: 30px auto; padding: 0 10px; }
        .encabezado { margin-bottom: 22px; }
        .encabezado h1 { margin: 0 0 7px; font-size: 25px; color: #203650; }
        .encabezado p { color: #78849b; margin: 0; font-size: 13px; }
        .panel {
            background: #fff; padding: 24px; border-radius: 12px;
            border: 1px solid #e4eaf2; margin-bottom: 18px;
            box-shadow: 0 2px 8px rgba(24,48,76,.025);
        }
        .panel h2 { font-size: 17px; margin: 0 0 7px; }
        .descripcion { color: #78849b; font-size: 12px; margin: 0 0 20px; }
        .formulario { display: grid; grid-template-columns: repeat(2, minmax(0,1fr)); gap: 18px; }
        .campo label { display: block; margin-bottom: 8px; font-size: 12px; font-weight: 700; }
        .campo input {
            width: 100%; padding: 12px; border: 1px solid #dce3ef; border-radius: 8px;
            outline: none; font-size: 13px; background: #fff; color: #26364b;
        }
        .campo input:focus { border-color: #2864e8; box-shadow: 0 0 0 3px rgba(40,100,232,.09); }
        .ayuda { display: block; color: #8994a8; font-size: 11px; margin-top: 7px; line-height: 1.5; }
        .acciones { display: flex; gap: 10px; margin-top: 18px; }
        .boton {
            display: inline-block; border: 0; padding: 12px 18px; border-radius: 8px;
            background: #2864e8; color: #fff; cursor: pointer; text-decoration: none;
            font-size: 13px; font-weight: 700;
        }
        .boton:hover { background: #174fc8; }
        .alerta { padding: 13px 15px; border-radius: 8px; margin-bottom: 18px; background: #dcfce9; color: #16834a; font-size: 13px; }
        .alerta.error { background: #fee2e2; color: #bd3434; }
        .nota {
            background: #eff5ff; border-left: 4px solid #2864e8; padding: 14px;
            border-radius: 7px; color: #425574; font-size: 12px; line-height: 1.6;
        }
        @media(max-width: 760px) {
            .sidebar { width: 68px; padding: 14px 6px; }
            .sidebar-brand strong { display: none; }
            .sidebar-brand img { width: 46px; height: 46px; }
            .sidebar-nav a { overflow: hidden; white-space: nowrap; font-size: 0; text-align: center; padding: 12px 3px; }
            .sidebar-nav a::first-letter { font-size: 13px; }
            .main-area { width: calc(100% - 68px); margin-left: 68px; }
            .topbar { padding: 0 14px; }
            .page-content { padding: 1px 10px 20px; }
            .contenedor { margin: 18px auto; padding: 0; }
        }
        @media(max-width: 560px) {
            .formulario { grid-template-columns: 1fr; }
            .panel { padding: 17px; }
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
            <a href="../../index.php">Inicio</a>
            <a href="../estudiantes/">Estudiantes</a>
            <a href="../docentes/">Docentes</a>
            <a href="../aulas/">Aulas y Secciones</a>
            <a href="../reportes/">Supervisión de asistencia</a>
            <a href="../estadisticas/">Estadísticas</a>
            <a href="../usuarios/">Usuarios</a>
            <a href="../solicitudes/">Solicitudes</a>
            <a href="./" class="active">Configuración</a>
        </nav>
    </aside>
    <div class="main-area">
        <header class="topbar">
            <img src="../../assets/img/LOGO_DE_COLEGIO.png" alt="Logo Colegio Alpamayo">
            <div class="topbar-info">
                <strong>Colegio Alpamayo</strong>
                <small>Ate, Lima · <?= e($config['anio_academico']) ?></small>
            </div>
        </header>
        <main class="page-content">
<div class="contenedor">

    <div class="encabezado">
        <div>
            <h1>Configuración del colegio</h1>
            <p>Administra los datos generales y los horarios de asistencia.</p>
        </div>
    </div>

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

    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_configuracion']) ?>">

        <div class="panel">

            <h2>Datos del colegio</h2>
            <p class="descripcion">
                Información general de la institución educativa.
            </p>

            <div class="formulario">

                <div class="campo">
                    <label>Nombre del colegio</label>
                    <input
                        type="text"
                        name="nombre_colegio"
                        maxlength="100"
                        required
                        value="<?= e($config['nombre_colegio']) ?>"
                    >
                </div>

                <div class="campo">
                    <label>Dirección</label>
                    <input
                        type="text"
                        name="direccion"
                        maxlength="150"
                        required
                        value="<?= e($config['direccion']) ?>"
                    >
                </div>

                <div class="campo">
                    <label>Año académico</label>
                    <input
                        type="number"
                        name="anio_academico"
                        min="2000"
                        max="2100"
                        required
                        value="<?= e($config['anio_academico']) ?>"
                    >
                </div>

            </div>

        </div>

        <div class="panel">

            <h2>Horarios de asistencia</h2>
            <p class="descripcion">
                Define el horario de ingreso y el tiempo de tolerancia.
            </p>

            <div class="formulario">

                <div class="campo">
                    <label>Hora de entrada</label>
                    <input
                        type="time"
                        name="hora_entrada"
                        required
                        value="<?= e($config['hora_entrada']) ?>"
                    >
                    <span class="ayuda">
                        Hora establecida para el ingreso de los estudiantes.
                    </span>
                </div>

                <div class="campo">
                    <label>Minutos de tolerancia</label>
                    <input
                        type="number"
                        name="minutos_tolerancia"
                        min="0"
                        max="120"
                        required
                        value="<?= e($config['minutos_tolerancia']) ?>"
                    >
                    <span class="ayuda">
                        Minutos permitidos después de la hora de entrada.
                    </span>
                </div>

                <div class="campo">
                    <label>Hora límite para tardanza</label>
                    <input
                        type="time"
                        name="hora_limite_tardanza"
                        required
                        value="<?= e($config['hora_limite_tardanza']) ?>"
                    >
                    <span class="ayuda">
                        Hora a partir de la cual se considera tardanza.
                    </span>
                </div>

            </div>

        </div>

        <div class="panel">

            <div class="nota">
                <strong>Configuración guardada en MySQL:</strong>
                estos valores quedan almacenados para el sistema. Para que el horario
                determine automáticamente si un registro es tardanza, el módulo de
                asistencia también debe leer estos parámetros al guardar cada registro.
            </div>

            <div class="acciones">
                <button type="submit" class="boton">
                    Guardar configuración
                </button>
            </div>

        </div>

    </form>

</div>
        </main>
    </div>
</div>
</body>
</html>
