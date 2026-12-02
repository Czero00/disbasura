<?php
require_once __DIR__ . '/../middleware/admin_auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/base_admin.php';
$db = get_db();
$disputeHasResolution = (bool)$db->query("SHOW COLUMNS FROM disputes LIKE 'resolution'")->fetch();
$disputeVerdictQuery = $disputeHasResolution
    ? "SELECT COALESCE(NULLIF(resolution,''),'Pending review') AS verdict,COUNT(*) AS count FROM disputes GROUP BY verdict ORDER BY count DESC"
    : "SELECT CASE WHEN status='pending' THEN 'Pending review' ELSE CONCAT(UPPER(LEFT(status,1)),SUBSTRING(status,2),' (verdict unavailable)') END AS verdict,COUNT(*) AS count FROM disputes GROUP BY status ORDER BY count DESC";
$data = [
    'total_schedules'    => $db->query("SELECT COUNT(*) FROM schedules")->fetchColumn(),
    'total_requests'     => $db->query("SELECT COUNT(*) FROM requests")->fetchColumn(),
    'total_collectors'   => $db->query("SELECT COUNT(*) FROM collectors")->fetchColumn(),
    'total_residents'    => $db->query("SELECT COUNT(*) FROM users WHERE role IN ('resident','leader')")->fetchColumn(),
    'schedules_by_sitio' => $db->query("SELECT sitio,COUNT(*) as count FROM schedules GROUP BY sitio")->fetchAll(),
    'requests_by_status' => $db->query("SELECT status,COUNT(*) as count FROM requests GROUP BY status")->fetchAll(),
    'waste_distribution' => $db->query("SELECT waste_type,COUNT(*) as count FROM schedules GROUP BY waste_type")->fetchAll(),
    'dispute_total'      => $db->query("SELECT COUNT(*) FROM disputes")->fetchColumn(),
    'dispute_by_status'  => $db->query("SELECT status,COUNT(*) AS count FROM disputes GROUP BY status ORDER BY status")->fetchAll(),
    'dispute_by_sitio'   => $db->query("SELECT s.sitio,COUNT(d.id) AS total, SUM(d.status='pending') AS pending, SUM(d.status='resolved') AS resolved, SUM(d.status='rejected') AS rejected FROM disputes d JOIN schedules s ON s.id=d.schedule_id GROUP BY s.sitio ORDER BY total DESC, s.sitio")->fetchAll(),
    'dispute_by_verdict' => $db->query($disputeVerdictQuery)->fetchAll(),
];
$unread = get_unread_admin_count($_SESSION['admin_id']);
render_admin_header('reports',$unread,'Reports — DisBasura Admin');
?>
<div class="page-header"><h1>System Reports</h1><p>Overview of system statistics</p></div>
<div class="stats-grid">
  <div class="stat-card"><div class="stat-icon green"><svg fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg></div><div><div class="stat-val"><?= $data['total_schedules'] ?></div><div class="stat-label">Total Schedules</div></div></div>
  <div class="stat-card"><div class="stat-icon orange"><svg fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 4H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-3"/><path d="M8 2v4M16 2v4M3 10h9M15 13l5-5 2 2-5 5-3 1z"/></svg></div><div><div class="stat-val"><?= $data['total_requests'] ?></div><div class="stat-label">Total Requests</div></div></div>
  <div class="stat-card"><div class="stat-icon blue"><svg fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 7h11v11H3zM14 10h4l3 4v4h-7z"/><circle cx="7.5" cy="19" r="2"/><circle cx="18" cy="19" r="2"/></svg></div><div><div class="stat-val"><?= $data['total_collectors'] ?></div><div class="stat-label">Collectors</div></div></div>
  <div class="stat-card"><div class="stat-icon teal"><svg fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M20 8v6m3-3h-6"/></svg></div><div><div class="stat-val"><?= $data['total_residents'] ?></div><div class="stat-label">Residents</div></div></div>
</div>
<div class="two-col" style="margin-top:1.5rem">
  <div class="panel"><div class="panel-header"><h3>Schedules by Sitio</h3></div>
    <?php foreach($data['schedules_by_sitio'] as $r): ?>
    <div class="request-item"><div class="request-item-info"><strong><?= htmlspecialchars($r['sitio']) ?></strong></div><span class="badge scheduled"><?= $r['count'] ?></span></div>
    <?php endforeach; ?>
  </div>
  <div class="panel"><div class="panel-header"><h3>Requests by Status</h3></div>
    <?php foreach($data['requests_by_status'] as $r): ?>
    <div class="request-item"><div class="request-item-info"><strong><?= htmlspecialchars($r['status']) ?></strong></div><span class="badge <?= $r['status'] ?>"><?= $r['count'] ?></span></div>
    <?php endforeach; ?>
  </div>
</div>
<div class="panel" style="margin-top:1.5rem"><div class="panel-header"><h3>Waste Type Distribution</h3></div>
  <div style="display:flex;flex-wrap:wrap;gap:1rem;padding-top:.5rem">
  <?php foreach($data['waste_distribution'] as $r): ?>
  <div style="background:var(--green-pale);border-radius:12px;padding:.75rem 1.25rem;text-align:center"><div style="font-size:1.5rem;font-weight:800;color:var(--green-main)"><?= $r['count'] ?></div><div style="font-size:.78rem;color:var(--text-mid)"><?= htmlspecialchars($r['waste_type']) ?></div></div>
  <?php endforeach; ?>
  </div>
</div>
<section style="margin-top:2rem">
  <div class="page-header"><h2 style="font-size:1.25rem">Dispute Reports</h2><p>Historical dispute volume, status, and admin verdicts.</p></div>
  <div class="stats-grid" style="margin-top:1rem">
    <div class="stat-card"><div class="stat-icon orange"><svg fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path d="M10.3 3.9 2.4 17.5A2 2 0 0 0 4.1 20h15.8a2 2 0 0 0 1.7-2.5L13.7 3.9a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4m0 3h.01"/></svg></div><div><div class="stat-val"><?= (int)$data['dispute_total'] ?></div><div class="stat-label">Total Disputes</div></div></div>
    <?php foreach (['pending'=>'Pending','resolved'=>'Resolved','rejected'=>'Rejected'] as $status=>$label): $count=0; foreach($data['dispute_by_status'] as $row) if($row['status']===$status) $count=(int)$row['count']; ?>
    <div class="stat-card"><div class="stat-icon <?= $status==='pending'?'orange':'green' ?>"><svg fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><?php if ($status === 'pending'): ?><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/><?php elseif ($status === 'resolved'): ?><circle cx="12" cy="12" r="9"/><path d="m8 12 2.5 2.5L16 9"/><?php else: ?><circle cx="12" cy="12" r="9"/><path d="m9 9 6 6m0-6-6 6"/><?php endif; ?></svg></div><div><div class="stat-val"><?= $count ?></div><div class="stat-label"><?= $label ?></div></div></div>
    <?php endforeach; ?>
  </div>
  <div class="two-col" style="margin-top:1rem">
    <div class="panel"><div class="panel-header"><h3>Disputes by Sitio</h3></div>
      <?php if ($data['dispute_by_sitio']): foreach ($data['dispute_by_sitio'] as $row): ?>
      <div class="request-item"><div class="request-item-info"><strong><?= htmlspecialchars($row['sitio']) ?></strong><span><?= (int)$row['pending'] ?> pending · <?= (int)$row['resolved'] ?> resolved · <?= (int)$row['rejected'] ?> rejected</span></div><span class="badge"><?= (int)$row['total'] ?></span></div>
      <?php endforeach; else: ?><p class="empty-state" style="padding:1.5rem">No disputes recorded.</p><?php endif; ?>
    </div>
    <div class="panel"><div class="panel-header"><h3>Admin Verdicts</h3></div>
      <?php if ($data['dispute_by_verdict']): foreach ($data['dispute_by_verdict'] as $row): ?>
      <div class="request-item"><div class="request-item-info"><strong><?= htmlspecialchars(ucfirst($row['verdict'])) ?></strong></div><span class="badge"><?= (int)$row['count'] ?></span></div>
      <?php endforeach; else: ?><p class="empty-state" style="padding:1.5rem">No dispute verdicts recorded.</p><?php endif; ?>
    </div>
  </div>
</section>
<?php render_admin_footer(); ?>
