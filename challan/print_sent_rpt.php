<?php
ob_start();
error_reporting(E_ERROR | E_PARSE);

require_once(__DIR__ . '/../include/tcpdf/tcpdf.php');

// ── DB connections ────────────────────────────────────────────────────────────
$host     = 'localhost';
$username = 'root';
$password = '';

try {
    // challan_tracking_db  (challans / sent data)
    $pdoChallan = new PDO("mysql:host=$host;dbname=challan_tracking_db", $username, $password);
    $pdoChallan->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("ERROR: Could not connect to challan_tracking_db. " . $e->getMessage());
}

try {
    // textile_db  (orders / cutting data)
    $pdoTextile = new PDO("mysql:host=$host;dbname=textile_db", $username, $password);
    $pdoTextile->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("ERROR: Could not connect to textile_db. " . $e->getMessage());
}

$reportDate = isset($_GET['date']) ? $_GET['date'] : date('Y-m-d');

// ── PDF class ─────────────────────────────────────────────────────────────────
class MYPDF extends TCPDF {
    public function Header() {
        $this->SetFont('helvetica', 'B', 16);
        $this->Cell(0, 10, 'Meek Knit Ltd', 0, false, 'C');
        $this->Ln(7);
        $this->SetFont('helvetica', '', 10);
        $this->Cell(0, 10, 'Vogra, Joydevpur, Gazipur', 0, false, 'C');
        $this->Ln(5);
        $this->SetFont('helvetica', 'B', 12);
        $this->Cell(0, 10, 'Daily Print Sent Report', 0, false, 'C');
        $this->Ln(15);
    }

    public function Footer() {
        $this->SetY(-40);
        $this->SetFont('helvetica', '', 10);
        $pageWidth = $this->getPageWidth() - 20;
        $boxWidth  = $pageWidth / 4;
        $this->Cell($boxWidth, 10, 'Supervisor',   0, 0, 'C');
        $this->Cell($boxWidth, 10, 'In charge',    0, 0, 'C');
        $this->Cell($boxWidth, 10, 'Asst.Manager', 0, 0, 'C');
        $this->Cell($boxWidth, 10, 'Head of Dept.',0, 1, 'C');

        $sigY       = $this->GetY();
        $lineLength = $boxWidth * 0.8;
        $margin     = $boxWidth * 0.1;
        for ($i = 0; $i < 4; $i++) {
            $x = 10 + $i * $boxWidth + $margin;
            $this->Line($x, $sigY, $x + $lineLength, $sigY);
        }

        $this->SetY(-15);
        $this->Cell(0, 10, 'Page '.$this->getAliasNumPage().'/'.$this->getAliasNbPages(), 0, false, 'C');
    }
}

// ── Helper functions ──────────────────────────────────────────────────────────

/**
 * Order quantity from textile_db bookings
 */
function getOrderQty($pdo, $buyer, $style, $color, $item) {
    $sql  = "SELECT COALESCE(SUM(bcq.quantity), 0) AS order_qty
             FROM bookings bk
             JOIN booking_colors bc ON bk.id = bc.booking_id
             JOIN booking_color_quantities bcq ON bk.id = bcq.booking_id AND bc.id = bcq.color_id
             WHERE bk.buyer = ? AND bk.style = ? AND bc.color_name = ? AND bk.description = ?";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$buyer, $style, $color, $item]);
    return (int) $stmt->fetchColumn();
}

/**
 * Cumulative cutting qty up to (and including) $date from textile_db
 */
function getCuttingQty($pdo, $buyer, $style, $color, $item, $date) {
    $sql  = "SELECT COALESCE(SUM(qty), 0) as cutting
             FROM bundle_data
             WHERE buyer = ? AND style = ? AND color = ? AND item = ? AND date <= ?
             GROUP BY part";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$buyer, $style, $color, $item, $date]);
    return (int) ($stmt->fetchColumn() ?: 0);
}

/**
 * Total sent qty up to $date from challan_master
 */
function getTotalSentQty($pdo, $buyer, $style, $color, $item, $date) {
    $sql  = "SELECT COALESCE(SUM(total_quantity), 0) as total_sent
             FROM challan_master
             WHERE buyer = ? AND style = ? AND color = ? AND item = ?
               AND status = 'Sent' AND DATE(challan_date) <= ?";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$buyer, $style, $color, $item, $date]);
    return (int) $stmt->fetchColumn();
}

/**
 * Today's sent qty (only the selected date)
 */
function getTodaySentQty($pdo, $buyer, $style, $color, $item, $date) {
    $sql  = "SELECT COALESCE(SUM(total_quantity), 0) as today_sent
             FROM challan_master
             WHERE buyer = ? AND style = ? AND color = ? AND item = ?
               AND status = 'Sent' AND DATE(challan_date) = ?";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$buyer, $style, $color, $item, $date]);
    return (int) $stmt->fetchColumn();
}

// ── Build report data ─────────────────────────────────────────────────────────
function getReportData($pdoChallan, $pdoTextile, $date) {
    $sqlDate = date('Y-m-d', strtotime($date));

    // All SENT challans for the selected date, grouped to one row per
    // buyer / style / color / item combination
    $sql  = "SELECT
                cm.buyer,
                cm.style,
                cm.color,
                cm.item,
                GROUP_CONCAT(DISTINCT cc.cut_num ORDER BY CAST(cc.cut_num AS UNSIGNED) SEPARATOR ', ') AS cut_nums,
                GROUP_CONCAT(DISTINCT ci.part    ORDER BY ci.part SEPARATOR ', ')                       AS parts,
                cm.delivery_to,
                cm.unit_type
             FROM challan_master cm
             LEFT JOIN challan_cuts  cc ON cm.challan_id = cc.challan_id
             LEFT JOIN challan_items ci ON cm.challan_id = ci.challan_id
             WHERE cm.status = 'Sent'
               AND DATE(cm.challan_date) = ?
             GROUP BY cm.buyer, cm.style, cm.color, cm.item
             ORDER BY cm.buyer, cm.style, cm.color, cm.item";

    $stmt = $pdoChallan->prepare($sql);
    $stmt->execute([$sqlDate]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $reportData = [];

    foreach ($rows as $row) {
        $buyer = $row['buyer'];
        $style = $row['style'];
        $color = $row['color'];
        $item  = $row['item'];

        $orderQty      = getOrderQty($pdoTextile, $buyer, $style, $color, $item);
        $cuttingQty    = getCuttingQty($pdoTextile, $buyer, $style, $color, $item, $sqlDate);
        $todaySentQty  = getTodaySentQty($pdoChallan, $buyer, $style, $color, $item, $sqlDate);
        $totalSentQty  = getTotalSentQty($pdoChallan, $buyer, $style, $color, $item, $sqlDate);
        $balanceQty    = max(0, $cuttingQty - $totalSentQty);
        $sentPct       = ($orderQty > 0) ? round(($totalSentQty / $orderQty) * 100, 2) : 0;

        $reportData[] = [
            'buyer'          => $buyer,
            'style'          => $style,
            'color'          => $color,
            'item'           => $item,
            'parts'          => $row['parts']       ?? '-',
            'cut_nums'       => $row['cut_nums']    ?? '-',
            'delivery_to'    => $row['delivery_to'] ?? '',
            'unit_type'      => $row['unit_type']   ?? 'Pcs',
            'order_qty'      => $orderQty,
            'cutting_qty'    => $cuttingQty,
            'today_sent_qty' => $todaySentQty,
            'total_sent_qty' => $totalSentQty,
            'balance_qty'    => $balanceQty,
            'sent_pct'       => $sentPct,
            'remarks'        => '',
        ];
    }

    return $reportData;
}

// ── Show date-picker form if ?generate not set ────────────────────────────────
if (ob_get_length()) ob_clean();

if (!isset($_GET['generate'])) {
    echo '<!DOCTYPE html>
<html>
<head>
    <title>Generate Daily Print Sent Report</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 40px; }
        .form-container { max-width: 500px; margin: 0 auto; padding: 20px;
                          border: 1px solid #ddd; border-radius: 5px; }
        h1 { text-align: center; color: #333; }
        label { display: block; margin-bottom: 8px; }
        input[type="date"] { width: 100%; padding: 8px; margin-bottom: 20px; box-sizing: border-box; }
        input[type="submit"] { background-color: #4CAF50; color: white; padding: 10px 15px;
                               border: none; border-radius: 4px; cursor: pointer; }
        input[type="submit"]:hover { background-color: #45a049; }
    </style>
</head>
<body>
    <div class="form-container">
        <h1>Meek Knit Ltd</h1>
        <h2>Daily Print Sent Report</h2>
        <form method="GET">
            <label for="date">Select Report Date:</label>
            <input type="date" id="date" name="date" value="' . date('Y-m-d') . '" required>
            <input type="hidden" name="generate" value="1">
            <input type="submit" value="Generate Report">
        </form>
    </div>
</body>
</html>';
    exit;
}

ob_end_clean();

// ── Generate PDF ──────────────────────────────────────────────────────────────
$reportData = getReportData($pdoChallan, $pdoTextile, $reportDate);

$pdf = new MYPDF('L', PDF_UNIT, 'A4', true, 'UTF-8', false);
$pdf->SetCreator(PDF_CREATOR);
$pdf->SetAuthor('Meek Knit Ltd');
$pdf->SetTitle('Daily Print Sent Report');
$pdf->SetSubject('Print Sent Report for ' . $reportDate);
$pdf->SetHeaderData('', '', '', '');
$pdf->SetMargins(PDF_MARGIN_LEFT - 5, PDF_MARGIN_TOP + 10, PDF_MARGIN_RIGHT - 5);
$pdf->SetHeaderMargin(PDF_MARGIN_HEADER);
$pdf->SetFooterMargin(PDF_MARGIN_FOOTER + 10);
$pdf->SetAutoPageBreak(TRUE, PDF_MARGIN_BOTTOM + 20);
$pdf->AddPage();
$pdf->SetFont('helvetica', '', 10);

// Date label (top-right)
$pdf->SetY(15);
$pdf->SetX(10);
$pdf->Cell(0, 10, 'Date: ' . date('d-m-Y', strtotime($reportDate)), 0, 1, 'R');
$pdf->Ln(3);

// ── Column widths (landscape A4 ≈ 277 mm usable) ─────────────────────────────
// Buyer | Style | Color | Item | Part | Cut# | Delivery To | Order | Cutting | Today Sent | TTL Sent | Sent% | Balance | Remarks
$colWidths = [22, 23, 23, 18, 18, 22, 28, 16, 16, 22, 15, 15, 17, 20];
// Total = 304 → scale down slightly by using 9pt font & trimmed margins; adjust as needed.

$headers = [
    'Buyer',
    'Style No.',
    'Color',
    'Item',
    'Part',
    'Cut No.',
    'Delivery To',
    'Order Qty',
    'Cutting Qty',
    "Today's\nSent",
    'TTL Sent',
    'Sent%',
    'Balance',
    'Remarks',
];

// Header row
$pdf->SetFillColor(240, 240, 240);
$pdf->SetFont('helvetica', 'B', 8);
foreach ($headers as $i => $header) {
    $pdf->MultiCell($colWidths[$i], 10, $header, 1, 'C', 1, 0);
}
$pdf->Ln();

// Data rows
$pdf->SetFont('helvetica', '', 8);
$fill = false;

$totOrderQty     = 0;
$totCuttingQty   = 0;
$totTodaySent    = 0;
$totTotalSent    = 0;
$totBalance      = 0;

if (empty($reportData)) {
    $pdf->Cell(array_sum($colWidths), 10, 'No sent challans found for the selected date.', 1, 1, 'C');
} else {
    foreach ($reportData as $row) {
        // Row height — MultiCell for wrapping long text
        $rowH = 8;

        $pdf->MultiCell($colWidths[0],  $rowH, $row['buyer'],          1, 'C', $fill, 0);
        $pdf->MultiCell($colWidths[1],  $rowH, $row['style'],          1, 'C', $fill, 0);
        $pdf->MultiCell($colWidths[2],  $rowH, $row['color'],          1, 'C', $fill, 0);
        $pdf->MultiCell($colWidths[3],  $rowH, $row['item'],           1, 'C', $fill, 0);
        $pdf->MultiCell($colWidths[4],  $rowH, $row['parts'],          1, 'C', $fill, 0);
        $pdf->MultiCell($colWidths[5],  $rowH, $row['cut_nums'],       1, 'C', $fill, 0);
        $pdf->MultiCell($colWidths[6],  $rowH, $row['delivery_to'],    1, 'C', $fill, 0);
        $pdf->MultiCell($colWidths[7],  $rowH, $row['order_qty'],      1, 'C', $fill, 0);
        $pdf->MultiCell($colWidths[8],  $rowH, $row['cutting_qty'],    1, 'C', $fill, 0);
        $pdf->MultiCell($colWidths[9],  $rowH, $row['today_sent_qty'], 1, 'C', $fill, 0);
        $pdf->MultiCell($colWidths[10], $rowH, $row['total_sent_qty'], 1, 'C', $fill, 0);

        // Sent% — highlight if > 100
        if ($row['sent_pct'] > 100) {
            $pdf->SetFillColor(255, 255, 255);
            $pdf->SetTextColor(153, 51, 0);
            $pdf->SetFont('helvetica', 'B', 8);
            $pdf->MultiCell($colWidths[11], $rowH, $row['sent_pct'].'%', 1, 'C', true, 0);
            $pdf->SetTextColor(0, 0, 0);
            $pdf->SetFont('helvetica', '', 8);
            $pdf->SetFillColor($fill ? 240 : 255, $fill ? 240 : 255, $fill ? 240 : 255);
        } else {
            $pdf->MultiCell($colWidths[11], $rowH, $row['sent_pct'].'%', 1, 'C', $fill, 0);
        }

        // Balance — highlight if > 0
        if ($row['balance_qty'] > 0) {
            $pdf->SetTextColor(180, 0, 0);
            $pdf->SetFont('helvetica', 'B', 8);
            $pdf->MultiCell($colWidths[12], $rowH, $row['balance_qty'], 1, 'C', $fill, 0);
            $pdf->SetTextColor(0, 0, 0);
            $pdf->SetFont('helvetica', '', 8);
        } else {
            $pdf->MultiCell($colWidths[12], $rowH, $row['balance_qty'], 1, 'C', $fill, 0);
        }

        $pdf->MultiCell($colWidths[13], $rowH, $row['remarks'], 1, 'C', $fill, 0);
        $pdf->Ln();

        $fill = !$fill;

        $totOrderQty   += $row['order_qty'];
        $totCuttingQty += $row['cutting_qty'];
        $totTodaySent  += $row['today_sent_qty'];
        $totTotalSent  += $row['total_sent_qty'];
        $totBalance    += $row['balance_qty'];
    }

    // ── Totals row ────────────────────────────────────────────────────────────
    $overallSentPct = ($totOrderQty > 0) ? round(($totTotalSent / $totOrderQty) * 100, 2) : 0;

    $pdf->SetFont('helvetica', 'B', 8);
    $pdf->SetFillColor(220, 220, 220);

    $spanWidth = $colWidths[0] + $colWidths[1] + $colWidths[2] + $colWidths[3]
               + $colWidths[4] + $colWidths[5] + $colWidths[6];

    $pdf->MultiCell($spanWidth,         8, 'Total',          1, 'C', 1, 0);
    $pdf->MultiCell($colWidths[7],      8, $totOrderQty,     1, 'C', 1, 0);
    $pdf->MultiCell($colWidths[8],      8, $totCuttingQty,   1, 'C', 1, 0);
    $pdf->MultiCell($colWidths[9],      8, $totTodaySent,    1, 'C', 1, 0);
    $pdf->MultiCell($colWidths[10],     8, $totTotalSent,    1, 'C', 1, 0);
    $pdf->MultiCell($colWidths[11],     8, $overallSentPct.'%', 1, 'C', 1, 0);
    $pdf->MultiCell($colWidths[12],     8, $totBalance,      1, 'C', 1, 0);
    $pdf->MultiCell($colWidths[13],     8, '',               1, 'C', 1, 0);
    $pdf->Ln();
}

$pdf->Output('daily_print_sent_report.pdf', 'I');
?>
