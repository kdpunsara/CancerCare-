<?php
// Shared report data builder + PDF/CSV exporters for the Admin Reports module.

function build_report_data($conn, $type) {
    switch ($type) {

        case 'users':
            $title   = 'Registered Users Report';
            $columns = [['User ID', 8], ['Username', 20], ['Role', 12], ['Status', 10], ['Created', 12]];
            $res = $conn->query("SELECT user_id, username, role, status, DATE(created_at) AS created
                                 FROM User ORDER BY user_id");
            $rows = [];
            while ($r = $res->fetch_assoc()) {
                $rows[] = [$r['user_id'], $r['username'], $r['role'], $r['status'], $r['created']];
            }
            break;

        case 'donations':
            $title   = 'Donations Report';
            $columns = [['ID', 5], ['Benefactor', 13], ['Patient', 13], ['Type', 9], ['Details', 12], ['Status', 10], ['Date', 10]];
            $sql = "SELECT d.donation_id,
                        COALESCE(CONCAT(bf.first_name, ' ', bf.last_name), bu.username) AS benefactor,
                        COALESCE(CONCAT(p.first_name, ' ', p.last_name), 'General Fund') AS patient,
                        d.donation_type,
                        CASE WHEN d.donation_type = 'Financial Aid'
                             THEN CONCAT('LKR ', FORMAT(d.amount, 0))
                             ELSE CONCAT(d.item_name, ' x', d.quantity) END AS details,
                        d.status, DATE(d.created_at) AS don_date
                    FROM Donation d
                    JOIN User bu ON bu.user_id = d.benefactor_user_id
                    LEFT JOIN Benefactor bf ON bf.user_id = d.benefactor_user_id
                    LEFT JOIN Patient p ON p.user_id = d.patient_user_id
                    ORDER BY d.donation_id";
            $res = $conn->query($sql);
            $rows = [];
            while ($r = $res->fetch_assoc()) {
                $rows[] = [$r['donation_id'], $r['benefactor'], $r['patient'], $r['donation_type'], $r['details'], $r['status'], $r['don_date']];
            }
            break;

        case 'appointments':
            $title   = 'Appointments Report';
            $columns = [['ID', 5], ['Patient', 14], ['Doctor', 14], ['Date', 10], ['Time', 6], ['Reason', 12], ['Status', 10]];
            $sql = "SELECT a.appointment_id,
                        CONCAT(p.first_name, ' ', p.last_name)   AS patient,
                        CONCAT(dr.first_name, ' ', dr.last_name) AS doctor,
                        a.appointment_date, a.appointment_time, a.reason,
                        CASE WHEN a.appointment_date < CURDATE() THEN 'completed' ELSE 'upcoming' END AS status
                    FROM Appointment a
                    JOIN Patient p  ON p.user_id  = a.patient_user_id
                    JOIN Doctor  dr ON dr.user_id = a.doctor_user_id
                    ORDER BY a.appointment_date DESC, a.appointment_time ASC";
            $res = $conn->query($sql);
            $rows = [];
            while ($r = $res->fetch_assoc()) {
                $rows[] = [$r['appointment_id'], $r['patient'], $r['doctor'], $r['appointment_date'], substr($r['appointment_time'], 0, 5), $r['reason'], $r['status']];
            }
            break;

        default: // system_summary
            $type    = 'system_summary';
            $title   = 'Hospital System Summary';
            $columns = [['Metric', 48], ['Value', 18]];
            $cnt = function ($sql) use ($conn) { return (int) $conn->query($sql)->fetch_assoc()['c']; };
            $rows = [
                ['Total Registered Users',        $cnt("SELECT COUNT(*) c FROM User")],
                ['  - Patients',                  $cnt("SELECT COUNT(*) c FROM User WHERE role='patient'")],
                ['  - Doctors',                   $cnt("SELECT COUNT(*) c FROM User WHERE role='doctor'")],
                ['  - Medical Staff',             $cnt("SELECT COUNT(*) c FROM User WHERE role='staff'")],
                ['  - Pharmacists',               $cnt("SELECT COUNT(*) c FROM User WHERE role='pharmacist'")],
                ['  - Benefactors',               $cnt("SELECT COUNT(*) c FROM User WHERE role='benefactor'")],
                ['  - Admins',                    $cnt("SELECT COUNT(*) c FROM User WHERE role='admin'")],
                ['Total Appointments',            $cnt("SELECT COUNT(*) c FROM Appointment")],
                ['  - Upcoming',                  $cnt("SELECT COUNT(*) c FROM Appointment WHERE appointment_date >= CURDATE()")],
                ['  - Past',                      $cnt("SELECT COUNT(*) c FROM Appointment WHERE appointment_date < CURDATE()")],
                ['Total Donations',               $cnt("SELECT COUNT(*) c FROM Donation")],
                ['  - Received',                  $cnt("SELECT COUNT(*) c FROM Donation WHERE status='Received'")],
                ['Total Financial Aid (LKR)',     $conn->query("SELECT COALESCE(SUM(amount),0) c FROM Donation WHERE donation_type='Financial Aid'")->fetch_assoc()['c']],
                ['Medical Records on File',       $cnt("SELECT COUNT(*) c FROM MedicalRecord")],
                ['Prescriptions Issued',          $cnt("SELECT COUNT(*) c FROM Prescription")],
            ];
    }
    return ['type' => $type, 'title' => $title, 'columns' => $columns, 'rows' => $rows];
}

// ---------- Formatting helpers ----------
function report_text_line(array $columns, array $row) {
    $parts = [];
    foreach ($columns as $i => $col) {
        $val = isset($row[$i]) ? (string) $row[$i] : '';
        $parts[] = str_pad(substr($val, 0, $col[1]), $col[1]);
    }
    return implode(' | ', $parts);
}

function report_csv_download($filename, array $data) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fputcsv($out, [$data['title']]);
    fputcsv($out, ['Generated: ' . date('Y-m-d H:i')]);
    fputcsv($out, []);
    fputcsv($out, array_map(function ($c) { return $c[0]; }, $data['columns']));
    foreach ($data['rows'] as $row) fputcsv($out, $row);
    fclose($out);
    exit;
}

// ---------- Pure-PHP PDF writer (no external libraries) ----------
function pdf_escape($s) {
    $s = str_replace(["\xE2\x80\x94", "\xE2\x80\x93", "\xC2\xB7"], ['-', '-', '-'], $s); // em/en dash, middle dot
    $s = preg_replace('/[^\x20-\x7E]/', '', $s); // strip any remaining non-ASCII
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
}

function report_pdf_download($filename, array $data) {
    $width = 0;
    foreach ($data['columns'] as $c) $width += $c[1];
    $width += 3 * (count($data['columns']) - 1);

    $lines = [report_text_line($data['columns'], array_map(function ($c) { return $c[0]; }, $data['columns'])),
              str_repeat('-', $width)];
    if (empty($data['rows'])) {
        $lines[] = '(no records found)';
    } else {
        foreach ($data['rows'] as $row) $lines[] = report_text_line($data['columns'], $row);
    }

    $pages = array_chunk($lines, 52);
    $numPages = count($pages);

    $objs = [];
    $objs[1] = "<< /Type /Catalog /Pages 2 0 R >>";
    $kids = [];
    for ($i = 0; $i < $numPages; $i++) $kids[] = (5 + $i * 2) . " 0 R";
    $objs[2] = "<< /Type /Pages /Kids [" . implode(' ', $kids) . "] /Count $numPages >>";
    $objs[3] = "<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>";

    for ($i = 0; $i < $numPages; $i++) {
        $contentNum = 4 + $i * 2;
        $pageNum    = 5 + $i * 2;
        $stream = "BT\n/F1 9 Tf\n12 TL\n50 800 Td\n";
        foreach ($pages[$i] as $line) {
            $stream .= "(" . pdf_escape($line) . ") Tj\nT*\n";
        }
        $stream .= "ET";
        $objs[$contentNum] = "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream";
        $objs[$pageNum] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents $contentNum 0 R >>";
    }

    $pdf = "%PDF-1.4\n";
    $offsets = [];
    $maxObj = 3 + 2 * $numPages;
    for ($o = 1; $o <= $maxObj; $o++) {
        $offsets[$o] = strlen($pdf);
        $pdf .= "$o 0 obj\n" . $objs[$o] . "\nendobj\n";
    }
    $xrefPos = strlen($pdf);
    $pdf .= "xref\n0 " . ($maxObj + 1) . "\n0000000000 65535 f \n";
    for ($o = 1; $o <= $maxObj; $o++) $pdf .= sprintf("%010d 00000 n \n", $offsets[$o]);
    $pdf .= "trailer\n<< /Size " . ($maxObj + 1) . " /Root 1 0 R >>\nstartxref\n" . $xrefPos . "\n%%EOF";

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}