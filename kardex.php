<?php
session_start();
if (!isset($_SESSION['usuario_id']) || !in_array($_SESSION['usuario_rol'], ['admin', 'almacenista', 'superadmin']) || !isset($_SESSION['id_negocio'])) {
    header("Location: index.php");
    exit;
}

require_once 'conexion.php';
$id_negocio = intval($_SESSION['id_negocio']);

// Datos del negocio
$nombre_negocio = 'Lia POS';
$q_neg = $conexion->query("SELECT nombre FROM negocios WHERE id = $id_negocio LIMIT 1");
if ($q_neg && $q_neg->num_rows > 0) {
    $fn = $q_neg->fetch_assoc();
    if (!empty($fn['nombre'])) $nombre_negocio = $fn['nombre'];
}

// Lista de productos para el buscador
$productos_ac = [];
$q_pd = $conexion->query("SELECT id, codigo_barras, nombre, stock, tipo_unidad, precio_costo, precio_usd, fecha_vencimiento FROM productos WHERE id_negocio = $id_negocio AND nombre NOT LIKE 'COMBO:%' ORDER BY nombre ASC");
if ($q_pd) {
    while ($p = $q_pd->fetch_assoc()) {
        $productos_ac[] = [
            'id'     => intval($p['id']),
            'codigo' => $p['codigo_barras'],
            'nombre' => $p['nombre'],
            'stock'  => floatval($p['stock']),
            'unidad' => $p['tipo_unidad']
        ];
    }
}

$producto_id = intval($_GET['producto_id'] ?? 0);
$fecha_desde = $_GET['desde'] ?? date('Y-m-01');
$fecha_hasta = $_GET['hasta'] ?? date('Y-m-d');

$producto_sel = null;
$kardex = [];
$total_entradas = 0;
$total_ventas = 0;
$total_mermas = 0;

if ($producto_id > 0) {
    $stmt_p = $conexion->prepare("SELECT * FROM productos WHERE id = ? AND id_negocio = ? LIMIT 1");
    $stmt_p->bind_param("ii", $producto_id, $id_negocio);
    $stmt_p->execute();
    $res_p = $stmt_p->get_result();
    if ($res_p && $res_p->num_rows > 0) {
        $producto_sel = $res_p->fetch_assoc();
    }
    $stmt_p->close();

    if ($producto_sel) {
        $dt_ini = $conexion->real_escape_string($fecha_desde . ' 00:00:00');
        $dt_fin = $conexion->real_escape_string($fecha_hasta . ' 23:59:59');

        // 1. Movimientos de inventario (Compras, Entradas, Ajustes y Mermas)
        $q_mov = $conexion->query("
            SELECT m.*, u.nombre as usuario_nombre
            FROM movimientos_inventario m
            LEFT JOIN usuarios u ON m.usuario_id = u.id
            WHERE m.id_negocio = $id_negocio AND m.producto_id = $producto_id
              AND m.fecha >= '$dt_ini' AND m.fecha <= '$dt_fin'
            ORDER BY m.fecha DESC
        ");
        if ($q_mov) {
            while ($m = $q_mov->fetch_assoc()) {
                $tipo = $m['tipo_movimiento'];
                $cant = floatval($m['cantidad']);
                $es_entrada = ($tipo === 'entrada' || $tipo === 'ajuste_entrada');

                if ($es_entrada) $total_entradas += $cant;
                else $total_mermas += $cant;

                $etiqueta = 'Entrada';
                $clase = 'badge-in';
                if ($tipo === 'entrada') { $etiqueta = !empty($m['num_factura']) ? 'Compra' : 'Entrada'; $clase = 'badge-in'; }
                elseif ($tipo === 'ajuste_entrada') { $etiqueta = 'Ajuste (+)'; $clase = 'badge-in'; }
                elseif ($tipo === 'ajuste_salida' || $tipo === 'salida') { $etiqueta = 'Merma / Ajuste (-)'; $clase = 'badge-out'; }

                $ref = !empty($m['num_factura']) ? 'Fac #' . $m['num_factura'] : ($m['motivo'] ?: 'Manual');
                $kardex[] = [
                    'fecha'       => $m['fecha'],
                    'tipo_label'  => $etiqueta,
                    'clase'       => $clase,
                    'referencia'  => $ref,
                    'ticket_id'   => 0,
                    'cliente'     => '',
                    'lote'        => $m['lote_fabrica'] ?? '',
                    'vencimiento' => $m['fecha_vencimiento'] ?? '',
                    'entrada'     => $es_entrada ? $cant : 0,
                    'salida'      => $es_entrada ? 0 : $cant,
                    'costo_usd'   => isset($m['costo_usd']) && floatval($m['costo_usd']) > 0 ? floatval($m['costo_usd']) : null,
                    'stock_ant'   => $m['stock_anterior'],
                    'stock_nvo'   => $m['stock_nuevo'],
                    'detalle'     => $m['observacion'] ?: ($m['motivo'] ?: '-'),
                    'usuario'     => $m['usuario_nombre'] ?: 'Sistema'
                ];
            }
        }

        // 2. Salidas por Ventas (con nombre del cliente)
        $q_ven = $conexion->query("
            SELECT dv.cantidad, dv.precio_unitario, dv.subtotal, v.id as ticket_id, v.fecha,
                   u.nombre as usuario_nombre, c.nombre as cliente_nombre, c.cedula as cliente_cedula
            FROM detalle_ventas dv
            JOIN ventas v ON dv.venta_id = v.id AND v.id_negocio = $id_negocio
            LEFT JOIN usuarios u ON v.usuario_id = u.id
            LEFT JOIN clientes c ON v.cliente_id = c.id AND c.id_negocio = $id_negocio
            WHERE dv.id_negocio = $id_negocio AND dv.producto_id = $producto_id
              AND v.fecha >= '$dt_ini' AND v.fecha <= '$dt_fin'
            ORDER BY v.fecha DESC
        ");
        if ($q_ven) {
            while ($v = $q_ven->fetch_assoc()) {
                $cant_v = floatval($v['cantidad']);
                $total_ventas += $cant_v;
                $nom_cli = !empty($v['cliente_nombre'])
                    ? trim($v['cliente_nombre']) . (!empty($v['cliente_cedula']) ? ' (' . $v['cliente_cedula'] . ')' : '')
                    : 'Cliente Contado / General';

                $kardex[] = [
                    'fecha'       => $v['fecha'],
                    'tipo_label'  => 'Venta',
                    'clase'       => 'badge-venta',
                    'referencia'  => 'Ticket #' . str_pad($v['ticket_id'], 5, '0', STR_PAD_LEFT),
                    'ticket_id'   => intval($v['ticket_id']),
                    'cliente'     => $nom_cli,
                    'lote'        => '',
                    'vencimiento' => '',
                    'entrada'     => 0,
                    'salida'      => $cant_v,
                    'costo_usd'   => floatval($v['precio_unitario']),
                    'stock_ant'   => null,
                    'stock_nvo'   => null,
                    'detalle'     => 'Venta facturada ($' . number_format(floatval($v['subtotal']), 2) . ')',
                    'usuario'     => $v['usuario_nombre'] ?: 'Cajero'
                ];
            }
        }

        // Ordenar cronológicamente (más reciente primero)
        usort($kardex, function($a, $b) {
            return strtotime($b['fecha']) - strtotime($a['fecha']);
        });
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kardex de Productos - <?php echo htmlspecialchars($nombre_negocio); ?></title>
    <link rel="stylesheet" href="css/style.css?v=<?php echo time(); ?>">
    <style>
        .wrap-kardex { max-width: 1380px; margin: 1.3rem auto; padding: 0 1.2rem; box-sizing: border-box; }
        .card { background: white; border-radius: 10px; box-shadow: 0 4px 10px rgba(0,0,0,0.05); padding: 1.2rem 1.4rem; margin-bottom: 1.2rem; }
        .grid-filtros { display: grid; grid-template-columns: 2.5fr 1fr 1fr auto auto; gap: 0.8rem; align-items: end; }
        .lbl { font-size: 0.78rem; font-weight: bold; color: #475569; text-transform: uppercase; display: block; margin-bottom: 0.3rem; }
        .inp { width: 100%; box-sizing: border-box; padding: 0.6rem 0.75rem; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.92rem; }
        .ac-wrap { position: relative; }
        .ac-lista { display: none; position: absolute; top: 100%; left: 0; right: 0; background: white; border: 1px solid #cbd5e1; border-top: none; border-radius: 0 0 6px 6px; max-height: 240px; overflow-y: auto; z-index: 1200; box-shadow: 0 8px 16px rgba(0,0,0,0.12); }
        .ac-item { padding: 0.6rem 0.8rem; cursor: pointer; border-bottom: 1px solid #f1f5f9; display: flex; justify-content: space-between; font-size: 0.88rem; }
        .ac-item:hover { background: #eff6ff; color: #1e3a8a; }
        .resumen-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 1rem; margin-bottom: 1.2rem; }
        .kpi { background: white; border-radius: 8px; padding: 1rem 1.2rem; box-shadow: 0 4px 6px rgba(0,0,0,0.04); border-left: 5px solid #3b82f6; }
        .kpi small { color: #64748b; font-weight: bold; text-transform: uppercase; font-size: 0.75rem; display: block; }
        .kpi strong { font-size: 1.45rem; color: #0f172a; }
        .tabla-k { width: 100%; border-collapse: collapse; }
        .tabla-k th { background: #1e3a8a; color: white; padding: 0.7rem; font-size: 0.78rem; text-transform: uppercase; text-align: left; }
        .tabla-k td { padding: 0.65rem 0.7rem; border-bottom: 1px solid #e2e8f0; font-size: 0.88rem; vertical-align: middle; }
        .badge-k { padding: 3px 8px; border-radius: 12px; font-size: 0.76rem; font-weight: bold; display: inline-block; }
        .badge-in { background: #d1fae5; color: #065f46; }
        .badge-venta { background: #dbeafe; color: #1e40af; }
        .badge-out { background: #fee2e2; color: #991b1b; }
        .link-ticket { color: #1d4ed8; text-decoration: none; font-weight: bold; }
        .link-ticket:hover { text-decoration: underline; }
        .solo-print { display: none; }

        @media (max-width: 900px) { .grid-filtros { grid-template-columns: 1fr 1fr; } }
        @media print {
            body { background: white !important; }
            .top-bar, .ocultar-print { display: none !important; }
            .solo-print { display: block !important; margin-bottom: 12px; border-bottom: 2px solid #000; padding-bottom: 8px; }
            .card { box-shadow: none !important; padding: 0 !important; }
            .tabla-k th, .tabla-k td { border: 1px solid #94a3b8 !important; font-size: 11px !important; padding: 5px !important; }
            * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
        }
    </style>
</head>
<body style="background-color: #f1f5f9;">
    <header class="top-bar">
        <div style="display: flex; align-items: center; gap: 1rem;">
            <a href="productos.php" style="text-decoration: none; font-size: 1.5rem;" title="Volver a Inventario">⬅️</a>
            <h2>📊 Kardex Histórico por Producto</h2>
        </div>
        <div style="display: flex; gap: 0.6rem;">
            <a href="compras.php" class="btn-login" style="width: auto; margin: 0; padding: 0.5rem 1rem; background: #10b981; text-decoration: none;">🧾 Factura de Compras</a>
        </div>
    </header>

    <main class="wrap-kardex">
        <!-- FILTROS -->
        <form method="GET" action="kardex.php" class="card ocultar-print" style="border-top: 4px solid #0284c7;">
            <div class="grid-filtros">
                <div class="ac-wrap">
                    <label class="lbl">🔍 Buscar Producto (Código o Nombre)</label>
                    <input type="text" id="inp-buscar-k" autocomplete="off" class="inp" placeholder="Escribe código o nombre y selecciona..."
                           value="<?php echo $producto_sel ? htmlspecialchars($producto_sel['codigo_barras'] . ' - ' . $producto_sel['nombre']) : ''; ?>"
                           oninput="filtrarKardexProd()" onfocus="filtrarKardexProd()">
                    <div id="lista-k-prod" class="ac-lista"></div>
                    <input type="hidden" name="producto_id" id="hid-prod-k" value="<?php echo $producto_id; ?>">
                </div>
                <div>
                    <label class="lbl">Desde</label>
                    <input type="date" name="desde" value="<?php echo htmlspecialchars($fecha_desde); ?>" class="inp">
                </div>
                <div>
                    <label class="lbl">Hasta</label>
                    <input type="date" name="hasta" value="<?php echo htmlspecialchars($fecha_hasta); ?>" class="inp">
                </div>
                <button type="submit" class="btn-login" style="margin: 0; padding: 0.65rem 1.3rem; background: #0284c7; width: auto;">Consultar</button>
                <?php if ($producto_sel): ?>
                    <button type="button" onclick="window.print()" class="btn-login" style="margin: 0; padding: 0.65rem 1.2rem; background: #475569; width: auto;">🖨️ PDF</button>
                <?php endif; ?>
            </div>
        </form>

        <?php if ($producto_sel):
            $u = ($producto_sel['tipo_unidad'] == 'kg') ? 'Kg' : (($producto_sel['tipo_unidad'] == 'm') ? 'm' : 'Und');
        ?>
            <div class="solo-print">
                <h2 style="margin: 0; color: #1e3a8a;">KARDEX DE PRODUCTO — <?php echo htmlspecialchars($nombre_negocio); ?></h2>
                <p style="margin: 4px 0 0 0; font-size: 12px;">
                    <strong>Producto:</strong> <?php echo htmlspecialchars($producto_sel['codigo_barras'] . ' - ' . $producto_sel['nombre']); ?> |
                    <strong>Período:</strong> <?php echo date('d/m/Y', strtotime($fecha_desde)) . ' al ' . date('d/m/Y', strtotime($fecha_hasta)); ?>
                </p>
            </div>

            <div class="resumen-grid">
                <div class="kpi" style="border-color: #1e3a8a;">
                    <small>Stock Actual</small>
                    <strong><?php echo floatval($producto_sel['stock']) . ' ' . $u; ?></strong>
                </div>
                <div class="kpi" style="border-color: #10b981;">
                    <small>Entradas (Período)</small>
                    <strong style="color: #059669;">+<?php echo floatval($total_entradas) . ' ' . $u; ?></strong>
                </div>
                <div class="kpi" style="border-color: #3b82f6;">
                    <small>Salidas por Ventas</small>
                    <strong style="color: #1d4ed8;">-<?php echo floatval($total_ventas) . ' ' . $u; ?></strong>
                </div>
                <div class="kpi" style="border-color: #ef4444;">
                    <small>Mermas / Ajustes (-)</small>
                    <strong style="color: #dc2626;">-<?php echo floatval($total_mermas) . ' ' . $u; ?></strong>
                </div>
                <div class="kpi" style="border-color: #f59e0b;">
                    <small>Costo / P. Venta ($)</small>
                    <strong style="font-size: 1.15rem;">$<?php echo number_format(floatval($producto_sel['precio_costo']), 2); ?> / $<?php echo number_format(floatval($producto_sel['precio_usd']), 2); ?></strong>
                </div>
            </div>

            <div class="card">
                <div style="overflow-x: auto;">
                    <table class="tabla-k">
                        <thead>
                            <tr>
                                <th>Fecha / Hora</th>
                                <th>Tipo</th>
                                <th>Referencia</th>
                                <th>Lote / Vence</th>
                                <th style="text-align: right;">Entrada</th>
                                <th style="text-align: right;">Salida</th>
                                <th style="text-align: right;">Costo / Precio</th>
                                <th>Detalle / Cliente</th>
                                <th>Usuario</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($kardex)): foreach ($kardex as $k): ?>
                                <tr>
                                    <td style="white-space: nowrap; font-size: 0.82rem; color: #475569;"><?php echo date('d/m/Y h:i A', strtotime($k['fecha'])); ?></td>
                                    <td><span class="badge-k <?php echo $k['clase']; ?>"><?php echo $k['tipo_label']; ?></span></td>
                                    <td style="font-weight: bold; color: #1e3a8a;">
                                        <?php if ($k['ticket_id'] > 0): ?>
                                            <a href="imprimir_ticket.php?id=<?php echo $k['ticket_id']; ?>" target="_blank" class="link-ticket" title="Abrir Ticket">🖨️ <?php echo htmlspecialchars($k['referencia']); ?></a>
                                        <?php else: ?>
                                            <?php echo htmlspecialchars($k['referencia']); ?>
                                        <?php endif; ?>
                                    </td>
                                    <td style="font-size: 0.82rem;">
                                        <?php echo !empty($k['lote']) ? 'Lote: <b>' . htmlspecialchars($k['lote']) . '</b>' : '-'; ?>
                                        <?php if (!empty($k['vencimiento'])) echo '<br><small style="color:#dc2626;">Vence: ' . date('d/m/Y', strtotime($k['vencimiento'])) . '</small>'; ?>
                                    </td>
                                    <td style="text-align: right; font-weight: bold; color: #059669;"><?php echo $k['entrada'] > 0 ? '+' . $k['entrada'] . ' ' . $u : '-'; ?></td>
                                    <td style="text-align: right; font-weight: bold; color: #dc2626;"><?php echo $k['salida'] > 0 ? '-' . $k['salida'] . ' ' . $u : '-'; ?></td>
                                    <td style="text-align: right; font-weight: bold;"><?php echo $k['costo_usd'] !== null ? '$' . number_format($k['costo_usd'], 2) : '-'; ?></td>
                                    <td style="font-size: 0.83rem; color: #475569;">
                                        <?php if (!empty($k['cliente'])): ?>
                                            <strong style="color: #0f172a;">👤 <?php echo htmlspecialchars($k['cliente']); ?></strong><br>
                                        <?php endif; ?>
                                        <?php echo htmlspecialchars($k['detalle']); ?>
                                        <?php if ($k['stock_ant'] !== null): ?>
                                            <br><small style="color:#64748b;">Stock: <?php echo floatval($k['stock_ant']); ?> &rarr; <?php echo floatval($k['stock_nvo']); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td style="font-size: 0.82rem;"><?php echo htmlspecialchars($k['usuario']); ?></td>
                                </tr>
                            <?php endforeach; else: ?>
                                <tr><td colspan="9" style="text-align: center; padding: 2rem; color: #64748b;">No hay movimientos registrados para este producto en el rango seleccionado.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php else: ?>
            <div class="card" style="text-align: center; padding: 3rem; color: #64748b;">
                <div style="font-size: 2.5rem; margin-bottom: 0.5rem;">📊</div>
                <strong>Selecciona un producto arriba</strong> para ver su historial completo de compras, ventas, clientes, lotes y mermas.
            </div>
        <?php endif; ?>
    </main>

    <script>
        const PRODUCTOS_K = <?php echo json_encode($productos_ac, JSON_UNESCAPED_UNICODE); ?>;

        function filtrarKardexProd() {
            const inp = document.getElementById('inp-buscar-k');
            const hid = document.getElementById('hid-prod-k');
            const lista = document.getElementById('lista-k-prod');
            const q = inp.value.toLowerCase().trim();

            const matches = PRODUCTOS_K.filter(p =>
                (p.codigo || '').toLowerCase().includes(q) ||
                (p.nombre || '').toLowerCase().includes(q)
            ).slice(0, 30);

            lista.innerHTML = '';
            if (matches.length === 0) {
                lista.innerHTML = '<div style="padding:0.7rem; text-align:center; color:#64748b; font-size:0.85rem;">No se encontraron productos</div>';
            } else {
                matches.forEach(p => {
                    const div = document.createElement('div');
                    div.className = 'ac-item';
                    div.innerHTML = `<span><strong>${p.nombre}</strong> <small style="color:#64748b;">(${p.codigo})</small></span><small style="color:#065f46; font-weight:bold;">Stock: ${p.stock}</small>`;
                    div.onmousedown = function(e) {
                        e.preventDefault();
                        hid.value = p.id;
                        inp.value = `${p.codigo} - ${p.nombre}`;
                        lista.style.display = 'none';
                    };
                    lista.appendChild(div);
                });
            }
            lista.style.display = 'block';
        }

        document.addEventListener('click', function(e) {
            if (!e.target.closest('.ac-wrap')) {
                const l = document.getElementById('lista-k-prod');
                if (l) l.style.display = 'none';
            }
        });
    </script>
</body>
</html>