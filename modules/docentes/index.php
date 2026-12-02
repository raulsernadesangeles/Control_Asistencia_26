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

if (empty($_SESSION['csrf_docentes'])) {
    $_SESSION['csrf_docentes'] = bin2hex(random_bytes(32));
}

function e($valor): string {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function normalizarTexto(string $texto): string {
    $texto = mb_strtolower(trim($texto), 'UTF-8');
    $convertido = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $texto);

    if ($convertido !== false) {
        $texto = $convertido;
    }

    return preg_replace('/[^a-z0-9]/', '', $texto);
}

/* MISMO FORMATO DE USUARIO QUE LOS ALUMNOS */
function generarUsuarioUnico(PDO $conexion, string $nombres, string $apellidos): string {
    $partesNombres = preg_split('/\s+/', trim($nombres));
    $partesApellidos = preg_split('/\s+/', trim($apellidos));

    if (count($partesApellidos) < 2) {
        throw new Exception('Ingresa los dos apellidos del docente para generar su usuario.');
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
        ");
        $stmt->execute([$usuario]);

        if ((int)$stmt->fetchColumn() === 0) {
            return $usuario;
        }

        $sufijo = (string)$contador;
        $usuario = substr($base, 0, 50 - strlen($sufijo)) . $sufijo;
        $contador++;
    }
}

/* CIFRAR CONTRASEÑA TEMPORAL */
function cifrarPasswordTemporal(string $password): string {
    $rutaClave = 'C:/xampp8/private/alpamayo_mail_key.php';

    if (!is_file($rutaClave)) {
        throw new RuntimeException('No se encontró la clave privada de cifrado.');
    }

    $claveHex = require $rutaClave;

    if (!is_string($claveHex) || !preg_match('/^[a-fA-F0-9]{64}$/', $claveHex)) {
        throw new RuntimeException('La clave privada no es válida.');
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

/* DESCIFRAR CONTRASEÑA PARA ENVIAR EL CORREO */
function descifrarPasswordTemporal(string $dato): string {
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

/* ENVIAR CORREO DE BIENVENIDA */
function enviarCorreoDocente(PDO $conexion, int $docenteId): void {
    $stmt = $conexion->prepare("
        SELECT
            d.id,
            d.correo,
            u.nombres,
            u.apellidos,
            u.usuario,
            c.password_temporal,
            c.correo_enviado
        FROM docentes d
        INNER JOIN usuarios u ON u.id = d.usuario_id
        INNER JOIN docentes_credenciales c ON c.docente_id = d.id
        WHERE d.id = ?
        LIMIT 1
    ");

    $stmt->execute([$docenteId]);
    $docente = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$docente) {
        throw new RuntimeException('No se encontraron los datos para enviar el correo.');
    }

    if ((int)$docente['correo_enviado'] === 1) {
        throw new RuntimeException('El correo ya fue enviado.');
    }

    if (empty($docente['correo'])) {
        throw new RuntimeException('El docente no tiene un correo electrónico registrado.');
    }

    if (empty($docente['password_temporal'])) {
        throw new RuntimeException('No existe una contraseña temporal para enviar.');
    }

    require_once __DIR__ . '/../../config/mail.php';

    $passwordOriginal = descifrarPasswordTemporal($docente['password_temporal']);
    $mail = crearCorreo();

    $mail->addAddress(
        $docente['correo'],
        $docente['nombres'] . ' ' . $docente['apellidos']
    );

    $mail->isHTML(true);
    $mail->Subject = 'Acceso al sistema - Colegio Alpamayo';

    $nombre = e($docente['nombres'] . ' ' . $docente['apellidos']);
    $usuario = e($docente['usuario']);
    $password = e($passwordOriginal);
    $enlace = 'http://localhost/Control_Asistencia_26/login.php';

    $mail->Body = "
        <div style='font-family:Arial,sans-serif;max-width:600px;margin:auto;color:#29394d'>
            <h2 style='color:#173b70'>¡Bienvenido al Colegio Alpamayo!</h2>
            <p>Hola <strong>{$nombre}</strong>:</p>
            <p>Tu cuenta de docente ha sido creada correctamente.
            Ya puedes ingresar a tu panel con estos datos:</p>

            <div style='background:#f1f4f8;padding:20px;border-radius:8px'>
                <p><strong>Usuario:</strong> {$usuario}</p>
                <p><strong>Contraseña temporal:</strong> {$password}</p>
            </div>

            <p>
                <a href='{$enlace}'
                   style='display:inline-block;background:#173b70;color:#fff;padding:12px 20px;border-radius:7px;text-decoration:none'>
                   Ingresar al sistema
                </a>
            </p>

            <p>Saludos,<br><strong>Colegio Alpamayo</strong></p>
        </div>
    ";

    $mail->AltBody =
        "Bienvenido al Colegio Alpamayo.\n" .
        "Usuario: {$docente['usuario']}\n" .
        "Contraseña temporal: {$passwordOriginal}\n" .
        "Acceso: {$enlace}";

    $mail->send();

    $stmt = $conexion->prepare("
        UPDATE docentes_credenciales
        SET correo_enviado = 1,
            password_temporal = NULL
        WHERE docente_id = ?
          AND correo_enviado = 0
    ");

    $stmt->execute([$docenteId]);

    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('El correo se envió, pero no se pudo actualizar su estado.');
    }
}

function responderJson(array $datos, int $codigo = 200): void {
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}
function obtenerDocentes(PDO $conexion, string $busqueda = ''): array {
    $sql = "
        SELECT
            d.id,
            d.dni,
            d.telefono,
            d.correo,
            d.especialidad,
            u.nombres,
            u.apellidos,
            u.usuario,
            u.estado,
            c.correo_enviado
        FROM docentes d
        INNER JOIN usuarios u ON u.id = d.usuario_id
        LEFT JOIN docentes_credenciales c ON c.docente_id = d.id
        WHERE u.rol = 'docente'
    ";

    $params = [];

    if ($busqueda !== '') {
        $sql .= " AND (
            d.dni LIKE ?
            OR d.telefono LIKE ?
            OR d.correo LIKE ?
            OR d.especialidad LIKE ?
            OR u.nombres LIKE ?
            OR u.apellidos LIKE ?
            OR u.usuario LIKE ?
        )";

        $term = '%' . $busqueda . '%';
        $params = array_fill(0, 7, $term);
    }

    $sql .= " ORDER BY d.id ASC";

    $stmt = $conexion->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function obtenerAulas(PDO $conexion): array {
    return $conexion->query("
        SELECT id, grado, seccion, nivel
        FROM aulas
        ORDER BY CASE LOWER(nivel) WHEN 'primaria' THEN 1 WHEN 'secundaria' THEN 2 ELSE 3 END, grado, seccion
    ")->fetchAll(PDO::FETCH_ASSOC);
}

function obtenerAulasAsignadas(PDO $conexion, int $docenteId): array {
    $stmt = $conexion->prepare("
        SELECT aula_id
        FROM docente_aulas
        WHERE docente_id = ?
        ORDER BY aula_id
    ");
    $stmt->execute([$docenteId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function guardarAulasDocente(PDO $conexion, int $docenteId, array $aulasIds): void {
    $stmt = $conexion->prepare("DELETE FROM docente_aulas WHERE docente_id = ?");
    $stmt->execute([$docenteId]);

    if (!$aulasIds) {
        return;
    }

    $stmt = $conexion->prepare("
        INSERT INTO docente_aulas (docente_id, aula_id)
        VALUES (?, ?)
    ");

    foreach ($aulasIds as $aulaId) {
        $stmt->execute([$docenteId, $aulaId]);
    }
}

function obtenerConteosDocentes(PDO $conexion): array {
    $datos = $conexion->query("
        SELECT
            COUNT(*) AS total,
            SUM(u.estado = 1) AS activos,
            SUM(u.estado = 0) AS inactivos
        FROM docentes d
        INNER JOIN usuarios u ON u.id = d.usuario_id
        WHERE u.rol = 'docente'
    ")->fetch(PDO::FETCH_ASSOC);

    return [
        'total' => (int)($datos['total'] ?? 0),
        'activos' => (int)($datos['activos'] ?? 0),
        'inactivos' => (int)($datos['inactivos'] ?? 0)
    ];
}

function renderTablaDocentes(array $docentes, PDO $conexion): string {
    ob_start();

    if ($docentes):
        foreach ($docentes as $docente):
            $aulasAsignadas = obtenerAulasAsignadas($conexion, (int)$docente['id']);
            $activo = (int)$docente['estado'] === 1;
            $correoEnviado = (int)($docente['correo_enviado'] ?? 0) === 1;
?>
<tr>
    <td><?= (int)$docente['id'] ?></td>
    <td><?= e($docente['apellidos'] . ', ' . $docente['nombres']) ?></td>
    <td><?= e($docente['dni']) ?></td>
    <td><?= e($docente['telefono'] ?? '-') ?></td>
    <td><?= e($docente['correo'] ?? '-') ?></td>
    <td><?= e($docente['especialidad'] ?? '-') ?></td>
    <td><?= e($docente['usuario']) ?></td>
    <td>
        <span class="estado <?= $activo ? 'activo' : 'inactivo' ?>">
            <?= $activo ? 'Activo' : 'Inactivo' ?>
        </span>
    </td>
    <td class="acciones-tabla">
        <button
            type="button"
            class="btn-accion btn-editar"
            data-docente='<?= e(json_encode([
                'id' => (int)$docente['id'],
                'nombres' => $docente['nombres'],
                'apellidos' => $docente['apellidos'],
                'dni' => $docente['dni'],
                'telefono' => $docente['telefono'],
                'correo' => $docente['correo'],
                'especialidad' => $docente['especialidad'],
                'usuario' => $docente['usuario'],
                'aulas' => $aulasAsignadas
            ], JSON_UNESCAPED_UNICODE)) ?>'>
            Editar
        </button>

        <?php if (!$correoEnviado && !empty($docente['correo'])): ?>
            <button
                type="button"
                class="btn-accion btn-reenviar"
                data-reenviar="<?= (int)$docente['id'] ?>">
                Enviar correo
            </button>
        <?php endif; ?>

        <button
            type="button"
            class="btn-accion btn-eliminar"
            data-eliminar="<?= (int)$docente['id'] ?>"
            data-nombre="<?= e($docente['nombres'] . ' ' . $docente['apellidos']) ?>">
            Eliminar
        </button>
    </td>
</tr>
<?php
        endforeach;
    else:
?>
<tr>
    <td colspan="9" class="sin-datos">
        No se encontraron docentes registrados.
    </td>
</tr>
<?php
    endif;

    return (string)ob_get_clean();
}

/* CONSULTA EN TIEMPO REAL */
if (isset($_GET['ajax']) && $_GET['ajax'] === 'buscar') {
    $busquedaAjax = trim($_GET['buscar'] ?? '');
    $lista = obtenerDocentes($conexion, $busquedaAjax);

    responderJson([
        'ok' => true,
        'filas' => renderTablaDocentes($lista, $conexion),
        'conteos' => obtenerConteosDocentes($conexion)
    ]);
}

/* PROCESAR ACCIONES AJAX */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax'] ?? '') === '1') {
    $token = $_POST['csrf_token'] ?? '';

    if (!is_string($token) || !hash_equals($_SESSION['csrf_docentes'], $token)) {
        responderJson([
            'ok' => false,
            'mensaje' => 'La sesión de seguridad venció. Recarga la página.'
        ], 403);
    }

    $accion = $_POST['accion'] ?? '';
    $mensaje = '';
    $credenciales = null;

    try {
        if ($accion === 'guardar') {
            $id = (int)($_POST['id'] ?? 0);
            $nombres = trim($_POST['nombres'] ?? '');
            $apellidos = trim($_POST['apellidos'] ?? '');
            $dni = preg_replace('/\D/', '', $_POST['dni'] ?? '');
            $telefono = trim($_POST['telefono'] ?? '');
            $correo = trim($_POST['correo'] ?? '');
            $especialidad = trim($_POST['especialidad'] ?? '');
            $enviarCorreo = ($_POST['enviar_correo'] ?? '0') === '1';
            $aulasRecibidas = $_POST['aulas'] ?? [];
            if (!is_array($aulasRecibidas)) {
                throw new Exception('La selección de aulas no es válida.');
            }
            $aulasSeleccionadas = array_values(array_unique(array_filter(
                array_map('intval', $aulasRecibidas),
                static fn($aulaId) => $aulaId > 0
            )));

            if ($aulasSeleccionadas) {
                $marcadores = implode(',', array_fill(0, count($aulasSeleccionadas), '?'));
                $stmtAulas = $conexion->prepare("SELECT COUNT(*) FROM aulas WHERE id IN ($marcadores)");
                $stmtAulas->execute($aulasSeleccionadas);
                if ((int)$stmtAulas->fetchColumn() !== count($aulasSeleccionadas)) {
                    throw new Exception('Una de las aulas seleccionadas ya no existe. Recarga la página.');
                }
            }

            if ($nombres === '' || $apellidos === '' || $dni === '') {
                throw new Exception('Completa los nombres, apellidos y DNI.');
            }

            if (!preg_match('/^[0-9]{8}$/', $dni)) {
                throw new Exception('El DNI debe contener exactamente 8 dígitos.');
            }

            if ($enviarCorreo && $correo === '') {
                throw new Exception('Ingresa el correo del docente para enviar sus credenciales.');
            }

            if ($correo !== '' && !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Ingresa un correo electrónico válido.');
            }

            if (
                mb_strlen($nombres) > 100 ||
                mb_strlen($apellidos) > 100 ||
                mb_strlen($telefono) > 20 ||
                mb_strlen($correo) > 100 ||
                mb_strlen($especialidad) > 100
            ) {
                throw new Exception('Uno de los campos supera el límite permitido.');
            }

            $sqlDni = "SELECT id FROM docentes WHERE dni = ?";
            $paramsDni = [$dni];

            if ($id > 0) {
                $sqlDni .= " AND id <> ?";
                $paramsDni[] = $id;
            }

            $stmt = $conexion->prepare($sqlDni);
            $stmt->execute($paramsDni);

            if ($stmt->fetch()) {
                throw new Exception('El DNI ya está registrado.');
            }

            if ($id > 0) {
                $conexion->beginTransaction();

                try {
                    $stmt = $conexion->prepare("
                        SELECT usuario_id
                        FROM docentes
                        WHERE id = ?
                        FOR UPDATE
                    ");
                    $stmt->execute([$id]);
                    $actual = $stmt->fetch(PDO::FETCH_ASSOC);

                    if (!$actual) {
                        throw new Exception('No se encontró el docente.');
                    }

                    $usuarioId = (int)$actual['usuario_id'];

                    $stmt = $conexion->prepare("
                        UPDATE usuarios
                        SET nombres = ?, apellidos = ?, correo = ?
                        WHERE id = ? AND rol = 'docente'
                    ");
                    $stmt->execute([
                        $nombres,
                        $apellidos,
                        $correo !== '' ? $correo : null,
                        $usuarioId
                    ]);

                    $stmt = $conexion->prepare("
                        UPDATE docentes
                        SET dni = ?, telefono = ?, correo = ?, especialidad = ?
                        WHERE id = ?
                    ");
                    $stmt->execute([
                        $dni,
                        $telefono !== '' ? $telefono : null,
                        $correo !== '' ? $correo : null,
                        $especialidad !== '' ? $especialidad : null,
                        $id
                    ]);

                    guardarAulasDocente($conexion, $id, $aulasSeleccionadas);

                    $conexion->commit();
                    $mensaje = 'Datos del docente y aulas asignadas actualizados correctamente.';

                } catch (Throwable $ex) {
                    if ($conexion->inTransaction()) {
                        $conexion->rollBack();
                    }
                    throw $ex;
                }

            } else {
    if ($correo === '') {
        throw new Exception('Ingresa el correo electrónico del docente.');
    }

    // Si no existen docentes, reiniciar el contador para comenzar en ID 1.
    $cantidadDocentes = (int)$conexion
        ->query("SELECT COUNT(*) FROM docentes")
        ->fetchColumn();

    if ($cantidadDocentes === 0) {
        $conexion->exec("ALTER TABLE docentes AUTO_INCREMENT = 1");
    }

    $conexion->beginTransaction();

                try {
                    $usuario = generarUsuarioUnico($conexion, $nombres, $apellidos);
                    $password = (string)random_int(10000, 99999);

                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    if ($hash === false) {
                        throw new RuntimeException('No se pudo proteger la contraseña.');
                    }

                    $passwordCifrada = cifrarPasswordTemporal($password);

                    $stmt = $conexion->prepare("
                        INSERT INTO usuarios
                            (nombres, apellidos, usuario, correo, password, rol, estado)
                        VALUES (?, ?, ?, ?, ?, 'docente', 1)
                    ");
                    $stmt->execute([
                        $nombres,
                        $apellidos,
                        $usuario,
                        $correo,
                        $hash
                    ]);

                    $usuarioId = (int)$conexion->lastInsertId();

                    // BUSCAR EL PRIMER ID DISPONIBLE
$idsExistentes = $conexion->query("
    SELECT id FROM docentes ORDER BY id ASC
")->fetchAll(PDO::FETCH_COLUMN);

$nuevoId = 1;

foreach ($idsExistentes as $idExistente) {
    $idExistente = (int)$idExistente;

    if ($idExistente === $nuevoId) {
        $nuevoId++;
    } elseif ($idExistente > $nuevoId) {
        break;
    }
}

$stmt = $conexion->prepare("
    INSERT INTO docentes
        (id, usuario_id, dni, telefono, correo, especialidad)
    VALUES (?, ?, ?, ?, ?, ?)
");

$stmt->execute([
    $nuevoId,
    $usuarioId,
    $dni,
    $telefono !== '' ? $telefono : null,
    $correo,
    $especialidad !== '' ? $especialidad : null
]);

$docenteId = $nuevoId;

                    guardarAulasDocente($conexion, $docenteId, $aulasSeleccionadas);

                    $stmt = $conexion->prepare("
                        INSERT INTO docentes_credenciales
                            (docente_id, password_temporal, correo_enviado)
                        VALUES (?, ?, 0)
                    ");
                    $stmt->execute([$docenteId, $passwordCifrada]);

                    $conexion->commit();

                    $mensaje = 'Docente registrado correctamente.';
                    $credenciales = [
                        'usuario' => $usuario,
                        'password' => $password
                    ];

                    if ($enviarCorreo) {
                        try {
                            enviarCorreoDocente($conexion, $docenteId);
                            $mensaje .= ' El correo con sus credenciales fue enviado.';
                            $credenciales = null;
                        } catch (Throwable $mailError) {
                            error_log('Error enviando correo docente: ' . $mailError->getMessage());
                            $mensaje .= ' No se pudo enviar el correo. Puedes reintentarlo desde el listado.';
                        }
                    } else {
                        $mensaje .= ' Guarda las credenciales que aparecen en pantalla.';
                    }

                } catch (Throwable $ex) {
                    if ($conexion->inTransaction()) {
                        $conexion->rollBack();
                    }
                    throw $ex;
                }
            }
        } elseif ($accion === 'cambiar_estado') {
            $id = (int)($_POST['id'] ?? 0);
            $estado = (int)($_POST['estado'] ?? -1);

            if ($id <= 0 || !in_array($estado, [0, 1], true)) {
                throw new Exception('Los datos del estado no son válidos.');
            }

            $stmt = $conexion->prepare("
                UPDATE usuarios u
                INNER JOIN docentes d ON d.usuario_id = u.id
                SET u.estado = ?
                WHERE d.id = ? AND u.rol = 'docente'
            ");
            $stmt->execute([$estado, $id]);

            $mensaje = $estado === 1
                ? 'Docente activado correctamente.'
                : 'Docente desactivado correctamente.';

        } elseif ($accion === 'eliminar') {
            $id = (int)($_POST['id'] ?? 0);

            if ($id <= 0) {
                throw new Exception('Docente no válido.');
            }

            $stmt = $conexion->prepare("
                SELECT usuario_id
                FROM docentes
                WHERE id = ?
            ");
            $stmt->execute([$id]);
            $docente = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$docente) {
                throw new Exception('No se encontró el docente.');
            }

            $usuarioId = (int)$docente['usuario_id'];

            $stmt = $conexion->prepare("
                SELECT COUNT(*)
                FROM asistencias
                WHERE registrado_por = ?
            ");
            $stmt->execute([$usuarioId]);

            if ((int)$stmt->fetchColumn() > 0) {
                throw new Exception(
                    'No se puede eliminar porque este docente ya registró asistencias. Puedes desactivar su cuenta para conservar el historial.'
                );
            }

            $conexion->beginTransaction();

            try {
                $stmt = $conexion->prepare("
                    DELETE FROM docentes_credenciales
                    WHERE docente_id = ?
                ");
                $stmt->execute([$id]);

                $stmt = $conexion->prepare("
                    DELETE FROM docentes
                    WHERE id = ?
                ");
                $stmt->execute([$id]);

                $stmt = $conexion->prepare("
                    DELETE FROM usuarios
                    WHERE id = ? AND rol = 'docente'
                ");
                $stmt->execute([$usuarioId]);

                $conexion->commit();

// Si se eliminó el último docente, reiniciar el AUTO_INCREMENT.
$cantidadDocentes = (int)$conexion
    ->query("SELECT COUNT(*) FROM docentes")
    ->fetchColumn();

if ($cantidadDocentes === 0) {
    $conexion->exec("ALTER TABLE docentes AUTO_INCREMENT = 1");
}

$mensaje = 'Docente eliminado correctamente.';

            } catch (Throwable $ex) {
                if ($conexion->inTransaction()) {
                    $conexion->rollBack();
                }
                throw $ex;
            }

        } elseif ($accion === 'reenviar_correo') {
            $id = (int)($_POST['id'] ?? 0);

            if ($id <= 0) {
                throw new Exception('Docente no válido.');
            }

            enviarCorreoDocente($conexion, $id);
            $mensaje = 'Correo de acceso enviado correctamente.';

        } else {
            throw new Exception('Acción no reconocida.');
        }

        $busquedaActual = trim($_POST['busqueda_actual'] ?? '');
        $lista = obtenerDocentes($conexion, $busquedaActual);

        responderJson([
            'ok' => true,
            'mensaje' => $mensaje,
            'credenciales' => $credenciales,
            'filas' => renderTablaDocentes($lista, $conexion),
            'conteos' => obtenerConteosDocentes($conexion)
        ]);

    } catch (PDOException $ex) {
        error_log('Error en gestión de docentes: ' . $ex->getMessage());

        $mensajeError = $ex->getCode() === '23000'
            ? 'El DNI, correo o usuario ya está registrado, o existe una relación que impide la operación.'
            : 'Ocurrió un error de base de datos. Revisa el registro de errores.';

        responderJson([
            'ok' => false,
            'mensaje' => $mensajeError
        ], 400);

    } catch (Throwable $ex) {
        error_log('Error en gestión de docentes: ' . $ex->getMessage());

        responderJson([
            'ok' => false,
            'mensaje' => $ex->getMessage()
        ], 400);
    }
}

/* CARGAR DOCENTE PARA EDICIÓN */
$editar = null;

if (isset($_GET['editar'])) {
    $stmt = $conexion->prepare("
        SELECT
            d.*,
            u.nombres,
            u.apellidos,
            u.usuario
        FROM docentes d
        INNER JOIN usuarios u ON u.id = d.usuario_id
        WHERE d.id = ? AND u.rol = 'docente'
        LIMIT 1
    ");

    $stmt->execute([(int)$_GET['editar']]);
    $editar = $stmt->fetch(PDO::FETCH_ASSOC);
}

$aulasDisponibles = obtenerAulas($conexion);
$aulasAsignadasEditar = $editar ? obtenerAulasAsignadas($conexion, (int)$editar['id']) : [];

/* CARGA INICIAL */
$busqueda = trim($_GET['buscar'] ?? '');
$docentes = obtenerDocentes($conexion, $busqueda);
$conteos = obtenerConteosDocentes($conexion);

$total = $conteos['total'];
$activos = $conteos['activos'];
$inactivos = $conteos['inactivos'];

$filasIniciales = renderTablaDocentes($docentes, $conexion);
?>

<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Docentes | Colegio Alpamayo</title>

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
    max-width: 1350px;
    margin: 35px auto;
    padding: 0 25px;
}

.contenido-principal {
    display: grid;
    grid-template-columns: 1fr;
    gap: 20px;
}

.contenido-principal > .panel {
    width: 100%;
    min-width: 0;
}

.encabezado {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 25px;
    gap: 15px;
}

.encabezado h1 {
    margin: 0;
    font-size: 27px;
}

/* BOTONES */
.boton {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border: 0;
    padding: 11px 17px;
    border-radius: 8px;
    background: #2864e8;
    color: #fff;
    cursor: pointer;
    text-decoration: none;
    font-size: 14px;
    font-weight: 600;
}

.boton:hover {
    background: #174fc8;
}

.volver-inicio {
    background: #193b6b !important;
    color: #fff !important;
    box-shadow: 0 3px 8px rgba(25,59,107,.16);
}

.volver-inicio:hover {
    background: #102c52 !important;
}

.secundario {
    background: #e9eef8;
    color: #263b60;
}

.secundario:hover {
    background: #dce4f3;
}

.tarjetas {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 18px;
    margin-bottom: 25px;
    width: 100%;
}

.tarjeta {
    width: 100%;
    min-width: 0;
    background: #ffffff;
    padding: 22px 24px;
    border: 1px solid #e5eaf2;
    border-radius: 13px;
    box-shadow: 0 3px 12px rgba(20, 40, 65, 0.05);
}

.tarjeta span {
    display: block;
    color: #78849b;
    font-size: 13px;
}

.tarjeta h2 {
    font-size: 27px;
    margin: 10px 0 0;
    color: #17233e;
}

.tarjeta .numero-activos {
    color: #16834a;
}

.numero-inactivos { color: #bd3434; }

.panel {
    background: #fff;
    padding: 24px;
    border-radius: 13px;
    border: 1px solid #e8edf5;
    margin-bottom: 22px;
    box-shadow: 0 3px 12px rgba(20,40,65,.035);
}

.panel h2 {
    font-size: 19px;
    margin: 0 0 20px;
}

/* FORMULARIO */
.formulario {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 17px;
}

.campo label {
    display: block;
    margin-bottom: 8px;
    font-size: 13px;
    font-weight: 700;
}

.campo input {
    width: 100%;
    padding: 12px;
    border: 1px solid #dce3ef;
    border-radius: 8px;
    outline: none;
    background: #fff;
    font-family: Arial, sans-serif;
}

.campo input:focus {
    border-color: #2864e8;
    box-shadow: 0 0 0 3px rgba(40,100,232,.09);
}

.campo input[readonly] {
    background: #e8effc;
    color: #193b6b;
    font-weight: 600;
}

.campo small {
    display: block;
    margin-top: 6px;
    color: #78849b;
    font-size: 11px;
}

.campo-completo {
    grid-column: 1 / -1;
}

.opcion-correo {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 13px 15px;
    border: 1px solid #dce3ef;
    border-radius: 8px;
    background: #f8faff;
    grid-column: 1 / -1;
}

.opcion-correo input {
    width: 17px;
    height: 17px;
    accent-color: #2864e8;
}

.asignacion-aulas {
    grid-column: 1 / -1;
    border: 1px solid #dce3ef;
    border-radius: 10px;
    padding: 16px;
    background: #fbfcff;
}

.asignacion-aulas h3 {
    margin: 0 0 6px;
    font-size: 15px;
}

.asignacion-aulas p {
    margin: 0 0 13px;
    color: #78849b;
    font-size: 12px;
}

.lista-aulas {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 9px;
}

.aula-opcion {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 10px 11px;
    border: 1px solid #e1e7f0;
    border-radius: 8px;
    background: #fff;
    font-size: 12px;
    cursor: pointer;
}

.aula-opcion input {
    width: 16px;
    height: 16px;
    margin: 0;
    accent-color: #2864e8;
}

@media(max-width:900px) {
    .lista-aulas { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media(max-width:520px) {
    .lista-aulas { grid-template-columns: 1fr; }
}

.opcion-correo label {
    margin: 0;
    cursor: pointer;
    font-size: 13px;
    font-weight: 600;
}

.acciones {
    grid-column: 1 / -1;
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}
/* BUSCADOR */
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
    outline: none;
}

.busqueda input:focus {
    border-color: #2864e8;
    box-shadow: 0 0 0 3px rgba(40,100,232,.09);
}

.tabla-contenedor {
    width: 100%;
    overflow-x: hidden;
}

table {
    width: 100%;
    table-layout: fixed;
    border-collapse: collapse;
}

th, td {
    padding: 12px 7px;
    text-align: left;
    vertical-align: middle;
    font-size: 12px;
}

th:nth-child(1), td:nth-child(1) {
    width: 5%;
    white-space: nowrap;
}

th:nth-child(2), td:nth-child(2) {
    width: 16%;
}

th:nth-child(3), td:nth-child(3) {
    width: 9%;
    white-space: nowrap;
}

th:nth-child(4), td:nth-child(4) {
    width: 10%;
    white-space: nowrap;
}

th:nth-child(5), td:nth-child(5) {
    width: 19%;
    overflow-wrap: anywhere;
}

th:nth-child(6), td:nth-child(6) {
    width: 10%;
}

th:nth-child(7), td:nth-child(7) {
    width: 11%;
    overflow-wrap: anywhere;
}

th:nth-child(8), td:nth-child(8) {
    width: 8%;
    white-space: nowrap;
}

th:nth-child(9), td:nth-child(9) {
    width: 12%;
    white-space: nowrap;
}

th {
    color: #71809a;
    background: #f8f9fc;
    white-space: nowrap;
}

tbody tr {
    border-bottom: 1px solid #e8edf5;
}

tbody tr:hover {
    background: #f8faff;
}

.btn-accion

.btn-reenviar {
    color: #2864e8;
}

.btn-accion:hover {
    text-decoration: underline;
}

.alerta {
    padding: 13px 15px;
    border-radius: 8px;
    margin-bottom: 18px;
    background: #dcfce9;
    color: #16834a;
    font-size: 13px;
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

.estado-carga {
    opacity: .55;
    pointer-events: none;
}

/* MODAL DE EDICIÓN */
.modal {
    display: none;
    position: fixed;
    inset: 0;
    z-index: 1000;
    padding: 20px;
    background: rgba(15,29,53,.48);
    align-items: center;
    justify-content: center;
}

.modal.abierto {
    display: flex;
}

.modal-contenido {
    position: relative;
    width: min(700px, 100%);
    max-height: 90vh;
    overflow-y: auto;
    padding: 28px;
    border-radius: 14px;
    background: #fff;
    box-shadow: 0 20px 60px rgba(10,25,50,.2);
}

.modal-contenido h2 {
    margin: 0 35px 22px 0;
}

.modal-cerrar {
    position: absolute;
    top: 12px;
    right: 16px;
    border: 0;
    background: transparent;
    color: #64748b;
    font-size: 28px;
    cursor: pointer;
}

@media(max-width:700px) {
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

    .campo-completo,
    .opcion-correo,
    .acciones {
        grid-column: 1;
    }

    .busqueda {
        flex-wrap: wrap;
    }

    .busqueda input {
        flex-basis: 100%;
    }

    .panel {
        padding: 17px;
    }
}
/* DISEÑO DEFINITIVO DE BOTONES DE ACCIONES */
.acciones-tabla button.btn-accion {
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    padding: 7px 13px !important;
    margin: 2px 4px 2px 0 !important;
    border-radius: 7px !important;
    font-family: Arial, sans-serif !important;
    font-size: 12px !important;
    font-weight: 600 !important;
    cursor: pointer !important;
    transition: all .2s ease !important;
    text-decoration: none !important;
}

/* EDITAR */
.acciones-tabla button.btn-editar {
    color: #2563eb !important;
    background: #eff6ff !important;
    border: 1px solid #bfdbfe !important;
}

.acciones-tabla button.btn-editar:hover {
    background: #dbeafe !important;
    border-color: #93c5fd !important;
}

/* ELIMINAR */
.acciones-tabla button.btn-eliminar {
    color: #dc2626 !important;
    background: #fef2f2 !important;
    border: 1px solid #fecaca !important;
}

.acciones-tabla button.btn-eliminar:hover {
    background: #fee2e2 !important;
    border-color: #fca5a5 !important;
}

/* PANEL ADMINISTRATIVO: MISMA ESTRUCTURA DEL RESTO DEL SISTEMA */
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
            <a href="./" class="active"><span>Docentes</span></a>
            <a href="../aulas/"><span>Aulas y Secciones</span></a>
            <a href="../supervision/"><span>Supervisión de asistencia</span></a>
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

    <div class="encabezado">
        <h1>Gestión de docentes</h1>

        <a href="../../index.php" class="boton volver-inicio">
            Volver al inicio
        </a>
    </div>

    <div id="alertas"></div>

    <div class="tarjetas">

    <div class="tarjeta">
        <span>Docentes registrados</span>
        <h2 id="totalDocentes"><?= $total ?></h2>
    </div>

    <div class="tarjeta">
        <span>Docentes activos</span>
        <h2 class="numero-activos" id="docentesActivos">
            <?= $activos ?>
        </h2>
    </div>

</div>

    <div class="panel">
        <h2 id="tituloFormulario">
            <?= $editar ? 'Editar docente' : 'Registrar nuevo docente' ?>
        </h2>

        <form method="POST" class="formulario" id="formDocente">

            <input type="hidden" name="ajax" value="1">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_docentes']) ?>">
            <input type="hidden" name="accion" value="guardar">
            <input type="hidden" name="id" id="docenteId" value="<?= e($editar['id'] ?? 0) ?>">

            <div class="campo">
                <label for="nombres">Nombres *</label>
                <input
                    type="text"
                    name="nombres"
                    id="nombres"
                    maxlength="100"
                    required
                    placeholder="Ingrese los nombres"
                    value="<?= e($editar['nombres'] ?? '') ?>"
                >
            </div>

            <div class="campo">
                <label for="apellidos">Apellidos *</label>
                <input
                    type="text"
                    name="apellidos"
                    id="apellidos"
                    maxlength="100"
                    required
                    placeholder="Ingrese los dos apellidos"
                    value="<?= e($editar['apellidos'] ?? '') ?>"
                >
            </div>

            <div class="campo">
                <label for="dni">DNI *</label>
                <input
                    type="text"
                    name="dni"
                    id="dni"
                    maxlength="8"
                    minlength="8"
                    inputmode="numeric"
                    pattern="[0-9]{8}"
                    required
                    placeholder="Ingrese 8 dígitos"
                    value="<?= e($editar['dni'] ?? '') ?>"
                >
                <small>Debe contener exactamente 8 números.</small>
            </div>

            <div class="campo">
                <label for="telefono">Teléfono</label>
                <input
                    type="text"
                    name="telefono"
                    id="telefono"
                    maxlength="20"
                    placeholder="Ingrese el teléfono"
                    value="<?= e($editar['telefono'] ?? '') ?>"
                >
            </div>

            <div class="campo">
                <label for="correo">Correo electrónico *</label>
                <input
                    type="email"
                    name="correo"
                    id="correo"
                    maxlength="100"
                    placeholder="ejemplo@correo.com"
                    value="<?= e($editar['correo'] ?? '') ?>"
                    <?= $editar ? '' : 'required' ?>
                >
            </div>

            <div class="campo">
                <label for="especialidad">Especialidad</label>
                <input
                    type="text"
                    name="especialidad"
                    id="especialidad"
                    maxlength="100"
                    placeholder="Ejemplo: Matemática"
                    value="<?= e($editar['especialidad'] ?? '') ?>"
                >
            </div>

            <div class="asignacion-aulas">
                <h3>Asignación de aulas</h3>
                <p>Selecciona una o varias aulas para este docente. Puedes modificar esta selección cuando lo necesites.</p>
                <div class="lista-aulas" id="listaAulas">
                    <?php foreach ($aulasDisponibles as $aula): ?>
                        <?php
                            $aulaId = (int)$aula['id'];
                            $nivel = ucfirst((string)$aula['nivel']);
                            $etiquetaAula = $nivel . ' - ' . (int)$aula['grado'] . '° ' . $aula['seccion'];
                        ?>
                        <label class="aula-opcion">
                            <input
                                type="checkbox"
                                name="aulas[]"
                                value="<?= $aulaId ?>"
                                data-aula-checkbox
                                <?= in_array($aulaId, $aulasAsignadasEditar, true) ? 'checked' : '' ?>
                            >
                            <span><?= e($etiquetaAula) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>

            <?php if (!$editar): ?>
                <div class="opcion-correo">
                    <input
                        type="checkbox"
                        id="enviarCorreo"
                        name="enviar_correo"
                        value="1"
                        checked
                    >
                    <label for="enviarCorreo">
                        Enviar al correo del docente sus datos de acceso
                    </label>
                </div>
            <?php endif; ?>

            <div class="acciones">
                <button type="submit" class="boton" id="btnGuardar">
                    <?= $editar ? 'Guardar cambios' : 'Registrar docente' ?>
                </button>

                <?php if ($editar): ?>
                    <button type="button" class="boton secundario" id="btnCancelarEdicion">
                        Cancelar edición
                    </button>
                <?php endif; ?>
            </div>

        </form>
    </div>
    <div class="panel">
        <h2>Listado de docentes</h2>

        <form method="GET" class="busqueda" id="formBusqueda">
            <input
                type="text"
                name="buscar"
                id="buscarDocente"
                placeholder="Buscar por nombre, DNI, usuario o especialidad..."
                value="<?= e($busqueda) ?>"
                autocomplete="off"
            >

            <button type="submit" class="boton">Buscar</button>

            <button type="button" class="boton secundario" id="limpiarBusqueda">
                Limpiar
            </button>
        </form>

        <div class="tabla-contenedor" id="contenedorTabla">
            <table>
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Docente</th>
                        <th>DNI</th>
                        <th>Teléfono</th>
                        <th>Correo</th>
                        <th>Especialidad</th>
                        <th>Usuario</th>
                        <th>Estado</th>
                        <th>Acciones</th>
                    </tr>
                </thead>

                <tbody id="cuerpoDocentes">
                    <?= $filasIniciales ?>
                </tbody>
            </table>
        </div>
        </div>
</div>

</div>
        </main>
    </div>
</div>

<div class="modal" id="modalCredenciales" aria-hidden="true">
    <div class="modal-contenido">
        <button type="button" class="modal-cerrar" id="cerrarCredenciales">&times;</button>

        <h2>Credenciales del docente</h2>

        <div class="alerta">
            El docente fue registrado, pero no se seleccionó el envío de correo.
            Guarda estos datos y entrégaselos al docente.
        </div>

        <div class="campo">
            <label>Nombre de usuario</label>
            <input type="text" id="credencialUsuario" readonly>
        </div>

        <div class="campo" style="margin-top:15px">
            <label>Contraseña temporal</label>
            <input type="text" id="credencialPassword" readonly>
        </div>

        <div class="acciones" style="margin-top:20px">
            <button type="button" class="boton" id="copiarCredenciales">
                Copiar credenciales
            </button>
            <button type="button" class="boton secundario" id="cerrarCredencialesBoton">
                Cerrar
            </button>
        </div>
    </div>
</div>
<script>
(() => {
    const formDocente = document.getElementById('formDocente');
    const formBusqueda = document.getElementById('formBusqueda');

    const inputNombres = document.getElementById('nombres');
    const inputApellidos = document.getElementById('apellidos');
    const inputDni = document.getElementById('dni');
    const inputCorreo = document.getElementById('correo');

    const inputBusqueda = document.getElementById('buscarDocente');
    const cuerpo = document.getElementById('cuerpoDocentes');
    const contenedorTabla = document.getElementById('contenedorTabla');

    const totalDocentes = document.getElementById('totalDocentes');
    const docentesActivos = document.getElementById('docentesActivos');

    const alertas = document.getElementById('alertas');
    const btnGuardar = document.getElementById('btnGuardar');

    const modalCredenciales = document.getElementById('modalCredenciales');
    const cerrarCredenciales = document.getElementById('cerrarCredenciales');
    const cerrarCredencialesBoton = document.getElementById('cerrarCredencialesBoton');

    let temporizador = null;
    let controlador = null;

    // DNI: SOLO 8 NÚMEROS
    inputDni.addEventListener('input', function() {
        this.value = this.value.replace(/[^0-9]/g, '').slice(0, 8);
    });

    inputDni.addEventListener('paste', function(evento) {
        evento.preventDefault();

        const texto = evento.clipboardData.getData('text');
        this.value = texto.replace(/[^0-9]/g, '').slice(0, 8);
    });

    function mostrarAlerta(mensaje, tipo = 'ok') {
        alertas.innerHTML = '';

        const div = document.createElement('div');
        div.className = tipo === 'error' ? 'alerta error' : 'alerta';
        div.textContent = mensaje;

        alertas.appendChild(div);
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function actualizarContadores(conteos) {
        if (!conteos) return;

        totalDocentes.textContent = conteos.total;
        docentesActivos.textContent = conteos.activos;
    }

    function actualizarTabla(data) {
        cuerpo.innerHTML = data.filas;
        actualizarContadores(data.conteos);
    }

    async function buscarDocentes() {
        if (controlador) controlador.abort();

        controlador = new AbortController();
        contenedorTabla.classList.add('estado-carga');

        try {
            const url = new URL(window.location.href);

            url.search = '';
            url.searchParams.set('ajax', 'buscar');
            url.searchParams.set('buscar', inputBusqueda.value.trim());

            const respuesta = await fetch(url, {
                signal: controlador.signal
            });

            const data = await respuesta.json();

            if (!respuesta.ok || !data.ok) {
                throw new Error(data.mensaje || 'No se pudo realizar la búsqueda.');
            }

            actualizarTabla(data);

        } catch (error) {
            if (error.name !== 'AbortError') {
                mostrarAlerta(error.message, 'error');
            }
        } finally {
            contenedorTabla.classList.remove('estado-carga');
        }
    }

    // BUSCADOR EN TIEMPO REAL
    inputBusqueda.addEventListener('input', function() {
        clearTimeout(temporizador);
        temporizador = setTimeout(buscarDocentes, 250);
    });

    formBusqueda.addEventListener('submit', function(evento) {
        evento.preventDefault();
        clearTimeout(temporizador);
        buscarDocentes();
    });

    document.getElementById('limpiarBusqueda').addEventListener('click', function() {
        inputBusqueda.value = '';
        buscarDocentes();
    });

    // REGISTRAR O EDITAR SIN RECARGAR
    formDocente.addEventListener('submit', async function(evento) {
        evento.preventDefault();

        if (!formDocente.reportValidity()) return;

        if (!/^[0-9]{8}$/.test(inputDni.value)) {
            mostrarAlerta('El DNI debe contener exactamente 8 dígitos.', 'error');
            inputDni.focus();
            return;
        }

        if (inputCorreo.value.trim() !== '' &&
            !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(inputCorreo.value.trim())) {
            mostrarAlerta('Ingresa un correo electrónico válido.', 'error');
            inputCorreo.focus();
            return;
        }

        btnGuardar.disabled = true;
        btnGuardar.textContent = 'Guardando...';

        const datos = new FormData(formDocente);
        datos.set('ajax', '1');
        datos.set('csrf_token', <?= json_encode($_SESSION['csrf_docentes']) ?>);
        datos.set('busqueda_actual', inputBusqueda.value.trim());

        try {
            const respuesta = await fetch(window.location.pathname, {
                method: 'POST',
                body: datos
            });

            const data = await respuesta.json();

            if (!respuesta.ok || !data.ok) {
                throw new Error(data.mensaje || 'No se pudo guardar el docente.');
            }

            actualizarTabla(data);
            mostrarAlerta(data.mensaje);

            if (data.credenciales) {
                document.getElementById('credencialUsuario').value =
                    data.credenciales.usuario;

                document.getElementById('credencialPassword').value =
                    data.credenciales.password;

                modalCredenciales.classList.add('abierto');
                modalCredenciales.setAttribute('aria-hidden', 'false');
            }

            // Después de registrar, dejar el formulario limpio.
            if (document.getElementById('docenteId').value === '0') {
                formDocente.reset();

                if (document.getElementById('enviarCorreo')) {
                    document.getElementById('enviarCorreo').checked = true;
                }

            } else {
                window.location.href = window.location.pathname;
            }

        } catch (error) {
            mostrarAlerta(error.message, 'error');

        } finally {
            btnGuardar.disabled = false;
            btnGuardar.textContent = 'Registrar docente';
        }
    });

    // CERRAR MODAL DE CREDENCIALES
    function cerrarModalCredenciales() {
        modalCredenciales.classList.remove('abierto');
        modalCredenciales.setAttribute('aria-hidden', 'true');
    }

    cerrarCredenciales.addEventListener('click', cerrarModalCredenciales);
    cerrarCredencialesBoton.addEventListener('click', cerrarModalCredenciales);

    modalCredenciales.addEventListener('click', function(evento) {
        if (evento.target === modalCredenciales) {
            cerrarModalCredenciales();
        }
    });

    // COPIAR CREDENCIALES
    document.getElementById('copiarCredenciales').addEventListener('click', async function() {
        const usuario = document.getElementById('credencialUsuario').value;
        const password = document.getElementById('credencialPassword').value;

        try {
            await navigator.clipboard.writeText(
                'Usuario: ' + usuario + '\nContraseña: ' + password
            );

            mostrarAlerta('Credenciales copiadas correctamente.');

        } catch (error) {
            mostrarAlerta('No se pudieron copiar las credenciales.', 'error');
        }
    });

    // ACCIONES DEL LISTADO
    cuerpo.addEventListener('click', async function(evento) {
        const editar = evento.target.closest('[data-docente]');

        if (editar) {
            const datos = JSON.parse(editar.dataset.docente);

            document.getElementById('docenteId').value = datos.id;
            inputNombres.value = datos.nombres;
            inputApellidos.value = datos.apellidos;
            inputDni.value = datos.dni;
            document.getElementById('telefono').value = datos.telefono || '';
            inputCorreo.value = datos.correo || '';
            document.getElementById('especialidad').value = datos.especialidad || '';

            const aulasMarcadas = new Set((datos.aulas || []).map(Number));
            document.querySelectorAll('[data-aula-checkbox]').forEach((checkbox) => {
                checkbox.checked = aulasMarcadas.has(Number(checkbox.value));
            });

            document.getElementById('tituloFormulario').textContent = 'Editar docente';
            btnGuardar.textContent = 'Guardar cambios';

            document.getElementById('formDocente').scrollIntoView({
                behavior: 'smooth',
                block: 'center'
            });

            return;
        }

        const eliminar = evento.target.closest('[data-eliminar]');

        if (eliminar) {
            const nombre = eliminar.dataset.nombre;

            if (!confirm(
                `¿Eliminar definitivamente a ${nombre}? Solo se podrá eliminar si no ha registrado asistencias.`
            )) return;

            await enviarAccion({
                accion: 'eliminar',
                id: eliminar.dataset.eliminar
            });

            return;
        }

        const reenviar = evento.target.closest('[data-reenviar]');

        if (reenviar) {
            if (!confirm('¿Enviar las credenciales de acceso al correo del docente?')) {
                return;
            }

            await enviarAccion({
                accion: 'reenviar_correo',
                id: reenviar.dataset.reenviar
            });
        }
    });

    async function enviarAccion(campos) {
        const datos = new FormData();

        datos.set('ajax', '1');
        datos.set('csrf_token', <?= json_encode($_SESSION['csrf_docentes']) ?>);
        datos.set('busqueda_actual', inputBusqueda.value.trim());

        Object.entries(campos).forEach(([clave, valor]) => {
            datos.set(clave, valor);
        });

        try {
            const respuesta = await fetch(window.location.pathname, {
                method: 'POST',
                body: datos
            });

            const data = await respuesta.json();

            if (!respuesta.ok || !data.ok) {
                throw new Error(data.mensaje || 'No se pudo completar la operación.');
            }

            actualizarTabla(data);
            mostrarAlerta(data.mensaje);

        } catch (error) {
            mostrarAlerta(error.message, 'error');
        }
    }

    // CANCELAR EDICIÓN
    const cancelar = document.getElementById('btnCancelarEdicion');

    if (cancelar) {
        cancelar.addEventListener('click', function() {
            window.location.href = window.location.pathname;
        });
    }

})();
</script>

</body>
</html>