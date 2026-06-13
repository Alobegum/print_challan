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

// Get unread notification count for navbar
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

// Get all tasks assigned to this user
$tasks_query = "SELECT cm.*, cw.current_step, cw.assigned_at,
                GROUP_CONCAT(DISTINCT cc.cut_num ORDER BY cc.cut_num SEPARATOR ', ') as cuts,
                (SELECT COUNT(*) FROM challan_signatures cs WHERE cs.challan_id = cm.challan_id) as signature_count
                FROM challan_master cm
                INNER JOIN challan_workflow cw ON cm.challan_id = cw.challan_id
                LEFT JOIN challan_cuts cc ON cm.challan_id = cc.challan_id
                WHERE cw.assigned_to_user_id = '$user_id' 
                AND cw.current_step NOT IN ('Completed', 'Rejected')
                GROUP BY cm.challan_id
                ORDER BY cw.assigned_at DESC";

$tasks_result = mysqli_query($conn_challan, $tasks_query);

// Get completed tasks for history
$completed_query = "SELECT cm.*, cw.current_step, cw.completed_at,
                    GROUP_CONCAT(DISTINCT cc.cut_num ORDER BY cc.cut_num SEPARATOR ', ') as cuts
                    FROM challan_master cm
                    INNER JOIN challan_workflow cw ON cm.challan_id = cw.challan_id
                    LEFT JOIN challan_cuts cc ON cm.challan_id = cc.challan_id
                    INNER JOIN challan_signatures cs ON cm.challan_id = cs.challan_id
                    WHERE cs.user_id = '$user_id'
                    AND cw.current_step IN ('Completed', 'Rejected')
                    GROUP BY cm.challan_id
                    ORDER BY cw.completed_at DESC
                    LIMIT 10";

$completed_result = mysqli_query($conn_challan, $completed_query);

// Count statistics
$pending_count = mysqli_num_rows($tasks_result);
$completed_count_query = mysqli_query($conn_challan, 
    "SELECT COUNT(DISTINCT cm.challan_id) as count 
     FROM challan_master cm
     INNER JOIN challan_signatures cs ON cm.challan_id = cs.challan_id
     WHERE cs.user_id = '$user_id'");
$completed_count = mysqli_fetch_assoc($completed_count_query)['count'];

// Get today's completed count
$today_completed = mysqli_fetch_assoc(mysqli_query($conn_challan, 
    "SELECT COUNT(DISTINCT cs.challan_id) as count 
     FROM challan_signatures cs
     WHERE cs.user_id = '$user_id' 
     AND DATE(cs.signed_at) = CURDATE()"))['count'];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Tasks - Challan Management</title>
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
        
        .navbar-custom .dropdown-menu {
            border: none;
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
        }
        
        .main-container {
            max-width: 1400px;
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
        
        .content-card {
            background: white;
            border-radius: 15px;
            padding: 30px;
            margin-bottom: 30px;
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
        }
        
        .stats-card {
            background: white;
            border-radius: 15px;
            padding: 25px;
            margin-bottom: 20px;
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
            transition: all 0.3s ease;
            height: 100%;
            position: relative;
            overflow: hidden;
        }
        
        .stats-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 10px 30px rgba(0,0,0,0.15);
        }
        
        .stats-card h3 {
            font-size: 2.5rem;
            font-weight: 700;
            margin-bottom: 5px;
        }
        
        .stats-card p {
            color: #6c757d;
            font-size: 1rem;
            margin: 0;
        }
        
        .stats-card i {
            font-size: 3rem;
            opacity: 0.2;
            position: absolute;
            right: 20px;
            bottom: 20px;
        }
        
        .stats-card-warning { border-left: 5px solid #ffc107; }
        .stats-card-warning h3 { color: #ffc107; }
        
        .stats-card-success { border-left: 5px solid #28a745; }
        .stats-card-success h3 { color: #28a745; }
        
        .stats-card-info { border-left: 5px solid #17a2b8; }
        .stats-card-info h3 { color: #17a2b8; }
        
        .task-card {
            background: #f8f9fa;
            border-left: 4px solid #667eea;
            border-radius: 8px;
            padding: 20px;
            margin-bottom: 15px;
            transition: all 0.3s ease;
        }
        
        .task-card:hover {
            box-shadow: 0 5px 15px rgba(102, 126, 234, 0.2);
            transform: translateX(5px);
        }
        
        .task-card.urgent {
            border-left-color: #dc3545;
            background: #fff5f5;
        }
        
        .task-header {
            display: flex;
            justify-content: between;
            align-items: center;
            margin-bottom: 15px;
        }
        
        .task-title {
            font-size: 1.2rem;
            font-weight: 600;
            color: #333;
        }
        
        .task-details {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 10px;
            margin-bottom: 15px;
        }
        
        .detail-item {
            display: flex;
            align-items: center;
        }
        
        .detail-label {
            font-weight: 600;
            color: #666;
            margin-right: 5px;
        }
        
        .detail-value {
            color: #333;
        }
        
        .status-badge {
            padding: 5px 12px;
            border-radius: 20px;
            font-size: 0.85rem;
            font-weight: 600;
        }
        
        .btn-sign {
            background: linear-gradient(135deg, #28a745 0%, #20c997 100%);
            border: none;
            color: white;
            padding: 10px 25px;
            border-radius: 8px;
            font-weight: 600;
            transition: all 0.3s ease;
        }
        
        .btn-sign:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(40, 167, 69, 0.3);
            color: white;
        }
        
        .btn-view {
            background: linear-gradient(135deg, #17a2b8 0%, #138496 100%);
            border: none;
            color: white;
            padding: 10px 25px;
            border-radius: 8px;
            font-weight: 600;
            transition: all 0.3s ease;
        }
        
        .btn-view:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(23, 162, 184, 0.3);
            color: white;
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
        
        .priority-indicator {
            width: 12px;
            height: 12px;
            border-radius: 50%;
            display: inline-block;
            margin-right: 5px;
        }
        
        .priority-high { background-color: #dc3545; }
        .priority-medium { background-color: #ffc107; }
        .priority-low { background-color: #28a745; }
        
        .tab-content {
            padding-top: 20px;
        }
        
        .nav-tabs .nav-link {
            color: #667eea;
            font-weight: 600;
        }
        
        .nav-tabs .nav-link.active {
            background-color: #667eea;
            color: white;
            border-color: #667eea;
        }
        
        @media (max-width: 768px) {
            .task-details {
                grid-template-columns: 1fr;
            }
            
            .task-header {
                flex-direction: column;
                align-items: flex-start;
            }
            
            .stats-card h3 {
                font-size: 2rem;
            }
        }
    </style>
</head>
<body>
    <!-- Navigation Bar -->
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
                        <a class="nav-link" href="my_tasks.php">
                            <i class="fas fa-tasks"></i> My Tasks
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="workflow_tracker.php">
                            <i class="fas fa-project-diagram"></i> Workflow
                        </a>
                    </li>
                    <li class="nav-item dropdown ml-2">
                        <a class="nav-link dropdown-toggle" href="#" id="notificationDropdown" role="button" data-toggle="dropdown">
                            <i class="fas fa-bell"></i>
                            <?php if ($unread_count > 0): ?>
                                <span class="badge badge-danger"><?php echo htmlspecialchars($unread_count); ?></span>
                            <?php endif; ?>
                        </a>
                        <div class="dropdown-menu dropdown-menu-right">
                            <a class="dropdown-item" href="notifications.php">
                                <i class="fas fa-bell"></i> Notifications 
                                <?php if ($unread_count > 0): ?>
                                    <span class="badge badge-danger"><?php echo htmlspecialchars($unread_count); ?></span>
                                <?php endif; ?>
                            </a>
                            <a class="dropdown-item" href="dashboard.php">
                                <i class="fas fa-tachometer-alt"></i> Dashboard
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
                    <h2><i class="fas fa-tasks"></i> My Tasks</h2>
                    <p class="text-muted mb-0">View and manage your assigned challans</p>
                </div>
                <a href="dashboard.php" class="btn btn-secondary">
                    <i class="fas fa-arrow-left"></i> Back to Dashboard
                </a>
            </div>
        </div>

        <!-- Statistics -->
        <div class="row mb-4">
            <div class="col-md-4">
                <div class="stats-card stats-card-warning">
                    <i class="fas fa-clipboard-list"></i>
                    <h3><?php echo $pending_count; ?></h3>
                    <p>Pending Tasks</p>
                </div>
            </div>
            <div class="col-md-4">
                <div class="stats-card stats-card-success">
                    <i class="fas fa-check-circle"></i>
                    <h3><?php echo $completed_count; ?></h3>
                    <p>Total Completed</p>
                </div>
            </div>
            <div class="col-md-4">
                <div class="stats-card stats-card-info">
                    <i class="fas fa-calendar-day"></i>
                    <h3><?php echo $today_completed; ?></h3>
                    <p>Completed Today</p>
                </div>
            </div>
        </div>

        <!-- Tasks Tabs -->
        <div class="content-card">
            <ul class="nav nav-tabs" id="myTab" role="tablist">
                <li class="nav-item">
                    <a class="nav-link active" id="pending-tab" data-toggle="tab" href="#pending" role="tab">
                        <i class="fas fa-hourglass-half"></i> Pending Tasks (<?php echo $pending_count; ?>)
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" id="completed-tab" data-toggle="tab" href="#completed" role="tab">
                        <i class="fas fa-check-circle"></i> Completed
                    </a>
                </li>
            </ul>

            <div class="tab-content" id="myTabContent">
                <!-- Pending Tasks Tab -->
                <div class="tab-pane fade show active" id="pending" role="tabpanel">
                    <?php if (mysqli_num_rows($tasks_result) > 0): ?>
                        <?php 
                        mysqli_data_seek($tasks_result, 0); // Reset pointer
                        while ($task = mysqli_fetch_assoc($tasks_result)): 
                            // Calculate priority based on assigned date
                            $assigned_time = strtotime($task['assigned_at']);
                            $hours_since_assigned = (time() - $assigned_time) / 3600;
                            
                            $priority_class = 'priority-low';
                            $priority_text = 'Normal';
                            $is_urgent = false;
                            
                            if ($hours_since_assigned > 48) {
                                $priority_class = 'priority-high';
                                $priority_text = 'Urgent';
                                $is_urgent = true;
                            } elseif ($hours_since_assigned > 24) {
                                $priority_class = 'priority-medium';
                                $priority_text = 'Medium';
                            }
                        ?>
                        <div class="task-card <?php echo $is_urgent ? 'urgent' : ''; ?>">
                            <div class="task-header">
                                <div style="flex: 1;">
                                    <span class="priority-indicator <?php echo $priority_class; ?>"></span>
                                    <span class="task-title"><?php echo htmlspecialchars($task['challan_number']); ?></span>
                                    <span class="badge badge-warning ml-2"><?php echo $priority_text; ?></span>
                                </div>
                                <div>
                                    <span class="status-badge bg-info text-white">
                                        <?php echo str_replace('_', ' ', $task['current_step']); ?>
                                    </span>
                                </div>
                            </div>
                            
                            <div class="task-details">
                                <div class="detail-item">
                                    <span class="detail-label"><i class="fas fa-tag"></i> Style:</span>
                                    <span class="detail-value"><?php echo htmlspecialchars($task['style']); ?></span>
                                </div>
                                <div class="detail-item">
                                    <span class="detail-label"><i class="fas fa-user"></i> Buyer:</span>
                                    <span class="detail-value"><?php echo htmlspecialchars($task['buyer']); ?></span>
                                </div>
                                <div class="detail-item">
                                    <span class="detail-label"><i class="fas fa-palette"></i> Color:</span>
                                    <span class="detail-value"><?php echo htmlspecialchars($task['color']); ?></span>
                                </div>
                                <div class="detail-item">
                                    <span class="detail-label"><i class="fas fa-cut"></i> Cuts:</span>
                                    <span class="detail-value"><?php echo htmlspecialchars($task['cuts']); ?></span>
                                </div>
                                <div class="detail-item">
                                    <span class="detail-label"><i class="fas fa-truck"></i> Delivery:</span>
                                    <span class="detail-value"><?php echo htmlspecialchars($task['delivery_to']); ?></span>
                                </div>
                                <div class="detail-item">
                                    <span class="detail-label"><i class="fas fa-clock"></i> Assigned:</span>
                                    <span class="detail-value"><?php echo date('d-m-Y H:i', strtotime($task['assigned_at'])); ?></span>
                                </div>
                            </div>
                            
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <small class="text-muted">
                                        <i class="fas fa-signature"></i> Signatures: <?php echo $task['signature_count']; ?>/4
                                    </small>
                                </div>
                                <div>
                                    <a href="challan_invoice.php?view=<?php echo urlencode($task['challan_number']); ?>" 
                                       target="_blank" 
                                       class="btn btn-view btn-sm mr-2">
                                        <i class="fas fa-eye"></i> View Challan
                                    </a>
                                    <a href="sign_challan.php?id=<?php echo $task['challan_id']; ?>" 
                                       class="btn btn-sign btn-sm">
                                        <i class="fas fa-signature"></i> Sign Now
                                    </a>
                                </div>
                            </div>
                        </div>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <div class="empty-state">
                            <i class="fas fa-clipboard-check"></i>
                            <h4>No Pending Tasks</h4>
                            <p>You don't have any challans assigned to you at the moment.</p>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Completed Tasks Tab -->
                <div class="tab-pane fade" id="completed" role="tabpanel">
                    <?php if (mysqli_num_rows($completed_result) > 0): ?>
                        <?php while ($task = mysqli_fetch_assoc($completed_result)): ?>
                        <div class="task-card" style="border-left-color: #28a745;">
                            <div class="task-header">
                                <div style="flex: 1;">
                                    <span class="task-title"><?php echo htmlspecialchars($task['challan_number']); ?></span>
                                </div>
                                <div>
                                    <?php if ($task['current_step'] == 'Completed'): ?>
                                        <span class="status-badge bg-success text-white">
                                            <i class="fas fa-check"></i> Completed
                                        </span>
                                    <?php else: ?>
                                        <span class="status-badge bg-danger text-white">
                                            <i class="fas fa-times"></i> Rejected
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            
                            <div class="task-details">
                                <div class="detail-item">
                                    <span class="detail-label"><i class="fas fa-tag"></i> Style:</span>
                                    <span class="detail-value"><?php echo htmlspecialchars($task['style']); ?></span>
                                </div>
                                <div class="detail-item">
                                    <span class="detail-label"><i class="fas fa-user"></i> Buyer:</span>
                                    <span class="detail-value"><?php echo htmlspecialchars($task['buyer']); ?></span>
                                </div>
                                <div class="detail-item">
                                    <span class="detail-label"><i class="fas fa-palette"></i> Color:</span>
                                    <span class="detail-value"><?php echo htmlspecialchars($task['color']); ?></span>
                                </div>
                                <div class="detail-item">
                                    <span class="detail-label"><i class="fas fa-cut"></i> Cuts:</span>
                                    <span class="detail-value"><?php echo htmlspecialchars($task['cuts']); ?></span>
                                </div>
                                <div class="detail-item">
                                    <span class="detail-label"><i class="fas fa-clock"></i> Completed:</span>
                                    <span class="detail-value"><?php echo date('d-m-Y H:i', strtotime($task['completed_at'])); ?></span>
                                </div>
                            </div>
                            
                            <div class="text-right">
                                <a href="challan_invoice.php?view=<?php echo urlencode($task['challan_number']); ?>" 
                                   target="_blank" 
                                   class="btn btn-view btn-sm">
                                    <i class="fas fa-eye"></i> View Challan
                                </a>
                            </div>
                        </div>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <div class="empty-state">
                            <i class="fas fa-history"></i>
                            <h4>No Completed Tasks</h4>
                            <p>You haven't completed any tasks yet.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/js/bootstrap.min.js"></script>
</body>
</html>

<?php
// Close database connection
mysqli_close($conn_challan);
?>