<?php
session_start();

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

// Check if user has permission (Preparer or Admin only)
$user_role = $_SESSION['role'] ?? '';
if ($user_role != 'Preparer' && $user_role != 'Admin') {
    die("Access denied. Only Preparers and Admins can access this page.");
}

$conn = mysqli_connect("localhost", "root", "", "textile_db");
$conn_challan = mysqli_connect("localhost", "root", "", "challan_tracking_db");

if (!$conn || !$conn_challan) {
    die("Connection failed: " . mysqli_connect_error());
}

$user_id = $_SESSION['user_id'];
$user_name = $_SESSION['full_name'];

// Get filter parameters
$filter_style = isset($_GET['style']) ? mysqli_real_escape_string($conn, $_GET['style']) : '';
$filter_buyer = isset($_GET['buyer']) ? mysqli_real_escape_string($conn, $_GET['buyer']) : '';
$filter_color = isset($_GET['color']) ? mysqli_real_escape_string($conn, $_GET['color']) : '';

// Build WHERE clause for filters
$where_conditions = ["(bd.type = 'Print' OR bd.type = 'Emb')"];

if (!empty($filter_style)) {
    $where_conditions[] = "bd.style LIKE '%$filter_style%'";
}
if (!empty($filter_buyer)) {
    $where_conditions[] = "bd.buyer LIKE '%$filter_buyer%'";
}
if (!empty($filter_color)) {
    $where_conditions[] = "bd.color LIKE '%$filter_color%'";
}

$where_clause = implode(' AND ', $where_conditions);

// Query to get unsent cuts with color grouping - Added MIN(bd.date) as cut_date
$query = "SELECT DISTINCT 
            bd.style,
            bd.cut_num,
            bd.buyer,
            bd.color,
            bd.item,
            MIN(bd.date) as cut_date,
            GROUP_CONCAT(DISTINCT bd.part ORDER BY bd.part SEPARATOR ', ') as parts,
            GROUP_CONCAT(DISTINCT bd.type ORDER BY bd.type SEPARATOR ', ') as types,
            COUNT(DISTINCT bd.part) as part_count,
            COUNT(DISTINCT bd.bundle) as bundle_count,
            SUM(bd.qty) as total_quantity
          FROM bundle_data bd
          WHERE $where_clause
          AND NOT EXISTS (
              SELECT 1 FROM challan_tracking_db.cut_send_history csh
              WHERE csh.style = bd.style 
              AND csh.cut_num = bd.cut_num
              AND csh.part = bd.part
              AND csh.type = bd.type
              AND csh.status = 'Sent'
          )
          GROUP BY bd.style, bd.cut_num, bd.buyer, bd.color, bd.item
          ORDER BY bd.style, CAST(bd.cut_num AS UNSIGNED), bd.color";

$result = mysqli_query($conn, $query);

// Get statistics
$stats_query = "SELECT 
                    COUNT(DISTINCT CONCAT(style, '-', cut_num)) as total_cuts,
                    COUNT(DISTINCT style) as total_styles,
                    COUNT(DISTINCT buyer) as total_buyers,
                    COUNT(DISTINCT color) as total_colors
                FROM (
                    SELECT DISTINCT bd.style, bd.cut_num, bd.buyer, bd.color
                    FROM bundle_data bd
                    WHERE (bd.type = 'Print' OR bd.type = 'Emb')
                    AND NOT EXISTS (
                        SELECT 1 FROM challan_tracking_db.cut_send_history csh
                        WHERE csh.style = bd.style 
                        AND csh.cut_num = bd.cut_num
                        AND csh.part = bd.part
                        AND csh.type = bd.type
                        AND csh.status = 'Sent'
                    )
                ) as unsent";

$stats_result = mysqli_query($conn, $stats_query);
$stats = mysqli_fetch_assoc($stats_result);

// Get unique buyers for filter
$buyer_query = "SELECT DISTINCT buyer FROM bundle_data WHERE (type = 'Print' OR type = 'Emb') ORDER BY buyer";
$buyer_result = mysqli_query($conn, $buyer_query);

// Get unique colors for filter
$color_query = "SELECT DISTINCT color FROM bundle_data WHERE (type = 'Print' OR type = 'Emb') ORDER BY color";
$color_result = mysqli_query($conn, $color_query);

// Group data by style
$grouped_data = [];
if ($result && mysqli_num_rows($result) > 0) {
    while ($row = mysqli_fetch_assoc($result)) {
        $style = $row['style'];
        if (!isset($grouped_data[$style])) {
            $grouped_data[$style] = [
                'buyer' => $row['buyer'],
                'item' => $row['item'],
                'cuts' => []
            ];
        }
        $grouped_data[$style]['cuts'][] = $row;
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
    <title>Unsent Cuts - Ready for Challan</title>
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
            position: relative;
            overflow: hidden;
        }
        
        .stat-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 10px 30px rgba(0,0,0,0.15);
        }
        
        .stat-card.blue { border-left-color: #667eea; }
        .stat-card.green { border-left-color: #28a745; }
        .stat-card.orange { border-left-color: #ffc107; }
        .stat-card.purple { border-left-color: #764ba2; }
        
        .stat-card h3 {
            font-size: 2.5rem;
            font-weight: 700;
            margin-bottom: 5px;
            color: #333;
        }
        
        .stat-card p {
            color: #6c757d;
            margin: 0;
        }
        
        .stat-card i {
            position: absolute;
            right: 20px;
            bottom: 20px;
            font-size: 3rem;
            opacity: 0.2;
        }
        
        .content-card {
            background: white;
            border-radius: 15px;
            padding: 30px;
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
            margin-bottom: 30px;
        }
        
        .filter-section {
            background: #f8f9fa;
            padding: 20px;
            border-radius: 10px;
            margin-bottom: 20px;
        }
        
        .style-section {
            background: #fff;
            border-radius: 12px;
            padding: 25px;
            margin-bottom: 25px;
            box-shadow: 0 3px 10px rgba(0,0,0,0.08);
            border-left: 5px solid #667eea;
        }
        
        .style-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            padding-bottom: 15px;
            border-bottom: 2px solid #f0f0f0;
        }
        
        .style-title {
            display: flex;
            align-items: center;
            gap: 15px;
        }
        
        .style-number {
            font-size: 1.5rem;
            font-weight: 700;
            color: #667eea;
        }
        
        .style-info-badge {
            background: #e7f3ff;
            color: #667eea;
            padding: 5px 15px;
            border-radius: 20px;
            font-size: 0.9rem;
            font-weight: 600;
        }
        
        .cuts-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
            gap: 15px;
        }
        
        .cut-card {
            background: #f8f9fa;
            border: 2px solid #e0e0e0;
            border-radius: 10px;
            padding: 18px;
            transition: all 0.3s ease;
            cursor: pointer;
            position: relative;
        }
        
        .cut-card:hover {
            border-color: #667eea;
            transform: translateY(-3px);
            box-shadow: 0 5px 15px rgba(102, 126, 234, 0.2);
        }
        
        .cut-card.selected {
            background: linear-gradient(135deg, rgba(102, 126, 234, 0.1) 0%, rgba(118, 75, 162, 0.1) 100%);
            border-color: #28a745;
            border-width: 3px;
        }
        
        .cut-checkbox {
            position: absolute;
            top: 10px;
            right: 10px;
            width: 24px;
            height: 24px;
            cursor: pointer;
        }
        
        .cut-number {
            font-size: 1.2rem;
            font-weight: 700;
            color: #333;
            margin-bottom: 10px;
        }
        
        .cut-detail {
            display: flex;
            margin-bottom: 6px;
            font-size: 0.9rem;
        }
        
        .cut-label {
            font-weight: 600;
            color: #666;
            min-width: 85px;
        }
        
        .cut-value {
            color: #333;
        }
        
        .badge-custom {
            padding: 4px 10px;
            border-radius: 15px;
            font-size: 0.8rem;
            font-weight: 600;
        }
        
        .create-challan-btn {
            background: linear-gradient(135deg, #28a745 0%, #20c997 100%);
            border: none;
            color: white;
            padding: 12px 30px;
            border-radius: 10px;
            font-weight: 600;
            font-size: 1rem;
            transition: all 0.3s ease;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        
        .create-challan-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(40, 167, 69, 0.4);
            color: white;
            text-decoration: none;
        }
        
        .create-challan-btn:disabled {
            background: #ccc;
            cursor: not-allowed;
            transform: none;
        }
        
        .select-all-section {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 15px 20px;
            border-radius: 10px;
            margin-bottom: 15px;
            display: flex;
            align-items: center;
            gap: 12px;
        }
        
        .select-all-section input[type="checkbox"] {
            width: 22px;
            height: 22px;
            cursor: pointer;
        }
        
        .select-all-section label {
            margin: 0;
            font-weight: 600;
            cursor: pointer;
            font-size: 1.1rem;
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
            .cuts-grid {
                grid-template-columns: 1fr;
            }
            
            .style-header {
                flex-direction: column;
                align-items: flex-start;
                gap: 15px;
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
                        <a class="nav-link" href="unsent_cuts.php">
                            <i class="fas fa-clipboard-list"></i> Unsent Cuts
                        </a>
                    </li>
                    <li class="nav-item">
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
                    <h2><i class="fas fa-clipboard-list"></i> Unsent Cuts - Ready for Challan</h2>
                    <p class="text-muted mb-0">View and create challans for Print & Embroidery cuts that haven't been sent yet</p>
                </div>
                <a href="dashboard.php" class="btn btn-secondary">
                    <i class="fas fa-arrow-left"></i> Dashboard
                </a>
            </div>
        </div>

        <!-- Statistics -->
        <div class="stats-row">
            <div class="stat-card blue">
                <i class="fas fa-cut"></i>
                <h3><?php echo $stats['total_cuts']; ?></h3>
                <p>Unsent Cuts</p>
            </div>
            <div class="stat-card green">
                <i class="fas fa-layer-group"></i>
                <h3><?php echo $stats['total_styles']; ?></h3>
                <p>Styles Ready</p>
            </div>
            <div class="stat-card orange">
                <i class="fas fa-user-tie"></i>
                <h3><?php echo $stats['total_buyers']; ?></h3>
                <p>Buyers</p>
            </div>
            <div class="stat-card purple">
                <i class="fas fa-palette"></i>
                <h3><?php echo $stats['total_colors']; ?></h3>
                <p>Colors</p>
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
                        <div class="col-md-3">
                            <select class="form-control" name="buyer">
                                <option value="">All Buyers</option>
                                <?php while ($buyer = mysqli_fetch_assoc($buyer_result)): ?>
                                    <option value="<?php echo htmlspecialchars($buyer['buyer']); ?>"
                                            <?php echo ($filter_buyer == $buyer['buyer']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($buyer['buyer']); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <select class="form-control" name="color">
                                <option value="">All Colors</option>
                                <?php while ($color = mysqli_fetch_assoc($color_result)): ?>
                                    <option value="<?php echo htmlspecialchars($color['color']); ?>"
                                            <?php echo ($filter_color == $color['color']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($color['color']); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <div class="btn-group w-100">
                                <button type="submit" class="btn btn-primary">
                                    <i class="fas fa-filter"></i> Filter
                                </button>
                                <a href="unsent_cuts.php" class="btn btn-secondary">
                                    <i class="fas fa-redo"></i>
                                </a>
                            </div>
                        </div>
                    </div>
                </form>
            </div>

            <?php if (empty($grouped_data)): ?>
                <div class="empty-state">
                    <i class="fas fa-check-double"></i>
                    <h4>All Cuts Have Been Sent!</h4>
                    <p>There are no pending cuts that need to be sent for Print & Embroidery.</p>
                    <a href="pending_deliveries.php" class="btn btn-primary mt-3">
                        <i class="fas fa-truck"></i> View Pending Deliveries
                    </a>
                </div>
            <?php else: ?>
                <!-- Style Sections -->
                <?php foreach ($grouped_data as $style => $style_data): ?>
                    <div class="style-section">
                        <div class="style-header">
                            <div class="style-title">
                                <span class="style-number">Style: <?php echo htmlspecialchars($style); ?></span>
                                <span class="style-info-badge">
                                    <i class="fas fa-user-tie"></i> <?php echo htmlspecialchars($style_data['buyer']); ?>
                                </span>
                                <span class="style-info-badge">
                                    <i class="fas fa-tshirt"></i> <?php echo htmlspecialchars($style_data['item']); ?>
                                </span>
                                <span class="badge badge-primary badge-custom">
                                    <?php echo count($style_data['cuts']); ?> Cuts
                                </span>
                            </div>
                            <button class="create-challan-btn" 
                                    onclick="createChallanForStyle('<?php echo htmlspecialchars($style); ?>')"
                                    id="btn-<?php echo htmlspecialchars($style); ?>"
                                    disabled>
                                <i class="fas fa-plus-circle"></i> Create Challan (0 selected)
                            </button>
                        </div>

                        <!-- Select All for this style -->
                        <div class="select-all-section">
                            <input type="checkbox" 
                                   id="selectAll-<?php echo htmlspecialchars($style); ?>"
                                   onchange="toggleAllCutsForStyle('<?php echo htmlspecialchars($style); ?>')">
                            <label for="selectAll-<?php echo htmlspecialchars($style); ?>">
                                Select All Cuts for Style <?php echo htmlspecialchars($style); ?>
                            </label>
                        </div>

                        <!-- Cuts Grid -->
                        <div class="cuts-grid">
                            <?php foreach ($style_data['cuts'] as $cut): ?>
                                <div class="cut-card" 
                                     onclick="toggleCutSelection(this, '<?php echo htmlspecialchars($style); ?>')"
                                     data-style="<?php echo htmlspecialchars($style); ?>"
                                     data-color="<?php echo htmlspecialchars($cut['color']); ?>"
                                     data-cut="<?php echo htmlspecialchars($cut['cut_num']); ?>">
                                    <input type="checkbox" 
                                           class="cut-checkbox cut-<?php echo htmlspecialchars($style); ?>"
                                           onclick="event.stopPropagation();"
                                           onchange="updateSelectionCount('<?php echo htmlspecialchars($style); ?>')">
                                    
                                    <div class="cut-number">
                                        <i class="fas fa-cut"></i> Cut #<?php echo htmlspecialchars($cut['cut_num']); ?>
                                    </div>

                                    <!-- Added Cut Date -->
                                    <div class="cut-detail">
                                        <span class="cut-label">Cut Date:</span>
                                        <span class="cut-value text-primary font-weight-bold">
                                            <?php echo $cut['cut_date'] ? date('d-M-Y', strtotime($cut['cut_date'])) : 'N/A'; ?>
                                        </span>
                                    </div>
                                    
                                    <div class="cut-detail">
                                        <span class="cut-label">Color:</span>
                                        <span class="cut-value"><?php echo htmlspecialchars($cut['color']); ?></span>
                                    </div>
                                    
                                    <div class="cut-detail">
                                        <span class="cut-label">Parts:</span>
                                        <span class="cut-value"><?php echo htmlspecialchars($cut['parts']); ?></span>
                                    </div>
                                    
                                    <div class="cut-detail">
                                        <span class="cut-label">Types:</span>
                                        <span class="cut-value"><?php echo htmlspecialchars($cut['types']); ?></span>
                                    </div>
                                    
                                    <div class="cut-detail">
                                        <span class="cut-label">Part Count:</span>
                                        <span class="badge badge-info badge-custom"><?php echo $cut['part_count']; ?></span>
                                    </div>
                                    
                                    <div class="cut-detail">
                                        <span class="cut-label">Bundles:</span>
                                        <span class="badge badge-success badge-custom"><?php echo $cut['bundle_count']; ?></span>
                                    </div>
                                    
                                    <div class="cut-detail">
                                        <span class="cut-label">Quantity:</span>
                                        <span class="badge badge-warning badge-custom"><?php echo number_format($cut['total_quantity']); ?> pcs</span>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- Form for submitting to challan_ui.php -->
    <form id="challanForm" method="POST" action="challan_ui.php" style="display: none;">
        <input type="hidden" name="style" id="form_style">
        <input type="hidden" name="from_unsent" value="1">
        <input type="hidden" name="selected_cuts" id="form_selected_cuts">
    </form>

    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/js/bootstrap.min.js"></script>
    
    <script>
        function toggleCutSelection(card, style) {
            const checkbox = card.querySelector('.cut-checkbox');
            checkbox.checked = !checkbox.checked;
            
            if (checkbox.checked) {
                card.classList.add('selected');
            } else {
                card.classList.remove('selected');
            }
            
            updateSelectionCount(style);
        }
        
        function toggleAllCutsForStyle(style) {
            const selectAllCheckbox = document.getElementById('selectAll-' + style);
            const cutCheckboxes = document.querySelectorAll('.cut-' + style);
            const cutCards = document.querySelectorAll('.cut-card[data-style="' + style + '"]');
            
            cutCheckboxes.forEach((checkbox, index) => {
                checkbox.checked = selectAllCheckbox.checked;
                if (selectAllCheckbox.checked) {
                    cutCards[index].classList.add('selected');
                } else {
                    cutCards[index].classList.remove('selected');
                }
            });
            
            updateSelectionCount(style);
        }
        
        function updateSelectionCount(style) {
            const selectedCheckboxes = document.querySelectorAll('.cut-' + style + ':checked');
            const count = selectedCheckboxes.length;
            const button = document.getElementById('btn-' + style);
            
            if (count > 0) {
                button.disabled = false;
                button.innerHTML = '<i class="fas fa-plus-circle"></i> Create Challan (' + count + ' selected)';
            } else {
                button.disabled = true;
                button.innerHTML = '<i class="fas fa-plus-circle"></i> Create Challan (0 selected)';
            }
            
            // Update select all checkbox state
            const totalCheckboxes = document.querySelectorAll('.cut-' + style).length;
            const selectAllCheckbox = document.getElementById('selectAll-' + style);
            if(selectAllCheckbox) {
                selectAllCheckbox.checked = (count === totalCheckboxes && count > 0);
            }
        }
        
        function createChallanForStyle(style) {
            const selectedCards = document.querySelectorAll('.cut-card.selected[data-style="' + style + '"]');
            
            if (selectedCards.length === 0) {
                alert('Please select at least one cut to create a challan.');
                return;
            }
            
            // Collect selected cuts with their colors
            const selectedCuts = [];
            selectedCards.forEach(card => {
                const cutNum = card.getAttribute('data-cut');
                const color = card.getAttribute('data-color');
                selectedCuts.push({
                    cut_num: cutNum,
                    color: color
                });
            });
            
            // Set form values
            document.getElementById('form_style').value = style;
            document.getElementById('form_selected_cuts').value = JSON.stringify(selectedCuts);
            
            // Submit form
            document.getElementById('challanForm').submit();
        }
    </script>
</body>
</html>

<?php
mysqli_close($conn);
mysqli_close($conn_challan);
?>