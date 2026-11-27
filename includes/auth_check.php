<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/session.php';

if (!isLoggedIn() || !hasActiveBusiness()) {
    $_SESSION = [];
    session_destroy();

    header('Location: ' . BASE_URL . '/modules/auth/login.php');
    exit;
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
        'id_negocio' => currentBusinessId()
    ]);

    $negocio = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$negocio) {
        $_SESSION = [];
        session_destroy();

        header('Location: ' . BASE_URL . '/modules/auth/login.php');
        exit;
    }

    $_SESSION['nombre_negocio'] = $negocio['nombre'];

} catch (Throwable $e) {
    error_log('Error de validación: ' . $e->getMessage());

    http_response_code(503);
    exit('No se pudo validar el acceso al negocio.');
}