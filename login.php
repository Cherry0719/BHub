<?php
session_start();

if (isset($_SESSION['user_id'], $_SESSION['user_role'])) {
    header('Location: ' . ($_SESSION['user_role'] === 'admin' ? 'admindashboard.php' : 'userdashboard.php'));
    exit;
}

require_once __DIR__ . '/db_connect.php';

$emailInput = '';
$errorMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $emailInput = strtolower(trim((string) ($_POST['email'] ?? '')));
    $passwordInput = (string) ($_POST['password'] ?? '');

    if ($emailInput === '' || $passwordInput === '') {
        $errorMessage = 'Please enter both your email address and password.';
    } elseif (!filter_var($emailInput, FILTER_VALIDATE_EMAIL)) {
        $errorMessage = 'Please enter a valid email address.';
    } else {
        try {
            $stmt = $pdo->prepare("
                SELECT id, user_code, full_name, email, password_hash, role, account_status
                FROM users
                WHERE email = :email
                LIMIT 1
            ");
            $stmt->execute([':email' => $emailInput]);
            $user = $stmt->fetch();

            $storedHash = (string) ($user['password_hash'] ?? '');
            $isValidPassword = false;

            if ($user && $storedHash !== '') {
                $isValidPassword = password_verify($passwordInput, $storedHash)
                || hash_equals($storedHash, $passwordInput);
            }

            if (!$user || !$isValidPassword) {
                $errorMessage = 'Invalid email address or password.';
            } else {
                $status = (string) ($user['account_status'] ?? 'Pending Review');
                $role = strtolower((string) ($user['role'] ?? 'user')) === 'admin' ? 'admin' : 'user';

                if ($role !== 'admin' && !in_array($status, ['Approved', 'Active'], true)) {
                    if ($status === 'Rejected') {
                        $errorMessage = 'Your account registration was rejected. Please contact the administrator for assistance.';
                    } else {
                        $errorMessage = 'Your account is still Pending Review. Please wait for administrator approval before logging in.';
                    }
                } else {
                    session_regenerate_id(true);
                    $_SESSION['user_id']   = (int) $user['id'];
                    $_SESSION['user_code'] = (string) ($user['user_code'] ?? '');
                    $_SESSION['user_name'] = (string) ($user['full_name'] ?: 'Registered User');
                    $_SESSION['user_role'] = $role;

                    $logStmt = $pdo->prepare("
                        INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                        VALUES (:uid, :role, 'Authentication', 'Login', 'User logged into Bayanihan Hub.')
                    ");
                    $logStmt->execute([
                        ':uid'  => (int) $user['id'],
                        ':role' => $role,
                    ]);

                    header('Location: ' . ($role === 'admin' ? 'admindashboard.php' : 'userdashboard.php'));
                    exit;
                }
            }
        } catch (PDOException $e) {
            error_log('Login error: ' . $e->getMessage());
            $errorMessage = 'Unable to sign in right now. Please try again.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Login | Bayanihan Hub</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<style>
*{margin:0;padding:0;box-sizing:border-box}
body{min-height:100vh;font-family:Arial,Helvetica,sans-serif;color:#fff;background:#effafa url('Background.png') center/cover fixed}
.page{min-height:100vh;display:flex;flex-direction:column;background:rgba(5,45,78,.72)}
.header{display:flex;align-items:center;gap:12px;padding:8px 25px;color:#fff;background:linear-gradient(110deg,#07539b,#084783);border-bottom:2px solid #168b50}
.logo{width:58px;height:58px;object-fit:contain;flex-shrink:0}
.brand h1{font-size:24px;line-height:1.3}
.brand p{font-size:12px;line-height:1.5;color:#e0efff}
.main{flex:1;display:flex;align-items:center;justify-content:center;padding:38px 18px}
.auth-panel{width:100%;max-width:490px;padding:42px 40px;border:1px solid rgba(255,255,255,.35);border-radius:17px;background:linear-gradient(145deg,rgba(7,83,155,.97),rgba(8,124,145,.97) 65%,rgba(7,155,104,.97));box-shadow:0 18px 48px rgba(0,0,0,.24)}
.icon{width:68px;height:68px;display:grid;place-items:center;margin-bottom:22px;border:1px solid rgba(255,255,255,.45);border-radius:18px;background:rgba(255,255,255,.13);font-size:29px}
.eyebrow{color:#c9f7e5;font-size:11px;font-weight:bold;letter-spacing:1.5px;text-transform:uppercase}
h2{margin:9px 0 10px;font-size:29px;line-height:1.2}
.intro{margin-bottom:25px;color:#effcff;font-size:13px;line-height:1.7}
.form-group{margin-bottom:18px}
label{display:block;margin-bottom:8px;color:#fff;font-size:12px;font-weight:bold}
.input-wrap{position:relative}
input{width:100%;min-height:47px;padding:12px 46px 12px 14px;border:1px solid rgba(255,255,255,.55);border-radius:8px;outline:none;background:rgba(255,255,255,.96);color:#123b68;font:inherit;font-size:13px}
input[type="email"]{padding-right:14px}
input:focus{border-color:#baf5dc;box-shadow:0 0 0 3px rgba(255,255,255,.17)}
.toggle{position:absolute;top:50%;right:12px;transform:translateY(-50%);width:28px;height:28px;border:0;background:transparent;color:#07539b;cursor:pointer}
.row-link{display:flex;justify-content:flex-end;margin:-6px 0 18px}
.row-link a{color:#e5fff4;font-size:12px;font-weight:bold;text-decoration:underline}
button.primary,.home-button{width:100%;min-height:47px;border-radius:8px;font-size:13px;font-weight:bold;cursor:pointer;transition:.2s}
.primary{border:0;color:#07539b;background:#fff}
.primary:hover{background:#eafff4;transform:translateY(-1px)}
.message{margin-bottom:17px;padding:12px;border-radius:8px;background:#fff;color:#123b68;font-size:12px;line-height:1.6;overflow-wrap:anywhere}
.message.error{border-left:4px solid #d93636}
.links{margin-top:20px;text-align:center;color:#eaf8ff;font-size:12px;line-height:1.9}
.links a{color:#fff;font-weight:bold;text-decoration:underline}
.home-button{display:flex;align-items:center;justify-content:center;margin-top:14px;border:1px solid rgba(255,255,255,.55);color:#fff;background:rgba(255,255,255,.13);text-decoration:none}
.home-button:hover{background:rgba(255,255,255,.22)}
.footer{padding:15px 20px;color:#e7f3ff;background:linear-gradient(110deg,#07539b,#084783);border-top:2px solid #168b50;text-align:center;font-size:11px;line-height:1.6}
@media(max-width:600px){.header{padding:8px 14px}.logo{width:47px;height:47px}.brand h1{font-size:20px}.brand p{font-size:10px}.main{padding:25px 14px}.auth-panel{padding:30px 23px}.auth-panel h2{font-size:25px}.footer{font-size:10px}}
@media(max-width:380px){.header{gap:8px;padding:8px 11px}.logo{width:41px;height:41px}.brand h1{font-size:17px}.brand p{font-size:9px}.auth-panel{padding:25px 17px}}
</style>
</head>
<body>
<div class="page">
<header class="header">
<img src="Logo.png" alt="Bayanihan Hub Logo" class="logo">
<div class="brand"><h1>Bayanihan Hub</h1><p>Community Volunteer and Assistance Coordination System</p></div>
</header>
<main class="main">
<section class="auth-panel">
<div class="eyebrow">Account Sign In</div>
<h2>Login</h2>
<p class="intro">Sign in using your registered Bayanihan Hub email address and password.</p>

<?php if ($errorMessage !== ''): ?>
    <div class="message error" role="alert" aria-live="polite"><?php echo htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>

<form method="POST" action="login.php" id="loginForm">
    <div class="form-group">
        <label for="email">Email Address</label>
        <input type="email" id="email" name="email" value="<?php echo htmlspecialchars($emailInput, ENT_QUOTES, 'UTF-8'); ?>" autocomplete="email" placeholder="Enter your email address" required>
    </div>

    <div class="form-group">
        <label for="password">Password</label>
        <div class="input-wrap">
            <input type="password" id="password" name="password" autocomplete="current-password" placeholder="Enter your password" required>
            <button type="button" class="toggle" data-target="password" aria-label="Show password"><i class="fa-solid fa-eye"></i></button>
        </div>
    </div>

    <div class="row-link">
        <a href="forgot_password.php">Forgot Password?</a>
    </div>

    <button type="submit" class="primary">SIGN IN <i class="fa-solid fa-arrow-right"></i></button>
</form>

<div class="links">Don't have an account yet? <a href="register.php">Register here</a></div>
<a class="home-button" href="index.php"><i class="fa-solid fa-house" style="margin-right:8px" aria-hidden="true"></i> BACK TO HOME</a>
</section>
</main>
<footer class="footer"><strong>Bayanihan Hub: Community Volunteer and Assistance Coordination System</strong><br>© <?php echo date('Y'); ?> Bayanihan Hub. All Rights Reserved.</footer>
</div>
<script>
document.querySelectorAll('.toggle').forEach(btn=>btn.addEventListener('click',function(){const input=document.getElementById(this.dataset.target),icon=this.querySelector('i'),show=input.type==='password';input.type=show?'text':'password';icon.classList.toggle('fa-eye',!show);icon.classList.toggle('fa-eye-slash',show);this.setAttribute('aria-label',show?'Hide password':'Show password');}));
</script>
</body>
</html>