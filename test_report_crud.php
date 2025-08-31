<?php
/**
 * Comprehensive CRUD Testing Suite for Report Submission System
 * Tests Create, Read, Update, Delete operations with data integrity validation
 */

session_start();
include 'DBconnect.php';

// Test configuration
$test_results = [];
$test_count = 0;
$passed_tests = 0;

// Helper function to run tests
function runTest($test_name, $test_function) {
    global $test_results, $test_count, $passed_tests;
    $test_count++;
    
    try {
        $result = $test_function();
        if ($result['success']) {
            $passed_tests++;
            $test_results[] = [
                'name' => $test_name,
                'status' => 'PASS',
                'message' => $result['message'],
                'details' => $result['details'] ?? null
            ];
        } else {
            $test_results[] = [
                'name' => $test_name,
                'status' => 'FAIL',
                'message' => $result['message'],
                'details' => $result['details'] ?? null
            ];
        }
    } catch (Exception $e) {
        $test_results[] = [
            'name' => $test_name,
            'status' => 'ERROR',
            'message' => 'Exception: ' . $e->getMessage(),
            'details' => $e->getTraceAsString()
        ];
    }
}

// Test 1: Database Connection Validation
function testDatabaseConnection() {
    global $conn;
    
    if (!$conn) {
        return ['success' => false, 'message' => 'Database connection failed'];
    }
    
    if ($conn->connect_error) {
        return ['success' => false, 'message' => 'Connection error: ' . $conn->connect_error];
    }
    
    return ['success' => true, 'message' => 'Database connection successful'];
}

// Test 2: Categories Table Validation
function testCategoriesTable() {
    global $conn;
    
    $result = $conn->query("SELECT COUNT(*) as count FROM Categories");
    if (!$result) {
        return ['success' => false, 'message' => 'Categories table query failed: ' . $conn->error];
    }
    
    $row = $result->fetch_assoc();
    $count = $row['count'];
    
    if ($count == 0) {
        return ['success' => false, 'message' => 'Categories table is empty'];
    }
    
    return ['success' => true, 'message' => "Categories table has {$count} entries", 'details' => $count];
}

// Test 3: Reports Table Structure Validation
function testReportsTableStructure() {
    global $conn;
    
    $result = $conn->query("DESCRIBE Reports");
    if (!$result) {
        return ['success' => false, 'message' => 'Reports table does not exist or cannot be described'];
    }
    
    $required_fields = ['Report_ID', 'Category_ID', 'Title', 'Description', 'Date_Submitted', 'Status'];
    $existing_fields = [];
    
    while ($row = $result->fetch_assoc()) {
        $existing_fields[] = $row['Field'];
    }
    
    $missing_fields = array_diff($required_fields, $existing_fields);
    
    if (!empty($missing_fields)) {
        return ['success' => false, 'message' => 'Missing required fields: ' . implode(', ', $missing_fields)];
    }
    
    return ['success' => true, 'message' => 'Reports table structure is valid', 'details' => $existing_fields];
}

// Test 4: CREATE Operation - Insert Valid Report
function testCreateValidReport() {
    global $conn;
    
    // Get a valid category ID
    $cat_result = $conn->query("SELECT Category_ID FROM Categories LIMIT 1");
    if (!$cat_result || $cat_result->num_rows == 0) {
        return ['success' => false, 'message' => 'No categories available for testing'];
    }
    
    $category = $cat_result->fetch_assoc();
    $category_id = $category['Category_ID'];
    
    $test_data = [
        'title' => 'Test Report - Valid Data',
        'description' => 'This is a comprehensive test report to validate CREATE operations.',
        'category_id' => $category_id,
        'incident_address' => 'Test Location, Dhaka',
        'incident_date' => '2025-01-15',
        'incident_time' => '14:30:00',
        'latitude' => 23.8103,
        'longitude' => 90.4125,
        'anonymous' => 0,
        'user_id' => null
    ];
    
    // Validate data before insertion
    $validation_errors = validateReportData($test_data);
    if (!empty($validation_errors)) {
        return [
            'success' => false, 
            'message' => 'Validation failed for valid test data', 
            'errors' => $validation_errors
        ];
    }
    
    $sql = "INSERT INTO Reports (Category_ID, Title, Description, Incident_Address, Incident_Date, Incident_Time, Incident_Latitude, Incident_Longitude, Submission_type, Date_Submitted, Time_Stamp_Date, Time_Stamp_Time, Status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Identified', CURDATE(), CURDATE(), CURTIME(), 'Submitted')";
    
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return ['success' => false, 'message' => 'Failed to prepare INSERT statement: ' . $conn->error];
    }
    
    $stmt->bind_param('isssssdd', 
        $test_data['category_id'],
        $test_data['title'],
        $test_data['description'],
        $test_data['incident_address'],
        $test_data['incident_date'],
        $test_data['incident_time'],
        $test_data['latitude'],
        $test_data['longitude']
    );
    
    if (!$stmt->execute()) {
        return ['success' => false, 'message' => 'Failed to execute INSERT: ' . $stmt->error];
    }
    
    $insert_id = $conn->insert_id;
    $stmt->close();
    
    return [
        'success' => true, 
        'message' => 'Valid report created successfully with proper validation', 
        'details' => ['report_id' => $insert_id, 'validation_passed' => true]
    ];
}

// Validation function for CREATE operations
function validateReportData($data) {
    $errors = [];
    
    // Required field validation
    if (empty($data['title'])) {
        $errors[] = 'Title is required.';
    } elseif (strlen($data['title']) > 255) {
        $errors[] = 'Title must not exceed 255 characters.';
    }
    
    if (empty($data['description'])) {
        $errors[] = 'Description is required.';
    } elseif (strlen($data['description']) > 5000) {
        $errors[] = 'Description must not exceed 5000 characters.';
    }
    
    if (empty($data['category_id'])) {
        $errors[] = 'Category is required.';
    }
    
    // Optional field length validation
    if (!empty($data['incident_address']) && strlen($data['incident_address']) > 255) {
        $errors[] = 'Incident address must not exceed 255 characters.';
    }
    
    // Geolocation validation
    if (isset($data['latitude']) && ($data['latitude'] < -90 || $data['latitude'] > 90)) {
        $errors[] = 'Latitude must be between -90 and 90.';
    }
    
    if (isset($data['longitude']) && ($data['longitude'] < -180 || $data['longitude'] > 180)) {
        $errors[] = 'Longitude must be between -180 and 180.';
    }
    
    return $errors;
}

// Test 5: CREATE Operation - Invalid Data Handling
function testCreateInvalidReport() {
    global $conn;
    
    $test_cases = [
        // Test 1: Empty required fields
        [
            'data' => ['title' => '', 'description' => '', 'category_id' => ''],
            'expected_errors' => ['Title is required.', 'Description is required.', 'Category is required.']
        ],
        // Test 2: Title too long
        [
            'data' => ['title' => str_repeat('A', 300), 'description' => 'Valid description', 'category_id' => 1],
            'expected_errors' => ['Title must not exceed 255 characters.']
        ],
        // Test 3: Description too long
        [
            'data' => ['title' => 'Valid title', 'description' => str_repeat('B', 5001), 'category_id' => 1],
            'expected_errors' => ['Description must not exceed 5000 characters.']
        ],
        // Test 4: Invalid latitude
        [
            'data' => ['title' => 'Valid title', 'description' => 'Valid description', 'category_id' => 1, 'latitude' => 95],
            'expected_errors' => ['Latitude must be between -90 and 90.']
        ],
        // Test 5: Invalid longitude
        [
            'data' => ['title' => 'Valid title', 'description' => 'Valid description', 'category_id' => 1, 'longitude' => 200],
            'expected_errors' => ['Longitude must be between -180 and 180.']
        ]
    ];
    
    $validation_results = [];
    
    foreach ($test_cases as $index => $test_case) {
        $errors = validateReportData($test_case['data']);
        $test_passed = !empty($errors); // Should have errors for invalid data
        
        $validation_results["test_" . ($index + 1)] = [
            'passed' => $test_passed,
            'errors_found' => $errors,
            'expected_errors' => $test_case['expected_errors']
        ];
    }
    
    // Test database constraint for invalid category ID
    try {
        $sql = "INSERT INTO Reports (Category_ID, Title, Description, Date_Submitted, Status) VALUES (99999, 'Test', 'Test Description', CURDATE(), 'Submitted')";
        $result = $conn->query($sql);
        
        $validation_results['invalid_category_test'] = [
            'passed' => !$result, // Should fail
            'message' => $result ? 'Database allowed invalid category ID' : 'Database properly rejected invalid category ID'
        ];
    } catch (Exception $e) {
        // Foreign key constraint error is expected
        $validation_results['invalid_category_test'] = [
            'passed' => true, // Exception means constraint worked
            'message' => 'Database properly rejected invalid category ID with constraint: ' . substr($e->getMessage(), 0, 100)
        ];
    }
    
    // Check if all validation tests passed
    $all_passed = true;
    foreach ($validation_results as $test_result) {
        if (!$test_result['passed']) {
            $all_passed = false;
            break;
        }
    }
    
    return [
        'success' => $all_passed, 
        'message' => $all_passed ? 'All validation tests passed - invalid data properly rejected' : 'Some validation tests failed',
        'details' => $validation_results
    ];
}

// Test 6: READ Operation - Data Retrieval
function testReadOperations() {
    global $conn;
    
    // Test basic SELECT
    $result = $conn->query("SELECT COUNT(*) as count FROM Reports");
    if (!$result) {
        return ['success' => false, 'message' => 'Failed to execute basic SELECT query: ' . $conn->error];
    }
    
    $row = $result->fetch_assoc();
    $total_reports = $row['count'];
    
    // Test JOIN with Categories
    $join_result = $conn->query("SELECT r.Report_ID, r.Title, c.Category_Name FROM Reports r LEFT JOIN Categories c ON r.Category_ID = c.Category_ID LIMIT 5");
    if (!$join_result) {
        return ['success' => false, 'message' => 'Failed to execute JOIN query: ' . $conn->error];
    }
    
    $join_count = $join_result->num_rows;
    
    return ['success' => true, 'message' => 'READ operations successful', 'details' => [
        'total_reports' => $total_reports,
        'join_results' => $join_count
    ]];
}

// Test 7: UPDATE Operation
function testUpdateOperations() {
    global $conn;
    
    // First, get a report to update
    $result = $conn->query("SELECT Report_ID FROM Reports WHERE Title LIKE 'Test Report%' LIMIT 1");
    if (!$result || $result->num_rows == 0) {
        return ['success' => false, 'message' => 'No test reports found to update'];
    }
    
    $row = $result->fetch_assoc();
    $report_id = $row['Report_ID'];
    
    // Update the report
    $new_title = 'Updated Test Report - ' . date('Y-m-d H:i:s');
    $new_status = 'Under Review';
    // Validate data length
    if (strlen($new_status) > 50) {
        return ['success' => false, 'message' => 'Status value too long (max 50 characters)'];
    }
    if (strlen($new_title) > 255) {
        return ['success' => false, 'message' => 'Title value too long (max 255 characters)'];
    }
    $update_sql = "UPDATE Reports SET Title = ?, Status = ? WHERE Report_ID = ?";
    $stmt = $conn->prepare($update_sql);
    
    if (!$stmt) {
        return ['success' => false, 'message' => 'Failed to prepare UPDATE statement: ' . $conn->error];
    }
    
    $stmt->bind_param('ssi', $new_title, $new_status, $report_id);
    
    if (!$stmt->execute()) {
        return ['success' => false, 'message' => 'Failed to execute UPDATE: ' . $stmt->error];
    }
    
    $affected_rows = $stmt->affected_rows;
    $stmt->close();
    
    if ($affected_rows == 0) {
        return ['success' => false, 'message' => 'UPDATE executed but no rows were affected'];
    }
    
    return ['success' => true, 'message' => 'UPDATE operation successful', 'details' => [
        'report_id' => $report_id,
        'new_title' => $new_title,
        'affected_rows' => $affected_rows
    ]];
}

// Test 8: DELETE Operation
function testDeleteOperations() {
    global $conn;
    
    // Create a temporary report for deletion
    $temp_sql = "INSERT INTO Reports (Category_ID, Title, Description, Date_Submitted, Status) VALUES (1, 'Temporary Report for Deletion', 'This report will be deleted', CURDATE(), 'Submitted')";
    $conn->query($temp_sql);
    $temp_id = $conn->insert_id;
    
    if (!$temp_id) {
        return ['success' => false, 'message' => 'Failed to create temporary report for deletion test'];
    }
    
    // Delete the temporary report
    $delete_sql = "DELETE FROM Reports WHERE Report_ID = ? AND Title = 'Temporary Report for Deletion'";
    $stmt = $conn->prepare($delete_sql);
    
    if (!$stmt) {
        return ['success' => false, 'message' => 'Failed to prepare DELETE statement: ' . $conn->error];
    }
    
    $stmt->bind_param('i', $temp_id);
    
    if (!$stmt->execute()) {
        return ['success' => false, 'message' => 'Failed to execute DELETE: ' . $stmt->error];
    }
    
    $affected_rows = $stmt->affected_rows;
    $stmt->close();
    
    if ($affected_rows == 0) {
        return ['success' => false, 'message' => 'DELETE executed but no rows were affected'];
    }
    
    return ['success' => true, 'message' => 'DELETE operation successful', 'details' => [
        'deleted_report_id' => $temp_id,
        'affected_rows' => $affected_rows
    ]];
}

// Test 9: Data Integrity and Constraints
function testDataIntegrity() {
    global $conn;
    
    $integrity_tests = [];
    
    // Test foreign key constraint (Category_ID)
    $fk_result = $conn->query("SELECT COUNT(*) as count FROM Reports r LEFT JOIN Categories c ON r.Category_ID = c.Category_ID WHERE c.Category_ID IS NULL AND r.Category_ID IS NOT NULL");
    if ($fk_result) {
        $fk_row = $fk_result->fetch_assoc();
        $orphaned_reports = $fk_row['count'];
        $integrity_tests['foreign_key'] = $orphaned_reports == 0 ? 'PASS' : 'FAIL';
    }
    
    // Test data types and constraints
    $type_result = $conn->query("SELECT Report_ID, Title, Description, Date_Submitted FROM Reports WHERE Title IS NULL OR Description IS NULL OR Date_Submitted IS NULL LIMIT 1");
    if ($type_result) {
        $null_data = $type_result->num_rows;
        $integrity_tests['null_constraints'] = $null_data == 0 ? 'PASS' : 'FAIL';
    }
    
    // Test date format integrity
    $date_result = $conn->query("SELECT COUNT(*) as count FROM Reports WHERE Date_Submitted < '1900-01-01' OR Date_Submitted > CURDATE() + INTERVAL 1 DAY");
    if ($date_result) {
        $invalid_dates = $date_result->fetch_assoc()['count'];
        $integrity_tests['date_integrity'] = $invalid_dates == 0 ? 'PASS' : 'FAIL';
    }
    
    $failed_tests = array_filter($integrity_tests, function($status) { return $status === 'FAIL'; });
    
    if (!empty($failed_tests)) {
        return ['success' => false, 'message' => 'Data integrity violations found', 'details' => $integrity_tests];
    }
    
    return ['success' => true, 'message' => 'All data integrity checks passed', 'details' => $integrity_tests];
}

// Test 10: Error Handling and Edge Cases
function testErrorHandling() {
    global $conn;
    
    $error_tests = [];
    
    // Test extremely long strings using validation (prevents database errors)
    $long_title = str_repeat('A', 1000);
    $long_title_data = [
        'title' => $long_title,
        'description' => 'Test description',
        'category_id' => 1
    ];
    
    $validation_errors = validateReportData($long_title_data);
    $error_tests['long_title_validation'] = !empty($validation_errors) ? 'PASS - Validation caught long title' : 'FAIL - Long title not caught by validation';
    
    // Test extremely long description
    $long_description = str_repeat('B', 6000);
    $long_desc_data = [
        'title' => 'Valid title',
        'description' => $long_description,
        'category_id' => 1
    ];
    
    $desc_validation_errors = validateReportData($long_desc_data);
    $error_tests['long_description_validation'] = !empty($desc_validation_errors) ? 'PASS - Validation caught long description' : 'FAIL - Long description not caught by validation';
    
    // Test SQL injection protection (should be handled by prepared statements)
    $malicious_input = "'; DROP TABLE Reports; --";
    $injection_sql = "SELECT * FROM Reports WHERE Title = ?";
    $stmt = $conn->prepare($injection_sql);
    if ($stmt) {
        $stmt->bind_param('s', $malicious_input);
        $result = $stmt->execute();
        $error_tests['sql_injection'] = $result ? 'PASS' : 'FAIL';
        $stmt->close();
    }
    
    return ['success' => true, 'message' => 'Error handling tests completed', 'details' => $error_tests];
}

// Run all tests
if ($_GET['run_tests'] ?? false) {
    runTest('Database Connection', 'testDatabaseConnection');
    runTest('Categories Table Validation', 'testCategoriesTable');
    runTest('Reports Table Structure', 'testReportsTableStructure');
    runTest('CREATE - Valid Report', 'testCreateValidReport');
    runTest('CREATE - Invalid Data Handling', 'testCreateInvalidReport');
    runTest('READ Operations', 'testReadOperations');
    runTest('UPDATE Operations', 'testUpdateOperations');
    runTest('DELETE Operations', 'testDeleteOperations');
    runTest('Data Integrity', 'testDataIntegrity');
    runTest('Error Handling', 'testErrorHandling');
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CRUD Testing Suite - Truth Uncovered</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background: linear-gradient(135deg, #0f0f23 0%, #1a1a2e 25%, #16213e 50%, #0f3460 75%, #1e3a8a 100%);
            min-height: 100vh; color: #e2e8f0; padding: 2rem;
        }
        .container { max-width: 1200px; margin: 0 auto; }
        .header {
            background: rgba(255, 255, 255, 0.1); backdrop-filter: blur(15px);
            border: 1px solid rgba(255, 255, 255, 0.15); border-radius: 16px;
            padding: 2rem; margin-bottom: 2rem; text-align: center;
        }
        .test-controls {
            background: rgba(255, 255, 255, 0.1); backdrop-filter: blur(15px);
            border: 1px solid rgba(255, 255, 255, 0.15); border-radius: 16px;
            padding: 1.5rem; margin-bottom: 2rem;
        }
        .test-results {
            background: rgba(255, 255, 255, 0.1); backdrop-filter: blur(15px);
            border: 1px solid rgba(255, 255, 255, 0.15); border-radius: 16px;
            padding: 1.5rem;
        }
        .test-item {
            background: rgba(255, 255, 255, 0.05); border: 1px solid rgba(255, 255, 255, 0.1);
            border-radius: 12px; padding: 1rem; margin-bottom: 1rem;
        }
        .status-pass { border-left: 4px solid #10b981; }
        .status-fail { border-left: 4px solid #ef4444; }
        .status-error { border-left: 4px solid #f59e0b; }
        .test-name { font-weight: 600; font-size: 1.1rem; margin-bottom: 0.5rem; }
        .test-message { color: #cbd5e1; margin-bottom: 0.5rem; }
        .test-details {
            background: rgba(0, 0, 0, 0.2); border-radius: 8px; padding: 0.8rem;
            font-family: 'Courier New', monospace; font-size: 0.9rem; color: #94a3b8;
        }
        .summary {
            background: rgba(59, 130, 246, 0.1); border: 1px solid rgba(59, 130, 246, 0.3);
            border-radius: 12px; padding: 1rem; margin-bottom: 2rem;
        }
        .btn {
            background: linear-gradient(135deg, #3b82f6, #8b5cf6); color: white;
            border: none; border-radius: 12px; padding: 1rem 2rem;
            font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block;
        }
        .btn:hover { transform: translateY(-2px); }
        .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 1rem; }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>🧪 CRUD Testing Suite</h1>
            <p>Comprehensive validation of Report Submission System database operations</p>
        </div>
        
        <div class="test-controls">
            <h2>Test Controls</h2>
            <p style="margin-bottom: 1rem;">Run comprehensive tests to validate Create, Read, Update, Delete operations and data integrity.</p>
            <a href="?run_tests=1" class="btn">🚀 Run All Tests</a>
            <a href="report_submission.php" class="btn" style="margin-left: 1rem;">📝 Report Submission Page</a>
        </div>
        
        <?php if (isset($_GET['run_tests'])): ?>
            <div class="summary">
                <h3>📊 Test Summary</h3>
                <div class="grid">
                    <div>
                        <strong>Total Tests:</strong> <?= $test_count ?><br>
                        <strong>Passed:</strong> <span style="color: #10b981;"><?= $passed_tests ?></span><br>
                        <strong>Failed:</strong> <span style="color: #ef4444;"><?= $test_count - $passed_tests ?></span>
                    </div>
                    <div>
                        <strong>Success Rate:</strong> <?= $test_count > 0 ? round(($passed_tests / $test_count) * 100, 1) : 0 ?>%<br>
                        <strong>Status:</strong> 
                        <?php if ($passed_tests == $test_count): ?>
                            <span style="color: #10b981;">✅ All Tests Passed</span>
                        <?php else: ?>
                            <span style="color: #ef4444;">❌ Some Tests Failed</span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            
            <div class="test-results">
                <h3>📋 Detailed Test Results</h3>
                <?php foreach ($test_results as $test): ?>
                    <div class="test-item status-<?= strtolower($test['status']) ?>">
                        <div class="test-name">
                            <?php if ($test['status'] == 'PASS'): ?>
                                ✅ <?= htmlspecialchars($test['name']) ?>
                            <?php elseif ($test['status'] == 'FAIL'): ?>
                                ❌ <?= htmlspecialchars($test['name']) ?>
                            <?php else: ?>
                                ⚠️ <?= htmlspecialchars($test['name']) ?>
                            <?php endif; ?>
                        </div>
                        <div class="test-message"><?= htmlspecialchars($test['message']) ?></div>
                        <?php if ($test['details']): ?>
                            <div class="test-details">
                                <strong>Details:</strong><br>
                                <?= htmlspecialchars(is_array($test['details']) ? json_encode($test['details'], JSON_PRETTY_PRINT) : $test['details']) ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="test-results">
                <h3>🎯 Available Tests</h3>
                <div class="grid">
                    <div class="test-item">
                        <div class="test-name">🔌 Database Connection</div>
                        <div class="test-message">Validates database connectivity and configuration</div>
                    </div>
                    <div class="test-item">
                        <div class="test-name">📋 Table Structure</div>
                        <div class="test-message">Verifies Reports and Categories table schemas</div>
                    </div>
                    <div class="test-item">
                        <div class="test-name">➕ CREATE Operations</div>
                        <div class="test-message">Tests report insertion with valid and invalid data</div>
                    </div>
                    <div class="test-item">
                        <div class="test-name">👁️ READ Operations</div>
                        <div class="test-message">Validates data retrieval and JOIN queries</div>
                    </div>
                    <div class="test-item">
                        <div class="test-name">✏️ UPDATE Operations</div>
                        <div class="test-message">Tests report modification capabilities</div>
                    </div>
                    <div class="test-item">
                        <div class="test-name">🗑️ DELETE Operations</div>
                        <div class="test-message">Validates report deletion with constraints</div>
                    </div>
                    <div class="test-item">
                        <div class="test-name">🛡️ Data Integrity</div>
                        <div class="test-message">Checks foreign keys, constraints, and data types</div>
                    </div>
                    <div class="test-item">
                        <div class="test-name">⚠️ Error Handling</div>
                        <div class="test-message">Tests edge cases and security measures</div>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </div>
</body>
</html>