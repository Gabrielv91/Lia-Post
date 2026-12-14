<?php
session_start();
if (!isset($_SESSION['usuario_id']) || !in_array($_SESSION['usuario_rol'], ['admin', 'almacenista', 'superadmin']) || !isset($_SESSION['id_negocio'])) {
    header("Location: index.php");
    exit;
}

require_once 'conexion.php';
$id_negocio = intval($_SESSION['id_negocio']);
$usuario_id = intval($_SESSION['usuario_id']);

// =========================================================================
// 1. AUTO-PARCHE DE TABLAS Y COLUMNAS (SEGURO, NO BORRA NADA)
// =========================================================================
$parches = [
    'lotes_productos' => [
        'factura_id'   => "INT NULL AFTER id_negocio",
        'lote_fabrica' => "VARCHAR(100) NULL AFTER producto_id",
        'costo_usd'    => "DECIMAL(10,2) NULL AFTER cantidad"
    ],
    'movimientos_inventario' => [
        'lote_fabrica' => "VARCHAR(100) NULL",
        'costo_usd'    => "DECIMAL(10,2) NULL",
        'num_factura'  => "VARCHAR(100) NULL"
    ],
    'facturas_proveedores' => [
        'moneda_factura' => "VARCHAR(10) DEFAULT 'usd'",
        'tasa_factura'   => "DECIMAL(10,4) DEFAULT 1.0000",
        'iva_pct'        => "DECIMAL(5,2) DEFAULT 16.00"
    ],
    'abonos_proveedores' => [
        'usuario_id'   => "INT NULL AFTER id_negocio",
        'moneda_pago'  => "VARCHAR(10) DEFAULT 'usd'",
        'monto_moneda' => "DECIMAL(12,2) DEFAULT 0.00",
        'tasa_cambio'  => "DECIMAL(10,4) DEFAULT 1.0000"
    ]
];
foreach ($parches as $tabla => $cols) {
    $chk_t = $conexion->query("SHOW TABLES LIKE '$tabla'");
    if ($chk_t && $chk_t->num_rows > 0) {
        foreach ($cols as $col => $def) {
            $chk_c = $conexion->query("SHOW COLUMNS FROM $tabla LIKE '$col'");
            if ($chk_c && $chk_c->num_rows == 0) {
                $conexion->query("ALTER TABLE $tabla ADD $col $def");
            }
        }
    }
}

$conexion->query("CREATE TABLE IF NOT EXISTS detalle_compras (
    id INT AUTO_INCREMENT PRIMARY KEY,
    id_negocio INT NOT NULL,
    factura_id INT NOT NULL,
    producto_id INT NOT NULL,
    cantidad DECIMAL(10,3) NOT NULL,
    costo_base_usd DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    es_exento TINYINT(1) NOT NULL DEFAULT 0,
    iva_pct DECIMAL(5,2) NOT NULL DEFAULT 16.00,
    costo_unitario_usd DECIMAL(10,2) NOT NULL,
    costo_unitario_bs DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    costo_anterior_usd DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    variacion_pct DECIMAL(8,2) NOT NULL DEFAULT 0.00,
    margen_pct DECIMAL(6,2) NULL,
    nuevo_precio_venta_usd DECIMAL(10,2) NULL,
    descuento_pct DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    subtotal_usd DECIMAL(12,2) NOT NULL,
    lote_fabrica VARCHAR(100) NULL,
    fecha_vencimiento DATE NULL,
    fecha DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_dc_fac (id_negocio, factura_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

function subirImagenCompraProd($input_name) {
    if (isset($_FILES[$input_name]) && $_FILES[$input_name]['error'] === UPLOAD_ERR_OK) {
        $dir = 'img/productos/';
        if (!is_dir($dir)) mkdir($dir, 0777, true);
        $ext = strtolower(pathinfo($_FILES[$input_name]['name'], PATHINFO_EXTENSION));
        $permitidos = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
        if (in_array($ext, $permitidos)) {
            $ruta_destino = $dir . 'prod_' . time() . '_' . rand(1000, 9999) . '.' . $ext;
            if (move_uploaded_file($_FILES[$input_name]['tmp_name'], $ruta_destino)) {
                return $ruta_destino;
            }
        }
    }
    return null;
}

// =========================================================================
// 2. ENDPOINTS AJAX (CREAR PROVEEDOR, CREAR PRODUCTO Y BUSCAR FACTURA)
// =========================================================================
if (isset($_POST['accion_ajax']) && $_POST['accion_ajax'] === 'crear_proveedor_rapido') {
    header('Content-Type: application/json; charset=UTF-8');
    $empresa  = trim($_POST['empresa'] ?? '');
    $vendedor = trim($_POST['vendedor'] ?? '');
    $telefono = trim($_POST['telefono'] ?? '');

    if ($empresa === '') {
        echo json_encode(['ok' => false, 'error' => 'El nombre de la empresa es obligatorio.']);
        exit;
    }

    $stmt_p = $conexion->prepare("INSERT INTO proveedores (id_negocio, empresa, vendedor, telefono) VALUES (?, ?, ?, ?)");
    $stmt_p->bind_param("isss", $id_negocio, $empresa, $vendedor, $telefono);
    if ($stmt_p->execute()) {
        echo json_encode([
            'ok' => true,
            'proveedor' => [
                'id'      => $conexion->insert_id,
                'empresa' => $empresa
            ]
        ]);
    } else {
        echo json_encode(['ok' => false, 'error' => 'Error al registrar proveedor: ' . $conexion->error]);
    }
    $stmt_p->close();
    exit;
}

if (isset($_POST['accion_ajax']) && $_POST['accion_ajax'] === 'crear_producto_rapido') {
    header('Content-Type: application/json; charset=UTF-8');
    $codigo    = trim($_POST['codigo_barras'] ?? '');
    $nombre    = trim($_POST['nombre'] ?? '');
    $unidad    = in_array($_POST['tipo_unidad'] ?? 'und', ['und', 'kg', 'm']) ? $_POST['tipo_unidad'] : 'und';
    $stock_min = floatval($_POST['stock_minimo'] ?? 5);
    $fam_id    = !empty($_POST['familia_id']) ? intval($_POST['familia_id']) : null;
    $ruta_img  = subirImagenCompraProd('imagen_producto');

    if ($codigo === '' || $nombre === '') {
        echo json_encode(['ok' => false, 'error' => 'El código y el nombre son obligatorios.']);
        exit;
    }

    $stmt_chk = $conexion->prepare("SELECT id FROM productos WHERE codigo_barras = ? AND id_negocio = ? LIMIT 1");
    $stmt_chk->bind_param("si", $codigo, $id_negocio);
    $stmt_chk->execute();
    if ($stmt_chk->get_result()->num_rows > 0) {
        echo json_encode(['ok' => false, 'error' => "Ya existe un producto con el código '$codigo'."]);
        exit;
    }
    $stmt_chk->close();

    $stmt_ins = $conexion->prepare("INSERT INTO productos (id_negocio, codigo_barras, nombre, precio_usd, precio_mayor_bcv, precio_efectivo_detal, precio_efectivo_mayor, tipo_unidad, stock, stock_minimo, familia_id, precio_costo, imagen) VALUES (?, ?, ?, 0, 0, 0, 0, ?, 0, ?, ?, 0, ?)");
    $stmt_ins->bind_param("isssdis", $id_negocio, $codigo, $nombre, $unidad, $stock_min, $fam_id, $ruta_img);
    if ($stmt_ins->execute()) {
        $nuevo_id = $conexion->insert_id;
        echo json_encode([
            'ok' => true,
            'producto' => [
                'id'           => $nuevo_id,
                'codigo'       => $codigo,
                'nombre'       => $nombre,
                'stock'        => 0,
                'unidad'       => $unidad,
                'costo'        => 0,
                'precio_venta' => 0,
                'p_mayor_bcv'  => 0,
                'p_detal_efec' => 0,
                'p_mayor_efec' => 0
            ]
        ]);
    } else {
        echo json_encode(['ok' => false, 'error' => 'Error al crear producto: ' . $conexion->error]);
    }
    $stmt_ins->close();
    exit;
}

if (isset($_GET['accion_ajax']) && $_GET['accion_ajax'] === 'buscar_factura') {
    header('Content-Type: application/json; charset=UTF-8');
    $q = trim($_GET['q'] ?? '');
    $like = '%' . $q . '%';
    $stmt_bf = $conexion->prepare("
        SELECT fp.id, fp.num_factura, fp.fecha_emision, fp.fecha_vencimiento, fp.total_usd, fp.deuda_usd,
               pr.empresa as proveedor,
               (SELECT COUNT(*) FROM detalle_compras dc WHERE dc.factura_id = fp.id AND dc.id_negocio = fp.id_negocio) as total_items
        FROM facturas_proveedores fp
        JOIN proveedores pr ON fp.proveedor_id = pr.id
        WHERE fp.id_negocio = ? AND (fp.num_factura LIKE ? OR pr.empresa LIKE ?)
        ORDER BY fp.id DESC
        LIMIT 25
    ");
    $stmt_bf->bind_param("iss", $id_negocio, $like, $like);
    $stmt_bf->execute();
    $res_bf = $stmt_bf->get_result();
    $lista = [];
    while ($r = $res_bf->fetch_assoc()) $lista[] = $r;
    $stmt_bf->close();
    echo json_encode(['ok' => true, 'facturas' => $lista]);
    exit;
}

// =========================================================================
// 3. DATOS DEL NEGOCIO (NOMBRE Y TASA)
// =========================================================================
$nombre_negocio = 'Lia POS';
$tasa_actual = 36.50;
$q_neg = $conexion->query("SELECT nombre, tasa_dia FROM negocios WHERE id = $id_negocio LIMIT 1");
if ($q_neg && $q_neg->num_rows > 0) {
    $fn = $q_neg->fetch_assoc();
    if (!empty($fn['nombre'])) $nombre_negocio = $fn['nombre'];
    if (floatval($fn['tasa_dia']) > 0) $tasa_actual = floatval($fn['tasa_dia']);
}

$mensaje = '';
$tipo_msg = 'ok';
$factura_guardada_id = isset($_GET['guardada_id']) ? intval($_GET['guardada_id']) : 0;

// =========================================================================
// 4. PROCESAR GUARDADO DE FACTURA DE COMPRA COMPLETA
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['guardar_compra_completa'])) {
    $proveedor_id   = intval($_POST['proveedor_id'] ?? 0);
    $num_factura    = trim($_POST['num_factura'] ?? '');
    $fecha_emision  = $_POST['fecha_emision'] ?? date('Y-m-d');
    $condicion_pago = ($_POST['condicion_pago'] ?? 'credito') === 'contado' ? 'contado' : 'credito';
    $fecha_vence    = ($condicion_pago === 'contado') ? $fecha_emision : ($_POST['fecha_vencimiento'] ?? date('Y-m-d', strtotime('+15 days')));
    $moneda_fac     = ($_POST['moneda_factura'] ?? 'usd') === 'bs' ? 'bs' : 'usd';
    $tasa_fac       = ($moneda_fac === 'bs') ? floatval($_POST['tasa_factura'] ?? $tasa_actual) : $tasa_actual;
    if ($tasa_fac <= 0) $tasa_fac = $tasa_actual;
    $iva_global     = floatval($_POST['iva_pct_global'] ?? 16);
    if ($iva_global < 0) $iva_global = 0;
    $metodo_contado = trim($_POST['metodo_pago_contado'] ?? 'efectivo_usd');
    $ref_contado    = trim($_POST['referencia_contado'] ?? '');
    $items          = json_decode($_POST['items_json'] ?? '[]', true);

    if ($proveedor_id <= 0 || $num_factura === '' || !is_array($items) || count($items) === 0) {
        $mensaje = "❌ Debes seleccionar un proveedor, ingresar el N° de factura y precargar al menos un producto.";
        $tipo_msg = 'error';
    } else {
        $stmt_dup = $conexion->prepare("SELECT id FROM facturas_proveedores WHERE id_negocio = ? AND proveedor_id = ? AND num_factura = ? LIMIT 1");
        $stmt_dup->bind_param("iis", $id_negocio, $proveedor_id, $num_factura);
        $stmt_dup->execute();
        $existe_dup = $stmt_dup->get_result()->num_rows > 0;
        $stmt_dup->close();

        if ($existe_dup) {
            $mensaje = "⚠️ La factura #$num_factura ya fue cargada anteriormente para este proveedor. Verifícala en el buscador de facturas.";
            $tipo_msg = 'error';
        } else {
            $conexion->begin_transaction();
            try {
                $total_factura_usd = 0;
                foreach ($items as $it) {
                    $total_factura_usd += floatval($it['subtotal_usd']);
                }
                $total_factura_usd = round($total_factura_usd, 2);
                $deuda_inicial = ($condicion_pago === 'credito') ? $total_factura_usd : 0.00;

                // 1. Insertar en facturas_proveedores
                $stmt_fac = $conexion->prepare("INSERT INTO facturas_proveedores (id_negocio, proveedor_id, num_factura, fecha_emision, fecha_vencimiento, total_usd, deuda_usd, moneda_factura, tasa_factura, iva_pct) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt_fac->bind_param("iisssddsdd", $id_negocio, $proveedor_id, $num_factura, $fecha_emision, $fecha_vence, $total_factura_usd, $deuda_inicial, $moneda_fac, $tasa_fac, $iva_global);
                $stmt_fac->execute();
                $factura_id = $conexion->insert_id;
                $stmt_fac->close();

                // 1.5 Si es PAGADA DE CONTADO, registrar en abonos_proveedores
                if ($condicion_pago === 'contado' && $total_factura_usd > 0) {
                    $m_low = strtolower($metodo_contado);
                    $es_bs_pago = (strpos($m_low, 'bs') !== false || strpos($m_low, 'movil') !== false || strpos($m_low, 'biopago') !== false || strpos($m_low, 'punto') !== false);
                    $moneda_pago_db = $es_bs_pago ? 'bs' : 'usd';
                    $tasa_pago_db   = $es_bs_pago ? $tasa_fac : 1.0000;
                    $monto_mon_db   = $es_bs_pago ? round($total_factura_usd * $tasa_fac, 2) : $total_factura_usd;
                    $ref_pago_db    = ($ref_contado !== '') ? $ref_contado : 'Pago de Contado';

                    $stmt_ab = $conexion->prepare("INSERT INTO abonos_proveedores (id_negocio, usuario_id, factura_id, monto_usd, metodo_pago, referencia, moneda_pago, monto_moneda, tasa_cambio) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt_ab->bind_param("iiidsssdd", $id_negocio, $usuario_id, $factura_id, $total_factura_usd, $metodo_contado, $ref_pago_db, $moneda_pago_db, $monto_mon_db, $tasa_pago_db);
                    $stmt_ab->execute();
                    $stmt_ab->close();
                }

                // 2. Procesar cada artículo precargado
                foreach ($items as $it) {
                    $prod_id       = intval($it['producto_id']);
                    $cant          = round(floatval($it['cantidad']), 3);
                    $costo_base_u  = round(floatval($it['costo_base_usd']), 2);
                    $es_exento     = intval($it['es_exento'] ?? 0) ? 1 : 0;
                    $iva_it        = $es_exento ? 0.00 : round(floatval($it['iva_pct'] ?? $iva_global), 2);
                    $costo_final_u = round(floatval($it['costo_final_usd']), 2);
                    $costo_final_b = round(floatval($it['costo_final_bs']), 2);
                    $desc_pct      = round(floatval($it['descuento_pct'] ?? 0), 2);
                    $sub_usd       = round(floatval($it['subtotal_usd']), 2);
                    $margen_pct    = (isset($it['margen_pct']) && $it['margen_pct'] !== '' && $it['margen_pct'] !== null) ? round(floatval($it['margen_pct']), 2) : null;
                    $nuevo_pv_usd  = (isset($it['nuevo_precio_venta_usd']) && floatval($it['nuevo_precio_venta_usd']) > 0) ? round(floatval($it['nuevo_precio_venta_usd']), 2) : null;
                    $nuevo_mb_usd  = (isset($it['nuevo_mayor_bcv']) && floatval($it['nuevo_mayor_bcv']) > 0) ? round(floatval($it['nuevo_mayor_bcv']), 2) : null;
                    $nuevo_de_usd  = (isset($it['nuevo_detal_efec']) && floatval($it['nuevo_detal_efec']) > 0) ? round(floatval($it['nuevo_detal_efec']), 2) : null;
                    $nuevo_me_usd  = (isset($it['nuevo_mayor_efec']) && floatval($it['nuevo_mayor_efec']) > 0) ? round(floatval($it['nuevo_mayor_efec']), 2) : null;
                    $lote_fab      = trim($it['lote_fabrica'] ?? '');
                    $lote_fab_db   = ($lote_fab !== '') ? $lote_fab : null;
                    $fv_item       = trim($it['fecha_vencimiento'] ?? '');
                    $fv_item_db    = ($fv_item !== '') ? $fv_item : null;

                    if ($prod_id <= 0 || $cant <= 0) continue;

                    $q_st = $conexion->query("SELECT stock, precio_costo, precio_usd, precio_mayor_bcv, precio_efectivo_detal, precio_efectivo_mayor FROM productos WHERE id = $prod_id AND id_negocio = $id_negocio FOR UPDATE");
                    $row_p = ($q_st && $q_st->num_rows > 0) ? $q_st->fetch_assoc() : ['stock' => 0, 'precio_costo' => 0, 'precio_usd' => 0, 'precio_mayor_bcv' => 0, 'precio_efectivo_detal' => 0, 'precio_efectivo_mayor' => 0];
                    $stock_ant = floatval($row_p['stock']);
                    $costo_ant = floatval($row_p['precio_costo']);
                    $stock_nvo = round($stock_ant + $cant, 3);
                    $var_pct   = ($costo_ant > 0) ? round((($costo_final_u - $costo_ant) / $costo_ant) * 100, 2) : 0.00;

                    $pv_final = ($nuevo_pv_usd !== null) ? $nuevo_pv_usd : floatval($row_p['precio_usd']);
                    $mb_final = ($nuevo_mb_usd !== null) ? $nuevo_mb_usd : floatval($row_p['precio_mayor_bcv']);
                    $de_final = ($nuevo_de_usd !== null) ? $nuevo_de_usd : floatval($row_p['precio_efectivo_detal']);
                    $me_final = ($nuevo_me_usd !== null) ? $nuevo_me_usd : floatval($row_p['precio_efectivo_mayor']);

                    $stmt_dc = $conexion->prepare("INSERT INTO detalle_compras (id_negocio, factura_id, producto_id, cantidad, costo_base_usd, es_exento, iva_pct, costo_unitario_usd, costo_unitario_bs, costo_anterior_usd, variacion_pct, margen_pct, nuevo_precio_venta_usd, descuento_pct, subtotal_usd, lote_fabrica, fecha_vencimiento) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt_dc->bind_param("iiiddidddddddddss", $id_negocio, $factura_id, $prod_id, $cant, $costo_base_u, $es_exento, $iva_it, $costo_final_u, $costo_final_b, $costo_ant, $var_pct, $margen_pct, $nuevo_pv_usd, $desc_pct, $sub_usd, $lote_fab_db, $fv_item_db);
                    $stmt_dc->execute();
                    $stmt_dc->close();

                    $stmt_up = $conexion->prepare("UPDATE productos SET stock = ?, precio_costo = ?, precio_usd = ?, precio_mayor_bcv = ?, precio_efectivo_detal = ?, precio_efectivo_mayor = ?, proveedor_id = ? WHERE id = ? AND id_negocio = ?");
                    $stmt_up->bind_param("ddddddiii", $stock_nvo, $costo_final_u, $pv_final, $mb_final, $de_final, $me_final, $proveedor_id, $prod_id, $id_negocio);
                    $stmt_up->execute();
                    $stmt_up->close();

                    $obs_lote = "Compra Fac #$num_factura" . ($lote_fab !== '' ? " | Lote: $lote_fab" : "");
                    $stmt_lt = $conexion->prepare("INSERT INTO lotes_productos (id_negocio, factura_id, producto_id, lote_fabrica, cantidad, costo_usd, fecha_vencimiento, observacion) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt_lt->bind_param("iiisddss", $id_negocio, $factura_id, $prod_id, $lote_fab_db, $cant, $costo_final_u, $fv_item_db, $obs_lote);
                    $stmt_lt->execute();
                    $stmt_lt->close();

                    $q_fv = $conexion->query("SELECT MIN(fecha_vencimiento) as prox FROM lotes_productos WHERE id_negocio = $id_negocio AND producto_id = $prod_id AND cantidad > 0 AND fecha_vencimiento IS NOT NULL");
                    $prox_fv = ($q_fv && $q_fv->num_rows > 0) ? $q_fv->fetch_assoc()['prox'] : null;
                    if ($prox_fv !== null) {
                        $stmt_fv = $conexion->prepare("UPDATE productos SET fecha_vencimiento = ? WHERE id = ? AND id_negocio = ?");
                        $stmt_fv->bind_param("sii", $prox_fv, $prod_id, $id_negocio);
                        $stmt_fv->execute();
                        $stmt_fv->close();
                    }

                    $motivo_k = "Compra a Proveedor";
                    $tag_iva = $es_exento ? "Exento" : "+IVA {$iva_it}%";
                    $obs_k = "Fac #$num_factura ($tag_iva" . ($moneda_fac === 'bs' ? " | Tasa: " . number_format($tasa_fac, 2, '.', '') . " Bs" : " | USD") . ")";
                    $stmt_k = $conexion->prepare("INSERT INTO movimientos_inventario (id_negocio, producto_id, usuario_id, tipo_movimiento, cantidad, observacion, motivo, stock_anterior, stock_nuevo, fecha_vencimiento, lote_fabrica, costo_usd, num_factura) VALUES (?, ?, ?, 'entrada', ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt_k->bind_param("iiidssddssds", $id_negocio, $prod_id, $usuario_id, $cant, $obs_k, $motivo_k, $stock_ant, $stock_nvo, $fv_item_db, $lote_fab_db, $costo_final_u, $num_factura);
                    $stmt_k->execute();
                    $stmt_k->close();
                }

                $conexion->commit();
                header("Location: compras.php?guardada_id=" . $factura_id);
                exit;
            } catch (Exception $e) {
                $conexion->rollback();
                $mensaje = "❌ Error al guardar la factura: " . $e->getMessage();
                $tipo_msg = 'error';
            }
        }
    }
}

// =========================================================================
// 5. CONSULTAS BASE PARA SELECTORES
// =========================================================================
$proveedores = [];
$q_pr = $conexion->query("SELECT id, empresa FROM proveedores WHERE id_negocio = $id_negocio ORDER BY empresa ASC");
if ($q_pr) { while ($r = $q_pr->fetch_assoc()) $proveedores[] = $r; }

$familias = [];
$q_fm = $conexion->query("SELECT id, nombre FROM familias WHERE id_negocio = $id_negocio ORDER BY nombre ASC");
if ($q_fm) { while ($r = $q_fm->fetch_assoc()) $familias[] = $r; }

$productos_ac = [];
$q_pd = $conexion->query("SELECT id, codigo_barras, nombre, stock, tipo_unidad, precio_costo, precio_usd, precio_mayor_bcv, precio_efectivo_detal, precio_efectivo_mayor FROM productos WHERE id_negocio = $id_negocio AND nombre NOT LIKE 'COMBO:%' ORDER BY nombre ASC");
if ($q_pd) {
    while ($p = $q_pd->fetch_assoc()) {
        $productos_ac[] = [
            'id'           => intval($p['id']),
            'codigo'       => $p['codigo_barras'],
            'nombre'       => $p['nombre'],
            'stock'        => floatval($p['stock']),
            'unidad'       => $p['tipo_unidad'],
            'costo'        => floatval($p['precio_costo']),
            'precio_venta' => floatval($p['precio_usd']),
            'p_mayor_bcv'  => floatval($p['precio_mayor_bcv']),
            'p_detal_efec' => floatval($p['precio_efectivo_detal']),
            'p_mayor_efec' => floatval($p['precio_efectivo_mayor'])
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Factura de Compras - <?php echo htmlspecialchars($nombre_negocio); ?></title>
    <link rel="stylesheet" href="css/style.css?v=<?php echo time(); ?>">
    <style>
        .wrap-compras { max-width: 1440px; margin: 1.2rem auto; padding: 0 1.2rem; box-sizing: border-box; }
        .card-panel { background: white; border-radius: 10px; box-shadow: 0 4px 10px rgba(0,0,0,0.05); padding: 1.2rem 1.4rem; margin-bottom: 1.1rem; }
        .flex-cabecera { display: flex; flex-wrap: wrap; gap: 0.7rem; align-items: flex-end; }
        .flex-cabecera > div { flex: 1 1 130px; min-width: 115px; }
        .flex-cabecera > div.col-prov { flex: 2.2 1 240px; }
        .bloque-contado { display: none; margin-top: 0.9rem; padding: 0.85rem 1rem; background: #f0fdf4; border: 1px dashed #4ade80; border-radius: 8px; grid-template-columns: 1.4fr 1.6fr; gap: 0.8rem; align-items: end; }
        .grid-item-1 { display: grid; grid-template-columns: 2.5fr 0.75fr 1fr 0.7fr 1fr 1fr 1fr; gap: 0.65rem; align-items: end; margin-bottom: 0.75rem; }
        .bloque-precios-compra { background: #f8fafc; padding: 0.85rem; border-radius: 8px; border: 1px solid #e2e8f0; }
        .barra-analisis { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.8rem; margin-bottom: 0.75rem; padding-bottom: 0.6rem; border-bottom: 1px dashed #cbd5e1; }
        .grid-4-precios { display: grid; grid-template-columns: repeat(4, 1fr); gap: 0.7rem; }
        .card-precio { background: white; border: 1px solid #cbd5e1; border-radius: 7px; padding: 0.55rem 0.65rem; }
        .card-precio .cab-p { display: flex; justify-content: space-between; align-items: center; font-size: 0.76rem; font-weight: bold; margin-bottom: 0.35rem; }
        .card-precio .par-inputs { display: grid; grid-template-columns: 0.85fr 1.15fr; gap: 0.4rem; }
        .ref-bs-mini { font-size: 0.74rem; color: #2563eb; font-weight: bold; margin-top: 0.3rem; text-align: right; }
        .barra-btn-agregar { display: flex; justify-content: flex-end; align-items: center; gap: 0.6rem; margin-top: 0.85rem; padding-top: 0.7rem; border-top: 1px dashed #cbd5e1; }
        .lbl { font-size: 0.75rem; font-weight: bold; color: #475569; text-transform: uppercase; display: block; margin-bottom: 0.25rem; }
        .inp { width: 100%; box-sizing: border-box; padding: 0.52rem 0.6rem; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.88rem; background: white; }
        .inp:focus { outline: none; border-color: #2563eb; box-shadow: 0 0 0 2px rgba(37,99,235,0.15); }
        .btn-add-prov { background: #3b82f6; color: white; border: none; border-radius: 6px; padding: 0 0.75rem; height: 37px; font-size: 1.15rem; font-weight: bold; cursor: pointer; flex-shrink: 0; }
        .btn-add-prov:hover { background: #2563eb; }
        .ac-wrap { position: relative; }
        .ac-lista { display: none; position: absolute; top: 100%; left: 0; right: 0; background: white; border: 1px solid #cbd5e1; border-top: none; border-radius: 0 0 6px 6px; max-height: 230px; overflow-y: auto; z-index: 1200; box-shadow: 0 8px 16px rgba(0,0,0,0.12); }
        .ac-item { padding: 0.55rem 0.8rem; cursor: pointer; border-bottom: 1px solid #f1f5f9; display: flex; justify-content: space-between; font-size: 0.86rem; gap: 8px; }
        .ac-item:hover { background: #eff6ff; color: #1e3a8a; }
        .tabla-compra { width: 100%; border-collapse: collapse; }
        .tabla-compra th { background: #1e3a8a; color: white; padding: 0.65rem; font-size: 0.76rem; text-transform: uppercase; text-align: left; }
        .tabla-compra td { padding: 0.6rem 0.65rem; border-bottom: 1px solid #e2e8f0; font-size: 0.85rem; vertical-align: middle; }
        .fila-editando { background: #fffbeb !important; }
        .badge-var { padding: 2px 7px; border-radius: 12px; font-size: 0.76rem; font-weight: bold; display: inline-block; }
        .var-subio { background: #fee2e2; color: #dc2626; }
        .var-bajo  { background: #d1fae5; color: #059669; }
        .var-igual { background: #e2e8f0; color: #475569; }
        .var-nuevo { background: #dbeafe; color: #1d4ed8; }
        .modal-fondo { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.55); align-items: center; justify-content: center; z-index: 1500; padding: 1rem; box-sizing: border-box; }
        .modal-caja { background: white; border-radius: 10px; padding: 1.4rem 1.6rem; width: 100%; max-width: 560px; max-height: 92vh; overflow-y: auto; box-shadow: 0 12px 28px rgba(0,0,0,0.22); }
        .totales-bar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem; padding-top: 1rem; margin-top: 1rem; border-top: 2px solid #e2e8f0; }
        @media (max-width: 1150px) {
            .grid-item-1, .grid-4-precios { grid-template-columns: repeat(2, 1fr); }
        }
        @media (max-width: 600px) {
            .bloque-contado, .grid-4-precios { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body style="background-color: #f1f5f9;">
    <header class="top-bar">
        <div style="display: flex; align-items: center; gap: 1rem;">
            <a href="productos.php" style="text-decoration: none; font-size: 1.5rem;" title="Volver a Inventario">⬅️</a>
            <h2>🧾 Factura de Compras</h2>
        </div>
        <div style="display: flex; gap: 0.6rem; align-items: center; flex-wrap: wrap;">
            <button type="button" onclick="abrirBuscadorFacturas()" class="btn-login" style="width: auto; margin: 0; padding: 0.5rem 1rem; background: #7c3aed;">🔍 Verificar Factura Cargada</button>
            <a href="kardex.php" class="btn-login" style="width: auto; margin: 0; padding: 0.5rem 1rem; background: #0284c7; text-decoration: none;">📊 Kardex</a>
            <a href="proveedores.php" class="btn-login" style="width: auto; margin: 0; padding: 0.5rem 1rem; background: #475569; text-decoration: none;">🏢 Proveedores</a>
        </div>
    </header>

    <main class="wrap-compras">
        <?php if ($factura_guardada_id > 0): ?>
            <div style="background: #d1fae5; color: #065f46; padding: 1rem 1.3rem; border-radius: 8px; margin-bottom: 1.1rem; border-left: 5px solid #10b981; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
                <div>
                    <strong>✅ ¡Factura de compra guardada correctamente!</strong><br>
                    <small>El inventario, los lotes, los 4 precios, el Kardex y las cuentas/caja fueron actualizados.</small>
                </div>
                <a href="imprimir_compra.php?id=<?php echo $factura_guardada_id; ?>" target="_blank" class="btn-login" style="width: auto; margin: 0; padding: 0.6rem 1.2rem; background: #059669; text-decoration: none;">🖨️ Imprimir Comprobante PDF</a>
            </div>
        <?php endif; ?>

        <?php if ($mensaje): ?>
            <div style="padding: 1rem 1.2rem; border-radius: 8px; margin-bottom: 1.1rem; font-weight: bold; <?php echo ($tipo_msg === 'ok') ? 'background:#d1fae5; color:#065f46; border-left:5px solid #10b981;' : 'background:#fee2e2; color:#991b1b; border-left:5px solid #ef4444;'; ?>">
                <?php echo $mensaje; ?>
            </div>
        <?php endif; ?>

        <form method="POST" id="form-compra" onsubmit="return confirmarGuardadoCompra()">
            <input type="hidden" name="guardar_compra_completa" value="1">
            <input type="hidden" name="items_json" id="items-json" value="[]">

            <!-- 1. ENCABEZADO DE LA FACTURA -->
            <div class="card-panel" style="border-top: 4px solid #1e3a8a;">
                <div class="flex-cabecera">
                    <div class="col-prov">
                        <label class="lbl">🏢 Proveedor *</label>
                        <div style="display: flex; gap: 0.4rem; align-items: center;">
                            <select name="proveedor_id" id="fac-proveedor" required class="inp" style="flex: 1;">
                                <option value="">-- Seleccionar --</option>
                                <?php foreach ($proveedores as $pr): ?>
                                    <option value="<?php echo $pr['id']; ?>"><?php echo htmlspecialchars($pr['empresa']); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button type="button" onclick="abrirModalNuevoProv()" class="btn-add-prov" title="Registrar nuevo proveedor sin salir de la factura">+</button>
                        </div>
                    </div>
                    <div>
                        <label class="lbl">📄 N° Factura *</label>
                        <input type="text" name="num_factura" id="fac-numero" required placeholder="Ej: 0004582" class="inp">
                    </div>
                    <div>
                        <label class="lbl">📅 Emisión</label>
                        <input type="date" name="fecha_emision" value="<?php echo date('Y-m-d'); ?>" required class="inp">
                    </div>
                    <div id="div-fac-vencimiento">
                        <label class="lbl">⏳ Vencimiento</label>
                        <input type="date" name="fecha_vencimiento" id="fac-vencimiento" value="<?php echo date('Y-m-d', strtotime('+15 days')); ?>" required class="inp">
                    </div>
                    <div>
                        <label class="lbl">💱 Moneda Fac.</label>
                        <select name="moneda_factura" id="fac-moneda" onchange="cambiarMonedaFactura()" class="inp" style="font-weight: bold;">
                            <option value="usd">USD ($)</option>
                            <option value="bs">Bolívares (Bs)</option>
                        </select>
                    </div>
                    <div id="div-fac-tasa" style="display: none;">
                        <label class="lbl">📈 Tasa Bs</label>
                        <input type="number" step="0.01" min="0.01" name="tasa_factura" id="fac-tasa" value="<?php echo number_format($tasa_actual, 2, '.', ''); ?>" oninput="recalcularItemActual(); recalcularTodosItems();" class="inp" style="font-weight: bold;">
                    </div>
                    <div>
                        <label class="lbl">🧾 IVA %</label>
                        <input type="number" step="0.01" min="0" name="iva_pct_global" id="fac-iva" value="16.00" oninput="recalcularItemActual()" class="inp" style="font-weight: bold; color: #b45309;">
                    </div>
                    <div>
                        <label class="lbl">💳 Condición</label>
                        <select name="condicion_pago" id="fac-condicion" onchange="toggleMetodoContado()" class="inp" style="font-weight: bold; color: #1e3a8a;">
                            <option value="credito">A Crédito (Por Pagar)</option>
                            <option value="contado">Pagada de Contado</option>
                        </select>
                    </div>
                </div>

                <!-- DETALLE DE PAGO DE CONTADO -->
                <div id="bloque-pago-contado" class="bloque-contado">
                    <div>
                        <label class="lbl" style="color: #065f46;">💰 ¿De qué caja salió el pago? *</label>
                        <select name="metodo_pago_contado" id="fac-metodo-contado" class="inp" style="font-weight: bold; border-color: #10b981;">
                            <option value="efectivo_usd">💵 Efectivo USD ($)</option>
                            <option value="efectivo_bs">💵 Efectivo Bolívares (Bs)</option>
                            <option value="pago_movil">📱 Pago Móvil (Bs)</option>
                            <option value="transferencia_bs">🏦 Transferencia (Bs)</option>
                            <option value="punto_venta">💳 Punto de Venta (Bs)</option>
                            <option value="biopago">👆 Biopago (Bs)</option>
                            <option value="otro">💳 Zelle / Binance / Otros ($)</option>
                        </select>
                    </div>
                    <div>
                        <label class="lbl" style="color: #065f46;">🧾 N° Referencia / Detalle del Pago (Opcional)</label>
                        <input type="text" name="referencia_contado" id="fac-ref-contado" placeholder="Ej: Ref 458921, Zelle de..." class="inp" style="border-color: #10b981;">
                    </div>
                </div>
            </div>

            <!-- 2. AGREGAR / EDITAR PRODUCTO EN LA PRECARGA -->
            <div class="card-panel" id="panel-carga-item" style="border-top: 4px solid #10b981;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.7rem; flex-wrap: wrap; gap: 0.5rem;">
                    <strong id="titulo-panel-item" style="color: #065f46; font-size: 0.98rem;">➕ Cargar Artículo a la Factura</strong>
                    <button type="button" onclick="abrirModalNuevoProdRapido()" class="btn-login" style="width: auto; margin: 0; padding: 0.45rem 1rem; background: #3b82f6; font-size: 0.85rem;">📦 + Registrar Producto Nuevo</button>
                </div>

                <div class="grid-item-1">
                    <div class="ac-wrap">
                        <label class="lbl">🔍 Producto (Código o Nombre)</label>
                        <input type="text" id="inp-buscar-prod" autocomplete="off" placeholder="Escanea código o escribe nombre..." oninput="filtrarProductosCompra()" onfocus="filtrarProductosCompra()" class="inp">
                        <div id="lista-ac-prod" class="ac-lista"></div>
                        <input type="hidden" id="sel-prod-id">
                    </div>
                    <div>
                        <label class="lbl">Cantidad</label>
                        <input type="number" step="0.001" min="0.001" id="inp-cant" placeholder="1" oninput="recalcularItemActual()" class="inp">
                    </div>
                    <div>
                        <label class="lbl" id="lbl-costo-unit">Costo Unit. ($)</label>
                        <input type="number" step="0.01" min="0" id="inp-costo" placeholder="0.00" oninput="recalcularItemActual()" class="inp" style="font-weight: bold;">
                    </div>
                    <div>
                        <label class="lbl">Desc %</label>
                        <input type="number" step="0.01" min="0" max="100" id="inp-desc" value="0" oninput="recalcularItemActual()" class="inp">
                    </div>
                    <div>
                        <label class="lbl">Impuesto</label>
                        <select id="inp-iva-tipo" onchange="recalcularItemActual()" class="inp" style="font-weight: bold;">
                            <option value="exento">Exento (0%)</option>
                            <option value="gravado">+ IVA</option>
                        </select>
                    </div>
                    <div>
                        <label class="lbl">🏷️ Lote Fábrica</label>
                        <input type="text" id="inp-lote" placeholder="Ej: L-2587" class="inp">
                    </div>
                    <div>
                        <label class="lbl" style="color: #dc2626;">⏳ Vencimiento</label>
                        <input type="date" id="inp-vence" class="inp">
                    </div>
                </div>

                <!-- ANÁLISIS DE COSTO + CALCULADORA DE LOS 4 PRECIOS DE VENTA -->
                <div class="bloque-precios-compra">
                    <div class="barra-analisis">
                        <div style="font-size: 0.88rem;">
                            <strong>📊 Costo (USD):</strong>
                            Anterior: <strong id="lbl-costo-ant">$0.00</strong> &rarr;
                            Nuevo: <strong id="lbl-costo-nuevo" style="color:#1e3a8a; font-size: 1rem;">$0.00</strong>
                            <small id="lbl-costo-nuevo-bs" style="color:#2563eb; font-weight:bold;">(0,00 Bs)</small>
                            &nbsp;<span id="badge-variacion" class="badge-var var-igual">Sin cambio</span>
                        </div>
                    </div>

                    <div class="grid-4-precios">
                        <!-- 1. DETAL BCV -->
                        <div class="card-precio" style="border-top: 3px solid #16a34a;">
                            <div class="cab-p">
                                <span style="color: #166534;">Detal BCV ($)</span>
                                <small style="color: #64748b;">Act: <span id="act-db">$0.00</span></small>
                            </div>
                            <div class="par-inputs">
                                <input type="number" step="0.1" min="0" id="m-db" placeholder="% Gan." oninput="calcPrecio('db')" class="inp">
                                <input type="number" step="0.01" min="0" id="p-db" placeholder="$ Venta" oninput="calcMargen('db')" class="inp" style="font-weight: bold; color: #166534;">
                            </div>
                            <div class="ref-bs-mini" id="bs-db">0,00 Bs</div>
                        </div>

                        <!-- 2. MAYOR BCV -->
                        <div class="card-precio" style="border-top: 3px solid #2563eb;">
                            <div class="cab-p">
                                <span style="color: #1e40af;">Mayor BCV ($)</span>
                                <small style="color: #64748b;">Act: <span id="act-mb">$0.00</span></small>
                            </div>
                            <div class="par-inputs">
                                <input type="number" step="0.1" min="0" id="m-mb" placeholder="% Gan." oninput="calcPrecio('mb')" class="inp">
                                <input type="number" step="0.01" min="0" id="p-mb" placeholder="$ Venta" oninput="calcMargen('mb')" class="inp" style="font-weight: bold; color: #1e40af;">
                            </div>
                            <div class="ref-bs-mini" id="bs-mb">0,00 Bs</div>
                        </div>

                        <!-- 3. DETAL EFECTIVO -->
                        <div class="card-precio" style="border-top: 3px solid #ea580c;">
                            <div class="cab-p">
                                <span style="color: #9a3412;">Detal Efec ($)</span>
                                <small style="color: #64748b;">Act: <span id="act-de">$0.00</span></small>
                            </div>
                            <div class="par-inputs">
                                <input type="number" step="0.1" min="0" id="m-de" placeholder="% Gan." oninput="calcPrecio('de')" class="inp">
                                <input type="number" step="0.01" min="0" id="p-de" placeholder="$ Venta" oninput="calcMargen('de')" class="inp" style="font-weight: bold; color: #9a3412;">
                            </div>
                            <div class="ref-bs-mini" style="color: #9a3412;">Divisa Efectivo</div>
                        </div>

                        <!-- 4. MAYOR EFECTIVO -->
                        <div class="card-precio" style="border-top: 3px solid #7e22ce;">
                            <div class="cab-p">
                                <span style="color: #581c87;">Mayor Efec ($)</span>
                                <small style="color: #64748b;">Act: <span id="act-me">$0.00</span></small>
                            </div>
                            <div class="par-inputs">
                                <input type="number" step="0.1" min="0" id="m-me" placeholder="% Gan." oninput="calcPrecio('me')" class="inp">
                                <input type="number" step="0.01" min="0" id="p-me" placeholder="$ Venta" oninput="calcMargen('me')" class="inp" style="font-weight: bold; color: #581c87;">
                            </div>
                            <div class="ref-bs-mini" style="color: #581c87;">Divisa Efectivo</div>
                        </div>
                    </div>

                    <!-- BOTÓN DE AGREGAR / GUARDAR CAMBIOS DEBAJO DE LOS PRECIOS -->
                    <div class="barra-btn-agregar">
                        <button type="button" id="btn-cancelar-edit" onclick="cancelarEdicionItem()" class="btn-login" style="display: none; margin: 0; padding: 0.65rem 1.2rem; background: #94a3b8; width: auto;">Cancelar Edición</button>
                        <button type="button" id="btn-agregar-item" onclick="agregarProductoALista()" class="btn-login" style="margin: 0; padding: 0.65rem 1.6rem; background: #10b981; width: auto; white-space: nowrap;">➕ Agregar a Lista</button>
                    </div>
                </div>
            </div>

            <!-- 3. TABLA DE ARTÍCULOS PRECARGADOS -->
            <div class="card-panel">
                <div style="overflow-x: auto;">
                    <table class="tabla-compra">
                        <thead>
                            <tr>
                                <th>Producto / Lote</th>
                                <th>Cant.</th>
                                <th>Costo Base</th>
                                <th>IVA</th>
                                <th>Costo Final ($)</th>
                                <th>Variación</th>
                                <th>Nuevos Precios Venta ($)</th>
                                <th style="text-align: right;">Subtotal ($)</th>
                                <th style="text-align: center;">Acción</th>
                            </tr>
                        </thead>
                        <tbody id="tbody-items">
                            <tr id="fila-vacia"><td colspan="9" style="text-align: center; padding: 2rem; color: #64748b;">Aún no has agregado productos a esta factura.</td></tr>
                        </tbody>
                    </table>
                </div>

                <div class="totales-bar">
                    <div>
                        <span style="font-size: 0.9rem; color: #64748b; font-weight: bold;">Artículos precargados: <span id="lbl-count-items" style="color: #1e3a8a;">0</span></span>
                    </div>
                    <div style="display: flex; align-items: center; gap: 1.5rem; flex-wrap: wrap;">
                        <div style="text-align: right;">
                            <div style="font-size: 0.8rem; color: #64748b; font-weight: bold;">TOTAL FACTURA</div>
                            <div style="font-size: 1.65rem; font-weight: bold; color: #065f46;">$<span id="lbl-total-usd">0.00</span></div>
                            <div style="font-size: 0.9rem; color: #3b82f6; font-weight: bold;"><span id="lbl-total-bs">0,00</span> Bs</div>
                        </div>
                        <button type="submit" id="btn-guardar-compra" class="btn-login" style="margin: 0; padding: 0.85rem 1.8rem; background: #1e3a8a; font-size: 1rem; width: auto;">💾 Guardar Factura y Actualizar Inventario</button>
                    </div>
                </div>
            </div>
        </form>
    </main>

    <!-- MODAL: REGISTRAR NUEVO PROVEEDOR RÁPIDO -->
    <div id="modal-nuevo-prov" class="modal-fondo">
        <div class="modal-caja" style="max-width: 440px; border-top: 5px solid #1e3a8a;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem;">
                <h3 style="margin: 0; color: #1e3a8a;">🏢 Registrar Nuevo Proveedor</h3>
                <button type="button" onclick="cerrarModal('modal-nuevo-prov')" style="background: none; border: none; font-size: 1.2rem; cursor: pointer;">✖</button>
            </div>
            <div style="margin-bottom: 0.85rem;">
                <label class="lbl">Empresa Distribuidora *</label>
                <input type="text" id="prov-empresa" class="inp" placeholder="Ej: Distribuidora Los Llanos C.A.">
            </div>
            <div style="margin-bottom: 0.85rem;">
                <label class="lbl">Nombre del Vendedor</label>
                <input type="text" id="prov-vendedor" class="inp" placeholder="Ej: Carlos Pérez">
            </div>
            <div style="margin-bottom: 1.2rem;">
                <label class="lbl">Teléfono / WhatsApp</label>
                <input type="text" id="prov-telefono" class="inp" placeholder="Ej: 04141234567">
            </div>
            <div style="display: flex; gap: 0.8rem;">
                <button type="button" id="btn-guardar-prov" onclick="guardarProveedorRapido()" class="btn-login" style="flex: 1; margin: 0; background: #1e3a8a;">Guardar y Seleccionar</button>
                <button type="button" onclick="cerrarModal('modal-nuevo-prov')" class="btn-login" style="flex: 1; margin: 0; background: #94a3b8;">Cancelar</button>
            </div>
        </div>
    </div>

    <!-- MODAL: REGISTRAR NUEVO ARTÍCULO -->
    <div id="modal-nuevo-prod" class="modal-fondo">
        <div class="modal-caja" style="border-top: 5px solid #3b82f6;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem;">
                <h3 style="margin: 0; color: #1e3a8a;">📦 Registrar Nuevo Artículo</h3>
                <button type="button" onclick="cerrarModal('modal-nuevo-prod')" style="background: none; border: none; font-size: 1.2rem; cursor: pointer;">✖</button>
            </div>
            <div style="display: grid; grid-template-columns: 1.5fr 1fr 1fr; gap: 0.7rem; margin-bottom: 0.8rem;">
                <div><label class="lbl">Código Barras *</label><input type="text" id="np-codigo" class="inp" placeholder="Escanea o escribe..."></div>
                <div>
                    <label class="lbl">Unidad</label>
                    <select id="np-unidad" class="inp">
                        <option value="und">Unidad (Und)</option>
                        <option value="kg">Kilo (Kg)</option>
                        <option value="m">Metros (m)</option>
                    </select>
                </div>
                <div><label class="lbl" style="color: #d97706;">Alerta Mín.</label><input type="number" step="0.01" id="np-minimo" value="5" class="inp"></div>
            </div>
            <div style="margin-bottom: 0.8rem;"><label class="lbl">Descripción del Producto *</label><input type="text" id="np-nombre" class="inp" placeholder="Ej: Mantequilla Mavesa 500g..."></div>
            <div style="display: grid; grid-template-columns: 1fr 1.2fr; gap: 0.7rem; margin-bottom: 1rem;">
                <div>
                    <label class="lbl" style="color: #15803d;">Categoría / Familia</label>
                    <select id="np-familia" class="inp">
                        <option value="">-- Categoría --</option>
                        <?php foreach ($familias as $fm): ?>
                            <option value="<?php echo $fm['id']; ?>"><?php echo htmlspecialchars($fm['nombre']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div><label class="lbl" style="color: #1e3a8a;">📷 Foto (Opcional)</label><input type="file" id="np-foto" accept="image/*" class="inp" style="background: #f8fafc;"></div>
            </div>
            <div style="background: #eff6ff; border: 1px dashed #93c5fd; border-radius: 6px; padding: 0.65rem 0.8rem; font-size: 0.82rem; color: #1e40af; margin-bottom: 1.1rem;">
                ℹ️ Al guardar, el artículo quedará seleccionado automáticamente para que ingreses su <strong>costo</strong> y calcules sus <strong>4 precios de venta</strong> en $ y Bs.
            </div>
            <div style="display: flex; gap: 0.8rem;">
                <button type="button" id="btn-guardar-np" onclick="guardarProductoRapido()" class="btn-login" style="flex: 1; margin: 0; background: #3b82f6;">Guardar y Seleccionar</button>
                <button type="button" onclick="cerrarModal('modal-nuevo-prod')" class="btn-login" style="flex: 1; margin: 0; background: #94a3b8;">Cancelar</button>
            </div>
        </div>
    </div>

    <!-- MODAL: VERIFICAR SI UNA FACTURA YA FUE CARGADA -->
    <div id="modal-buscar-facturas" class="modal-fondo">
        <div class="modal-caja" style="max-width: 720px; border-top: 5px solid #7c3aed;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem;">
                <h3 style="margin: 0; color: #5b21b6;">🔍 Verificar Facturas Cargadas</h3>
                <button type="button" onclick="cerrarModal('modal-buscar-facturas')" style="background: none; border: none; font-size: 1.2rem; cursor: pointer;">✖</button>
            </div>
            <div style="display: flex; gap: 0.6rem; margin-bottom: 1rem;">
                <input type="text" id="inp-buscar-fac" oninput="buscarFacturasAjax()" placeholder="Escribe N° de factura o nombre del proveedor..." class="inp" style="flex: 1;">
            </div>
            <div id="resultado-busqueda-fac" style="max-height: 360px; overflow-y: auto; border: 1px solid #e2e8f0; border-radius: 6px;"></div>
        </div>
    </div>

    <script>
        const TASA_SISTEMA = <?php echo floatval($tasa_actual); ?>;
        let PRODUCTOS = <?php echo json_encode($productos_ac, JSON_UNESCAPED_UNICODE); ?>;
        let itemsFactura = [];
        let prodSeleccionado = null;
        let editIndex = null;
        const PREFIJOS_PRECIOS = ['db', 'mb', 'de', 'me'];

        function cerrarModal(id) { document.getElementById(id).style.display = 'none'; }

        function obtenerTasaActiva() {
            const mon = document.getElementById('fac-moneda').value;
            if (mon === 'bs') {
                return parseFloat(document.getElementById('fac-tasa').value) || TASA_SISTEMA;
            }
            return TASA_SISTEMA;
        }

        function toggleMetodoContado() {
            const cond = document.getElementById('fac-condicion').value;
            const esContado = (cond === 'contado');
            document.getElementById('bloque-pago-contado').style.display = esContado ? 'grid' : 'none';

            const divVence = document.getElementById('div-fac-vencimiento');
            const inpVence = document.getElementById('fac-vencimiento');
            if (divVence && inpVence) {
                divVence.style.display = esContado ? 'none' : 'block';
                inpVence.required = !esContado;
            }
        }

        function cambiarMonedaFactura() {
            const mon = document.getElementById('fac-moneda').value;
            const esBs = (mon === 'bs');
            document.getElementById('lbl-costo-unit').innerText = esBs ? 'Costo Unit. (Bs)' : 'Costo Unit. ($)';
            const divTasa = document.getElementById('div-fac-tasa');
            if (divTasa) divTasa.style.display = esBs ? 'block' : 'none';
            recalcularItemActual();
            recalcularTodosItems();
        }

        document.addEventListener('DOMContentLoaded', () => {
            cambiarMonedaFactura();
            toggleMetodoContado();
        });

        function actualizarRefsBsPrecios() {
            const tasa = obtenerTasaActiva();
            ['db', 'mb'].forEach(k => {
                const pv = parseFloat(document.getElementById('p-' + k).value) || 0;
                const el = document.getElementById('bs-' + k);
                if (el) el.innerText = (pv * tasa).toLocaleString('es-VE', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + ' Bs';
            });
        }

        function filtrarProductosCompra() {
            const inp = document.getElementById('inp-buscar-prod');
            const lista = document.getElementById('lista-ac-prod');
            const q = inp.value.toLowerCase().trim();
            prodSeleccionado = null;
            document.getElementById('sel-prod-id').value = '';

            const matches = PRODUCTOS.filter(p =>
                (p.codigo || '').toLowerCase().includes(q) ||
                (p.nombre || '').toLowerCase().includes(q)
            ).slice(0, 30);

            lista.innerHTML = '';
            if (matches.length === 0) {
                lista.innerHTML = `<div style="padding:0.7rem; text-align:center; font-size:0.85rem; color:#64748b;">No encontrado. <button type="button" onclick="abrirModalNuevoProdRapido()" style="color:#2563eb; background:none; border:none; font-weight:bold; cursor:pointer; text-decoration:underline;">+ Registrar ahora</button></div>`;
            } else {
                matches.forEach(p => {
                    const div = document.createElement('div');
                    div.className = 'ac-item';
                    div.innerHTML = `<span><strong>${p.nombre}</strong> <small style="color:#64748b;">(${p.codigo})</small></span><small style="color:#065f46; font-weight:bold;">Costo: $${p.costo.toFixed(2)} | Stock: ${p.stock}</small>`;
                    div.onmousedown = function(e) {
                        e.preventDefault();
                        seleccionarProducto(p);
                        lista.style.display = 'none';
                    };
                    lista.appendChild(div);
                });
            }
            lista.style.display = 'block';
        }

        function seleccionarProducto(p, mantenerPrecios = false) {
            prodSeleccionado = p;
            document.getElementById('sel-prod-id').value = p.id;
            document.getElementById('inp-buscar-prod').value = `${p.codigo} - ${p.nombre}`;
            document.getElementById('lbl-costo-ant').innerText = '$' + parseFloat(p.costo || 0).toFixed(2);

            document.getElementById('act-db').innerText = '$' + parseFloat(p.precio_venta || 0).toFixed(2);
            document.getElementById('act-mb').innerText = '$' + parseFloat(p.p_mayor_bcv || 0).toFixed(2);
            document.getElementById('act-de').innerText = '$' + parseFloat(p.p_detal_efec || 0).toFixed(2);
            document.getElementById('act-me').innerText = '$' + parseFloat(p.p_mayor_efec || 0).toFixed(2);

            if (!mantenerPrecios) {
                document.getElementById('p-db').value = p.precio_venta > 0 ? parseFloat(p.precio_venta).toFixed(2) : '';
                document.getElementById('p-mb').value = p.p_mayor_bcv > 0 ? parseFloat(p.p_mayor_bcv).toFixed(2) : '';
                document.getElementById('p-de').value = p.p_detal_efec > 0 ? parseFloat(p.p_detal_efec).toFixed(2) : '';
                document.getElementById('p-me').value = p.p_mayor_efec > 0 ? parseFloat(p.p_mayor_efec).toFixed(2) : '';
                PREFIJOS_PRECIOS.forEach(k => document.getElementById('m-' + k).value = '');
                recalcularItemActual();
                document.getElementById('inp-cant').focus();
            }
        }

        document.addEventListener('click', function(e) {
            if (!e.target.closest('.ac-wrap')) {
                const l = document.getElementById('lista-ac-prod');
                if (l) l.style.display = 'none';
            }
        });

        function obtenerCalculoItemActual() {
            const mon = document.getElementById('fac-moneda').value;
            const tasa = obtenerTasaActiva();
            const ivaGlobal = parseFloat(document.getElementById('fac-iva').value) || 0;
            const costoIng = parseFloat(document.getElementById('inp-costo').value) || 0;
            const descPct = parseFloat(document.getElementById('inp-desc').value) || 0;
            const esExento = (document.getElementById('inp-iva-tipo').value === 'exento');

            const costoBaseMoneda = costoIng * (1 - (descPct / 100));
            const costoBaseUsd = (mon === 'bs') ? (tasa > 0 ? costoBaseMoneda / tasa : 0) : costoBaseMoneda;
            const ivaPct = esExento ? 0 : ivaGlobal;
            const costoFinalUsd = costoBaseUsd * (1 + (ivaPct / 100));
            const costoFinalBs = costoFinalUsd * tasa;

            return { costoIng, costoBaseUsd, esExento, ivaPct, costoFinalUsd, costoFinalBs, descPct };
        }

        function recalcularItemActual() {
            const c = obtenerCalculoItemActual();
            document.getElementById('lbl-costo-nuevo').innerText = '$' + c.costoFinalUsd.toFixed(2);
            document.getElementById('lbl-costo-nuevo-bs').innerText = '(' + c.costoFinalBs.toLocaleString('es-VE', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + ' Bs)';

            const badge = document.getElementById('badge-variacion');
            const costoAnt = prodSeleccionado ? parseFloat(prodSeleccionado.costo) : 0;

            if (!prodSeleccionado || c.costoFinalUsd <= 0) {
                badge.className = 'badge-var var-igual';
                badge.innerText = 'Sin cambio';
            } else if (costoAnt <= 0) {
                badge.className = 'badge-var var-nuevo';
                badge.innerText = 'Costo nuevo';
            } else {
                const diff = c.costoFinalUsd - costoAnt;
                const pct = (diff / costoAnt) * 100;
                if (Math.abs(diff) < 0.005) {
                    badge.className = 'badge-var var-igual';
                    badge.innerText = '= Se mantuvo igual (0%)';
                } else if (diff > 0) {
                    badge.className = 'badge-var var-subio';
                    badge.innerText = `▲ Subió +${pct.toFixed(1)}%`;
                } else {
                    badge.className = 'badge-var var-bajo';
                    badge.innerText = `▼ Bajó ${pct.toFixed(1)}%`;
                }
            }

            PREFIJOS_PRECIOS.forEach(k => {
                if (document.getElementById('m-' + k).value !== '') {
                    calcPrecio(k);
                }
            });
            actualizarRefsBsPrecios();
        }

        function calcPrecio(k) {
            const margen = parseFloat(document.getElementById('m-' + k).value);
            const c = obtenerCalculoItemActual();
            if (!isNaN(margen) && c.costoFinalUsd > 0) {
                document.getElementById('p-' + k).value = (c.costoFinalUsd * (1 + margen / 100)).toFixed(2);
            }
            actualizarRefsBsPrecios();
        }

        function calcMargen(k) {
            const pv = parseFloat(document.getElementById('p-' + k).value);
            const c = obtenerCalculoItemActual();
            if (!isNaN(pv) && pv > 0 && c.costoFinalUsd > 0) {
                document.getElementById('m-' + k).value = (((pv - c.costoFinalUsd) / c.costoFinalUsd) * 100).toFixed(1);
            }
            actualizarRefsBsPrecios();
        }

        function limpiarFormularioItem() {
            prodSeleccionado = null;
            editIndex = null;
            document.getElementById('sel-prod-id').value = '';
            document.getElementById('inp-buscar-prod').value = '';
            document.getElementById('inp-cant').value = '';
            document.getElementById('inp-costo').value = '';
            document.getElementById('inp-desc').value = '0';
            document.getElementById('inp-iva-tipo').value = 'exento';
            document.getElementById('inp-lote').value = '';
            document.getElementById('inp-vence').value = '';
            document.getElementById('lbl-costo-ant').innerText = '$0.00';
            PREFIJOS_PRECIOS.forEach(k => {
                document.getElementById('m-' + k).value = '';
                document.getElementById('p-' + k).value = '';
                document.getElementById('act-' + k).innerText = '$0.00';
            });

            document.getElementById('titulo-panel-item').innerText = '➕ Cargar Artículo a la Factura';
            document.getElementById('titulo-panel-item').style.color = '#065f46';
            document.getElementById('panel-carga-item').style.borderTopColor = '#10b981';
            const btnAdd = document.getElementById('btn-agregar-item');
            btnAdd.innerText = '➕ Agregar a Lista';
            btnAdd.style.background = '#10b981';
            document.getElementById('btn-cancelar-edit').style.display = 'none';

            recalcularItemActual();
        }

        function cancelarEdicionItem() {
            limpiarFormularioItem();
            renderTablaItems();
        }

        function editarItemLista(idx) {
            const it = itemsFactura[idx];
            if (!it) return;
            const prodObj = PRODUCTOS.find(p => p.id === it.producto_id) || {
                id: it.producto_id, codigo: it.codigo, nombre: it.nombre,
                unidad: it.unidad, costo: it.costo_anterior_usd,
                precio_venta: it.nuevo_precio_venta_usd || 0,
                p_mayor_bcv: it.nuevo_mayor_bcv || 0,
                p_detal_efec: it.nuevo_detal_efec || 0,
                p_mayor_efec: it.nuevo_mayor_efec || 0
            };

            editIndex = idx;
            seleccionarProducto(prodObj, true);

            document.getElementById('inp-cant').value = it.cantidad;
            document.getElementById('inp-costo').value = (it.costo_ingresado !== undefined) ? it.costo_ingresado : it.costo_base_usd;
            document.getElementById('inp-desc').value = it.descuento_pct || 0;
            document.getElementById('inp-iva-tipo').value = it.es_exento ? 'exento' : 'gravado';
            document.getElementById('inp-lote').value = it.lote_fabrica || '';
            document.getElementById('inp-vence').value = it.fecha_vencimiento || '';

            document.getElementById('p-db').value = it.nuevo_precio_venta_usd ? it.nuevo_precio_venta_usd.toFixed(2) : '';
            document.getElementById('p-mb').value = it.nuevo_mayor_bcv ? it.nuevo_mayor_bcv.toFixed(2) : '';
            document.getElementById('p-de').value = it.nuevo_detal_efec ? it.nuevo_detal_efec.toFixed(2) : '';
            document.getElementById('p-me').value = it.nuevo_mayor_efec ? it.nuevo_mayor_efec.toFixed(2) : '';

            PREFIJOS_PRECIOS.forEach(k => {
                document.getElementById('m-' + k).value = '';
                if (document.getElementById('p-' + k).value !== '') calcMargen(k);
            });

            recalcularItemActual();

            document.getElementById('titulo-panel-item').innerText = '✏️ Editando Artículo Precargado';
            document.getElementById('titulo-panel-item').style.color = '#b45309';
            document.getElementById('panel-carga-item').style.borderTopColor = '#f59e0b';
            const btnAdd = document.getElementById('btn-agregar-item');
            btnAdd.innerText = '💾 Guardar Cambios';
            btnAdd.style.background = '#f59e0b';
            document.getElementById('btn-cancelar-edit').style.display = 'inline-block';

            renderTablaItems();
            document.getElementById('panel-carga-item').scrollIntoView({ behavior: 'smooth', block: 'center' });
        }

        function agregarProductoALista() {
            if (!prodSeleccionado) {
                alert('⚠️ Selecciona un producto de la lista o regístralo con el botón "+ Registrar Producto Nuevo".');
                document.getElementById('inp-buscar-prod').focus();
                return;
            }
            const cant = parseFloat(document.getElementById('inp-cant').value) || 0;
            const costoIng = parseFloat(document.getElementById('inp-costo').value) || 0;
            if (cant <= 0 || costoIng <= 0) {
                alert('⚠️ Ingresa una cantidad y un costo mayores a 0.');
                return;
            }

            const c = obtenerCalculoItemActual();
            const costoAnt = parseFloat(prodSeleccionado.costo) || 0;
            const varPct = (costoAnt > 0) ? ((c.costoFinalUsd - costoAnt) / costoAnt) * 100 : null;

            const leerP = (k) => { const v = parseFloat(document.getElementById('p-' + k).value); return (!isNaN(v) && v > 0) ? Number(v.toFixed(2)) : null; };
            const leerM = (k) => { const v = document.getElementById('m-' + k).value; return v !== '' ? Number(parseFloat(v).toFixed(1)) : null; };

            const loteVal  = document.getElementById('inp-lote').value.trim();
            const venceVal = document.getElementById('inp-vence').value;

            const nuevoItem = {
                producto_id: prodSeleccionado.id,
                codigo: prodSeleccionado.codigo,
                nombre: prodSeleccionado.nombre,
                unidad: prodSeleccionado.unidad,
                cantidad: Number(cant.toFixed(3)),
                costo_ingresado: costoIng,
                costo_base_usd: Number(c.costoBaseUsd.toFixed(2)),
                es_exento: c.esExento ? 1 : 0,
                iva_pct: Number(c.ivaPct.toFixed(2)),
                costo_final_usd: Number(c.costoFinalUsd.toFixed(2)),
                costo_final_bs: Number(c.costoFinalBs.toFixed(2)),
                costo_anterior_usd: costoAnt,
                variacion_pct: varPct,
                descuento_pct: c.descPct,
                margen_pct: leerM('db'),
                nuevo_precio_venta_usd: leerP('db'),
                nuevo_mayor_bcv: leerP('mb'),
                nuevo_detal_efec: leerP('de'),
                nuevo_mayor_efec: leerP('me'),
                subtotal_usd: Number((c.costoFinalUsd * cant).toFixed(2)),
                lote_fabrica: loteVal,
                fecha_vencimiento: venceVal
            };

            if (editIndex !== null) {
                itemsFactura[editIndex] = nuevoItem;
            } else {
                // Buscar si ya existe el mismo producto + mismo lote + misma fecha de vencimiento para sumarlos
                const idxDup = itemsFactura.findIndex(it =>
                    it.producto_id === nuevoItem.producto_id &&
                    (it.lote_fabrica || '').toLowerCase() === loteVal.toLowerCase() &&
                    (it.fecha_vencimiento || '') === venceVal
                );
                if (idxDup !== -1) {
                    const cantSumada = Number((itemsFactura[idxDup].cantidad + nuevoItem.cantidad).toFixed(3));
                    nuevoItem.cantidad = cantSumada;
                    nuevoItem.subtotal_usd = Number((nuevoItem.costo_final_usd * cantSumada).toFixed(2));
                    itemsFactura[idxDup] = nuevoItem;
                } else {
                    itemsFactura.push(nuevoItem);
                }
            }

            limpiarFormularioItem();
            renderTablaItems();
            document.getElementById('inp-buscar-prod').focus();
        }

        function eliminarItemLista(idx) {
            if (editIndex === idx) limpiarFormularioItem();
            else if (editIndex !== null && idx < editIndex) editIndex--;
            itemsFactura.splice(idx, 1);
            renderTablaItems();
        }

        function recalcularTodosItems() {
            renderTablaItems();
        }

        function renderTablaItems() {
            const tbody = document.getElementById('tbody-items');
            const tasa = obtenerTasaActiva();
            let totalUsd = 0;

            if (itemsFactura.length === 0) {
                tbody.innerHTML = '<tr id="fila-vacia"><td colspan="9" style="text-align: center; padding: 2rem; color: #64748b;">Aún no has agregado productos a esta factura.</td></tr>';
            } else {
                let html = '';
                itemsFactura.forEach((it, idx) => {
                    totalUsd += it.subtotal_usd;
                    let badgeVar = '<span class="badge-var var-nuevo">Nuevo</span>';
                    if (it.variacion_pct !== null) {
                        if (Math.abs(it.variacion_pct) < 0.05) badgeVar = '<span class="badge-var var-igual">= 0%</span>';
                        else if (it.variacion_pct > 0) badgeVar = `<span class="badge-var var-subio">▲ +${it.variacion_pct.toFixed(1)}%</span>`;
                        else badgeVar = `<span class="badge-var var-bajo">▼ ${it.variacion_pct.toFixed(1)}%</span>`;
                    }
                    let infoLote = [];
                    if (it.lote_fabrica) infoLote.push(`Lote: <b>${it.lote_fabrica}</b>`);
                    if (it.fecha_vencimiento) infoLote.push(`Vence: <b>${it.fecha_vencimiento.split('-').reverse().join('/')}</b>`);

                    let preciosArr = [];
                    if (it.nuevo_precio_venta_usd) preciosArr.push(`<span style="color:#166534;">DB: <b>$${it.nuevo_precio_venta_usd.toFixed(2)}</b></span>`);
                    if (it.nuevo_mayor_bcv)        preciosArr.push(`<span style="color:#1e40af;">MB: <b>$${it.nuevo_mayor_bcv.toFixed(2)}</b></span>`);
                    if (it.nuevo_detal_efec)       preciosArr.push(`<span style="color:#9a3412;">DE: <b>$${it.nuevo_detal_efec.toFixed(2)}</b></span>`);
                    if (it.nuevo_mayor_efec)       preciosArr.push(`<span style="color:#581c87;">ME: <b>$${it.nuevo_mayor_efec.toFixed(2)}</b></span>`);

                    const claseFila = (editIndex === idx) ? 'fila-editando' : '';

                    html += `<tr class="${claseFila}">
                        <td>
                            <strong>${it.nombre}</strong> <small style="color:#64748b;">(${it.codigo})</small>
                            ${infoLote.length ? `<br><small style="color:#475569;">${infoLote.join(' | ')}</small>` : ''}
                        </td>
                        <td style="font-weight:bold;">${it.cantidad} ${it.unidad}</td>
                        <td>$${it.costo_base_usd.toFixed(2)}${it.descuento_pct > 0 ? `<br><small style="color:#059669;">-${it.descuento_pct}%</small>` : ''}</td>
                        <td>${it.es_exento ? '<span style="color:#64748b;">Exento</span>' : `<strong style="color:#b45309;">+${it.iva_pct}%</strong>`}</td>
                        <td style="font-weight:bold; color:#1e3a8a;">$${it.costo_final_usd.toFixed(2)}</td>
                        <td>${badgeVar}<br><small style="color:#64748b;">Ant: $${it.costo_anterior_usd.toFixed(2)}</small></td>
                        <td style="font-size:0.78rem; line-height:1.4;">${preciosArr.length ? preciosArr.join(' · ') : '<small style="color:#94a3b8;">Sin cambio</small>'}</td>
                        <td style="text-align:right; font-weight:bold; color:#065f46;">$${it.subtotal_usd.toFixed(2)}</td>
                        <td style="text-align:center; white-space:nowrap;">
                            <button type="button" onclick="editarItemLista(${idx})" style="background:#fef3c7; color:#b45309; border:1px solid #fcd34d; border-radius:4px; padding:3px 7px; cursor:pointer; font-weight:bold; margin-right:3px;" title="Editar">✏️</button>
                            <button type="button" onclick="eliminarItemLista(${idx})" style="background:#fee2e2; color:#dc2626; border:1px solid #fca5a5; border-radius:4px; padding:3px 7px; cursor:pointer; font-weight:bold;" title="Quitar">✕</button>
                        </td>
                    </tr>`;
                });
                tbody.innerHTML = html;
            }

            document.getElementById('lbl-count-items').innerText = itemsFactura.length;
            document.getElementById('lbl-total-usd').innerText = totalUsd.toFixed(2);
            document.getElementById('lbl-total-bs').innerText = (totalUsd * tasa).toLocaleString('es-VE', {minimumFractionDigits: 2, maximumFractionDigits: 2});
            document.getElementById('items-json').value = JSON.stringify(itemsFactura);
        }

        function confirmarGuardadoCompra() {
            if (itemsFactura.length === 0) {
                alert('⚠️ Debes precargar al menos un producto antes de guardar la factura.');
                return false;
            }
            const btn = document.getElementById('btn-guardar-compra');
            if (btn) { btn.disabled = true; btn.innerText = 'Guardando factura...'; }
            return true;
        }

        // --- CREAR PROVEEDOR NUEVO RÁPIDO (AJAX) ---
        function abrirModalNuevoProv() {
            document.getElementById('prov-empresa').value = '';
            document.getElementById('prov-vendedor').value = '';
            document.getElementById('prov-telefono').value = '';
            document.getElementById('modal-nuevo-prov').style.display = 'flex';
            setTimeout(() => document.getElementById('prov-empresa').focus(), 80);
        }

        async function guardarProveedorRapido() {
            const empresa = document.getElementById('prov-empresa').value.trim();
            if (!empresa) {
                alert('⚠️ Escribe el nombre de la empresa distribuidora.');
                document.getElementById('prov-empresa').focus();
                return;
            }
            const btn = document.getElementById('btn-guardar-prov');
            const fd = new FormData();
            fd.append('accion_ajax', 'crear_proveedor_rapido');
            fd.append('empresa', empresa);
            fd.append('vendedor', document.getElementById('prov-vendedor').value.trim());
            fd.append('telefono', document.getElementById('prov-telefono').value.trim());

            btn.disabled = true; btn.innerText = 'Guardando...';
            try {
                const res = await fetch('compras.php', { method: 'POST', body: fd });
                const data = await res.json();
                if (data.ok) {
                    const sel = document.getElementById('fac-proveedor');
                    const opt = document.createElement('option');
                    opt.value = data.proveedor.id;
                    opt.textContent = data.proveedor.empresa;
                    sel.appendChild(opt);
                    sel.value = data.proveedor.id;
                    cerrarModal('modal-nuevo-prov');
                } else {
                    alert('❌ ' + (data.error || 'No se pudo registrar el proveedor.'));
                }
            } catch (e) {
                alert('❌ Error de conexión al registrar el proveedor.');
            }
            btn.disabled = false; btn.innerText = 'Guardar y Seleccionar';
        }

        // --- CREAR PRODUCTO NUEVO RÁPIDO (AJAX) ---
        function abrirModalNuevoProdRapido() {
            document.getElementById('np-codigo').value = '';
            document.getElementById('np-nombre').value = document.getElementById('inp-buscar-prod').value.trim();
            document.getElementById('np-foto').value = '';
            document.getElementById('modal-nuevo-prod').style.display = 'flex';
            setTimeout(() => document.getElementById('np-codigo').focus(), 80);
        }

        async function guardarProductoRapido() {
            const btn = document.getElementById('btn-guardar-np');
            const fd = new FormData();
            fd.append('accion_ajax', 'crear_producto_rapido');
            fd.append('codigo_barras', document.getElementById('np-codigo').value.trim());
            fd.append('nombre', document.getElementById('np-nombre').value.trim());
            fd.append('tipo_unidad', document.getElementById('np-unidad').value);
            fd.append('familia_id', document.getElementById('np-familia').value);
            fd.append('stock_minimo', document.getElementById('np-minimo').value);
            const fotoInp = document.getElementById('np-foto');
            if (fotoInp && fotoInp.files.length > 0) {
                fd.append('imagen_producto', fotoInp.files[0]);
            }

            btn.disabled = true; btn.innerText = 'Guardando...';
            try {
                const res = await fetch('compras.php', { method: 'POST', body: fd });
                const data = await res.json();
                if (data.ok) {
                    PRODUCTOS.push(data.producto);
                    seleccionarProducto(data.producto);
                    cerrarModal('modal-nuevo-prod');
                } else {
                    alert('❌ ' + (data.error || 'No se pudo crear el producto.'));
                }
            } catch (e) {
                alert('❌ Error de conexión al crear el producto.');
            }
            btn.disabled = false; btn.innerText = 'Guardar y Seleccionar';
        }

        // --- BUSCAR / VERIFICAR FACTURAS CARGADAS ---
        function abrirBuscadorFacturas() {
            document.getElementById('inp-buscar-fac').value = '';
            document.getElementById('modal-buscar-facturas').style.display = 'flex';
            buscarFacturasAjax();
            setTimeout(() => document.getElementById('inp-buscar-fac').focus(), 80);
        }

        async function buscarFacturasAjax() {
            const q = document.getElementById('inp-buscar-fac').value.trim();
            const cont = document.getElementById('resultado-busqueda-fac');
            cont.innerHTML = '<div style="padding:1rem; text-align:center; color:#64748b;">Buscando...</div>';
            try {
                const res = await fetch('compras.php?accion_ajax=buscar_factura&q=' + encodeURIComponent(q));
                const data = await res.json();
                if (!data.facturas || data.facturas.length === 0) {
                    cont.innerHTML = '<div style="padding:1.5rem; text-align:center; color:#dc2626; font-weight:bold;">❌ No se encontró ninguna factura cargada con ese criterio.</div>';
                    return;
                }
                let html = '<table class="tabla-compra"><thead><tr><th>N° Factura</th><th>Proveedor</th><th>Emisión</th><th>Total ($)</th><th>Estado</th><th>PDF</th></tr></thead><tbody>';
                data.facturas.forEach(f => {
                    const pagada = parseFloat(f.deuda_usd) <= 0.001;
                    html += `<tr>
                        <td style="font-weight:bold; color:#1e3a8a;">#${f.num_factura}</td>
                        <td>${f.proveedor}</td>
                        <td>${f.fecha_emision.split('-').reverse().join('/')}</td>
                        <td style="font-weight:bold;">$${parseFloat(f.total_usd).toFixed(2)}</td>
                        <td>${pagada ? '<span class="badge-var var-bajo">Pagada</span>' : '<span class="badge-var var-subio">Pendiente ($' + parseFloat(f.deuda_usd).toFixed(2) + ')</span>'}</td>
                        <td><a href="imprimir_compra.php?id=${f.id}" target="_blank" style="background:#059669; color:white; padding:4px 8px; border-radius:4px; text-decoration:none; font-size:0.78rem; font-weight:bold;">🖨️ PDF</a></td>
                    </tr>`;
                });
                html += '</tbody></table>';
                cont.innerHTML = html;
            } catch (e) {
                cont.innerHTML = '<div style="padding:1rem; text-align:center; color:#dc2626;">Error al consultar.</div>';
            }
        }
    </script>
</body>
</html>