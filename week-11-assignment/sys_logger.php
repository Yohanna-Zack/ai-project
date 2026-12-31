<?php

/**
 * Write an activity entry to the clinic's daily log file.
 *
 * @param string $level   The action category, e.g. LOGIN, PRESCRIPTION, PATIENT_REGISTRATION
 * @param string $message Description of the activity
 * @return bool           True if the log was written successfully
 */
function write_clinic_log($level, $message)
{
    // Directory where log files will be stored
    $logDirectory = __DIR__ . '/logs/';

    // Create the logs directory if it does not exist
    if (!is_dir($logDirectory)) {
        if (!mkdir($logDirectory, 0755, true)) {
            return false;
        }
    }

    // Get the current date and time
    $timestamp = date('Y-m-d H:i:s');

    // Get the user's IP address
    $ipAddress = $_SERVER['REMOTE_ADDR'] ?? 'UNKNOWN';

    // Generate today's log filename
    $logFile = $logDirectory . 'clinic_log_' . date('Y-m-d') . '.txt';

    // Format the log entry
    $logEntry = sprintf(
        "[%s] [IP: %s] [%s] %s" . PHP_EOL,
        $timestamp,
        $ipAddress,
        strtoupper($level),
        $message
    );

    // Append the entry to the daily log file
    // FILE_APPEND prevents existing logs from being overwritten.
    // LOCK_EX prevents simultaneous writes from corrupting the file.
    return file_put_contents(
        $logFile,
        $logEntry,
        FILE_APPEND | LOCK_EX
    ) !== false;
}


// ------------------------------------------------------
// Example usage
// ------------------------------------------------------

// Staff login
write_clinic_log(
    'LOGIN',
    'Staff user logged into the School Clinic Portal.'
);

// Patient registration
write_clinic_log(
    'PATIENT_REGISTRATION',
    'A new patient was registered successfully.'
);

// Prescription
write_clinic_log(
    'PRESCRIPTION',
    'A prescription was recorded successfully.'
);

?>