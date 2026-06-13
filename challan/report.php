<?php
session_start();

$conn = mysqli_connect("localhost", "root", "", "textile_db");
$conn_challan = mysqli_connect("localhost", "root", "", "challan_tracking_db");

if (!$conn || !$conn_challan) {
    die("DB Connection Failed");
}

/* ===============================
   OPTIONAL STYLE FILTER
================================ */
$styleFilter = $_GET['style'] ?? '';
$styleFilter = trim($styleFilter);

$where = '';
if ($styleFilter !== '') {
    $styleFilter = mysqli_real_escape_string($conn, $styleFilter);
    $where = "WHERE bd.style = '$styleFilter'";
}

/* ===============================
   MAIN QUERY (FIXED & SAFE)
   - bundle_data.qty = actual qty
   - cut_send_history = event table
================================ */
$sql = "
WITH ranked_parts AS (
    SELECT
        buyer,
        style,
        color,
        part,
        SUM(qty) AS part_qty,
        ROW_NUMBER() OVER (PARTITION BY buyer, style, color ORDER BY part) AS rn
    FROM textile_db.bundle_data
    GROUP BY buyer, style, color, part
)

SELECT
    rp.buyer,
    rp.style,
    rp.color,
    rp.part,
    rp.part_qty AS cut_qty,
    IFNULL(ps.sent_qty, 0) AS print_sent,
    IFNULL(pr.rcvd_qty, 0) AS print_rcvd

FROM ranked_parts rp

LEFT JOIN (
    SELECT style, color, part, SUM(quantity) AS sent_qty
    FROM (
        SELECT DISTINCT
            style,
            color,
            part,
            challan_id,
            quantity
        FROM challan_tracking_db.cut_send_history
        WHERE type = 'Print'
          AND status = 'Sent'
    ) x
    GROUP BY style, color, part
) ps
    ON ps.style = rp.style
   AND ps.color = rp.color
   AND ps.part  = rp.part

LEFT JOIN (
    SELECT style, color, part, SUM(quantity) AS rcvd_qty
    FROM (
        SELECT DISTINCT
            style,
            color,
            part,
            challan_id,
            quantity
        FROM challan_tracking_db.cut_send_history
        WHERE type = 'Print'
          AND status = 'Received'
    ) y
    GROUP BY style, color, part
) pr
    ON pr.style = rp.style
   AND pr.color = rp.color
   AND pr.part  = rp.part

WHERE rp.rn = 1
";
if ($styleFilter !== '') {
    $styleFilter = mysqli_real_escape_string($conn, $styleFilter);
    $sql .= " AND rp.style = '$styleFilter'";
}




$result = mysqli_query($conn, $sql);
if (!$result) {
    die("SQL ERROR: " . mysqli_error($conn));
}

/* ===============================
   GRAND TOTALS
================================ */
$tot_cut = $tot_sent = $tot_rcvd = 0;
?>

<!DOCTYPE html>
<html>
<head>
    <title>Print Status Report</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
</head>

<body class="bg-light">

<div class="container-fluid mt-4">
    <h3 class="mb-3">🖨️ Print Status Report</h3>

    <!-- FILTER -->
    <form method="GET" class="form-inline mb-3">
        <input type="text" name="style" class="form-control mr-2"
               placeholder="Filter by Style (optional)"
               value="<?php echo htmlspecialchars($styleFilter); ?>">
        <button class="btn btn-primary">Search</button>

        <?php if ($styleFilter !== ''): ?>
            <a href="print_status_report.php" class="btn btn-secondary ml-2">Clear</a>
        <?php endif; ?>
    </form>

    <!-- TABLE -->
    <table class="table table-bordered table-sm table-striped">
        <thead class="thead-dark text-center">
            <tr>
                <th>Buyer</th>
                <th>Style</th>
                <th>Color</th>
                <th>Cut Qty</th>
                <th>Print Sent</th>
                <th>Print Balance</th>
                <th>Print Rcvd</th>
                <th>Rcvd Balance</th>
            </tr>
        </thead>

        <tbody class="text-center">
        <?php if (mysqli_num_rows($result) > 0): ?>
            <?php while ($row = mysqli_fetch_assoc($result)): 
                $print_balance = $row['cut_qty'] - $row['print_sent'];
                $rcvd_balance  = $row['print_sent'] - $row['print_rcvd'];

                $tot_cut  += $row['cut_qty'];
                $tot_sent += $row['print_sent'];
                $tot_rcvd += $row['print_rcvd'];
            ?>
            <tr>
                <td><?php echo htmlspecialchars($row['buyer']); ?></td>
                <td><?php echo htmlspecialchars($row['style']); ?></td>
                <td><?php echo htmlspecialchars($row['color']); ?></td>

                <td class="font-weight-bold"><?php echo $row['cut_qty']; ?></td>

                <td><?php echo $row['print_sent']; ?></td>

                <td class="<?php echo $print_balance > 0 ? 'text-danger font-weight-bold' : 'text-success'; ?>">
                    <?php echo $print_balance; ?>
                </td>

                <td><?php echo $row['print_rcvd']; ?></td>

                <td class="<?php echo $rcvd_balance > 0 ? 'text-warning font-weight-bold' : 'text-success'; ?>">
                    <?php echo $rcvd_balance; ?>
                </td>
            </tr>
            <?php endwhile; ?>

            <!-- TOTAL ROW -->
            <tr class="bg-dark text-white font-weight-bold">
                <td colspan="3" class="text-right">TOTAL</td>
                <td><?php echo $tot_cut; ?></td>
                <td><?php echo $tot_sent; ?></td>
                <td><?php echo $tot_cut - $tot_sent; ?></td>
                <td><?php echo $tot_rcvd; ?></td>
                <td><?php echo $tot_sent - $tot_rcvd; ?></td>
            </tr>

        <?php else: ?>
            <tr>
                <td colspan="8" class="text-center text-muted">No data found</td>
            </tr>
        <?php endif; ?>
        </tbody>
    </table>
</div>

</body>
</html>
