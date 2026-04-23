<?php
// ============================================================
//  BANCO DE COMIDA — src/inventario.php
//  Inventario con ordenamiento automático
//  + Alertas de stock mínimo
//  + Alertas de caducidad por producto (umbral configurable)
// ============================================================

session_start();
if (!isset($_SESSION['user_id']))       { header('Location: index.php'); exit; }
if ((int)$_SESSION['role_id'] !== 2)   { header('Location: index.php?error=sin_permiso'); exit; }

require_once 'db.php';

$user_id   = $_SESSION['user_id'];
$user_name = 'Coordinador de Alimentos';
$user_role = 'Coordi Alimentos';
$mensaje   = '';
$tipo_msg  = '';

// ============================================================
//  FUNCIÓN: Verificar alerta de STOCK MÍNIMO
// ============================================================
function verificarAlertaStock($pdo, $id, $uid) {
    $p = $pdo->prepare("SELECT cantidad,stock_minimo,alerta_activa,nombre FROM inventario WHERE id=:id");
    $p->execute([':id'=>$id]);
    $prod = $p->fetch(PDO::FETCH_ASSOC);
    if (!$prod) return;

    $critico  = $prod['cantidad'] <= $prod['stock_minimo'];
    $anterior = (bool)$prod['alerta_activa'];

    if ($critico && !$anterior) {
        $pdo->prepare("UPDATE inventario SET alerta_activa=1 WHERE id=:id")->execute([':id'=>$id]);
        $pdo->prepare("INSERT INTO inventario_alertas (inventario_id,tipo,cantidad_momento,stock_minimo,usuario_id,nota)
                       VALUES (:iid,'stock_critico',:c,:m,:u,:n)")
            ->execute([':iid'=>$id,':c'=>$prod['cantidad'],':m'=>$prod['stock_minimo'],':u'=>$uid,
                       ':n'=>"Stock critico: {$prod['nombre']} — {$prod['cantidad']} (min: {$prod['stock_minimo']})"]);
    }
    if (!$critico && $anterior) {
        $pdo->prepare("UPDATE inventario SET alerta_activa=0 WHERE id=:id")->execute([':id'=>$id]);
        $pdo->prepare("INSERT INTO inventario_alertas (inventario_id,tipo,cantidad_momento,stock_minimo,usuario_id,nota)
                       VALUES (:iid,'reabastecido',:c,:m,:u,:n)")
            ->execute([':iid'=>$id,':c'=>$prod['cantidad'],':m'=>$prod['stock_minimo'],':u'=>$uid,
                       ':n'=>"Stock normalizado: {$prod['nombre']} — {$prod['cantidad']}"]);
    }
}

// ============================================================
//  FUNCIÓN: Verificar alerta de CADUCIDAD
//  alerta_caducidad: 0 = OK | 1 = por vencer | 2 = vencido crítico
//  Cubre los 4 criterios de aceptación de caducidad.
// ============================================================
function verificarAlertaCaducidad($pdo, $id, $uid) {
    $p = $pdo->prepare("
        SELECT nombre, fecha_caducidad, dias_alerta_caducidad, alerta_caducidad,
               DATEDIFF(fecha_caducidad, CURDATE()) AS dias_rest
        FROM inventario WHERE id=:id
    ");
    $p->execute([':id'=>$id]);
    $prod = $p->fetch(PDO::FETCH_ASSOC);
    if (!$prod) return;

    $dias          = (int)$prod['dias_rest'];
    $umbral        = (int)$prod['dias_alerta_caducidad'];
    $estado_ant    = (int)$prod['alerta_caducidad'];

    // Calcular nuevo estado
    if ($dias < 0) {
        $nuevo_estado = 2;  // vencido → crítico
    } elseif ($dias <= $umbral) {
        $nuevo_estado = 1;  // dentro del umbral → por vencer
    } else {
        $nuevo_estado = 0;  // fuera del umbral → OK
    }

    if ($nuevo_estado === $estado_ant) return; // sin cambio, nada que hacer

    // Actualizar estado
    $pdo->prepare("UPDATE inventario SET alerta_caducidad=:e WHERE id=:id")
        ->execute([':e'=>$nuevo_estado, ':id'=>$id]);

    // Registrar en historial según transición
    if ($nuevo_estado === 2 && $estado_ant !== 2) {
        // Criterio 4: vencido sin distribuir → escalar a crítico
        $pdo->prepare("INSERT INTO inventario_alertas (inventario_id,tipo,cantidad_momento,stock_minimo,usuario_id,nota)
                       VALUES (:iid,'caducidad_vencida',0,:u2,:uid,:n)")
            ->execute([':iid'=>$id,':u2'=>$umbral,':uid'=>$uid,
                       ':n'=>"VENCIDO: {$prod['nombre']} — vencio hace ".abs($dias)." dia(s)"]);
    } elseif ($nuevo_estado === 1 && $estado_ant === 0) {
        // Criterio 1 y 2: entro en el umbral de alerta
        $pdo->prepare("INSERT INTO inventario_alertas (inventario_id,tipo,cantidad_momento,stock_minimo,usuario_id,nota)
                       VALUES (:iid,'caducidad_proxima',:dias,:umbral,:uid,:n)")
            ->execute([':iid'=>$id,':dias'=>$dias,':umbral'=>$umbral,':uid'=>$uid,
                       ':n'=>"Por vencer: {$prod['nombre']} — $dias dia(s) restantes (umbral: $umbral)"]);
    } elseif ($nuevo_estado === 0) {
        // Se corrigió la fecha (caso de edición)
        $pdo->prepare("INSERT INTO inventario_alertas (inventario_id,tipo,cantidad_momento,stock_minimo,usuario_id,nota)
                       VALUES (:iid,'caducidad_proxima',0,:u2,:uid,:n)")
            ->execute([':iid'=>$id,':u2'=>$umbral,':uid'=>$uid,
                       ':n'=>"Alerta caducidad desactivada: {$prod['nombre']}"]);
    }
}

// ============================================================
//  FUNCIÓN: Recalcular alertas de caducidad para TODOS los productos
//  Se usa al modificar el umbral de un producto (Criterio 3)
// ============================================================
function recalcularTodasCaducidades($pdo, $uid) {
    $productos = $pdo->query("SELECT id FROM inventario")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($productos as $id) {
        verificarAlertaCaducidad($pdo, $id, $uid);
    }
}

// ============================================================
//  ACCIONES POST
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';

    // ── REGISTRAR DONACIÓN ────────────────────────────────────
    if ($accion === 'registrar') {
        $nombre    = trim($_POST['nombre']    ?? '');
        $categoria = trim($_POST['categoria'] ?? '');
        $cantidad  = floatval($_POST['cantidad']    ?? 0);
        $unidad    = trim($_POST['unidad']    ?? 'kg');
        $caducidad = trim($_POST['caducidad'] ?? '');
        $donante   = trim($_POST['donante']   ?? 'Anónimo');
        $stock_min = floatval($_POST['stock_minimo']      ?? 10);
        $dias_alerta = intval($_POST['dias_alerta_caducidad'] ?? 7);

        if ($nombre && $categoria && $cantidad > 0 && $caducidad) {
            $pdo->prepare("INSERT INTO inventario
                (nombre,categoria,cantidad,unidad,fecha_caducidad,fecha_ingreso,donante,
                 stock_minimo,dias_alerta_caducidad,creado_por)
                VALUES (:n,:c,:q,:u,:cad,NOW(),:d,:sm,:dac,:uid)")
                ->execute([':n'=>$nombre,':c'=>$categoria,':q'=>$cantidad,':u'=>$unidad,
                           ':cad'=>$caducidad,':d'=>$donante?:'Anónimo',
                           ':sm'=>$stock_min,':dac'=>$dias_alerta,':uid'=>$user_id]);
            $nuevo_id = $pdo->lastInsertId();

            // Posición en el inventario ordenado
            $pos = $pdo->prepare("SELECT COUNT(*)+1 FROM inventario
                WHERE fecha_caducidad < :cad
                   OR (fecha_caducidad = :cad AND fecha_ingreso < (SELECT fecha_ingreso FROM inventario WHERE id=:id))");
            $pos->execute([':cad'=>$caducidad,':id'=>$nuevo_id]);
            $posicion = $pos->fetchColumn();

            $pdo->prepare("INSERT INTO inventario_log (inventario_id,operacion,cantidad_mov,usuario_id,notas)
                           VALUES (:iid,'registro',:qty,:uid,:nota)")
                ->execute([':iid'=>$nuevo_id,':qty'=>$cantidad,':uid'=>$user_id,
                           ':nota'=>"Posición #$posicion | Cad: $caducidad | Min: $stock_min | Umbral: $dias_alerta días"]);

            // Criterio 1 (stock) + Criterio 1 y 2 (caducidad): verificar al registrar
            verificarAlertaStock($pdo, $nuevo_id, $user_id);
            verificarAlertaCaducidad($pdo, $nuevo_id, $user_id);

            // Leer estado final para el mensaje
            $est = $pdo->prepare("SELECT alerta_activa,alerta_caducidad FROM inventario WHERE id=:id");
            $est->execute([':id'=>$nuevo_id]);
            $est = $est->fetch(PDO::FETCH_ASSOC);

            $alertas = [];
            if ($est['alerta_activa'])    $alertas[] = '⚠️ Stock crítico';
            if ($est['alerta_caducidad'] == 2) $alertas[] = '🔴 Producto VENCIDO';
            elseif ($est['alerta_caducidad'] == 1) $alertas[] = '🟡 Caducidad próxima';

            $alerta_msg = count($alertas) ? ' — '.implode(', ', $alertas).'.' : '';
            $mensaje  = "✅ \"{$nombre}\" registrado en posición #$posicion.$alerta_msg";
            $tipo_msg = count($alertas) ? 'warning' : 'success';
        } else {
            $mensaje = '⚠️ Completa todos los campos obligatorios.';
            $tipo_msg = 'warning';
        }
    }

    // ── DISTRIBUIR ────────────────────────────────────────────
    if ($accion === 'distribuir') {
        $id_prod = intval($_POST['id']            ?? 0);
        $qty_mov = floatval($_POST['cantidad_dist']?? 0);
        if ($id_prod && $qty_mov > 0) {
            $item = $pdo->prepare("SELECT * FROM inventario WHERE id=:id");
            $item->execute([':id'=>$id_prod]);
            $item = $item->fetch(PDO::FETCH_ASSOC);
            if ($item && $qty_mov <= $item['cantidad']) {
                $nueva_qty = $item['cantidad'] - $qty_mov;
                $pdo->prepare("INSERT INTO inventario_log (inventario_id,operacion,cantidad_mov,cantidad_ant,cantidad_nueva,usuario_id)
                               VALUES (:iid,'distribucion',:mov,:ant,:nueva,:uid)")
                    ->execute([':iid'=>$id_prod,':mov'=>$qty_mov,':ant'=>$item['cantidad'],
                               ':nueva'=>$nueva_qty,':uid'=>$user_id]);
                if ($nueva_qty <= 0) {
                    $pdo->prepare("DELETE FROM inventario WHERE id=:id")->execute([':id'=>$id_prod]);
                    $mensaje  = "🚚 \"{$item['nombre']}\" distribuido y agotado.";
                    $tipo_msg = 'success';
                } else {
                    $pdo->prepare("UPDATE inventario SET cantidad=:q WHERE id=:id")
                        ->execute([':q'=>$nueva_qty,':id'=>$id_prod]);
                    verificarAlertaStock($pdo, $id_prod, $user_id);
                    $est = $pdo->prepare("SELECT alerta_activa,stock_minimo FROM inventario WHERE id=:id");
                    $est->execute([':id'=>$id_prod]);
                    $est = $est->fetch(PDO::FETCH_ASSOC);
                    $msg_extra = $est['alerta_activa'] ? " ⚠️ Stock crítico: quedan $nueva_qty (mín: {$est['stock_minimo']})." : '';
                    $mensaje  = "🚚 Distribuidos $qty_mov {$item['unidad']} de \"{$item['nombre']}\".$msg_extra";
                    $tipo_msg = $est['alerta_activa'] ? 'warning' : 'success';
                }
            } else {
                $mensaje = '⚠️ Cantidad no válida.'; $tipo_msg = 'warning';
            }
        }
    }

    // ── ELIMINAR ──────────────────────────────────────────────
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
                $mensaje = "🗑️ \"{$item['nombre']}\" eliminado."; $tipo_msg = 'danger';
            }
        }
    }

    // ── MODIFICAR STOCK MÍNIMO ────────────────────────────────
    if ($accion === 'set_minimo') {
        $id_prod   = intval($_POST['id']      ?? 0);
        $nuevo_min = floatval($_POST['nuevo_min'] ?? 0);
        if ($id_prod && $nuevo_min >= 0) {
            $item = $pdo->prepare("SELECT nombre,cantidad,stock_minimo,unidad FROM inventario WHERE id=:id");
            $item->execute([':id'=>$id_prod]);
            $item = $item->fetch(PDO::FETCH_ASSOC);
            if ($item) {
                $pdo->prepare("UPDATE inventario SET stock_minimo=:m WHERE id=:id")->execute([':m'=>$nuevo_min,':id'=>$id_prod]);
                $pdo->prepare("INSERT INTO inventario_alertas (inventario_id,tipo,cantidad_momento,stock_minimo,usuario_id,nota)
                               VALUES (:iid,'minimo_modificado',:c,:m,:u,:n)")
                    ->execute([':iid'=>$id_prod,':c'=>$item['cantidad'],':m'=>$nuevo_min,':u'=>$user_id,
                               ':n'=>"Minimo: {$item['stock_minimo']} a $nuevo_min"]);
                verificarAlertaStock($pdo, $id_prod, $user_id);
                $est = $pdo->prepare("SELECT alerta_activa FROM inventario WHERE id=:id");
                $est->execute([':id'=>$id_prod]);
                $alerta = $est->fetchColumn();
                $mensaje  = "⚙️ Mínimo de \"{$item['nombre']}\" actualizado a $nuevo_min {$item['unidad']}."
                           .($alerta ? ' ⚠️ Stock crítico.' : ' ✅ Stock normal.');
                $tipo_msg = $alerta ? 'warning' : 'success';
            }
        }
    }

    // ── REABASTECER ───────────────────────────────────────────
    if ($accion === 'reabastecer') {
        $id_prod = intval($_POST['id']            ?? 0);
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
                verificarAlertaStock($pdo, $id_prod, $user_id);
                $est = $pdo->prepare("SELECT alerta_activa,stock_minimo FROM inventario WHERE id=:id");
                $est->execute([':id'=>$id_prod]);
                $est = $est->fetch(PDO::FETCH_ASSOC);
                $mensaje  = "📦 \"{$item['nombre']}\" reabastecido a $nueva_qty {$item['unidad']}."
                           .(!$est['alerta_activa'] ? ' ✅ Alerta de stock desactivada.' : " ⚠️ Aún bajo el mínimo ({$est['stock_minimo']}).");
                $tipo_msg = !$est['alerta_activa'] ? 'success' : 'warning';
            }
        }
    }

    // ── MODIFICAR UMBRAL DE CADUCIDAD ─────────────────────────
    // Criterio 3: al cambiar el umbral recalcula alerta inmediatamente
    if ($accion === 'set_umbral') {
        $id_prod      = intval($_POST['id']          ?? 0);
        $nuevo_umbral = intval($_POST['nuevo_umbral'] ?? 7);
        if ($id_prod && $nuevo_umbral >= 0) {
            $item = $pdo->prepare("SELECT nombre,dias_alerta_caducidad,fecha_caducidad FROM inventario WHERE id=:id");
            $item->execute([':id'=>$id_prod]);
            $item = $item->fetch(PDO::FETCH_ASSOC);
            if ($item) {
                $pdo->prepare("UPDATE inventario SET dias_alerta_caducidad=:u WHERE id=:id")
                    ->execute([':u'=>$nuevo_umbral,':id'=>$id_prod]);
                $pdo->prepare("INSERT INTO inventario_alertas (inventario_id,tipo,cantidad_momento,stock_minimo,usuario_id,nota)
                               VALUES (:iid,'umbral_modificado',0,:u,:uid,:n)")
                    ->execute([':iid'=>$id_prod,':u'=>$nuevo_umbral,':uid'=>$user_id,
                               ':n'=>"Umbral caducidad: {$item['dias_alerta_caducidad']} a $nuevo_umbral dias"]);

                // Criterio 3: recalcular alerta con el nuevo umbral inmediatamente
                verificarAlertaCaducidad($pdo, $id_prod, $user_id);

                $est = $pdo->prepare("SELECT alerta_caducidad FROM inventario WHERE id=:id");
                $est->execute([':id'=>$id_prod]);
                $estado = (int)$est->fetchColumn();
                $estado_txt = match($estado) {
                    2 => ' 🔴 Producto VENCIDO.',
                    1 => " 🟡 Alerta activa: vence en los próximos $nuevo_umbral días.",
                    default => ' ✅ Sin alerta de caducidad.'
                };
                $mensaje  = "📅 Umbral de \"{$item['nombre']}\" actualizado a $nuevo_umbral días.$estado_txt";
                $tipo_msg = $estado > 0 ? 'warning' : 'success';
            }
        }
    }

    $_SESSION['flash_msg']  = $mensaje;
    $_SESSION['flash_tipo'] = $tipo_msg;
    header('Location: inventario.php');
    exit;
}

// Flash message
if (isset($_SESSION['flash_msg'])) {
    $mensaje  = $_SESSION['flash_msg'];
    $tipo_msg = $_SESSION['flash_tipo'] ?? 'info';
    unset($_SESSION['flash_msg'], $_SESSION['flash_tipo']);
}

// ── RECALCULO AUTOMÁTICO EN CADA CARGA ───────────────────────
// Garantiza que productos que llegan a su umbral/vencen sean detectados
// incluso si no hay interacción manual (ej: el día cambia a medianoche)
recalcularTodasCaducidades($pdo, $user_id);

// ── CONSULTAS ────────────────────────────────────────────────
$filtro = $_GET['filtro'] ?? 'todos';
$where  = match($filtro) {
    'criticos_stock' => "WHERE alerta_activa = 1",
    'por_vencer'     => "WHERE alerta_caducidad = 1",
    'vencidos'       => "WHERE alerta_caducidad = 2",
    'todas_alertas'  => "WHERE alerta_activa = 1 OR alerta_caducidad > 0",
    'ok'             => "WHERE alerta_activa = 0 AND alerta_caducidad = 0",
    default          => ''
};

$inventario = $pdo->query("
    SELECT *,
        DATEDIFF(fecha_caducidad, CURDATE()) AS dias_restantes,
        ROW_NUMBER() OVER (ORDER BY fecha_caducidad ASC, fecha_ingreso ASC) AS posicion
    FROM inventario $where
    ORDER BY fecha_caducidad ASC, fecha_ingreso ASC
")->fetchAll(PDO::FETCH_ASSOC);

$stats = $pdo->query("
    SELECT
        COUNT(*)                        AS total,
        SUM(alerta_activa = 1)          AS criticos_stock,
        SUM(alerta_caducidad = 1)       AS por_vencer,
        SUM(alerta_caducidad = 2)       AS vencidos,
        SUM(alerta_activa=0 AND alerta_caducidad=0) AS sin_alertas
    FROM inventario
")->fetch(PDO::FETCH_ASSOC);

// Alertas activas para los dos banners
$alertas_stock = $pdo->query("
    SELECT nombre, cantidad, unidad, stock_minimo
    FROM inventario WHERE alerta_activa = 1 ORDER BY cantidad ASC
")->fetchAll(PDO::FETCH_ASSOC);

$alertas_caducidad = $pdo->query("
    SELECT nombre, cantidad, unidad, fecha_caducidad, dias_alerta_caducidad,
           alerta_caducidad, DATEDIFF(fecha_caducidad, CURDATE()) AS dias_rest
    FROM inventario
    WHERE alerta_caducidad > 0
    ORDER BY alerta_caducidad DESC, fecha_caducidad ASC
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
  --purple:#6b4c94; --purple-bg:#f3eeff;
}
*{margin:0;padding:0;box-sizing:border-box;}
body{font-family:'DM Sans',sans-serif;background:var(--bg);color:var(--ink);min-height:100vh;}

/* NAV */
.nav{background:var(--ink);color:#fff;padding:0 32px;height:60px;display:flex;align-items:center;justify-content:space-between;border-bottom:3px solid var(--green);position:sticky;top:0;z-index:100;}
.nav-brand{font-family:'DM Serif Display',serif;font-size:18px;display:flex;align-items:center;gap:10px;}
.nav-links{display:flex;gap:6px;}
.nav-link{padding:7px 14px;border-radius:8px;color:rgba(255,255,255,.65);font-size:13px;text-decoration:none;transition:all .2s;}
.nav-link:hover,.nav-link.active{background:rgba(255,255,255,.1);color:#fff;}
.nav-user{font-size:12px;color:rgba(255,255,255,.5);font-family:'DM Mono',monospace;}

/* BANNERS */
.banner{border-bottom:2px solid;}
.banner.vacio{display:none;}
.banner-stock   { background:#fff8e1; border-color:#f59e0b; }
.banner-caducidad-warn { background:#fff0f3; border-color:#e57373; }
.banner-header{display:flex;align-items:center;justify-content:space-between;padding:10px 32px;cursor:pointer;user-select:none;}
.banner-left{display:flex;align-items:center;gap:10px;}
.banner-titulo{font-weight:700;font-size:13px;}
.banner-stock .banner-titulo    { color:#92400e; }
.banner-caducidad-warn .banner-titulo { color:#7f1d1d; }
.banner-count{color:#fff;font-size:11px;font-weight:700;padding:2px 8px;border-radius:100px;font-family:'DM Mono',monospace;}
.banner-stock .banner-count    { background:var(--amber); }
.banner-caducidad-warn .banner-count { background:var(--red); }
.banner-toggle{font-size:12px;background:none;border:none;cursor:pointer;font-weight:600;}
.banner-stock .banner-toggle    { color:#92400e; }
.banner-caducidad-warn .banner-toggle { color:#7f1d1d; }
.banner-chips{padding:0 32px 14px;display:flex;flex-wrap:wrap;gap:10px;}
.chip{display:flex;align-items:center;gap:10px;background:#fff;border-radius:10px;padding:10px 14px;font-size:12px;min-width:190px;box-shadow:0 2px 6px rgba(0,0,0,.06);}
.chip-stock    { border:1.5px solid #fbbf24; }
.chip-warn     { border:1.5px solid #f87171; }
.chip-critical { border:1.5px solid #b91c1c; }
.chip-icon{font-size:20px;}
.chip-name{font-weight:700;font-size:13px;color:var(--ink);}
.chip-val{font-family:'DM Mono',monospace;font-weight:700;}
.chip-stock .chip-val  { color:var(--amber); }
.chip-warn .chip-val   { color:var(--red); }
.chip-critical .chip-val { color:#b91c1c; }
.chip-sub{color:var(--ink3);font-size:11px;}

/* LAYOUT */
.app{display:grid;grid-template-columns:300px 1fr;min-height:calc(100vh - 60px);}
.sidebar{background:var(--surface);border-right:1px solid var(--border);padding:20px;overflow-y:auto;max-height:calc(100vh - 60px);position:sticky;top:60px;display:flex;flex-direction:column;}
.ss{border-bottom:1px solid var(--border);padding-bottom:18px;margin-bottom:18px;}
.ss:last-child{border-bottom:none;margin-bottom:0;}
.ss-title{font-family:'DM Serif Display',serif;font-size:15px;margin-bottom:14px;}

/* FORM */
.fg{display:flex;flex-direction:column;gap:4px;margin-bottom:10px;}
.fl{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink2);}
.fi,.fs{border:1.5px solid var(--border2);background:var(--surface2);border-radius:9px;padding:9px 12px;font-family:'DM Sans',sans-serif;font-size:13px;color:var(--ink);outline:none;width:100%;transition:border-color .2s;}
.fi:focus,.fs:focus{border-color:var(--green);box-shadow:0 0 0 3px rgba(45,122,58,.1);}
.fh{font-size:10px;color:var(--ink3);font-family:'DM Mono',monospace;}
.form-row{display:grid;grid-template-columns:1fr 1fr;gap:8px;}
.btn-add{width:100%;padding:11px;background:var(--green);color:#fff;border:none;border-radius:10px;font-family:'DM Sans',sans-serif;font-size:13px;font-weight:700;cursor:pointer;transition:all .2s;}
.btn-add:hover{background:#236130;transform:translateY(-1px);box-shadow:0 6px 16px rgba(45,122,58,.3);}

/* STATS */
.stat-row{display:flex;justify-content:space-between;align-items:center;padding:8px 12px;background:var(--surface2);border-radius:9px;border:1px solid var(--border);margin-bottom:6px;}
.stat-row.s-red   {background:var(--red-bg);border-color:rgba(192,57,43,.2);}
.stat-row.s-amber {background:var(--amber-bg);border-color:rgba(184,106,0,.2);}
.sr-label{font-size:12px;color:var(--ink2);}
.sr-val{font-family:'DM Mono',monospace;font-size:13px;font-weight:600;}

/* MAIN */
.main{padding:20px 24px;}
.topbar{display:flex;align-items:center;justify-content:space-between;margin-bottom:18px;flex-wrap:wrap;gap:10px;}
.main-title{font-family:'DM Serif Display',serif;font-size:22px;}
.main-title em{color:var(--green);}
.sub-info{font-size:11px;color:var(--ink3);font-family:'DM Mono',monospace;margin-top:2px;}
.filters{display:flex;gap:6px;flex-wrap:wrap;}
.f-btn{padding:6px 13px;border-radius:100px;border:1.5px solid var(--border2);background:var(--surface);font-size:12px;font-weight:600;color:var(--ink2);cursor:pointer;text-decoration:none;transition:all .2s;}
.f-btn:hover:not(.fa):not(.fr):not(.fv):not(.fw):not(.fok){background:var(--surface2);}
.fa{background:var(--ink);color:#fff;border-color:var(--ink);}
.fr{background:var(--red);color:#fff;border-color:var(--red);}
.fv{background:#b91c1c;color:#fff;border-color:#b91c1c;}
.fw{background:var(--amber);color:#fff;border-color:var(--amber);}
.fok{background:var(--green);color:#fff;border-color:var(--green);}

.alert-msg{padding:12px 18px;border-radius:10px;font-size:13px;margin-bottom:16px;font-weight:500;}
.alert-success{background:var(--green-bg);border:1px solid rgba(45,122,58,.25);color:var(--green);}
.alert-warning {background:var(--amber-bg);border:1px solid rgba(184,106,0,.25);color:var(--amber);}
.alert-danger  {background:var(--red-bg);  border:1px solid rgba(192,57,43,.25); color:var(--red);}

/* TABLE */
.table-wrap{background:var(--surface);border:1px solid var(--border);border-radius:14px;overflow:hidden;box-shadow:0 2px 10px rgba(0,0,0,.05);}
table{width:100%;border-collapse:collapse;}
thead tr{background:var(--surface2);border-bottom:2px solid var(--border);}
th{padding:10px;text-align:left;font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink2);white-space:nowrap;}
td{padding:11px 10px;font-size:13px;border-bottom:1px solid var(--border);vertical-align:middle;}
tr:last-child td{border-bottom:none;}
tr:hover td{background:var(--surface2);}
tr.row-vencido td { background:#fff5f5; }
tr.row-pv td     { background:#fffbf0; }
tr.row-cs td     { background:#fff8f8; }
tr.row-vencido:hover td { background:var(--red-bg); }
tr.row-pv:hover td      { background:var(--amber-bg); }
tr.row-cs:hover td      { background:var(--red-bg); }

.pos-pill{width:26px;height:26px;border-radius:7px;background:var(--surface2);border:1px solid var(--border);display:flex;align-items:center;justify-content:center;font-size:11px;font-weight:700;color:var(--ink2);font-family:'DM Mono',monospace;}
.pos-pill.top1{background:#fef9e7;border-color:#f0c050;color:#856404;}
.pname{font-weight:600;font-size:13px;}
.pcat{display:inline-block;margin-top:3px;padding:2px 7px;border-radius:5px;font-size:10px;font-weight:700;}
.cat-granos{background:#f3eeff;color:#6b4c94;} .cat-verduras{background:#e8f5eb;color:#2d7a3a;}
.cat-lacteos{background:#fff3e0;color:#b86a00;} .cat-enlatados{background:#e8f1f8;color:#1a5276;}
.cat-carnes{background:#fdf0e8;color:#8b4513;} .cat-otros{background:#f3f4f6;color:#6b7280;}
.mono{font-family:'DM Mono',monospace;font-size:12px;}

/* STOCK BAR */
.stock-wrap{display:flex;flex-direction:column;gap:4px;min-width:80px;}
.sbar-bg{background:var(--surface2);border-radius:100px;height:5px;overflow:hidden;border:1px solid var(--border);}
.sbar{height:100%;border-radius:100px;transition:width .4s;}
.sbar-ok{background:var(--green);} .sbar-w{background:var(--amber);}
.sbar-c{background:var(--red);animation:pulsebar 1.5s ease-in-out infinite;}
@keyframes pulsebar{0%,100%{opacity:1}50%{opacity:.4}}

/* ALERTA BADGES */
.badges{display:flex;flex-direction:column;gap:4px;}
.abadge{display:inline-flex;align-items:center;gap:4px;padding:3px 8px;border-radius:6px;font-size:10px;font-weight:700;font-family:'DM Mono',monospace;white-space:nowrap;}
.ab-critico  {background:var(--red-bg);color:var(--red);border:1px solid rgba(192,57,43,.3);animation:blink 2s ease-in-out infinite;}
.ab-vencido  {background:#fce4ec;color:#b71c1c;border:1px solid #ef9a9a;animation:blink 1.2s ease-in-out infinite;}
.ab-pv       {background:var(--amber-bg);color:var(--amber);border:1px solid rgba(184,106,0,.3);}
.ab-ok       {background:var(--green-bg);color:var(--green);}
@keyframes blink{0%,100%{opacity:1}50%{opacity:.5}}

/* CADUCIDAD CELL */
.cad-cell{display:flex;flex-direction:column;gap:2px;}
.cad-date{font-family:'DM Mono',monospace;font-size:12px;}
.cad-ok{color:var(--green);} .cad-w{color:var(--amber);font-weight:600;} .cad-r{color:var(--red);font-weight:700;}
.cad-dias{font-size:10px;font-family:'DM Mono',monospace;}
.umbral-tag{display:inline-flex;align-items:center;gap:3px;padding:2px 6px;border-radius:5px;background:var(--surface2);border:1px solid var(--border);font-size:9px;font-family:'DM Mono',monospace;color:var(--ink3);margin-top:2px;}

/* ACTIONS */
.action-cell{display:flex;gap:4px;flex-wrap:wrap;}
.btn-ac{padding:4px 7px;border-radius:6px;border:none;font-size:10px;font-weight:700;cursor:pointer;transition:all .2s;font-family:'DM Sans',sans-serif;white-space:nowrap;}
.btn-dist{background:var(--blue-bg);color:var(--blue);}   .btn-dist:hover{background:var(--blue);color:#fff;}
.btn-reab{background:var(--green-bg);color:var(--green);} .btn-reab:hover{background:var(--green);color:#fff;}
.btn-smin{background:#f3f4f6;color:var(--ink2);}          .btn-smin:hover{background:var(--ink);color:#fff;}
.btn-scad{background:var(--purple-bg);color:var(--purple);}.btn-scad:hover{background:var(--purple);color:#fff;}
.btn-del{width:26px;height:26px;border-radius:6px;border:none;background:var(--red-bg);color:var(--red);font-size:12px;cursor:pointer;transition:all .2s;display:flex;align-items:center;justify-content:center;}
.btn-del:hover{background:var(--red);color:#fff;}

.empty{text-align:center;padding:50px 20px;color:var(--ink3);}
.empty-icon{font-size:44px;margin-bottom:10px;}
.empty-txt{font-family:'DM Serif Display',serif;font-size:18px;color:var(--ink2);}

/* MODAL */
.modal-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:500;align-items:center;justify-content:center;backdrop-filter:blur(4px);}
.modal-overlay.open{display:flex;}
.modal{background:var(--surface);border-radius:18px;padding:26px;width:350px;max-width:95vw;border:1px solid var(--border);box-shadow:0 20px 50px rgba(0,0,0,.2);}
.modal-title{font-family:'DM Serif Display',serif;font-size:17px;margin-bottom:4px;}
.modal-sub{font-size:12px;color:var(--ink2);margin-bottom:14px;line-height:1.5;}
.modal-btns{display:flex;gap:10px;margin-top:12px;}
.btn-cancel{flex:1;padding:10px;border:1.5px solid var(--border2);border-radius:9px;background:none;font-family:'DM Sans',sans-serif;font-size:13px;cursor:pointer;}
.btn-confirm{flex:1;padding:10px;border:none;border-radius:9px;background:var(--blue);color:#fff;font-family:'DM Sans',sans-serif;font-size:13px;font-weight:700;cursor:pointer;}
.btn-confirm-g{background:var(--green);}
.btn-confirm-p{background:var(--purple);}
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

<!-- ══ BANNER: ALERTAS DE STOCK ══ -->
<div class="banner banner-stock <?= empty($alertas_stock)?'vacio':'' ?>" id="bannerStock">
  <div class="banner-header" onclick="toggleBanner('bannerStock','btnStock')">
    <div class="banner-left">
      <span>⚠️</span>
      <span class="banner-titulo">Alertas de stock crítico</span>
      <span class="banner-count"><?= count($alertas_stock) ?></span>
    </div>
    <button class="banner-toggle" id="btnStock">▲ Ocultar</button>
  </div>
  <div class="banner-chips" id="chipsStock">
    <?php foreach ($alertas_stock as $a): ?>
    <div class="chip chip-stock">
      <span class="chip-icon">🚨</span>
      <div>
        <div class="chip-name"><?= htmlspecialchars($a['nombre']) ?></div>
        <div class="chip-val"><?= $a['cantidad']+0 ?> <?= $a['unidad'] ?> restantes</div>
        <div class="chip-sub">Mínimo: <?= $a['stock_minimo']+0 ?> <?= $a['unidad'] ?></div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
</div>

<!-- ══ BANNER: ALERTAS DE CADUCIDAD ══ -->
<div class="banner banner-caducidad-warn <?= empty($alertas_caducidad)?'vacio':'' ?>" id="bannerCad">
  <div class="banner-header" onclick="toggleBanner('bannerCad','btnCad')">
    <div class="banner-left">
      <span>📅</span>
      <span class="banner-titulo">Alertas de caducidad</span>
      <span class="banner-count"><?= count($alertas_caducidad) ?></span>
    </div>
    <button class="banner-toggle" id="btnCad">▲ Ocultar</button>
  </div>
  <div class="banner-chips" id="chipsCad">
    <?php foreach ($alertas_caducidad as $a):
      $d = (int)$a['dias_rest'];
      $es_vencido = $a['alerta_caducidad'] == 2;
      $cls = $es_vencido ? 'chip-critical' : 'chip-warn';
      $icono = $es_vencido ? '🔴' : '🟡';
      $dias_txt = $d < 0 ? 'Venció hace '.abs($d).' día(s)' : ($d === 0 ? 'Vence HOY' : "Vence en $d día(s)");
    ?>
    <div class="chip <?= $cls ?>">
      <span class="chip-icon"><?= $icono ?></span>
      <div>
        <div class="chip-name"><?= htmlspecialchars($a['nombre']) ?></div>
        <div class="chip-val"><?= $dias_txt ?></div>
        <div class="chip-sub">Umbral: <?= $a['dias_alerta_caducidad'] ?> días | <?= $a['cantidad']+0 ?> <?= $a['unidad'] ?></div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
</div>

<div class="app">

  <!-- SIDEBAR -->
  <aside class="sidebar">

    <!-- FORM REGISTRO -->
    <div class="ss">
      <div class="ss-title">📥 Registrar donación</div>
      <form method="POST">
        <input type="hidden" name="accion" value="registrar">
        <div class="fg">
          <label class="fl">Nombre *</label>
          <input class="fi" type="text" name="nombre" placeholder="Ej: Frijoles negros" required>
        </div>
        <div class="fg">
          <label class="fl">Categoría *</label>
          <select class="fs" name="categoria" required>
            <option value="">— Seleccionar —</option>
            <option value="granos">🌾 Granos</option>
            <option value="verduras">🥦 Verduras y frutas</option>
            <option value="lacteos">🥛 Lácteos</option>
            <option value="enlatados">🥫 Enlatados</option>
            <option value="carnes">🥩 Carnes</option>
            <option value="otros">📦 Otros</option>
          </select>
        </div>
        <div class="form-row">
          <div class="fg">
            <label class="fl">Cantidad *</label>
            <input class="fi" type="number" name="cantidad" min="0.1" step="0.1" placeholder="25" required>
          </div>
          <div class="fg">
            <label class="fl">Unidad</label>
            <select class="fs" name="unidad">
              <option value="kg">kg</option><option value="lt">lt</option>
              <option value="pzs">pzs</option><option value="cajas">cajas</option>
              <option value="bolsas">bolsas</option>
            </select>
          </div>
        </div>
        <div class="fg">
          <label class="fl">Fecha de caducidad *</label>
          <input class="fi" type="date" name="caducidad" min="<?= date('Y-m-d') ?>" required>
        </div>
        <div class="form-row">
          <div class="fg">
            <label class="fl">⚠️ Stock mínimo</label>
            <input class="fi" type="number" name="stock_minimo" min="0" step="0.1" value="10">
            <span class="fh">Alerta si baja de este valor</span>
          </div>
          <div class="fg">
            <label class="fl">📅 Días alerta cad.</label>
            <input class="fi" type="number" name="dias_alerta_caducidad" min="1" value="7">
            <span class="fh">Anticipa la alerta N días antes</span>
          </div>
        </div>
        <div class="fg">
          <label class="fl">Donante</label>
          <input class="fi" type="text" name="donante" placeholder="Nombre o empresa">
        </div>
        <button type="submit" class="btn-add">➕ Registrar donación</button>
      </form>
    </div>

    <!-- STATS -->
    <div class="ss">
      <div class="ss-title">📊 Resumen</div>
      <div class="stat-row"><span class="sr-label">Total productos</span><span class="sr-val"><?= $stats['total']??0 ?></span></div>
      <div class="stat-row s-red"><span class="sr-label">🚨 Stock crítico</span><span class="sr-val" style="color:var(--red)"><?= $stats['criticos_stock']??0 ?></span></div>
      <div class="stat-row s-red"><span class="sr-label">🔴 Productos vencidos</span><span class="sr-val" style="color:#b71c1c"><?= $stats['vencidos']??0 ?></span></div>
      <div class="stat-row s-amber"><span class="sr-label">🟡 Por vencer (umbral)</span><span class="sr-val" style="color:var(--amber)"><?= $stats['por_vencer']??0 ?></span></div>
      <div class="stat-row"><span class="sr-label">✅ Sin alertas</span><span class="sr-val" style="color:var(--green)"><?= $stats['sin_alertas']??0 ?></span></div>
    </div>

  </aside>

  <!-- MAIN -->
  <main class="main">
    <div class="topbar">
      <div>
        <div class="main-title">Inventario <em>ordenado</em></div>
        <div class="sub-info">Actualizado · <?= date('d/m/Y H:i:s') ?></div>
      </div>
      <div class="filters">
        <a href="?filtro=todos"          class="f-btn <?= $filtro==='todos'         ?'fa':'' ?>">Todos</a>
        <a href="?filtro=todas_alertas"  class="f-btn <?= $filtro==='todas_alertas' ?'fr':'' ?>">🔔 Con alertas</a>
        <a href="?filtro=criticos_stock" class="f-btn <?= $filtro==='criticos_stock'?'fr':'' ?>">🚨 Stock crítico</a>
        <a href="?filtro=vencidos"       class="f-btn <?= $filtro==='vencidos'      ?'fv':'' ?>">🔴 Vencidos</a>
        <a href="?filtro=por_vencer"     class="f-btn <?= $filtro==='por_vencer'    ?'fw':'' ?>">🟡 Por vencer</a>
        <a href="?filtro=ok"             class="f-btn <?= $filtro==='ok'            ?'fok':'' ?>">✅ Sin alertas</a>
      </div>
    </div>

    <?php if ($mensaje): ?>
    <div class="alert-msg alert-<?= $tipo_msg ?>"><?= htmlspecialchars($mensaje) ?></div>
    <?php endif; ?>

    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>#</th>
            <th>Producto</th>
            <th>Stock</th>
            <th>📅 Caducidad</th>
            <th>Alerta stock</th>
            <th>Alerta caducidad</th>
            <th>Donante</th>
            <th>Acciones</th>
          </tr>
        </thead>
        <tbody>
        <?php if (empty($inventario)): ?>
          <tr><td colspan="8">
            <div class="empty">
              <div class="empty-icon">📦</div>
              <div class="empty-txt">Sin productos<?= $filtro!=='todos'?' en este filtro':'' ?></div>
            </div>
          </td></tr>
        <?php else: ?>
          <?php foreach ($inventario as $item):
            $dias     = (int)$item['dias_restantes'];
            $pos      = (int)$item['posicion'];
            $es_cs    = (bool)$item['alerta_activa'];
            $ac       = (int)$item['alerta_caducidad'];

            // Color de caducidad
            $cad_cls  = $dias < 0 ? 'cad-r' : ($ac === 1 ? 'cad-w' : 'cad-ok');
            $dias_txt = $dias < 0
                ? 'Venció hace '.abs($dias).'d'
                : ($dias === 0 ? 'Vence HOY' : "$dias días restantes");

            // Fila highlight
            $row_cls  = '';
            if ($ac === 2)    $row_cls = 'row-vencido';
            elseif ($ac === 1)$row_cls = 'row-pv';
            elseif ($es_cs)   $row_cls = 'row-cs';

            // Barra stock
            $pct      = $item['stock_minimo']>0 ? min(100,round(($item['cantidad']/($item['stock_minimo']*2))*100)) : 100;
            $bar_cls  = $es_cs ? 'sbar-c' : ($pct<70 ? 'sbar-w' : 'sbar-ok');
          ?>
          <tr class="<?= $row_cls ?>">
            <td><div class="pos-pill <?= $pos===1?'top1':'' ?>"><?= $pos ?></div></td>
            <td>
              <div class="pname"><?= htmlspecialchars($item['nombre']) ?></div>
              <span class="pcat cat-<?= $item['categoria'] ?>"><?= ucfirst($item['categoria']) ?></span>
            </td>
            <td>
              <div class="stock-wrap">
                <div class="mono" style="color:<?= $es_cs?'var(--red)':'var(--ink)' ?>;font-weight:<?= $es_cs?700:400 ?>">
                  <?= $item['cantidad']+0 ?> <span style="color:var(--ink3)"><?= $item['unidad'] ?></span>
                </div>
                <div class="sbar-bg"><div class="sbar <?= $bar_cls ?>" style="width:<?= $pct ?>%"></div></div>
                <div class="mono" style="font-size:10px;color:var(--ink3)">mín <?= $item['stock_minimo']+0 ?></div>
              </div>
            </td>
            <td>
              <div class="cad-cell">
                <div class="cad-date <?= $cad_cls ?>"><?= date('d/m/Y', strtotime($item['fecha_caducidad'])) ?></div>
                <div class="cad-dias <?= $cad_cls ?>"><?= $dias_txt ?></div>
                <div class="umbral-tag">⏱ umbral <?= $item['dias_alerta_caducidad'] ?>d</div>
              </div>
            </td>
            <td>
              <?php if ($es_cs): ?>
                <span class="abadge ab-critico">🚨 CRÍTICO</span>
              <?php else: ?>
                <span class="abadge ab-ok">✅ Normal</span>
              <?php endif; ?>
            </td>
            <td>
              <div class="badges">
                <?php if ($ac === 2): ?>
                  <span class="abadge ab-vencido">🔴 VENCIDO</span>
                <?php elseif ($ac === 1): ?>
                  <span class="abadge ab-pv">🟡 Por vencer</span>
                <?php else: ?>
                  <span class="abadge ab-ok">✅ Vigente</span>
                <?php endif; ?>
              </div>
            </td>
            <td style="font-size:12px;color:var(--ink2)"><?= htmlspecialchars($item['donante']) ?></td>
            <td>
              <div class="action-cell">
                <button class="btn-ac btn-dist"
                  onclick="openModal('dist',<?= $item['id'] ?>,'<?= addslashes($item['nombre']) ?>',<?= $item['cantidad'] ?>,'<?= $item['unidad'] ?>')">
                  🚚
                </button>
                <button class="btn-ac btn-reab"
                  onclick="openModal('reab',<?= $item['id'] ?>,'<?= addslashes($item['nombre']) ?>',<?= $item['cantidad'] ?>,'<?= $item['unidad'] ?>')">
                  📦
                </button>
                <button class="btn-ac btn-smin"
                  onclick="openModal('min',<?= $item['id'] ?>,'<?= addslashes($item['nombre']) ?>',<?= $item['stock_minimo'] ?>,'<?= $item['unidad'] ?>')">
                  ⚙️
                </button>
                <button class="btn-ac btn-scad"
                  onclick="openModal('cad',<?= $item['id'] ?>,'<?= addslashes($item['nombre']) ?>',<?= $item['dias_alerta_caducidad'] ?>,'días')">
                  📅
                </button>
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

<!-- MODAL: DISTRIBUIR -->
<div class="modal-overlay" id="mDist">
  <div class="modal">
    <div class="modal-title">🚚 Distribuir producto</div>
    <div class="modal-sub" id="mDistSub">—</div>
    <form method="POST">
      <input type="hidden" name="accion" value="distribuir">
      <input type="hidden" name="id" id="mDistId">
      <div class="fg">
        <label class="fl">Cantidad a distribuir</label>
        <input class="fi" type="number" name="cantidad_dist" id="mDistQty" min="0.1" step="0.1" required>
        <span class="fh" id="mDistHint">—</span>
      </div>
      <div class="modal-btns">
        <button type="button" class="btn-cancel" onclick="closeModals()">Cancelar</button>
        <button type="submit" class="btn-confirm">✅ Confirmar</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL: REABASTECER -->
<div class="modal-overlay" id="mReab">
  <div class="modal">
    <div class="modal-title">📦 Reabastecer</div>
    <div class="modal-sub" id="mReabSub">—</div>
    <form method="POST">
      <input type="hidden" name="accion" value="reabastecer">
      <input type="hidden" name="id" id="mReabId">
      <div class="fg">
        <label class="fl">Cantidad a agregar</label>
        <input class="fi" type="number" name="cantidad_add" id="mReabQty" min="0.1" step="0.1" required>
        <span class="fh">Si supera el mínimo la alerta de stock se desactiva automáticamente.</span>
      </div>
      <div class="modal-btns">
        <button type="button" class="btn-cancel" onclick="closeModals()">Cancelar</button>
        <button type="submit" class="btn-confirm btn-confirm-g">📦 Reabastecer</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL: STOCK MÍNIMO -->
<div class="modal-overlay" id="mMin">
  <div class="modal">
    <div class="modal-title">⚙️ Modificar stock mínimo</div>
    <div class="modal-sub" id="mMinSub">—</div>
    <form method="POST">
      <input type="hidden" name="accion" value="set_minimo">
      <input type="hidden" name="id" id="mMinId">
      <div class="fg">
        <label class="fl">Nuevo nivel mínimo</label>
        <input class="fi" type="number" name="nuevo_min" id="mMinVal" min="0" step="0.1" required>
        <span class="fh">La alerta de stock se recalcula al instante.</span>
      </div>
      <div class="modal-btns">
        <button type="button" class="btn-cancel" onclick="closeModals()">Cancelar</button>
        <button type="submit" class="btn-confirm">⚙️ Actualizar</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL: UMBRAL CADUCIDAD -->
<div class="modal-overlay" id="mCad">
  <div class="modal">
    <div class="modal-title">📅 Modificar umbral de caducidad</div>
    <div class="modal-sub" id="mCadSub">—</div>
    <form method="POST">
      <input type="hidden" name="accion" value="set_umbral">
      <input type="hidden" name="id" id="mCadId">
      <div class="fg">
        <label class="fl">Días de anticipación</label>
        <input class="fi" type="number" name="nuevo_umbral" id="mCadVal" min="1" max="365" required>
        <span class="fh">El sistema recalcula la alerta de caducidad inmediatamente con el nuevo valor. Criterio 3.</span>
      </div>
      <div class="modal-btns">
        <button type="button" class="btn-cancel" onclick="closeModals()">Cancelar</button>
        <button type="submit" class="btn-confirm btn-confirm-p">📅 Actualizar umbral</button>
      </div>
    </form>
  </div>
</div>

<script>
function openModal(tipo, id, nombre, val, unidad) {
  closeModals();
  const map = { dist:'mDist', reab:'mReab', min:'mMin', cad:'mCad' };
  const m = document.getElementById(map[tipo]);
  if (!m) return;

  if (tipo === 'dist') {
    document.getElementById('mDistId').value  = id;
    document.getElementById('mDistQty').max   = val;
    document.getElementById('mDistQty').value = '';
    document.getElementById('mDistSub').textContent  = `Producto: ${nombre}`;
    document.getElementById('mDistHint').textContent = `Disponible: ${val} ${unidad}`;
  }
  if (tipo === 'reab') {
    document.getElementById('mReabId').value  = id;
    document.getElementById('mReabQty').value = '';
    document.getElementById('mReabSub').textContent = `Producto: ${nombre} | Stock actual: ${val} ${unidad}`;
  }
  if (tipo === 'min') {
    document.getElementById('mMinId').value  = id;
    document.getElementById('mMinVal').value = val;
    document.getElementById('mMinSub').textContent = `Producto: ${nombre} | Mínimo actual: ${val} ${unidad}`;
  }
  if (tipo === 'cad') {
    document.getElementById('mCadId').value  = id;
    document.getElementById('mCadVal').value = val;
    document.getElementById('mCadSub').textContent = `Producto: ${nombre} | Umbral actual: ${val} ${unidad}`;
  }
  m.classList.add('open');
}

function closeModals() {
  document.querySelectorAll('.modal-overlay').forEach(m => m.classList.remove('open'));
}
document.querySelectorAll('.modal-overlay').forEach(m => {
  m.addEventListener('click', e => { if (e.target === m) closeModals(); });
});

// Banners colapsables
const bannerState = {};
function toggleBanner(bannerId, btnId) {
  const chips = document.getElementById(bannerId).querySelector('[id^="chips"]');
  const btn   = document.getElementById(btnId);
  bannerState[bannerId] = !bannerState[bannerId];
  const visible = !bannerState[bannerId];
  chips.style.display = visible ? 'flex' : 'none';
  btn.textContent = visible ? '▲ Ocultar' : '▼ Ver alertas';
}
</script>
</body>
</html>