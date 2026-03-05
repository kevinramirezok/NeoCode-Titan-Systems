================================================================================
                    NEOCODE SOLUTIONS - SISTEMA PUNTO DE VENTA
================================================================================

Versión: 1.0.0
Desarrollado por: Neocode Solutions
Última actualización: 17 de enero de 2026

================================================================================
                              DESCRIPCIÓN
================================================================================

Sistema completo de Punto de Venta (POS) con las siguientes funcionalidades:

  - Gestión de ventas y notas de venta
  - Control de inventario de productos
  - Administración de clientes
  - Control de caja y salidas
  - Gestión de sucursales
  - Reportes y estadísticas
  - Sistema de usuarios con roles
  - Control de sesiones activas
  - Sistema de licenciamiento

================================================================================
                              INSTALACIÓN
================================================================================

1. Subir todos los archivos a tu servidor web (PHP 7.4+)
2. Configurar la base de datos MySQL en api/config.php
3. Importar las tablas necesarias en MySQL
4. Acceder al sistema desde el navegador

================================================================================
                           ESTRUCTURA DE ARCHIVOS
================================================================================

/api/                 - APIs PHP del backend
  ├── config.php      - Configuración de base de datos
  ├── usuarios.php    - API de usuarios y autenticación
  ├── sesiones.php    - Control de sesiones activas
  ├── clientes.php    - Gestión de clientes
  ├── productos.php   - Inventario de productos
  ├── notas.php       - Notas de venta
  ├── caja.php        - Control de caja
  ├── salidas.php     - Salidas de caja
  ├── reportes.php    - Generación de reportes
  ├── sucursales.php  - Gestión de sucursales
  ├── proveedores.php - Gestión de proveedores
  ├── licencia.php    - Sistema de licencias
  └── configuracion.php - Configuración del sistema

/assets/              - Recursos del frontend
  ├── css/            - Estilos CSS
  ├── js/             - JavaScript (api.js, auth.js, main.js)
  ├── img/            - Imágenes
  └── vendor/         - Librerías externas

/*.html               - Páginas del sistema

================================================================================
                              REQUISITOS
================================================================================

Servidor:
  - PHP 7.4 o superior
  - MySQL 5.7 o superior
  - Extensión PDO habilitada
  - Módulo de correo (para reportes por email)

Cliente:
  - Navegador moderno (Chrome, Firefox, Edge, Safari)
  - JavaScript habilitado

================================================================================
                              SOPORTE
================================================================================

Para soporte técnico contactar a:
  Email: soporte@neocode.com.mx
  Web: https://neocode.com.mx

================================================================================
                         © 2026 Neocode Solutions
                        Todos los derechos reservados
================================================================================
