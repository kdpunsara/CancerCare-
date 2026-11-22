<?php
function ensurePrescriptionEditWindowTable($conn)
{
    if (!$conn->query("CREATE TABLE IF NOT EXISTS PrescriptionEditWindow (
        prescription_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        created_at DATETIME NOT NULL
    ) ENGINE=InnoDB")) {
        throw new RuntimeException('Unable to initialize prescription edit-window tracking.');
    }
}

function prescriptionCanBeEdited($conn, $prescription_id, $doctor_id)
{
    $stmt = $conn->prepare("SELECT p.prescription_id
                            FROM Prescription p
                            INNER JOIN PrescriptionEditWindow pe ON pe.prescription_id = p.prescription_id
                            WHERE p.prescription_id = ?
                              AND p.doctor_user_id = ?
                              AND pe.created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)
                              AND pe.created_at <= NOW()");
    $stmt->bind_param("ii", $prescription_id, $doctor_id);
    $stmt->execute();

    return $stmt->get_result()->num_rows > 0;
}
