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

$user_name = $_SESSION['full_name'] ?? 'User';

// Selected date (default today)
$selected_date = $_GET['report_date'] ?? date('Y-m-d');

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
while ($row = mysqli_fetch_assoc($result)) {
    $reports[] = $row;
}
mysqli_stmt_close($stmt);
?>

<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<title>Daily Print Sent Report</title>

<link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">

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
    min-width: 100px;       /* Minimum width for each column */
    white-space: nowrap;     /* Prevent text wrapping */
    text-align: center;
}

/* Make table full width and fit page */
.table {
    width: 100% !important;
    table-layout: fixed;     /* Evenly distribute column widths */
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
    .btn {
        display: none;
    }
}
</style>
</head>

<body>
<div class="container-fluid mt-4">
<div class="card card-custom p-4">

<div class="d-flex justify-content-between align-items-center mb-3">
    <h3><i class="fas fa-print"></i> Daily Print Sent Report</h3>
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
        Today
    </a>
</form>

<?php if (!empty($reports)): ?>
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
    <th>Delivery To</th>
    <th>Quantity</th>
    <th>Generated</th>
</tr>
</thead>
<tbody>
<?php 
$total_qty = 0;
foreach ($reports as $row): 
    $total_qty += $row['total_quantity'];
?>
<tr>
    <td><?php echo htmlspecialchars($row['challan_number']); ?></td>
    <td><?php echo date('d-m-Y', strtotime($row['challan_date'])); ?></td>
    <td><?php echo htmlspecialchars($row['buyer']); ?></td>
    <td><?php echo htmlspecialchars($row['style']); ?></td>
    <td><?php echo htmlspecialchars($row['color']); ?></td>
    <td><?php echo htmlspecialchars($row['goods_description']); ?></td>
    <td><?php echo htmlspecialchars($row['parts'] ?? '-'); ?></td>
    <td><?php echo htmlspecialchars($row['delivery_to']); ?></td>
    <td><?php echo number_format($row['total_quantity']) . ' ' . htmlspecialchars($row['unit_type']); ?></td>
    <td><?php echo htmlspecialchars($row['generated_at']); ?></td>
</tr>
<?php endforeach; ?>

<tr class="font-weight-bold bg-light">
    <td colspan="8" class="text-right">Total Quantity</td>
    <td colspan="2"><?php echo number_format($total_qty); ?></td>
</tr>
</tbody>
</table>

<div class="text-right mt-3">
    <button onclick="window.print()" class="btn btn-success">
        <i class="fas fa-print"></i> Print Report
    </button>
</div>
<?php else: ?>
    <div class="alert alert-warning">
        No sent challans found for <strong><?php echo date('d-m-Y', strtotime($selected_date)); ?></strong>
    </div>
<?php endif; ?>

</div>
</div>
</body>
</html>

<?php mysqli_close($conn); ?>