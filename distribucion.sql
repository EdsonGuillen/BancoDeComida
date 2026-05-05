-- ============================================================
--  BANCO DE COMIDA — Módulo de Distribución
--  Agregar al final de db/init.sql
--  o ejecutar: docker exec -i sistema-login-db-1 mysql -u root -proot app_db < distribucion.sql
-- ============================================================

-- 1. NIVELES DE PRIORIDAD
CREATE TABLE IF NOT EXISTS prioridades (
    id          INT PRIMARY KEY AUTO_INCREMENT,
    nombre      VARCHAR(50)  NOT NULL,
    descripcion VARCHAR(200),
    nivel       INT NOT NULL COMMENT '1=más alta prioridad'
);
INSERT INTO prioridades (nombre, descripcion, nivel) VALUES
    ('Crítica',  'Familia en situación de calle o emergencia alimentaria', 1),
    ('Alta',     'Familia con adultos mayores o niños menores de 5 años',  2),
    ('Media',    'Familia en vulnerabilidad económica comprobada',          3),
    ('Estándar', 'Beneficiario registrado sin factores agravantes',        4);

-- 2. RESTRICCIONES DIETÉTICAS
CREATE TABLE IF NOT EXISTS restricciones_dieteticas (
    id     INT PRIMARY KEY AUTO_INCREMENT,
    nombre VARCHAR(80) NOT NULL COMMENT 'Ej: diabetes, celiaquía, alergia lactosa'
);
INSERT INTO restricciones_dieteticas (nombre) VALUES
    ('Diabetes'),
    ('Celiaquía (sin gluten)'),
    ('Intolerancia a la lactosa'),
    ('Alergia a mariscos'),
    ('Vegetariano'),
    ('Vegano'),
    ('Hipertensión (bajo sodio)');

-- 3. CATEGORÍAS QUE EXCLUYE CADA RESTRICCIÓN
CREATE TABLE IF NOT EXISTS restriccion_categorias (
    restriccion_id INT NOT NULL,
    categoria      VARCHAR(50) NOT NULL COMMENT 'Coincide con inventario.categoria',
    FOREIGN KEY (restriccion_id) REFERENCES restricciones_dieteticas(id)
);
INSERT INTO restriccion_categorias (restriccion_id, categoria) VALUES
    (1, 'otros'),       -- diabetes: evitar azúcares/harinas procesadas
    (2, 'granos'),      -- celiaquía: evitar granos con gluten
    (3, 'lacteos'),     -- intolerancia lactosa
    (4, 'carnes'),      -- alergia mariscos (agrupado en carnes)
    (5, 'carnes'),      -- vegetariano
    (6, 'carnes'),      -- vegano
    (6, 'lacteos'),     -- vegano también evita lácteos
    (7, 'enlatados');   -- hipertensión: enlatados suelen tener alto sodio

-- 4. BENEFICIARIOS
CREATE TABLE IF NOT EXISTS beneficiarios (
    id              INT PRIMARY KEY AUTO_INCREMENT,
    nombre          VARCHAR(100) NOT NULL,
    tipo            ENUM('familiar','individual') NOT NULL DEFAULT 'familiar',
    num_personas    INT NOT NULL DEFAULT 1 COMMENT 'Integrantes del núcleo familiar',
    prioridad_id    INT NOT NULL DEFAULT 4,
    telefono        VARCHAR(20),
    direccion       VARCHAR(200),
    activo          TINYINT(1) NOT NULL DEFAULT 1,
    fecha_registro  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    notas           VARCHAR(300),
    FOREIGN KEY (prioridad_id) REFERENCES prioridades(id)
);

-- 5. RESTRICCIONES POR BENEFICIARIO (relación N:M)
CREATE TABLE IF NOT EXISTS beneficiario_restricciones (
    beneficiario_id INT NOT NULL,
    restriccion_id  INT NOT NULL,
    PRIMARY KEY (beneficiario_id, restriccion_id),
    FOREIGN KEY (beneficiario_id) REFERENCES beneficiarios(id) ON DELETE CASCADE,
    FOREIGN KEY (restriccion_id)  REFERENCES restricciones_dieteticas(id)
);

-- 6. DISTRIBUCIONES (cabecera)
CREATE TABLE IF NOT EXISTS distribuciones (
    id              INT PRIMARY KEY AUTO_INCREMENT,
    fecha           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    coordinador_id  INT NOT NULL,
    estado          ENUM('propuesta','confirmada','cancelada') NOT NULL DEFAULT 'propuesta',
    notas           VARCHAR(300),
    FOREIGN KEY (coordinador_id) REFERENCES users(id)
);

-- 7. DETALLE DE DISTRIBUCIÓN (qué producto a qué beneficiario)
CREATE TABLE IF NOT EXISTS distribucion_detalles (
    id                  INT PRIMARY KEY AUTO_INCREMENT,
    distribucion_id     INT NOT NULL,
    beneficiario_id     INT NOT NULL,
    inventario_id       INT NOT NULL,
    cantidad_sugerida   DECIMAL(10,2) NOT NULL,
    cantidad_final      DECIMAL(10,2) NOT NULL,
    ajustado_manual     TINYINT(1) NOT NULL DEFAULT 0,
    FOREIGN KEY (distribucion_id) REFERENCES distribuciones(id) ON DELETE CASCADE,
    FOREIGN KEY (beneficiario_id) REFERENCES beneficiarios(id),
    FOREIGN KEY (inventario_id)   REFERENCES inventario(id)
);

-- 8. DATOS DE EJEMPLO
INSERT INTO beneficiarios (nombre, tipo, num_personas, prioridad_id, telefono, direccion, notas) VALUES
    ('Familia Rodríguez',  'familiar',    5, 1, '461-100-0001', 'Calle Hidalgo 12',     'Adulto mayor con diabetes'),
    ('Familia Martínez',   'familiar',    3, 2, '461-100-0002', 'Av. Morelos 45',       'Niño menor de 5 años'),
    ('Sra. Ana López',     'individual',  1, 2, '461-100-0003', 'Privada Las Flores 8', 'Adulta mayor sola'),
    ('Familia González',   'familiar',    7, 1, '461-100-0004', 'Col. Centro 22',       'Sin ingresos fijos'),
    ('Sr. Pedro Sánchez',  'individual',  1, 3, '461-100-0005', 'Blvd. Norte 5',        ''),
    ('Familia Herrera',    'familiar',    4, 3, '461-100-0006', 'Calle Sur 17',         'Vegetarianos'),
    ('Familia Castro',     'familiar',    6, 2, '461-100-0007', 'Av. Juárez 33',        'Intolerancia a lactosa'),
    ('Sra. Carmen Ruiz',   'individual',  1, 4, '461-100-0008', 'Col. Nueva 9',         '');

-- Restricciones de ejemplo
INSERT INTO beneficiario_restricciones (beneficiario_id, restriccion_id) VALUES
    (1, 1),  -- Familia Rodríguez: diabetes
    (6, 5),  -- Familia Herrera: vegetariana
    (7, 3);  -- Familia Castro: intolerancia lactosa
