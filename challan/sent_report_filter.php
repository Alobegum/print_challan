<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$conn = mysqli_connect("localhost", "root", "", "textile_db");
// Get unique buyers for the filter
$buyer_query = "SELECT DISTINCT buyer FROM bundle_data ORDER BY buyer";
$buyer_result = mysqli_query($conn, $buyer_query);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Sent Report - Date Selection</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <style>
        body { background-color: #f5f5f5; font-family: 'Segoe UI', sans-serif; }
        .navbar-custom { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); }
        .report-card { 
            background: white; border-radius: 15px; padding: 40px; 
            box-shadow: 0 5px 15px rgba(0,0,0,0.1); max-width: 600px; margin: 50px auto; 
        }
        .btn-generate {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            border: none; color: white; font-weight: 600; padding: 12px;
        }
    </style>
</head>
<body>
    <nav class="navbar navbar-expand-lg navbar-dark navbar-custom">
        <div class="container">
            <a class="navbar-brand" href="dashboard.php"><i class="fas fa-industry"></i> Challan System</a>
        </div>
    </nav>

    <div class="container">
        <div class="report-card">
            <h3 class="text-center mb-4"><i class="fas fa-file-pdf text-danger"></i> Print/Emb Sent Report</h3>
            <p class="text-muted text-center">Select a date range to generate the PDF summary report of all sent items.</p>
            <hr>
            
            <form action="print_sent_date_range_pdf.php" method="GET" target="_blank">
                <div class="row">
                    <div class="col-md-6 form-group">
                        <label>From Date</label>
                        <input type="date" name="start_date" class="form-control" value="<?php echo date('Y-m-d'); ?>" required>
                    </div>
                    <div class="col-md-6 form-group">
                        <label>To Date</label>
                        <input type="date" name="end_date" class="form-control" value="<?php echo date('Y-m-d'); ?>" required>
                    </div>
                </div>

                <div class="form-group">
                    <label>Buyer (Optional)</label>
                    <select name="buyer" class="form-control">
                        <option value="">-- All Buyers --</option>
                        <?php while($b = mysqli_fetch_assoc($buyer_result)) echo "<option value='{$b['buyer']}'>{$b['buyer']}</option>"; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label>Type</label>
                    <select name="type" class="form-control">
                        <option value="">All (Print & Emb)</option>
                        <option value="Print">Print Only</option>
                        <option value="Emb">Embroidery Only</option>
                    </select>
                </div>

                <button type="submit" class="btn btn-generate btn-block mt-4">
                    <i class="fas fa-print"></i> Generate PDF Report
                </button>
            </form>
        </div>
    </div>
</body>
</html>