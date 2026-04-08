<?php
declare(strict_types=1);

$localConfigPath = __DIR__ . DIRECTORY_SEPARATOR . 'config.php';
if (is_file($localConfigPath)) {
    require $localConfigPath;
}

$reqPath = parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
if (is_string($reqPath) && $reqPath !== '' && $reqPath !== '/' && !str_contains($reqPath, '..')) {
    $filePath = __DIR__ . $reqPath;
    if (is_file($filePath)) {
        $ext = strtolower((string)pathinfo($filePath, PATHINFO_EXTENSION));
        $contentTypes = [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'ico' => 'image/x-icon',
            'webmanifest' => 'application/manifest+json',
            'js' => 'application/javascript; charset=utf-8',
            'css' => 'text/css; charset=utf-8',
        ];
        if (isset($contentTypes[$ext])) {
            header('Content-Type: ' . $contentTypes[$ext]);
            header('Cache-Control: public, max-age=604800');
            readfile($filePath);
            exit;
        }
    }
}

$sessionDir = __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'sessions';
if (!is_dir($sessionDir)) {
    mkdir($sessionDir, 0777, true);
}
ini_set('session.save_path', $sessionDir);
session_start();

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function base_path(string $relative): string
{
    return rtrim(__DIR__, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . ltrim($relative, DIRECTORY_SEPARATOR);
}

function ensure_dir(string $dir): void
{
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
}

function config(string $key): string
{
    static $cfg = null;
    if ($cfg === null) {
        $get = static function (string $envKey, string $default = ''): string {
            $v = getenv($envKey);
            return $v === false ? $default : (string)$v;
        };
        $cfg = [
            'db_driver' => defined('DB_DRIVER') ? (string)constant('DB_DRIVER') : ($get('DB_DRIVER', 'sqlite') ?: 'sqlite'),
            'mysql_host' => defined('MYSQL_HOST') ? (string)constant('MYSQL_HOST') : ($get('MYSQL_HOST', 'localhost') ?: 'localhost'),
            'mysql_db' => defined('MYSQL_DB') ? (string)constant('MYSQL_DB') : $get('MYSQL_DB', ''),
            'mysql_user' => defined('MYSQL_USER') ? (string)constant('MYSQL_USER') : $get('MYSQL_USER', ''),
            'mysql_pass' => defined('MYSQL_PASS') ? (string)constant('MYSQL_PASS') : $get('MYSQL_PASS', ''),
        ];
    }
    return (string)($cfg[$key] ?? '');
}

function has_column(PDO $pdo, string $driver, string $table, string $column): bool
{
    if ($driver === 'mysql') {
        $stmt = $pdo->prepare('SHOW COLUMNS FROM `' . str_replace('`', '``', $table) . '` LIKE :c');
        $stmt->execute([':c' => $column]);
        return (bool)$stmt->fetch();
    }
    $stmt = $pdo->query('PRAGMA table_info(' . $table . ')');
    foreach ($stmt->fetchAll() as $r) {
        if (($r['name'] ?? null) === $column) {
            return true;
        }
    }
    return false;
}

function ensure_column(PDO $pdo, string $driver, string $table, string $column, string $alterSql): void
{
    if (has_column($pdo, $driver, $table, $column)) {
        return;
    }
    $pdo->exec($alterSql);
}

function ensure_schema(PDO $pdo, string $driver): void
{
    if ($driver === 'mysql') {
        $pdo->exec('SET sql_mode = CONCAT(@@sql_mode, \',STRICT_TRANS_TABLES\')');

        $pdo->exec('CREATE TABLE IF NOT EXISTS users (
            id INT AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(120) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            role VARCHAR(10) NOT NULL,
            is_active TINYINT NOT NULL DEFAULT 1,
            created_at VARCHAR(40) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        $pdo->exec('CREATE TABLE IF NOT EXISTS sellers (
            id INT AUTO_INCREMENT PRIMARY KEY,
            full_name VARCHAR(200) NOT NULL,
            phone VARCHAR(50),
            id_type VARCHAR(50),
            id_last4 VARCHAR(4),
            created_at VARCHAR(40) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        $pdo->exec('CREATE TABLE IF NOT EXISTS devices (
            id INT AUTO_INCREMENT PRIMARY KEY,
            imei_primary VARCHAR(32) NOT NULL UNIQUE,
            imei_secondary VARCHAR(32),
            brand VARCHAR(120),
            model VARCHAR(120),
            variant VARCHAR(120),
            condition_grade VARCHAR(2) NOT NULL,
            status VARCHAR(20) NOT NULL,
            notes TEXT,
            is_archived TINYINT NOT NULL DEFAULT 0,
            archived_at VARCHAR(40) NULL,
            archived_by_user_id INT NULL,
            created_at VARCHAR(40) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        $pdo->exec('CREATE TABLE IF NOT EXISTS purchases (
            id INT AUTO_INCREMENT PRIMARY KEY,
            device_id INT NOT NULL,
            seller_id INT NOT NULL,
            purchase_price DECIMAL(12,2) NOT NULL,
            target_selling_price DECIMAL(12,2) NULL,
            purchased_at VARCHAR(40) NOT NULL,
            created_by_user_id INT NOT NULL,
            approval_status VARCHAR(10) NOT NULL DEFAULT \'APPROVED\',
            approved_by_user_id INT NULL,
            approved_at VARCHAR(40) NULL,
            rejection_reason TEXT NULL,
            is_archived TINYINT NOT NULL DEFAULT 0,
            archived_at VARCHAR(40) NULL,
            archived_by_user_id INT NULL,
            CONSTRAINT fk_purchases_device FOREIGN KEY (device_id) REFERENCES devices(id),
            CONSTRAINT fk_purchases_seller FOREIGN KEY (seller_id) REFERENCES sellers(id),
            CONSTRAINT fk_purchases_user FOREIGN KEY (created_by_user_id) REFERENCES users(id),
            CONSTRAINT fk_purchases_approver FOREIGN KEY (approved_by_user_id) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        $pdo->exec('CREATE TABLE IF NOT EXISTS attachments (
            id INT AUTO_INCREMENT PRIMARY KEY,
            entity_type VARCHAR(20) NOT NULL,
            entity_id INT NOT NULL,
            kind VARCHAR(50) NOT NULL,
            path VARCHAR(255) NOT NULL,
            is_archived TINYINT NOT NULL DEFAULT 0,
            archived_at VARCHAR(40) NULL,
            archived_by_user_id INT NULL,
            created_at VARCHAR(40) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        $pdo->exec('CREATE TABLE IF NOT EXISTS cost_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            device_id INT NOT NULL,
            type VARCHAR(30) NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            notes VARCHAR(255),
            created_at VARCHAR(40) NOT NULL,
            created_by_user_id INT NOT NULL,
            CONSTRAINT fk_cost_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE,
            CONSTRAINT fk_cost_user FOREIGN KEY (created_by_user_id) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        $pdo->exec('CREATE TABLE IF NOT EXISTS sales (
            id INT AUTO_INCREMENT PRIMARY KEY,
            device_id INT NOT NULL UNIQUE,
            customer_id INT NULL,
            customer_name VARCHAR(200),
            customer_phone VARCHAR(50),
            selling_price DECIMAL(12,2) NOT NULL,
            discount_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
            points_redeemed_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
            referral_code_used VARCHAR(40) NULL,
            referral_referrer_customer_id INT NULL,
            warranty_text TEXT,
            sold_at VARCHAR(40) NOT NULL,
            created_by_user_id INT NOT NULL,
            is_archived TINYINT NOT NULL DEFAULT 0,
            archived_at VARCHAR(40) NULL,
            archived_by_user_id INT NULL,
            CONSTRAINT fk_sales_device FOREIGN KEY (device_id) REFERENCES devices(id),
            CONSTRAINT fk_sales_user FOREIGN KEY (created_by_user_id) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        $pdo->exec('CREATE TABLE IF NOT EXISTS customers (
            id INT AUTO_INCREMENT PRIMARY KEY,
            phone VARCHAR(30) NOT NULL UNIQUE,
            name VARCHAR(200) NULL,
            notes TEXT NULL,
            is_blacklisted TINYINT NOT NULL DEFAULT 0,
            blacklist_reason TEXT NULL,
            created_at VARCHAR(40) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        $pdo->exec('CREATE TABLE IF NOT EXISTS sale_payments (
            id INT AUTO_INCREMENT PRIMARY KEY,
            sale_id INT NOT NULL,
            type VARCHAR(10) NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            method VARCHAR(20) NOT NULL,
            reference VARCHAR(120) NULL,
            received_at VARCHAR(40) NOT NULL,
            created_by_user_id INT NOT NULL,
            CONSTRAINT fk_pay_sale FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE CASCADE,
            CONSTRAINT fk_pay_user FOREIGN KEY (created_by_user_id) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        $pdo->exec('CREATE TABLE IF NOT EXISTS referral_codes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            customer_id INT NOT NULL UNIQUE,
            code VARCHAR(40) NOT NULL UNIQUE,
            is_active TINYINT NOT NULL DEFAULT 1,
            created_at VARCHAR(40) NOT NULL,
            CONSTRAINT fk_refcode_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        $pdo->exec('CREATE TABLE IF NOT EXISTS customer_points (
            id INT AUTO_INCREMENT PRIMARY KEY,
            customer_id INT NOT NULL,
            points INT NOT NULL,
            type VARCHAR(10) NOT NULL,
            sale_id INT NULL,
            note VARCHAR(255) NULL,
            expires_at VARCHAR(40) NULL,
            created_at VARCHAR(40) NOT NULL,
            created_by_user_id INT NULL,
            CONSTRAINT fk_points_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
            CONSTRAINT fk_points_sale FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE SET NULL,
            CONSTRAINT fk_points_user FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        $pdo->exec('CREATE TABLE IF NOT EXISTS referral_rewards (
            id INT AUTO_INCREMENT PRIMARY KEY,
            sale_id INT NOT NULL UNIQUE,
            buyer_customer_id INT NOT NULL,
            referrer_customer_id INT NOT NULL,
            code VARCHAR(40) NOT NULL,
            points INT NOT NULL,
            status VARCHAR(20) NOT NULL,
            available_at VARCHAR(40) NOT NULL,
            created_at VARCHAR(40) NOT NULL,
            processed_at VARCHAR(40) NULL,
            CONSTRAINT fk_reward_sale FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE CASCADE,
            CONSTRAINT fk_reward_buyer FOREIGN KEY (buyer_customer_id) REFERENCES customers(id) ON DELETE CASCADE,
            CONSTRAINT fk_reward_referrer FOREIGN KEY (referrer_customer_id) REFERENCES customers(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        $pdo->exec('CREATE TABLE IF NOT EXISTS inquiries (
            id INT AUTO_INCREMENT PRIMARY KEY,
            customer_id INT NULL,
            customer_phone VARCHAR(30) NULL,
            customer_name VARCHAR(200) NULL,
            item_type VARCHAR(20) NOT NULL,
            item_desc VARCHAR(255) NOT NULL,
            notes TEXT NULL,
            status VARCHAR(20) NOT NULL,
            created_at VARCHAR(40) NOT NULL,
            created_by_user_id INT NOT NULL,
            closed_at VARCHAR(40) NULL,
            CONSTRAINT fk_inq_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL,
            CONSTRAINT fk_inq_user FOREIGN KEY (created_by_user_id) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        $pdo->exec('CREATE TABLE IF NOT EXISTS audit_logs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            actor_user_id INT NULL,
            action VARCHAR(80) NOT NULL,
            entity_type VARCHAR(30),
            entity_id INT,
            payload_json TEXT,
            created_at VARCHAR(40) NOT NULL,
            CONSTRAINT fk_audit_user FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        $pdo->exec('CREATE TABLE IF NOT EXISTS phone_catalog (
            id INT AUTO_INCREMENT PRIMARY KEY,
            brand VARCHAR(120) NOT NULL,
            model VARCHAR(120) NOT NULL,
            created_at VARCHAR(40) NOT NULL,
            UNIQUE KEY uniq_brand_model (brand, model)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        $pdo->exec('CREATE TABLE IF NOT EXISTS app_settings (
            `key` VARCHAR(80) NOT NULL PRIMARY KEY,
            `value` VARCHAR(200) NOT NULL,
            updated_at VARCHAR(40) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        ensure_column($pdo, $driver, 'users', 'is_active', 'ALTER TABLE users ADD COLUMN is_active TINYINT NOT NULL DEFAULT 1');
        ensure_column($pdo, $driver, 'purchases', 'approval_status', 'ALTER TABLE purchases ADD COLUMN approval_status VARCHAR(10) NOT NULL DEFAULT \'APPROVED\'');
        ensure_column($pdo, $driver, 'purchases', 'approved_by_user_id', 'ALTER TABLE purchases ADD COLUMN approved_by_user_id INT NULL');
        ensure_column($pdo, $driver, 'purchases', 'approved_at', 'ALTER TABLE purchases ADD COLUMN approved_at VARCHAR(40) NULL');
        ensure_column($pdo, $driver, 'purchases', 'rejection_reason', 'ALTER TABLE purchases ADD COLUMN rejection_reason TEXT NULL');
        ensure_column($pdo, $driver, 'sales', 'customer_id', 'ALTER TABLE sales ADD COLUMN customer_id INT NULL');
        ensure_column($pdo, $driver, 'sales', 'points_redeemed_amount', 'ALTER TABLE sales ADD COLUMN points_redeemed_amount DECIMAL(12,2) NOT NULL DEFAULT 0');
        ensure_column($pdo, $driver, 'sales', 'referral_code_used', 'ALTER TABLE sales ADD COLUMN referral_code_used VARCHAR(40) NULL');
        ensure_column($pdo, $driver, 'sales', 'referral_referrer_customer_id', 'ALTER TABLE sales ADD COLUMN referral_referrer_customer_id INT NULL');
        ensure_column($pdo, $driver, 'customers', 'notes', 'ALTER TABLE customers ADD COLUMN notes TEXT NULL');
        ensure_column($pdo, $driver, 'customers', 'is_blacklisted', 'ALTER TABLE customers ADD COLUMN is_blacklisted TINYINT NOT NULL DEFAULT 0');
        ensure_column($pdo, $driver, 'customers', 'blacklist_reason', 'ALTER TABLE customers ADD COLUMN blacklist_reason TEXT NULL');
        ensure_column($pdo, $driver, 'customer_points', 'expires_at', 'ALTER TABLE customer_points ADD COLUMN expires_at VARCHAR(40) NULL');
        ensure_column($pdo, $driver, 'attachments', 'is_archived', 'ALTER TABLE attachments ADD COLUMN is_archived TINYINT NOT NULL DEFAULT 0');
        ensure_column($pdo, $driver, 'attachments', 'archived_at', 'ALTER TABLE attachments ADD COLUMN archived_at VARCHAR(40) NULL');
        ensure_column($pdo, $driver, 'attachments', 'archived_by_user_id', 'ALTER TABLE attachments ADD COLUMN archived_by_user_id INT NULL');
        ensure_column($pdo, $driver, 'devices', 'is_archived', 'ALTER TABLE devices ADD COLUMN is_archived TINYINT NOT NULL DEFAULT 0');
        ensure_column($pdo, $driver, 'devices', 'archived_at', 'ALTER TABLE devices ADD COLUMN archived_at VARCHAR(40) NULL');
        ensure_column($pdo, $driver, 'devices', 'archived_by_user_id', 'ALTER TABLE devices ADD COLUMN archived_by_user_id INT NULL');
        ensure_column($pdo, $driver, 'purchases', 'is_archived', 'ALTER TABLE purchases ADD COLUMN is_archived TINYINT NOT NULL DEFAULT 0');
        ensure_column($pdo, $driver, 'purchases', 'archived_at', 'ALTER TABLE purchases ADD COLUMN archived_at VARCHAR(40) NULL');
        ensure_column($pdo, $driver, 'purchases', 'archived_by_user_id', 'ALTER TABLE purchases ADD COLUMN archived_by_user_id INT NULL');
        ensure_column($pdo, $driver, 'sales', 'is_archived', 'ALTER TABLE sales ADD COLUMN is_archived TINYINT NOT NULL DEFAULT 0');
        ensure_column($pdo, $driver, 'sales', 'archived_at', 'ALTER TABLE sales ADD COLUMN archived_at VARCHAR(40) NULL');
        ensure_column($pdo, $driver, 'sales', 'archived_by_user_id', 'ALTER TABLE sales ADD COLUMN archived_by_user_id INT NULL');
    } else {
        $pdo->exec('PRAGMA foreign_keys = ON');

        $pdo->exec('CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL,
            role TEXT NOT NULL CHECK(role IN (\'OWNER\', \'STAFF\')),
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS sellers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            full_name TEXT NOT NULL,
            phone TEXT,
            id_type TEXT,
            id_last4 TEXT,
            created_at TEXT NOT NULL
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS devices (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            imei_primary TEXT NOT NULL UNIQUE,
            imei_secondary TEXT,
            brand TEXT,
            model TEXT,
            variant TEXT,
            condition_grade TEXT NOT NULL CHECK(condition_grade IN (\'S\', \'A\', \'B\', \'C\')),
            status TEXT NOT NULL CHECK(status IN (\'IN_STOCK\', \'UNDER_REPAIR\', \'RESERVED\', \'SOLD\')),
            notes TEXT,
            is_archived INTEGER NOT NULL DEFAULT 0,
            archived_at TEXT,
            archived_by_user_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
            created_at TEXT NOT NULL
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS purchases (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            device_id INTEGER NOT NULL REFERENCES devices(id) ON DELETE RESTRICT,
            seller_id INTEGER NOT NULL REFERENCES sellers(id) ON DELETE RESTRICT,
            purchase_price REAL NOT NULL,
            target_selling_price REAL,
            purchased_at TEXT NOT NULL,
            created_by_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
            approval_status TEXT NOT NULL DEFAULT \'APPROVED\',
            approved_by_user_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
            approved_at TEXT,
            rejection_reason TEXT,
            is_archived INTEGER NOT NULL DEFAULT 0,
            archived_at TEXT,
            archived_by_user_id INTEGER REFERENCES users(id) ON DELETE SET NULL
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS attachments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            entity_type TEXT NOT NULL CHECK(entity_type IN (\'SELLER\', \'DEVICE\')),
            entity_id INTEGER NOT NULL,
            kind TEXT NOT NULL,
            path TEXT NOT NULL,
            is_archived INTEGER NOT NULL DEFAULT 0,
            archived_at TEXT,
            archived_by_user_id INTEGER,
            created_at TEXT NOT NULL
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS cost_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            device_id INTEGER NOT NULL REFERENCES devices(id) ON DELETE CASCADE,
            type TEXT NOT NULL,
            amount REAL NOT NULL,
            notes TEXT,
            created_at TEXT NOT NULL,
            created_by_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE RESTRICT
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS sales (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            device_id INTEGER NOT NULL UNIQUE REFERENCES devices(id) ON DELETE RESTRICT,
            customer_id INTEGER,
            customer_name TEXT,
            customer_phone TEXT,
            selling_price REAL NOT NULL,
            discount_amount REAL NOT NULL DEFAULT 0,
            points_redeemed_amount REAL NOT NULL DEFAULT 0,
            referral_code_used TEXT,
            referral_referrer_customer_id INTEGER,
            warranty_text TEXT,
            sold_at TEXT NOT NULL,
            created_by_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
            is_archived INTEGER NOT NULL DEFAULT 0,
            archived_at TEXT,
            archived_by_user_id INTEGER REFERENCES users(id) ON DELETE SET NULL
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS customers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            phone TEXT NOT NULL UNIQUE,
            name TEXT,
            notes TEXT,
            is_blacklisted INTEGER NOT NULL DEFAULT 0,
            blacklist_reason TEXT,
            created_at TEXT NOT NULL
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS sale_payments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            sale_id INTEGER NOT NULL REFERENCES sales(id) ON DELETE CASCADE,
            type TEXT NOT NULL,
            amount REAL NOT NULL,
            method TEXT NOT NULL,
            reference TEXT,
            received_at TEXT NOT NULL,
            created_by_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE RESTRICT
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS referral_codes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL UNIQUE REFERENCES customers(id) ON DELETE CASCADE,
            code TEXT NOT NULL UNIQUE,
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS customer_points (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            points INTEGER NOT NULL,
            type TEXT NOT NULL,
            sale_id INTEGER REFERENCES sales(id) ON DELETE SET NULL,
            note TEXT,
            expires_at TEXT,
            created_at TEXT NOT NULL,
            created_by_user_id INTEGER REFERENCES users(id) ON DELETE SET NULL
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS referral_rewards (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            sale_id INTEGER NOT NULL UNIQUE REFERENCES sales(id) ON DELETE CASCADE,
            buyer_customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            referrer_customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            code TEXT NOT NULL,
            points INTEGER NOT NULL,
            status TEXT NOT NULL,
            available_at TEXT NOT NULL,
            created_at TEXT NOT NULL,
            processed_at TEXT
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS inquiries (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER REFERENCES customers(id) ON DELETE SET NULL,
            customer_phone TEXT,
            customer_name TEXT,
            item_type TEXT NOT NULL,
            item_desc TEXT NOT NULL,
            notes TEXT,
            status TEXT NOT NULL,
            created_at TEXT NOT NULL,
            created_by_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
            closed_at TEXT
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS audit_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            actor_user_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
            action TEXT NOT NULL,
            entity_type TEXT,
            entity_id INTEGER,
            payload_json TEXT,
            created_at TEXT NOT NULL
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS phone_catalog (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            brand TEXT NOT NULL,
            model TEXT NOT NULL,
            created_at TEXT NOT NULL,
            UNIQUE(brand, model)
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS app_settings (
            key TEXT PRIMARY KEY,
            value TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )');

        ensure_column($pdo, $driver, 'users', 'is_active', 'ALTER TABLE users ADD COLUMN is_active INTEGER NOT NULL DEFAULT 1');
        ensure_column($pdo, $driver, 'purchases', 'approval_status', 'ALTER TABLE purchases ADD COLUMN approval_status TEXT NOT NULL DEFAULT \'APPROVED\'');
        ensure_column($pdo, $driver, 'purchases', 'approved_by_user_id', 'ALTER TABLE purchases ADD COLUMN approved_by_user_id INTEGER REFERENCES users(id) ON DELETE SET NULL');
        ensure_column($pdo, $driver, 'purchases', 'approved_at', 'ALTER TABLE purchases ADD COLUMN approved_at TEXT');
        ensure_column($pdo, $driver, 'purchases', 'rejection_reason', 'ALTER TABLE purchases ADD COLUMN rejection_reason TEXT');
        ensure_column($pdo, $driver, 'sales', 'customer_id', 'ALTER TABLE sales ADD COLUMN customer_id INTEGER');
        ensure_column($pdo, $driver, 'sales', 'points_redeemed_amount', 'ALTER TABLE sales ADD COLUMN points_redeemed_amount REAL NOT NULL DEFAULT 0');
        ensure_column($pdo, $driver, 'sales', 'referral_code_used', 'ALTER TABLE sales ADD COLUMN referral_code_used TEXT');
        ensure_column($pdo, $driver, 'sales', 'referral_referrer_customer_id', 'ALTER TABLE sales ADD COLUMN referral_referrer_customer_id INTEGER');
        ensure_column($pdo, $driver, 'customers', 'notes', 'ALTER TABLE customers ADD COLUMN notes TEXT');
        ensure_column($pdo, $driver, 'customers', 'is_blacklisted', 'ALTER TABLE customers ADD COLUMN is_blacklisted INTEGER NOT NULL DEFAULT 0');
        ensure_column($pdo, $driver, 'customers', 'blacklist_reason', 'ALTER TABLE customers ADD COLUMN blacklist_reason TEXT');
        ensure_column($pdo, $driver, 'customer_points', 'expires_at', 'ALTER TABLE customer_points ADD COLUMN expires_at TEXT');
        ensure_column($pdo, $driver, 'attachments', 'is_archived', 'ALTER TABLE attachments ADD COLUMN is_archived INTEGER NOT NULL DEFAULT 0');
        ensure_column($pdo, $driver, 'attachments', 'archived_at', 'ALTER TABLE attachments ADD COLUMN archived_at TEXT');
        ensure_column($pdo, $driver, 'attachments', 'archived_by_user_id', 'ALTER TABLE attachments ADD COLUMN archived_by_user_id INTEGER');
        ensure_column($pdo, $driver, 'devices', 'is_archived', 'ALTER TABLE devices ADD COLUMN is_archived INTEGER NOT NULL DEFAULT 0');
        ensure_column($pdo, $driver, 'devices', 'archived_at', 'ALTER TABLE devices ADD COLUMN archived_at TEXT');
        ensure_column($pdo, $driver, 'devices', 'archived_by_user_id', 'ALTER TABLE devices ADD COLUMN archived_by_user_id INTEGER');
        ensure_column($pdo, $driver, 'purchases', 'is_archived', 'ALTER TABLE purchases ADD COLUMN is_archived INTEGER NOT NULL DEFAULT 0');
        ensure_column($pdo, $driver, 'purchases', 'archived_at', 'ALTER TABLE purchases ADD COLUMN archived_at TEXT');
        ensure_column($pdo, $driver, 'purchases', 'archived_by_user_id', 'ALTER TABLE purchases ADD COLUMN archived_by_user_id INTEGER');
        ensure_column($pdo, $driver, 'sales', 'is_archived', 'ALTER TABLE sales ADD COLUMN is_archived INTEGER NOT NULL DEFAULT 0');
        ensure_column($pdo, $driver, 'sales', 'archived_at', 'ALTER TABLE sales ADD COLUMN archived_at TEXT');
        ensure_column($pdo, $driver, 'sales', 'archived_by_user_id', 'ALTER TABLE sales ADD COLUMN archived_by_user_id INTEGER');
    }
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dataDir = base_path('data');
    ensure_dir($dataDir);

    $driver = strtolower(trim(config('db_driver')));
    if ($driver === 'mysql') {
        $dbName = trim(config('mysql_db'));
        $dbUser = trim(config('mysql_user'));
        if ($dbName === '' || $dbUser === '') {
            throw new RuntimeException('MySQL config missing. Set MYSQL_DB and MYSQL_USER env vars (and MYSQL_HOST, MYSQL_PASS if needed).');
        }
        $pdo = new PDO(
            'mysql:host=' . config('mysql_host') . ';dbname=' . $dbName . ';charset=utf8mb4',
            $dbUser,
            config('mysql_pass'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    } else {
        $pdo = new PDO('sqlite:' . base_path('data/app.sqlite'));
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $driver = 'sqlite';
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    ensure_schema($pdo, $driver);

    $catalogCount = (int)$pdo->query('SELECT COUNT(*) AS c FROM phone_catalog')->fetch()['c'];
    if ($catalogCount === 0) {
        $seed = [
            ['Apple', 'iPhone 11'],
            ['Apple', 'iPhone 12'],
            ['Apple', 'iPhone 13'],
            ['Apple', 'iPhone 14'],
            ['Apple', 'iPhone 15'],
            ['Samsung', 'Galaxy S20'],
            ['Samsung', 'Galaxy S21'],
            ['Samsung', 'Galaxy S22'],
            ['Samsung', 'Galaxy S23'],
            ['Samsung', 'Galaxy A52'],
            ['Samsung', 'Galaxy A53'],
            ['Xiaomi', 'Redmi Note 10'],
            ['Xiaomi', 'Redmi Note 11'],
            ['Xiaomi', 'Redmi Note 12'],
            ['OnePlus', 'OnePlus 8'],
            ['OnePlus', 'OnePlus 9'],
            ['OnePlus', 'OnePlus 10'],
            ['Vivo', 'Vivo Y20'],
            ['Vivo', 'Vivo Y21'],
            ['OPPO', 'OPPO A15'],
            ['OPPO', 'OPPO A31'],
            ['Realme', 'Realme 8'],
            ['Realme', 'Realme 9'],
            ['Motorola', 'Moto G40'],
            ['Motorola', 'Moto G60'],
        ];
        $stmt = $pdo->prepare(($driver === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE') . ' INTO phone_catalog (brand, model, created_at) VALUES (:b, :m, :c)');
        $createdAt = now();
        foreach ($seed as $pair) {
            $stmt->execute([':b' => $pair[0], ':m' => $pair[1], ':c' => $createdAt]);
        }
    }

    $defaults = [
        'demand_hot_sold30_min' => '3',
        'demand_warm_sold30_min' => '1',
        'stock_high_instock_min' => '3',
        'aging_warn_days' => '30',
        'aging_risk_days' => '60',
        'aging_bad_days' => '90',
        'slow_mover_risk_days' => '60',
        'referral_earn_rate_bp' => '50',
        'referral_max_redeem_pct' => '5',
        'referral_credit_delay_days' => '3',
    ];
    $insertSql = $driver === 'mysql'
        ? 'INSERT IGNORE INTO app_settings (`key`, `value`, updated_at) VALUES (:k, :v, :t)'
        : 'INSERT OR IGNORE INTO app_settings (key, value, updated_at) VALUES (:k, :v, :t)';
    $stmt = $pdo->prepare($insertSql);
    $t = now();
    foreach ($defaults as $k => $v) {
        $stmt->execute([':k' => $k, ':v' => $v, ':t' => $t]);
    }

    return $pdo;
}

function now(): string
{
    return (new DateTimeImmutable('now'))->format(DateTimeInterface::ATOM);
}

function app_version(): string
{
    return '3.0';
}

function current_user(): ?array
{
    if (!isset($_SESSION['user_id'])) {
        return null;
    }
    $stmt = db()->prepare('SELECT id, username, role, is_active FROM users WHERE id = :id');
    $stmt->execute([':id' => (int)$_SESSION['user_id']]);
    $user = $stmt->fetch();
    if (!is_array($user)) {
        return null;
    }
    if ((int)($user['is_active'] ?? 1) !== 1) {
        unset($_SESSION['user_id']);
        return null;
    }
    return $user;
}

function require_auth(): array
{
    $user = current_user();
    if (!$user) {
        header('Location: ?r=login');
        exit;
    }
    return $user;
}

function is_owner(array $user): bool
{
    return ($user['role'] ?? '') === 'OWNER';
}

function settings_get(string $key, string $default = ''): string
{
    try {
        $stmt = db()->prepare('SELECT value FROM app_settings WHERE key = :k');
        $stmt->execute([':k' => $key]);
        $row = $stmt->fetch();
        if (is_array($row) && array_key_exists('value', $row)) {
            return (string)$row['value'];
        }
    } catch (Throwable $e) {
    }
    return $default;
}

function settings_get_int(string $key, int $default): int
{
    $v = settings_get($key, (string)$default);
    $n = (int)preg_replace('/[^\d\-]+/', '', $v);
    return $n === 0 && trim($v) !== '0' ? $default : $n;
}

function settings_set(string $key, string $value): void
{
    $driver = strtolower(trim(config('db_driver'))) === 'mysql' ? 'mysql' : 'sqlite';
    $sql = $driver === 'mysql'
        ? 'INSERT INTO app_settings (`key`, `value`, updated_at) VALUES (:k, :v, :t) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), updated_at = VALUES(updated_at)'
        : 'INSERT INTO app_settings (key, value, updated_at) VALUES (:k, :v, :t) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at';
    $stmt = db()->prepare($sql);
    $stmt->execute([':k' => $key, ':v' => $value, ':t' => now()]);
}

function customer_points_balance(int $customerId): int
{
    $stmt = db()->prepare('SELECT COALESCE(SUM(
            CASE
                WHEN type = \'EARN\' THEN
                    CASE WHEN expires_at IS NULL OR expires_at >= :now THEN points ELSE 0 END
                ELSE points
            END
        ),0) AS p
        FROM customer_points
        WHERE customer_id = :id');
    $stmt->execute([':id' => $customerId, ':now' => now()]);
    $p = (int)($stmt->fetch()['p'] ?? 0);
    return max(0, $p);
}

function customer_find_or_create_by_phone(string $phone, ?string $name): ?array
{
    $phone = normalize_phone($phone);
    if ($phone === '') {
        return null;
    }
    $stmt = db()->prepare('SELECT id, phone, name, notes, is_blacklisted, blacklist_reason FROM customers WHERE phone = :p');
    $stmt->execute([':p' => $phone]);
    $row = $stmt->fetch();
    if ($row) {
        if ($name !== null && $name !== '' && empty($row['name'])) {
            db()->prepare('UPDATE customers SET name = :n WHERE id = :id')->execute([':n' => $name, ':id' => (int)$row['id']]);
            $row['name'] = $name;
        }
        return $row;
    }

    $driver = strtolower(trim(config('db_driver'))) === 'mysql' ? 'mysql' : 'sqlite';
    $sql = $driver === 'mysql'
        ? 'INSERT IGNORE INTO customers (phone, name, created_at) VALUES (:p, :n, :c)'
        : 'INSERT OR IGNORE INTO customers (phone, name, created_at) VALUES (:p, :n, :c)';
    $stmt = db()->prepare($sql);
    $stmt->execute([':p' => $phone, ':n' => ($name !== null && $name !== '' ? $name : null), ':c' => now()]);
    $stmt = db()->prepare('SELECT id, phone, name, notes, is_blacklisted, blacklist_reason FROM customers WHERE phone = :p');
    $stmt->execute([':p' => $phone]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function whatsapp_customer_url(string $phone, string $message): string
{
    $p = normalize_phone($phone);
    if ($p === '') {
        return '#';
    }
    return 'https://wa.me/91' . rawurlencode($p) . '?text=' . rawurlencode($message);
}

function referral_code_for_customer(int $customerId): ?array
{
    $stmt = db()->prepare('SELECT id, code, is_active FROM referral_codes WHERE customer_id = :id');
    $stmt->execute([':id' => $customerId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function referral_code_lookup(string $code): ?array
{
    $code = strtoupper(trim($code));
    if ($code === '') {
        return null;
    }
    $stmt = db()->prepare('SELECT rc.id, rc.code, rc.is_active, rc.customer_id, c.phone, c.name
                           FROM referral_codes rc
                           JOIN customers c ON c.id = rc.customer_id
                           WHERE rc.code = :c');
    $stmt->execute([':c' => $code]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function referral_generate_code(): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $bytes = random_bytes(6);
    $out = '';
    for ($i = 0; $i < strlen($bytes); $i++) {
        $out .= $alphabet[ord($bytes[$i]) % strlen($alphabet)];
    }
    return 'SM-' . $out;
}

function referral_process_pending_rewards(): void
{
    $cutoff = (new DateTimeImmutable('now'))->format(DateTimeInterface::ATOM);

    $stmt = db()->prepare('SELECT rr.id, rr.sale_id, rr.referrer_customer_id, rr.points
                           FROM referral_rewards rr
                           WHERE rr.status IN (\'PENDING\', \'WAITING_PAYMENT\') AND rr.available_at <= :cut
                           ORDER BY rr.id ASC
                           LIMIT 25');
    $stmt->execute([':cut' => $cutoff]);
    $rows = $stmt->fetchAll();
    if (!$rows) {
        return;
    }

    foreach ($rows as $r) {
        $saleId = (int)$r['sale_id'];
        $stmt2 = db()->prepare('SELECT (selling_price - discount_amount - points_redeemed_amount) AS total
                                FROM sales WHERE id = :id');
        $stmt2->execute([':id' => $saleId]);
        $s = $stmt2->fetch();
        if (!$s) {
            db()->prepare('UPDATE referral_rewards SET status = \'CANCELLED\', processed_at = :t WHERE id = :id')->execute([':t' => now(), ':id' => (int)$r['id']]);
            continue;
        }
        $total = (float)$s['total'];
        $stmt2 = db()->prepare('SELECT COALESCE(SUM(CASE WHEN type = \'RECEIVED\' THEN amount ELSE -amount END),0) AS paid
                                FROM sale_payments WHERE sale_id = :id');
        $stmt2->execute([':id' => $saleId]);
        $paid = (float)($stmt2->fetch()['paid'] ?? 0);
        if ($paid + 0.001 < $total) {
            db()->prepare('UPDATE referral_rewards SET status = \'WAITING_PAYMENT\' WHERE id = :id')->execute([':id' => (int)$r['id']]);
            continue;
        }

        $expiresAt = (new DateTimeImmutable('now'))->modify('+90 days')->format(DateTimeInterface::ATOM);
        $stmt2 = db()->prepare('INSERT INTO customer_points (customer_id, points, type, sale_id, note, expires_at, created_at, created_by_user_id)
                                VALUES (:cid, :p, :t, :sid, :n, :e, :c, :u)');
        $stmt2->execute([
            ':cid' => (int)$r['referrer_customer_id'],
            ':p' => (int)$r['points'],
            ':t' => 'EARN',
            ':sid' => $saleId,
            ':n' => 'Referral reward',
            ':e' => $expiresAt,
            ':c' => now(),
            ':u' => null,
        ]);
        db()->prepare('UPDATE referral_rewards SET status = \'CREDITED\', processed_at = :t WHERE id = :id')->execute([':t' => now(), ':id' => (int)$r['id']]);
    }
}

function require_owner(array $user): void
{
    if (!is_owner($user)) {
        http_response_code(403);
        echo page('Forbidden', '<p>Owner access required.</p>');
        exit;
    }
}

function audit(?int $actorUserId, string $action, ?string $entityType, ?int $entityId, array $payload = []): void
{
    $stmt = db()->prepare('INSERT INTO audit_logs (actor_user_id, action, entity_type, entity_id, payload_json, created_at) VALUES (:actor, :action, :etype, :eid, :payload, :created)');
    $stmt->execute([
        ':actor' => $actorUserId,
        ':action' => $action,
        ':etype' => $entityType,
        ':eid' => $entityId,
        ':payload' => $payload ? json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
        ':created' => now(),
    ]);
}

function users_count(): int
{
    return (int)db()->query('SELECT COUNT(*) AS c FROM users')->fetch()['c'];
}

function normalize_imei(string $value): string
{
    return preg_replace('/\D+/', '', $value) ?? '';
}

function normalize_phone(string $value): string
{
    $digits = preg_replace('/\D+/', '', $value) ?? '';
    if (str_starts_with($digits, '91') && strlen($digits) > 10) {
        $digits = substr($digits, -10);
    }
    if (strlen($digits) > 10) {
        $digits = substr($digits, -10);
    }
    return $digits;
}

function is_valid_imei(string $digits): bool
{
    if (!preg_match('/^\d{15}$/', $digits)) {
        return false;
    }
    $sum = 0;
    for ($i = 0; $i < 15; $i++) {
        $n = (int)$digits[$i];
        if ($i % 2 === 1) {
            $n *= 2;
            if ($n > 9) {
                $n -= 9;
            }
        }
        $sum += $n;
    }
    return $sum % 10 === 0;
}

function is_windows_os(): bool
{
    return strncasecmp(PHP_OS, 'WIN', 3) === 0;
}

function shell_exec_available(): bool
{
    if (!function_exists('shell_exec')) {
        return false;
    }
    $disabled = (string)ini_get('disable_functions');
    if ($disabled !== '') {
        $list = array_map('trim', explode(',', $disabled));
        if (in_array('shell_exec', $list, true)) {
            return false;
        }
    }
    return true;
}

function tesseract_command(): ?string
{
    if (!shell_exec_available()) {
        return null;
    }
    $cmd = '';
    if (defined('TESSERACT_PATH')) {
        $cmd = trim((string)constant('TESSERACT_PATH'));
    }
    if ($cmd === '') {
        $env = getenv('TESSERACT_PATH');
        $cmd = $env === false ? '' : trim((string)$env);
    }
    if ($cmd === '') {
        $cmd = 'tesseract';
    }
    if (is_file($cmd)) {
        return $cmd;
    }
    $probe = is_windows_os() ? 'where ' : 'command -v ';
    $redirect = is_windows_os() ? ' 2>nul' : ' 2>/dev/null';
    $found = trim((string)@shell_exec($probe . escapeshellarg($cmd) . $redirect));
    return $found !== '' ? $cmd : null;
}

function tesseract_ocr_text(string $imagePath): string
{
    $cmd = tesseract_command();
    if ($cmd === null || !is_file($imagePath)) {
        return '';
    }
    $cmdPath = $cmd;
    if (preg_match('/\s/', $cmdPath) && $cmdPath[0] !== '"') {
        $cmdPath = '"' . $cmdPath . '"';
    }
    $imgArg = escapeshellarg($imagePath);
    $redirect = is_windows_os() ? ' 2>nul' : ' 2>/dev/null';
    $full = $cmdPath . ' ' . $imgArg . ' stdout -l eng --psm 6' . $redirect;
    $out = @shell_exec($full);
    return is_string($out) ? $out : '';
}

function aadhaar_extract_name(string $text): ?string
{
    if ($text === '') {
        return null;
    }
    $lines = preg_split('/\R+/', $text) ?: [];
    foreach ($lines as $line) {
        $orig = trim($line);
        if ($orig === '') {
            continue;
        }
        $lower = strtolower($orig);
        if (preg_match('/\b(government|india|uidai|aadhaar|enrol|enrollment|dob|year|birth|address|male|female|resident|help|download|support|portal|valid|issue|scan|qr|vid|s\/o|d\/o|w\/o)\b/', $lower)) {
            continue;
        }
        if (preg_match('/\d/', $orig)) {
            continue;
        }
        if (preg_match('/name\s*[:\-]?\s*([A-Za-z ]{3,})/i', $orig, $m)) {
            $candidate = trim(preg_replace('/\s{2,}/', ' ', $m[1] ?? ''));
            if ($candidate !== '' && strlen($candidate) <= 60) {
                return $candidate;
            }
        }
        $candidate = preg_replace('/[^A-Za-z ]+/', ' ', $orig);
        $candidate = trim(preg_replace('/\s{2,}/', ' ', $candidate));
        if ($candidate === '' || strlen($candidate) > 60) {
            continue;
        }
        $words = preg_split('/\s+/', $candidate) ?: [];
        if (count($words) >= 2 && count($words) <= 4) {
            return $candidate;
        }
    }
    return null;
}

function aadhaar_extract_last4(string $text): ?string
{
    if ($text === '') {
        return null;
    }
    if (preg_match('/\b(\d{4}\s*\d{4}\s*\d{4})\b/', $text, $m)) {
        $digits = preg_replace('/\D+/', '', $m[1] ?? '');
        if (strlen($digits) === 12) {
            return substr($digits, -4);
        }
    }
    if (preg_match('/\b(\d{12})\b/', $text, $m)) {
        $digits = $m[1] ?? '';
        if (strlen($digits) === 12) {
            return substr($digits, -4);
        }
    }
    return null;
}

function aadhaar_ocr_from_image(string $imagePath): array
{
    $text = tesseract_ocr_text($imagePath);
    if ($text === '') {
        return ['id_type' => null, 'id_last4' => null, 'name' => null];
    }
    $last4 = aadhaar_extract_last4($text);
    if ($last4 === null) {
        return ['id_type' => null, 'id_last4' => null, 'name' => null];
    }
    $name = aadhaar_extract_name($text);
    return ['id_type' => 'AADHAAR', 'id_last4' => $last4, 'name' => $name];
}

function tac_db_paths(): array
{
    $paths = [
        base_path('data/tacdb.sqlite'),
        base_path('data/tacdb.csv'),
        base_path('data/tacdb/tacdb.csv'),
    ];
    return array_values(array_filter($paths, static fn($p) => is_file($p)));
}

function tac_meta_path(): string
{
    return base_path('data/tacdb.meta.json');
}

function tac_meta_read(): array
{
    $path = tac_meta_path();
    if (!is_file($path)) {
        return [];
    }
    $raw = @file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function tac_meta_write(array $meta): void
{
    $path = tac_meta_path();
    @file_put_contents($path, json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function tac_source_label(string $path): string
{
    $meta = tac_meta_read();
    $file = basename($path);
    if (!empty($meta['file']) && (string)$meta['file'] !== $file) {
        $meta = [];
    }
    if (!empty($meta['source_name'])) {
        return (string)$meta['source_name'];
    }
    if (str_ends_with(strtolower($path), '.sqlite')) {
        return 'Local SQLite';
    }
    return 'Local CSV';
}

function tac_source_updated_at(string $path): ?string
{
    $meta = tac_meta_read();
    $file = basename($path);
    if (!empty($meta['file']) && (string)$meta['file'] !== $file) {
        $meta = [];
    }
    if (!empty($meta['updated_at'])) {
        return (string)$meta['updated_at'];
    }
    $mtime = @filemtime($path);
    return $mtime ? date('Y-m-d H:i', $mtime) : null;
}

function tac_detect_delimiter(string $line): string
{
    $c = substr_count($line, ',');
    $s = substr_count($line, ';');
    $t = substr_count($line, "\t");
    if ($t >= $c && $t >= $s) return "\t";
    if ($s >= $c) return ';';
    return ',';
}

function tac_normalize_header(string $value): string
{
    $v = strtolower(trim($value));
    $v = ltrim($v, "\xEF\xBB\xBF");
    return preg_replace('/[^a-z0-9]+/', '', $v);
}

function tac_lookup_in_csv(string $path, string $tac): ?array
{
    static $cache = [];
    $cacheKey = $path . '|' . $tac;
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey] ?: null;
    }
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        $cache[$cacheKey] = null;
        return null;
    }
    $firstLine = fgets($fh);
    if ($firstLine === false) {
        fclose($fh);
        $cache[$cacheKey] = null;
        return null;
    }
    $delimiter = tac_detect_delimiter($firstLine);
    $firstRow = str_getcsv($firstLine, $delimiter);
    $map = ['tac' => -1, 'brand' => -1, 'model' => -1, 'name' => -1];
    $isHeader = false;
    foreach ($firstRow as $i => $h) {
        $norm = tac_normalize_header((string)$h);
        if (in_array($norm, ['tac', 'typeallocationcode', 'typeallocation', 'brand', 'manufacturer', 'vendor', 'company', 'make', 'oem', 'model', 'modelname', 'marketingname', 'name', 'devicename'], true)) {
            $isHeader = true;
        }
        if ($map['tac'] === -1 && in_array($norm, ['tac', 'typeallocationcode', 'typeallocation'], true)) {
            $map['tac'] = $i;
        }
        if ($map['brand'] === -1 && in_array($norm, ['brand', 'manufacturer', 'vendor', 'company', 'make', 'oem'], true)) {
            $map['brand'] = $i;
        }
        if ($map['model'] === -1 && in_array($norm, ['model', 'modelname', 'marketingname'], true)) {
            $map['model'] = $i;
        }
        if ($map['name'] === -1 && in_array($norm, ['name', 'devicename'], true)) {
            $map['name'] = $i;
        }
    }
    if (!$isHeader) {
        $map = ['tac' => 0, 'brand' => 1, 'model' => 2, 'name' => 3];
        $rowTac = isset($firstRow[$map['tac']]) ? preg_replace('/\D+/', '', (string)$firstRow[$map['tac']]) : '';
        if ($rowTac === $tac) {
            $brand = isset($firstRow[$map['brand']]) ? trim((string)$firstRow[$map['brand']]) : '';
            $model = isset($firstRow[$map['model']]) ? trim((string)$firstRow[$map['model']]) : '';
            $name = isset($firstRow[$map['name']]) ? trim((string)$firstRow[$map['name']]) : '';
            $result = [
                'brand' => $brand !== '' ? $brand : null,
                'model' => $model !== '' ? $model : ($name !== '' ? $name : null),
                'source' => 'csv',
            ];
            fclose($fh);
            $cache[$cacheKey] = $result;
            return $result;
        }
    } else {
        if ($map['tac'] === -1) {
            $map['tac'] = 0;
        }
    }

    while (($row = fgetcsv($fh, 0, $delimiter)) !== false) {
        $rowTac = isset($row[$map['tac']]) ? preg_replace('/\D+/', '', (string)$row[$map['tac']]) : '';
        if ($rowTac === $tac) {
            $brand = $map['brand'] >= 0 ? trim((string)($row[$map['brand']] ?? '')) : '';
            $model = $map['model'] >= 0 ? trim((string)($row[$map['model']] ?? '')) : '';
            $name = $map['name'] >= 0 ? trim((string)($row[$map['name']] ?? '')) : '';
            $result = [
                'brand' => $brand !== '' ? $brand : null,
                'model' => $model !== '' ? $model : ($name !== '' ? $name : null),
                'source' => 'csv',
            ];
            fclose($fh);
            $cache[$cacheKey] = $result;
            return $result;
        }
    }
    fclose($fh);
    $cache[$cacheKey] = null;
    return null;
}

function tac_sqlite_ident(string $value): string
{
    return '"' . str_replace('"', '""', $value) . '"';
}

function tac_lookup_in_sqlite(string $path, string $tac): ?array
{
    static $schemaCache = [];
    static $resultCache = [];
    $cacheKey = $path . '|' . $tac;
    if (isset($resultCache[$cacheKey])) {
        return $resultCache[$cacheKey] ?: null;
    }
    if (!isset($schemaCache[$path])) {
        try {
            $pdo = new PDO('sqlite:' . $path);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
            $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll();
            $schemaCache[$path] = null;
            foreach ($tables as $t) {
                $table = (string)($t['name'] ?? '');
                if ($table === '') continue;
                $cols = $pdo->query('PRAGMA table_info(' . tac_sqlite_ident($table) . ')')->fetchAll();
                $map = ['tac' => null, 'brand' => null, 'model' => null, 'name' => null];
                foreach ($cols as $c) {
                    $col = (string)($c['name'] ?? '');
                    $norm = tac_normalize_header($col);
                    if ($map['tac'] === null && in_array($norm, ['tac', 'typeallocationcode', 'typeallocation'], true)) {
                        $map['tac'] = $col;
                    }
                    if ($map['brand'] === null && in_array($norm, ['brand', 'manufacturer', 'vendor', 'company', 'make', 'oem'], true)) {
                        $map['brand'] = $col;
                    }
                    if ($map['model'] === null && in_array($norm, ['model', 'modelname', 'marketingname'], true)) {
                        $map['model'] = $col;
                    }
                    if ($map['name'] === null && in_array($norm, ['name', 'devicename'], true)) {
                        $map['name'] = $col;
                    }
                }
                if ($map['tac'] !== null) {
                    $schemaCache[$path] = ['pdo' => $pdo, 'table' => $table, 'cols' => $map];
                    break;
                }
            }
        } catch (Throwable $e) {
            $schemaCache[$path] = null;
        }
    }
    $schema = $schemaCache[$path] ?? null;
    if (!$schema) {
        $resultCache[$cacheKey] = null;
        return null;
    }
    try {
        $pdo = $schema['pdo'];
        $table = tac_sqlite_ident((string)$schema['table']);
        $colTac = tac_sqlite_ident((string)$schema['cols']['tac']);
        $stmt = $pdo->prepare('SELECT * FROM ' . $table . ' WHERE ' . $colTac . ' = :t LIMIT 1');
        $stmt->execute([':t' => $tac]);
        $row = $stmt->fetch();
        if (!$row) {
            $resultCache[$cacheKey] = null;
            return null;
        }
        $brandCol = $schema['cols']['brand'];
        $modelCol = $schema['cols']['model'];
        $nameCol = $schema['cols']['name'];
        $brand = $brandCol ? trim((string)($row[$brandCol] ?? '')) : '';
        $model = $modelCol ? trim((string)($row[$modelCol] ?? '')) : '';
        $name = $nameCol ? trim((string)($row[$nameCol] ?? '')) : '';
        $result = [
            'brand' => $brand !== '' ? $brand : null,
            'model' => $model !== '' ? $model : ($name !== '' ? $name : null),
            'source' => 'sqlite',
        ];
        $resultCache[$cacheKey] = $result;
        return $result;
    } catch (Throwable $e) {
        $resultCache[$cacheKey] = null;
        return null;
    }
}

function tac_lookup(string $imei): array
{
    $digits = normalize_imei($imei);
    $out = [
        'found' => false,
        'tac' => null,
        'brand' => null,
        'model' => null,
        'available' => false,
        'source' => null,
        'source_label' => null,
        'source_updated_at' => null,
    ];
    if (strlen($digits) < 6) {
        return $out;
    }
    $paths = tac_db_paths();
    if (!$paths) {
        return $out;
    }
    $out['available'] = true;
    $tac8 = strlen($digits) >= 8 ? substr($digits, 0, 8) : '';
    $tac6 = substr($digits, 0, 6);
    foreach ($paths as $path) {
        $isCsv = str_ends_with(strtolower($path), '.csv');
        if ($tac8 !== '') {
            $row = $isCsv ? tac_lookup_in_csv($path, $tac8) : tac_lookup_in_sqlite($path, $tac8);
            if ($row) {
                $out['found'] = true;
                $out['tac'] = $tac8;
                $out['brand'] = $row['brand'] ?? null;
                $out['model'] = $row['model'] ?? null;
                $out['source'] = $row['source'] ?? ($isCsv ? 'csv' : 'sqlite');
                $out['source_label'] = tac_source_label($path);
                $out['source_updated_at'] = tac_source_updated_at($path);
                return $out;
            }
        }
        $row = $isCsv ? tac_lookup_in_csv($path, $tac6) : tac_lookup_in_sqlite($path, $tac6);
        if ($row) {
            $out['found'] = true;
            $out['tac'] = $tac6;
            $out['brand'] = $row['brand'] ?? null;
            $out['model'] = $row['model'] ?? null;
            $out['source'] = $row['source'] ?? ($isCsv ? 'csv' : 'sqlite');
            $out['source_label'] = tac_source_label($path);
            $out['source_updated_at'] = tac_source_updated_at($path);
            return $out;
        }
    }
    return $out;
}

function download_to_path(string $url, string $dest, int $timeoutSeconds = 45): array
{
    $tmp = $dest . '.tmp';
    if (file_exists($tmp)) {
        @unlink($tmp);
    }
    $dir = dirname($dest);
    if (!is_dir($dir) || !is_writable($dir)) {
        return [false, 'Destination directory is not writable.'];
    }

    if (function_exists('curl_init')) {
        $fh = @fopen($tmp, 'wb');
        if (!$fh) {
            return [false, 'Could not create temporary file.'];
        }
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_FILE, $fh);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeoutSeconds);
        curl_setopt($ch, CURLOPT_USERAGENT, 'SatyamMobile-TAC/3.0');
        $ok = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        fclose($fh);
        if (!$ok || $code >= 400) {
            @unlink($tmp);
            return [false, $code ? ('HTTP ' . $code . ($err ? ' - ' . $err : '')) : ($err ?: 'Download failed.')];
        }
    } else {
        $ctx = stream_context_create([
            'http' => [
                'timeout' => $timeoutSeconds,
                'follow_location' => 1,
                'header' => "User-Agent: SatyamMobile-TAC/3.0\r\n",
            ],
            'https' => [
                'timeout' => $timeoutSeconds,
                'follow_location' => 1,
                'header' => "User-Agent: SatyamMobile-TAC/3.0\r\n",
            ],
        ]);
        $data = @file_get_contents($url, false, $ctx);
        if ($data === false || $data === '') {
            return [false, 'Download failed (no data).'];
        }
        if (@file_put_contents($tmp, $data) === false) {
            @unlink($tmp);
            return [false, 'Could not write downloaded file.'];
        }
    }

    if (!@rename($tmp, $dest)) {
        @unlink($tmp);
        return [false, 'Could not save downloaded file.'];
    }
    return [true, ''];
}

function flash_set(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function flash_get(): ?array
{
    if (!isset($_SESSION['flash'])) {
        return null;
    }
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return is_array($flash) ? $flash : null;
}

function redirect(string $to): void
{
    header('Location: ' . $to);
    exit;
}

function page(string $title, string $bodyHtml, array $user = null): string
{
    $flash = flash_get();
    $route = (string)($_GET['r'] ?? '');
    $isOwner = $user ? is_owner($user) : false;
    $appVersion = app_version();
    $cmdkHtml = '';
    $cmdkItems = [];
    $sidebar = '';
    if ($user) {
        $salesLabel = $isOwner ? 'Sales Report' : 'Sales (Invoices)';
        $mainLinks = [
            ['Dashboard', 'dashboard'],
            ['Inventory', 'inventory'],
            [$salesLabel, 'sales'],
            ['Quick Sell', 'quick_sell'],
            ['Buy', 'purchase_new'],
            ['Customers', 'customers'],
            ['Inquiries', 'inquiries'],
        ];
        $ownerLinks = [
            ['Purchase Approvals', 'approvals'],
            ['Payments', 'payments'],
            ['Reports Hub', 'reports'],
            ['Referrals', 'referrals'],
            ['Catalog', 'catalog'],
            ['Users', 'users'],
            ['Export', 'export'],
            ['Data Tools', 'data_tools'],
            ['Settings', 'settings'],
            ['Audit', 'audit'],
        ];

        $items = '';
        foreach ($mainLinks as $l) {
            $active = $route === $l[1] ? ' active' : '';
            $items .= '<a class="nav-item' . $active . '" href="?r=' . h($l[1]) . '">' . h($l[0]) . '</a>';
        }

        if ($isOwner) {
            $ownerItems = '';
            $ownerRoutes = array_map(static fn($x) => (string)$x[1], $ownerLinks);
            $open = in_array($route, $ownerRoutes, true) ? ' open' : '';
            foreach ($ownerLinks as $l) {
                $active = $route === $l[1] ? ' active' : '';
                $ownerItems .= '<a class="nav-item' . $active . '" href="?r=' . h($l[1]) . '">' . h($l[0]) . '</a>';
            }
            $items .= '<details class="nav-group"' . $open . '><summary class="nav-group-title">Owner Tools</summary><div class="nav-group-items">' . $ownerItems . '</div></details>';
        }

        foreach ($mainLinks as $l) {
            $cmdkItems[] = ['title' => (string)$l[0], 'route' => (string)$l[1], 'group' => 'Main'];
        }
        if ($isOwner) {
            foreach ($ownerLinks as $l) {
                $cmdkItems[] = ['title' => (string)$l[0], 'route' => (string)$l[1], 'group' => 'Owner Tools'];
            }
        }

        $sidebar = '<aside class="sidebar noprint" id="sidebar">'
            . '<div class="sidebar-top">'
            . '<div class="sidebar-brand">SATYAM MOBILE</div>'
            . '</div>'
            . '<nav class="sidebar-nav">' . $items . '</nav>'
            . '<div class="sidebar-bottom">'
            . '<div class="small muted">Logged in: ' . h($user['username']) . ' (' . h($user['role']) . ')</div>'
            . '<div class="small muted">Version ' . h($appVersion) . '</div>'
            . '<a class="nav-item logout" href="?r=logout">Logout</a>'
            . '</div>'
            . '</aside>'
            . '<div class="overlay noprint" id="overlay"></div>';

        $cmdkJson = json_encode($cmdkItems, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $cmdkHtml = '<div class="cmdk-overlay noprint" id="cmdk_overlay"></div>
            <div class="cmdk noprint" id="cmdk">
                <div class="cmdk-header">
                    <div class="cmdk-title">Command Center</div>
                    <div class="cmdk-hint"><span class="tag">Ctrl</span><span class="tag">K</span></div>
                </div>
                <input class="cmdk-input" id="cmdk_input" type="text" placeholder="Type to search...">
                <div class="cmdk-list" id="cmdk_list"></div>
            </div>
            <script>window.__cmdkItems = ' . $cmdkJson . ';</script>';
    }

    $flashHtml = '';
    if ($flash) {
        $cls = $flash['type'] === 'error' ? 'flash error' : 'flash ok';
        $flashHtml = '<div class="' . $cls . '">' . h((string)$flash['message']) . '</div>';
    }

    return '<!doctype html><html lang="en"><head>'
        . '<meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="theme-color" content="#1b0f08">'
        . '<meta name="apple-mobile-web-app-capable" content="yes">'
        . '<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">'
        . '<link rel="manifest" href="/manifest.webmanifest">'
        . '<link rel="icon" href="/CODEP.png">'
        . '<link rel="apple-touch-icon" href="/CODEP.png">'
        . '<title>' . h($title) . '</title>'
        . '<style>
            :root { --bg:#0d0a08; --bg2:#1b0f08; --card:#1a120d; --text:#f3eae1; --muted:#c9b3a3; --accent:#ff8a3d; --accent2:#ffb55a; --accent-rgb:255,138,61; --danger:#ff6a6a; --ok:#3ddc97; }
            body { margin:0; font-family:system-ui, -apple-system, Segoe UI, Roboto, Arial; background:
                radial-gradient(1200px 700px at 15% -10%, rgba(255,140,60,0.20), transparent 60%),
                radial-gradient(900px 600px at 90% -20%, rgba(255,95,20,0.18), transparent 55%),
                linear-gradient(180deg, var(--bg2), var(--bg)); color:var(--text); }
            body.menu-open { overflow: hidden; }
            .app { display:flex; min-height: 100vh; }
            .container { max-width: 980px; margin: 0 auto; padding: 18px; }
            .app-main { flex: 1; min-width: 0; }
            .site-header { display:flex; align-items:center; gap: 12px; padding: 12px 18px; background: rgba(255,255,255,0.02); border-bottom: 1px solid rgba(255,255,255,0.08); position: sticky; top: 0; z-index: 5; backdrop-filter: blur(8px); }
            .site-header img { height: 32px; width: auto; object-fit: contain; }
            .site-title { font-weight: 900; letter-spacing: 0.08em; text-transform: uppercase; }
            .menu-btn { display:none; border: 1px solid rgba(255,255,255,0.12); background: rgba(255,255,255,0.04); color: var(--text); border-radius: 10px; padding: 8px 10px; font-weight: 700; cursor:pointer; }
            .sidebar { width: 240px; background: rgba(13,10,8,0.97); border-right: 1px solid rgba(255,255,255,0.10); position: sticky; top: 0; height: 100vh; display:flex; flex-direction: column; backdrop-filter: blur(10px); overflow-y: auto; -webkit-overflow-scrolling: touch; }
            .sidebar-top { padding: 14px 14px 10px; border-bottom: 1px solid rgba(255,255,255,0.06); }
            .sidebar-brand { font-weight: 900; letter-spacing: 0.08em; text-transform: uppercase; font-size: 13px; color: var(--muted); }
            .sidebar-nav { padding: 10px; display:flex; flex-direction: column; gap: 8px; }
            .nav-item { display:block; padding: 10px 12px; border-radius: 12px; color: var(--text); text-decoration:none; border: 1px solid rgba(255,255,255,0.12); background: rgba(255,255,255,0.07); }
            .nav-item:hover { border-color: rgba(var(--accent-rgb),0.55); }
            .nav-item.active { border-color: rgba(var(--accent-rgb),0.75); box-shadow: 0 0 0 3px rgba(var(--accent-rgb),0.16); }
            .nav-item.logout { border-color: rgba(255,106,106,0.35); }
            .nav-group { border: 1px solid rgba(255,255,255,0.12); border-radius: 12px; background: rgba(255,255,255,0.06); overflow: hidden; }
            .nav-group-title { list-style: none; cursor: pointer; padding: 10px 12px; color: var(--accent); font-weight: 900; user-select: none; letter-spacing: 0.06em; text-transform: uppercase; text-shadow: 0 0 10px rgba(var(--accent-rgb),0.45), 0 0 22px rgba(var(--accent-rgb),0.25); }
            .nav-group-title::-webkit-details-marker { display:none; }
            .nav-group-items { padding: 8px; display:flex; flex-direction: column; gap: 8px; }
            .sidebar-bottom { padding: 12px 14px 14px; border-top: 1px solid rgba(255,255,255,0.06); display:flex; flex-direction: column; gap: 10px; }
            .overlay { display:none; position: fixed; inset: 0; background: rgba(0,0,0,0.55); z-index: 40; }
            h1 { font-size: 20px; margin: 14px 0 14px; }
            .card { background: linear-gradient(180deg, rgba(255,255,255,0.04), rgba(255,255,255,0.01)), var(--card); border: 1px solid rgba(255,255,255,0.08); border-radius: 14px; padding: 14px; }
            .zone { border-radius: 16px; padding: 16px; }
            .zone-owner { background: radial-gradient(1200px 600px at 20% 20%, rgba(255,140,60,0.22), rgba(26,18,13,0.85)), radial-gradient(800px 400px at 90% 10%, rgba(255,95,20,0.14), rgba(26,18,13,0.08)); border: 1px solid rgba(255,160,90,0.22); }
            .zone-staff { background: radial-gradient(1200px 600px at 20% 20%, rgba(255,190,120,0.16), rgba(26,18,13,0.85)), radial-gradient(800px 400px at 90% 10%, rgba(255,120,40,0.12), rgba(26,18,13,0.08)); border: 1px solid rgba(255,170,90,0.18); }
            .zone-title { display:flex; align-items:center; justify-content: space-between; gap: 12px; }
            .zone-title h1 { margin: 0; font-size: 16px; }
            .zone-kpis { display:flex; gap: 10px; flex-wrap: wrap; }
            .kpi { padding: 6px 10px; border-radius: 999px; border: 1px solid rgba(255,255,255,0.10); background: rgba(255,255,255,0.03); color: var(--muted); font-size: 12px; }
            .grid { display:grid; gap: 12px; grid-template-columns: 1fr 1fr; }
            .grid3 { display:grid; gap: 12px; grid-template-columns: 1fr 1fr 1fr; }
            @media (max-width: 760px) {
                .grid, .grid3 { grid-template-columns: 1fr; }
                .menu-btn { display:inline-block; }
                .sidebar { position: fixed; left: 0; top: 0; z-index: 50; transform: translateX(-110%); transition: transform 0.2s ease; width: min(86vw, 280px); }
                body.menu-open .sidebar { transform: translateX(0); }
                body.menu-open .overlay { display:block; }
                .site-title { font-size: 14px; }
            }
            label { display:block; font-size: 13px; color: var(--muted); margin-bottom: 6px; }
            input, select, textarea { width:100%; box-sizing: border-box; border-radius: 10px; border: 1px solid rgba(255,255,255,0.12); background: rgba(255,255,255,0.04); color: var(--text); padding: 10px 12px; outline: none; }
            textarea { min-height: 90px; resize: vertical; }
            input:focus, select:focus, textarea:focus { border-color: rgba(var(--accent-rgb),0.7); box-shadow: 0 0 0 3px rgba(var(--accent-rgb),0.18); }
            .row { margin-bottom: 12px; }
            .btn { display:inline-block; border: 0; border-radius: 10px; padding: 10px 12px; background: linear-gradient(180deg, var(--accent2), var(--accent)); color: #2a1408; font-weight: 700; cursor: pointer; text-decoration:none; }
            .btn.highlight { background: linear-gradient(180deg, #ffd08a, #ff8a3d); box-shadow: 0 6px 18px rgba(255,138,61,0.25); }
            .btn.secondary { background: rgba(255,255,255,0.1); color: var(--text); }
            .btn.danger { background: var(--danger); color: #180000; }
            .actions { display:flex; gap: 10px; align-items:center; flex-wrap: wrap; }
            .dashboard-actions { gap: 10px; }
            .dashboard-actions .btn { min-width: 130px; text-align:center; }
            .cmdk-overlay { display:none; position: fixed; inset:0; background: rgba(0,0,0,0.6); z-index: 90; }
            .cmdk { display:none; position: fixed; top: 12%; left: 50%; transform: translateX(-50%); width: min(640px, 92vw); background: var(--card); border: 1px solid rgba(255,255,255,0.12); border-radius: 16px; box-shadow: 0 20px 60px rgba(0,0,0,0.45); padding: 14px; z-index: 100; }
            .cmdk.open, .cmdk-overlay.open { display:block; }
            .cmdk-header { display:flex; align-items:center; justify-content: space-between; gap: 12px; margin-bottom: 10px; }
            .cmdk-title { font-weight: 800; letter-spacing: 0.04em; }
            .cmdk-hint { display:flex; gap: 6px; }
            .cmdk-input { width:100%; box-sizing:border-box; border-radius: 12px; border: 1px solid rgba(255,255,255,0.15); background: rgba(255,255,255,0.04); color: var(--text); padding: 10px 12px; outline: none; }
            .cmdk-list { margin-top: 10px; max-height: 320px; overflow: auto; display:flex; flex-direction: column; gap: 8px; }
            .cmdk-item { display:flex; align-items:center; justify-content: space-between; gap: 8px; padding: 10px 12px; border-radius: 12px; border: 1px solid rgba(255,255,255,0.08); background: rgba(255,255,255,0.04); color: var(--text); text-decoration: none; cursor: pointer; }
            .cmdk-item small { color: var(--muted); }
            .cmdk-item.active { border-color: rgba(var(--accent-rgb),0.6); box-shadow: 0 0 0 3px rgba(var(--accent-rgb),0.14); background: rgba(var(--accent-rgb),0.12); }
            .cmdk-empty { color: var(--muted); padding: 10px 12px; }
            table { width:100%; border-collapse: collapse; }
            th, td { text-align:left; padding: 10px 8px; border-bottom: 1px solid rgba(255,255,255,0.08); vertical-align: top; }
            th { color: var(--muted); font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: 0.06em; }
            .tag { display:inline-block; padding: 3px 8px; border-radius: 999px; font-size: 12px; border: 1px solid rgba(255,255,255,0.12); color: var(--muted); }
            .tag.ok { color: var(--ok); border-color: rgba(61,220,151,0.35); }
            .tag.warn { color: #ffd27a; border-color: rgba(255,210,122,0.35); }
            .tag.bad { color: var(--danger); border-color: rgba(255,106,106,0.35); }
            .flash { padding: 10px 12px; border-radius: 12px; margin: 12px 0; border: 1px solid rgba(255,255,255,0.12); }
            .flash.ok { color: var(--ok); border-color: rgba(61,220,151,0.35); }
            .flash.error { color: var(--danger); border-color: rgba(255,106,106,0.35); }
            .muted { color: var(--muted); }
            .split { display:flex; gap: 12px; align-items: stretch; }
            .split > * { flex: 1; }
            video { width:100%; border-radius: 12px; background: #000; border: 1px solid rgba(255,255,255,0.12); }
            .small { font-size: 12px; color: var(--muted); }
            .site-footer { margin-top: 18px; padding: 14px 18px; border-top: 1px solid rgba(255,255,255,0.08); background: rgba(255,255,255,0.02); border-radius: 14px; }
            .site-footer-inner { display:flex; align-items:center; gap: 12px; justify-content: space-between; flex-wrap: wrap; }
            .site-footer-left { display:flex; align-items:center; gap: 10px; }
            .site-footer img { height: 28px; width:auto; object-fit: contain; }
            @media print { body { background: #fff; color:#000; } .sidebar, .overlay, .menu-btn, .noprint { display:none !important; } .card { border: 1px solid #ddd; background: #fff; } .site-footer { border: 1px solid #ddd; } .site-header { position: static; } }
        </style>'
        . '</head><body>'
        . '<div class="app">'
        . $sidebar
        . '<div class="app-main">'
        . '<div class="site-header">'
        . ($user ? '<button class="menu-btn noprint" id="menu_btn" type="button">Menu</button>' : '')
        . '<img src="CODEP.png" alt="CodeP">'
        . '<div class="site-title">SATYAM MOBILE</div>'
        . '</div>'
        . '<div class="container">' . $flashHtml . $bodyHtml
        . '<div class="site-footer"><div class="site-footer-inner">'
        . '<div class="site-footer-left"><img src="CODEP-LOGO-6.png" alt="CodeP"><div><div class="small">Contact: +917016661886</div><div class="small muted">Version ' . h($appVersion) . '</div></div></div>'
        . '</div></div>'
        . '</div>'
        . '</div>'
        . '</div>'
        . $cmdkHtml
        . ($user ? '<script>
            (function () {
                const btn = document.getElementById("menu_btn");
                const overlay = document.getElementById("overlay");
                const close = () => document.body.classList.remove("menu-open");
                const toggle = () => document.body.classList.toggle("menu-open");
                if (btn) btn.addEventListener("click", toggle);
                if (overlay) overlay.addEventListener("click", close);
            })();
            (function () {
                if (!("serviceWorker" in navigator)) return;
                window.addEventListener("load", function () {
                    navigator.serviceWorker.register("/sw.js").catch(function () {});
                });
            })();
            (function () {
                const items = Array.isArray(window.__cmdkItems) ? window.__cmdkItems : [];
                const overlay = document.getElementById("cmdk_overlay");
                const panel = document.getElementById("cmdk");
                const input = document.getElementById("cmdk_input");
                const list = document.getElementById("cmdk_list");
                if (!overlay || !panel || !input || !list || items.length === 0) return;

                let filtered = items.slice();
                let active = 0;

                const render = () => {
                    list.innerHTML = "";
                    if (!filtered.length) {
                        const empty = document.createElement("div");
                        empty.className = "cmdk-empty";
                        empty.textContent = "No matches.";
                        list.appendChild(empty);
                        return;
                    }
                    filtered.forEach((it, idx) => {
                        const row = document.createElement("div");
                        row.className = "cmdk-item" + (idx === active ? " active" : "");
                        row.innerHTML = "<div><strong>" + it.title + "</strong><div><small>" + (it.group || "Navigation") + "</small></div></div><div class=\"small\">?r=" + it.route + "</div>";
                        row.addEventListener("click", () => {
                            window.location.href = "?r=" + encodeURIComponent(it.route);
                        });
                        list.appendChild(row);
                    });
                };

                const open = () => {
                    overlay.classList.add("open");
                    panel.classList.add("open");
                    input.value = "";
                    filtered = items.slice();
                    active = 0;
                    render();
                    input.focus();
                };
                const close = () => {
                    overlay.classList.remove("open");
                    panel.classList.remove("open");
                };
                const move = (delta) => {
                    if (!filtered.length) return;
                    active = (active + delta + filtered.length) % filtered.length;
                    render();
                };
                const select = () => {
                    if (!filtered.length) return;
                    window.location.href = "?r=" + encodeURIComponent(filtered[active].route);
                };

                input.addEventListener("input", () => {
                    const q = (input.value || "").toLowerCase().trim();
                    filtered = items.filter((it) => {
                        const hay = (it.title + " " + (it.group || "")).toLowerCase();
                        return hay.includes(q);
                    });
                    active = 0;
                    render();
                });
                input.addEventListener("keydown", (e) => {
                    if (e.key === "ArrowDown") { e.preventDefault(); move(1); }
                    if (e.key === "ArrowUp") { e.preventDefault(); move(-1); }
                    if (e.key === "Enter") { e.preventDefault(); select(); }
                    if (e.key === "Escape") { e.preventDefault(); close(); }
                });
                overlay.addEventListener("click", close);
                document.addEventListener("keydown", (e) => {
                    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "k") {
                        e.preventDefault();
                        if (panel.classList.contains("open")) {
                            close();
                        } else {
                            open();
                        }
                    } else if (e.key === "Escape" && panel.classList.contains("open")) {
                        e.preventDefault();
                        close();
                    }
                });
            })();
        </script>' : '')
        . '</body></html>';
}

function upload_image(array $file, string $prefix): string
{
    if (!isset($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        throw new RuntimeException('Upload failed.');
    }
    if (($file['size'] ?? 0) > 6_000_000) {
        throw new RuntimeException('File too large (max 6MB).');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($allowed[$mime])) {
        throw new RuntimeException('Only JPG/PNG/WEBP images allowed.');
    }

    $uploadsDir = base_path('uploads');
    ensure_dir($uploadsDir);

    $base = $prefix . '_' . bin2hex(random_bytes(10));
    $extIn = $allowed[$mime];
    $targetIn = $uploadsDir . DIRECTORY_SEPARATOR . $base . '.' . $extIn;

    $tmp = (string)$file['tmp_name'];
    $gdOk = extension_loaded('gd');
    $didCompress = false;
    if ($gdOk) {
        $src = null;
        if ($mime === 'image/jpeg' && function_exists('imagecreatefromjpeg')) {
            $src = @imagecreatefromjpeg($tmp);
        } elseif ($mime === 'image/png' && function_exists('imagecreatefrompng')) {
            $src = @imagecreatefrompng($tmp);
        } elseif ($mime === 'image/webp' && function_exists('imagecreatefromwebp')) {
            $src = @imagecreatefromwebp($tmp);
        }

        if ($src) {
            if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
                $exif = @exif_read_data($tmp);
                $ori = (int)($exif['Orientation'] ?? 1);
                if ($ori !== 1) {
                    $flip = function_exists('imageflip');
                    if ($ori === 2 && $flip) {
                        imageflip($src, IMG_FLIP_HORIZONTAL);
                    } elseif ($ori === 3) {
                        $src = imagerotate($src, 180, 0) ?: $src;
                    } elseif ($ori === 4 && $flip) {
                        imageflip($src, IMG_FLIP_VERTICAL);
                    } elseif ($ori === 5 && $flip) {
                        $src = imagerotate($src, -90, 0) ?: $src;
                        imageflip($src, IMG_FLIP_HORIZONTAL);
                    } elseif ($ori === 6) {
                        $src = imagerotate($src, -90, 0) ?: $src;
                    } elseif ($ori === 7 && $flip) {
                        $src = imagerotate($src, 90, 0) ?: $src;
                        imageflip($src, IMG_FLIP_HORIZONTAL);
                    } elseif ($ori === 8) {
                        $src = imagerotate($src, 90, 0) ?: $src;
                    }
                }
            }

            $w = imagesx($src);
            $h = imagesy($src);
            $maxDim = 1280;
            $scale = 1.0;
            $maxSide = max($w, $h);
            if ($maxSide > $maxDim) {
                $scale = $maxDim / $maxSide;
            }
            $nw = max(1, (int)round($w * $scale));
            $nh = max(1, (int)round($h * $scale));
            $dst = imagecreatetruecolor($nw, $nh);
            if ($dst) {
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
                $targetOut = $uploadsDir . DIRECTORY_SEPARATOR . $base . '.jpg';
                $quality = 75;
                if (@imagejpeg($dst, $targetOut, $quality)) {
                    $didCompress = true;
                } else {
                    @unlink($targetOut);
                }
                imagedestroy($dst);
            }
            imagedestroy($src);
        }
    }

    if ($didCompress) {
        return 'uploads/' . $base . '.jpg';
    }

    if (!move_uploaded_file($tmp, $targetIn)) {
        throw new RuntimeException('Could not save upload.');
    }
    return 'uploads/' . $base . '.' . $extIn;
}

function tag_for_status(string $status): string
{
    return match ($status) {
        'IN_STOCK' => '<span class="tag ok">IN STOCK</span>',
        'UNDER_REPAIR' => '<span class="tag warn">UNDER REPAIR</span>',
        'RESERVED' => '<span class="tag warn">RESERVED</span>',
        'SOLD' => '<span class="tag bad">SOLD</span>',
        default => '<span class="tag">' . h($status) . '</span>',
    };
}

function tag_for_grade(string $grade): string
{
    return match ($grade) {
        'S' => '<span class="tag ok">S</span>',
        'A' => '<span class="tag ok">A</span>',
        'B' => '<span class="tag warn">B</span>',
        'C' => '<span class="tag bad">C</span>',
        default => '<span class="tag">' . h($grade) . '</span>',
    };
}

function tag_for_age_days(int $days): string
{
    $warn = settings_get_int('aging_warn_days', 30);
    $risk = settings_get_int('aging_risk_days', 60);
    $bad = settings_get_int('aging_bad_days', 90);
    if ($warn < 0) $warn = 0;
    if ($risk < $warn) $risk = $warn;
    if ($bad < $risk) $bad = $risk;

    if ($days >= $bad) {
        return '<span class="tag bad">AGE ' . h((string)$days) . 'D</span>';
    }
    if ($days >= $risk) {
        return '<span class="tag warn">AGE ' . h((string)$days) . 'D</span>';
    }
    if ($days >= $warn) {
        return '<span class="tag warn">AGE ' . h((string)$days) . 'D</span>';
    }
    return '<span class="tag ok">AGE ' . h((string)$days) . 'D</span>';
}

function send_csv(string $filename, array $header, array $rows): void
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, $header);
    foreach ($rows as $r) {
        fputcsv($out, $r);
    }
    fclose($out);
    exit;
}

function pdf_escape(string $value): string
{
    $value = str_replace("\r", '', $value);
    return str_replace(['\\', '(', ')'], ['\\\\', '\(', '\)'], $value);
}

function pdf_wrap(string $text, int $maxLen): array
{
    $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');
    if ($text === '') {
        return [];
    }
    $len = function_exists('mb_strlen') ? 'mb_strlen' : 'strlen';
    $words = explode(' ', $text);
    $lines = [];
    $line = '';
    foreach ($words as $w) {
        $candidate = $line === '' ? $w : ($line . ' ' . $w);
        if ($len($candidate) <= $maxLen) {
            $line = $candidate;
            continue;
        }
        if ($line !== '') {
            $lines[] = $line;
        }
        $line = $w;
    }
    if ($line !== '') {
        $lines[] = $line;
    }
    return $lines;
}

function send_simple_invoice_pdf(string $filename, array $meta, array $lines, string $disclaimer): void
{
    $pageW = 595;
    $pageH = 842;
    $x = 48;
    $y = 800;

    $content = '';
    $addText = static function (int $fontSize, int $x, int $y, string $text) use (&$content): void {
        $content .= "BT /F1 {$fontSize} Tf {$x} {$y} Td (" . pdf_escape($text) . ") Tj ET\n";
    };

    $addText(18, $x, $y, 'SATYAM MOBILE');
    $y -= 24;
    $addText(11, $x, $y, 'Used / Second-hand Mobile Invoice');
    $y -= 18;

    foreach ($meta as $k => $v) {
        $addText(10, $x, $y, $k . ': ' . $v);
        $y -= 14;
    }

    $y -= 8;
    $addText(12, $x, $y, 'Items');
    $y -= 18;

    foreach ($lines as $ln) {
        $addText(10, $x, $y, $ln);
        $y -= 14;
        if ($y < 140) {
            break;
        }
    }

    $y -= 10;
    $addText(12, $x, $y, 'Warranty / Disclaimer');
    $y -= 18;

    foreach (pdf_wrap($disclaimer, 90) as $dl) {
        $addText(9, $x, $y, $dl);
        $y -= 12;
        if ($y < 60) {
            break;
        }
    }
    $addText(9, $pageW - 120, 48, 'Version ' . app_version());

    $stream = $content;
    $objects = [];
    $objects[] = "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
    $objects[] = "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n";
    $objects[] = "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {$pageW} {$pageH}] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>\nendobj\n";
    $objects[] = "4 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n";
    $objects[] = "5 0 obj\n<< /Length " . strlen($stream) . " >>\nstream\n{$stream}endstream\nendobj\n";

    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objects as $obj) {
        $offsets[] = strlen($pdf);
        $pdf .= $obj;
    }

    $xrefPos = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
    $pdf .= "0000000000 65535 f \n";
    for ($i = 1; $i <= count($objects); $i++) {
        $pdf .= str_pad((string)$offsets[$i], 10, '0', STR_PAD_LEFT) . " 00000 n \n";
    }
    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n";
    $pdf .= "startxref\n{$xrefPos}\n%%EOF";

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($pdf));
    header('Cache-Control: private, max-age=0, no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    echo $pdf;
    exit;
}

if (PHP_VERSION_ID < 80000) {
    http_response_code(500);
    echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Server Error</title></head><body style="font-family:system-ui,Segoe UI,Roboto,Arial; padding:18px">'
        . '<h2>Server Error</h2>'
        . '<p>This app requires PHP 8.0 or higher. Current PHP version: ' . htmlspecialchars(PHP_VERSION, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'
        . '</body></html>';
    exit;
}

try {
    db();
    referral_process_pending_rewards();
} catch (Throwable $e) {
    http_response_code(500);
    $safeMsg = $e->getMessage();
    echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Server Error</title></head><body style="font-family:system-ui,Segoe UI,Roboto,Arial; padding:18px">'
        . '<h2>Server Error</h2>'
        . '<p>Could not start the app. Common reasons on InfinityFree:</p>'
        . '<ul>'
        . '<li>Wrong MySQL details in config.php (host, db name, username, password).</li>'
        . '<li>MySQL database not created / not active yet.</li>'
        . '<li>PHP version is not 8+.</li>'
        . '</ul>'
        . '<p><strong>Technical message:</strong></p>'
        . '<pre style="white-space:pre-wrap; background:#f6f6f6; padding:12px; border-radius:10px; overflow:auto">'
        . htmlspecialchars($safeMsg, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . '</pre>'
        . '</body></html>';
    exit;
}

$route = (string)($_GET['r'] ?? '');
if ($route === '') {
    $route = users_count() === 0 ? 'setup' : 'dashboard';
}

if ($route === 'setup') {
    if (users_count() > 0) {
        redirect('?r=login');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        if ($username === '' || $password === '') {
            flash_set('error', 'Username and password are required.');
            redirect('?r=setup');
        }
        $stmt = db()->prepare('INSERT INTO users (username, password_hash, role, created_at) VALUES (:u, :p, :r, :c)');
        $stmt->execute([
            ':u' => $username,
            ':p' => password_hash($password, PASSWORD_DEFAULT),
            ':r' => 'OWNER',
            ':c' => now(),
        ]);
        audit(null, 'setup_owner_created', 'USER', (int)db()->lastInsertId(), ['username' => $username]);
        flash_set('ok', 'Owner account created. Please login.');
        redirect('?r=login');
    }
    echo page('Setup', '
        <h1>Initial Setup</h1>
        <div class="card">
            <p class="muted">Create the owner login (only available on first run).</p>
            <form method="post">
                <div class="grid">
                    <div class="row">
                        <label>Username</label>
                        <input name="username" autocomplete="username" required>
                    </div>
                    <div class="row">
                        <label>Password</label>
                        <input name="password" type="password" autocomplete="new-password" required>
                    </div>
                </div>
                <div class="actions">
                    <button class="btn" type="submit">Create Owner</button>
                </div>
            </form>
        </div>
    ');
    exit;
}

if ($route === 'login') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');

        $stmt = db()->prepare('SELECT * FROM users WHERE username = :u');
        $stmt->execute([':u' => $username]);
        $user = $stmt->fetch();
        if (!$user || (int)($user['is_active'] ?? 1) !== 1 || !password_verify($password, (string)$user['password_hash'])) {
            flash_set('error', 'Invalid username or password.');
            redirect('?r=login');
        }
        $_SESSION['user_id'] = (int)$user['id'];
        audit((int)$user['id'], 'login', 'USER', (int)$user['id']);
        redirect('?r=dashboard');
    }

    echo page('Login', '
        <div style="text-align:center; margin: 8px 0 14px">
            <img src="CODEP-LOGO-6.png" alt="CodeP" style="height:56px; width:auto; object-fit:contain">
            <div class="small muted" style="margin-top:6px">+917016661886</div>
            <div class="small muted" style="margin-top:4px">Version ' . h(app_version()) . '</div>
        </div>
        <h1>Login</h1>
        <div class="card">
            <form method="post">
                <div class="grid">
                    <div class="row">
                        <label>Username</label>
                        <input name="username" autocomplete="username" required>
                    </div>
                    <div class="row">
                        <label>Password</label>
                        <input name="password" type="password" autocomplete="current-password" required>
                    </div>
                </div>
                <div class="actions">
                    <button class="btn" type="submit">Login</button>
                </div>
            </form>
            <p class="small">If this is your first time, open <span class="tag">?r=setup</span>.</p>
        </div>
    ');
    exit;
}

if ($route === 'logout') {
    $user = current_user();
    if ($user) {
        audit((int)$user['id'], 'logout', 'USER', (int)$user['id']);
    }
    session_destroy();
    redirect('?r=login');
}

$user = require_auth();

if ($route === 'catalog_models') {
    $brand = trim((string)($_GET['brand'] ?? ''));
    $models = [];
    if ($brand !== '') {
        $stmt = db()->prepare('SELECT model FROM phone_catalog WHERE brand = :b ORDER BY model');
        $stmt->execute([':b' => $brand]);
        $models = array_map(static fn ($r) => (string)$r['model'], $stmt->fetchAll());
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['models' => $models], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($route === 'model_stats') {
    $brand = trim((string)($_GET['brand'] ?? ''));
    $model = trim((string)($_GET['model'] ?? ''));

    $out = [
        'brand' => $brand,
        'model' => $model,
        'sold_30d' => 0,
        'sold_90d' => 0,
        'in_stock' => 0,
        'oldest_in_stock_days' => null,
    ];

    if ($brand !== '' && $model !== '') {
        $now = new DateTimeImmutable('now');
        $toIso = $now->format(DateTimeInterface::ATOM);
        $from30 = $now->modify('-30 days')->format(DateTimeInterface::ATOM);
        $from90 = $now->modify('-90 days')->format(DateTimeInterface::ATOM);

        $stmt = db()->prepare('SELECT COUNT(*) AS c
                               FROM sales sa
                               JOIN devices d ON d.id = sa.device_id
                               WHERE d.brand = :b AND d.model = :m AND sa.sold_at BETWEEN :f AND :t');
        $stmt->execute([':b' => $brand, ':m' => $model, ':f' => $from30, ':t' => $toIso]);
        $out['sold_30d'] = (int)($stmt->fetch()['c'] ?? 0);

        $stmt->execute([':b' => $brand, ':m' => $model, ':f' => $from90, ':t' => $toIso]);
        $out['sold_90d'] = (int)($stmt->fetch()['c'] ?? 0);

        $stmt = db()->prepare('SELECT COUNT(*) AS c
                               FROM devices d
                               JOIN purchases p ON p.device_id = d.id
                               WHERE p.approval_status = \'APPROVED\' AND d.status = \'IN_STOCK\' AND d.brand = :b AND d.model = :m');
        $stmt->execute([':b' => $brand, ':m' => $model]);
        $out['in_stock'] = (int)($stmt->fetch()['c'] ?? 0);

        $stmt = db()->prepare('SELECT p.purchased_at
                               FROM devices d
                               JOIN purchases p ON p.device_id = d.id
                               WHERE p.approval_status = \'APPROVED\' AND d.status = \'IN_STOCK\' AND d.brand = :b AND d.model = :m
                               ORDER BY p.purchased_at ASC
                               LIMIT 1');
        $stmt->execute([':b' => $brand, ':m' => $model]);
        $row = $stmt->fetch();
        if ($row && isset($row['purchased_at'])) {
            try {
                $purchasedAt = new DateTimeImmutable((string)$row['purchased_at']);
                $out['oldest_in_stock_days'] = (int)floor(($now->getTimestamp() - $purchasedAt->getTimestamp()) / 86400);
            } catch (Throwable $e) {
                $out['oldest_in_stock_days'] = null;
            }
        }
    }

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($route === 'customer_lookup') {
    $phone = normalize_phone((string)($_GET['phone'] ?? ''));
    $out = ['found' => false, 'phone' => $phone, 'name' => null, 'points' => 0, 'referral_code' => null, 'is_blacklisted' => false];
    if ($phone !== '') {
        $stmt = db()->prepare('SELECT id, phone, name, is_blacklisted FROM customers WHERE phone = :p');
        $stmt->execute([':p' => $phone]);
        $row = $stmt->fetch();
        if (is_array($row)) {
            $out['found'] = true;
            $out['name'] = $row['name'] ?? null;
            $out['is_blacklisted'] = (int)($row['is_blacklisted'] ?? 0) === 1;
            $out['points'] = customer_points_balance((int)$row['id']);
            $rc = referral_code_for_customer((int)$row['id']);
            if ($rc && (int)($rc['is_active'] ?? 0) === 1) {
                $out['referral_code'] = (string)$rc['code'];
            }
        }
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($route === 'seller_lookup') {
    $phone = normalize_phone((string)($_GET['phone'] ?? ''));
    $out = ['found' => false, 'phone' => $phone, 'name' => null, 'id_type' => null, 'id_last4' => null];
    if ($phone !== '') {
        $like = '%' . $phone . '%';
        $stmt = db()->prepare('SELECT full_name, phone, id_type, id_last4
                               FROM sellers
                               WHERE phone = :p OR phone LIKE :l
                               ORDER BY id DESC
                               LIMIT 1');
        $stmt->execute([':p' => $phone, ':l' => $like]);
        $row = $stmt->fetch();
        if (is_array($row)) {
            $out['found'] = true;
            $out['name'] = $row['full_name'] ?? null;
            $out['id_type'] = $row['id_type'] ?? null;
            $out['id_last4'] = $row['id_last4'] ?? null;
        }
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($route === 'tac_lookup') {
    $imei = (string)($_GET['imei'] ?? '');
    $out = tac_lookup($imei);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($route === 'catalog') {
    require_owner($user);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $brand = trim((string)($_POST['brand'] ?? ''));
        $model = trim((string)($_POST['model'] ?? ''));
        if ($brand === '' || $model === '') {
            flash_set('error', 'Brand and model are required.');
            redirect('?r=catalog');
        }
        $stmt = db()->prepare((strtolower(trim(config('db_driver'))) === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE') . ' INTO phone_catalog (brand, model, created_at) VALUES (:b, :m, :c)');
        $stmt->execute([':b' => $brand, ':m' => $model, ':c' => now()]);
        if ((int)$stmt->rowCount() === 0) {
            flash_set('error', 'This brand/model already exists.');
        } else {
            flash_set('ok', 'Catalog entry added.');
        }
        redirect('?r=catalog');
    }

    $q = trim((string)($_GET['q'] ?? ''));
    $createdBy = (int)($_GET['created_by'] ?? 0);
    $params = [];
    $where = '';
    if ($q !== '') {
        $where = 'WHERE brand LIKE :q OR model LIKE :q';
        $params[':q'] = '%' . $q . '%';
    }

    $stmt = db()->prepare('SELECT brand, COUNT(*) AS cnt FROM phone_catalog GROUP BY brand ORDER BY brand');
    $stmt->execute();
    $brands = $stmt->fetchAll();

    $stmt = db()->prepare('SELECT id, brand, model, created_at FROM phone_catalog ' . $where . ' ORDER BY brand, model LIMIT 400');
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $brandTags = '';
    foreach ($brands as $b) {
        $brandTags .= '<span class="tag">' . h((string)$b['brand']) . ' • ' . h((string)$b['cnt']) . '</span> ';
    }
    if ($brandTags === '') {
        $brandTags = '<span class="muted">No catalog entries yet.</span>';
    }

    $trs = '';
    foreach ($rows as $r) {
        $trs .= '<tr>'
            . '<td><strong>' . h((string)$r['brand']) . '</strong></td>'
            . '<td>' . h((string)$r['model']) . '</td>'
            . '<td class="small muted">' . h((string)$r['created_at']) . '</td>'
            . '<td class="noprint">'
            . '<form method="post" action="?r=catalog_delete" onsubmit="return confirm(\'Delete this model?\')" style="margin:0">'
            . '<input type="hidden" name="id" value="' . h((string)$r['id']) . '">'
            . '<button class="btn danger" type="submit">Delete</button>'
            . '</form>'
            . '</td>'
            . '</tr>';
    }
    if ($trs === '') {
        $trs = '<tr><td colspan="4" class="muted">No results.</td></tr>';
    }

    $html = '<h1>Catalog Manager</h1>
        <div class="card noprint">
            <form method="post" class="grid">
                <div class="row">
                    <label>Brand</label>
                    <input name="brand" required>
                </div>
                <div class="row">
                    <label>Model</label>
                    <input name="model" required>
                </div>
                <div class="row" style="grid-column:1/-1; margin:0">
                    <div class="actions">
                        <button class="btn" type="submit">Add</button>
                        <span class="small muted">Tip: add only the models you actually buy/sell to keep it fast.</span>
                    </div>
                </div>
            </form>
        </div>

        <div style="height:12px"></div>
        <div class="card noprint">
            <form method="get" class="grid3">
                <input type="hidden" name="r" value="catalog">
                <div class="row">
                    <label>Search</label>
                    <input name="q" value="' . h($q) . '" placeholder="e.g. Apple, iPhone 13, Galaxy">
                </div>
                <div class="row" style="display:flex;align-items:end;">
                    <button class="btn" type="submit">Search</button>
                    <span style="width:10px"></span>
                    <a class="btn secondary" href="?r=catalog">Reset</a>
                </div>
                <div class="row">
                    <label>Brands</label>
                    <div>' . $brandTags . '</div>
                </div>
            </form>
        </div>

        <div style="height:12px"></div>
        <div class="card">
            <table>
                <thead><tr><th>Brand</th><th>Model</th><th>Added</th><th class="noprint"></th></tr></thead>
                <tbody>' . $trs . '</tbody>
            </table>
        </div>';

    echo page('Catalog', $html, $user);
    exit;
}

if ($route === 'catalog_delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_owner($user);
    $id = (int)($_POST['id'] ?? 0);
    if ($id > 0) {
        $stmt = db()->prepare('DELETE FROM phone_catalog WHERE id = :id');
        $stmt->execute([':id' => $id]);
        flash_set('ok', 'Deleted.');
    }
    redirect('?r=catalog');
}

if ($route === 'users') {
    require_owner($user);

    $stmt = db()->prepare('SELECT id, username, role, is_active, created_at FROM users ORDER BY role DESC, username');
    $stmt->execute();
    $rows = $stmt->fetchAll();

    $trs = '';
    foreach ($rows as $r) {
        $active = (int)($r['is_active'] ?? 1) === 1;
        $tag = $active ? '<span class="tag ok">ACTIVE</span>' : '<span class="tag bad">DISABLED</span>';
        $actions = '';
        if ((string)$r['role'] === 'STAFF') {
            $actions .= '<form method="post" action="?r=users_toggle" style="display:inline-block; margin:0" onsubmit="return confirm(\'Change active status?\')">'
                . '<input type="hidden" name="id" value="' . (int)$r['id'] . '">'
                . '<button class="btn secondary" type="submit">' . ($active ? 'Disable' : 'Enable') . '</button>'
                . '</form> ';
            $actions .= '<form method="post" action="?r=users_reset" style="display:inline-block; margin:0" onsubmit="return confirm(\'Reset password for this staff user?\')">'
                . '<input type="hidden" name="id" value="' . (int)$r['id'] . '">'
                . '<input type="hidden" name="password" value="123456">'
                . '<button class="btn danger" type="submit">Reset PW</button>'
                . '</form>';
        } else {
            $actions = '<span class="small muted">Owner</span>';
        }

        $trs .= '<tr>'
            . '<td><strong>' . h((string)$r['username']) . '</strong></td>'
            . '<td><span class="tag">' . h((string)$r['role']) . '</span></td>'
            . '<td>' . $tag . '</td>'
            . '<td class="small muted">' . h((string)$r['created_at']) . '</td>'
            . '<td class="noprint">' . $actions . '</td>'
            . '</tr>';
    }
    if ($trs === '') {
        $trs = '<tr><td colspan="5" class="muted">No users found.</td></tr>';
    }

    $html = '<h1>User Management</h1>
        <div class="card noprint">
            <h1 style="margin-top:0">Create Staff</h1>
            <form method="post" action="?r=users_create">
                <div class="grid">
                    <div class="row">
                        <label>Username</label>
                        <input name="username" required>
                    </div>
                    <div class="row">
                        <label>Temporary Password</label>
                        <input name="password" value="123456" required>
                        <div class="small">Give this password to staff and change later (reset anytime).</div>
                    </div>
                </div>
                <div class="actions">
                    <button class="btn" type="submit">Create Staff</button>
                </div>
            </form>
        </div>
        <div style="height:12px"></div>
        <div class="card">
            <table>
                <thead><tr><th>Username</th><th>Role</th><th>Status</th><th>Created</th><th class="noprint"></th></tr></thead>
                <tbody>' . $trs . '</tbody>
            </table>
            <div class="small muted" style="margin-top:10px">Rule: Staff can sell, but selling below True Cost requires Owner login. Staff cannot purchase.</div>
        </div>';

    echo page('Users', $html, $user);
    exit;
}

if ($route === 'users_create' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_owner($user);
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    if ($username === '' || $password === '') {
        flash_set('error', 'Username and password are required.');
        redirect('?r=users');
    }
    try {
        $stmt = db()->prepare('INSERT INTO users (username, password_hash, role, is_active, created_at) VALUES (:u, :p, :r, :a, :c)');
        $stmt->execute([
            ':u' => $username,
            ':p' => password_hash($password, PASSWORD_DEFAULT),
            ':r' => 'STAFF',
            ':a' => 1,
            ':c' => now(),
        ]);
        audit((int)$user['id'], 'staff_created', 'USER', (int)db()->lastInsertId(), ['username' => $username]);
        flash_set('ok', 'Staff user created.');
    } catch (Throwable $e) {
        flash_set('error', 'Could not create user (maybe username already exists).');
    }
    redirect('?r=users');
}

if ($route === 'users_toggle' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_owner($user);
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        redirect('?r=users');
    }
    if ($id === (int)$user['id']) {
        flash_set('error', 'You cannot disable yourself.');
        redirect('?r=users');
    }
    $stmt = db()->prepare('SELECT id, role, is_active FROM users WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $target = $stmt->fetch();
    if (!$target) {
        flash_set('error', 'User not found.');
        redirect('?r=users');
    }
    if ((string)$target['role'] !== 'STAFF') {
        flash_set('error', 'Only staff users can be enabled/disabled here.');
        redirect('?r=users');
    }
    $new = (int)($target['is_active'] ?? 1) === 1 ? 0 : 1;
    db()->prepare('UPDATE users SET is_active = :a WHERE id = :id')->execute([':a' => $new, ':id' => $id]);
    audit((int)$user['id'], 'staff_status_changed', 'USER', $id, ['to' => $new]);
    flash_set('ok', $new === 1 ? 'Staff enabled.' : 'Staff disabled.');
    redirect('?r=users');
}

if ($route === 'users_reset' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_owner($user);
    $id = (int)($_POST['id'] ?? 0);
    $password = (string)($_POST['password'] ?? '123456');
    if ($id <= 0 || $password === '') {
        redirect('?r=users');
    }
    $stmt = db()->prepare('SELECT id, role FROM users WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $target = $stmt->fetch();
    if (!$target) {
        flash_set('error', 'User not found.');
        redirect('?r=users');
    }
    if ((string)$target['role'] !== 'STAFF') {
        flash_set('error', 'Only staff passwords can be reset here.');
        redirect('?r=users');
    }
    db()->prepare('UPDATE users SET password_hash = :p WHERE id = :id')->execute([':p' => password_hash($password, PASSWORD_DEFAULT), ':id' => $id]);
    audit((int)$user['id'], 'staff_password_reset', 'USER', $id);
    flash_set('ok', 'Password reset to: ' . $password);
    redirect('?r=users');
}

if ($route === 'export') {
    require_owner($user);
    $driver = strtolower(trim(config('db_driver'))) === 'mysql' ? 'mysql' : 'sqlite';
    $html = '<h1>Export</h1>
        <div class="card noprint">
            <div class="actions">
                <a class="btn" href="?r=export_devices_csv">Devices CSV</a>
                <a class="btn" href="?r=export_purchases_csv">Purchases CSV</a>
                <a class="btn" href="?r=export_sales_csv">Sales CSV</a>
                <a class="btn" href="?r=export_catalog_csv">Catalog CSV</a>
                <a class="btn secondary" href="?r=export_uploads_zip">Uploads ZIP</a>
            </div>
            <div style="height:10px"></div>
            <div class="small muted">Database: ' . h(strtoupper($driver)) . '</div>'
            . ($driver === 'sqlite' ? '<div class="actions" style="margin-top:10px"><a class="btn secondary" href="?r=export_sqlite_db">Download SQLite DB</a></div>' : '<div class="small muted" style="margin-top:10px">For MySQL hosting (InfinityFree), use CSV exports above.</div>')
        . '</div>';
    echo page('Export', $html, $user);
    exit;
}

if ($route === 'export_devices_csv') {
    require_owner($user);
    $stmt = db()->prepare('SELECT d.id, d.imei_primary, d.imei_secondary, d.brand, d.model, d.variant, d.condition_grade, d.status, d.created_at
                           FROM devices d ORDER BY d.id DESC');
    $stmt->execute();
    $rows = [];
    foreach ($stmt->fetchAll() as $r) {
        $rows[] = [$r['id'], $r['imei_primary'], $r['imei_secondary'], $r['brand'], $r['model'], $r['variant'], $r['condition_grade'], $r['status'], $r['created_at']];
    }
    send_csv('devices.csv', ['id', 'imei_primary', 'imei_secondary', 'brand', 'model', 'variant', 'grade', 'status', 'created_at'], $rows);
}

if ($route === 'export_purchases_csv') {
    require_owner($user);
    $stmt = db()->prepare('SELECT p.id, p.device_id, d.imei_primary, d.brand, d.model, p.purchase_price, p.target_selling_price, p.purchased_at,
                                  s.full_name AS seller_name, s.phone AS seller_phone, s.id_type, s.id_last4, p.created_by_user_id
                           FROM purchases p
                           JOIN devices d ON d.id = p.device_id
                           JOIN sellers s ON s.id = p.seller_id
                           ORDER BY p.id DESC');
    $stmt->execute();
    $rows = [];
    foreach ($stmt->fetchAll() as $r) {
        $rows[] = [$r['id'], $r['device_id'], $r['imei_primary'], $r['brand'], $r['model'], $r['purchase_price'], $r['target_selling_price'], $r['purchased_at'], $r['seller_name'], $r['seller_phone'], $r['id_type'], $r['id_last4'], $r['created_by_user_id']];
    }
    send_csv('purchases.csv', ['id', 'device_id', 'imei_primary', 'brand', 'model', 'purchase_price', 'target_selling_price', 'purchased_at', 'seller_name', 'seller_phone', 'id_type', 'id_last4', 'created_by_user_id'], $rows);
}

if ($route === 'export_sales_csv') {
    require_owner($user);
    $stmt = db()->prepare('SELECT sa.id, sa.device_id, d.imei_primary, d.brand, d.model, sa.customer_name, sa.customer_phone,
                                  sa.selling_price, sa.discount_amount, sa.sold_at, sa.created_by_user_id
                           FROM sales sa
                           JOIN devices d ON d.id = sa.device_id
                           ORDER BY sa.id DESC');
    $stmt->execute();
    $rows = [];
    foreach ($stmt->fetchAll() as $r) {
        $rows[] = [$r['id'], $r['device_id'], $r['imei_primary'], $r['brand'], $r['model'], $r['customer_name'], $r['customer_phone'], $r['selling_price'], $r['discount_amount'], $r['sold_at'], $r['created_by_user_id']];
    }
    send_csv('sales.csv', ['id', 'device_id', 'imei_primary', 'brand', 'model', 'customer_name', 'customer_phone', 'selling_price', 'discount_amount', 'sold_at', 'created_by_user_id'], $rows);
}

if ($route === 'export_catalog_csv') {
    require_owner($user);
    $stmt = db()->prepare('SELECT id, brand, model, created_at FROM phone_catalog ORDER BY brand, model');
    $stmt->execute();
    $rows = [];
    foreach ($stmt->fetchAll() as $r) {
        $rows[] = [$r['id'], $r['brand'], $r['model'], $r['created_at']];
    }
    send_csv('catalog.csv', ['id', 'brand', 'model', 'created_at'], $rows);
}

if ($route === 'export_uploads_zip') {
    require_owner($user);
    if (!class_exists('ZipArchive')) {
        flash_set('error', 'ZIP is not available on this PHP server.');
        redirect('?r=export');
    }
    $uploadsDir = base_path('uploads');
    if (!is_dir($uploadsDir)) {
        flash_set('error', 'No uploads folder found.');
        redirect('?r=export');
    }
    $tmp = tempnam(sys_get_temp_dir(), 'uploads_');
    $zipPath = $tmp . '.zip';
    @unlink($zipPath);

    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
        flash_set('error', 'Could not create ZIP.');
        redirect('?r=export');
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($uploadsDir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $full = $file->getPathname();
        $rel = substr($full, strlen($uploadsDir) + 1);
        $zip->addFile($full, 'uploads/' . str_replace('\\', '/', $rel));
    }
    $zip->close();

    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="uploads.zip"');
    header('Content-Length: ' . filesize($zipPath));
    readfile($zipPath);
    @unlink($zipPath);
    exit;
}

if ($route === 'export_sqlite_db') {
    require_owner($user);
    if (strtolower(trim(config('db_driver'))) === 'mysql') {
        flash_set('error', 'SQLite export is not available when using MySQL.');
        redirect('?r=export');
    }
    $path = base_path('data/app.sqlite');
    if (!is_file($path)) {
        flash_set('error', 'SQLite DB file not found.');
        redirect('?r=export');
    }
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="app.sqlite"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

if ($route === 'settings') {
    require_owner($user);

    $fields = [
        'demand_hot_sold30_min' => ['Demand: HOT Sold30 ≥', 3],
        'demand_warm_sold30_min' => ['Demand: WARM Sold30 ≥', 1],
        'stock_high_instock_min' => ['Stock High if InStock ≥', 3],
        'aging_warn_days' => ['Aging Warn Days ≥', 30],
        'aging_risk_days' => ['Aging Risk Days ≥', 60],
        'aging_bad_days' => ['Aging Bad Days ≥', 90],
        'slow_mover_risk_days' => ['Slow-Mover Risk if Oldest ≥', 60],
        'referral_earn_rate_bp' => ['Referral Earn Rate (basis points)', 50],
        'referral_max_redeem_pct' => ['Referral Max Redeem (%)', 5],
        'referral_credit_delay_days' => ['Referral Credit Delay (days)', 3],
    ];

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $data = [];
        foreach ($fields as $k => $meta) {
            $raw = (string)($_POST[$k] ?? '');
            $n = (int)preg_replace('/[^\d\-]+/', '', $raw);
            if ($n < 0) {
                $n = 0;
            }
            $data[$k] = $n;
        }

        if ($data['demand_warm_sold30_min'] >= $data['demand_hot_sold30_min']) {
            flash_set('error', 'WARM threshold must be less than HOT threshold.');
            redirect('?r=settings');
        }
        if ($data['aging_warn_days'] > $data['aging_risk_days'] || $data['aging_risk_days'] > $data['aging_bad_days']) {
            flash_set('error', 'Aging thresholds must be: Warn ≤ Risk ≤ Bad.');
            redirect('?r=settings');
        }
        if ($data['referral_max_redeem_pct'] > 100) {
            flash_set('error', 'Referral Max Redeem (%) must be 0–100.');
            redirect('?r=settings');
        }
        if ($data['referral_earn_rate_bp'] > 10000) {
            flash_set('error', 'Referral Earn Rate must be 0–10000 basis points (0%–100%).');
            redirect('?r=settings');
        }

        foreach ($data as $k => $v) {
            settings_set($k, (string)$v);
        }
        audit((int)$user['id'], 'settings_updated', 'SETTINGS', null, $data);
        flash_set('ok', 'Settings saved.');
        redirect('?r=settings');
    }

    $rows = '';
    foreach ($fields as $k => $meta) {
        $label = (string)$meta[0];
        $default = (int)$meta[1];
        $value = settings_get_int($k, $default);
        $rows .= '<div class="row"><label>' . h($label) . '</label><input name="' . h($k) . '" inputmode="numeric" value="' . h((string)$value) . '" required></div>';
    }

    $html = '<h1>Owner Settings</h1>
        <div class="card">
            <form method="post">
                <div class="grid">' . $rows . '</div>
                <div class="actions">
                    <button class="btn" type="submit">Save</button>
                    <a class="btn secondary" href="?r=dashboard">Back</a>
                </div>
            </form>
            <div class="small muted" style="margin-top:10px">These thresholds control badges on Procure/Sell screens and aging alerts.</div>
        </div>';

    echo page('Settings', $html, $user);
    exit;
}

if ($route === 'data_tools') {
    require_owner($user);
    $tacPaths = tac_db_paths();
    $tacInfo = 'Not installed.';
    $tacSource = 'Not installed.';
    $tacUpdated = '';
    if ($tacPaths) {
        $path = $tacPaths[0];
        $size = @filesize($path);
        $sizeLabel = $size !== false ? number_format($size / 1024, 1) . ' KB' : '';
        $mtime = @filemtime($path);
        $timeLabel = $mtime ? date('Y-m-d H:i', $mtime) : '';
        $tacInfo = 'Installed: ' . basename($path)
            . ($sizeLabel !== '' ? ' • ' . $sizeLabel : '')
            . ($timeLabel !== '' ? ' &#8226; Updated ' . $timeLabel : '');
    
        $tacSource = tac_source_label($path);
        $tacUpdated = tac_source_updated_at($path) ?? '';
    }
    $html = '<h1>Data Tools</h1>
        <div class="card">
            <div class="muted">Use these tools to remove dummy/demo data. This is irreversible.</div>
            <div style="height:12px"></div>
            <h1 style="margin-top:0">Reset Business Data</h1>
            <div class="small muted">Deletes: devices, purchases, sales/invoices, payments, customers, sellers, attachments, costs, referrals, inquiries, audit logs. Keeps: users (owner/staff) and app settings.</div>
            <div style="height:12px"></div>
            <form method="post" action="?r=data_reset" onsubmit="return confirm(\'This will delete ALL business data. Continue?\')">
                <div class="row">
                    <label>Type DELETE to confirm</label>
                    <input name="confirm" placeholder="DELETE" required>
                </div>
                <div class="row">
                    <label>Also delete uploaded images</label>
                    <select name="delete_uploads">
                        <option value="0" selected>No</option>
                        <option value="1">Yes</option>
                    </select>
                </div>
                <div class="actions">
                    <button class="btn danger" type="submit">Reset Now</button>
                </div>
            </form>
        </div>
        <div style="height:12px"></div>
        <div class="card">
            <h1 style="margin-top:0">TAC Database</h1>
            <div class="small muted">Status: ' . h($tacInfo) . '</div>
            <div class="small muted">Source: ' . h($tacSource) . ($tacUpdated !== '' ? ' &#8226; Updated ' . h($tacUpdated) : '') . '</div>
            <div class="small muted">Upload a TAC CSV to auto-fill brand/model from IMEI. Uploading replaces the existing TAC file.</div>
            <div style="height:10px"></div>
            <form method="post" action="?r=tac_upload" enctype="multipart/form-data">
                <div class="row">
                    <label>TAC CSV</label>
                    <input type="file" name="tac_csv" accept=".csv,text/csv" required>
                </div>
                <div class="actions">
                    <button class="btn" type="submit">Install TAC CSV</button>
                </div>
            </form>
            <div style="height:12px"></div>
            <form method="post" action="?r=tac_download_mulliner" onsubmit="return confirm(\'Download TAC database from GitHub now?\')">
                <div class="small muted">Quick download from GitHub (jpanganiban/imei tac-new_cleanup.csv).</div>
                <div class="actions" style="margin-top:8px">
                    <button class="btn secondary" type="submit">Download From GitHub</button>
                </div>
            </form>
        </div>';
    echo page('Data Tools', $html, $user);
    exit;
}

if ($route === 'tac_upload' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_owner($user);
    if (!isset($_FILES['tac_csv']) || ($_FILES['tac_csv']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        flash_set('error', 'Please choose a valid TAC CSV file.');
        redirect('?r=data_tools');
    }
    $name = (string)($_FILES['tac_csv']['name'] ?? '');
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($ext !== 'csv') {
        flash_set('error', 'Only CSV files are supported for TAC import.');
        redirect('?r=data_tools');
    }
    $dest = base_path('data/tacdb.csv');
    $tmp = (string)($_FILES['tac_csv']['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        flash_set('error', 'Upload failed. Please try again.');
        redirect('?r=data_tools');
    }
    if (!@move_uploaded_file($tmp, $dest)) {
        flash_set('error', 'Could not save TAC CSV. Check file permissions.');
        redirect('?r=data_tools');
    }
    tac_meta_write([
        'source_name' => 'Uploaded CSV: ' . basename($name),
        'source_url' => '',
        'updated_at' => date('Y-m-d H:i'),
        'file' => basename($dest),
    ]);
    flash_set('ok', 'TAC CSV installed successfully.');
    redirect('?r=data_tools');
}

if ($route === 'tac_download_mulliner' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_owner($user);
    $url = 'https://github.com/jpanganiban/imei/raw/refs/heads/master/tac-new_cleanup.csv';
    $host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?? ''));
    if (!in_array($host, ['github.com', 'raw.githubusercontent.com'], true)) {
        flash_set('error', 'Download host not allowed.');
        redirect('?r=data_tools');
    }
    $dest = base_path('data/tacdb.csv');
    [$ok, $err] = download_to_path($url, $dest);
    if (!$ok) {
        flash_set('error', 'Download failed. ' . $err);
        redirect('?r=data_tools');
    }
    tac_meta_write([
        'source_name' => 'GitHub (jpanganiban/imei)',
        'source_url' => $url,
        'updated_at' => date('Y-m-d H:i'),
        'file' => basename($dest),
    ]);
    flash_set('ok', 'TAC CSV downloaded from GitHub.');
    redirect('?r=data_tools');
}

if ($route === 'data_reset' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_owner($user);
    $confirm = strtoupper(trim((string)($_POST['confirm'] ?? '')));
    $deleteUploads = (int)($_POST['delete_uploads'] ?? 0) === 1;
    if ($confirm !== 'DELETE') {
        flash_set('error', 'Confirmation text mismatch.');
        redirect('?r=data_tools');
    }

    $driver = strtolower(trim(config('db_driver'))) === 'mysql' ? 'mysql' : 'sqlite';
    db()->beginTransaction();
    try {
        if ($driver === 'mysql') {
            db()->exec('SET FOREIGN_KEY_CHECKS=0');
        } else {
            db()->exec('PRAGMA foreign_keys = OFF');
        }

        $tables = [
            'sale_payments',
            'referral_rewards',
            'customer_points',
            'referral_codes',
            'sales',
            'cost_items',
            'attachments',
            'purchases',
            'devices',
            'sellers',
            'customers',
            'inquiries',
            'audit_logs',
            'phone_catalog',
        ];
        foreach ($tables as $t) {
            db()->exec('DELETE FROM ' . $t);
        }

        if ($driver === 'mysql') {
            db()->exec('SET FOREIGN_KEY_CHECKS=1');
        } else {
            db()->exec('PRAGMA foreign_keys = ON');
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        try {
            if ($driver === 'mysql') {
                db()->exec('SET FOREIGN_KEY_CHECKS=1');
            } else {
                db()->exec('PRAGMA foreign_keys = ON');
            }
        } catch (Throwable $e2) {
        }
        flash_set('error', 'Reset failed.');
        redirect('?r=data_tools');
    }

    if ($deleteUploads) {
        $uploadsDir = base_path('uploads');
        if (is_dir($uploadsDir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($uploadsDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $f) {
                if ($f->isDir()) {
                    @rmdir($f->getPathname());
                } else {
                    @unlink($f->getPathname());
                }
            }
        }
    }

    audit((int)$user['id'], 'data_reset', 'SYSTEM', 0, ['delete_uploads' => $deleteUploads]);
    flash_set('ok', 'Business data reset completed.');
    redirect('?r=dashboard');
}

if ($route === 'approvals') {
    require_owner($user);

    $stmt = db()->prepare('SELECT p.id AS purchase_id, p.purchased_at, p.purchase_price, p.approval_status, p.created_by_user_id,
                                  d.id AS device_id, d.imei_primary, d.brand, d.model, d.variant,
                                  u.username AS created_by_username
                           FROM purchases p
                           JOIN devices d ON d.id = p.device_id
                           LEFT JOIN users u ON u.id = p.created_by_user_id
                           WHERE p.approval_status = \'PENDING\'
                           ORDER BY p.id DESC
                           LIMIT 200');
    $stmt->execute();
    $rows = $stmt->fetchAll();

    $trs = '';
    foreach ($rows as $r) {
        $trs .= '<tr>'
            . '<td class="small muted">' . h((string)$r['purchased_at']) . '</td>'
            . '<td><strong>' . h(trim((string)($r['brand'] . ' ' . $r['model']))) . '</strong><div class="small muted">' . h((string)$r['variant']) . '</div></td>'
            . '<td><span class="tag">' . h((string)$r['imei_primary']) . '</span></td>'
            . '<td>₹' . h(number_format((float)$r['purchase_price'], 2)) . '</td>'
            . '<td>' . h((string)($r['created_by_username'] ?? '')) . '</td>'
            . '<td class="noprint"><a class="btn secondary" href="?r=device&id=' . (int)$r['device_id'] . '">Open</a></td>'
            . '<td class="noprint" style="white-space:nowrap">'
            . '<form method="post" action="?r=purchase_approve" style="display:inline-block; margin:0" onsubmit="return confirm(\'Approve this purchase?\')">'
            . '<input type="hidden" name="id" value="' . (int)$r['purchase_id'] . '">'
            . '<button class="btn" type="submit">Approve</button>'
            . '</form>'
            . '</td>'
            . '<td class="noprint" style="min-width:260px">'
            . '<form method="post" action="?r=purchase_reject" style="display:flex; gap:8px; margin:0" onsubmit="return confirm(\'Reject this purchase?\')">'
            . '<input type="hidden" name="id" value="' . (int)$r['purchase_id'] . '">'
            . '<input name="reason" placeholder="Reason (optional)">'
            . '<button class="btn danger" type="submit">Reject</button>'
            . '</form>'
            . '</td>'
            . '</tr>';
    }
    if ($trs === '') {
        $trs = '<tr><td colspan="9" class="muted">No pending approvals.</td></tr>';
    }

    $html = '<h1>Purchase Approvals</h1>
        <div class="card">
            <table>
                <thead><tr><th>When</th><th>Device</th><th>IMEI</th><th>Buy</th><th>Entered By</th><th class="noprint"></th><th class="noprint"></th><th class="noprint"></th><th class="noprint"></th></tr></thead>
                <tbody>' . $trs . '</tbody>
            </table>
        </div>';

    echo page('Approvals', $html, $user);
    exit;
}

if ($route === 'purchase_approve' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_owner($user);
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        redirect('?r=approvals');
    }
    $stmt = db()->prepare('SELECT id, device_id, approval_status FROM purchases WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $p = $stmt->fetch();
    if (!$p || (string)($p['approval_status'] ?? '') !== 'PENDING') {
        flash_set('error', 'Purchase not found or not pending.');
        redirect('?r=approvals');
    }
    db()->prepare('UPDATE purchases SET approval_status = \'APPROVED\', approved_by_user_id = :u, approved_at = :a, rejection_reason = NULL WHERE id = :id')
        ->execute([':u' => (int)$user['id'], ':a' => now(), ':id' => $id]);
    audit((int)$user['id'], 'purchase_approved', 'PURCHASE', $id, ['device_id' => (int)$p['device_id']]);
    flash_set('ok', 'Purchase approved.');
    redirect('?r=approvals');
}

if ($route === 'purchase_reject' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_owner($user);
    $id = (int)($_POST['id'] ?? 0);
    $reason = trim((string)($_POST['reason'] ?? ''));
    if ($id <= 0) {
        redirect('?r=approvals');
    }
    $stmt = db()->prepare('SELECT id, device_id, approval_status FROM purchases WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $p = $stmt->fetch();
    if (!$p || (string)($p['approval_status'] ?? '') !== 'PENDING') {
        flash_set('error', 'Purchase not found or not pending.');
        redirect('?r=approvals');
    }
    db()->prepare('UPDATE purchases SET approval_status = \'REJECTED\', approved_by_user_id = :u, approved_at = :a, rejection_reason = :r WHERE id = :id')
        ->execute([':u' => (int)$user['id'], ':a' => now(), ':r' => ($reason !== '' ? $reason : null), ':id' => $id]);
    audit((int)$user['id'], 'purchase_rejected', 'PURCHASE', $id, ['device_id' => (int)$p['device_id'], 'reason' => $reason]);
    flash_set('ok', 'Purchase rejected.');
    redirect('?r=approvals');
}

if ($route === 'sale_archive' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_owner($user);
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        redirect('?r=sales');
    }
    db()->prepare('UPDATE sales SET is_archived = 1, archived_at = :t, archived_by_user_id = :u WHERE id = :id')
        ->execute([':t' => now(), ':u' => (int)$user['id'], ':id' => $id]);
    audit((int)$user['id'], 'sale_archived', 'SALE', $id, []);
    flash_set('ok', 'Invoice archived.');
    redirect('?r=sales');
}

if ($route === 'sale_restore' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_owner($user);
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        redirect('?r=sales');
    }
    db()->prepare('UPDATE sales SET is_archived = 0, archived_at = NULL, archived_by_user_id = NULL WHERE id = :id')
        ->execute([':id' => $id]);
    audit((int)$user['id'], 'sale_restored', 'SALE', $id, []);
    flash_set('ok', 'Invoice restored.');
    redirect('?r=sales&status=ALL');
}

if ($route === 'device_archive' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_owner($user);
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        redirect('?r=inventory');
    }
    db()->beginTransaction();
    try {
        db()->prepare('UPDATE devices SET is_archived = 1, archived_at = :t, archived_by_user_id = :u WHERE id = :id')
            ->execute([':t' => now(), ':u' => (int)$user['id'], ':id' => $id]);
        db()->prepare('UPDATE purchases SET is_archived = 1, archived_at = :t, archived_by_user_id = :u WHERE device_id = :id')
            ->execute([':t' => now(), ':u' => (int)$user['id'], ':id' => $id]);
        db()->prepare('UPDATE sales SET is_archived = 1, archived_at = :t, archived_by_user_id = :u WHERE device_id = :id')
            ->execute([':t' => now(), ':u' => (int)$user['id'], ':id' => $id]);
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        flash_set('error', 'Could not archive device.');
        redirect('?r=device&id=' . $id);
    }
    audit((int)$user['id'], 'device_archived', 'DEVICE', $id, []);
    flash_set('ok', 'Device archived.');
    redirect('?r=inventory');
}

if ($route === 'device_restore' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_owner($user);
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        redirect('?r=inventory');
    }
    db()->beginTransaction();
    try {
        db()->prepare('UPDATE devices SET is_archived = 0, archived_at = NULL, archived_by_user_id = NULL WHERE id = :id')
            ->execute([':id' => $id]);
        db()->prepare('UPDATE purchases SET is_archived = 0, archived_at = NULL, archived_by_user_id = NULL WHERE device_id = :id')
            ->execute([':id' => $id]);
        db()->prepare('UPDATE sales SET is_archived = 0, archived_at = NULL, archived_by_user_id = NULL WHERE device_id = :id')
            ->execute([':id' => $id]);
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        flash_set('error', 'Could not restore device.');
        redirect('?r=device&id=' . $id);
    }
    audit((int)$user['id'], 'device_restored', 'DEVICE', $id, []);
    flash_set('ok', 'Device restored.');
    redirect('?r=device&id=' . $id);
}

if ($route === 'attachment_delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_owner($user);
    $id = (int)($_POST['id'] ?? 0);
    $deviceId = (int)($_POST['device_id'] ?? 0);
    if ($id <= 0 || $deviceId <= 0) {
        redirect('?r=inventory');
    }
    $stmt = db()->prepare('SELECT id FROM attachments WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $a = $stmt->fetch();
    if (!$a) {
        flash_set('error', 'Attachment not found.');
        redirect('?r=device&id=' . $deviceId);
    }
    db()->prepare('UPDATE attachments SET is_archived = 1, archived_at = :t, archived_by_user_id = :u WHERE id = :id')
        ->execute([':t' => now(), ':u' => (int)$user['id'], ':id' => $id]);
    audit((int)$user['id'], 'attachment_archived', 'ATTACHMENT', $id, ['device_id' => $deviceId]);
    flash_set('ok', 'Attachment archived.');
    redirect('?r=device&id=' . $deviceId);
}

if ($route === 'attachment_restore' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_owner($user);
    $id = (int)($_POST['id'] ?? 0);
    $deviceId = (int)($_POST['device_id'] ?? 0);
    if ($id <= 0 || $deviceId <= 0) {
        redirect('?r=inventory');
    }
    db()->prepare('UPDATE attachments SET is_archived = 0, archived_at = NULL, archived_by_user_id = NULL WHERE id = :id')
        ->execute([':id' => $id]);
    audit((int)$user['id'], 'attachment_restored', 'ATTACHMENT', $id, ['device_id' => $deviceId]);
    flash_set('ok', 'Attachment restored.');
    redirect('?r=device&id=' . $deviceId . '&archived=1');
}

if ($route === 'attachment_purge' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_owner($user);
    $id = (int)($_POST['id'] ?? 0);
    $deviceId = (int)($_POST['device_id'] ?? 0);
    if ($id <= 0 || $deviceId <= 0) {
        redirect('?r=inventory');
    }
    $stmt = db()->prepare('SELECT id, path FROM attachments WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $a = $stmt->fetch();
    if (!$a) {
        flash_set('error', 'Attachment not found.');
        redirect('?r=device&id=' . $deviceId . '&archived=1');
    }
    $path = (string)($a['path'] ?? '');
    if ($path !== '' && str_starts_with($path, 'uploads/')) {
        $full = base_path(str_replace('/', DIRECTORY_SEPARATOR, $path));
        $uploadsDir = realpath(base_path('uploads'));
        $real = realpath($full);
        if ($uploadsDir && $real && str_starts_with($real, $uploadsDir)) {
            @unlink($real);
        }
    }
    db()->prepare('DELETE FROM attachments WHERE id = :id')->execute([':id' => $id]);
    audit((int)$user['id'], 'attachment_purged', 'ATTACHMENT', $id, ['device_id' => $deviceId]);
    flash_set('ok', 'Attachment permanently deleted.');
    redirect('?r=device&id=' . $deviceId . '&archived=1');
}

if ($route === 'dashboard') {
    $now = new DateTimeImmutable('now');
    $tz = $now->getTimezone();

    $fromDate = $now->modify('first day of this month');
    $toDate = $now;
    $fromIso = $fromDate->setTime(0, 0, 0)->format('Y-m-d\TH:i:sP');
    $toIso = $toDate->setTime(23, 59, 59)->format('Y-m-d\TH:i:sP');
    $tab = strtolower(trim((string)($_GET['tab'] ?? 'overview')));
    if (!in_array($tab, ['overview', 'sales', 'stock'], true)) {
        $tab = 'overview';
    }

    if (is_owner($user)) {
        $stmt = db()->prepare('SELECT COUNT(*) AS cnt, COALESCE(SUM(purchase_price),0) AS total
                               FROM purchases
                               WHERE approval_status = \'APPROVED\' AND purchased_at BETWEEN :f AND :t');
        $stmt->execute([':f' => $fromIso, ':t' => $toIso]);
        $purchases = $stmt->fetch();

        $stmt = db()->prepare('SELECT COUNT(*) AS cnt,
                                      COALESCE(SUM(selling_price - discount_amount - points_redeemed_amount),0) AS revenue
                               FROM sales
                               WHERE sold_at BETWEEN :f AND :t');
        $stmt->execute([':f' => $fromIso, ':t' => $toIso]);
        $sales = $stmt->fetch();

        $stmt = db()->prepare('SELECT COALESCE(SUM((sa.selling_price - sa.discount_amount - sa.points_redeemed_amount) - (p.purchase_price + COALESCE((SELECT SUM(amount) FROM cost_items ci WHERE ci.device_id = d.id),0))),0) AS profit
                               FROM sales sa
                               JOIN devices d ON d.id = sa.device_id
                               JOIN purchases p ON p.device_id = d.id
                               WHERE p.approval_status = \'APPROVED\' AND sa.sold_at BETWEEN :f AND :t');
        $stmt->execute([':f' => $fromIso, ':t' => $toIso]);
        $profit = $stmt->fetch();

        $stmt = db()->prepare('SELECT d.status, COUNT(*) AS cnt
                               FROM devices d
                               JOIN purchases p ON p.device_id = d.id
                               WHERE p.approval_status = \'APPROVED\'
                               GROUP BY d.status');
        $stmt->execute();
        $statusRows = $stmt->fetchAll();
        $statusMap = ['IN_STOCK' => 0, 'UNDER_REPAIR' => 0, 'RESERVED' => 0, 'SOLD' => 0];
        foreach ($statusRows as $r) {
            $statusMap[(string)$r['status']] = (int)$r['cnt'];
        }

        $stmt = db()->prepare('SELECT COUNT(*) AS cnt FROM purchases WHERE approval_status = \'PENDING\'');
        $stmt->execute();
        $pending = $stmt->fetch();

        $stmt = db()->prepare('SELECT d.brand, d.model, COUNT(*) AS sold_count
                               FROM sales sa
                               JOIN devices d ON d.id = sa.device_id
                               WHERE sa.sold_at BETWEEN :f AND :t
                               GROUP BY d.brand, d.model
                               ORDER BY sold_count DESC
                               LIMIT 5');
        $stmt->execute([':f' => $fromIso, ':t' => $toIso]);
        $best = $stmt->fetchAll();
        $bestRows = '';
        foreach ($best as $r) {
            $bestRows .= '<tr><td><strong>' . h(trim((string)($r['brand'] . ' ' . $r['model']))) . '</strong></td><td>' . h((string)$r['sold_count']) . '</td></tr>';
        }
        if ($bestRows === '') {
            $bestRows = '<tr><td colspan="2" class="muted">No sales in this range.</td></tr>';
        }

        $stmt = db()->prepare('SELECT u.username,
                                      COUNT(sa.id) AS sales_count,
                                      COALESCE(SUM(sa.selling_price - sa.discount_amount - sa.points_redeemed_amount),0) AS revenue,
                                      COALESCE(SUM((sa.selling_price - sa.discount_amount - sa.points_redeemed_amount) - (p.purchase_price + COALESCE((SELECT SUM(amount) FROM cost_items ci WHERE ci.device_id = d.id),0))),0) AS profit
                               FROM sales sa
                               JOIN devices d ON d.id = sa.device_id
                               JOIN purchases p ON p.device_id = d.id
                               JOIN users u ON u.id = sa.created_by_user_id
                               WHERE p.approval_status = \'APPROVED\' AND sa.sold_at BETWEEN :f AND :t
                               GROUP BY u.id
                               ORDER BY sales_count DESC, revenue DESC
                               LIMIT 5');
        $stmt->execute([':f' => $fromIso, ':t' => $toIso]);
        $staff = $stmt->fetchAll();
        $staffRows = '';
        foreach ($staff as $r) {
            $staffRows .= '<tr><td><strong>' . h((string)$r['username']) . '</strong></td><td>' . h((string)$r['sales_count']) . '</td><td>₹' . h(number_format((float)$r['revenue'], 2)) . '</td><td>₹' . h(number_format((float)$r['profit'], 2)) . '</td></tr>';
        }
        if ($staffRows === '') {
            $staffRows = '<tr><td colspan="4" class="muted">No staff sales in this range.</td></tr>';
        }

        $stmt = db()->prepare('SELECT d.id AS device_id, d.brand, d.model, d.imei_primary, p.purchased_at
                               FROM devices d
                               JOIN purchases p ON p.device_id = d.id
                               WHERE p.approval_status = \'APPROVED\' AND d.status = \'IN_STOCK\'
                               ORDER BY p.purchased_at ASC
                               LIMIT 2000');
        $stmt->execute();
        $inStock = $stmt->fetchAll();

        $warnDays = settings_get_int('aging_warn_days', 30);
        $riskDays = settings_get_int('aging_risk_days', 60);
        $badDays = settings_get_int('aging_bad_days', 90);
        if ($warnDays < 0) $warnDays = 0;
        if ($riskDays < $warnDays) $riskDays = $warnDays;
        if ($badDays < $riskDays) $badDays = $riskDays;

        $agingWarn = 0;
        $agingRisk = 0;
        $agingBad = 0;
        $oldest = [];
        $nowTs = (new DateTimeImmutable('now'))->getTimestamp();
        foreach ($inStock as $r) {
            $ageDays = 0;
            if (!empty($r['purchased_at'])) {
                try {
                    $purchasedAt = new DateTimeImmutable((string)$r['purchased_at']);
                    $ageDays = (int)floor(($nowTs - $purchasedAt->getTimestamp()) / 86400);
                } catch (Throwable $e) {
                    $ageDays = 0;
                }
            }
            if ($ageDays >= $warnDays) $agingWarn++;
            if ($ageDays >= $riskDays) $agingRisk++;
            if ($ageDays >= $badDays) $agingBad++;
            $oldest[] = [
                'age' => $ageDays,
                'device_id' => (int)$r['device_id'],
                'brand' => (string)$r['brand'],
                'model' => (string)$r['model'],
                'imei' => (string)$r['imei_primary'],
                'purchased_at' => (string)$r['purchased_at'],
            ];
        }

        usort($oldest, static fn($a, $b) => ($b['age'] <=> $a['age']));
        $oldestRows = '';
        foreach (array_slice($oldest, 0, 5) as $r) {
            $oldestRows .= '<tr>'
                . '<td><strong>' . h(trim($r['brand'] . ' ' . $r['model'])) . '</strong></td>'
                . '<td><span class="tag">' . h($r['imei']) . '</span></td>'
                . '<td>' . tag_for_age_days((int)$r['age']) . '</td>'
                . '<td class="noprint"><a class="btn secondary" href="?r=device&id=' . (int)$r['device_id'] . '">Open</a></td>'
                . '</tr>';
        }
        if ($oldestRows === '') {
            $oldestRows = '<tr><td colspan="4" class="muted">No in-stock devices.</td></tr>';
        }

        $stmt = db()->prepare('SELECT COUNT(*) AS cnt, SUM(CASE WHEN is_blacklisted = 1 THEN 1 ELSE 0 END) AS blacklisted FROM customers');
        $stmt->execute();
        $custStats = $stmt->fetch() ?: ['cnt' => 0, 'blacklisted' => 0];
        $stmt = db()->prepare('SELECT COALESCE(SUM(points),0) AS pts FROM customer_points');
        $stmt->execute();
        $ptsSum = $stmt->fetch() ?: ['pts' => 0];
        $stmt = db()->prepare('SELECT COUNT(*) AS cnt FROM referral_rewards WHERE status IN (\'PENDING\', \'WAITING_PAYMENT\')');
        $stmt->execute();
        $pendingRewards = $stmt->fetch() ?: ['cnt' => 0];
        $customerZone = '<div class="card zone zone-owner">
            <div class="zone-title">
                <h1>Customer Zone</h1>
                <div class="zone-kpis">
                    <span class="kpi">Customers: ' . h((string)($custStats['cnt'] ?? 0)) . '</span>
                    <span class="kpi">Blacklisted: ' . h((string)($custStats['blacklisted'] ?? 0)) . '</span>
                    <span class="kpi">Wallet Total: ' . h((string)($ptsSum['pts'] ?? 0)) . '</span>
                    <span class="kpi">Referral Pending: ' . h((string)($pendingRewards['cnt'] ?? 0)) . '</span>
                </div>
            </div>
            <div style="height:12px"></div>
            <form method="get" class="grid3">
            <input type="hidden" name="auto_open" value="1">
            <div class="row"><label>Search Customer (Phone)</label><input name="phone" inputmode="tel" placeholder="10-digit phone"></div>
            <div class="row actions dashboard-actions">
                <button class="btn" type="submit" name="r" value="customer">Open</button>
                <span style="width:10px"></span>
                <a class="btn secondary" href="?r=customers">All Customers</a>
                <span style="width:10px"></span>
                <button class="btn highlight" type="submit" name="r" value="inquiry_new">Inquiry</button>
            </div>
            <div class="row actions dashboard-actions">
                <a class="btn secondary" href="?r=referrals">Referrals</a>
                <span style="width:10px"></span>
                <a class="btn secondary" href="?r=payments">Payments</a>
                </div>
            </form>
        </div><div style="height:12px"></div>';

        $tabs = '<div class="noprint actions dashboard-actions" style="margin-bottom:12px">'
            . '<a class="btn' . ($tab === 'overview' ? '' : ' secondary') . '" href="?r=dashboard&tab=overview">Overview</a>'
            . '<a class="btn' . ($tab === 'sales' ? '' : ' secondary') . '" href="?r=dashboard&tab=sales">Sales Insights</a>'
            . '<a class="btn' . ($tab === 'stock' ? '' : ' secondary') . '" href="?r=dashboard&tab=stock">Stock Insights</a>'
            . '</div>';

        $quickActions = '<div class="noprint actions dashboard-actions" style="margin-bottom:12px">'
            . '<a class="btn highlight" href="?r=inquiry_new&auto_open=1">New Inquiry</a>'
            . '<a class="btn secondary" href="?r=inquiries">Inquiries List</a>'
            . '<a class="btn" href="?r=quick_sell">New Sale</a>'
            . '<a class="btn secondary" href="?r=purchase_new">New Purchase</a>'
            . '</div>';

        $overview = $customerZone
            . '<div class="grid3">
                <div class="card"><div class="small muted">Purchases (Approved)</div><div><strong>' . h((string)($purchases['cnt'] ?? 0)) . '</strong></div><div class="small muted">₹' . h(number_format((float)($purchases['total'] ?? 0), 2)) . '</div></div>
                <div class="card"><div class="small muted">Sales</div><div><strong>' . h((string)($sales['cnt'] ?? 0)) . '</strong></div><div class="small muted">₹' . h(number_format((float)($sales['revenue'] ?? 0), 2)) . '</div></div>
                <div class="card"><div class="small muted">Net Profit / Loss</div><div><strong>₹' . h(number_format((float)($profit['profit'] ?? 0), 2)) . '</strong></div><div class="small muted">Pending approvals: ' . h((string)($pending['cnt'] ?? 0)) . '</div></div>
            </div>
            <div style="height:12px"></div>
            <div class="grid3">
                <div class="card"><div class="small muted">In Stock</div><div><strong>' . h((string)$statusMap['IN_STOCK']) . '</strong></div></div>
                <div class="card"><div class="small muted">Under Repair</div><div><strong>' . h((string)$statusMap['UNDER_REPAIR']) . '</strong></div></div>
                <div class="card"><div class="small muted">Reserved</div><div><strong>' . h((string)$statusMap['RESERVED']) . '</strong></div></div>
            </div>';

        $salesTab = '<div class="grid">
            <div class="card">
                <div class="actions" style="justify-content:space-between; margin-bottom:10px">
                    <h1 style="margin:0">Best Sellers (Top 5)</h1>
                    <a class="btn secondary noprint" href="?r=reports">View All</a>
                </div>
                <table><thead><tr><th>Model</th><th>Sold</th></tr></thead><tbody>' . $bestRows . '</tbody></table>
            </div>
            <div class="card">
                <div class="actions" style="justify-content:space-between; margin-bottom:10px">
                    <h1 style="margin:0">Staff Sales (Top 5)</h1>
                    <a class="btn secondary noprint" href="?r=reports">View All</a>
                </div>
                <table><thead><tr><th>User</th><th>Sales</th><th>Revenue</th><th>Profit</th></tr></thead><tbody>' . $staffRows . '</tbody></table>
            </div>
        </div>';

        $stockTab = '<div class="grid3">
                <div class="card"><div class="small muted">Aging Alert (≥' . h((string)$warnDays) . ' days)</div><div><strong>' . h((string)$agingWarn) . '</strong></div></div>
                <div class="card"><div class="small muted">Aging Alert (≥' . h((string)$riskDays) . ' days)</div><div><strong>' . h((string)$agingRisk) . '</strong></div></div>
                <div class="card"><div class="small muted">Aging Alert (≥' . h((string)$badDays) . ' days)</div><div><strong>' . h((string)$agingBad) . '</strong></div><div class="small muted"><a href="?r=reports">Open Aging Report</a></div></div>
            </div>
            <div style="height:12px"></div>
            <div class="card">
                <div class="actions" style="justify-content:space-between; margin-bottom:10px">
                    <h1 style="margin:0">Oldest In-Stock Devices (Top 5)</h1>
                    <a class="btn secondary noprint" href="?r=reports">View All</a>
                </div>
                <table><thead><tr><th>Model</th><th>IMEI</th><th>Age</th><th class="noprint"></th></tr></thead><tbody>' . $oldestRows . '</tbody></table>
            </div>';

        $content = $tab === 'sales' ? $salesTab : ($tab === 'stock' ? $stockTab : $overview);

        $html = '<h1>Owner Dashboard</h1>'
            . $quickActions
            . $tabs
            . $content;

        echo page('Dashboard', $html, $user);
        exit;
    }

    $stmt = db()->prepare('SELECT COUNT(*) AS cnt, COALESCE(SUM(selling_price - discount_amount - points_redeemed_amount),0) AS revenue
                           FROM sales
                           WHERE created_by_user_id = :u AND sold_at BETWEEN :f AND :t');
    $stmt->execute([':u' => (int)$user['id'], ':f' => $fromIso, ':t' => $toIso]);
    $mySales = $stmt->fetch();

        $stmt = db()->prepare('SELECT COUNT(*) AS cnt
                           FROM purchases
                           WHERE created_by_user_id = :u AND approval_status = \'PENDING\' AND purchased_at BETWEEN :f AND :t');
    $stmt->execute([':u' => (int)$user['id'], ':f' => $fromIso, ':t' => $toIso]);
    $myPending = $stmt->fetch();

    $stmt = db()->prepare('SELECT sa.id, sa.sold_at, d.brand, d.model, d.imei_primary, (sa.selling_price - sa.discount_amount - sa.points_redeemed_amount) AS total, COALESCE((SELECT SUM(CASE WHEN type = \'RECEIVED\' THEN amount ELSE -amount END) FROM sale_payments sp WHERE sp.sale_id = sa.id),0) AS paid
                           FROM sales sa
                           JOIN devices d ON d.id = sa.device_id
                           WHERE sa.created_by_user_id = :u AND sa.sold_at BETWEEN :f AND :t
                           ORDER BY sa.id DESC
                           LIMIT 10');
    $stmt->execute([':u' => (int)$user['id'], ':f' => $fromIso, ':t' => $toIso]);
    $rows = $stmt->fetchAll();
    $trs = '';
    foreach ($rows as $r) {
        $trs .= '<tr><td class="small muted">' . h((string)$r['sold_at']) . '</td><td><strong>' . h(trim((string)($r['brand'] . ' ' . $r['model']))) . '</strong></td><td><span class="tag">' . h((string)$r['imei_primary']) . '</span></td><td>' . ($r['total'] > $r['paid'] ? '<span class="tag warn">DUE</span>' : '<span class="tag ok">PAID</span>') . '</td></tr>';
    }
    if ($trs === '') {
        $trs = '<tr><td colspan="4" class="muted">No sales in this range.</td></tr>';
    }

    $stmt = db()->prepare('SELECT p.id AS purchase_id, p.purchased_at, p.approval_status, d.id AS device_id, d.brand, d.model, d.imei_primary
                           FROM purchases p
                           JOIN devices d ON d.id = p.device_id
                           WHERE p.created_by_user_id = :u AND p.purchased_at BETWEEN :f AND :t
                           ORDER BY p.id DESC
                           LIMIT 10');
    $stmt->execute([':u' => (int)$user['id'], ':f' => $fromIso, ':t' => $toIso]);
    $prows = $stmt->fetchAll();
    $ptrs = '';
    foreach ($prows as $r) {
        $tag = '<span class="tag ok">APPROVED</span>';
        if ((string)$r['approval_status'] === 'PENDING') {
            $tag = '<span class="tag warn">PENDING</span>';
        } elseif ((string)$r['approval_status'] === 'REJECTED') {
            $tag = '<span class="tag bad">REJECTED</span>';
        }
        $ptrs .= '<tr><td class="small muted">' . h((string)$r['purchased_at']) . '</td><td><strong>' . h(trim((string)($r['brand'] . ' ' . $r['model']))) . '</strong></td><td><span class="tag">' . h((string)$r['imei_primary']) . '</span></td><td>' . $tag . '</td><td class="noprint"><a class="btn secondary" href="?r=device&id=' . (int)$r['device_id'] . '">Open</a></td></tr>';
    }
    if ($ptrs === '') {
        $ptrs = '<tr><td colspan="5" class="muted">No procurements in this range.</td></tr>';
    }

    $customerZone = '<div class="card zone zone-staff">
        <div class="zone-title">
            <h1>Customer Zone</h1>
            <div class="zone-kpis">
                <span class="kpi">Quick search</span>
                <span class="kpi">Wallet + History</span>
                <span class="kpi">Referral code share</span>
            </div>
        </div>
        <div style="height:12px"></div>
        <form method="get" class="grid3">
        <input type="hidden" name="auto_open" value="1">
        <div class="row"><label>Search Customer (Phone)</label><input name="phone" inputmode="tel" placeholder="10-digit phone"></div>
        <div class="row actions dashboard-actions">
            <button class="btn" type="submit" name="r" value="customer">Open</button>
            <span style="width:10px"></span>
            <a class="btn secondary" href="?r=customers">All Customers</a>
            <span style="width:10px"></span>
            <button class="btn highlight" type="submit" name="r" value="inquiry_new">Inquiry</button>
        </div>
        <div class="row actions dashboard-actions">
            <a class="btn secondary" href="?r=sales">My Sales</a>
            <span style="width:10px"></span>
            <a class="btn secondary" href="?r=inventory">Inventory</a>
            </div>
        </form>
    </div><div style="height:12px"></div>';

    $quickActions = '<div class="noprint actions dashboard-actions" style="margin-bottom:12px">'
        . '<a class="btn highlight" href="?r=inquiry_new&auto_open=1">New Inquiry</a>'
        . '<a class="btn secondary" href="?r=inquiries">Inquiries List</a>'
        . '<a class="btn" href="?r=quick_sell">New Sale</a>'
        . '<a class="btn secondary" href="?r=purchase_new">New Purchase</a>'
        . '</div>';

    $html = '<h1>Staff Dashboard</h1>'
        . $quickActions
        . $customerZone
        . '<div class="grid3">
            <div class="card"><div class="small muted">My Sales</div><div><strong>' . h((string)($mySales['cnt'] ?? 0)) . '</strong></div></div>
            <div class="card"><div class="small muted">My Pending Purchases</div><div><strong>' . h((string)($myPending['cnt'] ?? 0)) . '</strong></div></div>
        </div>
        <div style="height:12px"></div>
        <div class="grid">
            <div class="card">
                <h1 style="margin-top:0">My Recent Sales</h1>
                <table><thead><tr><th>When</th><th>Model</th><th>IMEI</th><th>Status</th></tr></thead><tbody>' . $trs . '</tbody></table>
            </div>
            <div class="card">
                <h1 style="margin-top:0">My Recent Purchases</h1>
                <table><thead><tr><th>When</th><th>Model</th><th>IMEI</th><th>Status</th><th class="noprint"></th></tr></thead><tbody>' . $ptrs . '</tbody></table>
            </div>
        </div>';

    echo page('Dashboard', $html, $user);
    exit;
}

if ($route === 'reports') {
    require_owner($user);

    $now = new DateTimeImmutable('now');
    $tz = $now->getTimezone();

    $fromIn = trim((string)($_GET['from'] ?? ''));
    $toIn = trim((string)($_GET['to'] ?? ''));
    $fromDate = DateTimeImmutable::createFromFormat('Y-m-d', $fromIn, $tz) ?: $now->modify('first day of this month');
    $toDate = DateTimeImmutable::createFromFormat('Y-m-d', $toIn, $tz) ?: $now;
    $fromIso = $fromDate->setTime(0, 0, 0)->format('Y-m-d\TH:i:sP');
    $toIso = $toDate->setTime(23, 59, 59)->format('Y-m-d\TH:i:sP');

    $filters = '<div class="card noprint"><form method="get" class="grid3">
            <input type="hidden" name="r" value="reports">
            <div class="row"><label>From</label><input type="date" name="from" value="' . h($fromDate->format('Y-m-d')) . '"></div>
            <div class="row"><label>To</label><input type="date" name="to" value="' . h($toDate->format('Y-m-d')) . '"></div>
            <div class="row" style="display:flex;align-items:end;">
                <button class="btn" type="submit">Apply</button>
                <span style="width:10px"></span>
                <a class="btn secondary" href="?r=reports">This Month</a>
            </div>
        </form></div><div style="height:12px"></div>';

    $links = '<div class="actions noprint dashboard-actions" style="margin-bottom:12px">'
        . '<a class="btn secondary" href="#purchases">Past Purchases</a>'
        . '<a class="btn secondary" href="#sales">Past Sales</a>'
        . '<a class="btn secondary" href="#repairs">Repaired</a>'
        . '<a class="btn secondary" href="#inquiries">Inquiries</a>'
        . '<a class="btn secondary" href="#inventory">Current Inventory</a>'
        . '</div>';

    $stmt = db()->prepare('SELECT p.id, p.purchased_at, p.purchase_price, p.approval_status,
                                  d.brand, d.model, d.variant, d.imei_primary,
                                  u.username
                           FROM purchases p
                           JOIN devices d ON d.id = p.device_id
                           LEFT JOIN users u ON u.id = p.created_by_user_id
                           WHERE p.purchased_at BETWEEN :f AND :t
                           ORDER BY p.id DESC
                           LIMIT 400');
    $stmt->execute([':f' => $fromIso, ':t' => $toIso]);
    $purchaseRows = $stmt->fetchAll();
    $purchaseTrs = '';
    foreach ($purchaseRows as $r) {
        $status = (string)($r['approval_status'] ?? '');
        $statusTag = $status === 'APPROVED'
            ? '<span class="tag ok">APPROVED</span>'
            : ($status === 'REJECTED' ? '<span class="tag bad">REJECTED</span>' : '<span class="tag warn">PENDING</span>');
        $label = trim((string)($r['brand'] . ' ' . $r['model'] . ' ' . (string)($r['variant'] ?? '')));
        $purchaseTrs .= '<tr>'
            . '<td class="small muted">' . h((string)$r['purchased_at']) . '</td>'
            . '<td><strong>' . h($label) . '</strong></td>'
            . '<td><span class="tag">' . h((string)$r['imei_primary']) . '</span></td>'
            . '<td>?' . h(number_format((float)$r['purchase_price'], 2)) . '</td>'
            . '<td>' . $statusTag . '</td>'
            . '<td class="small muted">' . h((string)($r['username'] ?? '')) . '</td>'
            . '</tr>';
    }
    if ($purchaseTrs === '') {
        $purchaseTrs = '<tr><td colspan="6" class="muted">No purchases in this range.</td></tr>';
    }

    $stmt = db()->prepare('SELECT sa.id AS sale_id, sa.sold_at, sa.customer_name, sa.customer_phone,
                                  sa.selling_price, sa.discount_amount, sa.points_redeemed_amount,
                                  d.brand, d.model, d.variant, d.imei_primary,
                                  COALESCE((SELECT SUM(CASE WHEN type = \'RECEIVED\' THEN amount ELSE -amount END)
                                            FROM sale_payments sp WHERE sp.sale_id = sa.id),0) AS paid
                           FROM sales sa
                           JOIN devices d ON d.id = sa.device_id
                           WHERE sa.sold_at BETWEEN :f AND :t
                           ORDER BY sa.id DESC
                           LIMIT 400');
    $stmt->execute([':f' => $fromIso, ':t' => $toIso]);
    $saleRows = $stmt->fetchAll();
    $saleTrs = '';
    foreach ($saleRows as $r) {
        $total = (float)$r['selling_price'] - (float)$r['discount_amount'] - (float)$r['points_redeemed_amount'];
        $paid = (float)$r['paid'];
        $bal = $total - $paid;
        $tag = $bal > 0.001 ? '<span class="tag warn">DUE</span>' : '<span class="tag ok">PAID</span>';
        $label = trim((string)($r['brand'] . ' ' . $r['model'] . ' ' . (string)($r['variant'] ?? '')));
        $saleTrs .= '<tr>'
            . '<td><strong>#' . h((string)$r['sale_id']) . '</strong><div class="small muted">' . h((string)$r['sold_at']) . '</div></td>'
            . '<td><strong>' . h($label) . '</strong><div class="small muted"><span class="tag">' . h((string)$r['imei_primary']) . '</span></div></td>'
            . '<td>' . h((string)($r['customer_phone'] ?? '')) . '<div class="small muted">' . h((string)($r['customer_name'] ?? '')) . '</div></td>'
            . '<td>' . $tag . '</td>'
            . '<td>?' . h(number_format($total, 2)) . '</td>'
            . '<td>?' . h(number_format($paid, 2)) . '</td>'
            . '<td><strong>?' . h(number_format(max(0, $bal), 2)) . '</strong></td>'
            . '<td class="noprint"><a class="btn secondary" href="?r=invoice&id=' . (int)$r['sale_id'] . '">Invoice</a></td>'
            . '</tr>';
    }
    if ($saleTrs === '') {
        $saleTrs = '<tr><td colspan="8" class="muted">No sales in this range.</td></tr>';
    }

    $stmt = db()->prepare('SELECT ci.id, ci.type, ci.amount, ci.notes, ci.created_at,
                                  d.brand, d.model, d.variant, d.imei_primary,
                                  u.username
                           FROM cost_items ci
                           JOIN devices d ON d.id = ci.device_id
                           LEFT JOIN users u ON u.id = ci.created_by_user_id
                           WHERE ci.created_at BETWEEN :f AND :t
                           ORDER BY ci.id DESC
                           LIMIT 400');
    $stmt->execute([':f' => $fromIso, ':t' => $toIso]);
    $repairRows = $stmt->fetchAll();
    $repairTrs = '';
    foreach ($repairRows as $r) {
        $label = trim((string)($r['brand'] . ' ' . $r['model'] . ' ' . (string)($r['variant'] ?? '')));
        $repairTrs .= '<tr>'
            . '<td class="small muted">' . h((string)$r['created_at']) . '</td>'
            . '<td><strong>' . h($label) . '</strong></td>'
            . '<td><span class="tag">' . h((string)$r['imei_primary']) . '</span></td>'
            . '<td>' . h((string)$r['type']) . '</td>'
            . '<td>?' . h(number_format((float)$r['amount'], 2)) . '</td>'
            . '<td class="small muted">' . h((string)($r['notes'] ?? '')) . '</td>'
            . '<td class="small muted">' . h((string)($r['username'] ?? '')) . '</td>'
            . '</tr>';
    }
    if ($repairTrs === '') {
        $repairTrs = '<tr><td colspan="7" class="muted">No repair costs in this range.</td></tr>';
    }

    $stmt = db()->prepare('SELECT i.id, i.status, i.customer_phone, i.customer_name, i.item_type, i.item_desc, i.notes, i.created_at,
                                  u.username
                           FROM inquiries i
                           LEFT JOIN users u ON u.id = i.created_by_user_id
                           WHERE i.created_at BETWEEN :f AND :t
                           ORDER BY i.id DESC
                           LIMIT 400');
    $stmt->execute([':f' => $fromIso, ':t' => $toIso]);
    $inqRows = $stmt->fetchAll();
    $inqTrs = '';
    foreach ($inqRows as $r) {
        $tag = (string)$r['status'] === 'CLOSED' ? '<span class="tag ok">CLOSED</span>' : '<span class="tag warn">OPEN</span>';
        $inqTrs .= '<tr>'
            . '<td><strong>#' . h((string)$r['id']) . '</strong><div class="small muted">' . h((string)$r['created_at']) . '</div></td>'
            . '<td>' . $tag . '</td>'
            . '<td>' . h((string)($r['customer_phone'] ?? '')) . '<div class="small muted">' . h((string)($r['customer_name'] ?? '')) . '</div></td>'
            . '<td><strong>' . h((string)$r['item_type']) . '</strong><div class="small muted">' . h((string)$r['item_desc']) . '</div></td>'
            . '<td class="small muted">' . h((string)($r['notes'] ?? '')) . '</td>'
            . '<td class="small muted">' . h((string)($r['username'] ?? '')) . '</td>'
            . '</tr>';
    }
    if ($inqTrs === '') {
        $inqTrs = '<tr><td colspan="6" class="muted">No inquiries in this range.</td></tr>';
    }

    $stmt = db()->prepare('SELECT d.id, d.brand, d.model, d.variant, d.imei_primary, d.status, p.purchased_at, p.purchase_price
                           FROM devices d
                           JOIN purchases p ON p.device_id = d.id
                           WHERE p.approval_status = \'APPROVED\'
                             AND d.status <> \'SOLD\'
                             AND d.is_archived = 0 AND p.is_archived = 0
                           ORDER BY p.purchased_at ASC
                           LIMIT 2000');
    $stmt->execute();
    $invRows = $stmt->fetchAll();
    $invTrs = '';
    foreach ($invRows as $r) {
        $label = trim((string)($r['brand'] . ' ' . $r['model'] . ' ' . (string)($r['variant'] ?? '')));
        $invTrs .= '<tr>'
            . '<td><strong>' . h($label) . '</strong></td>'
            . '<td><span class="tag">' . h((string)$r['imei_primary']) . '</span></td>'
            . '<td>' . tag_for_status((string)($r['status'] ?? '')) . '</td>'
            . '<td>?' . h(number_format((float)$r['purchase_price'], 2)) . '</td>'
            . '<td class="small muted">' . h((string)$r['purchased_at']) . '</td>'
            . '<td class="noprint"><a class="btn secondary" href="?r=device&id=' . (int)$r['id'] . '">Open</a></td>'
            . '</tr>';
    }
    if ($invTrs === '') {
        $invTrs = '<tr><td colspan="6" class="muted">No current inventory.</td></tr>';
    }

    $html = '<h1>Reports Hub</h1>'
        . $filters
        . $links
        . '<div class="card" id="purchases">
            <h1 style="margin-top:0">Past Purchase Report</h1>
            <table><thead><tr><th>When</th><th>Device</th><th>IMEI</th><th>Buy</th><th>Status</th><th>User</th></tr></thead><tbody>' . $purchaseTrs . '</tbody></table>
        </div>
        <div style="height:12px"></div>
        <div class="card" id="sales">
            <h1 style="margin-top:0">Past Sales Report</h1>
            <table><thead><tr><th>Invoice</th><th>Device</th><th>Customer</th><th>Status</th><th>Total</th><th>Paid</th><th>Balance</th><th class="noprint"></th></tr></thead><tbody>' . $saleTrs . '</tbody></table>
        </div>
        <div style="height:12px"></div>
        <div class="card" id="repairs">
            <h1 style="margin-top:0">Repaired Report</h1>
            <table><thead><tr><th>When</th><th>Device</th><th>IMEI</th><th>Type</th><th>Amount</th><th>Notes</th><th>User</th></tr></thead><tbody>' . $repairTrs . '</tbody></table>
        </div>
        <div style="height:12px"></div>
        <div class="card" id="inquiries">
            <h1 style="margin-top:0">Inquiry Report</h1>
            <table><thead><tr><th>ID</th><th>Status</th><th>Customer</th><th>Item</th><th>Notes</th><th>User</th></tr></thead><tbody>' . $inqTrs . '</tbody></table>
        </div>
        <div style="height:12px"></div>
        <div class="card" id="inventory">
            <h1 style="margin-top:0">Current Inventory Report</h1>
            <div class="small muted">Live inventory (not filtered by date range).</div>
            <div style="height:8px"></div>
            <table><thead><tr><th>Device</th><th>IMEI</th><th>Status</th><th>Buy</th><th>Purchased</th><th class="noprint"></th></tr></thead><tbody>' . $invTrs . '</tbody></table>
        </div>';

    echo page('Reports Hub', $html, $user);
    exit;
}

if ($route === 'payments') {
    require_owner($user);

    $now = new DateTimeImmutable('now');
    $tz = $now->getTimezone();

    $fromIn = trim((string)($_GET['from'] ?? ''));
    $toIn = trim((string)($_GET['to'] ?? ''));
    $fromDate = DateTimeImmutable::createFromFormat('Y-m-d', $fromIn, $tz) ?: $now->modify('first day of this month');
    $toDate = DateTimeImmutable::createFromFormat('Y-m-d', $toIn, $tz) ?: $now;
    $fromIso = $fromDate->setTime(0, 0, 0)->format('Y-m-d\TH:i:sP');
    $toIso = $toDate->setTime(23, 59, 59)->format('Y-m-d\TH:i:sP');

    $filters = '<div class="card noprint"><form method="get" class="grid3">
            <input type="hidden" name="r" value="payments">
            <div class="row"><label>From</label><input type="date" name="from" value="' . h($fromDate->format('Y-m-d')) . '"></div>
            <div class="row"><label>To</label><input type="date" name="to" value="' . h($toDate->format('Y-m-d')) . '"></div>
            <div class="row" style="display:flex;align-items:end;">
                <button class="btn" type="submit">Apply</button>
                <span style="width:10px"></span>
                <a class="btn secondary" href="?r=payments">This Month</a>
            </div>
        </form></div><div style="height:12px"></div>';

    $stmt = db()->prepare('SELECT COUNT(*) AS cnt,
                                  COALESCE(SUM(CASE WHEN type = \'RECEIVED\' THEN amount ELSE -amount END),0) AS net
                           FROM sale_payments
                           WHERE received_at BETWEEN :f AND :t');
    $stmt->execute([':f' => $fromIso, ':t' => $toIso]);
    $summary = $stmt->fetch();

    $stmt = db()->prepare('SELECT method,
                                  COALESCE(SUM(CASE WHEN type = \'RECEIVED\' THEN amount ELSE -amount END),0) AS net
                           FROM sale_payments
                           WHERE received_at BETWEEN :f AND :t
                           GROUP BY method
                           ORDER BY net DESC');
    $stmt->execute([':f' => $fromIso, ':t' => $toIso]);
    $byMethod = $stmt->fetchAll();
    $mRows = '';
    foreach ($byMethod as $r) {
        $mRows .= '<tr><td><span class="tag">' . h((string)$r['method']) . '</span></td><td><strong>₹' . h(number_format((float)$r['net'], 2)) . '</strong></td></tr>';
    }
    if ($mRows === '') {
        $mRows = '<tr><td colspan="2" class="muted">No payments in this range.</td></tr>';
    }

    $stmt = db()->prepare('SELECT u.username,
                                  COUNT(sp.id) AS txns,
                                  COALESCE(SUM(CASE WHEN sp.type = \'RECEIVED\' THEN sp.amount ELSE -sp.amount END),0) AS net
                           FROM sale_payments sp
                           JOIN users u ON u.id = sp.created_by_user_id
                           WHERE sp.received_at BETWEEN :f AND :t
                           GROUP BY u.id
                           ORDER BY net DESC');
    $stmt->execute([':f' => $fromIso, ':t' => $toIso]);
    $byStaff = $stmt->fetchAll();
    $sRows = '';
    foreach ($byStaff as $r) {
        $sRows .= '<tr><td><strong>' . h((string)$r['username']) . '</strong></td><td>' . h((string)$r['txns']) . '</td><td><strong>₹' . h(number_format((float)$r['net'], 2)) . '</strong></td></tr>';
    }
    if ($sRows === '') {
        $sRows = '<tr><td colspan="3" class="muted">No collections in this range.</td></tr>';
    }

    $stmt = db()->prepare('SELECT sa.id AS sale_id, sa.sold_at, sa.customer_name, sa.customer_phone,
                                  d.brand, d.model, d.imei_primary,
                                  (sa.selling_price - sa.discount_amount - sa.points_redeemed_amount) AS total,
                                  COALESCE((SELECT SUM(CASE WHEN type = \'RECEIVED\' THEN amount ELSE -amount END) FROM sale_payments sp WHERE sp.sale_id = sa.id),0) AS paid
                           FROM sales sa
                           JOIN devices d ON d.id = sa.device_id
                           WHERE sa.sold_at BETWEEN :f AND :t
                           ORDER BY sa.id DESC
                           LIMIT 500');
    $stmt->execute([':f' => $fromIso, ':t' => $toIso]);
    $dueRows = '';
    foreach ($stmt->fetchAll() as $r) {
        $bal = (float)$r['total'] - (float)$r['paid'];
        if ($bal <= 0.001) {
            continue;
        }
        $dueRows .= '<tr>'
            . '<td class="small muted">' . h((string)$r['sold_at']) . '</td>'
            . '<td><strong>' . h(trim((string)($r['brand'] . ' ' . $r['model']))) . '</strong><div class="small muted"><span class="tag">' . h((string)$r['imei_primary']) . '</span></div></td>'
            . '<td>' . h((string)($r['customer_phone'] ?? '')) . '<div class="small muted">' . h((string)($r['customer_name'] ?? '')) . '</div></td>'
            . '<td>₹' . h(number_format((float)$r['total'], 2)) . '</td>'
            . '<td>₹' . h(number_format((float)$r['paid'], 2)) . '</td>'
            . '<td><strong>₹' . h(number_format($bal, 2)) . '</strong></td>'
            . '<td class="noprint"><a class="btn secondary" href="?r=invoice&id=' . (int)$r['sale_id'] . '">Open</a></td>'
            . '</tr>';
    }
    if ($dueRows === '') {
        $dueRows = '<tr><td colspan="7" class="muted">No outstanding dues in this date range.</td></tr>';
    }

    $html = '<h1>Payments & Dues</h1>'
        . $filters
        . '<div class="grid3">
            <div class="card"><div class="small muted">Transactions</div><div><strong>' . h((string)($summary['cnt'] ?? 0)) . '</strong></div></div>
            <div class="card"><div class="small muted">Net Collection</div><div><strong>₹' . h(number_format((float)($summary['net'] ?? 0), 2)) . '</strong></div></div>
            <div class="card"><div class="small muted">Tip</div><div class="small muted">Use this to match cash/UPI with your daily closing.</div></div>
        </div>
        <div style="height:12px"></div>
        <div class="grid">
            <div class="card">
                <h1 style="margin-top:0">By Method</h1>
                <table><thead><tr><th>Method</th><th>Net</th></tr></thead><tbody>' . $mRows . '</tbody></table>
            </div>
            <div class="card">
                <h1 style="margin-top:0">By Staff</h1>
                <table><thead><tr><th>User</th><th>Txns</th><th>Net</th></tr></thead><tbody>' . $sRows . '</tbody></table>
            </div>
        </div>
        <div style="height:12px"></div>
        <div class="card">
            <h1 style="margin-top:0">Outstanding Dues (Sales)</h1>
            <table><thead><tr><th>Date</th><th>Device</th><th>Customer</th><th>Total</th><th>Paid</th><th>Balance</th><th class="noprint"></th></tr></thead><tbody>' . $dueRows . '</tbody></table>
        </div>';

    echo page('Payments', $html, $user);
    exit;
}

if ($route === 'customers') {
    $q = trim((string)($_GET['q'] ?? ''));
    $onlyBlacklisted = (int)($_GET['blacklisted'] ?? 0) === 1;

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $phoneIn = trim((string)($_POST['phone'] ?? ''));
        $name = trim((string)($_POST['name'] ?? ''));
        $notes = trim((string)($_POST['notes'] ?? ''));
        $c = customer_find_or_create_by_phone($phoneIn, $name !== '' ? $name : null);
        if (!$c) {
            flash_set('error', 'Invalid phone number.');
            redirect('?r=customers');
        }
        if ($notes !== '') {
            db()->prepare('UPDATE customers SET notes = :n WHERE id = :id')->execute([':n' => $notes, ':id' => (int)$c['id']]);
        }
        flash_set('ok', 'Customer saved.');
        redirect('?r=customer&phone=' . urlencode((string)$c['phone']));
    }

    $where = [];
    $params = [];
    if ($q !== '') {
        $where[] = '(phone LIKE :q OR name LIKE :q)';
        $params[':q'] = '%' . $q . '%';
    }
    if ($onlyBlacklisted) {
        $where[] = 'is_blacklisted = 1';
    }
    $sql = 'SELECT id, phone, name, is_blacklisted, created_at
            FROM customers';
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY id DESC LIMIT 300';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $earnBp = settings_get_int('referral_earn_rate_bp', 50);
    $redeemPct = settings_get_int('referral_max_redeem_pct', 5);
    $delayDays = settings_get_int('referral_credit_delay_days', 3);
    if ($earnBp < 0) $earnBp = 0;
    if ($earnBp > 10000) $earnBp = 10000;
    if ($redeemPct < 0) $redeemPct = 0;
    if ($redeemPct > 100) $redeemPct = 100;
    if ($delayDays < 0) $delayDays = 0;
    $earnPct = $earnBp / 100;

    $trs = '';
    foreach ($rows as $r) {
        $cid = (int)$r['id'];
        $pts = customer_points_balance($cid);
        $stmt2 = db()->prepare('SELECT code, is_active FROM referral_codes WHERE customer_id = :id');
        $stmt2->execute([':id' => $cid]);
        $rc = $stmt2->fetch();
        $code = $rc && (int)($rc['is_active'] ?? 0) === 1 ? (string)$rc['code'] : '';
        $tag = (int)($r['is_blacklisted'] ?? 0) === 1 ? '<span class="tag bad">BLACKLISTED</span>' : '<span class="tag ok">ACTIVE</span>';
        $waBtn = '';
        if ($code !== '' && (int)($r['is_blacklisted'] ?? 0) !== 1) {
            $msg = 'Hi! Your SATYAM MOBILE referral code is ' . $code . '. Share it with friends. Earn ' . number_format($earnPct, 2) . '% points credited after ' . $delayDays . ' days. 1 point = ₹1 discount. Max redeem ' . $redeemPct . '% per bill.';
            $waBtn = '<a class="btn secondary" target="_blank" rel="noopener" href="' . h(whatsapp_customer_url((string)$r['phone'], $msg)) . '">WhatsApp Code</a>';
        }
        $trs .= '<tr>'
            . '<td><strong>' . h((string)$r['phone']) . '</strong><div class="small muted">' . h((string)($r['name'] ?? '')) . '</div></td>'
            . '<td>' . $tag . '</td>'
            . '<td><strong>' . h((string)$pts) . '</strong></td>'
            . '<td>' . ($code !== '' ? '<span class="tag ok">' . h($code) . '</span>' : '<span class="muted">—</span>') . '</td>'
            . '<td class="noprint" style="white-space:nowrap">'
            . '<a class="btn secondary" href="?r=customer&phone=' . urlencode((string)$r['phone']) . '">Open</a> '
            . '<a class="btn secondary" href="?r=inquiry_new&auto_open=1&phone=' . urlencode((string)$r['phone']) . '">Inquiry</a> '
            . $waBtn
            . '</td>'
            . '</tr>';
    }
    if ($trs === '') {
        $trs = '<tr><td colspan="5" class="muted">No customers found.</td></tr>';
    }

    $filters = '<div class="card noprint"><form method="get" class="grid3">
        <input type="hidden" name="r" value="customers">
        <div class="row"><label>Search</label><input name="q" value="' . h($q) . '" placeholder="Phone or name"></div>
        <div class="row"><label>Blacklisted</label>
            <select name="blacklisted">
                <option value="0"' . (!$onlyBlacklisted ? ' selected' : '') . '>All</option>
                <option value="1"' . ($onlyBlacklisted ? ' selected' : '') . '>Only blacklisted</option>
            </select>
        </div>
        <div class="row" style="display:flex;align-items:end;">
            <button class="btn" type="submit">Apply</button>
            <span style="width:10px"></span>
            <a class="btn secondary" href="?r=customers">Reset</a>
        </div>
    </form></div><div style="height:12px"></div>';

    $add = '<div class="card noprint"><h1 style="margin-top:0">Add / Update Customer</h1>
        <form method="post">
            <div class="grid">
                <div class="row"><label>Phone</label><input name="phone" inputmode="tel" required></div>
                <div class="row"><label>Name (optional)</label><input name="name"></div>
            </div>
            <div class="row"><label>Notes (optional)</label><textarea name="notes"></textarea></div>
            <div class="actions"><button class="btn" type="submit">Save</button></div>
        </form>
    </div><div style="height:12px"></div>';

    $html = '<h1>Customers</h1>' . $filters . $add
        . '<div class="card"><table><thead><tr><th>Customer</th><th>Status</th><th>Wallet</th><th>Referral</th><th class="noprint"></th></tr></thead><tbody>' . $trs . '</tbody></table></div>';
    echo page('Customers', $html, $user);
    exit;
}

if ($route === 'customer') {
    $phoneIn = trim((string)($_GET['phone'] ?? ''));
    $phone = normalize_phone($phoneIn);
    if ($phone === '') {
        redirect('?r=customers');
    }
    $stmt = db()->prepare('SELECT * FROM customers WHERE phone = :p');
    $stmt->execute([':p' => $phone]);
    $c = $stmt->fetch();
    if (!$c) {
        flash_set('error', 'Customer not found.');
        redirect('?r=customers&q=' . urlencode($phoneIn));
    }

    $cid = (int)$c['id'];
    $points = customer_points_balance($cid);
    $rc = referral_code_for_customer($cid);
    $code = $rc ? (string)($rc['code'] ?? '') : '';
    $activeCode = $rc && (int)($rc['is_active'] ?? 0) === 1;
    $isBlacklisted = (int)($c['is_blacklisted'] ?? 0) === 1;

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $name = trim((string)($_POST['name'] ?? ''));
        $notes = trim((string)($_POST['notes'] ?? ''));
        $updates = ['name' => ($name !== '' ? $name : null), 'notes' => ($notes !== '' ? $notes : null)];
        $sql = 'UPDATE customers SET name = :n, notes = :no';
        $params = [':n' => $updates['name'], ':no' => $updates['notes'], ':id' => $cid];
        if (is_owner($user)) {
            $bl = (int)($_POST['is_blacklisted'] ?? 0) === 1 ? 1 : 0;
            $reason = trim((string)($_POST['blacklist_reason'] ?? ''));
            $sql .= ', is_blacklisted = :b, blacklist_reason = :r';
            $params[':b'] = $bl;
            $params[':r'] = ($reason !== '' ? $reason : null);
        }
        $sql .= ' WHERE id = :id';
        db()->prepare($sql)->execute($params);
        audit((int)$user['id'], 'customer_updated', 'CUSTOMER', $cid, ['phone' => $phone]);
        flash_set('ok', 'Customer updated.');
        redirect('?r=customer&phone=' . urlencode($phone));
    }

    $ledgerRows = '';
    $stmt = db()->prepare('SELECT type, points, sale_id, note, created_at FROM customer_points WHERE customer_id = :id ORDER BY id DESC LIMIT 50');
    $stmt->execute([':id' => $cid]);
    foreach ($stmt->fetchAll() as $r) {
        $sign = (int)$r['points'] >= 0 ? '+' : '';
        $ledgerRows .= '<tr><td class="small muted">' . h((string)$r['created_at']) . '</td><td><span class="tag">' . h((string)$r['type']) . '</span></td><td><strong>' . h($sign . (string)$r['points']) . '</strong></td><td>' . h((string)($r['sale_id'] ?? '')) . '</td><td>' . h((string)($r['note'] ?? '')) . '</td></tr>';
    }
    if ($ledgerRows === '') {
        $ledgerRows = '<tr><td colspan="5" class="muted">No points history.</td></tr>';
    }

    $salesRows = '';
    $stmt = db()->prepare('SELECT sa.id, sa.sold_at, sa.customer_phone, sa.selling_price, sa.discount_amount, sa.points_redeemed_amount,
                                  d.brand, d.model, d.imei_primary
                           FROM sales sa
                           JOIN devices d ON d.id = sa.device_id
                           WHERE sa.customer_id = :cid OR sa.customer_phone = :p
                           ORDER BY sa.id DESC
                           LIMIT 50');
    $stmt->execute([':cid' => $cid, ':p' => $phone]);
    foreach ($stmt->fetchAll() as $r) {
        $total = (float)$r['selling_price'] - (float)$r['discount_amount'] - (float)($r['points_redeemed_amount'] ?? 0);
        $stmt2 = db()->prepare('SELECT COALESCE(SUM(CASE WHEN type = \'RECEIVED\' THEN amount ELSE -amount END),0) AS paid FROM sale_payments WHERE sale_id = :id');
        $stmt2->execute([':id' => (int)$r['id']]);
        $paid = (float)($stmt2->fetch()['paid'] ?? 0);
        $bal = $total - $paid;
        $tag = $bal > 0.001 ? '<span class="tag warn">DUE</span>' : '<span class="tag ok">PAID</span>';
        $salesRows .= '<tr>'
            . '<td><strong>#' . h((string)$r['id']) . '</strong><div class="small muted">' . h((string)$r['sold_at']) . '</div></td>'
            . '<td><strong>' . h(trim((string)($r['brand'] . ' ' . $r['model']))) . '</strong><div class="small muted"><span class="tag">' . h((string)$r['imei_primary']) . '</span></div></td>'
            . '<td>' . $tag . '</td>'
            . '<td>₹' . h(number_format($total, 2)) . '</td>'
            . '<td>₹' . h(number_format($paid, 2)) . '</td>'
            . '<td><strong>₹' . h(number_format(max(0, $bal), 2)) . '</strong></td>'
            . '<td class="noprint"><a class="btn secondary" href="?r=invoice&id=' . (int)$r['id'] . '">Invoice</a></td>'
            . '</tr>';
    }
    if ($salesRows === '') {
        $salesRows = '<tr><td colspan="7" class="muted">No sales for this customer.</td></tr>';
    }

    $earnBp = settings_get_int('referral_earn_rate_bp', 50);
    $redeemPct = settings_get_int('referral_max_redeem_pct', 5);
    $delayDays = settings_get_int('referral_credit_delay_days', 3);
    if ($earnBp < 0) $earnBp = 0;
    if ($earnBp > 10000) $earnBp = 10000;
    if ($redeemPct < 0) $redeemPct = 0;
    if ($redeemPct > 100) $redeemPct = 100;
    if ($delayDays < 0) $delayDays = 0;
    $earnPct = $earnBp / 100;

    $waBtn = '';
    if ($code !== '' && $activeCode && !$isBlacklisted) {
        $msg = 'Hi! Your SATYAM MOBILE referral code is ' . $code . '. Share it with friends. Earn ' . number_format($earnPct, 2) . '% points credited after ' . $delayDays . ' days. 1 point = ₹1 discount. Max redeem ' . $redeemPct . '% per bill.';
        $waBtn = '<a class="btn" target="_blank" rel="noopener" href="' . h(whatsapp_customer_url($phone, $msg)) . '">WhatsApp Referral Code</a>';
    }

    $statusTag = $isBlacklisted ? '<span class="tag bad">BLACKLISTED</span>' : '<span class="tag ok">ACTIVE</span>';
    $refTag = $activeCode ? '<span class="tag ok">' . h($code) . '</span>' : ($code !== '' ? '<span class="tag bad">' . h($code) . '</span>' : '<span class="muted">No code</span>');

    $blacklistForm = '';
    if (is_owner($user)) {
        $blacklistForm = '<div class="grid">
            <div class="row">
                <label>Blacklisted</label>
                <select name="is_blacklisted">
                    <option value="0"' . (!$isBlacklisted ? ' selected' : '') . '>No</option>
                    <option value="1"' . ($isBlacklisted ? ' selected' : '') . '>Yes</option>
                </select>
            </div>
            <div class="row">
                <label>Blacklist Reason (optional)</label>
                <input name="blacklist_reason" value="' . h((string)($c['blacklist_reason'] ?? '')) . '">
            </div>
        </div>';
    }

    $html = '<h1>Customer</h1>
        <div class="card">
            <div class="actions noprint" style="margin-bottom:12px">
                <a class="btn secondary" href="?r=customers">Back</a>
                ' . (is_owner($user) ? '<a class="btn secondary" href="?r=referrals&phone=' . urlencode($phone) . '">Open Referrals</a>' : '') . '
                <a class="btn secondary" href="?r=inquiry_new&auto_open=1&phone=' . urlencode($phone) . '">New Inquiry</a>
                <a class="btn secondary" href="?r=inquiries&q=' . urlencode($phone) . '">Inquiries</a>
                ' . $waBtn . '
            </div>
            <div class="grid3">
                <div><div class="small muted">Phone</div><div><strong>' . h($phone) . '</strong></div></div>
                <div><div class="small muted">Status</div><div>' . $statusTag . '</div></div>
                <div><div class="small muted">Wallet Points</div><div><strong>' . h((string)$points) . '</strong></div></div>
            </div>
            <div style="height:10px"></div>
            <div class="grid3">
                <div><div class="small muted">Referral Code</div><div>' . $refTag . '</div></div>
                <div><div class="small muted">Redeem Limit</div><div><strong>' . h((string)$redeemPct) . '%</strong> <span class="small muted">(per bill)</span></div></div>
                <div><div class="small muted">Earn Rate</div><div><strong>' . h(number_format($earnPct, 2)) . '%</strong> <span class="small muted">(credited after ' . h((string)$delayDays) . ' days)</span></div></div>
            </div>
            <div style="height:14px"></div>
            <form method="post">
                <div class="grid">
                    <div class="row"><label>Name (optional)</label><input name="name" value="' . h((string)($c['name'] ?? '')) . '"></div>
                    <div class="row"><label>Notes (optional)</label><input name="notes" value="' . h((string)($c['notes'] ?? '')) . '"></div>
                </div>
                ' . $blacklistForm . '
                <div class="actions"><button class="btn" type="submit">Save</button></div>
            </form>
        </div>
        <div style="height:12px"></div>
        <div class="grid">
            <div class="card">
                <h1 style="margin-top:0">Points History</h1>
                <table><thead><tr><th>When</th><th>Type</th><th>Points</th><th>Sale</th><th>Note</th></tr></thead><tbody>' . $ledgerRows . '</tbody></table>
            </div>
            <div class="card">
                <h1 style="margin-top:0">Purchase History</h1>
                <table><thead><tr><th>Invoice</th><th>Device</th><th>Status</th><th>Total</th><th>Paid</th><th>Balance</th><th class="noprint"></th></tr></thead><tbody>' . $salesRows . '</tbody></table>
            </div>
        </div>';
    echo page('Customer', $html, $user);
    exit;
}

if ($route === 'referrals') {
    require_owner($user);

    $phoneIn = trim((string)($_GET['phone'] ?? ''));
    $phone = normalize_phone($phoneIn);
    $customer = null;
    $codeRow = null;
    $points = 0;
    $ledgerRows = '';
    $rewardRows = '';

    if ($phone !== '') {
        $stmt = db()->prepare('SELECT id, phone, name, is_blacklisted, created_at FROM customers WHERE phone = :p');
        $stmt->execute([':p' => $phone]);
        $customer = $stmt->fetch();
        if ($customer) {
            $cid = (int)$customer['id'];
            $points = customer_points_balance($cid);
            $codeRow = referral_code_for_customer($cid);

            $stmt = db()->prepare('SELECT type, points, sale_id, note, created_at FROM customer_points WHERE customer_id = :id ORDER BY id DESC LIMIT 30');
            $stmt->execute([':id' => $cid]);
            $rows = $stmt->fetchAll();
            foreach ($rows as $r) {
                $sign = (int)$r['points'] >= 0 ? '+' : '';
                $ledgerRows .= '<tr><td class="small muted">' . h((string)$r['created_at']) . '</td><td><span class="tag">' . h((string)$r['type']) . '</span></td><td><strong>' . h($sign . (string)$r['points']) . '</strong></td><td>' . h((string)($r['sale_id'] ?? '')) . '</td><td>' . h((string)($r['note'] ?? '')) . '</td></tr>';
            }
            if ($ledgerRows === '') {
                $ledgerRows = '<tr><td colspan="5" class="muted">No points history.</td></tr>';
            }

            $stmt = db()->prepare('SELECT rr.sale_id, rr.code, rr.points, rr.status, rr.available_at, rr.created_at
                                   FROM referral_rewards rr
                                   WHERE rr.referrer_customer_id = :id
                                   ORDER BY rr.id DESC
                                   LIMIT 30');
            $stmt->execute([':id' => $cid]);
            $rows = $stmt->fetchAll();
            foreach ($rows as $r) {
                $rewardRows .= '<tr><td>' . h((string)$r['sale_id']) . '</td><td><span class="tag">' . h((string)$r['code']) . '</span></td><td><strong>' . h((string)$r['points']) . '</strong></td><td><span class="tag">' . h((string)$r['status']) . '</span></td><td class="small muted">' . h((string)$r['available_at']) . '</td></tr>';
            }
            if ($rewardRows === '') {
                $rewardRows = '<tr><td colspan="5" class="muted">No referral rewards.</td></tr>';
            }
        }
    }

    $codeHtml = '<span class="muted">No referral code yet.</span>';
    $codeActions = '';
    if ($customer) {
        $cid = (int)$customer['id'];
        $isBlacklisted = (int)($customer['is_blacklisted'] ?? 0) === 1;
        if ($codeRow) {
            $active = (int)($codeRow['is_active'] ?? 0) === 1;
            $codeHtml = '<span class="tag ok">' . h((string)$codeRow['code']) . '</span> ' . ($active ? '<span class="tag ok">ACTIVE</span>' : '<span class="tag bad">DISABLED</span>');
            $wa = '';
            if ($active && !$isBlacklisted) {
                $earnBp2 = settings_get_int('referral_earn_rate_bp', 50);
                $redeemPct2 = settings_get_int('referral_max_redeem_pct', 5);
                $delayDays2 = settings_get_int('referral_credit_delay_days', 3);
                if ($earnBp2 < 0) $earnBp2 = 0;
                if ($earnBp2 > 10000) $earnBp2 = 10000;
                if ($redeemPct2 < 0) $redeemPct2 = 0;
                if ($redeemPct2 > 100) $redeemPct2 = 100;
                if ($delayDays2 < 0) $delayDays2 = 0;
                $msg = 'Hi! Your SATYAM MOBILE referral code is ' . (string)$codeRow['code'] . '. Share it with friends. Earn ' . number_format($earnBp2 / 100, 2) . '% points credited after ' . $delayDays2 . ' days. 1 point = ₹1 discount. Max redeem ' . $redeemPct2 . '% per bill.';
                $wa = '<a class="btn secondary" target="_blank" rel="noopener" href="' . h(whatsapp_customer_url((string)$customer['phone'], $msg)) . '">WhatsApp Code</a>';
            }
            $codeActions = '<div class="actions">'
                . $wa
                . '<form method="post" action="?r=referral_toggle" style="margin:0" onsubmit="return confirm(\'Change referral code status?\')">'
                . '<input type="hidden" name="customer_id" value="' . $cid . '">'
                . '<button class="btn secondary" type="submit">' . ($active ? 'Disable' : 'Enable') . '</button>'
                . '</form>'
                . '</div>';
        } else {
            $codeActions = '<form method="post" action="?r=referral_create" style="margin:0" onsubmit="return confirm(\'Generate referral code for this customer?\')">'
                . '<input type="hidden" name="customer_id" value="' . $cid . '">'
                . '<button class="btn" type="submit">Generate Code</button>'
                . '</form>';
        }
    }

    $earnBp = settings_get_int('referral_earn_rate_bp', 50);
    $redeemPct = settings_get_int('referral_max_redeem_pct', 5);
    $delayDays = settings_get_int('referral_credit_delay_days', 3);
    if ($earnBp < 0) $earnBp = 0;
    if ($earnBp > 10000) $earnBp = 10000;
    if ($redeemPct < 0) $redeemPct = 0;
    if ($redeemPct > 100) $redeemPct = 100;
    if ($delayDays < 0) $delayDays = 0;
    $earnPct = $earnBp / 100;

    $header = '<div class="card noprint"><form method="get" class="grid3">
        <input type="hidden" name="r" value="referrals">
        <div class="row"><label>Customer Phone</label><input name="phone" inputmode="tel" value="' . h($phoneIn) . '" placeholder="10-digit phone"></div>
        <div class="row" style="display:flex;align-items:end;">
            <button class="btn" type="submit">Search</button>
            <span style="width:10px"></span>
            <a class="btn secondary" href="?r=referrals">Reset</a>
        </div>
        <div class="row"><label>Rules</label><div class="small muted">Earn rate: ' . h(number_format($earnPct, 2)) . '% • Credit after ' . h((string)$delayDays) . ' days • Max redeem: ' . h((string)$redeemPct) . '% per bill • Not cashable/transferable</div></div>
    </form></div><div style="height:12px"></div>';

    $body = $header;
    if (!$customer && $phone !== '') {
        $body .= '<div class="card">
            <h1 style="margin-top:0">Customer Not Found</h1>
            <div class="small muted">Create customer to generate a referral code.</div>
            <div style="height:12px"></div>
            <form method="post" action="?r=customer_create">
                <div class="grid">
                    <div class="row"><label>Phone</label><input name="phone" inputmode="tel" value="' . h($phoneIn) . '" required></div>
                    <div class="row"><label>Name (optional)</label><input name="name" value=""></div>
                </div>
                <div class="actions">
                    <button class="btn" type="submit">Create Customer</button>
                </div>
            </form>
        </div>';
    }
    if ($customer) {
        $body .= '<div class="grid">
            <div class="card">
                <h1 style="margin-top:0">Customer</h1>
                <div class="small muted">Phone</div><div><strong>' . h((string)$customer['phone']) . '</strong></div>
                <div style="height:10px"></div>
                <div class="small muted">Name</div><div><strong>' . h((string)($customer['name'] ?? '')) . '</strong></div>
                <div style="height:10px"></div>
                <div class="small muted">Points Balance</div><div><strong>' . h((string)$points) . '</strong></div>
            </div>
            <div class="card">
                <h1 style="margin-top:0">Referral Code</h1>
                <div>' . $codeHtml . '</div>
                <div style="height:12px"></div>
                <div class="actions">' . $codeActions . '</div>
            </div>
        </div>
        <div style="height:12px"></div>
        <div class="grid">
            <div class="card">
                <h1 style="margin-top:0">Referral Rewards</h1>
                <table><thead><tr><th>Sale</th><th>Code</th><th>Points</th><th>Status</th><th>Available</th></tr></thead><tbody>' . $rewardRows . '</tbody></table>
            </div>
            <div class="card">
                <h1 style="margin-top:0">Points Ledger</h1>
                <table><thead><tr><th>When</th><th>Type</th><th>Points</th><th>Sale</th><th>Note</th></tr></thead><tbody>' . $ledgerRows . '</tbody></table>
            </div>
        </div>';
    }

    echo page('Referrals', $body, $user);
    exit;
}

if ($route === 'customer_create' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_owner($user);
    $phoneIn = trim((string)($_POST['phone'] ?? ''));
    $name = trim((string)($_POST['name'] ?? ''));
    $c = customer_find_or_create_by_phone($phoneIn, $name !== '' ? $name : null);
    if (!$c) {
        flash_set('error', 'Invalid phone number.');
        redirect('?r=referrals');
    }
    flash_set('ok', 'Customer saved.');
    redirect('?r=referrals&phone=' . urlencode((string)$c['phone']));
}

if ($route === 'referral_create' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_owner($user);
    $customerId = (int)($_POST['customer_id'] ?? 0);
    if ($customerId <= 0) {
        redirect('?r=referrals');
    }
    $existing = referral_code_for_customer($customerId);
    if ($existing) {
        flash_set('error', 'Referral code already exists.');
        redirect('?r=referrals');
    }
    for ($i = 0; $i < 5; $i++) {
        $code = referral_generate_code();
        try {
            $driver = strtolower(trim(config('db_driver'))) === 'mysql' ? 'mysql' : 'sqlite';
            $sql = $driver === 'mysql'
                ? 'INSERT IGNORE INTO referral_codes (customer_id, code, is_active, created_at) VALUES (:cid, :c, 1, :t)'
                : 'INSERT OR IGNORE INTO referral_codes (customer_id, code, is_active, created_at) VALUES (:cid, :c, 1, :t)';
            $stmt = db()->prepare($sql);
            $stmt->execute([':cid' => $customerId, ':c' => $code, ':t' => now()]);
            $created = referral_code_for_customer($customerId);
            if ($created) {
                audit((int)$user['id'], 'referral_code_created', 'CUSTOMER', $customerId, ['code' => $code]);
                flash_set('ok', 'Referral code generated: ' . $code);
                $stmt = db()->prepare('SELECT phone FROM customers WHERE id = :id');
                $stmt->execute([':id' => $customerId]);
                $c = $stmt->fetch();
                $p = is_array($c) ? (string)($c['phone'] ?? '') : '';
                redirect('?r=referrals' . ($p !== '' ? ('&phone=' . urlencode($p)) : ''));
            }
        } catch (Throwable $e) {
        }
    }
    flash_set('error', 'Could not generate code. Try again.');
    redirect('?r=referrals');
}

if ($route === 'referral_toggle' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_owner($user);
    $customerId = (int)($_POST['customer_id'] ?? 0);
    if ($customerId <= 0) {
        redirect('?r=referrals');
    }
    $row = referral_code_for_customer($customerId);
    if (!$row) {
        flash_set('error', 'Referral code not found.');
        redirect('?r=referrals');
    }
    $new = (int)($row['is_active'] ?? 0) === 1 ? 0 : 1;
    db()->prepare('UPDATE referral_codes SET is_active = :a WHERE customer_id = :id')->execute([':a' => $new, ':id' => $customerId]);
    audit((int)$user['id'], 'referral_code_status_changed', 'CUSTOMER', $customerId, ['to' => $new]);
    flash_set('ok', $new === 1 ? 'Referral code enabled.' : 'Referral code disabled.');
    redirect('?r=referrals');
}

if ($route === 'inquiries') {
    $q = trim((string)($_GET['q'] ?? ''));
    $status = strtoupper(trim((string)($_GET['status'] ?? 'OPEN')));
    if (!in_array($status, ['OPEN', 'CLOSED', 'ALL'], true)) {
        $status = 'OPEN';
    }

    $where = [];
    $params = [];
    if ($status !== 'ALL') {
        $where[] = 'status = :s';
        $params[':s'] = $status;
    }
    if ($q !== '') {
        $where[] = '(customer_phone LIKE :q OR customer_name LIKE :q OR item_desc LIKE :q)';
        $params[':q'] = '%' . $q . '%';
    }
    if ($createdBy > 0) {
        $where[] = 'created_by_user_id = :cb';
        $params[':cb'] = $createdBy;
    }

    $userRows = db()->query('SELECT id, username, role FROM users WHERE is_active = 1 ORDER BY username')->fetchAll();
    $createdOptions = '<option value="0">All</option>';
    foreach ($userRows as $u) {
        $uid = (int)($u['id'] ?? 0);
        if ($uid <= 0) continue;
        $label = (string)($u['username'] ?? '');
        $role = (string)($u['role'] ?? '');
        if ($role !== '') {
            $label .= ' (' . $role . ')';
        }
        $createdOptions .= '<option value="' . $uid . '"' . ($createdBy === $uid ? ' selected' : '') . '>' . h($label) . '</option>';
    }

    $sql = 'SELECT i.*, u.username
            FROM inquiries i
            LEFT JOIN users u ON u.id = i.created_by_user_id';
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY i.id DESC LIMIT 200';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $trs = '';
    foreach ($rows as $r) {
        $tag = (string)$r['status'] === 'CLOSED' ? '<span class="tag ok">CLOSED</span>' : '<span class="tag warn">OPEN</span>';
        $actions = '';
        if ((string)$r['status'] !== 'CLOSED') {
            $canClose = is_owner($user) || (int)($r['created_by_user_id'] ?? 0) === (int)$user['id'];
            if ($canClose) {
                $actions = '<form method="post" action="?r=inquiry_close" style="margin:0" onsubmit="return confirm(\'Close this inquiry?\')">'
                    . '<input type="hidden" name="id" value="' . (int)$r['id'] . '">'
                    . '<button class="btn secondary" type="submit">Close</button>'
                    . '</form>';
            }
        }
        $creator = (string)($r['username'] ?? '');
        $creatorCell = $creator !== '' ? '<span class="tag ok">' . h($creator) . '</span>' : '<span class="muted">-</span>';
        $trs .= '<tr>'
            . '<td><strong>#' . h((string)$r['id']) . '</strong><div class="small muted">' . h((string)$r['created_at']) . '</div></td>'
            . '<td>' . $tag . '</td>'
            . '<td>' . h((string)($r['customer_phone'] ?? '')) . '<div class="small muted">' . h((string)($r['customer_name'] ?? '')) . '</div></td>'
            . '<td><strong>' . h((string)$r['item_type']) . '</strong><div class="small muted">' . h((string)$r['item_desc']) . '</div></td>'
            . '<td class="small muted">' . h((string)($r['notes'] ?? '')) . '</td>'
            . '<td>' . $creatorCell . '</td>'
            . '<td class="noprint">' . $actions . '</td>'
            . '</tr>';
    }
    if ($trs === '') {
        $trs = '<tr><td colspan="7" class="muted">No inquiries.</td></tr>';
    }

    $filters = '<div class="card noprint"><form method="get" class="grid3">
        <input type="hidden" name="r" value="inquiries">
        <div class="row"><label>Search</label><input name="q" value="' . h($q) . '" placeholder="Phone / name / item"></div>
        <div class="row"><label>Status</label>
            <select name="status">
                <option value="OPEN"' . ($status === 'OPEN' ? ' selected' : '') . '>Open</option>
                <option value="CLOSED"' . ($status === 'CLOSED' ? ' selected' : '') . '>Closed</option>
                <option value="ALL"' . ($status === 'ALL' ? ' selected' : '') . '>All</option>
            </select>
        </div>
        <div class="row"><label>Created By</label>
            <select name="created_by">' . $createdOptions . '</select>
        </div>
        <div class="row" style="display:flex;align-items:end;">
            <button class="btn" type="submit">Apply</button>
            <span style="width:10px"></span>
            <a class="btn secondary" href="?r=inquiry_new&auto_open=1">New Inquiry</a>
        </div>
    </form></div><div style="height:12px"></div>';

    $html = '<h1>Customer Inquiries</h1>' . $filters
        . '<div class="card"><table><thead><tr><th>ID</th><th>Status</th><th>Customer</th><th>Item</th><th>Notes</th><th>User</th><th class="noprint"></th></tr></thead><tbody>' . $trs . '</tbody></table></div>';
    echo page('Inquiries', $html, $user);
    exit;
}

if ($route === 'inquiry_new') {
    $phoneIn = trim((string)($_GET['phone'] ?? ($_POST['phone'] ?? '')));
    $nameIn = trim((string)($_POST['name'] ?? ($_GET['name'] ?? '')));
    $itemTypeIn = strtoupper(trim((string)($_POST['item_type'] ?? ($_GET['item_type'] ?? 'DEVICE'))));
    if (!in_array($itemTypeIn, ['DEVICE', 'ACCESSORY'], true)) {
        $itemTypeIn = 'DEVICE';
    }
    $itemDescIn = trim((string)($_POST['item_desc'] ?? ($_GET['item_desc'] ?? '')));
    $notesIn = trim((string)($_POST['notes'] ?? ($_GET['notes'] ?? '')));
    $autoOpenCustomer = (int)($_GET['auto_open'] ?? 0) === 1;
    $phoneLookup = normalize_phone($phoneIn);
    $existingCustomer = null;
    if ($phoneLookup !== '') {
        $stmt = db()->prepare('SELECT id, phone, name FROM customers WHERE phone = :p');
        $stmt->execute([':p' => $phoneLookup]);
        $existingCustomer = $stmt->fetch();
        if ($existingCustomer && $nameIn === '') {
            $nameIn = (string)($existingCustomer['name'] ?? '');
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $phone = normalize_phone($phoneIn);
        if ($itemDescIn === '') {
            flash_set('error', 'Item description is required.');
            redirect('?r=inquiry_new' . ($phoneIn !== '' ? ('&phone=' . urlencode($phoneIn)) : ''));
        }
        $customer = null;
        $customerId = null;
        if ($phone !== '') {
            $customer = customer_find_or_create_by_phone($phone, $nameIn !== '' ? $nameIn : null);
            if ($customer) {
                $customerId = (int)$customer['id'];
            }
        }
        $stmt = db()->prepare('INSERT INTO inquiries (customer_id, customer_phone, customer_name, item_type, item_desc, notes, status, created_at, created_by_user_id, closed_at)
                               VALUES (:cid, :p, :n, :t, :d, :no, :s, :c, :u, NULL)');
        $stmt->execute([
            ':cid' => $customerId,
            ':p' => $phone !== '' ? $phone : null,
            ':n' => $nameIn !== '' ? $nameIn : null,
            ':t' => $itemTypeIn,
            ':d' => $itemDescIn,
            ':no' => $notesIn !== '' ? $notesIn : null,
            ':s' => 'OPEN',
            ':c' => now(),
            ':u' => (int)$user['id'],
        ]);
        $inqId = (int)db()->lastInsertId();
        audit((int)$user['id'], 'inquiry_created', 'INQUIRY', $inqId, ['phone' => $phone, 'item_type' => $itemTypeIn]);
        flash_set('ok', 'Inquiry saved.');
        redirect('?r=inquiries');
    }

    $existingNote = '';
    $existingOpenBtn = '';
    if ($existingCustomer) {
        $label = (string)($existingCustomer['name'] ?? '');
        $label = $label !== '' ? $label : 'Existing customer';
        $existingNote = '<div class="flash ok">Existing customer found: ' . h($label) . ' (' . h($phoneLookup) . ').</div>';
        $existingOpenBtn = '<a class="btn secondary" href="?r=customer&phone=' . urlencode($phoneLookup) . '">Open Customer</a>';
    }

    $autoOpenScript = '';
    if ($autoOpenCustomer && $existingCustomer) {
        $autoOpenScript = '<script>
            (function () {
                window.open("?r=customer&phone=' . urlencode($phoneLookup) . '", "_blank");
                if (window.history && window.history.replaceState && typeof URL !== "undefined") {
                    const url = new URL(window.location.href);
                    url.searchParams.delete("auto_open");
                    window.history.replaceState({}, "", url.toString());
                }
            })();
        </script>';
    }

    $html = '<h1>New Inquiry</h1>'
        . $existingNote . '
        <div class="card">
            <form method="post">
                <div class="grid">
                    <div class="row"><label>Customer Phone (optional)</label><input name="phone" inputmode="tel" value="' . h($phoneIn) . '"></div>
                    <div class="row"><label>Customer Name (optional)</label><input name="name" value="' . h($nameIn) . '"></div>
                </div>
                <div class="grid">
                    <div class="row"><label>Item Type</label>
                        <select name="item_type">
                            <option value="DEVICE"' . ($itemTypeIn === 'DEVICE' ? ' selected' : '') . '>Device</option>
                            <option value="ACCESSORY"' . ($itemTypeIn === 'ACCESSORY' ? ' selected' : '') . '>Accessory</option>
                        </select>
                    </div>
                    <div class="row"><label>Item Description</label><input name="item_desc" value="' . h($itemDescIn) . '" placeholder="e.g. iPhone 13 128GB, AirPods, Charger" required></div>
                </div>
                <div class="row"><label>Notes (optional)</label><textarea name="notes" placeholder="Budget, color, expected date, etc.">' . h($notesIn) . '</textarea></div>
                <div class="actions">
                    <button class="btn" type="submit">Save Inquiry</button>
                    <a class="btn secondary" href="?r=inquiries">Back</a>
                    ' . $existingOpenBtn . '
                </div>
            </form>
        </div>' . $autoOpenScript;
    echo page('Inquiry', $html, $user);
    exit;
}

if ($route === 'inquiry_close' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        redirect('?r=inquiries');
    }
    $stmt = db()->prepare('SELECT id, created_by_user_id, status FROM inquiries WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $r = $stmt->fetch();
    if (!$r) {
        flash_set('error', 'Inquiry not found.');
        redirect('?r=inquiries');
    }
    if ((string)$r['status'] === 'CLOSED') {
        redirect('?r=inquiries');
    }
    if (!is_owner($user) && (int)($r['created_by_user_id'] ?? 0) !== (int)$user['id']) {
        http_response_code(403);
        echo page('Forbidden', '<p>Access denied.</p>', $user);
        exit;
    }
    db()->prepare('UPDATE inquiries SET status = \'CLOSED\', closed_at = :t WHERE id = :id')->execute([':t' => now(), ':id' => $id]);
    audit((int)$user['id'], 'inquiry_closed', 'INQUIRY', $id, []);
    flash_set('ok', 'Inquiry closed.');
    redirect('?r=inquiries');
}

if ($route === 'quick_sell') {
    $imeiIn = trim((string)($_GET['imei'] ?? ''));
    $imei = normalize_imei($imeiIn);
    $deviceId = (int)($_GET['device_id'] ?? 0);
    if ($deviceId > 0) {
        redirect('?r=sale_new&device_id=' . $deviceId);
    }

    $note = '';
    $matchRows = [];
    if ($imeiIn !== '') {
        if ($imei === '') {
            $note = '<div class="flash error">Enter a valid IMEI (15 digits).</div>';
        } else {
            $stmt = db()->prepare('SELECT d.id, d.brand, d.model, d.variant, d.imei_primary, d.status
                                   FROM devices d
                                   JOIN purchases p ON p.device_id = d.id
                                   WHERE p.approval_status = \'APPROVED\'
                                     AND d.is_archived = 0 AND p.is_archived = 0
                                     AND (d.imei_primary = :i OR d.imei_secondary = :i)
                                   ORDER BY d.id DESC
                                   LIMIT 5');
            $stmt->execute([':i' => $imei]);
            $matchRows = $stmt->fetchAll();
            if (count($matchRows) === 1) {
                redirect('?r=sale_new&device_id=' . (int)$matchRows[0]['id']);
            }
            if (count($matchRows) === 0) {
                $note = '<div class="flash error">No device found for this IMEI.</div>';
            }
        }
    }

    $stmt = db()->prepare('SELECT d.id, d.brand, d.model, d.variant, d.imei_primary, d.status
                           FROM devices d
                           JOIN purchases p ON p.device_id = d.id
                           WHERE p.approval_status = \'APPROVED\'
                             AND d.status <> \'SOLD\'
                             AND d.is_archived = 0 AND p.is_archived = 0
                           ORDER BY d.id DESC
                           LIMIT 2000');
    $stmt->execute();
    $rows = $stmt->fetchAll();
    $options = '<option value="">Select device from inventory</option>';
    foreach ($rows as $r) {
        $label = trim((string)($r['brand'] . ' ' . $r['model'] . ' ' . (string)($r['variant'] ?? '')));
        $label = preg_replace('/\s{2,}/', ' ', $label) ?? $label;
        $label .= ' &#8226; ' . (string)$r['imei_primary'];
        $label .= ' &#8226; ' . (string)$r['status'];
        $options .= '<option value="' . (int)$r['id'] . '">' . h($label) . '</option>';
    }

    $matchTable = '';
    if (count($matchRows) > 1) {
        $trs = '';
        foreach ($matchRows as $r) {
            $label = trim((string)($r['brand'] . ' ' . $r['model'] . ' ' . (string)($r['variant'] ?? '')));
            $trs .= '<tr>'
                . '<td><strong>' . h($label) . '</strong><div class="small muted"><span class="tag">' . h((string)$r['imei_primary']) . '</span></div></td>'
                . '<td>' . h((string)$r['status']) . '</td>'
                . '<td class="noprint"><a class="btn" href="?r=sale_new&device_id=' . (int)$r['id'] . '">Sell</a></td>'
                . '</tr>';
        }
        $matchTable = '<div class="card" style="margin-top:12px"><h1 style="margin-top:0">Matches</h1>'
            . '<table><thead><tr><th>Device</th><th>Status</th><th class="noprint"></th></tr></thead><tbody>' . $trs . '</tbody></table></div>';
    }

    $html = '<h1>Quick Sell</h1>'
        . $note
        . '<div class="card">
            <form method="get">
                <input type="hidden" name="r" value="quick_sell">
                <div class="grid">
                    <div class="row">
                        <label>Search by IMEI</label>
                        <input name="imei" inputmode="numeric" value="' . h($imeiIn) . '" placeholder="15-digit IMEI">
                    </div>
                    <div class="row" style="display:flex;align-items:end;">
                        <button class="btn" type="submit">Find</button>
                        <span style="width:10px"></span>
                        <a class="btn secondary" href="?r=quick_sell">Reset</a>
                    </div>
                </div>
                <div class="row">
                    <label>Or Select Device</label>
                    <select id="quick_device" name="device_id">' . $options . '</select>
                </div>
            </form>
            <div class="small muted" style="margin-top:8px">Selecting a device will open the Sell Device form with all details filled.</div>
        </div>'
        . $matchTable
        . '<script>
            (function () {
                const sel = document.getElementById("quick_device");
                if (!sel) return;
                sel.addEventListener("change", function () {
                    if (sel.value) {
                        window.location.href = "?r=sale_new&device_id=" + encodeURIComponent(sel.value);
                    }
                });
            })();
        </script>';

    echo page('Quick Sell', $html, $user);
    exit;
}

if ($route === 'sales') {
    $isOwner = is_owner($user);
    $now = new DateTimeImmutable('now');
    $tz = $now->getTimezone();

    $fromIn = trim((string)($_GET['from'] ?? ''));
    $toIn = trim((string)($_GET['to'] ?? ''));
    $q = trim((string)($_GET['q'] ?? ''));
    $status = strtoupper(trim((string)($_GET['status'] ?? 'ALL')));

    $fromDate = DateTimeImmutable::createFromFormat('Y-m-d', $fromIn, $tz) ?: $now->modify('first day of this month');
    $toDate = DateTimeImmutable::createFromFormat('Y-m-d', $toIn, $tz) ?: $now;
    $fromIso = $fromDate->setTime(0, 0, 0)->format('Y-m-d\TH:i:sP');
    $toIso = $toDate->setTime(23, 59, 59)->format('Y-m-d\TH:i:sP');

    if (!in_array($status, ['ALL', 'DUE', 'PAID', 'ARCHIVED'], true)) {
        $status = 'ALL';
    }

    $filters = '<div class="actions noprint" style="margin-bottom:10px">
            <a class="btn" href="?r=quick_sell">Quick Sell</a>
        </div>
        <div class="card noprint"><form method="get" class="grid3">
            <input type="hidden" name="r" value="sales">
            <div class="row"><label>From</label><input type="date" name="from" value="' . h($fromDate->format('Y-m-d')) . '"></div>
            <div class="row"><label>To</label><input type="date" name="to" value="' . h($toDate->format('Y-m-d')) . '"></div>
            <div class="row" style="display:flex;align-items:end;">
                <button class="btn" type="submit">Apply</button>
                <span style="width:10px"></span>
                <a class="btn secondary" href="?r=sales">This Month</a>
            </div>
            <div class="row"><label>Search</label><input name="q" value="' . h($q) . '" placeholder="Invoice ID / IMEI / Customer phone"></div>
            <div class="row"><label>Status</label>
                <select name="status">
                    <option value="ALL"' . ($status === 'ALL' ? ' selected' : '') . '>All</option>
                    <option value="DUE"' . ($status === 'DUE' ? ' selected' : '') . '>Due</option>
                    <option value="PAID"' . ($status === 'PAID' ? ' selected' : '') . '>Paid</option>
                    <option value="ARCHIVED"' . ($status === 'ARCHIVED' ? ' selected' : '') . '>Archived</option>
                </select>
            </div>
            <div class="row" style="display:flex;align-items:end;">
                <button class="btn secondary" type="submit">Search</button>
                <span style="width:10px"></span>
                <a class="btn secondary" href="?r=sales">Reset</a>
            </div>
        </form></div><div style="height:12px"></div>';

    $where = ['sa.sold_at BETWEEN :f AND :t'];
    $params = [':f' => $fromIso, ':t' => $toIso];
    if (!$isOwner) {
        $where[] = 'sa.created_by_user_id = :uid';
        $params[':uid'] = (int)$user['id'];
    }
    if ($status === 'ARCHIVED') {
        $where[] = 'sa.is_archived = 1';
    } else {
        $where[] = 'sa.is_archived = 0';
    }
    if ($q !== '') {
        $where[] = '(sa.id = :sid OR d.imei_primary LIKE :q OR sa.customer_phone LIKE :q)';
        $params[':q'] = '%' . $q . '%';
        $params[':sid'] = (int)$q;
    }
    $sql = 'SELECT sa.id AS sale_id, sa.sold_at, sa.customer_name, sa.customer_phone, sa.selling_price, sa.discount_amount, sa.points_redeemed_amount,
                   d.brand, d.model, d.imei_primary,
                   (sa.selling_price - sa.discount_amount - sa.points_redeemed_amount) AS total,
                   COALESCE((SELECT SUM(CASE WHEN type = \'RECEIVED\' THEN amount ELSE -amount END) FROM sale_payments sp WHERE sp.sale_id = sa.id),0) AS paid
            FROM sales sa
            JOIN devices d ON d.id = sa.device_id
            WHERE ' . implode(' AND ', $where) . '
            ORDER BY sa.id DESC
            LIMIT 400';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $trs = '';
    $revenue = 0.0;
    $paidSum = 0.0;
    $dueSum = 0.0;
    foreach ($rows as $r) {
        $total = (float)$r['total'];
        $paid = (float)$r['paid'];
        $bal = $total - $paid;
        $isDue = $bal > 0.001;
        if ($status === 'DUE' && !$isDue) continue;
        if ($status === 'PAID' && $isDue) continue;

        $revenue += $total;
        $paidSum += $paid;
        $dueSum += max(0, $bal);

        $tag = $isDue ? '<span class="tag warn">DUE</span>' : '<span class="tag ok">PAID</span>';
        if ((int)($r['is_archived'] ?? 0) === 1) {
            $tag = '<span class="tag bad">ARCHIVED</span>';
        }
        $row = '<tr>'
            . '<td><strong>#' . h((string)$r['sale_id']) . '</strong><div class="small muted">' . h((string)$r['sold_at']) . '</div></td>'
            . '<td><strong>' . h(trim((string)($r['brand'] . ' ' . $r['model']))) . '</strong><div class="small muted"><span class="tag">' . h((string)$r['imei_primary']) . '</span></div></td>'
            . '<td>' . h((string)($r['customer_phone'] ?? '')) . '<div class="small muted">' . h((string)($r['customer_name'] ?? '')) . '</div></td>'
            . '<td>' . $tag . '</td>';
        if ($isOwner) {
            $row .= '<td>&#8377;' . h(number_format($total, 2)) . '</td>';
        }
        $row .= '<td>&#8377;' . h(number_format($paid, 2)) . '</td>'
            . '<td><strong>&#8377;' . h(number_format(max(0, $bal), 2)) . '</strong></td>'
            . '<td class="noprint" style="white-space:nowrap">'
            . '<a class="btn secondary" href="?r=invoice&id=' . (int)$r['sale_id'] . '">Invoice</a> '
            . (((int)($r['is_archived'] ?? 0) === 0 && $isDue) ? '<a class="btn" href="?r=payment_add&id=' . (int)$r['sale_id'] . '">Add Payment</a> ' : '')
            . ($isOwner
                ? (((int)($r['is_archived'] ?? 0) === 1)
                    ? '<form method="post" action="?r=sale_restore" style="display:inline; margin:0" onsubmit="return confirm(\'Restore this invoice?\')"><input type="hidden" name="id" value="' . (int)$r['sale_id'] . '"><button class="btn secondary" type="submit">Restore</button></form>'
                    : '<form method="post" action="?r=sale_archive" style="display:inline; margin:0" onsubmit="return confirm(\'Archive this invoice?\')"><input type="hidden" name="id" value="' . (int)$r['sale_id'] . '"><button class="btn danger" type="submit">Archive</button></form>')
                : '')
            . '</td>'
            . '</tr>';
        $trs .= $row;
    }
    if ($trs === '') {
        $trs = '<tr><td colspan="' . ($isOwner ? '8' : '7') . '" class="muted">No sales found.</td></tr>';
    }

    $title = $isOwner ? 'Sales Report' : 'Sales (Invoices)';
    $summary = '';
    if ($isOwner) {
        $summary = '<div class="grid3">
        <div class="card"><div class="small muted">Total Sales</div><div><strong>&#8377;' . h(number_format($revenue, 2)) . '</strong></div></div>
        <div class="card"><div class="small muted">Paid</div><div><strong>&#8377;' . h(number_format($paidSum, 2)) . '</strong></div></div>
        <div class="card"><div class="small muted">Outstanding Due</div><div><strong>&#8377;' . h(number_format($dueSum, 2)) . '</strong></div></div>
    </div><div style="height:12px"></div>';
    }

    $thead = '<tr><th>Invoice</th><th>Device</th><th>Customer</th><th>Status</th>';
    if ($isOwner) {
        $thead .= '<th>Total</th>';
    }
    $thead .= '<th>Paid</th><th>Balance</th><th class="noprint"></th></tr>';

    $html = '<h1>' . h($title) . '</h1>' . $filters . $summary
        . '<div class="card"><table><thead>' . $thead . '</thead><tbody>' . $trs . '</tbody></table></div>';

    echo page($title, $html, $user);
    exit;
}

if ($route === 'inventory') {
    $q = trim((string)($_GET['q'] ?? ''));
    $status = trim((string)($_GET['status'] ?? ''));
    $showArchived = (int)($_GET['archived'] ?? 0) === 1;

    $where = [];
    $params = [];
    if ($q !== '') {
        $where[] = '(d.imei_primary LIKE :q OR d.brand LIKE :q OR d.model LIKE :q OR d.variant LIKE :q)';
        $params[':q'] = '%' . $q . '%';
    }
    if ($status !== '' && in_array($status, ['IN_STOCK', 'UNDER_REPAIR', 'RESERVED', 'SOLD'], true)) {
        $where[] = 'd.status = :st';
        $params[':st'] = $status;
    }
    if (!$showArchived) {
        $where[] = 'd.is_archived = 0';
        $where[] = 'p.is_archived = 0';
    }
    $sql = 'SELECT d.*, p.purchase_price, p.target_selling_price, p.purchased_at,
                COALESCE((SELECT SUM(amount) FROM cost_items ci WHERE ci.device_id = d.id), 0) AS refurb_cost
            FROM devices d
            JOIN purchases p ON p.device_id = d.id
            WHERE p.approval_status = \'APPROVED\'';
    if ($where) {
        $sql .= ' AND ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY d.id DESC LIMIT 200';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $options = '';
    foreach (['' => 'All', 'IN_STOCK' => 'In Stock', 'UNDER_REPAIR' => 'Under Repair', 'RESERVED' => 'Reserved', 'SOLD' => 'Sold'] as $k => $label) {
        $sel = $k === $status ? ' selected' : '';
        $options .= '<option value="' . h($k) . '"' . $sel . '>' . h($label) . '</option>';
    }

    $html = '<h1>Inventory</h1>
        <div class="card noprint">
            <form method="get" class="grid3">
                <input type="hidden" name="r" value="inventory">
                <div class="row">
                    <label>Search (IMEI / Brand / Model)</label>
                    <input name="q" value="' . h($q) . '" placeholder="e.g. 3567..., iPhone, Samsung">
                </div>
                <div class="row">
                    <label>Status</label>
                    <select name="status">' . $options . '</select>
                </div>
                <div class="row" style="display:flex;align-items:end;">
                    <button class="btn" type="submit">Search</button>
                    <span style="width:10px"></span>
                    <a class="btn secondary" href="?r=inventory">Reset</a>
                    <span style="width:10px"></span>
                    <a class="btn secondary" href="?r=inventory&archived=' . ($showArchived ? '0' : '1') . '">' . ($showArchived ? 'Hide Archived' : 'Show Archived') . '</a>
                </div>
            </form>
        </div>
        <div style="height:12px"></div>
        <div class="card">
            <table>
                <thead>
                    <tr>
                        <th>Device</th>
                        <th>IMEI</th>
                        <th>Status</th>
                        <th>Costs</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>';

    foreach ($rows as $r) {
        $trueCost = (float)$r['purchase_price'] + (float)$r['refurb_cost'];
        $ageDays = 0;
        if (!empty($r['purchased_at'])) {
            try {
                $purchasedAt = new DateTimeImmutable((string)$r['purchased_at']);
                $ageDays = (int)floor(((new DateTimeImmutable('now'))->getTimestamp() - $purchasedAt->getTimestamp()) / 86400);
            } catch (Throwable $e) {
                $ageDays = 0;
            }
        }
        $html .= '<tr>'
            . '<td><div><strong>' . h(trim((string)($r['brand'] . ' ' . $r['model']))) . '</strong></div>'
            . '<div class="small muted">Variant: ' . h((string)$r['variant']) . ' • Grade: ' . tag_for_grade((string)$r['condition_grade']) . ' • ' . tag_for_age_days($ageDays) . '</div></td>'
            . '<td><div><span class="tag">' . h((string)$r['imei_primary']) . '</span></div>'
            . ($r['imei_secondary'] ? '<div class="small muted">IMEI2: ' . h((string)$r['imei_secondary']) . '</div>' : '')
            . '</td>'
            . '<td>' . tag_for_status((string)$r['status']) . '</td>'
            . '<td><div class="small muted">Buy: ₹' . h(number_format((float)$r['purchase_price'], 2)) . '</div>'
            . '<div class="small muted">Refurb: ₹' . h(number_format((float)$r['refurb_cost'], 2)) . '</div>'
            . '<div><strong>True: ₹' . h(number_format($trueCost, 2)) . '</strong></div></td>'
            . '<td style="white-space:nowrap">'
            . '<a class="btn secondary" href="?r=device&id=' . (int)$r['id'] . '">Open</a> '
            . '<a class="btn secondary" href="?r=inquiry_new&auto_open=1&item_type=DEVICE&item_desc=' . urlencode(trim((string)($r['brand'] . ' ' . $r['model'] . ' ' . (string)($r['variant'] ?? '')))) . '">Inquiry</a>'
            . '</td>'
            . '</tr>';
    }
    if (!$rows) {
        $html .= '<tr><td colspan="5" class="muted">No devices found.</td></tr>';
    }

    $html .= '</tbody></table></div>';
    echo page('Inventory', $html, $user);
    exit;
}

if ($route === 'purchase_new') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $imei1 = normalize_imei((string)($_POST['imei_primary'] ?? ''));
        $imei2 = normalize_imei((string)($_POST['imei_secondary'] ?? ''));

        $brand = trim((string)($_POST['brand'] ?? ''));
        $model = trim((string)($_POST['model'] ?? ''));
        $variant = trim((string)($_POST['variant'] ?? ''));
        $grade = strtoupper(trim((string)($_POST['condition_grade'] ?? 'A')));
        $status = strtoupper(trim((string)($_POST['status'] ?? 'IN_STOCK')));
        $notes = trim((string)($_POST['notes'] ?? ''));

        $sellerName = trim((string)($_POST['seller_name'] ?? ''));
        $sellerPhoneRaw = trim((string)($_POST['seller_phone'] ?? ''));
        $sellerPhone = normalize_phone($sellerPhoneRaw);
        $idType = trim((string)($_POST['id_type'] ?? ''));
        $idLast4 = preg_replace('/\D+/', '', (string)($_POST['id_last4'] ?? '')) ?? '';

        $purchasePrice = (float)($_POST['purchase_price'] ?? 0);
        $targetPrice = (string)($_POST['target_selling_price'] ?? '');
        $targetSellingPrice = $targetPrice === '' ? null : (float)$targetPrice;

        $ocrSummaryParts = [];
        if (isset($_FILES['seller_id_photo']) && ($_FILES['seller_id_photo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $tmpPath = (string)($_FILES['seller_id_photo']['tmp_name'] ?? '');
            if ($tmpPath !== '' && is_uploaded_file($tmpPath)) {
                $ocr = aadhaar_ocr_from_image($tmpPath);
                if (($ocr['id_type'] ?? null) === 'AADHAAR' && $idType === '') {
                    $idType = 'AADHAAR';
                    $ocrSummaryParts[] = 'OCR set ID type to Aadhaar.';
                }
                if (($ocr['id_last4'] ?? null) && $idLast4 === '') {
                    $idLast4 = (string)$ocr['id_last4'];
                    $ocrSummaryParts[] = 'OCR captured ID last-4.';
                }
                if (($ocr['name'] ?? null) && $sellerName === '') {
                    $sellerName = (string)$ocr['name'];
                    $ocrSummaryParts[] = 'OCR captured seller name.';
                }
            }
        }

        if (!is_valid_imei($imei1)) {
            flash_set('error', 'Invalid IMEI (must be 15 digits with valid checksum).');
            redirect('?r=purchase_new');
        }
        if ($imei2 !== '' && !is_valid_imei($imei2)) {
            flash_set('error', 'Invalid IMEI2 (must be 15 digits with valid checksum).');
            redirect('?r=purchase_new');
        }
        if ($brand === '') {
            flash_set('error', 'Brand is required.');
            redirect('?r=purchase_new');
        }
        if ($model === '') {
            flash_set('error', 'Model is required.');
            redirect('?r=purchase_new');
        }
        if ($sellerName === '') {
            flash_set('error', 'Seller name is required.');
            redirect('?r=purchase_new');
        }
        if ($purchasePrice <= 0) {
            flash_set('error', 'Purchase price must be greater than 0.');
            redirect('?r=purchase_new');
        }
        if (!in_array($grade, ['S', 'A', 'B', 'C'], true)) {
            flash_set('error', 'Invalid grade.');
            redirect('?r=purchase_new');
        }
        if (!in_array($status, ['IN_STOCK', 'UNDER_REPAIR', 'RESERVED'], true)) {
            flash_set('error', 'Invalid status.');
            redirect('?r=purchase_new');
        }
        if ($idLast4 !== '' && strlen($idLast4) !== 4) {
            flash_set('error', 'ID last-4 must be exactly 4 digits (or leave blank).');
            redirect('?r=purchase_new');
        }

        db()->beginTransaction();
        try {
            $stmt = db()->prepare('INSERT INTO sellers (full_name, phone, id_type, id_last4, created_at) VALUES (:n, :p, :t, :l4, :c)');
            $stmt->execute([
                ':n' => $sellerName,
                ':p' => $sellerPhone !== '' ? $sellerPhone : null,
                ':t' => $idType !== '' ? $idType : null,
                ':l4' => $idLast4 !== '' ? $idLast4 : null,
                ':c' => now(),
            ]);
            $sellerId = (int)db()->lastInsertId();

            $stmt = db()->prepare('INSERT INTO devices (imei_primary, imei_secondary, brand, model, variant, condition_grade, status, notes, created_at)
                                   VALUES (:i1, :i2, :b, :m, :v, :g, :s, :n, :c)');
            $stmt->execute([
                ':i1' => $imei1,
                ':i2' => $imei2 !== '' ? $imei2 : null,
                ':b' => $brand,
                ':m' => $model,
                ':v' => $variant !== '' ? $variant : null,
                ':g' => $grade,
                ':s' => $status,
                ':n' => $notes !== '' ? $notes : null,
                ':c' => now(),
            ]);
            $deviceId = (int)db()->lastInsertId();

            $stmt = db()->prepare((strtolower(trim(config('db_driver'))) === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE') . ' INTO phone_catalog (brand, model, created_at) VALUES (:b, :m, :c)');
            $stmt->execute([':b' => $brand, ':m' => $model, ':c' => now()]);

            $approvalStatus = is_owner($user) ? 'APPROVED' : 'PENDING';
            $approvedBy = is_owner($user) ? (int)$user['id'] : null;
            $approvedAt = is_owner($user) ? now() : null;
            $stmt = db()->prepare('INSERT INTO purchases (device_id, seller_id, purchase_price, target_selling_price, purchased_at, created_by_user_id, approval_status, approved_by_user_id, approved_at, rejection_reason)
                                   VALUES (:d, :s, :pp, :tp, :pa, :u, :as, :abu, :aa, :rr)');
            $stmt->execute([
                ':d' => $deviceId,
                ':s' => $sellerId,
                ':pp' => $purchasePrice,
                ':tp' => $targetSellingPrice,
                ':pa' => now(),
                ':u' => (int)$user['id'],
                ':as' => $approvalStatus,
                ':abu' => $approvedBy,
                ':aa' => $approvedAt,
                ':rr' => null,
            ]);

            if (isset($_FILES['seller_id_photo']) && ($_FILES['seller_id_photo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $path = upload_image($_FILES['seller_id_photo'], 'seller_id');
                $stmt = db()->prepare('INSERT INTO attachments (entity_type, entity_id, kind, path, created_at) VALUES (:t, :id, :k, :p, :c)');
                $stmt->execute([
                    ':t' => 'SELLER',
                    ':id' => $sellerId,
                    ':k' => 'ID_PHOTO',
                    ':p' => $path,
                    ':c' => now(),
                ]);
            }

            if (isset($_FILES['device_photo']) && ($_FILES['device_photo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $path = upload_image($_FILES['device_photo'], 'device');
                $stmt = db()->prepare('INSERT INTO attachments (entity_type, entity_id, kind, path, created_at) VALUES (:t, :id, :k, :p, :c)');
                $stmt->execute([
                    ':t' => 'DEVICE',
                    ':id' => $deviceId,
                    ':k' => 'DEVICE_PHOTO',
                    ':p' => $path,
                    ':c' => now(),
                ]);
            }

            audit((int)$user['id'], 'purchase_created', 'DEVICE', $deviceId, ['imei' => $imei1, 'purchase_price' => $purchasePrice]);

            db()->commit();
            $ocrSummary = $ocrSummaryParts ? (' ' . implode(' ', $ocrSummaryParts)) : '';
            $msg = is_owner($user) ? 'Purchase saved.' : 'Procurement submitted for owner approval.';
            flash_set('ok', $msg . $ocrSummary);
            redirect('?r=device&id=' . $deviceId);
        } catch (Throwable $e) {
            db()->rollBack();
            $msg = $e instanceof PDOException && str_contains($e->getMessage(), 'UNIQUE') ? 'This IMEI already exists.' : 'Could not save purchase.';
            flash_set('error', $msg);
            redirect('?r=purchase_new');
        }
    }

    $brandRows = db()->query('SELECT DISTINCT brand FROM phone_catalog ORDER BY brand')->fetchAll();
    $brandOptions = '';
    foreach ($brandRows as $br) {
        $brandOptions .= '<option value="' . h((string)$br['brand']) . '"></option>';
    }
    $inventoryRows = db()->query('SELECT DISTINCT brand, model FROM devices ORDER BY brand, model')->fetchAll();
    $inventorySource = 'inventory';
    if (!$inventoryRows) {
        $inventoryRows = db()->query('SELECT DISTINCT brand, model FROM phone_catalog ORDER BY brand, model')->fetchAll();
        $inventorySource = 'catalog';
    }
    $inventoryOptions = '';
    foreach ($inventoryRows as $row) {
        $brandVal = (string)($row['brand'] ?? '');
        $modelVal = (string)($row['model'] ?? '');
        $label = trim($brandVal . ' ' . $modelVal);
        $value = $brandVal . '||' . $modelVal;
        $inventoryOptions .= '<option value="' . h($value) . '" data-brand="' . h($brandVal) . '" data-model="' . h($modelVal) . '">' . h($label) . '</option>';
    }
    $inventoryNote = $inventorySource === 'catalog'
        ? 'No inventory matches yet. Showing the catalog list.'
        : 'Shown when TAC lookup fails.';
    $thresholdsJson = json_encode([
        'hotSold30Min' => settings_get_int('demand_hot_sold30_min', 3),
        'warmSold30Min' => settings_get_int('demand_warm_sold30_min', 1),
        'stockHighInStockMin' => settings_get_int('stock_high_instock_min', 3),
        'agingWarnDays' => settings_get_int('aging_warn_days', 30),
        'slowMoverRiskDays' => settings_get_int('slow_mover_risk_days', 60),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $html = '<h1>' . (is_owner($user) ? 'Buy Phone (Add Purchase)' : 'Buy Phone (Submit for Approval)') . '</h1>
        <div class="card">
            <form method="post" enctype="multipart/form-data">
                <div class="grid">
                    <div class="row">
                        <label>IMEI (Primary)</label>
                        <input id="imei_primary" name="imei_primary" inputmode="numeric" placeholder="15-digit IMEI" required>
                        <div class="actions" style="margin-top:10px">
                            <button class="btn secondary" type="button" id="start_scan">Scan IMEI</button>
                            <button class="btn secondary" type="button" id="stop_scan" style="display:none">Stop</button>
                            <button class="btn secondary" type="button" id="upload_imei">Upload IMEI Photo</button>
                            <span class="small" id="scan_hint"></span>
                        </div>
                        <input type="file" id="imei_photo" accept="image/*" capture="environment" style="display:none">
                        <div class="small muted" id="tac_hint" style="margin-top:6px"></div>
                        <div class="small muted" id="tac_source" style="margin-top:4px"></div>
                        <div style="margin-top:10px; display:none" id="scan_wrap">
                            <video id="video" playsinline></video>
                            <div class="small">Tip: point camera at the IMEI barcode on the box label. Manual entry is always available.</div>
                        </div>
                    </div>
                    <div class="row">
                        <label>IMEI (Secondary, optional)</label>
                        <input name="imei_secondary" inputmode="numeric" placeholder="15-digit IMEI2">
                    </div>
                </div>

                <div class="grid">
                    <div class="row">
                        <label>Brand</label>
                        <input id="brand_input" name="brand" placeholder="e.g. Apple, Samsung" list="brand_list" required>
                    </div>
                    <div class="row">
                        <label>Model</label>
                        <input id="model_input" name="model" placeholder="e.g. iPhone 13, S21" list="model_list" required>
                        <div id="model_badges" class="small muted" style="margin-top:8px"></div>
                    </div>
                </div>

                <div class="grid">
                    <div class="row" id="tac_fallback_row" style="display:none">
                        <label>Pick From Inventory</label>
                        <select id="tac_fallback_select">
                            <option value="">Select brand/model</option>
                            ' . $inventoryOptions . '
                        </select>
                        <div class="small muted">' . h($inventoryNote) . '</div>
                    </div>
                </div>

                <div class="grid">
                    <div class="row">
                        <label>Variant (storage/color)</label>
                        <input name="variant" placeholder="e.g. 128GB Blue">
                    </div>
                    <div class="row">
                        <label>Condition Grade</label>
                        <select name="condition_grade">
                            <option value="S">S - Like New</option>
                            <option value="A" selected>A - Minor Scratches</option>
                            <option value="B">B - Heavy Use</option>
                            <option value="C">C - Faulty</option>
                        </select>
                    </div>
                </div>

                <div class="grid">
                    <div class="row">
                        <label>Purchase Price (₹)</label>
                        <input name="purchase_price" inputmode="decimal" required>
                    </div>
                    <div class="row">
                        <label>Target Selling Price (₹, optional)</label>
                        <input name="target_selling_price" inputmode="decimal">
                    </div>
                </div>

                <div class="grid">
                    <div class="row">
                        <label>Status</label>
                        <select name="status">
                            <option value="IN_STOCK" selected>In Stock</option>
                            <option value="UNDER_REPAIR">Under Repair</option>
                            <option value="RESERVED">Reserved</option>
                        </select>
                    </div>
                    <div class="row">
                        <label>Device Photo (optional)</label>
                        <input type="file" name="device_photo" accept="image/*" capture="environment">
                    </div>
                </div>

                <div class="row">
                    <label>Notes (optional)</label>
                    <textarea name="notes" placeholder="Any issues observed, accessories included, etc."></textarea>
                </div>

                <h1 style="margin-top:18px">Seller Details</h1>
                <div class="grid">
                    <div class="row">
                        <label>Seller Name</label>
                        <input id="seller_name" name="seller_name" required>
                    </div>
                    <div class="row">
                        <label>Seller Phone (optional)</label>
                        <input id="seller_phone" name="seller_phone" inputmode="tel">
                        <div class="small muted" id="seller_hint"></div>
                    </div>
                </div>
                <div class="grid">
                    <div class="row">
                        <label>ID Type (optional)</label>
                        <select id="id_type" name="id_type">
                            <option value="">Select</option>
                            <option value="AADHAAR">Aadhaar</option>
                            <option value="DL">Driving License</option>
                            <option value="PAN">PAN</option>
                            <option value="VOTER">Voter ID</option>
                            <option value="OTHER">Other</option>
                        </select>
                        <div class="small">Store last-4 digits only to reduce privacy risk.</div>
                    </div>
                    <div class="row">
                        <label>ID Last-4 (optional)</label>
                        <input id="id_last4" name="id_last4" inputmode="numeric" placeholder="1234">
                    </div>
                </div>
                <div class="row">
                    <label>ID Photo (recommended)</label>
                    <input type="file" id="seller_id_photo" name="seller_id_photo" accept="image/*" capture="environment">
                    <div class="small muted">If Aadhaar photo is uploaded, OCR can auto-fill name and last-4 (when Tesseract is installed).</div>
                    <div class="small muted" id="ocr_hint"></div>
                </div>

                <div class="actions">
                    <button class="btn" type="submit">Save Purchase</button>
                    <a class="btn secondary" href="?r=inventory">Cancel</a>
                </div>
            </form>
        </div>

        <datalist id="brand_list">' . $brandOptions . '</datalist>
        <datalist id="model_list"></datalist>
        <script>window.__thresholds = ' . $thresholdsJson . ';</script>

        <script>
        (function () {
            const startBtn = document.getElementById("start_scan");
            const stopBtn = document.getElementById("stop_scan");
            const uploadBtn = document.getElementById("upload_imei");
            const imeiPhoto = document.getElementById("imei_photo");
            const wrap = document.getElementById("scan_wrap");
            const video = document.getElementById("video");
            const hint = document.getElementById("scan_hint");
            const imeiInput = document.getElementById("imei_primary");
            if (!startBtn || !stopBtn || !wrap || !video || !hint || !imeiInput) return;

            let stream = null;
            let raf = 0;
            let detector = null;
            let zxingReader = null;

            const setHint = (text) => { hint.textContent = text || ""; };

            const pickImeiFromText = (text) => {
                if (!text) return null;
                const digits = String(text).replace(/\\D+/g, "");
                if (digits.length >= 15) return digits.slice(0, 15);
                return null;
            };

            const applyImei = async (imei, message) => {
                if (!imei) return;
                imeiInput.value = imei;
                imeiInput.dispatchEvent(new Event("change", { bubbles: true }));
                await stop();
                setHint(message || "IMEI scanned.");
            };

            const loadZXing = () => new Promise((resolve, reject) => {
                if (window.ZXing) return resolve(window.ZXing);
                const existing = document.getElementById("zxing_lib");
                if (existing) {
                    existing.addEventListener("load", () => resolve(window.ZXing));
                    existing.addEventListener("error", () => reject(new Error("ZXing load failed")));
                    return;
                }
                const script = document.createElement("script");
                script.id = "zxing_lib";
                script.src = "https://unpkg.com/@zxing/library@0.20.0/umd/index.min.js";
                script.async = true;
                script.onload = () => resolve(window.ZXing);
                script.onerror = () => reject(new Error("ZXing load failed"));
                document.head.appendChild(script);
            });

            const stop = async () => {
                if (raf) cancelAnimationFrame(raf);
                raf = 0;
                if (stream) {
                    stream.getTracks().forEach((t) => t.stop());
                }
                stream = null;
                if (zxingReader) {
                    try { zxingReader.reset(); } catch (e) {}
                }
                zxingReader = null;
                wrap.style.display = "none";
                stopBtn.style.display = "none";
                startBtn.style.display = "inline-block";
            };

            const tick = async () => {
                try {
                    const codes = await detector.detect(video);
                    if (codes && codes.length) {
                        const raw = codes[0].rawValue || "";
                        const imei = pickImeiFromText(raw);
                        if (imei) {
                            await applyImei(imei, "IMEI scanned.");
                            return;
                        }
                    }
                } catch (e) {}
                raf = requestAnimationFrame(tick);
            };

            const startBarcodeDetector = async () => {
                detector = new BarcodeDetector({ formats: ["code_128", "ean_13", "ean_8", "qr_code", "data_matrix", "itf"] });
                stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: "environment" } }, audio: false });
                video.srcObject = stream;
                await video.play();
                wrap.style.display = "block";
                stopBtn.style.display = "inline-block";
                startBtn.style.display = "none";
                setHint("Scanning...");
                raf = requestAnimationFrame(tick);
            };

            const startZXing = async () => {
                const ZXing = await loadZXing();
                zxingReader = new ZXing.BrowserMultiFormatReader();
                wrap.style.display = "block";
                stopBtn.style.display = "inline-block";
                startBtn.style.display = "none";
                setHint("Scanning...");
                zxingReader.decodeFromVideoDevice(null, video, (result, err) => {
                    if (result && result.text) {
                        const imei = pickImeiFromText(result.text);
                        if (imei) applyImei(imei, "IMEI scanned.");
                    }
                });
            };

            const canCamera = !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia);
            if (!canCamera) {
                startBtn.disabled = true;
                setHint("Camera not supported. Use manual IMEI entry or upload photo.");
            }

            startBtn.addEventListener("click", async () => {
                if (!canCamera) return;
                if (!window.isSecureContext && location.protocol !== "https:") {
                    setHint("Camera needs HTTPS. Use manual IMEI entry or upload photo.");
                    return;
                }
                try {
                    if ("BarcodeDetector" in window) {
                        await startBarcodeDetector();
                    } else {
                        await startZXing();
                    }
                } catch (e) {
                    setHint("Could not start camera. Check permissions and try again.");
                }
            });

            stopBtn.addEventListener("click", async () => {
                await stop();
                setHint("");
            });

            const decodeImageFile = async (file) => {
                setHint("Reading image...");
                const url = URL.createObjectURL(file);
                const img = new Image();
                img.onload = async () => {
                    try {
                        let raw = "";
                        if ("BarcodeDetector" in window) {
                            const localDetector = new BarcodeDetector({ formats: ["code_128", "ean_13", "ean_8", "qr_code", "data_matrix", "itf"] });
                            const codes = await localDetector.detect(img);
                            raw = (codes && codes[0] && codes[0].rawValue) ? codes[0].rawValue : "";
                        }
                        if (!raw) {
                            const ZXing = await loadZXing();
                            const reader = new ZXing.BrowserMultiFormatReader();
                            const result = await reader.decodeFromImageElement(img);
                            raw = result && result.text ? result.text : "";
                            reader.reset();
                        }
                        const imei = pickImeiFromText(raw);
                        if (imei) {
                            await applyImei(imei, "IMEI read from photo.");
                        } else {
                            setHint("No IMEI found in the image. Try a clearer photo.");
                        }
                    } catch (e) {
                        setHint("Could not read IMEI from image.");
                    } finally {
                        URL.revokeObjectURL(url);
                    }
                };
                img.onerror = () => {
                    URL.revokeObjectURL(url);
                    setHint("Could not read image.");
                };
                img.src = url;
            };

            if (uploadBtn && imeiPhoto) {
                uploadBtn.addEventListener("click", () => imeiPhoto.click());
                imeiPhoto.addEventListener("change", () => {
                    const file = imeiPhoto.files && imeiPhoto.files[0];
                    if (file) decodeImageFile(file);
                });
            }
        })();
        </script>';

    $html .= '<script>
        (function () {
            const imeiInput = document.getElementById("imei_primary");
            const brand = document.getElementById("brand_input");
            const model = document.getElementById("model_input");
            const hint = document.getElementById("tac_hint");
            const sourceBadge = document.getElementById("tac_source");
            const fallbackRow = document.getElementById("tac_fallback_row");
            const fallbackSelect = document.getElementById("tac_fallback_select");
            if (!imeiInput || !brand || !model || !hint) return;
            const setSource = (text) => { if (sourceBadge) sourceBadge.textContent = text || ''; };

            let lastTac = "";
            const normalize = (value) => String(value || "").replace(/\\D+/g, "");
            const triggerStats = () => {
                if (model) model.dispatchEvent(new Event("change", { bubbles: true }));
            };
            const triggerModels = () => {
                if (brand) brand.dispatchEvent(new Event("change", { bubbles: true }));
            };
            const showFallback = (msg) => {
                if (fallbackRow) fallbackRow.style.display = "block";
                hint.textContent = msg || "";
                setSource('');
            };
            const hideFallback = () => {
                if (fallbackRow) fallbackRow.style.display = "none";
            };
            const applyBrandModel = (b, m) => {
                let filled = false;
                if (b) {
                    brand.value = b;
                    if (model) model.dataset.keep = "1";
                    triggerModels();
                    filled = true;
                }
                if (m) {
                    model.value = m;
                    triggerStats();
                    filled = true;
                }
                return filled;
            };
            if (fallbackSelect) {
                fallbackSelect.addEventListener("change", () => {
                    const opt = fallbackSelect.options[fallbackSelect.selectedIndex];
                    const b = opt ? (opt.dataset.brand || "") : "";
                    const m = opt ? (opt.dataset.model || "") : "";
                    if (b || m) {
                        applyBrandModel(b, m);
                        hint.textContent = "Filled from inventory.";
                        hideFallback();
                    }
                });
            }

            const lookup = async () => {
                const digits = normalize(imeiInput.value);
                if (digits.length < 8) return;
                const tac = digits.slice(0, 8);
                if (tac === lastTac) return;
                lastTac = tac;
                hint.textContent = "Looking up TAC...";
                setSource('');
                try {
                    const res = await fetch("?r=tac_lookup&imei=" + encodeURIComponent(digits), { credentials: "same-origin" });
                    if (!res.ok) {
                        hint.textContent = "";
                        setSource('');
                        return;
                    }
                    const data = await res.json();
                    if (!data.available) {
                        showFallback("TAC database not installed. Pick from inventory.");
                        return;
                    }
                    if (!data.found) {
                        showFallback("No TAC match found. Pick from inventory.");
                        return;
                    }
                    hideFallback();
                    const filled = applyBrandModel(data.brand || "", data.model || "");
                    hint.textContent = filled ? "Auto-filled from IMEI TAC." : "TAC match found.";
                    const label = data.source_label || data.source || "";
                    const updated = data.source_updated_at ? (" • " + data.source_updated_at) : "";
                    setSource(label ? ("TAC Source: " + label + updated) : "");
                } catch (e) {
                    hint.textContent = "";
                    setSource('');
                }
            };

            imeiInput.addEventListener("change", lookup);
            imeiInput.addEventListener("blur", lookup);
        })();
    </script>';

    $html .= '<script>
        (function () {
            const brand = document.getElementById("brand_input");
            const model = document.getElementById("model_input");
            const modelList = document.getElementById("model_list");
            const badges = document.getElementById("model_badges");
            let lastBrand = "";
            const setModels = (items) => {
                modelList.innerHTML = "";
                (items || []).forEach((m) => {
                    const opt = document.createElement("option");
                    opt.value = m;
                    modelList.appendChild(opt);
                });
            };
            const loadModels = async () => {
                const b = (brand.value || "").trim();
                if (!b || b === lastBrand) return;
                lastBrand = b;
                if (badges) badges.textContent = "";
                try {
                    const res = await fetch("?r=catalog_models&brand=" + encodeURIComponent(b), { credentials: "same-origin" });
                    if (!res.ok) return;
                    const data = await res.json();
                    setModels(data.models || []);
                    const keep = model && model.dataset && model.dataset.keep === "1";
                    if (model) {
                        if (keep) {
                            model.dataset.keep = "";
                        } else {
                            model.value = "";
                            model.focus();
                        }
                    }
                } catch (e) {}
            };

            const cfg = (window.__thresholds || {});
            const hotMin = Number(cfg.hotSold30Min ?? 3);
            const warmMin = Math.min(Number(cfg.warmSold30Min ?? 1), Math.max(0, hotMin - 1));
            const stockHighMin = Number(cfg.stockHighInStockMin ?? 3);
            const agingWarnDays = Number(cfg.agingWarnDays ?? 30);
            const slowRiskDays = Number(cfg.slowMoverRiskDays ?? 60);

            const tag = (text, cls) => \'<span class="tag \' + cls + \'">\' + text + \'</span>\';

            const loadStats = async () => {
                const b = (brand.value || "").trim();
                const m = (model.value || "").trim();
                if (!badges) return;
                if (!b || !m) {
                    badges.textContent = "";
                    return;
                }
                badges.textContent = "Checking demand...";
                try {
                    const res = await fetch("?r=model_stats&brand=" + encodeURIComponent(b) + "&model=" + encodeURIComponent(m), { credentials: "same-origin" });
                    if (!res.ok) {
                        badges.textContent = "";
                        return;
                    }
                    const s = await res.json();
                    const sold30 = Number(s.sold_30d || 0);
                    const sold90 = Number(s.sold_90d || 0);
                    const inStock = Number(s.in_stock || 0);
                    const oldest = s.oldest_in_stock_days === null || s.oldest_in_stock_days === undefined ? null : Number(s.oldest_in_stock_days);

                    let demandLabel = "COLD";
                    let demandCls = "bad";
                    if (sold30 >= hotMin) { demandLabel = "HOT"; demandCls = "ok"; }
                    else if (sold30 >= warmMin) { demandLabel = "WARM"; demandCls = "warn"; }

                    const parts = [];
                    parts.push(tag(demandLabel, demandCls));
                    if (inStock >= stockHighMin) parts.push(tag("STOCK HIGH", "warn"));
                    if (oldest !== null && oldest >= slowRiskDays) parts.push(tag("SLOW-MOVER RISK", "bad"));
                    else if (oldest !== null && oldest >= agingWarnDays) parts.push(tag("AGING STOCK", "warn"));

                    const meta = "Sold30: " + sold30 + " • Sold90: " + sold90 + " • InStock: " + inStock + (oldest !== null ? " • Oldest: " + oldest + "d" : "");
                    badges.innerHTML = parts.join(" ") + \'<div class="small muted" style="margin-top:6px">\' + meta + \'</div>\';
                } catch (e) {
                    badges.textContent = "";
                }
            };
            brand.addEventListener("change", loadModels);
            brand.addEventListener("blur", loadModels);
            model.addEventListener("change", loadStats);
            model.addEventListener("blur", loadStats);
        })();
    </script>';

    $html .= '<script>
        (function () {
            const phone = document.getElementById("seller_phone");
            const name = document.getElementById("seller_name");
            const idType = document.getElementById("id_type");
            const idLast4 = document.getElementById("id_last4");
            const hint = document.getElementById("seller_hint");
            if (!phone || !name) return;

            const lookupSeller = async () => {
                const p = (phone.value || "").trim();
                if (!p) return;
                if (hint) hint.textContent = "Checking seller...";
                try {
                    const res = await fetch("?r=seller_lookup&phone=" + encodeURIComponent(p), { credentials: "same-origin" });
                    if (!res.ok) {
                        if (hint) hint.textContent = "";
                    setSource('');
                        return;
                    }
                    const data = await res.json();
                    if (!data || !data.found) {
                        if (hint) hint.textContent = "";
                    setSource('');
                        return;
                    }
                    if (data.name && !name.value) name.value = data.name;
                    if (idType && data.id_type && !idType.value) idType.value = data.id_type;
                    if (idLast4 && data.id_last4 && !idLast4.value) idLast4.value = data.id_last4;
                    if (hint) hint.textContent = "Previous seller found. Auto-filled details.";
                } catch (e) {
                    if (hint) hint.textContent = "";
                    setSource('');
                }
            };

            phone.addEventListener("blur", lookupSeller);
        })();
    </script>';

    $html .= '<script>
        (function () {
            const input = document.getElementById("seller_id_photo");
            const hint = document.getElementById("ocr_hint");
            const name = document.getElementById("seller_name");
            const idType = document.getElementById("id_type");
            const idLast4 = document.getElementById("id_last4");
            if (!input || !hint) return;

            const setHint = (text) => { hint.textContent = text || ""; };

            const loadTesseract = () => new Promise((resolve, reject) => {
                if (window.Tesseract) return resolve(window.Tesseract);
                const existing = document.getElementById("tesseract_js");
                if (existing) {
                    existing.addEventListener("load", () => resolve(window.Tesseract));
                    existing.addEventListener("error", () => reject(new Error("Tesseract load failed")));
                    return;
                }
                const script = document.createElement("script");
                script.id = "tesseract_js";
                script.src = "https://unpkg.com/tesseract.js@5.0.4/dist/tesseract.min.js";
                script.async = true;
                script.onload = () => resolve(window.Tesseract);
                script.onerror = () => reject(new Error("Tesseract load failed"));
                document.head.appendChild(script);
            });

            const parseAadhaar = (text) => {
                const out = { name: "", last4: "" };
                if (!text) return out;
                const digits = text.replace(/\\D+/g, "");
                if (digits.length >= 12) out.last4 = digits.slice(-4);

                const lines = text.split(/\\n+/).map((l) => l.trim()).filter(Boolean);
                const skip = /^(government|govt|india|uidai|aadhaar|enrol|enrollment|dob|year|birth|male|female|address|resident|help|download|support|portal|valid|issue|scan|qr|vid|s\\/o|d\\/o|w\\/o)/i;
                for (let i = 0; i < lines.length; i++) {
                    const line = lines[i];
                    if (skip.test(line)) continue;
                    if (/[A-Za-z]/.test(line) && line.length >= 3 && line.length <= 50) {
                        out.name = line;
                        break;
                    }
                }
                return out;
            };

            input.addEventListener("change", async () => {
                const file = input.files && input.files[0];
                if (!file) return;
                setHint("Reading ID...");
                try {
                    const Tesseract = await loadTesseract();
                    const result = await Tesseract.recognize(file, "eng", {
                        logger: (m) => {
                            if (m && m.status === "recognizing text" && typeof m.progress === "number") {
                                setHint("Reading ID... " + Math.round(m.progress * 100) + "%");
                            }
                        }
                    });
                    const text = (result && result.data && result.data.text) ? result.data.text : "";
                    const parsed = parseAadhaar(text);

                    let filled = false;
                    if (idType && !idType.value) { idType.value = "AADHAAR"; filled = true; }
                    if (idLast4 && parsed.last4 && !idLast4.value) { idLast4.value = parsed.last4; filled = true; }
                    if (name && parsed.name && !name.value) { name.value = parsed.name; filled = true; }

                    setHint(filled ? "ID read. Auto-filled details." : "ID read. Please confirm details.");
                } catch (e) {
                    setHint("OCR not available. You can fill details manually.");
                }
            });
        })();
    </script>';


    echo page('Buy', $html, $user);
    exit;
}

if ($route === 'device') {
    $id = (int)($_GET['id'] ?? 0);
    $stmt = db()->prepare('SELECT d.*, p.id AS purchase_id, p.purchase_price, p.target_selling_price, p.purchased_at,
                               p.created_by_user_id, p.approval_status, p.approved_by_user_id, p.approved_at, p.rejection_reason,
                               p.is_archived AS purchase_is_archived,
                               uc.username AS procured_by_username,
                               ua.username AS approved_by_username,
                               s.full_name AS seller_name, s.phone AS seller_phone, s.id_type, s.id_last4
                           FROM devices d
                           JOIN purchases p ON p.device_id = d.id
                           LEFT JOIN users uc ON uc.id = p.created_by_user_id
                           LEFT JOIN users ua ON ua.id = p.approved_by_user_id
                           JOIN sellers s ON s.id = p.seller_id
                           WHERE d.id = :id');
    $stmt->execute([':id' => $id]);
    $device = $stmt->fetch();
    if (!$device) {
        http_response_code(404);
        echo page('Not Found', '<p>Device not found.</p>', $user);
        exit;
    }

    $isApproved = ((string)($device['approval_status'] ?? 'APPROVED')) === 'APPROVED';
    $isPending = ((string)($device['approval_status'] ?? '')) === 'PENDING';
    $isRejected = ((string)($device['approval_status'] ?? '')) === 'REJECTED';
    $canManagePending = is_owner($user);
    $showArchived = (int)($_GET['archived'] ?? 0) === 1;

    $stmt = db()->prepare('SELECT * FROM cost_items WHERE device_id = :id ORDER BY id DESC');
    $stmt->execute([':id' => $id]);
    $costItems = $stmt->fetchAll();
    $refurb = 0.0;
    foreach ($costItems as $ci) {
        $refurb += (float)$ci['amount'];
    }
    $trueCost = (float)$device['purchase_price'] + $refurb;

    $stmt = db()->prepare('SELECT * FROM attachments
                           WHERE ((entity_type = \'DEVICE\' AND entity_id = :did) OR (entity_type = \'SELLER\' AND entity_id = (SELECT seller_id FROM purchases WHERE device_id = :did)))
                             AND (is_archived = 0 OR :show = 1)
                           ORDER BY id DESC');
    $stmt->execute([':did' => $id, ':show' => $showArchived ? 1 : 0]);
    $attachments = $stmt->fetchAll();

    $stmt = db()->prepare('SELECT * FROM sales WHERE device_id = :did');
    $stmt->execute([':did' => $id]);
    $sale = $stmt->fetch();

    $profitHtml = '';
    if ($sale && is_owner($user)) {
        $pointsRedeemed = (float)($sale['points_redeemed_amount'] ?? 0);
        $total = (float)$sale['selling_price'] - (float)$sale['discount_amount'] - $pointsRedeemed;
        $net = $total - $trueCost;
        $stmt = db()->prepare('SELECT COALESCE(SUM(CASE WHEN type = \'RECEIVED\' THEN amount ELSE -amount END),0) AS paid FROM sale_payments WHERE sale_id = :id');
        $stmt->execute([':id' => (int)$sale['id']]);
        $paid = (float)($stmt->fetch()['paid'] ?? 0);
        $balance = $total - $paid;
        $profitHtml = '<div class="card"><h1>Profit (Per Device)</h1>
            <div class="grid3">
                <div><div class="small muted">True Cost</div><div><strong>₹' . h(number_format($trueCost, 2)) . '</strong></div></div>
                <div><div class="small muted">Sold For</div><div><strong>₹' . h(number_format((float)$sale['selling_price'], 2)) . '</strong></div></div>
                <div><div class="small muted">Net Profit</div><div><strong>₹' . h(number_format($net, 2)) . '</strong></div></div>
            </div>
            <div style="height:10px"></div>
            <div class="grid3">
                <div><div class="small muted">Total</div><div><strong>₹' . h(number_format($total, 2)) . '</strong></div></div>
                <div><div class="small muted">Paid</div><div><strong>₹' . h(number_format($paid, 2)) . '</strong></div></div>
                <div><div class="small muted">Balance</div><div><strong>₹' . h(number_format(max(0, $balance), 2)) . '</strong></div></div>
            </div>
            <div style="margin-top:10px" class="actions">
                <a class="btn" href="?r=invoice&id=' . (int)$sale['id'] . '">Open Invoice</a>
                ' . ($balance > 0.001 ? '<a class="btn secondary" href="?r=payment_add&id=' . (int)$sale['id'] . '">Add Payment</a>' : '<span class="tag ok">PAID</span>') . '
            </div>
        </div><div style="height:12px"></div>';
    }

    $statusOptions = '';
    foreach (['IN_STOCK' => 'In Stock', 'UNDER_REPAIR' => 'Under Repair', 'RESERVED' => 'Reserved', 'SOLD' => 'Sold'] as $k => $label) {
        $sel = $k === $device['status'] ? ' selected' : '';
        $statusOptions .= '<option value="' . h($k) . '"' . $sel . '>' . h($label) . '</option>';
    }

    $activeAtt = [];
    $archivedAtt = [];
    foreach ($attachments as $a) {
        if ((int)($a['is_archived'] ?? 0) === 1) {
            $archivedAtt[] = $a;
        } else {
            $activeAtt[] = $a;
        }
    }

    $renderAttGrid = static function (array $list, bool $archived) use ($user, $id): string {
        if (!$list) {
            return '<div class="muted">None.</div>';
        }
        $out = '<div class="grid">';
        foreach ($list as $a) {
            $actions = '';
            if (is_owner($user)) {
                if ($archived) {
                    $actions = '<div class="noprint actions" style="margin-top:10px">'
                        . '<form method="post" action="?r=attachment_restore" style="margin:0" onsubmit="return confirm(\'Restore this attachment?\')">'
                        . '<input type="hidden" name="id" value="' . (int)$a['id'] . '">'
                        . '<input type="hidden" name="device_id" value="' . (int)$id . '">'
                        . '<button class="btn secondary" type="submit">Restore</button>'
                        . '</form>'
                        . '<form method="post" action="?r=attachment_purge" style="margin:0" onsubmit="return confirm(\'Permanently delete this attachment?\')">'
                        . '<input type="hidden" name="id" value="' . (int)$a['id'] . '">'
                        . '<input type="hidden" name="device_id" value="' . (int)$id . '">'
                        . '<button class="btn danger" type="submit">Purge</button>'
                        . '</form>'
                        . '</div>';
                } else {
                    $actions = '<div class="noprint" style="margin-top:10px">'
                        . '<form method="post" action="?r=attachment_delete" style="margin:0" onsubmit="return confirm(\'Archive this attachment?\')">'
                        . '<input type="hidden" name="id" value="' . (int)$a['id'] . '">'
                        . '<input type="hidden" name="device_id" value="' . (int)$id . '">'
                        . '<button class="btn danger" type="submit">Archive</button>'
                        . '</form>'
                        . '</div>';
                }
            }
            $meta = h((string)$a['entity_type']) . ' • ' . h((string)$a['kind']) . ($archived ? ' • <span class="tag bad">ARCHIVED</span>' : '');
            $out .= '<div class="card"><div class="small muted">' . $meta . '</div>'
                . '<div style="margin-top:8px"><a href="' . h((string)$a['path']) . '" target="_blank" rel="noopener">'
                . '<img src="' . h((string)$a['path']) . '" style="width:100%; border-radius: 12px; border: 1px solid rgba(255,255,255,0.08)"></a></div>'
                . $actions
                . '</div>';
        }
        $out .= '</div>';
        return $out;
    };

    $attachmentsHtml = '<div class="actions noprint" style="justify-content:space-between; margin-bottom:10px">'
        . '<div class="small muted">Active</div>'
        . '<a class="btn secondary" href="?r=device&id=' . (int)$id . ($showArchived ? '' : '&archived=1') . '">' . ($showArchived ? 'Hide Archived' : 'Show Archived') . '</a>'
        . '</div>'
        . $renderAttGrid($activeAtt, false);

    if ($showArchived) {
        $attachmentsHtml .= '<div style="height:12px"></div><div class="small muted">Archived</div><div style="height:10px"></div>' . $renderAttGrid($archivedAtt, true);
    }

    $costRows = '';
    foreach ($costItems as $ci) {
        $costRows .= '<tr><td>' . h((string)$ci['type']) . '</td><td>₹' . h(number_format((float)$ci['amount'], 2)) . '</td><td>' . h((string)$ci['notes']) . '</td><td class="small muted">' . h((string)$ci['created_at']) . '</td></tr>';
    }
    if ($costRows === '') {
        $costRows = '<tr><td colspan="4" class="muted">No refurb/repair costs logged.</td></tr>';
    }

    $sellAction = '';
    if (($device['status'] ?? '') !== 'SOLD' && $isApproved && (int)($device['is_archived'] ?? 0) !== 1) {
        $sellAction = '<a class="btn" href="?r=sale_new&device_id=' . (int)$id . '">Sell This Device</a>';
    }

    $archiveActions = '';
    if (is_owner($user)) {
        $isDevArchived = (int)($device['is_archived'] ?? 0) === 1 || (int)($device['purchase_is_archived'] ?? 0) === 1;
        if ($isDevArchived) {
            $archiveActions = '<form method="post" action="?r=device_restore" style="margin:0" onsubmit="return confirm(\'Restore this device and related purchase/sale?\')">'
                . '<input type="hidden" name="id" value="' . (int)$id . '">'
                . '<button class="btn secondary" type="submit">Restore</button>'
                . '</form>';
        } else {
            $archiveActions = '<form method="post" action="?r=device_archive" style="margin:0" onsubmit="return confirm(\'Archive this device and related purchase/sale?\')">'
                . '<input type="hidden" name="id" value="' . (int)$id . '">'
                . '<button class="btn danger" type="submit">Archive</button>'
                . '</form>';
        }
    }

    $approvalTag = '<span class="tag ok">APPROVED</span>';
    if ($isPending) {
        $approvalTag = '<span class="tag warn">PENDING APPROVAL</span>';
    } elseif ($isRejected) {
        $approvalTag = '<span class="tag bad">REJECTED</span>';
    }

    $approvalActions = '';
    if ($isPending && $canManagePending) {
        $approvalActions = '<div class="actions noprint" style="margin-top:10px">'
            . '<form method="post" action="?r=purchase_approve" style="margin:0" onsubmit="return confirm(\'Approve this purchase?\')">'
            . '<input type="hidden" name="id" value="' . (int)$device['purchase_id'] . '">'
            . '<button class="btn" type="submit">Approve</button>'
            . '</form>'
            . '<form method="post" action="?r=purchase_reject" style="margin:0; display:flex; gap:8px" onsubmit="return confirm(\'Reject this purchase?\')">'
            . '<input type="hidden" name="id" value="' . (int)$device['purchase_id'] . '">'
            . '<input name="reason" placeholder="Reason (optional)">'
            . '<button class="btn danger" type="submit">Reject</button>'
            . '</form>'
            . '</div>';
    }

    $html = '<h1>Device Passport</h1>'
        . $profitHtml
        . '<div class="card">
            <div class="grid">
                <div>
                    <div class="small muted">Device</div>
                    <div><strong>' . h(trim((string)($device['brand'] . ' ' . $device['model']))) . '</strong> ' . tag_for_grade((string)$device['condition_grade']) . '</div>
                    <div class="small muted">Variant: ' . h((string)$device['variant']) . '</div>
                    <div class="small muted" style="margin-top:10px">Procurement</div>
                    <div>' . $approvalTag . '</div>
                    <div class="small muted" style="margin-top:6px">Entered by: ' . h((string)($device['procured_by_username'] ?? '')) . '</div>
                    ' . ($device['approved_by_username'] ? '<div class="small muted">Approved by: ' . h((string)$device['approved_by_username']) . '</div>' : '') . '
                    ' . ($device['rejection_reason'] ? '<div class="small muted">Reason: ' . h((string)$device['rejection_reason']) . '</div>' : '') . '
                    ' . $approvalActions . '
                    <div style="margin-top:10px" class="small muted">IMEI</div>
                    <div><span class="tag">' . h((string)$device['imei_primary']) . '</span></div>'
                    . ($device['imei_secondary'] ? '<div class="small muted" style="margin-top:6px">IMEI2: <span class="tag">' . h((string)$device['imei_secondary']) . '</span></div>' : '')
                    . '
                </div>
                <div>
                    <div class="small muted">Seller (KYC)</div>
                    <div><strong>' . h((string)$device['seller_name']) . '</strong></div>
                    <div class="small muted">Phone: ' . h((string)$device['seller_phone']) . '</div>
                    <div class="small muted">ID: ' . h((string)$device['id_type']) . ($device['id_last4'] ? ' • ****' . h((string)$device['id_last4']) : '') . '</div>
                    <div style="margin-top:10px" class="small muted">Purchase</div>
                    <div class="small muted">Buy: ₹' . h(number_format((float)$device['purchase_price'], 2)) . '</div>
                    <div class="small muted">Refurb: ₹' . h(number_format($refurb, 2)) . '</div>
                    <div><strong>True Cost: ₹' . h(number_format($trueCost, 2)) . '</strong></div>
                    ' . ($device['target_selling_price'] !== null ? '<div class="small muted">Target: ₹' . h(number_format((float)$device['target_selling_price'], 2)) . '</div>' : '') . '
                </div>
            </div>
            <div style="height:12px"></div>
            <div class="actions noprint">'
                . ($isApproved ? '<form method="post" action="?r=device_status&id=' . (int)$id . '" style="display:flex; gap:10px; align-items:end; flex-wrap:wrap">
                        <div style="min-width:220px">
                            <label>Status</label>
                            <select name="status">' . $statusOptions . '</select>
                        </div>
                        <button class="btn secondary" type="submit">Update Status</button>
                    </form>' : '<div class="small muted">Status/actions are locked until owner approval.</div>')
                . '<span class="spacer"></span>'
                . $sellAction
                . '<a class="btn secondary" href="?r=inquiry_new&auto_open=1&item_type=DEVICE&item_desc=' . urlencode(trim((string)($device['brand'] . ' ' . $device['model'] . ' ' . (string)($device['variant'] ?? '')))) . '">Inquiry (This Model)</a>'
                . $archiveActions
                . '<a class="btn secondary" href="?r=inventory">Back</a>
            </div>
        </div>

        <div style="height:12px"></div>
        <div class="card">
            <h1>Repair / Refurb Costs</h1>
            ' . ($isApproved ? '<form class="noprint" method="post" action="?r=cost_add&device_id=' . (int)$id . '">
                <div class="grid3">
                    <div class="row">
                        <label>Type</label>
                        <select name="type">
                            <option value="PART">Part</option>
                            <option value="LABOR">Labor</option>
                            <option value="ACCESSORY">Accessory</option>
                            <option value="OTHER">Other</option>
                        </select>
                    </div>
                    <div class="row">
                        <label>Amount (₹)</label>
                        <input name="amount" inputmode="decimal" required>
                    </div>
                    <div class="row">
                        <label>Notes (optional)</label>
                        <input name="notes">
                    </div>
                </div>
                <div class="actions">
                    <button class="btn" type="submit">Add Cost</button>
                </div>
            </form>' : '<div class="small muted noprint">Costs are locked until owner approval.</div>') . '
            <div style="height:10px"></div>
            <table>
                <thead><tr><th>Type</th><th>Amount</th><th>Notes</th><th>When</th></tr></thead>
                <tbody>' . $costRows . '</tbody>
            </table>
        </div>

        <div style="height:12px"></div>
        <div class="card">
            <h1>Attachments</h1>
            ' . $attachmentsHtml . '
        </div>';

    echo page('Device', $html, $user);
    exit;
}

if ($route === 'device_status' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int)($_GET['id'] ?? 0);
    $status = strtoupper(trim((string)($_POST['status'] ?? '')));
    if (!in_array($status, ['IN_STOCK', 'UNDER_REPAIR', 'RESERVED', 'SOLD'], true)) {
        flash_set('error', 'Invalid status.');
        redirect('?r=device&id=' . $id);
    }

    $stmt = db()->prepare('SELECT approval_status FROM purchases WHERE device_id = :id');
    $stmt->execute([':id' => $id]);
    $p = $stmt->fetch();
    if (!$p || (string)($p['approval_status'] ?? '') !== 'APPROVED') {
        flash_set('error', 'This device is not approved yet.');
        redirect('?r=device&id=' . $id);
    }

    $stmt = db()->prepare('SELECT status FROM devices WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $current = $stmt->fetch();
    if (!$current) {
        flash_set('error', 'Device not found.');
        redirect('?r=inventory');
    }

    db()->prepare('UPDATE devices SET status = :s WHERE id = :id')->execute([':s' => $status, ':id' => $id]);
    audit((int)$user['id'], 'device_status_updated', 'DEVICE', $id, ['from' => $current['status'], 'to' => $status]);
    flash_set('ok', 'Status updated.');
    redirect('?r=device&id=' . $id);
}

if ($route === 'cost_add' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $deviceId = (int)($_GET['device_id'] ?? 0);
    $type = trim((string)($_POST['type'] ?? 'OTHER'));
    $amount = (float)($_POST['amount'] ?? 0);
    $notes = trim((string)($_POST['notes'] ?? ''));

    $stmt = db()->prepare('SELECT approval_status FROM purchases WHERE device_id = :id');
    $stmt->execute([':id' => $deviceId]);
    $p = $stmt->fetch();
    if (!$p || (string)($p['approval_status'] ?? '') !== 'APPROVED') {
        flash_set('error', 'This device is not approved yet.');
        redirect('?r=device&id=' . $deviceId);
    }

    if ($amount <= 0) {
        flash_set('error', 'Amount must be greater than 0.');
        redirect('?r=device&id=' . $deviceId);
    }
    if ($type === '') {
        $type = 'OTHER';
    }

    $stmt = db()->prepare('INSERT INTO cost_items (device_id, type, amount, notes, created_at, created_by_user_id) VALUES (:d, :t, :a, :n, :c, :u)');
    $stmt->execute([
        ':d' => $deviceId,
        ':t' => $type,
        ':a' => $amount,
        ':n' => $notes !== '' ? $notes : null,
        ':c' => now(),
        ':u' => (int)$user['id'],
    ]);
    audit((int)$user['id'], 'cost_item_added', 'DEVICE', $deviceId, ['type' => $type, 'amount' => $amount]);
    flash_set('ok', 'Cost added.');
    redirect('?r=device&id=' . $deviceId);
}

if ($route === 'sale_new') {
    $deviceId = (int)($_GET['device_id'] ?? 0);
    $stmt = db()->prepare('SELECT d.*, p.purchase_price, p.purchased_at,
                               COALESCE((SELECT SUM(amount) FROM cost_items ci WHERE ci.device_id = d.id), 0) AS refurb_cost
                           FROM devices d
                           JOIN purchases p ON p.device_id = d.id
                           WHERE p.approval_status = \'APPROVED\' AND d.id = :id');
    $stmt->execute([':id' => $deviceId]);
    $device = $stmt->fetch();
    if (!$device) {
        flash_set('error', 'Device not found (or not approved yet).');
        redirect('?r=inventory');
    }
    if (($device['status'] ?? '') === 'SOLD') {
        flash_set('error', 'Device already sold.');
        redirect('?r=device&id=' . $deviceId);
    }

    $trueCost = (float)$device['purchase_price'] + (float)$device['refurb_cost'];
    $ageDays = 0;
    if (!empty($device['purchased_at'])) {
        try {
            $purchasedAt = new DateTimeImmutable((string)$device['purchased_at']);
            $ageDays = (int)floor(((new DateTimeImmutable('now'))->getTimestamp() - $purchasedAt->getTimestamp()) / 86400);
        } catch (Throwable $e) {
            $ageDays = 0;
        }
    }

    $sold30 = 0;
    try {
        $now = new DateTimeImmutable('now');
        $from30 = $now->modify('-30 days')->format(DateTimeInterface::ATOM);
        $toIso = $now->format(DateTimeInterface::ATOM);
        $stmt = db()->prepare('SELECT COUNT(*) AS c
                               FROM sales sa
                               JOIN devices d ON d.id = sa.device_id
                               WHERE d.brand = :b AND d.model = :m AND sa.sold_at BETWEEN :f AND :t');
        $stmt->execute([':b' => (string)$device['brand'], ':m' => (string)$device['model'], ':f' => $from30, ':t' => $toIso]);
        $sold30 = (int)($stmt->fetch()['c'] ?? 0);
    } catch (Throwable $e) {
        $sold30 = 0;
    }
    $demandTag = '<span class="tag bad">COLD</span>';
    $hotMin = settings_get_int('demand_hot_sold30_min', 3);
    $warmMin = settings_get_int('demand_warm_sold30_min', 1);
    if ($warmMin >= $hotMin) {
        $warmMin = max(0, $hotMin - 1);
    }
    if ($sold30 >= $hotMin) {
        $demandTag = '<span class="tag ok">HOT</span>';
    } elseif ($sold30 >= $warmMin) {
        $demandTag = '<span class="tag warn">WARM</span>';
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $selling = (float)($_POST['selling_price'] ?? 0);
        $discount = (float)($_POST['discount_amount'] ?? 0);
        $customerName = trim((string)($_POST['customer_name'] ?? ''));
        $customerPhoneRaw = trim((string)($_POST['customer_phone'] ?? ''));
        $customerPhone = normalize_phone($customerPhoneRaw);
        $warranty = trim((string)($_POST['warranty_text'] ?? ''));
        $referralCodeUsed = strtoupper(trim((string)($_POST['referral_code'] ?? '')));
        $redeemPointsIn = (string)($_POST['redeem_points'] ?? '');
        $redeemPoints = $redeemPointsIn === '' ? 0 : (int)preg_replace('/\D+/', '', $redeemPointsIn);
        $paymentMode = strtoupper(trim((string)($_POST['payment_mode'] ?? 'FULL')));
        $paymentAmountIn = (string)($_POST['payment_amount'] ?? '');
        $paymentAmount = $paymentAmountIn === '' ? 0.0 : (float)$paymentAmountIn;
        $paymentMethod = strtoupper(trim((string)($_POST['payment_method'] ?? 'CASH')));
        $paymentRef = trim((string)($_POST['payment_reference'] ?? ''));

        if ($selling <= 0) {
            flash_set('error', 'Selling price must be greater than 0.');
            redirect('?r=sale_new&device_id=' . $deviceId);
        }
        if ($discount < 0) {
            $discount = 0;
        }
        $totalBeforePoints = $selling - $discount;
        if ($totalBeforePoints <= 0) {
            flash_set('error', 'Total must be greater than 0.');
            redirect('?r=sale_new&device_id=' . $deviceId);
        }
        $pointsRedeemedAmount = 0.0;
        $buyerCustomer = null;
        $referrerCustomerId = null;
        $referralPoints = 0;

        $maxRedeemPct = settings_get_int('referral_max_redeem_pct', 5);
        if ($maxRedeemPct < 0) $maxRedeemPct = 0;
        if ($maxRedeemPct > 100) $maxRedeemPct = 100;

        if ($redeemPoints < 0) {
            $redeemPoints = 0;
        }
        if ($redeemPoints > 0 || $referralCodeUsed !== '') {
            if ($customerPhone === '') {
                flash_set('error', 'Customer phone is required for referral/redeem.');
                redirect('?r=sale_new&device_id=' . $deviceId);
            }
            $buyerCustomer = customer_find_or_create_by_phone($customerPhone, $customerName !== '' ? $customerName : null);
            if (!$buyerCustomer) {
                flash_set('error', 'Invalid customer phone.');
                redirect('?r=sale_new&device_id=' . $deviceId);
            }
            if ((int)($buyerCustomer['is_blacklisted'] ?? 0) === 1) {
                flash_set('error', 'Customer is blacklisted.');
                redirect('?r=sale_new&device_id=' . $deviceId);
            }
        }

        if ($redeemPoints > 0 && $buyerCustomer) {
            $buyerId = (int)$buyerCustomer['id'];
            $balancePts = customer_points_balance($buyerId);
            $maxByPct = (int)floor($totalBeforePoints * ($maxRedeemPct / 100));
            if ($maxByPct < 0) $maxByPct = 0;
            $redeem = min($redeemPoints, $balancePts, $maxByPct, (int)floor($totalBeforePoints));
            $pointsRedeemedAmount = (float)$redeem;
        }

        $total = $totalBeforePoints - $pointsRedeemedAmount;
        if ($total <= 0) {
            flash_set('error', 'Total after points must be greater than 0.');
            redirect('?r=sale_new&device_id=' . $deviceId);
        }

        if ($referralCodeUsed !== '') {
            $ref = referral_code_lookup($referralCodeUsed);
            if (!$ref || (int)($ref['is_active'] ?? 0) !== 1) {
                flash_set('error', 'Invalid referral code.');
                redirect('?r=sale_new&device_id=' . $deviceId);
            }
            $referrerCustomerId = (int)$ref['customer_id'];
            if ($buyerCustomer && $referrerCustomerId === (int)$buyerCustomer['id']) {
                flash_set('error', 'Self-referral is not allowed.');
                redirect('?r=sale_new&device_id=' . $deviceId);
            }
            $rateBp = settings_get_int('referral_earn_rate_bp', 50);
            if ($rateBp < 0) $rateBp = 0;
            if ($rateBp > 10000) $rateBp = 10000;
            $referralPoints = (int)floor($total * ($rateBp / 10000));
            if ($referralPoints < 0) $referralPoints = 0;
        }

        $net = $total - $trueCost;
        if ($net < 0 && !is_owner($user)) {
            flash_set('error', 'Selling below True Cost requires Owner login.');
            redirect('?r=sale_new&device_id=' . $deviceId);
        }

        if (!in_array($paymentMode, ['FULL', 'PART', 'NONE'], true)) {
            $paymentMode = 'FULL';
        }
        if (!in_array($paymentMethod, ['CASH', 'UPI', 'BANK', 'CARD', 'OTHER'], true)) {
            $paymentMethod = 'CASH';
        }
        if ($paymentMode === 'FULL') {
            $paymentAmount = $total;
        } elseif ($paymentMode === 'NONE') {
            $paymentAmount = 0.0;
        } else {
            if ($paymentAmount <= 0) {
                flash_set('error', 'Payment amount must be greater than 0 for part payment.');
                redirect('?r=sale_new&device_id=' . $deviceId);
            }
            if ($paymentAmount >= $total) {
                $paymentAmount = $total;
            }
        }

        db()->beginTransaction();
        try {
            $customerId = null;
            if ($customerPhone !== '') {
                $c = customer_find_or_create_by_phone($customerPhone, $customerName !== '' ? $customerName : null);
                if ($c) {
                    $customerId = (int)$c['id'];
                }
            }

            $stmt = db()->prepare('INSERT INTO sales (device_id, customer_id, customer_name, customer_phone, selling_price, discount_amount, points_redeemed_amount, referral_code_used, referral_referrer_customer_id, warranty_text, sold_at, created_by_user_id)
                                   VALUES (:d, :cid, :cn, :cp, :sp, :da, :pra, :rc, :rr, :wt, :sa, :u)');
            $stmt->execute([
                ':d' => $deviceId,
                ':cid' => $customerId,
                ':cn' => $customerName !== '' ? $customerName : null,
                ':cp' => $customerPhone !== '' ? $customerPhone : null,
                ':sp' => $selling,
                ':da' => $discount,
                ':pra' => $pointsRedeemedAmount,
                ':rc' => $referralCodeUsed !== '' ? $referralCodeUsed : null,
                ':rr' => $referrerCustomerId,
                ':wt' => $warranty !== '' ? $warranty : null,
                ':sa' => now(),
                ':u' => (int)$user['id'],
            ]);
            $saleId = (int)db()->lastInsertId();

            db()->prepare('UPDATE devices SET status = :s WHERE id = :id')->execute([':s' => 'SOLD', ':id' => $deviceId]);

            if ($pointsRedeemedAmount > 0 && $customerId !== null) {
                $stmt = db()->prepare('INSERT INTO customer_points (customer_id, points, type, sale_id, note, expires_at, created_at, created_by_user_id)
                                       VALUES (:cid, :p, :t, :sid, :n, NULL, :c, :u)');
                $stmt->execute([
                    ':cid' => $customerId,
                    ':p' => 0 - (int)$pointsRedeemedAmount,
                    ':t' => 'REDEEM',
                    ':sid' => $saleId,
                    ':n' => 'Redeemed on purchase',
                    ':c' => now(),
                    ':u' => (int)$user['id'],
                ]);
            }

            if ($referrerCustomerId !== null && $customerId !== null && $referralPoints > 0) {
                $delayDays = settings_get_int('referral_credit_delay_days', 3);
                if ($delayDays < 0) $delayDays = 0;
                $availableAt = (new DateTimeImmutable(now()))->modify('+' . $delayDays . ' days')->format(DateTimeInterface::ATOM);
                $stmt = db()->prepare('INSERT INTO referral_rewards (sale_id, buyer_customer_id, referrer_customer_id, code, points, status, available_at, created_at, processed_at)
                                       VALUES (:sid, :bid, :rid, :c, :p, :s, :a, :t, NULL)');
                $stmt->execute([
                    ':sid' => $saleId,
                    ':bid' => $customerId,
                    ':rid' => $referrerCustomerId,
                    ':c' => $referralCodeUsed,
                    ':p' => $referralPoints,
                    ':s' => 'PENDING',
                    ':a' => $availableAt,
                    ':t' => now(),
                ]);
            }

            if ($paymentAmount > 0) {
                $stmt = db()->prepare('INSERT INTO sale_payments (sale_id, type, amount, method, reference, received_at, created_by_user_id)
                                       VALUES (:sid, :t, :a, :m, :r, :at, :u)');
                $stmt->execute([
                    ':sid' => $saleId,
                    ':t' => 'RECEIVED',
                    ':a' => $paymentAmount,
                    ':m' => $paymentMethod,
                    ':r' => $paymentRef !== '' ? $paymentRef : null,
                    ':at' => now(),
                    ':u' => (int)$user['id'],
                ]);
            }

            if (isset($_FILES['customer_id_photo']) && ($_FILES['customer_id_photo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $path = upload_image($_FILES['customer_id_photo'], 'customer_id');
                $stmt = db()->prepare('INSERT INTO attachments (entity_type, entity_id, kind, path, created_at) VALUES (:t, :id, :k, :p, :c)');
                $stmt->execute([
                    ':t' => 'DEVICE',
                    ':id' => $deviceId,
                    ':k' => 'CUSTOMER_ID_PHOTO',
                    ':p' => $path,
                    ':c' => now(),
                ]);
            }

            if (isset($_FILES['handover_photo']) && ($_FILES['handover_photo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $path = upload_image($_FILES['handover_photo'], 'handover');
                $stmt = db()->prepare('INSERT INTO attachments (entity_type, entity_id, kind, path, created_at) VALUES (:t, :id, :k, :p, :c)');
                $stmt->execute([
                    ':t' => 'DEVICE',
                    ':id' => $deviceId,
                    ':k' => 'HANDOVER_PHOTO',
                    ':p' => $path,
                    ':c' => now(),
                ]);
            }

            audit((int)$user['id'], 'sale_created', 'SALE', $saleId, ['device_id' => $deviceId, 'selling_price' => $selling, 'discount' => $discount, 'points_redeemed' => $pointsRedeemedAmount, 'referral_code' => $referralCodeUsed, 'referral_points' => $referralPoints, 'net_profit' => $net, 'payment_mode' => $paymentMode, 'payment_amount' => $paymentAmount, 'payment_method' => $paymentMethod]);
            db()->commit();

            flash_set('ok', 'Sale saved.');
            redirect('?r=invoice&id=' . $saleId);
        } catch (Throwable $e) {
            db()->rollBack();
            flash_set('error', 'Could not save sale.');
            redirect('?r=sale_new&device_id=' . $deviceId);
        }
    }

    $defaultWarranty = "Used / second-hand device. 7-day testing warranty only. No water damage, physical damage, or software issues covered.";

    $html = '<h1>Sell Device</h1>
        <div class="card">
            <div class="small muted">Device: <strong>' . h(trim((string)($device['brand'] . ' ' . $device['model']))) . '</strong> • IMEI: <span class="tag">' . h((string)$device['imei_primary']) . '</span> • ' . $demandTag . ' • ' . tag_for_age_days($ageDays) . '</div>
            <div style="height:10px"></div>
            <div class="grid3">
                <div><div class="small muted">Purchase</div><div><strong>₹' . h(number_format((float)$device['purchase_price'], 2)) . '</strong></div></div>
                <div><div class="small muted">Refurb</div><div><strong>₹' . h(number_format((float)$device['refurb_cost'], 2)) . '</strong></div></div>
                <div><div class="small muted">True Cost</div><div><strong>₹' . h(number_format($trueCost, 2)) . '</strong></div></div>
            </div>
            <div style="height:14px"></div>
            <form method="post" enctype="multipart/form-data">
                <div class="grid3">
                    <div class="row">
                        <label>Selling Price (₹)</label>
                        <input id="selling_price" name="selling_price" inputmode="decimal" required>
                    </div>
                    <div class="row">
                        <label>Discount (₹)</label>
                        <input id="discount_amount" name="discount_amount" inputmode="decimal" value="0">
                    </div>
                    <div class="row">
                        <label>Customer Phone (optional)</label>
                        <input id="customer_phone" name="customer_phone" inputmode="tel">
                    </div>
                </div>
                <div class="row">
                    <label>Customer Name (optional)</label>
                    <input id="customer_name" name="customer_name">
                </div>
                <div class="grid">
                    <div class="row">
                        <label>Referral Code (optional)</label>
                        <input name="referral_code" placeholder="SM-XXXXXX">
                        <div class="small muted">Customer earns points after 3 days (after payment complete).</div>
                    </div>
                    <div class="row">
                        <label>Redeem Points (₹)</label>
                        <input id="redeem_points" name="redeem_points" inputmode="numeric" value="0">
                        <div class="small muted" id="points_hint"></div>
                    </div>
                </div>
                <div class="grid3">
                    <div class="row">
                        <label>Payment Type</label>
                        <select name="payment_mode" id="payment_mode">
                            <option value="FULL" selected>Full Payment</option>
                            <option value="PART">Part Payment</option>
                            <option value="NONE">No Payment (Due)</option>
                        </select>
                    </div>
                    <div class="row">
                        <label>Paid Amount (₹)</label>
                        <input name="payment_amount" id="payment_amount" inputmode="decimal" placeholder="0">
                    </div>
                    <div class="row">
                        <label>Payment Method</label>
                        <select name="payment_method">
                            <option value="CASH" selected>Cash</option>
                            <option value="UPI">UPI</option>
                            <option value="BANK">Bank</option>
                            <option value="CARD">Card</option>
                            <option value="OTHER">Other</option>
                        </select>
                    </div>
                </div>
                <div class="row">
                    <label>Payment Reference (optional)</label>
                    <input name="payment_reference" placeholder="UPI ref / bank ref">
                </div>
                <div class="grid">
                    <div class="row">
                        <label>Customer ID Photo (optional)</label>
                        <input type="file" name="customer_id_photo" accept="image/*" capture="environment">
                    </div>
                    <div class="row">
                        <label>Handover Photo (optional)</label>
                        <input type="file" name="handover_photo" accept="image/*" capture="environment">
                    </div>
                </div>
                <div class="row">
                    <label>Warranty / Disclaimer Text</label>
                    <textarea name="warranty_text">' . h($defaultWarranty) . '</textarea>
                </div>
                <div class="actions">
                    <button class="btn" type="submit">Save Sale & Generate Invoice</button>
                    <a class="btn secondary" href="?r=device&id=' . (int)$deviceId . '">Cancel</a>
                </div>
            </form>
        </div>';

    $html .= '<script>
        (function () {
            const phone = document.getElementById("customer_phone");
            const name = document.getElementById("customer_name");
            const selling = document.getElementById("selling_price");
            const discount = document.getElementById("discount_amount");
            const redeem = document.getElementById("redeem_points");
            const pointsHint = document.getElementById("points_hint");
            const mode = document.getElementById("payment_mode");
            const amt = document.getElementById("payment_amount");
            const maxRedeemPct = ' . json_encode(settings_get_int('referral_max_redeem_pct', 5)) . ';
            let customerPoints = 0;

            const parseNum = (v) => {
                const n = Number(String(v || "").replace(/[^0-9.\\-]/g, ""));
                return Number.isFinite(n) ? n : 0;
            };
            const getTotalBefore = () => Math.max(0, parseNum(selling.value) - parseNum(discount.value));
            const getRedeem = () => {
                const t = getTotalBefore();
                const maxByPct = Math.floor(t * (Math.max(0, Math.min(100, maxRedeemPct)) / 100));
                const asked = Math.max(0, Math.floor(parseNum(redeem ? redeem.value : 0)));
                return Math.min(asked, customerPoints, maxByPct, Math.floor(t));
            };
            const getPayable = () => Math.max(0, getTotalBefore() - getRedeem());
            const syncPayment = () => {
                const t = getPayable();
                const m = (mode.value || "FULL").toUpperCase();
                if (m === "FULL") {
                    amt.value = t ? String(t) : "";
                    amt.readOnly = true;
                } else if (m === "NONE") {
                    amt.value = "0";
                    amt.readOnly = true;
                } else {
                    if (amt.value === "" || parseNum(amt.value) === 0) {
                        amt.value = "";
                    }
                    amt.readOnly = false;
                }
                if (pointsHint) {
                    const before = getTotalBefore();
                    const r = getRedeem();
                    const maxByPct = Math.floor(before * (Math.max(0, Math.min(100, maxRedeemPct)) / 100));
                    pointsHint.textContent = "Available: " + customerPoints + " • Max this bill (" + maxRedeemPct + "%): " + maxByPct + " • Using: " + r;
                }
            };
            const lookupCustomer = async () => {
                const p = (phone.value || "").trim();
                if (!p) return;
                try {
                    const res = await fetch("?r=customer_lookup&phone=" + encodeURIComponent(p), { credentials: "same-origin" });
                    if (!res.ok) return;
                    const data = await res.json();
                    if (data && data.found && data.name && !name.value) {
                        name.value = data.name;
                    }
                    if (data && data.found) {
                        customerPoints = Number(data.points || 0);
                        if (redeem && (!redeem.value || Number(redeem.value) === 0)) {
                            redeem.value = "0";
                        }
                    } else {
                        customerPoints = 0;
                    }
                    syncPayment();
                } catch (e) {}
            };

            selling.addEventListener("input", syncPayment);
            discount.addEventListener("input", syncPayment);
            if (redeem) redeem.addEventListener("input", syncPayment);
            mode.addEventListener("change", syncPayment);
            syncPayment();

            phone.addEventListener("blur", lookupCustomer);
        })();
    </script>';

    echo page('Sell', $html, $user);
    exit;
}

if ($route === 'invoice_pdf') {
    $saleId = (int)($_GET['id'] ?? 0);
    $stmt = db()->prepare('SELECT sa.*, d.imei_primary, d.brand, d.model, d.variant, d.condition_grade,
                               p.purchase_price,
                               COALESCE((SELECT SUM(amount) FROM cost_items ci WHERE ci.device_id = d.id), 0) AS refurb_cost
                           FROM sales sa
                           JOIN devices d ON d.id = sa.device_id
                           JOIN purchases p ON p.device_id = d.id
                           WHERE sa.id = :id');
    $stmt->execute([':id' => $saleId]);
    $row = $stmt->fetch();
    if (!$row) {
        http_response_code(404);
        echo page('Not Found', '<p>Invoice not found.</p>', $user);
        exit;
    }

    $pointsRedeemed = (float)($row['points_redeemed_amount'] ?? 0);
    $total = (float)$row['selling_price'] - (float)$row['discount_amount'] - $pointsRedeemed;
    $stmt = db()->prepare('SELECT COALESCE(SUM(CASE WHEN type = \'RECEIVED\' THEN amount ELSE -amount END),0) AS paid
                           FROM sale_payments WHERE sale_id = :id');
    $stmt->execute([':id' => $saleId]);
    $paid = (float)($stmt->fetch()['paid'] ?? 0);
    $balance = $total - $paid;
    $meta = [
        'Sale ID' => (string)$row['id'],
        'Date' => (string)$row['sold_at'],
        'IMEI' => (string)$row['imei_primary'],
        'Condition Grade' => (string)$row['condition_grade'],
    ];

    if (!empty($row['customer_phone'])) {
        $meta['Customer Phone'] = (string)$row['customer_phone'];
    }
    if (!empty($row['customer_name'])) {
        $meta['Customer Name'] = (string)$row['customer_name'];
    }

    $lines = [
        'Second-hand / Used Mobile',
        'Device: ' . trim((string)($row['brand'] . ' ' . $row['model'])),
        'Variant: ' . (string)($row['variant'] ?? ''),
        'Selling Price: ₹' . number_format((float)$row['selling_price'], 2),
        'Discount: ₹' . number_format((float)$row['discount_amount'], 2),
        'Points Redeemed: ₹' . number_format($pointsRedeemed, 2),
        'Total: ₹' . number_format($total, 2),
        'Paid: ₹' . number_format($paid, 2),
        'Balance: ₹' . number_format($balance, 2),
    ];

    $disclaimer = (string)($row['warranty_text'] ?? '');
    $filename = 'invoice-' . (int)$row['id'] . '.pdf';
    send_simple_invoice_pdf($filename, $meta, $lines, $disclaimer);
}

if ($route === 'payment_add') {
    $saleId = (int)($_GET['id'] ?? 0);
    $stmt = db()->prepare('SELECT sa.*, d.imei_primary, d.brand, d.model
                           FROM sales sa
                           JOIN devices d ON d.id = sa.device_id
                           WHERE sa.id = :id');
    $stmt->execute([':id' => $saleId]);
    $sale = $stmt->fetch();
    if (!$sale) {
        http_response_code(404);
        echo page('Not Found', '<p>Sale not found.</p>', $user);
        exit;
    }

    $total = (float)$sale['selling_price'] - (float)$sale['discount_amount'] - (float)($sale['points_redeemed_amount'] ?? 0);
    $stmt = db()->prepare('SELECT COALESCE(SUM(CASE WHEN type = \'RECEIVED\' THEN amount ELSE -amount END),0) AS paid
                           FROM sale_payments WHERE sale_id = :id');
    $stmt->execute([':id' => $saleId]);
    $paid = (float)($stmt->fetch()['paid'] ?? 0);
    $balance = $total - $paid;

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $amount = (float)($_POST['amount'] ?? 0);
        $method = strtoupper(trim((string)($_POST['method'] ?? 'CASH')));
        $ref = trim((string)($_POST['reference'] ?? ''));
        if (!in_array($method, ['CASH', 'UPI', 'BANK', 'CARD', 'OTHER'], true)) {
            $method = 'CASH';
        }
        if ($amount <= 0) {
            flash_set('error', 'Amount must be greater than 0.');
            redirect('?r=payment_add&id=' . $saleId);
        }
        if ($amount > $balance) {
            $amount = $balance;
        }
        if ($amount <= 0) {
            flash_set('error', 'No balance due for this sale.');
            redirect('?r=invoice&id=' . $saleId);
        }

        $stmt = db()->prepare('INSERT INTO sale_payments (sale_id, type, amount, method, reference, received_at, created_by_user_id)
                               VALUES (:sid, :t, :a, :m, :r, :at, :u)');
        $stmt->execute([
            ':sid' => $saleId,
            ':t' => 'RECEIVED',
            ':a' => $amount,
            ':m' => $method,
            ':r' => $ref !== '' ? $ref : null,
            ':at' => now(),
            ':u' => (int)$user['id'],
        ]);
        audit((int)$user['id'], 'payment_received', 'SALE', $saleId, ['amount' => $amount, 'method' => $method]);
        flash_set('ok', 'Payment added.');
        redirect('?r=invoice&id=' . $saleId);
    }

    $html = '<h1>Add Payment</h1>
        <div class="card">
            <div class="small muted">Sale: <strong>' . h(trim((string)($sale['brand'] . ' ' . $sale['model']))) . '</strong> • IMEI: <span class="tag">' . h((string)$sale['imei_primary']) . '</span></div>
            <div style="height:10px"></div>
            <div class="grid3">
                <div><div class="small muted">Total</div><div><strong>₹' . h(number_format($total, 2)) . '</strong></div></div>
                <div><div class="small muted">Paid</div><div><strong>₹' . h(number_format($paid, 2)) . '</strong></div></div>
                <div><div class="small muted">Balance</div><div><strong>₹' . h(number_format(max(0, $balance), 2)) . '</strong></div></div>
            </div>
            <div style="height:14px"></div>
            <form method="post">
                <div class="grid3">
                    <div class="row">
                        <label>Amount (₹)</label>
                        <input name="amount" inputmode="decimal" value="' . h(number_format(max(0, $balance), 2, '.', '')) . '" required>
                    </div>
                    <div class="row">
                        <label>Method</label>
                        <select name="method">
                            <option value="CASH" selected>Cash</option>
                            <option value="UPI">UPI</option>
                            <option value="BANK">Bank</option>
                            <option value="CARD">Card</option>
                            <option value="OTHER">Other</option>
                        </select>
                    </div>
                    <div class="row">
                        <label>Reference (optional)</label>
                        <input name="reference" placeholder="UPI ref / bank ref">
                    </div>
                </div>
                <div class="actions">
                    <button class="btn" type="submit">Save Payment</button>
                    <a class="btn secondary" href="?r=invoice&id=' . (int)$saleId . '">Back</a>
                </div>
            </form>
        </div>';
    echo page('Payment', $html, $user);
    exit;
}

if ($route === 'invoice') {
    $saleId = (int)($_GET['id'] ?? 0);
    $stmt = db()->prepare('SELECT sa.*, d.imei_primary, d.brand, d.model, d.variant, d.condition_grade,
                               p.purchase_price,
                               COALESCE((SELECT SUM(amount) FROM cost_items ci WHERE ci.device_id = d.id), 0) AS refurb_cost
                           FROM sales sa
                           JOIN devices d ON d.id = sa.device_id
                           JOIN purchases p ON p.device_id = d.id
                           WHERE sa.id = :id');
    $stmt->execute([':id' => $saleId]);
    $row = $stmt->fetch();
    if (!$row) {
        http_response_code(404);
        echo page('Not Found', '<p>Invoice not found.</p>', $user);
        exit;
    }
    $trueCost = (float)$row['purchase_price'] + (float)$row['refurb_cost'];
    $pointsRedeemed = (float)($row['points_redeemed_amount'] ?? 0);
    $total = (float)$row['selling_price'] - (float)$row['discount_amount'] - $pointsRedeemed;
    $net = $total - $trueCost;
    $stmt = db()->prepare('SELECT COALESCE(SUM(CASE WHEN type = \'RECEIVED\' THEN amount ELSE -amount END),0) AS paid
                           FROM sale_payments WHERE sale_id = :id');
    $stmt->execute([':id' => $saleId]);
    $paid = (float)($stmt->fetch()['paid'] ?? 0);
    $balance = $total - $paid;
    $stmt = db()->prepare('SELECT type, amount, method, reference, received_at FROM sale_payments WHERE sale_id = :id ORDER BY id ASC');
    $stmt->execute([':id' => $saleId]);
    $payments = $stmt->fetchAll();
    $payRows = '';
    foreach ($payments as $p) {
        $sign = ((string)$p['type'] === 'REFUND') ? '-' : '+';
        $payRows .= '<tr><td class="small muted">' . h((string)$p['received_at']) . '</td><td><span class="tag">' . h((string)$p['method']) . '</span></td><td>' . h((string)($p['reference'] ?? '')) . '</td><td><strong>' . h($sign) . '₹' . h(number_format((float)$p['amount'], 2)) . '</strong></td></tr>';
    }
    if ($payRows === '') {
        $payRows = '<tr><td colspan="4" class="muted">No payments recorded.</td></tr>';
    }

    $devicePhoto = '';
    $customerIdPhoto = '';
    $stmt = db()->prepare('SELECT kind, path
                           FROM attachments
                           WHERE entity_type = \'DEVICE\' AND entity_id = :id AND is_archived = 0 AND kind IN (\'DEVICE_PHOTO\', \'CUSTOMER_ID_PHOTO\')
                           ORDER BY id DESC');
    $stmt->execute([':id' => (int)$row['device_id']]);
    foreach ($stmt->fetchAll() as $a) {
        $k = (string)($a['kind'] ?? '');
        $p = (string)($a['path'] ?? '');
        if ($p === '') {
            continue;
        }
        if ($k === 'DEVICE_PHOTO' && $devicePhoto === '') {
            $devicePhoto = $p;
        }
        if ($k === 'CUSTOMER_ID_PHOTO' && $customerIdPhoto === '') {
            $customerIdPhoto = $p;
        }
    }
    $photosHtml = '';
    if ($devicePhoto !== '' || $customerIdPhoto !== '') {
        $left = $devicePhoto !== '' ? '<div><div class="small muted">Device Photo</div><div style="height:8px"></div><img src="' . h($devicePhoto) . '" style="width:100%; border-radius:12px; border: 1px solid rgba(255,255,255,0.10)"></div>' : '';
        $right = $customerIdPhoto !== '' ? '<div><div class="small muted">Customer ID Photo</div><div style="height:8px"></div><img src="' . h($customerIdPhoto) . '" style="width:100%; border-radius:12px; border: 1px solid rgba(255,255,255,0.10)"></div>' : '';
        $photosHtml = '<div style="height:12px"></div>
            <div class="card" style="background: rgba(255,255,255,0.03)">
                <div class="small muted">Photos (Print / Save as PDF includes these)</div>
                <div style="height:10px"></div>
                <div class="grid">' . $left . $right . '</div>
            </div>';
    }

    $isArchived = (int)($row['is_archived'] ?? 0) === 1;
    $archiveBtn = '';
    if (is_owner($user)) {
        if ($isArchived) {
            $archiveBtn = '<form method="post" action="?r=sale_restore" style="margin:0" onsubmit="return confirm(\'Restore this invoice?\')">'
                . '<input type="hidden" name="id" value="' . (int)$row['id'] . '">'
                . '<button class="btn secondary" type="submit">Restore Invoice</button>'
                . '</form>';
        } else {
            $archiveBtn = '<form method="post" action="?r=sale_archive" style="margin:0" onsubmit="return confirm(\'Archive this invoice?\')">'
                . '<input type="hidden" name="id" value="' . (int)$row['id'] . '">'
                . '<button class="btn danger" type="submit">Archive Invoice</button>'
                . '</form>';
        }
    }

    $html = '<h1>Used Mobile Invoice</h1>
        <div class="card">
            <div class="noprint actions" style="margin-bottom:12px">
                <button class="btn" onclick="window.print()">Print / Save PDF (with Photos)</button>
                <a class="btn secondary" href="?r=invoice_pdf&id=' . (int)$row['id'] . '">Download PDF (Simple)</a>
                <button class="btn secondary" type="button" id="share_invoice">Share Invoice Link</button>
                ' . ($balance > 0.001 ? '<a class="btn" href="?r=payment_add&id=' . (int)$row['id'] . '">Add Payment</a>' : '<span class="tag ok">PAID</span>') . '
                ' . ($isArchived ? '<span class="tag bad">ARCHIVED</span>' : '') . '
                ' . $archiveBtn . '
                <a class="btn secondary" href="?r=device&id=' . (int)$row['device_id'] . '">Back to Device</a>
            </div>
            <div class="grid">
                <div>
                    <div class="small muted">Item</div>
                    <div><strong>Second-hand / Used Mobile</strong></div>
                    <div class="small muted" style="margin-top:6px">Device: ' . h(trim((string)($row['brand'] . ' ' . $row['model']))) . '</div>
                    <div class="small muted">Variant: ' . h((string)$row['variant']) . '</div>
                    <div class="small muted">Condition Grade: ' . h((string)$row['condition_grade']) . '</div>
                    <div class="small muted">IMEI: ' . h((string)$row['imei_primary']) . '</div>
                </div>
                <div>
                    <div class="small muted">Invoice</div>
                    <div class="small muted">Sale ID: ' . h((string)$row['id']) . '</div>
                    <div class="small muted">Date: ' . h((string)$row['sold_at']) . '</div>
                    <div style="height:10px"></div>
                    <table>
                        <tbody>
                            <tr><td class="small muted">Selling Price</td><td><strong>₹' . h(number_format((float)$row['selling_price'], 2)) . '</strong></td></tr>
                            <tr><td class="small muted">Discount</td><td><strong>₹' . h(number_format((float)$row['discount_amount'], 2)) . '</strong></td></tr>
                            <tr><td class="small muted">Points Redeemed</td><td><strong>₹' . h(number_format($pointsRedeemed, 2)) . '</strong></td></tr>
                            <tr><td class="small muted">Total</td><td><strong>₹' . h(number_format($total, 2)) . '</strong></td></tr>
                            <tr><td class="small muted">Paid</td><td><strong>₹' . h(number_format($paid, 2)) . '</strong></td></tr>
                            <tr><td class="small muted">Balance</td><td><strong>₹' . h(number_format(max(0, $balance), 2)) . '</strong></td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div style="height:12px"></div>
            <div class="card" style="background: rgba(255,255,255,0.03)">
                <div class="small muted">Payments</div>
                <div style="height:8px"></div>
                <table>
                    <thead><tr><th>When</th><th>Method</th><th>Ref</th><th>Amount</th></tr></thead>
                    <tbody>' . $payRows . '</tbody>
                </table>
            </div>
            ' . $photosHtml . '
            <div style="height:12px"></div>
            <div class="card" style="background: rgba(255,255,255,0.03)">
                <div class="small muted">Warranty / Disclaimer</div>
                <div style="white-space: pre-wrap;">' . h((string)($row['warranty_text'] ?? '')) . '</div>
            </div>
            <div style="height:12px"></div>
            <div class="small muted">Internal (not printed if you remove this section): True Cost ₹' . h(number_format($trueCost, 2)) . ' • Net Profit ₹' . h(number_format($net, 2)) . '</div>
        </div>';

    $html .= '<script>
        (function () {
            const btn = document.getElementById("share_invoice");
            if (!btn) return;
            const shareUrl = window.location.href;
            btn.addEventListener("click", async function () {
                try {
                    if (navigator.share) {
                        await navigator.share({ title: "Invoice", url: shareUrl });
                        return;
                    }
                } catch (e) {}
                try {
                    if (navigator.clipboard && navigator.clipboard.writeText) {
                        await navigator.clipboard.writeText(shareUrl);
                        alert("Invoice link copied.");
                        return;
                    }
                } catch (e) {}
                prompt("Copy invoice link:", shareUrl);
            });
        })();
    </script>';

    echo page('Invoice', $html, $user);
    exit;
}

if ($route === 'audit') {
    $stmt = db()->prepare('SELECT al.*, u.username FROM audit_logs al LEFT JOIN users u ON u.id = al.actor_user_id ORDER BY al.id DESC LIMIT 200');
    $stmt->execute();
    $rows = $stmt->fetchAll();

    $trs = '';
    foreach ($rows as $r) {
        $payload = $r['payload_json'] ? json_encode(json_decode((string)$r['payload_json'], true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
        $trs .= '<tr>'
            . '<td class="small muted">' . h((string)$r['created_at']) . '</td>'
            . '<td>' . h((string)($r['username'] ?? '')) . '</td>'
            . '<td><span class="tag">' . h((string)$r['action']) . '</span></td>'
            . '<td class="small muted">' . h((string)$r['entity_type']) . ' #' . h((string)$r['entity_id']) . '</td>'
            . '<td class="small muted" style="max-width:380px; overflow:hidden; text-overflow: ellipsis;">' . h($payload) . '</td>'
            . '</tr>';
    }
    if ($trs === '') {
        $trs = '<tr><td colspan="5" class="muted">No audit entries yet.</td></tr>';
    }

    $html = '<h1>Transaction Logs (Audit)</h1>
        <div class="card">
            <table>
                <thead><tr><th>When</th><th>User</th><th>Action</th><th>Entity</th><th>Details</th></tr></thead>
                <tbody>' . $trs . '</tbody>
            </table>
        </div>';

    echo page('Audit', $html, $user);
    exit;
}

http_response_code(404);
echo page('Not Found', '<p>Route not found.</p>', $user);
