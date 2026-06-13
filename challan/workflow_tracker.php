<?php
session_start();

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

// Get all challans with workflow status
$query = "SELECT * FROM v_challan_workflow_status ORDER BY challan_date DESC";
$challans_result = mysqli_query($conn_challan, $query);

if (!$challans_result) {
    die("Error in query: " . mysqli_error($conn_challan));
}

// Use prepared statement for notification query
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
    <title>Workflow Tracker - Challan Management</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <style>
        body {
            background-color: #f5f5f5;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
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
        
        .content-card {
            background: white;
            border-radius: 15px;
            padding: 30px;
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
        }
        
        .workflow-timeline {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 15px;
            background: #f8f9fa;
            border-radius: 10px;
        }
        
        .workflow-step {
            flex: 1;
            text-align: center;
            position: relative;
        }
        
        .workflow-step:not(:last-child)::after {
            content: '';
            position: absolute;
            top: 20px;
            right: -50%;
            width: 100%;
            height: 3px;
            background: #dee2e6;
            z-index: 0;
        }
        
        .workflow-step.completed:not(:last-child)::after {
            background: #28a745;
        }
        
        .workflow-step.active:not(:last-child)::after {
            background: linear-gradient(to right, #28a745 0%, #dee2e6 100%);
        }
        
        .step-icon {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: #dee2e6;
            color: white;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            position: relative;
            z-index: 1;
            font-size: 1.2rem;
        }
        
        .workflow-step.completed .step-icon {
            background: #28a745;
        }
        
        .workflow-step.active .step-icon {
            background: #ffc107;
            animation: pulse 2s infinite;
        }
        
        .workflow-step.rejected .step-icon {
            background: #dc3545;
        }
        
        @keyframes pulse {
            0%, 100% { transform: scale(1); }
            50% { transform: scale(1.1); }
        }
        
        .step-label {
            margin-top: 10px;
            font-size: 0.85rem;
            font-weight: 600;
        }
        
        .table-custom {
            font-size: 0.9rem;
        }
        
        .table-custom th {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            font-weight: 600;
        }
        
        .status-badge {
            padding: 5px 12px;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
        }
        
        .filter-section {
            background: #f8f9fa;
            padding: 20px;
            border-radius: 10px;
            margin-bottom: 20px;
        }
        
        /* Navbar styles */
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
        <div class="page-header">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <h2><i class="fas fa-project-diagram"></i> Workflow Tracker</h2>
                    <p class="text-muted mb-0">Track challan approval workflows in real-time</p>
                </div>
                <a href="dashboard.php" class="btn btn-secondary">
                    <i class="fas fa-arrow-left"></i> Back to Dashboard
                </a>
            </div>
        </div>

        <div class="content-card">
            <!-- Filters -->
            <div class="filter-section">
                <div class="row">
                    <div class="col-md-3">
                        <input type="text" class="form-control" id="searchChallan" placeholder="Search challan number...">
                    </div>
                    <div class="col-md-3">
                        <select class="form-control" id="filterStatus">
                            <option value="">All Statuses</option>
                            <option value="Prepared">Prepared</option>
                            <option value="Awaiting_Receiver">Awaiting Receiver</option>
                            <option value="Awaiting_DeptHead">Awaiting Dept. Head</option>
                            <option value="Awaiting_Approver">Awaiting Approver</option>
                            <option value="Completed">Completed</option>
                            <option value="Rejected">Rejected</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <input type="text" class="form-control" id="searchStyle" placeholder="Search style...">
                    </div>
                    <div class="col-md-3">
                        <button class="btn btn-primary btn-block" onclick="applyFilters()">
                            <i class="fas fa-filter"></i> Apply Filters
                        </button>
                    </div>
                </div>
            </div>

            <!-- Challans Table -->
            <div class="table-responsive">
                <table class="table table-hover table-custom">
                    <thead>
                        <tr>
                            <th>Challan Number</th>
                            <th>Date</th>
                            <th>Style</th>
                            <th>Buyer</th>
                            <th>Workflow Status</th>
                            <th>Current Step</th>
                            <th>Assigned To</th>
                            <th>Signatures</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody id="challanTableBody">
                        <?php 
                        $modals_content = ''; // Store modals HTML
                        
                        if (mysqli_num_rows($challans_result) > 0):
                            while ($challan = mysqli_fetch_assoc($challans_result)): 
                        ?>
                            <tr class="challan-row" 
                                data-challan="<?php echo htmlspecialchars(strtolower($challan['challan_number'])); ?>"
                                data-style="<?php echo htmlspecialchars(strtolower($challan['style'])); ?>"
                                data-status="<?php echo htmlspecialchars($challan['current_step']); ?>">
                                <td>
                                    <strong><?php echo htmlspecialchars($challan['challan_number']); ?></strong>
                                </td>
                                <td><?php echo htmlspecialchars(date('d-m-Y', strtotime($challan['challan_date']))); ?></td>
                                <td><?php echo htmlspecialchars($challan['style']); ?></td>
                                <td><?php echo htmlspecialchars($challan['buyer']); ?></td>
                                <td>
                                    <?php
                                    $status_class = 'secondary';
                                    if ($challan['workflow_status'] == 'Approved') $status_class = 'success';
                                    elseif ($challan['workflow_status'] == 'Rejected') $status_class = 'danger';
                                    elseif ($challan['workflow_status'] == 'Pending_Approval') $status_class = 'warning';
                                    ?>
                                    <span class="status-badge bg-<?php echo $status_class; ?> text-white">
                                        <?php echo htmlspecialchars(str_replace('_', ' ', $challan['workflow_status'])); ?>
                                    </span>
                                </td>
                                <td>
                                    <?php
                                    $step_class = 'secondary';
                                    if ($challan['current_step'] == 'Completed') $step_class = 'success';
                                    elseif ($challan['current_step'] == 'Rejected') $step_class = 'danger';
                                    else $step_class = 'warning';
                                    ?>
                                    <span class="status-badge bg-<?php echo $step_class; ?> text-white">
                                        <?php echo htmlspecialchars(str_replace('_', ' ', $challan['current_step'])); ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($challan['assigned_to_name']): ?>
                                        <small>
                                            <?php echo htmlspecialchars($challan['assigned_to_name']); ?><br>
                                            <span class="text-muted"><?php echo htmlspecialchars(str_replace('_', ' ', $challan['assigned_to_role'])); ?></span>
                                        </small>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge badge-info"><?php echo htmlspecialchars($challan['signatures_count']); ?>/4</span>
                                </td>
                                <td>
                                    <button class="btn btn-sm btn-info" data-toggle="modal" data-target="#workflowModal<?php echo htmlspecialchars($challan['challan_id']); ?>">
                                        <i class="fas fa-eye"></i> View
                                    </button>
                                    <a href="challan_invoice.php?view=<?php echo urlencode($challan['challan_number']); ?>" target="_blank" class="btn btn-sm btn-primary">
                                        <i class="fas fa-file-pdf"></i>
                                    </a>
                                </td>
                            </tr>
                        <?php 
                        // Build modal content for later output
                        ob_start();
                        ?>
                            <!-- Workflow Modal -->
                            <div class="modal fade" id="workflowModal<?php echo htmlspecialchars($challan['challan_id']); ?>" tabindex="-1">
                                <div class="modal-dialog modal-lg">
                                    <div class="modal-content">
                                        <div class="modal-header">
                                            <h5 class="modal-title">
                                                Workflow: <?php echo htmlspecialchars($challan['challan_number']); ?>
                                            </h5>
                                            <button type="button" class="close" data-dismiss="modal">&times;</button>
                                        </div>
                                        <div class="modal-body">
                                            <?php
                                            // Get workflow history - use prepared statement
                                            $history_data = [];
                                            $completed_steps = [];
                                            
                                            if ($stmt = mysqli_prepare($conn_challan, 
                                                "SELECT wh.*, u.full_name, u.role 
                                                 FROM workflow_history wh 
                                                 INNER JOIN users u ON wh.user_id = u.user_id 
                                                 WHERE wh.challan_id = ? 
                                                 ORDER BY wh.created_at")) {
                                                
                                                mysqli_stmt_bind_param($stmt, "i", $challan['challan_id']);
                                                mysqli_stmt_execute($stmt);
                                                $history = mysqli_stmt_get_result($stmt);
                                                
                                                if ($history && mysqli_num_rows($history) > 0) {
                                                    while ($h = mysqli_fetch_assoc($history)) {
                                                        $history_data[] = $h;
                                                        if ($h['action'] == 'Signed') {
                                                            $completed_steps[] = $h['from_step'];
                                                        }
                                                    }
                                                }
                                                mysqli_stmt_close($stmt);
                                            }
                                            ?>
                                            
                                            <!-- Workflow Timeline -->
                                            <div class="workflow-timeline mb-4">
                                                <div class="workflow-step <?php echo in_array('Prepared', $completed_steps) || $challan['current_step'] != 'Prepared' ? 'completed' : ($challan['current_step'] == 'Prepared' ? 'active' : ''); ?>">
                                                    <div class="step-icon"><i class="fas fa-edit"></i></div>
                                                    <div class="step-label">Prepared</div>
                                                </div>
                                                <div class="workflow-step <?php echo in_array('Awaiting_Receiver', $completed_steps) ? 'completed' : ($challan['current_step'] == 'Awaiting_Receiver' ? 'active' : ''); ?>">
                                                    <div class="step-icon"><i class="fas fa-user-check"></i></div>
                                                    <div class="step-label">Receiver</div>
                                                </div>
                                                <div class="workflow-step <?php echo in_array('Awaiting_DeptHead', $completed_steps) ? 'completed' : ($challan['current_step'] == 'Awaiting_DeptHead' ? 'active' : ''); ?>">
                                                    <div class="step-icon"><i class="fas fa-user-tie"></i></div>
                                                    <div class="step-label">Dept. Head</div>
                                                </div>
                                                <div class="workflow-step <?php echo in_array('Awaiting_Approver', $completed_steps) || $challan['current_step'] == 'Completed' ? 'completed' : ($challan['current_step'] == 'Awaiting_Approver' ? 'active' : ($challan['current_step'] == 'Rejected' ? 'rejected' : '')); ?>">
                                                    <div class="step-icon">
                                                        <i class="fas fa-<?php echo $challan['current_step'] == 'Rejected' ? 'times' : 'check-double'; ?>"></i>
                                                    </div>
                                                    <div class="step-label">
                                                        <?php echo $challan['current_step'] == 'Rejected' ? 'Rejected' : 'Approver'; ?>
                                                    </div>
                                                </div>
                                            </div>

                                            <!-- History Table -->
                                            <h6><strong>History:</strong></h6>
                                            <?php if (!empty($history_data)): ?>
                                                <table class="table table-sm">
                                                    <thead>
                                                        <tr>
                                                            <th>Date/Time</th>
                                                            <th>User</th>
                                                            <th>Action</th>
                                                            <th>Comments</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        <?php foreach ($history_data as $h): ?>
                                                            <tr>
                                                                <td><?php echo htmlspecialchars(date('d-m-Y H:i', strtotime($h['created_at']))); ?></td>
                                                                <td>
                                                                    <?php echo htmlspecialchars($h['full_name']); ?><br>
                                                                    <small class="text-muted"><?php echo htmlspecialchars(str_replace('_', ' ', $h['role'])); ?></small>
                                                                </td>
                                                                <td>
                                                                    <span class="badge badge-info"><?php echo htmlspecialchars($h['action']); ?></span>
                                                                    <?php if ($h['to_step']): ?>
                                                                        <br><small class="text-muted">→ <?php echo htmlspecialchars(str_replace('_', ' ', $h['to_step'])); ?></small>
                                                                    <?php endif; ?>
                                                                </td>
                                                                <td><?php echo htmlspecialchars($h['comments'] ?: '-'); ?></td>
                                                            </tr>
                                                        <?php endforeach; ?>
                                                    </tbody>
                                                </table>
                                            <?php else: ?>
                                                <div class="alert alert-info">
                                                    <i class="fas fa-info-circle"></i> No workflow history found for this challan.
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                        <div class="modal-footer">
                                            <button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php
                        $modals_content .= ob_get_clean();
                        endwhile;
                        else: 
                        ?>
                            <tr>
                                <td colspan="9" class="text-center text-muted py-4">
                                    <i class="fas fa-inbox fa-2x mb-3"></i><br>
                                    No challans found in the workflow system.
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Output all modals at the end of the body -->
    <?php echo $modals_content; ?>

    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/js/bootstrap.min.js"></script>
    <script>
        function applyFilters() {
            const searchChallan = document.getElementById('searchChallan').value.toLowerCase();
            const searchStyle = document.getElementById('searchStyle').value.toLowerCase();
            const filterStatus = document.getElementById('filterStatus').value;
            
            const rows = document.querySelectorAll('.challan-row');
            
            rows.forEach(row => {
                const challan = row.getAttribute('data-challan');
                const style = row.getAttribute('data-style');
                const status = row.getAttribute('data-status');
                
                let show = true;
                
                if (searchChallan && !challan.includes(searchChallan)) show = false;
                if (searchStyle && !style.includes(searchStyle)) show = false;
                if (filterStatus && status !== filterStatus) show = false;
                
                row.style.display = show ? '' : 'none';
            });
        }
        
        // Real-time search
        document.getElementById('searchChallan').addEventListener('keyup', applyFilters);
        document.getElementById('searchStyle').addEventListener('keyup', applyFilters);
        document.getElementById('filterStatus').addEventListener('change', applyFilters);
    </script>
</body>
</html>

<?php
// Close database connection
mysqli_close($conn_challan);
?>