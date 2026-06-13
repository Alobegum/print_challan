<?php
session_start();
//require_once 'tcpdf/tcpdf.php';
require_once(__DIR__ . '/../include/tcpdf/tcpdf.php');

if (!isset($_SESSION['user_id'])) {
    die("Unauthorized access. Please login first.");
}

// ── Connection to challan_tracking_db (main challan data) ──────────────────
$conn_challan = mysqli_connect("localhost", "root", "", "challan_tracking_db");
if (!$conn_challan) {
    die("Challan DB connection failed: " . mysqli_connect_error());
}

// ── Connection to textile_db (bundle_data table) ───────────────────────────
$conn_textile = mysqli_connect("localhost", "root", "", "textile_db");
if (!$conn_textile) {
    die("Textile DB connection failed: " . mysqli_connect_error());
}

// ── Get filter parameters ──────────────────────────────────────────────────
$start_date = isset($_GET['start_date']) ? trim($_GET['start_date']) : '';
$end_date   = isset($_GET['end_date'])   ? trim($_GET['end_date'])   : '';
$buyer      = isset($_GET['buyer'])      ? trim($_GET['buyer'])      : '';
$type       = isset($_GET['type'])       ? trim($_GET['type'])       : 'All';

if (empty($start_date) || empty($end_date)) {
    die("<h2 style='color:#c33; text-align:center;'>Error: Both start_date and end_date are required.</h2>");
}

// ── Build WHERE clause ─────────────────────────────────────────────────────
$where = [
    "DATE(csh.send_date) BETWEEN '$start_date' AND '$end_date'",
    "csh.status = 'Sent'"
];

if ($buyer !== '') {
    $buyer_esc = mysqli_real_escape_string($conn_challan, $buyer);
    $where[] = "cm.buyer = '$buyer_esc'";
}

if ($type !== '' && $type !== 'All') {
    $type_esc = mysqli_real_escape_string($conn_challan, $type);
    $where[] = "csh.type LIKE '%$type_esc%'";
}

$where_clause = count($where) ? "WHERE " . implode(" AND ", $where) : "";

// ── Main Query ─────────────────────────────────────────────────────────────
$sql = "
    SELECT 
        cm.challan_number              AS challan_no,
        cm.delivery_to                 AS receiver_name,
        MAX(csh.send_date)             AS sent_date,
        csh.style,
        csh.cut_num,
        csh.color,
        csh.part,
        csh.type,
        
        -- Real bundle count from textile_db.bundle_data (using separate connection)
        COALESCE((
            SELECT COUNT(DISTINCT bd.bundle)
            FROM textile_db.bundle_data bd
            WHERE bd.style    = csh.style
              AND bd.cut_num  = csh.cut_num
              AND bd.color    = csh.color
              AND bd.part     = csh.part
              AND bd.type     = csh.type
        ), 0) AS bundle_qty,
        
        -- Total pieces actually sent
        SUM(csh.quantity)              AS total_pcs
        
    FROM challan_master cm
    INNER JOIN cut_send_history csh 
        ON cm.challan_id = csh.challan_id
    $where_clause
    GROUP BY 
        cm.challan_number,
        csh.style,
        csh.cut_num,
        csh.color,
        csh.part,
        csh.type
    ORDER BY 
        cm.challan_number,
        csh.style,
        CAST(csh.cut_num AS UNSIGNED)
";

// Debug mode - show query
if (isset($_GET['debug'])) {
    header('Content-Type: text/plain');
    echo $sql;
    exit;
}

$result = mysqli_query($conn_challan, $sql);

if (!$result) {
    die("<div style='background:#300;color:white;padding:20px; border-radius:8px; margin:20px;'>
        <h2>Query Error!</h2>
        <strong>Error:</strong> " . mysqli_error($conn_challan) . "<br><br>
        <strong>SQL:</strong><br><pre>" . htmlspecialchars($sql) . "</pre>
        </div>");
}

if (mysqli_num_rows($result) == 0) {
    die("<h2 style='text-align:center; color:#555; margin-top:80px;'>No sent items found for selected period.</h2>");
}

// ── PDF Setup ──────────────────────────────────────────────────────────────
class MYPDF extends TCPDF {
    public function Header() {
        $this->SetFont('helvetica', 'B', 18);
        $this->Cell(0,10,'FABRIC PRINT / EMBROIDERY SENT REPORT',0,1,'C');
        $this->SetFont('helvetica','',10);
        $this->Cell(0,6,'Your Company Name',0,1,'C');
        $this->Ln(4);
        $this->Line(10,30,200,30);
    }
    public function Footer() {
        $this->SetY(-20);
        $this->SetFont('helvetica','I',8);
        $this->Cell(0,10,'Page '.$this->getAliasNumPage().'/'.$this->getAliasNbPages(),0,0,'C');
    }
}

$pdf = new MYPDF(PDF_PAGE_ORIENTATION, PDF_UNIT, PDF_PAGE_FORMAT, true, 'UTF-8', false);
$pdf->SetMargins(10, 36, 10);
$pdf->SetHeaderMargin(10);
$pdf->SetFooterMargin(18);
$pdf->SetAutoPageBreak(true, 25);
$pdf->AddPage();
$pdf->SetFont('helvetica', '', 9.5);

// Header Info
$period = date('d M Y', strtotime($start_date)) . " – " . date('d M Y', strtotime($end_date));
$html_header = '
<table cellpadding="4" cellspacing="0">
    <tr>
        <td width="18%"><b>Period:</b></td><td>' . $period . '</td>
    </tr>';
if ($buyer) $html_header .= '<tr><td><b>Buyer:</b></td><td>' . htmlspecialchars($buyer) . '</td></tr>';
if ($type && $type !== 'All') $html_header .= '<tr><td><b>Type:</b></td><td>' . htmlspecialchars($type) . '</td></tr>';
$html_header .= '</table><br><br>';

$pdf->writeHTML($html_header, true, false, false, false);

// ── Main Table (better alignment & widths) ────────────────────────────────
$html_table = '
<table border="1" cellpadding="5" cellspacing="0">
    <thead>
        <tr style="background-color:#e8e8e8; font-weight:bold; text-align:center;">
            <th width="5%">SL</th>
            <th width="13.5%">Challan No</th>
            <th width="10%">Date</th>
            <th width="10.5%">Sent To</th>
            <th width="14%">Style</th>
            <th width="7%">Cut</th>
            <th width="11%">Color</th>
            <th width="9%">Part / Type</th>
            <th width="8%">Bundles</th>
            <th width="9%">Qty (Pcs)</th>
        </tr>
    </thead>
    <tbody>';

$sl = 1;
$grand_bundles = 0;
$grand_qty = 0;

while ($row = mysqli_fetch_assoc($result)) {
    $part_type = htmlspecialchars($row['part']) . '<br><small>(' . htmlspecialchars($row['type']) . ')</small>';
    
    $html_table .= '
    <tr nobr="true">
        <td width="5%"; align="center" valign="middle">' . $sl++ . '</td>
        <td width="13.5%"; valign="middle">' . htmlspecialchars($row['challan_no']) . '</td>
        <td width="10%"; align="center" valign="middle">' . date('d-M-y', strtotime($row['sent_date'])) . '</td>
        <td width="10.5%"; valign="middle">' . htmlspecialchars($row['receiver_name'] ?? 'N/A') . '</td>
        <td width="14%"; valign="middle">' . htmlspecialchars($row['style']) . '</td>
        <td width="7%"; align="center" valign="middle">' . htmlspecialchars($row['cut_num']) . '</td>
        <td width="11%"; valign="middle">' . htmlspecialchars($row['color'] ?? '-') . '</td>
        <td width="9%"; valign="middle">' . $part_type . '</td>
        <td width="8%"; align="center" valign="middle">' . $row['bundle_qty'] . '</td>
        <td width="9%"; align="right" valign="middle">' . number_format($row['total_pcs']) . '</td>
    </tr>';

    $grand_bundles += $row['bundle_qty'];
    $grand_qty += $row['total_pcs'];
}

$html_table .= '
    <tr style="background-color:#f0f0f0; font-weight:bold;">
        <td colspan="8" align="right">GRAND TOTAL</td>
        <td align="center">' . $grand_bundles . '</td>
        <td align="right">' . number_format($grand_qty) . '</td>
    </tr>
</tbody>
</table>';

$pdf->writeHTML($html_table, true, false, false, false);

// Signature
$pdf->Ln(30);
$pdf->writeHTML('
<table cellpadding="8" cellspacing="0">
    <tr>
        <td width="33%" align="center">________________________<br><b>Prepared By</b></td>
        <td width="33%" align="center">________________________<br><b>Checked By</b></td>
        <td width="33%" align="center">________________________<br><b>Authorized Signature</b></td>
    </tr>
</table>');

$pdf->Output('Sent_Report_' . $start_date . '_to_' . $end_date . '.pdf', 'I');

mysqli_close($conn_challan);
?>