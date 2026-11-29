<?php
session_start();
require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../report_builder.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../../../index.php");
    exit();
}

$report = isset($_GET['report']) ? $_GET['report'] : '';
$valid  = ['system_summary', 'users', 'donations', 'appointments'];
$show   = (isset($_GET['format']) && $_GET['format'] === 'view' && in_array($report, $valid));
$data   = $show ? build_report_data($conn, $report) : null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports & Analytics - CancerCare</title>
    <link rel="stylesheet" href="../../../public/css/base.css">
</head>
<body>
    <div class="app">
        <?php $current_page = 'analytics'; require_once __DIR__ . '/../../../includes/admin_sidebar.php'; ?>

        <main class="main">
            <header class="topbar">
                <div class="topbar-left">
                    <div>
                        <h2>Reports &amp; Analytics</h2>
                        <p class="date">Export operational and analytical reports</p>
                    </div>
                </div>
                <div class="topbar-actions">
                    <a href="../../../index.php?logout=1" class="signout-btn">Sign Out</a>
                </div>
            </header>

            <div class="content">

                <!-- Generate Report Form -->
                <div class="card form-card">
                    <h3 class="form-title">Generate Hospital Report</h3>
                    <p class="form-subtitle">Choose a report scope and export format.</p>

                    <form method="GET" action="../admin_actions.php" class="form-grid">
                        <input type="hidden" name="action" value="generate_report">
                        <div class="form-field">
                            <label>Report Type</label>
                            <select name="report" required>
                                <option value="system_summary" <?php echo $report === 'system_summary' ? 'selected' : ''; ?>>System Summary</option>
                                <option value="users"          <?php echo $report === 'users' ? 'selected' : ''; ?>>Users</option>
                                <option value="donations"      <?php echo $report === 'donations' ? 'selected' : ''; ?>>Donations</option>
                                <option value="appointments"   <?php echo $report === 'appointments' ? 'selected' : ''; ?>>Appointments</option>
                            </select>
                        </div>
                        <div class="form-field">
                            <label>Format</label>
                            <select name="format" required>
                                <option value="view">View on screen</option>
                                <option value="pdf">PDF Download</option>
                                <option value="csv">CSV Download</option>
                            </select>
                        </div>
                        <div class="form-field" style="align-items: flex-end;">
                            <button type="submit" class="btn-primary">Generate</button>
                        </div>
                    </form>
                </div>

                <?php if ($show && $data): ?>
                    <!-- On-Screen Report -->
                    <div class="card wide-card list-card">
                        <div class="list-card-header">
                            <div>
                                <h3><?php echo htmlspecialchars($data['title']); ?></h3>
                                <p class="table-caption" style="margin: 4px 0 0;">Generated on <?php echo date('M d, Y \a\t h:i A'); ?> &bull; <?php echo count($data['rows']); ?> record(s)</p>
                            </div>
                            <div style="display: flex; gap: 10px;">
                                <a class="btn-secondary" style="text-decoration: none; padding: 8px 14px; font-size: 13px;"
                                   href="../admin_actions.php?action=generate_report&report=<?php echo urlencode($report); ?>&format=pdf">Download PDF</a>
                                <a class="btn-secondary" style="text-decoration: none; padding: 8px 14px; font-size: 13px;"
                                   href="../admin_actions.php?action=generate_report&report=<?php echo urlencode($report); ?>&format=csv">Download CSV</a>
                            </div>
                        </div>
                        <div class="table-wrap">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <?php foreach ($data['columns'] as $col): ?>
                                            <th><?php echo htmlspecialchars($col[0]); ?></th>
                                        <?php endforeach; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($data['rows'])): ?>
                                        <tr><td colspan="<?php echo count($data['columns']); ?>" style="text-align: center; padding: 20px; color: var(--text-muted);">No records found.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($data['rows'] as $row): ?>
                                            <tr>
                                                <?php foreach ($row as $cell): ?>
                                                    <td><?php echo htmlspecialchars((string) $cell); ?></td>
                                                <?php endforeach; ?>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php endif; ?>

            </div>
        </main>
    </div>
</body>
</html>