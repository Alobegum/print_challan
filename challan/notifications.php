<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$conn_challan = mysqli_connect("localhost", "root", "", "challan_tracking_db");
$user_id = $_SESSION['user_id'];

// Mark all as read
if (isset($_POST['mark_all_read'])) {
    mysqli_query($conn_challan, "UPDATE notifications SET is_read = 1, read_at = NOW() WHERE user_id = '$user_id'");
    header("Location: notifications.php");
    exit();
}

// Mark single as read
if (isset($_GET['mark_read'])) {
    $notif_id = mysqli_real_escape_string($conn_challan, $_GET['mark_read']);
    mysqli_query($conn_challan, "UPDATE notifications SET is_read = 1, read_at = NOW() WHERE notification_id = '$notif_id' AND user_id = '$user_id'");
    header("Location: notifications.php");
    exit();
}

// Get all notifications
$query = "SELECT n.*, cm.challan_number 
          FROM notifications n
          LEFT JOIN challan_master cm ON n.challan_id = cm.challan_id
          WHERE n.user_id = '$user_id'
          ORDER BY n.created_at DESC";
$notifications = mysqli_query($conn_challan, $query);

// Get unread count
$unread_count = mysqli_fetch_assoc(mysqli_query($conn_challan, 
    "SELECT COUNT(*) as count FROM notifications WHERE user_id = '$user_id' AND is_read = 0"
))['count'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notifications</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <style>
        .notification-item {
            border-left: 4px solid #007bff;
            padding: 15px;
            margin-bottom: 15px;
            background: #f8f9fa;
            border-radius: 5px;
        }
        .notification-item.unread {
            background: #e7f3ff;
            border-left-color: #28a745;
        }
    </style>
</head>
<body>
    <div class="container mt-4">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h2><i class="fas fa-bell"></i> Notifications (<?php echo $unread_count; ?> unread)</h2>
            <div>
                <?php if ($unread_count > 0): ?>
                    <form method="POST" style="display: inline;">
                        <button type="submit" name="mark_all_read" class="btn btn-success">
                            <i class="fas fa-check-double"></i> Mark All as Read
                        </button>
                    </form>
                <?php endif; ?>
                <a href="dashboard.php" class="btn btn-secondary">
                    <i class="fas fa-arrow-left"></i> Back to Dashboard
                </a>
            </div>
        </div>
        
        <?php if (mysqli_num_rows($notifications) > 0): ?>
            <?php while ($notif = mysqli_fetch_assoc($notifications)): ?>
                <div class="notification-item <?php echo $notif['is_read'] ? '' : 'unread'; ?>">
                    <div class="d-flex justify-content-between align-items-start">
                        <div style="flex: 1;">
                            <h5><?php echo htmlspecialchars($notif['title']); ?></h5>
                            <p><?php echo htmlspecialchars($notif['message']); ?></p>
                            <small class="text-muted">
                                <i class="fas fa-clock"></i> 
                                <?php echo date('d-m-Y H:i', strtotime($notif['created_at'])); ?>
                                <?php if ($notif['challan_number']): ?>
                                    | Challan: <?php echo htmlspecialchars($notif['challan_number']); ?>
                                <?php endif; ?>
                            </small>
                        </div>
                        <div class="ml-3">
                            <?php if (!$notif['is_read']): ?>
                                <a href="?mark_read=<?php echo $notif['notification_id']; ?>" 
                                   class="btn btn-sm btn-outline-primary" title="Mark as read">
                                    <i class="fas fa-check"></i>
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endwhile; ?>
        <?php else: ?>
            <div class="alert alert-info">
                <i class="fas fa-info-circle"></i> No notifications found.
            </div>
        <?php endif; ?>
    </div>
</body>
</html>