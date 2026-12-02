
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

$conn->set_charset("utf8mb4");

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
        INDEX idx_doctor_date (doctor_id, available_days)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

/* REDIRECT HELPER */
function redirectAvailability()
{
    header("Location: " . $_SERVER['PHP_SELF']);
    exit();
}

/* HANDLE POST REQUESTS */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = $_POST['action'] ?? '';

    /* DELETE ONE AVAILABILITY RECORD */
    if ($action === 'delete_availability') {

        $availabilityId = filter_var(
            $_POST['availability_id'] ?? '',
            FILTER_VALIDATE_INT
        );

        if (!$availabilityId || $availabilityId <= 0) {

            $_SESSION['availability_error'] =
                "Please select a valid availability record.";

        } else {

            try {

                $stmt = $conn->prepare("
                    DELETE FROM DoctorAvailability
                    WHERE availability_id = ?
                ");

                $stmt->bind_param("i", $availabilityId);
                $stmt->execute();

                if ($stmt->affected_rows > 0) {
                    $_SESSION['availability_success'] =
                        "Doctor availability deleted successfully.";
                } else {
                    $_SESSION['availability_error'] =
                        "Availability record not found.";
                }

                $stmt->close();

            } catch (Throwable $e) {

                error_log("Availability Delete Error: " . $e->getMessage());

                $_SESSION['availability_error'] =
                    "Unable to delete availability.";
            }
        }

        redirectAvailability();
    }

    /* ADD / UPDATE AVAILABILITY */
    if ($action === 'update_availability') {

        $errorMessage = '';

        $availabilityId = filter_var(
            $_POST['availability_id'] ?? '0',
            FILTER_VALIDATE_INT
        );

        $availabilityId = $availabilityId ? (int)$availabilityId : 0;

        $doctorId = filter_var(
            $_POST['doctor_id'] ?? '',
            FILTER_VALIDATE_INT
        );

        $availableDate = trim($_POST['available_date'] ?? '');
        $startTime = trim($_POST['start_time'] ?? '');
        $endTime = trim($_POST['end_time'] ?? '');
        $status = trim($_POST['status'] ?? '');

        /* VALIDATE DOCTOR */
        if (!$doctorId || $doctorId <= 0) {
            $errorMessage = "Please select a valid doctor.";
        }

        /* VALIDATE DATE */
        if ($errorMessage === '') {

            $dateObject = DateTime::createFromFormat(
                '!Y-m-d',
                $availableDate
            );

            if (
                !$dateObject ||
                $dateObject->format('Y-m-d') !== $availableDate
            ) {
                $errorMessage = "Please select a valid date.";
            }
        }

        /* VALIDATE TIME */
        if ($errorMessage === '') {

            $timePattern = '/^(?:[01]\d|2[0-3]):[0-5]\d$/';

            if (
                !preg_match($timePattern, $startTime) ||
                !preg_match($timePattern, $endTime)
            ) {
                $errorMessage = "Please enter valid times.";
            }
        }

        if (
            $errorMessage === '' &&
            $startTime >= $endTime
        ) {
            $errorMessage =
                "End time must be later than start time.";
        }

        /* VALIDATE STATUS */
        $allowedStatuses = [
            'Available',
            'Limited',
            'Not Today'
        ];

        if (
            $errorMessage === '' &&
            !in_array($status, $allowedStatuses, true)
        ) {
            $errorMessage = "Invalid status.";
        }

        /* CHECK DOCTOR EXISTS */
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

        try {

            if ($errorMessage === '') {

                /* IF EDITING, CHECK RECORD BELONGS TO SELECTED DOCTOR */
                if ($availabilityId > 0) {

                    $checkRecord = $conn->prepare("
                        SELECT availability_id
                        FROM DoctorAvailability
                        WHERE availability_id = ?
                        AND doctor_id = ?
                        LIMIT 1
                    ");

                    $checkRecord->bind_param(
                        "ii",
                        $availabilityId,
                        $doctorId
                    );

                    $checkRecord->execute();
                    $checkRecord->store_result();

                    if ($checkRecord->num_rows === 0) {
                        $errorMessage =
                            "Availability record not found.";
                    }

                    $checkRecord->close();
                }
            }

            /* CHECK OVERLAPPING TIMES ON SAME DATE */
            if ($errorMessage === '') {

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
                    $availabilityId
                );

                $conflictStmt->execute();
                $conflictStmt->store_result();

                $hasConflict = $conflictStmt->num_rows > 0;

                $conflictStmt->close();

                if ($hasConflict) {
                    $errorMessage =
                        "This doctor already has an overlapping schedule on this date.";
                }
            }

            /* SAVE AVAILABILITY */
            if ($errorMessage === '') {

                if ($availabilityId > 0) {

                    /* UPDATE SELECTED RECORD ONLY */
                    $stmt = $conn->prepare("
                        UPDATE DoctorAvailability
                        SET
                            doctor_id = ?,
                            available_days = ?,
                            start_time = ?,
                            end_time = ?,
                            status = ?
                        WHERE availability_id = ?
                    ");

                    $stmt->bind_param(
                        "issssi",
                        $doctorId,
                        $availableDate,
                        $startTime,
                        $endTime,
                        $status,
                        $availabilityId
                    );

                    $stmt->execute();
                    $stmt->close();

                    $_SESSION['availability_success'] =
                        "Doctor availability updated successfully.";

                } else {

                    /* INSERT NEW RECORD */
                    $stmt = $conn->prepare("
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

                    $stmt->bind_param(
                        "issss",
                        $doctorId,
                        $availableDate,
                        $startTime,
                        $endTime,
                        $status
                    );

                    $stmt->execute();
                    $stmt->close();

                    $_SESSION['availability_success'] =
                        "New doctor availability added successfully.";
                }
            }

        } catch (Throwable $e) {

            error_log("Availability Save Error: " . $e->getMessage());

            $errorMessage =
                "Failed to save availability. Please check the database.";
        }

        if ($errorMessage !== '') {
            $_SESSION['availability_error'] = $errorMessage;
        }

        redirectAvailability();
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

$result = $conn->query("
    SELECT
        user_id,
        first_name,
        last_name,
        specialization
    FROM Doctor
    ORDER BY first_name ASC, last_name ASC
");

while ($row = $result->fetch_assoc()) {
    $doctors[] = $row;
}

/* LOAD ALL AVAILABILITY RECORDS */
$availableDoctors = [];

$sql = "
    SELECT
        da.availability_id,
        da.doctor_id,
        da.available_days,
        da.start_time,
        da.end_time,
        da.status,
        d.first_name,
        d.last_name,
        d.specialization
    FROM DoctorAvailability da
    INNER JOIN Doctor d
        ON d.user_id = da.doctor_id
    ORDER BY
        da.available_days ASC,
        da.start_time ASC,
        d.first_name ASC
";

$result = $conn->query($sql);

while ($row = $result->fetch_assoc()) {
    $availableDoctors[] = $row;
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

.page-toolbar {
    margin-bottom: 12px !important;
}

.available-doctors-widget {
    margin-top: 12px !important;
}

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
            <h3 id="formHeading">Add Doctor Availability</h3>
            <p style="color:var(--gray-500);font-size:0.82rem;">
                Add different available dates and consultation times for each doctor
            </p>
        </div>
    </div>

    <form id="availabilityForm" method="POST" action="doctor_availability.php">

        <input type="hidden" name="action" value="update_availability">

        <input
            type="hidden"
            name="availability_id"
            id="availabilityId"
            value="0"
        >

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
                        <option value="<?= (int)$doctor['user_id'] ?>">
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

            <button type="submit" class="btn btn-primary" id="submitButton">
                Add Availability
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
            name="availability_id"
            id="deleteAvailabilityId"
        >
    </form>

</div>

<!-- AVAILABLE DOCTORS -->
<div class="widget available-doctors-widget">

    <div class="widget-header">
        <div>
            <h3>Doctor Availability Schedules</h3>
            <p style="color:var(--gray-500);font-size:0.82rem;">
                All saved doctor consultation schedules
            </p>
        </div>

        <span class="form-badge" id="doctorCount">
            <?= count($availableDoctors) ?> Schedules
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
                    $doctorId = (int)$doctor['doctor_id'];
                    $availabilityId = (int)$doctor['availability_id'];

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
                        data-availability-id="<?= $availabilityId ?>"
                        data-doctor-id="<?= $doctorId ?>"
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
                                data-availability-id="<?= $availabilityId ?>"
                            >
                                Edit
                            </button>

                            <button
                                class="btn btn-outline btn-sm delete-doctor"
                                type="button"
                                data-availability-id="<?= $availabilityId ?>"
                            >
                                Delete
                            </button>
                        </td>

                    </tr>

                <?php endforeach; ?>

            <?php else: ?>

                <tr>
                    <td colspan="6" style="text-align:center;">
                        No doctor availability schedules found.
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
                            · Consultation available until
                            <?= htmlspecialchars(
                                formatDoctorTime($doctor['end_time'])
                            ) ?>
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

/* AVAILABILITY DATA */
const schedules = {

<?php foreach ($availableDoctors as $doctor): ?>

    <?= json_encode((string)$doctor['availability_id']) ?>: {

        id: <?= (int)$doctor['availability_id'] ?>,

        doctorId: <?= json_encode((string)$doctor['doctor_id']) ?>,

        date: <?= json_encode($doctor['available_days']) ?>,

        start: <?= json_encode(substr($doctor['start_time'], 0, 5)) ?>,

        end: <?= json_encode(substr($doctor['end_time'], 0, 5)) ?>,

        status: <?= json_encode($doctor['status']) ?>

    },

<?php endforeach; ?>

};

/* FORM ELEMENTS */
const form = document.getElementById("availabilityForm");
const availabilityId = document.getElementById("availabilityId");
const doctorSelect = document.getElementById("doctorSelect");
const availableDate = document.getElementById("availableDate");
const startTime = document.getElementById("startTime");
const endTime = document.getElementById("endTime");
const statusInput = document.getElementById("statusInput");

/* RESET FORM */
function resetAvailabilityForm() {

    form.reset();

    availabilityId.value = "0";

    statusInput.value = "Available";

    document.getElementById("formHeading").textContent =
        "Add Doctor Availability";

    document.getElementById("submitButton").textContent =
        "Add Availability";
}

/* EDIT SELECTED SCHEDULE */
document.querySelectorAll(".edit-doctor").forEach(button => {

    button.addEventListener("click", function() {

        const id = this.dataset.availabilityId;
        const schedule = schedules[id];

        if (!schedule) {
            alert("Availability details not found.");
            return;
        }

        availabilityId.value = schedule.id;
        doctorSelect.value = schedule.doctorId;
        availableDate.value = schedule.date;
        startTime.value = schedule.start;
        endTime.value = schedule.end;
        statusInput.value = schedule.status;

        document.getElementById("formHeading").textContent =
            "Edit Doctor Availability";

        document.getElementById("submitButton").textContent =
            "Update Availability";

        form.scrollIntoView({
            behavior: "smooth",
            block: "start"
        });

    });

});

/* DELETE SELECTED SCHEDULE */
document.querySelectorAll(".delete-doctor").forEach(button => {

    button.addEventListener("click", function() {

        const id = this.dataset.availabilityId;

        if (!schedules[id]) {
            alert("Availability record not found.");
            return;
        }

        const confirmation = confirm(
            "Are you sure you want to delete this availability schedule?"
        );

        if (!confirmation) {
            return;
        }

        document.getElementById("deleteAvailabilityId").value = id;

        document.getElementById("deleteAvailabilityForm").submit();

    });

});

/* DOCTOR CHANGE - PREPARE NEW SCHEDULE */
doctorSelect.addEventListener("change", function() {

    availabilityId.value = "0";

    availableDate.value = "";
    startTime.value = "";
    endTime.value = "";
    statusInput.value = "Available";

    document.getElementById("formHeading").textContent =
        "Add Doctor Availability";

    document.getElementById("submitButton").textContent =
        "Add Availability";

});

/* CLEAR FORM */
document.getElementById("clearForm").addEventListener("click", function() {
    resetAvailabilityForm();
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
        visibleCount + " Schedules";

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
