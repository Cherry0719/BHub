
<?php
session_start();

if (isset($_SESSION['user_id'])) {
    if (strtolower((string) ($_SESSION['user_role'] ?? 'user')) === 'admin') {
        header('Location: admindashboard.php');
        exit;
    }
    header('Location: userdashboard.php');
    exit;
}

require_once __DIR__ . '/db_connect.php';

$formData = [
    'full_name' => '',
    'email' => '',
    'contact_number' => '',
    'address' => '',
    'skills' => '',
    'availability' => '',
    'id_type' => '',
    'id_number' => ''
];

$noticeMessage = '';
$noticeIsError = false;
$registrationSuccess = false;

function registrationUpload(array $file, string $prefix, string $uploadDir): string {

    if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Please upload both your selfie and valid ID image.');
    }

    if (($file['size'] ?? 0) > 5 * 1024 * 1024) {
        throw new RuntimeException('Each image must not exceed 5 MB.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);

    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp'
    ];

    if (!isset($allowed[$mime])) {
        throw new RuntimeException('Only JPG, PNG, and WEBP image files are allowed.');
    }

    $filename = $prefix . '_' . bin2hex(random_bytes(16)) . '.' . $allowed[$mime];

    if (!move_uploaded_file($file['tmp_name'], $uploadDir . DIRECTORY_SEPARATOR . $filename)) {
        throw new RuntimeException('Unable to save your uploaded image. Please try again.');
    }

    return 'private_uploads/identity/' . $filename;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    foreach (array_keys($formData) as $key) {
        $formData[$key] = trim((string) ($_POST[$key] ?? ''));
    }

    $formData['email'] = strtolower($formData['email']);

    $password = (string) ($_POST['password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

    $agreeTerms = isset($_POST['agree_terms']);
    $biometricConsent = isset($_POST['biometric_consent']);

    // Browser-side verification is only an initial screening.
    // Administrator review is still required.
    $faceStatus = in_array(
        $_POST['face_verification_status'] ?? '',
        ['Passed', 'Failed'],
        true
    ) ? $_POST['face_verification_status'] : 'Pending';

    $matchStatus = in_array(
        $_POST['face_match_status'] ?? '',
        ['Passed', 'Failed'],
        true
    ) ? $_POST['face_match_status'] : 'Pending';

    if (
        $formData['full_name'] === '' ||
        $formData['email'] === '' ||
        $formData['contact_number'] === '' ||
        $formData['address'] === '' ||
        $formData['id_type'] === '' ||
        $formData['id_number'] === '' ||
        $password === '' ||
        $confirmPassword === ''
    ) {

        $noticeMessage = 'Please complete all required registration fields, including your ID details.';
        $noticeIsError = true;

    } elseif (!filter_var($formData['email'], FILTER_VALIDATE_EMAIL)) {

        $noticeMessage = 'Please enter a valid email address.';
        $noticeIsError = true;

    } elseif (strlen($password) < 8) {

        $noticeMessage = 'Password must be at least 8 characters long.';
        $noticeIsError = true;

    } elseif (!hash_equals($password, $confirmPassword)) {

        $noticeMessage = 'Password and confirmation password do not match.';
        $noticeIsError = true;

    } elseif (!$agreeTerms || !$biometricConsent) {

        $noticeMessage = 'Please confirm the accuracy of your information and consent to identity verification.';
        $noticeIsError = true;

    } elseif (
        empty($_FILES['selfie_image']['name']) ||
        empty($_FILES['id_image']['name'])
    ) {

        $noticeMessage = 'Please capture or upload your selfie and upload a clear image of your valid ID.';
        $noticeIsError = true;

    } else {

        $savedPaths = [];

        try {

            $chkStmt = $pdo->prepare(
                'SELECT id FROM users WHERE email = :email LIMIT 1'
            );

            $chkStmt->execute([
                ':email' => $formData['email']
            ]);

            if ($chkStmt->fetch()) {

                $noticeMessage = 'An account with that email address already exists.';
                $noticeIsError = true;

            } else {

                $uploadDir = __DIR__ . '/private_uploads/identity';

                if (
                    !is_dir($uploadDir) &&
                    !mkdir($uploadDir, 0750, true) &&
                    !is_dir($uploadDir)
                ) {
                    throw new RuntimeException('Unable to prepare the secure image folder.');
                }

                $htaccess = $uploadDir . '/.htaccess';

                if (!file_exists($htaccess)) {
                    file_put_contents(
                        $htaccess,
                        "Options -Indexes\n" .
                        "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n" .
                        "<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n"
                    );
                }

                $selfiePath = registrationUpload(
                    $_FILES['selfie_image'],
                    'selfie',
                    $uploadDir
                );

                $savedPaths[] = __DIR__ . '/' . $selfiePath;

                $idPath = registrationUpload(
                    $_FILES['id_image'],
                    'id',
                    $uploadDir
                );

                $savedPaths[] = __DIR__ . '/' . $idPath;

                $nameParts = preg_split(
                    '/\s+/',
                    $formData['full_name'],
                    -1,
                    PREG_SPLIT_NO_EMPTY
                ) ?: [];

                $firstName = array_shift($nameParts) ?? $formData['full_name'];
                $lastName = count($nameParts) ? array_pop($nameParts) : $firstName;
                $middleName = count($nameParts) ? implode(' ', $nameParts) : null;

                $digits = preg_replace('/\D+/', '', $formData['id_number']);

                $maskedId = strlen($digits) > 4
                    ? str_repeat('*', min(12, strlen($digits) - 4)) . substr($digits, -4)
                    : '****' . $digits;

                $passwordHash = password_hash($password, PASSWORD_DEFAULT);

                $userCode = 'USR-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));

                $pdo->beginTransaction();

                $insStmt = $pdo->prepare("
                    INSERT INTO users (
                        user_code,
                        first_name,
                        middle_name,
                        last_name,
                        full_name,
                        email,
                        password_hash,
                        contact_number,
                        address,
                        role,
                        account_status,
                        id_type,
                        id_number_masked,
                        face_image_path,
                        id_image_path,
                        face_verification_status,
                        face_match_status,
                        volunteer_status,
                        skills,
                        availability
                    ) VALUES (
                        :user_code,
                        :first_name,
                        :middle_name,
                        :last_name,
                        :full_name,
                        :email,
                        :password_hash,
                        :contact_number,
                        :address,
                        'user',
                        'Pending Review',
                        :id_type,
                        :id_number_masked,
                        :face_image_path,
                        :id_image_path,
                        :face_verification_status,
                        :face_match_status,
                        'Not Applied',
                        :skills,
                        :availability
                    )
                ");

                $insStmt->execute([
                    ':user_code' => $userCode,
                    ':first_name' => $firstName,
                    ':middle_name' => $middleName,
                    ':last_name' => $lastName,
                    ':full_name' => $formData['full_name'],
                    ':email' => $formData['email'],
                    ':password_hash' => $passwordHash,
                    ':contact_number' => $formData['contact_number'],
                    ':address' => $formData['address'],
                    ':id_type' => $formData['id_type'],
                    ':id_number_masked' => $maskedId,
                    ':face_image_path' => $selfiePath,
                    ':id_image_path' => $idPath,
                    ':face_verification_status' => $faceStatus,
                    ':face_match_status' => $matchStatus,
                    ':skills' => $formData['skills'] !== '' ? $formData['skills'] : null,
                    ':availability' => $formData['availability'] !== '' ? $formData['availability'] : null
                ]);

                $newUserId = (int) $pdo->lastInsertId();

                $notifStmt = $pdo->prepare("
                    INSERT INTO notifications (
                        user_id,
                        category,
                        title,
                        message,
                        is_read
                    )
                    VALUES (
                        :uid,
                        'general',
                        'Registration Submitted',
                        :msg,
                        0
                    )
                ");

                $notifStmt->execute([
                    ':uid' => $newUserId,
                    ':msg' => 'Your account registration has been submitted and is awaiting administrator review. User Code: ' . $userCode
                ]);

                $logStmt = $pdo->prepare("
                    INSERT INTO activity_logs (
                        user_id,
                        actor_role,
                        module,
                        action,
                        description
                    )
                    VALUES (
                        :uid,
                        'user',
                        'Registration',
                        'Register Account',
                        :desc
                    )
                ");

                $logStmt->execute([
                    ':uid' => $newUserId,
                    ':desc' => 'Submitted a new community account registration (' . $userCode . ').'
                ]);

                $pdo->commit();

                $registrationSuccess = true;

                $noticeMessage = 'Registration submitted successfully! Your User Code is ' .
                    $userCode .
                    '. Please wait for the administrator to review your selfie and valid ID before logging in.';

                $noticeIsError = false;

                $formData = array_fill_keys(array_keys($formData), '');
            }

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            foreach ($savedPaths as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }

            error_log('Register verification error: ' . $e->getMessage());

            $noticeMessage = $e instanceof RuntimeException
                ? $e->getMessage()
                : 'Unable to complete registration right now. Please check the uploaded images and try again.';

            $noticeIsError = true;
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Register | Bayanihan Hub</title>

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
    background: rgba(242,252,251,.78);
}

.header {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 8px 25px;
    color: #fff;
    background: linear-gradient(110deg,#07539b,#084783);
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

.header-link {
    margin-left: auto;
    padding: 8px 14px;
    border-radius: 8px;
    background: rgba(255,255,255,.15);
    color: #fff;
    text-decoration: none;
    font-size: 12px;
    font-weight: bold;
}

.header-link:hover {
    background: rgba(255,255,255,.24);
}

.main {
    flex: 1;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 26px 16px;
}

.auth-card {
    width: 100%;
    max-width: 680px;
    padding: 24px;
    background: rgba(255,255,255,.97);
    border: 1px solid var(--border);
    border-radius: 12px;
    box-shadow: 0 8px 24px rgba(10,65,100,.08);
}

.auth-card h2 {
    color: #084783;
    font-size: 26px;
    margin-bottom: 6px;
}

.auth-card .subtitle {
    color: var(--muted);
    font-size: 12px;
    line-height: 1.6;
    margin-bottom: 18px;
}

.notice {
    margin-bottom: 16px;
    padding: 12px 15px;
    border-radius: 8px;
    background: #e2f7eb;
    color: #087443;
    font-size: 12px;
    line-height: 1.6;
}

.notice.error {
    background: #fff0f1;
    color: #a12626;
}

.form-grid {
    display: grid;
    grid-template-columns: repeat(2,minmax(0,1fr));
    gap: 13px;
}

.field {
    min-width: 0;
}

.field.full {
    grid-column: 1/-1;
}

.field label {
    display: block;
    margin-bottom: 6px;
    color: #084783;
    font-size: 12px;
    font-weight: bold;
}

.field input,
.field select,
.field textarea {
    width: 100%;
    padding: 10px 12px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: #fff;
    color: var(--text);
    font-size: 12px;
    font-family: Arial, Helvetica, sans-serif;
}

.field textarea {
    min-height: 76px;
    resize: vertical;
}

.check-row {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    margin: 14px 0 18px;
    font-size: 12px;
    color: #244d78;
    line-height: 1.5;
}

.check-row input {
    margin-top: 2px;
    flex-shrink: 0;
}

.btn {
    width: 100%;
    padding: 11px 16px;
    border: 0;
    border-radius: 8px;
    background: #07965e;
    color: #fff;
    font-size: 13px;
    font-weight: bold;
    cursor: pointer;
}

.btn:hover {
    background: #067f50;
}

.auth-footer-links {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    margin-top: 16px;
    padding-top: 14px;
    border-top: 1px solid #e5eff5;
    font-size: 12px;
    color: var(--muted);
}

.auth-footer-links a {
    color: #07539b;
    font-weight: bold;
    text-decoration: none;
}

.auth-footer-links a:hover {
    text-decoration: underline;
}

.footer {
    margin-top: auto;
    padding: 14px 25px;
    text-align: center;
    color: #fff;
    background: #07539b;
    border-top: 2px solid #168b50;
    font-size: 11px;
    line-height: 1.8;
}

.footer p {
    margin-top: 3px;
    color: #d7eaff;
}

.camera-container {
    padding: 12px;
    border: 1px solid #d9eaf4;
    border-radius: 8px;
    background: #f7fbff;
}

.camera-preview {
    display: none;
    width: 100%;
    max-width: 450px;
    max-height: 350px;
    margin: 0 auto 10px;
    border-radius: 8px;
    background: #111;
    object-fit: cover;
}

.captured-preview {
    display: none;
    width: 100%;
    max-width: 450px;
    max-height: 350px;
    margin: 0 auto 10px;
    border-radius: 8px;
    object-fit: contain;
}

.camera-buttons {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin: 10px 0 14px;
}

.camera-btn {
    padding: 9px 13px;
    border: 0;
    border-radius: 6px;
    color: white;
    font-size: 12px;
    font-weight: bold;
    cursor: pointer;
}

.start-btn {
    background: #07539b;
}

.switch-btn {
    background: #607b9d;
}

.capture-btn {
    background: #168b50;
}

.retake-btn {
    background: #d97706;
}

.camera-message {
    margin: 10px 0;
    font-size: 12px;
    color: #607b9d;
    line-height: 1.5;
}

@media(max-width:680px) {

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
        max-width: 220px;
        font-size: 9px;
    }

    .header-link {
        font-size: 11px;
        padding: 7px 10px;
    }

    .auth-card {
        padding: 18px;
    }

    .auth-card h2 {
        font-size: 22px;
    }

    .form-grid {
        grid-template-columns: 1fr;
    }

    .field.full {
        grid-column: auto;
    }
}

</style>

</head>

<body>

<div class="page">

<header class="header">

    <img src="Logo.png" alt="Bayanihan Hub Logo" class="logo">

    <div class="brand">
        <h1>Bayanihan Hub</h1>
        <p>Community Volunteer and Assistance Coordination System</p>
    </div>

    <a href="login.php" class="header-link">Sign In</a>

</header>

<main class="main">

<section class="auth-card">

    <h2>Create Community Account</h2>

    <p class="subtitle">
        Register to request community assistance, track your requests,
        and apply as a volunteer in Bayanihan Hub.
    </p>

    <?php if ($noticeMessage !== ''): ?>

        <div class="notice <?php echo $noticeIsError ? 'error' : ''; ?>" role="status">

            <?php echo htmlspecialchars($noticeMessage, ENT_QUOTES, 'UTF-8'); ?>

            <?php if ($registrationSuccess): ?>
                <br>
                <a href="login.php" style="color:#07539b;font-weight:bold;">
                    Proceed to Login
                </a>
            <?php endif; ?>

        </div>

    <?php endif; ?>

    <form method="POST" action="register.php" enctype="multipart/form-data">

        <div class="form-grid">

            <div class="field full">

                <label for="full_name">Full Name *</label>

                <input
                    type="text"
                    id="full_name"
                    name="full_name"
                    value="<?php echo htmlspecialchars($formData['full_name'], ENT_QUOTES, 'UTF-8'); ?>"
                    maxlength="120"
                    required
                >

            </div>

            <div class="field">

                <label for="email">Email Address *</label>

                <input
                    type="email"
                    id="email"
                    name="email"
                    value="<?php echo htmlspecialchars($formData['email'], ENT_QUOTES, 'UTF-8'); ?>"
                    maxlength="150"
                    required
                >

            </div>

            <div class="field">

                <label for="contact_number">Contact Number *</label>

                <input
                    type="text"
                    id="contact_number"
                    name="contact_number"
                    value="<?php echo htmlspecialchars($formData['contact_number'], ENT_QUOTES, 'UTF-8'); ?>"
                    maxlength="30"
                    required
                >

            </div>

            <div class="field full">

                <label for="address">Complete Address *</label>

                <input
                    type="text"
                    id="address"
                    name="address"
                    value="<?php echo htmlspecialchars($formData['address'], ENT_QUOTES, 'UTF-8'); ?>"
                    maxlength="255"
                    required
                >

            </div>

            <div class="field">

                <label for="password">Password (min. 8 characters) *</label>

                <input
                    type="password"
                    id="password"
                    name="password"
                    minlength="8"
                    required
                >

            </div>

            <div class="field">

                <label for="confirm_password">Confirm Password *</label>

                <input
                    type="password"
                    id="confirm_password"
                    name="confirm_password"
                    minlength="8"
                    required
                >

            </div>

            <div class="field full">

                <label for="availability">Volunteer Availability (Optional)</label>

                <select id="availability" name="availability">

                    <?php

                    $availOptions = [
                        '',
                        'Weekdays',
                        'Weekends',
                        'Both weekdays and weekends',
                        'Flexible / By schedule'
                    ];

                    foreach ($availOptions as $opt):

                        $labelOpt = $opt === '' ? 'Not specified yet' : $opt;

                    ?>

                        <option
                            value="<?php echo htmlspecialchars($opt, ENT_QUOTES, 'UTF-8'); ?>"
                            <?php echo $formData['availability'] === $opt ? 'selected' : ''; ?>
                        >
                            <?php echo htmlspecialchars($labelOpt, ENT_QUOTES, 'UTF-8'); ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>

            <div class="field full">

                <label for="skills">Skills or Notes (Optional)</label>

                <textarea
                    id="skills"
                    name="skills"
                    maxlength="1500"
                    placeholder="Optional skills or relevant background..."
                ><?php echo htmlspecialchars($formData['skills'], ENT_QUOTES, 'UTF-8'); ?></textarea>

            </div>

            <div class="field">

                <label for="id_type">Valid ID Type *</label>

                <select id="id_type" name="id_type" required>

                    <option value="">Select ID Type</option>

                    <?php foreach ([
                        'Philippine National ID',
                        'Driver’s License',
                        'Passport',
                        'Voter’s ID',
                        'PhilHealth ID',
                        'Postal ID',
                        'UMID',
                        'Other Government ID'
                    ] as $idOpt): ?>

                        <option
                            value="<?php echo htmlspecialchars($idOpt, ENT_QUOTES, 'UTF-8'); ?>"
                            <?php echo $formData['id_type'] === $idOpt ? 'selected' : ''; ?>
                        >
                            <?php echo htmlspecialchars($idOpt, ENT_QUOTES, 'UTF-8'); ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>

            <div class="field">

                <label for="id_number">ID Number *</label>

                <input
                    type="text"
                    id="id_number"
                    name="id_number"
                    maxlength="60"
                    value="<?php echo htmlspecialchars($formData['id_number'], ENT_QUOTES, 'UTF-8'); ?>"
                    required
                >

            </div>

            <!-- CAMERA AND SELFIE UPLOAD -->

            <div class="field full">

                <label>Selfie / Face Photo *</label>

                <div class="camera-container">

                    <video
                        id="cameraPreview"
                        class="camera-preview"
                        autoplay
                        muted
                        playsinline
                    ></video>

                    <canvas id="captureCanvas" style="display:none;"></canvas>

                    <img
                        id="capturedPreview"
                        class="captured-preview"
                        alt="Captured Selfie Preview"
                    >

                    <p id="cameraMessage" class="camera-message">
                        Click Start Camera to take your selfie.
                    </p>

                    <div class="camera-buttons">

                        <button
                            type="button"
                            id="startCamera"
                            class="camera-btn start-btn"
                        >
                            Start Camera
                        </button>

                        <button
                            type="button"
                            id="switchCamera"
                            class="camera-btn switch-btn"
                            style="display:none;"
                        >
                            Switch Camera
                        </button>

                        <button
                            type="button"
                            id="capturePhoto"
                            class="camera-btn capture-btn"
                            style="display:none;"
                        >
                            Capture Photo
                        </button>

                        <button
                            type="button"
                            id="retakePhoto"
                            class="camera-btn retake-btn"
                            style="display:none;"
                        >
                            Retake Photo
                        </button>

                    </div>

                    <label for="selfie_image">
                        Or upload a selfie manually:
                    </label>

                    <input
                        type="file"
                        id="selfie_image"
                        name="selfie_image"
                        accept="image/jpeg,image/png,image/webp"
                        required
                    >

                    <small
                        id="faceStatusText"
                        style="display:block;margin-top:6px;color:#607b9d;line-height:1.5;"
                    >
                        A clear, front-facing photo is required.
                    </small>

                </div>

            </div>

            <!-- ID IMAGE UPLOAD -->

            <div class="field full">

                <label for="id_image">
                    Upload Valid ID * (JPG, PNG, WEBP; max 5 MB)
                </label>

                <input
                    type="file"
                    id="id_image"
                    name="id_image"
                    accept="image/jpeg,image/png,image/webp"
                    required
                >

                <small
                    id="idStatusText"
                    style="display:block;margin-top:6px;color:#607b9d;line-height:1.5;"
                >
                    Upload a clear photo showing the ID text and face.
                </small>

            </div>

            <!-- AUTOMATED VERIFICATION -->

            <div
                class="field full"
                style="padding:12px;border:1px solid #d9eaf4;border-radius:8px;background:#f7fbff;"
            >

                <strong
                    style="display:block;color:#084783;font-size:12px;margin-bottom:6px;"
                >
                    Automated Verification Results
                </strong>

                <p
                    id="verificationMessage"
                    style="font-size:11px;line-height:1.6;color:#607b9d;"
                >
                    After selecting both images, the browser will check for a face
                    and compare the selfie with the ID photo. This is an initial
                    screening only; the administrator will still review the images.
                </p>

                <div
                    id="ocrResult"
                    style="margin-top:8px;font-size:10px;color:#607b9d;white-space:pre-wrap;max-height:75px;overflow:auto;"
                ></div>

                <input
                    type="hidden"
                    name="face_verification_status"
                    id="face_verification_status"
                    value="Pending"
                >

                <input
                    type="hidden"
                    name="face_match_status"
                    id="face_match_status"
                    value="Pending"
                >

            </div>

        </div>

        <label class="check-row">

            <input type="checkbox" name="agree_terms" required>

            <span>
                I confirm that the details I provided are accurate and agree
                to use Bayanihan Hub responsibly.
            </span>

        </label>

        <label class="check-row">

            <input type="checkbox" name="biometric_consent" required>

            <span>
                I consent to the collection and review of my selfie and valid ID
                for account identity verification. I understand that automated
                face matching may be inaccurate and that an administrator will
                review the images.
            </span>

        </label>

        <button type="submit" class="btn">
            Register Account
        </button>

        <div class="auth-footer-links">

            <span>
                Already have an account?
                <a href="login.php">Log in here</a>
            </span>

            <a href="index.php">Back to Home</a>

        </div>

    </form>

</section>

</main>

<footer class="footer">

    <strong>
        Bayanihan Hub: Community Volunteer and Assistance Coordination System
    </strong>

    <p>
        Together in service, united in helping the community.
    </p>

    <p>
        &copy; <?php echo date("Y"); ?> Bayanihan Hub. All rights reserved.
    </p>

</footer>

</div>

<!-- FACE API AND OCR LIBRARIES -->

<script src="https://cdn.jsdelivr.net/npm/face-api.js@0.22.2/dist/face-api.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js"></script>

<script>

// ==========================================
// ELEMENT REFERENCES
// ==========================================

const selfieInput = document.getElementById('selfie_image');
const idInput = document.getElementById('id_image');

const faceStatus = document.getElementById('face_verification_status');
const matchStatus = document.getElementById('face_match_status');

const verificationMessage = document.getElementById('verificationMessage');
const faceStatusText = document.getElementById('faceStatusText');
const idStatusText = document.getElementById('idStatusText');
const ocrResult = document.getElementById('ocrResult');

const video = document.getElementById('cameraPreview');
const canvas = document.getElementById('captureCanvas');
const capturedPreview = document.getElementById('capturedPreview');

const startButton = document.getElementById('startCamera');
const switchButton = document.getElementById('switchCamera');
const captureButton = document.getElementById('capturePhoto');
const retakeButton = document.getElementById('retakePhoto');

const cameraMessage = document.getElementById('cameraMessage');

const MODEL_URL =
    'https://cdn.jsdelivr.net/gh/justadudewhohacks/face-api.js@master/weights';

let modelsReady = false;
let processing = false;

let cameraStream = null;
let currentFacingMode = 'user';
let capturedPreviewURL = null;


// ==========================================
// CAMERA FUNCTIONS
// ==========================================

async function startWebcam() {

    stopWebcam();

    if (!navigator.mediaDevices ||
        !navigator.mediaDevices.getUserMedia) {

        cameraMessage.textContent =
            'Camera access is not supported. Open this page using localhost or HTTPS, or upload a selfie manually.';

        return;
    }

    try {

        cameraMessage.textContent =
            'Requesting camera permission...';

        const constraints = {
            audio: false,
            video: {
                facingMode: {
                    ideal: currentFacingMode
                },
                width: {
                    ideal: 1280
                },
                height: {
                    ideal: 720
                }
            }
        };

        cameraStream =
            await navigator.mediaDevices.getUserMedia(constraints);

        video.srcObject = cameraStream;

        await video.play();

        video.style.display = 'block';
        capturedPreview.style.display = 'none';

        startButton.style.display = 'none';
        captureButton.style.display = 'inline-block';
        switchButton.style.display = 'inline-block';
        retakeButton.style.display = 'none';

        cameraMessage.textContent =
            'Camera is active. Position your face and click Capture Photo.';

    } catch (error) {

        console.error('Camera error:', error);

        let message = 'Unable to open the camera.';

        if (
            error.name === 'NotAllowedError' ||
            error.name === 'PermissionDeniedError'
        ) {

            message =
                'Camera permission was denied. Please allow camera access in your browser settings.';

        } else if (
            error.name === 'NotFoundError' ||
            error.name === 'DevicesNotFoundError'
        ) {

            message =
                'No camera was detected on this device.';

        } else if (
            error.name === 'NotReadableError' ||
            error.name === 'TrackStartError'
        ) {

            message =
                'The camera may already be in use by another application.';

        } else {

            message =
                'Camera error: ' + error.message;

        }

        cameraMessage.textContent =
            message + ' You can also upload a selfie manually.';

        video.style.display = 'none';

        startButton.style.display = 'inline-block';
        captureButton.style.display = 'none';
        switchButton.style.display = 'none';

    }
}


function stopWebcam() {

    if (cameraStream) {

        cameraStream.getTracks().forEach(track => {
            track.stop();
        });

        cameraStream = null;
    }

    video.srcObject = null;
}


// START CAMERA

startButton.addEventListener('click', startWebcam);


// SWITCH CAMERA

switchButton.addEventListener('click', async () => {

    currentFacingMode =
        currentFacingMode === 'user'
            ? 'environment'
            : 'user';

    await startWebcam();

});


// CAPTURE PHOTO

captureButton.addEventListener('click', () => {

    if (!cameraStream || !video.videoWidth) {

        cameraMessage.textContent =
            'Camera is not ready. Please wait and try again.';

        return;
    }

    canvas.width = video.videoWidth;
    canvas.height = video.videoHeight;

    const context = canvas.getContext('2d');

    context.drawImage(
        video,
        0,
        0,
        canvas.width,
        canvas.height
    );

    canvas.toBlob(blob => {

        if (!blob) {

            cameraMessage.textContent =
                'Unable to capture the photo. Please try again.';

            return;
        }

        const selfieFile = new File(
            [blob],
            'selfie_' + Date.now() + '.jpg',
            {
                type: 'image/jpeg',
                lastModified: Date.now()
            }
        );

        const transfer = new DataTransfer();

        transfer.items.add(selfieFile);

        selfieInput.files = transfer.files;

        if (capturedPreviewURL) {
            URL.revokeObjectURL(capturedPreviewURL);
        }

        capturedPreviewURL =
            URL.createObjectURL(selfieFile);

        capturedPreview.src = capturedPreviewURL;

        capturedPreview.style.display = 'block';
        video.style.display = 'none';

        captureButton.style.display = 'none';
        switchButton.style.display = 'none';
        retakeButton.style.display = 'inline-block';

        cameraMessage.textContent =
            'Selfie captured successfully!';

        faceStatusText.textContent =
            'Captured selfie is ready for registration.';

        stopWebcam();

        runVerification();

    }, 'image/jpeg', 0.90);

});


// RETAKE PHOTO

retakeButton.addEventListener('click', async () => {

    selfieInput.value = '';

    if (capturedPreviewURL) {
        URL.revokeObjectURL(capturedPreviewURL);
        capturedPreviewURL = null;
    }

    capturedPreview.src = '';
    capturedPreview.style.display = 'none';

    faceStatus.value = 'Pending';
    matchStatus.value = 'Pending';

    faceStatusText.textContent =
        'Take another clear, front-facing selfie.';

    verificationMessage.textContent =
        'Waiting for your new selfie.';

    await startWebcam();

});


// MANUAL SELFIE UPLOAD

selfieInput.addEventListener('change', () => {

    if (selfieInput.files.length > 0) {

        if (capturedPreviewURL) {
            URL.revokeObjectURL(capturedPreviewURL);
            capturedPreviewURL = null;
        }

        capturedPreview.style.display = 'none';

        cameraMessage.textContent =
            'Manual selfie upload selected.';

        faceStatusText.textContent =
            'Uploaded selfie selected.';

        runVerification();

    }

});


// ==========================================
// FACE RECOGNITION FUNCTIONS
// ==========================================

async function loadFaceModels() {

    if (modelsReady) {
        return true;
    }

    if (!window.faceapi) {
        return false;
    }

    try {

        await Promise.all([

            faceapi.nets.tinyFaceDetector.loadFromUri(MODEL_URL),

            faceapi.nets.faceLandmark68Net.loadFromUri(MODEL_URL),

            faceapi.nets.faceRecognitionNet.loadFromUri(MODEL_URL)

        ]);

        modelsReady = true;

        return true;

    } catch (error) {

        console.error('Face model loading error:', error);

        return false;
    }
}


function loadImage(file) {

    return new Promise((resolve, reject) => {

        const url = URL.createObjectURL(file);

        const img = new Image();

        img.onload = () => {
            URL.revokeObjectURL(url);
            resolve(img);
        };

        img.onerror = () => {
            URL.revokeObjectURL(url);
            reject(new Error('Unable to read image.'));
        };

        img.src = url;

    });

}


async function getFaceDescriptor(file) {

    const img = await loadImage(file);

    const result = await faceapi
        .detectSingleFace(
            img,
            new faceapi.TinyFaceDetectorOptions({
                inputSize: 416,
                scoreThreshold: 0.35
            })
        )
        .withFaceLandmarks()
        .withFaceDescriptor();

    return result || null;
}


async function runVerification() {

    if (processing) {
        return;
    }

    const selfie = selfieInput.files[0];
    const idFile = idInput.files[0];

    if (!selfie || !idFile) {
        return;
    }

    processing = true;

    faceStatus.value = 'Pending';
    matchStatus.value = 'Pending';

    verificationMessage.textContent =
        'Loading face recognition models and checking the selected images...';

    try {

        const ready = await loadFaceModels();

        if (!ready) {

            verificationMessage.textContent =
                'Face recognition models could not load. Your images will still be submitted for manual administrator review.';

            return;
        }

        const selfieFace = await getFaceDescriptor(selfie);

        const idFace = await getFaceDescriptor(idFile);

        faceStatus.value = selfieFace ? 'Passed' : 'Failed';

        if (selfieFace && idFace) {

            const distance = faceapi.euclideanDistance(
                selfieFace.descriptor,
                idFace.descriptor
            );

            matchStatus.value =
                distance < 0.60 ? 'Passed' : 'Failed';

            verificationMessage.textContent =
                'Selfie face detected. Face-to-ID similarity screening: ' +
                matchStatus.value +
                ' (distance ' +
                distance.toFixed(3) +
                '). This is only an initial screening. Administrator review is still required.';

        } else {

            matchStatus.value = 'Failed';

            verificationMessage.textContent =
                'Face detection result: selfie ' +
                (selfieFace ? 'detected' : 'not detected') +
                ', ID ' +
                (idFace ? 'detected' : 'not detected') +
                '. Please use clear, front-facing images. Administrator review is still required.';

        }

        faceStatusText.textContent =
            'Selfie face detection: ' + faceStatus.value;

    } catch (error) {

        console.error('Face verification error:', error);

        verificationMessage.textContent =
            'The automatic face check could not be completed. The administrator can review your uploaded images manually.';

        faceStatus.value = 'Pending';
        matchStatus.value = 'Pending';

    } finally {

        processing = false;

    }

}


// ==========================================
// ID OCR FUNCTIONS
// ==========================================

async function runOcr() {

    const file = idInput.files[0];

    if (!file || !window.Tesseract) {
        return;
    }

    idStatusText.textContent =
        'Reading ID text... please wait.';

    try {

        const result = await Tesseract.recognize(
            file,
            'eng'
        );

        const text = (result.data.text || '').trim();

        ocrResult.textContent = text
            ? 'Text detected from ID (check manually):\n' + text.slice(0, 700)
            : 'No readable text detected. Please upload a clearer image.';

        idStatusText.textContent =
            'ID text scan complete. Please check the ID number you entered.';

    } catch (error) {

        console.error('OCR error:', error);

        idStatusText.textContent =
            'OCR could not read the ID. The image can still be reviewed manually.';

    }

}


// ID IMAGE CHANGE

idInput.addEventListener('change', async () => {

    await runOcr();

    await runVerification();

});


// ==========================================
// FORM SUBMISSION VALIDATION
// ==========================================

document.querySelector('form').addEventListener('submit', function(event) {

    if (!selfieInput.files || selfieInput.files.length === 0) {

        event.preventDefault();

        alert('Please capture or upload your selfie before registering.');

        return;
    }

    if (!idInput.files || idInput.files.length === 0) {

        event.preventDefault();

        alert('Please upload your valid ID before registering.');

        return;
    }

    stopWebcam();

});


// CLEANUP

window.addEventListener('beforeunload', stopWebcam);

</script>

</body>
</html>