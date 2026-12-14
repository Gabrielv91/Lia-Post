<?php
session_start();
if (!isset($_SESSION['usuario_id']) || !in_array($_SESSION['usuario_rol'], ['admin', 'almacenista', 'superadmin']) || !isset($_SESSION['id_negocio'])) {
    header("Location: index.php");
    exit;
}

require_once 'conexion.php';
$id_negocio = intval($_SESSION['id_negocio']);
$factura_id = intval($_GET['id'] ?? 0);

if ($factura_id <= 0) {
    die("Factura no especificada.");
}

// Datos del negocio
$nombre_negocio = 'Lia POS';
$q_neg = $conexion->query("SELECT nombre FROM negocios WHERE id = $id_negocio LIMIT 1");
if ($q_neg && $q_neg->num_rows > 0) {
    $fn = $q_neg->fetch_assoc();
    if (!empty($fn['nombre'])) $nombre_negocio = $fn['nombre'];
}

// Datos de la factura y proveedor
$stmt_f = $conexion->prepare("
    SELECT fp.*, pr.empresa as proveedor_empresa, pr.vendedor as proveedor_vendedor, pr.telefono as proveedor_telefono
    FROM facturas_proveedores fp
    JOIN proveedores pr ON fp.proveedor_id = pr.id
    WHERE fp.id = ? AND fp.id_negocio = ?
    LIMIT 1
");
$stmt_f->bind_param("ii", $factura_id, $id_negocio);
$stmt_f->execute();
$res_f = $stmt_f->get_result();
if (!$res_f || $res_f->num_rows === 0) {
    die("Factura no encontrada o sin permisos.");
}
$fac = $res_f->fetch_assoc();
$stmt_f->close();

// Detalle de artículos cargados en esta factura
$items = [];
$stmt_d = $conexion->prepare("
    SELECT dc.*, p.codigo_barras, p.nombre as prod_nombre, p.tipo_unidad
    FROM detalle_compras dc
    JOIN productos p ON dc.producto_id = p.id
    WHERE dc.factura_id = ? AND dc.id_negocio = ?
    ORDER BY dc.id ASC
");
$stmt_d->bind_param("ii", $factura_id, $id_negocio);
$stmt_d->execute();
$res_d = $stmt_d->get_result();
while ($r = $res_d->fetch_assoc()) $items[] = $r;
$stmt_d->close();

$tasa_fac   = (isset($fac['tasa_factura']) && floatval($fac['tasa_factura']) > 0) ? floatval($fac['tasa_factura']) : 1;
$es_bs      = (strtolower($fac['moneda_factura'] ?? 'usd') === 'bs');
$moneda_fac = $es_bs ? 'BS' : 'USD';
$total_usd  = floatval($fac['total_usd']);
$total_bs   = $total_usd * $tasa_fac;
$deuda_usd  = floatval($fac['deuda_usd']);
$deuda_bs   = $deuda_usd * $tasa_fac;
$es_pagada  = $deuda_usd <= 0.001;
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Comprobante Compra #<?php echo htmlspecialchars($fac['num_factura']); ?></title>
    <style>
        @page { size: letter portrait; margin: 12mm; }
        body { font-family: Arial, Helvetica, sans-serif; color: #0f172a; background: #e2e8f0; margin: 0; padding: 20px; }
        .hoja { background: white; max-width: 820px; margin: 0 auto; padding: 28px 32px; border-radius: 8px; box-shadow: 0 6px 20px rgba(0,0,0,0.12); }
        .barra-acciones { max-width: 820px; margin: 0 auto 14px auto; display: flex; justify-content: space-between; gap: 10px; }
        .btn { padding: 10px 18px; border: none; border-radius: 6px; font-weight: bold; cursor: pointer; font-size: 14px; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; }
        .btn-print { background: #1e3a8a; color: white; }
        .btn-back { background: #64748b; color: white; }

        .cabecera { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid #1e3a8a; padding-bottom: 12px; margin-bottom: 16px; }
        .cabecera h1 { margin: 0; font-size: 20px; color: #1e3a8a; text-transform: uppercase; }
        .cabecera p { margin: 3px 0 0 0; font-size: 12px; color: #475569; }
        .sello { border: 2px solid #059669; color: #059669; padding: 6px 12px; border-radius: 6px; font-weight: bold; font-size: 12px; text-align: center; text-transform: uppercase; }

        .meta-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 6px; padding: 12px; margin-bottom: 16px; font-size: 12px; }
        .meta-grid div strong { display: block; color: #475569; font-size: 10.5px; text-transform: uppercase; margin-bottom: 2px; }

        table { width: 100%; border-collapse: collapse; margin-bottom: 18px; font-size: 11.5px; }
        th { background: #1e3a8a; color: white; padding: 7px 6px; text-align: left; font-size: 10.5px; text-transform: uppercase; }
        td { border-bottom: 1px solid #cbd5e1; padding: 6px; vertical-align: top; }
        td.num, th.num { text-align: right; white-space: nowrap; }

        .resumen-box { display: flex; justify-content: flex-end; margin-bottom: 28px; }
        .resumen-inner { width: 320px; border: 1px solid #94a3b8; border-radius: 6px; padding: 10px 14px; font-size: 12.5px; }
        .res-fila { display: flex; justify-content: space-between; padding: 4px 0; }
        .res-fila.total { border-top: 1px dashed #64748b; margin-top: 6px; padding-top: 8px; font-weight: bold; font-size: 14px; color: #065f46; }

        .firmas { display: flex; justify-content: space-around; margin-top: 40px; text-align: center; font-size: 11.5px; }
        .firmas div { width: 38%; border-top: 1px solid #334155; padding-top: 5px; }

        @media print {
            body { background: white; padding: 0; }
            .barra-acciones { display: none !important; }
            .hoja { box-shadow: none; padding: 0; max-width: 100%; border-radius: 0; }
            * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
        }
    </style>
</head>
<body>
    <div class="barra-acciones">
        <a href="compras.php" class="btn btn-back">⬅️ Volver a Compras</a>
        <button onclick="window.print()" class="btn btn-print">🖨️ Imprimir / Guardar PDF</button>
    </div>

    <div class="hoja">
        <div class="cabecera">
            <div>
                <h1><?php echo htmlspecialchars($nombre_negocio); ?></h1>
                <p><strong>COMPROBANTE DE CARGA DE FACTURA DE COMPRA</strong></p>
                <p>Impreso el: <?php echo date('d/m/Y h:i A'); ?> | Registro interno #<?php echo str_pad($factura_id, 5, '0', STR_PAD_LEFT); ?></p>
            </div>
            <div class="sello">
                ✅ CARGADA EN SISTEMA<br>
                <span style="font-size: 10px; font-weight: normal;"><?php echo $es_pagada ? 'PAGADA DE CONTADO' : 'CUENTA POR PAGAR'; ?></span>
            </div>
        </div>

        <div class="meta-grid">
            <div><strong>Proveedor</strong><?php echo htmlspecialchars($fac['proveedor_empresa']); ?></div>
            <div><strong>N° Factura Proveedor</strong>#<?php echo htmlspecialchars($fac['num_factura']); ?></div>
            <div><strong>Moneda / Tasa</strong><?php echo $moneda_fac; ?> <?php echo $es_bs ? '(' . number_format($tasa_fac, 2, ',', '.') . ' Bs)' : ''; ?></div>
            <div><strong>Fecha Emisión</strong><?php echo date('d/m/Y', strtotime($fac['fecha_emision'])); ?></div>
            <div><strong>Fecha Vencimiento</strong><?php echo date('d/m/Y', strtotime($fac['fecha_vencimiento'])); ?></div>
            <div><strong>Cargado Por</strong><?php echo htmlspecialchars($_SESSION['usuario_nombre'] ?? 'Admin'); ?></div>
        </div>

        <table>
            <thead>
                <tr>
                    <th>Código</th>
                    <th>Producto / Lote</th>
                    <th class="num">Cant.</th>
                    <th class="num">Costo Base (<?php echo $es_bs ? 'Bs' : '$'; ?>)</th>
                    <th class="num">IVA</th>
                    <th class="num">Costo Final (<?php echo $es_bs ? 'Bs' : '$'; ?>)</th>
                    <th class="num">Var.</th>
                    <th class="num">P. Venta ($)</th>
                    <th class="num">Subtotal (<?php echo $es_bs ? 'Bs' : '$'; ?>)</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($items)): foreach ($items as $it):
                    $var = floatval($it['variacion_pct']);
                    $var_txt = ($var > 0.05) ? '+' . number_format($var, 1) . '%' : (($var < -0.05) ? number_format($var, 1) . '%' : '0%');
                    $u = ($it['tipo_unidad'] == 'kg') ? 'Kg' : (($it['tipo_unidad'] == 'm') ? 'm' : 'Und');

                    $c_base_usd  = floatval($it['costo_base_usd']);
                    $c_final_usd = floatval($it['costo_unitario_usd']);
                    $sub_usd     = floatval($it['subtotal_usd']);

                    $c_base_bs  = $c_base_usd * $tasa_fac;
                    $c_final_bs = (floatval($it['costo_unitario_bs']) > 0) ? floatval($it['costo_unitario_bs']) : ($c_final_usd * $tasa_fac);
                    $sub_bs     = $sub_usd * $tasa_fac;
                ?>
                    <tr>
                        <td style="font-family: monospace;"><?php echo htmlspecialchars($it['codigo_barras']); ?></td>
                        <td>
                            <strong><?php echo htmlspecialchars($it['prod_nombre']); ?></strong>
                            <?php if (!empty($it['lote_fabrica']) || !empty($it['fecha_vencimiento'])): ?>
                                <br><small style="color:#475569;">
                                    <?php if (!empty($it['lote_fabrica'])) echo 'Lote: ' . htmlspecialchars($it['lote_fabrica']) . ' '; ?>
                                    <?php if (!empty($it['fecha_vencimiento'])) echo '| Vence: ' . date('d/m/Y', strtotime($it['fecha_vencimiento'])); ?>
                                </small>
                            <?php endif; ?>
                        </td>
                        <td class="num"><?php echo floatval($it['cantidad']) . ' ' . $u; ?></td>
                        <td class="num">
                            <?php echo $es_bs ? number_format($c_base_bs, 2, ',', '.') . ' Bs' : '$' . number_format($c_base_usd, 2); ?>
                        </td>
                        <td class="num"><?php echo intval($it['es_exento']) ? 'Exento' : number_format(floatval($it['iva_pct']), 0) . '%'; ?></td>
                        <td class="num">
                            <strong><?php echo $es_bs ? number_format($c_final_bs, 2, ',', '.') . ' Bs' : '$' . number_format($c_final_usd, 2); ?></strong>
                            <?php if ($es_bs): ?><br><small style="color:#64748b;">Ref: $<?php echo number_format($c_final_usd, 2); ?></small><?php endif; ?>
                        </td>
                        <td class="num"><?php echo $var_txt; ?></td>
                        <td class="num"><?php echo ($it['nuevo_precio_venta_usd'] > 0) ? '$' . number_format(floatval($it['nuevo_precio_venta_usd']), 2) : '-'; ?></td>
                        <td class="num">
                            <strong><?php echo $es_bs ? number_format($sub_bs, 2, ',', '.') . ' Bs' : '$' . number_format($sub_usd, 2); ?></strong>
                        </td>
                    </tr>
                <?php endforeach; else: ?>
                    <tr><td colspan="9" style="text-align: center; padding: 15px; color: #64748b;">Factura cargada manualmente sin desglose de artículos.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>

        <div class="resumen-box">
            <div class="resumen-inner">
                <div class="res-fila"><span>Artículos Cargados:</span><strong><?php echo count($items); ?></strong></div>
                <?php if ($es_bs): ?>
                    <div class="res-fila"><span>Total Factura (Bs):</span><strong><?php echo number_format($total_bs, 2, ',', '.'); ?> Bs</strong></div>
                    <div class="res-fila"><span>Referencia en USD:</span><strong>$<?php echo number_format($total_usd, 2); ?></strong></div>
                    <div class="res-fila total">
                        <span>Saldo Pendiente:</span>
                        <span><?php echo number_format($deuda_bs, 2, ',', '.'); ?> Bs</span>
                    </div>
                <?php else: ?>
                    <div class="res-fila"><span>Total Factura (USD):</span><strong>$<?php echo number_format($total_usd, 2); ?></strong></div>
                    <div class="res-fila total">
                        <span>Saldo Pendiente:</span>
                        <span>$<?php echo number_format($deuda_usd, 2); ?></span>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="firmas">
            <div>Cargado por (Almacén / Compras)</div>
            <div>Verificado por (Administración)</div>
        </div>
    </div>
</body>
</html>