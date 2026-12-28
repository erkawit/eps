<?php
// =====================================================================
//  คำสั่งเฉพาะของระบบ (เดิมเป็นฟังก์ชันใน Supabase) — ทำงานใน transaction
// =====================================================================
declare(strict_types=1);

function ids_arg($v): array {
  $ids = array_values(array_filter(array_map('intval', is_array($v) ? $v : []), function ($x) { return $x > 0; }));
  return $ids;
}
function in_list(array $ids): string { return implode(',', array_fill(0, count($ids), '?')); }
function tx(callable $fn) {
  $pdo = db(); $pdo->beginTransaction();
  try { $r = $fn(); $pdo->commit(); return $r; }
  catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e instanceof PDOException ? friendly_pdo($e) : $e; }
}
/** UTC range covering Bangkok dates [from, to] (inclusive). */
function bkk_range(string $from, string $to): array {
  $f = new DateTime($from . ' 00:00:00', new DateTimeZone('Asia/Bangkok'));
  $t = new DateTime($to . ' 00:00:00', new DateTimeZone('Asia/Bangkok')); $t->modify('+1 day');
  $u = new DateTimeZone('UTC'); $f->setTimezone($u); $t->setTimezone($u);
  return [$f->format('Y-m-d H:i:s'), $t->format('Y-m-d H:i:s')];
}

function handle_rpc() {
  $b = body();
  $fn = (string)($b['fn'] ?? '');
  $a = $b['args'] ?? [];
  require_login();
  switch ($fn) {
    // ------------------------------------------------ ระบบพิมพ์ซอง
    case 'issue_letters': {
      require_envelope();
      $cids = ids_arg($a['p_customer_ids'] ?? []);
      if (!$cids) throw new ApiError('กรุณาเลือกผู้รับอย่างน้อย 1 รายการ');
      return tx(function () use ($a, $cids) {
        $bk = q_one('SELECT * FROM books WHERE id = ? FOR UPDATE', [(int)($a['p_book_id'] ?? 0)]);
        if (!$bk || !(int)$bk['active']) throw new ApiError('ไม่พบเล่มทะเบียน หรือเล่มทะเบียนถูกปิดใช้งาน');
        $cur = be_year();
        $year = (int)$bk['year']; $next = (int)$bk['next_no'];
        if ((int)$bk['auto_reset'] && $year < $cur) { $year = $cur; $next = 1; }
        // never re-use a number, even if an admin moved next_no backwards
        $next = max($next, (int)q_val('SELECT COALESCE(MAX(doc_no), 0) + 1 FROM letters WHERE book_id = ? AND year = ?', [$bk['id'], $year]));
        $floor = $next; // the book's next_no is never moved below this
        // numbers already used inside multi-number letters (ศย 304.019/19267,19654)
        $reserved = [];
        foreach (q_all("SELECT doc_number FROM letters WHERE book_id = ? AND year = ? AND doc_number LIKE '%,%'", [$bk['id'], $year]) as $r) {
          $tail = substr((string)$r['doc_number'], (int)strrpos((string)$r['doc_number'], '/') + 1);
          foreach (preg_split('/[\s,]+/', $tail, -1, PREG_SPLIT_NO_EMPTY) as $x) if (ctype_digit($x)) $reserved[(int)$x] = true;
        }
        $usedNo = function ($v) use ($bk, $year, &$reserved) {
          return isset($reserved[$v]) || (int)q_val('SELECT COUNT(*) FROM letters WHERE book_id = ? AND year = ? AND doc_no = ?', [$bk['id'], $year, $v]) > 0;
        };
        $takenMsg = function ($list) use ($bk, $year) {
          return 'เลขที่ ' . implode(', ', array_map(function ($v) use ($bk) { return $bk['prefix'] . '/' . $v; }, $list)) . " ถูกใช้ไปแล้วในปี $year (รวมรายการที่ยกเลิก) กรุณาแก้เลขที่หนังสือ";
        };
        // the number(s) after "/" typed (or accepted) by the officer on the issue page — same rules as public.issue_letters
        $want = $a['p_doc_no'] ?? null;
        $mode = 'run'; $nums = [];
        $list = trim((string)($a['p_doc_nos'] ?? ''), " ,\t");
        if ($list !== '') {
          if (!preg_match('/^\d+([\s,]+\d+)*$/', $list)) throw new ApiError('เลขที่หนังสือใส่ได้เฉพาะตัวเลข ถ้ามีหลายเลขให้คั่นด้วย , (เช่น 19267,19654)');
          $nums = array_map('intval', preg_split('/[\s,]+/', $list));
          foreach ($nums as $v) if ($v < 1) throw new ApiError('เลขที่หนังสือต้องเป็นเลขจำนวนเต็มตั้งแต่ 1 ขึ้นไป');
          if (count(array_unique($nums)) !== count($nums)) throw new ApiError('เลขที่หนังสือซ้ำกันในช่องที่กรอก');
          $k = count($nums); $n = count($cids);
          if ($k === 1) $want = $nums[0];
          elseif ($n === 1) $mode = 'multi';
          elseif ($k === $n) $mode = 'each';
          else throw new ApiError("กรอกเลขที่หนังสือ $k เลข แต่เลือกผู้รับ $n รายการ — กรอก 1 เลข (ระบบรันต่อให้) หรือกรอกให้ครบ 1 เลขต่อ 1 ผู้รับ");
        }
        if ($mode !== 'run') {
          $taken = array_values(array_filter($nums, $usedNo)); sort($taken);
          if ($taken) throw new ApiError($takenMsg($taken));
          $want = null;
        } elseif ($want !== null && $want !== '') {
          if (!preg_match('/^\d+$/', (string)$want) || (int)$want < 1) throw new ApiError('เลขที่หนังสือต้องเป็นเลขจำนวนเต็มตั้งแต่ 1 ขึ้นไป');
          $want = (int)$want;
          $taken = array_map(function ($r) { return (int)$r['doc_no']; }, q_all('SELECT doc_no FROM letters WHERE book_id = ? AND year = ? AND doc_no BETWEEN ? AND ? ORDER BY doc_no', [$bk['id'], $year, $want, $want + count($cids) - 1]));
          foreach (array_keys($reserved) as $r) if ($r >= $want && $r <= $want + count($cids) - 1) $taken[] = $r;
          $taken = array_values(array_unique($taken)); sort($taken);
          if ($taken) throw new ApiError($takenMsg($taken));
          $next = $want;
        } else $want = null;
        $cs = q_all('SELECT cu.*, pr.name AS province_name, t.name AS title_name FROM customers cu LEFT JOIN provinces pr ON pr.id = cu.province_id LEFT JOIN titles t ON t.id = cu.title_id WHERE cu.id IN (' . in_list($cids) . ')', $cids);
        $byId = []; foreach ($cs as $c) $byId[(int)$c['id']] = $c;
        $subject = trim((string)($a['p_subject'] ?? '')); $urg = (string)($a['p_urgency'] ?? 'ปกติ') ?: 'ปกติ'; $env = ($a['p_envelope'] ?? 'white') === 'brown' ? 'brown' : 'white';
        $new = []; $i = -1;
        foreach ($cids as $cid) {
          $i++;
          if (!isset($byId[$cid])) continue;
          $c = $byId[$cid];
          if ($mode === 'multi') { $no = $nums[0]; $txt = implode(',', $nums); }
          elseif ($mode === 'each') { $no = $nums[$i]; $txt = (string)$no; }
          else {
            if ($want === null) while (isset($reserved[$next])) $next++;
            $no = $next; $txt = (string)$next; $next++;
          }
          $name = trim(((int)$c['title_id'] > 0 && $c['title_name'] ? $c['title_name'] . ' ' : '') . $c['name']);
          q('INSERT INTO letters (book_id, year, doc_no, doc_number, customer_id, recipient_name, recipient_address, recipient_amphur, recipient_province, recipient_postcode, recipient_code, subject, urgency, envelope, created_by, created_by_name, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$bk['id'], $year, $no, $bk['prefix'] . '/' . $txt, $cid, $name, $c['address'], $c['amphur'], ($c['province_name'] === '-' ? null : $c['province_name']), $c['postcode'], $c['code'], $subject !== '' ? $subject : null, $urg, $env, me_id(), me_name(), now_utc()]);
          $new[] = (int)db()->lastInsertId();
        }
        if (!$new) throw new ApiError('ไม่พบข้อมูลผู้รับที่เลือก');
        q('UPDATE books SET year = ?, next_no = ? WHERE id = ?', [$year, max($floor, $next), $bk['id']]);
        return fetch_rows('letters', 'SELECT * FROM letters WHERE id IN (' . in_list($new) . ') ORDER BY doc_no', $new);
      });
    }
    case 'set_permit': { // ใบอนุญาตที่ ..../.... — any envelope user may change it
      require_envelope();
      $no = trim((string)($a['p_no'] ?? '')); $yr = trim((string)($a['p_year'] ?? ''));
      q('UPDATE settings SET permit_no = ?, permit_year = ?, updated_at = ? WHERE id = 1', [$no !== '' ? $no : null, $yr !== '' ? $yr : null, now_utc()]);
      return fetch_rows('settings', 'SELECT * FROM settings WHERE id = 1', []);
    }
    case 'save_dispatch': { // ใบฝากส่งไปรษณีย์ — same rules as public.save_dispatch (neon/01_schema.sql)
      require_envelope();
      return save_dispatch($a);
    }
    case 'mark_printed': {
      require_envelope();
      $ids = ids_arg($a['p_ids'] ?? []); if (!$ids) return 0;
      $env = in_array($a['p_envelope'] ?? null, ['white', 'brown'], true) ? $a['p_envelope'] : null;
      return tx(function () use ($ids, $env) {
        $st = q("UPDATE letters SET status = 'printed', print_count = print_count + 1, printed_at = ?, envelope = COALESCE(?, envelope) WHERE id IN (" . in_list($ids) . ") AND status <> 'cancelled'", array_merge([now_utc(), $env], $ids));
        q('INSERT INTO print_logs (letter_id, envelope, printed_at, printed_by, printed_by_name) SELECT id, envelope, ?, ?, ? FROM letters WHERE id IN (' . in_list($ids) . ") AND status <> 'cancelled'", array_merge([now_utc(), me_id(), me_name()], $ids));
        return $st->rowCount();
      });
    }
    case 'cancel_letter': {
      require_envelope();
      $sql = "UPDATE letters SET status = 'cancelled', cancel_reason = ? WHERE id = ? AND status <> 'cancelled'" . (is_admin() ? '' : ' AND created_by = ?');
      $p = [trim((string)($a['p_reason'] ?? '')) ?: null, (int)($a['p_id'] ?? 0)]; if (!is_admin()) $p[] = me_id();
      if (!q($sql, $p)->rowCount()) throw new ApiError('ยกเลิกได้เฉพาะเลขที่ตนเองออก (หรือผู้ดูแลระบบ) และยังไม่ถูกยกเลิก');
      return null;
    }
    case 'restore_letter': { // นำเลขที่ยกเลิกกลับมาใช้ — same rules as public.restore_letter (neon/01_schema.sql)
      require_envelope();
      $t = function ($k) use ($a) { $v = trim((string)($a[$k] ?? '')); return $v === '' ? null : $v; };
      if (!$t('p_name')) throw new ApiError('กรุณากรอกชื่อผู้รับ');
      $set = "status = 'issued', print_count = 0, printed_at = NULL, recipient_name = ?, recipient_address = ?, recipient_amphur = ?, recipient_province = ?, recipient_postcode = ?, subject = ?, urgency = COALESCE(?, urgency)";
      $p = [$t('p_name'), $t('p_address'), $t('p_amphur'), $t('p_province'), $t('p_postcode'), $t('p_subject'), $t('p_urgency')];
      if (!empty($a['p_customer_id'])) {
        $cu = q_one('SELECT id, code FROM customers WHERE id = ?', [(int)$a['p_customer_id']]);
        if (!$cu) throw new ApiError('ไม่พบข้อมูลผู้รับที่เลือก');
        $set .= ', customer_id = ?, recipient_code = ?'; $p[] = (int)$cu['id']; $p[] = $cu['code'];
      }
      $p[] = (int)($a['p_id'] ?? 0); if (!is_admin()) $p[] = me_id();
      $n = q("UPDATE letters SET $set WHERE id = ? AND status = 'cancelled' AND cancel_final = 0" . (is_admin() ? '' : ' AND created_by = ?'), $p)->rowCount();
      if (!$n) throw new ApiError('นำกลับมาใช้ได้เฉพาะเลขที่ตนเองออก (หรือผู้ดูแลระบบ) ที่ยกเลิกไว้และยังไม่ได้ยกเลิกถาวร');
      return null;
    }
    case 'cancel_letter_final': { // ยกเลิกถาวร — the number can never be put back into use
      require_envelope();
      $p = [(int)($a['p_id'] ?? 0)]; if (!is_admin()) $p[] = me_id();
      $n = q("UPDATE letters SET cancel_final = 1 WHERE id = ? AND status = 'cancelled' AND cancel_final = 0" . (is_admin() ? '' : ' AND created_by = ?'), $p)->rowCount();
      if (!$n) throw new ApiError('ยกเลิกถาวรได้เฉพาะเลขที่ตนเองออก (หรือผู้ดูแลระบบ) ที่ยกเลิกไว้แล้ว');
      return null;
    }
    case 'update_letter': {
      require_envelope();
      $t = function ($k) use ($a) { $v = trim((string)($a[$k] ?? '')); return $v === '' ? null : $v; };
      if (!$t('p_name')) throw new ApiError('กรุณากรอกชื่อผู้รับ');
      $id = (int)($a['p_id'] ?? 0);
      if (!q_val("SELECT COUNT(*) FROM letters WHERE id = ? AND status <> 'cancelled'", [$id])) throw new ApiError('ไม่พบรายการ หรือรายการถูกยกเลิกแล้ว');
      q('UPDATE letters SET recipient_name = ?, recipient_address = ?, recipient_amphur = ?, recipient_province = ?, recipient_postcode = ?, subject = ?, urgency = COALESCE(?, urgency) WHERE id = ?',
        [$t('p_name'), $t('p_address'), $t('p_amphur'), $t('p_province'), $t('p_postcode'), $t('p_subject'), $t('p_urgency'), $id]);
      return null;
    }
    case 'print_report': {
      require_envelope();
      [$f, $to] = bkk_range((string)$a['p_from'], (string)$a['p_to']);
      $len = ($a['p_period'] ?? 'day') === 'year' ? 4 : (($a['p_period'] ?? 'day') === 'month' ? 7 : 10);
      $rows = q_all("SELECT LEFT(DATE_FORMAT(DATE_ADD(printed_at, INTERVAL 7 HOUR), '%Y-%m-%d'), $len) AS period_key,
          SUM(envelope = 'white') AS white, SUM(envelope = 'brown') AS brown, COUNT(*) AS total, COUNT(DISTINCT letter_id) AS envelopes
        FROM print_logs WHERE printed_at >= ? AND printed_at < ? GROUP BY period_key ORDER BY period_key", [$f, $to]);
      return array_map(function ($r) { foreach (['white', 'brown', 'total', 'envelopes'] as $k) $r[$k] = (int)$r[$k]; return $r; }, $rows);
    }
    case 'print_report_items': {
      require_envelope();
      [$f, $to] = bkk_range((string)$a['p_from'], (string)$a['p_to']);
      $p = [$f, $to]; $envSql = '';
      if (!empty($a['p_envelope'])) { $envSql = ' AND l.envelope = ?'; $p[] = $a['p_envelope']; }
      $rows = q_all("SELECT t.id AS letter_id, t.book_id, t.year, t.doc_no, t.doc_number, t.created_at AS issued_at,
          t.recipient_name, t.recipient_province, t.subject, t.status,
          SUM(l.envelope = 'white') AS white, SUM(l.envelope = 'brown') AS brown, COUNT(*) AS prints, MAX(l.printed_at) AS last_printed_at,
          GROUP_CONCAT(DISTINCT l.printed_by_name ORDER BY l.printed_by_name SEPARATOR ', ') AS printed_by
        FROM print_logs l JOIN letters t ON t.id = l.letter_id
        WHERE l.printed_at >= ? AND l.printed_at < ?$envSql
        GROUP BY t.id, t.book_id, t.year, t.doc_no, t.doc_number, t.created_at, t.recipient_name, t.recipient_province, t.subject, t.status
        ORDER BY t.book_id, t.year, t.doc_no", $p);
      return array_map(function ($r) {
        foreach (['letter_id', 'book_id', 'year', 'doc_no', 'white', 'brown', 'prints'] as $k) $r[$k] = (int)$r[$k];
        foreach (['issued_at', 'last_printed_at'] as $k) if ($r[$k]) $r[$k] = str_replace(' ', 'T', preg_replace('/\.\d+$/', '', (string)$r[$k])) . '+00:00';
        return $r;
      }, $rows);
    }
    // ------------------------------------------------ ผู้ใช้งาน
    case 'admin_user_auth_status': {
      require_admin();
      return array_map(function ($r) {
        foreach (['email_confirmed_at', 'last_sign_in_at'] as $k) if ($r[$k]) $r[$k] = str_replace(' ', 'T', preg_replace('/\.\d+$/', '', (string)$r[$k])) . '+00:00';
        return $r;
      }, q_all('SELECT id, email_confirmed_at, last_sign_in_at FROM app_users'));
    }
    case 'admin_confirm_user': {
      require_admin();
      if (!q('UPDATE app_users SET email_confirmed_at = COALESCE(email_confirmed_at, ?) WHERE id = ?', [now_utc(), (string)($a['p_id'] ?? '')])->rowCount()
        && !q_val('SELECT COUNT(*) FROM app_users WHERE id = ?', [(string)($a['p_id'] ?? '')])) throw new ApiError('ไม่พบผู้ใช้');
      return null;
    }
    // ------------------------------------------------ ระบบพิมพ์เช็ค
    case 'mark_cheques_printed': {
      require_cheque();
      $ids = ids_arg($a['p_ids'] ?? []); if (!$ids) return 0;
      $cross = in_array($a['p_crossing'] ?? null, ['ac', 'nonac'], true) ? $a['p_crossing'] : null;
      $formId = isset($a['p_form_id']) && $a['p_form_id'] ? (int)$a['p_form_id'] : null;
      return tx(function () use ($ids, $cross, $formId) {
        $fname = $formId ? q_val('SELECT name FROM cheque_forms WHERE id = ?', [$formId]) : null;
        $st = q('UPDATE cheques SET print_count = print_count + 1, printed_at = ?, crossing = COALESCE(?, crossing), updated_at = ? WHERE id IN (' . in_list($ids) . ") AND status = 'normal'", array_merge([now_utc(), $cross, now_utc()], $ids));
        q('INSERT INTO cheque_print_logs (cheque_id, form_id, form_name, crossing, printed_at, printed_by, printed_by_name) SELECT id, ?, ?, ?, ?, ?, ? FROM cheques WHERE id IN (' . in_list($ids) . ") AND status = 'normal'", array_merge([$formId, $fname, $cross, now_utc(), me_id(), me_name()], $ids));
        return $st->rowCount();
      });
    }
    case 'cancel_cheque': {
      require_cheque();
      $today = bkk_parts()['ce'];
      $n = q("UPDATE cheques SET status = 'cancelled', cancel_date = ?, cancel_amount = amount, cancel_reason = ?, updated_at = ? WHERE id = ? AND status = 'normal'",
        [$today, trim((string)($a['p_reason'] ?? '')) ?: null, now_utc(), (int)($a['p_id'] ?? 0)])->rowCount();
      if (!$n) throw new ApiError('ไม่พบเช็ค หรือเช็คถูกยกเลิกแล้ว');
      return null;
    }
  }
  throw new ApiError("ไม่รู้จักคำสั่ง $fn", 404);
}

// ---------------------------------------------------------------------
//  ใบฝากส่งสิ่งของทางไปรษณีย์ (ลงทะเบียน / EMS)
//  action: draft | confirm | edit (ต้องมีเหตุผล) | cancel (ต้องมีเหตุผล) | discard
// ---------------------------------------------------------------------
function dispatch_snapshot(int $id): array {
  $d = q_one('SELECT * FROM dispatches WHERE id = ?', [$id]);
  $items = fetch_rows('dispatch_items', 'SELECT * FROM dispatch_items WHERE dispatch_id = ? ORDER BY seq', [$id]);
  foreach ($items as &$i) unset($i['dispatch_id'], $i['created_at']);
  return ['dispatch' => $d ? row_out('dispatches', $d) : null, 'items' => $items];
}
function dispatch_log(int $id, string $action, ?string $reason, ?array $before): void {
  q('INSERT INTO dispatch_logs (dispatch_id, action, reason, before_data, after_data, changed_by, changed_by_name, created_at) VALUES (?,?,?,?,?,?,?,?)', [
    $id, $action, $reason, $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    json_encode(dispatch_snapshot($id), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), me_id(), me_name(), now_utc()]);
}
function save_dispatch(array $a): array {
  $action = (string)($a['p_action'] ?? '');
  if (!in_array($action, ['draft', 'confirm', 'edit', 'cancel', 'discard'], true)) throw new ApiError('คำสั่งไม่ถูกต้อง');
  $data = $a['p_data'] ?? [];
  if (is_string($data)) $data = json_decode($data, true) ?: [];
  if (!is_array($data)) $data = [];
  $reason = trim((string)($a['p_reason'] ?? ''));
  $pid = isset($a['p_id']) && $a['p_id'] !== null && $a['p_id'] !== '' ? (int)$a['p_id'] : null;
  return tx(function () use ($action, $data, $reason, $pid) {
    $me = me_name(); $now = now_utc();
    if ($pid === null) {
      if (!in_array($action, ['draft', 'confirm'], true)) throw new ApiError('ไม่พบใบฝากส่ง');
      q("INSERT INTO dispatches (status, dispatch_date, created_by, created_by_name, created_at) VALUES ('draft', ?, ?, ?, ?)", [bkk_parts()['ce'], me_id(), $me, $now]);
      $pid = (int)db()->lastInsertId();
    }
    $d = q_one('SELECT * FROM dispatches WHERE id = ? FOR UPDATE', [$pid]);
    if (!$d) throw new ApiError('ไม่พบใบฝากส่ง (อาจถูกลบหรือยืนยันไปแล้ว)');
    $before = null;
    if (in_array($action, ['draft', 'confirm', 'discard'], true)) {
      if ($d['status'] !== 'draft') throw new ApiError('ใบฝากส่งนี้ยืนยันแล้ว — แก้ไขได้จากหน้าประวัติใบฝากส่ง (ต้องระบุเหตุผล)');
      if ((string)$d['created_by'] !== (string)me_id() && !is_admin()) throw new ApiError('รายการรอยืนยันนี้เป็นของผู้ใช้อื่น');
      if ($action === 'discard') { q('DELETE FROM dispatches WHERE id = ?', [$pid]); return []; }
    } else {
      if ($d['status'] !== 'confirmed') throw new ApiError('แก้ไข/ยกเลิกได้เฉพาะใบฝากส่งที่ยืนยันแล้ว');
      if ($reason === '') throw new ApiError('กรุณาระบุเหตุผลการแก้ไข');
      $before = dispatch_snapshot($pid);
      if ($action === 'cancel') {
        q("UPDATE dispatches SET status = 'cancelled', cancel_reason = ?, updated_at = ?, updated_by_name = ?, edit_count = edit_count + 1 WHERE id = ?", [$reason, $now, $me, $pid]);
        dispatch_log($pid, 'cancel', $reason, $before);
        return fetch_rows('dispatches', 'SELECT * FROM dispatches WHERE id = ?', [$pid]);
      }
    }

    // ---- items (replace the whole list when given) ----
    if (array_key_exists('items', $data)) {
      if (!is_array($data['items'])) throw new ApiError('รายการไม่ถูกต้อง');
      $seen = []; $dups = []; $rows = [];
      foreach (array_values($data['items']) as $k => $it) {
        $it = (array)$it;
        $svc = (string)($it['service'] ?? '');
        $no = strtoupper(trim((string)($it['tracking_no'] ?? '')));
        $name = trim((string)($it['recipient_name'] ?? ''));
        if (!in_array($svc, ['registered', 'ems'], true)) throw new ApiError('ประเภทบริการต้องเป็น ลงทะเบียน หรือ EMS');
        if (!preg_match('/^[A-Z]{2}\d{9}[A-Z]{2}$/', $no)) throw new ApiError('เลขที่บริการ "' . ($it['tracking_no'] ?? '') . '" ไม่ถูกต้อง (13 หลัก เช่น RJ310847607TH)');
        if ($name === '') throw new ApiError("กรุณาระบุผู้รับของเลขที่ $no");
        if (isset($seen[$no])) $dups[$no] = 1;
        $seen[$no] = 1;
        $cid = (int)($it['customer_id'] ?? 0);
        $t = function ($k) use ($it) { $v = trim((string)($it[$k] ?? '')); return $v === '' ? null : $v; };
        $rows[] = [$pid, $k + 1, $cid > 0 ? $cid : null, $t('customer_code'), $name, $t('postcode'), $svc, $no, $t('sender_refs'), $t('scanned_by_name') ?? $me, $now];
      }
      if ($dups) throw new ApiError('เลขที่บริการซ้ำในใบฝากส่งเดียวกัน: ' . implode(', ', array_keys($dups)));
      q('DELETE FROM dispatch_items WHERE dispatch_id = ?', [$pid]);
      foreach ($rows as $r) {
        if ($r[2] !== null && !q_val('SELECT COUNT(*) FROM customers WHERE id = ?', [$r[2]])) $r[2] = null; // recipient deleted meanwhile
        q('INSERT INTO dispatch_items (dispatch_id, seq, customer_id, customer_code, recipient_name, postcode, service, tracking_no, sender_refs, scanned_by_name, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)', $r);
      }
    }

    // ---- header ----
    $date = !empty($data['dispatch_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$data['dispatch_date']) ? (string)$data['dispatch_date'] : substr((string)$d['dispatch_date'], 0, 10);
    $round = array_key_exists('round_no', $data) ? (($data['round_no'] === null || $data['round_no'] === '') ? null : (int)$data['round_no']) : ($d['round_no'] === null ? null : (int)$d['round_no']);
    $signer = array_key_exists('signer_id', $data) ? (trim((string)$data['signer_id']) ?: null) : $d['signer_id'];
    $note = array_key_exists('note', $data) ? (trim((string)$data['note']) ?: null) : $d['note'];
    if (in_array($action, ['confirm', 'edit'], true)) {
      if (!(int)q_val('SELECT COUNT(*) FROM dispatch_items WHERE dispatch_id = ?', [$pid])) throw new ApiError('ยังไม่มีรายการในใบฝากส่ง');
      $other = q_all("SELECT DISTINCT i.tracking_no, o.dispatch_date, o.round_no FROM dispatch_items i JOIN dispatches o ON o.id = i.dispatch_id
        WHERE o.status = 'confirmed' AND o.id <> ? AND i.tracking_no IN (SELECT tracking_no FROM dispatch_items WHERE dispatch_id = ?)", [$pid, $pid]);
      if ($other) throw new ApiError('เลขที่บริการนี้อยู่ในใบฝากส่งอื่นแล้ว: ' . implode(', ', array_map(function ($r) {
        [$y, $m, $dd] = explode('-', substr((string)$r['dispatch_date'], 0, 10));
        return $r['tracking_no'] . " (ใบฝากส่งวันที่ $dd/$m/" . ((int)$y + 543) . ($r['round_no'] !== null ? ' ครั้งที่ ' . $r['round_no'] : '') . ')';
      }, $other)));
      if (!$signer) $signer = me_id();
      if ($round === null && $action === 'confirm') {
        $round = (int)q_val("SELECT COALESCE(MAX(round_no), 0) + 1 FROM dispatches WHERE status = 'confirmed' AND DATE_FORMAT(dispatch_date, '%Y-%m') = ?", [substr($date, 0, 7)]);
      }
    }
    $sname = null; $spos = null;
    if ($signer) {
      $s = q_one('SELECT p.full_name, p.email, s.sign_name, s.position FROM profiles p LEFT JOIN user_signatures s ON s.user_id = p.id WHERE p.id = ?', [$signer]);
      if ($s) { $sname = trim((string)$s['sign_name']) ?: ($s['full_name'] ?: $s['email']); $spos = trim((string)$s['position']) ?: null; }
    }
    $cnt = q_one("SELECT COUNT(*) n, COALESCE(SUM(service = 'registered'), 0) r, COALESCE(SUM(service = 'ems'), 0) e FROM dispatch_items WHERE dispatch_id = ?", [$pid]);
    $confirm = $action === 'confirm';
    q('UPDATE dispatches SET dispatch_date = ?, round_no = ?, note = ?, signer_id = ?, signer_name = ?, signer_position = ?, item_count = ?, registered_count = ?, ems_count = ?,
        status = ' . ($confirm ? "'confirmed'" : 'status') . ', confirmed_at = ' . ($confirm ? '?' : 'confirmed_at') . ', confirmed_by_name = ' . ($confirm ? '?' : 'confirmed_by_name') . ',
        edit_count = edit_count + ?, updated_at = ?, updated_by_name = ? WHERE id = ?',
      array_merge([$date, $round, $note, $signer, $sname, $spos, (int)$cnt['n'], (int)$cnt['r'], (int)$cnt['e']], $confirm ? [$now, $me] : [], [$action === 'edit' ? 1 : 0, $now, $me, $pid]));
    if (in_array($action, ['confirm', 'edit'], true)) dispatch_log($pid, $action, $reason !== '' ? $reason : null, $before);
    return fetch_rows('dispatches', 'SELECT * FROM dispatches WHERE id = ?', [$pid]);
  });
}
