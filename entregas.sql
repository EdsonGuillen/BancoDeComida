-- ============================================================
--  BANCO DE COMIDA — Registro de Entregas
--  Ejecutar: docker exec -i sistema-login-db-1 mysql -u root -proot app_db < entregas.sql
-- ============================================================

-- 1. TABLA PRINCIPAL DE ENTREGAS
CREATE TABLE IF NOT EXISTS entregas (
    id                  INT PRIMARY KEY AUTO_INCREMENT,
    distribucion_id     INT NULL COMMENT 'FK a distribuciones (si viene de una dist confirmada)',
    beneficiario_id     INT NOT NULL,
    responsable_id      INT NOT NULL COMMENT 'Usuario que registra la entrega',
    fecha_entrega       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    estado              ENUM('completada','parcial','no_entregada') NOT NULL DEFAULT 'completada',
    observaciones       VARCHAR(300),
    creado_en           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (distribucion_id)  REFERENCES distribuciones(id) ON DELETE SET NULL,
    FOREIGN KEY (beneficiario_id)  REFERENCES beneficiarios(id),
    FOREIGN KEY (responsable_id)   REFERENCES users(id)
);

-- 2. DETALLE DE PRODUCTOS ENTREGADOS
CREATE TABLE IF NOT EXISTS entrega_detalles (
    id              INT PRIMARY KEY AUTO_INCREMENT,
    entrega_id      INT NOT NULL,
    inventario_id   INT NULL,
    producto_nombre VARCHAR(100) NOT NULL,
    producto_unidad VARCHAR(20)  NOT NULL DEFAULT 'kg',
    cantidad_asignada  DECIMAL(10,2) NOT NULL DEFAULT 0,
    cantidad_entregada DECIMAL(10,2) NOT NULL,
    FOREIGN KEY (entrega_id)    REFERENCES entregas(id) ON DELETE CASCADE,
    FOREIGN KEY (inventario_id) REFERENCES inventario(id) ON DELETE SET NULL
);

-- Índices para filtros del historial
CREATE INDEX IF NOT EXISTS idx_entregas_fecha        ON entregas (fecha_entrega DESC);
CREATE INDEX IF NOT EXISTS idx_entregas_beneficiario ON entregas (beneficiario_id);
CREATE INDEX IF NOT EXISTS idx_entrega_det_prod      ON entrega_detalles (producto_nombre);
