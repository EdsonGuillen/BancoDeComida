<?php
session_start();
if (!isset($_SESSION['user_id']))     { header('Location: index.php'); exit; }
if ((int)$_SESSION['role_id'] !== 2) { header('Location: index.php?error=sin_permiso'); exit; }

require_once 'db.php';

// Detalle de una distribución específica
$ver_id = intval($_GET['id'] ?? 0);

if ($ver_id > 0) {
    // Cabecera de la distribución
    $dist = $pdo->prepare("
        SELECT d.*, u.username AS coordinador
        FROM distribuciones d
        JOIN users u ON u.id = d.coordinador_id
        WHERE d.id = :id
    ");
    $dist->execute([':id' => $ver_id]);
    $dist = $dist->fetch(PDO::FETCH_ASSOC);

    if (!$dist) { header('Location: historial_distribuciones.php'); exit; }

    // Detalle completo por beneficiario
    $detalles = $pdo->prepare("
        SELECT dd.*,
               b.nombre AS ben_nombre, b.tipo, b.num_personas,
               p.nombre AS prioridad_nombre, p.nivel AS prioridad_nivel,
               COALESCE(dd.producto_nombre, i.nombre, CONCAT('Producto #', dd.inventario_id)) AS prod_nombre,
               COALESCE(dd.producto_unidad, i.unidad, '') AS prod_unidad,
               COALESCE(i.categoria, '') AS prod_categoria
        FROM distribucion_detalles dd
        JOIN beneficiarios b ON b.id = dd.beneficiario_id
        JOIN prioridades p ON p.id = b.prioridad_id
        LEFT JOIN inventario i ON i.id = dd.inventario_id
        WHERE dd.distribucion_id = :did
        ORDER BY p.nivel ASC, b.nombre ASC, prod_nombre ASC
    ");
    $detalles->execute([':did' => $ver_id]);
    $detalles = $detalles->fetchAll(PDO::FETCH_ASSOC);

    // Agrupar por beneficiario
    $por_ben = [];
    foreach ($detalles as $row) {
        $por_ben[$row['beneficiario_id']]['info']   = $row;
        $por_ben[$row['beneficiario_id']]['prods'][] = $row;
    }

    // Totales por producto
    $totales_prod = [];
    foreach ($detalles as $row) {
        $k = $row['prod_nombre'];
        $totales_prod[$k]['nombre']   = $row['prod_nombre'];
        $totales_prod[$k]['unidad']   = $row['prod_unidad'];
        $totales_prod[$k]['total']    = ($totales_prod[$k]['total'] ?? 0) + $row['cantidad_final'];
        $totales_prod[$k]['ajustados']= ($totales_prod[$k]['ajustados'] ?? 0) + $row['ajustado_manual'];
    }

} else {
    // Lista de todas las distribuciones
    $distribuciones = $pdo->query("
        SELECT d.*,
               u.username AS coordinador,
               COUNT(dd.id) AS total_asignaciones,
               COUNT(DISTINCT dd.beneficiario_id) AS total_beneficiarios,
               COUNT(DISTINCT dd.inventario_id) AS total_productos
        FROM distribuciones d
        JOIN users u ON u.id = d.coordinador_id
        LEFT JOIN distribucion_detalles dd ON dd.distribucion_id = d.id
        GROUP BY d.id
        ORDER BY d.fecha DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
}

$etiqueta_prio = ['1'=>'CRITICA','2'=>'ALTA','3'=>'MEDIA','4'=>'ESTANDAR'];
$colores_prio  = ['1'=>'#c0392b','2'=>'#e67e22','3'=>'#b8860b','4'=>'#27ae60'];
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= $ver_id ? "Distribucion #$ver_id" : "Historial de Distribuciones" ?> - Banco de Comida</title>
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

.page{max-width:1100px;margin:0 auto;padding:32px 24px;}

/* HEADER */
.page-header{display:flex;align-items:flex-end;justify-content:space-between;margin-bottom:24px;flex-wrap:wrap;gap:12px;}
.page-title{font-family:'DM Serif Display',serif;font-size:26px;}
.page-title em{color:var(--green);font-style:italic;}
.page-sub{font-size:12px;color:var(--ink3);font-family:'DM Mono',monospace;margin-top:3px;}
.btn-back{display:inline-flex;align-items:center;gap:6px;padding:8px 16px;border-radius:9px;background:var(--surface);border:1px solid var(--border);color:var(--ink2);font-size:13px;text-decoration:none;transition:all .2s;}
.btn-back:hover{background:var(--surface2);}
.btn-nueva{padding:9px 18px;background:var(--green);color:#fff;border-radius:10px;font-size:13px;font-weight:700;text-decoration:none;}
.btn-nueva:hover{background:#236130;}

/* LISTA DE DISTRIBUCIONES */
.dist-lista{display:flex;flex-direction:column;gap:12px;}
.dist-card{background:var(--surface);border:1px solid var(--border);border-radius:14px;overflow:hidden;transition:all .2s;text-decoration:none;color:var(--ink);display:block;}
.dist-card:hover{border-color:var(--green);box-shadow:0 4px 18px rgba(0,0,0,.09);transform:translateY(-2px);}
.dist-card-body{padding:18px 22px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;}
.dist-id{font-family:'DM Mono',monospace;font-size:11px;color:var(--ink3);margin-bottom:4px;}
.dist-fecha{font-weight:700;font-size:15px;}
.dist-coord{font-size:12px;color:var(--ink2);margin-top:2px;}
.dist-chips{display:flex;gap:8px;flex-wrap:wrap;}
.dchip{display:flex;align-items:center;gap:5px;padding:6px 12px;border-radius:8px;font-size:12px;font-family:'DM Mono',monospace;}
.dchip-ben{background:var(--blue-bg);color:var(--blue);}
.dchip-prod{background:var(--green-bg);color:var(--green);}
.dchip-asig{background:var(--surface2);color:var(--ink2);border:1px solid var(--border);}
.dist-estado{padding:5px 12px;border-radius:100px;font-size:11px;font-weight:700;letter-spacing:.5px;}
.estado-confirmada{background:var(--green-bg);color:var(--green);}
.dist-arrow{font-size:18px;color:var(--ink3);}
.dist-card:hover .dist-arrow{color:var(--green);}

/* DETALLE */
.detalle-wrap{display:grid;grid-template-columns:1fr 280px;gap:20px;align-items:start;}

/* INFO CARDS */
.info-strip{display:flex;gap:12px;flex-wrap:wrap;margin-bottom:20px;}
.info-card{background:var(--surface);border:1px solid var(--border);border-radius:12px;padding:16px 20px;flex:1;min-width:140px;}
.info-card-val{font-family:'DM Serif Display',serif;font-size:26px;color:var(--ink);}
.info-card-lbl{font-size:11px;color:var(--ink3);margin-top:3px;font-family:'DM Mono',monospace;}
.info-card.verde .info-card-val{color:var(--green);}
.info-card.azul  .info-card-val{color:var(--blue);}

/* SIDEBAR DETALLE */
.detalle-sidebar{display:flex;flex-direction:column;gap:16px;}
.sidebar-card{background:var(--surface);border:1px solid var(--border);border-radius:14px;overflow:hidden;}
.sc-header{padding:12px 16px;background:var(--surface2);border-bottom:1px solid var(--border);font-weight:700;font-size:13px;}
.sc-body{padding:14px 16px;}
.prod-resumen-row{display:flex;justify-content:space-between;align-items:center;padding:7px 0;border-bottom:1px solid var(--border);font-size:12px;}
.prod-resumen-row:last-child{border-bottom:none;}
.pr-nombre{font-weight:600;color:var(--ink);}
.pr-qty{font-family:'DM Mono',monospace;font-weight:700;color:var(--green);}
.pr-ajust{font-size:10px;color:var(--amber);margin-top:2px;}

/* BENEFICIARIOS */
.ben-lista{display:flex;flex-direction:column;gap:14px;}
.ben-card{background:var(--surface);border:1px solid var(--border);border-radius:14px;overflow:hidden;}
.ben-card.prio-1{border-left:5px solid var(--p1);}
.ben-card.prio-2{border-left:5px solid var(--p2);}
.ben-card.prio-3{border-left:5px solid var(--p3);}
.ben-card.prio-4{border-left:5px solid var(--p4);}
.ben-hdr{padding:12px 16px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid var(--border);background:var(--surface2);flex-wrap:wrap;gap:8px;}
.ben-info{display:flex;align-items:center;gap:10px;}
.ben-avatar{width:38px;height:38px;border-radius:9px;display:flex;align-items:center;justify-content:center;font-size:17px;}
.ben-nombre{font-weight:700;font-size:14px;}
.ben-meta{font-size:11px;color:var(--ink3);font-family:'DM Mono',monospace;margin-top:2px;}

table.det-tabla{width:100%;border-collapse:collapse;}
table.det-tabla th{font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink3);padding:8px 14px;border-bottom:1px solid var(--border);text-align:left;}
table.det-tabla td{padding:9px 14px;border-bottom:1px solid var(--border);font-size:13px;vertical-align:middle;}
table.det-tabla tr:last-child td{border-bottom:none;}
table.det-tabla tr:hover td{background:var(--surface2);}

.qty-badge{font-family:'DM Mono',monospace;font-weight:700;color:var(--green);}
.ajust-tag{display:inline-block;padding:2px 7px;border-radius:5px;background:var(--amber-bg);color:var(--amber);font-size:10px;font-weight:700;margin-left:6px;}
.ok-tag{display:inline-block;padding:2px 7px;border-radius:5px;background:var(--green-bg);color:var(--green);font-size:10px;font-weight:700;}

.pbadge{padding:3px 9px;border-radius:100px;font-size:9px;font-weight:800;letter-spacing:1px;color:#fff;}
.p1b{background:var(--p1);}.p2b{background:var(--p2);}.p3b{background:var(--p3);}.p4b{background:var(--p4);}
.tbadge{padding:3px 9px;border-radius:100px;font-size:9px;font-weight:700;background:var(--blue-bg);color:var(--blue);}

.empty{text-align:center;padding:60px 20px;color:var(--ink3);}
.empty-icon{font-size:48px;margin-bottom:12px;}
.empty-txt{font-family:'DM Serif Display',serif;font-size:20px;color:var(--ink2);}
.empty-sub{font-size:13px;margin-top:6px;}

/* NOTAS */
.notas-box{background:var(--amber-bg);border:1px solid rgba(184,106,0,.25);border-radius:10px;padding:12px 16px;font-size:13px;color:var(--amber);margin-bottom:20px;}

@media(max-width:860px){.detalle-wrap{grid-template-columns:1fr;}}
</style>
</head>
<body>

<nav class="nav">
  <div class="nav-brand">&#127807; Banco de Comida</div>
  <div class="nav-links">
    <a href="alimentos.php"           class="nav-link">Inicio</a>
    <a href="inventario.php"          class="nav-link">Inventario</a>
    <a href="distribucion.php"        class="nav-link">Distribucion</a>
    <a href="historial_distribuciones.php" class="nav-link active">Historial</a>
    <a href="registrar_donacion.php"  class="nav-link">Donaciones</a>
    <a href="logout.php"              class="nav-link">Salir</a>
  </div>
  <span class="nav-user">Coord. Alimentos</span>
</nav>

<div class="page">

<?php if ($ver_id && isset($dist)): ?>
<!-- ══ VISTA DETALLE ══ -->
  <div class="page-header">
    <div>
      <div class="page-title">Distribucion <em>#<?= $ver_id ?></em></div>
      <div class="page-sub">
        <?= date('d/m/Y H:i', strtotime($dist['fecha'])) ?>
        &nbsp;·&nbsp; Coordinador: <?= htmlspecialchars($dist['coordinador']) ?>
        &nbsp;·&nbsp; Estado: <?= strtoupper($dist['estado']) ?>
      </div>
    </div>
    <div style="display:flex;gap:10px;">
      <a href="distribucion.php" class="btn-nueva">+ Nueva distribucion</a>
      <a href="historial_distribuciones.php" class="btn-back">&#8592; Historial</a>
    </div>
  </div>

  <?php if (!empty($dist['notas'])): ?>
  <div class="notas-box">&#128221; <strong>Notas:</strong> <?= htmlspecialchars($dist['notas']) ?></div>
  <?php endif; ?>

  <!-- STATS -->
  <div class="info-strip">
    <div class="info-card verde">
      <div class="info-card-val"><?= count($por_ben) ?></div>
      <div class="info-card-lbl">Beneficiarios atendidos</div>
    </div>
    <div class="info-card azul">
      <div class="info-card-val"><?= count($totales_prod) ?></div>
      <div class="info-card-lbl">Productos distribuidos</div>
    </div>
    <div class="info-card">
      <div class="info-card-val"><?= count($detalles) ?></div>
      <div class="info-card-lbl">Asignaciones totales</div>
    </div>
    <div class="info-card">
      <div class="info-card-val"><?= array_sum(array_column($detalles, 'ajustado_manual')) ?></div>
      <div class="info-card-lbl">Ajustes manuales</div>
    </div>
  </div>

  <div class="detalle-wrap">

    <!-- LISTA DE BENEFICIARIOS -->
    <div class="ben-lista">
      <?php foreach ($por_ben as $bid => $bdata):
        $info   = $bdata['info'];
        $pnivel = (int)$info['prioridad_nivel'];
        $avatar = $info['tipo'] === 'familiar' ? '&#128106;' : '&#128100;';
        $total_ben = array_sum(array_column($bdata['prods'], 'cantidad_final'));
      ?>
      <div class="ben-card prio-<?= $pnivel ?>">
        <div class="ben-hdr">
          <div class="ben-info">
            <div class="ben-avatar" style="background:<?= $colores_prio[$pnivel] ?? '#27ae60' ?>22"><?= $avatar ?></div>
            <div>
              <div class="ben-nombre"><?= htmlspecialchars($info['ben_nombre']) ?></div>
              <div class="ben-meta">
                <?= $info['tipo']==='familiar' ? $info['num_personas'].' personas' : 'Individual' ?>
                &nbsp;·&nbsp; Prioridad <?= htmlspecialchars($info['prioridad_nombre']) ?>
              </div>
            </div>
          </div>
          <div style="display:flex;gap:6px;align-items:center;">
            <span class="pbadge p<?= $pnivel ?>b"><?= $etiqueta_prio[$pnivel] ?? '' ?></span>
            <span class="tbadge"><?= strtoupper($info['tipo']) ?></span>
          </div>
        </div>
        <table class="det-tabla">
          <thead>
            <tr>
              <th>Producto</th>
              <th>Cantidad sugerida</th>
              <th>Cantidad entregada</th>
              <th>Estado</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($bdata['prods'] as $prod): ?>
          <tr>
            <td><strong><?= htmlspecialchars($prod['prod_nombre']) ?></strong></td>
            <td>
              <span style="font-family:'DM Mono',monospace;color:var(--ink2);">
                <?= number_format($prod['cantidad_sugerida'], 2) ?> <?= htmlspecialchars($prod['prod_unidad']) ?>
              </span>
            </td>
            <td>
              <span class="qty-badge"><?= number_format($prod['cantidad_final'], 2) ?> <?= htmlspecialchars($prod['prod_unidad']) ?></span>
            </td>
            <td>
              <?php if ($prod['ajustado_manual']): ?>
                <span class="ajust-tag">&#9998; Ajustado</span>
              <?php else: ?>
                <span class="ok-tag">&#10003; Automatico</span>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endforeach; ?>
    </div>

    <!-- SIDEBAR RESUMEN -->
    <div class="detalle-sidebar">
      <div class="sidebar-card">
        <div class="sc-header">&#128230; Resumen por producto</div>
        <div class="sc-body">
          <?php foreach ($totales_prod as $tp): ?>
          <div class="prod-resumen-row">
            <div>
              <div class="pr-nombre"><?= htmlspecialchars($tp['nombre']) ?></div>
              <?php if ($tp['ajustados'] > 0): ?>
                <div class="pr-ajust">&#9998; <?= $tp['ajustados'] ?> ajuste(s) manual(es)</div>
              <?php endif; ?>
            </div>
            <div class="pr-qty"><?= number_format($tp['total'], 2) ?> <?= htmlspecialchars($tp['unidad']) ?></div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="sidebar-card">
        <div class="sc-header">&#128101; Beneficiarios por prioridad</div>
        <div class="sc-body">
          <?php
          $por_prio = [];
          foreach ($por_ben as $bid => $bdata) {
              $pnivel = $bdata['info']['prioridad_nivel'];
              $por_prio[$pnivel][] = $bdata['info']['ben_nombre'];
          }
          ksort($por_prio);
          foreach ($por_prio as $nivel => $nombres):
          ?>
          <div style="margin-bottom:10px;">
            <div style="display:flex;align-items:center;gap:6px;margin-bottom:5px;">
              <span class="pbadge p<?= $nivel ?>b"><?= $etiqueta_prio[$nivel] ?? 'NIVEL '.$nivel ?></span>
              <span style="font-size:11px;color:var(--ink3);font-family:'DM Mono',monospace;"><?= count($nombres) ?> beneficiario(s)</span>
            </div>
            <?php foreach ($nombres as $nombre): ?>
            <div style="font-size:12px;color:var(--ink2);padding:2px 0 2px 4px;border-left:2px solid <?= $colores_prio[$nivel] ?? '#ccc' ?>;">
              <?= htmlspecialchars($nombre) ?>
            </div>
            <?php endforeach; ?>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

  </div>

<?php else: ?>
<!-- ══ LISTA DE DISTRIBUCIONES ══ -->
  <div class="page-header">
    <div>
      <div class="page-title">Historial de <em>distribuciones</em></div>
      <div class="page-sub"><?= count($distribuciones ?? []) ?> distribucion(es) registrada(s)</div>
    </div>
    <div style="display:flex;gap:10px;">
      <a href="distribucion.php" class="btn-nueva">+ Nueva distribucion</a>
      <a href="alimentos.php" class="btn-back">&#8592; Panel</a>
    </div>
  </div>

  <?php if (empty($distribuciones)): ?>
  <div class="empty">
    <div class="empty-icon">&#128230;</div>
    <div class="empty-txt">Sin distribuciones registradas</div>
    <div class="empty-sub">Confirma una distribucion para verla aqui.</div>
    <div style="margin-top:16px;">
      <a href="distribucion.php" style="color:var(--green);font-weight:700;">Ir a distribucion</a>
    </div>
  </div>
  <?php else: ?>
  <div class="dist-lista">
    <?php foreach ($distribuciones as $d): ?>
    <a href="historial_distribuciones.php?id=<?= $d['id'] ?>" class="dist-card">
      <div class="dist-card-body">
        <div>
          <div class="dist-id">Distribucion #<?= $d['id'] ?></div>
          <div class="dist-fecha"><?= date('d/m/Y', strtotime($d['fecha'])) ?> &nbsp; <span style="font-size:13px;color:var(--ink2);font-family:'DM Mono',monospace"><?= date('H:i', strtotime($d['fecha'])) ?></span></div>
          <div class="dist-coord">Coordinador: <?= htmlspecialchars($d['coordinador']) ?></div>
          <?php if (!empty($d['notas'])): ?>
          <div style="font-size:11px;color:var(--ink3);margin-top:4px;">&#128221; <?= htmlspecialchars(mb_substr($d['notas'],0,60)) ?><?= strlen($d['notas'])>60?'...':'' ?></div>
          <?php endif; ?>
        </div>
        <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
          <div class="dist-chips">
            <div class="dchip dchip-ben">&#128101; <?= $d['total_beneficiarios'] ?> beneficiarios</div>
            <div class="dchip dchip-prod">&#128230; <?= $d['total_productos'] ?> productos</div>
            <div class="dchip dchip-asig">&#9998; <?= $d['total_asignaciones'] ?> asignaciones</div>
          </div>
          <span class="dist-estado estado-<?= $d['estado'] ?>"><?= strtoupper($d['estado']) ?></span>
          <span class="dist-arrow">&#8594;</span>
        </div>
      </div>
    </a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
<?php endif; ?>

</div>
</body>
</html>
