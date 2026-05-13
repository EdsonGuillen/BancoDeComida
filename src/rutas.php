<?php
// ============================================================
//  BANCO DE COMIDA — src/rutas.php
//  Módulo de Rutas Optimizadas para Coordinador de Rutas
//
//  ALGORITMO: Nearest Neighbor Heuristic (vecino más cercano)
//  - Parte desde la bodega (origen)
//  - En cada paso elige el punto no visitado más "cercano"
//    (distancia estimada por similitud de dirección/orden)
//  - Genera la ruta optimizada y 2 alternativas:
//    1. Por prioridad de beneficiarios
//    2. Orden manual configurado
// ============================================================

session_start();
if (!isset($_SESSION['user_id']))     { header('Location: index.php'); exit; }
if ((int)$_SESSION['role_id'] !== 3) { header('Location: index.php?error=sin_permiso'); exit; }

require_once 'db.php';

$user_id  = $_SESSION['user_id'];
$mensaje  = '';
$tipo_msg = '';

// ============================================================
//  ALGORITMO DE OPTIMIZACIÓN — Nearest Neighbor
//  Usa orden_manual como proxy de "distancia" (posición geográfica
//  estimada). En un sistema real se usaría API de mapas.
//  Genera 3 variantes de ruta para el mismo conjunto de puntos.
// ============================================================
function calcularDistanciaEstimada($a, $b) {
    // Distancia estimada basada en diferencia de orden_manual
    // (simula proximidad geográfica sin coordenadas reales)
    $diff = abs($a['orden_manual'] - $b['orden_manual']);
    // Distancia base + variación por tipo de punto
    $base = $diff * 1.8; // km estimados por "posición"
    return max(0.5, $base);
}

function calcularTiempoEstimado($km) {
    // Velocidad promedio urbana: 25 km/h + 5 min por parada
    return (int)(($km / 25) * 60) + 5;
}

function algoritmoNearestNeighbor($puntos, $origen) {
    $visitados  = [$origen['id']];
    $ruta       = [$origen];
    $disponibles = array_filter($puntos, fn($p) => $p['id'] !== $origen['id']);

    $actual = $origen;

    while (!empty($disponibles)) {
        $min_dist   = PHP_INT_MAX;
        $siguiente  = null;
        $sig_key    = null;

        foreach ($disponibles as $key => $punto) {
            $dist = calcularDistanciaEstimada($actual, $punto);
            if ($dist < $min_dist) {
                $min_dist  = $dist;
                $siguiente = $punto;
                $sig_key   = $key;
            }
        }

        if ($siguiente) {
            $ruta[] = $siguiente;
            $visitados[] = $siguiente['id'];
            unset($disponibles[$sig_key]);
            $actual = $siguiente;
        } else break;
    }

    // Volver al origen
    $ruta[] = $origen;
    return $ruta;
}

function calcularMetricas($ruta) {
    $total_km  = 0;
    $total_min = 5; // tiempo de carga inicial en bodega
    for ($i = 1; $i < count($ruta); $i++) {
        $km        = calcularDistanciaEstimada($ruta[$i-1], $ruta[$i]);
        $total_km += $km;
        $total_min += calcularTiempoEstimado($km);
    }
    return ['km' => round($total_km, 2), 'min' => $total_min];
}

// ============================================================
//  ACCIONES POST
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';

    // ── AGREGAR PUNTO ─────────────────────────────────────────
    if ($accion === 'agregar_punto') {
        $nombre    = trim($_POST['nombre']    ?? '');
        $direccion = trim($_POST['direccion'] ?? '');
        $tipo      = trim($_POST['tipo']      ?? 'punto_entrega');
        $es_origen = intval($_POST['es_origen'] ?? 0);
        $notas     = trim($_POST['notas']     ?? '');

        if ($nombre && $direccion) {
            // Orden manual = siguiente disponible
            $max_orden = $pdo->query("SELECT COALESCE(MAX(orden_manual),0)+1 FROM puntos_ruta")->fetchColumn();
            $pdo->prepare("INSERT INTO puntos_ruta (nombre,direccion,tipo,es_origen,orden_manual,notas) VALUES (:n,:d,:t,:eo,:om,:no)")
                ->execute([':n'=>$nombre,':d'=>$direccion,':t'=>$tipo,':eo'=>$es_origen,':om'=>$max_orden,':no'=>$notas]);
            $mensaje  = "Punto \"$nombre\" agregado correctamente.";
            $tipo_msg = 'success';
        } else {
            $mensaje  = 'Completa nombre y dirección.';
            $tipo_msg = 'warning';
        }
    }

    // ── ELIMINAR PUNTO ────────────────────────────────────────
    if ($accion === 'eliminar_punto') {
        $id = intval($_POST['id'] ?? 0);
        if ($id) {
            $p = $pdo->prepare("SELECT nombre FROM puntos_ruta WHERE id=:id");
            $p->execute([':id'=>$id]);
            $p = $p->fetch(PDO::FETCH_ASSOC);
            $pdo->prepare("DELETE FROM puntos_ruta WHERE id=:id")->execute([':id'=>$id]);
            $mensaje  = "Punto \"{$p['nombre']}\" eliminado.";
            $tipo_msg = 'danger';
        }
    }

    // ── GUARDAR RUTA GENERADA ─────────────────────────────────
    if ($accion === 'guardar_ruta') {
        $nombre      = trim($_POST['nombre_ruta'] ?? 'Ruta '.date('d/m/Y'));
        $tipo        = trim($_POST['tipo_ruta']   ?? 'optimizada');
        $fecha_ejec  = trim($_POST['fecha_ejecucion'] ?? '');
        $notas       = trim($_POST['notas']       ?? '');
        $puntos_ids  = $_POST['puntos_ids']       ?? [];
        $dist_km     = floatval($_POST['distancia_km'] ?? 0);
        $tiempo_min  = intval($_POST['tiempo_min']    ?? 0);

        if (!empty($puntos_ids)) {
            $pdo->prepare("INSERT INTO rutas (nombre,tipo,estado,coordinador_id,fecha_ejecucion,distancia_total_km,tiempo_estimado_min,notas)
                           VALUES (:n,:t,'propuesta',:uid,:fe,:dk,:tm,:no)")
                ->execute([':n'=>$nombre,':t'=>$tipo,':uid'=>$user_id,
                           ':fe'=>$fecha_ejec?:null,':dk'=>$dist_km,':tm'=>$tiempo_min,':no'=>$notas]);
            $ruta_id = $pdo->lastInsertId();

            $stmt_p = $pdo->prepare("INSERT INTO ruta_paradas (ruta_id,punto_id,orden,distancia_desde_anterior_km,tiempo_desde_anterior_min)
                                     VALUES (:rid,:pid,:ord,:dk,:tm)");
            foreach ($puntos_ids as $idx => $pid) {
                $stmt_p->execute([':rid'=>$ruta_id,':pid'=>$pid,':ord'=>$idx+1,
                                  ':dk'=>floatval($_POST['dist_parada'][$pid] ?? 0),
                                  ':tm'=>intval($_POST['tiempo_parada'][$pid] ?? 0)]);
            }
            $mensaje  = "Ruta \"$nombre\" guardada correctamente.";
            $tipo_msg = 'success';
        }
    }

    // ── CAMBIAR ESTADO RUTA ───────────────────────────────────
    if ($accion === 'cambiar_estado') {
        $id     = intval($_POST['id']     ?? 0);
        $estado = trim($_POST['estado']   ?? '');
        if ($id && in_array($estado, ['propuesta','activa','completada','cancelada'])) {
            $pdo->prepare("UPDATE rutas SET estado=:e WHERE id=:id")->execute([':e'=>$estado,':id'=>$id]);
            $mensaje  = "Estado actualizado.";
            $tipo_msg = 'success';
        }
    }

    // ── ELIMINAR RUTA ─────────────────────────────────────────
    if ($accion === 'eliminar_ruta') {
        $id = intval($_POST['id'] ?? 0);
        if ($id) {
            $r = $pdo->prepare("SELECT nombre FROM rutas WHERE id=:id");
            $r->execute([':id'=>$id]);
            $r = $r->fetch(PDO::FETCH_ASSOC);
            $pdo->prepare("DELETE FROM rutas WHERE id=:id")->execute([':id'=>$id]);
            $mensaje  = "Ruta \"{$r['nombre']}\" eliminada.";
            $tipo_msg = 'danger';
        }
    }

    $_SESSION['flash_msg']  = $mensaje;
    $_SESSION['flash_tipo'] = $tipo_msg;
    header('Location: rutas.php');
    exit;
}

if (isset($_SESSION['flash_msg'])) {
    $mensaje  = $_SESSION['flash_msg'];
    $tipo_msg = $_SESSION['flash_tipo'] ?? 'info';
    unset($_SESSION['flash_msg'], $_SESSION['flash_tipo']);
}

// ── DATOS ─────────────────────────────────────────────────────
$puntos = $pdo->query("SELECT * FROM puntos_ruta WHERE activo=1 ORDER BY es_origen DESC, orden_manual ASC")->fetchAll(PDO::FETCH_ASSOC);
$origen = null;
$puntos_destino = [];
foreach ($puntos as $p) {
    if ($p['es_origen']) $origen = $p;
    else $puntos_destino[] = $p;
}

// GENERAR LAS 3 VARIANTES SI HAY PUNTOS
$ruta_optimizada  = [];
$ruta_prioridad   = [];
$ruta_manual      = [];
$metricas_opt     = ['km'=>0,'min'=>0];
$metricas_prio    = ['km'=>0,'min'=>0];
$metricas_manual  = ['km'=>0,'min'=>0];

if ($origen && count($puntos_destino) >= 1) {
    // RUTA 1: Optimizada — Nearest Neighbor
    $ruta_optimizada = algoritmoNearestNeighbor($puntos_destino, $origen);
    $metricas_opt    = calcularMetricas($ruta_optimizada);

    // RUTA 2: Alternativa por tipo (beneficiarios primero, luego puntos fijos)
    $bene_first = array_filter($puntos_destino, fn($p) => $p['tipo'] === 'beneficiario');
    $fijos      = array_filter($puntos_destino, fn($p) => $p['tipo'] !== 'beneficiario');
    // Ordenar beneficiarios por orden_manual y fijos por orden_manual
    usort($bene_first, fn($a,$b) => $a['orden_manual'] <=> $b['orden_manual']);
    usort($fijos,      fn($a,$b) => $a['orden_manual'] <=> $b['orden_manual']);
    $ruta_prioridad = array_merge([$origen], array_values($bene_first), array_values($fijos), [$origen]);
    $metricas_prio  = calcularMetricas($ruta_prioridad);

    // RUTA 3: Alternativa manual (orden_manual ascendente, sin optimizar)
    $manual_sorted = $puntos_destino;
    usort($manual_sorted, fn($a,$b) => $a['orden_manual'] <=> $b['orden_manual']);
    $ruta_manual    = array_merge([$origen], $manual_sorted, [$origen]);
    $metricas_manual= calcularMetricas($ruta_manual);
}

// Rutas guardadas
$rutas_guardadas = $pdo->query("
    SELECT r.*, u.username AS coordinador,
           COUNT(rp.id) AS num_paradas
    FROM rutas r
    JOIN users u ON u.id = r.coordinador_id
    LEFT JOIN ruta_paradas rp ON rp.ruta_id = r.id
    GROUP BY r.id
    ORDER BY r.fecha_generada DESC
")->fetchAll(PDO::FETCH_ASSOC);

// Detalle de ruta guardada seleccionada
$ver_ruta_id = intval($_GET['ruta'] ?? 0);
$paradas_guardadas = [];
if ($ver_ruta_id) {
    $paradas_guardadas = $pdo->prepare("
        SELECT rp.*, pr.nombre, pr.direccion, pr.tipo, pr.notas AS punto_notas
        FROM ruta_paradas rp
        JOIN puntos_ruta pr ON pr.id = rp.punto_id
        WHERE rp.ruta_id = :rid
        ORDER BY rp.orden ASC
    ");
    $paradas_guardadas->execute([':rid' => $ver_ruta_id]);
    $paradas_guardadas = $paradas_guardadas->fetchAll(PDO::FETCH_ASSOC);
}

$tipo_icons  = ['bodega'=>'🏭','beneficiario'=>'👨‍👩‍👧‍👦','donante'=>'🤝','punto_entrega'=>'📍'];
$estado_cls  = ['propuesta'=>'est-prop','activa'=>'est-act','completada'=>'est-comp','cancelada'=>'est-canc'];
$estado_lbl  = ['propuesta'=>'Propuesta','activa'=>'Activa','completada'=>'Completada','cancelada'=>'Cancelada'];
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Rutas Optimizadas — Banco de Comida</title>
<link href="https://fonts.googleapis.com/css2?family=DM+Serif+Display:ital@0;1&family=DM+Mono:wght@300;400;500&family=DM+Sans:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<style>
:root{
  --bg:#f0f4f8;--surface:#fff;--surface2:#e8edf2;
  --border:#d0d9e4;--border2:#b8c4d0;
  --ink:#1a2030;--ink2:#4a5568;--ink3:#8a9ab0;
  --green:#1a6b3a;--green-bg:#e6f4ec;
  --amber:#b86a00;--amber-bg:#fff3e0;
  --red:#c0392b;--red-bg:#fdecea;
  --blue:#1a4276;--blue-bg:#e8f0f8;
  --purple:#6b4c94;--purple-bg:#f3eeff;
  --route1:#1a6b3a;  /* optimizada - verde */
  --route2:#1a4276;  /* alternativa prioridad - azul */
  --route3:#6b4c94;  /* alternativa manual - purpura */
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
.layout{display:grid;grid-template-columns:300px 1fr;min-height:calc(100vh - 60px);}

/* SIDEBAR */
.sidebar{background:var(--surface);border-right:1px solid var(--border);padding:20px;overflow-y:auto;max-height:calc(100vh - 60px);position:sticky;top:60px;display:flex;flex-direction:column;gap:18px;}
.ss-title{font-family:'DM Serif Display',serif;font-size:15px;margin-bottom:10px;display:flex;align-items:center;gap:8px;}
.ss-box{border-bottom:1px solid var(--border);padding-bottom:18px;}
.ss-box:last-child{border-bottom:none;}

/* FORM */
.fg{display:flex;flex-direction:column;gap:4px;margin-bottom:10px;}
.fl{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink2);}
.fi,.fs{border:1.5px solid var(--border2);background:var(--surface2);border-radius:9px;padding:9px 12px;font-family:'DM Sans',sans-serif;font-size:13px;color:var(--ink);outline:none;width:100%;transition:border-color .2s;}
.fi:focus,.fs:focus{border-color:var(--green);box-shadow:0 0 0 3px rgba(26,107,58,.1);}
.fh{font-size:10px;color:var(--ink3);font-family:'DM Mono',monospace;}
.btn-add{width:100%;padding:11px;background:var(--green);color:#fff;border:none;border-radius:10px;font-family:'DM Sans',sans-serif;font-size:13px;font-weight:700;cursor:pointer;transition:all .2s;}
.btn-add:hover{background:#145530;transform:translateY(-1px);}

/* PUNTOS LISTA */
.punto-item{display:flex;align-items:center;gap:8px;padding:7px 10px;border-radius:8px;background:var(--surface2);border:1px solid var(--border);margin-bottom:5px;}
.punto-icon{font-size:16px;flex-shrink:0;}
.punto-info{flex:1;min-width:0;}
.punto-nombre{font-size:12px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.punto-dir{font-size:10px;color:var(--ink3);font-family:'DM Mono',monospace;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.punto-origen{background:#e6f4ec;border-color:rgba(26,107,58,.3);}
.btn-del-sm{width:22px;height:22px;border-radius:5px;border:none;background:var(--red-bg);color:var(--red);font-size:11px;cursor:pointer;display:flex;align-items:center;justify-content:center;flex-shrink:0;transition:all .2s;}
.btn-del-sm:hover{background:var(--red);color:#fff;}

/* MAIN */
.main{padding:22px 26px;}
.ph{display:flex;align-items:flex-start;justify-content:space-between;margin-bottom:22px;flex-wrap:wrap;gap:10px;}
.pt{font-family:'DM Serif Display',serif;font-size:26px;}
.pt em{color:var(--green);font-style:italic;}
.ps{font-size:11px;color:var(--ink3);font-family:'DM Mono',monospace;margin-top:3px;}

/* ALERT */
.alert-msg{padding:12px 18px;border-radius:10px;font-size:13px;margin-bottom:18px;font-weight:500;}
.a-success{background:var(--green-bg);border:1px solid rgba(26,107,58,.25);color:var(--green);}
.a-warning{background:var(--amber-bg);border:1px solid rgba(184,106,0,.25);color:var(--amber);}
.a-danger {background:var(--red-bg); border:1px solid rgba(192,57,43,.25); color:var(--red);}

/* TABS */
.tabs{display:flex;gap:4px;margin-bottom:20px;background:var(--surface2);border-radius:12px;padding:4px;border:1px solid var(--border);}
.tab-btn{flex:1;padding:9px 6px;border:none;border-radius:9px;background:none;font-family:'DM Sans',sans-serif;font-size:13px;font-weight:600;color:var(--ink2);cursor:pointer;transition:all .2s;text-align:center;}
.tab-btn.active{background:var(--surface);color:var(--ink);box-shadow:0 2px 8px rgba(0,0,0,.08);}
.tab-content{display:none;}
.tab-content.active{display:block;}

/* RUTAS GENERADAS */
.rutas-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:18px;margin-bottom:24px;}

.ruta-card{background:var(--surface);border:2px solid var(--border);border-radius:16px;overflow:hidden;transition:all .2s;}
.ruta-card:hover{transform:translateY(-2px);box-shadow:0 8px 24px rgba(0,0,0,.1);}
.ruta-card.opt  {border-color:var(--route1);}
.ruta-card.prio {border-color:var(--route2);}
.ruta-card.manual{border-color:var(--route3);}

.rc-header{padding:14px 18px;display:flex;align-items:center;gap:12px;}
.ruta-card.opt  .rc-header{background:linear-gradient(135deg,#1a6b3a,#2d9a56);}
.ruta-card.prio .rc-header{background:linear-gradient(135deg,#1a4276,#2d6bc4);}
.ruta-card.manual .rc-header{background:linear-gradient(135deg,#6b4c94,#9b7ac4);}
.rc-header{color:#fff;}
.rc-tipo-badge{font-size:9px;font-weight:800;letter-spacing:1.5px;text-transform:uppercase;padding:3px 8px;border-radius:100px;background:rgba(255,255,255,.2);white-space:nowrap;}
.rc-title{font-family:'DM Serif Display',serif;font-size:16px;flex:1;}
.rc-icon{font-size:24px;}

.rc-metricas{display:flex;gap:0;border-bottom:1px solid var(--border);}
.rc-met{flex:1;padding:10px 14px;text-align:center;border-right:1px solid var(--border);}
.rc-met:last-child{border-right:none;}
.rc-met-val{font-family:'DM Serif Display',serif;font-size:18px;color:var(--ink);}
.rc-met-lbl{font-size:10px;color:var(--ink3);margin-top:2px;font-family:'DM Mono',monospace;}

/* RUTA TEXTUAL */
.ruta-paradas-list{padding:14px 18px;}
.rp-item{display:flex;align-items:flex-start;gap:10px;margin-bottom:8px;position:relative;}
.rp-item:last-child{margin-bottom:0;}
.rp-num{width:26px;height:26px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:11px;font-weight:800;color:#fff;flex-shrink:0;margin-top:2px;}
.ruta-card.opt  .rp-num{background:var(--route1);}
.ruta-card.prio .rp-num{background:var(--route2);}
.ruta-card.manual .rp-num{background:var(--route3);}
.rp-num.origen{background:var(--amber);}
.rp-num.retorno{background:var(--ink3);}
.rp-connector{position:absolute;left:13px;top:28px;bottom:-8px;width:2px;z-index:0;}
.ruta-card.opt   .rp-connector{background:rgba(26,107,58,.2);}
.ruta-card.prio  .rp-connector{background:rgba(26,66,118,.2);}
.ruta-card.manual .rp-connector{background:rgba(107,76,148,.2);}
.rp-item:last-child .rp-connector{display:none;}
.rp-body{flex:1;min-width:0;}
.rp-nombre{font-weight:600;font-size:13px;}
.rp-dir{font-size:11px;color:var(--ink3);font-family:'DM Mono',monospace;margin-top:2px;}
.rp-tipo{display:inline-block;padding:1px 6px;border-radius:4px;font-size:9px;font-weight:700;margin-top:2px;}
.tipo-bodega{background:#fff3e0;color:#b86a00;}
.tipo-beneficiario{background:#e6f4ec;color:#1a6b3a;}
.tipo-punto_entrega{background:#e8f0f8;color:#1a4276;}
.tipo-donante{background:#f3eeff;color:#6b4c94;}
.rp-dist{font-size:10px;color:var(--ink3);font-family:'DM Mono',monospace;margin-top:2px;}

/* BOTON GUARDAR RUTA */
.btn-guardar-ruta{width:100%;padding:10px;border:none;border-radius:10px;font-family:'DM Sans',sans-serif;font-size:12px;font-weight:700;cursor:pointer;transition:all .2s;margin-top:10px;}
.ruta-card.opt   .btn-guardar-ruta{background:var(--green-bg);color:var(--green);border:1px solid rgba(26,107,58,.25);}
.ruta-card.prio  .btn-guardar-ruta{background:var(--blue-bg); color:var(--blue); border:1px solid rgba(26,66,118,.25);}
.ruta-card.manual .btn-guardar-ruta{background:var(--purple-bg);color:var(--purple);border:1px solid rgba(107,76,148,.25);}
.btn-guardar-ruta:hover{filter:brightness(.92);transform:translateY(-1px);}

/* RUTAS GUARDADAS */
.rg-card{background:var(--surface);border:1px solid var(--border);border-radius:12px;margin-bottom:10px;overflow:hidden;transition:all .2s;}
.rg-card:hover{border-color:var(--green);box-shadow:0 4px 14px rgba(0,0,0,.08);}
.rg-body{padding:14px 18px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;}
.rg-id{font-family:'DM Mono',monospace;font-size:10px;color:var(--ink3);}
.rg-nombre{font-weight:700;font-size:14px;margin-top:2px;}
.rg-meta{font-size:11px;color:var(--ink2);margin-top:2px;font-family:'DM Mono',monospace;}
.rg-right{display:flex;align-items:center;gap:8px;flex-wrap:wrap;}
.rg-chips{display:flex;gap:6px;flex-wrap:wrap;}
.rg-chip{padding:4px 10px;border-radius:7px;font-size:11px;font-family:'DM Mono',monospace;}
.chip-km{background:#e6f4ec;color:#1a6b3a;}
.chip-min{background:#e8f0f8;color:#1a4276;}
.chip-par{background:var(--surface2);color:var(--ink2);border:1px solid var(--border);}
.est-prop{background:#fff3e0;color:#b86a00;padding:4px 10px;border-radius:100px;font-size:10px;font-weight:700;}
.est-act {background:#e6f4ec;color:#1a6b3a;padding:4px 10px;border-radius:100px;font-size:10px;font-weight:700;}
.est-comp{background:#e8f0f8;color:#1a4276;padding:4px 10px;border-radius:100px;font-size:10px;font-weight:700;}
.est-canc{background:var(--red-bg);color:var(--red);padding:4px 10px;border-radius:100px;font-size:10px;font-weight:700;}
.tipo-opt{background:#e6f4ec;color:#1a6b3a;}
.tipo-alt{background:#e8f0f8;color:#1a4276;}
.tipo-man{background:#f3eeff;color:#6b4c94;}

.btn-ver{padding:5px 12px;border-radius:7px;background:var(--blue-bg);color:var(--blue);border:none;font-size:11px;font-weight:700;cursor:pointer;text-decoration:none;transition:all .2s;font-family:'DM Sans',sans-serif;}
.btn-ver:hover{background:var(--blue);color:#fff;}
.sel-estado{border:1.5px solid var(--border2);border-radius:7px;padding:4px 8px;font-size:11px;font-family:'DM Sans',sans-serif;color:var(--ink);background:var(--surface2);outline:none;cursor:pointer;}
.btn-del-ruta{padding:5px 10px;border-radius:7px;background:var(--red-bg);color:var(--red);border:none;font-size:11px;font-weight:700;cursor:pointer;transition:all .2s;}
.btn-del-ruta:hover{background:var(--red);color:#fff;}

/* DETALLE RUTA GUARDADA */
.detalle-ruta{background:var(--surface);border:2px solid var(--green);border-radius:16px;overflow:hidden;margin-bottom:20px;}
.dr-header{background:var(--green);color:#fff;padding:16px 22px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;}
.dr-title{font-family:'DM Serif Display',serif;font-size:18px;}
.dr-meta{font-size:11px;opacity:.8;}
.dr-metricas{display:flex;padding:14px 22px;gap:20px;border-bottom:1px solid var(--border);flex-wrap:wrap;}
.dr-met{text-align:center;}
.dr-met-val{font-family:'DM Serif Display',serif;font-size:20px;color:var(--green);}
.dr-met-lbl{font-size:10px;color:var(--ink3);font-family:'DM Mono',monospace;}
.dr-paradas{padding:14px 22px;}
.dr-p-item{display:flex;align-items:flex-start;gap:12px;margin-bottom:12px;padding:10px 14px;border-radius:10px;background:var(--surface2);border:1px solid var(--border);}
.dr-p-item:last-child{margin-bottom:0;}
.dr-p-num{width:28px;height:28px;border-radius:50%;background:var(--green);color:#fff;display:flex;align-items:center;justify-content:center;font-size:11px;font-weight:800;flex-shrink:0;}
.dr-p-num.origen-num{background:var(--amber);}
.dr-p-nombre{font-weight:600;font-size:13px;}
.dr-p-dir{font-size:11px;color:var(--ink3);font-family:'DM Mono',monospace;margin-top:2px;}
.dr-p-dist{font-size:10px;color:var(--ink3);margin-top:4px;display:flex;gap:10px;}

/* EMPTY */
.empty{text-align:center;padding:50px 20px;color:var(--ink3);}
.empty-icon{font-size:44px;margin-bottom:10px;}
.empty-txt{font-family:'DM Serif Display',serif;font-size:18px;color:var(--ink2);}

/* MODAL GUARDAR */
.modal-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:500;align-items:center;justify-content:center;backdrop-filter:blur(4px);}
.modal-overlay.open{display:flex;}
.modal{background:var(--surface);border-radius:18px;padding:28px;width:380px;max-width:95vw;border:1px solid var(--border);box-shadow:0 20px 50px rgba(0,0,0,.2);}
.modal-title{font-family:'DM Serif Display',serif;font-size:18px;margin-bottom:4px;}
.modal-sub{font-size:12px;color:var(--ink2);margin-bottom:16px;}
.modal-btns{display:flex;gap:10px;margin-top:14px;}
.btn-cancel{flex:1;padding:10px;border:1.5px solid var(--border2);border-radius:9px;background:none;font-family:'DM Sans',sans-serif;font-size:13px;cursor:pointer;}
.btn-confirm{flex:1;padding:10px;border:none;border-radius:9px;background:var(--green);color:#fff;font-family:'DM Sans',sans-serif;font-size:13px;font-weight:700;cursor:pointer;}

@media(max-width:860px){.layout{grid-template-columns:1fr;}.sidebar{position:static;max-height:none;}.rutas-grid{grid-template-columns:1fr;}}
</style>
</head>
<body>

<nav class="nav">
  <div class="nav-brand">🌽 Banco de Comida</div>
  <div class="nav-links">
    <a href="index.php"   class="nav-link">Inicio</a>
    <a href="rutas.php"   class="nav-link active">Rutas</a>
    <a href="logout.php"  class="nav-link">Salir</a>
  </div>
  <span class="nav-user">Coord. Rutas</span>
</nav>

<div class="layout">

  <!-- SIDEBAR -->
  <aside class="sidebar">

    <!-- AGREGAR PUNTO -->
    <div class="ss-box">
      <div class="ss-title">📍 Agregar punto</div>
      <form method="POST">
        <input type="hidden" name="accion" value="agregar_punto">
        <div class="fg">
          <label class="fl">Nombre *</label>
          <input class="fi" type="text" name="nombre" placeholder="Ej: DIF Municipal" required>
        </div>
        <div class="fg">
          <label class="fl">Dirección *</label>
          <input class="fi" type="text" name="direccion" placeholder="Calle, colonia..." required>
        </div>
        <div class="fg">
          <label class="fl">Tipo</label>
          <select class="fs" name="tipo">
            <option value="punto_entrega">📍 Punto de entrega</option>
            <option value="beneficiario">👨‍👩‍👧‍👦 Beneficiario</option>
            <option value="donante">🤝 Donante</option>
            <option value="bodega">🏭 Bodega</option>
          </select>
        </div>
        <div class="fg">
          <label class="fl">Notas</label>
          <input class="fi" type="text" name="notas" placeholder="Observaciones opcionales">
        </div>
        <button type="submit" class="btn-add">➕ Agregar punto</button>
      </form>
    </div>

    <!-- LISTA DE PUNTOS -->
    <div class="ss-box">
      <div class="ss-title">🗺️ Puntos registrados <span style="font-size:11px;color:var(--ink3);font-family:'DM Mono',monospace">(<?= count($puntos) ?>)</span></div>
      <?php if (empty($puntos)): ?>
        <div style="font-size:12px;color:var(--ink3);text-align:center;padding:10px 0;">Sin puntos registrados</div>
      <?php else: ?>
        <?php foreach ($puntos as $p): ?>
        <div class="punto-item <?= $p['es_origen'] ? 'punto-origen' : '' ?>">
          <span class="punto-icon"><?= $tipo_icons[$p['tipo']] ?? '📍' ?></span>
          <div class="punto-info">
            <div class="punto-nombre">
              <?= htmlspecialchars($p['nombre']) ?>
              <?php if ($p['es_origen']): ?><span style="font-size:9px;color:var(--green);font-weight:700;"> ORIGEN</span><?php endif; ?>
            </div>
            <div class="punto-dir"><?= htmlspecialchars(mb_substr($p['direccion'],0,35)) ?></div>
          </div>
          <?php if (!$p['es_origen']): ?>
          <form method="POST" onsubmit="return confirm('¿Eliminar este punto?')" style="display:inline">
            <input type="hidden" name="accion" value="eliminar_punto">
            <input type="hidden" name="id" value="<?= $p['id'] ?>">
            <button type="submit" class="btn-del-sm">✕</button>
          </form>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>

  </aside>

  <!-- MAIN -->
  <main class="main">
    <div class="ph">
      <div>
        <div class="pt">Rutas <em>optimizadas</em></div>
        <div class="ps">Generación automática con algoritmo Nearest Neighbor · <?= date('d/m/Y H:i') ?></div>
      </div>
    </div>

    <?php if ($mensaje): ?>
    <div class="alert-msg a-<?= $tipo_msg ?>"><?= htmlspecialchars($mensaje) ?></div>
    <?php endif; ?>

    <!-- TABS -->
    <div class="tabs">
      <button class="tab-btn active" onclick="switchTab('propuesta',this)">🗺️ Propuesta de ruta</button>
      <button class="tab-btn" onclick="switchTab('guardadas',this)">📋 Rutas guardadas</button>
    </div>

    <!-- TAB: PROPUESTA -->
    <div class="tab-content active" id="tab-propuesta">

      <?php if (!$origen): ?>
      <div class="empty">
        <div class="empty-icon">🏭</div>
        <div class="empty-txt">Falta el punto de origen</div>
        <div style="font-size:13px;color:var(--ink3);margin-top:6px;">Agrega un punto de tipo <strong>Bodega</strong> marcado como origen.</div>
      </div>

      <?php elseif (count($puntos_destino) < 1): ?>
      <div class="empty">
        <div class="empty-icon">📍</div>
        <div class="empty-txt">Sin puntos de destino</div>
        <div style="font-size:13px;color:var(--ink3);margin-top:6px;">Agrega al menos un punto para generar rutas.</div>
      </div>

      <?php else: ?>

      <!-- INFO -->
      <div style="background:var(--surface);border:1px solid var(--border);border-radius:12px;padding:14px 18px;margin-bottom:18px;display:flex;align-items:center;gap:14px;flex-wrap:wrap;">
        <span style="font-size:24px;">🏭</span>
        <div>
          <div style="font-weight:700;font-size:14px;">Origen: <?= htmlspecialchars($origen['nombre']) ?></div>
          <div style="font-size:12px;color:var(--ink3);font-family:'DM Mono',monospace;"><?= htmlspecialchars($origen['direccion']) ?></div>
        </div>
        <div style="margin-left:auto;display:flex;gap:10px;flex-wrap:wrap;">
          <div style="text-align:center;padding:8px 14px;background:var(--surface2);border-radius:9px;border:1px solid var(--border);">
            <div style="font-family:'DM Serif Display',serif;font-size:20px;"><?= count($puntos_destino) ?></div>
            <div style="font-size:10px;color:var(--ink3);">Destinos</div>
          </div>
          <div style="text-align:center;padding:8px 14px;background:var(--green-bg);border-radius:9px;border:1px solid rgba(26,107,58,.2);">
            <div style="font-family:'DM Serif Display',serif;font-size:20px;color:var(--green);"><?= $metricas_opt['km'] ?> km</div>
            <div style="font-size:10px;color:var(--ink3);">Ruta optimizada</div>
          </div>
        </div>
      </div>

      <!-- 3 RUTAS -->
      <div class="rutas-grid">

        <!-- RUTA 1: OPTIMIZADA -->
        <div class="ruta-card opt">
          <div class="rc-header">
            <span class="rc-icon">⚡</span>
            <div style="flex:1;">
              <div class="rc-tipo-badge">OPTIMIZADA</div>
              <div class="rc-title">Ruta más eficiente</div>
            </div>
          </div>
          <div class="rc-metricas">
            <div class="rc-met">
              <div class="rc-met-val"><?= $metricas_opt['km'] ?></div>
              <div class="rc-met-lbl">km estimados</div>
            </div>
            <div class="rc-met">
              <div class="rc-met-val"><?= $metricas_opt['min'] ?></div>
              <div class="rc-met-lbl">min estimados</div>
            </div>
            <div class="rc-met">
              <div class="rc-met-val"><?= count($ruta_optimizada) - 2 ?></div>
              <div class="rc-met-lbl">paradas</div>
            </div>
          </div>
          <div class="ruta-paradas-list">
            <div style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink3);margin-bottom:10px;">Recorrido textual:</div>
            <?php foreach ($ruta_optimizada as $idx => $p):
              $es_primero = $idx === 0;
              $es_ultimo  = $idx === count($ruta_optimizada) - 1;
              $num_cls    = $es_primero || $es_ultimo ? 'origen' : '';
              $num_label  = $es_primero ? '🏭' : ($es_ultimo ? '🔙' : $idx);
              $dist = $idx > 0 ? calcularDistanciaEstimada($ruta_optimizada[$idx-1], $p) : 0;
            ?>
            <div class="rp-item">
              <?php if (!$es_ultimo): ?><div class="rp-connector"></div><?php endif; ?>
              <div class="rp-num <?= $num_cls ?>"><?= $es_primero || $es_ultimo ? $num_label : $idx ?></div>
              <div class="rp-body">
                <div class="rp-nombre"><?= htmlspecialchars($p['nombre']) ?></div>
                <div class="rp-dir"><?= htmlspecialchars($p['direccion']) ?></div>
                <span class="rp-tipo tipo-<?= $p['tipo'] ?>"><?= ucfirst(str_replace('_',' ',$p['tipo'])) ?></span>
                <?php if ($idx > 0): ?>
                <div class="rp-dist">📏 <?= round($dist,1) ?> km desde parada anterior · ⏱ <?= calcularTiempoEstimado($dist) ?> min</div>
                <?php endif; ?>
                <?php if (!empty($p['notas'])): ?>
                <div class="rp-dist">📝 <?= htmlspecialchars($p['notas']) ?></div>
                <?php endif; ?>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
          <div style="padding:0 14px 14px;">
            <button class="btn-guardar-ruta" onclick="abrirGuardar('optimizada',<?= $metricas_opt['km'] ?>,<?= $metricas_opt['min'] ?>,'<?= implode(',', array_column($ruta_optimizada, 'id')) ?>')">
              💾 Guardar esta ruta
            </button>
          </div>
        </div>

        <!-- RUTA 2: ALTERNATIVA PRIORIDAD -->
        <div class="ruta-card prio">
          <div class="rc-header">
            <span class="rc-icon">👥</span>
            <div style="flex:1;">
              <div class="rc-tipo-badge">ALTERNATIVA 1</div>
              <div class="rc-title">Beneficiarios primero</div>
            </div>
          </div>
          <div class="rc-metricas">
            <div class="rc-met">
              <div class="rc-met-val"><?= $metricas_prio['km'] ?></div>
              <div class="rc-met-lbl">km estimados</div>
            </div>
            <div class="rc-met">
              <div class="rc-met-val"><?= $metricas_prio['min'] ?></div>
              <div class="rc-met-lbl">min estimados</div>
            </div>
            <div class="rc-met">
              <div class="rc-met-val"><?= count($ruta_prioridad) - 2 ?></div>
              <div class="rc-met-lbl">paradas</div>
            </div>
          </div>
          <div class="ruta-paradas-list">
            <div style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink3);margin-bottom:10px;">Recorrido textual:</div>
            <?php foreach ($ruta_prioridad as $idx => $p):
              $es_primero = $idx === 0;
              $es_ultimo  = $idx === count($ruta_prioridad) - 1;
              $dist = $idx > 0 ? calcularDistanciaEstimada($ruta_prioridad[$idx-1], $p) : 0;
            ?>
            <div class="rp-item">
              <?php if (!$es_ultimo): ?><div class="rp-connector"></div><?php endif; ?>
              <div class="rp-num <?= $es_primero||$es_ultimo?'origen':'' ?>"><?= $es_primero?'🏭':($es_ultimo?'🔙':$idx) ?></div>
              <div class="rp-body">
                <div class="rp-nombre"><?= htmlspecialchars($p['nombre']) ?></div>
                <div class="rp-dir"><?= htmlspecialchars($p['direccion']) ?></div>
                <span class="rp-tipo tipo-<?= $p['tipo'] ?>"><?= ucfirst(str_replace('_',' ',$p['tipo'])) ?></span>
                <?php if ($idx > 0): ?>
                <div class="rp-dist">📏 <?= round($dist,1) ?> km · ⏱ <?= calcularTiempoEstimado($dist) ?> min</div>
                <?php endif; ?>
                <?php if (!empty($p['notas'])): ?>
                <div class="rp-dist">📝 <?= htmlspecialchars($p['notas']) ?></div>
                <?php endif; ?>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
          <div style="padding:0 14px 14px;">
            <button class="btn-guardar-ruta" onclick="abrirGuardar('alternativa',<?= $metricas_prio['km'] ?>,<?= $metricas_prio['min'] ?>,'<?= implode(',', array_column($ruta_prioridad, 'id')) ?>')">
              💾 Guardar esta ruta
            </button>
          </div>
        </div>

        <!-- RUTA 3: ALTERNATIVA MANUAL -->
        <div class="ruta-card manual">
          <div class="rc-header">
            <span class="rc-icon">📋</span>
            <div style="flex:1;">
              <div class="rc-tipo-badge">ALTERNATIVA 2</div>
              <div class="rc-title">Orden predefinido</div>
            </div>
          </div>
          <div class="rc-metricas">
            <div class="rc-met">
              <div class="rc-met-val"><?= $metricas_manual['km'] ?></div>
              <div class="rc-met-lbl">km estimados</div>
            </div>
            <div class="rc-met">
              <div class="rc-met-val"><?= $metricas_manual['min'] ?></div>
              <div class="rc-met-lbl">min estimados</div>
            </div>
            <div class="rc-met">
              <div class="rc-met-val"><?= count($ruta_manual) - 2 ?></div>
              <div class="rc-met-lbl">paradas</div>
            </div>
          </div>
          <div class="ruta-paradas-list">
            <div style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink3);margin-bottom:10px;">Recorrido textual:</div>
            <?php foreach ($ruta_manual as $idx => $p):
              $es_primero = $idx === 0;
              $es_ultimo  = $idx === count($ruta_manual) - 1;
              $dist = $idx > 0 ? calcularDistanciaEstimada($ruta_manual[$idx-1], $p) : 0;
            ?>
            <div class="rp-item">
              <?php if (!$es_ultimo): ?><div class="rp-connector"></div><?php endif; ?>
              <div class="rp-num <?= $es_primero||$es_ultimo?'origen':'' ?>"><?= $es_primero?'🏭':($es_ultimo?'🔙':$idx) ?></div>
              <div class="rp-body">
                <div class="rp-nombre"><?= htmlspecialchars($p['nombre']) ?></div>
                <div class="rp-dir"><?= htmlspecialchars($p['direccion']) ?></div>
                <span class="rp-tipo tipo-<?= $p['tipo'] ?>"><?= ucfirst(str_replace('_',' ',$p['tipo'])) ?></span>
                <?php if ($idx > 0): ?>
                <div class="rp-dist">📏 <?= round($dist,1) ?> km · ⏱ <?= calcularTiempoEstimado($dist) ?> min</div>
                <?php endif; ?>
                <?php if (!empty($p['notas'])): ?>
                <div class="rp-dist">📝 <?= htmlspecialchars($p['notas']) ?></div>
                <?php endif; ?>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
          <div style="padding:0 14px 14px;">
            <button class="btn-guardar-ruta" onclick="abrirGuardar('manual',<?= $metricas_manual['km'] ?>,<?= $metricas_manual['min'] ?>,'<?= implode(',', array_column($ruta_manual, 'id')) ?>')">
              💾 Guardar esta ruta
            </button>
          </div>
        </div>

      </div>
      <?php endif; ?>
    </div>

    <!-- TAB: GUARDADAS -->
    <div class="tab-content" id="tab-guardadas">

      <!-- DETALLE DE RUTA SELECCIONADA -->
      <?php if ($ver_ruta_id && !empty($paradas_guardadas)): ?>
      <?php
        $ruta_sel = array_filter($rutas_guardadas, fn($r) => $r['id'] === $ver_ruta_id);
        $ruta_sel = reset($ruta_sel);
      ?>
      <div class="detalle-ruta">
        <div class="dr-header">
          <div>
            <div class="dr-title">Ruta #<?= $ver_ruta_id ?> — <?= htmlspecialchars($ruta_sel['nombre'] ?? '') ?></div>
            <div class="dr-meta">
              <?= date('d/m/Y H:i', strtotime($ruta_sel['fecha_generada'])) ?>
              &nbsp;·&nbsp; Tipo: <?= strtoupper($ruta_sel['tipo']) ?>
              &nbsp;·&nbsp; <?= strtoupper($ruta_sel['estado']) ?>
            </div>
          </div>
          <a href="rutas.php?tab=guardadas" style="color:rgba(255,255,255,.7);font-size:12px;text-decoration:none;">✕ Cerrar</a>
        </div>
        <?php if ($ruta_sel['distancia_total_km'] || $ruta_sel['tiempo_estimado_min']): ?>
        <div class="dr-metricas">
          <div class="dr-met"><div class="dr-met-val"><?= $ruta_sel['distancia_total_km'] ?></div><div class="dr-met-lbl">km estimados</div></div>
          <div class="dr-met"><div class="dr-met-val"><?= $ruta_sel['tiempo_estimado_min'] ?></div><div class="dr-met-lbl">min estimados</div></div>
          <div class="dr-met"><div class="dr-met-val"><?= $ruta_sel['num_paradas'] ?></div><div class="dr-met-lbl">paradas</div></div>
        </div>
        <?php endif; ?>
        <div class="dr-paradas">
          <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink3);margin-bottom:12px;">Recorrido completo:</div>
          <?php foreach ($paradas_guardadas as $idx => $parada): ?>
          <div class="dr-p-item">
            <div class="dr-p-num <?= $idx===0?'origen-num':'' ?>"><?= $idx===0?'🏭':$parada['orden'] ?></div>
            <div style="flex:1;">
              <div class="dr-p-nombre"><?= htmlspecialchars($parada['nombre']) ?></div>
              <div class="dr-p-dir"><?= htmlspecialchars($parada['direccion']) ?></div>
              <?php if ($parada['distancia_desde_anterior_km'] > 0): ?>
              <div class="dr-p-dist">
                <span>📏 <?= $parada['distancia_desde_anterior_km'] ?> km</span>
                <span>⏱ <?= $parada['tiempo_desde_anterior_min'] ?> min</span>
              </div>
              <?php endif; ?>
              <?php if (!empty($parada['punto_notas'])): ?>
              <div style="font-size:10px;color:var(--ink3);margin-top:2px;">📝 <?= htmlspecialchars($parada['punto_notas']) ?></div>
              <?php endif; ?>
            </div>
            <span class="rp-tipo tipo-<?= $parada['tipo'] ?>"><?= ucfirst(str_replace('_',' ',$parada['tipo'])) ?></span>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>

      <!-- LISTA DE RUTAS GUARDADAS -->
      <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;flex-wrap:wrap;gap:8px;">
        <div style="font-size:14px;font-weight:700;"><?= count($rutas_guardadas) ?> ruta(s) registrada(s)</div>
      </div>

      <?php if (empty($rutas_guardadas)): ?>
      <div class="empty">
        <div class="empty-icon">📋</div>
        <div class="empty-txt">Sin rutas guardadas</div>
        <div style="font-size:13px;color:var(--ink3);margin-top:6px;">Genera y guarda una ruta desde la pestaña "Propuesta de ruta".</div>
      </div>
      <?php else: ?>
        <?php foreach ($rutas_guardadas as $r): ?>
        <div class="rg-card">
          <div class="rg-body">
            <div>
              <div class="rg-id">Ruta #<?= $r['id'] ?></div>
              <div class="rg-nombre"><?= htmlspecialchars($r['nombre']) ?></div>
              <div class="rg-meta">
                <?= date('d/m/Y H:i', strtotime($r['fecha_generada'])) ?>
                <?= $r['fecha_ejecucion'] ? ' · Ejecución: '.date('d/m/Y',strtotime($r['fecha_ejecucion'])) : '' ?>
              </div>
            </div>
            <div class="rg-right">
              <div class="rg-chips">
                <?php if ($r['distancia_total_km']): ?><span class="rg-chip chip-km">📏 <?= $r['distancia_total_km'] ?> km</span><?php endif; ?>
                <?php if ($r['tiempo_estimado_min']): ?><span class="rg-chip chip-min">⏱ <?= $r['tiempo_estimado_min'] ?> min</span><?php endif; ?>
                <span class="rg-chip chip-par">📍 <?= $r['num_paradas'] ?> paradas</span>
              </div>
              <span class="<?= $estado_cls[$r['estado']] ?? 'est-prop' ?>"><?= $estado_lbl[$r['estado']] ?? '' ?></span>

              <!-- Cambiar estado -->
              <form method="POST" style="display:inline">
                <input type="hidden" name="accion" value="cambiar_estado">
                <input type="hidden" name="id" value="<?= $r['id'] ?>">
                <select class="sel-estado" name="estado" onchange="this.form.submit()">
                  <option value="propuesta"  <?= $r['estado']==='propuesta'  ?'selected':'' ?>>Propuesta</option>
                  <option value="activa"     <?= $r['estado']==='activa'     ?'selected':'' ?>>Activa</option>
                  <option value="completada" <?= $r['estado']==='completada' ?'selected':'' ?>>Completada</option>
                  <option value="cancelada"  <?= $r['estado']==='cancelada'  ?'selected':'' ?>>Cancelada</option>
                </select>
              </form>

              <a href="rutas.php?ruta=<?= $r['id'] ?>&tab=guardadas" class="btn-ver">👁 Ver detalle</a>

              <form method="POST" onsubmit="return confirm('¿Eliminar esta ruta?')" style="display:inline">
                <input type="hidden" name="accion" value="eliminar_ruta">
                <input type="hidden" name="id" value="<?= $r['id'] ?>">
                <button type="submit" class="btn-del-ruta">✕</button>
              </form>
            </div>
          </div>
        </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>

  </main>
</div>

<!-- MODAL GUARDAR RUTA -->
<div class="modal-overlay" id="modalGuardar">
  <div class="modal">
    <div class="modal-title">💾 Guardar ruta</div>
    <div class="modal-sub" id="modalGuardarSub">—</div>
    <form method="POST">
      <input type="hidden" name="accion" value="guardar_ruta">
      <input type="hidden" name="tipo_ruta" id="mTipoRuta">
      <input type="hidden" name="distancia_km" id="mDistKm">
      <input type="hidden" name="tiempo_min" id="mTiempoMin">
      <input type="hidden" name="puntos_ids_str" id="mPuntosIds">
      <div id="mPuntosHidden"></div>

      <?php
      // Calcular distancias por parada para las 3 rutas
      $dists_opt = []; $tiempos_opt = [];
      for ($i=1;$i<count($ruta_optimizada);$i++){
        $d = calcularDistanciaEstimada($ruta_optimizada[$i-1],$ruta_optimizada[$i]);
        $dists_opt[$ruta_optimizada[$i]['id']] = round($d,2);
        $tiempos_opt[$ruta_optimizada[$i]['id']] = calcularTiempoEstimado($d);
      }
      $dists_prio = []; $tiempos_prio = [];
      for ($i=1;$i<count($ruta_prioridad);$i++){
        $d = calcularDistanciaEstimada($ruta_prioridad[$i-1],$ruta_prioridad[$i]);
        $dists_prio[$ruta_prioridad[$i]['id']] = round($d,2);
        $tiempos_prio[$ruta_prioridad[$i]['id']] = calcularTiempoEstimado($d);
      }
      $dists_man = []; $tiempos_man = [];
      for ($i=1;$i<count($ruta_manual);$i++){
        $d = calcularDistanciaEstimada($ruta_manual[$i-1],$ruta_manual[$i]);
        $dists_man[$ruta_manual[$i]['id']] = round($d,2);
        $tiempos_man[$ruta_manual[$i]['id']] = calcularTiempoEstimado($d);
      }
      ?>

      <!-- Inputs ocultos de distancias por parada -->
      <?php foreach (array_merge($dists_opt,$dists_prio,$dists_man) as $pid=>$dk): ?>
      <input type="hidden" name="dist_parada[<?= $pid ?>]" value="<?= $dk ?>">
      <?php endforeach; ?>
      <?php foreach (array_merge($tiempos_opt,$tiempos_prio,$tiempos_man) as $pid=>$tm): ?>
      <input type="hidden" name="tiempo_parada[<?= $pid ?>]" value="<?= $tm ?>">
      <?php endforeach; ?>

      <div class="fg">
        <label class="fl">Nombre de la ruta</label>
        <input class="fi" type="text" name="nombre_ruta" id="mNombreRuta" placeholder="Ej: Ruta Norte - Lunes" required>
      </div>
      <div class="fg">
        <label class="fl">Fecha de ejecución</label>
        <input class="fi" type="date" name="fecha_ejecucion" min="<?= date('Y-m-d') ?>">
      </div>
      <div class="fg">
        <label class="fl">Notas</label>
        <input class="fi" type="text" name="notas" placeholder="Observaciones opcionales">
      </div>
      <div class="modal-btns">
        <button type="button" class="btn-cancel" onclick="closeModal()">Cancelar</button>
        <button type="submit" class="btn-confirm">💾 Guardar</button>
      </div>
    </form>
  </div>
</div>

<script>
// Tabs
function switchTab(tab, btn) {
  document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
  document.querySelectorAll('.tab-content').forEach(c => c.classList.remove('active'));
  btn.classList.add('active');
  document.getElementById('tab-' + tab).classList.add('active');
}

// Abrir desde URL con tab=guardadas
const urlParams = new URLSearchParams(window.location.search);
if (urlParams.get('tab') === 'guardadas') {
  document.querySelectorAll('.tab-btn')[1].click();
}

// Modal guardar ruta
function abrirGuardar(tipo, km, min, puntosStr) {
  const labels = {
    optimizada:  'Ruta optimizada (Nearest Neighbor)',
    alternativa: 'Alternativa 1 — Beneficiarios primero',
    manual:      'Alternativa 2 — Orden predefinido'
  };
  document.getElementById('mTipoRuta').value   = tipo;
  document.getElementById('mDistKm').value     = km;
  document.getElementById('mTiempoMin').value  = min;
  document.getElementById('mPuntosIds').value  = puntosStr;
  document.getElementById('mNombreRuta').value = labels[tipo] || 'Nueva ruta';
  document.getElementById('modalGuardarSub').textContent = labels[tipo] + ' · ' + km + ' km · ' + min + ' min';

  // Generar inputs hidden con los ids de puntos en orden
  const ids = puntosStr.split(',').filter(Boolean);
  let html = '';
  ids.forEach((id, idx) => {
    html += '<input type="hidden" name="puntos_ids[' + idx + ']" value="' + id + '">';
  });
  document.getElementById('mPuntosHidden').innerHTML = html;

  document.getElementById('modalGuardar').classList.add('open');
}

function closeModal() {
  document.getElementById('modalGuardar').classList.remove('open');
}
document.getElementById('modalGuardar').addEventListener('click', function(e) {
  if (e.target === this) closeModal();
});
</script>
</body>
</html>
