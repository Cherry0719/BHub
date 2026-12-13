<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/db_connect.php';

$userId = (int) $_SESSION['user_id'];
$userName = $_SESSION['user_name'] ?? 'Registered User';
$userRole = strtolower((string) ($_SESSION['user_role'] ?? 'user')) === 'admin' ? 'admin' : 'user';
$userAvatar = strtoupper(substr(trim($userName), 0, 1) ?: 'U');
$isVolunteer = false;

$defaultFullName = '';
$defaultContact = '';
$defaultAddress = '';
$defaultEmail = '';

try {
    $stmt = $pdo->prepare("
        SELECT full_name, contact_number, address, email, volunteer_status
        FROM users
        WHERE id = :id
        LIMIT 1
    ");
    $stmt->execute([':id' => $userId]);
    $userRow = $stmt->fetch();

    if ($userRow) {
        $defaultFullName = $userRow['full_name'] ?? $userName;
        $defaultContact = $userRow['contact_number'] ?? '';
        $defaultAddress = $userRow['address'] ?? '';
        $defaultEmail = $userRow['email'] ?? '';
        $isVolunteer = strtolower((string) ($userRow['volunteer_status'] ?? '')) === 'approved';
        $userName = $defaultFullName ?: $userName;
        $userAvatar = strtoupper(substr(trim($userName), 0, 1) ?: 'U');
    }
} catch (PDOException $e) {
    error_log('Request assistance user lookup error: ' . $e->getMessage());
}

$submitted = false;
$errorMessage = '';
$createdCode = '';

$formData = [
    'full_name'       => $defaultFullName,
    'contact_number'  => $defaultContact,
    'address'         => $defaultAddress,
    'category'        => '',
    'urgency'         => '',
    'details'         => '',
    'additional_info' => '',
];

$allowedCategories = [
    'Food Assistance',
    'Medical Assistance',
    'Financial Assistance',
    'Educational Assistance',
    'Emergency Assistance',
    'Community Support',
    'Other',
];

$allowedUrgencies = ['Low', 'Medium', 'High'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formData['full_name'] = trim((string) ($_POST['full_name'] ?? ''));
    $formData['contact_number'] = trim((string) ($_POST['contact_number'] ?? ''));
    $formData['address'] = trim((string) ($_POST['address'] ?? ''));
    $formData['category'] = trim((string) ($_POST['category'] ?? ''));
    $formData['urgency'] = trim((string) ($_POST['urgency'] ?? ''));
    $formData['details'] = trim((string) ($_POST['details'] ?? ''));
    $formData['additional_info'] = trim((string) ($_POST['additional_info'] ?? ''));

    if (
        $formData['full_name'] === '' ||
        $formData['contact_number'] === '' ||
        $formData['address'] === '' ||
        !in_array($formData['category'], $allowedCategories, true) ||
        !in_array($formData['urgency'], $allowedUrgencies, true) ||
        $formData['details'] === ''
    ) {
        $errorMessage = 'Please complete all required fields with valid selections.';
    } elseif (mb_strlen($formData['details']) > 2000) {
        $errorMessage = 'Request details must not exceed 2,000 characters.';
    } elseif (mb_strlen($formData['additional_info']) > 1000) {
        $errorMessage = 'Additional information must not exceed 1,000 characters.';
    } else {
        try {
            $pdo->beginTransaction();

            $createdCode = 'BH-AR-' . strtoupper(bin2hex(random_bytes(3)));
            $nameParts = preg_split('/\s+/', $formData['full_name']) ?: [];
            $firstName = $nameParts[0] ?? null;
            $lastName = count($nameParts) > 1 ? end($nameParts) : null;

            $insertStmt = $pdo->prepare("
                INSERT INTO assistance_requests (
                    request_code, user_id, applicant_first_name, applicant_last_name,
                    full_name, contact_number, email, address,
                    category, urgency, details, additional_info, status
                ) VALUES (
                    :request_code, :user_id, :first_name, :last_name,
                    :full_name, :contact_number, :email, :address,
                    :category, :urgency, :details, :additional_info, 'Pending'
                )
            ");

            $insertStmt->execute([
                ':request_code'    => $createdCode,
                ':user_id'         => $userId,
                ':first_name'      => $firstName,
                ':last_name'       => $lastName,
                ':full_name'       => $formData['full_name'],
                ':contact_number'  => $formData['contact_number'],
                ':email'           => $defaultEmail !== '' ? $defaultEmail : null,
                ':address'         => $formData['address'],
                ':category'        => $formData['category'],
                ':urgency'         => $formData['urgency'],
                ':details'         => $formData['details'],
                ':additional_info' => $formData['additional_info'] !== '' ? $formData['additional_info'] : null,
            ]);

            $notifStmt = $pdo->prepare("
                INSERT INTO notifications (user_id, category, title, message, is_read)
                VALUES (:user_id, 'assistance', :title, :message, 0)
            ");
            $notifStmt->execute([
                ':user_id' => $userId,
                ':title'   => 'Assistance Request Submitted',
                ':message' => 'Your ' . $formData['category'] . ' request (' . $createdCode . ') has been submitted and is Pending review.',
            ]);

            $logStmt = $pdo->prepare("
                INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                VALUES (:user_id, :actor_role, 'Assistance Requests', 'Submit Request', :description)
            ");
            $logStmt->execute([
                ':user_id'     => $userId,
                ':actor_role'  => $userRole,
                ':description' => 'Submitted assistance request ' . $createdCode . ' (' . $formData['category'] . ').',
            ]);

            $pdo->commit();
            $submitted = true;
            $formData['category'] = '';
            $formData['urgency'] = '';
            $formData['details'] = '';
            $formData['additional_info'] = '';
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Request assistance insert error: ' . $e->getMessage());
            $errorMessage = 'Unable to save your request right now. Please try again.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Request Assistance | Bayanihan Hub</title>

    <style>
        :root {
            --blue: #07539b;
            --navy: #073b70;
            --green: #168b50;
            --text: #123b68;
            --muted: #607b9d;
            --border: #d9eaf4;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            min-height: 100vh;
            font-family: Arial, Helvetica, sans-serif;
            color: var(--text);
            background: #effafa url("Background.png") center/cover fixed;
        }

        .page {
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            background: rgba(242, 252, 251, 0.78);
        }

        /* HEADER - matching User Dashboard */
        .header {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 8px 25px;
            color: white;
            background: linear-gradient(110deg, #07539b, #084783);
            border-bottom: 2px solid var(--green);
        }

        .logo {
            width: 58px;
            height: 58px;
            object-fit: contain;
            flex-shrink: 0;
        }

        .brand h1 {
            font-size: 24px;
            line-height: 1.3;
        }

        .brand p {
            color: #e0efff;
            font-size: 12px;
            line-height: 1.5;
        }

        .user-account {
            display: flex;
            align-items: center;
            gap: 9px;
            margin-left: auto;
            color: white;
        }

        .avatar {
            width: 38px;
            height: 38px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: #d9edff;
            color: var(--blue);
            font-weight: bold;
            font-size: 18px;
        }

        .user-account strong {
            display: block;
            font-size: 12px;
        }

        .user-account small {
            display: block;
            margin-top: 3px;
            color: #d8e9fa;
            font-size: 10px;
        }

        /* MAIN LAYOUT */
        .layout {
            display: grid;
            grid-template-columns: 235px minmax(0, 1fr);
            flex: 1;
            width: 100%;
            max-width: 1600px;
            margin: 0 auto;
        }

        /* SIDEBAR - matching User Dashboard */
        .sidebar {
            padding: 24px 12px;
            color: white;
            background: linear-gradient(160deg, #084783, #073b70);
        }

        .sidebar h2 {
            margin: 0 10px 8px;
            font-size: 21px;
        }

        .sidebar-description {
            margin: 0 10px 20px;
            color: #c8e3fa;
            font-size: 12px;
            line-height: 1.6;
        }

        .menu-heading {
            padding: 13px 10px 10px;
            margin-bottom: 8px;
            border-top: 1px solid rgba(255,255,255,.2);
            color: #a8d6ef;
            font-size: 11px;
            font-weight: bold;
        }

        .menu {
            display: grid;
            gap: 4px;
        }

        .menu-item {
            display: flex;
            align-items: center;
            gap: 10px;
            min-height: 42px;
            padding: 9px 10px;
            border-radius: 9px;
            color: white;
            font-size: 12px;
            line-height: 1.5;
            overflow-wrap: anywhere;
            text-decoration: none;
        }

        .menu-item.active {
            background: #079c68;
            font-weight: bold;
        }

        .menu-item:hover {
            background: rgba(255,255,255,.12);
        }

        .menu-item.active:hover {
            background: #079c68;
        }

        .menu-icon {
            width: 28px;
            height: 28px;
            flex: 0 0 28px;
            display: grid;
            place-items: center;
            border-radius: 7px;
            background: rgba(255,255,255,.13);
            font-size: 17px;
        }

        .logout-item {
            margin-top: 25px;
            padding-top: 15px;
            border-top: 1px solid rgba(255,255,255,.2);
        }

        /* CONTENT */
        .content {
            min-width: 0;
            padding: 22px 25px;
        }

        .page-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            margin-bottom: 16px;
        }

        .page-heading h2 {
            margin-top: 6px;
            color: #084783;
            font-size: 32px;
        }

        .form-panel {
            min-width: 0;
            padding: 22px;
            background: rgba(255,255,255,.96);
            border: 1px solid var(--border);
            border-radius: 10px;
            box-shadow: 0 3px 12px rgba(10, 65, 100, .04);
        }

        .form-panel h3 {
            margin-bottom: 6px;
            color: #084783;
            font-size: 18px;
        }

        .form-description {
            margin-bottom: 20px;
            color: #607b9d;
            font-size: 12px;
            line-height: 1.6;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 17px 20px;
        }

        .form-group {
            min-width: 0;
            display: flex;
            flex-direction: column;
            gap: 7px;
        }

        .form-group.full-width {
            grid-column: 1 / -1;
        }

        label {
            color: #084783;
            font-size: 12px;
            font-weight: bold;
        }

        .required {
            color: #d93025;
        }

        input,
        select,
        textarea {
            width: 100%;
            min-width: 0;
            padding: 11px 12px;
            border: 1px solid #cfe2f0;
            border-radius: 8px;
            outline: none;
            color: #244d78;
            background: #fff;
            font-family: Arial, Helvetica, sans-serif;
            font-size: 13px;
        }

        input:focus,
        select:focus,
        textarea:focus {
            border-color: #0872bd;
            box-shadow: 0 0 0 3px rgba(8,114,189,.10);
        }

        textarea {
            min-height: 125px;
            resize: vertical;
            line-height: 1.6;
        }

        .field-hint {
            color: #607b9d;
            font-size: 10px;
            line-height: 1.5;
        }

        .form-actions {
            display: flex;
            justify-content: flex-end;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 22px;
            padding-top: 18px;
            border-top: 1px solid #e5eff5;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 42px;
            padding: 11px 20px;
            border: none;
            border-radius: 8px;
            font-size: 12px;
            font-weight: bold;
            cursor: pointer;
            text-decoration: none;
        }

        .btn-secondary {
            color: #07539b;
            background: #edf6fb;
            border: 1px solid #cfe2f0;
        }

        .btn-primary {
            color: white;
            background: linear-gradient(110deg, #07539b, #079b78);
        }

        .btn-primary:hover {
            filter: brightness(.96);
        }

        .notice {
            padding: 15px 17px;
            margin-bottom: 18px;
            border: 1px solid #b9e8ce;
            border-radius: 9px;
            color: #087443;
            background: #eafaf1;
            font-size: 13px;
            line-height: 1.6;
        }

        .notice strong {
            display: block;
            margin-bottom: 4px;
            font-size: 15px;
        }

        .notice.error {
            border-color: #f3c2c6;
            color: #a12626;
            background: #fff0f1;
        }

        /* FOOTER - matching User Dashboard */
        .footer {
            margin-top: auto;
            padding: 14px 25px;
            text-align: center;
            color: white;
            background: #07539b;
            border-top: 2px solid #168b50;
            font-size: 11px;
            line-height: 1.8;
        }

        .footer strong {
            font-size: 12px;
        }

        .footer p {
            margin-top: 3px;
            color: #d7eaff;
        }

        /* TABLET */
        @media (max-width: 1100px) {
            .layout {
                grid-template-columns: 210px minmax(0, 1fr);
            }

            .content {
                padding: 20px 16px;
            }
        }

        /* MOBILE */
        @media (max-width: 680px) {
            body {
                background-attachment: scroll;
            }

            .header {
                padding: 9px 12px;
                gap: 9px;
            }

            .logo {
                width: 45px;
                height: 45px;
            }

            .brand h1 {
                font-size: 18px;
            }

            .brand p {
                max-width: 250px;
                font-size: 9px;
            }

            .user-account {
                gap: 0;
            }

            .user-account > div:last-child {
                display: none;
            }

            .avatar {
                width: 32px;
                height: 32px;
            }

            .layout {
                display: flex;
                flex-direction: column;
            }

            .sidebar {
                padding: 15px 10px;
            }

            .sidebar h2 {
                font-size: 18px;
            }

            .sidebar-description {
                margin-bottom: 12px;
            }

            .menu-heading {
                padding-top: 10px;
            }

            .menu {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .menu-item {
                min-height: 42px;
                gap: 7px;
                padding: 8px 6px;
                font-size: 10px;
            }

            .menu-icon {
                width: 24px;
                height: 24px;
                flex-basis: 24px;
                font-size: 14px;
            }

            .logout-item {
                margin-top: 8px;
            }

            .content {
                padding: 17px 12px;
            }

            .page-heading {
                align-items: flex-start;
                margin-bottom: 13px;
            }

            .page-heading h2 {
                font-size: 26px;
            }

            .form-panel {
                padding: 16px 12px;
            }

            .form-grid {
                grid-template-columns: 1fr;
                gap: 15px;
            }

            .form-group.full-width {
                grid-column: auto;
            }

            input,
            select,
            textarea {
                font-size: 16px;
            }

            .form-actions {
                flex-direction: column-reverse;
            }

            .btn {
                width: 100%;
            }

            .footer {
                padding: 12px 10px;
                font-size: 10px;
            }

            .footer strong {
                font-size: 11px;
            }
        }

        @media (max-width: 360px) {
            .brand h1 {
                font-size: 16px;
            }

            .brand p {
                max-width: 200px;
                font-size: 8px;
            }

            .menu {
                grid-template-columns: 1fr;
            }

            .menu-item {
                font-size: 12px;
            }
        }
    </style>
</head>

<body>
<div class="page">

    <!-- HEADER -->
    <header class="header">
        <img src="Logo.png" alt="Bayanihan Hub Logo" class="logo">

        <div class="brand">
            <h1>Bayanihan Hub</h1>
            <p>Community Volunteer and Assistance Coordination System</p>
        </div>

        <div class="user-account">
            <div class="avatar"><?php echo htmlspecialchars($userAvatar, ENT_QUOTES, 'UTF-8'); ?></div>
            <div>
                <strong><?php echo htmlspecialchars($userName, ENT_QUOTES, 'UTF-8'); ?></strong>
                <small><?php echo $isVolunteer ? 'Approved Volunteer' : 'Community Member'; ?></small>
            </div>
        </div>
    </header>

    <!-- SIDEBAR AND MAIN CONTENT -->
    <div class="layout">

        <aside class="sidebar">
            <h2>User Dashboard</h2>

            <p class="sidebar-description">
                Access community services and participate in volunteer activities
                using one account.
            </p>

            <div class="menu-heading">MAIN MENU</div>

            <nav class="menu" aria-label="User navigation">
                <a class="menu-item" href="userdashboard.php">
                    <span class="menu-icon">⌂</span>
                    <span>Dashboard</span>
                </a>

                <a class="menu-item active" href="request_assistance.php" aria-current="page">
                    <span class="menu-icon">✚</span>
                    <span>Request Assistance</span>
                </a>

                <a class="menu-item" href="my_requests.php">
                    <span class="menu-icon">▤</span>
                    <span>My Requests</span>
                </a>

                <a class="menu-item" href="activities.php">
                    <span class="menu-icon">♧</span>
                    <span>Community Activities and Assignments</span>
                </a>

                <a class="menu-item" href="volunteer_application.php"><span class="menu-icon">✚</span><span>Apply as Volunteer</span></a>

                <a class="menu-item" href="qr_attend.php">
                    <span class="menu-icon">▦</span>
                    <span>QR Code Attendance</span>
                </a>

                <a class="menu-item" href="my_participation.php">
                    <span class="menu-icon">◷</span>
                    <span>My Participation</span>
                </a>

                <a class="menu-item" href="notifications.php">
                    <span class="menu-icon">✉</span>
                    <span>Notifications</span>
                </a>

                <a class="menu-item" href="my_profile.php">
                    <span class="menu-icon">⚙</span>
                    <span>My Profile</span>
                </a>

                <a class="menu-item" href="my_activity_logs.php">
                    <span class="menu-icon">▣</span>
                    <span>My Activity Logs</span>
                </a>

                <a class="menu-item logout-item" href="user_logout.php">
                    <span class="menu-icon">↪</span>
                    <span>Logout</span>
                </a>
            </nav>
        </aside>

        <!-- REQUEST ASSISTANCE PAGE -->
        <main class="content">

            <div class="page-heading">
                <div>
                    <h2>Request Assistance</h2>
                </div>
            </div>

            <?php if ($submitted): ?>
                <div class="notice" role="status">
                    <strong>Assistance request submitted!</strong>
                    Your request (<strong><?php echo htmlspecialchars($createdCode, ENT_QUOTES, 'UTF-8'); ?></strong>) has been saved to the database with status <strong>Pending</strong> for administrator review.
                </div>
            <?php elseif ($errorMessage !== ''): ?>
                <div class="notice error" role="alert">
                    <strong>Submission Error</strong>
                    <?php echo htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <section class="form-panel">
                <h3>Assistance Request Form</h3>
                <p class="form-description">
                    Please provide accurate details so the administrator can
                    understand and review your request.
                </p>

                <form method="POST" action="request_assistance.php" id="assistanceForm">
                    <div class="form-grid">

                        <div class="form-group">
                            <label for="fullName">Full Name <span class="required">*</span></label>
                            <input
                                type="text"
                                id="fullName"
                                name="full_name"
                                value="<?php echo htmlspecialchars($formData['full_name'], ENT_QUOTES, 'UTF-8'); ?>"
                                placeholder="Enter your complete name"
                                maxlength="100"
                                autocomplete="name"
                                required
                            >
                        </div>

                        <div class="form-group">
                            <label for="contactNumber">Contact Number <span class="required">*</span></label>
                            <input
                                type="tel"
                                id="contactNumber"
                                name="contact_number"
                                value="<?php echo htmlspecialchars($formData['contact_number'], ENT_QUOTES, 'UTF-8'); ?>"
                                placeholder="e.g. 09XXXXXXXXX"
                                maxlength="20"
                                autocomplete="tel"
                                inputmode="tel"
                                required
                            >
                        </div>

                        <div class="form-group full-width">
                            <label for="address">Complete Address <span class="required">*</span></label>
                            <input
                                type="text"
                                id="address"
                                name="address"
                                value="<?php echo htmlspecialchars($formData['address'], ENT_QUOTES, 'UTF-8'); ?>"
                                placeholder="House number, street, barangay, municipality"
                                maxlength="255"
                                autocomplete="street-address"
                                required
                            >
                        </div>

                        <div class="form-group">
                            <label for="category">Assistance Category <span class="required">*</span></label>
                            <select id="category" name="category" required>
                                <option value="" disabled <?php echo $formData['category'] === '' ? 'selected' : ''; ?>>Select assistance category</option>
                                <?php foreach ($allowedCategories as $cat): ?>
                                    <option value="<?php echo htmlspecialchars($cat, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $formData['category'] === $cat ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($cat, ENT_QUOTES, 'UTF-8'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label for="urgency">Urgency Level <span class="required">*</span></label>
                            <select id="urgency" name="urgency" required>
                                <option value="" disabled <?php echo $formData['urgency'] === '' ? 'selected' : ''; ?>>Select urgency level</option>
                                <?php foreach ($allowedUrgencies as $urg): ?>
                                    <option value="<?php echo htmlspecialchars($urg, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $formData['urgency'] === $urg ? 'selected' : ''; ?>>
                                        <?php
                                        if ($urg === 'Low') echo 'Low - Can wait';
                                        elseif ($urg === 'Medium') echo 'Medium - Needs attention';
                                        else echo 'High - Urgent need';
                                        ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group full-width">
                            <label for="details">Request Details <span class="required">*</span></label>
                            <textarea
                                id="details"
                                name="details"
                                placeholder="Explain the assistance you need and your current situation..."
                                maxlength="2000"
                                required
                            ><?php echo htmlspecialchars($formData['details'], ENT_QUOTES, 'UTF-8'); ?></textarea>
                            <span class="field-hint">
                                Provide details relevant to your request. Maximum of 2,000 characters.
                            </span>
                        </div>

                        <div class="form-group full-width">
                            <label for="additionalInfo">Additional Information (Optional)</label>
                            <textarea
                                id="additionalInfo"
                                name="additional_info"
                                placeholder="Add any other information that may help with the review..."
                                maxlength="1000"
                                style="min-height: 90px;"
                            ><?php echo htmlspecialchars($formData['additional_info'], ENT_QUOTES, 'UTF-8'); ?></textarea>
                        </div>

                    </div>

                    <div class="form-actions">
                        <a href="userdashboard.php" class="btn btn-secondary">Cancel</a>
                        <button type="submit" class="btn btn-primary">Submit Request</button>
                    </div>

                </form>
            </section>

        </main>
    </div>

    <!-- FOOTER -->
    <footer class="footer">
        <strong>
            Bayanihan Hub: Community Volunteer and Assistance Coordination System
        </strong>

        <p>Together in service, united in helping the community.</p>

        <p>
            &copy; <?php echo date("Y"); ?> Bayanihan Hub. All rights reserved.
        </p>
    </footer>

</div>
</body>
</html>