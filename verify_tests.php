<?php
/**
 * Test Verification Script
 * Programmatically validates DB connectivity, Reports schema/query, CRUD, and integrity checks
 */

include 'DBconnect.php';

// Test verification functions
function verifyDatabaseConnection($conn) {
    if (!$conn || $conn->connect_error) {
        return ['status' => 'FAIL', 'message' => 'Database connection failed'];
    }
    return ['status' => 'PASS', 'message' => 'Database connection successful'];
}

function verifyTablesExist($conn) {
    $tables = ['Reports', 'Categories'];
    $existing_tables = [];
    foreach ($tables as $table) {
        $result = $conn->query("SHOW TABLES LIKE '$table'");
        if ($result && $result->num_rows > 0) {
            $existing_tables[] = $table;
        }
    }
    if (count($existing_tables) === count($tables)) {
        return ['status' => 'PASS', 'message' => 'All required tables exist', 'details' => $existing_tables];
    }
    $missing = array_diff($tables, $existing_tables);
    return ['status' => 'FAIL', 'message' => 'Missing tables: ' . implode(', ', $missing)];
}

function verifyCRUDOperations($conn) {
    $results = [];

    // Ensure a valid category exists
    $cat_check = $conn->query("SELECT Category_ID FROM Categories LIMIT 1");
    if (!$cat_check || $cat_check->num_rows == 0) {
        return ['CREATE' => ['status' => 'FAIL', 'message' => 'No categories available for testing']];
    }
    $category_id = (int)$cat_check->fetch_assoc()['Category_ID'];

    // CREATE
    $test_title = 'Verification Test Report - ' . date('Y-m-d H:i:s');
    $insert_sql = "INSERT INTO Reports (Category_ID, Title, Description, Date_Submitted, Status) VALUES (?, ?, 'Test description for verification', CURDATE(), 'Submitted')";
    $stmt = $conn->prepare($insert_sql);
    if ($stmt) {
        $stmt->bind_param('is', $category_id, $test_title);
        if ($stmt->execute()) {
            $test_id = (int)$conn->insert_id;
            $results['CREATE'] = ['status' => 'PASS', 'message' => 'Report created successfully', 'id' => $test_id];

            // READ
            $read_sql = "SELECT * FROM Reports WHERE Report_ID = ?";
            if ($read_stmt = $conn->prepare($read_sql)) {
                $read_stmt->bind_param('i', $test_id);
                if ($read_stmt->execute()) {
                    $read_result = $read_stmt->get_result();
                    $results['READ'] = ($read_result && $read_result->num_rows > 0)
                        ? ['status' => 'PASS', 'message' => 'Report retrieved successfully']
                        : ['status' => 'FAIL', 'message' => 'Report not found after creation'];
                } else {
                    $results['READ'] = ['status' => 'FAIL', 'message' => 'Failed to execute READ query'];
                }
                $read_stmt->close();
            }

            // UPDATE
            $updated_title = $test_title . ' - UPDATED';
            $update_sql = "UPDATE Reports SET Title = ?, Status = 'Under Review' WHERE Report_ID = ?";
            if ($update_stmt = $conn->prepare($update_sql)) {
                $update_stmt->bind_param('si', $updated_title, $test_id);
                if ($update_stmt->execute() && $update_stmt->affected_rows > 0) {
                    $results['UPDATE'] = ['status' => 'PASS', 'message' => 'Report updated successfully'];
                } else {
                    $results['UPDATE'] = ['status' => 'FAIL', 'message' => 'Failed to update report'];
                }
                $update_stmt->close();
            }

            // DELETE (cleanup)
            $delete_sql = "DELETE FROM Reports WHERE Report_ID = ? AND Title LIKE '%Verification Test Report%'";
            if ($delete_stmt = $conn->prepare($delete_sql)) {
                $delete_stmt->bind_param('i', $test_id);
                if ($delete_stmt->execute() && $delete_stmt->affected_rows > 0) {
                    $results['DELETE'] = ['status' => 'PASS', 'message' => 'Report deleted successfully'];
                } else {
                    $results['DELETE'] = ['status' => 'FAIL', 'message' => 'Failed to delete report'];
                }
                $delete_stmt->close();
            }
        } else {
            $results['CREATE'] = ['status' => 'FAIL', 'message' => 'Failed to create test report'];
        }
        $stmt->close();
    } else {
        $results['CREATE'] = ['status' => 'FAIL', 'message' => 'Failed to prepare INSERT statement'];
    }

    return $results;
}

function verifyDataIntegrity($conn) {
    $checks = [];

    // Orphaned reports (no valid category)
    $orphan_check = $conn->query("SELECT COUNT(*) as count FROM Reports r LEFT JOIN Categories c ON r.Category_ID = c.Category_ID WHERE c.Category_ID IS NULL AND r.Category_ID IS NOT NULL");
    if ($orphan_check) {
        $orphan_count = (int)$orphan_check->fetch_assoc()['count'];
        $checks['foreign_key_integrity'] = $orphan_count == 0 ? 'PASS' : 'FAIL';
    }

    // Null constraints on required fields
    $null_check = $conn->query("SELECT COUNT(*) as count FROM Reports WHERE Title IS NULL OR Description IS NULL OR Date_Submitted IS NULL");
    if ($null_check) {
        $null_count = (int)$null_check->fetch_assoc()['count'];
        $checks['null_constraint_integrity'] = $null_count == 0 ? 'PASS' : 'FAIL';
    }

    // Date integrity
    $date_check = $conn->query("SELECT COUNT(*) as count FROM Reports WHERE Date_Submitted < '1900-01-01' OR Date_Submitted > CURDATE() + INTERVAL 1 DAY");
    if ($date_check) {
        $date_count = (int)$date_check->fetch_assoc()['count'];
        $checks['date_integrity'] = $date_count == 0 ? 'PASS' : 'FAIL';
    }

    return $checks;
}

// Verify Reports query structure and sample content
function verifyReportsQuery($conn) {
    if (!$conn || $conn->connect_error) {
        return ['status' => 'FAIL', 'message' => 'No active database connection'];
    }

    $required_columns = ['Report_ID','Title','Category_ID','Description','Date_Submitted','Status','Submission_type'];

    // Verify structure via information_schema
    $schema_sql = "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Reports'";
    $schema_res = $conn->query($schema_sql);
    if (!$schema_res) {
        return ['status' => 'FAIL', 'message' => 'Failed to load Reports schema: ' . $conn->error];
    }
    $present = [];
    while ($r = $schema_res->fetch_assoc()) { $present[] = $r['COLUMN_NAME']; }
    $missing = array_values(array_diff($required_columns, $present));
    if (!empty($missing)) {
        return ['status' => 'FAIL', 'message' => 'Reports table missing required columns', 'details' => ['missing' => $missing, 'present' => $present]];
    }

    // Sample query
    $sql = "SELECT Report_ID, Title, Category_ID, Description, Date_Submitted, Status, Submission_type FROM Reports LIMIT 5";
    $res = $conn->query($sql);
    if (!$res) {
        return ['status' => 'FAIL', 'message' => 'Failed to query Reports: ' . $conn->error];
    }

    $rows = [];
    while ($row = $res->fetch_assoc()) { $rows[] = $row; }

    if (count($rows) === 0) {
        return [
            'status' => 'PASS',
            'message' => 'Query executed successfully; no rows currently in Reports table',
            'details' => ['structure_ok' => true, 'row_count' => 0]
        ];
    }

    // Validate returned rows (structure + basic content)
    $allowed_statuses = ['Submitted','Under Review','Investigating','Action Taken','Resolved','Verified'];
    $allowed_types = ['Anonymous','Identified','Protected']; // include Protected as observed in data
    $issues = [];
    $warnings = [];

    foreach ($rows as $idx => $row) {
        // Ensure all required columns exist in each row
        foreach ($required_columns as $col) {
            if (!array_key_exists($col, $row)) {
                $issues[] = "Row $idx missing column: $col";
            }
        }
        // Report_ID and Category_ID numeric checks
        if (!isset($row['Report_ID']) || !is_numeric($row['Report_ID'])) {
            $issues[] = "Row $idx invalid Report_ID";
        }
        if (isset($row['Category_ID']) && $row['Category_ID'] !== '' && $row['Category_ID'] !== null && !is_numeric($row['Category_ID'])) {
            $issues[] = "Row $idx invalid Category_ID";
        }
        // Title non-empty string
        if (!is_string($row['Title']) || $row['Title'] === '') {
            $issues[] = "Row $idx has empty or invalid Title";
        }
        // Description should not be null
        if (!array_key_exists('Description', $row) || $row['Description'] === null) {
            $issues[] = "Row $idx has null Description";
        }
        // Date format check (YYYY-MM-DD...)
        if (!isset($row['Date_Submitted']) || !preg_match('/^\\d{4}-\\d{2}-\\d{2}/', (string)$row['Date_Submitted'])) {
            $issues[] = "Row $idx has invalid Date_Submitted format";
        }
        // Status membership (warn only if non-empty and outside allowed set)
        if (isset($row['Status']) && $row['Status'] !== null && $row['Status'] !== '') {
            if (!in_array((string)$row['Status'], $allowed_statuses, true)) {
                $warnings[] = "Row $idx has unexpected Status: ".$row['Status'];
            }
        }
        // Submission_type membership (warn only if non-empty and outside allowed set)
        if (array_key_exists('Submission_type', $row) && $row['Submission_type'] !== null && $row['Submission_type'] !== '') {
            if (!in_array((string)$row['Submission_type'], $allowed_types, true)) {
                $warnings[] = "Row $idx has unexpected Submission_type: ".$row['Submission_type'];
            }
        }
    }

    if (empty($issues)) {
        return [
            'status' => 'PASS',
            'message' => 'Reports query returned rows with valid structure and content',
            'details' => ['row_count' => count($rows), 'sample' => $rows[0], 'warnings' => $warnings]
        ];
    }

    return [
        'status' => 'FAIL',
        'message' => 'Reports query validation issues found',
        'details' => ['issues' => $issues, 'sample' => $rows[0], 'warnings' => $warnings]
    ];
}

// Run verification
$verification_results = [];

// Database connection
$verification_results['database_connection'] = verifyDatabaseConnection($conn);

// Table existence
$verification_results['table_structure'] = verifyTablesExist($conn);

// Reports query and content validation
$verification_results['reports_query'] = verifyReportsQuery($conn);

// CRUD operations and data integrity (only if core checks passed)
if ($verification_results['database_connection']['status'] === 'PASS' && 
    $verification_results['table_structure']['status'] === 'PASS') {
    $verification_results['crud_operations'] = verifyCRUDOperations($conn);
    $verification_results['data_integrity'] = verifyDataIntegrity($conn);
}

// Calculate overall status
$total_tests = 0;
$passed_tests = 0;
foreach ($verification_results as $category => $result) {
    if ($category === 'crud_operations') {
        foreach ($result as $op_result) {
            $total_tests++;
            if (isset($op_result['status']) && $op_result['status'] === 'PASS') { $passed_tests++; }
        }
    } elseif ($category === 'data_integrity') {
        foreach ($result as $status) {
            $total_tests++;
            if ($status === 'PASS') { $passed_tests++; }
        }
    } else {
        $total_tests++;
        if (isset($result['status']) && $result['status'] === 'PASS') { $passed_tests++; }
    }
}
$success_rate = $total_tests > 0 ? round(($passed_tests / $total_tests) * 100, 1) : 0;
$overall_status = $passed_tests === $total_tests ? 'ALL TESTS PASSED' : 'SOME TESTS FAILED';

// Output results as JSON
header('Content-Type: application/json');
echo json_encode([
    'summary' => [
        'total_tests' => $total_tests,
        'passed_tests' => $passed_tests,
        'failed_tests' => $total_tests - $passed_tests,
        'success_rate' => $success_rate,
        'overall_status' => $overall_status,
        'timestamp' => date('Y-m-d H:i:s')
    ],
    'detailed_results' => $verification_results
], JSON_PRETTY_PRINT);
?>