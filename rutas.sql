-- ============================================================
--  BANCO DE COMIDA — Módulo de Rutas Optimizadas
--  Ejecutar: docker exec -i sistema-login-db-1 mysql -u root -proot app_db < rutas.sql
-- ============================================================

-- 1. PUNTOS DE PARADA (lugares fijos + se pueden importar beneficiarios)
CREATE TABLE IF NOT EXISTS puntos_ruta (
    id          INT PRIMARY KEY AUTO_INCREMENT,
    nombre      VARCHAR(100) NOT NULL,
    direccion   VARCHAR(200) NOT NULL,
    tipo        ENUM('bodega','beneficiario','donante','punto_entrega') NOT NULL DEFAULT 'punto_entrega',
    es_origen   TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = punto de partida/bodega',
    activo      TINYINT(1) NOT NULL DEFAULT 1,
    orden_manual INT NOT NULL DEFAULT 0 COMMENT 'Orden sugerido manualmente',
    notas       VARCHAR(255),
    creado_en   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- 2. RUTAS GENERADAS
CREATE TABLE IF NOT EXISTS rutas (
    id              INT PRIMARY KEY AUTO_INCREMENT,
    nombre          VARCHAR(100) NOT NULL,
    tipo            ENUM('optimizada','alternativa','manual') NOT NULL DEFAULT 'optimizada',
    estado          ENUM('propuesta','activa','completada','cancelada') NOT NULL DEFAULT 'propuesta',
    coordinador_id  INT NOT NULL,
    fecha_generada  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    fecha_ejecucion DATE,
    distancia_total_km DECIMAL(8,2) COMMENT 'Estimado en km',
    tiempo_estimado_min INT COMMENT 'Estimado en minutos',
    notas           VARCHAR(300),
    FOREIGN KEY (coordinador_id) REFERENCES users(id)
);

-- 3. PARADAS DE CADA RUTA (en orden)
CREATE TABLE IF NOT EXISTS ruta_paradas (
    id          INT PRIMARY KEY AUTO_INCREMENT,
    ruta_id     INT NOT NULL,
    punto_id    INT NOT NULL,
    orden       INT NOT NULL COMMENT 'Posicion en la ruta (1, 2, 3...)',
    distancia_desde_anterior_km DECIMAL(6,2),
    tiempo_desde_anterior_min   INT,
    FOREIGN KEY (ruta_id)  REFERENCES rutas(id) ON DELETE CASCADE,
    FOREIGN KEY (punto_id) REFERENCES puntos_ruta(id)
);

-- 4. DATOS DE EJEMPLO
-- Bodega central (origen)
INSERT INTO puntos_ruta (nombre, direccion, tipo, es_origen, orden_manual, notas) VALUES
    ('Bodega Central Banco de Comida', 'Av. Insurgentes 100, Centro', 'bodega', 1, 0, 'Punto de partida y llegada de todas las rutas');

-- Puntos de entrega fijos
INSERT INTO puntos_ruta (nombre, direccion, tipo, es_origen, orden_manual, notas) VALUES
    ('DIF Municipal',         'Calle Reforma 45, Centro',          'punto_entrega', 0, 1, 'Entrega martes y jueves'),
    ('Parroquia San José',    'Blvd. Norte 120, Col. San José',    'punto_entrega', 0, 2, 'Entrega lunes'),
    ('Casa del Adulto Mayor', 'Privada Las Flores 8, Col. Jardín', 'punto_entrega', 0, 3, 'Adultos mayores, acceso restringido'),
    ('Centro Comunitario Sur','Av. Sur 200, Col. Obrera',          'punto_entrega', 0, 4, 'Entrega miércoles'),
    ('Escuela Primaria Benito Juárez','Calle Juárez 33, Col. Centro','punto_entrega', 0, 5, 'Solo días hábiles');

-- Puntos tipo beneficiario (tomados de la tabla beneficiarios si existe)
INSERT INTO puntos_ruta (nombre, direccion, tipo, es_origen, orden_manual, notas) VALUES
    ('Familia González',   'Col. Centro 22',          'beneficiario', 0, 6, '7 personas, prioridad crítica'),
    ('Familia Rodríguez',  'Calle Hidalgo 12',        'beneficiario', 0, 7, '5 personas'),
    ('Familia Martínez',   'Av. Morelos 45',          'beneficiario', 0, 8, '3 personas'),
    ('Familia Herrera',    'Calle Sur 17',            'beneficiario', 0, 9, 'Vegetarianos'),
    ('Sra. Ana López',     'Privada Las Flores 8',    'beneficiario', 0, 10, 'Adulta mayor'),
    ('Familia Castro',     'Av. Juárez 33',           'beneficiario', 0, 11, '6 personas'),
    ('Sr. Pedro Sánchez',  'Blvd. Norte 5',           'beneficiario', 0, 12, 'Individual'),
    ('Sra. Carmen Ruiz',   'Col. Nueva 9',            'beneficiario', 0, 13, 'Individual');
