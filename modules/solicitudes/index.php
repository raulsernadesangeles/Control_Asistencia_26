
<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../../config/database.php';

date_default_timezone_set('America/Lima');

if (empty($_SESSION['usuario_id'])) {
    header('Location: ../../login.php');
    exit;
}

if (($_SESSION['rol'] ?? '') !== 'administrador') {
    http_response_code(403);
    exit('Acceso denegado.');
}

// =====================================================
// FUNCIONES
// =====================================================

function e($valor): string
{
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function descifrarPasswordTemporal(string $dato): string
{
    $rutaClave = 'C:/xampp8/private/alpamayo_mail_key.php';

    if (!is_file($rutaClave)) {
        throw new RuntimeException('No se encontró la clave privada.');
    }

    $claveHex = require $rutaClave;

    if (!is_string($claveHex) || !preg_match('/^[a-fA-F0-9]{64}$/', $claveHex)) {
        throw new RuntimeException('La clave privada no es válida.');
    }

    $contenido = base64_decode($dato, true);

    if ($contenido === false || strlen($contenido) < 29) {
        throw new RuntimeException('La contraseña temporal no es válida.');
    }

    $clave = hex2bin($claveHex);
    $iv = substr($contenido, 0, 12);
    $tag = substr($contenido, 12, 16);
    $cifrado = substr($contenido, 28);

    $password = openssl_decrypt(
        $cifrado,
        'aes-256-gcm',
        $clave,
        OPENSSL_RAW_DATA,
        $iv,
        $tag
    );

    if ($password === false) {
        throw new RuntimeException('No se pudo descifrar la contraseña.');
    }

    return $password;
}

// =====================================================
// CORREO DE BIENVENIDA
// =====================================================

function enviarCorreoBienvenida(PDO $conexion, array $solicitud): void
{
    if ((int)($solicitud['correo_enviado'] ?? 0) === 1) {
        throw new RuntimeException('El correo ya fue enviado.');
    }

    if (empty($solicitud['password_temporal'])) {
        throw new RuntimeException('No existe contraseña temporal para enviar.');
    }

    require_once __DIR__ . '/../../config/mail.php';

    $passwordOriginal = descifrarPasswordTemporal(
        $solicitud['password_temporal']
    );

    $mail = crearCorreo();

    $mail->addAddress(
        $solicitud['correo'],
        $solicitud['nombres'] . ' ' . $solicitud['apellidos']
    );

    $mail->isHTML(true);
    $mail->Subject = 'Bienvenido al Colegio Alpamayo';

    $nombre = e($solicitud['nombres']);
    $codigo = e($solicitud['codigo']);
    $usuario = e($solicitud['usuario']);
    $password = e($passwordOriginal);

    $mail->Body = "
        <div style='font-family:Arial,sans-serif;max-width:600px;margin:auto;color:#29394d'>
            <h2 style='color:#173b70'>¡Bienvenido al Colegio Alpamayo!</h2>

            <p>Hola <strong>{$nombre}</strong>:</p>

            <p>Tu solicitud de registro ha sido aprobada.
            Ya puedes ingresar al sistema con estos datos:</p>

            <div style='background:#f1f4f8;padding:20px;border-radius:8px'>
                <p><strong>Código:</strong> {$codigo}</p>
                <p><strong>Usuario:</strong> {$usuario}</p>
                <p><strong>Contraseña:</strong> {$password}</p>
            </div>

            <p>Te recomendamos cambiar tu contraseña después de ingresar.</p>

            <p>Saludos,<br><strong>Colegio Alpamayo</strong></p>
        </div>
    ";

    $mail->AltBody =
        "Bienvenido al Colegio Alpamayo.\n" .
        "Código: {$solicitud['codigo']}\n" .
        "Usuario: {$solicitud['usuario']}\n" .
        "Contraseña: {$passwordOriginal}";

    $mail->send();

    $stmt = $conexion->prepare("
        UPDATE solicitudes_registro
        SET correo_enviado = 1,
            password_temporal = NULL
        WHERE id = ?
          AND correo_enviado = 0
    ");

    $stmt->execute([(int)$solicitud['id']]);

    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException(
            'El correo se envió, pero no se pudo actualizar su estado.'
        );
    }
}

// =====================================================
// VARIABLES Y TOKEN
// =====================================================

$mensaje = '';
$error = '';

if (empty($_SESSION['csrf_solicitudes'])) {
    $_SESSION['csrf_solicitudes'] = bin2hex(random_bytes(32));
}

// =====================================================
// PROCESAR ACCIONES
// =====================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($token) ||
        !hash_equals($_SESSION['csrf_solicitudes'], $token)
    ) {
        $error = 'La solicitud no pudo validarse. Recarga la página.';

    } else {

        $accion = $_POST['accion'] ?? '';
        $solicitudId = (int)($_POST['solicitud_id'] ?? 0);
        $administradorId = (int)$_SESSION['usuario_id'];

        $accionesPermitidas = [
            'aprobar',
            'rechazar',
            'reenviar_correo',
            'eliminar'
        ];

        if (
            $solicitudId <= 0 ||
            !in_array($accion, $accionesPermitidas, true)
        ) {
            $error = 'La acción solicitada no es válida.';

        } else {

            try {

                $conexion->beginTransaction();

                $stmt = $conexion->prepare("
                    SELECT *
                    FROM solicitudes_registro
                    WHERE id = ?
                    FOR UPDATE
                ");

                $stmt->execute([$solicitudId]);
                $solicitud = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$solicitud) {
                    throw new RuntimeException('No se encontró la solicitud.');
                }

                // =====================================================
                // ELIMINAR SOLICITUD Y ALUMNO
                // =====================================================

                if ($accion === 'eliminar') {

                    if (!in_array(
                        $solicitud['estado'],
                        ['pendiente', 'aprobado', 'rechazado'],
                        true
                    )) {
                        throw new RuntimeException('No se puede eliminar esta solicitud.');
                    }

                    // Buscar estudiante vinculado al código.
                    $stmt = $conexion->prepare("
                        SELECT id, usuario_id
                        FROM estudiantes
                        WHERE codigo = ?
                        LIMIT 1
                        FOR UPDATE
                    ");

                    $stmt->execute([$solicitud['codigo']]);
                    $estudiante = $stmt->fetch(PDO::FETCH_ASSOC);

                    if ($estudiante) {

                        $estudianteId = (int)$estudiante['id'];
                        $usuarioId = (int)$estudiante['usuario_id'];

                        // Comprobar que la cuenta pertenece a un alumno.
                        $stmt = $conexion->prepare("
                            SELECT id, rol
                            FROM usuarios
                            WHERE id = ?
                            FOR UPDATE
                        ");

                        $stmt->execute([$usuarioId]);
                        $usuario = $stmt->fetch(PDO::FETCH_ASSOC);

                        if (!$usuario || $usuario['rol'] !== 'alumno') {
                            throw new RuntimeException(
                                'No se puede eliminar: la cuenta vinculada no corresponde a un alumno.'
                            );
                        }

                        // Eliminar asistencias del estudiante.
                        $stmt = $conexion->prepare("
                            DELETE FROM asistencias
                            WHERE estudiante_id = ?
                        ");

                        $stmt->execute([$estudianteId]);

                        // Conservar las asistencias de otros alumnos.
                        // Si este usuario fue quien las registró,
                        // reasignar ese registro al administrador actual.
                        $stmt = $conexion->prepare("
                            UPDATE asistencias
                            SET registrado_por = ?
                            WHERE registrado_por = ?
                        ");

                        $stmt->execute([
                            $administradorId,
                            $usuarioId
                        ]);

                        // Eliminar recuperaciones de contraseña.
                        $stmt = $conexion->prepare("
                            DELETE FROM password_resets
                            WHERE usuario_id = ?
                        ");

                        $stmt->execute([$usuarioId]);

                        // Eliminar estudiante.
                        $stmt = $conexion->prepare("
                            DELETE FROM estudiantes
                            WHERE id = ?
                        ");

                        $stmt->execute([$estudianteId]);

                        // Eliminar cuenta del alumno.
                        $stmt = $conexion->prepare("
                            DELETE FROM usuarios
                            WHERE id = ?
                              AND rol = 'alumno'
                        ");

                        $stmt->execute([$usuarioId]);

                        if ($stmt->rowCount() !== 1) {
                            throw new RuntimeException(
                                'No se pudo eliminar la cuenta del alumno.'
                            );
                        }
                    }

                    // Eliminar la solicitud.
                    $stmt = $conexion->prepare("
                        DELETE FROM solicitudes_registro
                        WHERE id = ?
                    ");

                    $stmt->execute([$solicitudId]);

                    if ($stmt->rowCount() !== 1) {
                        throw new RuntimeException(
                            'No se pudo eliminar la solicitud.'
                        );
                    }

                    $conexion->commit();

                    header('Location: index.php?estado=todos&ok=eliminado');
                    exit;
                }

                // =====================================================
                // REENVIAR CORREO
                // =====================================================

                if ($accion === 'reenviar_correo') {

                    if ($solicitud['estado'] !== 'aprobado') {
                        throw new RuntimeException('La solicitud no está aprobada.');
                    }

                    if ((int)$solicitud['correo_enviado'] === 1) {
                        throw new RuntimeException('El correo ya fue enviado.');
                    }

                    if (empty($solicitud['password_temporal'])) {
                        throw new RuntimeException(
                            'No existe contraseña temporal para reenviar el correo.'
                        );
                    }

                    $conexion->commit();

                    try {

                        enviarCorreoBienvenida($conexion, $solicitud);

                        header('Location: index.php?estado=todos&ok=correo_enviado');
                        exit;

                    } catch (Throwable $mailError) {

                        error_log(
                            'Error enviando correo: ' . $mailError->getMessage()
                        );

                        header('Location: index.php?estado=todos&ok=correo_error');
                        exit;
                    }
                }

                // =====================================================
                // APROBAR O RECHAZAR
                // =====================================================

                if ($solicitud['estado'] !== 'pendiente') {
                    throw new RuntimeException(
                        'Esta solicitud ya fue revisada anteriormente.'
                    );
                }

                // =====================================================
                // APROBAR
                // =====================================================

                if ($accion === 'aprobar') {

                    // Verificar aula.
                    $stmt = $conexion->prepare("
                        SELECT id
                        FROM aulas
                        WHERE id = ?
                    ");

                    $stmt->execute([(int)$solicitud['aula_id']]);

                    if (!$stmt->fetchColumn()) {
                        throw new RuntimeException(
                            'El aula seleccionada ya no existe.'
                        );
                    }

                    // Verificar usuario y correo duplicados.
                    $stmt = $conexion->prepare("
                        SELECT id
                        FROM usuarios
                        WHERE usuario = ? OR correo = ?
                        LIMIT 1
                    ");

                    $stmt->execute([
                        $solicitud['usuario'],
                        $solicitud['correo']
                    ]);

                    if ($stmt->fetch()) {
                        throw new RuntimeException(
                            'El usuario o correo ya está registrado.'
                        );
                    }

                    // Verificar código duplicado.
                    $stmt = $conexion->prepare("
                        SELECT id
                        FROM estudiantes
                        WHERE codigo = ?
                        LIMIT 1
                    ");

                    $stmt->execute([$solicitud['codigo']]);

                    if ($stmt->fetch()) {
                        throw new RuntimeException(
                            'El código del estudiante ya está registrado.'
                        );
                    }

                    // Crear cuenta.
                    $stmt = $conexion->prepare("
                        INSERT INTO usuarios
                            (nombres, apellidos, usuario, correo, password, rol, estado)
                        VALUES (?, ?, ?, ?, ?, 'alumno', 1)
                    ");

                    $stmt->execute([
                        $solicitud['nombres'],
                        $solicitud['apellidos'],
                        $solicitud['usuario'],
                        $solicitud['correo'],
                        $solicitud['password']
                    ]);

                    $nuevoUsuarioId = (int)$conexion->lastInsertId();

                    // Crear estudiante.
                    $stmt = $conexion->prepare("
                        INSERT INTO estudiantes
                            (usuario_id, codigo, nombres, apellidos, aula_id, estado)
                        VALUES (?, ?, ?, ?, ?, 1)
                    ");

                    $stmt->execute([
                        $nuevoUsuarioId,
                        $solicitud['codigo'],
                        $solicitud['nombres'],
                        $solicitud['apellidos'],
                        (int)$solicitud['aula_id']
                    ]);

                    // Actualizar solicitud.
                    $stmt = $conexion->prepare("
                        UPDATE solicitudes_registro
                        SET estado = 'aprobado',
                            revisado_por = ?,
                            fecha_revision = NOW()
                        WHERE id = ?
                          AND estado = 'pendiente'
                    ");

                    $stmt->execute([
                        $administradorId,
                        $solicitudId
                    ]);

                    if ($stmt->rowCount() !== 1) {
                        throw new RuntimeException(
                            'No se pudo actualizar la solicitud.'
                        );
                    }

                    $conexion->commit();

                    // Enviar correo después de aprobar.
                    try {

                        enviarCorreoBienvenida($conexion, $solicitud);

                        header('Location: index.php?estado=todos&ok=aprobado');
                        exit;

                    } catch (Throwable $mailError) {

                        error_log(
                            'Error enviando correo: ' . $mailError->getMessage()
                        );

                        header('Location: index.php?estado=todos&ok=aprobado_correo_error');
                        exit;
                    }
                }

                // =====================================================
                // RECHAZAR
                // =====================================================

                $stmt = $conexion->prepare("
                    UPDATE solicitudes_registro
                    SET estado = 'rechazado',
                        revisado_por = ?,
                        fecha_revision = NOW()
                    WHERE id = ?
                      AND estado = 'pendiente'
                ");

                $stmt->execute([
                    $administradorId,
                    $solicitudId
                ]);

                if ($stmt->rowCount() !== 1) {
                    throw new RuntimeException(
                        'No se pudo rechazar la solicitud.'
                    );
                }

                $conexion->commit();

                header('Location: index.php?estado=todos&ok=rechazado');
                exit;

            } catch (Throwable $ex) {

                if ($conexion->inTransaction()) {
                    $conexion->rollBack();
                }

                error_log(
                    'Error en solicitudes: ' . $ex->getMessage()
                );

                $error = $ex instanceof PDOException
                    ? 'Error de base de datos. Revisa las relaciones y columnas.'
                    : $ex->getMessage();
            }
        }
    }
}

// =====================================================
// MENSAJES
// =====================================================

if (isset($_GET['ok'])) {

    $mensajes = [
        'aprobado' => 'Solicitud aprobada. La cuenta fue creada y el correo enviado.',
        'rechazado' => 'Solicitud rechazada correctamente.',
        'correo_enviado' => 'El correo de bienvenida fue enviado correctamente.',
        'aprobado_correo_error' => 'Alumno aprobado, pero el correo no pudo enviarse. Puedes reintentarlo.',
        'correo_error' => 'No se pudo reenviar el correo. Revisa el registro de errores.',
        'eliminado' => 'El alumno y sus registros relacionados fueron eliminados correctamente.'
    ];

    $mensaje = $mensajes[$_GET['ok']] ?? '';
}

// =====================================================
// FILTROS
// =====================================================

$filtro = $_GET['estado'] ?? 'pendiente';

$estadosPermitidos = [
    'pendiente',
    'aprobado',
    'rechazado',
    'todos'
];

if (!in_array($filtro, $estadosPermitidos, true)) {
    $filtro = 'pendiente';
}

// =====================================================
// CONSULTAR SOLICITUDES
// =====================================================

$sql = "
    SELECT
        s.id,
        s.nombres,
        s.apellidos,
        s.codigo,
        s.usuario,
        s.correo,
        s.estado,
        s.correo_enviado,
        s.password_temporal,
        s.fecha_solicitud,
        s.fecha_revision,

        COALESCE(a_actual.nivel, a_solicitud.nivel) AS nivel,
        COALESCE(a_actual.grado, a_solicitud.grado) AS grado,
        COALESCE(a_actual.seccion, a_solicitud.seccion) AS seccion

    FROM solicitudes_registro s

    LEFT JOIN estudiantes e
        ON e.codigo = s.codigo

    LEFT JOIN aulas a_actual
        ON a_actual.id = e.aula_id

    LEFT JOIN aulas a_solicitud
        ON a_solicitud.id = s.aula_id
";

if ($filtro !== 'todos') {
    $sql .= " WHERE s.estado = ?";
}

$sql .= "
    ORDER BY
        CASE s.estado
            WHEN 'pendiente' THEN 1
            WHEN 'aprobado' THEN 2
            ELSE 3
        END,
        s.fecha_solicitud DESC
";

$stmt = $conexion->prepare($sql);
$stmt->execute($filtro === 'todos' ? [] : [$filtro]);

$solicitudes = $stmt->fetchAll(PDO::FETCH_ASSOC);

// =====================================================
// CONTADORES
// =====================================================

$conteos = $conexion->query("
    SELECT
        COUNT(*) AS total,
        COALESCE(SUM(estado = 'pendiente'), 0) AS pendientes,
        COALESCE(SUM(estado = 'aprobado'), 0) AS aprobadas,
        COALESCE(SUM(estado = 'rechazado'), 0) AS rechazadas
    FROM solicitudes_registro
")->fetch(PDO::FETCH_ASSOC);

$total = (int)($conteos['total'] ?? 0);
$pendientes = (int)($conteos['pendientes'] ?? 0);
$aprobadas = (int)($conteos['aprobadas'] ?? 0);
$rechazadas = (int)($conteos['rechazadas'] ?? 0);

?>

<!DOCTYPE html>
<html lang="es">

<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Solicitudes de registro | Colegio Alpamayo</title>

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    background: #f3f5f8;
    color: #29394d;
    font-family: Arial, Helvetica, sans-serif;
}

.contenedor {
    max-width: 1400px;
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

h1 {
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
    border: 1px solid #294d73;
    border-radius: 7px;
    background: #294d73;
    color: #fff;
    text-decoration: none;
    font-size: 13px;
    font-weight: 600;
}

.boton:hover {
    background: #1d3b5c;
}

.volver {
    background: #172b4d;
    border-color: #172b4d;
}

.tarjetas {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 16px;
    margin-bottom: 23px;
}

.tarjeta,
.panel {
    background: #fff;
    border: 1px solid #dce3ec;
    border-radius: 9px;
}

.tarjeta {
    padding: 20px;
}

.tarjeta span {
    color: #718096;
    font-size: 12px;
}

.tarjeta h2 {
    margin: 10px 0 0;
    color: #203650;
    font-size: 27px;
}

.panel {
    padding: 22px;
    margin-bottom: 22px;
}

.panel h2 {
    margin: 0 0 18px;
    font-size: 18px;
}

.alerta {
    padding: 13px 15px;
    margin-bottom: 18px;
    border-radius: 7px;
    background: #e4f1e9;
    color: #236044;
    border: 1px solid #b8d7c4;
    font-size: 13px;
}

.alerta.error {
    background: #f8e8e8;
    color: #8b3434;
    border-color: #e8bcbc;
}

.filtros {
    display: flex;
    gap: 9px;
    flex-wrap: wrap;
    margin-bottom: 18px;
}

.filtro {
    padding: 9px 13px;
    border: 1px solid #cbd4df;
    border-radius: 6px;
    background: #fff;
    color: #294d73;
    text-decoration: none;
    font-size: 13px;
}

.filtro.activo {
    background: #294d73;
    color: #fff;
    border-color: #294d73;
}

.tabla-contenedor {
    overflow-x: auto;
}

table {
    width: 100%;
    min-width: 1100px;
    border-collapse: collapse;
}

th,
td {
    padding: 13px 11px;
    text-align: left;
    border-bottom: 1px solid #e6ebf1;
    font-size: 12px;
    vertical-align: middle;
}

th {
    background: #f3f5f8;
    color: #53677f;
    font-weight: 700;
}

.estado {
    display: inline-block;
    padding: 6px 9px;
    border-radius: 5px;
    font-size: 11px;
    font-weight: 700;
}

.estado.pendiente {
    background: #fff3d7;
    color: #946200;
}

.estado.aprobado {
    background: #e4f1e9;
    color: #236044;
}

.estado.rechazado {
    background: #f8e8e8;
    color: #8b3434;
}

.acciones {
    display: flex;
    gap: 7px;
    align-items: center;
    flex-wrap: wrap;
}

.acciones form {
    margin: 0;
}

.btn-aprobar,
.btn-rechazar {
    padding: 8px 10px;
    border: 0;
    border-radius: 5px;
    color: #fff;
    font-size: 11px;
    font-weight: 700;
    cursor: pointer;
}

.btn-aprobar {
    background: #28734c;
}

.btn-aprobar:hover {
    background: #1d5d3c;
}

.btn-rechazar {
    background: #a13c3c;
}

.btn-rechazar:hover {
    background: #842e2e;
}

.sin-datos {
    text-align: center;
    padding: 35px;
    color: #718096;
}

small {
    color: #718096;
    line-height: 1.6;
}

@media(max-width: 800px) {

    .contenedor {
        margin: 20px auto;
        padding: 0 13px;
    }

    .tarjetas {
        grid-template-columns: repeat(2, 1fr);
    }

    .encabezado {
        align-items: flex-start;
        flex-direction: column;
    }
}

@media(max-width: 480px) {

    .tarjetas {
        grid-template-columns: 1fr 1fr;
    }

    .tarjeta {
        padding: 14px;
    }

    .tarjeta h2 {
        font-size: 23px;
    }
}


/* PANEL ADMINISTRATIVO COMPARTIDO */
* { box-sizing: border-box; }

.app-shell {
    min-height: 100vh;
    display: flex;
}

.sidebar {
    position: fixed;
    inset: 0 auto 0 0;
    width: 204px;
    min-height: 100vh;
    padding: 22px 11px;
    display: flex;
    flex-direction: column;
    background: #173852;
    color: #fff;
    z-index: 100;
}

.sidebar-brand {
    text-align: center;
    margin-bottom: 24px;
}

.sidebar-brand img {
    display: block;
    width: 64px;
    height: 64px;
    object-fit: contain;
    background: #fff;
    padding: 5px;
    margin: 0 auto 10px;
}

.sidebar-brand strong {
    color: #fff;
    font-size: 14px;
}

.sidebar-nav {
    display: flex;
    flex-direction: column;
    gap: 5px;
}

.sidebar-nav a {
    display: block;
    padding: 11px 10px;
    border: 1px solid transparent;
    border-radius: 7px;
    color: #edf4fb;
    text-decoration: none;
    font-size: 12px;
    transition: background .15s ease;
}

.sidebar-nav a:hover {
    background: rgba(255,255,255,.12);
}

.sidebar-nav a.active {
    background: #2b5277;
    border-color: rgba(255,255,255,.14);
}

.main-area {
    width: calc(100% - 204px);
    min-height: 100vh;
    margin-left: 204px;
}

.topbar {
    height: 60px;
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 0 28px;
    background: #fff;
    border-bottom: 1px solid #e5eaf2;
}

.topbar img {
    width: 34px;
    height: 34px;
    object-fit: contain;
}

.topbar-info strong {
    display: block;
    color: #17233e;
    font-size: 13px;
}

.topbar-info small {
    color: #78849b;
    font-size: 11px;
}

.page-content {
    width: 100%;
    padding: 1px 24px 28px;
}

.contenedor {
    max-width: 1400px;
    margin: 35px auto;
    padding: 0 10px;
}

/* El menú y la cabecera sustituyen al botón Volver al inicio */
@media (max-width: 760px) {
    .sidebar {
        width: 68px;
        padding: 14px 6px;
    }

    .sidebar-brand strong,
    .sidebar-nav a span {
        display: none;
    }

    .sidebar-brand img {
        width: 46px;
        height: 46px;
    }

    .sidebar-nav a {
        overflow: hidden;
        text-align: center;
        font-size: 0;
        padding: 12px 3px;
    }

    .sidebar-nav a::first-letter {
        font-size: 13px;
    }

    .main-area {
        width: calc(100% - 68px);
        margin-left: 68px;
    }

    .topbar {
        padding: 0 14px;
    }

    .page-content {
        padding: 1px 10px 20px;
    }

    .contenedor {
        padding: 0;
        margin-top: 18px;
    }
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
            <a href="../aulas/"><span>Aulas y Secciones</span></a>
            <a href="../reportes/"><span>Supervisión de asistencia</span></a>
            <a href="../estadisticas/"><span>Estadísticas</span></a>
            <a href="../usuarios/"><span>Usuarios</span></a>
            <a href="./" class="active"><span>Solicitudes</span></a>
            <a href="../configuracion/"><span>Configuración</span></a>
        </nav>
    </aside>

    <div class="main-area">
        <header class="topbar">
            <img src="../../assets/img/LOGO_DE_COLEGIO.png" alt="Logo Colegio Alpamayo">
            <div class="topbar-info">
                <strong>Colegio Alpamayo</strong>
                <small>Ate, Lima · 2026</small>
            </div>
        </header>

        <main class="page-content">
<div class="contenedor">

    <div class="encabezado">

        <div>
            <h1>Solicitudes de registro</h1>
            <p>Revisa y administra las solicitudes de inscripción de nuevos alumnos.</p>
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

    <!-- CONTADORES -->

    <div class="tarjetas">

        <div class="tarjeta">
            <span>Total de solicitudes</span>
            <h2><?= $total ?></h2>
        </div>

        <div class="tarjeta">
            <span>Pendientes</span>
            <h2><?= $pendientes ?></h2>
        </div>

        <div class="tarjeta">
            <span>Aprobadas</span>
            <h2><?= $aprobadas ?></h2>
        </div>

        <div class="tarjeta">
            <span>Rechazadas</span>
            <h2><?= $rechazadas ?></h2>
        </div>

    </div>

    <!-- TABLA -->

    <div class="panel">

        <h2>Listado de solicitudes</h2>

        <div class="filtros">

            <a class="filtro <?= $filtro === 'pendiente' ? 'activo' : '' ?>"
               href="?estado=pendiente">
                Pendientes (<?= $pendientes ?>)
            </a>

            <a class="filtro <?= $filtro === 'aprobado' ? 'activo' : '' ?>"
               href="?estado=aprobado">
                Aprobadas
            </a>

            <a class="filtro <?= $filtro === 'rechazado' ? 'activo' : '' ?>"
               href="?estado=rechazado">
                Rechazadas
            </a>

            <a class="filtro <?= $filtro === 'todos' ? 'activo' : '' ?>"
               href="?estado=todos">
                Todas
            </a>

        </div>

        <div class="tabla-contenedor">

            <table>

                <thead>
                    <tr>
                        <th>Alumno</th>
                        <th>Código</th>
                        <th>Grado y sección</th>
                        <th>Usuario</th>
                        <th>Correo</th>
                        <th>Fecha de solicitud</th>
                        <th>Estado</th>
                        <th>Acciones</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (!empty($solicitudes)): ?>

                    <?php foreach ($solicitudes as $s): ?>

                        <tr>

                            <td>
                                <strong>
                                    <?= e($s['apellidos'] . ', ' . $s['nombres']) ?>
                                </strong>
                            </td>

                            <td>
                                <?= e($s['codigo']) ?>
                            </td>

                            <td>
                                <?= e(ucfirst($s['nivel'] ?? '')) ?> -
                                <?= e($s['grado'] ?? '-') ?> /
                                <?= e($s['seccion'] ?? '-') ?>
                            </td>

                            <td>
                                <?= e($s['usuario']) ?>
                            </td>

                            <td>
                                <?= e($s['correo']) ?>
                            </td>

                            <td>
                                <?= e($s['fecha_solicitud']) ?>
                            </td>

                            <td>
                                <span class="estado <?= e($s['estado']) ?>">
                                    <?= e(ucfirst($s['estado'])) ?>
                                </span>
                            </td>

                            <td>

                                <div class="acciones">

                                    <?php if ($s['estado'] === 'pendiente'): ?>

                                        <form method="POST"
                                              onsubmit="return confirm('¿Aprobar esta solicitud y crear la cuenta del alumno?');">

                                            <input type="hidden"
                                                   name="csrf_token"
                                                   value="<?= e($_SESSION['csrf_solicitudes']) ?>">

                                            <input type="hidden"
                                                   name="solicitud_id"
                                                   value="<?= (int)$s['id'] ?>">

                                            <input type="hidden"
                                                   name="accion"
                                                   value="aprobar">

                                            <button class="btn-aprobar" type="submit">
                                                Aprobar
                                            </button>

                                        </form>

                                        <form method="POST"
                                              onsubmit="return confirm('¿Rechazar esta solicitud?');">

                                            <input type="hidden"
                                                   name="csrf_token"
                                                   value="<?= e($_SESSION['csrf_solicitudes']) ?>">

                                            <input type="hidden"
                                                   name="solicitud_id"
                                                   value="<?= (int)$s['id'] ?>">

                                            <input type="hidden"
                                                   name="accion"
                                                   value="rechazar">

                                            <button class="btn-rechazar" type="submit">
                                                Rechazar
                                            </button>

                                        </form>

                                    <?php elseif ($s['estado'] === 'aprobado'): ?>

                                        <?php if (
                                            (int)$s['correo_enviado'] === 0 &&
                                            !empty($s['password_temporal'])
                                        ): ?>

                                            <form method="POST"
                                                  onsubmit="return confirm('¿Reintentar el envío del correo de bienvenida?');">

                                                <input type="hidden"
                                                       name="csrf_token"
                                                       value="<?= e($_SESSION['csrf_solicitudes']) ?>">

                                                <input type="hidden"
                                                       name="solicitud_id"
                                                       value="<?= (int)$s['id'] ?>">

                                                <input type="hidden"
                                                       name="accion"
                                                       value="reenviar_correo">

                                                <button class="btn-aprobar" type="submit">
                                                    Reenviar correo
                                                </button>

                                            </form>

                                        <?php elseif ((int)$s['correo_enviado'] === 1): ?>

                                            <small>Correo enviado</small>

                                        <?php else: ?>

                                            <small>Correo pendiente: falta contraseña temporal</small>

                                        <?php endif; ?>

                                    <?php else: ?>

                                        <small>Solicitud revisada</small>

                                    <?php endif; ?>

                                    <!-- ELIMINAR -->

                                    <form method="POST"
                                          onsubmit="return confirm('¿ELIMINAR DEFINITIVAMENTE este alumno y sus registros relacionados? Esta acción no se puede deshacer.');">

                                        <input type="hidden"
                                               name="csrf_token"
                                               value="<?= e($_SESSION['csrf_solicitudes']) ?>">

                                        <input type="hidden"
                                               name="solicitud_id"
                                               value="<?= (int)$s['id'] ?>">

                                        <input type="hidden"
                                               name="accion"
                                               value="eliminar">

                                        <button class="btn-rechazar" type="submit">
                                            Eliminar
                                        </button>

                                    </form>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="8" class="sin-datos">
                            No hay solicitudes para mostrar.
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
