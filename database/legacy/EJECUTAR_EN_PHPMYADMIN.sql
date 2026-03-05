-- ============================================
-- PASO 1: EJECUTAR EN phpMyAdmin
-- Script de creación de tabla para múltiples equipos
-- ============================================

-- Crear tabla para equipos
CREATE TABLE IF NOT EXISTS servicio_equipos (
    id_equipo INT AUTO_INCREMENT PRIMARY KEY,
    id_servicio INT NOT NULL,
    tipo_equipo VARCHAR(50) NOT NULL,
    marca VARCHAR(100),
    modelo VARCHAR(100),
    color VARCHAR(50),
    serie VARCHAR(100),
    estado_equipo VARCHAR(50) DEFAULT 'Apagado',
    descripcion_falla TEXT NOT NULL,
    accesorios TEXT,
    diagnostico TEXT,
    costo_reparacion DECIMAL(10,2) DEFAULT 0,
    costo_refacciones DECIMAL(10,2) DEFAULT 0,
    estatus VARCHAR(50) DEFAULT 'Pendiente',
    prioridad INT DEFAULT 1,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_servicio (id_servicio),
    INDEX idx_estatus (estatus)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Verificar que se creó
SELECT 'Tabla servicio_equipos creada correctamente' as resultado;
SELECT COUNT(*) as total_equipos FROM servicio_equipos;

-- ============================================
-- TABLAS PARA CLIENTES FRECUENTES
-- ============================================

-- Tabla para seguimiento de clientes VIP
CREATE TABLE IF NOT EXISTS seguimiento_clientes (
    id_seguimiento INT AUTO_INCREMENT PRIMARY KEY,
    id_cliente INT NOT NULL,
    fecha_seguimiento DATETIME DEFAULT CURRENT_TIMESTAMP,
    tipo_seguimiento ENUM('WhatsApp', 'Llamada', 'Email', 'Visita') DEFAULT 'WhatsApp',
    notas TEXT,
    realizado_por VARCHAR(100),
    INDEX idx_cliente (id_cliente),
    INDEX idx_fecha (fecha_seguimiento)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tabla para notificaciones semanales
CREATE TABLE IF NOT EXISTS notificaciones_clientes (
    id_notificacion INT AUTO_INCREMENT PRIMARY KEY,
    tipo ENUM('clientes_inactivos', 'clientes_vip', 'clientes_nuevos') NOT NULL,
    fecha_generacion DATETIME DEFAULT CURRENT_TIMESTAMP,
    fecha_vista DATETIME NULL,
    datos JSON,
    visto TINYINT(1) DEFAULT 0,
    INDEX idx_visto (visto),
    INDEX idx_fecha (fecha_generacion)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SELECT 'Tablas de clientes frecuentes creadas correctamente' as resultado;

-- ============================================
-- COLUMNAS PARA PROVEEDOR EXTERNO EN NOTA_SERVICIO
-- Ejecutar UNA SOLA VEZ en phpMyAdmin
-- ============================================

ALTER TABLE nota_servicio 
    ADD COLUMN IF NOT EXISTS proveedor_externo VARCHAR(100) NULL DEFAULT NULL COMMENT 'SR DIGITAL, Jesus Imp, Plaza',
    ADD COLUMN IF NOT EXISTS estatus_externo VARCHAR(50) NULL DEFAULT NULL COMMENT 'por_enviar, con_proveedor, NULL=en negocio';

SELECT 'Columnas proveedor_externo y estatus_externo agregadas correctamente' as resultado;
