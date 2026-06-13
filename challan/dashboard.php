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
$user_department = $_SESSION['department'] ?? 'Management';

// If user is from Cutting or Printing department, redirect to their specific dashboard
if ($user_department == 'Cutting') {
    header("Location: cutting_dashboard.php");
    exit();
} elseif ($user_department == 'Printing') {
    header("Location: printing_dashboard.php");
    exit();
}

// Function to calculate time ago
function time_ago($datetime) {
    $time = strtotime($datetime);
    $now = time();
    $diff = $now - $time;
    
    if ($diff < 60) {
        return "just now";
    } elseif ($diff < 3600) {
        $minutes = floor($diff / 60);
        return $minutes . " min" . ($minutes > 1 ? "s" : "") . " ago";
    } elseif ($diff < 86400) {
        $hours = floor($diff / 3600);
        return $hours . " hour" . ($hours > 1 ? "s" : "") . " ago";
    } elseif ($diff < 2592000) {
        $days = floor($diff / 86400);
        return $days . " day" . ($days > 1 ? "s" : "") . " ago";
    } else {
        return date('d M Y', $time);
    }
}

// Mark notification as read
if (isset($_POST['mark_read'])) {
    $notif_id = mysqli_real_escape_string($conn_challan, $_POST['notification_id']);
    mysqli_query($conn_challan, "UPDATE notifications SET is_read = 1, read_at = NOW() WHERE notification_id = '$notif_id' AND user_id = '$user_id'");
    header("Location: dashboard.php");
    exit();
}

// Get unread notification count
$unread_query = "SELECT COUNT(*) as unread_count FROM notifications WHERE user_id = '$user_id' AND is_read = 0";
$unread_result = mysqli_query($conn_challan, $unread_query);
$unread_count = mysqli_fetch_assoc($unread_result)['unread_count'];

// Get recent notifications
$notif_query = "SELECT n.*, cm.challan_number 
                FROM notifications n
                LEFT JOIN challan_master cm ON n.challan_id = cm.challan_id
                WHERE n.user_id = '$user_id'
                ORDER BY n.created_at DESC
                LIMIT 10";
$notifications = mysqli_query($conn_challan, $notif_query);

// Get all pending challans (assigned to any user)
$pending_query = "SELECT cm.*, cw.current_step, cw.assigned_to_user_id, u.full_name as assigned_to_name
                  FROM challan_master cm
                  INNER JOIN challan_workflow cw ON cm.challan_id = cw.challan_id
                  LEFT JOIN users u ON cw.assigned_to_user_id = u.user_id
                  WHERE cw.current_step NOT IN ('Completed', 'Rejected')
                  ORDER BY cw.assigned_at DESC";
$pending_challans = mysqli_query($conn_challan, $pending_query);

// Get completed challans (last 10)
$completed_query = "SELECT cm.*, cw.current_step, cw.completed_at
                    FROM challan_master cm
                    INNER JOIN challan_workflow cw ON cm.challan_id = cw.challan_id
                    WHERE cw.current_step = 'Completed'
                    ORDER BY cw.completed_at DESC
                    LIMIT 10";
$completed_challans = mysqli_query($conn_challan, $completed_query);

// Get statistics
$stats = [];
$stats['total_challans'] = mysqli_fetch_assoc(mysqli_query($conn_challan, "SELECT COUNT(*) as count FROM challan_master"))['count'];
$stats['pending_approval'] = mysqli_fetch_assoc(mysqli_query($conn_challan, "SELECT COUNT(*) as count FROM challan_workflow WHERE current_step NOT IN ('Completed', 'Rejected')"))['count'];
$stats['completed_today'] = mysqli_fetch_assoc(mysqli_query($conn_challan, "SELECT COUNT(*) as count FROM challan_workflow WHERE current_step = 'Completed' AND DATE(completed_at) = CURDATE()"))['count'];
$stats['active_users'] = mysqli_fetch_assoc(mysqli_query($conn_challan, "SELECT COUNT(*) as count FROM users WHERE is_active = 1"))['count'];

// Get department-wise statistics
$dept_stats = [
    'cutting' => mysqli_fetch_assoc(mysqli_query($conn_challan, 
        "SELECT COUNT(*) as count FROM users WHERE role = 'Preparer'"))['count'],
    'printing' => mysqli_fetch_assoc(mysqli_query($conn_challan, 
        "SELECT COUNT(*) as count FROM users WHERE role = 'Receiver'"))['count'],
    'management' => mysqli_fetch_assoc(mysqli_query($conn_challan, 
        "SELECT COUNT(*) as count FROM users WHERE role IN ('Department_Head', 'Approver')"))['count'],
];

// Get monthly challan trend (last 6 months)
$monthly_trend = [];
$trend_query = "SELECT DATE_FORMAT(generated_at, '%Y-%m') as month, COUNT(*) as count 
                FROM challan_master 
                WHERE generated_at >= DATE_SUB(NOW(), INTERVAL 6 MONTH)
                GROUP BY DATE_FORMAT(generated_at, '%Y-%m')
                ORDER BY month ASC";
$trend_result = mysqli_query($conn_challan, $trend_query);
while ($row = mysqli_fetch_assoc($trend_result)) {
    $monthly_trend[] = $row;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Management Dashboard - Challan System</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            background-color: #f0f2f5;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            min-height: 100vh;
        }
        
        /* Navigation Bar - Management Theme */
        .navbar-custom {
            background: linear-gradient(135deg, #1a1a2e 0%, #16213e 100%);
            padding: 15px 0;
            box-shadow: 0 5px 20px rgba(0,0,0,0.1);
        }
        
        .navbar-brand {
            color: white !important;
            font-weight: 700;
            font-size: 1.5rem;
        }
        
        .navbar-text {
            color: white !important;
            margin-right: 20px;
        }
        
        .notification-badge {
            position: relative;
            display: inline-block;
        }
        
        .notification-badge .badge {
            position: absolute;
            top: -8px;
            right: -8px;
            background: #dc3545;
        }
        
        .btn-logout {
            background: rgba(255,255,255,0.2);
            border: 2px solid white;
            color: white;
            padding: 8px 20px;
            border-radius: 8px;
            font-weight: 600;
            transition: all 0.3s ease;
        }
        
        .btn-logout:hover {
            background: white;
            color: #1a1a2e;
            text-decoration: none;
            transform: translateY(-2px);
        }
        
        .main-container {
            max-width: 1400px;
            margin: 30px auto;
            padding: 0 20px;
        }
        
        /* Welcome Section */
        .welcome-section {
            background: linear-gradient(135deg, #1a1a2e 0%, #16213e 100%);
            color: white;
            padding: 30px;
            border-radius: 20px;
            margin-bottom: 30px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.1);
        }
        
        .welcome-text h2 {
            font-weight: 700;
            margin-bottom: 10px;
        }
        
        .welcome-text p {
            opacity: 0.9;
            margin: 0;
        }
        
        .role-badge {
            background: rgba(255,255,255,0.2);
            padding: 8px 16px;
            border-radius: 30px;
            font-size: 0.9rem;
        }
        
        /* Statistics Cards */
        .stats-row {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }
        
        .stat-card {
            background: white;
            border-radius: 20px;
            padding: 25px;
            box-shadow: 0 5px 20px rgba(0,0,0,0.08);
            transition: all 0.3s ease;
            position: relative;
            overflow: hidden;
            border-left: 5px solid;
        }
        
        .stat-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 15px 35px rgba(0,0,0,0.15);
        }
        
        .stat-card.primary { border-left-color: #4e73df; }
        .stat-card.warning { border-left-color: #f6c23e; }
        .stat-card.success { border-left-color: #1cc88a; }
        .stat-card.info { border-left-color: #36b9cc; }
        
        .stat-card h3 {
            font-size: 2rem;
            font-weight: 800;
            margin-bottom: 5px;
        }
        
        .stat-card.primary h3 { color: #4e73df; }
        .stat-card.warning h3 { color: #f6c23e; }
        .stat-card.success h3 { color: #1cc88a; }
        .stat-card.info h3 { color: #36b9cc; }
        
        .stat-card p {
            color: #6c757d;
            margin: 0;
            font-weight: 500;
        }
        
        .stat-card i {
            font-size: 3rem;
            opacity: 0.15;
            position: absolute;
            right: 20px;
            bottom: 20px;
        }
        
        /* Department Cards */
        .dept-card {
            background: white;
            border-radius: 20px;
            padding: 20px;
            text-align: center;
            transition: all 0.3s ease;
            cursor: pointer;
        }
        
        .dept-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 10px 30px rgba(0,0,0,0.15);
        }
        
        .dept-icon {
            width: 70px;
            height: 70px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 15px;
            font-size: 2rem;
            color: white;
        }
        
        .dept-icon.cutting { background: linear-gradient(135deg, #2c3e50, #27ae60); }
        .dept-icon.printing { background: linear-gradient(135deg, #e67e22, #d35400); }
        .dept-icon.management { background: linear-gradient(135deg, #1a1a2e, #4e73df); }
        
        .dept-card h5 { font-weight: 700; margin-bottom: 5px; }
        .dept-card p { color: #6c757d; font-size: 0.85rem; }
        .dept-count { font-size: 1.8rem; font-weight: 800; color: #333; }
        
        /* Content Cards */
        .content-card {
            background: white;
            border-radius: 20px;
            padding: 25px;
            margin-bottom: 30px;
            box-shadow: 0 5px 20px rgba(0,0,0,0.08);
            height: 100%;
        }
        
        .content-card h4 {
            font-weight: 700;
            margin-bottom: 20px;
            padding-bottom: 15px;
            border-bottom: 2px solid #f0f0f0;
            display: flex;
            align-items: center;
        }
        
        .content-card h4 i {
            margin-right: 10px;
            color: #4e73df;
        }
        
        /* Tables */
        .table-custom {
            font-size: 0.9rem;
        }
        
        .table-custom thead th {
            background: #f8f9fc;
            border-bottom: 2px solid #e3e6f0;
            font-weight: 700;
            color: #4e73df;
        }
        
        .status-badge {
            padding: 5px 12px;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 700;
            text-transform: uppercase;
        }
        
        .status-pending { background: #f6c23e; color: #fff; }
        .status-completed { background: #1cc88a; color: #fff; }
        .status-rejected { background: #e74a3b; color: #fff; }
        .status-progress { background: #36b9cc; color: #fff; }
        
        /* Scrollable content */
        .scrollable-content {
            max-height: 400px;
            overflow-y: auto;
        }
        
        .scrollable-content::-webkit-scrollbar {
            width: 5px;
        }
        
        .scrollable-content::-webkit-scrollbar-track {
            background: #f1f1f1;
            border-radius: 10px;
        }
        
        .scrollable-content::-webkit-scrollbar-thumb {
            background: #4e73df;
            border-radius: 10px;
        }
        
        /* Notification Items */
        .notification-item {
            padding: 15px;
            border-left: 3px solid #4e73df;
            background: #f8f9fa;
            margin-bottom: 12px;
            border-radius: 10px;
            transition: all 0.3s ease;
        }
        
        .notification-item:hover {
            background: #e9ecef;
            transform: translateX(5px);
        }
        
        .notification-item.unread {
            background: #e7f3ff;
            border-left-color: #1cc88a;
            font-weight: 600;
        }
        
        .challan-item {
            padding: 15px;
            background: #f8f9fa;
            margin-bottom: 10px;
            border-radius: 10px;
            border: 1px solid #e3e6f0;
            transition: all 0.3s ease;
        }
        
        .challan-item:hover {
            border-color: #4e73df;
            box-shadow: 0 3px 10px rgba(78, 115, 223, 0.2);
        }
        
        .empty-state {
            text-align: center;
            padding: 50px 20px;
            color: #6c757d;
        }
        
        .empty-state i {
            font-size: 3.5rem;
            margin-bottom: 15px;
            opacity: 0.5;
        }
        
        /* Quick Actions Grid */
        .quick-actions {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
            gap: 15px;
            margin-top: 20px;
        }
        
        .quick-action-btn {
            padding: 20px;
            border-radius: 15px;
            border: 2px solid #e3e6f0;
            background: white;
            text-align: center;
            transition: all 0.3s ease;
            text-decoration: none;
            color: #333;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
        }
        
        .quick-action-btn:hover {
            border-color: #4e73df;
            background: #4e73df;
            color: white;
            transform: translateY(-3px);
            text-decoration: none;
        }
        
        .quick-action-btn i {
            font-size: 2rem;
            margin-bottom: 10px;
        }
        
        /* Chart Container */
        .chart-container {
            position: relative;
            height: 250px;
        }
        
        @media (max-width: 768px) {
            .main-container {
                padding: 0 15px;
            }
            .stats-row {
                grid-template-columns: repeat(2, 1fr);
            }
            .quick-actions {
                grid-template-columns: repeat(2, 1fr);
            }
            .stat-card h3 {
                font-size: 1.5rem;
            }
        }
        
        @media (max-width: 480px) {
            .stats-row {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>
    <!-- Navigation -->
    <nav class="navbar navbar-expand-lg navbar-custom">
        <div class="container-fluid">
            <a class="navbar-brand" href="dashboard.php">
                <i class="fas fa-chart-line"></i> Challan Management
            </a>
            <button class="navbar-toggler" type="button" data-toggle="collapse" data-target="#navbarNav">
                <span class="navbar-toggler-icon text-white"><i class="fas fa-bars"></i></span>
            </button>
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav ml-auto align-items-center">
                    <li class="nav-item d-none d-md-block">
                        <span class="navbar-text">
                            <i class="fas fa-user-shield"></i> <?php echo $user_name; ?> (<?php echo $user_role; ?>)
                        </span>
                    </li>
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle text-white" href="#" id="notificationDropdown" role="button" data-toggle="dropdown">
                            <i class="fas fa-bell"></i>
                            <?php if ($unread_count > 0): ?>
                                <span class="badge badge-danger" style="position: relative; top: -8px; right: 5px;"><?php echo $unread_count; ?></span>
                            <?php endif; ?>
                        </a>
                        <div class="dropdown-menu dropdown-menu-right notification-dropdown" aria-labelledby="notificationDropdown" style="min-width: 320px;">
                            <h6 class="dropdown-header">Notifications (<?php echo $unread_count; ?> unread)</h6>
                            <?php 
                            $recent_notif_query = "SELECT n.*, cm.challan_number 
                                                  FROM notifications n
                                                  LEFT JOIN challan_master cm ON n.challan_id = cm.challan_id
                                                  WHERE n.user_id = '$user_id'
                                                  ORDER BY n.created_at DESC
                                                  LIMIT 5";
                            $recent_notifications = mysqli_query($conn_challan, $recent_notif_query);
                            
                            if (mysqli_num_rows($recent_notifications) > 0): 
                                while ($notif = mysqli_fetch_assoc($recent_notifications)):
                            ?>
                                <a class="dropdown-item notification-item-small <?php echo $notif['is_read'] ? '' : 'unread'; ?>" href="view_notification.php?id=<?php echo $notif['notification_id']; ?>">
                                    <div class="d-flex justify-content-between">
                                        <strong class="<?php echo $notif['is_read'] ? '' : 'text-primary'; ?>"><?php echo htmlspecialchars($notif['title']); ?></strong>
                                        <small class="text-muted"><?php echo time_ago($notif['created_at']); ?></small>
                                    </div>
                                    <small><?php echo htmlspecialchars(substr($notif['message'], 0, 60)); ?>...</small>
                                </a>
                                <div class="dropdown-divider"></div>
                            <?php endwhile; ?>
                            <a class="dropdown-item text-center text-primary" href="notifications.php">
                                <strong>View All Notifications</strong>
                            </a>
                            <?php else: ?>
                                <div class="dropdown-item text-center text-muted">
                                    No notifications
                                </div>
                            <?php endif; ?>
                        </div>
                    </li>
                    <li class="nav-item">
                        <a href="logout.php" class="btn btn-logout btn-sm ml-2">
                            <i class="fas fa-sign-out-alt"></i> <span class="d-none d-md-inline">Logout</span>
                        </a>
                    </li>
                </ul>
            </div>
        </div>
    </nav>

    <div class="main-container">
        <!-- Welcome Section -->
        <div class="welcome-section">
            <div class="row align-items-center">
                <div class="col-md-8">
                    <div class="welcome-text">
                        <h2><i class="fas fa-chart-line"></i> Welcome back, <?php echo $user_name; ?>!</h2>
                        <p>Management Dashboard - Overview of all department activities and challan status.</p>
                    </div>
                </div>
                <div class="col-md-4 text-right">
                    <div class="d-flex justify-content-end">
                        <span class="role-badge mr-2">
                            <i class="fas fa-user-tag"></i> <?php echo $user_role; ?>
                        </span>
                        <span class="role-badge">
                            <i class="fas fa-calendar-day"></i> <?php echo date('F d, Y'); ?>
                        </span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Statistics -->
        <div class="stats-row">
            <div class="stat-card primary">
                <i class="fas fa-file-invoice"></i>
                <h3><?php echo number_format($stats['total_challans']); ?></h3>
                <p>Total Challans Generated</p>
            </div>
            <div class="stat-card warning">
                <i class="fas fa-clock"></i>
                <h3><?php echo $stats['pending_approval']; ?></h3>
                <p>Pending Approvals</p>
            </div>
            <div class="stat-card success">
                <i class="fas fa-check-circle"></i>
                <h3><?php echo $stats['completed_today']; ?></h3>
                <p>Completed Today</p>
            </div>
            <div class="stat-card info">
                <i class="fas fa-users"></i>
                <h3><?php echo $stats['active_users']; ?></h3>
                <p>Active Users</p>
            </div>
        </div>

        <!-- Department Overview Cards -->
        <div class="row mb-4">
            <div class="col-md-4">
                <div class="dept-card" onclick="location.href='cutting_dashboard.php'">
                    <div class="dept-icon cutting">
                        <i class="fas fa-cut"></i>
                    </div>
                    <div class="dept-count"><?php echo $dept_stats['cutting']; ?></div>
                    <h5>Cutting Department</h5>
                    <p><i class="fas fa-users"></i> Active Users | <i class="fas fa-clipboard-list"></i> Prepares Challans</p>
                    <small class="text-muted">Click to view cutting dashboard →</small>
                </div>
            </div>
            <div class="col-md-4">
                <div class="dept-card" onclick="location.href='printing_dashboard.php'">
                    <div class="dept-icon printing">
                        <i class="fas fa-print"></i>
                    </div>
                    <div class="dept-count"><?php echo $dept_stats['printing']; ?></div>
                    <h5>Printing & Embroidery</h5>
                    <p><i class="fas fa-users"></i> Active Users | <i class="fas fa-tasks"></i> Receives & Returns</p>
                    <small class="text-muted">Click to view printing dashboard →</small>
                </div>
            </div>
            <div class="col-md-4">
                <div class="dept-card" onclick="location.href='workflow_tracker.php'">
                    <div class="dept-icon management">
                        <i class="fas fa-gavel"></i>
                    </div>
                    <div class="dept-count"><?php echo $dept_stats['management']; ?></div>
                    <h5>Management</h5>
                    <p><i class="fas fa-users"></i> Active Users | <i class="fas fa-check-double"></i> Approves Challans</p>
                    <small class="text-muted">Click to view workflow →</small>
                </div>
            </div>
        </div>

        <!-- Quick Actions -->
        <div class="row mb-4">
            <div class="col-12">
                <div class="content-card">
                    <h4><i class="fas fa-bolt"></i> Management Quick Actions</h4>
                    <div class="quick-actions">
                        <a href="workflow_tracker.php" class="quick-action-btn">
                            <i class="fas fa-project-diagram"></i>
                            <strong>Workflow Tracker</strong>
                        </a>
                        <a href="challan_management.php" class="quick-action-btn">
                            <i class="fas fa-file-invoice"></i>
                            <strong>All Challans</strong>
                        </a>
                        <a href="print_sentRpt.php" class="quick-action-btn">
                            <i class="fas fa-chart-bar"></i>
                            <strong>Sent Report</strong>
                        </a>
                        <a href="print_receive.php" class="quick-action-btn">
                            <i class="fas fa-inbox"></i>
                            <strong>Receive Report</strong>
                        </a>
                        <a href="assign_challan.php" class="quick-action-btn">
                            <i class="fas fa-user-check"></i>
                            <strong>Assign Challans</strong>
                        </a>
                        <a href="notifications.php" class="quick-action-btn">
                            <i class="fas fa-bell"></i>
                            <strong>Notifications</strong>
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <div class="row">
            <!-- Monthly Trend Chart -->
            <div class="col-lg-6 mb-4">
                <div class="content-card">
                    <h4><i class="fas fa-chart-line"></i> Monthly Challan Trend</h4>
                    <div class="chart-container">
                        <canvas id="trendChart"></canvas>
                    </div>
                </div>
            </div>

            <!-- Pending Approvals -->
            <div class="col-lg-6 mb-4">
                <div class="content-card">
                    <h4><i class="fas fa-clock"></i> Pending Approvals</h4>
                    <div class="scrollable-content">
                        <?php if (mysqli_num_rows($pending_challans) > 0): ?>
                            <?php while ($challan = mysqli_fetch_assoc($pending_challans)): ?>
                                <div class="challan-item">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <div>
                                            <strong><?php echo htmlspecialchars($challan['challan_number']); ?></strong>
                                            <br>
                                            <small class="text-muted">
                                                Style: <?php echo htmlspecialchars($challan['style']); ?> | 
                                                Buyer: <?php echo htmlspecialchars($challan['buyer']); ?>
                                            </small>
                                            <br>
                                            <small>
                                                <i class="fas fa-user"></i> Assigned to: 
                                                <?php echo htmlspecialchars($challan['assigned_to_name'] ?? 'Not assigned'); ?>
                                            </small>
                                        </div>
                                        <div class="text-right">
                                            <span class="status-badge status-pending">
                                                <?php echo str_replace('_', ' ', $challan['current_step']); ?>
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <div class="empty-state">
                                <i class="fas fa-check-circle"></i>
                                <p>No pending approvals</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="row">
            <!-- Recent Notifications -->
            <div class="col-lg-6 mb-4">
                <div class="content-card">
                    <h4><i class="fas fa-bell"></i> Recent Notifications</h4>
                    <div class="scrollable-content">
                        <?php if (mysqli_num_rows($notifications) > 0): ?>
                            <?php while ($notif = mysqli_fetch_assoc($notifications)): ?>
                                <div class="notification-item <?php echo $notif['is_read'] ? '' : 'unread'; ?>">
                                    <div class="d-flex justify-content-between align-items-start">
                                        <div style="flex: 1;">
                                            <strong><?php echo htmlspecialchars($notif['title']); ?></strong>
                                            <p class="mb-1 mt-1 small"><?php echo htmlspecialchars($notif['message']); ?></p>
                                            <small class="text-muted">
                                                <i class="fas fa-clock"></i> <?php echo time_ago($notif['created_at']); ?>
                                                <?php if ($notif['challan_number']): ?>
                                                    | Challan: <?php echo htmlspecialchars($notif['challan_number']); ?>
                                                <?php endif; ?>
                                            </small>
                                        </div>
                                        <?php if (!$notif['is_read']): ?>
                                            <form method="POST" class="ml-2">
                                                <input type="hidden" name="notification_id" value="<?php echo $notif['notification_id']; ?>">
                                                <button type="submit" name="mark_read" class="btn btn-sm btn-outline-primary" title="Mark as read">
                                                    <i class="fas fa-check"></i>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <div class="empty-state">
                                <i class="fas fa-bell-slash"></i>
                                <p>No notifications</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Recently Completed -->
            <div class="col-lg-6 mb-4">
                <div class="content-card">
                    <h4><i class="fas fa-check-circle"></i> Recently Completed</h4>
                    <div class="scrollable-content">
                        <?php if (mysqli_num_rows($completed_challans) > 0): ?>
                            <?php while ($challan = mysqli_fetch_assoc($completed_challans)): ?>
                                <div class="challan-item">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <div>
                                            <strong><?php echo htmlspecialchars($challan['challan_number']); ?></strong>
                                            <br>
                                            <small class="text-muted">
                                                Style: <?php echo htmlspecialchars($challan['style']); ?> | 
                                                Buyer: <?php echo htmlspecialchars($challan['buyer']); ?>
                                            </small>
                                        </div>
                                        <div class="text-right">
                                            <span class="status-badge status-completed">Completed</span>
                                            <br>
                                            <small class="text-muted">
                                                <?php echo date('d-m-Y', strtotime($challan['completed_at'])); ?>
                                            </small>
                                        </div>
                                    </div>
                                </div>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <div class="empty-state">
                                <i class="fas fa-history"></i>
                                <p>No completed challans yet</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/js/bootstrap.min.js"></script>
    <script>
        // Monthly Trend Chart
        const ctx = document.getElementById('trendChart').getContext('2d');
        const months = <?php echo json_encode(array_column($monthly_trend, 'month')); ?>;
        const counts = <?php echo json_encode(array_column($monthly_trend, 'count')); ?>;
        
        new Chart(ctx, {
            type: 'line',
            data: {
                labels: months,
                datasets: [{
                    label: 'Challans Generated',
                    data: counts,
                    borderColor: '#4e73df',
                    backgroundColor: 'rgba(78, 115, 223, 0.05)',
                    borderWidth: 3,
                    pointBackgroundColor: '#4e73df',
                    pointBorderColor: '#fff',
                    pointRadius: 5,
                    pointHoverRadius: 7,
                    fill: true,
                    tension: 0.3
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'top',
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: {
                            stepSize: 1
                        }
                    }
                }
            }
        });
        
        // Auto-scroll to notifications if URL has hash
        $(document).ready(function() {
            if (window.location.hash === '#notifications') {
                $('html, body').animate({
                    scrollTop: $('#notificationsSection').offset().top - 100
                }, 500);
            }
            
            // Auto-dismiss alerts after 5 seconds
            setTimeout(function() {
                $('.alert').alert('close');
            }, 5000);
        });
    </script>
</body>
</html>

<?php
// Close database connection
mysqli_close($conn_challan);
?>