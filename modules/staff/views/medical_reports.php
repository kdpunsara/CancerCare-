
<?php
session_start();

/* STAFF LOGIN CHECK */
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'staff') {
    header("Location: ../../../login.php");
    exit();
}

/* DATABASE CONNECTION */
require_once __DIR__ . '/../../../config/database.php';

if (!isset($conn) || !$conn) {
    die("Database connection failed.");
}

mysqli_set_charset($conn, "utf8mb4");

$success = "";
$error = "";

/* UPLOAD DIRECTORY */
$uploadDir = __DIR__ . '/uploads/medical_reports/';
$uploadUrl = 'uploads/medical_reports/';

/* CREATE UPLOAD FOLDER */
if (!is_dir($uploadDir)) {
    if (!mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
        $error = "Cannot create upload folder. Please create it manually: " . $uploadDir;
    }
}

/* CHECK FOLDER PERMISSION */
if (is_dir($uploadDir) && !is_writable($uploadDir)) {
    $error = "Upload folder is not writable. Please give write permission to: " . $uploadDir;
}

/* HANDLE REPORT UPLOAD */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_report'])) {

    $destination = null;

    try {

        if ($error !== "") {
            throw new Exception($error);
        }

        $patientId = (int)($_POST['patient_id'] ?? 0);
        $doctorId = !empty($_POST['doctor_id'])
            ? (int)$_POST['doctor_id']
            : null;

        $reportTitle = trim($_POST['report_title'] ?? '');
        $cancerType = trim($_POST['cancer_type'] ?? '');
        $cancerStage = trim($_POST['cancer_stage'] ?? '');
        $stageDetails = trim($_POST['stage_details'] ?? '');
        $reportType = $_POST['report_type'] ?? '';
        $reportDate = $_POST['report_date'] ?? '';
        $reportDetails = trim($_POST['report_details'] ?? '');
        $doctorName = trim($_POST['doctor_name'] ?? '');

        $uploadedBy = (int)$_SESSION['user_id'];

        /* VALID REPORT TYPES */
        $allowedReportTypes = [
            'lab_result',
            'scan',
            'biopsy',
            'discharge_summary',
            'other'
        ];

        /* BASIC VALIDATION */
        if ($patientId <= 0) {
            throw new Exception("Please select a patient.");
        }

        if ($reportTitle === '') {
            throw new Exception("Please enter the report title.");
        }

        if (!in_array($reportType, $allowedReportTypes, true)) {
            throw new Exception("Please select a valid report type.");
        }

        /* VALIDATE DATE */
        $dateObject = DateTime::createFromFormat('Y-m-d', $reportDate);

        if (!$dateObject || $dateObject->format('Y-m-d') !== $reportDate) {
            throw new Exception("Please select a valid report date.");
        }

        if ($reportDate > date('Y-m-d')) {
            throw new Exception("Report date cannot be in the future.");
        }

        /* GET PATIENT DETAILS */
        $patientCheck = $conn->prepare(
            "SELECT user_id, cancer_type, stage
             FROM patient
             WHERE user_id = ?"
        );

        if (!$patientCheck) {
            throw new Exception("Database error: " . $conn->error);
        }

        $patientCheck->bind_param("i", $patientId);
        $patientCheck->execute();

        $patientResult = $patientCheck->get_result();
        $patient = $patientResult->fetch_assoc();

        $patientCheck->close();

        if (!$patient) {
            throw new Exception("Selected patient was not found.");
        }

        /* GET CANCER DETAILS FROM PATIENT IF EMPTY */
        if ($cancerType === '') {
            $cancerType = !empty($patient['cancer_type'])
                ? $patient['cancer_type']
                : 'Unknown';
        }

        if ($cancerStage === '') {
            $cancerStage = !empty($patient['stage'])
                ? $patient['stage']
                : 'Unknown';
        }

        /* VERIFY DOCTOR */
        if ($doctorId !== null) {

            $doctorCheck = $conn->prepare(
                "SELECT user_id, first_name, last_name
                 FROM doctor
                 WHERE user_id = ?"
            );

            if (!$doctorCheck) {
                throw new Exception("Database error: " . $conn->error);
            }

            $doctorCheck->bind_param("i", $doctorId);
            $doctorCheck->execute();

            $doctorResult = $doctorCheck->get_result();
            $doctor = $doctorResult->fetch_assoc();

            $doctorCheck->close();

            if (!$doctor) {
                throw new Exception("Selected doctor was not found.");
            }

            $doctorName = "Dr. " .
                $doctor['first_name'] . " " .
                $doctor['last_name'];
        }

        /* DATABASE FIELD IS NOT NULL */
        if ($doctorName === '') {
            $doctorName = 'Not specified';
        }

        /* CHECK FILE */
        if (
            !isset($_FILES['report_file']) ||
            $_FILES['report_file']['error'] !== UPLOAD_ERR_OK
        ) {
            throw new Exception("Please select a valid medical report file.");
        }

        $file = $_FILES['report_file'];

        /* FILE SIZE: MAXIMUM 10MB */
        if ($file['size'] <= 0 || $file['size'] > 10 * 1024 * 1024) {
            throw new Exception("File size must be less than 10 MB.");
        }

        /* FILE EXTENSION */
        $originalName = basename($file['name']);
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        $allowedExtensions = ['pdf', 'jpg', 'jpeg', 'png'];

        if (!in_array($extension, $allowedExtensions, true)) {
            throw new Exception("Only PDF, JPG, JPEG and PNG files are allowed.");
        }

        /* CHECK MIME TYPE */
        if (!class_exists('finfo')) {
            throw new Exception("PHP fileinfo extension is not enabled.");
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($file['tmp_name']);

        $allowedMimeTypes = [
            'pdf'  => ['application/pdf'],
            'jpg'  => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'png'  => ['image/png']
        ];

        if (!in_array($mimeType, $allowedMimeTypes[$extension], true)) {
            throw new Exception("Invalid file type. Please upload a valid PDF or image.");
        }

        /* CHECK UPLOAD DIRECTORY */
        if (!is_dir($uploadDir)) {
            if (!mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
                throw new Exception("Unable to create the report upload folder.");
            }
        }

        if (!is_writable($uploadDir)) {
            throw new Exception("Upload folder does not have write permission.");
        }

        /* CREATE UNIQUE FILE NAME */
        $newFileName = bin2hex(random_bytes(16)) . '.' . $extension;

        $destination = $uploadDir . $newFileName;
        $relativePath = $uploadUrl . $newFileName;

        /* MOVE UPLOADED FILE */
        if (!move_uploaded_file($file['tmp_name'], $destination)) {
            throw new Exception("Could not upload the selected file.");
        }

        /* INSERT INTO MEDICALREPORT TABLE */
        $sql = "INSERT INTO medicalreport (
                    patient_user_id,
                    uploaded_by_user_id,
                    reporting_doctor_user_id,
                    reporting_doctor_name,
                    report_title,
                    cancer_type,
                    cancer_stage,
                    stage_details,
                    report_type,
                    report_date,
                    report_details,
                    file_path,
                    file_name,
                    file_type,
                    file_size_bytes
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

        $stmt = $conn->prepare($sql);

        if (!$stmt) {
            throw new Exception("Database error: " . $conn->error);
        }

        $fileSize = (int)$file['size'];

        $stmt->bind_param(
            "iiisssssssssssi",
            $patientId,
            $uploadedBy,
            $doctorId,
            $doctorName,
            $reportTitle,
            $cancerType,
            $cancerStage,
            $stageDetails,
            $reportType,
            $reportDate,
            $reportDetails,
            $relativePath,
            $originalName,
            $mimeType,
            $fileSize
        );

        if (!$stmt->execute()) {
            throw new Exception("Could not save report: " . $stmt->error);
        }

        $stmt->close();

        /* SUCCESS REDIRECT - UNDERSCORE FILE NAME */
        header("Location: medical_reports.php?success=1");
        exit();

    } catch (Exception $e) {

        /* REMOVE FILE IF DATABASE INSERT FAILED */
        if ($destination !== null && file_exists($destination)) {
            unlink($destination);
        }

        $error = $e->getMessage();
    }
}

/* SUCCESS MESSAGE */
if (isset($_GET['success'])) {
    $success = "Medical report uploaded successfully!";
}

/* LOAD PATIENTS */
$patients = [];

$patientSql = "
    SELECT user_id, first_name, last_name, cancer_type, stage
    FROM patient
    ORDER BY first_name ASC
";

$patientResult = $conn->query($patientSql);

if ($patientResult) {
    while ($row = $patientResult->fetch_assoc()) {
        $patients[] = $row;
    }
}

/* LOAD DOCTORS */
$doctors = [];

$doctorSql = "
    SELECT user_id, first_name, last_name, specialization
    FROM doctor
    ORDER BY first_name ASC
";

$doctorResult = $conn->query($doctorSql);

if ($doctorResult) {
    while ($row = $doctorResult->fetch_assoc()) {
        $doctors[] = $row;
    }
}

/* LOAD REPORTS */
$reports = [];

$reportSql = "
    SELECT
        mr.*,
        p.first_name AS patient_first_name,
        p.last_name AS patient_last_name
    FROM medicalreport mr
    LEFT JOIN patient p
        ON mr.patient_user_id = p.user_id
    ORDER BY mr.uploaded_at DESC
";

$reportResult = $conn->query($reportSql);

if ($reportResult) {
    while ($row = $reportResult->fetch_assoc()) {
        $reports[] = $row;
    }
}

/* ESCAPE OUTPUT */
function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Medical Reports — Cancer Care</title>

    <link rel="stylesheet" href="../../../public/css/styles.css">
    <link rel="stylesheet" href="../../../public/css/modules.css">

    <style>
        .report-alert {
            padding: 13px 16px;
            border-radius: 8px;
            margin-bottom: 18px;
        }

        .report-success {
            background: #e8f7ee;
            color: #176b37;
            border: 1px solid #b9e5c8;
        }

        .report-error {
            background: #fff0f0;
            color: #a12626;
            border: 1px solid #f1c1c1;
            overflow-wrap: anywhere;
        }

        .report-file-link {
            display: inline-block;
            margin-top: 8px;
            color: #2563eb;
            font-weight: 600;
            text-decoration: none;
        }

        .report-file-link:hover {
            text-decoration: underline;
        }

        .report-empty {
            padding: 20px;
            text-align: center;
            color: #777;
        }

        .report-item {
            padding: 18px;
            border-bottom: 1px solid #e5e7eb;
        }

        .report-item:last-child {
            border-bottom: none;
        }

        .report-item p {
            margin: 7px 0;
        }

        .form-input {
            width: 100%;
        }

        .required-star {
            color: #dc2626;
        }

        .file-help {
            display: block;
            margin-top: 6px;
            color: #777;
        }

        .report-preview {
            max-width: 100%;
            max-height: 300px;
            margin-top: 12px;
            border: 1px solid #ddd;
            border-radius: 8px;
        }
    </style>
</head>

<body>

<div class="app">

    <?php
    $activePage = 'reports';
    require __DIR__ . '/sidebar.php';
    ?>

    <main class="main">

        <header class="topbar">

            <div class="topbar-left">
                <h1>Medical Reports</h1>
            </div>

            <div class="topbar-right">

                <a href="../../../logout.php" class="btn btn-outline">
                    Sign Out
                </a>

                <button class="sidebar-toggle" id="sidebarToggle" type="button">
                    ☰
                </button>

            </div>

        </header>

        <div class="content">

            <?php if ($success): ?>
                <div class="report-alert report-success">
                    <?= e($success) ?>
                </div>
            <?php endif; ?>

            <?php if ($error): ?>
                <div class="report-alert report-error">
                    <?= e($error) ?>
                </div>
            <?php endif; ?>

            <!-- UPLOAD MEDICAL REPORT -->
            <div class="form-card">

                <div class="form-card-header">
                    <div>
                        <h2>Upload Medical Report</h2>
                        <p>Upload cancer-related test reports and medical documents.</p>
                    </div>
                </div>

                <form
                    method="POST"
                    action="medical_reports.php"
                    enctype="multipart/form-data"
                    id="medicalReportForm"
                >

                    <div class="form-section">

                        <!-- PATIENT -->
                        <div class="form-group">

                            <label for="patient_id">
                                Patient <span class="required-star">*</span>
                            </label>

                            <select
                                name="patient_id"
                                id="patient_id"
                                class="form-input"
                                required
                            >
                                <option value="">Select Patient</option>

                                <?php foreach ($patients as $patient): ?>
                                    <option
                                        value="<?= (int)$patient['user_id'] ?>"
                                        data-cancer="<?= e($patient['cancer_type']) ?>"
                                        data-stage="<?= e($patient['stage']) ?>"
                                    >
                                        <?= e($patient['first_name'] . ' ' . $patient['last_name']) ?>
                                        (ID: <?= (int)$patient['user_id'] ?>)
                                    </option>
                                <?php endforeach; ?>

                            </select>
                        </div>

                        <!-- REPORT TITLE -->
                        <div class="form-group">

                            <label for="report_title">
                                Report Title <span class="required-star">*</span>
                            </label>

                            <input
                                type="text"
                                name="report_title"
                                id="report_title"
                                class="form-input"
                                placeholder="Example: PET Scan Report"
                                maxlength="255"
                                required
                            >
                        </div>

                        <!-- CANCER TYPE -->
                        <div class="form-group">

                            <label for="cancer_type">
                                Cancer Type <span class="required-star">*</span>
                            </label>

                            <input
                                type="text"
                                name="cancer_type"
                                id="cancer_type"
                                class="form-input"
                                placeholder="Enter cancer type"
                                maxlength="100"
                                required
                            >
                        </div>

                        <!-- CANCER STAGE -->
                        <div class="form-group">

                            <label for="cancer_stage">
                                Cancer Stage <span class="required-star">*</span>
                            </label>

                            <select
                                name="cancer_stage"
                                id="cancer_stage"
                                class="form-input"
                                required
                            >
                                <option value="">Select Cancer Stage</option>
                                <option value="Stage 0">Stage 0</option>
                                <option value="Stage I">Stage I</option>
                                <option value="Stage II">Stage II</option>
                                <option value="Stage III">Stage III</option>
                                <option value="Stage IV">Stage IV</option>
                                <option value="Unknown">Unknown</option>
                            </select>
                        </div>

                        <!-- STAGE DETAILS -->
                        <div class="form-group">

                            <label for="stage_details">Cancer Stage Details</label>

                            <textarea
                                name="stage_details"
                                id="stage_details"
                                class="form-input"
                                rows="4"
                                placeholder="Enter stage-related clinical details..."
                            ></textarea>
                        </div>

                        <!-- REPORT TYPE -->
                        <div class="form-group">

                            <label for="report_type">
                                Test / Report Type <span class="required-star">*</span>
                            </label>

                            <select
                                name="report_type"
                                id="report_type"
                                class="form-input"
                                required
                            >
                                <option value="">Select Report Type</option>
                                <option value="lab_result">Blood Test / Lab Result</option>
                                <option value="biopsy">Biopsy / Histopathology</option>
                                <option value="scan">PET / CT / MRI / X-Ray / Other Scan</option>
                                <option value="discharge_summary">Discharge Summary</option>
                                <option value="other">Other</option>
                            </select>
                        </div>

                        <!-- REPORT DATE -->
                        <div class="form-group">

                            <label for="report_date">
                                Test / Report Date <span class="required-star">*</span>
                            </label>

                            <input
                                type="date"
                                name="report_date"
                                id="report_date"
                                class="form-input"
                                max="<?= date('Y-m-d') ?>"
                                required
                            >
                        </div>

                        <!-- DOCTOR -->
                        <div class="form-group">

                            <label for="doctor_id">Reporting Doctor</label>

                            <select
                                name="doctor_id"
                                id="doctor_id"
                                class="form-input"
                            >
                                <option value="">Select Doctor (Optional)</option>

                                <?php foreach ($doctors as $doctor): ?>
                                    <option value="<?= (int)$doctor['user_id'] ?>">
                                        Dr. <?= e($doctor['first_name'] . ' ' . $doctor['last_name']) ?>
                                        <?php if (!empty($doctor['specialization'])): ?>
                                            - <?= e($doctor['specialization']) ?>
                                        <?php endif; ?>
                                    </option>
                                <?php endforeach; ?>

                            </select>

                            <small class="file-help">
                                If the doctor is not listed, enter the name below.
                            </small>

                            <input
                                type="text"
                                name="doctor_name"
                                id="doctor_name"
                                class="form-input"
                                placeholder="Enter reporting doctor's name if not listed"
                                maxlength="150"
                                style="margin-top:10px;"
                            >
                        </div>

                        <!-- REPORT DETAILS -->
                        <div class="form-group">

                            <label for="report_details">Report Details / Findings</label>

                            <textarea
                                name="report_details"
                                id="report_details"
                                class="form-input"
                                rows="6"
                                placeholder="Enter important findings, observations and recommendations..."
                            ></textarea>
                        </div>

                        <!-- FILE UPLOAD -->
                        <div class="form-group">

                            <label for="report_file">
                                Medical Report File <span class="required-star">*</span>
                            </label>

                            <input
                                type="file"
                                name="report_file"
                                id="report_file"
                                class="form-input"
                                accept=".pdf,.jpg,.jpeg,.png"
                                required
                            >

                            <small class="file-help">
                                Accepted files: PDF, JPG, JPEG and PNG. Maximum size: 10 MB.
                            </small>

                            <div id="fileInformation" style="display:none; margin-top:12px;">

                                <p id="fileName"></p>
                                <p id="fileSize"></p>

                                <img
                                    id="imagePreview"
                                    class="report-preview"
                                    style="display:none;"
                                    alt="Report preview"
                                >
                            </div>
                        </div>

                    </div>

                    <!-- BUTTONS -->
                    <div
                        class="form-actions"
                        style="background:transparent; border:none; justify-content:flex-end;"
                    >

                        <button type="reset" class="btn btn-outline">
                            Clear
                        </button>

                        <button
                            type="submit"
                            name="upload_report"
                            value="1"
                            class="btn btn-primary"
                        >
                            Upload Report
                        </button>

                    </div>

                </form>
            </div>

            <!-- UPLOADED REPORTS -->
            <div class="form-card" style="margin-top:20px;">

                <div class="form-card-header">
                    <div>
                        <h2>Uploaded Reports</h2>
                        <p>Recently uploaded patient medical reports.</p>
                    </div>
                </div>

                <?php if (count($reports) > 0): ?>

                    <?php foreach ($reports as $report): ?>

                        <div class="report-item">

                            <h3><?= e($report['report_title']) ?></h3>

                            <p>
                                <strong>Patient:</strong>
                                <?= e(($report['patient_first_name'] ?? '') . ' ' . ($report['patient_last_name'] ?? '')) ?>
                            </p>

                            <p>
                                <strong>Patient ID:</strong>
                                <?= (int)$report['patient_user_id'] ?>
                            </p>

                            <p>
                                <strong>Cancer Type:</strong>
                                <?= e($report['cancer_type']) ?>
                            </p>

                            <p>
                                <strong>Cancer Stage:</strong>
                                <?= e($report['cancer_stage']) ?>
                            </p>

                            <?php if (!empty($report['stage_details'])): ?>
                                <p>
                                    <strong>Stage Details:</strong>
                                    <?= nl2br(e($report['stage_details'])) ?>
                                </p>
                            <?php endif; ?>

                            <p>
                                <strong>Report Type:</strong>
                                <?= e(ucwords(str_replace('_', ' ', $report['report_type']))) ?>
                            </p>

                            <p>
                                <strong>Report Date:</strong>
                                <?= e($report['report_date']) ?>
                            </p>

                            <p>
                                <strong>Reporting Doctor:</strong>
                                <?= e($report['reporting_doctor_name']) ?>
                            </p>

                            <?php if (!empty($report['report_details'])): ?>
                                <p>
                                    <strong>Report Details:</strong><br>
                                    <?= nl2br(e($report['report_details'])) ?>
                                </p>
                            <?php endif; ?>

                            <p>
                                <strong>Uploaded:</strong>
                                <?= e($report['uploaded_at']) ?>
                            </p>

                            <a
                                href="<?= e($report['file_path']) ?>"
                                target="_blank"
                                rel="noopener"
                                class="report-file-link"
                            >
                                View / Download Report
                            </a>

                        </div>

                    <?php endforeach; ?>

                <?php else: ?>

                    <div class="report-empty">
                        No medical reports have been uploaded yet.
                    </div>

                <?php endif; ?>

            </div>

        </div>

    </main>

</div>

<script>

/* SIDEBAR */
const toggleBtn = document.getElementById("sidebarToggle");
const sidebar = document.getElementById("sidebar");

if (toggleBtn && sidebar) {
    toggleBtn.addEventListener("click", function () {
        sidebar.classList.toggle("open");
    });
}

/* PATIENT CANCER DETAILS AUTO FILL */
const patientSelect = document.getElementById("patient_id");
const cancerTypeInput = document.getElementById("cancer_type");
const cancerStageSelect = document.getElementById("cancer_stage");

function normalizeStage(stage) {

    const value = String(stage).trim().toLowerCase();

    const stages = {
        "0": "Stage 0",
        "stage 0": "Stage 0",
        "i": "Stage I",
        "1": "Stage I",
        "stage i": "Stage I",
        "stage 1": "Stage I",
        "ii": "Stage II",
        "2": "Stage II",
        "stage ii": "Stage II",
        "stage 2": "Stage II",
        "iii": "Stage III",
        "3": "Stage III",
        "stage iii": "Stage III",
        "stage 3": "Stage III",
        "iv": "Stage IV",
        "4": "Stage IV",
        "stage iv": "Stage IV",
        "stage 4": "Stage IV"
    };

    return stages[value] || "Unknown";
}

patientSelect.addEventListener("change", function () {

    const selectedOption = this.options[this.selectedIndex];

    if (!selectedOption.value) {
        cancerTypeInput.value = "";
        cancerStageSelect.value = "";
        return;
    }

    const cancer = selectedOption.dataset.cancer || "";
    const stage = selectedOption.dataset.stage || "";

    cancerTypeInput.value = cancer;

    cancerStageSelect.value = stage
        ? normalizeStage(stage)
        : "Unknown";
});

/* DOCTOR SELECTION */
const doctorSelect = document.getElementById("doctor_id");
const doctorNameInput = document.getElementById("doctor_name");

doctorSelect.addEventListener("change", function () {

    if (this.value !== "") {
        doctorNameInput.value = "";
        doctorNameInput.disabled = true;
    } else {
        doctorNameInput.disabled = false;
    }
});

/* FILE PREVIEW */
const reportFile = document.getElementById("report_file");
const fileInformation = document.getElementById("fileInformation");
const fileName = document.getElementById("fileName");
const fileSize = document.getElementById("fileSize");
const imagePreview = document.getElementById("imagePreview");

reportFile.addEventListener("change", function () {

    const file = this.files[0];

    if (!file) {
        fileInformation.style.display = "none";
        imagePreview.style.display = "none";
        imagePreview.src = "";
        return;
    }

    fileInformation.style.display = "block";

    fileName.textContent = "File Name: " + file.name;
    fileSize.textContent = "File Size: " + formatFileSize(file.size);

    if (file.type.startsWith("image/")) {

        const reader = new FileReader();

        reader.onload = function (event) {
            imagePreview.src = event.target.result;
            imagePreview.style.display = "block";
        };

        reader.readAsDataURL(file);

    } else {
        imagePreview.src = "";
        imagePreview.style.display = "none";
    }
});

/* FILE SIZE FORMAT */
function formatFileSize(bytes) {

    if (bytes === 0) {
        return "0 Bytes";
    }

    const units = ["Bytes", "KB", "MB", "GB"];
    const i = Math.floor(Math.log(bytes) / Math.log(1024));

    return (
        parseFloat((bytes / Math.pow(1024, i)).toFixed(2)) +
        " " +
        units[i]
    );
}

/* CLEAR FILE PREVIEW */
document.getElementById("medicalReportForm").addEventListener("reset", function () {

    fileInformation.style.display = "none";
    imagePreview.style.display = "none";
    imagePreview.src = "";

    doctorNameInput.disabled = false;
});

</script>

</body>
</html>
