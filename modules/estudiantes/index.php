<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../../config/database.php';

// SOLO ADMINISTRADOR
if (empty($_SESSION['usuario_id'])) {
    header('Location: ../../login.php');
    exit;
}

if (($_SESSION['rol'] ?? '') !== 'administrador') {
    http_response_code(403);
    exit('Acceso denegado. Solo el administrador puede gestionar estudiantes.');
}

function e($valor): string {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function obtenerAulas(PDO $conexion): array {
    $stmt = $conexion->query("
        SELECT id, grado, seccion, nivel
        FROM aulas
        ORDER BY
            CASE
                WHEN nivel = 'primaria' THEN 1
                WHEN nivel = 'secundaria' THEN 2
                ELSE 3
            END,
            CAST(grado AS UNSIGNED) ASC,
            seccion ASC
    ");
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function obtenerEstudiantes(PDO $conexion, string $busqueda = '', string $nivel = '', int $aulaId = 0): array {
    $sql = "
        SELECT e.id, e.codigo, e.nombres, e.apellidos, e.aula_id, e.estado,
               e.usuario_id, a.grado, a.seccion, a.nivel
        FROM estudiantes e
        LEFT JOIN aulas a ON e.aula_id = a.id
        WHERE 1 = 1
    ";
    $params = [];

    if ($busqueda !== '') {
        $sql .= " AND (
            e.codigo LIKE ?
            OR e.nombres LIKE ?
            OR e.apellidos LIKE ?
            OR CONCAT(e.nombres, ' ', e.apellidos) LIKE ?
        )";
        $term = '%' . $busqueda . '%';
        $params = [$term, $term, $term, $term];
    }

    if ($nivel !== '') {
        $sql .= " AND a.nivel = ?";
        $params[] = $nivel;
    }

    if ($aulaId > 0) {
        $sql .= " AND e.aula_id = ?";
        $params[] = $aulaId;
    }

    $sql .= " ORDER BY e.estado DESC, e.apellidos ASC, e.nombres ASC";
    $stmt = $conexion->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function obtenerConteos(PDO $conexion): array {
    $datos = $conexion->query("
        SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN estado = 1 THEN 1 ELSE 0 END) AS activos,
            SUM(CASE WHEN estado = 0 THEN 1 ELSE 0 END) AS inactivos
        FROM estudiantes
    ")->fetch(PDO::FETCH_ASSOC);

    return [
        'totalGeneral' => (int)($datos['total'] ?? 0),
        'activos' => (int)($datos['activos'] ?? 0),
        'inactivos' => (int)($datos['inactivos'] ?? 0)
    ];
}

function renderFilas(array $estudiantes): string {
    ob_start();

    if ($estudiantes):
        foreach ($estudiantes as $estudiante):
            $nombreCompleto = $estudiante['nombres'] . ' ' . $estudiante['apellidos'];
            $activo = (int)$estudiante['estado'] === 1;
?>
<tr>
    <td><?= e($estudiante['codigo']) ?></td>
    <td><?= e($nombreCompleto) ?></td>
    <td><?= e(ucfirst($estudiante['nivel'] ?? 'Sin aula')) ?></td>
    <td><?= e($estudiante['grado'] ?? '-') ?></td>
    <td><?= e($estudiante['seccion'] ?? '-') ?></td>
    <td>
        <span class="estado <?= $activo ? 'activo' : 'inactivo' ?>">
            <?= $activo ? 'Activo' : 'Inactivo' ?>
        </span>
    </td>
    <td class="acciones-tabla">
        <button type="button" class="btn-accion btn-ver"
            data-ver='<?= e(json_encode([
                'codigo' => $estudiante['codigo'],
                'nombres' => $estudiante['nombres'],
                'apellidos' => $estudiante['apellidos'],
                'nivel' => ucfirst($estudiante['nivel'] ?? 'Sin aula'),
                'grado' => $estudiante['grado'] ?? '-',
                'seccion' => $estudiante['seccion'] ?? '-',
                'estado' => $activo ? 'Activo' : 'Inactivo'
            ], JSON_UNESCAPED_UNICODE)) ?>'>Ver ficha</button>

        <?php if ($activo): ?>
            <button type="button" class="btn-accion enlace-editar"
                data-editar='<?= e(json_encode([
                    'id' => (int)$estudiante['id'],
                    'codigo' => $estudiante['codigo'],
                    'nombres' => $estudiante['nombres'],
                    'apellidos' => $estudiante['apellidos'],
                    'aula_id' => (int)$estudiante['aula_id']
                ], JSON_UNESCAPED_UNICODE)) ?>'>Editar</button>

            <button type="button" class="btn-accion btn-eliminar"
                data-eliminar="<?= (int)$estudiante['id'] ?>"
                data-nombre="<?= e($nombreCompleto) ?>">Desactivar</button>
        <?php endif; ?>

        <button type="button" class="btn-accion btn-eliminar-permanente"
            data-eliminar-permanente="<?= (int)$estudiante['id'] ?>"
            data-nombre="<?= e($nombreCompleto) ?>">Eliminar</button>
    </td>
</tr>
<?php
        endforeach;
    else:
?>
<tr>
    <td colspan="7" class="sin-datos">No se encontraron estudiantes con esos filtros.</td>
</tr>
<?php
    endif;

    return (string)ob_get_clean();
}

function responderJson(array $datos, int $codigo = 200): void {
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}
// BÚSQUEDA INMEDIATA (AJAX)
if (isset($_GET['ajax']) && $_GET['ajax'] === 'buscar') {
    $busquedaAjax = trim($_GET['buscar'] ?? '');
    $nivelAjax = trim($_GET['nivel'] ?? '');
    $aulaAjax = (int)($_GET['aula_id'] ?? 0);

    $lista = obtenerEstudiantes(
        $conexion,
        $busquedaAjax,
        $nivelAjax,
        $aulaAjax
    );

    responderJson([
        'ok' => true,
        'total' => count($lista),
        'conteos' => obtenerConteos($conexion),
        'filas' => renderFilas($lista)
    ]);
}

// OPERACIONES AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax'] ?? '') === '1') {
    $accion = $_POST['accion'] ?? '';

    try {
        if ($accion === 'guardar') {
            $id = (int)($_POST['id'] ?? 0);
            $codigo = trim($_POST['codigo'] ?? '');
            $nombres = trim($_POST['nombres'] ?? '');
            $apellidos = trim($_POST['apellidos'] ?? '');
            $aulaId = (int)($_POST['aula_id'] ?? 0);

            if ($codigo === '' || $nombres === '' || $apellidos === '' || $aulaId <= 0) {
                throw new Exception('Completa todos los campos.');
            }

            $stmt = $conexion->prepare("SELECT id FROM aulas WHERE id = ?");
            $stmt->execute([$aulaId]);

            if (!$stmt->fetch()) {
                throw new Exception('El aula seleccionada no existe.');
            }

            if ($id <= 0) {
                throw new Exception('Desde este módulo solo se pueden editar estudiantes ya registrados. Los nuevos ingresos se realizan mediante Solicitudes.');
            }

            if ($id > 0) {
                $conexion->beginTransaction();

                try {
                    $stmt = $conexion->prepare("
                        UPDATE estudiantes
                        SET codigo = ?, nombres = ?, apellidos = ?, aula_id = ?
                        WHERE id = ? AND estado = 1
                    ");

                    $stmt->execute([
                        $codigo,
                        $nombres,
                        $apellidos,
                        $aulaId,
                        $id
                    ]);

                    $check = $conexion->prepare("
                        SELECT id
                        FROM estudiantes
                        WHERE id = ? AND estado = 1
                    ");
                    $check->execute([$id]);

                    if (!$check->fetch()) {
                        throw new Exception('El estudiante no existe o ya fue eliminado.');
                    }

                    $stmt = $conexion->prepare("
                        UPDATE usuarios u
                        INNER JOIN estudiantes e ON e.usuario_id = u.id
                        SET u.nombres = ?, u.apellidos = ?
                        WHERE e.id = ?
                    ");

                    $stmt->execute([$nombres, $apellidos, $id]);

                    $conexion->commit();
                    $mensaje = 'Estudiante actualizado correctamente.';

                } catch (Throwable $ex) {
                    if ($conexion->inTransaction()) {
                        $conexion->rollBack();
                    }
                    throw $ex;
                }
            }

        } elseif ($accion === 'eliminar') {
            $id = (int)($_POST['id'] ?? 0);

            if ($id <= 0) {
                throw new Exception('Estudiante no válido.');
            }

            $conexion->beginTransaction();

            try {
                $stmt = $conexion->prepare("
                    SELECT usuario_id, estado
                    FROM estudiantes
                    WHERE id = ?
                    FOR UPDATE
                ");

                $stmt->execute([$id]);
                $estudiante = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$estudiante || (int)$estudiante['estado'] !== 1) {
                    throw new Exception('El estudiante no existe o ya fue desactivado.');
                }

                // DESACTIVACIÓN: conserva las asistencias y el historial.
                $stmt = $conexion->prepare("
                    UPDATE estudiantes
                    SET estado = 0
                    WHERE id = ?
                ");
                $stmt->execute([$id]);

                if (!empty($estudiante['usuario_id'])) {
                    $stmt = $conexion->prepare("
                        UPDATE usuarios
                        SET estado = 0
                        WHERE id = ? AND rol = 'alumno'
                    ");
                    $stmt->execute([(int)$estudiante['usuario_id']]);
                }

                $conexion->commit();
                $mensaje = 'Estudiante desactivado correctamente. Su historial se conservó.';

            } catch (Throwable $ex) {
                if ($conexion->inTransaction()) {
                    $conexion->rollBack();
                }
                throw $ex;
            }

        } elseif ($accion === 'eliminar_permanente') {
            $id = (int)($_POST['id'] ?? 0);

            if ($id <= 0) {
                throw new Exception('Estudiante no válido.');
            }

            $conexion->beginTransaction();

            try {
                $stmt = $conexion->prepare("
                    SELECT id, usuario_id
                    FROM estudiantes
                    WHERE id = ?
                    FOR UPDATE
                ");

                $stmt->execute([$id]);
                $estudiante = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$estudiante) {
                    throw new Exception('El estudiante ya no existe.');
                }

                $usuarioId = (int)($estudiante['usuario_id'] ?? 0);

                // Eliminar asistencias vinculadas al estudiante.
                $stmt = $conexion->prepare("
                    DELETE FROM asistencias
                    WHERE estudiante_id = ?
                ");
                $stmt->execute([$id]);

                // Eliminar solicitudes de recuperación de su cuenta.
                if ($usuarioId > 0) {
                    $stmt = $conexion->prepare("
                        DELETE FROM password_resets
                        WHERE usuario_id = ?
                    ");
                    $stmt->execute([$usuarioId]);
                }

                // Eliminar ficha del estudiante.
                $stmt = $conexion->prepare("
                    DELETE FROM estudiantes
                    WHERE id = ?
                ");
                $stmt->execute([$id]);

                // Eliminar cuenta vinculada si corresponde a un alumno.
                if ($usuarioId > 0) {
                    $stmt = $conexion->prepare("
                        DELETE FROM usuarios
                        WHERE id = ? AND rol = 'alumno'
                    ");
                    $stmt->execute([$usuarioId]);
                }

                $conexion->commit();

                $mensaje = 'Estudiante eliminado permanentemente. Se borraron su ficha, cuenta e historial de asistencias.';

            } catch (Throwable $ex) {
                if ($conexion->inTransaction()) {
                    $conexion->rollBack();
                }
                throw $ex;
            }

        } else {
            throw new Exception('Acción no reconocida.');
        }
        $busquedaActual = trim($_POST['busqueda_actual'] ?? '');
        $nivelActual = trim($_POST['nivel_actual'] ?? '');
        $aulaActual = (int)($_POST['aula_actual'] ?? 0);

        $lista = obtenerEstudiantes(
            $conexion,
            $busquedaActual,
            $nivelActual,
            $aulaActual
        );

        responderJson([
            'ok' => true,
            'mensaje' => $mensaje,
            'total' => count($lista),
            'conteos' => obtenerConteos($conexion),
            'filas' => renderFilas($lista)
        ]);

    } catch (PDOException $ex) {
        $mensajeError = $ex->getCode() === '23000'
            ? 'Ese código ya está registrado o existe una relación que impide la operación.'
            : 'Ocurrió un error al procesar la información.';

        responderJson(['ok' => false, 'mensaje' => $mensajeError], 400);

    } catch (Throwable $ex) {
        responderJson(['ok' => false, 'mensaje' => $ex->getMessage()], 400);
    }
}

// CARGA NORMAL DE LA PÁGINA
$mensaje = '';
$error = '';
$busqueda = trim($_GET['buscar'] ?? '');
$filtroNivel = trim($_GET['nivel'] ?? '');
$filtroAula = (int)($_GET['aula_id'] ?? 0);

if (isset($_GET['ok'])) {
    $mensajes = [
        'registrado' => 'Estudiante registrado correctamente.',
        'actualizado' => 'Estudiante actualizado correctamente.',
        'eliminado' => 'Estudiante eliminado correctamente.'
    ];

    $mensaje = $mensajes[$_GET['ok']] ?? '';
}

$aulas = obtenerAulas($conexion);

$estudiantes = obtenerEstudiantes(
    $conexion,
    $busqueda,
    $filtroNivel,
    $filtroAula
);

$total = count($estudiantes);
$conteos = obtenerConteos($conexion);

$totalGeneral = $conteos['totalGeneral'];
$totalActivos = $conteos['activos'];
$totalInactivos = $conteos['inactivos'];

$filasIniciales = renderFilas($estudiantes);
?>

<!DOCTYPE html>
<html lang="es">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Estudiantes | Colegio Alpamayo</title>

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

/* ESTRUCTURA COMPARTIDA DEL PANEL ADMINISTRATIVO */
.layout-admin {
    display: flex;
    min-height: 100vh;
}
.sidebar-admin {
    width: 245px;
    flex: 0 0 245px;
    min-height: 100vh;
    position: fixed;
    inset: 0 auto 0 0;
    z-index: 30;
    display: flex;
    flex-direction: column;
    background: #173852;
    color: #fff;
    padding: 20px 0;
}
.brand-admin {
    text-align: center;
    padding: 10px 15px 28px;
}
.brand-admin img {
    width: 76px;
    height: 76px;
    object-fit: contain;
    display: block;
    margin: 0 auto 12px;
    background: #fff;
    border-radius: 2px;
}
.brand-admin h2 {
    color: #fff;
    font-size: 17px;
    margin: 0;
}
.menu-admin {
    display: flex;
    flex-direction: column;
    gap: 7px;
    padding: 0 11px;
}
.menu-admin a {
    display: block;
    color: #e8edf5;
    text-decoration: none;
    font-size: 13px;
    padding: 12px 13px;
    border-radius: 6px;
    border: 1px solid transparent;
}
.menu-admin a:hover,
.menu-admin a.active {
    color: #fff;
    background: #294f78;
    border-color: #456789;
}
.sidebar-bottom-admin {
    margin-top: auto;
    padding: 18px 12px 5px;
    text-align: center;
    color: #c7d3df;
    font-size: 10px;
}
.main-admin {
    width: calc(100% - 245px);
    min-width: 0;
    margin-left: 245px;
}
.topbar-admin {
    height: 74px;
    background: #fff;
    border-bottom: 1px solid #e5eaf1;
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 28px;
}
.school-admin {
    display: flex;
    align-items: center;
    gap: 12px;
}
.logo-admin {
    width: 45px;
    height: 45px;
    display: flex;
    align-items: center;
    justify-content: center;
}
.logo-admin img {
    width: 100%;
    height: 100%;
    object-fit: contain;
}
.school-admin h3 {
    font-size: 14px;
    margin: 0;
}
.school-admin p {
    font-size: 12px;
    color: #7b8797;
    margin: 4px 0 0;
}
.topbar-right-admin {
    display: flex;
    align-items: center;
    gap: 14px;
}
.rol-admin {
    background: #edf3fa;
    color: #173852;
    padding: 9px 14px;
    border-radius: 7px;
    font-size: 12px;
    font-weight: bold;
}
.logout-admin {
    color: #fff;
    background: #c83c3c;
    text-decoration: none;
    padding: 10px 14px;
    border-radius: 7px;
    font-size: 12px;
    font-weight: bold;
}
.menu-toggle-admin {
    display: none;
    border: 0;
    background: #173852;
    color: #fff;
    border-radius: 6px;
    padding: 9px 11px;
    cursor: pointer;
}


.contenedor {
    width: 100%;
    max-width: 1250px;
    margin: 35px auto;
    padding: 0 25px;
}

/* ENCABEZADO */

.encabezado {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 25px;
    gap: 15px;
}

.encabezado h1 {
    margin: 0 0 8px;
    font-size: 27px;
    letter-spacing: -.3px;
}

/* BOTONES */

.boton {
    border: 0;
    padding: 11px 17px;
    border-radius: 8px;
    background: #2864e8;
    color: #fff;
    cursor: pointer;
    text-decoration: none;
    font-size: 14px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    transition: background .2s ease, transform .2s ease;
    font-weight: 600;
}

.boton:hover {
    background: #174fc8;
    transform: translateY(-1px);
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
/* TARJETAS DE CONTADORES */

.tarjetas {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 18px;
    margin-bottom: 25px;
}

.tarjeta {
    background: #fff;
    padding: 22px;
    border-radius: 13px;
    border: 1px solid #e8edf5;
    box-shadow: 0 3px 12px rgba(20,40,65,.035);
}

.tarjeta span {
    color: #78849b;
    font-size: 13px;
}

.tarjeta h2 {
    font-size: 28px;
    margin: 10px 0 0;
    color: #17233e;
}

.numero-activos {
    color: #16834a;
}

.numero-inactivos {
    color: #bd3434;
}

/* PANELES */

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

/* FORMULARIO DE EDICIÓN */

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

.campo input,
.campo select {
    width: 100%;
    padding: 12px;
    border: 1px solid #dce3ef;
    border-radius: 8px;
    outline: none;
    background: #fff;
    font-family: Arial, sans-serif;
    transition: border-color .2s, box-shadow .2s;
}

.campo input:focus,
.campo select:focus,
.busqueda input:focus {
    border-color: #2864e8;
    box-shadow: 0 0 0 3px rgba(40,100,232,.09);
}

.acciones {
    grid-column: 1 / -1;
    display: flex;
    gap: 10px;
}

/* BUSCADOR */

.busqueda {
    display: flex;
    gap: 10px;
    margin-bottom: 20px;
}

.busqueda input {
    flex: 1;
    min-width: 220px;
    padding: 12px;
    border: 1px solid #dce3ef;
    border-radius: 8px;
    outline: none;
    font-family: Arial, sans-serif;
}

.busqueda select {
    min-width: 145px;
    padding: 12px;
    border: 1px solid #dce3ef;
    border-radius: 8px;
    background: #fff;
    color: #263b60;
}

/* TABLA */

.tabla-contenedor {
    width: 100%;
    overflow-x: auto;
    border: 1px solid #edf0f6;
    border-radius: 9px;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 750px;
}

th,
td {
    text-align: left;
    padding: 14px 12px;
    border-bottom: 1px solid #edf0f6;
    font-size: 13px;
}

th {
    color: #71809a;
    background: #f8f9fc;
    font-weight: 700;
    white-space: nowrap;
}

tbody tr {
    transition: background .15s ease;
}

tbody tr:hover {
    background: #f8faff;
}

tbody tr:last-child td {
    border-bottom: 0;
}

.acciones-tabla {
    white-space: nowrap;
}
/* ESTADOS Y ACCIONES */

.estado {
    padding: 6px 10px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 700;
    display: inline-block;
}

.activo {
    background: #dcfce9;
    color: #16834a;
}

.inactivo {
    background: #fee2e2;
    color: #bd3434;
}

.btn-ver,
.enlace-editar {
    color: #2864e8;
    margin-right: 10px;
}

.btn-accion {
    border: 0;
    background: none;
    cursor: pointer;
    font-weight: 700;
    font-size: 13px;
    padding: 0;
    font-family: Arial, sans-serif;
}

.btn-eliminar {
    color: #dc2626;
}

.btn-eliminar:hover {
    text-decoration: underline;
}

/* NUEVO BOTÓN ELIMINAR PERMANENTEMENTE */

.btn-eliminar-permanente {
    color: #fff;
    background: #dc2626;
    padding: 7px 10px;
    border-radius: 6px;
    margin-left: 8px;
}

.btn-eliminar-permanente:hover {
    background: #b91c1c;
}

.numero-activos {
    color: #16834a;
}

.numero-inactivos {
    color: #bd3434;
}

/* VENTANAS EMERGENTES */

.modal {
    display: none;
    position: fixed;
    inset: 0;
    z-index: 1000;
    padding: 20px;
    background: rgba(15, 29, 53, .48);
    align-items: center;
    justify-content: center;
}

.modal.abierto {
    display: flex;
}

.modal-contenido {
    position: relative;
    width: min(650px, 100%);
    max-height: 90vh;
    overflow-y: auto;
    padding: 28px;
    border-radius: 14px;
    background: #fff;
    box-shadow: 0 20px 60px rgba(10, 25, 50, .2);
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

.ficha-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 14px;
}

.ficha-item {
    padding: 13px;
    border: 1px solid #e8edf5;
    border-radius: 9px;
}

.ficha-item span {
    display: block;
    margin-bottom: 6px;
    color: #78849b;
    font-size: 12px;
}

.ficha-item strong {
    font-size: 14px;
}

.acciones-modal {
    display: flex;
    justify-content: flex-end;
    margin-top: 20px;
}

/* MENSAJES */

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

.alerta.info {
    background: #eaf1ff;
    color: #2453a6;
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
/* DISEÑO RESPONSIVE */

@media (max-width: 700px) {
    .layout-admin { display: block; }
    .sidebar-admin {
        position: relative;
        width: 100%;
        min-height: auto;
        padding: 12px 0;
    }
    .brand-admin { padding: 8px 10px 15px; }
    .brand-admin img { width: 55px; height: 55px; }
    .menu-admin { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .sidebar-bottom-admin { display: none; }
    .main-admin { width: 100%; margin: 0; }
    .topbar-admin { padding: 12px 15px; height: auto; }
    .rol-admin { display: none; }

   
.contenedor {
        margin: 20px auto;
        padding: 0 13px;
    }

    .formulario {
        grid-template-columns: 1fr;
    }

    .tarjetas {
        grid-template-columns: 1fr;
    }

    .ficha-grid {
        grid-template-columns: 1fr;
    }

    .encabezado {
        align-items: flex-start;
        flex-direction: column;
    }

    .acciones {
        flex-wrap: wrap;
    }

    .busqueda {
        flex-wrap: wrap;
    }

    .busqueda input,
    .busqueda select {
        flex-basis: 100%;
        width: 100%;
    }

    .panel {
        padding: 17px;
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
            <a href="index.php" class="active">Estudiantes</a>
            <a href="../docentes/">Docentes</a>
            <a href="../aulas/">Aulas y Secciones</a>
            <a href="../reportes/">Supervisión de asistencia</a>
            <a href="../estadisticas/">Estadísticas</a>
            <a href="../usuarios/">Usuarios</a>
            <a href="../solicitudes/">Solicitudes</a>
            <a href="../configuracion/">Configuración</a>
        </nav>

        <div class="sidebar-bottom-admin">COLEGIO ALPAMAYO · 2026</div>
    </aside>

    <main class="main-admin">
        <header class="topbar-admin">
            <button type="button" class="menu-toggle-admin" id="menuToggleAdmin">☰</button>
            <div class="school-admin">
                <div class="logo-admin">
                    <img src="../../assets/img/LOGO_DE_COLEGIO.png" alt="Logo del Colegio Alpamayo">
                </div>
                <div>
                    <h3>Colegio Alpamayo</h3>
                    <p>Ate, Lima - 2026</p>
                </div>
            </div>
            <div class="topbar-right-admin">
                <span class="rol-admin">Administrador</span>
                <a href="../../logout.php" class="logout-admin"
                   onclick="return confirm('¿Deseas cerrar sesión?');">Cerrar sesión</a>
            </div>
        </header>

<div class="contenedor">

    <div class="encabezado">
        <div>
            <h1>Gestión de estudiantes</h1>
        </div>

        
    </div>

    <div id="alertas">
        <?php if ($mensaje): ?>
            <div class="alerta"><?= e($mensaje) ?></div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alerta error"><?= e($error) ?></div>
        <?php endif; ?>
    </div>

    <div class="tarjetas">

        <div class="tarjeta">
            <span>Total de estudiantes</span>
            <h2 id="totalGeneral"><?= $totalGeneral ?></h2>
        </div>

        <div class="tarjeta">
            <span>Estudiantes activos</span>
            <h2 class="numero-activos" id="totalActivos"><?= $totalActivos ?></h2>
        </div>

        <div class="tarjeta">
            <span>Estudiantes inactivos</span>
            <h2 class="numero-inactivos" id="totalInactivos"><?= $totalInactivos ?></h2>
        </div>

    </div>

    <div class="panel">

        <h2>Estudiantes registrados</h2>

        <form method="GET" class="busqueda" id="formBusqueda">

            <input
                type="text"
                id="buscarEstudiante"
                name="buscar"
                placeholder="Buscar por código, nombres o apellidos..."
                value="<?= e($busqueda) ?>"
                autocomplete="off"
            >

            <select id="filtroNivel" name="nivel" aria-label="Filtrar por nivel">
                <option value="">Todos los niveles</option>
                <option value="primaria" <?= $filtroNivel === 'primaria' ? 'selected' : '' ?>>Primaria</option>
                <option value="secundaria" <?= $filtroNivel === 'secundaria' ? 'selected' : '' ?>>Secundaria</option>
            </select>

            <select id="filtroAula" name="aula_id" aria-label="Filtrar por aula">
                <option value="0">Todas las aulas</option>

                <?php foreach ($aulas as $aula): ?>
                    <option
                        value="<?= (int)$aula['id'] ?>"
                        <?= $filtroAula === (int)$aula['id'] ? 'selected' : '' ?>
                    >
                        <?= e(ucfirst($aula['nivel']) . ' - ' . $aula['grado'] . '° ' . $aula['seccion']) ?>
                    </option>
                <?php endforeach; ?>

            </select>

            <button class="boton" type="submit">Buscar</button>

            <a href="index.php" class="boton secundario" id="limpiarBusqueda">
                Limpiar
            </a>

        </form>

        <div class="tabla-contenedor" id="contenedorTabla">

            <table>

                <thead>
                    <tr>
                        <th>Código</th>
                        <th>Estudiante</th>
                        <th>Nivel</th>
                        <th>Grado</th>
                        <th>Sección</th>
                        <th>Estado</th>
                        <th>Acciones</th>
                    </tr>
                </thead>

                <tbody id="cuerpoEstudiantes">
                    <?= $filasIniciales ?>
                </tbody>

            </table>

        </div>

    </div>

    <!-- MODAL: VER FICHA -->

    <div class="modal" id="modalFicha" aria-hidden="true">

        <div class="modal-contenido">

            <button
                type="button"
                class="modal-cerrar"
                data-cerrar-modal
            >&times;</button>

            <h2>Ficha del estudiante</h2>

            <div class="ficha-grid" id="datosFicha"></div>

            <div class="acciones-modal">
                <button
                    type="button"
                    class="boton secundario"
                    data-cerrar-modal
                >
                    Cerrar
                </button>
            </div>

        </div>

    </div>

    <!-- MODAL: EDITAR ESTUDIANTE -->

    <div class="modal" id="modalEditar" aria-hidden="true">

        <div class="modal-contenido">

            <button
                type="button"
                class="modal-cerrar"
                data-cerrar-modal
            >&times;</button>

            <h2>Editar información del estudiante</h2>

            <form id="formEstudiante" class="formulario">

                <input type="hidden" name="accion" value="guardar">
                <input type="hidden" name="ajax" value="1">
                <input type="hidden" name="id" id="editarId">

                <div class="campo">
                    <label for="editarCodigo">Código del estudiante</label>
                    <input
                        type="text"
                        name="codigo"
                        id="editarCodigo"
                        maxlength="20"
                        required
                    >
                </div>

                <div class="campo">
                    <label for="editarNombres">Nombres</label>
                    <input
                        type="text"
                        name="nombres"
                        id="editarNombres"
                        maxlength="100"
                        required
                    >
                </div>

                <div class="campo">
                    <label for="editarApellidos">Apellidos</label>
                    <input
                        type="text"
                        name="apellidos"
                        id="editarApellidos"
                        maxlength="100"
                        required
                    >
                </div>

                <div class="campo">
                    <label for="editarAula">Aula asignada</label>

                    <select name="aula_id" id="editarAula" required>
                        <option value="">Seleccionar aula</option>

                        <?php foreach ($aulas as $aula): ?>
                            <option value="<?= (int)$aula['id'] ?>">
                                <?= e(ucfirst($aula['nivel']) . ' - Grado ' . $aula['grado'] . ' - Sección ' . $aula['seccion']) ?>
                            </option>
                        <?php endforeach; ?>

                    </select>
                </div>

                <div class="acciones">

                    <button
                        type="submit"
                        class="boton"
                        id="btnGuardarEdicion"
                    >
                        Guardar cambios
                    </button>

                    <button
                        type="button"
                        class="boton secundario"
                        data-cerrar-modal
                    >
                        Cancelar
                    </button>

                </div>

            </form>

        </div>

    </div>

</div>
    </main>
</div>

<script>
(() => {

    const formBusqueda = document.getElementById('formBusqueda');
    const inputBusqueda = document.getElementById('buscarEstudiante');
    const filtroNivel = document.getElementById('filtroNivel');
    const filtroAula = document.getElementById('filtroAula');

    const cuerpo = document.getElementById('cuerpoEstudiantes');

    const totalGeneral = document.getElementById('totalGeneral');
    const totalActivos = document.getElementById('totalActivos');
    const totalInactivos = document.getElementById('totalInactivos');

    const alertas = document.getElementById('alertas');
    const contenedorTabla = document.getElementById('contenedorTabla');
    const limpiar = document.getElementById('limpiarBusqueda');

    const modalFicha = document.getElementById('modalFicha');
    const modalEditar = document.getElementById('modalEditar');

    const formEditar = document.getElementById('formEstudiante');
    const btnGuardarEdicion = document.getElementById('btnGuardarEdicion');

    let temporizadorBusqueda = null;
    let controladorBusqueda = null;

    function mostrarAlerta(texto, tipo = 'ok') {
        alertas.innerHTML = '';

        const div = document.createElement('div');

        div.className = tipo === 'error'
            ? 'alerta error'
            : 'alerta';

        div.textContent = texto;

        alertas.appendChild(div);
    }

    function actualizarListado(data) {
        cuerpo.innerHTML = data.filas;

        if (data.conteos) {
            totalGeneral.textContent = data.conteos.totalGeneral;
            totalActivos.textContent = data.conteos.activos;
            totalInactivos.textContent = data.conteos.inactivos;
        }
    }

    async function buscarEnVivo() {
        if (controladorBusqueda) {
            controladorBusqueda.abort();
        }

        controladorBusqueda = new AbortController();

        contenedorTabla.classList.add('estado-carga');

        try {
            const url = new URL(window.location.href);

            url.search = '';
            url.searchParams.set('ajax', 'buscar');
            url.searchParams.set('buscar', inputBusqueda.value.trim());
            url.searchParams.set('nivel', filtroNivel.value);
            url.searchParams.set('aula_id', filtroAula.value);

            const respuesta = await fetch(url, {
                signal: controladorBusqueda.signal
            });

            const data = await respuesta.json();

            if (!respuesta.ok || !data.ok) {
                throw new Error(data.mensaje || 'No se pudo buscar.');
            }

            actualizarListado(data);

        } catch (error) {
            if (error.name !== 'AbortError') {
                mostrarAlerta(error.message, 'error');
            }

        } finally {
            contenedorTabla.classList.remove('estado-carga');
        }
    }

    function programarBusqueda() {
        clearTimeout(temporizadorBusqueda);

        temporizadorBusqueda = setTimeout(buscarEnVivo, 220);
    }

    inputBusqueda.addEventListener('input', programarBusqueda);

    filtroNivel.addEventListener('change', buscarEnVivo);

    filtroAula.addEventListener('change', buscarEnVivo);

    formBusqueda.addEventListener('submit', event => {
        event.preventDefault();

        clearTimeout(temporizadorBusqueda);

        buscarEnVivo();
    });

    limpiar.addEventListener('click', event => {
        event.preventDefault();

        inputBusqueda.value = '';
        filtroNivel.value = '';
        filtroAula.value = '0';

        buscarEnVivo();
    });

    function abrirModal(modal) {
        modal.classList.add('abierto');
        modal.setAttribute('aria-hidden', 'false');
    }

    function cerrarModal(modal) {
        modal.classList.remove('abierto');
        modal.setAttribute('aria-hidden', 'true');
    }

    document.querySelectorAll('[data-cerrar-modal]').forEach(btn => {
        btn.addEventListener('click', () => {
            cerrarModal(btn.closest('.modal'));
        });
    });

    [modalFicha, modalEditar].forEach(modal => {
        modal.addEventListener('click', event => {
            if (event.target === modal) {
                cerrarModal(modal);
            }
        });
    });
    // ACCIONES DE LA TABLA
    cuerpo.addEventListener('click', async event => {

        // VER FICHA DEL ESTUDIANTE
        const ver = event.target.closest('[data-ver]');

        if (ver) {
            const datos = JSON.parse(ver.dataset.ver);
            const ficha = document.getElementById('datosFicha');

            ficha.innerHTML = '';

            const campos = [
                ['Código', datos.codigo],
                ['Nombres', datos.nombres],
                ['Apellidos', datos.apellidos],
                ['Nivel', datos.nivel],
                ['Grado', datos.grado],
                ['Sección', datos.seccion],
                ['Estado', datos.estado]
            ];

            campos.forEach(([etiqueta, valor]) => {
                const item = document.createElement('div');
                item.className = 'ficha-item';

                const span = document.createElement('span');
                span.textContent = etiqueta;

                const strong = document.createElement('strong');
                strong.textContent = valor || '-';

                item.append(span, strong);
                ficha.appendChild(item);
            });

            abrirModal(modalFicha);
            return;
        }

        // EDITAR ESTUDIANTE
        const editar = event.target.closest('[data-editar]');

        if (editar) {
            const datos = JSON.parse(editar.dataset.editar);

            document.getElementById('editarId').value = datos.id;
            document.getElementById('editarCodigo').value = datos.codigo;
            document.getElementById('editarNombres').value = datos.nombres;
            document.getElementById('editarApellidos').value = datos.apellidos;
            document.getElementById('editarAula').value = datos.aula_id;

            abrirModal(modalEditar);
            return;
        }

        // DESACTIVAR ESTUDIANTE
        const desactivar = event.target.closest('[data-eliminar]');

        if (!desactivar) return;

        const id = desactivar.dataset.eliminar;
        const nombre = desactivar.dataset.nombre || 'este estudiante';

        if (!confirm(
            `¿Deseas desactivar a ${nombre}? Su historial de asistencias se conservará.`
        )) {
            return;
        }

        desactivar.disabled = true;

        const datos = new FormData();

        datos.set('ajax', '1');
        datos.set('accion', 'eliminar');
        datos.set('id', id);
        datos.set('busqueda_actual', inputBusqueda.value.trim());
        datos.set('nivel_actual', filtroNivel.value);
        datos.set('aula_actual', filtroAula.value);

        try {
            const respuesta = await fetch(window.location.pathname, {
                method: 'POST',
                body: datos
            });

            const data = await respuesta.json();

            if (!respuesta.ok || !data.ok) {
                throw new Error(data.mensaje || 'No se pudo desactivar.');
            }

            actualizarListado(data);
            mostrarAlerta(data.mensaje);

        } catch (error) {
            mostrarAlerta(error.message, 'error');
            desactivar.disabled = false;
        }
    });

    // ELIMINAR PERMANENTEMENTE
    cuerpo.addEventListener('click', async event => {

        const boton = event.target.closest('[data-eliminar-permanente]');

        if (!boton) return;

        const id = boton.dataset.eliminarPermanente;
        const nombre = boton.dataset.nombre || 'este estudiante';

        const confirmar = confirm(
            `ATENCIÓN: ¿Eliminar permanentemente a ${nombre}? Esta acción borrará su ficha, su cuenta y todo su historial de asistencias. No se puede deshacer.`
        );

        if (!confirmar) return;

        boton.disabled = true;
        boton.textContent = 'Eliminando...';

        const datos = new FormData();

        datos.set('ajax', '1');
        datos.set('accion', 'eliminar_permanente');
        datos.set('id', id);
        datos.set('busqueda_actual', inputBusqueda.value.trim());
        datos.set('nivel_actual', filtroNivel.value);
        datos.set('aula_actual', filtroAula.value);

        try {
            const respuesta = await fetch(window.location.pathname, {
                method: 'POST',
                body: datos
            });

            const data = await respuesta.json();

            if (!respuesta.ok || !data.ok) {
                throw new Error(data.mensaje || 'No se pudo eliminar permanentemente.');
            }

            actualizarListado(data);
            mostrarAlerta(data.mensaje);

        } catch (error) {
            mostrarAlerta(error.message, 'error');
            boton.disabled = false;
            boton.textContent = 'Eliminar';
        }
    });

    // GUARDAR CAMBIOS DE EDICIÓN
    formEditar.addEventListener('submit', async event => {

        event.preventDefault();

        if (!formEditar.reportValidity()) {
            return;
        }

        btnGuardarEdicion.disabled = true;
        btnGuardarEdicion.textContent = 'Guardando...';

        const datos = new FormData(formEditar);

        datos.set('busqueda_actual', inputBusqueda.value.trim());
        datos.set('nivel_actual', filtroNivel.value);
        datos.set('aula_actual', filtroAula.value);

        try {
            const respuesta = await fetch(window.location.pathname, {
                method: 'POST',
                body: datos
            });

            const data = await respuesta.json();

            if (!respuesta.ok || !data.ok) {
                throw new Error(data.mensaje || 'No se pudo actualizar.');
            }

            actualizarListado(data);

            cerrarModal(modalEditar);

            mostrarAlerta(data.mensaje);

        } catch (error) {
            mostrarAlerta(error.message, 'error');

        } finally {
            btnGuardarEdicion.disabled = false;
            btnGuardarEdicion.textContent = 'Guardar cambios';
        }
    });

})();
</script>

</body>
</html>
