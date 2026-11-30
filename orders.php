<?php
require_once __DIR__ . '/includes/functions.php';

$db = getDB();

if (is_customer_logged_in()) {
    $customer_id = $_SESSION['customer_id'];
    $cust = get_current_customer();
    $cCode = $cust['customer_code'] ?? '';
    $stmt = $db->prepare("SELECT * FROM orders WHERE user_id = ? OR (customer_code = ? AND customer_code IS NOT NULL) ORDER BY id DESC");
    $stmt->execute([$customer_id, $cCode]);
    $orders = $stmt->fetchAll();
} else {
    // Guest track order by order number, Customer ID, phone or email
    $order_num = isset($_GET['order_number']) ? sanitize($_GET['order_number']) : '';
    $orders = [];
    if ($order_num) {
        $stmt = $db->prepare("SELECT * FROM orders WHERE order_number = ? OR customer_code = ? OR customer_email = ? OR customer_phone = ? ORDER BY id DESC");
        $stmt->execute([$order_num, $order_num, $order_num, $order_num]);
        $orders = $stmt->fetchAll();
    }
}

require_once __DIR__ . '/includes/header.php';
?>

<style>
.orders-page {
  padding-bottom: 3rem !important;
}

.orders-page .orders-card {
  border-color: #E2E8F0 !important;
  box-shadow: 0 6px 20px rgba(23, 36, 58, 0.06);
}

.orders-page .orders-table {
  width: 100%;
  min-width: 980px;
  table-layout: fixed;
  margin-bottom: 0;
}

.orders-page .orders-table th {
  padding: 0.9rem 0.75rem;
  color: #17243A;
  font-size: 0.84rem;
  font-weight: 700;
  white-space: nowrap;
  vertical-align: middle;
}

.orders-page .orders-table td {
  padding: 0.85rem 0.75rem;
  vertical-align: middle;
}

.orders-page .orders-table th:nth-child(5),
.orders-page .orders-table td:nth-child(5),
.orders-page .orders-table th:nth-child(6),
.orders-page .orders-table td:nth-child(6),
.orders-page .orders-table th:nth-child(7) {
  text-align: center;
}

.orders-page .orders-table td:nth-child(1),
.orders-page .orders-table td:nth-child(2),
.orders-page .orders-table td:nth-child(4),
.orders-page .orders-table td:nth-child(5) {
  white-space: nowrap;
}

.orders-page .orders-actions {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 0.5rem;
  flex-wrap: wrap;
}

.orders-page .orders-actions .btn {
  white-space: nowrap;
}

.orders-page .orders-actions .orders-track-button {
  width: 2.15rem;
  height: 2.15rem;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  padding: 0;
  flex: 0 0 auto;
}

@media (min-width: 1200px) {
  .orders-page .orders-table {
    min-width: 0;
  }
}
</style>

<div class="container section-padding py-4 orders-page">
  <?php 
  $breadcrumb_crumbs = is_admin_logged_in() 
      ? ['Admin Dashboard' => 'admin/index.php', 'Orders' => ''] 
      : (is_customer_logged_in() ? ['My Account' => 'account.php', 'Orders' => ''] : ['Orders' => '']);
  echo render_page_navigation('Track & View Orders', $breadcrumb_crumbs); 
  ?>

  <?php if (!is_customer_logged_in() && empty($orders)): ?>
    <div class="mx-auto bg-white p-3.5 p-md-4 rounded-3 border mb-4 shadow-sm" style="max-width: 520px; width: 100%;">
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <h5 class="fw-bold text-navy mb-0">Track Your Order</h5>
        <a href="track_order.php" class="small text-gold fw-bold text-decoration-none">
          <i class="bi bi-qr-code-scan me-1"></i> QR Scanner & Tracker
        </a>
      </div>
      <form action="track_order.php" method="GET">
        <div class="mb-3">
          <label class="form-label small fw-semibold">Enter Order #, Customer ID (e.g. AMB-SS-001), or Parcel #</label>
          <input type="text" name="ord" class="form-control" placeholder="e.g. ORD-20261005-0001 or AMB-SS-001" required>
        </div>
        <button type="submit" class="btn btn-gold w-100 justify-content-center">Track Order & Dispatch Status</button>
      </form>
    </div>
  <?php endif; ?>

  <?php if (empty($orders)): ?>
    <?php if (is_customer_logged_in()): ?>
      <div class="text-center py-5 bg-white rounded-3 border">
        <i class="bi bi-box-seam fs-1 text-muted mb-3 d-block"></i>
        <h4>No Orders Found</h4>
        <p class="text-secondary">You haven't placed any orders yet.</p>
        <a href="products.php" class="btn btn-gold mt-2">Explore Notebooks</a>
      </div>
    <?php elseif (is_admin_logged_in()): ?>
      <div class="text-center py-5 bg-white rounded-3 border">
        <i class="bi bi-box-seam fs-1 text-muted mb-3 d-block"></i>
        <h4>Admin Order Management</h4>
        <p class="text-secondary">Use the search box above to track any customer order, or view full orders in the Admin Panel.</p>
        <a href="admin/orders.php" class="btn btn-gold mt-2"><i class="bi bi-box-seam me-1"></i> Open Admin Orders & Packing</a>
      </div>
    <?php endif; ?>
  <?php else: ?>
    <div class="bg-white p-3 p-md-4 rounded-3 border orders-card">
      <div class="table-responsive">
        <table class="table align-middle orders-table">
          <colgroup>
            <col style="width: 18%;">
            <col style="width: 15%;">
            <col style="width: 11%;">
            <col style="width: 14%;">
            <col style="width: 11%;">
            <col style="width: 12%;">
            <col style="width: 19%;">
          </colgroup>
          <thead>
            <tr class="table-light">
              <th scope="col">Order Number</th>
              <th scope="col">Date</th>
              <th scope="col">Customer</th>
              <th scope="col">Payment</th>
              <th scope="col">Amount</th>
              <th scope="col">Order Status</th>
              <th scope="col">Action</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($orders as $ord): ?>
              <tr>
                <td class="fw-bold text-navy"><?php echo htmlspecialchars($ord['order_number']); ?></td>
                <td class="small text-muted"><?php echo format_datetime($ord['created_at']); ?></td>
                <td><?php echo htmlspecialchars($ord['customer_name']); ?></td>
                <td><small class="badge bg-light text-dark border"><?php echo htmlspecialchars($ord['payment_method']); ?></small></td>
                <td class="fw-bold text-navy"><?php echo format_price($ord['grand_total']); ?></td>
                <td>
                  <?php echo render_order_status_badge($ord['order_status']); ?>
                </td>
                <td>
                  <div class="orders-actions">
                    <a href="order-details.php?id=<?php echo $ord['id']; ?>" class="btn btn-outline-gold btn-sm">View Details</a>
                    <?php 
                    $ord_q = get_order_quotation($ord['id']);
                    if ($ord_q && $ord_q['status'] !== 'Draft' && is_customer_logged_in()): 
                    ?>
                      <a href="quotations.php?view=<?php echo $ord_q['id']; ?>" class="btn btn-sm <?php echo ($ord_q['status'] === 'Sent') ? 'btn-gold fw-bold' : 'btn-outline-navy'; ?>" title="View Wholesale Quotation">
                        <i class="bi bi-file-earmark-text me-1"></i> Quotation
                      </a>
                    <?php endif; ?>
                    <a href="track_order.php?ord=<?php echo urlencode($ord['order_number']); ?>" target="_blank" class="btn btn-outline-secondary btn-sm orders-track-button" title="Track Live Status & QR" aria-label="Track order <?php echo htmlspecialchars($ord['order_number']); ?>">
                      <i class="bi bi-qr-code"></i>
                    </a>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  <?php endif; ?>

</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
