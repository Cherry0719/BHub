<?php
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Bayanihan Hub is a community volunteer and assistance coordination system that helps organize community support, activities, and attendance.">
    <title>Bayanihan Hub | Connecting Communities</title>

    <style>
        :root {
            --blue: #15558a;
            --navy: #123b5d;
            --green: #27845b;
            --text: #29465d;
            --muted: #687f91;
            --light: #f3f7f9;
            --white: #ffffff;
            --border: #e1e9ee;
        }

        * { margin: 0; padding: 0; box-sizing: border-box; }
        html { scroll-behavior: smooth; scroll-padding-top: 82px; }
        body {
            font-family: Arial, Helvetica, sans-serif;
            color: var(--text);
            background: #f5f8fa url("Background.png") center/cover fixed;
            line-height: 1.65;
        }
        a { color: inherit; text-decoration: none; }
        .page-overlay { min-height: 100vh; background: rgba(248, 251, 252, .91); }
        .container { width: min(1120px, calc(100% - 40px)); margin: auto; }

        /* Header and navigation */
        header {
            position: sticky; top: 0; z-index: 1000;
            background: var(--blue);
            border-bottom: 3px solid var(--green);
            box-shadow: 0 3px 14px rgba(18, 59, 93, .12);
        }
        .navbar {
            min-height: 76px; display: flex; align-items: center;
            justify-content: space-between; gap: 24px;
        }
        .brand { display: flex; align-items: center; gap: 11px; color: var(--white); min-width: 0; }
        .brand img { width: 50px; height: 50px; object-fit: contain; flex-shrink: 0; }
        .brand > span { display: flex; flex-direction: column; min-width: 0; }
        .brand-name { font-size: 20px; font-weight: 700; line-height: 1.2; }
        .brand-subtitle { margin-top: 3px; color: #dceaf4; font-size: 10px; line-height: 1.35; }
        .nav-content { display: flex; align-items: center; }
        .nav-links { display: flex; align-items: center; gap: 22px; }
        .nav-links a, .footer-links a { transition: color .2s ease; }
        .nav-links a { color: #edf5fa; font-size: 12px; font-weight: 600; }
        .nav-links a:hover, .footer-links a:hover { color: #bce8d0; }
        .menu-toggle {
            display: none; border: 1px solid rgba(255,255,255,.55);
            background: transparent; color: white; border-radius: 5px;
            padding: 7px 11px; font-size: 20px; cursor: pointer;
        }

        /* Buttons */
        .btn {
            display: inline-flex; align-items: center; justify-content: center;
            min-height: 43px; padding: 11px 20px; border-radius: 5px;
            font-size: 11px; font-weight: 700; letter-spacing: .25px;
            transition: background .2s ease, transform .2s ease;
        }
        .btn:hover { transform: translateY(-2px); }
        .btn-light { color: var(--blue); background: white; border: 1px solid white; }
        .btn-green { color: white; background: var(--green); border: 1px solid var(--green); }
        .btn-outline { color: white; border: 1px solid rgba(255,255,255,.8); }
        .btn-blue { color: white; background: var(--blue); border: 1px solid var(--blue); }

        /* Hero */
        .hero {
            padding: 78px 0 72px; color: white; overflow: hidden;
            background: linear-gradient(115deg, #15558a, #176b7a 65%, #27845b);
        }
        .hero-content {
            display: grid; grid-template-columns: 1.15fr .85fr;
            align-items: center; gap: 55px;
        }
        .hero-tag {
            display: inline-block; margin-bottom: 18px; padding: 6px 11px;
            border: 1px solid rgba(255,255,255,.35); border-radius: 3px;
            color: #e1f2e9; font-size: 10px; font-weight: 700;
            letter-spacing: 1px; text-transform: uppercase;
        }
        .hero h1 {
            max-width: 680px; margin-bottom: 17px;
            font-size: clamp(35px, 5vw, 55px); line-height: 1.13;
            letter-spacing: -.8px;
        }
        .hero h1 span { color: #c5ecd5; }
        .hero-description {
            max-width: 610px; margin-bottom: 27px;
            color: #edf5f8; font-size: 14px; line-height: 1.85;
        }
        .hero-buttons { display: flex; flex-wrap: wrap; gap: 11px; }
        .hero-note { margin-top: 18px; color: #e1eee9; font-size: 11px; }
        .hero-visual { display: flex; justify-content: center; align-items: center; min-height: 300px; }
        .visual-panel {
            width: min(340px, 100%); padding: 38px 30px;
            border: 1px solid rgba(255,255,255,.35); border-radius: 8px;
            background: rgba(255,255,255,.10); text-align: left;
        }
        .visual-panel .panel-label {
            display: block; margin-bottom: 14px; color: #d9eee3;
            font-size: 10px; font-weight: 700; letter-spacing: 1.2px;
            text-transform: uppercase;
        }
        .visual-panel h2 { margin-bottom: 12px; font-size: 25px; line-height: 1.3; }
        .visual-panel p { color: #e8f2ef; font-size: 12px; line-height: 1.8; }
        .visual-rule { width: 48px; height: 3px; margin: 22px 0; background: #bce8d0; }

        /* Shared section styles */
        .section { padding: 72px 0; }
        .section-white { background: rgba(255,255,255,.96); }
        .section-soft { background: rgba(240,246,248,.96); }
        .section-heading { max-width: 690px; margin: 0 auto 36px; text-align: center; }
        .section-kicker {
            color: var(--green); font-size: 10px; font-weight: 700;
            letter-spacing: 1.4px; text-transform: uppercase;
        }
        .section-heading h2 {
            margin: 8px 0 10px; color: var(--navy);
            font-size: clamp(25px, 3vw, 33px); line-height: 1.25;
        }
        .section-heading p { color: var(--muted); font-size: 13px; line-height: 1.8; }

        /* About */
        .about-grid {
            display: grid; grid-template-columns: .9fr 1.1fr;
            gap: 44px; align-items: center;
        }
        .about-art {
            min-height: 285px; display: flex; flex-direction: column;
            justify-content: center; align-items: flex-start; padding: 42px;
            border-radius: 7px; color: white;
            background: linear-gradient(145deg, #15558a, #176b7a 70%, #27845b);
        }
        .about-art .art-label {
            margin-bottom: 15px; color: #cce9d8; font-size: 10px;
            font-weight: 700; letter-spacing: 1.3px; text-transform: uppercase;
        }
        .about-art strong { max-width: 280px; font-size: 27px; line-height: 1.3; }
        .about-art span:last-child { margin-top: 12px; color: #e1f1e9; font-size: 12px; }
        .about-copy h2 { margin: 8px 0 15px; color: var(--navy); font-size: 29px; line-height: 1.25; }
        .about-copy p { margin-bottom: 13px; color: var(--muted); font-size: 13px; line-height: 1.9; }
        .check-list { display: grid; gap: 9px; margin-top: 18px; list-style: none; }
        .check-list li { padding-left: 17px; color: #315675; font-size: 12px; font-weight: 600; position: relative; }
        .check-list li::before {
            content: ""; position: absolute; top: 9px; left: 0;
            width: 6px; height: 6px; border-radius: 50%; background: var(--green);
        }

        /* Features */
        .feature-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 17px; }
        .feature-card {
            padding: 24px; border: 1px solid var(--border); border-radius: 6px;
            background: white; transition: border-color .2s ease, transform .2s ease;
        }
        .feature-card:hover { transform: translateY(-3px); border-color: #b9d3c5; }
        .feature-number {
            display: block; margin-bottom: 16px; color: var(--green);
            font-size: 11px; font-weight: 700; letter-spacing: .8px;
        }
        .feature-card h3 { margin-bottom: 8px; color: var(--navy); font-size: 15px; }
        .feature-card p { color: var(--muted); font-size: 12px; line-height: 1.8; }

        /* How it works */
        .steps-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 18px; }
        .step-card {
            padding: 27px 23px; border: 1px solid var(--border);
            border-radius: 6px; background: white;
        }
        .step-number {
            display: inline-block; margin-bottom: 15px; padding-bottom: 7px;
            border-bottom: 2px solid var(--green); color: var(--green);
            font-size: 19px; font-weight: 700;
        }
        .step-card h3 { margin-bottom: 8px; color: var(--navy); font-size: 15px; }
        .step-card p { color: var(--muted); font-size: 12px; line-height: 1.8; }

        /* Benefits */
        .benefit-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 17px; }
        .benefit {
            padding: 20px; border: 1px solid var(--border);
            border-radius: 6px; background: white;
        }
        .benefit h3 { margin-bottom: 6px; color: var(--navy); font-size: 13px; }
        .benefit p { color: var(--muted); font-size: 11px; line-height: 1.75; }

        /* Call to action */
        .cta {
            padding: 54px 0; color: white;
            background: linear-gradient(110deg, #15558a, #176b7a 65%, #27845b);
            text-align: center;
        }
        .cta h2 { margin-bottom: 9px; font-size: clamp(24px, 3vw, 32px); }
        .cta p { max-width: 650px; margin: 0 auto 22px; color: #e8f2ef; font-size: 13px; }

        /* Contact and footer */
        .contact-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 17px; }
        .contact-item {
            padding: 22px; border: 1px solid var(--border);
            border-radius: 6px; background: white; text-align: center;
        }
        .contact-item h3 { margin-bottom: 5px; color: var(--navy); font-size: 14px; }
        .contact-item p { color: var(--muted); font-size: 12px; }
        .contact-note { margin-top: 20px; color: var(--muted); font-size: 11px; text-align: center; }
        footer {
            padding: 28px 0 18px; color: #e5f0f7;
            background: #123f65; border-top: 3px solid var(--green);
        }
        .footer-main {
            display: flex; justify-content: space-between; align-items: flex-start;
            gap: 30px; padding-bottom: 22px;
        }
        .footer-brand { max-width: 430px; }
        .footer-brand strong { display: block; margin-bottom: 7px; font-size: 14px; }
        .footer-brand p { color: #cbdce8; font-size: 11px; line-height: 1.7; }
        .footer-links { display: flex; flex-wrap: wrap; gap: 15px; }
        .footer-links a { color: #e5f0f7; font-size: 11px; }
        .copyright {
            padding-top: 14px; border-top: 1px solid rgba(255,255,255,.2);
            color: #cbdce8; font-size: 10px; text-align: center;
        }

        /* Responsive layout */
        @media (max-width: 900px) {
            .nav-links { gap: 13px; }
            .nav-links a { font-size: 11px; }
            .hero-content { gap: 28px; }
            .feature-grid, .benefit-grid { grid-template-columns: repeat(2, 1fr); }
        }
        @media (max-width: 760px) {
            .navbar { min-height: 68px; flex-wrap: wrap; padding: 8px 0; }
            .brand img { width: 46px; height: 46px; }
            .brand-name { font-size: 18px; }
            .brand-subtitle { font-size: 9px; }
            .menu-toggle { display: block; margin-left: auto; }
            .nav-content { display: none; width: 100%; padding: 8px 0 12px; }
            .nav-content.open { display: block; }
            .nav-links { flex-direction: column; align-items: stretch; gap: 0; }
            .nav-links a { display: block; padding: 10px 4px; border-top: 1px solid rgba(255,255,255,.14); font-size: 12px; }
            .hero { padding: 55px 0 48px; }
            .hero-content { grid-template-columns: 1fr; gap: 25px; text-align: center; }
            .hero-description { margin-left: auto; margin-right: auto; font-size: 13px; }
            .hero-buttons { justify-content: center; }
            .hero-visual { min-height: auto; }
            .visual-panel { max-width: 420px; padding: 28px; text-align: center; }
            .visual-rule { margin: 18px auto; }
            .section { padding: 55px 0; }
            .about-grid { grid-template-columns: 1fr; gap: 27px; }
            .about-art { min-height: 220px; }
            .steps-grid, .contact-grid { grid-template-columns: 1fr; }
            .footer-main { flex-direction: column; }
        }
        @media (max-width: 520px) {
            .container { width: min(100% - 28px, 1120px); }
            .brand { gap: 8px; }
            .brand img { width: 42px; height: 42px; }
            .brand-name { font-size: 16px; }
            .brand-subtitle { max-width: 220px; font-size: 8px; }
            .hero { padding: 44px 0 40px; }
            .hero h1 { font-size: 33px; }
            .hero-description { font-size: 12px; }
            .hero-buttons { flex-direction: column; }
            .hero-buttons .btn { width: 100%; }
            .visual-panel { padding: 24px 20px; }
            .feature-grid, .benefit-grid { grid-template-columns: 1fr; }
            .section-heading { margin-bottom: 27px; }
            .section-heading p { font-size: 12px; }
            .feature-card { padding: 21px; }
            .about-art { padding: 30px; }
            .about-copy h2 { font-size: 25px; }
            .footer-links { gap: 12px; }
        }
        @media (prefers-reduced-motion: reduce) {
            html { scroll-behavior: auto; }
            *, *::before, *::after { transition-duration: .01ms !important; }
        }
    </style>
</head>

<body>
<div class="page-overlay">
    <header>
        <div class="container navbar">
            <a href="index.php" class="brand" aria-label="Bayanihan Hub Home">
                <img src="Logo.png" alt="Bayanihan Hub Logo">
                <span>
                    <span class="brand-name">Bayanihan Hub</span>
                    <span class="brand-subtitle">Community Volunteer and Assistance Coordination System</span>
                </span>
            </a>

            <button class="menu-toggle" type="button" id="menuToggle"
                    aria-label="Toggle navigation" aria-expanded="false"
                    aria-controls="navContent">☰</button>

            <div class="nav-content" id="navContent">
                <nav class="nav-links" aria-label="Main navigation">
                    <a href="#about">About</a>
                    <a href="#features">Features</a>
                    <a href="#how-it-works">How It Works</a>
                    <a href="#benefits">Benefits</a>
                    <a href="#contact">Contact</a>
                </nav>
            </div>
        </div>
    </header>

    <main>
        <section class="hero" id="home">
            <div class="container hero-content">
                <div>
                    <span class="hero-tag">Community · Volunteerism · Assistance</span>
                    <h1>Connecting Volunteers, <span>Strengthening Communities.</span></h1>
                    <p class="hero-description">
                        Bayanihan Hub is a community volunteer and assistance coordination system designed to make it easier for residents to request help, for volunteers to take part in community activities, and for administrators to organize services and community support.
                    </p>
                    <div class="hero-buttons">
                        <a href="login.php" class="btn btn-light">LOGIN TO YOUR ACCOUNT</a>
                        <a href="register.php" class="btn btn-green">CREATE AN ACCOUNT</a>
                    </div>
                    <p class="hero-note">Making assistance easier through organized coordination and communication.</p>
                </div>

                <div class="hero-visual" aria-hidden="true">
                    <div class="visual-panel">
                        <span class="panel-label">Bayanihan Hub</span>
                        <h2>Community support, made easier to coordinate.</h2>
                        <div class="visual-rule"></div>
                        <p>A shared space for assistance requests, volunteer activities, attendance, and important community updates.</p>
                    </div>
                </div>
            </div>
        </section>

        <section class="section section-white" id="about">
            <div class="container about-grid">
                <div class="about-art">
                    <span class="art-label">Our purpose</span>
                    <strong>Stronger communities start with people helping one another.</strong>
                    <span>One community, working together.</span>
                </div>
                <div class="about-copy">
                    <span class="section-kicker">About the System</span>
                    <h2>Making Community Support More Organized</h2>
                    <p>
                        Bayanihan Hub provides a centralized platform for coordinating community assistance and volunteer activities. It helps bring residents, volunteers, and administrators together through a more organized process.
                    </p>
                    <p>
                        Its main objective is to support the proper handling of assistance requests, community activities, volunteer assignments, attendance records, and important announcements.
                    </p>
                    <ul class="check-list">
                        <li>Coordinate community assistance requests</li>
                        <li>Organize volunteers and activity assignments</li>
                        <li>Keep attendance and activity records organized</li>
                    </ul>
                </div>
            </div>
        </section>

        <section class="section section-soft" id="features">
            <div class="container">
                <div class="section-heading">
                    <span class="section-kicker">What the System Offers</span>
                    <h2>Key Features</h2>
                    <p>Useful tools that help the community coordinate requests, activities, attendance, and updates in one system.</p>
                </div>
                <div class="feature-grid">
                    <article class="feature-card">
                        <span class="feature-number">01 / REQUESTS</span>
                        <h3>Assistance Requests</h3>
                        <p>Residents can submit assistance requests and monitor the status of their submitted requests.</p>
                    </article>
                    <article class="feature-card">
                        <span class="feature-number">02 / ACCOUNTS</span>
                        <h3>Volunteer Management</h3>
                        <p>Administrators can manage resident accounts and volunteer registrations in an organized way.</p>
                    </article>
                    <article class="feature-card">
                        <span class="feature-number">03 / ACTIVITIES</span>
                        <h3>Activities and Assignments</h3>
                        <p>Community activities and volunteer assignments can be organized so participants know where they are needed.</p>
                    </article>
                    <article class="feature-card">
                        <span class="feature-number">04 / ATTENDANCE</span>
                        <h3>QR Code Attendance</h3>
                        <p>QR Code Attendance supports a convenient way to record and monitor volunteer participation in activities.</p>
                    </article>
                    <article class="feature-card">
                        <span class="feature-number">05 / UPDATES</span>
                        <h3>Email Notifications</h3>
                        <p>Email Notification integration helps communicate announcements and important updates to selected recipients.</p>
                    </article>
                    <article class="feature-card">
                        <span class="feature-number">06 / REPORTS</span>
                        <h3>Reports and Records</h3>
                        <p>Organized records and reports help administrators review requests, activities, and community participation.</p>
                    </article>
                </div>
            </div>
        </section>

        <section class="section section-white" id="how-it-works">
            <div class="container">
                <div class="section-heading">
                    <span class="section-kicker">Simple and Organized</span>
                    <h2>How It Works</h2>
                    <p>Bayanihan Hub provides different tools for residents, volunteers, and administrators based on their roles.</p>
                </div>
                <div class="steps-grid">
                    <article class="step-card">
                        <span class="step-number">01</span>
                        <h3>Residents</h3>
                        <p>Create an account, submit assistance requests, check request updates, and view community activities.</p>
                    </article>
                    <article class="step-card">
                        <span class="step-number">02</span>
                        <h3>Volunteers</h3>
                        <p>View assigned community activities, participate in volunteer work, and record attendance through QR Code Attendance.</p>
                    </article>
                    <article class="step-card">
                        <span class="step-number">03</span>
                        <h3>Administrators</h3>
                        <p>Manage accounts, coordinate assistance requests and activities, monitor attendance, and send notifications.</p>
                    </article>
                </div>
            </div>
        </section>

        <section class="section section-soft" id="benefits">
            <div class="container">
                <div class="section-heading">
                    <span class="section-kicker">Why Bayanihan Hub</span>
                    <h2>System Benefits</h2>
                    <p>Designed to support a more connected, responsive, and organized community.</p>
                </div>
                <div class="benefit-grid">
                    <article class="benefit">
                        <h3>Improved Coordination</h3>
                        <p>Brings assistance requests, volunteers, and activities together in one platform.</p>
                    </article>
                    <article class="benefit">
                        <h3>Organized Records</h3>
                        <p>Helps keep request details, attendance, and activity information organized.</p>
                    </article>
                    <article class="benefit">
                        <h3>Faster Communication</h3>
                        <p>Supports sharing announcements and updates through email notifications.</p>
                    </article>
                    <article class="benefit">
                        <h3>Convenient Attendance</h3>
                        <p>QR Code Attendance offers a practical way to record participation.</p>
                    </article>
                    <article class="benefit">
                        <h3>Community Participation</h3>
                        <p>Encourages residents and volunteers to take part in community initiatives.</p>
                    </article>
                    <article class="benefit">
                        <h3>Better Monitoring</h3>
                        <p>Helps administrators review activities and monitor community support records.</p>
                    </article>
                </div>
            </div>
        </section>

        <section class="cta">
            <div class="container">
                <h2>Be Part of a Community That Helps</h2>
                <p>Join Bayanihan Hub and take part in making community assistance and volunteer coordination more organized.</p>
                <div class="hero-buttons" style="justify-content:center;">
                    <a href="login.php" class="btn btn-light">LOGIN</a>
                    <a href="register.php" class="btn btn-green">REGISTER NOW</a>
                </div>
            </div>
        </section>

        <section class="section section-white" id="contact">
            <div class="container">
                <div class="section-heading">
                    <span class="section-kicker">Get in Touch</span>
                    <h2>Contact Information</h2>
                    <p>For questions or assistance about Bayanihan Hub, please contact the organization or administrator managing the system.</p>
                </div>
                <div class="contact-grid">
                    <div class="contact-item">
                        <h3>Organization</h3>
                        <p>Community Administration</p>
                    </div>
                    <div class="contact-item">
                        <h3>Office</h3>
                        <p>Contact your local community office</p>
                    </div>
                    <div class="contact-item">
                        <h3>Email Support</h3>
                        <p>Contact the system administrator</p>
                    </div>
                </div>
                <p class="contact-note">Official contact details may be provided by the organization managing Bayanihan Hub.</p>
            </div>
        </section>
    </main>

    <footer>
        <div class="container">
            <div class="footer-main">
                <div class="footer-brand">
                    <strong>Bayanihan Hub: Community Volunteer and Assistance Coordination System</strong>
                    <p>Connecting Volunteers, Strengthening Communities, Making Assistance Easier.</p>
                </div>
                <nav class="footer-links" aria-label="Footer navigation">
                    <a href="#home">Home</a>
                    <a href="#about">About</a>
                    <a href="#features">Features</a>
                    <a href="#contact">Contact</a>
                    <a href="login.php">Login</a>
                    <a href="register.php">Register</a>
                </nav>
            </div>
            <div class="copyright">
                © <?php echo date('Y'); ?> Bayanihan Hub. All Rights Reserved.
            </div>
        </div>
    </footer>
</div>

<script>
    const menuToggle = document.getElementById('menuToggle');
    const navContent = document.getElementById('navContent');

    menuToggle.addEventListener('click', function () {
        const isOpen = navContent.classList.toggle('open');
        menuToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        menuToggle.textContent = isOpen ? '×' : '☰';
    });

    document.querySelectorAll('.nav-links a').forEach(link => {
        link.addEventListener('click', () => {
            navContent.classList.remove('open');
            menuToggle.setAttribute('aria-expanded', 'false');
            menuToggle.textContent = '☰';
        });
    });
</script>
</body>
</html>
