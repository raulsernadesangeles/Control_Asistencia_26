<?php
if (session_status() === PHP_SESSION_NONE) session_start();

if (empty($_SESSION['usuario_id']) || ($_SESSION['rol'] ?? '') !== 'alumno') {
    header('Location: ../login.php');
    exit;
}

require_once __DIR__ . '/../config/database.php';
date_default_timezone_set('America/Lima');

function h($v): string {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

$usuarioId = (int)$_SESSION['usuario_id'];
$stmt = $conexion->prepare("
    SELECT e.id, e.codigo, e.nombres, e.apellidos, e.foto_perfil,
           a.nivel, a.grado, a.seccion
    FROM estudiantes e
    LEFT JOIN aulas a ON a.id = e.aula_id
    WHERE e.usuario_id = ?
    LIMIT 1
");
$stmt->execute([$usuarioId]);
$alumno = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$alumno) {
    http_response_code(404);
    exit('No se encontró un perfil de estudiante asociado a esta cuenta.');
}

$errores = [];
$mensaje = '';
$uploadDir = __DIR__ . '/../uploads/perfiles/';
$uploadUrl = '../uploads/perfiles/';

if (empty($_SESSION['csrf_perfil'])) {
    $_SESSION['csrf_perfil'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_perfil'], $token)) {
        $errores[] = 'La sesión del formulario venció. Actualiza la página e inténtalo nuevamente.';
    } else {
        $accion = $_POST['accion'] ?? 'subir';

        if ($accion === 'eliminar') {
            if (!empty($alumno['foto_perfil'])) {
                $archivoAnterior = basename($alumno['foto_perfil']);
                $rutaAnterior = $uploadDir . $archivoAnterior;

                $stmtUpdate = $conexion->prepare("UPDATE estudiantes SET foto_perfil = NULL WHERE id = ? AND usuario_id = ?");
                $stmtUpdate->execute([(int)$alumno['id'], $usuarioId]);

                if (is_file($rutaAnterior)) {
                    @unlink($rutaAnterior);
                }
                $alumno['foto_perfil'] = null;
                $mensaje = 'Tu foto de perfil fue eliminada.';
            }
        } elseif (!isset($_FILES['foto']) || $_FILES['foto']['error'] === UPLOAD_ERR_NO_FILE) {
            $errores[] = 'Selecciona una imagen antes de guardar.';
        } elseif ($_FILES['foto']['error'] !== UPLOAD_ERR_OK) {
            $errores[] = 'No se pudo subir el archivo. Inténtalo nuevamente.';
        } elseif ($_FILES['foto']['size'] > 3 * 1024 * 1024) {
            $errores[] = 'La imagen no debe superar los 3 MB.';
        } else {
            $tmp = $_FILES['foto']['tmp_name'];
            $info = @getimagesize($tmp);
            $mime = $info['mime'] ?? '';
            $tiposPermitidos = [
                'image/jpeg' => 'jpg',
                'image/png'  => 'png',
                'image/webp' => 'webp'
            ];

            if (!$info || !isset($tiposPermitidos[$mime])) {
                $errores[] = 'Formato no permitido. Utiliza JPG, PNG o WEBP.';
            } else {
                if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true)) {
                    $errores[] = 'No se pudo crear la carpeta para guardar las fotos.';
                } else {
                    $nombreArchivo = bin2hex(random_bytes(16)) . '.' . $tiposPermitidos[$mime];
                    $destino = $uploadDir . $nombreArchivo;

                    if (!move_uploaded_file($tmp, $destino)) {
                        $errores[] = 'No se pudo guardar la imagen en el servidor.';
                    } else {
                        $fotoAnterior = $alumno['foto_perfil'] ?? null;
                        $stmtUpdate = $conexion->prepare("UPDATE estudiantes SET foto_perfil = ? WHERE id = ? AND usuario_id = ?");
                        $stmtUpdate->execute([$nombreArchivo, (int)$alumno['id'], $usuarioId]);

                        if ($fotoAnterior) {
                            $rutaAnterior = $uploadDir . basename($fotoAnterior);
                            if (is_file($rutaAnterior)) @unlink($rutaAnterior);
                        }

                        $alumno['foto_perfil'] = $nombreArchivo;
                        $mensaje = 'Tu foto de perfil se actualizó correctamente.';
                    }
                }
            }
        }
    }
}

$nombreCompleto = trim($alumno['nombres'] . ' ' . $alumno['apellidos']);
$aula = trim(
    ($alumno['nivel'] ? ucfirst($alumno['nivel']) . ' · ' : '') .
    ($alumno['grado'] ? $alumno['grado'] . '°' : '') .
    ($alumno['seccion'] ? ' "' . $alumno['seccion'] . '"' : '')
);
if ($aula === '') $aula = 'Aula no asignada';
$inicial = mb_strtoupper(mb_substr($alumno['nombres'] ?: 'A', 0, 1, 'UTF-8'), 'UTF-8');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Mi perfil | Colegio Alpamayo</title>
<style>
:root{--azul:#173852;--azul2:#244e70;--fondo:#f3f6fa;--texto:#263746;--muted:#718096;--borde:#e5ebf1}
*{box-sizing:border-box}
body{margin:0;font-family:Arial,Helvetica,sans-serif;background:var(--fondo);color:var(--texto)}
.sidebar{width:245px;min-height:100vh;position:fixed;inset:0 auto 0 0;background:var(--azul);color:#fff;padding:24px 16px}
.brand{display:flex;align-items:center;gap:11px;padding:0 8px 25px;border-bottom:1px solid rgba(255,255,255,.16)}
.brand img{width:48px;height:48px;object-fit:contain;background:#fff;border-radius:10px;padding:4px}
.brand strong{display:block;font-size:14px}.brand small{display:block;color:#c7d7e3;margin-top:3px}
.menu-label{margin:27px 10px 10px;color:#a9bfce;font-size:11px;font-weight:bold;letter-spacing:1px;text-transform:uppercase}
.nav a{display:flex;align-items:center;gap:12px;color:#e6eef4;text-decoration:none;padding:13px 12px;margin:5px 0;border-radius:9px;font-size:14px}
.nav a:hover,.nav a.active{background:rgba(255,255,255,.14);color:#fff}
.nav .ico{width:22px;height:22px;display:inline-grid;place-items:center;border:1px solid rgba(255,255,255,.35);border-radius:5px;font-size:10px;font-weight:bold}
.main{margin-left:245px;min-height:100vh}
.topbar{min-height:75px;background:#fff;border-bottom:1px solid var(--borde);display:flex;justify-content:space-between;align-items:center;padding:12px 24px;gap:18px}
.topbar-brand{display:flex;align-items:center;gap:10px}.topbar-brand img{width:38px;height:38px;object-fit:contain;border:1px solid var(--borde);border-radius:8px;padding:3px}
.topbar-brand strong{color:var(--azul);font-size:14px;display:block}.topbar-brand small{color:var(--muted);font-size:11px;display:block;margin-top:3px}
.topbar-actions{display:flex;align-items:center;gap:9px;margin-left:auto}
.avatar-small{width:42px;height:42px;border-radius:50%;object-fit:cover;border:2px solid #dce6ee;background:#e8f1f7}
.role-label{background:#173f69;color:#fff;border-radius:7px;padding:10px 18px;font-size:12px;font-weight:bold}
.logout-btn{background:#c94040;color:#fff;text-decoration:none;border-radius:7px;padding:10px 17px;font-size:12px;font-weight:bold}
.content{padding:30px 34px 40px;max-width:1150px;margin:auto}
.eyebrow{color:#56748b;font-size:10px;letter-spacing:1.5px;font-weight:bold;margin-bottom:8px}
h1{font-size:25px;color:#263746;margin:0 0 7px}.subtitle{color:var(--muted);font-size:13px;margin:0 0 22px}
.grid{display:grid;grid-template-columns:minmax(270px,.8fr) minmax(350px,1.5fr);gap:18px}
.panel{background:#fff;border:1px solid var(--borde);border-radius:13px;padding:23px;box-shadow:0 3px 12px rgba(20,45,65,.025)}
.panel h2{font-size:16px;color:var(--azul);margin:0 0 18px}
.photo-area{text-align:center}
.avatar-large{width:142px;height:142px;border-radius:50%;object-fit:cover;background:#e8f1f7;border:4px solid #edf2f6;margin:6px auto 15px;display:grid;place-items:center;color:var(--azul);font-size:48px;font-weight:bold}
.photo-name{font-size:16px;font-weight:bold;color:var(--texto)}.photo-code{font-size:12px;color:var(--muted);margin-top:5px}
.file-input{display:block;width:100%;margin:22px 0 12px;font-size:12px;color:#536477}
.hint{font-size:11px;color:var(--muted);line-height:1.6;margin:12px 0 0}
.btn{border:0;border-radius:7px;padding:11px 16px;background:#244e70;color:#fff;font-weight:bold;font-size:12px;cursor:pointer;text-decoration:none;display:inline-block}
.btn:hover{background:#173852}.btn-danger{background:#c94040}.btn-danger:hover{background:#ad3030}
.btn-secondary{background:#edf2f7;color:#34495e}.btn-secondary:hover{background:#dfe7ef}
.actions{display:flex;gap:9px;justify-content:center;flex-wrap:wrap}
.profile-row{padding:14px 0;border-bottom:1px solid #eef2f5}.profile-row:last-child{border-bottom:0}
.profile-row span{display:block;color:var(--muted);font-size:12px;margin-bottom:6px}.profile-row strong{font-size:14px;color:var(--texto)}
.alert{padding:12px 14px;border-radius:8px;font-size:13px;margin-bottom:16px}
.success{background:#e8f6ed;color:#237a45}.error{background:#fdecec;color:#b33a3a}
@media(max-width:850px){.grid{grid-template-columns:1fr}}
@media(max-width:700px){.sidebar{position:static;width:100%;min-height:auto;padding:14px}.brand{padding-bottom:13px}.menu-label{display:none}.nav{display:flex;overflow-x:auto;gap:5px;padding-top:10px}.nav a{white-space:nowrap;padding:10px;margin:0}.main{margin-left:0}.topbar{padding:13px 15px;flex-wrap:wrap}.content{padding:20px 15px}.role-label,.logout-btn{padding:9px 12px}.panel{padding:17px}}
</style>
</head>
<body>
<aside class="sidebar">
    <div class="brand"><img src="../assets/img/LOGO_DE_COLEGIO.png" alt="Logo del colegio"><div><strong>Colegio Alpamayo</strong><small>Ate, Lima · 2026</small></div></div>
    <div class="menu-label">Menú principal</div>
    <nav class="nav">
        <a href="index.php"></span>Inicio</a>
        <a href="asistencia.php"></span>Mi asistencia</a>
        <a class="active" href="perfil.php"></span>Mi perfil</a>
    </nav>
</aside>
<main class="main">
<header class="topbar">
    <div class="topbar-brand"><img src="../assets/img/LOGO_DE_COLEGIO.png" alt="Logo Colegio Alpamayo"><div><strong>Colegio Alpamayo</strong><small>Ate, Lima · 2026</small></div></div>
    <div class="topbar-actions">
        <?php if (!empty($alumno['foto_perfil'])): ?>
            <img class="avatar-small" src="<?= h($uploadUrl . rawurlencode($alumno['foto_perfil'])) ?>" alt="Foto de perfil">
        <?php else: ?>
            <div class="avatar-small" style="display:grid;place-items:center;font-weight:bold;color:#173852"><?= h($inicial) ?></div>
        <?php endif; ?>
        <span class="role-label">Alumno</span>
        <a class="logout-btn" href="../logout.php">Cerrar sesión</a>
    </div>
</header>

<section class="content">
    <h1>Mi perfil</h1>

    <?php if ($mensaje): ?><div class="alert success"><?= h($mensaje) ?></div><?php endif; ?>
    <?php foreach ($errores as $error): ?><div class="alert error"><?= h($error) ?></div><?php endforeach; ?>

    <div class="grid">
        <section class="panel photo-area">
            <h2>Foto de perfil</h2>
            <?php if (!empty($alumno['foto_perfil'])): ?>
                <img class="avatar-large" id="preview" src="<?= h($uploadUrl . rawurlencode($alumno['foto_perfil'])) ?>" alt="Foto del estudiante">
            <?php else: ?>
                <div class="avatar-large" id="preview"><?= h($inicial) ?></div>
            <?php endif; ?>
            <div class="photo-name"><?= h($nombreCompleto) ?></div>
            <div class="photo-code">Código: <?= h($alumno['codigo'] ?: 'No registrado') ?></div>

            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_perfil']) ?>">
                <input type="hidden" name="accion" value="subir">
                <input class="file-input" type="file" name="foto" id="foto" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" required>
                <div class="actions"><button class="btn" type="submit">Guardar foto</button></div>
            </form>
            <p class="hint">Formatos permitidos: JPG, PNG o WEBP. Tamaño máximo: 3 MB.</p>
            <?php if (!empty($alumno['foto_perfil'])): ?>
                <form method="POST" onsubmit="return confirm('¿Deseas eliminar tu foto de perfil?');" style="margin-top:12px">
                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_perfil']) ?>">
                    <input type="hidden" name="accion" value="eliminar">
                    <button class="btn btn-danger" type="submit">Eliminar foto</button>
                </form>
            <?php endif; ?>
        </section>

        <section class="panel">
            <h2>Información personal</h2>
            <div class="profile-row"><span>Nombres</span><strong><?= h($alumno['nombres']) ?></strong></div>
            <div class="profile-row"><span>Apellidos</span><strong><?= h($alumno['apellidos']) ?></strong></div>
            <div class="profile-row"><span>Código de estudiante</span><strong><?= h($alumno['codigo'] ?: 'No registrado') ?></strong></div>
            <div class="profile-row"><span>Nivel educativo</span><strong><?= h($alumno['nivel'] ?: 'No registrado') ?></strong></div>
            <div class="profile-row"><span>Grado y sección</span><strong><?= h(trim(($alumno['grado'] ? $alumno['grado'] . '°' : '') . ($alumno['seccion'] ? ' "' . $alumno['seccion'] . '"' : '')) ?: 'No asignado') ?></strong></div>
            <p class="hint">Los datos académicos son administrados por el colegio. Si encuentras algún error, comunícate con administración.</p>
        </section>
    </div>
</section>
</main>
<script>
const inputFoto = document.getElementById('foto');
if (inputFoto) {
    inputFoto.addEventListener('change', function () {
        const archivo = this.files && this.files[0];
        if (!archivo) return;
        const permitido = ['image/jpeg', 'image/png', 'image/webp'];
        if (!permitido.includes(archivo.type)) {
            alert('Selecciona una imagen JPG, PNG o WEBP.');
            this.value = '';
            return;
        }
        if (archivo.size > 3 * 1024 * 1024) {
            alert('La imagen no debe superar los 3 MB.');
            this.value = '';
            return;
        }
        const url = URL.createObjectURL(archivo);
        const actual = document.getElementById('preview');
        if (actual.tagName === 'IMG') {
            actual.src = url;
        } else {
            const img = document.createElement('img');
            img.id = 'preview';
            img.className = actual.className;
            img.alt = 'Vista previa de la foto';
            img.src = url;
            actual.replaceWith(img);
        }
    });
}
</script>
</body>
</html>
