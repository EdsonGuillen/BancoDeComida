CREATE TABLE roles (id INT PRIMARY KEY, nombre VARCHAR(50));
INSERT INTO roles VALUES (1, 'Administrador'), (2, 'Coordi Alimentos'), (3, 'Coordi Rutas');

CREATE TABLE users (
    id INT PRIMARY KEY AUTO_INCREMENT,
    username VARCHAR(50) UNIQUE,
    password_hash VARCHAR(255),
    role_id INT,
    FOREIGN KEY (role_id) REFERENCES roles(id)
);

-- El usuario es 'admin' y la contraseña es 'password' (ya cifrada)
INSERT INTO users (username, password_hash, role_id) VALUES ('admin', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 1);

-- ============================================================
--  Tabla de inventario con ordenamiento automático
-- ============================================================

CREATE TABLE IF NOT EXISTS inventario (
    id               INT PRIMARY KEY AUTO_INCREMENT,
    nombre           VARCHAR(100) NOT NULL,
    categoria        VARCHAR(50)  NOT NULL,
    cantidad         DECIMAL(10,2) NOT NULL,
    unidad           VARCHAR(20)  NOT NULL DEFAULT 'kg',
    fecha_caducidad  DATE         NOT NULL,
    fecha_ingreso    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    donante          VARCHAR(100) NOT NULL DEFAULT 'Anónimo',
    creado_por       INT,
    FOREIGN KEY (creado_por) REFERENCES users(id)
);

CREATE INDEX IF NOT EXISTS idx_inventario_orden
    ON inventario (fecha_caducidad ASC, fecha_ingreso ASC);

CREATE TABLE IF NOT EXISTS inventario_log (
    id              INT PRIMARY KEY AUTO_INCREMENT,
    inventario_id   INT,
    operacion       ENUM('registro','distribucion','eliminacion') NOT NULL,
    cantidad_mov    DECIMAL(10,2),
    cantidad_ant    DECIMAL(10,2),
    cantidad_nueva  DECIMAL(10,2),
    usuario_id      INT,
    fecha           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    notas           VARCHAR(255),
    FOREIGN KEY (usuario_id) REFERENCES users(id)
);