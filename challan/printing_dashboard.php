<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

// Only Printing department can access
$allowed_roles = ['Receiver', 'Admin'];
if (!in_array($_SESSION['role'], $allowed_roles)) {
    header("Location: cutting_dashboard.php");
    exit();
}

$conn_challan = mysqli_connect("localhost", "root", "", "challan_tracking_db");
$user_id = $_SESSION['user_id'];
$user_name = $_SESSION['full_name'];

// Get printing-specific statistics
$stats = [
    'pending_receives' => mysqli_fetch_assoc(mysqli_query($conn_challan, 
        "SELECT COUNT(*) as count 
         FROM challan_master 
         WHERE status = 'Sent' AND return_status = 'Pending'"))['count'],
    
    'returns_sent' => mysqli_fetch_assoc(mysqli_query($conn_challan, 
        "SELECT COUNT(*) as count 
         FROM challan_master 
         WHERE return_status = 'FactorySent'"))['count'],
    
    'completed_returns' => mysqli_fetch_assoc(mysqli_query($conn_challan, 
        "SELECT COUNT(*) as count 
         FROM challan_master 
         WHERE return_status = 'CuttingReceived'"))['count'],
];

// Get pending receives
$pending_receives = mysqli_query($conn_challan, 
    "SELECT challan_number, style, buyer, color, delivery_to, 
            total_quantity, unit_type, challan_date 
     FROM challan_master 
     WHERE status = 'Sent' AND return_status = 'Pending'
     ORDER BY challan_date DESC LIMIT 10");
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Printing Department Dashboard</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <style>
        body { background: #f8f9fa; }
        .printing-nav { background: linear-gradient(135deg, #e67e22 0%, #d35400 100%); }
        .stat-card { background: white; border-radius: 15px; padding: 25px; 
                     box-shadow: 0 5px 15px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .stat-card.printing { border-left: 5px solid #e67e22; }
        .stat-card h3 { font-size: 2rem; font-weight: 700; color: #e67e22; }
        .btn-printing { background: #e67e22; color: white; }
        .btn-printing:hover { background: #d35400; color: white; }
    </style>
</head>
<body>
    <!-- Printing Department Navbar -->
    <nav class="navbar navbar-expand-lg printing-nav">
        <div class="container">
            <a class="navbar-brand text-white" href="printing_dashboard.php">
                <i class="fas fa-print"></i> Printing & Embroidery Department
            </a>
            <div class="ml-auto">
                <span class="text-white mr-3">
                    <i class="fas fa-user"></i> <?php echo htmlspecialchars($user_name); ?>
                </span>
                <a href="logout.php" class="btn btn-sm btn-light">
                    <i class="fas fa-sign-out-alt"></i> Logout
                </a>
            </div>
        </div>
    </nav>

    <div class="container mt-4">
        <div class="row">
            <div class="col-md-4">
                <div class="stat-card printing">
                    <i class="fas fa-tasks fa-2x float-right text-muted"></i>
                    <h3><?php echo $stats['pending_receives']; ?></h3>
                    <p>Challans Awaiting Receipt</p>
                    <a href="print_receive.php?tab=pending" class="btn btn-printing btn-sm">Receive →</a>
                </div>
            </div>
            <div class="col-md-4">
                <div class="stat-card printing">
                    <i class="fas fa-undo-alt fa-2x float-right text-muted"></i>
                    <h3><?php echo $stats['returns_sent']; ?></h3>
                    <p>Returns Sent to Cutting</p>
                    <a href="factory_return_send.php" class="btn btn-printing btn-sm">View →</a>
                </div>
            </div>
            <div class="col-md-4">
                <div class="stat-card printing">
                    <i class="fas fa-check-double fa-2x float-right text-muted"></i>
                    <h3><?php echo $stats['completed_returns']; ?></h3>
                    <p>Returns Confirmed by Cutting</p>
                    <a href="cutting_return_receive.php?tab=received" class="btn btn-printing btn-sm">History →</a>
                </div>
            </div>
        </div>

        <!-- Quick Actions for Printing -->
        <div class="row mt-3">
            <div class="col-12">
                <div class="card">
                    <div class="card-header bg-white">
                        <h5><i class="fas fa-bolt text-warning"></i> Printing Quick Actions</h5>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-3">
                                <a href="print_receive.php?tab=pending" class="btn btn-printing btn-block py-3">
                                    <i class="fas fa-inbox fa-2x d-block"></i>
                                    Receive Challans
                                </a>
                            </div>
                            <div class="col-md-3">
                                <a href="factory_return_send.php" class="btn btn-printing btn-block py-3">
                                    <i class="fas fa-undo-alt fa-2x d-block"></i>
                                    Return to Cutting
                                </a>
                            </div>
                            <div class="col-md-3">
                                <a href="workflow_tracker.php" class="btn btn-printing btn-block py-3">
                                    <i class="fas fa-project-diagram fa-2x d-block"></i>
                                    Track Workflow
                                </a>
                            </div>
                            <div class="col-md-3">
                                <a href="print_sentRpt.php" class="btn btn-printing btn-block py-3">
                                    <i class="fas fa-chart-bar fa-2x d-block"></i>
                                    View Reports
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Pending Receives Table -->
        <div class="card mt-4">
            <div class="card-header bg-white">
                <h5><i class="fas fa-clock text-warning"></i> Pending Challans to Receive</h5>
            </div>
            <div class="card-body p-0">
                <table class="table table-hover mb-0">
                    <thead class="thead-light">
                        <tr><th>Challan No</th><th>Style</th><th>Buyer</th><th>Color</th><th>Delivery To</th><th>Qty</th><th>Action</th></tr>
                    </thead>
                    <tbody>
                        <?php while($row = mysqli_fetch_assoc($pending_receives)): ?>
                        <tr>
                            <td><?php echo $row['challan_number']; ?></td>
                            <td><?php echo $row['style']; ?></td>
                            <td><?php echo $row['buyer']; ?></td>
                            <td><?php echo $row['color']; ?></td>
                            <td><?php echo $row['delivery_to']; ?></td>
                            <td><?php echo number_format($row['total_quantity']) . ' ' . $row['unit_type']; ?></td>
                            <td><a href="print_receive.php?tab=pending" class="btn btn-sm btn-printing">Receive</a></td>
                        </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</body>
</html>