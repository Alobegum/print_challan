<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$conn        = mysqli_connect("localhost", "root", "", "challan_tracking_db");
$textileConn = mysqli_connect("localhost", "root", "", "textile_db");

if (!$conn)        die("Connection failed: " . mysqli_connect_error());
if (!$textileConn) die("Textile DB Connection failed: " . mysqli_connect_error());

$user_name = $_SESSION['full_name'] ?? 'User';

// ── Filter inputs ─────────────────────────────────────────────────────────
$date_from    = $_GET['date_from'] ?? date('Y-m-01');   // first of month default
$date_to      = $_GET['date_to']   ?? date('Y-m-d');    // today default
$search_style = trim($_GET['style']  ?? '');
$search_buyer = trim($_GET['buyer']  ?? '');

// ── All styles for autocomplete (both DBs) ────────────────────────────────
$style_list = [];
$sr1 = mysqli_query($textileConn, "SELECT DISTINCT style FROM bookings WHERE style IS NOT NULL AND style<>'' ORDER BY style");
while ($sr = mysqli_fetch_assoc($sr1)) $style_list[] = $sr['style'];
$sr2 = mysqli_query($conn, "SELECT DISTINCT style FROM challan_master WHERE style IS NOT NULL AND style<>'' ORDER BY style");
while ($sr = mysqli_fetch_assoc($sr2)) if (!in_array($sr['style'], $style_list)) $style_list[] = $sr['style'];
sort($style_list);

// ── All buyers for autocomplete ───────────────────────────────────────────
$buyer_list = [];
$br1 = mysqli_query($textileConn, "SELECT DISTINCT buyer FROM bookings WHERE buyer IS NOT NULL AND buyer<>'' ORDER BY buyer");
while ($br = mysqli_fetch_assoc($br1)) $buyer_list[] = $br['buyer'];
$br2 = mysqli_query($conn, "SELECT DISTINCT buyer FROM challan_master WHERE buyer IS NOT NULL AND buyer<>'' ORDER BY buyer");
while ($br = mysqli_fetch_assoc($br2)) if (!in_array($br['buyer'], $buyer_list)) $buyer_list[] = $br['buyer'];
sort($buyer_list);

// ── Helpers ───────────────────────────────────────────────────────────────
function getOrderQty($conn, $buyer, $style, $color, $item) {
    $q = "SELECT COALESCE(SUM(bcq.quantity),0) AS qty
          FROM bookings bk
          JOIN booking_colors bc  ON bk.id = bc.booking_id
          JOIN booking_color_quantities bcq ON bk.id = bcq.booking_id AND bc.id = bcq.color_id
          WHERE bk.buyer=? AND bk.style=? AND bc.color_name=? AND bk.description=?";
    $s = mysqli_prepare($conn, $q);
    mysqli_stmt_bind_param($s, "ssss", $buyer, $style, $color, $item);
    mysqli_stmt_execute($s);
    $r = mysqli_fetch_assoc(mysqli_stmt_get_result($s));
    mysqli_stmt_close($s);
    return $r ? (int)$r['qty'] : 0;
}

function getCuttingQty($conn, $buyer, $style, $color, $item, $date_to) {
    $q = "SELECT COALESCE(SUM(qty),0) AS qty FROM bundle_data
          WHERE buyer=? AND style=? AND color=? AND item=? AND date<=?
		  GROUP BY part";
    $s = mysqli_prepare($conn, $q);
    mysqli_stmt_bind_param($s, "sssss", $buyer, $style, $color, $item, $date_to);
    mysqli_stmt_execute($s);
    $r = mysqli_fetch_assoc(mysqli_stmt_get_result($s));
    mysqli_stmt_close($s);
    return $r ? (int)$r['qty'] : 0;
}

function getCumulSentQty($conn, $buyer, $style, $color, $item, $date_to) {
    $q = "SELECT COALESCE(SUM(total_quantity),0) AS ts FROM challan_master
          WHERE buyer=? AND style=? AND color=? AND item=?
            AND status='Sent' AND DATE(challan_date)<=?";
    $s = mysqli_prepare($conn, $q);
    mysqli_stmt_bind_param($s, "sssss", $buyer, $style, $color, $item, $date_to);
    mysqli_stmt_execute($s);
    $r = mysqli_fetch_assoc(mysqli_stmt_get_result($s));
    mysqli_stmt_close($s);
    return $r ? (int)$r['ts'] : 0;
}

function getFirstCutDate($conn, $style) {
    $q = "SELECT MIN(date) AS fd FROM bundle_data WHERE style=?";
    $s = mysqli_prepare($conn, $q);
    mysqli_stmt_bind_param($s, "s", $style);
    mysqli_stmt_execute($s);
    $r = mysqli_fetch_assoc(mysqli_stmt_get_result($s));
    mysqli_stmt_close($s);
    return ($r && $r['fd']) ? $r['fd'] : null;
}

function getCutNumbers($textileConn, $challanConn, $buyer, $style, $color, $item, $date_to) {
    $q = "SELECT DISTINCT cut_num FROM bundle_data
          WHERE buyer=? AND style=? AND color=? AND item=? AND date<=?
          ORDER BY CAST(cut_num AS UNSIGNED)";
    $s = mysqli_prepare($textileConn, $q);
    mysqli_stmt_bind_param($s, "sssss", $buyer, $style, $color, $item, $date_to);
    mysqli_stmt_execute($s);
    $res = mysqli_stmt_get_result($s);
    $sent = []; $not_sent = [];
    while ($cn = mysqli_fetch_assoc($res)) {
        $cut_num = $cn['cut_num'];
        $chk = "SELECT COUNT(DISTINCT cm.challan_id) AS n
                FROM challan_master cm
                JOIN challan_cuts cc ON cm.challan_id = cc.challan_id
                WHERE cm.buyer=? AND cm.style=? AND cm.color=? AND cm.item=?
                  AND cc.cut_num=? AND cm.status='Sent' AND DATE(cm.challan_date)<=?";
        $cs = mysqli_prepare($challanConn, $chk);
        mysqli_stmt_bind_param($cs, "ssssss", $buyer, $style, $color, $item, $cut_num, $date_to);
        mysqli_stmt_execute($cs);
        $cr = mysqli_fetch_assoc(mysqli_stmt_get_result($cs));
        mysqli_stmt_close($cs);
        if ($cr && $cr['n'] > 0) $sent[]     = $cut_num;
        else                      $not_sent[] = $cut_num;
    }
    mysqli_stmt_close($s);
    return [$sent, $not_sent];
}

// ── Main query ────────────────────────────────────────────────────────────
$where_clauses = ["cm.status = 'Sent'", "DATE(cm.challan_date) BETWEEN ? AND ?"];
$bind_types    = "ss";
$bind_params   = [$date_from, $date_to];

if ($search_style !== '') {
    $where_clauses[] = "cm.style LIKE ?";
    $bind_types     .= "s";
    $bind_params[]   = '%' . $search_style . '%';
}
if ($search_buyer !== '') {
    $where_clauses[] = "cm.buyer LIKE ?";
    $bind_types     .= "s";
    $bind_params[]   = '%' . $search_buyer . '%';
}

$where_sql = implode(' AND ', $where_clauses);

$q = "SELECT
        cm.buyer, cm.style, cm.color, cm.item,
        COUNT(DISTINCT cm.challan_id)                                                   AS challan_count,
        SUM(cm.total_quantity)                                                          AS period_sent_qty,
        MIN(DATE(cm.challan_date))                                                      AS first_challan,
        MAX(DATE(cm.challan_date))                                                      AS last_challan,
        GROUP_CONCAT(DISTINCT cm.delivery_to   ORDER BY cm.delivery_to   SEPARATOR ', ') AS delivery_to,
        GROUP_CONCAT(DISTINCT cm.challan_number ORDER BY cm.challan_date SEPARATOR ', ') AS challan_numbers
      FROM challan_master cm
      WHERE $where_sql
      GROUP BY cm.buyer, cm.style, cm.color, cm.item
      ORDER BY cm.buyer, cm.style, cm.color, cm.item";

$stmt = mysqli_prepare($conn, $q);
mysqli_stmt_bind_param($stmt, $bind_types, ...$bind_params);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

$rows  = [];
$grand = ['order'=>0,'cutting'=>0,'period_sent'=>0,'cumul_sent'=>0,
          'balance'=>0,'sent_cuts'=>0,'not_sent_cuts'=>0];

$style_first_date = null;
if ($search_style !== '') {
    $style_first_date = getFirstCutDate($textileConn, $search_style);
}

while ($row = mysqli_fetch_assoc($result)) {
    $buyer = $row['buyer']; $style = $row['style'];
    $color = $row['color']; $item  = $row['item'];

    $order_qty      = getOrderQty($textileConn, $buyer, $style, $color, $item);
    $cutting_qty    = getCuttingQty($textileConn, $buyer, $style, $color, $item, $date_to);
    $cumul_sent_qty = getCumulSentQty($conn, $buyer, $style, $color, $item, $date_to);

    [$sent_cuts, $not_sent_cuts] = getCutNumbers($textileConn, $conn, $buyer, $style, $color, $item, $date_to);

    $balance  = max(0, $cutting_qty - $cumul_sent_qty);
    $cut_pct  = $order_qty   > 0 ? round(($cutting_qty    / $order_qty)   * 100, 1) : 0;
    $sent_pct = $cutting_qty > 0 ? round(($cumul_sent_qty / $cutting_qty) * 100, 1) : 0;

    $rows[] = $row + compact(
        'order_qty','cutting_qty','cumul_sent_qty',
        'balance','cut_pct','sent_pct','sent_cuts','not_sent_cuts'
    );

    $grand['order']         += $order_qty;
    $grand['cutting']       += $cutting_qty;
    $grand['period_sent']   += (int)$row['period_sent_qty'];
    $grand['cumul_sent']    += $cumul_sent_qty;
    $grand['balance']       += $balance;
    $grand['sent_cuts']     += count($sent_cuts);
    $grand['not_sent_cuts'] += count($not_sent_cuts);
}
mysqli_stmt_close($stmt);
$has_filter = ($search_style !== '' || $search_buyer !== '');

function removeParam($key, $date_from, $date_to, $style, $buyer) {
    $p = ['date_from'=>$date_from,'date_to'=>$date_to,'style'=>$style,'buyer'=>$buyer];
    unset($p[$key]);
    return 'print_summary_report.php?' . http_build_query(array_filter($p, fn($v)=>$v!==''));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Print Summary Report</title>
<link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
<style>
*{box-sizing:border-box;margin:0;padding:0;}
body{
    font-family:'Segoe UI',Tahoma,Geneva,Verdana,sans-serif;
    background:linear-gradient(135deg,#667eea 0%,#764ba2 100%);
    min-height:100vh; padding:28px 14px 55px;
}
.report-card{
    background:#fff; border-radius:16px;
    box-shadow:0 12px 40px rgba(0,0,0,.25);
    padding:28px 26px; max-width:1500px; margin:0 auto;
}

/* Header */
.report-header{
    display:flex;justify-content:space-between;align-items:center;
    padding-bottom:16px;border-bottom:2px solid #f0f0f0;margin-bottom:22px;
    flex-wrap:wrap;gap:10px;
}
.report-header h3{color:#667eea;font-weight:700;font-size:1.45rem;display:flex;align-items:center;gap:9px;}

/* Filter Panel */
.filter-panel{
    background:#f7f8ff;border:1px solid #dde2ff;border-radius:14px;
    padding:18px 20px 16px;margin-bottom:18px;
}
.filter-title{
    font-weight:700;color:#555;font-size:.85rem;text-transform:uppercase;
    letter-spacing:.5px;margin-bottom:14px;display:flex;align-items:center;gap:7px;
}
.filter-row{display:flex;flex-wrap:wrap;gap:14px;align-items:flex-end;}
.filter-group{display:flex;flex-direction:column;gap:4px;}
.filter-group label{font-weight:600;color:#444;font-size:.82rem;}
.filter-group input[type="date"],
.filter-group input[type="text"]{
    border:1.5px solid #ced4da;border-radius:8px;
    padding:7px 11px 7px 34px;font-size:.9rem;color:#333;
    transition:border-color .2s;min-width:165px;
}
.filter-group input[type="date"]{padding-left:11px;}
.filter-group input:focus{outline:none;border-color:#667eea;box-shadow:0 0 0 3px rgba(102,126,234,.12);}

/* Autocomplete */
.ac-wrap{position:relative;}
.ac-wrap .ac-icon{
    position:absolute;left:10px;top:50%;transform:translateY(-50%);
    color:#667eea;font-size:.82rem;pointer-events:none;z-index:1;
}
.ac-list{
    position:absolute;top:calc(100% + 3px);left:0;right:0;
    background:#fff;border:1.5px solid #dde2ff;border-radius:8px;
    max-height:210px;overflow-y:auto;z-index:1000;
    box-shadow:0 6px 22px rgba(0,0,0,.13);display:none;
}
.ac-list div{padding:8px 12px;font-size:.86rem;cursor:pointer;color:#333;}
.ac-list div:hover,.ac-list div.active{background:#eef0ff;color:#667eea;font-weight:600;}

/* Buttons */
.btn-search{
    background:linear-gradient(135deg,#667eea,#764ba2);color:#fff;
    border:none;border-radius:8px;padding:8px 22px;font-weight:600;
    font-size:.9rem;cursor:pointer;display:inline-flex;align-items:center;gap:6px;
}
.btn-search:hover{opacity:.88;}
.btn-reset{
    background:#6c757d;color:#fff;border:none;border-radius:8px;
    padding:8px 16px;font-weight:600;font-size:.9rem;
    text-decoration:none;display:inline-flex;align-items:center;gap:6px;
}
.btn-reset:hover{background:#5a6268;color:#fff;text-decoration:none;}
.btn-print{
    background:linear-gradient(135deg,#28a745,#20c997);color:#fff;
    border:none;border-radius:8px;padding:8px 18px;font-weight:600;
    font-size:.9rem;cursor:pointer;display:inline-flex;align-items:center;gap:6px;
}

/* Active filter badges */
.active-filters{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:14px;}
.filter-badge{
    background:#eef0ff;border:1px solid #c5caff;color:#4a50c4;
    border-radius:20px;padding:4px 12px;font-size:.82rem;font-weight:600;
    display:inline-flex;align-items:center;gap:7px;
}
.filter-badge a{color:#c0392b;text-decoration:none;font-weight:800;line-height:1;}

/* Info bar */
.info-bar{
    background:#f0f2ff;border-left:4px solid #667eea;border-radius:0 8px 8px 0;
    padding:10px 16px;margin-bottom:18px;font-size:.87rem;color:#444;
    display:flex;flex-wrap:wrap;gap:20px;align-items:center;
}
.info-bar .ib{display:flex;align-items:center;gap:6px;}

/* Tiles */
.tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(148px,1fr));gap:12px;margin-bottom:20px;}
.tile{border-radius:12px;padding:13px 15px;color:#fff;text-align:center;}
.tile-label{font-size:.73rem;font-weight:600;text-transform:uppercase;letter-spacing:.4px;opacity:.88;}
.tile-value{font-size:1.6rem;font-weight:800;margin-top:4px;line-height:1.1;}
.tile-sub{font-size:.7rem;opacity:.82;margin-top:2px;}
.t-blue  {background:linear-gradient(135deg,#667eea,#764ba2);}
.t-green {background:linear-gradient(135deg,#28a745,#20c997);}
.t-teal  {background:linear-gradient(135deg,#17a2b8,#0d7a8a);}
.t-orange{background:linear-gradient(135deg,#fd7e14,#e65c00);}
.t-sent  {background:linear-gradient(135deg,#2ecc71,#27ae60);}
.t-pend  {background:linear-gradient(135deg,#e74c3c,#c0392b);}
.t-purple{background:linear-gradient(135deg,#8e44ad,#6c3483);}

/* Legend */
.legend{display:flex;align-items:center;gap:16px;margin-bottom:10px;flex-wrap:wrap;font-size:.83rem;}
.leg-item{display:flex;align-items:center;gap:5px;font-weight:600;color:#444;}

/* Cut badges */
.cut-sent{
    display:inline-block;background:#28a745;color:#fff;
    border-radius:10px;padding:1px 7px;font-size:.76rem;font-weight:700;
    margin:1px 2px;border:1px solid #1e7e34;
}
.cut-not{
    display:inline-block;background:#dc3545;color:#fff;
    border-radius:10px;padding:1px 7px;font-size:.76rem;font-weight:700;
    margin:1px 2px;border:1px solid #bd2130;
}

/* Clickable red badge — link styles */
a.cut-not, a.cut-not:visited {
    text-decoration:none;
    cursor:pointer;
    transition:background-color .18s, transform .15s, box-shadow .18s;
}
a.cut-not:hover {
    background-color:#b02130;
    border-color:#8b1a27;
    color:#fff;
    text-decoration:none;
    transform:translateY(-1px);
    box-shadow:0 3px 8px rgba(220,53,69,.45);
}
.cut-link-icon{
    font-size:.6rem;
    margin-left:3px;
    opacity:.85;
    vertical-align:middle;
}

.cuts-wrap{max-height:68px;overflow-y:auto;line-height:1.9;min-width:125px;}

/* Table */
.tbl{border-collapse:separate;border-spacing:0;width:100%;font-size:.83rem;}
.tbl thead tr{background:linear-gradient(135deg,#667eea,#764ba2);color:#fff;}
.tbl thead th{
    padding:11px 9px;font-weight:600;text-transform:uppercase;
    font-size:.73rem;letter-spacing:.4px;white-space:nowrap;
    border:none;vertical-align:middle;text-align:center;
}
.tbl tbody td{
    padding:9px;border-bottom:1px solid #f0f0f0;
    vertical-align:middle;text-align:center;
}
.tbl tbody tr:hover{background:rgba(102,126,234,.04);}
.tbl tfoot td{
    background:#f4f4fb;font-weight:700;border-top:2px solid #667eea;
    padding:11px 9px;text-align:center;font-size:.84rem;
}

/* Helpers */
.c-good  {color:#28a745;font-weight:700;}
.c-mid   {color:#fd7e14;font-weight:700;}
.c-bad   {color:#dc3545;font-weight:700;}
.c-blue  {color:#667eea;font-weight:700;}
.c-purple{color:#8e44ad;font-weight:700;}
.mini-bar-wrap{height:6px;border-radius:3px;background:#e9ecef;overflow:hidden;margin-top:3px;}
.mini-bar{height:100%;border-radius:3px;}
.bar-g{background:#28a745;} .bar-b{background:#667eea;} .bar-r{background:#dc3545;}
.challan-nos{color:#667eea;font-size:.76rem;font-weight:600;max-width:150px;word-break:break-all;}
.no-data{text-align:center;padding:55px 20px;color:#aaa;}
.no-data i{font-size:3.5rem;margin-bottom:14px;display:block;color:#ddd;}

/* Print */
@media print{
    body{background:none;padding:0;}
    .report-card{box-shadow:none;border-radius:0;padding:8px;}
    .no-print{display:none !important;}
    .cut-sent,.cut-not,.tile,.tbl thead tr{-webkit-print-color-adjust:exact;print-color-adjust:exact;}
    .cut-sent{background:#28a745 !important;color:#fff !important;}
    .cut-not {background:#dc3545 !important;color:#fff !important;}
    .cut-link-icon{display:none !important;}
}
</style>
</head>
<body>
<div class="report-card">

<!-- Page Header -->
<div class="report-header">
    <h3><i class="fas fa-chart-bar"></i> Print Sent Summary Report</h3>
    <div style="display:flex;gap:8px;" class="no-print">
        <button onclick="window.print()" class="btn-print"><i class="fas fa-print"></i> Print</button>
        <a href="dashboard.php" class="btn-reset"><i class="fas fa-arrow-left"></i> Back</a>
    </div>
</div>

<!-- Filter Panel -->
<form method="GET" id="filterForm" class="no-print" autocomplete="off">
<div class="filter-panel">
    <div class="filter-title"><i class="fas fa-filter"></i> Search & Filter</div>
    <div class="filter-row">

        <!-- Style -->
        <div class="filter-group">
            <label><i class="fas fa-tshirt" style="color:#667eea"></i> Style</label>
            <div class="ac-wrap">
                <i class="fas fa-search ac-icon"></i>
                <input type="text" id="styleInput" name="style"
                       placeholder="Search style…"
                       value="<?php echo htmlspecialchars($search_style); ?>"
                       style="min-width:200px;">
                <div class="ac-list" id="styleDropdown">
                    <?php foreach ($style_list as $sl): ?>
                    <div data-val="<?php echo htmlspecialchars($sl); ?>"><?php echo htmlspecialchars($sl); ?></div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- Buyer -->
        <div class="filter-group">
            <label><i class="fas fa-user" style="color:#667eea"></i> Buyer</label>
            <div class="ac-wrap">
                <i class="fas fa-search ac-icon"></i>
                <input type="text" id="buyerInput" name="buyer"
                       placeholder="Search buyer…"
                       value="<?php echo htmlspecialchars($search_buyer); ?>"
                       style="min-width:185px;">
                <div class="ac-list" id="buyerDropdown">
                    <?php foreach ($buyer_list as $bl): ?>
                    <div data-val="<?php echo htmlspecialchars($bl); ?>"><?php echo htmlspecialchars($bl); ?></div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- Date From -->
        <div class="filter-group">
            <label><i class="fas fa-calendar-alt" style="color:#667eea"></i> Challan Date From</label>
            <input type="date" name="date_from" value="<?php echo htmlspecialchars($date_from); ?>" required>
        </div>

        <!-- Date To -->
        <div class="filter-group">
            <label><i class="fas fa-calendar-check" style="color:#667eea"></i> Challan Date To</label>
            <input type="date" name="date_to" value="<?php echo htmlspecialchars($date_to); ?>" required>
        </div>

        <!-- Actions -->
        <div class="filter-group">
            <label>&nbsp;</label>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <button type="submit" class="btn-search"><i class="fas fa-search"></i> Search</button>
                <a href="print_summary_report.php" class="btn-reset"><i class="fas fa-times"></i> Reset</a>
            </div>
        </div>

    </div>
</div>
</form>

<!-- Active filter badges -->
<?php if ($has_filter): ?>
<div class="active-filters no-print">
    <?php if ($search_style !== ''): ?>
    <div class="filter-badge">
        <i class="fas fa-tshirt"></i> Style: <strong><?php echo htmlspecialchars($search_style); ?></strong>
        <a href="<?php echo removeParam('style',$date_from,$date_to,$search_style,$search_buyer); ?>">✕</a>
    </div>
    <?php endif; ?>
    <?php if ($search_buyer !== ''): ?>
    <div class="filter-badge">
        <i class="fas fa-user"></i> Buyer: <strong><?php echo htmlspecialchars($search_buyer); ?></strong>
        <a href="<?php echo removeParam('buyer',$date_from,$date_to,$search_style,$search_buyer); ?>">✕</a>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<!-- Info bar -->
<div class="info-bar">
    <div class="ib">
        <i class="fas fa-calendar-alt" style="color:#667eea"></i>
        <span>Challan Period: <strong><?php echo date('d M Y',strtotime($date_from)); ?></strong>
        &rarr; <strong><?php echo date('d M Y',strtotime($date_to)); ?></strong></span>
    </div>
    <?php if ($search_style !== '' && $style_first_date): ?>
    <div class="ib">
        <i class="fas fa-cut" style="color:#28a745"></i>
        <span>Actual cutting data: <strong><?php echo date('d M Y',strtotime($style_first_date)); ?></strong>
        &rarr; <strong><?php echo date('d M Y',strtotime($date_to)); ?></strong>
        <span style="color:#888;font-size:.8rem;">(full history)</span></span>
    </div>
    <?php endif; ?>
    <?php if (!empty($rows)): ?>
    <div class="ib">
        <i class="fas fa-table" style="color:#764ba2"></i>
        <span><strong><?php echo count($rows); ?></strong> row(s) found</span>
    </div>
    <?php endif; ?>
    <div class="ib" style="margin-left:auto;">
        <i class="fas fa-user" style="color:#764ba2"></i>
        <span>By: <strong><?php echo htmlspecialchars($user_name); ?></strong></span>
    </div>
</div>

<?php if (!empty($rows)): ?>

<!-- Summary Tiles -->
<div class="tiles">
    <div class="tile t-blue">
        <div class="tile-label">Total Order Qty</div>
        <div class="tile-value"><?php echo number_format($grand['order']); ?></div>
        <div class="tile-sub"><?php echo count($rows); ?> combinations</div>
    </div>
    <div class="tile t-green">
        <div class="tile-label">Cutting Qty</div>
        <div class="tile-value"><?php echo number_format($grand['cutting']); ?></div>
        <div class="tile-sub">Cumul. to <?php echo date('d M',strtotime($date_to)); ?></div>
    </div>
    <div class="tile t-purple">
        <div class="tile-label">Period Sent</div>
        <div class="tile-value"><?php echo number_format($grand['period_sent']); ?></div>
        <div class="tile-sub">Within date range</div>
    </div>
    <div class="tile t-teal">
        <div class="tile-label">Cumul. Sent</div>
        <div class="tile-value"><?php echo number_format($grand['cumul_sent']); ?></div>
        <div class="tile-sub">All-time to <?php echo date('d M',strtotime($date_to)); ?></div>
    </div>
    <div class="tile t-orange">
        <div class="tile-label">Balance</div>
        <div class="tile-value"><?php echo number_format($grand['balance']); ?></div>
        <div class="tile-sub">Cutting − Sent</div>
    </div>
    <div class="tile t-sent">
        <div class="tile-label">Cuts Sent</div>
        <div class="tile-value"><?php echo number_format($grand['sent_cuts']); ?></div>
    </div>
    <div class="tile t-pend">
        <div class="tile-label">Cuts Pending</div>
        <div class="tile-value"><?php echo number_format($grand['not_sent_cuts']); ?></div>
    </div>
</div>

<!-- Legend -->
<div class="legend">
    <strong style="color:#555;">Cut Numbers:</strong>
    <div class="leg-item"><span class="cut-sent">3</span> Already Sent to Print</div>
    <div class="leg-item">
        <a class="cut-not" style="text-decoration:none;">7 <i class="fas fa-external-link-alt cut-link-icon"></i></a>
        Not Yet Sent — <strong>click to open Challan UI</strong>
    </div>
</div>

<!-- Table -->
<div class="table-responsive">
<table class="tbl">
    <thead>
        <tr>
            <th>#</th>
            <th>Buyer</th>
            <th>Style</th>
            <th>Color</th>
            <th>Item / Description</th>
            <th>Challans<br><small style="font-weight:400;font-size:.68rem;">in period</small></th>
            <th>Challan Numbers</th>
            <th>Delivery To</th>
            <th>Order Qty</th>
            <th>Cutting Qty<br><small style="font-weight:400;font-size:.68rem;">(cumulative)</small></th>
            <th>Cut %</th>
            <th>Period Sent</th>
            <th>Cumul. Sent</th>
            <th>Sent %</th>
            <th>Balance</th>
            <th>Cut Numbers</th>
        </tr>
    </thead>
    <tbody>
    <?php foreach ($rows as $i => $r): ?>
    <tr>
        <td style="color:#ccc;font-size:.78rem;"><?php echo $i+1; ?></td>
        <td style="font-weight:600;color:#333;text-align:left;"><?php echo htmlspecialchars($r['buyer']); ?></td>
        <td class="c-blue" style="text-align:left;"><?php echo htmlspecialchars($r['style']); ?></td>
        <td><?php echo htmlspecialchars($r['color']); ?></td>
        <td style="text-align:left;"><?php echo htmlspecialchars($r['item']); ?></td>
        <td>
            <span class="badge badge-primary" style="font-size:.82rem;padding:4px 10px;">
                <?php echo (int)$r['challan_count']; ?>
            </span>
            <?php if ($r['first_challan'] && $r['last_challan'] && $r['first_challan'] !== $r['last_challan']): ?>
            <div style="font-size:.7rem;color:#aaa;margin-top:2px;">
                <?php echo date('d/m',strtotime($r['first_challan'])); ?>–<?php echo date('d/m/y',strtotime($r['last_challan'])); ?>
            </div>
            <?php endif; ?>
        </td>
        <td><div class="challan-nos"><?php echo htmlspecialchars($r['challan_numbers'] ?? '-'); ?></div></td>
        <td style="font-size:.8rem;"><?php echo htmlspecialchars($r['delivery_to'] ?? '-'); ?></td>
        <td><?php echo number_format($r['order_qty']); ?></td>
        <td><?php echo number_format($r['cutting_qty']); ?></td>
        <td>
            <?php $pc = $r['cut_pct']; ?>
            <span class="<?php echo $pc>=100?'c-good':($pc>=50?'c-mid':'c-bad'); ?>"><?php echo $pc; ?>%</span>
            <div class="mini-bar-wrap">
                <div class="mini-bar <?php echo $pc>100?'bar-r':'bar-g'; ?>" style="width:<?php echo min(100,$pc); ?>%;"></div>
            </div>
        </td>
        <td class="c-purple"><?php echo number_format((int)$r['period_sent_qty']); ?></td>
        <td><?php echo number_format($r['cumul_sent_qty']); ?></td>
        <td>
            <?php $sp = $r['sent_pct']; ?>
            <span class="<?php echo $sp>=100?'c-good':($sp>=50?'c-mid':'c-bad'); ?>"><?php echo $sp; ?>%</span>
            <div class="mini-bar-wrap">
                <div class="mini-bar bar-b" style="width:<?php echo min(100,$sp); ?>%;"></div>
            </div>
        </td>
        <td>
            <span class="<?php echo $r['balance']>0?'c-mid':'c-good'; ?>">
                <?php echo number_format($r['balance']); ?>
            </span>
        </td>
        <td>
            <div class="cuts-wrap">
                <?php
                // Green badges — already sent, plain span (no link)
                foreach ($r['sent_cuts'] as $c)
                    echo '<span class="cut-sent" title="Already sent to print">'
                         . htmlspecialchars($c) . '</span>';

                // Red badges — not yet sent, clickable link to challan_ui
                $ui_url = 'challan_ui.php?auto_search=1&style=' . urlencode($r['style']);
                foreach ($r['not_sent_cuts'] as $c)
                    echo '<a href="' . $ui_url . '" '
                         . 'class="cut-not" '
                         . 'title="Not sent yet — click to open Challan UI for: ' . htmlspecialchars($r['style']) . '" '
                         . 'target="_blank">'
                         . htmlspecialchars($c)
                         . '<i class="fas fa-external-link-alt cut-link-icon"></i>'
                         . '</a>';

                if (empty($r['sent_cuts']) && empty($r['not_sent_cuts']))
                    echo '<span style="color:#ccc;">—</span>';
                ?>
            </div>
        </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot>
        <tr>
            <td colspan="8" style="text-align:right;padding-right:14px;">
                <strong>GRAND TOTAL</strong>
                <span style="color:#999;font-size:.76rem;margin-left:5px;">(<?php echo count($rows); ?> rows)</span>
            </td>
            <td><?php echo number_format($grand['order']); ?></td>
            <td><?php echo number_format($grand['cutting']); ?></td>
            <td><?php
                $gp = $grand['order']>0 ? round(($grand['cutting']/$grand['order'])*100,1) : 0;
                echo '<span class="'.($gp>=100?'c-good':($gp>=50?'c-mid':'c-bad')).'">'.$gp.'%</span>';
            ?></td>
            <td class="c-purple"><?php echo number_format($grand['period_sent']); ?></td>
            <td><?php echo number_format($grand['cumul_sent']); ?></td>
            <td><?php
                $gs = $grand['cutting']>0 ? round(($grand['cumul_sent']/$grand['cutting'])*100,1) : 0;
                echo '<span class="'.($gs>=100?'c-good':($gs>=50?'c-mid':'c-bad')).'">'.$gs.'%</span>';
            ?></td>
            <td><span class="<?php echo $grand['balance']>0?'c-mid':'c-good'; ?>"><?php echo number_format($grand['balance']); ?></span></td>
            <td>
                <span class="cut-sent"><?php echo $grand['sent_cuts']; ?> sent</span>
                <span class="cut-not"><?php echo $grand['not_sent_cuts']; ?> pending</span>
            </td>
        </tr>
    </tfoot>
</table>
</div>

<?php else: ?>
<div class="no-data">
    <i class="fas fa-search"></i>
    <?php if ($has_filter): ?>
        <strong>No results found</strong>
        <p style="margin-top:8px;font-size:.88rem;">No sent challans match the selected filters. Try a different style name or expand the date range.</p>
    <?php else: ?>
        <strong>No sent challans found</strong>
        <p style="margin-top:8px;font-size:.88rem;">No data for the selected date range.</p>
    <?php endif; ?>
</div>
<?php endif; ?>

</div><!-- /.report-card -->

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/js/bootstrap.min.js"></script>
<script>
function setupAutocomplete(inputId, dropdownId) {
    const input    = document.getElementById(inputId);
    const dropdown = document.getElementById(dropdownId);
    const allItems = Array.from(dropdown.querySelectorAll('div'));
    let activeIdx  = -1;

    function filter(val) {
        const q = val.trim().toLowerCase();
        let visible = 0;
        allItems.forEach(item => {
            const show = !q || item.dataset.val.toLowerCase().includes(q);
            item.style.display = show ? '' : 'none';
            if (show) visible++;
        });
        dropdown.style.display = (visible > 0 && document.activeElement === input) ? 'block' : 'none';
        activeIdx = -1;
        allItems.forEach(i => i.classList.remove('active'));
    }

    input.addEventListener('input',  () => filter(input.value));
    input.addEventListener('focus',  () => filter(input.value));
    input.addEventListener('keydown', e => {
        const visible = allItems.filter(i => i.style.display !== 'none');
        if      (e.key === 'ArrowDown')  { e.preventDefault(); activeIdx = Math.min(activeIdx+1, visible.length-1); }
        else if (e.key === 'ArrowUp')    { e.preventDefault(); activeIdx = Math.max(activeIdx-1, -1); }
        else if (e.key === 'Enter' && activeIdx >= 0) {
            e.preventDefault();
            input.value = visible[activeIdx].dataset.val;
            dropdown.style.display = 'none';
            document.getElementById('filterForm').submit();
        } else if (e.key === 'Escape')   { dropdown.style.display = 'none'; }
        visible.forEach((item, idx) => item.classList.toggle('active', idx === activeIdx));
    });

    allItems.forEach(item => {
        item.addEventListener('mousedown', e => {
            e.preventDefault();
            input.value = item.dataset.val;
            dropdown.style.display = 'none';
            document.getElementById('filterForm').submit();
        });
    });

    document.addEventListener('click', e => {
        if (!input.contains(e.target) && !dropdown.contains(e.target))
            dropdown.style.display = 'none';
    });
}

setupAutocomplete('styleInput', 'styleDropdown');
setupAutocomplete('buyerInput', 'buyerDropdown');
</script>
</body>
</html>
<?php
mysqli_close($conn);
mysqli_close($textileConn);
?>