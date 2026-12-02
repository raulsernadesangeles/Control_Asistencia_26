
<?php
date_default_timezone_set('America/Lima');

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/database.php';

function responder($respuesta, $exito = true) {
    echo json_encode([
        'success' => $exito,
        'respuesta' => $respuesta
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

function normalizarTexto($texto) {
    $texto = mb_strtolower(trim($texto), 'UTF-8');

    return strtr($texto, [
        'á' => 'a',
        'é' => 'e',
        'í' => 'i',
        'ó' => 'o',
        'ú' => 'u',
        'ñ' => 'n'
    ]);
}

try {

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        responder('Método de consulta no permitido.', false);
    }

    $datos = json_decode(file_get_contents('php://input'), true);
    $pregunta = trim($datos['pregunta'] ?? '');

    if ($pregunta === '') {
        responder('Escribe una pregunta para continuar.', false);
    }

    if (mb_strlen($pregunta, 'UTF-8') > 300) {
        responder('La pregunta es demasiado larga. Máximo 300 caracteres.', false);
    }

    $texto = normalizarTexto($pregunta);
    $fechaHoy = date('Y-m-d');

    // Solo se permiten consultas expresamente reconocidas.
    // Nunca se ejecuta SQL generado a partir de la pregunta.

    $esTardanza = (
        strpos($texto, 'tarde') !== false ||
        strpos($texto, 'tardanza') !== false
    );

    $esFalta = (
        strpos($texto, 'falta') !== false ||
        strpos($texto, 'faltaron') !== false ||
        strpos($texto, 'ausencia') !== false ||
        strpos($texto, 'ausente') !== false
    );

    $esJustificada = (
        strpos($texto, 'justificada') !== false ||
        strpos($texto, 'justificadas') !== false
    );

    $esAsistencia = (
        strpos($texto, 'asistieron') !== false ||
        strpos($texto, 'asistieron hoy') !== false ||
        strpos($texto, 'asistencia de hoy') !== false ||
        strpos($texto, 'asistio hoy') !== false ||
        strpos($texto, 'asistieron a clases') !== false ||
        strpos($texto, 'presentes hoy') !== false
    );

    $esConteo = (
        strpos($texto, 'cuantos') !== false ||
        strpos($texto, 'cantidad') !== false ||
        strpos($texto, 'total') !== false
    );

    // ==========================================
    // 1. AULAS CON MÁS FALTAS
    // ==========================================

    if (
        strpos($texto, 'aula') !== false &&
        ($esFalta || strpos($texto, 'ausencia') !== false)
    ) {

        $stmt = $conexion->prepare("
            SELECT
                a.grado,
                a.seccion,
                a.nivel,
                COUNT(DISTINCT asi.estudiante_id) AS total
            FROM asistencias asi
            INNER JOIN estudiantes e
                ON e.id = asi.estudiante_id
            INNER JOIN aulas a
                ON a.id = e.aula_id
            WHERE asi.estado = 'falta'
              AND asi.fecha = ?
              AND e.estado = 1
            GROUP BY a.id, a.grado, a.seccion, a.nivel
            ORDER BY total DESC
            LIMIT 10
        ");

        $stmt->execute([$fechaHoy]);
        $resultados = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!$resultados) {
            responder('No hay faltas registradas hoy en las aulas.');
        }

        $respuesta = "Aulas con más faltas registradas hoy:\n\n";

        foreach ($resultados as $i => $fila) {
            $respuesta .= ($i + 1) . ". "
                . $fila['nivel'] . " - "
                . $fila['grado'] . "° "
                . $fila['seccion'] . ": "
                . $fila['total'] . " faltas\n";
        }

        responder($respuesta);
    }

    // ==========================================
    // 2. ESTUDIANTES CON TARDANZAS
    // ==========================================

    if ($esTardanza) {

        $stmt = $conexion->prepare("
            SELECT
                e.nombres,
                e.apellidos,
                a.grado,
                a.seccion,
                a.nivel
            FROM asistencias asi
            INNER JOIN estudiantes e
                ON e.id = asi.estudiante_id
            LEFT JOIN aulas a
                ON a.id = e.aula_id
            WHERE asi.estado = 'tardanza'
              AND asi.fecha = ?
              AND e.estado = 1
            ORDER BY e.apellidos ASC, e.nombres ASC
        ");

        $stmt->execute([$fechaHoy]);
        $resultados = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!$resultados) {
            responder('No hay estudiantes con tardanzas registradas hoy.');
        }

        if ($esConteo) {
            responder(
                'Cantidad de estudiantes que llegaron tarde hoy: '
                . count($resultados)
            );
        }

        $respuesta = "Estudiantes que llegaron tarde hoy:\n\n";

        foreach ($resultados as $i => $fila) {
            $aula = !empty($fila['grado'])
                ? $fila['grado'] . "° " . $fila['seccion']
                : 'Sin aula asignada';

            $respuesta .= ($i + 1) . ". "
                . $fila['nombres'] . " "
                . $fila['apellidos']
                . " | Aula: " . $aula . "\n";
        }

        responder($respuesta);
    }

    // ==========================================
    // 3. ESTUDIANTES CON FALTAS
    // ==========================================

    if ($esFalta && !$esJustificada) {

        $stmt = $conexion->prepare("
            SELECT
                e.nombres,
                e.apellidos,
                a.grado,
                a.seccion,
                a.nivel
            FROM asistencias asi
            INNER JOIN estudiantes e
                ON e.id = asi.estudiante_id
            LEFT JOIN aulas a
                ON a.id = e.aula_id
            WHERE asi.estado = 'falta'
              AND asi.fecha = ?
              AND e.estado = 1
            ORDER BY e.apellidos ASC, e.nombres ASC
        ");

        $stmt->execute([$fechaHoy]);
        $resultados = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!$resultados) {
            responder('No hay estudiantes con faltas registradas hoy.');
        }

        if ($esConteo) {
            responder(
                'Cantidad de estudiantes que faltaron hoy: '
                . count($resultados)
            );
        }

        $respuesta = "Estudiantes que faltaron hoy:\n\n";

        foreach ($resultados as $i => $fila) {
            $aula = !empty($fila['grado'])
                ? $fila['grado'] . "° " . $fila['seccion']
                : 'Sin aula asignada';

            $respuesta .= ($i + 1) . ". "
                . $fila['nombres'] . " "
                . $fila['apellidos']
                . " | Aula: " . $aula . "\n";
        }

        responder($respuesta);
    }

    // ==========================================
    // 4. ESTUDIANTES CON ASISTENCIA JUSTIFICADA
    // ==========================================

    if ($esJustificada) {

        $stmt = $conexion->prepare("
            SELECT
                e.nombres,
                e.apellidos,
                a.grado,
                a.seccion
            FROM asistencias asi
            INNER JOIN estudiantes e
                ON e.id = asi.estudiante_id
            LEFT JOIN aulas a
                ON a.id = e.aula_id
            WHERE asi.estado = 'justificada'
              AND asi.fecha = ?
              AND e.estado = 1
            ORDER BY e.apellidos ASC, e.nombres ASC
        ");

        $stmt->execute([$fechaHoy]);
        $resultados = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!$resultados) {
            responder('No hay asistencias justificadas registradas hoy.');
        }

        if ($esConteo) {
            responder(
                'Cantidad de asistencias justificadas hoy: '
                . count($resultados)
            );
        }

        $respuesta = "Estudiantes con faltas justificadas hoy:\n\n";

        foreach ($resultados as $i => $fila) {
            $aula = !empty($fila['grado'])
                ? $fila['grado'] . "° " . $fila['seccion']
                : 'Sin aula asignada';

            $respuesta .= ($i + 1) . ". "
                . $fila['nombres'] . " "
                . $fila['apellidos']
                . " | Aula: " . $aula . "\n";
        }

        responder($respuesta);
    }

    // ==========================================
    // 5. ESTUDIANTES QUE ASISTIERON
    // ==========================================

    if ($esAsistencia) {

        $stmt = $conexion->prepare("
            SELECT COUNT(DISTINCT asi.estudiante_id) AS total
            FROM asistencias asi
            INNER JOIN estudiantes e
                ON e.id = asi.estudiante_id
            WHERE asi.estado = 'asistio'
              AND asi.fecha = ?
              AND e.estado = 1
        ");

        $stmt->execute([$fechaHoy]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        responder(
            'Estudiantes que asistieron hoy: '
            . (int)($fila['total'] ?? 0)
        );
    }

    // ==========================================
    // 6. PREGUNTA NO RECONOCIDA
    // ==========================================

    responder(
        "No puedo responder esa pregunta con las consultas disponibles.\n\n"
        . "Puedes consultar sobre:\n"
        . "- Aulas con más faltas.\n"
        . "- Estudiantes que faltaron.\n"
        . "- Estudiantes que llegaron tarde.\n"
        . "- Estudiantes que asistieron.\n"
        . "- Asistencias justificadas."
    );

} catch (PDOException $ex) {

    error_log('Error del asistente: ' . $ex->getMessage());

    responder('No se pudo consultar la base de datos.', false);

} catch (Throwable $ex) {

    error_log('Error del asistente: ' . $ex->getMessage());

    responder('Ocurrió un error al procesar la consulta.', false);
}
