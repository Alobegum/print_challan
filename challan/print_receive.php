<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$conn = mysqli_connect("localhost", "root", "", "challan_tracking_db");
if (!$conn) die("Connection failed: " . mysqli_connect_error());

$user_id   = $_SESSION['user_id'];
$user_role = $_SESSION['role']      ?? '';
$user_name = $_SESSION['full_name'] ?? 'User';

// ── Add receive columns if they don't exist yet ───────────────────────────
// Safe to run every time — IF NOT EXISTS prevents errors on repeat visits
mysqli_query($conn, "ALTER TABLE challan_master
    ADD COLUMN IF NOT EXISTS received_at   DATE         NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS received_by   INT          NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS received_note VARCHAR(500) NULL DEFAULT NULL");

$message     = '';
$messageType = '';

// ── Handle RECEIVE action ─────────────────────────────────────────────────

// Single receive via modal
if (isset($_POST['receive_single'])) {
    $challan_id    = (int)$_POST['challan_id'];
    $received_date = $_POST['received_date'] ?? date('Y-m-d');
    $received_note = trim($_POST['received_note'] ?? '');

    $stmt = mysqli_prepare($conn,
        "UPDATE challan_master
         SET status='Received', received_at=?, received_by=?, received_note=?
         WHERE challan_id=? AND status='Sent'");
    mysqli_stmt_bind_param($stmt, "sisi", $received_date, $user_id, $received_note, $challan_id);
    mysqli_stmt_execute($stmt);

    if (mysqli_stmt_affected_rows($stmt) > 0) {
        $message     = "Challan marked as <strong>Received</strong> successfully.";
        $messageType = 'success';
    } else {
        $message     = "Could not update — challan may already be received or not found.";
        $messageType = 'warning';
    }
    mysqli_stmt_close($stmt);
}

// Bulk receive via checkboxes
if (isset($_POST['receive_bulk']) && !empty($_POST['bulk_ids'])) {
    $ids           = array_map('intval', $_POST['bulk_ids']);
    $received_date = $_POST['bulk_received_date'] ?? date('Y-m-d');
    $bulk_note     = trim($_POST['bulk_note'] ?? '');
    $ok = 0;

    foreach ($ids as $cid) {
        $stmt = mysqli_prepare($conn,
            "UPDATE challan_master
             SET status='Received', received_at=?, received_by=?, received_note=?
             WHERE challan_id=? AND status='Sent'");
        mysqli_stmt_bind_param($stmt, "sisi", $received_date, $user_id, $bulk_note, $cid);
        mysqli_stmt_execute($stmt);
        $ok += mysqli_stmt_affected_rows($stmt);
        mysqli_stmt_close($stmt);
    }
    $message     = "<strong>$ok</strong> challan(s) marked as Received.";
    $messageType = $ok > 0 ? 'success' : 'warning';
}

// ── Filters ───────────────────────────────────────────────────────────────
$tab              = $_GET['tab']         ?? 'pending';   // pending | received
$filter_date_from = $_GET['date_from']   ?? date('Y-m-01');
$filter_date_to   = $_GET['date_to']     ?? date('Y-m-d');
$filter_style     = trim($_GET['style']      ?? '');
$filter_buyer     = trim($_GET['buyer']      ?? '');
$filter_delivery  = trim($_GET['delivery_to'] ?? '');

// ── Autocomplete lists ────────────────────────────────────────────────────
$style_opts = $buyer_opts = $delivery_opts = [];
foreach (mysqli_query($conn, "SELECT DISTINCT style FROM challan_master WHERE style<>'' ORDER BY style") as $r)
    $style_opts[] = $r['style'];
foreach (mysqli_query($conn, "SELECT DISTINCT buyer FROM challan_master WHERE buyer<>'' ORDER BY buyer") as $r)
    $buyer_opts[] = $r['buyer'];
foreach (mysqli_query($conn, "SELECT DISTINCT delivery_to FROM challan_master WHERE delivery_to<>'' ORDER BY delivery_to") as $r)
    $delivery_opts[] = $r['delivery_to'];

// ── Summary counts (all time) ─────────────────────────────────────────────
$cnt_sent = (int)(mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) n FROM challan_master WHERE status='Sent'")))['n'];
$cnt_recv = (int)(mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) n FROM challan_master WHERE status='Received'")))['n'];

// ── Build main query WHERE ────────────────────────────────────────────────
$status_val  = ($tab === 'received') ? 'Received' : 'Sent';
// Pending  → filter by challan_date (when it was sent)
// Received → filter by received_at  (when it was received back)
$date_col   = ($tab === 'received') ? 'cm.received_at' : 'DATE(cm.challan_date)';
$where      = "cm.status=? AND $date_col BETWEEN ? AND ?";
$btypes     = "sss";
$bparams    = [$status_val, $filter_date_from, $filter_date_to];

if ($filter_style !== '')    { $where .= " AND cm.style LIKE ?";       $btypes .= "s"; $bparams[] = "%$filter_style%"; }
if ($filter_buyer !== '')    { $where .= " AND cm.buyer LIKE ?";       $btypes .= "s"; $bparams[] = "%$filter_buyer%"; }
if ($filter_delivery !== '') { $where .= " AND cm.delivery_to LIKE ?"; $btypes .= "s"; $bparams[] = "%$filter_delivery%"; }

$q = "SELECT
        cm.challan_id,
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
        cm.received_at,
        cm.received_note,
        cm.received_by,
        DATE_FORMAT(cm.generated_at,'%d-%m-%Y %H:%i') AS generated_at,
        GROUP_CONCAT(DISTINCT cc.cut_num ORDER BY CAST(cc.cut_num AS UNSIGNED) SEPARATOR ', ') AS cuts,
        GROUP_CONCAT(DISTINCT ci.part   ORDER BY ci.part SEPARATOR ', ')                       AS parts
      FROM challan_master cm
      LEFT JOIN challan_cuts  cc ON cm.challan_id = cc.challan_id
      LEFT JOIN challan_items ci ON cm.challan_id = ci.challan_id
      WHERE $where
      GROUP BY cm.challan_id
      ORDER BY cm.challan_date DESC, cm.generated_at DESC";

$stmt = mysqli_prepare($conn, $q);
mysqli_stmt_bind_param($stmt, $btypes, ...$bparams);
mysqli_stmt_execute($stmt);
$challans = mysqli_stmt_get_result($stmt)->fetch_all(MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

// ── Helper: days since a date ─────────────────────────────────────────────
function daysAgo($d) {
    return $d ? max(0, (int)floor((time() - strtotime($d)) / 86400)) : null;
}

// ── Build filter-preserving URL helper ───────────────────────────────────
function filterUrl($tab, $df, $dt, $style, $buyer, $delivery) {
    return 'print_receive.php?' . http_build_query(array_filter([
        'tab'         => $tab,
        'date_from'   => $df,
        'date_to'     => $dt,
        'style'       => $style,
        'buyer'       => $buyer,
        'delivery_to' => $delivery,
    ], fn($v) => $v !== ''));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Print Challan – Receive</title>
<link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
<style>
/* ── Base ─────────────────────────────────────────────────────── */
:root{
    --pr:#667eea; --pr2:#764ba2;
    --ok:#27ae60; --ok2:#1e8449;
    --warn:#f39c12; --warn2:#d68910;
    --recv:#1abc9c; --recv2:#16a085;
    --danger:#e74c3c;
}
*{box-sizing:border-box;margin:0;padding:0;}
body{
    font-family:'Segoe UI',Tahoma,Geneva,Verdana,sans-serif;
    background:linear-gradient(135deg,var(--pr) 0%,var(--pr2) 100%);
    min-height:100vh; padding:24px 14px 55px;
}

/* ── Page card ── */
.pg{
    background:#fff;border-radius:16px;
    box-shadow:0 12px 40px rgba(0,0,0,.25);
    padding:26px;max-width:1520px;margin:0 auto;
}

/* ── Page header ── */
.ph{
    display:flex;justify-content:space-between;align-items:center;
    padding-bottom:16px;border-bottom:2px solid #f0f0f0;margin-bottom:20px;
    flex-wrap:wrap;gap:10px;
}
.ph h3{color:var(--pr);font-weight:700;font-size:1.45rem;
    display:flex;align-items:center;gap:9px;}

/* ── Buttons ── */
.btn-back{background:#6c757d;color:#fff;border:none;border-radius:8px;
    padding:8px 16px;font-weight:600;font-size:.88rem;
    text-decoration:none;display:inline-flex;align-items:center;gap:6px;}
.btn-back:hover{background:#5a6268;color:#fff;text-decoration:none;}
.btn-pr{background:linear-gradient(135deg,var(--pr),var(--pr2));color:#fff;
    border:none;border-radius:8px;padding:8px 18px;font-weight:600;
    font-size:.88rem;cursor:pointer;display:inline-flex;align-items:center;gap:6px;}
.btn-pr:hover{opacity:.88;}
.btn-recv-confirm{
    background:linear-gradient(135deg,var(--recv),var(--recv2));
    color:#fff;border:none;border-radius:8px;padding:10px 28px;
    font-weight:700;font-size:.95rem;cursor:pointer;
    display:inline-flex;align-items:center;gap:7px;
}
.btn-recv-confirm:hover{opacity:.88;}

/* ── Alert ── */
.my-alert{
    border-radius:10px;border:none;padding:13px 18px;
    font-size:.9rem;margin-bottom:18px;
    display:flex;align-items:center;gap:10px;
}

/* ── Summary tiles ── */
.tiles{
    display:grid;
    grid-template-columns:repeat(auto-fit,minmax(145px,1fr));
    gap:12px;margin-bottom:22px;
}
.tile{border-radius:12px;padding:14px 16px;color:#fff;text-align:center;}
.tile .tl{font-size:.72rem;font-weight:600;text-transform:uppercase;
    letter-spacing:.4px;opacity:.9;}
.tile .tv{font-size:1.7rem;font-weight:800;margin-top:4px;line-height:1.1;}
.tile .ts{font-size:.7rem;opacity:.82;margin-top:2px;}
.t-total {background:linear-gradient(135deg,var(--pr),var(--pr2));}
.t-pend  {background:linear-gradient(135deg,#f39c12,#e67e22);}
.t-recv  {background:linear-gradient(135deg,var(--recv),var(--recv2));}
.t-show  {background:linear-gradient(135deg,#8e44ad,#6c3483);}

/* ── Tabs ── */
.tabs{
    display:flex;gap:0;border-bottom:2px solid #eee;margin-bottom:20px;
}
.tab{
    padding:10px 26px;font-weight:600;font-size:.9rem;
    border:none;background:none;color:#999;cursor:pointer;
    border-bottom:3px solid transparent;margin-bottom:-2px;
    text-decoration:none;display:inline-flex;align-items:center;gap:8px;
    transition:color .2s;
}
.tab.active{color:var(--pr);border-bottom-color:var(--pr);}
.tab:hover:not(.active){color:#555;text-decoration:none;}
.tbadge{font-size:.72rem;font-weight:700;padding:2px 8px;
    border-radius:10px;background:#eee;color:#666;}
.tab.active .tbadge{background:var(--pr);color:#fff;}

/* ── Filter panel ── */
.fp{
    background:#f7f8ff;border:1px solid #dde2ff;border-radius:12px;
    padding:16px 18px;margin-bottom:18px;
}
.fp-title{font-weight:700;color:#555;font-size:.82rem;text-transform:uppercase;
    letter-spacing:.5px;margin-bottom:12px;display:flex;align-items:center;gap:6px;}
.frow{display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end;}
.fg{display:flex;flex-direction:column;gap:3px;}
.fg label{font-weight:600;color:#444;font-size:.8rem;}
.fg input[type=date],.fg input[type=text]{
    border:1.5px solid #ced4da;border-radius:7px;
    padding:6px 10px 6px 30px;font-size:.87rem;color:#333;
    min-width:150px;transition:border-color .2s;
}
.fg input[type=date]{padding-left:10px;}
.fg input:focus{outline:none;border-color:var(--pr);
    box-shadow:0 0 0 3px rgba(102,126,234,.12);}
.btn-flt{background:linear-gradient(135deg,var(--pr),var(--pr2));
    color:#fff;border:none;border-radius:7px;padding:7px 18px;
    font-weight:600;font-size:.87rem;cursor:pointer;
    display:inline-flex;align-items:center;gap:5px;}
.btn-flt:hover{opacity:.88;}
.btn-rst{background:#6c757d;color:#fff;border:none;border-radius:7px;
    padding:7px 14px;font-weight:600;font-size:.87rem;
    text-decoration:none;display:inline-flex;align-items:center;gap:5px;}
.btn-rst:hover{background:#5a6268;color:#fff;text-decoration:none;}

/* Autocomplete */
.ac-w{position:relative;}
.ac-ico{position:absolute;left:9px;top:50%;transform:translateY(-50%);
    color:var(--pr);font-size:.78rem;pointer-events:none;}
.acdrop{position:absolute;top:calc(100% + 2px);left:0;right:0;
    background:#fff;border:1.5px solid #dde2ff;border-radius:8px;
    max-height:200px;overflow-y:auto;z-index:999;
    box-shadow:0 6px 20px rgba(0,0,0,.12);display:none;}
.acdrop div{padding:7px 11px;font-size:.84rem;cursor:pointer;color:#333;}
.acdrop div:hover,.acdrop div.active{background:#eef0ff;color:var(--pr);font-weight:600;}

/* ── Bulk bar ── */
.bulk-bar{
    background:#f0f2ff;border:1px solid #c5caff;border-radius:10px;
    padding:12px 16px;margin-bottom:14px;
    display:flex;align-items:center;flex-wrap:wrap;gap:12px;
}
.bulk-bar label{font-weight:600;font-size:.85rem;color:#444;margin:0;}
.bulk-bar input[type=date]{border:1.5px solid #ced4da;border-radius:7px;
    padding:5px 10px;font-size:.86rem;}
.bulk-bar input[type=text]{border:1.5px solid #ced4da;border-radius:7px;
    padding:5px 10px;font-size:.86rem;min-width:200px;}
.btn-bulk{
    background:linear-gradient(135deg,var(--recv),var(--recv2));
    color:#fff;border:none;border-radius:7px;padding:7px 20px;
    font-weight:700;font-size:.87rem;cursor:pointer;
    display:inline-flex;align-items:center;gap:6px;
}
.btn-bulk:hover{opacity:.88;}
.sel-count{font-weight:700;color:var(--pr);font-size:.87rem;}

/* ── Table ── */
.tbl-wrap{overflow-x:auto;}
.tbl{border-collapse:separate;border-spacing:0;width:100%;font-size:.83rem;}
.tbl thead tr{background:linear-gradient(135deg,var(--pr),var(--pr2));color:#fff;}
.tbl thead th{
    padding:11px 10px;font-weight:600;text-transform:uppercase;
    font-size:.71rem;letter-spacing:.4px;white-space:nowrap;
    border:none;vertical-align:middle;text-align:center;
}
.tbl tbody td{
    padding:9px 10px;border-bottom:1px solid #f0f0f0;
    vertical-align:middle;text-align:center;
}
.tbl tbody tr:hover{background:rgba(102,126,234,.03);}
.tbl tbody tr.recv-row{background:#f0fff8;}

/* ── Cut badges ── */
.cuts-wrap{display:flex;flex-wrap:wrap;gap:3px;
    justify-content:center;max-width:170px;}
.cb{background:#e9ecef;color:#495057;border-radius:7px;
    padding:1px 6px;font-size:.72rem;font-weight:600;}

/* ── Status pills ── */
.pill-sent{background:#fff3cd;color:#856404;border:1px solid #ffc107;
    border-radius:20px;padding:3px 11px;font-size:.76rem;font-weight:700;
    white-space:nowrap;}
.pill-recv{background:#d4edda;color:#155724;border:1px solid #28a745;
    border-radius:20px;padding:3px 11px;font-size:.76rem;font-weight:700;
    white-space:nowrap;}

/* ── Days outstanding pill ── */
.dp{display:inline-block;border-radius:20px;padding:2px 9px;
    font-size:.73rem;font-weight:700;white-space:nowrap;}
.d-ok  {background:#d4edda;color:#155724;}
.d-warn{background:#fff3cd;color:#856404;}
.d-late{background:#f8d7da;color:#721c24;}

/* ── Challan no ── */
.ch-no{font-weight:700;color:var(--pr);font-size:.88rem;}

/* ── Receive button ── */
.btn-receive{
    background:linear-gradient(135deg,var(--recv),var(--recv2));
    color:#fff;border:none;border-radius:7px;
    padding:5px 14px;font-size:.81rem;font-weight:600;cursor:pointer;
    display:inline-flex;align-items:center;gap:5px;
    transition:opacity .18s,transform .15s;white-space:nowrap;
}
.btn-receive:hover{opacity:.88;transform:translateY(-1px);}

/* ── Modal ── */
.modal-content{border-radius:14px;border:none;
    box-shadow:0 12px 40px rgba(0,0,0,.2);}
.modal-header{
    background:linear-gradient(135deg,var(--recv),var(--recv2));
    color:#fff;border-radius:14px 14px 0 0;border:none;padding:18px 22px;
}
.modal-header .close{color:#fff;opacity:.85;font-size:1.4rem;}
.modal-footer{border-top:1px solid #f0f0f0;padding:14px 22px;}
.modal-challan-info{
    background:#f7f8ff;border:1px solid #dde2ff;border-radius:10px;
    padding:14px 16px;margin-bottom:18px;
}
.mci-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px;font-size:.87rem;}
.mci-label{color:#888;font-size:.78rem;margin-bottom:2px;}
.mci-val{font-weight:700;color:#333;}

/* ── No data ── */
.no-data{text-align:center;padding:55px 20px;color:#bbb;}
.no-data i{font-size:3.2rem;margin-bottom:12px;display:block;color:#ddd;}
.no-data strong{color:#aaa;font-size:1.05rem;}

/* ── Print ── */
@media print{
    body{background:none;padding:0;}
    .pg{box-shadow:none;border-radius:0;}
    .no-print{display:none !important;}
    .tbl thead tr{-webkit-print-color-adjust:exact;print-color-adjust:exact;}
    .pill-sent,.pill-recv,.dp,.cb{-webkit-print-color-adjust:exact;print-color-adjust:exact;}
}
</style>
</head>
<body>
<div class="pg">

<!-- ── Header ───────────────────────────────────────────────────────── -->
<div class="ph">
    <h3><i class="fas fa-clipboard-check"></i> Print Challan – Receive Management</h3>
    <div style="display:flex;gap:8px;" class="no-print">
        <button onclick="window.print()" class="btn-pr" style="background:linear-gradient(135deg,#28a745,#20c997);">
            <i class="fas fa-print"></i> Print
        </button>
        <a href="dashboard.php" class="btn-back"><i class="fas fa-arrow-left"></i> Back</a>
    </div>
</div>

<!-- ── Alert ─────────────────────────────────────────────────────────── -->
<?php if ($message): ?>
<div class="my-alert alert alert-<?php echo $messageType; ?> alert-dismissible fade show no-print" role="alert">
    <i class="fas fa-<?php echo $messageType==='success'?'check-circle':($messageType==='warning'?'exclamation-triangle':'times-circle'); ?>"></i>
    <div><?php echo $message; ?></div>
    <button type="button" class="close ml-auto" data-dismiss="alert" style="padding:0 4px;">&times;</button>
</div>
<?php endif; ?>

<!-- ── Summary Tiles ──────────────────────────────────────────────────── -->
<div class="tiles">
    <div class="tile t-total">
        <div class="tl">Total Challans</div>
        <div class="tv"><?php echo number_format($cnt_sent + $cnt_recv); ?></div>
        <div class="ts">All time</div>
    </div>
    <div class="tile t-pend">
        <div class="tl"><i class="fas fa-hourglass-half"></i> Awaiting Receipt</div>
        <div class="tv"><?php echo number_format($cnt_sent); ?></div>
        <div class="ts">Still with print</div>
    </div>
    <div class="tile t-recv">
        <div class="tl"><i class="fas fa-check-double"></i> Received</div>
        <div class="tv"><?php echo number_format($cnt_recv); ?></div>
        <div class="ts">Confirmed back</div>
    </div>
    <div class="tile t-show">
        <div class="tl"><i class="fas fa-list"></i> Showing</div>
        <div class="tv"><?php echo count($challans); ?></div>
        <div class="ts">Current filter</div>
    </div>
</div>

<!-- ── Tabs ───────────────────────────────────────────────────────────── -->
<div class="tabs no-print">
    <?php
    $pendUrl = filterUrl('pending',  $filter_date_from, $filter_date_to, $filter_style, $filter_buyer, $filter_delivery);
    $recvUrl = filterUrl('received', $filter_date_from, $filter_date_to, $filter_style, $filter_buyer, $filter_delivery);
    ?>
    <a href="<?php echo $pendUrl; ?>" class="tab <?php echo $tab==='pending'?'active':''; ?>">
        <i class="fas fa-hourglass-half"></i> Awaiting Receipt
        <span class="tbadge"><?php echo $cnt_sent; ?></span>
    </a>
    <a href="<?php echo $recvUrl; ?>" class="tab <?php echo $tab==='received'?'active':''; ?>">
        <i class="fas fa-check-double"></i> Already Received
        <span class="tbadge"><?php echo $cnt_recv; ?></span>
    </a>
</div>

<!-- ── Filter Panel ───────────────────────────────────────────────────── -->
<form method="GET" id="filterForm" class="no-print" autocomplete="off">
<input type="hidden" name="tab" value="<?php echo htmlspecialchars($tab); ?>">
<div class="fp">
    <div class="fp-title"><i class="fas fa-filter"></i> Filter Challans</div>
    <div class="frow">

        <!-- Style -->
        <div class="fg">
            <label><i class="fas fa-tshirt" style="color:var(--pr)"></i> Style</label>
            <div class="ac-w">
                <i class="fas fa-search ac-ico"></i>
                <input type="text" id="inp-style" name="style"
                       placeholder="Search style…"
                       value="<?php echo htmlspecialchars($filter_style); ?>">
                <div class="acdrop" id="drop-style">
                    <?php foreach ($style_opts as $s): ?>
                    <div data-val="<?php echo htmlspecialchars($s); ?>"><?php echo htmlspecialchars($s); ?></div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- Buyer -->
        <div class="fg">
            <label><i class="fas fa-user" style="color:var(--pr)"></i> Buyer</label>
            <div class="ac-w">
                <i class="fas fa-search ac-ico"></i>
                <input type="text" id="inp-buyer" name="buyer"
                       placeholder="Search buyer…"
                       value="<?php echo htmlspecialchars($filter_buyer); ?>">
                <div class="acdrop" id="drop-buyer">
                    <?php foreach ($buyer_opts as $b): ?>
                    <div data-val="<?php echo htmlspecialchars($b); ?>"><?php echo htmlspecialchars($b); ?></div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- Delivery To -->
        <div class="fg">
            <label><i class="fas fa-truck" style="color:var(--pr)"></i> Delivery To</label>
            <div class="ac-w">
                <i class="fas fa-search ac-ico"></i>
                <input type="text" id="inp-deliv" name="delivery_to"
                       placeholder="Search destination…"
                       value="<?php echo htmlspecialchars($filter_delivery); ?>">
                <div class="acdrop" id="drop-deliv">
                    <?php foreach ($delivery_opts as $d): ?>
                    <div data-val="<?php echo htmlspecialchars($d); ?>"><?php echo htmlspecialchars($d); ?></div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- Date From -->
        <div class="fg">
            <label><i class="fas fa-calendar-alt" style="color:var(--pr)"></i>
                <?php echo $tab === 'received' ? 'Received Date From' : 'Challan Date From'; ?>
            </label>
            <input type="date" name="date_from" value="<?php echo htmlspecialchars($filter_date_from); ?>" required>
        </div>

        <!-- Date To -->
        <div class="fg">
            <label><i class="fas fa-calendar-check" style="color:var(--pr)"></i>
                <?php echo $tab === 'received' ? 'Received Date To' : 'Challan Date To'; ?>
            </label>
            <input type="date" name="date_to" value="<?php echo htmlspecialchars($filter_date_to); ?>" required>
        </div>

        <!-- Buttons -->
        <div class="fg">
            <label>&nbsp;</label>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <button type="submit" class="btn-flt"><i class="fas fa-search"></i> Filter</button>
                <a href="print_receive.php?tab=<?php echo $tab; ?>" class="btn-rst">
                    <i class="fas fa-times"></i> Reset
                </a>
            </div>
        </div>

    </div>
</div>
</form>

<?php if (!empty($challans)): ?>

<!-- ── Bulk Receive Bar (pending tab only) ────────────────────────────── -->
<?php if ($tab === 'pending'): ?>
<form method="POST" id="bulkForm" class="no-print">
<div class="bulk-bar">
    <div style="display:flex;align-items:center;gap:8px;">
        <input type="checkbox" id="chk-all-top" style="width:16px;height:16px;cursor:pointer;">
        <label for="chk-all-top" style="cursor:pointer;margin:0;font-weight:700;color:#444;font-size:.87rem;">
            Select All
        </label>
        <span class="sel-count" id="selCount">(0 selected)</span>
    </div>
    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
        <label>Received Date:</label>
        <input type="date" name="bulk_received_date" value="<?php echo date('Y-m-d'); ?>">
        <label>Note:</label>
        <input type="text" name="bulk_note" placeholder="Optional note for all selected…">
        <button type="submit" name="receive_bulk" class="btn-bulk">
            <i class="fas fa-check-double"></i> Mark Selected as Received
        </button>
    </div>
</div>
<?php endif; ?>

<!-- ── Data Table ─────────────────────────────────────────────────────── -->
<div class="tbl-wrap">
<table class="tbl">
    <thead>
        <tr>
            <?php if ($tab === 'pending'): ?>
            <th style="width:36px;">
                <input type="checkbox" id="chk-all-head"
                       style="width:15px;height:15px;cursor:pointer;">
            </th>
            <?php endif; ?>
            <th>#</th>
            <th>Challan No</th>
            <th>Date</th>
            <th>Style</th>
            <th>Buyer</th>
            <th>Color</th>
            <th>Item / Desc</th>
            <th>Parts</th>
            <th>Cut Nos</th>
            <th>Delivery To</th>
            <th>Qty</th>
            <th>Sent Age</th>
            <th>Status</th>
            <?php if ($tab === 'received'): ?>
            <th>Received On</th>
            <th>Note</th>
            <?php else: ?>
            <th class="no-print">Action</th>
            <?php endif; ?>
        </tr>
    </thead>
    <tbody>
    <?php foreach ($challans as $i => $ch):
        $days       = daysAgo($ch['challan_date']);
        $days_cls   = $days === null ? '' : ($days <= 3 ? 'd-ok' : ($days <= 7 ? 'd-warn' : 'd-late'));
        $days_label = $days === null ? '—' : ($days === 0 ? 'Today' : ($days === 1 ? '1 day' : "$days days"));
    ?>
    <tr class="<?php echo $tab==='received' ? 'recv-row' : ''; ?>">

        <?php if ($tab === 'pending'): ?>
        <td>
            <input type="checkbox" class="row-chk" name="bulk_ids[]"
                   value="<?php echo (int)$ch['challan_id']; ?>"
                   style="width:15px;height:15px;cursor:pointer;">
        </td>
        <?php endif; ?>

        <td style="color:#ccc;font-size:.75rem;"><?php echo $i+1; ?></td>

        <td><span class="ch-no"><?php echo htmlspecialchars($ch['challan_number']); ?></span></td>

        <td style="white-space:nowrap;font-size:.82rem;">
            <?php echo date('d-m-Y', strtotime($ch['challan_date'])); ?>
        </td>

        <td style="font-weight:700;color:var(--pr);">
            <?php echo htmlspecialchars($ch['style']); ?>
        </td>

        <td style="font-weight:600;color:#333;text-align:left;">
            <?php echo htmlspecialchars($ch['buyer']); ?>
        </td>

        <td><?php echo htmlspecialchars($ch['color']); ?></td>

        <td style="text-align:left;font-size:.81rem;">
            <?php echo htmlspecialchars($ch['item']); ?>
        </td>

        <td style="font-size:.78rem;color:#666;">
            <?php echo htmlspecialchars($ch['parts'] ?? '—'); ?>
        </td>

        <td>
            <div class="cuts-wrap">
            <?php
            if (!empty($ch['cuts'])) {
                foreach (explode(', ', $ch['cuts']) as $c)
                    echo '<span class="cb">' . htmlspecialchars(trim($c)) . '</span>';
            } else { echo '—'; }
            ?>
            </div>
        </td>

        <td style="font-size:.82rem;">
            <?php echo htmlspecialchars($ch['delivery_to']); ?>
        </td>

        <td style="font-weight:700;">
            <?php echo number_format($ch['total_quantity']); ?>
            <div style="color:#aaa;font-size:.72rem;">
                <?php echo htmlspecialchars($ch['unit_type']); ?>
            </div>
        </td>

        <td>
            <span class="dp <?php echo $days_cls; ?>">
                <?php echo $days_label; ?>
            </span>
        </td>

        <td>
            <?php if ($ch['status'] === 'Received'): ?>
                <span class="pill-recv">
                    <i class="fas fa-check-circle"></i> Received
                </span>
            <?php else: ?>
                <span class="pill-sent">
                    <i class="fas fa-paper-plane"></i> Sent
                </span>
            <?php endif; ?>
        </td>

        <?php if ($tab === 'received'): ?>
        <td style="white-space:nowrap;color:var(--recv);font-size:.82rem;font-weight:600;">
            <i class="fas fa-calendar-check"></i>
            <?php echo $ch['received_at'] ? date('d-m-Y', strtotime($ch['received_at'])) : '—'; ?>
        </td>
        <td style="font-size:.8rem;color:#666;text-align:left;max-width:180px;">
            <?php echo $ch['received_note']
                ? htmlspecialchars($ch['received_note'])
                : '<span style="color:#ccc;">—</span>'; ?>
        </td>

        <?php else: ?>
        <td class="no-print">
            <button type="button" class="btn-receive"
                onclick="openModal(
                    <?php echo (int)$ch['challan_id']; ?>,
                    '<?php echo addslashes(htmlspecialchars($ch['challan_number'])); ?>',
                    '<?php echo addslashes(htmlspecialchars($ch['style'])); ?>',
                    '<?php echo addslashes(htmlspecialchars($ch['buyer'])); ?>',
                    '<?php echo addslashes(htmlspecialchars($ch['color'])); ?>',
                    '<?php echo addslashes(htmlspecialchars($ch['delivery_to'])); ?>',
                    <?php echo (int)$ch['total_quantity']; ?>,
                    '<?php echo htmlspecialchars($ch['unit_type']); ?>'
                )">
                <i class="fas fa-clipboard-check"></i> Receive
            </button>
        </td>
        <?php endif; ?>

    </tr>
    <?php endforeach; ?>
    </tbody>

    <!-- Footer totals -->
    <tfoot>
        <tr style="background:#f4f4fb;font-weight:700;">
            <?php if ($tab === 'pending'): ?><td></td><?php endif; ?>
            <td colspan="<?php echo $tab==='received'?11:11; ?>"
                style="text-align:right;padding:10px 14px;color:#555;font-size:.84rem;
                       border-top:2px solid #667eea;">
                Total <?php echo count($challans); ?> challan(s)
            </td>
            <td style="border-top:2px solid #667eea;font-size:.88rem;color:var(--pr);">
                <?php echo number_format(array_sum(array_column($challans,'total_quantity'))); ?>
            </td>
            <td colspan="<?php echo $tab==='received'?3:2; ?>"
                style="border-top:2px solid #667eea;"></td>
        </tr>
    </tfoot>
</table>
</div>

<?php if ($tab === 'pending'): ?>
</form><!-- /bulkForm -->
<?php endif; ?>

<?php else: ?>
<!-- ── No data ── -->
<div class="no-data">
    <i class="fas fa-<?php echo $tab==='received'?'check-double':'inbox'; ?>"></i>
    <?php if ($tab === 'received'): ?>
        <strong>No received challans found</strong>
        <p style="margin-top:8px;font-size:.86rem;color:#bbb;">
            No challans were received between
            <strong><?php echo date('d M Y', strtotime($filter_date_from)); ?></strong>
            and <strong><?php echo date('d M Y', strtotime($filter_date_to)); ?></strong>.
            Try expanding the date range.
        </p>
    <?php else: ?>
        <strong>No challans awaiting receipt</strong>
        <p style="margin-top:8px;font-size:.86rem;color:#bbb;">
            All challans have been received, or none match the current filter.
        </p>
    <?php endif; ?>
</div>
<?php endif; ?>

</div><!-- /.pg -->

<!-- ══════════════════════════════════════════════════════════════════
     Single Receive Modal
══════════════════════════════════════════════════════════════════════ -->
<div class="modal fade" id="recvModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">

            <div class="modal-header">
                <h5 class="modal-title">
                    <i class="fas fa-clipboard-check"></i>&nbsp; Confirm Challan Receipt
                </h5>
                <button type="button" class="close" data-dismiss="modal">&times;</button>
            </div>

            <form method="POST">
                <div class="modal-body" style="padding:22px 24px;">
                    <input type="hidden" name="challan_id" id="m-id">

                    <!-- Challan info summary -->
                    <div class="modal-challan-info">
                        <div class="mci-grid">
                            <div>
                                <div class="mci-label">Challan No</div>
                                <div class="mci-val" id="m-num" style="color:var(--pr);"></div>
                            </div>
                            <div>
                                <div class="mci-label">Style</div>
                                <div class="mci-val" id="m-style"></div>
                            </div>
                            <div>
                                <div class="mci-label">Buyer</div>
                                <div class="mci-val" id="m-buyer"></div>
                            </div>
                            <div>
                                <div class="mci-label">Color</div>
                                <div class="mci-val" id="m-color"></div>
                            </div>
                            <div>
                                <div class="mci-label">Delivery To</div>
                                <div class="mci-val" id="m-delivery"></div>
                            </div>
                            <div>
                                <div class="mci-label">Quantity</div>
                                <div class="mci-val" id="m-qty"
                                     style="color:var(--recv);font-size:1.05rem;"></div>
                            </div>
                        </div>
                    </div>

                    <!-- Received date -->
                    <div class="form-group">
                        <label style="font-weight:600;font-size:.88rem;margin-bottom:6px;display:block;">
                            <i class="fas fa-calendar-check" style="color:var(--recv);"></i>
                            Received Date <span style="color:#dc3545;">*</span>
                        </label>
                        <input type="date" name="received_date" id="m-date"
                               class="form-control"
                               value="<?php echo date('Y-m-d'); ?>" required>
                    </div>

                    <!-- Note -->
                    <div class="form-group mb-0">
                        <label style="font-weight:600;font-size:.88rem;margin-bottom:6px;display:block;">
                            <i class="fas fa-sticky-note" style="color:#aaa;"></i>
                            Receive Note
                            <span style="color:#aaa;font-weight:400;font-size:.82rem;">(optional)</span>
                        </label>
                        <textarea name="received_note" id="m-note"
                                  class="form-control" rows="2"
                                  placeholder="e.g. All pieces received in good condition…"
                                  style="resize:vertical;font-size:.88rem;"></textarea>
                    </div>
                </div>

                <div class="modal-footer" style="gap:8px;">
                    <button type="button" class="btn btn-secondary btn-sm"
                            data-dismiss="modal">
                        <i class="fas fa-times"></i> Cancel
                    </button>
                    <button type="submit" name="receive_single"
                            class="btn-recv-confirm">
                        <i class="fas fa-check-circle"></i> Confirm Receipt
                    </button>
                </div>
            </form>

        </div>
    </div>
</div>

<!-- ── Scripts ────────────────────────────────────────────────────────── -->
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/js/bootstrap.min.js"></script>
<script>
// ── Open single receive modal ─────────────────────────────────────────
function openModal(id, num, style, buyer, color, delivery, qty, unit) {
    document.getElementById('m-id').value       = id;
    document.getElementById('m-num').textContent      = num;
    document.getElementById('m-style').textContent    = style;
    document.getElementById('m-buyer').textContent    = buyer;
    document.getElementById('m-color').textContent    = color;
    document.getElementById('m-delivery').textContent = delivery;
    document.getElementById('m-qty').textContent      = qty.toLocaleString() + ' ' + unit;
    document.getElementById('m-note').value           = '';
    document.getElementById('m-date').value           = new Date().toISOString().split('T')[0];
    $('#recvModal').modal('show');
}

// ── Checkbox select-all sync ──────────────────────────────────────────
function getChecked() { return document.querySelectorAll('.row-chk:checked'); }
function getAll()     { return document.querySelectorAll('.row-chk'); }

function syncAll(val) {
    getAll().forEach(cb => cb.checked = val);
    ['chk-all-top','chk-all-head'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.checked = val;
    });
    updateCount();
}
function updateCount() {
    const el = document.getElementById('selCount');
    if (el) el.textContent = '(' + getChecked().length + ' selected)';
    // sync header / top checkboxes indeterminate state
    const all = getAll().length, chk = getChecked().length;
    ['chk-all-top','chk-all-head'].forEach(id => {
        const el = document.getElementById(id);
        if (!el) return;
        el.checked = chk === all && all > 0;
        el.indeterminate = chk > 0 && chk < all;
    });
}

['chk-all-top','chk-all-head'].forEach(id => {
    const el = document.getElementById(id);
    if (el) el.addEventListener('change', e => syncAll(e.target.checked));
});
getAll().forEach(cb => cb.addEventListener('change', updateCount));

// ── Validate bulk form – must have at least one selected ──────────────
const bulkForm = document.getElementById('bulkForm');
if (bulkForm) {
    bulkForm.addEventListener('submit', function(e) {
        if (getChecked().length === 0) {
            e.preventDefault();
            alert('Please select at least one challan to mark as received.');
        }
    });
}

// ── Autocomplete factory ──────────────────────────────────────────────
function setupAC(inpId, dropId) {
    const inp  = document.getElementById(inpId);
    const drop = document.getElementById(dropId);
    if (!inp || !drop) return;
    const items = [...drop.querySelectorAll('div')];
    let idx = -1;

    function render(val) {
        const q = val.trim().toLowerCase();
        let vis = 0;
        items.forEach(it => {
            const show = !q || it.dataset.val.toLowerCase().includes(q);
            it.style.display = show ? '' : 'none';
            if (show) vis++;
        });
        drop.style.display = vis > 0 && document.activeElement === inp ? 'block' : 'none';
        idx = -1; items.forEach(i => i.classList.remove('active'));
    }

    inp.addEventListener('input',  () => render(inp.value));
    inp.addEventListener('focus',  () => render(inp.value));
    inp.addEventListener('keydown', e => {
        const vis = items.filter(i => i.style.display !== 'none');
        if      (e.key === 'ArrowDown') { e.preventDefault(); idx = Math.min(idx+1, vis.length-1); }
        else if (e.key === 'ArrowUp')   { e.preventDefault(); idx = Math.max(idx-1, -1); }
        else if (e.key === 'Enter' && idx >= 0) {
            e.preventDefault();
            inp.value = vis[idx].dataset.val;
            drop.style.display = 'none';
            document.getElementById('filterForm').submit();
        } else if (e.key === 'Escape') drop.style.display = 'none';
        vis.forEach((it,i) => it.classList.toggle('active', i === idx));
    });
    items.forEach(it => it.addEventListener('mousedown', e => {
        e.preventDefault();
        inp.value = it.dataset.val;
        drop.style.display = 'none';
        document.getElementById('filterForm').submit();
    }));
    document.addEventListener('click', e => {
        if (!inp.contains(e.target) && !drop.contains(e.target))
            drop.style.display = 'none';
    });
}
setupAC('inp-style', 'drop-style');
setupAC('inp-buyer', 'drop-buyer');
setupAC('inp-deliv',  'drop-deliv');

// ── Auto-dismiss success alert after 5s ──────────────────────────────
$(function() {
    setTimeout(() => $('.my-alert.alert-success').alert('close'), 5000);
    $('[data-toggle="tooltip"]').tooltip();
});
</script>
</body>
</html>
<?php mysqli_close($conn); ?>