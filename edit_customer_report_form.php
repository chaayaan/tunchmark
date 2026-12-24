<?php
require 'auth.php';
require 'mydb.php';

// ══════════════════════════════════════════════════════════════════════════
//  HUID HELPERS (same logic as the create report pages)
//  6-char code from a 57-symbol safe charset. Capacity: 57^6 codes.
// ══════════════════════════════════════════════════════════════════════════
if (!defined('HUID_CHARSET')) define('HUID_CHARSET', '23456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz');
if (!defined('HUID_LENGTH'))  define('HUID_LENGTH', 6);
if (!defined('HALLMARK_MAX_PHOTOS')) define('HALLMARK_MAX_PHOTOS', 3);

if (!function_exists('numberToHuid')) {
    function numberToHuid($number, $charset = HUID_CHARSET, $length = HUID_LENGTH) {
        $base = strlen($charset);
        if ($number < 1 || $number >= pow($base, $length)) {
            throw new RuntimeException("Report id {$number} is out of HUID range.");
        }
        $huid = '';
        for ($i = 0; $i < $length; $i++) {
            $huid = $charset[$number % $base] . $huid;
            $number = intdiv($number, $base);
        }
        return $huid;
    }
}

if (!function_exists('assignHuid')) {
    /** Writes the HUID for an existing report row and verifies it. Throws on failure. */
    function assignHuid($conn, $report_id) {
        $huid = numberToHuid($report_id);
        $stmt = mysqli_prepare($conn, "UPDATE customer_reports SET huid = ? WHERE id = ?");
        if (!$stmt) throw new RuntimeException('HUID prepare failed: ' . mysqli_error($conn));
        mysqli_stmt_bind_param($stmt, "si", $huid, $report_id);
        if (!mysqli_stmt_execute($stmt)) {
            $err = mysqli_stmt_error($stmt);
            mysqli_stmt_close($stmt);
            throw new RuntimeException('HUID update failed: ' . $err);
        }
        mysqli_stmt_close($stmt);

        $chk = mysqli_prepare($conn, "SELECT huid FROM customer_reports WHERE id = ?");
        mysqli_stmt_bind_param($chk, "i", $report_id);
        mysqli_stmt_execute($chk);
        $row = mysqli_fetch_assoc(mysqli_stmt_get_result($chk));
        mysqli_stmt_close($chk);
        if (!$row || $row['huid'] !== $huid) {
            throw new RuntimeException("HUID was not stored for report {$report_id}.");
        }
        return $huid;
    }
}

$GOLD_ELEMENTS   = ['Silver','Platinum','Bismuth','Copper','Palladium','Nickel','Zinc','Antimony','Indium','Cadmium','Iron','Titanium','Iridium','Tin','Ruthenium','Rhodium','Lead','Vanadium','Cobalt','Osmium','Manganese'];
$SILVER_ELEMENTS = ['Copper','Palladium','Nickel','Zinc','Antimony','Indium','Cadmium','Iron','Titanium','Iridium','Tin','Ruthenium','Rhodium','Lead','Vanadium','Cobalt','Osmium','Manganese'];
$ALL_ELEMENT_COLUMNS = ['silver','platinum','bismuth','copper','palladium','nickel','zinc','antimony','indium','cadmium','iron','titanium','iridium','tin','ruthenium','rhodium','lead','vanadium','cobalt','osmium','manganese','germanium','tungsten','gallium','rhenium'];

// ── Fetch report ───────────────────────────────────────────────────────────
$report_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$stmt = mysqli_prepare($conn, "SELECT * FROM customer_reports WHERE id = ?");
mysqli_stmt_bind_param($stmt, "i", $report_id);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
mysqli_stmt_close($stmt);

if (mysqli_num_rows($result) == 0) {
    header('Location: view_customer_reports.php');
    exit();
}
$report = mysqli_fetch_assoc($result);

$isHallmark = stripos($report['service_name'], 'hallmark') !== false;
$isSilver   = stripos($report['item_name'], 'silver') !== false
           || strpos($report['item_name'], 'চাঁদি') !== false
           || stripos($report['item_name'], 'rupa')  !== false;

// ── Load existing images ───────────────────────────────────────────────────
// Returns ['hallmark'=>['num'=>path], 'tunch'=>['1'=>path,'2'=>path]]
function loadExistingImages($conn, $report_id) {
    $imgs = [];
    $s = mysqli_prepare($conn,
        "SELECT img_type, img_number, img_path FROM report_images WHERE report_id = ? ORDER BY img_number ASC");
    mysqli_stmt_bind_param($s, 'i', $report_id);
    mysqli_stmt_execute($s);
    $r = mysqli_stmt_get_result($s);
    while ($row = mysqli_fetch_assoc($r)) {
        $imgs[$row['img_type']][$row['img_number']] = $row['img_path'];
    }
    mysqli_stmt_close($s);
    return $imgs;
}

$existingImages = loadExistingImages($conn, $report_id);

$upload_error = null;

// ── Generate HUID (fallback when a report was saved without one) ───────────
$huid_expected = null;
try { $huid_expected = numberToHuid($report_id); } catch (Throwable $e) { $huid_error = $e->getMessage(); }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'generate_huid') {
    try {
        assignHuid($conn, $report_id);
        header('Location: ' . ($isHallmark ? 'create_hallmark_report.php' : 'create_tunch_report.php')
               . '?report_id=' . $report_id);
        exit();
    } catch (Throwable $e) {
        error_log('Edit page HUID generate failed (report ' . $report_id . '): ' . $e->getMessage());
        $error_message = 'HUID could not be generated: ' . $e->getMessage();
    }
}

// ── Handle form submission ─────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') !== 'generate_huid') {
    $customer_name = trim($_POST['customer_name']);
    $address       = trim($_POST['address']       ?? '');
    $manufacturer  = trim($_POST['manufacturer']  ?? '');
    $quantity      = max(1, (int)($_POST['quantity'] ?? 1));
    $hallmark      = trim($_POST['hallmark']      ?? '');
    // Blank or invalid weight keeps the saved one
    $weight        = floatval($_POST['weight'] ?? 0);
    if ($weight <= 0) $weight = $report['weight'];
    // Remarks field exists on the hallmark form only; other reports keep what they have
    $remarks       = isset($_POST['remarks']) ? (trim($_POST['remarks']) ?: null) : ($report['remarks'] ?? null);

    $gold_purity_percent   = null;
    $silver_purity_percent = null;
    if (!$isHallmark) {
        $purityRaw = floatval($_POST['purity_percent'] ?? 0);
        if ($isSilver) $silver_purity_percent = $purityRaw ?: null;
        else            $gold_purity_percent   = $purityRaw ?: null;
    }
    $karat     = $isHallmark ? null : (floatval($_POST['karat']     ?? 0) ?: null);
    $gold_val  = $isHallmark ? null : (floatval($_POST['gold_val']  ?? 0) ?: null);
    $joint_val = $isHallmark ? null : (floatval($_POST['joint_val'] ?? 0) ?: null);

    $elementSetClauses = []; $elementVals = []; $elementTypes = '';
    foreach ($ALL_ELEMENT_COLUMNS as $col) {
        $raw = $_POST['elem_' . $col] ?? '';
        $val = ($raw === '' || $raw === '--------') ? null : floatval($raw);
        $elementSetClauses[] = "`$col` = ?";
        $elementVals[]       = $val;
        $elementTypes       .= 'd';
    }

    // ── Image upload ──────────────────────────────────────────────────────
    $allowed_types = ['image/jpeg','image/jpg','image/png','image/webp'];
    $max_size      = 45 * 1024;  // tunch: 45 KB — client compresses to 30-40 KB, this is a small safety buffer
    $hm_max_size   = 500 * 1024; // hallmark: 500 KB — client saves a 1080×1080 JPEG (see hallmark_photo.js)
    $photo_paths   = []; // new files already moved into uploads/
    $slots_to_drop = []; // slot numbers whose old photo is removed or replaced

    $imgType     = $isHallmark ? 'hallmark' : 'tunch';
    $photoPrefix = $isHallmark ? 'photo_h_' : 'photo_';
    $removeKey   = $isHallmark ? 'remove_photo_hallmark_' : 'remove_photo_';
    $slotLimit   = $isHallmark ? $hm_max_size : $max_size;
    $relDir      = "uploads/{$imgType}_reports/";
    $ext_map     = ['image/jpeg'=>'jpg','image/jpg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];

    // Save the new files first. Old photos are deleted only after everything is stored.
    for ($n = 1; $n <= ($isHallmark ? HALLMARK_MAX_PHOTOS : 2); $n++) {
        $removeFlag = $_POST[$removeKey . $n] ?? '';   // '' keep | '1' remove | 'replace' new photo chosen
        $file       = $_FILES[$photoPrefix . $n] ?? null;

        if (!$file || $file['error'] === UPLOAD_ERR_NO_FILE) {
            if ($removeFlag === 'replace') { $upload_error = "The new photo $n was not received, so the old photo was kept. Please select it again."; break; }
            if ($removeFlag === '1') $slots_to_drop[] = $n;
            continue;
        }
        if ($file['error'] !== UPLOAD_ERR_OK) { $upload_error = "Upload error on photo $n (code {$file['error']})."; break; }
        if ($file['size'] > $slotLimit)       { $upload_error = "Photo $n is too large (max " . ($slotLimit / 1024) . " KB). Please re-select or re-capture the photo."; break; }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime  = $finfo->file($file['tmp_name']);
        if (!in_array($mime, $allowed_types)) { $upload_error = "Photo $n: only JPG/PNG/WEBP allowed."; break; }

        if (!is_dir(__DIR__ . '/' . $relDir)) mkdir(__DIR__ . '/' . $relDir, 0755, true);
        // Unique name per upload, so browsers never show a cached copy of the old photo
        $relPath = $relDir . "{$imgType}_{$report_id}_{$n}_" . time() . '_' . bin2hex(random_bytes(3)) . '.' . $ext_map[$mime];
        if (!move_uploaded_file($file['tmp_name'], __DIR__ . '/' . $relPath)) { $upload_error = "Could not save photo $n."; break; }
        $photo_paths[]   = ['path' => $relPath, 'num' => $n];
        $slots_to_drop[] = $n;
    }

    if (!$upload_error) {
        $baseClauses = [
            'customer_name         = ?',
            'address               = ?',
            'manufacturer          = ?',
            'quantity              = ?',
            'gold_purity_percent   = ?',
            'silver_purity_percent = ?',
            'karat                 = ?',
            'hallmark              = ?',
            'gold                  = ?',
            'joint                 = ?',
            'remarks               = ?',
            'weight                = ?',
        ];
        $allClauses = array_merge($baseClauses, $elementSetClauses);
        $sql  = "UPDATE customer_reports SET " . implode(', ', $allClauses) . " WHERE id = ?";
        $types  = 'sssidddsddsd' . $elementTypes . 'i';
        $params = array_merge(
            [$customer_name, $address, $manufacturer, $quantity,
             $gold_purity_percent, $silver_purity_percent, $karat, $hallmark, $gold_val, $joint_val, $remarks, $weight],
            $elementVals, [$report_id]
        );
        // Report + photo rows are saved together, or not at all
        $saved = false;
        mysqli_begin_transaction($conn);
        try {
            $run = function($sql, $types, ...$vals) use ($conn) {
                $q = mysqli_prepare($conn, $sql);
                if (!$q) throw new RuntimeException(mysqli_error($conn));
                mysqli_stmt_bind_param($q, $types, ...$vals);
                if (!mysqli_stmt_execute($q)) throw new RuntimeException(mysqli_stmt_error($q));
                mysqli_stmt_close($q);
            };
            $run($sql, $types, ...$params);
            foreach ($slots_to_drop as $num) {
                $run("DELETE FROM report_images WHERE report_id=? AND img_type=? AND img_number=?",
                     'isi', $report_id, $imgType, $num);
            }
            foreach ($photo_paths as $item) {
                $run("INSERT INTO report_images (report_id, img_type, img_number, img_path) VALUES (?,?,?,?)",
                     'isis', $report_id, $imgType, $item['num'], $item['path']);
            }
            if (!mysqli_commit($conn)) throw new RuntimeException(mysqli_error($conn));
            $saved = true;
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            error_log('Edit report ' . $report_id . ' failed: ' . $e->getMessage());
            $error_message = $e->getMessage();
        }

        if ($saved) {
            // Everything is stored — now the old files can go
            foreach ($slots_to_drop as $num) {
                $oldPath = $existingImages[$imgType][$num] ?? null;
                if ($oldPath && is_file(__DIR__ . '/' . $oldPath)) @unlink(__DIR__ . '/' . $oldPath);
            }
            header('Location: view_customer_reports.php');
            exit();
        }
    }

    // Not saved: discard the new files, the old photos are untouched
    foreach ($photo_paths as $item) @unlink(__DIR__ . '/' . $item['path']);

    // Re-populate on error — reload fresh image state
    $existingImages = loadExistingImages($conn, $report_id);
    $report['customer_name']         = $customer_name;
    $report['address']               = $address;
    $report['manufacturer']          = $manufacturer;
    $report['quantity']              = $quantity;
    $report['gold_purity_percent']   = $gold_purity_percent;
    $report['silver_purity_percent'] = $silver_purity_percent;
    $report['karat']                 = $karat;
    $report['hallmark']              = $hallmark;
    $report['gold']                  = $gold_val;
    $report['joint']                 = $joint_val;
    foreach ($ALL_ELEMENT_COLUMNS as $col) {
        $raw = $_POST['elem_' . $col] ?? '';
        $report[$col] = ($raw === '' || $raw === '--------') ? null : floatval($raw);
    }
}

$purityValue = $isSilver ? $report['silver_purity_percent'] : $report['gold_purity_percent'];
$purityLabel = $isSilver ? 'Silver Purity' : 'Gold Purity';

$elemOrder = ['silver','copper','zinc','cadmium','iridium','rhodium','cobalt',
              'germanium','palladium','platinum','iron','tin','lead','gallium',
              'bismuth','nickel','indium','tungsten','ruthenium','rhenium','osmium',
              'antimony','titanium','vanadium','manganese'];

require_once 'navbar.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Edit Report #<?= $report_id ?> — Rajaiswari</title>
    <link rel="icon" type="image/png" href="favicon.png">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.2/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600;700&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg:#f1f3f6; --surface:#ffffff; --s2:#fafbfc;
            --border:#e4e7ec; --bsoft:#f0f1f3;
            --t1:#111827; --t2:#374151; --t3:#6b7280; --t4:#9ca3af;
            --blue:#2563eb;   --blue-bg:#eff6ff;   --blue-b:#bfdbfe;
            --green:#059669;  --green-bg:#ecfdf5;  --green-b:#a7f3d0;
            --amber:#d97706;  --amber-bg:#fffbeb;  --amber-b:#fde68a;
            --red:#dc2626;    --red-bg:#fef2f2;    --red-b:#fecaca;
            --violet:#7c3aed; --violet-bg:#f5f3ff; --violet-b:#ddd6fe;
            --cyan:#0891b2;   --cyan-bg:#ecfeff;   --cyan-b:#a5f3fc;
            --r:10px; --rs:6px;
            --sh:0 1px 3px rgba(0,0,0,.06),0 1px 2px rgba(0,0,0,.04);
        }
        *,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
        body{font-family:'DM Sans',sans-serif;font-size:14px;background:var(--bg);color:var(--t1);-webkit-font-smoothing:antialiased;min-height:100vh;}
        .page-shell{margin-left:200px;min-height:100vh;display:flex;flex-direction:column;}
        .top-bar{position:sticky;top:0;z-index:200;height:54px;background:var(--surface);border-bottom:1px solid var(--border);box-shadow:var(--sh);display:flex;align-items:center;padding:0 22px;gap:12px;flex-shrink:0;}
        .tb-ico{width:32px;height:32px;border-radius:8px;display:flex;align-items:center;justify-content:center;font-size:13px;flex-shrink:0;}
        .tb-ico-vi{background:var(--violet-bg);color:var(--violet);}
        .tb-ico-am{background:var(--amber-bg);color:var(--amber);}
        .tb-ico-cy{background:var(--cyan-bg);color:var(--cyan);}
        .field-grid-3{display:grid;grid-template-columns:repeat(3,1fr);gap:14px;}
        @media(max-width:700px){.field-grid-3{grid-template-columns:1fr;}}
        .hallmark-main{flex:1;padding:20px 22px 60px;display:flex;flex-direction:column;gap:14px;max-width:860px;}
        .tb-title{font-size:1.0625rem;font-weight:700;color:var(--t1);}
        .tb-sub{font-size:.78rem;color:var(--t4);}
        .tb-right{margin-left:auto;display:flex;gap:7px;align-items:center;}
        .type-chip{display:inline-flex;align-items:center;gap:5px;padding:3px 10px;border-radius:20px;font-size:.72rem;font-weight:700;letter-spacing:.04em;}
        .chip-hallmark{background:var(--amber-bg);color:var(--amber);border:1px solid var(--amber-b);}
        .chip-tunch{background:var(--violet-bg);color:var(--violet);border:1px solid var(--violet-b);}
        .chip-silver{background:var(--cyan-bg);color:var(--cyan);border:1px solid var(--cyan-b);}
        .btn-pos{display:inline-flex;align-items:center;gap:6px;height:34px;padding:0 14px;border:none;border-radius:var(--rs);font-family:inherit;font-size:.8125rem;font-weight:600;cursor:pointer;transition:all .15s;text-decoration:none;white-space:nowrap;}
        .btn-ghost{background:var(--surface);color:var(--t2);border:1.5px solid var(--border);}
        .btn-ghost:hover{background:var(--s2);border-color:#9ca3af;color:var(--t1);}
        .btn-blue{background:var(--blue);color:#fff;} .btn-blue:hover{background:#1d4ed8;}
        .btn-green{background:var(--green);color:#fff;} .btn-green:hover{background:#047857;}
        .btn-amber{background:var(--amber);color:#fff;} .btn-amber:hover{background:#b45309;}
        .btn-violet{background:var(--violet);color:#fff;} .btn-violet:hover{background:#6d28d9;}
        .btn-red{background:var(--red);color:#fff;border:none;} .btn-red:hover{background:#b91c1c;}
        .split-body{padding:18px 16px 60px;}
        .split-left{display:flex;flex-direction:column;gap:14px;}
        .split-right{display:flex;flex-direction:column;gap:14px;}
        .col-divider{border-left:2px solid var(--border);}
        .single-body{padding:18px 16px 60px;max-width:780px;}
        .sec{background:var(--surface);border:1px solid var(--border);border-radius:var(--r);box-shadow:var(--sh);overflow:hidden;}
        .sec-hd{display:flex;align-items:center;gap:9px;padding:11px 18px;background:var(--s2);border-bottom:1px solid var(--bsoft);}
        .sec-ico{width:26px;height:26px;border-radius:var(--rs);display:flex;align-items:center;justify-content:center;font-size:11px;flex-shrink:0;}
        .si-vi{background:var(--violet-bg);color:var(--violet);}
        .si-bl{background:var(--blue-bg);color:var(--blue);}
        .si-am{background:var(--amber-bg);color:var(--amber);}
        .si-gr{background:var(--green-bg);color:var(--green);}
        .si-cy{background:var(--cyan-bg);color:var(--cyan);}
        .sec-title{font-size:.875rem;font-weight:700;color:var(--t1);}
        .sec-title-note{margin-left:auto;font-size:.75rem;font-weight:600;}
        .note-ed{color:var(--amber);}
        .note-ro{color:var(--t4);font-weight:500;}
        .sec-body{padding:18px;}
        .pos-alert{display:flex;align-items:flex-start;gap:10px;padding:12px 16px;border-radius:var(--rs);font-size:.875rem;font-weight:500;}
        .pos-alert.danger{background:var(--red-bg);border:1px solid var(--red-b);border-left:3px solid var(--red);color:#991b1b;}
        .pos-alert.amber{background:var(--amber-bg);border:1px solid var(--amber-b);border-left:3px solid var(--amber);color:#92400e;}
        .lbl{display:block;font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:var(--t3);margin-bottom:5px;}
        .req{color:var(--red);margin-left:2px;}
        .fc{width:100%;height:36px;padding:0 10px;border:1.5px solid var(--border);border-radius:var(--rs);font-family:inherit;font-size:.875rem;color:var(--t2);background:var(--surface);outline:none;transition:border-color .15s,box-shadow .15s;}
        .fc:focus{border-color:var(--blue);box-shadow:0 0 0 3px rgba(37,99,235,.1);}
        .fc.editable{background:var(--amber-bg);border-color:var(--amber-b);}
        .fc.editable:focus{border-color:var(--amber);box-shadow:0 0 0 3px rgba(217,119,6,.1);}
        .fc.readonly{background:var(--s2);color:var(--t3);cursor:default;border-color:var(--bsoft);}
        textarea.fc{height:auto;padding:8px 10px;resize:vertical;}
        .xrf-textarea{font-family:'DM Mono',monospace;font-size:12px;line-height:1.6;}
        .parse-btn{margin-top:8px;}
        .form-actions{display:flex;justify-content:flex-end;gap:8px;padding:14px 18px;background:var(--s2);border-top:1px solid var(--border);}
        .hallmark-input{width:100%;height:56px;padding:0 14px;border:2px solid var(--amber-b);border-radius:var(--rs);font-family:'DM Mono',monospace;font-size:1.5rem;font-weight:800;color:var(--t1);letter-spacing:.06em;outline:none;transition:border-color .15s,box-shadow .15s;text-align:center;background:var(--amber-bg);}
        .hallmark-input:focus{border-color:var(--amber);box-shadow:0 0 0 3px rgba(217,119,6,.12);}

        /* ── Photo slot (existing image parts — unchanged) ── */
        .photo-slot{display:flex;flex-direction:column;gap:8px;}
        .existing-img-wrap{position:relative;display:inline-block;border-radius:var(--rs);overflow:hidden;border:1px solid var(--border);}
        .existing-img-wrap img{display:block;width:100%;height:120px;object-fit:cover;}
        .existing-img-wrap.marked::after{content:'';position:absolute;inset:0;background:rgba(220,38,38,.45);}
        .existing-img-wrap.marked img{opacity:.4;}
        .img-remove-btn{display:inline-flex;align-items:center;gap:5px;height:28px;padding:0 10px;border:none;border-radius:var(--rs);font-family:inherit;font-size:.75rem;font-weight:600;cursor:pointer;transition:all .15s;}
        .img-remove-btn.remove{background:var(--red-bg);color:var(--red);border:1px solid var(--red-b);}
        .img-remove-btn.remove:hover{background:var(--red);color:#fff;}
        .img-remove-btn.undo{background:var(--green-bg);color:var(--green);border:1px solid var(--green-b);}
        .img-remove-btn.undo:hover{background:var(--green);color:#fff;}

        /* ── Drag & Drop zones (NEW — replaces .new-file-wrap + .photo-preview) ── */
        .dz-wrap{display:flex;flex-direction:column;gap:6px;}
        .hm-photo-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:14px;}
        .hm-photo-grid .photo-slot{min-width:0;}
        @media(max-width:700px){.hm-photo-grid{grid-template-columns:1fr;}}
        .drop-zone{
            position:relative;display:flex;flex-direction:column;
            align-items:center;justify-content:center;gap:6px;
            height:130px;border:2px dashed var(--border);border-radius:var(--rs);
            cursor:pointer;background:var(--s2);transition:border-color .15s,background .15s;
            overflow:hidden;
        }
        .drop-zone:hover,.drop-zone.dz-over{border-color:var(--violet);background:var(--violet-bg);}
        .drop-zone.dz-cyan:hover,.drop-zone.dz-cyan.dz-over{border-color:var(--cyan);background:var(--cyan-bg);}
        .drop-zone.dz-over{border-style:solid;}
        .drop-zone.has-file{border-style:solid;border-color:var(--green-b);background:var(--green-bg);}
        .drop-zone.has-file .dz-placeholder{display:none;}
        .dz-placeholder{display:flex;flex-direction:column;align-items:center;gap:4px;pointer-events:none;}
        .dz-placeholder i{font-size:1.5rem;color:var(--t4);}
        .dz-placeholder span{font-size:.75rem;color:var(--t3);font-weight:600;}
        .dz-placeholder small{font-size:.68rem;color:var(--t4);}
        .dz-preview{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;display:none;border-radius:calc(var(--rs) - 2px);}
        .drop-zone.has-file .dz-preview{display:block;}
        .dz-clear{position:absolute;top:5px;right:5px;width:22px;height:22px;border-radius:50%;background:rgba(220,38,38,.85);border:none;color:#fff;font-size:9px;cursor:pointer;display:none;align-items:center;justify-content:center;z-index:10;}
        .drop-zone.has-file .dz-clear{display:flex;}
        .dz-input{display:none;}
        .dz-compressing-overlay{
            position:absolute;inset:0;display:none;flex-direction:column;
            align-items:center;justify-content:center;gap:6px;
            background:rgba(255,255,255,.92);z-index:20;
        }
        .dz-compressing-overlay i{font-size:1.3rem;color:var(--violet);}
        .dz-compressing-overlay span{font-size:.75rem;font-weight:600;color:var(--t3);}
        .drop-zone.dz-compressing .dz-compressing-overlay{display:flex;}
        .drop-zone.dz-cyan .dz-compressing-overlay i{color:var(--cyan);}

        /* ── Webcam capture ── */
        .btn-webcam{
            display:inline-flex;align-items:center;gap:6px;
            height:32px;padding:0 12px;margin-top:8px;
            border:1.5px solid var(--border);border-radius:var(--rs);
            background:var(--surface);color:var(--t2);
            font-family:inherit;font-size:.78rem;font-weight:600;
            cursor:pointer;transition:all .15s;
        }
        .btn-webcam:hover{background:var(--s2);border-color:#9ca3af;color:var(--t1);}
        .btn-webcam i{font-size:.7rem;color:var(--violet);}
        .dz-cyan + .btn-webcam i,.btn-webcam.webcam-cyan i{color:var(--cyan);}

        /* Hide webcam button on touch/mobile devices — they use native camera input instead */
        @media (max-width:768px), (pointer:coarse){
            .btn-webcam{display:none;}
        }

        .cam-modal{
            display:none;position:fixed;inset:0;background:rgba(17,24,39,.65);
            z-index:1000;align-items:center;justify-content:center;padding:16px;
        }
        .cam-modal.open{display:flex;}
        .cam-box{
            background:#fff;border-radius:var(--r);padding:16px;
            max-width:460px;width:100%;box-shadow:0 10px 40px rgba(0,0,0,.25);
        }
        .cam-box-hd{display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;}
        .cam-box-hd span{font-size:.875rem;font-weight:700;color:var(--t1);}
        .cam-box-hd i{cursor:pointer;color:var(--t4);font-size:1rem;}
        .cam-box-hd i:hover{color:var(--t1);}
        #camVideo{
            width:100%;border-radius:var(--rs);background:#111;
            display:block;max-height:340px;object-fit:cover;
        }
        /* Hallmark: square preview = exactly the 1:1 area that gets saved */
        #camVideo.hm-square{max-width:380px;max-height:none;margin:0 auto;aspect-ratio:1/1;outline:2px solid var(--cyan);outline-offset:-2px;}
        .cam-hint{display:none;font-size:.75rem;color:var(--t3);text-align:center;margin-top:8px;}
        .cam-hint.show{display:block;}
        .cam-box-actions{display:flex;gap:8px;justify-content:flex-end;margin-top:12px;}
        .cam-error{
            display:none;padding:10px 12px;border-radius:var(--rs);
            background:var(--red-bg);border:1px solid var(--red-b);color:#991b1b;
            font-size:.8rem;margin-bottom:10px;
        }
        .cam-error.show{display:block;}

        @media(max-width:991.98px){
            .page-shell{margin-left:0;}
            .top-bar{top:52px;}
            .col-divider{border-left:none;border-top:2px solid var(--border);padding-top:14px;margin-top:0;}
            .single-body{max-width:100%;}
        }
        @media print{.page-shell{margin-left:0;}.split-body,.single-body{display:none!important;}}
    </style>
</head>
<body>
<div class="page-shell">

<!-- ══ TOP BAR ══ -->
<header class="top-bar">
    <div class="tb-ico <?= $isHallmark ? 'tb-ico-cy' : 'tb-ico-vi' ?>">
        <i class="fas <?= $isHallmark ? 'fa-stamp' : 'fa-pen-to-square' ?>"></i>
    </div>
    <div>
        <div class="tb-title">Edit <?= $isHallmark ? 'Hallmark' : 'Tunch' ?> Report</div>
        <div class="tb-sub">
            <?= $isHallmark ? 'Update customer details and hallmark value' : 'Update purity, element composition and XRF data' ?>
        </div>
    </div>
    <div class="tb-right">
        <?php if ($isHallmark): ?>
            <span class="type-chip chip-hallmark"><i class="fas fa-stamp" style="font-size:.55rem;"></i> Hallmark</span>
        <?php elseif ($isSilver): ?>
            <span class="type-chip chip-silver"><i class="fas fa-flask" style="font-size:.55rem;"></i> Tunch · Silver</span>
        <?php else: ?>
            <span class="type-chip chip-tunch"><i class="fas fa-flask" style="font-size:.55rem;"></i> Tunch · Gold</span>
        <?php endif; ?>
        <a href="view_customer_reports.php" class="btn-pos btn-ghost">
            <i class="fas fa-arrow-left" style="font-size:.6rem;"></i> Back
        </a>
        <a href="<?= $isHallmark ? 'create_hallmark_report.php' : 'create_tunch_report.php' ?>?report_id=<?= $report_id ?>" class="btn-pos btn-ghost">
            <i class="fas fa-eye" style="font-size:.6rem;"></i> View Report
        </a>
    </div>
</header>

<?php if (isset($error_message) || $upload_error): ?>
<div style="padding:14px 16px 0;">
    <div class="pos-alert danger">
        <i class="fas fa-circle-xmark" style="font-size:.9rem;flex-shrink:0;margin-top:1px;"></i>
        <?= htmlspecialchars($error_message ?? $upload_error) ?>
    </div>
</div>
<?php endif; ?>


<?php /* ══ HUID CARD ══ */ ?>
<?php
    $huid_saved = trim((string)($report['huid'] ?? ''));
    $huid_ok    = ($huid_expected !== null && $huid_saved === $huid_expected);
    $view_url   = ($isHallmark ? 'create_hallmark_report.php' : 'create_tunch_report.php') . '?report_id=' . $report_id;
?>
<form method="POST" id="huidForm"><input type="hidden" name="action" value="generate_huid"></form>
<div style="padding:14px 16px 0;">
    <div style="display:flex;flex-wrap:wrap;align-items:center;gap:10px 22px;padding:10px 14px;border-radius:var(--rs);border:2px solid <?= $huid_ok ? 'var(--green)' : 'var(--amber)' ?>;background:<?= $huid_ok ? 'var(--green-bg)' : 'rgba(245,158,11,.10)' ?>;">
        <span style="font-size:.8rem;color:var(--t2);">
            <i class="fas fa-fingerprint" style="font-size:.75rem;"></i> HUID
        </span>
        <span style="font-size:.8rem;color:var(--t2);">Saved:
            <strong style="font-family:'DM Mono',monospace;color:var(--t1);"><?= $huid_saved !== '' ? htmlspecialchars($huid_saved) : 'Not generated' ?></strong>
        </span>
        <?php if ($huid_expected !== null): ?>
        <span style="font-size:.8rem;color:var(--t2);">Will be:
            <strong style="font-family:'DM Mono',monospace;color:var(--t1);"><?= htmlspecialchars($huid_expected) ?></strong>
        </span>
        <?php endif; ?>
        <span style="margin-left:auto;">
        <?php if ($huid_ok): ?>
            <span style="font-size:.78rem;color:var(--green);font-weight:600;"><i class="fas fa-circle-check"></i> HUID is set</span>
        <?php elseif ($huid_expected !== null): ?>
            <button type="submit" form="huidForm" class="btn-pos btn-green" style="height:34px;font-size:.82rem;"
                    onclick="return confirm('Generate HUID <?= htmlspecialchars($huid_expected) ?> for report #<?= $report_id ?> and open the report?');">
                <i class="fas fa-wand-magic-sparkles" style="font-size:.7rem;"></i> Generate HUID
            </button>
        <?php endif; ?>
        </span>
    </div>
</div>

<?php /* ══ HALLMARK BRANCH ══ */ ?>
<?php if ($isHallmark): ?>
<div class="hallmark-main">
<form method="POST" id="editForm" enctype="multipart/form-data">

    <!-- Step 1 — Order Info -->
    <div class="sec">
        <div class="sec-hd">
            <span class="sec-ico si-cy"><i class="fas fa-lock"></i></span>
            <span class="sec-title">Step 1 — Order Information</span>
            <span style="margin-left:auto;font-size:.75rem;color:var(--t4);font-weight:500;">
                <i class="fas fa-lock" style="font-size:.55rem;"></i> Read-only
            </span>
        </div>
        <div class="sec-body">
            <div style="display:flex;flex-wrap:wrap;gap:8px 20px;padding:8px 12px;border:2px solid var(--green);background:var(--green-bg);border-radius:var(--rs);">
                <span style="font-size:.8rem;color:var(--t2);">
                    <strong style="color:var(--t1);"><?= htmlspecialchars($report['item_name']) ?></strong>
                </span>
                <span style="font-size:.8rem;color:var(--t2);">
                    Bill No: <strong style="color:var(--t1);"><?= htmlspecialchars($report['order_id']) ?></strong>
                </span>
                <span style="font-size:.8rem;color:var(--t2);">
                    Report ID: <strong style="color:var(--t1);font-family:'DM Mono',monospace;">#<?= $report_id ?></strong>
                </span>
                <span style="font-size:.8rem;color:var(--blue);"><?= htmlspecialchars($report['service_name']) ?></span>
            </div>
        </div>
    </div>

    <!-- Step 2 — Customer Information -->
    <div class="sec">
        <div class="sec-hd">
            <span class="sec-ico si-bl"><i class="fas fa-user"></i></span>
            <span class="sec-title">Step 2 — Customer Information</span>
            <span style="margin-left:auto;font-size:.75rem;color:var(--amber);font-weight:600;">
                <i class="fas fa-pen" style="font-size:.6rem;"></i> Editable
            </span>
        </div>
        <div class="sec-body">
            <div class="field-grid-3">
                <div>
                    <label class="lbl">Customer Name <span class="req">*</span></label>
                    <input type="text" name="customer_name" class="fc editable" required
                           value="<?= htmlspecialchars($report['customer_name']) ?>">
                </div>
                <div>
                    <label class="lbl">Manufacturer</label>
                    <input type="text" name="manufacturer" class="fc editable"
                           value="<?= htmlspecialchars($report['manufacturer'] ?? '') ?>"
                           placeholder="e.g. Raj Jewellers">
                </div>
                <div>
                    <label class="lbl">Address</label>
                    <input type="text" name="address" class="fc editable"
                           value="<?= htmlspecialchars($report['address'] ?? '') ?>"
                           placeholder="Customer address">
                </div>
            </div>
        </div>
    </div>

    <!-- Step 3 — Sample Details + Photo -->
    <div class="sec">
        <div class="sec-hd">
            <span class="sec-ico si-am"><i class="fas fa-gem"></i></span>
            <span class="sec-title">Step 3 — Sample Details</span>
        </div>
        <div class="sec-body" style="display:flex;flex-direction:column;gap:18px;">

            <div class="field-grid-3" style="grid-template-columns:repeat(auto-fit,minmax(170px,1fr));">
                <div>
                    <label class="lbl">Item Name</label>
                    <input type="text" class="fc readonly" readonly value="<?= htmlspecialchars($report['item_name']) ?>">
                </div>
                <div>
                    <label class="lbl">Weight (gm) <span class="req">*</span></label>
                    <input type="number" name="weight" class="fc editable" step="0.001" required
                           value="<?= htmlspecialchars($report['weight']) ?>">
                </div>
                <div>
                    <label class="lbl">Remarks</label>
                    <input type="text" name="remarks" class="fc editable" maxlength="100"
                           placeholder="e.g. Gents Ring" value="<?= htmlspecialchars($report['remarks'] ?? '') ?>">
                </div>
                <div>
                    <label class="lbl">Quantity <span class="req">*</span></label>
                    <input type="number" name="quantity" class="fc editable" required min="1"
                           value="<?= htmlspecialchars($report['quantity'] ?: '1') ?>">
                </div>
            </div>

            <div>
                <label class="lbl">Hallmark Value <span class="req">*</span></label>
                <input type="text" name="hallmark" class="hallmark-input" required
                       value="<?= htmlspecialchars($report['hallmark'] ?? '') ?>" placeholder="e.g. 21K RJ">
            </div>

            <!-- Photo slots (hallmark: up to 3 photos) -->
            <div>
                <label class="lbl">Sample Photos
                    <span style="font-weight:400;text-transform:none;letter-spacing:0;color:var(--t4);">
                        Optional · up to <?= HALLMARK_MAX_PHOTOS ?> · any JPG/PNG/WEBP · saved as 1080×1080 HD JPEG
                    </span>
                </label>
                <?php
                    // Existing hallmark images keyed by img_number, so slot n always maps to img_number n
                    $hImgsByNum = $existingImages['hallmark'] ?? [];
                ?>
                <div class="hm-photo-grid">
                <?php for ($n = 1; $n <= HALLMARK_MAX_PHOTOS; $n++): $hImg = $hImgsByNum[$n] ?? null; ?>
                <div class="photo-slot">
                    <?php if ($hImg): ?>
                    <div class="existing-img-wrap" id="hallmark_img_wrap_<?= $n ?>">
                        <img src="<?= htmlspecialchars($hImg) ?>" alt="Existing photo <?= $n ?>">
                    </div>
                    <div style="display:flex;align-items:center;gap:8px;">
                        <input type="hidden" name="remove_photo_hallmark_<?= $n ?>" id="remove_hallmark_input_<?= $n ?>" value="">
                        <button type="button" id="remove_hallmark_btn_<?= $n ?>"
                                class="img-remove-btn remove"
                                onclick="toggleRemove('hallmark_<?= $n ?>')">
                            <i class="fas fa-trash-can" style="font-size:.65rem;"></i> Remove
                        </button>
                    </div>
                    <?php endif; ?>
                    <div class="dz-wrap">
                        <div class="drop-zone dz-cyan" id="dz_photo_h_<?= $n ?>"
                             onclick="document.getElementById('photo_h_<?= $n ?>').click()"
                             ondragenter="dzEnter(event,this)"
                             ondragover="dzOver(event)"
                             ondragleave="dzLeave(event,this)"
                             ondrop="dzDrop(event,this,'photo_h_<?= $n ?>','photo_preview_h_<?= $n ?>','hallmark_<?= $n ?>')">
                            <div class="dz-placeholder">
                                <i class="fas fa-cloud-arrow-up"></i>
                                <span><?= $hImg ? 'Replace' : 'Add' ?> photo <?= $n ?></span>
                                <small>Drag &amp; drop or click</small>
                            </div>
                            <div class="dz-compressing-overlay">
                                <i class="fas fa-spinner fa-spin"></i>
                                <span>Compressing...</span>
                            </div>
                            <img id="photo_preview_h_<?= $n ?>" class="dz-preview" alt="New photo <?= $n ?> preview">
                            <button type="button" class="dz-clear"
                                    onclick="dzClear(event,'dz_photo_h_<?= $n ?>','photo_h_<?= $n ?>','photo_preview_h_<?= $n ?>')"
                                    title="Remove">
                                <i class="fas fa-times"></i>
                            </button>
                        </div>
                        <input type="file" name="photo_h_<?= $n ?>" id="photo_h_<?= $n ?>" class="dz-input"
                               accept=".jpg,.jpeg,.png,.webp" capture="environment"
                               onchange="dzFromInput(this,'dz_photo_h_<?= $n ?>','photo_preview_h_<?= $n ?>','hallmark_<?= $n ?>')">
                        <button type="button" class="btn-webcam webcam-cyan" onclick="openCamera('photo_h_<?= $n ?>','dz_photo_h_<?= $n ?>','photo_preview_h_<?= $n ?>','hallmark_<?= $n ?>')">
                            <i class="fas fa-camera"></i> Use Webcam
                        </button>
                    </div>
                </div>
                <?php endfor; ?>
                </div>
            </div>

        </div>

        <div class="form-actions">
            <a href="view_customer_reports.php" class="btn-pos btn-ghost">
                <i class="fas fa-arrow-left" style="font-size:.6rem;"></i> Cancel
            </a>
            <button type="submit" form="editForm" class="btn-pos btn-green" style="height:38px;font-size:.9rem;">
                <i class="fas fa-floppy-disk" style="font-size:.7rem;"></i> Save Hallmark Report
            </button>
        </div>
    </div>

    <!-- Dummy hidden fields -->
    <input type="hidden" name="purity_percent" value="">
    <input type="hidden" name="karat" value="">
    <input type="hidden" name="gold_val" value="">
    <input type="hidden" name="joint_val" value="">
    <?php foreach ($ALL_ELEMENT_COLUMNS as $col): ?>
    <input type="hidden" name="elem_<?= $col ?>" value="">
    <?php endforeach; ?>

</form>
</div><!-- /hallmark-main -->


<?php /* ══ TUNCH BRANCH ══ */ ?>
<?php else: ?>

<div class="split-body">
<form method="POST" id="editForm" enctype="multipart/form-data">
<div class="row g-0">

<!-- ══ LEFT COL ══ -->
<div class="col-12 col-lg-6 pe-lg-3">
<div class="split-left">

    <!-- Step 1 — Order Info -->
    <div class="sec">
        <div class="sec-hd">
            <span class="sec-ico si-bl"><i class="fas fa-lock"></i></span>
            <span class="sec-title">Step 1 — Order Information</span>
            <span class="sec-title-note note-ro"><i class="fas fa-lock" style="font-size:.55rem;"></i> Read-only</span>
        </div>
        <div class="sec-body">
            <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:12px;">
                <div>
                    <label class="lbl">Report ID</label>
                    <input type="text" class="fc readonly" value="#<?= $report_id ?>" readonly style="font-family:'DM Mono',monospace;">
                </div>
                <div>
                    <label class="lbl">Order ID</label>
                    <input type="text" class="fc readonly" value="<?= htmlspecialchars($report['order_id']) ?>" readonly style="font-family:'DM Mono',monospace;">
                </div>
                <div>
                    <label class="lbl">Service</label>
                    <input type="text" class="fc readonly" value="<?= htmlspecialchars($report['service_name']) ?>" readonly>
                </div>
            </div>
        </div>
    </div>

    <!-- Step 2 — Customer & Sample Details -->
    <div class="sec">
        <div class="sec-hd">
            <span class="sec-ico si-am"><i class="fas fa-user"></i></span>
            <span class="sec-title">Step 2 — Customer &amp; Sample Details</span>
            <span class="sec-title-note note-ed"><i class="fas fa-pen" style="font-size:.6rem;"></i> Editable</span>
        </div>
        <div class="sec-body" style="display:flex;flex-direction:column;gap:14px;">
            <div style="display:grid;grid-template-columns:2fr 1fr 1fr;gap:12px;">
                <div>
                    <label class="lbl">Customer Name <span class="req">*</span></label>
                    <input type="text" name="customer_name" class="fc editable" required
                           value="<?= htmlspecialchars($report['customer_name']) ?>">
                </div>
                <div>
                    <label class="lbl">Weight (gm)</label>
                    <input type="number" name="weight" class="fc editable" step="0.001"
                           value="<?= htmlspecialchars($report['weight']) ?>"
                           style="font-family:'DM Mono',monospace;">
                </div>
                <div>
                    <label class="lbl">Quantity</label>
                    <input type="number" name="quantity" class="fc editable" min="1"
                           value="<?= htmlspecialchars($report['quantity'] ?: '1') ?>">
                </div>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
                <div>
                    <label class="lbl">Manufacturer</label>
                    <input type="text" name="manufacturer" class="fc editable"
                           value="<?= htmlspecialchars($report['manufacturer'] ?? '') ?>"
                           placeholder="e.g. Raj Jewellers">
                </div>
                <div>
                    <label class="lbl">Address</label>
                    <input type="text" name="address" class="fc editable"
                           value="<?= htmlspecialchars($report['address'] ?? '') ?>"
                           placeholder="Customer address">
                </div>
            </div>
        </div>
    </div>

    <!-- Step 3 — XRF -->
    <div class="sec">
        <div class="sec-hd">
            <span class="sec-ico si-vi"><i class="fas fa-paste"></i></span>
            <span class="sec-title">Step 3 — Re-paste XRF Data</span>
            <span style="margin-left:auto;font-size:.75rem;color:var(--t4);">Optional</span>
        </div>
        <div class="sec-body" style="display:flex;flex-direction:column;gap:12px;">
            <div class="pos-alert amber">
                <i class="fas fa-bolt" style="font-size:.9rem;flex-shrink:0;margin-top:1px;"></i>
                <span>Paste new XRF data and click <strong>Auto-Extract</strong> — values fill on the right. Or edit each field directly.</span>
            </div>
            <div>
                <label class="lbl">Raw XRF Data</label>
                <textarea id="xrf_raw" class="fc xrf-textarea" rows="9"
                    placeholder="Paste full XRF analysis text here e.g.&#10;Gold Purity : 75.47%  Karat : 18.11&#10;Silver  1.610  Copper  21.950  Zinc  0.040 ..."></textarea>
            </div>
            <div>
                <button type="button" class="btn-pos btn-violet parse-btn" onclick="parseXRFData()">
                    <i class="fas fa-wand-magic-sparkles" style="font-size:.65rem;"></i> Auto-Extract Values
                </button>
            </div>
        </div>
    </div>

</div><!-- /split-left -->
</div><!-- /left col -->

<!-- ══ RIGHT COL ══ -->
<div class="col-12 col-lg-6 ps-lg-3 col-divider">
<div class="split-right">

    <!-- Step 4 — Testing Results -->
    <div class="sec">
        <div class="sec-hd">
            <span class="sec-ico si-vi"><i class="fas fa-flask"></i></span>
            <span class="sec-title">Step 4 — Testing Results</span>
            <span class="sec-title-note note-ed"><i class="fas fa-pen" style="font-size:.6rem;"></i> Editable</span>
        </div>
        <div class="sec-body" style="display:flex;flex-direction:column;gap:14px;">

            <div style="display:flex;align-items:center;gap:10px;padding:10px 14px;background:var(--violet-bg);border:1px solid #ddd6fe;border-radius:7px;">
                <span style="font-size:.78rem;font-weight:700;color:var(--violet);text-transform:uppercase;letter-spacing:.05em;white-space:nowrap;"><?= $purityLabel ?></span>
                <input type="number" name="purity_percent" id="purity_percent" class="fc editable"
                       step="0.001" min="0" max="100" placeholder="0.000"
                       value="<?= htmlspecialchars($purityValue ?? '') ?>"
                       style="font-family:'DM Mono',monospace;height:30px;padding:0 6px;flex:1;">
                <span style="font-size:.82rem;color:var(--t2);white-space:nowrap;">Karat</span>
                <input type="number" name="karat" id="karat" class="fc editable"
                       step="0.01" min="0" max="24" placeholder="0.00"
                       value="<?= htmlspecialchars($report['karat'] ?? '') ?>"
                       style="font-family:'DM Mono',monospace;height:30px;padding:0 6px;width:80px;">
            </div>

            <table style="width:100%;border-collapse:collapse;">
            <?php $rows = array_chunk($elemOrder, 3); foreach ($rows as $row): ?>
            <tr>
                <?php foreach ($row as $el):
                    $val  = $report[$el] ?? null;
                    $disp = ($val === null) ? '' : number_format((float)$val, 3);
                ?>
                <td style="padding:2px 4px;white-space:nowrap;">
                    <div style="display:flex;align-items:center;gap:4px;">
                        <span style="font-size:.75rem;font-weight:600;color:var(--t2);min-width:68px;"><?= ucfirst($el) ?></span>
                        <input type="number" name="elem_<?= $el ?>" id="elem_<?= $el ?>"
                               class="fc editable"
                               step="0.001" min="0" max="100" placeholder="--------"
                               value="<?= htmlspecialchars($disp) ?>"
                               style="font-family:'DM Mono',monospace;height:30px;padding:0 6px;font-size:.78rem;">
                    </div>
                </td>
                <?php endforeach; ?>
                <?php for ($x = count($row); $x < 3; $x++): ?><td></td><?php endfor; ?>
            </tr>
            <?php endforeach; ?>
            </table>

            <div style="display:flex;align-items:center;gap:24px;padding:10px 14px;background:var(--s2);border:1px solid var(--border);border-radius:7px;">
                <span style="font-size:.78rem;font-weight:700;color:var(--t3);text-transform:uppercase;letter-spacing:.05em;white-space:nowrap;">Gold &amp; Joint</span>
                <div style="display:flex;align-items:center;gap:8px;flex:1;">
                    <span style="font-size:.82rem;color:var(--t2);white-space:nowrap;">Gold (K)</span>
                    <div style="flex:1;min-width:0;">
                        <input type="number" name="gold_val" id="gold_val" class="fc editable"
                               step="0.001" min="0" max="24" placeholder="0.000"
                               value="<?= htmlspecialchars($report['gold'] !== null ? number_format((float)$report['gold'],3) : '') ?>"
                               oninput="validateKarat(this)"
                               style="font-family:'DM Mono',monospace;height:30px;padding:0 6px;width:100%;">
                        <span id="gold_val_err" style="display:none;font-size:.7rem;color:var(--red);margin-top:2px;">Must be 0 – 24</span>
                    </div>
                </div>
                <div style="display:flex;align-items:center;gap:8px;flex:1;">
                    <span style="font-size:.82rem;color:var(--t2);white-space:nowrap;">Joint (K)</span>
                    <div style="flex:1;min-width:0;">
                        <input type="number" name="joint_val" id="joint_val" class="fc editable"
                               step="0.001" min="0" max="24" placeholder="0.000"
                               value="<?= htmlspecialchars($report['joint'] !== null ? number_format((float)$report['joint'],3) : '') ?>"
                               oninput="validateKarat(this)"
                               style="font-family:'DM Mono',monospace;height:30px;padding:0 6px;width:100%;">
                        <span id="joint_val_err" style="display:none;font-size:.7rem;color:var(--red);margin-top:2px;">Must be 0 – 24</span>
                    </div>
                </div>
            </div>

        </div>
    </div><!-- /Step 4 -->

    <!-- Step 5 — Sample Photos -->
    <div class="sec">
        <div class="sec-hd">
            <span class="sec-ico si-am"><i class="fas fa-images"></i></span>
            <span class="sec-title">Step 5 — Sample Photos</span>
            <span style="margin-left:auto;font-size:.75rem;color:var(--t4);">Optional · auto-compressed to ~30-40 KB each</span>
        </div>
        <div class="sec-body">
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;">

                <?php for ($n = 1; $n <= 2; $n++):
                    $tImg = $existingImages['tunch'][$n] ?? null;
                ?>
                <div class="photo-slot">
                    <label class="lbl">Photo <?= $n ?>
                        <?php if (!$tImg): ?>
                        <span style="font-weight:400;text-transform:none;letter-spacing:0;color:var(--t4);">No image yet</span>
                        <?php endif; ?>
                    </label>

                    <?php if ($tImg): ?>
                    <!-- Existing image — unchanged -->
                    <div class="existing-img-wrap" id="tunch_img_wrap_<?= $n ?>">
                        <img src="<?= htmlspecialchars($tImg) ?>" alt="Photo <?= $n ?>">
                    </div>
                    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                        <input type="hidden" name="remove_photo_<?= $n ?>" id="remove_input_<?= $n ?>" value="">
                        <button type="button" id="remove_btn_<?= $n ?>"
                                class="img-remove-btn remove"
                                onclick="toggleRemove('tunch_<?= $n ?>')">
                            <i class="fas fa-trash-can" style="font-size:.65rem;"></i> Remove
                        </button>
                        <span style="font-size:.72rem;color:var(--t4);">or upload new below</span>
                    </div>
                    <?php endif; ?>

                    <!-- CHANGED: drag & drop zone with auto-compress + webcam capture (mirrors create_tunch_report.php) -->
                    <div class="dz-wrap">
                        <div class="drop-zone" id="dz_photo_<?= $n ?>"
                             onclick="document.getElementById('photo_<?= $n ?>').click()"
                             ondragenter="dzEnter(event,this)"
                             ondragover="dzOver(event)"
                             ondragleave="dzLeave(event,this)"
                             ondrop="dzDrop(event,this,'photo_<?= $n ?>','prev<?= $n ?>','tunch_<?= $n ?>')">
                            <div class="dz-placeholder">
                                <i class="fas fa-cloud-arrow-up"></i>
                                <span>Drag &amp; drop or click</span>
                                <small>JPG · PNG · WEBP · any size, auto-compressed</small>
                            </div>
                            <div class="dz-compressing-overlay">
                                <i class="fas fa-spinner fa-spin"></i>
                                <span>Compressing...</span>
                            </div>
                            <img id="prev<?= $n ?>" class="dz-preview" alt="Photo <?= $n ?> preview">
                            <button type="button" class="dz-clear"
                                    onclick="dzClear(event,'dz_photo_<?= $n ?>','photo_<?= $n ?>','prev<?= $n ?>')"
                                    title="Remove">
                                <i class="fas fa-times"></i>
                            </button>
                        </div>
                        <input type="file" name="photo_<?= $n ?>" id="photo_<?= $n ?>" class="dz-input"
                               accept=".jpg,.jpeg,.png,.webp" capture="environment"
                               onchange="dzFromInput(this,'dz_photo_<?= $n ?>','prev<?= $n ?>','tunch_<?= $n ?>')">
                        <button type="button" class="btn-webcam" onclick="openCamera('photo_<?= $n ?>','dz_photo_<?= $n ?>','prev<?= $n ?>','tunch_<?= $n ?>')">
                            <i class="fas fa-camera"></i> Use Webcam Instead
                        </button>
                    </div>
                </div>
                <?php endfor; ?>

            </div>
        </div>
        <div class="form-actions">
            <a href="view_customer_reports.php" class="btn-pos btn-ghost">
                <i class="fas fa-arrow-left" style="font-size:.6rem;"></i> Cancel
            </a>
            <button type="submit" form="editForm" class="btn-pos btn-green" style="height:38px;font-size:.9rem;">
                <i class="fas fa-floppy-disk" style="font-size:.7rem;"></i> Save Tunch Report
            </button>
        </div>
    </div><!-- /Step 5 -->

</div><!-- /split-right -->
</div><!-- /right col -->

</div><!-- /row -->
</form>
</div><!-- /split-body -->

<?php endif; ?>

</div><!-- /page-shell -->

<!-- Webcam capture modal (shared by all photo slots) -->
<div class="cam-modal" id="camModal">
    <div class="cam-box">
        <div class="cam-box-hd">
            <span><i class="fas fa-camera" style="color:var(--violet);margin-right:6px;"></i>Capture Sample Photo</span>
            <i class="fas fa-xmark" onclick="closeCamera()"></i>
        </div>

        <div class="cam-error" id="camError"></div>

        <video id="camVideo" autoplay playsinline muted></video>
        <div class="cam-hint" id="camHint">Place the ornament inside the square — fill most of it, good light, wait for focus.</div>

        <div class="cam-box-actions">
            <button type="button" class="btn-pos btn-ghost" onclick="closeCamera()">Cancel</button>
            <button type="button" class="btn-pos btn-blue" id="camCaptureBtn" onclick="captureFromCamera()">
                <i class="fas fa-camera" style="font-size:.65rem;"></i> Capture Photo
            </button>
        </div>
    </div>
</div>

<script src="hallmark_photo.js"></script>
<script>
const GOLD_ELEMENTS   = <?= json_encode($GOLD_ELEMENTS) ?>;
const SILVER_ELEMENTS = <?= json_encode($SILVER_ELEMENTS) ?>;
const isSilver = <?= $isSilver ? 'true' : 'false' ?>;

// ── XRF ──────────────────────────────────────────────────────────────────
function parseXRFData() {
    const input = document.getElementById('xrf_raw').value;
    const purityRx = isSilver ? /Silver\s+Purity\s*[:\s]+([\d.]+)\s*%/i : /Gold\s+Purity\s*[:\s]+([\d.]+)\s*%/i;
    const pM = input.match(purityRx);
    if (pM) document.getElementById('purity_percent').value = pM[1];
    const kM = input.match(/Karat\s*[:\s]+([\d.]+)/i);
    if (kM) document.getElementById('karat').value = kM[1];
    const allEls = [...new Set([...GOLD_ELEMENTS, ...SILVER_ELEMENTS])];
    allEls.forEach(el => {
        const f = document.getElementById('elem_' + el.toLowerCase());
        if (!f) return;
        const m = input.match(new RegExp(el + '\\s*[:\\s]+([\\d.]+|--------)', 'i'));
        if (m) f.value = m[1].replace('%','');
    });
    const gM = input.match(/\bGold\s*[:\s]+([\d.]+)/i);
    const jM = input.match(/Joint\s*[:\s]+([\d.]+)/i);
    if (gM) document.getElementById('gold_val').value  = gM[1];
    if (jM) document.getElementById('joint_val').value = jM[1];
    const btn = document.querySelector('.parse-btn'), orig = btn.innerHTML;
    btn.innerHTML = '<i class="fas fa-check"></i> Extracted!';
    btn.style.background = '#059669';
    setTimeout(() => { btn.innerHTML = orig; btn.style.background = ''; }, 2000);
}

function validateKarat(inp) {
    const v = parseFloat(inp.value);
    const err = document.getElementById(inp.id + '_err');
    if (!err) return;
    const bad = inp.value !== '' && (isNaN(v) || v < 0 || v > 24);
    err.style.display     = bad ? 'block' : 'none';
    inp.style.borderColor = bad ? 'var(--red)' : '';
}

// ── Toggle remove existing image (unchanged) ──────────────────────────────
function toggleRemove(slotKey) {
    const p = slotParts(slotKey);
    // Undo while a replacement is selected → drop the replacement as well
    if (p && isMarked(slotKey)) {
        const inputId = (p.type === 'hallmark' ? 'photo_h_' : 'photo_') + p.n;
        if (chosenPhotos[inputId]) {
            clearChosenPhoto(inputId, 'dz_' + inputId, (p.type === 'hallmark' ? 'photo_preview_h_' : 'prev') + p.n);
            return;
        }
    }
    markForRemoval(slotKey, !isMarked(slotKey));
}

function isMarked(slotKey) {
    const inp = getRemoveInput(slotKey);
    return !!inp && inp.value !== '';
}

// mark: true = remove, 'replace' = a new photo was chosen for this slot, false = keep
function markForRemoval(slotKey, mark) {
    const inp  = getRemoveInput(slotKey);
    const wrap = getImgWrap(slotKey);
    const btn  = getRemoveBtn(slotKey);
    if (!inp) return;

    inp.value = mark === 'replace' ? 'replace' : (mark ? '1' : '');
    if (wrap) wrap.classList.toggle('marked', !!mark);
    if (btn) {
        if (mark) {
            btn.className = 'img-remove-btn undo';
            btn.innerHTML = '<i class="fas fa-rotate-left" style="font-size:.65rem;"></i> Undo remove';
        } else {
            btn.className = 'img-remove-btn remove';
            btn.innerHTML = '<i class="fas fa-trash-can" style="font-size:.65rem;"></i> Remove';
        }
    }
}

// slotKey is 'hallmark_<n>' or 'tunch_<n>'
function slotParts(slotKey) {
    const m = /^(hallmark|tunch)_(\d+)$/.exec(slotKey || '');
    return m ? { type: m[1], n: m[2] } : null;
}
function getRemoveInput(slotKey) {
    const p = slotParts(slotKey); if (!p) return null;
    return document.getElementById(p.type === 'hallmark' ? 'remove_hallmark_input_' + p.n : 'remove_input_' + p.n);
}
function getImgWrap(slotKey) {
    const p = slotParts(slotKey); if (!p) return null;
    return document.getElementById(p.type === 'hallmark' ? 'hallmark_img_wrap_' + p.n : 'tunch_img_wrap_' + p.n);
}
function getRemoveBtn(slotKey) {
    const p = slotParts(slotKey); if (!p) return null;
    return document.getElementById(p.type === 'hallmark' ? 'remove_hallmark_btn_' + p.n : 'remove_btn_' + p.n);
}

// ── Drag & Drop Photo Upload + Compression Pipeline (mirrors create_tunch_report.php / create_hallmark_report.php) ──
const ALLOWED_TYPES    = ['image/jpeg','image/jpg','image/png','image/webp'];
const TARGET_MIN_BYTES = 30 * 1024; // 30 KB
const TARGET_MAX_BYTES = 40 * 1024; // 40 KB
const MAX_DIMENSION    = 1200;      // longest edge in px — plenty of detail for a sample close-up

function loadImageFromFile(file) {
    return new Promise((resolve, reject) => {
        const img = new Image();
        const url = URL.createObjectURL(file);
        img.onload = () => resolve({ img, url });
        img.onerror = () => { URL.revokeObjectURL(url); reject(new Error('Could not read image file.')); };
        img.src = url;
    });
}

function drawToCanvas(img, maxDim) {
    let { width, height } = img;
    if (width > maxDim || height > maxDim) {
        const scale = maxDim / Math.max(width, height);
        width  = Math.round(width  * scale);
        height = Math.round(height * scale);
    }
    const canvas = document.createElement('canvas');
    canvas.width  = width;
    canvas.height = height;
    const ctx = canvas.getContext('2d');
    ctx.imageSmoothingEnabled = true;
    ctx.imageSmoothingQuality = 'high';
    ctx.drawImage(img, 0, 0, width, height);
    return canvas;
}

function canvasToBlob(canvas, quality) {
    return new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', quality));
}

// Binary-searches JPEG quality to land the file size inside [minBytes,maxBytes].
// If even the lowest acceptable quality is still too big, shrinks dimensions and retries —
// this preserves visible detail far better than just cranking quality down on a huge canvas.
async function compressToRange(canvas, minBytes, maxBytes, dimAttempt = 0) {
    let lo = 0.15, hi = 0.95, best = null;

    for (let i = 0; i < 8; i++) {
        const mid  = (lo + hi) / 2;
        const blob = await canvasToBlob(canvas, mid);
        if (!blob) break;

        if (blob.size > maxBytes) {
            hi = mid;
        } else {
            best = blob;
            if (blob.size >= minBytes) break; // landed inside the target range
            lo = mid; // still room to push quality up
        }
    }

    if (best && best.size <= maxBytes) return best;

    if (dimAttempt < 5 && canvas.width > 250) {
        const smaller = document.createElement('canvas');
        smaller.width  = Math.round(canvas.width  * 0.82);
        smaller.height = Math.round(canvas.height * 0.82);
        const ctx = smaller.getContext('2d');
        ctx.imageSmoothingEnabled = true;
        ctx.imageSmoothingQuality = 'high';
        ctx.drawImage(canvas, 0, 0, smaller.width, smaller.height);
        return compressToRange(smaller, minBytes, maxBytes, dimAttempt + 1);
    }

    return best || await canvasToBlob(canvas, 0.15);
}

async function compressFileToTarget(file) {
    const { img, url } = await loadImageFromFile(file);
    const canvas = drawToCanvas(img, MAX_DIMENSION);
    const blob   = await compressToRange(canvas, TARGET_MIN_BYTES, TARGET_MAX_BYTES);
    URL.revokeObjectURL(url);
    return blob;
}

function renameToJpg(originalName) {
    const base = (originalName || 'photo').replace(/\.[^/.]+$/, '');
    return `${base}_compressed.jpg`;
}

// Photos chosen for each input. The browser empties a file input when its picker is
// reopened and cancelled, so the chosen photo is kept here and put back.
const chosenPhotos = {};
let photosProcessing = 0;

function putPhotoInInput(inputId) {
    const dt = new DataTransfer();
    if (chosenPhotos[inputId]) dt.items.add(chosenPhotos[inputId]);
    document.getElementById(inputId).files = dt.files;
}
function setChosenPhoto(file, inputId, zoneId, previewId, slotKey) {
    chosenPhotos[inputId] = file;
    putPhotoInInput(inputId);
    document.getElementById(previewId).src = URL.createObjectURL(file);
    document.getElementById(zoneId).classList.add('has-file');
    if (slotKey) markForRemoval(slotKey, 'replace');
}
function clearChosenPhoto(inputId, zoneId, previewId) {
    delete chosenPhotos[inputId];
    putPhotoInInput(inputId);
    document.getElementById(previewId).removeAttribute('src');
    document.getElementById(zoneId).classList.remove('has-file');
    // The replacement is gone, so keep the old photo
    const m = /^photo_(h_)?(\d+)$/.exec(inputId);
    if (m) markForRemoval((m[1] ? 'hallmark_' : 'tunch_') + m[2], false);
}

const isHallmarkSlot = slotKey => /^hallmark_/.test(slotKey || '');

async function handleIncomingFile(file, zoneId, previewId, inputId, slotKey) {
    if (!ALLOWED_TYPES.includes(file.type)) {
        putPhotoInInput(inputId);
        alert('Only JPG, PNG, or WEBP images are allowed.');
        return;
    }
    const zone = document.getElementById(zoneId);
    zone.classList.add('dz-compressing');
    photosProcessing++;
    try {
        // Hallmark → 1080×1080 HD JPEG on a white square (hallmark_photo.js); tunch → 30-40 KB as before
        const newFile = isHallmarkSlot(slotKey)
            ? await hmFileToSquareJpeg(file)
            : new File([await compressFileToTarget(file)], renameToJpg(file.name), { type: 'image/jpeg' });

        setChosenPhoto(newFile, inputId, zoneId, previewId, slotKey);
    } catch (e) {
        putPhotoInInput(inputId);
        alert('Could not process the photo: ' + e.message);
    } finally {
        photosProcessing--;
        zone.classList.remove('dz-compressing');
    }
}

function dzFromInput(input, zoneId, previewId, slotKey) {
    if (input.files && input.files[0]) handleIncomingFile(input.files[0], zoneId, previewId, input.id, slotKey);
    else putPhotoInInput(input.id); // picker cancelled → keep the photo already chosen
}
function dzEnter(e, zone) { e.preventDefault(); zone.classList.add('dz-over'); }
function dzOver(e) { e.preventDefault(); }
function dzLeave(e, zone) { if (!zone.contains(e.relatedTarget)) zone.classList.remove('dz-over'); }
function dzDrop(e, zone, inputId, previewId, slotKey) {
    e.preventDefault();
    zone.classList.remove('dz-over');
    const file = e.dataTransfer.files[0];
    if (!file) return;
    handleIncomingFile(file, zone.id, previewId, inputId, slotKey);
}
function dzClear(e, zoneId, inputId, previewId) {
    e.stopPropagation();
    clearChosenPhoto(inputId, zoneId, previewId);
}

// ── Webcam Capture (shared modal — targets whichever photo slot was requested) ──
let camStream       = null;
let camTargetInput  = null;
let camTargetZone   = null;
let camTargetPrev   = null;
let camTargetSlot   = null;

async function openCamera(inputId, zoneId, previewId, slotKey) {
    camTargetInput = inputId;
    camTargetZone  = zoneId;
    camTargetPrev  = previewId;
    camTargetSlot  = slotKey || null;

    const hmSquare = isHallmarkSlot(camTargetSlot);
    document.getElementById('camVideo').classList.toggle('hm-square', hmSquare);
    document.getElementById('camHint').classList.toggle('show', hmSquare);

    const modal  = document.getElementById('camModal');
    const errBox = document.getElementById('camError');
    errBox.classList.remove('show');
    errBox.textContent = '';

    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        errBox.textContent = 'Camera access is not supported in this browser.';
        errBox.classList.add('show');
        modal.classList.add('open');
        return;
    }

    modal.classList.add('open');

    try {
        camStream = await navigator.mediaDevices.getUserMedia(
            hmSquare ? HM_CAMERA_CONSTRAINTS   // Full HD for hallmark photos
                     : { video: { width: { ideal: 1280 }, height: { ideal: 720 } }, audio: false });
        document.getElementById('camVideo').srcObject = camStream;
    } catch (e) {
        let msg = 'Could not access the webcam.';
        if (e.name === 'NotAllowedError') msg = 'Camera permission was denied. Please allow camera access and try again.';
        else if (e.name === 'NotFoundError') msg = 'No camera was found on this device.';
        else if (e.name === 'NotReadableError') msg = 'Camera is already in use by another application.';
        errBox.textContent = msg;
        errBox.classList.add('show');
    }
}

function closeCamera() {
    if (camStream) {
        camStream.getTracks().forEach(t => t.stop());
        camStream = null;
    }
    const video = document.getElementById('camVideo');
    video.srcObject = null;
    document.getElementById('camModal').classList.remove('open');
}

async function captureFromCamera() {
    const video = document.getElementById('camVideo');
    const btn   = document.getElementById('camCaptureBtn');

    if (!video.videoWidth) {
        alert('Camera is still starting up — please wait a moment and try again.');
        return;
    }
    if (!camTargetInput || !camTargetZone || !camTargetPrev) {
        alert('No photo slot selected. Please close this and click "Use Webcam Instead" again.');
        return;
    }

    const origLabel = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Capturing...';

    try {
        let file;
        if (isHallmarkSlot(camTargetSlot)) {
            // Hallmark: centre square of the frame → 1080×1080 HD JPEG
            file = await hmVideoToSquareJpeg(video);
        } else {
            // Tunch: resize (if needed) then the same 30-40 KB quality search used for file uploads
            const rawCanvas = document.createElement('canvas');
            rawCanvas.width  = video.videoWidth;
            rawCanvas.height = video.videoHeight;
            rawCanvas.getContext('2d').drawImage(video, 0, 0, rawCanvas.width, rawCanvas.height);

            const scale = Math.min(1, MAX_DIMENSION / Math.max(rawCanvas.width, rawCanvas.height));
            const resized = document.createElement('canvas');
            resized.width  = Math.round(rawCanvas.width  * scale);
            resized.height = Math.round(rawCanvas.height * scale);
            const rctx = resized.getContext('2d');
            rctx.imageSmoothingEnabled = true;
            rctx.imageSmoothingQuality = 'high';
            rctx.drawImage(rawCanvas, 0, 0, resized.width, resized.height);

            const blob = await compressToRange(resized, TARGET_MIN_BYTES, TARGET_MAX_BYTES);
            file = new File([blob], `webcam_${Date.now()}.jpg`, { type: 'image/jpeg' });
        }

        setChosenPhoto(file, camTargetInput, camTargetZone, camTargetPrev, camTargetSlot);

        closeCamera();
    } catch (e) {
        alert('Could not process the captured photo: ' + e.message);
    } finally {
        btn.disabled = false;
        btn.innerHTML = origLabel;
    }
}

document.addEventListener('DOMContentLoaded', () => {
    document.getElementById('editForm').addEventListener('submit', (e) => {
        if (photosProcessing > 0) {
            e.preventDefault();
            alert('The photo is still being prepared. Please wait a moment and save again.');
        }
    });
    const camModal = document.getElementById('camModal');
    if (camModal) {
        camModal.addEventListener('click', (e) => {
            if (e.target.id === 'camModal') closeCamera();
        });
    }
});
window.addEventListener('beforeunload', () => {
    if (camStream) camStream.getTracks().forEach(t => t.stop());
});
</script>

<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.2/js/bootstrap.bundle.min.js"></script>
</body>
</html>