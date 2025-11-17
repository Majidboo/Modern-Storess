<?php
session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
$user = current_user($pdo);
if (!$user || (int)$user['is_admin'] !== 1) { http_response_code(403); echo 'Access denied'; exit; }
$count = cart_count();
$notifCount = unread_notifications_count($pdo, (int)$user['id']);

$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $action = $_POST['action'] ?? '';
  if ($action === 'update_order') {
    $id = (int)($_POST['id'] ?? 0);
    $name = trim($_POST['customer_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $address = trim($_POST['address'] ?? '');
    if ($id > 0 && $name !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && $address !== '') {
      $stmt = $pdo->prepare('UPDATE orders SET customer_name = ?, email = ?, address = ? WHERE id = ?');
      $stmt->execute([$name, $email, $address, $id]);
      $message = 'Order updated';
    } else { $message = 'Invalid order data'; }
  } elseif ($action === 'delete_order') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id > 0) {
      $stmt = $pdo->prepare('DELETE FROM orders WHERE id = ?');
      $stmt->execute([$id]);
      $message = 'Order deleted';
    }
  } elseif ($action === 'mark_shipped') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id > 0) {
      $stmt = $pdo->prepare('UPDATE orders SET status = ? WHERE id = ?');
      $stmt->execute(['shipped', $id]);
      $message = 'Order marked as shipped';
      $su = $pdo->prepare('SELECT user_id FROM orders WHERE id = ?');
      $su->execute([$id]);
      $uid = (int)$su->fetchColumn();
      if ($uid > 0) {
        $ins = $pdo->prepare('INSERT INTO notifications (user_id, order_id, message, is_read, created_at) VALUES (?, ?, ?, 0, ?)');
        $ins->execute([$uid, $id, 'Your order has been shipped.', date('Y-m-d H:i:s')]);
      }
    }
  } elseif ($action === 'mark_delivered') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id > 0) {
      $stmt = $pdo->prepare('UPDATE orders SET status = ? WHERE id = ?');
      $stmt->execute(['delivered', $id]);
      $message = 'Order marked as delivered';
      $su = $pdo->prepare('SELECT user_id FROM orders WHERE id = ?');
      $su->execute([$id]);
      $uid = (int)$su->fetchColumn();
      if ($uid > 0) {
        $ins = $pdo->prepare('INSERT INTO notifications (user_id, order_id, message, is_read, created_at) VALUES (?, ?, ?, 0, ?)');
        $ins->execute([$uid, $id, 'Your order has been delivered.', date('Y-m-d H:i:s')]);
      }
    }
  } elseif ($action === 'cancel_order') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id > 0) {
      $stStmt = $pdo->prepare('SELECT status FROM orders WHERE id = ?');
      $stStmt->execute([$id]);
      $cur = (string)$stStmt->fetchColumn();
      if ($cur !== '' && $cur !== 'delivered' && $cur !== 'cancelled') {
        $itStmt = $pdo->prepare('SELECT product_id, quantity FROM order_items WHERE order_id = ?');
        $itStmt->execute([$id]);
        foreach ($itStmt->fetchAll(PDO::FETCH_ASSOC) as $it) {
          $up = $pdo->prepare('UPDATE products SET stock = stock + ? WHERE id = ?');
          $up->execute([(int)$it['quantity'], (int)$it['product_id']]);
        }
        $pdo->prepare('UPDATE orders SET status = ? WHERE id = ?')->execute(['cancelled', $id]);
        $message = 'Order cancelled';
        $su = $pdo->prepare('SELECT user_id FROM orders WHERE id = ?');
        $su->execute([$id]);
        $uid = (int)$su->fetchColumn();
        if ($uid > 0) {
          $ins = $pdo->prepare('INSERT INTO notifications (user_id, order_id, message, is_read, created_at) VALUES (?, ?, ?, 0, ?)');
          $ins->execute([$uid, $id, 'Your order has been cancelled.', date('Y-m-d H:i:s')]);
        }
      } else {
        $message = 'Cannot cancel: already delivered or cancelled';
      }
    }
  }
}

$q = isset($_GET['q']) ? trim($_GET['q']) : '';
if ($q !== '') {
  $like = '%' . $q . '%';
  $stmt = $pdo->prepare('SELECT o.id, o.user_id, o.customer_name, o.email, o.address, o.total, o.created_at, o.status, o.estimated_delivery_date, o.payment_method, u.name AS account_name, u.email AS account_email FROM orders o LEFT JOIN users u ON u.id = o.user_id WHERE o.customer_name LIKE ? OR o.email LIKE ? OR o.address LIKE ? OR u.name LIKE ? OR o.status LIKE ? OR CAST(o.id AS CHAR) LIKE ? ORDER BY o.created_at DESC');
  $stmt->execute([$like, $like, $like, $like, $like, $like]);
  $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
} else {
  $ordersStmt = $pdo->query('SELECT o.id, o.user_id, o.customer_name, o.email, o.address, o.total, o.created_at, o.status, o.estimated_delivery_date, o.payment_method, u.name AS account_name, u.email AS account_email FROM orders o LEFT JOIN users u ON u.id = o.user_id ORDER BY o.created_at DESC');
  $orders = $ordersStmt->fetchAll(PDO::FETCH_ASSOC);
}

$items = [];
if (!empty($orders)) {
  $orderIds = array_map(function($o){return (int)$o['id'];}, $orders);
  $ph = implode(',', array_fill(0, count($orderIds), '?'));
  $stmtItems = $pdo->prepare('SELECT oi.order_id, oi.product_id, oi.quantity, oi.price, p.name, p.image FROM order_items oi JOIN products p ON p.id = oi.product_id WHERE oi.order_id IN (' . $ph . ') ORDER BY oi.order_id, oi.id');
  $stmtItems->execute($orderIds);
  $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);
}
$itemsByOrder = [];
foreach ($items as $it) { $itemsByOrder[$it['order_id']][] = $it; }
$incomeAll = (float)($pdo->query('SELECT COALESCE(SUM(total),0) FROM orders')->fetchColumn());
$incomePaid = (float)($pdo->query("SELECT COALESCE(SUM(total),0) FROM orders WHERE status IN ('paid','done')")->fetchColumn());
$incomePending = (float)($pdo->query("SELECT COALESCE(SUM(total),0) FROM orders WHERE status = 'pending'")->fetchColumn());

$monthlyRows = $pdo->query("SELECT DATE_FORMAT(created_at,'%Y-%m') AS ym, COALESCE(SUM(total),0) AS amt FROM orders WHERE status IN ('shipped','delivered') GROUP BY ym ORDER BY ym DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);
$monthlyMap = [];
foreach ($monthlyRows as $r) { $monthlyMap[$r['ym']] = (float)$r['amt']; }
$monthly = [];
for ($i = 11; $i >= 0; $i--) {
  $k = date('Y-m', strtotime('-' . $i . ' months'));
  $monthly[] = ['label' => $k, 'amt' => $monthlyMap[$k] ?? 0.0];
}
$monthlyMax = 0.0; foreach ($monthly as $e) { if ($e['amt'] > $monthlyMax) $monthlyMax = $e['amt']; }

$yearRows = $pdo->query("SELECT YEAR(created_at) AS y, COALESCE(SUM(total),0) AS amt FROM orders WHERE status IN ('shipped','delivered') GROUP BY y ORDER BY y DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
$yearMap = []; foreach ($yearRows as $r) { $yearMap[(int)$r['y']] = (float)$r['amt']; }
$years = [];
for ($i = 4; $i >= 0; $i--) { $y = (int)date('Y') - $i; $years[] = ['label' => $y, 'amt' => $yearMap[$y] ?? 0.0]; }
$yearMax = 0.0; foreach ($years as $e) { if ($e['amt'] > $yearMax) $yearMax = $e['amt']; }
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Admin · Orders</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/styles.css" rel="stylesheet">
</head>
<body>
<nav class="navbar navbar-expand-lg navbar-dark bg-dark">
  <div class="container">
    <a class="navbar-brand" href="index.php">Modern Store</a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#nav" aria-controls="nav" aria-expanded="false" aria-label="Toggle navigation">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="nav">
      <ul class="navbar-nav ms-auto">
        <li class="nav-item"><a class="nav-link" href="index.php">Home</a></li>
        <li class="nav-item"><a class="nav-link" href="cart.php">Cart <span class="badge bg-primary ms-1"><?php echo $count; ?></span></a></li>
        <li class="nav-item"><a class="nav-link active" href="admin.php">Orders</a></li>
        <li class="nav-item"><a class="nav-link" href="admin_products.php">Products</a></li>
        <li class="nav-item"><a class="nav-link" href="admin_users.php">Users</a></li>
        <li class="nav-item"><a class="nav-link" href="notifications.php">Notifications <?php if ($notifCount > 0): ?><span class="badge bg-warning text-dark ms-1"><?php echo $notifCount; ?></span><?php endif; ?></a></li>
        <li class="nav-item"><a class="nav-link" href="logout.php">Logout</a></li>
      </ul>
    </div>
  </div>
  </nav>

<div class="container my-5">
  <div class="d-flex align-items-center justify-content-between mb-3">
    <h2 class="mb-0">Orders</h2>
    <form method="get" class="d-flex gap-2" action="admin.php">
      <input class="form-control" name="q" value="<?php echo htmlspecialchars($q); ?>" placeholder="Search by client, email, address, status or ID">
      <button class="btn btn-outline-secondary" type="submit">Search</button>
      <?php if ($q !== ''): ?>
        <a href="admin.php" class="btn btn-outline-dark" role="button">Clear</a>
      <?php endif; ?>
    </form>
  </div>
  <div class="row g-3 mb-3">
    <div class="col-md-4">
      <div class="card h-100">
        <div class="card-body">
          <div class="fw-semibold">Total Income</div>
          <div class="h4 mb-0">$<?php echo number_format($incomeAll, 2); ?></div>
        </div>
      </div>
    </div>
    <div class="col-md-4">
      <div class="card h-100">
        <div class="card-body">
          <div class="fw-semibold">Paid/Done Income</div>
          <div class="h4 mb-0">$<?php echo number_format($incomePaid, 2); ?></div>
        </div>
      </div>
    </div>
    <div class="col-md-4">
      <div class="card h-100">
        <div class="card-body">
          <div class="fw-semibold">Pending Value</div>
          <div class="h4 mb-0">$<?php echo number_format($incomePending, 2); ?></div>
        </div>
      </div>
    </div>
  </div>
  <div class="row g-3 mb-4">
    <div class="col-lg-6">
      <div class="card h-100">
        <div class="card-body">
          <div class="fw-semibold mb-2">Monthly Income (last 12 months)</div>
          <div class="d-flex flex-column gap-2">
            <?php foreach ($monthly as $e): ?>
              <?php $label = date('M Y', strtotime($e['label'].'-01')); $amt = (float)$e['amt']; $w = ($monthlyMax > 0) ? round(($amt / $monthlyMax) * 100) : 0; ?>
              <div>
                <div class="d-flex justify-content-between align-items-center">
                  <span class="text-muted small"><?php echo htmlspecialchars($label); ?></span>
                  <span class="small">$<?php echo number_format($amt, 2); ?></span>
                </div>
                <div class="progress" style="height:6px;">
                  <div class="progress-bar" role="progressbar" style="width: <?php echo $w; ?>%"></div>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
    </div>
    <div class="col-lg-6">
      <div class="card h-100">
        <div class="card-body">
          <div class="fw-semibold mb-2">Yearly Income (last 5 years)</div>
          <div class="d-flex flex-column gap-2">
            <?php foreach ($years as $e): ?>
              <?php $label = (string)$e['label']; $amt = (float)$e['amt']; $w = ($yearMax > 0) ? round(($amt / $yearMax) * 100) : 0; ?>
              <div>
                <div class="d-flex justify-content-between align-items-center">
                  <span class="text-muted small"><?php echo htmlspecialchars($label); ?></span>
                  <span class="small">$<?php echo number_format($amt, 2); ?></span>
                </div>
                <div class="progress" style="height:6px;">
                  <div class="progress-bar" role="progressbar" style="width: <?php echo $w; ?>%"></div>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
    </div>
  </div>
  <?php if ($message): ?>
    <div class="alert alert-info"><?php echo htmlspecialchars($message); ?></div>
  <?php endif; ?>
  <?php if (empty($orders)): ?>
    <div class="alert alert-info">No orders yet.</div>
  <?php else: ?>
    <div class="table-responsive">
      <table class="table align-middle">
        <thead>
          <tr>
            <th>ID</th>
            <th>Client</th>
            <th>Email</th>
            <th>Address</th>
            <th>Status</th>
            <th class="text-end">Total</th>
            <th>Created</th>
            <th>ETA</th>
            <th>Account</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($orders as $o): ?>
            <tr>
              <td>#<?php echo (int)$o['id']; ?></td>
              <td><?php echo htmlspecialchars($o['customer_name']); ?></td>
              <td><?php echo htmlspecialchars($o['email']); ?></td>
              <td><?php echo nl2br(htmlspecialchars($o['address'])); ?></td>
              <td>
                <?php $st = isset($o['status']) ? $o['status'] : 'pending'; ?>
                <?php $cls = ($st === 'delivered') ? 'bg-success' : (($st === 'shipped') ? 'bg-primary' : 'bg-secondary'); ?>
                <span class="badge <?php echo $cls; ?>"><?php echo htmlspecialchars($st); ?></span>
              </td>
              <td class="text-end">$<?php echo number_format($o['total'], 2); ?></td>
              <td><?php echo htmlspecialchars($o['created_at']); ?></td>
              <td><?php echo $o['estimated_delivery_date'] ? htmlspecialchars($o['estimated_delivery_date']) : '—'; ?></td>
              <td><?php echo $o['account_name'] ? htmlspecialchars($o['account_name']) : '—'; ?></td>
              <td class="text-end">
                <button class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#order-<?php echo (int)$o['id']; ?>">Details</button>
                <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#edit-<?php echo (int)$o['id']; ?>">Edit</button>
                <?php $pm = $o['payment_method'] ?? 'unspecified'; ?>
                <?php if (($o['status'] ?? 'pending') === 'pending'): ?>
                  <form method="post" class="d-inline">
                    <input type="hidden" name="action" value="mark_shipped">
                    <input type="hidden" name="id" value="<?php echo (int)$o['id']; ?>">
                    <button class="btn btn-sm btn-outline-primary">Mark Shipped</button>
                  </form>
                <?php elseif (($o['status'] ?? 'pending') === 'shipped'): ?>
                  <form method="post" class="d-inline">
                    <input type="hidden" name="action" value="mark_delivered">
                    <input type="hidden" name="id" value="<?php echo (int)$o['id']; ?>">
                    <button class="btn btn-sm btn-outline-success">Mark Delivered</button>
                  </form>
                <?php else: ?>
                  <button class="btn btn-sm btn-success" disabled>Delivered</button>
                <?php endif; ?>
                <form method="post" class="d-inline">
                  <input type="hidden" name="action" value="delete_order">
                  <input type="hidden" name="id" value="<?php echo (int)$o['id']; ?>">
                  <button class="btn btn-sm btn-outline-danger">Delete</button>
                </form>
              </td>
          </tr>
            <tr class="collapse" id="edit-<?php echo (int)$o['id']; ?>">
              <td colspan="10">
                <div class="card">
                  <div class="card-body">
                    <form method="post">
                      <input type="hidden" name="action" value="update_order">
                      <input type="hidden" name="id" value="<?php echo (int)$o['id']; ?>">
                      <div class="row g-3">
                        <div class="col-md-4"><input class="form-control" name="customer_name" value="<?php echo htmlspecialchars($o['customer_name']); ?>" required></div>
                        <div class="col-md-4"><input class="form-control" name="email" type="email" value="<?php echo htmlspecialchars($o['email']); ?>" required></div>
                        <div class="col-md-4"><textarea class="form-control" name="address" rows="2" required><?php echo htmlspecialchars($o['address']); ?></textarea></div>
                      </div>
                      <div class="text-end mt-3"><button class="btn btn-success">Save</button></div>
                    </form>
                  </div>
                </div>
              </td>
            </tr>
            <tr class="collapse" id="order-<?php echo (int)$o['id']; ?>">
              <td colspan="10">
                <?php $list = $itemsByOrder[$o['id']] ?? []; ?>
                <?php if (empty($list)): ?>
                  <div class="text-muted">No items.</div>
                <?php else: ?>
                  <div class="row g-3">
                    <?php foreach ($list as $it): ?>
                      <div class="col-md-6 col-lg-4">
                        <div class="card h-100">
                          <img src="<?php echo htmlspecialchars($it['image']); ?>" class="card-img-top" alt="">
                          <div class="card-body">
                            <div class="fw-semibold mb-1"><?php echo htmlspecialchars($it['name']); ?></div>
                            <div class="text-muted small">Qty: <?php echo (int)$it['quantity']; ?></div>
                            <div class="text-muted small">Price: $<?php echo number_format($it['price'], 2); ?></div>
                            <div class="mt-2">Subtotal: $<?php echo number_format($it['price'] * $it['quantity'], 2); ?></div>
                          </div>
                        </div>
                      </div>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<footer class="py-4 bg-dark text-white-50">
  <div class="container text-center">
    <small>© <?php echo date('Y'); ?> Modern Store</small>
  </div>
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>