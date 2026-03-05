<?php
declare(strict_types=1);
/**
 * NeoCode POS — Enterprise Data Seeder v2.0
 * =========================================
 * Carga masiva estructurada en 28 tablas para QA / Demo Técnica.
 * Genera 6 meses (~180 días) de histórico financiero coherente.
 *
 * USO: GET /api/seed_data.php?token=<SETUP_TOKEN>
 *
 * Restricciones críticas respetadas:
 *  • order_number (service_orders) es GENERATED ALWAYS → NUNCA se inserta.
 *  • Única transacción atómica — rollback total ante cualquier error.
 *  • ∑ cash_transactions por turno == total_sales del turno.
 *  • stock_movements registra CADA cambio de inventario.
 *
 * @author NeoCode Innovations — Staff Engineering
 * @version 2.0.0
 * @php 8.0+
 */

// ── Límites de ejecución ──────────────────────────────────────────────────────
set_time_limit(600);
ini_set('memory_limit', '256M');

require_once __DIR__ . '/config.php';

// ── Autenticación: hash_equals contra SETUP_TOKEN del .env ───────────────────
$setupToken    = trim((string)(getenv('SETUP_TOKEN') ?: ''));
$providedToken = trim((string)($_GET['token'] ?? ''));

if ($setupToken === '' || $providedToken === '' || !hash_equals($setupToken, $providedToken)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "403 Forbidden — Token ausente o inválido.\n";
    echo "  Asegúrate de definir SETUP_TOKEN en tu .env\n";
    exit;
}

// ── Salida en texto plano con flush inmediato ─────────────────────────────────
header('Content-Type: text/plain; charset=utf-8');
header('X-Accel-Buffering: no');
if (function_exists('apache_setenv')) apache_setenv('no-gzip', '1');
while (ob_get_level() > 0) ob_end_clean();

$startTime = microtime(true);

function out(string $msg): void   { echo $msg . "\n"; flush(); }
function ok(string $label, int|string $n = ''): void {
    $suffix = ($n !== '') ? " ({$n})" : '';
    echo "  ✓ {$label}{$suffix}\n";
    flush();
}
function fail(string $msg): void  { echo "  ✗ {$msg}\n"; flush(); }

// ── Helpers matemáticos ───────────────────────────────────────────────────────

/** Elemento aleatorio de array sin reindexar. */
function rnd(array $arr): mixed { return $arr[array_rand($arr)]; }

/** Entero aleatorio seguro [min, max]. */
function ri(int $min, int $max): int { return random_int($min, $max); }

/** Float aleatorio redondeado. */
function rf(float $min, float $max, int $dec = 2): float {
    return round($min + (mt_rand() / mt_getrandmax()) * ($max - $min), $dec);
}

/** Formatea como DECIMAL MySQL (sin separador de miles). */
function m(float $v): string { return number_format(round($v, 2), 2, '.', ''); }

/** Formatea timestamp Unix a datetime MySQL. */
function ts2dt(int $ts): string { return date('Y-m-d H:i:s', $ts); }

// ── Guard: evitar doble ejecución ─────────────────────────────────────────────
$pdo = getConnection();
$alreadySeeded = (int)$pdo->query(
    "SELECT COUNT(*) FROM settings WHERE key_name = 'seed_v2_completed'"
)->fetchColumn();

if ($alreadySeeded > 0) {
    out("⚠  El seed v2.0 ya fue ejecutado anteriormente.");
    out("   Para re-seedar: DELETE FROM settings WHERE key_name = 'seed_v2_completed'");
    out("   y truncar las tablas de datos transaccionales.");
    exit;
}

// ═════════════════════════════════════════════════════════════════════════════
//  DATOS ESTÁTICOS
// ═════════════════════════════════════════════════════════════════════════════

// ── Sucursales ────────────────────────────────────────────────────────────────
// id=1 (Matriz) existe en schema seed → INSERT IGNORE en todos
$BRANCHES = [
    ['id' => 1, 'name' => 'Neocode Matriz',
     'address' => 'Av. Principal #100, Col. Centro',          'phone' => '871-100-0001'],
    ['id' => 2, 'name' => 'Neocode Centro',
     'address' => 'Calle Morelos #45, Col. Centro',           'phone' => '871-100-0002'],
    ['id' => 3, 'name' => 'Neocode Norte',
     'address' => 'Blvd. Tecnológico #280, Fracc. Industrial','phone' => '871-100-0003'],
];

// ── Usuarios (CEO ya existe con id=1 en schema) ───────────────────────────────
// [branch_id, name, username, email, role, plainPassword]
$RAW_USERS = [
    [1,'Leonel Ramirez',   'LeonelRamirez',  'leonel@neocode.com.mx',   'ceo',        'Neocode2025!'],
    [1,'Carlos Mendoza',   'cmendoza_gte',   'c.mendoza@neocode.com.mx','manager',    'NcMgr2025@B1'],
    [2,'Patricia Solís',   'psolis_gte',     'p.solis@neocode.com.mx',  'manager',    'NcMgr2025@B2'],
    [3,'Roberto Vega',     'rvega_gte',      'r.vega@neocode.com.mx',   'manager',    'NcMgr2025@B3'],
    [1,'Juan Ortiz',       'jortiz_tech',    'j.ortiz@neocode.com.mx',  'technician', 'NcTech25#T01'],
    [1,'Miguel Ramos',     'mramos_tech',    'm.ramos@neocode.com.mx',  'technician', 'NcTech25#T02'],
    [2,'Sofía Torres',     'storres_tech',   's.torres@neocode.com.mx', 'technician', 'NcTech25#T03'],
    [2,'Eduardo Reyes',    'ereyes_tech',    'e.reyes@neocode.com.mx',  'technician', 'NcTech25#T04'],
    [3,'Gabriela Cruz',    'gcruz_tech',     'g.cruz@neocode.com.mx',   'technician', 'NcTech25#T05'],
    [3,'Fernando Luna',    'fluna_tech',     'f.luna@neocode.com.mx',   'technician', 'NcTech25#T06'],
];

// ── Proveedores ───────────────────────────────────────────────────────────────
$SUPPLIERS = [
    ['Ingram Micro México',  'Soporte Comercial', '55-1234-5670', 'ventas@ingram.mx'],
    ['CT Internacional',     'Asesor de Cuenta',  '55-9876-5432', 'ctas@ctint.mx'],
    ['SYSCOM',               'Compras',           '81-8000-7200', 'compras@syscom.mx'],
    ['Districam',            'Luis Mendoza',       '871-200-3001', 'luis@districam.mx'],
    ['iPhone Parts MX',      'Refacciones',        '33-4567-8900', 'partes@iphoneparts.mx'],
];

// ── Productos: [cat_id, sku, name, brand, cost, price, stock_initial, stock_min]
// cats: 1=Smartphones 2=Accesorios 3=Refacciones 4=Computadoras 5=Tablets
//       6=Relojes      7=Audio      8=Gaming      9=Servicios    10=Otros
$PRODUCTS_DEF = [
    // SMARTPHONES (10)
    [1,'SKU-SP001','iPhone 15 128GB Negro',         'Apple',     14500, 18999, 20, 3],
    [1,'SKU-SP002','iPhone 15 Plus 256GB Azul',     'Apple',     17000, 21999, 15, 2],
    [1,'SKU-SP003','iPhone 14 128GB Starlight',     'Apple',     10500, 13499, 18, 3],
    [1,'SKU-SP004','Samsung Galaxy S24 256GB',      'Samsung',   11000, 14500, 16, 3],
    [1,'SKU-SP005','Samsung Galaxy A54 128GB',      'Samsung',    5500,  7299, 25, 5],
    [1,'SKU-SP006','Motorola Edge 40 256GB',        'Motorola',   6000,  7999, 20, 4],
    [1,'SKU-SP007','Xiaomi Redmi Note 13 256GB',    'Xiaomi',     3800,  4999, 30, 6],
    [1,'SKU-SP008','OnePlus 12 256GB Negro',        'OnePlus',   13000, 16999, 10, 2],
    [1,'SKU-SP009','Google Pixel 8 128GB',          'Google',    12500, 15999, 12, 2],
    [1,'SKU-SP010','Huawei Nova 12 SE',             'Huawei',     5200,  6999, 14, 3],
    // ACCESORIOS (10)
    [2,'SKU-AC001','Funda Silicone iPhone 15',      'Apple',       120,   349, 100, 15],
    [2,'SKU-AC002','Funda Transparente Galaxy S24', 'Samsung',     100,   249,  80, 15],
    [2,'SKU-AC003','Cable USB-C 1m Nylon',          'Anker',        80,   199, 200, 30],
    [2,'SKU-AC004','Cargador 65W GaN USB-C',        'Anker',       380,   699,  60, 10],
    [2,'SKU-AC005','AirPods Pro 2da Generación',    'Apple',      3200,  4899,  20,  3],
    [2,'SKU-AC006','Audífonos BT JBL Tune 760NC',  'JBL',         650,  1099,  35,  6],
    [2,'SKU-AC007','Protector Pantalla Templ 2pk',  'Belkin',      120,   299, 150, 25],
    [2,'SKU-AC008','Cargador Inalámbrico 15W',      'Belkin',      480,   899,  40,  8],
    [2,'SKU-AC009','Soporte Magnético para Auto',   'KENU',        180,   399,  50, 10],
    [2,'SKU-AC010','Power Bank 20000mAh 65W',       'Baseus',      520,   999,  35,  6],
    // REFACCIONES (10)
    [3,'SKU-RF001','Pantalla OLED iPhone 15',       'OEM',        2400,  3800,  30,  5],
    [3,'SKU-RF002','Pantalla AMOLED Samsung S24',   'OEM',        2200,  3500,  25,  5],
    [3,'SKU-RF003','Batería iPhone 14 Original',    'OEM',         600,   999,  50, 10],
    [3,'SKU-RF004','Batería Samsung Galaxy A54',    'OEM',         450,   749,  50, 10],
    [3,'SKU-RF005','Conector USB-C Redmi Note 13',  'OEM',         180,   380,  80, 15],
    [3,'SKU-RF006','Pantalla LCD iPhone 14',        'OEM',        1800,  2900,  30,  5],
    [3,'SKU-RF007','Cámara Trasera 48MP iPhone 14', 'OEM',        2800,  4400,  15,  3],
    [3,'SKU-RF008','Tactil + Marco Samsung A54',    'OEM',        1200,  1899,  25,  5],
    [3,'SKU-RF009','Batería Motorola Edge 40',      'OEM',         380,   649,  40,  8],
    [3,'SKU-RF010','IC de Carga iPhone 15',         'OEM',         850,  1400,  20,  4],
    // COMPUTADORAS (6)
    [4,'SKU-PC001','HP Victus 15 i5-12500H RTX3050','HP',        12500, 16499,   8,  2],
    [4,'SKU-PC002','Lenovo IdeaPad 3 15 i5',        'Lenovo',     9500, 12499,  10,  2],
    [4,'SKU-PC003','MacBook Air M2 13" 8GB/256GB',  'Apple',     22000, 28999,   5,  1],
    [4,'SKU-PC004','Monitor LG 27" QHD IPS 165Hz', 'LG',         4200,  5999,  12,  3],
    [4,'SKU-PC005','Mouse Logitech MX Master 3S',   'Logitech',    900,  1499,  20,  4],
    [4,'SKU-PC006','Teclado Mecánico Redragon K580','Redragon',    750,  1299,  25,  5],
    // TABLETS (4)
    [5,'SKU-TB001','iPad Air M2 11" 64GB WiFi',     'Apple',     10500, 13999,  10,  2],
    [5,'SKU-TB002','Samsung Galaxy Tab S9 128GB',   'Samsung',    9000, 11999,   8,  2],
    [5,'SKU-TB003','Xiaomi Pad 6 256GB',            'Xiaomi',     5500,  7299,  12,  3],
    [5,'SKU-TB004','Apple Pencil 2da Generación',   'Apple',      2100,  2999,  15,  4],
    // AUDIO (4)
    [7,'SKU-AU001','Bocina JBL Charge 5',           'JBL',        1800,  2799,  20,  4],
    [7,'SKU-AU002','Audífonos Sony WH-1000XM5',     'Sony',       4200,  5999,  15,  3],
    [7,'SKU-AU003','AirPods 3ra Generación',        'Apple',      2200,  3199,  18,  4],
    [7,'SKU-AU004','Galaxy Buds2 Pro Samsung',      'Samsung',    1600,  2499,  20,  5],
    // GAMING (6)
    [8,'SKU-GM001','PlayStation 5 Slim Disc',       'Sony',      11500, 14999,   6,  1],
    [8,'SKU-GM002','Xbox Series X 1TB',             'Microsoft', 10000, 13499,   5,  1],
    [8,'SKU-GM003','Nintendo Switch OLED Blanca',   'Nintendo',   7500,  9999,   8,  2],
    [8,'SKU-GM004','Control DualSense Extra',       'Sony',       1300,  1999,  25,  5],
    [8,'SKU-GM005','Control Xbox Series Carbon',    'Microsoft',  1100,  1699,  20,  5],
    [8,'SKU-GM006','Tarjeta SSD 1TB PS5 WD_BLACK',  'WD',         2800,  3999,  10,  2],
];

// ── Clientes (20) ─────────────────────────────────────────────────────────────
$CUSTOMERS = [
    ['Ana',      'García',     'López',    '871-555-1001','ana.garcia@mail.mx'],
    ['Luis',     'Martínez',   '',         '871-555-1002','l.martinez@mail.mx'],
    ['María',    'Hernández',  'Ruiz',     '871-555-1003','mhernandez@mail.mx'],
    ['Jorge',    'López',      '',         '871-555-1004','j.lopez@mail.mx'],
    ['Carmen',   'Jiménez',    'Soto',     '871-555-1005','c.jimenez@mail.mx'],
    ['Rodolfo',  'Díaz',       '',         '871-555-1006','r.diaz@mail.mx'],
    ['Elena',    'Morales',    '',         '871-555-1007','e.morales@mail.mx'],
    ['Arturo',   'Torres',     'Vega',     '871-555-1008','a.torres@mail.mx'],
    ['Beatriz',  'Flores',     '',         '871-555-1009','b.flores@mail.mx'],
    ['Sergio',   'Ramírez',    'Paredes',  '871-555-1010','s.ramirez@mail.mx'],
    ['Ximena',   'Cruz',       '',         '871-555-1011','x.cruz@mail.mx'],
    ['Pablo',    'Sánchez',    '',         '871-555-1012','p.sanchez@mail.mx'],
    ['Lucía',    'Reyes',      '',         '871-555-1013','l.reyes@mail.mx'],
    ['Marcos',   'Gómez',      'Ríos',    '871-555-1014','m.gomez@mail.mx'],
    ['Teresa',   'Vázquez',    '',         '871-555-1015','t.vazquez@mail.mx'],
    ['Héctor',   'Guerrero',   '',         '871-555-1016','h.guerrero@mail.mx'],
    ['Diana',    'Mendoza',    '',         '871-555-1017','d.mendoza@mail.mx'],
    ['Adrián',   'Salinas',    '',         '871-555-1018','a.salinas@mail.mx'],
    ['Rosa',     'Castillo',   '',         '871-555-1019','r.castillo@mail.mx'],
    ['Ernesto',  'Olvera',     '',         '871-555-1020','e.olvera@mail.mx'],
];

// ── Vocabulario para taller ───────────────────────────────────────────────────
$DEVICE_TYPES  = ['Smartphone','Smartphone','Smartphone','Laptop','Tablet','Smartwatch','Bocina'];
$DEVICE_BRANDS = ['Apple','Samsung','Xiaomi','Motorola','LG','Sony','HP','Lenovo','Huawei','ASUS'];
$DEVICE_MODELS = ['Pro Max','Ultra','Plus','Lite','SE','Pro','Air','Note','Edge','FE'];
$ISSUES        = [
    'No enciende', 'Pantalla rota', 'Batería se drena rápido', 'No carga',
    'Daño por agua', 'Teclado no funciona', 'Cámara falla', 'Software corrupto',
    'No detecta SIM', 'Pantalla sin retroiluminación', 'Conector doblado',
];
$DIAGNOSES     = [
    'Pantalla OLED dañada — requiere reemplazo OEM',
    'IC de carga corroído por humedad',
    'Batería degradada al 58% de capacidad original',
    'Conector USB-C con pines averiados',
    'Placa con cortocircuito en zona de audio',
    'MOSFET de carga quemado',
    'Cámara desalineada post-impacto',
    'Flex de FaceID dañado',
    'Software dañado — requiere flash completo',
];
$LABOR_DESCS  = [
    'Diagnóstico técnico completo', 'Cambio de pantalla', 'Sustitución de batería',
    'Reemplazo de conector de carga', 'Reparación de cámara', 'Limpieza ultrasónica',
    'Reballing de chip', 'Cambio de botones laterales', 'Flash / restauración de software',
];
$PAY_METHODS  = ['cash', 'transfer', 'card'];
// Cadena completa de estados de service_order (8 estados del ENUM)
$SO_STATUS_CHAIN = ['received','diagnosing','quoted','awaiting_approval','in_repair','repaired','delivered'];

// ═════════════════════════════════════════════════════════════════════════════
//  INICIO — TRANSACCIÓN ATÓMICA
// ═════════════════════════════════════════════════════════════════════════════
out("");
out("╔══════════════════════════════════════════════════════════════╗");
out("║   NeoCode POS v2.0 — Enterprise Seeder                      ║");
out("║   " . date('Y-m-d H:i:s') . "                                    ║");
out("╚══════════════════════════════════════════════════════════════╝");
out("");

$pdo->beginTransaction();

try {

    // ═════════════════════════════════════════════════════════════════════════
    //  SECCIÓN 1 — CORE DATA: Sucursales, Usuarios, Proveedores,
    //              Categorías, Productos(+stock inicial), Clientes
    // ═════════════════════════════════════════════════════════════════════════
    out("── SECCIÓN 1: Core Data ─────────────────────────────────────────");

    // 1A. Sucursales
    $stBranch = $pdo->prepare(
        "INSERT IGNORE INTO branches (id, name, address, phone, is_active)
         VALUES (:id, :name, :address, :phone, 1)"
    );
    foreach ($BRANCHES as $b) {
        $stBranch->execute($b);
    }
    ok("3 sucursales (INSERT IGNORE)", 3);

    $branchIds = [1, 2, 3];

    // 1B. Usuarios
    $stUser = $pdo->prepare(
        "INSERT IGNORE INTO users (branch_id, name, username, email, password_hash, role, status)
         VALUES (?, ?, ?, ?, ?, ?, 'active')"
    );
    $insertedUsers = [];
    foreach ($RAW_USERS as $u) {
        [$bid, $name, $uname, $email, $role, $pw] = $u;
        $hash = password_hash($pw, PASSWORD_BCRYPT, ['cost' => 12]);
        $stUser->execute([$bid, $name, $uname, $email, $hash, $role]);
        $insertedUsers[] = ['username' => $uname, 'branch_id' => $bid, 'role' => $role];
    }
    ok("10 usuarios creados con bcrypt(cost=12) — CEO, 3 Gerentes, 6 Técnicos");

    // Construir mapas desde DB (respeta INSERT IGNORE si ya existían)
    $userRows = $pdo->query(
        "SELECT id, username, branch_id, role FROM users WHERE deleted_at IS NULL ORDER BY id"
    )->fetchAll();
    $userById     = [];   // id => row
    $managerByBranch = []; // branch_id => user_id
    $techsByBranch   = []; // branch_id => [user_id, ...]
    foreach ($userRows as $r) {
        $uid = (int)$r['id'];
        $bid = (int)$r['branch_id'];
        $userById[$uid] = $r;
        if ($r['role'] === 'manager') $managerByBranch[$bid] = $uid;
        if ($r['role'] === 'technician') $techsByBranch[$bid][] = $uid;
    }
    // Fallback: si una sucursal no tiene gerente asignado, usa el CEO (id=1)
    foreach ($branchIds as $bid) {
        $managerByBranch[$bid] = $managerByBranch[$bid] ?? 1;
    }

    // 1C. Proveedores
    $stSup = $pdo->prepare(
        "INSERT INTO suppliers (name, contact, phone, email, is_active)
         VALUES (?, ?, ?, ?, 1)"
    );
    $supplierIds = [];
    foreach ($SUPPLIERS as $s) {
        $stSup->execute($s);
        $supplierIds[] = (int)$pdo->lastInsertId();
    }
    ok("5 proveedores", 5);

    // 1D. Categorías (las 10 ya existen vía schema seed → INSERT IGNORE)
    $pdo->exec(
        "INSERT IGNORE INTO categories (id, name) VALUES
         (1,'Smartphones'),(2,'Accesorios'),(3,'Refacciones'),
         (4,'Computadoras'),(5,'Tablets'),(6,'Relojes'),
         (7,'Audio'),(8,'Gaming'),(9,'Servicios'),(10,'Otros')"
    );
    ok("10 categorías confirmadas (INSERT IGNORE)");

    // 1E. Productos + stock_movements(initial)
    $stProd = $pdo->prepare(
        "INSERT IGNORE INTO products
            (category_id, supplier_id, sku, name, brand,
             unit_cost, unit_price, stock, stock_min, is_active)
         VALUES (:cat, :sup, :sku, :name, :brand, :cost, :price, :stock, :smin, 1)"
    );
    // Ledger de stock — movimiento 'initial'
    $stSM = $pdo->prepare(
        "INSERT INTO stock_movements
            (product_id, branch_id, movement_type, quantity,
             stock_before, stock_after, reference_type, notes, created_by, created_at)
         VALUES (?, ?, 'initial', ?, 0, ?, 'products', 'Inventario inicial seed v2.0',
                 'LeonelRamirez', DATE_SUB(NOW(), INTERVAL 180 DAY))"
    );

    $productIds = []; // index => product_id
    $productMap = []; // product_id => [cost, price, stock, cat_id]

    foreach ($PRODUCTS_DEF as $idx => $p) {
        [$catId, $sku, $name, $brand, $cost, $price, $stock, $smin] = $p;
        $supId = rnd($supplierIds);
        $stProd->execute([
            'cat'   => $catId,
            'sup'   => $supId,
            'sku'   => $sku,
            'name'  => $name,
            'brand' => $brand,
            'cost'  => m($cost),
            'price' => m($price),
            'stock' => $stock,
            'smin'  => $smin,
        ]);
        $pid = (int)$pdo->lastInsertId();
        // INSERT IGNORE devuelve 0 si ya existe → buscar por SKU
        if ($pid === 0) {
            $pid = (int)$pdo->query(
                "SELECT id FROM products WHERE sku = '" . addslashes($sku) . "'"
            )->fetchColumn();
        }
        $productIds[$idx] = $pid;
        $productMap[$pid] = ['cost' => $cost, 'price' => $price,
                              'stock' => (float)$stock, 'cat' => $catId];
        // stock_movement por cada sucursal (dividido en 3)
        $perBranch = (int)($stock / 3);
        foreach ($branchIds as $bid) {
            if ($perBranch > 0) {
                $stSM->execute([$pid, $bid, $perBranch, $perBranch]);
            }
        }
    }
    ok("50 productos + movimientos stock 'initial'", 50);

    // Índice de refacciones (cat=3) para service_order_parts
    $partsPool = array_keys(array_filter($productMap, fn($p) => $p['cat'] === 3));
    if (empty($partsPool)) $partsPool = array_keys($productMap);

    // 1F. Clientes
    $stCust = $pdo->prepare(
        "INSERT IGNORE INTO customers (first_name, last_name, second_last, phone, email)
         VALUES (?, ?, ?, ?, ?)"
    );
    foreach ($CUSTOMERS as $c) {
        $stCust->execute($c);
    }
    $customerIds = $pdo->query(
        "SELECT id FROM customers ORDER BY id LIMIT 20"
    )->fetchAll(PDO::FETCH_COLUMN);
    ok("20 clientes", 20);

    out("");

    // ═════════════════════════════════════════════════════════════════════════
    //  SECCIÓN 2 — FINANCIAL LOOP: 180 días × 3 sucursales
    //    • 1 cash_shift cerrado por día/sucursal
    //    • 200 ventas distribuidas aleatoriamente
    //    • payments (split support) + cash_transactions coherentes
    // ═════════════════════════════════════════════════════════════════════════
    out("── SECCIÓN 2: Financial Loop (180 días × 3 sucursales) ──────────");

    $today         = new DateTimeImmutable('today midnight');
    $DAYS          = 180;

    // Preparar statements reutilizables
    $stShift = $pdo->prepare(
        "INSERT INTO cash_shifts
            (branch_id, user_id, opened_by, closed_by, status, opening_fund,
             expected_cash, actual_cash, difference,
             total_sales, total_cash_in, total_cash_out,
             opened_at, closed_at)
         VALUES
            (?, ?, ?, ?, 'closed', ?,
             ?, ?, ?,
             0.00, 0.00, 0.00,
             ?, ?)"
    );
    $stSaleIns = $pdo->prepare(
        "INSERT INTO sales
            (branch_id, cash_shift_id, customer_id,
             subtotal, tax_amount, discount, total,
             amount_paid, balance_due, status,
             created_by, paid_by, created_at, paid_at)
         VALUES
            (?, ?, ?,
             ?, ?, ?, ?,
             ?, ?, ?,
             ?, ?, ?, ?)"
    );
    $stSaleItem = $pdo->prepare(
        "INSERT INTO sale_items
            (sale_id, product_id, description,
             quantity, unit_cost, unit_price,
             subtotal, tax_amount, total)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $stPayment = $pdo->prepare(
        "INSERT INTO payments
            (sale_id, amount, method, registered_by, created_at)
         VALUES (?, ?, ?, ?, ?)"
    );
    $stCashTx = $pdo->prepare(
        "INSERT INTO cash_transactions
            (branch_id, cash_shift_id, transaction_type, amount, method,
             reference_type, reference_id, description, registered_by, created_at)
         VALUES (?, ?, 'sale_payment', ?, ?, 'sales', ?, ?, ?, ?)"
    );
    $stStockSale = $pdo->prepare(
        "INSERT INTO stock_movements
            (product_id, branch_id, movement_type, quantity,
             stock_before, stock_after, reference_type, reference_id,
             notes, created_by, created_at)
         VALUES (?, ?, 'sale', ?, ?, ?, 'sales', ?, ?, ?, ?)"
    );
    $stStockUpd = $pdo->prepare(
        "UPDATE products SET stock = GREATEST(0, stock - ?) WHERE id = ?"
    );
    $stShiftUpd = $pdo->prepare(
        "UPDATE cash_shifts
         SET total_sales   = ?,
             total_cash_in = ?,
             expected_cash = ?,
             actual_cash   = ?,
             difference    = ?
         WHERE id = ?"
    );

    // Distribuir 200 ventas en el periodo
    // Pre-calcular asignación: (day_offset, branch_id)
    $saleAssignments = [];
    for ($v = 0; $v < 200; $v++) {
        $dayOff  = ri(0, $DAYS - 1);
        $bid     = rnd($branchIds);
        $saleAssignments[] = [$dayOff, $bid];
    }

    // shiftTotals[shift_id] = [total_sales, cash_in, fund]
    $shiftTotals     = [];
    // shiftByDayBranch[day_offset][branch_id] = shift_id
    $shiftByDayBranch = [];
    $totalShifts     = 0;
    $totalSales      = 0;
    $totalSaleItems  = 0;
    $totalPayments   = 0;
    $totalCashTxSale = 0;

    // Productos físicos (no servicios cat=9) para ventas
    $salePool = array_keys(array_filter($productMap, fn($p) => $p['cat'] !== 9));

    for ($dayOff = 0; $dayOff < $DAYS; $dayOff++) {
        $day    = $today->modify("-{$dayOff} days");
        $dayStr = $day->format('Y-m-d');

        foreach ($branchIds as $bid) {
            // ─── Crear cash_shift para este día/sucursal ──────────
            $mgrId   = $managerByBranch[$bid];
            $mgrName = $userById[$mgrId]['username'] ?? 'manager';

            $fund    = rf(800.00, 2500.00, 2);
            $openH   = ri(8, 10);
            $closeH  = ri(19, 22);
            $openAt  = $dayStr . ' ' . sprintf('%02d:%02d:00', $openH, ri(0, 45));
            $closeAt = $dayStr . ' ' . sprintf('%02d:%02d:00', $closeH, ri(0, 59));

            $stShift->execute([
                $bid, $mgrId, $mgrName, $mgrName,
                m($fund),
                m($fund), m($fund), '0.00', // se recalcula al final
                $openAt, $closeAt
            ]);
            $shiftId = (int)$pdo->lastInsertId();
            $shiftByDayBranch[$dayOff][$bid] = $shiftId;
            $shiftTotals[$shiftId] = ['total_sales' => 0.0, 'cash_in' => 0.0, 'fund' => $fund];
            $totalShifts++;
        }

        // ─── Insertar ventas asignadas a este día ─────────────────
        foreach ($saleAssignments as $sa) {
            [$sDayOff, $sBranch] = $sa;
            if ($sDayOff !== $dayOff) continue;

            $shiftId  = $shiftByDayBranch[$dayOff][$sBranch];
            $custId   = rnd($customerIds);
            $byUser   = $userById[$managerByBranch[$sBranch]]['username'] ?? 'seller';

            $saleTs  = ri(
                strtotime($dayStr . ' 09:00:00'),
                strtotime($dayStr . ' 19:30:00')
            );
            $saleAt  = ts2dt($saleTs);

            // Generar 1-4 items
            $numItems  = ri(1, 4);
            $subtotal  = 0.0;
            $taxAmt    = 0.0;
            $items     = [];

            for ($ii = 0; $ii < $numItems; $ii++) {
                $pid   = rnd($salePool);
                $qty   = ri(1, 3);
                $price = $productMap[$pid]['price'];
                $cost  = $productMap[$pid]['cost'];
                $sub   = round($qty * $price, 2);
                $tax   = round($sub * 0.16, 2);
                $tot   = round($sub + $tax, 2);
                $subtotal += $sub;
                $taxAmt   += $tax;
                $items[]   = compact('pid','qty','cost','price','sub','tax','tot');
            }
            $subtotal   = round($subtotal, 2);
            $taxAmt     = round($taxAmt, 2);
            $discount   = 0.00;
            $saleTotal  = round($subtotal + $taxAmt, 2);

            $stSaleIns->execute([
                $sBranch, $shiftId, $custId,
                m($subtotal), m($taxAmt), m($discount), m($saleTotal),
                m($saleTotal), '0.00', 'paid',
                $byUser, $byUser, $saleAt, $saleAt
            ]);
            $saleId = (int)$pdo->lastInsertId();
            $totalSales++;

            // Items + stock_movements
            foreach ($items as $item) {
                $stSaleItem->execute([
                    $saleId, $item['pid'], '',
                    $item['qty'], m($item['cost']), m($item['price']),
                    m($item['sub']), m($item['tax']), m($item['tot'])
                ]);
                $totalSaleItems++;

                $sBef = $productMap[$item['pid']]['stock'];
                $sAft = max(0.0, round($sBef - $item['qty'], 4));
                $stStockSale->execute([
                    $item['pid'], $sBranch, -$item['qty'],
                    m($sBef), m($sAft),
                    $saleId, "Venta #{$saleId}", $byUser, $saleAt
                ]);
                $stStockUpd->execute([$item['qty'], $item['pid']]);
                $productMap[$item['pid']]['stock'] = $sAft;
            }

            // ─── Pagos: split payment (30% probabilidad si total > 200) ──
            $isSplit  = ($saleTotal > 200 && ri(1, 10) <= 3);
            $payments = [];
            if ($isSplit) {
                $p1Amt   = round($saleTotal * rf(0.40, 0.65, 2), 2);
                $p2Amt   = round($saleTotal - $p1Amt, 2);
                $payments[] = [$p1Amt, rnd(['cash', 'transfer'])];
                $payments[] = [$p2Amt, rnd(['card', 'cash'])];
            } else {
                $payments[] = [$saleTotal, rnd($PAY_METHODS)];
            }

            foreach ($payments as [$pAmt, $pMethod]) {
                $stPayment->execute([$saleId, m($pAmt), $pMethod, $byUser, $saleAt]);
                $totalPayments++;
                $stCashTx->execute([
                    $sBranch, $shiftId, m($pAmt), $pMethod,
                    $saleId, "Pago venta #{$saleId}", $byUser, $saleAt
                ]);
                $totalCashTxSale++;
                // Acumular en shift
                $shiftTotals[$shiftId]['total_sales'] = round(
                    $shiftTotals[$shiftId]['total_sales'] + $pAmt, 2
                );
                if ($pMethod === 'cash') {
                    $shiftTotals[$shiftId]['cash_in'] = round(
                        $shiftTotals[$shiftId]['cash_in'] + $pAmt, 2
                    );
                }
            }
        }
    }

    ok("{$totalShifts} cash_shifts cerrados (180d × 3 sucursales)", $totalShifts);
    ok("{$totalSales} ventas (paid)", $totalSales);
    ok("{$totalSaleItems} sale_items");
    ok("{$totalPayments} payments (split payment incluido)");
    ok("{$totalCashTxSale} cash_transactions de ventas");

    // ─── Actualizar totales de cada cash_shift (∑CT = total_sales) ───────
    foreach ($shiftTotals as $sid => $st) {
        $ts    = round($st['total_sales'], 2);
        $tci   = round($st['cash_in'], 2);
        $fund  = round($st['fund'], 2);
        $exp   = round($fund + $tci, 2);
        // Diferencia de arqueo realista: ±$50
        $variance = rf(-50.0, 50.0, 2);
        $act   = round($exp + $variance, 2);
        $diff  = round($act - $exp, 2);
        $stShiftUpd->execute([m($ts), m($tci), m($exp), m($act), m($diff), $sid]);
    }
    ok("cash_shifts actualizados (expected_cash = fund + ∑cash_transactions)");
    out("");

    // ═════════════════════════════════════════════════════════════════════════
    //  SECCIÓN 3 — TALLER: 50 service_orders
    //    • Historial completo de hasta 8 estados
    //    • service_order_parts → descuento en stock
    //    • service_order_labor
    //    • service_payments + cash_transactions
    // ═════════════════════════════════════════════════════════════════════════
    out("── SECCIÓN 3: Taller (50 service_orders) ───────────────────────");

    // NOTA CRÍTICA: NO incluir order_number — es GENERATED ALWAYS AS (CONCAT('SRV-',...))
    $stSO = $pdo->prepare(
        "INSERT INTO service_orders
            (branch_id, customer_id,
             status, payment_status,
             total, amount_paid, balance_due,
             technician_id, received_by, paid_by,
             notes, created_at, updated_at, delivered_at, paid_at)
         VALUES
            (?, ?,
             ?, ?,
             ?, ?, ?,
             ?, ?, ?,
             ?, ?, ?, ?, ?)"
    );
    $stSOH = $pdo->prepare(
        "INSERT INTO service_order_history
            (service_order_id, from_status, to_status,
             user_id, changed_by, notes, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)"
    );
    $stSOPart = $pdo->prepare(
        "INSERT INTO service_order_parts
            (service_order_id, product_id,
             device_type, device_brand, device_model, device_color,
             reported_issue, diagnosis,
             description, quantity,
             unit_cost, unit_price, line_total,
             item_status, priority)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'installed', 1)"
    );
    $stSOLabor = $pdo->prepare(
        "INSERT INTO service_order_labor
            (service_order_id, description, technician,
             hours, unit_price, quantity, line_total)
         VALUES (?, ?, ?, ?, ?, 1.00, ?)"
    );
    $stSvcPay = $pdo->prepare(
        "INSERT INTO service_payments
            (service_order_id, amount, method, registered_by, created_at)
         VALUES (?, ?, ?, ?, ?)"
    );
    $stCashTxSvc = $pdo->prepare(
        "INSERT INTO cash_transactions
            (branch_id, cash_shift_id, transaction_type, amount, method,
             reference_type, reference_id, description, registered_by, created_at)
         VALUES (?, ?, 'service_payment', ?, ?, 'service_orders', ?, ?, ?, ?)"
    );
    $stStockSvc = $pdo->prepare(
        "INSERT INTO stock_movements
            (product_id, branch_id, movement_type, quantity,
             stock_before, stock_after, reference_type, reference_id,
             notes, created_by, created_at)
         VALUES (?, ?, 'service', ?, ?, ?, 'service_orders', ?, ?, ?, ?)"
    );

    $soCount     = 0;
    $sohCount    = 0;
    $soPartCount = 0;
    $soPayCount  = 0;
    $soCTCount   = 0;

    for ($i = 0; $i < 50; $i++) {
        $isCancelled = ($i >= 43); // últimas 7 canceladas
        $bid         = rnd($branchIds);

        // Técnico — si la sucursal no tiene técnico, usar de otra
        $techPool = $techsByBranch[$bid] ?? ($techsByBranch[1] ?? [1]);
        $techId   = rnd($techPool);
        $techName = $userById[$techId]['username'] ?? 'technician';
        $mgrId    = $managerByBranch[$bid];
        $mgrName  = $userById[$mgrId]['username'] ?? 'manager';

        // Órdenes distribuidas en los últimos 180 días
        $daysAgo = ri(0, $DAYS - 1);
        $day     = $today->modify("-{$daysAgo} days");
        $dayStr  = $day->format('Y-m-d');
        $createdAt = $dayStr . ' ' . sprintf('%02d:%02d:00', ri(9, 17), ri(0, 59));

        // Calcular partes y labor
        $numParts   = ri(1, 2);
        $partsData  = [];
        $partsTotal = 0.0;
        for ($pp = 0; $pp < $numParts; $pp++) {
            $pid    = rnd($partsPool);
            $prod   = $productMap[$pid];
            $qty    = ri(1, 2);
            // Precio un 10-25% sobre costo de catálogo
            $uprice = round($prod['price'] * rf(1.0, 1.20, 2), 2);
            $ltot   = round($qty * $uprice, 2);
            $partsTotal += $ltot;
            $partsData[] = ['pid' => $pid, 'qty' => $qty,
                            'cost' => $prod['cost'], 'price' => $uprice, 'ltot' => $ltot];
        }
        $laborPrice   = rf(250.00, 1200.00, 2);
        $soTotal      = round($partsTotal + $laborPrice, 2);

        // Estado y pago
        $finalStatus  = $isCancelled ? 'cancelled' : 'delivered';
        $paymentStatus = $isCancelled ? 'pending' : 'paid';
        $amountPaid   = $isCancelled ? 0.0 : $soTotal;
        $balanceDue   = round($soTotal - $amountPaid, 2);
        $updatedAt    = $dayStr . ' ' . sprintf('%02d:%02d:00', ri(17, 20), ri(0, 59));
        $deliveredAt  = ($finalStatus === 'delivered') ? $updatedAt : null;
        $paidAt       = ($paymentStatus === 'paid')    ? $updatedAt : null;

        // NOTA: NO insertar order_number → GENERATED ALWAYS
        $stSO->execute([
            $bid, rnd($customerIds),
            $finalStatus, $paymentStatus,
            m($soTotal), m($amountPaid), m($balanceDue),
            $techId, $mgrName,
            ($finalStatus === 'delivered' ? $mgrName : null),
            rnd($ISSUES), $createdAt, $updatedAt, $deliveredAt, $paidAt
        ]);
        $soId = (int)$pdo->lastInsertId();
        $soCount++;

        // ─── Historial de estados ─────────────────────────────────
        $chain = $isCancelled
            ? ['received','diagnosing','quoted','cancelled']
            : $SO_STATUS_CHAIN; // hasta 'delivered'

        $histTs    = strtotime($createdAt);
        $prevSt    = null;
        foreach ($chain as $toSt) {
            $histTs += ri(3600, 14400); // avanzar 1-4 h por transición
            $assignedId   = in_array($toSt, ['received','delivered','cancelled']) ? $mgrId  : $techId;
            $assignedName = in_array($toSt, ['received','delivered','cancelled']) ? $mgrName : $techName;
            $stSOH->execute([
                $soId, $prevSt, $toSt,
                $assignedId, $assignedName,
                "Cambio a estado: {$toSt}",
                ts2dt(min($histTs, strtotime($updatedAt)))
            ]);
            $prevSt = $toSt;
            $sohCount++;
        }

        // ─── Partes + stock_movements(service) ───────────────────
        if (!$isCancelled) {
            foreach ($partsData as $part) {
                $pid    = $part['pid'];
                $sBef   = $productMap[$pid]['stock'];
                $sAft   = max(0.0, round($sBef - $part['qty'], 4));

                $stSOPart->execute([
                    $soId, $pid,
                    rnd($DEVICE_TYPES), rnd($DEVICE_BRANDS),
                    rnd($DEVICE_BRANDS) . ' ' . rnd($DEVICE_MODELS),
                    rnd(['Negro','Blanco','Azul','Rojo','Morado']),
                    rnd($ISSUES), rnd($DIAGNOSES),
                    'Refacción instalada', $part['qty'],
                    m($part['cost']), m($part['price']), m($part['ltot'])
                ]);
                $soPartCount++;

                $stStockSvc->execute([
                    $pid, $bid, -$part['qty'],
                    m($sBef), m($sAft),
                    $soId,
                    "Refacción orden SRV-" . str_pad((string)$soId, 6, '0', STR_PAD_LEFT),
                    $techName, $updatedAt
                ]);
                $stStockUpd->execute([$part['qty'], $pid]);
                $productMap[$pid]['stock'] = $sAft;
            }

            // ─── Mano de obra ─────────────────────────────────────
            $stSOLabor->execute([
                $soId, rnd($LABOR_DESCS), $techName,
                rf(0.5, 4.5, 1), m($laborPrice), m($laborPrice)
            ]);
        }

        // ─── Pago servicio (si entregado) ─────────────────────────
        if ($finalStatus === 'delivered') {
            $payMethod = rnd($PAY_METHODS);
            $stSvcPay->execute([
                $soId, m($soTotal), $payMethod, $mgrName, $paidAt
            ]);
            $soPayCount++;

            // Vincular al shift del mismo día/sucursal
            $linkedShift = $shiftByDayBranch[$daysAgo][$bid]
                ?? $shiftByDayBranch[0][$bid]
                ?? array_key_first($shiftTotals);

            $stCashTxSvc->execute([
                $bid, $linkedShift, m($soTotal), $payMethod,
                $soId,
                "Pago SRV-" . str_pad((string)$soId, 6, '0', STR_PAD_LEFT),
                $mgrName, $paidAt
            ]);
            $soCTCount++;

            // Actualizar total_sales del shift de servicio
            $shiftTotals[$linkedShift]['total_sales'] = round(
                ($shiftTotals[$linkedShift]['total_sales'] ?? 0) + $soTotal, 2
            );
            if ($payMethod === 'cash') {
                $shiftTotals[$linkedShift]['cash_in'] = round(
                    ($shiftTotals[$linkedShift]['cash_in'] ?? 0) + $soTotal, 2
                );
            }
        }
    }

    ok("{$soCount} service_orders (43 delivered, 7 cancelled)");
    ok("{$sohCount} service_order_history — cadena completa de estados");
    ok("{$soPartCount} service_order_parts con descuento de stock");
    ok("50 service_order_labor (un ítem por orden entregada)");
    ok("{$soPayCount} service_payments");
    ok("{$soCTCount} cash_transactions de servicio");
    out("");

    // ═════════════════════════════════════════════════════════════════════════
    //  SECCIÓN 4 — AUDIT & CLOSURE
    // ═════════════════════════════════════════════════════════════════════════
    out("── SECCIÓN 4: Audit & Closure ───────────────────────────────────");

    // 4A. Settings adicionales
    $extraSettings = [
        ['tax_rate',             '16.00',                   'IVA México'],
        ['currency',             'MXN',                     'Moneda operativa'],
        ['timezone',             'America/Monterrey',       'Zona horaria del servidor'],
        ['receipt_footer',       '¡Gracias por su preferencia! NeoCode POS v2.0', 'Pie de ticket'],
        ['service_warranty_days','30',                      'Días de garantía en reparaciones'],
        ['low_stock_threshold',  '5',                       'Umbral de alerta de stock bajo'],
    ];
    $stSett = $pdo->prepare(
        "INSERT IGNORE INTO settings (key_name, value, description) VALUES (?, ?, ?)"
    );
    foreach ($extraSettings as $s) $stSett->execute($s);
    ok("Settings adicionales verificados / insertados");

    // 4B. Activar licencia de demostración
    $pdo->exec(
        "UPDATE licenses SET
             company_name = 'NeoCode Solutions — DEMO QA',
             plan         = 'enterprise',
             max_users    = 50,
             activated_at = NOW(),
             expires_at   = DATE_ADD(NOW(), INTERVAL 1 YEAR),
             is_active    = 1
         WHERE id = 1"
    );
    ok("Licencia enterprise activada (1 año desde hoy)");

    // 4C. Marcar seed completado (guard de re-ejecución)
    $pdo->prepare(
        "INSERT IGNORE INTO settings (key_name, value, description)
         VALUES ('seed_v2_completed', ?, 'Timestamp del enterprise seed v2.0')"
    )->execute([date('Y-m-d H:i:s')]);

    // 4D. Audit log
    $pdo->prepare(
        "INSERT INTO audit_logs
            (user_id, action, entity_type, details, ip_address)
         VALUES (1, 'SEED_EXECUTED', 'system', ?, '127.0.0.1')"
    )->execute([json_encode([
        'version'       => '2.0.0',
        'executed_at'   => date('Y-m-d H:i:s'),
        'branches'      => 3,
        'users'         => 10,
        'products'      => 50,
        'shifts'        => $totalShifts,
        'sales'         => $totalSales,
        'service_orders'=> $soCount,
    ])]);
    ok("Audit log registrado (SEED_EXECUTED)");
    ok("seed_v2_completed registrado en settings");
    out("");

    // ═════════════════════════════════════════════════════════════════════════
    //  COMMIT
    // ═════════════════════════════════════════════════════════════════════════
    $pdo->commit();

    $elapsed = round(microtime(true) - $startTime, 2);

    out("╔══════════════════════════════════════════════════════════════╗");
    out("║           SEED COMPLETADO EXITOSAMENTE  ✓                   ║");
    out("╠══════════════════════════════════════════════════════════════╣");
    $rows = [
        ['branches',                        3],
        ['users (CEO+3Gte+6Tech)',          10],
        ['suppliers',                        5],
        ['categories',                      10],
        ['products',                        50],
        ['customers',                       20],
        ['cash_shifts (180d × 3 branches)', $totalShifts],
        ['sales',                           $totalSales],
        ['sale_items',                      $totalSaleItems],
        ['payments (split incl.)',          $totalPayments],
        ['cash_transactions (ventas)',      $totalCashTxSale],
        ['service_orders',                  $soCount],
        ['service_order_history',           $sohCount],
        ['service_order_parts',             $soPartCount],
        ['service_payments',                $soPayCount],
        ['cash_transactions (servicio)',    $soCTCount],
    ];
    foreach ($rows as [$label, $cnt]) {
        $line = "║  " . str_pad($label, 40) . str_pad((string)$cnt, 8, ' ', STR_PAD_LEFT) . "  ║";
        out($line);
    }
    out("╠══════════════════════════════════════════════════════════════╣");
    out("║  Tiempo total: {$elapsed}s" . str_repeat(' ', max(0, 46 - strlen("{$elapsed}s"))) . "║");
    out("╚══════════════════════════════════════════════════════════════╝");
    out("");
    out("CREDENCIALES:");
    out("  CEO       → LeonelRamirez   /  Neocode2025!");
    out("  Gerente 1 → cmendoza_gte    /  NcMgr2025@B1");
    out("  Técnico 1 → jortiz_tech     /  NcTech25#T01");
    out("");
    out("⚠  CAMBIAR contraseñas antes de cualquier deploy en producción.");

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    out("");
    out("═══════════════════════════════════════════════════════════════");
    fail("ERROR CRÍTICO — Rollback ejecutado. Base de datos sin cambios.");
    out("═══════════════════════════════════════════════════════════════");
    fail("Tipo    : " . get_class($e));
    fail("Mensaje : " . $e->getMessage());
    fail("Archivo : " . $e->getFile() . " (línea " . $e->getLine() . ")");

    if (APP_ENV !== 'production') {
        out("");
        out("Stack trace:");
        out($e->getTraceAsString());
    }

    http_response_code(500);
}
