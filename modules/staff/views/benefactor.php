
<?php
/* =====================================================
   ERROR HANDLING
===================================================== */
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

session_start();

/* =====================================================
   STAFF LOGIN CHECK
===================================================== */
if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? '') !== 'staff'
) {
    header("Location: ../../../login.php");
    exit();
}

/* =====================================================
   DATABASE CONNECTION
===================================================== */
require_once __DIR__ . '/../../../config/database.php';

$conn->set_charset("utf8mb4");

function e($value): string
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function moneyFormat($amount, $currency = 'LKR'): string
{
    return e($currency) . ' ' .
        number_format((float)$amount, 2);
}

function getSlipUrl($path): string
{
    $path = str_replace(
        '\\',
        '/',
        trim((string)$path)
    );

    if (
        $path === '' ||
        strpos($path, '..') !== false ||
        !preg_match(
            '#^uploads/(bank_slips|bank-slips)/[A-Za-z0-9._-]+$#',
            $path
        )
    ) {
        return '';
    }

    return '../../../public/' .
        implode(
            '/',
            array_map('rawurlencode', explode('/', $path))
        );
}

function redirectMessage($message): void
{
    header(
        "Location: benefactor.php?msg=" .
        urlencode($message)
    );
    exit();
}

$staffId = (int)$_SESSION['user_id'];

/* =====================================================
   CREATE BENEFACTOR SUPPORT REQUEST TABLE
===================================================== */
try {

    $conn->query("
        CREATE TABLE IF NOT EXISTS BenefactorSupportRequest (
            request_id INT AUTO_INCREMENT PRIMARY KEY,
            need_id INT NOT NULL UNIQUE,
            created_by_staff_id INT NOT NULL,
            message TEXT,
            status ENUM('Active', 'Closed')
                NOT NULL DEFAULT 'Active',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");

} catch (Throwable $e) {

    error_log(
        "BenefactorSupportRequest table error: " .
        $e->getMessage()
    );
}

/* =====================================================
   CREATE PATIENT SUPPORT REQUIREMENT
   TABLE: patientneed
===================================================== */
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'create_patient_need'
) {

    try {

        $patientId = (int)($_POST['patient_user_id'] ?? 0);
        $needType = trim($_POST['need_type'] ?? '');
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $targetAmount = (float)($_POST['target_amount'] ?? 0);

        $allowedTypes = [
            'Financial Aid',
            'Medication',
            'Equipment'
        ];

        if (
            $patientId <= 0 ||
            !in_array($needType, $allowedTypes, true) ||
            $title === '' ||
            $description === '' ||
            $targetAmount <= 0
        ) {
            redirectMessage('invalid_need');
        }

        /* Check patient exists */
        $patientStmt = $conn->prepare("
            SELECT user_id
            FROM Patient
            WHERE user_id = ?
            LIMIT 1
        ");

        $patientStmt->bind_param("i", $patientId);
        $patientStmt->execute();

        $patientResult = $patientStmt->get_result();

        $patientExists = $patientResult->num_rows > 0;

        $patientStmt->close();

        if (!$patientExists) {
            redirectMessage('patient_not_found');
        }

        /* Insert into patientneed */
        $insertStmt = $conn->prepare("
            INSERT INTO patientneed
            (
                patient_user_id,
                need_type,
                title,
                description,
                target_amount,
                current_amount
            )
            VALUES (?, ?, ?, ?, ?, 0)
        ");

        $insertStmt->bind_param(
            "isssd",
            $patientId,
            $needType,
            $title,
            $description,
            $targetAmount
        );

        $insertStmt->execute();

        $insertStmt->close();

        redirectMessage('need_created');

    } catch (Throwable $e) {

        error_log(
            "Create Patient Requirement Error: " .
            $e->getMessage()
        );

        redirectMessage('operation_failed');
    }
}

/* =====================================================
   SEND SUPPORT REQUEST TO BENEFACTORS
===================================================== */
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'send_support_request'
) {

    $transactionStarted = false;

    try {

        $needId = (int)($_POST['need_id'] ?? 0);

        if ($needId <= 0) {
            redirectMessage('invalid_request');
        }

        $conn->begin_transaction();
        $transactionStarted = true;

        /* Check requirement */
        $checkStmt = $conn->prepare("
            SELECT need_id, title
            FROM patientneed
            WHERE need_id = ?
            LIMIT 1
        ");

        $checkStmt->bind_param("i", $needId);
        $checkStmt->execute();

        $need = $checkStmt->get_result()->fetch_assoc();

        $checkStmt->close();

        if (!$need) {
            throw new Exception(
                "Patient requirement not found."
            );
        }

        /* Check duplicate request */
        $duplicateStmt = $conn->prepare("
            SELECT request_id
            FROM BenefactorSupportRequest
            WHERE need_id = ?
            LIMIT 1
        ");

        $duplicateStmt->bind_param("i", $needId);
        $duplicateStmt->execute();

        $alreadySent =
            $duplicateStmt->get_result()->num_rows > 0;

        $duplicateStmt->close();

        if ($alreadySent) {

            $conn->rollback();
            $transactionStarted = false;

            redirectMessage('request_exists');
        }

        $requestMessage =
            "Patient support requirement: " . $need['title'];

        /* Insert support request */
        $insertRequest = $conn->prepare("
            INSERT INTO BenefactorSupportRequest
            (
                need_id,
                created_by_staff_id,
                message
            )
            VALUES (?, ?, ?)
        ");

        $insertRequest->bind_param(
            "iis",
            $needId,
            $staffId,
            $requestMessage
        );

        $insertRequest->execute();
        $insertRequest->close();

        $conn->commit();
        $transactionStarted = false;

        redirectMessage('request_sent');

    } catch (Throwable $e) {

        if ($transactionStarted) {
            $conn->rollback();
        }

        error_log(
            "Send Support Request Error: " .
            $e->getMessage()
        );

        redirectMessage('operation_failed');
    }
}

/* =====================================================
   GET DATABASE INFORMATION
===================================================== */
try {

    /* DONATION STATISTICS */
    $countResult = $conn->query("
        SELECT
            COUNT(*) AS total,
            COALESCE(
                SUM(status = 'Pending Verification'),
                0
            ) AS pending,
            COALESCE(
                SUM(status = 'Received'),
                0
            ) AS received,
            COALESCE(
                SUM(status = 'Rejected'),
                0
            ) AS rejected
        FROM Donation
    ");

    $countData = $countResult->fetch_assoc();

    $totalDonations = (int)$countData['total'];
    $pendingDonations = (int)$countData['pending'];
    $receivedDonations = (int)$countData['received'];
    $rejectedDonations = (int)$countData['rejected'];

    /* GET PATIENTS */
    $patientsResult = $conn->query("
        SELECT
            user_id,
            first_name,
            last_name
        FROM Patient
        ORDER BY first_name, last_name
    ");

    $patients = $patientsResult->fetch_all(MYSQLI_ASSOC);

    /* GET PATIENT SUPPORT REQUIREMENTS */
    $needsResult = $conn->query("
        SELECT
            pn.need_id,
            pn.patient_user_id,
            pn.need_type,
            pn.title,
            pn.description,
            pn.target_amount,
            pn.current_amount,
            pn.created_at,
            p.first_name,
            p.last_name,
            bsr.request_id

        FROM patientneed pn

        INNER JOIN Patient p
            ON p.user_id = pn.patient_user_id

        LEFT JOIN BenefactorSupportRequest bsr
            ON bsr.need_id = pn.need_id

        ORDER BY pn.created_at DESC
    ");

    /* GET DONATIONS */
    $donationsResult = $conn->query("
        SELECT
            d.donation_id,
            d.benefactor_user_id,
            d.patient_user_id,
            d.need_id,
            d.donation_type,
            d.amount,
            d.currency,
            d.bank_slip_path,
            d.item_name,
            d.quantity,
            d.status,
            d.notes,
            d.created_at,

            b.first_name AS benefactor_first_name,
            b.last_name AS benefactor_last_name,
            b.organization_name,

            p.first_name AS patient_first_name,
            p.last_name AS patient_last_name,

            pn.title AS need_title

        FROM Donation d

        LEFT JOIN Benefactor b
            ON b.user_id = d.benefactor_user_id

        LEFT JOIN Patient p
            ON p.user_id = d.patient_user_id

        LEFT JOIN patientneed pn
            ON pn.need_id = d.need_id

        ORDER BY d.created_at DESC
    ");

} catch (Throwable $e) {

    error_log(
        "Benefactor Page Database Error: " .
        $e->getMessage()
    );

    http_response_code(500);

    exit(
        "Unable to load Benefactor Support. " .
        "Please check the database table names and PHP error log."
    );
}

/* =====================================================
   PAGE MESSAGES
===================================================== */
$msg = $_GET['msg'] ?? '';

$messageText = '';
$messageClass = 'message';

$messages = [

    'need_created' =>
        'Patient support requirement successfully created.',

    'request_sent' =>
        'Support request successfully sent to benefactors.',

    'request_exists' =>
        'A support request has already been sent for this requirement.',

    'invalid_need' =>
        'Please complete all fields correctly.',

    'patient_not_found' =>
        'Selected patient was not found.',

    'invalid_request' =>
        'Invalid support request.',

    'operation_failed' =>
        'Unable to complete the operation. Please check the database error log.',

    'donation_updated' =>
        'Donation status successfully updated.',

    'error' =>
        'Unable to update donation status.'
];

if (isset($messages[$msg])) {

    $messageText = $messages[$msg];

    if (in_array($msg, [
        'request_exists',
        'invalid_need',
        'patient_not_found',
        'invalid_request',
        'operation_failed',
        'error'
    ], true)) {

        $messageClass = 'message error';
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Benefactor Support - Cancer Care</title>

    <link rel="stylesheet"
          href="../../../public/css/styles.css">

    <link rel="stylesheet"
          href="../../../public/css/modules.css">

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: #f5f7fb;
            font-family: Arial, sans-serif;
            color: #263238;
        }

        .main-content {
            margin-left: 260px;
            width: calc(100% - 260px);
            min-height: 100vh;
            padding: 30px;
        }

        .page-header {
            margin-bottom: 25px;
        }

        .page-header h1 {
            margin: 0 0 8px;
            font-size: 27px;
            color: #263b53;
        }

        .page-header p {
            margin: 0;
            color: #77818e;
            font-size: 14px;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 18px;
            margin-bottom: 30px;
        }

        .stat-card,
        .section-card {
            background: #fff;
            border-radius: 12px;
            box-shadow: 0 2px 12px rgba(0,0,0,.05);
        }

        .stat-card {
            padding: 22px;
        }

        .stat-card h3 {
            margin: 0 0 12px;
            font-size: 14px;
            color: #77818e;
            font-weight: 500;
        }

        .stat-card .number {
            font-size: 27px;
            font-weight: bold;
            color: #263b53;
        }

        .section-card {
            padding: 23px;
            margin-bottom: 25px;
        }

        .section-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 20px;
        }

        .section-header h2 {
            margin: 0;
            font-size: 19px;
            color: #263b53;
        }

        .header-actions {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        .search-box,
        .form-control {
            width: 250px;
            max-width: 100%;
            padding: 10px 13px;
            border: 1px solid #dce2e9;
            border-radius: 7px;
            outline: none;
            font-size: 13px;
        }

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 850px;
        }

        th {
            background: #f5f7fa;
            color: #596777;
            text-align: left;
            padding: 13px 12px;
            font-size: 12px;
            white-space: nowrap;
        }

        td {
            padding: 14px 12px;
            border-bottom: 1px solid #edf0f4;
            font-size: 13px;
            vertical-align: middle;
        }

        tr:hover td {
            background: #fafbfd;
        }

        .patient-name,
        .benefactor-name {
            font-weight: 600;
            color: #263b53;
        }

        .sub-text {
            display: block;
            color: #8993a0;
            font-size: 12px;
            margin-top: 5px;
        }

        .progress-area {
            min-width: 130px;
        }

        .progress-info {
            font-size: 11px;
            color: #77818e;
            margin-bottom: 6px;
        }

        .progress-track {
            height: 7px;
            background: #e9edf2;
            border-radius: 10px;
            overflow: hidden;
        }

        .progress-fill {
            height: 100%;
            background: #3b82a0;
            border-radius: 10px;
        }

        .btn {
            border: none;
            border-radius: 6px;
            padding: 9px 13px;
            cursor: pointer;
            font-size: 12px;
            font-weight: 600;
            text-decoration: none;
            display: inline-block;
            text-align: center;
        }

        .btn-create,
        .btn-request {
            background: #286b8a;
            color: #fff;
        }

        .btn-create:hover,
        .btn-request:hover {
            background: #20566f;
        }

        .btn-accept {
            background: #21865b;
            color: #fff;
        }

        .btn-reject {
            background: #c74c4c;
            color: #fff;
        }

        .btn-slip {
            background: #edf3f8;
            color: #286b8a;
            border: 1px solid #d7e3ec;
        }

        .btn-cancel {
            background: #e8edf2;
            color: #45515e;
        }

        .status {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 600;
            white-space: nowrap;
        }

        .status-pending {
            background: #fff2d8;
            color: #a36b00;
        }

        .status-received {
            background: #dff5e9;
            color: #21865b;
        }

        .status-rejected {
            background: #fde5e5;
            color: #bd3d3d;
        }

        .status-requested {
            background: #e3eff8;
            color: #286b8a;
        }

        .status-none {
            background: #edf0f3;
            color: #66717e;
        }

        .action-buttons {
            display: flex;
            gap: 7px;
            align-items: center;
        }

        .action-buttons form {
            display: inline-block;
            margin: 0;
        }

        .message {
            padding: 13px 16px;
            background: #e3f5eb;
            color: #20744c;
            border-radius: 7px;
            margin-bottom: 20px;
            font-size: 13px;
        }

        .message.error {
            background: #fde9e9;
            color: #b63838;
        }

        .empty-message {
            text-align: center;
            padding: 25px;
            color: #8993a0;
        }

        /* MODALS */

        .form-modal,
        .slip-modal {
            display: none;
            position: fixed;
            z-index: 9999;
            inset: 0;
            background: rgba(0,0,0,.65);
            justify-content: center;
            align-items: center;
            padding: 20px;
        }

        .form-modal-content {
            background: #fff;
            width: 550px;
            max-width: 100%;
            max-height: 90vh;
            overflow-y: auto;
            border-radius: 12px;
            padding: 25px;
        }

        .modal-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
        }

        .modal-heading h2 {
            margin: 0;
            color: #263b53;
            font-size: 20px;
        }

        .close-modal {
            border: none;
            background: none;
            font-size: 26px;
            cursor: pointer;
            color: #555;
        }

        .form-group {
            margin-bottom: 16px;
        }

        .form-group label {
            display: block;
            margin-bottom: 7px;
            font-size: 13px;
            font-weight: 600;
            color: #435266;
        }

        .form-group .form-control {
            width: 100%;
            font-size: 14px;
        }

        .form-group textarea {
            min-height: 90px;
            resize: vertical;
        }

        .form-buttons {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            margin-top: 20px;
        }

        .slip-modal-content {
            background: #fff;
            width: 750px;
            max-width: 100%;
            max-height: 90vh;
            border-radius: 12px;
            overflow: hidden;
        }

        .slip-modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 15px 20px;
            border-bottom: 1px solid #eee;
        }

        .slip-modal-header h3 {
            margin: 0;
            font-size: 16px;
        }

        .slip-modal-body {
            padding: 20px;
            text-align: center;
            max-height: 75vh;
            overflow: auto;
        }

        .slip-modal-body img {
            max-width: 100%;
            max-height: 65vh;
            object-fit: contain;
        }

        .slip-modal-body iframe {
            width: 100%;
            height: 65vh;
            border: none;
        }

        @media (max-width: 1100px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media (max-width: 768px) {
            .main-content {
                margin-left: 0;
                width: 100%;
                padding: 18px;
            }

            .stats-grid {
                grid-template-columns: 1fr 1fr;
                gap: 10px;
            }

            .stat-card {
                padding: 15px;
            }

            .stat-card .number {
                font-size: 22px;
            }

            .section-card {
                padding: 15px;
            }

            .section-header {
                align-items: flex-start;
            }

            .search-box {
                width: 100%;
            }
        }

        @media (max-width: 420px) {
            .stats-grid {
                grid-template-columns: 1fr;
            }
        }

    </style>

</head>

<body>

<?php
$activePage = 'benefactor';
require __DIR__ . '/sidebar.php';
?>

<main class="main-content">

    <div class="page-header">

        <h1>Benefactor Support</h1>

        <p>
            Manage patient support requirements and benefactor donations.
        </p>

    </div>

    <?php if ($messageText !== ''): ?>

        <div class="<?php echo e($messageClass); ?>">
            <?php echo e($messageText); ?>
        </div>

    <?php endif; ?>

    <!-- STATISTICS -->

    <div class="stats-grid">

        <div class="stat-card">
            <h3>Total Donations</h3>
            <div class="number">
                <?php echo $totalDonations; ?>
            </div>
        </div>

        <div class="stat-card">
            <h3>Pending Verification</h3>
            <div class="number">
                <?php echo $pendingDonations; ?>
            </div>
        </div>

        <div class="stat-card">
            <h3>Received Donations</h3>
            <div class="number">
                <?php echo $receivedDonations; ?>
            </div>
        </div>

        <div class="stat-card">
            <h3>Rejected Donations</h3>
            <div class="number">
                <?php echo $rejectedDonations; ?>
            </div>
        </div>

    </div>

    <!-- PATIENT SUPPORT REQUIREMENTS -->

    <section class="section-card">

        <div class="section-header">

            <h2>Patient Support Requirements</h2>

            <div class="header-actions">

                <input
                    type="text"
                    class="search-box"
                    id="needSearch"
                    placeholder="Search patient or requirement..."
                >

                <button
                    type="button"
                    class="btn btn-create"
                    onclick="openCreateModal()"
                >
                    + Create Requirement
                </button>

            </div>

        </div>

        <div class="table-wrapper">

            <table id="needsTable">

                <thead>
                    <tr>
                        <th>Patient</th>
                        <th>Support Requirement</th>
                        <th>Type</th>
                        <th>Target Amount</th>
                        <th>Current Amount</th>
                        <th>Progress</th>
                        <th>Request Status</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody>

                <?php if ($needsResult->num_rows > 0): ?>

                    <?php while ($need = $needsResult->fetch_assoc()): ?>

                        <?php

                        $target = (float)$need['target_amount'];
                        $current = (float)$need['current_amount'];

                        $percentage = $target > 0
                            ? min(
                                100,
                                max(0, ($current / $target) * 100)
                            )
                            : 0;

                        ?>

                        <tr>

                            <td>

                                <span class="patient-name">
                                    <?php
                                    echo e(
                                        $need['first_name'] . ' ' .
                                        $need['last_name']
                                    );
                                    ?>
                                </span>

                                <span class="sub-text">
                                    ID: <?php echo (int)$need['patient_user_id']; ?>
                                </span>

                            </td>

                            <td>

                                <strong>
                                    <?php echo e($need['title']); ?>
                                </strong>

                                <span class="sub-text">
                                    <?php echo e($need['description']); ?>
                                </span>

                            </td>

                            <td>
                                <?php echo e($need['need_type']); ?>
                            </td>

                            <td>
                                <?php echo moneyFormat($target); ?>
                            </td>

                            <td>
                                <?php echo moneyFormat($current); ?>
                            </td>

                            <td>

                                <div class="progress-area">

                                    <div class="progress-info">
                                        <?php
                                        echo number_format(
                                            $percentage,
                                            0
                                        );
                                        ?>%
                                    </div>

                                    <div class="progress-track">

                                        <div
                                            class="progress-fill"
                                            style="width: <?php echo $percentage; ?>%;"
                                        ></div>

                                    </div>

                                </div>

                            </td>

                            <td>

                                <?php if (!empty($need['request_id'])): ?>

                                    <span class="status status-requested">
                                        Request Sent
                                    </span>

                                <?php else: ?>

                                    <span class="status status-none">
                                        Not Sent
                                    </span>

                                <?php endif; ?>

                            </td>

                            <td>

                                <?php if (empty($need['request_id'])): ?>

                                    <form
                                        method="POST"
                                        action="benefactor.php"
                                        onsubmit="return confirm('Send this support request to benefactors?');"
                                    >

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="send_support_request"
                                        >

                                        <input
                                            type="hidden"
                                            name="need_id"
                                            value="<?php echo (int)$need['need_id']; ?>"
                                        >

                                        <button
                                            type="submit"
                                            class="btn btn-request"
                                        >
                                            Send Request
                                        </button>

                                    </form>

                                <?php else: ?>

                                    <span class="status status-requested">
                                        Sent
                                    </span>

                                <?php endif; ?>

                            </td>

                        </tr>

                    <?php endwhile; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="8" class="empty-message">
                            No patient support requirements found.
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

    <!-- BENEFACTOR DONATION REQUESTS -->

    <section class="section-card">

        <div class="section-header">

            <h2>Benefactor Donation Requests</h2>

            <input
                type="text"
                class="search-box"
                id="donationSearch"
                placeholder="Search donations..."
            >

        </div>

        <div class="table-wrapper">

            <table id="donationsTable">

                <thead>
                    <tr>
                        <th>Benefactor</th>
                        <th>Donation Type</th>
                        <th>Patient</th>
                        <th>Amount / Item</th>
                        <th>Bank Slip</th>
                        <th>Date</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody>

                <?php if ($donationsResult->num_rows > 0): ?>

                    <?php while ($donation = $donationsResult->fetch_assoc()): ?>

                        <?php

                        $slipUrl = getSlipUrl(
                            $donation['bank_slip_path']
                        );

                        $benefactorName = trim(
                            ($donation['benefactor_first_name'] ?? '') .
                            ' ' .
                            ($donation['benefactor_last_name'] ?? '')
                        );

                        if ($benefactorName === '') {

                            $benefactorName =
                                'Benefactor #' .
                                (int)$donation['benefactor_user_id'];
                        }

                        if (
                            $donation['status'] ===
                            'Pending Verification'
                        ) {

                            $statusClass = 'status-pending';

                        } elseif (
                            $donation['status'] === 'Received'
                        ) {

                            $statusClass = 'status-received';

                        } else {

                            $statusClass = 'status-rejected';
                        }

                        ?>

                        <tr>

                            <td>

                                <span class="benefactor-name">
                                    <?php echo e($benefactorName); ?>
                                </span>

                                <?php if (!empty($donation['organization_name'])): ?>

                                    <span class="sub-text">
                                        <?php
                                        echo e(
                                            $donation['organization_name']
                                        );
                                        ?>
                                    </span>

                                <?php endif; ?>

                            </td>

                            <td>
                                <?php echo e($donation['donation_type']); ?>
                            </td>

                            <td>

                                <?php if (!empty($donation['patient_first_name'])): ?>

                                    <?php

                                    echo e(
                                        $donation['patient_first_name'] .
                                        ' ' .
                                        $donation['patient_last_name']
                                    );

                                    ?>

                                <?php elseif (!empty($donation['need_title'])): ?>

                                    <?php echo e($donation['need_title']); ?>

                                <?php else: ?>

                                    General Donation

                                <?php endif; ?>

                            </td>

                            <td>

                                <?php if ($donation['amount'] !== null): ?>

                                    <?php

                                    echo moneyFormat(
                                        $donation['amount'],
                                        $donation['currency']
                                    );

                                    ?>

                                <?php else: ?>

                                    <?php echo e($donation['item_name']); ?>

                                    <?php if ($donation['quantity'] !== null): ?>

                                        <span class="sub-text">
                                            Quantity:
                                            <?php echo (int)$donation['quantity']; ?>
                                        </span>

                                    <?php endif; ?>

                                <?php endif; ?>

                            </td>

                            <td>

                                <?php if ($slipUrl !== ''): ?>

                                    <button
                                        type="button"
                                        class="btn btn-slip"
                                        data-slip="<?php echo e($slipUrl); ?>"
                                        onclick="viewSlip(this.dataset.slip)"
                                    >
                                        View Slip
                                    </button>

                                <?php else: ?>

                                    <span class="status status-none">
                                        No Slip
                                    </span>

                                <?php endif; ?>

                            </td>

                            <td>
                                <?php
                                echo e(
                                    date(
                                        'Y-m-d',
                                        strtotime($donation['created_at'])
                                    )
                                );
                                ?>
                            </td>

                            <td>

                                <span class="status <?php echo e($statusClass); ?>">
                                    <?php echo e($donation['status']); ?>
                                </span>

                            </td>

                            <td>

                                <?php if (
                                    $donation['status'] ===
                                    'Pending Verification'
                                ): ?>

                                    <div class="action-buttons">

                                        <form
                                            method="POST"
                                            action="medical_actions.php"
                                            onsubmit="return confirm('Accept this donation?');"
                                        >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="update_donation_status"
                                            >

                                            <input
                                                type="hidden"
                                                name="donation_id"
                                                value="<?php echo (int)$donation['donation_id']; ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="status"
                                                value="Received"
                                            >

                                            <button
                                                type="submit"
                                                class="btn btn-accept"
                                            >
                                                Accept
                                            </button>

                                        </form>

                                        <form
                                            method="POST"
                                            action="medical_actions.php"
                                            onsubmit="return confirm('Reject this donation?');"
                                        >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="update_donation_status"
                                            >

                                            <input
                                                type="hidden"
                                                name="donation_id"
                                                value="<?php echo (int)$donation['donation_id']; ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="status"
                                                value="Rejected"
                                            >

                                            <button
                                                type="submit"
                                                class="btn btn-reject"
                                            >
                                                Reject
                                            </button>

                                        </form>

                                    </div>

                                <?php else: ?>

                                    <span class="sub-text">
                                        Already processed
                                    </span>

                                <?php endif; ?>

                            </td>

                        </tr>

                    <?php endwhile; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="8" class="empty-message">
                            No donation requests found.
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

</main>

<!-- CREATE REQUIREMENT MODAL -->

<div class="form-modal" id="createModal">

    <div class="form-modal-content">

        <div class="modal-heading">

            <h2>Create Patient Support Requirement</h2>

            <button
                type="button"
                class="close-modal"
                onclick="closeCreateModal()"
            >
                &times;
            </button>

        </div>

        <form method="POST" action="benefactor.php">

            <input
                type="hidden"
                name="action"
                value="create_patient_need"
            >

            <div class="form-group">

                <label for="patient_user_id">
                    Select Patient
                </label>

                <select
                    class="form-control"
                    id="patient_user_id"
                    name="patient_user_id"
                    required
                >

                    <option value="">
                        -- Select Patient --
                    </option>

                    <?php foreach ($patients as $patient): ?>

                        <option value="<?php echo (int)$patient['user_id']; ?>">

                            <?php

                            echo e(
                                $patient['first_name'] .
                                ' ' .
                                $patient['last_name'] .
                                ' (ID: ' .
                                $patient['user_id'] .
                                ')'
                            );

                            ?>

                        </option>

                    <?php endforeach; ?>

                </select>

            </div>

            <div class="form-group">

                <label for="need_type">
                    Support Type
                </label>

                <select
                    class="form-control"
                    id="need_type"
                    name="need_type"
                    required
                >

                    <option value="">
                        -- Select Support Type --
                    </option>

                    <option value="Financial Aid">
                        Financial Aid
                    </option>

                    <option value="Medication">
                        Medication
                    </option>

                    <option value="Equipment">
                        Equipment
                    </option>

                </select>

            </div>

            <div class="form-group">

                <label for="title">
                    Requirement Title
                </label>

                <input
                    type="text"
                    class="form-control"
                    id="title"
                    name="title"
                    maxlength="255"
                    placeholder="Enter requirement title"
                    required
                >

            </div>

            <div class="form-group">

                <label for="description">
                    Description
                </label>

                <textarea
                    class="form-control"
                    id="description"
                    name="description"
                    placeholder="Describe the patient's support requirement"
                    required
                ></textarea>

            </div>

            <div class="form-group">

                <label for="target_amount">
                    Target Amount (LKR)
                </label>

                <input
                    type="number"
                    class="form-control"
                    id="target_amount"
                    name="target_amount"
                    min="0.01"
                    step="0.01"
                    placeholder="Enter required amount"
                    required
                >

            </div>

            <div class="form-buttons">

                <button
                    type="button"
                    class="btn btn-cancel"
                    onclick="closeCreateModal()"
                >
                    Cancel
                </button>

                <button
                    type="submit"
                    class="btn btn-create"
                >
                    Save Requirement
                </button>

            </div>

        </form>

    </div>

</div>

<!-- BANK SLIP MODAL -->

<div class="slip-modal" id="slipModal">

    <div class="slip-modal-content">

        <div class="slip-modal-header">

            <h3>Bank Payment Slip</h3>

            <button
                type="button"
                class="close-modal"
                onclick="closeSlip()"
            >
                &times;
            </button>

        </div>

        <div
            class="slip-modal-body"
            id="slipContent"
        ></div>

    </div>

</div>

<script>

/* TABLE SEARCH */

function searchTable(inputId, tableId) {

    const input = document.getElementById(inputId);
    const table = document.getElementById(tableId);

    if (!input || !table) return;

    input.addEventListener('input', function () {

        const searchValue = this.value.toLowerCase();

        table.querySelectorAll('tbody tr').forEach(function (row) {

            row.style.display =
                row.textContent.toLowerCase().includes(searchValue)
                    ? ''
                    : 'none';

        });

    });
}

searchTable('needSearch', 'needsTable');
searchTable('donationSearch', 'donationsTable');


/* CREATE MODAL */

function openCreateModal() {

    document.getElementById('createModal').style.display = 'flex';

}

function closeCreateModal() {

    document.getElementById('createModal').style.display = 'none';

}


/* BANK SLIP */

function viewSlip(url) {

    const modal = document.getElementById('slipModal');

    const content = document.getElementById('slipContent');

    const extension = url
        .split('?')[0]
        .split('.')
        .pop()
        .toLowerCase();

    content.innerHTML = '';

    if (
        ['jpg', 'jpeg', 'png', 'gif', 'webp']
        .includes(extension)
    ) {

        const image = document.createElement('img');

        image.src = url;
        image.alt = 'Bank Payment Slip';

        content.appendChild(image);

    } else if (extension === 'pdf') {

        const frame = document.createElement('iframe');

        frame.src = url;

        content.appendChild(frame);

    } else {

        const link = document.createElement('a');

        link.href = url;
        link.target = '_blank';
        link.rel = 'noopener';
        link.textContent = 'Open Bank Slip';

        content.appendChild(link);

    }

    modal.style.display = 'flex';

}


function closeSlip() {

    document.getElementById('slipModal').style.display = 'none';

    document.getElementById('slipContent').innerHTML = '';

}


/* CLOSE MODALS WHEN CLICKING OUTSIDE */

document.getElementById('slipModal').addEventListener(
    'click',
    function (event) {

        if (event.target === this) {
            closeSlip();
        }

    }
);

document.getElementById('createModal').addEventListener(
    'click',
    function (event) {

        if (event.target === this) {
            closeCreateModal();
        }

    }
);

</script>

</body>
</html>
