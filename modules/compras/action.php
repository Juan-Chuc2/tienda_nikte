<?php
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/permission_check.php';
requirePermission('compras', 'ver');
requirePermission('compras', 'registrar');
$idNegocio = currentBusinessId();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . '/modules/compras/index.php');
    exit;
}

if (!is_string($_POST['csrf_token'] ?? null) || empty($_SESSION['csrf_token']) ||
    !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token']) ||
    filter_var($_POST['id_negocio'] ?? null, FILTER_VALIDATE_INT) !== $idNegocio) {
    http_response_code(403);
    exit('Solicitud no válida o negocio cambiado.');
}

function fechaCompraValida(string $fecha): bool {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $fecha);
    return $d !== false && $d->format('Y-m-d') === $fecha;
}

$fechaCompra = trim($_POST['fecha_compra'] ?? '');
$idProveedor = isset($_POST['id_proveedor']) ? (int) $_POST['id_proveedor'] : 0;
$idUsuario = (int) ($_SESSION['usuario_id'] ?? 0);
$items = $_POST['items'] ?? [];

$_SESSION['compra_old'] = [
    'id_negocio' => $idNegocio,
    'fecha_compra' => $fechaCompra,
    'id_proveedor' => $idProveedor,
    'items' => $items,
];

if (!fechaCompraValida($fechaCompra) || $idProveedor <= 0 || $idUsuario <= 0) {
    $_SESSION['compra_error'] = 'Debes completar la información principal de la compra.';
    header('Location: ' . BASE_URL . '/modules/compras/form.php');
    exit;
}

if (!is_array($items) || count($items) === 0) {
    $_SESSION['compra_error'] = 'Debes agregar al menos un producto a la compra.';
    header('Location: ' . BASE_URL . '/modules/compras/form.php');
    exit;
}

$itemsLimpios = [];

foreach ($items as $item) {
    $idProducto = isset($item['id_producto']) ? (int) $item['id_producto'] : 0;
    $codigoLote = trim($item['codigo_lote'] ?? '');
    $fechaVencimiento = trim($item['fecha_vencimiento'] ?? '');
    $costoUnitario = trim($item['costo_unitario'] ?? '');
    $cantidad = trim($item['cantidad'] ?? '');

    $estaVacio =
        $idProducto <= 0 &&
        $codigoLote === '' &&
        $fechaVencimiento === '' &&
        $costoUnitario === '' &&
        $cantidad === '';

    if ($estaVacio) {
        continue;
    }

    if (
        $idProducto <= 0 ||
        strlen($codigoLote) > 50 ||
        $fechaVencimiento === '' ||
        $costoUnitario === '' ||
        $cantidad === ''
    ) {
        $_SESSION['compra_error'] = 'Todos los productos de la compra deben tener sus campos completos.';
        header('Location: ' . BASE_URL . '/modules/compras/form.php');
        exit;
    }

    if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $costoUnitario)) {
        $_SESSION['compra_error'] = 'Uno de los costos unitarios no es válido.';
        header('Location: ' . BASE_URL . '/modules/compras/form.php');
        exit;
    }

    if (filter_var($cantidad, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]) === false) {
        $_SESSION['compra_error'] = 'Una de las cantidades no es válida.';
        header('Location: ' . BASE_URL . '/modules/compras/form.php');
        exit;
    }

    if (!fechaCompraValida($fechaVencimiento) || $fechaVencimiento < $fechaCompra) {
        $_SESSION['compra_error'] = 'Una fecha de vencimiento no puede ser anterior a la fecha de compra.';
        header('Location: ' . BASE_URL . '/modules/compras/form.php');
        exit;
    }

    $itemsLimpios[] = [
        'id_producto' => $idProducto,
        'codigo_lote' => $codigoLote === '' ? null : $codigoLote,
        'fecha_vencimiento' => $fechaVencimiento,
        'costo_unitario' => (float) $costoUnitario,
        'cantidad' => (int) $cantidad,
        'subtotal' => (float) $costoUnitario * (int) $cantidad,
    ];
}

if (count($itemsLimpios) === 0) {
    $_SESSION['compra_error'] = 'Debes agregar al menos un producto válido a la compra.';
    header('Location: ' . BASE_URL . '/modules/compras/form.php');
    exit;
}

try {
    $pdo = getPDO();
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("SELECT id_proveedor FROM proveedor WHERE id_proveedor = :id_proveedor LIMIT 1");
    $stmt->execute(['id_proveedor' => $idProveedor]);
    if (!$stmt->fetch()) {
        throw new Exception('Proveedor no válido.');
    }

    $totalCompra = 0;
    foreach ($itemsLimpios as $item) {
        $totalCompra += $item['subtotal'];
    }

    $sqlCompra = "INSERT INTO compra (
                    fecha_compra,
                    id_proveedor,
                    id_usuario,
                    total_compra, id_negocio
                 ) VALUES (
                    :fecha_compra,
                    :id_proveedor,
                    :id_usuario,
                    :total_compra, :id_negocio
                 )";

    $stmt = $pdo->prepare($sqlCompra);
    $stmt->execute([
        'fecha_compra' => $fechaCompra,
        'id_proveedor' => $idProveedor,
        'id_usuario' => $idUsuario,
        'total_compra' => $totalCompra,
        'id_negocio' => $idNegocio,
    ]);

    $idCompra = (int) $pdo->lastInsertId();

    foreach ($itemsLimpios as $item) {
        $stmt = $pdo->prepare("
            SELECT id_producto
            FROM producto
            WHERE id_producto = :id_producto
              AND activo = 1 AND id_negocio = :id_negocio
            LIMIT 1
        ");
        $stmt->execute(['id_producto' => $item['id_producto'], 'id_negocio' => $idNegocio]);

        if (!$stmt->fetch()) {
            throw new Exception('Uno de los productos no es válido o está inactivo.');
        }

        $sqlLote = "INSERT INTO lote (
                        codigo_lote,
                        id_producto,
                        fecha_vencimiento,
                        costo_unitario,
                        cantidad_actual,
                        fecha_ingreso
                    ) VALUES (
                        :codigo_lote,
                        :id_producto,
                        :fecha_vencimiento,
                        :costo_unitario,
                        :cantidad_actual,
                        :fecha_ingreso
                    )";

        $stmt = $pdo->prepare($sqlLote);
        $stmt->execute([
            'codigo_lote' => $item['codigo_lote'],
            'id_producto' => $item['id_producto'],
            'fecha_vencimiento' => $item['fecha_vencimiento'],
            'costo_unitario' => $item['costo_unitario'],
            'cantidad_actual' => $item['cantidad'],
            'fecha_ingreso' => $fechaCompra,
        ]);

        $idLote = (int) $pdo->lastInsertId();

        $sqlDetalle = "INSERT INTO detallecompra (
                        id_compra,
                        id_producto,
                        id_lote,
                        cantidad,
                        costo_unitario,
                        subtotal, id_negocio
                      ) VALUES (
                        :id_compra,
                        :id_producto,
                        :id_lote,
                        :cantidad,
                        :costo_unitario,
                        :subtotal, :id_negocio
                      )";

        $stmt = $pdo->prepare($sqlDetalle);
        $stmt->execute([
            'id_compra' => $idCompra,
            'id_producto' => $item['id_producto'],
            'id_lote' => $idLote,
            'cantidad' => $item['cantidad'],
            'costo_unitario' => $item['costo_unitario'],
            'subtotal' => $item['subtotal'],
            'id_negocio' => $idNegocio,
        ]);
    }

    $pdo->commit();

    unset($_SESSION['compra_old']);
    $_SESSION['compra_success'] = 'Compra registrada correctamente.';
    header('Location: ' . BASE_URL . '/modules/compras/index.php');
    exit;

} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Error compra: ' . $e->getMessage());
    if ((string) $e->getCode() === '23000') {
        $_SESSION['compra_error'] = 'Uno de los códigos de lote ya existe. Debes ingresar códigos diferentes.';
    } else {
        $_SESSION['compra_error'] = 'No se pudo registrar la compra.';
    }

    header('Location: ' . BASE_URL . '/modules/compras/form.php');
    exit;
}