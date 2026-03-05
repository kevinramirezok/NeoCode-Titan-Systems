# NeoCode POS v2.0 Enterprise

**NeoCode Innovations** · Sistema de Gestión Empresarial para Retail y Taller Técnico

Un motor transaccional de integridad financiera real — no un CRUD sobre una base de datos relacional. NeoCode POS resuelve tres problemas que los sistemas de punto de venta genéricos no pueden garantizar: **consistencia de datos bajo concurrencia**, **trazabilidad completa del flujo de caja** y **ciclo de vida íntegro de órdenes de servicio técnico** con historial de estados auditado. Cada peso que entra o sale del sistema queda registrado en un ledger de sólo adición; ninguna operación financiera puede desaparecer del registro.

---

## Propuesta de Valor Técnico

| Atributo | POS genérico | NeoCode POS v2.0 |
|---|---|---|
| Consistencia financiera | Actualizaciones independientes por campo | Transacciones atómicas con `SELECT FOR UPDATE` |
| Rastro de auditoría | Log de texto plano opcional | Ledger append-only + tabla `audit_logs` por cada operación |
| Seguridad de sesión | Token en `localStorage` (XSS-expuesto) | Cookie `HttpOnly` + `SameSite=Lax`, sesión única por usuario |
| Ciclo de taller | Campos de estado sin validación | Máquina de estados con 8 transiciones y historial completo |
| BI operacional | Reportes estáticos con fechas fijas | Dashboard dinámico con 6 widgets Chart.js y filtro por sucursal |
| Instalación | Configuración manual de SQL | `setup_db.php` + `.env` — una sola ejecución en entorno nuevo |

---

## Pilares de Ingeniería

### 1. Seguridad por Diseño

La autenticación opera en dos capas independientes:

**Primera capa — Transporte del token:**
El token de sesión viaja exclusivamente como cookie `HttpOnly; SameSite=Lax`, lo que lo hace inaccesible a cualquier script de página. El middleware acepta también `Authorization: Bearer` como fallback para clientes de API no-browser (CLI, integraciones externas), pero la vía primaria es siempre la cookie. El JavaScript de frontend nunca tiene acceso al valor del token.

**Segunda capa — Gestión del token en DB:**
Cada token es un string de 64 caracteres hexadecimales generado con `bin2hex(random_bytes(32))` — entropía de 256 bits, imposible de predecir por fuerza bruta. El token se almacena en `active_sessions` junto a IP de origen, User-Agent y timestamp de última actividad. La sesión expira por inactividad (8 horas configurables vía `SESSION_TTL_MINUTES`). El CEO puede invalidar cualquier sesión activa de forma inmediata desde la UI — capacidad que JWT stateless no puede proveer sin blacklist.

**Protección contra fuerza bruta:**
La tabla `rate_limits` implementa control por IP y contexto. El endpoint de login tolera 5 intentos fallidos por minuto antes de devolver `429 Too Many Requests`. Los umbrales son configurables por contexto (`login`, `api`, `usuarios`, `licencia`).

**RBAC explícito:**
Cada endpoint invoca `requireAuth(PDO)` y opcionalmente `requireRole(array, PDO)` o `requireCEO(array)` antes de ejecutar cualquier lógica de negocio. Los roles `CEO`, `Gerente` y `Empleado` tienen conjuntos de operaciones disjuntos. El usuario CEO no puede ser eliminado por ninguna operación del sistema — la guarda está implementada a nivel de endpoint, no de UI.

---

### 2. Motor Financiero Transaccional

El núcleo de caja usa **transacciones atómicas** para garantizar que ninguna operación deje el sistema en estado inconsistente:

```
BEGIN TRANSACTION
  SELECT * FROM cash_shifts WHERE id = ? FOR UPDATE   ← bloqueo pesimista
  INSERT INTO cash_transactions (...)                  ← ledger append-only
  UPDATE sales SET status = 'paid' WHERE id = ?
  UPDATE products SET stock = stock - ? WHERE id = ?  ← descuento de inventario
COMMIT
```

El ledger `cash_transactions` es de **sólo adición**. Ninguna fila se actualiza ni elimina una vez registrada. Una corrección se expresa como una entrada nueva con signo opuesto (ajuste), no como una modificación de la entrada original. Esto garantiza que el saldo de caja sea siempre la suma algebraica de todas las transacciones del turno — verificable de forma independiente con una sola query.

**Gestión de Turnos (Cash Shifts):**
La tabla `cash_shifts` modela los cortes de caja. Un turno abierto tiene `status = 'open'`; el cierre registra el efectivo físico contado, calcula la diferencia contra el efectivo esperado del sistema y sella el turno con `status = 'closed'`. No puede haber dos turnos abiertos simultáneamente para la misma sucursal.

**Split Payment:**
Una venta puede liquidarse con múltiples métodos de pago en una sola transacción (Efectivo + Transferencia + Tarjeta). La tabla `payments` registra cada parcialidad vinculada al `sale_id`. El balance se valida server-side antes del commit; el frontend no puede enviar un pago cuya suma de parcialidades no iguale el total de la nota.

---

### 3. Máquina de Estados del Taller

Las órdenes de servicio (`service_orders`) atraviesan 8 estados con transiciones validadas server-side:

```
Recibido → Diagnóstico → Presupuestado → Aprobado → En Reparación → Listo → Entregado
                                       ↘ Rechazado (terminal)
                                                                           ↘ Garantía
```

Cada transición inserta una entrada en `service_order_history` con el actor (usuario), timestamp, estado anterior, estado nuevo y nota opcional. Ningún estado puede saltarse ni revertirse sin pasar por la transición correspondiente. Esto asegura que el historial refleje el ciclo de vida real del equipo, no el estado final.

Los repuestos usados en cada orden se registran en `service_order_parts`, vinculados al `products.id`. El descuento de stock ocurre en la misma transacción que el registro del repuesto — no como operación asíncrona posterior.

---

### 4. Business Intelligence Operacional

El endpoint `/api/dashboard.php` entrega los 6 widgets en una sola request:

| Widget | Fuente de Datos |
|---|---|
| **Ingresos brutos** | `SUM(sales.total)` del mes, con variación % vs. mes anterior |
| **Margen neto (Profit)** | `ingresos - costo_mercadería - salidas_caja` del mes |
| **Equipos en taller** | `COUNT(service_orders)` con estados activos (no terminales) |
| **Tendencia de profit** | `GROUP BY mes` — últimos 6 meses, formato `{labels, values}` para Chart.js |
| **Funnel de taller** | `GROUP BY status COUNT(*)` — distribución de estados actuales |
| **Alertas de stock** | `WHERE stock <= stock_min` — productos bajo umbral crítico |

El frontend (`dashboard.js`) recibe los datos pre-procesados y sólo ejecuta `new Chart(canvas, config)` — ningún cálculo ocurre en el browser. Si el endpoint principal falla, el módulo ejecuta un fallback paralelo con `Promise.allSettled` llamando a las APIs individuales.

El filtro CEO permite segmentar todos los widgets por sucursal enviando `?sucursal_id=N` al endpoint. Los usuarios sin rol CEO reciben automáticamente los datos de su sucursal asignada.

---

### 5. Sistema de Impresión sin Dependencias

Los comprobantes se generan mediante templates PHP/HTML puro (`templates/ticket_80mm.php`, `templates/work_order_a4.php`) sin librerías de PDF pesadas como DomPDF o TCPDF. El browser abre el template en una ventana nueva y ejecuta `window.print()` — el CSS de impresión controla los márgenes, tipografía y formato de página. Los códigos QR se generan client-side con una librería JavaScript liviana, sin procesamiento server-side.

---

## Stack Tecnológico

| Capa | Tecnología | Notas |
|---|---|---|
| **Runtime backend** | PHP 8.1+ (Vanilla) | Sin frameworks. Máxima portabilidad en hosting compartido. Validado en PHP 8.5.3 |
| **Base de datos** | MySQL 5.7+ / MariaDB 10.x+ | 28 tablas normalizadas, InnoDB, `utf8mb4_unicode_ci` |
| **Acceso a datos** | PDO con prepared statements | Sin ORM. Queries explícitas con `SELECT FOR UPDATE` donde se requiere |
| **Autenticación** | Cookie `HttpOnly` + token en DB | `bin2hex(random_bytes(32))` — 256 bits de entropía |
| **Frontend** | Vanilla JS ES6+ | Módulos IIFE — sin contaminación del scope global |
| **UI Framework** | Bootstrap 5.3 | CDN. Sin build step |
| **Gráficas** | Chart.js 4.4 | Datos pre-procesados en backend, inyectados como `{labels, datasets}` |
| **Deploy** | Apache / Nginx + PHP-FPM | `.htaccess` incluido para Apache |
| **Automatización** | PHP CLI cron | Notificaciones de clientes y reportes diarios automáticos |

### Modelo de Datos — 28 Tablas

```
Infraestructura
  branches · users · active_sessions · licenses · settings · audit_logs · rate_limits

Finanzas
  cash_shifts · cash_transactions · cash_outs · cash_adjustments · cash_cuts
  sales · sale_items · payments

Taller
  service_orders · service_order_history · service_order_parts · service_order_labor · service_payments

Inventario / Catálogos
  products · categories · stock_movements · suppliers

Clientes
  customers · customer_follow_ups · customer_notifications

Reportes
  saved_reports
```

---

## Módulos Core

### Caja y Ventas

El flujo completo es: **Nota de Venta → Turno Abierto → Cobro → Ledger → Cierre de Turno**. La nota de venta puede quedar en estado `Pendiente` (crédito) y cobrarse en una sesión posterior. El cobro soporta split payment con N métodos. El cierre de turno registra el efectivo físico contado (arqueo) y persiste la diferencia como dato auditado — no como ajuste automático.

Operaciones exclusivas CEO: ajuste de saldo, reversión de pagos, eliminación de canceladas, cortes forzados.

### Taller de Servicio Técnico

Ciclo completo de reparación desde la recepción hasta la entrega. Cada equipo dentro de una orden es una entidad independiente (`service_order_parts`), lo que permite órdenes multi-equipo con estados distintos por aparato. El módulo registra: diagnóstico, presupuesto aprobado/rechazado, repuestos consumidos (con descuento de stock), mano de obra, y observaciones por transición de estado. El cobro de servicios usa el mismo motor de split payment que las ventas.

### Inventario

CRUD de productos con control de existencias, costos de compra y precio de venta. Cada movimiento de stock (venta, servicio, ajuste manual) genera una entrada en `stock_movements` con origen, cantidad y actor. Las alertas de stock bajo del dashboard se calculan contra el campo `stock_min` definido por producto.

### Multi-Sucursal

Cada entidad del sistema (usuario, venta, servicio, caja) está vinculada a un `branch_id`. Los reportes consolidados agregan datos de todas las sucursales. El rol CEO puede cambiar el contexto de sucursal activa desde la UI y todos los widgets del dashboard se recargan con el filtro aplicado.

---

## Instalación

### Requisitos

- PHP 8.1+ con extensiones `pdo`, `pdo_mysql`, `openssl` (validado en PHP 8.5.3)
- MySQL 8.0+ o MariaDB 10.6+
- Apache con `mod_rewrite` o Nginx con configuración equivalente

### 1. Configurar variables de entorno

Crear `.env` en la raíz del proyecto:

```env
# Base de datos
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=neocode_pos
DB_USER=neocode_user
DB_PASS=ContrasenaSegura

# Seguridad
SETUP_TOKEN=token-secreto-para-setup
SESSION_TTL_MINUTES=480
APP_ENV=production

# Email (reportes automáticos)
SMTP_HOST=smtp.tuservidor.com
SMTP_PORT=587
SMTP_USER=reportes@tuempresa.com
SMTP_PASS=ContrasenaSmtp
SMTP_FROM=noreply@tuempresa.com
```

> ⚠️ **Nunca versionar `.env`**. Agregarlo a `.gitignore` antes del primer commit.

### 2. Crear base de datos e importar esquema

```sql
CREATE DATABASE neocode_pos CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'neocode_user'@'localhost' IDENTIFIED BY 'ContrasenaSegura';
GRANT ALL PRIVILEGES ON neocode_pos.* TO 'neocode_user'@'localhost';
FLUSH PRIVILEGES;
```

### 3. Ejecutar setup automático

```bash
# CLI (recomendado en VPS):
php api/setup_db.php

# HTTP (protegido por SETUP_TOKEN):
curl "https://tudominio.com/api/setup_db.php?token=token-secreto-para-setup"
```

`setup_db.php` lee las credenciales del `.env`, crea la base de datos si no existe, y ejecuta `database/schema.sql` completo — las 28 tablas con índices, foreign keys y datos semilla de configuración. Es idempotente: puede ejecutarse en una instalación existente sin pérdida de datos.

### 4. Crear usuario CEO

```bash
php -r "echo password_hash('TuPasswordSeguro', PASSWORD_DEFAULT);"
```

```sql
INSERT INTO users (name, username, password_hash, email, role, branch_id, status)
VALUES ('Admin CEO', 'admin', '<hash_del_paso_anterior>', 'admin@tuempresa.com', 'CEO', 1, 'active');
```

### 5. Permisos de archivo

```bash
chmod 644 api/*.php
chmod 600 .env
chmod 600 api/config.php
```

### 6. Activar licencia

Ingresar con el usuario CEO desde `pages-login.html` → `configuracion.html` → ingresar la clave de activación del plan contratado.

---

## Desarrollo Local

```bash
# Servidor PHP integrado desde la raíz del proyecto
php -S localhost:8080

# La API queda disponible en:
# http://localhost:8080/api/{modulo}.php
```

No hay build step, bundler, ni proceso de compilación. El desarrollo es directo sobre archivos estáticos.

### Endpoints de referencia

```bash
# Login
curl -c cookies.txt -X POST "http://localhost:8080/api/users.php?action=login" \
     -H "Content-Type: application/json" \
     -d '{"username":"admin","password":"TuPasswordSeguro"}'

# Dashboard completo (con cookie de sesión)
curl -b cookies.txt "http://localhost:8080/api/dashboard.php"

# Dashboard filtrado por sucursal (CEO)
curl -b cookies.txt "http://localhost:8080/api/dashboard.php?sucursal_id=2"
```

### Diagnóstico

```sql
-- Sesiones activas
SELECT u.username, s.ip_address, s.last_activity_at
FROM active_sessions s JOIN users u ON u.id = s.user_id
WHERE s.is_active = 1 ORDER BY s.last_activity_at DESC;

-- Últimas 50 entradas de auditoría
SELECT action, username, ip_address, created_at
FROM audit_logs ORDER BY created_at DESC LIMIT 50;

-- Estado del ledger de caja (turno actual)
SELECT type, amount, payment_method, created_at
FROM cash_transactions WHERE shift_id = ? ORDER BY created_at;

-- Productos bajo stock mínimo
SELECT name, stock, stock_min FROM products
WHERE stock <= stock_min AND status = 'active' ORDER BY stock ASC;
```

---

## Seguridad — Resumen de Controles

| Control | Implementación |
|---|---|
| **Autenticación** | Cookie `HttpOnly; SameSite=Lax` + validación en DB por request |
| **Autorización** | `requireRole()` / `requireCEO()` explícito en cada endpoint |
| **Entropía del token** | `bin2hex(random_bytes(32))` — 64 hex chars, 256 bits |
| **Contraseñas** | `password_hash()` bcrypt, `PASSWORD_DEFAULT` |
| **Rate limiting** | Por IP + contexto en tabla `rate_limits` |
| **XSS** | Token inaccesible desde JS; `escapeHtml()` en templates PHP |
| **SQL Injection** | PDO prepared statements en 100% de queries |
| **Headers HTTP** | `X-Content-Type-Options`, `X-Frame-Options: DENY`, `X-XSS-Protection` |
| **CORS** | Whitelist explícita: dominio de producción + localhost + IPs privadas |
| **Protección directa** | `config.php` y `middleware.php` devuelven 403 si se acceden directamente |
| **Sesión única** | Un token activo por usuario; nuevo login invalida sesión anterior |
| **Inactividad** | TTL configurable (`SESSION_TTL_MINUTES`, default 480 min) |

---

## Estado del Proyecto

| Campo | Valor |
|---|---|
| **Versión** | 2.0.0 |
| **Empresa** | NeoCode Innovations |
| **Última actualización** | Febrero 2026 |
| **Entorno producción** | https://neocode.com.mx |
| **Zona horaria** | America/Mexico_City |
| **PHP mínimo** | 8.1 (usa `match()`, `str_starts_with()`, `never` — requiere PHP 8.1+) |
| **MySQL mínimo** | 8.0 (usa `GENERATED ALWAYS AS` para `order_number`) |
| **Tablas de DB** | 28 |
| **Soporte** | soporte@neocode.com.mx |

---

## QA — Datos de Demostración

El archivo `api/seed_data.php` genera el conjunto de datos completo para QA y demos en una sola ejecución atómica:

- 3 sucursales, 10 categorías, 50 productos con `stock_movements` iniciales
- 180 días de historial financiero: 540 turnos de caja + 200 ventas con pagos divididos
- 50 órdenes de servicio con historial completo de 8 estados, refacciones y pagos
- Un solo `beginTransaction()` / `commit()` que envuelve toda la operación

```bash
# Establecer SETUP_TOKEN en .env (o dejar vacío para entorno local)
curl "http://localhost:8080/api/seed_data.php?token=TU_SETUP_TOKEN"
```

La semilla es idempotente en un solo sentido: al completarse escribe `seed_v2_completed = true` en la tabla `settings`. Un segundo intento devuelve `409 Already seeded` sin modificar datos.

> ⚠️ **Nunca ejecutar `seed_data.php` en producción.** Genera datos ficticios que contaminarían el historial financiero real.

---

## Archivos Legacy (v1.x)

El repositorio contiene archivos de la versión 1.x que **no son compatibles** con el esquema v2.0. Existen en paralelo con sus equivalentes modernos y deben tratarse como referencia histórica únicamente. No son invocados por ningún módulo frontend v2.0.

| Archivo legacy | Equivalente v2.0 | Tablas incompatibles usadas |
|---|---|---|
| `api/productos.php` | `api/products.php` | `productos`, `id_producto`, `descripcion` |
| `api/usuarios.php` | `api/users.php` | `usuarios`, `id_usuario` |
| `api/notas.php` | `api/sales.php` | `nota_venta`, `nota_venta_detalle` |
| `api/servicios.php` | `api/service_orders.php` | `nota_servicio`, `servicio_equipos` |
| `api/caja.php` | `api/cash_management.php` | `abonos`, `nota_venta` |
| `api/salidas.php` | `api/cash_management.php` | `salidas_caja` |

Archivos candidatos a eliminación (sin función activa):

```
_fix_html.ps1, _purge2.ps1, _rm_modal.ps1   ← scripts de mantenimiento ya ejecutados
CLAVES_ACTIVACION_NEOCODE.txt               ← credenciales en texto plano (ver Deuda Técnica)
DATOS_IMPORTANTES.txt                       ← documentación v1.x desactualizada
Readme.txt                                  ← reemplazado por este README.md
EJECUTAR_EN_PHPMYADMIN.sql                 ← migración v1.x; tablas fuera de schema.sql v2.0
```

---

## Deuda Técnica

| Ítem | Riesgo | Acción requerida |
|---|---|---|
| `CLAVES_ACTIVACION_NEOCODE.txt` con contraseñas en texto plano | **Crítico** | Rotar credenciales expuestas y eliminar el archivo del repositorio |
| `api/caja.php` (legacy) — GET sin autenticación | Alto | Eliminar o deshabilitar. `cash_management.php` v2.0 requiere auth en todos los métodos |
| `api/servicios.php` — `Access-Control-Allow-Origin: *` | Alto | Eliminar o migrar a v2.0 |
| `api/install.php` — `INSTALL_SECRET = ''` por defecto | Medio | Establecer `INSTALL_SECRET` en `.env`; eliminar el archivo después de la instalación |
| Email hardcodeado en `cron-reporte-diario.php` | Medio | Mover a `.env` como `REPORT_EMAIL` |
| Sin `.gitignore` en el repositorio | Medio | Crear antes del próximo commit (ver sección siguiente) |
| `api/licencia.php` con `require_once 'config.php'` relativo | Bajo | Cambiar a `require_once __DIR__ . '/config.php'` |
| README indicaba PHP 7.4 mínimo | Resuelto | Corregido en esta revisión: mínimo real es **PHP 8.1** |

---

## .gitignore Recomendado

Crear `.gitignore` en la raíz del proyecto antes del próximo commit:

```gitignore
# Entorno y credenciales
.env
*.log
/api/logs/

# Archivos sensibles
CLAVES_ACTIVACION_NEOCODE.txt

# Scripts de mantenimiento ya ejecutados
_fix_html.ps1
_purge2.ps1
_rm_modal.ps1

# IDEs
.vscode/
.idea/
*.swp
*.swo

# OS
.DS_Store
Thumbs.db
```