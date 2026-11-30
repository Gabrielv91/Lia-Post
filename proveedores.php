<?php
session_start();
if (!isset($_SESSION['usuario_id']) || $_SESSION['usuario_rol'] != 'admin' || !isset($_SESSION['id_negocio'])) {
    header("Location: index.php");
    exit;
}
require_once 'conexion.php';

$id_negocio = intval($_SESSION['id_negocio']);
$usuario_id_sesion = intval($_SESSION['usuario_id']);

$mensaje = '';
if (isset($_SESSION['flash_proveedores'])) {
    $mensaje = $_SESSION['flash_proveedores'];
    unset($_SESSION['flash_proveedores']);
}

// --- AUTO-PARCHE DE COLUMNAS EN abonos_proveedores ---
$cols_ab = [
    'usuario_id'   => "INT NULL AFTER id_negocio",
    'moneda_pago'  => "VARCHAR(10) DEFAULT 'usd'",
    'monto_moneda' => "DECIMAL(12,2) DEFAULT 0.00",
    'tasa_cambio'  => "DECIMAL(10,4) DEFAULT 1.0000"
];
foreach ($cols_ab as $col => $def) {
    $chk = $conexion->query("SHOW COLUMNS FROM abonos_proveedores LIKE '$col'");
    if ($chk && $chk->num_rows == 0) {
        $conexion->query("ALTER TABLE abonos_proveedores ADD $col $def");
    }
}

// --- OBTENER NOMBRE Y TASA DEL NEGOCIO ACTUAL (MULTI-TENANT) ---
$nombre_mi_negocio = 'Nuestro Negocio';
$tasa = 36.50;
$tasa_euro = 1.08;

$q_datos_negocio = $conexion->query("SELECT nombre, tasa_dia FROM negocios WHERE id = $id_negocio LIMIT 1");
if ($q_datos_negocio && $q_datos_negocio->num_rows > 0) {
    $row_negocio = $q_datos_negocio->fetch_assoc();
    if (!empty(trim($row_negocio['nombre']))) $nombre_mi_negocio = trim($row_negocio['nombre']);
    if (isset($row_negocio['tasa_dia']) && floatval($row_negocio['tasa_dia']) > 0) {
        $tasa = floatval($row_negocio['tasa_dia']);
    }
}

$resultado_tasa = $conexion->query("SELECT tasa_dia, tasa_euro FROM configuracion ORDER BY id DESC LIMIT 1");
if ($resultado_tasa && $resultado_tasa->num_rows > 0) {
    $fila_t = $resultado_tasa->fetch_assoc();
    if ($tasa <= 1 && floatval($fila_t['tasa_dia']) > 0) $tasa = floatval($fila_t['tasa_dia']);
    if (isset($fila_t['tasa_euro']) && floatval($fila_t['tasa_euro']) > 0) $tasa_euro = floatval($fila_t['tasa_euro']);
}

$redirect_url = isset($_GET['ver']) ? "proveedores.php?ver=" . intval($_GET['ver']) : "proveedores.php";

// 1. REGISTRAR PROVEEDOR
if (isset($_POST['guardar_proveedor'])) {
    $empresa = $conexion->real_escape_string($_POST['empresa']);
    $vendedor = $conexion->real_escape_string($_POST['vendedor']);
    $telefono = $conexion->real_escape_string($_POST['telefono']);
    $conexion->query("INSERT INTO proveedores (id_negocio, empresa, vendedor, telefono) VALUES ($id_negocio, '$empresa', '$vendedor', '$telefono')");
    $_SESSION['flash_proveedores'] = "Proveedor registrado con éxito.";
    header("Location: $redirect_url"); exit;
}

// 2. EDITAR PROVEEDOR
if (isset($_POST['editar_proveedor'])) {
    $id = intval($_POST['proveedor_id_edit']);
    $empresa = $conexion->real_escape_string($_POST['empresa']);
    $vendedor = $conexion->real_escape_string($_POST['vendedor']);
    $telefono = $conexion->real_escape_string($_POST['telefono']);
    $conexion->query("UPDATE proveedores SET empresa='$empresa', vendedor='$vendedor', telefono='$telefono' WHERE id=$id AND id_negocio=$id_negocio");
    $_SESSION['flash_proveedores'] = "Datos del proveedor actualizados.";
    header("Location: $redirect_url"); exit;
}

// 3. REGISTRAR FACTURA NUEVA
if (isset($_POST['guardar_factura'])) {
    $prov_id = intval($_POST['proveedor_id']);
    $num_factura = $conexion->real_escape_string($_POST['num_factura']);
    $fecha_em = $conexion->real_escape_string($_POST['fecha_emision']);
    $fecha_ven = $conexion->real_escape_string($_POST['fecha_vencimiento']);
    $monto = floatval($_POST['monto_usd']);
    
    $conexion->query("INSERT INTO facturas_proveedores (id_negocio, proveedor_id, num_factura, fecha_emision, fecha_vencimiento, total_usd, deuda_usd) VALUES ($id_negocio, $prov_id, '$num_factura', '$fecha_em', '$fecha_ven', $monto, $monto)");
    $_SESSION['flash_proveedores'] = "Factura registrada con éxito.";
    header("Location: $redirect_url"); exit;
}

// 4. EDITAR FACTURA EXISTENTE
if (isset($_POST['editar_factura'])) {
    $id_fac = intval($_POST['factura_id_edit']);
    $num_factura = $conexion->real_escape_string($_POST['num_factura']);
    $fecha_em = $conexion->real_escape_string($_POST['fecha_emision']);
    $fecha_ven = $conexion->real_escape_string($_POST['fecha_vencimiento']);
    $nuevo_total = floatval($_POST['monto_usd']);

    $datos_fac = $conexion->query("SELECT total_usd, deuda_usd FROM facturas_proveedores WHERE id = $id_fac AND id_negocio = $id_negocio")->fetch_assoc();
    $pagado_hasta_ahora = floatval($datos_fac['total_usd']) - floatval($datos_fac['deuda_usd']);
    $nueva_deuda = max(0, $nuevo_total - $pagado_hasta_ahora);

    $conexion->query("UPDATE facturas_proveedores SET num_factura='$num_factura', fecha_emision='$fecha_em', fecha_vencimiento='$fecha_ven', total_usd=$nuevo_total, deuda_usd=$nueva_deuda WHERE id=$id_fac AND id_negocio = $id_negocio");
    $_SESSION['flash_proveedores'] = "Datos de la factura actualizados correctamente.";
    header("Location: $redirect_url"); exit;
}

// 5. ELIMINAR FACTURA POR COMPLETO
if (isset($_POST['eliminar_factura'])) {
    $id_fac = intval($_POST['factura_id_eliminar']);
    $conexion->query("DELETE FROM abonos_proveedores WHERE factura_id = $id_fac AND id_negocio = $id_negocio");
    $conexion->query("DELETE FROM facturas_proveedores WHERE id = $id_fac AND id_negocio = $id_negocio");
    $_SESSION['flash_proveedores'] = "Factura eliminada del sistema.";
    header("Location: $redirect_url"); exit;
}

// 6. REVERSAR ABONO
if (isset($_POST['eliminar_abono'])) {
    $id_abono = intval($_POST['abono_id_eliminar']);
    $id_fac = intval($_POST['factura_id_asociada']);
    $monto_reversar = floatval($_POST['monto_reversar']);

    $conexion->query("UPDATE facturas_proveedores SET deuda_usd = deuda_usd + $monto_reversar WHERE id = $id_fac AND id_negocio = $id_negocio");
    $conexion->query("DELETE FROM abonos_proveedores WHERE id = $id_abono AND id_negocio = $id_negocio");
    $_SESSION['flash_proveedores'] = "Abono reversado. El saldo deudor fue restaurado y el dinero volvió a caja.";
    header("Location: $redirect_url"); exit;
}

// 7. REGISTRAR ABONO GLOBAL (MODO MIXTO + LÓGICA FIFO)
if (isset($_POST['guardar_abono_global'])) {
    $proveedor_id = intval($_POST['proveedor_id_pago'] ?? 0);
    $tasa_aplicada = floatval($_POST['tasa_aplicada'] ?? $tasa);
    if ($tasa_aplicada <= 0) $tasa_aplicada = $tasa;
    $ref_global = $conexion->real_escape_string(trim($_POST['referencia_mixta'] ?? ''));

    $pool = [];

    $efectivo_usd = floatval($_POST['monto_efectivo_usd'] ?? 0);
    if ($efectivo_usd > 0) $pool[] = ['metodo' => 'efectivo_usd', 'moneda' => 'usd', 'usd' => $efectivo_usd, 'moneda_bruto' => $efectivo_usd, 'tasa' => 1.00, 'ref' => ''];

    $efectivo_bs = floatval($_POST['monto_efectivo_bs'] ?? 0);
    if ($efectivo_bs > 0) $pool[] = ['metodo' => 'efectivo_bs', 'moneda' => 'bs', 'usd' => $efectivo_bs / $tasa_aplicada, 'moneda_bruto' => $efectivo_bs, 'tasa' => $tasa_aplicada, 'ref' => ''];

    $pago_movil = floatval($_POST['monto_pago_movil'] ?? 0);
    if ($pago_movil > 0) $pool[] = ['metodo' => 'pago_movil', 'moneda' => 'bs', 'usd' => $pago_movil / $tasa_aplicada, 'moneda_bruto' => $pago_movil, 'tasa' => $tasa_aplicada, 'ref' => $ref_global];

    $transferencia_bs = floatval($_POST['monto_transferencia_bs'] ?? 0);
    if ($transferencia_bs > 0) $pool[] = ['metodo' => 'transferencia_bs', 'moneda' => 'bs', 'usd' => $transferencia_bs / $tasa_aplicada, 'moneda_bruto' => $transferencia_bs, 'tasa' => $tasa_aplicada, 'ref' => $ref_global];

    $punto_venta = floatval($_POST['monto_punto'] ?? 0);
    if ($punto_venta > 0) $pool[] = ['metodo' => 'punto_venta', 'moneda' => 'bs', 'usd' => $punto_venta / $tasa_aplicada, 'moneda_bruto' => $punto_venta, 'tasa' => $tasa_aplicada, 'ref' => $ref_global];

    $biopago = floatval($_POST['monto_biopago'] ?? 0);
    if ($biopago > 0) $pool[] = ['metodo' => 'biopago', 'moneda' => 'bs', 'usd' => $biopago / $tasa_aplicada, 'moneda_bruto' => $biopago, 'tasa' => $tasa_aplicada, 'ref' => $ref_global];

    $trueque = floatval($_POST['monto_trueque'] ?? 0);
    if ($trueque > 0) {
        $det_t = $conexion->real_escape_string(trim($_POST['detalle_trueque'] ?? ''));
        $ref_t = !empty($det_t) ? "Detalle: $det_t" : "Trueque / Mercancía";
        $pool[] = ['metodo' => 'trueque', 'moneda' => 'usd', 'usd' => $trueque, 'moneda_bruto' => $trueque, 'tasa' => 1.00, 'ref' => $ref_t];
    }

    $zelle_usd = floatval($_POST['monto_zelle'] ?? 0);
    if ($zelle_usd > 0) {
        $det_z = $conexion->real_escape_string(trim($_POST['detalle_zelle'] ?? ''));
        $ref_z = !empty($det_z) ? $det_z : "Zelle / Binance";
        $pool[] = ['metodo' => 'zelle', 'moneda' => 'usd', 'usd' => $zelle_usd, 'moneda_bruto' => $zelle_usd, 'tasa' => 1.00, 'ref' => $ref_z];
    }

    $monto_disponible_usd = 0;
    foreach ($pool as $p) $monto_disponible_usd += $p['usd'];
    $total_abonado_mostrar = $monto_disponible_usd;

    if ($proveedor_id > 0 && $monto_disponible_usd > 0.001) {
        $q_facturas = "SELECT id, deuda_usd FROM facturas_proveedores WHERE proveedor_id = $proveedor_id AND id_negocio = $id_negocio AND deuda_usd > 0 ORDER BY fecha_emision ASC, id ASC";
        $res_facturas = $conexion->query($q_facturas);

        while ($res_facturas && $factura = $res_facturas->fetch_assoc()) {
            if ($monto_disponible_usd <= 0.001) break;

            $id_fac = intval($factura['id']);
            $deuda = floatval($factura['deuda_usd']);
            $pago_aplicado_fac = min($monto_disponible_usd, $deuda);
            $nueva_deuda = max(0, round($deuda - $pago_aplicado_fac, 2));

            $conexion->query("UPDATE facturas_proveedores SET deuda_usd = $nueva_deuda WHERE id = $id_fac AND id_negocio = $id_negocio");

            $usd_a_cubrir = $pago_aplicado_fac;
            foreach ($pool as &$p) {
                if ($usd_a_cubrir <= 0.001) break;
                if ($p['usd'] <= 0.001) continue;

                $usd_tomado = min($p['usd'], $usd_a_cubrir);
                $moneda_tomada = ($p['usd'] > 0) ? ($usd_tomado / $p['usd']) * $p['moneda_bruto'] : 0;

                $p['usd'] -= $usd_tomado;
                $p['moneda_bruto'] -= $moneda_tomada;
                $usd_a_cubrir -= $usd_tomado;

                $met_ins = $p['metodo'];
                $mon_ins = $p['moneda'];
                $tasa_ins = $p['tasa'];
                $ref_ins = $conexion->real_escape_string($p['ref']);

                $conexion->query("INSERT INTO abonos_proveedores (id_negocio, usuario_id, factura_id, monto_usd, metodo_pago, referencia, moneda_pago, monto_moneda, tasa_cambio) 
                                  VALUES ($id_negocio, $usuario_id_sesion, $id_fac, $usd_tomado, '$met_ins', '$ref_ins', '$mon_ins', $moneda_tomada, $tasa_ins)");
            }
            $monto_disponible_usd -= $pago_aplicado_fac;
        }
        $_SESSION['flash_proveedores'] = "Abono procesado por $" . number_format($total_abonado_mostrar, 2) . " USD y descontado de caja.";
    }
    header("Location: $redirect_url"); exit;
}

// 8. ELIMINAR PROVEEDOR
if (isset($_POST['eliminar_proveedor'])) {
    $id_eliminar = intval($_POST['proveedor_id_eliminar']);
    $check_facturas = $conexion->query("SELECT id FROM facturas_proveedores WHERE proveedor_id = $id_eliminar AND id_negocio = $id_negocio LIMIT 1");
    
    if ($check_facturas && $check_facturas->num_rows > 0) {
        $_SESSION['flash_proveedores'] = "❌ Error: No se puede eliminar el proveedor porque tiene facturas en su historial.";
    } else {
        try {
            $conexion->query("DELETE FROM proveedores WHERE id = $id_eliminar AND id_negocio = $id_negocio");
            $_SESSION['flash_proveedores'] = ($conexion->affected_rows > 0) ? "🗑️ Proveedor eliminado correctamente." : "❌ Error: No se pudo eliminar el proveedor.";
        } catch (mysqli_sql_exception $e) {
            $_SESSION['flash_proveedores'] = "❌ Error: Este proveedor está asociado a uno o más productos en el inventario.";
        }
    }
    header("Location: proveedores.php"); exit;
}

// CONSULTAR EL GRAN TOTAL DEL NEGOCIO
$res_gran_total = $conexion->query("SELECT SUM(deuda_usd) as gran_total, COUNT(id) as total_facturas FROM facturas_proveedores WHERE id_negocio = $id_negocio AND deuda_usd > 0")->fetch_assoc();
$gran_total_deuda = floatval($res_gran_total['gran_total'] ?? 0);
$total_facturas_pendientes = intval($res_gran_total['total_facturas'] ?? 0);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cuentas por Pagar - Lia POS</title>
    <link rel="stylesheet" href="css/style.css?v=<?php echo time(); ?>">
    <style>
        .pantalla-completa { padding: 2rem; max-width: 1200px; margin: 0 auto; }
        .alerta-vencida { background: #fee2e2; color: #ef4444; padding: 2px 6px; border-radius: 4px; font-weight: bold; font-size: 0.8rem; }
        .alerta-ok { background: #d1fae5; color: #10b981; padding: 2px 6px; border-radius: 4px; font-weight: bold; font-size: 0.8rem; }
        .modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); align-items: center; justify-content: center; z-index: 1000; padding: 1rem; box-sizing: border-box; }
        .modal-caja { background: white; padding: 2rem; border-radius: 8px; width: 400px; max-width: 100%; box-shadow: 0 10px 25px rgba(0,0,0,0.2); }
        .tarjeta-balance-global { background: white; padding: 1.5rem 2rem; border-radius: 10px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); border-left: 6px solid #f59e0b; margin-bottom: 2rem; display: flex; justify-content: space-between; align-items: center; }
        .historial-pagos-celda { font-size: 0.85rem; color: #64748b; line-height: 1.5; background: #f8fafc; padding: 0.5rem; border-radius: 6px; border: 1px dashed #cbd5e1; }
        .barra-herramientas { display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.5rem; flex-wrap: wrap; gap: 1rem; }
        .tarjeta-perfil { background: white; padding: 1.5rem; border-radius: 10px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); margin-bottom: 2rem; display: flex; justify-content: space-between; align-items: center; border-top: 4px solid #1e3a8a; }
        .btn-pequeno { padding: 0.3rem 0.6rem; font-size: 0.8rem; border-radius: 4px; border: none; cursor: pointer; color: white; font-weight: bold; text-decoration: none; display: inline-block; }
        .btn-pequeno-editar { background: #f59e0b; }
        .btn-pequeno-borrar { background: #ef4444; }
        .input-mixto { width: 100%; box-sizing: border-box; padding: 0.45rem; border: 1px solid #cbd5e1; border-radius: 4px; }
    </style>
</head>
<body style="background-color: #f8fafc;">
    <header class="top-bar">
        <div style="display: flex; align-items: center; gap: 1rem;">
            <a href="menu.php" style="text-decoration: none; font-size: 1.5rem;">⬅️</a>
            <h1>Cuentas por Pagar a Proveedores</h1>
        </div>
        <div style="font-size: 0.9rem; color: var(--texto-secundario);">
            Tasa: <strong style="color: #10b981;"><?php echo number_format($tasa, 2, '.', ''); ?> Bs</strong>
        </div>
    </header>

    <main class="pantalla-completa">
        <?php if($mensaje): ?>
            <div style="background: #d1fae5; color: #065f46; padding: 1rem; border-radius: 6px; margin-bottom: 1rem; font-weight: bold; border-left: 4px solid #10b981;">✅ <?php echo $mensaje; ?></div>
        <?php endif; ?>

        <?php 
        if(!isset($_GET['ver'])): 
            $proveedores = $conexion->query("
                SELECT p.*, 
                (SELECT SUM(deuda_usd) FROM facturas_proveedores WHERE proveedor_id = p.id AND id_negocio = $id_negocio AND deuda_usd > 0) as deuda_total
                FROM proveedores p WHERE p.id_negocio = $id_negocio ORDER BY empresa ASC
            ");
        ?>
            <div class="tarjeta-balance-global">
                <div>
                    <h3 style="color: #64748b; font-size: 0.85rem; font-weight: bold; text-transform: uppercase; margin-bottom: 0.3rem;">Total Obligaciones Pendientes</h3>
                    <div style="font-size: 2.4rem; font-weight: bold; color: #b91c1c;">$<?php echo number_format($gran_total_deuda, 2); ?></div>
                </div>
                <div style="text-align: right;">
                    <span style="background: #fef3c7; color: #d97706; padding: 0.6rem 1.2rem; border-radius: 20px; font-weight: bold; font-size: 0.95rem; border: 1px solid #fde68a;">
                        🏢 <?php echo $total_facturas_pendientes; ?> Facturas por Liquidar
                    </span>
                </div>
            </div>

            <div class="barra-herramientas">
                <h2 style="color: var(--texto-principal); margin: 0;">Directorio de Proveedores</h2>
                <button onclick="document.getElementById('modal-nuevo-prov').style.display='flex'" class="btn-login" style="margin: 0; padding: 0.6rem 1.2rem; background: #3b82f6; width: auto;">➕ Nuevo Proveedor</button>
            </div>

            <div style="background: white; border-radius: 8px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); overflow-x: auto;">
                <table class="tabla-inventario" style="width: 100%; margin: 0;">
                    <thead><tr><th>Empresa</th><th>Contacto</th><th>Deuda Pendiente</th><th>Acciones</th></tr></thead>
                    <tbody>
                        <?php while($p = $proveedores->fetch_assoc()): 
                            $deuda = floatval($p['deuda_total']);
                            $tlf_limpio = preg_replace('/[^0-9]/', '', $p['telefono']);
                            if (strpos($tlf_limpio, '0') === 0) $tlf_limpio = '58' . substr($tlf_limpio, 1);
                            
                            $texto_wa = "Hola *" . trim($p['vendedor']) . "*, te escribo desde *" . trim($nombre_mi_negocio) . "* para revisar el estado de cuenta de *" . trim($p['empresa']) . "*.\n\n";
                            if ($deuda > 0) {
                                $texto_wa .= "🔹 *Facturas Pendientes:*\n";
                                $prov_id_loop = $p['id'];
                                $q_facturas_wa = $conexion->query("SELECT id, num_factura, total_usd, deuda_usd FROM facturas_proveedores WHERE proveedor_id = $prov_id_loop AND id_negocio = $id_negocio AND deuda_usd > 0 ORDER BY fecha_vencimiento ASC");
                                while($f_wa = $q_facturas_wa->fetch_assoc()) {
                                    $id_fac = $f_wa['id'];
                                    $texto_wa .= "• Fac #" . $f_wa['num_factura'] . " (Monto Original: $" . number_format($f_wa['total_usd'], 2) . ")\n";
                                    $q_abonos_wa = $conexion->query("SELECT monto_usd, metodo_pago, tasa_cambio, monto_moneda, DATE_FORMAT(fecha, '%d/%m/%Y') as fecha_fmt FROM abonos_proveedores WHERE factura_id = $id_fac AND id_negocio = $id_negocio ORDER BY fecha ASC");
                                    if($q_abonos_wa && $q_abonos_wa->num_rows > 0) {
                                        while($abono = $q_abonos_wa->fetch_assoc()) {
                                            $metodo_limpio = ucwords(str_replace('_', ' ', $abono['metodo_pago']));
                                            $linea_abono = "  ↳ Abono: $" . number_format($abono['monto_usd'], 2) . " (" . $metodo_limpio . " - " . $abono['fecha_fmt'] . ")";
                                            $tasa_guardada = floatval($abono['tasa_cambio'] ?? 0);
                                            if ($tasa_guardada > 1) {
                                                $monto_en_bs = floatval($abono['monto_moneda'] ?? ($abono['monto_usd'] * $tasa_guardada));
                                                $linea_abono .= " -> *" . number_format($monto_en_bs, 2, ',', '.') . " Bs* (Tasa: " . number_format($tasa_guardada, 2, ',', '.') . ")";
                                            }
                                            $texto_wa .= $linea_abono . "\n";
                                        }
                                    }
                                    $texto_wa .= "  *-> Resta: $" . number_format($f_wa['deuda_usd'], 2) . "*\n\n";
                                }
                                $texto_wa .= "💰 *Deuda Total: $" . number_format($deuda, 2) . "*";
                            } else {
                                $texto_wa .= "✅ Actualmente tenemos todas las facturas al día con ustedes.";
                            }
                        ?>
                        <tr>
                            <td style="font-weight: bold; font-size: 1.1rem; color: #1e3a8a;"><?php echo htmlspecialchars($p['empresa']); ?></td>
                            <td style="color: #64748b;">👤 <?php echo htmlspecialchars($p['vendedor']); ?><br>📞 <?php echo htmlspecialchars($p['telefono']); ?></td>
                            <td style="font-weight: bold; font-size: 1.2rem; color: <?php echo ($deuda>0)?'#ef4444':'#10b981'; ?>;">$<?php echo number_format($deuda, 2); ?></td>
                            <td style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
                                <a href="?ver=<?php echo $p['id']; ?>" class="btn-login" style="padding: 0.4rem 0.8rem; font-size: 0.85rem; background: #475569; text-decoration:none; width:auto; margin:0;">📄 Abrir Perfil</a>
                                <button onclick="abrirModalEditarProv(<?php echo $p['id']; ?>, '<?php echo addslashes($p['empresa']); ?>', '<?php echo addslashes($p['vendedor']); ?>', '<?php echo addslashes($p['telefono']); ?>')" class="btn-login" style="padding: 0.4rem 0.8rem; font-size: 0.85rem; background: #f59e0b; width:auto; margin:0;">✏️ Editar</button>
                                <a href="https://wa.me/<?php echo $tlf_limpio; ?>?text=<?php echo urlencode($texto_wa); ?>" target="_blank" class="btn-login" style="padding: 0.4rem 0.8rem; font-size: 0.85rem; background: #25D366; text-decoration:none; width:auto; margin:0;">💬 WA</a>
                                <button onclick="abrirModalEliminarProv(<?php echo $p['id']; ?>, '<?php echo addslashes($p['empresa']); ?>', <?php echo $deuda; ?>)" class="btn-login" style="padding: 0.4rem 0.8rem; font-size: 0.85rem; background: #fee2e2; color: #ef4444; border: 1px solid #fca5a5; width:auto; margin:0;">🗑️</button>
                            </td>
                        </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            </div>

        <?php 
        else: 
            $id_ver = intval($_GET['ver']);
            $prov_info = $conexion->query("SELECT * FROM proveedores WHERE id = $id_ver AND id_negocio = $id_negocio")->fetch_assoc();
            if (!$prov_info) { echo "<div style='text-align:center; margin-top: 2rem;'><h2>Proveedor no encontrado.</h2></div>"; exit; }

            $facturas_pendientes = $conexion->query("SELECT * FROM facturas_proveedores WHERE proveedor_id = $id_ver AND id_negocio = $id_negocio AND deuda_usd > 0 ORDER BY fecha_vencimiento ASC");
            $facturas_pagadas = $conexion->query("SELECT * FROM facturas_proveedores WHERE proveedor_id = $id_ver AND id_negocio = $id_negocio AND deuda_usd <= 0 ORDER BY fecha_emision DESC");
            $deuda_prov = floatval($conexion->query("SELECT SUM(deuda_usd) as total FROM facturas_proveedores WHERE proveedor_id = $id_ver AND id_negocio = $id_negocio AND deuda_usd > 0")->fetch_assoc()['total'] ?? 0);
        ?>

            <div class="barra-herramientas">
                <a href="proveedores.php" class="btn-login" style="background: #94a3b8; text-decoration: none; padding: 0.6rem 1.2rem; margin: 0; width: auto;">⬅️ Volver al Directorio</a>
                <div style="display: flex; gap: 1rem;">
                    <button onclick="abrirModalFactura(<?php echo $prov_info['id']; ?>, '<?php echo addslashes($prov_info['empresa']); ?>')" class="btn-login" style="background: #3b82f6; margin: 0; width: auto;">➕ Cargar Factura</button>
                    <?php if($deuda_prov > 0): ?>
                        <button onclick="abrirModalAbonoGlobal(<?php echo $prov_info['id']; ?>, '<?php echo addslashes($prov_info['empresa']); ?>', <?php echo $deuda_prov; ?>)" class="btn-login" style="background: #10b981; margin: 0; width: auto;">💰 Registrar Pago</button>
                    <?php endif; ?>
                </div>
            </div>

            <div class="tarjeta-perfil">
                <div>
                    <h2 style="color: #1e3a8a; margin-bottom: 0.5rem; font-size: 1.8rem;"><?php echo htmlspecialchars($prov_info['empresa']); ?></h2>
                    <p style="color: #64748b; margin: 0; font-size: 1.1rem;">👤 <?php echo htmlspecialchars($prov_info['vendedor']); ?> &nbsp;|&nbsp; 📞 <?php echo htmlspecialchars($prov_info['telefono']); ?></p>
                </div>
                <div style="text-align: right; background: #f8fafc; padding: 1rem 1.5rem; border-radius: 8px; border: 1px solid var(--borde);">
                    <span style="font-size: 0.9rem; color: #64748b; font-weight: bold;">DEUDA ACTUAL</span><br>
                    <span style="font-size: 2rem; font-weight: bold; color: <?php echo ($deuda_prov > 0) ? '#ef4444' : '#10b981'; ?>;">$<?php echo number_format($deuda_prov, 2); ?></span>
                </div>
            </div>

            <div style="background: white; padding: 1.5rem; border-radius: 8px; border-left: 5px solid #ef4444; box-shadow: 0 4px 6px rgba(0,0,0,0.05); margin-bottom: 2rem;">
                <h3 style="margin-bottom: 1rem; color: #b91c1c;">🔴 Facturas Pendientes</h3>
                <table class="tabla-inventario" style="width: 100%;">
                    <thead><tr><th>N° Factura</th><th>Fechas</th><th>Deuda Restante</th><th style="width: 35%;">Detalle de Pagos Realizados</th></tr></thead>
                    <tbody>
                        <?php if($facturas_pendientes->num_rows > 0): while($f = $facturas_pendientes->fetch_assoc()): 
                            $vencida = (strtotime($f['fecha_vencimiento']) < strtotime(date('Y-m-d')));
                            $id_fac = $f['id'];
                            $q_abonos = $conexion->query("SELECT * FROM abonos_proveedores WHERE factura_id = $id_fac AND id_negocio = $id_negocio ORDER BY fecha ASC");
                            $html_abonos = "";
                            if($q_abonos && $q_abonos->num_rows > 0) {
                                while($ab = $q_abonos->fetch_assoc()) {
                                    $metodo = ucwords(str_replace('_', ' ', $ab['metodo_pago']));
                                    $fecha_fmt = date('d/m/y h:i A', strtotime($ab['fecha']));
                                    $ref = $ab['referencia'] ? " (Ref: ".htmlspecialchars($ab['referencia']).")" : "";
                                    $detalle_moneda = (isset($ab['moneda_pago']) && $ab['moneda_pago'] == 'bs')
                                        ? "<br><small style='color:#64748b;'>Pagó <b>".number_format($ab['monto_moneda'], 2, ',', '.')." Bs</b> (Tasa: ".number_format($ab['tasa_cambio'], 2).")</small>" : "";

                                    $html_abonos .= "<div style='display:flex; justify-content:space-between; align-items:center; margin-bottom:4px; border-bottom:1px dashed #cbd5e1; padding-bottom:4px;'>
                                        <span style='font-size:0.8rem;'><strong style='color:#10b981;'>$".number_format($ab['monto_usd'],2)."</strong> el $fecha_fmt <br><small style='color:#64748b;'>$metodo $ref</small>$detalle_moneda</span>
                                        <form method='POST' style='margin:0;' onsubmit='return confirm(\"¿Seguro que deseas REVERSAR este pago de $".number_format($ab['monto_usd'],2)."? La deuda volverá a la factura y el dinero a caja.\");'>
                                            <input type='hidden' name='abono_id_eliminar' value='".$ab['id']."'>
                                            <input type='hidden' name='factura_id_asociada' value='".$id_fac."'>
                                            <input type='hidden' name='monto_reversar' value='".$ab['monto_usd']."'>
                                            <button type='submit' name='eliminar_abono' style='background:none; border:none; color:#ef4444; font-size:1rem; cursor:pointer;' title='Reversar Pago'>❌</button>
                                        </form>
                                    </div>";
                                }
                            } else { $html_abonos = "<em>Sin abonos registrados.</em>"; }
                        ?>
                        <tr>
                            <td>
                                <span style="font-weight: bold; font-size: 1.1rem;">#<?php echo htmlspecialchars($f['num_factura']); ?></span>
                                <div style="display:flex; gap: 0.5rem; margin-top: 0.8rem;">
                                    <button onclick="abrirModalEditarFac(<?php echo $f['id']; ?>, '<?php echo addslashes($f['num_factura']); ?>', <?php echo $f['total_usd']; ?>, '<?php echo $f['fecha_emision']; ?>', '<?php echo $f['fecha_vencimiento']; ?>')" class="btn-pequeno btn-pequeno-editar">✏️ Editar</button>
                                    <form method="POST" style="margin:0;" onsubmit="return confirm('⚠️ ¿Eliminar la factura por completo? (Se borrarán sus abonos también)');">
                                        <input type="hidden" name="factura_id_eliminar" value="<?php echo $f['id']; ?>">
                                        <button type="submit" name="eliminar_factura" class="btn-pequeno btn-pequeno-borrar">🗑️</button>
                                    </form>
                                </div>
                            </td>
                            <td>
                                <small style="color: #64748b;">Emisión: <?php echo date('d/m/Y', strtotime($f['fecha_emision'])); ?></small><br>
                                Vence: <?php echo date('d/m/Y', strtotime($f['fecha_vencimiento'])); ?>
                                <span class="<?php echo $vencida ? 'alerta-vencida' : 'alerta-ok'; ?>" style="margin-left: 5px;"><?php echo $vencida ? '⚠️ Vencida' : 'A tiempo'; ?></span>
                            </td>
                            <td>
                                <span style="color: #94a3b8; font-size: 0.85rem; text-decoration: line-through;">Total: $<?php echo number_format($f['total_usd'], 2); ?></span><br>
                                <span style="color: #ef4444; font-weight: bold; font-size: 1.2rem;">Resta: $<?php echo number_format($f['deuda_usd'], 2); ?></span>
                            </td>
                            <td><div class="historial-pagos-celda"><?php echo $html_abonos; ?></div></td>
                        </tr>
                        <?php endwhile; else: ?>
                            <tr><td colspan="4" style="text-align: center; color: #94a3b8; padding: 1.5rem;">No hay facturas pendientes. ¡Todo al día! 🎉</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div style="background: white; padding: 1.5rem; border-radius: 8px; border-left: 5px solid #10b981; box-shadow: 0 4px 6px rgba(0,0,0,0.05);">
                <h3 style="margin-bottom: 1rem; color: #065f46;">✅ Facturas Pagadas</h3>
                <table class="tabla-inventario" style="width: 100%;">
                    <thead><tr><th>N° Factura</th><th>Emisión</th><th>Total Pagado</th><th style="width: 35%;">Detalle de Pagos Realizados</th><th>Acciones</th></tr></thead>
                    <tbody>
                        <?php if($facturas_pagadas->num_rows > 0): while($fp = $facturas_pagadas->fetch_assoc()): 
                            $id_fac_cerrada = $fp['id'];
                            $q_abonos_cerrados = $conexion->query("SELECT * FROM abonos_proveedores WHERE factura_id = $id_fac_cerrada AND id_negocio = $id_negocio ORDER BY fecha ASC");
                            $html_abonos_cerrados = "";
                            if($q_abonos_cerrados && $q_abonos_cerrados->num_rows > 0) {
                                while($ab_c = $q_abonos_cerrados->fetch_assoc()) {
                                    $metodo_c = ucwords(str_replace('_', ' ', $ab_c['metodo_pago']));
                                    $fecha_fmt_c = date('d/m/y h:i A', strtotime($ab_c['fecha']));
                                    $ref_c = $ab_c['referencia'] ? " (Ref: ".htmlspecialchars($ab_c['referencia']).")" : "";
                                    $detalle_moneda_c = (isset($ab_c['moneda_pago']) && $ab_c['moneda_pago'] == 'bs')
                                        ? "<br><small style='color:#047857;'>Pagó <b>".number_format($ab_c['monto_moneda'], 2, ',', '.')." Bs</b> (Tasa: ".number_format($ab_c['tasa_cambio'], 2).")</small>" : "";
                                    $html_abonos_cerrados .= "<div style='margin-bottom:4px; border-bottom:1px dashed #a7f3d0; padding-bottom:4px;'><span style='font-size:0.8rem;'><strong style='color:#065f46;'>$".number_format($ab_c['monto_usd'],2)."</strong> el $fecha_fmt_c <br><small style='color:#047857;'>$metodo_c $ref_c</small>$detalle_moneda_c</span></div>";
                                }
                            } else { $html_abonos_cerrados = "<em>Detalle no disponible.</em>"; }
                        ?>
                        <tr>
                            <td style="font-weight: bold; color: #64748b;">#<?php echo htmlspecialchars($fp['num_factura']); ?></td>
                            <td><?php echo date('d/m/Y', strtotime($fp['fecha_emision'])); ?></td>
                            <td style="color: #10b981; font-weight: bold; font-size: 1.1rem;">$<?php echo number_format($fp['total_usd'], 2); ?></td>
                            <td><div class="historial-pagos-celda" style="border-color: #a7f3d0; background: #ecfdf5;"><?php echo $html_abonos_cerrados; ?></div></td>
                            <td>
                                <form method="POST" style="margin:0;" onsubmit="return confirm('⚠️ ¿Eliminar la factura del historial?');">
                                    <input type="hidden" name="factura_id_eliminar" value="<?php echo $fp['id']; ?>">
                                    <button type="submit" name="eliminar_factura" class="btn-pequeno btn-pequeno-borrar">🗑️ Eliminar</button>
                                </form>
                            </td>
                        </tr>
                        <?php endwhile; else: ?>
                            <tr><td colspan="5" style="text-align: center; color: #94a3b8; padding: 1rem;">No hay historial.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </main>

    <!-- MODALES DE PROVEEDORES Y FACTURAS -->
    <div id="modal-nuevo-prov" class="modal">
        <div class="modal-caja">
            <h3 style="margin-bottom: 1rem; color: #1e3a8a;">🏢 Registrar Proveedor</h3>
            <form method="POST">
                <div style="margin-bottom: 1rem;"><label>Empresa Distribuidora</label><input type="text" name="empresa" required class="input-cliente" style="width: 100%; padding: 0.6rem;"></div>
                <div style="margin-bottom: 1rem;"><label>Nombre del Vendedor</label><input type="text" name="vendedor" required class="input-cliente" style="width: 100%; padding: 0.6rem;"></div>
                <div style="margin-bottom: 1.5rem;"><label>Teléfono / WhatsApp</label><input type="text" name="telefono" required class="input-cliente" style="width: 100%; padding: 0.6rem;"></div>
                <div style="display: flex; gap: 1rem;">
                    <button type="submit" name="guardar_proveedor" class="btn-login" style="width: 100%; background: #3b82f6;">Guardar</button>
                    <button type="button" onclick="cerrarModal('modal-nuevo-prov')" class="btn-login" style="width: 100%; background: #94a3b8;">Cancelar</button>
                </div>
            </form>
        </div>
    </div>

    <div id="modal-editar-prov" class="modal">
        <div class="modal-caja">
            <h3 style="margin-bottom: 1rem; color: #f59e0b;">✏️ Editar Proveedor</h3>
            <form method="POST">
                <input type="hidden" name="proveedor_id_edit" id="edit-prov-id">
                <div style="margin-bottom: 1rem;"><label>Empresa</label><input type="text" name="empresa" id="edit-empresa" required class="input-cliente" style="width: 100%; padding: 0.6rem;"></div>
                <div style="margin-bottom: 1rem;"><label>Vendedor</label><input type="text" name="vendedor" id="edit-vendedor" required class="input-cliente" style="width: 100%; padding: 0.6rem;"></div>
                <div style="margin-bottom: 1.5rem;"><label>WhatsApp</label><input type="text" name="telefono" id="edit-telefono" required class="input-cliente" style="width: 100%; padding: 0.6rem;"></div>
                <div style="display: flex; gap: 1rem;">
                    <button type="submit" name="editar_proveedor" class="btn-login" style="width: 100%; background: #f59e0b;">Actualizar</button>
                    <button type="button" onclick="cerrarModal('modal-editar-prov')" class="btn-login" style="width: 100%; background: #94a3b8;">Cancelar</button>
                </div>
            </form>
        </div>
    </div>

    <div id="modal-factura" class="modal">
        <div class="modal-caja">
            <h3 style="margin-bottom: 1rem; color: #1e3a8a;">Cargar Factura a <span id="nom-prov"></span></h3>
            <form method="POST">
                <input type="hidden" name="proveedor_id" id="input-prov-id">
                <div style="margin-bottom: 1rem;"><label>N° de Factura</label><input type="text" name="num_factura" required class="input-cliente" style="width:100%; padding: 0.6rem;"></div>
                <div style="margin-bottom: 1rem;"><label>Monto Total ($)</label><input type="number" step="0.01" name="monto_usd" required class="input-cliente" style="width:100%; padding: 0.6rem;"></div>
                <div style="margin-bottom: 1rem;"><label>Fecha Emisión</label><input type="date" name="fecha_emision" required class="input-cliente" style="width:100%; padding: 0.6rem;" value="<?php echo date('Y-m-d'); ?>"></div>
                <div style="margin-bottom: 1.5rem;"><label>Fecha Vencimiento</label><input type="date" name="fecha_vencimiento" required class="input-cliente" style="width:100%; padding: 0.6rem;"></div>
                <div style="display: flex; gap: 1rem;">
                    <button type="submit" name="guardar_factura" class="btn-login" style="width: 100%; background: #3b82f6;">Guardar</button>
                    <button type="button" onclick="cerrarModal('modal-factura')" class="btn-login" style="width: 100%; background: #94a3b8;">Cancelar</button>
                </div>
            </form>
        </div>
    </div>

    <div id="modal-editar-factura" class="modal">
        <div class="modal-caja">
            <h3 style="margin-bottom: 1rem; color: #f59e0b;">✏️ Corregir Datos de Factura</h3>
            <form method="POST">
                <input type="hidden" name="factura_id_edit" id="edit-fac-id">
                <div style="margin-bottom: 1rem;"><label>N° de Factura</label><input type="text" name="num_factura" id="edit-fac-num" required class="input-cliente" style="width:100%; padding: 0.6rem;"></div>
                <div style="margin-bottom: 1rem;"><label>Monto Total Original ($)</label><input type="number" step="0.01" name="monto_usd" id="edit-fac-monto" required class="input-cliente" style="width:100%; padding: 0.6rem;"></div>
                <div style="margin-bottom: 1rem;"><label>Fecha Emisión</label><input type="date" name="fecha_emision" id="edit-fac-fe" required class="input-cliente" style="width:100%; padding: 0.6rem;"></div>
                <div style="margin-bottom: 1.5rem;"><label>Fecha Vencimiento</label><input type="date" name="fecha_vencimiento" id="edit-fac-fv" required class="input-cliente" style="width:100%; padding: 0.6rem;"></div>
                <div style="display: flex; gap: 1rem;">
                    <button type="submit" name="editar_factura" class="btn-login" style="width: 100%; background: #f59e0b;">Actualizar</button>
                    <button type="button" onclick="cerrarModal('modal-editar-factura')" class="btn-login" style="width: 100%; background: #94a3b8;">Cancelar</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL ABONO GLOBAL A PROVEEDOR (ESTILO MIXTO IGUAL A CREDITOS.PHP) -->
    <div id="modal-abono-global" class="modal">
        <div id="modal-prov-caja" class="modal-caja" data-deuda="0" style="max-width: 750px; width: 100%; max-height: 95vh; overflow-y: auto; padding: 1.2rem;">
            <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid var(--borde); padding-bottom: 0.5rem; margin-bottom: 1rem;">
                <h3 style="color: #1e3a8a; margin: 0; font-size: 1.2rem;">💰 Registrar Pago a Proveedor</h3>
                <button type="button" onclick="cerrarModal('modal-abono-global')" style="background: none; border: none; font-size: 1.2rem; cursor: pointer;">X</button>
            </div>

            <div style="display: flex; gap: 1rem; margin-bottom: 1rem; align-items: center; flex-wrap: wrap;">
                <div style="flex: 1;">
                    <p style="margin: 0; color: #64748b; font-size: 0.9rem;">Proveedor: <br><strong id="txt-prov-pago" style="color: #0f172a; font-size: 1.1rem;"></strong></p>
                </div>
                <div style="flex: 1; background: #fef2f2; border: 1px solid #fecaca; padding: 0.5rem; border-radius: 6px; text-align: center; display: flex; justify-content: center; align-items: baseline; gap: 10px;">
                    <span style="color: #ef4444; font-size: 0.8rem; font-weight: bold;">DEUDA:</span>
                    <span style="color: #b91c1c; font-size: 1.3rem; font-weight: bold;">$<span id="txt-deuda-global">0.00</span></span>
                    <span style="color: #64748b; font-size: 0.9rem; font-weight: bold;"><span id="txt-deuda-bs">0,00</span> Bs</span>
                </div>
            </div>

            <form method="POST" onsubmit="return validarEnvioAbonoProv();">
                <input type="hidden" name="guardar_abono_global" value="1">
                <input type="hidden" name="proveedor_id_pago" id="input-prov-pago-id">

                <!-- Selector rápido de tasa para los montos en Bs -->
                <div style="background: #f8fafc; border: 1px solid #cbd5e1; padding: 0.6rem 0.9rem; border-radius: 6px; margin-bottom: 0.8rem; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.6rem;">
                    <div style="display: flex; gap: 1rem; align-items: center; font-size: 0.85rem;">
                        <strong style="color: #475569;">💱 Tasa Bs:</strong>
                        <label style="cursor:pointer;"><input type="radio" name="selector_tasa" value="dolar" onchange="aplicarTasaProv('dolar')" checked> Dólar (<b><?php echo number_format($tasa, 2); ?></b>)</label>
                        <label style="cursor:pointer;"><input type="radio" name="selector_tasa" value="euro" onchange="aplicarTasaProv('euro')"> Euro (<b><?php echo number_format($tasa_euro, 2); ?></b>)</label>
                    </div>
                    <div style="display: flex; align-items: center; gap: 6px;">
                        <span style="font-size: 0.8rem; color: #64748b;">Aplicar:</span>
                        <input type="number" step="0.01" min="0.01" name="tasa_aplicada" id="prov_tasa_custom" oninput="calcularTotalAbonoProv()" value="<?php echo number_format($tasa, 2, '.', ''); ?>" style="width: 100px; padding: 0.3rem; border: 1px solid #94a3b8; border-radius: 4px; font-weight: bold;">
                    </div>
                </div>

                <div style="background: #f0fdf4; border: 1px solid #bbf7d0; padding: 1rem; border-radius: 6px; margin-bottom: 1rem;">
                    <h4 style="color: #166534; margin-top: 0; margin-bottom: 0.8rem; text-align: center; font-size: 1rem;">🧮 Ingresar Montos (Se descuentan de cada caja)</h4>
                    
                    <div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 0.6rem; margin-bottom: 0.6rem;">
                        <div><label style="font-size: 0.8rem; font-weight: bold; color: #334155; display: block;">💵 Efectivo ($):</label><input type="number" step="0.01" name="monto_efectivo_usd" class="input-mixto calc-prov" placeholder="0.00"></div>
                        <div><label style="font-size: 0.8rem; font-weight: bold; color: #334155; display: block;">💵 Efectivo (Bs):</label><input type="number" step="0.01" name="monto_efectivo_bs" class="input-mixto calc-prov" placeholder="0.00"></div>
                        <div><label style="font-size: 0.8rem; font-weight: bold; color: #334155; display: block;">📱 Pago Móvil (Bs):</label><input type="number" step="0.01" name="monto_pago_movil" class="input-mixto calc-prov" placeholder="0.00"></div>
                        <div><label style="font-size: 0.8rem; font-weight: bold; color: #334155; display: block;">🏦 Transf. (Bs):</label><input type="number" step="0.01" name="monto_transferencia_bs" class="input-mixto calc-prov" placeholder="0.00"></div>
                        <div><label style="font-size: 0.8rem; font-weight: bold; color: #334155; display: block;">💳 P. Venta (Bs):</label><input type="number" step="0.01" name="monto_punto" class="input-mixto calc-prov" placeholder="0.00"></div>
                        <div><label style="font-size: 0.8rem; font-weight: bold; color: #334155; display: block;">👆 Biopago (Bs):</label><input type="number" step="0.01" name="monto_biopago" class="input-mixto calc-prov" placeholder="0.00"></div>
                    </div>

                    <div style="background: #fffbeb; padding: 0.7rem; border-radius: 6px; border: 1px dashed #fcd34d; margin-bottom: 0.5rem; display: flex; gap: 10px; align-items: flex-end;">
                        <div style="width: 35%;"><label style="font-size: 0.8rem; font-weight: bold; color: #92400e; display: block;">📦 Trueque ($):</label><input type="number" step="0.01" name="monto_trueque" class="input-mixto calc-prov" style="border: 1px solid #fde047;" placeholder="0.00"></div>
                        <div style="width: 65%;"><label style="font-size: 0.8rem; font-weight: bold; color: #92400e; display: block;">¿Qué entregó?</label><input type="text" name="detalle_trueque" style="width: 100%; box-sizing: border-box; padding: 0.45rem; border: 1px solid #fde047; border-radius: 4px;" placeholder="Ej: Mercancía, devolución..."></div>
                    </div>

                    <div style="background: #e0e7ff; padding: 0.7rem; border-radius: 6px; border: 1px dashed #a5b4fc; margin-bottom: 0.5rem; display: flex; gap: 10px; align-items: flex-end;">
                        <div style="width: 35%;"><label style="font-size: 0.8rem; font-weight: bold; color: #3730a3; display: block;">💸 Zelle/Binance ($):</label><input type="number" step="0.01" name="monto_zelle" class="input-mixto calc-prov" style="border: 1px solid #818cf8;" placeholder="0.00"></div>
                        <div style="width: 65%;"><label style="font-size: 0.8rem; font-weight: bold; color: #3730a3; display: block;">Detalle:</label><input type="text" name="detalle_zelle" style="width: 100%; box-sizing: border-box; padding: 0.45rem; border: 1px solid #818cf8; border-radius: 4px;" placeholder="Ej: Zelle, Binance Pay..."></div>
                    </div>

                    <div style="margin-top: 0.5rem; padding-top: 0.8rem; border-top: 2px solid #bbf7d0;">
                        <div id="prov-caja-restante" style="display: flex; justify-content: space-between; align-items: center; background: #eff6ff; border: 1px solid #bfdbfe; padding: 0.6rem 1rem; border-radius: 6px; margin-bottom: 0.6rem;">
                            <span style="color: #1e40af; font-weight: bold; font-size: 0.95rem;">Falta para saldar:</span>
                            <div style="text-align: right;">
                                <span style="color: #1d4ed8; font-weight: bold; font-size: 1.15rem;">$<span id="prov-restante-usd">0.00</span></span><br>
                                <span style="color: #3b82f6; font-weight: bold; font-size: 0.9rem;"><span id="prov-restante-bs">0,00</span> Bs</span>
                            </div>
                        </div>
                        <div id="prov-caja-saldado" style="display: none; background: #f0fdf4; border: 1px solid #bbf7d0; padding: 0.7rem; border-radius: 6px; margin-bottom: 0.6rem; color: #166534; font-weight: bold; text-align: center;">✅ ¡Monto exacto! Deuda saldada.</div>
                        <div id="prov-aviso-sobregiro" style="display: none; background: #fef2f2; border: 1px solid #fecaca; padding: 0.7rem; border-radius: 6px; margin-bottom: 0.6rem; color: #dc2626; font-weight: bold; text-align: center;">⚠️ Sobregiro de $<span id="prov-monto-sobregiro">0.00</span></div>
                        <div style="text-align: center;"><strong style="color: #15803d; font-size: 1.1rem;">Total Abonando: $<span id="prov-total-vivo">0.00</span></strong></div>
                    </div>
                </div>

                <div id="prov-contenedor-ref" style="margin-bottom: 1rem; display: none;">
                    <label style="font-size: 0.8rem; font-weight: bold; color: #334155;">Referencia de Pago Móvil / Transferencia</label>
                    <input type="text" name="referencia_mixta" id="prov_ref_global" placeholder="Ej: 123456" style="width:100%; box-sizing: border-box; padding: 0.5rem; border: 1px solid var(--borde); border-radius: 4px;">
                </div>

                <button type="submit" id="btn-confirmar-prov" class="btn-login" style="width: 100%; background: #10b981; font-size: 1rem; padding: 0.7rem; margin: 0;">Procesar Pago</button>
            </form>
        </div>
    </div>

    <div id="modal-eliminar-prov" class="modal">
        <div class="modal-caja">
            <h3 style="margin-bottom: 0.5rem; color: #ef4444;">⚠️ Eliminar Proveedor</h3>
            <p style="margin-bottom: 1.5rem; color: #64748b; font-size: 0.9rem;">
                ¿Estás seguro de que deseas eliminar a <strong id="eliminar-empresa" style="color: #1e3a8a;"></strong>? Esta acción es definitiva.
            </p>
            <form method="POST">
                <input type="hidden" name="proveedor_id_eliminar" id="eliminar-prov-id">
                <div style="display: flex; gap: 1rem;">
                    <button type="submit" name="eliminar_proveedor" class="btn-login" style="width: 100%; background: #ef4444; margin:0;">Sí, Eliminar</button>
                    <button type="button" onclick="cerrarModal('modal-eliminar-prov')" class="btn-login" style="width: 100%; background: #94a3b8; margin:0;">Cancelar</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        const TASA_DOL_OFICIAL = <?php echo floatval($tasa); ?>;
        const TASA_EUR_OFICIAL = <?php echo floatval($tasa_euro); ?>;

        function cerrarModal(id) { document.getElementById(id).style.display = 'none'; }
        
        function abrirModalEditarProv(id, empresa, vendedor, telefono) {
            document.getElementById('edit-prov-id').value = id;
            document.getElementById('edit-empresa').value = empresa;
            document.getElementById('edit-vendedor').value = vendedor;
            document.getElementById('edit-telefono').value = telefono;
            document.getElementById('modal-editar-prov').style.display = 'flex';
        }

        function abrirModalFactura(id, nombre) {
            document.getElementById('input-prov-id').value = id;
            document.getElementById('nom-prov').innerText = nombre;
            document.getElementById('modal-factura').style.display = 'flex';
        }

        function abrirModalEditarFac(id, num, monto, fe, fv) {
            document.getElementById('edit-fac-id').value = id;
            document.getElementById('edit-fac-num').value = num;
            document.getElementById('edit-fac-monto').value = monto;
            document.getElementById('edit-fac-fe').value = fe;
            document.getElementById('edit-fac-fv').value = fv;
            document.getElementById('modal-editar-factura').style.display = 'flex';
        }

        function abrirModalEliminarProv(id, empresa, deuda) {
            if (parseFloat(deuda) > 0) {
                alert('🛡️ Acción denegada: Este proveedor tiene una deuda pendiente de $' + parseFloat(deuda).toFixed(2) + ' USD.');
                return;
            }
            document.getElementById('eliminar-prov-id').value = id;
            document.getElementById('eliminar-empresa').innerText = empresa;
            document.getElementById('modal-eliminar-prov').style.display = 'flex';
        }

        function abrirModalAbonoGlobal(id, nombre, deuda) {
            document.getElementById('input-prov-pago-id').value = id;
            document.getElementById('txt-prov-pago').innerText = nombre;
            document.getElementById('modal-prov-caja').dataset.deuda = deuda;
            document.querySelectorAll('.calc-prov').forEach(i => i.value = '');
            document.querySelector('input[name="detalle_trueque"]').value = '';
            document.querySelector('input[name="detalle_zelle"]').value = '';
            document.getElementById('prov_ref_global').value = '';
            document.querySelector('input[name="selector_tasa"][value="dolar"]').checked = true;
            document.getElementById('prov_tasa_custom').value = TASA_DOL_OFICIAL.toFixed(2);
            const btn = document.getElementById('btn-confirmar-prov');
            if (btn) { btn.disabled = false; btn.innerText = 'Procesar Pago'; }
            document.getElementById('modal-abono-global').style.display = 'flex';
            calcularTotalAbonoProv();
        }

        function aplicarTasaProv(tipo) {
            document.getElementById('prov_tasa_custom').value = (tipo === 'euro' ? TASA_EUR_OFICIAL : TASA_DOL_OFICIAL).toFixed(2);
            calcularTotalAbonoProv();
        }

        document.querySelectorAll('.calc-prov').forEach(inp => inp.addEventListener('input', calcularTotalAbonoProv));

        function calcularTotalAbonoProv() {
            const leer = (n) => parseFloat(document.querySelector(`#modal-abono-global input[name="${n}"]`)?.value) || 0;
            const tasaUso = parseFloat(document.getElementById('prov_tasa_custom').value) || TASA_DOL_OFICIAL;
            const deuda = parseFloat(document.getElementById('modal-prov-caja').dataset.deuda) || 0;

            const totalBs = leer('monto_efectivo_bs') + leer('monto_pago_movil') + leer('monto_transferencia_bs') + leer('monto_punto') + leer('monto_biopago');
            const totalUsd = leer('monto_efectivo_usd') + leer('monto_trueque') + leer('monto_zelle') + (tasaUso > 0 ? totalBs / tasaUso : 0);
            const restante = deuda - totalUsd;

            document.getElementById('txt-deuda-global').innerText = deuda.toFixed(2);
            document.getElementById('txt-deuda-bs').innerText = (deuda * tasaUso).toLocaleString('es-VE', {minimumFractionDigits: 2, maximumFractionDigits: 2});
            document.getElementById('prov-total-vivo').innerText = totalUsd.toFixed(2);

            const usaRef = (leer('monto_pago_movil') > 0 || leer('monto_transferencia_bs') > 0);
            document.getElementById('prov-contenedor-ref').style.display = usaRef ? 'block' : 'none';

            const btn = document.getElementById('btn-confirmar-prov');
            if (restante < -0.01) {
                document.getElementById('prov-caja-restante').style.display = 'none';
                document.getElementById('prov-caja-saldado').style.display = 'none';
                document.getElementById('prov-aviso-sobregiro').style.display = 'block';
                document.getElementById('prov-monto-sobregiro').innerText = Math.abs(restante).toFixed(2);
                btn.style.opacity = '0.4'; btn.style.pointerEvents = 'none';
            } else if (restante > 0.01) {
                document.getElementById('prov-caja-restante').style.display = 'flex';
                document.getElementById('prov-caja-saldado').style.display = 'none';
                document.getElementById('prov-aviso-sobregiro').style.display = 'none';
                document.getElementById('prov-restante-usd').innerText = restante.toFixed(2);
                document.getElementById('prov-restante-bs').innerText = (restante * tasaUso).toLocaleString('es-VE', {minimumFractionDigits: 2, maximumFractionDigits: 2});
                btn.style.opacity = '1'; btn.style.pointerEvents = 'auto';
            } else {
                document.getElementById('prov-caja-restante').style.display = 'none';
                document.getElementById('prov-caja-saldado').style.display = 'block';
                document.getElementById('prov-aviso-sobregiro').style.display = 'none';
                btn.style.opacity = '1'; btn.style.pointerEvents = 'auto';
            }
        }

        function validarEnvioAbonoProv() {
            const total = parseFloat(document.getElementById('prov-total-vivo').innerText) || 0;
            if (total <= 0) {
                alert('⚠️ Ingresa al menos un monto mayor a 0 para procesar el pago.');
                return false;
            }
            const btn = document.getElementById('btn-confirmar-prov');
            if (btn) { btn.disabled = true; btn.innerText = 'Procesando...'; }
            return true;
        }
    </script>
</body>
</html>