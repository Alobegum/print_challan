<?php
session_start();

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$conn_challan = mysqli_connect("localhost", "root", "", "challan_tracking_db");

if (!$conn_challan) {
    die("Connection failed: " . mysqli_connect_error());
}

$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'];
$user_name = $_SESSION['full_name'];

// Get filter parameters
$filter_style = isset($_GET['style']) ? mysqli_real_escape_string($conn_challan, $_GET['style']) : '';
$filter_delivery = isset($_GET['delivery']) ? mysqli_real_escape_string($conn_challan, $_GET['delivery']) : '';
$filter_status = isset($_GET['status']) ? mysqli_real_escape_string($conn_challan, $_GET['status']) : '';

// Build query with filters
$where_conditions = ["csh.status = 'Sent'"];

if (!empty($filter_style)) {
    $where_conditions[] = "csh.style LIKE '%$filter_style%'";
}
if (!empty($filter_delivery)) {
    $where_conditions[] = "csh.delivery_to LIKE '%$filter_delivery%'";
}

$where_clause = implode(' AND ', $where_conditions);

// Query to get all pending deliveries
$query = "SELECT 
            csh.style,
            csh.cut_num,
            csh.part,
            csh.type,
            csh.challan_number,
            csh.send_date,
            csh.delivery_to,
            csh.quantity,
            csh.status,
            cm.challan_date,
            cm.bag_qty,
            DATEDIFF(CURDATE(), csh.send_date) as days_pending
          FROM cut_send_history csh
          INNER JOIN challan_master cm ON csh.challan_id = cm.challan_id
          WHERE $where_clause
          ORDER BY csh.send_date DESC, csh.style, csh.cut_num";

$result = mysqli_query($conn_challan, $query);

// Get summary statistics
$summary_query = "SELECT 
                    COUNT(DISTINCT CONCAT(style, '-', cut_num)) as total_cuts,
                    COUNT(DISTINCT style) as total_styles,
                    COUNT(DISTINCT delivery_to) as total_destinations,
                    SUM(quantity) as total_quantity
                  FROM cut_send_history 
                  WHERE status = 'Sent'";
$summary_result = mysqli_query($conn_challan, $summary_query);
$summary = mysqli_fetch_assoc($summary_result);

// Get unique delivery destinations for filter
$delivery_query = "SELECT DISTINCT delivery_to FROM cut_send_history WHERE status = 'Sent' ORDER BY delivery_to";
$delivery_result = mysqli_query($conn_challan, $delivery_query);

// Group data by style and cut
$grouped_data = [];
if ($result && mysqli_num_rows($result) > 0) {
    while ($row = mysqli_fetch_assoc($result)) {
        $key = $row['style'] . '|' . $row['cut_num'];
        if (!isset($grouped_data[$key])) {
            $grouped_data[$key] = [
                'style' => $row['style'],
                'cut_num' => $row['cut_num'],
                'challan_number' => $row['challan_number'],
                'send_date' => $row['send_date'],
                'delivery_to' => $row['delivery_to'],
                'days_pending' => $row['days_pending'],
                'bag_qty' => $row['bag_qty'],
                'parts' => []
            ];
        }
        $grouped_data[$key]['parts'][] = [
            'part' => $row['part'],
            'type' => $row['type'],
            'quantity' => $row['quantity']
        ];
    }
}

// Get unread notification count
$unread_count = 0;
if ($stmt = mysqli_prepare($conn_challan, "SELECT COUNT(*) as unread_count FROM notifications WHERE user_id = ? AND is_read = 0")) {
    mysqli_stmt_bind_param($stmt, "i", $user_id);
    mysqli_stmt_execute($stmt);
    $unread_result = mysqli_stmt_get_result($stmt);
    if ($row = mysqli_fetch_assoc($unread_result)) {
        $unread_count = $row['unread_count'];
    }
    mysqli_stmt_close($stmt);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pending Deliveries</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <style>
        body {
            background-color: #f5f5f5;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        
        .navbar-custom {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        
        .navbar-custom .navbar-brand,
        .navbar-custom .nav-link {
            color: white !important;
        }
        
        .main-container {
            max-width: 1600px;
            margin: 30px auto;
            padding: 0 20px;
        }
        
        .page-header {
            background: white;
            border-radius: 15px;
            padding: 30px;
            margin-bottom: 30px;
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
        }
        
        .stats-row {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }
        
        .stat-card {
            background: white;
            border-radius: 15px;
            padding: 25px;
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
            border-left: 5px solid;
            transition: all 0.3s ease;
        }
        
        .stat-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 10px 30px rgba(0,0,0,0.15);
        }
        
        .stat-card.blue { border-left-color: #667eea; }
        .stat-card.green { border-left-color: #28a745; }
        .stat-card.orange { border-left-color: #ffc107; }
        .stat-card.red { border-left-color: #dc3545; }
        
        .stat-card h3 {
            font-size: 2.5rem;
            font-weight: 700;
            margin-bottom: 5px;
            color: #333;
        }
        
        .stat-card p {
            color: #6c757d;
            margin: 0;
            font-size: 1rem;
        }
        
        .content-card {
            background: white;
            border-radius: 15px;
            padding: 30px;
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
        }
        
        .filter-section {
            background: #f8f9fa;
            padding: 20px;
            border-radius: 10px;
            margin-bottom: 20px;
        }
        
        .pending-item {
            background: #fff;
            border-left: 4px solid #ffc107;
            border-radius: 8px;
            padding: 20px;
            margin-bottom: 15px;
            transition: all 0.3s ease;
        }
        
        .pending-item:hover {
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
            transform: translateX(5px);
        }
        
        .pending-item.urgent {
            border-left-color: #dc3545;
            background: #fff5f5;
        }
        
        .pending-item-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 15px;
        }
        
        .style-info {
            display: flex;
            align-items: center;
            gap: 15px;
        }
        
        .style-number {
            font-size: 1.3rem;
            font-weight: 700;
            color: #667eea;
        }
        
        .cut-badge {
            background: #667eea;
            color: white;
            padding: 5px 15px;
            border-radius: 20px;
            font-weight: 600;
        }
        
        .days-badge {
            padding: 8px 15px;
            border-radius: 20px;
            font-weight: 600;
            font-size: 0.9rem;
        }
        
        .days-badge.normal { background: #d4edda; color: #155724; }
        .days-badge.warning { background: #fff3cd; color: #856404; }
        .days-badge.danger { background: #f8d7da; color: #721c24; }
        
        .parts-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
            gap: 10px;
            margin-top: 15px;
        }
        
        .part-item {
            background: #f8f9fa;
            padding: 12px;
            border-radius: 8px;
            border: 1px solid #dee2e6;
        }
        
        .part-name {
            font-weight: 600;
            color: #333;
            margin-bottom: 5px;
        }
        
        .part-details {
            font-size: 0.85rem;
            color: #6c757d;
        }
        
        .info-row {
            display: flex;
            gap: 30px;
            margin-top: 10px;
            padding-top: 10px;
            border-top: 1px solid #dee2e6;
        }
        
        .info-item {
            display: flex;
            align-items: center;
            gap: 5px;
        }
        
        .info-item i {
            color: #667eea;
        }
        
        .empty-state {
            text-align: center;
            padding: 60px 20px;
            color: #6c757d;
        }
        
        .empty-state i {
            font-size: 4rem;
            margin-bottom: 20px;
            opacity: 0.5;
        }
        
        @media (max-width: 768px) {
            .pending-item-header {
                flex-direction: column;
                align-items: flex-start;
                gap: 10px;
            }
            
            .parts-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>
    <!-- Navigation -->
    <nav class="navbar navbar-expand-lg navbar-custom">
        <div class="container">
            <a class="navbar-brand" href="dashboard.php">
                <i class="fas fa-industry"></i> Challan System
            </a>
            
            <button class="navbar-toggler" type="button" data-toggle="collapse" data-target="#navbarNav">
                <span class="navbar-toggler-icon"></span>
            </button>
            
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav ml-auto">
                    <li class="nav-item">
                        <a class="nav-link" href="dashboard.php">
                            <i class="fas fa-tachometer-alt"></i> Dashboard
                        </a>
                    </li>
                    <li class="nav-item active">
                        <a class="nav-link" href="pending_deliveries.php">
                            <i class="fas fa-truck"></i> Pending Deliveries
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="challan_management.php">
                            <i class="fas fa-file-invoice"></i> Challans
                        </a>
                    </li>
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" id="notificationDropdown" role="button" data-toggle="dropdown">
                            <i class="fas fa-bell"></i>
                            <?php if ($unread_count > 0): ?>
                                <span class="badge badge-danger"><?php echo $unread_count; ?></span>
                            <?php endif; ?>
                        </a>
                        <div class="dropdown-menu dropdown-menu-right">
                            <a class="dropdown-item" href="notifications.php">
                                <i class="fas fa-bell"></i> Notifications 
                                <?php if ($unread_count > 0): ?>
                                    <span class="badge badge-danger"><?php echo $unread_count; ?></span>
                                <?php endif; ?>
                            </a>
                            <div class="dropdown-divider"></div>
                            <span class="dropdown-item disabled">
                                <i class="fas fa-user"></i> <?php echo htmlspecialchars($user_name); ?>
                            </span>
                            <a class="dropdown-item" href="logout.php">
                                <i class="fas fa-sign-out-alt"></i> Logout
                            </a>
                        </div>
                    </li>
                </ul>
            </div>
        </div>
    </nav>

    <div class="main-container">
        <!-- Page Header -->
        <div class="page-header">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <h2><i class="fas fa-truck"></i> Pending Deliveries</h2>
                    <p class="text-muted mb-0">Track styles/cuts sent for Print & Embroidery</p>
                </div>
                <a href="dashboard.php" class="btn btn-secondary">
                    <i class="fas fa-arrow-left"></i> Back to Dashboard
                </a>
            </div>
        </div>

        <!-- Statistics -->
        <div class="stats-row">
            <div class="stat-card blue">
                <h3><?php echo $summary['total_cuts']; ?></h3>
                <p><i class="fas fa-cut"></i> Pending Cuts</p>
            </div>
            <div class="stat-card green">
                <h3><?php echo $summary['total_styles']; ?></h3>
                <p><i class="fas fa-layer-group"></i> Styles</p>
            </div>
            <div class="stat-card orange">
                <h3><?php echo $summary['total_destinations']; ?></h3>
                <p><i class="fas fa-map-marker-alt"></i> Destinations</p>
            </div>
            <div class="stat-card red">
                <h3><?php echo number_format($summary['total_quantity']); ?></h3>
                <p><i class="fas fa-boxes"></i> Total Pieces</p>
            </div>
        </div>

        <!-- Content Card -->
        <div class="content-card">
            <!-- Filters -->
            <div class="filter-section">
                <form method="GET" action="">
                    <div class="row">
                        <div class="col-md-4">
                            <input type="text" class="form-control" name="style" 
                                   placeholder="Search by Style..." 
                                   value="<?php echo htmlspecialchars($filter_style); ?>">
                        </div>
                        <div class="col-md-4">
                            <select class="form-control" name="delivery">
                                <option value="">All Destinations</option>
                                <?php 
                                mysqli_data_seek($delivery_result, 0);
                                while ($dest = mysqli_fetch_assoc($delivery_result)): 
                                ?>
                                    <option value="<?php echo htmlspecialchars($dest['delivery_to']); ?>"
                                            <?php echo ($filter_delivery == $dest['delivery_to']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($dest['delivery_to']); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <div class="btn-group w-100">
                                <button type="submit" class="btn btn-primary">
                                    <i class="fas fa-filter"></i> Apply Filters
                                </button>
                                <a href="pending_deliveries.php" class="btn btn-secondary">
                                    <i class="fas fa-redo"></i> Reset
                                </a>
                            </div>
                        </div>
                    </div>
                </form>
            </div>

            <h4 class="mb-3">
                <i class="fas fa-clipboard-list"></i> Pending Items 
                <span class="badge badge-warning ml-2"><?php echo count($grouped_data); ?> items</span>
            </h4>

            <?php if (empty($grouped_data)): ?>
                <div class="empty-state">
                    <i class="fas fa-check-circle"></i>
                    <h4>No Pending Deliveries</h4>
                    <p>All sent items have been received back!</p>
                </div>
            <?php else: ?>
                <?php foreach ($grouped_data as $item): 
                    // Determine urgency based on days pending
                    $urgency_class = '';
                    $days_class = 'normal';
                    
                    if ($item['days_pending'] > 7) {
                        $urgency_class = 'urgent';
                        $days_class = 'danger';
                    } elseif ($item['days_pending'] > 3) {
                        $days_class = 'warning';
                    }
                ?>
                    <div class="pending-item <?php echo $urgency_class; ?>">
                        <div class="pending-item-header">
                            <div class="style-info">
                                <span class="style-number"><?php echo htmlspecialchars($item['style']); ?></span>
                                <span class="cut-badge">Cut #<?php echo htmlspecialchars($item['cut_num']); ?></span>
                            </div>
                            <span class="days-badge <?php echo $days_class; ?>">
                                <i class="fas fa-clock"></i> <?php echo $item['days_pending']; ?> days pending
                            </span>
                        </div>

                        <div class="parts-grid">
                            <?php foreach ($item['parts'] as $part): ?>
                                <div class="part-item">
                                    <div class="part-name"><?php echo htmlspecialchars($part['part']); ?></div>
                                    <div class="part-details">
                                        <div><strong>Type:</strong> <?php echo htmlspecialchars($part['type']); ?></div>
                                        <div><strong>Qty:</strong> <?php echo number_format($part['quantity']); ?> pcs</div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <div class="info-row">
                            <div class="info-item">
                                <i class="fas fa-file-invoice"></i>
                                <strong>Challan:</strong> <?php echo htmlspecialchars($item['challan_number']); ?>
                            </div>
                            <div class="info-item">
                                <i class="fas fa-calendar"></i>
                                <strong>Sent:</strong> <?php echo date('d-m-Y', strtotime($item['send_date'])); ?>
                            </div>
                            <div class="info-item">
                                <i class="fas fa-map-marker-alt"></i>
                                <strong>To:</strong> <?php echo htmlspecialchars($item['delivery_to']); ?>
                            </div>
                            <div class="info-item">
                                <i class="fas fa-shopping-bag"></i>
                                <strong>Bags:</strong> <?php echo $item['bag_qty']; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/js/bootstrap.min.js"></script>
</body>
</html>

<?php
mysqli_close($conn_challan);
?>