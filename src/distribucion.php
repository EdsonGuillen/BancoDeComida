<?php
session_start();
if (!isset($_SESSION['user_id']))     { header('Location: index.php'); exit; }
if ((int)$_SESSION['role_id'] !== 2) { header('Location: index.php?error=sin_permiso'); exit; }

require_once 'db.php';

$user_id  = $_SESSION['user_id'];
$mensaje  = '';
$tipo_msg = '';

// ============================================================
//  ALGORITMO DE ASIGNACION PROPORCIONAL POR PRIORIDAD
// ============================================================
function generarAsignacion($pdo) {
    $beneficiarios = $pdo->query("
        SELECT b.*, p.nombre AS prioridad_nombre, p.nivel AS prioridad_nivel
        FROM beneficiarios b
        JOIN prioridades p ON p.id = b.prioridad_id
        WHERE b.activo = 1
        ORDER BY p.nivel ASC, b.num_personas DESC
    ")->fetchAll(PDO::FETCH_ASSOC);

    if (empty($beneficiarios)) return [];

    $restr_raw = $pdo->query("
        SELECT br.beneficiario_id, rc.categoria
        FROM beneficiario_restricciones br
        JOIN restriccion_categorias rc ON rc.restriccion_id = br.restriccion_id
    ")->fetchAll(PDO::FETCH_ASSOC);

    $excluidas = [];
    foreach ($restr_raw as $r) {
        $excluidas[$r['beneficiario_id']][] = $r['categoria'];
    }

    $restr_nombres_raw = $pdo->query("
        SELECT br.beneficiario_id, rd.nombre
        FROM beneficiario_restricciones br
        JOIN restricciones_dieteticas rd ON rd.id = br.restriccion_id
    ")->fetchAll(PDO::FETCH_ASSOC);

    $restr_nombres = [];
    foreach ($restr_nombres_raw as $r) {
        $restr_nombres[$r['beneficiario_id']][] = $r['nombre'];
    }

    $inventario = $pdo->query("
        SELECT * FROM inventario
        WHERE cantidad > 0
        ORDER BY fecha_caducidad ASC, fecha_ingreso ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $asignacion = [];
    foreach ($beneficiarios as $b) {
        $asignacion[$b['id']] = [];
    }

    foreach ($inventario as $prod) {
        $stock = (float)$prod['cantidad'];
        if ($stock <= 0) continue;

        $elegibles = array_filter($beneficiarios, function($b) use ($prod, $excluidas) {
            return !in_array($prod['categoria'], $excluidas[$b['id']] ?? []);
        });

        if (empty($elegibles)) continue;

        $peso_total = array_sum(array_column($elegibles, 'num_personas'));
        if ($peso_total <= 0) continue;

        $por_persona    = $stock / $peso_total;
        $suma_asignada  = 0;
        $elegibles_list = array_values($elegibles);

        foreach ($elegibles_list as $idx => $b) {
            if ($idx === count($elegibles_list) - 1) {
                $cantidad = round($stock - $suma_asignada);
            } else {
                $cantidad = round($por_persona * $b['num_personas']);
            }
            if ($cantidad <= 0) continue;
            $asignacion[$b['id']][$prod['id']] = $cantidad;
            $suma_asignada += $cantidad;
        }
    }

    return [
        'beneficiarios' => $beneficiarios,
        'inventario'    => $inventario,
        'asignacion'    => $asignacion,
        'excluidas'     => $excluidas,
        'restr_nombres' => $restr_nombres,
    ];
}

// ============================================================
//  CONFIRMAR DISTRIBUCION
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'confirmar') {
    $notas     = trim($_POST['notas']    ?? '');
    $detalles  = $_POST['detalle']       ?? [];
    $sugeridos = $_POST['sugerido']      ?? [];

    if (empty($detalles)) {
        $_SESSION['flash_msg']  = 'No hay asignaciones para confirmar.';
        $_SESSION['flash_tipo'] = 'warning';
        header('Location: distribucion.php');
        exit;
    }

    // Totales por producto
    $totales = [];
    foreach ($detalles as $ben_id => $prods) {
        foreach ($prods as $inv_id => $qty) {
            $q = floatval($qty);
            if ($q > 0) $totales[$inv_id] = ($totales[$inv_id] ?? 0) + $q;
        }
    }

    // Verificar stock
    $errores = [];
    foreach ($totales as $inv_id => $total_asignado) {
        $s = $pdo->prepare("SELECT nombre, cantidad, unidad FROM inventario WHERE id=:id");
        $s->execute([':id' => $inv_id]);
        $prod = $s->fetch(PDO::FETCH_ASSOC);
        if ($prod && $total_asignado > (float)$prod['cantidad'] + 0.001) {
            $errores[] = '"'.$prod['nombre'].'": se asignan '.$total_asignado.' '.$prod['unidad'].' pero solo hay '.$prod['cantidad'];
        }
    }

    if (!empty($errores)) {
        $_SESSION['flash_msg']  = 'Stock insuficiente: ' . implode(' | ', $errores);
        $_SESSION['flash_tipo'] = 'danger';
        header('Location: distribucion.php');
        exit;
    }

    // Guardar nombres y unidades ANTES de descontar inventario
    $info_prod = [];
    foreach (array_keys($totales) as $inv_id) {
        $np = $pdo->prepare("SELECT nombre, unidad, categoria FROM inventario WHERE id=:id");
        $np->execute([':id' => $inv_id]);
        $row = $np->fetch(PDO::FETCH_ASSOC);
        $info_prod[$inv_id] = $row ?: ['nombre' => 'Producto #'.$inv_id, 'unidad' => '', 'categoria' => ''];
    }

    // Crear distribucion
    $pdo->prepare("INSERT INTO distribuciones (coordinador_id, estado, notas) VALUES (:uid,'confirmada',:n)")
        ->execute([':uid' => $user_id, ':n' => $notas]);
    $dist_id = $pdo->lastInsertId();

    $stmt_det = $pdo->prepare("
        INSERT INTO distribucion_detalles
            (distribucion_id, beneficiario_id, inventario_id,
             cantidad_sugerida, cantidad_final, ajustado_manual,
             producto_nombre, producto_unidad)
        VALUES (:did,:bid,:iid,:cs,:cf,:am,:pn,:pu)
    ");
    $stmt_upd = $pdo->prepare("UPDATE inventario SET cantidad = cantidad - :q WHERE id=:id");
    $stmt_log = $pdo->prepare("
        INSERT INTO inventario_log
            (inventario_id,operacion,cantidad_mov,cantidad_ant,cantidad_nueva,usuario_id,notas)
        SELECT :iid,'distribucion',:mov, cantidad+:mov2, cantidad, :uid,
               CONCAT('Dist #',:did,' Ben #',:bid)
        FROM inventario WHERE id=:iid2
    ");

    $resumen_final = [];
    $total_items   = 0;

    foreach ($detalles as $ben_id => $prods) {
        foreach ($prods as $inv_id => $cantidad_final) {
            $cf = floatval($cantidad_final);
            if ($cf <= 0) continue;

            $cs       = floatval($sugeridos[$ben_id][$inv_id] ?? $cf);
            $ajustado = abs($cf - $cs) > 0.001 ? 1 : 0;
            $pnombre  = $info_prod[$inv_id]['nombre'] ?? '';
            $punidad  = $info_prod[$inv_id]['unidad'] ?? '';

            $stmt_det->execute([
                ':did' => $dist_id, ':bid' => $ben_id, ':iid' => $inv_id,
                ':cs'  => $cs,      ':cf'  => $cf,     ':am'  => $ajustado,
                ':pn'  => $pnombre, ':pu'  => $punidad,
            ]);
            $stmt_upd->execute([':q' => $cf, ':id' => $inv_id]);
            $stmt_log->execute([
                ':iid'  => $inv_id, ':mov'  => $cf, ':mov2' => $cf,
                ':uid'  => $user_id, ':did'  => $dist_id,
                ':bid'  => $ben_id,  ':iid2' => $inv_id,
            ]);

            $resumen_final[$ben_id][] = [
                'inv_id'   => $inv_id,
                'cantidad' => $cf,
                'ajustado' => $ajustado,
                'nombre'   => $pnombre,
                'unidad'   => $punidad,
            ];
            $total_items++;
        }
    }

    // Marcar agotados sin eliminar (FK)
$pdo->exec("UPDATE inventario SET cantidad = 0 WHERE cantidad <= 0");

// Recalcular alertas de stock después del descuento
$pdo->exec("UPDATE inventario SET alerta_activa = CASE
    WHEN cantidad <= stock_minimo THEN 1
    ELSE 0
END");

    $_SESSION['dist_ok'] = [
        'id'            => $dist_id,
        'items'         => $total_items,
        'prods'         => count($totales),
        'resumen_final' => $resumen_final,
        'notas'         => $notas,
    ];
    header('Location: distribucion.php?confirmada=1');
    exit;
}

// Flash
if (isset($_SESSION['flash_msg'])) {
    $mensaje  = $_SESSION['flash_msg'];
    $tipo_msg = $_SESSION['flash_tipo'] ?? 'info';
    unset($_SESSION['flash_msg'], $_SESSION['flash_tipo']);
}

// Datos
$confirmada  = isset($_GET['confirmada']);
$resumen_ok  = $_SESSION['dist_ok'] ?? null;
if ($confirmada) unset($_SESSION['dist_ok']);

$data          = generarAsignacion($pdo);
$beneficiarios = $data['beneficiarios'] ?? [];
$inventario    = $data['inventario']    ?? [];
$asignacion    = $data['asignacion']    ?? [];
$excluidas     = $data['excluidas']     ?? [];
$restr_nombres = $data['restr_nombres'] ?? [];

// Datos para resumen desde BD si es necesario
$ben_map_resumen = [];
if ($confirmada && $resumen_ok) {
    $detalles_dist = $pdo->prepare("
        SELECT dd.*, b.nombre AS ben_nombre, b.tipo, b.num_personas,
               p.nombre AS prioridad_nombre, p.nivel AS prioridad_nivel,
               COALESCE(dd.producto_nombre, i.nombre, CONCAT('Producto #',dd.inventario_id)) AS prod_nombre,
               COALESCE(dd.producto_unidad, i.unidad, '') AS prod_unidad,
               dd.ajustado_manual
        FROM distribucion_detalles dd
        JOIN beneficiarios b ON b.id = dd.beneficiario_id
        JOIN prioridades p ON p.id = b.prioridad_id
        LEFT JOIN inventario i ON i.id = dd.inventario_id
        WHERE dd.distribucion_id = :did
        ORDER BY p.nivel ASC, b.nombre ASC, prod_nombre ASC
    ");
    $detalles_dist->execute([':did' => $resumen_ok['id']]);
    $resumen_bd = $detalles_dist->fetchAll(PDO::FETCH_ASSOC);

    foreach ($resumen_bd as $row) {
        $ben_map_resumen[$row['beneficiario_id']]['info'] = $row;
        $ben_map_resumen[$row['beneficiario_id']]['prods'][] = $row;
    }
}

$colores_prio  = ['1' => '#c0392b', '2' => '#e67e22', '3' => '#b8860b', '4' => '#27ae60'];
$etiqueta_prio = ['1' => 'CRITICA',  '2' => 'ALTA',    '3' => 'MEDIA',   '4' => 'ESTANDAR'];
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Asignacion de Alimentos - Banco de Comida</title>
<link href="https://fonts.googleapis.com/css2?family=DM+Serif+Display:ital@0;1&family=DM+Mono:wght@300;400;500&family=DM+Sans:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<style>
:root{
  --bg:#f5f2eb;--surface:#fff;--surface2:#f0ede4;
  --border:#ddd8cc;--border2:#ccc6b8;
  --ink:#1a1a14;--ink2:#5a5a4a;--ink3:#9a9a88;
  --green:#2d7a3a;--green-bg:#e8f5eb;
  --amber:#b86a00;--amber-bg:#fff3e0;
  --red:#c0392b;--red-bg:#fdecea;
  --blue:#1a5276;--blue-bg:#e8f1f8;
  --purple:#6b4c94;--purple-bg:#f3eeff;
  --p1:#c0392b;--p2:#e67e22;--p3:#b8860b;--p4:#27ae60;
}
*{margin:0;padding:0;box-sizing:border-box;}
body{font-family:'DM Sans',sans-serif;background:var(--bg);color:var(--ink);min-height:100vh;}
.nav{background:var(--ink);color:#fff;padding:0 28px;height:60px;display:flex;align-items:center;justify-content:space-between;border-bottom:3px solid var(--green);position:sticky;top:0;z-index:100;}
.nav-brand{font-family:'DM Serif Display',serif;font-size:18px;display:flex;align-items:center;gap:10px;}
.nav-links{display:flex;gap:6px;}
.nav-link{padding:7px 13px;border-radius:8px;color:rgba(255,255,255,.65);font-size:13px;text-decoration:none;transition:all .2s;}
.nav-link:hover,.nav-link.active{background:rgba(255,255,255,.1);color:#fff;}
.nav-user{font-size:12px;color:rgba(255,255,255,.5);font-family:'DM Mono',monospace;}
.layout{display:grid;grid-template-columns:260px 1fr;min-height:calc(100vh - 60px);}
.sidebar{background:var(--surface);border-right:1px solid var(--border);padding:18px;overflow-y:auto;max-height:calc(100vh - 60px);position:sticky;top:60px;display:flex;flex-direction:column;gap:16px;}
.ss-title{font-family:'DM Serif Display',serif;font-size:13px;margin-bottom:8px;color:var(--ink2);}
.ss-box{border-bottom:1px solid var(--border);padding-bottom:16px;}
.ss-box:last-child{border-bottom:none;}
.stock-item{display:flex;justify-content:space-between;align-items:flex-start;padding:6px 9px;border-radius:8px;background:var(--surface2);border:1px solid var(--border);margin-bottom:5px;}
.stock-nombre{font-size:11px;font-weight:600;}
.stock-qty{font-family:'DM Mono',monospace;font-size:11px;font-weight:700;color:var(--ink2);}
.stock-qty.agotado{color:var(--red);}
.stock-bar-wrap{height:3px;background:var(--border);border-radius:2px;margin-top:3px;}
.stock-bar{height:3px;border-radius:2px;}
.res-row{display:flex;justify-content:space-between;font-size:11px;padding:4px 0;border-bottom:1px solid var(--border);}
.res-row:last-child{border-bottom:none;}
.res-nombre{color:var(--ink2);font-family:'DM Mono',monospace;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:120px;}
.res-qty{font-family:'DM Mono',monospace;font-weight:700;}
.res-over{color:var(--red);font-weight:700;}
.btn-confirmar{width:100%;padding:12px;background:var(--green);color:#fff;border:none;border-radius:12px;font-family:'DM Serif Display',serif;font-size:15px;cursor:pointer;transition:all .25s;}
.btn-confirmar:hover{background:#236130;transform:translateY(-1px);box-shadow:0 8px 20px rgba(45,122,58,.35);}
.btn-confirmar:disabled{background:var(--ink3);cursor:not-allowed;transform:none;box-shadow:none;}
.notas-in{width:100%;border:1.5px solid var(--border2);border-radius:9px;padding:8px 10px;font-family:'DM Sans',sans-serif;font-size:12px;color:var(--ink);background:var(--surface2);outline:none;resize:vertical;min-height:50px;}
.notas-in:focus{border-color:var(--green);}
.main{padding:20px 22px;}
.ph{display:flex;align-items:flex-start;justify-content:space-between;margin-bottom:18px;flex-wrap:wrap;gap:10px;}
.pt{font-family:'DM Serif Display',serif;font-size:24px;}
.pt em{color:var(--green);font-style:italic;}
.ps{font-size:11px;color:var(--ink3);font-family:'DM Mono',monospace;margin-top:3px;}
.leyenda{display:flex;gap:10px;flex-wrap:wrap;align-items:center;}
.ley{display:flex;align-items:center;gap:4px;font-size:11px;color:var(--ink2);}
.ley-dot{width:10px;height:10px;border-radius:3px;}
.alert-msg{padding:12px 18px;border-radius:10px;font-size:13px;margin-bottom:16px;font-weight:500;}
.a-success{background:var(--green-bg);border:1px solid rgba(45,122,58,.25);color:var(--green);}
.a-warning{background:var(--amber-bg);border:1px solid rgba(184,106,0,.25);color:var(--amber);}
.a-danger{background:var(--red-bg);border:1px solid rgba(192,57,43,.25);color:var(--red);}

/* RESUMEN FINAL */
.resumen-final{background:var(--surface);border:2px solid var(--green);border-radius:16px;overflow:hidden;margin-bottom:24px;}
.rf-header{background:var(--green);color:#fff;padding:18px 24px;display:flex;align-items:center;gap:14px;}
.rf-icon{font-size:32px;}
.rf-title{font-family:'DM Serif Display',serif;font-size:20px;}
.rf-sub{font-size:12px;opacity:.8;}
.rf-chips{display:flex;gap:10px;flex-wrap:wrap;padding:16px 24px;border-bottom:1px solid var(--border);}
.rf-chip{background:var(--green-bg);border:1px solid rgba(45,122,58,.2);border-radius:10px;padding:10px 16px;text-align:center;}
.rf-chip strong{display:block;font-size:22px;font-family:'DM Serif Display',serif;color:var(--green);}
.rf-chip span{font-size:11px;color:var(--ink2);}
.rf-body{padding:16px 24px;}
.rf-lbl{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink3);margin-bottom:12px;}
.rf-ben{margin-bottom:14px;border:1px solid var(--border);border-radius:10px;overflow:hidden;}
.rf-ben-hdr{background:var(--surface2);padding:10px 14px;display:flex;align-items:center;gap:10px;border-bottom:1px solid var(--border);flex-wrap:wrap;}
.rf-ben-nombre{font-weight:700;font-size:13px;}
.rf-ben-meta{font-size:11px;color:var(--ink3);font-family:'DM Mono',monospace;}
.rf-prod-row{display:flex;justify-content:space-between;align-items:center;padding:8px 14px;border-bottom:1px solid var(--border);font-size:13px;}
.rf-prod-row:last-child{border-bottom:none;}
.rf-prod-qty{font-family:'DM Mono',monospace;font-weight:700;color:var(--green);}
.rf-ajustado{font-size:10px;color:var(--amber);margin-left:6px;}
.pbadge{padding:3px 9px;border-radius:100px;font-size:9px;font-weight:800;letter-spacing:1px;color:#fff;}
.p1b{background:var(--p1);}.p2b{background:var(--p2);}.p3b{background:var(--p3);}.p4b{background:var(--p4);}
.tbadge{padding:3px 9px;border-radius:100px;font-size:9px;font-weight:700;background:var(--blue-bg);color:var(--blue);}
.rbadge{padding:3px 8px;border-radius:6px;font-size:9px;font-weight:700;background:var(--purple-bg);color:var(--purple);}

/* CARDS */
.bene-grid{display:flex;flex-direction:column;gap:14px;}
.bene-card{background:var(--surface);border:1.5px solid var(--border);border-radius:14px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,.04);}
.bene-card.prio-1{border-left:5px solid var(--p1);}
.bene-card.prio-2{border-left:5px solid var(--p2);}
.bene-card.prio-3{border-left:5px solid var(--p3);}
.bene-card.prio-4{border-left:5px solid var(--p4);}
.bene-header{padding:12px 16px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid var(--border);flex-wrap:wrap;gap:8px;}
.bene-info{display:flex;align-items:center;gap:10px;}
.bene-avatar{width:40px;height:40px;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:18px;flex-shrink:0;}
.bene-nombre{font-weight:700;font-size:14px;}
.bene-meta{font-size:11px;color:var(--ink2);font-family:'DM Mono',monospace;margin-top:2px;}
.bene-badges{display:flex;gap:5px;flex-wrap:wrap;align-items:center;}
.prod-tabla{width:100%;border-collapse:collapse;}
.prod-tabla th{font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink3);padding:6px 10px;border-bottom:1px solid var(--border);text-align:left;}
.prod-tabla td{padding:8px 10px;border-bottom:1px solid var(--border);font-size:12px;vertical-align:middle;}
.prod-tabla tr:last-child td{border-bottom:none;}
.prod-tabla tr:hover td{background:var(--surface2);}
.cat-tag{display:inline-block;padding:2px 6px;border-radius:4px;font-size:9px;font-weight:700;}
.cat-granos{background:#f3eeff;color:#6b4c94;}.cat-verduras{background:#e8f5eb;color:#2d7a3a;}
.cat-lacteos{background:#fff3e0;color:#b86a00;}.cat-enlatados{background:#e8f1f8;color:#1a5276;}
.cat-carnes{background:#fdf0e8;color:#8b4513;}.cat-otros{background:#f3f4f6;color:#6b7280;}
.cad-ok{color:var(--green);}.cad-w{color:var(--amber);font-weight:600;}.cad-r{color:var(--red);font-weight:700;}
.qty-wrap{display:flex;flex-direction:column;gap:3px;}
.qty-row{display:flex;align-items:center;gap:6px;}
.qty-input{width:80px;border:1.5px solid var(--border2);border-radius:7px;padding:5px 8px;font-family:'DM Mono',monospace;font-size:12px;color:var(--ink);background:var(--surface2);outline:none;transition:border-color .2s;text-align:right;}
.qty-input:focus{border-color:var(--green);box-shadow:0 0 0 3px rgba(45,122,58,.1);}
.qty-input.mod{border-color:var(--amber);background:var(--amber-bg);}
.qty-input.over{border-color:var(--red);background:var(--red-bg);}
.qty-unit{font-size:10px;color:var(--ink3);font-family:'DM Mono',monospace;}
.qty-hint{font-size:9px;font-family:'DM Mono',monospace;}
.qty-mod-tag{color:var(--amber);font-weight:700;}
.qty-over-tag{color:var(--red);font-weight:700;}
.excluido-row td{opacity:.4;font-style:italic;}
.excluido-tag{font-size:9px;background:var(--red-bg);color:var(--red);border:1px solid rgba(192,57,43,.2);border-radius:4px;padding:2px 5px;font-weight:700;}
.empty{text-align:center;padding:60px 20px;color:var(--ink3);}
.empty-icon{font-size:48px;margin-bottom:12px;}
.empty-txt{font-family:'DM Serif Display',serif;font-size:20px;color:var(--ink2);}
.empty-sub{font-size:13px;margin-top:6px;}
@media(max-width:860px){.layout{grid-template-columns:1fr;}.sidebar{position:static;max-height:none;}}
</style>
</head>
<body>

<nav class="nav">
  <div class="nav-brand">&#127807; Banco de Comida</div>
  <div class="nav-links">
    <a href="alimentos.php"          class="nav-link">Inicio</a>
    <a href="inventario.php"         class="nav-link">Inventario</a>
    <a href="distribucion.php"       class="nav-link active">Distribucion</a>
    <a href="registrar_donacion.php" class="nav-link">Donaciones</a>
    <a href="logout.php"             class="nav-link">Salir</a>
  </div>
  <span class="nav-user">Coord. Alimentos</span>
</nav>

<form method="POST" id="formDist">
<input type="hidden" name="accion" value="confirmar">
<div class="layout">

  <!-- SIDEBAR -->
  <aside class="sidebar">
    <div class="ss-box">
      <div class="ss-title">Stock disponible</div>
      <?php if (empty($inventario)): ?>
        <div style="font-size:12px;color:var(--ink3);text-align:center;padding:10px 0;">Sin productos</div>
      <?php else: ?>
        <?php foreach ($inventario as $prod):
          $dias = (int)((strtotime($prod['fecha_caducidad']) - time()) / 86400);
          $clr  = $dias < 0 ? '#c0392b' : ($dias <= 7 ? '#e67e22' : '#2d7a3a');
        ?>
        <div class="stock-item">
          <div style="flex:1;min-width:0;">
            <div class="stock-nombre"><?= htmlspecialchars(mb_substr($prod['nombre'],0,22)) ?></div>
            <div class="stock-bar-wrap">
              <div class="stock-bar" id="bar-<?= $prod['id'] ?>" style="width:100%;background:<?= $clr ?>"></div>
            </div>
          </div>
          <div style="text-align:right;margin-left:8px;">
            <div class="stock-qty" id="rest-<?= $prod['id'] ?>"><?= $prod['cantidad']+0 ?> <?= $prod['unidad'] ?></div>
            <div style="font-size:9px;color:var(--ink3)"><?= $dias<0?'Vencido':($dias<=7?$dias.'d vence':$dias.'d') ?></div>
          </div>
        </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>

    <div class="ss-box">
      <div class="ss-title">Totales asignados</div>
      <?php foreach ($inventario as $prod): ?>
      <div class="res-row">
        <span class="res-nombre"><?= htmlspecialchars(mb_substr($prod['nombre'],0,16)) ?></span>
        <span>
          <span class="res-qty" id="tot-<?= $prod['id'] ?>">0</span>
          <span style="color:var(--ink3);font-family:'DM Mono',monospace;font-size:10px;"> / <?= $prod['cantidad']+0 ?> <?= $prod['unidad'] ?></span>
        </span>
      </div>
      <?php endforeach; ?>
      <div style="margin-top:6px;font-size:10px;color:var(--red);font-family:'DM Mono',monospace;" id="overMsg"></div>
    </div>

    <div class="ss-box">
      <div class="ss-title">Confirmar asignacion</div>
      <div style="margin-bottom:8px;">
        <label style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink2);display:block;margin-bottom:4px;">Notas</label>
        <textarea class="notas-in" name="notas" placeholder="Observaciones opcionales..."></textarea>
      </div>
      <button type="submit" class="btn-confirmar" id="btnConfirmar" onclick="return confirmarDist()">
        Confirmar y registrar
      </button>
      <div style="font-size:10px;color:var(--red);text-align:center;margin-top:6px;" id="confirmHint"></div>
    </div>
  </aside>

  <!-- MAIN -->
  <main class="main">
    <div class="ph">
      <div>
        <div class="pt">Asignacion de <em>alimentos</em></div>
        <div class="ps">Propuesta automatica - <?= date('d/m/Y H:i') ?> - Ajustable manualmente</div>
      </div>
      <div class="leyenda">
        <div class="ley"><div class="ley-dot" style="background:var(--p1)"></div>Critica</div>
        <div class="ley"><div class="ley-dot" style="background:var(--p2)"></div>Alta</div>
        <div class="ley"><div class="ley-dot" style="background:var(--p3)"></div>Media</div>
        <div class="ley"><div class="ley-dot" style="background:var(--p4)"></div>Estandar</div>
        <div class="ley"><div class="ley-dot" style="background:var(--amber)"></div>Ajustado</div>
        <div class="ley"><div class="ley-dot" style="background:var(--red)"></div>Excede stock</div>
      </div>
    </div>

    <!-- RESUMEN FINAL -->
    <?php if ($confirmada && $resumen_ok): ?>
    <div class="resumen-final">
      <div class="rf-header">
        <div class="rf-icon">&#127881;</div>
        <div>
          <div class="rf-title">Distribucion #<?= $resumen_ok['id'] ?> completada</div>
          <div class="rf-sub">Inventario descontado - Registros guardados - <?= date('d/m/Y H:i') ?></div>
        </div>
      </div>
      <div class="rf-chips">
        <div class="rf-chip"><strong><?= $resumen_ok['id'] ?></strong><span>N distribucion</span></div>
        <div class="rf-chip"><strong><?= count($ben_map_resumen) ?></strong><span>Beneficiarios</span></div>
        <div class="rf-chip"><strong><?= $resumen_ok['prods'] ?></strong><span>Productos</span></div>
        <div class="rf-chip"><strong><?= $resumen_ok['items'] ?></strong><span>Asignaciones</span></div>
      </div>
      <div class="rf-body">
        <div class="rf-lbl">Detalle por beneficiario</div>
        <?php foreach ($ben_map_resumen as $bid => $bdata): ?>
        <?php $info = $bdata['info']; $pnivel = (int)$info['prioridad_nivel']; ?>
        <div class="rf-ben">
          <div class="rf-ben-hdr">
            <div style="font-size:18px"><?= $info['tipo']==='familiar'?'&#128106;':'&#128100;' ?></div>
            <div>
              <div class="rf-ben-nombre"><?= htmlspecialchars($info['ben_nombre']) ?></div>
              <div class="rf-ben-meta">
                <?= $info['tipo']==='familiar' ? $info['num_personas'].' personas' : 'Individual' ?>
                - Prioridad <?= htmlspecialchars($info['prioridad_nombre']) ?>
              </div>
            </div>
            <span class="pbadge p<?= $pnivel ?>b" style="margin-left:auto"><?= $etiqueta_prio[$pnivel] ?? '' ?></span>
          </div>
          <?php foreach ($bdata['prods'] as $prod): ?>
          <div class="rf-prod-row">
            <div>
              <span><?= htmlspecialchars($prod['prod_nombre']) ?></span>
              <?php if ($prod['ajustado_manual']): ?>
                <span class="rf-ajustado">Ajustado manualmente</span>
              <?php endif; ?>
            </div>
            <div class="rf-prod-qty">
              <?= number_format($prod['cantidad_final'], 2) ?> <?= htmlspecialchars($prod['prod_unidad']) ?>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
        <?php if (empty($ben_map_resumen)): ?>
          <div style="color:var(--ink3);font-size:13px;text-align:center;padding:20px;">
            Distribucion registrada correctamente. Los detalles estan en la base de datos.
          </div>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>

    <?php if ($mensaje): ?>
    <div class="alert-msg a-<?= $tipo_msg ?>"><?= htmlspecialchars($mensaje) ?></div>
    <?php endif; ?>

    <!-- PROPUESTA -->
    <?php if (empty($beneficiarios)): ?>
    <div class="empty">
      <div class="empty-icon">&#128101;</div>
      <div class="empty-txt">Sin beneficiarios activos</div>
      <div class="empty-sub">Registra beneficiarios para generar la propuesta.</div>
    </div>
    <?php elseif (empty($inventario)): ?>
    <div class="empty">
      <div class="empty-icon">&#128230;</div>
      <div class="empty-txt">Sin inventario disponible</div>
      <div class="empty-sub">No hay productos con stock para distribuir.</div>
    </div>
    <?php else: ?>

    <div class="bene-grid">
    <?php foreach ($beneficiarios as $b):
      $pnivel  = (int)$b['prioridad_nivel'];
      $avatar  = $b['tipo'] === 'familiar' ? '&#128106;' : '&#128100;';
      $cats_ex = $excluidas[$b['id']] ?? [];
      $rnames  = $restr_nombres[$b['id']] ?? [];
      $prods_b = $asignacion[$b['id']] ?? [];
    ?>
    <div class="bene-card prio-<?= $pnivel ?>">
      <div class="bene-header">
        <div class="bene-info">
          <div class="bene-avatar" style="background:<?= $colores_prio[$pnivel] ?? '#27ae60' ?>22"><?= $avatar ?></div>
          <div>
            <div class="bene-nombre"><?= htmlspecialchars($b['nombre']) ?></div>
            <div class="bene-meta">
              <?= $b['tipo']==='familiar' ? $b['num_personas'].' personas' : 'Individual' ?>
              <?= $b['direccion'] ? ' - '.htmlspecialchars(mb_substr($b['direccion'],0,28)) : '' ?>
            </div>
          </div>
        </div>
        <div class="bene-badges">
          <span class="pbadge p<?= $pnivel ?>b"><?= $etiqueta_prio[$pnivel] ?? 'ESTANDAR' ?></span>
          <span class="tbadge"><?= strtoupper($b['tipo']) ?></span>
          <?php foreach ($rnames as $rn): ?>
            <span class="rbadge">&#128683; <?= htmlspecialchars($rn) ?></span>
          <?php endforeach; ?>
        </div>
      </div>

      <div style="overflow-x:auto;">
      <table class="prod-tabla">
        <thead>
          <tr>
            <th>Producto</th><th>Categoria</th><th>Caducidad</th>
            <th>Sugerido</th><th>Cantidad final</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($inventario as $prod):
          $excluido = in_array($prod['categoria'], $cats_ex);
          $sugerido = $prods_b[$prod['id']] ?? 0;
          $dias_cad = (int)((strtotime($prod['fecha_caducidad']) - time()) / 86400);
          $cad_cls  = $dias_cad < 0 ? 'cad-r' : ($dias_cad <= 7 ? 'cad-w' : 'cad-ok');
          $cad_txt  = $dias_cad < 0 ? 'Vencido' : ($dias_cad === 0 ? 'Hoy' : $dias_cad.'d');
          $inp_name = 'detalle['.$b['id'].']['.$prod['id'].']';
          $sug_name = 'sugerido['.$b['id'].']['.$prod['id'].']';
        ?>
        <tr class="<?= $excluido ? 'excluido-row' : '' ?>">
          <td>
            <?= htmlspecialchars($prod['nombre']) ?>
            <?php if ($excluido): ?>
              <span class="excluido-tag">RESTRINGIDO</span>
            <?php endif; ?>
          </td>
          <td><span class="cat-tag cat-<?= $prod['categoria'] ?>"><?= ucfirst($prod['categoria']) ?></span></td>
          <td><span class="<?= $cad_cls ?>" style="font-family:'DM Mono',monospace;font-size:11px;">
            <?= date('d/m/Y', strtotime($prod['fecha_caducidad'])) ?> (<?= $cad_txt ?>)
          </span></td>
          <td>
            <?php if ($excluido): ?>
              <span style="color:var(--ink3);font-size:11px;">-</span>
            <?php else: ?>
              <span style="font-family:'DM Mono',monospace;font-size:11px;color:var(--ink2);">
                <?= number_format($sugerido, 2) ?> <?= $prod['unidad'] ?>
              </span>
              <input type="hidden" name="<?= $sug_name ?>" value="<?= $sugerido ?>">
            <?php endif; ?>
          </td>
          <td>
            <?php if ($excluido): ?>
              <span style="color:var(--red);font-size:11px;font-family:'DM Mono',monospace;">No asignar</span>
            <?php else: ?>
              <div class="qty-wrap">
                <div class="qty-row">
                  <input
                    type="number"
                    name="<?= $inp_name ?>"
                    class="qty-input"
                    id="inp-<?= $b['id'] ?>-<?= $prod['id'] ?>"
                    value="<?= number_format($sugerido, 2, '.', '') ?>"
                    min="0"
                    max="<?= $prod['cantidad'] ?>"
                    step="0.01"
                    data-prod="<?= $prod['id'] ?>"
                    data-stock="<?= $prod['cantidad'] ?>"
                    data-sugerido="<?= $sugerido ?>"
                    oninput="onQtyChange(this)"
                  >
                  <span class="qty-unit"><?= $prod['unidad'] ?></span>
                </div>
                <div id="hint-<?= $b['id'] ?>-<?= $prod['id'] ?>" class="qty-hint"></div>
              </div>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
    </div>
    <?php endforeach; ?>
    </div>
    <?php endif; ?>

  </main>
</div>
</form>

<script>
const stockOriginal = {
  <?php foreach ($inventario as $p): ?>
  <?= $p['id'] ?>: <?= floatval($p['cantidad']) ?>,
  <?php endforeach; ?>
};

function actualizarTotales() {
  let hayError = false;
  Object.keys(stockOriginal).forEach(id => {
    const stock = stockOriginal[id];
    let total = 0;
    document.querySelectorAll('input[data-prod="'+id+'"]').forEach(inp => {
      total += parseFloat(inp.value) || 0;
    });
    total = Math.round(total * 100) / 100;

    const totEl = document.getElementById('tot-'+id);
    if (totEl) {
      totEl.textContent = total.toFixed(2);
      totEl.className = 'res-qty' + (total > stock + 0.001 ? ' res-over' : '');
    }

    const barEl = document.getElementById('bar-'+id);
    if (barEl) {
      const pct = stock > 0 ? Math.min(100, (Math.max(0, stock - total) / stock) * 100) : 0;
      barEl.style.width = pct + '%';
      barEl.style.background = total > stock + 0.001 ? '#c0392b' : (pct < 30 ? '#e67e22' : '#2d7a3a');
    }

    const restEl = document.getElementById('rest-'+id);
    if (restEl) {
      const rest = Math.max(0, stock - total);
      const parts = restEl.textContent.trim().split(' ');
      const unidad = parts.slice(1).join(' ');
      restEl.textContent = rest.toFixed(2) + ' ' + unidad;
      restEl.className = 'stock-qty' + (total > stock + 0.001 ? ' agotado' : '');
    }

    if (total > stock + 0.001) hayError = true;
  });

  const btn  = document.getElementById('btnConfirmar');
  const hint = document.getElementById('confirmHint');
  const over = document.getElementById('overMsg');
  if (hayError) {
    btn.disabled = true;
    hint.textContent = 'Corrige las cantidades en rojo antes de confirmar.';
    over.textContent = 'Hay productos que exceden el stock disponible.';
  } else {
    btn.disabled = false;
    hint.textContent = '';
    over.textContent = '';
  }
}

function onQtyChange(inp) {
  const stock  = parseFloat(inp.dataset.stock)    || 0;
  const sug    = parseFloat(inp.dataset.sugerido) || 0;
  const actual = parseFloat(inp.value)            || 0;
  const hintEl = document.getElementById(inp.id.replace('inp-', 'hint-'));

  if (actual > stock + 0.001) {
    inp.classList.add('over'); inp.classList.remove('mod');
    if (hintEl) { hintEl.className='qty-hint qty-over-tag'; hintEl.textContent='Max: '+stock.toFixed(2); }
  } else if (Math.abs(actual - sug) > 0.001) {
    inp.classList.add('mod'); inp.classList.remove('over');
    if (hintEl) { hintEl.className='qty-hint qty-mod-tag'; hintEl.textContent='Sugerido: '+sug.toFixed(2); }
  } else {
    inp.classList.remove('mod','over');
    if (hintEl) { hintEl.className='qty-hint'; hintEl.textContent=''; }
  }
  actualizarTotales();
}

function confirmarDist() {
  let hayError = false;
  Object.keys(stockOriginal).forEach(id => {
    let total = 0;
    document.querySelectorAll('input[data-prod="'+id+'"]').forEach(inp => {
      total += parseFloat(inp.value) || 0;
    });
    if (total > stockOriginal[id] + 0.001) hayError = true;
  });
  if (hayError) {
    alert('Hay productos que exceden el stock disponible. Corrige las cantidades en rojo.');
    return false;
  }
  return confirm('Confirmar la asignacion? El inventario sera descontado automaticamente.');
}

document.addEventListener('DOMContentLoaded', actualizarTotales);
</script>
</body>
</html>