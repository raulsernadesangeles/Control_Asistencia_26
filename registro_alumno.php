
<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/config/database.php';

$error = '';
$exito = '';

/* =====================================================
   NORMALIZAR NOMBRES
===================================================== */

function normalizarTexto($texto) {
    $texto = mb_strtolower(trim($texto), 'UTF-8');
    $convertido = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $texto);

    if ($convertido !== false) {
        $texto = $convertido;
    }

    return preg_replace('/[^a-z0-9]/', '', $texto);
}

/* =====================================================
   GENERAR CODIGO AUTOMATICO ALP + 5 NUMEROS
===================================================== */

function generarCodigoUnico(PDO $conexion) {

    do {
        $codigo = 'ALP' . random_int(10000, 99999);

        $stmt = $conexion->prepare("
            SELECT
                (SELECT COUNT(*) FROM estudiantes WHERE codigo = ?) +
                (SELECT COUNT(*) FROM solicitudes_registro WHERE codigo = ?)
        ");

        $stmt->execute([$codigo, $codigo]);

    } while ((int)$stmt->fetchColumn() > 0);

    return $codigo;
}

/* =====================================================
   GENERAR USUARIO AUTOMATICO
   Inicial del primer nombre + apellido paterno
   + primeras 2 letras del apellido materno
===================================================== */

function generarUsuarioUnico(PDO $conexion, $nombres, $apellidos) {

    $partesNombres = preg_split('/\s+/', trim($nombres));
    $partesApellidos = preg_split('/\s+/', trim($apellidos));

    if (count($partesApellidos) < 2) {
        throw new Exception('Ingresa tus dos apellidos para generar el usuario.');
    }

    $primerNombre = normalizarTexto($partesNombres[0]);
    $paterno = normalizarTexto($partesApellidos[0]);
    $materno = normalizarTexto($partesApellidos[1]);

    if ($primerNombre === '' || $paterno === '' || $materno === '') {
        throw new Exception('No se pudieron procesar los nombres y apellidos.');
    }

    $base = substr($primerNombre, 0, 1)
          . $paterno
          . substr($materno, 0, 2);

    $base = substr($base, 0, 50);
    $usuario = $base;
    $contador = 2;

    while (true) {

        $stmt = $conexion->prepare("
            SELECT COUNT(*)
            FROM usuarios
            WHERE usuario = ?

            UNION ALL

            SELECT COUNT(*)
            FROM solicitudes_registro
            WHERE usuario = ?
        ");

        $stmt->execute([$usuario, $usuario]);

        $resultados = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $existe = array_sum(array_map('intval', $resultados)) > 0;

        if (!$existe) {
            return $usuario;
        }

        $sufijo = (string)$contador;
        $usuario = substr($base, 0, 50 - strlen($sufijo)) . $sufijo;

        $contador++;
    }
}

/* =====================================================
   CIFRAR CONTRASEÑA TEMPORAL PARA EL CORREO
===================================================== */

function cifrarPasswordTemporal($password) {

    $rutaClave = 'C:/xampp8/private/alpamayo_mail_key.php';

    if (!is_file($rutaClave)) {
        throw new RuntimeException('No se encontró la clave privada de cifrado.');
    }

    $claveHex = require $rutaClave;

    if (
        !is_string($claveHex) ||
        !preg_match('/^[a-fA-F0-9]{64}$/', $claveHex)
    ) {
        throw new RuntimeException('La clave privada de cifrado no es válida.');
    }

    $clave = hex2bin($claveHex);
    $iv = random_bytes(12);
    $tag = '';

    $cifrado = openssl_encrypt(
        $password,
        'aes-256-gcm',
        $clave,
        OPENSSL_RAW_DATA,
        $iv,
        $tag
    );

    if ($cifrado === false) {
        throw new RuntimeException('No se pudo cifrar la contraseña.');
    }

    return base64_encode($iv . $tag . $cifrado);
}

/* =====================================================
   OBTENER AULAS
===================================================== */

$stmt = $conexion->query("
    SELECT id, grado, seccion, nivel
    FROM aulas
    ORDER BY
        CASE nivel
            WHEN 'primaria' THEN 1
            WHEN 'secundaria' THEN 2
            ELSE 3
        END,
        CAST(grado AS UNSIGNED) ASC,
        seccion ASC
");

$aulas = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* =====================================================
   PROCESAR SOLICITUD
===================================================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $nombres = trim($_POST['nombres'] ?? '');
    $apellidos = trim($_POST['apellidos'] ?? '');
    $aula_id = (int)($_POST['aula_id'] ?? 0);
    $correo = trim($_POST['correo'] ?? '');
    $password = $_POST['password'] ?? '';

    try {

        if (
            $nombres === '' ||
            $apellidos === '' ||
            $aula_id <= 0 ||
            $correo === '' ||
            $password === ''
        ) {
            throw new Exception('Completa todos los campos.');
        }

        if (
            mb_strlen($nombres) > 100 ||
            mb_strlen($apellidos) > 100
        ) {
            throw new Exception('Los nombres o apellidos son demasiado largos.');
        }

        if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) {
            throw new Exception('Ingresa un correo electrónico válido.');
        }

        /* CONTRASEÑA EXACTAMENTE DE 5 NUMEROS */

        if (!preg_match('/^[0-9]{5}$/', $password)) {
            throw new Exception('La contraseña debe contener exactamente 5 números.');
        }

        /* COMPROBAR AULA */

        $stmt = $conexion->prepare("
            SELECT id
            FROM aulas
            WHERE id = ?
        ");

        $stmt->execute([$aula_id]);

        if (!$stmt->fetchColumn()) {
            throw new Exception('El aula seleccionada no existe.');
        }

        /* COMPROBAR CORREO DUPLICADO */

        $stmt = $conexion->prepare("
            SELECT correo
            FROM usuarios
            WHERE correo = ?

            UNION ALL

            SELECT correo
            FROM solicitudes_registro
            WHERE correo = ?
            LIMIT 1
        ");

        $stmt->execute([$correo, $correo]);

        if ($stmt->fetchColumn()) {
            throw new Exception('Este correo ya está registrado o tiene una solicitud.');
        }

        /* GENERAR CODIGO */

        $codigo = generarCodigoUnico($conexion);

        /* GENERAR USUARIO */

        $usuario = generarUsuarioUnico(
            $conexion,
            $nombres,
            $apellidos
        );

        /* PROTEGER CONTRASEÑA PARA EL INICIO DE SESION */

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);

        if ($passwordHash === false) {
            throw new RuntimeException('No se pudo proteger la contraseña.');
        }

        /* CIFRAR CONTRASEÑA PARA EL CORREO DE BIENVENIDA */

        $passwordTemporal = cifrarPasswordTemporal($password);

        /* INSERTAR SOLICITUD */

        $stmt = $conexion->prepare("
            INSERT INTO solicitudes_registro
            (
                nombres,
                apellidos,
                codigo,
                aula_id,
                usuario,
                correo,
                password,
                password_temporal,
                correo_enviado,
                estado
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 'pendiente')
        ");

        $stmt->execute([
            $nombres,
            $apellidos,
            $codigo,
            $aula_id,
            $usuario,
            $correo,
            $passwordHash,
            $passwordTemporal
        ]);

        $exito = 'Tu solicitud fue enviada correctamente. Espera la aprobación del administrador del colegio.';

    } catch (PDOException $e) {

        error_log('Error de registro: ' . $e->getMessage());
        $error = 'Ocurrió un problema al guardar tu solicitud. Inténtalo nuevamente.';

    } catch (Throwable $e) {

        error_log('Error de registro: ' . $e->getMessage());
        $error = $e->getMessage();
    }
}
?>

<!DOCTYPE html>
<html lang="es">

<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Registro de alumno | Colegio Alpamayo</title>

<style>

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
    font-family: Arial, Helvetica, sans-serif;
}

body {
    min-height: 100vh;
    padding: 35px 15px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: url('assets/img/fondo_login.png') center / cover fixed no-repeat;
    color: #29394d;
    position: relative;
}

body::before {
    content: "";
    position: fixed;
    inset: 0;
    background: rgba(255, 255, 255, 0.48);
}

.contenedor {
    position: relative;
    z-index: 1;
    width: 100%;
    max-width: 650px;
    padding: 35px 40px;
    background: rgba(255, 255, 255, 0.97);
    border-radius: 20px;
    box-shadow: 0 15px 45px rgba(0, 0, 0, 0.18);
}

.logo {
    display: block;
    width: 75px;
    height: 75px;
    object-fit: contain;
    margin: 0 auto 12px;
}

h1 {
    text-align: center;
    color: #173b70;
    font-size: 26px;
    margin-bottom: 8px;
}

.subtitulo {
    text-align: center;
    color: #718096;
    font-size: 13px;
    margin-bottom: 28px;
}

.formulario {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 17px;
}

.campo {
    min-width: 0;
}

.campo.completo {
    grid-column: 1 / -1;
}

label {
    display: block;
    margin-bottom: 8px;
    color: #26364a;
    font-size: 13px;
    font-weight: 700;
}

input, select {
    width: 100%;
    height: 47px;
    padding: 0 13px;
    border: 1px solid #cbd4df;
    border-radius: 9px;
    background: #ffffff;
    color: #29394d;
    outline: none;
    font-size: 14px;
}

input:focus, select:focus {
    border-color: #24549a;
    box-shadow: 0 0 0 3px rgba(36, 84, 154, 0.10);
}

.password-container {
    position: relative;
}

.password-container input {
    padding-right: 48px;
}

.toggle-password {
    position: absolute;
    right: 9px;
    top: 50%;
    transform: translateY(-50%);
    width: 32px;
    height: 32px;
    border: none;
    background: transparent;
    color: #53677f;
    cursor: pointer;
}

.toggle-password svg {
    width: 21px;
    height: 21px;
}

.boton {
    grid-column: 1 / -1;
    height: 51px;
    margin-top: 7px;
    color: white;
    background: #123f78;
    border: none;
    border-radius: 9px;
    font-size: 15px;
    font-weight: 700;
    cursor: pointer;
}

.boton:hover {
    background: #0c315f;
}

.mensaje {
    padding: 13px;
    margin-bottom: 18px;
    border-radius: 8px;
    font-size: 13px;
    line-height: 1.5;
    text-align: center;
}

.error {
    color: #991b1b;
    background: #fee2e2;
    border: 1px solid #fecaca;
}

.exito {
    color: #236044;
    background: #e4f1e9;
    border: 1px solid #b8d7c4;
}

.volver {
    display: block;
    margin-top: 22px;
    text-align: center;
    color: #1262b5;
    font-size: 13px;
    text-decoration: none;
}

.volver:hover {
    text-decoration: underline;
}

.footer {
    margin-top: 25px;
    text-align: center;
    color: #8490a0;
    font-size: 12px;
}

@media(max-width: 550px) {

    .contenedor {
        padding: 28px 20px;
    }

    .formulario {
        grid-template-columns: 1fr;
    }

    .campo.completo {
        grid-column: auto;
    }

    .boton {
        grid-column: auto;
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

    <h1>Registro de alumno</h1>

    <p class="subtitulo">
        Completa tus datos para solicitar acceso al sistema.
    </p>

    <?php if ($error !== ''): ?>
        <div class="mensaje error">
            <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if ($exito !== ''): ?>
        <div class="mensaje exito">
            <?= htmlspecialchars($exito, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if ($exito === ''): ?>

    <form method="POST" class="formulario">

        <div class="campo">
            <label for="nombres">Nombres *</label>

            <input
                type="text"
                id="nombres"
                name="nombres"
                maxlength="100"
                placeholder="Tus nombres"
                value="<?= htmlspecialchars($_POST['nombres'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                required
            >
        </div>

        <div class="campo">
            <label for="apellidos">Apellidos *</label>

            <input
                type="text"
                id="apellidos"
                name="apellidos"
                maxlength="100"
                placeholder="Tus dos apellidos"
                value="<?= htmlspecialchars($_POST['apellidos'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                required
            >
        </div>

        <div class="campo">
            <label for="nivel">Nivel *</label>

            <select id="nivel" required>
                <option value="">Seleccionar nivel</option>
                <option value="primaria">Primaria</option>
                <option value="secundaria">Secundaria</option>
            </select>
        </div>

        <div class="campo">
            <label for="grado">Grado *</label>

            <select id="grado" disabled required>
                <option value="">Selecciona el nivel primero</option>
            </select>
        </div>

        <div class="campo completo">
            <label for="aula_id">Sección *</label>

            <select id="aula_id" name="aula_id" required disabled>
                <option value="">Selecciona el grado primero</option>
            </select>
        </div>

        <div class="campo completo">
            <label for="correo">Correo electrónico *</label>

            <input
                type="email"
                id="correo"
                name="correo"
                maxlength="150"
                placeholder="ejemplo@correo.com"
                value="<?= htmlspecialchars($_POST['correo'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                required
            >
        </div>

        <div class="campo completo">
            <label for="password">Contraseña de 5 números *</label>

            <div class="password-container">

                <input
                    type="password"
                    id="password"
                    name="password"
                    maxlength="5"
                    minlength="5"
                    pattern="[0-9]{5}"
                    inputmode="numeric"
                    autocomplete="new-password"
                    placeholder="Ingresa exactamente 5 números"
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
        </div>

        <button type="submit" class="boton">
            Enviar solicitud de registro
        </button>

    </form>

    <?php endif; ?>

    <a href="login.php" class="volver">
        ← Volver al inicio de sesión
    </a>

    <div class="footer">
        Colegio Alpamayo · Ate, Lima · 2026
    </div>

</div>

<script>

const aulas = <?= json_encode(
    $aulas,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
) ?>;

const nivel = document.getElementById('nivel');
const grado = document.getElementById('grado');
const aula = document.getElementById('aula_id');

function limpiarSelect(select, texto) {

    select.innerHTML = '';

    const opcion = document.createElement('option');
    opcion.value = '';
    opcion.textContent = texto;

    select.appendChild(opcion);
}

/* SELECCIONAR NIVEL */

nivel.addEventListener('change', function () {

    limpiarSelect(grado, 'Seleccionar grado');
    limpiarSelect(aula, 'Selecciona el grado primero');

    grado.disabled = true;
    aula.disabled = true;

    const grados = [...new Set(
        aulas
            .filter(item => item.nivel === nivel.value)
            .map(item => item.grado)
    )];

    grados.forEach(valor => {

        const opcion = document.createElement('option');
        opcion.value = valor;
        opcion.textContent = valor;

        grado.appendChild(opcion);
    });

    grado.disabled = grados.length === 0;
});

/* SELECCIONAR GRADO */

grado.addEventListener('change', function () {

    limpiarSelect(aula, 'Seleccionar sección');
    aula.disabled = true;

    const secciones = aulas.filter(item =>
        item.nivel === nivel.value &&
        String(item.grado) === String(grado.value)
    );

    secciones.forEach(item => {

        const opcion = document.createElement('option');
        opcion.value = item.id;
        opcion.textContent = item.seccion;

        aula.appendChild(opcion);
    });

    aula.disabled = secciones.length === 0;
});

/* SOLO NUMEROS EN LA CONTRASEÑA */

const campoPassword = document.getElementById('password');

campoPassword.addEventListener('input', function () {

    this.value = this.value
        .replace(/[^0-9]/g, '')
        .slice(0, 5);
});

campoPassword.addEventListener('paste', function (evento) {

    evento.preventDefault();

    const texto = evento.clipboardData.getData('text');

    this.value = texto
        .replace(/[^0-9]/g, '')
        .slice(0, 5);
});

/* MOSTRAR Y OCULTAR CONTRASEÑA */

const botonPassword = document.getElementById('togglePassword');
const iconoPassword = document.getElementById('iconoPassword');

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

botonPassword.addEventListener('click', function () {

    if (campoPassword.type === 'password') {

        campoPassword.type = 'text';
        iconoPassword.innerHTML = ojoCerrado;
        botonPassword.title = 'Ocultar contraseña';

    } else {

        campoPassword.type = 'password';
        iconoPassword.innerHTML = ojoAbierto;
        botonPassword.title = 'Mostrar contraseña';
    }
});

</script>

</body>
</html>
