<?php
require_once __DIR__ . '/../patient_data.php';

$record_search = isset($_GET['record_search']) ? strtolower(trim((string) $_GET['record_search'])) : '';
$medical_record_rows = array();
$total_record_count = count($medical_reports) + count($medical_records);
$lab_result_count = 0;
$imaging_count = 0;
$latest_record_date = null;
$latest_lab_date = null;
$latest_imaging_date = null;
$latest_clinical_date = null;

foreach ($medical_reports as $report) {
  $report_date = $report['report_date'] ?: $report['upload_date'];
  $doctor_name = trim((string) $report['reporting_doctor_name']);
  if ($doctor_name === '' && !empty($report['doctor_first_name'])) {
    $doctor_name = 'Dr. ' . $report['doctor_first_name'] . ' ' . $report['doctor_last_name'];
  }

  if ($report['report_type'] === 'lab_result') {
    $lab_result_count++;
    if ($latest_lab_date === null || $report_date > $latest_lab_date) {
      $latest_lab_date = $report_date;
    }
  } elseif ($report['report_type'] === 'scan') {
    $imaging_count++;
    if ($latest_imaging_date === null || $report_date > $latest_imaging_date) {
      $latest_imaging_date = $report_date;
    }
  }
  if ($latest_record_date === null || $report_date > $latest_record_date) {
    $latest_record_date = $report_date;
  }

  $medical_record_rows[] = array(
    'title' => $report['report_title'],
    'type' => ucwords(str_replace('_', ' ', $report['report_type'])),
    'date' => $report_date,
    'doctor' => $doctor_name !== '' ? $doctor_name : '—',
    'status' => 'Available',
    'details' => $report['notes'],
    'file_path' => '../../../modules/staff/views/' . ltrim($report['file_path'], '/\\')
  );
}

foreach ($medical_records as $record) {
  $details = array();
  if (!empty($record['cancer_stage'])) {
    $details[] = 'Stage: ' . $record['cancer_stage'];
  }
  if (!empty($record['treatment_plan'])) {
    $details[] = 'Treatment plan: ' . $record['treatment_plan'];
  }
  if (!empty($record['clinical_notes'])) {
    $details[] = $record['clinical_notes'];
  }

  $doctor_name = 'Dr. ' . $record['doctor_first_name'] . ' ' . $record['doctor_last_name'];
  $medical_record_rows[] = array(
    'title' => $record['diagnosis'],
    'type' => 'Treatment Note',
    'date' => $record['record_date'],
    'doctor' => $doctor_name,
    'status' => 'Reviewed',
    'details' => implode("\n", $details),
    'file_path' => ''
  );
  if ($latest_clinical_date === null || $record['record_date'] > $latest_clinical_date) {
    $latest_clinical_date = $record['record_date'];
  }
  if ($latest_record_date === null || $record['record_date'] > $latest_record_date) {
    $latest_record_date = $record['record_date'];
  }
}

if ($record_search !== '') {
  $medical_record_rows = array_values(array_filter($medical_record_rows, function ($record) use ($record_search) {
    $searchable_text = strtolower(implode(' ', array(
      $record['title'],
      $record['type'],
      $record['date'],
      $record['doctor'],
      $record['details']
    )));
    return strpos($searchable_text, $record_search) !== false;
  }));
}

usort($medical_record_rows, function ($left, $right) {
  return strcmp($right['date'], $left['date']);
});

$format_record_date = function ($date) {
  return $date ? date('d M Y', strtotime($date)) : 'No records yet';
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Medical Records — Apeksha OncoCare</title>
<link rel="stylesheet" href="../../../public/css/base.css?v=3">
<link rel="stylesheet" href="../../../public/css/dashboard.css?v=2">
</head>
<body>

<div class="app">

  <aside class="sidebar">
   <div class="brand">
      <div class="brand-mark">CC</div>
      <div class="brand-text">
        <h1>Apeksha<br>CancerCare</h1>
        <p>Cancer Patient Care</p>
      </div>
    </div>

    <nav class="nav">
      <p class="nav-label">Navigation</p>
      <ul>
        <li><a href="patient_dashboard.php" class="nav-item" title="My Dashboard">
          <span class="icon icon-dashboard" aria-hidden="true"></span>
          <span class="nav-text">My Dashboard</span>
        </a></li>
        <li><a href="patient_profile_edit.php" class="nav-item" title="My Profile">
          <span class="icon icon-profile" aria-hidden="true"></span>
          <span class="nav-text">My Profile</span>
        </a></li>
        <li><a href="patient_appointments.php" class="nav-item" title="Appointments">
          <span class="icon icon-appointments" aria-hidden="true"></span>
          <span class="nav-text">Appointments</span>
        </a></li>
        <li><a href="patient_records.php" class="nav-item active" title="Medical Records">
          <span class="icon icon-records" aria-hidden="true"></span>
          <span class="nav-text">Medical Records</span>
        </a></li>
        <li><a href="patient_prescriptions.php" class="nav-item" title="Prescriptions">
          <span class="icon icon-prescriptions" aria-hidden="true"></span>
          <span class="nav-text">Prescriptions</span>
        </a></li>
        <li><a href="patient_wellness.php" class="nav-item" title="Wellness & Meals">
          <span class="icon icon-wellness" aria-hidden="true"></span>
          <span class="nav-text">Wellness & Meals</span>
        </a></li>
        <li><a href="patient_transport.php" class="nav-item" title="Transport">
          <span class="icon icon-transport" aria-hidden="true"></span>
          <span class="nav-text">Transport</span>
        </a></li>
        <li><a href="patient_drug_availability.php" class="nav-item" title="Drug Availability">
          <span class="icon icon-drug" aria-hidden="true"></span>
          <span class="nav-text">Drug Availability</span>
        </a></li>
        <li><a href="patient_motivation.php" class="nav-item" title="Motivation">
          <span class="icon icon-motivation" aria-hidden="true"></span>
          <span class="nav-text">Motivation</span>
        </a></li>
      </ul>
    </nav>

    <div class="sidebar-user">
      <div class="avatar"><?= htmlspecialchars($patient_initials) ?></div>
      <div>
        <p class="user-name"><?= htmlspecialchars($full_name) ?></p>
        <p class="user-role">Patient</p>
      </div>
    </div>
  </aside>

  <main class="main">

    <header class="topbar">
      <div class="topbar-left">
        <div>
          <h2>Medical Records</h2>
          <p class="date">Lab results, imaging and treatment notes</p>
        </div>
      </div>
      <div class="topbar-actions">
        <a href="../../../logout.php" class="signout-btn">Sign Out</a>
      </div>
    </header>

    <section class="content">

      <div class="stat-grid">
        <div class="card stat-card">
          <div class="stat-icon stat-icon-blue">
            <span class="icon icon-records" aria-hidden="true"></span>
          </div>
          <p class="stat-label">Total Records</p>
          <p class="stat-value"><?= $total_record_count ?></p>
          <p class="stat-sub">Latest: <?= htmlspecialchars($format_record_date($latest_record_date), ENT_QUOTES, 'UTF-8') ?></p>
        </div>
        <div class="card stat-card">
          <div class="stat-icon stat-icon-teal">
            <span class="icon icon-records" aria-hidden="true"></span>
          </div>
          <p class="stat-label">Lab Results</p>
          <p class="stat-value"><?= $lab_result_count ?></p>
          <p class="stat-sub">Latest: <?= htmlspecialchars($format_record_date($latest_lab_date), ENT_QUOTES, 'UTF-8') ?></p>
        </div>
        <div class="card stat-card">
          <div class="stat-icon stat-icon-amber">
            <span class="icon icon-records" aria-hidden="true"></span>
          </div>
          <p class="stat-label">Imaging</p>
          <p class="stat-value"><?= $imaging_count ?></p>
          <p class="stat-sub">Latest: <?= htmlspecialchars($format_record_date($latest_imaging_date), ENT_QUOTES, 'UTF-8') ?></p>
        </div>
        <div class="card stat-card">
          <div class="stat-icon stat-icon-yellow">
            <span class="icon icon-records" aria-hidden="true"></span>
          </div>
          <p class="stat-label">Clinical Notes</p>
          <p class="stat-value"><?= count($medical_records) ?></p>
          <p class="stat-sub">Latest: <?= htmlspecialchars($format_record_date($latest_clinical_date), ENT_QUOTES, 'UTF-8') ?></p>
        </div>
      </div>

      <div class="card list-card wide-card">
        <div class="list-card-header">
          <h3>Search Medical Records</h3>
        </div>

        <form class="search-bar" action="patient_records.php" method="get">
          <div class="search-field">
            <span class="icon icon-search" aria-hidden="true"></span>
            <input type="text" name="record_search" value="<?= htmlspecialchars(isset($_GET['record_search']) ? (string) $_GET['record_search'] : '', ENT_QUOTES, 'UTF-8') ?>" placeholder="Search by record name, type or doctor…">
          </div>
          <button type="submit" class="search-btn">Search</button>
        </form>
        <p class="search-note">Search uploaded reports and clinical records from your medical file.</p>
      </div>

      <div class="card list-card wide-card">
        <div class="list-card-header">
          <h3>Medical Records</h3>
        </div>

        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                <th>Record</th>
                <th>Type</th>
                <th>Date</th>
                <th>Doctor</th>
                <th>Details</th>
                <th>Status</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($medical_record_rows)): ?>
                <tr>
                  <td colspan="7" style="text-align: center; padding: 20px; color: var(--text-muted);">
                    <?= $record_search !== '' ? 'No matching medical records found.' : 'No medical records have been uploaded yet.' ?>
                  </td>
                </tr>
              <?php else: ?>
                <?php foreach ($medical_record_rows as $record): ?>
                  <tr>
                    <td class="med-name"><?= htmlspecialchars($record['title'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars($record['type'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars($format_record_date($record['date']), ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars($record['doctor'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= $record['details'] !== '' ? nl2br(htmlspecialchars($record['details'], ENT_QUOTES, 'UTF-8')) : '—' ?></td>
                    <td><span class="badge badge-done"><?= htmlspecialchars($record['status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                    <td>
                      <?php if ($record['file_path'] !== ''): ?>
                        <a class="link-action" href="<?= htmlspecialchars($record['file_path'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">View</a>
                      <?php else: ?>
                        —
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>

    </section>
  </main>
</div>

<script src="../../../public/js/move-user-to-topbar.js" defer></script>
</body>
</html>
