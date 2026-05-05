<?php
require 'auth.php';
require 'db.php';

// Historial de donaciones unido con inventario para mostrar estado actual
$donaciones = $pdo->query("
    SELECT
        d.id,
        d.folio_seguimiento,
        d.fecha,
        d.donante,
        dd.cantidad,
        -- Buscar el producto en inventario por donante + fecha de donación
        i.id            AS inv_id,
        i.nombre        AS inv_nombre,
        i.categoria     AS inv_categoria,
        i.unidad        AS inv_unidad,
        i.cantidad      AS inv_cantidad,
        i.fecha_caducidad,
        i.alerta_activa,
        i.alerta_caducidad,
        DATEDIFF(i.fecha_caducidad, CURDATE()) AS dias_rest
    FROM donaciones d
    LEFT JOIN donacion_detalles dd ON dd.donacion_id = d.id
    LEFT JOIN inventario i
        ON i.donante = d.donante
        AND DATE(i.fecha_ingreso) = DATE(d.fecha)
        AND i.cantidad >= 0
    ORDER BY d.fecha DESC
")->fetchAll(PDO::FETCH_ASSOC);

$total = count($donaciones);
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Historial de Donaciones — Banco de Comida</title>
<link href="https://fonts.googleapis.com/css2?family=DM+Serif+Display:ital@0;1&family=DM+Mono:wght@400;500&family=DM+Sans:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<style>
:root{
  --bg:#f5f2eb;--surface:#fff;--surface2:#f0ede4;
  --border:#ddd8cc;--border2:#ccc6b8;
  --ink:#1a1a14;--ink2:#5a5a4a;--ink3:#9a9a88;
  --green:#2d7a3a;--green-bg:#e8f5eb;
  --amber:#b86a00;--amber-bg:#fff3e0;
  --red:#c0392b;--red-bg:#fdecea;
  --blue:#1a5276;--blue-bg:#e8f1f8;
}
*{margin:0;padding:0;box-sizing:border-box;}
body{font-family:'DM Sans',sans-serif;background:var(--bg);color:var(--ink);min-height:100vh;}

.nav{background:var(--ink);color:#fff;padding:0 32px;height:60px;display:flex;align-items:center;justify-content:space-between;border-bottom:3px solid var(--green);}
.nav-brand{font-family:'DM Serif Display',serif;font-size:18px;display:flex;align-items:center;gap:10px;}
.nav-links{display:flex;gap:6px;}
.nav-link{padding:7px 14px;border-radius:8px;color:rgba(255,255,255,.65);font-size:13px;text-decoration:none;transition:all .2s;}
.nav-link:hover,.nav-link.active{background:rgba(255,255,255,.1);color:#fff;}

.page{max-width:1100px;margin:0 auto;padding:32px 24px;}

.page-header{display:flex;align-items:flex-end;justify-content:space-between;margin-bottom:24px;flex-wrap:wrap;gap:12px;}
.page-title{font-family:'DM Serif Display',serif;font-size:26px;}
.page-title em{color:var(--green);font-style:italic;}
.page-sub{font-size:12px;color:var(--ink3);font-family:'DM Mono',monospace;margin-top:3px;}
.btn-back{display:inline-flex;align-items:center;gap:6px;padding:8px 16px;border-radius:9px;background:var(--surface);border:1px solid var(--border);color:var(--ink2);font-size:13px;text-decoration:none;transition:all .2s;}
.btn-back:hover{background:var(--surface2);}

.table-wrap{background:var(--surface);border:1px solid var(--border);border-radius:16px;overflow:hidden;box-shadow:0 2px 10px rgba(0,0,0,.05);}
table{width:100%;border-collapse:collapse;}
thead tr{background:var(--surface2);border-bottom:2px solid var(--border);}
th{padding:11px 14px;text-align:left;font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink2);white-space:nowrap;}
td{padding:13px 14px;font-size:13px;border-bottom:1px solid var(--border);vertical-align:middle;}
tr:last-child td{border-bottom:none;}
tr:hover td{background:var(--surface2);}

.folio{font-family:'DM Mono',monospace;font-size:11px;color:var(--ink3);max-width:140px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
.fecha-cell{font-family:'DM Mono',monospace;font-size:12px;color:var(--ink2);}
.donante-cell{font-weight:600;}

.cat-tag{display:inline-block;padding:2px 8px;border-radius:5px;font-size:10px;font-weight:700;}
.cat-granos{background:#f3eeff;color:#6b4c94;}
.cat-verduras{background:#e8f5eb;color:#2d7a3a;}
.cat-lacteos{background:#fff3e0;color:#b86a00;}
.cat-enlatados{background:#e8f1f8;color:#1a5276;}
.cat-carnes{background:#fdf0e8;color:#8b4513;}
.cat-otros{background:#f3f4f6;color:#6b7280;}

.qty-cell{font-family:'DM Mono',monospace;font-weight:600;}
.qty-restante{font-size:11px;color:var(--ink3);margin-top:2px;}

/* ESTADO EN INVENTARIO */
.inv-estado{display:flex;flex-direction:column;gap:4px;}
.badge{display:inline-flex;align-items:center;gap:4px;padding:3px 8px;border-radius:6px;font-size:10px;font-weight:700;white-space:nowrap;}
.b-ok     {background:var(--green-bg);color:var(--green);}
.b-warn   {background:var(--amber-bg);color:var(--amber);}
.b-crit   {background:var(--red-bg);  color:var(--red);}
.b-gray   {background:var(--surface2);color:var(--ink3);border:1px solid var(--border);}

.cad-cell{font-family:'DM Mono',monospace;font-size:12px;}
.cad-ok{color:var(--green);}
.cad-w{color:var(--amber);font-weight:600;}
.cad-r{color:var(--red);font-weight:700;}

.btn-inv{padding:4px 10px;border-radius:6px;background:var(--blue-bg);color:var(--blue);font-size:11px;font-weight:700;text-decoration:none;transition:all .2s;white-space:nowrap;}
.btn-inv:hover{background:var(--blue);color:#fff;}

.empty{text-align:center;padding:60px 20px;color:var(--ink3);}
.empty-icon{font-size:44px;margin-bottom:12px;}
.empty-txt{font-family:'DM Serif Display',serif;font-size:20px;color:var(--ink2);}
</style>
</head>
<body>

<nav class="nav">
  <div class="nav-brand">🌽 Banco de Comida</div>
  <div class="nav-links">
    <a href="alimentos.php"          class="nav-link">Inicio</a>
    <a href="inventario.php"         class="nav-link">Inventario</a>
    <a href="distribucion.php"       class="nav-link">Distribución</a>
    <a href="registrar_donacion.php" class="nav-link">Donaciones</a>
    <a href="logout.php"             class="nav-link">Salir</a>
  </div>
</nav>

<div class="page">
  <div class="page-header">
    <div>
      <div class="page-title">Historial de <em>donaciones</em></div>
      <div class="page-sub"><?= $total ?> registro<?= $total !== 1 ? 's' : '' ?> · Con estado actual en inventario</div>
    </div>
    <div style="display:flex;gap:10px;">
      <a href="registrar_donacion.php" style="padding:9px 18px;background:var(--green);color:#fff;border-radius:10px;font-size:13px;font-weight:700;text-decoration:none;">
        ➕ Nueva donación
      </a>
      <a href="alimentos.php" class="btn-back">← Panel</a>
    </div>
  </div>

  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Folio</th>
          <th>Fecha registro</th>
          <th>Donante</th>
          <th>Producto</th>
          <th>Categoría</th>
          <th>Cantidad donada</th>
          <th>En inventario</th>
          <th>Caducidad</th>
          <th>Estado</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
      <?php if (empty($donaciones)): ?>
        <tr><td colspan="10">
          <div class="empty">
            <div class="empty-icon">📋</div>
            <div class="empty-txt">Sin donaciones registradas</div>
            <div style="margin-top:12px;">
              <a href="registrar_donacion.php" style="color:var(--green);font-weight:700;">Registrar la primera donación →</a>
            </div>
          </div>
        </td></tr>
      <?php else: ?>
        <?php foreach ($donaciones as $d):
          $dias = $d['dias_rest'] !== null ? (int)$d['dias_rest'] : null;
          $cad_cls = $dias === null ? '' : ($dias < 0 ? 'cad-r' : ($dias <= 7 ? 'cad-w' : 'cad-ok'));
          $cad_txt = $dias === null ? '—' : ($dias < 0 ? 'Vencido' : ($dias === 0 ? 'Hoy' : "$dias días"));
        ?>
        <tr>
          <td><div class="folio" title="<?= htmlspecialchars($d['folio_seguimiento']) ?>">
            <?= htmlspecialchars(substr($d['folio_seguimiento'], 0, 18)).'…' ?>
          </div></td>
          <td><div class="fecha-cell"><?= date('d/m/Y', strtotime($d['fecha'])) ?><br>
            <span style="font-size:10px;color:var(--ink3)"><?= date('H:i', strtotime($d['fecha'])) ?></span>
          </div></td>
          <td><div class="donante-cell"><?= htmlspecialchars($d['donante']) ?></div></td>
          <td><?= $d['inv_nombre'] ? htmlspecialchars($d['inv_nombre']) : '<span style="color:var(--ink3);font-size:12px;">—</span>' ?></td>
          <td>
            <?php if ($d['inv_categoria']): ?>
              <span class="cat-tag cat-<?= $d['inv_categoria'] ?>"><?= ucfirst($d['inv_categoria']) ?></span>
            <?php else: ?>
              <span style="color:var(--ink3);font-size:12px;">—</span>
            <?php endif; ?>
          </td>
          <td>
            <div class="qty-cell"><?= number_format($d['cantidad'], 2) ?> <?= $d['inv_unidad'] ?? '' ?></div>
            <?php if ($d['inv_cantidad'] !== null && $d['inv_cantidad'] != $d['cantidad']): ?>
              <div class="qty-restante">Restante: <?= $d['inv_cantidad']+0 ?> <?= $d['inv_unidad'] ?></div>
            <?php endif; ?>
          </td>
          <td>
            <div class="inv-estado">
              <?php if ($d['inv_id']): ?>
                <?php if ($d['alerta_activa']): ?>
                  <span class="badge b-crit">🚨 Stock crítico</span>
                <?php endif; ?>
                <?php if ($d['alerta_caducidad'] == 2): ?>
                  <span class="badge b-crit">🔴 Vencido</span>
                <?php elseif ($d['alerta_caducidad'] == 1): ?>
                  <span class="badge b-warn">🟡 Por vencer</span>
                <?php elseif (!$d['alerta_activa']): ?>
                  <span class="badge b-ok">✅ En buen estado</span>
                <?php endif; ?>
              <?php else: ?>
                <span class="badge b-gray">Sin datos</span>
              <?php endif; ?>
            </div>
          </td>
          <td>
            <?php if ($d['fecha_caducidad']): ?>
              <div class="cad-cell <?= $cad_cls ?>">
                <?= date('d/m/Y', strtotime($d['fecha_caducidad'])) ?><br>
                <span style="font-size:10px"><?= $cad_txt ?></span>
              </div>
            <?php else: ?>
              <span style="color:var(--ink3);font-size:12px;">—</span>
            <?php endif; ?>
          </td>
          <td>
            <?php if ($d['inv_id']): ?>
              <a href="inventario.php" class="btn-inv">Ver en inventario →</a>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

</body>
</html>