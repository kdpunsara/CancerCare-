
<?php
// ==========================================
// MEDICAL ACTIONS HANDLER
// ==========================================

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

session_start();

require_once __DIR__ . '/../../../config/database.php';

if (!$conn) {
    die("Database connection failed.");
}

$conn->set_charset("utf8mb4");

$action = $_POST['action'] ?? $_GET['action'] ?? '';

switch ($action) {

    // PATIENTS
    case 'register_patient':
        registerPatient($conn);
        break;

    case 'update_patient':
        updatePatient($conn);
        break;

    case 'delete_patient':
        deletePatient($conn);
        break;

    // APPOINTMENTS
    case 'create_appointment':
        createAppointment($conn);
        break;

    case 'update_appointment':
        updateAppointment($conn);
        break;

    case 'delete_appointment':
        deleteAppointment($conn);
        break;

    // BENEFACTOR DONATIONS
    case 'update_donation_status':
        updateDonationStatus($conn);
        break;

    // BENEFACTOR SUPPORT REQUESTS
    case 'send_support_request':
        sendSupportRequest($conn);
        break;

    // STAFF
    case 'update_staff_profile':
        updateStaffProfile($conn);
        break;

    default:
        header("Location: staff_dashboard.php");
        exit;
}


// ==========================================
// HELPER FUNCTIONS
// ==========================================

function backWithError($message) {
    $_SESSION['error'] = $message;
    $_SESSION['old'] = $_POST;

    unset($_SESSION['old']['password']);

    header("Location: Register_patient.php");
    exit;
}

function backToPatients($msg, $reason = '') {
    $url = 'staff_patient.php?msg=' . urlencode($msg);

    if ($reason !== '') {
        $url .= '&reason=' . urlencode($reason);
    }

    header("Location: " . $url);
    exit;
}

function backToAppointments($msg, $reason = '') {
    $url = 'staff_appointment.php?msg=' . urlencode($msg);

    if ($reason !== '') {
        $url .= '&reason=' . urlencode($reason);
    }

    header("Location: " . $url);
    exit;
}

function backToBenefactor($msg, $reason = '') {
    $url = 'benefactor.php?msg=' . urlencode($msg);

    if ($reason !== '') {
        $url .= '&reason=' . urlencode($reason);
    }

    header("Location: " . $url);
    exit;
}

function backToStaffProfile($query) {
    header("Location: staff_profile.php?" . $query);
    exit;
}


// ==========================================
// DOCTOR EXISTS
// ==========================================

function doctorExists($conn, $doctorId) {

    $stmt = $conn->prepare(
        "SELECT user_id FROM `Doctor` WHERE user_id = ?"
    );

    $stmt->bind_param("i", $doctorId);
    $stmt->execute();
    $stmt->store_result();

    $exists = $stmt->num_rows > 0;

    $stmt->close();

    return $exists;
}


// ==========================================
// PATIENT EXISTS
// ==========================================

function patientExists($conn, $patientId) {

    $stmt = $conn->prepare(
        "SELECT user_id FROM `Patient` WHERE user_id = ?"
    );

    $stmt->bind_param("i", $patientId);
    $stmt->execute();
    $stmt->store_result();

    $exists = $stmt->num_rows > 0;

    $stmt->close();

    return $exists;
}


// ==========================================
// CURRENT STAFF ID
// ==========================================

function currentStaffId($conn) {

    foreach (['user_id', 'staff_id', 'uid'] as $key) {
        if (!empty($_SESSION[$key])) {
            return (int)$_SESSION[$key];
        }
    }

    $res = $conn->query(
        "SELECT user_id
         FROM `user`
         WHERE role = 'staff'
         ORDER BY user_id ASC
         LIMIT 1"
    );

    $row = $res ? $res->fetch_assoc() : null;

    return $row ? (int)$row['user_id'] : 0;
}


// ==========================================
// NORMALIZE APPOINTMENT TIME
// ==========================================

function normalizeAppointmentTime($value) {

    $value = trim((string)$value);

    if (!preg_match(
        '/^([0-9]{1,2}):([0-9]{2})(?::([0-9]{2}))?$/',
        $value,
        $matches
    )) {
        return false;
    }

    $hour = (int)$matches[1];
    $minute = (int)$matches[2];
    $second = isset($matches[3]) ? (int)$matches[3] : 0;

    if (
        $hour < 0 || $hour > 23 ||
        $minute < 0 || $minute > 59 ||
        $second < 0 || $second > 59
    ) {
        return false;
    }

    return sprintf('%02d:%02d:%02d', $hour, $minute, $second);
}


// ==========================================
// REGISTER PATIENT
// ==========================================

function registerPatient($conn) {

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header("Location: Register_patient.php");
        exit;
    }

    $username = trim($_POST['username'] ?? '');
    $first_name = trim($_POST['first_name'] ?? '');
    $last_name = trim($_POST['last_name'] ?? '');
    $password_plain = $_POST['password'] ?? '';
    $dob = trim($_POST['dob'] ?? '');
    $gender = $_POST['gender'] ?? '';
    $nic = trim($_POST['nic'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $city = trim($_POST['city'] ?? '');
    $blood_group = $_POST['blood_group'] ?? '';
    $emergency_contact = trim($_POST['emergency_contact'] ?? '');
    $cancer_type = $_POST['cancer_type'] ?? '';
    $stage = $_POST['stage'] ?? '';
    $assigned_doctor = (int)($_POST['assigned_doctor'] ?? 0);
    $treatment_plan = trim($_POST['treatment_plan'] ?? '');
    $allergies = trim($_POST['allergies'] ?? '');
    $status = $_POST['status'] ?? 'active';

    if (
        $username === '' ||
        $first_name === '' ||
        $last_name === '' ||
        $nic === '' ||
        $phone === '' ||
        $email === '' ||
        $password_plain === ''
    ) {
        backWithError("Please fill all required fields.");
    }

    if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
        backWithError("Invalid username.");
    }

    $dobDate = DateTime::createFromFormat('!Y-m-d', $dob);

    if (
        !$dobDate ||
        $dobDate->format('Y-m-d') !== $dob ||
        $dobDate > new DateTime('today')
    ) {
        backWithError("Please enter a valid date of birth.");
    }

    $age = $dobDate->diff(new DateTime('today'))->y;

    if (!in_array($gender, ['male', 'female', 'other'], true)) {
        backWithError("Please select a valid gender.");
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        backWithError("Please enter a valid email address.");
    }

    if (
        $cancer_type === '' ||
        $stage === '' ||
        $assigned_doctor <= 0
    ) {
        backWithError("Please fill all medical information fields.");
    }

    if (!in_array($status, ['active', 'stable', 'scheduled'], true)) {
        $status = 'active';
    }

    try {

        $check = $conn->prepare(
            "SELECT user_id FROM `user` WHERE username = ?"
        );

        $check->bind_param("s", $username);
        $check->execute();
        $check->store_result();

        $usernameExists = $check->num_rows > 0;
        $check->close();

        if ($usernameExists) {
            backWithError("This username is already taken.");
        }

        $check = $conn->prepare(
            "SELECT user_id FROM `Patient` WHERE nic = ?"
        );

        $check->bind_param("s", $nic);
        $check->execute();
        $check->store_result();

        $nicExists = $check->num_rows > 0;
        $check->close();

        if ($nicExists) {
            backWithError("This NIC is already registered.");
        }

        if (!doctorExists($conn, $assigned_doctor)) {
            backWithError("Selected doctor was not found.");
        }

        $password_hash = password_hash(
            $password_plain,
            PASSWORD_DEFAULT
        );

        $conn->begin_transaction();

        $res = $conn->query(
            "SELECT COALESCE(MAX(user_id), 100000) + 1 AS next_id
             FROM `user`
             FOR UPDATE"
        );

        $userId = (int)$res->fetch_assoc()['next_id'];

        $stmt = $conn->prepare(
            "INSERT INTO `user`
            (
                user_id,
                username,
                email,
                password_hash,
                must_change_password,
                phone,
                role,
                status
            )
            VALUES (?, ?, ?, ?, 1, ?, 'patient', 'active')"
        );

        $stmt->bind_param(
            "issss",
            $userId,
            $username,
            $email,
            $password_hash,
            $phone
        );

        $stmt->execute();
        $stmt->close();

        $stmt = $conn->prepare(
            "INSERT INTO `Patient`
            (
                user_id,
                nic,
                first_name,
                last_name,
                dob,
                gender,
                address,
                city,
                blood_group,
                allergies,
                age,
                emergency_contact,
                cancer_type,
                stage,
                assigned_doctor,
                treatment_plan,
                status
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );

        $stmt->bind_param(
            "isssssssssisssiss",
            $userId,
            $nic,
            $first_name,
            $last_name,
            $dob,
            $gender,
            $address,
            $city,
            $blood_group,
            $allergies,
            $age,
            $emergency_contact,
            $cancer_type,
            $stage,
            $assigned_doctor,
            $treatment_plan,
            $status
        );

        $stmt->execute();
        $stmt->close();

        $conn->commit();

        backToPatients('registered');

    } catch (Throwable $e) {

        try {
            $conn->rollback();
        } catch (Throwable $ignore) {}

        error_log("Patient Registration Error: " . $e->getMessage());

        if (
            $e instanceof mysqli_sql_exception &&
            (int)$e->getCode() === 1062
        ) {
            backWithError("This username, NIC or email is already registered.");
        }

        backWithError("Patient registration failed. Please check the details.");
    }
}


// ==========================================
// UPDATE PATIENT
// ==========================================

function updatePatient($conn) {

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header("Location: staff_patient.php");
        exit;
    }

    $id = (int)($_POST['id'] ?? 0);
    $first_name = trim($_POST['first_name'] ?? '');
    $last_name = trim($_POST['last_name'] ?? '');
    $age = trim($_POST['age'] ?? '');
    $cancer_type = trim($_POST['cancer_type'] ?? '');
    $stage = trim($_POST['stage'] ?? '');
    $status = trim($_POST['status'] ?? '');
    $assigned_doctor = (int)($_POST['assigned_doctor'] ?? 0);

    if ($id <= 0) {
        backToPatients('error', 'Invalid patient.');
    }

    if ($first_name === '' || $last_name === '') {
        backToPatients('error', 'First name and last name are required.');
    }

    if (!ctype_digit($age) || (int)$age > 120) {
        backToPatients('error', 'Invalid age.');
    }

    $age = (int)$age;

    if ($cancer_type === '') {
        backToPatients('error', 'Please select a cancer type.');
    }

    if (!in_array($stage, ['I', 'II', 'III', 'IV'], true)) {
        backToPatients('error', 'Please select a valid stage.');
    }

    if (!in_array($status, ['active', 'stable', 'scheduled'], true)) {
        backToPatients('error', 'Please select a valid status.');
    }

    try {

        if (!doctorExists($conn, $assigned_doctor)) {
            backToPatients('error', 'Selected doctor was not found.');
        }

        $stmt = $conn->prepare(
            "UPDATE `Patient`
             SET
                first_name = ?,
                last_name = ?,
                age = ?,
                cancer_type = ?,
                stage = ?,
                status = ?,
                assigned_doctor = ?
             WHERE user_id = ?"
        );

        $stmt->bind_param(
            "ssisssii",
            $first_name,
            $last_name,
            $age,
            $cancer_type,
            $stage,
            $status,
            $assigned_doctor,
            $id
        );

        $stmt->execute();
        $stmt->close();

        backToPatients('updated');

    } catch (Throwable $e) {

        error_log("Patient Update Error: " . $e->getMessage());

        backToPatients('error', 'Patient update failed.');
    }
}


// ==========================================
// DELETE PATIENT
// ==========================================

function deletePatient($conn) {

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header("Location: staff_patient.php");
        exit;
    }

    $id = (int)($_POST['id'] ?? 0);

    if ($id <= 0) {
        backToPatients('error', 'Invalid patient.');
    }

    try {

        $conn->begin_transaction();

        $stmt = $conn->prepare(
            "DELETE FROM `Patient` WHERE user_id = ?"
        );

        $stmt->bind_param("i", $id);
        $stmt->execute();

        $deleted = $stmt->affected_rows;
        $stmt->close();

        if ($deleted === 0) {
            $conn->rollback();
            backToPatients('error', 'Patient not found.');
        }

        $stmt = $conn->prepare(
            "DELETE FROM `user`
             WHERE user_id = ? AND role = 'patient'"
        );

        $stmt->bind_param("i", $id);
        $stmt->execute();
        $stmt->close();

        $conn->commit();

        backToPatients('deleted');

    } catch (Throwable $e) {

        try {
            $conn->rollback();
        } catch (Throwable $ignore) {}

        if (
            $e instanceof mysqli_sql_exception &&
            (int)$e->getCode() === 1451
        ) {
            backToPatients(
                'error',
                'This patient has related records and cannot be deleted.'
            );
        }

        error_log("Patient Delete Error: " . $e->getMessage());

        backToPatients('error', 'Patient delete failed.');
    }
}


// ==========================================
// CREATE APPOINTMENT
// ==========================================

function createAppointment($conn) {

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header("Location: staff_appointment.php");
        exit;
    }

    $patient_id = (int)($_POST['patient_id'] ?? 0);
    $doctor_id = (int)($_POST['doctor_id'] ?? 0);
    $appointment_date = trim($_POST['appointment_date'] ?? '');
    $appointment_time = trim($_POST['appointment_time'] ?? '');
    $type = trim($_POST['type'] ?? '');
    $status = strtolower(trim($_POST['status'] ?? 'pending'));

    if ($patient_id <= 0) {
        backToAppointments('error', 'Please select a patient.');
    }

    if ($doctor_id <= 0) {
        backToAppointments('error', 'Please select a doctor.');
    }

    if ($appointment_date === '' || $appointment_time === '') {
        backToAppointments('error', 'Please select date and time.');
    }

    $validTypes = [
        'Consultation',
        'Follow-up',
        'Treatment',
        'Check-up',
        'Screening'
    ];

    if (!in_array($type, $validTypes, true)) {
        backToAppointments('error', 'Invalid appointment type.');
    }

    $validStatuses = [
        'pending',
        'confirmed',
        'cancelled',
        'completed'
    ];

    if (!in_array($status, $validStatuses, true)) {
        $status = 'pending';
    }

    $dateObject = DateTime::createFromFormat('!Y-m-d', $appointment_date);

    if (
        !$dateObject ||
        $dateObject->format('Y-m-d') !== $appointment_date ||
        $dateObject < new DateTime('today')
    ) {
        backToAppointments('error', 'Invalid appointment date.');
    }

    $normalizedTime = normalizeAppointmentTime($appointment_time);

    if ($normalizedTime === false) {
        backToAppointments('error', 'Invalid appointment time.');
    }

    $appointment_time = $normalizedTime;

    try {

        if (!patientExists($conn, $patient_id)) {
            backToAppointments('error', 'Patient does not exist.');
        }

        if (!doctorExists($conn, $doctor_id)) {
            backToAppointments('error', 'Doctor does not exist.');
        }

        $staff_id = currentStaffId($conn);

        if ($staff_id <= 0) {
            backToAppointments('error', 'No staff user found.');
        }

        $stmt = $conn->prepare(
            "SELECT appointment_id
             FROM `Appointment`
             WHERE doctor_user_id = ?
             AND appointment_date = ?
             AND appointment_time = ?"
        );

        $stmt->bind_param(
            "iss",
            $doctor_id,
            $appointment_date,
            $appointment_time
        );

        $stmt->execute();
        $stmt->store_result();

        $busy = $stmt->num_rows > 0;
        $stmt->close();

        if ($busy) {
            backToAppointments('error', 'Doctor already has an appointment at this time.');
        }

        $conn->begin_transaction();

        $res = $conn->query(
            "SELECT COALESCE(MAX(appointment_id), 0) + 1 AS next_id
             FROM `Appointment`
             FOR UPDATE"
        );

        $appointmentId = (int)$res->fetch_assoc()['next_id'];

        $stmt = $conn->prepare(
            "INSERT INTO `Appointment`
            (
                appointment_id,
                patient_user_id,
                doctor_user_id,
                staff_user_id,
                appointment_date,
                appointment_time,
                reason,
                status
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );

        $stmt->bind_param(
            "iiiissss",
            $appointmentId,
            $patient_id,
            $doctor_id,
            $staff_id,
            $appointment_date,
            $appointment_time,
            $type,
            $status
        );

        $stmt->execute();
        $stmt->close();

        $conn->commit();

        backToAppointments('created');

    } catch (Throwable $e) {

        try {
            $conn->rollback();
        } catch (Throwable $ignore) {}

        error_log("Appointment Create Error: " . $e->getMessage());

        backToAppointments('error', 'Appointment creation failed.');
    }
}


// ==========================================
// UPDATE APPOINTMENT
// ==========================================

function updateAppointment($conn) {

    if (
        $_SERVER['REQUEST_METHOD'] !== 'POST' ||
        ($_SESSION['role'] ?? '') !== 'staff'
    ) {
        header("Location: ../../../login.php");
        exit;
    }

    $appointment_id = (int)($_POST['appointment_id'] ?? 0);
    $patient_id = (int)($_POST['patient_id'] ?? 0);
    $doctor_id = (int)($_POST['doctor_id'] ?? 0);
    $appointment_date = trim($_POST['appointment_date'] ?? '');
    $appointment_time = trim($_POST['appointment_time'] ?? '');
    $type = trim($_POST['type'] ?? '');
    $status = strtolower(trim($_POST['status'] ?? ''));

    if ($appointment_id <= 0) {
        backToAppointments('error', 'Invalid appointment.');
    }

    if ($patient_id <= 0 || !patientExists($conn, $patient_id)) {
        backToAppointments('error', 'Invalid patient.');
    }

    if ($doctor_id <= 0 || !doctorExists($conn, $doctor_id)) {
        backToAppointments('error', 'Invalid doctor.');
    }

    $dateObject = DateTime::createFromFormat('!Y-m-d', $appointment_date);

    if (!$dateObject || $dateObject->format('Y-m-d') !== $appointment_date) {
        backToAppointments('error', 'Invalid appointment date.');
    }

    if ($appointment_time !== '') {
        $normalizedTime = normalizeAppointmentTime($appointment_time);

        if ($normalizedTime === false) {
            backToAppointments('error', 'Invalid appointment time.');
        }

        $appointment_time = $normalizedTime;
    }

    $validTypes = [
        'Consultation',
        'Follow-up',
        'Treatment',
        'Check-up',
        'Screening'
    ];

    if (!in_array($type, $validTypes, true)) {
        backToAppointments('error', 'Invalid appointment type.');
    }

    $validStatuses = [
        'pending',
        'confirmed',
        'cancelled',
        'completed'
    ];

    if (!in_array($status, $validStatuses, true)) {
        backToAppointments('error', 'Invalid appointment status.');
    }

    try {

        $check = $conn->prepare(
            "SELECT appointment_id, appointment_time
             FROM `Appointment`
             WHERE appointment_id = ?"
        );

        $check->bind_param("i", $appointment_id);
        $check->execute();

        $check->bind_result(
            $foundAppointmentId,
            $existingAppointmentTime
        );

        $found = $check->fetch();
        $check->close();

        if (!$found) {
            backToAppointments('error', 'Appointment not found.');
        }

        if ($appointment_time === '') {
            $appointment_time = normalizeAppointmentTime(
                $existingAppointmentTime
            );

            if ($appointment_time === false) {
                backToAppointments('error', 'Saved appointment time is invalid.');
            }
        }

        $check = $conn->prepare(
            "SELECT appointment_id
             FROM `Appointment`
             WHERE doctor_user_id = ?
             AND appointment_date = ?
             AND appointment_time = ?
             AND appointment_id <> ?"
        );

        $check->bind_param(
            "issi",
            $doctor_id,
            $appointment_date,
            $appointment_time,
            $appointment_id
        );

        $check->execute();
        $check->store_result();

        $doctorBusy = $check->num_rows > 0;
        $check->close();

        if ($doctorBusy) {
            backToAppointments('error', 'Doctor already has an appointment at this time.');
        }

        $stmt = $conn->prepare(
            "UPDATE `Appointment`
             SET
                patient_user_id = ?,
                doctor_user_id = ?,
                appointment_date = ?,
                appointment_time = ?,
                reason = ?,
                status = ?
             WHERE appointment_id = ?"
        );

        $stmt->bind_param(
            "iissssi",
            $patient_id,
            $doctor_id,
            $appointment_date,
            $appointment_time,
            $type,
            $status,
            $appointment_id
        );

        $stmt->execute();
        $stmt->close();

        backToAppointments('updated');

    } catch (Throwable $e) {

        error_log("Appointment Update Error: " . $e->getMessage());

        backToAppointments('error', 'Appointment update failed.');
    }
}


// ==========================================
// DELETE APPOINTMENT
// ==========================================

function deleteAppointment($conn) {

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header("Location: staff_appointment.php");
        exit;
    }

    $appointment_id = (int)($_POST['appointment_id'] ?? 0);

    if ($appointment_id <= 0) {
        backToAppointments('error', 'Invalid appointment.');
    }

    try {

        $stmt = $conn->prepare(
            "DELETE FROM `Appointment`
             WHERE appointment_id = ?"
        );

        $stmt->bind_param("i", $appointment_id);
        $stmt->execute();

        $deleted = $stmt->affected_rows;
        $stmt->close();

        if ($deleted === 0) {
            backToAppointments('error', 'Appointment not found.');
        }

        backToAppointments('deleted');

    } catch (Throwable $e) {

        if (
            $e instanceof mysqli_sql_exception &&
            (int)$e->getCode() === 1451
        ) {
            backToAppointments(
                'error',
                'This appointment has linked records and cannot be deleted.'
            );
        }

        error_log("Appointment Delete Error: " . $e->getMessage());

        backToAppointments('error', 'Appointment delete failed.');
    }
}


// ==========================================
// UPDATE BENEFACTOR DONATION STATUS
// ==========================================

function updateDonationStatus($conn) {

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        backToBenefactor('error', 'Invalid request method.');
    }

    if (
        !isset($_SESSION['user_id']) ||
        ($_SESSION['role'] ?? '') !== 'staff'
    ) {
        header("Location: ../../../login.php");
        exit;
    }

    $donation_id = filter_input(
        INPUT_POST,
        'donation_id',
        FILTER_VALIDATE_INT
    );

    $status = $_POST['status'] ?? '';
    $staff_id = (int)$_SESSION['user_id'];

    if (
        !$donation_id ||
        !in_array($status, ['Received', 'Rejected'], true)
    ) {
        backToBenefactor('error', 'Invalid donation request.');
    }

    if ($staff_id <= 0) {
        backToBenefactor('error', 'Invalid staff account.');
    }

    try {

        if ($status === 'Received') {
            $sql = "
                UPDATE `Donation`
                SET
                    status = ?,
                    received_by_staff_id = ?,
                    received_date = CURDATE()
                WHERE
                    donation_id = ?
                    AND status = 'Pending Verification'
            ";
        } else {
            $sql = "
                UPDATE `Donation`
                SET
                    status = ?,
                    received_by_staff_id = ?,
                    received_date = NULL
                WHERE
                    donation_id = ?
                    AND status = 'Pending Verification'
            ";
        }

        $stmt = $conn->prepare($sql);

        $stmt->bind_param(
            "sii",
            $status,
            $staff_id,
            $donation_id
        );

        $stmt->execute();

        $affected = $stmt->affected_rows;
        $stmt->close();

        if ($affected > 0) {
            backToBenefactor('donation_updated');
        } else {
            backToBenefactor(
                'error',
                'Donation not found or already processed.'
            );
        }

    } catch (Throwable $e) {

        error_log("Donation Status Update Error: " . $e->getMessage());

        backToBenefactor(
            'error',
            'Donation status update failed.'
        );
    }
}


// ==========================================
// SEND PATIENT SUPPORT REQUEST TO BENEFACTORS
// ==========================================

function sendSupportRequest($conn) {

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        backToBenefactor('error', 'Invalid request method.');
    }

    if (
        !isset($_SESSION['user_id']) ||
        ($_SESSION['role'] ?? '') !== 'staff'
    ) {
        header("Location: ../../../login.php");
        exit;
    }

    $need_id = filter_input(
        INPUT_POST,
        'need_id',
        FILTER_VALIDATE_INT
    );

    $message = trim($_POST['message'] ?? '');
    $staff_id = (int)$_SESSION['user_id'];

    if (!$need_id || $need_id <= 0) {
        backToBenefactor('error', 'Invalid patient requirement.');
    }

    if ($staff_id <= 0) {
        backToBenefactor('error', 'Invalid staff account.');
    }

    try {

        // Check patient requirement
        $check = $conn->prepare(
            "SELECT need_id
             FROM `patientneed`
             WHERE need_id = ?"
        );

        $check->bind_param("i", $need_id);
        $check->execute();
        $check->store_result();

        $requirementExists = $check->num_rows > 0;
        $check->close();

        if (!$requirementExists) {
            backToBenefactor('error', 'Patient requirement not found.');
        }

        // Check existing support request
        $check = $conn->prepare(
            "SELECT request_id
             FROM `BenefactorSupportRequest`
             WHERE need_id = ?"
        );

        $check->bind_param("i", $need_id);
        $check->execute();
        $check->store_result();

        $alreadySent = $check->num_rows > 0;
        $check->close();

        if ($alreadySent) {
            backToBenefactor(
                'error',
                'A support request has already been sent for this requirement.'
            );
        }

        // Save support request
        $stmt = $conn->prepare(
            "INSERT INTO `BenefactorSupportRequest`
            (
                need_id,
                created_by_staff_id,
                message,
                status
            )
            VALUES (?, ?, ?, 'Active')"
        );

        $stmt->bind_param(
            "iis",
            $need_id,
            $staff_id,
            $message
        );

        $stmt->execute();
        $stmt->close();

        backToBenefactor('request_sent');

    } catch (Throwable $e) {

        error_log(
            "Benefactor Support Request Error: " . $e->getMessage()
        );

        if (
            $e instanceof mysqli_sql_exception &&
            (int)$e->getCode() === 1062
        ) {
            backToBenefactor(
                'error',
                'A support request already exists for this requirement.'
            );
        }

        backToBenefactor(
            'error',
            'Unable to send support request. Please check the database.'
        );
    }
}


// ==========================================
// UPDATE STAFF PROFILE
// ==========================================

function updateStaffProfile($conn) {

    if (
        $_SERVER['REQUEST_METHOD'] !== 'POST' ||
        ($_SESSION['role'] ?? '') !== 'staff'
    ) {
        header("Location: ../../../login.php");
        exit;
    }

    $staff_id = (int)($_SESSION['user_id'] ?? 0);

    $phone = trim($_POST['phone'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    if ($staff_id <= 0) {
        header("Location: ../../../logout.php");
        exit;
    }

    if ($password !== '' && strlen($password) < 6) {
        backToStaffProfile('error=short_password');
    }

    if ($password !== $confirm_password) {
        backToStaffProfile('error=password_mismatch');
    }

    try {

        if ($password !== '') {

            $password_hash = password_hash(
                $password,
                PASSWORD_DEFAULT
            );

            $stmt = $conn->prepare(
                "UPDATE `User`
                 SET phone = ?, password_hash = ?
                 WHERE user_id = ? AND role = 'staff'"
            );

            $stmt->bind_param(
                "ssi",
                $phone,
                $password_hash,
                $staff_id
            );

        } else {

            $stmt = $conn->prepare(
                "UPDATE `User`
                 SET phone = ?
                 WHERE user_id = ? AND role = 'staff'"
            );

            $stmt->bind_param(
                "si",
                $phone,
                $staff_id
            );
        }

        $stmt->execute();
        $stmt->close();

        backToStaffProfile('msg=profile_updated');

    } catch (Throwable $e) {

        error_log("Staff Profile Update Error: " . $e->getMessage());

        backToStaffProfile('error=update_failed');
    }
}

?>
