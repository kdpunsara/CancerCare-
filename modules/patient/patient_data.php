<?php
session_start();
require_once __DIR__ . '/../../config/database.php';
if (!isset($_SESSION['user_id']) || (isset($_SESSION['role']) ? $_SESSION['role'] : '') !== 'patient') {
    header("Location: ../../../login.php");
    exit();
}
$patient_id = (int) $_SESSION['user_id'];

$session_check = $conn->prepare("SELECT user_id FROM Patient WHERE user_id = ?");
$session_check->bind_param('i', $patient_id);
$session_check->execute();
if ($session_check->get_result()->num_rows === 0) {
    unset($_SESSION['user_id'], $_SESSION['role']);
    header("Location: ../../../login.php");
    exit();
}

function patient_query_rows($conn, $sql, $patient_id = null, $types = '') {
    $stmt = $conn->prepare($sql);
    if ($patient_id !== null) {
        $stmt->bind_param($types ?: 'i', $patient_id);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = array();
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
    return $rows;
}

function patient_load_pharmacy_data($conn) {
    $registered_pharmacies = patient_query_rows($conn,
        "SELECT p.user_id AS pharmacist_user_id, p.pharmacy_name, p.address
        FROM Pharmacist p
        JOIN User u ON u.user_id = p.user_id
        WHERE u.role = 'pharmacist' AND u.status = 'active'
        ORDER BY p.pharmacy_name", null);

    $pharmacy_inventory = patient_query_rows($conn,
        "SELECT p.user_id AS pharmacist_user_id, p.pharmacy_name, p.address,
        m.medicine_id, m.medicine_name, m.generic_name, m.category,
        SUM(CASE WHEN i.expiry_date >= CURDATE() THEN i.stock_quantity ELSE 0 END) AS quantity,
        MAX(i.last_updated) AS last_updated
        FROM PharmacyInventory i
        JOIN Medicine m ON m.medicine_id = i.medicine_id
        JOIN Pharmacist p ON p.user_id = i.pharmacist_user_id
        JOIN User u ON u.user_id = p.user_id
        WHERE u.role = 'pharmacist' AND u.status = 'active'
        GROUP BY p.user_id, p.pharmacy_name, p.address, m.medicine_id,
        m.medicine_name, m.generic_name, m.category
        ORDER BY m.medicine_name, p.pharmacy_name", null);

    return array($registered_pharmacies, $pharmacy_inventory);
}

$patient_stmt = $conn->prepare(
    "SELECT u.user_id, u.username, u.email, u.phone, p.nic, p.first_name, p.last_name,
    p.dob, p.gender, p.address, p.city, p.blood_group, p.allergies
    FROM User u JOIN Patient p ON p.user_id = u.user_id
    WHERE u.user_id = ?"
);
$patient_stmt->bind_param('i', $patient_id);
$patient_stmt->execute();
$patient = $patient_stmt->get_result()->fetch_assoc();

if (!$patient) {
    header("Location: ../../logout.php");
    exit();
}

$full_name = trim($patient['first_name'] . ' ' . $patient['last_name']);
$patient_initials = strtoupper(substr($patient['first_name'], 0, 1) . substr($patient['last_name'], 0, 1));

// --- UPDATED APPOINTMENT SEARCH LOGIC ---
$appointment_search_doctor = isset($_GET['doctor']) ? trim((string) $_GET['doctor']) : '';
$appointment_search_date = isset($_GET['date']) ? trim((string) $_GET['date']) : '';

$appointment_sql = "SELECT a.appointment_id, a.appointment_date, a.appointment_time, a.reason,
d.first_name AS doctor_first_name, d.last_name AS doctor_last_name,
CASE WHEN a.appointment_date < CURDATE() THEN 'completed' ELSE 'upcoming' END AS appointment_status
FROM Appointment a
JOIN Doctor d ON d.user_id = a.doctor_user_id
WHERE a.patient_user_id = ?";

$appointment_params = [$patient_id];
$appointment_types = 'i';

if ($appointment_search_doctor !== '') {
    $appointment_sql .= " AND (d.first_name LIKE ? OR d.last_name LIKE ? OR CONCAT(d.first_name, ' ', d.last_name) LIKE ?)";
    $doctor_term = '%' . $appointment_search_doctor . '%';
    $appointment_params[] = $doctor_term;
    $appointment_params[] = $doctor_term;
    $appointment_params[] = $doctor_term;
    $appointment_types .= 'sss';
}

if ($appointment_search_date !== '') {
    $appointment_sql .= " AND a.appointment_date = ?";
    $appointment_params[] = $appointment_search_date;
    $appointment_types .= 's';
}

$appointment_sql .= " ORDER BY a.appointment_date, a.appointment_time";

$stmt_appointments = $conn->prepare($appointment_sql);
$stmt_appointments->bind_param($appointment_types, ...$appointment_params);
$stmt_appointments->execute();
$result_appointments = $stmt_appointments->get_result();
$appointments = [];
while ($row = $result_appointments->fetch_assoc()) {
    $appointments[] = $row;
}
// --- END UPDATED APPOINTMENT SEARCH LOGIC ---

$medical_records = patient_query_rows($conn,
    "SELECT r.record_id, r.record_date, r.diagnosis, r.cancer_stage,
    r.treatment_plan, r.clinical_notes,
    d.first_name AS doctor_first_name, d.last_name AS doctor_last_name
    FROM MedicalRecord r JOIN Doctor d ON d.user_id = r.doctor_user_id
    WHERE r.patient_user_id = ?
    ORDER BY r.record_date DESC", $patient_id);

$medical_reports = patient_query_rows($conn,
    "SELECT mr.report_id, mr.report_type, mr.report_title, mr.file_path,
    mr.report_date, mr.uploaded_at AS upload_date, mr.report_details AS notes,
    mr.reporting_doctor_name, d.first_name AS doctor_first_name,
    d.last_name AS doctor_last_name
    FROM MedicalReport mr
    LEFT JOIN Doctor d ON d.user_id = mr.reporting_doctor_user_id
    WHERE mr.patient_user_id = ? ORDER BY mr.report_date DESC, mr.report_id DESC", $patient_id);

$prescriptions = patient_query_rows($conn,
    "SELECT p.prescription_id, p.prescription_date, p.status, p.diagnosis_notes,
    d.first_name AS doctor_first_name, d.last_name AS doctor_last_name,
    m.medicine_id, m.medicine_name, i.dosage, i.frequency, i.duration, i.instructions
    FROM Prescription p
    JOIN PrescriptionItem i ON i.prescription_id = p.prescription_id
    JOIN Medicine m ON m.medicine_id = i.medicine_id
    JOIN Doctor d ON d.user_id = p.doctor_user_id
    WHERE p.patient_user_id = ?
    ORDER BY p.prescription_date DESC, p.prescription_id DESC", $patient_id);

$meal_plans = patient_query_rows($conn,
    "SELECT plan_date, meal_type, menu_description, dietary_restrictions,
    nutritional_notes, d.first_name AS doctor_first_name, d.last_name AS doctor_last_name
    FROM MealPlan m JOIN Doctor d ON d.user_id = m.doctor_user_id
    WHERE m.patient_user_id = ? ORDER BY plan_date, FIELD(meal_type, 'breakfast', 'lunch', 'snack', 'dinner')", $patient_id);

$motivation_resources = patient_query_rows($conn,
    "SELECT resource_id, title, content_type, content_url, description, category, published_date
    FROM MotivationResource WHERE is_active = TRUE ORDER BY published_date DESC, resource_id DESC", null);

$transport_search = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
if ($transport_search !== '') {
    $transport_stmt = $conn->prepare(
        "SELECT schedule_id, route_name, departure_location, arrival_location,
        departure_time, arrival_time, vehicle_type, capacity, operating_days
        FROM TransportSchedule
        WHERE status = 'active'
        AND (departure_location LIKE ? OR arrival_location LIKE ? OR route_name LIKE ?)
        ORDER BY departure_time"
    );
    $transport_term = '%' . $transport_search . '%';
    $transport_stmt->bind_param('sss', $transport_term, $transport_term, $transport_term);
    $transport_stmt->execute();
    $transport_result = $transport_stmt->get_result();
    $transport_schedules = array();
    while ($transport_row = $transport_result->fetch_assoc()) {
        $transport_schedules[] = $transport_row;
    }
} else {
    $transport_schedules = patient_query_rows($conn,
        "SELECT schedule_id, route_name, departure_location, arrival_location,
        departure_time, arrival_time, vehicle_type, capacity, operating_days
        FROM TransportSchedule WHERE status = 'active' ORDER BY departure_time", null);
}

if (count($transport_schedules) === 0) {
    $demo_transport_schedules = array(
        array('schedule_id' => 9001, 'route_name' => 'Kandy - Maharagama Express', 'departure_location' => 'Kandy', 'arrival_location' => 'Maharagama', 'departure_time' => '05:30:00', 'arrival_time' => '09:30:00', 'vehicle_type' => 'Semi-Luxury', 'capacity' => 45, 'operating_days' => 'Daily'),
        array('schedule_id' => 9002, 'route_name' => 'Kurunegala - Maharagama Direct', 'departure_location' => 'Kurunegala', 'arrival_location' => 'Maharagama', 'departure_time' => '07:00:00', 'arrival_time' => '10:30:00', 'vehicle_type' => 'Semi-Luxury', 'capacity' => 48, 'operating_days' => 'Mon-Sat'),
        array('schedule_id' => 9003, 'route_name' => 'Colombo - Maharagama CTB', 'departure_location' => 'Colombo', 'arrival_location' => 'Maharagama', 'departure_time' => '08:00:00', 'arrival_time' => '08:45:00', 'vehicle_type' => 'Normal (CTB)', 'capacity' => 52, 'operating_days' => 'Daily'),
        array('schedule_id' => 9004, 'route_name' => 'Galle - Maharagama Express', 'departure_location' => 'Galle', 'arrival_location' => 'Maharagama', 'departure_time' => '06:15:00', 'arrival_time' => '09:15:00', 'vehicle_type' => 'Express', 'capacity' => 44, 'operating_days' => 'Daily'),
        array('schedule_id' => 9005, 'route_name' => 'Matara - Maharagama Southern Express', 'departure_location' => 'Matara', 'arrival_location' => 'Maharagama', 'departure_time' => '05:45:00', 'arrival_time' => '09:00:00', 'vehicle_type' => 'Express', 'capacity' => 46, 'operating_days' => 'Daily'),
        array('schedule_id' => 9006, 'route_name' => 'Jaffna - Colombo Night Service', 'departure_location' => 'Jaffna', 'arrival_location' => 'Colombo', 'departure_time' => '21:00:00', 'arrival_time' => '05:30:00', 'vehicle_type' => 'Luxury', 'capacity' => 40, 'operating_days' => 'Tue, Thu, Sat'),
        array('schedule_id' => 9007, 'route_name' => 'Negombo - Maharagama Direct', 'departure_location' => 'Negombo', 'arrival_location' => 'Maharagama', 'departure_time' => '06:30:00', 'arrival_time' => '08:30:00', 'vehicle_type' => 'Semi-Luxury', 'capacity' => 45, 'operating_days' => 'Mon-Fri'),
        array('schedule_id' => 9008, 'route_name' => 'Anuradhapura - Colombo Intercity', 'departure_location' => 'Anuradhapura', 'arrival_location' => 'Colombo', 'departure_time' => '04:45:00', 'arrival_time' => '09:15:00', 'vehicle_type' => 'Normal (CTB)', 'capacity' => 50, 'operating_days' => 'Daily'),
        array('schedule_id' => 9009, 'route_name' => 'Ratnapura - Maharagama Hill Country', 'departure_location' => 'Ratnapura', 'arrival_location' => 'Maharagama', 'departure_time' => '07:15:00', 'arrival_time' => '09:45:00', 'vehicle_type' => 'Normal (CTB)', 'capacity' => 50, 'operating_days' => 'Mon-Sat')
    );

    if ($transport_search === '') {
        $transport_schedules = $demo_transport_schedules;
    } else {
        $transport_schedules = array_values(array_filter($demo_transport_schedules, function ($schedule) use ($transport_search) {
            $search_text = strtolower($schedule['route_name'] . ' ' . $schedule['departure_location'] . ' ' . $schedule['arrival_location']);
            return strpos($search_text, strtolower($transport_search)) !== false;
        }));
    }
}