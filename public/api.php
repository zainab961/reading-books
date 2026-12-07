<?php
declare(strict_types=1);

require dirname(__DIR__) . '/notify.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
    'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'use_strict_mode' => true,
]);

$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$action = $_GET['action'] ?? 'catalog';
$taxRate = min(10000, max(0, (int) (getenv('TAX_BPS') !== false ? getenv('TAX_BPS') : 700)));

function reply(array $data, int $status = 200): never {
    http_response_code($status);
    echo json_encode($data, JSON_THROW_ON_ERROR);
    exit;
}

function field(array $data, string $key, int $max): string {
    $value = is_string($data[$key] ?? null) ? trim($data[$key]) : '';
    if ($value === '' || strlen($value) > $max) {
        throw new DomainException("Enter a valid $key.");
    }
    return $value;
}

function integer(mixed $value, int $min, int $max): int {
    $result = filter_var($value, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => $min, 'max_range' => $max],
    ]);
    if ($result === false) {
        throw new DomainException('A numeric value is out of range.');
    }
    return $result;
}

try {
    // Render supplies these values. Local Docker uses the defaults.
    $dbHost = getenv('DB_HOST') ?: 'db';
    $dbName = getenv('DB_NAME') ?: 'market';
    $dbUser = getenv('DB_USER') ?: 'market';

    $db = new PDO(
        "pgsql:host={$dbHost};port=5432;dbname={$dbName}",
        $dbUser,
        getenv('DB_PASSWORD') ?: '',
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );

    $admin = !empty($_SESSION['admin']);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if ($action === 'catalog') {
            $products = $db->query(
                'SELECT id, name, category, description, image, price, stock
                 FROM products WHERE active ORDER BY id'
            )->fetchAll();

            reply([
                'products' => $products,
                'csrf' => $_SESSION['csrf'],
                'admin' => $admin,
                'taxBps' => $taxRate,
            ]);
        }

        if ($action === 'orders' && $admin) {
            reply([
                'orders' => $db->query(
                    'SELECT * FROM orders ORDER BY created_at DESC LIMIT 100'
                )->fetchAll(),
            ]);
        }

        reply(['error' => 'Page unavailable.'], 404);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        reply(['error' => 'Method unavailable.'], 405);
    }

    if (!hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        reply(['error' => 'Refresh the page and try again.'], 403);
    }

    $data = json_decode(file_get_contents('php://input', false, null, 0, 65536), true);
    if (!is_array($data)) {
        throw new DomainException('Invalid request.');
    }

    if ($action === 'login') {
        $password = getenv('ADMIN_PASSWORD');
        if (!$password || !hash_equals($password, field($data, 'password', 256))) {
            usleep(350000);
            reply(['error' => 'Incorrect admin password.'], 401);
        }

        session_regenerate_id(true);
        $_SESSION['admin'] = true;
        reply(['ok' => true]);
    }

    if ($action === 'logout') {
        unset($_SESSION['admin']);
        session_regenerate_id(true);
        reply(['ok' => true]);
    }

    if ($action === 'checkout') {
        $name = field($data, 'name', 120);
        $email = field($data, 'email', 254);
        $address = field($data, 'address', 600);

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('Enter a valid email address.');
        }

        $key = field($data, 'key', 64);
        if (!preg_match('/^[a-f0-9-]{36}$/D', $key)) {
            throw new DomainException('Invalid checkout reference.');
        }

        $id = substr(hash_hmac('sha256', $key, $_SESSION['csrf']), 0, 24);
        $cart = $data['cart'] ?? null;
        if (!is_array($cart) || !$cart || count($cart) > 100) {
            throw new DomainException('Check the items in your cart.');
        }

        session_write_close();
        $db->beginTransaction();
        $db->prepare('SELECT pg_advisory_xact_lock(hashtext(?))')->execute([$id]);

        $existing = $db->prepare('SELECT subtotal, tax FROM orders WHERE id = ?');
        $existing->execute([$id]);
        $previous = $existing->fetch();

        if ($previous) {
            $db->commit();
            notifyOwner($db, $id);
            reply(['id' => $id, 'total' => $previous['subtotal'] + $previous['tax']]);
        }

        ksort($cart, SORT_NUMERIC);
        $subtotal = 0;
        $items = [];

        $select = $db->prepare(
            'SELECT name, price, stock FROM products WHERE id = ? AND active FOR UPDATE'
        );
        $reduce = $db->prepare('UPDATE products SET stock = stock - ? WHERE id = ?');

        foreach ($cart as $productId => $quantity) {
            $productId = integer($productId, 1, 2147483647);
            $quantity = integer($quantity, 1, 999);

            $select->execute([$productId]);
            $product = $select->fetch();

            if (!$product || $quantity > $product['stock']) {
                throw new DomainException(
                    ($product['name'] ?? 'An item') .
                    ' is no longer available in that quantity. Update your cart and try again.'
                );
            }

            $subtotal += $product['price'] * $quantity;
            $items[] = [
                'name' => $product['name'],
                'price' => (int) $product['price'],
                'quantity' => $quantity,
            ];
            $reduce->execute([$quantity, $productId]);
        }

        $tax = intdiv($subtotal * $taxRate + 5000, 10000);
        if (integer($data['expectedTotal'] ?? null, 1, PHP_INT_MAX) !== $subtotal + $tax) {
            throw new DomainException('Your total changed. Review the updated cart before ordering.');
        }

        $db->prepare(
            'INSERT INTO orders (id, name, email, address, subtotal, tax, items)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $id,
            $name,
            $email,
            $address,
            $subtotal,
            $tax,
            json_encode($items, JSON_THROW_ON_ERROR),
        ]);

        $db->commit();
        notifyOwner($db, $id);
        reply(['id' => $id, 'total' => $subtotal + $tax], 201);
    }

    if (!$admin) {
        reply(['error' => 'Admin sign-in required.'], 403);
    }

    if ($action === 'add' || $action === 'update') {
        $name = field($data, 'name', 120);
        $category = field($data, 'category', 60);
        $description = field($data, 'description', 800);
        $image = field($data, 'image', 1000);

        if (
            !preg_match('~^images/[a-z0-9-]+\.(?:webp|jpe?g)$~D', $image) &&
            !(filter_var($image, FILTER_VALIDATE_URL) && parse_url($image, PHP_URL_SCHEME) === 'https')
        ) {
            throw new DomainException('Use an HTTPS image URL or an included JPG or WebP image path.');
        }

        $price = integer($data['price'] ?? null, 1, 10000000);
        $stock = integer($data['stock'] ?? null, 0, 999999);
        $values = [$name, $category, $description, $image, $price, $stock];

        if ($action === 'update') {
            $values[] = integer($data['id'] ?? null, 1, 2147483647);
            $values[] = integer($data['originalStock'] ?? null, 0, 999999);

            $update = $db->prepare(
                'UPDATE products SET name=?, category=?, description=?, image=?, price=?, stock=?
                 WHERE id=? AND active AND stock=?'
            );
            $update->execute($values);

            if (!$update->rowCount()) {
                throw new DomainException('Inventory changed. Reopen the product editor and try again.');
            }
        } else {
            $db->prepare(
                'INSERT INTO products (name, category, description, image, price, stock)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute($values);
        }

        reply(['ok' => true]);
    }

    if ($action === 'remove') {
        $id = integer($data['id'] ?? null, 1, 2147483647);
        $db->prepare('UPDATE products SET active=false WHERE id=?')->execute([$id]);
        reply(['ok' => true]);
    }

    if ($action === 'retry') {
        $id = field($data, 'id', 24);
        if (!notifyOwner($db, $id)) {
            reply(['error' => 'Email still pending. Check the SendGrid settings.'], 502);
        }
        reply(['ok' => true]);
    }

    reply(['error' => 'Unknown action.'], 404);
} catch (DomainException $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    reply(['error' => $error->getMessage()], 422);
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log($error::class . ' during ' . (is_string($action) ? $action : 'request'));
    reply(['error' => 'The store is temporarily unavailable. Please try again.'], 503);
}