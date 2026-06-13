<?php
session_start();

// Database connections
$conn = mysqli_connect("localhost", "root", "", "textile_db");
$conn_challan = mysqli_connect("localhost", "root", "", "challan_tracking_db");

if (!$conn || !$conn_challan) {
    die("Connection failed: " . mysqli_connect_error());
}

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location:login.php");
    exit();
}

$logged_in_user_id = $_SESSION['user_id'];
$logged_in_user_role = $_SESSION['role'] ?? '';
$logged_in_user_name = $_SESSION['full_name'] ?? 'Unknown User';

// Only Preparer and Admin roles can generate challans
if ($logged_in_user_role != 'Preparer' && $logged_in_user_role != 'Admin') {
    die("Access denied. Only Preparers and Admins can generate challans. Your role: " . htmlspecialchars($logged_in_user_role));
}

// Initialize variables
$searchResults = [];
$message = '';
$messageType = 'success';

// Handle error from challan generation
if (isset($_GET['error']) && isset($_SESSION['error_message'])) {
    $message = $_SESSION['error_message'];
    $messageType = 'danger';
    unset($_SESSION['error_message']);
}

// Handle success from challan generation
if (isset($_GET['challan_generated']) && isset($_GET['challan_number'])) {
    $message = "Challan " . htmlspecialchars($_GET['challan_number']) . " generated successfully!";
    $messageType = 'success';
}

// Handle form submission to invoice page
if (isset($_POST['generate_challan'])) {
    $style = mysqli_real_escape_string($conn, $_POST['style']);
    $selected_entries = isset($_POST['selected_cuts']) ? $_POST['selected_cuts'] : [];
    $delivery_to = mysqli_real_escape_string($conn, $_POST['delivery_to']);
    $bag_qty = mysqli_real_escape_string($conn, $_POST['bag_qty']);
    $challan_date = mysqli_real_escape_string($conn, $_POST['challan_date']);
    
    if (empty($selected_entries)) {
        $message = "Please select at least one item.";
        $messageType = 'danger';
    } else {
        $processed_cuts = [];
        $alreadySent = [];

        foreach ($selected_entries as $entry) {
            // Split the combined value "Color|Cut|Type"
            list($color, $cut, $type) = explode('|', $entry);
            $c_esc = mysqli_real_escape_string($conn_challan, $color);
            $n_esc = mysqli_real_escape_string($conn_challan, $cut);
            $t_esc = mysqli_real_escape_string($conn_challan, $type);

            // Check if this specific type from this cut has been sent
            $check = mysqli_query($conn_challan, 
                "SELECT DISTINCT part, challan_number, send_date
                 FROM cut_send_history 
                 WHERE style = '$style' 
                 AND color = '$c_esc' 
                 AND cut_num = '$n_esc' 
                 AND type = '$t_esc'
                 AND status = 'Sent'");
            
            if ($check && mysqli_num_rows($check) > 0) {
                while ($row = mysqli_fetch_assoc($check)) {
                    $alreadySent[] = "$color - Cut $cut ($type): " . $row['part'] . " (Challan: " . $row['challan_number'] . " on " . $row['send_date'] . ")";
                }
            }
            $processed_cuts[] = ['color' => $color, 'cut_num' => $cut, 'type' => $type];
        }
        
        $target_session = !empty($alreadySent) ? 'pending_challan' : 'challan_data';
        $_SESSION[$target_session] = [
            'style' => $style,
            'selected_cuts' => $processed_cuts,
            'delivery_to' => $delivery_to,
            'bag_qty' => $bag_qty,
            'challan_date' => $challan_date,
            'warnings' => $alreadySent,
            'prepared_by' => $logged_in_user_id
        ];

        if (empty($alreadySent)) {
            header("Location: challan_invoice.php");
            exit();
        } else {
            $message = "Warning: Some items have already been sent:<br>" . implode('<br>', $alreadySent);
            $messageType = 'warning';
        }
    }
}

// SEARCH LOGIC - Create separate cards for each unique cut + type combination
if (isset($_POST['search_style'])) {
    $style = mysqli_real_escape_string($conn, $_POST['style']);
    
    // First, get distinct cuts with their basic info
    $query = "SELECT DISTINCT 
        bd.cut_num, 
        bd.style, 
        bd.buyer, 
        bd.color, 
        bd.item, 
        bd.type,
        GROUP_CONCAT(DISTINCT bd.part ORDER BY bd.part SEPARATOR ', ') as parts,
        COUNT(DISTINCT bd.part) as part_count
      FROM bundle_data bd
      WHERE bd.style = '$style' 
        AND bd.type IN ('Print', 'Emb')
      GROUP BY bd.color, bd.cut_num, bd.type, bd.style, bd.buyer, bd.item 
      ORDER BY bd.color ASC, CAST(bd.cut_num AS UNSIGNED) ASC, 
               FIELD(bd.type, 'Print', 'Emb') ASC";
    
    $result = mysqli_query($conn, $query);
    
    if ($result && mysqli_num_rows($result) > 0) {
        while ($row = mysqli_fetch_assoc($result)) {
            $cut_num = mysqli_real_escape_string($conn_challan, $row['cut_num']);
            $color = mysqli_real_escape_string($conn_challan, $row['color']);
            $type = mysqli_real_escape_string($conn_challan, $row['type']);
            $part_count = $row['part_count'];
            
            // Calculate TOTAL QUANTITY - same logic for both Set and Pcs
            // For Set items: Each set contains all parts, so quantity is the sum of quantities per size
            // For Pcs items: Quantity is sum of quantities per size
            // The key is: we need to get the quantity PER SIZE (not multiplied by parts)
            
            $qty_query = "SELECT 
                bd.size,
                SUM(bd.qty) / $part_count as size_qty
              FROM bundle_data bd
              WHERE bd.style = '$style'
                AND bd.cut_num = '$cut_num'
                AND bd.color = '$color'
                AND bd.type = '$type'
              GROUP BY bd.size";
            
            $qty_result = mysqli_query($conn, $qty_query);
            $correct_qty = 0;
            while ($qty_row = mysqli_fetch_assoc($qty_result)) {
                $correct_qty += $qty_row['size_qty'];
            }
            
            $row['total_qty'] = round($correct_qty); // Round to handle any floating point issues
            $row['is_set'] = ($part_count > 1);

            // Check history for this specific cut, color, and type
            $check_query = "SELECT csh.challan_number, csh.send_date, csh.part, csh.delivery_to  
                           FROM cut_send_history csh
                           WHERE csh.style = '$style' 
                           AND csh.cut_num = '$cut_num' 
                           AND csh.color = '$color'
                           AND csh.type = '$type'
                           AND csh.status = 'Sent'";
                       
            $check_res = mysqli_query($conn_challan, $check_query);
            
            $row['already_sent'] = false;
            $row['sent_info'] = '';
            $row['delivery_to'] = '';
            
            if ($check_res && mysqli_num_rows($check_res) > 0) {
                $row['already_sent'] = true;
                $info_parts = [];
                $deliveryToList = [];
                while ($det = mysqli_fetch_assoc($check_res)) {
                    $info_parts[] = "{$det['part']} via {$det['challan_number']} on {$det['send_date']}";
                    $deliveryToList[] = $det['delivery_to'];
                }
                $row['sent_info'] = implode(', ', $info_parts);
                $row['delivery_to'] = implode(', ', array_unique($deliveryToList));
            }
            
            $searchResults[] = $row;
        }
    } else {
        $message = "No Print/Emb data found for style: $style";
        $messageType = 'warning';
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Print & Embroidery Challan - Separate Cards by Type</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://code.jquery.com/ui/1.13.2/themes/smoothness/jquery-ui.css">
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
            padding: 20px;
            background-color: #f5f5f5;
        }

        .main-container {
            max-width: 1600px;
            margin: 0 auto;
            background: white;
            border-radius: 12px;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
            padding: 30px;
        }

        .header {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 25px;
            border-radius: 8px;
            margin-bottom: 30px;
        }

        .header h2 {
            margin: 0;
            font-size: 28px;
            font-weight: 600;
        }

        .header p {
            margin: 8px 0 0;
            opacity: 0.95;
            font-size: 14px;
        }

        .form-section {
            background: #f8f9fa;
            padding: 25px;
            border-radius: 8px;
            margin-bottom: 20px;
            border: 1px solid #e0e0e0;
        }

        .form-section h4 {
            color: #333;
            margin-bottom: 20px;
            font-size: 18px;
            font-weight: 600;
            border-bottom: 2px solid #667eea;
            padding-bottom: 10px;
        }

        .form-label-custom {
            font-weight: 600;
            color: #555;
            margin-bottom: 8px;
            display: block;
        }

        .form-control-custom {
            border: 2px solid #e0e0e0;
            border-radius: 6px;
            padding: 10px 15px;
            font-size: 14px;
            transition: all 0.3s ease;
        }

        .form-control-custom:focus {
            border-color: #667eea;
            box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.25);
        }

        .btn-search {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            padding: 12px 30px;
            border-radius: 6px;
            font-weight: 600;
            transition: all 0.3s ease;
        }

        .btn-search:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(102, 126, 234, 0.4);
            color: white;
        }

        .btn-generate {
            background: linear-gradient(135deg, #28a745 0%, #20c997 100%);
            color: white;
            border: none;
            padding: 15px 40px;
            border-radius: 8px;
            font-size: 16px;
            font-weight: 600;
            width: 100%;
            margin-top: 20px;
            transition: all 0.3s ease;
        }

        .btn-generate:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(40, 167, 69, 0.4);
        }

        /* Statistics Bar */
        .stats-bar {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 15px;
            margin-bottom: 25px;
            padding: 20px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            border-radius: 8px;
        }

        .stat-item {
            background: rgba(255, 255, 255, 0.15);
            padding: 15px;
            border-radius: 8px;
            text-align: center;
            backdrop-filter: blur(10px);
        }

        .stat-label {
            color: rgba(255, 255, 255, 0.9);
            font-size: 13px;
            margin-bottom: 5px;
            font-weight: 500;
        }

        .stat-value {
            color: white;
            font-size: 28px;
            font-weight: 700;
        }

        /* Filter Section */
        .filter-section {
            background: white;
            padding: 20px;
            border-radius: 8px;
            margin-bottom: 20px;
            border: 2px solid #e0e0e0;
        }

        .filter-buttons {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        .filter-btn {
            padding: 10px 20px;
            border: 2px solid #ddd;
            background: white;
            border-radius: 6px;
            cursor: pointer;
            transition: all 0.3s ease;
            font-weight: 600;
            font-size: 14px;
        }

        .filter-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 8px rgba(0,0,0,0.1);
        }

        .filter-btn.all.active {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border-color: #667eea;
        }

        .filter-btn.print.active {
            background: linear-gradient(135deg, #28a745 0%, #20c997 100%);
            color: white;
            border-color: #28a745;
        }

        .filter-btn.emb.active {
            background: linear-gradient(135deg, #007bff 0%, #0056b3 100%);
            color: white;
            border-color: #007bff;
        }

        /* Select All Container */
        .select-all-container {
            display: flex;
            gap: 20px;
            flex-wrap: wrap;
            background: white;
            padding: 15px 20px;
            border-radius: 8px;
            margin-bottom: 20px;
            border: 2px solid #e0e0e0;
        }

        .select-all-item {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .select-all-item input[type="checkbox"] {
            width: 18px;
            height: 18px;
            cursor: pointer;
        }

        .select-all-item label {
            font-weight: 600;
            cursor: pointer;
            margin: 0;
            font-size: 14px;
        }

        /* Cut Grid */
        .cut-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
            gap: 20px;
            margin-top: 20px;
        }

        .cut-card-wrapper {
            transition: all 0.3s ease;
        }

        .cut-card {
            background: white;
            border: 3px solid #e0e0e0;
            border-radius: 12px;
            padding: 20px;
            cursor: pointer;
            transition: all 0.3s ease;
            position: relative;
            height: 100%;
        }

        .cut-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 8px 20px rgba(0, 0, 0, 0.15);
        }

        .cut-card.selected {
            border-color: #667eea;
            background: linear-gradient(135deg, rgba(102, 126, 234, 0.05) 0%, rgba(118, 75, 162, 0.05) 100%);
            box-shadow: 0 4px 15px rgba(102, 126, 234, 0.3);
        }

        /* Type-specific card styling */
        .cut-card.print-type {
            border-left: 5px solid #28a745;
        }

        .cut-card.emb-type {
            border-left: 5px solid #007bff;
        }

        .cut-card.already-sent {
            opacity: 0.85;
            background: linear-gradient(135deg, #fff3cd 0%, #ffe8a1 100%);
            border-color: #ffc107 !important;
            border-width: 3px;
        }

        .cut-card.already-sent:hover {
            opacity: 0.9;
        }

        .sent-badge {
            position: absolute;
            top: 10px;
            right: 10px;
            background: #dc3545;
            color: white;
            padding: 8px 12px;
            border-radius: 6px;
            font-size: 11px;
            font-weight: 700;
            text-align: center;
            line-height: 1.4;
            max-width: 150px;
            box-shadow: 0 2px 8px rgba(220, 53, 69, 0.3);
        }

        .sent-badge i {
            display: block;
            font-size: 14px;
            margin-bottom: 3px;
        }

        .cut-card-header {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 15px;
            padding-bottom: 12px;
            border-bottom: 2px solid #e0e0e0;
        }

        .cut-checkbox {
            width: 22px;
            height: 22px;
            cursor: pointer;
            flex-shrink: 0;
        }

        .cut-number {
            font-size: 20px;
            font-weight: 700;
            color: #333;
            flex: 1;
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }

        .type-badge {
            display: inline-block;
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
        }

        .type-badge.print {
            background: #28a745;
            color: white;
        }

        .type-badge.emb {
            background: #007bff;
            color: white;
        }

        .cut-details {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .detail-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 6px 0;
            border-bottom: 1px solid #f0f0f0;
        }

        .detail-label {
            font-weight: 600;
            color: #666;
            font-size: 13px;
        }

        .detail-value {
            font-weight: 500;
            font-size: 14px;
            text-align: right;
        }

        .badge-custom {
            padding: 4px 10px;
            font-size: 12px;
            border-radius: 12px;
        }

        .badge-set {
            background: #17a2b8;
            color: white;
        }

        .badge-pcs {
            background: #6c757d;
            color: white;
        }

        .quantity-set {
            color: #17a2b8;
            font-weight: bold;
        }

        .quantity-pcs {
            color: #28a745;
            font-weight: bold;
        }

        .sent-info {
            background: linear-gradient(135deg, #fff3cd 0%, #ffe8a1 100%);
            padding: 12px;
            border-radius: 6px;
            margin-top: 12px;
            font-size: 12px;
            border-left: 4px solid #ffc107;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }

        .sent-info strong {
            color: #856404;
            display: block;
            margin-bottom: 5px;
        }

        .delivery-address {
            background: white;
            padding: 8px 10px;
            border-radius: 4px;
            margin-top: 8px;
            font-weight: 600;
            color: #dc3545;
            border: 1px solid #ffc107;
        }

        .alert {
            border-radius: 8px;
            padding: 15px 20px;
            margin-bottom: 20px;
            border: none;
        }

        .alert-success {
            background: linear-gradient(135deg, #d4edda 0%, #c3e6cb 100%);
            color: #155724;
        }

        .alert-warning {
            background: linear-gradient(135deg, #fff3cd 0%, #ffeaa7 100%);
            color: #856404;
        }

        .alert-danger {
            background: linear-gradient(135deg, #f8d7da 0%, #f5c6cb 100%);
            color: #721c24;
        }

        @media (max-width: 768px) {
            .cut-grid {
                grid-template-columns: 1fr;
            }

            .stats-bar {
                grid-template-columns: repeat(2, 1fr);
            }

            .filter-buttons {
                flex-direction: column;
            }

            .select-all-container {
                flex-direction: column;
                gap: 10px;
            }
        }
    </style>
</head>
<body>
    <div class="main-container">
        <!-- Page Header -->
        <div class="page-header">
            <h1><i class="fas fa-file-invoice"></i> Print & Embroidery Challan Generator</h1>
            <p>Search and generate delivery challans for print and embroidery operations</p>
            
            <!-- Add user info display -->
            <div class="d-flex justify-content-between align-items-center mt-3">
                <span class="text-muted">
                    <i class="fas fa-user"></i> Logged in as: <strong><?php echo htmlspecialchars($logged_in_user_name); ?></strong>
                    (Role: <?php echo htmlspecialchars($logged_in_user_role); ?>)
                </span>
                <a href="cutting_dashboard.php" class="btn btn-info">
                    <i class="fas fa-tachometer-alt"></i> Dashboard
                </a>
            </div>
        </div>
        
        <a href="challan_management.php" class="btn btn-info mb-3">
            <i class="fas fa-list"></i> View All Challans
        </a>

        <?php if ($message): ?>
            <div class="alert alert-<?php echo $messageType; ?> alert-custom alert-dismissible fade show" role="alert">
                <i class="fas fa-<?php echo $messageType === 'success' ? 'check-circle' : ($messageType === 'warning' ? 'exclamation-triangle' : 'exclamation-circle'); ?>"></i>
                <div><?php echo $message; ?></div>
                <?php if ($messageType === 'warning' && isset($_SESSION['pending_challan'])): ?>
                    <div class="confirmation-buttons">
                        <form method="POST" style="display: inline;">
                            <button type="submit" name="confirm_duplicate" class="btn btn-warning">
                                <i class="fas fa-check"></i> Yes, Proceed Anyway
                            </button>
                        </form>
                        <button type="button" class="btn btn-secondary" onclick="location.reload()">
                            <i class="fas fa-times"></i> Cancel
                        </button>
                    </div>
                <?php endif; ?>
                <button type="button" class="close" data-dismiss="alert">&times;</button>
            </div>
        <?php endif; ?>


        <!-- Search Form -->
        <form method="POST" action="">
            <div class="form-section">
                <h4><i class="fas fa-search"></i> Search Style</h4>
                <?php if (isset($_GET['challan_generated']) && !empty($_GET['challan_number'])): ?>
                    <div class="alert alert-success" style="margin-bottom: 15px;">
                        <i class="fas fa-check-circle"></i> <strong>Success!</strong> 
                        Challan <strong><?php echo htmlspecialchars($_GET['challan_number']); ?></strong> generated successfully! 
                        The cards below show updated status.
                    </div>
                <?php endif; ?>
                <div class="row align-items-end">
                    <div class="col-md-8">
                        <div class="form-group">
                            <label class="form-label-custom">Style Number</label>
                            <input type="text" class="form-control form-control-custom" id="style" name="style" 
                                   placeholder="Enter style number to search" 
                                   value="<?php echo isset($_POST['style']) ? htmlspecialchars($_POST['style']) : ''; ?>" 
                                   required>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <button type="submit" name="search_style" class="btn btn-search btn-block">
                            <i class="fas fa-search"></i> Search
                        </button>
                    </div>
                </div>
            </div>
        </form>

        <!-- Results Form -->
        <?php if (!empty($searchResults)): ?>
            <?php
            // Calculate statistics by type
            $totalCards = count($searchResults);
            $typeStats = [];
            $sentCount = 0;
            
            foreach ($searchResults as $result) {
                $type = $result['type'];
                if (!isset($typeStats[$type])) {
                    $typeStats[$type] = 0;
                }
                $typeStats[$type]++;
                if ($result['already_sent']) $sentCount++;
            }
            ?>
            
            <!-- Statistics Bar -->
            <div class="stats-bar">
                <div class="stat-item">
                    <div class="stat-label">Total Cards</div>
                    <div class="stat-value"><?php echo $totalCards; ?></div>
                </div>
                <?php foreach ($typeStats as $type => $count): ?>
                <div class="stat-item">
                    <div class="stat-label"><?php echo htmlspecialchars($type); ?> Items</div>
                    <div class="stat-value"><?php echo $count; ?></div>
                </div>
                <?php endforeach; ?>
                <div class="stat-item">
                    <div class="stat-label">Already Sent</div>
                    <div class="stat-value" style="color: #ffc107;"><?php echo $sentCount; ?></div>
                </div>
            </div>

            <form method="POST" action="" id="challan_form">
                <input type="hidden" name="style" value="<?php echo htmlspecialchars($_POST['style']); ?>">
                
                <div class="form-section">
                    <h4><i class="fas fa-boxes"></i> Available Items - Separated by Type</h4>
                    
                    <!-- Filter Buttons -->
                    <div class="filter-section">
                        <div style="margin-bottom: 10px; font-weight: 600; color: #667eea;">
                            <i class="fas fa-filter"></i> Filter by Type:
                        </div>
                        <div class="filter-buttons">
                            <button type="button" class="filter-btn all active" onclick="filterCards('all')">
                                <i class="fas fa-th"></i> Show All (<?php echo $totalCards; ?>)
                            </button>
                            <?php foreach ($typeStats as $type => $count): ?>
                            <button type="button" class="filter-btn <?php echo strtolower($type); ?>" onclick="filterCards('<?php echo strtolower($type); ?>')">
                                <i class="fas fa-<?php echo $type == 'Print' ? 'print' : ($type == 'Emb' ? 'palette' : 'tshirt'); ?>"></i> 
                                <?php echo htmlspecialchars($type); ?> Only (<?php echo $count; ?>)
                            </button>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- Select All Options -->
                    <div class="select-all-container">
                        <div class="select-all-item">
                            <input type="checkbox" id="select_all_cuts" onchange="toggleAllCuts()">
                            <label for="select_all_cuts">Select All Visible</label>
                        </div>
                        <?php foreach ($typeStats as $type => $count): ?>
                        <div class="select-all-item">
                            <input type="checkbox" id="select_all_<?php echo strtolower($type); ?>" 
                                   onchange="toggleTypeCards('<?php echo strtolower($type); ?>')">
                            <label for="select_all_<?php echo strtolower($type); ?>">
                                Select All <?php echo htmlspecialchars($type); ?>
                            </label>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    
                    <div class="cut-grid">
                        <?php foreach ($searchResults as $result): ?>
                            <div class="cut-card-wrapper" data-type="<?php echo strtolower($result['type']); ?>">
                                <div class="cut-card <?php echo strtolower($result['type']); ?>-type <?php echo $result['already_sent'] ? 'already-sent' : ''; ?>" onclick="toggleCutCard(this)">
                                    <?php if ($result['already_sent']): ?>
                                        <span class="sent-badge">
                                            <i class="fas fa-check-circle"></i>
                                            <strong>Already sent to</strong><br>
                                            <?php echo htmlspecialchars($result['delivery_to'] ?: 'Unknown'); ?>
                                        </span>
                                    <?php endif; ?>
                                    
                                    <div class="cut-card-header">
                                        <input class="cut-checkbox cut-selector" type="checkbox" 
                                               name="selected_cuts[]" 
                                               value="<?php echo htmlspecialchars($result['color'] . '|' . $result['cut_num'] . '|' . $result['type']); ?>" 
                                               id="cut_<?php echo htmlspecialchars($result['color'] . '_' . $result['cut_num'] . '_' . $result['type']); ?>"
                                               data-type="<?php echo strtolower($result['type']); ?>"
                                               onclick="event.stopPropagation();">
                                        <div class="cut-number">
                                            Cut #<?php echo htmlspecialchars($result['cut_num']); ?>
                                            <span class="type-badge <?php echo strtolower($result['type']); ?>">
                                                <?php echo htmlspecialchars($result['type']); ?>
                                            </span>
                                        </div>
                                    </div>
                                    
                                    <div class="cut-details">
                                        <div class="detail-row">
                                            <span class="detail-label">Buyer:</span>
                                            <span class="detail-value"><?php echo htmlspecialchars($result['buyer']); ?></span>
                                        </div>
                                        <div class="detail-row">
                                            <span class="detail-label">Color:</span>
                                            <span class="detail-value"><?php echo htmlspecialchars($result['color']); ?></span>
                                        </div>
                                        <div class="detail-row">
                                            <span class="detail-label">Item:</span>
                                            <span class="detail-value"><?php echo htmlspecialchars($result['item']); ?></span>
                                        </div>
                                        <div class="detail-row">
                                            <span class="detail-label">Parts:</span>
                                            <span class="detail-value"><?php echo htmlspecialchars($result['parts']); ?></span>
                                        </div>
                                        <div class="detail-row">
                                            <span class="detail-label">Item Type:</span>
                                            <span class="detail-value">
                                                <?php if ($result['is_set']): ?>
                                                    <span class="badge badge-set"><i class="fas fa-cubes"></i> Set (Multi-Part)</span>
                                                <?php else: ?>
                                                    <span class="badge badge-pcs"><i class="fas fa-cube"></i> Pcs (Single Part)</span>
                                                <?php endif; ?>
                                            </span>
                                        </div>
                                        <div class="detail-row">
                                            <span class="detail-label">Total Quantity:</span>
                                            <span class="detail-value">
                                                <span class="<?php echo $result['is_set'] ? 'quantity-set' : 'quantity-pcs'; ?>">
                                                    <?php echo number_format($result['total_qty']); ?>
                                                    <?php if ($result['is_set']): ?>
                                                        Sets
                                                    <?php else: ?>
                                                        Pcs
                                                    <?php endif; ?>
                                                </span>
                                            </span>
                                        </div>
                                        
                                        <?php if ($result['already_sent']): ?>
                                            <div class="sent-info">
                                                <strong><i class="fas fa-info-circle"></i> Delivery History:</strong>
                                                <?php echo htmlspecialchars($result['sent_info']); ?>
                                                <div class="delivery-address">
                                                    <i class="fas fa-map-marker-alt"></i> Delivered to: <?php echo htmlspecialchars($result['delivery_to'] ?: 'Unknown'); ?>
                                                </div>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Delivery Details -->
                <div class="form-section">
                    <h4><i class="fas fa-shipping-fast"></i> Delivery Details</h4>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label-custom">Delivery To (Address)</label>
                                <input type="text" class="form-control form-control-custom" 
                                       name="delivery_to" 
                                       placeholder="e.g., KB Printing, Tanjl Emb, etc." required>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                <label class="form-label-custom">Bag Quantity</label>
                                <input type="number" class="form-control form-control-custom" 
                                       name="bag_qty" 
                                       placeholder="Enter bag quantity" min="1" value="1">
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                <label class="form-label-custom">Challan Date</label>
                                <input type="text" class="form-control form-control-custom" 
                                       id="challan_date" name="challan_date" 
                                       placeholder="Select date" 
                                       value="<?php echo date('d-m-Y'); ?>" required>
                            </div>
                        </div>
                    </div>
                    <div class="alert alert-info" style="margin-top: 15px;">
                        <i class="fas fa-info-circle"></i> <strong>Tip:</strong> Select only cards of the same type (e.g., all Print or all Emb) when sending to a specific destination.
                    </div>
                </div>

                <!-- Generate Button -->
                <button type="submit" name="generate_challan" class="btn btn-generate">
                    <i class="fas fa-file-pdf"></i> Generate Challan for Selected Items
                </button>
            </form>
        <?php endif; ?>
    </div>

    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://code.jquery.com/ui/1.13.2/jquery-ui.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/popper.js@1.16.1/dist/umd/popper.min.js"></script>
    <script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/js/bootstrap.min.js"></script>
    
    <script>
        // Filter cards by type
        function filterCards(type) {
            const allCards = document.querySelectorAll('.cut-card-wrapper');
            const filterButtons = document.querySelectorAll('.filter-btn');
            
            // Update active button
            filterButtons.forEach(btn => btn.classList.remove('active'));
            event.target.closest('.filter-btn').classList.add('active');
            
            // Show/hide cards
            allCards.forEach(card => {
                if (type === 'all' || card.dataset.type === type) {
                    card.style.display = 'block';
                } else {
                    card.style.display = 'none';
                }
            });
            
            updateSelectAllState();
        }

        // Toggle all visible cards
        function toggleAllCuts() {
            const selectAllCheckbox = document.getElementById('select_all_cuts');
            const visibleCards = document.querySelectorAll('.cut-card-wrapper[style="display: block;"], .cut-card-wrapper:not([style*="display: none"])');
            
            visibleCards.forEach(wrapper => {
                const checkbox = wrapper.querySelector('.cut-selector');
                const card = wrapper.querySelector('.cut-card');
                checkbox.checked = selectAllCheckbox.checked;
                
                if (selectAllCheckbox.checked) {
                    card.classList.add('selected');
                } else {
                    card.classList.remove('selected');
                }
            });
        }

        // Toggle cards by type
        function toggleTypeCards(type) {
            const selectTypeCheckbox = document.getElementById('select_all_' + type);
            const typeCards = document.querySelectorAll('.cut-card-wrapper[data-type="' + type + '"]');
            
            typeCards.forEach(wrapper => {
                const checkbox = wrapper.querySelector('.cut-selector');
                const card = wrapper.querySelector('.cut-card');
                checkbox.checked = selectTypeCheckbox.checked;
                
                if (selectTypeCheckbox.checked) {
                    card.classList.add('selected');
                } else {
                    card.classList.remove('selected');
                }
            });
            
            updateSelectAllState();
        }

        // Toggle individual card
        function toggleCutCard(card) {
            const checkbox = card.querySelector('.cut-selector');
            checkbox.checked = !checkbox.checked;
            
            if (checkbox.checked) {
                card.classList.add('selected');
            } else {
                card.classList.remove('selected');
            }
            
            updateSelectAllState();
        }

        // Update select all checkbox states
        function updateSelectAllState() {
            const allCheckboxes = document.querySelectorAll('.cut-selector');
            const allChecked = Array.from(allCheckboxes).every(cb => cb.checked);
            document.getElementById('select_all_cuts').checked = allChecked;
            
            // Update type-specific checkboxes
            const types = <?php echo json_encode(array_keys($typeStats ?? [])); ?>;
            types.forEach(type => {
                const typeCheckboxes = document.querySelectorAll('.cut-selector[data-type="' + type.toLowerCase() + '"]');
                const typeChecked = Array.from(typeCheckboxes).every(cb => cb.checked);
                const selectTypeCheckbox = document.getElementById('select_all_' + type.toLowerCase());
                if (selectTypeCheckbox) {
                    selectTypeCheckbox.checked = typeChecked;
                }
            });
        }

        // Update card styling when checkbox changes
        document.addEventListener('DOMContentLoaded', function() {
            const cutCheckboxes = document.querySelectorAll('.cut-selector');
            cutCheckboxes.forEach(checkbox => {
                checkbox.addEventListener('change', function() {
                    const card = this.closest('.cut-card');
                    if (this.checked) {
                        card.classList.add('selected');
                    } else {
                        card.classList.remove('selected');
                    }
                    updateSelectAllState();
                });
            });
        });
        
        // Auto-focus search field
        window.onload = function() {
            const styleInput = document.getElementById('style');
            if (styleInput) {
                styleInput.focus();
            }
        };
        
        // Autocomplete
        $(function() {
            const urlParams = new URLSearchParams(window.location.search);
            const style = urlParams.get('style');
            const challanGenerated = urlParams.get('challan_generated');
            const autoSearch = urlParams.get('auto_search');

            // Trigger auto-search when:
            //   (a) returning from a real challan generation: ?challan_generated=1&style=XXX
            //   (b) arriving from report red-badge link:       ?auto_search=1&style=XXX
            if (style && (challanGenerated || autoSearch)) {
                // Fill the search field
                $('#style').val(style);

                // Clean the URL immediately so this block never fires again on reload.
                // history.replaceState keeps the page but removes the triggering params.
                const cleanUrl = window.location.pathname;
                history.replaceState(null, '', cleanUrl);

                // Submit the search form once
                setTimeout(function() {
                    $('button[name="search_style"]').click();
                }, 100);
            }

            $('#style').autocomplete({
                source: function(request, response) {
                    $.ajax({
                        url: "search_style_CutColorHints.php",
                        dataType: "json",
                        data: { 
                            term: request.term,
                            format: 'style-only'
                        },
                        success: function(data) {
                            response(data);
                        }
                    });
                },
                minLength: 1
            });
            
            // Initialize datepicker
            $('#challan_date').datepicker({
                dateFormat: 'dd-mm-yy',
                changeMonth: true,
                changeYear: true,
                showButtonPanel: true,
                maxDate: '+1y',
                minDate: '-1y'
            });
        });
    </script>
</body>
</html>