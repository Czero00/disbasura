<?php
require_once __DIR__ . '/../middleware/admin_auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/payment_helpers.php';
require_once __DIR__ . '/../includes/base_admin.php';
require_once __DIR__ . '/../includes/smart_dispatch.php';
$db = get_db();
ensure_pickup_payment_tables($db);
$pickupPaymentSettings = get_pickup_payment_settings($db);
if (empty($_SESSION['admin_payment_review_csrf'])) {
    $_SESSION['admin_payment_review_csrf'] = bin2hex(random_bytes(32));
}
// Auto-migrate: ensure optional columns exist
foreach ([
    "ALTER TABLE requests ADD COLUMN IF NOT EXISTS proof_photo VARCHAR(500) DEFAULT NULL",
    "ALTER TABLE requests ADD COLUMN IF NOT EXISTS completed_at DATETIME DEFAULT NULL",
    "ALTER TABLE requests ADD COLUMN IF NOT EXISTS resident_proof_photo VARCHAR(500) DEFAULT NULL",
] as $sql) { try { $db->exec($sql); } catch(Exception $e){} }

// Fix ENUM — add 'assigned' status if missing
try {
    $db->exec("ALTER TABLE requests MODIFY COLUMN status ENUM('pending','leader_approved','approved','rejected','completed','assigned') NOT NULL DEFAULT 'pending'");
} catch(Exception $e){}

// Fix existing requests that have collector_id set but status is empty/null — set them to 'assigned'
try {
    $db->exec("UPDATE requests SET status='assigned' WHERE collector_id IS NOT NULL AND (status='' OR status IS NULL)");
} catch(Exception $e){}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rid = (int)($_POST['id'] ?? 0);
    if (isset($_POST['approve'])) {
        $stmt = $db->prepare("SELECT * FROM requests WHERE id=?");
        $stmt->execute([$rid]);
        $req = $stmt->fetch();
        if (!$req) {
            $_SESSION['request_error'] = 'Pickup request not found.';
        } elseif ($req['status'] !== 'leader_approved') {
            $_SESSION['request_error'] = 'This request must first be approved by its Sitio Leader.';
        } elseif (!is_pickup_payment_required($pickupPaymentSettings)) {
            $_SESSION['payment_setup_notice'] = 'To approve this pickup request, enable special pickup payment, set a fee, and choose at least one payment method.';
            header('Location: /disbasura/admin/payments.php');
            exit;
        } else {
            $approveUpdate = $db->prepare("UPDATE requests SET status='approved' WHERE id=? AND status='leader_approved'");
            $approveUpdate->execute([$rid]);
            if ($approveUpdate->rowCount() > 0) {
                log_activity($_SESSION['admin_id'],'Approved Request','Request #'.$rid.' - '.$req['sitio']);
                notify_user($db,$req['resident_id'],"✅ Your pickup request has been approved by admin!");
            } else {
                $_SESSION['request_error'] = 'This request is no longer awaiting Admin review.';
            }
        }
    } elseif (isset($_POST['reject'])) {
        $stmt = $db->prepare("SELECT * FROM requests WHERE id=? AND status='leader_approved'"); $stmt->execute([$rid]); $req = $stmt->fetch();
        if ($req) $db->prepare("UPDATE requests SET status='rejected' WHERE id=? AND status='leader_approved'")->execute([$rid]);
        if (!$req) { $_SESSION['request_error'] = 'Only requests forwarded by a Sitio Leader can be rejected here.'; header('Location: /disbasura/admin/requests.php'); exit; }
        log_activity($_SESSION['admin_id'],'Rejected Request','Request #'.$rid.' - '.$req['sitio']); notify_user($db,$req['resident_id'],"❌ Your pickup request was rejected by admin.");
    } elseif (isset($_POST['assign'])) {
        $col_id = (int)$_POST['collector_id'];
        if ($col_id) {
            $reqStmt = $db->prepare("SELECT * FROM requests WHERE id=? AND status='approved'");
            $reqStmt->execute([$rid]);
            $req = $reqStmt->fetch();
            if (!$req) {
                $_SESSION['request_error'] = 'Only Admin-approved requests can be assigned to a collector.';
                header('Location: /disbasura/admin/requests.php'); exit;
            }
            $payment = get_latest_pickup_payment($db, $rid);
            if ($req && is_pickup_payment_required($pickupPaymentSettings) && (!$payment || $payment['status'] !== 'paid')) {
                $_SESSION['request_error'] = 'Verify the required special pickup payment before assigning a collector.';
                header('Location: /disbasura/admin/requests.php'); exit;
            }
            $col = $db->query("SELECT * FROM collectors WHERE id=$col_id")->fetch();

            // Was this the AI Smart Dispatch module's top pick, or did the admin override it?
            $recs = get_smart_dispatch_recommendations($db, $req);
            $topPick = $recs[0]['collector']['id'] ?? null;
            $dispatchNote = $topPick === null
                ? 'no AI recommendation available'
                : (((int)$topPick === $col_id)
                    ? 'followed AI Smart Dispatch recommendation'
                    : 'overrode AI Smart Dispatch recommendation');

            $db->prepare("UPDATE requests SET collector_id=?,ai_suggested_id=?,status='assigned' WHERE id=?")->execute([$col_id,$topPick,$rid]);
            // Notify resident
            notify_user($db,$req['resident_id'],"🚛 A collector (".$col['full_name'].") has been assigned to your pickup request for ".$req['sitio']."!");
            notify_collector($db, $col_id, "You have been assigned a new pickup request from {$req['sitio']} — {$req['waste_type']}.", 'New pickup request assigned');
            log_activity($_SESSION['admin_id'],'Assigned Collector','Request #'.$rid.' → '.$col['full_name'].' ('.$dispatchNote.')');
        }
    } elseif (isset($_POST['edit_assignment'])) {
        $col_id = (int)($_POST['collector_id'] ?? 0);
        $reqStmt = $db->prepare("SELECT r.*, c.full_name AS old_collector_name FROM requests r LEFT JOIN collectors c ON c.id=r.collector_id WHERE r.id=? AND r.status='assigned' LIMIT 1");
        $reqStmt->execute([$rid]);
        $req = $reqStmt->fetch();
        $collectorStmt = $db->prepare('SELECT id, full_name FROM collectors WHERE id=? LIMIT 1');
        $collectorStmt->execute([$col_id]);
        $newCollector = $collectorStmt->fetch();

        if (!$req) {
            $_SESSION['request_error'] = 'Only assigned pickup requests can have their collector changed.';
        } elseif (!$newCollector) {
            $_SESSION['request_error'] = 'Choose a valid collector.';
        } elseif ((int)$req['collector_id'] === $col_id) {
            $_SESSION['request_error'] = 'This collector is already assigned to the request.';
        } else {
            $update = $db->prepare("UPDATE requests SET collector_id=? WHERE id=? AND status='assigned'");
            $update->execute([$col_id, $rid]);
            if ($update->rowCount() > 0) {
                if (!empty($req['collector_id'])) {
                    notify_collector($db, (int)$req['collector_id'], "Pickup request #{$rid} in {$req['sitio']} has been reassigned to another collector.", 'Pickup request reassigned');
                }
                notify_collector($db, $col_id, "You have been assigned pickup request #{$rid} in {$req['sitio']} — {$req['waste_type']}.", 'Pickup request assigned');
                notify_user($db, (int)$req['resident_id'], "The collector for your pickup request has been changed to {$newCollector['full_name']}.");
                log_activity($_SESSION['admin_id'], 'Changed Request Collector', 'Request #'.$rid.' — '.($req['old_collector_name'] ?: 'Unassigned').' → '.$newCollector['full_name']);
            } else {
                $_SESSION['request_error'] = 'The collector assignment was not changed. Refresh and try again.';
            }
        }
    } elseif (isset($_POST['reject_payment'])) {
        $reason = trim((string)($_POST['admin_payment_note'] ?? ''));
        $postedPaymentCsrf = (string)($_POST['admin_payment_csrf'] ?? '');
        if (!hash_equals($_SESSION['admin_payment_review_csrf'], $postedPaymentCsrf)) {
            $_SESSION['request_error'] = 'Your session expired. Refresh the page and try again.';
        } elseif ($reason === '' || strlen($reason) > 500) {
            $_SESSION['request_error'] = 'Enter a reason for rejecting the payment (up to 500 characters).';
        } else {
            try {
                $db->beginTransaction();
                $reqStmt = $db->prepare("SELECT * FROM requests WHERE id=? AND status='approved' FOR UPDATE");
                $reqStmt->execute([$rid]);
                $req = $reqStmt->fetch();
                if (!$req) {
                    $_SESSION['request_error'] = 'Only an approved, unassigned request can have its approval revoked.';
                    $db->rollBack();
                } else {
                    $paymentStmt = $db->prepare('SELECT * FROM pickup_payments WHERE request_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE');
                    $paymentStmt->execute([$rid]);
                    $payment = $paymentStmt->fetch();
                    if (!$payment || $payment['status'] !== 'paid') {
                        $_SESSION['request_error'] = 'This request has no verified payment to reject.';
                        $db->rollBack();
                    } else {
                        $paymentUpdate = $db->prepare("UPDATE pickup_payments SET status='rejected',admin_note=?,reviewed_by=?,reviewed_by_role='admin',reviewed_at=NOW() WHERE id=? AND status='paid'");
                        $paymentUpdate->execute([$reason, (int)$_SESSION['admin_id'], (int)$payment['id']]);
                        $requestUpdate = $db->prepare("UPDATE requests SET status='rejected' WHERE id=? AND status='approved'");
                        $requestUpdate->execute([$rid]);
                        if ($paymentUpdate->rowCount() !== 1 || $requestUpdate->rowCount() !== 1) {
                            throw new RuntimeException('The payment or request changed during review.');
                        }
                        $db->commit();
                        $residentNotified = false;
                        try {
                            notify_user($db, (int)$req['resident_id'], 'Your special pickup approval was canceled because Admin could not verify the submitted payment. Reason: '.$reason, 'Special pickup approval canceled');
                            $residentNotified = true;
                        } catch (Throwable $notifyError) {
                            error_log('Could not notify resident about rejected payment #'.$payment['id'].': '.$notifyError->getMessage());
                        }
                        try {
                            log_activity((int)$_SESSION['admin_id'], 'Rejected Pickup Payment', 'Payment #'.$payment['id'].' for Request #'.$rid.' rejected by Admin: '.$reason, 'admin', 'pickup_payments', (int)$payment['id']);
                        } catch (Throwable $logError) {
                            error_log('Could not log rejected payment #'.$payment['id'].': '.$logError->getMessage());
                        }
                        $_SESSION['request_success'] = $residentNotified
                            ? 'Payment rejected and special pickup approval canceled. The resident was notified.'
                            : 'Payment rejected and approval canceled, but the resident notification could not be saved. Contact the resident directly.';
                    }
                }
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                error_log('Admin payment rejection failed for request #'.$rid.': '.$e->getMessage());
                $_SESSION['request_error'] = 'Could not cancel this approval. Refresh the page and try again.';
            }
        }
    } elseif (isset($_POST['complete'])) {
        $req = $db->query("SELECT * FROM requests WHERE id=$rid")->fetch();
        $db->prepare("UPDATE requests SET status='completed',completed_at=COALESCE(completed_at,NOW()) WHERE id=?")->execute([$rid]);
        notify_user($db,$req['resident_id'],"✅ Your pickup request has been marked as completed by admin.");
        log_activity($_SESSION['admin_id'],'Completed Request','Request #'.$rid.' - '.$req['sitio']);
    }
    header('Location: /disbasura/admin/requests.php'); exit;
}
$status_filter = $_GET['status'] ?? '';
$collectors    = $db->query("SELECT * FROM collectors ORDER BY full_name")->fetchAll();
$q = "SELECT r.*,u.full_name,s.full_name as submitted_by_name,c.full_name as collector_name FROM requests r JOIN users u ON r.resident_id=u.id LEFT JOIN users s ON r.submitted_by=s.id LEFT JOIN collectors c ON r.collector_id=c.id WHERE r.status<>'pending'";
if ($status_filter) { $stmt=$db->prepare($q." AND r.status=? ORDER BY r.created_at DESC"); $stmt->execute([$status_filter]); }
else { $stmt=$db->query($q." ORDER BY r.created_at DESC"); }
$requests = $stmt->fetchAll();
$unread = get_unread_admin_count($_SESSION['admin_id']);
render_admin_header('requests',$unread,'Requests — DisBasura Admin');
?>
<?php if (!empty($_SESSION['request_error'])): ?><div class="panel" style="margin-bottom:1rem;color:#a33"><?= e((string)$_SESSION['request_error']); unset($_SESSION['request_error']); ?></div><?php endif; ?>
<?php if (!empty($_SESSION['request_success'])): ?><div class="panel" role="status" style="margin-bottom:1rem;color:#176b3a;background:#e9f7ef;border:1px solid #b6d9c3"><?= e((string)$_SESSION['request_success']); unset($_SESSION['request_success']); ?></div><?php endif; ?>
<div class="page-header"><h1>Pickup Requests</h1><p>Review and manage resident pickup requests</p></div>
<div class="filter-tabs">
  <?php foreach([''=> 'All','leader_approved'=>'Awaiting Admin','approved'=>'Approved','rejected'=>'Rejected','completed'=>'Completed','assigned'=>'Assigned'] as $v=>$lbl): ?>
  <a href="<?= $v?'?status='.$v:'/disbasura/admin/requests.php' ?>" class="tab <?= $status_filter===$v?'active':'' ?>"><?= $lbl ?></a>
  <?php endforeach; ?>
</div>
<?php if($requests): foreach($requests as $r): ?>
<?php $requestPayment = get_latest_pickup_payment($db, (int)$r['id']); $requestPaymentRequired = is_pickup_payment_required($pickupPaymentSettings); ?>
<div class="panel" style="margin-bottom:1rem">
  <div style="display:flex;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;gap:.75rem;margin-bottom:.75rem">
    <div>
      <strong style="font-size:.95rem"><?= htmlspecialchars($r['full_name']) ?></strong>
      <?php if($r['submitted_by_name']): ?><span style="font-size:.78rem;color:var(--text-light)"> (via <?= htmlspecialchars($r['submitted_by_name']) ?>)</span><?php endif; ?>
      <div style="font-size:.82rem;color:var(--text-mid);margin-top:.2rem">📍  <?= htmlspecialchars($r['sitio']) ?> · <?= htmlspecialchars($r['waste_type']) ?></div>
      <div style="font-size:.78rem;color:var(--text-light)">📅 Preferred: <?= fmt_date($r['preferred_date']) ?></div>
      <?php if($requestPaymentRequired): ?>
        <?php if($requestPayment && $requestPayment['status']==='paid'): ?>
          <div style="margin-top:.4rem"><span style="display:inline-block;background:#e8f5ee;color:#176b3a;border:1px solid #b6d9c3;border-radius:20px;padding:.25rem .7rem;font-size:.75rem;font-weight:800">Payment verified - ready for collector assignment</span></div>
        <?php elseif($requestPayment && $requestPayment['status']==='pending'): ?>
          <div style="margin-top:.4rem"><span style="display:inline-block;background:#fff4d9;color:#916300;border:1px solid #f0d58b;border-radius:20px;padding:.25rem .7rem;font-size:.75rem;font-weight:700">Payment receipt awaiting Sitio Leader review</span></div>
        <?php else: ?>
          <div style="margin-top:.4rem"><span style="display:inline-block;background:#fff4d9;color:#916300;border:1px solid #f0d58b;border-radius:20px;padding:.25rem .7rem;font-size:.75rem;font-weight:700">Payment not verified yet</span></div>
        <?php endif; ?>
      <?php endif; ?>
      <?php if($r['note']): ?><div style="font-size:.78rem;color:var(--text-mid);margin-top:.2rem">💬 <?= htmlspecialchars($r['note']) ?></div><?php endif; ?>
      <?php if($r['location']): ?><div style="font-size:.78rem;color:var(--text-mid)">🏠 <?= htmlspecialchars($r['location']) ?></div><?php endif; ?>
    </div>
    <div style="display:flex;flex-direction:column;align-items:flex-end;gap:.35rem">
      <span class="badge <?= $r['status'] ?>"><?= strtoupper($r['status']) ?></span>
      <?php if($r['collector_name']): ?>
      <span style="font-size:.72rem;background:#e8f5ee;color:#1e6b3c;border-radius:20px;padding:.2rem .65rem;font-weight:600">🚛 <?= htmlspecialchars($r['collector_name']) ?></span>
      <?php endif; ?>
      <?php if(!empty($r['proof_photo'])): ?>
      <a href="/disbasura/uploads/<?= htmlspecialchars($r['proof_photo']) ?>" target="_blank" style="font-size:.72rem;background:#e8f5ee;color:#1e6b3c;border-radius:20px;padding:.2rem .65rem;font-weight:600;text-decoration:none">📷 Collector Proof</a>
      <?php endif; ?>
      <?php if(!empty($r['resident_proof_photo'])): ?>
      <a href="/disbasura/uploads/<?= htmlspecialchars($r['resident_proof_photo']) ?>" target="_blank" style="font-size:.72rem;background:#eaf3fb;color:#1a5276;border-radius:20px;padding:.2rem .65rem;font-weight:600;text-decoration:none">🏠 Resident Proof</a>
      <?php endif; ?>
    </div>
  </div>
  <div style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:center">
    <?php if($requestPayment): ?>
    <details style="display:inline-block;max-width:100%">
      <summary style="list-style:none;cursor:pointer;font-size:.8rem;padding:.42rem .8rem;background:#eef5ff;color:#315fa8;border:1px solid #c9d8f3;border-radius:8px;font-weight:700">View Payment</summary>
      <div style="margin-top:.55rem;padding:.75rem;min-width:min(320px,80vw);background:#f7faff;border:1px solid #dbe5f7;border-radius:10px;font-size:.8rem;line-height:1.6">
        <strong>Payment details</strong><br>
        Amount: ₱<?= number_format((float)$requestPayment['amount'], 2) ?><br>
        Method: <?= $requestPayment['method']==='qrph' ? 'QR Ph / e-wallet' : 'Cash at barangay office' ?><br>
        Status: <?= htmlspecialchars(strtoupper((string)$requestPayment['status'])) ?><br>
        <?php if(!empty($requestPayment['reference_number'])): ?>Reference: <?= htmlspecialchars((string)$requestPayment['reference_number']) ?><br><?php endif; ?>
        Submitted: <?= htmlspecialchars((string)$requestPayment['created_at']) ?>
        <?php if(!empty($requestPayment['admin_note'])): ?><br>Review note: <?= htmlspecialchars((string)$requestPayment['admin_note']) ?><?php endif; ?>
        <?php if(!empty($requestPayment['proof_photo'])): ?>
        <div style="margin-top:.6rem"><a href="/disbasura/uploads/<?= rawurlencode(basename((string)$requestPayment['proof_photo'])) ?>" target="_blank" rel="noopener" style="color:#315fa8;font-weight:700">Open receipt image</a>
          <a href="/disbasura/uploads/<?= rawurlencode(basename((string)$requestPayment['proof_photo'])) ?>" target="_blank" rel="noopener"><img src="/disbasura/uploads/<?= rawurlencode(basename((string)$requestPayment['proof_photo'])) ?>" alt="Resident payment receipt" loading="lazy" style="display:block;margin-top:.5rem;width:min(100%,360px);max-height:300px;object-fit:contain;object-position:left center;border:1px solid #dbe5f7;border-radius:8px;background:#fff"></a>
        </div>
        <?php else: ?><br>No receipt image was attached.<?php endif; ?>
      </div>
    </details>
    <?php endif; ?>
    <?php if($r['status']==='approved' && $requestPayment && $requestPayment['status']==='paid'): ?>
    <details style="display:inline-block;max-width:100%">
      <summary style="list-style:none;cursor:pointer;font-size:.8rem;padding:.42rem .8rem;background:#fff3f1;color:#9e3128;border:1px solid #efc2bc;border-radius:8px;font-weight:700">Reject Payment &amp; Cancel Approval</summary>
      <form method="POST" style="display:grid;gap:.5rem;margin-top:.55rem;padding:.75rem;min-width:min(320px,80vw);background:#fff8f7;border:1px solid #efc2bc;border-radius:10px" onsubmit="return confirm('Reject this verified payment and cancel the approved pickup request? The resident will be notified.');">
        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
        <input type="hidden" name="admin_payment_csrf" value="<?= e($_SESSION['admin_payment_review_csrf']) ?>">
        <label for="payment-reject-note-<?= (int)$r['id'] ?>" style="font-size:.78rem;font-weight:700;color:#71352e">Reason (required)</label>
        <textarea id="payment-reject-note-<?= (int)$r['id'] ?>" name="admin_payment_note" maxlength="500" required rows="3" placeholder="Explain why the payment cannot be verified" style="width:100%;padding:.55rem;border:1px solid #e6b8b2;border-radius:8px;font:inherit;font-size:.8rem;resize:vertical"></textarea>
        <button type="submit" name="reject_payment" value="1" class="btn-reject" style="justify-self:start;font-size:.8rem;padding:.45rem .75rem">Reject Payment and Revoke Approval</button>
      </form>
    </details>
    <?php endif; ?>
    <?php if($r['status']==='leader_approved'): ?>
    <form method="POST" style="display:inline"><input type="hidden" name="id" value="<?= $r['id'] ?>"><button type="submit" name="approve" class="btn-approve" style="font-size:.8rem;padding:.4rem .9rem;<?= is_pickup_payment_required($pickupPaymentSettings) ? '' : 'background:#b7791f' ?>" title="<?= is_pickup_payment_required($pickupPaymentSettings) ? 'Approve pickup request' : 'Payment setup is required; click to open Payments' ?>">✅ Approve</button></form>
    <?php if(!is_pickup_payment_required($pickupPaymentSettings)): ?><span style="font-size:.75rem;color:#946200">Payment setup is required; clicking Approve will open Payments.</span><?php endif; ?>
    <form method="POST" style="display:inline"><input type="hidden" name="id" value="<?= $r['id'] ?>"><button type="submit" name="reject" class="btn-reject" style="font-size:.8rem;padding:.4rem .9rem">❌ Reject</button></form>
    <?php endif; ?>
    <?php if($r['status']==='approved' && (!$requestPaymentRequired || ($requestPayment && $requestPayment['status']==='paid'))):
        $recs = get_smart_dispatch_recommendations($db, $r);
        $topRec = $recs[0] ?? null;
    ?>
    <?php if($topRec): ?>
    <div style="width:100%;background:#f1f9f4;border:1px solid #cfe9d9;border-radius:10px;padding:.55rem .75rem;margin:.25rem 0;font-size:.78rem">
      <strong style="color:#1e6b3c">🤖 AI Smart Dispatch:</strong>
      recommends <strong><?= htmlspecialchars($topRec['collector']['full_name']) ?></strong>
      (<?= $topRec['score'] ?>/100 — <?= htmlspecialchars($topRec['reason']) ?>)
      <?php if(count($recs) > 1): ?>
        <span style="color:var(--text-light)"> · next best:
        <?php $altList = array_slice($recs,1,2); foreach($altList as $i => $alt): ?>
          <?= htmlspecialchars($alt['collector']['full_name']) ?> (<?= $alt['score'] ?>)<?= $i < count($altList)-1 ? ', ' : '' ?>
        <?php endforeach; ?>
        </span>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <form method="POST" style="display:inline-flex;gap:.5rem;align-items:center">
      <input type="hidden" name="id" value="<?= $r['id'] ?>">
      <select name="collector_id" style="font-size:.8rem;border:1.5px solid var(--border);border-radius:8px;padding:.35rem .6rem">
        <option value="">Assign Collector…</option>
        <?php foreach($collectors as $c):
            $isTop = $topRec && (int)$topRec['collector']['id'] === (int)$c['id'];
            $selected = $r['collector_id'] ? ($r['collector_id']==$c['id']) : $isTop;
        ?>
        <option value="<?= $c['id'] ?>" <?= $selected?'selected':'' ?>><?= $isTop ? '⭐ ' : '' ?><?= htmlspecialchars($c['full_name']) ?> (<?= $c['status'] ?>)<?= $isTop ? ' — AI recommended' : '' ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" name="assign" class="btn-approve" style="font-size:.8rem;padding:.4rem .9rem">🚛 Assign</button>
    </form>
    <?php elseif($r['status']==='approved'): ?>
    <span style="font-size:.78rem;color:#916300;font-weight:700">Collector assignment unlocks after the Sitio Leader verifies payment.</span>
    <?php endif; ?>
    <?php if($r['status']==='assigned'): ?>
    <details style="display:inline-block">
      <summary style="display:inline-block;list-style:none;cursor:pointer;font-size:.8rem;padding:.4rem .9rem;background:#eef4ff;color:#315fa8;border:1px solid #c9d8f3;border-radius:8px;font-weight:600">Edit Collector</summary>
      <form method="POST" style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap;margin-top:.5rem;padding:.65rem;background:#f7f9ff;border:1px solid #dbe5f7;border-radius:8px">
        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
        <label for="collector-<?= (int)$r['id'] ?>" style="font-size:.78rem;font-weight:600">Reassign to</label>
        <select id="collector-<?= (int)$r['id'] ?>" name="collector_id" required style="font-size:.8rem;border:1.5px solid var(--border);border-radius:8px;padding:.4rem .6rem">
          <option value="">Choose collector…</option>
          <?php foreach($collectors as $c): ?>
          <option value="<?= (int)$c['id'] ?>" <?= (int)$r['collector_id']===(int)$c['id']?'selected':'' ?>><?= htmlspecialchars($c['full_name']) ?> (<?= htmlspecialchars($c['status']) ?>)</option>
          <?php endforeach; ?>
        </select>
        <button type="submit" name="edit_assignment" class="btn-approve" style="font-size:.8rem;padding:.4rem .9rem">Save Change</button>
      </form>
    </details>
    <form method="POST" style="display:inline" onsubmit="return confirm('Mark this request as completed?')">
      <input type="hidden" name="id" value="<?= $r['id'] ?>">
      <button type="submit" name="complete" style="font-size:.8rem;padding:.4rem .9rem;background:#1e6b3c;color:#fff;border:none;border-radius:8px;cursor:pointer;font-weight:600">✅ Mark Complete</button>
    </form>
    <?php endif; ?>
    <?php if($r['created_at']): ?><span style="font-size:.72rem;color:var(--text-light);margin-left:auto">Submitted: <?= fmt_date($r['created_at']) ?></span><?php endif; ?>
  </div>
</div>
<?php endforeach; else: ?>
<div class="empty-state" style="padding:4rem"><p>No requests found.</p></div>
<?php endif; ?>
<?php render_admin_footer(); ?>
