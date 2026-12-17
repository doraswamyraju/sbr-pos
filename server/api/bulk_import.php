<?php
require_once __DIR__ . '/../cors.php';
include '../db_connect.php';

$data = json_decode(file_get_contents("php://input"), true);
if ($data === null) {
    http_response_code(400);
    echo json_encode(["error" => "Invalid JSON data received."]);
    exit;
}

// Restrict bulk import if called by a non-admin user (e.g. store_incharge)
$userId = isset($data['user_id']) && is_numeric($data['user_id']) ? intval($data['user_id']) : 0;
if ($userId > 0 && isset($conn)) {
    $uStmt = $conn->prepare("SELECT role FROM users WHERE id = ? LIMIT 1");
    if ($uStmt) {
        $uStmt->bind_param("i", $userId);
        if ($uStmt->execute()) {
            $uRes = $uStmt->get_result();
            if ($uRes && ($uRow = $uRes->fetch_assoc())) {
                $role = strtolower((string)($uRow['role'] ?? ''));
                if (strpos($role, 'admin') === false && strpos($role, 'super') === false) {
                    $uStmt->close();
                    http_response_code(403);
                    echo json_encode(["error" => "Bulk import is restricted to Admin users."]);
                    exit;
                }
            }
        }
        $uStmt->close();
    }
}

$products = $data['products'] ?? $data['rows'] ?? $data;
if (!is_array($products)) {
    http_response_code(400);
    echo json_encode(["error" => "No product rows found."]);
    exit;
}

$success_count = 0;
$error_count = 0;
$update_count = 0;

foreach ($products as $product) {
    $name = trim($product['name'] ?? $product['product_name'] ?? $product['Item Name'] ?? '');
    $sku = trim($product['sku'] ?? $product['item_id'] ?? '');

    if (empty($name) && !empty($sku)) {
        $name = $sku;
    }

    if (empty($name)) {
        continue;
    }

    $description = trim($product['description'] ?? '');
    $price = floatval($product['price'] ?? $product['selling_price'] ?? 0);
    $stock_level = intval($product['stock_level'] ?? $product['stock'] ?? $product['current_stock'] ?? $product['opening_stock'] ?? 0);

    if ($sku === '-' || $sku === '') {
        $sku = null;
    }

    $category = trim($product['category'] ?? 'General');
    if (empty($category)) {
        $category = 'General';
    }

    $supplier_id = isset($product['supplier_id']) && is_numeric($product['supplier_id']) ? intval($product['supplier_id']) : null;

    // Check if product exists by SKU or Name
    $existing_id = null;
    if ($sku !== null) {
        $check_stmt = $conn->prepare("SELECT id FROM products WHERE sku = ? LIMIT 1");
        $check_stmt->bind_param("s", $sku);
        $check_stmt->execute();
        $check_res = $check_stmt->get_result();
        if ($row = $check_res->fetch_assoc()) {
            $existing_id = $row['id'];
        }
        $check_stmt->close();
    }

    if (!$existing_id) {
        $check_stmt = $conn->prepare("SELECT id FROM products WHERE name = ? LIMIT 1");
        $check_stmt->bind_param("s", $name);
        $check_stmt->execute();
        $check_res = $check_stmt->get_result();
        if ($row = $check_res->fetch_assoc()) {
            $existing_id = $row['id'];
        }
        $check_stmt->close();
    }

    if ($existing_id) {
        // Update existing product
        $upd_stmt = $conn->prepare("UPDATE products SET name=?, description=?, price=?, stock_level=?, sku=?, category=?, supplier_id=? WHERE id=?");
        $upd_stmt->bind_param("ssdissii", $name, $description, $price, $stock_level, $sku, $category, $supplier_id, $existing_id);
        if ($upd_stmt->execute()) {
            $update_count++;
        } else {
            $error_count++;
        }
        $upd_stmt->close();
    } else {
        // Insert new product
        $ins_stmt = $conn->prepare("INSERT INTO products (name, description, price, stock_level, sku, category, supplier_id) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $ins_stmt->bind_param("ssdissi", $name, $description, $price, $stock_level, $sku, $category, $supplier_id);
        if ($ins_stmt->execute()) {
            $success_count++;
        } else {
            $error_count++;
        }
        $ins_stmt->close();
    }
}

if ($error_count === 0 || $success_count > 0 || $update_count > 0) {
    echo json_encode([
        "message" => "Successfully processed products: $success_count new added, $update_count updated.",
        "new_products" => $success_count,
        "updated_products" => $update_count,
        "errors" => $error_count
    ]);
} else {
    http_response_code(500);
    echo json_encode(["error" => "Failed to import products. Errors encountered: $error_count"]);
}

$conn->close();
?>
