<?php
require_once __DIR__ . '/../../includes/auth_check.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . '/modules/dashboard/index.php');
    exit;
}

$token = $_POST['csrf_token'] ?? '';

if (!is_string($token) ||
    empty($_SESSION['csrf_token']) ||
    !hash_equals($_SESSION['csrf_token'], $token)) {
    http_response_code(403);
    exit('Solicitud no válida.');
}

$id_negocio = filter_input(
    INPUT_POST,
    'id_negocio',
    FILTER_VALIDATE_INT
);

if (!$id_negocio || $id_negocio < 1) {
    http_response_code(400);
    exit('Negocio no válido.');
}

try {
    $pdo = getPDO();

    $sql = "
        SELECT n.id_negocio, n.nombre
        FROM usuario_negocio un
        INNER JOIN negocio n
            ON n.id_negocio = un.id_negocio
        WHERE un.id_usuario = :id_usuario
        AND un.id_negocio = :id_negocio
        AND n.activo = 1
        LIMIT 1
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        'id_usuario' => $_SESSION['usuario_id'],
        'id_negocio' => $id_negocio
    ]);

    $negocio = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$negocio) {
        http_response_code(403);
        exit('No tienes acceso a este negocio.');
    }

    $_SESSION['id_negocio'] = (int) $negocio['id_negocio'];
    $_SESSION['nombre_negocio'] = $negocio['nombre'];

    header('Location: ' . BASE_URL . '/modules/dashboard/index.php');
    exit;

} catch (Throwable $e) {
    error_log('Error al cambiar de negocio: ' . $e->getMessage());

    http_response_code(503);
    exit('No se pudo cambiar de negocio.');
}