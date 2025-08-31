<?php
session_start();
include 'DBconnect.php';

// Defaults and helpers
$errors = [];
$keyword = trim($_GET['q'] ?? '');
$category_id = isset($_GET['category_id']) && $_GET['category_id'] !== '' ? (int)$_GET['category_id'] : null;
$status = trim($_GET['status'] ?? '');
$type = trim($_GET['type'] ?? ''); // Anonymous | Identified
$date_from = trim($_GET['date_from'] ?? '');
$date_to = trim($_GET['date_to'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$page_size = (int)($_GET['page_size'] ?? 10);
if (!in_array($page_size, [10,20,50], true)) { $page_size = 10; }
$allowed_sort = ['Report_ID','Title','Category_Name','Date_Submitted','Status','Submission_type'];
$sort = $_GET['sort'] ?? 'Date_Submitted';
$order = strtolower($_GET['order'] ?? 'desc');
if (!in_array($sort, $allowed_sort, true)) $sort = 'Date_Submitted';
if (!in_array($order, ['asc','desc'], true)) $order = 'desc';

// Load categories (best-effort)
$categories = [];
$cat_error = null;
$catRes = $conn->query("SELECT Category_ID, Category_Name FROM Categories ORDER BY Category_Name");
if ($catRes) { while ($row = $catRes->fetch_assoc()) $categories[] = $row; }
else { $cat_error = 'Could not load categories: ' . $conn->error; }

// Build WHERE with prepared statements
$where = [];
$params = [];
$types = '';
if ($keyword !== '') { $where[] = "(r.Title LIKE ? OR r.Description LIKE ?)"; $kw = "%$keyword%"; $params[] = &$kw; $params[] = &$kw; $types .= 'ss'; }
if ($category_id !== null) { $where[] = "r.Category_ID = ?"; $params[] = &$category_id; $types .= 'i'; }
if ($status !== '') { $where[] = "r.Status = ?"; $params[] = &$status; $types .= 's'; }
if ($type !== '') { $where[] = "r.Submission_type = ?"; $params[] = &$type; $types .= 's'; }
if ($date_from !== '') { $where[] = "r.Date_Submitted >= ?"; $params[] = &$date_from; $types .= 's'; }
if ($date_to !== '') { $where[] = "r.Date_Submitted <= ?"; $params[] = &$date_to; $types .= 's'; }
$where_sql = empty($where) ? '1=1' : implode(' AND ', $where);

// EXPORT: current results CSV
if (isset($_GET['export']) && $_GET['export'] === 'all') {
    $sql = "SELECT r.Report_ID, r.Title, c.Category_Name, r.Date_Submitted, r.Status, r.Submission_type FROM Reports r LEFT JOIN Categories c ON r.Category_ID = c.Category_ID WHERE $where_sql ORDER BY $sort $order";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        if ($types !== '') { $stmt->bind_param($types, ...$params); }
        $stmt->execute();
        $res = $stmt->get_result();
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="reports_export.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Report_ID','Title','Category','Date_Submitted','Status','Submission_type']);
        while ($row = $res->fetch_assoc()) {
            fputcsv($out, [$row['Report_ID'],$row['Title'],$row['Category_Name'],$row['Date_Submitted'],$row['Status'],$row['Submission_type']]);
        }
        fclose($out);
        exit;
    } else { $errors[] = 'Export failed: ' . $conn->error; }
}

// EXPORT: selected IDs CSV (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'export_selected') {
    $ids = array_filter(array_map('intval', $_POST['selected'] ?? []));
    if (empty($ids)) { $errors[] = 'No reports selected for export.'; }
    else {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $types_sel = str_repeat('i', count($ids));
        $sql = "SELECT r.Report_ID, r.Title, c.Category_Name, r.Date_Submitted, r.Status, r.Submission_type FROM Reports r LEFT JOIN Categories c ON r.Category_ID = c.Category_ID WHERE r.Report_ID IN ($placeholders) ORDER BY r.Report_ID ASC";
        $stmt = $conn->prepare($sql);
        if ($stmt) {
            $stmt->bind_param($types_sel, ...$ids);
            $stmt->execute();
            $res = $stmt->get_result();
            header('Content-Type: text/csv');
            header('Content-Disposition: attachment; filename="reports_selected_export.csv"');
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Report_ID','Title','Category','Date_Submitted','Status','Submission_type']);
            while ($row = $res->fetch_assoc()) {
                fputcsv($out, [$row['Report_ID'],$row['Title'],$row['Category_Name'],$row['Date_Submitted'],$row['Status'],$row['Submission_type']]);
            }
            fclose($out);
            exit;
        } else { $errors[] = 'Export failed: ' . $conn->error; }
    }
}

// Count total
$total = 0;
$count_sql = "SELECT COUNT(*) AS cnt FROM Reports r LEFT JOIN Categories c ON r.Category_ID = c.Category_ID WHERE $where_sql";
$count_stmt = $conn->prepare($count_sql);
if ($count_stmt) {
    if ($types !== '') { $count_stmt->bind_param($types, ...$params); }
    $count_stmt->execute();
    $count_res = $count_stmt->get_result();
    $total = (int)($count_res->fetch_assoc()['cnt'] ?? 0);
}
$pages = max(1, (int)ceil($total / $page_size));
$offset = ($page - 1) * $page_size;

// Fetch page
$results = [];
$list_sql = "SELECT r.Report_ID, r.Title, c.Category_Name, r.Date_Submitted, r.Status, r.Submission_type FROM Reports r LEFT JOIN Categories c ON r.Category_ID = c.Category_ID WHERE $where_sql ORDER BY $sort $order LIMIT ? OFFSET ?";
$list_stmt = $conn->prepare($list_sql);
if ($list_stmt) {
    // bind dynamic + limit/offset
    if ($types !== '') {
        $bind_types = $types . 'ii';
        $params_with = $params; $limit = $page_size; $off = $offset; $params_with[] = &$limit; $params_with[] = &$off;
        $list_stmt->bind_param($bind_types, ...$params_with);
    } else {
        $limit = $page_size; $off = $offset; $list_stmt->bind_param('ii', $limit, $off);
    }
    $list_stmt->execute();
    $res = $list_stmt->get_result();
    while ($row = $res->fetch_assoc()) $results[] = $row;
} else { $errors[] = 'Query failed: ' . $conn->error; }

function h($s){return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');}
function build_query($overrides=[]) {
    $q = $_GET; foreach ($overrides as $k=>$v){ if ($v===null) unset($q[$k]); else $q[$k]=$v; }
    return http_build_query($q);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Report Search - Truth Uncovered</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;800&display=swap" rel="stylesheet">
<style>
*{margin:0;padding:0;box-sizing:border-box}body{font-family:'Inter',-apple-system,BlinkMacSystemFont,sans-serif;line-height:1.6;background:linear-gradient(135deg,#0f0f23 0%,#1a1a2e 25%,#16213e 50%,#0f3460 75%,#1e3a8a 100%);min-height:100vh;color:#e5e7eb}
.container{max-width:1200px;margin:0 auto;padding:1.5rem}
.header{display:flex;justify-content:space-between;align-items:center;margin-bottom:1rem}
.logo{font-weight:800;background:linear-gradient(135deg,#3b82f6,#8b5cf6);-webkit-background-clip:text;-webkit-text-fill-color:transparent;font-size:1.2rem}
.glass{background:rgba(255,255,255,.1);backdrop-filter:blur(15px);border:1px solid rgba(255,255,255,.15);border-radius:16px;padding:1rem;margin-bottom:1rem}
.section-title{color:#fff;font-weight:700;margin-bottom:.8rem}
.filters{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:.8rem}
.input,.select,.btn{width:100%;padding:.7rem;border-radius:12px;border:1px solid rgba(255,255,255,.2);background:rgba(255,255,255,.08);color:#fff;outline:none}
.btn{background:linear-gradient(135deg,#3b82f6,#8b5cf6);cursor:pointer;border:none;font-weight:600}
.btn.alt{background:rgba(255,255,255,.08)}
.table{width:100%;border-collapse:collapse}
th,td{text-align:left;padding:.7rem;border-bottom:1px solid rgba(255,255,255,.15)}
th a{color:#fff;text-decoration:none}
.badge{padding:.2rem .5rem;border-radius:8px;font-size:.75rem;border:1px solid rgba(255,255,255,.25)}
.pagination{display:flex;gap:.5rem;align-items:center;flex-wrap:wrap;margin-top:1rem}
.page-link{padding:.4rem .7rem;border-radius:8px;border:1px solid rgba(255,255,255,.25);text-decoration:none;color:#cbd5e1}
.page-link.active{background:linear-gradient(135deg,#3b82f6,#8b5cf6);color:#fff;border:none}
.toolbar{display:flex;gap:.6rem;flex-wrap:wrap;align-items:center}
.msg{padding:.8rem 1rem;border-radius:12px;margin-bottom:1rem}
.msg.error{background:rgba(239,68,68,.15);border:1px solid rgba(239,68,68,.3);color:#fee2e2}
.helper{font-size:.85rem;color:#cbd5e1}
.loading-overlay{position:fixed;inset:0;background:rgba(0,0,0,.3);display:none;align-items:center;justify-content:center;z-index:50}
.spinner{width:40px;height:40px;border-radius:50%;border:4px solid rgba(255,255,255,.2);border-top-color:#fff;animation:spin 1s linear infinite}
@keyframes spin{to{transform:rotate(360deg)}}
.select-all{display:flex;align-items:center;gap:.4rem}
</style>
</head>
<body>
<div class="loading-overlay" id="loading"><div class="spinner"></div></div>
<div class="container">
    <div class="header">
        <div class="logo">TRUTH UNCOVERED</div>
        <div class="helper">Report Search & Retrieval</div>
    </div>

    <div class="glass">
        <div class="section-title">🔎 Advanced Search</div>
        <?php if($cat_error): ?><div class="msg error"><?php echo h($cat_error); ?></div><?php endif; ?>
        <?php if(!empty($errors)): ?><div class="msg error"><?php echo h(implode(' ', $errors)); ?></div><?php endif; ?>
        <form method="get" id="filterForm">
            <div class="filters">
                <input class="input" type="text" name="q" placeholder="Keywords in title or description" value="<?php echo h($keyword); ?>">
                <select class="select" name="category_id">
                    <option value="">All Categories</option>
                    <?php foreach($categories as $c): ?>
                        <option value="<?php echo (int)$c['Category_ID']; ?>" <?php echo $category_id===(int)$c['Category_ID']?'selected':''; ?>><?php echo h($c['Category_Name']); ?></option>
                    <?php endforeach; ?>
                </select>
                <select class="select" name="status">
                    <option value="">Any Status</option>
                    <?php foreach(['Submitted','Under Review','Investigating','Action Taken','Resolved','Verified'] as $s): ?>
                        <option value="<?php echo h($s); ?>" <?php echo $status===$s?'selected':''; ?>><?php echo h($s); ?></option>
                    <?php endforeach; ?>
                </select>
                <select class="select" name="type">
                    <option value="">All Types</option>
                    <?php foreach(['Anonymous','Identified'] as $t): ?>
                        <option value="<?php echo h($t); ?>" <?php echo $type===$t?'selected':''; ?>><?php echo h($t); ?></option>
                    <?php endforeach; ?>
                </select>
                <input class="input" type="date" name="date_from" value="<?php echo h($date_from); ?>" title="From date">
                <input class="input" type="date" name="date_to" value="<?php echo h($date_to); ?>" title="To date">
                <select class="select" name="page_size">
                    <?php foreach([10,20,50] as $sz): ?>
                        <option value="<?php echo $sz; ?>" <?php echo $page_size===$sz?'selected':''; ?>>Show <?php echo $sz; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="toolbar" style="margin-top:.8rem;justify-content:space-between">
                <div style="display:flex;gap:.6rem;align-items:center">
                    <button type="submit" class="btn" onclick="showLoading()">Search</button>
                    <a class="btn alt" href="report_search.php" onclick="showLoading()">Reset</a>
                </div>
                <div style="display:flex;gap:.6rem">
                    <a class="btn alt" href="?<?php echo h(build_query(['export'=>'all'])); ?>" onclick="showLoading()">Export Current Results (CSV)</a>
                </div>
            </div>
        </form>
    </div>

    <div class="glass">
        <div class="section-title">📄 Results (<?php echo (int)$total; ?> found)</div>
        <form method="post" id="exportForm">
            <input type="hidden" name="action" value="export_selected">
            <div class="toolbar" style="margin-bottom:.6rem;justify-content:space-between">
                <label class="select-all"><input type="checkbox" id="selectAll"> <span>Select all on page</span></label>
                <button type="submit" class="btn" onclick="showLoading()">Export Selected</button>
            </div>
            <table class="table">
                <thead>
                    <tr>
                        <th></th>
                        <?php
                        $headers = [
                            'Report_ID' => 'ID',
                            'Title' => 'Title',
                            'Category_Name' => 'Category',
                            'Date_Submitted' => 'Date',
                            'Status' => 'Status',
                            'Submission_type' => 'Type',
                        ];
                        foreach ($headers as $col=>$label):
                            $new_order = ($sort===$col && $order==='asc') ? 'desc' : 'asc';
                            $q = build_query(['sort'=>$col,'order'=>$new_order,'page'=>1]);
                        ?>
                        <th><a href="?<?php echo h($q); ?>" onclick="showLoading()"><?php echo h($label); ?><?php if($sort===$col){ echo $order==='asc'?' ▲':' ▼'; } ?></a></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($results)): ?>
                        <tr><td colspan="7" class="helper">No reports match your criteria.</td></tr>
                    <?php else: foreach ($results as $r): ?>
                        <tr>
                            <td><input type="checkbox" name="selected[]" value="<?php echo (int)$r['Report_ID']; ?>"></td>
                            <td>#<?php echo (int)$r['Report_ID']; ?></td>
                            <td><?php echo h($r['Title']); ?></td>
                            <td><?php echo h($r['Category_Name'] ?? '—'); ?></td>
                            <td><?php echo h($r['Date_Submitted']); ?></td>
                            <td><span class="badge"><?php echo h($r['Status']); ?></span></td>
                            <td><?php echo h($r['Submission_type']); ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </form>

        <div class="pagination">
            <?php $prev = max(1,$page-1); $next = min($pages,$page+1); ?>
            <a class="page-link" href="?<?php echo h(build_query(['page'=>$prev])); ?>" onclick="showLoading()">« Prev</a>
            <?php for ($p=max(1,$page-2); $p<=min($pages,$page+2); $p++): ?>
                <a class="page-link <?php echo $p===$page?'active':''; ?>" href="?<?php echo h(build_query(['page'=>$p])); ?>" onclick="showLoading()"><?php echo $p; ?></a>
            <?php endfor; ?>
            <a class="page-link" href="?<?php echo h(build_query(['page'=>$next])); ?>" onclick="showLoading()">Next »</a>
            <span class="helper" style="margin-left:.5rem">Page <?php echo (int)$page; ?> of <?php echo (int)$pages; ?></span>
        </div>
    </div>
</div>
<script>
function showLoading(){document.getElementById('loading').style.display='flex'}
const form=document.getElementById('filterForm');form&&form.addEventListener('submit',showLoading);
const exportForm=document.getElementById('exportForm');exportForm&&exportForm.addEventListener('submit',showLoading);
const selectAll=document.getElementById('selectAll');if(selectAll){selectAll.addEventListener('change',()=>{document.querySelectorAll("input[name='selected[]']").forEach(cb=>cb.checked=selectAll.checked);});}
</script>
</body>
</html>