<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/permission_check.php';
requirePermission('ventas', 'ver');
$idNegocio = currentBusinessId();
requirePermission('ventas', 'registrar');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . '/modules/ventas/index.php');
    exit;
}

if (!is_string($_POST['csrf_token'] ?? null) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token']) || (string) ($_POST['id_negocio'] ?? '') !== (string) $idNegocio) {
    http_response_code(403);
    exit('Solicitud no válida o negocio cambiado.');
}

$nombreCliente = trim($_POST['nombre_cliente'] ?? '');
$nitCliente = strtoupper(trim($_POST['nit_cliente'] ?? ''));
$metodoPago = trim($_POST['metodo_pago'] ?? 'efectivo');
$productosPost = $_POST['productos'] ?? [];

$descuentoPorcentaje = isset($_POST['descuento_porcentaje']) ? (float) $_POST['descuento_porcentaje'] : 0;
$claveDescuento = trim($_POST['clave_descuento'] ?? '');
$motivoDescuento = trim($_POST['motivo_descuento'] ?? '');

if ($nombreCliente === '') {
    $nombreCliente = 'Consumidor final';
}

if ($nitCliente === '' || $nitCliente === 'CF' || $nitCliente === 'C/F') {
    $nitCliente = null;
}

$metodosPermitidos = ['efectivo', 'tarjeta', 'transferencia'];
if (!in_array($metodoPago, $metodosPermitidos, true)) {
    $metodoPago = 'efectivo';
}

$_SESSION['venta_old'] = [
    'nombre_cliente' => $nombreCliente === 'Consumidor final' ? '' : $nombreCliente,
    'nit_cliente' => $nitCliente ?? '',
    'metodo_pago' => $metodoPago,
    'productos' => $productosPost,
    'descuento_porcentaje' => $descuentoPorcentaje,
    'motivo_descuento' => $motivoDescuento,
];

if (!is_array($productosPost) || empty($productosPost)) {
    $_SESSION['venta_error'] = 'Debes agregar al menos un producto.';
    header('Location: ' . BASE_URL . '/modules/ventas/form.php');
    exit;
}

if ($descuentoPorcentaje < 0) {
    $_SESSION['venta_error'] = 'El descuento no puede ser negativo.';
    header('Location: ' . BASE_URL . '/modules/ventas/form.php');
    exit;
}

$maxDescuento = defined('MAX_DESCUENTO_PORCENTAJE') ? (float) MAX_DESCUENTO_PORCENTAJE : 20;

if ($descuentoPorcentaje > $maxDescuento) {
    $_SESSION['venta_error'] = 'El descuento no puede ser mayor al ' . $maxDescuento . '%.';
    header('Location: ' . BASE_URL . '/modules/ventas/form.php');
    exit;
}

if ($descuentoPorcentaje > 0) {
    requirePermission('ventas', 'aplicar_descuento');
    $claveCorrecta = defined('CLAVE_DESCUENTO') ? CLAVE_DESCUENTO : 'NIKTE2026';

    if ($claveDescuento !== $claveCorrecta) {
        $_SESSION['venta_error'] = 'La clave de autorización del descuento no es correcta.';
        header('Location: ' . BASE_URL . '/modules/ventas/form.php');
        exit;
    }

    if ($motivoDescuento === '') {
        $_SESSION['venta_error'] = 'Debes ingresar el motivo del descuento.';
        header('Location: ' . BASE_URL . '/modules/ventas/form.php');
        exit;
    }
} else {
    $descuentoPorcentaje = 0;
    $motivoDescuento = null;
}

$productosAgrupados = [];

foreach ($productosPost as $item) {
    $idProducto = (int) ($item['id_producto'] ?? 0);
    $cantidad = (int) ($item['cantidad'] ?? 0);

    if ($idProducto <= 0 || $cantidad <= 0) {
        $_SESSION['venta_error'] = 'Uno de los productos enviados no es válido.';
        header('Location: ' . BASE_URL . '/modules/ventas/form.php');
        exit;
    }

    if (!isset($productosAgrupados[$idProducto])) {
        $productosAgrupados[$idProducto] = 0;
    }

    $productosAgrupados[$idProducto] += $cantidad;
}

try {
    $pdo = getPDO();
    $pdo->beginTransaction();

            if ($nitCliente !== null) {
            $stmtCliente = $pdo->prepare("
                SELECT id_cliente
                FROM cliente
                WHERE nit = :nit
                LIMIT 1
            ");

            $stmtCliente->execute([
                'nit' => $nitCliente,
            ]);
        } else {
            $stmtCliente = $pdo->prepare("
                SELECT id_cliente
                FROM cliente
                WHERE nombre = :nombre
                LIMIT 1
            ");

            $stmtCliente->execute([
                'nombre' => $nombreCliente,
            ]);
        }

        $clienteExistente = $stmtCliente->fetch();

        if ($clienteExistente) {
            $idCliente = (int) $clienteExistente['id_cliente'];

            $stmtActualizarCliente = $pdo->prepare("
                UPDATE cliente
                SET
                    nombre = :nombre,
                    nit = CASE
                        WHEN :nit_presente IS NOT NULL THEN :nit
                        ELSE nit
                    END
                WHERE id_cliente = :id_cliente
            ");

            if (hasPermission('clientes', 'editar')) $stmtActualizarCliente->execute([
                'nombre' => $nombreCliente,
                'nit_presente' => $nitCliente,
                'nit' => $nitCliente,
                'id_cliente' => $idCliente,
            ]);
        } else {
            $stmtNuevoCliente = $pdo->prepare("
                INSERT INTO cliente (nombre, nit)
                VALUES (:nombre, :nit)
            ");

            $stmtNuevoCliente->execute([
                'nombre' => $nombreCliente,
                'nit' => $nitCliente,
            ]);

            $idCliente = (int) $pdo->lastInsertId();
        }

    $detallesFinales = [];
    $subtotalVenta = 0;

    ksort($productosAgrupados);
    foreach ($productosAgrupados as $idProducto => $cantidadSolicitada) {
        $stmtProducto = $pdo->prepare("
            SELECT id_producto, nombre, precio_venta, activo
            FROM producto
            WHERE id_producto = :id_producto AND id_negocio = :id_negocio
            LIMIT 1 FOR UPDATE
        ");
        $stmtProducto->execute(['id_producto' => $idProducto, 'id_negocio' => $idNegocio]);
        $producto = $stmtProducto->fetch();

        if (!$producto || (int) $producto['activo'] !== 1) {
            throw new Exception('Uno de los productos no existe o está inactivo.');
        }

        $precioUnitario = (float) $producto['precio_venta'];

        $stmtStock = $pdo->prepare("
            SELECT COALESCE(SUM(cantidad_actual), 0) AS stock_disponible
            FROM lote
            WHERE id_producto = :id_producto
              AND cantidad_actual > 0
              AND fecha_vencimiento >= CURDATE()
        ");
        $stmtStock->execute(['id_producto' => $idProducto]);
        $stockDisponible = (int) $stmtStock->fetchColumn();

        if ($stockDisponible < $cantidadSolicitada) {
            throw new Exception('Stock insuficiente para: ' . $producto['nombre'] . '. Disponible: ' . $stockDisponible);
        }

        $stmtLotes = $pdo->prepare("
            SELECT id_lote, codigo_lote, cantidad_actual, costo_unitario
            FROM lote
            WHERE id_producto = :id_producto
              AND cantidad_actual > 0
              AND fecha_vencimiento >= CURDATE()
            ORDER BY fecha_vencimiento ASC, id_lote ASC
            FOR UPDATE
        ");
        $stmtLotes->execute(['id_producto' => $idProducto]);
        $lotes = $stmtLotes->fetchAll();

        $cantidadPendiente = $cantidadSolicitada;

        foreach ($lotes as $lote) {
            if ($cantidadPendiente <= 0) {
                break;
            }

            $disponibleLote = (int) $lote['cantidad_actual'];
            $cantidadTomada = min($cantidadPendiente, $disponibleLote);

            if ($cantidadTomada <= 0) {
                continue;
            }

            $costoUnitario = (float) $lote['costo_unitario'];
            $subtotal = $cantidadTomada * $precioUnitario;

            $descuentoDetalle = $subtotal * ($descuentoPorcentaje / 100);
            $gananciaTotal = (($precioUnitario - $costoUnitario) * $cantidadTomada) - $descuentoDetalle;
            $gananciaUnitaria = $cantidadTomada > 0 ? $gananciaTotal / $cantidadTomada : 0;

            $subtotalVenta += $subtotal;

            $detallesFinales[] = [
                'id_producto' => $idProducto,
                'id_lote' => (int) $lote['id_lote'],
                'cantidad' => $cantidadTomada,
                'precio_unitario' => $precioUnitario,
                'costo_unitario' => $costoUnitario,
                'ganancia_unitaria' => $gananciaUnitaria,
                'ganancia_total' => $gananciaTotal,
                'subtotal' => $subtotal,
            ];

            $cantidadPendiente -= $cantidadTomada;
        }

        if ($cantidadPendiente > 0) {
            throw new Exception('No se pudo completar la salida del producto: ' . $producto['nombre']);
        }
    }

    $descuentoMonto = round($subtotalVenta * ($descuentoPorcentaje / 100), 2);
    $totalVenta = round($subtotalVenta - $descuentoMonto, 2);

    if ($totalVenta < 0) {
        throw new Exception('El total de la venta no puede ser negativo.');
    }

    $stmtVenta = $pdo->prepare("
        INSERT INTO venta (
            fecha_venta,
            id_usuario,
            id_cliente,
            metodo_pago,
            subtotal_venta,
            descuento_porcentaje,
            descuento_monto,
            motivo_descuento,
            total_venta, id_negocio
        ) VALUES (
            NOW(),
            :id_usuario,
            :id_cliente,
            :metodo_pago,
            :subtotal_venta,
            :descuento_porcentaje,
            :descuento_monto,
            :motivo_descuento,
            :total_venta, :id_negocio
        )
    ");

    $stmtVenta->execute([
        'id_usuario' => (int) $_SESSION['usuario_id'],
        'id_cliente' => $idCliente,
        'metodo_pago' => $metodoPago,
        'subtotal_venta' => $subtotalVenta,
        'descuento_porcentaje' => $descuentoPorcentaje,
        'descuento_monto' => $descuentoMonto,
        'motivo_descuento' => $motivoDescuento,
        'total_venta' => $totalVenta,
        'id_negocio' => $idNegocio,
    ]);

    $idVenta = (int) $pdo->lastInsertId();

    foreach ($detallesFinales as $detalle) {
        $stmtDetalle = $pdo->prepare("
            INSERT INTO detalleventa (
                id_venta,
                id_producto,
                id_lote,
                cantidad,
                precio_unitario,
                costo_unitario,
                ganancia_unitaria,
                ganancia_total,
                subtotal, id_negocio
            ) VALUES (
                :id_venta,
                :id_producto,
                :id_lote,
                :cantidad,
                :precio_unitario,
                :costo_unitario,
                :ganancia_unitaria,
                :ganancia_total,
                :subtotal, :id_negocio
            )
        ");

        $stmtDetalle->execute([
            'id_venta' => $idVenta,
            'id_producto' => $detalle['id_producto'],
            'id_lote' => $detalle['id_lote'],
            'cantidad' => $detalle['cantidad'],
            'precio_unitario' => $detalle['precio_unitario'],
            'costo_unitario' => $detalle['costo_unitario'],
            'ganancia_unitaria' => $detalle['ganancia_unitaria'],
            'ganancia_total' => $detalle['ganancia_total'],
            'subtotal' => $detalle['subtotal'],
            'id_negocio' => $idNegocio,
        ]);

        $stmtStockUpdate = $pdo->prepare("
            UPDATE lote
            SET cantidad_actual = cantidad_actual - :cantidad
            WHERE id_lote = :id_lote AND id_producto = :id_producto AND cantidad_actual >= :cantidad_minima AND fecha_vencimiento >= CURDATE()
        ");

        $stmtStockUpdate->execute([
            'cantidad' => $detalle['cantidad'],
            'id_lote' => $detalle['id_lote'],
            'id_producto' => $detalle['id_producto'],
            'cantidad_minima' => $detalle['cantidad'],
        ]);
        if ($stmtStockUpdate->rowCount() !== 1) { throw new Exception('Existencias cambiaron; intenta nuevamente.'); }
    }

    $pdo->commit();

    unset($_SESSION['venta_old']);
    $_SESSION['venta_success'] = 'Venta registrada correctamente.';
    header('Location: ' . BASE_URL . '/modules/ventas/show.php?id=' . $idVenta);
    exit;

} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Error de venta: ' . $e->getMessage());
    $_SESSION['venta_error'] = $e instanceof PDOException ? 'No se pudo registrar la venta.' : $e->getMessage();
    header('Location: ' . BASE_URL . '/modules/ventas/form.php');
    exit;
}