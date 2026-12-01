<?php
/**
 * librarian/users.php — Student Account Management (`students`)
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/campus_courses.php';

if (empty($_SESSION['role']) || $_SESSION['role'] !== 'librarian') {
    header('Location: ../index.php');
    exit;
}

$campuses   = getJhcscCampuses();
$courses    = array_keys(getAllJhcscCourses());
$successMsg = '';
$errorMsg   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // 1. Toggle Student Active / Inactive Status
    if ($action === 'toggle_student_status') {
        $studentId = (int) ($_POST['student_id'] ?? 0);
        $newStatus = ($_POST['new_status'] ?? 'active') === 'inactive' ? 'inactive' : 'active';
        if ($studentId > 0) {
            $upd = $pdo->prepare("UPDATE students SET status = ? WHERE student_id = ?");
            $upd->execute([$newStatus, $studentId]);
            $successMsg = 'Student account status updated to ' . ucfirst($newStatus) . '.';
        }
    }

    // 2. Reset Student Password
    elseif ($action === 'reset_student_password') {
        $studentId   = (int) ($_POST['student_id'] ?? 0);
        $newPassword = $_POST['new_password'] ?? '';
        if ($studentId <= 0 || strlen($newPassword) < 6) {
            $errorMsg = 'New password must be at least 6 characters long.';
        } else {
            $hash = password_hash($newPassword, PASSWORD_DEFAULT);
            $upd  = $pdo->prepare("UPDATE students SET password_hash = ? WHERE student_id = ?");
            $upd->execute([$hash, $studentId]);
            $successMsg = 'Student password has been reset.';
        }
    }

    if ($errorMsg !== '') {
        setFlashToast('error', $errorMsg);
    } elseif ($successMsg !== '') {
        setFlashToast('success', $successMsg);
    }
    $redirectUrl = !empty($_POST['return_url']) ? $_POST['return_url'] : ($_SERVER['HTTP_REFERER'] ?? 'users.php');
    header('Location: ' . $redirectUrl);
    exit;
}

// Filter Students (live-search.js filters client-side in real time)
$searchQuery  = trim($_GET['q'] ?? '');
$filterCampus = trim($_GET['campus'] ?? '');
$filterCourse = trim($_GET['course'] ?? '');

$stmtStudents = $pdo->query("
    SELECT s.*,
           COUNT(el.loan_id) AS total_loans
    FROM students s
    LEFT JOIN ebook_loans el ON el.student_id = s.student_id
    GROUP BY s.student_id
    ORDER BY s.student_id DESC
");
$students = $stmtStudents->fetchAll();

$activeStudentsCount   = 0;
$inactiveStudentsCount = 0;
foreach ($students as $stu) {
    if ($stu['status'] === 'active') {
        $activeStudentsCount++;
    } else {
        $inactiveStudentsCount++;
    }
}
$currentTab = ($_GET['tab'] ?? 'active') === 'inactive' ? 'inactive' : 'active';

$activeNav = 'users';
$pageTitle = 'Accounts Management — JHCSC E-Books';
require_once __DIR__ . '/includes/header.php';
?>

<main class="container">
    <div class="page-header">
        <div>
            <h1 class="page-title">Accounts Management</h1>
        </div>
    </div>

    <div class="card">
        <!-- Active / Deactivated Student Tabs -->
        <div class="tab-nav">
            <button type="button" class="tab-nav-btn <?= $currentTab === 'active' ? 'active' : '' ?>" data-status-tab="active">
                Active Accounts <span class="tab-pill-count"><?= $activeStudentsCount ?></span>
            </button>
            <button type="button" class="tab-nav-btn tab-archived <?= $currentTab === 'inactive' ? 'active' : '' ?>" data-status-tab="inactive">
                Deactivated <span class="tab-pill-count"><?= $inactiveStudentsCount ?></span>
            </button>
        </div>

        <form method="GET" action="users.php" class="filter-bar" data-live-filter-form="#students-tbody" data-page-size="10">
            <input type="hidden" name="status" value="<?= htmlspecialchars($currentTab) ?>">
            <input
                type="text"
                name="q"
                placeholder="Type to search by Student ID, name, campus, or course..."
                value="<?= htmlspecialchars($searchQuery) ?>"
                autocomplete="off"
            >

            <select name="campus" style="min-width: 170px;">
                <option value="">All Campuses</option>
                <?php foreach ($campuses as $camp): ?>
                    <option value="<?= htmlspecialchars($camp) ?>" <?= $filterCampus === $camp ? 'selected' : '' ?>>
                        <?= htmlspecialchars($camp) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <select name="course" style="min-width: 150px;">
                <option value="">All Courses</option>
                <?php foreach ($courses as $c): ?>
                    <option value="<?= htmlspecialchars($c) ?>" <?= $filterCourse === $c ? 'selected' : '' ?>>
                        <?= htmlspecialchars($c) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </form>

        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.85rem; gap: 0.75rem; flex-wrap: wrap;">
            <div style="font-size: 0.82rem; color: var(--text-muted);">
                Showing <strong data-search-count><?= $currentTab === 'active' ? $activeStudentsCount : $inactiveStudentsCount ?></strong> account(s)
            </div>
        </div>

        <?php if (empty($students)): ?>
            <div style="padding: 2.5rem 1rem; text-align: center; color: var(--text-muted); font-size: 0.9rem;">
                No student accounts found.
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Student ID &amp; Name</th>
                            <th>Campus</th>
                            <th>Course &amp; Year</th>
                            <th>Gender</th>
                            <th>Loans</th>
                            <th>Status</th>
                            <th style="text-align: right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="students-tbody">
                        <tr data-search-empty style="display: none;">
                            <td colspan="7" style="padding: 2.75rem 1rem; text-align: center; color: var(--text-muted); font-size: 0.9rem;">
                                <span data-empty-msg data-item-type="student accounts">No student accounts match your search or filter.</span>
                            </td>
                        </tr>
                        <?php foreach ($students as $stu): ?>
                            <?php
                            $stuCampus  = $stu['campus'] ?? 'Pagadian Campus';
                            $fullName   = trim($stu['first_name'] . ' ' . ($stu['middle_name'] ? $stu['middle_name'] . ' ' : '') . $stu['last_name']);
                            $searchBlob = $fullName . ' ' . $stu['school_id'] . ' ' . $stuCampus . ' ' . $stu['course'];
                            ?>
                            <tr
                                data-search-item
                                data-search-text="<?= htmlspecialchars($searchBlob) ?>"
                                data-campus="<?= htmlspecialchars($stuCampus) ?>"
                                data-course="<?= htmlspecialchars($stu['course']) ?>"
                                data-status="<?= htmlspecialchars($stu['status']) ?>"
                            >
                                <td>
                                    <div style="font-weight: 600;"><?= htmlspecialchars($fullName) ?></div>
                                    <div style="font-size: 0.78rem; color: var(--text-muted);"><?= htmlspecialchars($stu['school_id']) ?></div>
                                </td>
                                <td>
                                    <span class="badge badge-green"><?= htmlspecialchars($stuCampus) ?></span>
                                </td>
                                <td>
                                    <span class="badge badge-blue"><?= htmlspecialchars($stu['course']) ?> &bull; Year <?= (int) $stu['year_level'] ?></span>
                                </td>
                                <td><?= htmlspecialchars($stu['gender']) ?></td>
                                <td><span class="badge badge-gray"><?= (int) $stu['total_loans'] ?></span></td>
                                <td>
                                    <?php if ($stu['status'] === 'active'): ?>
                                        <span class="badge badge-green">Active</span>
                                    <?php else: ?>
                                        <span class="badge badge-red">Inactive</span>
                                    <?php endif; ?>
                                </td>
                                <td style="text-align: right;">
                                    <div style="display: inline-flex; gap: 0.4rem;">
                                        <button
                                            type="button"
                                            class="btn btn-sm btn-secondary"
                                            onclick="openResetPasswordModal(<?= (int) $stu['student_id'] ?>, <?= htmlspecialchars(json_encode($fullName), ENT_QUOTES) ?>)"
                                        >
                                            Reset Password
                                        </button>

                                        <form method="POST" action="users.php" style="display:inline;">
                                            <input type="hidden" name="action" value="toggle_student_status">
                                            <input type="hidden" name="student_id" value="<?= (int) $stu['student_id'] ?>">
                                            <input type="hidden" name="new_status" value="<?= $stu['status'] === 'active' ? 'inactive' : 'active' ?>">
                                            <input type="hidden" name="return_url" value="users.php?tab=<?= $stu['status'] === 'active' ? 'active' : 'inactive' ?>">
                                            <button type="submit" class="btn btn-sm <?= $stu['status'] === 'active' ? 'btn-danger-outline' : 'btn-green' ?>">
                                                <?= $stu['status'] === 'active' ? 'Deactivate' : 'Activate' ?>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="pagination-bar" data-pagination style="display: none;"></div>
        <?php endif; ?>
    </div>
</main>

<!-- Reset Student Password Modal -->
<div class="modal-backdrop" id="resetPasswordModal">
    <div class="modal-card">
        <div class="modal-header">
            <h3 class="modal-title">Reset Password</h3>
            <button type="button" class="modal-close" onclick="document.getElementById('resetPasswordModal').classList.remove('open')">&times;</button>
        </div>
        <form method="POST" action="users.php">
            <input type="hidden" name="action" value="reset_student_password">
            <input type="hidden" id="rst_student_id" name="student_id" value="">

            <p style="font-size: 0.88rem; color: var(--text-muted); margin-bottom: 1rem;">
                Set a new password for <strong id="rst_student_name" style="color: var(--text);"></strong>.
            </p>

            <div class="form-group">
                <label for="rst_new_password">New Password</label>
                <div class="password-wrapper">
                    <input type="password" id="rst_new_password" name="new_password" placeholder="At least 6 characters" required>
                    <button type="button" class="password-toggle" onclick="togglePw('rst_new_password', this)" aria-label="Show password">
                        <svg class="icon-eye" viewBox="0 0 24 24">
                            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                            <circle cx="12" cy="12" r="3"></circle>
                        </svg>
                        <svg class="icon-eye-off" viewBox="0 0 24 24" style="display:none;">
                            <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
                            <line x1="1" y1="1" x2="23" y2="23"></line>
                        </svg>
                    </button>
                </div>
            </div>

            <div style="display: flex; justify-content: flex-end; gap: 0.5rem; margin-top: 1.25rem;">
                <button type="button" class="btn btn-secondary" onclick="document.getElementById('resetPasswordModal').classList.remove('open')">Cancel</button>
                <button type="submit" class="btn btn-green">Update Password</button>
            </div>
        </form>
    </div>
</div>

<script>
    function openResetPasswordModal(studentId, fullName) {
        document.getElementById('rst_student_id').value = studentId;
        document.getElementById('rst_student_name').textContent = fullName;
        document.getElementById('rst_new_password').value = '';
        document.getElementById('resetPasswordModal').classList.add('open');
    }

    function togglePw(inputId, btn) {
        const input = document.getElementById(inputId);
        const eye = btn.querySelector('.icon-eye');
        const eyeOff = btn.querySelector('.icon-eye-off');
        if (input.type === 'password') {
            input.type = 'text';
            eye.style.display = 'none';
            eyeOff.style.display = 'block';
        } else {
            input.type = 'password';
            eye.style.display = 'block';
            eyeOff.style.display = 'none';
        }
    }
</script>
</body>
</html>
