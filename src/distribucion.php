<?php
// ============================================================
//  BANCO DE COMIDA — src/distribucion.php
//  Vista de distribución con propuesta automática,
//  ajuste manual en tiempo real y confirmación con descuento
// ============================================================

session_start();
if (!isset($_SESSION['user_id']))     { header('Location: index.php'); exit; }
if ((int)$_SESSION['role_id'] !== 2) { header('Location: index.php?error=sin_permiso'); exit; }

require_once 'db.php';

$user_id = $_SESSION['user_id'];
$mensaje = '';
$tipo_msg = '';

// ============================================================
//  ALGORITMO DE DISTRIBUCIÓN PROPORCIONAL Y EQUITATIVA
//
//  Reglas:
//  1. Prioridad ordena a los beneficiarios (nivel 1 = mayor)
//  2. Cada beneficiario recibe una porción proporcional a
//     su número de personas (peso)
//  3. Los productos RESTRINGIDOS se omiten por beneficiario
//  4. Si stock insuficiente → se reparte proporcionalmente
//     sin superar el stock disponible
//  5. La propuesta es editable manualmente antes de confirmar
// ============================================================
function generarPropuesta($pdo) {
    // Beneficiarios activos ordenados por prioridad → personas
    $beneficiarios = $pdo->query("
        SELECT b.*, p.nombre AS prioridad_nombre, p.nivel AS prioridad_nivel
        FROM beneficiarios b
        JOIN prioridades p ON p.id = b.prioridad_id
        WHERE b.activo = 1
        ORDER BY p.nivel ASC, b.num_personas DESC
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Restricciones por beneficiario (categorías excluidas)
    $restricciones = $pdo->query("
        SELECT br.beneficiario_id, rc.categoria
        FROM beneficiario_restricciones br
        JOIN restriccion_categorias rc ON rc.restriccion_id = br.restriccion_id
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Índice rápido: beneficiario_id → [categorias excluidas]
    $excluidas = [];
    foreach ($restricciones as $r) {
        $excluidas[$r['beneficiario_id']][] = $r['categoria'];
    }

    // Inventario disponible (ordenado por caducidad — FIFO)
    $inventario = $pdo->query("
        SELECT * FROM inventario
        WHERE cantidad > 0
        ORDER BY fecha_caducidad ASC, fecha_ingreso ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Peso total de personas (para proporción)
    $total_personas = array_sum(array_column($beneficiarios, 'num_personas'));
    if ($total_personas === 0) return [];

    $propuesta = []; // [beneficiario_id => [inventario_id => cantidad_sugerida]]

    foreach ($inventario as $prod) {
        $stock = (float)$prod['cantidad'];
        if ($stock <= 0) continue;

        // Beneficiarios que pueden recibir este producto
        $elegibles = array_filter($beneficiarios, function($b) use ($prod, $excluidas) {
            $cats = $excluidas[$b['id']] ?? [];
            return !in_array($prod['categoria'], $cats);
        });

        if (empty($elegibles)) continue;

        // Peso total solo de los elegibles
        $peso_elegibles = array_sum(array_column($elegibles, 'num_personas'));
        if ($peso_elegibles === 0) continue;

        // Cantidad unitaria base por persona
        $por_persona = $stock / $peso_elegibles;

        foreach ($elegibles as $b) {
            $cantidad = round($por_persona * $b['num_personas'], 2);
            if ($cantidad <= 0) continue;
            $propuesta[$b['id']][$prod['id']] = $cantidad;
        }
    }

    return [
        'beneficiarios' => $beneficiarios,
        'inventario'    => $inventario,
        'propuesta'     => $propuesta,
        'excluidas'     => $excluidas,
    ];
}

// ============================================================
//  ACCIÓN: CONFIRMAR DISTRIBUCIÓN
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'confirmar') {
    $notas    = trim($_POST['notas'] ?? '');
    $detalles = $_POST['detalle'] ?? []; // [ben_id][inv_id] = cantidad_final

    if (empty($detalles)) {
        $mensaje  = '⚠️ No hay asignaciones para confirmar.';
        $tipo_msg = 'warning';
    } else {
        // Agrupar cantidades por producto para verificar stock
        $totales_por_prod = [];
        foreach ($detalles as $ben_id => $productos) {
            foreach ($productos as $inv_id => $cantidad) {
                $qty = floatval($cantidad);
                if ($qty > 0) {
                    $totales_por_prod[$inv_id] = ($totales_por_prod[$inv_id] ?? 0) + $qty;
                }
            }
        }

        // Verificar que no se supere el stock de ningún producto
        $errores = [];
        foreach ($totales_por_prod as $inv_id => $total_asignado) {
            $stock = $pdo->prepare("SELECT nombre, cantidad, unidad FROM inventario WHERE id=:id");
            $stock->execute([':id' => $inv_id]);
            $prod = $stock->fetch(PDO::FETCH_ASSOC);
            if ($prod && $total_asignado > $prod['cantidad']) {
                $errores[] = "\"${prod['nombre']}\": se asignan $total_asignado {$prod['unidad']} pero solo hay {$prod['cantidad']}";
            }
        }

        if (!empty($errores)) {
            $mensaje  = '❌ Stock insuficiente: ' . implode(' | ', $errores);
            $tipo_msg = 'danger';
        } else {
            // Crear cabecera de distribución
            $pdo->prepare("INSERT INTO distribuciones (coordinador_id, estado, notas) VALUES (:uid,'confirmada',:n)")
                ->execute([':uid' => $user_id, ':n' => $notas]);
            $dist_id = $pdo->lastInsertId();

            // Insertar detalles y descontar inventario
            $stmt_det = $pdo->prepare("
                INSERT INTO distribucion_detalles
                    (distribucion_id, beneficiario_id, inventario_id, cantidad_sugerida, cantidad_final, ajustado_manual)
                VALUES (:did, :bid, :iid, :cs, :cf, :am)
            ");
            $stmt_upd = $pdo->prepare("UPDATE inventario SET cantidad = cantidad - :q WHERE id = :id");
            $stmt_log = $pdo->prepare("
                INSERT INTO inventario_log (inventario_id, operacion, cantidad_mov, cantidad_ant, cantidad_nueva, usuario_id, notas)
                SELECT :iid, 'distribucion', :mov,
                       cantidad + :mov,
                       cantidad,
                       :uid,
                       CONCAT('Distribución #',:did,' → Beneficiario #',:bid)
                FROM inventario WHERE id = :iid2
            ");

            $total_items = 0;
            foreach ($detalles as $ben_id => $productos) {
                foreach ($productos as $inv_id => $cantidad_final) {
                    $cf = floatval($cantidad_final);
                    if ($cf <= 0) continue;

                    $cs = floatval($_POST['sugerido'][$ben_id][$inv_id] ?? $cf);
                    $ajustado = abs($cf - $cs) > 0.001 ? 1 : 0;

                    $stmt_det->execute([
                        ':did' => $dist_id, ':bid' => $ben_id,
                        ':iid' => $inv_id,  ':cs'  => $cs,
                        ':cf'  => $cf,       ':am'  => $ajustado,
                    ]);
                    $stmt_upd->execute([':q' => $cf, ':id' => $inv_id]);
                    $stmt_log->execute([
                        ':iid'  => $inv_id, ':mov' => $cf,
                        ':uid'  => $user_id, ':did' => $dist_id,
                        ':bid'  => $ben_id,  ':iid2' => $inv_id,
                    ]);
                    $total_items++;
                }
            }

            // Eliminar productos agotados
            $pdo->exec("DELETE FROM inventario WHERE cantidad <= 0");

            $_SESSION['dist_ok'] = [
                'id'    => $dist_id,
                'items' => $total_items,
                'prods' => count($totales_por_prod),
            ];
            header('Location: distribucion.php?confirmada=1');
            exit;
        }
    }
}

// ============================================================
//  DATOS PARA LA VISTA
// ============================================================
$confirmada = isset($_GET['confirmada']);
$resumen_ok = $_SESSION['dist_ok'] ?? null;
if ($confirmada) unset($_SESSION['dist_ok']);

$data          = generarPropuesta($pdo);
$beneficiarios = $data['beneficiarios'] ?? [];
$inventario    = $data['inventario']    ?? [];
$propuesta     = $data['propuesta']     ?? [];
$excluidas     = $data['excluidas']     ?? [];

// Totales de inventario por producto
$stock_total = [];
foreach ($inventario as $p) {
    $stock_total[$p['id']] = (float)$p['cantidad'];
}

// Restricciones disponibles para el formulario
$restricciones_cat = $pdo->query("
    SELECT rd.nombre, rc.categoria
    FROM restricciones_dieteticas rd
    JOIN restriccion_categorias rc ON rc.restriccion_id = rd.id
    GROUP BY rd.nombre, rc.categoria
    ORDER BY rd.nombre
")->fetchAll(PDO::FETCH_ASSOC);

$colores_prioridad = ['1'=>'#c0392b','2'=>'#e67e22','3'=>'#f1c40f','4'=>'#27ae60'];
$etiqueta_prioridad = ['1'=>'CRÍTICA','2'=>'ALTA','3'=>'MEDIA','4'=>'ESTÁNDAR'];

if (isset($_SESSION['flash_msg'])) {
    $mensaje  = $_SESSION['flash_msg'];
    $tipo_msg = $_SESSION['flash_tipo'] ?? 'info';
    unset($_SESSION['flash_msg'], $_SESSION['flash_tipo']);
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Distribución — Banco de Comida</title>
<link href="https://fonts.googleapis.com/css2?family=DM+Serif+Display:ital@0;1&family=DM+Mono:wght@300;400;500&family=DM+Sans:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<style>
:root {
  --bg:#f5f2eb; --surface:#fff; --surface2:#f0ede4;
  --border:#ddd8cc; --border2:#ccc6b8;
  --ink:#1a1a14; --ink2:#5a5a4a; --ink3:#9a9a88;
  --green:#2d7a3a; --green-bg:#e8f5eb;
  --amber:#b86a00; --amber-bg:#fff3e0;
  --red:#c0392b; --red-bg:#fdecea;
  --blue:#1a5276; --blue-bg:#e8f1f8;
  --p1:#c0392b; --p2:#e67e22; --p3:#b8860b; --p4:#27ae60;
}
*{margin:0;padding:0;box-sizing:border-box;}
body{font-family:'DM Sans',sans-serif;background:var(--bg);color:var(--ink);min-height:100vh;}

/* NAV */
.nav{background:var(--ink);color:#fff;padding:0 28px;height:60px;display:flex;align-items:center;justify-content:space-between;border-bottom:3px solid var(--green);position:sticky;top:0;z-index:100;}
.nav-brand{font-family:'DM Serif Display',serif;font-size:18px;display:flex;align-items:center;gap:10px;}
.nav-links{display:flex;gap:6px;}
.nav-link{padding:7px 13px;border-radius:8px;color:rgba(255,255,255,.65);font-size:13px;text-decoration:none;transition:all .2s;}
.nav-link:hover,.nav-link.active{background:rgba(255,255,255,.1);color:#fff;}
.nav-user{font-size:12px;color:rgba(255,255,255,.5);font-family:'DM Mono',monospace;}

/* LAYOUT */
.layout{display:grid;grid-template-columns:280px 1fr;min-height:calc(100vh - 60px);}

/* SIDEBAR */
.sidebar{background:var(--surface);border-right:1px solid var(--border);padding:20px;overflow-y:auto;max-height:calc(100vh - 60px);position:sticky;top:60px;display:flex;flex-direction:column;gap:18px;}
.ss-title{font-family:'DM Serif Display',serif;font-size:15px;margin-bottom:10px;display:flex;align-items:center;gap:8px;}
.ss-box{border-bottom:1px solid var(--border);padding-bottom:18px;}
.ss-box:last-child{border-bottom:none;}

/* STOCK SIDEBAR */
.stock-item{display:flex;justify-content:space-between;align-items:center;padding:7px 10px;border-radius:8px;background:var(--surface2);border:1px solid var(--border);margin-bottom:6px;transition:background .2s;}
.stock-item.alerta{background:var(--red-bg);border-color:rgba(192,57,43,.25);}
.stock-nombre{font-size:12px;font-weight:600;color:var(--ink);}
.stock-qty{font-family:'DM Mono',monospace;font-size:12px;color:var(--ink2);}
.stock-qty.critico{color:var(--red);font-weight:700;}
.stock-bar-wrap{height:3px;background:var(--border);border-radius:2px;margin-top:4px;}
.stock-bar{height:3px;border-radius:2px;transition:width .4s;}

/* RESUMEN LATERAL */
.resumen-prod{font-family:'DM Mono',monospace;font-size:11px;color:var(--ink2);padding:5px 0;border-bottom:1px solid var(--border);display:flex;justify-content:space-between;}
.resumen-prod:last-child{border-bottom:none;}
.resumen-qty{font-weight:600;color:var(--ink);}
.resumen-rest{font-weight:600;}
.resumen-rest.ok{color:var(--green);}
.resumen-rest.warn{color:var(--amber);}
.resumen-rest.crit{color:var(--red);}

/* BTN CONFIRMAR */
.btn-confirmar{width:100%;padding:13px;background:var(--green);color:#fff;border:none;border-radius:12px;font-family:'DM Serif Display',serif;font-size:16px;cursor:pointer;transition:all .25s;margin-top:4px;}
.btn-confirmar:hover{background:#236130;transform:translateY(-1px);box-shadow:0 8px 20px rgba(45,122,58,.35);}

/* MAIN */
.main{padding:22px 24px;}
.page-header{display:flex;align-items:flex-start;justify-content:space-between;margin-bottom:20px;flex-wrap:wrap;gap:10px;}
.page-title{font-family:'DM Serif Display',serif;font-size:26px;}
.page-title em{color:var(--green);font-style:italic;}
.page-sub{font-size:12px;color:var(--ink3);font-family:'DM Mono',monospace;margin-top:3px;}

/* LEYENDA */
.leyenda{display:flex;align-items:center;gap:12px;flex-wrap:wrap;}
.ley-item{display:flex;align-items:center;gap:5px;font-size:11px;color:var(--ink2);}
.ley-dot{width:10px;height:10px;border-radius:3px;}

/* ALERT MSG */
.alert-msg{padding:12px 18px;border-radius:10px;font-size:13px;margin-bottom:16px;font-weight:500;}
.alert-success{background:var(--green-bg);border:1px solid rgba(45,122,58,.25);color:var(--green);}
.alert-warning{background:var(--amber-bg);border:1px solid rgba(184,106,0,.25);color:var(--amber);}
.alert-danger  {background:var(--red-bg); border:1px solid rgba(192,57,43,.25); color:var(--red);}

/* RESUMEN OK */
.resumen-ok{background:var(--surface);border:2px solid var(--green);border-radius:16px;padding:28px;margin-bottom:24px;text-align:center;}
.resumen-ok-icon{font-size:48px;margin-bottom:10px;}
.resumen-ok-title{font-family:'DM Serif Display',serif;font-size:22px;color:var(--green);margin-bottom:6px;}
.resumen-ok-chips{display:flex;justify-content:center;gap:12px;flex-wrap:wrap;margin-top:14px;}
.ok-chip{background:var(--green-bg);border:1px solid rgba(45,122,58,.25);border-radius:10px;padding:10px 18px;font-size:13px;}
.ok-chip strong{color:var(--green);font-size:18px;display:block;}

/* CARDS DE BENEFICIARIOS */
.bene-grid{display:flex;flex-direction:column;gap:16px;}
.bene-card{background:var(--surface);border:1px solid var(--border);border-radius:14px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,.05);transition:box-shadow .2s;}
.bene-card:hover{box-shadow:0 4px 18px rgba(0,0,0,.1);}
.bene-card.prio-1{border-left:5px solid var(--p1);}
.bene-card.prio-2{border-left:5px solid var(--p2);}
.bene-card.prio-3{border-left:5px solid var(--p3);}
.bene-card.prio-4{border-left:5px solid var(--p4);}

.bene-header{padding:14px 18px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid var(--border);flex-wrap:wrap;gap:8px;}
.bene-info{display:flex;align-items:center;gap:12px;}
.bene-avatar{width:42px;height:42px;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:20px;flex-shrink:0;}
.bene-nombre{font-weight:700;font-size:15px;}
.bene-meta{font-size:12px;color:var(--ink2);margin-top:2px;font-family:'DM Mono',monospace;}
.bene-badges{display:flex;gap:6px;flex-wrap:wrap;align-items:center;}
.prio-badge{padding:4px 10px;border-radius:100px;font-size:10px;font-weight:800;letter-spacing:1px;color:#fff;}
.prio-1-bg{background:var(--p1);}
.prio-2-bg{background:var(--p2);}
.prio-3-bg{background:var(--p3);}
.prio-4-bg{background:var(--p4);}
.tipo-badge{padding:4px 10px;border-radius:100px;font-size:10px;font-weight:700;background:var(--blue-bg);color:var(--blue);}
.restr-tag{padding:3px 8px;border-radius:6px;font-size:10px;font-weight:600;background:#f3eeff;color:#6b4c94;}

/* PRODUCTOS EN LA CARD */
.bene-body{padding:14px 18px;}
.prod-tabla{width:100%;border-collapse:collapse;}
.prod-tabla th{font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink3);padding:5px 8px;text-align:left;border-bottom:1px solid var(--border);}
.prod-tabla td{padding:8px 8px;border-bottom:1px solid var(--border);font-size:13px;vertical-align:middle;}
.prod-tabla tr:last-child td{border-bottom:none;}
.prod-tabla tr:hover td{background:var(--surface2);}
.cat-tag{display:inline-block;padding:2px 7px;border-radius:5px;font-size:10px;font-weight:700;}
.cat-granos{background:#f3eeff;color:#6b4c94;} .cat-verduras{background:#e8f5eb;color:#2d7a3a;}
.cat-lacteos{background:#fff3e0;color:#b86a00;} .cat-enlatados{background:#e8f1f8;color:#1a5276;}
.cat-carnes{background:#fdf0e8;color:#8b4513;} .cat-otros{background:#f3f4f6;color:#6b7280;}

/* INPUT CANTIDAD AJUSTABLE */
.qty-wrap{display:flex;align-items:center;gap:6px;}
.qty-input{width:80px;border:1.5px solid var(--border2);border-radius:8px;padding:5px 8px;font-family:'DM Mono',monospace;font-size:13px;color:var(--ink);background:var(--surface2);outline:none;transition:border-color .2s;text-align:right;}
.qty-input:focus{border-color:var(--green);box-shadow:0 0 0 3px rgba(45,122,58,.12);}
.qty-input.modificado{border-color:var(--amber);background:var(--amber-bg);}
.qty-unit{font-size:11px;color:var(--ink3);font-family:'DM Mono',monospace;}
.qty-sugerido{font-size:10px;color:var(--ink3);margin-top:2px;font-family:'DM Mono',monospace;}
.modificado-tag{font-size:10px;color:var(--amber);font-weight:700;}

/* CAD CELL */
.cad-cell{font-family:'DM Mono',monospace;font-size:11px;}
.cad-ok{color:var(--green);} .cad-w{color:var(--amber);font-weight:600;} .cad-r{color:var(--red);font-weight:700;}

/* RESTRICCION EXCLUIDA */
.excluido-row td{opacity:.45;font-style:italic;}
.excluido-tag{font-size:10px;background:var(--red-bg);color:var(--red);border:1px solid rgba(192,57,43,.2);border-radius:5px;padding:2px 6px;font-weight:700;}

/* NOTAS */
.notas-input{width:100%;border:1.5px solid var(--border2);border-radius:9px;padding:9px 12px;font-family:'DM Sans',sans-serif;font-size:13px;color:var(--ink);background:var(--surface2);outline:none;resize:vertical;min-height:60px;transition:border-color .2s;}
.notas-input:focus{border-color:var(--green);}

/* EMPTY */
.empty-state{text-align:center;padding:60px 20px;color:var(--ink3);}
.empty-icon{font-size:52px;margin-bottom:12px;}
.empty-txt{font-family:'DM Serif Display',serif;font-size:20px;color:var(--ink2);}
.empty-sub{font-size:13px;margin-top:6px;}

@media(max-width:860px){.layout{grid-template-columns:1fr;}.sidebar{position:static;max-height:none;}}
</style>
</head>
<body>

<nav class="nav">
  <div class="nav-brand">🌽 Banco de Comida</div>
  <div class="nav-links">
    <a href="index.php"       class="nav-link">Inicio</a>
    <a href="inventario.php"  class="nav-link">Inventario</a>
    <a href="distribucion.php"class="nav-link active">Distribución</a>
    <a href="rutas.php"       class="nav-link">Rutas</a>
    <a href="logout.php"      class="nav-link">Salir</a>
  </div>
  <span class="nav-user">Coord. Alimentos</span>
</nav>

<form method="POST" id="formDist">
<input type="hidden" name="accion" value="confirmar">

<div class="layout">

  <!-- ══ SIDEBAR ══ -->
  <aside class="sidebar">

    <!-- RESUMEN DE STOCK -->
    <div class="ss-box">
      <div class="ss-title">📦 Stock disponible</div>
      <?php foreach ($inventario as $prod):
        $asignado = 0;
        foreach ($propuesta as $ben_id => $prods) {
            $asignado += $prods[$prod['id']] ?? 0;
        }
        $restante = $prod['cantidad'] - $asignado;
        $pct = $prod['cantidad'] > 0 ? min(100, round(($restante / $prod['cantidad']) * 100)) : 0;
        $dias = (int)(( strtotime($prod['fecha_caducidad']) - time() ) / 86400);
        $color_bar = $restante <= 0 ? '#c0392b' : ($pct < 30 ? '#e67e22' : '#2d7a3a');
      ?>
      <div class="stock-item <?= $restante <= 0 ? 'alerta' : '' ?>">
        <div style="flex:1;min-width:0;">
          <div class="stock-nombre"><?= htmlspecialchars($prod['nombre']) ?></div>
          <div class="stock-bar-wrap"><div class="stock-bar" id="bar-<?= $prod['id'] ?>" style="width:<?= $pct ?>%;background:<?= $color_bar ?>"></div></div>
        </div>
        <div style="text-align:right;margin-left:8px;">
          <div class="stock-qty <?= $restante <= 0 ? 'critico' : '' ?>" id="rest-<?= $prod['id'] ?>">
            <?= number_format($restante, 1) ?> <?= $prod['unidad'] ?>
          </div>
          <div style="font-size:9px;color:var(--ink3);font-family:'DM Mono',monospace;">
            <?= $dias < 0 ? '🔴 Vencido' : ($dias <= 7 ? "🟡 {$dias}d" : "🟢 {$dias}d") ?>
          </div>
        </div>
      </div>
      <?php endforeach; ?>
      <?php if (empty($inventario)): ?>
        <div style="text-align:center;color:var(--ink3);font-size:13px;padding:20px 0;">Sin productos en inventario</div>
      <?php endif; ?>
    </div>

    <!-- RESUMEN TOTALES A DISTRIBUIR -->
    <div class="ss-box">
      <div class="ss-title">📊 Totales a distribuir</div>
      <?php foreach ($inventario as $prod): ?>
      <div class="resumen-prod" id="resumen-<?= $prod['id'] ?>">
        <span><?= htmlspecialchars(mb_substr($prod['nombre'], 0, 18)) ?></span>
        <span>
          <span class="resumen-qty" id="tot-<?= $prod['id'] ?>">0</span>
          <span style="color:var(--ink3)"> / <?= $prod['cantidad']+0 ?> <?= $prod['unidad'] ?></span>
        </span>
      </div>
      <?php endforeach; ?>
    </div>

    <!-- NOTAS Y CONFIRMAR -->
    <div class="ss-box">
      <div class="ss-title">✅ Confirmar distribución</div>
      <div style="margin-bottom:10px;">
        <label style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink2);display:block;margin-bottom:5px;">Notas</label>
        <textarea class="notas-input" name="notas" placeholder="Observaciones opcionales…"></textarea>
      </div>
      <button type="submit" class="btn-confirmar" onclick="return confirmarDist()">
        ✅ Confirmar y registrar
      </button>
    </div>

  </aside>

  <!-- ══ MAIN ══ -->
  <main class="main">

    <div class="page-header">
      <div>
        <div class="page-title">Propuesta de <em>distribución</em></div>
        <div class="page-sub">Generada automáticamente · <?= date('d/m/Y H:i') ?> · Ajustable manualmente</div>
      </div>
      <div class="leyenda">
        <div class="ley-item"><div class="ley-dot" style="background:var(--p1)"></div> Prioridad crítica</div>
        <div class="ley-item"><div class="ley-dot" style="background:var(--p2)"></div> Alta</div>
        <div class="ley-item"><div class="ley-dot" style="background:var(--p3)"></div> Media</div>
        <div class="ley-item"><div class="ley-dot" style="background:var(--p4)"></div> Estándar</div>
        <div class="ley-item"><div class="ley-dot" style="background:var(--amber)"></div> Ajuste manual</div>
      </div>
    </div>

    <?php if ($confirmada && $resumen_ok): ?>
    <div class="resumen-ok">
      <div class="resumen-ok-icon">🎉</div>
      <div class="resumen-ok-title">Distribución #<?= $resumen_ok['id'] ?> registrada</div>
      <div style="font-size:13px;color:var(--ink2);">El inventario fue descontado y los registros guardados correctamente.</div>
      <div class="resumen-ok-chips">
        <div class="ok-chip"><strong><?= $resumen_ok['prods'] ?></strong>Productos distribuidos</div>
        <div class="ok-chip"><strong><?= $resumen_ok['items'] ?></strong>Asignaciones registradas</div>
      </div>
    </div>
    <?php endif; ?>

    <?php if ($mensaje): ?>
    <div class="alert-msg alert-<?= $tipo_msg ?>"><?= htmlspecialchars($mensaje) ?></div>
    <?php endif; ?>

    <?php if (empty($beneficiarios)): ?>
    <div class="empty-state">
      <div class="empty-icon">👥</div>
      <div class="empty-txt">No hay beneficiarios activos</div>
      <div class="empty-sub">Registra beneficiarios para generar una propuesta de distribución.</div>
    </div>
    <?php elseif (empty($inventario)): ?>
    <div class="empty-state">
      <div class="empty-icon">📦</div>
      <div class="empty-txt">Sin inventario disponible</div>
      <div class="empty-sub">No hay productos en el inventario para distribuir.</div>
    </div>
    <?php else: ?>

    <div class="bene-grid">
    <?php foreach ($beneficiarios as $b):
      $pnivel = (int)$b['prioridad_nivel'];
      $pcolor = $colores_prioridad[$pnivel] ?? '#27ae60';
      $petiq  = $etiqueta_prioridad[$pnivel] ?? 'ESTÁNDAR';
      $cats_excluidas = $excluidas[$b['id']] ?? [];
      $prods_bene = $propuesta[$b['id']] ?? [];
      $avatar = $b['tipo'] === 'familiar' ? '👨‍👩‍👧‍👦' : '👤';

      // Restricciones del beneficiario para mostrar
      $rest_nombres = $pdo->prepare("
          SELECT rd.nombre FROM beneficiario_restricciones br
          JOIN restricciones_dieteticas rd ON rd.id = br.restriccion_id
          WHERE br.beneficiario_id = :bid
      ");
      $rest_nombres->execute([':bid' => $b['id']]);
      $restricciones_bene = $rest_nombres->fetchAll(PDO::FETCH_COLUMN);
    ?>
    <div class="bene-card prio-<?= $pnivel ?>">
      <div class="bene-header">
        <div class="bene-info">
          <div class="bene-avatar" style="background:<?= $pcolor ?>22"><?= $avatar ?></div>
          <div>
            <div class="bene-nombre"><?= htmlspecialchars($b['nombre']) ?></div>
            <div class="bene-meta">
              <?= $b['tipo'] === 'familiar' ? "{$b['num_personas']} personas" : 'Individual' ?>
              <?= $b['direccion'] ? ' · '.htmlspecialchars(mb_substr($b['direccion'],0,30)) : '' ?>
            </div>
          </div>
        </div>
        <div class="bene-badges">
          <span class="prio-badge prio-<?= $pnivel ?>-bg"><?= $petiq ?></span>
          <span class="tipo-badge"><?= strtoupper($b['tipo']) ?></span>
          <?php foreach ($restricciones_bene as $rn): ?>
            <span class="restr-tag">🚫 <?= htmlspecialchars($rn) ?></span>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="bene-body">
        <?php if (empty($inventario)): ?>
          <div style="color:var(--ink3);font-size:13px;padding:10px 0;">Sin productos disponibles.</div>
        <?php else: ?>
        <table class="prod-tabla">
          <thead>
            <tr>
              <th>Producto</th>
              <th>Categoría</th>
              <th>Caducidad</th>
              <th>Cantidad sugerida</th>
              <th>Cantidad final</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($inventario as $prod):
            $excluido   = in_array($prod['categoria'], $cats_excluidas);
            $sugerido   = $prods_bene[$prod['id']] ?? 0;
            $dias_cad   = (int)(( strtotime($prod['fecha_caducidad']) - time() ) / 86400);
            $cad_cls    = $dias_cad < 0 ? 'cad-r' : ($dias_cad <= 7 ? 'cad-w' : 'cad-ok');
            $cad_txt    = $dias_cad < 0 ? 'Vencido' : ($dias_cad === 0 ? 'Hoy' : "{$dias_cad}d");
            $input_name = "detalle[{$b['id']}][{$prod['id']}]";
            $sugg_name  = "sugerido[{$b['id']}][{$prod['id']}]";
          ?>
          <tr class="<?= $excluido ? 'excluido-row' : '' ?>">
            <td>
              <?= htmlspecialchars($prod['nombre']) ?>
              <?php if ($excluido): ?>
                <span class="excluido-tag">RESTRINGIDO</span>
              <?php endif; ?>
            </td>
            <td><span class="cat-tag cat-<?= $prod['categoria'] ?>"><?= ucfirst($prod['categoria']) ?></span></td>
            <td><span class="cad-cell <?= $cad_cls ?>"><?= date('d/m/Y', strtotime($prod['fecha_caducidad'])) ?> <span style="font-size:10px">(<?= $cad_txt ?>)</span></span></td>
            <td>
              <?php if ($excluido): ?>
                <span style="color:var(--ink3);font-size:12px;">—</span>
              <?php else: ?>
                <span class="qty-sugerido"><?= number_format($sugerido, 2) ?> <?= $prod['unidad'] ?></span>
                <input type="hidden" name="<?= $sugg_name ?>" value="<?= $sugerido ?>">
              <?php endif; ?>
            </td>
            <td>
              <?php if ($excluido): ?>
                <span style="color:var(--red);font-size:12px;font-family:'DM Mono',monospace;">No asignar</span>
              <?php else: ?>
                <div class="qty-wrap">
                  <div>
                    <input
                      type="number"
                      name="<?= $input_name ?>"
                      class="qty-input"
                      id="inp-<?= $b['id'] ?>-<?= $prod['id'] ?>"
                      value="<?= number_format($sugerido, 2, '.', '') ?>"
                      min="0"
                      max="<?= $prod['cantidad'] ?>"
                      step="0.01"
                      data-prod="<?= $prod['id'] ?>"
                      data-sugerido="<?= $sugerido ?>"
                      onchange="actualizarResumen(<?= $prod['id'] ?>)"
                      oninput="marcarModificado(this)"
                    >
                    <div class="qty-sugerido" id="mod-<?= $b['id'] ?>-<?= $prod['id'] ?>"></div>
                  </div>
                  <span class="qty-unit"><?= $prod['unidad'] ?></span>
                </div>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <?php endif; ?>
      </div>
    </div>
    <?php endforeach; ?>
    </div>
    <?php endif; ?>

  </main>
</div>
</form>

<script>
// Stock original por producto (para calcular restante)
const stockOriginal = {
  <?php foreach ($inventario as $p): ?>
  <?= $p['id'] ?>: <?= $p['cantidad'] ?>,
  <?php endforeach; ?>
};

// Actualizar resumen lateral y barra de stock en tiempo real
function actualizarResumen(prodId) {
  let total = 0;
  document.querySelectorAll(`input[data-prod="${prodId}"]`).forEach(inp => {
    total += parseFloat(inp.value) || 0;
  });

  // Total asignado
  const totEl = document.getElementById(`tot-${prodId}`);
  if (totEl) totEl.textContent = total.toFixed(1);

  // Restante
  const original = stockOriginal[prodId] || 0;
  const restante = Math.max(0, original - total);
  const restEl = document.getElementById(`rest-${prodId}`);
  if (restEl) {
    restEl.textContent = restante.toFixed(1) + ' ' + restEl.textContent.split(' ').pop();
    restEl.className = 'stock-qty ' + (restante <= 0 ? 'critico' : '');
  }

  // Barra de stock
  const barEl = document.getElementById(`bar-${prodId}`);
  if (barEl) {
    const pct = original > 0 ? Math.min(100, (restante / original) * 100) : 0;
    barEl.style.width = pct + '%';
    barEl.style.background = restante <= 0 ? '#c0392b' : (pct < 30 ? '#e67e22' : '#2d7a3a');
  }
}

// Marcar campo como modificado manualmente
function marcarModificado(inp) {
  const sugerido = parseFloat(inp.dataset.sugerido) || 0;
  const actual   = parseFloat(inp.value) || 0;
  const modEl    = document.getElementById(inp.id.replace('inp-', 'mod-'));

  if (Math.abs(actual - sugerido) > 0.001) {
    inp.classList.add('modificado');
    if (modEl) modEl.innerHTML = '<span class="modificado-tag">✏️ Ajustado (sugerido: ' + sugerido.toFixed(2) + ')</span>';
  } else {
    inp.classList.remove('modificado');
    if (modEl) modEl.innerHTML = '';
  }
  actualizarResumen(inp.dataset.prod);
}

// Inicializar totales al cargar
document.addEventListener('DOMContentLoaded', () => {
  const prodIds = Object.keys(stockOriginal);
  prodIds.forEach(id => actualizarResumen(parseInt(id)));
});

// Confirmar distribución
function confirmarDist() {
  // Verificar que no se supere el stock de ningún producto
  const errores = [];
  Object.keys(stockOriginal).forEach(id => {
    let total = 0;
    document.querySelectorAll(`input[data-prod="${id}"]`).forEach(inp => {
      total += parseFloat(inp.value) || 0;
    });
    if (total > stockOriginal[id] + 0.001) {
      const restEl = document.getElementById(`rest-${id}`);
      errores.push(`Stock insuficiente en producto #${id}`);
    }
  });

  if (errores.length > 0) {
    alert('⚠️ No puedes confirmar:\n' + errores.join('\n'));
    return false;
  }

  return confirm('¿Confirmar la distribución? Se descontará el inventario y no podrá deshacerse.');
}
</script>
</body>
</html>
