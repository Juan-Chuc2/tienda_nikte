<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/permission_check.php';
requirePermission('productos', 'ver');
requirePermission('productos', 'eliminar');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !is_string($_POST['csrf_token'] ?? null) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token']) || (int) ($_POST['id_negocio'] ?? 0) !== currentBusinessId()) {
    http_response_code(403);
    exit('Solicitud no válida o negocio cambiado.');
}

$idProducto = isset($_POST['id']) ? (int) $_POST['id'] : 0;
$accion = $_POST['accion'] ?? '';

if ($idProducto <= 0 || !in_array($accion, ['activar', 'desactivar'], true)) {
    $_SESSION['producto_error'] = 'Acción no válida.';
    header('Location: ' . BASE_URL . '/modules/productos/index.php');
    exit;
}

$nuevoEstado = $accion === 'activar' ? 1 : 0;

try {
    $pdo = getPDO();

    $stmt = $pdo->prepare("
        UPDATE producto
        SET activo = :activo
        WHERE id_producto = :id_producto AND id_negocio = :id_negocio
    ");

    $stmt->execute([
        'activo' => $nuevoEstado,
        'id_producto' => $idProducto,
        'id_negocio' => currentBusinessId(),
    ]);

    if ($stmt->rowCount() === 0) {
        $_SESSION['producto_error'] = 'No se encontró el producto.';
    } else {
        $_SESSION['producto_success'] = $nuevoEstado === 1
            ? 'Producto activado correctamente.'
            : 'Producto desactivado correctamente.';
    }

} catch (Throwable $e) {
    $_SESSION['producto_error'] = 'No se pudo cambiar el estado del producto.';
}

header('Location: ' . BASE_URL . '/modules/productos/index.php');
exit;