<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

// Only Cutting department can access
$allowed_roles = ['Preparer', 'Admin'];
if (!in_array($_SESSION['role'], $allowed_roles)) {
    header("Location: printing_dashboard.php");
    exit();
}

$conn_challan = mysqli_connect("localhost", "root", "", "challan_tracking_db");
$user_id = $_SESSION['user_id'];
$user_name = $_SESSION['full_name'];

// Get cutting-specific statistics
$stats = [
    'unsent_cuts' => mysqli_fetch_assoc(mysqli_query($conn_challan, 
        "SELECT COUNT(DISTINCT CONCAT(style, '-', cut_num)) as count 
         FROM challan_tracking_db.cut_send_history 
         WHERE status != 'Sent'"))['count'],
    
    'pending_returns' => mysqli_fetch_assoc(mysqli_query($conn_challan, 
        "SELECT COUNT(*) as count 
         FROM return_challan_master 
         WHERE status = 'FactorySent'"))['count'],
    
    'my_challans' => mysqli_fetch_assoc(mysqli_query($conn_challan, 
        "SELECT COUNT(*) as count 
         FROM challan_master 
         WHERE prepared_by = '$user_id'"))['count'],
];

// Get recent challans from cutting
$recent_challans = mysqli_query($conn_challan, 
    "SELECT challan_number, style, buyer, total_quantity, unit_type, generated_at 
     FROM challan_master 
     WHERE prepared_by = '$user_id' 
     ORDER BY generated_at DESC LIMIT 10");
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Cutting Department Dashboard</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <style>
        body { background: #ecf0f1; }
        .cutting-nav { background: linear-gradient(135deg, #2c3e50 0%, #27ae60 100%); }
        .stat-card { background: white; border-radius: 15px; padding: 25px; 
                     box-shadow: 0 5px 15px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .stat-card.cutting { border-left: 5px solid #27ae60; }
        .stat-card h3 { font-size: 2rem; font-weight: 700; color: #27ae60; }
        .btn-cutting { background: #27ae60; color: white; }
        .btn-cutting:hover { background: #219a52; color: white; }
    </style>
</head>
<body>
    <!-- Cutting Department Navbar -->
    <nav class="navbar navbar-expand-lg cutting-nav">
        <div class="container">
            <a class="navbar-brand text-white" href="cutting_dashboard.php">
                <i class="fas fa-cut"></i> Cutting Department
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
                <div class="stat-card cutting">
                    <i class="fas fa-cut fa-2x float-right text-muted"></i>
                    <h3><?php echo $stats['unsent_cuts']; ?></h3>
                    <p>Unsent Cuts Ready</p>
                    <a href="unsent_cuts.php" class="btn btn-cutting btn-sm">View Details →</a>
                </div>
            </div>
            <div class="col-md-4">
                <div class="stat-card cutting">
                    <i class="fas fa-inbox fa-2x float-right text-muted"></i>
                    <h3><?php echo $stats['pending_returns']; ?></h3>
                    <p>Pending Returns to Receive</p>
                    <a href="cutting_return_receive.php" class="btn btn-cutting btn-sm">Receive →</a>
                </div>
            </div>
            <div class="col-md-4">
                <div class="stat-card cutting">
                    <i class="fas fa-file-invoice fa-2x float-right text-muted"></i>
                    <h3><?php echo $stats['my_challans']; ?></h3>
                    <p>My Challans Generated</p>
                    <a href="challan_management.php" class="btn btn-cutting btn-sm">View All →</a>
                </div>
            </div>
        </div>

        <!-- Quick Actions for Cutting -->
        <div class="row mt-3">
            <div class="col-12">
                <div class="card">
                    <div class="card-header bg-white">
                        <h5><i class="fas fa-bolt text-success"></i> Cutting Quick Actions</h5>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-3">
                                <a href="unsent_cuts.php" class="btn btn-cutting btn-block py-3">
                                    <i class="fas fa-clipboard-list fa-2x d-block"></i>
                                    View Unsent Cuts
                                </a>
                            </div>
                            <div class="col-md-3">
                                <a href="challan_ui.php" class="btn btn-cutting btn-block py-3">
                                    <i class="fas fa-plus-circle fa-2x d-block"></i>
                                    Generate New Challan
                                </a>
                            </div>
                            <div class="col-md-3">
                                <a href="cutting_return_receive.php" class="btn btn-cutting btn-block py-3">
                                    <i class="fas fa-inbox fa-2x d-block"></i>
                                    Receive Factory Returns
                                </a>
                            </div>
                            <div class="col-md-3">
                                <a href="challan_management.php" class="btn btn-cutting btn-block py-3">
                                    <i class="fas fa-list fa-2x d-block"></i>
                                    Manage Challans
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Recent Challans Table -->
        <div class="card mt-4">
            <div class="card-header bg-white">
                <h5><i class="fas fa-history text-success"></i> Recently Generated Challans</h5>
            </div>
            <div class="card-body p-0">
                <table class="table table-hover mb-0">
                    <thead class="thead-light">
                        <tr><th>Challan No</th><th>Style</th><th>Buyer</th><th>Qty</th><th>Generated</th><th>Action</th></tr>
                    </thead>
                    <tbody>
                        <?php while($row = mysqli_fetch_assoc($recent_challans)): ?>
                        <tr>
                            <td><?php echo $row['challan_number']; ?></td>
                            <td><?php echo $row['style']; ?></td>
                            <td><?php echo $row['buyer']; ?></td>
                            <td><?php echo number_format($row['total_quantity']) . ' ' . $row['unit_type']; ?></td>
                            <td><?php echo date('d-m-Y', strtotime($row['generated_at'])); ?></td>
                            <td><a href="challan_invoice.php?view=<?php echo $row['challan_number']; ?>" class="btn btn-sm btn-info">View</a></td>
                        </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</body>
</html>