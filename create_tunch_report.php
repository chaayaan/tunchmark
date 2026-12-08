<?php
require 'auth.php';
require 'mydb.php';

// ══════════════════════════════════════════════════════════════════════════
//  HUID HELPERS (merged from huid_helper.php)
//  6-char code from a 57-symbol safe charset (no 0/O/1/I/l confusion).
//  Capacity: 57^6 = 34,296,447,249 codes.
// ══════════════════════════════════════════════════════════════════════════
if (!defined('HUID_CHARSET')) define('HUID_CHARSET', '23456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz');
if (!defined('HUID_LENGTH'))  define('HUID_LENGTH', 6);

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

/** Writes the HUID for an existing report row. Throws on any failure. */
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

    // Confirm it really got stored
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

/**
 * Runs the report INSERT and assigns its HUID in ONE transaction.
 * Either both succeed (returns the new report id) or both are rolled
 * back (throws) - so you never get a report without a HUID.
 */
function insertReportWithHuid($conn, $sql, $types, array $params) {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT); // errors -> exceptions
    mysqli_begin_transaction($conn);
    try {
        $stmt = mysqli_prepare($conn, $sql);
        mysqli_stmt_bind_param($stmt, $types, ...$params);
        mysqli_stmt_execute($stmt);
        $report_id = (int) mysqli_insert_id($conn);
        mysqli_stmt_close($stmt);

        if ($report_id <= 0) throw new RuntimeException('Insert did not return a report id.');

        assignHuid($conn, $report_id);
        mysqli_commit($conn);
        return $report_id;
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        throw $e;
    }
}

$GOLD_ELEMENTS   = ['Silver','Platinum','Bismuth','Copper','Palladium','Nickel','Zinc','Antimony','Indium','Cadmium','Iron','Titanium','Iridium','Tin','Ruthenium','Rhodium','Lead','Vanadium','Cobalt','Osmium','Manganese'];
$SILVER_ELEMENTS = ['Copper','Palladium','Nickel','Zinc','Antimony','Indium','Cadmium','Iron','Titanium','Iridium','Tin','Ruthenium','Rhodium','Lead','Vanadium','Cobalt','Osmium','Manganese'];
$ALL_ELEMENT_COLUMNS = ['silver','platinum','bismuth','copper','palladium','nickel','zinc','antimony','indium','cadmium','iron','titanium','iridium','tin','ruthenium','rhodium','lead','vanadium','cobalt','osmium','manganese','germanium','tungsten','gallium','rhenium'];

/* Elements that Copper auto-adjusts against (all elements except copper itself) */
$COPPER_EXCLUDED = ['copper'];

$order_data     = null;
$bill_items     = [];
$report_created = false;
$report_id      = null;
$report_data    = null;
$upload_error   = null;

// ── Fetch Order ────────────────────────────────────────────────────────────
if (isset($_POST['fetch_order'])) {
    $order_id = intval($_POST['order_id']);
    $stmt = mysqli_prepare($conn, "SELECT order_id, customer_name FROM orders WHERE order_id = ?");
    mysqli_stmt_bind_param($stmt, "i", $order_id);
    mysqli_stmt_execute($stmt);
    $order_data = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$order_data) {
        $error = "Order not found!";
    } else {
        $stmt = mysqli_prepare($conn,
            "SELECT bi.bill_item_id, bi.weight, bi.karat, i.name as item_name, s.name as service_name
             FROM bill_items bi
             JOIN items i ON bi.item_id = i.id
             JOIN services s ON bi.service_id = s.id
             WHERE bi.order_id = ? AND s.name NOT LIKE '%hallmark%'");
        mysqli_stmt_bind_param($stmt, "i", $order_id);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($result)) $bill_items[] = $row;
        mysqli_stmt_close($stmt);
        if (empty($bill_items)) $error = "No tunch service items found for this order.";
    }
}

// ── Submit Report ──────────────────────────────────────────────────────────
if (isset($_POST['submit_report'])) {
    $order_id      = intval($_POST['order_id']);
    $customer_name = trim($_POST['customer_name']);
    $bill_item_id  = intval($_POST['bill_item_id']);
    $item_name     = trim($_POST['item_name']);
    $service_name  = trim($_POST['service_name']);
    $weight        = floatval($_POST['weight']);

    $itemLower = strtolower($item_name);
    $isSilver  = strpos($itemLower,'silver')!==false || strpos($itemLower,'চাঁদি')!==false || strpos($itemLower,'rupa')!==false;

    $gold_purity_percent   = $isSilver ? null : (floatval($_POST['purity_percent']) ?: null);
    $silver_purity_percent = $isSilver ? (floatval($_POST['purity_percent']) ?: null) : null;
    $karat     = floatval($_POST['karat'])     ?: null;
    $gold_raw  = floatval($_POST['gold_val']);
    $joint_raw = floatval($_POST['joint_val']);
    $gold_val  = ($gold_raw  >= 0 && $gold_raw  <= 24) ? ($gold_raw  ?: null) : null;
    $joint_val = ($joint_raw >= 0 && $joint_raw <= 24) ? ($joint_raw ?: null) : null;

    // ── Collect all element values (excluding copper — will be recalculated) ──
    $elementValsRaw = [];
    foreach ($ALL_ELEMENT_COLUMNS as $col) {
        $raw = $_POST['elem_' . $col] ?? '';
        $elementValsRaw[$col] = ($raw === '' || $raw === '--------') ? null : floatval($raw);
    }

    // ── PHP-side Copper recalculation & validation ──────────────────────────
    // Copper = 100 - Gold Purity - sum of all other elements (excluding copper)
    $goldPurityForCopper = $isSilver
        ? (float)($silver_purity_percent ?? 0)
        : (float)($gold_purity_percent   ?? 0);
    $sumOthers = $goldPurityForCopper;
    foreach ($elementValsRaw as $col => $val) {
        if ($col === 'copper') continue;   // skip copper itself
        if ($val !== null) $sumOthers += $val;
    }
    $copperCalculated = round(100.0 - $sumOthers, 6);

    $php_composition_error = null;
    if ($copperCalculated < 0) {
        $excess = round(abs($copperCalculated), 3);
        $php_composition_error = "Invalid composition: Copper would be {$copperCalculated}%. Total of other elements exceeds 100% by {$excess}%. Please reduce element values.";
    }
    // Override whatever the frontend sent for copper with the server-calculated value
    $elementValsRaw['copper'] = ($copperCalculated >= 0) ? $copperCalculated : null;

    // Build final arrays for the INSERT
    $elementCols = []; $elementVals = []; $elementTypes = '';
    foreach ($ALL_ELEMENT_COLUMNS as $col) {
        $elementCols[]  = "`$col`";
        $elementVals[]  = $elementValsRaw[$col];
        $elementTypes  .= 'd';
    }

    // ── Validate uploaded images ──────────────────────────────────────────
    $allowed_types = ['image/jpeg','image/jpg','image/png','image/webp'];
    $max_size      = 45 * 1024; // 45 KB — client compresses to 30-40 KB, this is a small safety buffer
    $photo_paths   = [];

    if (!$php_composition_error) {
        for ($n = 1; $n <= 2; $n++) {
            $key = 'photo_' . $n;
            if (!isset($_FILES[$key]) || $_FILES[$key]['error'] === UPLOAD_ERR_NO_FILE) continue;

            $file = $_FILES[$key];
            if ($file['error'] !== UPLOAD_ERR_OK) {
                $upload_error = "Photo $n upload error (code {$file['error']}).";
                break;
            }
            if ($file['size'] > $max_size) {
                $upload_error = "Photo $n is too large. Please re-select or re-capture the photo so it can be compressed again.";
                break;
            }
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime  = $finfo->file($file['tmp_name']);
            if (!in_array($mime, $allowed_types, true)) {
                $upload_error = "Photo $n must be JPG, PNG, or WEBP.";
                break;
            }
            $photo_paths[$n] = ['tmp' => $file['tmp_name'], 'mime' => $mime];
        }
    }

    // ── Create report + HUID (atomic) ─────────────────────────────────────
    if (!$php_composition_error && !$upload_error) {
        $sql = "INSERT INTO `customer_reports`
            (order_id, customer_name, item_name, service_name, weight,
             gold_purity_percent, silver_purity_percent, karat,
             " . implode(', ', $elementCols) . ",
             gold, joint, hallmark, address)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?,
                    " . implode(', ', array_fill(0, count($elementCols), '?')) . ",
                    ?, ?, NULL, NULL)";
        $types  = 'isssdddd' . $elementTypes . 'dd';
        $params = array_merge(
            [$order_id, $customer_name, $item_name, $service_name, $weight,
             $gold_purity_percent, $silver_purity_percent, $karat],
            $elementVals, [$gold_val, $joint_val]
        );
        try {
            $report_id = insertReportWithHuid($conn, $sql, $types, $params);
        } catch (Throwable $e) {
            error_log('Tunch report create failed: ' . $e->getMessage());
            $report_id    = null;
            $upload_error = "Report could not be created (HUID generation failed). Nothing was saved - please try again.";
        }
    }

    // ── Re-fetch order/items for error redisplay ──────────────────────────
    $needsRedisplay = $php_composition_error || $upload_error;
    if ($needsRedisplay) {
        $stmt = mysqli_prepare($conn, "SELECT order_id, customer_name FROM orders WHERE order_id = ?");
        mysqli_stmt_bind_param($stmt, "i", $order_id);
        mysqli_stmt_execute($stmt);
        $order_data = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        $stmt = mysqli_prepare($conn,
            "SELECT bi.bill_item_id, bi.weight, bi.karat, i.name as item_name, s.name as service_name
             FROM bill_items bi JOIN items i ON bi.item_id=i.id JOIN services s ON bi.service_id=s.id
             WHERE bi.order_id=? AND s.name NOT LIKE '%hallmark%'");
        mysqli_stmt_bind_param($stmt, "i", $order_id);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($result)) $bill_items[] = $row;
        mysqli_stmt_close($stmt);
        // Carry $php_composition_error or $upload_error into the template
        if ($php_composition_error) $upload_error = $php_composition_error;
    } else {
        // Report + HUID already saved atomically above ($report_id)
        $upload_dir = __DIR__ . '/uploads/tunch_reports/';
        if (!is_dir($upload_dir)) mkdir($upload_dir, 0755, true);

        foreach ($photo_paths as $n => $info) {
            $ext_map = ['image/jpeg'=>'jpg','image/jpg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
            $ext     = $ext_map[$info['mime']] ?? 'jpg';
            $filename  = "tunch_{$report_id}_{$n}.{$ext}";
            $dest_path = $upload_dir . $filename;
            $rel_path  = "uploads/tunch_reports/{$filename}";

            if (move_uploaded_file($info['tmp'], $dest_path)) {
                $imgStmt = mysqli_prepare($conn,
                    "INSERT INTO report_images (report_id, img_type, img_number, img_path)
                     VALUES (?, 'tunch', ?, ?)");
                mysqli_stmt_bind_param($imgStmt, 'iis', $report_id, $n, $rel_path);
                mysqli_stmt_execute($imgStmt);
                mysqli_stmt_close($imgStmt);
            }
        }

        header("Location: create_tunch_report.php?report_id=" . $report_id);
        exit;
    }
}

// ── Load existing report ───────────────────────────────────────────────────
if (isset($_GET['report_id'])) {
    $report_id = intval($_GET['report_id']);
    $stmt = mysqli_prepare($conn, "SELECT * FROM customer_reports WHERE id = ?");
    mysqli_stmt_bind_param($stmt, "i", $report_id);
    mysqli_stmt_execute($stmt);
    $report_data = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if ($report_data) {
        // Self-heal: older reports saved without a HUID get one now
        if (empty($report_data['huid'])) {
            try { $report_data['huid'] = assignHuid($conn, $report_id); }
            catch (Throwable $e) { error_log('HUID self-heal failed: ' . $e->getMessage()); }
        }
        $report_created = true;
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Tunch Report — Rajaiswari</title>
    <link rel="icon" type="image/png" href="favicon.png">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.2/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600;700&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js"></script>
    <style>
        :root {
            --bg:#f1f3f6; --surface:#ffffff; --s2:#fafbfc;
            --border:#e4e7ec; --bsoft:#f0f1f3;
            --t1:#111827; --t2:#374151; --t3:#6b7280; --t4:#9ca3af;
            --blue:#2563eb;   --blue-bg:#eff6ff;   --blue-b:#bfdbfe;
            --green:#059669;  --green-bg:#ecfdf5;  --green-b:#a7f3d0;
            --amber:#d97706;  --amber-bg:#fffbeb;  --amber-b:#fde68a;
            --red:#dc2626;    --red-bg:#fef2f2;    --red-b:#fecaca;
            --violet:#7c3aed; --violet-bg:#f5f3ff;
            --r:10px; --rs:6px;
            --sh:0 1px 3px rgba(0,0,0,.06),0 1px 2px rgba(0,0,0,.04);
        }
        *,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
        body{font-family:'DM Sans',sans-serif;font-size:14px;background:var(--bg);color:var(--t1);-webkit-font-smoothing:antialiased;min-height:100vh;}

        /* Shell */
        .page-shell{margin-left:200px;min-height:100vh;display:flex;flex-direction:column;}
        .top-bar{position:sticky;top:0;z-index:200;height:54px;background:var(--surface);border-bottom:1px solid var(--border);box-shadow:var(--sh);display:flex;align-items:center;padding:0 22px;gap:12px;flex-shrink:0;}
        .tb-ico{width:32px;height:32px;border-radius:8px;display:flex;align-items:center;justify-content:center;font-size:13px;background:var(--violet-bg);color:var(--violet);flex-shrink:0;}
        .tb-title{font-size:1.0625rem;font-weight:700;color:var(--t1);}
        .tb-sub{font-size:.78rem;color:var(--t4);}
        .tb-right{margin-left:auto;display:flex;gap:7px;align-items:center;}

        /* Buttons */
        .btn-pos{display:inline-flex;align-items:center;gap:6px;height:34px;padding:0 14px;border:none;border-radius:var(--rs);font-family:inherit;font-size:.8125rem;font-weight:600;cursor:pointer;transition:all .15s;text-decoration:none;white-space:nowrap;}
        .btn-ghost{background:var(--surface);color:var(--t2);border:1.5px solid var(--border);}
        .btn-ghost:hover{background:var(--s2);border-color:#9ca3af;color:var(--t1);}
        .btn-blue{background:var(--blue);color:#fff;} .btn-blue:hover{background:#1d4ed8;}
        .btn-green{background:var(--green);color:#fff;} .btn-green:hover{background:#047857;}
        .btn-green:disabled{background:#6b7280;cursor:not-allowed;opacity:.7;}
        .btn-amber{background:var(--amber);color:#fff;} .btn-amber:hover{background:#b45309;}
        .btn-violet{background:var(--violet);color:#fff;} .btn-violet:hover{background:#6d28d9;}

        /* Split */
        .split-body{padding:18px 16px 60px;}
        .split-left{display:flex;flex-direction:column;gap:14px;}
        .split-right{display:flex;flex-direction:column;gap:14px;}
        .col-divider{border-left:2px solid var(--border);}

        /* Placeholder */
        .rp-placeholder{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:10px;min-height:300px;color:var(--t4);text-align:center;background:var(--surface);border:1px solid var(--border);border-radius:var(--r);box-shadow:var(--sh);}
        .rp-placeholder-icon{width:50px;height:50px;border-radius:12px;background:var(--border);display:flex;align-items:center;justify-content:center;font-size:20px;color:var(--t4);}
        .rp-placeholder h3{font-size:.875rem;font-weight:700;color:var(--t3);margin:0;}
        .rp-placeholder p{font-size:.8rem;color:var(--t4);margin:0;max-width:190px;line-height:1.5;}

        /* Section cards */
        .sec{background:var(--surface);border:1px solid var(--border);border-radius:var(--r);box-shadow:var(--sh);overflow:hidden;}
        .sec-hd{display:flex;align-items:center;gap:9px;padding:11px 18px;background:var(--s2);border-bottom:1px solid var(--bsoft);}
        .sec-ico{width:26px;height:26px;border-radius:var(--rs);display:flex;align-items:center;justify-content:center;font-size:11px;flex-shrink:0;}
        .si-vi{background:var(--violet-bg);color:var(--violet);}
        .si-bl{background:var(--blue-bg);color:var(--blue);}
        .si-am{background:var(--amber-bg);color:var(--amber);}
        .si-gr{background:var(--green-bg);color:var(--green);}
        .si-rd{background:var(--red-bg);color:var(--red);}
        .sec-title{font-size:.875rem;font-weight:700;color:var(--t1);}
        .sec-body{padding:18px;}
        .sec-title-note{margin-left:auto;font-size:.75rem;color:var(--amber);font-weight:600;}

        /* Alerts */
        .pos-alert{display:flex;align-items:flex-start;gap:10px;padding:12px 16px;border-radius:var(--rs);font-size:.875rem;font-weight:500;}
        .pos-alert.danger{background:var(--red-bg);border:1px solid var(--red-b);border-left:3px solid var(--red);color:#991b1b;}
        .pos-alert.info{background:var(--blue-bg);border:1px solid var(--blue-b);border-left:3px solid var(--blue);color:#1e40af;}
        .pos-alert.amber{background:var(--amber-bg);border:1px solid var(--amber-b);border-left:3px solid var(--amber);color:#92400e;}
        .pos-alert.success{background:var(--green-bg);border:1px solid var(--green-b);border-left:3px solid var(--green);color:#065f46;}

        /* Labels & inputs */
        .lbl{display:block;font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:var(--t3);margin-bottom:5px;}
        .lbl .req{color:var(--red);margin-left:2px;}
        .fc{width:100%;height:36px;padding:0 10px;border:1.5px solid var(--border);border-radius:var(--rs);font-family:inherit;font-size:.875rem;color:var(--t2);background:var(--surface);outline:none;transition:border-color .15s,box-shadow .15s;}
        .fc:focus{border-color:var(--blue);box-shadow:0 0 0 3px rgba(37,99,235,.1);}
        .fc.editable{background:var(--amber-bg);border-color:var(--amber-b);}
        .fc.editable:focus{border-color:var(--amber);box-shadow:0 0 0 3px rgba(217,119,6,.1);}
        textarea.fc{height:auto;padding:8px 10px;resize:vertical;}

        /* Copper field states */
        .fc.copper-auto{background:#eff6ff;border-color:#bfdbfe;color:#1e40af;font-family:'DM Mono',monospace;}
        .fc.copper-error{background:var(--red-bg) !important;border-color:var(--red) !important;color:var(--red) !important;}

        .fetch-row{display:flex;gap:10px;align-items:flex-end;}
        .form-actions{display:flex;justify-content:flex-end;padding:14px 18px;background:var(--s2);border-top:1px solid var(--border);}

        /* Bill item cards */
        .item-cards{display:flex;flex-direction:column;gap:8px;}
        .item-card{display:flex;align-items:center;gap:12px;padding:10px 14px;border:2px solid var(--border);border-radius:var(--rs);cursor:pointer;transition:all .2s;}
        .item-card:hover{border-color:var(--blue-b);background:var(--blue-bg);}
        .item-card.selected{border-color:var(--green);background:var(--green-bg);}
        .item-card input[type=radio]{accent-color:var(--green);flex-shrink:0;}
        .item-card-info{flex:1;display:flex;flex-wrap:wrap;gap:6px 16px;}
        .ic-tag{display:inline-flex;align-items:center;gap:4px;font-size:.8rem;color:var(--t2);}
        .ic-tag strong{color:var(--t1);font-weight:700;}

        /* XRF */
        .xrf-textarea{font-family:'DM Mono',monospace;font-size:12px;line-height:1.6;}
        .parse-btn{margin-top:8px;}

        /* ── Composition progress bar ── */
        .comp-progress-wrap{padding:10px 18px 0;display:flex;flex-direction:column;gap:6px;}
        .comp-progress-header{display:flex;align-items:center;justify-content:space-between;}
        .comp-progress-label{font-size:.78rem;font-weight:700;color:var(--t3);text-transform:uppercase;letter-spacing:.05em;}
        .comp-progress-pct{font-size:.82rem;font-weight:700;font-family:'DM Mono',monospace;}
        .comp-progress-bar-track{height:8px;background:var(--bg);border-radius:4px;overflow:hidden;border:1px solid var(--border);}
        .comp-progress-bar-fill{height:100%;border-radius:4px;transition:width .2s ease,background-color .2s ease;}

        /* Karat live display */
        .karat-live-badge{display:inline-flex;align-items:center;gap:5px;padding:3px 10px;border-radius:20px;font-size:.78rem;font-weight:700;background:var(--green-bg);border:1px solid var(--green-b);color:#065f46;font-family:'DM Mono',monospace;transition:all .2s;}
        .karat-live-badge.hidden{opacity:0;pointer-events:none;}

        /* Composition error banner */
        .comp-error-banner{display:none;margin:0 18px 10px;padding:9px 14px;background:var(--red-bg);border:1px solid var(--red-b);border-left:3px solid var(--red);border-radius:var(--rs);font-size:.8125rem;color:#991b1b;font-weight:500;}
        .comp-error-banner.visible{display:flex;gap:8px;align-items:flex-start;}

        /* ── Drag & drop photo zones ── */
        .dz-wrap{display:flex;flex-direction:column;gap:6px;}
        .drop-zone{position:relative;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:6px;height:130px;border:2px dashed var(--border);border-radius:var(--rs);cursor:pointer;background:var(--s2);transition:border-color .15s,background .15s;overflow:hidden;}
        .drop-zone:hover,.drop-zone.dz-over{border-color:var(--violet);background:var(--violet-bg);}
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
        .cam-box-actions{display:flex;gap:8px;justify-content:flex-end;margin-top:12px;}
        .cam-error{
            display:none;padding:10px 12px;border-radius:var(--rs);
            background:var(--red-bg);border:1px solid var(--red-b);color:#991b1b;
            font-size:.8rem;margin-bottom:10px;
        }
        .cam-error.show{display:block;}

        /* ── Report styles (Arial throughout) ── */
        .report-wrap{padding:20px 22px 60px;display:flex;flex-direction:column;gap:14px;max-width:860px;}
        .tunch-preview{width:auto;max-width:700px;padding:0 30px;background:white;border:1px solid var(--border);border-radius:var(--r);box-shadow:var(--sh);overflow:hidden;}
        .tunch-container{padding:6px 20px 10px;background:white;position:relative;font-family:Arial,Helvetica,sans-serif;}
        .tunch-container::before{content:'';position:absolute;top:50%;left:50%;transform:translate(-50%,-50%) rotate(-25deg);width:200px;height:200px;background-image:url('Varifiedstamp.png');background-size:contain;background-repeat:no-repeat;background-position:center;opacity:0.2;z-index:1;pointer-events:none;}
        .tunch-container > *{position:relative;z-index:2;}
        .report-header{display:flex;justify-content:space-between;align-items:flex-start;}
        .customer-info{flex:1;}
        .customer-info-line{margin:0;padding:0;font-size:13px;line-height:1.7;display:flex;color:#000;font-weight:600;font-family:Arial,Helvetica,sans-serif;}
        .customer-info-line.customer-name{font-size:19px;font-weight:700;margin-bottom:2px;}
        .info-label{display:inline-block;min-width:110px;font-weight:600;}
        .info-colon{display:inline-block;width:12px;text-align:center;}
        .info-value{flex:1;font-weight:600;}
        .weight-conversion{font-size:11px;color:#333;font-weight:600;margin-left:8px;}
        .qr-section{width:95px;text-align:center;padding:4px 4px 0 4px;flex-shrink:0;}
        .qr-section #qrcode{display:inline-block;}
        .qr-date{font-size:10px;color:#000;font-weight:700;line-height:1.4;margin-top:0;white-space:nowrap;font-family:Arial,Helvetica,sans-serif;}
        .solid-line{border:none;border-top:2px solid #000000 !important;margin:0;color:#000000;background-color:#000000;opacity:1;}
        .quality-info{font-size:21px;font-weight:700;margin:3px 0;line-height:1.4;display:flex;justify-content:space-around;flex-wrap:wrap;gap:16px;color:#000;font-family:Arial,Helvetica,sans-serif;text-align:center;}
        .quality-info span{white-space:nowrap;}
        .composition-table{width:100%;margin:2px 0 0;font-size:11px;line-height:1.2;border-collapse:collapse;font-family:Arial,Helvetica,sans-serif;}
        .composition-table td{padding:1px 4px;font-weight:600;vertical-align:top;}
        .composition-table td.element-name{text-align:left;padding-right:2px;}
        .composition-table td.element-colon{text-align:center;padding:1px 2px;}
        .composition-table td.element-value{text-align:left;padding-left:2px;padding-right:12px;}
        .report-note{font-size:10px;line-height:1.35;margin:2px 0 0;font-weight:600;color:#000;font-family:Arial,Helvetica,sans-serif;}
        .bottom-section{width:100%;border-collapse:collapse;margin-top:5px;}
        .bottom-section td{padding:0;vertical-align:bottom;}
        .photo-cell{width:66.66%;padding-right:8px;vertical-align:bottom;}
        .right-cell{width:33.33%;padding-left:8px;vertical-align:top;}
        .report-photos{display:flex;gap:6px;flex-wrap:wrap;}
        .report-photos img{width:auto;height:100px;object-fit:contain;border-radius:3px;border:1px solid #ddd;}
        .gold-joint-row{font-size:11px;font-weight:700;color:#000;font-family:Arial,Helvetica,sans-serif;display:flex;justify-content:flex-end;gap:16px;flex-wrap:wrap;padding-top:2px;}
        .gold-joint-row span{white-space:nowrap;}
        .sig-wrap{margin-top:auto;padding-top:4px;}
        .sig-line-inner{border-top:1px solid #000;padding-top:3px;text-align:center;}
        .sig-text{font-size:10px;font-weight:700;color:#000;letter-spacing:.03em;font-family:Arial,Helvetica,sans-serif;}
        .right-cell-inner{display:flex;flex-direction:column;justify-content:space-between;min-height:110px;}
        .report-actions{display:flex;align-items:center;justify-content:center;gap:10px;padding:16px 18px;background:var(--s2);border:1px solid var(--border);border-radius:var(--r);box-shadow:var(--sh);flex-wrap:wrap;}

        @media(max-width:991.98px){.page-shell{margin-left:0;}.top-bar{top:52px;}.col-divider{border-left:none;border-top:2px solid var(--border);padding-top:14px;margin-top:0;}}
        @media print {
            *{-webkit-print-color-adjust:exact !important;print-color-adjust:exact !important;}
            body{background:#fff !important;}
            #app-navbar,nav,aside,#navbar,.navbar,[class*="navbar"],[class*="sidebar"],
            .top-bar,.split-body,.report-actions,.pos-alert,
            .report-wrap > *:not(.tunch-preview){display:none !important;}
            .page-shell{margin-left:0 !important;}
            .report-wrap{padding:0 !important;margin:0 !important;max-width:100% !important;}
            .tunch-preview{max-width:100% !important;border:none !important;box-shadow:none !important;padding:0 !important;}
            .tunch-container{padding:4px 10px 8px !important;}
        }
    </style>
</head>
<body>
<div id="app-navbar"><?php include 'navbar.php'; ?></div>
<div class="page-shell">

<header class="top-bar">
    <div class="tb-ico"><i class="fas fa-flask"></i></div>
    <div>
        <div class="tb-title">Tunch Report</div>
        <div class="tb-sub">Generate purity testing certificate from XRF analysis</div>
    </div>
    <div class="tb-right">
        <?php if ($report_created): ?>
        <a href="create_tunch_report.php" class="btn-pos btn-ghost">
            <i class="fas fa-plus" style="font-size:.6rem;"></i> New Report
        </a>
        <?php endif; ?>
        <a href="dashboard.php" class="btn-pos btn-ghost">
            <i class="fas fa-gauge-high" style="font-size:.6rem;"></i> Dashboard
        </a>
    </div>
</header>

<?php if (!$report_created): ?>

<!-- ═══════════════════════════════════════════ FORM ═══ -->
<div class="split-body">
<div class="row g-0">

<!-- LEFT col -->
<div class="col-12 col-lg-6 pe-lg-3">
<div class="split-left">

    <!-- Step 1 -->
    <div class="sec">
        <div class="sec-hd">
            <span class="sec-ico si-vi"><i class="fas fa-magnifying-glass"></i></span>
            <span class="sec-title">Step 1 — Fetch Order</span>
        </div>
        <div class="sec-body">
            <?php if (isset($error)): ?>
            <div class="pos-alert danger" style="margin-bottom:14px;">
                <i class="fas fa-circle-xmark" style="font-size:.9rem;flex-shrink:0;margin-top:1px;"></i>
                <?= htmlspecialchars($error) ?>
            </div>
            <?php endif; ?>
            <form method="POST">
                <div class="fetch-row">
                    <div>
                        <label class="lbl">Order ID <span class="req">*</span></label>
                        <input type="number" name="order_id" class="fc"
                               style="max-width:200px;font-family:'DM Mono',monospace;"
                               required placeholder="e.g. 1042"
                               value="<?= isset($_POST['order_id']) ? intval($_POST['order_id']) : '' ?>">
                    </div>
                    <button type="submit" name="fetch_order" class="btn-pos btn-blue">
                        <i class="fas fa-magnifying-glass" style="font-size:.6rem;"></i> Fetch Order
                    </button>
                </div>
            </form>
        </div>
    </div>

    <?php if ($order_data && !empty($bill_items)): ?>

    <!-- Step 2 -->
    <div class="sec">
        <div class="sec-hd">
            <span class="sec-ico si-am"><i class="fas fa-list-check"></i></span>
            <span class="sec-title">Step 2 — Select Bill Item</span>
        </div>
        <div class="sec-body">
            <div class="item-cards">
                <?php foreach ($bill_items as $idx => $bi): ?>
                <div class="item-card <?= $idx===0?'selected':'' ?>" onclick="selectBillItem(<?= $idx ?>)">
                    <input type="radio" name="selected_bill_item" id="bi_<?= $idx ?>" value="<?= $idx ?>" <?= $idx===0?'checked':'' ?>>
                    <div class="item-card-info">
                        <span class="ic-tag"><strong><?= htmlspecialchars($bi['item_name']) ?></strong></span>
                        <span class="ic-tag">Weight: <strong><?= htmlspecialchars($bi['weight']) ?> gm</strong></span>
                        <span class="ic-tag">Karat: <strong><?= htmlspecialchars($bi['karat']?:'N/A') ?></strong></span>
                        <span class="ic-tag" style="color:var(--violet);"><?= htmlspecialchars($bi['service_name']) ?></span>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <!-- MAIN FORM -->
    <form method="POST" id="reportForm" enctype="multipart/form-data">
        <input type="hidden" name="order_id"     value="<?= htmlspecialchars($order_data['order_id']) ?>">
        <input type="hidden" name="bill_item_id" id="bill_item_id" value="<?= $bill_items[0]['bill_item_id'] ?>">
        <input type="hidden" name="service_name" id="service_name" value="<?= htmlspecialchars($bill_items[0]['service_name']) ?>">

        <!-- Step 3 -->
        <div class="sec">
            <div class="sec-hd">
                <span class="sec-ico si-bl"><i class="fas fa-user"></i></span>
                <span class="sec-title">Step 3 — Customer &amp; Sample Details</span>
                <span class="sec-title-note"><i class="fas fa-pen" style="font-size:.6rem;"></i> Editable</span>
            </div>
            <div class="sec-body">
                <div style="display:grid;grid-template-columns:2fr 1fr 1fr;gap:12px;">
                    <div>
                        <label class="lbl">Customer Name <span class="req">*</span></label>
                        <input type="text" name="customer_name" id="customer_name" class="fc editable" required
                               value="<?= htmlspecialchars($order_data['customer_name']) ?>">
                    </div>
                    <div>
                        <label class="lbl">Sample Weight (gm) <span class="req">*</span></label>
                        <input type="number" name="weight" id="weight" class="fc editable" step="0.001" required
                               value="<?= $bill_items[0]['weight'] ?>">
                    </div>
                    <div>
                        <label class="lbl">Sample Item Name <span class="req">*</span></label>
                        <input type="text" name="item_name" id="item_name" class="fc editable" required
                               value="<?= htmlspecialchars($bill_items[0]['item_name']) ?>"
                               oninput="updateMetalType()">
                    </div>
                </div>
            </div>
        </div>

        <!-- Step 4 -->
        <div class="sec">
            <div class="sec-hd">
                <span class="sec-ico si-vi"><i class="fas fa-paste"></i></span>
                <span class="sec-title">Step 4 — Paste XRF Analysis Data</span>
            </div>
            <div class="sec-body" style="display:flex;flex-direction:column;gap:12px;">
                <div class="pos-alert amber">
                    <i class="fas fa-bolt" style="font-size:.9rem;flex-shrink:0;margin-top:1px;"></i>
                    <span>Paste your XRF data and click <strong>Auto-Extract</strong> — values fill on the right automatically.</span>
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

    </form>

    <?php endif; ?>

</div>
</div>

<!-- RIGHT col -->
<div class="col-12 col-lg-6 ps-lg-3 col-divider">
<div class="split-right">

    <?php if ($order_data && !empty($bill_items)): ?>
    <div class="sec">
        <div class="sec-hd">
            <span class="sec-ico si-vi"><i class="fas fa-flask"></i></span>
            <span class="sec-title">Step 5 — Testing Results</span>
            <div style="margin-left:auto;">
                <!-- Live karat badge -->
                <span class="karat-live-badge hidden" id="karatLiveBadge">
                    <i class="fas fa-gem" style="font-size:.6rem;"></i>
                    <span id="karatLiveText">0.00K</span>
                </span>
            </div>
        </div>

        <!-- Composition progress bar (inside sec, above sec-body) -->
        <div class="comp-progress-wrap">
            <div class="comp-progress-header">
                <span class="comp-progress-label">Composition total (excl. Gold &amp; Joint)</span>
                <span class="comp-progress-pct" id="compProgressPct" style="color:var(--t3);">0.000%</span>
            </div>
            <div class="comp-progress-bar-track">
                <div class="comp-progress-bar-fill" id="compProgressFill" style="width:0%;background:var(--amber);"></div>
            </div>
        </div>

        <!-- Composition error banner -->
        <div class="comp-error-banner" id="compErrorBanner">
            <i class="fas fa-triangle-exclamation" style="font-size:.9rem;flex-shrink:0;margin-top:1px;"></i>
            <span id="compErrorMsg">Composition error</span>
        </div>

        <div class="sec-body" style="display:flex;flex-direction:column;gap:14px;">

            <div style="display:flex;align-items:center;gap:10px;padding:10px 14px;background:var(--violet-bg);border:1px solid #ddd6fe;border-radius:7px;">
                <span style="font-size:.78rem;font-weight:700;color:var(--violet);text-transform:uppercase;letter-spacing:.05em;white-space:nowrap;" id="purityLabel">Gold Purity</span>
                <input type="number" name="purity_percent" id="purity_percent" class="fc" form="reportForm"
                       step="0.001" min="0" max="100" placeholder="0.000"
                       oninput="updateKaratFromPurity(); updateComposition();"
                       style="font-family:'DM Mono',monospace;height:30px;padding:0 6px;flex:1;">
                <span style="font-size:.82rem;color:var(--t2);white-space:nowrap;">Karat</span>
                <input type="number" name="karat" id="karat" class="fc copper-auto" form="reportForm"
                       step="0.01" min="0" max="24" placeholder="0.00"
                       readonly tabindex="-1"
                       style="font-family:'DM Mono',monospace;height:30px;padding:0 6px;width:80px;" title="Auto-calculated from Gold Purity">
            </div>

            <table style="width:100%;border-collapse:collapse;" id="elementsTable">
            <?php
            $elemOrder = ['silver','copper','zinc','cadmium','iridium','rhodium','cobalt',
                          'germanium','palladium','platinum','iron','tin','lead','gallium',
                          'bismuth','nickel','indium','tungsten','ruthenium','rhenium','osmium',
                          'antimony','titanium','vanadium','manganese'];
            $rows = array_chunk($elemOrder, 3);
            foreach ($rows as $row):
            ?>
            <tr>
                <?php foreach ($row as $el): $isCopper = ($el === 'copper'); ?>
                <td style="padding:2px 4px;white-space:nowrap;">
                    <div style="display:flex;align-items:center;gap:4px;">
                        <span style="font-size:.75rem;font-weight:600;color:var(--t2);min-width:68px;">
                            <?= ucfirst($el) ?>
                            <?php if ($isCopper): ?>
                            <span style="font-size:.6rem;color:var(--blue);font-weight:700;" title="Auto-calculated">●auto</span>
                            <?php endif; ?>
                        </span>
                        <input type="number" name="elem_<?= $el ?>" id="elem_<?= $el ?>"
                               class="fc<?= $isCopper ? ' copper-auto' : '' ?>" form="reportForm"
                               step="0.001" min="0" max="100" placeholder="--------"
                               <?= $isCopper ? 'readonly tabindex="-1"' : 'oninput="updateComposition()"' ?>
                               style="font-family:'DM Mono',monospace;height:30px;padding:0 6px;font-size:.78rem;">
                    </div>
                </td>
                <?php endforeach; ?>
                <?php for ($x=count($row);$x<3;$x++): ?><td></td><?php endfor; ?>
            </tr>
            <?php endforeach; ?>
            </table>

            <div style="display:flex;align-items:center;gap:24px;padding:10px 14px;background:var(--s2);border:1px solid var(--border);border-radius:7px;">
                <span style="font-size:.78rem;font-weight:700;color:var(--t3);text-transform:uppercase;letter-spacing:.05em;white-space:nowrap;">Gold &amp; Joint</span>
                <div style="display:flex;align-items:center;gap:8px;flex:1;">
                    <span style="font-size:.82rem;color:var(--t2);white-space:nowrap;">Gold (K)</span>
                    <div style="flex:1;min-width:0;">
                        <input type="number" name="gold_val" id="gold_val" class="fc" form="reportForm"
                               step="0.001" min="0" max="24" placeholder="0.000"
                               oninput="validateKarat(this)"
                               style="font-family:'DM Mono',monospace;height:30px;padding:0 6px;width:100%;">
                        <span id="gold_val_err" style="display:none;font-size:.7rem;color:var(--red);margin-top:2px;">Must be 0 – 24</span>
                    </div>
                </div>
                <div style="display:flex;align-items:center;gap:8px;flex:1;">
                    <span style="font-size:.82rem;color:var(--t2);white-space:nowrap;">Joint (K)</span>
                    <div style="flex:1;min-width:0;">
                        <input type="number" name="joint_val" id="joint_val" class="fc" form="reportForm"
                               step="0.001" min="0" max="24" placeholder="0.000"
                               oninput="validateKarat(this)"
                               style="font-family:'DM Mono',monospace;height:30px;padding:0 6px;width:100%;">
                        <span id="joint_val_err" style="display:none;font-size:.7rem;color:var(--red);margin-top:2px;">Must be 0 – 24</span>
                    </div>
                </div>
            </div>

        </div>
    </div>

    <!-- Step 6 -->
    <div class="sec">
        <div class="sec-hd">
            <span class="sec-ico si-am"><i class="fas fa-images"></i></span>
            <span class="sec-title">Step 6 — Sample Photos</span>
            <span style="margin-left:auto;font-size:.75rem;color:var(--t4);">Optional · auto-compressed to ~30-40 KB each</span>
        </div>
        <div class="sec-body">
            <?php if ($upload_error): ?>
            <div class="pos-alert danger" style="margin-bottom:14px;">
                <i class="fas fa-circle-xmark" style="font-size:.9rem;flex-shrink:0;margin-top:1px;"></i>
                <?= htmlspecialchars($upload_error) ?>
            </div>
            <?php endif; ?>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;">

                <div class="dz-wrap">
                    <label class="lbl">Photo 1 <span style="font-weight:400;text-transform:none;letter-spacing:0;color:var(--t4);">optional</span></label>
                    <div class="drop-zone" id="dz1"
                         onclick="document.getElementById('photo_1').click()"
                         ondragenter="dzEnter(event,this)" ondragover="dzOver(event)"
                         ondragleave="dzLeave(event,this)" ondrop="dzDrop(event,this,'photo_1','prev1')">
                        <div class="dz-placeholder">
                            <i class="fas fa-cloud-arrow-up"></i>
                            <span>Drag &amp; drop or click</span>
                            <small>JPG · PNG · WEBP · any size, auto-compressed</small>
                        </div>
                        <div class="dz-compressing-overlay">
                            <i class="fas fa-spinner fa-spin"></i>
                            <span>Compressing...</span>
                        </div>
                        <img id="prev1" class="dz-preview" alt="Photo 1">
                        <button type="button" class="dz-clear" onclick="dzClear(event,'dz1','photo_1','prev1')" title="Remove"><i class="fas fa-times"></i></button>
                    </div>
                    <input type="file" id="photo_1" name="photo_1" class="dz-input" form="reportForm"
                           accept=".jpg,.jpeg,.png,.webp" capture="environment"
                           onchange="dzFromInput(this,'dz1','prev1')">
                    <button type="button" class="btn-webcam" onclick="openCamera('photo_1','dz1','prev1')">
                        <i class="fas fa-camera"></i> Use Webcam Instead
                    </button>
                </div>

                <div class="dz-wrap">
                    <label class="lbl">Photo 2 <span style="font-weight:400;text-transform:none;letter-spacing:0;color:var(--t4);">optional</span></label>
                    <div class="drop-zone" id="dz2"
                         onclick="document.getElementById('photo_2').click()"
                         ondragenter="dzEnter(event,this)" ondragover="dzOver(event)"
                         ondragleave="dzLeave(event,this)" ondrop="dzDrop(event,this,'photo_2','prev2')">
                        <div class="dz-placeholder">
                            <i class="fas fa-cloud-arrow-up"></i>
                            <span>Drag &amp; drop or click</span>
                            <small>JPG · PNG · WEBP · any size, auto-compressed</small>
                        </div>
                        <div class="dz-compressing-overlay">
                            <i class="fas fa-spinner fa-spin"></i>
                            <span>Compressing...</span>
                        </div>
                        <img id="prev2" class="dz-preview" alt="Photo 2">
                        <button type="button" class="dz-clear" onclick="dzClear(event,'dz2','photo_2','prev2')" title="Remove"><i class="fas fa-times"></i></button>
                    </div>
                    <input type="file" id="photo_2" name="photo_2" class="dz-input" form="reportForm"
                           accept=".jpg,.jpeg,.png,.webp" capture="environment"
                           onchange="dzFromInput(this,'dz2','prev2')">
                    <button type="button" class="btn-webcam" onclick="openCamera('photo_2','dz2','prev2')">
                        <i class="fas fa-camera"></i> Use Webcam Instead
                    </button>
                </div>

            </div>
        </div>
        <div class="form-actions">
            <button type="submit" name="submit_report" id="submitBtn" form="reportForm"
                    class="btn-pos btn-green" style="height:38px;font-size:.9rem;">
                <i class="fas fa-file-circle-check" style="font-size:.7rem;"></i> Generate Tunch Report
            </button>
        </div>
    </div>

    <?php else: ?>
    <div class="rp-placeholder">
        <div class="rp-placeholder-icon"><i class="fas fa-vial"></i></div>
        <h3>Testing Results</h3>
        <p>Fetch an order on the left to enter composition data here</p>
    </div>
    <?php endif; ?>

</div>
</div>

</div>
</div>

<?php endif; ?>

<!-- ═══════════════════════════════════════════ REPORT ═══ -->
<?php if ($report_created && $report_data):
    $itemLower   = strtolower($report_data['item_name']);
    $isSilver    = strpos($itemLower,'silver')!==false || strpos($itemLower,'চাঁদি')!==false || strpos($itemLower,'rupa')!==false;
    $purityLabel = $isSilver ? 'Silver Purity' : 'Gold Purity';
    $purityValue = $isSilver ? $report_data['silver_purity_percent'] : $report_data['gold_purity_percent'];
    $elementOrder = $isSilver ? $SILVER_ELEMENTS : $GOLD_ELEMENTS;

    $elements = [];
    foreach ($elementOrder as $elName) {
        $col     = strtolower($elName);
        $val     = $report_data[$col] ?? null;
        $display = ($val === null) ? '--------%' : number_format((float)$val, 3) . '%';
        $elements[] = ['name' => $elName, 'value' => $display];
    }

    $goldCode  = $report_data['gold']  !== null ? number_format((float)$report_data['gold'],  3) : '';
    $jointCode = $report_data['joint'] !== null ? number_format((float)$report_data['joint'], 3) : '';
    $nbNote    = 'The report pertains to specific point and not responsible for other point or melting issues.';

    $imgStmt = mysqli_prepare($conn,
        "SELECT img_path FROM report_images WHERE report_id=? AND img_type='tunch' ORDER BY img_number ASC LIMIT 2");
    mysqli_stmt_bind_param($imgStmt, 'i', $report_data['id']);
    mysqli_stmt_execute($imgStmt);
    $imgResult = mysqli_stmt_get_result($imgStmt);
    $report_images = [];
    while ($r = mysqli_fetch_assoc($imgResult)) $report_images[] = $r['img_path'];
    mysqli_stmt_close($imgStmt);
?>
<div class="report-wrap">

    <div class="tunch-preview">
        <div class="tunch-container" id="reportPreview">

            <table style="width:100%;border-collapse:collapse;margin-bottom:0;">
                <tr>
                    <td style="width:72%;vertical-align:top;">
                        <div class="customer-info-line customer-name">Customer Name : <?= htmlspecialchars($report_data['customer_name']) ?></div>
                        <div class="customer-info-line">
                            <span class="info-label">Sample Item</span><span class="info-colon">:</span>
                            <span class="info-value"><?= htmlspecialchars($report_data['item_name']) ?></span>
                        </div>
                        <div class="customer-info-line">
                            <span class="info-label">Sample Weight</span><span class="info-colon">:</span>
                            <span class="info-value"><?= htmlspecialchars($report_data['weight']) ?> Gm<span class="weight-conversion" id="weightConversion"></span></span>
                        </div>
                        <!-- <div class="customer-info-line">
                            <span class="info-label">Bill No</span><span class="info-colon">:</span>
                            <span class="info-value"><?= htmlspecialchars($report_data['order_id']) ?></span>
                        </div> -->
                        <div class="customer-info-line">
                            <span class="info-label">HUID</span><span class="info-colon">:</span>
                            <span class="info-value"><?= htmlspecialchars($report_data['huid'] ?? '') ?></span>
                        </div>
                    </td>
                    <td style="width:28%;vertical-align:top;text-align:center;padding-bottom:0;" class="qr-section">
                        <div id="qrcode" style="display:inline-block;"></div>
                        <div class="qr-date" style="text-align:center;"><?= date('d-M-y', strtotime($report_data['created_at'])) ?> <?= date('g:i A', strtotime($report_data['created_at'])) ?></div>
                    </td>
                </tr>
            </table>

            <hr class="solid-line">
            <div class="quality-info">
                <span><?= $purityLabel ?> : <?= $purityValue !== null ? number_format((float)$purityValue, 2) : 'N/A' ?>%</span>
                <span>Karat : <?= htmlspecialchars($report_data['karat'] ?? 'N/A') ?>K</span>
            </div>
            <hr class="solid-line">

            <?php if (!empty($elements)): ?>
            <table class="composition-table">
                <?php foreach (array_chunk($elements, 3) as $row): ?>
                <tr>
                    <?php foreach ($row as $el): ?>
                    <td class="element-name"><?= htmlspecialchars($el['name']) ?></td>
                    <td class="element-colon">:</td>
                    <td class="element-value"><?= htmlspecialchars($el['value']) ?></td>
                    <?php endforeach; ?>
                    <?php for ($i=count($row);$i<3;$i++): ?><td class="element-name"></td><td class="element-colon"></td><td class="element-value"></td><?php endfor; ?>
                </tr>
                <?php endforeach; ?>
            </table>
            <?php endif; ?>

            <div class="report-note">NB:- <?= htmlspecialchars($nbNote) ?></div>

            <table class="bottom-section">
                <tr>
                    <td class="photo-cell">
                        <?php if (!empty($report_images)): ?>
                        <div class="report-photos">
                            <?php foreach ($report_images as $img_path): ?>
                            <img src="<?= htmlspecialchars($img_path) ?>" alt="Sample photo">
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </td>
                    <td class="right-cell">
                        <div class="right-cell-inner">
                            <div class="gold-joint-row">
                                <?php if ($goldCode !== ''): ?>
                                <span>Gold : <?= htmlspecialchars($goldCode) ?></span>
                                <?php endif; ?>
                                <?php if ($jointCode !== ''): ?>
                                <span>Joint : <?= htmlspecialchars($jointCode) ?></span>
                                <?php endif; ?>
                            </div>
                            <div id="disclaimerText" style="font-size:8px;font-weight:700;color:#dc2626;line-height:1.4;font-family:Arial,Helvetica,sans-serif;margin-top:4px;">
                                বিঃদ্রঃ ১০০% সঠিক টোটাল টন্সের জন্য গলিয়ে টন্স করুন। কাস্টমারের চাহিদার কারণে ফলাফল ভিন্ন হতে পারে, এর দায়ভার আমাদের নয়।
                            </div>
                            <div class="sig-wrap">
                                <div class="sig-line-inner">
                                    <span class="sig-text">Authorized Signature</span>
                                </div>
                            </div>
                        </div>
                    </td>
                </tr>
            </table>

            <div style="text-align:center;font-size:11px;color:#374151;margin:6px 0;color:#D97706;">
                To check the authenticity of this report, scan the QR code or visit <b>www.rajaiswari.com</b> and enter HUID <b><?= htmlspecialchars($report_data['huid'] ?? '') ?></b> to verify this report.
            </div>

        </div>
    </div>

    <div class="report-actions">
        <button id="disclaimerToggleBtn" onclick="toggleDisclaimer()" class="btn-pos btn-green" style="height:38px;font-size:.875rem;">
            <i class="fas fa-toggle-on" id="disclaimerIcon"></i> Disclaimer: ON
        </button>
        <button onclick="copyFullReportImage()" class="btn-pos btn-amber" style="height:38px;font-size:.875rem;">
            <i class="fas fa-copy" style="font-size:.65rem;"></i> Copy Report with QR
        </button>
        <button onclick="window.print()" class="btn-pos btn-ghost" style="height:38px;font-size:.875rem;">
            <i class="fas fa-print" style="font-size:.65rem;"></i> Print Report
        </button>
        <a href="create_tunch_report.php" class="btn-pos btn-green" style="height:38px;font-size:.875rem;">
            <i class="fas fa-plus" style="font-size:.6rem;"></i> Create New Report
        </a>
    </div>

    <div class="pos-alert info">
        <i class="fas fa-circle-info" style="font-size:.9rem;flex-shrink:0;margin-top:1px;"></i>
        <span>Click <strong>Copy Report with QR</strong>, then open MS Word and press <strong>Ctrl+V</strong> to paste.</span>
    </div>

</div>

<script>
    function convertGramToVoriAna(gram) {
        if (!gram || gram <= 0) return '';
        const tp = Math.round((gram / 11.664) * 16 * 6 * 10);
        const b  = Math.floor(tp / 960), r1 = tp % 960;
        const a  = Math.floor(r1 / 60), r2 = r1 % 60;
        const ro = Math.floor(r2 / 10), p = r2 % 10;
        return ` (V:${b} A:${a} R:${ro} P:${p})`;
    }
    document.getElementById('weightConversion').textContent = convertGramToVoriAna(<?= floatval($report_data['weight']) ?>);
    new QRCode(document.getElementById("qrcode"), {
        text: "https://rajaiswari.com/search_report.php?huid=<?= htmlspecialchars($report_data['huid']) ?>",
        width: 90, height: 90
    });
    async function copyFullReportImage() {
        const btn = event.target, orig = btn.innerHTML;
        btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Capturing...';
        try {
            const canvas = await html2canvas(document.getElementById("reportPreview"), { scale:2, useCORS:true, backgroundColor:'#ffffff', logging:false });
            canvas.toBlob(async blob => {
                try {
                    await navigator.clipboard.write([new ClipboardItem({ "image/png": blob })]);
                    btn.disabled = false; btn.innerHTML = orig;
                    alert("✅ Report copied! Press Ctrl+V in MS Word to paste.");
                } catch(e) { btn.disabled = false; btn.innerHTML = orig; alert("❌ Clipboard error: " + e.message); }
            });
        } catch(e) { btn.disabled = false; btn.innerHTML = orig; alert("❌ Capture error: " + e.message); }
    }
</script>
<?php endif; ?>

</div><!-- /page-shell -->

<!-- Webcam capture modal (shared by both photo slots) -->
<div class="cam-modal" id="camModal">
    <div class="cam-box">
        <div class="cam-box-hd">
            <span><i class="fas fa-camera" style="color:var(--violet);margin-right:6px;"></i>Capture Sample Photo</span>
            <i class="fas fa-xmark" onclick="closeCamera()"></i>
        </div>

        <div class="cam-error" id="camError"></div>

        <video id="camVideo" autoplay playsinline muted></video>

        <div class="cam-box-actions">
            <button type="button" class="btn-pos btn-ghost" onclick="closeCamera()">Cancel</button>
            <button type="button" class="btn-pos btn-blue" id="camCaptureBtn" onclick="captureFromCamera()">
                <i class="fas fa-camera" style="font-size:.65rem;"></i> Capture Photo
            </button>
        </div>
    </div>
</div>

<script>
// ─────────────────────────────────────────────────────────────────────────────
// Element lists (mirror PHP)
// ─────────────────────────────────────────────────────────────────────────────
const GOLD_ELEMENTS   = <?= json_encode($GOLD_ELEMENTS) ?>;
const SILVER_ELEMENTS = <?= json_encode($SILVER_ELEMENTS) ?>;
const billItems       = <?= isset($bill_items) ? json_encode($bill_items) : '[]' ?>;

// All element column names (excluding copper — it is auto-calculated)
const ALL_ELEM_COLS = ['silver','platinum','bismuth','palladium','nickel','zinc','antimony',
                       'indium','cadmium','iron','titanium','iridium','tin','ruthenium',
                       'rhodium','lead','vanadium','cobalt','osmium','manganese',
                       'germanium','tungsten','gallium','rhenium'];

// ─────────────────────────────────────────────────────────────────────────────
// Helpers
// ─────────────────────────────────────────────────────────────────────────────
function isSilverItem(name) {
    const l = name.toLowerCase();
    return l.includes('silver') || l.includes('চাঁদি') || l.includes('rupa');
}
function fieldVal(id) {
    const el = document.getElementById(id);
    if (!el) return 0;
    const v = parseFloat(el.value);
    return isNaN(v) ? 0 : v;
}

// ─────────────────────────────────────────────────────────────────────────────
// Core: updateComposition()
// Called on every element input event. Recalculates Copper, updates progress
// bar, shows/hides error banner, and enables/disables submit button.
// ─────────────────────────────────────────────────────────────────────────────
function updateComposition() {
    // 1. Sum all non-copper elements + gold purity
    //    Copper = 100 - Gold Purity - sum of all other elements
    const goldPurity = fieldVal('purity_percent');
    let sumOthers = goldPurity;
    ALL_ELEM_COLS.forEach(col => { sumOthers += fieldVal('elem_' + col); });
    sumOthers = parseFloat(sumOthers.toFixed(6));

    // 2. Copper = 100 - (Gold Purity + sumOtherElements)
    const copper = parseFloat((100 - sumOthers).toFixed(6));

    // 3. Update Copper field UI
    const copperInput = document.getElementById('elem_copper');
    if (copperInput) {
        if (copper < 0) {
            copperInput.value = copper.toFixed(3);
            copperInput.classList.remove('copper-auto');
            copperInput.classList.add('copper-error');
        } else {
            copperInput.value = copper.toFixed(3);
            copperInput.classList.remove('copper-error');
            copperInput.classList.add('copper-auto');
        }
    }

    // 4. Progress bar — total = sumOthers + max(copper, 0)
    const total = sumOthers + Math.max(copper, 0);
    const pct   = Math.min(total, 100);
    const fill  = document.getElementById('compProgressFill');
    const pctLbl = document.getElementById('compProgressPct');
    if (fill && pctLbl) {
        fill.style.width = pct + '%';
        if (copper < 0) {
            fill.style.backgroundColor = 'var(--red)';
            pctLbl.style.color = 'var(--red)';
        } else if (Math.abs(total - 100) < 0.001) {
            fill.style.backgroundColor = 'var(--green)';
            pctLbl.style.color = 'var(--green)';
        } else {
            fill.style.backgroundColor = 'var(--amber)';
            pctLbl.style.color = 'var(--amber)';
        }
        pctLbl.textContent = total.toFixed(3) + '%';
    }

    // 5. Error banner
    const banner = document.getElementById('compErrorBanner');
    const msg    = document.getElementById('compErrorMsg');
    if (copper < 0) {
        const excess = Math.abs(copper).toFixed(3);
        if (banner && msg) {
            msg.textContent = `Total exceeds 100% by ${excess}%. Please reduce element values.`;
            banner.classList.add('visible');
        }
    } else {
        if (banner) banner.classList.remove('visible');
    }

    // 6. Submit button gate
    updateSubmitState();
}

// ─────────────────────────────────────────────────────────────────────────────
// Karat: always derived from Gold Purity  →  Karat = (Gold% × 24) / 100
// ─────────────────────────────────────────────────────────────────────────────
function updateKaratFromPurity() {
    const purity    = parseFloat(document.getElementById('purity_percent')?.value);
    const karatInput = document.getElementById('karat');
    const badge      = document.getElementById('karatLiveBadge');
    const liveText   = document.getElementById('karatLiveText');

    if (!isNaN(purity) && purity > 0) {
        const karat = parseFloat(((purity * 24) / 100).toFixed(2));
        // Always overwrite — karat is fully derived from gold purity
        if (karatInput) karatInput.value = karat.toFixed(2);
        if (badge && liveText) {
            liveText.textContent = karat.toFixed(2) + 'K';
            badge.classList.remove('hidden');
        }
    } else {
        if (karatInput) karatInput.value = '';
        if (badge) badge.classList.add('hidden');
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// Submit gate: enable/disable the submit button based on composition validity
// ─────────────────────────────────────────────────────────────────────────────
function updateSubmitState() {
    const submitBtn = document.getElementById('submitBtn');
    if (!submitBtn) return;

    // Check copper validity
    const copperInput = document.getElementById('elem_copper');
    const copperVal   = copperInput ? parseFloat(copperInput.value) : 0;
    const isInvalid   = isNaN(copperVal) || copperVal < 0;

    // Check karat range errors
    const goldErr  = document.getElementById('gold_val_err')?.style.display  !== 'none';
    const jointErr = document.getElementById('joint_val_err')?.style.display !== 'none';

    if (isInvalid || goldErr || jointErr) {
        submitBtn.disabled = true;
        submitBtn.title    = isInvalid
            ? 'Fix composition: total exceeds 100%'
            : 'Fix karat value errors before submitting';
    } else {
        submitBtn.disabled = false;
        submitBtn.title    = '';
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// Karat range validator (Gold / Joint fields, 0–24)
// ─────────────────────────────────────────────────────────────────────────────
function validateKarat(input) {
    const val = parseFloat(input.value);
    const err = document.getElementById(input.id + '_err');
    const bad = input.value !== '' && (isNaN(val) || val < 0 || val > 24);
    input.style.borderColor = bad ? 'var(--red)' : '';
    input.style.background  = bad ? 'var(--red-bg)' : '';
    if (err) err.style.display = bad ? 'block' : 'none';
    updateSubmitState();
}

// ─────────────────────────────────────────────────────────────────────────────
// Metal type label (Gold Purity / Silver Purity)
// ─────────────────────────────────────────────────────────────────────────────
function updateMetalType() {
    const name = document.getElementById('item_name')?.value || '';
    const lbl  = document.getElementById('purityLabel');
    if (lbl) lbl.textContent = isSilverItem(name) ? 'Silver Purity' : 'Gold Purity';
}

// ─────────────────────────────────────────────────────────────────────────────
// XRF Auto-Extract
// ─────────────────────────────────────────────────────────────────────────────
function parseXRFData() {
    const input  = document.getElementById('xrf_raw').value;
    const silver = isSilverItem(document.getElementById('item_name').value);
    const pRx    = silver ? /Silver\s+Purity\s*[:\s]+([\d.]+)\s*%/i : /Gold\s+Purity\s*[:\s]+([\d.]+)\s*%/i;
    const pM     = input.match(pRx);
    if (pM) {
        document.getElementById('purity_percent').value = pM[1];
        updateKaratFromPurity();
    }
    const kM = input.match(/Karat\s*[:\s]+([\d.]+)/i);
    if (kM) {
        const karatInput = document.getElementById('karat');
        karatInput.value = kM[1];
        karatInput.dataset.autoSet = '0'; // treat as manual after parse
    }
    const allEls = [...new Set([...GOLD_ELEMENTS, ...SILVER_ELEMENTS])];
    allEls.forEach(el => {
        if (el.toLowerCase() === 'copper') return; // skip — auto-calculated
        const f = document.getElementById('elem_' + el.toLowerCase());
        if (!f) return;
        const m = input.match(new RegExp(el + '\\s*[:\\s]+([\\d.]+|--------)', 'i'));
        f.value = m ? m[1].replace('%','') : '';
    });
    const gM = input.match(/Gold\s*[:\s]+([\d.]+)/i);
    const jM = input.match(/Joint\s*[:\s]+([\d.]+)/i);
    if (gM) document.getElementById('gold_val').value  = gM[1];
    if (jM) document.getElementById('joint_val').value = jM[1];

    // Recalculate copper after paste
    updateComposition();

    const btn = document.querySelector('.parse-btn'), orig = btn.innerHTML;
    btn.innerHTML = '<i class="fas fa-check"></i> Extracted!'; btn.style.background = 'var(--green)';
    setTimeout(() => { btn.innerHTML = orig; btn.style.background = ''; }, 2000);
}

// ─────────────────────────────────────────────────────────────────────────────
// Bill item selector
// ─────────────────────────────────────────────────────────────────────────────
function selectBillItem(i) {
    document.getElementById('bi_' + i).checked    = true;
    document.getElementById('bill_item_id').value = billItems[i].bill_item_id;
    document.getElementById('item_name').value    = billItems[i].item_name;
    document.getElementById('weight').value       = billItems[i].weight;
    document.getElementById('service_name').value = billItems[i].service_name;
    document.getElementById('xrf_raw').value      = '';
    document.getElementById('purity_percent').value = '';
    document.getElementById('karat').value        = '';
    // Clear all element inputs and reset copper
    ALL_ELEM_COLS.forEach(col => {
        const f = document.getElementById('elem_' + col);
        if (f) f.value = '';
    });
    updateComposition();
    updateMetalType();
    document.querySelectorAll('.item-card').forEach(c => c.classList.remove('selected'));
    event.currentTarget.classList.add('selected');
}

document.addEventListener('DOMContentLoaded', () => {
    const first = document.querySelector('.item-card');
    if (first) first.classList.add('selected');
    updateMetalType();
    updateComposition(); // initialise progress bar & copper on load
});

// ─────────────────────────────────────────────────────────────────────────────
// Form submit guard (belt-and-suspenders, JS layer)
// ─────────────────────────────────────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('reportForm');
    if (!form) return;
    form.addEventListener('submit', function(e) {
        const copperInput = document.getElementById('elem_copper');
        const copperVal   = copperInput ? parseFloat(copperInput.value) : 0;
        if (isNaN(copperVal) || copperVal < 0) {
            e.preventDefault();
            document.getElementById('compErrorBanner')?.scrollIntoView({ behavior:'smooth', block:'center' });
            return false;
        }
    });
});

// ─────────────────────────────────────────────────────────────────────────────
// Drag & drop photo upload + compression pipeline (targets 30-40 KB per photo)
// ─────────────────────────────────────────────────────────────────────────────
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

async function handleIncomingFile(file, zoneId, previewId, inputId) {
    if (!ALLOWED_TYPES.includes(file.type)) {
        alert('Only JPG, PNG, or WEBP images are allowed.');
        return;
    }
    const zone = document.getElementById(zoneId);
    zone.classList.add('dz-compressing');
    try {
        const compressedBlob = await compressFileToTarget(file);
        const newFile = new File([compressedBlob], renameToJpg(file.name), { type: 'image/jpeg' });

        const dt = new DataTransfer();
        dt.items.add(newFile);
        document.getElementById(inputId).files = dt.files;
        document.getElementById(previewId).src = URL.createObjectURL(newFile);
        zone.classList.add('has-file');
    } catch (e) {
        alert('Could not process the photo: ' + e.message);
    } finally {
        zone.classList.remove('dz-compressing');
    }
}

function dzFromInput(input, zoneId, previewId) {
    if (input.files && input.files[0]) handleIncomingFile(input.files[0], zoneId, previewId, input.id);
}
function dzEnter(e, zone) { e.preventDefault(); zone.classList.add('dz-over'); }
function dzOver(e) { e.preventDefault(); }
function dzLeave(e, zone) { if (!zone.contains(e.relatedTarget)) zone.classList.remove('dz-over'); }
function dzDrop(e, zone, inputId, previewId) {
    e.preventDefault(); zone.classList.remove('dz-over');
    const file = e.dataTransfer.files[0]; if (!file) return;
    handleIncomingFile(file, zone.id, previewId, inputId);
}
function dzClear(e, zoneId, inputId, previewId) {
    e.stopPropagation();
    document.getElementById(inputId).value = '';
    document.getElementById(previewId).src  = '';
    document.getElementById(zoneId).classList.remove('has-file');
}

// ─────────────────────────────────────────────────────────────────────────────
// Webcam Capture (shared modal — targets whichever photo slot was requested)
// ─────────────────────────────────────────────────────────────────────────────
let camStream       = null;
let camTargetInput  = null;
let camTargetZone   = null;
let camTargetPrev   = null;

async function openCamera(inputId, zoneId, previewId) {
    camTargetInput = inputId;
    camTargetZone  = zoneId;
    camTargetPrev  = previewId;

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
        camStream = await navigator.mediaDevices.getUserMedia({
            video: { width: { ideal: 1280 }, height: { ideal: 720 } },
            audio: false
        });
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

    const rawCanvas = document.createElement('canvas');
    rawCanvas.width  = video.videoWidth;
    rawCanvas.height = video.videoHeight;
    rawCanvas.getContext('2d').drawImage(video, 0, 0, rawCanvas.width, rawCanvas.height);

    const origLabel = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Compressing...';

    try {
        // Resize (if needed) then run the same quality-search pipeline used for file uploads
        const scale = Math.min(1, MAX_DIMENSION / Math.max(rawCanvas.width, rawCanvas.height));
        const resized = document.createElement('canvas');
        resized.width  = Math.round(rawCanvas.width  * scale);
        resized.height = Math.round(rawCanvas.height * scale);
        const rctx = resized.getContext('2d');
        rctx.imageSmoothingEnabled = true;
        rctx.imageSmoothingQuality = 'high';
        rctx.drawImage(rawCanvas, 0, 0, resized.width, resized.height);

        const blob = await compressToRange(resized, TARGET_MIN_BYTES, TARGET_MAX_BYTES);
        const file = new File([blob], `webcam_${Date.now()}.jpg`, { type: 'image/jpeg' });

        const dt = new DataTransfer();
        dt.items.add(file);
        document.getElementById(camTargetInput).files = dt.files;
        document.getElementById(camTargetPrev).src = URL.createObjectURL(file);
        document.getElementById(camTargetZone).classList.add('has-file');

        closeCamera();
    } catch (e) {
        alert('Could not process the captured photo: ' + e.message);
    } finally {
        btn.disabled = false;
        btn.innerHTML = origLabel;
    }
}

document.addEventListener('DOMContentLoaded', () => {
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

function toggleDisclaimer() {
    const div  = document.getElementById('disclaimerText');
    const btn  = document.getElementById('disclaimerToggleBtn');
    const icon = document.getElementById('disclaimerIcon');
    const isOn = div.style.display !== 'none';

    if (isOn) {
        div.style.display    = 'none';
        icon.className       = 'fas fa-toggle-off';
        btn.style.background = 'var(--t3)';
        btn.style.border     = 'none';
        btn.innerHTML        = '<i id="disclaimerIcon" class="fas fa-toggle-off"></i> Disclaimer: OFF';
    } else {
        div.style.display    = 'block';
        icon.className       = 'fas fa-toggle-on';
        btn.style.background = 'var(--green)';
        btn.style.border     = 'none';
        btn.innerHTML        = '<i id="disclaimerIcon" class="fas fa-toggle-on"></i> Disclaimer: ON';
    }
}
</script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.2/js/bootstrap.bundle.min.js"></script>
</body>
</html>