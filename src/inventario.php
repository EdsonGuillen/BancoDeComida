<?php
// ============================================================
//  BANCO DE COMIDA — src/inventario.php
//  Inventario con ordenamiento automático + alertas de stock
// ============================================================

session_start();

if (!isset($_SESSION['user_id'])) { header('Location: index.php'); exit; }
if ((int)$_SESSION['role_id'] !== 2) { header('Location: index.php?error=sin_permiso'); exit; }

require_once 'db.php';

$user_id   = $_SESSION['user_id'];
$user_name = 'Coordinador de Alimentos';
$user_role = 'Coordi Alimentos';
$mensaje   = '';
$tipo_msg  = '';

// ============================================================
//  FUNCIÓN CENTRAL: verificar y actualizar alerta de un producto
//  Cubre los 4 criterios de aceptación automáticamente.
// ============================================================
function verificarAlerta($pdo, $inventario_id, $usuario_id) {
    $stmt = $pdo->prepare("SELECT cantidad, stock_minimo, alerta_activa, nombre FROM inventario WHERE id = :id");
    $stmt->execute([':id' => $inventario_id]);
    $prod = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$prod) return;

    $es_critico      = $prod['cantidad'] <= $prod['stock_minimo'];
    $alerta_anterior = (bool)$prod['alerta_activa'];

    // Criterio 1 y 2: cayó por debajo → generar alerta
    if ($es_critico && !$alerta_anterior) {
        $pdo->prepare("UPDATE inventario SET alerta_activa = 1 WHERE id = :id")->execute([':id' => $inventario_id]);
        $pdo->prepare("INSERT INTO inventario_alertas (inventario_id, tipo, cantidad_momento, stock_minimo, usuario_id, nota)
                       VALUES (:iid,'stock_critico',:cant,:min,:uid,:nota)")
            ->execute([':iid'=>$inventario_id,':cant'=>$prod['cantidad'],':min'=>$prod['stock_minimo'],
                       ':uid'=>$usuario_id,':nota'=>"⚠️ Stock crítico: {$prod['nombre']} — {$prod['cantidad']} (mín: {$prod['stock_minimo']})"]);
    }

    // Criterio 4: subió por encima del mínimo → desactivar alerta
    if (!$es_critico && $alerta_anterior) {
        $pdo->prepare("UPDATE inventario SET alerta_activa = 0 WHERE id = :id")->execute([':id' => $inventario_id]);
        $pdo->prepare("INSERT INTO inventario_alertas (inventario_id, tipo, cantidad_momento, stock_minimo, usuario_id, nota)
                       VALUES (:iid,'reabastecido',:cant,:min,:uid,:nota)")
            ->execute([':iid'=>$inventario_id,':cant'=>$prod['cantidad'],':min'=>$prod['stock_minimo'],
                       ':uid'=>$usuario_id,':nota'=>"✅ Stock normalizado: {$prod['nombre']} — {$prod['cantidad']}"]);
    }
}

// ============================================================
//  ACCIONES POST
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';

    // ── REGISTRAR ────────────────────────────────────────────
    if ($accion === 'registrar') {
        $nombre    = trim($_POST['nombre']    ?? '');
        $categoria = trim($_POST['categoria'] ?? '');
        $cantidad  = floatval($_POST['cantidad'] ?? 0);
        $unidad    = trim($_POST['unidad']    ?? 'kg');
        $caducidad = trim($_POST['caducidad'] ?? '');
        $donante   = trim($_POST['donante']   ?? 'Anónimo');
        $stock_min = floatval($_POST['stock_minimo'] ?? 10);

        if ($nombre && $categoria && $cantidad > 0 && $caducidad) {
            $pdo->prepare("INSERT INTO inventario
                (nombre,categoria,cantidad,unidad,fecha_caducidad,fecha_ingreso,donante,stock_minimo,creado_por)
                VALUES (:n,:c,:q,:u,:cad,NOW(),:d,:sm,:uid)")
                ->execute([':n'=>$nombre,':c'=>$categoria,':q'=>$cantidad,':u'=>$unidad,
                           ':cad'=>$caducidad,':d'=>$donante?:'Anónimo',':sm'=>$stock_min,':uid'=>$user_id]);
            $nuevo_id = $pdo->lastInsertId();

            $pos = $pdo->prepare("SELECT COUNT(*)+1 FROM inventario
                WHERE fecha_caducidad < :cad
                   OR (fecha_caducidad = :cad AND fecha_ingreso < (SELECT fecha_ingreso FROM inventario WHERE id=:id))");
            $pos->execute([':cad'=>$caducidad,':id'=>$nuevo_id]);
            $posicion = $pos->fetchColumn();

            $pdo->prepare("INSERT INTO inventario_log (inventario_id,operacion,cantidad_mov,usuario_id,notas)
                           VALUES (:iid,'registro',:qty,:uid,:nota)")
                ->execute([':iid'=>$nuevo_id,':qty'=>$cantidad,':uid'=>$user_id,
                           ':nota'=>"Posición #$posicion | Caducidad: $caducidad | Mínimo: $stock_min"]);

            // Criterio 1: verificar alerta inmediatamente al registrar
            verificarAlerta($pdo, $nuevo_id, $user_id);

            $alerta_msg = $cantidad <= $stock_min ? ' ⚠️ Alerta de stock crítico generada.' : '';
            $mensaje    = "✅ \"$nombre\" registrado en posición #$posicion.$alerta_msg";
            $tipo_msg   = $cantidad <= $stock_min ? 'warning' : 'success';
        } else {
            $mensaje = '⚠️ Completa todos los campos obligatorios.';
            $tipo_msg = 'warning';
        }
    }

    // ── DISTRIBUIR ───────────────────────────────────────────
    if ($accion === 'distribuir') {
        $id_prod = intval($_POST['id'] ?? 0);
        $qty_mov = floatval($_POST['cantidad_dist'] ?? 0);
        if ($id_prod && $qty_mov > 0) {
            $item = $pdo->prepare("SELECT * FROM inventario WHERE id=:id");
            $item->execute([':id'=>$id_prod]);
            $item = $item->fetch(PDO::FETCH_ASSOC);
            if ($item && $qty_mov <= $item['cantidad']) {
                $nueva_qty = $item['cantidad'] - $qty_mov;
                $pdo->prepare("INSERT INTO inventario_log (inventario_id,operacion,cantidad_mov,cantidad_ant,cantidad_nueva,usuario_id)
                               VALUES (:iid,'distribucion',:mov,:ant,:nueva,:uid)")
                    ->execute([':iid'=>$id_prod,':mov'=>$qty_mov,':ant'=>$item['cantidad'],':nueva'=>$nueva_qty,':uid'=>$user_id]);

                if ($nueva_qty <= 0) {
                    $pdo->prepare("DELETE FROM inventario WHERE id=:id")->execute([':id'=>$id_prod]);
                    $mensaje = "🚚 \"{$item['nombre']}\" distribuido y agotado. Inventario reordenado.";
                    $tipo_msg = 'danger';
                } else {
                    $pdo->prepare("UPDATE inventario SET cantidad=:q WHERE id=:id")->execute([':q'=>$nueva_qty,':id'=>$id_prod]);
                    // Criterio 2: verificar alerta en el mismo momento
                    verificarAlerta($pdo, $id_prod, $user_id);
                    $est = $pdo->prepare("SELECT alerta_activa, stock_minimo FROM inventario WHERE id=:id");
                    $est->execute([':id'=>$id_prod]);
                    $est = $est->fetch(PDO::FETCH_ASSOC);
                    if ($est['alerta_activa']) {
                        $mensaje  = "🚚 Distribuidos $qty_mov {$item['unidad']} de \"{$item['nombre']}\". ⚠️ Stock crítico: quedan $nueva_qty (mínimo: {$est['stock_minimo']}).";
                        $tipo_msg = 'warning';
                    } else {
                        $mensaje  = "🚚 Distribuidos $qty_mov {$item['unidad']} de \"{$item['nombre']}\".";
                        $tipo_msg = 'success';
                    }
                }
            } else {
                $mensaje = '⚠️ Cantidad no válida.'; $tipo_msg = 'warning';
            }
        }
    }

    // ── ELIMINAR ─────────────────────────────────────────────
    if ($accion === 'eliminar') {
        $id_prod = intval($_POST['id'] ?? 0);
        if ($id_prod) {
            $item = $pdo->prepare("SELECT nombre FROM inventario WHERE id=:id");
            $item->execute([':id'=>$id_prod]);
            $item = $item->fetch(PDO::FETCH_ASSOC);
            if ($item) {
                $pdo->prepare("INSERT INTO inventario_log (inventario_id,operacion,usuario_id) VALUES (:iid,'eliminacion',:uid)")
                    ->execute([':iid'=>$id_prod,':uid'=>$user_id]);
                $pdo->prepare("DELETE FROM inventario WHERE id=:id")->execute([':id'=>$id_prod]);
                $mensaje = "🗑️ \"{$item['nombre']}\" eliminado. Inventario reordenado."; $tipo_msg = 'danger';
            }
        }
    }

    // ── MODIFICAR STOCK MÍNIMO ────────────────────────────────
    if ($accion === 'set_minimo') {
        $id_prod   = intval($_POST['id'] ?? 0);
        $nuevo_min = floatval($_POST['nuevo_min'] ?? 0);
        if ($id_prod && $nuevo_min >= 0) {
            $item = $pdo->prepare("SELECT nombre,cantidad,stock_minimo,unidad FROM inventario WHERE id=:id");
            $item->execute([':id'=>$id_prod]);
            $item = $item->fetch(PDO::FETCH_ASSOC);
            if ($item) {
                $pdo->prepare("UPDATE inventario SET stock_minimo=:min WHERE id=:id")->execute([':min'=>$nuevo_min,':id'=>$id_prod]);
                $pdo->prepare("INSERT INTO inventario_alertas (inventario_id,tipo,cantidad_momento,stock_minimo,usuario_id,nota)
                               VALUES (:iid,'minimo_modificado',:cant,:min,:uid,:nota)")
                    ->execute([':iid'=>$id_prod,':cant'=>$item['cantidad'],':min'=>$nuevo_min,
                               ':uid'=>$user_id,':nota'=>"Mínimo: {$item['stock_minimo']} → $nuevo_min"]);
                // Criterio 3: recalcular inmediatamente con el nuevo mínimo
                verificarAlerta($pdo, $id_prod, $user_id);
                $est = $pdo->prepare("SELECT alerta_activa FROM inventario WHERE id=:id");
                $est->execute([':id'=>$id_prod]);
                $alerta = $est->fetchColumn();
                $alerta_msg = $alerta ? ' ⚠️ Stock crítico con el nuevo mínimo.' : ' ✅ Stock en nivel normal.';
                $mensaje  = "⚙️ Mínimo de \"{$item['nombre']}\" actualizado a $nuevo_min {$item['unidad']}.$alerta_msg";
                $tipo_msg = $alerta ? 'warning' : 'success';
            }
        }
    }

    // ── REABASTECER ──────────────────────────────────────────
    if ($accion === 'reabastecer') {
        $id_prod = intval($_POST['id'] ?? 0);
        $qty_add = floatval($_POST['cantidad_add'] ?? 0);
        if ($id_prod && $qty_add > 0) {
            $item = $pdo->prepare("SELECT * FROM inventario WHERE id=:id");
            $item->execute([':id'=>$id_prod]);
            $item = $item->fetch(PDO::FETCH_ASSOC);
            if ($item) {
                $nueva_qty = $item['cantidad'] + $qty_add;
                $pdo->prepare("UPDATE inventario SET cantidad=:q WHERE id=:id")->execute([':q'=>$nueva_qty,':id'=>$id_prod]);
                $pdo->prepare("INSERT INTO inventario_log (inventario_id,operacion,cantidad_mov,cantidad_ant,cantidad_nueva,usuario_id)
                               VALUES (:iid,'registro',:mov,:ant,:nueva,:uid)")
                    ->execute([':iid'=>$id_prod,':mov'=>$qty_add,':ant'=>$item['cantidad'],':nueva'=>$nueva_qty,':uid'=>$user_id]);
                // Criterio 4: desactivar alerta si supera el mínimo
                verificarAlerta($pdo, $id_prod, $user_id);
                $est = $pdo->prepare("SELECT alerta_activa,stock_minimo FROM inventario WHERE id=:id");
                $est->execute([':id'=>$id_prod]);
                $est = $est->fetch(PDO::FETCH_ASSOC);
                if (!$est['alerta_activa']) {
                    $mensaje  = "📦 \"{$item['nombre']}\" reabastecido a $nueva_qty {$item['unidad']}. ✅ Alerta desactivada automáticamente.";
                    $tipo_msg = 'success';
                } else {
                    $mensaje  = "📦 \"{$item['nombre']}\" reabastecido a $nueva_qty. ⚠️ Aún por debajo del mínimo ({$est['stock_minimo']}).";
                    $tipo_msg = 'warning';
                }
            }
        }
    }

    $_SESSION['flash_msg']  = $mensaje;
    $_SESSION['flash_tipo'] = $tipo_msg;
    header('Location: inventario.php');
    exit;
}

if (isset($_SESSION['flash_msg'])) {
    $mensaje  = $_SESSION['flash_msg'];
    $tipo_msg = $_SESSION['flash_tipo'] ?? 'info';
    unset($_SESSION['flash_msg'], $_SESSION['flash_tipo']);
}

// ── CONSULTAS ─────────────────────────────────────────────────
$filtro = $_GET['filtro'] ?? 'todos';
$where  = match($filtro) {
    'urgentes' => "WHERE fecha_caducidad <= CURDATE() + INTERVAL 3 DAY",
    'proximos'  => "WHERE fecha_caducidad > CURDATE() + INTERVAL 3 DAY AND fecha_caducidad <= CURDATE() + INTERVAL 7 DAY",
    'ok'        => "WHERE fecha_caducidad > CURDATE() + INTERVAL 7 DAY",
    'criticos'  => "WHERE alerta_activa = 1",
    default     => ''
};

$inventario = $pdo->query("
    SELECT *, DATEDIFF(fecha_caducidad, CURDATE()) AS dias_restantes,
    ROW_NUMBER() OVER (ORDER BY fecha_caducidad ASC, fecha_ingreso ASC) AS posicion
    FROM inventario $where
    ORDER BY fecha_caducidad ASC, fecha_ingreso ASC
")->fetchAll(PDO::FETCH_ASSOC);

$stats = $pdo->query("
    SELECT COUNT(*) AS total,
    SUM(DATEDIFF(fecha_caducidad,CURDATE())<=3) AS urgentes,
    SUM(DATEDIFF(fecha_caducidad,CURDATE()) BETWEEN 4 AND 7) AS proximos,
    SUM(DATEDIFF(fecha_caducidad,CURDATE())>7) AS ok_count,
    SUM(alerta_activa=1) AS criticos
    FROM inventario
")->fetch(PDO::FETCH_ASSOC);

$alertas_activas = $pdo->query("
    SELECT i.nombre, i.cantidad, i.unidad, i.stock_minimo, i.categoria
    FROM inventario i
    WHERE i.alerta_activa = 1
    ORDER BY i.cantidad ASC
")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Inventario — Banco de Comida</title>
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
}
*{margin:0;padding:0;box-sizing:border-box;}
body{font-family:'DM Sans',sans-serif;background:var(--bg);color:var(--ink);min-height:100vh;}

.nav{background:var(--ink);color:#fff;padding:0 32px;height:60px;display:flex;align-items:center;justify-content:space-between;border-bottom:3px solid var(--green);position:sticky;top:0;z-index:100;}
.nav-brand{font-family:'DM Serif Display',serif;font-size:18px;display:flex;align-items:center;gap:10px;}
.nav-links{display:flex;gap:6px;}
.nav-link{padding:7px 14px;border-radius:8px;color:rgba(255,255,255,.65);font-size:13px;text-decoration:none;transition:all .2s;}
.nav-link:hover,.nav-link.active{background:rgba(255,255,255,.1);color:#fff;}
.nav-user{font-size:12px;color:rgba(255,255,255,.5);font-family:'DM Mono',monospace;}

/* BANNER ALERTAS */
.alertas-banner{background:#fff8e1;border-bottom:2px solid #f59e0b;}
.alertas-banner.vacio{display:none;}
.alertas-header{display:flex;align-items:center;justify-content:space-between;padding:10px 32px;cursor:pointer;user-select:none;}
.alertas-header-left{display:flex;align-items:center;gap:10px;}
.alertas-titulo{font-weight:700;font-size:13px;color:#92400e;}
.alertas-count{background:var(--red);color:#fff;font-size:11px;font-weight:700;padding:2px 8px;border-radius:100px;font-family:'DM Mono',monospace;}
.alertas-toggle{font-size:12px;color:#92400e;background:none;border:none;cursor:pointer;font-weight:600;}
.alertas-lista{padding:0 32px 14px;display:flex;flex-wrap:wrap;gap:10px;}
.alerta-chip{display:flex;align-items:center;gap:10px;background:#fff;border:1.5px solid #fbbf24;border-radius:10px;padding:10px 14px;font-size:12px;min-width:200px;box-shadow:0 2px 6px rgba(0,0,0,.06);}
.alerta-chip-icon{font-size:20px;}
.alerta-prod{font-weight:700;color:var(--ink);font-size:13px;}
.alerta-qty{color:var(--red);font-family:'DM Mono',monospace;font-weight:700;}
.alerta-min{color:var(--ink3);font-size:11px;}

.app{display:grid;grid-template-columns:290px 1fr;min-height:calc(100vh - 60px);}
.sidebar{background:var(--surface);border-right:1px solid var(--border);padding:20px;overflow-y:auto;max-height:calc(100vh - 60px);position:sticky;top:60px;display:flex;flex-direction:column;gap:0;}
.sidebar-section{border-bottom:1px solid var(--border);padding-bottom:18px;margin-bottom:18px;}
.sidebar-section:last-child{border-bottom:none;margin-bottom:0;}
.sidebar-title{font-family:'DM Serif Display',serif;font-size:15px;margin-bottom:14px;}

.fg{display:flex;flex-direction:column;gap:4px;margin-bottom:10px;}
.fl{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink2);}
.fi,.fs{border:1.5px solid var(--border2);background:var(--surface2);border-radius:9px;padding:9px 12px;font-family:'DM Sans',sans-serif;font-size:13px;color:var(--ink);outline:none;width:100%;transition:border-color .2s;}
.fi:focus,.fs:focus{border-color:var(--green);box-shadow:0 0 0 3px rgba(45,122,58,.1);}
.fh{font-size:10px;color:var(--ink3);font-family:'DM Mono',monospace;}
.btn-add{width:100%;padding:11px;background:var(--green);color:#fff;border:none;border-radius:10px;font-family:'DM Sans',sans-serif;font-size:13px;font-weight:700;cursor:pointer;transition:all .2s;}
.btn-add:hover{background:#236130;transform:translateY(-1px);box-shadow:0 6px 16px rgba(45,122,58,.3);}

.stat-row{display:flex;justify-content:space-between;align-items:center;padding:8px 12px;background:var(--surface2);border-radius:9px;border:1px solid var(--border);margin-bottom:6px;}
.stat-row.critico{background:var(--red-bg);border-color:rgba(192,57,43,.25);}
.sr-label{font-size:12px;color:var(--ink2);}
.sr-val{font-family:'DM Mono',monospace;font-size:13px;font-weight:600;}

.main{padding:20px 24px;}
.topbar{display:flex;align-items:center;justify-content:space-between;margin-bottom:18px;flex-wrap:wrap;gap:10px;}
.main-title{font-family:'DM Serif Display',serif;font-size:22px;}
.main-title em{color:var(--green);}
.sub-info{font-size:11px;color:var(--ink3);font-family:'DM Mono',monospace;margin-top:2px;}
.filters{display:flex;gap:6px;flex-wrap:wrap;}
.f-btn{padding:6px 13px;border-radius:100px;border:1.5px solid var(--border2);background:var(--surface);font-size:12px;font-weight:600;color:var(--ink2);cursor:pointer;text-decoration:none;transition:all .2s;}
.f-btn.active{background:var(--green);color:#fff;border-color:var(--green);}
.f-btn.active-red{background:var(--red);color:#fff;border-color:var(--red);}
.f-btn:hover:not(.active):not(.active-red){background:var(--surface2);}

.alert{padding:12px 18px;border-radius:10px;font-size:13px;margin-bottom:16px;font-weight:500;}
.alert-success{background:var(--green-bg);border:1px solid rgba(45,122,58,.25);color:var(--green);}
.alert-warning{background:var(--amber-bg);border:1px solid rgba(184,106,0,.25);color:var(--amber);}
.alert-danger{background:var(--red-bg);border:1px solid rgba(192,57,43,.25);color:var(--red);}

.table-wrap{background:var(--surface);border:1px solid var(--border);border-radius:14px;overflow:hidden;box-shadow:0 2px 10px rgba(0,0,0,.05);}
table{width:100%;border-collapse:collapse;}
thead tr{background:var(--surface2);border-bottom:2px solid var(--border);}
th{padding:10px;text-align:left;font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink2);white-space:nowrap;}
td{padding:11px 10px;font-size:13px;border-bottom:1px solid var(--border);vertical-align:middle;}
tr:last-child td{border-bottom:none;}
tr:hover td{background:var(--surface2);}
tr.row-critico td{background:#fff8f8;}
tr.row-critico:hover td{background:var(--red-bg);}

.pos-pill{width:26px;height:26px;border-radius:7px;background:var(--surface2);border:1px solid var(--border);display:flex;align-items:center;justify-content:center;font-size:11px;font-weight:700;color:var(--ink2);font-family:'DM Mono',monospace;}
.pos-pill.top1{background:#fef9e7;border-color:#f0c050;color:#856404;}
.pname{font-weight:600;font-size:13px;}
.pcat{display:inline-block;margin-top:3px;padding:2px 7px;border-radius:5px;font-size:10px;font-weight:700;}
.cat-granos{background:#f3eeff;color:#6b4c94;}
.cat-verduras{background:#e8f5eb;color:#2d7a3a;}
.cat-lacteos{background:#fff3e0;color:#b86a00;}
.cat-enlatados{background:#e8f1f8;color:#1a5276;}
.cat-carnes{background:#fdf0e8;color:#8b4513;}
.cat-otros{background:#f3f4f6;color:#6b7280;}
.mono{font-family:'DM Mono',monospace;font-size:12px;}
.dias-ok{color:var(--green);} .dias-warn{color:var(--amber);} .dias-urgent{color:var(--red);font-weight:700;}
.status-pill{display:inline-flex;align-items:center;gap:5px;padding:4px 9px;border-radius:7px;font-size:11px;font-weight:700;}
.s-ok{background:var(--green-bg);color:var(--green);}
.s-warn{background:var(--amber-bg);color:var(--amber);}
.s-urgent{background:var(--red-bg);color:var(--red);}

.stock-wrap{display:flex;flex-direction:column;gap:4px;min-width:90px;}
.stock-bar-bg{background:var(--surface2);border-radius:100px;height:5px;overflow:hidden;border:1px solid var(--border);}
.stock-bar-fill{height:100%;border-radius:100px;transition:width .4s;}
.stock-ok{background:var(--green);}
.stock-warn{background:var(--amber);}
.stock-crit{background:var(--red);animation:pulse-bar 1.5s ease-in-out infinite;}
@keyframes pulse-bar{0%,100%{opacity:1}50%{opacity:.4}}
.alerta-badge{display:inline-flex;align-items:center;gap:4px;padding:3px 8px;background:var(--red-bg);border:1px solid rgba(192,57,43,.3);border-radius:6px;font-size:10px;font-weight:700;color:var(--red);animation:blink 2s ease-in-out infinite;}
@keyframes blink{0%,100%{opacity:1}50%{opacity:.5}}

.action-cell{display:flex;gap:4px;flex-wrap:wrap;}
.btn-dist{padding:5px 8px;border-radius:6px;border:none;background:var(--blue-bg);color:var(--blue);font-size:11px;font-weight:700;cursor:pointer;transition:all .2s;font-family:'DM Sans',sans-serif;}
.btn-dist:hover{background:var(--blue);color:#fff;}
.btn-reab{padding:5px 8px;border-radius:6px;border:none;background:var(--green-bg);color:var(--green);font-size:11px;font-weight:700;cursor:pointer;transition:all .2s;font-family:'DM Sans',sans-serif;}
.btn-reab:hover{background:var(--green);color:#fff;}
.btn-min{padding:5px 8px;border-radius:6px;border:none;background:#f3f4f6;color:var(--ink2);font-size:11px;font-weight:700;cursor:pointer;transition:all .2s;font-family:'DM Sans',sans-serif;}
.btn-min:hover{background:var(--ink);color:#fff;}
.btn-del{width:28px;height:28px;border-radius:6px;border:none;background:var(--red-bg);color:var(--red);font-size:13px;cursor:pointer;transition:all .2s;display:flex;align-items:center;justify-content:center;}
.btn-del:hover{background:var(--red);color:#fff;}

.empty{text-align:center;padding:50px 20px;color:var(--ink3);}
.empty-icon{font-size:44px;margin-bottom:10px;}
.empty-txt{font-family:'DM Serif Display',serif;font-size:18px;color:var(--ink2);}

.modal-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:500;align-items:center;justify-content:center;backdrop-filter:blur(4px);}
.modal-overlay.open{display:flex;}
.modal{background:var(--surface);border-radius:18px;padding:28px;width:360px;max-width:95vw;border:1px solid var(--border);box-shadow:0 20px 50px rgba(0,0,0,.2);}
.modal-title{font-family:'DM Serif Display',serif;font-size:18px;margin-bottom:4px;}
.modal-sub{font-size:12px;color:var(--ink2);margin-bottom:16px;line-height:1.5;}
.modal-btns{display:flex;gap:10px;margin-top:14px;}
.btn-cancel{flex:1;padding:10px;border:1.5px solid var(--border2);border-radius:9px;background:none;font-family:'DM Sans',sans-serif;font-size:13px;cursor:pointer;}
.btn-confirm{flex:1;padding:10px;border:none;border-radius:9px;background:var(--blue);color:#fff;font-family:'DM Sans',sans-serif;font-size:13px;font-weight:700;cursor:pointer;}
.btn-confirm:hover{background:#154360;}
.btn-confirm-green{background:var(--green);}
.btn-confirm-green:hover{background:#236130;}

@media(max-width:800px){.app{grid-template-columns:1fr;}.sidebar{position:static;max-height:none;}}
</style>
</head>
<body>

<nav class="nav">
  <div class="nav-brand">🌽 Banco de Comida</div>
  <div class="nav-links">
    <a href="index.php"              class="nav-link">Inicio</a>
    <a href="inventario.php"         class="nav-link active">Inventario</a>
    <a href="registrar_donacion.php" class="nav-link">Donaciones</a>
    <a href="rutas.php"              class="nav-link">Rutas</a>
    <a href="logout.php"             class="nav-link">Salir</a>
  </div>
  <span class="nav-user"><?= htmlspecialchars($user_name) ?> · <?= htmlspecialchars($user_role) ?></span>
</nav>

<!-- ══ BANNER ALERTAS ACTIVAS ══ -->
<div class="alertas-banner <?= empty($alertas_activas)?'vacio':'' ?>" id="alertasBanner">
  <div class="alertas-header" onclick="toggleAlertas()">
    <div class="alertas-header-left">
      <span>⚠️</span>
      <span class="alertas-titulo">Alertas de stock crítico activas</span>
      <span class="alertas-count"><?= count($alertas_activas) ?></span>
    </div>
    <button class="alertas-toggle" id="alertasBtn">▲ Ocultar</button>
  </div>
  <div class="alertas-lista" id="alertasLista">
    <?php foreach ($alertas_activas as $a): ?>
    <div class="alerta-chip">
      <div class="alerta-chip-icon">🚨</div>
      <div>
        <div class="alerta-prod"><?= htmlspecialchars($a['nombre']) ?></div>
        <div class="alerta-qty"><?= $a['cantidad']+0 ?> <?= $a['unidad'] ?> restantes</div>
        <div class="alerta-min">Mínimo: <?= $a['stock_minimo']+0 ?> <?= $a['unidad'] ?></div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
</div>

<div class="app">
  <aside class="sidebar">

    <!-- FORM REGISTRO -->
    <div class="sidebar-section">
      <div class="sidebar-title">📥 Registrar donación</div>
      <form method="POST">
        <input type="hidden" name="accion" value="registrar">
        <div class="fg"><label class="fl">Nombre *</label>
          <input class="fi" type="text" name="nombre" placeholder="Ej: Frijoles negros" required></div>
        <div class="fg"><label class="fl">Categoría *</label>
          <select class="fs" name="categoria" required>
            <option value="">— Seleccionar —</option>
            <option value="granos">🌾 Granos</option>
            <option value="verduras">🥦 Verduras y frutas</option>
            <option value="lacteos">🥛 Lácteos</option>
            <option value="enlatados">🥫 Enlatados</option>
            <option value="carnes">🥩 Carnes</option>
            <option value="otros">📦 Otros</option>
          </select></div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
          <div class="fg"><label class="fl">Cantidad *</label>
            <input class="fi" type="number" name="cantidad" min="0.1" step="0.1" placeholder="25" required></div>
          <div class="fg"><label class="fl">Unidad</label>
            <select class="fs" name="unidad">
              <option value="kg">kg</option><option value="lt">lt</option>
              <option value="pzs">pzs</option><option value="cajas">cajas</option><option value="bolsas">bolsas</option>
            </select></div>
        </div>
        <div class="fg"><label class="fl">⚠️ Stock mínimo</label>
          <input class="fi" type="number" name="stock_minimo" min="0" step="0.1" value="10">
          <span class="fh">Alerta si la cantidad cae por debajo</span></div>
        <div class="fg"><label class="fl">Fecha de caducidad *</label>
          <input class="fi" type="date" name="caducidad" min="<?= date('Y-m-d') ?>" required></div>
        <div class="fg"><label class="fl">Donante</label>
          <input class="fi" type="text" name="donante" placeholder="Nombre o empresa"></div>
        <button type="submit" class="btn-add">➕ Registrar donación</button>
      </form>
    </div>

    <!-- STATS -->
    <div class="sidebar-section">
      <div class="sidebar-title">📊 Resumen</div>
      <div class="stat-row"><span class="sr-label">Total productos</span><span class="sr-val"><?= $stats['total']??0 ?></span></div>
      <div class="stat-row critico"><span class="sr-label">🚨 Stock crítico</span><span class="sr-val" style="color:var(--red)"><?= $stats['criticos']??0 ?></span></div>
      <div class="stat-row"><span class="sr-label">🔴 Caducidad urgente</span><span class="sr-val" style="color:var(--red)"><?= $stats['urgentes']??0 ?></span></div>
      <div class="stat-row"><span class="sr-label">🟡 Por vencer</span><span class="sr-val" style="color:var(--amber)"><?= $stats['proximos']??0 ?></span></div>
      <div class="stat-row"><span class="sr-label">🟢 Vigentes</span><span class="sr-val" style="color:var(--green)"><?= $stats['ok_count']??0 ?></span></div>
    </div>

  </aside>

  <main class="main">
    <div class="topbar">
      <div>
        <div class="main-title">Inventario <em>ordenado</em></div>
        <div class="sub-info">Actualizado · <?= date('d/m/Y H:i:s') ?></div>
      </div>
      <div class="filters">
        <a href="?filtro=todos"    class="f-btn <?= $filtro==='todos'   ?'active':''?>">Todos</a>
        <a href="?filtro=criticos" class="f-btn <?= $filtro==='criticos'?'active-red active':''?>">🚨 Stock crítico</a>
        <a href="?filtro=urgentes" class="f-btn <?= $filtro==='urgentes'?'active':''?>">🔴 Caducidad urgente</a>
        <a href="?filtro=proximos" class="f-btn <?= $filtro==='proximos'?'active':''?>">🟡 Por vencer</a>
        <a href="?filtro=ok"       class="f-btn <?= $filtro==='ok'      ?'active':''?>">🟢 Vigentes</a>
      </div>
    </div>

    <?php if ($mensaje): ?>
    <div class="alert alert-<?= $tipo_msg ?>"><?= htmlspecialchars($mensaje) ?></div>
    <?php endif; ?>

    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>#</th><th>Producto</th><th>Stock actual</th><th>Mínimo</th>
            <th>📅 Caducidad</th><th>Estado caducidad</th><th>Alerta stock</th><th>Acciones</th>
          </tr>
        </thead>
        <tbody>
        <?php if (empty($inventario)): ?>
          <tr><td colspan="8"><div class="empty">
            <div class="empty-icon">📦</div>
            <div class="empty-txt">Sin productos<?= $filtro!=='todos'?' en este filtro':'' ?></div>
          </div></td></tr>
        <?php else: ?>
          <?php foreach ($inventario as $item):
            $dias    = (int)$item['dias_restantes'];
            $dias_cls= $dias<=3?'dias-urgent':($dias<=7?'dias-warn':'dias-ok');
            $s_cls   = $dias<=3?'s-urgent':($dias<=7?'s-warn':'s-ok');
            $s_lbl   = $dias<=3?'Urgente':($dias<=7?'Por vencer':'Vigente');
            $pos     = (int)$item['posicion'];
            $es_crit = (bool)$item['alerta_activa'];
            $pct     = $item['stock_minimo']>0 ? min(100,round(($item['cantidad']/($item['stock_minimo']*2))*100)) : 100;
            $bar_cls = $es_crit?'stock-crit':($pct<70?'stock-warn':'stock-ok');
          ?>
          <tr class="<?= $es_crit?'row-critico':'' ?>">
            <td><div class="pos-pill <?= $pos===1?'top1':'' ?>"><?= $pos ?></div></td>
            <td>
              <div class="pname"><?= htmlspecialchars($item['nombre']) ?></div>
              <span class="pcat cat-<?= $item['categoria'] ?>"><?= ucfirst($item['categoria']) ?></span>
            </td>
            <td>
              <div class="stock-wrap">
                <div class="mono" style="color:<?= $es_crit?'var(--red)':'var(--ink)' ?>;font-weight:<?= $es_crit?700:400 ?>">
                  <?= $item['cantidad']+0 ?> <span style="color:var(--ink3)"><?= $item['unidad'] ?></span>
                </div>
                <div class="stock-bar-bg"><div class="stock-bar-fill <?= $bar_cls ?>" style="width:<?= $pct ?>%"></div></div>
              </div>
            </td>
            <td class="mono" style="color:var(--ink2)"><?= $item['stock_minimo']+0 ?> <?= $item['unidad'] ?></td>
            <td>
              <div class="mono <?= $dias_cls ?>"><?= date('d/m/Y',strtotime($item['fecha_caducidad'])) ?></div>
              <div class="mono <?= $dias_cls ?>" style="font-size:10px">
                <?= $dias<0?'Venció hace '.abs($dias).'d':($dias===0?'Hoy':"$dias días") ?>
              </div>
            </td>
            <td><span class="status-pill <?= $s_cls ?>"><?= $s_lbl ?></span></td>
            <td>
              <?php if ($es_crit): ?>
                <span class="alerta-badge">🚨 CRÍTICO</span>
              <?php else: ?>
                <span style="font-size:11px;color:var(--green)">✅ Normal</span>
              <?php endif; ?>
            </td>
            <td>
              <div class="action-cell">
                <button class="btn-dist" onclick="openModal('dist',<?= $item['id'] ?>,'<?= addslashes($item['nombre']) ?>',<?= $item['cantidad'] ?>,'<?= $item['unidad'] ?>')">🚚 Dist.</button>
                <button class="btn-reab" onclick="openModal('reab',<?= $item['id'] ?>,'<?= addslashes($item['nombre']) ?>',<?= $item['cantidad'] ?>,'<?= $item['unidad'] ?>')">📦 Reab.</button>
                <button class="btn-min"  onclick="openModal('min',<?= $item['id'] ?>,'<?= addslashes($item['nombre']) ?>',<?= $item['stock_minimo'] ?>,'<?= $item['unidad'] ?>')">⚙️ Mín.</button>
                <form method="POST" onsubmit="return confirm('¿Eliminar <?= addslashes($item['nombre']) ?>?')" style="display:inline">
                  <input type="hidden" name="accion" value="eliminar">
                  <input type="hidden" name="id" value="<?= $item['id'] ?>">
                  <button type="submit" class="btn-del">✕</button>
                </form>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
      </table>
    </div>
  </main>
</div>

<!-- MODAL DISTRIBUIR -->
<div class="modal-overlay" id="modalDist">
  <div class="modal">
    <div class="modal-title">🚚 Distribuir producto</div>
    <div class="modal-sub" id="distSub">—</div>
    <form method="POST">
      <input type="hidden" name="accion" value="distribuir">
      <input type="hidden" name="id" id="distId">
      <div class="fg"><label class="fl">Cantidad a distribuir</label>
        <input class="fi" type="number" name="cantidad_dist" id="distQty" min="0.1" step="0.1" required>
        <span class="fh" id="distHint">—</span></div>
      <div class="modal-btns">
        <button type="button" class="btn-cancel" onclick="closeModals()">Cancelar</button>
        <button type="submit" class="btn-confirm">✅ Confirmar</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL REABASTECER -->
<div class="modal-overlay" id="modalReab">
  <div class="modal">
    <div class="modal-title">📦 Reabastecer producto</div>
    <div class="modal-sub" id="reabSub">—</div>
    <form method="POST">
      <input type="hidden" name="accion" value="reabastecer">
      <input type="hidden" name="id" id="reabId">
      <div class="fg"><label class="fl">Cantidad a agregar</label>
        <input class="fi" type="number" name="cantidad_add" id="reabQty" min="0.1" step="0.1" required>
        <span class="fh">Si supera el mínimo, la alerta se desactivará automáticamente.</span></div>
      <div class="modal-btns">
        <button type="button" class="btn-cancel" onclick="closeModals()">Cancelar</button>
        <button type="submit" class="btn-confirm btn-confirm-green">📦 Reabastecer</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL CAMBIAR MÍNIMO -->
<div class="modal-overlay" id="modalMin">
  <div class="modal">
    <div class="modal-title">⚙️ Modificar stock mínimo</div>
    <div class="modal-sub" id="minSub">—</div>
    <form method="POST">
      <input type="hidden" name="accion" value="set_minimo">
      <input type="hidden" name="id" id="minId">
      <div class="fg"><label class="fl">Nuevo nivel mínimo</label>
        <input class="fi" type="number" name="nuevo_min" id="minVal" min="0" step="0.1" required>
        <span class="fh">El sistema recalcula la alerta inmediatamente al guardar.</span></div>
      <div class="modal-btns">
        <button type="button" class="btn-cancel" onclick="closeModals()">Cancelar</button>
        <button type="submit" class="btn-confirm">⚙️ Actualizar</button>
      </div>
    </form>
  </div>
</div>

<script>
function openModal(tipo, id, nombre, val, unidad) {
  closeModals();
  if (tipo==='dist') {
    document.getElementById('distId').value=id;
    document.getElementById('distQty').max=val; document.getElementById('distQty').value='';
    document.getElementById('distSub').textContent=`Producto: ${nombre}`;
    document.getElementById('distHint').textContent=`Disponible: ${val} ${unidad}`;
    document.getElementById('modalDist').classList.add('open');
  }
  if (tipo==='reab') {
    document.getElementById('reabId').value=id;
    document.getElementById('reabQty').value='';
    document.getElementById('reabSub').textContent=`Producto: ${nombre} | Stock actual: ${val} ${unidad}`;
    document.getElementById('modalReab').classList.add('open');
  }
  if (tipo==='min') {
    document.getElementById('minId').value=id;
    document.getElementById('minVal').value=val;
    document.getElementById('minSub').textContent=`Producto: ${nombre} | Mínimo actual: ${val} ${unidad}`;
    document.getElementById('modalMin').classList.add('open');
  }
}
function closeModals() {
  document.querySelectorAll('.modal-overlay').forEach(m=>m.classList.remove('open'));
}
document.querySelectorAll('.modal-overlay').forEach(m=>{
  m.addEventListener('click',e=>{ if(e.target===m) closeModals(); });
});
let alertasVisible=true;
function toggleAlertas() {
  const lista=document.getElementById('alertasLista');
  const btn=document.getElementById('alertasBtn');
  alertasVisible=!alertasVisible;
  lista.style.display=alertasVisible?'flex':'none';
  btn.textContent=alertasVisible?'▲ Ocultar':'▼ Ver alertas';
}
</script>
</body>
</html>