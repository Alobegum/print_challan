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

// Only Preparers and Admins can assign challans
if ($user_role != 'Preparer' && $user_role != 'Admin') {
    die("Access denied. Only Preparers and Admins can assign challans.");
}

$message = '';
$messageType = 'success';
$challans = [];
$users = [];

// Get all challans that need assignment (status = Generated, workflow_status = Draft)
$query = "SELECT cm.challan_id, cm.challan_number, cm.style, cm.buyer, cm.challan_date, 
                 cm.prepared_by, u.full_name as preparer_name
          FROM challan_master cm
          LEFT JOIN users u ON cm.prepared_by = u.user_id
          WHERE cm.workflow_status = 'Draft' 
          ORDER BY cm.generated_at DESC";
$challan_result = mysqli_query($conn_challan, $query);

if ($challan_result && mysqli_num_rows($challan_result) > 0) {
    while ($row = mysqli_fetch_assoc($challan_result)) {
        $challans[] = $row;
    }
}

// Get all users who can receive challans (Receivers, Dept Heads, Approvers)
$user_query = "SELECT user_id, username, full_name, email, role 
               FROM users 
               WHERE is_active = 1 
               AND role IN ('Receiver', 'Department_Head', 'Approver')
               ORDER BY role, full_name";
$user_result = mysqli_query($conn_challan, $user_query);

if ($user_result && mysqli_num_rows($user_result) > 0) {
    while ($row = mysqli_fetch_assoc($user_result)) {
        $users[$row['role']][] = $row;
    }
}

// Handle assignment
if (isset($_POST['assign_challan'])) {
    $challan_id = mysqli_real_escape_string($conn_challan, $_POST['challan_id']);
    $assign_to = mysqli_real_escape_string($conn_challan, $_POST['assign_to']);
    $step = mysqli_real_escape_string($conn_challan, $_POST['step']);
    $comments = mysqli_real_escape_string($conn_challan, $_POST['comments']);
    
    // Validate
    if (empty($challan_id) || empty($assign_to) || empty($step)) {
        $message = "Please fill all required fields.";
        $messageType = 'danger';
    } else {
        // Start transaction
        mysqli_begin_transaction($conn_challan);

        try {
            // Check if challan is in Draft status
            $check_query = "SELECT workflow_status FROM challan_master WHERE challan_id = '$challan_id'";
            $check_result = mysqli_query($conn_challan, $check_query);
            
            if (!$check_result) {
                throw new Exception("Database error: " . mysqli_error($conn_challan));
            }
            
            if (mysqli_num_rows($check_result) == 0) {
                throw new Exception("Challan not found");
            }
            
            $challan_data = mysqli_fetch_assoc($check_result);
            
            if ($challan_data['workflow_status'] != 'Draft') {
                throw new Exception("Challan is not in Draft status. Current status: " . $challan_data['workflow_status']);
            }
            
            // Update challan master table
            $update_query = "UPDATE challan_master 
                            SET workflow_status = '$step',
                                assigned_to = '$assign_to',
                                assigned_by = '$user_id',
                                assigned_at = NOW()
                            WHERE challan_id = '$challan_id'";
            
            if (!mysqli_query($conn_challan, $update_query)) {
                throw new Exception("Update failed: " . mysqli_error($conn_challan));
            }
            
            // Update or insert into challan_workflow
            $workflow_query = "INSERT INTO challan_workflow (challan_id, current_step, assigned_to_user_id, assigned_at, is_active)
                              VALUES ('$challan_id', '$step', '$assign_to', NOW(), 1)
                              ON DUPLICATE KEY UPDATE 
                                  current_step = '$step',
                                  assigned_to_user_id = '$assign_to',
                                  assigned_at = NOW()";
            
            if (!mysqli_query($conn_challan, $workflow_query)) {
                throw new Exception("Workflow update failed: " . mysqli_error($conn_challan));
            }
            
            // Insert into workflow history for assignment
            $history_query = "INSERT INTO workflow_history (challan_id, user_id, action, from_step, to_step, comments, created_at)
                             VALUES ('$challan_id', '$user_id', 'Assign', 'Draft', '$step', 'Assigned to user ID: $assign_to', NOW())";
            
            if (!mysqli_query($conn_challan, $history_query)) {
                throw new Exception("History insert failed: " . mysqli_error($conn_challan));
            }
            
            // Add comments if provided
            if (!empty($comments)) {
                $comment_query = "INSERT INTO workflow_history (challan_id, user_id, action, to_step, comments, created_at)
                                 VALUES ('$challan_id', '$user_id', 'Note', '$step', '$comments', NOW())";
                
                if (!mysqli_query($conn_challan, $comment_query)) {
                    throw new Exception("Comment insert failed: " . mysqli_error($conn_challan));
                }
            }
            
            // Commit transaction
            mysqli_commit($conn_challan);
            
            $message = "Challan assigned successfully!";
            $messageType = 'success';
            
            // Refresh page after 2 seconds to show updated list
            echo '<meta http-equiv="refresh" content="2;url=assign_challan.php">';
            
        } catch (Exception $e) {
            // Rollback transaction on error
            mysqli_rollback($conn_challan);
            $message = "Error assigning challan: " . $e->getMessage();
            $messageType = 'danger';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Assign Challan to User</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <style>
        body {
            background-color: #f5f5f5;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        
        .main-container {
            max-width: 1200px;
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
        
        .challan-list {
            max-height: 500px;
            overflow-y: auto;
        }
        
        .challan-item {
            padding: 15px;
            border: 1px solid #dee2e6;
            border-radius: 8px;
            margin-bottom: 10px;
            cursor: pointer;
            transition: all 0.3s ease;
        }
        
        .challan-item:hover {
            border-color: #667eea;
            background-color: #f8f9fa;
        }
        
        .challan-item.selected {
            border-color: #28a745;
            background-color: #e7f3ff;
        }
        
        .user-role-group {
            margin-bottom: 25px;
        }
        
        .user-role-title {
            background: #667eea;
            color: white;
            padding: 10px 15px;
            border-radius: 8px;
            margin-bottom: 15px;
            font-weight: 600;
        }
        
        .user-item {
            padding: 12px;
            border: 1px solid #dee2e6;
            border-radius: 8px;
            margin-bottom: 10px;
            cursor: pointer;
            transition: all 0.3s ease;
        }
        
        .user-item:hover {
            border-color: #667eea;
        }
        
        .user-item.selected {
            border-color: #28a745;
            background-color: #d4edda;
        }
        
        .step-badge {
            padding: 5px 12px;
            border-radius: 20px;
            font-size: 0.85rem;
            font-weight: 600;
            margin-right: 5px;
        }
        
        .alert {
            border-radius: 10px;
            border: none;
            box-shadow: 0 3px 10px rgba(0,0,0,0.1);
        }
    </style>
</head>
<body>
    <div class="main-container">
        <div class="page-header">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <h2><i class="fas fa-user-check"></i> Assign Challan to User</h2>
                    <p class="text-muted mb-0">Assign challans to specific users for approval workflow</p>
                </div>
                <div>
                    <a href="dashboard.php" class="btn btn-secondary">
                        <i class="fas fa-arrow-left"></i> Dashboard
                    </a>
                    <a href="challan_ui.php" class="btn btn-primary">
                        <i class="fas fa-plus"></i> New Challan
                    </a>
                </div>
            </div>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-<?php echo $messageType; ?> alert-dismissible fade show">
                <i class="fas fa-<?php echo $messageType === 'success' ? 'check-circle' : 'exclamation-circle'; ?>"></i>
                <?php echo $message; ?>
                <button type="button" class="close" data-dismiss="alert">&times;</button>
            </div>
        <?php endif; ?>

        <div class="row">
            <!-- Challans List -->
            <div class="col-md-6">
                <div class="content-card">
                    <h4><i class="fas fa-file-invoice"></i> Challans Needing Assignment</h4>
                    
                    <?php if (empty($challans)): ?>
                        <div class="alert alert-info">
                            <i class="fas fa-info-circle"></i> No challans need assignment. All challans have been assigned.
                        </div>
                    <?php else: ?>
                        <div class="challan-list">
                            <?php foreach ($challans as $challan): ?>
                                <div class="challan-item" onclick="selectChallan(<?php echo $challan['challan_id']; ?>, '<?php echo htmlspecialchars($challan['challan_number']); ?>')" 
                                     id="challan_<?php echo $challan['challan_id']; ?>">
                                    <strong><?php echo htmlspecialchars($challan['challan_number']); ?></strong>
                                    <br>
                                    <small>Style: <?php echo htmlspecialchars($challan['style']); ?></small>
                                    <br>
                                    <small>Buyer: <?php echo htmlspecialchars($challan['buyer']); ?></small>
                                    <br>
                                    <small>Date: <?php echo date('d-m-Y', strtotime($challan['challan_date'])); ?></small>
                                    <br>
                                    <small>Prepared by: <?php echo htmlspecialchars($challan['preparer_name'] ?? 'Unknown'); ?></small>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Assignment Form -->
            <div class="col-md-6">
                <form method="POST" id="assignmentForm">
                    <div class="content-card">
                        <h4><i class="fas fa-user-plus"></i> Assignment Details</h4>
                        
                        <!-- Selected Challan -->
                        <div class="form-group">
                            <label><strong>Selected Challan:</strong></label>
                            <input type="text" class="form-control" id="selected_challan_display" readonly 
                                   placeholder="Select a challan from the left">
                            <input type="hidden" name="challan_id" id="selected_challan_id">
                        </div>
                        
                        <!-- Step Selection -->
                        <div class="form-group">
                            <label><strong>Assign for Step:</strong></label>
                            <select class="form-control" name="step" id="stepSelect" required>
                                <option value="">Select workflow step</option>
                                <option value="Awaiting_Receiver">Receiver Approval</option>
                                <option value="Awaiting_DeptHead">Department Head Approval</option>
                                <option value="Awaiting_Approver">Final Approval</option>
                            </select>
                        </div>
                        
                        <!-- User Selection -->
                        <div id="userSelection">
                            <label><strong>Select User:</strong></label>
                            
                            <?php foreach ($users as $role => $role_users): ?>
                                <div class="user-role-group" id="role_<?php echo $role; ?>" style="display: none;">
                                    <div class="user-role-title">
                                        <?php echo str_replace('_', ' ', $role); ?>s
                                    </div>
                                    <?php foreach ($role_users as $user): ?>
                                        <div class="user-item" onclick="selectUser(<?php echo $user['user_id']; ?>, '<?php echo htmlspecialchars($user['full_name']); ?>')"
                                             id="user_<?php echo $user['user_id']; ?>">
                                            <strong><?php echo htmlspecialchars($user['full_name']); ?></strong>
                                            <br>
                                            <small>Username: <?php echo htmlspecialchars($user['username']); ?></small>
                                            <br>
                                            <small>Email: <?php echo htmlspecialchars($user['email']); ?></small>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endforeach; ?>
                            
                            <input type="hidden" name="assign_to" id="selected_user_id">
                            <input type="text" class="form-control mt-2" id="selected_user_display" readonly 
                                   placeholder="Select a user from above">
                        </div>
                        
                        <!-- Comments -->
                        <div class="form-group">
                            <label><strong>Comments (Optional):</strong></label>
                            <textarea class="form-control" name="comments" rows="3" 
                                      placeholder="Add any instructions or comments for the assigned user..."></textarea>
                        </div>
                        
                        <!-- Submit Button -->
                        <button type="submit" name="assign_challan" class="btn btn-success btn-block" id="assignButton" disabled>
                            <i class="fas fa-user-check"></i> Assign Challan
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/js/bootstrap.min.js"></script>
    
    <script>
        let selectedChallanId = null;
        let selectedUserId = null;
        
        function selectChallan(challanId, challanNumber) {
            // Remove previous selection
            document.querySelectorAll('.challan-item').forEach(item => {
                item.classList.remove('selected');
            });
            
            // Add selection to clicked item
            const item = document.getElementById('challan_' + challanId);
            if (item) {
                item.classList.add('selected');
            }
            
            // Update form
            selectedChallanId = challanId;
            document.getElementById('selected_challan_display').value = challanNumber;
            document.getElementById('selected_challan_id').value = challanId;
            
            checkAssignmentReady();
        }
        
        function selectUser(userId, userName) {
            // Remove previous selection
            document.querySelectorAll('.user-item').forEach(item => {
                item.classList.remove('selected');
            });
            
            // Add selection to clicked item
            const item = document.getElementById('user_' + userId);
            if (item) {
                item.classList.add('selected');
            }
            
            // Update form
            selectedUserId = userId;
            document.getElementById('selected_user_display').value = userName;
            document.getElementById('selected_user_id').value = userId;
            
            checkAssignmentReady();
        }
        
        // Show users based on selected step
        document.getElementById('stepSelect').addEventListener('change', function() {
            const step = this.value;
            let role = '';
            
            if (step === 'Awaiting_Receiver') role = 'Receiver';
            else if (step === 'Awaiting_DeptHead') role = 'Department_Head';
            else if (step === 'Awaiting_Approver') role = 'Approver';
            
            // Hide all role groups
            document.querySelectorAll('.user-role-group').forEach(group => {
                group.style.display = 'none';
            });
            
            // Show selected role
            if (role) {
                const roleGroup = document.getElementById('role_' + role);
                if (roleGroup) {
                    roleGroup.style.display = 'block';
                }
            }
            
            // Clear user selection
            selectedUserId = null;
            document.getElementById('selected_user_display').value = '';
            document.getElementById('selected_user_id').value = '';
            
            checkAssignmentReady();
        });
        
        function checkAssignmentReady() {
            const assignButton = document.getElementById('assignButton');
            if (selectedChallanId && selectedUserId && document.getElementById('stepSelect').value) {
                assignButton.disabled = false;
            } else {
                assignButton.disabled = true;
            }
        }
        
        // Auto-select first challan if available
        document.addEventListener('DOMContentLoaded', function() {
            const firstChallan = document.querySelector('.challan-item');
            if (firstChallan) {
                const challanId = firstChallan.id.replace('challan_', '');
                const challanNumber = firstChallan.querySelector('strong').textContent;
                selectChallan(challanId, challanNumber);
            }
        });
    </script>
</body>
</html>