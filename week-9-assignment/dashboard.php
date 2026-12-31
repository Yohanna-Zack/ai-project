
<?php
session_start();

// Enable authentication once your staff login system is implemented.
// Example:
// if (empty($_SESSION['staff_id'])) {
//     header('Location: login.php');
//     exit;
// }

$clinicName = 'School Clinic Management System';
$staffName = $_SESSION['staff_name'] ?? 'Clinic Administrator';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Admin Dashboard | <?= htmlspecialchars($clinicName) ?></title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >

    <style>
        body {
            background: #f4f7fb;
            font-family: Arial, sans-serif;
        }

        .navbar {
            background: #12345a;
        }

        .navbar-brand {
            font-weight: 700;
            white-space: normal;
        }

        .stat-card {
            border: none;
            border-radius: 14px;
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.05);
        }

        .stat-value {
            font-size: 1.8rem;
            font-weight: 700;
        }

        .section-card {
            border: none;
            border-radius: 14px;
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.05);
        }

        .table thead th {
            background: #eaf0f8;
            white-space: nowrap;
        }

        #searchStatus {
            min-height: 24px;
        }
    </style>
</head>

<body>

<nav class="navbar navbar-expand-lg navbar-dark">
    <div class="container-fluid px-3 px-lg-4">
        <a class="navbar-brand" href="dashboard.php">
            <span class="me-2">+</span>
            <?= htmlspecialchars($clinicName) ?>
        </a>

        <div class="d-flex align-items-center gap-3">
            <span class="text-white small d-none d-md-inline">
                <?= htmlspecialchars($staffName) ?>
            </span>

            <a href="logout.php" class="btn btn-outline-light btn-sm">
                Sign Out
            </a>
        </div>
    </div>
</nav>

<main class="container-fluid px-3 px-lg-4 py-4">

    <div class="mb-4">
        <h2 class="fw-bold">Administrative Dashboard</h2>
        <p class="text-muted mb-0">
            Manage student health records and access patient information.
        </p>
    </div>

    <!-- Quick statistics -->
    <div class="row g-3 mb-4">

        <div class="col-md-6">
            <div class="card stat-card h-100">
                <div class="card-body p-4">
                    <div class="text-muted mb-2">
                        Total Enrolled Students
                    </div>
                    <div class="stat-value text-primary">
                        <span id="totalPatients">--</span>
                    </div>
                    <small class="text-muted">
                        Registered patient records
                    </small>
                </div>
            </div>
        </div>

        <div class="col-md-6">
            <div class="card stat-card h-100">
                <div class="card-body p-4">
                    <div class="text-muted mb-2">System Status</div>
                    <div class="stat-value text-success">
                        <span class="badge bg-success fs-6">
                            Online
                        </span>
                    </div>
                    <small class="text-muted">
                        Dashboard is available
                    </small>
                </div>
            </div>
        </div>

    </div>

    <!-- Patient search -->
    <div class="card section-card">
        <div class="card-body p-3 p-md-4">

            <div class="d-flex flex-column flex-md-row
                        justify-content-between gap-3 mb-4">
                <div>
                    <h4 class="fw-bold mb-1">Patient Records</h4>
                    <p class="text-muted mb-0">
                        Search by patient name or student ID.
                    </p>
                </div>
            </div>

            <div class="mb-3">
                <label for="patientSearch" class="form-label fw-semibold">
                    Search patients
                </label>

                <input
                    type="search"
                    id="patientSearch"
                    class="form-control form-control-lg"
                    placeholder="Enter full name or student ID..."
                    autocomplete="off"
                    aria-describedby="searchStatus"
                >

                <div
                    id="searchStatus"
                    class="form-text mt-2"
                    role="status"
                    aria-live="polite"
                >
                    Enter at least two characters to search.
                </div>
            </div>

            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead>
                        <tr>
                            <th>Patient ID</th>
                            <th>Full Name</th>
                            <th>Date of Birth</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody id="patientTableBody">
                        <tr>
                            <td colspan="4" class="text-center text-muted py-4">
                                Search for a patient to display records.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

        </div>
    </div>

</main>

<script>
'use strict';

const searchInput = document.getElementById('patientSearch');
const tableBody = document.getElementById('patientTableBody');
const searchStatus = document.getElementById('searchStatus');

let activeController = null;
let requestNumber = 0;

// Safely create a table cell containing plain text.
function createCell(value) {
    const cell = document.createElement('td');
    cell.textContent = value ?? 'N/A';
    return cell;
}

// Friendly messages inside the results table.
function showMessage(message, className = 'text-muted') {
    tableBody.replaceChildren();

    const row = document.createElement('tr');
    const cell = document.createElement('td');

    cell.colSpan = 4;
    cell.className = `text-center py-4 ${className}`;
    cell.textContent = message;

    row.appendChild(cell);
    tableBody.appendChild(row);
}

// Display patient records without injecting untrusted HTML.
function renderPatients(patients) {
    tableBody.replaceChildren();

    if (!Array.isArray(patients)) {
        showMessage('Unable to load patient records.', 'text-danger');
        return;
    }

    if (patients.length === 0) {
        showMessage('No patient records found.', 'text-warning');
        return;
    }

    const fragment = document.createDocumentFragment();

    patients.forEach(patient => {
        const row = document.createElement('tr');

        row.appendChild(createCell(patient.student_id));
        row.appendChild(createCell(patient.full_name));
        row.appendChild(createCell(patient.date_of_birth));

        const actionCell = document.createElement('td');
        const link = document.createElement('a');

        link.className = 'btn btn-primary btn-sm';
        link.textContent = 'View Profile';

        // Patient ID must be a positive integer.
        const patientId = Number(patient.id);

        if (Number.isSafeInteger(patientId) && patientId > 0) {
            link.href = 'view_patient.php?id=' +
                encodeURIComponent(String(patientId));
        } else {
            link.href = '#';
            link.classList.add('disabled');
            link.setAttribute('aria-disabled', 'true');
        }

        actionCell.appendChild(link);
        row.appendChild(actionCell);

        fragment.appendChild(row);
    });

    tableBody.appendChild(fragment);
}

// Delay requests until the user pauses typing.
function debounce(callback, delay = 300) {
    let timeoutId;

    return function (...args) {
        clearTimeout(timeoutId);

        timeoutId = setTimeout(() => {
            callback(...args);
        }, delay);
    };
}

async function searchPatients() {
    const term = searchInput.value.trim();
    const currentRequest = ++requestNumber;

    if (activeController) {
        activeController.abort();
        activeController = null;
    }

    if (term.length < 2) {
        showMessage('Search using at least two characters.');
        searchStatus.textContent =
            'Enter at least two characters to search.';
        return;
    }

    activeController = new AbortController();

    showMessage('Searching...');
    searchStatus.textContent = 'Searching patient records...';

    try {
        const response = await fetch(
            'patient_search_api.php?term=' + encodeURIComponent(term),
            {
                method: 'GET',
                headers: {
                    'Accept': 'application/json'
                },
                signal: activeController.signal
            }
        );

        if (!response.ok) {
            throw new Error('Search request failed.');
        }

        const patients = await response.json();

        // Ignore results from outdated requests.
        if (currentRequest !== requestNumber) {
            return;
        }

        if (!Array.isArray(patients)) {
            throw new Error('Invalid response from server.');
        }

        renderPatients(patients);

        searchStatus.textContent =
            `${patients.length} patient record(s) found.`;

    } catch (error) {
        if (error.name === 'AbortError') {
            return;
        }

        if (currentRequest === requestNumber) {
            showMessage(
                'Unable to search records. Please try again.',
                'text-danger'
            );

            searchStatus.textContent =
                'An error occurred while searching.';
        }
    }
}

const debouncedSearch = debounce(searchPatients, 300);

searchInput.addEventListener('input', debouncedSearch);
</script>

</body>
</html>
