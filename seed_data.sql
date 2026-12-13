USE bayanihan_hub;

-- Admin account: adminbayanihanhub@gmail.com | Password: 123administrator
-- User account:  andalcherry0@gmail.com      | Password: 12345678
INSERT INTO users (
    user_code, first_name, middle_name, last_name, full_name,
    birth_date, gender, contact_number, email, address,
    password_hash, role, account_type, account_status, email_verified,
    volunteer_status, participation_status
) VALUES
(
    'BH-ADM001', 'System', NULL, 'Administrator', 'System Administrator',
    '1995-01-01', 'Prefer not to say', '09170000000', 'adminbayanihanhub@gmail.com',
    'San Juan, Batangas',
    '123administrator',
    'admin', 'Administrator', 'Active', 1,
    'Not Applied', 'System Administration'
),
(
    'BH-USR001', 'Cherry', NULL, 'Andal', 'Cherry Andal',
    '2001-05-15', 'Female', '09171234567', 'andalcherry0@gmail.com',
    'San Juan, Batangas',
    '123456789',
    'user', 'Resident', 'Approved', 1,
    'Not Applied', 'Not yet participating'
)
ON DUPLICATE KEY UPDATE email = VALUES(email);

-- Sample Community Activities
INSERT INTO community_activities (
    activity_code, title, activity_date, activity_time, location, description, status, created_by
)
SELECT 'BH-CA001', 'Community Clean-Up Drive', '2026-12-18', '7:00 AM', 'Barangay Covered Court',
       'Neighborhood cleanliness and waste segregation drive.', 'Planned', id
FROM users WHERE email = 'adminbayanihanhub@gmail.com'
UNION ALL
SELECT 'BH-CA002', 'Community Feeding Program', '2026-12-20', '9:00 AM', 'Barangay Hall',
       'Hot meals distribution for local families.', 'Planned', id
FROM users WHERE email = 'adminbayanihanhub@gmail.com'
ON DUPLICATE KEY UPDATE title = VALUES(title);

-- Sample Assistance Request for Cherry Andal
INSERT INTO assistance_requests (
    request_code, user_id, applicant_first_name, applicant_last_name,
    full_name, contact_number, email, address,
    category, urgency, details, status
)
SELECT 'BH-AR001', id, 'Cherry', 'Andal',
       'Cherry Andal', '09171234567', 'andalcherry0@gmail.com', 'San Juan, Batangas',
       'Food Assistance', 'Medium', 'Requesting food packs for household assistance.', 'Pending'
FROM users WHERE email = 'andalcherry0@gmail.com'
ON DUPLICATE KEY UPDATE category = VALUES(category);