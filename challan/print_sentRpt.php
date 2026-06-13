<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$conn = mysqli_connect("localhost", "root", "", "challan_tracking_db");

if (!$conn) {
    die("Connection failed: " . mysqli_connect_error());
}

// Connect to textile_db for cutting/order data
$textileConn = mysqli_connect("localhost", "root", "", "textile_db");

if (!$textileConn) {
    die("Textile DB Connection failed: " . mysqli_connect_error());
}

$user_name = $_SESSION['full_name'] ?? 'User';

// Selected date (default today)
$selected_date = $_GET['report_date'] ?? date('Y-m-d');

// Function to get order quantity from textile_db
function getOrderQuantity($conn, $buyer, $style, $color, $item) {
    $query = "SELECT 
                COALESCE(SUM(bcq.quantity), 0) AS order_qty
              FROM 
                bookings bk
              JOIN 
                booking_colors bc ON bk.id = bc.booking_id
              JOIN 
                booking_color_quantities bcq ON bk.id = bcq.booking_id AND bc.id = bcq.color_id
              WHERE 
                bk.buyer = ? 
                AND bk.style = ? 
                AND bc.color_name = ? 
                AND bk.description = ?";
    
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, "ssss", $buyer, $style, $color, $item);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $row = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);
    
    return $row ? $row['order_qty'] : 0;
}

// Function to get cumulative cutting quantity
function getCumulativeCuttingQuantity($conn, $buyer, $style, $color, $item, $date) {
    $query = "SELECT COALESCE(SUM(qty), 0) as cumulative_cutting
              FROM bundle_data 
              WHERE buyer = ? AND style = ? AND color = ? AND item = ? AND date <= ?
              GROUP BY part";
    
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, "sssss", $buyer, $style, $color, $item, $date);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $row = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);
    
    return $row ? $row['cumulative_cutting'] : 0;
}

// Function to get all UNIQUE cut numbers with their sent status
function getCutNumbersWithStatus($conn, $challanConn, $buyer, $style, $color, $item, $date) {
    // Get DISTINCT cut numbers from bundle_data to avoid duplicates
    $query = "SELECT DISTINCT cut_num
              FROM bundle_data 
              WHERE buyer = ? AND style = ? AND color = ? AND item = ? AND date <= ?
              ORDER BY CAST(cut_num AS UNSIGNED)";
    
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, "sssss", $buyer, $style, $color, $item, $date);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    
    $cut_numbers = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $cut_num = $row['cut_num'];
        
        // Check challan_cuts table (as used in challan_management.php)
        // A cut number is "sent" if it appears in challan_cuts for a Sent challan
        // matching the same buyer/style/color/item
        $sent_query = "SELECT COUNT(DISTINCT cm.challan_id) as sent_count
                       FROM challan_master cm
                       JOIN challan_cuts cc ON cm.challan_id = cc.challan_id
                       WHERE cm.buyer = ? 
                           AND cm.style = ? 
                           AND cm.color = ? 
                           AND cm.item = ? 
                           AND cc.cut_num = ?
                           AND cm.status = 'Sent'
                           AND DATE(cm.challan_date) <= ?";
        
        $sent_stmt = mysqli_prepare($challanConn, $sent_query);
        mysqli_stmt_bind_param($sent_stmt, "ssssss", $buyer, $style, $color, $item, $cut_num, $date);
        mysqli_stmt_execute($sent_stmt);
        $sent_result = mysqli_stmt_get_result($sent_stmt);
        $sent_row = mysqli_fetch_assoc($sent_result);
        $is_sent = ($sent_row && $sent_row['sent_count'] > 0);
        mysqli_stmt_close($sent_stmt);
        
        $cut_numbers[] = [
            'cut_num' => $cut_num,
            'is_sent' => $is_sent
        ];
    }
    mysqli_stmt_close($stmt);
    
    return $cut_numbers;
}

// Function to get total sent quantity for this item up to selected date
function getTotalSentQuantity($conn, $buyer, $style, $color, $item, $date) {
    $query = "SELECT COALESCE(SUM(total_quantity), 0) as total_sent
              FROM challan_master 
              WHERE buyer = ? 
                  AND style = ? 
                  AND color = ? 
                  AND item = ? 
                  AND status = 'Sent'
                  AND DATE(challan_date) <= ?";
    
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, "sssss", $buyer, $style, $color, $item, $date);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $row = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);
    
    return $row ? $row['total_sent'] : 0;
}

// Fetch SENT challans with Color & Part
$query = "SELECT 
            cm.challan_id,
            cm.challan_number,
            cm.challan_date,
            cm.style,
            cm.buyer,
            cm.color,
            cm.item,
            cm.item AS goods_description,
            GROUP_CONCAT(DISTINCT ci.part ORDER BY ci.part SEPARATOR ', ') AS parts,
            cm.delivery_to,
            cm.total_quantity,
            cm.unit_type,
            DATE_FORMAT(cm.generated_at, '%d-%m-%Y %H:%i') as generated_at
          FROM challan_master cm
          LEFT JOIN challan_items ci ON cm.challan_id = ci.challan_id
          WHERE cm.status = 'Sent'
          AND DATE(cm.challan_date) = ?
          GROUP BY cm.challan_id
          ORDER BY cm.generated_at DESC";

$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, "s", $selected_date);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

$reports = [];
$total_order_qty = 0;
$total_cutting_qty = 0;
$total_sent_qty = 0;
$total_balance_qty = 0;

while ($row = mysqli_fetch_assoc($result)) {
    // Get order quantity from textile_db
    $order_qty = getOrderQuantity($textileConn, $row['buyer'], $row['style'], $row['color'], $row['item']);
    
    // Get cumulative cutting quantity
    $cutting_qty = getCumulativeCuttingQuantity($textileConn, $row['buyer'], $row['style'], $row['color'], $row['item'], $selected_date);
    
    // Get UNIQUE cut numbers with sent status
    $cut_numbers_data = getCutNumbersWithStatus($textileConn, $conn, $row['buyer'], $row['style'], $row['color'], $row['item'], $selected_date);
    
    // Get total sent quantity up to this date
    $sent_qty = getTotalSentQuantity($conn, $row['buyer'], $row['style'], $row['color'], $row['item'], $selected_date);
    
    // Calculate cutting percentage
    $cutting_percentage = ($order_qty > 0) ? round(($cutting_qty / $order_qty) * 100, 2) : 0;
    
    // Calculate print sent balance (cutting qty - sent qty)
    $balance_to_send = max(0, $cutting_qty - $sent_qty);
    
    $row['order_quantity'] = $order_qty;
    $row['cutting_quantity'] = $cutting_qty;
    $row['sent_quantity'] = $sent_qty;
    $row['balance_to_send'] = $balance_to_send;
    $row['cutting_percentage'] = $cutting_percentage;
    $row['cut_numbers_data'] = $cut_numbers_data;
    
    $reports[] = $row;
    
    $total_order_qty += $order_qty;
    $total_cutting_qty += $cutting_qty;
    $total_sent_qty += $sent_qty;
    $total_balance_qty += $balance_to_send;
}
mysqli_stmt_close($stmt);
?>

<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<title>Daily Print Sent Report with Cutting Status</title>

<link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/js/bootstrap.min.js"></script>

<style>
body {
    background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    padding-top: 60px;
}
.card-custom {
    border-radius: 15px;
    box-shadow: 0 10px 30px rgba(0,0,0,0.2);
}

/* Table styling */
.table thead {
    background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    color: white;
    text-align: center;
}
.table th, .table td {
    min-width: 70px;
    white-space: nowrap;
    text-align: center;
    vertical-align: middle;
}

/* Make table full width and fit page */
.table {
    width: 100% !important;
    table-layout: fixed;
}

/* Highlight for cutting percentage */
.cutting-highlight {
    font-weight: bold;
    color: #28a745;
}

.cutting-warning {
    font-weight: bold;
    color: #dc3545;
}

/* Balance column styling */
.balance-positive {
    font-weight: bold;
    color: #fd7e14;
}

.balance-zero {
    font-weight: bold;
    color: #28a745;
}

/* Cut numbers styling */
.cut-number-sent {
    font-weight: 700;
    color: #fff;
    background-color: #28a745;
    display: inline-block;
    margin: 2px 3px;
    padding: 2px 8px;
    border-radius: 12px;
    font-size: 0.82rem;
    border: 1px solid #1e7e34;
}

.cut-number-not-sent {
    font-weight: 700;
    color: #fff;
    background-color: #dc3545;
    display: inline-block;
    margin: 2px 3px;
    padding: 2px 8px;
    border-radius: 12px;
    font-size: 0.82rem;
    border: 1px solid #bd2130;
}

/* Clickable red badge — link overrides */
a.cut-number-not-sent,
a.cut-number-not-sent:visited {
    text-decoration: none;
    cursor: pointer;
    transition: background-color 0.18s, transform 0.15s, box-shadow 0.18s;
    position: relative;
}

a.cut-number-not-sent:hover {
    background-color: #b02130;
    border-color: #8b1a27;
    text-decoration: none;
    color: #fff;
    transform: translateY(-1px);
    box-shadow: 0 3px 8px rgba(220,53,69,0.45);
}

.cut-link-icon {
    font-size: 0.62rem;
    margin-left: 4px;
    opacity: 0.85;
    vertical-align: middle;
}

.cut-numbers-container {
    max-height: 80px;
    overflow-y: auto;
    text-align: left;
    padding: 3px 5px;
    line-height: 1.8;
}

/* Print-friendly */
@media print {
    body {
        padding-top: 0;
        background: none;
    }
    .card-custom {
        box-shadow: none;
        border: 1px solid #000;
    }
    .btn, form {
        display: none;
    }
    .table th {
        background: #333 !important;
        color: white !important;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
    .cutting-highlight, .cutting-warning, .balance-positive, .balance-zero,
    .cut-number-sent, .cut-number-not-sent {
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
    .cut-number-sent {
        background-color: #28a745 !important;
        color: #fff !important;
    }
    .cut-number-not-sent {
        background-color: #dc3545 !important;
        color: #fff !important;
    }
    /* Hide the external-link icon when printing */
    .cut-link-icon {
        display: none !important;
    }
}
</style>
</head>

<body>
<div class="container-fluid mt-4">
<div class="card card-custom p-4">

<div class="d-flex justify-content-between align-items-center mb-3">
    <h3><i class="fas fa-print"></i> Daily Print Sent Report with Cutting Status</h3>
    <a href="dashboard.php" class="btn btn-secondary">
        <i class="fas fa-arrow-left"></i> Back
    </a>
</div>

<!-- Date Filter -->
<form method="GET" class="form-inline mb-4">
    <label class="mr-2 font-weight-bold">Select Date:</label>
    <input type="date" name="report_date" 
           value="<?php echo htmlspecialchars($selected_date); ?>" 
           class="form-control mr-2" required>
    <button type="submit" class="btn btn-primary">
        <i class="fas fa-search"></i> Filter
    </button>
    <a href="print_sentRpt.php" class="btn btn-info ml-2">
        <i class="fas fa-calendar-day"></i> Today
    </a>
</form>

<?php if (!empty($reports)): ?>

<!-- Cut Numbers Legend -->
<div class="mb-3">
    <span class="font-weight-bold mr-2"><i class="fas fa-info-circle text-primary"></i> Cut Numbers:</span>
    <span class="cut-number-sent" style="font-size:0.85rem;">12</span>
    <span class="text-muted mr-3" style="font-size:0.85rem;">= Already Sent to Print</span>
    <a class="cut-number-not-sent" style="font-size:0.85rem; text-decoration:none;">15 <i class="fas fa-external-link-alt" style="font-size:0.62rem;"></i></a>
    <span class="text-muted" style="font-size:0.85rem;">= Not Yet Sent — <strong>click to open Challan UI</strong></span>
</div>

<div class="table-responsive">
<table class="table table-bordered table-striped">
<thead>
<tr>
    <th>Challan No</th>
    <th>Date</th>
    <th>Buyer</th>
    <th>Style</th>
    <th>Color</th>
    <th>Item</th>
    <th>Parts</th>
    <th>Cut Numbers</th>
    <th>Delivery To</th>
    <th>Order Qty</th>
    <th>Cutting Qty</th>
    <th>Cut %</th>
    <th>Sent Qty (Cumulative)</th>
    <th>Balance to Send</th>
    <th>This Challan</th>
    <th>Generated</th>
</tr>
</thead>
<tbody>
<?php foreach ($reports as $row): ?>
<tr>
    <td><?php echo htmlspecialchars($row['challan_number']); ?></td>
    <td><?php echo date('d-m-Y', strtotime($row['challan_date'])); ?></td>
    <td><?php echo htmlspecialchars($row['buyer']); ?></td>
    <td><?php echo htmlspecialchars($row['style']); ?></td>
    <td><?php echo htmlspecialchars($row['color']); ?></td>
    <td><?php echo htmlspecialchars($row['goods_description']); ?></td>
    <td><?php echo htmlspecialchars($row['parts'] ?? '-'); ?></td>
    <td>
        <div class="cut-numbers-container">
            <?php 
            if (!empty($row['cut_numbers_data'])) {
                // Build the challan_ui link for this row's style.
                // Use auto_search=1 (NOT challan_generated) so challan_ui.php
                // does NOT show the false success message and does NOT loop.
                $ui_style = urlencode($row['style']);
                $challan_ui_url = 'challan_ui.php?auto_search=1&style=' . $ui_style;

                foreach ($row['cut_numbers_data'] as $cut) {
                    if ($cut['is_sent']) {
                        // Green — already sent, plain badge (no link)
                        echo '<span class="cut-number-sent" title="Already sent to print">'
                             . htmlspecialchars($cut['cut_num'])
                             . '</span>';
                    } else {
                        // Red — NOT yet sent, clickable link to challan_ui with style pre-loaded
                        echo '<a href="' . $challan_ui_url . '" '
                             . 'class="cut-number-not-sent cut-number-link" '
                             . 'title="Not sent yet — click to open Challan UI for style: ' . htmlspecialchars($row['style']) . '" '
                             . 'target="_blank">'
                             . htmlspecialchars($cut['cut_num'])
                             . '<i class="fas fa-external-link-alt cut-link-icon"></i>'
                             . '</a>';
                    }
                }
            } else {
                echo '-';
            }
            ?>
        </div>
    </td>
    <td><?php echo htmlspecialchars($row['delivery_to']); ?></td>
    <td><?php echo number_format($row['order_quantity']); ?></td>
    <td><?php echo number_format($row['cutting_quantity']); ?></td>
    <td>
        <?php 
        $cut_percent = $row['cutting_percentage'];
        $percent_class = ($cut_percent > 100) ? 'cutting-warning' : 'cutting-highlight';
        ?>
        <span class="<?php echo $percent_class; ?>">
            <?php echo $cut_percent; ?>%
        </span>
    </td>
    <td><?php echo number_format($row['sent_quantity']); ?></td>
    <td>
        <?php 
        $balance = $row['balance_to_send'];
        $balance_class = ($balance > 0) ? 'balance-positive' : 'balance-zero';
        ?>
        <span class="<?php echo $balance_class; ?>">
            <?php echo number_format($balance); ?>
        </span>
    </td>
    <td><?php echo number_format($row['total_quantity']) . ' ' . htmlspecialchars($row['unit_type']); ?></td>
    <td><?php echo htmlspecialchars($row['generated_at']); ?></td>
</tr>
<?php endforeach; ?>

<!-- Summary Row -->
<tr class="font-weight-bold bg-light">
    <td colspan="9" class="text-right">Totals</td>
    <td><?php echo number_format($total_order_qty); ?></td>
    <td><?php echo number_format($total_cutting_qty); ?></td>
    <td>
        <?php 
        $overall_cut_percent = ($total_order_qty > 0) ? round(($total_cutting_qty / $total_order_qty) * 100, 2) : 0;
        $overall_class = ($overall_cut_percent > 100) ? 'cutting-warning' : 'cutting-highlight';
        ?>
        <span class="<?php echo $overall_class; ?>">
            <?php echo $overall_cut_percent; ?>%
        </span>
    </td>
    <td><?php echo number_format($total_sent_qty); ?></td>
    <td>
        <span class="<?php echo ($total_balance_qty > 0) ? 'balance-positive' : 'balance-zero'; ?>">
            <?php echo number_format($total_balance_qty); ?>
        </span>
    </td>
    <td colspan="2"><?php echo number_format($total_sent_qty); ?></td>
</tr>
</tbody>
</table>
</div>

<!-- Summary Cards -->
<div class="row mt-4">
    <div class="col-md-3">
        <div class="card text-white bg-primary mb-3">
            <div class="card-header">Total Order Quantity</div>
            <div class="card-body">
                <h5 class="card-title"><?php echo number_format($total_order_qty); ?></h5>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card text-white bg-success mb-3">
            <div class="card-header">Total Cutting Quantity</div>
            <div class="card-body">
                <h5 class="card-title"><?php echo number_format($total_cutting_qty); ?></h5>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card text-white bg-info mb-3">
            <div class="card-header">Total Sent Quantity</div>
            <div class="card-body">
                <h5 class="card-title"><?php echo number_format($total_sent_qty); ?></h5>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card text-white bg-warning mb-3">
            <div class="card-header">Balance to Send</div>
            <div class="card-body">
                <h5 class="card-title"><?php echo number_format($total_balance_qty); ?></h5>
            </div>
        </div>
    </div>
</div>

<!-- Progress Bars -->
<div class="row mt-2">
    <div class="col-md-6">
        <div class="card">
            <div class="card-body">
                <h6>Cutting Progress</h6>
                <?php 
                $cut_progress = ($total_order_qty > 0) ? min(100, round(($total_cutting_qty / $total_order_qty) * 100)) : 0;
                ?>
                <div class="progress" style="height: 25px;">
                    <div class="progress-bar bg-success" 
                         role="progressbar" 
                         style="width: <?php echo $cut_progress; ?>%;" 
                         aria-valuenow="<?php echo $cut_progress; ?>" 
                         aria-valuemin="0" 
                         aria-valuemax="100">
                        Cut: <?php echo $cut_progress; ?>%
                    </div>
                </div>
                <small class="text-muted">
                    Cutting: <?php echo number_format($total_cutting_qty); ?> / <?php echo number_format($total_order_qty); ?>
                </small>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="card">
            <div class="card-body">
                <h6>Sent Progress (against cutting)</h6>
                <?php 
                $sent_progress = ($total_cutting_qty > 0) ? min(100, round(($total_sent_qty / $total_cutting_qty) * 100)) : 0;
                ?>
                <div class="progress" style="height: 25px;">
                    <div class="progress-bar bg-info" 
                         role="progressbar" 
                         style="width: <?php echo $sent_progress; ?>%;" 
                         aria-valuenow="<?php echo $sent_progress; ?>" 
                         aria-valuemin="0" 
                         aria-valuemax="100">
                        Sent: <?php echo $sent_progress; ?>%
                    </div>
                </div>
                <small class="text-muted">
                    Sent: <?php echo number_format($total_sent_qty); ?> / <?php echo number_format($total_cutting_qty); ?>
                </small>
            </div>
        </div>
    </div>
</div>

<div class="text-right mt-3">
    <button onclick="window.print()" class="btn btn-success">
        <i class="fas fa-print"></i> Print Report
    </button>
</div>
<?php else: ?>
    <div class="alert alert-warning">
        <i class="fas fa-exclamation-triangle"></i> 
        No sent challans found for <strong><?php echo date('d-m-Y', strtotime($selected_date)); ?></strong>
    </div>
<?php endif; ?>

</div>
</div>

<script>
$(document).ready(function() {
    $('[data-toggle="tooltip"]').tooltip();
});
</script>

</body>
</html>

<?php 
mysqli_close($conn);
mysqli_close($textileConn);
?>