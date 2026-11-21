
<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

session_start();

/* STAFF LOGIN CHECK */
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'staff') {
    header("Location: ../../../login.php");
    exit();
}

/* DATABASE CONNECTION */
require_once __DIR__ . '/../../../config/database.php';

if (!$conn) {
    die("Database connection failed.");
}

/* CREATE TABLE IF NOT EXISTS */
$conn->query("
    CREATE TABLE IF NOT EXISTS DoctorAvailability (
        availability_id INT NOT NULL AUTO_INCREMENT,
        doctor_id INT NOT NULL,
        available_days VARCHAR(255) NOT NULL,
        start_time TIME NOT NULL,
        end_time TIME NOT NULL,
        status VARCHAR(50) NOT NULL DEFAULT 'Available',
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (availability_id),
        UNIQUE KEY unique_doctor (doctor_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

/* HANDLE POST REQUESTS */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = $_POST['action'] ?? '';

    /* DELETE AVAILABILITY */
    if ($action === 'delete_availability') {

        $doctorId = filter_var(
            $_POST['doctor_id'] ?? '',
            FILTER_VALIDATE_INT
        );

        if (!$doctorId || $doctorId <= 0) {
            $_SESSION['availability_error'] = "Please select a valid doctor.";
        } else {
            try {
                $stmt = $conn->prepare("
                    DELETE FROM DoctorAvailability
                    WHERE doctor_id = ?
                ");

                $stmt->bind_param("i", $doctorId);
                $stmt->execute();

                if ($stmt->affected_rows > 0) {
                    $_SESSION['availability_success'] =
                        "Doctor availability deleted successfully.";
                } else {
                    $_SESSION['availability_error'] =
                        "No availability record found.";
                }

                $stmt->close();

            } catch (mysqli_sql_exception $e) {
                $_SESSION['availability_error'] =
                    "Delete failed: " . $e->getMessage();
            }
        }

        header("Location: " . $_SERVER['PHP_SELF']);
        exit();
    }

    /* ADD / UPDATE AVAILABILITY */
    if ($action === 'update_availability') {

        $errorMessage = '';

        $doctorId = filter_var(
            $_POST['doctor_id'] ?? '',
            FILTER_VALIDATE_INT
        );

        $availableDate = trim($_POST['available_date'] ?? '');
        $startTime = trim($_POST['start_time'] ?? '');
        $endTime = trim($_POST['end_time'] ?? '');
        $status = trim($_POST['status'] ?? '');

        /* Validate doctor */
        if (!$doctorId || $doctorId <= 0) {
            $errorMessage = "Please select a valid doctor.";
        }

        /* Validate date */
        if ($errorMessage === '') {
            $dateObject = DateTime::createFromFormat('!Y-m-d', $availableDate);

            if (
                !$dateObject ||
                $dateObject->format('Y-m-d') !== $availableDate
            ) {
                $errorMessage = "Please select a valid date.";
            }
        }

        /* Validate times */
        if ($errorMessage === '') {

            $timePattern = '/^(?:[01]\d|2[0-3]):[0-5]\d$/';

            if (
                !preg_match($timePattern, $startTime) ||
                !preg_match($timePattern, $endTime)
            ) {
                $errorMessage = "Please enter valid times.";
            }
        }

        if ($errorMessage === '' && $startTime >= $endTime) {
            $errorMessage = "End time must be later than start time.";
        }

        /* Validate status */
        $allowedStatuses = ['Available', 'Limited', 'Not Today'];

        if (
            $errorMessage === '' &&
            !in_array($status, $allowedStatuses, true)
        ) {
            $errorMessage = "Invalid status.";
        }

        /* Check doctor exists */
        if ($errorMessage === '') {

            $checkDoctor = $conn->prepare("
                SELECT user_id
                FROM Doctor
                WHERE user_id = ?
                LIMIT 1
            ");

            $checkDoctor->bind_param("i", $doctorId);
            $checkDoctor->execute();
            $checkDoctor->store_result();

            if ($checkDoctor->num_rows === 0) {
                $errorMessage = "Selected doctor does not exist.";
            }

            $checkDoctor->close();
        }

        if ($errorMessage === '') {

            try {

                /* Find existing record */
                $existingStmt = $conn->prepare("
                    SELECT availability_id
                    FROM DoctorAvailability
                    WHERE doctor_id = ?
                    ORDER BY availability_id DESC
                    LIMIT 1
                ");

                $existingStmt->bind_param("i", $doctorId);
                $existingStmt->execute();

                $existingResult = $existingStmt->get_result();
                $existingRecord = $existingResult->fetch_assoc();

                $existingStmt->close();

                $existingId = $existingRecord
                    ? (int)$existingRecord['availability_id']
                    : 0;

                /* Check overlapping schedule */
                $conflictStmt = $conn->prepare("
                    SELECT availability_id
                    FROM DoctorAvailability
                    WHERE doctor_id = ?
                    AND available_days = ?
                    AND start_time < ?
                    AND end_time > ?
                    AND availability_id <> ?
                    LIMIT 1
                ");

                $conflictStmt->bind_param(
                    "isssi",
                    $doctorId,
                    $availableDate,
                    $endTime,
                    $startTime,
                    $existingId
                );

                $conflictStmt->execute();
                $conflictResult = $conflictStmt->get_result();

                if ($conflictResult->num_rows > 0) {
                    $errorMessage =
                        "This doctor already has an overlapping schedule on this date.";
                }

                $conflictStmt->close();

                if ($errorMessage === '') {

                    if ($existingId > 0) {

                        /* UPDATE EXISTING RECORD */
                        $updateStmt = $conn->prepare("
                            UPDATE DoctorAvailability
                            SET
                                available_days = ?,
                                start_time = ?,
                                end_time = ?,
                                status = ?
                            WHERE availability_id = ?
                        ");

                        $updateStmt->bind_param(
                            "ssssi",
                            $availableDate,
                            $startTime,
                            $endTime,
                            $status,
                            $existingId
                        );

                        $updateStmt->execute();
                        $updateStmt->close();

                        $_SESSION['availability_success'] =
                            "Doctor availability updated successfully.";

                    } else {

                        /* INSERT NEW RECORD */
                        $insertStmt = $conn->prepare("
                            INSERT INTO DoctorAvailability
                            (
                                doctor_id,
                                available_days,
                                start_time,
                                end_time,
                                status
                            )
                            VALUES (?, ?, ?, ?, ?)
                        ");

                        $insertStmt->bind_param(
                            "issss",
                            $doctorId,
                            $availableDate,
                            $startTime,
                            $endTime,
                            $status
                        );

                        $insertStmt->execute();
                        $insertStmt->close();

                        $_SESSION['availability_success'] =
                            "Doctor availability added successfully.";
                    }
                }

            } catch (mysqli_sql_exception $e) {
                $errorMessage = "Failed to save availability: " . $e->getMessage();
            }
        }

        if ($errorMessage !== '') {
            $_SESSION['availability_error'] = $errorMessage;
        }

        header("Location: " . $_SERVER['PHP_SELF']);
        exit();
    }
}

/* SUCCESS / ERROR MESSAGES */
$success = $_SESSION['availability_success'] ?? '';
$error = $_SESSION['availability_error'] ?? '';

unset(
    $_SESSION['availability_success'],
    $_SESSION['availability_error']
);

/* LOAD DOCTORS */
$doctors = [];

$sql = "
    SELECT
        d.user_id,
        d.first_name,
        d.last_name,
        d.specialization,
        da.availability_id,
        da.available_days,
        da.start_time,
        da.end_time,
        da.status
    FROM Doctor d
    LEFT JOIN DoctorAvailability da
        ON da.doctor_id = d.user_id
    ORDER BY d.first_name ASC, d.last_name ASC
";

$result = $conn->query($sql);

while ($row = $result->fetch_assoc()) {
    $doctors[] = $row;
}

/* ONLY DOCTORS WITH SAVED AVAILABILITY */
$availableDoctors = [];

foreach ($doctors as $doctor) {
    if (!empty($doctor['availability_id'])) {
        $availableDoctors[] = $doctor;
    }
}

/* TODAY */
$todayDate = date('Y-m-d');
$todayFormatted = date('l, F d, Y');

/* HELPER FUNCTIONS */
function formatDoctorTime($time)
{
    if (!$time) {
        return 'Not Set';
    }

    return date('h:i A', strtotime($time));
}

function formatDoctorDate($date)
{
    if (!$date) {
        return 'Not Set';
    }

    $timestamp = strtotime($date);

    if (!$timestamp) {
        return htmlspecialchars($date);
    }

    return date('M d, Y', $timestamp);
}

function getDoctorInitials($firstName, $lastName)
{
    return strtoupper(substr($firstName, 0, 1)) .
           strtoupper(substr($lastName, 0, 1));
}

function statusClass($status)
{
    if ($status === 'Available') {
        return 'active';
    }

    if ($status === 'Limited') {
        return 'scheduled';
    }

    return 'stable';
}
?>

<!DOCTYPE html>
<html lang="en">
<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Doctor Availability — Cancer Care</title>

<link rel="stylesheet" href="../../../public/css/styles.css">
<link rel="stylesheet" href="../../../public/css/modules.css">

<style>
.db-message {
    margin-bottom: 20px;
    padding: 12px 16px;
    border-radius: 8px;
    font-size: 14px;
}

.db-success {
    background: #ecfdf5;
    color: #047857;
    border: 1px solid #a7f3d0;
}

.db-error {
    background: #fef2f2;
    color: #b91c1c;
    border: 1px solid #fecaca;
}

/* REDUCE EXTRA SPACE BETWEEN FILTERS AND CONTENT */
.page-toolbar {
    margin-bottom: 12px !important;
}

/* REDUCE SPACE BEFORE AVAILABLE DOCTORS */
.available-doctors-widget {
    margin-top: 12px !important;
}

/* NOTIFICATION BELL ICON */
.notification-button {
    position: relative;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 42px;
    height: 42px;
    padding: 0;
    border: 1px solid var(--gray-200, #e5e7eb);
    border-radius: 10px;
    background: #ffffff;
    color: var(--gray-700, #374151);
    cursor: pointer;
    flex-shrink: 0;
}

.notification-button:hover {
    background: var(--gray-50, #f9fafb);
}

.notification-button svg {
    display: block;
    width: 21px;
    height: 21px;
    stroke: currentColor;
}

.notification-button .dot {
    position: absolute;
    top: 8px;
    right: 8px;
    width: 8px;
    height: 8px;
    background: #ef4444;
    border: 2px solid #ffffff;
    border-radius: 50%;
}

/* KEEP TOPBAR ITEMS ALIGNED */
.topbar-right {
    display: flex;
    align-items: center;
    gap: 12px;
}
</style>

</head>

<body>

<div class="app">

<?php
$activePage = 'doctors';
require __DIR__ . '/sidebar.php';
?>

<main class="main">

<header class="topbar">

    <div class="topbar-left">
        <h1>Doctor Availability</h1>
        <p>Check and update doctor consultation times</p>
    </div>

    <div class="topbar-right">

        <div class="search-box">
            <span class="search-icon"></span>
            <input type="text" placeholder="Search doctors..." id="topSearch">
        </div>

        <!-- NOTIFICATION BELL -->
        <button
            class="notification-button"
            type="button"
            title="Notifications"
            aria-label="Notifications"
        >
            <svg
                viewBox="0 0 24 24"
                fill="none"
                stroke-width="1.8"
                stroke-linecap="round"
                stroke-linejoin="round"
                aria-hidden="true"
            >
                <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"></path>
                <path d="M10 21h4"></path>
            </svg>
            <span class="dot"></span>
        </button>

        <a href="../../../logout.php" class="btn btn-outline">
            Sign Out
        </a>

        <button class="sidebar-toggle" id="sidebarToggle" type="button">
            <span class="menu-icon"></span>
        </button>

    </div>

</header>

<div class="content">

<?php if ($success): ?>
    <div class="db-message db-success">
        <?= htmlspecialchars($success) ?>
    </div>
<?php endif; ?>

<?php if ($error): ?>
    <div class="db-message db-error">
        <?= htmlspecialchars($error) ?>
    </div>
<?php endif; ?>

<!-- FILTERS -->
<div class="page-toolbar">

    <div class="search-box search-inline">
        <span class="search-icon"></span>
        <input
            type="text"
            id="doctorSearch"
            placeholder="Search doctor by name or specialty..."
        >
    </div>

    <select class="form-input filter-select" id="departmentFilter">
        <option value="">All Departments</option>
        <option value="Medical Oncology">Medical Oncology</option>
        <option value="Radiation Oncology">Radiation Oncology</option>
        <option value="Surgical Oncology">Surgical Oncology</option>
        <option value="Hematology">Hematology</option>
    </select>

    <select class="form-input filter-select" id="availabilityFilter">
        <option value="">All Availability</option>
        <option value="Available">Available</option>
        <option value="Limited">Limited</option>
        <option value="Not Today">Not Today</option>
    </select>

</div>

<!-- UPDATE DOCTOR AVAILABILITY -->
<div class="widget">

    <div class="widget-header">
        <div>
            <h3>Update Doctor Availability</h3>
            <p style="color:var(--gray-500);font-size:0.82rem;">
                Update available date and consultation time
            </p>
        </div>
    </div>

    <form id="availabilityForm" method="POST" action="doctor_availability.php">

        <input type="hidden" name="action" value="update_availability">

        <div style="
            display:grid;
            grid-template-columns:repeat(auto-fit,minmax(180px,1fr));
            gap:16px;
        ">

            <div>
                <label for="doctorSelect"
                    style="display:block;margin-bottom:6px;font-weight:600;">
                    Doctor
                </label>

                <select id="doctorSelect" name="doctor_id" class="form-input" required>
                    <option value="">Select Doctor</option>

                    <?php foreach ($doctors as $doctor): ?>
                        <option value="<?= htmlspecialchars($doctor['user_id']) ?>">
                            Dr. <?= htmlspecialchars(
                                $doctor['first_name'] . ' ' . $doctor['last_name']
                            ) ?>
                        </option>
                    <?php endforeach; ?>

                </select>
            </div>

            <div>
                <label for="availableDate"
                    style="display:block;margin-bottom:6px;font-weight:600;">
                    Available Date
                </label>

                <input
                    type="date"
                    id="availableDate"
                    name="available_date"
                    class="form-input"
                    required
                >
            </div>

            <div>
                <label for="startTime"
                    style="display:block;margin-bottom:6px;font-weight:600;">
                    Start Time
                </label>

                <input
                    type="time"
                    id="startTime"
                    name="start_time"
                    class="form-input"
                    required
                >
            </div>

            <div>
                <label for="endTime"
                    style="display:block;margin-bottom:6px;font-weight:600;">
                    End Time
                </label>

                <input
                    type="time"
                    id="endTime"
                    name="end_time"
                    class="form-input"
                    required
                >
            </div>

            <div>
                <label for="statusInput"
                    style="display:block;margin-bottom:6px;font-weight:600;">
                    Status
                </label>

                <select id="statusInput" name="status" class="form-input" required>
                    <option value="Available">Available</option>
                    <option value="Limited">Limited</option>
                    <option value="Not Today">Not Today</option>
                </select>
            </div>

        </div>

        <div style="
            margin-top:18px;
            display:flex;
            gap:10px;
            flex-wrap:wrap;
        ">

            <button type="submit" class="btn btn-primary">
                Update Schedule
            </button>

            <button type="button" class="btn btn-outline" id="clearForm">
                Clear
            </button>

        </div>

    </form>

    <!-- DELETE FORM -->
    <form
        id="deleteAvailabilityForm"
        method="POST"
        action="doctor_availability.php"
        style="display:none;"
    >
        <input type="hidden" name="action" value="delete_availability">

        <input
            type="hidden"
            name="doctor_id"
            id="deleteDoctorId"
        >
    </form>

</div>

<!-- AVAILABLE DOCTORS -->
<div class="widget available-doctors-widget">

    <div class="widget-header">
        <div>
            <h3>Available Doctors</h3>
            <p style="color:var(--gray-500);font-size:0.82rem;">
                Doctors currently available for patient appointments
            </p>
        </div>

        <span class="form-badge" id="doctorCount">
            <?= count($availableDoctors) ?> Doctors
        </span>
    </div>

    <div class="table-wrap">

        <table>

            <thead>
                <tr>
                    <th>Doctor</th>
                    <th>Specialty</th>
                    <th>Available Date</th>
                    <th>Time</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>

            <tbody id="doctorTableBody">

            <?php if (!empty($availableDoctors)): ?>

                <?php foreach ($availableDoctors as $doctor): ?>

                    <?php
                    $doctorId = $doctor['user_id'];

                    $doctorName = 'Dr. ' .
                        $doctor['first_name'] . ' ' .
                        $doctor['last_name'];

                    $initials = getDoctorInitials(
                        $doctor['first_name'],
                        $doctor['last_name']
                    );

                    $availableDate = $doctor['available_days'];
                    $start = $doctor['start_time'];
                    $end = $doctor['end_time'];
                    $status = $doctor['status'];
                    ?>

                    <tr
                        data-doctor-id="<?= htmlspecialchars($doctorId) ?>"
                        data-doctor="<?= htmlspecialchars($doctorName) ?>"
                        data-department="<?= htmlspecialchars($doctor['specialization'] ?? '') ?>"
                    >

                        <td>
                            <div class="patient-cell">
                                <div class="patient-avatar">
                                    <?= htmlspecialchars($initials) ?>
                                </div>

                                <div>
                                    <strong><?= htmlspecialchars($doctorName) ?></strong>
                                    <span>
                                        <?= htmlspecialchars($doctor['specialization'] ?? '') ?>
                                    </span>
                                </div>
                            </div>
                        </td>

                        <td>
                            <?= htmlspecialchars($doctor['specialization'] ?? '') ?>
                        </td>

                        <td>
                            <?= htmlspecialchars(formatDoctorDate($availableDate)) ?>
                        </td>

                        <td>
                            <?= htmlspecialchars(formatDoctorTime($start)) ?>
                            –
                            <?= htmlspecialchars(formatDoctorTime($end)) ?>
                        </td>

                        <td>
                            <span class="status-pill <?= statusClass($status) ?> doctor-status">
                                <?= htmlspecialchars($status) ?>
                            </span>
                        </td>

                        <td>
                            <button
                                class="btn btn-outline btn-sm edit-doctor"
                                type="button"
                                data-doctor-id="<?= htmlspecialchars($doctorId) ?>"
                            >
                                Edit
                            </button>
                        </td>

                    </tr>

                <?php endforeach; ?>

            <?php else: ?>

                <tr>
                    <td colspan="6" style="text-align:center;">
                        No doctors currently available.
                    </td>
                </tr>

            <?php endif; ?>

            </tbody>

        </table>

    </div>

</div>

<!-- TODAY'S SCHEDULE -->
<div class="widget" style="margin-top:24px;">

    <div class="widget-header">
        <h3>Today's Doctor Schedule</h3>

        <span class="status-pill active">
            <?= htmlspecialchars($todayFormatted) ?>
        </span>
    </div>

    <div class="appt-list" id="todaySchedule">

        <?php
        $todayDoctors = [];

        foreach ($availableDoctors as $doctor) {

            if ($doctor['status'] === 'Not Today') {
                continue;
            }

            if (trim($doctor['available_days']) === $todayDate) {
                $todayDoctors[] = $doctor;
            }
        }
        ?>

        <?php if (!empty($todayDoctors)): ?>

            <?php foreach ($todayDoctors as $doctor): ?>

                <?php
                $doctorName = 'Dr. ' .
                    $doctor['first_name'] . ' ' .
                    $doctor['last_name'];

                $doctorStatus = $doctor['status'];

                $itemClass = 'appt-item';

                if ($doctorStatus === 'Limited') {
                    $itemClass .= ' critical';
                }
                ?>

                <div class="<?= $itemClass ?>">

                    <div class="appt-time">
                        <strong>
                            <?= htmlspecialchars(
                                formatDoctorTime($doctor['start_time'])
                            ) ?>
                        </strong>
                        <span>-</span>
                    </div>

                    <div class="appt-info">
                        <h4><?= htmlspecialchars($doctorName) ?></h4>

                        <p>
                            <?= htmlspecialchars($doctor['specialization'] ?? '') ?>
                            · Consultation available
                        </p>
                    </div>

                    <span class="appt-tag">
                        <?= htmlspecialchars($doctorStatus) ?>
                    </span>

                </div>

            <?php endforeach; ?>

        <?php else: ?>

            <div class="appt-item">
                <div class="appt-info">
                    <h4>No doctors available today</h4>
                    <p>There are currently no doctors scheduled.</p>
                </div>
            </div>

        <?php endif; ?>

    </div>

</div>

</div>
</main>
</div>

<script>

/* DOCTOR DATA FROM DATABASE */
const doctors = {

<?php foreach ($doctors as $doctor): ?>

    <?= json_encode((string)$doctor['user_id']) ?>: {

        date: <?= json_encode($doctor['available_days'] ?? '') ?>,

        start: <?= json_encode(
            $doctor['start_time']
                ? substr($doctor['start_time'], 0, 5)
                : ''
        ) ?>,

        end: <?= json_encode(
            $doctor['end_time']
                ? substr($doctor['end_time'], 0, 5)
                : ''
        ) ?>,

        status: <?= json_encode($doctor['status'] ?? 'Available') ?>,

        hasAvailability: <?= !empty($doctor['availability_id']) ? 'true' : 'false' ?>

    },

<?php endforeach; ?>

};

/* FORM ELEMENTS */
const form = document.getElementById("availabilityForm");
const doctorSelect = document.getElementById("doctorSelect");
const availableDate = document.getElementById("availableDate");
const startTime = document.getElementById("startTime");
const endTime = document.getElementById("endTime");
const statusInput = document.getElementById("statusInput");

/* EDIT BUTTON - LOAD EXISTING DETAILS */
document.querySelectorAll(".edit-doctor").forEach(button => {

    button.addEventListener("click", function() {

        const id = this.dataset.doctorId;
        const doctor = doctors[id];

        if (!doctor) {
            alert("Doctor details not found.");
            return;
        }

        doctorSelect.value = id;
        availableDate.value = doctor.date || "";
        startTime.value = doctor.start || "";
        endTime.value = doctor.end || "";
        statusInput.value = doctor.status || "Available";

        form.scrollIntoView({
            behavior: "smooth",
            block: "start"
        });

    });

});

/* DOCTOR SELECT CHANGE */
doctorSelect.addEventListener("change", function() {

    const id = this.value;

    if (!id) {
        availableDate.value = "";
        startTime.value = "";
        endTime.value = "";
        statusInput.value = "Available";
        return;
    }

    const doctor = doctors[id];

    if (doctor && doctor.hasAvailability) {

        availableDate.value = doctor.date || "";
        startTime.value = doctor.start || "";
        endTime.value = doctor.end || "";
        statusInput.value = doctor.status || "Available";

    } else {

        availableDate.value = "";
        startTime.value = "";
        endTime.value = "";
        statusInput.value = "Available";

    }

});

/* CLEAR BUTTON - DELETE SELECTED DOCTOR AVAILABILITY */
document.getElementById("clearForm").addEventListener("click", function() {

    const selectedDoctor = doctorSelect.value;

    if (!selectedDoctor) {
        alert("Please select a doctor first.");
        return;
    }

    const confirmation = confirm(
        "Are you sure you want to delete this doctor's availability?"
    );

    if (!confirmation) {
        return;
    }

    document.getElementById("deleteDoctorId").value = selectedDoctor;
    document.getElementById("deleteAvailabilityForm").submit();

});

/* FORM VALIDATION */
form.addEventListener("submit", function(event) {

    if (!doctorSelect.value) {
        event.preventDefault();
        alert("Please select a doctor.");
        return;
    }

    if (!availableDate.value) {
        event.preventDefault();
        alert("Please select an available date.");
        return;
    }

    if (!startTime.value || !endTime.value) {
        event.preventDefault();
        alert("Please enter start and end times.");
        return;
    }

    if (startTime.value >= endTime.value) {
        event.preventDefault();
        alert("End time must be later than start time.");
        return;
    }

});

/* SEARCH AND FILTER */
function filterDoctors() {

    const search = document.getElementById("doctorSearch")
        .value.toLowerCase().trim();

    const department = document.getElementById("departmentFilter").value;
    const availability = document.getElementById("availabilityFilter").value;

    const rows = document.querySelectorAll("#doctorTableBody tr");

    let visibleCount = 0;

    rows.forEach(row => {

        const name = (row.dataset.doctor || "").toLowerCase();
        const rowDepartment = row.dataset.department || "";

        const statusElement = row.querySelector(".doctor-status");

        const status = statusElement
            ? statusElement.textContent.trim()
            : "";

        const matchesSearch =
            name.includes(search) ||
            rowDepartment.toLowerCase().includes(search);

        const matchesDepartment =
            !department || rowDepartment === department;

        const matchesAvailability =
            !availability || status === availability;

        const visible =
            matchesSearch &&
            matchesDepartment &&
            matchesAvailability;

        row.style.display = visible ? "" : "none";

        if (visible) {
            visibleCount++;
        }

    });

    document.getElementById("doctorCount").textContent =
        visibleCount + " Doctors";

}

document.getElementById("doctorSearch")
    .addEventListener("input", filterDoctors);

document.getElementById("departmentFilter")
    .addEventListener("change", filterDoctors);

document.getElementById("availabilityFilter")
    .addEventListener("change", filterDoctors);

/* TOPBAR SEARCH */
document.getElementById("topSearch").addEventListener("input", function() {

    document.getElementById("doctorSearch").value = this.value;
    filterDoctors();

});

/* MOBILE SIDEBAR */
const toggleBtn = document.getElementById("sidebarToggle");
const sidebar = document.getElementById("sidebar");

if (toggleBtn && sidebar) {

    toggleBtn.addEventListener("click", function() {
        sidebar.classList.toggle("open");
    });

}

/* AUTO HIDE MESSAGES */
setTimeout(function() {

    document.querySelectorAll(".db-message").forEach(message => {

        message.style.transition = "opacity 0.5s";
        message.style.opacity = "0";

    });

}, 4000);

</script>

</body>
</html>
