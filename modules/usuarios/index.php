<?php
require_once __DIR__ . '/../../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$mensaje = '';
$error = '';
$editar = null;

function eu($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

$roles = [
    'administrador' => 'Administrador',
    'docente' => 'Docente',
    'alumno' => 'Alumno'
];

// PROCESAR FORMULARIOS
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $accion = $_POST['accion'] ?? '';

    try {

        if ($accion === 'guardar') {

            $id = (int)($_POST['id'] ?? 0);
            $nombres = trim($_POST['nombres'] ?? '');
            $apellidos = trim($_POST['apellidos'] ?? '');
            $usuario = trim($_POST['usuario'] ?? '');
            $password = $_POST['password'] ?? '';
            $rol = $_POST['rol'] ?? '';

            if (
                $nombres === '' ||
                $apellidos === '' ||
                $usuario === '' ||
                !array_key_exists($rol, $roles)
            ) {
                throw new Exception('Completa todos los campos obligatorios.');
            }

            if (
                mb_strlen($nombres) > 100 ||
                mb_strlen($apellidos) > 100 ||
                mb_strlen($usuario) > 50
            ) {
                throw new Exception('Uno de los campos supera el límite permitido.');
            }

            if ($id === 0 && $password === '') {
                throw new Exception('Debes establecer una contraseña.');
            }

            if ($password !== '' && !preg_match('/^[0-9]{1,5}$/', $password)) {
    throw new Exception(
        'La contraseña debe contener únicamente números y máximo 5 dígitos.'
    );
}

            // VERIFICAR USUARIO DUPLICADO
            $sql = "SELECT id FROM usuarios WHERE usuario = ?";
            $params = [$usuario];

            if ($id > 0) {
                $sql .= " AND id <> ?";
                $params[] = $id;
            }

            $stmt = $conexion->prepare($sql);
            $stmt->execute($params);

            if ($stmt->fetch()) {
                throw new Exception('Ese nombre de usuario ya está registrado.');
            }

            // ACTUALIZAR USUARIO
            if ($id > 0) {

                $stmt = $conexion->prepare(
                    "SELECT id FROM usuarios WHERE id = ?"
                );

                $stmt->execute([$id]);

                if (!$stmt->fetch()) {
                    throw new Exception('No se encontró el usuario.');
                }

                if ($password !== '') {

                    $hash = password_hash($password, PASSWORD_DEFAULT);

                    $stmt = $conexion->prepare(
                        "UPDATE usuarios
                         SET nombres = ?,
                             apellidos = ?,
                             usuario = ?,
                             password = ?,
                             rol = ?
                         WHERE id = ?"
                    );

                    $stmt->execute([
                        $nombres,
                        $apellidos,
                        $usuario,
                        $hash,
                        $rol,
                        $id
                    ]);

                } else {

                    $stmt = $conexion->prepare(
                        "UPDATE usuarios
                         SET nombres = ?,
                             apellidos = ?,
                             usuario = ?,
                             rol = ?
                         WHERE id = ?"
                    );

                    $stmt->execute([
                        $nombres,
                        $apellidos,
                        $usuario,
                        $rol,
                        $id
                    ]);
                }

                header('Location: index.php?ok=actualizado');
                exit;

            } else {

                // REGISTRAR NUEVO USUARIO
                $hash = password_hash($password, PASSWORD_DEFAULT);

                $stmt = $conexion->prepare(
                    "INSERT INTO usuarios
                     (nombres, apellidos, usuario, password, rol, estado)
                     VALUES (?, ?, ?, ?, ?, 1)"
                );

                $stmt->execute([
                    $nombres,
                    $apellidos,
                    $usuario,
                    $hash,
                    $rol
                ]);

                header('Location: index.php?ok=registrado');
                exit;
            }
        }

        // ELIMINAR CUENTA DE USUARIO
        elseif ($accion === 'eliminar') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) {
                throw new Exception('El usuario seleccionado no es válido.');
            }

            $idSesion = (int)($_SESSION['usuario_id'] ?? $_SESSION['id_usuario'] ?? $_SESSION['id'] ?? 0);
            if ($idSesion > 0 && $idSesion === $id) {
                throw new Exception('No puedes eliminar la cuenta con la que has iniciado sesión.');
            }

            $conexion->beginTransaction();

            $stmt = $conexion->prepare("SELECT id, rol, estado FROM usuarios WHERE id = ? FOR UPDATE");
            $stmt->execute([$id]);
            $cuenta = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$cuenta) {
                throw new Exception('No se encontró el usuario que deseas eliminar.');
            }

            if ($cuenta['rol'] === 'administrador' && (int)$cuenta['estado'] === 1) {
                $stmt = $conexion->prepare("
                    SELECT COUNT(*) FROM usuarios
                    WHERE rol = 'administrador' AND estado = 1 AND id <> ?
                ");
                $stmt->execute([$id]);
                if ((int)$stmt->fetchColumn() === 0) {
                    throw new Exception('No puedes eliminar al último administrador activo.');
                }
            }

            $stmt = $conexion->prepare("DELETE FROM usuarios WHERE id = ?");
            $stmt->execute([$id]);

            $conexion->commit();
            header('Location: index.php?ok=eliminado');
            exit;
        }

    } catch (PDOException $ex) {

        if ($conexion->inTransaction()) {
            $conexion->rollBack();
        }

        if ($ex->getCode() === '23000') {
            $error = 'El nombre de usuario ya existe o hay datos relacionados.';
        } else {
            $error = 'Ocurrió un error al procesar la operación.';
        }

    } catch (Exception $ex) {
        if ($conexion->inTransaction()) {
            $conexion->rollBack();
        }
        $error = $ex->getMessage();
    }
}

// MENSAJES
if (isset($_GET['ok'])) {

    $mensajes = [
        'registrado' => 'Usuario registrado correctamente.',
        'actualizado' => 'Usuario actualizado correctamente.',
        'eliminado' => 'Usuario eliminado correctamente.'
    ];

    $mensaje = $mensajes[$_GET['ok']] ?? '';
}

// OBTENER USUARIO PARA EDITAR
if (isset($_GET['editar'])) {

    $stmt = $conexion->prepare(
        "SELECT id, nombres, apellidos, usuario, rol
         FROM usuarios
         WHERE id = ?"
    );

    $stmt->execute([(int)$_GET['editar']]);
    $editar = $stmt->fetch();

    if (!$editar) {
        $error = 'No se encontró el usuario seleccionado.';
    }
}

// BÚSQUEDA Y ORDEN POR ID
$busqueda = trim($_GET['buscar'] ?? '');
$filtroRol = $_GET['rol'] ?? '';

$sql = "SELECT id, nombres, apellidos, usuario, rol, estado, creado_en
        FROM usuarios
        WHERE 1 = 1";

$params = [];

if ($busqueda !== '') {

    $sql .= " AND (
        nombres LIKE ?
        OR apellidos LIKE ?
        OR usuario LIKE ?
    )";

    $termino = "%$busqueda%";

    $params[] = $termino;
    $params[] = $termino;
    $params[] = $termino;
}

if (array_key_exists($filtroRol, $roles)) {
    $sql .= " AND rol = ?";
    $params[] = $filtroRol;
}

$sql .= " ORDER BY id ASC";

$stmt = $conexion->prepare($sql);
$stmt->execute($params);
$usuarios = $stmt->fetchAll();

// CONTADOR GENERAL DE USUARIOS
$stmt = $conexion->query("SELECT COUNT(*) FROM usuarios");
$total = (int)$stmt->fetchColumn();

?>
<!DOCTYPE html>
<html lang="es">

<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Usuarios | Colegio Alpamayo</title>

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


/* PANEL ADMINISTRATIVO COMPARTIDO */
.layout-admin { display:flex; min-height:100vh; }
.sidebar-admin {
    width:245px; flex:0 0 245px; min-height:100vh;
    position:fixed; inset:0 auto 0 0; z-index:30;
    display:flex; flex-direction:column;
    background:#173852; color:#fff; padding:20px 0;
}
.brand-admin { text-align:center; padding:10px 15px 28px; }
.brand-admin img { width:76px; height:76px; object-fit:contain; display:block; margin:0 auto 12px; background:#fff; border-radius:2px; }
.brand-admin h2 { color:#fff; font-size:17px; margin:0; }
.menu-admin { display:flex; flex-direction:column; gap:7px; padding:0 11px; }
.menu-admin a { display:block; color:#e8edf5; text-decoration:none; font-size:13px; padding:12px 13px; border-radius:6px; border:1px solid transparent; }
.menu-admin a:hover,.menu-admin a.active { color:#fff; background:#294f78; border-color:#456789; }
.sidebar-bottom-admin { margin-top:auto; padding:18px 12px 5px; text-align:center; color:#c7d3df; font-size:10px; }
.main-admin { width:calc(100% - 245px); margin-left:245px; min-width:0; }
.topbar-admin { height:74px; background:#fff; border-bottom:1px solid #e5eaf1; display:flex; align-items:center; justify-content:space-between; padding:0 28px; }
.school-admin { display:flex; align-items:center; gap:12px; }
.logo-admin { width:45px; height:45px; display:flex; align-items:center; justify-content:center; }
.logo-admin img { width:100%; height:100%; object-fit:contain; }
.school-admin h3 { font-size:14px; margin:0; }
.school-admin p { font-size:12px; color:#7b8797; margin:4px 0 0; }
.topbar-right-admin { display:flex; align-items:center; gap:14px; }
.rol-admin { background:#edf3fa; color:#173852; padding:9px 14px; border-radius:7px; font-size:12px; font-weight:bold; }
.logout-admin { color:#fff; background:#c83c3c; text-decoration:none; padding:10px 14px; border-radius:7px; font-size:12px; font-weight:bold; }

.contenedor {
    max-width: 1350px;
    margin: 35px auto;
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
}

.boton {
    display: inline-block;
    padding: 11px 17px;
    color: white;
    background: #294d73;
    border: 1px solid #294d73;
    border-radius: 5px;
    text-decoration: none;
    font-size: 13px;
    cursor: pointer;
}

.boton:hover {
    background: #1d3b5c;
}

.secundario {
    color: #294d73;
    background: white;
    border-color: #cbd4df;
}

.secundario:hover {
    color: white;
}

.volver-inicio {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    padding: 11px 17px;
    color: white !important;
    background: #172b4d;
    border: 1px solid #172b4d;
    border-radius: 9px;
    font-size: 13px;
    font-weight: 600;
    text-decoration: none;
    transition: background 0.2s ease;
}

.volver-inicio:hover {
    background: #243e65;
}

.tarjetas {
    display: grid;
    grid-template-columns: 1fr;
    gap: 16px;
    margin-bottom: 23px;
}

.tarjetas-una .tarjeta { max-width: 360px; }

.tarjeta {
    padding: 21px;
    background: white;
    border: 1px solid #cbd4df;
    border-radius: 6px;
}

.tarjeta span {
    color: #718096;
    font-size: 12px;
}

.tarjeta h2 {
    margin: 11px 0 0;
    color: #203650;
    font-size: 27px;
}

.panel {
    margin-bottom: 22px;
    padding: 23px;
    background: white;
    border: 1px solid #cbd4df;
    border-radius: 6px;
}

.panel h2 {
    margin: 0 0 20px;
    color: #29394d;
    font-size: 18px;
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
    font-weight: 600;
}

.campo input,
.campo select,
.busqueda input,
.busqueda select {
    width: 100%;
    padding: 12px;
    color: #29394d;
    background: white;
    border: 1px solid #bdc9d8;
    border-radius: 5px;
    outline: none;
    font-family: inherit;
}

.campo input:focus,
.campo select:focus,
.busqueda input:focus,
.busqueda select:focus {
    border-color: #294d73;
}

.campo small {
    display: block;
    margin-top: 6px;
    color: #718096;
    font-size: 11px;
}

.acciones {
    grid-column: 1 / -1;
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
}

.busqueda {
    display: flex;
    gap: 10px;
    margin-bottom: 20px;
}

.busqueda input {
    flex: 1;
    min-width: 0;
}

.busqueda select {
    width: 190px;
}

.tabla-contenedor {
    overflow-x: auto;
}

table {
    width: 100%;
    min-width: 850px;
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

.estado {
    display: inline-block;
    padding: 6px 10px;
    border-radius: 4px;
    font-size: 11px;
    font-weight: 600;
}

.activo {
    color: #236044;
    background: #e4f1e9;
}

.inactivo {
    color: #8b3434;
    background: #f8e8e8;
}

.rol {
    display: inline-block;
    padding: 6px 9px;
    color: #294d73;
    background: #edf2f7;
    border: 1px solid #cbd4df;
    border-radius: 4px;
    font-size: 11px;
}

.enlace {
    margin-right: 9px;
    color: #294d73;
    font-weight: 600;
    text-decoration: none;
}

.enlace:hover {
    text-decoration: underline;
}

.btn-accion {
    padding: 0;
    margin-right: 8px;
    background: none;
    border: 0;
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
}

.btn-desactivar {
    color: #a13c3c;
}

.btn-activar {
    color: #28734c;
}

.alerta {
    margin-bottom: 18px;
    padding: 13px;
    color: #236044;
    background: #e4f1e9;
    border: 1px solid #b8d7c4;
    border-radius: 5px;
    font-size: 13px;
}

.alerta.error {
    color: #8b3434;
    background: #f8e8e8;
    border-color: #e8bcbc;
}

.sin-datos {
    padding: 30px;
    color: #718096;
    text-align: center;
}

@media(max-width: 900px) {
    .sidebar-admin { width:215px; }
    .main-admin { width:calc(100% - 215px); margin-left:215px; }
}
@media(max-width: 750px) {
    .layout-admin { display:block; }
    .sidebar-admin { position:relative; width:100%; min-height:auto; padding:12px 0; }
    .brand-admin { padding:8px 10px 15px; }
    .brand-admin img { width:55px; height:55px; }
    .menu-admin { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); }
    .sidebar-bottom-admin { display:none; }
    .main-admin { width:100%; margin:0; }
    .topbar-admin { padding:12px 15px; height:auto; }
    .rol-admin { display:none; }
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

    .busqueda {
        flex-direction: column;
    }

    .busqueda select {
        width: 100%;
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
            <a href="../reportes/">Supervisión de asistencia</a>
            <a href="../estadisticas/">Estadísticas</a>
            <a href="./" class="active">Usuarios</a>
            <a href="../solicitudes/">Solicitudes</a>
            <a href="../configuracion/">Configuración</a>
        </nav>
        <div class="sidebar-bottom-admin">COLEGIO ALPAMAYO · 2026</div>
    </aside>
    <main class="main-admin">
        <header class="topbar-admin">
            <div class="school-admin">
                <div class="logo-admin"><img src="../../assets/img/LOGO_DE_COLEGIO.png" alt="Logo del colegio"></div>
                <div><h3>Colegio Alpamayo</h3><p>Ate, Lima - 2026</p></div>
            </div>
            <div class="topbar-right-admin">
                <span class="rol-admin">Administrador</span>
                <a href="../../logout.php" class="logout-admin" onclick="return confirm('¿Deseas cerrar sesión?');">Cerrar sesión</a>
            </div>
        </header>
<div class="contenedor">

    <div class="encabezado">
        <div>
            <h1>Gestión de usuarios</h1>
            <p>Administra las cuentas y los permisos del Colegio Alpamayo.</p>
        </div>


    </div>

    <?php if ($mensaje): ?>
        <div class="alerta">
            <?= eu($mensaje) ?>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alerta error">
            <?= eu($error) ?>
        </div>
    <?php endif; ?>

    <div class="tarjetas tarjetas-una">
        <div class="tarjeta">
            <span>Usuarios registrados</span>
            <h2><?= $total ?></h2>
        </div>
    </div>
        <div class="panel">

        <h2>
            <?= $editar ? 'Editar usuario' : 'Registrar nuevo usuario' ?>
        </h2>

        <form method="POST" class="formulario" id="formularioUsuario">

            <input type="hidden" name="accion" value="guardar">

            <input
                type="hidden"
                name="id"
                value="<?= eu($editar['id'] ?? 0) ?>"
            >

            <div class="campo">
                <label>Nombres *</label>
                <input
                    type="text"
                    name="nombres"
                    maxlength="100"
                    required
                    placeholder="Ingrese los nombres"
                    value="<?= eu($editar['nombres'] ?? '') ?>"
                >
            </div>

            <div class="campo">
                <label>Apellidos *</label>
                <input
                    type="text"
                    name="apellidos"
                    maxlength="100"
                    required
                    placeholder="Ingrese los apellidos"
                    value="<?= eu($editar['apellidos'] ?? '') ?>"
                >
            </div>

            <div class="campo">
                <label>Nombre de usuario *</label>
                <input
                    type="text"
                    name="usuario"
                    maxlength="50"
                    required
                    placeholder="Ejemplo: usuario01"
                    value="<?= eu($editar['usuario'] ?? '') ?>"
                >
            </div>

            <div class="campo">
                <label>Rol del usuario *</label>

                <select name="rol" required>
                    <?php foreach ($roles as $valor => $nombre): ?>
                        <option
                            value="<?= eu($valor) ?>"
                            <?= ($editar['rol'] ?? '') === $valor ? 'selected' : '' ?>
                        >
                            <?= eu($nombre) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <small>
                    Selecciona el rol que tendrá acceso al sistema.
                </small>
            </div>

            <div class="campo">
                <label>
                    <?= $editar ? 'Nueva contraseña' : 'Contraseña *' ?>
                </label>

                <div class="campo">

    <input
        type="password"
        id="password_usuario"
        name="password"
        maxlength="5"
        inputmode="numeric"
        pattern="[0-9]{1,5}"
        autocomplete="new-password"
        <?= $editar ? '' : 'required' ?>
        placeholder="<?= $editar
            ? 'Dejar vacío para conservar la actual'
            : 'Ingresa máximo 5 números' ?>"
    >

    <?php if ($editar): ?>
        <small>
            Deja este campo vacío si no deseas cambiar la contraseña.
            Si la cambias, utiliza máximo 5 números.
        </small>
    <?php endif; ?>

</div>
            <div class="acciones">

                <button type="submit" class="boton">
                    <?= $editar ? 'Guardar cambios' : 'Registrar usuario' ?>
                </button>

                <?php if ($editar): ?>
                    <a href="index.php" class="boton secundario">
                        Cancelar
                    </a>
                <?php endif; ?>

            </div>

        </form>
    </div>

    <div class="panel">

        <h2>Listado de usuarios</h2>

        <form method="GET" class="busqueda">

            <input
                type="text"
                name="buscar"
                placeholder="Buscar por nombre, apellido o usuario..."
                value="<?= eu($busqueda) ?>"
            >

            <select name="rol">
                <option value="">Todos los roles</option>

                <?php foreach ($roles as $valor => $nombre): ?>
                    <option
                        value="<?= eu($valor) ?>"
                        <?= $filtroRol === $valor ? 'selected' : '' ?>
                    >
                        <?= eu($nombre) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <button type="submit" class="boton">
                Buscar
            </button>

            <?php if ($busqueda !== '' || $filtroRol !== ''): ?>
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
                        <th>Nombre completo</th>
                        <th>Usuario</th>
                        <th>Rol</th>
                        <th>Estado</th>
                        <th>Fecha de registro</th>
                        <th>Acciones</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if (count($usuarios) > 0): ?>

                        <?php foreach ($usuarios as $u): ?>

                            <tr>

                                <td><?= eu($u['id']) ?></td>

                                <td>
                                    <?= eu($u['apellidos']) ?>,
                                    <?= eu($u['nombres']) ?>
                                </td>

                                <td><?= eu($u['usuario']) ?></td>

                                <td>
                                    <span class="rol">
                                        <?= eu($roles[$u['rol']] ?? $u['rol']) ?>
                                    </span>
                                </td>

                                <td>

                                    <?php if ((int)$u['estado'] === 1): ?>
                                        <span class="estado activo">
                                            Activo
                                        </span>
                                    <?php else: ?>
                                        <span class="estado inactivo">
                                            Inactivo
                                        </span>
                                    <?php endif; ?>

                                </td>

                                <td><?= eu($u['creado_en']) ?></td>

                                <td>

                                    <a
                                        href="index.php?editar=<?= eu($u['id']) ?>"
                                        class="enlace"
                                    >
                                        Editar
                                    </a>

                                    <form method="POST" style="display:inline"
                                          onsubmit="return confirm('¿Seguro que deseas eliminar este usuario? Esta acción no se puede deshacer.')">
                                        <input type="hidden" name="accion" value="eliminar">
                                        <input type="hidden" name="id" value="<?= eu($u['id']) ?>">
                                        <button type="submit" class="btn-accion btn-desactivar">Eliminar</button>
                                    </form>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="7" class="sin-datos">
                                No se encontraron usuarios registrados.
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

<script>
document.addEventListener('DOMContentLoaded', function () {

    const campoPassword = document.getElementById('password_usuario');

    if (!campoPassword) {
        return;
    }

    // FILTRAR CADA CAMBIO: SOLO NÚMEROS Y MÁXIMO 5
    campoPassword.addEventListener('input', function () {

        let valor = this.value;

        valor = valor.replace(/[^0-9]/g, '');
        valor = valor.substring(0, 5);

        this.value = valor;
    });

    // CONTROLAR TAMBIÉN EL PEGADO
    campoPassword.addEventListener('paste', function (evento) {

        evento.preventDefault();

        const texto = (evento.clipboardData || window.clipboardData)
            .getData('text');

        const numeros = texto.replace(/[^0-9]/g, '').substring(0, 5);

        this.value = numeros;

        this.dispatchEvent(new Event('input', {
            bubbles: true
        }));
    });

    // EVITAR ENTRADAS NO NUMÉRICAS POR TECLADO
    campoPassword.addEventListener('keydown', function (evento) {

        const teclasPermitidas = [
            'Backspace',
            'Delete',
            'Tab',
            'ArrowLeft',
            'ArrowRight',
            'Home',
            'End'
        ];

        if (
            teclasPermitidas.includes(evento.key) ||
            evento.ctrlKey ||
            evento.metaKey
        ) {
            return;
        }

        if (!/^[0-9]$/.test(evento.key)) {
            evento.preventDefault();
            return;
        }

        if (this.value.length >= 5 && this.selectionStart === this.selectionEnd) {
            evento.preventDefault();
        }
    });

});
</script>

</body>
</html>