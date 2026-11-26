<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . '/modules/auth/login.php');
    exit;
}

$usuario = trim($_POST['usuario'] ?? '');
$contrasena = trim($_POST['contrasena'] ?? '');

if ($usuario === '' || $contrasena === '') {
    $_SESSION['error'] = 'Debes completar todos los campos.';
    header('Location: ' . BASE_URL . '/modules/auth/login.php');
    exit;
}

try {
    $pdo = getPDO();

    $sql = "
        SELECT 
            u.id_usuario,
            u.nombre,
            u.usuario,
            u.contrasena,
            r.nombre_rol
        FROM usuario u
        INNER JOIN rol r ON r.id_rol = u.id_rol
        WHERE u.usuario = :usuario
        LIMIT 1
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute(['usuario' => $usuario]);

    $user = $stmt->fetch();

    if ($user && password_verify($contrasena, $user['contrasena'])) {

        $sqlNegocios = "
            SELECT
                n.id_negocio,
                n.nombre
            FROM usuario_negocio un
            INNER JOIN negocio n 
                ON n.id_negocio = un.id_negocio
            WHERE un.id_usuario = :id_usuario
            AND n.activo = 1
            ORDER BY n.id_negocio ASC
        ";

        $stmtNegocios = $pdo->prepare($sqlNegocios);

        $stmtNegocios->execute([
            'id_usuario' => $user['id_usuario']
        ]);

        $negocios = $stmtNegocios->fetchAll(PDO::FETCH_ASSOC);

        if (empty($negocios)) {
            $_SESSION['error'] = 'No tienes negocios asignados.';
            header('Location: ' . BASE_URL . '/modules/auth/login.php');
            exit;
        }

        session_regenerate_id(true);

        $_SESSION['usuario_id'] = $user['id_usuario'];
        $_SESSION['nombre_usuario'] = $user['nombre'];
        $_SESSION['rol_nombre'] = $user['nombre_rol'];

        $_SESSION['id_negocio'] = (int) $negocios[0]['id_negocio'];
        $_SESSION['nombre_negocio'] = $negocios[0]['nombre'];

        header('Location: ' . BASE_URL . '/modules/dashboard/index.php');
        exit;
    }

    $_SESSION['error'] = 'Credenciales incorrectas.';
    header('Location: ' . BASE_URL . '/modules/auth/login.php');
    exit;

} catch (Throwable $e) {
    error_log('Error de autenticación: ' . $e->getMessage());

    $_SESSION['error'] = 'Error al iniciar sesión.';

    header('Location: ' . BASE_URL . '/modules/auth/login.php');
    exit;
}