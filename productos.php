<?php
// 1. SEGURIDAD DE SESIÓN Y ROLES
session_start();
if (!isset($_SESSION['usuario_id']) || ($_SESSION['usuario_rol'] != 'admin' && $_SESSION['usuario_rol'] != 'almacenista') || !isset($_SESSION['id_negocio'])) {
    header("Location: index.php");
    exit;
}

require_once 'conexion.php';
$mensaje = '';
$tab_activa = isset($_GET['tab']) ? $_GET['tab'] : 'inventario';
$id_negocio = intval($_SESSION['id_negocio']);
$usuario_id_sesion = intval($_SESSION['usuario_id']);

// =========================================================================
// 2. AUTO-PARCHE DE BASE DE DATOS (LOTES Y KARDEX)
// =========================================================================
$conexion->query("CREATE TABLE IF NOT EXISTS familias (
    id INT AUTO_INCREMENT PRIMARY KEY,
    id_negocio INT NOT NULL DEFAULT 1,
    nombre VARCHAR(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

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

$conexion->query("CREATE TABLE IF NOT EXISTS movimientos_inventario (
    id INT AUTO_INCREMENT PRIMARY KEY,
    id_negocio INT NOT NULL DEFAULT 1,
    producto_id INT NOT NULL,
    usuario_id INT NULL,
    tipo_movimiento VARCHAR(50) NOT NULL,
    cantidad DECIMAL(10,3) NOT NULL DEFAULT 0.000,
    observacion VARCHAR(255) NULL,
    fecha DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Asegurar que tipo_movimiento acepte 'ajuste_salida' y 'ajuste_entrada' (si antes era ENUM)
$conexion->query("ALTER TABLE movimientos_inventario MODIFY COLUMN tipo_movimiento VARCHAR(50) NOT NULL");

$cols_mov = [
    'motivo' => "VARCHAR(100) NULL",
    'stock_anterior' => "DECIMAL(10,3) NULL",
    'stock_nuevo' => "DECIMAL(10,3) NULL",
    'fecha_vencimiento' => "DATE NULL",
    'fecha' => "DATETIME DEFAULT CURRENT_TIMESTAMP"
];
foreach ($cols_mov as $col => $def) {
    $chk = $conexion->query("SHOW COLUMNS FROM movimientos_inventario LIKE '$col'");
    if ($chk && $chk->num_rows == 0) {
        $conexion->query("ALTER TABLE movimientos_inventario ADD $col $def");
    }
}

$columnas_nuevas = [
    'familia_id' => "INT NULL",
    'stock_minimo' => "DECIMAL(10,2) NOT NULL DEFAULT 5.00",
    'fecha_vencimiento' => "DATE NULL",
    'proveedor_id' => "INT NULL",
    'precio_mayor_bcv' => "DECIMAL(10,2) NOT NULL DEFAULT 0.00",
    'precio_efectivo_detal' => "DECIMAL(10,2) NOT NULL DEFAULT 0.00",
    'precio_efectivo_mayor' => "DECIMAL(10,2) NOT NULL DEFAULT 0.00",
    'precio_costo' => "DECIMAL(10,2) NOT NULL DEFAULT 0.00",
    'imagen' => "VARCHAR(255) NULL"
];
foreach ($columnas_nuevas as $columna => $definicion) {
    $check = $conexion->query("SHOW COLUMNS FROM productos LIKE '$columna'");
    if ($check && $check->num_rows == 0) {
        $conexion->query("ALTER TABLE productos ADD $columna $definicion");
    }
}

$conexion->query("CREATE TABLE IF NOT EXISTS combo_detalles (
    id INT AUTO_INCREMENT PRIMARY KEY,
    id_negocio INT NOT NULL DEFAULT 1,
    combo_id INT NOT NULL,
    producto_id INT NOT NULL,
    cantidad DECIMAL(10,3) NOT NULL,
    FOREIGN KEY (combo_id) REFERENCES productos(id) ON DELETE CASCADE,
    FOREIGN KEY (producto_id) REFERENCES productos(id) ON DELETE CASCADE
)");

// Datos del negocio (Nombre y Tasa Multi-Tenant)
$nombre_mi_negocio = 'Lia POS';
$tasa = 36.50;
$q_tasa_neg = $conexion->query("SELECT nombre, tasa_dia FROM negocios WHERE id = $id_negocio LIMIT 1");
if ($q_tasa_neg && $q_tasa_neg->num_rows > 0) {
    $ft = $q_tasa_neg->fetch_assoc();
    if (!empty($ft['nombre'])) $nombre_mi_negocio = $ft['nombre'];
    if (floatval($ft['tasa_dia']) > 0) $tasa = floatval($ft['tasa_dia']);
} else {
    $q_tasa_old = $conexion->query("SELECT tasa_dia FROM configuracion ORDER BY id DESC LIMIT 1");
    if ($q_tasa_old && $q_tasa_old->num_rows > 0) $tasa = floatval($q_tasa_old->fetch_assoc()['tasa_dia']);
}

// =========================================================================
// 2.5 EXPORTAR LIBROS A EXCEL (.xls)
// =========================================================================
$libro_inicio = $_GET['libro_inicio'] ?? date('Y-m-01');
$libro_fin    = $_GET['libro_fin'] ?? date('Y-m-d');
$dt_l_ini = $conexion->real_escape_string($libro_inicio . ' 00:00:00');
$dt_l_fin = $conexion->real_escape_string($libro_fin . ' 23:59:59');

if (isset($_GET['exportar_excel']) && $_GET['exportar_excel'] == '1') {
    $q_ex_ventas = $conexion->query("
        SELECT p.codigo_barras, p.nombre as prod_nombre, p.tipo_unidad,
               SUM(dv.cantidad) as total_vendido, SUM(dv.subtotal) as total_usd
        FROM detalle_ventas dv
        JOIN ventas v ON dv.venta_id = v.id AND v.id_negocio = $id_negocio
        JOIN productos p ON dv.producto_id = p.id
        WHERE dv.id_negocio = $id_negocio AND v.fecha >= '$dt_l_ini' AND v.fecha <= '$dt_l_fin'
        GROUP BY p.id, p.codigo_barras, p.nombre, p.tipo_unidad
        ORDER BY total_vendido DESC
    ");
    $q_ex_mermas = $conexion->query("
        SELECT m.*, p.nombre as prod_nombre, p.tipo_unidad, p.precio_costo, u.nombre as usuario_nombre
        FROM movimientos_inventario m
        JOIN productos p ON m.producto_id = p.id
        LEFT JOIN usuarios u ON m.usuario_id = u.id
        WHERE m.id_negocio = $id_negocio AND m.tipo_movimiento IN ('ajuste_salida', 'ajuste_entrada', 'salida')
          AND m.fecha >= '$dt_l_ini' AND m.fecha <= '$dt_l_fin'
        ORDER BY m.fecha DESC
    ");
    $q_ex_entradas = $conexion->query("
        SELECT m.*, p.nombre as prod_nombre, p.tipo_unidad, u.nombre as usuario_nombre
        FROM movimientos_inventario m
        JOIN productos p ON m.producto_id = p.id
        LEFT JOIN usuarios u ON m.usuario_id = u.id
        WHERE m.id_negocio = $id_negocio AND m.tipo_movimiento = 'entrada'
          AND m.fecha >= '$dt_l_ini' AND m.fecha <= '$dt_l_fin'
        ORDER BY m.fecha DESC
    ");

    header("Content-Type: application/vnd.ms-excel; charset=UTF-8");
    header("Content-Disposition: attachment; filename=Libros_Inventario_{$libro_inicio}_al_{$libro_fin}.xls");
    header("Pragma: no-cache");
    header("Expires: 0");
    echo "\xEF\xBB\xBF";
    ?>
    <html><head><meta charset="UTF-8"><style>
        table { border-collapse: collapse; width: 100%; margin-bottom: 20px; font-family: Arial, sans-serif; font-size: 12px; }
        th, td { border: 1px solid #94a3b8; padding: 6px; text-align: left; }
        .titulo { font-size: 16px; font-weight: bold; color: #1e3a8a; }
        .sub { font-size: 12px; color: #475569; margin-bottom: 12px; }
        .th-v { background: #1e3a8a; color: #ffffff; }
        .th-m { background: #991b1b; color: #ffffff; }
        .th-e { background: #065f46; color: #ffffff; }
        .tot { background: #f1f5f9; font-weight: bold; }
    </style></head><body>
    <div class="titulo">LIBROS DE INVENTARIO (KARDEX) - <?php echo htmlspecialchars($nombre_mi_negocio); ?></div>
    <div class="sub">Período: <?php echo date('d/m/Y', strtotime($libro_inicio)) . ' al ' . date('d/m/Y', strtotime($libro_fin)); ?> | Generado: <?php echo date('d/m/Y h:i A'); ?></div>

    <h3>1. LIBRO DE SALIDAS POR VENTAS (RESUMEN POR PRODUCTO)</h3>
    <table>
        <tr><th class="th-v">Código</th><th class="th-v">Producto</th><th class="th-v">Cantidad Vendida</th><th class="th-v">Unidad</th><th class="th-v">Total Facturado ($)</th></tr>
        <?php $sum_v_usd = 0; if ($q_ex_ventas && $q_ex_ventas->num_rows > 0): while ($lv = $q_ex_ventas->fetch_assoc()): $sum_v_usd += floatval($lv['total_usd']); ?>
            <tr>
                <td><?php echo htmlspecialchars($lv['codigo_barras']); ?></td>
                <td><?php echo htmlspecialchars($lv['prod_nombre']); ?></td>
                <td><?php echo number_format(floatval($lv['total_vendido']), 2, '.', ''); ?></td>
                <td><?php echo strtoupper($lv['tipo_unidad']); ?></td>
                <td><?php echo number_format(floatval($lv['total_usd']), 2, '.', ''); ?></td>
            </tr>
        <?php endwhile; else: ?>
            <tr><td colspan="5">Sin ventas en este período.</td></tr>
        <?php endif; ?>
        <tr class="tot"><td colspan="4">TOTAL FACTURADO EN VENTAS ($)</td><td><?php echo number_format($sum_v_usd, 2, '.', ''); ?></td></tr>
    </table>

    <h3>2. LIBRO DE MERMAS Y AJUSTES MANUALES</h3>
    <table>
        <tr><th class="th-m">Fecha / Hora</th><th class="th-m">Producto</th><th class="th-m">Cambio</th><th class="th-m">Stock Ant -> Nuevo</th><th class="th-m">Motivo</th><th class="th-m">Reseña</th><th class="th-m">Impacto Costo ($)</th><th class="th-m">Usuario</th></tr>
        <?php $sum_m_usd = 0; if ($q_ex_mermas && $q_ex_mermas->num_rows > 0): while ($lm = $q_ex_mermas->fetch_assoc()):
            $es_sal = ($lm['tipo_movimiento'] !== 'ajuste_entrada');
            $imp = floatval($lm['cantidad']) * floatval($lm['precio_costo']) * ($es_sal ? -1 : 1);
            $sum_m_usd += $imp;
        ?>
            <tr>
                <td><?php echo date('d/m/Y h:i A', strtotime($lm['fecha'])); ?></td>
                <td><?php echo htmlspecialchars($lm['prod_nombre']); ?></td>
                <td><?php echo ($es_sal ? '-' : '+') . floatval($lm['cantidad']) . ' ' . strtoupper($lm['tipo_unidad']); ?></td>
                <td><?php echo ($lm['stock_anterior'] !== null) ? floatval($lm['stock_anterior']) . ' -> ' . floatval($lm['stock_nuevo']) : '-'; ?></td>
                <td><?php echo htmlspecialchars($lm['motivo'] ?: 'Ajuste manual'); ?></td>
                <td><?php echo htmlspecialchars($lm['observacion'] ?: '-'); ?></td>
                <td><?php echo number_format($imp, 2, '.', ''); ?></td>
                <td><?php echo htmlspecialchars($lm['usuario_nombre'] ?: 'Sistema'); ?></td>
            </tr>
        <?php endwhile; else: ?>
            <tr><td colspan="8">Sin mermas ni ajustes en este período.</td></tr>
        <?php endif; ?>
        <tr class="tot"><td colspan="6">IMPACTO NETO EN COSTO ($)</td><td colspan="2"><?php echo number_format($sum_m_usd, 2, '.', ''); ?></td></tr>
    </table>

    <h3>3. LIBRO DE ENTRADAS DE MERCANCÍA / LOTES</h3>
    <table>
        <tr><th class="th-e">Fecha / Hora</th><th class="th-e">Producto</th><th class="th-e">Cantidad</th><th class="th-e">Vencimiento Lote</th><th class="th-e">Observación</th><th class="th-e">Usuario</th></tr>
        <?php if ($q_ex_entradas && $q_ex_entradas->num_rows > 0): while ($le = $q_ex_entradas->fetch_assoc()): ?>
            <tr>
                <td><?php echo date('d/m/Y h:i A', strtotime($le['fecha'])); ?></td>
                <td><?php echo htmlspecialchars($le['prod_nombre']); ?></td>
                <td>+<?php echo floatval($le['cantidad']) . ' ' . strtoupper($le['tipo_unidad']); ?></td>
                <td><?php echo !empty($le['fecha_vencimiento']) ? date('d/m/Y', strtotime($le['fecha_vencimiento'])) : '-'; ?></td>
                <td><?php echo htmlspecialchars($le['observacion'] ?: '-'); ?></td>
                <td><?php echo htmlspecialchars($le['usuario_nombre'] ?: 'Sistema'); ?></td>
            </tr>
        <?php endwhile; else: ?>
            <tr><td colspan="6">Sin entradas en este período.</td></tr>
        <?php endif; ?>
    </table>
    </body></html>
    <?php
    exit;
}

function subirImagenProducto($input_name) {
    if (isset($_FILES[$input_name]) && $_FILES[$input_name]['error'] === UPLOAD_ERR_OK) {
        $dir = 'img/productos/';
        if (!is_dir($dir)) mkdir($dir, 0777, true);
        $ext = strtolower(pathinfo($_FILES[$input_name]['name'], PATHINFO_EXTENSION));
        $permitidos = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
        if (in_array($ext, $permitidos)) {
            $nombre_archivo = 'prod_' . time() . '_' . rand(1000, 9999) . '.' . $ext;
            $ruta_destino = $dir . $nombre_archivo;
            if (move_uploaded_file($_FILES[$input_name]['tmp_name'], $ruta_destino)) {
                return $ruta_destino;
            }
        }
    }
    return null;
}

function sincronizarFechaVencimientoProducto($conexion, $id_negocio, $prod_id) {
    $stmt_min = $conexion->prepare("SELECT MIN(fecha_vencimiento) as prox_vence FROM lotes_productos WHERE id_negocio = ? AND producto_id = ? AND cantidad > 0 AND fecha_vencimiento IS NOT NULL");
    $stmt_min->bind_param("ii", $id_negocio, $prod_id);
    $stmt_min->execute();
    $prox = $stmt_min->get_result()->fetch_assoc()['prox_vence'] ?? null;
    $stmt_min->close();
    if ($prox !== null) {
        $stmt_fv = $conexion->prepare("UPDATE productos SET fecha_vencimiento = ? WHERE id = ? AND id_negocio = ?");
        $stmt_fv->bind_param("sii", $prox, $prod_id, $id_negocio);
        $stmt_fv->execute();
        $stmt_fv->close();
    }
}

// =========================================================================
// 3. PROCESAR ACCIONES DE FAMILIAS
// =========================================================================
if (isset($_POST['crear_familia_directa'])) {
    $nom_fam = $conexion->real_escape_string(trim($_POST['nombre_familia']));
    if (!empty($nom_fam)) {
        if ($conexion->query("INSERT INTO familias (id_negocio, nombre) VALUES ($id_negocio, '$nom_fam')")) {
            header("Location: productos.php?tab=familias&msg=fam_creada"); exit;
        } else {
            $mensaje = "❌ Error: Esa categoría ya existe.";
        }
    }
}

if (isset($_POST['editar_familia'])) {
    $id_fam = intval($_POST['familia_id_edit']);
    $nom_fam = $conexion->real_escape_string(trim($_POST['nombre_familia']));
    if (!empty($nom_fam)) {
        if ($conexion->query("UPDATE familias SET nombre='$nom_fam' WHERE id=$id_fam AND id_negocio=$id_negocio")) {
            header("Location: productos.php?tab=familias&msg=fam_editada"); exit;
        } else {
            $mensaje = "❌ Error al actualizar categoría: " . $conexion->error;
        }
    }
}

if (isset($_POST['eliminar_familia'])) {
    $id_fam = intval($_POST['familia_id_eliminar']);
    $conexion->query("UPDATE productos SET familia_id = NULL WHERE familia_id = $id_fam AND id_negocio = $id_negocio");
    if ($conexion->query("DELETE FROM familias WHERE id = $id_fam AND id_negocio = $id_negocio")) {
        header("Location: productos.php?tab=familias&msg=fam_eliminada"); exit;
    } else {
        $mensaje = "❌ Error al eliminar la categoría.";
    }
}

// =========================================================================
// 4. PROCESAR ACCIONES DEL INVENTARIO (CON LOTES Y JUSTIFICACIÓN MANUAL)
// =========================================================================
if (isset($_POST['guardar_producto_integrado'])) {
    $codigo = $conexion->real_escape_string($_POST['codigo_barras']);
    $nombre = $conexion->real_escape_string($_POST['nombre']);
    $precio = floatval($_POST['precio_usd']);
    $p_mayor_bcv = floatval($_POST['precio_mayor_bcv']);
    $p_efectivo_detal = floatval($_POST['precio_efectivo_detal']);
    $p_efectivo_mayor = floatval($_POST['precio_efectivo_mayor']);
    $unidad = $conexion->real_escape_string($_POST['tipo_unidad']);
    $stock_inicial = floatval($_POST['stock_inicial']);
    $stock_minimo = floatval($_POST['stock_minimo']);
    $prov_id = !empty($_POST['proveedor_id']) ? intval($_POST['proveedor_id']) : "NULL";
    $fam_id  = !empty($_POST['familia_id']) ? intval($_POST['familia_id']) : "NULL";
    $f_vence_raw = !empty($_POST['fecha_vencimiento']) ? trim($_POST['fecha_vencimiento']) : null;
    $f_vence = $f_vence_raw ? "'" . $conexion->real_escape_string($f_vence_raw) . "'" : "NULL";
    $precio_costo = isset($_POST['precio_costo']) ? floatval($_POST['precio_costo']) : 0.00;

    $ruta_img = subirImagenProducto('imagen_producto');
    $img_sql = $ruta_img ? "'" . $conexion->real_escape_string($ruta_img) . "'" : "NULL";

    $check_code = $conexion->query("SELECT id FROM productos WHERE codigo_barras = '$codigo' AND id_negocio = $id_negocio");
    if ($check_code && $check_code->num_rows > 0) {
        $mensaje = "❌ Error: Ya existe un producto con el código '$codigo'.";
    } else {
        $q_insert = "INSERT INTO productos (id_negocio, codigo_barras, nombre, precio_usd, precio_mayor_bcv, precio_efectivo_detal, precio_efectivo_mayor, tipo_unidad, stock, stock_minimo, proveedor_id, familia_id, fecha_vencimiento, precio_costo, imagen) 
                    VALUES ($id_negocio, '$codigo', '$nombre', $precio, $p_mayor_bcv, $p_efectivo_detal, $p_efectivo_mayor, '$unidad', $stock_inicial, $stock_minimo, $prov_id, $fam_id, $f_vence, $precio_costo, $img_sql)";
        if ($conexion->query($q_insert)) {
            $nuevo_prod_id = $conexion->insert_id;
            if ($stock_inicial > 0) {
                $obs_ini = 'Stock inicial';
                $stmt_l = $conexion->prepare("INSERT INTO lotes_productos (id_negocio, producto_id, cantidad, fecha_vencimiento, observacion) VALUES (?, ?, ?, ?, ?)");
                $stmt_l->bind_param("iidss", $id_negocio, $nuevo_prod_id, $stock_inicial, $f_vence_raw, $obs_ini);
                $stmt_l->execute();
                $stmt_l->close();

                $mot_ini = 'Stock inicial';
                $cero = 0.0;
                $stmt_m = $conexion->prepare("INSERT INTO movimientos_inventario (id_negocio, producto_id, usuario_id, tipo_movimiento, cantidad, observacion, motivo, stock_anterior, stock_nuevo, fecha_vencimiento) VALUES (?, ?, ?, 'entrada', ?, ?, ?, ?, ?, ?)");
                $stmt_m->bind_param("iiidssdds", $id_negocio, $nuevo_prod_id, $usuario_id_sesion, $stock_inicial, $obs_ini, $mot_ini, $cero, $stock_inicial, $f_vence_raw);
                $stmt_m->execute();
                $stmt_m->close();
            }
            header("Location: productos.php?msg=prod_creado"); exit;
        } else {
            $mensaje = "❌ Error al guardar: " . $conexion->error;
        }
    }
}

if (isset($_POST['editar_producto'])) {
    $id_edit = intval($_POST['producto_id_edit']);
    $codigo = $conexion->real_escape_string($_POST['codigo_barras']);
    $nombre = $conexion->real_escape_string($_POST['nombre']);
    $precio = floatval($_POST['precio_usd']);
    $p_mayor_bcv = floatval($_POST['precio_mayor_bcv']);
    $p_efectivo_detal = floatval($_POST['precio_efectivo_detal']);
    $p_efectivo_mayor = floatval($_POST['precio_efectivo_mayor']);
    $unidad = $conexion->real_escape_string($_POST['tipo_unidad']);
    $stock_nuevo = round(floatval($_POST['stock_actual']), 3);
    $stock_minimo = floatval($_POST['stock_minimo']);
    $prov_id = !empty($_POST['proveedor_id']) ? intval($_POST['proveedor_id']) : "NULL";
    $fam_id  = !empty($_POST['familia_id']) ? intval($_POST['familia_id']) : "NULL";
    $f_vence_raw = !empty($_POST['fecha_vencimiento']) ? trim($_POST['fecha_vencimiento']) : null;
    $f_vence = $f_vence_raw ? "'" . $conexion->real_escape_string($f_vence_raw) . "'" : "NULL";
    $precio_costo = isset($_POST['precio_costo']) ? floatval($_POST['precio_costo']) : 0.00;

    $motivo_ajuste = trim($_POST['motivo_ajuste'] ?? '');
    $resena_ajuste = trim($_POST['resena_ajuste'] ?? '');

    $q_ant = $conexion->query("SELECT stock FROM productos WHERE id = $id_edit AND id_negocio = $id_negocio");
    $stock_anterior = ($q_ant && $q_ant->num_rows > 0) ? round(floatval($q_ant->fetch_assoc()['stock']), 3) : 0;
    $diferencia = round($stock_nuevo - $stock_anterior, 3);

    if (abs($diferencia) > 0.0001 && ($motivo_ajuste === '' || $resena_ajuste === '')) {
        $mensaje = "❌ Debes seleccionar un motivo y escribir una reseña para justificar el cambio manual de stock.";
    } else {
        $ruta_img = subirImagenProducto('imagen_producto');
        $sql_img_update = $ruta_img ? ", imagen='" . $conexion->real_escape_string($ruta_img) . "'" : "";

        $check_code = $conexion->query("SELECT id FROM productos WHERE codigo_barras = '$codigo' AND id != $id_edit AND id_negocio = $id_negocio");
        if ($check_code && $check_code->num_rows > 0) {
            $mensaje = "❌ Error: El código '$codigo' ya está siendo usado.";
        } else {
            $q_update = "UPDATE productos SET codigo_barras='$codigo', nombre='$nombre', precio_usd=$precio, precio_mayor_bcv=$p_mayor_bcv, precio_efectivo_detal=$p_efectivo_detal, precio_efectivo_mayor=$p_efectivo_mayor, tipo_unidad='$unidad', stock=$stock_nuevo, stock_minimo=$stock_minimo, proveedor_id=$prov_id, familia_id=$fam_id, fecha_vencimiento=$f_vence, precio_costo=$precio_costo $sql_img_update WHERE id=$id_edit AND id_negocio=$id_negocio";
            if ($conexion->query($q_update)) {
                $error_kardex = '';
                if (abs($diferencia) > 0.0001) {
                    $cant_abs = abs($diferencia);
                    $tipo_mov = ($diferencia < 0) ? 'ajuste_salida' : 'ajuste_entrada';

                    $stmt_m = $conexion->prepare("INSERT INTO movimientos_inventario (id_negocio, producto_id, usuario_id, tipo_movimiento, cantidad, observacion, motivo, stock_anterior, stock_nuevo, fecha_vencimiento) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    if ($stmt_m) {
                        $stmt_m->bind_param("iiisdssdds", $id_negocio, $id_edit, $usuario_id_sesion, $tipo_mov, $cant_abs, $resena_ajuste, $motivo_ajuste, $stock_anterior, $stock_nuevo, $f_vence_raw);
                        if (!$stmt_m->execute()) {
                            $error_kardex = $stmt_m->error;
                        }
                        $stmt_m->close();
                    } else {
                        $error_kardex = $conexion->error;
                    }

                    if ($diferencia < 0) {
                        $rest = $cant_abs;
                        $stmt_l = $conexion->prepare("SELECT id, cantidad FROM lotes_productos WHERE id_negocio = ? AND producto_id = ? AND cantidad > 0 ORDER BY (fecha_vencimiento IS NULL) ASC, fecha_vencimiento ASC, id ASC");
                        $stmt_l->bind_param("ii", $id_negocio, $id_edit);
                        $stmt_l->execute();
                        $res_l = $stmt_l->get_result();
                        while ($rest > 0.0001 && ($lt = $res_l->fetch_assoc())) {
                            $lid = intval($lt['id']);
                            $lcant = floatval($lt['cantidad']);
                            $tomar = min($rest, $lcant);
                            $ncant = round($lcant - $tomar, 3);
                            $stmt_u = $conexion->prepare("UPDATE lotes_productos SET cantidad = ? WHERE id = ? AND id_negocio = ?");
                            $stmt_u->bind_param("dii", $ncant, $lid, $id_negocio);
                            $stmt_u->execute();
                            $stmt_u->close();
                            $rest = round($rest - $tomar, 3);
                        }
                        $stmt_l->close();
                        sincronizarFechaVencimientoProducto($conexion, $id_negocio, $id_edit);
                    } else {
                        $obs_lt = "Ajuste: $motivo_ajuste - $resena_ajuste";
                        $stmt_al = $conexion->prepare("INSERT INTO lotes_productos (id_negocio, producto_id, cantidad, fecha_vencimiento, observacion) VALUES (?, ?, ?, ?, ?)");
                        $stmt_al->bind_param("iidss", $id_negocio, $id_edit, $cant_abs, $f_vence_raw, $obs_lt);
                        $stmt_al->execute();
                        $stmt_al->close();
                        sincronizarFechaVencimientoProducto($conexion, $id_negocio, $id_edit);
                    }
                }

                if ($error_kardex !== '') {
                    $mensaje = "⚠️ Stock actualizado, pero falló el registro en el Libro de Mermas: " . htmlspecialchars($error_kardex);
                } else {
                    header("Location: productos.php?msg=prod_editado"); exit;
                }
            } else {
                $mensaje = "❌ Error al actualizar: " . $conexion->error;
            }
        }
    }
}

if (isset($_POST['eliminar_producto'])) {
    $id_eliminar = intval($_POST['producto_id_eliminar']);
    $check_stock = $conexion->query("SELECT stock, nombre, imagen FROM productos WHERE id = $id_eliminar AND id_negocio = $id_negocio");
    if ($check_stock && $check_stock->num_rows > 0) {
        $prod_data = $check_stock->fetch_assoc();
        if (floatval($prod_data['stock']) > 0) {
            $mensaje = "❌ Acción denegada: Aún tienes inventario.";
        } else {
            try {
                if ($conexion->query("DELETE FROM productos WHERE id = $id_eliminar AND id_negocio = $id_negocio")) {
                    $conexion->query("DELETE FROM lotes_productos WHERE producto_id = $id_eliminar AND id_negocio = $id_negocio");
                    if (!empty($prod_data['imagen']) && file_exists($prod_data['imagen'])) {
                        @unlink($prod_data['imagen']);
                    }
                    $mensaje = "🗑️ Producto eliminado.";
                } else {
                    $mensaje = "❌ Error: Producto amarrado a historial de ventas.";
                }
            } catch (Exception $e) { $mensaje = "❌ Error: Producto amarrado a historial de ventas."; }
        }
    }
}

// =========================================================================
// 5. PROCESAR ACCIONES DE RECETAS Y COMBOS
// =========================================================================
if (isset($_POST['crear_combo_directo'])) {
    $nombre_combo = $conexion->real_escape_string(trim($_POST['nombre_combo']));
    $precio_combo = floatval($_POST['precio_combo']);
    $codigo_combo = 'CMB-' . rand(10000, 99999);
    $ruta_img = subirImagenProducto('imagen_combo');
    $img_sql = $ruta_img ? "'" . $conexion->real_escape_string($ruta_img) . "'" : "NULL";

    $q_insert_combo = "INSERT INTO productos (id_negocio, codigo_barras, nombre, precio_usd, stock, stock_minimo, tipo_unidad, imagen) 
                       VALUES ($id_negocio, '$codigo_combo', 'COMBO: $nombre_combo', $precio_combo, 9999, 0, 'und', $img_sql)";
    if ($conexion->query($q_insert_combo)) {
        header("Location: productos.php?tab=combos&msg=combo_creado"); exit;
    } else {
        $mensaje = "❌ Error al crear el combo: " . $conexion->error;
    }
}

if (isset($_POST['editar_combo_maestro'])) {
    $id_combo = intval($_POST['combo_id_edit']);
    $nombre_combo = $conexion->real_escape_string(trim($_POST['nombre_combo']));
    $precio_combo = floatval($_POST['precio_combo']);
    $nombre_final = 'COMBO: ' . $nombre_combo;
    $ruta_img = subirImagenProducto('imagen_combo');
    $sql_img_update = $ruta_img ? ", imagen='" . $conexion->real_escape_string($ruta_img) . "'" : "";

    if ($conexion->query("UPDATE productos SET nombre='$nombre_final', precio_usd=$precio_combo $sql_img_update WHERE id=$id_combo AND id_negocio=$id_negocio")) {
        header("Location: productos.php?tab=combos&msg=combo_editado"); exit;
    } else {
        $mensaje = "❌ Error al actualizar combo: " . $conexion->error;
    }
}

if (isset($_POST['eliminar_combo_maestro'])) {
    $id_combo = intval($_POST['combo_id_eliminar']);
    $conexion->query("DELETE FROM combo_detalles WHERE combo_id = $id_combo AND id_negocio=$id_negocio");
    try {
        if ($conexion->query("DELETE FROM productos WHERE id = $id_combo AND id_negocio=$id_negocio")) {
            header("Location: productos.php?tab=combos&msg=combo_eliminado"); exit;
        } else {
            header("Location: productos.php?tab=combos&msg=error_eliminar"); exit;
        }
    } catch (Exception $e) {
        header("Location: productos.php?tab=combos&msg=error_eliminar"); exit;
    }
}

if (isset($_POST['agregar_ingrediente'])) {
    $combo_id = intval($_POST['combo_id']);
    $ingrediente_id = intval($_POST['ingrediente_id']);
    $cantidad = floatval($_POST['cantidad_ingrediente']);
    if ($combo_id == $ingrediente_id) {
        $mensaje = "❌ Error: Un combo no puede ser ingrediente de sí mismo.";
    } else {
        if ($conexion->query("INSERT INTO combo_detalles (id_negocio, combo_id, producto_id, cantidad) VALUES ($id_negocio, $combo_id, $ingrediente_id, $cantidad)")) {
            header("Location: productos.php?tab=combos&msg=agregado"); exit;
        } else {
            $mensaje = "❌ Error al agregar ingrediente: " . $conexion->error;
        }
    }
}

if (isset($_GET['eliminar_detalle'])) {
    $id_detalle = intval($_GET['eliminar_detalle']);
    $conexion->query("DELETE FROM combo_detalles WHERE id = $id_detalle AND id_negocio=$id_negocio");
    header("Location: productos.php?tab=combos&msg=eliminado"); exit;
}

if (isset($_GET['msg'])) {
    if ($_GET['msg'] == 'prod_creado') $mensaje = "✅ Producto registrado con éxito.";
    if ($_GET['msg'] == 'prod_editado') $mensaje = "✏️ Datos y movimiento actualizados correctamente.";
    if ($_GET['msg'] == 'entrada_ok') $mensaje = "📦 Entrada y lote registrados correctamente.";
    if ($_GET['msg'] == 'eliminado') $mensaje = "🗑️ Ingrediente removido del combo.";
    if ($_GET['msg'] == 'agregado') $mensaje = "✅ Ingrediente añadido exitosamente a la receta.";
    if ($_GET['msg'] == 'combo_creado') $mensaje = "🍔 ¡Combo creado! Ahora añádele los ingredientes.";
    if ($_GET['msg'] == 'combo_editado') $mensaje = "✏️ Datos del combo actualizados.";
    if ($_GET['msg'] == 'combo_eliminado') $mensaje = "🗑️ Combo eliminado del sistema por completo.";
    if ($_GET['msg'] == 'error_eliminar') $mensaje = "❌ No se puede borrar este combo porque ya tiene ventas registradas.";
    if ($_GET['msg'] == 'fam_creada') { $mensaje = "📁 ¡Categoría agregada exitosamente!"; $tab_activa = 'familias'; }
    if ($_GET['msg'] == 'fam_editada') { $mensaje = "✏️ Categoría actualizada."; $tab_activa = 'familias'; }
    if ($_GET['msg'] == 'fam_eliminada') { $mensaje = "🗑️ Categoría eliminada del inventario."; $tab_activa = 'familias'; }
}

// =========================================================================
// 6. CONSULTAS BASE PARA LA VISTA
// =========================================================================
$q_valorizacion = $conexion->query("SELECT SUM(stock * precio_usd) as total_usd FROM productos WHERE stock > 0 AND nombre NOT LIKE 'COMBO:%' AND id_negocio = $id_negocio");
$total_inventario_usd = ($q_valorizacion) ? floatval($q_valorizacion->fetch_assoc()['total_usd']) : 0;
$total_inventario_bs = $total_inventario_usd * $tasa;

$prov_array = [];
$lista_proveedores = $conexion->query("SELECT id, empresa FROM proveedores WHERE id_negocio = $id_negocio ORDER BY empresa ASC");
if ($lista_proveedores) { while($pr = $lista_proveedores->fetch_assoc()) { $prov_array[] = $pr; } }

$fam_array = [];
$lista_familias = $conexion->query("SELECT f.*, COUNT(p.id) as total_prods FROM familias f LEFT JOIN productos p ON p.familia_id = f.id AND p.id_negocio = $id_negocio WHERE f.id_negocio = $id_negocio GROUP BY f.id ORDER BY f.nombre ASC");
if ($lista_familias) { while($fm = $lista_familias->fetch_assoc()) { $fam_array[] = $fm; } }

$lotes_por_producto = [];
$q_lotes = $conexion->query("SELECT producto_id, cantidad, fecha_vencimiento, fecha_ingreso, observacion FROM lotes_productos WHERE id_negocio = $id_negocio AND cantidad > 0 ORDER BY (fecha_vencimiento IS NULL) ASC, fecha_vencimiento ASC, id ASC");
if ($q_lotes) {
    while ($lt = $q_lotes->fetch_assoc()) {
        $pid = intval($lt['producto_id']);
        if (!isset($lotes_por_producto[$pid])) $lotes_por_producto[$pid] = [];
        $lotes_por_producto[$pid][] = $lt;
    }
}

$lista_productos_combo = [];
$lista_combos_maestros = [];
$productos_autocomplete = [];
$resultado_productos = $conexion->query("SELECT p.*, prov.empresa as nombre_proveedor, fam.nombre as nombre_familia FROM productos p LEFT JOIN proveedores prov ON p.proveedor_id = prov.id AND prov.id_negocio = $id_negocio LEFT JOIN familias fam ON p.familia_id = fam.id AND fam.id_negocio = $id_negocio WHERE p.id_negocio = $id_negocio ORDER BY p.nombre ASC");

if ($resultado_productos) {
    while($p = $resultado_productos->fetch_assoc()) {
        if (strpos($p['nombre'], 'COMBO:') === 0) {
            $lista_combos_maestros[] = $p;
        } else {
            $lista_productos_combo[] = $p;
            $productos_autocomplete[] = [
                'id' => intval($p['id']),
                'codigo' => $p['codigo_barras'],
                'nombre' => $p['nombre'],
                'stock' => floatval($p['stock']),
                'unidad' => $p['tipo_unidad']
            ];
        }
    }
    $resultado_productos->data_seek(0);
}

$detalles_combo = $conexion->query("SELECT cd.id as detalle_id, pc.nombre as combo_nombre, pi.nombre as ingrediente_nombre, cd.cantidad, pi.tipo_unidad FROM combo_detalles cd JOIN productos pc ON cd.combo_id = pc.id AND pc.id_negocio = $id_negocio JOIN productos pi ON cd.producto_id = pi.id AND pi.id_negocio = $id_negocio WHERE cd.id_negocio = $id_negocio ORDER BY pc.nombre ASC");

// =========================================================================
// 7. CONSULTAS PARA LIBROS (KARDEX)
// =========================================================================
$q_libro_entradas = $conexion->query("
    SELECT m.*, p.nombre as prod_nombre, p.codigo_barras, p.tipo_unidad, u.nombre as usuario_nombre
    FROM movimientos_inventario m
    JOIN productos p ON m.producto_id = p.id
    LEFT JOIN usuarios u ON m.usuario_id = u.id
    WHERE m.id_negocio = $id_negocio AND m.tipo_movimiento = 'entrada'
      AND m.fecha >= '$dt_l_ini' AND m.fecha <= '$dt_l_fin'
    ORDER BY m.fecha DESC
");

$q_libro_ventas = $conexion->query("
    SELECT p.id, p.codigo_barras, p.nombre as prod_nombre, p.tipo_unidad,
           SUM(dv.cantidad) as total_vendido, SUM(dv.subtotal) as total_usd
    FROM detalle_ventas dv
    JOIN ventas v ON dv.venta_id = v.id AND v.id_negocio = $id_negocio
    JOIN productos p ON dv.producto_id = p.id
    WHERE dv.id_negocio = $id_negocio AND v.fecha >= '$dt_l_ini' AND v.fecha <= '$dt_l_fin'
    GROUP BY p.id, p.codigo_barras, p.nombre, p.tipo_unidad
    ORDER BY total_vendido DESC
");

$q_libro_mermas = $conexion->query("
    SELECT m.*, p.nombre as prod_nombre, p.codigo_barras, p.tipo_unidad, p.precio_costo, u.nombre as usuario_nombre
    FROM movimientos_inventario m
    JOIN productos p ON m.producto_id = p.id
    LEFT JOIN usuarios u ON m.usuario_id = u.id
    WHERE m.id_negocio = $id_negocio AND m.tipo_movimiento IN ('ajuste_salida', 'ajuste_entrada', 'salida')
      AND m.fecha >= '$dt_l_ini' AND m.fecha <= '$dt_l_fin'
    ORDER BY m.fecha DESC
");
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inventario, Lotes y Libros - <?php echo htmlspecialchars($nombre_mi_negocio); ?></title>
    <link rel="stylesheet" href="css/style.css?v=<?php echo time(); ?>">
    <style>
        table#tabla-productos, .tabla-libro { border-collapse: collapse; width: 100%; }
        table#tabla-productos th, table#tabla-productos td, .tabla-libro th, .tabla-libro td { padding: 8px 12px; vertical-align: middle; border-bottom: 1px solid #e2e8f0; font-size: 0.92rem; text-align: left; }
        table#tabla-productos th, .tabla-libro th { background-color: #f8fafc; color: #475569; font-size: 0.82rem; text-transform: uppercase; }
        
        .barra-filtros { background: white; padding: 1.2rem; border-radius: 8px; box-shadow: 0 4px 6px rgba(0,0,0,0.02); border: 1px solid var(--borde); margin-bottom: 1.5rem; display: flex; flex-direction: column; gap: 1rem; }
        .grupo-botones { display: flex; gap: 0.5rem; flex-wrap: wrap; }
        .btn-filtro { background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; padding: 0.5rem 1rem; border-radius: 6px; font-weight: bold; cursor: pointer; transition: 0.2s; }
        .btn-filtro.activo { background: #1e3a8a; color: white; border-color: #1e3a8a; }
        .badge-stock { padding: 2px 6px; border-radius: 4px; font-weight: bold; font-size: 0.85rem; }
        .bg-critico { background: #fee2e2; color: #ef4444; }
        .bg-advertencia { background: #fef3c7; color: #d97706; }
        .bg-ok { background: #d1fae5; color: #10b981; }
        .btn-accion { background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; padding: 0.35rem 0.55rem; border-radius: 4px; cursor: pointer; font-size: 0.85rem; transition: 0.2s; }
        .btn-accion:hover { background: #e2e8f0; }

        .tabs-contenedor { display: flex; gap: 0.5rem; margin-bottom: 1.5rem; border-bottom: 2px solid #cbd5e1; padding-bottom: 0.5rem; flex-wrap: wrap; }
        .btn-tab { background: transparent; color: #64748b; border: none; font-size: 1.05rem; font-weight: bold; padding: 0.5rem 1rem; cursor: pointer; border-bottom: 3px solid transparent; transition: 0.2s; }
        .btn-tab:hover { color: #1e3a8a; }
        .btn-tab.activo { color: #3b82f6; border-bottom-color: #3b82f6; }

        .modal-caja-compacto { max-width: 640px !important; padding: 1.2rem 1.5rem !important; background: white; border-radius: 10px; max-height: 92vh; overflow-y: auto; }
        .modal-caja-compacto label { font-size: 0.8rem; font-weight: bold; margin-bottom: 0.2rem; display: block; color: #334155; }
        .modal-caja-compacto input, .modal-caja-compacto select { padding: 0.45rem 0.6rem !important; font-size: 0.85rem !important; }
        .seccion-compacta { display: grid; grid-template-columns: repeat(4, 1fr); gap: 0.6rem; margin-bottom: 0.7rem; background: #f8fafc; padding: 0.6rem; border-radius: 6px; border: 1px solid #e2e8f0; }

        .contenedor-paginacion { display: flex; justify-content: space-between; align-items: center; padding: 1rem 1.2rem; background: #f8fafc; border-top: 1px solid #e2e8f0; border-radius: 0 0 10px 10px; }
        .btn-paginacion { background: #1e3a8a; color: white; border: none; padding: 0.5rem 1.2rem; border-radius: 6px; font-weight: bold; cursor: pointer; transition: 0.2s; }
        .btn-paginacion:disabled { background: #94a3b8; cursor: not-allowed; }

        .card-libro { background: white; border-radius: 10px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); margin-bottom: 1.8rem; overflow: hidden; }
        .card-libro-header { padding: 1rem 1.4rem; font-weight: bold; font-size: 1.05rem; display: flex; justify-content: space-between; align-items: center; }

        .ac-wrap { position: relative; }
        .ac-lista { display: none; position: absolute; top: 100%; left: 0; right: 0; background: white; border: 1px solid #cbd5e1; border-top: none; border-radius: 0 0 6px 6px; max-height: 200px; overflow-y: auto; z-index: 1500; box-shadow: 0 6px 14px rgba(0,0,0,0.12); }
        .ac-item { padding: 0.6rem 0.8rem; cursor: pointer; border-bottom: 1px solid #f1f5f9; font-size: 0.88rem; display: flex; justify-content: space-between; align-items: center; gap: 8px; }
        .ac-item:hover { background: #eff6ff; color: #1e3a8a; }

        .solo-impresion-libros { display: none; }

        @media print {
            body { background: white !important; color: black !important; padding: 0 !important; font-family: Arial, sans-serif !important; }
            .top-bar, .tabs-contenedor, .tarjeta-capital, .ocultar-impresion, .btn-login, .barra-filtros, form, .badge-rol, .btn-accion, #panel-combos, #panel-familias, .modal-fondo, .contenedor-paginacion, .miniatura-prod { display: none !important; }
            .contenedor-menu { max-width: 100% !important; padding: 0 !important; margin: 0 !important; }
            body:not(.imprimiendo-libros) #panel-libros { display: none !important; }
            body:not(.imprimiendo-libros) table#tabla-productos { border-collapse: collapse !important; width: 100% !important; margin-top: 10px !important; }
            body:not(.imprimiendo-libros) table#tabla-productos th, body:not(.imprimiendo-libros) table#tabla-productos td { border: 1px solid #000 !important; padding: 6px !important; color: black !important; font-size: 13px !important; }
            body.imprimiendo-libros #panel-inventario { display: none !important; }
            body.imprimiendo-libros #panel-libros { display: block !important; }
            body.imprimiendo-libros .solo-impresion-libros { display: block !important; margin-bottom: 15px; border-bottom: 2px solid #000; padding-bottom: 8px; }
            body.imprimiendo-libros .card-libro { box-shadow: none !important; border: 1px solid #000 !important; margin-bottom: 18px !important; page-break-inside: avoid; }
            body.imprimiendo-libros .tabla-libro th, body.imprimiendo-libros .tabla-libro td { border: 1px solid #64748b !important; padding: 5px 8px !important; font-size: 12px !important; color: black !important; }
            .badge-stock { background: transparent !important; color: black !important; padding: 0 !important; font-weight: bold; }
            * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
        }
    </style>
</head>
<body style="background-color: #f1f5f9;">
    <header class="top-bar">
        <div style="display: flex; align-items: center; gap: 1rem;">
            <a href="menu.php" style="text-decoration: none; font-size: 1.5rem; color: var(--texto-principal);" title="Volver al Menú">⬅️</a>
            <h2>Lia POS</h2>
        </div>
        <div style="display: flex; align-items: center; gap: 1rem;">
            <span style="color: var(--texto-secundario);">Usuario: <strong style="color: var(--primario);"><?php echo htmlspecialchars($_SESSION['usuario_nombre']); ?></strong></span>
            <span class="badge-rol"><?php echo strtoupper($_SESSION['usuario_rol']); ?></span>
        </div>
    </header>

    <main class="contenedor-menu" style="max-width: 1400px; padding: 0 2rem; box-sizing: border-box;">
        
        <?php if($mensaje): ?>
            <div class="ocultar-impresion" style="background: #eff6ff; color: #1e40af; padding: 1rem; border-radius: 6px; margin-bottom: 1.5rem; font-weight: bold; border-left: 4px solid #3b82f6;"><?php echo $mensaje; ?></div>
        <?php endif; ?>

        <div class="tabs-contenedor ocultar-impresion">
            <button id="btn-tab-inventario" class="btn-tab <?php echo ($tab_activa == 'inventario') ? 'activo' : ''; ?>" onclick="cambiarTab('inventario')">📦 Inventario General</button>
            <button id="btn-tab-libros" class="btn-tab <?php echo ($tab_activa == 'libros') ? 'activo' : ''; ?>" onclick="cambiarTab('libros')">📚 Libros (Entradas / Salidas / Mermas)</button>
            <button id="btn-tab-combos" class="btn-tab <?php echo ($tab_activa == 'combos') ? 'activo' : ''; ?>" onclick="cambiarTab('combos')">🐓 Recetas y Combos</button>
            <button id="btn-tab-familias" class="btn-tab <?php echo ($tab_activa == 'familias') ? 'activo' : ''; ?>" onclick="cambiarTab('familias')">📁 Familias / Categorías</button>
        </div>

        <!-- PESTAÑA 1: INVENTARIO GENERAL -->
        <div id="panel-inventario" style="display: <?php echo ($tab_activa == 'inventario') ? 'block' : 'none'; ?>;">
            <div class="tarjeta-capital ocultar-impresion" style="background: white; padding: 1.5rem; border-radius: 10px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); margin-bottom: 1.5rem; border-left: 5px solid #10b981; display: inline-block; min-width: 320px;">
                <h3 style="color: #64748b; font-size: 0.9rem; text-transform: uppercase; margin: 0; margin-bottom: 0.5rem;">Capital en Mercancía</h3>
                <div style="font-size: 1.8rem; font-weight: bold; color: #065f46;">$<?php echo number_format($total_inventario_usd, 2); ?></div>
                <div style="color: #10b981; font-weight: bold; font-size: 1rem;"><?php echo number_format($total_inventario_bs, 2, ',', '.'); ?> Bs</div>
            </div>

            <div style="display: flex; gap: 1rem; margin-bottom: 1.5rem; flex-wrap: wrap;" class="ocultar-impresion">
                <button class="btn-login" style="width: auto; margin-top: 0; padding: 0.8rem 1.5rem; background-color: #3b82f6; color: white; font-weight: bold;" onclick="abrirModal('modal-nuevo')">➕ Nuevo Producto</button>
                <button class="btn-login" style="width: auto; margin-top: 0; padding: 0.8rem 1.5rem; background-color: #f59e0b; color: white; font-weight: bold;" onclick="abrirModalEntrada()">📦 Registrar Entrada / Lote</button>
                <button class="btn-login" style="width: auto; margin-top: 0; padding: 0.8rem 1.5rem; background-color: #64748b; color: white; font-weight: bold;" onclick="imprimirCompleto()">🖨️ Imprimir Inventario</button>
            </div>

            <div class="barra-filtros ocultar-impresion">
                <div style="display: grid; grid-template-columns: 2fr 1fr 1fr; gap: 1rem;">
                    <input type="text" id="buscar-tabla" placeholder="🔍 Escanear código o buscar artículo..." class="input-cliente" style="width: 100%; padding: 0.7rem; box-sizing: border-box;">
                    <select id="filtro-proveedor" class="input-cliente" style="width: 100%; padding: 0.7rem;">
                        <option value="">🏢 Filtrar por Proveedor</option>
                        <?php foreach($prov_array as $pr): ?><option value="<?php echo $pr['id']; ?>"><?php echo htmlspecialchars($pr['empresa']); ?></option><?php endforeach; ?>
                    </select>
                    <select id="filtro-familia" class="input-cliente" style="width: 100%; padding: 0.7rem; font-weight: bold; color: #15803d;">
                        <option value="">📁 Todas las Familias</option>
                        <?php foreach($fam_array as $fm): ?><option value="<?php echo $fm['id']; ?>"><?php echo htmlspecialchars($fm['nombre']); ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem; border-top: 1px dashed #e2e8f0; padding-top: 1rem;">
                    <div>
                        <span style="font-size: 0.85rem; font-weight: bold; color: #64748b; display: block; margin-bottom: 0.3rem;">ESTADO DEL STOCK:</span>
                        <div class="grupo-botones">
                            <button class="btn-filtro activo" data-tipo="stock" data-val="todos" onclick="cambiarFiltroBoton(this)">Todos</button>
                            <button class="btn-filtro" data-tipo="stock" data-val="bajo" onclick="cambiarFiltroBoton(this)">⚠️ Bajos</button>
                            <button class="btn-filtro" data-tipo="stock" data-val="agotado" onclick="cambiarFiltroBoton(this)">🔴 Agotados</button>
                        </div>
                    </div>
                    <div>
                        <span style="font-size: 0.85rem; font-weight: bold; color: #64748b; display: block; margin-bottom: 0.3rem;">VENCIMIENTOS:</span>
                        <div class="grupo-botones">
                            <button class="btn-filtro activo" data-tipo="vence" data-val="todos" onclick="cambiarFiltroBoton(this)">Todos</button>
                            <button class="btn-filtro" data-tipo="vence" data-val="por_vencer" onclick="cambiarFiltroBoton(this)">⏳ Por Vencer</button>
                            <button class="btn-filtro" data-tipo="vence" data-val="vencido" onclick="cambiarFiltroBoton(this)">❌ Vencidos</button>
                        </div>
                    </div>
                </div>
            </div>

            <div style="background: white; border-radius: 10px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); overflow-x: auto;">
                <table class="tabla-inventario" id="tabla-productos">
                    <thead>
                        <tr>
                            <th style="width: 4%; text-align: center;">#</th>
                            <th style="width: 11%;">CÓDIGO</th>
                            <th style="width: 24%;">NOMBRE DEL PRODUCTO</th>
                            <th style="width: 13%;">FAMILIA</th>
                            <th class="ocultar-impresion">PROVEEDOR</th>
                            <th style="width: 9%;">DISP.</th>
                            <th class="ocultar-impresion" style="width: 11%;">PRÓX. VENCE</th>
                            <th style="width: 12%;" class="col-precio-print">PRECIO ($ BCV)</th>
                            <th style="text-align: center; width: 11%;" class="ocultar-impresion">ACCIONES</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php 
                        if ($resultado_productos && $resultado_productos->num_rows > 0):
                            $hoy = date('Y-m-d');
                            $limite_alerta = date('Y-m-d', strtotime('+30 days'));
                            while ($producto = $resultado_productos->fetch_assoc()): 
                                if (strpos($producto['nombre'], 'COMBO:') === 0) continue;

                                $id_prod = intval($producto['id']);
                                $stock_db = floatval($producto['stock']);
                                $minimo = floatval($producto['stock_minimo']);
                                $unidad = ($producto['tipo_unidad'] == 'kg') ? 'Kg' : (($producto['tipo_unidad'] == 'm') ? 'm' : 'Und');
                                $stock_mostrar = ($producto['tipo_unidad'] == 'kg' || $producto['tipo_unidad'] == 'm') ? number_format($stock_db, 2, ',', '.') : number_format($stock_db, 0, ',', '.');
                                
                                $stock_status = 'ok'; $clase_estado = 'bg-ok';
                                if ($stock_db <= 0) { $stock_status = 'agotado'; $clase_estado = 'bg-critico'; } 
                                elseif ($stock_db <= $minimo) { $stock_status = 'bajo'; $clase_estado = 'bg-advertencia'; }

                                $vence_status = 'ok'; $vence_texto = '-'; $vence_color = '#64748b'; $fecha_cruda = '';
                                if (!empty($producto['fecha_vencimiento'])) {
                                    $fecha_cruda = $producto['fecha_vencimiento'];
                                    $vence_texto = date('d/m/Y', strtotime($producto['fecha_vencimiento']));
                                    if ($producto['fecha_vencimiento'] <= $hoy) { $vence_status = 'vencido'; $vence_color = '#ef4444'; } 
                                    elseif ($producto['fecha_vencimiento'] <= $limite_alerta) { $vence_status = 'por_vencer'; $vence_color = '#d97706'; }
                                }
                                $num_lotes = isset($lotes_por_producto[$id_prod]) ? count($lotes_por_producto[$id_prod]) : 0;
                        ?>
                            <tr class="fila-producto" style="display: none;" data-prov-id="<?php echo $producto['proveedor_id']; ?>" data-fam-id="<?php echo $producto['familia_id']; ?>" data-stock-status="<?php echo $stock_status; ?>" data-vence-status="<?php echo $vence_status; ?>">
                                <td class="col-num" style="text-align: center; font-weight: bold; color: #64748b;">0</td>
                                <td class="col-codigo" style="font-family: monospace; color: #475569;"><?php echo htmlspecialchars($producto['codigo_barras']); ?></td>
                                <td class="col-nombre" style="font-weight: bold; color: #1e293b;">
                                    <div style="display: flex; align-items: center; gap: 10px;">
                                        <?php if (!empty($producto['imagen']) && file_exists($producto['imagen'])): ?>
                                            <img class="miniatura-prod" src="<?php echo htmlspecialchars($producto['imagen']); ?>" alt="Foto" style="width: 38px; height: 38px; object-fit: cover; border-radius: 6px; border: 1px solid #cbd5e1; flex-shrink: 0;">
                                        <?php else: ?>
                                            <div class="miniatura-prod" style="width: 38px; height: 38px; border-radius: 6px; background: #f1f5f9; border: 1px dashed #cbd5e1; display: flex; align-items: center; justify-content: center; font-size: 1.1rem; flex-shrink: 0;">📦</div>
                                        <?php endif; ?>
                                        <span><?php echo htmlspecialchars($producto['nombre']); ?></span>
                                    </div>
                                </td>
                                <td><span style="background: #e2e8f0; padding: 3px 8px; border-radius: 12px; font-size: 0.8rem; font-weight: bold; color: #334155;"><?php echo htmlspecialchars($producto['nombre_familia'] ?: 'Sin Asignar'); ?></span></td>
                                <td class="ocultar-impresion" style="font-size: 0.85rem; color: #64748b;"><?php echo $producto['nombre_proveedor'] ?: '<em>S/N</em>'; ?></td>
                                <td><span class="badge-stock <?php echo $clase_estado; ?>"><?php echo $stock_mostrar; ?> <?php echo $unidad; ?></span></td>
                                <td class="ocultar-impresion" style="font-weight: bold; font-size: 0.85rem; color: <?php echo $vence_color; ?>;">
                                    <?php echo $vence_texto; ?>
                                    <?php if ($num_lotes > 1): ?><br><small style="color: #3b82f6; font-weight: normal;">(<?php echo $num_lotes; ?> lotes)</small><?php endif; ?>
                                </td>
                                <td style="vertical-align: middle;">
                                    <div style="font-weight: bold; font-size: 1.05rem; color: #065f46;">$<?php echo number_format($producto['precio_usd'], 2); ?></div>
                                    <div class="ocultar-impresion" style="font-size: 0.78rem; color: #64748b; margin-top: 2px;"><?php echo number_format($producto['precio_usd'] * $tasa, 2, ',', '.'); ?> Bs</div>
                                </td>
                                <td class="ocultar-impresion" style="vertical-align: middle;">
                                    <div style="display: flex; gap: 0.35rem; justify-content: center;">
                                        <button class="btn-accion" title="Ver Lotes y Vencimientos" onclick="abrirModalLotes(<?php echo $id_prod; ?>, '<?php echo addslashes($producto['nombre']); ?>', '<?php echo $unidad; ?>')">📅</button>
                                        <button class="btn-accion" title="Editar / Ajustar Stock" onclick="abrirModalEditar(<?php echo $id_prod; ?>, '<?php echo addslashes($producto['codigo_barras']); ?>', '<?php echo addslashes($producto['nombre']); ?>', <?php echo $producto['precio_usd']; ?>, <?php echo $stock_db; ?>, <?php echo $minimo; ?>, '<?php echo $producto['proveedor_id']; ?>', '<?php echo $producto['familia_id']; ?>', '<?php echo $fecha_cruda; ?>', '<?php echo $producto['tipo_unidad']; ?>', <?php echo $producto['precio_mayor_bcv']; ?>, <?php echo $producto['precio_efectivo_detal']; ?>, <?php echo $producto['precio_efectivo_mayor']; ?>, <?php echo floatval($producto['precio_costo']); ?>, '<?php echo addslashes($producto['imagen'] ?? ''); ?>')">✏️</button>
                                        <form method="POST" style="margin: 0; padding: 0;" onsubmit="return confirm('¿Seguro deseas ELIMINAR esto?');">
                                            <input type="hidden" name="producto_id_eliminar" value="<?php echo $id_prod; ?>">
                                            <button type="submit" name="eliminar_producto" class="btn-accion" style="color: #ef4444; border-color: #fca5a5;" title="Eliminar">❌</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endwhile; else: ?>
                            <tr id="sin-resultados"><td colspan="9" style="text-align: center; padding: 2rem;">No hay productos registrados.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
                
                <div class="contenedor-paginacion ocultar-impresion">
                    <button id="btn-ant" class="btn-paginacion" onclick="cambiarPagina(-1)">⬅️ Anterior</button>
                    <span id="info-paginacion" style="font-weight: bold; color: #475569; font-size: 0.9rem;">Mostrando 0 - 0 de 0 productos</span>
                    <button id="btn-sig" class="btn-paginacion" onclick="cambiarPagina(1)">Siguiente ➡️</button>
                </div>
            </div>
        </div>

        <!-- PESTAÑA 2: LIBROS (ENTRADAS, VENTAS Y MERMAS / AJUSTES) -->
        <div id="panel-libros" style="display: <?php echo ($tab_activa == 'libros') ? 'block' : 'none'; ?>;">
            <div class="solo-impresion-libros">
                <h2 style="margin: 0; color: #1e3a8a;">📚 Reporte de Libros de Inventario (Kardex) — <?php echo htmlspecialchars($nombre_mi_negocio); ?></h2>
                <p style="margin: 4px 0 0 0; font-size: 13px; color: #334155;">
                    Período: <strong><?php echo date('d/m/Y', strtotime($libro_inicio)) . ' al ' . date('d/m/Y', strtotime($libro_fin)); ?></strong> | Generado el <?php echo date('d/m/Y h:i A'); ?>
                </p>
            </div>

            <form method="GET" action="productos.php" class="ocultar-impresion" style="background: white; padding: 1.2rem; border-radius: 10px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); margin-bottom: 1.5rem; display: flex; gap: 1rem; align-items: flex-end; flex-wrap: wrap;">
                <input type="hidden" name="tab" value="libros">
                <div>
                    <label style="font-size: 0.85rem; font-weight: bold; color: #334155; display: block; margin-bottom: 0.3rem;">Fecha Desde</label>
                    <input type="date" name="libro_inicio" value="<?php echo htmlspecialchars($libro_inicio); ?>" class="input-cliente" style="padding: 0.55rem;">
                </div>
                <div>
                    <label style="font-size: 0.85rem; font-weight: bold; color: #334155; display: block; margin-bottom: 0.3rem;">Fecha Hasta</label>
                    <input type="date" name="libro_fin" value="<?php echo htmlspecialchars($libro_fin); ?>" class="input-cliente" style="padding: 0.55rem;">
                </div>
                <button type="submit" class="btn-login" style="width: auto; margin: 0; padding: 0.6rem 1.3rem; background: #1e3a8a;">🔍 Filtrar</button>
                <a href="productos.php?tab=libros&exportar_excel=1&libro_inicio=<?php echo urlencode($libro_inicio); ?>&libro_fin=<?php echo urlencode($libro_fin); ?>" class="btn-login" style="width: auto; margin: 0; padding: 0.6rem 1.3rem; background: #10b981; text-decoration: none; display: inline-flex; align-items: center;">📊 Exportar Excel</a>
                <button type="button" onclick="imprimirLibrosPDF()" class="btn-login" style="width: auto; margin: 0; padding: 0.6rem 1.3rem; background: #dc2626;">📄 Imprimir / PDF</button>
            </form>

            <!-- 1. LIBRO DE SALIDAS POR VENTAS -->
            <div class="card-libro" style="border-top: 4px solid #3b82f6;">
                <div class="card-libro-header" style="background: #eff6ff; color: #1e3a8a;">
                    <span>🛒 Libro de Salidas por Ventas (Resumen por Producto)</span>
                    <small><?php echo date('d/m/Y', strtotime($libro_inicio)) . ' al ' . date('d/m/Y', strtotime($libro_fin)); ?></small>
                </div>
                <div style="overflow-x: auto;">
                    <table class="tabla-libro">
                        <thead><tr><th>Código</th><th>Producto</th><th>Cantidad Vendida</th><th>Total Facturado ($)</th></tr></thead>
                        <tbody>
                            <?php $total_facturado_libro = 0; if ($q_libro_ventas && $q_libro_ventas->num_rows > 0): while ($lv = $q_libro_ventas->fetch_assoc()):
                                $u_lv = ($lv['tipo_unidad'] == 'kg') ? 'Kg' : (($lv['tipo_unidad'] == 'm') ? 'm' : 'Und');
                                $total_facturado_libro += floatval($lv['total_usd']);
                            ?>
                                <tr>
                                    <td style="font-family: monospace;"><?php echo htmlspecialchars($lv['codigo_barras']); ?></td>
                                    <td style="font-weight: bold;"><?php echo htmlspecialchars($lv['prod_nombre']); ?></td>
                                    <td><span class="badge-stock bg-ok"><?php echo number_format(floatval($lv['total_vendido']), ($u_lv == 'Und' ? 0 : 2), ',', '.'); ?> <?php echo $u_lv; ?></span></td>
                                    <td style="font-weight: bold; color: #065f46;">$<?php echo number_format(floatval($lv['total_usd']), 2); ?></td>
                                </tr>
                            <?php endwhile; ?>
                                <tr style="background: #f8fafc; font-weight: bold;"><td colspan="3" style="text-align: right;">TOTAL FACTURADO:</td><td style="color: #065f46;">$<?php echo number_format($total_facturado_libro, 2); ?></td></tr>
                            <?php else: ?>
                                <tr><td colspan="4" style="text-align: center; padding: 1.5rem; color: #64748b;">No hay ventas registradas en este rango de fechas.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- 2. LIBRO DE MERMAS Y AJUSTES MANUALES -->
            <div class="card-libro" style="border-top: 4px solid #ef4444;">
                <div class="card-libro-header" style="background: #fef2f2; color: #991b1b;">
                    <span>⚠️ Libro de Mermas y Ajustes Manuales Justificados</span>
                </div>
                <div style="overflow-x: auto;">
                    <table class="tabla-libro">
                        <thead><tr><th>Fecha / Hora</th><th>Producto</th><th>Tipo / Cambio</th><th>Motivo</th><th>Reseña / Justificación</th><th>Impacto Costo ($)</th><th>Usuario</th></tr></thead>
                        <tbody>
                            <?php $total_impacto_mermas = 0; if ($q_libro_mermas && $q_libro_mermas->num_rows > 0): while ($lm = $q_libro_mermas->fetch_assoc()):
                                $u_lm = ($lm['tipo_unidad'] == 'kg') ? 'Kg' : (($lm['tipo_unidad'] == 'm') ? 'm' : 'Und');
                                $es_salida_m = ($lm['tipo_movimiento'] !== 'ajuste_entrada');
                                $costo_impacto = floatval($lm['cantidad']) * floatval($lm['precio_costo']);
                                $total_impacto_mermas += ($es_salida_m ? -$costo_impacto : $costo_impacto);
                            ?>
                                <tr>
                                    <td style="font-size: 0.85rem; color: #64748b;"><?php echo date('d/m/Y h:i A', strtotime($lm['fecha'])); ?></td>
                                    <td style="font-weight: bold;"><?php echo htmlspecialchars($lm['prod_nombre']); ?></td>
                                    <td>
                                        <span class="badge-stock <?php echo $es_salida_m ? 'bg-critico' : 'bg-ok'; ?>">
                                            <?php echo $es_salida_m ? '-' : '+'; ?><?php echo floatval($lm['cantidad']) . ' ' . $u_lm; ?>
                                        </span>
                                        <?php if ($lm['stock_anterior'] !== null): ?><br><small style="color: #64748b;"><?php echo floatval($lm['stock_anterior']); ?> → <?php echo floatval($lm['stock_nuevo']); ?></small><?php endif; ?>
                                    </td>
                                    <td style="font-weight: bold; color: #991b1b;"><?php echo htmlspecialchars($lm['motivo'] ?: 'Ajuste manual'); ?></td>
                                    <td><?php echo htmlspecialchars($lm['observacion'] ?: '-'); ?></td>
                                    <td style="font-weight: bold; color: <?php echo $es_salida_m ? '#dc2626' : '#059669'; ?>;"><?php echo $es_salida_m ? '-' : '+'; ?>$<?php echo number_format($costo_impacto, 2); ?></td>
                                    <td style="font-size: 0.85rem;"><?php echo htmlspecialchars($lm['usuario_nombre'] ?: 'Sistema'); ?></td>
                                </tr>
                            <?php endwhile; ?>
                                <tr style="background: #f8fafc; font-weight: bold;"><td colspan="5" style="text-align: right;">IMPACTO NETO A COSTO:</td><td colspan="2" style="color: <?php echo ($total_impacto_mermas < 0) ? '#dc2626' : '#059669'; ?>;">$<?php echo number_format($total_impacto_mermas, 2); ?></td></tr>
                            <?php else: ?>
                                <tr><td colspan="7" style="text-align: center; padding: 1.5rem; color: #64748b;">No hay mermas ni ajustes manuales en este rango de fechas.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- 3. LIBRO DE ENTRADAS -->
            <div class="card-libro" style="border-top: 4px solid #10b981;">
                <div class="card-libro-header" style="background: #f0fdf4; color: #065f46;">
                    <span>📥 Libro de Entradas de Mercancía / Lotes</span>
                </div>
                <div style="overflow-x: auto;">
                    <table class="tabla-libro">
                        <thead><tr><th>Fecha / Hora</th><th>Producto</th><th>Cantidad Ingresada</th><th>Vencimiento Lote</th><th>Observación</th><th>Usuario</th></tr></thead>
                        <tbody>
                            <?php if ($q_libro_entradas && $q_libro_entradas->num_rows > 0): while ($le = $q_libro_entradas->fetch_assoc()):
                                $u_le = ($le['tipo_unidad'] == 'kg') ? 'Kg' : (($le['tipo_unidad'] == 'm') ? 'm' : 'Und');
                            ?>
                                <tr>
                                    <td style="font-size: 0.85rem; color: #64748b;"><?php echo date('d/m/Y h:i A', strtotime($le['fecha'])); ?></td>
                                    <td style="font-weight: bold;"><?php echo htmlspecialchars($le['prod_nombre']); ?></td>
                                    <td><span class="badge-stock bg-ok">+<?php echo floatval($le['cantidad']) . ' ' . $u_le; ?></span></td>
                                    <td style="font-weight: bold; color: #475569;"><?php echo !empty($le['fecha_vencimiento']) ? date('d/m/Y', strtotime($le['fecha_vencimiento'])) : '-'; ?></td>
                                    <td><?php echo htmlspecialchars($le['observacion'] ?: '-'); ?></td>
                                    <td style="font-size: 0.85rem;"><?php echo htmlspecialchars($le['usuario_nombre'] ?: 'Sistema'); ?></td>
                                </tr>
                            <?php endwhile; else: ?>
                                <tr><td colspan="6" style="text-align: center; padding: 1.5rem; color: #64748b;">No hay entradas registradas en este rango de fechas.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- PESTAÑA 3: RECETAS Y COMBOS -->
        <div id="panel-combos" class="ocultar-impresion" style="display: <?php echo ($tab_activa == 'combos') ? 'block' : 'none'; ?>;">
            <div style="display: grid; grid-template-columns: 1fr 2fr; gap: 2rem;">
                <div style="background: white; padding: 1.5rem; border-radius: 10px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); border-top: 5px solid #3b82f6; height: fit-content;">
                    <h3 style="margin-bottom: 0.5rem; color: #1e3a8a;">1️⃣ Crear Nuevo Combo</h3>
                    <form method="POST" action="productos.php?tab=combos" enctype="multipart/form-data">
                        <div style="margin-bottom: 1rem;"><label style="font-weight: bold; font-size: 0.85rem;">Nombre del Combo:</label><input type="text" name="nombre_combo" required class="input-cliente" style="width: 100%; padding: 0.8rem; box-sizing: border-box;"></div>
                        <div style="margin-bottom: 1rem;"><label style="font-weight: bold; font-size: 0.85rem; color: #065f46;">Precio Especial ($ BCV):</label><input type="number" step="0.01" name="precio_combo" required class="input-cliente" style="width: 100%; padding: 0.8rem; box-sizing: border-box;"></div>
                        <div style="margin-bottom: 1rem;"><label style="font-weight: bold; font-size: 0.85rem; color: #1e3a8a;">📷 Foto del Combo (Opcional):</label><input type="file" name="imagen_combo" accept="image/*" class="input-cliente" style="width: 100%; padding: 0.6rem; box-sizing: border-box; background: #f8fafc;"></div>
                        <button type="submit" name="crear_combo_directo" class="btn-login" style="background: #3b82f6; width: 100%; margin: 0; padding: 0.8rem;">Crear Combo</button>
                    </form>
                </div>

                <div style="background: white; padding: 1.5rem; border-radius: 10px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); border-top: 5px solid #f59e0b;">
                    <h3 style="margin-bottom: 0.5rem; color: #d97706;">2️⃣ Armar la Receta del Combo</h3>
                    <form method="POST" action="productos.php?tab=combos" style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; align-items: end;">
                        <div style="grid-column: span 2;">
                            <label style="font-weight: bold; font-size: 0.85rem;">1. Elige el Combo:</label>
                            <select name="combo_id" required class="input-cliente" style="width: 100%; padding: 0.8rem; background: #fffbeb; border: 1px solid #fcd34d;">
                                <option value="">-- Selecciona el Combo --</option>
                                <?php foreach($lista_combos_maestros as $c): ?><option value="<?php echo $c['id']; ?>"><?php echo htmlspecialchars(str_replace('COMBO: ', '', $c['nombre'])); ?> (Venta: $<?php echo $c['precio_usd']; ?>)</option><?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label style="font-weight: bold; font-size: 0.85rem;">2. Elige el Ingrediente real:</label>
                            <select name="ingrediente_id" required class="input-cliente" style="width: 100%; padding: 0.8rem;">
                                <option value="">-- Buscar en Inventario --</option>
                                <?php foreach($lista_productos_combo as $p): ?><option value="<?php echo $p['id']; ?>"><?php echo htmlspecialchars($p['nombre']); ?> (<?php echo $p['tipo_unidad']; ?>)</option><?php endforeach; ?>
                            </select>
                        </div>
                        <div style="display: flex; gap: 1rem; align-items: end;">
                            <div style="flex: 1;"><label style="font-weight: bold; font-size: 0.85rem;">3. Cantidad:</label><input type="number" step="0.001" name="cantidad_ingrediente" required placeholder="Ej: 1" class="input-cliente" style="width: 100%; padding: 0.8rem; box-sizing: border-box;"></div>
                            <button type="submit" name="agregar_ingrediente" class="btn-login" style="background: #10b981; margin: 0; padding: 0.8rem; flex: 1;">Añadir</button>
                        </div>
                    </form>
                </div>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1.5fr; gap: 2rem; margin-top: 2rem;">
                <div style="background: white; border-radius: 10px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); overflow: hidden; align-self: start;">
                    <h3 style="padding: 1.2rem; margin: 0; background: #f8fafc; border-bottom: 2px solid #e2e8f0; color: #1e3a8a;">🍔 Mis Combos</h3>
                    <table style="width: 100%; border-collapse: collapse; text-align: left;">
                        <thead><tr><th style="padding: 0.8rem;">Nombre</th><th style="padding: 0.8rem;">Precio</th><th style="padding: 0.8rem; text-align: center;">Acciones</th></tr></thead>
                        <tbody>
                            <?php if (count($lista_combos_maestros) > 0): foreach ($lista_combos_maestros as $c): ?>
                                <tr style="border-bottom: 1px solid #f1f5f9;">
                                    <td style="padding: 0.8rem; font-weight: bold; color: #3b82f6;"><?php echo htmlspecialchars(str_replace('COMBO: ', '', $c['nombre'])); ?></td>
                                    <td style="padding: 0.8rem; font-weight: bold; color: #065f46;">$<?php echo number_format($c['precio_usd'], 2); ?></td>
                                    <td style="padding: 0.8rem; text-align: center; display: flex; gap: 0.5rem; justify-content: center;">
                                        <button onclick="abrirModalEditarCombo(<?php echo $c['id']; ?>, '<?php echo addslashes($c['nombre']); ?>', <?php echo $c['precio_usd']; ?>, '<?php echo addslashes($c['imagen'] ?? ''); ?>')" class="btn-accion">✏️</button>
                                        <form method="POST" action="productos.php?tab=combos" style="margin: 0;" onsubmit="return confirm('¿Seguro deseas borrar este combo?');">
                                            <input type="hidden" name="combo_id_eliminar" value="<?php echo $c['id']; ?>">
                                            <button type="submit" name="eliminar_combo_maestro" class="btn-accion" style="color: #ef4444; border-color: #fca5a5;">❌</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; else: ?>
                                <tr><td colspan="3" style="padding: 2rem; text-align: center; color: #64748b;">No has creado ningún combo.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <div style="background: white; border-radius: 10px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); overflow: hidden; align-self: start;">
                    <h3 style="padding: 1.2rem; margin: 0; background: #f8fafc; border-bottom: 2px solid #e2e8f0; color: #d97706;">📋 Ingredientes por Combo</h3>
                    <table style="width: 100%; border-collapse: collapse; text-align: left;">
                        <thead><tr><th style="padding: 0.8rem;">Combo</th><th style="padding: 0.8rem;">Producto</th><th style="padding: 0.8rem;">Cantidad</th><th style="padding: 0.8rem; text-align: center;">Acción</th></tr></thead>
                        <tbody>
                            <?php if ($detalles_combo && $detalles_combo->num_rows > 0): while ($d = $detalles_combo->fetch_assoc()): ?>
                                <tr style="border-bottom: 1px solid #f1f5f9;">
                                    <td style="padding: 0.8rem; font-weight: bold; color: #1e3a8a;"><?php echo htmlspecialchars(str_replace('COMBO: ', '', $d['combo_nombre'])); ?></td>
                                    <td style="padding: 0.8rem;"><?php echo htmlspecialchars($d['ingrediente_nombre']); ?></td>
                                    <td style="padding: 0.8rem; font-weight: bold; color: #ef4444;">-<?php echo floatval($d['cantidad']) . ' ' . ($d['tipo_unidad'] == 'kg' ? 'Kg' : ($d['tipo_unidad'] == 'm' ? 'm' : 'Und')); ?></td>
                                    <td style="padding: 0.8rem; text-align: center;"><a href="productos.php?tab=combos&eliminar_detalle=<?php echo $d['detalle_id']; ?>" onclick="return confirm('¿Quitar ingrediente?')" class="btn-accion" style="color: #ef4444; text-decoration: none;">❌</a></td>
                                </tr>
                            <?php endwhile; else: ?>
                                <tr><td colspan="4" style="padding: 2rem; text-align: center; color: #64748b;">Los combos no tienen ingredientes asignados.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- PESTAÑA 4: FAMILIAS / CATEGORÍAS -->
        <div id="panel-familias" class="ocultar-impresion" style="display: <?php echo ($tab_activa == 'familias') ? 'block' : 'none'; ?>;">
            <div style="display: grid; grid-template-columns: 1fr 2fr; gap: 2rem;">
                <div style="background: white; padding: 1.5rem; border-radius: 10px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); border-top: 5px solid #10b981; height: fit-content;">
                    <h3 style="margin-bottom: 0.5rem; color: #065f46;">📁 Agregar Categoría</h3>
                    <form method="POST" action="productos.php?tab=familias">
                        <div style="margin-bottom: 1rem;"><label style="font-weight: bold; font-size: 0.85rem;">Nombre de la Familia:</label><input type="text" name="nombre_familia" required class="input-cliente" style="width: 100%; padding: 0.8rem; box-sizing: border-box;"></div>
                        <button type="submit" name="crear_familia_directa" class="btn-login" style="background: #10b981; width: 100%; margin: 0; padding: 0.8rem;">+ Agregar Categoría</button>
                    </form>
                </div>

                <div style="background: white; border-radius: 10px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); overflow: hidden; align-self: start;">
                    <h3 style="padding: 1.2rem; margin: 0; background: #f8fafc; border-bottom: 2px solid #e2e8f0; color: #1e293b;">📋 Categorías Activas</h3>
                    <table style="width: 100%; border-collapse: collapse; text-align: left;">
                        <thead><tr><th style="padding: 0.8rem;">Nombre</th><th style="padding: 0.8rem; text-align: center;">Artículos</th><th style="padding: 0.8rem; text-align: center;">Acciones</th></tr></thead>
                        <tbody>
                            <?php if (count($fam_array) > 0): foreach ($fam_array as $fm): ?>
                                <tr style="border-bottom: 1px solid #f1f5f9;">
                                    <td style="padding: 0.8rem; font-weight: bold;"><?php echo htmlspecialchars($fm['nombre']); ?></td>
                                    <td style="padding: 0.8rem; text-align: center;"><span class="badge-stock bg-ok"><?php echo $fm['total_prods']; ?> prod(s)</span></td>
                                    <td style="padding: 0.8rem; text-align: center; display: flex; gap: 0.5rem; justify-content: center;">
                                        <button onclick="abrirModalEditarFamilia(<?php echo $fm['id']; ?>, '<?php echo addslashes($fm['nombre']); ?>')" class="btn-accion">✏️</button>
                                        <form method="POST" action="productos.php?tab=familias" style="margin: 0;" onsubmit="return confirm('¿Eliminar categoría?');">
                                            <input type="hidden" name="familia_id_eliminar" value="<?php echo $fm['id']; ?>">
                                            <button type="submit" name="eliminar_familia" class="btn-accion" style="color: #ef4444; border-color: #fca5a5;">❌</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; else: ?>
                                <tr><td colspan="3" style="padding: 2rem; text-align: center; color: #64748b;">No hay categorías registradas.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </main>

    <!-- MODAL VER LOTES ACTIVOS -->
    <div id="modal-lotes" class="modal-fondo ocultar-impresion" style="display: none;">
        <div class="modal-caja" style="max-width: 520px; width: 100%; background: white; padding: 1.5rem; border-radius: 10px; border-top: 5px solid #3b82f6;">
            <div class="modal-cabecera" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem;">
                <h3 style="margin: 0; color: #1e3a8a;">📅 Lotes Activos: <span id="titulo-lotes-prod"></span></h3>
                <button class="btn-cerrar" onclick="cerrarModal('modal-lotes')" style="background: none; border: none; font-size: 1.2rem; cursor: pointer;">✖</button>
            </div>
            <div id="contenido-lotes" style="max-height: 320px; overflow-y: auto;"></div>
        </div>
    </div>

    <!-- MODAL DE NUEVO PRODUCTO -->
    <div id="modal-nuevo" class="modal-fondo ocultar-impresion" style="display: none;">
        <div class="modal-caja modal-caja-compacto">
            <div class="modal-cabecera" style="margin-bottom: 0.8rem;">
                <h3 style="color: #1e3a8a; margin: 0; font-size: 1.1rem;">📦 Registrar Nuevo Artículo</h3>
                <button class="btn-cerrar" onclick="cerrarModal('modal-nuevo')" style="background: none; border: none; font-size: 1.2rem; cursor: pointer;">X</button>
            </div>
            <form method="POST" enctype="multipart/form-data">
                <div style="display: grid; grid-template-columns: 1.5fr 1fr 1fr 1fr; gap: 0.6rem; margin-bottom: 0.6rem;">
                    <div><label>Código Barras</label><input type="text" name="codigo_barras" required class="input-cliente" style="width: 100%; box-sizing: border-box;"></div>
                    <div><label>Unidad</label><select name="tipo_unidad" class="input-cliente" style="width: 100%;"><option value="und">Unidad (Und)</option><option value="kg">Kilo (Kg)</option><option value="m">Metros (m)</option></select></div>
                    <div><label style="color: #10b981;">Stock Inicial</label><input type="number" step="0.001" name="stock_inicial" required class="input-cliente" value="0" style="width: 100%; box-sizing: border-box;"></div>
                    <div><label style="color: #f59e0b;">Alerta Mín.</label><input type="number" step="0.001" name="stock_minimo" required class="input-cliente" value="5" style="width: 100%; box-sizing: border-box;"></div>
                </div>
                <div style="margin-bottom: 0.6rem;"><label>Descripción del Producto</label><input type="text" name="nombre" required class="input-cliente" style="width: 100%; box-sizing: border-box;"></div>
                <div style="display: grid; grid-template-columns: 1fr 1.5fr; gap: 0.6rem; margin-bottom: 0.6rem;">
                    <div><label style="color: #166534;">Precio Costo ($)</label><input type="number" step="0.01" min="0" name="precio_costo" placeholder="0.00" required class="input-cliente" style="width: 100%; box-sizing: border-box;"></div>
                    <div><label style="color: #1e3a8a;">📷 Foto (Opcional)</label><input type="file" name="imagen_producto" accept="image/*" class="input-cliente" style="width: 100%; box-sizing: border-box; background: #f8fafc;"></div>
                </div>
                <div class="seccion-compacta" style="background: #f0fdf4; border-color: #bbf7d0;">
                    <div><label style="color: #166534;">Detal BCV ($)</label><input type="number" step="0.01" name="precio_usd" required class="input-cliente" style="width: 100%; box-sizing: border-box;"></div>
                    <div><label style="color: #1e40af;">Mayor BCV ($)</label><input type="number" step="0.01" name="precio_mayor_bcv" value="0.00" required class="input-cliente" style="width: 100%; box-sizing: border-box;"></div>
                    <div><label style="color: #9a3412;">Detal Efec ($)</label><input type="number" step="0.01" name="precio_efectivo_detal" value="0.00" required class="input-cliente" style="width: 100%; box-sizing: border-box;"></div>
                    <div><label style="color: #581c87;">Mayor Efec ($)</label><input type="number" step="0.01" name="precio_efectivo_mayor" value="0.00" required class="input-cliente" style="width: 100%; box-sizing: border-box;"></div>
                </div>
                <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 0.6rem; margin-bottom: 1rem;">
                    <div><label>Proveedor</label><select name="proveedor_id" class="input-cliente" style="width: 100%;"><option value="">-- Ninguno --</option><?php foreach($prov_array as $pr): ?><option value="<?php echo $pr['id']; ?>"><?php echo htmlspecialchars($pr['empresa']); ?></option><?php endforeach; ?></select></div>
                    <div><label style="color: #15803d;">Categoría</label><select name="familia_id" class="input-cliente" style="width: 100%;"><option value="">-- Categoría --</option><?php foreach($fam_array as $fm): ?><option value="<?php echo $fm['id']; ?>"><?php echo htmlspecialchars($fm['nombre']); ?></option><?php endforeach; ?></select></div>
                    <div><label style="color: #ef4444;">Vencimiento</label><input type="date" name="fecha_vencimiento" class="input-cliente" style="width: 100%; box-sizing: border-box;"></div>
                </div>
                <button type="submit" name="guardar_producto_integrado" class="btn-login" style="width: 100%; margin: 0; background: #3b82f6; color: white; font-weight: bold; padding: 0.7rem;">Guardar Producto</button>
            </form>
        </div>
    </div>

    <!-- MODAL DE EDITAR PRODUCTO (CON JUSTIFICACIÓN DE CAMBIO DE STOCK) -->
    <div id="modal-editar" class="modal-fondo ocultar-impresion" style="display: none;">
        <div class="modal-caja modal-caja-compacto">
            <div class="modal-cabecera" style="margin-bottom: 0.8rem;">
                <h3 style="color: #f59e0b; margin: 0; font-size: 1.1rem;">✏️ Editar Artículo o Ajustar Stock</h3>
                <button class="btn-cerrar" onclick="cerrarModal('modal-editar')" style="background: none; border: none; font-size: 1.2rem; cursor: pointer;">X</button>
            </div>
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="producto_id_edit" id="edit-id">
                <input type="hidden" id="edit-stock-original" value="0">
                <div style="display: grid; grid-template-columns: 1.5fr 1fr 1fr 1fr; gap: 0.6rem; margin-bottom: 0.6rem;">
                    <div><label>Código Barras</label><input type="text" name="codigo_barras" id="edit-codigo" required class="input-cliente" style="width: 100%; box-sizing: border-box;"></div>
                    <div><label>Unidad</label><select name="tipo_unidad" id="edit-unidad" class="input-cliente" style="width: 100%;"><option value="und">Unidad (Und)</option><option value="kg">Kilo (Kg)</option><option value="m">Metros (m)</option></select></div>
                    <div><label style="color: #b45309;">Stock Actual</label><input type="number" step="0.001" name="stock_actual" id="edit-stock" oninput="verificarCambioStock()" required class="input-cliente" style="width: 100%; box-sizing: border-box;"></div>
                    <div><label style="color: #f59e0b;">Alerta Mín.</label><input type="number" step="0.001" name="stock_minimo" id="edit-minimo" required class="input-cliente" style="width: 100%; box-sizing: border-box;"></div>
                </div>
                <div id="bloque-justificacion-stock" style="display: none; background: #fef2f2; border: 1px solid #fca5a5; border-radius: 6px; padding: 0.75rem; margin-bottom: 0.7rem;">
                    <div style="font-size: 0.85rem; font-weight: bold; color: #991b1b; margin-bottom: 0.5rem;">⚠️ Cambio manual de stock detectado (<span id="txt-diff-stock">0</span>). Justificación obligatoria:</div>
                    <div style="display: grid; grid-template-columns: 1fr 1.5fr; gap: 0.6rem;">
                        <div>
                            <label style="color: #991b1b;">Motivo *</label>
                            <select name="motivo_ajuste" id="edit-motivo-ajuste" class="input-cliente" style="width: 100%; background: white;">
                                <option value="">-- Seleccionar --</option>
                                <option value="Producto vencido">⏳ Producto vencido</option>
                                <option value="Roto / Dañado">💥 Roto / Dañado</option>
                                <option value="Consumo interno">🍽️ Consumo interno</option>
                                <option value="Error de conteo">🔢 Error de conteo / Auditoría</option>
                                <option value="Merma / Extravío">📉 Merma / Extravío</option>
                                <option value="Otro">📝 Otro</option>
                            </select>
                        </div>
                        <div>
                            <label style="color: #991b1b;">Reseña / Detalle *</label>
                            <input type="text" name="resena_ajuste" id="edit-resena-ajuste" placeholder="Ej: Se vencieron 2 unidades..." class="input-cliente" style="width: 100%; box-sizing: border-box; background: white;">
                        </div>
                    </div>
                </div>
                <div style="margin-bottom: 0.6rem;"><label>Descripción del Producto</label><input type="text" name="nombre" id="edit-nombre" required class="input-cliente" style="width: 100%; box-sizing: border-box;"></div>
                <div style="display: grid; grid-template-columns: 1fr 1.5fr; gap: 0.6rem; margin-bottom: 0.6rem; align-items: center;">
                    <div><label style="color: #166534;">Precio Costo ($)</label><input type="number" step="0.01" min="0" name="precio_costo" id="edit-precio-costo" required class="input-cliente" style="width: 100%; box-sizing: border-box;"></div>
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <img id="edit-img-preview" src="" style="width: 40px; height: 40px; object-fit: cover; border-radius: 6px; border: 1px solid #cbd5e1; display: none;">
                        <div style="flex: 1;"><label style="color: #1e3a8a;">📷 Cambiar Foto</label><input type="file" name="imagen_producto" accept="image/*" class="input-cliente" style="width: 100%; box-sizing: border-box; background: #f8fafc;"></div>
                    </div>
                </div>
                <div class="seccion-compacta" style="background: #fffbeb; border-color: #fcd34d;">
                    <div><label style="color: #166534;">Detal BCV ($)</label><input type="number" step="0.01" name="precio_usd" id="edit-precio" required class="input-cliente" style="width: 100%; box-sizing: border-box;"></div>
                    <div><label style="color: #1e40af;">Mayor BCV ($)</label><input type="number" step="0.01" name="precio_mayor_bcv" id="edit-precio-mayor-bcv" required class="input-cliente" style="width: 100%; box-sizing: border-box;"></div>
                    <div><label style="color: #9a3412;">Detal Efec ($)</label><input type="number" step="0.01" name="precio_efectivo_detal" id="edit-precio-efectivo-detal" required class="input-cliente" style="width: 100%; box-sizing: border-box;"></div>
                    <div><label style="color: #581c87;">Mayor Efec ($)</label><input type="number" step="0.01" name="precio_efectivo_mayor" id="edit-precio-efectivo-mayor" required class="input-cliente" style="width: 100%; box-sizing: border-box;"></div>
                </div>
                <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 0.6rem; margin-bottom: 1rem;">
                    <div><label>Proveedor</label><select name="proveedor_id" id="edit-proveedor" class="input-cliente" style="width: 100%;"><option value="">-- Ninguno --</option><?php foreach($prov_array as $pr): ?><option value="<?php echo $pr['id']; ?>"><?php echo htmlspecialchars($pr['empresa']); ?></option><?php endforeach; ?></select></div>
                    <div><label style="color: #15803d;">Categoría</label><select name="familia_id" id="edit-familia" class="input-cliente" style="width: 100%;"><option value="">-- Categoría --</option><?php foreach($fam_array as $fm): ?><option value="<?php echo $fm['id']; ?>"><?php echo htmlspecialchars($fm['nombre']); ?></option><?php endforeach; ?></select></div>
                    <div><label style="color: #ef4444;">Vencimiento</label><input type="date" name="fecha_vencimiento" id="edit-vence" class="input-cliente" style="width: 100%; box-sizing: border-box;"></div>
                </div>
                <button type="submit" name="editar_producto" class="btn-login" style="width: 100%; margin: 0; background: #f59e0b; color: white; font-weight: bold; padding: 0.7rem;">Actualizar Datos</button>
            </form>
        </div>
    </div>

    <!-- MODAL EDITAR COMBO -->
    <div id="modal-editar-combo" class="modal-fondo ocultar-impresion" style="display: none;">
        <div class="modal-caja" style="max-width: 420px; padding: 2rem; background: white; border-radius: 10px; border-top: 5px solid #3b82f6;">
            <div class="modal-cabecera"><h3 style="color: #1e3a8a; margin: 0;">✏️ Editar Combo</h3><button class="btn-cerrar" onclick="cerrarModal('modal-editar-combo')" style="background: none; border: none; font-size: 1.2rem; cursor: pointer;">X</button></div>
            <form method="POST" action="productos.php?tab=combos" enctype="multipart/form-data" style="margin-top: 1rem;">
                <input type="hidden" name="combo_id_edit" id="edit-combo-id">
                <div style="margin-bottom: 1rem;"><label style="font-size: 0.85rem; font-weight: bold;">Nombre del Combo:</label><input type="text" name="nombre_combo" id="edit-combo-nombre" required class="input-cliente" style="width: 100%; box-sizing: border-box; padding: 0.8rem;"></div>
                <div style="margin-bottom: 1rem;"><label style="font-size: 0.85rem; font-weight: bold; color: #065f46;">Precio Especial ($ BCV):</label><input type="number" step="0.01" name="precio_combo" id="edit-combo-precio" required class="input-cliente" style="width: 100%; box-sizing: border-box; padding: 0.8rem;"></div>
                <div style="margin-bottom: 1.5rem; display: flex; align-items: center; gap: 10px;">
                    <img id="edit-combo-img-preview" src="" style="width: 45px; height: 45px; object-fit: cover; border-radius: 6px; border: 1px solid #cbd5e1; display: none;">
                    <div style="flex: 1;"><label style="font-size: 0.85rem; font-weight: bold; color: #1e3a8a;">📷 Foto del Combo:</label><input type="file" name="imagen_combo" accept="image/*" class="input-cliente" style="width: 100%; box-sizing: border-box; padding: 0.5rem; background: #f8fafc;"></div>
                </div>
                <button type="submit" name="editar_combo_maestro" class="btn-login" style="width: 100%; margin: 0; background: #3b82f6; color: white; font-weight: bold; padding: 0.8rem;">Actualizar Combo</button>
            </form>
        </div>
    </div>

    <!-- MODAL EDITAR FAMILIA -->
    <div id="modal-editar-familia" class="modal-fondo ocultar-impresion" style="display: none;">
        <div class="modal-caja" style="max-width: 400px; padding: 2rem; background: white; border-radius: 10px; border-top: 5px solid #10b981;">
            <div class="modal-cabecera"><h3 style="color: #065f46; margin: 0;">✏️ Renombrar Categoría</h3><button class="btn-cerrar" onclick="cerrarModal('modal-editar-familia')" style="background: none; border: none; font-size: 1.2rem; cursor: pointer;">X</button></div>
            <form method="POST" action="productos.php?tab=familias" style="margin-top: 1rem;">
                <input type="hidden" name="familia_id_edit" id="edit-fam-id">
                <div style="margin-bottom: 1.5rem;"><label style="font-size: 0.85rem; font-weight: bold;">Nuevo Nombre:</label><input type="text" name="nombre_familia" id="edit-fam-nombre" required class="input-cliente" style="width: 100%; box-sizing: border-box; padding: 0.8rem;"></div>
                <button type="submit" name="editar_familia" class="btn-login" style="width: 100%; margin: 0; background: #10b981; color: white; font-weight: bold; padding: 0.8rem;">Actualizar</button>
            </form>
        </div>
    </div>

    <!-- MODAL REGISTRAR ENTRADA / NUEVO LOTE -->
    <div id="modal-entrada" class="modal-fondo ocultar-impresion" style="display: none;">
        <div class="modal-caja" style="background: white; padding: 2rem; border-radius: 10px; max-width: 500px; width: 100%;">
            <div class="modal-cabecera" style="display: flex; justify-content: space-between; align-items: center;">
                <h3 style="margin: 0;">📦 Registrar Entrada / Nuevo Lote</h3>
                <button class="btn-cerrar" onclick="cerrarModal('modal-entrada')" style="background: none; border: none; font-size: 1.2rem; cursor: pointer;">X</button>
            </div>
            <form id="form-entrada" action="registrar_entrada.php" method="POST" onsubmit="return validarFormularioEntrada()" style="margin-top: 1rem;">
                <div class="grupo-form ac-wrap" style="margin-bottom: 1rem;">
                    <label style="font-size: 0.85rem; font-weight: bold;">Buscar Producto (Código o Nombre) *</label>
                    <input type="text" id="buscador-entrada" class="input-cliente" placeholder="🔍 Escribe código o nombre y selecciona..." autocomplete="off" oninput="filtrarProductosEntrada()" onfocus="filtrarProductosEntrada()" style="width: 100%; box-sizing: border-box; padding: 0.8rem;">
                    <div id="lista-productos-entrada" class="ac-lista"></div>
                    <input type="hidden" name="producto_id" id="producto-id-oculto">
                </div>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 0.8rem; margin-bottom: 1rem;">
                    <div><label style="font-size: 0.85rem; font-weight: bold;">Cantidad a Sumar *</label><input type="number" step="0.001" min="0.001" name="cantidad" id="entrada-cantidad" required placeholder="Ej: 10" style="width: 100%; box-sizing: border-box; padding: 0.75rem;"></div>
                    <div><label style="font-size: 0.85rem; font-weight: bold; color: #ef4444;">Vencimiento del Lote</label><input type="date" name="fecha_vencimiento" id="entrada-vence" style="width: 100%; box-sizing: border-box; padding: 0.75rem;"></div>
                </div>
                <div class="grupo-form" style="margin-bottom: 1.5rem;"><label style="font-size: 0.85rem; font-weight: bold;">Observación (Proveedor / Factura)</label><input type="text" name="observacion" id="entrada-obs" placeholder="Ej: Factura #1234" style="width: 100%; box-sizing: border-box; padding: 0.8rem;"></div>
                <button type="submit" id="btn-confirmar-entrada" class="btn-login" style="background-color: #f59e0b; color: white; width: 100%; padding: 0.8rem; margin: 0;">Confirmar Entrada</button>
            </form>
        </div>
    </div>

    <script>
        const LOTES_POR_PRODUCTO = <?php echo json_encode($lotes_por_producto, JSON_UNESCAPED_UNICODE); ?>;
        const PRODUCTOS_AC = <?php echo json_encode($productos_autocomplete, JSON_UNESCAPED_UNICODE); ?>;
        const TAMANO_PAGINA = 50;
        let paginaActual = 1;
        let filasCoincidentes = [];
        let todasLasFilas = [];

        document.addEventListener("DOMContentLoaded", () => {
            todasLasFilas = Array.from(document.querySelectorAll('.fila-producto'));
            procesarFiltros();
        });

        function cambiarTab(tab) {
            document.querySelectorAll('.btn-tab').forEach(b => b.classList.remove('activo'));
            document.getElementById('btn-tab-' + tab).classList.add('activo');
            document.getElementById('panel-inventario').style.display = (tab === 'inventario') ? 'block' : 'none';
            document.getElementById('panel-libros').style.display = (tab === 'libros') ? 'block' : 'none';
            document.getElementById('panel-combos').style.display = (tab === 'combos') ? 'block' : 'none';
            document.getElementById('panel-familias').style.display = (tab === 'familias') ? 'block' : 'none';
            window.history.replaceState(null, '', '?tab=' + tab);
        }

        function abrirModal(id) { document.getElementById(id).style.display = 'flex'; }
        function cerrarModal(id) { document.getElementById(id).style.display = 'none'; }

        function abrirModalEntrada() {
            document.getElementById('buscador-entrada').value = '';
            document.getElementById('producto-id-oculto').value = '';
            document.getElementById('entrada-cantidad').value = '';
            document.getElementById('entrada-vence').value = '';
            document.getElementById('entrada-obs').value = '';
            document.getElementById('lista-productos-entrada').style.display = 'none';
            const btn = document.getElementById('btn-confirmar-entrada');
            if (btn) { btn.disabled = false; btn.innerText = 'Confirmar Entrada'; }
            abrirModal('modal-entrada');
            setTimeout(() => document.getElementById('buscador-entrada').focus(), 80);
        }

        function filtrarProductosEntrada() {
            const inp = document.getElementById('buscador-entrada');
            const hid = document.getElementById('producto-id-oculto');
            const lista = document.getElementById('lista-productos-entrada');
            const q = inp.value.toLowerCase().trim();

            hid.value = '';
            const exacto = PRODUCTOS_AC.find(p => (p.codigo || '').toLowerCase() === q && q !== '');
            if (exacto) hid.value = exacto.id;

            const matches = PRODUCTOS_AC.filter(p =>
                (p.codigo || '').toLowerCase().includes(q) ||
                (p.nombre || '').toLowerCase().includes(q)
            ).slice(0, 30);

            lista.innerHTML = '';
            if (matches.length === 0) {
                lista.innerHTML = '<div style="padding:0.7rem; color:#64748b; text-align:center; font-size:0.85rem;">No se encontraron productos</div>';
            } else {
                matches.forEach(p => {
                    const div = document.createElement('div');
                    div.className = 'ac-item';
                    div.innerHTML = `<span><strong>${p.nombre}</strong> <small style="color:#64748b;">(${p.codigo})</small></span><small style="color:#065f46; font-weight:bold;">Disp: ${p.stock}</small>`;
                    div.onmousedown = function(e) {
                        e.preventDefault();
                        hid.value = p.id;
                        inp.value = `${p.codigo} - ${p.nombre}`;
                        lista.style.display = 'none';
                        document.getElementById('entrada-cantidad').focus();
                    };
                    lista.appendChild(div);
                });
            }
            lista.style.display = 'block';
        }

        document.addEventListener('click', function(e) {
            if (!e.target.closest('.ac-wrap')) {
                const l = document.getElementById('lista-productos-entrada');
                if (l) l.style.display = 'none';
            }
        });

        function validarFormularioEntrada() {
            const pid = parseInt(document.getElementById('producto-id-oculto').value) || 0;
            const cant = parseFloat(document.getElementById('entrada-cantidad').value) || 0;
            if (pid <= 0) {
                alert('⚠️ Por favor selecciona un producto de la lista desplegable.');
                document.getElementById('buscador-entrada').focus();
                return false;
            }
            if (cant <= 0) {
                alert('⚠️ Ingresa una cantidad mayor a 0.');
                return false;
            }
            const btn = document.getElementById('btn-confirmar-entrada');
            if (btn) { btn.disabled = true; btn.innerText = 'Guardando...'; }
            return true;
        }

        function abrirModalLotes(prodId, nombreProd, unidad) {
            document.getElementById('titulo-lotes-prod').innerText = nombreProd;
            const lotes = LOTES_POR_PRODUCTO[prodId] || [];
            const cont = document.getElementById('contenido-lotes');
            if (lotes.length === 0) {
                cont.innerHTML = '<p style="text-align:center; color:#64748b; padding:1rem;">No hay lotes individuales registrados aún. Al registrar una nueva entrada con fecha de vencimiento aparecerán aquí.</p>';
            } else {
                let html = '<table class="tabla-libro"><thead><tr><th>Cantidad</th><th>Vencimiento</th><th>Ingreso</th><th>Nota</th></tr></thead><tbody>';
                const hoy = new Date().toISOString().split('T')[0];
                lotes.forEach(l => {
                    let fv = l.fecha_vencimiento ? l.fecha_vencimiento.split('-').reverse().join('/') : 'Sin fecha';
                    let color = (l.fecha_vencimiento && l.fecha_vencimiento <= hoy) ? '#ef4444' : '#334155';
                    let fi = l.fecha_ingreso ? l.fecha_ingreso.substring(0, 10).split('-').reverse().join('/') : '-';
                    html += `<tr><td style="font-weight:bold; color:#065f46;">${parseFloat(l.cantidad)} ${unidad}</td><td style="font-weight:bold; color:${color};">${fv}</td><td style="font-size:0.82rem; color:#64748b;">${fi}</td><td style="font-size:0.82rem;">${l.observacion || '-'}</td></tr>`;
                });
                html += '</tbody></table>';
                cont.innerHTML = html;
            }
            abrirModal('modal-lotes');
        }

        function verificarCambioStock() {
            const orig = parseFloat(document.getElementById('edit-stock-original').value) || 0;
            const nuevo = parseFloat(document.getElementById('edit-stock').value);
            const bloque = document.getElementById('bloque-justificacion-stock');
            const selMot = document.getElementById('edit-motivo-ajuste');
            const inpRes = document.getElementById('edit-resena-ajuste');
            const txtDiff = document.getElementById('txt-diff-stock');

            if (!isNaN(nuevo) && Math.abs(nuevo - orig) > 0.0001) {
                const diff = Math.round((nuevo - orig) * 1000) / 1000;
                txtDiff.innerText = (diff > 0 ? '+' : '') + diff;
                bloque.style.display = 'block';
                selMot.required = true;
                inpRes.required = true;
            } else {
                bloque.style.display = 'none';
                selMot.required = false;
                inpRes.required = false;
                selMot.value = '';
                inpRes.value = '';
            }
        }

        function abrirModalEditar(id, codigo, nombre, precio, stock, minimo, proveedor, familia, vence, unidad, p_mayor_bcv, p_efec_detal, p_efec_mayor, precio_costo, imagen) {
            document.getElementById('edit-id').value = id;
            document.getElementById('edit-codigo').value = codigo;
            document.getElementById('edit-nombre').value = nombre;
            document.getElementById('edit-precio').value = precio;
            document.getElementById('edit-stock').value = stock;
            document.getElementById('edit-stock-original').value = stock;
            document.getElementById('edit-minimo').value = minimo;
            document.getElementById('edit-proveedor').value = proveedor;
            document.getElementById('edit-familia').value = familia;
            document.getElementById('edit-vence').value = vence;
            document.getElementById('edit-unidad').value = unidad;
            document.getElementById('edit-precio-mayor-bcv').value = p_mayor_bcv;
            document.getElementById('edit-precio-efectivo-detal').value = p_efec_detal;
            document.getElementById('edit-precio-efectivo-mayor').value = p_efec_mayor;
            document.getElementById('edit-precio-costo').value = precio_costo;
            verificarCambioStock();
            const preview = document.getElementById('edit-img-preview');
            if (imagen && imagen !== '') { preview.src = imagen; preview.style.display = 'block'; }
            else { preview.src = ''; preview.style.display = 'none'; }
            abrirModal('modal-editar');
        }

        function abrirModalEditarCombo(id, nombre, precio, imagen) {
            document.getElementById('edit-combo-id').value = id;
            document.getElementById('edit-combo-nombre').value = nombre.replace('COMBO: ', '');
            document.getElementById('edit-combo-precio').value = precio;
            const preview = document.getElementById('edit-combo-img-preview');
            if (preview) {
                if (imagen && imagen !== '') { preview.src = imagen; preview.style.display = 'block'; }
                else { preview.src = ''; preview.style.display = 'none'; }
            }
            abrirModal('modal-editar-combo');
        }

        function abrirModalEditarFamilia(id, nombre) {
            document.getElementById('edit-fam-id').value = id;
            document.getElementById('edit-fam-nombre').value = nombre;
            abrirModal('modal-editar-familia');
        }

        let filtroStockActual = 'todos';
        let filtroVenceActual = 'todos';

        function cambiarFiltroBoton(boton) {
            const tipo = boton.getAttribute('data-tipo');
            document.querySelectorAll(`.btn-filtro[data-tipo="${tipo}"]`).forEach(b => b.classList.remove('activo'));
            boton.classList.add('activo');
            if (tipo === 'stock') filtroStockActual = boton.getAttribute('data-val');
            if (tipo === 'vence') filtroVenceActual = boton.getAttribute('data-val');
            procesarFiltros();
        }

        let temporizadorBusqueda = null;
        document.getElementById('buscar-tabla').addEventListener('input', () => {
            clearTimeout(temporizadorBusqueda);
            temporizadorBusqueda = setTimeout(procesarFiltros, 300);
        });
        document.getElementById('filtro-proveedor').addEventListener('change', procesarFiltros);
        document.getElementById('filtro-familia').addEventListener('change', procesarFiltros);

        function procesarFiltros() {
            let texto = document.getElementById('buscar-tabla').value.toLowerCase().trim();
            let provId = document.getElementById('filtro-proveedor').value;
            let famId = document.getElementById('filtro-familia').value;

            filasCoincidentes = todasLasFilas.filter(fila => {
                let codigo = fila.querySelector('.col-codigo').innerText.toLowerCase();
                let nombre = fila.querySelector('.col-nombre').innerText.toLowerCase();
                return (texto === '' || codigo.includes(texto) || nombre.includes(texto))
                    && (provId === '' || fila.getAttribute('data-prov-id') === provId)
                    && (famId === '' || fila.getAttribute('data-fam-id') === famId)
                    && (filtroStockActual === 'todos' || fila.getAttribute('data-stock-status') === filtroStockActual)
                    && (filtroVenceActual === 'todos' || fila.getAttribute('data-vence-status') === filtroVenceActual);
            });

            paginaActual = 1;
            actualizarTablaPaginada();
        }

        function cambiarPagina(delta) { paginaActual += delta; actualizarTablaPaginada(); }

        function actualizarTablaPaginada() {
            todasLasFilas.forEach(f => f.style.display = 'none');
            let total = filasCoincidentes.length;
            let totalPaginas = Math.ceil(total / TAMANO_PAGINA) || 1;
            if (paginaActual < 1) paginaActual = 1;
            if (paginaActual > totalPaginas) paginaActual = totalPaginas;

            let inicio = (paginaActual - 1) * TAMANO_PAGINA;
            let fin = Math.min(inicio + TAMANO_PAGINA, total);
            for (let i = inicio; i < fin; i++) {
                filasCoincidentes[i].style.display = '';
                filasCoincidentes[i].querySelector('.col-num').innerText = (i + 1);
            }

            let sinRes = document.getElementById('sin-resultados');
            if (sinRes) sinRes.style.display = (total === 0) ? '' : 'none';
            document.getElementById('info-paginacion').innerText = total > 0 ? `Mostrando ${inicio + 1} - ${fin} de ${total} productos (Página ${paginaActual} de ${totalPaginas})` : `0 productos encontrados`;
            document.getElementById('btn-ant').disabled = (paginaActual === 1);
            document.getElementById('btn-sig').disabled = (paginaActual === totalPaginas || total === 0);
        }

        function imprimirCompleto() {
            document.body.classList.remove('imprimiendo-libros');
            todasLasFilas.forEach(f => f.style.display = 'none');
            filasCoincidentes.forEach((f, index) => {
                f.style.display = '';
                f.querySelector('.col-num').innerText = (index + 1);
            });
            window.print();
            actualizarTablaPaginada();
        }

        function imprimirLibrosPDF() {
            document.body.classList.add('imprimiendo-libros');
            window.print();
            setTimeout(() => document.body.classList.remove('imprimiendo-libros'), 500);
        }
    </script>
</body>
</html>