
<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/config/database.php';

// Si ya inició sesión, regresar al panel.
if (isset($_SESSION['usuario_id'])) {
    header('Location: index.php');
    exit;
}

$error = '';
$usuarioIngresado = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $usuario = trim($_POST['usuario'] ?? '');
    $password = $_POST['password'] ?? '';
    $usuarioIngresado = $usuario;

    if ($usuario === '' || $password === '') {

        $error = 'Ingresa tu usuario y contraseña.';

    } elseif (!preg_match('/^[0-9]{1,5}$/', $password)) {

        $error = 'La contraseña debe contener únicamente números y máximo 5 dígitos.';

    } else {

        $stmt = $conexion->prepare("
            SELECT
                id,
                nombres,
                apellidos,
                usuario,
                password,
                rol,
                estado
            FROM usuarios
            WHERE usuario = ?
            LIMIT 1
        ");

        $stmt->execute([$usuario]);
        $datos = $stmt->fetch(PDO::FETCH_ASSOC);

        if (
            $datos &&
            (int)$datos['estado'] === 1 &&
            password_verify($password, $datos['password'])
        ) {

            // Regenerar identificador de sesión.
            session_regenerate_id(true);

            // Datos de sesión.
            $_SESSION['usuario_id'] = (int)$datos['id'];
            $_SESSION['nombres'] = $datos['nombres'];
            $_SESSION['apellidos'] = $datos['apellidos'];
            $_SESSION['usuario'] = $datos['usuario'];
            $_SESSION['rol'] = $datos['rol'];

            header('Location: index.php');
            exit;

        } else {

            $error = 'Usuario o contraseña incorrectos.';

        }
    }
}
?>

<!DOCTYPE html>
<html lang="es">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Iniciar sesión | Colegio Alpamayo</title>

    <style>

        /* CONFIGURACIÓN GENERAL */

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: Arial, Helvetica, sans-serif;
        }

        html,
        body {
            width: 100%;
            min-height: 100%;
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

        /* TRANSPARENCIA DEL FONDO */

        body::before {
            content: "";
            position: fixed;
            inset: 0;
            background: rgba(255, 255, 255, 0.48);
            z-index: 0;
        }

        /* TARJETA DE LOGIN */

        .login-container {
            position: relative;
            z-index: 1;
            width: 100%;
            max-width: 440px;
            padding: 38px 40px 32px;
            background: rgba(255, 255, 255, 0.97);
            border: 1px solid rgba(255, 255, 255, 0.8);
            border-radius: 22px;
            box-shadow: 0 15px 45px rgba(0, 0, 0, 0.18);
        }

        /* LOGO */

        .logo {
            display: block;
            width: 85px;
            height: 85px;
            object-fit: contain;
            margin: 0 auto 15px;
        }

        /* NOMBRE DEL COLEGIO */

        h1 {
            text-align: center;
            color: #173b70;
            font-size: 28px;
            font-weight: 700;
            margin-bottom: 30px;
        }

        /* ETIQUETAS */

        label {
            display: block;
            color: #26364a;
            font-size: 14px;
            font-weight: 700;
            margin-bottom: 9px;
        }

        /* CAMPOS */

        input {
            display: block;
            width: 100%;
            height: 49px;
            padding: 0 15px;
            color: #29394d;
            background: #ffffff;
            border: 1px solid #cbd4df;
            border-radius: 11px;
            outline: none;
            font-size: 15px;
            transition: border-color 0.2s, box-shadow 0.2s;
        }

        input:focus {
            border-color: #24549a;
            box-shadow: 0 0 0 3px rgba(36, 84, 154, 0.10);
        }

        .campo-usuario {
            margin-bottom: 22px;
        }

        /* CAMPO DE CONTRASEÑA */

        .password-container {
            position: relative;
            width: 100%;
            margin-bottom: 22px;
        }

        .password-container input {
            padding-right: 52px;
            margin-bottom: 0;
        }

        /* BOTÓN MOSTRAR CONTRASEÑA */

        .toggle-password {
            position: absolute;
            top: 50%;
            right: 12px;
            transform: translateY(-50%);
            width: 34px;
            height: 34px;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 0;
            color: #53677f;
            background: transparent;
            border: none;
            border-radius: 6px;
            cursor: pointer;
        }

        .toggle-password:hover {
            color: #123f78;
            background: #f0f4f9;
        }

        .toggle-password svg {
            width: 21px;
            height: 21px;
            display: block;
        }

        /* RECUPERAR CONTRASEÑA */

        .forgot {
            display: block;
            text-align: right;
            margin-top: -10px;
            margin-bottom: 25px;
            color: #1262b5;
            font-size: 13px;
            text-decoration: none;
        }

        .forgot:hover {
            text-decoration: underline;
        }

        /* BOTÓN INICIAR SESIÓN */

        .login-submit {
            display: block;
            width: 100%;
            height: 54px;
            color: white;
            background: #123f78;
            border: none;
            border-radius: 11px;
            font-size: 17px;
            font-weight: 700;
            cursor: pointer;
            transition: background 0.2s, transform 0.2s;
        }

        .login-submit:hover {
            background: #0c315f;
        }

        .login-submit:active {
            transform: scale(0.99);
        }

        /* MENSAJES DE ERROR */

        .error {
            padding: 12px;
            margin-bottom: 18px;
            color: #b91c1c;
            background: #fee2e2;
            border: 1px solid #fecaca;
            border-radius: 8px;
            font-size: 13px;
            text-align: center;
        }

        /* SOLICITAR CUENTA */

        .sin-cuenta {
            margin-top: 22px;
            text-align: center;
            color: #718096;
            font-size: 13px;
            line-height: 1.6;
        }

        .sin-cuenta a {
            display: inline-block;
            margin-left: 3px;
            color: #1262b5;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            transition: color 0.2s ease;
        }

        .sin-cuenta a:hover {
            color: #0c315f;
            text-decoration: underline;
        }

        /* PIE DE TARJETA */

        .footer {
            margin-top: 30px;
            color: #8490a0;
            font-size: 12px;
            text-align: center;
        }

        /* RESPONSIVE */

        @media (max-width: 500px) {

            body {
                padding: 15px;
                background-attachment: scroll;
            }

            .login-container {
                max-width: 100%;
                padding: 30px 24px;
            }

            h1 {
                font-size: 24px;
            }
        }

    </style>

</head>

<body>

<div class="login-container">

    <img
        src="assets/img/LOGO_DE_COLEGIO.png"
        alt="Logo Colegio Alpamayo"
        class="logo"
    >

    <h1>Colegio Alpamayo</h1>

    <?php if ($error !== ''): ?>

        <div class="error">
            <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
        </div>

    <?php endif; ?>

    <form method="POST" action="">

        <label for="usuario">Usuario</label>

        <div class="campo-usuario">

            <input
                type="text"
                id="usuario"
                name="usuario"
                placeholder="Ingresa tu usuario"
                value="<?= htmlspecialchars($usuarioIngresado, ENT_QUOTES, 'UTF-8') ?>"
                autocomplete="username"
                required
            >

        </div>

        <label for="password">Contraseña</label>

        <div class="password-container">

            <input
                type="password"
                id="password"
                name="password"
                placeholder="Ingresa tu contraseña"
                maxlength="5"
                inputmode="numeric"
                pattern="[0-9]{1,5}"
                autocomplete="current-password"
                required
            >

            <button
                type="button"
                class="toggle-password"
                id="togglePassword"
                aria-label="Mostrar contraseña"
                title="Mostrar contraseña"
            >

                <svg
                    id="iconoPassword"
                    xmlns="http://www.w3.org/2000/svg"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                >

                    <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7z"/>
                    <circle cx="12" cy="12" r="3"/>

                </svg>

            </button>

        </div>

        <a href="recuperar_password.php" class="forgot">
            ¿Olvidaste tu contraseña?
        </a>

        <button type="submit" class="login-submit">
            Iniciar sesión
        </button>

    </form>

    <div class="sin-cuenta">

        ¿No tienes cuenta?

        <a href="registro_alumno.php">
            Solicita una cuenta aquí
        </a>

    </div>

    <div class="footer">
        Colegio Alpamayo · Ate, Lima · 2026
    </div>

</div>

<script>

document.addEventListener('DOMContentLoaded', function () {

    const campo = document.getElementById('password');
    const boton = document.getElementById('togglePassword');
    const icono = document.getElementById('iconoPassword');

    if (!campo || !boton || !icono) {
        return;
    }

    const ojoAbierto = `
        <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7z"/>
        <circle cx="12" cy="12" r="3"/>
    `;

    const ojoCerrado = `
        <path d="M3 3l18 18"/>
        <path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"/>
        <path d="M9.9 5.2A11 11 0 0 1 12 5c6.4 0 10 7 10 7a13 13 0 0 1-3 3.8"/>
        <path d="M6.6 6.6C3.7 8.3 2 12 2 12s3.6 7 10 7c1.2 0 2.3-.2 3.3-.6"/>
    `;

    // PERMITIR SOLO NÚMEROS Y MÁXIMO 8 DÍGITOS

    campo.addEventListener('input', function () {

        this.value = this.value
            .replace(/[^0-9]/g, '')
            .slice(0, 5);

    });

    // MOSTRAR Y OCULTAR CONTRASEÑA

    boton.addEventListener('click', function () {

        const mostrar = campo.type === 'password';

        campo.type = mostrar ? 'text' : 'password';

        icono.innerHTML = mostrar
            ? ojoCerrado
            : ojoAbierto;

        boton.title = mostrar
            ? 'Ocultar contraseña'
            : 'Mostrar contraseña';

        boton.setAttribute(
            'aria-label',
            mostrar ? 'Ocultar contraseña' : 'Mostrar contraseña'
        );

        campo.focus();

    });

});

</script>

</body>
</html>
