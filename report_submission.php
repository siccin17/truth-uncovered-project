<?php
session_start();
include 'DBconnect.php';

// Ensure mysqli doesn't throw fatal exceptions for missing tables; we'll catch and handle
mysqli_report(MYSQLI_REPORT_OFF);

// Helper: create Categories table if missing and seed defaults
if (!function_exists('ensureCategories')) {
    function ensureCategories(mysqli $conn): void {
        $conn->query("CREATE TABLE IF NOT EXISTS Categories (
            Category_ID INT AUTO_INCREMENT PRIMARY KEY,
            Category_Name VARCHAR(100) NOT NULL UNIQUE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
        $defaults = ['Corruption','Harassment','Safety Hazard','Fraud','Misconduct','Environmental'];
        foreach ($defaults as $name) {
            $stmt = $conn->prepare("INSERT IGNORE INTO Categories (Category_Name) VALUES (?)");
            if ($stmt) { $stmt->bind_param('s', $name); $stmt->execute(); $stmt->close(); }
        }
    }
}

// Attempt to fetch categories from DB (fallback handled gracefully)
$categories = [];
$cat_error = null;
if ($conn) {
// Reports table already exists in database
    $catSql = "SELECT Category_ID, Category_Name FROM Categories ORDER BY Category_Name";
    try {
        $res = $conn->query($catSql);
        if ($res) {
            while ($row = $res->fetch_assoc()) { $categories[] = $row; }
        }
        if (empty($categories)) { // table may exist but be empty; ensure defaults
            ensureCategories($conn);
            $res2 = $conn->query($catSql);
            if ($res2) { while ($r = $res2->fetch_assoc()) { $categories[] = $r; } }
        }
    } catch (Throwable $e) {
        // Create and seed then retry once
        $cat_error = $e->getMessage();
        ensureCategories($conn);
        $res = $conn->query($catSql);
        if ($res) { while ($row = $res->fetch_assoc()) { $categories[] = $row; } }
    }
}

$insert_result = null; // 'success' on success
$error = null;
$inserted_report = null;
$recent = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Collect inputs
    $title             = trim($_POST['title'] ?? '');
    $description       = trim($_POST['description'] ?? '');
    $category_id       = isset($_POST['category_id']) && $_POST['category_id'] !== '' ? (int)$_POST['category_id'] : null;
    $incident_address  = trim($_POST['incident_address'] ?? '');
    // Update input collection with isset
    $incident_date     = isset($_POST['incident_date']) && $_POST['incident_date'] !== '' ? $_POST['incident_date'] : null;
    $incident_time     = isset($_POST['incident_time']) && $_POST['incident_time'] !== '' ? $_POST['incident_time'] : null;
    $latitude          = isset($_POST['incident_latitude']) && $_POST['incident_latitude'] !== '' ? (float)$_POST['incident_latitude'] : null;
    $longitude         = isset($_POST['incident_longitude']) && $_POST['incident_longitude'] !== '' ? (float)$_POST['incident_longitude'] : null;
    $anonymous         = isset($_POST['anonymous']) ? 1 : 0;
    $user_id           = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;

    $submission_type   = $anonymous ? 'Anonymous' : 'Identified';
    $date_submitted    = date('Y-m-d');
    $time_stamp_date   = date('Y-m-d');
    $time_stamp_time   = date('H:i:s');
    $status            = 'Submitted';

    // Basic validation
    $errors = [];
    if (empty($category_id)) {
        $errors[] = 'Category is required.';
    } else {
        // Validate category exists
        $cat_check = $conn->prepare("SELECT Category_ID FROM Categories WHERE Category_ID = ?");
        if ($cat_check) {
            $cat_check->bind_param('i', $category_id);
            $cat_check->execute();
            if ($cat_check->get_result()->num_rows === 0) {
                $errors[] = 'Invalid category selected.';
            }
            $cat_check->close();
        } else {
            $errors[] = 'Failed to validate category: ' . $conn->error;
        }
    }
    if (empty($title)) {
        $errors[] = 'Title is required.';
    } elseif (strlen($title) > 255) {
        $errors[] = 'Title must not exceed 255 characters.';
    }
    if (empty($description)) {
        $errors[] = 'Description is required.';
    } elseif (strlen($description) > 5000) {
        $errors[] = 'Description must not exceed 5000 characters.';
    }
    if (!empty($incident_address) && strlen($incident_address) > 255) {
        $errors[] = 'Incident address must not exceed 255 characters.';
    }
    if ($latitude !== null && ($latitude < -90 || $latitude > 90)) {
        $errors[] = 'Latitude must be between -90 and 90.';
    }
    if ($longitude !== null && ($longitude < -180 || $longitude > 180)) {
        $errors[] = 'Longitude must be between -180 and 180.';
    }
    // Add more as needed

    if (!empty($errors)) {
        $error = implode(' ', $errors);
    } else {
        // Proceed with insertion
        $sql = "INSERT INTO Reports (Protection_ID, User_ID, Category_ID, Title, Submission_type, Date_Submitted, Status, Description, Incident_Longitude, Incident_Latitude, Time_Stamp_Date, Time_Stamp_Time, Anonymous_Mode, Incident_Date, Incident_Time, Incident_Address)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $conn->prepare($sql);
        if ($stmt) {
            $protection_id = null; // optional for now
            // iiisssssddssisss => 16 params
            $stmt->bind_param(
                'iiisssssddssisss',
                $protection_id,     // i
                $user_id,           // i
                $category_id,       // i
                $title,             // s
                $submission_type,   // s
                $date_submitted,    // s
                $status,            // s
                $description,       // s
                $longitude,         // d
                $latitude,          // d
                $time_stamp_date,   // s
                $time_stamp_time,   // s
                $anonymous,         // i
                $incident_date,     // s
                $incident_time,     // s
                $incident_address   // s
            );
    
            if ($stmt->execute()) {
                $new_id = $conn->insert_id;
                // Redirect to prevent form resubmission on refresh
                header('Location: ' . $_SERVER['PHP_SELF'] . '?success=1&id=' . $new_id);
                exit();
            } else {
                $error = 'Failed to save report: ' . $stmt->error;
            }
            $stmt->close();
        } else {
            $error = 'Failed to prepare statement: ' . $conn->error;
        }
    }
}

// Handle success redirect
$insert_result = '';
$inserted_report = null;
if (isset($_GET['success']) && $_GET['success'] == '1' && isset($_GET['id'])) {
    $insert_result = 'success';
    $report_id = (int)$_GET['id'];
    // Fetch inserted row for display
    $qry = $conn->prepare("SELECT r.*, c.Category_Name FROM Reports r LEFT JOIN Categories c ON r.Category_ID = c.Category_ID WHERE r.Report_ID = ?");
    if ($qry) {
        $qry->bind_param('i', $report_id);
        $qry->execute();
        $res = $qry->get_result();
        $inserted_report = $res ? $res->fetch_assoc() : null;
        $qry->close();
    }
}

// Recent reports filters (GET)
$recent_q = trim($_GET['recent_q'] ?? '');
$recent_status = trim($_GET['recent_status'] ?? '');
$recent_limit = (int)($_GET['recent_limit'] ?? 5);
if (!in_array($recent_limit, [5,10,20], true)) { $recent_limit = 5; }

// Recent reports query with optional filters
$where = [];
$params = [];
$types = '';
if ($recent_q !== '') { $kw = "%$recent_q%"; $where[] = "(Title LIKE ? OR Description LIKE ?)"; $params[] = &$kw; $params[] = &$kw; $types .= 'ss'; }
if ($recent_status !== '') { $where[] = "Status = ?"; $params[] = &$recent_status; $types .= 's'; }
$recent_where_sql = empty($where) ? '1=1' : implode(' AND ', $where);

$recentSql = "SELECT Report_ID, Title, Date_Submitted, Status FROM Reports WHERE $recent_where_sql ORDER BY Report_ID DESC LIMIT $recent_limit";
if ($types !== '') {
    if ($stmt = $conn->prepare($recentSql)) {
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        if ($res2 = $stmt->get_result()) { while ($row = $res2->fetch_assoc()) $recent[] = $row; }
        $stmt->close();
    }
} else {
    if ($res2 = $conn->query($recentSql)) { while ($row = $res2->fetch_assoc()) $recent[] = $row; }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Submit Report - Truth Uncovered</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;800&display=swap" rel="stylesheet">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            line-height: 1.6;
            color: #1a1a1a;
            background: linear-gradient(135deg, #0f0f23 0%, #1a1a2e 25%, #16213e 50%, #0f3460 75%, #1e3a8a 100%);
            min-height: 100vh;
            overflow-x: hidden;
        }
        .bg-animation { position: fixed; top:0; left:0; width:100%; height:100%; pointer-events:none; z-index:-1; }
        .floating-orb { position:absolute; border-radius:50%; background:linear-gradient(45deg, rgba(59,130,246,0.1), rgba(147,51,234,0.1)); animation: float 6s ease-in-out infinite; }
        .orb1 { width: 300px; height: 300px; top: 10%; left: 80%; animation-delay: 0s; }
        .orb2 { width: 200px; height: 200px; top: 70%; left: 10%; animation-delay: 2s; }
        .orb3 { width: 150px; height: 150px; top: 30%; left: 20%; animation-delay: 4s; }
        @keyframes float {
            0%, 100% { transform: translate(0,0) rotate(0deg); }
            33% { transform: translate(30px, -30px) rotate(120deg); }
            66% { transform: translate(-20px, 20px) rotate(240deg); }
        }
        header {
            background: rgba(255, 255, 255, 0.05);
            backdrop-filter: blur(20px);
            border-bottom: 1px solid rgba(255, 255, 255, 0.1);
            position: sticky; top: 0; z-index: 100;
        }
        nav { display:flex; justify-content:space-between; align-items:center; padding:1rem 1.2rem; }
        .logo { font-size: 1.4rem; font-weight: 800; background: linear-gradient(135deg, #3b82f6, #8b5cf6); -webkit-background-clip:text; -webkit-text-fill-color:transparent; background-clip:text; }
        .container { max-width: 1100px; margin: 0 auto; padding: 1.2rem; }
        .glass-widget {
            background: rgba(255, 255, 255, 0.1);
            backdrop-filter: blur(15px);
            border: 1px solid rgba(255, 255, 255, 0.15);
            border-radius: 16px;
            padding: 1.5rem;
            margin: 1.2rem 0;
            color: #e2e8f0;
        }
        .widget-title { color: #ffffff; margin-bottom: 1rem; font-weight: 700; font-size: 1.3rem; }
        .form-group { margin-bottom: 1rem; }
        .form-label { display:block; margin-bottom: 0.5rem; color:#e2e8f0; font-weight:600; }
        .form-input, .form-select, .form-textarea {
            width: 100%; padding: 0.9rem; border-radius: 12px; border: 1px solid rgba(255,255,255,0.2);
            background: rgba(255,255,255,0.1); color: #fff; outline: none;
        }
        .form-input::placeholder, .form-textarea::placeholder { color: #cbd5e1; }
        .form-textarea { resize: vertical; }
        .row { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem; }
        .primary-button {
            padding: 0.9rem 1.2rem; background: linear-gradient(135deg, #3b82f6, #8b5cf6);
            color: #fff; border: none; border-radius: 12px; cursor: pointer; font-weight: 600;
        }
        .muted { color: #94a3b8; font-size: 0.9rem; }
        .success { background: rgba(16,185,129,0.15); border: 1px solid rgba(16,185,129,0.3); color:#ecfdf5; padding: 0.8rem 1rem; border-radius: 12px; margin-bottom: 1rem; }
        .error { background: rgba(239,68,68,0.15); border: 1px solid rgba(239,68,68,0.3); color:#fee2e2; padding: 0.8rem 1rem; border-radius: 12px; margin-bottom: 1rem; }
        table { width: 100%; border-collapse: collapse; }
        th, td { text-align:left; padding: 0.6rem; border-bottom: 1px solid rgba(255,255,255,0.15); color:#e5e7eb; }
        th { color:#fff; }
        .helper { font-size: 0.85rem; color:#cbd5e1; margin-top: 0.3rem; }
        .subtle-card { background: rgba(255,255,255,0.08); border:1px solid rgba(255,255,255,0.15); border-radius: 12px; padding: 1rem; }
    </style>
</head>
<body>
    <div class="bg-animation">
        <div class="floating-orb orb1"></div>
        <div class="floating-orb orb2"></div>
        <div class="floating-orb orb3"></div>
    </div>

    <header>
        <nav class="container">
            <div class="logo">TRUTH UNCOVERED</div>
            <div style="color:#cbd5e1; font-size:0.95rem;">
                <?php if (isset($_SESSION['username'])): ?>
                    Welcome, <strong style="color:#fff;"><?= htmlspecialchars($_SESSION['username']) ?></strong>
                <?php elseif (isset($_SESSION['email'])): ?>
                    Logged in as <strong style="color:#fff;"><?= htmlspecialchars($_SESSION['email']) ?></strong>
                <?php else: ?>
                    <a href="login.php" style="color:#93c5fd; text-decoration:none;">Login</a>
                <?php endif; ?>
                &nbsp;|&nbsp; <a href="index.php" style="color:#a78bfa; text-decoration:none;">Dashboard</a>
            </div>
        </nav>
    </header>

    <main class="container">
        <section class="glass-widget">
            <h3 class="widget-title">📝 Submit a New Report</h3>
            <p class="muted" style="margin-bottom: 1rem;">Provide as much detail as possible. Evidence upload is optional at this stage.</p>

            <?php if ($insert_result === 'success'): ?>
                <div class="success">✅ Report submitted successfully! See the saved details below.</div>
            <?php elseif (!empty($error)): ?>
                <div class="error"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <form method="post" enctype="multipart/form-data">
                <div class="row">
                    <div class="form-group">
                        <label class="form-label" for="category_id">Report Category</label>
                        <select id="category_id" name="category_id" class="form-select" required>
                            <option value="">Select a category...</option>
                            <?php foreach ($categories as $c): ?>
                                <option value="<?= (int)$c['Category_ID'] ?>" <?= !empty($error) && isset($category_id) && $category_id == (int)$c['Category_ID'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($c['Category_Name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($cat_error && empty($categories)): ?>
                            <div class="helper">Note: Could not load categories (<?= htmlspecialchars($cat_error) ?>). Ensure Categories table exists.</div>
                        <?php endif; ?>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="title">Report Title</label>
                        <input id="title" name="title" type="text" class="form-input" placeholder="Brief summary (max 255 chars)" maxlength="255" required value="<?= !empty($error) ? htmlspecialchars($_POST['title'] ?? '') : '' ?>" />
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="description">Detailed Description</label>
                    <textarea id="description" name="description" class="form-textarea" rows="6" placeholder="Describe what happened, when and where..." required><?= !empty($error) ? htmlspecialchars($_POST['description'] ?? '') : '' ?></textarea>
                </div>

                <div class="row">
                    <div class="form-group">
                        <label class="form-label" for="incident_address">Incident Address</label>
                        <input id="incident_address" name="incident_address" type="text" class="form-input" placeholder="City, District, specific location" value="<?= !empty($error) ? htmlspecialchars($_POST['incident_address'] ?? '') : '' ?>" />
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="incident_date">Incident Date</label>
                        <input id="incident_date" name="incident_date" type="date" class="form-input" value="<?= !empty($error) ? htmlspecialchars($_POST['incident_date'] ?? '') : '' ?>" />
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="incident_time">Incident Time</label>
                        <input id="incident_time" name="incident_time" type="time" class="form-input" value="<?= !empty($error) ? htmlspecialchars($_POST['incident_time'] ?? '') : '' ?>" />
                    </div>
                </div>
                <div class="row">
                    <div class="form-group">
                        <label class="form-label" for="incident_latitude">Incident Latitude</label>
                        <input id="incident_latitude" name="incident_latitude" type="number" step="0.000001" class="form-input" placeholder="e.g., 23.8103" value="<?= !empty($error) ? htmlspecialchars($_POST['incident_latitude'] ?? '') : '' ?>" />
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="incident_longitude">Incident Longitude</label>
                        <input id="incident_longitude" name="incident_longitude" type="number" step="0.000001" class="form-input" placeholder="e.g., 90.4125" value="<?= !empty($error) ? htmlspecialchars($_POST['incident_longitude'] ?? '') : '' ?>" />
                        <div class="helper"><a href="#" onclick="useMyLocation(event)" style="color:#93c5fd; text-decoration:none;">Use my current location</a></div>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label"><input type="checkbox" name="anonymous" <?= !empty($error) && isset($_POST['anonymous']) ? 'checked' : '' ?> /> Submit anonymously</label>
                </div>

                <div class="glass-widget subtle-card" style="margin: 1rem 0;">
                    <div style="display:flex; justify-content:space-between; align-items:center; gap:1rem; flex-wrap:wrap;">
                        <div>
                            <div style="color:#fff; font-weight:600;">📁 Optional Evidence Upload</div>
                            <div class="helper">You can attach files later from the dashboard. This upload is optional and currently non-functional.</div>
                        </div>
                        <input type="file" name="evidence[]" multiple style="color:#cbd5e1;" />
                    </div>
                </div>

                <button type="submit" class="primary-button">🚀 Submit Report Securely</button>
            </form>
        </section>

        <?php if ($insert_result === 'success' && $inserted_report): ?>
            <section class="glass-widget">
                <h3 class="widget-title">✅ Report submitted successfully! See the saved details below.</h3>
                <div class="subtle-card">
                    <div><strong>Report ID:</strong> <?= (int)$inserted_report['Report_ID'] ?></div>
                    <div><strong>Title:</strong> <?= htmlspecialchars($inserted_report['Title']) ?></div>
                    <div><strong>Category:</strong> <?= htmlspecialchars($inserted_report['Category_Name'] ?? ('#'.(int)$inserted_report['Category_ID'])) ?></div>
                    <div><strong>Date Submitted:</strong> <?= htmlspecialchars($inserted_report['Date_Submitted']) ?> at <?= htmlspecialchars($inserted_report['Time_Stamp_Time']) ?></div>
                    <div><strong>Status:</strong> <?= htmlspecialchars($inserted_report['Status']) ?></div>
                    <div style="margin-top:0.5rem;"><strong>Description:</strong><br><?= nl2br(htmlspecialchars($inserted_report['Description'])) ?></div>
                </div>
                <div style="margin-top: 1rem; padding: 1rem; background: rgba(34, 197, 94, 0.1); border: 1px solid rgba(34, 197, 94, 0.3); border-radius: 8px; color: #22c55e;">
                    <strong>✨ Form Reset:</strong> The form has been cleared and is ready for a new submission. You can safely refresh this page without any duplicate submission warnings.
                </div>
            </section>
        <?php endif; ?>

        <section class="glass-widget">
            <h3 class="widget-title">🧪 Recent Reports</h3>
            <form method="get" class="subtle-card" style="margin-bottom: 1rem;">
                <div class="row">
                    <div class="form-group">
                        <label class="form-label" for="recent_q">Filter by Title/Description</label>
                        <input id="recent_q" name="recent_q" type="text" class="form-input" placeholder="e.g., corruption" value="<?= htmlspecialchars($recent_q) ?>" />
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="recent_status">Status</label>
                        <select id="recent_status" name="recent_status" class="form-select">
                            <?php $statuses = ['', 'Submitted','Under Review','Investigating','Action Taken','Resolved','Verified']; ?>
                            <?php foreach ($statuses as $s): ?>
                                <option value="<?= htmlspecialchars($s) ?>" <?= $recent_status === $s ? 'selected' : '' ?>><?= $s === '' ? 'Any Status' : htmlspecialchars($s) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="recent_limit">Show</label>
                        <select id="recent_limit" name="recent_limit" class="form-select">
                            <?php foreach ([5,10,20] as $opt): ?>
                                <option value="<?= $opt ?>" <?= $recent_limit === $opt ? 'selected' : '' ?>><?= $opt ?> items</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div style="display:flex; gap:.6rem; margin-top:.8rem;">
                    <button type="submit" class="primary-button">Apply Filters</button>
                    <a href="report_submission.php" class="primary-button" style="background: rgba(255,255,255,0.12); text-decoration:none;">Reset</a>
                </div>
            </form>
            <?php if (!empty($recent)): ?>
                <div class="subtle-card" style="overflow-x:auto;">
                    <table>
                        <thead>
                            <tr><th>ID</th><th>Title</th><th>Date</th><th>Status</th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($recent as $r): ?>
                            <tr>
                                <td>#<?= (int)$r['Report_ID'] ?></td>
                                <td><?= htmlspecialchars($r['Title']) ?></td>
                                <td><?= htmlspecialchars($r['Date_Submitted']) ?></td>
                                <td><?= htmlspecialchars($r['Status']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="muted">No reports found.</div>
            <?php endif; ?>
        </section>
    </main>

    <script>
        function useMyLocation(e) {
            e.preventDefault();
            if (!navigator.geolocation) {
                alert('Geolocation is not supported by your browser');
                return;
            }
            navigator.geolocation.getCurrentPosition(function(pos) {
                document.getElementById('incident_latitude').value = pos.coords.latitude.toFixed(6);
                document.getElementById('incident_longitude').value = pos.coords.longitude.toFixed(6);
            }, function(err) {
                alert('Could not get location: ' + err.message);
            });
        }
    </script>

</html>