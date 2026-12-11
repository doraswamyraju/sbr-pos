<?php
require_once __DIR__ . '/../cors.php';
// server/api/edit_sale.php

// Updated credentials for cPanel
$dbHost = '127.0.0.1';
$dbName = 'rajugda1_sbrpos_db';
$dbUser = 'rajugda1_sbr';
$dbPass = 'BOHPM6139n@';

$allowed_origin = 'https://pos.sribalajirenewables.com';
header("Content-Type: application/json; charset=utf-8");
function respond($code, $payload) {
    http_response_code($code);
    echo json_encode($payload);
    exit;
}

try {
    $pdo = new PDO("mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4", $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (Exception $ex) {
    respond(500, ['success' => false, 'message' => 'DB connect failed: ' . $ex->getMessage()]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'PUT') {
    respond(405, ['success' => false, 'message' => 'Method not allowed']);
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);

if (!isset($data['sale_id']) || !isset($data['cart_items']) || !is_array($data['cart_items'])) {
    respond(400, ['success' => false, 'message' => 'Missing required fields: sale_id, cart_items']);
}

$saleId = intval($data['sale_id']);

try {
    $pdo->beginTransaction();

    // 1. Fetch current sale and items to compare
    $stmt = $pdo->prepare("SELECT * FROM `sales` WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $saleId]);
    $existingSale = $stmt->fetch();
    if (!$existingSale) {
        $pdo->rollBack();
        respond(404, ['success' => false, 'message' => 'Sale not found']);
    }

    // 2. Restore stock from existing sale items before replacing them
    $oldItemsStmt = $pdo->prepare("SELECT product_id, quantity FROM `sale_items` WHERE sale_id = ?");
    $oldItemsStmt->execute([$saleId]);
    $oldItems = $oldItemsStmt->fetchAll();
    $restoreStmt = $pdo->prepare("UPDATE `products` SET stock_level = COALESCE(stock_level, 0) + ? WHERE id = ?");
    foreach ($oldItems as $oldItem) {
        $oldPid = intval($oldItem['product_id'] ?? 0);
        $oldQty = intval($oldItem['quantity'] ?? 0);
        if ($oldPid > 0 && $oldQty > 0) {
            $restoreStmt->execute([$oldQty, $oldPid]);
        }
    }

    // 3. Update the main sales record
    $totalAmount = array_reduce($data['cart_items'], function($sum, $item) {
        return $sum + (floatval($item['price'] ?? 0) * intval($item['quantity'] ?? 0));
    }, 0);
    $discount = floatval($data['discount'] ?? $existingSale['discount'] ?? 0);
    $payableAmount = max(0, $totalAmount - $discount);

    $updateSql = "UPDATE `sales` SET total_amount = ?, discount = ?, payable_amount = ?, updated_at = NOW() WHERE id = ?";
    $stmt = $pdo->prepare($updateSql);
    $stmt->execute([$totalAmount, $discount, $payableAmount, $saleId]);

    // 4. Delete existing sale items
    $stmt = $pdo->prepare("DELETE FROM `sale_items` WHERE sale_id = ?");
    $stmt->execute([$saleId]);

    // 5. Insert new (updated) sale items and deduct updated product stock
    $colsStmt = $pdo->query("SHOW COLUMNS FROM `sale_items`");
    $saleItemCols = $colsStmt ? $colsStmt->fetchAll(PDO::FETCH_COLUMN) : [];
    $hasUnitPrice = in_array('unit_price', $saleItemCols);
    $hasPrice = in_array('price', $saleItemCols);
    $hasProductName = in_array('product_name', $saleItemCols);

    $insCols = ['sale_id', 'product_id', 'quantity'];
    if ($hasProductName) $insCols[] = 'product_name';
    if ($hasUnitPrice) $insCols[] = 'unit_price';
    if ($hasPrice) $insCols[] = 'price';
    $placeholders = implode(', ', array_fill(0, count($insCols), '?'));
    $stmt = $pdo->prepare("INSERT INTO `sale_items` (" . implode(', ', $insCols) . ") VALUES ($placeholders)");

    $chkStockStmt = $pdo->prepare("SELECT id, name, stock_level FROM `products` WHERE id = ? FOR UPDATE");
    $deductStmt = $pdo->prepare("UPDATE `products` SET stock_level = stock_level - ? WHERE id = ?");

    foreach ($data['cart_items'] as $item) {
        $product_id = intval($item['id'] ?? $item['product_id'] ?? 0);
        $product_name = $item['name'] ?? $item['product_name'] ?? 'Unknown Product';
        $quantity = intval($item['quantity'] ?? 1);
        $price = floatval($item['price'] ?? $item['unit_price'] ?? 0);

        if ($product_id > 0 && $quantity > 0) {
            $chkStockStmt->execute([$product_id]);
            $prodRow = $chkStockStmt->fetch();
            if ($prodRow) {
                $avail = intval($prodRow['stock_level'] ?? 0);
                if ($avail < $quantity) {
                    throw new Exception("Insufficient stock for '" . ($prodRow['name'] ?? $product_name) . "'. Available: {$avail}, Requested: {$quantity}", 400);
                }
                $deductStmt->execute([$quantity, $product_id]);
            }
        }

        $vals = [$saleId, $product_id > 0 ? $product_id : null, $quantity];
        if ($hasProductName) $vals[] = $product_name;
        if ($hasUnitPrice) $vals[] = $price;
        if ($hasPrice) $vals[] = $price;
        $stmt->execute($vals);
    }

    $pdo->commit();
    respond(200, ['success' => true, 'message' => 'Sale updated successfully.']);

} catch (Exception $e) {
    $pdo->rollBack();
    error_log("Edit sale error: " . $e->getMessage());
    $code = ($e->getCode() === 400) ? 400 : 500;
    respond($code, ['success' => false, 'message' => 'Failed to update sale: ' . $e->getMessage()]);
}
?>
