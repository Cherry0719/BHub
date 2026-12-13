CREATE DATABASE IF NOT EXISTS bayanihan_hub
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE bayanihan_hub;

SET NAMES utf8mb4;
SET time_zone = '+08:00';

-- =========================================================
-- 1. USERS TABLE
-- =========================================================
CREATE TABLE users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_code VARCHAR(25) NOT NULL UNIQUE,
    first_name VARCHAR(60) NOT NULL,
    middle_name VARCHAR(60) DEFAULT NULL,
    last_name VARCHAR(60) NOT NULL,
    full_name VARCHAR(185) NOT NULL,
    birth_date DATE DEFAULT NULL,
    gender ENUM('Male', 'Female', 'Prefer not to say') DEFAULT NULL,
    contact_number VARCHAR(25) DEFAULT NULL,
    email VARCHAR(150) NOT NULL UNIQUE,
    address TEXT DEFAULT NULL,
    password_hash VARCHAR(255) NOT NULL,

    role ENUM('admin', 'user') NOT NULL DEFAULT 'user',
    account_type VARCHAR(50) NOT NULL DEFAULT 'Resident',
    account_status ENUM('Pending Review', 'Approved', 'Active', 'Inactive', 'Disabled', 'Blocked', 'Deactivated', 'Rejected') NOT NULL DEFAULT 'Pending Review',
    rejection_reason TEXT DEFAULT NULL,
    email_verified TINYINT(1) NOT NULL DEFAULT 0,

    -- Identity verification metadata (store relative file paths, not raw base64/blobs)
    id_type VARCHAR(80) DEFAULT NULL,
    id_number_masked VARCHAR(60) DEFAULT NULL,
    face_image_path VARCHAR(255) DEFAULT NULL,
    id_image_path VARCHAR(255) DEFAULT NULL,
    face_verification_status ENUM('Pending', 'Passed', 'Failed') NOT NULL DEFAULT 'Pending',
    face_match_status ENUM('Pending', 'Passed', 'Failed') NOT NULL DEFAULT 'Pending',

    -- Volunteer profile & membership fields
    skills TEXT DEFAULT NULL,
    availability VARCHAR(120) DEFAULT NULL,
    emergency_name VARCHAR(120) DEFAULT NULL,
    emergency_phone VARCHAR(25) DEFAULT NULL,
    emergency_relation VARCHAR(60) DEFAULT NULL,
    volunteer_status ENUM('Not Applied', 'Pending', 'Approved', 'Rejected', 'Expired') NOT NULL DEFAULT 'Not Applied',
    participation_status VARCHAR(120) NOT NULL DEFAULT 'Not yet participating',
    membership_expiration DATE DEFAULT NULL,

    date_registered TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    INDEX idx_users_role (role),
    INDEX idx_users_account_status (account_status),
    INDEX idx_users_volunteer_status (volunteer_status)
) ENGINE=InnoDB;

-- =========================================================
-- 2. PASSWORD RESETS (OTP) TABLE
-- =========================================================
CREATE TABLE password_resets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED DEFAULT NULL,
    email VARCHAR(150) NOT NULL,
    otp_code CHAR(6) NOT NULL,
    expires_at DATETIME NOT NULL,
    verified TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_pw_reset_email (email),
    INDEX idx_pw_reset_expires (expires_at),
    CONSTRAINT fk_pw_resets_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- =========================================================
-- 3. ASSISTANCE REQUESTS TABLE
-- =========================================================
CREATE TABLE assistance_requests (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    request_code VARCHAR(30) NOT NULL UNIQUE,
    user_id BIGINT UNSIGNED DEFAULT NULL,
    applicant_first_name VARCHAR(60) DEFAULT NULL,
    applicant_last_name VARCHAR(60) DEFAULT NULL,
    full_name VARCHAR(150) NOT NULL,
    contact_number VARCHAR(25) NOT NULL,
    email VARCHAR(150) DEFAULT NULL,
    address VARCHAR(255) NOT NULL,

    category ENUM(
        'Food Assistance',
        'Medical Assistance',
        'Financial Assistance',
        'Educational Assistance',
        'Emergency Assistance',
        'Community Support',
        'Other'
    ) NOT NULL,
    urgency ENUM('Low', 'Medium', 'High') NOT NULL DEFAULT 'Medium',
    details TEXT NOT NULL,
    additional_info TEXT DEFAULT NULL,

    status ENUM('Pending', 'Under Review', 'Approved', 'In Progress', 'Rejected', 'Completed') NOT NULL DEFAULT 'Pending',
    admin_note TEXT DEFAULT NULL,
    proof_photo_path VARCHAR(255) DEFAULT NULL,

    assigned_volunteer_id BIGINT UNSIGNED DEFAULT NULL,
    assignment_instructions TEXT DEFAULT NULL,

    submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    INDEX idx_req_user (user_id),
    INDEX idx_req_status (status),
    INDEX idx_req_category (category),
    INDEX idx_req_submitted (submitted_at),
    CONSTRAINT fk_requests_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_requests_volunteer
        FOREIGN KEY (assigned_volunteer_id) REFERENCES users(id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;

-- =========================================================
-- 4. VOLUNTEER APPLICATIONS TABLE
-- =========================================================
CREATE TABLE volunteer_applications (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_code VARCHAR(30) NOT NULL UNIQUE,
    user_id BIGINT UNSIGNED NOT NULL,
    full_name VARCHAR(150) NOT NULL,
    contact_number VARCHAR(25) NOT NULL,
    address VARCHAR(255) NOT NULL,
    skills TEXT NOT NULL,
    availability VARCHAR(120) NOT NULL,
    duration_months TINYINT UNSIGNED NOT NULL,
    experience TEXT DEFAULT NULL,
    reason TEXT NOT NULL,
    other_details TEXT DEFAULT NULL,
    face_photo_path VARCHAR(255) DEFAULT NULL,

    status ENUM('Pending', 'Pending Review', 'Approved', 'Rejected') NOT NULL DEFAULT 'Pending',
    rejection_reason TEXT DEFAULT NULL,
    reviewed_by BIGINT UNSIGNED DEFAULT NULL,
    reviewed_at DATETIME DEFAULT NULL,
    submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_vol_app_user (user_id),
    INDEX idx_vol_app_status (status),
    CONSTRAINT fk_vol_app_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_vol_app_reviewer
        FOREIGN KEY (reviewed_by) REFERENCES users(id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;

-- =========================================================
-- 5. COMMUNITY ACTIVITIES TABLE
-- =========================================================
CREATE TABLE community_activities (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    activity_code VARCHAR(30) NOT NULL UNIQUE,
    title VARCHAR(150) NOT NULL,
    activity_date DATE NOT NULL,
    activity_time VARCHAR(50) DEFAULT NULL,
    location VARCHAR(255) NOT NULL,
    description TEXT DEFAULT NULL,
    status ENUM('Planned', 'Ongoing', 'Completed', 'Cancelled') NOT NULL DEFAULT 'Planned',
    completion_photo_path VARCHAR(255) DEFAULT NULL,
    created_by BIGINT UNSIGNED DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    INDEX idx_act_date (activity_date),
    INDEX idx_act_status (status),
    CONSTRAINT fk_activities_creator
        FOREIGN KEY (created_by) REFERENCES users(id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;

-- =========================================================
-- 6. ACTIVITY ASSIGNMENTS (MANY-TO-MANY VOLUNTEERS <-> ACTIVITIES)
-- =========================================================
CREATE TABLE activity_assignments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    activity_id BIGINT UNSIGNED NOT NULL,
    volunteer_id BIGINT UNSIGNED NOT NULL,
    assignment_notes TEXT DEFAULT NULL,
    status ENUM('Assigned', 'Upcoming', 'Completed', 'Cancelled') NOT NULL DEFAULT 'Assigned',
    assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    UNIQUE KEY uq_activity_volunteer (activity_id, volunteer_id),
    INDEX idx_assign_volunteer (volunteer_id),
    CONSTRAINT fk_assign_activity
        FOREIGN KEY (activity_id) REFERENCES community_activities(id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_assign_volunteer
        FOREIGN KEY (volunteer_id) REFERENCES users(id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- =========================================================
-- 7. COMPLETION PROOFS TABLE
-- =========================================================
CREATE TABLE completion_proofs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    activity_id BIGINT UNSIGNED DEFAULT NULL,
    request_id BIGINT UNSIGNED DEFAULT NULL,
    volunteer_id BIGINT UNSIGNED NOT NULL,
    task_title VARCHAR(180) NOT NULL,
    photo_path VARCHAR(255) NOT NULL,
    verification_status ENUM('Pending Verification', 'Verified', 'Rejected') NOT NULL DEFAULT 'Pending Verification',
    verified_by BIGINT UNSIGNED DEFAULT NULL,
    verified_at DATETIME DEFAULT NULL,
    uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_proof_volunteer (volunteer_id),
    INDEX idx_proof_status (verification_status),
    CONSTRAINT fk_proof_activity
        FOREIGN KEY (activity_id) REFERENCES community_activities(id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_proof_request
        FOREIGN KEY (request_id) REFERENCES assistance_requests(id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_proof_volunteer
        FOREIGN KEY (volunteer_id) REFERENCES users(id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_proof_verifier
        FOREIGN KEY (verified_by) REFERENCES users(id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;

-- =========================================================
-- 8. ATTENDANCE RECORDS TABLE
-- =========================================================
CREATE TABLE attendance_records (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    attendance_code VARCHAR(30) NOT NULL UNIQUE,
    activity_id BIGINT UNSIGNED NOT NULL,
    volunteer_id BIGINT UNSIGNED NOT NULL,
    attendance_date DATE NOT NULL,
    attendance_time TIME NOT NULL,
    checked_in_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    qr_payload VARCHAR(255) DEFAULT NULL,
    status ENUM('Present', 'Absent') NOT NULL DEFAULT 'Present',

    -- Prevents duplicate check-in for the same volunteer, activity, and date
    UNIQUE KEY uq_attendance_once (activity_id, volunteer_id, attendance_date),
    INDEX idx_att_volunteer (volunteer_id),
    INDEX idx_att_date (attendance_date),
    CONSTRAINT fk_att_activity
        FOREIGN KEY (activity_id) REFERENCES community_activities(id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_att_volunteer
        FOREIGN KEY (volunteer_id) REFERENCES users(id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- =========================================================
-- 9. NOTIFICATIONS TABLE
-- =========================================================
CREATE TABLE notifications (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    category ENUM('assistance', 'volunteer', 'activities', 'general') NOT NULL DEFAULT 'general',
    title VARCHAR(150) NOT NULL,
    message TEXT NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_notif_user_read (user_id, is_read),
    INDEX idx_notif_category (category),
    CONSTRAINT fk_notif_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- =========================================================
-- 10. ACTIVITY LOGS TABLE (USER & ADMIN)
-- =========================================================
CREATE TABLE activity_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED DEFAULT NULL,
    actor_role ENUM('admin', 'user', 'system') NOT NULL DEFAULT 'user',
    module VARCHAR(100) NOT NULL DEFAULT 'General',
    action VARCHAR(100) NOT NULL DEFAULT 'Activity',
    description TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_logs_user (user_id),
    INDEX idx_logs_role_date (actor_role, created_at),
    CONSTRAINT fk_logs_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;