<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$conn = mysqli_connect("localhost", "root", "", "textile_db");
$conn_challan = mysqli_connect("localhost", "root", "", "challan_tracking_db");

if (!$conn || !$conn_challan) {
    die("Connection failed: " . mysqli_connect_error());
}

$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'];
$challan_id = isset($_GET['id']) ? mysqli_real_escape_string($conn_challan, $_GET['id']) : null;

if (!$challan_id) {
    header("Location: dashboard.php");
    exit();
}

$message = '';
$messageType = 'success';

// Get challan details
$query = "SELECT cm.*, cw.current_step, cw.assigned_to_user_id,
          GROUP_CONCAT(DISTINCT cc.cut_num ORDER BY cc.cut_num SEPARATOR ', ') as cuts
          FROM challan_master cm
          LEFT JOIN challan_workflow cw ON cm.challan_id = cw.challan_id
          LEFT JOIN challan_cuts cc ON cm.challan_id = cc.challan_id
          WHERE cm.challan_id = '$challan_id'
          GROUP BY cm.challan_id";

$result = mysqli_query($conn_challan, $query);
$challan = mysqli_fetch_assoc($result);

if (!$challan) {
    die("Challan not found!");
}

// Check if user is assigned to this challan
if ($challan['assigned_to_user_id'] != $user_id && $user_role != 'Admin') {
    die("You are not assigned to this challan!");
}

// Get existing signatures
$sig_query = "SELECT cs.*, u.full_name, u.role 
              FROM challan_signatures cs
              INNER JOIN users u ON cs.user_id = u.user_id
              WHERE cs.challan_id = '$challan_id'
              ORDER BY cs.signed_at";
$signatures = mysqli_query($conn_challan, $sig_query);

// Determine current role for signing
$signing_role = '';
switch ($challan['current_step']) {
    case 'Prepared':
    case 'Awaiting_Receiver':
        $signing_role = 'Receiver';
        break;
    case 'Awaiting_DeptHead':
        $signing_role = 'Department_Head';
        break;
    case 'Awaiting_Approver':
        $signing_role = 'Approver';
        break;
}

// Handle signature submission
if (isset($_POST['submit_signature'])) {
    $comments = mysqli_real_escape_string($conn_challan, $_POST['comments']);
    $signature_type = $_POST['signature_type'] ?? 'saved';
    $ip_address = $_SERVER['REMOTE_ADDR'];
    
    $signature_data = null;
    $signature_path = null;
    
    if ($signature_type === 'saved') {
        // Get user's saved signature
        $sigQuery = "SELECT signature_path FROM users WHERE user_id = '$user_id'";
        $sigResult = mysqli_query($conn_challan, $sigQuery);
        $userSig = mysqli_fetch_assoc($sigResult);
        
        if (!empty($userSig['signature_path']) && file_exists($userSig['signature_path'])) {
            $signature_path = $userSig['signature_path'];
        } else {
            $message = "No saved signature found. Please upload a new signature.";
            $messageType = 'danger';
        }
    } elseif ($signature_type === 'upload' && isset($_FILES['signature_upload']) && $_FILES['signature_upload']['error'] === UPLOAD_ERR_OK) {
        // Handle file upload
        $uploadDir = 'uploads/signatures/';
        if (!file_exists($uploadDir)) {
            mkdir($uploadDir, 0777, true);
        }
        
        $fileName = time() . '_' . basename($_FILES['signature_upload']['name']);
        $targetPath = $uploadDir . $fileName;
        
        // Check file type
        $allowedTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/svg+xml'];
        $fileType = mime_content_type($_FILES['signature_upload']['tmp_name']);
        
        if (!in_array($fileType, $allowedTypes)) {
            $message = "Invalid file type. Only JPG, PNG, GIF, and SVG files are allowed.";
            $messageType = 'danger';
        } elseif ($_FILES['signature_upload']['size'] > 2097152) { // 2MB
            $message = "File size too large. Maximum size is 2MB.";
            $messageType = 'danger';
        } elseif (move_uploaded_file($_FILES['signature_upload']['tmp_name'], $targetPath)) {
            $signature_path = $targetPath;
            
            // Also save to user's profile for future use
            mysqli_query($conn_challan, "UPDATE users SET signature_path = '$targetPath' WHERE user_id = '$user_id'");
        } else {
            $message = "Error uploading signature file.";
            $messageType = 'danger';
        }
    } else {
        $message = "Please select or upload a signature.";
        $messageType = 'danger';
    }
    
    if (empty($message) && $signature_path) { // No errors and signature is available
        // Start transaction
        mysqli_begin_transaction($conn_challan);
        
        try {
            // Insert signature
            $insert_sig = "INSERT INTO challan_signatures (challan_id, user_id, role, signature_data, signature_path, comments, signed_at, ip_address)
                          VALUES ('$challan_id', '$user_id', '$signing_role', NULL, '$signature_path', '$comments', NOW(), '$ip_address')";
            
            if (!mysqli_query($conn_challan, $insert_sig)) {
                throw new Exception("Signature insert failed: " . mysqli_error($conn_challan));
            }
            
            // Determine next step
            $next_step = '';
            $next_user_id = null;
            
            switch ($signing_role) {
                case 'Receiver':
                    $next_step = 'Awaiting_DeptHead';
                    // Get a department head
                    $get_user = mysqli_query($conn_challan, "SELECT user_id FROM users WHERE role = 'Department_Head' AND is_active = 1 LIMIT 1");
                    if ($get_user && mysqli_num_rows($get_user) > 0) {
                        $user_row = mysqli_fetch_assoc($get_user);
                        $next_user_id = $user_row['user_id'];
                    }
                    break;
                case 'Department_Head':
                    $next_step = 'Awaiting_Approver';
                    // Get an approver
                    $get_user = mysqli_query($conn_challan, "SELECT user_id FROM users WHERE role = 'Approver' AND is_active = 1 LIMIT 1");
                    if ($get_user && mysqli_num_rows($get_user) > 0) {
                        $user_row = mysqli_fetch_assoc($get_user);
                        $next_user_id = $user_row['user_id'];
                    }
                    break;
                case 'Approver':
                    $next_step = 'Completed';
                    // Update challan as approved
                    mysqli_query($conn_challan, "UPDATE challan_master SET workflow_status = 'Completed', approved_by = '$user_id', approved_at = NOW() WHERE challan_id = '$challan_id'");
                    break;
            }
            
            if ($next_user_id) {
                // Update challan for next assignment
                mysqli_query($conn_challan, "UPDATE challan_master SET workflow_status = '$next_step', assigned_to = '$next_user_id', assigned_by = '$user_id', assigned_at = NOW() WHERE challan_id = '$challan_id'");
                
                // Update workflow
                mysqli_query($conn_challan, "INSERT INTO challan_workflow (challan_id, current_step, assigned_to_user_id, assigned_at, is_active)
                                            VALUES ('$challan_id', '$next_step', '$next_user_id', NOW(), 1)
                                            ON DUPLICATE KEY UPDATE current_step = '$next_step', assigned_to_user_id = '$next_user_id', assigned_at = NOW()");
            } else if ($next_step == 'Completed') {
                // Update workflow for completion
                mysqli_query($conn_challan, "UPDATE challan_workflow SET current_step = 'Completed', completed_at = NOW() WHERE challan_id = '$challan_id'");
            }
            
            // Add to workflow history
            $history_action = ($next_step == 'Completed') ? 'Completed' : 'Signed';
            mysqli_query($conn_challan, "INSERT INTO workflow_history (challan_id, user_id, action, from_step, to_step, comments, created_at)
                                        VALUES ('$challan_id', '$user_id', '$history_action', '$signing_role', '$next_step', '$comments', NOW())");
            
            // Commit transaction
            mysqli_commit($conn_challan);
            
            $message = "Signature submitted successfully!";
            $messageType = 'success';
            
            // Redirect after 2 seconds
            header("Refresh: 2; url=dashboard.php");
            
        } catch (Exception $e) {
            // Rollback on error
            mysqli_rollback($conn_challan);
            $message = "Error submitting signature: " . $e->getMessage();
            $messageType = 'danger';
        }
    }
}

// Handle rejection
if (isset($_POST['reject_challan'])) {
    $rejection_reason = mysqli_real_escape_string($conn_challan, $_POST['rejection_reason']);
    
    if (empty($rejection_reason)) {
        $message = "Please provide a reason for rejection.";
        $messageType = 'danger';
    } else {
        // Update challan status
        mysqli_query($conn_challan, "UPDATE challan_master 
                                      SET workflow_status = 'Rejected', 
                                          rejected_by = '$user_id', 
                                          rejected_at = NOW(),
                                          rejection_reason = '$rejection_reason'
                                      WHERE challan_id = '$challan_id'");
        
        // Update workflow
        mysqli_query($conn_challan, "UPDATE challan_workflow 
                                      SET current_step = 'Rejected'
                                      WHERE challan_id = '$challan_id'");
        
        // Add to history
        mysqli_query($conn_challan, "INSERT INTO workflow_history 
                                      (challan_id, user_id, action, to_step, comments)
                                      VALUES ('$challan_id', '$user_id', 'Rejected', 'Rejected', '$rejection_reason')");
        
        // Notify preparer
        $prepared_by = $challan['prepared_by'];
        if ($prepared_by) {
            mysqli_query($conn_challan, "CALL sp_create_notification(
                '$prepared_by',
                '$challan_id',
                'Rejection',
                'Challan {$challan['challan_number']} rejected',
                'Your challan has been rejected. Reason: $rejection_reason'
            )");
        }
        
        $message = "Challan rejected successfully.";
        $messageType = 'warning';
        
        header("Refresh: 2; url=dashboard.php");
    }
}

// Check if user has saved signature
$checkSigQuery = "SELECT signature_path FROM users WHERE user_id = '$user_id'";
$sigResult = mysqli_query($conn_challan, $checkSigQuery);
$userSig = mysqli_fetch_assoc($sigResult);
$hasSavedSignature = !empty($userSig['signature_path']) && file_exists($userSig['signature_path']);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign Challan - <?php echo $challan['challan_number']; ?></title>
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
        
        .content-card h4 {
            font-weight: 600;
            margin-bottom: 20px;
            padding-bottom: 15px;
            border-bottom: 2px solid #f0f0f0;
        }
        
        .signature-preview-box {
            border: 2px solid #28a745;
            border-radius: 8px;
            padding: 20px;
            background: white;
            text-align: center;
            margin: 15px 0;
        }
        
        .signature-preview-box img {
            max-width: 300px;
            max-height: 100px;
            border: 1px solid #dee2e6;
            border-radius: 4px;
        }
        
        .signature-item {
            padding: 15px;
            background: #f8f9fa;
            border-left: 4px solid #28a745;
            border-radius: 8px;
            margin-bottom: 15px;
        }
        
        .signature-item img {
            max-width: 200px;
            border: 1px solid #dee2e6;
            border-radius: 4px;
        }
        
        .btn-sign {
            background: linear-gradient(135deg, #28a745 0%, #20c997 100%);
            border: none;
            color: white;
            padding: 12px 30px;
            border-radius: 10px;
            font-weight: 600;
        }
        
        .btn-sign:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(40, 167, 69, 0.3);
        }
        
        .btn-reject {
            background: linear-gradient(135deg, #dc3545 0%, #c82333 100%);
            border: none;
            color: white;
            padding: 12px 30px;
            border-radius: 10px;
            font-weight: 600;
        }
        
        .info-item {
            display: flex;
            padding: 10px 0;
            border-bottom: 1px solid #f0f0f0;
        }
        
        .info-label {
            font-weight: 600;
            min-width: 150px;
            color: #555;
        }
        
        .info-value {
            color: #333;
        }
        
        .signature-option-card {
            border: 2px solid #e0e0e0;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 15px;
            cursor: pointer;
            transition: all 0.3s ease;
        }
        
        .signature-option-card:hover {
            border-color: #667eea;
            background-color: #f8f9fa;
        }
        
        .signature-option-card.active {
            border-color: #28a745;
            background-color: #e7f3ff;
        }
        
        .upload-preview {
            display: none;
            margin-top: 15px;
            padding: 15px;
            border: 2px dashed #ccc;
            border-radius: 8px;
            text-align: center;
        }
        
        .upload-preview.show {
            display: block;
        }
        
        .upload-preview img {
            max-width: 300px;
            max-height: 150px;
        }
    </style>
</head>
<body>
    <div class="main-container">
        <div class="page-header">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <h2><i class="fas fa-signature"></i> Sign Challan</h2>
                    <p class="text-muted mb-0">Challan Number: <?php echo htmlspecialchars($challan['challan_number']); ?></p>
                </div>
                <a href="dashboard.php" class="btn btn-secondary">
                    <i class="fas fa-arrow-left"></i> Back to Dashboard
                </a>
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
            <div class="col-md-6">
                <!-- Challan Details -->
                <div class="content-card">
                    <h4><i class="fas fa-info-circle"></i> Challan Details</h4>
                    <div class="info-item">
                        <div class="info-label">Challan Number:</div>
                        <div class="info-value"><?php echo htmlspecialchars($challan['challan_number']); ?></div>
                    </div>
                    <div class="info-item">
                        <div class="info-label">Date:</div>
                        <div class="info-value"><?php echo date('d-m-Y', strtotime($challan['challan_date'])); ?></div>
                    </div>
                    <div class="info-item">
                        <div class="info-label">Style:</div>
                        <div class="info-value"><?php echo htmlspecialchars($challan['style']); ?></div>
                    </div>
                    <div class="info-item">
                        <div class="info-label">Buyer:</div>
                        <div class="info-value"><?php echo htmlspecialchars($challan['buyer']); ?></div>
                    </div>
                    <div class="info-item">
                        <div class="info-label">Color:</div>
                        <div class="info-value"><?php echo htmlspecialchars($challan['color']); ?></div>
                    </div>
                    <div class="info-item">
                        <div class="info-label">Delivery To:</div>
                        <div class="info-value"><?php echo htmlspecialchars($challan['delivery_to']); ?></div>
                    </div>
                    <div class="info-item">
                        <div class="info-label">Cut Numbers:</div>
                        <div class="info-value"><?php echo htmlspecialchars($challan['cuts']); ?></div>
                    </div>
                    <div class="info-item">
                        <div class="info-label">Total Quantity:</div>
                        <div class="info-value"><?php echo number_format($challan['total_quantity']) . ' ' . $challan['unit_type']; ?></div>
                    </div>
                    <div class="info-item">
                        <div class="info-label">Current Step:</div>
                        <div class="info-value">
                            <span class="badge badge-warning"><?php echo str_replace('_', ' ', $challan['current_step']); ?></span>
                        </div>
                    </div>
                    
                    <div class="mt-4">
                        <a href="challan_invoice.php?view=<?php echo $challan['challan_number']; ?>" target="_blank" class="btn btn-info btn-block">
                            <i class="fas fa-eye"></i> View Full Challan
                        </a>
                    </div>
                </div>

                <!-- Existing Signatures -->
                <div class="content-card">
                    <h4><i class="fas fa-check-circle"></i> Existing Signatures</h4>
                    <?php if (mysqli_num_rows($signatures) > 0): ?>
                        <?php while ($sig = mysqli_fetch_assoc($signatures)): ?>
                            <div class="signature-item">
                                <strong><?php echo htmlspecialchars($sig['role']); ?></strong>
                                <br>
                                <small class="text-muted"><?php echo htmlspecialchars($sig['full_name']); ?></small>
                                <br>
                                <?php if (!empty($sig['signature_path']) && file_exists($sig['signature_path'])): ?>
                                    <img src="<?php echo htmlspecialchars($sig['signature_path']); ?>" alt="Signature">
                                <?php elseif (!empty($sig['signature_data'])): ?>
                                    <img src="<?php echo htmlspecialchars($sig['signature_data']); ?>" alt="Signature">
                                <?php endif; ?>
                                <br>
                                <small><i class="fas fa-clock"></i> <?php echo date('d-m-Y H:i', strtotime($sig['signed_at'])); ?></small>
                                <?php if ($sig['comments']): ?>
                                    <br><small><strong>Comments:</strong> <?php echo htmlspecialchars($sig['comments']); ?></small>
                                <?php endif; ?>
                            </div>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <p class="text-muted">No signatures yet</p>
                    <?php endif; ?>
                </div>
            </div>

            <div class="col-md-6">
                <!-- Signature Form -->
                <div class="content-card">
                    <h4><i class="fas fa-pen"></i> Add Your Signature</h4>
                    <p><strong>Signing as:</strong> <span class="badge badge-primary"><?php echo str_replace('_', ' ', $signing_role); ?></span></p>
                    
                    <form method="POST" id="signatureForm" enctype="multipart/form-data">
                        <input type="hidden" name="signature_type" id="signatureType" value="<?php echo $hasSavedSignature ? 'saved' : 'upload'; ?>">
                        
                        <?php if ($hasSavedSignature): ?>
                            <!-- Show saved signature -->
                            <div class="signature-option-card active" id="savedSignatureOption">
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="signature_option" id="useSaved" value="saved" checked onclick="selectSignatureType('saved')">
                                    <label class="form-check-label" for="useSaved">
                                        <strong>Use Saved Signature</strong>
                                    </label>
                                </div>
                                <div class="signature-preview-box mt-3">
                                    <img src="<?php echo htmlspecialchars($userSig['signature_path']); ?>" alt="Saved Signature">
                                </div>
                            </div>
                        <?php endif; ?>
                        
                        <!-- Upload new signature option -->
                        <div class="signature-option-card <?php echo !$hasSavedSignature ? 'active' : ''; ?>" id="uploadSignatureOption">
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="signature_option" id="useUpload" value="upload" <?php echo !$hasSavedSignature ? 'checked' : ''; ?> onclick="selectSignatureType('upload')">
                                <label class="form-check-label" for="useUpload">
                                    <strong><?php echo $hasSavedSignature ? 'Upload New Signature' : 'Upload Signature'; ?></strong>
                                </label>
                            </div>
                            <div class="mt-3" id="uploadSection" style="<?php echo $hasSavedSignature ? 'display: none;' : ''; ?>">
                                <div class="custom-file">
                                    <input type="file" class="custom-file-input" id="signatureUpload" name="signature_upload" accept=".jpg,.jpeg,.png,.gif,.svg" onchange="previewSignature(event)">
                                    <label class="custom-file-label" for="signatureUpload">Choose signature file</label>
                                </div>
                                <small class="form-text text-muted">Accepted formats: JPG, PNG, GIF, SVG (Max: 2MB)</small>
                                
                                <div class="upload-preview" id="uploadPreview">
                                    <img id="previewImage" src="" alt="Preview">
                                </div>
                            </div>
                        </div>
                        
                        <div class="form-group">
                            <label><strong>Comments (Optional):</strong></label>
                            <textarea class="form-control" name="comments" rows="3" placeholder="Add any comments or notes..."></textarea>
                        </div>
                        
                        <div class="form-group">
                            <button type="submit" name="submit_signature" class="btn btn-sign btn-block">
                                <i class="fas fa-signature"></i> Submit Signature & Approve
                            </button>
                        </div>
                    </form>
                    
                    <!-- Reject Button -->
                    <button type="button" class="btn btn-reject btn-block" data-toggle="modal" data-target="#rejectModal">
                        <i class="fas fa-times-circle"></i> Reject Challan
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Reject Modal -->
    <div class="modal fade" id="rejectModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title"><i class="fas fa-exclamation-triangle"></i> Reject Challan</h5>
                    <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
                </div>
                <form method="POST">
                    <div class="modal-body">
                        <div class="form-group">
                            <label><strong>Reason for Rejection:</strong></label>
                            <textarea class="form-control" name="rejection_reason" rows="4" placeholder="Please provide a detailed reason for rejection..." required></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                        <button type="submit" name="reject_challan" class="btn btn-danger">
                            <i class="fas fa-times-circle"></i> Reject Challan
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/js/bootstrap.min.js"></script>
    <script>
        function selectSignatureType(type) {
            document.getElementById('signatureType').value = type;
            
            // Update active states
            document.getElementById('savedSignatureOption').classList.remove('active');
            document.getElementById('uploadSignatureOption').classList.remove('active');
            
            if (type === 'saved') {
                document.getElementById('savedSignatureOption').classList.add('active');
                document.getElementById('uploadSection').style.display = 'none';
                document.getElementById('signatureUpload').removeAttribute('required');
            } else {
                document.getElementById('uploadSignatureOption').classList.add('active');
                document.getElementById('uploadSection').style.display = 'block';
                <?php if (!$hasSavedSignature): ?>
                document.getElementById('signatureUpload').setAttribute('required', 'required');
                <?php endif; ?>
            }
        }
        
        function previewSignature(event) {
            const file = event.target.files[0];
            const preview = document.getElementById('uploadPreview');
            const previewImage = document.getElementById('previewImage');
            
            if (file) {
                const reader = new FileReader();
                reader.onload = function(e) {
                    previewImage.src = e.target.result;
                    preview.classList.add('show');
                };
                reader.readAsDataURL(file);
                
                // Update file label
                document.querySelector('.custom-file-label').textContent = file.name;
            }
        }
        
        // Update file input label on change
        document.getElementById('signatureUpload').addEventListener('change', function(e) {
            var fileName = e.target.files[0]?.name || 'Choose signature file';
            document.querySelector('.custom-file-label').textContent = fileName;
        });
    </script>
</body>
</html>