
<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set('America/Lima');
error_reporting(E_ALL);
ini_set('display_errors', '0');

require_once __DIR__ . '/config/database.php';

function e($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

$mensaje = '';
$error = '';

$token = trim($_POST['token'] ?? $_GET['token'] ?? '');
$tokenValido = preg_match('/^[a-f0-9]{64}$/i', $token) === 1;

if (empty($_SESSION['csrf_restablecer'])) {
    $_SESSION['csrf_restablecer'] = bin2hex(random_bytes(32));
}

// ==================================================
// PROCESAR CAMBIO DE CONTRASEÑA
// ==================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $csrf = $_POST['csrf_token'] ?? '';
    $password = $_POST['password'] ?? '';
    $confirmar = $_POST['confirmar_password'] ?? '';

    try {

        if (!is_string($csrf) ||
            !hash_equals($_SESSION['csrf_restablecer'], $csrf)) {
            throw new RuntimeException('La solicitud expiró. Recarga la página.');
        }

        if (!$tokenValido) {
            throw new RuntimeException('El enlace de recuperación no es válido.');
        }

        if (!preg_match('/^[0-9]{5}$/', $password)) {
            throw new RuntimeException('La contraseña debe contener exactamente 5 números.');
        }

        if ($password !== $confirmar) {
            throw new RuntimeException('Las contraseñas no coinciden.');
        }

        $conexion->beginTransaction();

        $tokenHash = hash('sha256', $token);

        // Comprobar token vigente y bloquear el registro
        $stmt = $conexion->prepare("
            SELECT pr.id, pr.usuario_id
            FROM password_resets pr
            INNER JOIN usuarios u ON u.id = pr.usuario_id
            WHERE pr.codigo = ?
              AND pr.usado = 0
              AND pr.expira_en > NOW()
              AND u.estado = 1
            LIMIT 1
            FOR UPDATE
        ");

        $stmt->execute([$tokenHash]);
        $reset = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$reset) {
            throw new RuntimeException(
                'El enlace venció o ya fue utilizado. Solicita uno nuevo.'
            );
        }

        // Guardar nueva contraseña cifrada con password_hash
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);

        $stmt = $conexion->prepare("
            UPDATE usuarios
            SET password = ?
            WHERE id = ?
        ");

        $stmt->execute([
            $passwordHash,
            (int)$reset['usuario_id']
        ]);

        // Invalidar todos los enlaces de recuperación anteriores
        $stmt = $conexion->prepare("
            UPDATE password_resets
            SET usado = 1
            WHERE usuario_id = ?
        ");

        $stmt->execute([(int)$reset['usuario_id']]);

        $conexion->commit();

        $mensaje = 'Tu contraseña se actualizó correctamente. Ya puedes iniciar sesión.';

        $token = '';
        $tokenValido = false;

        $_SESSION['csrf_restablecer'] = bin2hex(random_bytes(32));

    } catch (Throwable $ex) {

        if ($conexion->inTransaction()) {
            $conexion->rollBack();
        }

        error_log('Error restablecer contraseña: ' . $ex->getMessage());

        $error = $ex instanceof RuntimeException
            ? $ex->getMessage()
            : 'No se pudo actualizar la contraseña. Inténtalo nuevamente.';
    }
}

// ==================================================
// VALIDAR TOKEN AL ABRIR EL ENLACE
// ==================================================

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

    if ($tokenValido) {

        try {
            $tokenHash = hash('sha256', $token);

            $stmt = $conexion->prepare("
                SELECT pr.id
                FROM password_resets pr
                INNER JOIN usuarios u ON u.id = pr.usuario_id
                WHERE pr.codigo = ?
                  AND pr.usado = 0
                  AND pr.expira_en > NOW()
                  AND u.estado = 1
                LIMIT 1
            ");

            $stmt->execute([$tokenHash]);

            if (!$stmt->fetch(PDO::FETCH_ASSOC)) {
                $tokenValido = false;
                $error = 'El enlace venció o ya fue utilizado. Solicita uno nuevo.';
            }

        } catch (Throwable $ex) {
            error_log('Error validando token: ' . $ex->getMessage());
            $tokenValido = false;
            $error = 'No se pudo validar el enlace.';
        }

    } else {
        $error = 'El enlace de recuperación no es válido.';
    }
}
?>

<!DOCTYPE html>
<html lang="es">
<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Restablecer contraseña | Colegio Alpamayo</title>

<style>

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
    font-family: Arial, Helvetica, sans-serif;
}

body {
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 20px;
    position: relative;
    background-image: url('assets/img/fondo_login.png');
    background-size: cover;
    background-position: center;
    background-repeat: no-repeat;
    background-attachment: fixed;
    color: #29394d;
}

body::before {
    content: "";
    position: fixed;
    inset: 0;
    background: rgba(255, 255, 255, 0.48);
    z-index: 0;
}

.contenedor {
    position: relative;
    z-index: 1;
    width: 100%;
    max-width: 440px;
    padding: 38px 40px 32px;
    background: rgba(255, 255, 255, 0.97);
    border: 1px solid rgba(255, 255, 255, 0.8);
    border-radius: 22px;
    box-shadow: 0 15px 45px rgba(0, 0, 0, 0.18);
    text-align: center;
}

.logo {
    display: block;
    width: 85px;
    height: 85px;
    object-fit: contain;
    margin: 0 auto 15px;
}

h1 {
    color: #173b70;
    font-size: 27px;
    font-weight: 800;
    margin-bottom: 12px;
}

.descripcion {
    color: #758195;
    font-size: 14px;
    line-height: 1.6;
    margin-bottom: 28px;
}

.campo {
    margin-bottom: 19px;
    text-align: left;
}

label {
    display: block;
    color: #29394d;
    font-size: 14px;
    font-weight: bold;
    margin-bottom: 9px;
}

input {
    width: 100%;
    height: 51px;
    padding: 0 15px;
    border: 1px solid #cbd4df;
    background: #fff;
    border-radius: 11px;
    font-size: 15px;
    outline: none;
}

input:focus {
    border-color: #123f78;
    box-shadow: 0 0 0 3px rgba(18, 63, 120, .10);
}

button {
    display: block;
    width: 100%;
    height: 54px;
    margin: 8px auto 0;
    padding: 0 15px;
    border: none;
    border-radius: 11px;
    background: #123f78;
    color: white;
    font-size: 16px;
    font-weight: 700;
    cursor: pointer;
    text-align: center;
    transition: background .2s, transform .2s;
}

button:hover {
    background: #0c315f;
}

button:active {
    transform: scale(.99);
}

.mensaje,
.error {
    padding: 13px;
    border-radius: 8px;
    font-size: 13px;
    line-height: 1.5;
    margin-bottom: 20px;
    text-align: left;
}

.mensaje {
    background: #edf7f0;
    color: #247343;
    border: 1px solid #cce8d4;
}

.error {
    background: #fee2e2;
    color: #b91c1c;
    border: 1px solid #fecaca;
}

.volver {
    display: block;
    margin-top: 25px;
    color: #123f78;
    font-size: 14px;
    text-decoration: none;
    font-weight: bold;
}

.volver:hover {
    text-decoration: underline;
}

.footer {
    text-align: center;
    margin-top: 32px;
    color: #929ba7;
    font-size: 12px;
}

@media (max-width: 480px) {
    body {
        padding: 15px;
        background-attachment: scroll;
    }

    .contenedor {
        padding: 30px 23px;
    }

    h1 {
        font-size: 24px;
    }
}

</style>
</head>

<body>

<div class="contenedor">

    <img
        src="assets/img/LOGO_DE_COLEGIO.png"
        alt="Logo Colegio Alpamayo"
        class="logo"
    >

    <h1>Colegio Alpamayo</h1>

    <p class="descripcion">
        Crea una nueva contraseña para recuperar
        el acceso a tu cuenta.
    </p>

    <?php if ($mensaje): ?>

        <div class="mensaje">
            <?= e($mensaje) ?>
        </div>

        <a href="login.php" class="volver">
            Volver al inicio de sesión
        </a>

    <?php else: ?>

        <?php if ($error): ?>
            <div class="error">
                <?= e($error) ?>
            </div>
        <?php endif; ?>

        <?php if ($tokenValido): ?>

            <form method="POST">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($_SESSION['csrf_restablecer']) ?>"
                >

                <input
                    type="hidden"
                    name="token"
                    value="<?= e($token) ?>"
                >

                <div class="campo">
                    <label for="password">Nueva contraseña</label>

                    <input
                        type="password"
                        id="password"
                        name="password"
                        placeholder="Ingresa 5 números"
                        inputmode="numeric"
                        pattern="[0-9]{5}"
                        maxlength="5"
                        minlength="5"
                        autocomplete="new-password"
                        required
                    >
                </div>

                <div class="campo">
                    <label for="confirmar_password">
                        Confirmar contraseña
                    </label>

                    <input
                        type="password"
                        id="confirmar_password"
                        name="confirmar_password"
                        placeholder="Repite tu contraseña"
                        inputmode="numeric"
                        pattern="[0-9]{5}"
                        maxlength="5"
                        minlength="5"
                        autocomplete="new-password"
                        required
                    >
                </div>

                <button type="submit">
                    Guardar nueva contraseña
                </button>

            </form>

        <?php else: ?>

            <a href="recuperar_password.php" class="volver">
                Solicitar un nuevo enlace
            </a>

        <?php endif; ?>

    <?php endif; ?>

    <div class="footer">
        Colegio Alpamayo · Ate, Lima · 2026
    </div>

</div>

</body>
</html>
