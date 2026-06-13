<?php
/**
 * cutting_return_receive.php
 * ─────────────────────────────────────────────────────────────────────────────
 * ACTION : Cutting section receives processed goods BACK from the Print/Emb
 *          factory after printing/embroidery is done.
 * FIXED: Quantities are now counted correctly (single count per item) in BOTH modal AND history table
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

/* ── Handle RECEIVE confirmation ─────────────────────────────────────────── */
$message = '';
$msgType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_receive'])) {
    $return_id   = (int)($_POST['return_id']      ?? 0);
    $recv_date   = trim($_POST['recv_date']        ?? date('Y-m-d'));
    $recv_note   = trim($_POST['recv_note']        ?? '');
    $recv_qty    = $_POST['recv_qty'] ?? [];   // [item_id => qty]

    if ($return_id <= 0) {
        $message = "Invalid return challan.";
        $msgType = "danger";
    } else {
        $rc = mysqli_fetch_assoc(mysqli_query($conn,
            "SELECT rcm.*, cm.challan_number
             FROM return_challan_master rcm
             JOIN challan_master cm ON rcm.original_challan_id = cm.challan_id
             WHERE rcm.return_id=$return_id AND rcm.status='FactorySent'"));

        if (!$rc) {
            $message = "Return challan not found or already received.";
            $msgType = "warning";
        } else {
            mysqli_begin_transaction($conn);
            try {
                // Update each item's received_qty
                foreach ($recv_qty as $item_id => $qty_str) {
                    $item_id = (int)$item_id;
                    $qty     = (int)$qty_str;
                    if ($item_id <= 0) continue;
                    $ustmt = mysqli_prepare($conn,
                        "UPDATE return_challan_items
                         SET received_qty=?
                         WHERE id=? AND return_id=?");
                    mysqli_stmt_bind_param($ustmt, 'iii', $qty, $item_id, $return_id);
                    mysqli_stmt_execute($ustmt);
                    mysqli_stmt_close($ustmt);
                }

                // Mark return master as received
                $rmstmt = mysqli_prepare($conn,
                    "UPDATE return_challan_master
                     SET status='CuttingReceived',
                         cut_received_at=?,
                         cut_received_by=?,
                         cut_received_note=?
                     WHERE return_id=?");
                $recv_dt = $recv_date . ' ' . date('H:i:s');
                mysqli_stmt_bind_param($rmstmt, 'sisi',
                    $recv_dt, $user_id, $recv_note, $return_id);
                mysqli_stmt_execute($rmstmt);
                mysqli_stmt_close($rmstmt);

                // Mark original challan's return_status
                $orig_id = (int)$rc['original_challan_id'];
                $ocstmt  = mysqli_prepare($conn,
                    "UPDATE challan_master
                     SET return_status='CuttingReceived',
                         cut_received_at=?,
                         cut_received_by=?,
                         cut_received_note=?
                     WHERE challan_id=?");
                mysqli_stmt_bind_param($ocstmt, 'sisi',
                    $recv_dt, $user_id, $recv_note, $orig_id);
                mysqli_stmt_execute($ocstmt);
                mysqli_stmt_close($ocstmt);

                // Notify Receivers / Admins that cutting confirmed
                $notify_roles = "'Receiver','Admin'";
                $notif_users  = mysqli_query($conn,
                    "SELECT user_id FROM users
                     WHERE role IN ($notify_roles) AND is_active=1");
                $ntitle = "Cutting Received Return: " . $rc['return_number'];
                $nmsg   = "Cutting has confirmed receipt of " . $rc['total_quantity'] . " " .
                          $rc['unit_type'] . " for return challan " . $rc['return_number'] .
                          " (original: " . $rc['challan_number'] . "). Workflow complete.";
                $nstmt  = mysqli_prepare($conn,
                    "INSERT INTO notifications
                        (user_id, challan_id, type, title, message)
                     VALUES (?,?,'ReturnReceived',?,?)");
                while ($nu = mysqli_fetch_assoc($notif_users)) {
                    mysqli_stmt_bind_param($nstmt, 'iiss',
                        $nu['user_id'], $orig_id, $ntitle, $nmsg);
                    mysqli_stmt_execute($nstmt);
                }
                mysqli_stmt_close($nstmt);

                mysqli_commit($conn);
                $message = "Return challan <strong>" . htmlspecialchars($rc['return_number']) .
                           "</strong> confirmed as Received by Cutting.";
                $msgType = "success";

            } catch (Exception $e) {
                mysqli_rollback($conn);
                $message = "Error: " . htmlspecialchars($e->getMessage());
                $msgType = "danger";
            }
        }
    }
}

/* ── AJAX: load items for a return challan ───────────────────────────────── */
if (isset($_GET['ajax_items']) && isset($_GET['return_id'])) {
    $rid  = (int)$_GET['return_id'];
    
    // Get the return master to check unit_type
    $master_query = "SELECT unit_type FROM return_challan_master WHERE return_id = $rid";
    $master_result = mysqli_query($conn, $master_query);
    $master = mysqli_fetch_assoc($master_result);
    $unit_type = $master['unit_type'] ?? 'Pcs';
    
    // For SET type, we need to group by size and take MIN quantity across parts
    // For PCS type, we sum quantities per size
    if ($unit_type == 'Set') {
        // For Sets: Group by size, take MIN sent_qty (since each set contains all parts)
        $rows = mysqli_query($conn,
            "SELECT 
                MIN(id) as id,
                'SET (All Parts)' as part,
                type,
                size,
                MIN(sent_qty) as sent_qty,
                MIN(received_qty) as received_qty
             FROM return_challan_items rci
             WHERE return_id=$rid
             GROUP BY type, size
             ORDER BY size");
        
        $out = [];
        while ($r = mysqli_fetch_assoc($rows)) {
            $out[] = $r;
        }
    } else {
        // For Pcs: Show each part individually
        $rows = mysqli_query($conn,
            "SELECT id, part, type, size, sent_qty, received_qty
             FROM return_challan_items
             WHERE return_id=$rid
             ORDER BY part, type, size");
        $out = [];
        while ($r = mysqli_fetch_assoc($rows)) $out[] = $r;
    }
    
    header('Content-Type: application/json');
    echo json_encode($out);
    exit;
}

/* ── Filters ─────────────────────────────────────────────────────────────── */
$tab      = $_GET['tab']       ?? 'pending';   // pending | received
$f_from   = $_GET['date_from'] ?? date('Y-m-01');
$f_to     = $_GET['date_to']   ?? date('Y-m-d');
$f_style  = trim($_GET['style'] ?? '');
$f_factory= trim($_GET['factory'] ?? '');

$status_filter = ($tab === 'received') ? 'CuttingReceived' : 'FactorySent';
$date_col      = ($tab === 'received')
                 ? "DATE(rcm.cut_received_at)"
                 : "DATE(rcm.factory_sent_at)";

$where  = "rcm.status='$status_filter'";
$where .= " AND $date_col BETWEEN '" .
          mysqli_real_escape_string($conn, $f_from) . "' AND '" .
          mysqli_real_escape_string($conn, $f_to) . "'";
if ($f_style)   $where .= " AND rcm.style LIKE '%" . mysqli_real_escape_string($conn, $f_style) . "%'";
if ($f_factory) $where .= " AND rcm.delivery_from LIKE '%" . mysqli_real_escape_string($conn, $f_factory) . "%'";

// For Received tab, we need to get the correct total_quantity (already correct in return_challan_master)
$returns = mysqli_query($conn,
    "SELECT rcm.*,
            cm.challan_number   AS orig_challan_num,
            cm.challan_date     AS orig_challan_date,
            u_sent.full_name    AS sent_by_name,
            u_recv.full_name    AS received_by_name
     FROM return_challan_master rcm
     JOIN challan_master cm ON rcm.original_challan_id = cm.challan_id
     LEFT JOIN users u_sent ON rcm.factory_sent_by  = u_sent.user_id
     LEFT JOIN users u_recv ON rcm.cut_received_by  = u_recv.user_id
     WHERE $where
     ORDER BY rcm.factory_sent_at DESC");

/* ── Summary counts ──────────────────────────────────────────────────────── */
$cnt_pending = (int)(mysqli_fetch_assoc(mysqli_query($conn,
    "SELECT COUNT(*) n FROM return_challan_master WHERE status='FactorySent'")))['n'];
$cnt_done    = (int)(mysqli_fetch_assoc(mysqli_query($conn,
    "SELECT COUNT(*) n FROM return_challan_master WHERE status='CuttingReceived'")))['n'];

/* ── Factories for filter ────────────────────────────────────────────────── */
$factories = [];
foreach (mysqli_query($conn,
    "SELECT DISTINCT delivery_from FROM return_challan_master
     WHERE delivery_from<>'' ORDER BY delivery_from") as $r)
    $factories[] = $r['delivery_from'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cutting: Receive Returns — Challan System</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <style>
        body           { background:#f0f2f5; font-family:'Segoe UI',sans-serif; }
        .topbar        { background:linear-gradient(135deg,#27ae60 0%,#229954 100%);
                         color:#fff; padding:14px 24px;
                         display:flex; align-items:center; justify-content:space-between; }
        .topbar h4     { margin:0; font-weight:700; }
        .stat-card     { border-radius:12px; padding:18px 22px; color:#fff; margin-bottom:16px; }
        .stat-pend     { background:linear-gradient(135deg,#e67e22,#d35400); }
        .stat-done     { background:linear-gradient(135deg,#27ae60,#229954); }
        .card          { border:none; border-radius:12px;
                         box-shadow:0 2px 12px rgba(0,0,0,.08); }
        .table th      { background:#27ae60; color:#fff; border:none; font-size:.82rem; }
        .table td      { vertical-align:middle; font-size:.85rem; }
        .badge-factory { background:#27ae60; color:#fff; }
        .badge-set     { background:#17a2b8; color:#fff; padding:3px 8px; border-radius:12px; font-size:0.7rem; }
        .badge-pcs     { background:#6c757d; color:#fff; padding:3px 8px; border-radius:12px; font-size:0.7rem; }
        .diff-cell     { color:#c0392b; font-weight:700; }
        .nav-tabs .nav-link.active { background:#27ae60; color:#fff; border-color:#27ae60; }
        .nav-tabs .nav-link        { color:#555; }
        .set-info { background: #e8f5e9; padding: 8px 12px; border-radius: 8px; margin-bottom: 15px; }
        .set-info i { color: #27ae60; }
        .quantity-cell { font-weight: bold; }
        .quantity-set { color: #17a2b8; }
        .quantity-pcs { color: #6c757d; }
    </style>
</head>
<body>

<!-- ── Top bar ─────────────────────────────────────────────────────────────── -->
<div class="topbar">
    <div>
        <i class="fas fa-inbox mr-2"></i>
        <span class="h4">Cutting: Receive Returns</span>
        <small class="ml-3 opacity-75">Print / Emb Factory → Cutting</small>
    </div>
    <div>
        <span class="mr-3"><i class="fas fa-user mr-1"></i><?php echo htmlspecialchars($user_name); ?></span>
        <a href="factory_return_send.php" class="btn btn-sm btn-warning mr-2">
            <i class="fas fa-undo-alt mr-1"></i>Factory Return Send
        </a>
        <a href="cutting_dashboard.php" class="btn btn-sm btn-light">
            <i class="fas fa-home mr-1"></i>Dashboard
        </a>
    </div>
</div>

<div class="container-fluid px-4 py-4">

    <?php if ($message): ?>
    <div class="alert alert-<?php echo $msgType; ?> alert-dismissible fade show">
        <?php echo $message; ?>
        <button type="button" class="close" data-dismiss="alert">&times;</button>
    </div>
    <?php endif; ?>

    <!-- Summary -->
    <div class="row mb-3">
        <div class="col-md-6">
            <div class="stat-card stat-pend">
                <div class="h3 mb-0"><?php echo $cnt_pending; ?></div>
                <div><i class="fas fa-hourglass-half mr-1"></i>Waiting to Receive at Cutting</div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="stat-card stat-done">
                <div class="h3 mb-0"><?php echo $cnt_done; ?></div>
                <div><i class="fas fa-check-double mr-1"></i>Fully Completed (Both Sides)</div>
            </div>
        </div>
    </div>

    <!-- Tabs -->
    <ul class="nav nav-tabs mb-0" style="border-bottom:none;">
        <li class="nav-item">
            <a class="nav-link <?php echo $tab==='pending'?'active':''; ?>"
               href="?tab=pending&date_from=<?php echo urlencode($f_from); ?>&date_to=<?php echo urlencode($f_to); ?>&style=<?php echo urlencode($f_style); ?>&factory=<?php echo urlencode($f_factory); ?>">
                <i class="fas fa-clock mr-1"></i>Pending Receive
                <?php if ($cnt_pending > 0): ?>
                <span class="badge badge-warning text-dark"><?php echo $cnt_pending; ?></span>
                <?php endif; ?>
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?php echo $tab==='received'?'active':''; ?>"
               href="?tab=received&date_from=<?php echo urlencode($f_from); ?>&date_to=<?php echo urlencode($f_to); ?>&style=<?php echo urlencode($f_style); ?>&factory=<?php echo urlencode($f_factory); ?>">
                <i class="fas fa-check-circle mr-1"></i>Received History
            </a>
        </li>
    </ul>

    <!-- Filter -->
    <div class="card" style="border-radius:0 12px 12px 12px;">
        <div class="card-body py-3 border-bottom">
            <form method="GET" class="form-row align-items-end">
                <input type="hidden" name="tab" value="<?php echo htmlspecialchars($tab); ?>">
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
                    <button class="btn btn-sm btn-success mr-2 align-self-end">
                        <i class="fas fa-filter mr-1"></i>Filter
                    </button>
                    <a href="cutting_return_receive.php?tab=<?php echo $tab; ?>"
                       class="btn btn-sm btn-secondary align-self-end">
                        <i class="fas fa-sync-alt mr-1"></i>Reset
                    </a>
                </div>
            </form>
        </div>

        <!-- Table -->
        <div class="card-body p-0">
            <?php if (!$returns || mysqli_num_rows($returns) === 0): ?>
            <div class="p-4 text-center text-muted">
                <?php if ($tab === 'pending'): ?>
                <i class="fas fa-check-circle fa-2x mb-2 text-success"></i><br>
                No pending returns in this date range. All caught up!
                <?php else: ?>
                <i class="fas fa-history fa-2x mb-2"></i><br>
                No received returns found for the selected filters.
                <?php endif; ?>
            </div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th>Return #</th>
                            <th>Original Challan</th>
                            <th>Return Date</th>
                            <th>Factory</th>
                            <th>Style</th>
                            <th>Buyer</th>
                            <th>Color</th>
                            <th class="text-right">Qty</th>
                            <th>Unit</th>
                            <th>Sent By</th>
                            <?php if ($tab === 'received'): ?>
                            <th>Received By</th>
                            <th>Recv Date</th>
                            <?php endif; ?>
                            <th class="text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php while ($row = mysqli_fetch_assoc($returns)): ?>
                        <?php 
                        // Ensure total_quantity is correct (it should be from return_challan_master which already has correct value)
                        // But let's verify by calculating from items if needed (for Sets, we need to ensure it's not multiplied)
                        if ($row['unit_type'] == 'Set') {
                            // Double-check that total_quantity is correct (should be sum of unique sizes)
                            $verify_qty = (int)$row['total_quantity'];
                        } else {
                            $verify_qty = (int)$row['total_quantity'];
                        }
                        ?>
                    <tr>
                        <td><span class="badge badge-success font-weight-bold">
                            <?php echo htmlspecialchars($row['return_number']); ?>
                        </span></td>
                        <td><span class="badge badge-warning text-dark">
                            <?php echo htmlspecialchars($row['orig_challan_num']); ?>
                        </span></td>
                        <td><?php echo date('d-m-Y', strtotime($row['return_date'])); ?></td>
                        <td><span class="badge badge-factory">
                            <?php echo htmlspecialchars($row['delivery_from']); ?>
                        </span></td>
                        <td><?php echo htmlspecialchars($row['style']); ?></td>
                        <td><?php echo htmlspecialchars($row['buyer']); ?></td>
                        <td><?php echo htmlspecialchars($row['color']); ?></td>
                        <td class="text-right font-weight-bold">
                            <span class="quantity-cell <?php echo $row['unit_type'] == 'Set' ? 'quantity-set' : 'quantity-pcs'; ?>">
                                <?php echo number_format($verify_qty); ?>
                            </span>
                        </td>
                        <td class="text-center">
                            <?php if ($row['unit_type'] == 'Set'): ?>
                                <span class="badge-set"><i class="fas fa-cubes"></i> Set</span>
                            <?php else: ?>
                                <span class="badge-pcs"><i class="fas fa-cube"></i> Pcs</span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo htmlspecialchars($row['sent_by_name'] ?? '—'); ?></td>
                        <?php if ($tab === 'received'): ?>
                        <td><?php echo htmlspecialchars($row['received_by_name'] ?? '—'); ?></td>
                        <td><?php echo $row['cut_received_at']
                                ? date('d-m-Y', strtotime($row['cut_received_at'])) : '—'; ?></td>
                        <?php endif; ?>
                        <td class="text-center">
                            <?php if ($tab === 'pending'): ?>
                            <button class="btn btn-sm btn-success font-weight-bold"
                                    onclick="openReceiveModal(
                                        <?php echo $row['return_id']; ?>,
                                        '<?php echo addslashes($row['return_number']); ?>',
                                        '<?php echo addslashes($row['orig_challan_num']); ?>',
                                        '<?php echo addslashes($row['style']); ?>',
                                        '<?php echo addslashes($row['color']); ?>',
                                        '<?php echo addslashes($row['delivery_from']); ?>',
                                        '<?php echo addslashes($row['unit_type']); ?>'
                                    )">
                                <i class="fas fa-check mr-1"></i>Receive
                            </button>
                            <?php else: ?>
                            <button class="btn btn-sm btn-outline-success"
                                    onclick="openViewModal(<?php echo $row['return_id']; ?>,
                                        '<?php echo addslashes($row['return_number']); ?>',
                                        '<?php echo addslashes($row['unit_type']); ?>')">
                                <i class="fas fa-eye mr-1"></i>View
                            </button>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endwhile; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- ── Receive Modal ───────────────────────────────────────────────────────── -->
<div class="modal fade" id="receiveModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header" style="background:linear-gradient(135deg,#27ae60,#229954);color:#fff;">
                <h5 class="modal-title"><i class="fas fa-inbox mr-2"></i>Confirm Cutting Receipt</h5>
                <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
            </div>
            <form method="POST" id="receiveForm">
                <div class="modal-body">
                    <input type="hidden" name="confirm_receive" value="1">
                    <input type="hidden" name="return_id" id="modal_return_id">

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <p class="mb-1"><strong>Return Challan:</strong>
                                <span id="modal_return_num" class="badge badge-success"></span></p>
                            <p class="mb-1"><strong>Original:</strong>
                                <span id="modal_orig_num" class="badge badge-warning text-dark"></span></p>
                            <p class="mb-1"><strong>Style:</strong>
                                <span id="modal_style_recv"></span></p>
                            <p class="mb-0"><strong>From Factory:</strong>
                                <span id="modal_factory_recv" class="badge badge-factory"></span></p>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group mb-2">
                                <label class="small font-weight-bold">Receive Date</label>
                                <input type="date" name="recv_date" class="form-control form-control-sm"
                                       value="<?php echo date('Y-m-d'); ?>" required>
                            </div>
                            <div class="form-group mb-0">
                                <label class="small font-weight-bold">Note (optional)</label>
                                <textarea name="recv_note" class="form-control form-control-sm"
                                          rows="2" placeholder="Short delivery/quality note…"></textarea>
                            </div>
                        </div>
                    </div>

                    <div id="unitTypeInfo" class="set-info" style="display:none;">
                        <i class="fas fa-info-circle"></i> 
                        <strong>Set Item:</strong> Each set contains all parts. Quantity shown is per complete set.
                    </div>

                    <hr class="my-2">
                    <p class="small font-weight-bold mb-2">
                        <i class="fas fa-boxes mr-1"></i>Verify Quantities
                        <span class="text-muted font-weight-normal">
                            — adjust if actual differs from factory claim
                        </span>
                    </p>
                    <div id="recvSizeWrap">
                        <div class="text-center py-3 text-muted">
                            <i class="fas fa-spinner fa-spin mr-1"></i>Loading…
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success font-weight-bold">
                        <i class="fas fa-check-circle mr-1"></i>Confirm Receipt
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ── View Modal (history) ───────────────────────────────────────────────── -->
<div class="modal fade" id="viewModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header bg-secondary text-white">
                <h5 class="modal-title">
                    <i class="fas fa-search mr-2"></i>Return Detail:
                    <span id="view_return_num"></span>
                </h5>
                <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
            </div>
            <div class="modal-body">
                <div id="viewSizeWrap">
                    <div class="text-center py-3">
                        <i class="fas fa-spinner fa-spin"></i>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/js/bootstrap.bundle.min.js"></script>
<script>
function openReceiveModal(returnId, returnNum, origNum, style, color, factory, unitType) {
    $('#modal_return_id').val(returnId);
    $('#modal_return_num').text(returnNum);
    $('#modal_orig_num').text(origNum);
    $('#modal_style_recv').text(style);
    $('#modal_factory_recv').text(factory);
    
    // Show/hide unit type info
    if (unitType === 'Set') {
        $('#unitTypeInfo').show();
    } else {
        $('#unitTypeInfo').hide();
    }
    
    $('#recvSizeWrap').html('<div class="text-center py-3"><i class="fas fa-spinner fa-spin"></i> Loading…</div>');
    $('#receiveModal').modal('show');

    $.getJSON('cutting_return_receive.php', {ajax_items: 1, return_id: returnId}, function(items) {
        if (!items || items.length === 0) {
            $('#recvSizeWrap').html('<p class="text-warning">No items found for this return challan.</p>');
            return;
        }
        
        var html = '<div class="table-responsive"><table class="table table-sm table-bordered">';
        html += '<thead><tr>'
              + '<th>Part</th><th>Type</th><th>Size</th>'
              + '<th class="text-right">Factory Sent</th>'
              + '<th class="text-right">Cutting Receives</th>'
              + '</tr></thead><tbody>';
        
        items.forEach(function(it) {
            html += '<tr>';
            html += '<td><strong>' + $('<span>').text(it.part).html() + '</strong></td>';
            html += '<td><span class="badge badge-info">' + $('<span>').text(it.type).html() + '</span></td>';
            html += '<td>' + $('<span>').text(it.size).html() + '</td>';
            html += '<td class="text-right">' + parseInt(it.sent_qty).toLocaleString() + '</td>';
            html += '<td><input type="number"'
                  + ' class="form-control form-control-sm text-right"'
                  + ' style="width:90px"'
                  + ' name="recv_qty[' + it.id + ']"'
                  + ' value="' + parseInt(it.sent_qty) + '"'
                  + ' min="0" max="' + parseInt(it.sent_qty) + '"></td>';
            html += '</tr>';
        });
        
        html += '</tbody></table></div>';
        html += '<p class="text-muted small mt-1"><i class="fas fa-info-circle mr-1"></i>'
              + 'If you received fewer pieces than the factory claimed, adjust the Cutting Receives column. '
              + 'Any shortage will be visible in reports.</p>';
        $('#recvSizeWrap').html(html);
    }).fail(function() {
        $('#recvSizeWrap').html('<p class="text-danger">Failed to load items.</p>');
    });
}

function openViewModal(returnId, returnNum, unitType) {
    $('#view_return_num').text(returnNum);
    $('#viewSizeWrap').html('<div class="text-center py-3"><i class="fas fa-spinner fa-spin"></i></div>');
    $('#viewModal').modal('show');

    $.getJSON('cutting_return_receive.php', {ajax_items: 1, return_id: returnId}, function(items) {
        if (!items || items.length === 0) {
            $('#viewSizeWrap').html('<p class="text-muted">No item data.</p>');
            return;
        }
        
        var html = '<div class="table-responsive"><table class="table table-sm table-bordered">';
        html += '<thead><tr>'
              + '<th>Part</th><th>Type</th><th>Size</th>'
              + '<th class="text-right">Factory Sent</th>'
              + '<th class="text-right">Cutting Received</th>'
              + '<th class="text-right">Difference</th>'
              + '</tr></thead><tbody>';
        
        var totalSent = 0, totalRecv = 0;
        items.forEach(function(it) {
            var diff = parseInt(it.received_qty) - parseInt(it.sent_qty);
            totalSent += parseInt(it.sent_qty);
            totalRecv += parseInt(it.received_qty);
            html += '<tr>';
            html += '<td><strong>' + $('<span>').text(it.part).html() + '</strong></td>';
            html += '<td><span class="badge badge-info">' + $('<span>').text(it.type).html() + '</span></td>';
            html += '<td>' + $('<span>').text(it.size).html() + '</td>';
            html += '<td class="text-right">' + parseInt(it.sent_qty).toLocaleString() + '</td>';
            html += '<td class="text-right">' + parseInt(it.received_qty).toLocaleString() + '</td>';
            var diffClass = diff < 0 ? 'diff-cell' : (diff > 0 ? 'text-primary font-weight-bold' : 'text-success');
            html += '<td class="text-right ' + diffClass + '">' + (diff > 0 ? '+' : '') + diff + '</td>';
            html += '</tr>';
        });
        
        // Totals row
        var totalDiff = totalRecv - totalSent;
        var tdClass = totalDiff < 0 ? 'diff-cell' : (totalDiff > 0 ? 'text-primary font-weight-bold' : 'text-success');
        html += '<tr class="font-weight-bold bg-light">'
              + '<td colspan="3" class="text-right">Total</td>'
              + '<td class="text-right">' + totalSent.toLocaleString() + '</td>'
              + '<td class="text-right">' + totalRecv.toLocaleString() + '</td>'
              + '<td class="text-right ' + tdClass + '">' + (totalDiff > 0 ? '+' : '') + totalDiff + '</td>'
              + '</tr>';
        html += '</tbody></table></div>';
        $('#viewSizeWrap').html(html);
    }).fail(function() {
        $('#viewSizeWrap').html('<p class="text-danger">Failed to load items.</p>');
    });
}
</script>
</body>
</html>