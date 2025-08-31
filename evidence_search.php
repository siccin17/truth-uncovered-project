<?php
session_start();
include 'DBconnect.php';

// Utilities
function h($s){return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');}
function build_query($overrides=[]) {
    $q = $_GET; foreach ($overrides as $k=>$v){ if ($v===null) unset($q[$k]); else $q[$k]=$v; }
    return http_build_query($q);
}

$errors = [];
if (!$conn || $conn->connect_error) {
    $errors[] = 'Database connection failed';
}

// Discover Evidence table and columns dynamically
$e_table = 'Evidence';
$cols = [];
$has_table = false;
$schema_sql = "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$e_table'";
if ($res = $conn->query($schema_sql)) {
    while ($r = $res->fetch_assoc()) { $cols[] = $r['COLUMN_NAME']; }
    $has_table = !empty($cols);
} else {
    $errors[] = 'Failed to inspect Evidence table: ' . $conn->error;
}

// Column mapping helpers
function first_present($choices, $cols){ foreach($choices as $c){ if(in_array($c, $cols, true)) return $c; } return null; }
$col_id          = first_present(['Evidence_ID','ID','id'], $cols);
$col_type        = first_present(['Type','Evidence_Type','type'], $cols);
$col_file        = first_present(['File_Link','File','File_URL','file_link','Path','FilePath'], $cols);
$col_watermark   = first_present(['Watermarked_Copy','Watermarked','Is_Watermarked','Watermark','Has_Watermark'], $cols);
$col_report_fk   = first_present(['Report_ID','ReportId','report_id'], $cols);
$col_uploaded_at = first_present(['Uploaded_At','Upload_Date','Date_Uploaded','Created_At','CreatedAt','Timestamp','Time_Stamp'], $cols);

// Basic requirements check
if ($has_table === false) {
    $errors[] = 'Evidence table does not exist in the current database.';
}
if (!$col_id)        { $errors[] = 'Could not identify Evidence primary key column.'; }
if (!$col_report_fk) { $errors[] = 'Could not identify Evidence->Report foreign key column.'; }

// Inputs
$keyword    = trim($_GET['q'] ?? '');
$type       = trim($_GET['type'] ?? '');
$report_id  = isset($_GET['report_id']) && $_GET['report_id']!=='' ? (int)$_GET['report_id'] : null;
$report_kw  = trim($_GET['report_q'] ?? '');
$wm         = trim($_GET['wm'] ?? ''); // '', 'yes', 'no'
$date_from  = trim($_GET['date_from'] ?? '');
$date_to    = trim($_GET['date_to'] ?? '');
$page       = max(1, (int)($_GET['page'] ?? 1));
$page_size  = (int)($_GET['page_size'] ?? 10); if(!in_array($page_size,[10,20,50],true)) $page_size=10;

// Sorting
$allowed_sort = array_values(array_filter([
    $col_uploaded_at ?: null,
    $col_id,
    $col_type ?: null,
    $col_report_fk,
    'r.Title', // report title
]));
$sort = $_GET['sort'] ?? ($col_uploaded_at ?: $col_id);
$order = strtolower($_GET['order'] ?? 'desc'); if(!in_array($order,['asc','desc'],true)) $order='desc';
if(!in_array($sort, $allowed_sort, true)) { $sort = $col_uploaded_at ?: $col_id; }

// Build WHERE with prepared statements
$where = [];$params=[];$types='';
if($keyword !== ''){
    $like = "%$keyword%";
    $or_parts = [];
    if($col_type) { $or_parts[] = "e.$col_type LIKE ?"; $params[] = &$like; $types.='s'; }
    if($col_file) { $or_parts[] = "e.$col_file LIKE ?"; $params[] = &$like; $types.='s'; }
    // Also search report title/description if available
    $or_parts[] = "r.Title LIKE ?";  $params[] = &$like; $types.='s';
    $or_parts[] = "r.Description LIKE ?"; $params[] = &$like; $types.='s';
    $where[] = '(' . implode(' OR ', $or_parts) . ')';
}
if($type !== '' && $col_type){ $where[] = "e.$col_type = ?"; $params[] = &$type; $types.='s'; }
if($report_id !== null){ $where[] = "e.$col_report_fk = ?"; $params[] = &$report_id; $types.='i'; }
if($report_kw !== ''){
    $rkw = "%$report_kw%"; $where[] = "(r.Title LIKE ? OR r.Description LIKE ?)"; $params[] = &$rkw; $params[] = &$rkw; $types.='ss';
}
if($wm === 'yes' && $col_watermark){ $where[] = "(e.$col_watermark IS NOT NULL AND e.$col_watermark <> '')"; }
if($wm === 'no'  && $col_watermark){ $where[] = "(e.$col_watermark IS NULL OR e.$col_watermark = '')"; }
if($col_uploaded_at && $date_from !== ''){ $where[] = "e.$col_uploaded_at >= ?"; $params[] = &$date_from; $types.='s'; }
if($col_uploaded_at && $date_to   !== ''){ $where[] = "e.$col_uploaded_at <= ?"; $params[] = &$date_to;   $types.='s'; }
$where_sql = empty($where) ? '1=1' : implode(' AND ', $where);

// Distinct types for filter (best-effort)
$types_list = [];
if($col_type) {
    $tres = $conn->query("SELECT DISTINCT $col_type AS t FROM $e_table WHERE $col_type IS NOT NULL AND $col_type<>'' ORDER BY t ASC LIMIT 200");
    if($tres){ while($r=$tres->fetch_assoc()){ $types_list[]=$r['t']; } }
}

// Count total
$total=0;
$count_sql = "SELECT COUNT(*) AS cnt FROM $e_table e LEFT JOIN Reports r ON e.$col_report_fk = r.Report_ID WHERE $where_sql";
$count_stmt = $conn->prepare($count_sql);
if($count_stmt){ if($types!==''){ $count_stmt->bind_param($types, ...$params);} $count_stmt->execute(); $rc = $count_stmt->get_result(); $total = (int)($rc->fetch_assoc()['cnt'] ?? 0); }
$pages = max(1,(int)ceil($total/$page_size)); $offset = ($page-1)*$page_size;

// Build SELECT list safely
$select_cols = [
    "e.$col_id AS Evidence_ID",
    "e.$col_report_fk AS Report_ID",
    "r.Title AS Report_Title",
    "r.Date_Submitted AS Report_Date",
    "r.Status AS Report_Status"
];
if($col_type)      $select_cols[] = "e.$col_type AS Evidence_Type";
if($col_file)      $select_cols[] = "e.$col_file AS File_Link";
if($col_watermark) $select_cols[] = "e.$col_watermark AS Watermarked_Copy";
if($col_uploaded_at)$select_cols[] = "e.$col_uploaded_at AS Uploaded_At";
$select_sql = 'SELECT ' . implode(',', $select_cols);

// Fetch page
$list_sql = "$select_sql FROM $e_table e LEFT JOIN Reports r ON e.$col_report_fk = r.Report_ID WHERE $where_sql ORDER BY $sort $order LIMIT ? OFFSET ?";
$list_stmt = $conn->prepare($list_sql);
$results=[];
if($list_stmt){
    if($types!==''){
        $bind_types = $types.'ii'; $params_with=$params; $limit=$page_size; $off=$offset; $params_with[]=&$limit; $params_with[]=&$off;
        $list_stmt->bind_param($bind_types, ...$params_with);
    } else {
        $limit=$page_size; $off=$offset; $list_stmt->bind_param('ii', $limit, $off);
    }
    $list_stmt->execute(); $rs=$list_stmt->get_result(); while($row=$rs->fetch_assoc()) $results[]=$row;
} else { $errors[] = 'Query failed: ' . $conn->error; }

// Build sort options display mapping
$sort_labels = [];
if($col_uploaded_at) $sort_labels[$col_uploaded_at] = 'Uploaded';
$sort_labels[$col_id] = 'Evidence ID';
if($col_type) $sort_labels[$col_type] = 'Type';
$sort_labels[$col_report_fk] = 'Report ID';
$sort_labels['r.Title'] = 'Report Title';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Evidence Search - Truth Uncovered</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;800&display=swap" rel="stylesheet">
<style>
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:'Inter',-apple-system,BlinkMacSystemFont,sans-serif;line-height:1.6;background:linear-gradient(135deg,#0f0f23 0%,#1a1a2e 25%,#16213e 50%,#0f3460 75%,#1e3a8a 100%);min-height:100vh;color:#e5e7eb}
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
.meta{font-size:.85rem;color:#cbd5e1}
.pagination{display:flex;gap:.5rem;align-items:center;flex-wrap:wrap;margin-top:1rem}
.page-link{padding:.4rem .7rem;border-radius:8px;border:1px solid rgba(255,255,255,.25);text-decoration:none;color:#cbd5e1}
.page-link.active{background:linear-gradient(135deg,#3b82f6,#8b5cf6);color:#fff;border:none}
.msg{padding:.8rem 1rem;border-radius:12px;margin-bottom:1rem}
.msg.error{background:rgba(239,68,68,.15);border:1px solid rgba(239,68,68,.3);color:#fee2e2}
.helper{font-size:.85rem;color:#cbd5e1}
.loading-overlay{position:fixed;inset:0;background:rgba(0,0,0,.3);display:none;align-items:center;justify-content:center;z-index:50}
.spinner{width:40px;height:40px;border-radius:50%;border:4px solid rgba(255,255,255,.2);border-top-color:#fff;animation:spin 1s linear infinite}
@keyframes spin{to{transform:rotate(360deg)}}
.card{background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.15);border-radius:12px;padding:1rem}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:1rem}
.link{color:#93c5fd;text-decoration:none}
.link:hover{text-decoration:underline}
</style>
</head>
<body>
<div class="loading-overlay" id="loading"><div class="spinner"></div></div>
<div class="container">
    <div class="header">
        <div>
            <div class="logo">TRUTH UNCOVERED</div>
            <div class="helper">Evidence Search & Retrieval</div>
        </div>
        <div class="helper"><a class="link" href="index.php">Dashboard</a> · <a class="link" href="report_search.php">Report Search</a></div>
    </div>

    <div class="glass">
        <div class="section-title">🔎 Advanced Evidence Search</div>
        <?php if(!empty($errors)): ?><div class="msg error"><?php echo h(implode(' ', $errors)); ?></div><?php endif; ?>
        <form method="get" id="filterForm">
            <div class="filters">
                <input class="input" type="text" name="q" placeholder="Keywords (type, file link, report)" value="<?php echo h($keyword); ?>" aria-label="Keyword search">
                <?php if($col_type): ?>
                    <select class="select" name="type" aria-label="Evidence type">
                        <option value="">All Types</option>
                        <?php foreach($types_list as $t): ?>
                            <option value="<?php echo h($t); ?>" <?php echo $type===$t?'selected':''; ?>><?php echo h($t); ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
                <input class="input" type="number" name="report_id" placeholder="Report ID" value="<?php echo h($report_id); ?>" aria-label="Report ID">
                <input class="input" type="text" name="report_q" placeholder="Report title/desc" value="<?php echo h($report_kw); ?>" aria-label="Report keyword">
                <?php if($col_watermark): ?>
                    <select class="select" name="wm" aria-label="Watermarked copy">
                        <option value="">Watermarked (any)</option>
                        <option value="yes" <?php echo $wm==='yes'?'selected':''; ?>>Has watermarked copy</option>
                        <option value="no"  <?php echo $wm==='no'?'selected':''; ?>>No watermarked copy</option>
                    </select>
                <?php endif; ?>
                <?php if($col_uploaded_at): ?>
                    <input class="input" type="date" name="date_from" value="<?php echo h($date_from); ?>" aria-label="Uploaded from">
                    <input class="input" type="date" name="date_to" value="<?php echo h($date_to); ?>" aria-label="Uploaded to">
                <?php endif; ?>
                <select class="select" name="page_size" aria-label="Items per page">
                    <?php foreach([10,20,50] as $sz): ?>
                        <option value="<?php echo $sz; ?>" <?php echo $page_size===$sz?'selected':''; ?>>Show <?php echo $sz; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="grid" style="margin-top:.8rem">
                <div style="display:flex;gap:.6rem;align-items:center">
                    <button type="submit" class="btn" onclick="showLoading()">Search</button>
                    <a class="btn alt" href="evidence_search.php" onclick="showLoading()" role="button">Reset</a>
                </div>
                <div style="display:flex;gap:.6rem;align-items:center;justify-content:flex-end">
                    <label class="helper" for="sort">Sort by:</label>
                    <select class="select" id="sort" name="sort">
                        <?php foreach($sort_labels as $sk=>$label): ?>
                            <option value="<?php echo h($sk); ?>" <?php echo $sort===$sk?'selected':''; ?>><?php echo h($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select class="select" name="order">
                        <option value="desc" <?php echo $order==='desc'?'selected':''; ?>>Desc</option>
                        <option value="asc"  <?php echo $order==='asc'?'selected':''; ?>>Asc</option>
                    </select>
                </div>
            </div>
        </form>
    </div>

    <div class="glass">
        <div class="section-title">📄 Results (<?php echo (int)$total; ?> found)</div>
        <?php if (empty($results)): ?>
            <div class="card helper">No evidence items match your criteria.</div>
        <?php else: ?>
            <table class="table" role="table">
                <thead>
                    <tr>
                        <th>Evidence</th>
                        <th>Details</th>
                        <th>Report</th>
                        <th>Meta</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach($results as $row): ?>
                    <tr>
                        <td>
                            <div style="font-weight:600;color:#fff;">#<?php echo (int)$row['Evidence_ID']; ?></div>
                            <?php if(isset($row['Evidence_Type'])): ?>
                                <div class="badge" style="margin-top:.25rem;display:inline-block;"><?php echo h($row['Evidence_Type']); ?></div>
                            <?php endif; ?>
                            <?php if(isset($row['Uploaded_At'])): ?>
                                <div class="meta" style="margin-top:.25rem;">Uploaded: <?php echo h($row['Uploaded_At']); ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if(isset($row['File_Link']) && $row['File_Link']!==''): ?>
                                <?php $fl = (string)$row['File_Link']; $is_url = preg_match('/^https?:\/\//i',$fl); ?>
                                <div>File: <?php if($is_url): ?><a class="link" href="<?php echo h($fl); ?>" target="_blank" rel="noopener noreferrer"><?php echo h($fl); ?></a><?php else: echo h($fl); endif; ?></div>
                            <?php else: ?>
                                <div class="meta">No file link provided</div>
                            <?php endif; ?>
                            <?php if(isset($row['Watermarked_Copy'])): ?>
                                <?php $wmv = (string)$row['Watermarked_Copy']; ?>
                                <div style="margin-top:.25rem;">
                                    <span class="badge" style="border-color: rgba(34,197,94,.4);color:#bbf7d0;background:rgba(34,197,94,.15);">
                                        <?php echo ($wmv!=='' && $wmv!==null) ? 'Watermarked Available' : 'No Watermarked Copy'; ?>
                                    </span>
                                    <?php if($wmv!==''): ?>
                                        <div class="meta" style="margin-top:.25rem;">WM: <?php if(preg_match('/^https?:\/\//i',$wmv)): ?><a class="link" href="<?php echo h($wmv); ?>" target="_blank" rel="noopener noreferrer"><?php echo h($wmv); ?></a><?php else: echo h($wmv); endif; ?></div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="meta">Report ID: <strong style="color:#fff;">#<?php echo (int)$row['Report_ID']; ?></strong></div>
                            <div style="color:#e5e7eb;">Title: <?php echo isset($row['Report_Title']) && $row['Report_Title']!==null ? h($row['Report_Title']) : '—'; ?></div>
                            <div class="meta">Status: <?php echo isset($row['Report_Status']) && $row['Report_Status']!==null ? h($row['Report_Status']) : '—'; ?></div>
                        </td>
                        <td>
                            <div class="meta">Date: <?php echo isset($row['Report_Date']) && $row['Report_Date']!==null ? h($row['Report_Date']) : '—'; ?></div>
                            <div class="meta">Sorted by: <?php echo h($sort_labels[$sort] ?? ''); ?> (<?php echo h(strtoupper($order)); ?>)</div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <div class="pagination">
                <?php $prev = max(1,$page-1); $next = min($pages,$page+1); ?>
                <a class="page-link" href="?<?php echo h(build_query(['page'=>$prev])); ?>" onclick="showLoading()" aria-label="Previous page">« Prev</a>
                <?php for ($p=max(1,$page-2); $p<=min($pages,$page+2); $p++): ?>
                    <a class="page-link <?php echo $p===$page?'active':''; ?>" href="?<?php echo h(build_query(['page'=>$p])); ?>" onclick="showLoading()" aria-label="Page <?php echo (int)$p; ?>"><?php echo $p; ?></a>
                <?php endfor; ?>
                <a class="page-link" href="?<?php echo h(build_query(['page'=>$next])); ?>" onclick="showLoading()" aria-label="Next page">Next »</a>
                <span class="helper" style="margin-left:.5rem">Page <?php echo (int)$page; ?> of <?php echo (int)$pages; ?></span>
            </div>
        <?php endif; ?>
    </div>
</div>
<script>
function showLoading(){document.getElementById('loading').style.display='flex'}
const form=document.getElementById('filterForm');form&&form.addEventListener('submit',showLoading);
</script>
</body>
</html>