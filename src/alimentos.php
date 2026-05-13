<?php
require 'auth.php';
require 'db.php';
if ($_SESSION['role_id'] != 2) die("Acceso denegado.");

// Stats rápidas para el dashboard
try {
    $total_inv    = $pdo->query("SELECT COUNT(*) FROM inventario")->fetchColumn();
    $criticos     = $pdo->query("SELECT COUNT(*) FROM inventario WHERE alerta_activa = 1")->fetchColumn();
    $vencidos     = $pdo->query("SELECT COUNT(*) FROM inventario WHERE alerta_caducidad = 2")->fetchColumn();
    $por_vencer   = $pdo->query("SELECT COUNT(*) FROM inventario WHERE alerta_caducidad = 1")->fetchColumn();
    $beneficiarios= $pdo->query("SELECT COUNT(*) FROM beneficiarios WHERE activo = 1")->fetchColumn();
    $donaciones   = $pdo->query("SELECT COUNT(*) FROM donaciones")->fetchColumn();
    $ultima_dist  = $pdo->query("SELECT fecha FROM distribuciones ORDER BY fecha DESC LIMIT 1")->fetchColumn();
} catch (Exception $e) {
    $total_inv = $criticos = $vencidos = $por_vencer = $beneficiarios = $donaciones = 0;
    $ultima_dist = null;
}

$nombre_usuario = $_SESSION['username'] ?? 'Coordinador';
$hora = (int)date('H');
$saludo = $hora < 12 ? 'Buenos días' : ($hora < 19 ? 'Buenas tardes' : 'Buenas noches');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Coordinador de Alimentos — Banco de Comida</title>
<link href="https://fonts.googleapis.com/css2?family=DM+Serif+Display:ital@0;1&family=DM+Mono:wght@400;500&family=DM+Sans:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<style>
:root {
  --bg:#f5f2eb; --surface:#fff; --surface2:#f0ede4;
  --border:#ddd8cc;
  --ink:#1a1a14; --ink2:#5a5a4a; --ink3:#9a9a88;
  --green:#2d7a3a; --green-bg:#e8f5eb; --green-light:#5ec275;
  --amber:#b86a00; --amber-bg:#fff3e0;
  --red:#c0392b; --red-bg:#fdecea;
  --blue:#1a5276; --blue-bg:#e8f1f8;
  --purple:#6b4c94; --purple-bg:#f3eeff;
}
*{margin:0;padding:0;box-sizing:border-box;}
body{font-family:'DM Sans',sans-serif;background:var(--bg);color:var(--ink);min-height:100vh;}

/* NAV */
.nav{background:var(--ink);color:#fff;padding:0 32px;height:64px;display:flex;align-items:center;justify-content:space-between;border-bottom:3px solid var(--green);}
.nav-brand{font-family:'DM Serif Display',serif;font-size:20px;display:flex;align-items:center;gap:10px;}
.nav-right{display:flex;align-items:center;gap:16px;}
.nav-user{display:flex;align-items:center;gap:10px;font-size:13px;color:rgba(255,255,255,.7);}
.nav-avatar{width:34px;height:34px;background:var(--green);border-radius:9px;display:flex;align-items:center;justify-content:center;font-size:16px;}
.btn-logout{padding:7px 16px;border-radius:8px;background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.15);color:rgba(255,255,255,.7);font-size:13px;text-decoration:none;transition:all .2s;font-family:'DM Sans',sans-serif;}
.btn-logout:hover{background:rgba(192,57,43,.3);border-color:var(--red);color:#fff;}

/* HERO */
.hero{background:var(--ink);color:#fff;padding:36px 40px 32px;border-bottom:1px solid rgba(255,255,255,.08);}
.hero-saludo{font-size:13px;color:rgba(255,255,255,.5);font-family:'DM Mono',monospace;letter-spacing:1px;margin-bottom:6px;}
.hero-titulo{font-family:'DM Serif Display',serif;font-size:32px;margin-bottom:4px;}
.hero-titulo em{color:var(--green-light);font-style:italic;}
.hero-sub{font-size:14px;color:rgba(255,255,255,.5);}
.hero-bottom{margin-top:24px;display:flex;gap:10px;flex-wrap:wrap;}
.hero-stat{background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.1);border-radius:12px;padding:14px 20px;min-width:120px;}
.hero-stat-val{font-family:'DM Serif Display',serif;font-size:28px;color:#fff;line-height:1;}
.hero-stat-lbl{font-size:11px;color:rgba(255,255,255,.45);margin-top:4px;letter-spacing:.5px;}
.hero-stat.alerta{border-color:rgba(192,57,43,.4);background:rgba(192,57,43,.12);}
.hero-stat.alerta .hero-stat-val{color:#f87171;}
.hero-stat.warn{border-color:rgba(184,106,0,.4);background:rgba(184,106,0,.1);}
.hero-stat.warn .hero-stat-val{color:#fbbf24;}

/* BODY */
.body{max-width:1100px;margin:0 auto;padding:36px 32px;}

/* SECCIÓN */
.section-label{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:2px;color:var(--ink3);margin-bottom:16px;display:flex;align-items:center;gap:8px;}
.section-label::after{content:'';flex:1;height:1px;background:var(--border);}

/* GRID DE MÓDULOS */
.modules-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:16px;margin-bottom:36px;}

.mod-card{background:var(--surface);border:1.5px solid var(--border);border-radius:16px;padding:24px;text-decoration:none;color:var(--ink);transition:all .25s;display:flex;flex-direction:column;gap:14px;position:relative;overflow:hidden;}
.mod-card::before{content:'';position:absolute;top:0;left:0;right:0;height:3px;background:var(--accent,var(--green));opacity:0;transition:opacity .25s;}
.mod-card:hover{border-color:var(--accent,var(--green));transform:translateY(-3px);box-shadow:0 12px 32px rgba(0,0,0,.1);}
.mod-card:hover::before{opacity:1;}
.mod-card.disabled{opacity:.45;pointer-events:none;filter:grayscale(.5);}

.mod-icon{width:48px;height:48px;border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:22px;flex-shrink:0;}
.mod-body{flex:1;}
.mod-name{font-weight:700;font-size:15px;margin-bottom:4px;}
.mod-desc{font-size:12px;color:var(--ink2);line-height:1.5;}
.mod-arrow{font-size:18px;color:var(--ink3);transition:transform .2s;align-self:flex-end;}
.mod-card:hover .mod-arrow{transform:translateX(4px);color:var(--accent,var(--green));}

/* BADGE DE ALERTA EN CARD */
.mod-alert{position:absolute;top:14px;right:14px;background:var(--red);color:#fff;font-size:10px;font-weight:700;padding:3px 8px;border-radius:100px;font-family:'DM Mono',monospace;}
.mod-alert.amber{background:var(--amber);}

/* COLORES POR MÓDULO */
.mod-inventario  { --accent:#2d7a3a; }
.mod-distribucion{ --accent:#1a5276; }
.mod-donaciones  { --accent:#6b4c94; }
.mod-ver-don     { --accent:#b86a00; }

.mod-inventario  .mod-icon{ background:var(--green-bg);  }
.mod-distribucion .mod-icon{ background:var(--blue-bg);  }
.mod-donaciones  .mod-icon{ background:var(--purple-bg); }
.mod-ver-don     .mod-icon{ background:var(--amber-bg);  }

/* ALERTAS RÁPIDAS */
.alertas-quick{background:var(--surface);border:1px solid var(--border);border-radius:14px;overflow:hidden;margin-bottom:36px;}
.aq-header{padding:14px 20px;background:var(--surface2);border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;}
.aq-title{font-weight:700;font-size:14px;display:flex;align-items:center;gap:8px;}
.aq-ver{font-size:12px;color:var(--green);text-decoration:none;font-weight:600;}
.aq-ver:hover{text-decoration:underline;}
.aq-body{padding:14px 20px;display:flex;gap:12px;flex-wrap:wrap;}
.aq-chip{display:flex;align-items:center;gap:8px;padding:8px 14px;border-radius:10px;font-size:12px;border:1px solid;}
.aq-chip.red  {background:var(--red-bg);  border-color:rgba(192,57,43,.25); color:var(--red);}
.aq-chip.amber{background:var(--amber-bg);border-color:rgba(184,106,0,.25); color:var(--amber);}
.aq-chip.green{background:var(--green-bg);border-color:rgba(45,122,58,.25); color:var(--green);}
.aq-chip-val{font-family:'DM Mono',monospace;font-weight:700;font-size:16px;}
.aq-empty{color:var(--ink3);font-size:13px;padding:8px 0;}

/* FOOTER */
.footer{text-align:center;padding:28px;font-size:12px;color:var(--ink3);border-top:1px solid var(--border);margin-top:8px;}

@media(max-width:600px){
  .hero{padding:24px 20px 20px;}
  .body{padding:24px 16px;}
  .hero-titulo{font-size:24px;}
  .nav{padding:0 16px;}
}
</style>
</head>
<body>

<!-- NAV -->
<nav class="nav">
  <div class="nav-brand">🌽 Banco de Comida</div>
  <div class="nav-right">
    <div class="nav-user">
      <div class="nav-avatar">🥦</div>
      <span><?= htmlspecialchars($nombre_usuario) ?></span>
    </div>
    <a href="logout.php" class="btn-logout">Cerrar sesión</a>
  </div>
</nav>

<!-- HERO -->
<div class="hero">
  <div class="hero-saludo"><?= $saludo ?>, coordinador/a</div>
  <div class="hero-titulo">Panel de <em>Alimentos</em></div>
  <div class="hero-sub">Gestiona el inventario, distribución y donaciones del banco de comida.</div>
  <div class="hero-bottom">
    <div class="hero-stat">
      <div class="hero-stat-val"><?= $total_inv ?></div>
      <div class="hero-stat-lbl">Productos en inventario</div>
    </div>
    <div class="hero-stat <?= $criticos > 0 ? 'alerta' : '' ?>">
      <div class="hero-stat-val"><?= $criticos ?></div>
      <div class="hero-stat-lbl">Stock crítico</div>
    </div>
    <div class="hero-stat <?= $vencidos > 0 ? 'alerta' : '' ?>">
      <div class="hero-stat-val"><?= $vencidos ?></div>
      <div class="hero-stat-lbl">Productos vencidos</div>
    </div>
    <div class="hero-stat <?= $por_vencer > 0 ? 'warn' : '' ?>">
      <div class="hero-stat-val"><?= $por_vencer ?></div>
      <div class="hero-stat-lbl">Por vencer</div>
    </div>
    <div class="hero-stat">
      <div class="hero-stat-val"><?= $beneficiarios ?></div>
      <div class="hero-stat-lbl">Beneficiarios activos</div>
    </div>
    <div class="hero-stat">
      <div class="hero-stat-val"><?= $donaciones ?></div>
      <div class="hero-stat-lbl">Donaciones totales</div>
    </div>
  </div>
</div>

<!-- BODY -->
<div class="body">

  <!-- ALERTAS RÁPIDAS -->
  <?php if ($criticos > 0 || $vencidos > 0 || $por_vencer > 0): ?>
  <div class="alertas-quick">
    <div class="aq-header">
      <div class="aq-title">⚠️ Alertas activas</div>
      <a href="inventario.php?filtro=todas_alertas" class="aq-ver">Ver en inventario →</a>
    </div>
    <div class="aq-body">
      <?php if ($vencidos > 0): ?>
      <div class="aq-chip red">
        <span>🔴</span>
        <div>
          <div class="aq-chip-val"><?= $vencidos ?></div>
          <div>Producto<?= $vencidos > 1 ? 's' : '' ?> vencido<?= $vencidos > 1 ? 's' : '' ?></div>
        </div>
      </div>
      <?php endif; ?>
      <?php if ($criticos > 0): ?>
      <div class="aq-chip red">
        <span>🚨</span>
        <div>
          <div class="aq-chip-val"><?= $criticos ?></div>
          <div>Stock crítico</div>
        </div>
      </div>
      <?php endif; ?>
      <?php if ($por_vencer > 0): ?>
      <div class="aq-chip amber">
        <span>🟡</span>
        <div>
          <div class="aq-chip-val"><?= $por_vencer ?></div>
          <div>Por vencer</div>
        </div>
      </div>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>

  <!-- MÓDULOS -->
  <div class="section-label">Módulos del sistema</div>

  <div class="modules-grid">

    <!-- INVENTARIO -->
    <a href="inventario.php" class="mod-card mod-inventario">
      <?php if ($criticos > 0 || $vencidos > 0): ?>
        <span class="mod-alert"><?= $criticos + $vencidos ?> alertas</span>
      <?php elseif ($por_vencer > 0): ?>
        <span class="mod-alert amber"><?= $por_vencer ?> por vencer</span>
      <?php endif; ?>
      <div class="mod-icon">📦</div>
      <div class="mod-body">
        <div class="mod-name">Inventario</div>
        <div class="mod-desc">Consulta y gestiona productos, alertas de stock y caducidad. Ordenamiento automático por fecha.</div>
      </div>
      <div class="mod-arrow">→</div>
    </a>

    <!-- DISTRIBUCIÓN -->
    <a href="distribucion.php" class="mod-card mod-distribucion">
      <div class="mod-icon">🚚</div>
      <div class="mod-body">
        <div class="mod-name">Distribución</div>
        <div class="mod-desc">Genera y confirma la propuesta de distribución a beneficiarios. Ajuste manual en tiempo real.</div>
      </div>
      <div class="mod-arrow">→</div>
    </a>
    
    <!-- HISTORIAL DE DISTRIBUCIONES -->
<a href="historial_distribuciones.php" class="mod-card" style="--accent:#6b4c94">
  <div class="mod-icon" style="background:#f3eeff;">🗂️</div>
  <div class="mod-body">
    <div class="mod-name">Historial de distribuciones</div>
    <div class="mod-desc">Consulta todas las distribuciones pasadas con detalle completo por beneficiario y producto.</div>
  </div>
  <div class="mod-arrow">→</div>
</a>

    <!-- REGISTRAR DONACIÓN -->
    <a href="registrar_donacion.php" class="mod-card mod-donaciones">
      <div class="mod-icon">➕</div>
      <div class="mod-body">
        <div class="mod-name">Registrar donación</div>
        <div class="mod-desc">Registra nuevas donaciones recibidas con producto, cantidad y fecha de caducidad.</div>
      </div>
      <div class="mod-arrow">→</div>
    </a>

    <!-- VER DONACIONES -->
    <a href="ver_donaciones.php" class="mod-card mod-ver-don">
      <div class="mod-icon">📋</div>
      <div class="mod-body">
        <div class="mod-name">Ver donaciones</div>
        <div class="mod-desc">Historial completo de donaciones con folio, donante, producto y cantidad recibida.</div>
      </div>
      <div class="mod-arrow">→</div>
    </a>

    <a href="entregas.php" class="mod-card" style="--accent:#b86a00">
  <div class="mod-icon" style="background:#fff3e0;">🚚</div>
  <div class="mod-body">
    <div class="mod-name">Registrar entrega</div>
    <div class="mod-desc">Registra entregas a beneficiarios y consulta el historial completo.</div>
  </div>
  <div class="mod-arrow">→</div>
</a>

  </div>

  <!-- INFO ÚLTIMA DISTRIBUCIÓN -->
  <?php if ($ultima_dist): ?>
  <div style="background:var(--surface);border:1px solid var(--border);border-radius:12px;padding:16px 20px;display:flex;align-items:center;gap:14px;">
    <span style="font-size:24px;">📅</span>
    <div>
      <div style="font-size:13px;font-weight:600;">Última distribución confirmada</div>
      <div style="font-size:12px;color:var(--ink3);font-family:'DM Mono',monospace;">
        <?= date('d/m/Y H:i', strtotime($ultima_dist)) ?>
      </div>
    </div>
    <a href="distribucion.php" style="margin-left:auto;padding:8px 16px;background:var(--blue-bg);color:var(--blue);border-radius:9px;font-size:12px;font-weight:700;text-decoration:none;">
      Nueva distribución →
    </a>
  </div>
  <?php endif; ?>

</div>

<div class="footer">
  Banco de Comida · Sistema de Gestión · <?= date('Y') ?>
</div>

</body>
</html>