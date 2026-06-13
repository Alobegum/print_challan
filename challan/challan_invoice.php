<?php
session_start();

// Database connections
$conn = mysqli_connect("localhost", "root", "", "textile_db");
$conn_challan = mysqli_connect("localhost", "root", "", "challan_tracking_db");

if (!$conn || !$conn_challan) {
    die("Connection failed: " . mysqli_connect_error());
}

$isViewMode = false;
$selectedData = [];
$preparedByName = "";
$userSignatures = [];
$warnings = [];

// Show warnings if any (from challan_ui.php)
if (isset($_SESSION['challan_data']['warnings']) && !empty($_SESSION['challan_data']['warnings'])) {
    $warnings = $_SESSION['challan_data']['warnings'];
}

// Function to get user name by ID
function getUserName($conn_challan, $user_id) {
    if (!$user_id) return "Unknown";
    
    $query = "SELECT full_name FROM users WHERE user_id = '$user_id'";
    $result = mysqli_query($conn_challan, $query);
    if ($result && mysqli_num_rows($result) > 0) {
        $row = mysqli_fetch_assoc($result);
        return $row['full_name'];
    }
    return "Unknown";
}

// View existing challan
if (isset($_GET['view'])) {
    $isViewMode = true;
    $challan_number = mysqli_real_escape_string($conn_challan, $_GET['view']);
    
    $query = "SELECT cm.* 
              FROM challan_master cm
              WHERE cm.challan_number = '$challan_number'";
    
    $result = mysqli_query($conn_challan, $query);
    
    if ($result && mysqli_num_rows($result) > 0) {
        $challan = mysqli_fetch_assoc($result);
        
        // Get cuts
        $cuts_query = "SELECT cut_num FROM challan_cuts WHERE challan_id = '" . $challan['challan_id'] . "' ORDER BY cut_num";
        $cuts_result = mysqli_query($conn_challan, $cuts_query);
        $cuts_array = [];
        while ($cut_row = mysqli_fetch_assoc($cuts_result)) {
            $cuts_array[] = $cut_row['cut_num'];
        }
        
        $selectedData['challan_number'] = $challan['challan_number'];
        $selectedData['challan_date'] = date('d-m-Y', strtotime($challan['challan_date']));
        $selectedData['buyer'] = $challan['buyer'];
        $selectedData['style'] = $challan['style'];
        $selectedData['season'] = $challan['season'];
        $selectedData['color'] = $challan['color'];
        $selectedData['item'] = $challan['item'];
        $selectedData['delivery_to'] = $challan['delivery_to'];
        $selectedData['bag_qty'] = $challan['bag_qty'];
        $selectedData['total_bundles'] = $challan['total_bundles'];
        $selectedData['unit_type'] = $challan['unit_type'];
        $selectedData['cuts'] = $cuts_array;
        
        if (!empty($challan['prepared_by'])) {
            $preparedByName = getUserName($conn_challan, $challan['prepared_by']);
        }

        // Signatures...
        $signatureQuery = "SELECT cs.role, cs.signature_data, cs.signature_path, cs.user_id, u.full_name 
                          FROM challan_signatures cs
                          LEFT JOIN users u ON cs.user_id = u.user_id
                          WHERE cs.challan_id = '" . $challan['challan_id'] . "'
                          ORDER BY cs.signed_at";
        
        $signatureResult = mysqli_query($conn_challan, $signatureQuery);
        
        while ($sig = mysqli_fetch_assoc($signatureResult)) {
            $role = $sig['role'];
            $signature = !empty($sig['signature_path']) && file_exists($sig['signature_path']) 
                         ? $sig['signature_path'] 
                         : (!empty($sig['signature_data']) ? $sig['signature_data'] : null);
            
            if ($signature) {
                if ($role == 'Preparer') $userSignatures['prepared_by'] = $signature;
                elseif ($role == 'Receiver') $userSignatures['received_by'] = $signature;
                elseif ($role == 'Department_Head') $userSignatures['dept_head'] = $signature;
                elseif ($role == 'Approver') $userSignatures['approved_by'] = $signature;
            }
        }
        
        $selectedData['is_combined_part'] = ($challan['unit_type'] == 'Set');

        // Items
        $items_query = "
            SELECT part, type, size, quantity
            FROM challan_items
            WHERE challan_id = " . intval($challan['challan_id']) . "
            ORDER BY part,
                CASE WHEN size REGEXP '^[0-9]' THEN CAST(size AS UNSIGNED)
                     ELSE FIELD(UPPER(size), 'XXS','XS','S','M','L','XL','XXL','2XL','3XL','4XL') END";
        
        $items_result = mysqli_query($conn_challan, $items_query);
        $selectedData['data'] = [];
        while ($item = mysqli_fetch_assoc($items_result)) {
            $selectedData['data'][] = [
                'part'     => $item['part'],
                'type'     => $item['type'],
                'size'     => $item['size'],
                'total_qty'=> $item['quantity']
            ];
        }
    } else {
        die("Challan not found!");
    }
}
// New challan generation from session
elseif (isset($_SESSION['challan_data'])) {
    $challanData = $_SESSION['challan_data'];
    $style = $challanData['style'];
    $selectedCuts = $challanData['selected_cuts'];          // now array of [color, cut_num, type]
    $delivery_to = $challanData['delivery_to'];
    $bag_qty = $challanData['bag_qty'];
    $challan_date = $challanData['challan_date'];
    
    $logged_in_user_id = isset($_SESSION['user_id']) ? $_SESSION['user_id'] : null;
    if ($logged_in_user_id) {
        $preparedByName = getUserName($conn_challan, $logged_in_user_id);
    }

    // Generate challan number
    mysqli_query($conn_challan, "CALL sp_generate_challan_number(@challan_number)");
    $result = mysqli_query($conn_challan, "SELECT @challan_number as challan_number");
    $challan_row = mysqli_fetch_assoc($result);
    $challan_number = $challan_row['challan_number'];

    // Extract cut numbers for display
    $cutNumbers = array_map(function($item) { return $item['cut_num']; }, $selectedCuts);

    // Build condition with type filter
    $conditions = [];
    foreach ($selectedCuts as $cut) {
        $color   = mysqli_real_escape_string($conn, $cut['color']);
        $cutNum  = mysqli_real_escape_string($conn, $cut['cut_num']);
        $typeVal = mysqli_real_escape_string($conn, $cut['type']);
        
        $conditions[] = "(bd.cut_num = '$cutNum' AND bd.color = '$color' AND bd.type = '$typeVal')";
    }

    if (empty($conditions)) {
        die("No valid cuts selected.");
    }

    $condition_str = implode(' OR ', $conditions);

    $query = "
    SELECT 
        bd.style,
        bd.season,
        bd.buyer,
        bd.color,
        bd.item,
        bd.part,
        bd.type,
        bd.size,
        SUM(bd.qty) AS total_qty
    FROM bundle_data bd
    WHERE bd.style = '$style'
      AND ($condition_str)
    GROUP BY 
        bd.style, bd.buyer, bd.color, bd.item, bd.part, bd.type, bd.size
    ORDER BY 
        bd.part,
        CASE
            WHEN bd.size REGEXP '^[0-9]' THEN CAST(bd.size AS UNSIGNED)
            ELSE FIELD(UPPER(bd.size), 'XXS','XS','S','M','L','XL','XXL','2XL','3XL','4XL')
        END
    ";

    $result = mysqli_query($conn, $query);

    $selectedData = [
        'cuts'         => $cutNumbers,
        'cuts_full'    => $selectedCuts,
        'delivery_to'  => $delivery_to,
        'bag_qty'      => $bag_qty,
        'challan_date' => $challan_date,
        'challan_number'=> $challan_number,
        'data'         => []
    ];

    if ($result && mysqli_num_rows($result) > 0) {
        $firstRow = mysqli_fetch_assoc($result);
        $selectedData['buyer'] = $firstRow['buyer'];
        $selectedData['style'] = $firstRow['style'];
        $selectedData['item']  = $firstRow['item'];
        $selectedData['season']= $firstRow['season'];
        
        // Colors
        $uniqueColors = array_unique(array_column($selectedCuts, 'color'));
        $selectedData['color'] = (count($uniqueColors) > 1) 
            ? implode(', ', $uniqueColors) 
            : $firstRow['color'];

        mysqli_data_seek($result, 0);
        while ($row = mysqli_fetch_assoc($result)) {
            $selectedData['data'][] = $row;
        }

        // Total bundles calculation (per selected cut + type)
        $totalBundlesAllCuts = 0;
        foreach ($selectedCuts as $cut) {
            $cutNum = mysqli_real_escape_string($conn, $cut['cut_num']);
            $color  = mysqli_real_escape_string($conn, $cut['color']);
            $type   = mysqli_real_escape_string($conn, $cut['type']);

            $query_bundles = "SELECT COUNT(DISTINCT bd.bundle) as total_bundles
                             FROM bundle_data bd
                             WHERE bd.style = '$style' 
                               AND bd.cut_num = '$cutNum'
                               AND bd.color = '$color'
                               AND bd.type = '$type'";
            
            $result_bundles = mysqli_query($conn, $query_bundles);
            if ($result_bundles && mysqli_num_rows($result_bundles) > 0) {
                $bundle_row = mysqli_fetch_assoc($result_bundles);
                $totalBundlesAllCuts += $bundle_row['total_bundles'];
            }
        }
        
        $selectedData['total_bundles'] = $totalBundlesAllCuts;

        // Determine unit type based on number of unique parts
        $uniqueParts = array_unique(array_column($selectedData['data'], 'part'));
        $partCount = count($uniqueParts);
        
        // If multiple different parts (e.g., BK, FR, SLV) = Set
        // If single part (e.g., only BK) = Pcs
        // Also check if any part contains '+' (e.g., BK+FR written as single part)
        $selectedData['is_combined_part'] = false;
        $selectedData['unit_type'] = 'Pcs';
        
        if ($partCount > 1) {
            // Multiple parts detected (e.g., BK, FR, SLV)
            $selectedData['is_combined_part'] = true;
            $selectedData['unit_type'] = 'Set';
        } else {
            // Check if the single part contains '+' (combined notation)
            foreach ($uniqueParts as $part) {
                if (strpos($part, '+') !== false) {
                    $selectedData['is_combined_part'] = true;
                    $selectedData['unit_type'] = 'Set';
                    break;
                }
            }
        }
        
        // ========================================================================
        // ? FIX: ADD DATABASE INSERT LOGIC HERE
        // ========================================================================
        
        // Calculate total quantity
        $totalQuantity = 0;
        $sizePartQty = [];
        foreach ($selectedData['data'] as $row) {
            $size = $row['size'];
            $part = $row['part'];
            $sizePartQty[$size][$part] = ($sizePartQty[$size][$part] ?? 0) + $row['total_qty'];
        }
        
        foreach ($sizePartQty as $size => $parts) {
            $sizeQty = $selectedData['is_combined_part'] ? min($parts) : array_sum($parts);
            $totalQuantity += $sizeQty;
        }
        
        // Start database transaction
        mysqli_begin_transaction($conn_challan);
        
        try {
            // Prepare escaped values
            $challan_number_esc = mysqli_real_escape_string($conn_challan, $challan_number);
            $style_esc = mysqli_real_escape_string($conn_challan, $selectedData['style']);
            $buyer_esc = mysqli_real_escape_string($conn_challan, $selectedData['buyer']);
            $season_esc = mysqli_real_escape_string($conn_challan, $selectedData['season'] ?? '');
            $color_esc = mysqli_real_escape_string($conn_challan, $selectedData['color']);
            $item_esc = mysqli_real_escape_string($conn_challan, $selectedData['item']);
            $delivery_to_esc = mysqli_real_escape_string($conn_challan, $delivery_to);
            $unit_type_esc = mysqli_real_escape_string($conn_challan, $selectedData['unit_type']);
            
            // Convert date from d-m-Y to Y-m-d format
            $date_parts = explode('-', $challan_date);
            $mysql_date = $date_parts[2] . '-' . $date_parts[1] . '-' . $date_parts[0];
            
            // Ensure numeric values are properly formatted
            $bag_qty_value = intval($bag_qty);
            $total_bundles_value = intval($selectedData['total_bundles']);
            $total_quantity_value = intval($totalQuantity);
            $prepared_by_value = $logged_in_user_id ? intval($logged_in_user_id) : 'NULL';
            
            // 1. INSERT INTO challan_master
            $insert_master = "INSERT INTO challan_master (
                challan_number, challan_date, style, buyer, season, color, 
                item, delivery_to, bag_qty, total_bundles, total_quantity, 
                unit_type, status, prepared_by, generated_at
            ) VALUES (
                '$challan_number_esc',
                '$mysql_date',
                '$style_esc',
                '$buyer_esc',
                '$season_esc',
                '$color_esc',
                '$item_esc',
                '$delivery_to_esc',
                $bag_qty_value,
                $total_bundles_value,
                $total_quantity_value,
                '$unit_type_esc',
                'Sent',
                $prepared_by_value,
                NOW()
            )";
            
            if (!mysqli_query($conn_challan, $insert_master)) {
                throw new Exception("Failed to insert challan_master: " . mysqli_error($conn_challan) . "\n\nSQL: " . $insert_master);
            }
            
            $challan_id = mysqli_insert_id($conn_challan);
            
            // 2. INSERT INTO challan_cuts
            foreach ($cutNumbers as $cut) {
                $cut_esc = mysqli_real_escape_string($conn_challan, $cut);
                $insert_cut = "INSERT INTO challan_cuts (challan_id, cut_num) 
                              VALUES ($challan_id, '$cut_esc')";
                
                if (!mysqli_query($conn_challan, $insert_cut)) {
                    throw new Exception("Failed to insert challan_cuts: " . mysqli_error($conn_challan));
                }
            }
            
            // 3. INSERT INTO challan_items
            foreach ($selectedData['data'] as $item) {
                $part_esc = mysqli_real_escape_string($conn_challan, $item['part']);
                $type_esc = mysqli_real_escape_string($conn_challan, $item['type']);
                $size_esc = mysqli_real_escape_string($conn_challan, $item['size']);
                
                $insert_item = "INSERT INTO challan_items (challan_id, part, type, size, quantity)
                               VALUES ($challan_id, '$part_esc', '$type_esc', '$size_esc', {$item['total_qty']})";
                
                if (!mysqli_query($conn_challan, $insert_item)) {
                    throw new Exception("Failed to insert challan_items: " . mysqli_error($conn_challan));
                }
            }
            
            // 4. INSERT INTO cut_send_history (for each cut/part/type combination)
            // Group by cut/color/part/type and sum quantities to avoid duplicate constraint violations
            $historyEntries = [];
            
            foreach ($selectedCuts as $cut) {
                $cut_num_esc = mysqli_real_escape_string($conn_challan, $cut['cut_num']);
                $cut_color_esc = mysqli_real_escape_string($conn_challan, $cut['color']);
                $cut_type_esc = mysqli_real_escape_string($conn_challan, $cut['type']);
                
                // Aggregate quantities for each part in this cut/type combination
                $partQuantities = [];
                
                foreach ($selectedData['data'] as $item) {
                    // Match items to this cut based on type
                    if ($item['type'] == $cut['type']) {
                        $part = $item['part'];
                        if (!isset($partQuantities[$part])) {
                            $partQuantities[$part] = 0;
                        }
                        $partQuantities[$part] += $item['total_qty'];
                    }
                }
                
                // Insert one row per part (with aggregated quantity)
                foreach ($partQuantities as $part => $totalQty) {
                    $part_esc = mysqli_real_escape_string($conn_challan, $part);
                    
                    // Check if this exact combination already exists (duplicate send check)
                    $check_duplicate = "SELECT id FROM cut_send_history 
                                       WHERE style = '$style_esc' 
                                       AND color = '$cut_color_esc'
                                       AND cut_num = '$cut_num_esc'
                                       AND part = '$part_esc'
                                       AND type = '$cut_type_esc'
                                       AND status = 'Sent'";
                    
                    $dup_result = mysqli_query($conn_challan, $check_duplicate);
                    
                    if (mysqli_num_rows($dup_result) > 0) {
                        // This cut/part/type was already sent - skip or handle as needed
                        // Option 1: Skip silently (current behavior)
                        continue;
                        
                        // Option 2: Throw error (uncomment below)
                        // throw new Exception("Cut $cut_num_esc - $part ($cut_type_esc) was already sent previously.");
                    }
                    
                    $insert_history = "INSERT INTO cut_send_history (
                        challan_id, challan_number, style, cut_num, color,
                        part, type, quantity, delivery_to, send_date, status
                    ) VALUES (
                        $challan_id, 
                        '$challan_number_esc', 
                        '$style_esc', 
                        '$cut_num_esc',
                        '$cut_color_esc', 
                        '$part_esc', 
                        '$cut_type_esc',
                        $totalQty, 
                        '$delivery_to_esc',
                        '$mysql_date', 
                        'Sent'
                    )";
                    
                    if (!mysqli_query($conn_challan, $insert_history)) {
                        throw new Exception("Failed to insert cut_send_history: " . mysqli_error($conn_challan));
                    }
                }
            }
            
            // Commit transaction
            mysqli_commit($conn_challan);
            
            // Clear session after successful insert
            unset($_SESSION['challan_data']);
            
            // Success message
            $_SESSION['success_message'] = "Challan $challan_number generated and saved successfully!";
            
        } catch (Exception $e) {
            // Rollback on error
            mysqli_rollback($conn_challan);
            
            // Create detailed error message
            $error_details = "Error: " . $e->getMessage();
            
            // Store error and redirect
            $_SESSION['error_message'] = $error_details;
            
            // For debugging - you can comment this out in production
            die("<div style='padding:20px; background:#fee; border:2px solid #c00; margin:20px; font-family:monospace;'>
                <h2>Database Insert Error</h2>
                <p><strong>Message:</strong> " . htmlspecialchars($e->getMessage()) . "</p>
                <p><strong>File:</strong> " . __FILE__ . "</p>
                <p><strong>Line:</strong> " . $e->getLine() . "</p>
                <hr>
                <p><a href='challan_ui.php'>? Back to Generate Challan</a></p>
            </div>");
        }
        
        // ========================================================================
        // ? END OF DATABASE INSERT FIX
        // ========================================================================
    }
}
else {
    die("No challan data found. Please generate from challan_ui.php");
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Print & Embroidery Challan - <?php echo htmlspecialchars($selectedData['challan_number'] ?? 'New'); ?></title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    
    <style>
        body { background: white; font-family: 'Segoe UI', sans-serif; }
        .challan-container {
            max-width: 1000px;
            margin: 0 auto;
            padding: 30px;
            border: 2px solid #000;
        }
        .challan-header { text-align: center; margin-bottom: 30px; }
        .challan-header h1 { margin: 0; font-size: 2.2rem; }
        .challan-number {
            font-size: 1.6rem;
            font-weight: bold;
            text-align: right;
            margin: 15px 0;
        }
        .challan-info-row {
            display: flex;
            flex-wrap: wrap;
            margin-bottom: 12px;
            font-size: 1.1rem;
        }
        .challan-info-item {
            flex: 1;
            min-width: 200px;
        }
        .challan-info-label {
            font-weight: bold;
            margin-right: 8px;
        }
        .challan-table {
            width: 100%;
            border-collapse: collapse;
            margin: 30px 0;
        }
        .challan-table th, .challan-table td {
            border: 1px solid #000;
            padding: 10px;
            text-align: center;
        }
        .challan-table th {
            background: #f0f0f0;
            font-weight: bold;
        }
        .goods-desc {
            position: relative;
            text-align: left;
            vertical-align: top;
        }
        .watermark {
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%) rotate(-45deg);
            font-size: 1.5rem;
            color: rgba(0,0,0,0.41);
            font-weight: bold;
            pointer-events: none;
            white-space: nowrap;
        }
        .signature-container {
            text-align: center;
            margin-top: 60px;
        }
        .signature-line {
            width: 180px;
            height: 2px;
            background: #000;
            margin: 0 auto 8px;
        }
        .signature-image {
            max-height: 60px;
            max-width: 140px;
            
        }
        .no-print { margin: 20px 0; text-align: center; }
        .alert-warning {
            margin: 20px 0;
            padding: 15px;
            border-left: 5px solid #ffc107;
            background: #fff3cd;
        }

        @media print {
            .no-print { display: none !important; }
            body { margin: 0; padding: 0; }
            .challan-container { border: none; padding: 0; }
            @page { margin: 1cm; }
        }
    </style>
</head>
<body>

<div class="no-print text-center mb-4">
    <button onclick="window.print()" class="btn btn-primary btn-lg mr-3">
        <i class="fas fa-print"></i> Print Challan
    </button>
    <?php if (!$isViewMode): ?>
        <a href="challan_ui.php" class="btn btn-secondary btn-lg">
            <i class="fas fa-arrow-left"></i> Back to Generate
        </a>
    <?php endif; ?>
</div>

<?php if (!empty($warnings) && !$isViewMode): ?>
    <div class="alert alert-warning mx-auto" style="max-width:1000px;">
        <strong>Warning ? Some selected items were already sent in previous challans:</strong><br>
        <?php echo implode('<br>', array_map('htmlspecialchars', $warnings)); ?>
    </div>
<?php endif; ?>

<?php if (isset($_SESSION['success_message'])): ?>
    <div class="alert alert-success mx-auto no-print" style="max-width:1000px;">
        <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($_SESSION['success_message']); unset($_SESSION['success_message']); ?>
    </div>
<?php endif; ?>

<div class="challan-container">
    <div class="challan-header">
        <h1>Meek Knit LTD</h1>
        <h3>Chowdhury City Tower, Vogra.</h3>
        <h2 style="font-weight:bold; margin-top:20px;">Print & Embroidery Challan</h2>
    </div>

    <div class="challan-number">
        Challan No: <?php echo htmlspecialchars($selectedData['challan_number']); ?>
    </div>

    <div class="challan-info">
        <div class="challan-info-row">
            <div class="challan-info-item">
                <span class="challan-info-label">Buyer:</span>
                <?php echo htmlspecialchars($selectedData['buyer']); ?>
            </div>
            <div class="challan-info-item">
                <span class="challan-info-label">Style:</span>
                <?php echo htmlspecialchars($selectedData['style']); ?>
            </div>
            <div class="challan-info-item">
                <span class="challan-info-label">Season:</span>
                <?php echo htmlspecialchars($selectedData['season'] ?? '-'); ?>
            </div>
            <div class="challan-info-item">
                <span class="challan-info-label">Date:</span>
                <?php echo htmlspecialchars($selectedData['challan_date']); ?>
            </div>
        </div>

        <div class="challan-info-row">
            <div class="challan-info-item" style="flex:2;">
                <span class="challan-info-label">Delivery to:</span>
                <?php echo htmlspecialchars($selectedData['delivery_to']); ?>
            </div>
            <div class="challan-info-item">
                <span class="challan-info-label">Cut Ref:</span>
                <?php 
                if (!empty($selectedData['cuts'])) {
                    sort($selectedData['cuts'], SORT_NUMERIC);
                    echo implode(', ', array_map('htmlspecialchars', $selectedData['cuts']));
                } else {
                    echo "N/A";
                }
                ?>
            </div>
        </div>

        <div class="challan-info-row">
            <div class="challan-info-item">
                <span class="challan-info-label">Color<?php echo (strpos($selectedData['color'] ?? '', ',') !== false) ? 's' : ''; ?>:</span>
                <?php echo htmlspecialchars($selectedData['color'] ?? 'N/A'); ?>
            </div>
        </div>
    </div>

    <table class="challan-table">
        <thead>
            <tr>
                <th style="width:40%;">Goods Descriptions</th>
                <th style="width:15%;">Size</th>
                <th style="width:15%;">Qty</th>
                <th style="width:30%;">Remarks</th>
            </tr>
        </thead>
        <tbody>
            <?php
            $sizes = array_unique(array_column($selectedData['data'], 'size'));
            $sizePriority = [
                'XXS'=>1, 'XS'=>2, 'S'=>3, 'M'=>4, 'L'=>5, 'XL'=>6, 'XXL'=>7, '2XL'=>7,
                '3XL'=>8, '4XL'=>9
            ];

            usort($sizes, function($a, $b) use ($sizePriority) {
                // Extract leading number (handles "86/92", "110/116", "122", etc.)
                $getNum = function($s) {
                    if (preg_match('/^(\d+)/', $s, $m)) return (int)$m[1];
                    return null;
                };
                $na = $getNum($a); $nb = $getNum($b);
                if ($na !== null && $nb !== null) return $na - $nb;
                if ($na !== null) return 1;   // numbers come after alpha sizes
                if ($nb !== null) return -1;
                return ($sizePriority[strtoupper($a)] ?? 99) <=> ($sizePriority[strtoupper($b)] ?? 99);
            });

            $sizeQty = [];
            $totalQty = 0;

            $sizePartQty = [];
            foreach ($selectedData['data'] as $row) {
                $size = $row['size'];
                $part = $row['part'];
                $sizePartQty[$size][$part] = ($sizePartQty[$size][$part] ?? 0) + $row['total_qty'];
            }

            foreach ($sizePartQty as $size => $parts) {
                $sizeQty[$size] = $selectedData['is_combined_part'] ? min($parts) : array_sum($parts);
                $totalQty += $sizeQty[$size];
            }

            $uniqueParts = array_unique(array_column($selectedData['data'], 'part'));
            $watermarkParts = implode(' + ', $uniqueParts);

            foreach ($sizes as $index => $size):
            ?>
            <tr>
                <?php if ($index === 0): ?>
                <td class="goods-desc" rowspan="<?php echo count($sizes); ?>">
                    <div class="watermark"><?php echo htmlspecialchars($watermarkParts); ?></div>
                </td>
                <?php endif; ?>
                <td><?php echo htmlspecialchars($size); ?></td>
                <td><?php echo htmlspecialchars($sizeQty[$size] ?? 0); ?></td>
                <?php if ($index === 0): ?>
                <td rowspan="<?php echo count($sizes); ?>" style="vertical-align:top; padding-top:25px;">
                    <div><strong>Bundle</strong> = <?php echo $selectedData['total_bundles']; ?></div><br><br>
                    <div><strong>Bag</strong> = <?php echo htmlspecialchars($selectedData['bag_qty']); ?></div>
                </td>
                <?php endif; ?>
            </tr>
            <?php endforeach; ?>

            <tr>
                <td colspan="2" style="text-align:center; font-weight:bold;">Total</td>
                <td style="font-weight:bold;"><?php echo $totalQty . ' ' . $selectedData['unit_type']; ?></td>
                <td></td>
            </tr>
        </tbody>
    </table>

    <div class="challan-footer">
        <div class="row">
            <div class="col-3 signature-container">
                <?php if (isset($userSignatures['prepared_by'])): ?>
                    <img src="<?php echo htmlspecialchars($userSignatures['prepared_by']); ?>" class="signature-image" alt="Prepared by">
                <?php endif; ?>
                <div class="signature-line"></div>
                <div>Prepared by</div>
            </div>
            <div class="col-3 signature-container">
                <?php if (isset($userSignatures['received_by'])): ?>
                    <img src="<?php echo htmlspecialchars($userSignatures['received_by']); ?>" class="signature-image" alt="Received by">
                <?php endif; ?>
                <div class="signature-line"></div>
                <div>Received by</div>
            </div>
            <div class="col-3 signature-container">
                <?php if (isset($userSignatures['dept_head'])): ?>
                    <img src="<?php echo htmlspecialchars($userSignatures['dept_head']); ?>" class="signature-image" alt="Dept. Head">
                <?php endif; ?>
                <div class="signature-line"></div>
                <div>Dept.Head</div>
            </div>
            <div class="col-3 signature-container">
                <?php if (isset($userSignatures['approved_by'])): ?>
                    <img src="<?php echo htmlspecialchars($userSignatures['approved_by']); ?>" class="signature-image" alt="Approved by">
                <?php endif; ?>
                <div class="signature-line"></div>
                <div>Approved by</div>
            </div>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/js/bootstrap.min.js"></script>
</body>
</html>