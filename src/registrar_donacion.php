<?php
require 'auth.php';
require 'db.php';

if ($_SESSION['role_id'] != 2) die("Acceso denegado.");

$mensaje = '';
$error   = '';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    try {
        $pdo->beginTransaction();

        $donante    = trim($_POST['donante']   ?? '');
        $nombre     = trim($_POST['nombre']    ?? '');
        $categoria  = trim($_POST['categoria'] ?? '');
        $cantidad   = floatval($_POST['cantidad'] ?? 0);
        $unidad     = trim($_POST['unidad']    ?? 'kg');
        $caducidad  = trim($_POST['caducidad'] ?? '');
        $stock_min  = floatval($_POST['stock_minimo'] ?? 10);
        $dias_alerta= intval($_POST['dias_alerta_caducidad'] ?? 7);

        // ── 1. Registrar en tabla donaciones (flujo original intacto) ──
        $stmt = $pdo->prepare("INSERT INTO donaciones (folio_seguimiento, donante) VALUES (UUID(), ?)");
        $stmt->execute([$donante]);
        $donacion_id = $pdo->lastInsertId();

        // ── 2. Registrar en donacion_detalles (flujo original intacto) ──
        // Usamos nombre como producto_id = 0 (sin FK a productos)
        // para no depender de la tabla productos que puede estar vacía
        $stmtDet = $pdo->prepare("
            INSERT INTO donacion_detalles (donacion_id, producto_id, cantidad, fecha_caducidad)
            VALUES (?, 0, ?, ?)
        ");
        $stmtDet->execute([$donacion_id, $cantidad, $caducidad]);

        // ── 3. Insertar en inventario automáticamente ──────────────────
        $stmtInv = $pdo->prepare("
            INSERT INTO inventario
                (nombre, categoria, cantidad, unidad, fecha_caducidad,
                 fecha_ingreso, donante, stock_minimo, dias_alerta_caducidad, creado_por)
            VALUES
                (:nombre, :categoria, :cantidad, :unidad, :caducidad,
                 NOW(), :donante, :smin, :dac, :uid)
        ");
        $stmtInv->execute([
            ':nombre'    => $nombre,
            ':categoria' => $categoria,
            ':cantidad'  => $cantidad,
            ':unidad'    => $unidad,
            ':caducidad' => $caducidad,
            ':donante'   => $donante ?: 'Anónimo',
            ':smin'      => $stock_min,
            ':dac'       => $dias_alerta,
            ':uid'       => $_SESSION['user_id'],
        ]);
        $inv_id = $pdo->lastInsertId();

        // ── 4. Log en inventario_log ───────────────────────────────────
        $pdo->prepare("
            INSERT INTO inventario_log (inventario_id, operacion, cantidad_mov, usuario_id, notas)
            VALUES (:iid, 'registro', :qty, :uid, :nota)
        ")->execute([
            ':iid'  => $inv_id,
            ':qty'  => $cantidad,
            ':uid'  => $_SESSION['user_id'],
            ':nota' => "Donación #$donacion_id — $donante",
        ]);

        // ── 5. Verificar alertas de stock y caducidad ──────────────────
        // Stock crítico
        if ($cantidad <= $stock_min) {
            $pdo->prepare("UPDATE inventario SET alerta_activa=1 WHERE id=:id")->execute([':id'=>$inv_id]);
        }
        // Caducidad
        $dias_rest = (int)floor((strtotime($caducidad) - time()) / 86400);
        if ($dias_rest < 0) {
            $pdo->prepare("UPDATE inventario SET alerta_caducidad=2 WHERE id=:id")->execute([':id'=>$inv_id]);
        } elseif ($dias_rest <= $dias_alerta) {
            $pdo->prepare("UPDATE inventario SET alerta_caducidad=1 WHERE id=:id")->execute([':id'=>$inv_id]);
        }

        $pdo->commit();

        // Calcular posición en inventario (informativa)
        $pos = $pdo->prepare("
            SELECT COUNT(*)+1 FROM inventario
            WHERE fecha_caducidad < :cad
               OR (fecha_caducidad = :cad AND fecha_ingreso < (SELECT fecha_ingreso FROM inventario WHERE id=:id))
        ");
        $pos->execute([':cad'=>$caducidad, ':id'=>$inv_id]);
        $posicion = $pos->fetchColumn();

        $alerta_txt = '';
        if ($cantidad <= $stock_min) $alerta_txt .= ' ⚠️ Stock crítico.';
        if ($dias_rest < 0)          $alerta_txt .= ' 🔴 Producto vencido.';
        elseif ($dias_rest <= $dias_alerta) $alerta_txt .= ' 🟡 Caducidad próxima.';

        $mensaje = "✅ Donación registrada y agregada al inventario en posición #$posicion.$alerta_txt";

    } catch (Exception $e) {
        $pdo->rollBack();
        $error = "Error al registrar: " . $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Registrar Donación — Banco de Comida</title>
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
  --purple:#6b4c94;--purple-bg:#f3eeff;
}
*{margin:0;padding:0;box-sizing:border-box;}
body{font-family:'DM Sans',sans-serif;background:var(--bg);color:var(--ink);min-height:100vh;}

.nav{background:var(--ink);color:#fff;padding:0 32px;height:60px;display:flex;align-items:center;justify-content:space-between;border-bottom:3px solid var(--green);}
.nav-brand{font-family:'DM Serif Display',serif;font-size:18px;display:flex;align-items:center;gap:10px;}
.nav-links{display:flex;gap:6px;}
.nav-link{padding:7px 14px;border-radius:8px;color:rgba(255,255,255,.65);font-size:13px;text-decoration:none;transition:all .2s;}
.nav-link:hover,.nav-link.active{background:rgba(255,255,255,.1);color:#fff;}

.page{max-width:680px;margin:40px auto;padding:0 20px;}
.card{background:var(--surface);border:1px solid var(--border);border-radius:20px;overflow:hidden;box-shadow:0 4px 20px rgba(0,0,0,.07);}
.card-header{padding:24px 28px;border-bottom:1px solid var(--border);background:var(--surface2);}
.card-title{font-family:'DM Serif Display',serif;font-size:22px;margin-bottom:4px;}
.card-sub{font-size:12px;color:var(--ink3);font-family:'DM Mono',monospace;}
.card-body{padding:28px;}

.alert{padding:13px 18px;border-radius:10px;font-size:13px;font-weight:500;margin-bottom:20px;}
.alert-success{background:var(--green-bg);border:1px solid rgba(45,122,58,.25);color:var(--green);}
.alert-danger  {background:var(--red-bg);  border:1px solid rgba(192,57,43,.25); color:var(--red);}

.section-sep{font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:2px;color:var(--ink3);margin:22px 0 14px;display:flex;align-items:center;gap:8px;}
.section-sep::after{content:'';flex:1;height:1px;background:var(--border);}

.fg{display:flex;flex-direction:column;gap:5px;margin-bottom:14px;}
.fl{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--ink2);}
.fi,.fs{border:1.5px solid var(--border2);background:var(--surface2);border-radius:10px;padding:10px 13px;font-family:'DM Sans',sans-serif;font-size:14px;color:var(--ink);outline:none;width:100%;transition:border-color .2s;}
.fi:focus,.fs:focus{border-color:var(--green);box-shadow:0 0 0 3px rgba(45,122,58,.1);}
.fh{font-size:11px;color:var(--ink3);font-family:'DM Mono',monospace;}
.form-row{display:grid;grid-template-columns:1fr 1fr;gap:12px;}

.btn-submit{width:100%;padding:14px;background:var(--green);color:#fff;border:none;border-radius:12px;font-family:'DM Serif Display',serif;font-size:17px;cursor:pointer;transition:all .25s;margin-top:6px;}
.btn-submit:hover{background:#236130;transform:translateY(-1px);box-shadow:0 8px 20px rgba(45,122,58,.35);}

.btn-back{display:inline-flex;align-items:center;gap:6px;padding:8px 16px;border-radius:9px;background:var(--surface2);border:1px solid var(--border);color:var(--ink2);font-size:13px;text-decoration:none;transition:all .2s;margin-bottom:20px;}
.btn-back:hover{background:var(--border);color:var(--ink);}

/* INFO CONEXION */
.conexion-info{background:var(--blue-bg);border:1px solid rgba(26,82,118,.2);border-radius:10px;padding:12px 16px;margin-bottom:20px;font-size:12px;color:var(--blue);display:flex;align-items:flex-start;gap:8px;}
</style>
</head>
<body>

<nav class="nav">
  <div class="nav-brand">🌽 Banco de Comida</div>
  <div class="nav-links">
    <a href="alimentos.php"          class="nav-link">Inicio</a>
    <a href="inventario.php"         class="nav-link">Inventario</a>
    <a href="distribucion.php"       class="nav-link">Distribución</a>
    <a href="registrar_donacion.php" class="nav-link active">Donaciones</a>
    <a href="logout.php"             class="nav-link">Salir</a>
  </div>
</nav>

<div class="page">
  <a href="alimentos.php" class="btn-back">← Volver al panel</a>

  <div class="card">
    <div class="card-header">
      <div class="card-title">➕ Registrar donación</div>
      <div class="card-sub">La donación se agrega automáticamente al inventario</div>
    </div>
    <div class="card-body">

      <?php if ($mensaje): ?>
        <div class="alert alert-success"><?= htmlspecialchars($mensaje) ?></div>
      <?php endif; ?>
      <?php if ($error): ?>
        <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
      <?php endif; ?>

      <div class="conexion-info">
        ℹ️ Al guardar, esta donación quedará registrada en el historial de donaciones <strong>y</strong> aparecerá automáticamente en el inventario ordenada por fecha de caducidad.
      </div>

      <form method="POST">

        <div class="section-sep">Información del donante</div>
        <div class="fg">
          <label class="fl">Nombre del donante *</label>
          <input class="fi" type="text" name="donante" placeholder="Persona, empresa u organización" required>
        </div>

        <div class="section-sep">Producto donado</div>
        <div class="fg">
          <label class="fl">Nombre del producto *</label>
          <input class="fi" type="text" name="nombre" placeholder="Ej: Frijoles negros, Leche entera…" required>
        </div>

        <div class="fg">
          <label class="fl">Categoría *</label>
          <select class="fs" name="categoria" required>
            <option value="">— Seleccionar —</option>
            <option value="granos">🌾 Granos y cereales</option>
            <option value="verduras">🥦 Verduras y frutas</option>
            <option value="lacteos">🥛 Lácteos</option>
            <option value="enlatados">🥫 Enlatados</option>
            <option value="carnes">🥩 Carnes y proteínas</option>
            <option value="otros">📦 Otros</option>
          </select>
        </div>

        <div class="form-row">
          <div class="fg">
            <label class="fl">Cantidad *</label>
            <input class="fi" type="number" name="cantidad" min="0.1" step="0.1" placeholder="25" required>
          </div>
          <div class="fg">
            <label class="fl">Unidad *</label>
            <select class="fs" name="unidad">
              <option value="kg">Kilogramos (kg)</option>
              <option value="lt">Litros (lt)</option>
              <option value="pzs">Piezas (pzs)</option>
              <option value="cajas">Cajas</option>
              <option value="bolsas">Bolsas</option>
            </select>
          </div>
        </div>

        <div class="fg">
          <label class="fl">Fecha de caducidad *</label>
          <input class="fi" type="date" name="caducidad" required>
        </div>

        <div class="section-sep">Configuración de alertas</div>
        <div class="form-row">
          <div class="fg">
            <label class="fl">⚠️ Stock mínimo</label>
            <input class="fi" type="number" name="stock_minimo" min="0" step="0.1" value="10">
            <span class="fh">Alerta si la cantidad baja de este valor</span>
          </div>
          <div class="fg">
            <label class="fl">📅 Días alerta caducidad</label>
            <input class="fi" type="number" name="dias_alerta_caducidad" min="1" value="7">
            <span class="fh">Anticipa la alerta N días antes de vencer</span>
          </div>
        </div>

        <button type="submit" class="btn-submit">✅ Guardar donación</button>
      </form>

    </div>
  </div>
</div>

</body>
</html>