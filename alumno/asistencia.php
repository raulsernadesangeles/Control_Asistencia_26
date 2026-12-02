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

function h($valor): string {
    return htmlspecialchars((string)($valor ?? ''), ENT_QUOTES, 'UTF-8');
}

function fechaBonita($fecha): string {
    if (!$fecha) return '—';
    $timestamp = strtotime($fecha);
    return $timestamp ? date('d/m/Y', $timestamp) : h($fecha);
}

function estadoBonito($estado): string {
    $nombres = [
        'asistio' => 'Asistió',
        'falta' => 'Falta',
        'tardanza' => 'Tardanza',
        'justificado' => 'Justificado'
    ];
    return $nombres[$estado] ?? 'Sin clasificación';
}

/* =====================================================
   IDENTIFICAR AL ALUMNO DE LA SESIÓN
   No se recibe el ID del alumno desde la URL.
===================================================== */
$usuarioId = (int)$_SESSION['usuario_id'];

$stmtAlumno = $conexion->prepare("
    SELECT e.id, e.codigo, e.nombres, e.apellidos,
           a.nivel, a.grado, a.seccion
    FROM estudiantes e
    LEFT JOIN aulas a ON a.id = e.aula_id
    WHERE e.usuario_id = ?
    LIMIT 1
");
$stmtAlumno->execute([$usuarioId]);
$alumno = $stmtAlumno->fetch(PDO::FETCH_ASSOC);

if (!$alumno) {
    http_response_code(404);
    exit('No se encontró un perfil de estudiante asociado a esta cuenta.');
}

$alumnoId = (int)$alumno['id'];
$hoy = date('Y-m-d');
$primerDiaMes = date('Y-m-01');

/* =====================================================
   FILTROS DE CONSULTA
===================================================== */
$desde = $_GET['desde'] ?? $primerDiaMes;
$hasta = $_GET['hasta'] ?? $hoy;
$estadoFiltro = $_GET['estado'] ?? '';

$desdeValido = DateTime::createFromFormat('!Y-m-d', $desde);
$hastaValido = DateTime::createFromFormat('!Y-m-d', $hasta);

if (!$desdeValido || $desdeValido->format('Y-m-d') !== $desde || $desde > $hoy) {
    $desde = $primerDiaMes;
}
if (!$hastaValido || $hastaValido->format('Y-m-d') !== $hasta || $hasta > $hoy) {
    $hasta = $hoy;
}
if ($desde > $hasta) {
    [$desde, $hasta] = [$hasta, $desde];
}

$estadosPermitidos = ['asistio', 'falta', 'tardanza', 'justificado'];
if ($estadoFiltro !== '' && !in_array($estadoFiltro, $estadosPermitidos, true)) {
    $estadoFiltro = '';
}

/* =====================================================
   RESUMEN REAL: SOLO CUENTA REGISTROS EXISTENTES
   Los estados válidos son los que guarda el docente:
   asistio, falta, tardanza, justificado.
===================================================== */
$stmtResumen = $conexion->prepare("
    SELECT
        COUNT(*) AS total,
        COALESCE(SUM(estado = 'asistio'), 0) AS asistencias,
        COALESCE(SUM(estado = 'falta'), 0) AS faltas,
        COALESCE(SUM(estado = 'tardanza'), 0) AS tardanzas,
        COALESCE(SUM(estado = 'justificado'), 0) AS justificadas
    FROM asistencias
    WHERE estudiante_id = ?
      AND fecha BETWEEN ? AND ?
");
$stmtResumen->execute([$alumnoId, $desde, $hasta]);
$resumen = $stmtResumen->fetch(PDO::FETCH_ASSOC) ?: [
    'total' => 0,
    'asistencias' => 0,
    'faltas' => 0,
    'tardanzas' => 0,
    'justificadas' => 0
];

$total = (int)$resumen['total'];
$asistencias = (int)$resumen['asistencias'];
$faltas = (int)$resumen['faltas'];
$tardanzas = (int)$resumen['tardanzas'];
$justificadas = (int)$resumen['justificadas'];

/* Se considera asistencia efectiva cuando el docente marcó asistió o tardanza. */
$porcentajeAsistencia = $total > 0
    ? round((($asistencias + $tardanzas) / $total) * 100, 1)
    : 0;

/* =====================================================
   DETALLE REAL: SE APLICA EL FILTRO DE ESTADO SOLO A LA
   TABLA. Los contadores de arriba mantienen el total
   completo del periodo.
===================================================== */
$sqlRegistros = "
    SELECT fecha, hora, estado, observacion
    FROM asistencias
    WHERE estudiante_id = ?
      AND fecha BETWEEN ? AND ?
";
$paramsRegistros = [$alumnoId, $desde, $hasta];

if ($estadoFiltro !== '') {
    $sqlRegistros .= " AND estado = ?";
    $paramsRegistros[] = $estadoFiltro;
}
$sqlRegistros .= " ORDER BY fecha DESC, hora DESC";

$stmtRegistros = $conexion->prepare($sqlRegistros);
$stmtRegistros->execute($paramsRegistros);
$registros = $stmtRegistros->fetchAll(PDO::FETCH_ASSOC);

$nombreCompleto = trim($alumno['nombres'] . ' ' . $alumno['apellidos']);
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Mi asistencia | Colegio Alpamayo</title>
<style>
:root{--azul:#173852;--fondo:#f3f6fa;--texto:#263746;--muted:#718096;--borde:#e5ebf1}
*{box-sizing:border-box}
body{margin:0;font-family:Arial,Helvetica,sans-serif;background:var(--fondo);color:var(--texto)}
.sidebar{width:245px;min-height:100vh;position:fixed;inset:0 auto 0 0;background:var(--azul);color:#fff;padding:24px 16px}
.brand{display:flex;align-items:center;gap:11px;padding:0 8px 25px;border-bottom:1px solid rgba(255,255,255,.16)}
.brand img{width:48px;height:48px;object-fit:contain;background:#fff;border-radius:10px;padding:4px}
.brand strong{display:block;font-size:14px;line-height:1.35}
.brand small{display:block;color:#c7d7e3;margin-top:3px}
.menu-label{margin:27px 10px 10px;color:#a9bfce;font-size:11px;font-weight:bold;letter-spacing:1px;text-transform:uppercase}
.nav a{display:flex;align-items:center;gap:12px;color:#e6eef4;text-decoration:none;padding:13px 12px;margin:5px 0;border-radius:9px;font-size:14px;transition:.2s}
.nav a:hover,.nav a.active{background:rgba(255,255,255,.14);color:#fff}
.nav .ico{width:22px;height:22px;display:inline-grid;place-items:center;border:1px solid rgba(255,255,255,.35);border-radius:5px;font-size:10px;font-weight:bold}
.main{margin-left:245px;min-height:100vh}
.topbar{min-height:75px;background:#fff;border-bottom:1px solid var(--borde);display:flex;justify-content:space-between;align-items:center;padding:12px 24px;gap:18px}
.topbar-brand{display:flex;align-items:center;gap:10px}
.topbar-brand img{width:38px;height:38px;object-fit:contain;border:1px solid var(--borde);border-radius:8px;padding:3px}
.topbar-brand strong{color:var(--azul);font-size:14px;display:block}
.topbar-brand small{color:var(--muted);font-size:11px;display:block;margin-top:3px}
.topbar-actions{display:flex;align-items:center;gap:9px;margin-left:auto}
.role-label{background:#173f69;color:#fff;border-radius:7px;padding:10px 18px;font-size:12px;font-weight:bold}
.logout-btn{display:inline-block;background:#c94040;color:#fff;text-decoration:none;border-radius:7px;padding:10px 17px;font-size:12px;font-weight:bold}
.logout-btn:hover{background:#ad3030}
.content{padding:30px 34px 40px;max-width:1400px;margin:auto}
.page-heading{display:flex;justify-content:space-between;align-items:flex-end;gap:15px;margin-bottom:22px}
.eyebrow{color:#56748b;font-size:10px;letter-spacing:1.5px;font-weight:bold;margin-bottom:8px}
h1{font-size:25px;color:#263746;margin:0 0 7px}
.subtitle{color:var(--muted);font-size:13px;margin:0}
.date-chip{background:#fff;border:1px solid var(--borde);border-radius:9px;padding:12px 15px;font-size:12px;color:#536477;white-space:nowrap}
.panel{background:#fff;border:1px solid var(--borde);border-radius:12px;padding:21px;margin-bottom:18px;box-shadow:0 3px 12px rgba(20,45,65,.025)}
.panel h2{font-size:16px;color:var(--azul);margin:0 0 17px}
.filters{display:grid;grid-template-columns:1fr 1fr 1fr auto;gap:14px;align-items:end}
.field label{display:block;font-size:12px;font-weight:bold;margin-bottom:7px;color:#526273}
.field input,.field select{width:100%;padding:11px 12px;border:1px solid #dce3eb;border-radius:7px;font-size:13px;color:var(--texto);background:#fff}
.btn{border:0;border-radius:7px;padding:12px 18px;background:#244e70;color:#fff;font-weight:bold;font-size:12px;cursor:pointer;text-decoration:none;display:inline-block}
.btn:hover{background:#173852}
.btn-light{background:#edf2f7;color:#34495e}.btn-light:hover{background:#dfe7ef}
.cards{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:13px;margin-bottom:18px}
.stat{background:#fff;border:1px solid var(--borde);border-radius:11px;padding:17px}
.stat-label{font-size:12px;color:var(--muted);display:block;margin-bottom:12px}
.stat-number{font-size:27px;font-weight:bold;color:var(--azul)}
.stat-note{font-size:11px;color:#8996a4;margin-top:5px}
.stat.green .stat-number{color:#238451}.stat.red .stat-number{color:#c44747}.stat.orange .stat-number{color:#b97920}.stat.blue .stat-number{color:#376ca8}
.progress-wrap{margin-top:15px;background:#edf1f5;height:8px;border-radius:20px;overflow:hidden}
.progress{height:100%;background:#347bb8;border-radius:20px}
.summary-line{display:flex;justify-content:space-between;gap:12px;font-size:12px;color:var(--muted);margin-top:10px}
.table-wrap{overflow-x:auto}
table{width:100%;border-collapse:collapse;min-width:650px}
th{text-align:left;background:#f7f9fb;color:#718096;font-size:11px;text-transform:uppercase;letter-spacing:.4px;padding:12px 10px;border-bottom:1px solid var(--borde)}
td{padding:13px 10px;border-bottom:1px solid #eef2f5;font-size:12px;vertical-align:middle}
tbody tr:last-child td{border-bottom:0}
.badge{display:inline-block;border-radius:20px;padding:6px 10px;font-size:11px;font-weight:bold}
.asistio{background:#e7f6ed;color:#237a45}.falta{background:#fdecec;color:#b33a3a}.tardanza{background:#fff4df;color:#9a650c}.justificado{background:#eaf1ff;color:#355fa8}
.empty{text-align:center;padding:34px 12px;color:var(--muted);font-size:13px}
.table-footer{display:flex;justify-content:space-between;gap:12px;align-items:center;margin-top:15px;color:var(--muted);font-size:12px}
@media(max-width:1100px){.cards{grid-template-columns:repeat(3,minmax(0,1fr))}.filters{grid-template-columns:1fr 1fr}}
@media(max-width:700px){
.sidebar{position:static;width:100%;min-height:auto;padding:14px}.brand{padding-bottom:13px}.menu-label{display:none}
.nav{display:flex;overflow-x:auto;gap:5px;padding-top:10px}.nav a{white-space:nowrap;padding:10px;margin:0}
.main{margin-left:0}.topbar{padding:13px 15px;flex-wrap:wrap}.content{padding:20px 15px}
.page-heading{align-items:flex-start;flex-direction:column}h1{font-size:21px}
.cards{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.filters{grid-template-columns:1fr}
.panel{padding:15px}.role-label,.logout-btn{padding:9px 12px}
}
</style>
</head>
<body>
<aside class="sidebar">
    <div class="brand">
        <img src="../assets/img/LOGO_DE_COLEGIO.png" alt="Logo Colegio Alpamayo">
        <div><strong>Colegio Alpamayo</strong><small>Ate, Lima · 2026</small></div>
    </div>
    <div class="menu-label">Menú principal</div>
    <nav class="nav">
        <a href="index.php"></span>Inicio</a>
        <a class="active" href="asistencia.php"></span>Mi asistencia</a>
        <a href="perfil.php"></span>Mi perfil</a>
    </nav>
</aside>

<main class="main">
<header class="topbar">
    <div class="topbar-brand">
        <img src="../assets/img/LOGO_DE_COLEGIO.png" alt="Logo Colegio Alpamayo">
        <div><strong>Colegio Alpamayo</strong><small>Ate, Lima · 2026</small></div>
    </div>
    <div class="topbar-actions">
        <span class="role-label">Alumno</span>
        <a class="logout-btn" href="../logout.php">Cerrar sesión</a>
    </div>
</header>

<section class="content">
    <div class="page-heading">
        <div>
            <h1>Mi asistencia</h1>
        </div>
        <div class="date-chip">Fecha actual: <?= date('d/m/Y') ?></div>
    </div>

    <section class="panel">
        <h2>Filtrar mis asistencias</h2>
        <form method="GET" class="filters">
            <div class="field">
                <label for="desde">Desde</label>
                <input type="date" id="desde" name="desde" value="<?= h($desde) ?>" max="<?= h($hoy) ?>" required>
            </div>
            <div class="field">
                <label for="hasta">Hasta</label>
                <input type="date" id="hasta" name="hasta" value="<?= h($hasta) ?>" max="<?= h($hoy) ?>" required>
            </div>
            <div class="field">
                <label for="estado">Ver estado</label>
                <select id="estado" name="estado">
                    <option value="">Todos los estados</option>
                    <option value="asistio" <?= $estadoFiltro === 'asistio' ? 'selected' : '' ?>>Asistió</option>
                    <option value="falta" <?= $estadoFiltro === 'falta' ? 'selected' : '' ?>>Falta</option>
                    <option value="tardanza" <?= $estadoFiltro === 'tardanza' ? 'selected' : '' ?>>Tardanza</option>
                    <option value="justificado" <?= $estadoFiltro === 'justificado' ? 'selected' : '' ?>>Justificado</option>
                </select>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <button class="btn" type="submit">Consultar</button>
                <a class="btn btn-light" href="asistencia.php">Limpiar</a>
            </div>
        </form>
    </section>

    <h2 style="font-size:16px;color:#173852;margin:22px 0 13px">Resumen del periodo</h2>
    <div class="cards">
        <article class="stat green">
            <span class="stat-label">Asistencias</span>
            <div class="stat-number"><?= $asistencias ?></div>
            <div class="stat-note">Marcadas por el docente</div>
        </article>
        <article class="stat red">
            <span class="stat-label">Faltas</span>
            <div class="stat-number"><?= $faltas ?></div>
            <div class="stat-note">Marcadas por el docente</div>
        </article>
        <article class="stat orange">
            <span class="stat-label">Tardanzas</span>
            <div class="stat-number"><?= $tardanzas ?></div>
            <div class="stat-note">Marcadas por el docente</div>
        </article>
        <article class="stat blue">
            <span class="stat-label">Días justificados</span>
            <div class="stat-number"><?= $justificadas ?></div>
            <div class="stat-note">Marcados por el docente</div>
        </article>
        <article class="stat">
            <span class="stat-label">Total de registros</span>
            <div class="stat-number"><?= $total ?></div>
            <div class="stat-note">Guardados en el periodo</div>
        </article>
    </div>

    <section class="panel">
        <h2>Porcentaje de asistencia registrada</h2>
        <div style="display:flex;justify-content:space-between;align-items:center;gap:12px">
            <strong style="font-size:28px;color:#173852"><?= number_format($porcentajeAsistencia, 1) ?>%</strong>
            <span style="font-size:12px;color:#718096">Asistencias y tardanzas sobre los registros existentes.</span>
        </div>
        <div class="progress-wrap">
            <div class="progress" style="width:<?= min(100, max(0, $porcentajeAsistencia)) ?>%"></div>
        </div>
        <div class="summary-line">
            <span>Periodo: <?= h(fechaBonita($desde)) ?> al <?= h(fechaBonita($hasta)) ?></span>
            <span><?= $asistencias + $tardanzas ?> de <?= $total ?> registros</span>
        </div>
    </section>

    <section class="panel">
        <h2>Detalle de asistencia registrado por el docente</h2>
        <?php if (!$registros): ?>
            <div class="empty">No hay registros guardados para los filtros seleccionados. Aquí solo aparecen asistencias que el docente haya registrado.</div>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>N.º</th><th>Fecha</th><th>Hora</th><th>Estado registrado</th><th>Observación del docente</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($registros as $i => $registro): ?>
                        <tr>
                            <td><?= $i + 1 ?></td>
                            <td><?= h(fechaBonita($registro['fecha'])) ?></td>
                            <td><?= h($registro['hora'] ?: '—') ?></td>
                            <td><span class="badge <?= h($registro['estado']) ?>"><?= h(estadoBonito($registro['estado'])) ?></span></td>
                            <td><?= h($registro['observacion'] ?: '—') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="table-footer">
                <span><?= count($registros) ?> registro(s) encontrados con los filtros.</span>
                <span>Ordenados del más reciente al más antiguo.</span>
            </div>
        <?php endif; ?>
    </section>
</section>
</main>

<script>
/*
 * Cada 20 segundos se vuelve a consultar esta misma URL.
 * PHP ejecuta nuevamente las consultas SELECT contra MySQL.
 * Los filtros de fecha y estado se conservan en la URL.
 */
window.setInterval(function () {
    if (document.visibilityState === 'visible') {
        window.location.reload();
    }
}, 20000);
</script>
</body>
</html>
