<?php
session_start();

if (!isset($_SESSION['usuario_id']) || !in_array($_SESSION['usuario_rol'], ['admin', 'vendedor', 'superadmin']) || !isset($_SESSION['id_negocio'])) {
    header("Location: menu.php");
    exit;
}

require_once 'conexion.php';
$id_negocio = intval($_SESSION['id_negocio']);
$es_admin = ($_SESSION['usuario_rol'] == 'admin' || $_SESSION['usuario_rol'] == 'superadmin');

// ==========================================
// 1. AUTO-ACTUALIZACIÓN DE TABLAS
// ==========================================
$check_ingresos = $conexion->query("SHOW TABLES LIKE 'ingresos_caja'");
if ($check_ingresos && $check_ingresos->num_rows == 0) {
    $conexion->query("CREATE TABLE ingresos_caja (
        id INT AUTO_INCREMENT PRIMARY KEY,
        id_negocio INT NOT NULL DEFAULT 1,
        fecha DATETIME DEFAULT CURRENT_TIMESTAMP,
        usuario_id INT,
        descripcion VARCHAR(255),
        metodo_pago VARCHAR(50),
        monto DECIMAL(10,2)
    )");
}

$check_cat = $conexion->query("SHOW COLUMNS FROM gastos LIKE 'categoria'");
if ($check_cat && $check_cat->num_rows == 0) {
    $conexion->query("ALTER TABLE gastos ADD categoria VARCHAR(100) NOT NULL DEFAULT 'General' AFTER id_negocio");
}

$check_subcat = $conexion->query("SHOW COLUMNS FROM gastos LIKE 'subcategoria'");
if ($check_subcat && $check_subcat->num_rows == 0) {
    $conexion->query("ALTER TABLE gastos ADD subcategoria VARCHAR(100) NULL AFTER categoria");
}

$check_tasa_gasto = $conexion->query("SHOW COLUMNS FROM gastos LIKE 'tasa_aplicada'");
if ($check_tasa_gasto && $check_tasa_gasto->num_rows == 0) {
    $conexion->query("ALTER TABLE gastos ADD tasa_aplicada DECIMAL(10,2) NULL AFTER metodo_pago");
}

$check_rec_bs = $conexion->query("SHOW COLUMNS FROM ventas LIKE 'recibido_bs'");
if ($check_rec_bs && $check_rec_bs->num_rows == 0) {
    $conexion->query("ALTER TABLE ventas ADD recibido_bs DECIMAL(12,2) DEFAULT 0.00");
}

$check_tipos = $conexion->query("SHOW TABLES LIKE 'tipos_gastos'");
if ($check_tipos && $check_tipos->num_rows == 0) {
    $conexion->query("CREATE TABLE tipos_gastos (
        id INT AUTO_INCREMENT PRIMARY KEY,
        id_negocio INT NOT NULL,
        categoria VARCHAR(100) NOT NULL,
        nombre VARCHAR(100) NOT NULL,
        UNIQUE KEY uniq_neg_cat_nom (id_negocio, categoria, nombre)
    )");
    $conexion->query("INSERT IGNORE INTO tipos_gastos (id_negocio, categoria, nombre)
                      SELECT DISTINCT id_negocio, IFNULL(NULLIF(TRIM(categoria), ''), 'General'), TRIM(subcategoria)
                      FROM gastos WHERE subcategoria IS NOT NULL AND TRIM(subcategoria) != ''");
}

$chk_ap_tbl = $conexion->query("SHOW TABLES LIKE 'abonos_proveedores'");
if ($chk_ap_tbl && $chk_ap_tbl->num_rows > 0) {
    $chk_ap_u = $conexion->query("SHOW COLUMNS FROM abonos_proveedores LIKE 'usuario_id'");
    if ($chk_ap_u && $chk_ap_u->num_rows == 0) {
        $conexion->query("ALTER TABLE abonos_proveedores ADD usuario_id INT NULL AFTER id_negocio");
    }
}

// ==========================================
// 1.2 OBTENER NOMBRE Y TASA ACTUAL DEL NEGOCIO
// ==========================================
$tasa_actual = 1;
$nombre_negocio = 'Lia POS';
$q_tasa = $conexion->query("SELECT nombre, tasa_dia FROM negocios WHERE id = $id_negocio LIMIT 1");
if ($q_tasa && $q_tasa->num_rows > 0) {
    $fila_t = $q_tasa->fetch_assoc();
    if (!empty($fila_t['nombre'])) $nombre_negocio = $fila_t['nombre'];
    if (isset($fila_t['tasa_dia']) && floatval($fila_t['tasa_dia']) > 0) $tasa_actual = floatval($fila_t['tasa_dia']);
}
if ($tasa_actual <= 1) {
    $q_tasa_old = $conexion->query("SELECT tasa_dia FROM configuracion ORDER BY id DESC LIMIT 1");
    if ($q_tasa_old && $q_tasa_old->num_rows > 0) $tasa_actual = floatval($q_tasa_old->fetch_assoc()['tasa_dia']);
}

// ==========================================
// 1.5 ELIMINAR CONCEPTO DE LA LISTA (SOLO ADMIN)
// ==========================================
if (isset($_GET['eliminar_tipo_gasto'])) {
    if ($es_admin) {
        $id_tipo_del = intval($_GET['eliminar_tipo_gasto']);
        if ($id_tipo_del > 0) {
            $stmt_del_tipo = $conexion->prepare("DELETE FROM tipos_gastos WHERE id = ? AND id_negocio = ?");
            $stmt_del_tipo->bind_param("ii", $id_tipo_del, $id_negocio);
            $stmt_del_tipo->execute();
            $stmt_del_tipo->close();
        }
    }
    header("Location: " . $_SERVER['PHP_SELF'] . "?conceptos=1");
    exit;
}

// ==========================================
// 2. PROCESAR NUEVO GASTO (POST)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['nuevo_gasto'])) {
    $categoria = trim($_POST['categoria'] ?? 'General');
    if ($categoria === '__nueva__') $categoria = trim($_POST['categoria_nueva'] ?? 'General');
    if ($categoria === '') $categoria = 'General';

    $subcategoria = trim($_POST['subcategoria_select'] ?? '');
    if ($subcategoria === '__nuevo__' || $subcategoria === '') $subcategoria = trim($_POST['subcategoria_nueva'] ?? '');

    $nota = trim($_POST['descripcion'] ?? '');
    $metodo = trim($_POST['metodo_pago'] ?? 'efectivo_usd');
    $monto = floatval($_POST['monto'] ?? 0);
    $user_id = intval($_SESSION['usuario_id']);

    $m_lower = strtolower($metodo);
    $es_bs_post = (strpos($m_lower, 'bs') !== false || strpos($m_lower, 'movil') !== false || strpos($m_lower, 'biopago') !== false || strpos($m_lower, 'punto') !== false);
    $tasa_aplicada_gasto = $tasa_actual;
    if ($es_bs_post) {
        $tipo_tasa = $_POST['tipo_tasa'] ?? 'bcv';
        $tasa_manual = floatval($_POST['tasa_aplicada'] ?? 0);
        if ($tipo_tasa === 'manual' && $tasa_manual > 0) $tasa_aplicada_gasto = $tasa_manual;
    }

    $desc_final = ($nota !== '') ? $nota : ($subcategoria !== '' ? $subcategoria : $categoria);
    if ($subcategoria === '') $subcategoria = $desc_final;

    if ($monto > 0) {
        $stmt_cat = $conexion->prepare("INSERT IGNORE INTO tipos_gastos (id_negocio, categoria, nombre) VALUES (?, ?, ?)");
        $stmt_cat->bind_param("iss", $id_negocio, $categoria, $subcategoria);
        $stmt_cat->execute();
        $stmt_cat->close();

        $stmt = $conexion->prepare("INSERT INTO gastos (id_negocio, categoria, subcategoria, descripcion, monto, metodo_pago, tasa_aplicada, usuario_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("isssdsdi", $id_negocio, $categoria, $subcategoria, $desc_final, $monto, $metodo, $tasa_aplicada_gasto, $user_id);
        $stmt->execute();
        $stmt->close();
    }
    header("Location: " . $_SERVER['PHP_SELF'] . "?gasto=ok");
    exit;
}

// ==========================================
// 3. PROCESAR EDITAR GASTO (SOLO ADMIN)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['editar_gasto_local'])) {
    if ($es_admin) {
        $gasto_id = intval($_POST['gasto_id']);
        $categoria = trim($_POST['categoria'] ?? 'General');
        if ($categoria === '__nueva__') $categoria = trim($_POST['categoria_nueva'] ?? 'General');
        if ($categoria === '') $categoria = 'General';

        $subcategoria = trim($_POST['subcategoria_select'] ?? '');
        if ($subcategoria === '__nuevo__' || $subcategoria === '') $subcategoria = trim($_POST['subcategoria_nueva'] ?? '');

        $desc = trim($_POST['descripcion'] ?? '');
        $metodo = trim($_POST['metodo_pago'] ?? 'efectivo_usd');
        $monto = floatval($_POST['monto'] ?? 0);

        $m_lower = strtolower($metodo);
        $es_bs_post = (strpos($m_lower, 'bs') !== false || strpos($m_lower, 'movil') !== false || strpos($m_lower, 'biopago') !== false || strpos($m_lower, 'punto') !== false);
        $tasa_aplicada_gasto = $tasa_actual;
        if ($es_bs_post) {
            $tipo_tasa = $_POST['tipo_tasa'] ?? 'bcv';
            $tasa_manual = floatval($_POST['tasa_aplicada'] ?? 0);
            if ($tipo_tasa === 'manual' && $tasa_manual > 0) $tasa_aplicada_gasto = $tasa_manual;
        }

        if ($subcategoria === '') $subcategoria = $desc;
        if ($desc === '') $desc = $subcategoria;

        if ($gasto_id > 0 && $monto > 0) {
            $stmt_cat = $conexion->prepare("INSERT IGNORE INTO tipos_gastos (id_negocio, categoria, nombre) VALUES (?, ?, ?)");
            $stmt_cat->bind_param("iss", $id_negocio, $categoria, $subcategoria);
            $stmt_cat->execute();
            $stmt_cat->close();

            $stmt = $conexion->prepare("UPDATE gastos SET categoria = ?, subcategoria = ?, descripcion = ?, metodo_pago = ?, tasa_aplicada = ?, monto = ? WHERE id = ? AND id_negocio = ?");
            $stmt->bind_param("ssssddii", $categoria, $subcategoria, $desc, $metodo, $tasa_aplicada_gasto, $monto, $gasto_id, $id_negocio);
            $stmt->execute();
            $stmt->close();
        }
    }
    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}

// ==========================================
// 4. ELIMINAR GASTO / FONDO / ABONO
// ==========================================
if (isset($_GET['eliminar_gasto'])) {
    if ($es_admin) {
        $id_del = intval($_GET['eliminar_gasto']);
        $conexion->query("DELETE FROM gastos WHERE id = $id_del AND id_negocio = $id_negocio");
    }
    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['nuevo_ingreso'])) {
    $desc = $conexion->real_escape_string($_POST['descripcion']);
    $metodo = $conexion->real_escape_string($_POST['metodo_pago']);
    $monto = floatval($_POST['monto']);
    $user_id = intval($_SESSION['usuario_id']);
    $conexion->query("INSERT INTO ingresos_caja (id_negocio, usuario_id, descripcion, metodo_pago, monto) VALUES ($id_negocio, $user_id, '$desc', '$metodo', $monto)");
    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}

if (isset($_GET['eliminar_ingreso'])) {
    if ($es_admin) {
        $id_del = intval($_GET['eliminar_ingreso']);
        $conexion->query("DELETE FROM ingresos_caja WHERE id = $id_del AND id_negocio = $id_negocio");
    }
    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}

if (isset($_GET['eliminar_abono'])) {
    if ($es_admin) {
        $ids_abonos = $conexion->real_escape_string($_GET['eliminar_abono']);
        foreach (explode(',', $ids_abonos) as $id_abono) {
            $id_abono = intval($id_abono);
            if ($id_abono > 0) {
                $q_viejo = $conexion->query("SELECT venta_id, monto_usd FROM historico_abonos WHERE id = $id_abono AND id_negocio = $id_negocio");
                if ($q_viejo && $q_viejo->num_rows > 0) {
                    $viejo = $q_viejo->fetch_assoc();
                    $venta_id = intval($viejo['venta_id']);
                    $monto_viejo = floatval($viejo['monto_usd']);
                    $conexion->query("UPDATE ventas SET deuda_usd = deuda_usd + $monto_viejo WHERE id = $venta_id AND id_negocio = $id_negocio");
                    $conexion->query("DELETE FROM historico_abonos WHERE id = $id_abono AND id_negocio = $id_negocio");
                }
            }
        }
    }
    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}

$check = $conexion->query("SHOW COLUMNS FROM historico_abonos LIKE 'tasa_pago'");
if ($check && $check->num_rows == 0) {
    $conexion->query("ALTER TABLE historico_abonos ADD tasa_pago DECIMAL(10,2) NULL");
    $conexion->query("UPDATE historico_abonos ha JOIN ventas v ON ha.venta_id = v.id SET ha.tasa_pago = v.tasa_aplicada");
}

// ==========================================
// CATÁLOGO DE CATEGORÍAS Y CONCEPTOS
// ==========================================
$categorias_guardadas = ['Materia Prima', 'Servicios', 'Personal / Nómina', 'Mantenimiento', 'Transporte / Flete', 'Otros'];
$mapa_conceptos = [];
$lista_tipos_gastos = [];

$q_tipos = $conexion->query("SELECT id, categoria, nombre FROM tipos_gastos WHERE id_negocio = $id_negocio ORDER BY categoria ASC, nombre ASC");
if ($q_tipos) {
    while ($rt = $q_tipos->fetch_assoc()) {
        $c = trim($rt['categoria']);
        $n = trim($rt['nombre']);
        if ($c !== '' && !in_array($c, $categorias_guardadas)) $categorias_guardadas[] = $c;
        if ($c !== '' && $n !== '') {
            if (!isset($mapa_conceptos[$c])) $mapa_conceptos[$c] = [];
            if (!in_array($n, $mapa_conceptos[$c])) $mapa_conceptos[$c][] = $n;
            $lista_tipos_gastos[] = $rt;
        }
    }
}

$res_hoy = $conexion->query("SELECT SUM(total_bs) as bs FROM ventas WHERE DATE(fecha) = CURDATE() AND id_negocio = $id_negocio")->fetch_assoc();
$ventas_bs_hoy = $res_hoy['bs'] ?? 0;
$ventas_usd_hoy = ($tasa_actual > 0) ? ($ventas_bs_hoy / $tasa_actual) : 0;

function obtenerMejorVendedor($conexion, $condicion, $id_negocio) {
    $res = $conexion->query("SELECT u.nombre, SUM(v.total_usd) as total FROM ventas v JOIN usuarios u ON v.usuario_id = u.id WHERE $condicion AND v.id_negocio = $id_negocio GROUP BY v.usuario_id ORDER BY total DESC LIMIT 1");
    return $res ? $res->fetch_assoc() : null;
}

$mejor_dia = obtenerMejorVendedor($conexion, "DATE(v.fecha) = CURDATE()", $id_negocio);
$mejor_mes = obtenerMejorVendedor($conexion, "MONTH(v.fecha) = MONTH(CURDATE()) AND YEAR(v.fecha) = YEAR(CURDATE())", $id_negocio);

$res_grafica = $conexion->query("SELECT MONTH(fecha) as mes_num, SUM(total_usd) as total FROM ventas WHERE YEAR(fecha) = YEAR(CURDATE()) AND id_negocio = $id_negocio GROUP BY MONTH(fecha) ORDER BY MONTH(fecha)");
$meses_nombres = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
$datos_ventas = array_fill(0, 12, 0);
if ($res_grafica) {
    while ($fila = $res_grafica->fetch_assoc()) $datos_ventas[$fila['mes_num'] - 1] = floatval($fila['total']);
}

// ==========================================
// 9. FILTROS POR FECHA + HORA + VENDEDOR
// ==========================================
$filtro_inicio   = $_GET['fecha_inicio'] ?? date('Y-m-d');
$hora_inicio     = $_GET['hora_inicio'] ?? '00:00';
$filtro_fin      = $_GET['fecha_fin'] ?? date('Y-m-d');
$hora_fin        = $_GET['hora_fin'] ?? '23:59';
$filtro_vendedor = $_GET['vendedor_id'] ?? '';

$where_ventas   = ["v.id_negocio = $id_negocio"];
$where_abonos   = ["ha.id_negocio = $id_negocio"];
$where_gastos   = ["g.id_negocio = $id_negocio"];
$where_ingresos = ["i.id_negocio = $id_negocio"];
$where_prov     = ["ap.id_negocio = $id_negocio"];

if (!empty($filtro_inicio)) {
    $dt_ini = $conexion->real_escape_string($filtro_inicio . ' ' . $hora_inicio . ':00');
    $where_ventas[]   = "v.fecha >= '$dt_ini'";
    $where_abonos[]   = "ha.fecha >= '$dt_ini'";
    $where_gastos[]   = "g.fecha >= '$dt_ini'";
    $where_ingresos[] = "i.fecha >= '$dt_ini'";
    $where_prov[]     = "ap.fecha >= '$dt_ini'";
}
if (!empty($filtro_fin)) {
    $dt_fin = $conexion->real_escape_string($filtro_fin . ' ' . $hora_fin . ':59');
    $where_ventas[]   = "v.fecha <= '$dt_fin'";
    $where_abonos[]   = "ha.fecha <= '$dt_fin'";
    $where_gastos[]   = "g.fecha <= '$dt_fin'";
    $where_ingresos[] = "i.fecha <= '$dt_fin'";
    $where_prov[]     = "ap.fecha <= '$dt_fin'";
}
if (!empty($filtro_vendedor)) {
    $ven_id = intval($filtro_vendedor);
    $where_ventas[]   = "v.usuario_id = $ven_id";
    $where_abonos[]   = "ha.usuario_id = $ven_id";
    $where_gastos[]   = "g.usuario_id = $ven_id";
    $where_ingresos[] = "i.usuario_id = $ven_id";
    $where_prov[]     = "ap.usuario_id = $ven_id";
}

$where_sql_ventas   = implode(" AND ", $where_ventas);
$where_sql_abonos   = implode(" AND ", $where_abonos);
$where_sql_gastos   = implode(" AND ", $where_gastos);
$where_sql_ingresos = implode(" AND ", $where_ingresos);
$where_sql_prov     = implode(" AND ", $where_prov);

$res_costo = $conexion->query("SELECT SUM(IFNULL(p.precio_costo, 0) * dv.cantidad) as total_costo_usd FROM detalle_ventas dv JOIN ventas v ON dv.venta_id = v.id LEFT JOIN productos p ON dv.producto_id = p.id WHERE $where_sql_ventas AND dv.id_negocio = $id_negocio")->fetch_assoc();
$total_costo_usd = $res_costo['total_costo_usd'] ?? 0;

$res_venta_total = $conexion->query("SELECT SUM(total_bs) as total_venta_bs FROM ventas v WHERE $where_sql_ventas")->fetch_assoc();
$total_venta_bs = $res_venta_total['total_venta_bs'] ?? 0;
$total_venta_usd = ($tasa_actual > 0) ? ($total_venta_bs / $tasa_actual) : 0;
$ganancia_neta_usd = $total_venta_usd - $total_costo_usd;
$ganancia_neta_bs = $ganancia_neta_usd * $tasa_actual;

$res_ventas_crudas = $conexion->query("SELECT SUM(total_usd) as t_usd, SUM(total_bs) as t_bs FROM ventas v WHERE $where_sql_ventas AND metodo_pago NOT LIKE 'credito%'")->fetch_assoc();
$t_ventas_usd = $res_ventas_crudas['t_usd'] ?? 0;
$t_ventas_bs = $res_ventas_crudas['t_bs'] ?? 0;

$res_abonos_crudos = $conexion->query("SELECT SUM(ha.monto_usd) as t_usd, SUM(IFNULL(ha.monto_bs, ha.monto_usd * IFNULL(ha.tasa_pago, v.tasa_aplicada))) as t_bs FROM historico_abonos ha JOIN ventas v ON ha.venta_id = v.id WHERE $where_sql_abonos AND ha.metodo_pago != 'descuento'")->fetch_assoc();
$t_abonos_usd = $res_abonos_crudos['t_usd'] ?? 0;
$t_abonos_bs = $res_abonos_crudos['t_bs'] ?? 0;

// Estructura de cajas con seguimiento separado de ENTRADAS (in) y SALIDAS (out)
$caja = [
    'pago_movil'       => ['nombre' => '📱 PAGO MÓVIL', 'usd' => 0, 'bs' => 0, 'in_usd' => 0, 'out_usd' => 0, 'in_bs' => 0, 'out_bs' => 0, 'tipo' => 'bs', 'color' => '#3b82f6'],
    'transferencia_bs' => ['nombre' => '🏦 TRANSF. BS', 'usd' => 0, 'bs' => 0, 'in_usd' => 0, 'out_usd' => 0, 'in_bs' => 0, 'out_bs' => 0, 'tipo' => 'bs', 'color' => '#0284c7'],
    'biopago'          => ['nombre' => '👆 BIOPAGO', 'usd' => 0, 'bs' => 0, 'in_usd' => 0, 'out_usd' => 0, 'in_bs' => 0, 'out_bs' => 0, 'tipo' => 'bs', 'color' => '#2563eb'],
    'efectivo_bs'      => ['nombre' => '💵 EFECTIVO BS', 'usd' => 0, 'bs' => 0, 'in_usd' => 0, 'out_usd' => 0, 'in_bs' => 0, 'out_bs' => 0, 'tipo' => 'bs', 'color' => '#1e40af'],
    'punto_venta'      => ['nombre' => '💳 PUNTO VENTA', 'usd' => 0, 'bs' => 0, 'in_usd' => 0, 'out_usd' => 0, 'in_bs' => 0, 'out_bs' => 0, 'tipo' => 'bs', 'color' => '#475569'],
    'efectivo_usd'     => ['nombre' => '💵 EFECTIVO USD', 'usd' => 0, 'bs' => 0, 'in_usd' => 0, 'out_usd' => 0, 'in_bs' => 0, 'out_bs' => 0, 'tipo' => 'usd', 'color' => '#10b981'],
    'trueque'          => ['nombre' => '📦 TRUEQUES', 'usd' => 0, 'bs' => 0, 'in_usd' => 0, 'out_usd' => 0, 'in_bs' => 0, 'out_bs' => 0, 'tipo' => 'usd', 'color' => '#d97706'],
    'otro'             => ['nombre' => '💳 OTROS / ZELLE', 'usd' => 0, 'bs' => 0, 'in_usd' => 0, 'out_usd' => 0, 'in_bs' => 0, 'out_bs' => 0, 'tipo' => 'usd', 'color' => '#94a3b8']
];

function registrarEnCaja(&$caja, $metodo, $usd, $bs, $es_salida = false) {
    $dest = isset($caja[$metodo]) ? $metodo : 'otro';
    if ($es_salida) {
        $caja[$dest]['usd']     -= $usd;
        $caja[$dest]['bs']      -= $bs;
        $caja[$dest]['out_usd'] += $usd;
        $caja[$dest]['out_bs']  += $bs;
    } else {
        $caja[$dest]['usd']    += $usd;
        $caja[$dest]['bs']     += $bs;
        $caja[$dest]['in_usd'] += $usd;
        $caja[$dest]['in_bs']  += $bs;
    }
}

$r_v = $conexion->query("SELECT metodo_pago, total_usd, total_bs, mixto_usd, mixto_efec_bs, mixto_pm_bs, mixto_pv_bs, mixto_bp_bs, mixto_otro_usd, billete_recibido_usd, recibido_bs, vuelto_entregado_bs, vuelto_entregado_usd, metodo_vuelto FROM ventas v WHERE $where_sql_ventas AND metodo_pago NOT LIKE 'credito%'");
if ($r_v) {
    while($row = $r_v->fetch_assoc()){
        $m = strtolower(trim($row['metodo_pago']));
        if ($m == 'mixto') {
            if (floatval($row['mixto_usd']) > 0)      registrarEnCaja($caja, 'efectivo_usd', floatval($row['mixto_usd']), floatval($row['mixto_usd']) * $tasa_actual, false);
            if (floatval($row['mixto_efec_bs']) > 0)  registrarEnCaja($caja, 'efectivo_bs', floatval($row['mixto_efec_bs']) / $tasa_actual, floatval($row['mixto_efec_bs']), false);
            if (floatval($row['mixto_pm_bs']) > 0)    registrarEnCaja($caja, 'pago_movil', floatval($row['mixto_pm_bs']) / $tasa_actual, floatval($row['mixto_pm_bs']), false);
            if (floatval($row['mixto_pv_bs']) > 0)    registrarEnCaja($caja, 'punto_venta', floatval($row['mixto_pv_bs']) / $tasa_actual, floatval($row['mixto_pv_bs']), false);
            if (floatval($row['mixto_bp_bs']) > 0)    registrarEnCaja($caja, 'biopago', floatval($row['mixto_bp_bs']) / $tasa_actual, floatval($row['mixto_bp_bs']), false);
            if (floatval($row['mixto_otro_usd']) > 0) registrarEnCaja($caja, 'otro', floatval($row['mixto_otro_usd']), floatval($row['mixto_otro_usd']) * $tasa_actual, false);
        } else {
            $billete = floatval($row['billete_recibido_usd'] ?? 0);
            $rec_bs_db = floatval($row['recibido_bs'] ?? 0);
            $v_usd = floatval($row['vuelto_entregado_usd'] ?? 0);
            $v_bs = floatval($row['vuelto_entregado_bs'] ?? 0);
            $metodo_v = strtolower(trim($row['metodo_vuelto'] ?? 'usd'));

            if ($billete > floatval($row['total_usd']) && $m == 'efectivo_usd') {
                registrarEnCaja($caja, 'efectivo_usd', $billete, $billete * $tasa_actual, false);
                if ($v_usd > 0) registrarEnCaja($caja, 'efectivo_usd', $v_usd, $v_usd * $tasa_actual, true);
                if ($v_bs > 0) {
                    $dest_v = ($metodo_v == 'pago_movil') ? 'pago_movil' : 'efectivo_bs';
                    registrarEnCaja($caja, $dest_v, $v_bs / $tasa_actual, $v_bs, true);
                }
            } elseif (in_array($m, ['efectivo_bs', 'pago_movil', 'punto_venta', 'biopago']) && ($v_usd > 0 || $v_bs > 0 || $rec_bs_db > floatval($row['total_bs']))) {
                $excedente_bs = ($v_usd * $tasa_actual) + $v_bs;
                $monto_real_bs = ($rec_bs_db > floatval($row['total_bs'])) ? $rec_bs_db : (floatval($row['total_bs']) + $excedente_bs);

                registrarEnCaja($caja, $m, ($tasa_actual > 0 ? ($monto_real_bs / $tasa_actual) : 0), $monto_real_bs, false);

                if ($v_usd > 0) registrarEnCaja($caja, 'efectivo_usd', $v_usd, $v_usd * $tasa_actual, true);
                if ($v_bs > 0) {
                    $dest_v = ($metodo_v == 'pago_movil') ? 'pago_movil' : 'efectivo_bs';
                    registrarEnCaja($caja, $dest_v, $v_bs / $tasa_actual, $v_bs, true);
                }
            } else {
                registrarEnCaja($caja, $m, floatval($row['total_usd']), floatval($row['total_bs']), false);
            }
        }
    }
}

$r_a = $conexion->query("SELECT ha.metodo_pago, SUM(ha.monto_usd) as usd, SUM(IFNULL(ha.monto_bs, ha.monto_usd * IFNULL(ha.tasa_pago, v.tasa_aplicada))) as bs FROM historico_abonos ha JOIN ventas v ON ha.venta_id = v.id WHERE $where_sql_abonos AND ha.metodo_pago != 'descuento' GROUP BY ha.metodo_pago");
if ($r_a) {
    while($row = $r_a->fetch_assoc()){
        $m = str_replace('credito_', '', strtolower(trim($row['metodo_pago'])));
        registrarEnCaja($caja, $m, floatval($row['usd']), floatval($row['bs']), false);
    }
}

$movimientos = [];
$res_detalles = $conexion->query("
    SELECT v.id as ticket_id, v.fecha, u.nombre as vendedor, v.total_usd, v.total_bs, v.metodo_pago, v.abono_usd, v.deuda_usd, v.referencia, v.observaciones, v.tasa_aplicada,
           v.mixto_usd, v.mixto_efec_bs, v.mixto_pm_bs, v.mixto_pv_bs, v.mixto_bp_bs, v.mixto_otro_usd, v.mixto_otro_detalle,
           v.billete_recibido_usd, v.recibido_bs, v.vuelto_entregado_bs, v.vuelto_entregado_usd, v.metodo_vuelto,
           GROUP_CONCAT(CONCAT(TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM dv.cantidad)), 'x ', p.nombre) SEPARATOR '<br>') as detalle_productos
    FROM ventas v
    JOIN usuarios u ON v.usuario_id = u.id
    LEFT JOIN detalle_ventas dv ON dv.venta_id = v.id AND dv.id_negocio = $id_negocio
    LEFT JOIN productos p ON dv.producto_id = p.id AND p.id_negocio = $id_negocio
    WHERE $where_sql_ventas
    GROUP BY v.id
");
if ($res_detalles) {
    while($v = $res_detalles->fetch_assoc()){ $v['tipo_registro'] = 'venta'; $movimientos[] = $v; }
}

$res_hist_abonos = $conexion->query("
    SELECT ha.fecha, u.nombre as vendedor, c.nombre as cliente_nombre,
           SUM(ha.monto_usd) as abono_usd,
           SUM(IFNULL(ha.monto_bs, ha.monto_usd * IFNULL(ha.tasa_pago, v.tasa_aplicada))) as abono_bs,
           ha.metodo_pago, ha.referencia, MAX(IFNULL(ha.tasa_pago, v.tasa_aplicada)) as tasa_aplicada,
           GROUP_CONCAT(ha.venta_id SEPARATOR ', ') as tickets_afectados,
           GROUP_CONCAT(ha.id SEPARATOR ',') as abonos_ids
    FROM historico_abonos ha
    JOIN ventas v ON ha.venta_id = v.id AND v.id_negocio = $id_negocio
    JOIN usuarios u ON ha.usuario_id = u.id
    LEFT JOIN clientes c ON v.cliente_id = c.id AND c.id_negocio = $id_negocio
    WHERE $where_sql_abonos AND TIMESTAMPDIFF(SECOND, v.fecha, ha.fecha) > 2
    GROUP BY ha.fecha, ha.usuario_id, ha.metodo_pago, ha.referencia, c.nombre
");
if ($res_hist_abonos) {
    while($a = $res_hist_abonos->fetch_assoc()){
        $a['tipo_registro'] = 'abono';
        $tickets_format = array_map(function($t) { return "#".str_pad($t, 5, "0", STR_PAD_LEFT); }, explode(', ', $a['tickets_afectados']));
        $nombre_cl = htmlspecialchars($a['cliente_nombre'] ?? 'Desconocido');
        $a['detalle_productos'] = "💰 <strong>Abono a Cuenta</strong> - <span style='color:#0284c7; font-weight:bold;'>{$nombre_cl}</span><br><small style='color:#64748b;'>Aplicado a deudas de: " . implode(', ', $tickets_format) . "</small>";
        $movimientos[] = $a;
    }
}

// ==========================================
// 10. GASTOS Y AGLOMERACIÓN
// ==========================================
$total_gastos_usd = 0;
$total_gastos_bs = 0;
$resumen_gastos = [];

$res_gastos = $conexion->query("SELECT g.*, u.nombre as vendedor FROM gastos g JOIN usuarios u ON g.usuario_id = u.id WHERE $where_sql_gastos");
if ($res_gastos) {
    while($g = $res_gastos->fetch_assoc()){
        $m = strtolower(trim($g['metodo_pago']));
        $monto_crudo = floatval($g['monto']);
        $es_bs = (strpos($m, 'bs') !== false || strpos($m, 'movil') !== false || strpos($m, 'biopago') !== false || strpos($m, 'punto') !== false);
        $tasa_gasto = (isset($g['tasa_aplicada']) && floatval($g['tasa_aplicada']) > 0) ? floatval($g['tasa_aplicada']) : $tasa_actual;
        
        if ($es_bs) { $m_bs = $monto_crudo; $m_usd = ($tasa_gasto > 0) ? ($monto_crudo / $tasa_gasto) : 0; }
        else { $m_usd = $monto_crudo; $m_bs = $monto_crudo * $tasa_gasto; }
        $total_gastos_usd += $m_usd; $total_gastos_bs += $m_bs;

        registrarEnCaja($caja, $m, $m_usd, $m_bs, true);

        $cat = !empty($g['categoria']) ? trim($g['categoria']) : 'General';
        $sub_raw = !empty($g['subcategoria']) ? trim($g['subcategoria']) : trim($g['descripcion']);
        if ($sub_raw === '') $sub_raw = 'Sin especificar';
        $sub_key = mb_strtolower($sub_raw, 'UTF-8');

        if (!isset($resumen_gastos[$cat])) $resumen_gastos[$cat] = ['total_usd' => 0, 'total_bs' => 0, 'items' => []];
        $resumen_gastos[$cat]['total_usd'] += $m_usd;
        $resumen_gastos[$cat]['total_bs']  += $m_bs;

        if (!isset($resumen_gastos[$cat]['items'][$sub_key])) {
            $resumen_gastos[$cat]['items'][$sub_key] = ['label' => mb_convert_case($sub_raw, MB_CASE_TITLE, 'UTF-8'), 'usd' => 0, 'bs' => 0, 'veces' => 0];
        }
        $resumen_gastos[$cat]['items'][$sub_key]['usd'] += $m_usd;
        $resumen_gastos[$cat]['items'][$sub_key]['bs']  += $m_bs;
        $resumen_gastos[$cat]['items'][$sub_key]['veces']++;

        $g['tipo_registro'] = 'gasto';
        $g['monto_usd_calc'] = $m_usd;
        $g['monto_bs_calc'] = $m_bs;
        $g['tasa_usada_calc'] = $tasa_gasto;
        $movimientos[] = $g;
    }
}

// ==========================================
// 10.5 PAGOS / ABONOS A PROVEEDORES (DESCUENTAN DE CADA CAJA)
// ==========================================
$total_pagos_prov_usd = 0;
$total_pagos_prov_bs = 0;

if ($chk_ap_tbl && $chk_ap_tbl->num_rows > 0) {
    $q_pagos_prov = "
        SELECT ap.*, fp.num_factura, pr.empresa as proveedor_nombre, IFNULL(u.nombre, 'Admin') as vendedor
        FROM abonos_proveedores ap
        JOIN facturas_proveedores fp ON ap.factura_id = fp.id AND fp.id_negocio = $id_negocio
        JOIN proveedores pr ON fp.proveedor_id = pr.id AND pr.id_negocio = $id_negocio
        LEFT JOIN usuarios u ON ap.usuario_id = u.id
        WHERE $where_sql_prov
        ORDER BY ap.fecha DESC
    ";
    $res_pagos_prov = $conexion->query($q_pagos_prov);
    if ($res_pagos_prov) {
        while ($ap = $res_pagos_prov->fetch_assoc()) {
            $m = strtolower(trim($ap['metodo_pago']));
            $tasa_ap = (isset($ap['tasa_cambio']) && floatval($ap['tasa_cambio']) > 1) ? floatval($ap['tasa_cambio']) : $tasa_actual;
            $es_bs_ap = (isset($ap['moneda_pago']) && $ap['moneda_pago'] === 'bs') || (strpos($m, 'bs') !== false || strpos($m, 'movil') !== false || strpos($m, 'biopago') !== false || strpos($m, 'punto') !== false);

            $m_usd = floatval($ap['monto_usd']);
            if ($es_bs_ap) {
                $m_bs = (isset($ap['monto_moneda']) && floatval($ap['monto_moneda']) > 0) ? floatval($ap['monto_moneda']) : ($m_usd * $tasa_ap);
            } else {
                $m_bs = $m_usd * $tasa_actual;
            }

            $total_pagos_prov_usd += $m_usd;
            $total_pagos_prov_bs  += $m_bs;

            registrarEnCaja($caja, $m, $m_usd, $m_bs, true);

            $ap['tipo_registro']   = 'pago_proveedor';
            $ap['monto_usd_calc']  = $m_usd;
            $ap['monto_bs_calc']   = $m_bs;
            $ap['tasa_usada_calc'] = $tasa_ap;
            $ap['detalle_productos'] = "🏢 <strong>Pago a Proveedor:</strong> " . htmlspecialchars($ap['proveedor_nombre']) . "<br><small style='color:#64748b;'>Factura #" . htmlspecialchars($ap['num_factura']) . "</small>";
            $movimientos[] = $ap;
        }
    }
}

// ==========================================
// 11. FONDOS DE CAJA (INGRESOS EXTRA)
// ==========================================
$total_ingresos_extra_usd = 0;
$total_ingresos_extra_bs = 0;
$res_ingresos = $conexion->query("SELECT i.*, u.nombre as vendedor FROM ingresos_caja i JOIN usuarios u ON i.usuario_id = u.id WHERE $where_sql_ingresos");
if ($res_ingresos) {
    while($i = $res_ingresos->fetch_assoc()){
        $m = strtolower(trim($i['metodo_pago']));
        $monto_crudo = floatval($i['monto']);
        $es_bs = (strpos($m, 'bs') !== false || strpos($m, 'movil') !== false || strpos($m, 'biopago') !== false || strpos($m, 'punto') !== false);
        if ($es_bs) { $m_bs = $monto_crudo; $m_usd = $monto_crudo / $tasa_actual; }
        else { $m_usd = $monto_crudo; $m_bs = $monto_crudo * $tasa_actual; }
        $total_ingresos_extra_usd += $m_usd; $total_ingresos_extra_bs += $m_bs;

        registrarEnCaja($caja, $m, $m_usd, $m_bs, false);

        $i['tipo_registro'] = 'ingreso_caja';
        $i['monto_usd_calc'] = $m_usd;
        $i['monto_bs_calc'] = $m_bs;
        $movimientos[] = $i;
    }
}

usort($movimientos, function($a, $b) { return strtotime($b['fecha']) - strtotime($a['fecha']); });

$vendedores = $conexion->query("SELECT id, nombre FROM usuarios WHERE rol IN ('admin', 'vendedor') AND id_negocio = $id_negocio");
$lista_vendedores = [];
$nombre_vendedor_filtro = 'Todos';
if ($vendedores) {
    while ($v = $vendedores->fetch_assoc()) {
        $lista_vendedores[] = $v;
        if (!empty($filtro_vendedor) && intval($filtro_vendedor) == intval($v['id'])) $nombre_vendedor_filtro = $v['nombre'];
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reportes Estadísticos - <?php echo htmlspecialchars($nombre_negocio); ?></title>
    <link rel="stylesheet" href="css/style.css?v=<?php echo time(); ?>">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style id="estilo-pagina-print">@page { margin: 0mm; size: 80mm 297mm; }</style>
    <style>
        .pantalla-completa { padding: 2rem; width: 100%; box-sizing: border-box; }
        .grid-dashboard { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1.5rem; margin-bottom: 2rem; }
        .panel-filtros { background: white; padding: 1.5rem; border-radius: 10px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); margin-bottom: 1.5rem; display: flex; gap: 0.8rem; align-items: flex-end; flex-wrap: wrap; }
        .detalle-productos { font-size: 0.85rem; color: #475569; max-width: 300px; line-height: 1.4; }
        
        .cajas-cuadre { display: grid; grid-template-columns: repeat(auto-fill, minmax(185px, 1fr)); gap: 1rem; margin-bottom: 1.5rem; }
        .caja-monto { background: white; padding: 1.1rem 0.9rem; border-radius: 8px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); border-top: 4px solid; text-align: center; display: flex; flex-direction: column; justify-content: space-between; }
        .caja-monto .titulo { font-size: 0.8rem; font-weight: bold; color: var(--texto-secundario); margin-bottom: 0.45rem; text-transform: uppercase; }
        .caja-monto .monto-principal { font-size: 1.35rem; font-weight: bold; margin-bottom: 0.15rem; }
        .caja-monto .monto-secundario { font-size: 0.82rem; color: #64748b; font-weight: bold; }
        .caja-monto.bs { border-color: #3b82f6; } .caja-monto.bs .monto-principal { color: #1e3a8a; }
        .caja-monto.usd { border-color: #10b981; } .caja-monto.usd .monto-principal { color: #065f46; }
        .flujo-mini { margin-top: 0.6rem; padding-top: 0.45rem; border-top: 1px dashed #e2e8f0; display: flex; justify-content: space-between; gap: 6px; font-size: 0.74rem; font-weight: bold; }
        .flujo-in { color: #059669; }
        .flujo-out { color: #dc2626; }

        .barra-filtro-flujo { background: white; padding: 0.9rem 1.2rem; border-radius: 10px 10px 0 0; border-bottom: 1px solid #e2e8f0; display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap; justify-content: space-between; }
        .grupo-pills { display: flex; gap: 0.45rem; flex-wrap: wrap; align-items: center; }
        .btn-pill { background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; padding: 0.42rem 0.85rem; border-radius: 20px; font-size: 0.82rem; font-weight: bold; cursor: pointer; transition: 0.15s; }
        .btn-pill:hover { background: #e2e8f0; }
        .btn-pill.activo { background: #1e3a8a; color: white; border-color: #1e3a8a; }
        .btn-pill.in-usd.activo { background: #059669; border-color: #059669; }
        .btn-pill.out-usd.activo { background: #dc2626; border-color: #dc2626; }
        .btn-pill.in-bs.activo { background: #2563eb; border-color: #2563eb; }
        .btn-pill.out-bs.activo { background: #b45309; border-color: #b45309; }

        .panel-resumen-gastos { background: white; padding: 1.2rem 1.5rem; border-radius: 10px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); border-left: 5px solid #ef4444; margin-bottom: 1.5rem; }
        .grid-cat-gastos { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 1rem; margin-top: 0.8rem; }
        .card-cat-gasto { background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; padding: 0.8rem 1rem; }
        .card-cat-gasto h4 { margin: 0 0 0.5rem 0; color: #991b1b; font-size: 0.9rem; border-bottom: 1px dashed #fca5a5; padding-bottom: 0.3rem; display: flex; justify-content: space-between; }
        .item-subgasto { display: flex; justify-content: space-between; font-size: 0.85rem; color: #475569; padding: 2px 0; }

        .modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 1000; justify-content: center; align-items: center; }
        .modal-caja { background: white; padding: 2rem; border-radius: 10px; width: 90%; max-width: 450px; max-height: 90vh; overflow-y: auto; box-shadow: 0 10px 25px rgba(0,0,0,0.2); }
        .fila-mixta { display: flex; gap: 0.5rem; margin-bottom: 0.5rem; align-items: center; }
        .fila-mixta label { font-weight: bold; font-size: 0.85rem; width: 45%; }
        .fila-mixta input { width: 55%; padding: 0.4rem; border: 1px solid var(--borde); border-radius: 4px; }
        .caja-tasa-gasto { background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 6px; padding: 0.85rem; margin-bottom: 0.9rem; display: none; }
        .caja-tasa-gasto label { font-size: 0.85rem; font-weight: bold; color: #1e3a8a; display: block; margin-bottom: 0.35rem; }

        #ticket-print, #reporte-transacciones-print { display: none; }

        @media print {
            body.print-cuadre, body:not(.print-transacciones) { background: white !important; color: black !important; padding: 0; margin: 0; width: 80mm; }
            body.print-cuadre > *:not(#ticket-print), body:not(.print-transacciones) > *:not(#ticket-print) { display: none !important; }
            body.print-cuadre #ticket-print, body:not(.print-transacciones) #ticket-print { display: block !important; width: 74mm; margin: 0 auto; padding: 2mm 0; font-family: 'Courier New', Courier, monospace !important; font-size: 13px; line-height: 1.3; color: #000; }
            #ticket-print h2 { font-size: 16px; margin: 0 0 5px 0; font-weight: bold; text-align: center; }
            #ticket-print h3 { font-size: 14px; margin: 0 0 5px 0; text-align: center; }
            #ticket-print p { margin: 2px 0; }
            .ticket-divider { border-bottom: 1px dashed #000; margin: 8px 0; }
            .ticket-text-center { text-align: center; }
            .ticket-bold { font-weight: bold; }
            .ticket-flex { display: flex; justify-content: space-between; }
            .ticket-table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
            .ticket-table td { padding: 4px 0; border-bottom: 1px dotted #ccc; vertical-align: top; }
            .ticket-table td:last-child { text-align: right; font-weight: bold; }

            body.print-transacciones { background: white !important; color: #000 !important; padding: 0; margin: 0; width: 100% !important; font-family: Arial, Helvetica, sans-serif !important; }
            body.print-transacciones > *:not(#reporte-transacciones-print) { display: none !important; }
            body.print-transacciones #reporte-transacciones-print { display: block !important; width: 100%; color: #000; font-size: 11px; line-height: 1.35; }
            .rep-header { text-align: center; border-bottom: 2px solid #000; padding-bottom: 8px; margin-bottom: 10px; }
            .rep-header h2 { margin: 0; font-size: 18px; text-transform: uppercase; }
            .rep-header p { margin: 2px 0; font-size: 11px; }
            .rep-meta { display: flex; justify-content: space-between; flex-wrap: wrap; gap: 6px; margin-bottom: 10px; font-size: 11px; background: #f8fafc; padding: 6px 8px; border: 1px solid #cbd5e1; }
            .rep-tabla { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
            .rep-tabla th, .rep-tabla td { border: 1px solid #94a3b8; padding: 5px 6px; text-align: left; vertical-align: top; }
            .rep-tabla th { background: #e2e8f0 !important; font-weight: bold; font-size: 10.5px; text-transform: uppercase; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .rep-tabla td.num { text-align: right; white-space: nowrap; }
            .rep-resumen-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-top: 10px; page-break-inside: avoid; }
            .rep-box { border: 1px solid #000; padding: 8px 10px; }
            .rep-box h4 { margin: 0 0 6px 0; font-size: 12px; border-bottom: 1px solid #000; padding-bottom: 3px; text-transform: uppercase; }
            .rep-linea { display: flex; justify-content: space-between; margin: 3px 0; font-size: 11px; }
            .rep-linea.total { font-weight: bold; font-size: 12px; border-top: 1px dashed #000; padding-top: 4px; margin-top: 5px; }
            .rep-firmas { display: flex; justify-content: space-around; margin-top: 35px; page-break-inside: avoid; text-align: center; }
            .rep-firmas div { width: 38%; border-top: 1px solid #000; padding-top: 4px; font-size: 11px; }
        }
    </style>
</head>
<body style="background-color: #f1f5f9;">
    <header class="top-bar">
        <div style="display: flex; align-items: center; gap: 1rem;">
            <a href="menu.php" style="text-decoration: none; font-size: 1.5rem; color: var(--texto-principal);" title="Volver">⬅️</a>
            <h1>Centro de Comando y Reportes</h1>
        </div>
        <div style="display: flex; align-items: center; gap: 10px; justify-content: flex-end; flex-wrap: wrap;">
            <button onclick="document.getElementById('modalIngreso').style.display='flex'" class="btn-login" style="background-color: #10b981; padding: 0.5rem 1rem; margin: 0; width: auto;">💰 Fondo de Caja</button>
            <button onclick="abrirModalNuevoGasto()" class="btn-login" style="background-color: #ef4444; padding: 0.5rem 1rem; margin: 0; width: auto;">💸 Registrar Gasto</button>
            <button onclick="imprimirCuadre()" class="btn-login" style="background-color: #64748b; padding: 0.5rem 1rem; margin: 0; width: auto;">🖨️ Imprimir Cuadre</button>
            <button onclick="imprimirTransacciones()" class="btn-login" style="background-color: #0284c7; padding: 0.5rem 1rem; margin: 0; width: auto;">📋 Imprimir Transacciones</button>
            <span class="badge-rol" style="background-color: <?php echo $es_admin ? 'var(--primario)' : '#0284c7'; ?>; color: white; margin-left: 5px;">
                <?php echo $es_admin ? 'MODO ADMINISTRADOR' : 'MODO VENDEDOR'; ?>
            </span>
        </div>
    </header>

    <main class="pantalla-completa">
        <div class="grid-dashboard">
            <div class="tarjeta-login" style="padding: 1.5rem; border-left: 5px solid #10b981; margin: 0;">
                <h3 style="color: var(--texto-secundario); font-size: 1rem; margin-bottom: 0.5rem;">Ingresos de Hoy</h3>
                <div style="font-size: 2rem; font-weight: bold; color: var(--texto-principal);">$<?php echo number_format($ventas_usd_hoy, 2); ?></div>
                <div style="color: #10b981; font-weight: bold"><?php echo number_format($ventas_bs_hoy, 2, ',', '.'); ?> Bs</div>
            </div>
            
            <div class="tarjeta-login" style="padding: 1.5rem; border-left: 5px solid #ef4444; margin: 0;">
                <h3 style="color: var(--texto-secundario); font-size: 1rem; margin-bottom: 0.5rem;">Gastos del Filtro</h3>
                <div style="font-size: 1.8rem; font-weight: bold; color: #ef4444;">-$<?php echo number_format($total_gastos_usd, 2); ?></div>
                <div style="color: #ef4444; font-weight: bold;">-<?php echo number_format($total_gastos_bs, 2, ',', '.'); ?> Bs</div>
            </div>

            <div class="tarjeta-login" style="padding: 1.5rem; border-left: 5px solid #f59e0b; margin: 0;">
                <h3 style="color: var(--texto-secundario); font-size: 1rem; margin-bottom: 0.5rem;">Pagos a Proveedores</h3>
                <div style="font-size: 1.8rem; font-weight: bold; color: #b45309;">-$<?php echo number_format($total_pagos_prov_usd, 2); ?></div>
                <div style="color: #d97706; font-weight: bold;">-<?php echo number_format($total_pagos_prov_bs, 2, ',', '.'); ?> Bs</div>
            </div>

            <div class="tarjeta-login" style="padding: 1.5rem; border-left: 5px solid #3b82f6; margin: 0;">
                <h3 style="color: var(--texto-secundario); font-size: 1rem; margin-bottom: 0.5rem;">Líder del Día</h3>
                <div style="font-size: 1.2rem; font-weight: bold;"><?php echo $mejor_dia ? htmlspecialchars($mejor_dia['nombre']) : 'N/A'; ?></div>
                <div style="color: #64748b;">$<?php echo $mejor_dia ? number_format($mejor_dia['total'], 2) : '0.00'; ?></div>
            </div>
            <div class="tarjeta-login" style="padding: 1.5rem; border-left: 5px solid #8b5cf6; margin: 0;">
                <h3 style="color: var(--texto-secundario); font-size: 1rem; margin-bottom: 0.5rem;">Líder del Mes</h3>
                <div style="font-size: 1.2rem; font-weight: bold;"><?php echo $mejor_mes ? htmlspecialchars($mejor_mes['nombre']) : 'N/A'; ?></div>
                <div style="color: #64748b;">$<?php echo $mejor_mes ? number_format($mejor_mes['total'], 2) : '0.00'; ?></div>
            </div>
        </div>

        <div style="display: grid; grid-template-columns: 1fr 2.5fr; gap: 2rem;">
            <div class="tarjeta-login" style="padding: 1.5rem; margin: 0; height: fit-content;">
                <h2 style="margin-bottom: 1rem; font-size: 1.2rem;">Crecimiento <?php echo date('Y'); ?></h2>
                <canvas id="graficaVentas"></canvas>
            </div>

            <div>
                <form class="panel-filtros" method="GET" action="">
                    <div>
                        <label style="font-size: 0.85rem; font-weight: bold;">Fecha Desde</label><br>
                        <input type="date" name="fecha_inicio" value="<?php echo htmlspecialchars($filtro_inicio); ?>" style="padding: 0.55rem; border: 1px solid var(--borde); border-radius: 5px;">
                    </div>
                    <div>
                        <label style="font-size: 0.85rem; font-weight: bold;">Hora Desde</label><br>
                        <input type="time" name="hora_inicio" value="<?php echo htmlspecialchars($hora_inicio); ?>" style="padding: 0.55rem; border: 1px solid var(--borde); border-radius: 5px;">
                    </div>
                    <div>
                        <label style="font-size: 0.85rem; font-weight: bold;">Fecha Hasta</label><br>
                        <input type="date" name="fecha_fin" value="<?php echo htmlspecialchars($filtro_fin); ?>" style="padding: 0.55rem; border: 1px solid var(--borde); border-radius: 5px;">
                    </div>
                    <div>
                        <label style="font-size: 0.85rem; font-weight: bold;">Hora Hasta</label><br>
                        <input type="time" name="hora_fin" value="<?php echo htmlspecialchars($hora_fin); ?>" style="padding: 0.55rem; border: 1px solid var(--borde); border-radius: 5px;">
                    </div>
                    <div>
                        <label style="font-size: 0.85rem; font-weight: bold;">Vendedor</label><br>
                        <select name="vendedor_id" style="padding: 0.55rem; border: 1px solid var(--borde); border-radius: 5px; min-width: 140px;">
                            <option value="">Todos</option>
                            <?php foreach ($lista_vendedores as $v): ?>
                                <option value="<?php echo $v['id']; ?>" <?php if ($filtro_vendedor == $v['id']) echo 'selected'; ?>><?php echo htmlspecialchars($v['nombre']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <button type="submit" class="btn-login" style="margin: 0; padding: 0.55rem 1.3rem;">Filtrar</button>
                        <a href="<?php echo $_SERVER['PHP_SELF']; ?>" style="margin-left: 0.5rem; color: var(--texto-secundario); text-decoration: none; font-size: 0.9rem;">Limpiar</a>
                    </div>
                </form>

                <h3 style="margin-bottom: 1rem; color: var(--texto-secundario);">💰 Resumen de Dinero y Ganancias</h3>

                <?php 
                $suma_total_bolivares = 0; $suma_in_bolivares = 0; $suma_out_bolivares = 0;
                $suma_total_dolares   = 0; $suma_in_dolares   = 0; $suma_out_dolares   = 0;
                $suma_total_trueques  = 0;

                foreach($caja as $key => $datos) {
                    if ($key == 'trueque') {
                        $suma_total_trueques += $datos['usd'];
                    } elseif ($datos['tipo'] == 'bs') {
                        $suma_total_bolivares += $datos['bs'];
                        $suma_in_bolivares    += $datos['in_bs'];
                        $suma_out_bolivares   += $datos['out_bs'];
                    } else {
                        $suma_total_dolares += $datos['usd'];
                        $suma_in_dolares    += $datos['in_usd'];
                        $suma_out_dolares   += $datos['out_usd'];
                    }
                }
                ?>
                <div style="display: flex; gap: 1rem; margin-bottom: 1.5rem; flex-wrap: wrap;">
                    <div style="background: linear-gradient(135deg, #1e3a8a, #3b82f6); color: white; padding: 1.4rem; border-radius: 10px; flex: 1; min-width: 210px; box-shadow: 0 4px 10px rgba(59,130,246,0.3);">
                        <div style="font-size: 0.82rem; font-weight: bold; text-transform: uppercase; opacity: 0.9; margin-bottom: 0.4rem;">🇻🇪 Total Bs en Caja (Neto)</div>
                        <div style="font-size: 1.85rem; font-weight: bold;"><?php echo number_format($suma_total_bolivares, 2, ',', '.'); ?> Bs</div>
                        <div style="margin-top: 0.55rem; padding-top: 0.45rem; border-top: 1px solid rgba(255,255,255,0.25); font-size: 0.8rem; display: flex; justify-content: space-between; gap: 8px;">
                            <span>⬆ Entró: <strong>+<?php echo number_format($suma_in_bolivares, 2, ',', '.'); ?></strong></span>
                            <span>⬇ Salió: <strong>-<?php echo number_format($suma_out_bolivares, 2, ',', '.'); ?></strong></span>
                        </div>
                    </div>
                    <div style="background: linear-gradient(135deg, #064e3b, #10b981); color: white; padding: 1.4rem; border-radius: 10px; flex: 1; min-width: 210px; box-shadow: 0 4px 10px rgba(16,185,129,0.3);">
                        <div style="font-size: 0.82rem; font-weight: bold; text-transform: uppercase; opacity: 0.9; margin-bottom: 0.4rem;">💵 Total $ en Caja (Neto)</div>
                        <div style="font-size: 1.85rem; font-weight: bold;">$<?php echo number_format($suma_total_dolares, 2); ?></div>
                        <div style="margin-top: 0.55rem; padding-top: 0.45rem; border-top: 1px solid rgba(255,255,255,0.25); font-size: 0.8rem; display: flex; justify-content: space-between; gap: 8px;">
                            <span>⬆ Entró: <strong>+$<?php echo number_format($suma_in_dolares, 2); ?></strong></span>
                            <span>⬇ Salió: <strong>-$<?php echo number_format($suma_out_dolares, 2); ?></strong></span>
                        </div>
                    </div>
                    <div style="background: linear-gradient(135deg, #b45309, #d97706); color: white; padding: 1.4rem; border-radius: 10px; flex: 1; min-width: 190px; box-shadow: 0 4px 10px rgba(217,119,6,0.3);">
                        <div style="font-size: 0.82rem; font-weight: bold; text-transform: uppercase; opacity: 0.9; margin-bottom: 0.4rem;">📦 Total Trueques</div>
                        <div style="font-size: 1.85rem; font-weight: bold;">$<?php echo number_format($suma_total_trueques, 2); ?></div>
                        <div style="font-size: 0.75rem; opacity: 0.9; margin-top: 0.5rem;">(Ingreso en Mercancía)</div>
                    </div>
                    <div style="background: linear-gradient(135deg, #7c2d12, #f59e0b); color: white; padding: 1.4rem; border-radius: 10px; flex: 1; min-width: 190px; box-shadow: 0 4px 10px rgba(245,158,11,0.3);">
                        <div style="font-size: 0.82rem; font-weight: bold; text-transform: uppercase; opacity: 0.9; margin-bottom: 0.4rem;">📈 Mis Ganancias</div>
                        <div style="font-size: 1.85rem; font-weight: bold;">$<?php echo number_format($ganancia_neta_usd, 2); ?></div>
                        <div style="font-size: 0.95rem; font-weight: bold; margin-top: 0.2rem; opacity: 0.9;"><?php echo number_format($ganancia_neta_bs, 2, ',', '.'); ?> Bs</div>
                        <div style="font-size: 0.72rem; opacity: 0.8; margin-top: 0.2rem;">(Precio Vendido - Costo)</div>
                    </div>
                </div>

                <?php if (!empty($resumen_gastos)): ?>
                <div class="panel-resumen-gastos">
                    <h3 style="margin: 0; color: #991b1b; font-size: 1rem;">📊 Desglose de Gastos Aglomerados (Período Filtrado)</h3>
                    <div class="grid-cat-gastos">
                        <?php foreach ($resumen_gastos as $cat_nombre => $cat_datos): ?>
                            <div class="card-cat-gasto">
                                <h4><span><?php echo htmlspecialchars($cat_nombre); ?></span><span>$<?php echo number_format($cat_datos['total_usd'], 2); ?></span></h4>
                                <?php foreach ($cat_datos['items'] as $sub_datos): ?>
                                    <div class="item-subgasto"><span>• <?php echo htmlspecialchars($sub_datos['label']); ?> (<?php echo $sub_datos['veces']; ?>)</span><strong style="color: #dc2626;">$<?php echo number_format($sub_datos['usd'], 2); ?></strong></div>
                                <?php endforeach; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <div class="cajas-cuadre">
                    <?php foreach($caja as $key => $datos): ?>
                        <div class="caja-monto <?php echo $datos['tipo']; ?>" style="border-color: <?php echo $datos['color']; ?>">
                            <div>
                                <div class="titulo"><?php echo $datos['nombre']; ?></div>
                                <?php if($datos['tipo'] == 'bs'): ?>
                                    <div class="monto-principal" style="<?php echo $datos['bs'] < 0 ? 'color: #dc2626;' : ''; ?>"><?php echo number_format($datos['bs'], 2, ',', '.'); ?> Bs</div>
                                    <div class="monto-secundario" style="<?php echo $datos['usd'] < 0 ? 'color: #dc2626;' : ''; ?>">Ref: $<?php echo number_format($datos['usd'], 2); ?></div>
                                <?php else: ?>
                                    <div class="monto-principal" style="<?php echo $datos['usd'] < 0 ? 'color: #dc2626;' : ''; ?>">$<?php echo number_format($datos['usd'], 2); ?></div>
                                    <div class="monto-secundario" style="<?php echo $datos['bs'] < 0 ? 'color: #dc2626;' : ''; ?>"><?php echo number_format($datos['bs'], 2, ',', '.'); ?> Bs</div>
                                <?php endif; ?>
                            </div>
                            <div class="flujo-mini">
                                <?php if($datos['tipo'] == 'bs'): ?>
                                    <span class="flujo-in" title="Total entrado">⬆ +<?php echo number_format($datos['in_bs'], 2, ',', '.'); ?></span>
                                    <span class="flujo-out" title="Total salido">⬇ -<?php echo number_format($datos['out_bs'], 2, ',', '.'); ?></span>
                                <?php else: ?>
                                    <span class="flujo-in" title="Total entrado">⬆ +$<?php echo number_format($datos['in_usd'], 2); ?></span>
                                    <span class="flujo-out" title="Total salido">⬇ -$<?php echo number_format($datos['out_usd'], 2); ?></span>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div style="background: white; border-radius: 10px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); overflow-x: auto;">
                    <!-- FILTRO RÁPIDO DE ENTRADAS Y SALIDAS EN $ Y BS -->
                    <div class="barra-filtro-flujo">
                        <div class="grupo-pills">
                            <span style="font-size: 0.82rem; font-weight: bold; color: #64748b; margin-right: 4px;">Ver:</span>
                            <button type="button" class="btn-pill activo" onclick="filtrarFlujoTabla('todos', this)">📋 Todos</button>
                            <button type="button" class="btn-pill in-usd" onclick="filtrarFlujoTabla('in_usd', this)">💵 Entradas en $</button>
                            <button type="button" class="btn-pill out-usd" onclick="filtrarFlujoTabla('out_usd', this)">💸 Salidas en $</button>
                            <button type="button" class="btn-pill in-bs" onclick="filtrarFlujoTabla('in_bs', this)">🇻🇪 Entradas en Bs</button>
                            <button type="button" class="btn-pill out-bs" onclick="filtrarFlujoTabla('out_bs', this)">🔻 Salidas en Bs</button>
                        </div>
                        <span id="contador-flujo-tabla" style="font-size: 0.82rem; font-weight: bold; color: #64748b;">Mostrando <?php echo count($movimientos); ?> registros</span>
                    </div>

                    <table class="tabla-inventario" id="tabla-movimientos" style="margin: 0; width: 100%;">
                        <thead>
                            <tr>
                                <th>Acción</th>
                                <th>Fecha / Hora</th>
                                <th>Usuario</th>
                                <th style="width: 35%;">Detalle del Registro</th>
                                <th>Método / Tipo</th>
                                <th style="text-align: right; min-width: 140px;">Monto</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($movimientos)): ?>
                                <?php foreach ($movimientos as $mov): 
                                    $es_abono   = ($mov['tipo_registro'] == 'abono');
                                    $es_gasto   = ($mov['tipo_registro'] == 'gasto');
                                    $es_ingreso = ($mov['tipo_registro'] == 'ingreso_caja');
                                    $es_prov    = ($mov['tipo_registro'] == 'pago_proveedor');
                                    $metodo_limpio = strtolower($mov['metodo_pago']);
                                    $es_moneda_bs = (strpos($metodo_limpio, 'bs') !== false || strpos($metodo_limpio, 'movil') !== false || strpos($metodo_limpio, 'biopago') !== false || strpos($metodo_limpio, 'punto') !== false);
                                    
                                    if ($es_gasto || $es_ingreso || $es_prov) {
                                        $ingreso_usd = $mov['monto_usd_calc']; $ingreso_bs = $mov['monto_bs_calc'];
                                    } elseif ($es_abono) {
                                        $ingreso_usd = $mov['abono_usd']; $ingreso_bs = $mov['abono_bs'];
                                    } else {
                                        $tasa = floatval($mov['tasa_aplicada'] > 0 ? $mov['tasa_aplicada'] : $tasa_actual);
                                        if (strpos($metodo_limpio, 'credito_') === 0) { $ingreso_usd = $mov['abono_usd']; $ingreso_bs = $mov['abono_usd'] * $tasa; }
                                        elseif ($metodo_limpio == 'credito') { $ingreso_usd = 0; $ingreso_bs = 0; }
                                        else { $ingreso_usd = $mov['total_usd']; $ingreso_bs = $mov['total_bs']; }
                                    }

                                    // Etiquetas de flujo para el filtro rápido (Entradas/Salidas en $ y Bs)
                                    $flujos_row = [];
                                    if ($es_gasto || $es_prov) {
                                        $flujos_row[] = $es_moneda_bs ? 'out_bs' : 'out_usd';
                                    } elseif ($es_ingreso) {
                                        $flujos_row[] = $es_moneda_bs ? 'in_bs' : 'in_usd';
                                    } elseif ($es_abono) {
                                        if ($metodo_limpio != 'descuento' && $metodo_limpio != 'credito_trueque') {
                                            $flujos_row[] = $es_moneda_bs ? 'in_bs' : 'in_usd';
                                        }
                                    } else {
                                        if ($metodo_limpio == 'mixto' || $metodo_limpio == 'credito_mixto') {
                                            if (floatval($mov['mixto_usd'] ?? 0) > 0 || floatval($mov['mixto_otro_usd'] ?? 0) > 0) $flujos_row[] = 'in_usd';
                                            if (floatval($mov['mixto_efec_bs'] ?? 0) > 0 || floatval($mov['mixto_pm_bs'] ?? 0) > 0 || floatval($mov['mixto_pv_bs'] ?? 0) > 0 || floatval($mov['mixto_bp_bs'] ?? 0) > 0) $flujos_row[] = 'in_bs';
                                        } elseif ($metodo_limpio != 'credito') {
                                            $flujos_row[] = $es_moneda_bs ? 'in_bs' : 'in_usd';
                                        }
                                        if (floatval($mov['vuelto_entregado_usd'] ?? 0) > 0) $flujos_row[] = 'out_usd';
                                        if (floatval($mov['vuelto_entregado_bs'] ?? 0) > 0)  $flujos_row[] = 'out_bs';
                                    }
                                    $data_flujos = implode(' ', array_unique($flujos_row));

                                    $bg_fila = '';
                                    if ($es_abono && $metodo_limpio == 'descuento') $bg_fila = 'background-color: #f3e8ff;';
                                    elseif ($es_abono) $bg_fila = 'background-color: #f8fafc;';
                                    elseif ($es_gasto) $bg_fila = 'background-color: #fef2f2;';
                                    elseif ($es_prov)  $bg_fila = 'background-color: #fff7ed;';
                                    elseif ($es_ingreso) $bg_fila = 'background-color: #f0fdf4;';
                                ?>
                                    <tr class="fila-mov" data-flujos="<?php echo $data_flujos; ?>" style="border-bottom: 1px solid #f1f5f9; <?php echo $bg_fila; ?>">
                                        <td style="font-weight: bold; text-align: center;">
                                            <?php if ($es_prov): ?>
                                                <div style="color: #b45309; background: #fef3c7; padding: 0.3rem 0.6rem; border-radius: 4px; border: 1px solid #fde68a; display: inline-block; font-size: 0.82rem; font-weight: bold;">🏢 Pago Prov.</div>
                                            <?php elseif ($es_gasto): ?>
                                                <?php if ($es_admin): ?>
                                                <div style="display:flex; gap: 5px; justify-content: center;">
                                                    <button onclick='abrirEditarGasto(<?php echo htmlspecialchars(json_encode($mov), ENT_QUOTES, "UTF-8"); ?>)' style="padding: 0.2rem 0.5rem; background: #3b82f6; color: white; border: none; border-radius: 4px; cursor: pointer;">✏️</button>
                                                    <a href="<?php echo $_SERVER['PHP_SELF']; ?>?eliminar_gasto=<?php echo $mov['id']; ?>" onclick="return confirm('¿Seguro que deseas eliminar este gasto?')" style="padding: 0.2rem 0.5rem; background: #ef4444; color: white; text-decoration: none; border-radius: 4px; font-size: 0.8rem; display:flex; align-items:center;">🗑️</a>
                                                </div>
                                                <?php else: ?><span style="color: #ef4444; font-size: 0.85rem;">💸 Gasto</span><?php endif; ?>
                                            <?php elseif ($es_ingreso): ?>
                                                <?php if ($es_admin): ?>
                                                    <a href="<?php echo $_SERVER['PHP_SELF']; ?>?eliminar_ingreso=<?php echo $mov['id']; ?>" onclick="return confirm('¿Eliminar este fondo inicial?')" style="padding: 0.2rem 0.5rem; background: #ef4444; color: white; text-decoration: none; border-radius: 4px; font-size: 0.8rem;">🗑️</a>
                                                <?php else: ?><span style="color: #10b981; font-size: 0.85rem;">💰 Fondo</span><?php endif; ?>
                                            <?php elseif ($es_abono): ?>
                                                <div style="display:flex; gap: 5px; justify-content: center; align-items: center;">
                                                    <div style="color: <?php echo ($metodo_limpio == 'descuento') ? '#7e22ce; background:#f3e8ff; border:1px solid #d8b4fe;' : '#10b981; background:#d1fae5; border:1px solid #a7f3d0;'; ?> padding: 0.3rem 0.6rem; border-radius: 4px; display: inline-block; font-size: 0.85rem; font-weight: bold;">
                                                        <?php echo ($metodo_limpio == 'descuento') ? '📉 Descuento' : '💰 Abono'; ?>
                                                    </div>
                                                    <?php if ($es_admin): ?>
                                                    <a href="<?php echo $_SERVER['PHP_SELF']; ?>?eliminar_abono=<?php echo $mov['abonos_ids']; ?>" onclick="return confirm('⚠️ ¿Reversar este abono de $<?php echo number_format($mov['abono_usd'], 2); ?>?')" style="padding: 0.3rem 0.5rem; background: #ef4444; color: white; text-decoration: none; border-radius: 4px; font-size: 0.8rem;">🗑️</a>
                                                    <?php endif; ?>
                                                </div>
                                            <?php else: ?>
                                                <div style="display:flex; flex-direction:column; gap: 5px; align-items: center;">
                                                    <a href="imprimir_ticket.php?id=<?php echo $mov['ticket_id']; ?>" target="_blank" style="text-decoration: none; color: #3b82f6; background: #eff6ff; padding: 0.3rem 0.6rem; border-radius: 4px; border: 1px solid #bfdbfe; width: 100%; text-align: center;">🖨️ #<?php echo str_pad($mov['ticket_id'], 5, "0", STR_PAD_LEFT); ?></a>
                                                    <?php if ($es_admin): ?>
                                                    <div style="display:flex; gap: 5px; width: 100%;">
                                                        <button onclick='abrirEditarVenta(<?php echo htmlspecialchars(json_encode($mov), ENT_QUOTES, "UTF-8"); ?>)' style="flex:1; padding: 0.2rem; background: #f59e0b; color: white; border: none; border-radius: 4px; cursor: pointer; font-size: 0.8rem;">✏️</button>
                                                        <a href="acciones_venta.php?accion=eliminar&id=<?php echo $mov['ticket_id']; ?>" onclick="return confirm('⚠️ ¿ANULAR esta factura?')" style="flex:1; padding: 0.2rem; background: #ef4444; color: white; text-decoration: none; border-radius: 4px; font-size: 0.8rem; text-align: center;">🗑️</a>
                                                    </div>
                                                    <?php endif; ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td style="color: var(--texto-secundario); font-size: 0.85rem;"><?php echo date('d/m/Y h:i A', strtotime($mov['fecha'])); ?></td>
                                        <td style="font-size: 0.9rem;"><?php echo htmlspecialchars($mov['vendedor']); ?></td>
                                        <td class="detalle-productos">
                                            <?php if ($es_gasto): ?>
                                                <span style="display:inline-block; background:#fee2e2; color:#991b1b; font-size:0.75rem; font-weight:bold; padding:2px 6px; border-radius:4px; margin-bottom:2px;"><?php echo htmlspecialchars($mov['categoria'] ?? 'General'); ?></span>
                                                <?php if (!empty($mov['subcategoria'])): ?><strong style="color:#1e293b;"> - <?php echo htmlspecialchars($mov['subcategoria']); ?></strong><?php endif; ?>
                                                <?php if (!empty($mov['descripcion']) && $mov['descripcion'] !== ($mov['subcategoria'] ?? '')): ?><br><small style="color:#64748b;"><?php echo htmlspecialchars($mov['descripcion']); ?></small><?php endif; ?>
                                            <?php elseif ($es_ingreso): ?>
                                                <strong><?php echo htmlspecialchars($mov['descripcion']); ?></strong>
                                            <?php else: ?>
                                                <?php echo $mov['detalle_productos']; ?>
                                                <?php if (!$es_abono && !$es_prov && !empty($mov['observaciones'])): ?>
                                                    <div style="margin-top: 5px; padding: 4px 7px; background: #fff7ed; border: 1px solid #fdba74; border-radius: 4px; font-size: 0.78rem; color: #9a3412;">
                                                        <strong>📝 Obs:</strong> <?php echo htmlspecialchars($mov['observaciones']); ?>
                                                    </div>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </td>
                                        <td style="font-size: 0.9rem;">
                                            <?php 
                                            if ($es_prov) {
                                                echo "<span style='font-weight:bold; color: #b45309;'>PAGO PROV. (" . strtoupper(str_replace('_', ' ', $mov['metodo_pago'])) . ")</span>";
                                                if (!empty($mov['referencia'])) echo "<br><small style='color:#3b82f6; font-weight:bold;'>Ref: " . htmlspecialchars($mov['referencia']) . "</small>";
                                                if ($es_moneda_bs && !empty($mov['tasa_usada_calc'])) echo "<br><small style='color:#475569;'>Tasa: " . number_format($mov['tasa_usada_calc'], 2, ',', '.') . " Bs</small>";
                                            } elseif ($es_gasto) {
                                                echo "<span style='font-weight:bold; color: #ef4444;'>GASTO (" . strtoupper(str_replace('_', ' ', $mov['metodo_pago'])) . ")</span>";
                                                if ($es_moneda_bs && !empty($mov['tasa_usada_calc'])) echo "<br><small style='color:#475569;'>Tasa: " . number_format($mov['tasa_usada_calc'], 2, ',', '.') . " Bs</small>";
                                            } elseif ($es_ingreso) {
                                                echo "<span style='font-weight:bold; color: #10b981;'>FONDO CAJA (" . strtoupper(str_replace('_', ' ', $mov['metodo_pago'])) . ")</span>";
                                            } elseif ($es_abono) {
                                                $real = strtoupper(str_replace(['credito_', '_'], ['', ' '], $mov['metodo_pago']));
                                                if ($mov['metodo_pago'] == 'credito_trueque') echo "<span style='font-weight:bold; color: #d97706;'>📦 ABONO (TRUEQUE)</span>";
                                                elseif ($mov['metodo_pago'] == 'descuento') echo "<span style='font-weight:bold; color: #7e22ce;'>📉 ABONO (DESCUENTO)</span>";
                                                else echo "<span style='font-weight:bold; color: #10b981;'>ABONO ($real)</span>";
                                                if (!empty($mov['referencia'])) echo "<br><small style='color: #3b82f6; font-weight:bold;'>" . htmlspecialchars($mov['referencia']) . "</small>";
                                            } else {
                                                if ($metodo_limpio == 'mixto' || $metodo_limpio == 'credito_mixto') {
                                                    echo ($metodo_limpio == 'credito_mixto') ? "<span style='font-weight:bold; color: #ef4444;'>CRÉDITO (ABONO MIXTO)</span>" : "<span style='font-weight:bold; color: #8b5cf6;'>🔄 PAGO MIXTO</span>";
                                                    if (floatval($mov['mixto_usd'] ?? 0) > 0) echo "<br><small style='color:#166534;'>💵 Efec $: " . number_format($mov['mixto_usd'], 2) . "</small>";
                                                    if (floatval($mov['mixto_efec_bs'] ?? 0) > 0) echo "<br><small style='color:#1e3a8a;'>💵 Efec Bs: " . number_format($mov['mixto_efec_bs'], 2, ',', '.') . "</small>";
                                                    if (floatval($mov['mixto_pm_bs'] ?? 0) > 0) echo "<br><small style='color:#3b82f6;'>📱 PM: " . number_format($mov['mixto_pm_bs'], 2, ',', '.') . "</small>";
                                                    if (floatval($mov['mixto_pv_bs'] ?? 0) > 0) echo "<br><small style='color:#475569;'>💳 PV: " . number_format($mov['mixto_pv_bs'], 2, ',', '.') . "</small>";
                                                    if (floatval($mov['mixto_bp_bs'] ?? 0) > 0) echo "<br><small style='color:#2563eb;'>👆 Bio: " . number_format($mov['mixto_bp_bs'], 2, ',', '.') . "</small>";
                                                    if (floatval($mov['mixto_otro_usd'] ?? 0) > 0) echo "<br><small style='color:#d97706;'>💳 Otro $: " . number_format($mov['mixto_otro_usd'], 2) . "</small>";
                                                    if (!empty($mov['referencia'])) echo "<br><small style='color: #3b82f6; font-weight:bold;'>Ref: " . htmlspecialchars($mov['referencia']) . "</small>";
                                                } elseif (strpos($metodo_limpio, 'credito_') === 0) {
                                                    $real = strtoupper(str_replace(['credito_', '_'], ['', ' '], $mov['metodo_pago']));
                                                    echo "<span style='font-weight:bold; color: #ef4444;'>CRÉDITO</span><br><small style='color: #10b981; font-weight:bold;'>Abonó Inicial en $real</small>";
                                                } elseif ($metodo_limpio == 'credito') {
                                                    echo "<span style='font-weight:bold; color: #ef4444;'>CRÉDITO TOTAL</span>";
                                                } else {
                                                    echo "<span style='font-weight:bold;'>" . strtoupper(str_replace('_', ' ', $mov['metodo_pago'])) . "</span>";
                                                    if (!empty($mov['referencia'])) echo "<br><small style='color: #3b82f6; font-weight:bold;'>Ref: " . htmlspecialchars($mov['referencia']) . "</small>";

                                                    $vuelto_usd = floatval($mov['vuelto_entregado_usd'] ?? 0);
                                                    $vuelto_bs = floatval($mov['vuelto_entregado_bs'] ?? 0);
                                                    $recibido_usd_db = floatval($mov['billete_recibido_usd'] ?? 0);
                                                    $recibido_bs_db = floatval($mov['recibido_bs'] ?? 0);

                                                    if ($vuelto_usd > 0 || $vuelto_bs > 0 || $recibido_bs_db > floatval($mov['total_bs'])) {
                                                        $tasa_v = floatval($mov['tasa_aplicada'] > 0 ? $mov['tasa_aplicada'] : $tasa_actual);
                                                        echo "<div style='margin-top: 5px; padding: 4px 6px; background: #fff7ed; border: 1px dashed #fb923c; border-radius: 4px; font-size: 0.75rem; line-height: 1.35;'>";
                                                        if (in_array($metodo_limpio, ['efectivo_bs', 'pago_movil', 'punto_venta', 'biopago'])) {
                                                            $recibido_real_bs = ($recibido_bs_db > floatval($mov['total_bs'])) ? $recibido_bs_db : (floatval($mov['total_bs']) + $vuelto_bs + ($vuelto_usd * $tasa_v));
                                                            echo "<strong style='color:#047857;'>Pasó / Recibido:</strong> " . number_format($recibido_real_bs, 2, ',', '.') . " Bs<br>";
                                                        } elseif ($metodo_limpio == 'efectivo_usd' && $recibido_usd_db > 0) {
                                                            echo "<strong style='color:#047857;'>Billete Recibido:</strong> $" . number_format($recibido_usd_db, 2) . "<br>";
                                                        }
                                                        if ($vuelto_usd > 0 || $vuelto_bs > 0) {
                                                            echo "<strong style='color:#dc2626;'>Devuelto:</strong> ";
                                                            $arr_v = [];
                                                            if ($vuelto_usd > 0) $arr_v[] = "$" . number_format($vuelto_usd, 2) . " (Efec $)";
                                                            if ($vuelto_bs > 0) {
                                                                $nom_mv = !empty($mov['metodo_vuelto']) ? strtoupper(str_replace('_', ' ', $mov['metodo_vuelto'])) : 'EFECTIVO BS';
                                                                $arr_v[] = number_format($vuelto_bs, 2, ',', '.') . " Bs ($nom_mv)";
                                                            }
                                                            echo implode(" + ", $arr_v);
                                                        }
                                                        echo "</div>";
                                                    }
                                                }
                                            }
                                            ?>
                                        </td>
                                        <td style="text-align: right; line-height: 1.4;">
                                            <?php if ($es_gasto || $es_prov): ?>
                                                <span style="font-weight: bold; font-size: 1.1rem; color: #dc2626;">- $<?php echo number_format($ingreso_usd, 2); ?></span><br>
                                                <small style="color: #ef4444; font-weight: bold;">- <?php echo number_format($ingreso_bs, 2, ',', '.'); ?> Bs</small>
                                            <?php elseif ($es_ingreso): ?>
                                                <span style="font-weight: bold; font-size: 1.1rem; color: #065f46;">+ $<?php echo number_format($ingreso_usd, 2); ?></span><br>
                                                <small style="color: #10b981; font-weight: bold;">+ <?php echo number_format($ingreso_bs, 2, ',', '.'); ?> Bs</small>
                                            <?php elseif ($es_abono && $metodo_limpio == 'descuento'): ?>
                                                <span style="font-weight: bold; font-size: 1.1rem; color: #7e22ce;">+ $<?php echo number_format($ingreso_usd, 2); ?></span><br>
                                                <small style="color: #94a3b8;">(No suma a caja)</small>
                                            <?php elseif ($ingreso_usd == 0 && $ingreso_bs == 0): ?>
                                                <span style="font-weight: bold; font-size: 1.1rem; color: #94a3b8;">$0.00</span><br>
                                                <small style="color: #94a3b8;">(Fiado Sin Abono)</small>
                                            <?php else: ?>
                                                <?php if ($es_moneda_bs && $metodo_limpio != 'mixto' && $metodo_limpio != 'credito_mixto'): ?>
                                                    <span style="font-weight: bold; font-size: 1.1rem; color: #1e3a8a;">+ <?php echo number_format($ingreso_bs, 2, ',', '.'); ?> Bs</span><br>
                                                    <small style="color: #64748b; font-weight: bold;">Ref: $<?php echo number_format($ingreso_usd, 2); ?></small>
                                                <?php else: ?>
                                                    <span style="font-weight: bold; font-size: 1.1rem; color: #065f46;">+ $<?php echo number_format($ingreso_usd, 2); ?></span><br>
                                                    <small style="color: #64748b; font-weight: bold;">+ <?php echo number_format($ingreso_bs, 2, ',', '.'); ?> Bs</small>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr><td colspan="6" style="text-align: center; padding: 2rem;">No se encontraron movimientos registrados.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </main>

    <?php if ($es_admin): ?>
    <!-- Modal Gestionar Conceptos de Gastos -->
    <div id="modalGestionarConceptos" class="modal-overlay" style="z-index: 1100; <?php echo isset($_GET['conceptos']) ? 'display: flex;' : ''; ?>">
        <div class="modal-caja" style="border-top: 5px solid #475569; max-width: 500px;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.8rem;">
                <h2 style="margin: 0; font-size: 1.25rem;">🏷️ Conceptos de Gastos</h2>
                <button type="button" onclick="document.getElementById('modalGestionarConceptos').style.display='none'" style="background: none; border: none; font-size: 1.2rem; cursor: pointer;">✖</button>
            </div>
            <div style="max-height: 360px; overflow-y: auto; border: 1px solid #e2e8f0; border-radius: 6px;">
                <?php if (!empty($lista_tipos_gastos)): ?>
                    <table style="width: 100%; border-collapse: collapse; font-size: 0.9rem;">
                        <thead><tr style="background: #f8fafc; border-bottom: 1px solid #e2e8f0;"><th style="text-align: left; padding: 0.6rem;">Categoría</th><th style="text-align: left; padding: 0.6rem;">Concepto</th><th style="text-align: center; padding: 0.6rem;">Borrar</th></tr></thead>
                        <tbody>
                            <?php foreach ($lista_tipos_gastos as $tg): ?>
                                <tr style="border-bottom: 1px solid #f1f5f9;">
                                    <td style="padding: 0.6rem; color: #64748b; font-size: 0.82rem; font-weight: bold;"><?php echo htmlspecialchars($tg['categoria']); ?></td>
                                    <td style="padding: 0.6rem; font-weight: bold;"><?php echo htmlspecialchars($tg['nombre']); ?></td>
                                    <td style="padding: 0.6rem; text-align: center;"><a href="<?php echo $_SERVER['PHP_SELF']; ?>?eliminar_tipo_gasto=<?php echo intval($tg['id']); ?>" onclick="return confirm('¿Eliminar concepto?')" style="padding: 0.25rem 0.5rem; background: #ef4444; color: white; text-decoration: none; border-radius: 4px; font-size: 0.8rem;">🗑️</a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else: ?><p style="text-align: center; color: #64748b; padding: 1.5rem; margin: 0;">Aún no hay conceptos registrados.</p><?php endif; ?>
            </div>
            <div style="display: flex; justify-content: flex-end; margin-top: 1rem;">
                <button type="button" onclick="document.getElementById('modalGestionarConceptos').style.display='none'" style="padding: 0.7rem 1.5rem; border: none; border-radius: 5px; background: #e2e8f0; cursor: pointer; font-weight: bold;">Cerrar</button>
            </div>
        </div>
    </div>

    <!-- Modal Editar Pago Venta -->
    <div id="modalEditarVenta" class="modal-overlay">
        <div class="modal-caja" style="border-top: 5px solid #f59e0b;">
            <h2 style="margin-bottom: 0.5rem;">✏️ Corregir Método de Pago</h2>
            <form action="acciones_venta.php" method="POST">
                <input type="hidden" name="accion" value="editar_pago">
                <input type="hidden" name="venta_id" id="edit_venta_id">
                <input type="hidden" name="venta_tasa" id="edit_venta_tasa">
                <input type="hidden" name="venta_total_req" id="edit_venta_total_req">
                <div style="background: #f8fafc; padding: 0.8rem; border-radius: 6px; border: 1px solid #e2e8f0; margin-bottom: 1rem; text-align: center;">
                    <span style="font-size: 0.85rem; color: #64748b; font-weight: bold;">MONTO A JUSTIFICAR:</span><br>
                    <span id="label_monto_requerido" style="font-size: 1.3rem; font-weight: bold; color: #1e3a8a;">0.00 Bs</span>
                </div>
                <div style="margin-bottom: 1rem;">
                    <label style="display:block; margin-bottom: 0.5rem; font-weight: bold; font-size: 0.9rem;">Método de Pago</label>
                    <select name="metodo_pago" id="edit_venta_metodo" onchange="togglePanelesEdicion()" required style="width: 100%; padding: 0.8rem; border: 1px solid var(--borde); border-radius: 5px;">
                        <option value="efectivo_usd">💵 Efectivo USD</option>
                        <option value="efectivo_bs">💵 Efectivo BS</option>
                        <option value="pago_movil">📱 Pago Móvil</option>
                        <option value="punto_venta">💳 Punto de Venta</option>
                        <option value="biopago">👆 Biopago</option>
                        <option value="otro">💳 Otros (Zelle/Bofa/Etc)</option>
                        <option value="mixto" style="font-weight: bold; color: #8b5cf6;">🔄 Pago Mixto</option>
                    </select>
                </div>
                <div id="panel_edicion_normal">
                    <div style="margin-bottom: 1.2rem;"><label style="display:block; margin-bottom: 0.4rem; font-weight: bold; font-size: 0.9rem;">N° de Referencia</label><input type="text" name="referencia" id="edit_venta_referencia" style="width: 100%; padding: 0.8rem; border: 1px solid var(--borde); border-radius: 5px; box-sizing: border-box;"></div>
                </div>
                <div id="panel_edicion_mixta" style="display: none; background: #f0fdf4; padding: 1rem; border-radius: 6px; border: 1px solid #bbf7d0; margin-bottom: 1.5rem;">
                    <div class="fila-mixta"><label>💵 Efectivo ($):</label><input type="number" step="0.01" name="mix_usd" id="edit_mix_usd" class="input-edicion-mixta" placeholder="0.00"></div>
                    <div class="fila-mixta"><label>💵 Efectivo (Bs):</label><input type="number" step="0.01" name="mix_efec_bs" id="edit_mix_efec_bs" class="input-edicion-mixta" placeholder="0.00"></div>
                    <div class="fila-mixta"><label>📱 Pago Móvil (Bs):</label><input type="number" step="0.01" name="mix_pm_bs" id="edit_mix_pm_bs" class="input-edicion-mixta" placeholder="0.00"></div>
                    <div class="fila-mixta"><label>💳 P. Venta (Bs):</label><input type="number" step="0.01" name="mix_pv_bs" id="edit_mix_pv_bs" class="input-edicion-mixta" placeholder="0.00"></div>
                    <div class="fila-mixta"><label>👆 Biopago (Bs):</label><input type="number" step="0.01" name="mix_bp_bs" id="edit_mix_bp_bs" class="input-edicion-mixta" placeholder="0.00"></div>
                    <div style="display: flex; gap: 0.5rem; margin-bottom: 0.5rem; align-items: center;">
                        <label style="font-weight: bold; font-size: 0.85rem; width: 45%;">💳 Otro ($):</label>
                        <input type="number" step="0.01" name="mix_otro_usd" id="edit_mix_otro_usd" class="input-edicion-mixta" placeholder="0.00" style="width: 25%; padding: 0.4rem;">
                        <input type="text" name="mix_otro_detalle" id="edit_mix_otro_detalle" placeholder="Ej: Zelle" style="width: 30%; padding: 0.4rem;">
                    </div>
                    <div style="margin-top: 0.8rem; padding-top: 0.5rem; border-top: 1px dashed #4ade80; display: flex; justify-content: space-between; font-weight: bold; font-size: 0.9rem;">
                        <span>Calculado: <span id="edit_mix_total_calculado">0.00 Bs</span></span>
                        <span id="edit_mix_diferencia">Falta: 0.00 Bs</span>
                    </div>
                </div>
                <div style="display: flex; gap: 1rem; justify-content: flex-end;">
                    <button type="button" onclick="document.getElementById('modalEditarVenta').style.display='none'" style="padding: 0.8rem 1.5rem; border: none; border-radius: 5px; background: #e2e8f0; cursor: pointer; font-weight: bold;">Cancelar</button>
                    <button type="submit" id="btn_guardar_edicion" class="btn-login" style="margin: 0; padding: 0.8rem 1.5rem; background: #f59e0b;">Guardar Cambios</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <!-- Modal Ingreso Fondo de Caja -->
    <div id="modalIngreso" class="modal-overlay">
        <div class="modal-caja" style="border-top: 5px solid #10b981;">
            <h2 style="margin-bottom: 1rem;">💰 Ingresar Fondo de Caja</h2>
            <form action="<?php echo $_SERVER['PHP_SELF']; ?>" method="POST">
                <input type="hidden" name="nuevo_ingreso" value="1">
                <div style="margin-bottom: 1rem;"><label style="display:block; margin-bottom: 0.5rem; font-weight: bold;">Concepto</label><input type="text" name="descripcion" value="Dinero de inicio (Fondo de caja)" required style="width: 100%; padding: 0.8rem; border: 1px solid var(--borde); border-radius: 5px; box-sizing: border-box;"></div>
                <div style="margin-bottom: 1rem;">
                    <label style="display:block; margin-bottom: 0.5rem; font-weight: bold;">¿En qué formato entró?</label>
                    <select name="metodo_pago" required style="width: 100%; padding: 0.8rem; border: 1px solid var(--borde); border-radius: 5px;">
                        <option value="efectivo_bs">💵 Efectivo BS</option>
                        <option value="efectivo_usd">💵 Efectivo USD</option>
                        <option value="pago_movil">📱 Pago Móvil</option>
                        <option value="transferencia_bs">🏦 Transferencia BS</option>
                        <option value="punto_venta">💳 Punto de Venta</option>
                    </select>
                </div>
                <div style="margin-bottom: 1.5rem;"><label style="display:block; margin-bottom: 0.5rem; font-weight: bold;">Monto a Sumar</label><input type="number" step="0.01" name="monto" required style="width: 100%; padding: 0.8rem; border: 1px solid var(--borde); border-radius: 5px; box-sizing: border-box;"></div>
                <div style="display: flex; gap: 1rem; justify-content: flex-end;">
                    <button type="button" onclick="document.getElementById('modalIngreso').style.display='none'" style="padding: 0.8rem 1.5rem; border: none; border-radius: 5px; background: #e2e8f0; cursor: pointer; font-weight: bold;">Cancelar</button>
                    <button type="submit" class="btn-login" style="margin: 0; padding: 0.8rem 1.5rem; background: #10b981;">Añadir Dinero</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal Registrar Nuevo Gasto -->
    <div id="modalGasto" class="modal-overlay">
        <div class="modal-caja" style="border-top: 5px solid #ef4444;">
            <h2 style="margin-bottom: 1rem;">💸 Registrar Nuevo Gasto</h2>
            <form action="<?php echo $_SERVER['PHP_SELF']; ?>" method="POST">
                <input type="hidden" name="nuevo_gasto" value="1">
                <div style="margin-bottom: 0.9rem;">
                    <label style="display:block; margin-bottom: 0.4rem; font-weight: bold;">Categoría Principal</label>
                    <select name="categoria" id="nuevo_gasto_cat" onchange="actualizarSelectConceptos('nuevo')" required style="width: 100%; padding: 0.75rem; border: 1px solid var(--borde); border-radius: 5px; background: white;">
                        <?php foreach ($categorias_guardadas as $cg): ?><option value="<?php echo htmlspecialchars($cg); ?>"><?php echo htmlspecialchars($cg); ?></option><?php endforeach; ?>
                        <option value="__nueva__" style="font-weight:bold; color:#0284c7;">➕ Crear nueva categoría...</option>
                    </select>
                    <input type="text" name="categoria_nueva" id="nuevo_gasto_cat_nueva" placeholder="Escribe la nueva categoría..." style="display: none; margin-top: 0.5rem; width: 100%; padding: 0.75rem; border: 1px solid #3b82f6; border-radius: 5px; box-sizing: border-box;">
                </div>
                <div style="margin-bottom: 0.9rem;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.4rem;">
                        <label style="font-weight: bold; margin: 0;">Tipo / Concepto</label>
                        <?php if ($es_admin): ?><button type="button" onclick="document.getElementById('modalGestionarConceptos').style.display='flex'" style="background: none; border: none; color: #3b82f6; font-size: 0.8rem; font-weight: bold; cursor: pointer;">⚙️ Gestionar lista</button><?php endif; ?>
                    </div>
                    <select name="subcategoria_select" id="nuevo_gasto_sub" onchange="toggleInputNuevoConcepto('nuevo')" required style="width: 100%; padding: 0.75rem; border: 1px solid var(--borde); border-radius: 5px; background: white;"></select>
                    <input type="text" name="subcategoria_nueva" id="nuevo_gasto_sub_nueva" placeholder="Ej: Electricidad, Flete..." style="display: none; margin-top: 0.5rem; width: 100%; padding: 0.75rem; border: 1px solid #10b981; border-radius: 5px; box-sizing: border-box;">
                </div>
                <div style="margin-bottom: 0.9rem;"><label style="display:block; margin-bottom: 0.4rem; font-weight: bold;">Nota / Detalle (Opcional)</label><input type="text" name="descripcion" style="width: 100%; padding: 0.75rem; border: 1px solid var(--borde); border-radius: 5px; box-sizing: border-box;"></div>
                <div style="margin-bottom: 0.9rem;">
                    <label style="display:block; margin-bottom: 0.4rem; font-weight: bold;">¿De dónde salió el dinero?</label>
                    <select name="metodo_pago" id="nuevo_metodo" onchange="toggleTasaGasto('nuevo')" required style="width: 100%; padding: 0.75rem; border: 1px solid var(--borde); border-radius: 5px;">
                        <option value="efectivo_usd">💵 Efectivo USD</option>
                        <option value="efectivo_bs">💵 Efectivo BS</option>
                        <option value="pago_movil">📱 Pago Móvil</option>
                        <option value="transferencia_bs">🏦 Transferencia BS</option>
                        <option value="punto_venta">💳 Punto de Venta</option>
                        <option value="biopago">👆 Biopago</option>
                        <option value="otro">💳 Otros / Zelle</option>
                    </select>
                </div>
                <div id="nuevo_caja_tasa" class="caja-tasa-gasto">
                    <label>💱 Tasa para calcular este gasto en Bs</label>
                    <select name="tipo_tasa" id="nuevo_tipo_tasa" onchange="cambiarTipoTasaGasto('nuevo')" style="width: 100%; padding: 0.6rem; border: 1px solid #93c5fd; border-radius: 5px; background: white; margin-bottom: 0.5rem;">
                        <option value="bcv">🏛️ Tasa BCV (<?php echo number_format($tasa_actual, 2, ',', '.'); ?> Bs)</option>
                        <option value="manual">✏️ Tasa manual</option>
                    </select>
                    <div id="nuevo_div_tasa_manual" style="display: none;"><input type="number" step="0.01" min="0.01" name="tasa_aplicada" id="nuevo_tasa_aplicada" value="<?php echo number_format($tasa_actual, 2, '.', ''); ?>" oninput="actualizarPreviewGasto('nuevo')" style="width: 100%; padding: 0.6rem; border: 1px solid #3b82f6; border-radius: 5px; box-sizing: border-box; font-weight: bold;"></div>
                    <div id="nuevo_preview_usd" style="margin-top: 0.45rem; font-size: 0.85rem; color: #1e40af; font-weight: bold;">Equivalente: $0.00</div>
                </div>
                <div style="margin-bottom: 1.5rem;"><label style="display:block; margin-bottom: 0.4rem; font-weight: bold;">Monto a descontar</label><input type="number" step="0.01" name="monto" id="nuevo_monto" oninput="actualizarPreviewGasto('nuevo')" required style="width: 100%; padding: 0.75rem; border: 1px solid var(--borde); border-radius: 5px; box-sizing: border-box;"></div>
                <div style="display: flex; gap: 1rem; justify-content: flex-end;">
                    <button type="button" onclick="document.getElementById('modalGasto').style.display='none'" style="padding: 0.8rem 1.5rem; border: none; border-radius: 5px; background: #e2e8f0; cursor: pointer; font-weight: bold;">Cancelar</button>
                    <button type="submit" class="btn-login" style="margin: 0; padding: 0.8rem 1.5rem; background: #ef4444;">Guardar</button>
                </div>
            </form>
        </div>
    </div>

    <?php if ($es_admin): ?>
    <!-- Modal Editar Gasto -->
    <div id="modalEditarGasto" class="modal-overlay">
        <div class="modal-caja" style="border-top: 5px solid #3b82f6;">
            <h2 style="margin-bottom: 1rem;">✏️ Editar Gasto</h2>
            <form action="<?php echo $_SERVER['PHP_SELF']; ?>" method="POST">
                <input type="hidden" name="editar_gasto_local" value="1">
                <input type="hidden" name="gasto_id" id="edit_id">
                <div style="margin-bottom: 0.9rem;">
                    <label style="display:block; margin-bottom: 0.4rem; font-weight: bold;">Categoría Principal</label>
                    <select name="categoria" id="edit_gasto_cat" onchange="actualizarSelectConceptos('edit')" required style="width: 100%; padding: 0.75rem; border: 1px solid var(--borde); border-radius: 5px; background: white;">
                        <?php foreach ($categorias_guardadas as $cg): ?><option value="<?php echo htmlspecialchars($cg); ?>"><?php echo htmlspecialchars($cg); ?></option><?php endforeach; ?>
                        <option value="__nueva__">➕ Crear nueva categoría...</option>
                    </select>
                    <input type="text" name="categoria_nueva" id="edit_gasto_cat_nueva" style="display: none; margin-top: 0.5rem; width: 100%; padding: 0.75rem; border: 1px solid #3b82f6; border-radius: 5px; box-sizing: border-box;">
                </div>
                <div style="margin-bottom: 0.9rem;">
                    <label style="display:block; margin-bottom: 0.4rem; font-weight: bold;">Tipo / Concepto</label>
                    <select name="subcategoria_select" id="edit_gasto_sub" onchange="toggleInputNuevoConcepto('edit')" required style="width: 100%; padding: 0.75rem; border: 1px solid var(--borde); border-radius: 5px; background: white;"></select>
                    <input type="text" name="subcategoria_nueva" id="edit_gasto_sub_nueva" style="display: none; margin-top: 0.5rem; width: 100%; padding: 0.75rem; border: 1px solid #10b981; border-radius: 5px; box-sizing: border-box;">
                </div>
                <div style="margin-bottom: 0.9rem;"><label style="display:block; margin-bottom: 0.4rem; font-weight: bold;">Nota / Detalle</label><input type="text" name="descripcion" id="edit_descripcion" style="width: 100%; padding: 0.75rem; border: 1px solid var(--borde); border-radius: 5px; box-sizing: border-box;"></div>
                <div style="margin-bottom: 0.9rem;">
                    <label style="display:block; margin-bottom: 0.4rem; font-weight: bold;">¿De dónde salió el dinero?</label>
                    <select name="metodo_pago" id="edit_metodo" onchange="toggleTasaGasto('edit')" required style="width: 100%; padding: 0.75rem; border: 1px solid var(--borde); border-radius: 5px;">
                        <option value="efectivo_usd">💵 Efectivo USD</option>
                        <option value="efectivo_bs">💵 Efectivo BS</option>
                        <option value="pago_movil">📱 Pago Móvil</option>
                        <option value="transferencia_bs">🏦 Transferencia BS</option>
                        <option value="punto_venta">💳 Punto de Venta</option>
                        <option value="biopago">👆 Biopago</option>
                        <option value="otro">💳 Otros / Zelle</option>
                    </select>
                </div>
                <div id="edit_caja_tasa" class="caja-tasa-gasto">
                    <label>💱 Tasa para calcular este gasto en Bs</label>
                    <select name="tipo_tasa" id="edit_tipo_tasa" onchange="cambiarTipoTasaGasto('edit')" style="width: 100%; padding: 0.6rem; border: 1px solid #93c5fd; border-radius: 5px; background: white; margin-bottom: 0.5rem;">
                        <option value="bcv">🏛️ Tasa BCV (<?php echo number_format($tasa_actual, 2, ',', '.'); ?> Bs)</option>
                        <option value="manual">✏️ Tasa manual</option>
                    </select>
                    <div id="edit_div_tasa_manual" style="display: none;"><input type="number" step="0.01" min="0.01" name="tasa_aplicada" id="edit_tasa_aplicada" value="<?php echo number_format($tasa_actual, 2, '.', ''); ?>" oninput="actualizarPreviewGasto('edit')" style="width: 100%; padding: 0.6rem; border: 1px solid #3b82f6; border-radius: 5px; box-sizing: border-box; font-weight: bold;"></div>
                    <div id="edit_preview_usd" style="margin-top: 0.45rem; font-size: 0.85rem; color: #1e40af; font-weight: bold;">Equivalente: $0.00</div>
                </div>
                <div style="margin-bottom: 1.5rem;"><label style="display:block; margin-bottom: 0.4rem; font-weight: bold;">Monto Corregido</label><input type="number" step="0.01" name="monto" id="edit_monto" oninput="actualizarPreviewGasto('edit')" required style="width: 100%; padding: 0.75rem; border: 1px solid var(--borde); border-radius: 5px; box-sizing: border-box;"></div>
                <div style="display: flex; gap: 1rem; justify-content: flex-end;">
                    <button type="button" onclick="document.getElementById('modalEditarGasto').style.display='none'" style="padding: 0.8rem 1.5rem; border: none; border-radius: 5px; background: #e2e8f0; cursor: pointer; font-weight: bold;">Cancelar</button>
                    <button type="submit" class="btn-login" style="margin: 0; padding: 0.8rem 1.5rem; background: #3b82f6;">Actualizar Gasto</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <!-- TICKET DE IMPRESIÓN 1: CUADRE TÉRMICO 80MM -->
    <div id="ticket-print">
        <h2><?php echo htmlspecialchars($nombre_negocio); ?></h2>
        <h3>REPORTE DE CAJA</h3>
        <p class="ticket-text-center">Impresión: <?php echo date('d/m/Y h:i A'); ?></p>
        <p class="ticket-text-center">Desde: <?php echo date('d/m/y', strtotime($filtro_inicio)) . ' ' . $hora_inicio; ?></p>
        <p class="ticket-text-center">Hasta: <?php echo date('d/m/y', strtotime($filtro_fin)) . ' ' . $hora_fin; ?></p>
        <div class="ticket-divider"></div>
        <p class="ticket-bold">RESUMEN DE OPERACIONES</p>
        <div class="ticket-flex"><span>Fondo de Caja (Inicio):</span><span>+$<?php echo number_format($total_ingresos_extra_usd, 2); ?></span></div>
        <div class="ticket-flex"><span>Ventas Contado:</span><span>$<?php echo number_format($t_ventas_usd, 2); ?></span></div>
        <div class="ticket-flex"><span>Abonos Créditos:</span><span>$<?php echo number_format($t_abonos_usd, 2); ?></span></div>
        <div class="ticket-flex"><span>Gastos Extra:</span><span>-$<?php echo number_format($total_gastos_usd, 2); ?></span></div>
        <div class="ticket-flex"><span>Pagos Proveedores:</span><span>-$<?php echo number_format($total_pagos_prov_usd, 2); ?></span></div>
        <div class="ticket-divider"></div>

        <?php if (!empty($resumen_gastos)): ?>
            <p class="ticket-bold" style="margin-top: 6px;">DETALLE DE GASTOS</p>
            <?php foreach ($resumen_gastos as $cat_nombre => $cat_datos): ?>
                <div class="ticket-bold" style="margin-top: 5px; font-size: 12px;">
                    <?php echo htmlspecialchars(mb_strtoupper($cat_nombre, 'UTF-8')); ?> ($<?php echo number_format($cat_datos['total_usd'], 2); ?>)
                </div>
                <?php foreach ($cat_datos['items'] as $sub_datos): ?>
                    <div class="ticket-flex" style="font-size: 12px;">
                        <span>- <?php echo htmlspecialchars($sub_datos['label']); ?> (<?php echo $sub_datos['veces']; ?>)</span>
                        <span>$<?php echo number_format($sub_datos['usd'], 2); ?></span>
                    </div>
                <?php endforeach; ?>
            <?php endforeach; ?>
            <div class="ticket-divider"></div>
        <?php endif; ?>

        <p class="ticket-bold" style="margin-top: 10px;">DESGLOSE POR CAJA / MÉTODO</p>
        <table class="ticket-table">
            <?php foreach($caja as $key => $datos): if($datos['usd'] != 0 || $datos['bs'] != 0 || $datos['in_usd'] > 0 || $datos['out_usd'] > 0): ?>
                <tr>
                    <td>
                        <?php echo $datos['nombre']; ?><br>
                        <span style="font-size: 11px;">
                            <?php if($datos['tipo'] == 'bs'): ?>
                                In:+<?php echo number_format($datos['in_bs'], 2, ',', '.'); ?> Out:-<?php echo number_format($datos['out_bs'], 2, ',', '.'); ?>
                            <?php else: ?>
                                In:+$<?php echo number_format($datos['in_usd'], 2); ?> Out:-$<?php echo number_format($datos['out_usd'], 2); ?>
                            <?php endif; ?>
                        </span>
                    </td>
                    <td><?php echo ($datos['tipo'] == 'bs') ? number_format($datos['bs'], 2, ',', '.') . ' Bs' : '$' . number_format($datos['usd'], 2); ?></td>
                </tr>
            <?php endif; endforeach; ?>
        </table>
        <div class="ticket-divider"></div>
        <p class="ticket-bold" style="font-size: 14px; text-align: center; margin-top: 10px;">TOTAL NETO EN CAJA</p>
        <div class="ticket-flex ticket-bold" style="font-size: 14px;"><span>BOLÍVARES:</span><span><?php echo number_format($suma_total_bolivares, 2, ',', '.'); ?> Bs</span></div>
        <div class="ticket-flex" style="font-size: 11px;"><span>(In:+<?php echo number_format($suma_in_bolivares, 2, ',', '.'); ?> / Out:-<?php echo number_format($suma_out_bolivares, 2, ',', '.'); ?>)</span></div>
        <div class="ticket-flex ticket-bold" style="font-size: 14px; margin-top: 6px;"><span>DÓLARES:</span><span>$<?php echo number_format($suma_total_dolares, 2); ?></span></div>
        <div class="ticket-flex" style="font-size: 11px; margin-bottom: 10px;"><span>(In:+$<?php echo number_format($suma_in_dolares, 2); ?> / Out:-$<?php echo number_format($suma_out_dolares, 2); ?>)</span></div>
        <div class="ticket-flex ticket-bold" style="font-size: 14px; margin-bottom: 30px; color: #555;"><span>TRUEQUES (Especie):</span><span>$<?php echo number_format($suma_total_trueques, 2); ?></span></div>
        <div class="ticket-text-center" style="margin-top: 40px;">
            <p>_______________________</p><p>Firma Cajero</p>
            <p style="margin-top: 30px;">_______________________</p><p>Firma Gerente</p>
            <p style="font-size: 10px; margin-top: 20px;">Reporte Generado por Lia POS</p>
        </div>
    </div>

    <!-- REPORTE DE IMPRESIÓN 2: LISTADO DE TRANSACCIONES (HOJA CARTA) -->
    <div id="reporte-transacciones-print">
        <div class="rep-header">
            <h2><?php echo htmlspecialchars($nombre_negocio); ?></h2>
            <p><strong>REPORTE DETALLADO DE TRANSACCIONES Y RESULTADOS</strong></p>
            <p>Generado el: <?php echo date('d/m/Y h:i A'); ?> | Tasa BCV: <?php echo number_format($tasa_actual, 2, ',', '.'); ?> Bs</p>
        </div>
        <div class="rep-meta">
            <div><strong>Desde:</strong> <?php echo date('d/m/Y', strtotime($filtro_inicio)) . ' ' . $hora_inicio; ?></div>
            <div><strong>Hasta:</strong> <?php echo date('d/m/Y', strtotime($filtro_fin)) . ' ' . $hora_fin; ?></div>
            <div><strong>Vendedor:</strong> <?php echo htmlspecialchars($nombre_vendedor_filtro); ?></div>
            <div><strong>Registros:</strong> <?php echo count($movimientos); ?></div>
        </div>
        <table class="rep-tabla">
            <thead><tr><th>Ref / Tipo</th><th>Fecha / Hora</th><th>Usuario</th><th>Detalle</th><th>Método / Tasa</th><th style="text-align: right;">Monto</th></tr></thead>
            <tbody>
                <?php if (!empty($movimientos)): foreach ($movimientos as $mov):
                    $es_abono = ($mov['tipo_registro'] == 'abono'); $es_gasto = ($mov['tipo_registro'] == 'gasto');
                    $es_ingreso = ($mov['tipo_registro'] == 'ingreso_caja'); $es_prov = ($mov['tipo_registro'] == 'pago_proveedor');
                    $metodo_limpio = strtolower($mov['metodo_pago']);
                    if ($es_gasto || $es_ingreso || $es_prov) { $ingreso_usd = $mov['monto_usd_calc']; $ingreso_bs = $mov['monto_bs_calc']; }
                    elseif ($es_abono) { $ingreso_usd = $mov['abono_usd']; $ingreso_bs = $mov['abono_bs']; }
                    else {
                        $tasa = floatval($mov['tasa_aplicada'] > 0 ? $mov['tasa_aplicada'] : $tasa_actual);
                        if (strpos($metodo_limpio, 'credito_') === 0) { $ingreso_usd = $mov['abono_usd']; $ingreso_bs = $mov['abono_usd'] * $tasa; }
                        elseif ($metodo_limpio == 'credito') { $ingreso_usd = 0; $ingreso_bs = 0; }
                        else { $ingreso_usd = $mov['total_usd']; $ingreso_bs = $mov['total_bs']; }
                    }
                ?>
                    <tr>
                        <td><strong><?php echo $es_prov ? 'PAGO PROV.' : ($es_gasto ? 'GASTO' : ($es_ingreso ? 'FONDO' : ($es_abono ? 'ABONO' : '#' . str_pad($mov['ticket_id'], 5, '0', STR_PAD_LEFT)))); ?></strong></td>
                        <td><?php echo date('d/m/Y h:i A', strtotime($mov['fecha'])); ?></td>
                        <td><?php echo htmlspecialchars($mov['vendedor']); ?></td>
                        <td>
                            <?php echo ($es_gasto || $es_ingreso) ? htmlspecialchars($mov['descripcion']) : strip_tags($mov['detalle_productos'], '<br><strong>'); ?>
                            <?php if (!$es_gasto && !$es_ingreso && !$es_abono && !$es_prov && !empty($mov['observaciones'])): ?>
                                <br><em>Obs: <?php echo htmlspecialchars($mov['observaciones']); ?></em>
                            <?php endif; ?>
                        </td>
                        <td><?php echo strtoupper(str_replace('_', ' ', $mov['metodo_pago'])); ?></td>
                        <td class="num">
                            <?php if ($es_gasto || $es_prov): ?><strong>- $<?php echo number_format($ingreso_usd, 2); ?></strong><br>- <?php echo number_format($ingreso_bs, 2, ',', '.'); ?> Bs
                            <?php else: ?><strong>+ $<?php echo number_format($ingreso_usd, 2); ?></strong><br>+ <?php echo number_format($ingreso_bs, 2, ',', '.'); ?> Bs<?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; else: ?><tr><td colspan="6" style="text-align: center;">Sin transacciones.</td></tr><?php endif; ?>
            </tbody>
        </table>
        <div class="rep-resumen-grid">
            <div class="rep-box">
                <h4>Resumen de Operaciones</h4>
                <div class="rep-linea"><span>Fondo de Caja:</span><span>+$<?php echo number_format($total_ingresos_extra_usd, 2); ?></span></div>
                <div class="rep-linea"><span>Ventas Contado:</span><span>$<?php echo number_format($t_ventas_usd, 2); ?></span></div>
                <div class="rep-linea"><span>Abonos Créditos:</span><span>$<?php echo number_format($t_abonos_usd, 2); ?></span></div>
                <div class="rep-linea"><span>Total Gastos:</span><span>-$<?php echo number_format($total_gastos_usd, 2); ?></span></div>
                <div class="rep-linea"><span>Pagos a Proveedores:</span><span>-$<?php echo number_format($total_pagos_prov_usd, 2); ?></span></div>
                <div class="rep-linea total"><span>Ganancia Neta Estimada:</span><span>$<?php echo number_format($ganancia_neta_usd, 2); ?></span></div>
            </div>
            <div class="rep-box">
                <h4>Resultados Netos en Caja</h4>
                <?php foreach($caja as $datos): if($datos['usd'] != 0 || $datos['bs'] != 0 || $datos['in_usd'] > 0 || $datos['out_usd'] > 0): ?>
                    <div class="rep-linea">
                        <span><?php echo trim(preg_replace('/[^\p{L}\p{N}\s\/\.]/u', '', $datos['nombre'])); ?>:</span>
                        <span>
                            <?php if($datos['tipo'] == 'bs'): ?>
                                <?php echo number_format($datos['bs'], 2, ',', '.'); ?> Bs (In: +<?php echo number_format($datos['in_bs'], 2, ',', '.'); ?> / Out: -<?php echo number_format($datos['out_bs'], 2, ',', '.'); ?>)
                            <?php else: ?>
                                $<?php echo number_format($datos['usd'], 2); ?> (In: +$<?php echo number_format($datos['in_usd'], 2); ?> / Out: -$<?php echo number_format($datos['out_usd'], 2); ?>)
                            <?php endif; ?>
                        </span>
                    </div>
                <?php endif; endforeach; ?>
                <div class="rep-linea total"><span>TOTAL BOLÍVARES (NETO):</span><span><?php echo number_format($suma_total_bolivares, 2, ',', '.'); ?> Bs</span></div>
                <div class="rep-linea total"><span>TOTAL DÓLARES (NETO):</span><span>$<?php echo number_format($suma_total_dolares, 2); ?></span></div>
            </div>
        </div>
        <div class="rep-firmas"><div>Firma Responsable / Cajero</div><div>Firma Administración / Gerencia</div></div>
    </div>

    <script>
        const mapaConceptosGastos = <?php echo json_encode($mapa_conceptos, JSON_UNESCAPED_UNICODE); ?>;
        const tasaBcvNegocio = <?php echo json_encode(floatval($tasa_actual)); ?>;

        function filtrarFlujoTabla(tipo, boton) {
            document.querySelectorAll('.btn-pill').forEach(b => b.classList.remove('activo'));
            if (boton) boton.classList.add('activo');

            const filas = document.querySelectorAll('#tabla-movimientos tbody tr.fila-mov');
            let visibles = 0;

            filas.forEach(fila => {
                const flujos = (fila.getAttribute('data-flujos') || '').split(' ').filter(Boolean);
                const mostrar = (tipo === 'todos') || flujos.includes(tipo);
                fila.style.display = mostrar ? '' : 'none';
                if (mostrar) visibles++;
            });

            const contador = document.getElementById('contador-flujo-tabla');
            if (contador) contador.innerText = `Mostrando ${visibles} registro${visibles === 1 ? '' : 's'}`;
        }

        function imprimirCuadre() {
            document.getElementById('estilo-pagina-print').innerHTML = '@page { margin: 0mm; size: 80mm 297mm; }';
            document.body.classList.remove('print-transacciones');
            document.body.classList.add('print-cuadre');
            window.print();
        }
        function imprimirTransacciones() {
            document.getElementById('estilo-pagina-print').innerHTML = '@page { margin: 10mm; size: letter portrait; }';
            document.body.classList.remove('print-cuadre');
            document.body.classList.add('print-transacciones');
            window.print();
        }
        window.onafterprint = function() {
            document.body.classList.remove('print-transacciones', 'print-cuadre');
        };

        function esMetodoBolivares(metodo) {
            const m = (metodo || '').toLowerCase();
            return m.includes('bs') || m.includes('movil') || m.includes('biopago') || m.includes('punto');
        }
        function toggleTasaGasto(prefijo) {
            const selMetodo = document.getElementById(prefijo + '_metodo');
            const cajaTasa = document.getElementById(prefijo + '_caja_tasa');
            if (!selMetodo || !cajaTasa) return;
            if (esMetodoBolivares(selMetodo.value)) { cajaTasa.style.display = 'block'; cambiarTipoTasaGasto(prefijo); }
            else { cajaTasa.style.display = 'none'; }
        }
        function cambiarTipoTasaGasto(prefijo) {
            const selTipo = document.getElementById(prefijo + '_tipo_tasa');
            const divManual = document.getElementById(prefijo + '_div_tasa_manual');
            const inpTasa = document.getElementById(prefijo + '_tasa_aplicada');
            if (selTipo.value === 'manual') { divManual.style.display = 'block'; inpTasa.required = true; }
            else { divManual.style.display = 'none'; inpTasa.required = false; inpTasa.value = tasaBcvNegocio.toFixed(2); }
            actualizarPreviewGasto(prefijo);
        }
        function actualizarPreviewGasto(prefijo) {
            const selMetodo = document.getElementById(prefijo + '_metodo');
            const selTipo = document.getElementById(prefijo + '_tipo_tasa');
            const inpTasa = document.getElementById(prefijo + '_tasa_aplicada');
            const inpMonto = document.getElementById(prefijo + '_monto');
            const lblPreview = document.getElementById(prefijo + '_preview_usd');
            if (!selMetodo || !lblPreview || !esMetodoBolivares(selMetodo.value)) return;
            const monto = parseFloat(inpMonto ? inpMonto.value : 0) || 0;
            const tasa = (selTipo && selTipo.value === 'manual') ? (parseFloat(inpTasa ? inpTasa.value : 0) || 0) : tasaBcvNegocio;
            lblPreview.innerText = (monto > 0 && tasa > 0) ? 'Equivalente: $' + (monto / tasa).toFixed(2) : 'Equivalente: $0.00';
        }
        function actualizarSelectConceptos(prefijo, valorPre = '') {
            const selCat = document.getElementById(prefijo + '_gasto_cat');
            const inpCatNueva = document.getElementById(prefijo + '_gasto_cat_nueva');
            const selSub = document.getElementById(prefijo + '_gasto_sub');
            const inpSubNueva = document.getElementById(prefijo + '_gasto_sub_nueva');
            if (!selCat || !selSub) return;
            const catVal = selCat.value;
            inpCatNueva.style.display = (catVal === '__nueva__') ? 'block' : 'none';
            inpCatNueva.required = (catVal === '__nueva__');
            const lista = mapaConceptosGastos[catVal] || [];
            selSub.innerHTML = '';
            lista.forEach(item => { const o = document.createElement('option'); o.value = item; o.textContent = item; selSub.appendChild(o); });
            const oN = document.createElement('option'); oN.value = '__nuevo__'; oN.textContent = '➕ Registrar nuevo concepto...'; selSub.appendChild(oN);
            if (valorPre && lista.includes(valorPre)) selSub.value = valorPre;
            else if (valorPre) { selSub.value = '__nuevo__'; inpSubNueva.value = valorPre; }
            else selSub.value = (lista.length > 0) ? lista[0] : '__nuevo__';
            toggleInputNuevoConcepto(prefijo);
        }
        function toggleInputNuevoConcepto(prefijo) {
            const selSub = document.getElementById(prefijo + '_gasto_sub');
            const inpSubNueva = document.getElementById(prefijo + '_gasto_sub_nueva');
            inpSubNueva.style.display = (selSub.value === '__nuevo__') ? 'block' : 'none';
            inpSubNueva.required = (selSub.value === '__nuevo__');
        }
        function abrirModalNuevoGasto() {
            actualizarSelectConceptos('nuevo');
            document.getElementById('nuevo_tipo_tasa').value = 'bcv';
            document.getElementById('nuevo_tasa_aplicada').value = tasaBcvNegocio.toFixed(2);
            document.getElementById('nuevo_monto').value = '';
            toggleTasaGasto('nuevo');
            document.getElementById('modalGasto').style.display = 'flex';
        }
        function abrirEditarGasto(datos) {
            document.getElementById('edit_id').value = datos.id;
            const selCat = document.getElementById('edit_gasto_cat');
            const catVal = datos.categoria || 'Materia Prima';
            if (Array.from(selCat.options).some(o => o.value === catVal)) selCat.value = catVal;
            else { selCat.value = '__nueva__'; document.getElementById('edit_gasto_cat_nueva').value = catVal; }
            actualizarSelectConceptos('edit', datos.subcategoria || datos.descripcion || '');
            document.getElementById('edit_descripcion').value = datos.descripcion || '';
            document.getElementById('edit_monto').value = datos.monto;
            document.getElementById('edit_metodo').value = datos.metodo_pago;
            const tasaG = parseFloat(datos.tasa_aplicada || datos.tasa_usada_calc || tasaBcvNegocio);
            document.getElementById('edit_tipo_tasa').value = (Math.abs(tasaG - tasaBcvNegocio) > 0.01) ? 'manual' : 'bcv';
            document.getElementById('edit_tasa_aplicada').value = tasaG.toFixed(2);
            toggleTasaGasto('edit');
            actualizarPreviewGasto('edit');
            document.getElementById('modalEditarGasto').style.display = 'flex';
        }
        function abrirEditarVenta(mov) {
            document.getElementById('edit_venta_id').value = mov.ticket_id;
            document.getElementById('edit_venta_tasa').value = mov.tasa_aplicada;
            document.getElementById('edit_venta_referencia').value = mov.referencia || '';
            let tasa = parseFloat(mov.tasa_aplicada);
            let isCredito = mov.metodo_pago.toLowerCase().includes('credito');
            let montoUsd = isCredito ? parseFloat(mov.abono_usd) : parseFloat(mov.total_usd);
            let montoBsReq = Math.round((montoUsd * tasa) * 100) / 100;
            document.getElementById('edit_venta_total_req').value = montoBsReq;
            document.getElementById('label_monto_requerido').innerText = montoBsReq.toLocaleString('es-VE', {minimumFractionDigits:2}) + ' Bs ($' + montoUsd.toFixed(2) + ')';
            let met = mov.metodo_pago.toLowerCase().replace('credito_', '');
            let sel = document.getElementById('edit_venta_metodo');
            sel.value = Array.from(sel.options).some(o => o.value === met) ? met : (met.includes('otro') ? 'otro' : 'efectivo_usd');
            document.getElementById('edit_mix_usd').value = mov.mixto_usd > 0 ? mov.mixto_usd : '';
            document.getElementById('edit_mix_efec_bs').value = mov.mixto_efec_bs > 0 ? mov.mixto_efec_bs : '';
            document.getElementById('edit_mix_pm_bs').value = mov.mixto_pm_bs > 0 ? mov.mixto_pm_bs : '';
            document.getElementById('edit_mix_pv_bs').value = mov.mixto_pv_bs > 0 ? mov.mixto_pv_bs : '';
            document.getElementById('edit_mix_bp_bs').value = mov.mixto_bp_bs > 0 ? mov.mixto_bp_bs : '';
            document.getElementById('edit_mix_otro_usd').value = mov.mixto_otro_usd > 0 ? mov.mixto_otro_usd : '';
            document.getElementById('edit_mix_otro_detalle').value = mov.mixto_otro_detalle || '';
            togglePanelesEdicion();
            document.getElementById('modalEditarVenta').style.display = 'flex';
        }
        function togglePanelesEdicion() {
            const esMix = (document.getElementById('edit_venta_metodo').value === 'mixto');
            document.getElementById('panel_edicion_normal').style.display = esMix ? 'none' : 'block';
            document.getElementById('panel_edicion_mixta').style.display = esMix ? 'block' : 'none';
            if (esMix) calcularEdicionMixta();
            else { document.getElementById('btn_guardar_edicion').disabled = false; document.getElementById('btn_guardar_edicion').style.opacity = '1'; }
        }
        function calcularEdicionMixta() {
            if (document.getElementById('edit_venta_metodo').value !== 'mixto') return;
            const btn = document.getElementById('btn_guardar_edicion');
            const totalReqBs = parseFloat(document.getElementById('edit_venta_total_req').value);
            const tasa = parseFloat(document.getElementById('edit_venta_tasa').value);
            const leer = (id) => parseFloat(document.getElementById(id).value) || 0;
            const sumaBs = Math.round(((leer('edit_mix_usd') * tasa) + leer('edit_mix_efec_bs') + leer('edit_mix_pm_bs') + leer('edit_mix_pv_bs') + leer('edit_mix_bp_bs') + (leer('edit_mix_otro_usd') * tasa)) * 100) / 100;
            document.getElementById('edit_mix_total_calculado').innerText = sumaBs.toLocaleString('es-VE', {minimumFractionDigits:2}) + ' Bs';
            const dif = Math.round((totalReqBs - sumaBs) * 100) / 100;
            const lbl = document.getElementById('edit_mix_diferencia');
            if (Math.abs(dif) <= 0.5) { lbl.innerText = "¡Cuadre Exacto! ✅"; lbl.style.color = '#10b981'; btn.disabled = false; btn.style.opacity = '1'; }
            else { lbl.innerText = (dif > 0 ? "Falta: " : "Sobra: ") + Math.abs(dif).toLocaleString('es-VE', {minimumFractionDigits:2}) + " Bs"; lbl.style.color = '#ef4444'; btn.disabled = true; btn.style.opacity = '0.5'; }
        }
        document.querySelectorAll('.input-edicion-mixta').forEach(inp => inp.addEventListener('input', calcularEdicionMixta));

        new Chart(document.getElementById('graficaVentas').getContext('2d'), {
            type: 'line',
            data: { labels: <?php echo json_encode($meses_nombres); ?>, datasets: [{ label: 'Ingresos Mensuales (USD)', data: <?php echo json_encode($datos_ventas); ?>, borderColor: '#0284c7', backgroundColor: 'rgba(2, 132, 199, 0.1)', borderWidth: 3, pointBackgroundColor: '#10b981', pointRadius: 5, fill: true, tension: 0.3 }] },
            options: { responsive: true, plugins: { legend: { position: 'top' } } }
        });
    </script>
</body>
</html>