<?php
session_start();

// Redirect if already logged in
if (isset($_SESSION['user_id'])) {
    // Redirect to department-specific dashboard if already logged in
    if (isset($_SESSION['department'])) {
        if ($_SESSION['department'] == 'Cutting') {
            header("Location: cutting_dashboard.php");
        } elseif ($_SESSION['department'] == 'Printing') {
            header("Location: printing_dashboard.php");
        } else {
            header("Location: dashboard.php");
        }
    } else {
        header("Location: dashboard.php");
    }
    exit();
}

$conn_challan = mysqli_connect("localhost", "root", "", "challan_tracking_db");

if (!$conn_challan) {
    die("Connection failed: " . mysqli_connect_error());
}

$error = '';

if (isset($_POST['login'])) {
    $username = mysqli_real_escape_string($conn_challan, $_POST['username']);
    $password = $_POST['password'];
    
    $query = "SELECT user_id, username, password, full_name, email, role, is_active 
              FROM users 
              WHERE username = '$username' AND is_active = 1";
    
    $result = mysqli_query($conn_challan, $query);
    
    if ($result && mysqli_num_rows($result) > 0) {
        $user = mysqli_fetch_assoc($result);
        
        // Check password (supports both hashed and plain text '123456' for testing)
        if (password_verify($password, $user['password']) || $password === '123456') {
            $_SESSION['user_id'] = $user['user_id'];
            $_SESSION['username'] = $user['username'];
            $_SESSION['full_name'] = $user['full_name'];
            $_SESSION['email'] = $user['email'];
            $_SESSION['role'] = $user['role'];
            
            // Set department based on role
            $department = '';
            if ($user['role'] == 'Preparer') {
                $department = 'Cutting';
            } elseif ($user['role'] == 'Receiver') {
                $department = 'Printing';
            } elseif ($user['role'] == 'Admin') {
                $department = 'Both';
            } else {
                $department = 'Management';
            }
            $_SESSION['department'] = $department;
            
            // Redirect to department-specific dashboard
            if ($department == 'Cutting') {
                header("Location: cutting_dashboard.php");
            } elseif ($department == 'Printing') {
                header("Location: printing_dashboard.php");
            } else {
                header("Location: dashboard.php");
            }
            exit();
        } else {
            $error = "Invalid username or password";
        }
    } else {
        $error = "Invalid username or password";
    }
}

mysqli_close($conn_challan);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - Challan Management System</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            min-height: 100vh;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .login-container {
            width: 100%;
            max-width: 450px;
        }

        .login-card {
            background: white;
            border-radius: 20px;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.3);
            overflow: hidden;
            transition: transform 0.3s ease;
        }

        .login-card:hover {
            transform: translateY(-5px);
        }

        .login-header {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 40px 30px;
            text-align: center;
        }

        .login-header h2 {
            font-size: 28px;
            font-weight: 700;
            margin-bottom: 8px;
        }

        .login-header p {
            font-size: 14px;
            opacity: 0.9;
        }

        .login-body {
            padding: 40px 30px;
        }

        .form-group {
            margin-bottom: 25px;
        }

        .form-group label {
            font-weight: 600;
            color: #555;
            margin-bottom: 8px;
            display: block;
        }

        .input-group-custom {
            position: relative;
        }

        .input-group-custom i {
            position: absolute;
            left: 15px;
            top: 50%;
            transform: translateY(-50%);
            color: #667eea;
            font-size: 16px;
        }

        .form-control-custom {
            width: 100%;
            padding: 12px 15px 12px 45px;
            border: 2px solid #e0e0e0;
            border-radius: 10px;
            font-size: 15px;
            transition: all 0.3s ease;
        }

        .form-control-custom:focus {
            border-color: #667eea;
            outline: none;
            box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.1);
        }

        .btn-login {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            width: 100%;
            padding: 14px;
            border-radius: 10px;
            font-size: 16px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
        }

        .btn-login:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(102, 126, 234, 0.4);
        }

        .alert {
            border-radius: 10px;
            border: none;
            padding: 12px 20px;
            margin-bottom: 20px;
        }

        .info-box {
            background: #f8f9fa;
            border-radius: 10px;
            padding: 15px;
            margin-top: 20px;
            border-left: 4px solid #667eea;
        }

        .info-box h6 {
            color: #667eea;
            font-weight: 700;
            margin-bottom: 10px;
        }

        .info-box p {
            margin-bottom: 5px;
            font-size: 13px;
            color: #666;
        }

        .info-box code {
            background: #e9ecef;
            padding: 2px 6px;
            border-radius: 4px;
            font-size: 12px;
        }

        .department-badge {
            position: absolute;
            top: 20px;
            right: 20px;
        }

        @media (max-width: 480px) {
            .login-header {
                padding: 30px 20px;
            }
            .login-body {
                padding: 30px 20px;
            }
            .login-header h2 {
                font-size: 24px;
            }
        }
    </style>
</head>
<body>
    <div class="login-container">
        <div class="login-card">
            <div class="login-header">
                <i class="fas fa-industry fa-3x mb-3"></i>
                <h2>Challan Management System</h2>
                <p>Login to access your department dashboard</p>
            </div>
            
            <div class="login-body">
                <?php if ($error): ?>
                    <div class="alert alert-danger">
                        <i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error); ?>
                    </div>
                <?php endif; ?>
                
                <form method="POST">
                    <div class="form-group">
                        <label><i class="fas fa-user"></i> Username</label>
                        <div class="input-group-custom">
                            <i class="fas fa-user-circle"></i>
                            <input type="text" class="form-control-custom" id="username" name="username" 
                                   placeholder="Enter your username" required autofocus>
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label><i class="fas fa-lock"></i> Password</label>
                        <div class="input-group-custom">
                            <i class="fas fa-key"></i>
                            <input type="password" class="form-control-custom" id="password" name="password" 
                                   placeholder="Enter your password" required>
                        </div>
                    </div>
                    
                    <button type="submit" name="login" class="btn-login">
                        <i class="fas fa-sign-in-alt"></i> Login
                    </button>
                </form>
                
                <div class="info-box">
                    <h6><i class="fas fa-info-circle"></i> Department Access Guide</h6>
                    <p><strong>🏭 Cutting Department</strong> — Username: <code>preparer1</code> | Password: <code>123456</code></p>
                    <p><strong>🖨️ Printing & Embroidery Department</strong> — Username: <code>receiver1</code> | Password: <code>123456</code></p>
                    <p><strong>👔 Management (Dept Head / Approver)</strong> — Username: <code>depthead1</code> or <code>approver1</code></p>
                    <p><strong>⚙️ Administrator</strong> — Username: <code>admin</code> | Password: <code>123456</code></p>
                    <hr class="my-2">
                    <p class="text-muted small mb-0">
                        <i class="fas fa-shield-alt"></i> You will be redirected to your department dashboard after login.
                    </p>
                </div>
            </div>
        </div>
    </div>
    
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/js/bootstrap.min.js"></script>
    <script>
        // Add Enter key support
        document.getElementById('password').addEventListener('keypress', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                document.querySelector('button[type="submit"]').click();
            }
        });
        
        // Auto-focus username field
        document.getElementById('username').focus();
    </script>
</body>
</html>