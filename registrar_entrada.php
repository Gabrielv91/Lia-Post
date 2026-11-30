<?php
session_start();

if (!isset($_SESSION['usuario_id']) || ($_SESSION['usuario_rol'] != 'admin' && $_SESSION['usuario_rol'] != 'almacenista') || !isset($_SESSION['id_negocio'])) {
    die("Error de seguridad: Acceso denegado.");
}

require_once 'conexion.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$id_negocio = intval($_SESSION['id_negocio']);

// Auto-parche de tablas para lotes y kardex
$conexion->query("CREATE TABLE IF NOT EXISTS lotes_productos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    id_negocio INT NOT NULL DEFAULT 1,
    producto_id INT NOT NULL,
    cantidad DECIMAL(10,3) NOT NULL DEFAULT 0.000,
    fecha_vencimiento DATE NULL,
    fecha_ingreso DATETIME DEFAULT CURRENT_TIMESTAMP,
    observacion VARCHAR(255) NULL,
    INDEX idx_lote_fefo (id_negocio, producto_id, cantidad, fecha_vencimiento)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$cols_mov = [
    'motivo' => "VARCHAR(100) NULL",
    'stock_anterior' => "DECIMAL(10,3) NULL",
    'stock_nuevo' => "DECIMAL(10,3) NULL",
    'fecha_vencimiento' => "DATE NULL"
];
foreach ($cols_mov as $col => $def) {
    $chk = $conexion->query("SHOW COLUMNS FROM movimientos_inventario LIKE '$col'");
    if ($chk && $chk->num_rows == 0) {
        $conexion->query("ALTER TABLE movimientos_inventario ADD $col $def");
    }
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $producto_id = intval($_POST['producto_id'] ?? 0);
    $cantidad = floatval($_POST['cantidad'] ?? 0);
    $fecha_vencimiento = !empty($_POST['fecha_vencimiento']) ? trim($_POST['fecha_vencimiento']) : null;
    $observacion = trim($_POST['observacion'] ?? '');
    $usuario_id = intval($_SESSION['usuario_id']);

    if ($producto_id <= 0 || $cantidad <= 0) {
        die("Error: Datos inválidos.");
    }

    try {
        $conexion->begin_transaction();

        $stmt_check = $conexion->prepare("SELECT stock, fecha_vencimiento FROM productos WHERE id = ? AND id_negocio = ? FOR UPDATE");
        $stmt_check->bind_param("ii", $producto_id, $id_negocio);
        $stmt_check->execute();
        $resultado = $stmt_check->get_result();
        $fila = $resultado->fetch_assoc();
        $stmt_check->close();

        if (!$fila) {
            throw new Exception("Producto no encontrado.");
        }

        $stock_anterior = floatval($fila['stock']);
        $nuevo_stock = round($stock_anterior + $cantidad, 3);

        // Si el producto tenía stock previo sin lotes registrados, migrarlo como lote base
        if ($stock_anterior > 0) {
            $stmt_chk_lote = $conexion->prepare("SELECT COUNT(*) as c FROM lotes_productos WHERE producto_id = ? AND id_negocio = ? AND cantidad > 0");
            $stmt_chk_lote->bind_param("ii", $producto_id, $id_negocio);
            $stmt_chk_lote->execute();
            $cant_lotes = intval($stmt_chk_lote->get_result()->fetch_assoc()['c']);
            $stmt_chk_lote->close();

            if ($cant_lotes === 0) {
                $fv_base = !empty($fila['fecha_vencimiento']) ? $fila['fecha_vencimiento'] : null;
                $obs_base = 'Stock previo (Lote inicial)';
                $stmt_base = $conexion->prepare("INSERT INTO lotes_productos (id_negocio, producto_id, cantidad, fecha_vencimiento, observacion) VALUES (?, ?, ?, ?, ?)");
                $stmt_base->bind_param("iidss", $id_negocio, $producto_id, $stock_anterior, $fv_base, $obs_base);
                $stmt_base->execute();
                $stmt_base->close();
            }
        }

        // Registrar el nuevo lote con su fecha de vencimiento
        $stmt_lote = $conexion->prepare("INSERT INTO lotes_productos (id_negocio, producto_id, cantidad, fecha_vencimiento, observacion) VALUES (?, ?, ?, ?, ?)");
        $stmt_lote->bind_param("iidss", $id_negocio, $producto_id, $cantidad, $fecha_vencimiento, $observacion);
        $stmt_lote->execute();
        $stmt_lote->close();

        // Actualizar stock total en productos
        $stmt_stock = $conexion->prepare("UPDATE productos SET stock = ? WHERE id = ? AND id_negocio = ?");
        $stmt_stock->bind_param("dii", $nuevo_stock, $producto_id, $id_negocio);
        $stmt_stock->execute();
        $stmt_stock->close();

        // Sincronizar fecha_vencimiento principal al lote activo más próximo a vencer
        $stmt_min = $conexion->prepare("SELECT MIN(fecha_vencimiento) as prox_vence FROM lotes_productos WHERE id_negocio = ? AND producto_id = ? AND cantidad > 0 AND fecha_vencimiento IS NOT NULL");
        $stmt_min->bind_param("ii", $id_negocio, $producto_id);
        $stmt_min->execute();
        $prox_vence = $stmt_min->get_result()->fetch_assoc()['prox_vence'] ?? null;
        $stmt_min->close();

        if ($prox_vence !== null) {
            $stmt_fv = $conexion->prepare("UPDATE productos SET fecha_vencimiento = ? WHERE id = ? AND id_negocio = ?");
            $stmt_fv->bind_param("sii", $prox_vence, $producto_id, $id_negocio);
            $stmt_fv->execute();
            $stmt_fv->close();
        }

        // Registrar movimiento en Kardex
        $motivo = 'Entrada de mercancía';
        $stmt_movimiento = $conexion->prepare("INSERT INTO movimientos_inventario (id_negocio, producto_id, usuario_id, tipo_movimiento, cantidad, observacion, motivo, stock_anterior, stock_nuevo, fecha_vencimiento) VALUES (?, ?, ?, 'entrada', ?, ?, ?, ?, ?, ?)");
        $stmt_movimiento->bind_param("iiidssdds", $id_negocio, $producto_id, $usuario_id, $cantidad, $observacion, $motivo, $stock_anterior, $nuevo_stock, $fecha_vencimiento);
        $stmt_movimiento->execute();
        $stmt_movimiento->close();

        $conexion->commit();
        header("Location: productos.php?msg=entrada_ok");
        exit;

    } catch (Exception $e) {
        $conexion->rollback();
        die("Error crítico al procesar la entrada: " . $e->getMessage());
    }
}
?>