<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/db_connect.php';

$userId = (int) $_SESSION['user_id'];
$sessionName = $_SESSION['user_name'] ?? 'Registered User';
$userAvatar = strtoupper(substr(trim($sessionName), 0, 1) ?: 'U');

$profile = [
    'full_name'        => $sessionName,
    'contact_number'   => '',
    'address'          => '',
    'volunteer_status' => 'Not Applied',
];

$existingPendingApp = null;
$noticeMessage = '';
$noticeIsError = false;

try {
    $uStmt = $pdo->prepare("
        SELECT full_name, contact_number, address, volunteer_status
        FROM users
        WHERE id = :id
        LIMIT 1
    ");
    $uStmt->execute([':id' => $userId]);
    if ($uRow = $uStmt->fetch()) {
        $profile['full_name'] = $uRow['full_name'] ?: $sessionName;
        $profile['contact_number'] = $uRow['contact_number'] ?? '';
        $profile['address'] = $uRow['address'] ?? '';
        $profile['volunteer_status'] = $uRow['volunteer_status'] ?: 'Not Applied';
        $userAvatar = strtoupper(substr(trim($profile['full_name']), 0, 1) ?: 'U');
    }

    $appStmt = $pdo->prepare("
        SELECT application_code, status, submitted_at
        FROM volunteer_applications
        WHERE user_id = :uid AND status IN ('Pending', 'Pending Review')
        ORDER BY id DESC
        LIMIT 1
    ");
    $appStmt->execute([':uid' => $userId]);
    $existingPendingApp = $appStmt->fetch() ?: null;
} catch (PDOException $e) {
    error_log('Volunteer application load error: ' . $e->getMessage());
}

$formInput = [
    'fullName'     => $profile['full_name'],
    'contact'      => $profile['contact_number'],
    'address'      => $profile['address'],
    'skills'       => '',
    'availability' => '',
    'duration'     => '',
    'reason'       => '',
    'otherDetails' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formInput['fullName'] = trim((string) ($_POST['fullName'] ?? ''));
    $formInput['contact'] = trim((string) ($_POST['contact'] ?? ''));
    $formInput['address'] = trim((string) ($_POST['address'] ?? ''));
    $formInput['skills'] = trim((string) ($_POST['skills'] ?? ''));
    $formInput['availability'] = trim((string) ($_POST['availability'] ?? ''));
    $formInput['duration'] = (int) ($_POST['duration'] ?? 0);
    $formInput['reason'] = trim((string) ($_POST['reason'] ?? ''));
    $formInput['otherDetails'] = trim((string) ($_POST['otherDetails'] ?? ''));
    $faceData = (string) ($_POST['facePhotoData'] ?? '');

    $allowedAvailabilities = [
        'Weekdays',
        'Weekends',
        'Both weekdays and weekends',
        'Flexible / By schedule',
    ];

    if ($existingPendingApp) {
        $noticeMessage = 'You already have a pending volunteer application (' . (string) $existingPendingApp['application_code'] . ') awaiting review.';
        $noticeIsError = true;
    } elseif (
        $formInput['fullName'] === '' ||
        $formInput['contact'] === '' ||
        $formInput['address'] === '' ||
        $formInput['skills'] === '' ||
        $formInput['reason'] === ''
    ) {
        $noticeMessage = 'Please complete all required application fields.';
        $noticeIsError = true;
    } elseif (
        mb_strlen($formInput['fullName']) > 120 ||
        mb_strlen($formInput['contact']) > 20 ||
        mb_strlen($formInput['address']) > 250 ||
        mb_strlen($formInput['skills']) > 1500 ||
        mb_strlen($formInput['reason']) > 2000 ||
        mb_strlen($formInput['otherDetails']) > 1500
    ) {
        $noticeMessage = 'One or more fields exceeded the maximum allowed character length.';
        $noticeIsError = true;
    } elseif (!in_array($formInput['availability'], $allowedAvailabilities, true)) {
        $noticeMessage = 'Please select a valid availability option.';
        $noticeIsError = true;
    } elseif ($formInput['duration'] < 1 || $formInput['duration'] > 12) {
        $noticeMessage = 'Choose a membership duration from 1 to 12 months.';
        $noticeIsError = true;
    } elseif (preg_match('/^data:image\/(png|jpeg|jpg|webp);base64,/i', $faceData, $matches) !== 1) {
        $noticeMessage = 'Please complete face verification by capturing or uploading a face photo.';
        $noticeIsError = true;
    } else {
        $ext = strtolower($matches[1]) === 'jpeg' ? 'jpg' : strtolower($matches[1]);
        $commaPos = strpos($faceData, ',');
        $base64Part = $commaPos !== false ? substr($faceData, $commaPos + 1) : '';
        $decoded = base64_decode($base64Part, true);

        if ($decoded === false || strlen($decoded) === 0 || strlen($decoded) > 3 * 1024 * 1024) {
            $noticeMessage = 'Face photo must be a valid image and 3 MB or smaller.';
            $noticeIsError = true;
        } else {
            try {
                $uploadDir = __DIR__ . '/uploads/volunteer_faces';
                if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
                    throw new RuntimeException('Unable to create upload directory.');
                }

                $appCode = 'VOL-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));
                $fileName = 'vol_' . $userId . '_' . time() . '_' . bin2hex(random_bytes(2)) . '.' . $ext;
                $relPath = 'uploads/volunteer_faces/' . $fileName;

                if (file_put_contents($uploadDir . '/' . $fileName, $decoded) === false) {
                    throw new RuntimeException('Failed saving volunteer face photo.');
                }

                $pdo->beginTransaction();

                $insApp = $pdo->prepare("
                    INSERT INTO volunteer_applications (
                        application_code, user_id, full_name, contact_number, address,
                        skills, availability, duration_months, experience, reason,
                        other_details, face_photo_path, status
                    ) VALUES (
                        :code, :uid, :full_name, :contact, :address,
                        :skills, :availability, :duration, NULL, :reason,
                        :other_details, :face_path, 'Pending'
                    )
                ");
                $insApp->execute([
                    ':code'          => $appCode,
                    ':uid'           => $userId,
                    ':full_name'     => $formInput['fullName'],
                    ':contact'       => $formInput['contact'],
                    ':address'       => $formInput['address'],
                    ':skills'        => $formInput['skills'],
                    ':availability'  => $formInput['availability'],
                    ':duration'      => (int) $formInput['duration'],
                    ':reason'        => $formInput['reason'],
                    ':other_details' => $formInput['otherDetails'] !== '' ? $formInput['otherDetails'] : null,
                    ':face_path'     => $relPath,
                ]);

                $updUser = $pdo->prepare("
                    UPDATE users
                    SET volunteer_status = 'Pending',
                        skills = :skills,
                        availability = :availability
                    WHERE id = :uid
                ");
                $updUser->execute([
                    ':skills'       => $formInput['skills'],
                    ':availability' => $formInput['availability'],
                    ':uid'          => $userId,
                ]);

                $notif = $pdo->prepare("
                    INSERT INTO notifications (user_id, category, title, message, is_read)
                    VALUES (:uid, 'volunteer', 'Volunteer Application Submitted', :msg, 0)
                ");
                $notif->execute([
                    ':uid' => $userId,
                    ':msg' => 'Your volunteer application (' . $appCode . ') has been submitted and is Pending administrator review.',
                ]);

                $log = $pdo->prepare("
                    INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                    VALUES (:uid, 'user', 'Volunteer Application', 'Submit Application', :desc)
                ");
                $log->execute([
                    ':uid'  => $userId,
                    ':desc' => 'Submitted volunteer application ' . $appCode . '.',
                ]);

                $pdo->commit();

                $profile['volunteer_status'] = 'Pending';
                $existingPendingApp = [
                    'application_code' => $appCode,
                    'status'           => 'Pending',
                    'submitted_at'     => date('Y-m-d H:i:s'),
                ];
                $noticeMessage = 'Your volunteer application (' . $appCode . ') has been submitted successfully and is now Pending for administrator review.';
                $noticeIsError = false;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Volunteer application submit error: ' . $e->getMessage());
                $noticeMessage = 'Unable to submit your application right now. Please try again.';
                $noticeIsError = true;
            }
        }
    }
}

$isApprovedVolunteer = strtolower(trim((string) ($profile['volunteer_status'] ?? ''))) === 'approved';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Apply as Volunteer | Bayanihan Hub</title>
<style>
:root{--blue:#07539b;--navy:#073b70;--green:#168b50;--text:#123b68;--muted:#607b9d;--border:#d9eaf4}
*{margin:0;padding:0;box-sizing:border-box}
body{min-height:100vh;font-family:Arial,Helvetica,sans-serif;color:var(--text);background:#effafa url("Background.png") center/cover fixed}
.page{min-height:100vh;display:flex;flex-direction:column;background:rgba(242,252,251,.78)}
.header{display:flex;align-items:center;gap:12px;padding:8px 25px;color:#fff;background:linear-gradient(110deg,#07539b,#084783);border-bottom:2px solid var(--green)}
.logo{width:58px;height:58px;object-fit:contain;flex-shrink:0}.brand h1{font-size:24px;line-height:1.3}.brand p{color:#e0efff;font-size:12px;line-height:1.5}
.user-account{display:flex;align-items:center;gap:9px;margin-left:auto;color:#fff}.avatar{width:38px;height:38px;display:grid;place-items:center;border-radius:50%;background:#d9edff;color:var(--blue);font-weight:bold;font-size:18px}.user-account strong{display:block;font-size:12px}.user-account small{display:block;margin-top:3px;color:#d8e9fa;font-size:10px}
.layout{display:grid;grid-template-columns:235px minmax(0,1fr);flex:1;width:100%;max-width:1600px;margin:0 auto}
.sidebar{padding:24px 12px;color:#fff;background:linear-gradient(160deg,#084783,#073b70)}.sidebar h2{margin:0 10px 8px;font-size:21px}.sidebar-description{margin:0 10px 20px;color:#c8e3fa;font-size:12px;line-height:1.6}.menu-heading{padding:13px 10px 10px;margin-bottom:8px;border-top:1px solid rgba(255,255,255,.2);color:#a8d6ef;font-size:11px;font-weight:bold}.menu{display:grid;gap:4px}.menu-item{display:flex;align-items:center;gap:10px;min-height:42px;padding:9px 10px;border-radius:9px;color:#fff;text-decoration:none;font-size:12px;line-height:1.5;overflow-wrap:anywhere}.menu-item:hover{background:rgba(255,255,255,.12)}.menu-item.active{background:#079c68;font-weight:bold}.menu-icon{width:28px;height:28px;flex:0 0 28px;display:grid;place-items:center;border-radius:7px;background:rgba(255,255,255,.13);font-size:17px}.logout-item{margin-top:25px;padding-top:15px;border-top:1px solid rgba(255,255,255,.2)}
.content{min-width:0;padding:24px 28px}.page-heading{margin-bottom:18px}.page-heading h2{margin-top:6px;color:#084783;font-size:30px}.page-heading p{margin-top:7px;color:var(--muted);font-size:13px;line-height:1.6}
.form-card{max-width:1050px;padding:24px;background:rgba(255,255,255,.97);border:1px solid var(--border);border-radius:12px;box-shadow:0 4px 18px rgba(10,65,100,.05)}.section-title{margin:3px 0 15px;color:#084783;font-size:17px}.form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px 18px}.field{min-width:0}.field.full{grid-column:1/-1}.field label{display:block;margin-bottom:7px;color:#084783;font-size:12px;font-weight:bold}.field label .req{color:#dc3545}.field input,.field select,.field textarea{width:100%;padding:12px 13px;border:1px solid var(--border);border-radius:8px;background:#fff;color:var(--text);font:13px Arial;outline:none}.field input:focus,.field select:focus,.field textarea:focus{border-color:#168bdb;box-shadow:0 0 0 3px rgba(22,139,219,.1)}.field textarea{min-height:105px;resize:vertical}.hint{display:block;margin-top:6px;color:var(--muted);font-size:11px;line-height:1.5}.divider{border:0;border-top:1px solid #e5eff5;margin:22px 0}.camera-box{padding:15px;border:1px dashed #9bbbd1;border-radius:10px;background:#f7fbfd}.camera-actions{display:flex;flex-wrap:wrap;gap:9px;margin:10px 0}.btn{border:0;border-radius:8px;padding:11px 16px;background:#079c68;color:#fff;font-size:12px;font-weight:bold;cursor:pointer}.btn.secondary{background:#e8f2f9;color:#07539b}.btn:disabled{opacity:.55;cursor:not-allowed}video,.face-preview{display:block;width:min(100%,360px);max-height:270px;object-fit:cover;border-radius:9px;background:#e8f0f5}.face-preview{display:none;margin-top:10px}.face-status{margin-top:8px;color:var(--muted);font-size:11px;line-height:1.5}.checkline{display:flex;align-items:flex-start;gap:9px;color:var(--muted);font-size:11px;line-height:1.6}.checkline input{margin-top:2px}.form-actions{display:flex;justify-content:flex-end;gap:10px;flex-wrap:wrap;margin-top:22px}.notice{margin-bottom:16px;padding:12px 14px;border-radius:8px;background:#e2f7eb;color:#087443;font-size:12px;line-height:1.6}.notice.error{background:#fff0f0;color:#a12626}.status-card{margin-top:18px;padding:15px;border:1px solid var(--border);border-radius:9px;background:#f3f9fc}.status-card strong{color:#084783}.footer{margin-top:auto;padding:14px 25px;text-align:center;color:#fff;background:#07539b;border-top:2px solid #168b50;font-size:11px;line-height:1.8}.footer p{margin-top:3px;color:#d7eaff}
@media(max-width:1000px){.layout{grid-template-columns:210px minmax(0,1fr)}.content{padding:20px 17px}}
@media(max-width:680px){body{background-attachment:scroll}.header{padding:9px 12px;gap:9px}.logo{width:45px;height:45px}.brand h1{font-size:18px}.brand p{max-width:240px;font-size:9px}.user-account>div:last-child{display:none}.avatar{width:32px;height:32px}.layout{display:flex;flex-direction:column}.sidebar{padding:15px 10px}.sidebar h2{font-size:18px}.sidebar-description{margin-bottom:12px}.menu-heading{padding-top:10px}.menu{grid-template-columns:repeat(2,minmax(0,1fr))}.menu-item{min-height:42px;gap:7px;padding:8px 6px;font-size:10px}.menu-icon{width:24px;height:24px;flex-basis:24px;font-size:14px}.logout-item{margin-top:8px}.content{padding:17px 12px}.page-heading h2{font-size:25px}.form-card{padding:16px 12px}.form-grid{grid-template-columns:1fr;gap:14px}.field.full{grid-column:auto}.form-actions .btn{flex:1}.footer{padding:12px 10px;font-size:10px}}
@media(max-width:360px){.brand h1{font-size:16px}.menu{grid-template-columns:1fr}.menu-item{font-size:12px}}
</style>
</head>
<body>
<div class="page">
<header class="header"><img src="Logo.png" alt="Bayanihan Hub Logo" class="logo"><div class="brand"><h1>Bayanihan Hub</h1><p>Community Volunteer and Assistance Coordination System</p></div><div class="user-account"><div class="avatar"><?php echo htmlspecialchars($userAvatar, ENT_QUOTES, 'UTF-8'); ?></div><div><strong><?php echo htmlspecialchars($profile['full_name'], ENT_QUOTES, 'UTF-8'); ?></strong><small><?php echo $isApprovedVolunteer ? 'Approved Volunteer' : 'Community Member'; ?></small></div></div></header>
<div class="layout">
<aside class="sidebar"><h2>User Dashboard</h2><p class="sidebar-description">Access community services and participate in volunteer activities using one account.</p><div class="menu-heading">MAIN MENU</div><nav class="menu" aria-label="User navigation">
<a class="menu-item" href="userdashboard.php"><span class="menu-icon">⌂</span><span>Dashboard</span></a>
<a class="menu-item" href="request_assistance.php"><span class="menu-icon">✚</span><span>Request Assistance</span></a>
<a class="menu-item" href="my_requests.php"><span class="menu-icon">▤</span><span>My Requests</span></a>
<a class="menu-item" href="activities.php"><span class="menu-icon">♧</span><span>Community Activities and Assignments</span></a>
<a class="menu-item active" href="volunteer_application.php" aria-current="page"><span class="menu-icon">✚</span><span>Apply as Volunteer</span></a>
<a class="menu-item" href="qr_attend.php"><span class="menu-icon">▦</span><span>QR Code Attendance</span></a>
<a class="menu-item" href="my_participation.php"><span class="menu-icon">◷</span><span>My Participation</span></a>
<a class="menu-item" href="notifications.php"><span class="menu-icon">✉</span><span>Notifications</span></a>
<a class="menu-item" href="my_profile.php"><span class="menu-icon">⚙</span><span>My Profile</span></a>
<a class="menu-item" href="my_activity_logs.php"><span class="menu-icon">▣</span><span>My Activity Logs</span></a>
<a class="menu-item logout-item" href="user_logout.php"><span class="menu-icon">↪</span><span>Logout</span></a>
</nav></aside>
<main class="content">
<div class="page-heading"><h2>Apply as Volunteer</h2><p>Complete the application below to request volunteer membership. Your application will be submitted for administrator review.</p></div>

<?php if ($noticeMessage !== ''): ?>
    <div class="notice <?php echo $noticeIsError ? 'error' : ''; ?>" role="status"><?php echo htmlspecialchars($noticeMessage, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>

<div class="form-card">
<?php if ($existingPendingApp): ?>
    <div class="status-card">
        <strong>Application Status: <?php echo htmlspecialchars($existingPendingApp['status'], ENT_QUOTES, 'UTF-8'); ?> (<?php echo htmlspecialchars($existingPendingApp['application_code'], ENT_QUOTES, 'UTF-8'); ?>)</strong>
        <p class="hint">Your application is recorded in the database and is awaiting administrator review.</p>
        <a class="btn secondary" href="userdashboard.php" style="display:inline-block;margin-top:12px;text-decoration:none">Back to Dashboard</a>
    </div>
<?php else: ?>
<form method="POST" action="volunteer_application.php" id="volunteerForm">
<input type="hidden" name="facePhotoData" id="facePhotoData">
<h3 class="section-title">Application Information</h3>
<div class="form-grid">
<div class="field"><label for="fullName">Full Name <span class="req">*</span></label><input id="fullName" name="fullName" value="<?php echo htmlspecialchars($formInput['fullName'], ENT_QUOTES, 'UTF-8'); ?>" required maxlength="120" placeholder="Enter your complete name"></div>
<div class="field"><label for="contact">Contact Number <span class="req">*</span></label><input id="contact" name="contact" type="tel" value="<?php echo htmlspecialchars($formInput['contact'], ENT_QUOTES, 'UTF-8'); ?>" required maxlength="20" placeholder="e.g. 09XXXXXXXXX"></div>
<div class="field full"><label for="address">Complete Address <span class="req">*</span></label><input id="address" name="address" value="<?php echo htmlspecialchars($formInput['address'], ENT_QUOTES, 'UTF-8'); ?>" required maxlength="250" placeholder="House number, street, barangay, municipality"></div>
<div class="field full"><label for="skills">Skills and Experience <span class="req">*</span></label><textarea id="skills" name="skills" required maxlength="1500" placeholder="List your skills, experience, training, or abilities that may help in community activities..."><?php echo htmlspecialchars($formInput['skills'], ENT_QUOTES, 'UTF-8'); ?></textarea></div>
<div class="field"><label for="availability">Availability <span class="req">*</span></label><select id="availability" name="availability" required><option value="">Select your availability</option><?php foreach (['Weekdays', 'Weekends', 'Both weekdays and weekends', 'Flexible / By schedule'] as $availOpt): ?><option value="<?php echo htmlspecialchars($availOpt, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $formInput['availability'] === $availOpt ? 'selected' : ''; ?>><?php echo htmlspecialchars($availOpt, ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
<div class="field"><label for="duration">Preferred Membership Duration <span class="req">*</span></label><select id="duration" name="duration" required><option value="">Select duration</option><?php for ($m = 1; $m <= 12; $m++): ?><option value="<?php echo $m; ?>" <?php echo (int) $formInput['duration'] === $m ? 'selected' : ''; ?>><?php echo $m === 12 ? '12 Months (1 Year)' : ($m . ($m === 1 ? ' Month' : ' Months')); ?></option><?php endfor; ?></select><small class="hint">Minimum: 1 month · Maximum: 1 year</small></div>
<div class="field full"><label for="reason">Reason for Volunteering <span class="req">*</span></label><textarea id="reason" name="reason" required maxlength="2000" placeholder="Why do you want to become a community volunteer?"><?php echo htmlspecialchars($formInput['reason'], ENT_QUOTES, 'UTF-8'); ?></textarea></div>
<div class="field full"><label for="otherDetails">Other Necessary Details (Optional)</label><textarea id="otherDetails" name="otherDetails" maxlength="1500" placeholder="Add any other information relevant to your application..."><?php echo htmlspecialchars($formInput['otherDetails'], ENT_QUOTES, 'UTF-8'); ?></textarea></div>
</div>
<hr class="divider">
<h3 class="section-title">Face Verification</h3>
<p class="hint" style="margin:0 0 12px">Take a clear photo of your face for the application. Allow camera access when prompted, or upload a photo if your device has no camera access.</p>
<div class="camera-box">
<video id="camera" autoplay playsinline muted></video><canvas id="captureCanvas" hidden></canvas><img id="facePreview" class="face-preview" alt="Captured face verification photo">
<div class="camera-actions"><button class="btn secondary" type="button" id="startCamera">Open Camera</button><button class="btn" type="button" id="capturePhoto" disabled>Capture Photo</button><button class="btn secondary" type="button" id="retakePhoto" style="display:none">Retake</button></div>
<div class="field"><label for="faceUpload">Or upload face photo <span class="req">*</span></label><input type="file" id="faceUpload" accept="image/*"><small class="hint">Use a clear, recent photo showing your face. Maximum file size: 3 MB.</small></div>
<p class="face-status" id="faceStatus">Face photo not yet provided.</p>
</div>
<hr class="divider">
<label class="checkline"><input type="checkbox" id="confirmInfo" required><span>I certify that the information provided is accurate and I agree to submit this application for administrator review. I understand that volunteer access will only be enabled after approval.</span></label>
<div class="form-actions"><a class="btn secondary" href="userdashboard.php" style="text-decoration:none">Cancel</a><button class="btn" type="submit">Submit Application</button></div>
</form>
<?php endif; ?>
</div>
</main>
</div>
<footer class="footer"><strong>Bayanihan Hub: Community Volunteer and Assistance Coordination System</strong><p>Together in service, united in helping the community.</p><p>&copy; <?php echo date("Y"); ?> Bayanihan Hub. All rights reserved.</p></footer>
</div>
<script>
(function(){
 const form=document.getElementById('volunteerForm');
 if(!form) return;
 const video=document.getElementById('camera'), canvas=document.getElementById('captureCanvas'), preview=document.getElementById('facePreview'), status=document.getElementById('faceStatus'), upload=document.getElementById('faceUpload'), hiddenData=document.getElementById('facePhotoData');
 let stream=null, facePhoto='';
 function stopCamera(){if(stream){stream.getTracks().forEach(track=>track.stop());stream=null;}video.srcObject=null;document.getElementById('capturePhoto').disabled=true;}
 document.getElementById('startCamera').addEventListener('click',async()=>{try{if(!navigator.mediaDevices||!navigator.mediaDevices.getUserMedia)throw new Error('Camera access is unavailable. Use the photo upload field instead.');stream=await navigator.mediaDevices.getUserMedia({video:{facingMode:'user'},audio:false});video.srcObject=stream;document.getElementById('capturePhoto').disabled=false;status.textContent='Camera ready. Position your face clearly, then select Capture Photo.';}catch(err){alert(err.message||'Unable to open camera. Please upload a face photo instead.');}});
 document.getElementById('capturePhoto').addEventListener('click',()=>{if(!video.videoWidth)return;canvas.width=video.videoWidth;canvas.height=video.videoHeight;canvas.getContext('2d').drawImage(video,0,0);facePhoto=canvas.toDataURL('image/jpeg',.82);hiddenData.value=facePhoto;preview.src=facePhoto;preview.style.display='block';video.style.display='none';document.getElementById('retakePhoto').style.display='inline-block';upload.value='';status.textContent='Face photo captured and attached to your application.';stopCamera();});
 document.getElementById('retakePhoto').addEventListener('click',()=>{facePhoto='';hiddenData.value='';preview.removeAttribute('src');preview.style.display='none';video.style.display='block';document.getElementById('retakePhoto').style.display='none';status.textContent='Face photo not yet provided.';});
 upload.addEventListener('change',()=>{const file=upload.files[0];if(!file)return;if(!file.type.startsWith('image/')){alert('Please select an image file for face verification.');upload.value='';return;}if(file.size>3*1024*1024){alert('Face photo must be 3 MB or smaller.');upload.value='';return;}const reader=new FileReader();reader.onload=()=>{facePhoto=reader.result;hiddenData.value=facePhoto;preview.src=facePhoto;preview.style.display='block';video.style.display='none';document.getElementById('retakePhoto').style.display='inline-block';status.textContent='Face photo uploaded and attached to your application.';stopCamera();};reader.readAsDataURL(file);});
 form.addEventListener('submit',e=>{if(!hiddenData.value){e.preventDefault();alert('Please complete face verification by capturing or uploading a face photo.');}});
 window.addEventListener('beforeunload',stopCamera);
})();
</script>
</body>
</html>