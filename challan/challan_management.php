<?php
// Start session and check authentication
session_start();

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

// Database connection
$conn_challan = mysqli_connect("localhost", "root", "", "challan_tracking_db");

if (!$conn_challan) {
    die("Connection failed: " . mysqli_connect_error());
}

// Get user info
$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'] ?? '';
$user_name = $_SESSION['full_name'] ?? 'User';

$message = '';
$messageType = 'success';

// Handle delete request
if (isset($_GET['delete'])) {
    $challan_id = mysqli_real_escape_string($conn_challan, $_GET['delete']);
    
    mysqli_begin_transaction($conn_challan);
    
    try {
        // Get challan number before deletion for confirmation message
        $get_challan_query = "SELECT challan_number FROM challan_master WHERE challan_id = '$challan_id'";
        $challan_result = mysqli_query($conn_challan, $get_challan_query);
        $challan_data = mysqli_fetch_assoc($challan_result);
        $challan_number = $challan_data['challan_number'];
        
        // Delete from all related tables
        // First, delete from cut_send_history
        $delete_history = "DELETE FROM cut_send_history WHERE challan_id = '$challan_id'";
        mysqli_query($conn_challan, $delete_history);
        
        // Delete from challan_items
        $delete_items = "DELETE FROM challan_items WHERE challan_id = '$challan_id'";
        mysqli_query($conn_challan, $delete_items);
        
        // Delete from challan_cuts
        $delete_cuts = "DELETE FROM challan_cuts WHERE challan_id = '$challan_id'";
        mysqli_query($conn_challan, $delete_cuts);
        
        // Finally delete from challan_master
        $delete_master = "DELETE FROM challan_master WHERE challan_id = '$challan_id'";
        mysqli_query($conn_challan, $delete_master);
        
        mysqli_commit($conn_challan);
        
        $message = "Challan #$challan_number has been deleted successfully!";
        $messageType = 'success';
        
    } catch (Exception $e) {
        mysqli_rollback($conn_challan);
        $message = "Error deleting challan: " . $e->getMessage();
        $messageType = 'danger';
    }
}

// Fetch all challans - CORRECTED QUERY
$query = "SELECT 
            cm.challan_id as id,
            cm.challan_number,
            cm.challan_date,
            cm.style,
            cm.buyer,
            cm.color,
            cm.item,
            cm.delivery_to,
            cm.total_quantity,
            cm.unit_type,
            cm.status,
            DATE_FORMAT(cm.generated_at, '%d-%m-%Y %H:%i') as generated_at,
            GROUP_CONCAT(DISTINCT cc.cut_num ORDER BY cc.cut_num SEPARATOR ', ') as cuts
          FROM challan_master cm
          LEFT JOIN challan_cuts cc ON cm.challan_id = cc.challan_id
          GROUP BY cm.challan_id
          ORDER BY cm.generated_at DESC";
          
$result = mysqli_query($conn_challan, $query);
$challans = [];

if ($result && mysqli_num_rows($result) > 0) {
    while ($row = mysqli_fetch_assoc($result)) {
        $challans[] = $row;
    }
}

// Get unread notifications count - use prepared statement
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
    <title>Challan Management - View & Delete</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            min-height: 100vh;
            padding-top: 70px; /* Added for fixed navbar */
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        }

        /* Navigation Bar */
        .navbar-custom {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            z-index: 1000;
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
            margin: 0 auto;
            min-height: calc(100vh - 90px);
            display: flex;
            flex-direction: column;
            padding: 20px;
        }

        .page-header {
            background: white;
            border-radius: 15px;
            padding: 30px;
            margin-bottom: 30px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.2);
        }

        .page-header h1 {
            color: #667eea;
            font-weight: 700;
            margin-bottom: 10px;
            font-size: 2.5rem;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .page-header p {
            color: #6c757d;
            font-size: 1.1rem;
        }

        .content-card {
            background: white;
            border-radius: 15px;
            padding: 35px;
            margin-bottom: 30px;
            flex: 1;
            box-shadow: 0 10px 30px rgba(0,0,0,0.2);
        }

        .content-card h3 {
            color: #333;
            font-weight: 600;
            margin-bottom: 25px;
            display: flex;
            align-items: center;
            padding-bottom: 15px;
            border-bottom: 2px solid #f0f0f0;
        }

        .content-card h3 i {
            margin-right: 10px;
            color: #667eea;
        }

        .table-responsive {
            margin-top: 20px;
        }

        .table-custom {
            border-collapse: separate;
            border-spacing: 0;
            border-radius: 12px;
            overflow: hidden;
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
        }

        .table-custom thead {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
        }

        .table-custom thead th {
            border: none;
            padding: 15px;
            font-weight: 600;
            text-transform: uppercase;
            font-size: 0.9rem;
            letter-spacing: 0.5px;
        }

        .table-custom tbody tr {
            transition: all 0.3s ease;
        }

        .table-custom tbody tr:hover {
            background-color: rgba(102, 126, 234, 0.05);
            transform: translateY(-1px);
        }

        .table-custom tbody td {
            padding: 15px;
            border-bottom: 1px solid #f0f0f0;
            vertical-align: middle;
        }

        .challan-number {
            font-weight: 600;
            color: #667eea;
            font-size: 1.05rem;
        }

        .status-badge {
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
            text-transform: uppercase;
        }

        .status-sent {
            background-color: #d4edda;
            color: #155724;
        }

        .status-pending {
            background-color: #fff3cd;
            color: #856404;
        }

        .status-received {
            background-color: #d1ecf1;
            color: #0c5460;
        }

        .action-buttons {
            display: flex;
            gap: 8px;
        }

        .btn-view {
            background: linear-gradient(135deg, #28a745 0%, #20c997 100%);
            border: none;
            color: white;
            padding: 6px 12px;
            border-radius: 6px;
            font-size: 0.85rem;
            font-weight: 600;
            transition: all 0.3s ease;
            display: flex;
            align-items: center;
            gap: 5px;
            text-decoration: none;
        }

        .btn-view:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(40, 167, 69, 0.3);
            color: white;
            text-decoration: none;
        }

        .btn-delete {
            background: linear-gradient(135deg, #dc3545 0%, #c82333 100%);
            border: none;
            color: white;
            padding: 6px 12px;
            border-radius: 6px;
            font-size: 0.85rem;
            font-weight: 600;
            transition: all 0.3s ease;
            display: flex;
            align-items: center;
            gap: 5px;
        }

        .btn-delete:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(220, 53, 69, 0.3);
        }

        .btn-print {
            background: linear-gradient(135deg, #17a2b8 0%, #138496 100%);
            border: none;
            color: white;
            padding: 6px 12px;
            border-radius: 6px;
            font-size: 0.85rem;
            font-weight: 600;
            transition: all 0.3s ease;
            display: flex;
            align-items: center;
            gap: 5px;
            text-decoration: none;
        }

        .btn-print:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(23, 162, 184, 0.3);
            color: white;
            text-decoration: none;
        }

        .alert-custom {
            border-radius: 12px;
            border: none;
            padding: 20px;
            font-size: 1.05rem;
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
            margin-bottom: 25px;
        }

        .empty-state {
            text-align: center;
            padding: 60px 20px;
            color: #6c757d;
        }

        .empty-state i {
            font-size: 4rem;
            color: #dee2e6;
            margin-bottom: 20px;
        }

        .empty-state h4 {
            font-size: 1.5rem;
            margin-bottom: 10px;
            color: #6c757d;
        }

        .empty-state p {
            font-size: 1.1rem;
            margin-bottom: 30px;
        }

        .btn-generate-new {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            border: none;
            color: white;
            padding: 12px 30px;
            border-radius: 10px;
            font-size: 1rem;
            font-weight: 600;
            transition: all 0.3s ease;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }

        .btn-generate-new:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(102, 126, 234, 0.4);
            color: white;
            text-decoration: none;
        }

        .back-button {
            background: #6c757d;
            border: none;
            color: white;
            padding: 10px 25px;
            border-radius: 10px;
            font-size: 0.95rem;
            font-weight: 600;
            transition: all 0.3s ease;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }

        .back-button:hover {
            background: #5a6268;
            color: white;
            text-decoration: none;
        }

        .modal-content {
            border-radius: 15px;
            border: none;
            box-shadow: 0 10px 30px rgba(0,0,0,0.2);
        }

        .modal-header {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border-radius: 15px 15px 0 0;
            border: none;
        }

        .modal-header .close {
            color: white;
            opacity: 0.8;
        }

        .modal-header .close:hover {
            opacity: 1;
        }

        @media (max-width: 768px) {
            body {
                padding-top: 60px;
            }
            
            .page-header h1 {
                font-size: 1.8rem;
                flex-direction: column;
                align-items: flex-start;
                gap: 15px;
            }
            
            .table-custom thead {
                display: none;
            }
            
            .table-custom tbody tr {
                display: block;
                margin-bottom: 20px;
                border: 1px solid #f0f0f0;
                border-radius: 10px;
                padding: 15px;
            }
            
            .table-custom tbody td {
                display: block;
                text-align: right;
                padding: 10px 15px;
                border-bottom: 1px solid #f8f9fa;
            }
            
            .table-custom tbody td:before {
                content: attr(data-label);
                float: left;
                font-weight: 600;
                color: #667eea;
            }
            
            .action-buttons {
                justify-content: center;
                flex-wrap: wrap;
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
                <ul class="navbar-nav mr-auto">
                    <li class="nav-item">
                        <a class="nav-link" href="dashboard.php">
                            <i class="fas fa-tachometer-alt"></i> Dashboard
                        </a>
                    </li>
                    <li class="nav-item active">
                        <a class="nav-link" href="challan_management.php">
                            <i class="fas fa-file-invoice"></i> Challans
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="workflow_tracker.php">
                            <i class="fas fa-project-diagram"></i> Workflow
                        </a>
                    </li>
                </ul>
                
                <ul class="navbar-nav ml-auto">
                    <li class="nav-item dropdown">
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
            <h1>
                <span>
                    <i class="fas fa-file-invoice"></i> Challan Management
                </span>
                <div>
                    <a href="challan_ui.php" class="btn-generate-new">
                        <i class="fas fa-plus-circle"></i> Generate New
                    </a>
                    <a href="dashboard.php" class="back-button">
                        <i class="fas fa-arrow-left"></i> Dashboard
                    </a>
                </div>
            </h1>
            <p>View and manage all generated print & embroidery challans</p>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-<?php echo htmlspecialchars($messageType); ?> alert-custom alert-dismissible fade show" role="alert">
                <i class="fas fa-<?php echo $messageType === 'success' ? 'check-circle' : ($messageType === 'warning' ? 'exclamation-triangle' : 'exclamation-circle'); ?>"></i>
                <?php echo htmlspecialchars($message); ?>
                <button type="button" class="close" data-dismiss="alert">&times;</button>
            </div>
        <?php endif; ?>

        <!-- Main Content -->
        <div class="content-card">
            <h3><i class="fas fa-list"></i> All Generated Challans</h3>
            
            <?php if (empty($challans)): ?>
                <div class="empty-state">
                    <i class="fas fa-file-invoice"></i>
                    <h4>No Challans Found</h4>
                    <p>No challans have been generated yet.</p>
                    <a href="challan_ui.php" class="btn-generate-new">
                        <i class="fas fa-plus-circle"></i> Generate Your First Challan
                    </a>
                </div>
            <?php else: ?>
                <!-- Search Box -->
                <div class="mb-4">
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text">
                                <i class="fas fa-search"></i>
                            </span>
                        </div>
                        <input type="text" class="form-control" id="searchInput" placeholder="Search challans by number, style, buyer, or cuts...">
                    </div>
                </div>
                
                <div class="table-responsive">
                    <table class="table table-custom">
                        <thead>
                            <tr>
                                <th>Challan No</th>
                                <th>Date</th>
                                <th>Style</th>
                                <th>Buyer</th>
                                <th>Cuts</th>
                                <th>Delivery To</th>
                                <th>Quantity</th>
                                <th>Status</th>
                                <th>Generated</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($challans as $challan): 
                                // Determine status class
                                $status_class = strtolower($challan['status']);
                                if (!in_array($status_class, ['sent', 'pending', 'received'])) {
                                    $status_class = 'pending';
                                }
                            ?>
                                <tr>
                                    <td data-label="Challan No">
                                        <span class="challan-number"><?php echo htmlspecialchars($challan['challan_number']); ?></span>
                                    </td>
                                    <td data-label="Date"><?php echo htmlspecialchars(date('d-m-Y', strtotime($challan['challan_date']))); ?></td>
                                    <td data-label="Style"><?php echo htmlspecialchars($challan['style']); ?></td>
                                    <td data-label="Buyer"><?php echo htmlspecialchars($challan['buyer']); ?></td>
                                    <td data-label="Cuts"><?php echo htmlspecialchars($challan['cuts'] ?? '-'); ?></td>
                                    <td data-label="Delivery To"><?php echo htmlspecialchars($challan['delivery_to']); ?></td>
                                    <td data-label="Quantity">
                                        <?php echo number_format($challan['total_quantity']) . ' ' . htmlspecialchars($challan['unit_type']); ?>
                                    </td>
                                    <td data-label="Status">
                                        <span class="status-badge status-<?php echo $status_class; ?>">
                                            <?php echo htmlspecialchars($challan['status']); ?>
                                        </span>
                                    </td>
                                    <td data-label="Generated"><?php echo htmlspecialchars($challan['generated_at']); ?></td>
                                    <td data-label="Actions">
                                        <div class="action-buttons">
                                            <a href="challan_invoice.php?view=<?php echo urlencode($challan['challan_number']); ?>" 
                                               class="btn-view" 
                                               target="_blank"
                                               title="View Challan">
                                                <i class="fas fa-eye"></i> View
                                            </a>
                                            <a href="challan_invoice.php?print=<?php echo htmlspecialchars($challan['id']); ?>" 
                                               class="btn-print" 
                                               target="_blank"
                                               title="Print Challan">
                                                <i class="fas fa-print"></i> Print
                                            </a>
                                            <button type="button" 
                                                    class="btn-delete" 
                                                    data-toggle="modal" 
                                                    data-target="#deleteModal<?php echo htmlspecialchars($challan['id']); ?>"
                                                    title="Delete Challan">
                                                <i class="fas fa-trash"></i> Delete
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                                
                                <!-- Delete Confirmation Modal -->
                                <div class="modal fade" id="deleteModal<?php echo htmlspecialchars($challan['id']); ?>" tabindex="-1" role="dialog">
                                    <div class="modal-dialog modal-dialog-centered" role="document">
                                        <div class="modal-content">
                                            <div class="modal-header">
                                                <h5 class="modal-title">
                                                    <i class="fas fa-exclamation-triangle"></i> Confirm Deletion
                                                </h5>
                                                <button type="button" class="close" data-dismiss="modal">&times;</button>
                                            </div>
                                            <div class="modal-body">
                                                <p>Are you sure you want to delete this challan?</p>
                                                <div class="alert alert-warning">
                                                    <strong>Challan Details:</strong><br>
                                                    <strong>Number:</strong> <?php echo htmlspecialchars($challan['challan_number']); ?><br>
                                                    <strong>Style:</strong> <?php echo htmlspecialchars($challan['style']); ?><br>
                                                    <strong>Cuts:</strong> <?php echo htmlspecialchars($challan['cuts'] ?? '-'); ?><br>
                                                    <strong>Date:</strong> <?php echo htmlspecialchars(date('d-m-Y', strtotime($challan['challan_date']))); ?>
                                                </div>
                                                <p class="text-danger">
                                                    <i class="fas fa-exclamation-circle"></i> 
                                                    This action cannot be undone. All related data will be permanently deleted.
                                                </p>
                                            </div>
                                            <div class="modal-footer">
                                                <button type="button" class="btn btn-secondary" data-dismiss="modal">
                                                    <i class="fas fa-times"></i> Cancel
                                                </button>
                                                <a href="?delete=<?php echo htmlspecialchars($challan['id']); ?>" class="btn btn-danger">
                                                    <i class="fas fa-trash"></i> Delete Challan
                                                </a>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                
                <div class="d-flex justify-content-between align-items-center mt-4">
                    <div>
                        <span class="text-muted">
                            <i class="fas fa-info-circle"></i> 
                            Showing <?php echo count($challans); ?> challan(s)
                        </span>
                    </div>
                    <div>
                        <a href="challan_ui.php" class="btn-generate-new">
                            <i class="fas fa-plus-circle"></i> Generate New Challan
                        </a>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- JavaScript Libraries -->
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/popper.js@1.16.1/dist/umd/popper.min.js"></script>
    <script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/js/bootstrap.min.js"></script>
    
    <script>
        // Auto-hide alerts after 5 seconds
        $(document).ready(function() {
            setTimeout(function() {
                $('.alert').alert('close');
            }, 5000);
            
            // Search functionality
            $('#searchInput').on('keyup', function() {
                var value = $(this).val().toLowerCase();
                $('.table-custom tbody tr').filter(function() {
                    $(this).toggle($(this).text().toLowerCase().indexOf(value) > -1);
                });
            });
        });
    </script>
</body>
</html>

<?php
// Close database connection
mysqli_close($conn_challan);
?>