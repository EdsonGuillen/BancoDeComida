<?php
// ============================================================
//  BANCO DE COMIDA — src/entregas.php
//  Registro de entregas e historial
//  Acceso: Coordinador de Alimentos (2) y Coordinador de Rutas (3)
// ============================================================

session_start();
if (!isset($_SESSION['user_id'])) { header('Location: index.php'); exit; }
if (!in_array((int)$_SESSION['role_id'], [2, 3])) {
    header('Location: index.php?error=sin_permiso'); exit;
}

require_once 'db.php';

$user_id  = $_SESSION['user_id'];
$role_id  = (int)$_SESSION['role_id'];
$mensaje  = '';
$tipo_msg = '';

// ============================================================
//  ACCIÓN: REGISTRAR ENTREGA
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'registrar') {
    $ben_id      = intval($_POST['beneficiario_id']   ?? 0);
    $dist_id     = intval($_POST['distribucion_id']   ?? 0) ?: null;
    $estado      = trim($_POST['estado']              ?? 'completada');
    $obs         = trim($_POST['observaciones']       ?? '');
    $fecha       = trim($_POST['fecha_entrega']       ?? date('Y-m-d\TH:i'));
    $productos   = $_POST['productos']                ?? [];

    // Validar campos obligatorios
    $errores = [];
    if (!$ben_id)         $errores[] = 'Selecciona un beneficiario.';
    if (empty($productos))$errores[] = 'Agrega al menos un producto.';

    // Verificar que exista asignación previa si no viene de distribución
    if (!$dist_id && !$ben_id) {
        $errores[] = 'Debe existir una asignación aprobada para registrar la entrega.';
    }

    // Verificar que el beneficiario tenga asignación (distribución confirmada)
    if ($ben_id && !$dist_id) {
        $tiene_asig = $pdo->prepare("
            SELECT COUNT(*) FROM distribucion_detalles dd
            JOIN distribuciones d ON d.id = dd.distribucion_id
            WHERE dd.beneficiario_id = :bid AND d.estado = 'confirmada'
        ");
        $tiene_asig->execute([':bid' => $ben_id]);
        if ($tiene_asig->fetchColumn() == 0) {
            $errores[] = 'Este beneficiario no tiene una asignación aprobada. Debe confirmarse una distribución primero.';
        }
    }

    if (!empty($errores)) {
        $mensaje  = implode(' | ', $errores);
        $tipo_msg = 'warning';
    } else {
        // Crear entrega
        $pdo->prepare("
            INSERT INTO entregas (distribucion_id, beneficiario_id, responsable_id, fecha_entrega, estado, observaciones)
            VALUES (:did, :bid, :uid, :fe, :est, :obs)
        ")->execute([
            ':did' => $dist_id, ':bid' => $ben_id,  ':uid' => $user_id,
            ':fe'  => str_replace('T', ' ', $fecha), ':est' => $estado, ':obs' => $obs,
        ]);
        $entrega_id = $pdo->lastInsertId();

        $stmt_det = $pdo->prepare("
            INSERT INTO entrega_detalles
                (entrega_id, inventario_id, producto_nombre, producto_unidad, cantidad_asignada, cantidad_entregada)
            VALUES (:eid, :iid, :pn, :pu, :ca, :ce)
        ");

        $total_prods = 0;
        foreach ($productos as $prod) {
            $qty_ent = floatval($prod['cantidad_entregada'] ?? 0);
            if ($qty_ent <= 0) continue;

            $stmt_det->execute([
                ':eid' => $entrega_id,
                ':iid' => intval($prod['inventario_id']) ?: null,
                ':pn'  => trim($prod['nombre']),
                ':pu'  => trim($prod['unidad']),
                ':ca'  => floatval($prod['cantidad_asignada'] ?? 0),
                ':ce'  => $qty_ent,
            ]);
            $total_prods++;
        }

        $nombre_ben = $pdo->prepare("SELECT nombre FROM beneficiarios WHERE id=:id");
        $nombre_ben->execute([':id' => $ben_id]);
        $nombre_ben = $nombre_ben->fetchColumn();

        $_SESSION['flash_msg']  = "Entrega registrada para \"$nombre_ben\" con $total_prods producto(s).";
        $_SESSION['flash_tipo'] = 'success';
        header('Location: entregas.php?tab=historial');
        exit;
    }
}

// Flash
if (isset($_SESSION['flash_msg'])) {
    $mensaje  = $_SESSION['flash_msg'];
    $tipo_msg = $_SESSION['flash_tipo'] ?? 'info';
    unset($_SESSION['flash_msg'], $_SESSION['flash_tipo']);
}

// ============================================================
//  DATOS PARA EL FORMULARIO
// ============================================================

// Beneficiarios con asignación confirmada (distribución confirmada)
$beneficiarios_con_asig = $pdo->query("
    SELECT DISTINCT b.id, b.nombre, b.tipo, b.num_personas,
           p.nombre AS prioridad_nombre, p.nivel AS prioridad_nivel,
           MAX(d.fecha) AS ultima_dist
    FROM beneficiarios b
    JOIN distribucion_detalles dd ON dd.beneficiario_id = b.id
    JOIN distribuciones d ON d.id = dd.distribucion_id AND d.estado = 'confirmada'
    JOIN prioridades p ON p.id = b.prioridad_id
    WHERE b.activo = 1
    GROUP BY b.id
    ORDER BY p.nivel ASC, b.nombre ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Distribuciones confirmadas para el select
$distribuciones = $pdo->query("
    SELECT d.id, d.fecha,
           COUNT(DISTINCT dd.beneficiario_id) AS num_ben
    FROM distribuciones d
    JOIN distribucion_detalles dd ON dd.distribucion_id = d.id
    WHERE d.estado = 'confirmada'
    GROUP BY d.id
    ORDER BY d.fecha DESC
")->fetchAll(PDO::FETCH_ASSOC);

// ============================================================
//  HISTORIAL — FILTROS
// ============================================================
$f_fecha_ini  = trim($_GET['fecha_ini']     ?? '');
$f_fecha_fin  = trim($_GET['fecha_fin']     ?? '');
$f_ben        = intval($_GET['beneficiario']?? 0);
$f_producto   = trim($_GET['producto']      ?? '');
$tab          = $_GET['tab']                ?? 'registro';

$where_parts = [];
$params      = [];

if ($f_fecha_ini) { $where_parts[] = "e.fecha_entrega >= :fi"; $params[':fi'] = $f_fecha_ini.' 00:00:00'; }
if ($f_fecha_fin) { $where_parts[] = "e.fecha_entrega <= :ff"; $params[':ff'] = $f_fecha_fin.' 23:59:59'; }
if ($f_ben)       { $where_parts[] = "e.beneficiario_id = :ben"; $params[':ben'] = $f_ben; }
if ($f_producto)  { $where_parts[] = "EXISTS (SELECT 1 FROM entrega_detalles ed2 WHERE ed2.entrega_id=e.id AND ed2.producto_nombre LIKE :prod)";
                    $params[':prod'] = '%'.$f_producto.'%'; }

$where_sql = $where_parts ? 'WHERE '.implode(' AND ', $where_parts) : '';

$historial = $pdo->prepare("
    SELECT e.*,
           b.nombre AS ben_nombre, b.tipo AS ben_tipo,
           u.username AS responsable,
           d.id AS dist_id
    FROM entregas e
    JOIN beneficiarios b ON b.id = e.beneficiario_id
    JOIN users u ON u.id = e.responsable_id
    LEFT JOIN distribuciones d ON d.id = e.distribucion_id
    $where_sql
    ORDER BY e.fecha_entrega DESC
");
$historial->execute($params);
$historial = $historial->fetchAll(PDO::FETCH_ASSOC);

// Todos los beneficiarios para el filtro
$todos_ben = $pdo->query("SELECT id, nombre FROM beneficiarios WHERE activo=1 ORDER BY nombre")->fetchAll(PDO::FETCH_ASSOC);

// Productos únicos para el filtro
$productos_unicos = $pdo->query("SELECT DISTINCT producto_nombre FROM entrega_detalles ORDER BY producto_nombre")->fetchAll(PDO::FETCH_COLUMN);

$estado_cls = [
    'completada'    => 'est-comp',
    'parcial'       => 'est-parc',
    'no_entregada'  => 'est-no',
];
$estado_lbl = [
    'completada'    => '✅ Completada',
    'parcial'       => '⚠️ Parcial',
    'no_entregada'  => '❌ No entregada',
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Entregas — Banco de Comida</title>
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
}
*{margin:0;padding:0;box-sizing:border-box;}
body{font-family:'DM Sans',sans-serif;background:var(--bg);color:var(--ink);min-height:100vh;}

.nav{background:var(--ink);color:#fff;padding:0 28px;height:60px;display:flex;align-items:center;justify-content:space-between;border-bottom:3px solid var(--green);position:sticky;top:0;z-index:100;}
.nav-brand{font-family:'DM Serif Display',serif;font-size:18px;display:flex;align-items:center;gap:10px;}
.nav-links{display:flex;gap:6px;}
.nav-link{padding:7px 13px;border-radius:8px;color:rgba(255,255,255,.65);font-size:13px;text-decoration:none;transition:all .2s;}
.nav-link:hover,.nav-link.active{background:rgba(255,255,255,.1);color:#fff;}
.nav-user{font-size:12px;color:rgba(255,255,255,.5);font-family:'DM Mono',monospace;}

.page{max-width:1100px;margin:0 auto;padding:28px 24px;}

.page-header{display:flex;align-items:flex-end;justify-content:space-between;margin-bottom:22px;flex-wrap:wrap;gap:12px;}
.page-title{font-family:'DM Serif Display',serif;font-size:26px;}
.page-title em{color:var(--green);font-style:italic;}
.page-sub{font-size:12px;color:var(--ink3);font-family:'DM Mono',monospace;margin-top:3px;}

/* TABS */
.tabs{display:flex;gap:4px;margin-bottom:22px;background:var(--surface2);border-radius:12px;padding:4px;border:1px solid var(--border);max-width:400px;}
.tab-btn{flex:1;padding:10px;border:none;border-radius:9px;background:none;font-family:'DM Sans',sans-serif;font-size:13px;font-weight:600;color:var(--ink2);cursor:pointer;transition:all .2s;}
.tab-btn.active{background:var(--surface);color:var(--ink);box-shadow:0 2px 8px rgba(0,0,0,.08);}
.tab-content{display:none;}
.tab-content.active{display:block;}

/* ALERT */
.alert-msg{padding:12px 18px;border-radius:10px;font-size:13px;margin-bottom:18px;font-weight:500;}
.a-success{background:var(--green-bg);border:1px solid rgba(45,122,58,.25);color:var(--green);}
.a-warning{background:var(--amber-bg);border:1px solid rgba(184,106,0,.25);color:var(--amber);}
.a-danger {background:var(--red-bg); border:1px solid rgba(192,57,43,.25); color:var(--red);}

/* FORM REGISTRO */
.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:20px;}
.form-card{background:var(--surface);border:1px solid var(--border);border-radius:16px;padding:24px;box-shadow:0 2px 10px rgba(0,0,0,.05);}
.form-card-title{font-family:'DM Serif Display',serif;font-size:17px;margin-bottom:18px;padding-bottom:10px;border-bottom:1px solid var(--border);}
.fg{display:flex;flex-direction:column;gap:5px;margin-bottom:14px;}
.fl{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink2);}
.fi,.fs{border:1.5px solid var(--border2);background:var(--surface2);border-radius:10px;padding:10px 13px;font-family:'DM Sans',sans-serif;font-size:13px;color:var(--ink);outline:none;width:100%;transition:border-color .2s;}
.fi:focus,.fs:focus{border-color:var(--green);box-shadow:0 0 0 3px rgba(45,122,58,.1);}
.fi.error,.fs.error{border-color:var(--red);box-shadow:0 0 0 3px rgba(192,57,43,.1);}
.fh{font-size:11px;color:var(--ink3);font-family:'DM Mono',monospace;}
.ftextarea{border:1.5px solid var(--border2);background:var(--surface2);border-radius:10px;padding:10px 13px;font-family:'DM Sans',sans-serif;font-size:13px;color:var(--ink);outline:none;width:100%;resize:vertical;min-height:70px;transition:border-color .2s;}
.ftextarea:focus{border-color:var(--green);}

/* BEN INFO BOX */
.ben-info-box{background:var(--green-bg);border:1px solid rgba(45,122,58,.25);border-radius:10px;padding:14px;margin-bottom:14px;display:none;}
.ben-info-box.show{display:block;}
.bin-nombre{font-weight:700;font-size:15px;color:var(--green);}
.bin-meta{font-size:12px;color:var(--ink2);margin-top:3px;font-family:'DM Mono',monospace;}
.bin-dist{font-size:11px;color:var(--ink3);margin-top:4px;}

/* PRODUCTOS ASIGNADOS */
.prods-section{background:var(--surface);border:1px solid var(--border);border-radius:16px;padding:22px;margin-top:20px;box-shadow:0 2px 10px rgba(0,0,0,.05);}
.prods-title{font-family:'DM Serif Display',serif;font-size:17px;margin-bottom:6px;}
.prods-sub{font-size:12px;color:var(--ink3);margin-bottom:16px;font-family:'DM Mono',monospace;}

.prod-row{display:grid;grid-template-columns:1fr 120px 130px 30px;gap:10px;align-items:center;padding:10px 14px;background:var(--surface2);border:1px solid var(--border);border-radius:10px;margin-bottom:8px;}
.prod-row:last-child{margin-bottom:0;}
.prod-nombre{font-weight:600;font-size:13px;}
.prod-asig{font-family:'DM Mono',monospace;font-size:12px;color:var(--ink3);}
.qty-inp{border:1.5px solid var(--border2);background:#fff;border-radius:8px;padding:7px 10px;font-family:'DM Mono',monospace;font-size:13px;color:var(--ink);outline:none;width:100%;transition:border-color .2s;text-align:right;}
.qty-inp:focus{border-color:var(--green);box-shadow:0 0 0 3px rgba(45,122,58,.1);}
.qty-inp.over{border-color:var(--red);background:var(--red-bg);}
.btn-del-prod{width:28px;height:28px;border-radius:7px;border:none;background:var(--red-bg);color:var(--red);cursor:pointer;font-size:13px;transition:all .2s;display:flex;align-items:center;justify-content:center;}
.btn-del-prod:hover{background:var(--red);color:#fff;}

.no-asig-msg{background:var(--red-bg);border:1px solid rgba(192,57,43,.25);border-radius:10px;padding:14px;font-size:13px;color:var(--red);text-align:center;display:none;}
.no-asig-msg.show{display:block;}

.btn-submit{padding:14px 32px;background:var(--green);color:#fff;border:none;border-radius:12px;font-family:'DM Serif Display',serif;font-size:16px;cursor:pointer;transition:all .25s;margin-top:20px;}
.btn-submit:hover{background:#236130;transform:translateY(-1px);box-shadow:0 8px 20px rgba(45,122,58,.35);}
.btn-submit:disabled{background:var(--ink3);cursor:not-allowed;transform:none;box-shadow:none;}

/* FILTROS HISTORIAL */
.filtros{background:var(--surface);border:1px solid var(--border);border-radius:14px;padding:18px 22px;margin-bottom:18px;display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;}
.fg-small{display:flex;flex-direction:column;gap:4px;min-width:150px;}
.fl-small{font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink2);}
.fi-small,.fs-small{border:1.5px solid var(--border2);background:var(--surface2);border-radius:8px;padding:7px 10px;font-family:'DM Sans',sans-serif;font-size:12px;color:var(--ink);outline:none;width:100%;transition:border-color .2s;}
.fi-small:focus,.fs-small:focus{border-color:var(--green);}
.btn-filtrar{padding:8px 18px;background:var(--green);color:#fff;border:none;border-radius:9px;font-family:'DM Sans',sans-serif;font-size:13px;font-weight:700;cursor:pointer;transition:all .2s;}
.btn-filtrar:hover{background:#236130;}
.btn-limpiar{padding:8px 14px;background:var(--surface2);border:1px solid var(--border);color:var(--ink2);border-radius:9px;font-size:13px;text-decoration:none;transition:all .2s;}
.btn-limpiar:hover{background:var(--border);}

/* TABLA HISTORIAL */
.table-wrap{background:var(--surface);border:1px solid var(--border);border-radius:14px;overflow:hidden;box-shadow:0 2px 10px rgba(0,0,0,.05);}
table{width:100%;border-collapse:collapse;}
thead tr{background:var(--surface2);border-bottom:2px solid var(--border);}
th{padding:11px 14px;text-align:left;font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink2);white-space:nowrap;}
td{padding:12px 14px;font-size:13px;border-bottom:1px solid var(--border);vertical-align:top;}
tr:last-child td{border-bottom:none;}
tr:hover td{background:var(--surface2);}

.mono{font-family:'DM Mono',monospace;font-size:12px;}
.ben-tag{font-weight:600;font-size:13px;}
.tipo-tag{display:inline-block;padding:2px 7px;border-radius:5px;font-size:10px;font-weight:700;}
.tt-fam{background:#e8f0f8;color:#1a5276;}
.tt-ind{background:#e8f5eb;color:#2d7a3a;}

.est-comp{background:var(--green-bg);color:var(--green);padding:4px 10px;border-radius:100px;font-size:10px;font-weight:700;white-space:nowrap;}
.est-parc{background:var(--amber-bg);color:var(--amber);padding:4px 10px;border-radius:100px;font-size:10px;font-weight:700;white-space:nowrap;}
.est-no  {background:var(--red-bg);  color:var(--red);  padding:4px 10px;border-radius:100px;font-size:10px;font-weight:700;white-space:nowrap;}

.prod-lista{display:flex;flex-direction:column;gap:3px;}
.prod-chip{font-size:11px;font-family:'DM Mono',monospace;color:var(--ink2);}
.prod-chip strong{color:var(--green);}

/* EXPAND ROW */
.btn-expand{padding:4px 10px;border-radius:6px;background:var(--blue-bg);color:var(--blue);border:none;font-size:11px;font-weight:700;cursor:pointer;transition:all .2s;}
.btn-expand:hover{background:var(--blue);color:#fff;}
.detail-row{display:none;}
.detail-row.open{display:table-row;}
.detail-cell{padding:0 14px 14px!important;background:var(--surface2);}
.detail-inner{background:#fff;border:1px solid var(--border);border-radius:10px;padding:14px;}

/* EMPTY */
.empty{text-align:center;padding:50px 20px;color:var(--ink3);}
.empty-icon{font-size:44px;margin-bottom:10px;}
.empty-txt{font-family:'DM Serif Display',serif;font-size:18px;color:var(--ink2);}

/* STATS BAR */
.stats-bar{display:flex;gap:12px;flex-wrap:wrap;margin-bottom:18px;}
.stat-pill{background:var(--surface);border:1px solid var(--border);border-radius:10px;padding:10px 16px;display:flex;align-items:center;gap:10px;}
.stat-pill-val{font-family:'DM Serif Display',serif;font-size:22px;}
.stat-pill-lbl{font-size:11px;color:var(--ink3);}

@media(max-width:700px){.form-grid{grid-template-columns:1fr;}.prod-row{grid-template-columns:1fr 100px 30px;}}
</style>
</head>
<body>

<nav class="nav">
  <div class="nav-brand">🌽 Banco de Comida</div>
  <div class="nav-links">
    <?php if ($role_id === 2): ?>
      <a href="alimentos.php"  class="nav-link">Inicio</a>
      <a href="inventario.php" class="nav-link">Inventario</a>
      <a href="distribucion.php" class="nav-link">Distribución</a>
    <?php else: ?>
      <a href="index.php"  class="nav-link">Inicio</a>
      <a href="rutas.php"  class="nav-link">Rutas</a>
    <?php endif; ?>
    <a href="entregas.php" class="nav-link active">Entregas</a>
    <a href="logout.php"   class="nav-link">Salir</a>
  </div>
  <span class="nav-user"><?= $role_id === 2 ? 'Coord. Alimentos' : 'Coord. Rutas' ?></span>
</nav>

<div class="page">

  <div class="page-header">
    <div>
      <div class="page-title">Registro de <em>entregas</em></div>
      <div class="page-sub">Registra y consulta el historial de entregas a beneficiarios</div>
    </div>
  </div>

  <?php if ($mensaje): ?>
  <div class="alert-msg a-<?= $tipo_msg ?>"><?= htmlspecialchars($mensaje) ?></div>
  <?php endif; ?>

  <!-- TABS -->
  <div class="tabs">
    <button class="tab-btn <?= $tab==='registro'  ?'active':'' ?>" onclick="switchTab('registro',this)">📝 Registrar entrega</button>
    <button class="tab-btn <?= $tab==='historial' ?'active':'' ?>" onclick="switchTab('historial',this)">📋 Historial</button>
  </div>

  <!-- ══ TAB REGISTRO ══ -->
  <div class="tab-content <?= $tab==='registro'?'active':'' ?>" id="tab-registro">

    <?php if (empty($beneficiarios_con_asig)): ?>
    <div class="alert-msg a-warning">
      ⚠️ No hay beneficiarios con asignación confirmada. Primero confirma una distribución en el módulo de Distribución.
    </div>
    <?php else: ?>

    <form method="POST" id="formEntrega">
      <input type="hidden" name="accion" value="registrar">

      <div class="form-grid">

        <!-- COLUMNA 1: BENEFICIARIO Y DISTRIBUCIÓN -->
        <div class="form-card">
          <div class="form-card-title">👤 Beneficiario y asignación</div>

          <div class="fg">
            <label class="fl">Distribución de origen</label>
            <select class="fs" name="distribucion_id" id="selDist" onchange="cargarPorDistribucion()">
              <option value="">— Entrega libre (sin distribución específica) —</option>
              <?php foreach ($distribuciones as $d): ?>
              <option value="<?= $d['id'] ?>">
                Distribución #<?= $d['id'] ?> — <?= date('d/m/Y', strtotime($d['fecha'])) ?>
                (<?= $d['num_ben'] ?> beneficiarios)
              </option>
              <?php endforeach; ?>
            </select>
            <span class="fh">Selecciona la distribución confirmada de referencia</span>
          </div>

          <div class="fg">
            <label class="fl">Beneficiario *</label>
            <select class="fs" name="beneficiario_id" id="selBen" onchange="cargarProductos()" required>
              <option value="">— Selecciona un beneficiario —</option>
              <?php foreach ($beneficiarios_con_asig as $b): ?>
              <option value="<?= $b['id'] ?>"
                data-tipo="<?= $b['tipo'] ?>"
                data-personas="<?= $b['num_personas'] ?>"
                data-prio="<?= htmlspecialchars($b['prioridad_nombre']) ?>"
                data-dist="<?= date('d/m/Y', strtotime($b['ultima_dist'])) ?>">
                <?= htmlspecialchars($b['nombre']) ?>
                (<?= $b['tipo']==='familiar' ? $b['num_personas'].' pers.' : 'Individual' ?>)
                — Prio. <?= $b['prioridad_nombre'] ?>
              </option>
              <?php endforeach; ?>
            </select>
            <div class="no-asig-msg" id="noAsigMsg">
              🚫 Este beneficiario no tiene asignación aprobada. Confirma una distribución primero.
            </div>
          </div>

          <!-- INFO BOX -->
          <div class="ben-info-box" id="benInfoBox">
            <div class="bin-nombre" id="binNombre">—</div>
            <div class="bin-meta" id="binMeta">—</div>
            <div class="bin-dist" id="binDist">—</div>
          </div>

          <div class="fg">
            <label class="fl">Fecha y hora de entrega</label>
            <input class="fi" type="datetime-local" name="fecha_entrega"
                   value="<?= date('Y-m-d\TH:i') ?>" required>
          </div>

          <div class="fg">
            <label class="fl">Estado de la entrega</label>
            <select class="fs" name="estado">
              <option value="completada">✅ Completada — todos los productos entregados</option>
              <option value="parcial">⚠️ Parcial — entrega incompleta</option>
              <option value="no_entregada">❌ No entregada — no se pudo realizar</option>
            </select>
          </div>

          <div class="fg">
            <label class="fl">Observaciones</label>
            <textarea class="ftextarea" name="observaciones" placeholder="Notas sobre la entrega..."></textarea>
          </div>
        </div>

        <!-- COLUMNA 2: DATOS EXTRA -->
        <div class="form-card">
          <div class="form-card-title">ℹ️ Información de la asignación</div>
          <div style="color:var(--ink3);font-size:13px;text-align:center;padding:30px 0;" id="infoPlaceholder">
            Selecciona un beneficiario para ver su asignación
          </div>
          <div id="asigInfo" style="display:none;">
            <div style="margin-bottom:14px;">
              <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink3);margin-bottom:8px;">Última distribución asignada</div>
              <div id="asigResumen" style="font-family:'DM Mono',monospace;font-size:12px;color:var(--ink2);line-height:1.8;"></div>
            </div>
            <div style="background:var(--amber-bg);border:1px solid rgba(184,106,0,.2);border-radius:9px;padding:12px;font-size:12px;color:var(--amber);">
              ℹ️ Las cantidades sugeridas se cargan automáticamente en la sección de productos. Puedes ajustarlas antes de guardar.
            </div>
          </div>
        </div>

      </div>

      <!-- PRODUCTOS -->
      <div class="prods-section">
        <div class="prods-title">📦 Productos a entregar</div>
        <div class="prods-sub">Cargados automáticamente desde la asignación. Ajusta las cantidades si es necesario.</div>

        <div id="productosList">
          <div style="color:var(--ink3);font-size:13px;text-align:center;padding:20px 0;">
            Selecciona un beneficiario para cargar sus productos asignados.
          </div>
        </div>

        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-top:16px;">
          <div style="font-size:12px;color:var(--ink3)" id="totalProductos"></div>
          <button type="submit" class="btn-submit" id="btnGuardar" disabled onclick="return validarForm()">
            ✅ Guardar entrega
          </button>
        </div>
      </div>
    </form>

    <?php endif; ?>
  </div>

  <!-- ══ TAB HISTORIAL ══ -->
  <div class="tab-content <?= $tab==='historial'?'active':'' ?>" id="tab-historial">

    <!-- STATS -->
    <?php
    $total_ent  = count($historial);
    $completadas= count(array_filter($historial, fn($e) => $e['estado']==='completada'));
    $parciales  = count(array_filter($historial, fn($e) => $e['estado']==='parcial'));
    ?>
    <div class="stats-bar">
      <div class="stat-pill"><div class="stat-pill-val"><?= $total_ent ?></div><div class="stat-pill-lbl">Entregas<?= $where_sql?' (filtradas)':' totales' ?></div></div>
      <div class="stat-pill"><div class="stat-pill-val" style="color:var(--green)"><?= $completadas ?></div><div class="stat-pill-lbl">Completadas</div></div>
      <div class="stat-pill"><div class="stat-pill-val" style="color:var(--amber)"><?= $parciales ?></div><div class="stat-pill-lbl">Parciales</div></div>
    </div>

    <!-- FILTROS -->
    <form method="GET" class="filtros">
      <input type="hidden" name="tab" value="historial">
      <div class="fg-small">
        <label class="fl-small">Fecha inicio</label>
        <input class="fi-small" type="date" name="fecha_ini" value="<?= htmlspecialchars($f_fecha_ini) ?>">
      </div>
      <div class="fg-small">
        <label class="fl-small">Fecha fin</label>
        <input class="fi-small" type="date" name="fecha_fin" value="<?= htmlspecialchars($f_fecha_fin) ?>">
      </div>
      <div class="fg-small">
        <label class="fl-small">Beneficiario</label>
        <select class="fs-small" name="beneficiario">
          <option value="">Todos</option>
          <?php foreach ($todos_ben as $b): ?>
          <option value="<?= $b['id'] ?>" <?= $f_ben===$b['id']?'selected':'' ?>><?= htmlspecialchars($b['nombre']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="fg-small">
        <label class="fl-small">Producto</label>
        <input class="fi-small" type="text" name="producto" placeholder="Buscar producto..." value="<?= htmlspecialchars($f_producto) ?>">
      </div>
      <button type="submit" class="btn-filtrar">🔍 Filtrar</button>
      <a href="entregas.php?tab=historial" class="btn-limpiar">✕ Limpiar</a>
    </form>

    <!-- TABLA -->
    <?php if (empty($historial)): ?>
    <div class="empty">
      <div class="empty-icon">📋</div>
      <div class="empty-txt">Sin entregas registradas<?= $where_sql?' con este filtro':'' ?></div>
    </div>
    <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>#</th>
            <th>Fecha entrega</th>
            <th>Beneficiario</th>
            <th>Productos entregados</th>
            <th>Estado</th>
            <th>Responsable</th>
            <th>Ref. Dist.</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($historial as $e):
          // Obtener detalles de productos
          $dets = $pdo->prepare("SELECT * FROM entrega_detalles WHERE entrega_id=:id ORDER BY producto_nombre");
          $dets->execute([':id' => $e['id']]);
          $dets = $dets->fetchAll(PDO::FETCH_ASSOC);
        ?>
        <tr>
          <td class="mono">#<?= $e['id'] ?></td>
          <td>
            <div class="mono"><?= date('d/m/Y', strtotime($e['fecha_entrega'])) ?></div>
            <div class="mono" style="color:var(--ink3)"><?= date('H:i', strtotime($e['fecha_entrega'])) ?></div>
          </td>
          <td>
            <div class="ben-tag"><?= htmlspecialchars($e['ben_nombre']) ?></div>
            <span class="tipo-tag <?= $e['ben_tipo']==='familiar'?'tt-fam':'tt-ind' ?>"><?= strtoupper($e['ben_tipo']) ?></span>
          </td>
          <td>
            <div class="prod-lista">
              <?php foreach (array_slice($dets, 0, 3) as $det): ?>
              <div class="prod-chip">
                <strong><?= number_format($det['cantidad_entregada'],2) ?> <?= htmlspecialchars($det['producto_unidad']) ?></strong>
                <?= htmlspecialchars($det['producto_nombre']) ?>
              </div>
              <?php endforeach; ?>
              <?php if (count($dets) > 3): ?>
              <div class="prod-chip" style="color:var(--ink3)">+<?= count($dets)-3 ?> más...</div>
              <?php endif; ?>
            </div>
          </td>
          <td><span class="<?= $estado_cls[$e['estado']] ?? 'est-comp' ?>"><?= $estado_lbl[$e['estado']] ?? '' ?></span></td>
          <td class="mono"><?= htmlspecialchars($e['responsable']) ?></td>
          <td class="mono" style="color:var(--ink3)"><?= $e['dist_id'] ? '#'.$e['dist_id'] : '—' ?></td>
          <td>
            <button class="btn-expand" onclick="toggleDetalle(<?= $e['id'] ?>)">Ver más</button>
          </td>
        </tr>
        <tr class="detail-row" id="detail-<?= $e['id'] ?>">
          <td class="detail-cell" colspan="8">
            <div class="detail-inner">
              <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;flex-wrap:wrap;">
                <div>
                  <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink3);margin-bottom:10px;">Detalle de productos</div>
                  <?php foreach ($dets as $det): ?>
                  <div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid var(--border);font-size:13px;">
                    <span><?= htmlspecialchars($det['producto_nombre']) ?></span>
                    <span>
                      <span style="font-family:'DM Mono',monospace;font-weight:700;color:var(--green)"><?= number_format($det['cantidad_entregada'],2) ?></span>
                      <span style="color:var(--ink3)"> / <?= number_format($det['cantidad_asignada'],2) ?> <?= htmlspecialchars($det['producto_unidad']) ?></span>
                    </span>
                  </div>
                  <?php endforeach; ?>
                </div>
                <div>
                  <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink3);margin-bottom:10px;">Información general</div>
                  <div style="font-size:12px;line-height:2;font-family:'DM Mono',monospace;color:var(--ink2);">
                    <div>Responsable: <strong><?= htmlspecialchars($e['responsable']) ?></strong></div>
                    <div>Fecha: <strong><?= date('d/m/Y H:i', strtotime($e['fecha_entrega'])) ?></strong></div>
                    <?php if ($e['dist_id']): ?><div>Distribución ref.: <strong>#<?= $e['dist_id'] ?></strong></div><?php endif; ?>
                    <?php if ($e['observaciones']): ?><div>Notas: <?= htmlspecialchars($e['observaciones']) ?></div><?php endif; ?>
                  </div>
                </div>
              </div>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>

  </div>
</div>

<script>
// Datos de asignaciones por beneficiario (precargados desde PHP)
const asignaciones = {};

<?php
// Precargar asignaciones de todos los beneficiarios con asig confirmada
foreach ($beneficiarios_con_asig as $b) {
    $prods = $pdo->prepare("
        SELECT dd.inventario_id,
               COALESCE(dd.producto_nombre, i.nombre, '') AS nombre,
               COALESCE(dd.producto_unidad, i.unidad, 'kg') AS unidad,
               SUM(dd.cantidad_final) AS cantidad
        FROM distribucion_detalles dd
        JOIN distribuciones d ON d.id = dd.distribucion_id AND d.estado = 'confirmada'
        LEFT JOIN inventario i ON i.id = dd.inventario_id
        WHERE dd.beneficiario_id = :bid
        GROUP BY dd.inventario_id, nombre, unidad
        ORDER BY nombre
    ");
    $prods->execute([':bid' => $b['id']]);
    $prods = $prods->fetchAll(PDO::FETCH_ASSOC);
    echo "asignaciones[{$b['id']}] = ".json_encode($prods).";\n";
}
?>

function switchTab(tab, btn) {
  document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
  document.querySelectorAll('.tab-content').forEach(c => c.classList.remove('active'));
  btn.classList.add('active');
  document.getElementById('tab-' + tab).classList.add('active');
}

function cargarPorDistribucion() {
  // Al seleccionar distribución, resetear beneficiario
  document.getElementById('selBen').value = '';
  limpiarProductos();
}

function cargarProductos() {
  const sel = document.getElementById('selBen');
  const ben_id = parseInt(sel.value);
  const opt = sel.options[sel.selectedIndex];

  const infoBox  = document.getElementById('benInfoBox');
  const noAsig   = document.getElementById('noAsigMsg');
  const asigInfo = document.getElementById('asigInfo');
  const infoPlac = document.getElementById('infoPlaceholder');
  const btnGuar  = document.getElementById('btnGuardar');

  if (!ben_id) {
    infoBox.classList.remove('show');
    noAsig.classList.remove('show');
    asigInfo.style.display = 'none';
    infoPlac.style.display = 'block';
    limpiarProductos();
    btnGuar.disabled = true;
    return;
  }

  const prods = asignaciones[ben_id] || [];

  if (prods.length === 0) {
    noAsig.classList.add('show');
    infoBox.classList.remove('show');
    asigInfo.style.display = 'none';
    infoPlac.style.display = 'none';
    limpiarProductos();
    btnGuar.disabled = true;
    return;
  }

  noAsig.classList.remove('show');
  infoBox.classList.add('show');
  asigInfo.style.display = 'block';
  infoPlac.style.display = 'none';

  document.getElementById('binNombre').textContent = opt.text.split('(')[0].trim();
  document.getElementById('binMeta').textContent =
    (opt.dataset.tipo === 'familiar' ? opt.dataset.personas + ' personas' : 'Individual') +
    ' · Prioridad ' + opt.dataset.prio;
  document.getElementById('binDist').textContent = 'Última distribución: ' + opt.dataset.dist;

  // Resumen en columna 2
  let resumen = '';
  prods.forEach(p => {
    resumen += p.nombre + ': ' + parseFloat(p.cantidad).toFixed(2) + ' ' + p.unidad + '\n';
  });
  document.getElementById('asigResumen').textContent = resumen;

  // Renderizar filas de productos
  renderizarProductos(prods);
  btnGuar.disabled = false;
}

function renderizarProductos(prods) {
  const lista = document.getElementById('productosList');
  if (!prods.length) {
    lista.innerHTML = '<div style="color:var(--ink3);font-size:13px;text-align:center;padding:20px 0;">Sin productos asignados.</div>';
    return;
  }

  lista.innerHTML = prods.map((p, idx) => `
    <div class="prod-row" id="prod-row-${idx}">
      <div>
        <input type="hidden" name="productos[${idx}][inventario_id]" value="${p.inventario_id || ''}">
        <input type="hidden" name="productos[${idx}][nombre]" value="${escHtml(p.nombre)}">
        <input type="hidden" name="productos[${idx}][unidad]" value="${escHtml(p.unidad)}">
        <input type="hidden" name="productos[${idx}][cantidad_asignada]" value="${parseFloat(p.cantidad).toFixed(2)}">
        <div class="prod-nombre">${escHtml(p.nombre)}</div>
        <div class="prod-asig">Asignado: ${parseFloat(p.cantidad).toFixed(2)} ${escHtml(p.unidad)}</div>
      </div>
      <div style="font-size:11px;color:var(--ink3);text-align:center;">
        ${parseFloat(p.cantidad).toFixed(2)}<br><span style="font-size:9px;">${escHtml(p.unidad)}</span>
      </div>
      <input
        type="number"
        name="productos[${idx}][cantidad_entregada]"
        class="qty-inp"
        value="${parseFloat(p.cantidad).toFixed(2)}"
        min="0"
        max="${parseFloat(p.cantidad).toFixed(2)}"
        step="0.01"
        data-max="${parseFloat(p.cantidad).toFixed(2)}"
        oninput="validarQty(this)"
      >
      <button type="button" class="btn-del-prod" onclick="eliminarProd(${idx})" title="Quitar producto">✕</button>
    </div>
  `).join('');

  actualizarTotal();
}

function limpiarProductos() {
  document.getElementById('productosList').innerHTML =
    '<div style="color:var(--ink3);font-size:13px;text-align:center;padding:20px 0;">Selecciona un beneficiario para cargar sus productos asignados.</div>';
  document.getElementById('totalProductos').textContent = '';
}

function validarQty(inp) {
  const max = parseFloat(inp.dataset.max) || 0;
  const val = parseFloat(inp.value) || 0;
  inp.classList.toggle('over', val > max + 0.001);
  actualizarTotal();
}

function eliminarProd(idx) {
  const row = document.getElementById('prod-row-' + idx);
  if (row) row.remove();
  actualizarTotal();
}

function actualizarTotal() {
  const inputs = document.querySelectorAll('.qty-inp');
  let total = 0;
  inputs.forEach(i => { total += parseFloat(i.value) || 0; });
  document.getElementById('totalProductos').textContent =
    inputs.length + ' producto(s) · Total: ' + total.toFixed(2) + ' unidades';
}

function validarForm() {
  const ben = document.getElementById('selBen').value;
  if (!ben) { alert('Selecciona un beneficiario.'); return false; }
  const inputs = document.querySelectorAll('.qty-inp');
  if (!inputs.length) { alert('No hay productos cargados.'); return false; }
  let hayOver = false;
  inputs.forEach(i => { if (parseFloat(i.value) > parseFloat(i.dataset.max) + 0.001) hayOver = true; });
  if (hayOver) { alert('Hay cantidades que superan lo asignado. Corrígelas antes de guardar.'); return false; }
  return true;
}

function toggleDetalle(id) {
  const row = document.getElementById('detail-' + id);
  row.classList.toggle('open');
}

function escHtml(str) {
  return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

// URL tab
const urlParams = new URLSearchParams(window.location.search);
if (urlParams.get('tab') === 'historial') {
  document.querySelectorAll('.tab-btn')[1].click();
}
</script>
</body>
</html>
