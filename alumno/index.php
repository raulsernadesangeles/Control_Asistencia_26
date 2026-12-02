<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['usuario_id']) || ($_SESSION['rol'] ?? '') !== 'alumno') {
    header('Location: ../login.php');
    exit;
}

date_default_timezone_set('America/Lima');
require_once __DIR__ . '/../config/database.php';

$usuarioId = (int) $_SESSION['usuario_id'];

$stmtAlumno = $conexion->prepare("
    SELECT
        e.id,
        e.codigo,
        e.nombres,
        e.apellidos,
        e.foto_perfil,
        e.estado,
        e.aula_id,
        a.nivel,
        a.grado,
        a.seccion
    FROM estudiantes e
    LEFT JOIN aulas a ON a.id = e.aula_id
    WHERE e.usuario_id = ?
    LIMIT 1
");
$stmtAlumno->execute([$usuarioId]);
$alumno = $stmtAlumno->fetch();

if (!$alumno) {
    http_response_code(404);
    exit('No se encontró un perfil de estudiante asociado a esta cuenta.');
}

$alumnoId = (int) $alumno['id'];

$stmtResumen = $conexion->prepare("
    SELECT
        COUNT(*) AS total,
        COALESCE(SUM(estado = 'asistio'), 0) AS asistencias,
        COALESCE(SUM(estado = 'falta'), 0) AS faltas,
        COALESCE(SUM(estado = 'tardanza'), 0) AS tardanzas,
        COALESCE(SUM(estado = 'justificado'), 0) AS justificadas
    FROM asistencias
    WHERE estudiante_id = ?
");
$stmtResumen->execute([$alumnoId]);
$resumen = $stmtResumen->fetch() ?: [
    'total' => 0,
    'asistencias' => 0,
    'faltas' => 0,
    'tardanzas' => 0,
    'justificadas' => 0
];

$stmtHistorial = $conexion->prepare("
    SELECT fecha, hora, estado, observacion
    FROM asistencias
    WHERE estudiante_id = ?
    ORDER BY fecha DESC, hora DESC
    LIMIT 8
");
$stmtHistorial->execute([$alumnoId]);
$historial = $stmtHistorial->fetchAll();

function h($valor): string {
    return htmlspecialchars((string)($valor ?? ''), ENT_QUOTES, 'UTF-8');
}

function fechaBonita($fecha): string {
    if (!$fecha) return '—';
    $timestamp = strtotime($fecha);
    return $timestamp ? date('d/m/Y', $timestamp) : h($fecha);
}

function estadoBonito($estado): string {
    $estados = [
        'asistio' => 'Asistió',
        'falta' => 'Falta',
        'tardanza' => 'Tardanza',
        'justificado' => 'Justificado'
    ];
    return $estados[$estado] ?? ucfirst((string)$estado);
}

$nombreCompleto = trim(($alumno['nombres'] ?? '') . ' ' . ($alumno['apellidos'] ?? ''));
$aulaTexto = trim(
    ($alumno['nivel'] ? $alumno['nivel'] . ' · ' : '') .
    ($alumno['grado'] ? $alumno['grado'] . '°' : '') .
    ($alumno['seccion'] ? ' "' . $alumno['seccion'] . '"' : '')
);
if ($aulaTexto === '') $aulaTexto = 'Aula no asignada';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Panel del alumno | Colegio</title>
    <style>
        :root {
            --azul: #173852;
            --azul-claro: #245575;
            --fondo: #f3f6fa;
            --texto: #263746;
            --muted: #718096;
            --borde: #e5ebf1;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: Arial, Helvetica, sans-serif;
            background: var(--fondo);
            color: var(--texto);
        }
        .sidebar {
            width: 245px;
            min-height: 100vh;
            position: fixed;
            inset: 0 auto 0 0;
            background: var(--azul);
            color: #fff;
            padding: 24px 16px;
        }
        .brand {
            display: flex;
            align-items: center;
            gap: 11px;
            padding: 0 8px 25px;
            border-bottom: 1px solid rgba(255,255,255,.16);
        }
        .brand img {
            width: 48px;
            height: 48px;
            object-fit: contain;
            background: #fff;
            border-radius: 10px;
            padding: 4px;
        }
        .brand strong { display: block; font-size: 14px; line-height: 1.35; }
        .brand small { display: block; color: #c7d7e3; margin-top: 3px; }
        .menu-label {
            margin: 27px 10px 10px;
            color: #a9bfce;
            font-size: 11px;
            font-weight: bold;
            letter-spacing: 1px;
            text-transform: uppercase;
        }
        .nav a {
            display: flex;
            align-items: center;
            gap: 12px;
            color: #e6eef4;
            text-decoration: none;
            padding: 13px 12px;
            margin: 5px 0;
            border-radius: 9px;
            font-size: 14px;
            transition: .2s;
        }
        .nav a:hover, .nav a.active {
            background: rgba(255,255,255,.14);
            color: #fff;
        }
        .nav .ico {
            width: 22px;
            height: 22px;
            display: inline-grid;
            place-items: center;
            border: 1px solid rgba(255,255,255,.35);
            border-radius: 5px;
            font-size: 10px;
            font-weight: bold;
        }
        .topbar {
            min-height: 75px;
            background: #fff;
            border-bottom: 1px solid var(--borde);
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 12px 24px;
            gap: 18px;
        }
        .topbar-brand { display: flex; align-items: center; gap: 10px; }
        .topbar-brand img {
            width: 38px; height: 38px; object-fit: contain;
            border: 1px solid var(--borde); border-radius: 8px; padding: 3px;
        }
        .topbar-brand strong { color: var(--azul); font-size: 14px; display: block; }
        .topbar-brand small { color: var(--muted); font-size: 11px; display: block; margin-top: 3px; }
        .topbar-actions { display: flex; align-items: center; gap: 9px; margin-left: auto; }
        .student-avatar-top {
            width: 42px; height: 42px; border-radius: 50%; object-fit: cover;
            border: 2px solid #dce6ee; background: #edf3f7;
        }
        .student-avatar-fallback {
            width: 42px; height: 42px; border-radius: 50%; display: grid;
            place-items: center; background: #e8f1f7; color: var(--azul);
            font-weight: bold; font-size: 17px; border: 2px solid #dce6ee;
        }
        .role-label {
            background: #173f69; color: #fff; border-radius: 7px;
            padding: 10px 18px; font-size: 12px; font-weight: bold;
        }
        .logout-btn {
            display: inline-block; background: #c94040; color: #fff;
            text-decoration: none; border-radius: 7px; padding: 10px 17px;
            font-size: 12px; font-weight: bold; transition: .2s;
        }
        .logout-btn:hover { background: #ad3030; }
        .main {
    margin-left: 245px;
    min-height: 100vh;
}
        .content { padding: 30px 34px 40px; max-width: 1400px; margin: auto; }
        .welcome {
            background: linear-gradient(115deg, #173852, #2b6688);
            color: white;
            border-radius: 16px;
            padding: 27px 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            box-shadow: 0 8px 22px rgba(23,56,82,.12);
        }
        .welcome h1 { margin: 0 0 8px; font-size: 25px; }
        .welcome p { margin: 0; color: #d9e8f1; font-size: 14px; }
        .welcome .date {
            white-space: nowrap;
            background: rgba(255,255,255,.13);
            padding: 11px 15px;
            border-radius: 10px;
            font-size: 13px;
        }
        .section-title {
            margin: 28px 0 15px;
            font-size: 17px;
            color: var(--azul);
        }
        .cards {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 16px;
        }
        .stat {
            background: #fff;
            border: 1px solid var(--borde);
            border-radius: 13px;
            padding: 19px;
            box-shadow: 0 3px 12px rgba(20,45,65,.035);
        }
        .stat-top { display: flex; justify-content: space-between; align-items: center; }
        .stat-label { color: var(--muted); font-size: 13px; }
        .stat-number { font-size: 29px; font-weight: bold; margin-top: 13px; color: var(--azul); }
        .stat-note { color: #8a98a6; font-size: 12px; margin-top: 4px; }
        .lower-grid {
            display: grid;
            grid-template-columns: minmax(0, 1.6fr) minmax(250px, .9fr);
            gap: 17px;
            margin-top: 20px;
        }
        .panel {
            background: #fff;
            border: 1px solid var(--borde);
            border-radius: 13px;
            padding: 20px;
            min-width: 0;
        }
        .panel h2 { font-size: 16px; margin: 0 0 17px; color: var(--azul); }
        table { width: 100%; border-collapse: collapse; }
        th {
            text-align: left; font-size: 11px; color: #81909d;
            text-transform: uppercase; letter-spacing: .4px;
            padding: 11px 9px; border-bottom: 1px solid var(--borde);
        }
        td { padding: 13px 9px; border-bottom: 1px solid #eef2f5; font-size: 13px; }
        tr:last-child td { border-bottom: 0; }
        .pill {
            display: inline-block; padding: 6px 9px; border-radius: 20px;
            font-size: 11px; font-weight: bold; white-space: nowrap;
        }
        .asistio { background: #e7f6ed; color: #237a45; }
        .falta { background: #fdecec; color: #b33a3a; }
        .tardanza { background: #fff4df; color: #9a650c; }
        .justificado { background: #eaf1ff; color: #355fa8; }
        .empty { color: var(--muted); text-align: center; padding: 25px 10px; font-size: 13px; }
        .profile-row { padding: 13px 0; border-bottom: 1px solid #eef2f5; }
        .profile-row:last-child { border-bottom: 0; }
        .profile-row span { display: block; color: var(--muted); font-size: 12px; margin-bottom: 5px; }
        .profile-row strong { font-size: 14px; color: var(--texto); }
        .profile-avatar {
            width: 54px; height: 54px; display: grid; place-items: center;
            border-radius: 50%; background: #e8f1f7; color: var(--azul);
            font-size: 21px; font-weight: bold; margin-bottom: 12px;
        }
        @media (max-width: 1050px) {
            .cards { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .lower-grid { grid-template-columns: 1fr; }
        }
        @media (max-width: 700px) {
            .sidebar { position: static; width: 100%; min-height: auto; padding: 14px; }
            .brand { padding-bottom: 13px; }
            .menu-label { display: none; }
            .nav { display: flex; overflow-x: auto; gap: 5px; padding-top: 10px; }
            .nav a { white-space: nowrap; padding: 10px; margin: 0; }
            .main { margin-left: 0; }
            .topbar { height: auto; padding: 13px 15px; gap: 10px; flex-wrap: wrap; }
            .topbar-actions { flex-wrap: wrap; }
                .role-label, .logout-btn { padding: 9px 12px; }
            .content { padding: 20px 15px; }
            .welcome { align-items: flex-start; flex-direction: column; padding: 22px; }
            .welcome h1 { font-size: 21px; }
            .cards { gap: 10px; }
            .stat { padding: 14px; }
            .stat-number { font-size: 25px; }
            .panel { padding: 15px; overflow-x: auto; }
            table { min-width: 500px; }
        }
    </style>
</head>
<body>
<aside class="sidebar">
    <div class="brand">
        <img src="../assets/img/LOGO_DE_COLEGIO.png" alt="Logo del colegio">
        <div>
            <strong>Colegio Alpamayo</strong>
            <small>Ate, Lima · 2026</small>
        </div>
    </div>

    <div class="menu-label">Menú principal</div>
    <nav class="nav">
        <a class="active" href="index.php"></span>Inicio</a>
        <a href="asistencia.php"></span>Mi asistencia</a>
        <a href="perfil.php"></span>Mi perfil</a>
    </nav>

    <div class="sidebar-bottom">
    </div>
</aside>

<main class="main">
    <header class="topbar">
        <div class="topbar-brand">
            <img src="../assets/img/LOGO_DE_COLEGIO.png" alt="Logo Colegio Alpamayo">
            <div>
                <strong>Colegio Alpamayo</strong>
                <small>Ate, Lima · 2026</small>
            </div>
        </div>
        <div class="topbar-actions">
            <?php if (!empty($alumno['foto_perfil'])): ?>
                <img class="student-avatar-top" src="../uploads/perfiles/<?= h($alumno['foto_perfil']) ?>" alt="Foto de perfil">
            <?php else: ?>
                <div class="student-avatar-fallback"><?= h(mb_strtoupper(mb_substr($alumno['nombres'] ?: 'A', 0, 1, 'UTF-8'), 'UTF-8')) ?></div>
            <?php endif; ?>
            <span class="role-label">Alumno</span>
            <a class="logout-btn" href="../logout.php">Cerrar sesión</a>
        </div>
    </header>

    <section class="content">
        <div class="welcome">
            <div>
                <h1>¡Bienvenido, <?= h($nombreCompleto) ?>!</h1>
                <p>Este es tu espacio personal. Aquí puedes revisar tu información y tu asistencia.</p>
            </div>
            <div class="date"><?= date('d/m/Y') ?></div>
        </div>

        <h2 class="section-title">Resumen de mi asistencia</h2>
        <div class="cards">
            <article class="stat">
                <div class="stat-top"><span class="stat-label">Asistencias</span></div>
                <div class="stat-number"><?= (int)$resumen['asistencias'] ?></div>
                <div class="stat-note">Días que asististe</div>
            </article>
            <article class="stat">
                <div class="stat-top"><span class="stat-label">Faltas</span></div>
                <div class="stat-number"><?= (int)$resumen['faltas'] ?></div>
                <div class="stat-note">Inasistencias registradas</div>
            </article>
            <article class="stat">
                <div class="stat-top"><span class="stat-label">Tardanzas</span></div>
                <div class="stat-number"><?= (int)$resumen['tardanzas'] ?></div>
                <div class="stat-note">Llegadas tarde registradas</div>
            </article>
            <article class="stat">
                <div class="stat-top"><span class="stat-label">Justificadas</span></div>
                <div class="stat-number"><?= (int)$resumen['justificadas'] ?></div>
                <div class="stat-note">Faltas justificadas</div>
            </article>
        </div>

        <div class="lower-grid">
            <section class="panel">
                <h2>Mis últimos registros</h2>
                <?php if (!$historial): ?>
                    <div class="empty">Todavía no tienes registros de asistencia.</div>
                <?php else: ?>
                    <table>
                        <thead>
                            <tr><th>Fecha</th><th>Hora</th><th>Estado</th><th>Observación</th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($historial as $registro): ?>
                            <tr>
                                <td><?= h(fechaBonita($registro['fecha'])) ?></td>
                                <td><?= h($registro['hora'] ?: '—') ?></td>
                                <td><span class="pill <?= h($registro['estado']) ?>"><?= h(estadoBonito($registro['estado'])) ?></span></td>
                                <td><?= h($registro['observacion'] ?: '—') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </section>

            <section class="panel">
                <h2>Mi información</h2>
                <p style="margin:-8px 0 14px;font-size:12px;color:#718096"><a href="perfil.php" style="color:#245575;text-decoration:none;font-weight:bold">Administrar mi perfil</a></p>
                <?php if (!empty($alumno['foto_perfil'])): ?>
                    <img class="profile-avatar" style="object-fit:cover" src="../uploads/perfiles/<?= h($alumno['foto_perfil']) ?>" alt="Foto de perfil">
                <?php else: ?>
                    <div class="profile-avatar"><?= h(mb_strtoupper(mb_substr($alumno['nombres'] ?: 'A', 0, 1, 'UTF-8'), 'UTF-8')) ?></div>
                <?php endif; ?>
                <div class="profile-row"><span>Nombre completo</span><strong><?= h($nombreCompleto) ?></strong></div>
                <div class="profile-row"><span>Código de estudiante</span><strong><?= h($alumno['codigo'] ?: 'No registrado') ?></strong></div>
                <div class="profile-row"><span>Grado y sección</span><strong><?= h($aulaTexto) ?></strong></div>
            </section>
        </div>
    </section>
</main>
<script>
    // Recarga los datos desde MySQL cada 20 segundos mientras la pestaña está visible.
    window.setInterval(function () {
        if (document.visibilityState === 'visible') {
            window.location.reload();
        }
    }, 20000);
</script>
</body>
</html>
