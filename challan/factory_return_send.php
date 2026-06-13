<?php
/**
 * factory_return_send.php
 * ─────────────────────────────────────────────────────────────────────────────
 * ACTION : Print / Emb factory sends processed goods BACK to the cutting floor.
 * FIXED: Quantities are now counted correctly (single count per item for Sets)
 */

session_start();

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$conn      = mysqli_connect("localhost", "root", "", "challan_tracking_db");
if (!$conn) die("DB connection failed: " . mysqli_connect_error());

$user_id   = (int)$_SESSION['user_id'];
$user_role = $_SESSION['role']      ?? '';
$user_name = $_SESSION['full_name'] ?? 'User';

/* ── Ensure migration columns exist (idempotent) ─────────────────────────── */
$safe_alters = [
    "ALTER TABLE challan_master ADD COLUMN IF NOT EXISTS return_status    ENUM('Pending','FactorySent','CuttingReceived') NOT NULL DEFAULT 'Pending'",
    "ALTER TABLE challan_master ADD COLUMN IF NOT EXISTS factory_sent_at   DATETIME     NULL DEFAULT NULL",
    "ALTER TABLE challan_master ADD COLUMN IF NOT EXISTS factory_sent_by   INT          NULL DEFAULT NULL",
    "ALTER TABLE challan_master ADD COLUMN IF NOT EXISTS factory_sent_note VARCHAR(500) NULL DEFAULT NULL",
    "ALTER TABLE challan_master ADD COLUMN IF NOT EXISTS cut_received_at   DATETIME     NULL DEFAULT NULL",
    "ALTER TABLE challan_master ADD COLUMN IF NOT EXISTS cut_received_by   INT          NULL DEFAULT NULL",
    "ALTER TABLE challan_master ADD COLUMN IF NOT EXISTS cut_received_note VARCHAR(500) NULL DEFAULT NULL",
];
foreach ($safe_alters as $sql) @mysqli_query($conn, $sql);

/* ── Helper: generate return challan number ──────────────────────────────── */
function generateReturnNumber($conn) {
    $y = (int)date('Y');
    $m = (int)date('m');
    mysqli_query($conn,
        "INSERT INTO return_challan_sequence (year,month,sequence_number)
         VALUES ($y,$m,1)
         ON DUPLICATE KEY UPDATE sequence_number=sequence_number+1");
    $row = mysqli_fetch_assoc(mysqli_query($conn,
        "SELECT sequence_number FROM return_challan_sequence
         WHERE year=$y AND month=$m"));
    return sprintf('RCN-%04d-%02d-%04d', $y, $m, (int)$row['sequence_number']);
}

/* ── Handle SUBMIT: factory sends back ───────────────────────────────────── */
$message = '';
$msgType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_return'])) {
    $orig_id      = (int)($_POST['challan_id']      ?? 0);
    $return_date  = trim($_POST['return_date']       ?? date('Y-m-d'));
    $factory_note = trim($_POST['factory_note']      ?? '');
    $sizes_qty    = $_POST['sizes'] ?? [];   // ['Part|Type|Size' => qty]

    if ($orig_id <= 0) {
        $message = "Invalid challan.";
        $msgType = "danger";
    } else {
        // Verify challan is Received + still Pending return
        $chk = mysqli_fetch_assoc(mysqli_query($conn,
            "SELECT challan_id, challan_number, style, buyer, color, item,
                    delivery_to, unit_type, return_status
             FROM challan_master
             WHERE challan_id=$orig_id AND status='Received' AND return_status='Pending'"));

        if (!$chk) {
            $message = "Challan not found or already returned.";
            $msgType = "warning";
        } else {
            // Sum total qty - For Sets, we take per size (not multiplied by parts)
            $total_qty = 0;
            $items     = [];
            $processed_sizes = [];
            
            foreach ($sizes_qty as $key => $qty_str) {
                $qty = (int)$qty_str;
                if ($qty <= 0) continue;
                [$part, $type, $size] = explode('|', $key, 3);
                
                // For Set type, only count each size once (not per part)
                if ($chk['unit_type'] == 'Set') {
                    if (!in_array($size, $processed_sizes)) {
                        $processed_sizes[] = $size;
                        $total_qty += $qty;
                    }
                } else {
                    $total_qty += $qty;
                }
                
                $items[] = compact('part', 'type', 'size', 'qty');
            }

            if (empty($items)) {
                $message = "Please enter at least one non-zero quantity.";
                $msgType = "danger";
            } else {
                $return_number = generateReturnNumber($conn);
                
                // For Sets, total_qty should be sum of unique sizes
                if ($chk['unit_type'] == 'Set') {
                    $unique_sizes = [];
                    foreach ($items as $it) {
                        if (!in_array($it['size'], $unique_sizes)) {
                            $unique_sizes[] = $it['size'];
                        }
                    }
                    // Recalculate total_qty as sum of unique sizes
                    $total_qty = 0;
                    foreach ($unique_sizes as $size) {
                        foreach ($items as $it) {
                            if ($it['size'] == $size) {
                                $total_qty += $it['qty'];
                                break;
                            }
                        }
                    }
                }

                mysqli_begin_transaction($conn);
                try {
                    // Insert return master
                    $stmt = mysqli_prepare($conn,
                        "INSERT INTO return_challan_master
                            (return_number, return_date, original_challan_id,
                             style, buyer, color, item, delivery_from,
                             total_quantity, unit_type, status,
                             factory_sent_at, factory_sent_by, factory_sent_note)
                         VALUES (?,?,?,?,?,?,?,?,?,?,'FactorySent',NOW(),?,?)");
                    mysqli_stmt_bind_param($stmt, 'ssisssssisis',
                        $return_number,        // s
                        $return_date,          // s
                        $orig_id,              // i
                        $chk['style'],         // s
                        $chk['buyer'],         // s
                        $chk['color'],         // s
                        $chk['item'],          // s
                        $chk['delivery_to'],   // s  (factory name)
                        $total_qty,            // i
                        $chk['unit_type'],     // s
                        $user_id,              // i
                        $factory_note          // s
                    );
                    mysqli_stmt_execute($stmt);
                    $return_id = mysqli_insert_id($conn);
                    mysqli_stmt_close($stmt);

                    // Insert items - For Sets, only insert one record per size
                    $istmt = mysqli_prepare($conn,
                        "INSERT INTO return_challan_items
                            (return_id, part, type, size, sent_qty)
                         VALUES (?,?,?,?,?)");
                    
                    $inserted_sizes = [];
                    foreach ($items as $it) {
                        // For Set type, skip duplicate sizes
                        if ($chk['unit_type'] == 'Set') {
                            if (in_array($it['size'], $inserted_sizes)) {
                                continue;
                            }
                            $inserted_sizes[] = $it['size'];
                        }
                        
                        mysqli_stmt_bind_param($istmt, 'isssi',
                            $return_id, $it['part'], $it['type'], $it['size'], $it['qty']);
                        mysqli_stmt_execute($istmt);
                    }
                    mysqli_stmt_close($istmt);

                    // Update original challan
                    $ustmt = mysqli_prepare($conn,
                        "UPDATE challan_master
                         SET return_status='FactorySent',
                             factory_sent_at=NOW(),
                             factory_sent_by=?,
                             factory_sent_note=?
                         WHERE challan_id=?");
                    mysqli_stmt_bind_param($ustmt, 'isi', $user_id, $factory_note, $orig_id);
                    mysqli_stmt_execute($ustmt);
                    mysqli_stmt_close($ustmt);

                    // Notify all Preparers / Admins (cutting-side people)
                    $notify_roles = "'Preparer','Admin'";
                    $receivers    = mysqli_query($conn,
                        "SELECT user_id FROM users
                         WHERE role IN ($notify_roles) AND is_active=1");
                    $ntitle = "Factory Return: " . $return_number;
                    $nmsg   = "Factory has sent back " . $total_qty . " " . $chk['unit_type'] .
                              " for challan " . $chk['challan_number'] . " (" .
                              $chk['style'] . " / " . $chk['color'] . "). Please receive.";
                    $nstmt  = mysqli_prepare($conn,
                        "INSERT INTO notifications
                            (user_id, challan_id, type, title, message)
                         VALUES (?,?,'ReturnSent',?,?)");
                    while ($nr = mysqli_fetch_assoc($receivers)) {
                        mysqli_stmt_bind_param($nstmt, 'iiss',
                            $nr['user_id'], $orig_id, $ntitle, $nmsg);
                        mysqli_stmt_execute($nstmt);
                    }
                    mysqli_stmt_close($nstmt);

                    mysqli_commit($conn);
                    $message = "Return challan <strong>$return_number</strong> created. Cutting has been notified.";
                    $msgType = "success";

                } catch (Exception $e) {
                    mysqli_rollback($conn);
                    $message = "Error: " . htmlspecialchars($e->getMessage());
                    $msgType = "danger";
                }
            }
        }
    }
}

/* ── Handle AJAX: load size breakdown for a challan ─────────────────────── */
if (isset($_GET['ajax_items']) && isset($_GET['challan_id'])) {
    $cid = (int)$_GET['challan_id'];
    
    // Get unit_type first
    $unit_query = "SELECT unit_type FROM challan_master WHERE challan_id = $cid";
    $unit_result = mysqli_query($conn, $unit_query);
    $unit_row = mysqli_fetch_assoc($unit_result);
    $unit_type = $unit_row['unit_type'] ?? 'Pcs';
    
    $rows = mysqli_query($conn,
        "SELECT part, type, size, quantity
         FROM challan_items
         WHERE challan_id=$cid
         ORDER BY part, type, size");
    
    $out = [];
    
    if ($unit_type == 'Set') {
        // For Sets, group by size and show one entry per size
        $size_qty_map = [];
        while ($r = mysqli_fetch_assoc($rows)) {
            $size = $r['size'];
            if (!isset($size_qty_map[$size])) {
                $size_qty_map[$size] = [
                    'part' => 'SET (All Parts)',
                    'type' => $r['type'],
                    'size' => $size,
                    'quantity' => $r['quantity']
                ];
            }
            // For Sets, quantity is the same for all parts, so keep as is
        }
        $out = array_values($size_qty_map);
    } else {
        // For Pcs, show each part individually
        while ($r = mysqli_fetch_assoc($rows)) $out[] = $r;
    }
    
    header('Content-Type: application/json');
    echo json_encode($out);
    exit;
}

/* ── Filters ─────────────────────────────────────────────────────────────── */
$f_from     = $_GET['date_from']    ?? date('Y-m-01');
$f_to       = $_GET['date_to']      ?? date('Y-m-d');
$f_factory  = trim($_GET['factory'] ?? '');
$f_style    = trim($_GET['style']   ?? '');

$where  = "cm.status='Received' AND cm.return_status='Pending'";
$where .= " AND DATE(cm.received_at) BETWEEN '$f_from' AND '$f_to'";
if ($f_factory) $where .= " AND cm.delivery_to LIKE '%" . mysqli_real_escape_string($conn, $f_factory) . "%'";
if ($f_style)   $where .= " AND cm.style LIKE '%" . mysqli_real_escape_string($conn, $f_style) . "%'";

$pending_challans = mysqli_query($conn,
    "SELECT cm.challan_id, cm.challan_number, cm.challan_date,
            cm.style, cm.buyer, cm.color, cm.item,
            cm.delivery_to, cm.total_quantity, cm.unit_type,
            cm.received_at,
            CONCAT(u.full_name) as received_by_name
     FROM challan_master cm
     LEFT JOIN users u ON cm.received_by = u.user_id
     WHERE $where
     ORDER BY cm.received_at DESC");

/* ── Summary counts ──────────────────────────────────────────────────────── */
$cnt_pending   = (int)(mysqli_fetch_assoc(mysqli_query($conn,
    "SELECT COUNT(*) n FROM challan_master
     WHERE status='Received' AND return_status='Pending'")))['n'];
$cnt_sent_back = (int)(mysqli_fetch_assoc(mysqli_query($conn,
    "SELECT COUNT(*) n FROM challan_master WHERE return_status='FactorySent'")))['n'];
$cnt_completed = (int)(mysqli_fetch_assoc(mysqli_query($conn,
    "SELECT COUNT(*) n FROM challan_master WHERE return_status='CuttingReceived'")))['n'];

/* ── Factory list for filter dropdown ────────────────────────────────────── */
$factories = [];
foreach (mysqli_query($conn,
    "SELECT DISTINCT delivery_to FROM challan_master
     WHERE delivery_to<>'' ORDER BY delivery_to") as $r)
    $factories[] = $r['delivery_to'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Factory Return Send — Challan System</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <style>
        body        { background:#f0f2f5; font-family:'Segoe UI',sans-serif; }
        .topbar     { background:linear-gradient(135deg,#e67e22 0%,#d35400 100%);
                      color:#fff; padding:14px 24px;
                      display:flex; align-items:center; justify-content:space-between; }
        .topbar h4  { margin:0; font-weight:700; }
        .stat-card  { border-radius:12px; padding:18px 22px; color:#fff; margin-bottom:16px; }
        .stat-pend  { background:linear-gradient(135deg,#f39c12,#e67e22); }
        .stat-sent  { background:linear-gradient(135deg,#3498db,#2980b9); }
        .stat-done  { background:linear-gradient(135deg,#27ae60,#229954); }
        .card       { border:none; border-radius:12px;
                      box-shadow:0 2px 12px rgba(0,0,0,.08); }
        .table th   { background:#e67e22; color:#fff; border:none; font-size:.82rem; }
        .table td   { vertical-align:middle; font-size:.85rem; }
        .badge-fac  { background:#e67e22; color:#fff; }
        .modal-title{ font-weight:700; }
        .size-input { width:75px; text-align:center; }
        .part-header{ background:#fff3cd; font-weight:600; }
        .set-info { background: #fff3e0; padding: 8px 12px; border-radius: 8px; margin-bottom: 15px; }
        .set-info i { color: #e67e22; }
    </style>
</head>
<body>

<!-- ── Top bar ─────────────────────────────────────────────────────────────── -->
<div class="topbar">
    <div>
        <i class="fas fa-undo-alt mr-2"></i>
        <span class="h4">Factory Return Send</span>
        <small class="ml-3 opacity-75">Print / Emb → Cutting</small>
    </div>
    <div>
        <span class="mr-3"><i class="fas fa-user mr-1"></i><?php echo htmlspecialchars($user_name); ?></span>
        <a href="printing_dashboard.php" class="btn btn-sm btn-light">
            <i class="fas fa-home mr-1"></i>Dashboard
        </a>
    </div>
</div>

<div class="container-fluid px-4 py-4">

    <?php if ($message): ?>
    <div class="alert alert-<?php echo $msgType; ?> alert-dismissible fade show" role="alert">
        <?php echo $message; ?>
        <button type="button" class="close" data-dismiss="alert">&times;</button>
    </div>
    <?php endif; ?>

    <!-- Summary cards -->
    <div class="row mb-3">
        <div class="col-md-4">
            <div class="stat-card stat-pend">
                <div class="h3 mb-0"><?php echo $cnt_pending; ?></div>
                <div><i class="fas fa-clock mr-1"></i>Awaiting Factory Return</div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="stat-card stat-sent">
                <div class="h3 mb-0"><?php echo $cnt_sent_back; ?></div>
                <div><i class="fas fa-paper-plane mr-1"></i>Factory Sent Back</div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="stat-card stat-done">
                <div class="h3 mb-0"><?php echo $cnt_completed; ?></div>
                <div><i class="fas fa-check-circle mr-1"></i>Cutting Confirmed</div>
            </div>
        </div>
    </div>

    <!-- Filter card -->
    <div class="card mb-4">
        <div class="card-body py-3">
            <form method="GET" class="form-row align-items-end">
                <div class="col-md-2 form-group mb-0">
                    <label class="small font-weight-bold">From Date</label>
                    <input type="date" name="date_from" class="form-control form-control-sm"
                           value="<?php echo htmlspecialchars($f_from); ?>">
                </div>
                <div class="col-md-2 form-group mb-0">
                    <label class="small font-weight-bold">To Date</label>
                    <input type="date" name="date_to" class="form-control form-control-sm"
                           value="<?php echo htmlspecialchars($f_to); ?>">
                </div>
                <div class="col-md-3 form-group mb-0">
                    <label class="small font-weight-bold">Factory</label>
                    <select name="factory" class="form-control form-control-sm">
                        <option value="">— All Factories —</option>
                        <?php foreach ($factories as $f): ?>
                        <option value="<?php echo htmlspecialchars($f); ?>"
                            <?php echo ($f === $f_factory) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($f); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2 form-group mb-0">
                    <label class="small font-weight-bold">Style</label>
                    <input type="text" name="style" class="form-control form-control-sm"
                           placeholder="Style No." value="<?php echo htmlspecialchars($f_style); ?>">
                </div>
                <div class="col-md-3 form-group mb-0 d-flex">
                    <button class="btn btn-sm btn-primary mr-2 align-self-end">
                        <i class="fas fa-filter mr-1"></i>Filter
                    </button>
                    <a href="factory_return_send.php" class="btn btn-sm btn-secondary align-self-end">
                        <i class="fas fa-sync-alt mr-1"></i>Reset
                    </a>
                </div>
            </form>
        </div>
    </div>

    <!-- Challan table -->
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center py-3">
            <span class="font-weight-bold">
                <i class="fas fa-list mr-2"></i>
                Received Challans — Awaiting Return to Cutting
            </span>
            <a href="cutting_return_receive.php" class="btn btn-sm btn-success">
                <i class="fas fa-inbox mr-1"></i>Cutting: Receive Returns
            </a>
        </div>
        <div class="card-body p-0">
            <?php if (!$pending_challans || mysqli_num_rows($pending_challans) === 0): ?>
            <div class="p-4 text-center text-muted">
                <i class="fas fa-check-circle fa-2x mb-2 text-success"></i><br>
                No challans are currently awaiting return for the selected filters.
            </div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th>Challan #</th>
                            <th>Date Received</th>
                            <th>Factory</th>
                            <th>Style</th>
                            <th>Buyer</th>
                            <th>Color</th>
                            <th>Item</th>
                            <th class="text-right">Sent Qty</th>
                            <th>Unit</th>
                            <th>Received By</th>
                            <th class="text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php while ($row = mysqli_fetch_assoc($pending_challans)): ?>
                    <tr>
                        <td><span class="badge badge-warning text-dark font-weight-bold">
                            <?php echo htmlspecialchars($row['challan_number']); ?>
                        </span></td>
                        <td><?php echo $row['received_at']
                                ? date('d-m-Y', strtotime($row['received_at'])) : '—'; ?></td>
                        <td>
                            <span class="badge badge-fac">
                                <?php echo htmlspecialchars($row['delivery_to']); ?>
                            </span>
                        </td>
                        <td><?php echo htmlspecialchars($row['style']); ?></td>
                        <td><?php echo htmlspecialchars($row['buyer']); ?></td>
                        <td><?php echo htmlspecialchars($row['color']); ?></td>
                        <td><?php echo htmlspecialchars($row['item']); ?></td>
                        <td class="text-right font-weight-bold">
                            <?php echo number_format($row['total_quantity']); ?>
                        </td>
                        <td><?php echo htmlspecialchars($row['unit_type']); ?></td>
                        <td><?php echo htmlspecialchars($row['received_by_name'] ?? '—'); ?></td>
                        <td class="text-center">
                            <button class="btn btn-sm btn-warning font-weight-bold"
                                    onclick="openReturnModal(
                                        <?php echo $row['challan_id']; ?>,
                                        '<?php echo addslashes($row['challan_number']); ?>',
                                        '<?php echo addslashes($row['style']); ?>',
                                        '<?php echo addslashes($row['color']); ?>',
                                        '<?php echo addslashes($row['delivery_to']); ?>',
                                        '<?php echo addslashes($row['unit_type']); ?>'
                                    )">
                                <i class="fas fa-reply mr-1"></i>Send Back
                            </button>
                        </td>
                    </tr>
                    <?php endwhile; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>

</div><!-- /container -->

<!-- ── Send-back modal ─────────────────────────────────────────────────────── -->
<div class="modal fade" id="returnModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header" style="background:linear-gradient(135deg,#e67e22,#d35400);color:#fff;">
                <h5 class="modal-title">
                    <i class="fas fa-reply mr-2"></i>Send Back to Cutting
                </h5>
                <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
            </div>
            <form method="POST" id="returnForm">
                <div class="modal-body">

                    <input type="hidden" name="submit_return" value="1">
                    <input type="hidden" name="challan_id"   id="modal_challan_id">

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <p class="mb-1"><strong>Challan:</strong>
                                <span id="modal_challan_num" class="text-warning font-weight-bold"></span></p>
                            <p class="mb-1"><strong>Style:</strong>
                                <span id="modal_style"></span></p>
                            <p class="mb-1"><strong>Color:</strong>
                                <span id="modal_color"></span></p>
                            <p class="mb-0"><strong>Factory:</strong>
                                <span id="modal_factory" class="badge badge-fac"></span></p>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group mb-2">
                                <label class="small font-weight-bold">Return Date</label>
                                <input type="date" name="return_date" class="form-control form-control-sm"
                                       value="<?php echo date('Y-m-d'); ?>" required>
                            </div>
                            <div class="form-group mb-0">
                                <label class="small font-weight-bold">Note (optional)</label>
                                <textarea name="factory_note" class="form-control form-control-sm"
                                          rows="2" placeholder="Any remarks from factory…"></textarea>
                            </div>
                        </div>
                    </div>

                    <div id="setInfo" class="set-info" style="display:none;">
                        <i class="fas fa-info-circle"></i> 
                        <strong>Set Item:</strong> Each set contains all parts. Enter quantity per complete set.
                    </div>

                    <hr class="my-2">
                    <p class="small font-weight-bold mb-2">
                        <i class="fas fa-box-open mr-1"></i>Return Quantities by Size
                        <span class="text-muted font-weight-normal">(leave 0 if not returning that size)</span>
                    </p>

                    <div id="sizeTableWrap">
                        <div class="text-center py-3 text-muted">
                            <i class="fas fa-spinner fa-spin mr-1"></i>Loading sizes…
                        </div>
                    </div>

                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-warning font-weight-bold">
                        <i class="fas fa-paper-plane mr-1"></i>Confirm Send Back
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/js/bootstrap.bundle.min.js"></script>
<script>
function openReturnModal(challanId, challanNum, style, color, factory, unitType) {
    $('#modal_challan_id').val(challanId);
    $('#modal_challan_num').text(challanNum);
    $('#modal_style').text(style);
    $('#modal_color').text(color);
    $('#modal_factory').text(factory);
    
    // Show/hide set info
    if (unitType === 'Set') {
        $('#setInfo').show();
    } else {
        $('#setInfo').hide();
    }
    
    $('#sizeTableWrap').html('<div class="text-center py-3"><i class="fas fa-spinner fa-spin"></i> Loading…</div>');
    $('#returnModal').modal('show');

    $.getJSON('factory_return_send.php', {ajax_items: 1, challan_id: challanId}, function(items) {
        if (!items || items.length === 0) {
            $('#sizeTableWrap').html('<p class="text-danger">No size data found for this challan.</p>');
            return;
        }

        var html = '<div class="table-responsive"><table class="table table-sm table-bordered">';
        html += '<thead><tr><th>Part</th><th>Type</th><th>Size</th><th>Original Qty</th><th>Return Qty</th></tr></thead><tbody>';

        items.forEach(function(it) {
            var inputKey = it.part + '|' + it.type + '|' + it.size;
            html += '<tr>';
            html += '<td><strong>' + $('<span>').text(it.part).html() + '</strong></td>';
            html += '<td><span class="badge badge-info">' + $('<span>').text(it.type).html() + '</span></td>';
            html += '<td>' + $('<span>').text(it.size).html() + '</td>';
            html += '<td class="text-right">' + parseInt(it.quantity).toLocaleString() + '</td>';
            html += '<td><input type="number" class="form-control form-control-sm size-input"'
                  + ' name="sizes[' + $('<span>').text(inputKey).html() + ']"'
                  + ' value="' + parseInt(it.quantity) + '"'
                  + ' min="0" max="' + parseInt(it.quantity) + '"></td>';
            html += '</tr>';
        });
        
        html += '</tbody></table></div>';
        
        if (unitType === 'Set') {
            html += '<p class="text-muted small mt-2"><i class="fas fa-info-circle mr-1"></i>'
                  + 'For Set items, the quantity shown is per complete set. Each set contains all parts listed above.</p>';
        }
        
        $('#sizeTableWrap').html(html);
    }).fail(function() {
        $('#sizeTableWrap').html('<p class="text-danger">Failed to load size data.</p>');
    });
}
</script>
</body>
</html>